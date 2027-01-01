<?php declare(strict_types = 0);
namespace Modules\RMESvgGraph\Includes;

use API,
	CArrayHelper,
	CColorPicker,
	CGraphHelper,
	CSvgGraph,
	CHousekeepingHelper,
	CMacrosResolverHelper,
	CMathHelper,
	CNumberParser,
	CParser,
	CQueryParser,
	CSeverityHelper,
	CSimpleIntervalParser,
	DB,
	Exception,
	Manager;

use Zabbix\Widgets\CWidgetField;

use Modules\RMESvgGraph\Actions\{
	WidgetView
};

/**
 * Class calculates graph data and makes SVG graph.
 *
 * Fork provenance: upstream baseline ui/widgets/svggraph/includes/
 * CSvgGraphHelper.php (Zabbix 7.4.15). KEPT as a fork — this is the module's
 * main feature layer. Deltas vs upstream:
 *  - broadcast-fed per-dataset Item filter (ITEMIDS pushed into Item.get /
 *    TAGS merged into item_tags) with item_filter_required gating;
 *  - module-owned aggregate functions sumOfAvg/itemCount (fetched via
 *    CExtendedAggregates, combined in the aggregation tick walk);
 *  - aggregate-by-item-name grouping (GRAPH_AGGREGATE_BY_NAME) with
 *    post-merge recoloring;
 *  - formula datasets (DATASET_TYPE_FORMULA, CGraphFormulaEvaluator);
 *  - zero suppression (suppressZeros), per-dataset custom multiplier and
 *    displayed-metrics limit;
 *  - right-side legend placement sizing (see RMECSvgGraphLegend);
 *  - bar tick snapping in the aggregation walk;
 *  - sortSeriesByClock() ordering guarantee on every history fetch.
 */
class RMECSvgGraphHelper {

	// Stacking engine switch. true = line/staircase stacking happens in the
	// widget JS from the raw client_render points (the server draws those
	// metrics unstacked and flags the payload with client_stacking); false =
	// stock behavior, CSvgGraph stacks server-side. Server-side stacking
	// interpolates every earlier metric's clocks into each later metric's
	// area (calculateStackedFragment splices a shared surface), so its
	// output grows quadratically with series count; the client engine snaps
	// clocks to the pixel grid and stays linear. Stacked BARS are always
	// server-side (per-clock stacking, no surface, no blowup).
	public const CLIENT_STACKING = true;

	// Safety cap on raw string/text/log rows fetched per item for formula
	// counting functions. Hitting it keeps the newest rows, and the cut is
	// reported on the widget face - never silently.
	private const FORMULA_STRING_ROW_CAP = 50000;

	/**
	 * Per-item chronological sort of a history-manager result set. Stock
	 * getGraphAggregationByWidthFromSql only gained its ORDER BY itemid,i
	 * between 7.4.0 and 7.4.9 (CHistoryManager.php:1143 in 7.4.9+; absent in
	 * 7.4.0), and getAggregationByIntervalFromSql has NO ORDER BY in any
	 * 7.4.x — apparent ordering there is an optimizer accident. The module
	 * runs across 7.4.x hosts, so sort module-side instead of trusting the
	 * host: consumers (the sumOfAvg tick walk in particular) require
	 * monotonic clocks.
	 */
	private static function sortSeriesByClock(array $results): array {
		foreach ($results as &$series) {
			if (array_key_exists('data', $series) && is_array($series['data'])) {
				usort($series['data'],
					static fn(array $a, array $b): int => $a['clock'] <=> $b['clock']
				);
			}
		}
		unset($series);

		return $results;
	}

	/**
	 * Calculate graph data and draw SVG graph based on given graph configuration.
	 *
	 * @param array  $options                      Options for graph.
	 *        array  $options['data_sets']         Graph data set options.
	 *        int    $options['data_source']       Data source of graph.
	 *        array  $options['time_period']       Graph time period used.
	 *        bool   $options['fix_time_period']   Whether to keep time period fixed.
	 *        array  $options['left_y_axis']       Options for graph left Y axis.
	 *        array  $options['right_y_axis']      Options for graph right Y axis.
	 *        array  $options['x_axis']            Options for graph X axis.
	 *        array  $options['legend']            Options for graph legend.
	 *        int    $options['legend_lines']      Number of lines in the legend.
	 *        array  $options['problems']          Graph problems options.
	 *        array  $options['overrides']         Graph override options.
	 *
	 * @param int $width
	 * @param int $height
	 *
	 * @throws Exception
	 *
	 * @return array
	 */
	public static function get(array $options, int $width, int $height): array {
		$metrics = [];
		$errors = [];
		$show_hostnames = $options['displaying']['show_hostnames'] != SVG_GRAPH_LABELS_IN_HOSTNAMES_HIDE;

		// Find which metrics will be shown in graph and calculate time periods and display options.
		self::getMetricsPattern($metrics, $options['data_sets'], $options['templateid'], $options['override_hostid']);
		self::getMetricsItems($metrics, $options['data_sets'], $options['templateid'], $options['override_hostid']);

		if ($options['displaying']['show_hostnames'] == SVG_GRAPH_LABELS_IN_HOSTNAMES_AUTO) {
			$show_hostnames = self::hasMetricsMultipleHosts($metrics);
		}
		$start_metric_count = count($metrics);
		CGraphHelper::calculateMetricsDelay($metrics);
		self::sortByDataset($metrics);
		// Apply overrides for previously selected $metrics.
		self::applyOverrides($metrics, $options['templateid'], $options['override_hostid'], $options['overrides']);
		// Apply time periods for each $metric, based on graph/dashboard time as well as metric level time shifts.
		self::getTimePeriods($metrics, $options['time_period']);
		// Find what data source (history or trends) will be used for each metric.
		self::getGraphDataSource($metrics, $errors, $options['data_source'], $width);

		// The display cap needs only dataset config, so without zero
		// suppression it can prune BEFORE the history fetch - over-cap pattern
		// matches would otherwise fetch aggregation data just to be discarded.
		// With suppression ON, zeroness is only knowable post-fetch; the late
		// prune below then does the real work.
		if ($options['displaying']['show_suppress_zero_values'] != SVG_GRAPH_SUPPRESS_ZEROS_TRUE) {
			self::limitMetricsDisplayed($metrics, $options);
		}

		// Load Data for each metric.
		self::getMetricsData($metrics, $width, $show_hostnames);
		// Additional data processing for items with the preprocessing step "Discard unchanged".
		self::populateValuesBetweenHeartbeats($metrics, $width);
		// Load aggregated Data for each dataset.
		self::getMetricsAggregatedData($metrics, $width, $options['data_sets'],
			$options['legend']['show_aggregation'], $show_hostnames, $errors
		);

		// Custom multiplier BEFORE the formula stage: {$DSn} must read the
		// values the sibling dataset draws, not its raw values. Formula
		// metrics apply their own multiplier at emission (getMetricsFormula).
		self::applyCustomMultiplier($metrics);

		// DATASET_TYPE_FORMULA - one synthetic metric per formula dataset,
		// evaluated per display tick over pre-fetched operand history. Runs
		// after the real-item pipeline so it can emit an already-populated
		// metric (name/units/points) that everything downstream treats like
		// any other. Bumps $start_metric_count so appended formula lines don't
		// spuriously trip reselectColors().
		$start_metric_count += self::getMetricsFormula($metrics, $errors, $options['data_sets'],
			$options['time_period'], $options['data_source'], $width, $options['templateid'],
			$options['override_hostid']
		);

		// Reset unused Y-scale axes and apply static axis units. Deferred to
		// here (after overrides + formula append) so an axis whose only
		// occupant is a formula line still counts as used, and so a static
		// axis unit overrides the formula's own Units field for that line's
		// hintbox the same way it does for real items.
		self::resetUnusedAxes($metrics, $options['axes']);
		self::applyUnits($metrics, $options['axes']);

		/*
		Begin overrides do not come from Zabbix
		*/
		self::suppressZeros($metrics, $options['displaying']);
		self::limitMetricsDisplayed($metrics, $options);

		if ($start_metric_count != count($metrics)) {
			self::reselectColors($metrics);
		}

		self::updateSingleDataSetColors($metrics);

		$legend = self::getLegend($metrics, $options['legend'] + ['time_period' => $options['time_period']]);

		// Legend placement. Bottom (default) subtracts height; Right subtracts
		// width. The right-side legend takes ~25% of the container (min 160px) and
		// fills the full height with vertical scroll (see widget.css .legend-position-right).
		// TODO: expose the width fraction as a configurable field.
		$legend_position = $options['legend']['legend_position'] ?? WidgetForm::LEGEND_POSITION_BOTTOM;

		if ($legend !== null && $legend_position == WidgetForm::LEGEND_POSITION_RIGHT) {
			$pct = max(WidgetForm::LEGEND_WIDTH_PCT_MIN,
				min(WidgetForm::LEGEND_WIDTH_PCT_MAX,
					(int) ($options['legend']['legend_width_pct'] ?? WidgetForm::LEGEND_WIDTH_PCT_DEFAULT)
				)
			);
			$legend_width = max(160, (int) round($width * $pct / 100));
			// Keep at least a sliver for the graph on very narrow containers.
			$legend_width = min($legend_width, max(0, $width - 80));
			$svg_width = max(0, $width - $legend_width);
			$svg_height = $height;
		}
		else {
			$svg_width = $width;
			$svg_height = max(0, $height - ($legend !== null ? $legend->getHeight() : 0));
		}

		// Negate-last: everything above reads raw-signed values; everything
		// below consumes drawn geometry.
		self::applyInvertValues($metrics);

		// Capture the simple-trigger list so the raw threshold values can be
		// exported to the client for repositioning on rescale.
		$simple_triggers = self::getSimpleTriggers($metrics, $options['displaying']);

		// Client stacking engine: hand CSvgGraph an unstacked copy of the
		// line/staircase stacked metrics (cheap linear frame, real per-metric
		// paths) and let the widget JS stack from the client_render points.
		// $metrics keeps the real flags - the exporter and everything above
		// (simple triggers, percentile exclusions) must see them.
		$client_stacking = false;
		$graph_metrics = $metrics;

		if (self::CLIENT_STACKING) {
			foreach ($graph_metrics as &$graph_metric) {
				if ($graph_metric['options']['stacked'] == SVG_GRAPH_STACKED_ON
						&& in_array($graph_metric['options']['type'],
							[SVG_GRAPH_TYPE_LINE, SVG_GRAPH_TYPE_STAIRCASE])) {
					$graph_metric['options']['stacked'] = SVG_GRAPH_STACKED_OFF;
					$client_stacking = true;
				}
			}
			unset($graph_metric);
		}

		// The 8.0 core CSvgGraph copies 'itemids' unconditionally and stamps it
		// as data-itemids on drawn groups; the 7.4 core ignores the key. Same
		// values as 8.0 setMetricsItemidsForBroadcasting (CSvgGraphHelper.php:1355).
		foreach ($graph_metrics as &$graph_metric) {
			if (!array_key_exists('itemids', $graph_metric)) {
				$graph_metric['itemids'] = self::metricItemids($graph_metric);
			}

			// The 7.4 CSvgGraph path loop treats every point key as a value
			// type, so the synthetic edge-point marker must not reach it (the
			// 8.0 renderer would skip the key, but one pipeline serves both
			// cores). $metrics keeps the marker for the client-render export;
			// non-hoverability is enforced by the widget JS from that payload.
			foreach ($graph_metric['points'] ?? [] as &$graph_point) {
				if (is_array($graph_point)) {
					unset($graph_point['synthetic']);
				}
			}
			unset($graph_point);
		}
		unset($graph_metric);

		// Stock CSvgGraph: the old vendored copy's only delta was a dead
		// show_suppress_zero_values assignment (suppression happens in
		// suppressZeros() at the data layer); the extra 'displaying' keys in
		// $options are ignored by the stock constructor.
		$graph = (new CSvgGraph([
			'displaying' => $options['displaying'],
			'time_period' => $options['time_period'],
			'axes' => $options['axes']
		]))
			->setSize($svg_width, $svg_height)
			->addMetrics($graph_metrics)
			->addSimpleTriggers($simple_triggers)
			->addProblems(self::getProblems($metrics, $options['problems'], $options['time_period'],
				$options['templateid'], $options['override_hostid'])
			)
			->draw();

		if (!$options['fix_time_period']) {
			$graph->addSBox();
		}

		// Add mouse following helper line.
		$graph->addHelper();

		return [
			'svg' => $graph,
			'legend' => $legend ?? '',
			'data' => [
				'dims' => [
					'x' => $graph->getCanvasX(),
					'y' => $graph->getCanvasY(),
					'w' => $graph->getCanvasWidth(),
					'h' => $graph->getCanvasHeight()
				],
				'spp' => $graph->getCanvasWidth() === 0
					? 0
					: ($options['time_period']['time_to'] - $options['time_period']['time_from'])
						/ $graph->getCanvasWidth(),
				// Raw metric payload for client-side (D3) re-rendering. Everything the
				// browser needs to recompute Y domain, redraw <path d>, and rebuild axis ticks
				// without another round-trip.
				'client_render' => ['client_stacking' => $client_stacking ? 1 : 0]
					+ self::exportClientRenderPayload($metrics, $options, $simple_triggers,
						self::readResolvedDomain($graph, 'left'), self::readResolvedDomain($graph, 'right')
					)
			],
			'errors' => $errors
		];
	}

	/**
	 * Build the compact payload consumed by CWidgetSvgGraph on the client for
	 * instantaneous axis rescale / path redraw.
	 *
	 * Points are emitted as a flat [[clock, avg, min, max], ...] array (min/max may be
	 * null if not available), sorted by clock. This is derived from exactly the same
	 * $metrics structure that stock \CSvgGraph::addMetrics() consumes, so the client
	 * sees the same data the server drew.
	 */
	/**
	 * Resolved left-axis domain read-back (THRESHOLDS-DESIGN.md §6).
	 *
	 * Stock CSvgGraph keeps the FINAL post-rounding domain in the private
	 * properties left_y_min / left_y_max (both the linear and log branches of
	 * the scale calculation overwrite those same properties after draw();
	 * CSvgGraph.php:981-991 in the 7.4 line this module pins to). The only
	 * public getters are canvas geometry, so this is a deliberate
	 * stock-compat ReflectionProperty read — NOT a fork.
	 *
	 * Failure mode: if a property is missing or reflection fails (future
	 * upgrade), return null — the client degrades thresholds to HIDDEN and
	 * disables threshold recoloring for the frame (no lines-hidden-but-stale-
	 * gradient half state); never fatal. The frame-0 / server-rendered regime
	 * consumes this domain; client re-render passes recompute their own
	 * domain per pass (INV-TH-2: values on the wire, never pixels).
	 */
	private static function readResolvedDomain(\CSvgGraph $graph, string $side): ?array {
		try {
			$min = new \ReflectionProperty(\CSvgGraph::class, $side.'_y_min');
			$max = new \ReflectionProperty(\CSvgGraph::class, $side.'_y_max');
			// PHP 8.0 (still supported by Zabbix 7.0) needs this;
			// 8.1+ ignores it, 8.5 deprecates it.
			if (PHP_VERSION_ID < 80100) {
				$min->setAccessible(true);
				$max->setAccessible(true);
			}

			$min_value = $min->getValue($graph);
			$max_value = $max->getValue($graph);

			if (!is_numeric($min_value) || !is_numeric($max_value) || (float) $min_value >= (float) $max_value) {
				return null;
			}

			return ['min' => (float) $min_value, 'max' => (float) $max_value];
		}
		catch (\Throwable $e) {
			// Degrade silently (debug-visible only): thresholds hidden for the frame.
			if (defined('ZBX_DEBUG') && ZBX_DEBUG) {
				error_log('RMESvgGraph: '.$side.'-domain read-back failed: '.$e->getMessage());
			}

			return null;
		}
	}

