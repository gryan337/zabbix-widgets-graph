<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use API,
	CElasticsearchHelper,
	CHousekeepingHelper,
	Exception,
	Manager;

/**
 * Interval aggregation fetcher for the module-owned aggregate functions
 * CWidgetFieldDataSet::AGGREGATE_SUMAVG (100, "sumOfAvg") and
 * ::AGGREGATE_ITEMCOUNT (101, "itemCount"). Stock aggregate functions ride
 * Manager::History() directly; ONLY 100/101 come here, because stock cannot
 * express them:
 *
 *  - sumOfAvg on trends needs the row-count weighting
 *    SUM(value_avg * num) / SUM(num) - stock trends AVG is the unweighted
 *    AVG(value_avg) (CHistoryManager.php:827, 7.4.15).
 *  - itemCount must NOT inherit stock AGGREGATE_COUNT's zero-fill
 *    postprocessing (CHistoryManager.php:901): fabricated value=0 rows carry
 *    itemids, and the helper's itemCount combine counts distinct itemids per
 *    tick, so zero-fill would inflate every tick to the full item set.
 *
 * Provenance: structure and SQL are trimmed verbatim from stock
 * CHistoryManager::getAggregationByIntervalFromSql() (7.4.15, :764) plus the
 * two case arms previously carried by the vendored manager copy; result shape
 * ($result[itemid] = ['source' => ..., 'data' => rows]) matches
 * getAggregationByInterval() so the helper's tick walk is source-agnostic.
 * No ORDER BY here - stock has none either; the consumer sorts by clock
 * (monotonic ticks are required by the sumOfAvg walk).
 *
 * Elasticsearch: history source only - trends stay SQL when history is
 * ES-backed, so the weighted trends arm is exempt by architecture. Mirrors the stock
 * getAggregationByIntervalFromElasticsearch()
 * query shape (:629); failures degrade to an empty series for the ES-stored
 * items rather than erroring the widget.
 */
class CExtendedAggregates {

	// Items whose percentile request hit trends-backed data in this request; read (and
	// reset) by the view action for the "needs raw history" widget-header note.
	private static $trends_refusals = 0;

	public static function takeTrendsRefusals(): int {
		$n = self::$trends_refusals;
		self::$trends_refusals = 0;

		return $n;
	}

	public static function isPercentile(int $function): bool {
		return $function == CWidgetFieldDataSet::AGGREGATE_P95
			|| $function == CWidgetFieldDataSet::AGGREGATE_P99;
	}

	/**
	 * @param array $items   Items with itemid, value_type and source ('history'|'trends') set.
	 * @param int   $time_from
	 * @param int   $time_to
	 * @param int   $function CWidgetFieldDataSet::AGGREGATE_SUMAVG or ::AGGREGATE_ITEMCOUNT.
	 * @param int   $interval Bucket width in seconds.
	 *
	 * @return array $result[itemid] = ['source' => 'history'|'trends', 'data' => [rows]].
	 */
	public static function getByInterval(array $items, int $time_from, int $time_to, int $function,
			int $interval): array {
		$es_items = [];
		$sql_items = [];
		$api_items = [];

		foreach ($items as $item) {
			// Manager::History() is the version-stable route: 7.4 declares
			// getDataSourceType()/getElasticsearchEndpoints() static (an
			// instance call resolves to the static), 8.0 makes them instance
			// methods on the storage-provider-configured singleton.
			$provider = Manager::History()->getDataSourceType($item['value_type']);
			if ($provider === ZBX_HISTORY_SOURCE_ELASTIC
					&& $function != CWidgetFieldDataSet::AGGREGATE_P95
					&& $function != CWidgetFieldDataSet::AGGREGATE_P99) {
				// Percentiles skip the ES arm: the ES percentiles aggregation interpolates
				// (TDigest) and would disagree with the nearest-rank rule the other arms
				// apply; history.get raw rows keep one semantics everywhere.
				// ES-backed items take this arm for EVERY source: ES stores no trends
				// (the server skips trend accounting for ES-backed value types,
				// history_elastic.c requires_trends=0), and the core manager's ES arms
				// aggregate raw history at query time without reading the item source.
				$es_items[] = $item;
			}
			elseif ($provider === ZBX_HISTORY_SOURCE_SQL) {
				// Trends stay SQL when history is Elasticsearch-backed.
				$sql_items[] = $item;
			}
			else {
				$api_items[] = $item;
			}
		}

		$result = $es_items ? self::fromElasticsearch($es_items, $time_from, $time_to, $function, $interval) : [];

		if ($sql_items) {
			$result += self::fromSql($sql_items, $time_from, $time_to, $function, $interval);
		}

		if ($api_items) {
			$result += self::fromApi($api_items, $time_from, $time_to, $function, $interval);
		}

		return $result;
	}

