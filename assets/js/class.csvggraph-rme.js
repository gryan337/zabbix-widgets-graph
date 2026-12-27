/*
 * JQuery class that initializes interactivity for SVG graph.
 *
 * Fork provenance: upstream baseline js/class.csvggraph.js (Zabbix 7.4.15),
 * registered as $.fn.svggraphrme so it coexists with the stock plugin.
 * Deltas vs upstream:
 *  - hintbox improvements: per-metric sorting of hintbox rows; rows are
 *    uncapped (no hint_max_rows) - the core .hintbox-container scrolls;
 *  - host-version compat seams for 7.4.x and 8.0.x hosts:
 *    target.event_x/event_y deleted after positioning so the older 7.4
 *    positionElement() cursor cache cannot go stale (no-ops on newer hosts);
 *    Focuser is missing before 7.4.9, so fall back to the Overlay methods.
 *
 * Supported options:
 *  - SBox - time range selector;
 *  - show_problems - show problems in hintbox when mouse is moved over the problem zone;
 *  - min_period - min period in seconds that must be s-boxed to change the data in dashboard timeselector.
 */
(function ($) {
	"use strict";

	const seconds_per_day = 86400;
	const seconds_per_hour = 3600;
	const seconds_per_min = 60;

	const DateUnits = [
		's', 'unixtime', 'uptime'
	];

	const Multiplier = new Map([
		['Y', 1000**8],
		['Z', 1000**7],
		['E', 1000**6],
		['P', 1000**5],
		['T', 1000**4],
		['G', 1000**3],
		['M', 1000**2],
		['K', 1000]
	]);

	const sMultiplier = new Map([
		['y', 86400 * 365],
		['M', 86400 * 30],
		['d', 86400],
		['h', 3600],
		['m', 60],
		['s', 1],
		['ms', 0.001],
		['µs', 1e-6],
		['ns', 1e-9]
	]);

	function _isNumeric(x) {
		return !isNaN(parseFloat(x)) && isFinite(x);
	}

	function _handleDateStr(x, regex) {
		var datematch = x.matchAll(regex);
		for (const match of datematch) {
			if (match.length > 0) {
				var epoch = new Date(match.input);
				return String(epoch.getTime());
			}
		}
		return x;
	}

	function checkIfDate(x) {
		if (_isNumeric(x)) {
			return x;
		}

		var uptime_reone = /^([0-9]+)\s*(days?,)\s*([0-9]{2}):([0-9]{2}):([0-9]{2})/g;
		var uptime_retwo = /^([0-9]{2}):([0-9]{2}):([0-9]{2})/g;
		var uptime_matchone = x.matchAll(uptime_reone);
		var uptime_matchtwo = x.matchAll(uptime_retwo);
		for (const match of uptime_matchone) {
			if (match.length > 0) {
				var days = parseInt(match[1]) * seconds_per_day;
				var hours = parseInt(match[3]) * seconds_per_hour;
				var mins = parseInt(match[4]) * seconds_per_min;
				var uptime = days + hours + mins + parseInt(match[5]);
				return String(uptime);
			}
		}

		for (const match of uptime_matchtwo) {
			if (match.length > 0) {
				var hours = parseInt(match[1]) * seconds_per_hour;
				var mins = parseInt(match[2]) * seconds_per_min;
				var uptime = hours + mins + parseInt(match[3]);
				return String(uptime);
			}
		}

		var s_reone = /^(\-?\d*\.?\d*E?\-?\d*)(ms|µs|ns|y|M|d|h|m|s)\s{0,}(\d*\.?\d*)(ms|µs|ns|y|M|d|h|m|s){0,1}\s{0,}(\d*\.?\d*)(ms|µs|ns|y|M|d|h|m|s){0,1}/g;
		var s_retwo = /^< 1 ms/g;
		var s_matchone = x.matchAll(s_reone);
		var s_matchtwo = x.matchAll(s_retwo);
		for (const match of s_matchone) {
			if (match.length > 0) {
				var one = parseFloat(match[1]) * sMultiplier.get(match[2]);
				var two = 0;
				if (match[3] && match[4]) {
					var two = parseFloat(match[3]) * sMultiplier.get(match[4]);
				}

				var three = 0;
				if (match[5] && match[6]) {
					var three = parseFloat(match[5]) * sMultiplier.get(match[6]);
				}

				var s = one + two + three;
				return String(s);
			}
		}

		for (const match of s_matchtwo) {
			if (match.length > 0) {
				return '0';
			}
		}

		if (x == 'Never') {
			return '0';
		}

		var date_reone = /^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+([0-9]{2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s*([0-9]{4})/g;
		x = _handleDateStr(x, date_reone);
		if (_isNumeric(x)) {
			return x;
		}

		var date_retwo = /^([0-9]{4})-([0-9]{2})-([0-9]{2})\s{1,}([0-9]{2}):([0-9]{2}):([0-9]{2})\s*(AM|PM)?/g;
		x = _handleDateStr(x, date_retwo);

		return x;
	}

	function sortHelper(x) {
		var v = x.v;
		if (v === null) {
			return null;
		}

		var splitx = v.split(/(\s+)/).filter( function(e) { return e.trim().length > 0; } );

		var configured_units = x.g.dataset.units || '';
		if (configured_units.startsWith('!')) {
			return splitx[0];
		}

		if (DateUnits.includes(configured_units)) {
			v = checkIfDate(v);
			return v;
		}

		// Numeric value (scaled by a leading K/M/G/... suffix on the unit token
		// when present) or null when the label has no leading number - e.g.
		// multi-word units ("900 req per s") parse from the first token; a
		// non-numeric label yields null so the comparator never sees NaN.
		if (splitx.length >= 1 && _isNumeric(splitx[0])) {
			var numValue = parseFloat(splitx[0]);
			var units_in_display = splitx[1];

			if (units_in_display !== undefined) {
				var multiplier = Multiplier.get(units_in_display.charAt(0));

				if (multiplier) {
					return numValue * multiplier;
				}
			}
			return numValue;
		}

		return null;
	}

	function sBoxKeyboardInteraction(e) {
		if (e.keyCode == 27) {
			destroySBox(e, e.data.graph);
		}
	}

	function disableSelect(e) {
		e.preventDefault();
	}

	function destroySBox(e, graph) {
		var graph = graph || e.data.graph,
			data = graph.data('options');

		if (data) {
			if (!data.isHintBoxFrozen && !data.isTriggerHintBoxFrozen) {
				graph.data('widget')._resumeUpdating();
			}

			jQuery('.svg-graph-selection', graph).attr({'width': 0, 'height': 0});
			jQuery('.svg-graph-selection-text', graph).text('');
			graph.data('options').boxing = false;
		}

		dropDocumentListeners(e, graph);
	}

	/**
	 * Function removes SBox related $(document) event listeners:
	 *  - if no other widget have active SBox;
	 *  - to avoid another call of destroySBox on 'mouseup' (in case if user has pressed ESC).
	 */
	function dropDocumentListeners(e, graph) {
		let widgets_boxing = 0; // Number of widgets with active SBox.

		for (const dashboard_page of ZABBIX.Dashboard.getDashboardPages()) {
			dashboard_page.getWidgets().forEach((widget) => {
				if (widget.getType() === 'svggraph-rme' && widget._svg !== null) {
					const options = jQuery(widget._svg).data('options');
					if (options !== undefined && options.boxing) {
						widgets_boxing++;
					}
				}
			});
		}

		if (widgets_boxing == 0 || (e && 'keyCode' in e && e.keyCode == 27)) {
			jQuery(document)
				.off('selectstart', disableSelect)
				.off('keydown', sBoxKeyboardInteraction)
				.off('mousemove', moveSBoxMouse)
				.off('mouseup', destroySBox)
				.off('mouseup', endSBoxDrag);
		}
	}

	// Dash vocabulary for the hintbox overlay swatches - must match the
	// stroke-dasharray values in widget.css so the swatch reads as the drawn
	// geometry.
	var OVERLAY_DASH = {trend: '9 5', forecast: '5 3', pband: '2 4', band: '7 3 2 3'};

	// Pinned hintboxes are draggable by a grab strip in the header (8.0
	// main.js:509-522 / drag_listeners :888-941; no 7.4 host ships the
	// machinery, so the module supplies handle and listeners). One drag at a
	// time; the temporary global style rule keeps the cursor shape and stops
	// underlying elements from receiving events mid-drag, exactly as 8.0 does.
	var drag_style = null;
	var drag_el = null;
	var drag_dx = 0;
	var drag_dy = 0;
	var drag_pending = false;

	function pinnedDragStart(e) {
		drag_style = document.createElement('style');
		document.head.appendChild(drag_style);
		drag_style.sheet.insertRule(
			'* { user-select: none; pointer-events: none; cursor: grabbing !important; }'
		);

		drag_el = e.target.offsetParent;
		drag_dx = e.clientX - drag_el.offsetLeft;
		drag_dy = e.clientY - drag_el.offsetTop;

		document.addEventListener('mousemove', pinnedDragMove);
		document.addEventListener('mouseup', pinnedDragStop);
	}

	function pinnedDragMove(e) {
		if (drag_pending) {
			return;
		}

		drag_pending = true;

		requestAnimationFrame(function () {
			if (drag_el === null) {
				drag_pending = false;
				return;
			}

			var parent = drag_el.classList.contains('hintbox-position-fixed')
				? document.body
				: drag_el.offsetParent;
			var rect = drag_el.getBoundingClientRect();

			var max_left = parent.scrollWidth - rect.width;
			var max_top = parent.scrollHeight - rect.height;

			drag_el.style.left = Math.min(Math.max(0, e.clientX - drag_dx), max_left) + 'px';
			drag_el.style.top = Math.min(Math.max(0, e.clientY - drag_dy), max_top) + 'px';

			drag_pending = false;
		});
	}

	function pinnedDragStop() {
		drag_style.remove();
		drag_el = null;
		drag_pending = false;

		document.removeEventListener('mousemove', pinnedDragMove);
		document.removeEventListener('mouseup', pinnedDragStop);
	}

	// Presence-gated twice: an 8.0 core creates its own handle in createBox
	// (skip entirely), and pre-7.4.15 hosts have no .hintbox-header yet (make
	// one). The handle lands after the close button, the 8.0 DOM order.
	function makePinnedBoxDraggable(box) {
		if (box.querySelector('.hintbox-draggable-handle') !== null) {
			return;
		}

		box.classList.add('hintbox-static');

		var header = box.querySelector('.hintbox-header');

		if (header === null) {
			header = document.createElement('div');
			header.classList.add('hintbox-header');
			box.prepend(header);
		}

		var handle = document.createElement('div');
		handle.classList.add('hintbox-draggable-handle');
		handle.addEventListener('mousedown', pinnedDragStart);
		header.append(handle);
	}

	function destroyHintbox(graph) {
		var data = graph.data('options'),
			hbox = graph.data('hintbox') || null;

		if (hbox !== null && (data.isHintBoxFrozen === false && data.isTriggerHintBoxFrozen === false)) {
			graph.removeAttr('data-expanded');
			removeFromOverlaysStack(graph[0].hintboxid);
			graph.off('mouseup', makeHintboxStatic);
			graph.removeData('hintbox');
			graph.removeData('hint_sig');
			graph.removeData('hint_rows');
			hbox.remove();

			if (graph[0].observer !== undefined) {
				graph[0].observer.disconnect();

				delete graph[0].observer;
			}
		}
	}

	function hideHelper(graph) {
		graph.find('.svg-helper').attr({'x1': -10, 'x2': -10});
		graph.find('.svg-point-highlight').attr({'cx': -10, 'cy': -10});
	}

	// Create a new hintbox and stick it to certain position where user has clicked.
	// execCommand fallback for contexts where the async clipboard is denied.
	function fallbackCopy(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		document.body.appendChild(ta);
		ta.select();
		document.execCommand('copy');
		ta.remove();
	}

	function makeHintboxStatic(e, graph) {
		var graph = graph || e.data.graph,
			data = graph.data('options'),
			hbox = graph.data('hintbox'),
			content = hbox ? hbox.find('.svg-graph-hintbox') : null;

		destroyHintbox(graph);

		if (content) {
			graph[0].hintBoxItem = hintBox.createBox(e, graph[0], content[0], '', true, false, '.wrapper', false);

			makePinnedBoxDraggable(graph[0].hintBoxItem[0]);

			if (graph.data('simpleTriggersHintbox')) {
				data.isTriggerHintBoxFrozen = true;
			}
			else {
				data.isHintBoxFrozen = true;

				// Frozen value hintbox gets a "Copy values" action: time line
				// plus one name<TAB>value row per visible series.
				var widget = graph.data('widget');
				var box = graph[0].hintBoxItem;

				if (widget && box && box[0].querySelector('.rme-hintbox-copy') === null
						&& box[0].querySelector('ul') !== null) {
					var clock = null;
					var cr = widget._svg_options ? widget._svg_options.client_render : null;

					if (cr && e && e.clientX !== undefined) {
						var offx = e.clientX - graph.offset().left;
						clock = Number(cr.time_from)
							+ (offx - data.dimX) / data.dimW * (Number(cr.time_to) - Number(cr.time_from));
					}

					var btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'rme-hintbox-copy';
					btn.textContent = t('Copy values');
					btn.addEventListener('click', function () {
						var lines = [];
						if (clock !== null) {
							lines.push(widget._formatClock(clock));
						}
						box[0].querySelectorAll('ul li').forEach(function (li) {
							var txt = li.textContent.trim();
							var cut = txt.lastIndexOf(': ');
							lines.push(cut === -1 ? txt : txt.slice(0, cut) + '\t' + txt.slice(cut + 2));
						});
						var ack = function () {
							btn.textContent = t('Copied');
							setTimeout(function () { btn.textContent = t('Copy values'); }, 900);
						};
						var text = lines.join('\n');
						if (navigator.clipboard && navigator.clipboard.writeText) {
							navigator.clipboard.writeText(text).then(ack, function () {
								fallbackCopy(text);
								ack();
							});
						}
						else {
							fallbackCopy(text);
							ack();
						}
					});
					// Bottom bar on the box root, OUTSIDE the scrolling
					// .hintbox-container, so the button stays visible however
					// long the row list is. Own class only: reusing
					// svg-graph-hintbox here would make the silent-mode
					// rebuild's find('.svg-graph-hintbox').replaceWith()
					// clobber the bar.
					var bar = document.createElement('div');
					bar.className = 'rme-hintbox-copybar';
					bar.appendChild(btn);
					box[0].appendChild(bar);
				}

				// Pinned rows become selection controls (8.0 pinned-hintbox
				// family); wired at freeze time because transient hintboxes
				// are rebuilt per mousemove.
				if (widget && box) {
					widget._onPinnedHintboxOpen(box[0]);
				}
			}

			graph.data('widget')._pauseUpdating();

			graph[0].hintBoxItem.on('onDeleteHint.hintBox', function(e) {
				graph.data('widget')._resumeUpdating();
				graph.data('widget')._onPinnedHintboxClose();

				data.isTriggerHintBoxFrozen = false;
				data.isHintBoxFrozen = false; // Unfreeze because only unfrozen hintboxes can be removed.
				graph.off('mouseup', hintboxSilentMode);
				destroyHintbox(graph);
			});

			delete graph[0].event_x;
			delete graph[0].event_y;
			hintBox.positionElement(e, graph[0], graph[0].hintBoxItem);

			if (typeof Focuser !== 'undefined') {
				Focuser.recoverFocus(graph[0].hintBoxItem[0]);
				Focuser.containFocus(graph[0].hintBoxItem[0]);
			}
			else {
				Overlay.prototype.recoverFocus.call({'$dialogue': graph[0].hintBoxItem});
				Overlay.prototype.containFocus.call({'$dialogue': graph[0].hintBoxItem});
			}

			graph
				.off('mouseup', hintboxSilentMode)
				.on('mouseup', {graph: graph}, hintboxSilentMode);
			graph.data('hintbox', graph[0].hintBoxItem);
		}
	}

	/**
	 * Silent mode means that hintbox is waiting for click to be repositioned. Once user clicks on graph, existing
	 * hintbox will be repositioned with a new values in the place where user clicked on.
	 */
	function hintboxSilentMode(e) {
		var graph = e.data.graph,
			data = graph.data('options');

		if (data.isHintBoxFrozen) {
			data.isHintBoxFrozen = false;
			showHintbox(e, graph);
			makeHintboxStatic(e, graph);
		}
		if (data.isTriggerHintBoxFrozen) {
			data.isTriggerHintBoxFrozen = false;
			showSimpleTriggerHintbox(e, graph);
			makeHintboxStatic(e, graph);
		}
	}

	function startSBoxDrag(e) {
		// Shift-drag is the range-inspect brush (class.widget.js); it reads
		// the range without changing the time window, so the sbox must not
		// claim the gesture.
		if (e.shiftKey) {
			return;
		}

		e.stopPropagation();

		var graph = e.data.graph,
			offsetX = e.clientX - graph.offset().left,
			data = graph.data('options');

		if (data.dimX <= offsetX && offsetX <= data.dimX + data.dimW && data.dimY <= e.offsetY
				&& e.offsetY <= data.dimY + data.dimH) {
			jQuery(document)
				.on('selectstart', disableSelect)
				.on('keydown', {graph: graph}, sBoxKeyboardInteraction)
				.on('mousemove', {graph: graph}, moveSBoxMouse)
				.on('mouseup', {graph: graph}, endSBoxDrag);

			data.start = offsetX - data.dimX;
		}
	}

	function moveSBoxMouse(e) {
		e.stopPropagation();

		var graph = e.data.graph,
			data = graph.data('options'),
			$sbox = jQuery('.svg-graph-selection', graph),
			$stxt = jQuery('.svg-graph-selection-text', graph),
			offsetX = e.clientX - graph.offset().left;

		data.end = offsetX - data.dimX;

		// If mouse movement detected (SBox has dragged), destroy opened hintbox and pause widget refresh.
		if (data.start != data.end && !data.boxing) {
			graph.data('widget')._pauseUpdating();
			data.isHintBoxFrozen = false;
			data.isTriggerHintBoxFrozen = false;
			data.boxing = true;
			destroyHintbox(graph);
			hideHelper(graph);
		}

		if (data.boxing) {
			data.end = Math.min(offsetX - data.dimX, data.dimW);
			data.end = (data.end > 0) ? data.end : 0;

			$sbox.attr({
				'x': (Math.min(data.start, data.end) + data.dimX) + 'px',
				'y': data.dimY + 'px',
				'width': Math.abs(data.end - data.start) + 'px',
				'height': data.dimH
			});

			var seconds = Math.round(Math.abs(data.end - data.start) * data.spp),
				label = formatTimestamp(seconds, false, true)
					+ (seconds < data.minPeriod ? ' [min 1' + t('S_MINUTE_SHORT') + ']' : '');

			$stxt
				.text(label)
				.attr({
					'x': (Math.min(data.start, data.end) + data.dimX + 5) + 'px',
					'y': (data.dimY + 15) + 'px'
				});
		}
	}

	// Method to end selection of horizontal area in graph.
	function endSBoxDrag(e) {
		e.stopPropagation();

		var graph = e.data.graph,
			data = graph.data('options'),
			offsetX = e.clientX - graph.offset().left,
			set_date = data && data.boxing;

		destroySBox(e, graph);

		if (set_date) {
			data.end = Math.min(offsetX - data.dimX, data.dimW);

			var seconds = Math.round(Math.abs(data.end - data.start) * data.spp),
				from_offset = Math.floor(Math.min(data.start, data.end)) * data.spp,
				to_offset = Math.floor(data.dimW - Math.max(data.start, data.end)) * data.spp;

			if (seconds > data.minPeriod && (from_offset > 0 || to_offset > 0)) {
				const widget = graph.data('widget');

				updateTimeSelector(widget, {
					method: 'rangeoffset',
					from: data.timePeriod.from,
					to: data.timePeriod.to,
					from_offset: Math.max(0, Math.ceil(from_offset)),
					to_offset: Math.ceil(to_offset)
				})
					.then((time_period) => {
						if (time_period === null) {
							return;
						}

						// _forceUpdate(), not _startUpdating(): the base-class freshness
						// guard only exempts the stock 'svggraph' type, so a plain
						// _startUpdating() here is silently swallowed for this widget -
						// the feedback/broadcast below updates every OTHER panel while
						// the sbox origin keeps its old window (see _update() override
						// in class.widget.js).
						widget._forceUpdate();
						widget.feedback({time_period});
						widget.broadcast({
							[CWidgetsData.DATA_TYPE_TIME_PERIOD]: time_period
						});
					});
			}
		}
	}

	function updateTimeSelector(widget, data) {
		widget._schedulePreloader();

		const curl = new Curl('zabbix.php');

		curl.setArgument('action', 'timeselector.calc');

		return fetch(curl.getUrl(), {
			method: 'POST',
			headers: {'Content-Type': 'application/json'},
			body: JSON.stringify(data)
		})
			.then((response) => response.json())
			.then((time_period) => {
				if ('error' in time_period) {
					throw {error: time_period.error};
				}

				if ('has_fields_errors' in time_period) {
					throw new Error();
				}

				return time_period;
			})
			.catch((exception) => {
				let title;
				let messages = [];

				if (typeof exception === 'object' && 'error' in exception) {
					title = exception.error.title;
					messages = exception.error.messages;
				}
				else {
					title = t('Unexpected server error.');
				}

				widget._updateMessages(messages, title);

				return null;
			})
			.finally(() => {
				widget._hidePreloader();
			});
	}

	// Parsed-geometry cache for the hover path: geometry and labels are
	// parsed once per paint and reused by every mousemove (the parse is the
	// dominant hover cost at high series/point counts). Any mutation inside
	// the svg clears the cache; the per-mousemove writers
	// (.svg-point-highlight, .svg-helper, .rme-graph-crosshair) are filtered
	// out so hovering cannot invalidate its own cache.
	function ensureGeomCache(graph) {
		var cache = graph.__rmeGeomCache;

		if (cache === undefined) {
			cache = {series: new Map()};
			cache.observer = new MutationObserver(function (mutations) {
				for (var i = 0, l = mutations.length; l > i; i++) {
					var target = mutations[i].target;

					if (target.nodeType === 1 && target.classList
							&& (target.classList.contains('svg-point-highlight')
								|| target.classList.contains('svg-helper')
								|| target.classList.contains('rme-graph-crosshair'))) {
						continue;
					}

					cache.series.clear();
					return;
				}
			});
			cache.observer.observe(graph, {subtree: true, childList: true, attributes: true});
			graph.__rmeGeomCache = cache;
		}

		return cache.series;
	}

	// Coordinates stay the attribute STRINGS and the scans apply the same
	// conversions the uncached code applied, so cached and uncached results
	// are byte-identical. The .svg-point-highlight circle is excluded: it is
	// the group's first child, so it can never win a "last match in DOM
	// order" scan, and its label is always null.
	function buildSeriesGeometry(node) {
		var geom = {
			type: node.getAttribute('data-set'),
			entries: [],
			tol: getDataPointTolerance(node),
			hl: node.querySelectorAll('.svg-point-highlight')[0]
		};

		switch (geom.type) {
			case 'points':
				var circle_nodes = node.querySelectorAll('circle:not(.svg-point-highlight)');

				for (var c = 0, cl = circle_nodes.length; cl > c; c++) {
					geom.entries.push({
						x: circle_nodes[c].getAttribute('cx'),
						y: circle_nodes[c].getAttribute('cy'),
						v: circle_nodes[c].getAttribute('label')
					});
				}
				break;

			case 'bar':
				var polygons_nodes = node.querySelectorAll('polygon');

				for (var c = 0, cl = polygons_nodes.length; cl > c; c++) {
					var coord = polygons_nodes[c].getAttribute('points').split(' ').map(function (val) {
						return val.split(',');
					});

					// Always gate on the polygon's own left edge (x1). data-px
					// (the coalesced group's left edge) is NOT monotone in DOM
					// order once a sub-pixel group fans out into side-by-side
					// sub-stacks: they all carry the same data-px = group_x1,
					// so for any hover x >= group_x1 they ALL qualify and the
					// DOM-last one (often an off-canvas 0-height tail poly)
					// wins - reading "0" for every metric while nonzero bars
					// sit under the cursor. x1 IS monotone (each sub-stack
					// sits to the right of the previous), so "last with
					// x1 <= x" is the polygon actually under the cursor.
					geom.entries.push({
						x: coord[0][0],
						y: coord[1][1],
						v: polygons_nodes[c].getAttribute('label'),
						p: (coord[2][0] - coord[0][0]) / 2,
						s: polygons_nodes[c].getAttribute('data-px')
					});
				}
				break;

			case 'staircase':
			case 'line':
				// Only elements carrying a label hold samples. The group also
				// contains the highlight circle, area fill and min/max lines,
				// which have none. Vertices are matched to labels one element
				// at a time, so one element can never shift another's values.
				var data_nodes = node.children;

				for (var n = 0, nl = data_nodes.length; n < nl; n++) {
					var label = data_nodes[n].getAttribute('label');

					if (!label) {
						continue;
					}

					var labels = label.split(','),
						direction_string = data_nodes[n].tagName.toLowerCase() === 'circle'
							? '_' + data_nodes[n].getAttribute('cx') + ','
								+ data_nodes[n].getAttribute('cy')
							: data_nodes[n].getAttribute('d');

					if (!direction_string) {
						continue;
					}

					var direction = ED // Edge transforms 'd' attribute.
						? direction_string.replace(/([ML])\s(\d+)\s(\d+)/g, '$1$2,$3').split(' ')
						: direction_string.split(' ');

					for (var index = 0, len = direction.length; index < len; index++) {
						var point = direction[index].substr(1).split(','),
							value = labels[geom.type === 'line' ? index : Math.ceil(index / 2)];

						geom.entries.push({
							x: point[0],
							y: point[1],
							v: value === undefined ? null : value,
							// 'L' continues the current path part; 'M'/'_' starts
							// a new part / isolated circle, so nothing is drawn
							// between the previous point and this one.
							isL: direction[index].charAt(0) === 'L'
						});
					}
				}
				break;
		}

		return geom;
	}

	// Rightmost entry whose x (parseInt, as the scans always compared) is
	// <= x, or -1. Entries are in draw order: x is non-decreasing within a
	// series (fragments are emitted sorted by start x and are time-disjoint),
	// so a binary search returns the same index the old tail-first linear
	// scan found, at O(log n) per series per mousemove.
	function bisectLast(entries, x) {
		var lo = 0,
			hi = entries.length - 1,
			ans = -1,
			mid;

		while (lo <= hi) {
			mid = (lo + hi) >> 1;

			if (x >= parseInt(entries[mid].x)) {
				ans = mid;
				lo = mid + 1;
			}
			else {
				hi = mid - 1;
			}
		}

		return ans;
	}

	function findValues(graph, x) {
		var data_sets = [],
			nodes = graph.querySelectorAll('[data-set]'),
			cache = ensureGeomCache(graph);

		for (var i = 0, l = nodes.length; l > i; i++) {
			// Legend interaction hides deselected series with display:none rather
			// than removing them from the DOM; skip those so the hintbox only
			// lists visible series.
			if (nodes[i].style && nodes[i].style.display === 'none') {
				continue;
			}

			var geom = cache.get(nodes[i]);

			if (geom === undefined) {
				geom = buildSeriesGeometry(nodes[i]);
				cache.set(nodes[i], geom);
			}

			var entries = geom.entries,
				px = -10,
				py = -10,
				pv = null,
				pp = 0,
				ps = 0,
				nx = null,
				ny = null;

			// Find matching X points ("last match in DOM order" throughout).
			switch (geom.type) {
			case 'points':
				if (entries.length > 0) {
					var test_x = Math.min(x, +entries[entries.length - 1].x);
					var c = bisectLast(entries, test_x);

					if (c >= 0) {
						px = entries[c].x;
						py = entries[c].y;
						pv = entries[c].v;
					}
				}
				break;

			case 'bar':
				px = 0;
				py = 0;

				var c = bisectLast(entries, x);

				if (c >= 0) {
					px = entries[c].x;
					py = entries[c].y;
					pv = entries[c].v;
					pp = entries[c].p;
					ps = entries[c].s;
				}
				break;

			case 'staircase':
			case 'line':
				var index = bisectLast(entries, x);

				// Blank labels are undrawn helper vertices (stacked
				// interpolation, crossing pinches); the nearest REAL
				// sample to the left is the value under the cursor.
				while (index >= 0 && entries[index].v === '') {
					index--;
				}

				if (index >= 0) {
					px = entries[index].x;
					py = entries[index].y;
					pv = entries[index].v;

					// Capture the next drawn segment endpoint (same
					// part only) so the hintbox row-highlight can test
					// proximity to the actual line/step under the
					// cursor instead of just the sample Y.
					if (index + 1 < entries.length && entries[index + 1].isL) {
						nx = parseInt(entries[index + 1].x);
						ny = parseInt(entries[index + 1].y);
					}
				}
				break;
			}

			data_sets.push({g: nodes[i], x: px, y: py, v: pv, p: pp, s: ps, nx: nx, ny: ny,
				tol: geom.tol, hl: geom.hl});
		}

		return data_sets;
	}

	function findProblems(graph, x) {
		var problems = [],
			problem_start,
			problem_width,
			nodes = graph.querySelectorAll('[data-info]');

		for (var i = 0, l = nodes.length; l > i; i++) {
			problem_start = +nodes[i].getAttribute('x');
			problem_width = +nodes[i].getAttribute('width');

			if (x > problem_start && problem_start + problem_width > x) {
				problems.push(JSON.parse(nodes[i].getAttribute('data-info')));
			}
		}

		return problems;
	}

	function setHelperPosition(e, graph) {
		var data = graph.data('options');
		graph.find('.svg-helper').attr({
			'x1': e.clientX - graph.offset().left,
			'y1': data.dimY,
			'x2': e.clientX - graph.offset().left,
			'y2': data.dimY + data.dimH
		});
	}

	/**
	 * Get tolerance for given data set. Tolerance is used to find which elements are hovered by mouse. Script takes
	 * actual data point and adds N pixels to all sides. Then looks if mouse is in calculated area. N is calculated by
	 * this function. Tolerance is used to find exactly matched point only.
	 */
	function getDataPointTolerance(ds) {
		var data_tag = ds.querySelector(':not(.svg-point-highlight)');

		// A series with no samples in the period draws only the highlight circle.
		if (data_tag === null) {
			return 0;
		}

		if (data_tag.tagName.toLowerCase() === 'circle') {
			return +ds.childNodes[1].getAttribute('r');
		}
		else {
			return +window.getComputedStyle(data_tag)['strokeWidth'];
		}
	}

	function showHintbox(e, graph) {
		var graph = graph || e.data.graph,
			data = graph.data('options'),
			hbox = graph.data('hintbox') || null,
			offsetX = e.clientX - graph.offset().left,
			html = null,
			hint_sig = null,
			hint_rows = null,
			ov_rows = null,
			in_x = false,
			in_values_area = false,
			in_problem_area = false;

		if (graph.data('simpleTriggersHintbox') || data.isTriggerHintBoxFrozen === true) {
			return;
		}

		if (data.boxing === true) {
			hideHelper(graph);
			return;
		}

		in_x = (data.dimX <= offsetX && offsetX <= data.dimX + data.dimW);
		in_problem_area = in_x && (data.dimY + data.dimH <= e.offsetY && e.offsetY <= data.dimY + data.dimH + 15);
		in_values_area = in_x && (data.dimY <= e.offsetY && e.offsetY <= data.dimY + data.dimH);

		// Show problems when mouse is in the 15px high area under the graph canvas.
		if (data.showProblems && data.isHintBoxFrozen === false && in_problem_area) {
			hideHelper(graph);

			var problems = findProblems(graph[0], e.offsetX),
				problems_total = problems.length;

			if (problems_total > 0) {
				var tbody = jQuery('<tbody>');

				problems.forEach(function (val, i) {
					tbody.append(
						jQuery('<tr>')
							.append(jQuery('<td>').append(jQuery('<a>', {'href': val.url}).text(val.clock)))
							.append(jQuery('<td>').append(val.r_eventid
								? jQuery('<a>', {'href': val.url}).text(val.r_clock)
								: val.r_clock)
							)
							.append(jQuery('<td>').append(
								jQuery('<span>', {'class': val.status_color}).text(val.status))
							)
							.append(jQuery('<td>', {'class': val.severity}).text(val.name))
					);
				});

				html = jQuery('<div>')
					.addClass('svg-graph-hintbox rme-svg-hintbox')
					.append(
						jQuery('<table>')
							.addClass('list-table compact-view')
							.append(tbody)
					);
			}
		}
		// Show graph values if mouse is over the graph canvas.
		else if (in_values_area) {
			// Set position of mouse following helper line.
			setHelperPosition(e, graph);

			// Find values.
			var points = findValues(graph[0], offsetX).map((p,ii) => ({...p, index:ii}))
			var orig = [...points]

			var show_hint = false,
				xy_point = false,
				tolerance;

			if (points.length > 0) {
				var xPoints = points.map(p => p.x).sort()
				var closestX = points[0].x
				if (xPoints.length > 1) {
					for (const p of points) {
						if (p.x < offsetX && Math.abs(offsetX - p.x) < Math.abs(offsetX - closestX)) {
							closestX = p.x
						}
					}
				}
			}

			points.sort((a,b) => {
				if (data.hintBoxSortOption === 0) {
					return a.g.getAttribute('data-metric').localeCompare(b.g.getAttribute('data-metric'));
				}

				// Value sort: rows whose label has no parseable value sort last
				// in either direction (directional-sort rule).
				var aCmp = sortHelper(a);
				var bCmp = sortHelper(b);
				aCmp = (aCmp === null) ? null : parseFloat(aCmp);
				bCmp = (bCmp === null) ? null : parseFloat(bCmp);

				if (aCmp === null && bCmp === null) return 0;
				if (aCmp === null) return 1;
				if (bCmp === null) return -1;

				return data.hintBoxSortOption === 1 ? aCmp - bCmp : bCmp - aCmp;
			});

			/**
			 * Decide if one specific value or list of all matching Xs should be highlighted and either to show or
			 * hide hintbox.
			 */
			if (data.isHintBoxFrozen === false) {
				points.forEach(function(point) {
					if (!show_hint && point.v !== null) {
						show_hint = true;
					}
					tolerance = point.tol;
					if (!xy_point && point.v !== null
							&& (+point.x + tolerance) > e.offsetX && e.offsetX > (+point.x - tolerance)
							&& (+point.y + tolerance) > e.offsetY && e.offsetY > (+point.y - tolerance)) {
						xy_point = point;
					}
				});
			}

			// Make html for hintbox.
			if (show_hint) {
				html = jQuery('<ul>');
			}

			var closestPoint = null
			var allClosePointIndexes = []
			var offsetY = e.offsetY
			// Decide which hintbox rows to invert. Bars keep the original
			// column-under-cursor rule; line/staircase/points do a real
			// proximity test against the drawn geometry so a lone sample far
			// to the left cannot trigger just because its Y matches.
			if (orig.length > 1) {
				for (const p of orig) {
					if (p.v === null) continue;

					var set = p.g.getAttribute('data-set');

					if (set === 'bar') {
						if (p.x !== closestX) continue;
						if (Math.abs(offsetY - p.y) < 2) {
							allClosePointIndexes.push(p.index)
						}
						if (offsetY > p.y) {
							if (!closestPoint) {
								closestPoint = p
							}
							else if (p.y === closestPoint.y && p.index < closestPoint.index) {
								closestPoint = p
							}
						}
					}
					else {
						var pxN = parseInt(p.x), pyN = parseInt(p.y);
						var d;

						if (set === 'points' || p.nx == null) {
							// Isolated dot, or last point of a part (nothing
							// drawn to its right): straight 2D distance to it.
							d = Math.hypot(offsetX - pxN, offsetY - pyN);
						}
						else {
							// Perpendicular distance from the cursor to the
							// drawn segment [px,py] -> [nx,ny], projection
							// clamped to the segment. A vertical-only test
							// goes sub-pixel on steep spikes; this stays
							// uniform regardless of slope. On a staircase
							// H-step ny === py so it reduces to |offsetY - py|
							// within [px, nx].
							var dx = p.nx - pxN, dy = p.ny - pyN;
							var len2 = dx * dx + dy * dy;
							var t = len2 > 0
								? Math.max(0, Math.min(1,
									((offsetX - pxN) * dx + (offsetY - pyN) * dy) / len2))
								: 0;
							d = Math.hypot(offsetX - (pxN + t * dx),
									offsetY - (pyN + t * dy));
						}

						if (d < 7) {
							allClosePointIndexes.push(p.index)
						}
					}
				}
			}

			// Overlay readout rows at the hovered time (widget-side models).
			var hover_ts = data.timePeriod.from_ts + (offsetX - data.dimX) * data.spp;
			var ov_widget = graph.data('widget');
			ov_rows = (ov_widget && typeof ov_widget._overlayHintRows === 'function')
				? ov_widget._overlayHintRows(hover_ts)
				: [];

			// Same matched point set as the previous move (same data column,
			// same exact-point state) means identical rows: only the header
			// time, the row-highlight classes, the overlay readout values and
			// the box position depend on the exact cursor pixel. Patch those
			// in place and skip the row rebuild - at high series counts the
			// rebuild is the dominant per-move cost.
			if (data.isHintBoxFrozen === false) {
				hint_sig = points.map(function(p) {
					return p.index + ':' + p.x + ':' + (p.v === null ? 'n' : p.v);
				}).join('|') + '#' + (xy_point === false ? -1 : xy_point.index)
					+ '#ov:' + ov_rows.map(function(r) { return r.key; }).join(',');

				var prev_rows = graph.data('hint_rows');

				if (hbox !== null && prev_rows && hint_sig === graph.data('hint_sig')
						&& hbox[0].querySelector('.svg-graph-hintbox .header') !== null) {
					var hdr = hbox[0].querySelector('.svg-graph-hintbox .header');
					var time = new CDate((data.timePeriod.from_ts + (offsetX - data.dimX) * data.spp) * 1000);

					hdr.innerHTML = time.format(PHP_ZBX_FULL_DATE_TIME);

					// Overlay values track the cursor time continuously.
					var ov_texts = hbox[0].querySelectorAll('.rme-hintbox-overlay-text');
					for (var oi = 0; oi < ov_texts.length && oi < ov_rows.length; oi++) {
						ov_texts[oi].textContent = ov_rows[oi].text;
					}

					var lis = hbox[0].querySelectorAll('.svg-graph-hintbox li');
					for (var ri = 0; ri < lis.length && ri < prev_rows.length; ri++) {
						var row_on = (closestPoint !== null && closestPoint.index === prev_rows[ri])
							|| allClosePointIndexes.indexOf(prev_rows[ri]) !== -1;
						lis[ri].classList.toggle('svg-graph-hintbox-row-highlight', row_on);
					}

					graph[0].hintBoxItem = hbox;
					delete graph[0].event_x;
					delete graph[0].event_y;
					hintBox.positionElement(e, graph[0], graph[0].hintBoxItem);
					return;
				}
			}

			let maxDecimals = 0;
			points.forEach(num => {
				if (num.v !== null && (xy_point === false || xy_point === num)) {
					let decimals = (num.v.toString().split(' ')[0].split('.')[1] || '').length;
					maxDecimals = Math.max(maxDecimals, decimals);
				}
			});
			if (maxDecimals > 3) {
				maxDecimals = 3;
			}

			points.forEach(function(point) {
				var point_highlight = point.hl;

				if (point.v !== null && (xy_point === false || xy_point === point)) {
					point_highlight.setAttribute('cx', point.x);
					point_highlight.setAttribute('cy', point.y);

					if (point.p > 0) {
						point_highlight.setAttribute('cx', parseInt(point.x) + parseInt(point.p));
					}

					if (show_hint) {
						var innerSpan = jQuery('<span>')
							.css('background-color', point.g.getAttribute('data-color'))
							.addClass('svg-graph-hintbox-item-color')

						// width:auto overrides stock '.svg-graph-hintbox li
						// {width: fit-content}' (added upstream in 7.4.15 /
						// 8.0) so every row stretches to the <ul> width;
						// margin-left:auto on the value span then right-
						// aligns against a common edge and the leftContainer
						// 40px right-margin becomes the MINIMUM gap, not the
						// only gap.
						var li = jQuery('<li>').css('display', 'flex').css('align-items', 'center').css('width', 'auto')

						if (closestPoint && closestPoint.index === point.index ||
							allClosePointIndexes.find(c => c === point.index) > -1) {
							li.addClass('svg-graph-hintbox-row-highlight')
						}

						// Row identity for the pinned-hintbox selection wiring
						// (_onPinnedHintboxOpen); class and itemid attrs match
						// the 8.0 core row contract, data-metric is the
						// module's selection key, data-index the dataset index
						// (tie-breaker for clones sharing name and itemid).
						li.addClass('has-broadcast-data')
							.attr('data-metric', point.g.getAttribute('data-metric') || '')
							.attr('data-itemid', point.g.getAttribute('data-itemid') || '')
							.attr('data-itemids', point.g.getAttribute('data-itemids') || '')
							.attr('data-index', point.g.getAttribute('data-index') || '');

						var part1text = point.g.getAttribute('data-metric') + ': ';
						var part2text = point.v;

						var part2parts = point.v.split(' ');
						if (part2parts.length <= 2 && !DateUnits.includes(point.g.dataset.units)) {
							var num = parseFloat(part2parts[0]).toFixed(maxDecimals);
							var units = part2parts[1];
							var part2text = num;
							if (units !== undefined) {
								part2text = part2text + ' ' + units;
							}
						}
						var leftContainer = jQuery('<span>').css('display', 'flex').css('align-items', 'center').css('margin-right', '40px');

						// Text node, never a string: jQuery .append(string) HTML-parses,
						// so markup in an item name would execute (stored XSS).
						leftContainer.append(innerSpan).append(document.createTextNode(part1text));

						var part2span = jQuery('<span>').text(part2text).css('margin-left', 'auto');

						li.append(leftContainer).append(part2span).appendTo(html);
						if (hint_rows === null) {
							hint_rows = [];
						}
						hint_rows.push(point.index);
					}
				}
				else {
					point_highlight.setAttribute('cx', -10);
					point_highlight.setAttribute('cy', -10);
				}
			});

			if (show_hint) {
				const time = new CDate((data.timePeriod.from_ts + (offsetX - data.dimX) * data.spp) * 1000);

				html = jQuery('<div>')
					.addClass('svg-graph-hintbox rme-svg-hintbox')
					.append(
						jQuery('<div>')
							.addClass('header')
							.html(time.format(PHP_ZBX_FULL_DATE_TIME))
					)
					.append(html);

				// Overlay readout: one row per drawn overlay, swatch = series
				// color in the overlay's dash pattern.
				if (ov_rows !== null && ov_rows.length > 0) {
					var foot = jQuery('<div>').addClass('rme-hintbox-overlays');

					for (const r of ov_rows) {
						var ov_row = jQuery('<div>').addClass('rme-hintbox-overlay-row');

						if (r.dash !== null) {
							var sw = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
							sw.setAttribute('class', 'rme-hintbox-overlay-swatch');
							sw.setAttribute('width', '22');
							sw.setAttribute('height', '6');
							sw.setAttribute('aria-hidden', 'true');
							var ln = document.createElementNS('http://www.w3.org/2000/svg', 'line');
							ln.setAttribute('x1', '1');
							ln.setAttribute('y1', '3');
							ln.setAttribute('x2', '21');
							ln.setAttribute('y2', '3');
							ln.setAttribute('stroke', r.color);
							ln.setAttribute('stroke-width', '2');
							ln.setAttribute('stroke-dasharray', OVERLAY_DASH[r.dash] || '');
							sw.appendChild(ln);
							ov_row.append(sw);
						}

						ov_row.append(jQuery('<span>').addClass('rme-hintbox-overlay-text').text(r.text));
						foot.append(ov_row);
					}

					html.append(foot);
				}
			}
		}
		else {
			hideHelper(graph);
		}

		if (html !== null) {
			if (hbox === null) {
				hbox = hintBox.createBox(e, graph[0], html[0], '', false, false, '.wrapper', false);

				graph
					.off('mouseup', makeHintboxStatic)
					.on('mouseup', {graph: graph}, makeHintboxStatic);
				graph.data('hintbox', hbox);
			}
			else {
				hbox.find('.svg-graph-hintbox').replaceWith(html);
			}

			graph.data('hint_sig', hint_sig);
			graph.data('hint_rows', hint_rows);
			graph[0].hintBoxItem = hbox;
			// 7.4.9 compat: that host's positionElement caches the first
			// e.clientX/Y on target.event_x/y and reuses it on every call;
			// clear so each mousemove re-reads the current cursor. 7.4.15+
			// uses a local const and these deletes are no-ops.
			delete graph[0].event_x;
			delete graph[0].event_y;
			hintBox.positionElement(e, graph[0], graph[0].hintBoxItem);
		}

		if (html === null && (in_values_area || in_problem_area)) {
			destroyHintbox(graph);
		}
	}

	var methods = {
		init: function(widget) {
			this.each(function() {
				jQuery(widget._svg)
					.data('options', {
						dimX: widget._svg_options.dims.x,
						dimY: widget._svg_options.dims.y,
						dimW: widget._svg_options.dims.w,
						dimH: widget._svg_options.dims.h,
						showProblems: widget._svg_options.show_problems,
						showSimpleTriggers: widget._svg_options.show_simple_triggers,
						hintBoxSortOption: widget._svg_options.hintbox_sort,
						isHintBoxFrozen: false,
						isTriggerHintBoxFrozen: false,
						spp: widget._svg_options.spp || null,
						timePeriod: widget._svg_options.time_period,
						minPeriod: widget._svg_options.min_period,
						boxing: false
					})
					.data('widget', widget)
					.attr('unselectable', 'on')
					.css('user-select', 'none');

				if (widget._svg_options.sbox) {
					dropDocumentListeners(null, jQuery(widget._svg));
				}
			});
		},
		activate: function () {
			const widget = jQuery(this).data('widget');
			const graph = jQuery(widget._svg);
			const data = graph.data('options');

			graph
				.on('mousemove', (e) => {
					showSimpleTriggerHintbox(e, graph);
					showHintbox(e, graph);
				})
				.on('mouseleave', function() {
					destroyHintbox(graph);
					hideHelper(graph);
				})
				.on('selectstart', false);

			if (widget._svg_options.sbox) {
				graph
					.on('dblclick', function() {
						hintBox.hideHint(graph[0], true);

						const widget = graph.data('widget');

						updateTimeSelector(widget, {
							method: 'zoomout',
							from: data.timePeriod.from,
							to: data.timePeriod.to,
						})
							.then((time_period) => {
								if (time_period === null) {
									return;
								}

								// _forceUpdate(), not _startUpdating() - same freshness-guard
								// swallow as the sbox path above: the origin panel must
								// refresh itself on double-click zoom-out too.
								widget._forceUpdate();
								widget.feedback({time_period});
								widget.broadcast({
									[CWidgetsData.DATA_TYPE_TIME_PERIOD]: time_period
								});
							});

						return false;
					})
					.on('mousedown', {graph}, startSBoxDrag);
			}
		},
		deactivate: function (e) {
			const widget = jQuery(this).data('widget');
			const graph = jQuery(widget._svg);

			destroySBox(e, graph);
			graph.off('mousemove mouseleave dblclick mousedown selectstart');
		}
	};

	function showSimpleTriggerHintbox(e, graph) {
		graph = graph || e.data.graph;
		const data = graph.data('options');
		let hbox = graph.data('hintbox') || null;
		graph.data('simpleTriggersHintbox', false);
		let html = null;

		if (!data.showSimpleTriggers || data.isHintBoxFrozen === true) {
			return;
		}

		if (data.boxing === true) {
			hideHelper(graph);
			return;
		}

		const triggers = findTriggers(graph[0], e.offsetY);
		if (data.isTriggerHintBoxFrozen === false && triggers) {
			hideHelper(graph);

			if (triggers.length > 0) {
				const hint_body = jQuery('<ul></ul>');

				const trigger_areas = triggers.filter((val) => {
					if (val.begin_position > e.offsetX) {
						return false;
					}
					if (e.offsetX > val.end_position) {
						return false;
					}

					return true;
				});

				if (!trigger_areas.length) {
					return;
				}

				// Rows and hover marks all come from the
				// x-filtered set - a trigger line the cursor is not over must
				// not be listed. Text node, never a string: jQuery
				// .append(string) HTML-parses, so markup in a trigger
				// description would execute (stored XSS).
				trigger_areas.forEach((val, i) => {
					hint_body.append(
						jQuery('<li>')
							.append(
								jQuery('<span>')
									.css('background-color', val.color)
									.addClass('svg-graph-hintbox-trigger-color')
							)
							.append(document.createTextNode(`${val.trigger} [${val.constant}]`))
					)

					val.elem.classList.toggle('svg-graph-simple-trigger-hover', true)
				});

				html = jQuery('<div>')
					.addClass('svg-graph-hintbox rme-svg-hintbox')
					.append(hint_body)

				graph.data('simpleTriggersHintbox', true);
			}
		}

		if (html !== null) {
			if (hbox === null) {
				hbox = hintBox.createBox(e, graph[0], html[0], '', false, false, '.wrapper', false);

				graph
					.off('mouseup', makeHintboxStatic)
					.on('mouseup', {graph: graph}, makeHintboxStatic);

				graph.data('hintbox', hbox);
			}
			else {
				hbox.find('.svg-graph-hintbox').replaceWith(html);
			}

			graph[0].hintBoxItem = hbox;
			// 7.4.9 compat: that host's positionElement caches the first
			// e.clientX/Y on target.event_x/y and reuses it on every call;
			// clear so each mousemove re-reads the current cursor. 7.4.15+
			// uses a local const and these deletes are no-ops.
			delete graph[0].event_x;
			delete graph[0].event_y;
			hintBox.positionElement(e, graph[0], graph[0].hintBoxItem);
		}
		else {
			destroyHintbox(graph);
		}
	}

	function findTriggers(graph, y) {
		const triggers = [];
		const nodes = graph.querySelectorAll('.svg-graph-simple-trigger line');

		[...graph.querySelectorAll('.svg-graph-simple-trigger.svg-graph-simple-trigger-hover')].map(
			(elem) => elem.classList.toggle('svg-graph-simple-trigger-hover', false)
		);

		for (var i = 0, l = nodes.length; l > i; i++) {
			const trigger_y = parseInt(nodes[i].getAttribute('y1'));

			if (y < trigger_y + 10 && y > trigger_y - 10) {
				triggers.push({
					begin_position: parseInt(nodes[i].getAttribute('x1')),
					end_position: parseInt(nodes[i].getAttribute('x2')),
					color: nodes[i].parentElement.getAttribute('severity-color'),
					constant: nodes[i].parentElement.getAttribute('constant'),
					trigger: nodes[i].parentElement.getAttribute('description'),
					elem: nodes[i].parentElement
				});
			}
		}

		return triggers;
	}

	jQuery.fn.svggraphrme = function(method) {
		if (methods[method]) {
			return methods[method].apply(this, Array.prototype.slice.call(arguments, 1));
		}

		return methods.init.apply(this, arguments);
	};
})(jQuery);
