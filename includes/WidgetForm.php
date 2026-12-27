<?php declare(strict_types = 0);


namespace Modules\RMESvgGraph\Includes;

use CNumberParser,
	CParser,
	CWidgetsData;

use Zabbix\Widgets\{
	CWidgetField,
	CWidgetForm
};

use Zabbix\Widgets\Fields\{
	CWidgetFieldCheckBox,
	CWidgetFieldIntegerBox,
	CWidgetFieldPatternSelectHost,
	CWidgetFieldMultiSelectOverrideHost,
	CWidgetFieldNumericBox,
	CWidgetFieldRadioButtonList,
	CWidgetFieldRangeControl,
	CWidgetFieldSelect,
	CWidgetFieldSeverities,
	CWidgetFieldTags,
	CWidgetFieldTextBox,
	CWidgetFieldThresholds,
	CWidgetFieldTimePeriod
};

use Modules\RMESvgGraph\Widget;

/**
 * Graph widget form view.
 */
class WidgetForm extends CWidgetForm {

	public const LEGEND_ON = 1;
	public const LEGEND_STATISTIC_ON = 1;

	// Legend "total" column: displayed base for converted bps totals.
	public const RATE_BASE_BYTES = 0;
	public const RATE_BASE_BITS = 1;

	// Runtime display defaults (wire values must not change across releases).
	// The client maps these onto the display panel's runtime state on load.
	public const RT_VIEW_ORIGINAL = 0;
	public const RT_VIEW_SUM = 1;
	public const RT_VIEW_AVG = 2;
	public const RT_VIEW_MIN = 3;
	public const RT_VIEW_MAX = 4;
	public const RT_VIEW_EACH = 5;

	public const RT_CLIP_OFF = 0;
	public const RT_CLIP_MILD = 1;
	public const RT_CLIP_AGGRESSIVE = 2;
	public const LEGEND_AGGREGATION_ON = 1;

	public const LEGEND_LINES_MODE_FIXED = 0;
	public const LEGEND_LINES_MODE_VARIABLE = 1;

	public const LEGEND_LINES_MIN = 1;
	public const LEGEND_LINES_MAX = 30;

	public const LEGEND_COLUMNS_MIN = 1;
	public const LEGEND_COLUMNS_MAX = 10;

	// Legend placement.
	public const LEGEND_POSITION_BOTTOM = 0;
	public const LEGEND_POSITION_RIGHT = 1;

	// Right-side legend panel width as % of the widget content width.
	public const LEGEND_WIDTH_PCT_MIN = 20;
	public const LEGEND_WIDTH_PCT_MAX = 60;
	public const LEGEND_WIDTH_PCT_DEFAULT = 33;

	public const PERCENTILE_MIN = 1;
	public const PERCENTILE_MAX = 100;

	private bool $percentile_left_on = false;
	private bool $percentile_right_on = false;

	private bool $lefty_on = true;
	private bool $lefty_units_static = false;
	private bool $righty_on = true;
	private bool $righty_units_static = false;

	private bool $legend_on = true;
	private bool $legend_statistic_on = false;

	// Thresholds: binary suffix parsing (1K = 1024), user-declared. Captured in
	// normalizeValues() so the thresholds field and validate() agree on the
	// parser base (binaryness is NEVER derived from resolved
	// metric units - only from explicit config).
	private bool $th_binary_on = false;

	private bool $problems_on = false;

	public function validate(bool $strict = false): array {
		$errors = parent::validate($strict);

		$number_parser_w_suffix = new CNumberParser(['with_size_suffix' => true, 'with_time_suffix' => true]);
		$number_parser_wo_suffix = new CNumberParser();

		// Percentiles
		if ($this->getFieldValue('percentile_left') == SVG_GRAPH_PERCENTILE_LEFT_ON) {
			$percentile_left_value = $this->getFieldValue('percentile_left_value');

			if ($percentile_left_value !== '') {
				$percentile_left_value_calculated =
					$number_parser_wo_suffix->parse($percentile_left_value) == CParser::PARSE_SUCCESS
						? $number_parser_wo_suffix->calcValue()
						: null;

				if ($percentile_left_value_calculated === null
						|| $percentile_left_value_calculated < self::PERCENTILE_MIN
						|| $percentile_left_value_calculated > self::PERCENTILE_MAX) {
					$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Percentile line (left)'),
						_s('value must be between "%1$s" and "%2$s"', self::PERCENTILE_MIN, self::PERCENTILE_MAX)
					);
				}
			}
		}

