<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use API,
	CApiInputValidator;
use Zabbix\Widgets\CWidgetField;
use Zabbix\Widgets\Fields\CWidgetFieldMultiSelectGroup;
use Zabbix\Widgets\Fields\CWidgetFieldMultiSelectOverrideHost;

/**
 * Class for data set widget field used in Graph widget configuration Data set tab.
 */
class CWidgetFieldDataSet extends CWidgetField {

	public const DEFAULT_VIEW = CWidgetFieldDataSetView::class;
	public const DEFAULT_VALUE = [];

	public const DATASET_TYPE_SINGLE_ITEM = 0;
	public const DATASET_TYPE_PATTERN_ITEM = 1;
	public const DATASET_TYPE_FORMULA = 2;

	// Pattern-dataset Item filter: how a bound _itemid broadcast is applied.
	// ITEMIDS -> intersect broadcast ids with the pattern result (post-fetch).
	// TAGS    -> merge broadcast item-tags into item_tags and let Item.get
	//            re-match (replace-by-tag-name).
	public const ITEM_FILTER_ITEMIDS = 0;
	public const ITEM_FILTER_TAGS = 1;

	public const GRAPH_AGGREGATE_BY_NAME = 100;

	// Per-dataset "Color by thresholds" (THRESHOLDS-DESIGN.md §2/§5). Wire
	// values persist in widget_field - must not change. Honored only for
	// left-axis, non-stacked datasets; otherwise SILENT-IGNORE by the renderer
	// (no form error - core idiom for fields that lose meaning when another
	// option changes).
	public const THRESHOLD_COLORING_OFF = 0;
	public const THRESHOLD_COLORING_HARD = 1;
	public const THRESHOLD_COLORING_GRADIENT = 2;

	// Presentation-only inversion: values are fetched, aggregated and exported
	// raw; the drawn series is negated as the last data-prep step, and every
	// displayed value (hintbox, legend, exports) keeps the raw sign. Values
	// match Zabbix 8.0 SVG_GRAPH_INVERT_VALUES_* (8.0 defines.inc.php:1382) so
	// stored widget fields carry into the 8.0 core widget unchanged.
	public const INVERT_VALUES_OFF = 0;
	public const INVERT_VALUES_ON = 1;

	// Module-owned aggregation functions on top of stock AGGREGATE_*.
	// Wire values persist in widget_field so must not change across releases.
	// aggregateFunctionName() below is the module's display-name map for the
	// full set (stock + module-owned) - the stock CItemHelper map cannot name
	// 100/101.
	public const AGGREGATE_SUMAVG = 100;
	public const AGGREGATE_ITEMCOUNT = 101;
	// Percentile-over-time functions: honest only from RAW history (a percentile cannot be
	// derived from trends min/avg/max); trends-backed windows are refused, not estimated.
	public const AGGREGATE_P95 = 102;
	public const AGGREGATE_P99 = 103;

	/**
	 * Display names for aggregate functions, stock and module-owned alike.
	 * Lives here beside the 100/101 consts (folded in from the old
	 * RMECItemHelper) because stock CItemHelper::getAggregateFunctionName()
	 * cannot name the module-owned functions.
	 */
	public static function aggregateFunctionName(int $function): string {
		static $names;

		if ($names === null) {
			$names = [
				AGGREGATE_NONE => _('not used'),
				AGGREGATE_MIN => _('min'),
				AGGREGATE_MAX => _('max'),
				AGGREGATE_AVG => _('avg'),
				AGGREGATE_COUNT => _('count'),
				AGGREGATE_SUM => _('sum'),
				AGGREGATE_FIRST => _('first'),
				AGGREGATE_LAST => _('last'),
				self::AGGREGATE_SUMAVG => _('sumOfAvg'),
				self::AGGREGATE_ITEMCOUNT => _('itemCount'),
				self::AGGREGATE_P95 => _('p95'),
				self::AGGREGATE_P99 => _('p99')
			];
		}

		// Unknown id (lax API write): degrade readably instead of a TypeError.
		return $names[$function] ?? _('unknown');
	}

