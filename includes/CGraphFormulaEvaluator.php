<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CExpressionParser,
	CExpressionParserResult,
	CFilterParser,
	CGlobalRegexp,
	CHistFunctionParser,
	CNumberParser,
	CParser,
	CRegexHelper,
	CRelativeTimeParser;

/**
 * Evaluate a Zabbix calculated-item expression at each display tick using data
 * that is already in PHP memory.
 *
 * Zabbix's own runtime for calculated items lives in the C server; PHP only has
 * the parser (CExpressionParser) and validators. This class fills the gap for
 * the graph widget: parse once with the stock parser, compile the token tree to
 * RPN, bind pre-fetched per-item series (already bucketed to the display grid
 * by CHistoryManager::getGraphAggregationByWidth), then evaluate per tick.
 *
 * Approximations vs. the C server:
 *  - History functions operate on display-bucket aggregates, not raw samples.
 *    last() at tick t returns the avg of the last bucket <= t; avg()/min()/max()
 *    over a window aggregate the corresponding bucket column; sum()/count() are
 *    approximated over buckets, not raw sample counts. This is what the graph
 *    already draws for a plain metric, so the formula is consistent with the
 *    lines it sits next to.
 *  - Only a subset of hist/math functions is implemented (see the *_FUNCS
 *    tables below). Anything the parser accepts but this class does not is
 *    reported by name via getError().
 */
class CGraphFormulaEvaluator {

	// Result of shunting-yard: flat array of ops. See evaluate() for the shape.
	private array $rpn = [];

	// Item queries referenced by the expression, keyed by their literal match
	// (e.g. '/*/net.if.in[*]?[group="X"]'). Each entry:
	//   ['host' => string, 'item' => string, 'groups' => string[], 'tags' => [['tag', 'value'?], ...]]
	private array $queries = [];

	// Bound data. For each qid, one entry per resolved item: parallel arrays
	// clocks[]/min[]/avg[]/max[] sorted ascending by clock.
	private array $series = [];

	// Bound trend data (hourly rows): clocks[]/min[]/avg[]/max[]/cnt[].
	private array $trends = [];

	// trend*() calls in the compiled expression: [[qid, period_sec, shift_str], ...].
	// Kept so the caller can compute the trends span to prefetch.
	private array $trend_calls = [];

	// baseline*() calls: [[qid, period_sec, shift_str, season_unit, seasons], ...].
	private array $baseline_calls = [];

	// Fixed window lengths and fixed shift offsets - the fallback bucket grid
	// for shifted no-interval formulas divides their gcd when possible.
	private array $grid_terms = [];

	// {$DSn} references: which sibling data-set indexes the formula reads.
	private array $ds_refs = [];

	// Bound sibling-dataset series: ds_num => [ {clocks[], avg[], cur_i, cur_t}, ... ].
	private array $ds_series = [];

	// Cached CRelativeTimeParser per distinct time_shift string.
	private array $shift_parsers = [];

	private string $error = '';

	// When set, bound series clocks are the aligned interval-bucket starts and
	// evaluate() is called on that same grid. Period-less hist lookups (last(),
	// change(), last_foreach() with no window) then require a bucket AT the
	// tick rather than sample-and-holding the previous one, so an operand gap
	// becomes a formula gap and the dataset's Missing data setting decides how
	// it's drawn - matching the neighboring aggregated lines instead of
	// flat-lining across empty buckets.
	private bool $strict_tick = false;

	private CNumberParser $number_parser;

	// Float comparisons in counting functions mirror the server's
	// zbx_double_compare()/epsilon margins (zbxnum/num.c:139).
	private const DBL_EPSILON = 2.22e-16;

	// Functions that turn string/text/log history into a drawable number.
	// A query may resolve string items only when every function reading it
	// is in this set (the graph can only draw numbers). The '@str' entries
	// are last()/first() calls whose value is proven at compile time to feed
	// only in() or = / <> - the places a string value is legal.
	public const STRING_OK_FUNCS = [
		'count', 'countunique', 'find', 'nodata', 'item_count', 'change',
		'changecount', 'firstclock', 'lastclock', 'count_foreach',
		'exists_foreach', 'last@str', 'first@str', 'last_foreach@str', 'first_foreach@str'
	];

	// Compiled operator/pattern matchers, keyed "op\x00pattern".
	private array $count_matchers = [];

	// Non-fatal per-dataset messages (e.g. a failed fit draws a gap and says
	// why). Keyed by message so each shows once.
	private array $notices = [];

	// Binary-operator precedence (higher binds tighter). Unary '-' and 'not'
	// are handled separately (they never sit on the operator stack next to a
	// binary op with the wrong precedence because they're right-associative
	// and highest).
	private const PREC = [
		'or' => 1,
		'and' => 2,
		'=' => 3, '<>' => 3,
		'<' => 4, '<=' => 4, '>' => 4, '>=' => 4,
		'+' => 5, '-' => 5,
		'*' => 6, '/' => 6
	];

	private const HIST_SCALAR = [
		'last', 'first', 'min', 'max', 'avg', 'sum', 'count', 'countunique', 'change',
		'nodata', 'percentile', 'rate', 'changecount', 'monoinc', 'monodec', 'find',
		'firstclock', 'lastclock', 'item_count', 'forecast', 'timeleft',
		// Statistical over a window - same math as the reducer form, applied
		// to one item's bucket-avgs in (t-period, t].
		'stddevpop', 'stddevsamp', 'varpop', 'varsamp', 'sumofsquares',
		'mad', 'kurtosis', 'skewness'
	];

	// trend*() - period:time_shift form, evaluated against hourly trend rows.
	// trendstl is intentionally left out (full STL decomposition).
	private const HIST_TREND = ['trendavg', 'trendmin', 'trendmax', 'trendsum', 'trendcount'];

	// Seasonal baselines - trends-sourced like the server (evalfunc.c
	// evaluate_BASELINE reads trends/trends_uint via zbx_baseline_get_data).
	private const HIST_BASELINE = ['baselinewma', 'baselinedev'];

	// Calendar season units (zbx_tm_str_to_unit, >= hour) with their widest
	// wall-clock spans for the trends prefetch bound (DST hour included).
	private const SEASON_SPAN_MAX = [
		'h' => 3600, 'd' => 90000, 'w' => 608400, 'M' => 2678400, 'y' => 31622400
	];

	private const HIST_FOREACH = [
		'last_foreach', 'min_foreach', 'max_foreach', 'avg_foreach',
		'sum_foreach', 'count_foreach', 'exists_foreach'
	];

	// Math functions the per-tick evaluator implements. Anything else the
	// parser accepts is rejected with a named error at compile time.
	private const MATH_FUNCS = [
		// reducers - accept N scalar args or a single foreach-array arg
		'min', 'max', 'avg', 'sum', 'count',
		'stddevpop', 'stddevsamp', 'varpop', 'varsamp', 'sumofsquares',
		'mad', 'kurtosis', 'skewness',
		// membership
		'in',
		// unary numeric
		'abs', 'sqrt', 'cbrt', 'ceil', 'floor', 'exp', 'expm1', 'log', 'log10', 'signum',
		'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'sinh', 'cosh', 'tanh', 'cot',
		'degrees', 'radians',
		// binary numeric
		'power', 'mod', 'round', 'truncate', 'atan2',
		'bitand', 'bitor', 'bitxor', 'bitlshift', 'bitrshift', 'bitnot',
		// misc
		'between', 'e', 'pi',
		// date/time - evaluated at the tick's timestamp
		'date', 'time', 'dayofmonth', 'dayofweek', 'now'
	];

	// Reducing math functions: flatten array/scalar args and reduce.
	private const MATH_REDUCERS = [
		'min', 'max', 'avg', 'sum', 'count',
		'stddevpop', 'stddevsamp', 'varpop', 'varsamp', 'sumofsquares',
		'mad', 'kurtosis', 'skewness'
	];

	public function __construct(private string $expression) {
		$this->number_parser = new CNumberParser([
			'with_size_suffix' => true, 'with_time_suffix' => true, 'with_year' => true
		]);
	}

	public function getError(): string {
		return $this->error;
	}

	/**
	 * Non-fatal messages collected during evaluation (the line still draws;
	 * gapped ticks explain themselves on the widget).
	 */
	public function getNotices(): array {
		return array_keys($this->notices);
	}

	/**
	 * gcd of the fixed window lengths (and fixed shift offsets) in the
	 * expression; 0 when none.
	 */
	public function getGridGcd(): int {
		$g = 0;
		foreach ($this->grid_terms as $term) {
			$a = $g;
			$b = $term;
			while ($b) {
				[$a, $b] = [$b, $a % $b];
			}
			$g = $a;
		}
		return $g;
	}

	public function getQueries(): array {
		return $this->queries;
	}

	public function setStrictTick(bool $on): void {
		$this->strict_tick = $on;
	}

	/**
	 * Attach hourly trend rows for one (query, item) pair.
	 * $rows: [['clock','min','avg','max','count'], ...].
	 */
	public function bindTrends(string $qid, string $itemid, array $rows): void {
		usort($rows, static fn($a, $b) => $a['clock'] <=> $b['clock']);
		$c = $mn = $av = $mx = $ct = [];
		foreach ($rows as $r) {
			$c[] = (int) $r['clock'];
			$mn[] = (float) $r['min'];
			$av[] = (float) $r['avg'];
			$mx[] = (float) $r['max'];
			$ct[] = (float) ($r['count'] ?? 1);
		}
		$this->trends[$qid][$itemid] = [
			'clocks' => $c, 'min' => $mn, 'avg' => $av, 'max' => $mx, 'cnt' => $ct,
			'cur_i' => -1, 'cur_t' => PHP_INT_MIN
		];
	}

	/**
	 * The trends time span the caller must prefetch so every trend*() call in
	 * the expression can be answered at every tick in [$t_from, $t_to].
	 * Returns [qids => [qid,...], from => int, to => int] or null if no
	 * trend*() calls are present.
	 */
	public function getTrendSpan(int $t_from, int $t_to): ?array {
		if (!$this->trend_calls && !$this->baseline_calls) {
			return null;
		}
		$min = PHP_INT_MAX; $max = PHP_INT_MIN; $qids = [];
		foreach ($this->trend_calls as [$qid, $period, $shift]) {
			$qids[$qid] = true;
			// end(t) = resolve(shift, is_start=true, at=t); start = end - period.
			$e_lo = $this->resolveShift($shift, $t_from);
			$e_hi = $this->resolveShift($shift, $t_to);
			if ($e_lo === null || $e_hi === null) continue;
			$min = min($min, $e_lo - $period, $e_hi - $period);
			$max = max($max, $e_lo, $e_hi);
		}
		foreach ($this->baseline_calls as [$qid, $period, $shift, $unit, $seasons]) {
			$qids[$qid] = true;
			$e_lo = $this->resolveShift($shift, $t_from);
			$e_hi = $this->resolveShift($shift, $t_to);
			if ($e_lo === null || $e_hi === null) continue;
			// Deepest season: (seasons+1) calendar steps (the server fetches
			// one extra period for the skip), plus the period itself and a
			// day of slack - the span bound rounds in UTC while the baseline
			// itself rounds in the system timezone, which can differ by up to
			// a timezone offset.
			$depth = ($seasons + 1) * self::SEASON_SPAN_MAX[$unit] + $period + 90000;
			$min = min($min, $e_lo - $depth);
			$max = max($max, $e_lo + 90000, $e_hi + 90000);
		}
		if ($min === PHP_INT_MAX) {
			return null;
		}
		// Round out to hour boundaries (trend rows are hourly).
		return [
			'qids' => array_keys($qids),
			'from' => $min - ($min % 3600),
			'to' => $max + (3600 - $max % 3600) % 3600
		];
	}