		if ($this->getFieldValue('percentile_right') == SVG_GRAPH_PERCENTILE_RIGHT_ON) {
			$percentile_right_value = $this->getFieldValue('percentile_right_value');

			if ($percentile_right_value !== '') {
				$percentile_right_value_calculated =
					$number_parser_wo_suffix->parse($percentile_right_value) == CParser::PARSE_SUCCESS
						? $number_parser_wo_suffix->calcValue()
						: null;

				if ($percentile_right_value_calculated === null
						|| $percentile_right_value_calculated < self::PERCENTILE_MIN
						|| $percentile_right_value_calculated > self::PERCENTILE_MAX) {
					$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Percentile line (right)'),
						_s('value must be between "%1$s" and "%2$s"', self::PERCENTILE_MIN, self::PERCENTILE_MAX)
					);
				}
			}
		}

		// Thresholds (THRESHOLDS-DESIGN.md §2). The field itself validates
		// color + numeric syntax and sorts ascending (filterAndSortThresholds);
		// here: numeric-duplicate rejection (the field's uniq rule is
		// string-exact, so "90" vs "90.0" slips through), and Percentage-mode
		// bounds - plain floats 0-100, suffixed values rejected (suffix
		// multipliers are meaningless in percent space).
		$th_rows = $this->getFieldValue('thresholds');

		if ($th_rows) {
			$is_pct = $this->getFieldValue('th_mode') == Widget::TH_MODE_PERCENTAGE;
			$seen = [];

			// Same parser base as the field sort and WidgetView resolution:
			// toggle OR static binary bound-axis units (see normalizeValues).
			$th_parser = new CNumberParser([
				'with_size_suffix' => true,
				'with_time_suffix' => true,
				'is_binary_size' => $this->th_binary_on
			]);

			foreach ($th_rows as $row) {
				$value = $is_pct
					? ($number_parser_wo_suffix->parse($row['threshold']) == CParser::PARSE_SUCCESS
						? $number_parser_wo_suffix->calcValue()
						: null)
					: ($th_parser->parse($row['threshold']) == CParser::PARSE_SUCCESS
						? $th_parser->calcValue()
						: null);

				if ($value === null) {
					$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Thresholds'), $is_pct
						? _s('value must be between "%1$s" and "%2$s"', 0, 100)
						: _('a number is expected')
					);
					break;
				}

				if ($is_pct && ($value < 0 || $value > 100)) {
					$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Thresholds'),
						_s('value must be between "%1$s" and "%2$s"', 0, 100)
					);
					break;
				}

				$key = (string) $value;

				if (array_key_exists($key, $seen)) {
					$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Thresholds'),
						_s('value %1$s already exists', '('.$row['threshold'].')')
					);
					break;
				}

				$seen[$key] = true;
			}
		}

		// Validate Min/Max values in Axes tab.
		if ($this->getFieldValue('lefty') == SVG_GRAPH_AXIS_ON) {
			$lefty_min = $number_parser_w_suffix->parse($this->getFieldValue('lefty_min')) == CParser::PARSE_SUCCESS
				? $number_parser_w_suffix->calcValue()
				: null;

			$lefty_max = $number_parser_w_suffix->parse($this->getFieldValue('lefty_max')) == CParser::PARSE_SUCCESS
				? $number_parser_w_suffix->calcValue()
				: null;

			if ($lefty_min !== null && $lefty_max !== null && $lefty_min >= $lefty_max) {
				$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Left Y').': '._('Max'),
					_('Y axis MAX value must be greater than Y axis MIN value')
				);
			}
		}

		if ($this->getFieldValue('righty') == SVG_GRAPH_AXIS_ON) {
			$righty_min = $number_parser_w_suffix->parse($this->getFieldValue('righty_min')) == CParser::PARSE_SUCCESS
				? $number_parser_w_suffix->calcValue()
				: null;

			$righty_max = $number_parser_w_suffix->parse($this->getFieldValue('righty_max')) == CParser::PARSE_SUCCESS
				? $number_parser_w_suffix->calcValue()
				: null;

			if ($righty_min !== null && $righty_max !== null && $righty_min >= $righty_max) {
				$errors[] = _s('Invalid parameter "%1$s": %2$s.', _('Right Y').': '._('Max'),
					_('Y axis MAX value must be greater than Y axis MIN value')
				);
			}
		}

		return $errors;
	}

	protected function normalizeValues(array $values): array {
		$values = parent::normalizeValues($values);

		if (array_key_exists('percentile_left', $values)) {
			$this->percentile_left_on = $values['percentile_left'] == SVG_GRAPH_PERCENTILE_LEFT_ON;
		}

		if (!$this->percentile_left_on) {
			unset($values['percentile_left_value']);
		}

		if (array_key_exists('percentile_right', $values)) {
			$this->percentile_right_on = $values['percentile_right'] == SVG_GRAPH_PERCENTILE_RIGHT_ON;
		}

		if (!$this->percentile_right_on) {
			unset($values['percentile_right_value']);
		}

		if (array_key_exists('lefty', $values)) {
			$this->lefty_on = $values['lefty'] == SVG_GRAPH_AXIS_ON;
		}

		if (!$this->lefty_on) {
			unset($values['lefty_min'], $values['lefty_max'], $values['lefty_units'], $values['lefty_unsigned']);
		}

		if (array_key_exists('lefty_units', $values)) {
			$this->lefty_units_static = $values['lefty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC;
		}

		if (!$this->lefty_on || !$this->lefty_units_static) {
			unset($values['lefty_static_units']);
		}

		if (array_key_exists('righty', $values)) {
			$this->righty_on = $values['righty'] == SVG_GRAPH_AXIS_ON;
		}

		if (!$this->righty_on) {
			unset($values['righty_min'], $values['righty_max'], $values['righty_units'], $values['righty_unsigned']);
		}

		if (array_key_exists('righty_units', $values)) {
			$this->righty_units_static = $values['righty_units'] == SVG_GRAPH_AXIS_UNITS_STATIC;
		}

		if (!$this->righty_on || !$this->righty_units_static) {
			unset($values['righty_static_units']);
		}

		if (array_key_exists('legend', $values)) {
			$this->legend_on = $values['legend'] == self::LEGEND_ON;
		}

		if (array_key_exists('legend_statistic', $values)) {
			$this->legend_statistic_on = $values['legend_statistic'] == self::LEGEND_STATISTIC_ON;
		}

		// The ordered stat-column list supersedes the legacy min/avg/max
		// checkbox; either one puts the legend into statistic mode.
		if (array_key_exists('legend_stat_cols', $values) && (array) $values['legend_stat_cols'] !== []) {
			$this->legend_statistic_on = true;
		}

		if (array_key_exists('show_problems', $values)) {
			$this->problems_on = $values['show_problems'] == SVG_GRAPH_PROBLEMS_ON;
		}

		// Effective binary parsing: the explicit toggle OR user-declared STATIC
		// units on the BOUND axis that are binary (isBinaryUnits: B/Bps - the
		// gauge idiom). The threshold axis binding is CONFIG-declared: LEFT by
		// default, RIGHT iff every dataset is assigned to the right axis.
		// Both signals are config-declared, never data-derived.
		// Empty ds lists keep the LEFT default (vacuous-truth guard; audit
		// finding) - keep this loop textually parallel to WidgetView's.
		$th_axis_right = count($values['ds'] ?? []) > 0;

		foreach (($values['ds'] ?? []) as $th_ds) {
			if (!is_array($th_ds) || ($th_ds['axisy'] ?? GRAPH_YAXIS_SIDE_LEFT) != GRAPH_YAXIS_SIDE_RIGHT) {
				$th_axis_right = false;
				break;
			}
		}

		$this->th_binary_on = (array_key_exists('th_binary', $values) && $values['th_binary'] == 1)
			|| ($th_axis_right
				? ($this->righty_on && $this->righty_units_static
					&& isBinaryUnits($values['righty_static_units'] ?? ''))
				: ($this->lefty_on && $this->lefty_units_static
					&& isBinaryUnits($values['lefty_static_units'] ?? '')));

		if (!$this->problems_on) {
			unset($values['graph_item_problems'], $values['problemhosts'], $values['severities'],
				$values['problem_name'], $values['evaltype'], $values['tags']
			);
		}

		return $values;
	}

	public function addFields(): self {
		return $this
			->initDataSetFields()
			->initDisplayingOptionsFields()
			->initTimePeriodFields()
			->initAxesFields()
			->initLegendFields()
			->initProblemsFields()
			->initOverridesFields()
			->addField(
				new CWidgetFieldMultiSelectOverrideHost()
			);
	}

	private function initDataSetFields(): self {
		return $this->addField(
			(new CWidgetFieldDataSet('ds', _('Data set')))->setFlags(CWidgetField::FLAG_NOT_EMPTY)
		);
	}

	private function initDisplayingOptionsFields(): self {
		return $this
			->addField(
				(new CWidgetFieldIntegerBox('simple_triggers_limit', _('Simple triggers limit'), 1, 100))
					->setDefault(3)
			)
			->addField(
				(new CWidgetFieldSelect('rt_default_view', _('Default runtime view'), [
					self::RT_VIEW_ORIGINAL => _('Default view'),
					self::RT_VIEW_SUM => _('Aggregate sum'),
					self::RT_VIEW_AVG => _('Aggregate avg'),
					self::RT_VIEW_MIN => _('Aggregate min'),
					self::RT_VIEW_MAX => _('Aggregate max'),
					self::RT_VIEW_EACH => _('Each metric')
				]))->setDefault(self::RT_VIEW_ORIGINAL)
			)
			->addField(
				new CWidgetFieldTimeUnitText('rt_default_interval', _('Default runtime interval'))
			)
			->addField(
				// "prev" = previous period (displayed window length).
				(new CWidgetFieldTimeUnitText('rt_default_compare', _('Default runtime compare')))
					->setAllowedLiterals(['prev'])
			)
			->addField(
				new CWidgetFieldCheckBox('persist_runtime', _('Remember runtime view per user'))
			)
			->addField(
				(new CWidgetFieldSelect('rt_default_clip', _('Default outlier clipping'), [
					self::RT_CLIP_OFF => _('Off'),
					self::RT_CLIP_MILD => _('Mild'),
					self::RT_CLIP_AGGRESSIVE => _('Aggressive')
				]))->setDefault(self::RT_CLIP_OFF)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('source', _('History data selection'), [
					SVG_GRAPH_DATA_SOURCE_AUTO => _x('Auto', 'history source selection method'),
					SVG_GRAPH_DATA_SOURCE_HISTORY => _('History'),
					SVG_GRAPH_DATA_SOURCE_TRENDS => _('Trends')
				]))->setDefault(SVG_GRAPH_DATA_SOURCE_AUTO)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('hintbox_sort', _('Hintbox sorting option'), [
					0 => _x('Name', 'default hintbox sort select'),
					1 => _('Value (asc)'),
					2 => _('Value (desc)')
				]))->setDefault(0)
			)
			->addField(
				new CWidgetFieldCheckBox('simple_triggers', _('Simple triggers'))
			)
			->addField(
				new CWidgetFieldCheckBox('working_time', _('Working time'))
			)
			->addField(!$this->isTemplateDashboard()
				? (new CWidgetFieldRadioButtonList('show_hostnames', _('Host names in labels'), [
					SVG_GRAPH_LABELS_IN_HOSTNAMES_AUTO => _('Auto'),
					SVG_GRAPH_LABELS_IN_HOSTNAMES_SHOW => _('Show'),
					SVG_GRAPH_LABELS_IN_HOSTNAMES_HIDE => _('Hide')
				]))->setDefault(SVG_GRAPH_LABELS_IN_HOSTNAMES_AUTO)
				: null
			)
			->addField(
				new CWidgetFieldCheckBox('percentile_left', _('Percentile line (left)'))
			)
			->addField(
				(new CWidgetFieldTextBox('percentile_left_value', null))
					->setFlags(!$this->percentile_left_on ? CWidgetField::FLAG_DISABLED : 0x00)
					->setMaxLength(255)
			)
			->addField(
				new CWidgetFieldCheckBox('percentile_right', _('Percentile line (right)'))
			)
			->addField(
				(new CWidgetFieldTextBox('percentile_right_value', null))
					->setFlags(!$this->percentile_right_on ? CWidgetField::FLAG_DISABLED : 0x00)
					->setMaxLength(255)
			)
			->addField(
				new CWidgetFieldCheckBox('suppress_zero_values', _('Suppress Zero Values'))
			)
			->addField(
				// Fill gradient on filled renders (line/staircase fill, bars).
				// Donor: trafficmatrix gradient + gradient_intensity (auto-shade
				// model, BT.601); direction select is graph-specific (documented
				// in Widget.php). Default None: renders byte-identical to core.
				(new CWidgetFieldRadioButtonList('gradient', _('Fill gradient'), [
					Widget::GRADIENT_NONE => _('None'),
					Widget::GRADIENT_ON => _('Auto shade')
				]))->setDefault(Widget::GRADIENT_NONE)
			)
			->addField(
				(new CWidgetFieldIntegerBox('gradient_intensity', _('Gradient intensity'), 0, 100))
					->setDefault(30)
			)
			->addField(
				(new CWidgetFieldSelect('gradient_direction', _('Gradient direction'), [
					Widget::GRADIENT_DIR_TOP_BOTTOM => _('Top to bottom'),
					Widget::GRADIENT_DIR_BOTTOM_TOP => _('Bottom to top')
				]))->setDefault(Widget::GRADIENT_DIR_TOP_BOTTOM)
			)
			// Thresholds (THRESHOLDS-DESIGN.md). Step value = LOWER BOUND of its
			// color zone; left axis only; rendering is client-side. The rows
			// field is shared by both color sources: in Scheme mode row colors
			// are RETAINED but ignored (mode switch round-trips; the core
			// validator keeps requiring a valid color per row — the UI
			// auto-assigns palette colors on row add).
			->addField(
				// is_binary_units from the user-declared toggle below so the
				// field's own sort (filterAndSortThresholds) uses the same base
				// as validate() and WidgetView resolution.
				new CWidgetFieldThresholds('thresholds', _('Thresholds'), $this->th_binary_on)
			)
			->addField(
				new CWidgetFieldCheckBox('th_binary', _('Binary suffixes'))
			)
			->addField(
				(new CWidgetFieldRadioButtonList('th_source', _('Threshold colors'), [
					Widget::TH_SOURCE_CUSTOM => _('Custom'),
					Widget::TH_SOURCE_SCHEME => _('Color scheme')
				]))->setDefault(Widget::TH_SOURCE_CUSTOM)
			)
			->addField(
				// Scheme ids are indexes into the client SCHEMES array
				// (histogram copy; see Widget.php SCHEME_*).
				(new CWidgetFieldSelect('th_scheme', _('Color scheme'), [
					Widget::SCHEME_TURBO => 'Turbo',
					Widget::SCHEME_VIRIDIS => 'Viridis',
					Widget::SCHEME_INFERNO => 'Inferno',
					Widget::SCHEME_PLASMA => 'Plasma',
					Widget::SCHEME_CIVIDIS => 'Cividis',
					Widget::SCHEME_WARM => 'Warm',
					Widget::SCHEME_COOL => 'Cool',
					Widget::SCHEME_RDBU => 'RdBu',
					Widget::SCHEME_RDYLGN => 'RdYlGn',
					Widget::SCHEME_SPECTRAL => 'Spectral',
					Widget::SCHEME_PUOR => 'PuOr'
				]))->setDefault(Widget::SCHEME_RDYLGN)
			)
			->addField(
				// Histogram companion to the scheme select (hm_reverse
				// idiom): sample the interpolator at 1-t.
				new CWidgetFieldCheckBox('th_scheme_reverse', _('Reverse scheme colors'))
			)
			->addField(
				(new CWidgetFieldRadioButtonList('th_mode', _('Threshold mode'), [
					Widget::TH_MODE_ABSOLUTE => _('Absolute'),
					Widget::TH_MODE_PERCENTAGE => _('Percentage')
				]))->setDefault(Widget::TH_MODE_ABSOLUTE)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('th_fill', _('Threshold fill'), [
					Widget::TH_FILL_NONE => _('None'),
					Widget::TH_FILL_BANDED => _('Banded')
				]))->setDefault(Widget::TH_FILL_NONE)
			)
			->addField(
				(new CWidgetFieldIntegerBox('th_fill_opacity', _('Fill opacity'), 0, 100))
					->setDefault(30)
			);
	}

	private function initTimePeriodFields(): self {
		return $this
			->addField(
				(new CWidgetFieldTimePeriod('time_period', _('Time period')))
					->setDefault([
						CWidgetField::FOREIGN_REFERENCE_KEY => CWidgetField::createTypedReference(
							CWidgetField::REFERENCE_DASHBOARD, CWidgetsData::DATA_TYPE_TIME_PERIOD
						)
					])
					->setDefaultPeriod(['from' => 'now-1h', 'to' => 'now'])
					->setFlags(CWidgetField::FLAG_NOT_EMPTY | CWidgetField::FLAG_LABEL_ASTERISK)
			);
	}

	private function initAxesFields(): self {
		return $this
			->addField(
				(new CWidgetFieldCheckBox('lefty', _('Left Y'), _('Show')))->setDefault(SVG_GRAPH_AXIS_ON)
			)
			->addField(
				(new CWidgetFieldSelect('lefty_scale', _('Scale'), [
					SVG_GRAPH_AXIS_SCALE_LINEAR => _('Linear'),
					SVG_GRAPH_AXIS_SCALE_LOGARITHMIC => _('Logarithmic')
				]))->setDefault(SVG_GRAPH_AXIS_SCALE_LINEAR)
			)
			->addField(
				(new CWidgetFieldNumericBox('lefty_min', _('Min')))
					->prefixLabel(_('Left Y'))
					->setFlags(!$this->lefty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldNumericBox('lefty_max', _('Max')))
					->prefixLabel(_('Left Y'))
					->setFlags(!$this->lefty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldSelect('lefty_units', _('Units'), [
					SVG_GRAPH_AXIS_UNITS_AUTO => _x('Auto', 'history source selection method'),
					SVG_GRAPH_AXIS_UNITS_STATIC => _x('Static', 'history source selection method')
				]))
					->setDefault(SVG_GRAPH_AXIS_UNITS_AUTO)
					->setFlags(!$this->lefty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldTextBox('lefty_static_units'))
					->setFlags(!$this->lefty_on || !$this->lefty_units_static ? CWidgetField::FLAG_DISABLED : 0x00)
					->setMaxLength(255)
			)
			->addField(
				(new CWidgetFieldCheckBox('lefty_unsigned', _('Unsigned')))
					->setFlags(!$this->lefty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldCheckBox('righty', _('Right Y'), _('Show')))->setDefault(SVG_GRAPH_AXIS_ON)
			)
			->addField(
				(new CWidgetFieldSelect('righty_scale', _('Scale'), [
					SVG_GRAPH_AXIS_SCALE_LINEAR => _('Linear'),
					SVG_GRAPH_AXIS_SCALE_LOGARITHMIC => _('Logarithmic')
				]))->setDefault(SVG_GRAPH_AXIS_SCALE_LINEAR)
			)
			->addField(
				(new CWidgetFieldNumericBox('righty_min', _('Min')))
					->prefixLabel(_('Right Y'))
					->setFlags(!$this->righty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldNumericBox('righty_max', _('Max')))
					->prefixLabel(_('Right Y'))
					->setFlags(!$this->righty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldSelect('righty_units', _('Units'), [
					SVG_GRAPH_AXIS_UNITS_AUTO => _x('Auto', 'history source selection method'),
					SVG_GRAPH_AXIS_UNITS_STATIC => _x('Static', 'history source selection method')
				]))
					->setDefault(SVG_GRAPH_AXIS_UNITS_AUTO)
					->setFlags(!$this->righty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldTextBox('righty_static_units', null))
					->setFlags(!$this->righty_on || !$this->righty_units_static ? CWidgetField::FLAG_DISABLED : 0x00)
					->setMaxLength(255)
			)
			->addField(
				(new CWidgetFieldCheckBox('righty_unsigned', _('Unsigned')))
					->setFlags(!$this->righty_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldCheckBox('axisx', _('X-Axis'), _('Show')))->setDefault(SVG_GRAPH_AXIS_ON)
			);
	}

	private function initLegendFields(): self {
		return $this
			->addField(
				(new CWidgetFieldCheckBox('legend', _('Show legend')))->setDefault(self::LEGEND_ON)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('legend_position', _('Position'), [
					self::LEGEND_POSITION_BOTTOM => _('Bottom'),
					self::LEGEND_POSITION_RIGHT => _('Right')
				]))
					->setDefault(self::LEGEND_POSITION_BOTTOM)
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRangeControl('legend_width_pct', _('Width (%)'),
					self::LEGEND_WIDTH_PCT_MIN, self::LEGEND_WIDTH_PCT_MAX
				))
					->setDefault(self::LEGEND_WIDTH_PCT_DEFAULT)
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				// Legacy flag: kept registered so unmigrated boards stay
				// readable (1 resolves to min/avg/max); no longer rendered -
				// the edit view seeds legend_stat_cols from it instead.
				(new CWidgetFieldCheckBox('legend_statistic', _('Display min/avg/max')))
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldLegendStats('legend_stat_cols', _('Statistics columns')))
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('legend_stat_rate_base', _('Totals for bps as'), [
					self::RATE_BASE_BYTES => _('Bytes'),
					self::RATE_BASE_BITS => _('Bits')
				]))
					->setDefault(self::RATE_BASE_BYTES)
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRateCoverage('legend_stat_rate_coverage', _('Rate sample coverage')))
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldCheckBox('legend_aggregation', _('Show aggregation function')))
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('legend_lines_mode', _('Rows'), [
					self::LEGEND_LINES_MODE_FIXED => _('Fixed'),
					self::LEGEND_LINES_MODE_VARIABLE => _('Variable')
				]))
					->setDefault(self::LEGEND_LINES_MODE_FIXED)
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRangeControl('legend_lines', _('Number of rows'),
					self::LEGEND_LINES_MIN, self::LEGEND_LINES_MAX
				))
					->setDefault(self::LEGEND_LINES_MIN)
					->setFlags(!$this->legend_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldRangeControl('legend_columns', _('Number of columns'),
					self::LEGEND_COLUMNS_MIN, self::LEGEND_COLUMNS_MAX
				))
					->setDefault(self::LEGEND_COLUMNS_MAX)
					->setFlags(!$this->legend_on || $this->legend_statistic_on ? CWidgetField::FLAG_DISABLED : 0x00)
			);
	}

	private function initProblemsFields(): self {
		return $this
			->addField(
				new CWidgetFieldCheckBox('show_problems', _('Show problems'))
			)
			->addField(
				(new CWidgetFieldCheckBox('graph_item_problems', _('Selected items only')))
					->setDefault(SVG_GRAPH_SELECTED_ITEM_PROBLEMS)
					->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField($this->isTemplateDashboard()
				? null
				: (new CWidgetFieldPatternSelectHost('problemhosts', _('Problem hosts')))
					->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldSeverities('severities', _('Severity')))
					->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldTextBox('problem_name', _('Problem')))
					->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
					->setMaxLength(2048)
			)
			->addField(
				(new CWidgetFieldRadioButtonList('evaltype', _('Problem tags'), [
					TAG_EVAL_TYPE_AND_OR => _('And/Or'),
					TAG_EVAL_TYPE_OR => _('Or')
				]))
					->setDefault(TAG_EVAL_TYPE_AND_OR)
					->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
			)
			->addField(
				(new CWidgetFieldTags('tags'))->setFlags(!$this->problems_on ? CWidgetField::FLAG_DISABLED : 0x00)
			);
	}

	private function initOverridesFields(): self {
		return $this->addField(
			(new CWidgetFieldOverride('or', _('Overrides')))->setFlags(CWidgetField::FLAG_NOT_EMPTY)
		);
	}
}
