<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

/**
 * PHP port of the server's forecast/timeleft math
 * (src/libs/zbxalgo/prediction.c): least-squares regression per fit type,
 * the polynomial helpers (value, antiderivative, derivative, Durand-Kerner
 * roots, min/max, threshold crossing) and the forecast()/timeleft()
 * evaluation semantics. Ported function-for-function so results are
 * comparable to the server's; failures return null where the server yields
 * its math-error sentinel (the graph draws a gap and reports a message
 * instead of plotting the sentinel value).
 */
class CFormulaPrediction {

	// prediction.c:19
	private const MATH_EPSILON = 1e-6;

	public const FIT_LINEAR = 0;
	public const FIT_POLYNOMIAL = 1;
	public const FIT_EXPONENTIAL = 2;
	public const FIT_LOGARITHMIC = 3;
	public const FIT_POWER = 4;

	public const MODE_VALUE = 0;
	public const MODE_MAX = 1;
	public const MODE_MIN = 2;
	public const MODE_DELTA = 3;
	public const MODE_AVG = 4;

	/**
	 * zbx_fit_code (prediction.c:851): empty/linear, polynomialN (1..6),
	 * exponential, logarithmic, power. Returns [fit, k] or null.
	 */
	public static function fitCode(string $fit_str): ?array {
		if ($fit_str === '' || $fit_str === 'linear') {
			return [self::FIT_LINEAR, 0];
		}
		if (strncmp($fit_str, 'polynomial', 10) == 0) {
			$k = substr($fit_str, 10);
			if (!ctype_digit($k) || (int) $k < 1 || (int) $k > 6) {
				return null;
			}
			return [self::FIT_POLYNOMIAL, (int) $k];
		}
		$map = ['exponential' => self::FIT_EXPONENTIAL, 'logarithmic' => self::FIT_LOGARITHMIC,
			'power' => self::FIT_POWER
		];
		return array_key_exists($fit_str, $map) ? [$map[$fit_str], 0] : null;
	}

	/**
	 * zbx_mode_code (prediction.c:892).
	 */
	public static function modeCode(string $mode_str): ?int {
		$map = ['' => self::MODE_VALUE, 'value' => self::MODE_VALUE, 'max' => self::MODE_MAX,
			'min' => self::MODE_MIN, 'delta' => self::MODE_DELTA, 'avg' => self::MODE_AVG
		];
		return $map[$mode_str] ?? null;
	}

	/**
	 * zbx_forecast (prediction.c:969). Returns the forecast value, clamped
	 * to +/-PHP_FLOAT_MAX like the server; null = the server's math-error
	 * sentinel (draw a gap).
	 */
	public static function forecast(array $t, array $x, int $n, float $now, float $time, int $fit, int $k,
			int $mode): ?float {
		if ($n == 1) {
			return ($mode == self::MODE_DELTA) ? 0.0 : $x[0];
		}

		if ($fit == self::FIT_POLYNOMIAL && $n <= $k) {
			return null;
		}

		if (($coeffs = self::regression($t, $x, $n, $fit, $k)) === null) {
			return null;
		}

		$result = null;

		if ($mode == self::MODE_VALUE) {
			$result = self::calculateValue($now + $time, $coeffs, $fit);
		}
		elseif ($time == 0.0) {
			$result = ($mode == self::MODE_DELTA) ? 0.0 : self::calculateValue($now, $coeffs, $fit);
		}
		elseif ($fit != self::FIT_POLYNOMIAL) {
			// Monotone fits: extrema sit at the window ends.
			$left = self::calculateValue($now, $coeffs, $fit);
			$right = self::calculateValue($now + $time, $coeffs, $fit);
			if ($left === null || $right === null) {
				return null;
			}
			switch ($mode) {
				case self::MODE_MAX:
					$result = max($left, $right);
					break;
				case self::MODE_MIN:
					$result = min($left, $right);
					break;
				case self::MODE_DELTA:
					$result = abs($left - $right);
					break;
				case self::MODE_AVG:
					if ($fit == self::FIT_LINEAR) {
						$result = 0.5 * ($left + $right);
					}
					elseif ($fit == self::FIT_EXPONENTIAL) {
						$result = fdiv(fdiv($right - $left, $time), $coeffs[1]);
					}
					elseif ($fit == self::FIT_LOGARITHMIC) {
						$result = $right + $coeffs[1] * (log(1.0 + $time / $now) * $now / $time - 1.0);
					}
					elseif ($fit == self::FIT_POWER) {
						if ($coeffs[1] != -1.0) {
							$result = fdiv(fdiv($right * ($now + $time) - $left * $now, $time), $coeffs[1] + 1.0);
						}
						else {
							$result = exp($coeffs[0]) * log(1.0 + $time / $now) / $time;
						}
					}
					break;
			}
		}
		else {
			if ($mode == self::MODE_AVG) {
				$result = (self::polynomialAntiderivative($now + $time, $coeffs)
					- self::polynomialAntiderivative($now, $coeffs)) / $time;
			}
			else {
				$result = self::polynomialMinmax($now, $time, $mode, $coeffs);
			}
		}

		if ($result === null || is_nan($result)) {
			return null;
		}
		if ($result > PHP_FLOAT_MAX) {
			return PHP_FLOAT_MAX;
		}
		if ($result < -PHP_FLOAT_MAX) {
			return -PHP_FLOAT_MAX;
		}
		return $result;
	}