	/**
	 * Sibling data-set indices referenced via {$DSn}.
	 */
	public function getDatasetRefs(): array {
		return array_keys($this->ds_refs);
	}

	/**
	 * Attach one already-computed metric line from a sibling data set.
	 * $points is the widget's own [clock => ['min','avg','max']] array; only
	 * 'avg' is read (that's what the fill/line draws).
	 */
	public function bindDataset(int $ds_num, array $points): void {
		ksort($points, SORT_NUMERIC);
		$c = $a = [];
		foreach ($points as $clock => $p) {
			if ($p === null || !isset($p['avg'])) continue;
			$c[] = (int) $clock;
			$a[] = (float) $p['avg'];
		}
		$this->ds_series[$ds_num][] = [
			'clocks' => $c, 'avg' => $a, 'cur_i' => -1, 'cur_t' => PHP_INT_MIN
		];
	}

	/**
	 * Sorted union of the point-clocks of every referenced sibling data set -
	 * the ticks the fills actually plot at. A DS-only formula evaluated on
	 * this grid overlays the fills exactly.
	 */
	public function getDatasetTicks(): array {
		$all = [];
		foreach ($this->ds_series as $lines) {
			foreach ($lines as $s) {
				foreach ($s['clocks'] as $c) $all[$c] = true;
			}
		}
		$t = array_keys($all);
		sort($t, SORT_NUMERIC);
		return $t;
	}

	private function dsValue(int $ds_num, int $t): ?float {
		if (empty($this->ds_series[$ds_num])) {
			return null;
		}
		// Sum of each bound line's value at the last tick <= t (sample-and-
		// hold - matches how the fill visually reads between its own points).
		// For an aggregate-by-dataset neighbor there is exactly one line so
		// this is just its value; for an aggregate-by-item neighbor it's the
		// stacked total.
		$sum = 0.0; $any = false;
		foreach ($this->ds_series[$ds_num] as &$s) {
			$i = $this->seekLeq($s, $t);
			if ($i >= 0) { $sum += $s['avg'][$i]; $any = true; }
		}
		unset($s);
		return $any ? $sum : null;
	}

	// Time-shift rounding (now/d, now/w, ...) is UTC-based: deterministic and
	// viewer-independent, so the same widget draws the same values for every
	// viewer (profile timezone shifts axis labels only). This coincides with
	// server-side trend*() rounding when the Zabbix server runs in UTC and
	// deviates from it otherwise (known deviation; the frontend has no neutral
	// server-tz to consult - PHP's default tz here is the viewer's profile).
	private function resolveShift(string $shift, int $t): ?int {
		if ($shift === '') {
			return $t;
		}
		if (!isset($this->shift_parsers[$shift])) {
			$p = new CRelativeTimeParser();
			$this->shift_parsers[$shift] = ($p->parse($shift) == CParser::PARSE_SUCCESS) ? $p : false;
		}
		$p = $this->shift_parsers[$shift];
		if ($p === false) {
			return null;
		}
		$dt = $p->getDateTime(true, null, $t);
		return ($dt !== null) ? $dt->getTimestamp() : null;
	}

	/**
	 * Baseline period rounding. The server rounds the data period and steps
	 * the seasons in the SAME (daemon-local) timezone; here both use the
	 * system-timezone stand-in, while trend*() keeps its UTC rounding rule.
	 */
	private function resolveShiftSystemTz(string $shift, int $t): ?int {
		if ($shift === '') {
			return $t;
		}

		if (!isset($this->shift_parsers[$shift])) {
			$p = new CRelativeTimeParser();
			$this->shift_parsers[$shift] = ($p->parse($shift) == CParser::PARSE_SUCCESS) ? $p : false;
		}
		$p = $this->shift_parsers[$shift];
		if ($p === false) {
			return null;
		}
		$dt = $p->getDateTime(true, self::systemTz(), $t);
		return ($dt !== null) ? $dt->getTimestamp() : null;
	}

	private static function systemTz(): \DateTimeZone {
		static $tz = null;
		if ($tz === null) {
			$tz = new \DateTimeZone(ini_get('date.timezone') ?: 'UTC');
		}
		return $tz;
	}

	/**
	 * Parse and compile. Returns false and sets getError() on any problem
	 * (syntax, unsupported function, unsupported filter form).
	 */
	public function compile(): bool {
		$parser = new CExpressionParser([
			'calculated' => true,
			'host_macro' => true,
			'empty_host' => true,
			'usermacros' => true
		]);

		if ($parser->parse($this->expression) != CParser::PARSE_SUCCESS) {
			$this->error = $parser->getError();
			return false;
		}

		try {
			$this->rpn = $this->toRpn($parser->getResult()->getTokens());
		}
		catch (\InvalidArgumentException $e) {
			$this->error = $e->getMessage();
			return false;
		}

		$this->markStringConsumers();

		return true;
	}

	/**
	 * Compile-time type flow: a last()/first() value may be a STRING only
	 * when its one consumer is in() or = / <> (the places a string is legal).
	 * Such calls are re-recorded as 'last@str'/'first@str' in the query's
	 * function list, which the item-resolution gate accepts for string items.
	 */
	private function markStringConsumers(): void {
		$stack = []; // rpn index of the producing op, -1 for derived values

		foreach ($this->rpn as $idx => $op) {
			switch ($op[0]) {
				case 'n':
				case 's':
				case 'h':
				case 'hN':
				case 'tr':
				case 'ds':
					$stack[] = $idx;
					break;

				case 'u':
					array_pop($stack);
					$stack[] = -1;
					break;

				case 'b': {
					$b = array_pop($stack);
					$a = array_pop($stack);
					if ($op[1] === '=' || $op[1] === '<>') {
						$this->markStrOk($a);
						$this->markStrOk($b);
					}
					$stack[] = -1;
					break;
				}

				case 'm': {
					$args = ($op[2] > 0) ? array_splice($stack, -$op[2]) : [];
					if ($op[1] === 'in') {
						foreach ($args as $ai) {
							$this->markStrOk($ai);
						}
					}
					// count(<fn>_foreach(...)) only counts elements, so string
					// values are legal there too (server counts text items in
					// count(last_foreach(...))).
					elseif ($op[1] === 'count') {
						foreach ($args as $ai) {
							$this->markStrOk($ai);
						}
					}
					$stack[] = -1;
					break;
				}
			}
		}
	}

	private function markStrOk($idx): void {
		if (!is_int($idx) || $idx < 0) {
			return;
		}
		$op = $this->rpn[$idx];
		if ($op[0] === 'h' && ($op[1] === 'last' || $op[1] === 'first')) {
			// scalar last()/first() - re-recorded below
		}
		elseif ($op[0] === 'hN' && ($op[1] === 'last_foreach' || $op[1] === 'first_foreach')) {
			// value-foreach feeding in()/count()/=/<> - same re-record
		}
		else {
			return;
		}
		$fns = &$this->queries[$op[2]]['functions'];
		if (($k = array_search($op[1], $fns, true)) !== false) {
			unset($fns[$k]);
		}
		$fns[] = $op[1].'@str';
		unset($fns);
	}

	/**
	 * Attach fetched data for one (query, item) pair. $rows are the
	 * getGraphAggregationByWidth() result rows for that item:
	 * [['clock' => int, 'min' => float, 'avg' => float, 'max' => float], ...].
	 */
	public function bindSeries(string $qid, string $itemid, array $rows): void {
		usort($rows, static fn($a, $b) => $a['clock'] <=> $b['clock']);

		$clocks = $mins = $avgs = $maxs = [];
		foreach ($rows as $r) {
			$clocks[] = (int) $r['clock'];
			$mins[]   = (float) $r['min'];
			$avgs[]   = (float) $r['avg'];
			$maxs[]   = (float) $r['max'];
		}

		$this->series[$qid][$itemid] = [
			'clocks' => $clocks, 'min' => $mins, 'avg' => $avgs, 'max' => $maxs,
			// Linear cursor for seekLeq(): the eval loop calls evaluate() with
			// non-decreasing t, so per-series "last bucket <= t" only advances.
			'cur_i' => -1, 'cur_t' => PHP_INT_MIN
		];
	}

	/**
	 * Bind raw string/text/log rows ([['clock','value'], ...]) for a query
	 * resolved to a string item. Counting functions then run on raw samples,
	 * which is the server's own behavior for these value types.
	 */
	public function bindStringSeries(string $qid, string $itemid, array $rows): void {
		usort($rows, static fn($a, $b) => $a['clock'] <=> $b['clock']);

		$clocks = $vals = [];
		foreach ($rows as $r) {
			$clocks[] = (int) $r['clock'];
			$vals[]   = (string) $r['value'];
		}

		$this->series[$qid][$itemid] = [
			'clocks' => $clocks, 'vals' => $vals, 'str' => true,
			'cur_i' => -1, 'cur_t' => PHP_INT_MIN
		];
	}

	/**
	 * Sorted union of all bound clocks - the display ticks the formula will be
	 * evaluated on.
	 */
	public function getTicks(): array {
		$all = [];
		foreach ($this->series as $per_item) {
			foreach ($per_item as $s) {
				foreach ($s['clocks'] as $c) {
					$all[$c] = true;
				}
			}
		}
		$ticks = array_keys($all);
		sort($ticks, SORT_NUMERIC);
		return $ticks;
	}