	// Predefined colors for data-sets in JSON format. Each next data set takes next sequential value from palette.
	public const DEFAULT_COLOR_PALETTE = [
		'FFD54F', '0EC9AC', '524BBC', 'ED1248', 'D1E754', '2AB5FF', '385CC7', 'EC1594', 'BAE37D', '6AC8FF', 'EE2B29',
		'3CA20D', '6F4BBC', '00A1FF', 'F3601B', '1CAE59', '45CFDB', '894BBC', '6D6D6D'
	];

	// First palette from predefined palettes.
	private const DEFAULT_PALETTE = 0;

	public function __construct(string $name, ?string $label = null) {
		parent::__construct($name, $label);

		$this
			->setDefault(self::DEFAULT_VALUE)
			->setValidationRules(['type' => API_OBJECTS, 'fields' => [
				'dataset_type'			=> ['type' => API_INT32, 'in' => implode(',', [self::DATASET_TYPE_SINGLE_ITEM, self::DATASET_TYPE_PATTERN_ITEM, self::DATASET_TYPE_FORMULA])],
				'formula'				=> ['type' => API_STRING_UTF8, 'length' => 2048],
				'formula_units'			=> ['type' => API_STRING_UTF8, 'length' => 255],
				'formula_interval'		=> ['type' => API_STRING_UTF8, 'length' => 32],
				'hosts'					=> ['type' => API_STRINGS_UTF8],
				'items'					=> ['type' => API_STRINGS_UTF8],
				'groupids'				=> ['type' => API_ANY],
				'host_tags_evaltype'		=> ['type' => API_INT32, 'in' => implode(',', [TAG_EVAL_TYPE_AND_OR, TAG_EVAL_TYPE_OR])],
				'item_filter_type'		=> ['type' => API_INT32, 'in' => implode(',', [self::ITEM_FILTER_ITEMIDS, self::ITEM_FILTER_TAGS])],
				'item_filter_required'	=> ['type' => API_INT32, 'in' => '0,1'],
				'item_tags_evaltype'		=> ['type' => API_INT32, 'in' => implode(',', [TAG_EVAL_TYPE_AND_OR, TAG_EVAL_TYPE_OR])],
				'item_tags'				=> ['type' => API_OBJECTS, 'default' => [], 'fields' => [
					'tag'		=> ['type' => API_STRING_UTF8, 'flags' => API_REQUIRED, 'length' => 255],
					'operator'	=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [TAG_OPERATOR_LIKE, TAG_OPERATOR_EQUAL, TAG_OPERATOR_NOT_LIKE, TAG_OPERATOR_NOT_EQUAL, TAG_OPERATOR_EXISTS, TAG_OPERATOR_NOT_EXISTS])],
					'value'		=> ['type' => API_STRING_UTF8, 'flags' => API_REQUIRED, 'length' => 255]
				]],
				'host_tags'				=> ['type' => API_OBJECTS, 'default' => [], 'fields' => [
					'tag'		=> ['type' => API_STRING_UTF8, 'flags' => API_REQUIRED, 'length' => 255],
					'operator'	=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [TAG_OPERATOR_LIKE, TAG_OPERATOR_EQUAL, TAG_OPERATOR_NOT_LIKE, TAG_OPERATOR_NOT_EQUAL, TAG_OPERATOR_EXISTS, TAG_OPERATOR_NOT_EXISTS])],
					'value'		=> ['type' => API_STRING_UTF8, 'flags' => API_REQUIRED, 'length' => 255]
				]],
				'itemids'				=> ['type' => API_IDS],
				'references'			=> ['type' => API_STRINGS_UTF8],
				'color'					=> ['type' => API_COLOR, 'flags' => API_NOT_EMPTY],
				'color_palette'			=> ['type' => API_INT32, 'flags' => API_NOT_EMPTY],
				'type'					=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [SVG_GRAPH_TYPE_LINE, SVG_GRAPH_TYPE_POINTS, SVG_GRAPH_TYPE_STAIRCASE, SVG_GRAPH_TYPE_BAR])],
				'stacked'				=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [SVG_GRAPH_STACKED_OFF, SVG_GRAPH_STACKED_ON])],
				'width'					=> ['type' => API_INT32, 'in' => '0:10'],
				'pointsize'				=> ['type' => API_INT32, 'in' => '1:10'],
				'transparency'			=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => '0:10'],
				'fill'					=> ['type' => API_INT32, 'in' => '0:10'],
				'missingdatafunc'		=> ['type' => API_INT32, 'in' => implode(',', [SVG_GRAPH_MISSING_DATA_NONE, SVG_GRAPH_MISSING_DATA_CONNECTED, SVG_GRAPH_MISSING_DATA_TREAT_AS_ZERO, SVG_GRAPH_MISSING_DATA_LAST_KNOWN])],
				'axisy'					=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [GRAPH_YAXIS_SIDE_LEFT, GRAPH_YAXIS_SIDE_RIGHT])],
				'invert_values'				=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [self::INVERT_VALUES_OFF, self::INVERT_VALUES_ON])],
				'timeshift'				=> ['type' => API_TIME_UNIT, 'flags' => API_REQUIRED, 'in' => implode(':', [ZBX_MIN_TIMESHIFT, ZBX_MAX_TIMESHIFT])],
				'aggregate_function'	=> ['type' => API_INT32, 'flags' => API_REQUIRED, 'in' => implode(',', [AGGREGATE_NONE, AGGREGATE_MIN, AGGREGATE_MAX, AGGREGATE_AVG, AGGREGATE_COUNT, AGGREGATE_SUM, AGGREGATE_FIRST, AGGREGATE_LAST, self::AGGREGATE_SUMAVG, self::AGGREGATE_ITEMCOUNT, self::AGGREGATE_P95, self::AGGREGATE_P99])],
				'aggregate_interval'	=> ['type' => API_MULTIPLE, 'rules' => [
					['if' => ['field' => 'aggregate_function', 'in' => implode(',', [AGGREGATE_MIN, AGGREGATE_MAX, AGGREGATE_AVG, AGGREGATE_COUNT, AGGREGATE_SUM, AGGREGATE_FIRST, AGGREGATE_LAST, self::AGGREGATE_SUMAVG, self::AGGREGATE_ITEMCOUNT, self::AGGREGATE_P95, self::AGGREGATE_P99])], 'type' => API_TIME_UNIT, 'flags' => API_REQUIRED | API_NOT_EMPTY | API_TIME_UNIT_WITH_YEAR, 'in' => implode(':', [1, ZBX_MAX_TIMESHIFT])],
					['else' => true, 'type' => API_STRING_UTF8, 'in' => GRAPH_AGGREGATE_DEFAULT_INTERVAL]
				]],
				'aggregate_grouping'	=> ['type' => API_INT32, 'in' => implode(',', [GRAPH_AGGREGATE_BY_ITEM, GRAPH_AGGREGATE_BY_DATASET, self::GRAPH_AGGREGATE_BY_NAME])],
				'approximation'			=> ['type' => API_INT32, 'in' => implode(',', [APPROXIMATION_MIN, APPROXIMATION_AVG, APPROXIMATION_MAX, APPROXIMATION_ALL])],
				'data_set_label'		=> ['type' => API_STRING_UTF8, 'length' => 255],
				'override_hostid'		=> ['type' => API_ANY],
				'custom_multiplier'		=> ['type' => API_NUMERIC],
				'threshold_coloring'		=> ['type' => API_INT32, 'in' => implode(',', [self::THRESHOLD_COLORING_OFF, self::THRESHOLD_COLORING_HARD, self::THRESHOLD_COLORING_GRADIENT])]
			]]);
	}

	public function setValue($value): self {
		$data_sets = [];

		foreach ((array) $value as $data_set) {
			if (array_key_exists('color', $data_set) && $data_set['color'] === 'RANDOM') {
				unset($data_set['color']);
				$data_set['color_palette'] = '2';
			}

			if (array_key_exists('color', $data_set) && is_array($data_set['color'])) {
				// Distinct palette colors per RANDOM row - a fixed substitute
				// would render every "random" item identically.
				$random_index = 0;

				foreach ($data_set['color'] as $key => $color_value) {
					if ($color_value === 'RANDOM') {
						$data_set['color'][$key] = self::DEFAULT_COLOR_PALETTE[
							$random_index % count(self::DEFAULT_COLOR_PALETTE)
						];
						$random_index++;
					}
				}
			}

			if (array_key_exists('dataset_label', $data_set)) {
				$data_set['data_set_label'] = $data_set['dataset_label'];
				unset($data_set['dataset_label']);
			}

			if (array_key_exists('itemids', $data_set)) {
				$data_set['itemids'] = array_values($data_set['itemids']);
			}

			$data_sets[] = $data_set + self::getDefaults();
		}

		return parent::setValue($data_sets);
	}

	public static function getDefaults(): array {
		return [
			'dataset_type' => self::DATASET_TYPE_PATTERN_ITEM,
			'formula' => '',
			'formula_units' => '',
			'formula_interval' => '',
			'hosts' => [],
			'items' => [],
			'groupids' => [],
			'host_tags' => [],
			'host_tags_evaltype' => TAG_EVAL_TYPE_AND_OR,
			'item_tags' => [],
			'item_tags_evaltype' => TAG_EVAL_TYPE_AND_OR,
			'item_filter_type' => self::ITEM_FILTER_ITEMIDS,
			'item_filter_required' => 0,
			'itemids' => [],
			'references' => [],
			'color_palette' => self::DEFAULT_PALETTE,
			'type' => SVG_GRAPH_TYPE_LINE,
			'stacked' => SVG_GRAPH_STACKED_OFF,
			'width' => SVG_GRAPH_DEFAULT_WIDTH,
			'pointsize' => SVG_GRAPH_DEFAULT_POINTSIZE,
			'transparency' => SVG_GRAPH_DEFAULT_TRANSPARENCY,
			'fill' => SVG_GRAPH_DEFAULT_FILL,
			'axisy' => GRAPH_YAXIS_SIDE_LEFT,
			'invert_values' => self::INVERT_VALUES_OFF,
			'timeshift' => '',
			'missingdatafunc' => SVG_GRAPH_MISSING_DATA_NONE,
			'aggregate_function' => AGGREGATE_NONE,
			'aggregate_interval' => GRAPH_AGGREGATE_DEFAULT_INTERVAL,
			'aggregate_grouping' => GRAPH_AGGREGATE_BY_ITEM,
			'approximation' => APPROXIMATION_AVG,
			'data_set_label' => '',
			'override_hostid' => [],
			'custom_multiplier' => '',
			'threshold_coloring' => self::THRESHOLD_COLORING_OFF
		];
	}

	public static function getItemNames(array $itemids, bool $resolve_macros): array {
		$names = [];

		$items = API::Item()->get([
			'output' => ['itemid', 'hostid', $resolve_macros ? 'name_resolved' : 'name'],
			'selectHosts' => ['hostid', 'name'],
			'webitems' => true,
			'itemids' => $itemids,
			'preservekeys' => true
		]);

		if (!$items) {
			return $names;
		}

		foreach ($items as $item) {
			$hosts = array_column($item['hosts'], 'name', 'hostid');
			$names[$item['itemid']] = $resolve_macros
				? $hosts[$item['hostid']].NAME_DELIMITER.$item['name_resolved']
				: $hosts[$item['hostid']].NAME_DELIMITER.$item['name'];
		}

		return $names;
	}

	public static function getGroupNames(array $groupids): array {
		if (!$groupids) {
			return [];
		}

		return API::HostGroup()->get([
			'output' => ['groupid', 'name'],
			'groupids' => $groupids,
			'preservekeys' => true
		]);
	}

	public function validate(bool $strict = false): array {
		if (!$strict) {
			return [];
		}

		$validation_rules = $this->getValidationRules($strict);
		$value = $this->getValue();
		$label = $this->getErrorLabel();

		if (!$value) {
			if (!CApiInputValidator::validate($validation_rules, $value, $label, $error)) {
				return [$error];
			}
		}
		else {
			$validation_rules['type'] = API_OBJECT;
		}

		foreach ($value as $index => &$data) {
			$validation_rules_by_type = $validation_rules;

			// Drop empty tag rows (blank tag + blank value) so an untouched
			// tag table means "no tag filter", same as CWidgetFieldTags.
			if (array_key_exists('host_tags', $data) && is_array($data['host_tags'])) {
				$data['host_tags'] = array_values(array_filter($data['host_tags'],
					static fn($t) => is_array($t) && (($t['tag'] ?? '') !== '' || ($t['value'] ?? '') !== '')
				));
			}

			if (array_key_exists('item_tags', $data) && is_array($data['item_tags'])) {
				$data['item_tags'] = array_values(array_filter($data['item_tags'],
					static fn($t) => is_array($t) && (($t['tag'] ?? '') !== '' || ($t['value'] ?? '') !== '')
				));
			}

			if ($data['dataset_type'] == self::DATASET_TYPE_SINGLE_ITEM) {
				$validation_rules_by_type['fields']['itemids']['flags'] |= API_REQUIRED;
				$validation_rules_by_type['fields']['references']['flags'] |= API_REQUIRED;
				$validation_rules_by_type['fields']['color']['type'] = API_COLORS;

				unset($data['hosts'], $data['items'], $data['groupids'],
					$data['host_tags'], $data['host_tags_evaltype'],
					$data['item_tags'], $data['item_tags_evaltype'], $data['item_filter_type'],
					$data['item_filter_required']
				);
			}
			elseif ($data['dataset_type'] == self::DATASET_TYPE_FORMULA) {
				$validation_rules_by_type['fields']['formula']['flags'] = API_REQUIRED | API_NOT_EMPTY;

				// Keep hosts/groupids/override_hostid: together they scope
				// /*/key and //key queries in the formula, resolved exactly
				// the way a pattern dataset resolves its host set (Override
				// host wins; else hosts-pattern intersected with Host groups).
				unset($data['items'], $data['itemids'], $data['references'],
					$data['item_tags'], $data['item_tags_evaltype'], $data['item_filter_type'],
					$data['item_filter_required']
				);
			}
			else {
				// Host scope is optional: any of {groupids, hosts, host_tags}
				// may narrow the population. With none set the resolver
				// short-circuits to an empty result (see RMECSvgGraphHelper), so
				// there is no "match everything" fallback to guard against.
				$validation_rules_by_type['fields']['items']['flags'] |= API_REQUIRED;

				// itemids on a pattern dataset is an OPTIONAL broadcast-fed
				// filter (ds.N.itemids.0._reference). Keep both itemids and
				// references through validation so a bound widget reference
				// survives save/load and toApi() emits the
				// ds.N.itemids.M._reference field; getMetricsPattern() pushes
				// the resolved broadcast into Item.get as an itemids filter
				// (empty / '000000' = no filter). API_ANY so an unset filter
				// ([]) passes, as does the stored {_reference} form the
				// dot-path parser produces on edit-form load.
				$validation_rules_by_type['fields']['itemids'] = ['type' => API_ANY];
				$validation_rules_by_type['fields']['references'] = ['type' => API_ANY];
			}

			if (!CApiInputValidator::validate($validation_rules_by_type, $data, $label.'/'.($index + 1), $error)) {
				return [$error];
			}

			if ($data['dataset_type'] == self::DATASET_TYPE_SINGLE_ITEM) {
				foreach ($data['itemids'] as $i => &$item_spec) {
					if ($item_spec == 0) {
						if (($data['references'][$i] ?? '') === '') {
							return [_s('Invalid parameter "%1$s": %2$s.', $label.'/'.($index + 1),
								_('referred widget is unavailable')
							)];
						}

						$item_spec = [CWidgetField::FOREIGN_REFERENCE_KEY => $data['references'][$i]];
					}
				}
				unset($item_spec);

				unset($data['references']);
			}

			if ($data['dataset_type'] == self::DATASET_TYPE_PATTERN_ITEM) {
				// Normalize the optional broadcast-fed filter to
				// one canonical shape so toApi() always emits
				// ds.N.itemids.0._reference and the edit view has one value to
				// render. Accepts: nothing / {_reference:X} (form submit) /
				// [{_reference:X}] (stored-field reparse) / 0 + references[0]
				// (single-item-style). An empty reference means "no filter",
				// not an error.
				$ref = '';

				if (is_array($data['itemids'])) {
					if (array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data['itemids'])) {
						$ref = (string) $data['itemids'][CWidgetField::FOREIGN_REFERENCE_KEY];
					}
					elseif (isset($data['itemids'][0])
							&& is_array($data['itemids'][0])
							&& array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $data['itemids'][0])) {
						$ref = (string) $data['itemids'][0][CWidgetField::FOREIGN_REFERENCE_KEY];
					}
					elseif (($data['references'][0] ?? '') !== '') {
						$ref = (string) $data['references'][0];
					}
				}

				$data['itemids'] = $ref !== ''
					? [[CWidgetField::FOREIGN_REFERENCE_KEY => $ref]]
					: [];

				unset($data['references']);
			}

			if ($data['dataset_type'] == self::DATASET_TYPE_FORMULA) {
				// Reuse Zabbix's own calc-item validator (CExpressionParser +
				// CExpressionValidator with 'calculated' => true) so users get
				// the exact same errors they'd see on a real calculated item.
				$fv = new \CCalcFormulaValidator();
				if (!$fv->validate($data['formula'])) {
					return [_s('Invalid parameter "%1$s": %2$s.',
						$label.'/'.($index + 1).'/'._('Formula'), $fv->getError()
					)];
				}

				if ($data['formula_interval'] !== '') {
					$sip = new \CSimpleIntervalParser();
					if ($sip->parse($data['formula_interval']) != \CParser::PARSE_SUCCESS
							|| timeUnitToSeconds($data['formula_interval']) < 1) {
						return [_s('Invalid parameter "%1$s": %2$s.',
							$label.'/'.($index + 1).'/'._('Bucket interval'), _('a time unit is expected')
						)];
					}
				}
			}

			if (!$this->isTemplateDashboard()) {
				if ($data['dataset_type'] != self::DATASET_TYPE_SINGLE_ITEM) {
					$groupids_field = new CWidgetFieldMultiSelectGroup('groupids',
						$label.'/'.($index + 1).'/'._('Host groups')
					);
					$groupids_field->setValue($data['groupids']);

					if ($errors = $groupids_field->validate($strict)) {
						return $errors;
					}

					$data['groupids'] = $groupids_field->getValue();
				}

				$override_host_field = new CWidgetFieldMultiSelectOverrideHost('override_hostid',
					$label.'/'.($index + 1).'/'._('Override host')
				);
				$override_host_field->setValue($data['override_hostid']);

				if ($errors = $override_host_field->validate($strict)) {
					return $errors;
				}

				$data['override_hostid'] = $override_host_field->getValue();
			}
		}
		unset($data);

		$this->setValue($value);

		return [];
	}

	public function toApi(array &$widget_fields = []): void {
		$dataset_fields = [
			'dataset_type' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'host_tags_evaltype' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'item_tags_evaltype' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'item_filter_type' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'item_filter_required' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'formula' => ZBX_WIDGET_FIELD_TYPE_STR,
			'formula_units' => ZBX_WIDGET_FIELD_TYPE_STR,
			'formula_interval' => ZBX_WIDGET_FIELD_TYPE_STR,
			'type' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'stacked' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'width' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'pointsize' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'transparency' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'fill' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'axisy' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'invert_values' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'timeshift' => ZBX_WIDGET_FIELD_TYPE_STR,
			'missingdatafunc' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'aggregate_function' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'aggregate_interval' => ZBX_WIDGET_FIELD_TYPE_STR,
			'aggregate_grouping' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'approximation' => ZBX_WIDGET_FIELD_TYPE_INT32,
			'data_set_label' => ZBX_WIDGET_FIELD_TYPE_STR,
			'custom_multiplier' => ZBX_WIDGET_FIELD_TYPE_STR,
			'threshold_coloring' => ZBX_WIDGET_FIELD_TYPE_INT32
		];

		$dataset_defaults = self::getDefaults();

		foreach ($this->getValue() as $index => $value) {
			foreach ($value['hosts'] as $host_index => $pattern_host) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.hosts.'.$host_index,
					'value' => $pattern_host
				];
			}

			foreach ($value['host_tags'] as $tag_index => $tag) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.host_tags.'.$tag_index.'.tag',
					'value' => $tag['tag']
				];
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_INT32,
					'name' => $this->name.'.'.$index.'.host_tags.'.$tag_index.'.operator',
					'value' => $tag['operator']
				];
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.host_tags.'.$tag_index.'.value',
					'value' => $tag['value']
				];
			}

			foreach ($value['item_tags'] as $tag_index => $tag) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.item_tags.'.$tag_index.'.tag',
					'value' => $tag['tag']
				];
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_INT32,
					'name' => $this->name.'.'.$index.'.item_tags.'.$tag_index.'.operator',
					'value' => $tag['operator']
				];
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.item_tags.'.$tag_index.'.value',
					'value' => $tag['value']
				];
			}

			foreach ($value['items'] as $item_index => $pattern_item) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.items.'.$item_index,
					'value' => $pattern_item
				];
			}

			if (array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $value['groupids'])) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.groupids.'.CWidgetField::FOREIGN_REFERENCE_KEY,
					'value' => $value['groupids'][CWidgetField::FOREIGN_REFERENCE_KEY]
				];
			}
			else {
				foreach ($value['groupids'] as $group_index => $groupid) {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_GROUP,
						'name' => $this->name.'.'.$index.'.groupids.'.$group_index,
						'value' => $groupid
					];
				}
			}

			foreach ($value['itemids'] as $item_index => $item_spec) {
				if (is_array($item_spec)) {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_STR,
						'name' => $this->name.'.'.$index.'.itemids.'.$item_index.'.'.
							CWidgetField::FOREIGN_REFERENCE_KEY,
						'value' => $item_spec[CWidgetField::FOREIGN_REFERENCE_KEY]
					];
				}
				else {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_ITEM,
						'name' => $this->name.'.'.$index.'.itemids.'.$item_index,
						'value' => $item_spec
					];
				}
			}

			// Field "color" stored as array for dataset type DATASET_TYPE_SINGLE_ITEM (0)
			if ($value['dataset_type'] == self::DATASET_TYPE_SINGLE_ITEM) {
				foreach ($value['color'] as $color_index => $color) {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_STR,
						'name' => $this->name.'.'.$index.'.color.'.$color_index,
						'value' => $color
					];
				}
			}
			else {
				if (array_key_exists('color', $value)) {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_STR,
						'name' => $this->name.'.'.$index.'.color',
						'value' => $value['color']
					];
				}
				elseif (array_key_exists('color_palette', $value)) {
					$widget_fields[] = [
						'type' => ZBX_WIDGET_FIELD_TYPE_INT32,
						'name' => $this->name.'.'.$index.'.color_palette',
						'value' => $value['color_palette']
					];
				}
			}

			if (array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $value['override_hostid'])) {
				$widget_fields[] = [
					'type' => ZBX_WIDGET_FIELD_TYPE_STR,
					'name' => $this->name.'.'.$index.'.override_hostid.'.CWidgetField::FOREIGN_REFERENCE_KEY,
					'value' => $value['override_hostid'][CWidgetField::FOREIGN_REFERENCE_KEY]
				];
			}

			// Other dataset fields are stored if different from the defaults.
			foreach ($dataset_fields as $name => $type) {
				if ($value[$name] !== null && $value[$name] != $dataset_defaults[$name]) {
					$widget_fields[] = [
						'type' => $type,
						'name' => $this->name.'.'.$index.'.'.$name,
						'value' => $value[$name]
					];
				}
			}
		}
	}

	protected function getValidationRules(bool $strict = false): array {
		$validation_rules = parent::getValidationRules($strict);

		if (($this->getFlags() & self::FLAG_NOT_EMPTY) !== 0) {
			self::setValidationRuleFlag($validation_rules, API_NOT_EMPTY);
			self::setValidationRuleFlag($validation_rules['fields']['items'], API_NOT_EMPTY);
			self::setValidationRuleFlag($validation_rules['fields']['itemids'], API_NOT_EMPTY);
			self::setValidationRuleFlag($validation_rules['fields']['references'], API_NOT_EMPTY);
		}

		return $validation_rules;
	}
}
