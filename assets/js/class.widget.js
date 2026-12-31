/*
 * Interactive-legend + client-side re-render extension.
 *
 * The server still draws frame 0 with CsvGraph. This class additionally
 * receives the raw metric points (svg_options.data.client_render) and uses D3
 * (already loaded on every dashboard page) to rescale the y axis and regenerate
 * path/polygon geometry locally on legend interaction and container resize, so
 * hiding/isolating a series or resizing the widget is instantaneous instead of
 * a database round-trip. Server round-trips remain for the initial render,
 * periodic refresh, time-range change, and the aggregation switcher.
 *
 * Stacked series (line/staircase area and stacked bars) are re-stacked over the
 * visible subset, including zero-crossing fragment interpolation. y-axis tick
 * labels use a JS approximation of PHP convertUnits(); formatting can differ
 * slightly from the server-drawn first frame.
 */

class CWidgetSvgGraphRME extends CWidget {

	static DATASET_TYPE_SINGLE_ITEM = 0;
	static AGGREGATE_GROUPING_EACH_ITEM = 0;
	static AGGREGATE_GROUPING_DATASET = 1;

	static SVG_NS = 'http://www.w3.org/2000/svg';
	
	#seconds_per_day = 86400;
	#seconds_per_hour = 3600;
	#seconds_per_min = 60;

	#Multiplier = new Map([
		['Y', 1000**8], ['Z', 1000**7], ['E', 1000**6], ['P', 1000**5],
		['T', 1000**4], ['G', 1000**3], ['M', 1000**2], ['K', 1000], ['B', 1]
	]);

	#BMultiplier = new Map([
		['Y', 1024**8], ['Z', 1024**7], ['E', 1024**6], ['P', 1024**5],
		['T', 1024**4], ['G', 1024**3], ['M', 1024**2], ['K', 1024], ['B', 1]
	]);

	#sMultiplier = new Map([
		['y', 86400 * 365], ['M', 86400 * 30], ['d', 86400],
		['h', 3600], ['m', 60], ['s', 1], ['ms', 0.001], ['µs', 1e-6], ['ns', 1e-9]
	]);

	// Precomputed once (immutable): #sMultiplier without the sub-second
	// suffixes, used per point in _formatSeconds() so it is not
	// re-spread/filtered on every call.
	#sLevels = [...this.#sMultiplier].filter(([, mul]) => mul >= 1);

	// Duration tick ladder for 's'/'uptime' y-axes. d3.scaleLinear().nice() is
	// decimal-only (would give 4000/8000 -> "1h 6m"/"2h 13m"); scaleTime().nice()
	// is for Date-typed domains, not durations. Every entry is a whole
	// s/m/h/d/M/y so a tick on it formats as a single part.
	#sTickSteps = [
		1, 2, 5, 10, 15, 30,
		60, 120, 300, 600, 900, 1800,
		3600, 2 * 3600, 3 * 3600, 6 * 3600, 12 * 3600,
		86400, 2 * 86400, 7 * 86400, 14 * 86400,
		30 * 86400, 60 * 86400, 90 * 86400, 180 * 86400, 365 * 86400
	];

	// Calendar bases for the 's' interval ladder (items.inc.php:1047
	// getUnitsSPowerData), highest power first, and the per-power multiplier
	// sets (graphs.inc.php:659 yieldGraphScaleIntervalForSUnits).
	#sScaleBases = [[5, 31536000], [4, 2592000], [3, 86400], [2, 3600], [1, 60], [0, 1], [-1, 0.001]];
	#sScaleMultipliers = new Map([
		[0, [1, 2, 5, 10, 15, 20, 30]],
		[1, [1, 2, 5, 10, 15, 20, 30]],
		[2, [1, 2, 3, 4, 6, 12]],
		[3, [1, 2, 5, 10, 15]],
		[4, [1, 2, 3, 4, 6]]
	]);

	// Ascending candidate intervals >= raw. Port of the server's
	// yieldGraphScaleInterval / yieldGraphScaleIntervalForSUnits
	// (graphs.inc.php:612 / :659): rounds the step UP only (d3.tickStep
	// rounds to nearest, which diverges). mode: 's' | 'binary' | 'decimal'.
	//  - 's' steps on the calendar ladder (20s, 15m, 4h, 5d, ... per the
	//    multiplier sets), years and sub-ms on the decimal ladder.
	//  - binary (B/Bps, items.inc.php:1103) steps in powers of 2 once the
	//    interval reaches the unit base (1024^power); below the base it uses
	//    the base-scaled decimal ladder, exactly like the server.
	//  - decimal steps 1-2-5 (the 1000^power base cancels out of the set).
	// maxAbs = max(|lo|, |hi|) of the domain - selects the unit power.
	_linearIntervalCandidates(raw, mode, maxAbs) {
		const out = [];
		const push = c => {
			c = this._truncFloat(c);
			if (c >= raw && (out.length === 0 || c > out[out.length - 1])) out.push(c);
		};

		if (mode === 's') {
			const sPower = v => { for (const [p, b] of this.#sScaleBases) { if (v >= b) return p; } return -1; };
			const sBase = p => this.#sScaleBases.find(([q]) => q === p)[1];
			const scale_power = sPower(maxAbs);
			let interval = raw;
			for (let guard = 0; out.length < 8 && guard < 40; guard++) {
				const use_power = scale_power === 5 ? 5 : sPower(interval);
				if (this.#sScaleMultipliers.has(use_power)) {
					const base = sBase(use_power);
					for (const m of this.#sScaleMultipliers.get(use_power)) {
						if (base * m >= interval) push(base * m);
					}
					interval = sBase(use_power + 1);
					continue;
				}
				const base = sBase(use_power);
				let e = Math.floor(Math.log10(interval / base));
				if (e < 0 && use_power === 5) e = 0;
				for (const m of [1, 2, 5]) {
					if (base * Math.pow(10, e) * m >= interval) push(base * Math.pow(10, e) * m);
				}
				interval = base * Math.pow(10, e + 1);
			}
		}
		else if (mode === 'binary') {
			const power = Math.min(8, Math.max(0,
				Math.floor(Math.log(Math.max(maxAbs, 1)) / Math.log(1024))));
			const base = Math.pow(1024, power);
			let interval = raw;
			for (let guard = 0; out.length < 8 && guard < 40; guard++) {
				if (interval >= base) {
					let e = Math.ceil(Math.log2(interval / base));
					while (out.length < 8) {
						push(base * Math.pow(2, e));
						e++;
					}
					break;
				}
				const e = Math.floor(Math.log10(interval / base));
				for (const m of [1, 2, 5]) {
					if (base * Math.pow(10, e) * m >= interval) push(base * Math.pow(10, e) * m);
				}
				interval = base * Math.pow(10, e + 1);
			}
		}
		else {
			let e = Math.floor(Math.log10(raw));
			while (out.length < 8) {
				for (const k of [1, 2, 5]) {
					push(k * Math.pow(10, e));
				}
				e++;
			}
		}
		return out.slice(0, 8);
	}

	// The scale methods here are 1:1 ports of the server's axis algorithm
	// (sources cited per site). On a Zabbix core upgrade, re-diff each port
	// against its source function: tick parity with server-rendered graphs
	// depends on the ports staying exact, down to float truncation.

	// Port of func.inc.php:1473 truncateFloat (15 significant digits),
	// applied at the same points as the server so tie-breaks in the scale
	// search fall the same way - the search compares raw float expressions
	// and a last-ulp difference changes the winner.
	_truncFloat(f) {
		return Number.isFinite(f) ? parseFloat(f.toExponential(14)) : f;
	}

	// Port of graphs.inc.php:721 calculateGraphScaleExtremes(), linear case:
	// search rows in [h/45, h/30], for each rows try ascending intervals
	// >= span/rows, build max from min + rows*interval (or ceil when only
	// max is auto), require clearance so the peak/trough never rides a
	// gridline, and pick the (rows, interval) pair with least wasted rows.
	_linearScaleExtremes(dLo, dHi, mode, calcMin, calcMax, h) {
		dLo = this._truncFloat(dLo);
		dHi = this._truncFloat(dHi);

		// Degenerate domain (flat series, single point): expand exactly like
		// the server (graphs.inc.php:726) before the rows/interval search.
		if (dLo >= dHi) {
			if (dHi > 0) {
				if (calcMin) dLo = 0;
				else if (calcMax) dHi = dLo < 0 ? 0 : (dLo === 0 ? 1 : dLo * 1.25);
				else return {min: dLo, max: dHi};
			}
			else {
				if (calcMax) dHi = dLo < 0 ? 0 : (dLo === 0 ? 1 : dLo * 1.25);
				else if (calcMin) dLo = dHi === 0 ? -1 : dHi * 1.25;
				else return {min: dLo, max: dHi};
			}
		}

		const maxAbs = Math.max(Math.abs(dLo), Math.abs(dHi));
		const rowsMax = Math.max(1, Math.floor(h / 30));
		const rowsMin = Math.max(1, Math.floor(h / 45));

		let bestVal = null, best = null;

		for (let rows = rowsMin; rows <= rowsMax; rows++) {
			const clearMin = Math.min(0.5, rows * 0.05);
			const clearMax = Math.min(1,   rows * 0.1);
			// Same overflow-avoiding expression order as the server.
			const raw = this._truncFloat(dHi / rows - dLo / rows);
			if (!(raw > 0) || !isFinite(raw)) return {min: dLo, max: dHi};

			for (const iv of this._linearIntervalCandidates(raw, mode, maxAbs)) {
				let min, max;
				if (calcMin) {
					min = Math.floor(dLo / iv) * iv;
					if (min !== 0 && (dLo - min) / iv < clearMin) min -= iv;
					max = calcMax ? min + iv * rows : dHi;
				}
				else if (calcMax) {
					min = dLo;
					max = Math.ceil(dLo / iv + rows) * iv;
					if (max !== 0 && (max - dHi) / iv < clearMax) max += iv;
				}
				else {
					// Both bounds fixed: the search only selects the grid
					// interval (first fitting candidate, like the server).
					min = dLo;
					max = dHi;
				}

				min = this._truncFloat(min);
				max = this._truncFloat(max);

				if (min > dLo || max < dHi) continue;
				if (calcMin && min !== 0 && (dLo - min) / iv < clearMin) continue;
				if (calcMax && max !== 0 && (max - dHi) / iv < clearMax) continue;

				const val = (dLo - min) / iv + (max - dHi) / iv;
				if (bestVal === null || val < bestVal) {
					bestVal = val;
					best = {min, max, interval: iv};
				}
				break;
			}
		}

		// No candidate fit: same default the server falls back to
		// (graphs.inc.php best_result initializer - span/2 interval).
		return best ?? {min: dLo, max: dHi, interval: dHi / 2 - dLo / 2};
	}

	// Port of graphs.inc.php:847 calculateLogarithmicGraphScaleExtremes():
	// decompose the domain into negative/positive decade spans, search row
	// counts in [rows_min, rows_max] for the variant wasting the fewest
	// decades (ties -> row count closest to the average), and expand the
	// spans to whole rows. Fixed (non-calculated) bounds keep their exact
	// value; the lower/upper power shifts carry the sub-decade remainder for
	// the row builder.
	_logScaleExtremes(min, max, min_pos, max_neg, calc_min, calc_max, rows_min, rows_max) {
		let pow_min_pos = null, pow_max_pos = null, pow_min_neg = null, pow_max_neg = null;

		if (max < min) {
			if (calc_max) max = min;
			else min = max;
		}

		if (max === 0 && min === 0) {
			if (calc_max) max = 1;
			else min = -1;
		}

		if (max > 0) {
			pow_max_pos = Math.ceil(Math.log10(max));

			if (!calc_min && min > 0) pow_min_pos = Math.floor(Math.log10(min));
			else if (min_pos !== null) pow_min_pos = Math.floor(Math.log10(min_pos));
			else pow_min_pos = 0;

			if (min === 0) pow_min_pos = Math.min(-1, pow_min_pos);

			if (pow_max_pos <= pow_min_pos) {
				if (calc_min || min <= 0) pow_min_pos = pow_max_pos - 1;
				else pow_max_pos = pow_min_pos + 1;
			}
		}

		if (min < 0) {
			pow_max_neg = Math.ceil(Math.log10(-min));

			if (!calc_max && max < 0) pow_min_neg = Math.floor(Math.log10(-max));
			else if (max_neg !== null) pow_min_neg = Math.floor(Math.log10(-max_neg));
			else pow_min_neg = 0;

			if (max === 0) pow_min_neg = Math.min(-1, pow_min_neg);

			if (pow_max_neg <= pow_min_neg) {
				if (calc_max || max >= 0) pow_min_neg = pow_max_neg - 1;
				else pow_max_neg = pow_min_neg + 1;
			}
		}

		if (max > 0 && min < 0) {
			const pow_zero = Math.min(-1, pow_min_pos, pow_min_neg);
			pow_min_pos = pow_zero;
			pow_min_neg = pow_zero;
		}

		const variants = [];

		if (max > 0 && min < 0) {
			const pow_diff_pos = pow_max_pos - pow_min_pos;
			const pow_diff_neg = pow_max_neg - pow_min_neg;

			for (let rows = 2; rows <= rows_max; rows++) {
				const rows_pos = Math.min(rows - 1,
					Math.max(1, Math.round(pow_diff_pos / (pow_diff_pos + pow_diff_neg) * rows)));
				const rows_neg = rows - rows_pos;

				const row_pow = Math.max(Math.ceil(pow_diff_pos / rows_pos), Math.ceil(pow_diff_neg / rows_neg));

				let add_pos = rows_pos * row_pow - pow_diff_pos;
				let add_neg = rows_neg * row_pow - pow_diff_neg;

				let zoom_zero = Math.min(add_pos, add_neg);

				while (zoom_zero > 0 && Math.pow(10, pow_min_pos - zoom_zero) === 0) zoom_zero--;

				add_pos -= zoom_zero;
				add_neg -= zoom_zero;

				if ((add_pos > 0 && !calc_max) || (add_neg > 0 && !calc_min)) continue;

				if (Math.pow(10, pow_max_pos + add_pos) === Infinity
						|| -Math.pow(10, pow_max_neg + add_neg) === -Infinity) {
					continue;
				}

				variants.push({rows, add_pos, add_neg, zoom_zero});
			}
		}
		else {
			for (let rows = 1; rows <= rows_max; rows++) {
				let add_pos = 0, add_neg = 0, zoom_zero = 0;

				if (max > 0) {
					add_pos = rows * Math.ceil((pow_max_pos - pow_min_pos) / rows) - pow_max_pos + pow_min_pos;

					if (calc_min) {
						zoom_zero = add_pos;
						while (zoom_zero > 0 && Math.pow(10, pow_min_pos - zoom_zero) === 0) zoom_zero--;
						add_pos -= zoom_zero;
					}

					if (add_pos > 0 && (!calc_max || Math.pow(10, pow_max_pos + add_pos) === Infinity)) continue;
				}
				else {
					add_neg = rows * Math.ceil((pow_max_neg - pow_min_neg) / rows) - pow_max_neg + pow_min_neg;

					if (calc_max) {
						zoom_zero = add_neg;
						while (zoom_zero > 0 && -Math.pow(10, pow_min_neg - zoom_zero) === 0) zoom_zero--;
						add_neg -= zoom_zero;
					}

					if (add_neg > 0 && (!calc_min || -Math.pow(10, pow_max_neg + add_neg) === -Infinity)) continue;
				}

				variants.push({rows, add_pos, add_neg, zoom_zero});
			}
		}

		let rows = 0, interval = 0;

		if (variants.length > 0) {
			const row_avg = (rows_min + rows_max) / 2;

			// Array.prototype.sort is stable, like PHP usort since 8.0.
			variants.sort((a, b) => {
				const a_expand = a.add_pos + a.add_neg + a.zoom_zero;
				const b_expand = b.add_pos + b.add_neg + b.zoom_zero;
				if (a_expand !== b_expand) return a_expand - b_expand;
				return Math.abs(row_avg - a.rows) - Math.abs(row_avg - b.rows);
			});

			const best = variants[0];

			if (max > 0) {
				pow_min_pos -= best.zoom_zero;
				pow_max_pos += best.add_pos;
			}
			if (min < 0) {
				pow_min_neg -= best.zoom_zero;
				pow_max_neg += best.add_neg;
			}

			rows = best.rows;
			interval = ((max > 0 ? pow_max_pos - pow_min_pos : 0) + (min < 0 ? pow_max_neg - pow_min_neg : 0))
				/ rows;
		}

		let pow_shift_above = 0, pow_shift_below = 0;

		if (calc_max) {
			if (max !== 0) max = max > 0 ? Math.pow(10, pow_max_pos) : -Math.pow(10, pow_min_neg);
		}
		else if (max > 0) {
			pow_shift_above = pow_max_pos - Math.log10(max);
			pow_max_pos = Math.log10(max);
		}
		else if (max < 0) {
			pow_shift_above = Math.log10(-max) - pow_min_neg;
			pow_min_neg = Math.log10(-max);
		}

		if (calc_min) {
			if (min !== 0) min = min < 0 ? -Math.pow(10, pow_max_neg) : Math.pow(10, pow_min_pos);
		}
		else if (min < 0) {
			pow_shift_below = pow_max_neg - Math.log10(-min);
			pow_max_neg = Math.log10(-min);
		}
		else if (min > 0) {
			pow_shift_below = Math.log10(min) - pow_min_pos;
			pow_min_pos = Math.log10(min);
		}

		return {
			min,
			max,
			max_positive_power: pow_max_pos,
			min_positive_power: pow_min_pos,
			min_negative_power: pow_min_neg,
			max_negative_power: pow_max_neg,
			lower_power_shift: pow_shift_below,
			upper_power_shift: pow_shift_above,
			rows,
			interval
		};
	}

	// Port of graphs.inc.php:1223 calculateLogarithmicGraphScaleValues(), row
	// construction only (labels go through _axisTickLabel like every axis):
	// negative rows from the top power down, the zero row, positive rows from
	// the bottom power up. A fixed bound gets its exact row at the edge, and
	// a half-interval clearance suppresses the neighbor row so the two never
	// crowd. Returns [{relative_pos (0 = scale min .. 1 = scale max), value}].
	_logScaleRows(s) {
		const clearance = 0.5;
		const interval = s.interval;
		const rows = [];

		let start_index = 0;
		let scale_overall = 0;
		let min_position = 0;

		if (s.min_negative_power !== null) {
			scale_overall += s.max_negative_power - s.min_negative_power;
			let start_power = s.max_negative_power;
			min_position = -1 * (s.max_negative_power - s.min_negative_power);

			if (s.lower_power_shift > 0) {
				rows.push({
					log_value: -1 * (s.max_negative_power - s.min_negative_power),
					value: -Math.pow(10, s.max_negative_power)
				});

				start_index++;
				start_power += s.lower_power_shift;

				if (s.lower_power_shift > clearance * interval) {
					start_index++;
				}
			}

			if (interval > 0) {
				for (let row_index = start_index; ; row_index++) {
					const log_value = start_power - row_index * interval;

					if (!s.has_zero && s.upper_power_shift > 0 && start_index > 0
							&& log_value - clearance * interval < s.min_negative_power) {
						break;
					}

					if (log_value < s.min_negative_power) break;

					if (s.has_zero && log_value <= s.min_negative_power) break;

					rows.push({
						log_value: -1 * (log_value - s.min_negative_power),
						value: -Math.pow(10, log_value)
					});
				}
			}

			if (s.upper_power_shift > 0 && !s.has_zero) {
				rows.push({log_value: 1, value: -Math.pow(10, s.min_negative_power)});
			}
		}

		start_index = 0;

		if (s.has_zero) {
			rows.push({log_value: 0, value: 0});

			if (s.min_negative_power === null) min_position = 0;

			start_index++;
		}

		if (s.min_positive_power !== null) {
			let start_power = s.min_positive_power;
			scale_overall += s.max_positive_power - s.min_positive_power;

			if (!s.has_zero) min_position = 0;

			if (s.lower_power_shift > 0 && !s.has_zero) {
				rows.push({log_value: 0, value: Math.pow(10, s.min_positive_power)});

				start_index++;
				start_power -= s.lower_power_shift;

				if (s.lower_power_shift > clearance * interval
						&& s.max_positive_power - s.min_positive_power > clearance * interval) {
					start_index++;
				}
			}

			if (interval > 0) {
				for (let row_index = start_index; ; row_index++) {
					const log_value = start_power + row_index * interval;

					if (s.upper_power_shift > 0 && start_index > 0
							&& log_value > s.max_positive_power - clearance * interval) {
						break;
					}

					if (log_value > s.max_positive_power) break;

					rows.push({
						log_value: log_value - s.min_positive_power,
						value: Math.pow(10, log_value)
					});
				}
			}

			if (s.upper_power_shift > 0) {
				rows.push({
					log_value: s.max_positive_power - s.min_positive_power,
					value: Math.pow(10, s.max_positive_power)
				});
			}
		}

		// The first and last rows are the scale extremes (relative 0 and 1);
		// interior rows position by their decade offset.
		const out = [{relative_pos: 0, value: rows[0].value}];

		for (const row of rows.slice(1, rows.length - 1)) {
			out.push({relative_pos: (row.log_value - min_position) / scale_overall, value: row.value});
		}

		out.push({relative_pos: 1, value: rows[rows.length - 1].value});

		return out;
	}

	// Port of graphs.inc.php:1430 calculateLogarithmicRelativePosition():
	// fraction measured from the TOP of the canvas (0 = scale max,
	// 1 = scale min); zero maps to the seam between the two decade spans.
	_logRelativePosition(s, value) {
		const converted_value = value !== 0 ? Math.log10(Math.abs(value)) : null;
		const sign = value >= 0 ? 1 : -1;

		let scale_overall = 0;
		let negative_scale_difference = 0;
		let positive_scale_difference = 0;
		let top = 0;

		if (s.min_negative_power !== null && s.max_negative_power !== null) {
			scale_overall += s.max_negative_power - s.min_negative_power;
			negative_scale_difference = s.min_negative_power;
		}

		if (s.min_positive_power !== null && s.max_positive_power !== null) {
			scale_overall += s.max_positive_power - s.min_positive_power;
			positive_scale_difference = s.min_positive_power;
			top = s.max_positive_power - s.min_positive_power;
		}

		if (converted_value === null) return top / scale_overall;

		const scale_difference = sign === 1 ? positive_scale_difference : negative_scale_difference;

		return (top - (sign * (converted_value - scale_difference))) / scale_overall;
	}

	_timeLadderStep(raw) {
		const L = this.#sTickSteps;
		for (const s of L) {
			if (s >= raw) return s;
		}
		const y = 365 * 86400;
		return Math.ceil(raw / y) * y;
	}

	#theme = 'dark-theme';
	#aggOverrideActive = 'original';

	// Aggregation bucket for the runtime display panel: 'auto' (range/~120
	// buckets, snapped up #AGG_AUTO_LADDER), a preset ('1m'...'1d'), or
	// 'other' (free text in #aggIntervalCustom, server suffix syntax).
	// Runtime-only, like #aggOverrideActive.
	#aggIntervalMode = 'auto';
	#aggIntervalCustom = '';

	// Runtime compare-with-previous-period state: 'off' | 'prev' (= displayed
	// window length) | '1d' | '1w' | 'other' (free text in #compareCustom).
	// Runtime-only, like the aggregation override.
	#compareMode = 'off';
	#compareCustom = '';

	// Dataset count BEFORE the ghost clones in the last request; a payload
	// metric with data_set >= this is a ghost (previous-period twin).
	#compare_base = null;

	// Author-configured runtime defaults are applied once per widget lifetime
	// (rt_default_* fields); runtime choices override them afterwards.
	#rt_defaults_applied = false;

	// Runtime reference line (client-only): 'off' | 'other' with the value in
	// #refLineValue (left-axis units).
	#refLineMode = 'off';
	#refLineValue = '';

	// Runtime analytics overlays (client-only, drawn-points basis):
	// 'off' | 'trend' | 'band' | 'both'.
	#overlayMode = 'off';

	// Overlay readout models for the drawn pass, one entry per series:
	// {name, units, color, kinds: {trend, pband, forecast, band}}. Feeds the
	// hintbox overlay rows and the keyboard-cursor announcements, so the
	// readout can never disagree with the drawn geometry.
	#overlayHint = [];

	// Pass-active scales for the client-drawn layers (overlays, reference
	// line) - same contract as INV-TH-2: the client scale while a client
	// rescale is on screen, null in the server-rendered regime (layers then
	// map through client_render.left_domain / right_domain).
	#clientYLeft = null;
	#clientYRight = null;

	// Outlier clipping mode for the Y domain: 'off' | 'mild' | 'aggressive'.
	// 'mild' = Tukey/IQR fences (Q1 - 1.5·IQR .. Q3 + 1.5·IQR);
	// 'aggressive' = 5th..95th percentile. Runtime-only; no config field.
	#clipOutliers = 'off';

	// Runtime style overrides, applied uniformly to every dataset in the
	// request ('default' = the configured per-dataset values): draw type
	// (SVG_GRAPH_TYPE_* as string), value multiplier, fill strength 0-10.
	#drawMode = 'default';
	#multiplierMode = 'default';
	#multiplierValue = '';
	#fillMode = 'default';
	#fillCustom = '';

	// Runtime Y-axis overrides, per side: scale ('default' |
	// SVG_GRAPH_AXIS_SCALE_* as string) and fixed min/max ('default' |
	// 'other' + value). These shape the server-computed domain; outlier
	// clipping then narrows it client-side.
	#axScaleL = 'default';
	#axMinModeL = 'default';
	#axMinValueL = '';
	#axMaxModeL = 'default';
	#axMaxValueL = '';
	#axScaleR = 'default';
	#axMinModeR = 'default';
	#axMinValueR = '';
	#axMaxModeR = 'default';
	#axMaxValueR = '';

	// Shared time cursor (see the crosshair section): document listener handle,
	// rAF coalescing state, and the reused decorative line element.
	#cursor_listener = null;
	#cursor_raf = null;
	#cursor_pending = null;
	#crosshair = null;

	// Range inspect (shift-drag stats): brush rect in the svg, floating card
	// in document.body, document-level drag/dismiss listeners, and the
	// element to refocus when the card closes.
	#riBrush = null;
	#riCard = null;
	#riDragHandlers = null;
	#riDismissHandlers = null;
	#riPrevFocus = null;

	// Last selection-broadcast signature ('' = never broadcast, 'CLEAR' = retract sent,
	// else sorted itemids) - dashboard broadcasts are latched, so the empty-selection
	// retract must fire exactly once, not on every apply.
	#last_sel_bcast = '';

	// Content element of the currently pinned (frozen) value hintbox, or null.
	// Its rows are selection controls while pinned (see _onPinnedHintboxOpen()).
	#pinnedBox = null;

	// Metrics selected from pinned hintbox rows. Drives the item broadcast
	// only - independent of _selected_metrics, which is the legend's
	// visibility selection (pinned rows never hide series).
	#broadcast_metrics = new Set();

	// Action-scoped CSRF token for the runtime-state write, latched from the view response.
	static #state_csrf = null;

	// Per-user persisted runtime snapshot is applied once per widget lifetime, after the
	// rt_default_* seeding (user choices outrank author defaults).
	#runtime_state_applied = false;

	// Legend quick-action menu (right-click on a legend row) + runtime
	// per-dataset axis flips it can request.
	#lqMenu = null;
	#lqDismiss = null;
	#lqPrevFocus = null;
	#lqTrigger = null;
	#lqModalOpen = false;
	#axisFlips = new Set();

	// Keyboard data cursor: current canvas-relative x, null when inactive.
	#kbX = null;

	// Populated from svg_options.data.client_render on each server refresh.
	// Each metric object gets a ._g reference to its <g data-metric> element in
	// _stampMetricAttrs(); the binding is per-metric (not per-name) so cloned
	// datasets that produce duplicate legend names still resolve to distinct
	// SVG groups.
	#cr = null;
	// Snapshot of the server-drawn frame so "clear selection" can restore it
	// verbatim (correct axis ticks, aux/area paths, missing-data gaps) without a
	// round-trip.
	#serverFrame = null;

	// Per-rescale scratch: cumulative-stack results shared between _computeYDomain()
	// and the stacked redraw so the running-surface math runs once.
	#stackCache = null;

	// Right/bottom margins between the SVG edge and the plotting canvas, derived
	// once from the server-rendered frame so client-side resize can recompute
	// dims.w/h without re-doing PHP's label-width math.
	#canvasOffsets = null;

	// Frame-0 left y-axis column width (dims.x). _fitYAxisColumns() grows the
	// column when client labels are wider than the server sized for, and snaps
	// back to this baseline when they aren't.
	#serverDimX = null;

	// Cached canvas 2D context for measuring axis-label widths.
	#axisTextCtx = null;

	// A user-initiated refresh (aggregation switch, resize/restore fallback)
	// is pending. See _forceUpdate()/_update(): the base-class freshness
	// guard only exempts the stock 'svggraph' type, not 'svggraph-rme'.
	#forceUpdatePending = false;

	// --- Fill gradient (paint-only display option) ---------------------------
	// Donor: trafficmatrix #shadedFill/#autoShadeFactor/#shade - the family
	// auto-shade model (BT.601 luminance decides direction: light base shades
	// darker, dark base lighter; linear interpolation toward black/white by
	// intensity). Declared seams vs the donor: vertical orientation with a
	// direction option (graph-specific; no sibling had a direction control at
	// adoption time), per-widget-instance namespaced gradient ids (multiple
	// graphs per dashboard), and inline style.fill on the painted elements -
	// the server paints area/bar fills via injected CSS rules, which beat
	// presentation attributes; inline style beats both. Gradient ramps are
	// per-element (objectBoundingBox), so each bar shades across its own
	// height. Default None renders byte-identical to core.
	static #grad_seq = 0;
	#grad_ns = null;
	#grad_ids = new Map();

	// --- Thresholds (THRESHOLDS-DESIGN.md) -----------------------------------
	// INV-TH-1 (restore re-apply): threshold layers are dedicated top-level
	// <g>s OUTSIDE every snapshotted container, so a restore can neither wipe
	// nor resurrect them, and EVERY restore is immediately followed by a full
	// paint re-apply at the restored domain. Snapshots taken after a resize
	// re-baseline MAY carry stale paint-only inline styles (gradient url()
	// refs); the post-restore re-apply overwrites the same style slots and the
	// defs survive via the isConnected checks, so the stale styles are never
	// user-visible. The engine applies after frame-0 stamping (_initGraph),
	// after every _rerenderClient() pass, and after every
	// _restoreServerFrame().
	// INV-TH-2 (no pixels on the wire): the widget config ships threshold
	// VALUES + display options - pixel positions and gradient stop offsets are
	// computed HERE from the scale active for the paint pass - the per-pass
	// client scale (_yScaleFor) in the client regime, or the server-resolved
	// domain (client_render.left_domain, reflection read-back) in the
	// server-rendered regime. A step's value is the LOWER BOUND of its color
	// zone; the region below the lowest step keeps the base dataset color.
	//
	// D3 scheme list: byte-identical copy of the RME histogram list
	// (zabbix-widgets-histogram assets/js/class.widget.js SCHEMES); ids from
	// the th_scheme field index into this array - keep both in step.
	static SCHEMES = ['Turbo', 'Viridis', 'Inferno', 'Plasma', 'Cividis', 'Warm', 'Cool',
		'RdBu', 'RdYlGn', 'Spectral', 'PuOr'];

	#th_nodes = null;               // {bands: <g>, lines: <g>, rows: [{line, band}]}
	#th_grads = new Map();  // metric payload index -> <linearGradient> (in-place stop rewrite)

	onInitialize() {
		this._has_contents = false;
		this._svg_options = {};
		this._selected_metrics = new Set();
		this.hiddenLines = new Map();
		this._legend_sort = null;
		this._legend_tooltip_id = null;
		this._agg_tooltip = null;
		this._currentScrollTop = 0;
		this._focusedMenuIndex = -1;
		this._focusState = null;
		this._resize_debounce_timer = null;
	}

	/**
	 * User-initiated server refresh (resize fallback, aggregation switch,
	 * restore-fallback). The base-class _update() freshness guard skips the
	 * round-trip when no referred broadcast arrived since the last update and
	 * the refresh window has not elapsed (always, when rf_rate is 0) - and it
	 * only exempts _type === 'svggraph', not this widget's 'svggraph-rme'. So
	 * flag the pass and let the _update() override below defeat that guard;
	 * plain _startUpdating() alone would silently do nothing until the next
	 * broadcast (e.g. an aggregation-switcher click would not apply until the
	 * bound navigator was clicked again).
	 */
	_forceUpdate() {
		this.#forceUpdatePending = true;
		this._startUpdating();
	}

	_update() {
		const forcing = this.#forceUpdatePending;
		let rf_borrowed = false;

		if (forcing) {
			// Stale the freshness window. When auto-refresh is off, rf_rate 0
			// short-circuits the window check entirely, so borrow a negative
			// rate for just this synchronous call (no interval is created -
			// intervals are set in _startUpdating(), not here).
			this._last_update_time = 0;

			if (this._rf_rate == 0) {
				this._rf_rate = -1;
				rf_borrowed = true;
			}
		}

		super._update();

		if (rf_borrowed) {
			this._rf_rate = 0;
		}

		// The request is dispatched (abort controller set synchronously) -
		// the force is consumed. If the base deferred instead (update in
		// flight, user interacting), keep the flag so the 1s retry still
		// bypasses the guard.
		if (forcing && this._update_abort_controller !== null) {
			this.#forceUpdatePending = false;
		}
	}

	onActivate() {
		this._activateGraph();
	}

	onDeactivate() {
		if (this._resize_debounce_timer !== null) {
			clearTimeout(this._resize_debounce_timer);
			this._resize_debounce_timer = null;
		}
		this._deactivateGraph();
	}

	onDestroy() {
		// Drop everything this widget appended to document.body / window so
		// removing the widget from the dashboard leaves no orphans.
		if (this._resize_debounce_timer !== null) {
			clearTimeout(this._resize_debounce_timer);
			this._resize_debounce_timer = null;
		}

		const trigger = this._container?.querySelector('.rme-graph-display-trigger');
		if (trigger) {
			// Removes the menu node and detaches the global scroll/resize/click
			// listeners installed by _toggleGraphDisplayMenu().
			this._closeGraphDisplayMenu(trigger);
		}

		if (this._agg_tooltip) {
			this._agg_tooltip.remove();
			this._agg_tooltip = null;
		}

		if (this._legend_tooltip_id !== null) {
			const t = document.getElementById(this._legend_tooltip_id);
			if (t) t.remove();
			this._legend_tooltip_id = null;
		}
	}

	onResize() {
		if (this._state !== WIDGET_STATE_ACTIVE) {
			return;
		}

		// Trailing debounce: drag-resizing the dashboard grid cell fires onResize()
		// on every mouse-move step. Coalesce the burst; try client-side first,
		// fall back to a server re-render only if that is not possible.
		if (this._resize_debounce_timer !== null) {
			clearTimeout(this._resize_debounce_timer);
		}
		this._resize_debounce_timer = setTimeout(() => {
			this._resize_debounce_timer = null;
			if (this._state !== WIDGET_STATE_ACTIVE) return;
			if (!this._resizeClientSide()) {
				this._forceUpdate();
			}
		}, 150);
	}

	onFeedback({type, value}) {
		if (type === CWidgetsData.DATA_TYPE_TIME_PERIOD && this.getFieldsReferredData().has('time_period')) {
			// _forceUpdate(), not _startUpdating(): a downstream widget just fed a
			// new time period back THROUGH this graph; receiving it via feedback
			// does not mark this widget's own referred data updated, so a plain
			// _startUpdating() is swallowed by the base-class freshness guard
			// (only stock 'svggraph' is exempt; see the _update() override).
			this._forceUpdate();
			this.feedback({time_period: value});
			return true;
		}
		return false;
	}

	getTheme() {
		this.#theme = jQuery('html').attr('theme');
	}

	promiseUpdate() {
		const time_period = this.getFieldsData().time_period;

		if (!this.hasBroadcast(CWidgetsData.DATA_TYPE_TIME_PERIOD) || this.isFieldsReferredDataUpdated('time_period')) {
			this.broadcast({[CWidgetsData.DATA_TYPE_TIME_PERIOD]: time_period});
		}

		return super.promiseUpdate();
	}

	getUpdateRequestData() {
		this._saveFocusState();
		this._applyRuntimeDefaults();

		const request_data = super.getUpdateRequestData();

		for (let i = 0; i < request_data.fields.ds.length; i++) {
			const ds = request_data.fields.ds[i];

			// '000000' is the toggle-off sentinel some broadcasters send when
			// the user re-clicks the selected row. Treat it as "nothing
			// broadcast" so the dataset falls back to its configured
			// {Host groups, host pattern, Host tags} scope.
			if (ds.override_hostid[0] === '000000') {
				ds.override_hostid = [];
			}

			if (Array.isArray(ds.groupids) && ds.groupids.length === 1 && ds.groupids[0] === '000000') {
				ds.groupids = [];
			}
		}

		// Aggregation-switcher override. This is still a genuine server-side change
		// (different query), so it stays in the request.
		const agg_interval = this._resolvedAggInterval();

		for (let i = 0; i < request_data.fields.ds.length; i++) {
			const original = this._fields.ds[i];
			const target = request_data.fields.ds[i];
			const dsLabel = original.data_set_label || `Dataset #${i + 1}`;

			const overrides = {
				min:  { grouping: CWidgetSvgGraphRME.AGGREGATE_GROUPING_DATASET, interval: agg_interval, func: '1', label: `Minimum: ${dsLabel}` },
				max:  { grouping: CWidgetSvgGraphRME.AGGREGATE_GROUPING_DATASET, interval: agg_interval, func: '2', label: `Maximum: ${dsLabel}` },
				avg:  { grouping: CWidgetSvgGraphRME.AGGREGATE_GROUPING_DATASET, interval: agg_interval, func: '3', label: `Average: ${dsLabel}` },
				// sumOfAvg (module-owned CWidgetFieldDataSet::AGGREGATE_SUMAVG = 100).
				sum:  { grouping: CWidgetSvgGraphRME.AGGREGATE_GROUPING_DATASET, interval: agg_interval, func: '100', label: `Sum: ${dsLabel}` },
				each: { grouping: CWidgetSvgGraphRME.AGGREGATE_GROUPING_EACH_ITEM, interval: agg_interval, func: '0', label: '' },
				original: {
					grouping: original.aggregate_grouping,
					interval: original.aggregate_interval,
					func:     original.aggregate_function,
					label:    original.data_set_label
				}
			};

			const override = overrides[this.#aggOverrideActive];
			if (override) {
				target.aggregate_grouping = override.grouping;
				target.aggregate_interval = override.interval;
				target.aggregate_function = override.func;
				target.data_set_label     = override.label;
			}
		}

		// Runtime style overrides, uniform across datasets (the compare
		// ghost clones below inherit them).
		for (const ds of request_data.fields.ds) {
			if (this.#drawMode !== 'default') {
				ds.type = parseInt(this.#drawMode);
			}
			if (this.#multiplierMode === 'other') {
				ds.custom_multiplier = this.#multiplierValue;
			}
			if (this.#fillMode !== 'default') {
				ds.fill = parseInt(this.#fillMode === 'other' ? this.#fillCustom : this.#fillMode);
			}
		}

		// Runtime per-dataset axis flips (legend quick-action menu); the
		// ghost clones below inherit the flip. A flip can land series on an
		// axis the configuration hides - force that axis on, or the server
		// draws the flipped series without axis labels.
		if (this.#axisFlips.size > 0) {
			for (const [i, ds] of request_data.fields.ds.entries()) {
				if (this.#axisFlips.has(i)) {
					ds.axisy = (ds.axisy ?? 0) == 0 ? 1 : 0;
				}
			}
			if (request_data.fields.ds.some(ds => (ds.axisy ?? 0) == 1)) {
				request_data.fields.righty = 1;
			}
			if (request_data.fields.ds.some(ds => (ds.axisy ?? 0) == 0)) {
				request_data.fields.lefty = 1;
			}
		}

		// Y-axis overrides shape the server-computed domain; runtime outlier
		// clipping then narrows it client-side.
		if (this.#axScaleL !== 'default') {
			request_data.fields.lefty_scale = parseInt(this.#axScaleL);
		}
		if (this.#axMinModeL === 'other') {
			request_data.fields.lefty_min = this.#axMinValueL;
		}
		if (this.#axMaxModeL === 'other') {
			request_data.fields.lefty_max = this.#axMaxValueL;
		}
		if (this.#axScaleR !== 'default') {
			request_data.fields.righty_scale = parseInt(this.#axScaleR);
		}
		if (this.#axMinModeR === 'other') {
			request_data.fields.righty_min = this.#axMinValueR;
		}
		if (this.#axMaxModeR === 'other') {
			request_data.fields.righty_max = this.#axMaxValueR;
		}

		for (const [dataset_key, dataset] of request_data.fields.ds.entries()) {
			if (dataset.dataset_type != CWidgetSvgGraphRME.DATASET_TYPE_SINGLE_ITEM) {
				continue;
			}

			const dataset_new = {...dataset, itemids: [], color: []};

			for (const [item_index, itemid] of dataset.itemids.entries()) {
				if (Array.isArray(itemid)) {
					if (itemid.length === 1) {
						dataset_new.itemids.push(itemid[0]);
						dataset_new.color.push(dataset.color[item_index]);
					}
				}
				else {
					dataset_new.itemids.push(itemid);
					dataset_new.color.push(dataset.color[item_index]);
				}
			}

			request_data.fields.ds[dataset_key] = dataset_new;
		}

		// Compare: append one ghost twin per dataset, shifted back by the
		// offset via the STOCK per-dataset timeshift (the server fetches the
		// earlier window and the client payload carries the shift - no new
		// server surface). Ghosts inherit every runtime transform above
		// (aggregation override included); data_set >= #compare_base marks
		// them for ghost styling.
		// The cap gates on the REAL series count of the current payload.
		// Dataset patterns resolve server-side, so the count is unknown until
		// a payload arrives - an unknown count appends no ghosts here, and
		// processUpdateResponse() re-requests once the payload proves the
		// graph is under the cap. Gating on an unknown count would draw
		// over-cap ghosts on the first paint and drop them on the next
		// refresh.
		const known_real = this._realSeriesCount();

		this.#compare_base = null;
		const compare_s = this._compareOffsetSeconds();

		if (compare_s !== null && known_real !== null
				&& known_real <= CWidgetSvgGraphRME.COMPARE_MAX_SERIES) {
			const base = request_data.fields.ds.length;

			request_data.fields.ds = request_data.fields.ds.concat(request_data.fields.ds.map(d => {
				const own_shift = CWidgetSvgGraphRME.parseTimeUnitSeconds(d.timeshift ?? '') ?? 0;

				return {
					...d,
					timeshift: `${own_shift - compare_s}s`,
					data_set_label: (d.data_set_label ?? '') !== ''
						? `${d.data_set_label} ${t('(previous)')}`
						: `{ITEM.NAME} ${t('(previous)')}`
				};
			}));
			this.#compare_base = base;
		}

		if (!this.getFieldsReferredData().has('time_period')) {
			request_data.has_custom_time_period = 1;
		}

		return request_data;
	}

	processUpdateResponse(response) {
		this.clearContents();
		super.processUpdateResponse(response);

		if (response.runtime_state_csrf !== undefined) {
			CWidgetSvgGraphRME.#state_csrf = response.runtime_state_csrf;
		}

		// One-shot restore, opt-in: the snapshot arrives with the first response (the
		// first request already ran on rt defaults), so a restored state that changes
		// the query pays one follow-up round-trip.
		if (!this.#runtime_state_applied && this._fields.persist_runtime == 1
				&& typeof response.runtime_state === 'string' && response.runtime_state !== '') {
			this.#runtime_state_applied = true;

			if (this.#applyPersistedRuntimeState(response.runtime_state)) {
				setTimeout(() => this._forceUpdate(), 0);
				return;
			}
		}

		this.getTheme();
		this._addGraphDisplayMenu();
		this._setupScrollListener();
		this._scrollToLastPosition();

		// Publish an initial (empty) value once on the selection channels so a wired
		// listener drops out of "Awaiting data" instead of spinning until the first
		// legend pick (statustimeline donor behavior).
		if (this.isReferred() && !this.hasBroadcast(CWidgetsData.DATA_TYPE_ITEM_ID)
				&& this.#last_sel_bcast === '') {
			this.broadcast(this.getBroadcastDefaults());
		}

		if (response.svg_options !== undefined) {
			this._has_contents = true;

			this._initGraph({
				sbox: false,
				show_problems: true,
				show_simple_triggers: true,
				min_period: 60,
				...response.svg_options.data
			});

			this._restoreFocusState();

			// Ghost-less payload + active compare + real count under the cap:
			// re-request so the ghosts ride the follow-up (the ghost payload
			// that comes back has #compare_base set, so this cannot loop).
			if (this.#compare_base === null && this._compareOffsetSeconds() !== null
					&& (this._realSeriesCount() ?? Infinity)
						<= CWidgetSvgGraphRME.COMPARE_MAX_SERIES) {
				setTimeout(() => this._forceUpdate(), 0);
			}
		}
		else {
			this._has_contents = false;
		}
	}

	_initGraph(options) {
		this._svg_options = options;

		// User-profile timezone (from widget config): all client-side time
		// rendering uses this zone, never the browser's (profile-tz timestamp rule).
		CWidgetSvgGraphRME.#tz = options.data?.timezone ?? '';
		this._svg = this._body.querySelector('svg');
		this._svg.setAttribute('role', 'img');
		this._svg.setAttribute('aria-label', t('Graph visualization'));

		jQuery(this._svg).svggraphrme(this);

		// Cache the client-render payload for D3 rescale.
		this.#cr = options.client_render || null;

		// Derive the fixed right/bottom margins from the server-rendered SVG so
		// _resizeClientSide() can recompute canvas w/h at any container size.
		{
			const sw = parseFloat(this._svg.getAttribute('width')) || 0;
			const sh = parseFloat(this._svg.getAttribute('height')) || 0;
			const d = options.dims;
			this.#canvasOffsets = {
				right: Math.max(0, sw - d.x - d.w),
				bottom: Math.max(0, sh - d.y - d.h)
			};
			this.#serverDimX = d.x;
			this.#axisTextCtx = null; // font may change with theme; re-read on next measure
		}

		// Side-by-side layout when legend_position == Right (see widget.css).
		const legend_right = !!(this.#cr && this.#cr.legend
			&& this.#cr.legend.position === this.#cr.legend.POSITION_RIGHT);
		this._body.classList.toggle('legend-position-right', legend_right);

		// Unsigned axes relabel runs before the pristine snapshot below so
		// frame restores keep the absolute labels.
		this._applyUnsignedAxisLabels();

		this._stampMetricAttrs();

		// Frame 0 gradient paint: the svg was just replaced, so the def cache is
		// stale - rebuild and repaint before the first user interaction.
		this.#grad_ids.clear();
		this.#grad_ns = null;
		this.#applyGradients();

		// Frame 0 threshold paint (INV-TH-1: runs after _stampMetricAttrs() has
		// taken the pristine snapshot; INV-TH-2: positions from the
		// server-resolved domain). Def/node caches are stale with the new svg.
		this.#th_grads.clear();
		this.#th_nodes = null;
		this.#applyThresholds(null, true);

		this._activateGraph();

		this.legendItems = this._body.querySelectorAll('.svg-graph-legend-item');
		this._setupLegendClickHandlers();
		this._setupLegendSorting();
		this._setupLegendQuickActions();

		// If the user had a selection before the (server-side) refresh, drop any
		// names that no longer appear in the new legend so the re-render doesn't
		// chase ghosts.
		if (this._selected_metrics.size > 0) {
			const legendMetrics = new Set(
				Array.from(this.legendItems).map(item => item.querySelector('span').textContent)
			);
			for (const m of [...this._selected_metrics]) {
				if (!legendMetrics.has(m)) {
					this._selected_metrics.delete(m);
				}
			}
		}

		// Re-apply client-only state that the fresh server frame doesn't know
		// about (legend selection, outlier clip, ...). See _hasNoClientState().
		if (!this._hasNoClientState()) {
			if (this._selected_metrics.size > 0) {
				this._setLegendOpacity();
			}
			if (!this._rerenderClient()) {
				// Cannot rescale locally (no payload / nothing visible). Just
				// hide the non-selected <g>s without touching the axis.
				this._applyVisibilityOnly();
				this._redrawClientLayers();
			}
		}
		else if (this._clientStackingActive()) {
			// Client-stacking regime: the server frame is deliberately
			// unstacked (the payload carries the raw points); stack it now
			// and re-baseline the snapshot so restores stay stacked.
			this._rerenderClient();
			this._snapshotServerFrame();
		}
	}

	/**
	 * True when the payload asks the client to perform line/staircase
	 * stacking (server shipped an unstacked frame plus raw points).
	 */
	_clientStackingActive() {
		const C = this.#cr?.const;

		return this.#cr?.client_stacking === 1 && this.#cr.metrics.some(
			m => m.stacked === C.SVG_GRAPH_STACKED_ON
				&& (m.type === C.SVG_GRAPH_TYPE_LINE || m.type === C.SVG_GRAPH_TYPE_STAIRCASE)
		);
	}

	_activateGraph() {
		if (this._has_contents) {
			jQuery(this._svg).svggraphrme('activate');
			this._bindSharedCursor();
			this._setupRangeInspect();
			this._setupKeyboardCursor();
		}
	}

	// -------------------------------------------------------------------------
	// Keyboard data cursor (508): with the svg focused, arrow keys step a
	// cursor across the drawn samples - each step drives the regular hover
	// pipeline (helper line, hintbox, highlights) and announces time +
	// per-series values to screen readers. Home/End jump to the extremes,
	// Escape clears. Closes the hover-only data access gap.
	// -------------------------------------------------------------------------

	_setupKeyboardCursor() {
		if (this._svg._rmeKbCursor) {
			return;
		}
		this._svg._rmeKbCursor = true;
		this.#kbX = null;

		this._svg.tabIndex = 0;
		this._svg.setAttribute('aria-label',
			t('Graph. Arrow keys step the data cursor, Home and End jump to the edges, Escape clears.'));

		this._svg.addEventListener('keydown', e => this._kbCursorKey(e));
		this._svg.addEventListener('blur', () => this._kbCursorClear());
	}

	_kbCursorKey(e) {
		const o = jQuery(this._svg).data('options');
		if (!o || !this.#cr) {
			return;
		}

		// One press = one drawn sample column; Shift multiplies by 10.
		const samples = Math.max(...this._visibleMetrics()
			.map(m => m.points.reduce((n, p) => n + p.length, 0)), 2);
		const step = Math.max(1, o.dimW / samples) * (e.shiftKey ? 10 : 1);

		let x = this.#kbX;
		switch (e.key) {
			case 'ArrowRight':
				x = x === null ? o.dimX + o.dimW : Math.min(o.dimX + o.dimW, x + step);
				break;
			case 'ArrowLeft':
				x = x === null ? o.dimX + o.dimW : Math.max(o.dimX, x - step);
				break;
			case 'Home':
				x = o.dimX;
				break;
			case 'End':
				x = o.dimX + o.dimW;
				break;
			case 'Escape':
				if (this.#kbX !== null) {
					e.preventDefault();
					e.stopPropagation();
					this._kbCursorClear();
					this._announceToScreenReader(t('Data cursor cleared'));
				}
				return;
			default:
				return;
		}

		e.preventDefault();
		this.#kbX = x;

		const box = this._svg.getBoundingClientRect();
		this._svg.dispatchEvent(new MouseEvent('mousemove', {
			bubbles: true,
			clientX: box.left + x,
			clientY: box.top + o.dimY + o.dimH * 0.5
		}));

		const ts = this.#cr.time_from + (x - o.dimX) / o.dimW * (this.#cr.time_to - this.#cr.time_from);
		const rows = [...document.querySelectorAll('.rme-svg-hintbox li')]
			.map(li => li.textContent.trim());
		const MAX_ANNOUNCED = 8;
		const spoken = rows.slice(0, MAX_ANNOUNCED).join('; ')
			+ (rows.length > MAX_ANNOUNCED
				? '; ' + t('%1$s more series').replace('%1$s', rows.length - MAX_ANNOUNCED)
				: '');
		const ov = this._overlayHintRows(ts).map(r => r.text);
		this._announceToScreenReader(`${CWidgetSvgGraphRME.#fmtTs(ts, true)}. `
			+ (spoken !== '' ? spoken : t('No data at cursor'))
			+ (ov.length ? '. ' + ov.join('; ') : ''));
	}

	// Profile-timezone clock formatting for plugin-side consumers (the
	// frozen-hintbox copy action); #fmtTs itself is class-private.
	_formatClock(ts) {
		return CWidgetSvgGraphRME.#fmtTs(ts, true);
	}

	// Display-ready overlay readout rows at time ts (seconds): feeds the
	// hintbox overlay footer (plugin-side) and the keyboard-cursor
	// announcements. Plain wording first, precise values after, formatted
	// with the series units.
	_overlayHintRows(ts) {
		const rows = [];
		const lerp = (arr, c) => {
			if (c <= arr[0][0]) return arr[0][1];
			for (let i = 1; i < arr.length; i++) {
				if (c <= arr[i][0]) {
					const [c0, v0] = arr[i - 1];
					const [c1, v1] = arr[i];
					return c1 === c0 ? v1 : v0 + (v1 - v0) * (c - c0) / (c1 - c0);
				}
			}
			return arr[arr.length - 1][1];
		};

		const multi = this.#overlayHint.length > 1;
		for (const e of this.#overlayHint) {
			const fmt = v => this._formatUnits(v, e.units);
			// Readouts in raw sign: overlay math runs in drawn (possibly
			// inverted) space; re-negating swaps range endpoints, so ranges
			// re-order through lo/hi.
			const raw = v => e.invert ? -v : v;
			const span = (a, b) => `${fmt(Math.min(raw(a), raw(b)))} - ${fmt(Math.max(raw(a), raw(b)))}`;
			const prefix = multi ? `${e.name} - ` : '';
			const k = e.kinds;

			if (k.trend) {
				const per_day_raw = raw(k.trend.per_day);
				const dir = per_day_raw > 0
					? t('rising')
					: (per_day_raw < 0 ? t('falling') : t('flat'));
				const rate = Math.abs(k.trend.level) > 1e-12
					? `~${(Math.abs(k.trend.per_day) / Math.abs(k.trend.level) * 100).toFixed(1)}%/${t('day')}`
					: `${fmt(Math.abs(k.trend.per_day))}/${t('day')}`;
				rows.push({key: `trend:${e.name}`, dash: 'trend', color: e.color,
					text: `${prefix}${t('Trend')}: ${fmt(raw(k.trend.at(ts)))} ${dir} ${rate}`
						+ ` · R2 ${k.trend.r2.toFixed(2)}`});
			}

			if (k.forecast && ts >= k.forecast.fit_end) {
				const v = k.forecast.at(ts);
				const s2 = 2 * k.forecast.se(ts);
				rows.push({key: `forecast:${e.name}`, dash: 'forecast', color: e.color,
					text: `${prefix}${t('Forecast')}: ${fmt(raw(v))}`
						+ ` · ${t('likely range')} ${span(v - s2, v + s2)}`});
			}

			if (k.pband) {
				rows.push({key: `pband:${e.name}`, dash: 'pband', color: e.color,
					text: `${prefix}${t('Typical range')} (p10-p90): `
						+ `${span(k.pband.p10, k.pband.p90)}`});
			}

			if (k.band) {
				rows.push({key: `band:${e.name}`, dash: 'band', color: e.color,
					text: `${prefix}${t('Rolling band')}: `
						+ `${span(lerp(k.band.lower, ts), lerp(k.band.upper, ts))}`});
			}
		}

		const MAX_ROWS = 10;
		if (rows.length > MAX_ROWS) {
			const extra = rows.length - MAX_ROWS;
			rows.length = MAX_ROWS;
			rows.push({key: 'more', dash: null, color: null,
				text: t('%1$s more overlays').replace('%1$s', extra)});
		}

		return rows;
	}

	_kbCursorClear() {
		if (this.#kbX === null) {
			return;
		}
		this.#kbX = null;
		// trigger(), not dispatchEvent: jQuery binds mouseleave via its
		// mouseout special-event mapping, so only trigger() reaches it.
		if (this._svg) {
			jQuery(this._svg).trigger('mouseleave');
		}
	}

	_deactivateGraph() {
		if (this._has_contents) {
			jQuery(this._svg).svggraphrme('deactivate');
		}
		this._unbindSharedCursor();
		this._closeRangeInspect();
		this._closeLegendMenu();
	}

	// -------------------------------------------------------------------------
	// Legend quick actions: right-click (or the keyboard context-menu key) on
	// a legend row opens a menu with isolate / hide / runtime axis flip and,
	// per backing item, history + copy-key - scaled for metrics that front
	// many items across many hosts (search + capped list).
	// -------------------------------------------------------------------------

	_setupLegendQuickActions() {
		this.legendItems.forEach(item => {
			item.addEventListener('contextmenu', e => {
				const name = this._legendItemName.get(item);
				const metric = this.#cr?.metrics.find(m => m.name === name);
				if (!metric) {
					return;
				}
				e.preventDefault();
				e.stopPropagation();
				this._openLegendMenu(metric, e.clientX || 0, e.clientY || 0, item);
			});
		});
	}

	// Shared legend-selection apply path (same flow as a legend click).
	_applyLegendSelection() {
		this._setLegendOpacity();
		this._updateLegendAriaAttributes();

		if (this._hasNoClientState()) {
			this._restoreServerFrame();
		}
		else if (!this._rerenderClient()) {
			this._applyVisibilityOnly();
			this._redrawClientLayers();
		}

		this.#broadcastSelection(this._selected_metrics);
	}

	// Selection semantics shared by legend items and pinned-hintbox rows:
	// plain activation = exclusive select (re-activating the only selected
	// metric clears back to "everything visible"), ctrl/meta = multi toggle.
	_toggleMetricSelection(metric, multi) {
		if (multi) {
			if (this._selected_metrics.size === 0) {
				// First ctrl-click from the "all visible" state: select every
				// metric *except* this one.
				const all = (this._legendItemName && this._legendItemName.size > 0)
					? this._legendItemName.values()
					: (this.#cr?.metrics ?? []).map(m => m.name);

				this._selected_metrics = new Set(all);
				this._selected_metrics.delete(metric);
			}
			else if (this._selected_metrics.has(metric)) {
				this._selected_metrics.delete(metric);
			}
			else {
				this._selected_metrics.add(metric);
			}
		}
		else {
			if (this._selected_metrics.size === 1 && this._selected_metrics.has(metric)) {
				// Toggle back to "everything visible".
				this._selected_metrics.clear();
			}
			else {
				this._selected_metrics.clear();
				this._selected_metrics.add(metric);
			}
		}

		this._applyLegendSelection();
	}

	/**
	 * Wire the rows of a freshly pinned value hintbox as selection controls
	 * (8.0 core pinned-hintbox semantics): activation toggles the row's
	 * metric in the broadcast selection only - series visibility is the
	 * legend's job and is not touched. Hovering or focusing a row highlights
	 * its series; with no row hovered, every broadcast-selected series stays
	 * highlighted (hover always wins over the selection emphasis). Called by
	 * class.csvggraph-rme.js when a value hintbox freezes; the rows live
	 * until the box is destroyed, so listeners die with them.
	 */
	_onPinnedHintboxOpen(box) {
		this.#pinnedBox = box;

		for (const li of box.querySelectorAll('.has-broadcast-data')) {
			li.setAttribute('role', 'checkbox');
			li.setAttribute('tabindex', '0');

			const activate = e => {
				if (!li.dataset.metric) {
					return;
				}

				this.#togglePinnedBroadcast(li.dataset.metric, e.ctrlKey || e.metaKey);
			};

			li.addEventListener('click', activate);
			li.addEventListener('keydown', e => {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					activate(e);
				}
			});
			li.addEventListener('mouseenter', () => this._setPinnedRowHighlight(li));
			li.addEventListener('mouseleave', () => this.#resetPinnedHighlight());
			li.addEventListener('focus', () => this._setPinnedRowHighlight(li));
			li.addEventListener('blur', () => this.#resetPinnedHighlight());
		}

		this._markPinnedRows();
		this.#resetPinnedHighlight();
	}

	_onPinnedHintboxClose() {
		this.#pinnedBox = null;
		this._clearSeriesHighlight();
	}

	// Row carries selected iff its metric is in the broadcast selection.
	_markPinnedRows() {
		if (this.#pinnedBox === null) {
			return;
		}

		for (const li of this.#pinnedBox.querySelectorAll('.has-broadcast-data')) {
			const on = this.#broadcast_metrics.has(li.dataset.metric);

			li.classList.toggle('selected', on);
			li.setAttribute('aria-checked', on ? 'true' : 'false');
		}
	}

	// Plain activiation = exclusive select (re-activating the only selected
	// row clears and retracts the broadcast), ctrl/meta = multi toggle.
	#togglePinnedBroadcast(metric, multi) {
		if (multi) {
			if (this.#broadcast_metrics.has(metric)) {
				this.#broadcast_metrics.delete(metric);
			}
			else {
				this.#broadcast_metrics.add(metric);
			}
		}
		else {
			if (this.#broadcast_metrics.size === 1 && this.#broadcast_metrics.has(metric)) {
				this.#broadcast_metrics.clear();
			}
			else {
				this.#broadcast_metrics.clear();
				this.#broadcast_metrics.add(metric);
			}
		}

		this.#broadcastSelection(this.#broadcast_metrics);
	}

	// Emphasize the hovered row's series: the svg and the series group both
	// get 'highlighted' and CSS dims every non-highlighted series.
	_setPinnedRowHighlight(li) {
		this._clearSeriesHighlight();

		const g = this.#pinnedRowSeriesGroup(li);

		if (g === null) {
			return;
		}

		g.classList.add('highlighted');
		this._svg.classList.add('highlighted');
	}

	// No row hovered: every broadcast-selected series stays highlighted
	// (8.0 core fallback to the selected row, extended to the multi
	// selection); nothing selected clears the emphasis entirely. The set
	// comes from the broadcast state, not the row list: the frozen box only
	// lists series visible at pin time, so a series broadcast from the
	// legend afterwards has no row and must not read as dimmed. Rows give
	// the precise binding where they exist; rowless broadcast names resolve
	// by name (every clone sharing the name, matching the broadcast payload).
	#resetPinnedHighlight() {
		this._clearSeriesHighlight();

		if (this.#pinnedBox === null) {
			return;
		}

		const groups = new Set();
		const row_metrics = new Set();

		for (const li of this.#pinnedBox.querySelectorAll('.has-broadcast-data.selected')) {
			row_metrics.add(li.dataset.metric);

			const g = this.#pinnedRowSeriesGroup(li);

			if (g !== null) {
				groups.add(g);
			}
		}

		for (const name of this.#broadcast_metrics) {
			if (row_metrics.has(name)) {
				continue;
			}

			for (const m of (this.#cr?.metrics ?? []).filter(m => m.name === name)) {
				if (m._g && m._g.style.display !== 'none') {
					groups.add(m._g);
				}
			}
		}

		for (const g of groups) {
			g.classList.add('highlighted');
		}

		if (groups.size > 0) {
			this._svg.classList.add('highlighted');
		}
	}

	// Resolve a hintbox row to its series group via the payload binding
	// (name + itemid + dataset index first - the index breaks the tie
	// between clones sharing name AND itemid (compare-mode ghosts,
	// duplicate-name datasets) - then name + itemid, then name). Hidden
	// series (display:none via legend selection) resolve to null - dimming
	// everything around an invisible series reads as a paint error.
	#pinnedRowSeriesGroup(li) {	
		const metrics = this.#cr?.metrics ?? [];
		const m = metrics.find(x => x.name === li.dataset.metric
				&& String(x.itemid) === li.dataset.itemid && String(x.data_set) === li.dataset.index)
			?? metrics.find(x => x.name === li.dataset.metric && String(x.itemid) === li.dataset.itemid)
			?? metrics.find(x => x.name === li.dataset.metric);
		const g = m?._g;

		return (!g || g.style.display === 'none') ? null : g;
	}

	_clearSeriesHighlight() {
		if (!this._svg) {
			return;
		}

		for (const el of this._svg.querySelectorAll('.highlighted')) {
			el.classList.remove('highlighted');
		}

		this._svg.classList.remove('highlighted');
	}

	// Emit the picked series' backing items/hosts so listeners can follow the focus
	// (statustimeline donor shape: RME JSON entries, bare-id collapse for a single item,
	// '000000' retract). The time period stays on the zoom channel - selection sends do
	// not carry _timeperiod, so picking a series never fights an active zoom.
	#broadcastSelection(selected_name) {
		// The broadcast selection mirrors whatever was broadcast last, no
		// matter which control sent it (legend or pinned-hintbox row), so the
		// pinned rows always mark the actual broadcast state.
		if (selected_name !== this.#broadcast_metrics) {
			this.#broadcast_metrics = new Set(selected_name);
		}

		this._markPinnedRows();
		this.#resetPinnedHighlight();
		
		const metrics = this.#cr?.metrics ?? [];
		const selected = metrics.filter(m => selected_name.has(m.name));

		if (selected.length === 0) {
			// Retract once per broadcast episode; an all-visible state that never
			// broadcast stays silent.
			if (this.#last_sel_bcast !== '' && this.#last_sel_bcast !== 'CLEAR') {
				this.#last_sel_bcast = 'CLEAR';

				this.broadcast({
					[CWidgetsData.DATA_TYPE_ITEM_ID]: ['000000'],
					[CWidgetsData.DATA_TYPE_ITEM_IDS]: ['000000'],
					[CWidgetsData.DATA_TYPE_HOST_ID]: ['000000'],
					[CWidgetsData.DATA_TYPE_HOST_IDS]: ['000000']
				});
			}

			return;
		}

		const entries = [];
		const seen = new Set();
		let primary_hostid;

		for (const m of selected) {
			const items = (m.items && m.items.length) ? m.items : (m.itemid ? [m] : []);

			for (const it of items) {
				if (it.itemid == null || seen.has(it.itemid)) {
					continue;
				}

				seen.add(it.itemid);
				entries.push({itemid: String(it.itemid), color: ''});

				if (it.hostid) {
					// First resolved series in legend order is the primary - the host
					// channels carry exactly this one host.
					primary_hostid ??= String(it.hostid);
				}
			}
		}

		if (entries.length === 0) {
			return;
		}

		const signature = entries.map(e => e.itemid).sort().join(',');

		if (signature === this.#last_sel_bcast) {
			return;
		}

		this.#last_sel_bcast = signature;

		const itemid = entries.length === 1 ? entries[0].itemid : JSON.stringify(entries);

		this.broadcast({
			[CWidgetsData.DATA_TYPE_ITEM_ID]: [itemid],
			[CWidgetsData.DATA_TYPE_ITEM_IDS]: [itemid],
			[CWidgetsData.DATA_TYPE_HOST_ID]: primary_hostid
				? [primary_hostid]
				: CWidgetsData.getDefault(CWidgetsData.DATA_TYPE_HOST_ID),
			// Host channels carry the primary host only: multi-element _hostids is a
			// dashboard-wide receiver contract not yet proven across widgets, so a
			// cross-host item pick must not widen the host broadcast.
			[CWidgetsData.DATA_TYPE_HOST_IDS]: primary_hostid
				? [primary_hostid]
				: CWidgetsData.getDefault(CWidgetsData.DATA_TYPE_HOST_IDS)
		});
	}

	_openLegendMenu(metric, cx, cy, anchor_item) {
		this._closeLegendMenu();
		this.#lqPrevFocus = document.activeElement;

		// Dashboard slideshow and widget updates only defer while an element
		// INSIDE the widget carries data-expanded (common.js:1254
		// isUserInteracting()); the menu mounts under body, where that check
		// cannot see it, so the opening legend item carries the marker for the
		// menu's lifetime (including a chained item-configuration modal).
		this.#lqTrigger = anchor_item ?? null;
		this.#lqTrigger?.setAttribute('data-expanded', 'true');

		const C = this.#cr.const;
		const menu = document.createElement('div');
		menu.className = 'rme-legend-menu';
		menu.setAttribute('role', 'menu');
		menu.setAttribute('aria-label', t('Series actions'));

		const head = document.createElement('div');
		head.className = 'rme-legend-menu-head';
		const chip = document.createElement('span');
		chip.className = 'rme-range-inspect-chip';
		chip.style.backgroundColor = '#' + (metric.color || '888888').replace(/^#/, '');
		head.append(chip, metric.name);
		menu.appendChild(head);

		const addAction = (label, fn) => {
			const b = document.createElement('button');
			b.type = 'button';
			b.setAttribute('role', 'menuitem');
			b.textContent = label;
			b.addEventListener('click', () => fn(b));
			menu.appendChild(b);
			return b;
		};

		const flipped = this.#axisFlips.has(metric.data_set);
		const on_right = (metric.axisy === C.GRAPH_YAXIS_SIDE_RIGHT);
		// The flip is per DATA SET (axis assignment is a dataset field);
		// say so when the set fronts more than one drawn series.
		const ds_size = this.#cr.metrics.filter(m => m.data_set === metric.data_set).length;
		const ds_suffix = ds_size > 1 ? ` (${t('%1$s series').replace('%1$s', ds_size)})` : '';
		addAction((flipped
				? t('Restore data set axis')
				: (on_right ? t('Move data set to left axis') : t('Move data set to right axis')))
				+ ds_suffix,
			() => {
				if (this.#axisFlips.has(metric.data_set)) {
					this.#axisFlips.delete(metric.data_set);
				}
				else {
					this.#axisFlips.add(metric.data_set);
				}
				this._closeLegendMenu();
				this._forceUpdate();
			});

		const items = metric.items ?? [];
		const historyUrl = itemid => `history.php?action=showgraph&itemids%5B%5D=${encodeURIComponent(itemid)}`;
		// Core item-configuration modal; the popup action enforces the
		// viewer's permissions server-side. The menu stays up underneath with
		// its dismiss handlers suspended, so closing the modal (X / Esc /
		// Cancel all dispatch dialogue.close) returns to the menu; a submit
		// navigates away and tears the page down anyway.
		const openConfig = (itemid, btn) => {
			const overlay = ZABBIX.PopupManager.open('item.edit', {context: 'host', itemid});

			if (!overlay) {
				return;
			}
			this.#lqModalOpen = true;

			// The menu stays open under the chained modal, so it must not
			// paint over it: drop it just below the dialogue's stacking level
			// for the modal's lifetime, restore on close.
			const dlg = overlay.$dialogue[0];
			const prev_z = this.#lqMenu !== null ? this.#lqMenu.style.zIndex : '';
			if (this.#lqMenu !== null) {
				const dlg_z = parseInt(getComputedStyle(dlg).zIndex, 10);
				this.#lqMenu.style.zIndex = String((Number.isFinite(dlg_z) ? dlg_z : 1000) - 1);
			}

			dlg.addEventListener('dialogue.close', () => {
				this.#lqModalOpen = false;
				if (this.#lqMenu !== null) {
					this.#lqMenu.style.zIndex = prev_z;
					// The overlay stack refocuses its recorded opener AFTER this
					// event (functions.js:489 -> common.js:564 focus restore);
					// defer so this focus call runs last and sticks.
					setTimeout(() => {
						(btn?.isConnected ? btn : this.#lqMenu?.querySelector('button'))?.focus();
					});
				}
			}, {once: true});
		};

		if (items.length === 1 && items[0].itemid !== null) {
			addAction(t('Open item history'), () => {
				window.open(historyUrl(items[0].itemid), '_blank');
				this._closeLegendMenu();
			});
			addAction(t('Configuration'), b => openConfig(items[0].itemid, b));
		}
		else if (items.length > 1) {
			// Many backing items (aggregated data set): searchable, capped
			// list grouped by host - hundreds of items / hosts stay usable.
			const section = document.createElement('div');
			section.className = 'rme-legend-menu-items';

			const search = document.createElement('input');
			search.type = 'search';
			search.placeholder = t('Filter items (host, name, key)');
			search.setAttribute('aria-label', t('Filter items'));
			section.appendChild(search);

			const list = document.createElement('div');
			list.className = 'rme-legend-menu-list';
			section.appendChild(list);

			const foot = document.createElement('div');
			foot.className = 'rme-legend-menu-foot';
			section.appendChild(foot);

			const RENDER_CAP = 200;
			const render = needle => {
				list.textContent = '';
				const q = needle.trim().toLowerCase();
				const match = q === ''
					? items
					: items.filter(it => (it.host + ' ' + it.name + ' ' + it.key).toLowerCase().includes(q));

				let host = null;
				for (const it of match.slice(0, RENDER_CAP)) {
					if (it.host !== host) {
						host = it.host;
						const hd = document.createElement('div');
						hd.className = 'rme-legend-menu-host';
						hd.textContent = host;
						list.appendChild(hd);
					}
					const row = document.createElement('div');
					row.className = 'rme-legend-menu-row';
					const nm = document.createElement('span');
					nm.textContent = it.name;
					nm.title = it.key;
					const hist = document.createElement('button');
					hist.type = 'button';
					hist.textContent = t('History');
					hist.addEventListener('click', () => window.open(historyUrl(it.itemid), '_blank'));
					const cfg = document.createElement('button');
					cfg.type = 'button';
					cfg.textContent = t('Config');
					cfg.addEventListener('click', () => openConfig(it.itemid, cfg));
					row.append(nm, hist, cfg);
					list.appendChild(row);
				}

				const more = match.length - Math.min(match.length, RENDER_CAP);
				const capped = (metric.items_total ?? items.length) - items.length;
				foot.textContent = (more > 0 ? t('%1$s more - refine the filter').replace('%1$s', more) : '')
					+ (capped > 0 ? ` (${t('%1$s items not loaded').replace('%1$s', capped)})` : '');
			};
			search.addEventListener('input', () => render(search.value));
			render('');
			menu.appendChild(section);
		}

		document.body.appendChild(menu);

		const margin = 8;
		menu.style.left = `${Math.max(margin, Math.min(cx, window.innerWidth - menu.offsetWidth - margin))}px`;
		menu.style.top = `${Math.max(margin, Math.min(cy, window.innerHeight - menu.offsetHeight - margin))}px`;

		const focusables = () => [...menu.querySelectorAll('button, input')];
		const onKey = ev => {
			// A chained modal owns the keyboard; Esc there closes the modal
			// only, and dialogue.close brings focus back to the menu.
			if (this.#lqModalOpen) {
				return;
			}
			if (ev.key === 'Escape') {
				ev.stopPropagation();
				this._closeLegendMenu();
				return;
			}
			if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
				const f = focusables();
				const i = f.indexOf(document.activeElement);
				if (i !== -1) {
					ev.preventDefault();
					f[(i + (ev.key === 'ArrowDown' ? 1 : f.length - 1)) % f.length].focus();
				}
			}
		};
		const onDown = ev => {
			if (this.#lqModalOpen) {
				return;
			}
			if (!menu.contains(ev.target)) {
				this._closeLegendMenu();
			}
		};
		document.addEventListener('keydown', onKey, true);
		document.addEventListener('mousedown', onDown, true);
		this.#lqDismiss = () => {
			document.removeEventListener('keydown', onKey, true);
			document.removeEventListener('mousedown', onDown, true);
		};

		this.#lqMenu = menu;
		menu.querySelector('button')?.focus();
	}

	_closeLegendMenu() {
		if (this.#lqMenu === null) {
			return;
		}
		this.#lqDismiss?.();
		this.#lqDismiss = null;
		this.#lqMenu.remove();
		this.#lqMenu = null;
		this.#lqModalOpen = false;
		this.#lqTrigger?.removeAttribute('data-expanded');
		this.#lqTrigger = null;
		if (this.#lqPrevFocus && this.#lqPrevFocus.isConnected) {
			this.#lqPrevFocus.focus();
		}
		this.#lqPrevFocus = null;
	}

	// -------------------------------------------------------------------------
	// Range inspect: shift-drag brushes a time range (no window change) and a
	// floating card reports min / avg / max / p95, slope per day, and the
	// trapezoid time-integral per visible series - client math on the
	// client_render points.
	// -------------------------------------------------------------------------

	_setupRangeInspect() {
		// The svg element is replaced on every server refresh; guard the
		// listener against repeated activate cycles on the SAME svg.
		if (this._svg.__rmeRangeInspect) {
			return;
		}
		this._svg.__rmeRangeInspect = true;

		this._svg.addEventListener('mousedown', e => {
			if (!e.shiftKey || e.button !== 0 || !this.#cr) {
				return;
			}

			const o = jQuery(this._svg).data('options');
			if (!o) {
				return;
			}

			const box = this._svg.getBoundingClientRect();
			const sx = e.clientX - box.left;
			const sy = e.clientY - box.top;
			if (sx < o.dimX || sx > o.dimX + o.dimW || sy < o.dimY || sy > o.dimY + o.dimH) {
				return;
			}

			e.preventDefault();
			e.stopPropagation();
			this._closeRangeInspect();

			// The hintbox must not ride along during the drag; mouseleave is
			// the plugin's own clean teardown, and boxing suppresses re-entry.
			// jQuery maps mouseleave binds to native mouseout, so a dispatched
			// MouseEvent('mouseleave') never reaches the handler - trigger().
			jQuery(this._svg).trigger('mouseleave');
			o.boxing = true;
			this._pauseUpdating();

			const brush = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'rect');
			brush.setAttribute('class', 'rme-range-brush');
			brush.setAttribute('x', sx);
			brush.setAttribute('y', o.dimY);
			brush.setAttribute('width', 0);
			brush.setAttribute('height', o.dimH);
			this._svg.appendChild(brush);
			this.#riBrush = brush;

			const clamp = x => Math.max(o.dimX, Math.min(o.dimX + o.dimW, x));
			const x0 = clamp(sx);
			let x1 = x0;

			const onMove = ev => {
				x1 = clamp(ev.clientX - box.left);
				brush.setAttribute('x', Math.min(x0, x1));
				brush.setAttribute('width', Math.abs(x1 - x0));
			};
			const teardown = () => {
				document.removeEventListener('mousemove', onMove);
				document.removeEventListener('mouseup', onUp);
				document.removeEventListener('keydown', onKey, true);
				this.#riDragHandlers = null;
				o.boxing = false;
				this._resumeUpdating();
			};
			const onKey = ev => {
				if (ev.key === 'Escape') {
					ev.stopPropagation();
					teardown();
					this._closeRangeInspect();
				}
			};
			const onUp = ev => {
				teardown();

				if (Math.abs(x1 - x0) < 3) {
					this._closeRangeInspect();
					return;
				}

				const px2t = x => this.#cr.time_from
					+ (x - o.dimX) / o.dimW * (this.#cr.time_to - this.#cr.time_from);
				this._showRangeInspectCard(px2t(Math.min(x0, x1)), px2t(Math.max(x0, x1)),
					{x: ev.clientX, y: box.top + o.dimY + o.dimH});
			};

			document.addEventListener('mousemove', onMove);
			document.addEventListener('mouseup', onUp);
			document.addEventListener('keydown', onKey, true);
			this.#riDragHandlers = teardown;
		});
	}

	_rangeInspectStats(t1, t2) {
		const base = this.#compare_base;
		const rows = [];

		for (const m of this._visibleMetrics()) {
			if (base !== null && m.data_set >= base) {
				continue; // previous-period ghosts are not real series
			}

			const pts = [];
			for (const part of m.points) {
				for (const p of part) {
					const t = p[0] - m.timeshift;
					if (t >= t1 && t <= t2) {
						// Raw sign: range statistics read like the hintbox, not
						// like the drawn (possibly inverted) geometry.
						pts.push([t, this._metricRawValueAt(m, p)]);
					}
				}
			}

			if (pts.length === 0) {
				rows.push({m, n: 0});
				continue;
			}

			pts.sort((a, b) => a[0] - b[0]);
			const values = pts.map(p => p[1]);
			let sum = 0;
			let min = Infinity;
			let max = -Infinity;
			for (const v of values) {
				sum += v;
				if (v < min) min = v;
				if (v > max) max = v;
			}

			// Core percentile convention (CSvgGraph::drawPercentiles): sorted
			// values, index ceil(p/100 * n) - 1.
			const sorted = [...values].sort((a, b) => a - b);
			const p95 = sorted[Math.max(0, Math.ceil(0.95 * sorted.length) - 1)];

			// Least-squares slope over (t - t0, v), reported per day.
			let slope = null;
			if (pts.length > 1) {
				const t0 = pts[0][0];
				let sx = 0, sy = 0, sxx = 0, sxy = 0;
				for (const [t, v] of pts) {
					const x = t - t0;
					sx += x; sy += v; sxx += x * x; sxy += x * v;
				}
				const den = pts.length * sxx - sx * sx;
				slope = den > 0 ? (pts.length * sxy - sx * sy) / den * 86400 : null;
			}

			// Trapezoid time-integral (value x seconds).
			let integral = 0;
			for (let i = 1; i < pts.length; i++) {
				integral += (pts[i][1] + pts[i - 1][1]) / 2 * (pts[i][0] - pts[i - 1][0]);
			}

			rows.push({m, n: pts.length, min, avg: sum / values.length, max, p95, slope, integral});
		}

		return rows;
	}

	_showRangeInspectCard(t1, t2, anchor) {
		this.#riCard?.remove();
		this.#riPrevFocus = document.activeElement;

		const card = document.createElement('div');
		card.className = 'rme-range-inspect';
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-label', t('Range statistics'));
		card.tabIndex = -1;

		const head = document.createElement('div');
		head.className = 'rme-range-inspect-head';
		const title = document.createElement('span');
		title.textContent = `${CWidgetSvgGraphRME.#fmtTs(t1, true)} - ${CWidgetSvgGraphRME.#fmtTs(t2, true)}`
			+ ` (${this._formatUnits(Math.round(t2 - t1), 's')})`;
		const close = document.createElement('button');
		close.type = 'button';
		close.className = 'rme-range-inspect-close';
		close.setAttribute('aria-label', t('Close'));
		close.textContent = 'x';
		head.append(title, close);
		card.appendChild(head);

		const rows = this._rangeInspectStats(t1, t2);
		const table = document.createElement('table');
		const thead = document.createElement('thead');
		const hr = document.createElement('tr');
		for (const h of ['', t('min'), t('avg'), t('max'), t('p95'), t('slope/d'), t('integral')]) {
			const th = document.createElement('th');
			th.textContent = h;
			hr.appendChild(th);
		}
		thead.appendChild(hr);
		table.appendChild(thead);
		const tbody = document.createElement('tbody');

		for (const r of rows) {
			const tr = document.createElement('tr');
			const name = document.createElement('td');
			const chip = document.createElement('span');
			chip.className = 'rme-range-inspect-chip';
			chip.style.backgroundColor = r.m.color.startsWith('#') ? r.m.color : '#' + r.m.color;
			name.append(chip, r.m.name);
			tr.appendChild(name);

			if (r.n === 0) {
				const td = document.createElement('td');
				td.colSpan = 6;
				td.textContent = t('no samples in range');
				tr.appendChild(td);
			}
			else {
				const u = r.m.units;
				const cells = [
					this._formatUnits(r.min, u),
					this._formatUnits(r.avg, u),
					this._formatUnits(r.max, u),
					this._formatUnits(r.p95, u),
					r.slope === null ? '-' : this._formatUnits(r.slope, u) + '/d',
					this._formatUnits(r.integral, u) + '·s'
				];
				for (const c of cells) {
					const td = document.createElement('td');
					td.textContent = c;
					tr.appendChild(td);
				}
			}
			tbody.appendChild(tr);
		}
		table.appendChild(tbody);
		card.appendChild(table);
		document.body.appendChild(card);

		// Every row is a keyboard stop: focus ring, and the screen reader
		// announces the whole row. Ellipsized names stay ellipsized; the full
		// name is revealed by the core hintbox - hover on the cell for mouse,
		// Enter/Space on the focused row for keyboard (hintbox-static,
		// main.js delegation). The visual ellipsis does not shorten the
		// cell's text in the accessibility tree.
		const esc = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
		for (const tr of tbody.querySelectorAll('tr')) {
			tr.tabIndex = 0;
			const td = tr.querySelector('td:first-child');
			if (td && td.scrollWidth > td.clientWidth) {
				td.dataset.hintbox = '1';
				td.dataset.hintboxStatic = '1';
				td.dataset.hintboxContents = esc(td.textContent);
				td.classList.add('rme-range-inspect-name-clipped');
			}
		}

		// Viewport-clamped placement under the brush end.
		const margin = 8;
		const cw = card.offsetWidth;
		const ch = card.offsetHeight;
		let left = Math.min(anchor.x, window.innerWidth - cw - margin);
		let top = anchor.y + margin;
		if (top + ch > window.innerHeight - margin) {
			top = Math.max(margin, window.innerHeight - ch - margin);
		}
		card.style.left = `${Math.max(margin, Math.round(left))}px`;
		card.style.top = `${Math.round(top)}px`;

		const onKey = ev => {
			if (ev.key === 'Escape') {
				ev.stopPropagation();
				// A static name hint closes first; the card on the next Esc.
				const open = [...card.querySelectorAll('[data-hintbox]')]
					.find(td => td.hintBoxItem !== undefined);
				if (open) {
					hintBox.hideHint(open, true);
					return;
				}
				this._closeRangeInspect();
			}
			else if ((ev.key === 'Enter' || ev.key === ' ') && ev.target instanceof Element
					&& card.contains(ev.target) && ev.target.matches('tr[tabindex]')) {
				// Open the clipped-name hint from the focused row.
				const td = ev.target.querySelector('[data-hintbox]');
				if (td) {
					ev.preventDefault();
					jQuery(td).trigger(jQuery.Event('keydown', {key: 'Enter'}));
				}
			}
		};
		const onDown = ev => {
			if (!card.contains(ev.target)) {
				this._closeRangeInspect();
			}
		};
		document.addEventListener('keydown', onKey, true);
		document.addEventListener('mousedown', onDown, true);
		close.addEventListener('click', () => this._closeRangeInspect());
		this.#riDismissHandlers = () => {
			document.removeEventListener('keydown', onKey, true);
			document.removeEventListener('mousedown', onDown, true);
		};

		this.#riCard = card;
		// Trap Tab inside the open card (same core helper the static
		// hintboxes use); Esc/outside-click close and restore focus.
		Focuser.containFocus(card);
		card.focus();
	}

	_closeRangeInspect() {
		this.#riDragHandlers?.();
		this.#riDismissHandlers?.();
		this.#riDismissHandlers = null;
		this.#riBrush?.remove();
		this.#riBrush = null;

		if (this.#riCard !== null) {
			// The card's Esc handler stops propagation, so an open name hint
			// would outlive its cell - hide them before removal.
			for (const td of this.#riCard.querySelectorAll('[data-hintbox]')) {
				hintBox.hideHint(td, true);
			}
			this.#riCard.remove();
			this.#riCard = null;
			if (this.#riPrevFocus && this.#riPrevFocus.isConnected) {
				this.#riPrevFocus.focus();
			}
			this.#riPrevFocus = null;
		}
	}

	onClearContents() {
		if (this._has_contents) {
			this._deactivateGraph();
			this._has_contents = false;
		}
	}

	hasPadding() {
		return true;
	}

	getActionsContextMenu({can_copy_widget, can_paste_widget}) {
		const menu = super.getActionsContextMenu({can_copy_widget, can_paste_widget});
		if (this.isEditMode()) {
			return menu;
		}

		let menu_actions = null;
		for (const search_menu_actions of menu) {
			if ('label' in search_menu_actions && search_menu_actions.label === t('Actions')) {
				menu_actions = search_menu_actions;
				break;
			}
		}

		if (menu_actions === null) {
			menu_actions = {label: t('Actions'), items: []};
			menu.unshift(menu_actions);
		}

		menu_actions.items.push({
			label: t('Download image'),
			disabled: !this._has_contents,
			clickCallback: () => {
				downloadSvgImage(this._svg, 'image.png', '.svg-graph-legend');
			}
		});

		menu_actions.items.push({
			label: t('Copy image to clipboard'),
			disabled: !this._has_contents,
			clickCallback: () => this._copyGraphImage()
		});

		menu_actions.items.push({
			label: t('View data'),
			disabled: !this._has_contents || !this.#cr?.metrics?.length,
			clickCallback: () => this._openDataDialog()
		});

		menu_actions.items.push({
			label: t('Download CSV'),
			disabled: !this._has_contents || !this.#cr?.metrics?.length,
			clickCallback: () => this._downloadSeries('csv')
		});

		menu_actions.items.push({
			label: t('Download JSON'),
			disabled: !this._has_contents || !this.#cr?.metrics?.length,
			clickCallback: () => this._downloadSeries('json')
		});

		return menu;
	}

	// Rasterize the graph (svg + legend) and place a PNG on the clipboard.
	// The clone/style/serialize steps are the canonical downloadSvgImage
	// rasterization (functions.js:719), parameterized for a clipboard sink
	// instead of an <a download>; outcomes are announced for screen readers.
	/**
	 * Serializable snapshot of the graph + legend for rasterization
	 * (downloadSvgImage pattern, functions.js:719, with two fixes: rules are
	 * collected from EVERY same-origin stylesheet - the RME legend rules live
	 * in the module stylesheet, not in styleSheets[0] - and the legend clone
	 * is wrapped in the widget-type class so widget-scoped legend rules keep
	 * matching inside the detached markup).
	 */
	_buildGraphImageSvg() {
		const $dom_node = jQuery(this._svg);
		const labels = $dom_node.next('.svg-graph-legend');
		const $clone = $dom_node.clone();
		const $container = $dom_node.closest('.dashboard-grid-widget-contents');
		const style = document.createElementNS('http://www.w3.org/1999/xhtml', 'style');
		const labels_height = labels.length
			? labels.height() + Math.max(0, parseFloat(getComputedStyle(labels[0]).top) || 0)
			: 0;

		const css_rules = [];
		for (const sheet of document.styleSheets) {
			let rules = null;
			try {
				rules = sheet.cssRules;
			} catch (e) {
				continue; // cross-origin sheet
			}
			for (const rule of rules) {
				if (rule.selectorText && /\.svg-|\.rme-/.test(rule.selectorText)) {
					css_rules.push(rule.cssText);
				}
			}
		}
		style.innerText = css_rules.join('');

		jQuery.map(['background-color', 'font-family', 'font-size', 'color'], key => {
			if ($clone.css(key) === '') {
				$clone.css(key, $container.css(key));
			}
		});

		const width = $dom_node.width();
		const height = $dom_node.height() + labels_height;

		const $labels_clone = jQuery(document.createElementNS('http://www.w3.org/2000/svg', 'foreignObject'))
			.attr({x: 0, y: height - labels_height, width, height: labels_height})
			.append(jQuery(document.createElementNS('http://www.w3.org/1999/xhtml', 'div'))
				.attr('class', 'dashboard-widget-svggraph-rme')
				.css('background-color', $container.css('background-color'))
				.append(style)
				.append(labels.clone())
			);

		$clone.attr('height', height + 'px').append($labels_clone);

		return {
			svg_text: new XMLSerializer().serializeToString($clone[0]),
			width,
			height
		};
	}

	_copyGraphImage() {
		const {svg_text, width, height} = this._buildGraphImageSvg();
		const canvas = document.createElement('canvas');
		const image = new Image();

		canvas.width = width;
		canvas.height = height;
		const context2d = canvas.getContext('2d');

		image.onload = () => {
			context2d.drawImage(image, 0, 0);
			canvas.toBlob(blob => {
				if (blob === null || !navigator.clipboard?.write || typeof ClipboardItem === 'undefined') {
					this._announceToScreenReader(t('Copy image is not available in this browser'));
					return;
				}
				navigator.clipboard.write([new ClipboardItem({'image/png': blob})])
					.then(() => this._announceToScreenReader(t('Image copied to clipboard')))
					.catch(() => this._announceToScreenReader(t('Copy image failed: clipboard permission denied')));
			}, 'image/png');
		};

		image.src = 'data:image/svg+xml;utf8,' + svg_text.replace(/#/g, '%23');
	}

	/**
	 * Export the DRAWN series - the client_render payload: post-aggregation,
	 * post-multiplier, exactly what is on screen (hidden lines included).
	 * Timestamps ship as epoch seconds plus ISO-8601 UTC, so files are
	 * unambiguous for downstream tools regardless of the viewer's timezone.
	 */
	_downloadSeries(format) {
		const cr = this.#cr;

		if (!cr?.metrics?.length) {
			return;
		}

		const iso = clock => new Date(clock * 1000).toISOString();
		let blob;

		if (format === 'csv') {
			// RFC 4180: quote fields containing comma/quote/newline, double
			// embedded quotes, CRLF line ends.
			const esc = value => {
				value = String(value ?? '');
				return /[",\r\n]/.test(value) ? '"' + value.replace(/"/g, '""') + '"' : value;
			};
			const lines = ['metric,units,clock,time_utc,value,min,max'];

			for (const metric of cr.metrics) {
				for (const part of metric.points) {
					for (const [clock, value, min, max] of part) {
						const f = this._rawPointFields(metric, value, min, max);
						lines.push([esc(metric.name), esc(metric.units), clock, iso(clock), f.value,
							f.min ?? '', f.max ?? ''
						].join(','));
					}
				}
			}

			blob = new Blob([lines.join('\r\n') + '\r\n'], {type: 'text/csv;charset=utf-8'});
		}
		else {
			blob = new Blob([this._seriesJsonString()], {type: 'application/json'});
		}

		const link = document.createElement('a');
		link.href = URL.createObjectURL(blob);
		link.download = `graph_${cr.time_from}_${cr.time_to}.${format}`;
		document.body.appendChild(link);
		link.click();
		link.remove();
		URL.revokeObjectURL(link.href);
	}

	// One source of truth for the JSON shape: the download and the "View data"
	// dialog must stay byte-identical.
	_seriesJsonString() {
		const cr = this.#cr;
		const iso = clock => new Date(clock * 1000).toISOString();

		return JSON.stringify({
			time_from: cr.time_from,
			time_to: cr.time_to,
			metrics: cr.metrics.map(metric => ({
				name: metric.name,
				units: metric.units,
				points: metric.points.flatMap(part => part.map(([clock, value, min, max]) => ({
					clock,
					time_utc: iso(clock),
					...this._rawPointFields(metric, value, min, max)
				})))
			}))
		}, null, 1);
	}

	/**
	 * "View data" dialog: the drawn series in-UI, as a table or the exact JSON
	 * the download produces. Core overlayDialogue (focus trap, Esc, focus
	 * return to the trigger) with the histogram module's footer idioms.
	 * Timestamps are epoch + ISO-8601 UTC to match the export files
	 * byte-for-byte (deliberate deviation from the profile-tz display rule).
	 */
	_openDataDialog() {
		const cr = this.#cr;

		if (!cr?.metrics?.length) {
			return;
		}

		const uid = `rme-gdd-${Math.random().toString(36).slice(2, 8)}`;
		const iso = clock => new Date(clock * 1000).toISOString();

		// Dashboard slideshow and widget updates only defer while an element
		// INSIDE the widget carries data-expanded (common.js:1254
		// isUserInteracting()); the modal mounts under body, where that check
		// cannot see it, so the opening element carries the marker instead.
		const trigger = this._container?.querySelector('button.js-widget-action');
		trigger?.setAttribute('data-expanded', 'true');

		const content = document.createElement('div');
		content.className = 'rme-graph-datadlg';

		// View toggle (core radio-list-control idiom) + metric filter.
		const controls = document.createElement('div');
		controls.className = 'rme-graph-datadlg-controls';

		const toggle = document.createElement('ul');
		toggle.className = 'radio-list-control';
		toggle.setAttribute('role', 'radiogroup');
		toggle.setAttribute('aria-label', t('View data'));

		for (const [value, label] of [['table', t('Table')], ['json', t('JSON')]]) {
			const li = document.createElement('li');
			const input = document.createElement('input');
			input.type = 'radio';
			input.name = `${uid}-view`;
			input.id = `${uid}-view-${value}`;
			input.value = value;
			input.checked = value === 'table';
			const lbl = document.createElement('label');
			lbl.setAttribute('for', input.id);
			lbl.textContent = label;
			li.append(input, lbl);
			toggle.appendChild(li);
		}

		const metric_select = document.createElement('z-select');
		metric_select.setAttribute('aria-label', t('Metric'));
		controls.append(toggle, metric_select);

		// Table view: sticky header, sortable columns (core list-table idiom -
		// btn-link headers with the arrow-up/arrow-down triangles RME Table
		// uses), and WINDOWED rendering: only the visible slice plus overscan
		// exists in the DOM (spacer-row idiom from the histogram module's
		// windowed data table), so fleet-sized exports stay cheap.
		const table_wrap = document.createElement('div');
		table_wrap.className = 'rme-graph-datadlg-table';

		const table = document.createElement('table');
		table.className = 'list-table';

		const columns = [
			{key: 'name', label: t('Metric'), text: true, width: '26%'},
			{key: 'units', label: t('Units'), text: true, width: '7%'},
			{key: 'clock', label: t('Clock'), width: '9%'},
			{key: 'iso', label: t('Time (UTC)'), clock: true, width: '17%'},
			{key: 'value', label: t('Value'), width: '15%'},
			{key: 'min', label: t('min'), width: '13%'},
			{key: 'max', label: t('max'), width: '13%'}
		];

		// Fixed layout + colgroup: column widths must not re-negotiate as the
		// window re-renders on scroll/sort (cells ellipsize; full text in the
		// title attribute, full precision in the exports).
		const colgroup = document.createElement('colgroup');

		for (const col of columns) {
			const c = document.createElement('col');
			c.style.width = col.width;
			colgroup.appendChild(c);
		}
		table.appendChild(colgroup);

		const thead = table.createTHead();
		const hrow = thead.insertRow();
		const sort = {key: null, dir: 1};
		const ths = new Map();

		for (const col of columns) {
			const th = document.createElement('th');
			th.scope = 'col';
			th.setAttribute('aria-sort', 'none');
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'btn-link';
			btn.textContent = col.label;
			btn.addEventListener('click', () => {
				if (sort.key === col.key) {
					sort.dir = -sort.dir;
				}
				else {
					sort.key = col.key;
					sort.dir = 1;
				}
				buildRows();
			});
			th.appendChild(btn);
			ths.set(col.key, th);
			hrow.appendChild(th);
		}

		const tbody = table.createTBody();
		const note = document.createElement('div');
		note.className = 'rme-graph-datadlg-note';
		note.setAttribute('role', 'status');
		table_wrap.append(table);

		let rows = [];
		const OVERSCAN = 20;
		let row_h = 24;
		let win = {first: -1, count: -1};

		const renderWindow = (force = false) => {
			const visible = Math.ceil(table_wrap.clientHeight / row_h) || 20;
			const first = Math.max(0, Math.floor(table_wrap.scrollTop / row_h) - OVERSCAN);
			const count = Math.max(0, Math.min(rows.length - first, visible + 2 * OVERSCAN));

			if (!force && first === win.first && count === win.count) {
				return;
			}
			win = {first, count};

			tbody.textContent = '';
			const frag = document.createDocumentFragment();

			const spacer = height => {
				const tr = document.createElement('tr');
				const td = document.createElement('td');
				td.colSpan = columns.length;
				td.style.cssText = `height:${height}px;padding:0;border:0`;
				tr.appendChild(td);
				return tr;
			};

			if (first > 0) {
				frag.appendChild(spacer(first * row_h));
			}

			for (const row of rows.slice(first, first + count)) {
				const tr = document.createElement('tr');
				for (const col of columns) {
					const td = document.createElement('td');
					const value = row[col.key];
					td.textContent = value === null ? '' : value;
					td.title = td.textContent;
					tr.appendChild(td);
				}
				frag.appendChild(tr);
			}

			if (rows.length - first - count > 0) {
				frag.appendChild(spacer((rows.length - first - count) * row_h));
			}
			tbody.appendChild(frag);

			// Correct the row-height estimate from a real row once (histogram
			// windowed-table idiom); stabilizes after one pass.
			const sample = tbody.querySelector('tr:nth-child(2)') ?? tbody.firstElementChild;
			const h = sample?.getBoundingClientRect().height ?? 0;

			if (h > 1 && Math.abs(h - row_h) > 0.5) {
				row_h = h;
				renderWindow(true);
			}
		};

		let scroll_raf = null;
		table_wrap.addEventListener('scroll', () => {
			if (scroll_raf !== null) {
				return;
			}
			scroll_raf = requestAnimationFrame(() => {
				scroll_raf = null;
				renderWindow();
			});
		}, {passive: true});

		const buildRows = () => {
			const filter = metric_select.value;
			rows = [];

			cr.metrics.forEach((metric, index) => {
				if (filter !== '-1' && String(index) !== filter) {
					return;
				}
				for (const part of metric.points) {
					for (const [clock, value, min, max] of part) {
						rows.push({name: metric.name, units: metric.units, clock, iso: iso(clock),
							...this._rawPointFields(metric, value, min, max)
						});
					}
				}
			});

			if (sort.key !== null) {
				const key = sort.key === 'iso' ? 'clock' : sort.key;
				const is_text = columns.find(c => c.key === sort.key).text === true;

				rows.sort((a, b) => {
					if (is_text) {
						return sort.dir * CWidgetSvgGraphRME.#natCasecmp(a[key], b[key]);
					}
					const av = a[key];
					const bv = b[key];
					// Rows without a value sort last either way.
					if (av === null) return bv === null ? 0 : 1;
					if (bv === null) return -1;
					return sort.dir * (av - bv);
				});
			}

			for (const [key, th] of ths) {
				const active = key === sort.key;
				th.setAttribute('aria-sort', active ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none');
				th.querySelector('.arrow-up, .arrow-down')?.remove();

				if (active) {
					const arrow = document.createElement('span');
					arrow.className = sort.dir === 1 ? 'arrow-up' : 'arrow-down';
					th.querySelector('button').appendChild(arrow);
				}
			}

			note.textContent = t('%1$s rows').replace('%1$s', rows.length);
			win = {first: -1, count: -1};
			table_wrap.scrollTop = 0;
			renderWindow(true);
		};

		// JSON view (lazy: built on first switch).
		const json_pre = document.createElement('pre');
		json_pre.className = 'rme-graph-datadlg-json';
		json_pre.hidden = true;
		json_pre.tabIndex = 0;
		json_pre.setAttribute('aria-label', t('JSON'));

		content.append(controls, table_wrap, note, json_pre);

		metric_select.addOption({value: -1, label: t('All metrics')});
		cr.metrics.forEach((metric, index) => metric_select.addOption({value: index, label: metric.name}));
		metric_select.value = '-1';
		metric_select.addEventListener('change', buildRows);

		toggle.addEventListener('change', () => {
			const json_view = toggle.querySelector('input:checked').value === 'json';

			if (json_view && json_pre.textContent === '') {
				json_pre.textContent = this._seriesJsonString();
			}
			json_pre.hidden = !json_view;
			table_wrap.hidden = json_view;
			note.hidden = json_view;
			metric_select.style.visibility = json_view ? 'hidden' : '';
			if (!json_view) {
				renderWindow(true);
			}
		});

		buildRows();

		// Post-action spinner undo for keepOpen footer buttons (histogram
		// idiom: core pre-applies is-loading; synchronous actions finish in
		// milliseconds and the dialog stays open, so undo it before paint).
		const undoSpinner = () => {
			const dlg = overlays_stack?.getById?.(uid)?.$dialogue?.[0];
			for (const b of dlg?.querySelectorAll('.overlay-dialogue-footer button') ?? []) {
				b.classList.remove('is-loading');
				b.disabled = false;
			}
		};

		overlayDialogue({
			title: t('View data'),
			class: 'modal-popup',
			content: content,
			buttons: [
				{
					title: t('Copy JSON'),
					class: 'btn-alt',
					keepOpen: true,
					action: () => {
						try {
							navigator.clipboard?.writeText(this._seriesJsonString());
							this._announceToScreenReader(t('Copied to clipboard'));

							// Visible confirmation: core good-message box,
							// auto-dismissed.
							content.querySelector('.msg-good')?.remove();
							const box = typeof makeMessageBox === 'function'
								? makeMessageBox('good', [], t('Copied to clipboard'), false, false)[0]
								: Object.assign(document.createElement('output'),
									{className: 'msg-good', textContent: t('Copied to clipboard')});

							content.prepend(box);
							setTimeout(() => box.remove(), 2000);
						}
						finally {
							undoSpinner();
						}
						return false;
					}
				},
				{
					title: t('Download CSV'),
					class: 'btn-alt',
					keepOpen: true,
					action: () => {
						try {
							this._downloadSeries('csv');
						}
						finally {
							undoSpinner();
						}
						return false;
					}
				},
				{
					title: t('Download JSON'),
					class: 'btn-alt',
					keepOpen: true,
					action: () => {
						try {
							this._downloadSeries('json');
						}
						finally {
							undoSpinner();
						}
						return false;
					}
				},
				{
					title: t('Close'),
					class: 'btn-alt',
					cancel: true,
					focused: true,
					action: () => true
				}
			]
		}, {
			dialogueid: uid,
			trigger_element: trigger ?? undefined,
			position: Overlay.prototype.POSITION_CENTER
		});

		// X, Esc and Close all dispatch dialogue.close; drop the marker there,
		// before any resume of the update cycle.
		const dlg = overlays_stack?.getById?.(uid)?.$dialogue?.[0];
		dlg?.addEventListener('dialogue.close', () => {
			trigger?.removeAttribute('data-expanded');
		});
	}

	// Overlays double or triple per-series ink; past this many visible series
	// they read as noise, so the panel group disables with the reason shown.
	static OVERLAY_MAX_SERIES = 3;

	// Forecast overlay: fraction of the window fitted; the remainder carries
	// the drawn prediction (the canvas cannot extend past the window, so the
	// horizon lives inside it and the prediction overlays any actuals there).
	// Engine toggle for comparisons, like RMECSvgGraphHelper::CLIENT_STACKING:
	// true = client redraws thin dense parts down to the canvas width with
	// LTTB (largest-triangle-three-buckets, real samples retained); false =
	// draw every sample. Flip + rsync to compare.
	static LTTB_DOWNSAMPLING = true;

	// Engine toggle, like LTTB_DOWNSAMPLING: true = log axes use the ports of
	// the server's logarithmic scale (extremes, rows, value mapping from
	// graphs.inc.php) so a client repaint matches a server render, including
	// negative and mixed-sign data; false = legacy d3.scaleLog() with
	// heuristic decade ticks (positive data only). Flip + rsync to compare.
	static CORE_LOG_SCALE = true;

	static FORECAST_FIT_FRACTION = 0.75;

	// Forecast boundary: 75% of the window, or the last sample when the data
	// ends earlier (future-dated windows). The prediction then starts where
	// the data stops and runs adjacent to it, instead of floating detached
	// in the window's right quarter.
	static _forecastFitEnd(pts, t0, t1) {
		const data_end = pts.reduce((m, p) => (p[0] > m ? p[0] : m), -Infinity);
		return Math.min(isFinite(data_end) ? data_end : t1,
			t0 + (t1 - t0) * CWidgetSvgGraphRME.FORECAST_FIT_FRACTION);
	}

	/**
	 * Metrics the analytics overlays apply to: visible (not legend-hidden),
	 * non-stacked, non-ghost series with at least 5 drawn points, on either
	 * axis (each maps through its own axis scale). Legend isolation therefore
	 * ENABLES overlays on busy graphs - hiding series removes them from this
	 * set. The series cap is GLOBAL across both axes: overlays multiply
	 * per-series ink on the one shared canvas.
	 */
	_overlayEligibleMetrics() {
		const cr = this.#cr;

		if (!cr) {
			return [];
		}

		return cr.metrics.filter(m => (m.stacked ?? 0) == 0
			&& (this.#compare_base === null || m.data_set < this.#compare_base)
			&& m._g && m._g.isConnected && getComputedStyle(m._g).display !== 'none'
			&& m.points.reduce((n, p) => n + p.length, 0) >= 5
		);
	}

	// Rolling mean ± 2σ (sample) band bounds over [clock, value] points:
	// centered window ~n/10 within 5..50. Shared by the draw pass and the
	// axis-domain pass so the drawn band and the scale always agree.
	_overlayBandBounds(pts) {
		const win = Math.max(5, Math.min(50, Math.round(pts.length / 10)));
		const half = Math.floor(win / 2);
		const n = pts.length;

		// One pass via prefix sums. Values are centered on the series mean
		// first: variance is shift-invariant, and the centered sum-of-squares
		// difference stays well-conditioned for large-magnitude values
		// (raw v² would lose the spread to float truncation).
		let c = 0;
		for (const p of pts) {
			c += p[1];
		}
		c /= n;

		const sums = new Float64Array(n + 1);
		const sqsums = new Float64Array(n + 1);
		for (let i = 0; i < n; i++) {
			const v = pts[i][1] - c;
			sums[i + 1] = sums[i] + v;
			sqsums[i + 1] = sqsums[i] + v * v;
		}

		const upper = [];
		const lower = [];
		for (let i = 0; i < n; i++) {
			const a = Math.max(0, i - half);
			const b = Math.min(n, i + half + 1);
			const len = b - a;
			const sum = sums[b] - sums[a];
			const mean = c + sum / len;
			const variance = len > 1
				? Math.max(0, (sqsums[b] - sqsums[a]) - sum * sum / len) / (len - 1)
				: 0;
			const sd2 = 2 * Math.sqrt(variance);
			upper.push([pts[i][0], mean + sd2]);
			lower.push([pts[i][0], mean - sd2]);
		}

		return {upper, lower};
	}

	// Least-squares fit over [clock, value]; returns value-at-clock, or null
	// when degenerate. Clocks centered to keep the arithmetic well-conditioned.
	_overlayTrendFit(pts) {
		const n = pts.length;
		const cx = pts.reduce((s, p) => s + p[0], 0) / n;
		const cy = pts.reduce((s, p) => s + p[1], 0) / n;
		let sxx = 0;
		let sxy = 0;

		for (const [clock, value] of pts) {
			sxx += (clock - cx) ** 2;
			sxy += (clock - cx) * (value - cy);
		}

		if (sxx <= 0) {
			return null;
		}

		const slope = sxy / sxx;
		return clock => cy + slope * (clock - cx);
	}

	// Forecast fit: least squares over the samples up to the fit boundary
	// (_forecastFitEnd: 75% of the window, or the last sample when data ends
	// earlier). The canvas cannot extend past the window, so the prediction
	// draws from the boundary to the window end over actuals when data
	// covers the window, into the empty future otherwise.
	// se(t) is the standard OLS prediction-interval term
	// σ·sqrt(1 + 1/n + (t - x̄)² / Sxx) with σ² the residual variance of the
	// fit, so the cone widens with distance from the fitted data.
	_overlayForecastFit(pts, fit_end) {
		const fit = pts.filter(p => p[0] <= fit_end);
		const n = fit.length;

		if (n < 5) {
			return null;
		}

		const cx = fit.reduce((s, p) => s + p[0], 0) / n;
		const cy = fit.reduce((s, p) => s + p[1], 0) / n;
		let sxx = 0;
		let sxy = 0;
		for (const [clock, value] of fit) {
			sxx += (clock - cx) ** 2;
			sxy += (clock - cx) * (value - cy);
		}

		if (sxx <= 0) {
			return null;
		}

		const slope = sxy / sxx;
		const at = clock => cy + slope * (clock - cx);

		let ss_res = 0;
		for (const [clock, value] of fit) {
			ss_res += (value - at(clock)) ** 2;
		}
		const sigma = n > 2 ? Math.sqrt(ss_res / (n - 2)) : 0;
		const se = clock => sigma * Math.sqrt(1 + 1 / n + ((clock - cx) ** 2) / sxx);

		return {at, se};
	}

	/**
	 * Value extents of the active overlays for ONE axis side, across the
	 * metrics the MODEL says are visible (the DOM is not yet updated when the
	 * Y domain is computed). The series cap is applied to the eligible set of
	 * BOTH axes first - past the cap nothing draws, so nothing may extend
	 * either axis. Null when overlays are off, over the cap, or the side has
	 * no extent.
	 */
	_overlayExtents(sideKey) {
		if (this.#overlayMode === 'off' || !this.#cr) {
			return null;
		}

		const vis = new Set(this._visibleMetrics());
		const eligible = this.#cr.metrics.filter(m => (m.stacked ?? 0) == 0
			&& (this.#compare_base === null || m.data_set < this.#compare_base)
			&& vis.has(m)
			&& m.points.reduce((n, p) => n + p.length, 0) >= 5
		);

		if (!eligible.length || eligible.length > CWidgetSvgGraphRME.OVERLAY_MAX_SERIES) {
			return null;
		}

		const C = this.#cr.const;
		const side = (sideKey === 'right') ? C.GRAPH_YAXIS_SIDE_RIGHT : C.GRAPH_YAXIS_SIDE_LEFT;

		let lo = null;
		let hi = null;
		const upd = v => {
			if (!isFinite(v)) return;
			if (lo === null || v < lo) lo = v;
			if (hi === null || v > hi) hi = v;
		};

		for (const metric of eligible.filter(m => (m.axisy ?? 0) == side)) {
			const pts = metric.points.flat().map(([clock, value]) => [Number(clock), Number(value)]);

			if ((this.#overlayMode === 'band' || this.#overlayMode === 'both') && pts.length >= 5) {
				const {upper, lower} = this._overlayBandBounds(pts);
				for (const [, v] of upper) upd(v);
				for (const [, v] of lower) upd(v);
			}

			if ((this.#overlayMode === 'trend' || this.#overlayMode === 'both') && pts.length >= 2) {
				const at = this._overlayTrendFit(pts);
				if (at !== null) {
					upd(at(Number(this.#cr.time_from)));
					upd(at(Number(this.#cr.time_to)));
				}
			}

			if (this.#overlayMode === 'forecast') {
				const t0 = Number(this.#cr.time_from);
				const t1 = Number(this.#cr.time_to);
				const fit_end = CWidgetSvgGraphRME._forecastFitEnd(pts, t0, t1);
				const f = this._overlayForecastFit(pts, fit_end);
				if (f !== null) {
					// Cone extremes sit at the span ends (linear center ± a
					// monotone-widening se).
					upd(f.at(fit_end) - 2 * f.se(fit_end));
					upd(f.at(fit_end) + 2 * f.se(fit_end));
					upd(f.at(t1) - 2 * f.se(t1));
					upd(f.at(t1) + 2 * f.se(t1));
				}
			}
		}

		return (lo === null) ? null : [lo, hi];
	}

	/**
	 * Analytics overlays (client-only, computed from the DRAWN points):
	 * least-squares trend line and centered rolling mean ± 2σ band, per
	 * eligible series. On a free axis the overlay extents participate in the
	 * Y auto-scale (see _computeYDomain), so nothing clamps; against a fixed
	 * axis min/max, outlier clipping, or a log axis the overlay is CUT at the
	 * boundary - the fill pins to the edge but the bound strokes stop where
	 * they leave the view, so truncation never reads as a flat bound.
	 * Dotted stroke / dashed band edge are the non-color distinctions.
	 */
	_drawOverlays() {
		this._svg?.querySelector('.rme-overlays')?.remove();
		this.#overlayHint = [];

		if (this.#overlayMode === 'off') {
			return;
		}

		const cr = this.#cr;
		const dims = this._svg_options?.dims;

		if (!cr || !dims) {
			return;
		}

		const eligible = this._overlayEligibleMetrics();

		if (!eligible.length || eligible.length > CWidgetSvgGraphRME.OVERLAY_MAX_SERIES) {
			return;
		}

		const range = Number(cr.time_to) - Number(cr.time_from);
		const x = clock => dims.x + (clock - cr.time_from) / range * dims.w;
		// Pixel clamp to the canvas in both regimes (band edges may exceed the
		// axis domain legitimately - they pin to the edge like clipped data).
		const clampY = px => Math.max(dims.y, Math.min(dims.y + dims.h, px));

		// Per-side value mapping: the pass-active client scale when one is on
		// screen, else the server-resolved domain. Null when the side cannot
		// map (no domain, or a log axis with a non-positive floor in the
		// server regime) - that side's metrics draw no overlay.
		const side_map = sideKey => {
			const scale = (sideKey === 'right') ? this.#clientYRight : this.#clientYLeft;

			if (scale !== null) {
				const d = scale.domain();
				const dlo = Math.min(d[0], d[1]);
				const dhi = Math.max(d[0], d[1]);
				return {dlo, dhi, y: value => clampY(scale(value))};
			}

			const dom = (sideKey === 'right') ? cr.right_domain : cr.left_domain;
			const is_log = cr.axes?.[sideKey]?.scale === cr.const?.SVG_GRAPH_AXIS_SCALE_LOGARITHMIC;

			if (!dom || dom.max <= dom.min || (is_log && dom.min <= 0)) {
				return null;
			}

			const y = value => {
				const frac = is_log
					? (Math.log(value) - Math.log(dom.min)) / (Math.log(dom.max) - Math.log(dom.min))
					: (value - dom.min) / (dom.max - dom.min);
				return dims.y + dims.h * (1 - Math.max(0, Math.min(1, frac)));
			};
			return {dlo: dom.min, dhi: dom.max, y};
		};
		const side_maps = {left: side_map('left'), right: side_map('right')};

		const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
		g.setAttribute('class', 'rme-overlays');
		g.setAttribute('aria-hidden', 'true');

		// Trend readout chips are measured with getBBox(), which needs the
		// node in the document - collect specs here, place after append.
		const chip_specs = [];

		for (const metric of eligible) {
			const m_map = ((metric.axisy ?? 0) == cr.const.GRAPH_YAXIS_SIDE_RIGHT)
				? side_maps.right
				: side_maps.left;

			if (m_map === null) {
				continue;
			}

			// Out-of-view is a DOMAIN test (the client scale may be clamped
			// under outlier clipping, so the pixel alone cannot tell).
			const {dlo, dhi, y} = m_map;
			const vout = value => value < dlo || value > dhi;

			const pts = metric.points.flat().map(([clock, value]) => [Number(clock), Number(value)]);
			const color = `#${(metric.color || '888888').replace(/^#/, '')}`;
			// invert rides along so the readout rows can restore the raw sign;
			// the drawn overlay geometry stays in drawn (negated) space.
			const ov_entry = {name: metric.name, units: metric.units, color, invert: metric.invert === 1, kinds: {}};

			if ((this.#overlayMode === 'trend' || this.#overlayMode === 'both') && pts.length >= 2) {
				const at = this._overlayTrendFit(pts);

				if (at !== null) {
					// Clip the fitted line to the visible value range instead
					// of letting a clamped endpoint bend it flat at the edge.
					const t0 = Number(cr.time_from);
					const t1 = Number(cr.time_to);
					const v0 = at(t0);
					const v1 = at(t1);
					let c0 = t0;
					let c1 = t1;
					const cross = bound => (v1 === v0) ? null : t0 + (t1 - t0) * (bound - v0) / (v1 - v0);

					if (!(vout(v0) && vout(v1) && ((v0 < dlo && v1 < dlo) || (v0 > dhi && v1 > dhi)))) {
						if (vout(v0)) c0 = cross(v0 < dlo ? dlo : dhi) ?? t0;
						if (vout(v1)) c1 = cross(v1 < dlo ? dlo : dhi) ?? t1;
						const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
						line.setAttribute('class', 'rme-overlay-trend');
						line.setAttribute('x1', x(c0));
						line.setAttribute('y1', y(at(c0)));
						line.setAttribute('x2', x(c1));
						line.setAttribute('y2', y(at(c1)));
						line.setAttribute('stroke', color);
						g.appendChild(line);

						// Readout: slope as %/day of the fitted level (falls
						// back to units/day around zero) + R² of the fit.
						const slope = (v1 - v0) / (t1 - t0);
						const level = at((t0 + t1) / 2);
						const mean = pts.reduce((s, p) => s + p[1], 0) / pts.length;
						let ss_res = 0;
						let ss_tot = 0;
						for (const [pc, pv] of pts) {
							ss_res += (pv - at(pc)) ** 2;
							ss_tot += (pv - mean) ** 2;
						}
						const r2 = ss_tot > 0 ? Math.max(0, 1 - ss_res / ss_tot) : 1;
						const per_day = slope * 86400;
						// The chip stays plain: direction arrow + rate. Fit
						// detail (R², value under the cursor) lives in the
						// hintbox overlay rows.
						// Direction reads in raw sign for inverted series.
						const per_day_raw = metric.invert === 1 ? -per_day : per_day;
						const arrow = per_day_raw > 0 ? '↗' : (per_day_raw < 0 ? '↘' : '→');
						const rate_txt = Math.abs(level) > 1e-12
							? `${Math.abs(per_day / Math.abs(level) * 100).toFixed(1)}%/d`
							: `${this._formatUnits(Math.abs(per_day), metric.units)}/d`;
						chip_specs.push({
							x: x(c1),
							y: y(at(c1)),
							text: `${arrow} ${rate_txt}`,
							color
						});
						ov_entry.kinds.trend = {at, per_day, level, r2};
					}
				}
			}

			if (this.#overlayMode === 'pband' && pts.length >= 5) {
				// Window percentiles, core convention (ceil(p/100·n) - 1 on
				// the sorted values). Bounds always lie inside the data range,
				// so they never extend the axis - draw only what is in view.
				const sorted = pts.map(p => p[1]).sort((a, b) => a - b);
				const pv = p => sorted[Math.max(0, Math.ceil(p / 100 * sorted.length) - 1)];
				const p10 = pv(10);
				const p90 = pv(90);

				if (!(p90 < dlo || p10 > dhi)) {
					const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
					const top = y(Math.min(p90, dhi));
					const bot = y(Math.max(p10, dlo));
					rect.setAttribute('class', 'rme-overlay-pband');
					rect.setAttribute('x', dims.x);
					rect.setAttribute('width', dims.w);
					rect.setAttribute('y', Math.min(top, bot));
					rect.setAttribute('height', Math.abs(bot - top));
					rect.setAttribute('fill', color);
					g.appendChild(rect);

					for (const bound of [p10, p90]) {
						if (vout(bound)) continue;
						const edge = document.createElementNS('http://www.w3.org/2000/svg', 'line');
						edge.setAttribute('class', 'rme-overlay-pband-edge');
						edge.setAttribute('x1', dims.x);
						edge.setAttribute('x2', dims.x + dims.w);
						edge.setAttribute('y1', y(bound));
						edge.setAttribute('y2', y(bound));
						edge.setAttribute('stroke', color);
						g.appendChild(edge);
					}

					ov_entry.kinds.pband = {p10, p90};
				}
			}

			if (this.#overlayMode === 'forecast') {
				const t0 = Number(cr.time_from);
				const t1 = Number(cr.time_to);
				const fit_end = CWidgetSvgGraphRME._forecastFitEnd(pts, t0, t1);
				const f = this._overlayForecastFit(pts, fit_end);

				if (f !== null) {
					// Cone: sampled (se is a sqrt curve), pinned to the canvas
					// edge where it leaves the view like the band fill.
					const STEPS = 24;
					const tAt = i => fit_end + (t1 - fit_end) * i / STEPS;
					const upper = [];
					const lower = [];
					for (let i = 0; i <= STEPS; i++) {
						const c = tAt(i);
						upper.push([c, f.at(c) + 2 * f.se(c)]);
						lower.push([c, f.at(c) - 2 * f.se(c)]);
					}
					const cone = document.createElementNS('http://www.w3.org/2000/svg', 'path');
					const fwd = upper.map(([c, v], i) => `${i === 0 ? 'M' : 'L'}${x(c)},${y(v)}`).join('');
					const back = lower.slice().reverse().map(([c, v]) => `L${x(c)},${y(v)}`).join('');
					cone.setAttribute('class', 'rme-overlay-forecast-cone');
					cone.setAttribute('d', `${fwd}${back}Z`);
					cone.setAttribute('fill', color);
					g.appendChild(cone);
					ov_entry.kinds.forecast = {at: f.at, se: f.se, fit_end, t1};

					// Center line: straight, domain-clipped like the trend.
					const v0 = f.at(fit_end);
					const v1 = f.at(t1);
					let c0 = fit_end;
					let c1 = t1;
					const cross = bound => (v1 === v0)
						? null
						: fit_end + (t1 - fit_end) * (bound - v0) / (v1 - v0);

					if (!(vout(v0) && vout(v1) && ((v0 < dlo && v1 < dlo) || (v0 > dhi && v1 > dhi)))) {
						if (vout(v0)) c0 = cross(v0 < dlo ? dlo : dhi) ?? fit_end;
						if (vout(v1)) c1 = cross(v1 < dlo ? dlo : dhi) ?? t1;
						const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
						line.setAttribute('class', 'rme-overlay-forecast');
						line.setAttribute('x1', x(c0));
						line.setAttribute('y1', y(f.at(c0)));
						line.setAttribute('x2', x(c1));
						line.setAttribute('y2', y(f.at(c1)));
						line.setAttribute('stroke', color);
						g.appendChild(line);
					}
				}
			}

			if ((this.#overlayMode === 'band' || this.#overlayMode === 'both') && pts.length >= 5) {
				const {upper, lower} = this._overlayBandBounds(pts);

				// Fill: the full envelope, pinned to the canvas edge where it
				// leaves the view (same pinning as clipped data).
				const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
				const fwd = upper.map(([c, v], i) => `${i === 0 ? 'M' : 'L'}${x(c)},${y(v)}`).join('');
				const back = lower.slice().reverse().map(([c, v]) => `L${x(c)},${y(v)}`).join('');
				path.setAttribute('class', 'rme-overlay-band');
				path.setAttribute('d', `${fwd}${back}Z`);
				path.setAttribute('fill', color);
				g.appendChild(path);

				// Bound strokes: drawn only where the bound is in view, with a
				// single touch into the edge at each crossing. A run of
				// out-of-view points draws NOTHING - a flat stroke along the
				// boundary would claim a constant bound that is not there.
				for (const bound of [upper, lower]) {
					let d = '';
					let pen = false;

					for (let i = 0; i < bound.length; i++) {
						const [c, v] = bound[i];
						const out = vout(v);
						const prev_in = i > 0 && !vout(bound[i - 1][1]);
						const next_in = i < bound.length - 1 && !vout(bound[i + 1][1]);

						if (!out || prev_in || next_in) {
							d += `${pen ? 'L' : 'M'}${x(c)},${y(v)}`;
							pen = !out || next_in;
						}
						else {
							pen = false;
						}
					}

					if (d !== '') {
						const edge = document.createElementNS('http://www.w3.org/2000/svg', 'path');
						edge.setAttribute('class', 'rme-overlay-band-edge');
						edge.setAttribute('d', d);
						edge.setAttribute('stroke', color);
						g.appendChild(edge);
					}
				}

				ov_entry.kinds.band = {upper, lower};
			}

			if (Object.keys(ov_entry.kinds).length) {
				this.#overlayHint.push(ov_entry);
			}
		}

		if (g.childNodes.length) {
			this._svg.appendChild(g);
			this._placeOverlayChips(g, chip_specs, dims);
		}
	}

	// Place trend readout chips: series-colored pill at the line's end,
	// clamped into the canvas, shifted down past already-placed chips so
	// overlapping series stay readable. Text black/white by BT.601 luminance.
	_placeOverlayChips(g, specs, dims) {
		const placed = [];

		for (const spec of specs) {
			const chip = document.createElementNS('http://www.w3.org/2000/svg', 'g');
			chip.setAttribute('class', 'rme-overlay-chip');

			const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
			const text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
			text.textContent = spec.text;
			chip.append(rect, text);
			g.appendChild(chip);

			const tb = text.getBBox();
			const pad = 4;
			const w = tb.width + pad * 2;
			const h = tb.height + 2;
			let cx = Math.max(dims.x, Math.min(dims.x + dims.w - w, spec.x - w));
			let cy = Math.max(dims.y, Math.min(dims.y + dims.h - h, spec.y - h - 2));

			while (placed.some(p => cx < p.x + p.w && cx + w > p.x && cy < p.y + p.h && cy + h > p.y)) {
				cy += h + 2;
				if (cy + h > dims.y + dims.h) break;
			}
			placed.push({x: cx, y: cy, w, h});

			rect.setAttribute('x', cx);
			rect.setAttribute('y', cy);
			rect.setAttribute('width', w);
			rect.setAttribute('height', h);
			rect.setAttribute('rx', 2);
			rect.setAttribute('fill', spec.color);

			const c = d3.rgb(spec.color);
			const lum = (0.299 * c.r + 0.587 * c.g + 0.114 * c.b) / 255;
			text.setAttribute('fill', lum > 0.5 ? '#000000' : '#ffffff');
			text.setAttribute('x', cx + pad);
			text.setAttribute('y', cy + h - tb.height / 4 - 1);
		}
	}

	/**
	 * Runtime reference line (client-only): dashed horizontal marker + value
	 * label at a fixed LEFT-axis value, mapped through the server-resolved
	 * left domain. Hidden when the value is outside the domain, the domain is
	 * unavailable, or a log axis cannot place it.
	 */
	// Client port of the parse the server applies to y-axis values
	// (svggraph WidgetForm.php:79, CNumberParser with size + time suffixes;
	// is_binary_size defaults true, so K/M/G/T are 1024-based; s/m/h/d/w are
	// seconds). Returns the multiplied number, or null on no match.
	_parseAxisValue(str) {
		const m = /^(-?\d+(?:\.\d+)?)([KMGTsmhdw])?$/.exec(String(str).trim());

		if (m === null) {
			return null;
		}

		const MULT = {K: 1024, M: 1024 ** 2, G: 1024 ** 3, T: 1024 ** 4,
			s: 1, m: 60, h: 3600, d: 86400, w: 604800};

		return parseFloat(m[1]) * (m[2] !== undefined ? MULT[m[2]] : 1);
	}

	_drawReferenceLine() {
		this._svg?.querySelector('.rme-ref-line')?.remove();

		if (this.#refLineMode === 'off' || this.#refLineValue === '') {
			return;
		}

		const cr = this.#cr;
		const dims = this._svg_options?.dims;
		const dom = cr?.left_domain;
		const value = this._parseAxisValue(this.#refLineValue) ?? NaN;

		if (!cr || !dims || !dom || !isFinite(value)) {
			return;
		}

		const is_log = cr.axes?.left?.scale === cr.const?.SVG_GRAPH_AXIS_SCALE_LOGARITHMIC;

		let y;

		if (this.#clientYLeft !== null) {
			// Client regime: out-of-domain hides the marker (the scale may be
			// clamped under outlier clipping, so test the domain, not the px).
			const [d0, d1] = this.#clientYLeft.domain();
			if (!(value >= Math.min(d0, d1) && value <= Math.max(d0, d1))) {
				return;
			}
			y = this.#clientYLeft(value);
		}
		else {
			if (is_log && (dom.min <= 0 || value <= 0)) {
				return;
			}

			const frac = is_log
				? (Math.log(value) - Math.log(dom.min)) / (Math.log(dom.max) - Math.log(dom.min))
				: (value - dom.min) / (dom.max - dom.min);

			if (!(frac >= 0 && frac <= 1)) {
				return;
			}

			y = dims.y + dims.h * (1 - frac);
		}

		const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
		g.setAttribute('class', 'rme-ref-line');
		g.setAttribute('aria-hidden', 'true');

		const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
		line.setAttribute('x1', dims.x);
		line.setAttribute('x2', dims.x + dims.w);
		line.setAttribute('y1', y);
		line.setAttribute('y2', y);

		const label = document.createElementNS('http://www.w3.org/2000/svg', 'text');
		label.setAttribute('x', dims.x + 4);
		label.setAttribute('y', Math.max(dims.y + 10, y - 3));
		label.textContent = this.#refLineValue;

		g.append(line, label);
		this._svg.appendChild(g);
	}

	/**
	 * Breach rail: segments above the x-axis where the GOVERNING series (the
	 * first payload metric on the threshold-bound axis) sits at or above the
	 * worst absolute threshold. Decorative (aria-hidden); the number lives in
	 * the legend "breach %" column. Rebuilt on every metric stamp.
	 */
	_drawBreachRail() {
		this._svg?.querySelector('.rme-breach-rail')?.remove();

		const opts = this._svg_options ?? {};
		const cr = this.#cr;
		const dims = opts.dims;
		const ths = opts.thresholds ?? [];

		if (!cr || !dims || !ths.length || (opts.th_mode ?? 0) != 0) {
			return;
		}

		const worst = ths[ths.length - 1].value;
		const axis_right = (opts.th_axis ?? 0) == 1;
		// First VISIBLE payload metric on the bound axis: a rail describing a
		// legend-hidden series would contradict the lines on screen.
		const metric = cr.metrics.find(m => ((m.axisy ?? 0) == 1) === axis_right
			&& (this.#compare_base === null || m.data_set < this.#compare_base)
			&& (!m._g || !m._g.isConnected || getComputedStyle(m._g).display !== 'none'));

		if (!metric) {
			return;
		}

		const range = Number(cr.time_to) - Number(cr.time_from);
		const x = clock => dims.x + (clock - cr.time_from) / range * dims.w;
		const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
		g.setAttribute('class', 'rme-breach-rail');
		g.setAttribute('aria-hidden', 'true');

		for (const part of metric.points) {
			let start = null;
			let last = null;

			const flush = end => {
				if (start === null) return;
				const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
				rect.setAttribute('x', x(start));
				rect.setAttribute('y', dims.y + dims.h - 3);
				rect.setAttribute('width', Math.max(1, x(end) - x(start)));
				rect.setAttribute('height', 3);
				g.appendChild(rect);
				start = null;
			};

			for (const [clock, value] of part) {
				if (value >= worst) {
					if (start === null) start = clock;
					last = clock;
				}
				else if (start !== null) {
					flush(clock);
				}
			}
			flush(last ?? 0);
		}

		if (g.childNodes.length) {
			this._svg.appendChild(g);
		}
	}

	// -------------------------------------------------------------------------
	// Shared time cursor (crosshair sync across RME graphs)
	// -------------------------------------------------------------------------
	//
	// Module-owned pub/sub on document - deliberately NOT the dashboard
	// broadcast framework: broadcasts are config-wired discrete selection
	// events routed through widget update machinery, the wrong tool for a
	// per-frame cursor. The hovered graph publishes its timestamp
	// (rAF-coalesced); every other ACTIVE RME graph moves one reused,
	// decorative SVG line - no data lookups, no redraws. Graphs whose window
	// does not contain the timestamp draw nothing.

	static CURSOR_EVENT = 'rme-graph-cursor';

	_bindSharedCursor() {
		if (this.#cursor_listener === null) {
			this.#cursor_listener = e => this._onSharedCursor(e.detail);
			document.addEventListener(CWidgetSvgGraphRME.CURSOR_EVENT, this.#cursor_listener);
		}

		const svg = this._svg;

		if (!svg || svg.dataset.rmeCursorBound) {
			return;
		}
		svg.dataset.rmeCursorBound = '1';

		svg.addEventListener('mousemove', e => {
			const dims = this._svg_options?.dims;
			const cr = this.#cr;

			if (!dims || !cr) {
				return;
			}

			const px = e.clientX - svg.getBoundingClientRect().left;

			this.#publishCursor(px >= dims.x && px <= dims.x + dims.w
				? cr.time_from + (px - dims.x) / dims.w * (cr.time_to - cr.time_from)
				: null
			);
		}, {passive: true});

		svg.addEventListener('mouseleave', () => this.#publishCursor(null), {passive: true});
	}

	#publishCursor(ts) {
		this.#cursor_pending = ts;

		if (this.#cursor_raf !== null) {
			return;
		}

		this.#cursor_raf = requestAnimationFrame(() => {
			this.#cursor_raf = null;
			document.dispatchEvent(new CustomEvent(CWidgetSvgGraphRME.CURSOR_EVENT, {
				detail: {ts: this.#cursor_pending, source: this}
			}));
		});
	}

	_onSharedCursor({ts, source}) {
		// The hovered graph keeps its own hover UI (helper line, hintbox).
		if (source === this) {
			this.#hideCrosshair();
			return;
		}

		const dims = this._svg_options?.dims;
		const cr = this.#cr;

		if (ts === null || !this._svg || !dims || !cr || ts < cr.time_from || ts >= cr.time_to) {
			this.#hideCrosshair();
			return;
		}

		let line = this.#crosshair;

		// The SVG is replaced on every server refresh - re-create lazily.
		if (line === null || line.ownerSVGElement !== this._svg) {
			line?.remove();
			line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
			line.setAttribute('class', 'rme-graph-crosshair');
			// Decorative: the synced values live in each graph's own hintbox.
			line.setAttribute('aria-hidden', 'true');
			this._svg.appendChild(line);
			this.#crosshair = line;
		}

		const x = dims.x + (ts - cr.time_from) / (cr.time_to - cr.time_from) * dims.w;
		line.setAttribute('x1', x);
		line.setAttribute('x2', x);
		line.setAttribute('y1', dims.y);
		line.setAttribute('y2', dims.y + dims.h);
		line.style.display = '';
	}

	#hideCrosshair() {
		if (this.#crosshair !== null) {
			this.#crosshair.style.display = 'none';
		}
	}

	_unbindSharedCursor() {
		if (this.#cursor_listener !== null) {
			document.removeEventListener(CWidgetSvgGraphRME.CURSOR_EVENT, this.#cursor_listener);
			this.#cursor_listener = null;
		}

		if (this.#cursor_raf !== null) {
			cancelAnimationFrame(this.#cursor_raf);
			this.#cursor_raf = null;
		}

		this.#crosshair?.remove();
		this.#crosshair = null;
	}

	// -------------------------------------------------------------------------
	// Client-side resize
	// -------------------------------------------------------------------------
	//
	// Recomputes SVG size / canvas dims from the new container size, reprojects
	// every X-anchored element through oldXScale.invert -> newXScale, then runs
	// _rerenderClient() for the Y side (metric paths, axes, grid horizontals,
	// percentiles, triggers, stacks). No server round-trip.

	_measureAxisText(s) {
		if (this.#axisTextCtx === null) {
			const ctx = document.createElement('canvas').getContext('2d');
			// Match the axis <text> font so widths agree with what the browser
			// actually renders. Fall back to the Zabbix theme default.
			const sample = this._svg && this._svg.querySelector('g.svg-graph-axis text');
			if (sample) {
				const cs = getComputedStyle(sample);
				ctx.font = `${cs.fontSize || '11px'} ${cs.fontFamily || 'sans-serif'}`;
			}
			else {
				ctx.font = '11px sans-serif';
			}
			this.#axisTextCtx = ctx;
		}
		return this.#axisTextCtx.measureText(String(s)).width;
	}

	/**
	 * The server sizes the left y-axis label column (dims.x) from the widest
	 * frame-0 label. A client re-render can produce wider labels (e.g., 's' at
	 * '1s' server-side -> '100 us' after isolating a small metric) which then
	 * clip at x < 0. Pre-flight the labels here, grow dims.x when needed, and
	 * reproject every x-anchored SVG piece so paths/grid/overlays are drawn at
	 * the final geometry. Snaps back to the server column width when labels fit
	 * again. Right-axis widening is handled the same way for symmetry.
	 */
	_fitYAxisColumns(yLeft, yRight) {
		if (!this.#canvasOffsets || this.#serverDimX == null) return;

		const d = this._svg_options.dims;
		const off = this.#canvasOffsets;
		// Ground truth from the SVG box; d.x + d.w + off.right only holds until
		// the right column has been widened once.
		const svgW = parseFloat(this._svg.getAttribute('width')) || (d.x + d.w + off.right);
		const nTicks = Math.max(2, Math.floor(d.h / 30));

		const widest = (side, ys) => {
			if (!ys) return 0;
			const units = this._axisUnits(side);
			const unsigned = this._axisUnsigned(side);
			const {ticks, step, labels} = this._yTicks(ys, nTicks, units, unsigned);
			let w = 0;
			ticks.forEach((v, i) => {
				w = Math.max(w, this._measureAxisText(
					labels ? labels[i] : this._axisTickLabel(unsigned ? Math.abs(v) : v, units, step)
				));
			});
			return Math.ceil(w);
		};

		// 5px gap between label right-edge and axis line, +1 so the left edge
		// doesn't sit at exactly x=0.
		const needL = yLeft ? widest('left', yLeft) + 6 : 0;
		const needR = yRight ? widest('right', yRight) + 6 : 0;

		// canvas.measureText and the server's GD imagettfbbox() disagree by a
		// few px on the same string (different raterizers; GD sizes at 11pt,
		// browser at 11px) - but the browser measurement is the on-screen
		// truth for client-rendered labels, so the column grows on ANY
		// deficit: a few-px plot shift against the server frame beats labels
		// clipped at the left edge (tight 8.0 server columns clip otherwise).
		// Cap at the server's max_yaxis_width so a runaway label (unixtime,
		// !literal with huge numbers) can't eat the whole canvas.
		const CAP = 120;

		const nx = (needL > this.#serverDimX) ? Math.min(CAP, needL) : this.#serverDimX;
		const nR = (needR > off.right)	? Math.min(CAP, needR) : off.right;
		const nw = Math.max(0, svgW - nx - nR);

		if (nx === d.x && nw === d.w) return; // nothing to do
		if (nw < 20) return; // don't crush the plot

		const old = {x: d.x, w: d.w};
		const oldX = d3.scaleLinear()
			.domain([this.#cr.time_from, this.#cr.time_to])
			.range([old.x, old.x + old.w]);
		const newX = d3.scaleLinear()
			.domain([this.#cr.time_from, this.#cr.time_to])
			.range([nx, nx + nw]);
		const remapX = px => Math.round(newX(oldX.invert(px)));

		// clipPath (canvas mask).
		const clip = this._svg.querySelector('clipPath > path');
		if (clip) {
			clip.setAttribute('d',
				'M' + nx + ',' + (d.y - 3) +
				' H' + (nx + nw) +
				' V' + (d.y + d.h) +
				' H' + nx
			);
		}

		// Bottom axis: reproject tick <text> x, rebuild the axis line.
		const xTickPx = [];
		const axisB = this._svg.querySelector('g.svg-graph-axis-bottom');
		if (axisB) {
			for (const t of axisB.querySelectorAll('text')) {
				const npx = remapX(parseFloat(t.getAttribute('x')));
				t.setAttribute('x', npx);
				xTickPx.push(npx);
			}
			const bp = axisB.querySelector('path');
			if (bp) {
				const by = d.y + d.h;
				bp.setAttribute('d', 'M' + nx + ',' + by + ' L' + (nx + nw) + ',' + by + ' Z');
			}
		}

		// Left / right axis lines.
		const axisL = this._svg.querySelector('g.svg-graph-axis-left path');
		if (axisL) axisL.setAttribute('d', 'M' + nx + ',' + d.y + ' L' + nx + ',' + (d.y + d.h) + ' Z');
		const axisR = this._svg.querySelector('g.svg-graph-axis-right path');
		if (axisR) axisR.setAttribute('d',
			'M' + (nx + nw) + ',' + d.y + ' L' + (nx + nw) + ',' + (d.y + d.h) + ' Z');

		// Grid verticals rebuilt at reprojected bottom-axis tick positions
		// (_redrawGrid preserves verticals and regenerates horizontals).
		const gridPath = this._svg.querySelector('g.svg-graph-grid path');
		if (gridPath) {
			const segs = [];
			for (const px of xTickPx) {
				if (px >= nx && px <= nx + nw) {
					segs.push('M' + px + ',' + d.y + ' L' + px + ',' + (d.y + d.h));
				}
			}
			gridPath.setAttribute('d', segs.join(' '));
		}

		// x-anchored overlays.
		const nd = {x: nx, y: d.y, w: nw, h: d.h};
		this._reprojectOverlayX('.svg-graph-working-time', remapX, nd);
		this._reprojectOverlayX('.svg-graph-problems', remapX, nd);

		// Commit so _xScale(), _redrawAxis(), _redrawGrid(), and the hintbox
		// plugin all see the new geometry.
		d.x = nx;
		d.w = nw;
		this._svg_options.spp = nw > 0 ? (this.#cr.time_to - this.#cr.time_from) / nw : 0;
		const pdata = jQuery(this._svg).data('options');
		if (pdata) {
			pdata.dimX = nx;
			pdata.dimW = nw;
			pdata.spp  = this._svg_options.spp;
		}

		// The server-frame snapshot stays valid: it carries its own X geometry
		// (clip, bottom axis, overlays, dims), so _restoreServerFrame() undoes
		// this widening without a server round trip.
	}

	_resizeClientSide() {
		if (!this.#cr || !this._svg || !this.#canvasOffsets) return false;

		// If the last server render produced an empty canvas (container too small
		// for CSvgGraph::draw() to emit anything), there is no axis/grid/metric
		// scaffold for the client to rescale. Hand back to the server so growing
		// the widget again actually repopulates it.
		if (this._getAllGraphElements().length === 0) return false;

		const cs = this._getContentsSize();
		if (!cs || cs.width <= 0 || cs.height <= 0) return false;

		const oldDims = {...this._svg_options.dims};
		if (oldDims.w <= 0 || oldDims.h <= 0) return false;

		// --- 1. New SVG box (container minus legend footprint) ---------------
		const legendEl = this._body.querySelector('.svg-graph-legend');
		let svgW, svgH;

		if (this.#cr.legend && this.#cr.legend.position === this.#cr.legend.POSITION_RIGHT && legendEl) {
			const pct = Math.max(20, Math.min(60, this.#cr.legend.width_pct || 33));
			let legW = Math.max(160, Math.round(cs.width * pct / 100));
			legW = Math.min(legW, Math.max(0, cs.width - 80));
			svgW = Math.max(0, cs.width - legW);
			svgH = cs.height;
		}
		else {
			svgW = cs.width;
			svgH = Math.max(0, cs.height - (legendEl ? legendEl.offsetHeight : 0));
		}

		// --- 2. New canvas dims (offsets are fixed; only w/h change) ---------
		const off = this.#canvasOffsets;
		const nd = {
			x: oldDims.x,
			y: oldDims.y,
			w: Math.max(0, svgW - oldDims.x - off.right),
			h: Math.max(0, svgH - oldDims.y - off.bottom)
		};
		if (nd.w < 20 || nd.h < 20) return false;

		const oldX = d3.scaleLinear()
			.domain([this.#cr.time_from, this.#cr.time_to])
			.range([oldDims.x, oldDims.x + oldDims.w]);
		const newX = d3.scaleLinear()
			.domain([this.#cr.time_from, this.#cr.time_to])
			.range([nd.x, nd.x + nd.w]);
		const remapX = px => Math.round(newX(oldX.invert(px)));

		// --- 3. SVG box + clip path ----------------------------------------
		this._svg.setAttribute('width', svgW);
		this._svg.setAttribute('height', svgH);

		const clip = this._svg.querySelector('clipPath > path');
		if (clip) {
			clip.setAttribute('d',
				'M' + nd.x + ',' + (nd.y - 3) +
				' H' + (nd.x + nd.w) +
				' V' + (nd.y + nd.h) +
				' H' + nd.x
			);
		}

		// --- 4. X axis: reproject tick labels (x AND y), rebuild axis line -----
		const dh = nd.h - oldDims.h;
		const xTickPx = [];
		const axisB = this._svg.querySelector('g.svg-graph-axis-bottom');
		if (axisB) {
			for (const t of axisB.querySelectorAll('text')) {
				const npx = remapX(parseFloat(t.getAttribute('x')));
				t.setAttribute('x', npx);
				// Bottom-axis label y sits at (canvas_y + canvas_h + const), so a
				// vertical resize shifts it by exactly Δh.
				const oy = parseFloat(t.getAttribute('y'));
				if (isFinite(oy)) t.setAttribute('y', Math.round(oy + dh));
				xTickPx.push(npx);
			}
			const bp = axisB.querySelector('path');
			if (bp) {
				const by = nd.y + nd.h;
				bp.setAttribute('d', 'M' + nd.x + ',' + by + ' L' + (nd.x + nd.w) + ',' + by + ' Z');
			}
		}

		// --- 5. Y axis vertical lines (x fixed, height changes) -----------------
		const axisL = this._svg.querySelector('g.svg-graph-axis-left path');
		if (axisL) {
			const lx = nd.x;
			axisL.setAttribute('d', 'M' + lx + ',' + nd.y + ' L' + lx + ',' + (nd.y + nd.h) + ' Z');
		}
		const axisR = this._svg.querySelector('g.svg-graph-axis-right path');
		if (axisR) {
			const rx = nd.x + nd.w;
			axisR.setAttribute('d', 'M' + rx + ',' + nd.y + ' L' + rx + ',' + (nd.y + nd.h) + ' Z');
		}

		// Right-axis tick <text> x sits at canvas right + inner margin.
		const axisRG = this._svg.querySelector('g.svg-graph-axis-right');
		if (axisRG) {
			const dx = nd.w - oldDims.w;
			for (const t of axisRG.querySelectorAll('text')) {
				t.setAttribute('x', Math.round(parseFloat(t.getAttribute('x')) + dx));
			}
		}

		// --- 6. Grid: rebuild verticals at the (reprojected) X-tick positions ---
		// so _redrawGrid() (which preserves verticals and regenerates horizontals)
		// starts from correct X and full new height.
		const gridPath = this._svg.querySelector('g.svg-graph-grid path');
		if (gridPath) {
			const segs = [];
			for (const px of xTickPx) {
				if (px >= nd.x && px <= nd.x + nd.w) {
					segs.push('M' + px + ',' + nd.y + ' L' + px + ',' + (nd.y + nd.h));
				}
			}
			gridPath.setAttribute('d', segs.join(' '));
		}

		// --- 7. Working-time / problems overlays: generic X reprojection ---------
		this._reprojectOverlayX('.svg-graph-working-time', remapX, nd);
		this._reprojectOverlayX('.svg-graph-problems', remapX, nd);

		// --- 7b. Bar polygons: reproject X ---------------------------------------
		// _redrawMetricPath / _redrawStackedBarGroup deliberately keep each
		// polygon's existing x1/x2/data-px and only move Y - correct for a
		// legend/clip rescale, wrong on resize (X changed). Remap X here once
		// so those Y-only redraws in _rerenderClient() start from the right
		// horizontal geometry. Covers stacked and non-stacked in one pass.
		for (const g of this._svg.querySelectorAll('g[data-set="bar"]')) {
			for (const poly of g.querySelectorAll('polygon')) {
				const c = poly.getAttribute('points').split(' ')
					.map(t => t.split(',').map(Number));
				if (c.length !== 4) continue;
				// Server order: "x1,y2 x2,y2 x2,y1 x1,y1".
				const nx1 = remapX(c[0][0]);
				const nx2 = remapX(c[1][0]);
				poly.setAttribute('points',
					`${nx1},${c[0][1]} ${nx2},${c[1][1]} ${nx2},${c[2][1]} ${nx1},${c[3][1]}`
				);
				const dp = poly.getAttribute('data-px');
				if (dp !== null) {
					poly.setAttribute('data-px', remapX(parseFloat(dp)));
				}
			}
		}

		// --- 8. Commit dims / spp so _xScale(), _rerenderClient(), and the ------
		// hintbox plugin all see the new geometry.
		this._svg_options.dims = nd;
		const timeRange = this.#cr.time_to - this.#cr.time_from;
		this._svg_options.spp = nd.w > 0 ? timeRange / nd.w : 0;

		const pdata = jQuery(this._svg).data('options');
		if (pdata) {
			pdata.dimX = nd.x; pdata.dimY = nd.y;
			pdata.dimW = nd.w; pdata.dimH = nd.h;
			pdata.spp = this._svg_options.spp;
		}

		// --- 9. Redraw everything Y-dependent (metrics, Y ticks, horizontals, ---
		// percentiles, triggers, stacks) at the new dims.
		if (!this._rerenderClient()) {
			// Should not happen (guard is only "no #cr / no visible"), but be
			// safe and let the server take it.
			return false;
		}

		// The server snapshot is at the old size; either capture a fresh
		// baseline (only when NO client-only state is active - otherwise the
		// just-rendered frame is filtered/clipped and would poison a later
		// restore) or invalidate so "clear selection" / clip-off redraws from
		// the payload at the correct size.
		if (this._hasNoClientState()) {
			this._snapshotServerFrame();
		}
		else {
			this.#serverFrame = null;
		}

		return true;
	}

	/**
	 * Reproject rect/line/[x] children of an overlay group through remapX and
	 * pin their vertical extent to the new canvas. Best-effort - path-based
	 * children (e.g., arrow glyphs) are left in place.
	 */
	_reprojectOverlayX(selector, remapX, nd) {
		const g = this._svg.querySelector(selector);
		if (!g) return;

		for (const el of g.querySelectorAll('rect')) {
			const ox = parseFloat(el.getAttribute('x'));
			const ow = parseFloat(el.getAttribute('width'));
			if (isFinite(ox) && isFinite(ow)) {
				const nx1 = remapX(ox);
				const nx2 = remapX(ox + ow);
				el.setAttribute('x', nx1);
				el.setAttribute('width', Math.max(0, nx2 - nx1));
			}
			// Full-height rects track the new canvas height.
			if (parseFloat(el.getAttribute('y')) === nd.y) {
				el.setAttribute('height', nd.h);
			}
		}
		for (const el of g.querySelectorAll('line')) {
			for (const a of ['x1', 'x2']) {
				const v = parseFloat(el.getAttribute(a));
				if (isFinite(v)) el.setAttribute(a, remapX(v));
			}
			if (el.hasAttribute('y2')) el.setAttribute('y2', nd.y + nd.h);
		}
		for (const el of g.querySelectorAll('[x]:not(rect):not(text)')) {
			const v = parseFloat(el.getAttribute('x'));
			if (isFinite(v)) el.setAttribute('x', remapX(v));
		}
	}

	// -------------------------------------------------------------------------
	// Client-side (D3) re-render core
	// -------------------------------------------------------------------------

	/**
	 * Bind each entry in the client_render.metrics payload to its <g data-metric>
	 * element and stamp the data-* attributes the rest of this class relies on.
	 * This decouples the widget from the patched-core CSvgGraphMetricsLine.php: on a
	 * stock frontend the extra attributes are set here instead.
	 */
	_stampMetricAttrs() {
		if (!this.#cr || !this._svg) {
			return;
		}

		const groups = Array.from(this._getAllGraphElements());
		const claimed = new Set();

		// Index <g> elements by data-metric once so claim() is O(1) instead of
		// scanning every group for every payload metric (O(m^2) at high metric
		// counts). Server render order is preserved within each name bucket so
		// the pick priority matches the previous linear scan.
		const byName = new Map();
		for (const g of groups) {
			const n = g.getAttribute('data-metric');
			let bucket = byName.get(n);
			if (bucket === undefined) {
				bucket = [];
				byName.set(n, bucket);
			}
			bucket.push({
				g,
				color: (g.getAttribute('data-color') || '').replace(/^#/, '').toUpperCase()
			});
		}

		// Match a payload metric to a <g> by name + color, falling back to name
		// only. Each <g> is claimed at most once so two payload metrics with the
		// same display name (e.g., a cloned dataset with a different multiplier)
		// bind to DISTINCT groups.
		const claim = (m) => {
			const bucket = byName.get(m.name);
			if (bucket === undefined) {
				return null;
			}
			const mc = (m.color || '').replace(/^#/, '').toUpperCase();
			// Pass 1: name + color (skip when either side has no color).
			for (const e of bucket) {
				if (claimed.has(e.g)) continue;
				if (e.color && mc && e.color !== mc) continue;
				claimed.add(e.g);
				return e.g;
			}
			// Pass 2: name only.
			for (const e of bucket) {
				if (claimed.has(e.g)) continue;
				claimed.add(e.g);
				return e.g;
			}
			return null;
		};

		for (const m of this.#cr.metrics) {
			const g = claim(m);
			m._g = g;               // per-metric binding (survives duplicate names)
			if (g) {
				// data-index is read by _reorderGraphElements(); data-units is
				// read by class.csvggraph-rme.js (hintbox sort / value formatting).
				// data-set / data-metric / data-color come from the server.
				g.setAttribute('data-index', String(m.data_set));
				g.setAttribute('data-units', m.units ?? '');

				// 8.0 stamps these server-side for the pinned-hintbox rows
				// (CSvgGraphMetricsLine.php:128-129); 7.4 cores cannot, so the
				// module stamps them here. data-itemids is a JSON array string
				// (8.0 emits it via CTag's json_encode of array attributes).
				// m.itemids is the uncapped broadcast identity; m.items (the
				// 500-capped menu list) is only a fallback for old payloads.
				const itemids = (m.itemids && m.itemids.length)
					? m.itemids.map(String)
					: (m.items && m.items.length)
						? m.items.map(it => String(it.itemid))
						: (m.itemid != null ? [String(m.itemid)] : []);
				g.setAttribute('data-itemid', m.itemid != null ? String(m.itemid) : '');
				g.setAttribute('data-itemids', JSON.stringify(itemids));
			}
		}

		// Before the snapshot, so server-frame restores keep corrected labels.
		this._blankSyntheticEdgeLabels();
		this._relabelInvertedServerFrame();

		this._snapshotServerFrame();

		// Ghost (previous-period) styling: dashed + dimmed via class, bound
		// here because every render path re-stamps metric groups.
		if (this.#compare_base !== null) {
			for (const m of this.#cr.metrics) {
				m._g?.classList.toggle('rme-graph-ghost', m.data_set >= this.#compare_base);
			}
		}

		this.#clientYLeft = null;
		this.#clientYRight = null;
		this._redrawClientLayers();
	}

	/**
	 * Blank the label slots of server-rendered synthetic edge points
	 * (payload p[4] = 2). The server strips the marker before the core
	 * renderer (the 7.4 CSvgGraph treats every point key as a value type),
	 * so the initial SVG labels them like real samples; a blank label is the
	 * family's "drawn but not hoverable" vertex and the hover walk skips it.
	 */
	_blankSyntheticEdgeLabels() {
		for (const m of (this.#cr?.metrics ?? [])) {
			const C = this.#cr.const;

			if (!m._g || (m.type !== C.SVG_GRAPH_TYPE_LINE && m.type !== C.SVG_GRAPH_TYPE_STAIRCASE)) {
				continue;
			}

			const parts = m.points.filter(part => part.length > 0);

			if (!parts.length) {
				continue;
			}

			const left_synth = parts[0][0][4] === 2;
			const last_part = parts[parts.length - 1];
			const right_synth = last_part[last_part.length - 1][4] === 2;

			if (!left_synth && !right_synth) {
				continue;
			}

			const nodes = Array.from(m._g.children).filter(n => n.hasAttribute('label'));

			if (!nodes.length) {
				continue;
			}

			const blank = (node, part, last) => {
				const slots = (node.getAttribute('label') || '').split(',');

				// Comma-rendering units desync the split from the point list;
				// skip rather than blank a wrong slot (matches the relabel
				// path's count guard).
				if (slots.length !== part.length) {
					return;
				}

				slots[last ? slots.length - 1 : 0] = '';
				node.setAttribute('label', slots.join(','));
			};

			if (left_synth) {
				blank(nodes[0], parts[0], false);
			}
			if (right_synth) {
				blank(nodes[nodes.length - 1], last_part, true);
			}
		}
	}

	/**
	 * Redraw every client-drawn layer in one pass. These layers derive from
	 * the VISIBLE series and the pass-active left scale (#clientYLeft), so
	 * every render path - server stamp, client rescale, visibility-only
	 * fallback, server-frame restore - ends here; a path that skips this
	 * leaves the previous pass's layers on screen (stale membership and
	 * geometry).
	 */
	_redrawClientLayers() {
		this._drawBreachRail();
		this._drawReferenceLine();
		this._drawOverlays();
	}

	/**
	 * Capture the server-drawn geometry so it can be restored verbatim when the
	 * user clears the legend selection. Runs once per server refresh.
	 */
	_snapshotServerFrame() {
		// Keyed by the <g> ELEMENT (not by name) so duplicate-name metrics are
		// snapshotted and restored independently.
		const metricInner = new Map();
		for (const m of (this.#cr?.metrics ?? [])) {
			if (m._g) metricInner.set(m._g, m._g.innerHTML);
		}

		const axisLeft = this._svg.querySelector('g.svg-graph-axis-left');
		const axisRight = this._svg.querySelector('g.svg-graph-axis-right');
		const gridPath = this._svg.querySelector('g.svg-graph-grid path');
		const pctLeft = this._svg.querySelector('g.svg-graph-percentile-' + this.#cr.const.GRAPH_YAXIS_SIDE_LEFT);
		const pctRight = this._svg.querySelector('g.svg-graph-percentile-' + this.#cr.const.GRAPH_YAXIS_SIDE_RIGHT);

		const trigInner = new Map();
		for (const tg of this._svg.querySelectorAll('g.svg-graph-simple-trigger')) {
			trigInner.set(tg.getAttribute('class'), tg.innerHTML);
		}

		const axisBottom = this._svg.querySelector('g.svg-graph-axis-bottom');
		const clipPath   = this._svg.querySelector('clipPath > path');
		const workTime   = this._svg.querySelector('.svg-graph-working-time');
		const problems   = this._svg.querySelector('.svg-graph-problems');

		this.#serverFrame = {
			metricInner,
			axisLeft: axisLeft ? axisLeft.innerHTML : null,
			axisRight: axisRight ? axisRight.innerHTML : null,
			gridD: gridPath ? gridPath.getAttribute('d') : null,
			pctLeft: pctLeft ? pctLeft.innerHTML : null,
			pctRight: pctRight ? pctRight.innerHTML : null,
			trigInner,
			// X geometry at capture time._ fitYAxisColumns() may widen the
			// label column between capture and restore; carrying the clip,
			// bottom axis, x-anchored overlays and dims in the frame keeps a
			// restore self-consistent at the captured geometry, so widening
			// never needs to invalidate the frame (and "clear selection"
			// never needs a server round trip).
			axisBottom: axisBottom ? axisBottom.innerHTML : null,
			clipD:      clipPath   ? clipPath.getAttribute('d') : null,
			workTime:   workTime   ? workTime.innerHTML   : null,
			problems:   problems   ? problems.innerHTML   : null,
			dimX: this._svg_options.dims.x,
			dimW: this._svg_options.dims.w,
			spp:  this._svg_options.spp
		};
	}

	/**
	 * Restore the server-drawn frame captured in _snapshotServerFrame(). Instant
	 * and lossless - used when the user toggles back to "all metrics visible".
	 */
	_restoreServerFrame() {
		if (!this.#serverFrame) {
			this._forceUpdate();
			return;
		}

		for (const [g, html] of this.#serverFrame.metricInner) {
			g.innerHTML = html;
			g.style.display = '';
		}

		const axisLeft  = this._svg.querySelector('g.svg-graph-axis-left');
		const axisRight = this._svg.querySelector('g.svg-graph-axis-right');
		const gridPath  = this._svg.querySelector('g.svg-graph-grid path');

		if (axisLeft  && this.#serverFrame.axisLeft  !== null) axisLeft.innerHTML  = this.#serverFrame.axisLeft;
		if (axisRight && this.#serverFrame.axisRight !== null) axisRight.innerHTML = this.#serverFrame.axisRight;
		if (gridPath  && this.#serverFrame.gridD     !== null) gridPath.setAttribute('d', this.#serverFrame.gridD);

		const pctLeft  = this._svg.querySelector('g.svg-graph-percentile-' + this.#cr.const.GRAPH_YAXIS_SIDE_LEFT);
		const pctRight = this._svg.querySelector('g.svg-graph-percentile-' + this.#cr.const.GRAPH_YAXIS_SIDE_RIGHT);
		if (pctLeft  && this.#serverFrame.pctLeft  !== null) pctLeft.innerHTML  = this.#serverFrame.pctLeft;
		if (pctRight && this.#serverFrame.pctRight !== null) pctRight.innerHTML = this.#serverFrame.pctRight;

		// X-anchored pieces and dims, captured with the frame: undoes any
		// label-column widening done by _fitYAxisColumns() since capture.
		const axisBottom = this._svg.querySelector('g.svg-graph-axis-bottom');
		if (axisBottom && this.#serverFrame.axisBottom !== null) axisBottom.innerHTML = this.#serverFrame.axisBottom;

		const clipPath = this._svg.querySelector('clipPath > path');
		if (clipPath && this.#serverFrame.clipD !== null) clipPath.setAttribute('d', this.#serverFrame.clipD);

		const workTime = this._svg.querySelector('.svg-graph-working-time');
		if (workTime && this.#serverFrame.workTime !== null) workTime.innerHTML = this.#serverFrame.workTime;

		const problems = this._svg.querySelector('.svg-graph-problems');
		if (problems && this.#serverFrame.problems !== null) problems.innerHTML = this.#serverFrame.problems;

		const d = this._svg_options.dims;
		d.x = this.#serverFrame.dimX;
		d.w = this.#serverFrame.dimW;
		this._svg_options.spp = this.#serverFrame.spp;

		const pdata = jQuery(this._svg).data('options');
		if (pdata) {
			pdata.dimX = d.x;
			pdata.dimW = d.w;
			pdata.spp  = this._svg_options.spp;
		}

		for (const tg of this._svg.querySelectorAll('g.svg-graph-simple-trigger')) {
			const html = this.#serverFrame.trigInner.get(tg.getAttribute('class'));
			if (html !== undefined) tg.innerHTML = html;
			tg.style.display = '';
		}

		this.hiddenLines.clear();
		this._reorderGraphElements();

		// The SVG is back on the SERVER domain — re-apply the paint-only
		// layers per INV-TH-1: auto-shade fill gradients (this also closes the
		// pre-thresholds gap where a restore dropped the gradient paint until
		// the next re-render) and the threshold engine at the server-resolved
		// domain. The snapshot may carry stale paint-only inline styles from a
		// resize re-baseline; this re-apply overwrites them (INV-TH-1).
		this.#applyGradients();
		this.#applyThresholds(null, true);

		// Back on the server domain: client-drawn layers follow the same
		// restore-then-reapply rule as thresholds (INV-TH-1).
		this.#clientYLeft = null;
		this.#clientYRight = null;
		this._redrawClientLayers();
	}

	/**
	 * Server frames stamp per-point hint labels from the DRAWN values - the
	 * stock renderer knows nothing about inversion, so an inverted metric's
	 * labels arrive negated. Rewrite them from the payload points so every
	 * hover/hint value reads raw. Runs before the server-frame snapshot, so
	 * restores keep the corrected labels. On any node/point count mismatch the
	 * metric keeps its rendered labels rather than guessing an alignment.
	 */
	_relabelInvertedServerFrame() {
		if (!this.#cr?.metrics) {
			return;
		}

		for (const m of this.#cr.metrics) {
			if (m.invert !== 1 || !m._g) {
				continue;
			}

			const g = m._g;
			const set = g.getAttribute('data-set');

			if (set === 'bar' || set === 'points') {
				const nodes = (set === 'bar')
					? Array.from(g.querySelectorAll('polygon')).filter(n => n.hasAttribute('label'))
					: Array.from(g.querySelectorAll('circle'))
						.filter(n => !n.classList.contains('svg-point-highlight') && n.hasAttribute('label'));
				const flat = [];
				this._forEachPoint(m, p => flat.push(p));

				if (nodes.length !== flat.length) {
					continue;
				}

				for (let i = 0; i < nodes.length; i++) {
					nodes[i].setAttribute('label', this._formatMetricValue(m, this._metricValueAt(m, flat[i])));
				}
				continue;
			}

			// line/staircase: one labeled path per part (comma-joined list) and
			// a labeled circle for a single-point part; aux/area nodes carry no
			// label attribute.
			const parts = m.points.filter(part => part.length > 0);
			const nodes = Array.from(g.children).filter(n => n.hasAttribute('label'));

			if (nodes.length !== parts.length) {
				continue;
			}

			let ok = true;
			const labels = [];

			for (let i = 0; i < nodes.length; i++) {
				const part = parts[i];
				const node = nodes[i];

				if (node.tagName === 'circle') {
					if (part.length !== 1) {
						ok = false;
						break;
					}
					labels.push(part[0][4] === 2
						? ''
						: this._formatMetricValue(m, this._metricValueAt(m, part[0])));
				}
				else {
					if ((node.getAttribute('label') || '').split(',').length !== part.length) {
						ok = false;
						break;
					}
					labels.push(part.map(p => p[4] === 2
						? ''
						: this._formatMetricValue(m, this._metricValueAt(m, p))).join(','));
				}
			}

			if (!ok) {
				continue;
			}

			nodes.forEach((node, i) => node.setAttribute('label', labels[i]));
		}
	}

	_metricValueAt(m, p) {
		// p = [clock, avg, min, max]
		const C = this.#cr.const;
		switch (m.approximation) {
			case C.APPROXIMATION_MIN: return p[2] ?? p[1];
			case C.APPROXIMATION_MAX: return p[3] ?? p[1];
			default:                  return p[1];
		}
	}

	// Raw-sign twin of _metricValueAt(): inverted datasets draw negated points,
	// but every value shown to the user keeps the raw sign. All stat/readout
	// surfaces pull values through this accessor.
	_metricRawValueAt(m, p) {
		const v = this._metricValueAt(m, p);

		return (m.invert === 1 && v !== null && v !== undefined) ? -v : v;
	}

	// Format a DRAWN value of a metric for display (re-negates inverted).
	_formatMetricValue(m, v) {
		return this._formatUnits((m.invert === 1 && v !== null && v !== undefined && v !== '') ? -v : v, m.units);
	}

	// Export/view fields in raw sign. The negate-last pass negates min/avg/max
	// IN PLACE (key roles preserved, like the 8.0 helper), so straight
	// re-negation restores both the roles and the numeric order - swapping
	// here would invert the exported min/max.
	_rawPointFields(m, value, min, max) {
		if (m.invert !== 1) {
			return {value, min: min ?? null, max: max ?? null};
		}

		return {
			value: (value === null || value === undefined) ? value : -value,
			min: (min === null || min === undefined) ? null : -min,
			max: (max === null || max === undefined) ? null : -max
		};
	}

	// m.points is an array of PARTS (missing-data segments); iterate every point.
	_forEachPoint(m, fn) {
		for (const part of m.points) {
			for (const p of part) fn(p);
		}
	}

	// Smallest strictly-positive sample; used as the log-domain floor so a stray
	// zero does not push the axis into a degenerate/symlog mapping.
	_metricMinPositive(m) {
		const C = this.#cr.const;
		let acc = null;
		this._forEachPoint(m, (p) => {
			const v = (m.approximation === C.APPROXIMATION_ALL) ? (p[2] ?? p[1]) : this._metricValueAt(m, p);
			if (v == null || !isFinite(v) || v <= 0) return;
			acc = (acc === null || v < acc) ? v : acc;
		});
		return acc;
	}

	// Largest strictly-negative sample (closest to zero); the negative-side
	// analog of _metricMinPositive() for the log scale power floors.
	_metricMaxNegative(m) {
		const C = this.#cr.const;
		let acc = null;
		this._forEachPoint(m, (p) => {
			const v = (m.approximation === C.APPROXIMATION_ALL) ? (p[3] ?? p[1]) : this._metricValueAt(m, p);
			if (v == null || !isFinite(v) || v >= 0) return;
			acc = (acc === null || v > acc) ? v : acc;
		});
		return acc;
	}

	_metricMin(m) {
		const C = this.#cr.const;
		let acc = null;
		this._forEachPoint(m, (p) => {
			const v = (m.approximation === C.APPROXIMATION_ALL) ? (p[2] ?? p[1]) : this._metricValueAt(m, p);
			if (v == null || !isFinite(v)) return;
			acc = (acc === null || v < acc) ? v : acc;
		});
		return acc;
	}

	_metricMax(m) {
		const C = this.#cr.const;
		let acc = null;
		this._forEachPoint(m, (p) => {
			const v = (m.approximation === C.APPROXIMATION_ALL) ? (p[3] ?? p[1]) : this._metricValueAt(m, p);
			if (v == null || !isFinite(v)) return;
			acc = (acc === null || v > acc) ? v : acc;
		});
		return acc;
	}

	/**
	 * True when there is NO client-only state layered on top of the server
	 * frame — i.e., restoring/snapshotting the server frame is a faithful
	 * "everything visible, unmodified" view. Any new client-only state
	 * (like #clipOutliers) MUST be added here so every restore/snapshot
	 * gate stays correct without a per-site sweep.
	 */
	_hasNoClientState() {
		// Overlays count: their extents can widen a free axis, so a frame with
		// overlays active is not the server's frame.
		return this._selected_metrics.size === 0 && this.#clipOutliers === 'off'
			&& this.#overlayMode === 'off';
	}

	_visibleMetrics() {
		if (!this.#cr) return [];
		if (this._selected_metrics.size === 0) {
			return this.#cr.metrics;
		}
		return this.#cr.metrics.filter(m => this._selected_metrics.has(m.name));
	}

	// ---------------------------------------------------------------------------
	// Stacked re-computation (client-side)
	// ---------------------------------------------------------------------------
	//
	// Groups visible stacked metrics by (data_set, axisy) and rebuilds the
	// running surface over the union of their timestamps so hiding a series
	// collapses the stack instead of leaving a floating layer.
	//
	// Simplifications vs. server calculateStackedPoints():
	//   - a metric's contribution at a timestamp it has no sample for is 0
	//     (missing-data padding was already applied by the exporter)
	//   - area fill polygons are drawn linearly even for staircase datasets;
	//     the top LINE (which the hintbox parses) is emitted in the correct
	//     line/staircase cadence so hover stays exact.

	_computeStacks() {
		const C = this.#cr.const;
		const vis = this._visibleMetrics();

		const areaGroups = new Map();  // key -> {axisy, metrics:[{m, samples, gaps}]}
		const barGroups  = new Map();  // key -> {axisy, metrics:[m]}

		for (const m of vis) {
			if (m.stacked !== C.SVG_GRAPH_STACKED_ON) continue;

			const key = `${m.data_set}|${m.axisy}`;

			if (m.type === C.SVG_GRAPH_TYPE_BAR) {
				// Dataless metrics do not count toward the axis: the server
				// drops them in CSvgGraph::addMetrics() (CSvgGraph.php:255)
				// and an all-empty side keeps the empty default scale.
				if (!m.points.some(part => part.length > 0)) continue;
				if (!barGroups.has(key)) barGroups.set(key, {axisy: m.axisy, metrics: []});
				barGroups.get(key).metrics.push(m);
				continue;
			}

			// line / staircase — keep the missing-data part boundaries so the
			// redraw can put a real hole in this metric's area where the server
			// does (missingdatafunc == NONE). samples[] is sorted by clock and
			// carries a partStart flag on the first sample of every part after
			// the first; gaps[] is [lastClockOfPart_k, firstClockOfPart_{k+1}]
			// so foreign clocks that land inside the hole are flagged too.
			//
			// Clocks are snapped to the pixel grid (spp = seconds per pixel)
			// and samples sharing a pixel column are averaged. Each metric
			// arrives pixel-bucketed on its OWN phase, so without snapping the
			// cross-metric clock union grows with every metric in the group
			// and each later metric's drawn path inherits all earlier clocks
			// as interpolated vertices - quadratic points for the same pixels.
			// Snapped clocks land on identical columns, the union stays at
			// canvas width, and the drawn geometry shifts by less than one
			// pixel (a sampled column averages like the server's own
			// per-pixel bucketing).
			// ceil, not round: the server assigns every drawn point its pixel
			// with (int) ceil($x) (CSvgGraph.php path_point), so ceil keeps
			// column ownership identical - round() hands boundary samples to
			// the previous column and the hintbox resolves a different sample
			// than the server engine at the same cursor.
			const spp = this._svg_options.spp;
			const quant = spp > 0
				? t => this.#cr.time_from + Math.ceil((t - this.#cr.time_from) / spp) * spp
				: t => t;
			const samples = [];
			const gaps = [];
			for (let pi = 0; pi < m.points.length; pi++) {
				const part = m.points[pi];
				if (part.length === 0) continue;
				const isPartStart = (samples.length > 0);
				if (isPartStart) {
					gaps.push([samples[samples.length - 1][0], quant(part[0][0])]);
				}
				// Missing-data pads (exporter-flagged p[4]) keep their own pixel
				// column: the server places a pad only seconds from the real
				// gap-edge sample, so column-averaging the two erases the pad
				// and the drawn area bridges a gap the server renders at the
				// pad value. A colliding pad shifts one column into the gap;
				// when the gap is narrower than that, it is dropped (the merge
				// is sub-pixel and invisible there).
				const pts = [];
				for (let j = 0; j < part.length; j++) {
					pts.push([quant(part[j][0]), this._metricValueAt(m, part[j]), part[j][4] === 1,
						part[j][4] === 2]);
				}
				for (let j = 0; j < pts.length; j++) {
					if (!pts[j][2]) continue;
					if (j > 0 && !pts[j - 1][2] && pts[j][0] === pts[j - 1][0]) {
						const t2 = pts[j][0] + spp;
						pts[j][0] = (j + 1 >= pts.length || t2 < pts[j + 1][0]) ? t2 : null;
					}
					else if (j + 1 < pts.length && !pts[j + 1][2] && pts[j][0] === pts[j + 1][0]) {
						const t2 = pts[j][0] - spp;
						pts[j][0] = (j === 0 || t2 > pts[j - 1][0]) ? t2 : null;
					}
				}
				// A column is synthetic only when every sample folded into it is
				// (the edge column holds just the synthetic point in practice).
				let curT = null, sum = 0, cnt = 0, flag = isPartStart, synth = true;
				for (const [tq, v, , sy] of pts) {
					if (tq === null) {
						continue;
					}
					if (curT !== null && tq !== curT) {
						samples.push([curT, sum / cnt, flag, synth]);
						flag = false;
						sum = 0;
						cnt = 0;
						synth = true;
					}
					curT = tq;
					sum += v;
					cnt++;
					synth = synth && sy === true;
				}
				if (cnt > 0) {
					samples.push([curT, sum / cnt, flag, synth]);
				}
			}

			// Same dataless rule as bars above: an empty group would cumulate
			// to lo = hi = 0 and replace the server's empty-side default axis.
			if (samples.length === 0) continue;

			if (!areaGroups.has(key)) areaGroups.set(key, {axisy: m.axisy, metrics: []});
			areaGroups.get(key).metrics.push({m, samples, gaps});
		}

		// Cumulate area groups.
		for (const grp of areaGroups.values()) {
			const clocks = new Set();
			for (const {samples} of grp.metrics) for (const [t] of samples) clocks.add(t);
			const T = [...clocks].sort((a, b) => a - b);

			const posRun = new Float64Array(T.length);
			const negRun = new Float64Array(T.length);
			let lo = 0, hi = 0;

			for (const entry of grp.metrics) {
				const {m, samples, gaps} = entry;
				const isStair = (m.type === C.SVG_GRAPH_TYPE_STAIRCASE);
				const series = new Array(T.length);

				// Two-pointer walk of the union axis against this metric's own
				// samples. At a foreign clock:
				//   - inside one of this metric's own gaps -> own = 0, .gap
				//     (metric contributes nothing; redraw breaks the polygon here)
				//   - otherwise, LINE -> linearly interpolate own between the
				//     metric's own neighbors (smooth top edge, no stair-step)
				//   - otherwise, STAIRCASE -> hold last own (step-after)
				//   - before first / after last own sample -> own = 0, .gap
				//     (do not extrapolate outside the metric's data window)
				let si = 0;
				let gi = 0;

				for (let i = 0; i < T.length; i++) {
					const t = T[i];
					while (si < samples.length && samples[si][0] < t) si++;

					let own, filled, gap, synth = false;

					let brk = false;

					if (si < samples.length && samples[si][0] === t) {
						own = samples[si][1];
						filled = false;
						gap = false;
						synth = samples[si][3] === true;
						// First sample of a non-first part: force a run break so
						// the missing-data hole shows even when no foreign clock
						// happened to land inside it.
						brk = samples[si][2] === true;
					}
					else {
						filled = true;
						while (gi < gaps.length && gaps[gi][1] <= t) gi++;
						const inGap = (gi < gaps.length && t > gaps[gi][0] && t < gaps[gi][1]);
						const left = si > 0 ? samples[si - 1] : null;
						const right = si < samples.length ? samples[si] : null;

						if (inGap || left === null || right === null) {
							own = 0;
							gap = true;
						}
						else if (isStair) {
							own = left[1];
							gap = false;
						}
						else {
							const r = (t - left[0]) / (right[0] - left[0]);
							own = left[1] + (right[1] - left[1]) * r;
							gap = false;
						}
					}

					let bottom, top;
					if (own >= 0) { bottom = posRun[i]; top = posRun[i] += own; }
					else          { bottom = negRun[i]; top = negRun[i] += own; }
					series[i] = {t, own, bottom, top, filled, gap, brk, synth};
					if (top > hi) hi = top;
					if (top < lo) lo = top;
				}

				entry.series = series;
			}

			grp.T = T;
			grp.lo = lo;
			grp.hi = hi;
		}

		// Cumulate bar groups. Server stacks per CLOCK (calculateBarPoints()
		// keys by [axisy][clock][group_index]), so key the running surface by
		// clock too - then metrics with different sample counts / intervals
		// each get a series entry for every one of their own polygons, and a
		// clock only one metric has simply gets that metric's bar sitting on
		// whatever the surface was at that clock (0 if nothing else landed
		// there yet).
		for (const grp of barGroups.values()) {
			const surface = new Map();  // clock -> {sum, pos, neg}
			let lo = 0, hi = 0;

			grp.entries = [];
			for (const m of grp.metrics) {
				const flat = []; this._forEachPoint(m, p => flat.push(p));
				const series = new Array(flat.length);

				for (let j = 0; j < flat.length; j++) {
					const clock = flat[j][0];
					const own = this._metricValueAt(m, flat[j]);

					let s = surface.get(clock);
					if (!s) { s = {sum: 0, pos: 0, neg: 0}; surface.set(clock, s); }

					// Drawn geometry rule (calculateBarPaths): ONE running sum
					// per stack, no sign split - value_from = sum so far,
					// value_to = sum + own. Splitting by sign here draws pixels
					// the server never would.
					const bottom = s.sum;
					const top = s.sum += own;

					// Extremes rule (calculateDimensions bar loop): positives
					// sum into the stack max, negatives into the stack min,
					// both anchored at 0.
					if (own >= 0) { if ((s.pos += own) > hi) hi = s.pos; }
					else          { if ((s.neg += own) < lo) lo = s.neg; }

					series[j] = {own, bottom, top};
				}

				grp.entries.push({m, series});
			}

			// Per-stack sign-split totals: what the server folds into the axis
			// extremes (incl. the log power search) for every bar stack.
			grp.stackExtents = [...surface.values()].map(s => ({min: s.neg, max: s.pos}));

			grp.lo = lo;
			grp.hi = hi;
		}

		return {areaGroups, barGroups};
	}

	/**
	 * Return true if every visible metric on both axes can be rescaled purely by
	 * regenerating <path d> - i.e. no stacked series, no bar series, no log axis.
	 */
	_canRescaleClientSide() {
		if (!this.#cr) return false;
		if (this._visibleMetrics().length === 0) return false;

		// Stacked metrics are re-stacked in _computeStacks(); no bail-out. A
		// stacked metric that flips sign within the window will produce a
		// self-intersecting fill polygon at the crossing - the server splits
		// such a metric into fragments (calculateStackedPoints L544-568) which
		// is a follow-up. The top line, axis, and hintbox are exact regardless.
		return true;
	}

	_xScale() {
		const d = this._svg_options.dims;
		return d3.scaleLinear()
			.domain([this.#cr.time_from, this.#cr.time_to])
			.range([d.x, d.x + d.w]);
	}

	// CMathHelper::safeMul replica (magnitude-sorted, result-dependent operand
	// order). The server's y pixel math runs through it; replicating the order
	// keeps the doubles bit-identical, so ceil() lands on the same pixel.
	static _safeMul(values) {
		values.sort((a, b) => Math.abs(a) - Math.abs(b));

		let result = values[0];
		let head = 1;
		let tail = values.length - 1;

		while (head <= tail) {
			result *= values[Math.abs(result) > 1 ? head++ : tail--];
		}

		return result;
	}

	/**
	 * Server-exact pixel mapping for drawn geometry. CSvgGraph computes
	 *   x = canvas_x + W - W * (till - clock') / range     (CSvgGraph.php:1173)
	 *   y = canvas_y + safeMul([H, max - v, 1/(max - min)]) (CSvgGraph.php:1188)
	 * and (int) ceil()s both. The client re-render must reproduce those pixels
	 * exactly when its domain equals the server's, or the first selection
	 * click nudges the drawn line by 1px (round vs ceil, float noise at
	 * integer boundaries). _pxY falls back to the d3 scale on axes without a
	 * server-shape linear domain (log, degraded, outlier-clipped).
	 *
	 * Callers fold the metric timeshift into clock before calling _pxX; that
	 * is bit-safe only because clocks and timeshift are integer seconds
	 * (integer double math is exact under either association). A fractional
	 * timeshift would silently break pixel parity.
	 */
	_pxX(clock) {
		const d = this._svg_options.dims;
		const range = (this.#cr.time_to - this.#cr.time_from) || 1;

		return Math.ceil(d.x + d.w - d.w * (this.#cr.time_to - clock) / range);
	}

	_pxY(yScale, v) {
		const sm = yScale.__rmeServerMap;

		if (!sm) {
			return Math.ceil(yScale(v));
		}

		const d = this._svg_options.dims;

		return Math.ceil(d.y + CWidgetSvgGraphRME._safeMul([d.h, sm.max - v, 1 / (sm.max - sm.min)]));
	}

	/**
	 * Bar pixel mapping. Bars do not ride the ceil'd path-point pipeline:
	 * calculateBarPaths() computes y = canvas_y + safeMul([H, max - v,
	 * 1/(max - min)]) (log: H * relative position), clamps to +/-2^16 and
	 * (int)-casts - a truncation toward zero, not a ceil. Falls back to the
	 * d3 scale, rounded and pinned to the canvas, when no server-shape
	 * domain is carried (outlier-clipped, degraded log).
	 */
	_pxBarY(yScale, v) {
		const d = this._svg_options.dims;
		const sm = yScale.__rmeServerMap;
		const s = yScale.__rmeCoreLog;
		let y;

		if (sm) {
			y = d.y + CWidgetSvgGraphRME._safeMul([d.h, sm.max - v, 1 / (sm.max - sm.min)]);
		}
		else if (s) {
			y = d.y + d.h * this._logRelativePosition(s, v);
		}
		else {
			return Math.max(d.y, Math.min(d.y + d.h, Math.round(yScale(v))));
		}

		return Math.trunc(Math.min(65536, Math.max(-65536, y)));
	}

	/**
	 * Axis-label/grid-row pixel mapping. The server positions both from the
	 * rows' relative position measured from the bottom:
	 *   y = canvas_y + canvas_height - round(canvas_height * relative_pos)
	 * (getValuesGridWithPosition() rounds the product first; CSvgGraphAxis /
	 * CSvgGraphGrid flip and add). Recomputing the fraction through the
	 * scale function is not bit-identical (log10(10**x) round trip on log
	 * axes; round-the-sum vs round-the-product at exact half-pixels), so
	 * callers pass the row's own relative_pos where the scale carries a
	 * server-shape domain.
	 */
	_tickY(yScale, v, rel = null) {
		const d = this._svg_options.dims;

		if (rel == null) {
			const sm = yScale.__rmeServerMap;

			if (!sm) {
				return Math.round(yScale(v));
			}

			rel = (v - sm.min) / (sm.max - sm.min);
		}

		return d.y + d.h - Math.round(d.h * rel);
	}

	_computeYDomain(sideKey /* 'left' | 'right' */) {
		const C = this.#cr.const;
		const side = (sideKey === 'left') ? C.GRAPH_YAXIS_SIDE_LEFT : C.GRAPH_YAXIS_SIDE_RIGHT;
		const cfg = this.#cr.axes[sideKey];
		const isLog = (cfg.scale === C.SVG_GRAPH_AXIS_SCALE_LOGARITHMIC);

		const clipMode = this.#clipOutliers;
		const wantPool = isLog || clipMode !== 'off';

		let lo = null, hi = null, loAll = null, hasBar = false;
		const pool = wantPool ? [] : null;

		for (const m of this._visibleMetrics()) {
			if (m.axisy !== side) continue;
			if (m.type === C.SVG_GRAPH_TYPE_BAR) hasBar = true;
			// Stacked metrics contribute via #stackCache below (cumulative), not
			// via their individual min/max.
			if (m.stacked === C.SVG_GRAPH_STACKED_ON) continue;
			// Log axis: use the smallest POSITIVE value so a stray zero does not
			// collapse the domain floor (server tracks left/right_y_min_positive
			// for the same reason). Track the plain minimum alongside so we can
			// fall back when NO visible metric on this side has any positive
			// sample - otherwise the domain would be null and the axis stale.
			const mn = isLog ? this._metricMinPositive(m) : this._metricMin(m);
			const mnAll = this._metricMin(m);
			const mx = this._metricMax(m);
			if (mn !== null && (lo === null || mn < lo)) lo = mn;
			if (mnAll !== null && (loAll === null || mnAll < loAll)) loAll = mnAll;
			if (mx !== null && (hi === null || mx > hi)) hi = mx;

			if (wantPool) {
				this._forEachPoint(m, p => {
					const v = this._metricValueAt(m, p);
					if (v !== null && isFinite(v)) pool.push(v);
				});
			}
		}

		if (isLog && lo === null) lo = loAll;

		// Pool cumulative-stack tops too so the clip is computed against what
		// is actually drawn, not the raw per-metric values.
		if (wantPool && this.#stackCache) {
			for (const grp of this.#stackCache.areaGroups.values()) {
				if (grp.axisy !== side) continue;
				for (const e of grp.metrics) for (const s of e.series) if (!s.gap) pool.push(s.top);
			}
			for (const grp of this.#stackCache.barGroups.values()) {
				if (grp.axisy !== side) continue;
				for (const e of grp.entries) for (const s of e.series) pool.push(s.top);
			}
		}

		// Log axis: raise the floor to a low percentile of the positive samples
		// so a handful of tiny outliers cannot compress the interesting range
		// into a sliver at the top of the canvas. 2% is conservative - real
		// wide-range data is barely affected; a couple of near-zero blips are
		// clamped to the bottom edge (.clamp(true) in _yScaleFor). Skip when
		// there are too few samples for a percentile to be meaningful, or when
		// the axis min is user-configured.
		if (isLog && lo !== null && cfg.min == null && pool && pool.length >= 25) {
			const pos = pool.filter(v => v > 0).sort((a, b) => a - b);
			if (pos.length >= 25) {
				const pfloor = pos[Math.floor(pos.length * 0.02)];
				if (pfloor > lo) lo = pfloor;
			}
		}

		// Outlier clip (header dropdown). Narrows the domain so an anomalous
		// spike/dip cannot own the scale; values outside are pinned to the
		// canvas edge (.clamp(true)). Never overrides an explicitly configured
		// axis min/max.
		if (clipMode !== 'off' && pool && pool.length >= 10) {
			pool.sort((a, b) => a - b);
			const q = p => pool[Math.min(pool.length - 1, Math.max(0, Math.floor((pool.length - 1) * p)))];

			let cLo, cHi;
			if (clipMode === 'aggressive') {
				cLo = q(0.05);
				cHi = q(0.95);
			}
			else { // 'mild' - Tukey/IQR fences
				const q1 = q(0.25), q3 = q(0.75);
				const iqr = q3 - q1;
				cLo = q1 - 1.5 * iqr;
				cHi = q3 + 1.5 * iqr;
			}

			if (isFinite(cLo) && isFinite(cHi) && cLo < cHi) {
				if (cfg.min == null && lo !== null && cLo > lo) lo = cLo;
				if (cfg.max == null && hi !== null && cHi < hi) hi = cHi;
			}
		}

		// Active overlays (trend / anomaly band) join the auto-scale so the
		// full envelope is drawable - but only on ends the user left automatic,
		// never against outlier clipping (which deliberately narrows the
		// domain), and not on a log axis (a ±2σ bound can be <= 0). Where the
		// extension is refused the overlay is cut at the edge instead (see
		// _drawOverlays). Each axis side extends independently from the
		// overlay extents of its own series.
		if (!isLog && clipMode === 'off' && (cfg.min == null || cfg.max == null)) {
			const ext = this._overlayExtents(sideKey);

			if (ext !== null) {
				if (cfg.min == null && lo !== null && ext[0] < lo) lo = ext[0];
				if (cfg.max == null && hi !== null && ext[1] > hi) hi = ext[1];
			}
		}

		// Fold in cumulative-stack extents for this side.
		if (this.#stackCache) {
			for (const grp of this.#stackCache.areaGroups.values()) {
				if (grp.axisy !== side) continue;
				if (lo === null || grp.lo < lo) lo = grp.lo;
				if (hi === null || grp.hi > hi) hi = grp.hi;
			}
			for (const grp of this.#stackCache.barGroups.values()) {
				if (grp.axisy !== side) continue;
				if (lo === null || grp.lo < lo) lo = grp.lo;
				if (hi === null || grp.hi > hi) hi = grp.hi;
			}
		}

		if (lo === null || hi === null) return null;

		// Bars are drawn from the axis zero line; make sure zero is inside the
		// domain so yScale(0) lands on-canvas (matches server behavior).
		if (hasBar && !isLog) {
			if (lo > 0) lo = 0;
			if (hi < 0) hi = 0;
		}

		if (cfg.min !== null && cfg.min !== undefined) lo = +cfg.min;
		if (cfg.max !== null && cfg.max !== undefined) hi = +cfg.max;

		if (lo === hi) {
			if (isLog && lo > 0) { lo = lo / 2; hi = hi * 2; }
			else if (lo === 0)   { hi = 1; }
			else                 { const pad = Math.abs(lo) * 0.05 || 1; lo -= pad; hi += pad; }
		}

		return [lo, hi];
	}

	/**
	 * Server-parity log scale (CORE_LOG_SCALE): extremes, rows and the
	 * value->pixel mapping are the graphs.inc.php ports, so a client repaint
	 * lands on the axis a server render would draw - including negative and
	 * mixed-sign data, which d3.scaleLog() cannot represent. The outlier-clip
	 * dropdown (client-only feature) narrows the AUTO inputs before the power
	 * search; it never alters the algorithm itself.
	 */
	_coreLogScale(sideKey, range) {
		const C = this.#cr.const;
		const side = (sideKey === 'left') ? C.GRAPH_YAXIS_SIDE_LEFT : C.GRAPH_YAXIS_SIDE_RIGHT;
		const cfg = this.#cr.axes[sideKey];
		const d = this._svg_options.dims;
		const clipMode = this.#clipOutliers;

		let dMin = null, dMax = null, min_pos = null, max_neg = null;
		const pool = clipMode !== 'off' ? [] : null;

		const fold = (v) => {
			if (v == null || !isFinite(v)) return;
			if (dMin === null || v < dMin) dMin = v;
			if (dMax === null || v > dMax) dMax = v;
			if (v > 0 && (min_pos === null || v < min_pos)) min_pos = v;
			if (v < 0 && (max_neg === null || v > max_neg)) max_neg = v;
			if (pool) pool.push(v);
		};

		for (const m of this._visibleMetrics()) {
			if (m.axisy !== side) continue;
			// Stacked metrics contribute via #stackCache below (cumulative).
			if (m.stacked === C.SVG_GRAPH_STACKED_ON) continue;
			const mn = this._metricMin(m);
			const mx = this._metricMax(m);
			const mp = this._metricMinPositive(m);
			const ng = this._metricMaxNegative(m);
			if (mn != null && (dMin === null || mn < dMin)) dMin = mn;
			if (mx != null && (dMax === null || mx > dMax)) dMax = mx;
			if (mp != null && (min_pos === null || mp < min_pos)) min_pos = mp;
			if (ng != null && (max_neg === null || ng > max_neg)) max_neg = ng;

			// The server folds every bar stack's 0-anchored sign-split sums
			// into the extremes, so a bar metric always contributes a 0 to
			// min/max (single-entry stack: min(0, v) / max(0, v)).
			if (m.type === C.SVG_GRAPH_TYPE_BAR) fold(0);

			if (pool) {
				this._forEachPoint(m, p => {
					const v = this._metricValueAt(m, p);
					if (v != null && isFinite(v)) pool.push(v);
				});
			}
		}

		// Cumulative stack extents join the inputs, like _computeYDomain().
		if (this.#stackCache) {
			for (const grp of this.#stackCache.areaGroups.values()) {
				if (grp.axisy !== side) continue;
				for (const e of grp.metrics) for (const st of e.series) if (!st.gap) fold(st.top);
			}
			for (const grp of this.#stackCache.barGroups.values()) {
				if (grp.axisy !== side) continue;
				// Server folds the per-stack sign-split totals, not every
				// intermediate stacking surface.
				for (const ext of grp.stackExtents) { fold(ext.min); fold(ext.max); }
			}
		}

		if (dMin === null || dMax === null) return null;

		// Outlier clip narrows the automatic bounds only (same quantiles as
		// the linear path in _computeYDomain).
		if (clipMode !== 'off' && pool && pool.length >= 10) {
			pool.sort((a, b) => a - b);
			const q = p => pool[Math.min(pool.length - 1, Math.max(0, Math.floor((pool.length - 1) * p)))];

			let cLo, cHi;
			if (clipMode === 'aggressive') {
				cLo = q(0.05);
				cHi = q(0.95);
			}
			else {
				const q1 = q(0.25), q3 = q(0.75);
				const iqr = q3 - q1;
				cLo = q1 - 1.5 * iqr;
				cHi = q3 + 1.5 * iqr;
			}

			if (isFinite(cLo) && isFinite(cHi) && cLo < cHi) {
				if (cfg.min == null && cLo > dMin) dMin = cLo;
				if (cfg.max == null && cHi < dMax) dMax = cHi;
			}
		}

		const calc_min = cfg.min == null;
		const calc_max = cfg.max == null;

		// Server input seeding (CSvgGraph.php:948): auto min falls back to 0,
		// auto max to 1 - PHP `?:` maps an all-zero extent to the fallback too.
		const min_in = calc_min ? (dMin || 0) : +cfg.min;
		const max_in = calc_max ? (dMax || 1) : +cfg.max;

		// Same row budget as the server (CSvgGraph.php:942, cell_height_min 30)
		// and the linear port in _linearScaleExtremes().
		const rows_max = Math.max(1, Math.floor(d.h / 30));
		const rows_min = Math.max(1, Math.floor(d.h / 45));

		const s = this._logScaleExtremes(min_in, max_in, min_pos, max_neg, calc_min, calc_max, rows_min, rows_max);
		s.has_zero = s.min <= 0 && s.max >= 0;

		const [r_bottom, r_top] = range;
		const scale = (v) => {
			// Relative position measures from the canvas top; clamp so an
			// out-of-scale sample pins to the edge instead of corrupting the
			// path geometry (same intent as .clamp(true) on the d3 scales).
			const frac = Math.max(0, Math.min(1, this._logRelativePosition(s, v)));
			return r_top + frac * (r_bottom - r_top);
		};
		scale.domain = () => [s.min, s.max];
		// Log marker for callers that feature-test d3.scaleLog.
		scale.base = () => 10;
		scale.__rmeCoreLog = s;

		return scale;
	}

	_yScaleFor(sideKey) {
		const C = this.#cr.const;
		const cfg = this.#cr.axes[sideKey];
		const d = this._svg_options.dims;
		const range = [d.y + d.h, d.y];
		const isLog = (cfg.scale === C.SVG_GRAPH_AXIS_SCALE_LOGARITHMIC);

		if (isLog && CWidgetSvgGraphRME.CORE_LOG_SCALE) {
			return this._coreLogScale(sideKey, range);
		}

		const dom = this._computeYDomain(sideKey);
		if (!dom) return null;

		const clip = (this.#clipOutliers !== 'off');

		if (!isLog) {
			// Port of the server's calculateGraphScaleExtremes() so client
			// re-render lands on the same domain the server would pick: same
			// (rows, interval) search, same up-only interval rounding, same
			// clearance rule. d3.scaleLinear().nice() is a rounds-nearest
			// one-shot and diverges (e.g., all-19 data → 22 vs server's 30).
			const units  = this._axisUnits(sideKey);
			const [dLo, dHi] = dom;
			// Exactly the server's routing (graphs.inc.php:612): only 's'
			// takes the calendar ladder ('uptime' and 'unixtime' are decimal
			// there), B/Bps take the binary ladder. '!'-prefixed units match
			// neither literal and land on decimal, like isBinaryUnits().
			const mode = units === 's' ? 's' : ((units === 'B' || units === 'Bps') ? 'binary' : 'decimal');

			const ext = this._linearScaleExtremes(
				dLo, dHi, mode, cfg.min == null, cfg.max == null, d.h
			);

			// .clamp(true) when outlier clipping is on so values outside the
			// narrowed domain pin to the canvas edge instead of drawing off it.
			// Carry the interval the domain search picked: ticks must tile it
			// (server rows = min + k*interval) or d3's own 1-2-5 step lands
			// off the niced extremes and the axis reads unevenly.
			const scale = d3.scaleLinear().domain([ext.min, ext.max]).range(range).clamp(clip);
			scale.__rmeTickIvl = ext.interval ?? null;
			// Server-exact pixel mapping for _pxY(); not when clipping, which
			// needs the d3 clamp (values outside the narrowed domain pin to
			// the canvas edge).
			if (!clip) {
				scale.__rmeServerMap = {min: ext.min, max: ext.max};
			}
			return scale;
		}

		// Log axis. _computeYDomain() already restricted lo to positive samples;
		// clamp defensively so scaleLog is always well-defined, and DO NOT call
		// .nice() — on a sub-decade span it inflates to [10^n, 10^(n+1)] and the
		// isolated metric ends up in a thin band. Tick placement is handled by
		// _yTicks() instead.
		let [lo, hi] = dom;
		if (!(hi > 0)) {
			// No positive data at all — a log axis is meaningless here; degrade
			// to linear so something sensible is drawn.
			return d3.scaleLinear().domain(dom).range(range).nice();
		}
		if (!(lo > 0)) lo = hi / 1e6;
		if (lo >= hi)  lo = hi / 2;

		// Small multiplicative headroom so the peak is not glued to the top
		// pixel (linear gets this from .nice(); log does not). Skip when the
		// axis Max is user-configured — honor it exactly.
		if (cfg.max == null) hi *= 1.05;

		// .clamp(true): a zero (or sub-lo) sample would otherwise map to
		// -Infinity and corrupt the path 'd'; clamp pins it to the canvas edge.
		return d3.scaleLog().domain([lo, hi]).range(range).clamp(true);
	}

	/**
	 * Attempt a full client-side re-render of paths, Y axes and horizontal grid
	 * lines for the currently selected/visible metrics. Returns true on success,
	 * false if the caller should fall back to _startUpdating().
	 */
	_rerenderClient() {
		if (!this.#cr) return false;

		// Until this pass succeeds, the axis on screen is the server's; the
		// visibility-only fallback keeps drawing layers on the server domain.
		this.#clientYLeft = null;
		this.#clientYRight = null;

		// Compute stacks first so both _canRescaleClientSide() (mixed-sign gate)
		// and _computeYDomain() (cumulative extents) can consult the result.
		this.#stackCache = this._computeStacks();

		if (!this._canRescaleClientSide()) {
			this.#stackCache = null;
			return false;
		}

		const C = this.#cr.const;
		const yLeft  = this._yScaleFor('left');
		const yRight = this._yScaleFor('right');

		// Grow (or restore) the left y-axis label column BEFORE building the
		// x-scale so paths/grid/overlays are drawn at the final geometry.
		this._fitYAxisColumns(yLeft, yRight);

		const xScale = this._xScale();
		const yFor   = (axisy) => (axisy === C.GRAPH_YAXIS_SIDE_RIGHT ? yRight : yLeft);

		this._applyVisibilityOnly();

		// Non-stacked series (line / staircase / points / bar).
		for (const m of this._visibleMetrics()) {
			if (m.stacked === C.SVG_GRAPH_STACKED_ON) continue;
			const g = m._g || this._getGraphLine(m.name);
			if (!g) continue;
			const ys = yFor(m.axisy);
			if (!ys) continue;
			this._redrawMetricPath(g, m, xScale, ys);
		}

		// Stacked line/staircase area groups.
		for (const grp of this.#stackCache.areaGroups.values()) {
			const ys = yFor(grp.axisy);
			if (!ys) continue;
			this._redrawStackedAreaGroup(grp, xScale, ys);
		}

		// Stacked bar groups.
		for (const grp of this.#stackCache.barGroups.values()) {
			const ys = yFor(grp.axisy);
			if (!ys) continue;
			this._redrawStackedBarGroup(grp, ys);
		}

		if (yLeft)  this._redrawAxis('left', yLeft);
		if (yRight) this._redrawAxis('right', yRight);
		this._redrawGrid(yLeft, yRight);

		if (yLeft)  this._redrawPercentile('left', yLeft);
		if (yRight) this._redrawPercentile('right', yRight);

		this._redrawSimpleTriggers(yLeft, yRight);

		this._reorderGraphElements();

		// Stacked redraws recreate the .svg-graph-area paths — reapply the
		// paint-only gradient swap (no-op with gradient off).
		this.#applyGradients();

		// Threshold engine re-paint from the pass-active scale of the BOUND
		// axis (INV-TH-2); runs after #applyGradients so threshold recoloring
		// wins the style.fill slot on opted-in datasets.
		this.#applyThresholds(this.#thAxisIsRight() ? yRight : yLeft);

		// Client-drawn layers (breach rail / reference line / overlays) are
		// membership- and scale-sensitive: recompute them from the visible
		// set at the pass-active scales, never leave the previous pass's group.
		this.#clientYLeft = yLeft;
		this.#clientYRight = yRight;
		this._redrawClientLayers();

		this.#stackCache = null;
		return true;
	}

	/**
	 * Recompute and reposition the percentile line for one axis over the
	 * currently visible non-stacked metrics (mirrors CSvgGraph::drawPercentiles:
	 * pool per-axis approximation values, sort, take the ceil(pct/100 * N)-1'th).
	 */
	_redrawPercentile(sideKey, yScale) {
		const C = this.#cr.const;
		const pct = this.#cr.axes[sideKey].percentile;
		if (pct == null) return;

		const side = (sideKey === 'left') ? C.GRAPH_YAXIS_SIDE_LEFT : C.GRAPH_YAXIS_SIDE_RIGHT;
		const g = this._svg.querySelector('g.svg-graph-percentile-' + side);
		if (!g) return;

		// Pool values from visible non-stacked metrics on this axis.
		const pool = [];
		for (const m of this._visibleMetrics()) {
			if (m.axisy !== side || m.stacked === C.SVG_GRAPH_STACKED_ON) continue;
			this._forEachPoint(m, p => {
				const v = this._metricValueAt(m, p);
				if (v != null && isFinite(v)) pool.push(v);
			});
		}

		const line = g.querySelector('line');
		const text = g.querySelector('text');

		if (pool.length === 0) {
			// Nothing on this axis to compute a percentile from — hide the line
			// until the selection changes (restored by _restoreServerFrame()).
			if (line) line.style.display = 'none';
			if (text) text.style.display = 'none';
			return;
		}

		pool.sort((a, b) => a - b);
		const idx = Math.max(0, Math.ceil(pct / 100 * pool.length) - 1);
		const value = pool[idx];

		const d = this._svg_options.dims;
		const y = Math.max(d.y, Math.min(d.y + d.h, Math.round(yScale(value))));
		const units = this._axisUnits(sideKey);
		// Unsigned axis: the label reads the absolute value, like the axis
		// scale labels (8.0 CSvgGraph::drawPercentiles); the line position
		// stays at the signed value.
		const label_value = this._axisUnsigned(sideKey) ? Math.abs(value) : value;
		const label = `${pct}th percentile: ${this._formatUnits(label_value, units)}`;

		if (line) {
			line.style.display = '';
			line.setAttribute('x1', d.x);
			line.setAttribute('x2', d.x + d.w);
			line.setAttribute('y1', y);
			line.setAttribute('y2', y);
		}
		if (text) {
			text.style.display = '';
			text.setAttribute('x', side === C.GRAPH_YAXIS_SIDE_RIGHT ? d.x + d.w - 4 : d.x + 4);
			text.setAttribute('y', y - 2);
			text.textContent = label;
		}
	}

	/**
	 * Show only selected-metric <g>s (or all, if nothing is selected) without
	 * touching geometry. Used both as the first step of a client rescale and as
	 * the graceful-degradation path when rescale is not possible.
	 */
	_applyVisibilityOnly() {
		this.hiddenLines.clear();

		const showAll = (this._selected_metrics.size === 0);
		for (const g of this._getAllGraphElements()) {
			const name = g.getAttribute('data-metric');
			if (showAll || this._selected_metrics.has(name)) {
				g.style.display = '';
			}
			else {
				g.style.display = 'none';
				this.hiddenLines.set(name, g);
			}
		}
	}

	_redrawMetricPath(g, m, xScale, yScale) {
		const C = this.#cr.const;
		const set = g.getAttribute('data-set');

		if (set === 'bar') {
			// Non-stacked bars only (stacked is gated out in _canRescaleClientSide).
			// Keep the server's X geometry (bar width, group placement, data-px);
			// only move each polygon's top (value) and base (zero line) in Y so the
			// hintbox parser — which reads polygon@points and data-px — keeps working.
			const flat = [];
			this._forEachPoint(m, p => flat.push(p));

			const polys = Array.from(g.querySelectorAll('polygon'));
			// Baseline = the mapping of value 0 (the bar stack sum starts
			// there), not the axis zero line.
			const y0 = this._pxBarY(yScale, 0);

			const n = Math.min(polys.length, flat.length);
			for (let i = 0; i < n; i++) {
				const p = flat[i];
				const v = this._metricValueAt(m, p);
				const yv = this._pxBarY(yScale, v);

				// Server order (CSvgGraphMetricsBar): "x1,y2 x2,y2 x2,y1 x1,y1"
				// where y2 = top-of-bar (value), y1 = baseline.
				const coords = polys[i].getAttribute('points').split(' ')
					.map(t => t.split(',').map(Number));
				if (coords.length === 4) {
					const x1 = coords[0][0];
					const x2 = coords[1][0];
					polys[i].setAttribute('points',
						`${x1},${yv} ${x2},${yv} ${x2},${y0} ${x1},${y0}`
					);
				}
				polys[i].setAttribute('label', this._formatMetricValue(m, v));
			}
			return;
		}

		if (set === 'points') {
			const flat = [];
			this._forEachPoint(m, p => flat.push(p));
			const circles = Array.from(g.querySelectorAll('circle'))
				.filter(c => !c.classList.contains('svg-point-highlight'));
			const n = Math.min(circles.length, flat.length);
			for (let i = 0; i < n; i++) {
				const p = flat[i];
				const v = this._metricValueAt(m, p);
				circles[i].setAttribute('cx', this._pxX(p[0] - m.timeshift));
				circles[i].setAttribute('cy', this._pxY(yScale, v));
				circles[i].setAttribute('label', this._formatMetricValue(m, v));
			}
			return;
		}

		// line / staircase: rebuild one shape PER PART so missing-data gaps
		// (missingdatafunc == NONE) are preserved and TREAT_AS_0 / LAST_KNOWN
		// synthetic points from the exporter are honored. Aux/area/whisker paths
		// are dropped for now — restored verbatim by _restoreServerFrame().
		if (m.points.length === 0) return;

		// CSvgTag::ZBX_STYLE_GRAPH_HIGHLIGHTED_VALUE — the hover highlight dot the
		// hintbox plugin repositions on every mousemove. It must survive rebuild.
		let highlight = g.querySelector('.svg-point-highlight');
		let point_r = 3;
		for (const c of g.querySelectorAll('circle')) {
			if (c === highlight) continue;
			const r = parseFloat(c.getAttribute('r'));
			if (isFinite(r) && r > 0) { point_r = r; break; }
		}

		// Clear everything except the highlight dot; we regenerate the data shapes.
		for (const child of Array.from(g.childNodes)) {
			if (child !== highlight) child.remove();
		}

		// Defensive: if the highlight dot was somehow missing, recreate it so the
		// hintbox plugin never dereferences undefined.
		if (!highlight) {
			highlight = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'circle');
			highlight.setAttribute('class', 'svg-point-highlight');
			highlight.setAttribute('cx', -10);
			highlight.setAttribute('cy', -10);
			highlight.setAttribute('r', point_r + 2);
			g.appendChild(highlight);
		}

		const isStair = (m.type === C.SVG_GRAPH_TYPE_STAIRCASE);
		const dims = this._svg_options.dims;
		const clampY = y => Math.max(dims.y, Math.min(dims.y + dims.h, y));
		const y0 = clampY(Math.round(yScale(0)));
		const isApproxAll = (m.approximation === C.APPROXIMATION_ALL);

		// Build a CSvgPath-format 'd' ("Mx,y Lx,y ...") for one part using the
		// given value accessor. Returns {d, firstX, lastX, pxs, pys, values} so
		// callers can reuse the already-computed coords/values instead of walking
		// the part again (labels, APPROXIMATION_ALL band reverse walk).
		const buildD = (part, valueOf) => {
			let d = '', prevY = 0, firstX = 0, lastX = 0;
			const pxs = [], pys = [], values = [];
			for (let i = 0; i < part.length; i++) {
				const p  = part[i];
				const v  = valueOf(p);
				const px = this._pxX(p[0] - m.timeshift);
				const py = this._pxY(yScale, v);
				pxs.push(px); pys.push(py); values.push(v);
				if (i === 0)      { d = 'M' + px + ',' + py; firstX = px; }
				else if (isStair) { d += ' L' + px + ',' + prevY + ' L' + px + ',' + py; }
				else              { d += ' L' + px + ',' + py; }
				prevY = py; lastX = px;
			}
			return {d, firstX, lastX, pxs, pys, values};
		};

		for (let part of m.points) {
			if (part.length === 0) continue;

			// LTTB downsample when a part carries far more samples than the
			// canvas has columns (a client-side resize can shrink the canvas
			// well below the width the server bucketed for): crisper lines,
			// cheaper redraws, and the hintbox snaps to retained REAL samples
			// so hover values stay exact.
			if (CWidgetSvgGraphRME.LTTB_DOWNSAMPLING && part.length > 2 * dims.w) {
				part = CWidgetSvgGraphRME._lttb(part, Math.max(2, Math.round(dims.w)),
					p => this._metricValueAt(m, p));
			}

			if (part.length === 1) {
				const p  = part[0];
				const v  = this._metricValueAt(m, p);
				const c  = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'circle');
				c.setAttribute('cx', this._pxX(p[0] - m.timeshift));
				c.setAttribute('cy', this._pxY(yScale, v));
				c.setAttribute('r', point_r);
				c.setAttribute('label', p[4] === 2 ? '' : this._formatMetricValue(m, v));
				g.appendChild(c);
				continue;
			}

			// --- main (labeled) line — the hintbox parser walks this ------------
			// Synthetic edge points (p[4] = 2) get a blank slot: drawn, never
			// a hover value. LTTB always retains part endpoints, so the flags
			// and values stay index-aligned.
			const main = buildD(part, p => this._metricValueAt(m, p));
			const labels = main.values.map((v, i) => part[i][4] === 2
				? ''
				: this._formatMetricValue(m, v));

			const path = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'path');
			path.setAttribute('d', main.d);
			path.setAttribute('label', labels.join(','));
			g.appendChild(path);

			// --- APPROXIMATION_ALL: min/max whisker outlines --------------------
			// Unlabeled .svg-graph-line-auxiliary paths; styling comes from the
			// server-emitted per-item CSS rule (stroke-width/opacity).
			let dMinRes = null, dMax = null;
			if (isApproxAll) {
				dMinRes = buildD(part, p => (p[2] ?? p[1]));
				dMax    = buildD(part, p => (p[3] ?? p[1])).d;

				for (const dAux of [dMinRes.d, dMax]) {
					const aux = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'path');
					aux.setAttribute('class', 'svg-graph-line-auxiliary');
					aux.setAttribute('d', dAux);
					g.appendChild(aux);
				}
			}

			// --- area fill (matches CSvgGraph::drawMetricsLine) -----------------
			let dArea;
			if (isApproxAll) {
				// Band between max (forward) and min (reverse). Reuse the
				// staircase-correct max 'd' for the top edge, then walk the min
				// coords already computed by buildD backwards.
				dArea = dMax;
				const minPx = dMinRes.pxs, minPy = dMinRes.pys;
				const n = part.length;
				dArea += ' L' + minPx[n - 1] + ',' + minPy[n - 1];
				if (isStair) {
					for (let i = n - 1; i >= 1; i--) {
						dArea += ' L' + minPx[i] + ',' + minPy[i - 1]
						       + ' L' + minPx[i - 1] + ',' + minPy[i - 1];
					}
				}
				else {
					for (let i = n - 2; i >= 0; i--) {
						dArea += ' L' + minPx[i] + ',' + minPy[i];
					}
				}
				dArea += ' Z';
			}
			else {
				// Reuse the main line 'd' verbatim (staircase-correct), then
				// close down to the zero line.
				dArea = main.d + ' L' + main.lastX + ',' + y0 + ' L' + main.firstX + ',' + y0 + ' Z';
			}

			const area = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'path');
			area.setAttribute('class', 'svg-graph-area');
			area.setAttribute('d', dArea);
			g.appendChild(area);
		}
	}

	/**
	 * Rebuild every stacked line/staircase metric in one (data_set, axisy) group.
	 * Emits per metric: a labeled top-line <path> in server 'd' format so the
	 * hintbox parser works, plus a closed .svg-graph-area fill polygon between
	 * the metric's cumulative top and cumulative bottom.
	 */
	_redrawStackedAreaGroup(grp, xScale, yScale) {
		const C = this.#cr.const;

		for (const entry of grp.metrics) {
			const m = entry.m;
			const g = m._g || this._getGraphLine(m.name);
			if (!g) continue;

			const isStair = (m.type === C.SVG_GRAPH_TYPE_STAIRCASE);

			let highlight = g.querySelector('.svg-point-highlight');
			for (const child of Array.from(g.childNodes)) {
				if (child !== highlight) child.remove();
			}
			if (!highlight) {
				highlight = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'circle');
				highlight.setAttribute('class', 'svg-point-highlight');
				highlight.setAttribute('cx', -10);
				highlight.setAttribute('cy', -10);
				highlight.setAttribute('r', 4);
				g.appendChild(highlight);
			}

			const S = entry.series;
			const N = S.length;
			if (N === 0) continue;

			// Precompute pixel coords once so the top line and both area edges
			// share the exact same vertices.
			const px   = new Array(N);
			const topY = new Array(N);
			const botY = new Array(N);
			for (let i = 0; i < N; i++) {
				px[i]   = Math.round(xScale(S[i].t - m.timeshift));
				topY[i] = Math.ceil(yScale(S[i].top));
				botY[i] = Math.ceil(yScale(S[i].bottom));
			}

			// --- fragmentation ----------------------------------------------------
			// Two passes:
			//  1. split S into contiguous non-.gap runs so a missing-data hole in
			//     THIS metric produces a real break in its top line and area
			//     (mirrors the server processing each part separately);
			//  2. within each run, split at zero-crossings as before so positive
			//     and negative parts stack on the correct surface. Crossings get
			//     lead/trail pinch vertices; gap boundaries are hard cuts (no
			//     lead/trail).
			const fragments = [];
			{
				// Pass 1: non-gap runs. Also break at .brk (first sample of a
				// new part) so a missing-data hole shows even when the union
				// axis has no foreign clock inside it.
				const runs = [];
				let ra = null;
				for (let i = 0; i < N; i++) {
					if (S[i].gap) {
						if (ra !== null) { runs.push([ra, i - 1]); ra = null; }
					}
					else if (S[i].brk && ra !== null) {
						runs.push([ra, i - 1]);
						ra = i;
					}
					else if (ra === null) {
						ra = i;
					}
				}
				if (ra !== null) runs.push([ra, N - 1]);

				// Pass 2: sign-flip fragmentation within each run.
				for (const [runA, runB] of runs) {
					const runStart = fragments.length;
					let a = runA;
					let sign = S[runA].own < 0 ? -1 : 1;

					for (let i = runA + 1; i <= runB; i++) {
						const s = S[i].own < 0 ? -1 : 1;
						if (s !== sign && S[i].own !== 0 && S[i - 1].own !== 0) {
							const p = S[i - 1], q = S[i];
							const r = p.own / (p.own - q.own);        // 0..1
							const tc = p.t + (q.t - p.t) * r;
							const xc = Math.round(xScale(tc - m.timeshift));
							fragments.push({
								a, b: i - 1,
								trail: {x: xc, y: botY[i - 1]}
							});
							a = i;
							sign = s;
						}
						else if (S[i].own !== 0) {
							sign = s;
						}
					}
					fragments.push({a, b: runB});

					// Attach leads within this run only (never across a gap).
					for (let f = runStart + 1; f < fragments.length; f++) {
						const prev = fragments[f - 1];
						if (prev.trail) {
							fragments[f].lead = {x: prev.trail.x, y: botY[fragments[f].a]};
						}
					}
				}
			}

			if (fragments.length === 0) continue;

			// --- emit one labeled top-line + one area per fragment ---------------
			// Filled-in (forward-fill) vertices and crossing pinches get an empty
			// label so the hintbox parser (which skips point_label === '') falls
			// through to the last REAL sample instead of showing a held value.
			const labelAt = i => (S[i].filled || S[i].synth) ? '' : this._formatMetricValue(m, S[i].own);

			for (const F of fragments) {
				const {a, b, lead, trail} = F;

				// top line ----------------------------------------------------------
				let dLine;
				const lbl = [];
				if (lead) {
					dLine = 'M' + lead.x + ',' + lead.y;
					lbl.push('');                                   // unlabeled crossing
					if (isStair) dLine += ' L' + px[a] + ',' + lead.y + ' L' + px[a] + ',' + topY[a];
					else         dLine += ' L' + px[a] + ',' + topY[a];
					lbl.push(labelAt(a));
				}
				else {
					dLine = 'M' + px[a] + ',' + topY[a];
					lbl.push(labelAt(a));
				}
				for (let i = a + 1; i <= b; i++) {
					if (isStair) dLine += ' L' + px[i] + ',' + topY[i - 1] + ' L' + px[i] + ',' + topY[i];
					else         dLine += ' L' + px[i] + ',' + topY[i];
					lbl.push(labelAt(i));
				}
				if (trail) {
					if (isStair) dLine += ' L' + trail.x + ',' + topY[b] + ' L' + trail.x + ',' + trail.y;
					else         dLine += ' L' + trail.x + ',' + trail.y;
					lbl.push('');                                   // unlabeled crossing
				}

				const line = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'path');
				line.setAttribute('d', dLine);
				line.setAttribute('label', lbl.join(','));
				g.appendChild(line);

				// area fill: reuse top-line d as the forward edge, then walk the
				// bottom edge back (reversed step-after for staircase).
				let dArea = dLine;
				const endX = trail ? trail.x : px[b];
				dArea += ' L' + endX + ',' + botY[b];
				if (isStair) {
					for (let i = b; i > a; i--) {
						dArea += ' L' + px[i] + ',' + botY[i - 1] + ' L' + px[i - 1] + ',' + botY[i - 1];
					}
				}
				else {
					for (let i = b - 1; i >= a; i--) {
						dArea += ' L' + px[i] + ',' + botY[i];
					}
				}
				if (lead) dArea += ' L' + lead.x + ',' + botY[a];
				dArea += ' Z';

				const area = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'path');
				area.setAttribute('class', 'svg-graph-area');
				area.setAttribute('d', dArea);
				g.appendChild(area);
			}
		}
	}

	/**
	 * Rebuild every stacked-bar metric in one (data_set, axisy) group. Server X
	 * geometry (bar width, data-px) is preserved; each polygon's y1/y2 become the
	 * metric's cumulative bottom/top so hiding a series collapses the stack.
	 */
	_redrawStackedBarGroup(grp, yScale) {
		for (const entry of grp.entries) {
			const m = entry.m;
			const g = m._g || this._getGraphLine(m.name);
			if (!g) continue;

			const polys = Array.from(g.querySelectorAll('polygon'));
			const n = Math.min(polys.length, entry.series.length);

			for (let i = 0; i < n; i++) {
				const {own, bottom, top} = entry.series[i];
				const yTop = this._pxBarY(yScale, top);
				const yBot = this._pxBarY(yScale, bottom);

				const coords = polys[i].getAttribute('points').split(' ')
					.map(t => t.split(',').map(Number));
				if (coords.length === 4) {
					const x1 = coords[0][0];
					const x2 = coords[1][0];
					polys[i].setAttribute('points',
						`${x1},${yTop} ${x2},${yTop} ${x2},${yBot} ${x1},${yBot}`
					);
				}
				polys[i].setAttribute('label', this._formatMetricValue(m, own));
			}
		}
	}

	/**
	 * Reposition simple-trigger threshold lines at the new Y scale. The threshold
	 * value is fixed (from the trigger expression), so this is a pure move — the
	 * value/label do not change with the legend selection. A trigger whose value
	 * falls outside the current domain is hidden (mirrors CSvgGraph::drawSimpleTriggers,
	 * which only emits a <g> when the value lies within [y_min, y_max]).
	 *
	 * Note: a trigger the SERVER did not draw (because it was outside the frame-0
	 * domain) has no <g> to move, so it stays absent even if the narrower client
	 * domain would now include it. That case needs the element created here — a
	 * follow-up if it matters in practice.
	 */
	_redrawSimpleTriggers(yLeft, yRight) {
		const cr = this.#cr;
		if (!cr || !Array.isArray(cr.simple_triggers) || cr.simple_triggers.length === 0) return;

		const C = cr.const;
		const d = this._svg_options.dims;

		for (const t of cr.simple_triggers) {
			const g = this._svg.querySelector('g.svg-graph-simple-trigger-' + t.index + '-' + t.axisy);
			if (!g) continue;

			const yScale = (t.axisy === C.GRAPH_YAXIS_SIDE_RIGHT) ? yRight : yLeft;
			if (!yScale) { g.style.display = 'none'; continue; }

			const y = Math.round(yScale(t.value));

			if (y < d.y || y > d.y + d.h) {
				g.style.display = 'none';
				continue;
			}

			g.style.display = '';

			const line = g.querySelector('line');
			const text = g.querySelector('text');
			if (line) {
				line.setAttribute('x1', d.x);
				line.setAttribute('x2', d.x + d.w);
				line.setAttribute('y1', y);
				line.setAttribute('y2', y);
			}
			if (text) {
				text.setAttribute('x', t.axisy === C.GRAPH_YAXIS_SIDE_RIGHT ? d.x + d.w - 4 : d.x + 4);
				text.setAttribute('y', y - 2);
			}
		}
	}

	/**
	 * Log-aware tick selection shared by _redrawAxis() and _redrawGrid().
	 *
	 *  - linear scale: d3's .ticks(n) with a light uniform thin.
	 *  - log scale spanning >= 1 decade: powers of 10 only (evenly spaced in
	 *    pixels), thinned by index if there are more decades than fit.
	 *  - log scale spanning < 1 decade: linear ticks over the domain (log of a
	 *    narrow band is visually linear, and scaleLog.ticks() often returns
	 *    nothing useful there).
	 */
	_yTicks(yScale, nTicks, units = '', unsigned = false) {
		// Server-parity log scale: the ported rows ARE the complete label set
		// (extremes included), positioned by the same relative-position
		// mapping the scale paints with - no thinning, no endpoint pinning.
		if (yScale.__rmeCoreLog) {
			const s = yScale.__rmeCoreLog;
			const rows = this._logScaleRows(s);
			// calculateLogarithmicGraphScaleValues: when no scale power sits
			// below 1s, the fraction folds into the seconds part instead of a
			// milliseconds part (ignore_milliseconds).
			const ignore_ms = (s.min_negative_power !== null && s.min_negative_power >= 0)
				|| (s.min_positive_power !== null && s.min_positive_power >= 0);
			return {
				ticks: rows.map(r => r.value),
				// Server-exact row fractions (measured from the bottom) so
				// _tickY() positions labels/grid rows without re-deriving the
				// fraction through the scale (a log10(10**x) round trip).
				relpos: rows.map(r => r.relative_pos),
				step: null,
				labels: units === 's'
					? rows.map(r => this._formatSeconds(unsigned ? Math.abs(r.value) : r.value, 3, true, ignore_ms))
					: null
			};
		}

		const isLog = typeof yScale.base === 'function';   // scaleLog exposes .base()
		const [lo, hi] = yScale.domain();
		let t;
		let emitHi = true;
		let step = null;

		const srvIvl = (!isLog && typeof yScale.__rmeTickIvl === 'number' && yScale.__rmeTickIvl > 0
				&& (hi - lo) / yScale.__rmeTickIvl <= 100)
			? yScale.__rmeTickIvl : null;

		if (srvIvl !== null) {
			// Core row construction (calculateGraphScaleValues,
			// graphs.inc.php:1124): min, then interior rows at
			// ceil(min/interval + k + 0.5) * interval while the row stays at
			// least half an interval below max, then max - so rows within
			// half an interval of either end are suppressed and off-grid
			// extremes still get their own labels.
			t = [lo];
			for (let k = 0; ; k++) {
				const v = Math.ceil(lo / srvIvl + k + 0.5) * srvIvl;
				if (v > hi - srvIvl * 0.5 || k > 100) break;
				t.push(v);
			}
			t.push(hi);
			step = ((units === 's' || units === 'uptime') && srvIvl >= 1) ? srvIvl : null;
			emitHi = false;
		}
		else if (!isLog && (units === 's' || units === 'uptime') && (hi - lo) / Math.max(2, nTicks) >= 1) {
			// Decimal-nice steps (4000, 8000, ...) format as "1h 6m", "2h 13m"
			// which overflow the server-sized label column. Snap to a
			// time-unit ladder so ticks land on whole s/m/h/d/... and format
			// down to the step's unit. _yScaleFor already niced the domain to
			// this ladder so hi is normally the last tick; when a static Max is
			// set (off-ladder), emitHi=false stops it duplicating the last
			// label.
			step = this._timeLadderStep((hi - lo) / Math.max(2, nTicks));
			t = [];
			for (let v = Math.ceil(lo / step) * step; v <= hi + 1e-9; v += step) t.push(v);
			emitHi = false;
		}
		else if (!isLog) {
			t = yScale.ticks(nTicks);
			if (t.length > nTicks * 1.5) {
				const step = Math.ceil(t.length / nTicks);
				t = t.filter((_, i) => i % step === 0);
			}
		}
		else {
			const span = Math.log10(hi) - Math.log10(lo);

			if (span < 1) {
				t = d3.ticks(lo, hi, nTicks);
			}
			else {
				// Powers of 10 covering the domain.
				const p0 = Math.ceil(Math.log10(lo) - 1e-9);
				const p1 = Math.floor(Math.log10(hi) + 1e-9);
				t = [];
				for (let p = p0; p <= p1; p++) t.push(Math.pow(10, p));

				if (t.length > nTicks) {
					const step = Math.ceil(t.length / nTicks);
					t = t.filter((_, i) => i % step === 0);
				}
				else if (t.length < 3) {
					// 1-2 decades: add 2x/5x sub-ticks so the axis is not too sparse.
					const sub = [];
					for (let p = p0 - 1; p <= p1; p++) {
						for (const k of [1, 2, 5]) {
							const v = k * Math.pow(10, p);
							if (v >= lo && v <= hi) sub.push(v);
						}
					}
					if (sub.length >= 2) t = sub;
				}
			}
		}

		// Always label the canvas floor and ceiling (matches the server, which
		// emits ticks at the resolved axis min/max). Drop any interior tick that
		// would sit within a line-height of an endpoint so the two labels never
		// crowd; then add the endpoints unconditionally. On a linear axis
		// .nice() usually already put round values at the extremes and this
		// reduces to a no-op; on log it pins the actual data min/max at the
		// edges with the decade marks in between.
		const yLo = yScale(lo);
		const yHi = yScale(hi);
		const minGapPx = 14;

		t = t.filter(v => {
			const y = yScale(v);
			if (Math.abs(y - yLo) < minGapPx) return false;
			if (emitHi && Math.abs(y - yHi) < minGapPx) return false;
			return true;
		});

		return {
			ticks: emitHi ? [lo, ...t, hi] : [lo, ...t],
			// Time-ladder step (seconds) so the axis formatter can emit exactly
			// down to that unit; null on decimal / log paths.
			step
		};
	}

	/**
	 * Format one y-axis tick label. For 's' on the time ladder, emit every
	 * non-zero part down to the step's unit (m step -> "...Nh Nm", h step ->
	 * "...Nd Nh") so consecutive ticks are always distinct regardless of how
	 * many unit boundaries the domain spans. Falls back to _formatUnits() for
	 * everything else. _fitYAxisColumns() grows the label column to fit.
	 */
	_axisTickLabel(v, units, step) {
		if (units !== 's' || step == null) {
			return this._formatUnits(v, units, true);
		}
		if (v === 0) return '0';

		const sign = v < 0 ? '-' : '';
		let n = Math.floor(Math.abs(v));
		if (n === 0) return this._formatSeconds(v, 2, true);   // sub-second safety

		// Finest level to emit: first level (y,M,d,h,m,s) whose base <= step.
		const levels = this.#sLevels;
		let floor = levels.length - 1;
		for (let i = 0; i < levels.length; i++) {
			if (levels[i][1] <= step) { floor = i; break; }
		}

		const parts = [];
		for (let i = 0; i <= floor; i++) {
			const [suf, mul] = levels[i];
			const q = Math.floor(n / mul);
			if (q > 0) {
				parts.push(q + suf);
				n -= q * mul;
			}
		}
		return parts.length ? sign + parts.join(' ') : '0';
	}

	_redrawAxis(sideKey, yScale) {
		const cls = sideKey === 'left' ? 'svg-graph-axis-left' : 'svg-graph-axis-right';
		const axisG = this._svg.querySelector('g.' + cls);
		if (!axisG) return;

		axisG.querySelectorAll('text').forEach(t => t.remove());

		const d = this._svg_options.dims;
		// Server puts left labels at x = axisX - 5 (text-anchor:end), right at
		// axisX + 5 (text-anchor:start). Derive from dims so a widened column
		// (via _fitYAxisColumns) is honored.
		const textX = sideKey === 'left' ? d.x - 5 : d.x + d.w + 5;
		const nTicks = Math.max(2, Math.floor(d.h / 30));
		const units = this._axisUnits(sideKey);
		const unsigned = this._axisUnsigned(sideKey);

		const {ticks, relpos, step, labels} = this._yTicks(yScale, nTicks, units, unsigned);
		ticks.forEach((v, i) => {
			const txt = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'text');
			txt.setAttribute('x', textX);
			txt.setAttribute('y', this._tickY(yScale, v, relpos ? relpos[i] : null));
			txt.textContent = labels ? labels[i] : this._axisTickLabel(unsigned ? Math.abs(v) : v, units, step);
			axisG.appendChild(txt);
		});
	}

	_redrawGrid(yLeft, yRight) {
		const gridG = this._svg.querySelector('g.svg-graph-grid');
		if (!gridG) return;
		const path = gridG.querySelector('path');
		if (!path) return;

		const d = this._svg_options.dims;

		// Preserve vertical (time) grid segments; regenerate horizontals from ticks.
		const dstr = path.getAttribute('d') || '';
		const segs = dstr.match(/M[^M]+/g) || [];
		const nums = s => (s.match(/-?\d+(?:\.\d+)?/g) || []).map(Number);
		const verticals = segs.filter(s => {
			const n = nums(s);
			return n.length >= 4 && n[0] === n[2]; // x1 == x2
		}).map(s => s.trim());

		const yScale = yLeft || yRight;
		const horizontals = [];
		if (yScale) {
			const nTicks = Math.max(2, Math.floor(d.h / 30));
			const units = this._axisUnits(yLeft ? 'left' : 'right');
			const {ticks, relpos} = this._yTicks(yScale, nTicks, units);
			// With a drawn x axis the server drops the bottom grid row — the
			// axis line already sits there (CSvgGraph::drawGrid() unsets the
			// value point at position 0).
			const hasXAxis = !!this._svg.querySelector('g.svg-graph-axis-bottom');
			ticks.forEach((v, i) => {
				const y = this._tickY(yScale, v, relpos ? relpos[i] : null);
				if (hasXAxis && y === d.y + d.h) return;
				horizontals.push(`M${d.x},${y} L${d.x + d.w},${y}`);
			});
		}

		path.setAttribute('d', verticals.join(' ') + ' ' + horizontals.join(' '));
	}

	_axisUnsigned(sideKey) {
		return !!(this.#cr && this.#cr.axes && this.#cr.axes[sideKey].unsigned);
	}

	// Stock 7.4 core draws the frame-0 scale and percentile labels signed; an
	// unsigned axis renders absolute values (calculateGraphScaleValues abs()es
	// at format time, so a formatted negative differs from its absolute
	// rendering only by the leading minus). Stripping that minus reproduces
	// the 8.0 frame; on a core that already rendered absolute labels this is
	// a no-op.
	_applyUnsignedAxisLabels() {
		if (!this.#cr || !this.#cr.const) return;
		const C = this.#cr.const;

		for (const sideKey of ['left', 'right']) {
			if (!this._axisUnsigned(sideKey)) continue;

			const axisG = this._svg.querySelector('g.svg-graph-axis-' + sideKey);
			if (axisG) {
				for (const t of axisG.querySelectorAll('text')) {
					t.textContent = t.textContent.replace(/^-/, '');
				}
			}

			const side = sideKey === 'left' ? C.GRAPH_YAXIS_SIDE_LEFT : C.GRAPH_YAXIS_SIDE_RIGHT;
			const pct = this._svg.querySelector('g.svg-graph-percentile-' + side + ' text');
			if (pct && pct.textContent) {
				pct.textContent = pct.textContent.replace(': -', ': ');
			}
		}
	}

	_axisUnits(sideKey) {
		const cfg = this.#cr.axes[sideKey];
		if (cfg.units !== null && cfg.units !== undefined) return cfg.units;

		const C = this.#cr.const;
		const side = (sideKey === 'left') ? C.GRAPH_YAXIS_SIDE_LEFT : C.GRAPH_YAXIS_SIDE_RIGHT;
		let found = null;
		for (const m of this._visibleMetrics()) {
			if (m.axisy !== side) continue;
			if (found === null) { found = m.units; }
			else if (found !== m.units) { return ''; }
		}
		return found ?? '';
	}

	#gradConfig() {
		// _initGraph() receives svg_options.data spread into one object, so the
		// merged widget config keys live directly on _svg_options.
		const d = this._svg_options ?? {};
		const intensity = Math.max(0, Math.min(100, +(d.gradient_intensity ?? 0))) / 100;

		return (+d.gradient === 1 && intensity > 0)
			? {intensity, dir: +d.gradient_direction === 1 ? 1 : 0}
			: null;
	}

	// Largest-triangle-three-buckets downsample of one part (rows keep their
	// original shape; valueOf supplies the y used for triangle areas). First
	// and last rows are always retained; every retained row is an original
	// sample, never an average - so labels/hover read real values.
	static _lttb(part, threshold, valueOf) {
		const n = part.length;
		if (threshold >= n || threshold < 3) {
			return part;
		}

		const out = [part[0]];
		const bucket = (n - 2) / (threshold - 2);
		let a = 0;

		for (let i = 0; i < threshold - 2; i++) {
			const rangeStart = Math.floor(i * bucket) + 1;
			const rangeEnd = Math.min(Math.floor((i + 1) * bucket) + 1, n - 1);

			// Average of the NEXT bucket is the triangle's third corner.
			const nextStart = rangeEnd;
			const nextEnd = Math.min(Math.floor((i + 2) * bucket) + 1, n);
			let avgX = 0;
			let avgY = 0;
			for (let j = nextStart; j < nextEnd; j++) {
				avgX += part[j][0];
				avgY += valueOf(part[j]);
			}
			const nextLen = Math.max(1, nextEnd - nextStart);
			avgX /= nextLen;
			avgY /= nextLen;

			const ax = part[a][0];
			const ay = valueOf(part[a]);
			let best = rangeStart;
			let bestArea = -1;
			for (let j = rangeStart; j < rangeEnd; j++) {
				const area = Math.abs((ax - avgX) * (valueOf(part[j]) - ay)
					- (ax - part[j][0]) * (avgY - ay));
				if (area > bestArea) {
					bestArea = area;
					best = j;
				}
			}

			out.push(part[best]);
			a = best;
		}

		out.push(part[n - 1]);
		return out;
	}

	// Donor-identical shade math (trafficmatrix #shade / #autoShadeFactor).
	static #shade(color, factor) {
		const c = d3.rgb(color);
		const target = factor >= 0 ? 255 : 0;
		const f = Math.abs(factor);

		return d3.rgb(
			Math.round(c.r + (target - c.r) * f),
			Math.round(c.g + (target - c.g) * f),
			Math.round(c.b + (target - c.b) * f)
		).formatHex();
	}

	#autoShadeFactor(base, intensity) {
		const c = d3.rgb(base);
		const lum = (0.299 * c.r + 0.587 * c.g + 0.114 * c.b) / 255;

		return lum > 0.5 ? -intensity : intensity;
	}

	// url(#...) paint for a base color; defs are created in THIS widget's svg and
	// keyed by base so identical fills reuse one <linearGradient>.
	#gradientFill(base, cfg) {
		if (!this.#grad_ids.has(base)) {
			let defs = this._svg.querySelector('defs.rme-grad-defs');

			if (!defs) {
				defs = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'defs');
				defs.setAttribute('class', 'rme-grad-defs');
				this._svg.insertBefore(defs, this._svg.firstChild);
			}
			if (this.#grad_ns === null) {
				this.#grad_ns = 'rmesvgg' + (CWidgetSvgGraphRME.#grad_seq++);
			}

			const id = `${this.#grad_ns}-${this.#grad_ids.size}`;
			const far = CWidgetSvgGraphRME.#shade(base, this.#autoShadeFactor(base, cfg.intensity));
			const grad = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'linearGradient');

			grad.setAttribute('id', id);
			grad.setAttribute('x1', '0');
			grad.setAttribute('x2', '0');
			grad.setAttribute('y1', cfg.dir === 1 ? '1' : '0');
			grad.setAttribute('y2', cfg.dir === 1 ? '0' : '1');

			for (const [off, color] of [[0, base], [1, far]]) {
				const stop = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'stop');
				stop.setAttribute('offset', String(off));
				stop.setAttribute('stop-color', color);
				grad.appendChild(stop);
			}

			defs.appendChild(grad);
			this.#grad_ids.set(base, id);
		}

		return `url(#${this.#grad_ids.get(base)})`;
	}

	// Swap the fill paint on filled renders (area fills, bar polygons) to the
	// per-metric gradient. Runs on frame 0 (#grad_ids cleared first — the svg is
	// replaced per server refresh) and after every client re-render (stacked
	// redraws recreate the area paths). Geometry is never touched.
	#applyGradients() {
		const cfg = this.#gradConfig();

		if (!cfg || !this._svg) {
			return;
		}

		for (const g of this._svg.querySelectorAll('g[data-metric]')) {
			let base = g.getAttribute('data-color') || '';
			if (!base) continue;
			if (!base.startsWith('#')) base = '#' + base;

			const paint = this.#gradientFill(base, cfg);

			for (const el of g.querySelectorAll('.svg-graph-area')) {
				el.style.fill = paint;
			}
			if (g.getAttribute('data-set') === 'bar') {
				for (const el of g.querySelectorAll('polygon')) {
					el.style.fill = paint;
				}
			}
		}
	}

	// ---------------------------------------------------------------------------
	// Threshold engine (THRESHOLDS-DESIGN.md §4; INV-TH-1 / INV-TH-2 above)
	// ---------------------------------------------------------------------------

	// Widget-level threshold config from the server data merge, or null when no
	// steps are configured. Rows arrive as sorted {value: float, color: 'RRGGBB'}
	// (values resolved server-side; the client never sees suffixed strings).
	#thConfig() {
		const d = this._svg_options ?? {};

		if (!Array.isArray(d.thresholds) || d.thresholds.length === 0) {
			return null;
		}

		return {
			rows: d.thresholds,
			source: +(d.th_source ?? 0),            // 0 = custom colors, 1 = scheme
			scheme: +(d.th_scheme ?? 0),
			scheme_reverse: +(d.th_scheme_reverse ?? 0) === 1,
			mode: +(d.th_mode ?? 0),                        // 0 = absolute, 1 = percentage
			fill: +(d.th_fill ?? 0),                        // 0 = none, 1 = banded
			fill_opacity: Math.max(0, Math.min(100, +(d.th_fill_opacity ?? 30))) / 100
		};
	}

	// Step colors: Custom -> row colors; Scheme -> the interpolator sampled at N
	// evenly spaced points (histogram idiom: d3['interpolate' + name], with
	// interpolateRgb-compatible output normalized to hex).
	#thStepColors(cfg) {
		if (cfg.source !== 1) {
			return cfg.rows.map(r => '#' + String(r.color ?? '').replace(/^#/, ''));
		}

		const base = d3['interpolate' + CWidgetSvgGraphRME.SCHEMES[cfg.scheme]] ?? d3.interpolateViridis;
		const interp = cfg.scheme_reverse ? t => base(1 - t) : base;    // hm_reverse idiom
		const n = cfg.rows.length;

		return cfg.rows.map((_, i) => d3.color(interp(n === 1 ? 1 : i / (n - 1))).formatHex());
	}

	// Threshold axis binding is CONFIG-declared:
	// LEFT by default, RIGHT iff every dataset is assigned to the right axis.
	// Computed server-side from dataset config (never from resolved metrics)
	// and shipped as th_axis.
	#thAxisIsRight() {
		return +(this._svg_options?.th_axis ?? this.#cr?.const?.GRAPH_YAXIS_SIDE_LEFT ?? 0)
			=== +(this.#cr?.const?.GRAPH_YAXIS_SIDE_RIGHT ?? 1);
	}

	// Value -> y mapping for the SERVER-rendered regime, built from the
	// reflection read-back domain of the BOUND axis (client_render
	// left_domain/right_domain). Returns null when the domain is unavailable
	// (read-back failed, no data on the bound axis, or a log scale with a
	// non-positive floor) — the caller degrades to hidden.
	#thServerScale() {
		const cr = this.#cr;
		const right = this.#thAxisIsRight();
		const dom = right ? cr?.right_domain : cr?.left_domain;

		if (!dom || !this._svg_options?.dims) {
			return null;
		}

		const d = this._svg_options.dims;
		const isLog = cr.axes[right ? 'right' : 'left'].scale === cr.const.SVG_GRAPH_AXIS_SCALE_LOGARITHMIC;

		if (isLog && dom.min <= 0) {
			return null;
		}

		return (isLog ? d3.scaleLog() : d3.scaleLinear())
			.domain([dom.min, dom.max])
			.range([d.y + d.h, d.y]);
	}

	// Main entry. Server regimes (frame 0 / restore) pass yLeft = null and the
	// positions come from the server-resolved domain. Client passes hand in
	// their own pass-active left scale — and when that is null (no VISIBLE
	// left-axis metrics, e.g. only right-axis metrics selected in the legend),
	// Absolute-mode thresholds DEGRADE TO HIDDEN for the pass instead of
	// falling back to the server domain: the axis labels on screen are stale
	// from an earlier pass, so server-domain positions would render against an
	// axis showing a different domain. Percentage mode positions in scale
	// space and needs no domain.
	#applyThresholds(yLeft = null, server_regime = false) {
		const cfg = this.#thConfig();

		if (!cfg || !this._svg || !this.#cr) {
			if (this.#th_nodes !== null) {
				this.#th_nodes.bands.remove();
				this.#th_nodes.lines.remove();
				this.#th_nodes = null;
			}
			return;
		}

		const d = this._svg_options.dims;
		const scale = yLeft ?? (server_regime ? this.#thServerScale() : null);
		const degrade = (cfg.mode === 0 && scale === null);

		const layers = this.#thEnsureLayers(cfg.rows.length);

		if (degrade) {
			layers.bands.style.display = 'none';
			layers.lines.style.display = 'none';
			return;
		}
		layers.bands.style.display = cfg.fill === 1 ? '' : 'none';
		layers.lines.style.display = '';

		const y1 = d.y + d.h;   // canvas bottom (gradient offset 0)
		const y2 = d.y;         // canvas top (gradient offset 1)

		// Raw (unclamped) y of a step value; Percentage positions in scale
		// space: v% of the canvas height from the bottom (50% = mid-canvas on
		// linear AND log axes by design).
		const yOf = (v) => cfg.mode === 1 ? y1 - (v / 100) * d.h : scale(v);
		const clampY = (y) => Math.max(y2, Math.min(y1, y));

		const colors = this.#thStepColors(cfg);
		const rows = cfg.rows;

		// Out-of-domain detection must test the VALUE, not the pixel: the
		// pass-active scale is clamped when outlier clip is on, so an
		// out-of-range value would otherwise pin to the canvas edge and draw
		// there instead of hiding. (Percentage values are bounded 0-100 by
		// validation and are always in scale space.)
		const dom = cfg.mode === 0 && scale !== null ? scale.domain() : null;
		const inDomain = (v) => dom === null || (v >= dom[0] && v <= dom[1]);

		for (let i = 0; i < rows.length; i++) {
			const {line, band} = this.#th_nodes.rows[i];
			const y = yOf(rows[i].value);

			// Line: hidden when outside the current domain (simple-trigger
			// idiom) — the node stays in the DOM so a narrower later domain can
			// reveal it (no frame-0 creation gap).
			if (!isFinite(y) || y < y2 || y > y1 || !inDomain(rows[i].value)) {
				line.style.display = 'none';
			}
			else {
				line.style.display = '';
				line.setAttribute('x1', d.x);
				line.setAttribute('x2', d.x + d.w);
				line.setAttribute('y1', Math.round(y));
				line.setAttribute('y2', Math.round(y));
				line.setAttribute('stroke', colors[i]);
			}

			// Band: from this step up to the next (topmost -> canvas top),
			// clamped to the canvas; zero-height bands hide.
			const yBottom = clampY(isFinite(y) ? y : y1);
			const yTop = clampY(i + 1 < rows.length && isFinite(yOf(rows[i + 1].value))
				? yOf(rows[i + 1].value)
				: y2);

			if (cfg.fill !== 1 || yBottom - yTop < 0.5) {
				band.style.display = 'none';
			}
			else {
				band.style.display = '';
				band.setAttribute('x', d.x);
				band.setAttribute('width', d.w);
				band.setAttribute('y', yTop);
				band.setAttribute('height', yBottom - yTop);
				band.setAttribute('fill', colors[i]);
				band.setAttribute('fill-opacity', String(cfg.fill_opacity));
			}
		}

		this.#thRecolor(cfg, colors, scale, y1, y2);
	}

	// Ensure the two top-level layers exist with the right paint order: bands
	// directly after the grid (UNDER every metric), lines above the metrics at
	// the overlay anchor (_reorderGraphElements() knows .rme-th-lines and keeps
	// metric groups under it). Both layers are outside every snapshotted
	// container (INV-TH-1) and hit-transparent (hintbox/sbox untouched).
	#thEnsureLayers(n_rows) {
		let nodes = this.#th_nodes;

		if (nodes === null || !nodes.bands.isConnected || nodes.rows.length !== n_rows) {
			if (nodes !== null) {
				nodes.bands.remove();
				nodes.lines.remove();
			}

			const mk = (cls) => {
				const g = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'g');
				g.setAttribute('class', cls);
				g.setAttribute('pointer-events', 'none');
				g.setAttribute('aria-hidden', 'true');   // decorative overlay
				return g;
			};

			nodes = {bands: mk('rme-th-bands'), lines: mk('rme-th-lines'), rows: []};

			for (let i = 0; i < n_rows; i++) {
				const band = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'rect');
				const line = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'line');

				// Module-owned line styling (deliberate: core trigger lines are
				// themed via frontend CSS the module must not depend on).
				line.setAttribute('stroke-width', '1');
				line.setAttribute('stroke-dasharray', '4,2');

				nodes.bands.appendChild(band);
				nodes.lines.appendChild(line);
				nodes.rows.push({band, line});
			}

			this.#th_nodes = nodes;
		}

		// (Re-)insert at the pinned anchors — idempotent, and self-heals after
		// DOM reshuffles. Bands: after the grid, else before the first metric
		// group, else append. Lines: before the first post-metric overlay.
		const grid = this._svg.querySelector('g.svg-graph-grid');
		const firstMetric = this._getAllGraphElements()[0] ?? null;

		if (grid !== null) {
			grid.after(nodes.bands);
		}
		else if (firstMetric !== null) {
			this._svg.insertBefore(nodes.bands, firstMetric);
		}
		else {
			this._svg.appendChild(nodes.bands);
		}

		const overlay_anchor = this._svg.querySelector(
			'.svg-graph-percentile, .svg-graph-simple-trigger, .svg-graph-problems, clipPath'
		);
		if (overlay_anchor !== null) {
			this._svg.insertBefore(nodes.lines, overlay_anchor);
		}
		else {
			this._svg.appendChild(nodes.lines);
		}

		return nodes;
	}

	// Per-dataset recoloring: value-mapped vertical gradients on stroke (and
	// fill where the dataset draws one). Pinned orientation (design §4):
	// x1 = x2, y1 = canvas BOTTOM, y2 = canvas TOP, so offset 0 = bottom and
	// offset(v) = (y1 - yClamped(v)) / (y1 - y2) maps ascending values to
	// ascending offsets. Hard = coincident stop pairs at each step (exact
	// flip); Gradient = ramp base -> step colors anchored at their offsets,
	// constant topmost color above. Stop offsets are rewritten IN PLACE per
	// pass — same gradient node, stable url() — so defs never leak.
	#thRecolor(cfg, colors, scale, y1, y2) {
		const C = this.#cr.const;
		const abs_ok = cfg.mode === 1 || scale !== null;

		const offOf = (v) => {
			if (cfg.mode === 1) {
				return Math.max(0, Math.min(1, v / 100));
			}
			const y = Math.max(y2, Math.min(y1, scale(v)));
			return (y1 - y) / (y1 - y2);
		};

		const side = this.#thAxisIsRight() ? C.GRAPH_YAXIS_SIDE_RIGHT : C.GRAPH_YAXIS_SIDE_LEFT;

		for (const m of this.#cr.metrics) {
			const coloring = +(m.threshold_coloring ?? 0);

			// Gates (design §5): opted-in, on the BOUND axis, non-stacked —
			// silently ignored otherwise. Inverted datasets are ignored too:
			// threshold levels are raw values, the inverted series draws in
			// negated space, and mapping levels across the flip is not built.
			if (coloring !== 1 && coloring !== 2) continue;
			if (m.axisy !== side || m.stacked === C.SVG_GRAPH_STACKED_ON) continue;
			if (m.invert === 1) continue;
			if (!m._g || !abs_ok) continue;

			let base = m.color || m._g.getAttribute('data-color') || '';
			if (!base) continue;
			if (!base.startsWith('#')) base = '#' + base;

			// Stop list per mode (design §4 tables; offset 0 = canvas bottom =
			// base dataset color in BOTH modes — the series only changes color
			// once it crosses the lowest step).
			const stops = [[0, base]];

			if (coloring === 1) {
				for (let i = 0; i < cfg.rows.length; i++) {
					const off = offOf(cfg.rows[i].value);
					stops.push([off, i === 0 ? base : colors[i - 1]]);
					stops.push([off, colors[i]]);
				}
			}
			else {
				for (let i = 0; i < cfg.rows.length; i++) {
					stops.push([offOf(cfg.rows[i].value), colors[i]]);
				}
			}
			stops.push([1, colors[colors.length - 1]]);

			const paint = this.#thGradientPaint(m.index, stops, y1, y2);

			for (const el of m._g.querySelectorAll('path:not(.svg-graph-area)')) {
				el.style.stroke = paint;
			}
			for (const el of m._g.querySelectorAll('circle')) {
				el.style.fill = paint;
			}
			// Threshold paint REPLACES the auto-shade def reference on the same
			// style.fill slot (design §4 precedence; #applyGradients ran first).
			for (const el of m._g.querySelectorAll('.svg-graph-area, polygon')) {
				el.style.fill = paint;
			}
		}
	}

	// Per-metric gradient def in the shared rme-grad-defs container, separate
	// id family (`-th-`). userSpaceOnUse with the pinned bottom-up orientation.
	#thGradientPaint(metric_index, stops, y1, y2) {
		let grad = this.#th_grads.get(metric_index);

		if (grad === undefined || !grad.isConnected) {
			let defs = this._svg.querySelector('defs.rme-grad-defs');

			if (!defs) {
				defs = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'defs');
				defs.setAttribute('class', 'rme-grad-defs');
				this._svg.insertBefore(defs, this._svg.firstChild);
			}
			if (this.#grad_ns === null) {
				this.#grad_ns = 'rmesvgg' + (CWidgetSvgGraphRME.#grad_seq++);
			}

			grad = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'linearGradient');
			grad.setAttribute('id', `${this.#grad_ns}-th-${metric_index}`);
			grad.setAttribute('gradientUnits', 'userSpaceOnUse');
			defs.appendChild(grad);
			this.#th_grads.set(metric_index, grad);
		}

		grad.setAttribute('x1', '0');
		grad.setAttribute('x2', '0');
		grad.setAttribute('y1', String(y1));
		grad.setAttribute('y2', String(y2));

		while (grad.firstChild) {
			grad.firstChild.remove();
		}
		for (const [off, color] of stops) {
			const stop = document.createElementNS(CWidgetSvgGraphRME.SVG_NS, 'stop');
			stop.setAttribute('offset', String(Math.max(0, Math.min(1, off))));
			stop.setAttribute('stop-color', color);
			grad.appendChild(stop);
		}

		return `url(#${grad.getAttribute('id')})`;
	}

	// User-profile timezone (from widget config): ALL time rendering and calendar math uses this zone — the
	// widget must read like every server-rendered Zabbix page, never like the browser's clock.
	static #tz = '';

	// One formatter per zone; Intl construction is expensive and axis relabeling runs on every rescale.
	static #abs_fmt = new Map();

	/**
	 * 'Y-m-d H:i:s' for an epoch, rendered in the user's PROFILE timezone (tz), not the browser's: the string
	 * halves of a time-period broadcast are re-parsed downstream in profile time, so browser-local rendering
	 * would shift the received range by the browser-vs-profile offset. Unknown/blank tz falls back to the
	 * browser zone (then both zones agree by construction or we can do no better client-side).
	 */
	static #fmtAbs(ts, tz) {
		// Out-of-range timestamps (e.g. aggregates over unixtime series) must degrade, never throw: Intl
		// raises RangeError past ECMAScript's Date bound (+-8.64e15 ms), which PHP date() cannot hit.
		const date = new Date(ts * 1000);

		if (isNaN(date.getTime())) {
			return '';
		}

		let fmt = CWidgetSvgGraphRME.#abs_fmt.get(tz ?? '');

		if (fmt === undefined) {
			let options = {
				year: 'numeric', month: '2-digit', day: '2-digit',
				hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
			};

			try {
				fmt = new Intl.DateTimeFormat('en-CA', {...options, timeZone: tz || undefined});
			}
			catch {
				fmt = new Intl.DateTimeFormat('en-CA', options);
			}

			CWidgetSvgGraphRME.#abs_fmt.set(tz ?? '', fmt);
		}

		const m = {};

		for (const part of fmt.formatToParts(date)) {
			m[part.type] = part.value;
		}

		return `${m.year}-${m.month}-${m.day} ${m.hour}:${m.minute}:${m.second}`;
	}

	static #fmtTs(ts, with_date = false) {
		const abs = CWidgetSvgGraphRME.#fmtAbs(ts, CWidgetSvgGraphRME.#tz);

		return with_date ? abs.slice(0, 16) : abs.slice(11, 16);
	}

	/**
	 * Rough JS port of PHP convertUnits() sufficient for axis tick labels. Not a
	 * fidelity guarantee — the goal is readability, not byte-for-byte match with
	 * the server-drawn first frame.
	 */
	/**
	 * @param {number}  v
	 * @param {string}  units
	 * @param {boolean} for_axis  When true, favor compactness over precision
	 *                            (currently: cap 's' units at 2 parts so the
	 *                            label fits the server-sized Y-axis column).
	 *                            DISPLAY DEVIATION (axis sink):
	 *                            core convertUnitsS emits 3 adjacent parts.
	 */
	/**
	 * Port of formatFloat() (include/func.inc.php:1377). 'decimals' is the max
	 * number of FIRST NON-ZERO decimals (not fixed places), 'decimals_exact'
	 * pads to exactly that many, with the same scientific-notation fallbacks as
	 * core. _formatUnits() routes every plain numeric label through this so
	 * client-drawn values match the server's convertUnits() output exactly.
	 */
	_formatFloatCore(number, {precision = 15, decimals = 0, decimals_exact = false,
			small_scientific = true, zero_as_zero = true} = {}) {
		if (zero_as_zero && number == 0) return '0';
		if (number === Infinity) return t('Infinity');
		if (number === -Infinity) return '-' + t('Infinity');

		const sign = number < 0 ? '-' : '';

		const [mant_s, exp_s] = number.toExponential(14).split('e');
		const mantissa = parseFloat(mant_s);
		const exponent = parseInt(exp_s, 10);

		// PHP round(): half away from zero, after pre-rounding the scaled value
		// to 15 significant digits so a binary artifact like 1.025 * 100 =
		// 102.4999... still ties at .5 (JS Math.round alone is half-up on the
		// raw binary value).
		const php_round = (x, dec) => {
			const f = Math.pow(10, dec);
			const y = parseFloat((x * f).toPrecision(15));
			return Math.sign(y) * Math.round(Math.abs(y)) / f;
		};

		const round_fn = (mantissa, exponent, dec) => {
			let mantissa_rounded = Math.abs(php_round(mantissa, dec));

			if (mantissa_rounded >= 10) {
				mantissa_rounded = 1;
				exponent++;
				dec++;
			}

			const digits = dec >= 0
				? mantissa_rounded.toFixed(dec).replace('.', '').replace(/0+$/, '')
				: '';

			return [digits, exponent, mantissa_rounded === Math.abs(mantissa)];
		};

		const format_fn = (sign, integer, fraction, exp = null) => {
			if (decimals_exact) {
				fraction = fraction.padEnd(decimals, '0');
			}

			return sign + integer + (fraction !== '' ? '.' + fraction : '')
				+ (exp !== null ? 'E' + (exp >= 0 ? '+' : '') + exp : '');
		};

		const [digits_dec, exponent_dec, precise_dec] = round_fn(mantissa, exponent,
			exponent >= 0
				? Math.min(exponent + decimals, precision - 1)
				: (decimals_exact ? exponent + decimals : decimals - 1));

		const [digits_sci, exponent_sci] = round_fn(mantissa, exponent, decimals);

		if (exponent_dec >= (precise_dec ? Math.min(15, precision + 3) : precision)
				|| small_scientific && (
					decimals_exact && exponent_sci < -1 && -exponent_sci + digits_sci.length > decimals + 1
						|| !decimals_exact && -exponent_sci + digits_sci.length > Math.min(15, precision + 3))) {
			return format_fn(sign, digits_sci[0] ?? '0', digits_sci.slice(1), exponent_sci);
		}
		else if (exponent_dec >= 0) {
			return format_fn(sign,
				digits_dec.slice(0, exponent_dec + 1).padEnd(exponent_dec + 1, '0'),
				digits_dec.slice(exponent_dec + 1));
		}
		else {
			return digits_dec !== ''
				? format_fn(sign, '0', '0'.repeat(-exponent_dec - 1) + digits_dec)
				: format_fn('', '0', '');
		}
	}

	_formatUnits(v, units, for_axis = false) {
		if (v === null || v === undefined || !isFinite(v)) return '';

		units = units ?? '';

		// '!'-prefixed units: literal, never power-converted; convertUnitsRaw
		// adds the literal unit to its blacklist (include/func.inc.php:684).
		if (units.startsWith('!')) {
			return this._formatFloatCore(v, {decimals: 4})
				+ (units.length > 1 ? ' ' + units.slice(1) : '');
		}

		// convertUnits() blacklist (include/func.inc.php:681) — never converted.
		if (units === '%' || units === 'ms' || units === 'rpm' || units === 'RPM') {
			return this._formatFloatCore(v, {decimals: 4}) + ' ' + units;
		}

		if (units === 'unixtime') {
			// Unixtime branch: v <= 0 -> Never; representable epoch ->
			// profile-timezone date (never browser-local); beyond ECMAScript's
			// Date bound -> raw number (PHP date() cannot hit it either).
			if (v <= 0) return t('Never');
			if (v <= 8.64e12) return CWidgetSvgGraphRME.#fmtAbs(v, CWidgetSvgGraphRME.#tz);
			return this._trimNumber(v);
		}

		if (units === 'uptime') {
			let s = Math.round(v);
			const days = Math.floor(s / this.#seconds_per_day); s -= days * this.#seconds_per_day;
			const h = Math.floor(s / this.#seconds_per_hour);   s -= h * this.#seconds_per_hour;
			const m = Math.floor(s / this.#seconds_per_min);    s -= m * this.#seconds_per_min;
			const p2 = n => String(n).padStart(2, '0');
			const hms = `${p2(h)}:${p2(m)}:${p2(s)}`;
			return days > 0 ? `${days} day${days === 1 ? '' : 's'}, ${hms}` : hms;
		}

		if (units === 's') {
			// convertUnitsS emits 3 adjacent parts (func.inc.php:407); axis
			// labels follow the same canon (columns are fitted to the labels).
			return this._formatSeconds(v, 3, for_axis);
		}

		// Port of convertUnitsRaw()'s numeric branch (include/func.inc.php:690):
		// empty units (value display) and |value| < 1 are never power-converted
		// and take up to 4 first-nonzero decimals; converted values walk the
		// power table (base 1024 for B/Bps — isBinaryUnits(), items.inc.php:1103)
		// and stop at the first formatted result below the base (4 decimals
		// unprefixed, 2 prefixed). Axis labels convert regardless of units, like
		// the scale rows built with ITEM_CONVERT_NO_UNITS (graphs.inc.php:1138).
		const do_convert = units !== '' || for_axis;

		if (!do_convert || Math.abs(v) < 1) {
			return this._formatFloatCore(v, {decimals: 4}) + (units !== '' ? ' ' + units : '');
		}

		const power_table = ['', 'K', 'M', 'G', 'T', 'P', 'E', 'Z', 'Y'];
		const unit_base = (units === 'B' || units === 'Bps') ? 1024 : 1000;
		let result = '0';
		let prefix = '';

		for (let power = 0; power < power_table.length; power++) {
			prefix = power_table[power];
			result = this._formatFloatCore(v / Math.pow(unit_base, power),
				{decimals: prefix === '' ? 4 : 2});

			if (Math.abs(parseFloat(result)) < unit_base) {
				break;
			}
		}

		const result_units = (parseFloat(result) == 0 ? '' : prefix) + units;

		return result + (result_units !== '' ? ' ' + result_units : '');
	}

	/**
	 * Port of PHP convertUnitsS() (include/func.inc.php): decompose a value in
	 * seconds into y / M / d / h / m / s / ms and emit at most three consecutive
	 * parts starting at the first non-zero one, so 5415 -> "1h 30m 15s",
	 * 190800 -> "2d 5h", 0.35 -> "350ms". Also the inverse of _isSeconds() used
	 * by the legend sorter, so a client-rescaled path's label round-trips through
	 * that parser.
	 */
	_formatSeconds(v, max_parts = 3, axis_subms = false, ignore_ms = false) {
		if (v === 0) return '0';

		const sign = v < 0 ? '-' : '';
		let abs = Math.abs(v);

		// PHP round(x, 2): pre-round to 15 significant digits, then half away
		// from zero (same helper as _formatFloatCore).
		const round2 = (x) => {
			const y = parseFloat((x * 100).toPrecision(15));
			return Math.sign(y) * Math.round(Math.abs(y)) / 100;
		};

		// Sub-second. Value sink (hintbox / legend / overlays) is core-exact:
		// convertUnitsS (func.inc.php:474) emits milliseconds with up to 2
		// first-nonzero decimals and never goes below ms. The axis sink
		// extends below 1ms so a µs- or ns-scale axis (e.g., NTP drift) gets
		// distinct tick labels instead of "< 1 ms" everywhere - a documented
		// DISPLAY DEVIATION, gated to the axis and strictly below 1ms.
		// Round-trips through _isSeconds() in the legend sorter, so the
		// extended suffixes must stay parseable there.
		if (abs < 1) {
			if (ignore_ms) {
				const sec = round2(abs);
				return sec > 0 ? sign + this._formatFloatCore(sec, {decimals: 2}) + 's' : '0';
			}
			if (!axis_subms || abs >= 1e-3) {
				const ms = this._formatFloatCore(abs * 1000, {decimals: 2});
				return ms === '0' ? '0' : sign + ms + 'ms';
			}
			for (const [suf, mul] of [['µs', 1e-6], ['ns', 1e-9]]) {
				if (abs >= mul) {
					return sign + this._trimNumber(abs / mul) + suf;
				}
			}
			return sign + this._trimNumber(abs * 1e9) + 'ns';
		}

		let intPart = Math.floor(abs);
		const frac = abs - intPart;

		// #sLevels is #sMultiplier without sub-second suffixes, largest -> smallest.
		const levels = this.#sLevels;
		const Y = levels[0][1];
		const MO = levels[1][1];

		const parts = [];
		let start = null;

		let years = Math.floor(intPart / Y);
		if (years > 0) {
			parts.push(['y', years]);
			intPart -= years * Y;
			start = 0;
		}

		const months = Math.floor(intPart / MO);

		if (months === 12) {
			// 12 thirty-day months fit inside a 365-day year remainder; core
			// rolls them into the year and drops every smaller part
			// (convertUnitsS, func.inc.php:428).
			parts.length = 0;
			parts.push(['y', start === null ? 1 : years + 1]);
		}
		else if (start === null || Math.ceil(Math.log10(years)) <= 15) {
			if (months > 0) {
				parts.push(['M', months]);
				intPart -= months * MO;
				if (start === null) start = 1;
			}

			// Days / hours / minutes: a window of at most three consecutive
			// levels from the first non-zero one ("level - start >= 2" in PHP).
			let level = 2;
			for (const [suf, mul] of [levels[2], levels[3], levels[4]]) {
				const q = Math.floor(intPart / mul);

				if (q > 0) {
					parts.push([suf, q]);
					intPart -= q * mul;
					if (start === null) start = level;
				}

				if (start !== null && level - start >= 2) break;

				level++;
			}

			// Seconds / milliseconds only if the window reaches that far.
			if (start === null || start >= 3) {
				if (ignore_ms) {
					// Scales with no sub-second power fold the fraction into
					// the seconds part (convertUnitsS ignore_milliseconds).
					const sec = intPart + round2(frac);
					if (sec > 0) parts.push(['s', this._formatFloatCore(sec, {decimals: 2})]);
				}
				else {
					if (intPart > 0) parts.push(['s', intPart]);

					if ((start === null || start >= 4) && frac > 0) {
						const ms = this._formatFloatCore(frac * 1000, {decimals: 2});
						if (parseFloat(ms) > 0) parts.push(['ms', ms]);
					}
				}
			}
		}
		// else: years alone exceed formatFloat's 15 significant digits; the
		// smaller parts are noise at that magnitude (func.inc.php:432).

		if (parts.length === 0) return '0';

		// Core formats every part through formatFloat (func.inc.php:496):
		// integers render unchanged, oversized parts go scientific.
		return sign + parts.slice(0, max_parts)
			.map(([suf, q]) => (typeof q === 'number' ? this._formatFloatCore(q, {decimals: 2}) : q) + suf)
			.join(' ');
	}

	_trimNumber(v) {
		const abs = Math.abs(v);
		let s;
		if (abs === 0)          s = '0';
		else if (abs >= 100)    s = v.toFixed(0);
		else if (abs >= 10)     s = v.toFixed(1);
		else if (abs >= 1)      s = v.toFixed(2);
		else                    s = v.toPrecision(2);
		// Strip trailing zeros ONLY after a decimal point (so "2000000" is left
		// alone but "1.40" -> "1.4" and "1.00" -> "1").
		return s.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
	}

	// ---------------------------------------------------------------------------
	// Legend interaction
	// ---------------------------------------------------------------------------

	_setupLegendClickHandlers() {
		const tooltip = this._addAddlGraphStyling();

		const legendContainer = this._body.querySelector('.svg-graph-legend');
		if (legendContainer) {
			// group, not list/listbox: in the statistic layout this same
			// element also holds the sort headers and value cells, which are
			// not valid list children.
			legendContainer.setAttribute('role', 'group');
			legendContainer.setAttribute('aria-label', t('Graph legend'));
		}

		// item -> metric-name, populated once per server refresh so click / aria /
		// opacity paths don't re-read span.textContent for every legend row.
		this._legendItemName = new Map();

		// Rendered stat-column headers (name column excluded), in order: the
		// aria value read-out below pairs each row's value cells with these so
		// announcements match whatever columns are configured.
		const stat_headers = legendContainer !== null
			? [...legendContainer.querySelectorAll('.svg-graph-legend-header:not(.svg-graph-legend-header-name)')]
				.map(h => h.textContent.trim())
			: [];

		this.legendItems.forEach((item) => {
			const span = item.querySelector('span');
			const metric = span.textContent;
			this._legendItemName.set(item, metric);

			// Toggleable series filter: checkbox is the valid standalone role
			// for an on/off state (aria-selected is only valid inside a
			// listbox/option tree, which the statistic layout cannot form).
			item.setAttribute('role', 'checkbox');
			item.setAttribute('tabindex', '0');

			// Adjacent value cells (statistic legend layout), one per rendered
			// stat column.
			const nextSiblings = [];
			let sibling = item.nextElementSibling;
			for (let i = 0; i < stat_headers.length && sibling; i++) {
				if (sibling.classList.contains('svg-graph-legend-value')) {
					nextSiblings.push(sibling);
				}
				sibling = sibling.nextElementSibling;
			}

			let valueText = '';
			if (stat_headers.length > 0 && nextSiblings.length === stat_headers.length) {
				valueText = nextSiblings
					.map((div, i) => `, ${stat_headers[i]} ${div.textContent.trim()}`)
					.join('');
				nextSiblings.forEach(div => {
					div.setAttribute('aria-hidden', 'true');
					// Full value on hover — the right-side layout may ellipsize
					// these cells when the panel is narrow.
					div.setAttribute('title', div.textContent.trim());
				});
			}

			const isSelected = this._selected_metrics.has(metric);
			item.setAttribute('aria-checked', isSelected ? 'true' : 'false');
			item.setAttribute('aria-label', `${metric}${valueText}`);

			this._addLegendHoverHandlers(item, span, metric, tooltip);

			const handleLegendInteraction = (e) => {
				this._toggleMetricSelection(metric, e.ctrlKey || e.metaKey);
			};

			item.addEventListener('click', handleLegendInteraction);

			item.addEventListener('keydown', (e) => {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					handleLegendInteraction(e);
				}
			});
		});
	}

	_updateLegendAriaAttributes() {
		this.legendItems.forEach(item => {
			const metric = this._legendItemName.get(item);
			const isSelected = this._selected_metrics.has(metric);
			item.setAttribute('aria-checked', isSelected ? 'true' : 'false');
		});
	}

	_setLegendOpacity() {
		const showAll = (this._selected_metrics.size === 0);
		this.legendItems.forEach(item => {
			const metric = this._legendItemName.get(item);
			item.style.opacity = (showAll || this._selected_metrics.has(metric)) ? '1' : '0.4';
		});
	}

	_getGraphLine(metric) {
		const escaped = metric
			.replace(/\\/g, '\\\\')
			.replace(/([\n\r\t\f\v])/g, ' ')
			.replace(/"/g, '\\"');
		return this._svg.querySelector(`g[data-metric="${escaped}"]`);
	}

	_getAllGraphElements() {
		return this._svg.querySelectorAll(
			'g[data-set="line"], g[data-set="bar"], g[data-set="points"], g[data-set="staircase"]'
		);
	}

	_reorderGraphElements() {
		const all = Array.from(this._getAllGraphElements());
		all.sort((a, b) =>
			parseInt(a.getAttribute('data-index') || '0', 10) - parseInt(b.getAttribute('data-index') || '0', 10)
		);

		// Insert metric groups just before the first post-metric overlay so they
		// keep painting UNDER percentiles / trigger lines / problem bands and
		// under the sbox + crosshair helper (server draw order is:
		// ... metrics, percentiles, triggers, problems, clipPath, sbox, helper).
		// .rme-th-lines is a post-metric overlay too (threshold lines paint
		// ABOVE series; the bands layer precedes the metrics and is not moved).
		const anchor = this._svg.querySelector(
			'.rme-th-lines, .svg-graph-percentile, .svg-graph-simple-trigger, .svg-graph-problems, clipPath'
		);
		for (const g of all) {
			if (anchor) this._svg.insertBefore(g, anchor);
			else        this._svg.appendChild(g);
		}
	}

	_addAddlGraphStyling() {
		const tooltip = document.createElement('div');
		tooltip.id = this._svg.id + '-' + this._widgetid;
		tooltip.className = 'rme-legend-item-tooltip';
		document.body.appendChild(tooltip);

		if (this._legend_tooltip_id !== null) {
			const oldTooltip = document.getElementById(this._legend_tooltip_id);
			if (oldTooltip) oldTooltip.remove();
		}

		this._legend_tooltip_id = tooltip.id;
		return tooltip;
	}

	_addLegendHoverHandlers(item, span, metric, tooltip) {
		const isTruncated = (el) => el.scrollWidth > el.clientWidth;

		item.addEventListener('mouseover', (e) => {
			if (isTruncated(span)) this._showTooltip(metric, e, tooltip);
		});
		item.addEventListener('mousemove', (e) => {
			if (tooltip.style.opacity === '1') this._showTooltip(metric, e, tooltip);
		});
		item.addEventListener('mouseout', () => {
			tooltip.style.opacity = '0';
		});
	}

	_showTooltip(text, event, tooltip) {
		const paddingDown = 25;
		const paddingRight = 10;
		tooltip.textContent = text;
		tooltip.style.opacity = '1';
		tooltip.style.left = '-9999px';
		tooltip.style.top = '-9999px';
		const r = tooltip.getBoundingClientRect();

		// Clamp in viewport space (clientX/Y vs innerWidth/Height), then place
		// in document space - the tooltip is position:absolute, so mixing
		// pageX with viewport bounds misclamps as soon as the page is scrolled.
		let vLeft = event.clientX + paddingRight;
		let vTop = event.clientY + paddingDown;
		if (vLeft + r.width > window.innerWidth)  vLeft = window.innerWidth - r.width - paddingRight;
		if (vTop + r.height > window.innerHeight) vTop = window.innerHeight - r.height - paddingDown;

		tooltip.style.left = `${vLeft + window.scrollX}px`;
		tooltip.style.top = `${vTop + window.scrollY}px`;
	}

	// ---------------------------------------------------------------------------
	// Aggregation switcher (widget header button + dropdown)
	// ---------------------------------------------------------------------------

	_addGraphDisplayMenu() {
		const widgetHeader = this._container.querySelector('.dashboard-grid-widget-header');
		if (!widgetHeader || widgetHeader.querySelector('.rme-graph-display-trigger')) {
			return;
		}

		const trigger = document.createElement('button');
		trigger.type = 'button';
		trigger.className = 'rme-graph-display-trigger';
		trigger.setAttribute('aria-label', t('Graph display options'));
		trigger.setAttribute('aria-haspopup', 'true');
		trigger.setAttribute('aria-expanded', 'false');

		const tooltip = document.createElement('div');
		tooltip.className = 'rme-graph-trigger-tooltip';
		tooltip.setAttribute('role', 'tooltip');
		document.body.appendChild(tooltip);
		this._agg_tooltip = tooltip;

		trigger.addEventListener('mouseenter', (e) => {
			tooltip.style.opacity = '1';
			this._showTooltip(t('Graph display options'), e, tooltip);
		});
		trigger.addEventListener('mousemove', (e) => {
			tooltip.style.opacity = '0';
			this._showTooltip(t('Graph display options'), e, tooltip);
		});
		trigger.addEventListener('mouseleave', () => { tooltip.style.opacity = '0'; });

		trigger.innerHTML = `
			<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
				viewBox="0 0 24 24" fill="none" stroke="currentColor"
				stroke-width="3" stroke-linecap="round" stroke-linejoin="round"
				aria-hidden="true">
				<line x1="4" y1="6"  x2="20" y2="6"/>
				<line x1="4" y1="12" x2="16" y2="12"/>
				<line x1="4" y1="18" x2="12" y2="18"/>
			</svg>
		`;

		// Runtime defaults can put the widget into a non-default state before
		// the panel is ever opened - the trigger dot must say so.
		trigger.classList.toggle('active', this.#aggOverrideActive !== 'original'
			|| this.#clipOutliers !== 'off' || this.#compareMode !== 'off'
		);

		trigger.addEventListener('click', (e) => {
			e.stopPropagation();
			this._toggleGraphDisplayMenu(trigger);
		});

		trigger.addEventListener('keydown', (e) => {
			if (e.key === 'Enter' || e.key === ' ') {
				e.preventDefault();
				this._toggleGraphDisplayMenu(trigger);
			}
		});

		const widgetTitle = widgetHeader.querySelector('h4');
		widgetHeader.insertBefore(trigger, widgetTitle ? widgetTitle.nextSibling : null);
	}

	// Runtime display controls are declared here; the panel renderer, keyboard
	// and aria wiring in _toggleGraphDisplayMenu() are generic. Adding a future
	// runtime control = one more descriptor (id, label, options, optional
	// enabled() gate, get/set against the staged copy; an option may carry
	// custom: true to attach a validated free-text input).
	// Mirrors the server's resetUnusedAxes (RMECSvgGraphHelper.php:1718): an
	// axis renders only when it is shown in config (lefty/righty, default on)
	// AND at least one data set is assigned to it. Permissive before the
	// first payload arrives.
	_axisShown(side) {
		const field_on = ((side === 1 ? this._fields.righty : this._fields.lefty) ?? 1) != 0;
		const metrics = this.#cr?.metrics;

		return field_on && (metrics == null || metrics.some(m => (m.axisy ?? 0) === side));
	}

	_displayControlGroups(staged) {
		return [
			{
				id: 'view',
				label: t('View'),
				expanded: true,
				help: t('Switch between the configured metrics and runtime aggregations of them (sum, avg, min, max, or each metric separately).'),
				options: [
					{value: 'original', label: t('Default view'), tip: t('Shows the original metrics as they were configured in the widget')},
					{value: 'sum', label: t('Aggregate sum'), tip: t('Sums all the metrics')},
					{value: 'avg', label: t('Aggregate avg'), tip: t('Averages all metrics')},
					{value: 'min', label: t('Aggregate min'), tip: t('Displays the minimum of all metrics')},
					{value: 'max', label: t('Aggregate max'), tip: t('Displays the maximum of all metrics')},
					{value: 'each', label: t('Each metric'), tip: t('Displays each metric individually, showing the host and metric name')}
				],
				get: () => staged.view,
				set: v => { staged.view = v; }
			},
			{
				id: 'interval',
				label: t('Interval'),
				help: t('Bucket size for the runtime aggregation. Auto picks a size from the displayed time range.'),
				// Inert outside the aggregate views: 'original' sends the
				// configured per-dataset intervals, 'each' is unaggregated
				// (function 0 - the server never reads the interval).
				enabled: () => staged.view !== 'original' && staged.view !== 'each',
				disabled_tip: t('Interval applies to aggregate views'),
				layout: 'row',
				custom_key: 'interval_custom',
				custom_rx: CWidgetSvgGraphRME.AGG_INTERVAL_RX,
				custom_placeholder: t('e.g. 90s, 15m, 2h'),
				custom_label: t('Custom interval'),
				options: [
					{value: 'auto', label: `${t('Auto')} (${this._formatAggInterval(this._autoAggIntervalSeconds())})`,
						tip: t('Bucket size chosen from the displayed time range'), break: true},
					{value: '1m', label: '1m'}, {value: '5m', label: '5m'}, {value: '10m', label: '10m'},
					{value: '30m', label: '30m', break: true},
					{value: '1h', label: '1h'}, {value: '2h', label: '2h'}, {value: '3h', label: '3h'},
					{value: '6h', label: '6h'}, {value: '12h', label: '12h', break: true},
					{value: '1d', label: '1d'}, {value: '2d', label: '2d'}, {value: '7d', label: '7d'},
					{value: '30d', label: '30d', break: true},
					{value: '3M', label: '3M'}, {value: '6M', label: '6M'}, {value: '1y', label: '1y', break: true},
					{value: 'other', label: t('Other…'), custom: true, tip: t('Custom interval')}
				],
				get: () => staged.interval_mode,
				set: v => { staged.interval_mode = v; }
			},
			{
				id: 'compare',
				label: t('Compare'),
				help: t('Overlay dashed ghost lines showing the same series from an earlier period. Disabled when more than %1$s series are visible.')
					.replace('%1$s', CWidgetSvgGraphRME.COMPARE_MAX_SERIES),
				// Ghost twins double the drawn series; past the cap the graph
				// is spaghetti - the group disables with the reason visible,
				// but an ACTIVE compare can always be turned Off.
				enabled: () => staged.compare_mode !== 'off'
					|| (this._realSeriesCount() ?? 0) <= CWidgetSvgGraphRME.COMPARE_MAX_SERIES,
				disabled_tip: t('Compare supports up to %1$s visible series')
					.replace('%1$s', CWidgetSvgGraphRME.COMPARE_MAX_SERIES),
				custom_key: 'compare_custom',
				custom_rx: CWidgetSvgGraphRME.COMPARE_OFFSET_RX,
				custom_placeholder: t('e.g. 12h, 1d, 2w'),
				custom_label: t('Custom offset'),
				options: [
					{value: 'off', label: t('Off')},
					{value: 'prev', label: t('Previous period'), tip: t('Shift equals the displayed window length')},
					{value: '1d', label: t('1 day')},
					{value: '1w', label: t('1 week')},
					{value: 'other', label: t('Other…'), custom: true, tip: t('Custom offset')}
				],
				get: () => staged.compare_mode,
				set: v => { staged.compare_mode = v; }
			},
			{
				id: 'refline',
				label: t('Reference line'),
				help: t('Draw a dashed horizontal marker at a fixed left-axis value. Suffixes are accepted (K/M/G/T, 1024-based, and s/m/h/d/w). Hidden when the value falls outside the axis range.'),
				custom_key: 'refline_value',
				custom_rx: CWidgetSvgGraphRME.AXIS_VALUE_RX,
				custom_placeholder: t('e.g. 95, 100G'),
				custom_label: t('Reference line value'),
				options: [
					{value: 'off', label: t('Off')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Custom value')}
				],
				get: () => staged.refline_mode,
				set: v => { staged.refline_mode = v; }
			},
			{
				id: 'overlays',
				label: t('Overlays'),
				help: t('Analytic overlays computed from the drawn points: a least-squares trend line and a rolling mean ± 2σ band, each series through its own axis. Limited to %1$s visible series - hide or isolate series via the legend to enable.')
					.replace('%1$s', CWidgetSvgGraphRME.OVERLAY_MAX_SERIES),
				enabled: () => staged.overlays !== 'off'
					|| this._overlayEligibleMetrics().length <= CWidgetSvgGraphRME.OVERLAY_MAX_SERIES,
				disabled_tip: t('Overlays support up to %1$s visible series')
					.replace('%1$s', CWidgetSvgGraphRME.OVERLAY_MAX_SERIES),
				options: [
					{value: 'off', label: t('Off')},
					{value: 'trend', label: t('Trend line'), tip: t('Least-squares fit per series')},
					{value: 'band', label: t('Anomaly band'), tip: t('Rolling mean ± 2σ per series')},
					{value: 'both', label: t('Trend + band')},
					{value: 'forecast', label: t('Forecast'),
						tip: t('Least-squares fit up to 75% of the window or the last sample, whichever is earlier; dashed prediction with a ±2σ cone from there to the window end')},
					{value: 'pband', label: t('Percentile band'),
						tip: t('p10–p90 of the window per series')}
				],
				get: () => staged.overlays,
				set: v => { staged.overlays = v; }
			},
			{
				id: 'clip',
				label: t('Outlier clipping'),
				help: t('Narrow the Y axis to the typical range so spikes do not flatten the graph (IQR or percentile fences).'),
				options: [
					{value: 'off', label: t('Off'), tip: t('Show the full data range')},
					{value: 'mild', label: t('Mild'), tip: t('IQR fences (Q1 – 1.5·IQR … Q3 + 1.5·IQR)')},
					{value: 'aggressive', label: t('Aggressive'), tip: t('5th–95th percentile')}
				],
				get: () => staged.clip,
				set: v => { staged.clip = v; }
			},
			{
				id: 'draw',
				section: 'drawopts',
				label: t('Draw options'),
				help: t('Override how every data set is drawn (line, points, staircase, or bar) and the area fill strength under lines and staircases (0 = none, 10 = solid).'),
				sub_label: t('Draw type'),
				layout: 'row',
				options: [
					// break: line 1 = label + Default, line 2 = the concrete
					// draw types, left-aligned under Default.
					{value: 'default', label: t('Default'), tip: t('Draw types as configured per data set'), break: true},
					{value: '0', label: t('Line')},
					{value: '1', label: t('Points')},
					{value: '2', label: t('Staircase')},
					{value: '3', label: t('Bar')}
				],
				get: () => staged.draw,
				set: v => { staged.draw = v; }
			},
			{
				id: 'fill',
				section: 'drawopts',
				sub_label: t('Fill'),
				custom_key: 'fill_custom',
				custom_rx: CWidgetSvgGraphRME.FILL_RX,
				custom_label: t('Custom fill'),
				// Slider instead of preset rows (the dataset form renders
				// fill as a range control too); keeps the section two rows.
				custom_slider: {min: 0, max: 10, step: 1},
				options: [
					{value: 'default', label: t('Default'), tip: t('Fill as configured per data set')},
					{value: 'other', label: t('Custom…'), custom: true, tip: t('Fill strength 0 - 10')}
				],
				get: () => staged.fill_mode,
				set: v => { staged.fill_mode = v; }
			},
			{
				id: 'multiplier',
				label: t('Multiplier'),
				help: t('Multiply every drawn value by a fixed factor (e.g. 8 for bytes to bits). Applies to all data sets.'),
				custom_key: 'multiplier_value',
				custom_rx: CWidgetSvgGraphRME.REF_VALUE_RX,
				custom_placeholder: t('e.g. 8, 0.001'),
				custom_label: t('Custom multiplier'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Multipliers as configured per data set')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Custom multiplier')}
				],
				get: () => staged.multiplier_mode,
				set: v => { staged.multiplier_mode = v; }
			},
			{
				id: 'axscale_l',
				section: 'axes',
				label: t('Axes'),
				help: t('Override the Y axis scale and fixed min/max bounds, per side. Bounds shape the server-computed domain; outlier clipping narrows it afterwards. Logarithmic needs positive values to show.'),
				sub_label: t('Scale'),
				summary_label: t('Left scale'),
				divider: t('Left axis'),
				layout: 'row',
				enabled: () => staged.axscale_l !== 'default' || this._axisShown(0),
				disabled_tip: t('Left axis is not shown (hidden in Axes or has no data sets)'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Scale as configured in Axes')},
					{value: '0', label: t('Linear')},
					{value: '1', label: t('Logarithmic')}
				],
				get: () => staged.axscale_l,
				set: v => { staged.axscale_l = v; }
			},
			{
				id: 'axmin_l',
				section: 'axes',
				sub_label: t('Min'),
				summary_label: t('Left min'),
				layout: 'row',
				enabled: () => staged.axmin_l_mode !== 'default' || this._axisShown(0),
				disabled_tip: t('Left axis is not shown (hidden in Axes or has no data sets)'),
				custom_key: 'axmin_l_value',
				custom_rx: CWidgetSvgGraphRME.AXIS_VALUE_RX,
				custom_placeholder: t('e.g. 0, 1K, 5m'),
				custom_label: t('Left axis min value'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Calculated, or as configured in Axes')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Fixed minimum')}
				],
				get: () => staged.axmin_l_mode,
				set: v => { staged.axmin_l_mode = v; }
			},
			{
				id: 'axmax_l',
				section: 'axes',
				sub_label: t('Max'),
				summary_label: t('Left max'),
				layout: 'row',
				enabled: () => staged.axmax_l_mode !== 'default' || this._axisShown(0),
				disabled_tip: t('Left axis is not shown (hidden in Axes or has no data sets)'),
				custom_key: 'axmax_l_value',
				custom_rx: CWidgetSvgGraphRME.AXIS_VALUE_RX,
				custom_placeholder: t('e.g. 100, 2G, 1h'),
				custom_label: t('Left axis max value'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Calculated, or as configured in Axes')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Fixed maximum')}
				],
				get: () => staged.axmax_l_mode,
				set: v => { staged.axmax_l_mode = v; }
			},
			{
				id: 'axscale_r',
				section: 'axes',
				sub_label: t('Scale'),
				summary_label: t('Right scale'),
				divider: t('Right axis'),
				layout: 'row',
				enabled: () => staged.axscale_r !== 'default' || this._axisShown(1),
				disabled_tip: t('Right axis is not shown (hidden in Axes or has no data sets)'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Scale as configured in Axes')},
					{value: '0', label: t('Linear')},
					{value: '1', label: t('Logarithmic')}
				],
				get: () => staged.axscale_r,
				set: v => { staged.axscale_r = v; }
			},
			{
				id: 'axmin_r',
				section: 'axes',
				sub_label: t('Min'),
				summary_label: t('Right min'),
				layout: 'row',
				enabled: () => staged.axmin_r_mode !== 'default' || this._axisShown(1),
				disabled_tip: t('Right axis is not shown (hidden in Axes or has no data sets)'),
				custom_key: 'axmin_r_value',
				custom_rx: CWidgetSvgGraphRME.AXIS_VALUE_RX,
				custom_placeholder: t('e.g. 0, 1K, 5m'),
				custom_label: t('Right axis min value'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Calculated, or as configured in Axes')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Fixed minimum')}
				],
				get: () => staged.axmin_r_mode,
				set: v => { staged.axmin_r_mode = v; }
			},
			{
				id: 'axmax_r',
				section: 'axes',
				sub_label: t('Max'),
				summary_label: t('Right max'),
				layout: 'row',
				enabled: () => staged.axmax_r_mode !== 'default' || this._axisShown(1),
				disabled_tip: t('Right axis is not shown (hidden in Axes or has no data sets)'),
				custom_key: 'axmax_r_value',
				custom_rx: CWidgetSvgGraphRME.AXIS_VALUE_RX,
				custom_placeholder: t('e.g. 100, 2G, 1h'),
				custom_label: t('Right axis max value'),
				options: [
					{value: 'default', label: t('Default'), tip: t('Calculated, or as configured in Axes')},
					{value: 'other', label: t('Value…'), custom: true, tip: t('Fixed maximum')}
				],
				get: () => staged.axmax_r_mode,
				set: v => { staged.axmax_r_mode = v; }
			}
		];
	}

	// Non-modal dialog, NOT a menu: every control stages into a pending copy
	// and nothing reaches the live widget until Apply (one commit, at most one
	// server round-trip). Esc, Cancel, outside click and the trigger discard
	// the staged copy. Tab is cycled inside the panel deliberately: it lives at
	// the end of document.body, so letting Tab escape would drop focus out of
	// the page.
	_toggleGraphDisplayMenu(trigger) {
		if (this._graphDisplayMenu) {
			this._closeGraphDisplayMenu(trigger);
			return;
		}

		const staged = {
			view: this.#aggOverrideActive,
			interval_mode: this.#aggIntervalMode,
			interval_custom: this.#aggIntervalCustom,
			compare_mode: this.#compareMode,
			compare_custom: this.#compareCustom,
			refline_mode: this.#refLineMode,
			refline_value: this.#refLineValue,
			overlays: this.#overlayMode,
			clip: this.#clipOutliers,
			draw: this.#drawMode,
			multiplier_mode: this.#multiplierMode,
			multiplier_value: this.#multiplierValue,
			fill_mode: this.#fillMode,
			fill_custom: this.#fillCustom,
			axscale_l: this.#axScaleL,
			axmin_l_mode: this.#axMinModeL,
			axmin_l_value: this.#axMinValueL,
			axmax_l_mode: this.#axMaxModeL,
			axmax_l_value: this.#axMaxValueL,
			axscale_r: this.#axScaleR,
			axmin_r_mode: this.#axMinModeR,
			axmin_r_value: this.#axMinValueR,
			axmax_r_mode: this.#axMaxModeR,
			axmax_r_value: this.#axMaxValueR
		};

		const panel = document.createElement('div');
		panel.className = 'rme-graph-display-menu rme-graph-display-panel';
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', t('Graph display options'));
		this._graphDisplayMenu = panel;
		trigger.setAttribute('aria-expanded', 'true');

		const uid = `rme-gdp-${Math.random().toString(36).slice(2, 8)}`;
		const groups = this._displayControlGroups(staged);
		const group_uls = new Map();
		const group_summaries = new Map(); // section key -> header summary span
		const group_helps = new Map();     // section key -> help bubble span
		const group_badges = new Map();    // section key -> header error badge
		const custom_inputs = new Map();   // group id -> free-text input
		const prev_modes = new Map();      // group id -> mode before "other"

		// Shared, wrapped tooltip for the section help bubbles; removed with
		// the panel (see _closeGraphDisplayMenu).
		const help_tooltip = document.createElement('div');
		help_tooltip.className = 'rme-graph-trigger-tooltip rme-panel-help-tooltip';
		// Visual-only: the same text is each bubble's aria-label.
		help_tooltip.setAttribute('aria-hidden', 'true');
		document.body.appendChild(help_tooltip);
		this._graphDisplayHelpTip = help_tooltip;

		const groupEnabled = group => !group.enabled || group.enabled();
		const groupById = id => groups.find(g => g.id === id);

		// Option rows only: row-layout groups may carry presentation-only
		// line-break elements between segments.
		const valueRows = ul => Array.from(ul.children).filter(li => li.dataset.value !== undefined);

		const stagedCustomDiffers = group => {
			const input = custom_inputs.get(group.id);
			return group.get() === 'other'
				&& input !== undefined && input.value.trim() !== staged[group.custom_key];
		};

		const isDirty = () =>
			staged.view !== this.#aggOverrideActive
			|| staged.interval_mode !== this.#aggIntervalMode
			|| (staged.interval_mode === 'other'
				&& custom_inputs.get('interval').value.trim() !== this.#aggIntervalCustom)
			|| staged.compare_mode !== this.#compareMode
			|| (staged.compare_mode === 'other'
				&& custom_inputs.get('compare').value.trim() !== this.#compareCustom)
			|| staged.refline_mode !== this.#refLineMode
			|| (staged.refline_mode === 'other'
				&& custom_inputs.get('refline').value.trim() !== this.#refLineValue)
			|| staged.overlays !== this.#overlayMode
			|| staged.clip !== this.#clipOutliers
			|| staged.draw !== this.#drawMode
			|| staged.multiplier_mode !== this.#multiplierMode
			|| (staged.multiplier_mode === 'other'
				&& custom_inputs.get('multiplier').value.trim() !== this.#multiplierValue)
			|| staged.fill_mode !== this.#fillMode
			|| (staged.fill_mode === 'other'
				&& custom_inputs.get('fill').value.trim() !== this.#fillCustom)
			|| staged.axscale_l !== this.#axScaleL
			|| staged.axmin_l_mode !== this.#axMinModeL
			|| (staged.axmin_l_mode === 'other'
				&& custom_inputs.get('axmin_l').value.trim() !== this.#axMinValueL)
			|| staged.axmax_l_mode !== this.#axMaxModeL
			|| (staged.axmax_l_mode === 'other'
				&& custom_inputs.get('axmax_l').value.trim() !== this.#axMaxValueL)
			|| staged.axscale_r !== this.#axScaleR
			|| staged.axmin_r_mode !== this.#axMinModeR
			|| (staged.axmin_r_mode === 'other'
				&& custom_inputs.get('axmin_r').value.trim() !== this.#axMinValueR)
			|| staged.axmax_r_mode !== this.#axMaxModeR
			|| (staged.axmax_r_mode === 'other'
				&& custom_inputs.get('axmax_r').value.trim() !== this.#axMaxValueR);

		const refresh = () => {
			for (const group of groups) {
				const ul = group_uls.get(group.id);
				const enabled = groupEnabled(group);
				ul.parentElement.classList.toggle('rme-disabled', !enabled);

				const rows = valueRows(ul);
				const checked_idx = Math.max(0, group.options.findIndex(o => o.value === group.get()));

				rows.forEach((li, i) => {
					const opt = group.options[i];
					const checked = i === checked_idx;
					li.classList.toggle('selected', checked);
					li.setAttribute('aria-checked', checked ? 'true' : 'false');
					li.setAttribute('aria-disabled', enabled ? 'false' : 'true');
					li.setAttribute('tabindex', checked ? '0' : '-1');
					li.title = enabled ? (opt.tip ?? '') : group.disabled_tip;
				});

				const input = custom_inputs.get(group.id);

				if (input !== undefined) {
					input.hidden = group.get() !== 'other';
					input.disabled = !enabled;
				}
			}

			// Header summary = the STAGED selection (custom shows its text).
			// Multi-control sections list only their non-default controls,
			// "<sub-label> <value>" each, or "Default" when none deviates.
			for (const section of sections) {
				const parts = [];

				for (const group of section.controls) {
					const opt = group.options.find(o => o.value === group.get());
					const text = group.get() === 'other'
						? (custom_inputs.get(group.id)?.value.trim() || opt.label)
						: (opt?.label ?? '');

					if (section.controls.length === 1) {
						parts.push(text);
					}
					else if (group.get() !== group.options[0].value) {
						parts.push(`${group.summary_label ?? group.sub_label} ${text}`);
					}
				}

				// A fully disabled section explains itself on the header: the
				// per-row tooltips are unreachable while it is collapsed.
				const all_disabled = section.controls.every(c => !groupEnabled(c));

				group_summaries.get(section.key).textContent =
					all_disabled && section.controls[0].disabled_tip !== undefined
						? section.controls[0].disabled_tip
						: (section.controls.length === 1
							? parts[0]
							: (parts.length === 0 ? t('Default') : parts.join(', ')));

				section_wraps.get(section.key).classList.toggle('rme-disabled', all_disabled);

				// A disabled section is not expandable (the header click
				// guard) - and one already open collapses when a selection
				// elsewhere disables it.
				const header_el = section_wraps.get(section.key).querySelector('.rme-panel-group-header');
				header_el.setAttribute('aria-disabled', all_disabled ? 'true' : 'false');

				const body_el = section_bodies.get(section.key);
				if (all_disabled && !body_el.hidden) {
					body_el.hidden = true;
					header_el.setAttribute('aria-expanded', 'false');
					const chevron_el = header_el.querySelector('.rme-panel-chevron');
					chevron_el.classList.remove('zi-chevron-down');
					chevron_el.classList.add('zi-chevron-right');
				}

				// Error badge: only while collapsed - expanding reveals the
				// invalid field itself (red border).
				const has_invalid = section.controls.some(c => {
					const input = custom_inputs.get(c.id);
					return input !== undefined && input.getAttribute('aria-invalid') === 'true';
				});
				group_badges.get(section.key).hidden =
					!(has_invalid && section_bodies.get(section.key).hidden);
			}

			apply_btn.disabled = !isDirty();
		};

		const cancel = () => {
			this._closeGraphDisplayMenu(trigger);
			trigger.focus();
		};

		const markInvalid = input => {
			input.hidden = false;
			input.setAttribute('aria-invalid', 'true');
			input.classList.add('rme-invalid');

			// The field may sit in a collapsed section: expand it so the red
			// border and focus land somewhere visible.
			const hdr = input.closest('.rme-panel-group').querySelector('.rme-panel-group-header');
			if (hdr.getAttribute('aria-expanded') === 'false') {
				hdr.click();
			}
			input.focus();
			refresh();
		};

		const apply = () => {
			if (!isDirty()) {
				cancel();
				return;
			}

			// Validate/commit free-text inputs of groups staged to "other",
			// each against its own grammar.
			for (const group of groups) {
				if (!group.custom_key || group.get() !== 'other') {
					continue;
				}
				const input = custom_inputs.get(group.id);
				const v = input.value.trim();

				if (!group.custom_rx.test(v)) {
					// Interval is inert in Default view: (configured dataset
					// intervals ride the request) and in Each metric (no
					// aggregation): never block the commit on it there.
					// Resolution falls back to the last good custom value,
					// else Auto.
					if (group.id === 'interval'
							&& (staged.view === 'original' || staged.view === 'each')) {
						continue;
					}
					markInvalid(input);
					return;
				}
				staged[group.custom_key] = v;
			}

			// A fixed min at or above a fixed max leaves no domain on that
			// side: block at the panel (the server rejects it with a form
			// error otherwise).
			for (const side of ['l', 'r']) {
				if (staged[`axmin_${side}_mode`] === 'other' && staged[`axmax_${side}_mode`] === 'other'
						&& CWidgetSvgGraphRME.parseSuffixedNumber(staged[`axmin_${side}_value`])
							>= CWidgetSvgGraphRME.parseSuffixedNumber(staged[`axmax_${side}_value`])) {
					markInvalid(custom_inputs.get(`axmax_${side}`));
					return;
				}
			}

			const prev_view = this.#aggOverrideActive;
			const prev_interval = this._resolvedAggInterval();
			const prev_compare = this._compareOffsetSeconds();
			const clip_change = staged.clip !== this.#clipOutliers;
			const refline_change = staged.refline_mode !== this.#refLineMode
				|| staged.refline_value !== this.#refLineValue;
			const overlay_change = staged.overlays !== this.#overlayMode;

			// Style/axis overrides travel in the request, so any change is a
			// server change (the custom values were committed above).
			const style_change = staged.draw !== this.#drawMode
				|| staged.multiplier_mode !== this.#multiplierMode
				|| (staged.multiplier_mode === 'other' && staged.multiplier_value !== this.#multiplierValue)
				|| staged.fill_mode !== this.#fillMode
				|| (staged.fill_mode === 'other' && staged.fill_custom !== this.#fillCustom)
				|| staged.axscale_l !== this.#axScaleL
				|| staged.axmin_l_mode !== this.#axMinModeL
				|| (staged.axmin_l_mode === 'other' && staged.axmin_l_value !== this.#axMinValueL)
				|| staged.axmax_l_mode !== this.#axMaxModeL
				|| (staged.axmax_l_mode === 'other' && staged.axmax_l_value !== this.#axMaxValueL)
				|| staged.axscale_r !== this.#axScaleR
				|| staged.axmin_r_mode !== this.#axMinModeR
				|| (staged.axmin_r_mode === 'other' && staged.axmin_r_value !== this.#axMinValueR)
				|| staged.axmax_r_mode !== this.#axMaxModeR
				|| (staged.axmax_r_mode === 'other' && staged.axmax_r_value !== this.#axMaxValueR);

			this.#drawMode = staged.draw;
			this.#multiplierMode = staged.multiplier_mode;
			this.#multiplierValue = staged.multiplier_value;
			this.#fillMode = staged.fill_mode;
			this.#fillCustom = staged.fill_custom;
			this.#axScaleL = staged.axscale_l;
			this.#axMinModeL = staged.axmin_l_mode;
			this.#axMinValueL = staged.axmin_l_value;
			this.#axMaxModeL = staged.axmax_l_mode;
			this.#axMaxValueL = staged.axmax_l_value;
			this.#axScaleR = staged.axscale_r;
			this.#axMinModeR = staged.axmin_r_mode;
			this.#axMinValueR = staged.axmin_r_value;
			this.#axMaxModeR = staged.axmax_r_mode;
			this.#axMaxValueR = staged.axmax_r_value;

			this.#aggOverrideActive = staged.view;
			this.#aggIntervalMode = staged.interval_mode;
			this.#aggIntervalCustom = staged.interval_custom;
			this.#compareMode = staged.compare_mode;
			this.#compareCustom = staged.compare_custom;
			this.#refLineMode = staged.refline_mode;
			this.#refLineValue = staged.refline_value;
			this.#overlayMode = staged.overlays;
			this.#clipOutliers = staged.clip;

			trigger.classList.toggle('active',
				this.#aggOverrideActive !== 'original' || this.#clipOutliers !== 'off'
					|| this.#compareMode !== 'off' || this.#refLineMode !== 'off'
					|| this.#overlayMode !== 'off'
					|| this.#drawMode !== 'default' || this.#multiplierMode !== 'default'
					|| this.#fillMode !== 'default'
					|| this.#axScaleL !== 'default' || this.#axMinModeL !== 'default'
					|| this.#axMaxModeL !== 'default'
					|| this.#axScaleR !== 'default' || this.#axMinModeR !== 'default'
					|| this.#axMaxModeR !== 'default'
			);
			this._closeGraphDisplayMenu(trigger);
			trigger.focus();

			const server_change = prev_view !== this.#aggOverrideActive
				|| (this.#aggOverrideActive !== 'original' && prev_interval !== this._resolvedAggInterval())
				|| prev_compare !== this._compareOffsetSeconds()
				|| style_change;

			if (server_change) {
				// Aggregation/interval/compare/style/axis changes are genuine query changes -> server round-trip.
				this._forceUpdate();
			}
			else if (clip_change || overlay_change) {
				// Overlay changes can move the auto-scaled axis (extents join
				// the domain), so they route like clip: restore the exact
				// server frame when nothing client-side remains, else rescale.
				if (this._hasNoClientState()) {
					this._restoreServerFrame();
				}
				else if (!this._rerenderClient()) {
					this._applyVisibilityOnly();
					this._redrawClientLayers();
				}
			}
			else if (refline_change) {
				// Reference line never moves the axis: drawing pass only.
				this._redrawClientLayers();
			}

			this.#persistRuntimeState();
		};

		const selectOption = (group, opt, li) => {
			if (!groupEnabled(group)) {
				return;
			}

			if (opt.custom && group.get() !== 'other') {
				prev_modes.set(group.id, group.get());
			}
			group.set(opt.value);
			refresh();

			if (opt.custom) {
				const input = custom_inputs.get(group.id);
				input.hidden = false;
				input.focus();
				input.select();
			}
			else if (li) {
				li.focus();
			}
		};

		// Sections group the controls for the accordion: one header, summary
		// and help bubble per section, one radiogroup per control. A control's
		// `section` key defaults to its id, so single-control sections keep
		// section id == control id (data-group stays stable for tooling).
		const sections = [];
		for (const group of groups) {
			const key = group.section ?? group.id;
			let section = sections.find(s => s.key === key);
			if (section === undefined) {
				section = {key, label: group.label, help: group.help,
					expanded: group.expanded === true, controls: []};
				sections.push(section);
			}
			section.controls.push(group);
		}
		const section_bodies = new Map(); // section key -> collapsible body div
		const section_wraps = new Map(); // section key -> section wrapper div

		for (const section of sections) {
			const wrap = document.createElement('div');
			wrap.className = 'rme-panel-group';
			wrap.dataset.group = section.key;
			section_wraps.set(section.key, wrap);

			// Collapsible section header (View expanded by default, the rest
			// collapsed): the current selection is summarized on the header,
			// so the panel stays short and scannable without expanding
			// anything. Core chevron icons carry the expand affordance.
			const expanded_default = section.expanded;

			const headrow = document.createElement('div');
			headrow.className = 'rme-panel-group-headrow';

			const header = document.createElement('button');
			header.type = 'button';
			header.className = 'rme-panel-group-header';
			header.id = `${uid}-${section.key}`;
			header.setAttribute('aria-expanded', expanded_default ? 'true' : 'false');
			header.setAttribute('aria-controls', `${uid}-${section.key}-opts`);

			const chevron = document.createElement('span');
			chevron.className = `rme-panel-chevron ${expanded_default ? 'zi-chevron-down' : 'zi-chevron-right'}`;
			chevron.setAttribute('aria-hidden', 'true');

			const title = document.createElement('span');
			title.className = 'rme-panel-group-title';
			title.textContent = section.label;

			const summary = document.createElement('span');
			summary.className = 'rme-panel-group-summary';

			// Collapsed-section error marker: visible while the section is
			// collapsed AND holds an invalid custom value (see refresh()).
			const badge = document.createElement('span');
			badge.className = 'rme-panel-error-badge zi-alert';
			badge.setAttribute('role', 'img');
			badge.setAttribute('aria-label', t('Field error - expand this section to fix it'));
			badge.hidden = true;

			// Styled tooltip (the help-bubble/setHint look), not the browser
			// title.
			badge.addEventListener('mouseenter',
				e => this._showTooltip(t('Field error - expand this section to fix it'), e, help_tooltip));
			badge.addEventListener('mouseleave', () => { help_tooltip.style.opacity = '0'; });

			header.append(chevron, title, badge, summary);
			group_summaries.set(section.key, summary);
			group_badges.set(section.key, badge);
			headrow.appendChild(header);

			// Ellipsized summary: echo the FULL staged value in the help-bubble
			// tooltip. Checked at event time (summaries change on every Apply
			// and only sometimes overflow). Mouse path = hover on the summary;
			// keyboard path = the header button, gated to :focus-visible so a
			// mouse click on the header does not pop the tooltip. The tooltip
			// element is visual-only (aria-hidden); screen readers read the
			// un-truncated summary text from the button itself.
			const summary_cut = () => summary.scrollWidth > summary.clientWidth;
			const summary_show = e => {
				if (summary_cut()) {
					this._showTooltip(summary.textContent,
						e.clientX !== undefined ? e
							: {clientX: summary.getBoundingClientRect().left,
								clientY: summary.getBoundingClientRect().bottom},
						help_tooltip);
				}
			};
			const summary_hide = () => { help_tooltip.style.opacity = '0'; };

			summary.addEventListener('mouseenter', summary_show);
			summary.addEventListener('mouseleave', summary_hide);
			header.addEventListener('focus', e => {
				if (header.matches(':focus-visible')) {
					summary_show(e);
				}
			});
			header.addEventListener('blur', summary_hide);
			// WCAG 1.4.13: dismissable without moving focus - first Esc hides
			// the tooltip only, the next one reaches the panel's close handler.
			header.addEventListener('keydown', e => {
				if (e.key === 'Escape' && help_tooltip.style.opacity === '1') {
					e.stopPropagation();
					summary_hide();
				}
			});

			// "?" help bubble: hover/focus explains the section (wrapped
			// tooltip, see .rme-panel-help-tooltip).
			if (section.help) {
				// Plain ? glyph (zi-help-small), NOT the filled variant: the
				// filled bubble knocks the ? out to the background and is
				// near-invisible on dark themes. Colored at full fg for AA in
				// every theme; the tooltip itself is visual-only (aria-hidden)
				// - screen readers get the same text via the aria-label.
				const help = document.createElement('span');
				help.className = 'rme-panel-help zi-help-small';
				help.tabIndex = 0;
				help.setAttribute('role', 'img');
				help.setAttribute('aria-label', section.help);

				const show = e => this._showTooltip(section.help,
					e.clientX !== undefined ? e : {clientX: help.getBoundingClientRect().right,
						clientY: help.getBoundingClientRect().bottom}, help_tooltip);
				const hide = () => { help_tooltip.style.opacity = '0'; };

				help.addEventListener('mouseenter', show);
				help.addEventListener('mouseleave', hide);
				help.addEventListener('focus', show);
				help.addEventListener('blur', hide);
				// WCAG 1.4.13: the tooltip is dismissable without moving
				// focus - first Esc hides it, the next one closes the panel.
				help.addEventListener('keydown', e => {
					if (e.key === 'Escape' && help_tooltip.style.opacity === '1') {
						e.stopPropagation();
						hide();
					}
				});
				headrow.appendChild(help);
				group_helps.set(section.key, help);
			}

			wrap.appendChild(headrow);

			const body = document.createElement('div');
			body.id = `${uid}-${section.key}-opts`;
			body.className = 'rme-panel-group-body';
			body.hidden = !expanded_default;
			section_bodies.set(section.key, body);

			header.addEventListener('click', e => {
				e.stopPropagation();
				const expand = body.hidden;
				// A fully disabled section stays collapsed: its rows are
				// inert and the header summary already carries the reason.
				if (expand && section.controls.every(c => !groupEnabled(c))) {
					return;
				}
				body.hidden = !expand;
				header.setAttribute('aria-expanded', expand ? 'true' : 'false');
				chevron.classList.toggle('zi-chevron-down', expand);
				chevron.classList.toggle('zi-chevron-right', !expand);
				refresh();
				rafPlace();
			});

			for (const group of section.controls) {
				// Side heading inside a multi-control section (Axes: "Left
				// axis" / "Right axis").
				if (group.divider !== undefined) {
					const div = document.createElement('div');
					div.className = 'rme-panel-divider';
					div.textContent = group.divider;
					body.appendChild(div);
				}

				const control = document.createElement('div');
				control.className = 'rme-panel-control';

				// 'row' renders the radiogroup as a horizontal segmented
				// control (core widget-form radio-list-control idiom) with
				// the sub-label inline - one row per control.
				if (group.layout === 'row') {
					control.classList.add('rme-panel-control-row');
				}

				const ul = document.createElement('ul');
				ul.setAttribute('role', 'radiogroup');
				ul.dataset.control = group.id;
				if (group.layout === 'row') {
					ul.className = 'rme-panel-row-list';
				}
				group_uls.set(group.id, ul);

				if (group.sub_label !== undefined) {
					const sub = document.createElement('div');
					sub.className = 'rme-panel-sub-label';
					sub.id = `${uid}-${group.id}-sub`;
					sub.textContent = group.sub_label;
					control.appendChild(sub);
					ul.setAttribute('aria-labelledby', `${header.id} ${sub.id}`);
				}
				else {
					ul.setAttribute('aria-labelledby', header.id);
				}

				buildRows(group, ul);
				control.appendChild(ul);
				body.appendChild(control);
			}

			wrap.appendChild(body);
			panel.appendChild(wrap);
		}

		function buildRows(group, ul) {
			for (const opt of group.options) {
				const li = document.createElement('li');
				li.setAttribute('role', 'radio');
				li.setAttribute('tabindex', '-1');
				li.dataset.value = opt.value;

				const label = document.createElement('span');
				label.textContent = opt.label;
				li.appendChild(label);

				if (opt.tip) {
					li.setAttribute('aria-label', `${opt.label}: ${opt.tip}`);
				}

				if (opt.break === true) {
					li.classList.add('rme-panel-break-after');
				}

				if (opt.custom) {
					const input = document.createElement('input');
					let readout = null;

					if (group.custom_slider !== undefined) {
						// Range slider (the dataset form's fill is a range
						// control too). Untouched, it starts at the stock
						// dataset default (SVG_GRAPH_DEFAULT_FILL,
						// defines.inc.php:1366).
						input.type = 'range';
						input.min = group.custom_slider.min;
						input.max = group.custom_slider.max;
						input.step = group.custom_slider.step;
						input.value = staged[group.custom_key] !== '' ? staged[group.custom_key] : '3';
						input.className = 'rme-panel-other-input rme-panel-slider';

						readout = document.createElement('span');
						readout.className = 'rme-panel-slider-readout';
						readout.textContent = input.value;
					}
					else {
						input.type = 'text';
						// Room for a full unsuffixed value (e.g. 100000000000);
						// same cap the override fields use.
						input.maxLength = 20;
						input.className = 'rme-panel-other-input';
						input.placeholder = group.custom_placeholder;
						input.value = staged[group.custom_key];
					}
					input.setAttribute('aria-label', group.custom_label);
					li.appendChild(input);
					if (readout !== null) {
						li.appendChild(readout);
					}
					custom_inputs.set(group.id, input);

					input.addEventListener('input', () => {
						if (readout !== null) {
							readout.textContent = input.value;
						}
						input.removeAttribute('aria-invalid');
						input.classList.remove('rme-invalid');
						// Full refresh: dirty state, live summary, error badge.
						refresh();
					});
					input.addEventListener('keydown', e => {
						if (e.key === 'Enter') {
							e.preventDefault();
							e.stopPropagation();
							apply();
						}
						else if (e.key === 'Escape') {
							// First Esc cancels the edit only; a second one
							// (now on the row) closes the panel.
							e.preventDefault();
							e.stopPropagation();
							group.set(prev_modes.get(group.id) ?? group.options[0].value);
							refresh();
							group_uls.get(group.id).querySelector('li[tabindex="0"]')?.focus();
						}
						else if (e.key !== 'Tab') {
							e.stopPropagation();
						}
					});
					input.addEventListener('click', e => e.stopPropagation());
				}

				li.addEventListener('click', e => {
					e.stopPropagation();
					if (e.target.tagName !== 'INPUT') {
						selectOption(group, opt, li);
					}
				});

				ul.appendChild(li);

				if (opt.break === true) {
					const br = document.createElement('li');
					br.className = 'rme-panel-row-break';
					br.setAttribute('role', 'presentation');
					br.setAttribute('aria-hidden', 'true');
					ul.appendChild(br);
				}
			}
		}

		const foot = document.createElement('div');
		foot.className = 'rme-panel-foot';

		const apply_btn = document.createElement('button');
		apply_btn.type = 'button';
		apply_btn.className = 'rme-panel-apply';
		apply_btn.textContent = t('Apply');
		apply_btn.addEventListener('click', e => { e.stopPropagation(); apply(); });

		const cancel_btn = document.createElement('button');
		cancel_btn.type = 'button';
		cancel_btn.className = 'rme-panel-cancel';
		cancel_btn.textContent = t('Cancel');
		cancel_btn.addEventListener('click', e => { e.stopPropagation(); cancel(); });

		// Stages the configuration defaults (incl. rt_default_*); Apply
		// commits them like any other staged change.
		const doReset = () => {
			Object.assign(staged, this._runtimeDefaultState());

			for (const group of groups) {
				if (group.custom_key === undefined) {
					continue;
				}
				const input = custom_inputs.get(group.id);
				input.value = group.custom_slider !== undefined
					? (staged[group.custom_key] !== '' ? staged[group.custom_key] : '3')
					: staged[group.custom_key];
				input.dispatchEvent(new Event('input'));
			}
			refresh();
		};

		const reset_btn = document.createElement('button');
		reset_btn.type = 'button';
		reset_btn.className = 'rme-panel-reset';
		reset_btn.textContent = t('Reset');
		reset_btn.title = t('Back to the configured defaults (Apply commits)');
		reset_btn.addEventListener('click', e => { e.stopPropagation(); doReset(); });

		foot.appendChild(apply_btn);
		foot.appendChild(cancel_btn);
		foot.appendChild(reset_btn);
		panel.appendChild(foot);

		const tabStops = () => {
			const stops = [];
			for (const section of sections) {
				stops.push(panel.querySelector(`#${uid}-${section.key}`));
				stops.push(group_helps.get(section.key));

				if (!section_bodies.get(section.key).hidden) {
					for (const group of section.controls) {
						stops.push(group_uls.get(group.id).querySelector('li[tabindex="0"]'));
						const input = custom_inputs.get(group.id);
						if (input !== undefined && !input.hidden && !input.disabled) {
							stops.push(input);
						}
					}
				}
			}
			if (!apply_btn.disabled) {
				stops.push(apply_btn);
			}
			stops.push(cancel_btn);
			stops.push(reset_btn);
			return stops.filter(Boolean);
		};

		panel.addEventListener('keydown', e => {
			const row = e.target.closest?.('li[role="radio"]');

			switch (e.key) {
				case 'Escape':
					e.preventDefault();
					cancel();
					break;

				case 'Tab': {
					e.preventDefault();
					const stops = tabStops();
					let idx = stops.indexOf(e.target);
					if (idx === -1) {
						idx = stops.findIndex(s => s.contains?.(e.target));
					}
					const next = stops[(idx + (e.shiftKey ? -1 : 1) + stops.length) % stops.length];
					next?.focus();
					break;
				}

				case 'ArrowDown':
				case 'ArrowUp':
				case 'ArrowRight':
				case 'ArrowLeft':
				case 'Home':
				case 'End': {
					if (!row) {
						break;
					}
					e.preventDefault();

					const ul = row.parentElement;
					const rows = valueRows(ul);
					let idx = rows.indexOf(row);

					// WAI-ARIA radio pattern: Down/Right = next, Up/Left =
					// previous (horizontal segmented rows need Left/Right).
					if (e.key === 'ArrowDown' || e.key === 'ArrowRight') idx = (idx + 1) % rows.length;
					else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') idx = (idx - 1 + rows.length) % rows.length;
					else if (e.key === 'Home') idx = 0;
					else idx = rows.length - 1;

					const group = groupById(ul.dataset.control);
					const opt = group.options[idx];

					// Radio pattern: arrows move focus AND (staged) selection.
					// On a custom row, focus stays on the row - Enter/Space
					// enters the input.
					if (groupEnabled(group)) {
						if (opt.custom && group.get() !== 'other') {
							prev_modes.set(group.id, group.get());
						}
						group.set(opt.value);
						refresh();
					}
					rows[idx].focus();
					break;
				}

				case ' ': {
					// Section headers toggle natively; help bubbles are inert.
					if (e.target.classList?.contains('rme-panel-group-header')
							|| e.target.classList?.contains('rme-panel-help')) {
						if (e.target.classList.contains('rme-panel-group-header')) {
							e.preventDefault();
							e.target.click();
						}
						break;
					}
					e.preventDefault();
					if (e.target === apply_btn) apply();
					else if (e.target === cancel_btn) cancel();
					else if (e.target === reset_btn) doReset();
					else if (row) {
						const group = groupById(row.parentElement.dataset.control);
						const opt = group.options[valueRows(row.parentElement).indexOf(row)];
						selectOption(group, opt, row);
					}
					break;
				}

				case 'Enter': {
					if (e.target.classList?.contains('rme-panel-group-header')
							|| e.target.classList?.contains('rme-panel-help')) {
						if (e.target.classList.contains('rme-panel-group-header')) {
							e.preventDefault();
							e.target.click();
						}
						break;
					}
					e.preventDefault();
					if (e.target === cancel_btn) {
						cancel();
						break;
					}
					if (e.target === reset_btn) {
						doReset();
						break;
					}
					const row_group = row ? groupById(row.parentElement.dataset.control) : null;
					if (row?.dataset.value === 'other' && row_group && groupEnabled(row_group)) {
						selectOption(row_group, row_group.options.find(o => o.custom), row);
					}
					else if (isDirty()) {
						apply();
					}
					else {
						cancel();
					}
					break;
				}
			}
		});

		const placeMenu = () => {
			// Viewport-aware: the panel is taller than many widgets leave room
			// for, so CLAMP its height to the roomier side of the trigger and
			// let the internal scroll (+ sticky footer) keep every group and
			// the Apply/Cancel buttons reachable - a fixed-position overflow
			// is unreachable by mouse AND keyboard.
			const margin = 8;
			const rect = trigger.getBoundingClientRect();
			const below = window.innerHeight - rect.bottom - margin;
			const above = rect.top - margin;

			panel.style.maxHeight = '';
			const natural = panel.getBoundingClientRect().height;

			const place_below = natural <= below || below >= above;
			const space = place_below ? below : above;
			panel.style.maxHeight = `${Math.round(Math.min(space, window.innerHeight * 0.8))}px`;

			const height = panel.getBoundingClientRect().height;
			panel.style.top = `${Math.round(place_below ? rect.bottom : Math.max(margin, rect.top - height))}px`;

			panel.style.left = `${Math.round(rect.left)}px`;
			const mRect = panel.getBoundingClientRect();
			if (mRect.right > window.innerWidth) {
				const shift = mRect.right - window.innerWidth + margin;
				panel.style.left = `${Math.max(margin, Math.round(rect.left - shift))}px`;
			}
		};

		const rafPlace = () => {
			if (this._graphDisplayMenuRafId) cancelAnimationFrame(this._graphDisplayMenuRafId);
			this._graphDisplayMenuRafId = requestAnimationFrame(() => {
				placeMenu();
				this._graphDisplayMenuRafId = null;
			});
		};

		// Reposition on PAGE scroll/resize only: the capture-phase listener
		// also catches the panel's own internal scroll, and re-placing then
		// resets the panel height mid-wheel and eats the scroll gesture.
		this._graphDisplayMenuRepositionHandler = e => {
			if (e.target instanceof Node && panel.contains(e.target)) {
				return;
			}
			rafPlace();
		};
		window.addEventListener('scroll', this._graphDisplayMenuRepositionHandler, true);
		window.addEventListener('resize', this._graphDisplayMenuRepositionHandler, true);

		this._graphDisplayMenuCloseHandler = (e) => {
			if (!panel.contains(e.target) && e.target !== trigger) {
				this._closeGraphDisplayMenu(trigger);
			}
		};
		document.addEventListener('click', this._graphDisplayMenuCloseHandler);

		refresh();
		document.body.appendChild(panel);

		// Lock the panel width to its widest possible state (every section
		// expanded, every summary showing its pixel-widest option label,
		// custom inputs visible) so staging a different value or expanding a
		// section never resizes the panel horizontally.
		{
			const saved = sections.map(section => ({
				body: section_bodies.get(section.key),
				hidden: section_bodies.get(section.key).hidden
			}));
			const saved_inputs = groups.map(group => ({
				input: custom_inputs.get(group.id),
				input_hidden: custom_inputs.get(group.id)?.hidden
			}));

			const ctx = document.createElement('canvas').getContext('2d');
			const sample = group_summaries.get(sections[0].key);
			const cs = getComputedStyle(sample);
			ctx.font = `${cs.fontWeight} ${cs.fontSize} ${cs.fontFamily}`;

			for (const group of groups) {
				const input = custom_inputs.get(group.id);
				if (input) {
					input.hidden = false;
				}
			}
			for (const section of sections) {
				section_bodies.get(section.key).hidden = false;
				let widest = '';
				let widest_px = -1;
				for (const group of section.controls) {
					for (const opt of group.options) {
						const w = ctx.measureText(opt.label).width;
						if (w > widest_px) {
							widest_px = w;
							widest = opt.label;
						}
					}
				}
				group_summaries.get(section.key).textContent = widest;
			}

			panel.style.visibility = 'hidden';

			// Row-layout radiogroups have zero flex basis (a wrapping flex
			// container's max-content ignores forced breaks and would balloon
			// the panel), so the shrink-to-fit rect does not cover them:
			// compute the widest forced LINE per row group and keep the panel
			// wide enough for it (sub-label + gap + line + panel padding).
			let needed = 0;

			for (const row of panel.querySelectorAll('.rme-panel-control-row')) {
				const label_w = row.querySelector('.rme-panel-sub-label')?.getBoundingClientRect().width ?? 0;
				let line = 0;
				let widest_line = 0;

				for (const li of row.querySelectorAll('ul > li')) {
					if (li.classList.contains('rme-panel-row-break')) {
						widest_line = Math.max(widest_line, line);
						line = 0;
						continue;
					}
					line += li.getBoundingClientRect().width;
				}
				widest_line = Math.max(widest_line, line);
				// 38 = control-row gap + the pills' 10px left inset + panel
				// padding allowance.
				needed = Math.max(needed, label_w + 10 + widest_line + 38);
			}

			const width = Math.min(
				Math.max(Math.ceil(panel.getBoundingClientRect().width) + 1, Math.ceil(needed)),
				window.innerWidth - 16
			);
			panel.style.width = `${width}px`;

			for (const s of saved) {
				s.body.hidden = s.hidden;
			}
			for (const s of saved_inputs) {
				if (s.input) {
					s.input.hidden = s.input_hidden;
				}
			}
			panel.style.visibility = '';
			refresh();
		}

		placeMenu();

		setTimeout(() => {
			// Collapsed-by-default: focus lands on the first group header
			// (the checked-row focus applies once a group is expanded - core
			// z-select idiom, component.z-select.js:345).
			panel.querySelector(`#${uid}-${groups[0].id}`)?.focus();
		}, 0);
	}

	_closeGraphDisplayMenu(trigger) {
		if (!this._graphDisplayMenu) return;

		this._graphDisplayMenu.remove();
		this._graphDisplayHelpTip?.remove();
		this._graphDisplayHelpTip = null;
		trigger.setAttribute('aria-expanded', 'false');

		if (this._graphDisplayMenuCloseHandler) {
			document.removeEventListener('click', this._graphDisplayMenuCloseHandler);
			this._graphDisplayMenuCloseHandler = null;
		}
		if (this._graphDisplayMenuRepositionHandler) {
			window.removeEventListener('scroll', this._graphDisplayMenuRepositionHandler, true);
			window.removeEventListener('resize', this._graphDisplayMenuRepositionHandler, true);
			this._graphDisplayMenuRepositionHandler = null;
		}
		if (this._graphDisplayMenuRafId) {
			cancelAnimationFrame(this._graphDisplayMenuRafId);
			this._graphDisplayMenuRafId = null;
		}

		this._graphDisplayMenu = null;
		this._focusedMenuIndex = -1;
	}

	// Server suffix grammar for aggregate_interval (bare number = seconds;
	// M/y are valid there - API_TIME_UNIT_WITH_YEAR).
	static AGG_INTERVAL_RX = /^[1-9]\d*[smhdwMy]?$/;

	// Compare offsets ride the ds timeshift, which has no month/year units -
	// and the client shift math (parseTimeUnitSeconds) matches.
	static COMPARE_OFFSET_RX = /^[1-9]\d*[smhdw]?$/;

	// Plain signed decimal for the runtime reference line.
	static REF_VALUE_RX = /^-?\d+(\.\d+)?$/;

	// ds.fill grammar (integer 0-10).
	static FILL_RX = /^(10|\d)$/;

	// Axis min/max grammar: signed decimal with an optional suffix - exactly
	// the server set (defines.inc.php ZBX_SIZE_SUFFIXES 'KMGT' +
	// ZBX_TIME_SUFFIXES 'smhdw'); a wider client set would let values
	// through that parse-fail server-side and silently drop the override.
	static AXIS_VALUE_RX = /^-?\d+(\.\d+)?[KMGTsmhdw]?$/;

	// Suffix math for the client-side min<max guard only; the server parse
	// prevails for rendering. Multipliers mirror CNumberParser: binary size
	// suffixes, time suffixes in seconds.
	static #SUFFIX_MULTIPLIERS = {K: 1024, M: 1024 ** 2, G: 1024 ** 3, T: 1024 ** 4,
		s: 1, m: 60, h: 3600, d: 86400, w: 604800};

	static parseSuffixedNumber(v) {
		const m = /^(-?\d+(?:\.\d+)?)([KMGTsmhdw])?$/.exec(v);
		if (m === null) {
			return null;
		}
		return parseFloat(m[1]) * (m[2] === undefined ? 1 : CWidgetSvgGraphRME.#SUFFIX_MULTIPLIERS[m[2]]);
	}

	// ~120 buckets across the displayed range, snapped UP this ladder; above
	// 1w, whole weeks. Floor 1m: sub-minute buckets undercut most polling
	// cadences and render gaps (forcing one is still possible via "Other").
	static #AGG_AUTO_LADDER = [60, 120, 300, 600, 900, 1800, 3600, 7200, 21600, 43200, 86400, 604800];

	_autoAggIntervalSeconds() {
		let range = 0;

		if (this.#cr && this.#cr.time_from !== undefined && this.#cr.time_to !== undefined) {
			range = Number(this.#cr.time_to) - Number(this.#cr.time_from);
		}
		if (!(range > 0)) {
			const tp = this.getFieldsData()?.time_period;
			if (tp?.from_ts && tp?.to_ts) {
				range = Number(tp.to_ts) - Number(tp.from_ts);
			}
		}
		if (!(range > 0)) {
			range = 3600;
		}

		const raw = range / 120;
		for (const s of CWidgetSvgGraphRME.#AGG_AUTO_LADDER) {
			if (s >= raw) return s;
		}
		return Math.ceil(raw / 604800) * 604800;
	}

	_formatAggInterval(sec) {
		if (sec % 604800 === 0) return `${sec / 604800}w`;
		if (sec % 86400 === 0) return `${sec / 86400}d`;
		if (sec % 3600 === 0) return `${sec / 3600}h`;
		if (sec % 60 === 0) return `${sec / 60}m`;
		return `${sec}s`;
	}

	_resolvedAggInterval() {
		if (this.#aggIntervalMode === 'other' && this.#aggIntervalCustom !== '') {
			return this.#aggIntervalCustom;
		}
		if (this.#aggIntervalMode !== 'auto' && this.#aggIntervalMode !== 'other') {
			return this.#aggIntervalMode;
		}
		return this._formatAggInterval(this._autoAggIntervalSeconds());
	}

	// Ghost twins double the drawn series; past this many visible series the
	// Compare group disables (the panel shows the reason).
	static COMPARE_MAX_SERIES = 8;

	// Server suffix grammar -> seconds (bare number = seconds); null on junk.
	static parseTimeUnitSeconds(value) {
		const m = String(value ?? '').trim().match(/^(-?)([1-9]\d*)([smhdw]?)$/);

		if (!m) {
			return null;
		}
		const mult = {'': 1, s: 1, m: 60, h: 3600, d: 86400, w: 604800}[m[3]];

		return (m[1] === '-' ? -1 : 1) * Number(m[2]) * mult;
	}

	/**
	 * Map the author-configured rt_default_* fields onto the runtime display
	 * state, once per widget lifetime - the board then opens as if those
	 * options were picked in the display panel. Runtime choices win afterward.
	 */
	// The staged-shaped state a fresh widget starts in: every override at its
	// configuration default, INCLUDING the author-set rt_default_* fields.
	// Used on first load and by the panel's Reset button.
	_runtimeDefaultState() {
		const state = {
			view: 'original', interval_mode: 'auto', interval_custom: '',
			compare_mode: 'off', compare_custom: '',
			refline_mode: 'off', refline_value: '',
			overlays: 'off', clip: 'off',
			draw: 'default', multiplier_mode: 'default', multiplier_value: '',
			fill_mode: 'default', fill_custom: '',
			axscale_l: 'default', axmin_l_mode: 'default', axmin_l_value: '',
			axmax_l_mode: 'default', axmax_l_value: '',
			axscale_r: 'default', axmin_r_mode: 'default', axmin_r_value: '',
			axmax_r_mode: 'default', axmax_r_value: ''
		};

		const fields = this._fields ?? {};
		const view = ['original', 'sum', 'avg', 'min', 'max', 'each'][parseInt(fields.rt_default_view ?? 0, 10)];
		const clip = ['off', 'mild', 'aggressive'][parseInt(fields.rt_default_clip ?? 0, 10)];

		if (view) {
			state.view = view;
		}
		if (clip) {
			state.clip = clip;
		}

		const interval = String(fields.rt_default_interval ?? '').trim();

		if (interval !== '') {
			if (['1m', '5m', '10m', '30m', '1h', '2h', '3h', '6h', '12h', '1d', '2d', '7d', '30d',
					'3M', '6M', '1y'].includes(interval)) {
				state.interval_mode = interval;
			}
			else {
				state.interval_mode = 'other';
				state.interval_custom = interval;
			}
		}

		const compare = String(fields.rt_default_compare ?? '').trim();

		if (compare === 'prev' || compare === '1d' || compare === '1w') {
			state.compare_mode = compare;
		}
		else if (compare !== '' && (CWidgetSvgGraphRME.parseTimeUnitSeconds(compare) ?? 0) > 0) {
			state.compare_mode = 'other';
			state.compare_custom = compare;
		}

		return state;
	}

	_applyRuntimeDefaults() {
		if (this.#rt_defaults_applied) {
			return;
		}
		this.#rt_defaults_applied = true;

		const state = this._runtimeDefaultState();

		this.#aggOverrideActive = state.view;
		this.#aggIntervalMode = state.interval_mode;
		this.#aggIntervalCustom = state.interval_custom;
		this.#compareMode = state.compare_mode;
		this.#compareCustom = state.compare_custom;
		this.#clipOutliers = state.clip;
	}

	// Restore the persisted display-panel snapshot. Modes pass an enum whitelist; free-text
	// values are length-capped strings only - the same parse/validate paths that guard the
	// panel's inputs run again wherever the values are consumed.
	#applyPersistedRuntimeState(raw) {
		let s;

		try {
			s = JSON.parse(raw);
		}
		catch {
			return false;
		}

		if (typeof s !== 'object' || s === null) {
			return false;
		}

		const pick = (v, allowed, dflt) => (allowed.includes(v) ? v : dflt);
		const txt = (v, dflt = '') => (typeof v === 'string' && v.length <= 32 ? v : dflt);

		this.#aggOverrideActive = pick(s.view, ['original', 'sum', 'avg', 'min', 'max', 'each'],
			this.#aggOverrideActive);
		// Same preset vocabulary as the panel and rt_default_interval (3M/6M/1y included).
		this.#aggIntervalMode = (s.interval_mode === 'auto' || s.interval_mode === 'other'
				|| ['1m', '5m', '10m', '30m', '1h', '2h', '3h', '6h', '12h', '1d', '2d', '7d', '30d',
					'3M', '6M', '1y'].includes(s.interval_mode))
			? s.interval_mode
			: this.#aggIntervalMode;
		this.#aggIntervalCustom = txt(s.interval_custom, this.#aggIntervalCustom);
		this.#compareMode = pick(s.compare_mode, ['off', 'prev', '1d', '1w', 'other'], this.#compareMode);
		this.#compareCustom = txt(s.compare_custom, this.#compareCustom);
		this.#clipOutliers = pick(s.clip, ['off', 'mild', 'aggressive'], this.#clipOutliers);
		this.#refLineMode = pick(s.refline_mode, ['off', 'other'], this.#refLineMode);
		this.#refLineValue = txt(s.refline_value, this.#refLineValue);
		this.#overlayMode = pick(s.overlays, ['off', 'trend', 'band', 'both'], this.#overlayMode);
		this.#drawMode = txt(s.draw, this.#drawMode) || 'default';
		this.#multiplierMode = pick(s.multiplier_mode, ['default', 'other'], this.#multiplierMode);
		this.#multiplierValue = txt(s.multiplier_value, this.#multiplierValue);
		this.#fillMode = (s.fill_mode === 'default' || s.fill_mode === 'other'
				|| /^\d{1,2}$/.test(s.fill_mode ?? ''))
			? s.fill_mode
			: this.#fillMode;
		this.#fillCustom = txt(s.fill_custom, this.#fillCustom);

		this.#axScaleL = txt(s.axscale_l, this.#axScaleL) || 'default';
		this.#axMinModeL = pick(s.axmin_l_mode, ['default', 'other'], this.#axMinModeL);
		this.#axMinValueL = txt(s.axmin_l_value, this.#axMinValueL);
		this.#axMaxModeL = pick(s.axmax_l_mode, ['default', 'other'], this.#axMaxModeL);
		this.#axMaxValueL = txt(s.axmax_l_value, this.#axMaxValueL);
		this.#axScaleR = txt(s.axscale_r, this.#axScaleR) || 'default';
		this.#axMinModeR = pick(s.axmin_r_mode, ['default', 'other'], this.#axMinModeR);
		this.#axMinValueR = txt(s.axmin_r_value, this.#axMinValueR);
		this.#axMaxModeR = pick(s.axmax_r_mode, ['default', 'other'], this.#axMaxModeR);
		this.#axMaxValueR = txt(s.axmax_r_value, this.#axMaxValueR);

		return true;
	}

	// Apply-time write of the full display-panel state (see GraphStateRme). Skips unsaved
	// widgets (no stable profile key) and widgets without the opt-in.
	#persistRuntimeState() {
		if (this._fields.persist_runtime != 1 || !this._widgetid) {
			return;
		}

		const url = new Curl('zabbix.php');
		url.setArgument('action', 'widget.svggraph-rme.runtimestate');
		url.setArgument(CSRF_TOKEN_NAME, CWidgetSvgGraphRME.#state_csrf);

		fetch(url.getUrl(), {
			method: 'POST',
			headers: {'Content-Type': 'application/json'},
			body: JSON.stringify({
				widgetid: this._widgetid,
				value_str: JSON.stringify({
					view: this.#aggOverrideActive,
					interval_mode: this.#aggIntervalMode,
					interval_custom: this.#aggIntervalCustom,
					compare_mode: this.#compareMode,
					compare_custom: this.#compareCustom,
					clip: this.#clipOutliers,
					refline_mode: this.#refLineMode,
					refline_value: this.#refLineValue,
					overlays: this.#overlayMode,
					draw: this.#drawMode,
					multiplier_mode: this.#multiplierMode,
					multiplier_value: this.#multiplierValue,
					fill_mode: this.#fillMode,
					fill_custom: this.#fillCustom,
					axscale_l: this.#axScaleL,
					axmin_l_mode: this.#axMinModeL,
					axmin_l_value: this.#axMinValueL,
					axmax_l_mode: this.#axMaxModeL,
					axmax_l_value: this.#axMaxValueL,
					axscale_r: this.#axScaleR,
					axmin_r_mode: this.#axMinModeR,
					axmin_r_value: this.#axMinValueR,
					axmax_r_mode: this.#axMaxModeR,
					axmax_r_value: this.#axMaxValueR
				})
			})
		})
			// The controller reports failures (CSRF, validation) in a 200 body; a silent
			// drop here would make persistence failures invisible.
			.then(response => response.json())
			.then(response => {
				if ('error' in response) {
					console.warn('svggraph-rme: runtime-state persist failed', response.error);
				}
			})
			.catch(error => console.warn('svggraph-rme: runtime-state persist failed', error));
	}

	/**
	 * Active compare offset in seconds (positive = how far back the ghost
	 * series shift), or null when compare is off / unresolvable.
	 */
	_compareOffsetSeconds() {
		switch (this.#compareMode) {
			case 'prev': {
				let range = this.#cr ? Number(this.#cr.time_to) - Number(this.#cr.time_from) : 0;
				if (!(range > 0)) {
					// No payload yet: the widget's own time period carries
					// the same resolved window.
					const tp = this.getFieldsData()?.time_period;
					if (tp?.from_ts && tp?.to_ts) {
						range = Number(tp.to_ts) - Number(tp.from_ts);
					}
				}
				return range > 0 ? range : null;
			}
			case '1d':
				return 86400;
			case '1w':
				return 604800;
			case 'other': {
				const s = CWidgetSvgGraphRME.parseTimeUnitSeconds(this.#compareCustom);
				return s !== null && s > 0 ? s : null;
			}
			default:
				return null;
		}
	}

	/**
	 * Non-ghost series count of the current payload, or null before the first
	 * payload. The compare cap counts REAL series: the raw metric count would
	 * include the ghost twins once compare is active, so a legit under-cap
	 * compare would read as over-cap on the next refresh.
	 */
	_realSeriesCount() {
		if (!this.#cr?.metrics) {
			return null;
		}

		return this.#compare_base === null
			? this.#cr.metrics.length
			: this.#cr.metrics.filter(m => m.data_set < this.#compare_base).length;
	}

	// -------------------------------------------------------------------------
	// Focus / scroll persistence across server refreshes
	// -------------------------------------------------------------------------

	_saveFocusState() {
		const activeElement = document.activeElement;
		if (!this._body.contains(activeElement)
				&& !this._container.querySelector('.dashboard-grid-widget-header')?.contains(activeElement)) {
			return;
		}
		this._focusState = null;

		if (activeElement.classList.contains('rme-graph-display-trigger')) {
			this._focusState = {type: 'aggregation-button'};
			return;
		}
		if (activeElement.classList.contains('svg-graph-legend-header')) {
			const headers = Array.from(this._body.querySelectorAll('.svg-graph-legend-header'));
			const index = headers.indexOf(activeElement);
			if (index !== -1) this._focusState = {type: 'legend-header', index};
			return;
		}
		if (activeElement.classList.contains('svg-graph-legend-item')) {
			const span = activeElement.querySelector('span');
			if (span) this._focusState = {type: 'legend-item', metric: span.textContent};
		}
	}

	_restoreFocusState() {
		if (!this._focusState) return;

		setTimeout(() => {
			const activeElement = document.activeElement;
			const isBodyOrNull = !activeElement || activeElement === document.body;
			const isInside = this._body.contains(activeElement)
				|| this._container.querySelector('.dashboard-grid-widget-header')?.contains(activeElement);
			if (!isBodyOrNull && !isInside) return;

			try {
				switch (this._focusState.type) {
					case 'aggregation-button': {
						const btn = this._container.querySelector('.rme-graph-display-trigger');
						if (btn) btn.focus();
						break;
					}
					case 'legend-header': {
						const headers = Array.from(this._body.querySelectorAll('.svg-graph-legend-header'));
						if (headers[this._focusState.index]) headers[this._focusState.index].focus();
						break;
					}
					case 'legend-item': {
						const items = Array.from(this._body.querySelectorAll('.svg-graph-legend-item'));
						const target = items.find(it => it.querySelector('span')?.textContent === this._focusState.metric);
						if (target) target.focus();
						break;
					}
				}
			}
			catch (e) {
				console.warn('Could not restore focus:', e);
			}
		}, 100);
	}

	_setupScrollListener() {
		const legendContainer = this._body.querySelector('.svg-graph-legend');
		if (legendContainer) {
			legendContainer.addEventListener('scroll', () => {
				this._currentScrollTop = legendContainer.scrollTop;
			});
		}
	}

	_scrollToLastPosition() {
		const legendContainer = this._body.querySelector('.svg-graph-legend');
		if (!legendContainer) return;
		legendContainer.scrollTop = this._currentScrollTop;
	}

	// -------------------------------------------------------------------------
	// Legend column sorting
	// -------------------------------------------------------------------------

	_setupLegendSorting() {
		const legend = this._body.querySelector('.svg-graph-legend-statistic');
		if (!legend) return;

		const headers = Array.from(legend.querySelectorAll('.svg-graph-legend-header'));
		// Name + one stat column (2 headers) is sortable; only a bare name row is not.
		if (headers.length < 2) return;

		// The Name header is PHP-rendered first (svg-graph-legend-header-name);
		// with it, header index i maps 1:1 onto row cell i (group[0] = the
		// item/name cell). Without it (3 headers), cells are offset by one.
		const has_name = headers[0].classList.contains('svg-graph-legend-header-name') ? 1 : 0;

		headers.forEach((header) => {
			header.setAttribute('tabindex', '0');
			header.setAttribute('role', 'button');
			// aria-sort is only valid on columnheader cells, and this flat
			// grid has no row structure - the sort state rides the
			// accessible name instead (see sortLegend()).
			header.dataset.ariaBase = `${header.textContent.trim()}, sortable column header`;
			header.setAttribute('aria-label', header.dataset.ariaBase);

			const arrow = document.createElement('span');
			arrow.className = 'rme-svg-graph-legend-sort-arrow';
			arrow.setAttribute('aria-hidden', 'true');
			arrow.innerHTML = '&#9650;<br>&#9660;';
			header.appendChild(arrow);
		});

		// Original (server) row order, captured once per render: the stable
		// base every sort starts from, and the order the third click restores.
		const originalGroups = (() => {
			const dataDivs = Array.from(legend.children).slice(headers.length);
			const groups = [];
			let i = 0;
			while (i < dataDivs.length) {
				const group = [];
				if (!dataDivs[i].classList.contains('svg-graph-legend-item')) break;
				group.push(dataDivs[i]);
				i++;
				while (i < dataDivs.length && !dataDivs[i].classList.contains('svg-graph-legend-item')) {
					group.push(dataDivs[i]);
					i++;
				}
				groups.push(group);
			}
			return groups;
		})();

		const sortLegend = (colIndex, forceApply = false) => {
			if (!forceApply) {
				// Pie-chart cycle: first click ascending, second descending,
				// third clears the sort (original order). Clicking another
				// column jumps straight to its ascending pass.
				if (this._legend_sort?.colIndex === colIndex) {
					this._legend_sort = this._legend_sort.direction === 1
						? {colIndex, direction: -1}
						: null;
				}
				else {
					this._legend_sort = {colIndex, direction: 1};
				}
			}

			const sortedCol = this._legend_sort ? this._legend_sort.colIndex : null;
			const direction = this._legend_sort ? this._legend_sort.direction : 0;

			headers.forEach((header, i) => {
				const arrow = header.querySelector('span');
				if (i === sortedCol) {
					arrow.textContent = direction === 1 ? '▲' : '▼';
					arrow.classList.add('active');
					header.setAttribute('aria-label', `${header.dataset.ariaBase}, `
						+ (direction === 1 ? t('sorted ascending') : t('sorted descending')));
				}
				else {
					arrow.innerHTML = '&#9650;<br>&#9660;';
					arrow.classList.remove('active');
					header.setAttribute('aria-label', header.dataset.ariaBase);
				}
			});

			const groups = originalGroups;

			const isNoData = (group) =>
				group.some(div => div.textContent.trim().toLowerCase() === '[no data]');

			let ordered;

			if (sortedCol === null) {
				ordered = groups;
			}
			else if (has_name && sortedCol === 0) {
				// Name sort: every row has a name, so no-data rows sort too
				// (the null-last rule applies to VALUE sorts only).
				ordered = groups
					.map(g => ({g, k: g[0].textContent.trim()}))
					.sort((a, b) => direction * CWidgetSvgGraphRME.#natCasecmp(a.k, b.k))
					.map(x => x.g);
			}
			else {
				const noDataGroups = [];
				const dataGroups = [];
				groups.forEach(g => (isNoData(g) ? noDataGroups : dataGroups).push(g));

				// Decorate-sort-undecorate: _getNumValue regex-parses the cell text, so comparator
				// calls cost O(n log n) parses; the fragment turns the reorder into one append
				// (appendChild moves the nodes, so no separate remove pass).
				const keyed = dataGroups.map(g => ({g, v: this._getNumValue(g[sortedCol + 1 - has_name]?.textContent ?? '')}));
				keyed.sort((a, b) => {
					if (a.v === null && b.v === null) return 0;
					if (a.v === null) return 1 * direction;
					if (b.v === null) return -1 * direction;
					return (a.v < b.v ? -1 : a.v > b.v ? 1 : 0) * direction;
				});

				ordered = keyed.map(x => x.g).concat(noDataGroups);
			}

			const frag = document.createDocumentFragment();
			for (const g of ordered) for (const div of g) frag.appendChild(div);
			legend.appendChild(frag);

			this._announceToScreenReader(sortedCol === null
				? 'Sorting cleared, original order restored'
				: `Sorted by ${headers[sortedCol].textContent.trim()} in ${direction === 1 ? 'ascending' : 'descending'} order`
			);
		};

		headers.forEach((header, idx) => {
			header.addEventListener('click', () => sortLegend(idx));
			header.addEventListener('keydown', (e) => {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					sortLegend(idx);
				}
			});
		});

		if (this._legend_sort) {
			sortLegend(this._legend_sort.colIndex, true);
		}
	}

	// PHP strnatcasecmp parity for client sorts (family text-sort rule, parity-by-copy from the RME table
	// module's #natCasecmp): digit runs compare numerically, everything else per character, case-insensitive.
	static #natCasecmp(a, b) {
		a = String(a).toLowerCase();
		b = String(b).toLowerCase();
		const isDigit = c => c >= '0' && c <= '9';
		let i = 0;
		let j = 0;
		for (;;) {
			if (i >= a.length && j >= b.length) return 0;
			if (i >= a.length) return -1;
			if (j >= b.length) return 1;
			const ca = a[i];
			const cb = b[j];
			if (isDigit(ca) && isDigit(cb)) {
				let ra = i;
				while (ra < a.length && isDigit(a[ra])) ra++;
				let rb = j;
				while (rb < b.length && isDigit(b[rb])) rb++;
				const na = parseFloat(a.slice(i, ra));
				const nb = parseFloat(b.slice(j, rb));
				if (na !== nb) return na < nb ? -1 : 1;
				i = ra;
				j = rb;
				continue;
			}
			if (ca !== cb) return ca < cb ? -1 : 1;
			i++;
			j++;
		}
	}

	_announceToScreenReader(message) {
		let liveRegion = document.getElementById('graph-sr-live-region');
		if (!liveRegion) {
			liveRegion = document.createElement('div');
			liveRegion.id = 'graph-sr-live-region';
			liveRegion.setAttribute('role', 'status');
			liveRegion.setAttribute('aria-live', 'polite');
			liveRegion.setAttribute('aria-atomic', 'true');
			liveRegion.style.position = 'absolute';
			liveRegion.style.left = '-10000px';
			liveRegion.style.width = '1px';
			liveRegion.style.height = '1px';
			liveRegion.style.overflow = 'hidden';
			document.body.appendChild(liveRegion);
		}
		liveRegion.textContent = '';
		setTimeout(() => { liveRegion.textContent = message; }, 100);
	}

	// -------------------------------------------------------------------------
	// Value parsing helpers (used by legend column sorting)
	// -------------------------------------------------------------------------

	_isNumeric(x) {
		return !isNaN(parseFloat(x)) && isFinite(x);
	}

	_handleDateStr(x, regex) {
		for (const match of x.matchAll(regex)) {
			if (match.length > 0) {
				const epoch = new Date(match.input);
				return String(Math.floor(epoch.getTime() / 1000));
			}
		}
		return x;
	}

	_isUptime(x) {
		const re1 = /^([0-9]+)\s*(days?,)\s*([0-9]{2}):([0-9]{2}):([0-9]{2})/g;
		const re2 = /^([0-9]{2}):([0-9]{2}):([0-9]{2})/g;
		for (const m of x.matchAll(re1)) {
			if (m.length > 0) {
				const days = parseInt(m[1]) * this.#seconds_per_day;
				const hours = parseInt(m[3]) * this.#seconds_per_hour;
				const mins = parseInt(m[4]) * this.#seconds_per_min;
				return String(days + hours + mins + parseInt(m[5]));
			}
		}
		for (const m of x.matchAll(re2)) {
			if (m.length > 0) {
				const hours = parseInt(m[1]) * this.#seconds_per_hour;
				const mins = parseInt(m[2]) * this.#seconds_per_min;
				return String(hours + mins + parseInt(m[3]));
			}
		}
		return null;
	}

	_isUnixtime(x) {
		// Keep in step with the unixtime branch of _formatUnits() (t('Never')).
		if (x === t('Never')) return '0';

		const re1 = /^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+([0-9]{2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s*([0-9]{4})/g;
		x = this._handleDateStr(x, re1);
		if (this._isNumeric(x)) return x;

		const re2 = /^([0-9]{4})-([0-9]{2})-([0-9]{2})\s{1,}([0-9]{2}):([0-9]{2}):([0-9]{2})\s*(AM|PM)?/g;
		x = this._handleDateStr(x, re2);
		if (this._isNumeric(x)) return x;

		return null;
	}

	_isSeconds(x) {
		const re1 = /^(-?\d*\.?\d*E?-?\d*)(ms|µs|ns|y|M|d|h|m|s)\s{0,}(\d*\.?\d*)(ms|µs|ns|y|M|d|h|m|s){0,1}\s{0,}(\d*\.?\d*)(ms|µs|ns|y|M|d|h|m|s){0,1}/g;
		const re2 = /^< 1 ms/g;
		for (const m of x.matchAll(re1)) {
			if (m.length > 0) {
				let s = parseFloat(m[1]) * this.#sMultiplier.get(m[2]);
				if (m[3] && m[4]) s += parseFloat(m[3]) * this.#sMultiplier.get(m[4]);
				if (m[5] && m[6]) s += parseFloat(m[5]) * this.#sMultiplier.get(m[6]);
				return String(s);
			}
		}
		for (const m of x.matchAll(re2)) {
			if (m.length > 0) return '0';
		}
		return null;
	}

	_checkIfDate(x) {
		let v;
		v = this._isUptime(x);    if (v !== null) return v;
		v = this._isUnixtime(x);  if (v !== null) return v;
		v = this._isSeconds(x);   if (v !== null) return v;
		return x;
	}

	_getNumValue(x, units = '') {
		const original_units = units;

		if (this._isNumeric(x)) return parseFloat(x);

		if (!units) {
			x = this._checkIfDate(x);
			if (this._isNumeric(x)) return parseFloat(x);
		}
		else {
			switch (units) {
				case 's':       { const v = this._isSeconds(x);  if (v !== null) return parseFloat(v); break; }
				case 'uptime':  { const v = this._isUptime(x);   if (v !== null) return parseFloat(v); break; }
				case 'unixtime':{ const v = this._isUnixtime(x); if (v !== null) return parseFloat(v); break; }
				default: units = '';
			}
		}

		if (x === '' || x == null) return 0;

		const parts = x.split(' ');
		if (parts.length === 2) {
			const numValue = parts[0];
			const unitsInDisplay = units || parts[1];

			if (this._isNumeric(numValue)) {
				let mul;
				if (unitsInDisplay !== undefined) {
					if (original_units === 'B') {
						mul = this.#BMultiplier.get(unitsInDisplay.charAt(0));
					}
					else if (original_units === unitsInDisplay || original_units.startsWith('!')) {
						// literal units - no scaling
					}
					else {
						mul = this.#Multiplier.get(unitsInDisplay.charAt(0));
					}
					if (mul) return parseFloat(numValue) * mul;
					return parseFloat(numValue);
				}
				return parseFloat(numValue);
			}
			return 0;
		}
		if (parts.length === 1 && this._isNumeric(parts[0])) {
			return parseFloat(parts[0]);
		}
		return 0;
	}
}