	/**
	 * zbx_timeleft (prediction.c:1134). Returns seconds until the threshold;
	 * PHP_FLOAT_MAX = "never reached" (the server's DBL_MAX); null = math
	 * error. n == 1 compares exactly, not with epsilon (prediction.c:1141).
	 */
	public static function timeleft(array $t, array $x, int $n, float $now, float $threshold, int $fit,
			int $k): ?float {
		if ($n == 1) {
			return ($x[0] == $threshold) ? 0.0 : PHP_FLOAT_MAX;
		}

		if (($coeffs = self::regression($t, $x, $n, $fit, $k)) === null) {
			return null;
		}
		if (($current = self::calculateValue($now, $coeffs, $fit)) === null) {
			return null;
		}
		if ($current == $threshold) {
			return 0.0;
		}

		// fdiv: a zero slope yields +/-INF like the C division, which the
		// range clamp below turns into "never" - PHP's / would fatal instead.
		switch ($fit) {
			case self::FIT_LINEAR:
				$result = fdiv($threshold - $coeffs[0], $coeffs[1]) - $now;
				break;
			case self::FIT_POLYNOMIAL:
				$result = self::polynomialTimeleft($now, $threshold, $coeffs);
				if ($result === null) {
					return null;
				}
				break;
			case self::FIT_EXPONENTIAL:
				$result = fdiv(log($threshold) - $coeffs[0], $coeffs[1]) - $now;
				break;
			case self::FIT_LOGARITHMIC:
				$result = exp(fdiv($threshold - $coeffs[0], $coeffs[1])) - $now;
				break;
			case self::FIT_POWER:
				$result = exp(fdiv(log($threshold) - $coeffs[0], $coeffs[1])) - $now;
				break;
			default:
				return null;
		}

		if (is_nan($result)) {
			return null;
		}
		return ($result < 0.0 || $result > PHP_FLOAT_MAX) ? PHP_FLOAT_MAX : $result;
	}