	/**
	 * Evaluate the compiled expression at tick $t. Returns null when the value
	 * is undefined (missing operand data, division by zero, log of a
	 * non-positive, etc.) so the caller can simply skip that tick.
	 */
	public function evaluate(int $t): ?float {
		$stack = [];

		foreach ($this->rpn as $op) {
			switch ($op[0]) {
				case 'n':
				case 's':
					$stack[] = $op[1];
					break;

				case 'u': {
					$a = array_pop($stack);
					if (is_string($a)) {
						$this->notices[_('text values only work with =, <> and in()')] = true;
						$stack[] = null;
						break;
					}
					if ($a === null || is_array($a)) { $stack[] = null; break; }
					$stack[] = ($op[1] === '-') ? -$a : ($a == 0 ? 1.0 : 0.0); // 'not'
					break;
				}

				case 'b': {
					$b = array_pop($stack);
					$a = array_pop($stack);
					$stack[] = $this->binOp($op[1], $a, $b);
					break;
				}

				case 'h': {
					// scalar hist func on a single-item query. The period's
					// :time_shift moves the window end (the server's
					// ts_end -= time_shift in evalfunc.c).
					$te = ($op[6] === '') ? $t : $this->resolveShift($op[6], $t);
					$stack[] = ($te === null)
						? null
						: $this->histScalar($op[1], $op[2], $op[3], $op[4], $op[5], $te);
					break;
				}

				case 'hN': {
					// foreach hist func: push an array (may be empty)
					$te = ($op[6] === '') ? $t : $this->resolveShift($op[6], $t);
					$stack[] = ($te === null)
						? []
						: $this->histForeach($op[1], $op[2], $op[3], $op[4], $op[5], $te);
					break;
				}

				case 'tr': {
					$stack[] = $this->trendOne($op[1], $op[2], $op[3], $op[4], $t);
					break;
				}

				case 'bl': {
					$stack[] = $this->baselineOne($op[1], $op[2], $op[3], $op[4], $op[5], $op[6], $t);
					break;
				}

				case 'ds': {
					$stack[] = $this->dsValue($op[1], $t);
					break;
				}

				case 'm': {
					$argc = $op[2];
					$args = ($argc > 0) ? array_splice($stack, -$argc) : [];
					$stack[] = $this->mathFunc($op[1], $args, $t);
					break;
				}
			}
		}

		$v = array_pop($stack);
		if (is_array($v) || is_string($v)) {
			// A bare foreach / bare string with no reducing wrapper is
			// meaningless as one numeric line.
			return null;
		}
		return ($v === null || !is_finite($v)) ? null : (float) $v;
	}

	// ---- compile ------------------------------------------------------------

	/**
	 * Shunting-yard over a CExpressionParserResult token stream. HIST_FUNCTION
	 * and MATH_FUNCTION tokens are treated as operands (their arguments are
	 * pre-parsed sub-trees, so no function-call handling is needed here).
	 */
	private function toRpn(array $tokens): array {
		$out = [];
		$ops = [];
		$expect_operand = true; // start / after '(' / after operator

		foreach ($tokens as $tok) {
			switch ($tok['type']) {
				case CExpressionParserResult::TOKEN_TYPE_NUMBER:
					$this->number_parser->parse($tok['match']);
					$out[] = ['n', $this->number_parser->calcValue()];
					$expect_operand = false;
					break;

				case CExpressionParserResult::TOKEN_TYPE_HIST_FUNCTION:
					$out[] = $this->compileHist($tok);
					$expect_operand = false;
					break;

				case CExpressionParserResult::TOKEN_TYPE_MATH_FUNCTION: {
					$fn = $tok['data']['function'];
					if (!in_array($fn, self::MATH_FUNCS, true)) {
						throw new \InvalidArgumentException(
							_s('math function "%1$s" is not supported in graph formulas', $fn)
						);
					}
					// Each parameter is a TOKEN_TYPE_EXPRESSION with its own
					// nested token stream; compile and inline in order so each
					// leaves exactly one value on the stack.
					foreach ($tok['data']['parameters'] as $param) {
						foreach ($this->toRpn($param['data']['tokens']) as $p) {
							$out[] = $p;
						}
					}
					$out[] = ['m', $fn, count($tok['data']['parameters'])];
					$expect_operand = false;
					break;
				}

				case CExpressionParserResult::TOKEN_TYPE_OPEN_BRACE:
					$ops[] = '(';
					$expect_operand = true;
					break;

				case CExpressionParserResult::TOKEN_TYPE_CLOSE_BRACE:
					while ($ops && end($ops) !== '(') {
						$out[] = $this->popOp($ops);
					}
					array_pop($ops); // '('
					$expect_operand = false;
					break;

				case CExpressionParserResult::TOKEN_TYPE_OPERATOR: {
					$sym = $tok['match'];

					if ($sym === 'not' || ($sym === '-' && $expect_operand)) {
						// Unary: right-associative, highest precedence.
						$ops[] = ['u', ($sym === 'not') ? 'not' : '-'];
						$expect_operand = true;
						break;
					}

					$prec = self::PREC[$sym];
					while ($ops) {
						$top = end($ops);
						if ($top === '(') {
							break;
						}
						// Unary on top always binds tighter than any binary.
						if (is_array($top) && $top[0] === 'u') {
							$out[] = array_pop($ops);
							continue;
						}
						if (self::PREC[$top] >= $prec) {
							$out[] = ['b', array_pop($ops)];
							continue;
						}
						break;
					}
					$ops[] = $sym;
					$expect_operand = true;
					break;
				}
	
				case CExpressionParserResult::TOKEN_TYPE_STRING: {
					// Quoted string literal - only reachable as an operator /
					// pattern arg to count(foreach, "op", "pat"). A numeric
					// string coerces to a number so = "3" behaves like = 3
					// (matching the C server); anything else lands on the stack
					// as a raw string, which arithmetic/scalar-math treat as
					// undefined (null) rather than crashing the render.
					$v = CExpressionParser::unquoteString($tok['match']);
					$out[] = is_numeric($v) ? ['n', (float) $v] : ['s', $v];
					$expect_operand = false;
					break;
				}
	
				case CExpressionParserResult::TOKEN_TYPE_USER_MACRO:
					// {$DSn} / {$DS:n} - value of sibling data set n at this
					// tick (its already-aggregated point). Lets a formula
					// compute exactly fill_A / fill_B without re-fetching.
					if (preg_match('/^\{\$DS:?(\d+)\}$/', $tok['match'], $m)) {
						$n = (int) $m[1];
						$this->ds_refs[$n] = true;
						$out[] = ['ds', $n];
						$expect_operand = false;
						break;
					}
					// fallthrough
				case CExpressionParserResult::TOKEN_TYPE_MACRO:
				case CExpressionParserResult::TOKEN_TYPE_LLD_MACRO:
				case CExpressionParserResult::TOKEN_TYPE_FUNCTIONID_MACRO:
					throw new \InvalidArgumentException(
						_s('token "%1$s" is not supported in graph formulas', $tok['match'])
					);
	
				case CExpressionParserResult::TOKEN_TYPE_EXPRESSION:
					// A math-function argument wrapper; only reached via the
					// MATH_FUNCTION branch above, but be defensive.
					foreach ($this->toRpn($tok['data']['tokens']) as $p) {
						$out[] = $p;
					}
					$expect_operand = false;
					break;
			}
		}
	
		while ($ops) {
			$out[] = $this->popOp($ops);
		}
	
		return $out;
	}
	
	private function popOp(array &$ops): array {
		$top = array_pop($ops);
		return (is_array($top) && $top[0] === 'u') ? $top : ['b', $top];
	}
	
	/**
	 * Turn a HIST_FUNCTION token into an RPN op and register its /host/key
	 * query (with any ?[...] filter reduced to group/tag lists).
	 */
	private function compileHist(array $tok): array {
		$fn = $tok['data']['function'];
	
		if (!in_array($fn, self::HIST_SCALAR, true)
				&& !in_array($fn, self::HIST_FOREACH, true)
				&& !in_array($fn, self::HIST_TREND, true)
				&& !in_array($fn, self::HIST_BASELINE, true)) {
			throw new \InvalidArgumentException(
				_s('history function "%1$s" is not supported in graph formulas', $fn)
			);
		}
	
		$q = $tok['data']['parameters'][0];
		if ($q['type'] != CHistFunctionParser::PARAM_TYPE_QUERY) {
			throw new \InvalidArgumentException(_('invalid history-function query'));
		}
	
		$qid = $q['match'];
		if (!array_key_exists($qid, $this->queries)) {
			$this->queries[$qid] = [
				'host' => $q['data']['host'],
				'item' => $q['data']['item']
			] + $this->compileFilter($q['data']['filter']['tokens']);
		}
	
		// Optional period (parameter 1). sec_num like '5m' or '#3'; time_shift
		// like 'now/d-1d' (trend*() only).
		$sec = null;
		$num = null;
		$shift = '';
		if (isset($tok['data']['parameters'][1])
				&& $tok['data']['parameters'][1]['type'] == CHistFunctionParser::PARAM_TYPE_PERIOD) {
			$sn = $tok['data']['parameters'][1]['data']['sec_num'];
			$shift = $tok['data']['parameters'][1]['data']['time_shift'] ?? '';
			if ($sn !== '' && $sn[0] === '#') {
				$num = max(1, (int) substr($sn, 1));
			}
			elseif ($sn !== '') {
				$sec = timeUnitToSeconds($sn, true);
			}
		}
	
		// Extra parameters (2..N) for percentile / changecount / monoinc /
		// monodec / find. Quoted -> string, unquoted -> number.
		$extras = [];
		for ($i = 2; isset($tok['data']['parameters'][$i]); $i++) {
			$p = $tok['data']['parameters'][$i];
			switch ($p['type']) {
				case CHistFunctionParser::PARAM_TYPE_QUOTED:
					$extras[] = \CHistFunctionParser::unquoteParam($p['match']);
					break;
				case CHistFunctionParser::PARAM_TYPE_UNQUOTED:
					$this->number_parser->parse($p['match']);
					$extras[] = $this->number_parser->calcValue();
					break;
				case CHistFunctionParser::PARAM_TYPE_EMPTY:
					$extras[] = null;
					break;
				default:
					$extras[] = $p['match'];
			}
		}
	
		// Which functions read this query, and the widest time window any of
		// them uses - item resolution needs both (string-item eligibility,
		// raw-history fetch span).
		$this->queries[$qid]['functions'][] = $fn;
		$this->queries[$qid]['max_window'] = max($this->queries[$qid]['max_window'] ?? 0, $sec ?? 0);
	
		// A shifted history window reaches data older than the display range;
		// record the worst-case displacement so fetches extend deep enough
		// (one calendar day of slack covers the rounding forms).
		if ($shift !== '' && !in_array($fn, self::HIST_TREND, true)
				&& !in_array($fn, self::HIST_BASELINE, true)) {
			$ref = time();
			$end = $this->resolveShift($shift, $ref);
			if ($end === null) {
				throw new \InvalidArgumentException(_s('invalid time shift "%1$s"', $shift));
			}
			$this->queries[$qid]['shift_depth'] = max($this->queries[$qid]['shift_depth'] ?? 0,
				max(0, $ref - $end) + 90000
			);
	
			// Fixed offsets join the grid terms so shifted window ends land
			// on the fallback grid too.
			if (preg_match('/^now-(\d+)([smhdw])$/', $shift, $m2)) {
				$this->grid_terms[] = (int) $m2[1]
					* ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][$m2[2]];
			}
		}
	
