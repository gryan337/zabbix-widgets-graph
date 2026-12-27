<?php declare(strict_types = 0);


namespace Modules\RMESvgGraph\Actions;

use CController,
	CControllerResponseData,
	CProfile;

/**
 * Persist the per-user runtime display state for an RME Graph widget instance
 * (the display panel's Apply-time snapshot). Written on Apply when the widget
 * opts in (persist_runtime); read back by WidgetView and applied client-side
 * after the author-configured runtime defaults.
 *
 * CSRF: Modules\ controllers validate the token against the full action name;
 * the view ships the action-scoped token and the JS sends it as the
 * CSRF_TOKEN_NAME URL argument.
 */
class GraphStateRme extends CController {

	private const PROFILE_IDX = 'web.dashboard.widget.svggraphrme.runtime_state';

	// profiles.value_str is TEXT (64KB): an oversize write would be truncated by the DB and
	// the stored JSON then fails client-side parsing. Reject loudly well under the limit.
	private const VALUE_MAX_BYTES = 32768;
	
	protected function init(): void {
		$this->setPostContentType(self::POST_CONTENT_TYPE_JSON);
	}

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'widgetid'	=> 'required|db widget.widgetid',
			'value_str'	=> 'string'
		]);

		if (!$ret) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['error' => true])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return ($this->getUserType() >= USER_TYPE_ZABBIX_USER);
	}

	protected function doAction(): void {
		$widgetid = $this->getInput('widgetid');
		$value = $this->getInput('value_str', '');

		if (strlen($value) > self::VALUE_MAX_BYTES) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['error' => true])]));

			return;
		}

		if ($value === '' || $value === '{}') {
			CProfile::delete(self::PROFILE_IDX, $widgetid);
		}
		else {
			CProfile::update(self::PROFILE_IDX, $value, PROFILE_TYPE_STR, $widgetid);
		}

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['ok' => true])]));
	}
}