	/**
	 * zbx_regression (prediction.c:405): least squares on fit-transformed
	 * data. Coefficients as a flat array [c0, c1, ...]. null on failure
	 * (singular matrix, non-positive values for exponential/power fits).
	 */
	private static function regression(array $t, array $x, int $n, int $fit, int $k): ?array {
		// zbx_fill_independent (prediction.c:354).
		$ind = [];
		if ($fit == self::FIT_LINEAR || $fit == self::FIT_EXPONENTIAL) {
			for ($i = 0; $i < $n; $i++) {
				$ind[] = [1.0, $t[$i]];
			}
		}
		elseif ($fit == self::FIT_LOGARITHMIC || $fit == self::FIT_POWER) {
			for ($i = 0; $i < $n; $i++) {
				$ind[] = [1.0, log($t[$i])];
			}
		}
		else { // polynomial
			if ($k > $n - 1) {
				$k = $n - 1;
			}
			for ($i = 0; $i < $n; $i++) {
				$row = [];
				$el = 1.0;
				for ($j = 0; $j < $k; $j++) {
					$row[] = $el;
					$el *= $t[$i];
				}
				$row[] = $el;
				$ind[] = $row;
			}
		}

		// zbx_fill_dependent (prediction.c:324).
		$dep = [];
		if ($fit == self::FIT_EXPONENTIAL || $fit == self::FIT_POWER) {
			for ($i = 0; $i < $n; $i++) {
				if ($x[$i] <= 0.0) {
					return null;
				}
				$dep[] = [log($x[$i])];
			}
		}
		else {
			for ($i = 0; $i < $n; $i++) {
				$dep[] = [$x[$i]];
			}
		}

		// zbx_least_squares (prediction.c:286).
		$ind_t = self::transpose($ind);
		$inv = self::inverse(self::mult($ind_t, $ind));
		if ($inv === null) {
			return null;
		}
		$coeffs = self::mult($inv, self::mult($ind_t, $dep));

		return array_column($coeffs, 0);
	}

	/**
	 * zbx_calculate_value (prediction.c:826).
	 */
	public static function calculateValue(float $t, array $coeffs, int $fit): ?float {
		switch ($fit) {
			case self::FIT_LINEAR:
				return $coeffs[0] + $coeffs[1] * $t;
			case self::FIT_POLYNOMIAL:
				return self::polynomialValue($t, $coeffs);
			case self::FIT_EXPONENTIAL:
				return exp($coeffs[0] + $coeffs[1] * $t);
			case self::FIT_LOGARITHMIC:
				return $coeffs[0] + $coeffs[1] * log($t);
			case self::FIT_POWER:
				return exp($coeffs[0] + $coeffs[1] * log($t));
		}
		return null;
	}

	private static function polynomialValue(float $t, array $coeffs): float {
		$pow = 1.0;
		$res = 0.0;
		foreach ($coeffs as $c) {
			$res += $c * $pow;
			$pow *= $t;
		}
		return $res;
	}

	private static function polynomialAntiderivative(float $t, array $coeffs): float {
		$pow = $t;
		$res = 0.0;
		foreach ($coeffs as $i => $c) {
			$res += $c * $pow / ($i + 1);
			$pow *= $t;
		}
		return $res;
	}

	// zbx_derive_polynomial (prediction.c:449).
	private static function derivePolynomial(array $coeffs): array {
		$d = [];
		$n = count($coeffs);
		for ($i = 1; $i < $n; $i++) {
			$d[] = $coeffs[$i] * $i;
		}
		return $d ?: [0.0];
	}