	private static function exportClientRenderPayload(array $metrics, array $options,
			array $simple_triggers = [], ?array $left_domain = null, ?array $right_domain = null): array {
		$out_metrics = [];

		foreach ($metrics as $index => $metric) {
			$opts = $metric['options'];

			$type = (int) ($opts['type'] ?? SVG_GRAPH_TYPE_LINE);
			$mdf  = (int) ($opts['missingdatafunc'] ?? SVG_GRAPH_MISSING_DATA_CONNECTED);

			// Guarantee clock order: the non-aggregated fetch path does not ksort(),
			// and mixed history/trends groups can interleave. Out-of-order points
			// would give the client a non-monotonic path and break hintbox lookup.
			$raw_points = $metric['points'] ?? [];
			ksort($raw_points, SORT_NUMERIC);

			// Apply the same gap detector the server uses so the client sees the
			// same split markers (NONE -> null sentinel, TREAT_AS_0 -> zero pads,
			// LAST_KNOWN -> hold pad). CONNECTED is the identity, and points/bar
			// datasets do not participate (matches CSvgGraph::applyMissingDataFunc).
			$pad_clocks = [];
			if ($raw_points
					&& ($type === SVG_GRAPH_TYPE_LINE || $type === SVG_GRAPH_TYPE_STAIRCASE)
					&& $mdf != SVG_GRAPH_MISSING_DATA_CONNECTED) {
				$pads = CSvgGraph::getMissingData($raw_points, $mdf);
				// Flag the synthetic pads for the client: they sit only seconds
				// from the gap-edge sample (gap_interval, CSvgGraph.php:382), so
				// the stacked fold's per-column averaging would erase them.
				foreach ($pads as $clock => $pad) {
					if ($pad !== null && !array_key_exists($clock, $raw_points)) {
						$pad_clocks[$clock] = true;
					}
				}
				$raw_points += $pads;
				ksort($raw_points, SORT_NUMERIC);
			}

			// Split into parts on null sentinels (mirrors CSvgGraph::recalculatePoints).
			$parts = [];
			$part = [];
			foreach ($raw_points as $clock => $point) {
				if ($point === null) {
					if ($part) {
						$parts[] = $part;
						$part = [];
					}
					continue;
				}
				$avg = $point['avg'] ?? ($point['max'] ?? ($point['min'] ?? null));
				if ($avg === null) {
					continue;
				}
				$p = [
					(int) $clock,
					(float) $avg,
					isset($point['min']) ? (float) $point['min'] : null,
					isset($point['max']) ? (float) $point['max'] : null
				];
				if (isset($pad_clocks[$clock])) {
					// p[4] = 1: missing-data pad, not a measured sample.
					// (Checked first: a LAST_KNOWN pad cloned from a synthetic
					// edge point inherits its marker but stays a pad.)
					$p[] = 1;
				}
				elseif (isset($point['synthetic'])) {
					// p[4] = 2: synthetic edge point - drawn so the line
					// reaches the window edge, but not a measured sample and
					// never a hover/hintbox row.
					$p[] = 2;
				}
				$part[] = $p;
			}
			if ($part) {
				$parts[] = $part;
			}

			// Backing items for the legend quick-action menu: one entry for a
			// plain metric, the full (capped) list for an aggregated metric.
			// items_total tells the client when the cap cut the list.
			$menu_items = [];
			if (!empty($metric['items'])) {
				foreach ($metric['items'] as $it) {
					$menu_items[] = [
						'itemid' => $it['itemid'] ?? null,
						'hostid' => $it['hosts'][0]['hostid'] ?? '',
						'key'    => $it['key_'] ?? '',
						'host'   => $it['hosts'][0]['name'] ?? '',
						'name'   => $it['name_resolved'] ?? ($it['name'] ?? '')
					];
				}
			}
			elseif (!empty($metric['itemid'])) {
				// The guard skips a formula line that resolved no operands
				// (itemid stays 0): there is no citem to offer actions for.
				// Formula lines with operands carry 'items' and never get here.
				$menu_items[] = [
					'itemid' => $metric['itemid'],
					'hostid' => $metric['hosts'][0]['hostid'] ?? '',
					'key'    => $metric['key_'] ?? '',
					'host'   => $metric['hosts'][0]['name'] ?? '',
					'name'   => $metric['name_resolved'] ?? ($metric['name'] ?? '')
				];
			}

			$out_metrics[] = [
				'index'       => $index,
				'itemid'      => $metric['itemid'] ?? null,
				// Broadcast identity, uncapped (the 'items' menu list below is
				// capped at 500; broadcast and DOM stamping must not be).
				'itemids'     => self::metricItemids($metric),
				'items'       => array_slice($menu_items, 0, 500),
				'items_total' => count($menu_items),
				'name'        => $metric['name'] ?? '',
				'units'       => $metric['units'] ?? '',
				'data_set'    => $metric['data_set'] ?? 0,
				'axisy'       => (int) ($opts['axisy'] ?? GRAPH_YAXIS_SIDE_LEFT),
				// Points below are drawn (negated) values; the display seam
				// re-negates wherever a value is shown.
				'invert'      => ($opts['invert_values'] ?? CWidgetFieldDataSet::INVERT_VALUES_OFF)
					== CWidgetFieldDataSet::INVERT_VALUES_ON ? 1 : 0,
				'type'        => $type,
				'stacked'     => (int) ($opts['stacked'] ?? 0),
				'color'       => $opts['color'] ?? '',
				'timeshift'   => (int) ($opts['timeshift'] ?? 0),
				'missingdatafunc' => $mdf,
				'approximation' => (int) ($opts['approximation'] ?? APPROXIMATION_AVG),
				// Per-dataset "Color by thresholds" (THRESHOLDS-DESIGN.md §5).
				// Honored client-side for left-axis, non-stacked metrics only;
				// silently ignored otherwise.
				'threshold_coloring' => (int) ($opts['threshold_coloring'] ?? 0),
				// Array of parts; each part is [[clock, avg, min, max], ...].
				'points'      => $parts
			];
		}

		// Simple-trigger thresholds so the client can move each
		// g.svg-graph-simple-trigger-<index>-<axisy> to yScale(value) on rescale.
		// Index MUST match the array order fed to CSvgGraph::addSimpleTriggers()
		// because that becomes the DOM class suffix (see drawSimpleTriggers()).
		$out_triggers = [];
		foreach ($simple_triggers as $index => $t) {
			$out_triggers[] = [
				'index' => (int) $index,
				'axisy' => (int) $t['axisy'],
				'value' => (float) $t['value']
			];
		}

		return [
			'metrics' => $out_metrics,
			'simple_triggers' => $out_triggers,
			'time_from' => (int) $options['time_period']['time_from'],
			'time_to' => (int) $options['time_period']['time_to'],
			'legend' => [
				'position' => (int) ($options['legend']['legend_position'] ?? WidgetForm::LEGEND_POSITION_BOTTOM),
				'width_pct' => (int) ($options['legend']['legend_width_pct'] ?? WidgetForm::LEGEND_WIDTH_PCT_DEFAULT),
				'POSITION_RIGHT' => WidgetForm::LEGEND_POSITION_RIGHT
			],
			// Server-RESOLVED axis domains (post-rounding; see
			// readResolvedDomain). null => threshold engine degrades to hidden
			// in the server-rendered regime. right_domain is consumed only when
			// the config-declared threshold axis binding is RIGHT (every
			// dataset assigned to the right axis).
			'left_domain' => $left_domain,
			'right_domain' => $right_domain,
			'axes' => [
				'left' => [
					'show'  => (bool) $options['axes']['show_left_y_axis'],
					'scale' => (int) $options['axes']['left_y_scale'],
					'min'   => $options['axes']['left_y_min'],
					'max'   => $options['axes']['left_y_max'],
					'units' => $options['axes']['left_y_units'],
					// Axis labels render as absolute values (8.0 Unsigned option;
					// calculateGraphScaleValues abs()es at format time).
					'unsigned' => (bool) $options['axes']['left_y_unsigned'],
					// Percentile % to compute over visible non-stacked metrics on
					// this axis, or null when disabled (see CSvgGraph::drawPercentiles).
					'percentile' => ($options['displaying']['show_percentile_left']
							&& $options['displaying']['percentile_left_value'] > 0)
						? (float) $options['displaying']['percentile_left_value']
						: null
				],
				'right' => [
					'show'  => (bool) $options['axes']['show_right_y_axis'],
					'scale' => (int) $options['axes']['right_y_scale'],
					'min'   => $options['axes']['right_y_min'],
					'max'   => $options['axes']['right_y_max'],
					'units' => $options['axes']['right_y_units'],
					'unsigned' => (bool) $options['axes']['right_y_unsigned'],
					'percentile' => ($options['displaying']['show_percentile_right']
							&& $options['displaying']['percentile_right_value'] > 0)
						? (float) $options['displaying']['percentile_right_value']
						: null
				]
			],
			// Numeric constants the JS needs so it does not hard-code magic numbers.
			'const' => [
				'GRAPH_YAXIS_SIDE_LEFT' => GRAPH_YAXIS_SIDE_LEFT,
				'GRAPH_YAXIS_SIDE_RIGHT' => GRAPH_YAXIS_SIDE_RIGHT,
				'SVG_GRAPH_TYPE_LINE' => SVG_GRAPH_TYPE_LINE,
				'SVG_GRAPH_TYPE_POINTS' => SVG_GRAPH_TYPE_POINTS,
				'SVG_GRAPH_TYPE_STAIRCASE' => SVG_GRAPH_TYPE_STAIRCASE,
				'SVG_GRAPH_TYPE_BAR' => SVG_GRAPH_TYPE_BAR,
				'SVG_GRAPH_STACKED_ON' => SVG_GRAPH_STACKED_ON,
				'SVG_GRAPH_AXIS_SCALE_LOGARITHMIC' => SVG_GRAPH_AXIS_SCALE_LOGARITHMIC,
				'APPROXIMATION_MIN' => APPROXIMATION_MIN,
				'APPROXIMATION_AVG' => APPROXIMATION_AVG,
				'APPROXIMATION_MAX' => APPROXIMATION_MAX,
				'APPROXIMATION_ALL' => APPROXIMATION_ALL
			]
		];
	}

	/**
	 * Scale every point of every metric by its dataset's custom multiplier.
	 * 0, 1, '' and null mean "no multiplier" ('' is the field default; loose
	 * compare folds '1'/'1.0' onto 1).
	 */
	private static function applyCustomMultiplier(array &$metrics): void {
		foreach ($metrics as &$metric) {
			$multiplier = $metric['options']['custom_multiplier'] ?? null;

			if (in_array($multiplier, [0, 1, null, ''], false) || !is_numeric($multiplier)) {
				continue;
			}

			foreach ($metric['points'] as &$point) {
				foreach ($point as $key => &$value) {
					if ($key === 'synthetic') {
						continue;
					}

					$value = $value * $multiplier;
				}
				unset($value);
			}
			unset($point);
		}
		unset($metric);
	}

	/**
	 * Negate the drawn series of every invert_values dataset (presentation-only
	 * inversion, Zabbix 8.0 parity). MUST run last in the value pipeline: after
	 * the custom multiplier, formula evaluation, legend stats and rate totals
	 * (those all read raw-signed values), and before every consumer of drawn
	 * geometry - CSvgGraph, the client_render export, the domain read-back.
	 * Displayed values are re-negated at the client display seam.
	 */
	private static function applyInvertValues(array &$metrics): void {
		foreach ($metrics as &$metric) {
			if (($metric['options']['invert_values'] ?? CWidgetFieldDataSet::INVERT_VALUES_OFF)
					!= CWidgetFieldDataSet::INVERT_VALUES_ON) {
				continue;
			}

			foreach ($metric['points'] as &$point) {
				foreach ($point as $key => &$value) {
					if ($key === 'synthetic') {
						continue;
					}

					$value = -$value;
				}
				unset($value);
			}
			unset($point);
		}
		unset($metric);
	}

	private static function suppressZeros(array &$metrics, array $display_options): void {
		if ($display_options['show_suppress_zero_values'] == SVG_GRAPH_SUPPRESS_ZEROS_TRUE) {
			foreach ($metrics as $data => $metric) {
				// A metric with no samples is "no data", not "all zero" - keep
				// it so the legend still shows the series as no-data.
				if (!$metric['points']) {
					continue;
				}

				$all_zero = true;

				switch ($metric['options']['approximation']) {
					case APPROXIMATION_MIN:
						$approx = 'min';
						break;
					case APPROXIMATION_MAX:
						$approx = 'max';
						break;
					default:
						$approx = 'avg';
				}

				foreach ($metric['points'] as $point) {
					if (array_key_exists($approx, $point)) {
						if ($point[$approx] != 0 && $point[$approx] != 0.0) {
							$all_zero = false;
							break;
						}
					}
				}
				if ($all_zero) {
					unset($metrics[$data]);
				}
			}
		}
	}

	private static function limitMetricsDisplayed(array &$metrics, array $options): void {
		foreach ($options['data_sets'] as $index => &$data_set) {
			$reduce = false;

			if ($data_set['stacked'] == SVG_GRAPH_STACKED_ON &&
					($data_set['aggregate_function'] == AGGREGATE_NONE ||
					($data_set['aggregate_function'] != AGGREGATE_NONE &&
					($data_set['aggregate_grouping'] == GRAPH_AGGREGATE_BY_ITEM || $data_set['aggregate_grouping'] == CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME)))
				) {
				$max_metrics = (SVG_GRAPH_MAX_NUMBER_OF_METRICS <= 50)
					? SVG_GRAPH_MAX_NUMBER_OF_METRICS
					: 50;
				$reduce = true;
			}
			elseif ($data_set['aggregate_function'] == AGGREGATE_NONE ||
					($data_set['aggregate_function'] != AGGREGATE_NONE &&
					($data_set['aggregate_grouping'] == GRAPH_AGGREGATE_BY_ITEM || $data_set['aggregate_grouping'] == CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME))
				) {
				$max_metrics = (SVG_GRAPH_MAX_NUMBER_OF_METRICS <= 100)
					? SVG_GRAPH_MAX_NUMBER_OF_METRICS
					: 100;
				$reduce = true;
			}

			if ($reduce) {
				foreach ($metrics as $mindex => $metric) {
					if ($metric['data_set'] == $index) {
						if ($max_metrics <= 0) {
							unset($metrics[$mindex]);
						}
						$max_metrics--;
					}
				}
			}
		}
	}

	private static function reselectColors(array &$metrics): void {
		$metrics_by_dataset = [];

		foreach ($metrics as $key => $metric) {
			if (array_key_exists('has_palette', $metric) && $metric['has_palette']) {
				$data_set_id = $metric['data_set'];
				if (!isset($metrics_by_dataset[$data_set_id])) {
					$metrics_by_dataset[$data_set_id] = [
						'palette' => $metric['options']['color_palette'],
						'keys' => []
					];
				}
				$metrics_by_dataset[$data_set_id]['keys'][] = $key;
			}
		}

		foreach ($metrics_by_dataset as $data_set_id => $dataset_info) {
			$count = count($dataset_info['keys']);
			$palette_row = CColorPicker::PALETTE_COLORS[$dataset_info['palette']];
			$palette_size = count($palette_row);

			// Use count to determine hop size (coprime with 18 ensures all colors used)
			$hop_sizes = [5, 7, 11, 13, 17];
			$hop_size = $hop_sizes[$count % count($hop_sizes)];

			// Starting offset based on count
			$start_offset = ($count * 3) % $palette_size; // Multiply by 3 for more variation

			// Generate colors - this will cycle through ALL palette colors
			$colors = [];
			$position = $start_offset;
			for ($i = 0; $i < $count; $i++) {
				$colors[] = '#' . $palette_row[$position];
				$position = ($position + $hop_size) % $palette_size;
			}

			foreach ($dataset_info['keys'] as $index => $metric_key) {
				$metrics[$metric_key]['options']['color'] = $colors[$index];
			}
		}
	}

	private static function updateSingleDataSetColors(array &$metrics): void {
		// Count entries per data_set (only for DATASET_TYPE_SINGLE_ITEM)
		$dataSetCounts = [];
		foreach ($metrics as $metric) {
			if (isset($metric['data_set'])
					&& isset($metric['options']['dataset_type'])
					&& $metric['options']['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM) {
				$dataSet = $metric['data_set'];
				if (!isset($dataSetCounts[$dataSet])) {
					$dataSetCounts[$dataSet] = 0;
				}
				$dataSetCounts[$dataSet]++;
			}
		}

		// Update colors for single-entry data_sets
		foreach ($metrics as &$metric) {
			if (isset($metric['data_set'])
					&& isset($metric['options']['dataset_type'])
					&& $metric['options']['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM) {
				$dataSet = $metric['data_set'];

				// Check if this data_set has only one entry
				if (isset($dataSetCounts[$dataSet]) && $dataSetCounts[$dataSet] === 1) {
					// Check if original_color exists
					if (isset($metric['options']['original_color'])) {
						$metric['options']['color'] = $metric['options']['original_color'];
					}
				}
			}
		}
	}

	private static function getMetricsPattern(array &$metrics, array $data_sets, string $templateid,
			string $override_hostid): void {
		$max_metrics = SVG_GRAPH_MAX_NUMBER_OF_METRICS;

		foreach ($data_sets as $index => $data_set) {
			if ($data_set['dataset_type'] != CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM) {
				continue;
			}

			// Items are still required; the host scope is optional (any of
			// {Host groups, host pattern, Host tags, Override host} may
			// supply it). With no scope at all the Host()->get() below is
			// skipped, hostids stays unset, and the dataset yields nothing.
			if (!$data_set['items']) {
				continue;
			}

			if ($max_metrics == 0) {
				break;
			}

			$resolve_macros = $templateid === '' || $override_hostid !== '';

			// Split any 'key=<key>' entries out of the item-pattern list. When a
			// dataset has BOTH name patterns and key= entries, a single
			// Item()->get() with search[name_resolved]+search[key_] builds
			//   ... AND ((i.key_ LIKE ...) OR (irn.name_resolved_upper LIKE ...))
			// The OR spans the items <-> item_rtname join so MySQL can't drive
			// from either index and falls back to a hostid (or full) scan. Run
			// name and key= as two independent single-field queries and union
			// by itemid instead; each stays on its own index.
			$transformed_keys = [];

			foreach ($data_set['items'] as $i => $item) {
				if (strpos($item, 'key=') === 0) {
					$transformed_keys[] = substr($item, 4);
					unset($data_set['items'][$i]);
				}
			}

			// Per-dataset Item filter: static item_tags always narrow the
			// pattern (Item.get tags/evaltype). The optional broadcast bound
			// to ds.N.itemids.0._reference is applied on top according to
			// item_filter_type:
			//   ITEMIDS -> pushed down into Item.get as an itemids filter
			//              (below), so the API resolves pattern AND broadcast
			//              in one indexed query.
			//   TAGS    -> merge the broadcast's item-tag selection into
			//              item_tags here (replace-by-tag-name) and let
			//              Item.get re-match; itemids in the payload are
			//              intentionally ignored.
			$ds_item_tags = $data_set['item_tags'] ?? [];
			$filter_type = (int) ($data_set['item_filter_type'] ?? CWidgetFieldDataSet::ITEM_FILTER_ITEMIDS);
			$bc = !empty($data_set['itemids'])
				? self::parseBroadcastItemFilter($data_set['itemids'])
				: ['itemids' => null, 'tags' => []];

			// Pre-fetch gate: when the Item filter is marked required and the
			// bound widget currently has no selection (ids null in Itemids
			// mode, no tags in Tags mode), skip this data set entirely so it
			// neither queries nor plots. Mirrors update_item_filter_only on
			// the other broadcast-aware widgets.
			if (!empty($data_set['item_filter_required'])) {
				$has_selection = $filter_type == CWidgetFieldDataSet::ITEM_FILTER_TAGS
					? (bool) $bc['tags']
					: $bc['itemids'] !== null;

				if (!$has_selection) {
					continue;
				}
			}

			if ($filter_type == CWidgetFieldDataSet::ITEM_FILTER_TAGS && $bc['tags']) {
				$override = array_flip(array_column($bc['tags'], 'tag'));
				$ds_item_tags = array_values(array_filter($ds_item_tags,
					static fn(array $t): bool => !array_key_exists($t['tag'], $override)
				));
				foreach ($bc['tags'] as $t) {
					$ds_item_tags[] = $t;
				}
			}

			$name_out    = $resolve_macros ? 'name_resolved' : 'name';
			$name_search = ($resolve_macros && $templateid === '') ? 'name_resolved' : 'name';

			$options = [
				'output' => ['itemid', 'hostid', 'type', 'key_', 'master_itemid', 'delay', 'history', 'trends', 'units',
					'value_type', $name_out
				],
				'selectPreprocessing' => ['type', 'params'],
				'selectHosts' => ['hostid', 'name'],
				'webitems' => true,
				'filter' => [
					'value_type' => [ITEM_VALUE_TYPE_UINT64, ITEM_VALUE_TYPE_FLOAT]
				],
				'searchWildcardsEnabled' => true,
				'searchByAny' => true,
				'sortfield' => 'name',
				'sortorder' => ZBX_SORT_UP,
				'limit' => $max_metrics,
				'preservekeys' => true,
				'skipPermissions' => true
			];

			if ($ds_item_tags) {
				$options['tags'] = $ds_item_tags;
				$options['evaltype'] = $data_set['item_tags_evaltype'] ?? TAG_EVAL_TYPE_AND_OR;
			}

			// Broadcast intersect pushdown (ITEMIDS mode; TAGS mode folded the
			// broadcast into $options['tags'] above): hand the broadcast ids
			// to Item.get so the API resolves pattern-AND-broadcast in one
			// indexed query instead of LIKE-scanning the full pattern result
			// and intersecting in PHP afterwards. Side benefit: $max_metrics
			// now caps the intersected set — before, the name-sort cap applied
			// to the unfiltered pattern result and could silently drop
			// broadcast items. null (no broadcast / clear sentinel /
			// unresolved {_reference}) -> no id filter, full pattern result.
			if ($filter_type == CWidgetFieldDataSet::ITEM_FILTER_ITEMIDS && $bc['itemids'] !== null) {
				$options['itemids'] = $bc['itemids'];
			}

			if ($templateid === '') {
				if ($data_set['override_hostid']) {
					$options['hostids'] = $data_set['override_hostid'];
				}
				else {
					// May arrive as a plain array of ids (resolved broadcast or direct
					// selection) or as a raw {_reference: ...} object (config-form preview
					// before the referred widget has broadcast). Only apply as a filter in
					// the plain-ids case.
					$ds_groupids = ($data_set['groupids']
							&& !array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data_set['groupids']))
						? getSubGroups($data_set['groupids'])
						: null;
					$ds_host_tags = $data_set['host_tags'] ?? [];

					// Host pattern is optional. With no {groups, host pattern,
					// host tags} at all, resolve to nothing rather than every
					// host on the system - the panel stays empty until the user
					// picks at least one scope.
					if ($data_set['hosts'] || $ds_groupids !== null || $ds_host_tags) {
						$hosts = API::Host()->get([
							'output' => [],
							'search' => [
								'name' => $data_set['hosts']
									? self::processPattern($data_set['hosts'])
									: null
							],
							'groupids' => $ds_groupids,
							'evaltype' => $data_set['host_tags_evaltype'] ?? TAG_EVAL_TYPE_AND_OR,
							'tags' => $ds_host_tags ?: null,
							'searchWildcardsEnabled' => true,
							'searchByAny' => true,
							'preservekeys' => true
						]);

						if ($hosts) {
							$options['hostids'] = array_keys($hosts);
						}
					}
				}
			}
			else {
				$options['hostids'] = $override_hostid !== '' ? $override_hostid : $templateid;
			}

			$items = [];

			if (array_key_exists('hostids', $options) && $options['hostids']) {
				if ($data_set['items']) {
					$items = API::Item()->get(
						['search' => [$name_search => self::processPattern($data_set['items'])]] + $options
					);
				}

				if ($transformed_keys) {
					$items += API::Item()->get(['search' => ['key_' => $transformed_keys]] + $options);

					if ($data_set['items']) {
						// Two independently sorted+limited result sets: re-sort so
						// color-by-position downstream stays deterministic, then
						// re-apply the overall cap. Sorted on the output-name field;
						// that only diverges from the single-query 'sortfield' =>
						// 'name' order when a macro changes the display name.
						uasort($items,
							static fn(array $a, array $b): int => strcmp($a[$name_out], $b[$name_out])
						);
						if (count($items) > $max_metrics) {
							$items = array_slice($items, 0, $max_metrics, true);
						}
					}
				}
			}

			if (!$items) {
				continue;
			}

			if ($resolve_macros) {
				$items = CArrayHelper::renameObjectsKeys($items, ['name_resolved' => 'name']);
			}

			unset($data_set['itemids'], $data_set['items']);

			// The bigger transparency level, the less visible the metric is.
			$data_set['transparency'] = 10 - (int)$data_set['transparency'];

			$data_set['timeshift'] = ($data_set['timeshift'] !== '')
				? (int)timeUnitToSeconds($data_set['timeshift'])
				: 0;

			$colors = array_key_exists('color', $data_set)
				? CColorPicker::getColorVariations($data_set['color'], count($items))
				: [];

			$has_palette = !array_key_exists('color', $data_set);

			if ($has_palette) {
				// Generate colors by wrapping around the palette with deterministic randomization
				$palette_row = CColorPicker::PALETTE_COLORS[$data_set['color_palette']];
				$palette_size = count($palette_row);

				// Use count to determine hop size (coprime with 18 ensures all colors used)
				$item_count = count($items);
				$hop_sizes = [5, 7, 11, 13, 17];
				$hop_size = $hop_sizes[$item_count % count($hop_sizes)];

				// Starting offset based on count
				$start_offset = ($item_count * 3) % $palette_size; // Multiply by 3 for more variation

				// Generate colors - this will cycle through ALL palette colors
				$position = $start_offset;
				for ($i = 0; $i < $item_count; $i++) {
					$colors[] = '#' . $palette_row[$position];
					$position = ($position + $hop_size) % $palette_size;
				}
			}

			foreach ($items as $item) {
				$data_set['color'] = array_shift($colors);
				$metrics[] = $item + ['data_set' => $index, 'options' => $data_set, 'has_palette' => $has_palette];
				$max_metrics--;
			}
		}
	}

	/**
	 * Decode a pattern dataset's broadcast-resolved `itemids` into both the
	 * itemid list and the item-tag selection the broadcaster carried.
	 *
	 * DECLARED STRUCTURAL SEAM (family broadcast-receive contract, see
	 * PARITY-LEDGER.md): same semantics as the statustimeline donor
	 * (FOREIGN_REFERENCE_KEY bail, isset-guarded tag loop, '000000'/'0' clear
	 * sentinels in scalar and JSON shapes) behind a graph-shaped structure,
	 * like piechart/histogram declare for their copies.
	 *
	 * Returns
	 * ['itemids' => ?array, 'tags' => array]: itemids === null means "apply no
	 * id filter" (empty, unresolved {_reference}, or '000000'/0 clear-
	 * sentinel only); tags is the union of {tag,value,operator=equals} tuples
	 * found in the '[{"itemid":"..","tags":[{tag,value},..]},..]' wire form.
	 */
	private static function parseBroadcastItemFilter(array $raw): array {
		// getFieldsData() resolves ds.N.itemids.M._reference by assigning the
		// broadcast ARRAY into itemids[M], so each $raw entry here may be a
		// bare scalar, the JSON string, OR a one-level array of either.
		$flat = [];

		foreach ($raw as $entry) {
			if (is_array($entry)) {
				if (array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $entry)) {
					return ['itemids' => null, 'tags' => []];
				}
				foreach ($entry as $v) {
					$flat[] = $v;
				}
			}
			else {
				$flat[] = $entry;
			}
		}

		$ids = [];
		$tags = [];

		foreach ($flat as $entry) {
			if (is_string($entry) && strpos($entry, '[') === 0) {
				$decoded = json_decode($entry, true);
	
				if (!is_array($decoded)) {
					continue;
				}
	
				foreach ($decoded as $obj) {
					if (is_array($obj) && array_key_exists('itemid', $obj) && $obj['itemid'] !== '') {
						$ids[] = (string) $obj['itemid'];
					}
					elseif (is_scalar($obj)) {
						$ids[] = (string) $obj;
					}
	
					if (is_array($obj) && array_key_exists('tags', $obj) && is_array($obj['tags'])) {
						foreach ($obj['tags'] as $t) {
							if (isset($t['tag'])) {
								$tags[] = [
									'tag' => (string) $t['tag'],
									'value' => (string) ($t['value'] ?? ''),
									'operator' => TAG_OPERATOR_EQUAL
								];
							}
						}
					}
				}
			}
			elseif (is_scalar($entry)) {
				$ids[] = (string) $entry;
			}
		}
	
		$ids = array_values(array_unique(array_filter($ids,
			static fn(string $id): bool => $id !== '0' && $id !== '000000'
		)));
	
		return ['itemids' => $ids ?: null, 'tags' => $tags];
	}
	
