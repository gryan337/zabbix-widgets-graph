<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CPatternSelect,
	CUrl;

/**
 * Host pattern select whose type-ahead accepts host group IDs.
 */
class CRmeHostPatternSelect extends CPatternSelect {

	public function __construct(array $options = []) {
		parent::__construct($options);

		$url = (new CUrl('zabbix.php'))->setArgument('action', 'widget.svggraph-rme.patternselect');

		if (!empty($options['wildcard_allowed'])) {
			$url->setArgument('wildcard_allowed', 1);
		}

		// Replace the jsrpc.php autocomplete URL set by CMultiSelect.
		$params = json_decode($this->getAttribute('data-params'), true);
		$params['url'] = $url->getUrl();

		$this->setAttribute('data-params', json_encode($params));
	}
}
