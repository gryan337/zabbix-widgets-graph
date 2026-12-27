<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use Zabbix\Widgets\Fields\CWidgetFieldTextBox;

/**
 * Optional Zabbix time unit between 1s and 30d (blank allowed - the consumer
 * defines what blank means, e.g. "auto" or "off").
 */
class CWidgetFieldTimeUnitText extends CWidgetFieldTextBox {

	private array $allowed_literals = [];

	public function setAllowedLiterals(array $literals): self {
		$this->allowed_literals = $literals;

		return $this;
	}

	public function validate(bool $strict = false): array {
		if ($errors = parent::validate($strict)) {
			return $errors;
		}

		$value = trim((string) $this->getValue());

		if ($value !== '' && !in_array($value, $this->allowed_literals, true)) {
			$seconds = timeUnitToSeconds($value, true);

			if ($seconds === null || $seconds < 1 || $seconds > 30 * SEC_PER_DAY) {
				return [_s('Invalid parameter "%1$s": %2$s.', $this->label ?? $this->name,
					_('a time unit between 1s and 30d is expected')
				)];
			}
		}

		return [];
	}
}
