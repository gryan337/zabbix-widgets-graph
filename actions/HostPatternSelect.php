<?php declare(strict_types = 0);


namespace Modules\RMESvgGraph\Actions;

use API,
	CController,
	CControllerResponseData,
	CSettingsHelper;

/**
 * Autocomplete backend for the dataset host/item pattern-select fields.
 *
 * Reproduces jsrpc.php?method=patternselect.get for object_name hosts/items,
 * so the type-ahead does not depend on core jsrpc.php input validation (the
 * 8.0 validator rejects the groupids filter that the handler itself supports)
 * and both pattern fields can filter on the dataset's host groups.
 *
 * Response (consumed by js/multiselect.js):
 *  { "result": [ { "name": "...", "id": "..." }, ... ] }
 */
class HostPatternSelect extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'object_name' =>			'required|in hosts,items',
			'search' =>				'string',
			'limit' =>				'int32',
			'wildcard_allowed' => 			'in 0,1',
			'groupids' => 				'array_id',
			'host_pattern' =>			'array',
			'host_pattern_multiple' =>		'in 0,1',
			'host_pattern_wildcard_allowed' =>	'in 0,1'
		];

		$ret = $this->validateInput($fields);

		if (!$ret) {
			$this->setResponse(new CControllerResponseData([
				'main_block' => json_encode(['result' => []])
			]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		// Match jsrpc.php: no explicit gate; the API enforces per-object
		// visibility for the current user.
		return true;
	}

	protected function doAction(): void {
		$search = $this->getInput('search', '');
		$search = ($search !== '') ? $search : null;

		$wildcard_enabled = $this->hasInput('wildcard_allowed', 0) == 1
			&& $search !== null
			&& strpos($search, '*') !== false;

		$groupids = $this->hasInput('groupids') ? getSubGroups($this->getInput('groupids')) : null;
		$limit = CSettingsHelper::get(CSettingsHelper::SEARCH_LIMIT);

		$db_result = [];

		switch ($this->getInput('object_name')) {
			case 'hosts':
				$db_result = API::Host()->get([
					'output' => ['name'],
					'groupids' => $groupids,
					'search' => ['name' => $search.($wildcard_enabled ? '*' : '')],
					'searchWildcardsEnabled' => $wildcard_enabled,
					'preservekeys' => true,
					'sortfield' => 'name',
					'limit' => $limit
				]);
				break;

			case 'items':
				$hostids = null;
				if ($this->hasInput('host_pattern')) {
					$host_patterns = $this->getInput('host_pattern');

					// A literal '*' pattern matches every host, so the host
					// filter is skipped entirely (jsrpc.php semantics).
					$host_pattern_wildcard_enabled = $this->getInput('host_pattern_wildcard_allowed', 0) == 1
						&& !in_array('*', $host_patterns, true);

					$hosts = API::Host()->get([
						'output' => [],
						'groupids' => $groupids,
						'search' => [
							'name' => $host_pattern_wildcard_enabled ? $host_patterns : null
						],
						'searchWildcardsEnabled' => $host_pattern_wildcard_enabled,
						'searchByAny' => true,
						'preservekeys' => true
					]);

					$hostids = array_keys($hosts);
				}

				$options = [
					'output' => ['itemid', 'name'],
					'search' => ['name' => $search.($wildcard_enabled ? '*' : '')],
					'searchWildcardsEnabled' => $wildcard_enabled,
					'hostids' => $hostids,
					'groupids' => $groupids,
					'webitems' => true,
					'sortfield' => 'name',
					'limit' => $limit
				];

				// 'key=<item_key>' searches item keys instead of names (the
				// pattern field documents this form in its placeholder).
				if (substr((string) $search, 0, 4) === 'key=') {
					$options['search'] = ['key_' => substr($search, 4).($wildcard_enabled ? '*' : '')];
				}

				$db_result = API::Item()->get($options);
				break;
		}

		// The typed pattern is always the first suggestion (mirrors the
		// shared post-processing at the tail of core patternselect.get).
		$result = [[
			'name' => (string) $search,
			'id' => (string) $search
		]];

		if ($db_result) {
			$names = array_flip(array_column($db_result, 'name'));
			unset($names[$search]);
			if ($this->hasInput('limit')) {
				$names = array_slice($names, 0, (int) $this->getInput('limit'));
			}

			foreach (array_keys($names) as $name) {
				$result[] = [
					'name' => (string) $name,
					'id' => (string) $name
				];
			}
		}

		$this->setResponse(new CControllerResponseData([
			'main_block' => json_encode(['result' => $result])
		]));
	}
}