	private static function getMetricsItems(array &$metrics, array $data_sets, string $templateid,
			string $override_hostid): void {
		$max_metrics = SVG_GRAPH_MAX_NUMBER_OF_METRICS;
	
		foreach ($data_sets as $index => $data_set) {
			if ($data_set['dataset_type'] != CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM) {
				continue;
			}
	
			if (!$data_set['itemids']) {
				continue;
			}
	
			if ($max_metrics == 0) {
				break;
			}
	
			$dataset_override_hostid = null;
	
			if ($templateid === '') {
				if ($data_set['override_hostid']) {
					$dataset_override_hostid = $data_set['override_hostid'][0];
				}
			}
			elseif ($override_hostid !== '') {
				$dataset_override_hostid = $override_hostid;
			}
	
			if ($dataset_override_hostid !== null) {
				$tmp_items = API::Item()->get([
					'output' => ['key_'],
					'itemids' => $data_set['itemids'],
					'webitems' => true,
					'preservekeys' => true
				]);
	
				if ($tmp_items) {
					$keys_index = [];
	
					foreach ($data_set['itemids'] as $item_index => $itemid) {
						if (array_key_exists($itemid, $tmp_items)) {
							$keys_index[$tmp_items[$itemid]['key_']] = $item_index;
						}
					}
	
					$items = API::Item()->get([
						'output' => ['itemid', 'key_'],
						'hostids' => [$dataset_override_hostid],
						'webitems' => true,
						'filter' => [
							'key_' => array_keys($keys_index)
						]
					]);
	
					if (!$items) {
						continue;
					}
	
					$data_set['itemids'] = [];
	
					foreach ($items as $item) {
						$data_set['itemids'][$keys_index[$item['key_']]] = $item['itemid'];
					}
	
					ksort($data_set['itemids']);
				}
			}
	
			$resolve_macros = $templateid === '' || $override_hostid !== '';
	
			$db_items = API::Item()->get([
				'output' => ['itemid', 'hostid', 'type', 'key_', 'master_itemid', 'delay',
					$resolve_macros ? 'name_resolved' : 'name', 'history', 'trends', 'units', 'value_type'
				],
				'selectPreprocessing' => ['type', 'params'],
				'selectHosts' => ['hostid', 'name'],
				'webitems' => true,
				'filter' => [
					'value_type' => [ITEM_VALUE_TYPE_UINT64, ITEM_VALUE_TYPE_FLOAT]
				],
				'itemids' => $data_set['itemids'],
				'preservekeys' => true,
				'limit' => $max_metrics
			]);
	
			if (!$db_items) {
				continue;
			}
	
			// The bigger transparency level, the less visible the metric is.
			$data_set['transparency'] = 10 - (int) $data_set['transparency'];
			$data_set['timeshift'] = ($data_set['timeshift'] !== '')
				? (int) timeUnitToSeconds($data_set['timeshift'])
				: 0;
	
			$itemids = $data_set['itemids'];
			$itemids_index = array_flip($itemids);
	
			unset($data_set['itemids']);
	
			foreach ($itemids as $itemid) {
				if (array_key_exists($itemid, $db_items)) {
					$item = $resolve_macros
						? CArrayHelper::renameKeys($db_items[$itemid], ['name_resolved' => 'name'])
						: $db_items[$itemid];
	
					$metrics[] = $item + [
						'data_set' => $index,
						'options' => [
							'color' => '#'.$data_set['color'][$itemids_index[$itemid]]
						] + $data_set
					];
	
					$max_metrics--;
				}
			}
		}
	}
	
	/**
	 * Resolve, fetch data for and evaluate every DATASET_TYPE_FORMULA dataset,
	 * appending one fully-populated metric per formula. Returns the number of
	 * metrics added.
	 *
	 * The formula uses Zabbix calculated-item syntax (parsed by
	 * CExpressionParser). Item queries inside history functions -
	 *   /host/key, //key, / * /key?[group="..." and tag="..."]
	 * are resolved to real items via API::Item()->get(); their history is
	 * fetched with the same getGraphAggregationByWidth() call the plain-metric
	 * path uses; the expression is then evaluated per display tick by
	 * CGraphFormulaEvaluator.
	 */
	private static function getMetricsFormula(array &$metrics, array &$errors, array $data_sets,
			array $time_period, int $data_source, int $width, string $templateid, string $override_hostid): int {
		$added = 0;
	
		// Cap operand items per query so a bare /*/* doesn't fan out to the
		// whole install. Group-scoped queries stay useful under this cap.
		$per_query_limit = defined('SVG_GRAPH_MAX_NUMBER_OF_METRICS')
			? SVG_GRAPH_MAX_NUMBER_OF_METRICS
			: 250;
	
		foreach ($data_sets as $index => $data_set) {
			if ($data_set['dataset_type'] != CWidgetFieldDataSet::DATASET_TYPE_FORMULA
					|| $data_set['formula'] === '') {
				continue;
			}
	
			$data_set['transparency'] = 10 - (int) $data_set['transparency'];
			$data_set['timeshift'] = ($data_set['timeshift'] !== '')
				? (int) timeUnitToSeconds($data_set['timeshift'])
				: 0;
	
			$tp = $time_period;
			if ($data_set['timeshift'] != 0) {
				$tp['time_from'] += $data_set['timeshift'];
				$tp['time_to']   += $data_set['timeshift'];
			}
	
			// {$MACRO} values substitute into the formula text before parse,
			// the way the server expands user macros in a calculated item.
			// Context: the data set's override host when one is set (host ->
			// template -> global walk), else the global value. Values go in
			// verbatim - a non-numeric value needs its quotes in the formula.
			$formula = $data_set['formula'];
			if (strpos($formula, '{$') !== false) {
				$macro_ctx = null;
				if ($data_set['override_hostid']
						&& !array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data_set['override_hostid'])
						&& (string) $data_set['override_hostid'][0] !== '0') {
					$macro_ctx = (string) $data_set['override_hostid'][0];
				}
				elseif ($override_hostid !== '' && $override_hostid !== '0') {
					$macro_ctx = $override_hostid;
				}
				elseif ($templateid !== '') {
					$macro_ctx = $templateid;
				}
	
				$res = CFormulaUserMacroResolver::resolve($formula,
					$macro_ctx !== null ? [$macro_ctx] : []
				);
				if ($res['unresolved']) {
					$errors[] = _s('Formula (data set %1$s): %2$s has no value here - set the macro globally or on the host this data set follows.',
						$index + 1, implode(', ', $res['unresolved'])
					);
					continue;
				}
				if ($res['values']) {
					$formula = strtr($formula, $res['values']);
				}
			}
	
			$ev = new CGraphFormulaEvaluator($formula);
	
			if (!$ev->compile()) {
				$errors[] = _s('Formula (data set %1$s): %2$s', $index + 1, $ev->getError());
				continue;
			}
	
			// {$DSn} - bind the already-computed points of sibling data sets
			// on this widget so the formula can compute e.g. 100*{$DS1}/{$DS0}
			// = green/purple exactly, at exactly the ticks those fills plot.
			// Formula data sets compute top to bottom: a reference to the
			// data set itself or to a formula below this one can never have
			// a value, so say that instead of drawing a silent empty line.
			foreach ($ev->getDatasetRefs() as $ref) {
				if ($ref === $index) {
					$errors[] = _s('Formula (data set %1$s): a data set cannot reference itself.',
						$index + 1
					);
					continue 2;
				}
				if ($ref > $index && isset($data_sets[$ref])
						&& $data_sets[$ref]['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_FORMULA) {
					$errors[] = _s('Formula (data set %1$s): data set %2$s is computed after this one, so {$DS%3$s} has no value - put the referenced data set above this one.',
						$index + 1, $ref + 1, $ref
					);
					continue 2;
				}
				foreach ($metrics as $m) {
					if (($m['data_set'] ?? null) === $ref && !empty($m['points'])) {
						$ev->bindDataset($ref, $m['points']);
					}
				}
			}
	
			// Dataset-level host scope, resolved once per formula. Same three
			// fields a pattern dataset carries (hosts pattern, Host groups,
			// Override host) resolved the same way getMetricsPattern() does,
			// so a formula sitting next to two pattern lines follows the exact
			// same broadcast state:
			//
			//   //key, /{HOST.HOST}/key  -> the override host (or template).
			//   /*/key                   -> override host if set; else
			//                               hosts-pattern (intersected with)
			//                               Host groups; else whatever
			//                               ?[group=/tag=] narrows to.
			//   /explicitHost/key        -> that host, unaffected.
			$ds_hostids = null;
	
			// Override host: dataset first (broadcast-capable), then widget-
			// level. Ignore a resolved-but-empty '0' hostid (broadcast source
			// has nothing selected yet).
			$ds_override = null;
			if ($data_set['override_hostid']
					&& !array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data_set['override_hostid'])
					&& (string) $data_set['override_hostid'][0] !== '0') {
				$ds_override = (string) $data_set['override_hostid'][0];
			}
			elseif ($override_hostid !== '' && $override_hostid !== '0') {
				$ds_override = $override_hostid;
			}
	
			// If the expression uses //key or /{HOST.HOST}/key anywhere it is
			// asking for "current host vs. population", so /*/key must stay
			// at population scope even after a host is picked. Otherwise a
			// pure-/*/ formula follows the drill-down like a pattern dataset
			// (Override host narrows /*/ to that one host).
			$has_ctx_query = false;
			foreach ($ev->getQueries() as $q) {
				if ($q['host'] === '' || $q['host'] === '{HOST.HOST}') {
					$has_ctx_query = true;
					break;
				}
			}
	
			if (!$has_ctx_query && $ds_override !== null) {
				// Follow-mode with a picked host - population scope is never
				// consulted, so skip the Host() lookup entirely.
				$ds_hostids = [$ds_override];
			}
			else {
				// Population scope: host pattern AND Host groups AND Host tags.
				// Resolved independently of Override host so a "// vs /*/"
				// formula can compare the picked host against the group.
				// With no scope at all, /*/key resolves to nothing (panel
				// stays empty) rather than the whole inventory.
				$ds_groupids = ($data_set['groupids']
						&& !array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data_set['groupids']))
					? getSubGroups($data_set['groupids'])
					: null;
				$ds_host_tags = $data_set['host_tags'] ?? [];
	
				if ($data_set['hosts'] || $ds_groupids !== null || $ds_host_tags) {
					$ds_hosts = API::Host()->get([
						'output' => [],
						'search' => [
							'name' => $data_set['hosts']
								? self::processPattern($data_set['hosts'])
								: null
						],
						'groupids' => $ds_groupids,
						'evaltype' => $data_set['host_tags_evaltype'] ?? TAG_EVAL_TYPE_AND_OR,
						'tags' => $ds_host_tags ?: null,
						'searchWildcardsEnabled' => true,
						'searchByAny' => true,
						'preservekeys' => true
					]);
					$ds_hostids = $ds_hosts ? array_keys($ds_hosts) : [0];
				}
				// else: no dataset scope at all - leave $ds_hostids null so a
				// bounding ?[...] filter (or a concrete key) can still scope
				// the query; the unbounded guard below rejects the rest.
			}
	
			// ---- resolve every /host/key?[filter] query to real items -----
			$fetch_items = [];   // itemid => ['itemid','value_type','source']
			$item_qids   = [];   // itemid => [qid, ...] (an item can satisfy >1 query)
			$menu_items  = [];   // itemid => operand identity for the legend quick-action menu
	
