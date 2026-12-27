<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Actions;

use API,
	CController,
	CControllerResponseData,
	CSettingsHelper;

/**
 * Host pattern type-ahead that can be narrowed by host groups.
 *
 * Mirrors the "hosts" branch of jsrpc.php?method=patternselect.get.
 */
class HostPatternSelect extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'search' => 'required|string',
			'limit' => 'int32',
			'groupids' => 'array_id',
			'wildcard_allowed' => 'in 1'
		]);

		if (!$ret) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['result' => []])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->getUserType() >= USER_TYPE_ZABBIX_USER;
	}

	protected function doAction(): void {
		$search = $this->getInput('search');
		$wildcard = $this->hasInput('wildcard_allowed') && strpos($search, '*') !== false;

		/*
		 * Resolve these before calling API::Host(). API::*() calls share one wrapper object, so any other API call made
		 * while building the parameters (getSubGroups() and CSettingsHelper::get() both make one) would redirect ->get()
		 * to that other service.
		 */
		// getSubGroups() includes nested host groups, as core does.
		$groupids = $this->hasInput('groupids') ? getSubGroups($this->getInput('groupids')) : null;
		$limit = $this->getInput('limit', CSettingsHelper::get(CSettingsHelper::SEARCH_LIMIT));

		$db_hosts = API::Host()->get([
			'output' => ['name'],
			'groupids' => $groupids,
			'search' => ['name' => $search.($wildcard ? '*' : '')],
			'searchWildcardsEnabled' => $wildcard,
			'sortfield' => 'name',
			'limit' => $limit
		]);

		// The typed pattern is always the first choice, followed by matching host names.
		$names = array_diff(array_column($db_hosts, 'name'), [$search]);
		$result = array_map(
			static fn(string $name): array => ['name' => $name, 'id' => $name],
			[$search, ...$names]
		);

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode(['result' => $result])]));
	}
}