		// Fixed window lengths drive the fallback-grid choice: a bucket count
		// over a half-open window is phase-constant only when the interval
		// divides the window length.
		if ($sec !== null && !in_array($fn, self::HIST_TREND, true)
				&& !in_array($fn, self::HIST_BASELINE, true)) {
			$this->grid_terms[] = $sec;
		}
	
		if (in_array($fn, self::HIST_TREND, true)) {
			$this->trend_calls[] = [$qid, $sec ?? 0, $shift];
			$this->queries[$qid]['trends'] = true;
			return ['tr', $fn, $qid, $sec ?? 0, $shift];
		}
	
		if (in_array($fn, self::HIST_BASELINE, true)) {
			// baseline*(query, period:shift, "season unit", seasons) - the
			// data period needs its shift (like trend*()); the season unit is
			// calendar-stepped and must be hour or larger (zbx_tm_str_to_unit).
			$unit = (string) ($extras[0] ?? '');
			$seasons = (int) ($extras[1] ?? 0);
			if ($sec === null || $shift === '') {
				throw new \InvalidArgumentException(
					_s('function "%1$s": the data period needs a time shift, e.g. 1d:now/d', $fn)
				);
			}
			if (!array_key_exists($unit, self::SEASON_SPAN_MAX)) {
				throw new \InvalidArgumentException(
					_s('function "%1$s": the season unit must be one of h, d, w, M, y', $fn)
				);
			}
			if ($seasons < 1) {
				throw new \InvalidArgumentException(
					_s('function "%1$s": the season count must be at least 1', $fn)
				);
			}
			$this->baseline_calls[] = [$qid, $sec, $shift, $unit, $seasons];
			$this->queries[$qid]['trends'] = true;
			return ['bl', $fn, $qid, $sec, $shift, $unit, $seasons];
		}
	
		// Mark that this query needs display-range history (so a query used
		// only by trend*() doesn't trigger a history fetch).
		$this->queries[$qid]['history'] = true;
	