			foreach ($ev->getQueries() as $qid => $q) {
				// String/text/log items are eligible only when every function
				// reading this query turns text into a number (the graph can
				// only draw numbers).
				$q_fns = $q['functions'] ?? [];
				$string_ok = $q_fns
					&& !array_diff($q_fns, CGraphFormulaEvaluator::STRING_OK_FUNCS);

				$item_options = [
					'output' => ['itemid', 'name', 'key_', 'value_type', 'history', 'trends', 'hostid'],
					// Host identity rides along for the legend quick-action
					// menu (same item shape the pattern path hands the menu).
					'selectHosts' => ['hostid', 'name'],
					'webitems' => true,
					// Enabled items on monitored hosts, like the pattern
					// path - and the existence fact exists_foreach() reports.
					'monitored' => true,
					'filter' => [
						'value_type' => $string_ok
							? [ITEM_VALUE_TYPE_UINT64, ITEM_VALUE_TYPE_FLOAT, ITEM_VALUE_TYPE_STR,
								ITEM_VALUE_TYPE_LOG, ITEM_VALUE_TYPE_TEXT]
							: [ITEM_VALUE_TYPE_UINT64, ITEM_VALUE_TYPE_FLOAT]
					],
					// Permission-checked on purpose: tag-bounded queries can run
					// with no host scope, so skipping the permission join here
					// would chart items the viewer cannot access.
					'preservekeys' => true,
					'limit' => $per_query_limit
				];

				// Item key: '*' = any (rely on host/group/tag scope). A '*'
				// inside key params (e.g. key[p1,*]) is a wildcard in
				// calc-item foreach semantics, so use search+wildcards there;
				// otherwise exact match.
				if ($q['item'] !== CQueryParser::HOST_ITEMKEY_WILDCARD) {
					if (strpos($q['item'], '*') !== false) {
						$item_options['search'] = ['key_' => $q['item']];
						$item_options['searchWildcardsEnabled'] = true;
						$item_options['startSearch'] = true;
					}
					else {
						$item_options['filter']['key_'] = $q['item'];
					}
				}

				// Host part.
				if ($q['host'] === '' || $q['host'] === '{HOST.HOST}') {
					// Empty host / {HOST.HOST} needs a context host: dataset
					// Override host, then widget-level override, then template.
					// No context yet (nothing broadcast) is a normal
					// waiting-for-input state, not an error - leave the query
					// unbound so the //-terms contribute null and the line
					// simply gaps until a host is picked. Same UX as a pattern
					// dataset with an unfulfilled Override host.
					$ctx = $ds_override ?? ($templateid !== '' ? $templateid : null);
					if ($ctx === null) {
						continue;
					}
					$item_options['hostids'] = [$ctx];
				}
				elseif ($q['host'] === CQueryParser::HOST_ITEMKEY_WILDCARD) {
					// Any host - scope by dataset host list first, then any
					// ?[group=]/?[tag=] filter narrows further (Item()->get()
					// ANDs hostids with groupids/tags).
					if ($ds_hostids !== null) {
						$item_options['hostids'] = $ds_hostids;
					}
				}
				else {
					$hosts = API::Host()->get([
						'output' => [], 'preservekeys' => true,
						'filter' => ['host' => $q['host']]
					]);
					if (!$hosts) {
						// No such host - the formula just yields no data.
						continue;
					}
					$item_options['hostids'] = array_keys($hosts);
				}

				// Refuse a totally unbounded scan - would touch every numeric
				// item on the install. "Bounded" means at least one of: a
				// hostids scope (dataset override/groups or explicit host), a
				// non-* key, or a ?[...] filter that actually restricts the
				// match set (a filter satisfiable with all its non-negated
				// terms false, e.g. ?[not tag="x"], restricts nothing).
				if (!array_key_exists('hostids', $item_options)
						&& $q['item'] === CQueryParser::HOST_ITEMKEY_WILDCARD
						&& ($q['filter'] === null || !$q['bounding'])) {
					$errors[] = _s('Formula (data set %1$s): "%2$s" is unbounded (set Host groups, or add a restricting group/tag filter).',
						$index + 1, $qid
					);
					continue 2;
				}

				// Deterministic truncation when a fetch hits the per-query
				// limit.
				$item_options['sortfield'] = 'itemid';

				if ($q['filter'] === null) {
					$items = API::Item()->get($item_options);
				}
				else {
					// ?[...] filter. Server parity (config-cache semantics):
					// group terms match with subgroups; tag terms match the
					// union of item tags and host tags (template-inherited
					// included). item.get 'tags' filters item tags only, so
					// host-tag matches need their own host.get leg.
					$item_options['selectTags'] = ['tag', 'value'];

					// Group names -> subgroup-expanded id sets, one lookup for
					// every name in the filter. Unknown names = empty sets.
					$grp_ids = [];
					if ($q['all_groups']) {
						$by_name = [];
						foreach (API::HostGroup()->get([
							'output' => ['groupid', 'name'],
							'filter' => ['name' => $q['all_groups']]
						]) as $g) {
							$by_name[$g['name']][] = $g['groupid'];
						}
						foreach ($by_name as $name => $ids) {
							$grp_ids[$name] = array_flip(getSubGroups($ids));
						}
					}

					$tag_conds = [];
					foreach ($q['pos_tags'] as $tg) {
						$tag_conds[] = array_key_exists('value', $tg)
							? ['tag' => $tg['tag'], 'value' => $tg['value'],
								'operator' => TAG_OPERATOR_EQUAL]
							: ['tag' => $tg['tag'], 'operator' => TAG_OPERATOR_EXISTS];
					}

					if (array_key_exists('hostids', $item_options)) {
						// Already host-scoped: fetch the scope, filter below.
						$items = API::Item()->get($item_options);
					}
					else {
						// Bounding filter scopes the fetch: every item that can
						// satisfy the filter makes at least one non-negated
						// term true, so the union of the term fetches is a
						// superset of the matches.
						$items = [];

						$pos_groupids = [];
						foreach ($q['pos_groups'] as $name) {
							$pos_groupids += $grp_ids[$name] ?? [];
						}
						if ($pos_groupids) {
							$items += API::Item()->get(
								['groupids' => array_keys($pos_groupids)] + $item_options
							);
						}

						if ($tag_conds) {
							$items += API::Item()->get([
								'tags' => $tag_conds,
								'evaltype' => TAG_EVAL_TYPE_OR
							] + $item_options);

							$tag_hosts = API::Host()->get([
								'output' => [],
								'tags' => $tag_conds,
								'evaltype' => TAG_EVAL_TYPE_OR,
								'inheritedTags' => true,
								'preservekeys' => true
							]);
							if ($tag_hosts) {
								$items += API::Item()->get(
									['hostids' => array_keys($tag_hosts)] + $item_options
								);
							}
						}
					}

					if ($items) {
						$ev_hosts = API::Host()->get([
							'output' => [],
							'hostids' => array_unique(array_column($items, 'hostid')),
							'selectHostGroups' => ['groupid'],
							'selectTags' => ['tag', 'value'],
							'selectInheritedTags' => ['tag', 'value'],
							'preservekeys' => true
						]);

						$items = array_filter($items,
							function (array $item) use ($q, $grp_ids, $ev_hosts): bool {
								$host = $ev_hosts[$item['hostid']] ?? null;

								return CGraphFormulaEvaluator::filterMatches($q['filter'],
									function (array $t) use ($item, $host, $grp_ids): bool {
										if ($t[1] === 'group') {
											if ($host === null || !array_key_exists($t[2], $grp_ids)) {
												return false;
											}
											foreach ($host['hostgroups'] as $g) {
												if (array_key_exists($g['groupid'], $grp_ids[$t[2]])) {
													return true;
												}
											}
											return false;
										}

										$tags = $host === null
											? $item['tags']
											: array_merge($item['tags'], $host['tags'],
												$host['inheritedTags']);
										foreach ($tags as $tag) {
											if ($tag['tag'] === $t[2]
													&& ($t[3] === null || $tag['value'] === $t[3])) {
												return true;
											}
										}
										return false;
									}
								);
							}
						);

						ksort($items, SORT_NUMERIC);
						if (count($items) > $per_query_limit) {
							$items = array_slice($items, 0, $per_query_limit, true);
						}
					}
				}

				// A text-only match consumed by a numeric function renders
				// nothing - say why instead of drawing an empty panel.
				if (!$items && !$string_ok
						&& (array_key_exists('hostids', $item_options)
							|| $q['item'] !== CQueryParser::HOST_ITEMKEY_WILDCARD)) {
					$probe_options = $item_options;
					$probe_options['filter']['value_type'] = [ITEM_VALUE_TYPE_STR,
						ITEM_VALUE_TYPE_LOG, ITEM_VALUE_TYPE_TEXT
					];
					$probe_options['limit'] = 1;
					if (API::Item()->get($probe_options)) {
						$errors[] = _s('Formula (data set %1$s): "%2$s" matches text items, but "%3$s" only works on numbers - use count(), countunique() or find() to turn text into numbers.',
							$index + 1, $qid,
							implode('", "', array_diff($q_fns, CGraphFormulaEvaluator::STRING_OK_FUNCS))
						);
					}
				}

				foreach ($items as $itemid => $item) {
					$item_qids[$itemid][] = $qid;
					if (!array_key_exists($itemid, $fetch_items)) {
						$fetch_items[$itemid] = [
							'itemid' => $itemid,
							'name' => $item['name'],
							'value_type' => $item['value_type'],
							'source' => self::pickOperandSource($item, $tp, $width, $data_source)
						];
					}
					if (!array_key_exists($itemid, $menu_items)) {
						$menu_items[$itemid] = [
							'itemid' => $item['itemid'],
							'name' => $item['name'],
							'key_' => $item['key_'],
							'hosts' => $item['hosts']
						];
					}
				}
			}

			// ---- prefetch trend rows for trend*() calls -------------------
			// One batched pass over the full [end-period, end] span the
			// expression can touch across the graph range. Rows are hourly
			// (trends table); getGraphAggregationByWidth on trends source
			// with bucket==1h returns each row's own min/avg/max/count.
			if (($tspan = $ev->getTrendSpan($tp['time_from'], $tp['time_to'])) !== null && $fetch_items) {
				$trend_items = [];
				$trend_item_qids = [];
				foreach ($tspan['qids'] as $qid) {
					foreach ($item_qids as $itemid => $qids) {
						if (in_array($qid, $qids, true)) {
							$trend_items[$itemid] = [
								'itemid' => $itemid,
								'value_type' => $fetch_items[$itemid]['value_type'],
								'source' => 'trends'
							];
							$trend_item_qids[$itemid][] = $qid;
						}
					}
				}
				if ($trend_items) {
					$tw = max(1, (int) ceil(($tspan['to'] - $tspan['from']) / 3600));
					$tres = self::sortSeriesByClock(Manager::History()->getGraphAggregationByWidth(
						array_values($trend_items), $tspan['from'], $tspan['to'], $tw
					));
					foreach ($trend_items as $itemid => $_) {
						$rows = $tres[$itemid]['data'] ?? [];
						foreach ($trend_item_qids[$itemid] as $qid) {
							$ev->bindTrends((string) $qid, (string) $itemid, $rows);
						}
					}
				}
			}

			// Drop items whose queries are trend-only from the display-range
			// history fetch below (nothing reads their history).
			$ev_queries = $ev->getQueries();

			// Shifted history windows read data older than the display range;
			// the fetches below extend by the worst-case shift depth.
			$shift_depth = 0;
			foreach ($ev_queries as $q2) {
				$shift_depth = max($shift_depth, $q2['shift_depth'] ?? 0);
			}
			foreach ($fetch_items as $itemid => $_) {
				$needs_hist = false;
				foreach ($item_qids[$itemid] as $qid) {
					if (!empty($ev_queries[$qid]['history'])) { $needs_hist = true; break; }
				}
				if (!$needs_hist) {
					unset($fetch_items[$itemid]);
				}
			}

			// ---- fetch operand history --------------------------------------
			// Two modes:
			//  - No Bucket interval: operands are bucketed to the display grid
			//    via getGraphAggregationByWidth() (min/avg/max per pixel
			//    bucket) and the formula is evaluated at every operand clock.
			//  - Bucket interval set: use getAggregationByInterval(AVG) so
			//    operand buckets align to wall-clock exactly the way a
			//    neighboring pattern dataset with the same Aggregation
			//    interval does (tick = clock - clock%iv). The formula is then
			//    evaluated on that aligned tick grid, so its points sit at the
			//    same x as the other lines instead of drifting by whatever
			//    fraction the time-picker's from is off a bucket boundary.
			$iv = ($data_set['formula_interval'] !== '')
				? timeUnitToSeconds($data_set['formula_interval'])
				: null;
			if ($iv !== null && $iv <= 0) {
				$iv = null;
			}

			// Trends rows are hourly. If any operand is on trends and the
			// requested Bucket is finer, coarsen to 1h so the tick grid
			// matches what the data can actually provide - otherwise 5 of
			// every 6 ticks are strict-tick gaps and the line falls apart on
			// old data while the neighboring aggregated lines (whose ticks
			// come from the trend rows themselves) draw at hourly.
			if ($iv !== null && $iv < SEC_PER_HOUR) {
				foreach ($fetch_items as $fi) {
					if ($fi['source'] === 'trends') { $iv = SEC_PER_HOUR; break; }
				}
			}

			// In interval mode operand rows land on aligned tick-starts and
			// the eval grid is the same, so a period-less last()/change()
			// should require a bucket AT the tick instead of holding the
			// previous one - otherwise the formula flat-lines across gaps
			// where the neighboring aggregated lines break.
			// Display-grid buckets anchor to the picker start (CHistoryManager
			// width buckets), so extending that fetch for a shift would move
			// every bucket boundary. Shifted formulas therefore evaluate on an
			// absolute-anchored interval grid (~one pixel bucket). The bucket
			// count in a half-open window is phase-constant only when the
			// interval divides the window length, so prefer the smallest
			// divisor of the windows' gcd near pixel size; otherwise plain
			// pixel size (README documents the caveat).
			if ($shift_depth > 0 && $iv === null) {
				$px = max(1, (int) round(($tp['time_to'] - $tp['time_from']) / $width));
				$iv = $px;
				$gcd = $ev->getGridGcd();
				for ($d = $px; $d <= 2 * $px; $d++) {
					if ($gcd > 0 && $gcd % $d == 0) {
						$iv = $d;
						break;
					}
				}
			}

			$ev->setStrictTick($iv !== null);

			// String/text/log items read raw history rows (strings have no
			// numeric aggregates and no trends) - exact server semantics for
			// the counting functions. Newest rows win when the safety cap
			// cuts the fetch, and the cut is reported on the widget.
			$str_fetch = [];
			foreach ($fetch_items as $itemid => $fi) {
				if (in_array((int) $fi['value_type'],
						[ITEM_VALUE_TYPE_STR, ITEM_VALUE_TYPE_LOG, ITEM_VALUE_TYPE_TEXT], true)) {
					$str_fetch[$itemid] = $fi;
					unset($fetch_items[$itemid]);
				}
			}

			foreach ($str_fetch as $itemid => $fi) {
				$max_w = $shift_depth;
				foreach ($item_qids[$itemid] as $qid) {
					$max_w = max($max_w, ($ev_queries[$qid]['max_window'] ?? 0)
						+ ($ev_queries[$qid]['shift_depth'] ?? 0));
				}
				$rows = API::History()->get([
					'output' => ['clock', 'value'],
					'history' => (int) $fi['value_type'],
					'itemids' => [$itemid],
					'time_from' => $tp['time_from'] - $max_w,
					'time_till' => $tp['time_to'],
					'sortfield' => ['clock'],
					'sortorder' => ZBX_SORT_DOWN,
					'limit' => self::FORMULA_STRING_ROW_CAP + 1
				]);
				if (count($rows) > self::FORMULA_STRING_ROW_CAP) {
					array_pop($rows);
					$errors[] = _s('Formula (data set %1$s): the text search on "%2$s" looked at the newest %3$s values and stopped - older values in this time range were not counted. Shorten the time range or narrow the filter for exact counts.',
						$index + 1, $fi['name'], self::FORMULA_STRING_ROW_CAP
					);
				}
				foreach ($item_qids[$itemid] as $qid) {
					$ev->bindStringSeries((string) $qid, (string) $itemid, $rows);
				}
			}

			if ($fetch_items) {
				if ($iv === null) {
					$results = self::sortSeriesByClock(Manager::History()->getGraphAggregationByWidth(
						array_values($fetch_items), $tp['time_from'] - $shift_depth, $tp['time_to'],
						$width
					));

					// Bind every resolved item (empty rows if no history) so
					// item_count()/exists_foreach() reflect what matched, not
					// just what happened to have data in-range.
					foreach ($fetch_items as $itemid => $_) {
						$rows = $results[$itemid]['data'] ?? [];
						foreach ($item_qids[$itemid] as $qid) {
							$ev->bindSeries((string) $qid, (string) $itemid, $rows);
						}
					}
				}
				else {
					// Same call getMetricsAggregatedData() drives; per row we
					// only get one aggregate, so bind avg to all three columns
					// (min/avg/max). last()/last_foreach() - the intended use
					// with a fixed bucket - see the same value the neighboring
					// SUMAVG line is built from; min()/max() over a multi-
					// bucket window degrade to "min/max of bucket-avgs", which
					// is already the documented approximation.
					$results = self::sortSeriesByClock(Manager::History()->getAggregationByInterval(
						array_values($fetch_items), $tp['time_from'] - $shift_depth, $tp['time_to'],
						AGGREGATE_AVG, $iv
					));

					foreach ($fetch_items as $itemid => $_) {
						$rows = [];
						foreach (($results[$itemid]['data'] ?? []) as $row) {
							$rows[] = [
								'clock' => (int) $row['tick'],
								'min' => (float) $row['value'],
								'avg' => (float) $row['value'],
								'max' => (float) $row['value']
							];
						}
						foreach ($item_qids[$itemid] as $qid) {
							$ev->bindSeries((string) $qid, (string) $itemid, $rows);
						}
					}
				}
			}

			// ---- evaluate per tick ----------------------------------------------
			// Always on a bounded grid (<= ~width points). Union-of-operand-
			// clocks was O(items * buckets) ticks in display-grid mode, which
			// with a large /*/ fan-out ran the eval loop tens of thousands of
			// times for a line that can only occupy ~width x-pixels anyway.
			//
			// - Bucket interval set: wall-clock-aligned bucket starts,
			//   matching getAggregationByInterval()'s tick = clock-clock%iv,
			//   starting at the bucket that contains time_from (the
			//   neighboring aggregated lines emit that first partial bucket
			//   too, so overlay stays aligned).
			// - No interval: one tick per pixel column. bsLeq() at each grid
			//   point picks each operand's most-recent bucket <= t, so the
			//   line is visually identical to the union-tick output at pixel
			//   resolution.
			// A formula that only reads sibling datasets (no /host/key
			// queries) evaluates on exactly the ticks those datasets plot -
			// the ratio then overlays the fills point-for-point regardless of
			// how the aggregated path thinned them.
			$ds_only = $ev->getDatasetRefs() && !$ev->getQueries();

			$ticks = [];
			if ($ds_only) {
				$ticks = $ev->getDatasetTicks();
			}
			elseif ($iv !== null) {
				// Every iv-aligned bucket. Deliberately NOT thinned the way
				// the aggregated-data path thins its display: that walk is
				// data-driven (only ticks with data), so a fixed-grid subset
				// here can skip the very hours where the ratio is defined -
				// the formula would never see sel>0 and the line reads 0/gap
				// while the fills (which emitted those hours) show values.
				// The trends floor already caps iv at >=1h on old data, so
			// this is <= period/3600 ticks (744 @31d, 8760 @1y); eval is
			// bounded and every data-bearing hour is covered.
				$t0 = $tp['time_from'] - ($tp['time_from'] % $iv);
				for ($t = $t0; $t <= $tp['time_to']; $t += $iv) {
					$ticks[] = $t;
				}
			}
			else {
				$period = max(1, $tp['time_to'] - $tp['time_from']);
				$n = max(1, min($width, $period));
				for ($k = 1; $k <= $n; $k++) {
					$ticks[] = $tp['time_from'] + (int) round($k * $period / $n);
				}
			}

			$points = [];
			foreach ($ticks as $t) {
				$v = $ev->evaluate($t);
				if ($v !== null) {
					$points[$t] = ['min' => $v, 'avg' => $v, 'max' => $v];
				}
			}

			foreach ($ev->getNotices() as $notice) {
				$errors[] = _s('Formula (data set %1$s): %2$s', $index + 1, $notice);
			}

			// The formula dataset's own multiplier (the shared pass ran before
			// this stage so {$DSn} operands are already in drawn units).
			$multiplier = $data_set['custom_multiplier'] ?? null;

