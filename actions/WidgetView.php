<?php declare(strict_types = 0);
/*
 * Axis rescale, series hide/show, and stacked re-computation are handled
 * client-side (D3) from the raw metric payload emitted by RMECSvgGraphHelper;
 * the server draws frame 0 only.
 */


namespace Modules\RMESvgGraph\Actions;

use CControllerDashboardWidgetView,
	CControllerResponseData,
	CCsrfTokenHelper,
	CNumberParser,
	CParser,
	CProfile,
	CRangeTimeParser;

use Modules\RMESvgGraph\Includes\{
	CExtendedAggregates,
	RMECSvgGraphHelper,
	WidgetForm,
	CWidgetFieldDataSet
};

use Modules\RMESvgGraph\Widget;

class WidgetView extends CControllerDashboardWidgetView {

	private const GRAPH_WIDTH_MIN = 1;
	// 8.0 WidgetView.php:32::35 bounds; a request beyond them is not a real canvas.
	private const GRAPH_WIDTH_MAX = 8000;
	private const GRAPH_HEIGHT_MIN = 1;
	private const GRAPH_HEIGHT_MAX = 4500;

	public const SVG_GRAPH_SUPPRESS_ZEROS_TRUE = 1;
	public const SVG_GRAPH_SUPPRESS_ZEROS_FALSE = 0;

	public const COLOR_BLIND_FRIENDLY_PALETTE = [
		'377EB8', 'FF7F00', '4DAF4A', 'F781BF', 'A65628', '984EA3',
		'999999', 'E41A1C', 'DEDE00', '17BECF', '8C564B', 'FFCC80',
		'66C2A5', 'FC8D62', '8DA0CB', 'E78AC3', 'A6D854', 'FFD92F',
		'E5C494', 'B3B3B3', '1B9E77', 'D95F02', '7570B3', 'E7298A'
	];

	protected function init(): void {
		parent::init();

		$this->addValidationRules([
			'contents_width' => 'int32|ge '.self::GRAPH_WIDTH_MIN.'|le '.self::GRAPH_WIDTH_MAX,
			'contents_height' => 'int32|ge '.self::GRAPH_HEIGHT_MIN.'|le '.self::GRAPH_HEIGHT_MAX,
			'has_custom_time_period' => 'in 1',
			'preview' => 'in 1',
			// Undeclared inputs are dropped by validation, so the runtime-state read
			// (hasInput('widgetid')) needs this declared. Not 'required': unsaved and
			// template widgets legitimately request without it and degrade to ''.
			'widgetid' => 'db widget.widgetid'
		]);
	}

