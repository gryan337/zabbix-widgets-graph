<?php declare(strict_types = 0);


namespace Modules\RMESvgGraph\Includes;

use Zabbix\Widgets\CWidgetField;

/**
 * Ordered legend statistic columns (field value = array of STAT_* ids in
 * display order). Wire values must not change across releases.
 */
class CWidgetFieldLegendStats extends CWidgetField {

	public const DEFAULT_VIEW = CWidgetFieldLegendStatsView::class;
	public const DEFAULT_VALUE = [];

	public const MAX_COLUMNS = 8;

	public const STAT_MIN = 1;
	public const STAT_MAX = 2;
	public const STAT_AVG = 3;
	public const STAT_LAST = 4;
	public const STAT_DIFF = 5;
	public const STAT_DIFF_PCT = 6;
	public const STAT_VARIANCE = 7;
	public const STAT_STDDEV = 8;
	public const STAT_SUM = 9;
	public const STAT_TOTAL = 10;
	public const STAT_P10 = 11;
	public const STAT_P25 = 12;
	public const STAT_P50 = 13;
	public const STAT_P90 = 14;
	public const STAT_P99 = 15;
	public const STAT_BREACH_PCT = 16;

	public function __construct(string $name, ?string $label = null) {
		parent::__construct($name, $label);

		$this
			->setDefault(self::DEFAULT_VALUE)
			->setValidationRules(['type' => API_INTS32, 'uniq' => true,
				'in' => implode(',', array_keys(self::getHeaderLabels()))
			]);
	}

	/**
	 * Short labels used as legend column headers.
	 */
	public static function getHeaderLabels(): array {
		return [
			self::STAT_MIN => _('min'),
			self::STAT_MAX => _('max'),
			self::STAT_AVG => _('avg'),
			self::STAT_LAST => _('last'),
			self::STAT_DIFF => _('diff'),
			self::STAT_DIFF_PCT => _('diff %'),
			self::STAT_VARIANCE => _('variance'),
			self::STAT_STDDEV => _('stddev'),
			self::STAT_SUM => _('sum'),
			self::STAT_TOTAL => _('total'),
			self::STAT_P10 => _('p10'),
			self::STAT_P25 => _('p25'),
			self::STAT_P50 => _('median'),
			self::STAT_P90 => _('p90'),
			self::STAT_P99 => _('p99'),
			self::STAT_BREACH_PCT => _('breach %')
		];
	}

	/**
	 * Descriptive labels used in the column picker.
	 */
	public static function getPickerLabels(): array {
		return [
			self::STAT_MIN => _('min'),
			self::STAT_MAX => _('max'),
			self::STAT_AVG => _('avg'),
			self::STAT_LAST => _('last'),
			self::STAT_DIFF => _('diff (max - min)'),
			self::STAT_DIFF_PCT => _('diff (% of avg)'),
			self::STAT_VARIANCE => _('variance (sample)'),
			self::STAT_STDDEV => _('stddev (sample)'),
			self::STAT_SUM => _('sum (drawn points)'),
			self::STAT_TOTAL => _('total (rate x time)'),
			self::STAT_P10 => _('p10'),
			self::STAT_P25 => _('p25'),
			self::STAT_P50 => _('median (p50)'),
			self::STAT_P90 => _('p90'),
			self::STAT_P99 => _('p99'),
			self::STAT_BREACH_PCT => _('time in breach (%)')
		];
	}

	public function setValue($value): self {
		return parent::setValue(array_values(array_map('intval', (array) $value)));
	}

	public function validate(bool $strict = false): array {
		if ($errors = parent::validate($strict)) {
			return $errors;
		}

		if (count($this->getValue()) > self::MAX_COLUMNS) {
			return [_s('Invalid parameter "%1$s": %2$s.', $this->label ?? $this->name,
				_s('maximum %1$s columns', self::MAX_COLUMNS)
			)];
		}

		return [];
	}

	public function toApi(array &$widget_fields = []): void {
		foreach ($this->getValue() as $index => $stat) {
			$widget_fields[] = [
				'type' => ZBX_WIDGET_FIELD_TYPE_INT32,
				'name' => $this->name.'.'.$index,
				'value' => $stat
			];
		}
	}
}