		return in_array($fn, self::HIST_FOREACH, true)
			? ['hN', $fn, $qid, $sec, $num, $extras, $shift]
			: ['h', $fn, $qid, $sec, $num, $extras, $shift];
	}
	
	/**
	 * Compile a ?[...] filter token stream to a boolean AST plus the derived
	 * facts item resolution needs. Grammar (core precedence, not > and > or):
	 *
	 *   expr  := and_e ('or' and_e)*
	 *   and_e := unary ('and' unary)*
	 *   unary := 'not' unary | '(' expr ')' | term
	 *   term  := keyword ('='|'<>') "string"   (either operand order;
	 *            keyword is group or tag; <> compiles to not(term))
	 *
	 * AST nodes: ['t','group',name] | ['t','tag',name,value|null]
	 *          | ['not',node] | ['and',[nodes]] | ['or',[nodes]]
	 *
	 * Returns:
	 *   filter     AST or null (no filter)
	 *   pos_groups group names occurring under an EVEN number of negations
	 *   pos_tags   tag terms likewise ([['tag', 'value'?], ...])
	 *   all_groups every group name in the filter (for membership evaluation)
	 *   bounding   whether the filter restricts the match set: false when the
	 *              AST is satisfiable with every positive-occurrence term
	 *              false (e.g. ?[not tag="x"]) - then it cannot scope an
	 *              otherwise-unbounded query.
	 */
	private function compileFilter(array $tokens): array {
		if (!$tokens) {
			return ['filter' => null, 'pos_groups' => [], 'pos_tags' => [], 'all_groups' => [],
				'bounding' => false
			];
		}
	
		$i = 0;
		$ast = $this->parseFilterOr($tokens, $i);
		if ($i < count($tokens)) {
			throw new \InvalidArgumentException(_('malformed ?[...] filter'));
		}
	
		$pos_groups = [];
		$pos_tags = [];
		$all_groups = [];
		$walk = function (array $n, int $depth) use (&$walk, &$pos_groups, &$pos_tags, &$all_groups): void {
			switch ($n[0]) {
				case 't':
					if ($n[1] === 'group') {
						$all_groups[$n[2]] = true;
						if ($depth % 2 === 0) {
							$pos_groups[$n[2]] = true;
						}
					}
					elseif ($depth % 2 === 0) {
						$pos_tags[] = ($n[3] !== null)
							? ['tag' => $n[2], 'value' => $n[3]]
							: ['tag' => $n[2]];
					}
					break;
				case 'not':
					$walk($n[1], $depth + 1);
					break;
				default:
					foreach ($n[1] as $c) {
						$walk($c, $depth);
					}
			}
		};
		$walk($ast, 0);
	
		// All-terms-false evaluation: negated terms read true. If the filter
		// is satisfiable under that assignment it does not restrict the set.
		$fixed = function (array $n) use (&$fixed): bool {
			switch ($n[0]) {
				case 't': return false;
				case 'not': return !$fixed($n[1]);
				case 'and':
					foreach ($n[1] as $c) { if (!$fixed($c)) return false; }
					return true;
				default:
					foreach ($n[1] as $c) { if ($fixed($c)) return true; }
					return false;
			}
		};
	
		return [
			'filter' => $ast,
			'pos_groups' => array_keys($pos_groups),
			'pos_tags' => $pos_tags,
			'all_groups' => array_keys($all_groups),
			'bounding' => !$fixed($ast)
		];
	}
	
	/**
	 * Hist functions on a raw string/text/log series. Counting runs over raw
	 * samples (the server's own behavior for these value types); only the
	 * STRING_OK_FUNCS subset is meaningful here - anything else is a gap.
	 */
	private function histOneStr(string $fn, array &$s, ?int $sec, ?int $num, array $extras, int $t, int $i) {
		// last()/first() on a string series return the string itself - only
		// reachable when the compile-time pass proved every consumer is in()
		// or = / <> (strings cannot be drawn directly).
		if ($fn === 'last') {
			$j = $i - max(0, ($num ?? 1) - 1);
			return ($j >= 0) ? $s['vals'][$j] : null;
		}
	
		if ($fn === 'change') {
			// Server semantics for non-numeric types: 0 if the last two
			// values are equal, 1 if they differ (evalfunc.c:1972).
			return ($i > 0) ? (($s['vals'][$i] === $s['vals'][$i - 1]) ? 0.0 : 1.0) : null;
		}
	
		if ($fn === 'lastclock') {
			$j = $i - max(0, ($num ?? 1) - 1);
			return ($j >= 0) ? (float) $s['clocks'][$j] : null;
		}
	
		// Window [lo..i], same bounds logic as the numeric path.
		if ($sec !== null) {
			$lo = self::bsLeq($s['clocks'], $t - $sec) + 1;
		}
		elseif ($num !== null) {
			$lo = max(0, $i - $num + 1);
		}
		else {
			$lo = $i;
		}
		if ($lo > $i) {
			if ($this->strict_tick) {
				return null;
			}
			$lo = $i;
		}
		$len = $i - $lo + 1;
	
		switch ($fn) {
			case 'first':
				return $s['vals'][$lo];
	
			case 'firstclock':
				return (float) $s['clocks'][$lo];
	
			case 'count': {
				$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null, true);
				if ($m === null) return null;
				$c = 0;
				for ($k = $lo; $k <= $i; $k++) {
					if ($m($s['vals'][$k])) $c++;
				}
				return (float) $c;
			}
	
			case 'countunique': {
				// Dedupe first, then match - the server's order.
				$vals = array_unique(array_slice($s['vals'], $lo, $len));
					$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null, true);
					if ($m === null) return null;
					$c = 0;
					foreach ($vals as $v) {
						if ($m($v)) $c++;
					}
					return (float) $c;
				}

				case 'find': {
					$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null, true);
					if ($m === null) return null;
					for ($k = $lo; $k <= $i; $k++) {
						if ($m($s['vals'][$k])) return 1.0;
					}
					return 0.0;
				}

				case 'changecount': {
					// The server's string arm counts every value change and
					// ignores the inc/dec mode parameter (evalfunc.c
					// CHANGECOUNT_STR) - mirrored for parity.
					$c = 0;
					for ($k = $lo + 1; $k <= $i; $k++) {
						if ($s['vals'][$k] !== $s['vals'][$k - 1]) $c++;
					}
					return (float) $c;
				}
			}

			return null;
	}

	/**
	 * Compile a count/find/countunique operator+pattern pair into a matcher
	 * closure for numeric series values, with the server's rules
	 * (zbxeval/count_pattern.c, validate_count_pattern + count_one_dbl):
	 * no operator with a pattern = eq; nothing = match-any; like/regexp/
	 * iregexp with an empty pattern = match-any; any other operator needs a
	 * pattern. Float compares use the epsilon margins; numeric patterns take
	 * unit suffixes; bitand takes "number/mask" (mask defaults to the
	 * number); regexp/iregexp match the 4-decimal stringified value
	 * (ZBX_FS_DBL_EXT(4)) and "@name" reads the named global regular
	 * expression set. Returns null (with getError() set) on an illegal
	 * combination - the server rejects these at evaluation too.
	 */
	private function countMatcher($op, $pattern, bool $is_str = false): ?\Closure {
		$op = ($op === null || $op === '') ? null : strtolower((string) $op);
		$pattern = ($pattern === null) ? '' : (string) $pattern;
		$key = ($is_str ? 's' : 'n').($op ?? "\x01")."\x00".$pattern;

		if (array_key_exists($key, $this->count_matchers)) {
			return $this->count_matchers[$key];
		}

		$m = $is_str
			? $this->compileCountMatcherStr($op, $pattern)
			: $this->compileCountMatcher($op, $pattern);
		if ($m === null && $this->error === '') {
			$this->error = _s('invalid count operator/pattern "%1$s"/"%2$s"', (string) $op, $pattern);
		}

		return $this->count_matchers[$key] = $m;
	}

	/**
	 * Matcher for string/text/log values: like/regexp/iregexp/eq/ne only,
	 * defaulting to like when a pattern is given without an operator
	 * (validate_count_pattern's textual branch). eq/ne with an empty pattern
	 * compare against the empty string, like the server's count_one_str.
	 */
	private function compileCountMatcherStr(?string $op, string $pattern): ?\Closure {
		if ($op === null) {
			$op = ($pattern === '') ? 'any' : 'like';
		}
		if ($pattern === '' && in_array($op, ['like', 'regexp', 'iregexp'], true)) {
			$op = 'any';
		}

		switch ($op) {
			case 'any':
				return static fn(string $v): bool => true;
			case 'eq':
				return static fn(string $v): bool => $v === $pattern;
			case 'ne':
				return static fn(string $v): bool => $v !== $pattern;
			case 'like':
				return static fn(string $v): bool => strpos($v, $pattern) !== false;
			case 'regexp':
			case 'iregexp': {
				if ($pattern[0] === '@') {
					try {
						$re = new CGlobalRegexp($pattern);
					}
					catch (\Exception $e) {
						$this->error = _s('global regular expression "%1$s" does not exist', substr($pattern, 1));
						return null;
					}
					return static fn(string $v): bool => (bool) $re->match($v);
				}
				$rx = '/'.CRegexHelper::handleSlashEscaping($pattern).'/'.($op === 'iregexp' ? 'i' : '');
				return static fn(string $v): bool => (bool) @preg_match($rx, $v);
			}
		}

		$this->error = _s('operator "%1$s" is not supported for counting textual values', $op);
		return null;
	}

	private function compileCountMatcher(?string $op, string $pattern): ?\Closure {
		if ($op === null) {
			$op = ($pattern === '') ? 'any' : 'eq';
		}
		if ($pattern === '' && in_array($op, ['like', 'regexp', 'iregexp'], true)) {
			$op = 'any';
		}

		if ($op === 'any') {
			return static fn(float $v): bool => true;
		}

		if ($op === 'like') {
			$this->error = _('operator "like" is not supported for counting numeric values');
			return null;
		}

		if ($op === 'regexp' || $op === 'iregexp') {
			if ($pattern[0] === '@') {
				try {
					$re = new CGlobalRegexp($pattern);
				}
				catch (\Exception $e) {
					$this->error = _s('global regular expression "%1$s" does not exist', substr($pattern, 1));
					return null;
				}
				return static fn(float $v): bool => (bool) $re->match(sprintf('%.4f', $v));
			}
			$rx = '/'.CRegexHelper::handleSlashEscaping($pattern).'/'.($op === 'iregexp' ? 'i' : '');
			return static fn(float $v): bool => (bool) @preg_match($rx, sprintf('%.4f', $v));
		}

		if ($pattern === '') {
			$this->error = _('pattern must be provided along with operator for numeric values');
			return null;
		}

		if ($op === 'bitand') {
			$mask_s = null;
			if (($slash = strpos($pattern, '/')) !== false) {
				$mask_s = substr($pattern, $slash + 1);
				$pattern = substr($pattern, 0, $slash);
			}
			if (!ctype_digit($pattern) || ($mask_s !== null && !ctype_digit($mask_s))) {
				$this->error = _s('"%1$s" is not a valid numeric unsigned value',
					!ctype_digit($pattern) ? $pattern : $mask_s
				);
				return null;
			}
			$num = (int) $pattern;
			$mask = ($mask_s === null) ? $num : (int) $mask_s;
			return static fn(float $v): bool => (((int) $v) & $mask) === $num;
		}

		if ($this->number_parser->parse($pattern) != CParser::PARSE_SUCCESS) {
			$this->error = _s('"%1$s" is not a valid numeric float value', $pattern);
			return null;
		}
		$p = $this->number_parser->calcValue();
		$eps = self::DBL_EPSILON;

		switch ($op) {
			case 'eq': return static fn(float $v): bool => abs($v - $p) <= $eps;
			case 'ne': return static fn(float $v): bool => abs($v - $p) > $eps;
			case 'gt': return static fn(float $v): bool => $v - $p > $eps;
			case 'ge': return static fn(float $v): bool => $v - $p >= -$eps;
			case 'lt': return static fn(float $v): bool => $p - $v > $eps;
			case 'le': return static fn(float $v): bool => $p - $v >= -$eps;
		}

		$this->error = _s('operator "%1$s" is not supported for counting values', $op);
		return null;
	}

	/**
	 * Evaluate a compiled filter AST. $term is called for each
	 * ['t','group',name] / ['t','tag',name,value|null] leaf and returns
	 * whether the candidate item satisfies it.
	 */
	public static function filterMatches(array $node, callable $term): bool {
		switch ($node[0]) {
			case 't':
				return $term($node);
			case 'not':
				return !self::filterMatches($node[1], $term);
			case 'and':
				foreach ($node[1] as $c) {
					if (!self::filterMatches($c, $term)) {
						return false;
					}
				}
				return true;
			default:	// or
				foreach ($node[1] as $c) {
					if (self::filterMatches($c, $term)) {
						return true;
					}
				}
				return false;
		}
	}

	private function parseFilterOr(array $tokens, int &$i): array {
		$parts = [$this->parseFilterAnd($tokens, $i)];
		while ($i < count($tokens)
				&& $tokens[$i]['type'] == CFilterParser::TOKEN_TYPE_OPERATOR
				&& $tokens[$i]['match'] === 'or') {
			$i++;
			$parts[] = $this->parseFilterAnd($tokens, $i);
		}
		return count($parts) === 1 ? $parts[0] : ['or', $parts];
	}

	private function parseFilterAnd(array $tokens, int &$i): array {
		$parts = [$this->parseFilterUnary($tokens, $i)];
		while ($i < count($tokens)
				&& $tokens[$i]['type'] == CFilterParser::TOKEN_TYPE_OPERATOR
				&& $tokens[$i]['match'] === 'and') {
			$i++;
			$parts[] = $this->parseFilterUnary($tokens, $i);
		}
		return count($parts) === 1 ? $parts[0] : ['and', $parts];
	}

	private function parseFilterUnary(array $tokens, int &$i): array {
		if ($i >= count($tokens)) {
			throw new \InvalidArgumentException(_('malformed ?[...] filter'));
		}
		$t = $tokens[$i];

		if ($t['type'] == CFilterParser::TOKEN_TYPE_OPERATOR && $t['match'] === 'not') {
			$i++;
			return ['not', $this->parseFilterUnary($tokens, $i)];
		}

		if ($t['type'] == CFilterParser::TOKEN_TYPE_OPEN_BRACE) {
			$i++;
			$node = $this->parseFilterOr($tokens, $i);
			if ($i >= count($tokens) || $tokens[$i]['type'] != CFilterParser::TOKEN_TYPE_CLOSE_BRACE) {
				throw new \InvalidArgumentException(_('malformed ?[...] filter'));
			}
			$i++;
			return $node;
		}

		// term: KEYWORD (=|<>) STRING in either operand order.
		if ($i + 2 > count($tokens)) {
			throw new \InvalidArgumentException(_('malformed ?[...] filter'));
		}
		$a = $tokens[$i]; $op = $tokens[$i + 1]; $b = $tokens[$i + 2];
		$i += 3;

		if ($op['type'] != CFilterParser::TOKEN_TYPE_OPERATOR
				|| ($op['match'] !== '=' && $op['match'] !== '<>')) {
			throw new \InvalidArgumentException(
				_s('filter operator "%1$s" is not supported in graph formulas', $op['match'] ?? '')
			);
		}

		if ($a['type'] == CFilterParser::TOKEN_TYPE_KEYWORD
				&& $b['type'] == CFilterParser::TOKEN_TYPE_STRING) {
			$kw = $a['match']; $val = $b;
		}
		elseif ($b['type'] == CFilterParser::TOKEN_TYPE_KEYWORD
				&& $a['type'] == CFilterParser::TOKEN_TYPE_STRING) {
			$kw = $b['match']; $val = $a;
		}
		else {
			throw new \InvalidArgumentException(_('malformed ?[...] filter'));
		}

		$str = CFilterParser::unquoteString($val['match']);

		if ($kw === 'group') {
			$term = ['t', 'group', $str];
		}
		else {	// tag: "name" = exists, "name:value" = exact pair
			$parts = explode(':', $str, 2);
			$term = ['t', 'tag', $parts[0], $parts[1] ?? null];
		}

		return ($op['match'] === '<>') ? ['not', $term] : $term;
	}

	// ---- runtime ------------------------------------------------------------

	private function binOp(string $op, $a, $b): ?float {
		$a_known = !($a === null || is_array($a) || is_string($a));
		$b_known = !($b === null || is_array($b) || is_string($b));

		// and/or follow the server's UNKNOWN dominance (zbxeval/execute.c
		// eval_execute_op_logic_err): a known 0 decides "and" and a known
		// non-zero decides "or" regardless of the other operand; otherwise an
		// unknown operand keeps the result unknown.
		if ($op === 'and') {
			if (($a_known && $a == 0) || ($b_known && $b == 0)) {
				return 0.0;
			}
			return ($a_known && $b_known) ? 1.0 : null;
		}
		if ($op === 'or') {
			if (($a_known && $a != 0) || ($b_known && $b != 0)) {
				return 1.0;
			}
			return ($a_known && $b_known) ? 0.0 : null;
		}

		// = / <> follow the server (zbxeval/execute.c eval_variant_compare:208,
		// variant.c zbx_variant_compare:662): each operand tried as a SUFFIXED
		// number; both numeric -> double compare with epsilon equality;
		// otherwise exact case-sensitive string compare.
		if ($op === '=' || $op === '<>') {
			if ($a === null || $b === null || is_array($a) || is_array($b)) {
				return null;
			}
			$an = $this->toNumber($a);
			$bn = $this->toNumber($b);
			$eq = ($an !== null && $bn !== null)
				? abs($an - $bn) <= self::DBL_EPSILON
				: $this->toStr($a) === $this->toStr($b);
			return (($op === '=') === $eq) ? 1.0 : 0.0;
		}

		// Strings never order-compare or do arithmetic (the server raises
		// "operand is not a numeric value" there).
		if (is_string($a) || is_string($b)) {
			$this->notices[_('text values only work with =, <> and in()')] = true;
			return null;
		}

		// A *_foreach result reaching arithmetic means a missing reducer.
		// CCalcFormulaValidator rejects that at form-save; be defensive so a
		// programmatically-written config can't fatal the render.
		if (!$a_known || !$b_known) {
			return null;
		}
		switch ($op) {
			case '+': return $a + $b;
			case '-': return $a - $b;
			case '*': return $a * $b;
			case '/': return ($b == 0) ? null : $a / $b;
			case '<': return ($a < $b) ? 1.0 : 0.0;
			case '<=': return ($a <= $b) ? 1.0 : 0.0;
			case '>': return ($a > $b) ? 1.0 : 0.0;
			case '>=': return ($a >= $b) ? 1.0 : 0.0;
			case 'and':return ($a != 0 && $b != 0) ? 1.0 : 0.0;
			case 'or': return ($a != 0 || $b != 0) ? 1.0 : 0.0;
		}
		return null;
	}

	private function toNumber($v): ?float {
		if (is_int($v) || is_float($v)) {
			return (float) $v;
		}
		if (is_string($v) && $v !== ''
				&& $this->number_parser->parse($v) == CParser::PARSE_SUCCESS) {
			return (float) $this->number_parser->calcValue();
		}
		return null;
	}

	private function toStr($v): string {
		// Numeric operands stringify for the string-compare fallback; PHP's
		// cast can differ from the server's zbx_print_double rendering at
		// extreme magnitudes.
		return is_string($v) ? $v : (string) $v;
	}

	private function mathFunc(string $fn, array $args, int $t) {
		// in(v, a1, a2, ...) - server semantics (zbxeval/execute.c:2182):
		// every argument is first tried as a suffixed number; if ALL convert,
		// the reference compares to each with epsilon equality; ONE
		// non-numeric argument anywhere flips the WHOLE comparison to exact
		// case-sensitive string matching. Unknown operands propagate.
		if ($fn === 'in') {
			if (count($args) < 2) {
				return null;
			}
			$nums = [];
			foreach ($args as $a) {
				if ($a === null || is_array($a)) {
					return null;
				}
				if ($nums !== null) {
					$x = $this->toNumber($a);
					($x === null) ? $nums = null : $nums[] = $x;
				}
			}
			if ($nums !== null) {
				for ($i = 1, $c = count($nums); $i < $c; $i++) {
					if (abs($nums[0] - $nums[$i]) <= self::DBL_EPSILON) {
						return 1.0;
					}
				}
				return 0.0;
			}
			$ref = $this->toStr($args[0]);
			for ($i = 1, $c = count($args); $i < $c; $i++) {
				if ($this->toStr($args[$i]) === $ref) {
					return 1.0;
				}
			}
			return 0.0;
		}

		// Reducers accept either N scalar args or one array arg (from *_foreach).
		// Null handling matches Zabbix's UNKNOWN semantics:
		// - a null *scalar* arg propagates (min(100, null) -> null; otherwise a
		//   clamp like min(100, ratio) would emit 100 wherever the ratio is
		//   undefined and paint synthetic values between real ones);
		// - nulls *inside a foreach array* are dropped (an item that didn't
		//   report this tick simply doesn't contribute to sum/avg/stddev/...).
		if (in_array($fn, self::MATH_REDUCERS, true)) {
			// count(foreach, "op", "pat") - Zabbix's aggregate count-with-
		// condition: number of elements in the *_foreach result whose
		// value matches the operator/pattern. Only the numeric operators
		// make sense in a graph; like/regexp/iregexp yield null. Handle
		// this before the generic flatten so the operator string isn't
		// coerced to 0.0.
			if ($fn === 'count' && count($args) >= 2) {
				$arr = is_array($args[0]) ? $args[0] : [$args[0]];
				$op = $args[1];
				$pat = $args[2] ?? null;
				// Server parity (zbx_count_var_vector_with_pattern): dispatch
				// per element - string values through the textual matcher,
				// numeric values through the numeric one. The server validates
				// the pattern once against the query's value type; a graph
				// vector can mix types, so each matcher compiles only when an
				// element of its type appears (a pattern invalid for a type
				// that never occurs is legal).
				$mnum = $mstr = false; // false = not compiled yet
				$c = 0;
				foreach ($arr as $v) {
					if ($v === null) continue;
					if (is_string($v)) {
						if ($mstr === false) $mstr = $this->countMatcher($op, $pat, true);
						if ($mstr === null) return null;
						if ($mstr($v)) $c++;
					}
					else {
						if ($mnum === false) $mnum = $this->countMatcher($op, $pat, false);
						if ($mnum === null) return null;
						if ($mnum((float) $v)) $c++;
					}
				}
				return (float) $c;
			}

			$flat = [];
			foreach ($args as $a) {
				if (is_array($a)) {
					foreach ($a as $v) { if ($v !== null) $flat[] = (float) $v; }
				}
				elseif ($a === null) {
					return null;
				}
				else {
					$flat[] = (float) $a;
				}
			}
			$n = count($flat);
			if ($fn === 'count') return (float) $n;
			if ($n === 0) return null;
			switch ($fn) {
				case 'min': return min($flat);
				case 'max': return max($flat);
				case 'sum': return array_sum($flat);
				case 'avg': return array_sum($flat) / $n;
				case 'sumofsquares': {
					$s = 0.0; foreach ($flat as $v) $s += $v * $v; return $s;
				}
			}
			// Central-moment based statistics.
			$mu = array_sum($flat) / $n;
			$m2 = 0.0; $m3 = 0.0; $m4 = 0.0;
			foreach ($flat as $v) { $d = $v - $mu; $m2 += $d*$d; $m3 += $d*$d*$d; $m4 += $d*$d*$d*$d; }
			switch ($fn) {
				case 'varpop': return $m2 / $n;
				case 'stddevpop': return sqrt($m2 / $n);
				case 'varsamp': return ($n > 1) ? $m2 / ($n - 1) : null;
				case 'stddevsamp':return ($n > 1) ? sqrt($m2 / ($n - 1)) : null;
				case 'skewness': {
					$s = sqrt($m2 / $n);
					return ($s > 0) ? ($m3 / $n) / ($s ** 3) : null;
				}
				case 'kurtosis': {
					$v = $m2 / $n;
					// Plain kurtosis m4/m2^2, like the server (zbxeval/calc.c
					// zbx_eval_calc_kurtosis) - a normal distribution reads ~3.
					return ($v > 0) ? ($m4 / $n) / ($v * $v) : null;
				}
				case 'mad': {
					// Median absolute deviation about the median.
					sort($flat, SORT_NUMERIC);
					$med = ($n % 2)
						? $flat[intdiv($n, 2)]
						: ($flat[$n/2 - 1] + $flat[$n/2]) / 2;
					$dev = [];
					foreach ($flat as $v) $dev[] = abs($v - $med);
					sort($dev, SORT_NUMERIC);
					return ($n % 2)
						? $dev[intdiv($n, 2)]
						: ($dev[$n/2 - 1] + $dev[$n/2]) / 2;
				}
			}
		}

		// Date/time - evaluated at the tick's timestamp so they change across
		// the graph (e.g. dayofweek() steps daily). Zabbix formats: date() =
		// YYYYMMDD, time() = HHMMSS as an integer.
		switch ($fn) {
			case 'now': return (float) $t;
			// The server evaluates these in the daemon's local time
			// (zbx_localtime, zbxeval/execute.c); the system timezone stands
			// in - NOT the viewer profile, so every viewer sees one series.
			case 'date':
			case 'time':
			case 'dayofmonth':
			case 'dayofweek': {
				$dt = (new \DateTimeImmutable('@'.$t))->setTimezone(self::systemTz());
				switch ($fn) {
					case 'date': return (float) $dt->format('Ymd');
					case 'time': return (float) $dt->format('His');
					case 'dayofmonth': return (float) $dt->format('j');
					case 'dayofweek': return (float) $dt->format('N'); // 1=Mon..7=Sun
				}
			}
		}

		// Everything else is scalar-in scalar-out; propagate null (and treat a
		// stray string arg as undefined so PHP 8 math builtins don't throw).
		foreach ($args as $a) {
			if ($a === null || is_array($a) || is_string($a)) return null;
		}

		switch ($fn) {
			case 'abs': return abs($args[0]);
			case 'sqrt': return ($args[0] < 0) ? null : sqrt($args[0]);
			case 'cbrt': return ($args[0] < 0) ? -pow(-$args[0], 1/3) : pow($args[0], 1/3);
			case 'ceil': return ceil($args[0]);
			case 'floor': return floor($args[0]);
			case 'exp': return exp($args[0]);
			case 'expm1': return expm1($args[0]);
			case 'log': return ($args[0] <= 0) ? null : log($args[0]);
			case 'log10': return ($args[0] <= 0) ? null : log10($args[0]);
			case 'signum': return (float) ($args[0] <=> 0);
			case 'power': return pow($args[0], $args[1]);
			case 'mod': return ($args[1] == 0) ? null : fmod($args[0], $args[1]);
			case 'round': return round($args[0], (int) $args[1]);
			case 'truncate': {
				$m = pow(10, (int) $args[1]);
				return ($args[0] < 0 ? ceil($args[0] * $m) : floor($args[0] * $m)) / $m;
			}
			case 'atan2': return atan2($args[0], $args[1]);
			case 'bitand': return (float) (((int) $args[0]) & ((int) $args[1]));
			case 'bitor': return (float) (((int) $args[0]) | ((int) $args[1]));
			case 'bitxor': return (float) (((int) $args[0]) ^ ((int) $args[1]));
			case 'bitnot': return (float) (~((int) $args[0]));
			case 'bitlshift': return (float) (((int) $args[0]) << ((int) $args[1]));
			case 'bitrshift': return (float) (((int) $args[0]) >> ((int) $args[1]));
			case 'between': return ($args[0] >= $args[1] && $args[0] <= $args[2]) ? 1.0 : 0.0;
			case 'sin': return sin($args[0]);
			case 'cos': return cos($args[0]);
			case 'tan': return tan($args[0]);
			case 'cot': { $x = tan($args[0]); return ($x == 0) ? null : 1 / $x; }
			case 'asin': return (abs($args[0]) > 1) ? null : asin($args[0]);
			case 'acos': return (abs($args[0]) > 1) ? null : acos($args[0]);
			case 'atan': return atan($args[0]);
			case 'sinh': return sinh($args[0]);
			case 'cosh': return cosh($args[0]);
			case 'tanh': return tanh($args[0]);
			case 'degrees': return rad2deg($args[0]);
			case 'radians': return deg2rad($args[0]);
			case 'e': return M_E;
			case 'pi': return M_PI;
		}

		return null;
	}

	private function histScalar(string $fn, string $qid, ?int $sec, ?int $num, array $extras, int $t) {
		// item_count() is a per-query constant (how many items the query
		// resolved to), independent of history at t.
		if ($fn === 'item_count') {
			return (float) count($this->series[$qid] ?? []);
		}

		// nodata() must answer even when nothing is bound / no bucket <= t.
		if ($fn === 'nodata') {
			if (empty($this->series[$qid])) {
				return 1.0;
			}
			$k = array_key_first($this->series[$qid]);
			return $this->histOne($fn, $this->series[$qid][$k], $sec, $num, $extras, $t);
		}

		if (empty($this->series[$qid])) {
			return null;
		}
		// Scalar hist funcs are meant for a single item; if the query resolved
		// to several, use the first (users wanting multi-item should write the
		// *_foreach form).
		$k = array_key_first($this->series[$qid]);
		return $this->histOne($fn, $this->series[$qid][$k], $sec, $num, $extras, $t);
	}

	private function histForeach(string $fn, string $qid, ?int $sec, ?int $num, array $extras, int $t): array {
		$out = [];
		if (!isset($this->series[$qid])) {
			return $out;
		}
		$base = substr($fn, 0, -8); // strip '_foreach'
		foreach ($this->series[$qid] as &$s) {
			if ($base === 'exists') {
				// Existence is the resolved-item fact, not data presence: the
				// server pushes 1 per matched active item without reading
				// history (expr_eval.c expression_eval_exists) - every bound
				// series counts 1.
				$out[] = 1.0;
				continue;
			}

			if ($base === 'count') {
				// Server parity (expr_eval.c evaluate_count_many): the
				// operator/pattern pair applies per item, and an item with no
				// data in the window contributes 0, never a stale bucket.
				$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null, !empty($s['str']));
				if ($m === null) {
					$out[] = null;
					continue;
				}
				$i = $this->seekLeq($s, $t);
				if ($i < 0) {
					$out[] = 0.0;
					continue;
				}
				if ($sec !== null) {
					$lo = self::bsLeq($s['clocks'], $t - $sec) + 1;
				}
				elseif ($num !== null) {
					$lo = max(0, $i - $num + 1);
				}
				else {
					$lo = $i;
				}
				if ($lo > $i) {
					$out[] = 0.0;
					continue;
				}
				$c = 0;
				$col = !empty($s['str']) ? 'vals' : 'avg';
				for ($k = $lo; $k <= $i; $k++) {
					if ($m($s[$col][$k])) {
						$c++;
					}
				}
				$out[] = (float) $c;
				continue;
			}

			$out[] = $this->histOne($base, $s, $sec, $num, $extras, $t);
		}
		unset($s);

		return $out;
	}

	/**
	 * One hist function on one bound series at tick $t.
	 * $sec is a time-window length in seconds; $num is a #N count; at most one
	 * is set (both null means "the sample at t"). $extras carries the 3rd+
	 * function parameters for the funcs that take them.
	 */
	private function histOne(string $fn, array &$s, ?int $sec, ?int $num, array $extras, int $t) {
		$i = $this->seekLeq($s, $t);

		// nodata(sec) - 1 if no bucket in (t-sec, t]. Answers on empty series.
		if ($fn === 'nodata') {
			if ($i < 0) return 1.0;
			$w = $sec ?? 0;
			return ($s['clocks'][$i] <= $t - $w) ? 1.0 : 0.0;
		}

		if ($i < 0) {
			return null;
		}

		// Interval-bucket mode: for a period-less lookup, "the value at t"
		// means the bucket AT t. A bucket further back is a gap for this
		// operand at this tick - not a value to hold.
		if ($this->strict_tick && $sec === null && $num === null && $s['clocks'][$i] != $t) {
			return null;
		}

		if (!empty($s['str'])) {
			return $this->histOneStr($fn, $s, $sec, $num, $extras, $t, $i);
		}

		if ($fn === 'change') {
			return ($i > 0) ? ($s['avg'][$i] - $s['avg'][$i - 1]) : null;
		}

		// last(#N) / lastclock(#N) - Nth most recent bucket at/under t.
		if ($fn === 'last' || $fn === 'lastclock') {
			$j = $i - max(0, ($num ?? 1) - 1);
			if ($j < 0) return null;
			return ($fn === 'last') ? $s['avg'][$j] : (float) $s['clocks'][$j];
		}

		// Determine the window [lo..i].
		if ($sec !== null) {
			$lo_t = $t - $sec;
			// first index with clock > lo_t
			$lo = self::bsLeq($s['clocks'], $lo_t) + 1;
		}
		elseif ($num !== null) {
			$lo = max(0, $i - $num + 1);
		}
		else {
			$lo = $i;
		}
	
		if ($lo > $i) {
			// Empty window. In interval-bucket mode that means "no data in
			// this window at this tick" - a real gap. In display-grid mode
			// it usually means the user's period is finer than one pixel
			// bucket, so fall back to the point at t rather than blanking.
			if ($this->strict_tick) {
				return null;
			}
			$lo = $i;
		}
	
		$len = $i - $lo + 1;
	
		switch ($fn) {
			case 'min': {
				$v = $s['min'][$lo];
				for ($k = $lo + 1; $k <= $i; $k++) if ($s['min'][$k] < $v) $v = $s['min'][$k];
				return $v;
			}
			case 'max': {
				$v = $s['max'][$lo];
				for ($k = $lo + 1; $k <= $i; $k++) if ($s['max'][$k] > $v) $v = $s['max'][$k];
				return $v;
			}
			case 'avg': {
				$sum = 0.0;
				for ($k = $lo; $k <= $i; $k++) $sum += $s['avg'][$k];
				return $sum / $len;
			}
			case 'sum': {
				// Approximation: sum of bucket averages, not raw sample values.
				$sum = 0.0;
				for ($k = $lo; $k <= $i; $k++) $sum += $s['avg'][$k];
				return $sum;
			}
			case 'count': {
				// Approximation: bucket count, not raw sample count. The
				// optional operator/pattern pair filters the counted values.
				if (($extras[0] ?? null) === null && ($extras[1] ?? null) === null) {
					return (float) $len;
				}
				$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null);
				if ($m === null) return null;
				$c = 0;
				for ($k = $lo; $k <= $i; $k++) {
					if ($m($s['avg'][$k])) $c++;
				}
				return (float) $c;
			}
	
			case 'first':
				return $s['avg'][$lo];
	
			case 'countunique': {
				// Dedupe FIRST, then apply the optional operator/pattern -
				// the server's order (evalfunc.c routes countunique to
				// evaluate_COUNT with COUNT_UNIQUE; sort+uniq precedes the
				// pattern match). Uniqueness is over the window's bucket-avgs,
				// so mixed-value buckets can change the count vs raw samples -
				// pin a Bucket interval at the sample cadence for exact counts.
				$vals = array_unique(array_slice($s['avg'], $lo, $len), SORT_REGULAR);
				if (($extras[0] ?? null) === null && ($extras[1] ?? null) === null) {
					return (float) count($vals);
				}
				$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null);
				if ($m === null) return null;
				$c = 0;
				foreach ($vals as $v) {
					if ($m($v)) $c++;
				}
				return (float) $c;
			}
	
			case 'firstclock':
				return (float) $s['clocks'][$lo];
	
			// Statistical hist funcs: same formulas as the math-reducer form,
			// fed the window's bucket-avgs. (Approximation over buckets, not
			// raw samples - same caveat as avg/sum.)
			case 'stddevpop': case 'stddevsamp': case 'varpop': case 'varsamp':
			case 'sumofsquares': case 'mad': case 'kurtosis': case 'skewness':
				return $this->mathFunc($fn, [array_slice($s['avg'], $lo, $len)], $t);
	
			case 'percentile': {
				// extras[0] = P (0..100). Nearest-rank on the window's
				// bucket-avgs (matches the C server's method).
				$p = (float) ($extras[0] ?? 0);
				if ($p < 0 || $p > 100) return null;
				$vals = array_slice($s['avg'], $lo, $len);
				sort($vals, SORT_NUMERIC);
				$idx = ($p == 0) ? 0 : (int) ceil($p / 100 * $len) - 1;
				return $vals[max(0, min($len - 1, $idx))];
			}
	
			case 'forecast':
			case 'timeleft': {
				// Server semantics (evalfunc.c evaluate_FORECAST:2163 /
				// evaluate_TIMELEFT:2321): time axis normalized to the
				// OLDEST sample with the server's +1ns bias (bucket ns = 0);
				// failed fits and timeleft's "never" (DBL_MAX) draw as gaps
				// with a message instead of the server's sentinel values.
				// Inputs are display buckets, not raw samples.
				$zero = $s['clocks'][$lo];
				$ts = [];
				for ($k = $lo; $k <= $i; $k++) {
					$ts[] = $s['clocks'][$k] - $zero + 1.0e-9;
				}
				$xs = array_slice($s['avg'], $lo, $len);
				$now_n = $t - $zero - 1.0e-9;
	
				$numarg = function ($v): ?float {
					if (is_int($v) || is_float($v)) {
						return (float) $v;
					}
					if (is_string($v) && $v !== ''
							&& $this->number_parser->parse($v) == CParser::PARSE_SUCCESS) {
						return (float) $this->number_parser->calcValue();
					}
					return null;
				};
	
				if ($fn === 'forecast') {
					$time = $numarg($extras[0] ?? null);
					$fitp = CFormulaPrediction::fitCode(strtolower((string) ($extras[1] ?? '')));
					$mode = CFormulaPrediction::modeCode(strtolower((string) ($extras[2] ?? '')));
					if ($time === null || $fitp === null || $mode === null) {
						$this->error = _s('function "%1$s": invalid time, fit or mode parameter', $fn);
						return null;
					}
					$v = CFormulaPrediction::forecast($ts, $xs, $len, $now_n, $time, $fitp[0],
						$fitp[1], $mode
					);
					if ($v === null) {
						$this->notices[_('forecast: the fit failed for some windows - those ticks draw as gaps')] = true;
						return null;
					}
					return $v;
				}
	
				$threshold = $numarg($extras[0] ?? null);
				$fitp = CFormulaPrediction::fitCode(strtolower((string) ($extras[1] ?? '')));
				if ($threshold === null || $fitp === null) {
					$this->error = _s('function "%1$s": invalid threshold or fit parameter', $fn);
					return null;
				}
				if ($threshold <= 0.0 && ($fitp[0] == CFormulaPrediction::FIT_EXPONENTIAL
						|| $fitp[0] == CFormulaPrediction::FIT_POWER)) {
					$this->error = _('timeleft: exponential and power fits are always positive - use a positive threshold');
					return null;
				}
				$v = CFormulaPrediction::timeleft($ts, $xs, $len, $now_n, $threshold, $fitp[0], $fitp[1]);
				if ($v === null) {
					$this->notices[_('timeleft: the fit failed for some windows - those ticks draw as gaps')] = true;
					return null;
				}
				if ($v == PHP_FLOAT_MAX) {
					$this->notices[_('timeleft: the threshold is not reached within the fitted trend - those ticks draw as gaps')] = true;
					return null;
				}
				return $v;
			}
	
			case 'rate': {
				// Server algorithm (zbxexpression/evalfunc.c:2996,
				// evaluate_RATE): delta = newest - oldest, plus every
				// epsilon-guarded strict decrease (counter reset) adding back
				// the pre-reset value; edge gaps below 1.1x the average sample
				// spacing extend the covered interval in full, wider gaps add
				// half a spacing; a counter assumed to start at zero may
				// shrink the leading gap. Inputs are display buckets, not raw
				// samples: a reset inside one bucket can hide, and a dipping
				// average can read as a small false reset.
				if ($len < 2) return null;
				$first = $s['avg'][$lo];
				$delta = $s['avg'][$i] - $first;
				$prev = 0.0;
				for ($k = $lo; $k <= $i; $k++) {
					$v = $s['avg'][$k];
					if (abs($v - $prev) > self::DBL_EPSILON && $v < $prev) {
						$delta += $prev;
					}
					$prev = $v;
				}
				$sampled = (float) ($s['clocks'][$i] - $s['clocks'][$lo]);
				if ($sampled <= 0) return null;
				$range = ($sec !== null) ? (float) $sec : $sampled;
				$avg_dur = $sampled / ($len - 1);
				$gap_start = $s['clocks'][$lo] - ($t - $range);
				$gap_end = (float) ($t - $s['clocks'][$i]);
				if ($delta > 0 && $first >= 0) {
					$zero = $sampled * ($first / $delta);
					if ($zero < $gap_start) {
						$gap_start = $zero;
					}
				}
				$threshold = $avg_dur * 1.1;
				$interval = $sampled
					+ ($gap_start < $threshold ? $gap_start : $avg_dur / 2)
					+ ($gap_end < $threshold ? $gap_end : $avg_dur / 2);
				return ($delta * ($interval / $sampled)) / $range;
			}
	
			case 'changecount': {
				// extras[0] = mode: "all" (default), "inc", "dec". Float
				// pairs count as a change only past the epsilon margin
				// (CHANGECOUNT_DBL, evalfunc.c:3148).
				$mode = strtolower((string) ($extras[0] ?? 'all'));
				$c = 0;
				for ($k = $lo + 1; $k <= $i; $k++) {
					$d = $s['avg'][$k] - $s['avg'][$k - 1];
					if ($mode === 'inc' && $d > self::DBL_EPSILON) $c++;
					elseif ($mode === 'dec' && $d < -self::DBL_EPSILON) $c++;
					elseif ($mode !== 'inc' && $mode !== 'dec' && abs($d) > self::DBL_EPSILON) $c++;
				}
				return (float) $c;
			}
	
			case 'monoinc':
			case 'monodec': {
				// extras[0] = mode: "weak" (default), "strict". Mirrors the
				// server's float arm (CHECK_MONOTONICITY dbl, evalfunc.c:2820):
				// weak fails only past the epsilon margin, and strict's >=
				// margin means exactly-equal floats still PASS on floats
				// strict degenerates toward weak by the server's own design.
				$strict = strtolower((string) ($extras[0] ?? 'weak')) === 'strict';
				for ($k = $lo + 1; $k <= $i; $k++) {
					$d = $s['avg'][$k] - $s['avg'][$k - 1];
					$fail = ($fn === 'monoinc')
						? ($strict ? $d <= -self::DBL_EPSILON : $d < -self::DBL_EPSILON)
						: ($strict ? $d >= self::DBL_EPSILON : $d > self::DBL_EPSILON);
					if ($fail) return 0.0;
				}
				return 1.0;
			}
	
			case 'find': {
				// extras[0] = operator, extras[1] = pattern; 1 if any value in
				// the window matches, else 0.
				$m = $this->countMatcher($extras[0] ?? null, $extras[1] ?? null);
				if ($m === null) return null;
				for ($k = $lo; $k <= $i; $k++) {
					if ($m($s['avg'][$k])) return 1.0;
				}
				return 0.0;
			}
		}
	
		return null;
	}
	
	/**
	 * baseline*() at tick $t - server semantics (evalfunc.c evaluate_BASELINE
	 * + zbxtrends/baseline.c): per-season value = trends average of the data
	 * period, seasons stepped back calendar-aware from t; baselinewma skips
	 * the current period and weights newer seasons heavier (weight =
	 * seasons - index); baselinedev = |current - seasonal mean| / population
	 * stddev (0 when the deviation is below epsilon), needing at least two
	 * periods with data. Missing seasons are holes; only a missing CURRENT
	 * period is an error (so effectively baselinedev-only - baselinewma never
	 * reads it).
	 */
	private function baselineOne(string $fn, string $qid, int $period, string $shift, string $unit, int $seasons,
			int $t): ?float {
		if (empty($this->trends[$qid])) {
			$this->notices[_s('%1$s: not enough trend data', $fn)] = true;
			return null;
		}
		$k = array_key_first($this->trends[$qid]);
		$s = &$this->trends[$qid][$k];
	
		$skip = ($fn === 'baselinewma') ? 1 : 0;
		$values = [];
		$index = [];
	
		// The server fetches seasons+1 periods (the extra one absorbs the
		// skip) - baseline.c:244.
		for ($i = 0; $i <= $seasons; $i++) {
			$now_i = ($i == 0) ? $t : self::calendarSub($t, $i, $unit);
			$end = $this->resolveShiftSystemTz($shift, $now_i);
			if ($end === null) {
				return null;
			}
			$start = $end - $period;
	
			if ($i < $skip) {
				continue;
			}
	
			// Trends average over [start, end): sum(avg*count)/sum(count).
			$lo = self::bsLeq($s['clocks'], $start - 1) + 1;
			$hi = self::bsLeq($s['clocks'], $end - 1);
			$sum = 0.0;
			$cnt = 0.0;
			for ($j = $lo; $j <= $hi; $j++) {
				$sum += $s['avg'][$j] * $s['cnt'][$j];
				$cnt += $s['cnt'][$j];
			}
	
			if ($cnt == 0.0) {
				if ($i == 0) {
					$this->notices[_s('%1$s: the current period has no trend data', $fn)] = true;
					return null;
				}
				continue; // a season without data is a hole, not an error
			}
	
			$values[] = $sum / $cnt;
			$index[] = $i - $skip;
		}
	
		if ($fn === 'baselinewma') {
			if (!$values) {
				$this->notices[_('baselinewma: not enough trend data')] = true;
				return null;
			}
			$sum = 0.0;
			$weights = 0;
			foreach ($values as $j => $v) {
				$weight = $seasons - $index[$j];
				$sum += $v * $weight;
				$weights += $weight;
			}
			return $sum / $weights;
		}
	
		if (count($values) <= 1) {
			$this->notices[_('baselinedev: not enough trend data')] = true;
			return null;
		}
		$n = count($values);
		$avg = array_sum($values) / $n;
		$m2 = 0.0;
		foreach ($values as $v) {
			$d = $v - $avg;
			$m2 += $d * $d;
		}
		$dev = sqrt($m2 / $n);
	
		return ($dev >= self::DBL_EPSILON) ? abs($values[0] - $avg) / $dev : 0.0;
	}
	
	/**
	 * Calendar-aware season stepping. Boundaries follow the server daemon's
	 * local time; the frontend's configured system timezone (php.ini
	 * date.timezone) stands in for it, UTC when unset - deliberately NOT the
	 * viewer profile timezone, so every viewer sees the same values.
	 */
	private static function calendarSub(int $t, int $i, string $unit): int {
		static $tz = null;
		if ($tz === null) {
			$tz = new \DateTimeZone(ini_get('date.timezone') ?: 'UTC');
		}
		$map = ['h' => 'hours', 'd' => 'days', 'w' => 'weeks', 'M' => 'months', 'y' => 'years'];

		return (new \DateTimeImmutable('@'.$t))->setTimezone($tz)
			->modify('-'.$i.' '.$map[$unit])
			->getTimestamp();
	}

	/**
	 * trend*() at tick $t: resolve time_shift with now = $t (start-of-unit
	 * semantics for /d, /h, ...), take [end - period, end) and aggregate the
	 * hourly trend rows in that range.
	 *
	 * Zabbix semantics: e.g. trendavg(/h/k, 1h:now/h) at 15:23 -> end = 15:00,
	 * start = 14:00, i.e. "the previous full hour". At each graph tick "now"
	 * is the tick, so the value steps as the tick crosses hour/day boundaries.
	 */
	private function trendOne(string $fn, string $qid, int $period, string $shift, int $t): ?float {
		if (empty($this->trends[$qid])) {
			return ($fn === 'trendcount') ? 0.0 : null;
		}
		$k = array_key_first($this->trends[$qid]);
		$s = &$this->trends[$qid][$k];

		$end = $this->resolveShift($shift, $t);
		if ($end === null) return null;
		$start = $end - $period;

		// Rows with clock in [start, end). end is monotone in t (shift is a
		// fixed transform of t), so the seek cursor still applies.
		$hi = $this->seekLeq($s, $end - 1);
		if ($hi < 0) {
			return ($fn === 'trendcount') ? 0.0 : null;
		}
		$lo = self::bsLeq($s['clocks'], $start - 1) + 1;
		if ($lo > $hi) {
			return ($fn === 'trendcount') ? 0.0 : null;
		}

		switch ($fn) {
			case 'trendmin': {
				$v = $s['min'][$lo];
				for ($i = $lo + 1; $i <= $hi; $i++) if ($s['min'][$i] < $v) $v = $s['min'][$i];
				return $v;
			}
			case 'trendmax': {
				$v = $s['max'][$lo];
				for ($i = $lo + 1; $i <= $hi; $i++) if ($s['max'][$i] > $v) $v = $s['max'][$i];
				return $v;
			}
			case 'trendcount': {
				$c = 0.0;
				for ($i = $lo; $i <= $hi; $i++) $c += $s['cnt'][$i];
				return $c;
			}
			case 'trendsum': {
				$sum = 0.0;
				for ($i = $lo; $i <= $hi; $i++) $sum += $s['avg'][$i] * $s['cnt'][$i];
				return $sum;
			}
			case 'trendavg': {
				$sum = 0.0; $c = 0.0;
				for ($i = $lo; $i <= $hi; $i++) { $sum += $s['avg'][$i] * $s['cnt'][$i]; $c += $s['cnt'][$i]; }
				return ($c > 0) ? $sum / $c : null;
			}
		}
		return null;
	}

	/**
	 * Index of the last bucket clock <= $t for series $s. Uses a per-series
	 * linear cursor: evaluate() is called with non-decreasing $t, so from one
	 * tick to the next the answer only moves forward - amortized O(1). Falls
	 * back to a fresh binary search if $t goes backwards (out-of-order tests).
	 */
	private function seekLeq(array &$s, int $t): int {
		$clocks = $s['clocks'];
		$n = count($clocks);
		if ($n === 0) {
			return -1;
		}

		if ($t >= $s['cur_t']) {
			$i = $s['cur_i'];
			// Advance while the next bucket is still <= t.
			while ($i + 1 < $n && $clocks[$i + 1] <= $t) {
				$i++;
			}
			$s['cur_i'] = $i;
			$s['cur_t'] = $t;
			return $i;
		}

		// t went backwards - reset via binary search.
		$i = self::bsLeq($clocks, $t);
		$s['cur_i'] = $i;
		$s['cur_t'] = $t;
		return $i;
	}

	/**
	 * Index of the last element of $sorted that is <= $t, or -1 if none.
	 */
	private static function bsLeq(array $sorted, int $t): int {
		$lo = 0;
		$hi = count($sorted) - 1;
		$ans = -1;
		while ($lo <= $hi) {
			$mid = ($lo + $hi) >> 1;
			if ($sorted[$mid] <= $t) { $ans = $mid; $lo = $mid + 1; }
			else { $hi = $mid - 1; }
		}
		return $ans;
	}
}