	/**
	 * zbx_polynomial_roots (prediction.c:471): closed forms for degree 1-2,
	 * Durand-Kerner iteration above. Returns rows of [re, im] or null when
	 * the iteration does not converge (ill-defined).
	 */
	private static function polynomialRoots(array $coeffs): ?array {
		$degree = count($coeffs) - 1;
		$hi = $coeffs[$degree];

		while ($hi == 0.0 && $degree > 0) {
			$hi = $coeffs[--$degree];
		}

		if ($degree == 0) {
			return ($hi == 0.0) ? null : [];
		}

		if ($degree == 1) {
			return [[-$coeffs[0] / $coeffs[1], 0.0]];
		}

		if ($degree == 2) {
			$disc = $coeffs[1] * $coeffs[1] - 4 * $coeffs[2] * $coeffs[0];
			if ($disc > 0.0) {
				$tmp = ($coeffs[1] > 0) ? -$coeffs[1] - sqrt($disc) : -$coeffs[1] + sqrt($disc);
				return [[0.5 * $tmp / $coeffs[2], 0.0], [2.0 * $coeffs[0] / $tmp, 0.0]];
			}
			$re = -0.5 * $coeffs[1] / $coeffs[2];
			$im = 0.5 * sqrt(-$disc) / $coeffs[2];
			// The server divides only the first conjugate's imaginary part by
			// the leading coefficient (prediction.c:540, chained assignment);
			// both ports are equivalent because no consumer reads the
			// imaginary part - roots are residual-validated on the real axis.
			return [[$re, -$im], [$re, $im]];
		}
	
		$roots = array_fill(0, $degree, [0.0, 0.0]);
		$first_nonzero = 0;
		while ($coeffs[$first_nonzero] == 0.0) {
			$first_nonzero++;
		}
	
		$upper = $lower = 1.0;
		for ($i = $first_nonzero; $i < $degree; $i++) {
			$upper = max($upper, abs($coeffs[$i] / $hi));
			$lower = max($lower, abs($coeffs[$i + 1] / $coeffs[$first_nonzero]));
		}
		$radius = 1.0 / $lower;
	
		$iteration = 0;
		$roots_ok = false;
		$root_init = false;
		while (++$iteration <= 200 && !$roots_ok) {
			if (!$root_init) {
				if ($radius <= $upper) {
					$m = $degree - $first_nonzero;
					for ($i = 0; $i < $m; $i++) {
						$roots[$i] = [$radius * cos(2.0 * M_PI * ($i + 0.25) / $m),
							$radius * sin(2.0 * M_PI * ($i + 0.25) / $m)
						];
					}
					$radius *= 2.0;
				}
				else {
					$root_init = true;
				}
			}
	
			$roots_ok = true;
			$max_update = 0.0;
			$updates = array_fill(0, $degree, [0.0, 0.0]);
	
			for ($i = $first_nonzero; $i < $degree; $i++) {
				[$zr, $zi] = $roots[$i];
	
				$dr = $hi;
				$di = 0.0;
				for ($j = $first_nonzero; $j < $degree; $j++) {
					if ($j == $i) {
						continue;
					}
					$mr = $zr - $roots[$j][0];
					$mi = $zi - $roots[$j][1];
					[$dr, $di] = [$dr * $mr - $di * $mi, $dr * $mi + $di * $mr];
				}
	
				$pr = $coeffs[$first_nonzero];
				$pi = 0.0;
				$zpr = 1.0;
				$zpi = 0.0;
				for ($j = $first_nonzero + 1; $j <= $degree; $j++) {
					[$zpr, $zpi] = [$zpr * $zr - $zpi * $zi, $zpr * $zi + $zpi * $zr];
					$pr += $zpr * $coeffs[$j];
					$pi += $zpi * $coeffs[$j];
				}
	
				$roots_ok = $roots_ok && (self::MATH_EPSILON > abs($pr) + abs($pi));
	
				$den = $dr * $dr + $di * $di;
				if ($den != 0.0) {
					$updates[$i] = [($pr * $dr + $pi * $di) / $den, ($pi * $dr - $pr * $di) / $den];
				}
	
				$max_update = max($max_update,
					$updates[$i][0] * $updates[$i][0] + $updates[$i][1] * $updates[$i][1]
				);
			}
	
			if ($max_update > $radius * $radius && !$root_init) {
				continue;
			}
			$root_init = true;
	
			for ($i = $first_nonzero; $i < $degree; $i++) {
				$roots[$i][0] -= $updates[$i][0];
				$roots[$i][1] -= $updates[$i][1];
			}
		}
	
		return $roots_ok ? $roots : null;
	}
	
	// zbx_polynomial_minmax (prediction.c:701).
	private static function polynomialMinmax(float $now, float $time, int $mode, array $coeffs): ?float {
		$roots = self::polynomialRoots(self::derivePolynomial($coeffs));
		if ($roots === null) {
			return null;
		}
	
		$min = self::polynomialValue($now, $coeffs);
		$tmp = self::polynomialValue($now + $time, $coeffs);
		$max = max($min, $tmp);
		$min = min($min, $tmp);
	
		foreach ($roots as $r) {
			$t = $r[0]; // imaginary parts deliberately ignored, like the server
			if ($t < $now || $t > $now + $time) {
				continue;
			}
			$v = self::polynomialValue($t, $coeffs);
			$min = min($min, $v);
			$max = max($max, $v);
		}
	
		switch ($mode) {
			case self::MODE_MAX: return $max;
			case self::MODE_MIN: return $min;
			case self::MODE_DELTA: return $max - $min;
		}
		return null;
	}
	