	/**
	 * Providers other than SQL and Elasticsearch (e.g. the 8.0 ClickHouse
	 * provider) own the raw rows and leave the main DB history/trends tables
	 * empty, so a direct SQL read returns nothing. history.get and trend.get
	 * route to the item's provider on every core; rows are bucketed and
	 * reduced in PHP to match the SQL arms' semantics. Never reached on cores
	 * whose only providers are SQL and Elasticsearch.
	 */
	private static function fromApi(array $items, int $time_from, int $time_to, int $function,
			int $interval): array {
		$history_itemids = [];
		$trend_itemids = [];

		foreach ($items as $item) {
			if ($item['source'] === 'history') {
				$history_itemids[(int) $item['value_type']][] = $item['itemid'];
			}
			elseif (self::isPercentile($function)) {
				// A percentile cannot be derived from trends' min/avg/max rows -
				// refuse honestly instead of estimating.
				self::$trends_refusals++;
			}
			else {
				$trend_itemids[] = $item['itemid'];
			}
		}

		$percent = $function == CWidgetFieldDataSet::AGGREGATE_P95 ? 95 : 99;
		$result = [];

		foreach ($history_itemids as $value_type => $itemids) {
			$db_rows = API::History()->get([
				'output' => ['itemid', 'clock', 'value'],
				'history' => $value_type,
				'itemids' => $itemids,
				'time_from' => $time_from,
				'time_till' => $time_to
			]);

			$buckets = [];

			foreach ($db_rows as $row) {
				$tick = (int) $row['clock'] - ((int) $row['clock']) % $interval;
				$b = &$buckets[$row['itemid']][$tick];
				$b['values'][] = (float) $row['value'];
				$b['clock'] = max($b['clock'] ?? 0, (int) $row['clock']);
				unset($b);
			}

			foreach ($buckets as $itemid => $ticks) {
				$result[$itemid]['source'] = 'history';

				foreach ($ticks as $tick => $b) {
					switch ($function) {
						case CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT:
							$value = count($b['values']);
							break;

						case CWidgetFieldDataSet::AGGREGATE_SUMAVG:
							$value = array_sum($b['values']) / count($b['values']);
							break;

						default:
							sort($b['values']);
							// Nearest-rank percentile over the bucket's raw values.
							$idx = (int) ceil($percent / 100 * count($b['values'])) - 1;
							$value = $b['values'][max(0, $idx)];
					}

					$result[$itemid]['data'][] = [
						'itemid' => (string) $itemid,
						'tick' => $tick,
						'clock' => $b['clock'],
						'value' => $value
					];
				}
			}
		}

		if ($trend_itemids) {
			$db_rows = API::Trend()->get([
				'output' => ['itemid', 'clock', 'num', 'value_avg'],
				'itemids' => $trend_itemids,
				'time_from' => $time_from,
				'time_till' => $time_to
			]);

			$buckets = [];

			foreach ($db_rows as $row) {
				$tick = (int) $row['clock'] - ((int) $row['clock']) % $interval;
				$b = &$buckets[$row['itemid']][$tick];
				$b['num'] = ($b['num'] ?? 0) + (int) $row['num'];
				$b['weighted'] = ($b['weighted'] ?? 0.0) + (float) $row['value_avg'] * (int) $row['num'];
				$b['clock'] = max($b['clock'] ?? 0, (int) $row['clock']);
				unset($b);
			}

			foreach ($buckets as $itemid => $ticks) {
				$result[$itemid]['source'] = 'trends';

				foreach ($ticks as $tick => $b) {
					$result[$itemid]['data'][] = [
						'itemid' => (string) $itemid,
						'tick' => $tick,
						'clock' => $b['clock'],
						// Row-count weighting: stock trends AVG is the unweighted AVG(value_avg).
						'value' => $function == CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT
							? $b['num']
							: ($b['num'] > 0 ? $b['weighted'] / $b['num'] : 0.0)
					];
				}
			}
		}

		return $result;
	}

