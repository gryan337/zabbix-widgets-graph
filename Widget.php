<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph;

use Zabbix\Core\CWidget;

// Non-stock display constants used by this module (checkbox 0/1). Values are
// not persisted; the fallback exists so the module runs on stock Zabbix.
foreach ([
	'SVG_GRAPH_SUPPRESS_ZEROS_FALSE' => 0,
	'SVG_GRAPH_SUPPRESS_ZEROS_TRUE' => 1,
	// 8.0 defines.inc.php:1427; absent on 7.4 cores.
	'SVG_GRAPH_AXIS_UNSIGNED_ON' => 1,
	// 8.0 defines.inc.php:1388-1390; absent on 7.4 cores.
	'SVG_GRAPH_LABELS_IN_HOSTNAMES_AUTO' => 0,
	'SVG_GRAPH_LABELS_IN_HOSTNAMES_SHOW' => 1,
	'SVG_GRAPH_LABELS_IN_HOSTNAMES_HIDE' => 2
] as $c => $v) {
	defined($c) || define($c, $v);
}

class Widget extends CWidget {

	// Fill-gradient display options (module-owned, persisted in widget_field -
	// values must not change across releases; no global defines, so the module
	// stays stock-install clean). Donor model: trafficmatrix gradient/
	// gradient_intensity; the direction select is graph-specific vocabulary.
	public const GRADIENT_NONE = 0;
	public const GRADIENT_ON = 1;

	public const GRADIENT_DIR_TOP_BOTTOM = 0;
	public const GRADIENT_DIR_BOTTOM_TOP = 1;

	// Thresholds (THRESHOLDS-DESIGN.md §2; module-owned, persisted in
	// widget_field - wire values must not change across releases). A step's
	// value is the LOWER BOUND of its color zone (Grafana convention).
	public const TH_SOURCE_CUSTOM = 0;
	public const TH_SOURCE_SCHEME = 1;

	public const TH_MODE_ABSOLUTE = 0;
	public const TH_MODE_PERCENTAGE = 1;

	public const TH_FILL_NONE = 0;
	public const TH_FILL_BANDED = 1;

	// D3 color schemes. Byte-identical copy of the RME histogram list
	// (zabbix-widgets-histogram Widget.php SCHEME_*): ids are indexes into the
	// client-side SCHEMES name array - the two lists must stay in step.
	public const SCHEME_TURBO = 0;
	public const SCHEME_VIRIDIS = 1;
	public const SCHEME_INFERNO = 2;
	public const SCHEME_PLASMA = 3;
	public const SCHEME_CIVIDIS = 4;
	public const SCHEME_WARM = 5;
	public const SCHEME_COOL = 6;
	public const SCHEME_RDBU = 7;
	public const SCHEME_RDYLGN = 8;
	public const SCHEME_SPECTRAL = 9;
	public const SCHEME_PUOR = 10;

	public function getDefaultName(): string {
		return _('RME Graph');
	}

