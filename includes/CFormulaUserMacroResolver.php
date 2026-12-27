<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CMacrosResolverGeneral;

/**
 * Resolves {$...} user macros in a formula the way the frontend resolves them
 * for an item on a host: host value, then linked templates, then the global
 * value (CMacrosResolverGeneral::getUserMacros). {$DSn}/{$DS:n} are the
 * widget's sibling-dataset references, never user macros - a real user macro
 * with such a name is shadowed.
 */
class CFormulaUserMacroResolver extends CMacrosResolverGeneral {

	/**
	 * @param string $formula
	 * @param array $hostids  Context hosts; empty = global values only.
	 *
	 * @return array ['values' => [token => value], 'unresolved' => [token, ...]]
	 */
	public static function resolve(string $formula, array $hostids): array {
		$extracted = self::extractMacros([$formula], ['usermacros' => true]);
		$tokens = array_filter($extracted['usermacros'] ?? [],
			static fn(string $token): bool => !preg_match('/^\{\$DS:?\d+\}$/', $token),
			ARRAY_FILTER_USE_KEY
		);

		if (!$tokens) {
			return ['values' => [], 'unresolved' => []];
		}

		// One resolver call per 10000-hostid batch - same batching the other
		// macro resolution passes in this module use. With multiple chunks,
		// += keeps the first chunk's value for a macro; that is only sound
		// while the context is 0 or 1 host - revisit before feeding a host
		// population here.
		$values = [];
		foreach ($hostids ? array_chunk($hostids, 10000) : [[]] as $chunk) {
			$resolved = self::getUserMacros([['hostids' => $chunk, 'macros' => $tokens]], [], true);
			$values += $resolved[0] ?? [];
		}

		return [
			'values' => $values,
			'unresolved' => array_values(array_diff(array_keys($tokens), array_keys($values)))
		];
	}
}