	private static function fromSql(array $items, int $time_from, int $time_to, int $function,
			int $interval): array {
		$items_by_table = [];
		foreach ($items as $item) {
			$items_by_table[$item['value_type']][$item['source']][] = $item['itemid'];
		}

		$result = [];

		$hk_history_global = CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY_GLOBAL);
		$hk_history = timeUnitToSeconds(CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY));
		$hk_trends_global = CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS_GLOBAL);
		$hk_trends = timeUnitToSeconds(CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS));

		foreach ($items_by_table as $value_type => $items_by_source) {
			foreach ($items_by_source as $source => $itemids) {
				if (self::isPercentile($function)) {
					// A percentile cannot be derived from trends' min/avg/max rows -
					// refuse honestly instead of estimating.
					if ($source !== 'history') {
						self::$trends_refusals += count($itemids);

						continue;
					}

					$_time_from = $hk_history_global == 1
						? max($time_from, time() - $hk_history + 1)
						: $time_from;

					// Raw rows, bucketed and reduced in PHP: no portable SQL percentile
					// exists across the supported backends, and the row volume matches
					// what an unaggregated draw of the same window would fetch anyway.
					$sql_result = DBselect(
						'SELECT itemid,clock,value'.
						' FROM '.(($value_type == ITEM_VALUE_TYPE_UINT64) ? 'history_uint' : 'history').
						' WHERE '.dbConditionInt('itemid', $itemids).
							' AND clock BETWEEN '.$_time_from.' AND '.$time_to
					);

					$buckets = [];

					while (($row = DBfetch($sql_result)) !== false) {
						$tick = (int) $row['clock'] - ((int) $row['clock']) % $interval;
						$b = &$buckets[$row['itemid']][$tick];
						$b['values'][] = (float) $row['value'];
							$b['clock'] = max($b['clock'] ?? 0, (int) $row['clock']);
							unset($b);
						}

						$percent = $function == CWidgetFieldDataSet::AGGREGATE_P95 ? 95 : 99;

						foreach ($buckets as $itemid => $ticks) {
							$result[$itemid]['source'] = 'history';

							foreach ($ticks as $tick => $b) {
								sort($b['values']);
								// Nearest-rank percentile over the bucket's raw values.
								$idx = (int) ceil($percent / 100 * count($b['values'])) - 1;

								$result[$itemid]['data'][] = [
									'itemid' => (string) $itemid,
									'tick' => $tick,
									'clock' => $b['clock'],
									'value' => $b['values'][max(0, $idx)]
								];
							}
						}

						continue;
					}

					$sql_select = ['itemid'];
					$sql_group_by = ['itemid'];

					$calc_field = zbx_dbcast_2bigint('clock').'-'.zbx_sql_mod(zbx_dbcast_2bigint('clock'), $interval);

					$sql_select[] = $calc_field.' AS tick';
					$sql_group_by[] = $calc_field;

					if ($source === 'history') {
						switch ($function) {
							case CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT:
								$sql_select[] = 'COUNT(*) AS value,MAX(clock) AS clock';
								break;
							case CWidgetFieldDataSet::AGGREGATE_SUMAVG:
								$sql_select[] = 'AVG(value) AS value,MAX(clock) AS clock';
								break;
						}
						$sql_from = ($value_type == ITEM_VALUE_TYPE_UINT64) ? 'history_uint' : 'history';

						$_time_from = $hk_history_global == 1
							? max($time_from, time() - $hk_history + 1)
							: $time_from;
					}
					else {
						switch ($function) {
							case CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT:
								$sql_select[] = 'SUM(num) AS value,MAX(clock) AS clock';
								break;
							case CWidgetFieldDataSet::AGGREGATE_SUMAVG:
								$sql_select[] = 'SUM(value_avg * num) / SUM(num) AS value,MAX(clock) AS clock';
								break;
						}
						$sql_from = ($value_type == ITEM_VALUE_TYPE_UINT64) ? 'trends_uint' : 'trends';

						$_time_from = $hk_trends_global == 1
							? max($time_from, time() - $hk_trends + 1)
							: $time_from;
					}

					$sql_result = DBselect(
						'SELECT '.implode(',', $sql_select).
						' FROM '.$sql_from.
						' WHERE '.dbConditionInt('itemid', $itemids).
							' AND clock BETWEEN '.$_time_from.' AND '.$time_to.
						' GROUP BY '.implode(',', $sql_group_by)
					);

					while (($row = DBfetch($sql_result)) !== false) {
						$result[$row['itemid']]['source'] = $source;
						$result[$row['itemid']]['data'][] = $row;
					}
				}
			}

			return $result;
		}

	/**
	 * History-source-only ES implementation: 100 -> avg, 101 -> value_count on
	 * the value field. Any ES failure returns an empty result set for the
	 * affected items instead of erroring the whole widget.
	 */
	private static function fromElasticsearch(array $items, int $time_from, int $time_to, int $function,
			int $interval): array {
		try {
			$terms = [];

			foreach ($items as $item) {
				$terms[$item['value_type']][] = $item['itemid'];
			}

			$aggs = ['clock' => ['max' => ['field' => 'clock']]];

			switch ($function) {
				case CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT:
					$aggs['value'] = ['value_count' => ['field' => 'value']];
					break;
				case CWidgetFieldDataSet::AGGREGATE_SUMAVG:
					$aggs['value'] = ['avg' => ['field' => 'value']];
					break;
			}

			$query = [
				'aggs' => [
					'group_by_itemid' => [
						'terms' => [
							// Assure that aggregations for all terms are returned.
							'size' => count($items),
							'field' => 'itemid'
						]
					]
				],
				'size' => 0
			];

			// Clock value is divided by 1000 as it is stored as milliseconds.
			$formula = "doc['clock'].value.getMillis()/1000-doc['clock'].value.getMillis()/1000%params.interval";

			$query['aggs']['group_by_itemid']['aggs'] = [
				'group_by_script' => [
					'terms' => [
						'size' => (($time_to - $time_from) / $interval) + 1,
						'script' => [
							'inline' => $formula,
							'params' => [
								'interval' => $interval
							]
						]
					],
					'aggs' => $aggs
				]
			];

			$results = [];

			foreach (Manager::History()->getElasticsearchEndpoints(array_keys($terms)) as $type => $endpoint) {
				$query['query']['bool']['must'] = [
					[
						'terms' => [
							'itemid' => $terms[$type]
						]
					],
					[
						'range' => [
							'clock' => [
								// ES 8 parses bare numeric date-range bounds as epoch_millis (ES 7
								// used the field's format); name the stored format explicitly. The
								// equivalent core constant exists on the 8.0 core only.
								'format' => 'epoch_second',
								'gte' => $time_from,
								'lte' => $time_to
							]
						]
					]
				];

				$data = CElasticsearchHelper::query('POST', $endpoint, $query);

				foreach ($data['group_by_itemid']['buckets'] as $item) {
					if (!is_array($item['group_by_script']) || !array_key_exists('buckets', $item['group_by_script'])
							|| !is_array($item['group_by_script']['buckets'])) {
						continue;
					}

					foreach ($item['group_by_script']['buckets'] as $point) {
						$value = null;

						if (array_key_exists('value', $point)) {
							// Percentiles aggregation (keyed=false) returns values[0].value;
							// the scalar aggregations return value directly.
							$value = array_key_exists('values', $point['value'])
								? ($point['value']['values'][0]['value'] ?? null)
								: $point['value']['value'];
						}

						$results[$item['key']]['data'][] = [
							'itemid' => $item['key'],
							'tick' => (int) $point['key'],
							'num' => $point['doc_count'],
							'clock' => (int) $point['clock']['value_as_string'],
							'value' => $value
						];
					}

					if (array_key_exists($item['key'], $results)) {
						$results[$item['key']]['source'] = 'history';
					}
				}
			}

			return $results;
		}
		catch (Exception $e) {
			return [];
		}
	}
}