	protected function doAction(): void {
		$width = (int) $this->getInput('contents_width', self::GRAPH_WIDTH_MIN);
		$height = (int) $this->getInput('contents_height', self::GRAPH_HEIGHT_MIN);
		$has_custom_time_period = $this->hasInput('has_custom_time_period');
		$preview = $this->hasInput('preview'); // Configuration preview.

		$parser = new CNumberParser(['with_size_suffix' => true, 'with_time_suffix' => true]);

		$percentile_left_value = $parser->parse($this->fields_values['percentile_left_value']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		$percentile_right_value = $parser->parse($this->fields_values['percentile_right_value']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		$lefty_min = $parser->parse($this->fields_values['lefty_min']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		$lefty_max = $parser->parse($this->fields_values['lefty_max']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		$righty_min = $parser->parse($this->fields_values['righty_min']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		$righty_max = $parser->parse($this->fields_values['righty_max']) == CParser::PARSE_SUCCESS
			? $parser->calcValue()
			: null;

		// Thresholds: the wire carries threshold
		// VALUES + config only never pixel positions. Values resolve to floats
		// here (suffixed numbers allowed in Absolute mode; Percentage mode is
		// plain 0-100, enforced by WidgetForm); the client maps value -> pixel
		// from the scale active at each paint pass.
		$th_rows = [];

		// Threshold axis binding is CONFIG-declared:
		// LEFT by default; RIGHT if and only if EVERY dataset is assigned to
		// the right axis in its config. Never derived from which metrics
		// happen to resolve (a left pattern matching nothing must not flip the
		// binding). Overrides that reassign axisy are deliberately ignored by
		// this determination (whether an override matches is data-dependent).
		// Empty/malformed ds lists (possible via lax API writes) keep the LEFT
		// default: absence of left-axis config must not flip the binding any
		// more than a non-matching left pattern does (audit finding).
		$th_axis_right = count($this->fields_values['ds']) > 0;

		foreach ($this->fields_values['ds'] as $th_ds) {
			if (!is_array($th_ds) || ($th_ds['axisy'] ?? GRAPH_YAXIS_SIDE_LEFT) != GRAPH_YAXIS_SIDE_RIGHT) {
				$th_axis_right = false;
				break;
			}
		}

		// Binary suffixes (1K = 1024) when the user declared them: the explicit
		// toggle OR static units on the BOUND axis that are binary
		// (isBinaryUnits, gauge idiom). Never derived from resolved metric
		// units.
		$th_binary = $this->fields_values['th_binary'] == 1
			|| ($th_axis_right
				? ($this->fields_values['righty'] == SVG_GRAPH_AXIS_ON
					&& $this->fields_values['righty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC
					&& isBinaryUnits($this->fields_values['righty_static_units']))
				: ($this->fields_values['lefty'] == SVG_GRAPH_AXIS_ON
					&& $this->fields_values['lefty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC
					&& isBinaryUnits($this->fields_values['lefty_static_units'])));

		$th_parser = $this->fields_values['th_mode'] == Widget::TH_MODE_PERCENTAGE
			? new CNumberParser()
			: new CNumberParser([
				'with_size_suffix' => true,
				'with_time_suffix' => true,
				'is_binary_size' => $th_binary
			]);

		foreach ($this->fields_values['thresholds'] as $row) {
			if ($th_parser->parse($row['threshold']) == CParser::PARSE_SUCCESS) {
				$th_rows[] = [
					'value' => (float) $th_parser->calcValue(),
					'color' => $row['color']
				];
			}
		}

		usort($th_rows, static fn(array $a, array $b) => $a['value'] <=> $b['value']);

		// Worst (highest) absolute threshold for the legend "breach %" column
		// and the breach rail; percentage-mode thresholds are axis-relative and
		// stay out of both (documented limitation).
		$th_worst = ($th_rows && $this->fields_values['th_mode'] == Widget::TH_MODE_ABSOLUTE)
			? (float) end($th_rows)['value']
			: null;

		$graph_data = [
			'data_sets' => array_values($this->fields_values['ds']),
			'data_source' => $this->fields_values['source'],
			'hintbox_sort' => $this->fields_values['hintbox_sort'],
			'fix_time_period' => ($this->isTemplateDashboard() && !$this->fields_values['override_hostid'])
				|| $has_custom_time_period,
			'displaying' => [
				'show_simple_triggers' => $this->fields_values['simple_triggers'] == SVG_GRAPH_SIMPLE_TRIGGERS_ON,
				'simple_triggers_limit' => (int) $this->fields_values['simple_triggers_limit'],
				'show_working_time' => $this->fields_values['working_time'] == SVG_GRAPH_WORKING_TIME_ON,
				'show_hostnames' => $this->isTemplateDashboard()
					? SVG_GRAPH_LABELS_IN_HOSTNAMES_HIDE
					: $this->fields_values['show_hostnames'],
				'show_percentile_left' => $this->fields_values['percentile_left'] == SVG_GRAPH_PERCENTILE_LEFT_ON,
				'percentile_left_value' => $percentile_left_value,
				'show_percentile_right' => $this->fields_values['percentile_right'] == SVG_GRAPH_PERCENTILE_RIGHT_ON,
				'percentile_right_value' => $percentile_right_value,
				'show_suppress_zero_values' => $this->fields_values['suppress_zero_values'] == SVG_GRAPH_SUPPRESS_ZEROS_TRUE
			],
			'time_period' => [
				'time_from' => null,
				'time_to' => null
			],
			'axes' => [
				'show_left_y_axis' => $this->fields_values['lefty'] == SVG_GRAPH_AXIS_ON,
				'left_y_scale' => $this->fields_values['lefty_scale'],
				'left_y_min' => $lefty_min,
				'left_y_max' => $lefty_max,
				'left_y_units' => $this->fields_values['lefty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC
					? $this->fields_values['lefty_static_units']
					: null,
				'left_y_unsigned' => $this->fields_values['lefty_unsigned'] == SVG_GRAPH_AXIS_UNSIGNED_ON,
				'show_right_y_axis' => $this->fields_values['righty'] == SVG_GRAPH_AXIS_ON,
				'right_y_scale' => $this->fields_values['righty_scale'],
				'right_y_min' => $righty_min,
				'right_y_max' => $righty_max,
				'right_y_units' => $this->fields_values['righty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC
					? $this->fields_values['righty_static_units']
					: null,
				'right_y_unsigned' => $this->fields_values['righty_unsigned'] == SVG_GRAPH_AXIS_UNSIGNED_ON,
				'show_x_axis' => $this->fields_values['axisx'] == SVG_GRAPH_AXIS_ON
			],
			'legend' => [
				'show_legend' => $this->fields_values['legend'] == WidgetForm::LEGEND_ON,
				'legend_position' => (int) $this->fields_values['legend_position'],
				'legend_width_pct' => (int) $this->fields_values['legend_width_pct'],
				'legend_columns' => $this->fields_values['legend_columns'],
				'legend_lines' => $this->fields_values['legend_lines'],
				'legend_lines_mode' => $this->fields_values['legend_lines_mode'],
				'legend_statistic' => $this->fields_values['legend_statistic'],
				'legend_stat_cols' => $this->fields_values['legend_stat_cols'],
				'rate_base' => (int) $this->fields_values['legend_stat_rate_base'],
				'th_worst' => $th_worst,
				'th_axis_right' => $th_axis_right,
				'rate_coverage' => (string) $this->fields_values['legend_stat_rate_coverage'],
				'show_aggregation' => $this->fields_values['legend_aggregation'] == WidgetForm::LEGEND_AGGREGATION_ON
			],
			'problems' => [
				'show_problems' => $this->fields_values['show_problems'] == SVG_GRAPH_PROBLEMS_ON,
				'graph_item_problems' => $this->fields_values['graph_item_problems'] == SVG_GRAPH_SELECTED_ITEM_PROBLEMS,
				'problemhosts' => $this->isTemplateDashboard() ? '' : $this->fields_values['problemhosts'],
				'severities' => $this->fields_values['severities'],
				'problem_name' => $this->fields_values['problem_name'],
				'evaltype' => $this->fields_values['evaltype'],
				'tags' => $this->fields_values['tags']
			],
			'overrides' => array_values($this->fields_values['or']),
			'templateid' => $this->getInput('templateid', ''),
			'override_hostid' => $this->fields_values['override_hostid']
				? $this->fields_values['override_hostid'][0]
				: ''
		];

		$range_time_parser = new CRangeTimeParser();

		$range_time_parser->parse($this->fields_values['time_period']['from']);
		$graph_data['time_period']['time_from'] = $range_time_parser->getDateTime(true)->getTimestamp();
		$range_time_parser->parse($this->fields_values['time_period']['to']);
		$graph_data['time_period']['time_to'] = $range_time_parser->getDateTime(true)->getTimestamp();

		foreach ($graph_data['data_sets'] as &$ds) {
			if (!isset($ds['dataset_type']) || (int)$ds['dataset_type'] !== CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM) {
				continue;
			}

			$newItemids = [];
			$newColors = [];

			foreach ($ds['itemids'] as $index => $itemidEntry) {
				if (is_string($itemidEntry) && strpos($itemidEntry, '[') === 0) {
					$itemids = json_decode($itemidEntry, true);
					if (!is_array($itemids)) {
						continue;
					}

					$isSingleItem = (count($itemids) === 1);
					$fallbackColor = isset($ds['color'][$index]) ? $ds['color'][$index] : '';

					$colorIndex = 0;
					foreach ($itemids as $itemid) {
						$newItemids[] = $itemid['itemid'];

						if (isset($itemid['color']) && $itemid['color'] !== '') {
							$newColors[] = strtoupper($itemid['color']);
						}
						elseif (isset($itemid['color']) && $itemid['color'] === '' && $isSingleItem) {
							// Empty string with single item - use configured fallback
							$newColors[] = $fallbackColor;
						}
						elseif ($ds['aggregate_function'] == AGGREGATE_NONE) {
							$newColors[] = self::COLOR_BLIND_FRIENDLY_PALETTE[$colorIndex % count(self::COLOR_BLIND_FRIENDLY_PALETTE)];
							$colorIndex++;
						}
						else {
							// Broadcast entries may omit 'color' entirely.
							$newColors[] = $itemid['color'] ?? '';
						}
					}
				}
				else {
					$newItemids[] = $itemidEntry;
					$newColors[] = isset($ds['color'][$index]) ? $ds['color'][$index] : '';
				}
			}

			if (!empty($newItemids)) {
				$ds['original_color'] = isset($ds['color'][0]) ? '#'.$ds['color'][0] : '';
				$ds['itemids'] = $newItemids;
				$ds['color'] = $newColors;
			}
		}

		$svg_options = RMECSvgGraphHelper::get($graph_data, $width, $height);
		if ($svg_options['errors']) {
			error($svg_options['errors']);
		}

		if (!$preview) {
			$svg_options['data'] = zbx_array_merge($svg_options['data'], [
				'thresholds' => $th_rows,
				'th_axis' => $th_axis_right ? GRAPH_YAXIS_SIDE_RIGHT : GRAPH_YAXIS_SIDE_LEFT,
				'th_source' => (int) $this->fields_values['th_source'],
				'th_scheme' => (int) $this->fields_values['th_scheme'],
				'th_scheme_reverse' => (int) $this->fields_values['th_scheme_reverse'],
				'th_mode' => (int) $this->fields_values['th_mode'],
				'th_fill' => (int) $this->fields_values['th_fill'],
				'th_fill_opacity' => (int) $this->fields_values['th_fill_opacity'],
				'sbox' => (!$this->isTemplateDashboard() || $this->fields_values['override_hostid'])
					&& !$has_custom_time_period,
				'show_problems' => $graph_data['problems']['show_problems'],
				'show_simple_triggers' => $graph_data['displaying']['show_simple_triggers'],
				'hintbox_sort' => $graph_data['hintbox_sort'],
				'time_period' => $this->fields_values['time_period'],
				'timezone' => date_default_timezone_get(),
				// Fill gradient (paint-only, applied by the client re-render layer; see
				// #applyGradients in class.widget.js). Default None keeps renders
				// byte-identical to core.
				'gradient' => (int) $this->fields_values['gradient'],
				'gradient_intensity' => (int) $this->fields_values['gradient_intensity'],
				'gradient_direction' => (int) $this->fields_values['gradient_direction']
			]);
		}

		$this->setResponse(new CControllerResponseData([
			'name' => $this->getInput('name', $this->widget->getDefaultName()),
			'svg' => $svg_options['svg'].$svg_options['legend'],
			'svg_options' => $svg_options,
			// Per-user runtime display snapshot (see GraphStateRme); the client applies it
			// after rt_default_* on first load. Ships with its action-scoped CSRF token.
			'runtime_state' => $this->hasInput('widgetid')
				? CProfile::get('web.dashboard.widget.svggraphrme.runtime_state', '', $this->getInput('widgetid'))
				: '',
			'runtime_state_csrf' => CCsrfTokenHelper::get('widget.svggraph-rme.runtimestate'),
			'preview' => $preview,
			'info' => $this->makeWidgetInfo(),
			'user' => [
				'debug_mode' => $this->getDebugMode()
			]
		]));
	}

	/**
	 * Make widget specific info to show in widget's header.
	 */
	private function makeWidgetInfo(): array {
		$info = [];

		if ($this->hasInput('has_custom_time_period')) {
			$info[] = [
				'icon' => ZBX_ICON_TIME_PERIOD,
				'hint' => relativeDateToText($this->fields_values['time_period']['from'],
					$this->fields_values['time_period']['to']
				)
			];
		}

		$refused = CExtendedAggregates::takeTrendsRefusals();

		if ($refused > 0) {
			$info[] = [
				'icon' => ZBX_ICON_TRIANGLE_WARNING,
				'hint' => _n(
					'%1$d series needs raw history for percentile aggregation; its trends-backed part of the window was skipped.',
					'%1$d series need raw history for percentile aggregation; their trends-backed part of the window was skipped.',
					$refused, $refused
				)
			];
		}

		return $info;
	}

}