			if (!in_array($multiplier, [0, 1, null, ''], false) && is_numeric($multiplier)) {
				foreach ($points as &$point) {
					foreach ($point as &$value) {
						$value = $value * $multiplier;
					}
					unset($value);
				}
				unset($point);
			}

			// ---- emit one metric ------------------------------------------------
			$name = ($data_set['data_set_label'] !== '')
				? $data_set['data_set_label']
				: $data_set['formula'];

			// Formula datasets carry a single explicit color like pattern
			// datasets (defaulted from the palette in the view).
			$color = array_key_exists('color', $data_set)
				? '#'.$data_set['color']
				: '#'.CWidgetFieldDataSet::DEFAULT_COLOR_PALETTE[$index % count(CWidgetFieldDataSet::DEFAULT_COLOR_PALETTE)];

			$units = $data_set['formula_units'];
			if (strpos($units, ',') === false) {
				$units_long = '';
			}
			else {
				[$units, $units_long] = explode(',', $units, 2);
			}

			// The client renders the menu list with a host header whenever the 
			// host changes in list order - sort host-first so each host groups
			// once.
			usort($menu_items, static fn(array $a, array $b): int =>
				strnatcasecmp($a['hosts'][0]['name'] ?? '', $b['hosts'][0]['name'] ?? '')
					?: strnatcasecmp($a['name'], $b['name'])
			);

			// A single resolved operand gives the lines a real identity: it
			// broadcasts, stamps and reports problems like a plain line for
			// that item. Multi-operand forulas stay synthetic (itemid 0) and
			// answer for all operands via 'items'.
			$one = count($menu_items) === 1 ? $menu_items[0] : null;

			$metrics[] = [
				'itemid' => $one !== null ? $one['itemid'] : 0,
				'hostid' => $one !== null ? ($one['hosts'][0]['hostid'] ?? 0) : 0,
				'hosts' => $one !== null && $one['hosts'] ? $one['hosts'] : [['name' => '']],
				'name' => $name,
				'units' => $units,
				'units_long' => $units_long,
				'value_type' => ITEM_VALUE_TYPE_FLOAT,
				'history' => 0,
				'trends' => 0,
				'source' => SVG_GRAPH_DATA_SOURCE_HISTORY,
				'time_period' => $tp,
				'data_set' => $index,
				'has_palette' => false,
				// Operand provenance: the legend quick-action menu offers
				// history/configuration for the items the formula resolved.
				'items' => $menu_items,
				'points' => $points,
				'options' => [
					'color' => $color,
					// The formula IS the aggregation; downstream stages that
					// look at aggregate_* should treat this as a plain metric.
					'aggregate_function' => AGGREGATE_NONE
				] + $data_set
			];

