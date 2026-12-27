<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use Zabbix\Widgets\Fields\CWidgetFieldTextBox;

/**
 * Rate sample coverage for the legend "total" column: Zabbix time unit between
 * 1s and 1h, or blank (= item update interval). Same contract as the RME table
 * column option (CWidgetFieldColumnsList rate_coverage).
 */
class CWidgetFieldRateCoverage extends CWidgetFieldTextBox {

	public function validate(bool $strict = false): array {
		if ($errors = parent::validate($strict)) {
			return $errors;
		}

		$value = trim((string) $this->getValue());

		if ($value !== '') {
			$seconds = timeUnitToSeconds($value, true);

			if ($seconds === null || $seconds < 1 || $seconds > SEC_PER_HOUR) {
				return [_s('Invalid parameter "%1$s": %2$s.', $this->label ?? $this->name,
					_('a time unit between 1s and 1h is expected')
				)];
			}
		}

		return [];
	}
}