	// zbx_polynomial_timeleft (prediction.c:769).
	private static function polynomialTimeleft(float $now, float $threshold, array $coeffs): ?float {
		$shifted = $coeffs;
		$shifted[0] -= $threshold;
	
		$roots = self::polynomialRoots($shifted);
		if ($roots === null) {
			return null;
		}
	
		$result = null;
		foreach ($roots as $r) {
			$t = $r[0];
			if ($t > $now && self::MATH_EPSILON > abs(self::polynomialValue($t, $shifted))
					&& ($result === null || $t < $result)) {
				$result = $t;
			}
		}
	
		return ($result === null) ? PHP_FLOAT_MAX : $result - $now;
	}
	
	private static function transpose(array $m): array {
		$r = [];
		foreach ($m as $i => $row) {
			foreach ($row as $j => $v) {
				$r[$j][$i] = $v;
			}
		}
		return $r;
	}
	
	private static function mult(array $a, array $b): array {
		$r = [];
		$cols = count($b[0]);
		$inner = count($b);
		foreach ($a as $i => $row) {
			for ($j = 0; $j < $cols; $j++) {
				$sum = 0.0;
				for ($k = 0; $k < $inner; $k++) {
					$sum += $row[$k] * $b[$k][$j];
				}
				$r[$i][$j] = $sum;
			}
		}
		return $r;
	}
	
	// zbx_inverse_matrix (prediction.c:138): Gauss-Jordan, partial pivoting.
	private static function inverse(array $m): ?array {
		$n = count($m);
	
		if ($n == 1) {
			return ($m[0][0] == 0.0) ? null : [[1.0 / $m[0][0]]];
		}
		if ($n == 2) {
			$det = $m[0][0] * $m[1][1] - $m[0][1] * $m[1][0];
			if ($det == 0.0) {
				return null;
			}
			return [[$m[1][1] / $det, -$m[0][1] / $det], [-$m[1][0] / $det, $m[0][0] / $det]];
		}
	
		$r = [];
		for ($i = 0; $i < $n; $i++) {
			$r[$i] = array_fill(0, $n, 0.0);
			$r[$i][$i] = 1.0;
		}
		$l = $m;
	
		for ($i = 0; $i < $n; $i++) {
			$k = $i;
			$pivot = $l[$i][$i];
			for ($j = $i; $j < $n; $j++) {
				if (abs($l[$j][$i]) > abs($pivot)) {
					$k = $j;
					$pivot = $l[$j][$i];
				}
			}
			if ($pivot == 0.0) {
				return null;
			}
			if ($k != $i) {
				[$l[$i], $l[$k]] = [$l[$k], $l[$i]];
				[$r[$i], $r[$k]] = [$r[$k], $r[$i]];
			}
			for ($j = $i + 1; $j < $n; $j++) {
				if (($factor = -$l[$j][$i] / $l[$i][$i]) != 0.0) {
					for ($c = 0; $c < $n; $c++) {
						$l[$j][$c] += $factor * $l[$i][$c];
						$r[$j][$c] += $factor * $r[$i][$c];
					}
				}
			}
		}
	
		for ($i = $n - 1; $i > 0; $i--) {
			for ($j = 0; $j < $i; $j++) {
				if (($factor = -$l[$j][$i] / $l[$i][$i]) != 0.0) {
					for ($c = 0; $c < $n; $c++) {
						$l[$j][$c] += $factor * $l[$i][$c];
						$r[$j][$c] += $factor * $r[$i][$c];
					}
				}
			}
		}
	
		for ($i = 0; $i < $n; $i++) {
			for ($c = 0; $c < $n; $c++) {
				$r[$i][$c] /= $l[$i][$i];
			}
		}
	
		return $r;
	}
}