			$added++;
		}

		if ($added) {
			// Re-establish dataset order so a formula defined as ds[0] appears
			// before a pattern ds[1] in the legend/DOM.
			self::sortByDataset($metrics);
		}

		return $added;
	}

	/**
	 * Simplified history-vs-trends decision for a formula operand item.
	 * Same rule as getGraphDataSource() but without user-macro resolution on
	 * the item's history/trends fields (a macro there just falls back to
	 * history). If the widget-level data_source is forced, honor it.
	 */
	private static function pickOperandSource(array $item, array $tp, int $width, int $data_source): string {
		if ($data_source == SVG_GRAPH_DATA_SOURCE_HISTORY) {
			return 'history';
		}
		if ($data_source == SVG_GRAPH_DATA_SOURCE_TRENDS) {
			return 'trends';
		}

		$hk_hist = CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY_GLOBAL)
			? timeUnitToSeconds(CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY))
			: (timeUnitToSeconds($item['history']) ?? 0);
		$hk_trend = CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS_GLOBAL)
			? timeUnitToSeconds(CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS))
			: (timeUnitToSeconds($item['trends']) ?? 0);

		$time_from = $tp['time_from'];
		$period = $tp['time_to'] - $time_from;

		return ($hk_trend == 0 || (time() - $hk_hist < $time_from
				&& $period / max(1, $width) <= ZBX_MAX_TREND_DIFF / ZBX_GRAPH_MAX_SKIP_CELL))
			? 'history'
			: 'trends';
	}

	private static function sortByDataset(array &$metrics): void {
		usort($metrics, static function(array $a, array $b): int {
			return $a['data_set'] <=> $b['data_set'];
		});
	}

	/**
	 * Apply overrides for each metric.
	 */
	private static function applyOverrides(array &$metrics, string $templateid, string $override_hostid,
			array $overrides = []): void {
		if ($templateid !== '' && $override_hostid !== '') {
			$override_host = API::Host()->get([
				'output' => ['name'],
				'hostids' => [$override_hostid]
			]);
		}

		foreach ($overrides as $override) {
			if ($templateid === '' || $templateid !== '' && $override_hostid === '') {
				if ($override['hosts'] === '' || $override['items'] === '') {
					continue;
				}
			}
			else {
				if ($override['items'] === '') {
					continue;
				}
			}

			if ($templateid !== '' && $override_hostid !== '') {
				$override['hosts'] = [$override_host[0]['name']];
			}

			// Convert timeshift to seconds.
			if (array_key_exists('timeshift', $override)) {
				$override['timeshift'] = ($override['timeshift'] !== '')
					? (int) timeUnitToSeconds($override['timeshift'])
					: 0;
			}

			$hosts_patterns = self::processPattern($override['hosts']);
			$items_patterns = self::processPattern($override['items']);

			unset($override['hosts'], $override['items']);

			$metrics_matched = [];

			foreach ($metrics as $metric_num => $metric) {
				// If '*' used, apply options to all metrics.
				$host_matches = ($hosts_patterns === null);
				$item_matches = ($items_patterns === null);

				/**
				 * Find if host and item names matches one of given patterns.
				 *
				 * It currently checks if at least one of host pattern and at least one of item pattern matches,
				 * without checking relation between matching host and item.
				 */
				if ($hosts_patterns !== null) {
					for ($hosts_pattern = reset($hosts_patterns); !$host_matches && $hosts_pattern !== false;
							$hosts_pattern = next($hosts_patterns)) {
						$pattern = '/^'.str_replace('\*', '.*', preg_quote($hosts_pattern, '/')).'$/i';
						$host_matches = (bool) preg_match($pattern, $metric['hosts'][0]['name']);
					}
				}

				if ($items_patterns !== null && $host_matches) {
					for ($items_pattern = reset($items_patterns); !$item_matches && $items_pattern !== false;
							$items_pattern = next($items_patterns)) {
						$pattern = '/^'.str_replace('\*', '.*', preg_quote($items_pattern, '/')).'$/i';
						$item_matches = (bool) preg_match($pattern, $metric['name']);
					}
				}

				/**
				 * We need to know total amount of matched metrics to calculate variations of colors. That's why we
				 * first collect matching metrics and then override existing metric options.
				 */
				if ($host_matches && $item_matches) {
					$metrics_matched[] = $metric_num;
				}
			}

			// Apply override options to matching metrics.
			if ($metrics_matched) {
				$colors = (array_key_exists('color', $override) || array_key_exists('color_palette', $override))
					? (array_key_exists('color', $override)
						? CColorPicker::getColorVariations($override['color'], count($metrics_matched))
						: CColorPicker::getPaletteColors($override['color_palette'], count($metrics_matched)))
					: null;

				if (array_key_exists('transparency', $override)) {
					// The bigger transparency level, the less visible the metric is.
					$override['transparency'] = 10 - (int) $override['transparency'];
				}

				foreach ($metrics_matched as $metric_num) {
					$metric = &$metrics[$metric_num];

					if ($colors !== null) {
						$override['color'] = array_shift($colors);
					}
					$metric['options'] = $override + $metric['options'];

					// Fix missing options if draw type has changed.
					switch ($metric['options']['type']) {
						case SVG_GRAPH_TYPE_POINTS:
							if (!array_key_exists('pointsize', $metric['options'])) {
								$metric['options']['pointsize'] = SVG_GRAPH_DEFAULT_POINTSIZE;
							}
							break;

						case SVG_GRAPH_TYPE_LINE:
						case SVG_GRAPH_TYPE_STAIRCASE:
							if (!array_key_exists('fill', $metric['options'])) {
								$metric['options']['fill'] = SVG_GRAPH_DEFAULT_FILL;
							}
							if (!array_key_exists('missingdatafunc', $metric['options'])) {
								$metric['options']['missingdatafunc'] = SVG_GRAPH_MISSING_DATA_NONE;
							}
							if (!array_key_exists('width', $metric['options'])) {
								$metric['options']['width'] = SVG_GRAPH_DEFAULT_WIDTH;
							}
							break;
					}
				}
				unset($metric);
			}
		}
	}

	private static function resetUnusedAxes(array $metrics, array &$axis_options): void {
		$left_side_has_metrics = false;
		$right_side_has_metrics = false;

		foreach ($metrics as $metric) {
			if ($metric['options']['axisy'] == GRAPH_YAXIS_SIDE_LEFT) {
				$left_side_has_metrics = true;
			}

			if ($metric['options']['axisy'] == GRAPH_YAXIS_SIDE_RIGHT) {
				$right_side_has_metrics = true;
			}
		}

		if (!$left_side_has_metrics) {
			$axis_options['show_left_y_axis'] = false;
		}

		if (!$right_side_has_metrics) {
			$axis_options['show_right_y_axis'] = false;
		}
	}

	/**
	 * Apply static units for each metric if selected.
	 */
	private static function applyUnits(array &$metrics, array $axis_options): void {
		foreach ($metrics as &$metric) {
			if ($metric['options']['axisy'] == GRAPH_YAXIS_SIDE_LEFT && $axis_options['left_y_units'] !== null) {
				$metric['units'] = trim(preg_replace('/\s+/', ' ', $axis_options['left_y_units']));
			}
			elseif ($metric['options']['axisy'] == GRAPH_YAXIS_SIDE_RIGHT && $axis_options['right_y_units'] !== null) {
				$metric['units'] = trim(preg_replace('/\s+/', ' ', $axis_options['right_y_units']));
			}
		}
		unset($metric);
	}

	/**
	 * Apply time period for each metric.
	 */
	private static function getTimePeriods(array &$metrics, array $options): void {
		foreach ($metrics as &$metric) {
			$metric['time_period'] = $options;

			if ($metric['options']['timeshift'] != 0) {
				$metric['time_period']['time_from'] += $metric['options']['timeshift'];
				$metric['time_period']['time_to'] += $metric['options']['timeshift'];
			}
		}
		unset($metric);
	}

	/**
	 * Calculate what data source must be used for each metric.
	 */
	private static function getGraphDataSource(array &$metrics, array &$errors, int $data_source, int $width): void {
		/**
		 * If data source is not specified, calculate it automatically. Otherwise, set given $data_source to each
		 * $metric.
		 */
		if ($data_source == SVG_GRAPH_DATA_SOURCE_AUTO) {
			/**
			 * First, if global configuration setting "Override item history period" is enabled, override globally
			 * specified "Data storage period" value to each metric custom history storage duration, converting it
			 * to seconds. If "Override item history period" is disabled, item level field 'history' will be used
			 * later, but now we are just storing the field name 'history' in array $to_resolve.
			 *
			 * Do the same with trends.
			 */
			$to_resolve = [];

			if (CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY_GLOBAL)) {
				foreach ($metrics as &$metric) {
					if ($metric['history'] != 0) {
						$metric['history'] = timeUnitToSeconds(
							CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY)
						);
					}
				}
				unset($metric);
			}
			else {
				$to_resolve[] = 'history';
			}

			if (CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS_GLOBAL)) {
				foreach ($metrics as &$metric) {
					if ($metric['trends'] != 0) {
						$metric['trends'] =	timeUnitToSeconds(CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS));
					}
				}
				unset($metric);
			}
			else {
				$to_resolve[] = 'trends';
			}

			// If no global history and trend override enabled, resolve 'history' and/or 'trends' values for given $metric.
			if ($to_resolve) {
				$metrics = CMacrosResolverHelper::resolveTimeUnitMacros($metrics, $to_resolve);
				$simple_interval_parser = new CSimpleIntervalParser();

				foreach ($metrics as $num => &$metric) {
					// Convert its values to seconds.
					if (!CHousekeepingHelper::get(CHousekeepingHelper::HK_HISTORY_GLOBAL)) {
						if ($simple_interval_parser->parse($metric['history']) != CParser::PARSE_SUCCESS) {
							$errors[] = _s('Incorrect value for field "%1$s": %2$s.', 'history',
								_('invalid history storage period')
							);
							unset($metrics[$num]);
						}
						else {
							$metric['history'] = timeUnitToSeconds($metric['history']);
						}
					}

					if (!CHousekeepingHelper::get(CHousekeepingHelper::HK_TRENDS_GLOBAL)) {
						if ($simple_interval_parser->parse($metric['trends']) != CParser::PARSE_SUCCESS) {
							$errors[] = _s('Incorrect value for field "%1$s": %2$s.', 'trends',
								_('invalid trend storage period')
							);
							unset($metrics[$num]);
						}
						else {
							$metric['trends'] = timeUnitToSeconds($metric['trends']);
						}
					}
				}
				unset($metric);
			}

			foreach ($metrics as &$metric) {
				/**
				 * History as a data source is used in 2 cases:
				 * 1) if trends are disabled (set to 0) either for particular $metric item or globally;
				 * 2) if period for requested data is newer than the period of keeping history for particular $metric
				 *    item.
				 *
				 * Use trends otherwise.
				 */
				$history = $metric['history'];
				$trends = $metric['trends'];
				$time_from = $metric['time_period']['time_from'];
				$period = $metric['time_period']['time_to'] - $time_from;

				$metric['source'] = ($trends == 0 || (time() - $history < $time_from
						&& $period / $width <= ZBX_MAX_TREND_DIFF / ZBX_GRAPH_MAX_SKIP_CELL))
					? SVG_GRAPH_DATA_SOURCE_HISTORY
					: SVG_GRAPH_DATA_SOURCE_TRENDS;
			}
		}
		else {
			foreach ($metrics as &$metric) {
				$metric['source'] = $data_source;
			}
		}

		unset($metric);
	}

	/**
	 * Select data to show in graph for each metric.
	 */
	private static function hasMetricsMultipleHosts(array $metrics): bool {
		$unique_hosts = [];

		foreach ($metrics as $metric) {
			$hostid = $metric['hostid'] ?? ($metric['hosts'][0]['hostid'] ?? '');

			if (!array_key_exists($hostid, $unique_hosts)) {
				$unique_hosts[$hostid] = true;

				if (count($unique_hosts) > 1) {
					return true;
				}
			}
		}

		return false;
	}

	private static function getMetricsData(array &$metrics, int $width, bool $show_hostnames): void {
		// To reduce number of requests, group metrics by time range.
		$tr_groups = [];

		$items_to_resolve = [];	// data_set => itemid => item (+label); the
								// resolver keys by itemid, and the same item
								// may sit in several datasets with different
								// labels - batching per dataset keeps each
								// label resolution separate.
		$metrics_to_update = [];	// metric index => [data_set, itemid]

		foreach ($metrics as $index => &$metric) {
			if ($metric['options']['aggregate_function'] != AGGREGATE_NONE) {
				continue;
			}

			if ($metric['options']['data_set_label'] !== '') {
				$items_to_resolve[$metric['data_set']][$metric['itemid']] =
					$metric + ['label' => $metric['options']['data_set_label']];
				$metrics_to_update[$index] = [$metric['data_set'], $metric['itemid']];
			}
			elseif ($show_hostnames) {
				$metric['name'] = $metric['hosts'][0]['name'].NAME_DELIMITER.$metric['name'];
			}
			$metric['points'] = [];

			$key = $metric['time_period']['time_from'].$metric['time_period']['time_to'];
			if (!array_key_exists($key, $tr_groups)) {
				// Query one neighbor sample beyond each window edge so edge
				// points can interpolate to the exact window bounds
				// (8.0 CSvgGraphHelper.php:702-712); width grows in proportion
				// so the per-pixel bucketing stays unchanged.
				$period = $metric['time_period']['time_to'] - $metric['time_period']['time_from'];
				$extend = (int) ($period * sqrt(SEC_PER_HOUR / ($period + SEC_PER_HOUR)));

				$tr_groups[$key] = [
					'time' => [
						'from' => $metric['time_period']['time_from'],
						'to' => $metric['time_period']['time_to']
					],
					'query' => [
						'from' => $metric['time_period']['time_from'] - $extend,
						'to' => $metric['time_period']['time_to'] + $extend
					],
					'width' => (int) ceil($width * ($period + 2 * $extend) / $period)
				];
			}

			$tr_groups[$key]['items'][$index] = [
				'itemid' => $metric['itemid'],
				'value_type' => $metric['value_type'],
				'source' => ($metric['source'] == SVG_GRAPH_DATA_SOURCE_HISTORY) ? 'history' : 'trends'
			];
		}

		unset($metric);

		// Resolve labels per dataset (chunked - resolver load stays bounded).
		$resolved_by_dataset = [];

		foreach ($items_to_resolve as $dataset_num => $items) {
			$resolved_by_dataset[$dataset_num] = [];

			foreach (array_chunk($items, 10000, true) as $chunk) {
				$resolved = CMacrosResolverHelper::resolveItemBasedWidgetMacros($chunk, ['label' => 'label']);

				if (is_array($resolved)) {
					$resolved_by_dataset[$dataset_num] += $resolved;
				}
			}
		}

		foreach ($metrics_to_update as $index => [$dataset_num, $itemid]) {
			$resolved_value = $resolved_by_dataset[$dataset_num][$itemid]['label'] ?? null;

			if ($resolved_value !== null && $resolved_value !== '' && $resolved_value !== '*UNKNOWN*') {
				$metrics[$index]['name'] = $resolved_value;
			}
			elseif ($show_hostnames) {
				// Label resolution failed: the default namer steps in, so it
				// follows the "Host names in labels" option like any default.
				$metrics[$index]['name'] = $metrics[$index]['hosts'][0]['name'].NAME_DELIMITER.$metrics[$index]['name'];
			}
		}

		// Request data.
		foreach ($tr_groups as $tr_group) {
			$results = self::sortSeriesByClock(Manager::History()->getGraphAggregationByWidth($tr_group['items'],
				$tr_group['query']['from'], $tr_group['query']['to'], $tr_group['width']
			));

			if ($results) {
				foreach ($tr_group['items'] as $index => $item) {
					$metric = &$metrics[$index];

					// Collect and sort data points; samples outside the window
					// become edge-interpolation neighbors instead of drawn
					// points (8.0 CSvgGraphHelper.php:734-768).
					if (array_key_exists($item['itemid'], $results)) {
						$left = null;
						$right = null;

						foreach ($results[$item['itemid']]['data'] as $point) {
							$value = [
								'min' => $point['min'],
								'avg' => $point['avg'],
								'max' => $point['max']
							];

							if ($point['clock'] < $tr_group['time']['from']) {
								if ($left === null || $point['clock'] > $left['clock']) {
									$left = ['clock' => $point['clock']] + $value;
								}
							}
							elseif ($point['clock'] > $tr_group['time']['to']) {
								if ($right === null || $point['clock'] < $right['clock']) {
									$right = ['clock' => $point['clock']] + $value;
								}
							}
							else {
								$metric['points'][$point['clock']] = $value;
							}
						}

						unset($metric['history'], $metric['trends']);

						self::addSyntheticEdgePoints($metric, $tr_group['time']['from'],
							$tr_group['time']['to'], $left, $right
						);
					}
				}
				unset($metric);
			}
		}
	}

	/**
	 * Add a synthetic, non-hoverable point at a visible edge so the line reaches it.
	 * Port of 8.0 CSvgGraphHelper.php:777-801.
	 */
	private static function addSyntheticEdgePoints(array &$metric, int $from, int $to, ?array $left,
			?array $right): void {
		if (!$metric['points']
				|| !in_array($metric['options']['type'], [SVG_GRAPH_TYPE_LINE, SVG_GRAPH_TYPE_STAIRCASE])) {
			return;
		}

		$is_staircase = $metric['options']['type'] == SVG_GRAPH_TYPE_STAIRCASE;
		$first_clock = array_key_first($metric['points']);
		$last_clock = array_key_last($metric['points']);

		if ($left !== null && $first_clock > $from) {
			$metric['points'][$from] = self::interpolateEdgePoint($left,
				['clock' => $first_clock] + $metric['points'][$first_clock], $from, $is_staircase
			);
		}

		if ($right !== null && $last_clock < $to) {
			$metric['points'][$to] = self::interpolateEdgePoint(
				['clock' => $last_clock] + $metric['points'][$last_clock], $right, $to, $is_staircase
			);
		}

		ksort($metric['points']);
	}

	// 8.0 CSvgGraphHelper.php:806-819. Values here are raw-signed: invert and
	// custom multipliers apply later to all points alike, and linear
	// interpolation commutes with both.
	private static function interpolateEdgePoint(array $before, array $after, int $at, bool $is_staircase): array {
		$point = ['synthetic' => true];
		$ratio = ($after['clock'] - $before['clock']) != 0
			? ($at - $before['clock']) / ($after['clock'] - $before['clock'])
			: 0;

		foreach (['min', 'avg', 'max'] as $approximation) {
			$point[$approximation] = $is_staircase
				? $before[$approximation]
				: $before[$approximation] + ($after[$approximation] - $before[$approximation]) * $ratio;
		}

		return $point;
	}

	private static function populateValuesBetweenHeartbeats(array &$metrics, int $width) {
		foreach ($metrics as &$metric) {
			if ($metric['options']['aggregate_function'] != AGGREGATE_NONE) {
				continue;
			}

			if ($metric['throttling_type'] != ZBX_PREPROC_THROTTLE_VALUE
					&& $metric['throttling_type'] != ZBX_PREPROC_THROTTLE_TIMED_VALUE) {
				continue;
			}

			if ($metric['delay'] === null || $metric['delay'] == 0) {
				continue;
			}

			$throttling_delay = null;

			if ($metric['throttling_type'] == ZBX_PREPROC_THROTTLE_TIMED_VALUE
					&& ($throttling_delay = timeUnitToSeconds($metric['throttling_delay'])) === null) {
				continue;
			}

			$delay = $metric['source'] == SVG_GRAPH_DATA_SOURCE_TRENDS
				? max($metric['delay'], ZBX_MAX_TREND_DIFF)
				: $metric['delay'];
			$time_to = $metric['time_period']['time_to'];
			$period = $time_to - $metric['time_period']['time_from'];

			if (($delay_width = $delay * $width / $period) < 1) {
				$delay = (int) ceil($delay / $delay_width);
			}

			$prev_ts = null;
			$prev_point = null;
			$new_points = [];

			foreach ($metric['points'] as $ts => $point) {
				if ($prev_ts != null && $ts - $prev_ts > $delay
						&& ($throttling_delay === null || $ts - $prev_ts <= 2 * $throttling_delay)) {
					$n = round(($ts - $prev_ts) / $delay) - 1;
					for ($i = 1; $i < $n; $i += 3) {
						$new_points[$prev_ts + $i * $delay] = $prev_point;
					}
					$new_points[$prev_ts + $n * $delay] = $prev_point;
				}

				$new_points[$ts] = $point;
				$prev_ts = $ts;
				$prev_point = $point;
			}

			if ($prev_ts != null && $time_to - $prev_ts > $delay
					&& ($throttling_delay === null || $time_to - $prev_ts <= 2 * $throttling_delay)) {
				$n = round(($time_to - $prev_ts) / $delay);
				for ($i = 1; $i < $n; $i += 3) {
					$new_points[$prev_ts + $i * $delay] = $prev_point;
				}
				$new_points[$prev_ts + $n * $delay] = $prev_point;
			}

			$metric['points'] = $new_points;
			// 'source' must survive this pass: getRateTotals() routes its
			// hold-mode SQL (history vs trends tables) by it for exactly the
			// discard-throttled metrics processed here.
		}
		unset($metric);
	}

	/**
	 * Select aggregated data to show in graph for each metric.
	 */
	private static function getMetricsAggregatedData(array &$metrics, int $width, array $data_sets,
			bool $legend_aggregation_show, bool $show_hostnames, array &$errors = []): void {
		$dataset_metrics = [];
		$agg_ds_names = [];

		// Group items by dataset for batch processing
		$items_by_dataset = [];
		foreach ($metrics as $metric_num => $metric) {
			if ($metric['options']['aggregate_function'] == AGGREGATE_NONE) {
				continue;
			}

			$dataset_num = $metric['data_set'];
			if (!isset($items_by_dataset[$dataset_num])) {
				$items_by_dataset[$dataset_num] = [];
			}

			$items_by_dataset[$dataset_num][$metric['itemid']] = $metric + [
				'label' => $metric['options']['data_set_label']
			];
		}

		// Resolve macros per dataset with batching limit of 10000 within each dataset
		$resolved_by_dataset = [];
		foreach ($items_by_dataset as $dataset_num => $items) {
			$batch_size = 10000;
			$current_batch = [];
			$batch_num = 0;
			$resolved_by_dataset[$dataset_num] = [];

			foreach ($items as $itemid => $item) {
				$current_batch[$itemid] = $item;

				if (count($current_batch) >= $batch_size) {
					$resolved = CMacrosResolverHelper::resolveItemBasedWidgetMacros(
						$current_batch,
						['label' => 'label']
					);
					if (is_array($resolved)) {
						// Use + to preserve numeric keys
						$resolved_by_dataset[$dataset_num] = $resolved_by_dataset[$dataset_num] + $resolved;
					}

					$current_batch = [];
					$batch_num++;
				}
			}

			// Process remaining items for this dataset
			if (!empty($current_batch)) {
				$resolved = CMacrosResolverHelper::resolveItemBasedWidgetMacros(
					$current_batch,
					['label' => 'label']
				);
				if (is_array($resolved)) {
					// Use + to preserve numeric keys
					$resolved_by_dataset[$dataset_num] = $resolved_by_dataset[$dataset_num] + $resolved;
				}
			}
		}

		// Now run the original loop logic with pre-resolved values
		foreach ($metrics as $metric_num => &$metric) {
			if ($metric['options']['aggregate_function'] == AGGREGATE_NONE) {
				continue;
			}

			$dataset_num = $metric['data_set'];
			if (!array_key_exists($dataset_num, $agg_ds_names)) {
				$agg_ds_names[$dataset_num] = [];
			}

			// Use resolved value OR fallback to original method
			if (isset($resolved_by_dataset[$dataset_num][$metric['itemid']]['label'])) {
				$resolved_value = $resolved_by_dataset[$dataset_num][$metric['itemid']]['label'];
			}
			else {
				// Fallback to original method if item not in batch results
				$resolved = CMacrosResolverHelper::resolveItemBasedWidgetMacros(
					[$metric['itemid'] => $metric + ['label' => $metric['options']['data_set_label']]],
					['label' => 'label']
				);
				$resolved_value = $resolved[$metric['itemid']]['label'];
			}

			$default_name = $show_hostnames
				? $metric['hosts'][0]['name'].NAME_DELIMITER.$metric['name']
				: $metric['name'];

			if ($metric['options']['aggregate_grouping'] == GRAPH_AGGREGATE_BY_ITEM ||
					$metric['options']['aggregate_grouping'] == CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME) {
				if ($legend_aggregation_show) {
					$ds_func = CWidgetFieldDataSet::aggregateFunctionName(
						(int) $metric['options']['aggregate_function']
					);
					if ($data_sets[$dataset_num]['data_set_label'] !== '') {
						if ($resolved_value !== null && $resolved_value !== '' && $resolved_value !== '*UNKNOWN*') {
							$name = $ds_func.'('.$resolved_value.')';
						}
						else if ($resolved_value === $metric['options']['data_set_label']) {
							$name = $ds_func.'('.$data_sets[$dataset_num]['data_set_label'].')';
						}
						else {
							$name = $ds_func.'('.$default_name.')';
						}
					}
					else {
						$name = CWidgetFieldDataSet::aggregateFunctionName(
							(int) $metric['options']['aggregate_function']
						).'('.$default_name.')';
					}
				}
				else {
					if ($data_sets[$dataset_num]['data_set_label'] !== '') {
						if ($resolved_value !== null && $resolved_value !== '' && $resolved_value !== '*UNKNOWN*') {
							$name = $resolved_value;
						}
						else if ($resolved_value === $metric['options']['data_set_label']) {
							$name = $data_sets[$dataset_num]['data_set_label'];
						}
						else {
							$name = $default_name;
						}
					}
					else {
						$name = $default_name;
					}
				}
			}
			else {
				if ($resolved_value !== null && $resolved_value !== '' && $resolved_value !== '*UNKNOWN*') {
					$agg_ds_names[$dataset_num][] = $resolved_value;
				}

				$unique_agg_ds_names = array_unique($agg_ds_names[$dataset_num]);
				if ($unique_agg_ds_names) {
					$name = implode(', ', $unique_agg_ds_names);
				}
				else {
					$name = $data_sets[$dataset_num]['data_set_label'] !== ''
						? $data_sets[$dataset_num]['data_set_label']
						: _('Data set').' #'.($dataset_num + 1);
				}
			}

			$item = [
				'itemid' => $metric['itemid'],
				'value_type' => $metric['value_type'],
				'source' => ($metric['source'] == SVG_GRAPH_DATA_SOURCE_HISTORY) ? 'history' : 'trends',
				// Identity for the client payload (legend quick-action menu):
				// the per-item fields, captured before the aggregate rename.
				'key_' => $metric['key_'] ?? '',
				'hosts' => $metric['hosts'] ?? [],
				'name_resolved' => $metric['name_resolved'] ?? ($metric['name'] ?? '')
			];

			if (!array_key_exists($dataset_num, $dataset_metrics)) {
				$metric = array_merge($metric, [
					'name' => $name,
					'items' => [],
					'points' => []
				]);

				$aggregate_interval = timeUnitToSeconds($metric['options']['aggregate_interval'], true);

				if ($aggregate_interval === null || $aggregate_interval < 1
						|| $aggregate_interval > ZBX_MAX_TIMESHIFT) {
					// Form validation blocks this for saved boards; API-written
					// configs can still carry it - say so instead of drawing a
					// silent empty series.
					$errors[] = _s('Invalid aggregation interval "%1$s" (data set %2$s).',
						(string) $metric['options']['aggregate_interval'], $dataset_num + 1
					);
					continue;
				}

				$metric['options']['aggregate_interval'] = (int) $aggregate_interval;

				if ($metric['options']['aggregate_grouping'] == GRAPH_AGGREGATE_BY_DATASET) {
					$dataset_metrics[$dataset_num] = $metric_num;
					if ($data_sets[$dataset_num]['dataset_type'] != CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM) {
						$metric['options']['color'] = '#'.$data_sets[$dataset_num]['color'][0];
					}
				}

				$metric['items'][] = $item;
			}
			else {
				if ($metric['options']['aggregate_grouping'] == GRAPH_AGGREGATE_BY_DATASET) {
					$metrics[$dataset_metrics[$dataset_num]]['name'] = $name;
				}
				$metrics[$dataset_metrics[$dataset_num]]['items'][] = $item;

				unset($metrics[$metric_num]);
			}
		}
		unset($metric);

		$merged = [];
		$unmerged = [];
		foreach ($metrics as $array) {
			if ($array['options']['aggregate_grouping'] != CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME) {
				$unmerged[] = $array;
				continue;
			}

			$key = $array['name'] . '|' . $array['data_set'];

			if (!isset($merged[$key])) {
				$merged[$key] = $array;
			}
			else {
				$merged[$key]['items'] = array_merge($merged[$key]['items'], $array['items']);
			}
		}

		$metrics = $unmerged;
		foreach ($merged as $a) {
			$metrics[] = $a;
		}

		// The merge rebuild above appends BY_NAME groups after every unmerged
		// metric; restore dataset order so legend/draw order follows the
		// configured dataset sequence (stable sort keeps within-dataset order).
		self::sortByDataset($metrics);

		foreach ($metrics as &$metric) {
			if ($metric['options']['aggregate_grouping'] == GRAPH_AGGREGATE_BY_DATASET) {
				$ds_num = $metric['data_set'];
				if (array_key_exists('color', $data_sets[$ds_num])) {
					$metric['options']['color'] = ($data_sets[$ds_num]['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM)
						? '#'.$data_sets[$ds_num]['color']
						: '#'.$data_sets[$ds_num]['color'][0];
				}
			}
		}
		unset($metric);

		// BY_NAME: re-color against the post-merge group count. One surviving
		// group renders in the picked base hex; K groups get a K-wide
		// variation ramp instead of a scattered subset of the pre-aggregation
		// N-item ramp. Pattern + fixed-hex only - palette datasets are
		// re-palletted later by reselectColors(), and single-item datasets
		// have no single base color to vary from.
		$by_name_groups = [];
		foreach ($metrics as $k => $metric) {
			if ($metric['options']['aggregate_grouping'] == CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME
					&& $metric['options']['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM
					&& array_key_exists('color', $data_sets[$metric['data_set']])) {
				$by_name_groups[$metric['data_set']][] = $k;
			}
		}
		foreach ($by_name_groups as $ds_num => $keys) {
			$colors = CColorPicker::getColorVariations($data_sets[$ds_num]['color'], count($keys));
			foreach ($keys as $i => $k) {
				$metrics[$k]['options']['color'] = $colors[$i];
			}
		}

		$colorIndex = 0;
		foreach ($metrics as &$metric) {
			if ($metric['options']['aggregate_function'] == AGGREGATE_NONE || !$metric['items']) {
				continue;
			}

			if ($metric['options']['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM &&
					isset($metric['options']['color']) &&
					($metric['options']['color'] === '' || $metric['options']['color'] === '#')) {
				$metric['options']['color'] = '#' . WidgetView::COLOR_BLIND_FRIENDLY_PALETTE[$colorIndex % count(WidgetView::COLOR_BLIND_FRIENDLY_PALETTE)];
				$colorIndex++;
			}

			// Module-owned functions (sumOfAvg/itemCount) go through the module
			// fetcher - stock cannot express them (see CExtendedAggregates);
			// everything else rides the stock history manager. Both results
			// are sorted per item: the tick walk below requires monotonic
			// clocks and neither source guarantees ordering (see sortSeriesByClock).
			$is_extended = in_array($metric['options']['aggregate_function'],
				[CWidgetFieldDataSet::AGGREGATE_SUMAVG, CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT,
					CWidgetFieldDataSet::AGGREGATE_P95, CWidgetFieldDataSet::AGGREGATE_P99
				]
			);

			$result = self::sortSeriesByClock($is_extended
				? CExtendedAggregates::getByInterval(
					$metric['items'], $metric['time_period']['time_from'], $metric['time_period']['time_to'],
					(int) $metric['options']['aggregate_function'], (int) $metric['options']['aggregate_interval']
				)
				: Manager::History()->getAggregationByInterval(
					$metric['items'], $metric['time_period']['time_from'], $metric['time_period']['time_to'],
					$metric['options']['aggregate_function'], $metric['options']['aggregate_interval']
				)
			);

			if (!$result) {
				continue;
			}

			$metric_points = [];

			$period = $metric['time_period']['time_to'] - $metric['time_period']['time_from'];
			if ($period <= 2592000) {
				$approximation_tick_delta = ($period / $metric['options']['aggregate_interval']) > $width
					? ceil($period / $width)
					: 0;
			}
			elseif ($period > 2592000 && $period <= 5184000) {
				$approximation_tick_delta = ($period / $metric['options']['aggregate_interval']) > ($width / 4)
					? ceil($period / ($width / 4))
					: 0;
			}
			else {
				$approximation_tick_delta = ($period / $metric['options']['aggregate_interval']) > $width
					? ceil($period / $width)
					: 0;
			}

			/**
			 Round to the nearest integer divisible by one hour.
			 One hour is the trends interval so this will prevent the
			 approximation_tick_delta from bleeding across trends buckets
			 and cause possibly anomalous data points
			 **/
			$remainder = fmod($approximation_tick_delta, 3600);
			if ($remainder != $approximation_tick_delta) {
				$approximation_tick_delta = ($remainder) >= (3600 / 2)
					? $approximation_tick_delta += (3600 - $remainder)
					: $approximation_tick_delta -= $remainder;
			}

			// Bars: snap to a fixed epoch-anchored grid so sibling BY_ITEM/BY_NAME
			// metrics in the same dataset emit identical clocks. The greedy walk
			// below anchors on each item's own first tick, so it can align items
			// within one metric (see the second pass just after this loop) but not
			// metrics within a dataset - and CSvgGraph::drawBarPoints' sub-pixel
			// coalesce turns interleaved sibling clocks into a side-by-side fan-out
			// instead of a taller stack. Step reproduces the spacing greedy would
			// give a clean single-item metric (strict '>' overshoots to the next
			// interval boundary), so well-behaved bars keep today's tick count.
			$tick_step = ($metric['options']['type'] == SVG_GRAPH_TYPE_BAR && $approximation_tick_delta > 0)
				? (int) $metric['options']['aggregate_interval']
					* ((int) floor($approximation_tick_delta / $metric['options']['aggregate_interval']) + 1)
				: 0;

			$is_sum_avg = (bool) ($metric['options']['aggregate_function'] == CWidgetFieldDataSet::AGGREGATE_SUMAVG);

			foreach ($result as $points) {
				$tick = null;

				// sumOfAvg thinning: each display group (one emitted point per
				// advance) averages exactly the buckets inside that group and
				// is stamped at the group's own start tick. The open group is
				// flushed at stream end - the previous walk averaged across
				// group boundaries and silently dropped the trailing group
				// (the most recent data on long ranges).
				$sumavg_acc = [];
				$group_point = null;

				foreach ($points['data'] as $point) {
					if ($tick_step > 0) {
						$bucket = $point['tick'] - ($point['tick'] % $tick_step);
						$advance = ($tick === null || $bucket !== $tick);
					}
					else {
						$bucket = $point['tick'];
						$advance = ($tick === null || $point['tick'] > ($tick + $approximation_tick_delta));
					}

					if (!$is_sum_avg) {
						if ($advance) {
							$tick = $bucket;
						}
						$metric_points[$tick][] = $point;
						continue;
					}

					if ($advance) {
						if ($group_point !== null) {
							$group_point['value'] = CMathHelper::safeAvg($sumavg_acc);
							$metric_points[$tick][] = $group_point;
						}
						$tick = $bucket;
						$group_point = $point;
						$sumavg_acc = [];
					}

					if (array_key_exists('value', $point)) {
						$sumavg_acc[] = $point['value'];
					}
				}

				if ($is_sum_avg && $group_point !== null && $sumavg_acc) {
					$group_point['value'] = CMathHelper::safeAvg($sumavg_acc);
					$metric_points[$tick][] = $group_point;
				}
			}

			ksort($metric_points);
			$final_points = [];
			$tick = 0;
			foreach ($metric_points as $time => $values) {
				if ($time > ($tick + $approximation_tick_delta)) {
					$tick = $time;
				}

				foreach ($values as $value) {
					$final_points[$tick][] = $value;
				}
			}

			$metric_points = $final_points;

			$approximation_functions = ['min', 'avg', 'max'];

			switch ($metric['options']['aggregate_function']) {
				case AGGREGATE_MIN:
					foreach ($metric_points as $tick => $points) {
						$metric['points'][$tick] = array_fill_keys($approximation_functions,
							min(array_column($points, 'value'))
						);
					}
					break;

				case AGGREGATE_MAX:
					foreach ($metric_points as $tick => $points) {
						$metric['points'][$tick] = array_fill_keys($approximation_functions,
							max(array_column($points, 'value'))
						);
					}
					break;

				case AGGREGATE_AVG:
					if ($metric['options']['aggregate_grouping'] == GRAPH_AGGREGATE_BY_DATASET) {
						foreach ($metric_points as $tick => $points) {
							$value_sum = 0;
							$num_sum = 0;

							foreach ($points as $point) {
								$value_sum += $point['value'] * $point['num'];
								$num_sum += $point['num'];
							}

							$metric['points'][$tick] = array_fill_keys($approximation_functions, $value_sum / $num_sum);
						}
					}
					else {
						foreach ($metric_points as $tick => $points) {
							$metric['points'][$tick] = array_fill_keys($approximation_functions,
								CMathHelper::safeAvg(array_column($points, 'value'))
							);
						}
					}
					break;

				case CWidgetFieldDataSet::AGGREGATE_P95:
				case CWidgetFieldDataSet::AGGREGATE_P99:
					// Per-item percentiles are exact. Across items a population percentile
					// is not derivable from per-item percentiles, so the combined tick
					// draws their MAX - a conservative upper bound (see README).
					foreach ($metric_points as $tick => $points) {
						$metric['points'][$tick] = array_fill_keys($approximation_functions,
							max(array_column($points, 'value'))
						);
					}
					break;

				case CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT:
					foreach ($metric_points as $tick => $points) {
						$itemids = array_column($points, 'itemid');
						$metric['points'][$tick] = array_fill_keys($approximation_functions,
							count(array_unique($itemids))
						);
					}
					break;

				case AGGREGATE_COUNT:
				case AGGREGATE_SUM:
				case CWidgetFieldDataSet::AGGREGATE_SUMAVG:
					foreach ($metric_points as $tick => $points) {
						$metric['points'][$tick] = array_fill_keys($approximation_functions,
							array_sum(array_column($points, 'value'))
						);
					}
					break;

				case AGGREGATE_FIRST:
				case AGGREGATE_LAST:
					foreach ($metric_points as $tick => $points) {
						usort($points, static fn(array $point_a, array $point_b): int =>
							[$point_a['clock'], $point_a['ns']] <=> [$point_b['clock'], $point_b['ns']]
						);

						$point = $metric['options']['aggregate_function'] == AGGREGATE_FIRST
							? $points[0]
							: $points[count($points) - 1];

						$metric['points'][$tick] = array_fill_keys($approximation_functions, $point['value']);
					}
					break;
			}

			ksort($metric['points'], SORT_NUMERIC);

			// The aggregation tick grid can run past the window; the first tick
			// beyond it becomes the right-edge interpolation neighbor instead of
			// a drawn point (8.0 CSvgGraphHelper.php:1066-1085). A zero COUNT
			// tick means "no samples yet", not a measured zero - no edge point.
			$right = null;

			foreach ($metric['points'] as $tick => $value) {
				if ($tick > $metric['time_period']['time_to']) {
					if ($right === null) {
						$right = ['clock' => $tick] + $value;
					}

					unset($metric['points'][$tick]);
				}
			}

			if ($right !== null && $right['avg'] == 0
					&& $metric['options']['aggregate_function'] == AGGREGATE_COUNT) {
				$right = null;
			}

			self::addSyntheticEdgePoints($metric, $metric['time_period']['time_from'],
				$metric['time_period']['time_to'], null, $right
			);
		}
	}

	private static function getLegend(array $metrics, array $legend_options): ?RMECSvgGraphLegend {
		if ($legend_options['show_legend'] != WidgetForm::LEGEND_ON) {
			return null;
		}

		$stat_cols = array_map('intval', (array) ($legend_options['legend_stat_cols'] ?? []));

		// Back-compat: unmigrated boards carry only the legacy min/avg/max flag.
		if (!$stat_cols && ($legend_options['legend_statistic'] ?? 0) == WidgetForm::LEGEND_STATISTIC_ON) {
			$stat_cols = [CWidgetFieldLegendStats::STAT_MIN, CWidgetFieldLegendStats::STAT_AVG,
				CWidgetFieldLegendStats::STAT_MAX
			];
		}

		$totals = in_array(CWidgetFieldLegendStats::STAT_TOTAL, $stat_cols, true)
			? self::getRateTotals($metrics, $legend_options)
			: [];

		$items = [];

		foreach ($metrics as $metric) {
			$item = [
				'name' => $metric['name'],
				'color' => $metric['options']['color']
			];

			if ($metric['points']) {
				switch ($metric['options']['approximation']) {
					case APPROXIMATION_MIN:
						$min_values = array_column($metric['points'], 'min');
						$avg_values = $min_values;
						$max_values = $min_values;
						break;
					case APPROXIMATION_MAX:
						$max_values = array_column($metric['points'], 'max');
						$min_values = $max_values;
						$avg_values = $max_values;
						break;
					case APPROXIMATION_ALL:
						$min_values = array_column($metric['points'], 'min');
						$avg_values = array_column($metric['points'], 'avg');
						$max_values = array_column($metric['points'], 'max');
						break;
					default:
						$avg_values = array_column($metric['points'], 'avg');
						$min_values = $avg_values;
						$max_values = $avg_values;
				}

				$item['units'] = $metric['units'];

				if ($stat_cols) {
					$item['stats'] = self::computeLegendStats($stat_cols, $min_values, $avg_values, $max_values,
						$metric, $totals, $legend_options
					);
				}
			}

			$items[] = $item;
		}

		$header_labels = CWidgetFieldLegendStats::getHeaderLabels();

		return (new RMECSvgGraphLegend($items))
			->setColumnsCount($legend_options['legend_columns'])
			->setLinesCount($legend_options['legend_lines'])
			->setLinesMode($legend_options['legend_lines_mode'])
			->setStatColumns(array_map(static fn (int $stat): string => $header_labels[$stat], $stat_cols))
			->setPosition($legend_options['legend_position'] ?? WidgetForm::LEGEND_POSITION_BOTTOM);
	}

	/**
	 * One [value, units] cell per configured stat column (null renders '-').
	 * Every stat describes the series AS DRAWN (per-bucket aggregates chosen
	 * by the approximation setting) - the same basis the legacy min/avg/max
	 * columns used. Percentiles use core's nearest-rank method
	 * (CSvgGraph.php:1751-1754).
	 */
	private static function computeLegendStats(array $stat_cols, array $min_values, array $avg_values,
			array $max_values, array $metric, array $totals, array $legend_options): array {
		$n = count($avg_values);
		$min = min($min_values);
		$max = max($max_values);
		$avg = array_sum($avg_values) / $n;
		$units = $metric['units'];

		$sorted = $avg_values;
		sort($sorted);
		$pct = static fn (float $p): float => $sorted[max(0, (int) ceil($p / 100 * count($sorted)) - 1)];

		// Sample variance (n - 1); undefined for a single point.
		$variance = null;

		if ($n > 1) {
			$variance = 0.0;

			foreach ($avg_values as $value) {
				$variance += ($value - $avg) ** 2;
			}

			$variance /= $n - 1;
		}

		$stats = [];

		foreach ($stat_cols as $stat) {
			switch ($stat) {
				case CWidgetFieldLegendStats::STAT_MIN:
					$cell = [$min, $units];
					break;
				case CWidgetFieldLegendStats::STAT_MAX:
					$cell = [$max, $units];
					break;
				case CWidgetFieldLegendStats::STAT_AVG:
					$cell = [$avg, $units];
					break;
				case CWidgetFieldLegendStats::STAT_LAST:
					$cell = [end($avg_values), $units];
					break;
				case CWidgetFieldLegendStats::STAT_DIFF:
					$cell = [$max - $min, $units];
					break;
				case CWidgetFieldLegendStats::STAT_DIFF_PCT:
					$cell = $avg == 0 ? null : [($max - $min) / $avg * 100, '%'];
					break;
				case CWidgetFieldLegendStats::STAT_VARIANCE:
					// Squared units: shown as a bare number.
					$cell = $variance === null ? null : [$variance, ''];
					break;
				case CWidgetFieldLegendStats::STAT_STDDEV:
					$cell = $variance === null ? null : [sqrt($variance), $units];
					break;
				case CWidgetFieldLegendStats::STAT_SUM:
					$cell = [array_sum($avg_values), $units];
					break;
				case CWidgetFieldLegendStats::STAT_TOTAL:
					// Plain items: raw-history integrator (table parity, see
					// getRateTotals). Aggregated datasets AND formula lines:
					// time integral of the DRAWN series - each bucket states
					// its own time coverage, so the coverage rules do not
					// apply (a formula's DB rows are its own operands, not the
					// drawn series). Note: drawn values include a dataset
					// custom_multiplier; raw-history totals do not.
					$cell = ($metric['options']['aggregate_function'] ?? AGGREGATE_NONE) != AGGREGATE_NONE
							|| ($metric['options']['dataset_type'] ?? null) === CWidgetFieldDataSet::DATASET_TYPE_FORMULA
						? self::aggregatedSeriesTotal($metric, $legend_options)
						: $totals[$metric['itemid'] ?? 0] ?? null;
					break;
				case CWidgetFieldLegendStats::STAT_P10:
					$cell = [$pct(10), $units];
					break;
				case CWidgetFieldLegendStats::STAT_P25:
					$cell = [$pct(25), $units];
					break;
				case CWidgetFieldLegendStats::STAT_P50:
					$cell = [$pct(50), $units];
					break;
				case CWidgetFieldLegendStats::STAT_P90:
					$cell = [$pct(90), $units];
					break;
				case CWidgetFieldLegendStats::STAT_P99:
					$cell = [$pct(99), $units];
					break;
				case CWidgetFieldLegendStats::STAT_BREACH_PCT: {
					// Share of drawn buckets at or above the worst ABSOLUTE
					// threshold (steps are zone lower bounds); '-' without
					// absolute thresholds or off the bound axis.
					$th_worst = $legend_options['th_worst'] ?? null;
					$axis_right = (bool) ($legend_options['th_axis_right'] ?? false);
					$metric_right = ($metric['options']['axisy'] ?? GRAPH_YAXIS_SIDE_LEFT) == GRAPH_YAXIS_SIDE_RIGHT;

					if ($th_worst === null || $metric_right !== $axis_right) {
						$cell = null;
					}
					else {
						$breached = count(array_filter($avg_values, static fn($v) => $v >= $th_worst));
						$cell = [$breached / $n * 100, '%'];
					}
					break;
				}
				default:
					$cell = null;
			}

			$stats[] = $cell;
		}

		return $stats;
	}

	// Rate units the "total" column converts: unit => [converted unit, factor].
	// Parity-by-copy of the RME table integrator map (WidgetViewTableRme.php
	// RATE_TO_TOTAL_UNIT_MAP); any other unit ending in '/s' converts
	// generically to '<unit>' x1.
	private const RATE_TO_TOTAL_UNIT_MAP = [
		'bps' => ['B', 0.125],
		'!bps' => ['B', 0.125],
		'Bps' => ['B', 1.0],
		'!Bps' => ['B', 1.0],
		'pps' => ['!pkts', 1.0],
		'!pps' => ['!pkts', 1.0]
	];

	/**
	 * @return array|null [converted unit, factor], or null when the unit is not a per-second rate.
	 */
	private static function rateUnitConversion(string $units, int $rate_base): ?array {
		// Deliberate deviation from the table donor: bps totals can display
		// as bits instead of bytes.
		if ($rate_base == WidgetForm::RATE_BASE_BITS && ($units === 'bps' || $units === '!bps')) {
			return ['b', 1.0];
		}

		if (array_key_exists($units, self::RATE_TO_TOTAL_UNIT_MAP)) {
			return self::RATE_TO_TOTAL_UNIT_MAP[$units];
		}

		if (strlen($units) > 2 && substr($units, -2) === '/s') {
			return [substr($units, 0, -2), 1.0];
		}

		return null;
	}

	/**
	 * Per-itemid [total, converted units] for the legend "total" column.
	 * Parity with the RME table rate integrator (WidgetViewTableRme.php
	 * integrateRateItems): identical math and postures - per hour bucket the
	 * contribution is avg * min(num * coverage, 3600); coverage = the widget's
	 * explicit rate coverage, else the item delay; items with neither are NOT
	 * totaled (no-guess posture); discard-preprocessed items take hold-mode
	 * step integration. Input plumbing differs from the donor: graph metrics
	 * already carry delay/value_type/source/preprocessing, so no item_preproc
	 * query is needed. Eligible: plain item series only (no dataset
	 * aggregation, no formula/grouped synthetics - those rows render '-').
	 */
	private static function getRateTotals(array $metrics, array $legend_options): array {
		$rate_base = (int) ($legend_options['rate_base'] ?? WidgetForm::RATE_BASE_BYTES);

		$eligible = [];

		foreach ($metrics as $metric) {
			// Formula lines never total from the DB: their stored rows are the
			// operands, not the drawn (computed) series - they integrate their
			// drawn points instead (see STAT_TOTAL routing in getLegend()).
			if (($metric['options']['aggregate_function'] ?? AGGREGATE_NONE) != AGGREGATE_NONE
					|| ($metric['options']['dataset_type'] ?? null) === CWidgetFieldDataSet::DATASET_TYPE_FORMULA
					|| !array_key_exists('itemid', $metric)
					|| self::rateUnitConversion($metric['units'], $rate_base) === null) {
				continue;
			}

			$eligible[$metric['itemid']] = $metric;
		}

		if (!$eligible) {
			return [];
		}

		$time_from = (int) $legend_options['time_period']['time_from'];
		$time_to = (int) $legend_options['time_period']['time_to'];
		$coverage_override = (int) (timeUnitToSeconds((string) ($legend_options['rate_coverage'] ?? ''), true) ?? 0);

		$result = [];
		$coverage = [];
		$hold = [];

		foreach ($eligible as $itemid => $metric) {
			// Discard-preprocessed items (throttle steps): stored samples are
			// change markers, so neither sample counts nor the delay describe
			// time covered - hold-mode below. Explicit coverage overrides.
			if ($coverage_override == 0) {
				$hb = self::discardThrottleHeartbeat($metric);

				if ($hb !== null) {
					$hold[$itemid] = $hb;
					continue;
				}
			}

			if ($coverage_override > 0) {
				$coverage[$itemid] = $coverage_override;
				$result[$itemid] = 0.0;
				continue;
			}

			$delay_s = (int) (timeUnitToSeconds($metric['delay'] ?? '0', true) ?? 0);

			if ($delay_s > 0) {
				$coverage[$itemid] = $delay_s;
				$result[$itemid] = 0.0;
			}
			// else: no coverage source (trapper/dependent, delay 0, no
			// explicit value) - deliberately NOT totaled (no-guess posture).
		}

		if ($hold) {
			$hold_items = [];

			foreach (array_intersect_key($eligible, $hold) as $itemid => $metric) {
				$hold_items[$itemid] = [
					'source' => $metric['source'] == SVG_GRAPH_DATA_SOURCE_HISTORY ? 'history' : 'trends',
					'value_type' => $metric['value_type']
				];
			}

			$result += self::holdModeTotals($hold_items, $hold, $time_from, $time_to);
		}

		if ($coverage) {
			$pool = [];

			foreach (array_intersect_key($eligible, $coverage) as $itemid => $metric) {
				$pool[$itemid] = [
					'itemid' => $itemid,
					'value_type' => $metric['value_type'],
					'source' => $metric['source'] == SVG_GRAPH_DATA_SOURCE_HISTORY ? 'history' : 'trends'
				];
			}

			$values = Manager::History()->getAggregationByInterval($pool, $time_from, $time_to, AGGREGATE_AVG,
				SEC_PER_HOUR
			);

			foreach ($values as $itemid => $item_result) {
				foreach ($item_result['data'] as $row) {
					$result[$itemid] += (float) $row['value']
						* min((int) $row['num'] * $coverage[$itemid], SEC_PER_HOUR);
				}
			}
		}

		$totals = [];

		foreach (array_intersect_key($eligible, $result) as $itemid => $metric) {
			[$units, $factor] = self::rateUnitConversion($metric['units'], $rate_base);
			$totals[$itemid] = [$result[$itemid] * $factor, $units];
		}

		return $totals;
	}

	/**
	 * Total for an AGGREGATED dataset: time integral of the drawn series -
	 * sum of bucket value x bucket width. Bucket widths come from the actual
	 * tick spacing (the aggregation may be thinned on long windows); the last
	 * bucket reuses the previous width, clamped to the window end. Rate units
	 * convert exactly like the plain-item total; non-rate series stay
	 * untotaled.
	 */
	private static function aggregatedSeriesTotal(array $metric, array $legend_options): ?array {
		$conversion = self::rateUnitConversion($metric['units'],
			(int) ($legend_options['rate_base'] ?? WidgetForm::RATE_BASE_BYTES)
		);

		if ($conversion === null || count($metric['points']) < 2) {
			return null;
		}

		$clocks = array_keys($metric['points']);
		$values = [];

		foreach ($metric['points'] as $point) {
			$values[] = (float) ($point['avg'] ?? $point['max'] ?? $point['min'] ?? 0);
		}

		$n = count($values);
		$time_to = (int) $legend_options['time_period']['time_to'];
		$total = 0.0;

		for ($i = 0; $i < $n; $i++) {
			$dt = $i + 1 < $n
				? $clocks[$i + 1] - $clocks[$i]
				: min($clocks[$i] - $clocks[$i - 1], max(0, $time_to - $clocks[$i]));
			$total += $values[$i] * $dt;
		}

		[$units, $factor] = $conversion;

		return [$total * $factor, $units];
	}

	/**
	 * Throttle heartbeat for a metric with discard preprocessing: seconds for
	 * the timed variant, 0 for the plain discard (hold to window end), -1 when
	 * the heartbeat cannot be resolved (item is then not totaled), null when
	 * the item has no throttle step. The timed variant wins when both exist.
	 */
	private static function discardThrottleHeartbeat(array $metric): ?int {
		// Metrics no longer carry 'preprocessing' here: CGraphHelper::
		// calculateMetricsDelay() (core, :216) folds the throttle step into
		// throttling_type/throttling_delay, resolves the delay's time-unit
		// macros and unsets the preprocessing array.
		$type = (int) ($metric['throttling_type'] ?? 0);

		if ($type == ZBX_PREPROC_THROTTLE_VALUE) {
			return 0;
		}

		if ($type != ZBX_PREPROC_THROTTLE_TIMED_VALUE) {
			return null;
		}

		$hb = timeUnitToSeconds($metric['throttling_delay'], true);

		return ($hb === null || $hb <= 0) ? -1 : (int) $hb;
	}

	/**
	 * Hold-mode step integration for discard-preprocessed rate items: each stored sample's
	 * value holds until the next stored sample, bounded by the heartbeat (plain discard:
	 * by the window end - matches Zabbix's own graph/latest-data hold semantics).
	 * History-routed items integrate exact sample steps in SQL (LEAD window function);
	 * trends-routed items integrate hour buckets with carry (value_avg held from the bucket
	 * start until the next bucket, capped at bucket end + heartbeat) - changes inside a
	 * bucket are credited at its boundary, so the error is confined to change-hours.
	 *
	 * Items whose storage lives in an external provider (Elasticsearch, ClickHouse) have
	 * empty main-DB history AND trends tables, so their history rows come through the
	 * provider-routed history API (step-integrated in PHP, same semantics as the SQL leg)
	 * and their trends rows through the trend API (same hour-bucket carry as the SQL
	 * trends leg).
	 *
	 * @return array  itemid => raw integrated total (unit conversion happens in the caller).
	 * Parity-by-copy of WidgetViewTableRme.php holdModeTotals.
	 */
	private static function holdModeTotals(array $items, array $hold, int $time_from, int $time_to): array {
		$result = [];
		$legs = [];

		foreach ($items as $itemid => $item) {
			$hb = $hold[$itemid];

			if ($hb < 0) {
				continue;
			}

			$sql_backed = Manager::History()->getDataSourceType($item['value_type']) === ZBX_HISTORY_SOURCE_SQL;

			if ($item['source'] === 'trends') {
				// External providers own the trends too (e.g. ClickHouse derives hour
				// buckets from its raw rows at query time) - the main-DB trends tables
				// hold nothing for those items, so they ride the trend API instead.
				if ($sql_backed) {
					$table = $item['value_type'] == ITEM_VALUE_TYPE_UINT64 ? 'trends_uint' : 'trends';
					$legs['trends'][$table][$hb][] = $itemid;
				}
				else {
					$legs['trends_api'][(int) $item['value_type']][$hb][] = $itemid;
				}
			}
			elseif ($sql_backed) {
				$table = $item['value_type'] == ITEM_VALUE_TYPE_UINT64 ? 'history_uint' : 'history';
				$legs['history'][$table][$hb][] = $itemid;
			}
			else {
				$legs['api'][(int) $item['value_type']][$hb][] = $itemid;
			}
		}

		foreach ($legs['history'] ?? [] as $table => $by_hb) {
			foreach ($by_hb as $hb => $itemids) {
				$prefetch = $hb > 0
					? $time_from - $hb
					: self::holdHeadPrefetch($table, $itemids, $time_from);
				$cap = $hb > 0 ? 'clock+'.$hb : (string) $time_to;

				// COALESCE, not IFNULL: IFNULL is MySQL/MariaDB-only and this leg is part of
				// the module's portable-SQL surface (PostgreSQL has no IFNULL).
				$rs = DBselect(
					'SELECT itemid,SUM(value*(LEAST(COALESCE(next_c,'.$cap.'),'.$cap.','.$time_to.')'.
						'-GREATEST(clock,'.$time_from.'))) AS total'.
					' FROM (SELECT itemid,clock,value,'.
						'LEAD(clock) OVER (PARTITION BY itemid ORDER BY clock) AS next_c'.
					' FROM '.$table.
					' WHERE '.dbConditionId('itemid', $itemids).
						' AND clock>='.$prefetch.' AND clock<'.$time_to.') t'.
					' WHERE LEAST(COALESCE(next_c,'.$cap.'),'.$cap.')>'.$time_from.
						' AND clock<'.$time_to.
					' GROUP BY itemid'
				);

				while (($row = DBfetch($rs)) !== false) {
					$result[$row['itemid']] = (float) $row['total'];
				}
			}
		}

		foreach ($legs['trends'] ?? [] as $table => $by_hb) {
			foreach ($by_hb as $hb => $itemids) {
				$prefetch = $hb > 0
					? $time_from - SEC_PER_HOUR - $hb
					: self::holdHeadPrefetch($table, $itemids, $time_from);

				$rows_by_item = [];
				$rs = DBselect(
					'SELECT itemid,clock,value_avg'.
					' FROM '.$table.
					' WHERE '.dbConditionId('itemid', $itemids).
						' AND clock>='.$prefetch.' AND clock<'.$time_to.
					' ORDER BY itemid,clock'
				);

				while (($row = DBfetch($rs)) !== false) {
					$rows_by_item[$row['itemid']][] = [(int) $row['clock'], (float) $row['value_avg']];
				}

				foreach ($rows_by_item as $itemid => $rows) {
					$total = 0.0;
					$n = count($rows);

					for ($i = 0; $i < $n; $i++) {
						[$clock, $value] = $rows[$i];
						$cap_ts = $hb > 0 ? $clock + SEC_PER_HOUR + $hb : $time_to;
						$end = min($i + 1 < $n ? $rows[$i + 1][0] : $cap_ts, $cap_ts, $time_to);
						$start = max($clock, $time_from);

						if ($end > $start) {
							$total += $value * ($end - $start);
						}
					}

					$result[$itemid] = $total;
				}
			}
		}

		// External-provider trends leg: hour rows via the trend API (provider-routed),
		// integrated with the same hour-bucket carry as the SQL trends leg. trend.get
		// rounds an unaligned time_from UP to the next hour, so the floor below keeps
		// the head bucket in range.
		foreach ($legs['trends_api'] ?? [] as $value_type => $by_hb) {
			foreach ($by_hb as $hb => $itemids) {
				$rows_by_item = [];

				if ($hb > 0) {
					$time_first = $time_from - SEC_PER_HOUR - $hb;
				}
				else {
					$time_first = $time_from;

					// Plain-discard items hold their last pre-window bucket into the
					// window; its hour is found from the newest raw sample before the
					// window (external providers keep the raw rows trends derive from).
					foreach ($itemids as $itemid) {
						$head = API::History()->get([
							'output' => ['clock'],
							'history' => $value_type,
							'itemids' => [$itemid],
							'time_till' => $time_from - 1,
							'sortfield' => 'clock',
							'sortorder' => ZBX_SORT_DOWN,
							'limit' => 1
						]);

						if ($head) {
							$time_first = min($time_first, (int) $head[0]['clock']);
						}
					}
				}

				$time_first -= $time_first % SEC_PER_HOUR;

				$db_rows = API::Trend()->get([
					'output' => ['itemid', 'clock', 'value_avg'],
					'itemids' => $itemids,
					'time_from' => $time_first,
					'time_till' => $time_to - 1
				]);

				foreach ($db_rows as $row) {
					$rows_by_item[$row['itemid']][] = [(int) $row['clock'], (float) $row['value_avg']];
				}

				foreach ($rows_by_item as $itemid => $rows) {
					usort($rows, static function (array $a, array $b): int {
						return $a[0] <=> $b[0];
					});

					$total = 0.0;
					$n = count($rows);

					for ($i = 0; $i < $n; $i++) {
						[$clock, $value] = $rows[$i];
						$cap_ts = $hb > 0 ? $clock + SEC_PER_HOUR + $hb : $time_to;
						$end = min($i + 1 < $n ? $rows[$i + 1][0] : $cap_ts, $cap_ts, $time_to);
						$start = max($clock, $time_from);

						if ($end > $start) {
							$total += $value * ($end - $start);
						}
					}

					$result[$itemid] = $total;
				}
			}
		}

		// External-provider leg: raw sample rows via the history API (provider-routed on
		// every core), step-integrated like the SQL leg - value holds until the next
		// sample, capped at clock+heartbeat (plain discard: at the window end).
		foreach ($legs['api'] ?? [] as $value_type => $by_hb) {
			foreach ($by_hb as $hb => $itemids) {
				$rows_by_item = [];

				if ($hb > 0) {
					$time_first = $time_from - $hb;
				}
				else {
					$time_first = $time_from;

					// Plain-discard items hold their last pre-window sample into the window.
					foreach ($itemids as $itemid) {
						$head = API::History()->get([
							'output' => ['clock', 'value'],
							'history' => $value_type,
							'itemids' => [$itemid],
							'time_till' => $time_from - 1,
							'sortfield' => 'clock',
							'sortorder' => ZBX_SORT_DOWN,
							'limit' => 1
						]);

						if ($head) {
							$rows_by_item[$itemid][] = [(int) $head[0]['clock'], (float) $head[0]['value']];
						}
					}
				}

				$db_rows = API::History()->get([
					'output' => ['itemid', 'clock', 'value'],
					'history' => $value_type,
					'itemids' => $itemids,
					'time_from' => $time_first,
					'time_till' => $time_to - 1
				]);

				foreach ($db_rows as $row) {
					$rows_by_item[$row['itemid']][] = [(int) $row['clock'], (float) $row['value']];
				}

				foreach ($rows_by_item as $itemid => $rows) {
					usort($rows, static function (array $a, array $b): int {
						return $a[0] <=> $b[0];
					});

					$total = 0.0;
					$n = count($rows);

					for ($i = 0; $i < $n; $i++) {
						[$clock, $value] = $rows[$i];
						$cap_ts = $hb > 0 ? $clock + $hb : $time_to;
						$end = min($i + 1 < $n ? $rows[$i + 1][0] : $cap_ts, $cap_ts, $time_to);
						$start = max($clock, $time_from);

						if ($end > $start) {
							$total += $value * ($end - $start);
						}
					}

					$result[$itemid] = $total;
				}
			}
		}

		return $result;
	}

	// Head-hold prefetch bound for plain-discard items: the latest stored sample at or before
	// the window start per item (its hold may span into the window).
	private static function holdHeadPrefetch(string $table, array $itemids, int $time_from): int {
		$prefetch = $time_from;

		$rs = DBselect(
			'SELECT MIN(mc) AS prefetch FROM ('.
				'SELECT itemid,MAX(clock) AS mc FROM '.$table.
				' WHERE '.dbConditionId('itemid', $itemids).' AND clock<'.$time_from.
				' GROUP BY itemid'.
			') t'
		);

		if (($row = DBfetch($rs)) !== false && $row['prefetch'] !== null) {
			$prefetch = min($prefetch, (int) $row['prefetch']);
		}

		return $prefetch;
	}

	/**
	 * @throws Exception
	 */
	private static function getSimpleTriggers(array $metrics, $displaying_options): array {
		if ($displaying_options['show_simple_triggers'] != SVG_GRAPH_SIMPLE_TRIGGERS_ON) {
			return [];
		}

		$number_parser = new CNumberParser(['with_size_suffix' => true, 'with_time_suffix' => true]);
		$simple_triggers = [];
		// Display cap, author-configurable (stock hardcodes 3).
		$limit = max(1, (int) ($displaying_options['simple_triggers_limit'] ?? 3));

		// The 8.0 core moved trigger runtime state to trigger_rtdata (the
		// triggers table has no value column there); gate on the schema and
		// mirror each core's own query (8.0 CSvgGraphHelper.php:1169,
		// 7.4 CSvgGraphHelper.php:1034).
		$rtdata = !array_key_exists('value', DB::getSchema('triggers')['fields']);

		foreach ($metrics as &$metric) {
			if ($metric['options']['stacked'] == SVG_GRAPH_STACKED_ON) {
				continue;
			}

			// Single-function test folded into the query: the old per-trigger
			// COUNT(*) round trip made this an N+1 on boards with many
			// candidate triggers.
			$db_triggers = DBselect(
				'SELECT DISTINCT h.host,tr.description,tr.triggerid,tr.expression,tr.priority,'.
					($rtdata ? 'trd.value' : 'tr.value').
				' FROM triggers tr,'.($rtdata ? 'trigger_rtdata trd,' : '').'functions f,items i,hosts h'.
				' WHERE tr.triggerid=f.triggerid'.
				($rtdata ? ' AND trd.triggerid=f.triggerid' : '').
				" AND f.name IN ('last','min','avg','max')".
				' AND tr.status='.TRIGGER_STATUS_ENABLED.
				' AND i.itemid=f.itemid'.
				' AND h.hostid=i.hostid'.
				' AND f.itemid='.zbx_dbstr($metric['itemid']).
				' AND (SELECT COUNT(*) FROM functions f2 WHERE f2.triggerid=tr.triggerid)=1'.
				' ORDER BY tr.priority'
			);

			while ($limit && ($trigger = DBfetch($db_triggers))) {
				$trigger['expression'] = CMacrosResolverHelper::resolveTriggerExpressions([$trigger],
					['resolve_usermacros' => true, 'resolve_functionids' => false]
				)[0]['expression'];

				if (!preg_match('/^\{\d+\}\s*(?<operator>[><]=?|=)\s*(?<constant>.*)$/', $trigger['expression'],
						$matches)) {
					continue;
				}

				if ($number_parser->parse($matches['constant']) != CParser::PARSE_SUCCESS) {
					continue;
				}

				$value = $number_parser->calcValue();
				$constant = $matches['operator'].' '.$matches['constant'];

				// Inverted dataset: the line must sit on the drawn (negated)
				// scale; the label keeps the raw constant plus a marker. The
				// suffix rides inside 'constant' because the stock 7.4 trigger
				// element has no separate label_suffix input (8.0 does).
				if (($metric['options']['invert_values'] ?? CWidgetFieldDataSet::INVERT_VALUES_OFF)
						== CWidgetFieldDataSet::INVERT_VALUES_ON) {
					$value = -$value;
					$constant .= ' ('._('inverted').')';
				}

				$simple_triggers[] = [
					'axisy' => $metric['options']['axisy'],
					'value' => $value,
					'color' => CSeverityHelper::getColor((int) $trigger['priority']),
					'description' =>
						_('Trigger').NAME_DELIMITER.CMacrosResolverHelper::resolveTriggerName($trigger),
					'constant' => $constant,
					// 8.0 CSvgGraph reads this key unconditionally (CSvgGraph.php:1844);
					// 7.4 ignores it. Our suffix already rides inside 'constant'.
					'label_suffix' => ''
				];

				$limit--;
			}

			// Deliberate deviation from stock: stock keeps issuing one trigger
			// query per remaining metric after the trigger limit is spent;
			// nothing past this point can add a trigger, so stop querying.
			if (!$limit) {
				break;
			}
		}

		return $simple_triggers;
	}

	/**
	 * Find problems at given time period that matches specified problem options.
	 */
	private static function getProblems(array $metrics, array $problem_options, array $time_period, string $templateid,
			string $override_hostid): array {
		if ($problem_options['show_problems'] == SVG_GRAPH_PROBLEMS_OFF) {
			return [];
		}

		if ($templateid !== '' && $override_hostid !== '') {
			$override_host = API::Host()->get([
				'output' => ['name'],
				'hostids' => [$override_hostid]
			]);
			$problem_options['problemhosts'] = [$override_host[0]['name']];
		}

		$options = [
			'output' => ['eventid', 'objectid', 'name', 'severity', 'clock', 'r_eventid'],
			'selectAcknowledges' => ['action'],
			'problem_time_from' => $time_period['time_from'],
			'problem_time_till' => $time_period['time_to'],
			'symptom' => false,
			'preservekeys' => true
		];

		// Find triggers involved.
		if ($problem_options['problemhosts'] !== '') {
			$options['hostids'] = array_keys(API::Host()->get([
				'output' => [],
				'searchWildcardsEnabled' => true,
				'searchByAny' => true,
				'search' => [
					'name' => self::processPattern($problem_options['problemhosts'])
				],
				'preservekeys' => true
			]));

			// Return if no hosts found.
			if (!$options['hostids']) {
				return [];
			}
		}

		if ($problem_options['graph_item_problems'] == SVG_GRAPH_SELECTED_ITEM_PROBLEMS) {
			$itemids = [];

			foreach ($metrics as $metric) {
				$itemids += $metric['options']['aggregate_function'] != AGGREGATE_NONE
					? array_column($metric['items'], 'itemid', 'itemid')
					: [$metric['itemid'] => $metric['itemid']];
			}
			$itemids = array_values($itemids);
		}
		else {
			$itemids = null;
		}

		$options['objectids'] = array_keys(API::Trigger()->get([
			'output' => [],
			'hostids' => $options['hostids'] ?? null,
			'itemids' => $itemids,
			'monitored' => true,
			'preservekeys' => true
		]));

		unset($options['hostids']);

		// Return if no triggers found.
		if (!$options['objectids']) {
			return [];
		}

		// Add severity filter.
		if ($problem_options['severities']) {
			$options['severities'] = $problem_options['severities'];
		}

		// Add problem name filter.
		if ($problem_options['problem_name'] !== '') {
			$options['searchWildcardsEnabled'] = true;
			$options['search']['name'] = $problem_options['problem_name'];
		}

		// Add tags filter.
		if ($problem_options['tags']) {
			$options['evaltype'] = $problem_options['evaltype'];
			$options['tags'] = $problem_options['tags'];
		}

		$events = API::Event()->get($options);

		// Find end time for each problem.
		if ($events) {
			$r_events = API::Event()->get([
				'output' => ['clock'],
				'eventids' => array_column($events, 'r_eventid'),
				'preservekeys' => true
			]);

			// Add recovery times for each problem event.
			foreach ($events as &$event) {
				$event['r_clock'] = array_key_exists($event['r_eventid'], $r_events)
					? $r_events[$event['r_eventid']]['clock']
					: 0;
			}
			unset($event);
		}

		CArrayHelper::sort($events, [['field' => 'clock', 'order' => ZBX_SORT_DOWN]]);

		return $events;
	}

	/**
	 * Prepare an array to be used for hosts/items filtering.
	 *
	 * @param array $patterns Array of strings containing hosts/items patterns.
	 *
	 * @return array|mixed Returns array of patterns.
	 *                     Returns NULL if array contains '*' (so any possible host/item search matches).
	 */
	private static function processPattern(array $patterns): ?array {
		return in_array('*', $patterns, true) ? null : $patterns;
	}

	// One metric's broadcast itemids, the 8.0 rule (CSvgGraphHelper.php:1355):
	// a by-dataset aggregate answers for every backing item, anything else for
	// its single item. Synthetic metrics (formula datasets, itemid 0) are the
	// same many-items shape: they answer for their resolved operand items.
	private static function metricItemids(array $metric): array {
		$many = ($metric['options']['aggregate_grouping'] ?? null) == GRAPH_AGGREGATE_BY_DATASET
			|| empty($metric['itemid']);

		return $many && !empty($metric['items'])
			? array_column($metric['items'], 'itemid')
			: [$metric['itemid'] ?? 0];
	}

	/**
	 * Sort data points by clock field.
	 * Do not use this function directly. It serves as value_compare_func function for usort.
	 */
	private static function sortByClock(array $a, array $b): int {
		if ($a['clock'] == $b['clock']) {
			return 0;
		}

		return ($a['clock'] < $b['clock']) ? -1 : 1;
	}
}
