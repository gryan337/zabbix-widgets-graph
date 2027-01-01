<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CPatternSelect,
	CUrl;

/**
 * A CPatternSelect whose type-ahead calls a module-owned action instead of
 * core jsrpc.php: the stock 8.0 jsrpc input validator rejects the groupids
 * preselect filter that patternselect.get itself supports, and the module
 * action also lets the item pattern field filter on the dataset host groups.
 */
class CRmeHostPatternSelect extends CPatternSelect {

	public function __construct(array $options = []) {
		parent::__construct($options);

		// After CPatternSelect::__construct() this attribute is a JSON string.
		$params = json_decode($this->getAttribute('data-params'), true);

		$params['url'] = (new CUrl('zabbix.php'))
			->setArgument('action', 'widget.svggraph-rme.patternselect')
			->setArgument('object_name', $options['object_name'])
			->setArgument('wildcard_allowed', empty($options['wildcard_allowed']) ? 0 : 1)
			->getUrl();

		$this->setAttribute('data-params', json_encode($params));
	}
}