	/**
	 * JS t() dictionary. Zabbix's locale shim console-warns on every miss, so publish every literal the client
	 * passes to t() even where the English key IS the English value. Keep this list in step with assets/js/*.
	 */
	public function getTranslationStrings(): array {
		return [
			'class.widget.js' => [
				'Graph visualization' => _('Graph visualization'),
				'Actions' => _('Actions'),
				'Download image' => _('Download image'),
				'Download CSV' => _('Download CSV'),
				'Download JSON' => _('Download JSON'),
				'View data' => _('View data'),
				'Table' => _('Table'),
				'JSON' => _('JSON'),
				'Metric' => _('Metric'),
				'All metrics' => _('All metrics'),
				'Units' => _('Units'),
				'Clock' => _('Clock'),
				'Time (UTC)' => _('Time (UTC)'),
				'Value' => _('Value'),
				'min' => _('min'),
				'max' => _('max'),
				'Copy JSON' => _('Copy JSON'),
				'Close' => _('Close'),
				'Copied to clipboard' => _('Copied to clipboard'),
				'%1$s rows' => _('%1$s rows'),
				// Core builds the widget Actions context menu (refresh-rate
				// submenu) with these literals; publish them so the locale
				// shim stays silent when the menu opens on this widget.
				'Graph legend' => _('Graph legend'),
				'Graph display options' => _('Graph display options'),
				'Never' => _('Never'),
				'View' => _('View'),
				'Default view' => _('Default view'),
				'Shows the original metrics as they were configured in the widget'
					=> _('Shows the original metrics as they were configured in the widget'),
				'Aggregate sum' => _('Aggregate sum'),
				'Sums all the metrics' => _('Sums all the metrics'),
				'Aggregate avg' => _('Aggregate avg'),
				'Averages all metrics' => _('Averages all metrics'),
				'Aggregate min' => _('Aggregate min'),
				'Displays the minimum of all metrics' => _('Displays the minimum of all metrics'),
				'Aggregate max' => _('Aggregate max'),
				'Displays the maximum of all metrics' => _('Displays the maximum of all metrics'),
				'Each metric' => _('Each metric'),
				'Displays each metric individually, showing the host and metric name'
					=> _('Displays each metric individually, showing the host and metric name'),
				'Interval' => _('Interval'),
				'Interval applies to aggregate views' => _('Interval applies to aggregate views'),
				'Switch between the configured metrics and runtime aggregations of them (sum, avg, min, max, or each metric separately).'
					=> _('Switch between the configured metrics and runtime aggregations of them (sum, avg, min, max, or each metric separately).'),
				'Bucket size for the runtime aggregation. Auto picks a size from the displayed time range.'
					=> _('Bucket size for the runtime aggregation. Auto picks a size from the displayed time range.'),
				'Overlay dashed ghost lines showing the same series from an earlier period. Disabled when more than %1$s series are visible.'
					=> _('Overlay dashed ghost lines showing the same series from an earlier period. Disabled when more than %1$s series are visible.'),
				'Narrow the Y axis to the typical range so spikes do not flatten the graph (IQR or percentile fences).'
					=> _('Narrow the Y axis to the typical range so spikes do not flatten the graph (IQR or percentile fences).'),
				'Compare' => _('Compare'),
				'Previous period' => _('Previous period'),
				'Shift equals the displayed window length' => _('Shift equals the displayed window length'),
				'1 day' => _('1 day'),
				'1 week' => _('1 week'),
				'Custom offset' => _('Custom offset'),
				'e.g. 12h, 1d, 2w' => _('e.g. 12h, 1d, 2w'),
				'Compare supports up to %1$s visible series' => _('Compare supports up to %1$s visible series'),
				'(previous)' => _('(previous)'),
				'Reference line' => _('Reference line'),
				'Value…' => _('Value…'),
				'Custom value' => _('Custom value'),
				'Reference line value' => _('Reference line value'),
				'Overlays' => _('Overlays'),
				'Overlays support up to %1$s visible series' => _('Overlays support up to %1$s visible series'),
				'Trend line' => _('Trend line'),
				'Anomaly band' => _('Anomaly band'),
				'Trend + band' => _('Trend + band'),
				'Least-squares fit per series' => _('Least-squares fit per series'),
				'Rolling mean ± 2σ per series' => _('Rolling mean ± 2σ per series'),
				'Auto' => _('Auto'),
				'Bucket size chosen from the displayed time range'
					=> _('Bucket size chosen from the displayed time range'),
				'Other…' => _('Other…'),
				'Custom interval' => _('Custom interval'),
				'e.g. 90s, 15m, 2h' => _('e.g. 90s, 15m, 2h'),
				'Apply' => _('Apply'),
				'Cancel' => _('Cancel'),
				'Reset' => _('Reset'),
				'Field error - expand this section to fix it' => _('Field error - expand this section to fix it'),
				'Back to the configured defaults (Apply commits)'
					=> _('Back to the configured defaults (Apply commits)'),
				'Outlier clipping' => _('Outlier clipping'),
				'Off' => _('Off'),
				'Show the full data range' => _('Show the full data range'),
				'Mild' => _('Mild'),
				'IQR fences (Q1 – 1.5·IQR … Q3 + 1.5·IQR)' => _('IQR fences (Q1 – 1.5·IQR … Q3 + 1.5·IQR)'),
				'Aggressive' => _('Aggressive'),
				'5th–95th percentile' => _('5th–95th percentile'),
				'Draw options' => _('Draw options'),
				'Draw type' => _('Draw type'),
				'Override how every data set is drawn (line, points, staircase, or bar) and the area fill strength under lines and staircases (0 = none, 10 = solid).'
					=> _('Override how every data set is drawn (line, points, staircase, or bar) and the area fill strength under lines and staircases (0 = none, 10 = solid).'),
				'Default' => _('Default'),
				'Draw types as configured per data set' => _('Draw types as configured per data set'),
				'Line' => _('Line'),
				'Points' => _('Points'),
				'Staircase' => _('Staircase'),
				'Bar' => _('Bar'),
				'Multiplier' => _('Multiplier'),
				'Multiply every drawn value by a fixed factor (e.g. 8 for bytes to bits). Applies to all data sets.'
					=> _('Multiply every drawn value by a fixed factor (e.g. 8 for bytes to bits). Applies to all data sets.'),
				'Multipliers as configured per data set' => _('Multipliers as configured per data set'),
				'Custom multiplier' => _('Custom multiplier'),
				'e.g. 8, 0.001' => _('e.g. 8, 0.001'),
				'Fill' => _('Fill'),
				'Fill as configured per data set' => _('Fill as configured per data set'),
				'Fill strength 0 - 10' => _('Fill strength 0 - 10'),
				'Custom fill' => _('Custom fill'),
				'Custom…' => _('Custom…'),
				'Left axis is not shown (hidden in Axes or has no data sets)'
					=> _('Left axis is not shown (hidden in Axes or has no data sets)'),
				'Right axis is not shown (hidden in Axes or has no data sets)'
					=> _('Right axis is not shown (hidden in Axes or has no data sets)'),
				'Axes' => _('Axes'),
				'Override the Y axis scale and fixed min/max bounds, per side. Bounds shape the server-computed domain; outlier clipping narrows it afterwards. Logarithmic needs positive values to show.'
					=> _('Override the Y axis scale and fixed min/max bounds, per side. Bounds shape the server-computed domain; outlier clipping narrows it afterwards. Logarithmic needs positive values to show.'),
				'Scale as configured in Axes' => _('Scale as configured in Axes'),
				'Linear' => _('Linear'),
				'Logarithmic' => _('Logarithmic'),
				'Left scale' => _('Left scale'),
				'Left min' => _('Left min'),
				'Left max' => _('Left max'),
				'Right scale' => _('Right scale'),
				'Right min' => _('Right min'),
				'Right max' => _('Right max'),
				'Left axis' => _('Left axis'),
				'Right axis' => _('Right axis'),
				'Scale' => _('Scale'),
				'Min' => _('Min'),
				'Max' => _('Max'),
				'Left axis min value' => _('Left axis min value'),
				'Left axis max value' => _('Left axis max value'),
				'Right axis min value' => _('Right axis min value'),
				'Right axis max value' => _('Right axis max value'),
				'Calculated, or as configured in Axes' => _('Calculated, or as configured in Axes'),
				'Fixed minimum' => _('Fixed minimum'),
				'Fixed maximum' => _('Fixed maximum'),
				'%1$s items not loaded' => _('%1$s items not loaded'),
				'%1$s more - refine the filter' => _('%1$s more - refine the filter'),
				'%1$s more overlays' => _('%1$s more overlays'),
				'%1$s more series' => _('%1$s more series'),
				'%1$s series' => _('%1$s series'),
				'Analytic overlays computed from the drawn points: a least-squares trend line and a rolling mean ± 2σ band, each series through its own axis. Limited to %1$s visible series - hide or isolate series via the legend to enable.'
					=> _('Analytic overlays computed from the drawn points: a least-squares trend line and a rolling mean ± 2σ band, each series through its own axis. Limited to %1$s visible series - hide or isolate series via the legend to enable.'),
				'Config' => _('Config'),
				'Configuration' => _('Configuration'),
				'Copy image failed: clipboard permission denied' => _('Copy image failed: clipboard permission denied'),
				'Copy image is not available in this browser' => _('Copy image is not available in this browser'),
				'Copy image to clipboard' => _('Copy image to clipboard'),
				'Data cursor cleared' => _('Data cursor cleared'),
				'Draw a dashed horizontal marker at a fixed left-axis value. Suffixes are accepted (K/M/G/T, 1024-based, and s/m/h/d/w). Hidden when the value falls outside the axis range.' => _('Draw a dashed horizontal marker at a fixed left-axis value. Suffixes are accepted (K/M/G/T, 1024-based, and s/m/h/d/w). Hidden when the value falls outside the axis range.'),
				'Filter items' => _('Filter items'),
				'Filter items (host, name, key)' => _('Filter items (host, name, key)'),
				'Forecast' => _('Forecast'),
				'Graph. Arrow keys step the data cursor, Home and End jump to the edges, Escape clears.' => _('Graph. Arrow keys step the data cursor, Home and End jump to the edges, Escape clears.'),
				'History' => _('History'),
				'Image copied to clipboard' => _('Image copied to clipboard'),
				'Infinity' => _('Infinity'),
				'Least-squares fit up to 75% of the window or the last sample, whichever is earlier; dashed prediction with a ±2σ cone from there to the window end' => _('Least-squares fit up to 75% of the window or the last sample, whichever is earlier; dashed prediction with a ±2σ cone from there to the window end'),
				'Move data set to left axis' => _('Move data set to left axis'),
				'Move data set to right axis' => _('Move data set to right axis'),
				'No data at cursor' => _('No data at cursor'),
				'Open item history' => _('Open item history'),
				'Percentile band' => _('Percentile band'),
				'Range statistics' => _('Range statistics'),
				'Restore data set axis' => _('Restore data set axis'),
				'Rolling band' => _('Rolling band'),
				'Series actions' => _('Series actions'),
				'Trend' => _('Trend'),
				'Typical range' => _('Typical range'),
				'avg' => _('avg'),
				'day' => _('day'),
				'e.g. 0, 1K, 5m' => _('e.g. 0, 1K, 5m'),
				'e.g. 100, 2G, 1h' => _('e.g. 100, 2G, 1h'),
				'e.g. 95, 100G' => _('e.g. 95, 100G'),
				'falling' => _('falling'),
				'flat' => _('flat'),
				'integral' => _('integral'),
				'likely range' => _('likely range'),
				'no samples in range' => _('no samples in range'),
				'p10–p90 of the window per series' => _('p10–p90 of the window per series'),
				'p95' => _('p95'),
				'rising' => _('rising'),
				'slope/d' => _('slope/d'),
				'sorted ascending' => _('sorted ascending'),
				'sorted descending' => _('sorted descending'),
			],
			'class.csvggraph-rme.js' => [
				'S_MINUTE_SHORT' => _x('m', 'minute short'),
				'Unexpected server error.' => _('Unexpected server error.'),
				'Copied' => _('Copied'),
				'Copy values' => _('Copy values'),
			]
		];
	}
}

