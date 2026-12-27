<?php declare(strict_types = 0);


/**
 * Graph widget form view.
 *
 * @var CView $this
 * @var array $data
 */

use Modules\RMESvgGraph\Includes\{
	CWidgetFieldDataSet,
	CWidgetFieldDataSetView,
	CWidgetFieldLegendStats,
	CWidgetFieldLegendStatsView,
	CWidgetFieldOverrideView,
	WidgetForm
};

$form = new CWidgetFormView($data);

$form_tabs = (new CTabView())
	->addTab('data_set', _('Data set'), getDatasetTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_DATASET
	)
	->addTab('displaying_options', _('Displaying options'), getDisplayOptionsTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_DISPLAY_OPTIONS
	)
	->addTab('time_period', _('Time period'), getTimePeriodTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_TIME_PERIOD
	)
	->addTab('axes', _('Axes'), getAxesTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_AXES
	)
	->addTab('legend_tab', _('Legend'), getLegendTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_LEGEND
	)
	->addTab('problems', _('Problems'), getProblemsTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_PROBLEMS
	)
	->addTab('overrides', _('Overrides'), getOverridesTab($form, $data['fields']),
		TAB_INDICATOR_GRAPH_OVERRIDES
	)
	->addClass('graph-widget-config-tabs')
	->setSelected(0);

$form
	->addItem($form_tabs)
	->addJavaScript($form_tabs->makeJavascript())
	->includeJsFile('widget.edit.js.php')
	->initFormJs('widget_form.init('.json_encode([
		'form_tabs_id' => $form_tabs->getId(),
		'color_palette' => CWidgetFieldDataSet::DEFAULT_COLOR_PALETTE,
		'templateid' => $data['templateid']
	], JSON_THROW_ON_ERROR).');')
	->show();

function getDatasetTab(CWidgetFormView $form, array $fields): array {
	$dataset = $form->registerField(new CWidgetFieldDataSetView($fields['ds']));

	return [
		(new CDiv($dataset->getView()))->addClass(ZBX_STYLE_LIST_VERTICAL_ACCORDION),
		(new CDiv($dataset->getFooterView()))->addClass(ZBX_STYLE_LIST_ACCORDION_FOOT)
	];
}

function getDisplayOptionsTab(CWidgetFormView $form, array $fields): array {
	$source = $form->registerField(new CWidgetFieldRadioButtonListView($fields['source']));
	$hintbox_sort = $form->registerField(
		(new CWidgetFieldRadioButtonListView($fields['hintbox_sort']))
			->setFieldHint(
				makeHelpIcon([
					_('Specify how to sort the values in the tooltip hintbox on graph hover'), BR(),
					_(' - Name: sorts ascendingly, by name'), BR(),
					_(' - Value: sorts the numeric values ascendingly or descendingly')
				])
			)
	);
	$simple_triggers = $form->registerField(new CWidgetFieldCheckBoxView($fields['simple_triggers']));
	$simple_triggers_limit = $form->registerField(
		new CWidgetFieldIntegerBoxView($fields['simple_triggers_limit'])
	);

	// Runtime display defaults: the board opens as if these were picked in the
	// runtime Graph display panel (blank interval = Auto, blank compare = Off;
	// compare also accepts "prev" = displayed window length).
	$rt_default_view = $form->registerField(
		(new CWidgetFieldSelectView($fields['rt_default_view']))
			->setFieldHint(
				makeHelpIcon([
					_('The graph opens as if this view was picked in its runtime "Graph display options" panel (the icon in the widget header).'), BR(),
					_('"Default view" shows the data sets as configured; the aggregate views combine them at runtime.')
				])
			)
	);
	$rt_default_interval = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['rt_default_interval']))
			->setPlaceholder(_('auto'))
			->setFieldHint(
				makeHelpIcon([
					_('Initial bucket size for the runtime aggregate views (e.g. 90s, 15m, 2h).'), BR(),
					_('Blank = Auto: a size is picked from the displayed time range. Ignored while the view is "Default view".')
				])
			)
	);
	$rt_default_compare = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['rt_default_compare']))
			->setPlaceholder(_('off'))
			->setFieldHint(
				makeHelpIcon([
					_('The graph opens with dashed "previous period" ghost lines shifted back by this offset (e.g. 12h, 1d, 2w).'), BR(),
					_('"prev" = the displayed window length. Blank = off.')
				])
			)
	);
	$rt_default_clip = $form->registerField(
		(new CWidgetFieldSelectView($fields['rt_default_clip']))
			->setFieldHint(
				makeHelpIcon([
					_('The graph opens with this runtime outlier clipping: the Y axis is narrowed to the typical range so spikes do not flatten the graph.'), BR(),
					_('Mild = IQR fences; Aggressive = 5th-95th percentile.')
				])
			)
	);
	$persist_runtime = $form->registerField(
		(new CWidgetFieldCheckBoxView($fields['persist_runtime']))
			->setFieldHint(
				makeHelpIcon([
					_('Each user\'s runtime display choices (view, axes, compare, clipping, ...) are saved for this widget and restored on their next visit.'), BR(),
					_('Saved choices outrank the defaults above. Off = runtime choices last for the browser session only.')
				])
			)
	);
	$working_time = $form->registerField(new CWidgetFieldCheckBoxView($fields['working_time']));

	// Absent on template dashboards (hostnames are meaningless there).
	$show_hostnames = array_key_exists('show_hostnames', $fields)
		? $form->registerField(
			(new CWidgetFieldRadioButtonListView($fields['show_hostnames']))
				->setFieldHint(
					makeHelpIcon(_('Applies to default metric labels only. A Data set label always overrides it (macros supported), with or without host names.'))
				)
		)
		: null;

	$percentile_left = $form->registerField(new CWidgetFieldCheckBoxView($fields['percentile_left']));
	$percentile_left_value = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['percentile_left_value']))
			->setPlaceholder(_('value'))
			->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
	);
	$percentile_right = $form->registerField(new CWidgetFieldCheckBoxView($fields['percentile_right']));
	$percentile_right_value = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['percentile_right_value']))
			->setPlaceholder(_('value'))
			->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
	);
	$suppress_zero_values = $form->registerField(
		(new CWidgetFieldCheckBoxView($fields['suppress_zero_values']))
			->setFieldHint(
				makeHelpIcon([
					_('Hide metrics where all the values are 0 for the selected time range')
				])
			)
	);
	$gradient = $form->registerField(new CWidgetFieldRadioButtonListView($fields['gradient']));
	$gradient_intensity = $form->registerField(new CWidgetFieldIntegerBoxView($fields['gradient_intensity']));
	$gradient_direction = $form->registerField(new CWidgetFieldSelectView($fields['gradient_direction']));

	// Thresholds (THRESHOLDS-DESIGN.md): step value = lower bound of its color
	// zone, left axis only, client-rendered. In Scheme mode the row colors are
	// retained but ignored.
	$thresholds = $form->registerField(
		(new CWidgetFieldThresholdsView($fields['thresholds']))
			->setFieldHint(
				makeHelpIcon([
					_('Each threshold draws a dashed horizontal line at its value on the left Y axis - or the right Y axis when every data set is assigned to it.'), BR(),
					_('A value is the lower bound of its color zone: the zone reaches up to the next threshold, and the topmost zone reaches the top of the graph.'), BR(),
					_('Banded fill shades the zones; "Color by thresholds" on a data set recolors its lines by these zones.'), BR(),
					_('With color source "Color scheme", row colors are ignored and sampled from the scheme instead.')
				])
			)
	);
	$th_source = $form->registerField(new CWidgetFieldRadioButtonListView($fields['th_source']));
	$th_scheme = $form->registerField(new CWidgetFieldSelectView($fields['th_scheme']));
	$th_scheme_reverse = $form->registerField(new CWidgetFieldCheckBoxView($fields['th_scheme_reverse']));
	$th_mode = $form->registerField(
		(new CWidgetFieldRadioButtonListView($fields['th_mode']))
			->setFieldHint(
				makeHelpIcon([
					_('Absolute: threshold values in the units of the bound Y axis.'), BR(),
					_('Percentage: values 0-100, relative to the current range of the bound Y axis.')
				])
			)
	);
	$th_fill = $form->registerField(new CWidgetFieldRadioButtonListView($fields['th_fill']));
	$th_fill_opacity = $form->registerField(new CWidgetFieldIntegerBoxView($fields['th_fill_opacity']));
	$th_binary = $form->registerField(
		(new CWidgetFieldCheckBoxView($fields['th_binary']))
			->setFieldHint(
				makeHelpIcon([
					_('Parse K/M/G/T suffixes in threshold values as powers of 1024 (for byte axes).'), BR(),
					_('Off: suffixes are decimal (1K = 1000). Absolute mode only.'), BR(),
					_('Applied automatically when the bound Y axis uses static units B or Bps.')
				])
			)
	);

	// Thresholds live in their own full-width collapsible section (core idiom:
	// CFormFieldsetCollapsible, as in tophosts/topitems "Advanced
	// configuration" legend header + built-in chevron, toggle handled by
	// core JS). Expanded automatically when thresholds are configured so saved
	// config is never hidden behind a collapsed chevron.
	$thresholds_fieldset = (new CFormFieldsetCollapsible(_('Thresholds')))
		->setId('rme-thresholds-config')
		->setExpanded(count($fields['thresholds']->getValue()) > 0)
		->addItem(
			(new CDiv())
				->addClass(ZBX_STYLE_GRID_COLUMNS)
				->addClass(ZBX_STYLE_GRID_COLUMNS_2)
				->addItem(
					(new CFormGrid())
						->addItem([
							$thresholds->getLabel(),
							new CFormField($thresholds->getView())
						])
						->addItem([
							$th_source->getLabel(),
							new CFormField($th_source->getView())
						])
						->addItem([
							$th_scheme->getLabel(),
							new CFormField($th_scheme->getView())
						])
						->addItem([
							$th_scheme_reverse->getLabel(),
							new CFormField($th_scheme_reverse->getView())
						])
				)
				->addItem(
					(new CFormGrid())
						->addItem([
							$th_mode->getLabel(),
							new CFormField($th_mode->getView())
						])
						->addItem([
							$th_binary->getLabel(),
							new CFormField($th_binary->getView())
						])
						->addItem([
							$th_fill->getLabel(),
							new CFormField($th_fill->getView())
						])
						->addItem([
							$th_fill_opacity->getLabel(),
							new CFormField($th_fill_opacity->getView())
						])
				)
		);

	$columns = (new CDiv())
		->addClass(ZBX_STYLE_GRID_COLUMNS)
		->addClass(ZBX_STYLE_GRID_COLUMNS_2)
		->addItem(
			(new CFormGrid())
				->addItem([
					$source->getLabel(),
					new CFormField($source->getView())
				])
				->addItem([
					$hintbox_sort->getLabel(),
					new CFormField($hintbox_sort->getView())
				])
				->addItem([
					$simple_triggers->getLabel(),
					new CFormField($simple_triggers->getView())
				])
				->addItem([
					$simple_triggers_limit->getLabel(),
					new CFormField($simple_triggers_limit->getView())
				])
				->addItem([
					$working_time->getLabel(),
					new CFormField($working_time->getView())
				])
				->addItem($show_hostnames !== null
					? [
						$show_hostnames->getLabel(),
						new CFormField($show_hostnames->getView())
					]
					: null
				)
				->addItem([
					$rt_default_view->getLabel(),
					new CFormField($rt_default_view->getView())
				])
				->addItem([
					$rt_default_interval->getLabel(),
					new CFormField($rt_default_interval->getView())
				])
		)
		->addItem(
			(new CFormGrid())
				->addItem([
					$percentile_left->getLabel(),
					new CFormField([
						$percentile_left->getView(),
						$percentile_left_value->getView()
					])
				])
				->addItem([
					$percentile_right->getLabel(),
					new CFormField([
						$percentile_right->getView(),
						$percentile_right_value->getView()
					])
				])
				->addItem([
					$suppress_zero_values->getLabel(),
					new CFormField($suppress_zero_values->getView())
				])
				->addItem([
					$gradient->getLabel(),
					new CFormField($gradient->getView())
				])
				->addItem([
					$gradient_intensity->getLabel(),
					new CFormField($gradient_intensity->getView())
				])
				->addItem([
					$gradient_direction->getLabel(),
					new CFormField($gradient_direction->getView())
				])
				->addItem([
					$rt_default_compare->getLabel(),
					new CFormField($rt_default_compare->getView())
				])
				->addItem([
					$rt_default_clip->getLabel(),
					new CFormField($rt_default_clip->getView()),
					$persist_runtime->getLabel(),
					new CFormField($persist_runtime->getView())
				])
		);

	return [$columns, $thresholds_fieldset];
}

function getTimePeriodTab(CWidgetFormView $form, array $fields): CFormGrid {
	$time_period_field = (new CWidgetFieldTimePeriodView($fields['time_period']))
		->setDateFormat(ZBX_FULL_DATE_TIME)
		->setFromPlaceholder(_('YYYY-MM-DD hh:mm:ss'))
		->setToPlaceholder(_('YYYY-MM-DD hh:mm:ss'));
	$form->registerField($time_period_field);

	$form_grid = new CFormGrid();

	foreach ($time_period_field->getViewCollection() as ['label' => $label, 'view' => $view, 'class' => $class]) {
		$form_grid->addItem([
			$label,
			(new CFormField($view))->addClass($class)
		]);
	}

	return $form_grid;
}

function getAxesTab(CWidgetFormView $form, array $fields): CDiv {
	$lefty = $form->registerField(new CWidgetFieldCheckBoxView($fields['lefty']));
	$lefty_scale = $form->registerField(new CWidgetFieldSelectView($fields['lefty_scale']));
	$lefty_min = $form->registerField(
		(new CWidgetFieldNumericBoxView($fields['lefty_min']))->setPlaceholder(_('calculated'))
	);
	$lefty_max = $form->registerField(
		(new CWidgetFieldNumericBoxView($fields['lefty_max']))->setPlaceholder(_('calculated'))
	);
	$lefty_units = $form->registerField(new CWidgetFieldSelectView($fields['lefty_units']));
	$lefty_static_units = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['lefty_static_units']))
			->setPlaceholder(_('value'))
			->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
	);
	$lefty_unsigned = $form->registerField(new CWidgetFieldCheckBoxView($fields['lefty_unsigned']));
	$righty = $form->registerField(new CWidgetFieldCheckBoxView($fields['righty']));
	$righty_scale = $form->registerField(new CWidgetFieldSelectView($fields['righty_scale']));
	$righty_min = $form->registerField(
		(new CWidgetFieldNumericBoxView($fields['righty_min']))->setPlaceholder(_('calculated'))
	);
	$righty_max = $form->registerField(
		(new CWidgetFieldNumericBoxView($fields['righty_max']))->setPlaceholder(_('calculated'))
	);
	$righty_units = $form->registerField(new CWidgetFieldSelectView($fields['righty_units']));
	$righty_static_units = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['righty_static_units']))
			->setPlaceholder(_('value'))
			->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
	);
	$righty_unsigned = $form->registerField(new CWidgetFieldCheckBoxView($fields['righty_unsigned']));
	$axisx = $form->registerField(new CWidgetFieldCheckBoxView($fields['axisx']));

	return (new CDiv())
		->addClass(ZBX_STYLE_GRID_COLUMNS)
		->addClass(ZBX_STYLE_GRID_COLUMNS_3)
		->addItem(
			(new CFormGrid())
				->addItem([
					$lefty->getLabel(),
					new CFormField($lefty->getView())
				])
				->addItem([
					$lefty_scale->getLabel(),
					new CFormField($lefty_scale->getView())
				])
				->addItem([
					$lefty_min->getLabel(),
					new CFormField($lefty_min->getView())
				])
				->addItem([
					$lefty_max->getLabel(),
					new CFormField($lefty_max->getView())
				])
				->addItem([
					$lefty_units->getLabel(),
					new CFormField([
						$lefty_units->getView()->addClass(ZBX_STYLE_FORM_INPUT_MARGIN),
						$lefty_static_units->getView()
					])
				])
				->addItem([
					$lefty_unsigned->getLabel(),
					new CFormField($lefty_unsigned->getView())
				])
		)
		->addItem(
			(new CFormGrid())
				->addItem([
					$righty->getLabel(),
					new CFormField($righty->getView())
				])
				->addItem([
					$righty_scale->getLabel(),
					new CFormField($righty_scale->getView())
				])
				->addItem([
					$righty_min->getLabel(),
					new CFormField($righty_min->getView())
				])
				->addItem([
					$righty_max->getLabel(),
					new CFormField($righty_max->getView())
				])
				->addItem([
					$righty_units->getLabel(),
					new CFormField([
						$righty_units->getView()->addClass(ZBX_STYLE_FORM_INPUT_MARGIN),
						$righty_static_units->getView()
					])
				])
				->addItem([
					$righty_unsigned->getLabel(),
					new CFormField($righty_unsigned->getView())
				])
		)
		->addItem(
			(new CFormGrid())->addItem([
				$axisx->getLabel(),
				new CFormField($axisx->getView())
			])
		);
}

function getLegendTab(CWidgetFormView $form, array $fields): CDiv {
	$legend = $form->registerField(new CWidgetFieldCheckBoxView($fields['legend']));
	$legend_position = $form->registerField(new CWidgetFieldRadioButtonListView($fields['legend_position']));

	// Legacy min/avg/max checkbox migrates into the ordered column list on
	// edit: seed the list when it is empty and the old flag is set.
	if ($fields['legend_stat_cols']->getValue() === []
			&& $fields['legend_statistic']->getValue() == WidgetForm::LEGEND_STATISTIC_ON) {
		$fields['legend_stat_cols']->setValue([
			CWidgetFieldLegendStats::STAT_MIN,
			CWidgetFieldLegendStats::STAT_AVG,
			CWidgetFieldLegendStats::STAT_MAX
		]);
	}

	$legend_stat_cols = $form->registerField(
		(new CWidgetFieldLegendStatsView($fields['legend_stat_cols']))
			->setFieldHint(
				makeHelpIcon([
					_('Ordered statistic columns for the legend (drag to reorder, up to 8). All values describe the series as drawn.'), BR(),
					_(' - diff: max - min; diff (%): (max - min) / avg × 100.'), BR(),
					_(' - variance / stddev: sample (n-1) spread.'), BR(),
					_(' - sum: sum of the drawn points; total: rate × time integral (per-second rates convert, e.g. bps to bytes; needs an update interval or Rate sample coverage).'), BR(),
					_(' - p10/p25/median/p90/p99: percentiles (nearest rank).'), BR(),
					_(' - time in breach (%): share of the window at or above the WORST absolute threshold (requires Thresholds in Displaying options; shows "-" otherwise).')
				])
			)
	);
	$legend_stat_rate_base = $form->registerField(new CWidgetFieldRadioButtonListView($fields['legend_stat_rate_base']));
	$legend_stat_rate_coverage = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['legend_stat_rate_coverage']))->setPlaceholder(_('item update interval'))
	);
	$legend_aggregation = $form->registerField(new CWidgetFieldCheckBoxView($fields['legend_aggregation']));
	$legend_width_pct = $form->registerField(new CWidgetFieldRangeControlView($fields['legend_width_pct']));
	$legend_lines_mode_field = $form->registerField(new CWidgetFieldRadioButtonListView($fields['legend_lines_mode']));
	$legend_lines = $form->registerField(new CWidgetFieldRangeControlView($fields['legend_lines']));
	$legend_columns = $form->registerField(new CWidgetFieldRangeControlView($fields['legend_columns']));

	return (new CDiv())
		->addClass(ZBX_STYLE_GRID_COLUMNS)
		->addClass(ZBX_STYLE_GRID_COLUMNS_2)
		->addItem(
			(new CFormGrid())
				->addItem([
					$legend->getLabel(),
					new CFormField($legend->getView())
				])
				->addItem([
					$legend_position->getLabel(),
					new CFormField($legend_position->getView())
				])
				->addItem([
					$legend_stat_cols->getLabel(),
					new CFormField($legend_stat_cols->getView())
				])
				->addItem([
					$legend_aggregation->getLabel(),
					new CFormField($legend_aggregation->getView())
				])
				->addItem([
					$legend_stat_rate_base->getLabel(),
					new CFormField($legend_stat_rate_base->getView())
				])
				->addItem([
					$legend_stat_rate_coverage->getLabel(),
					new CFormField($legend_stat_rate_coverage->getView())
				])
		)
		->addItem(
			(new CFormGrid())
				->addItem([
					$legend_width_pct->getLabel(),
					new CFormField($legend_width_pct->getView())
				])
				->addItem([
					$legend_lines_mode_field->getLabel(),
					new CFormField($legend_lines_mode_field->getView())
				])
				->addItem([
					$legend_lines->getLabel(),
					new CFormField($legend_lines->getView())
				])
				->addItem([
					$legend_columns->getLabel(),
					new CFormField($legend_columns->getView())
				])
		);
}

function getProblemsTab(CWidgetFormView $form, array $fields): CFormGrid {
	$show_problems = $form->registerField(new CWidgetFieldCheckBoxView($fields['show_problems']));
	$graph_item_problems = $form->registerField(new CWidgetFieldCheckBoxView($fields['graph_item_problems']));
	$problemhosts = array_key_exists('problemhosts', $fields)
		? $form->registerField(
			(new CWidgetFieldPatternSelectHostView($fields['problemhosts']))->setPlaceholder(_('host patterns'))
		)
		: null;
	$severities = $form->registerField(new CWidgetFieldSeveritiesView($fields['severities']));
	$problem_name = $form->registerField(
		(new CWidgetFieldTextBoxView($fields['problem_name']))->setPlaceholder(_('problem pattern'))
	);
	$evaltype = $form->registerField(new CWidgetFieldRadioButtonListView($fields['evaltype']));
	$tags = $form->registerField(new CWidgetFieldTagsView($fields['tags']));

	return (new CFormGrid())
		->addItem([
			$show_problems->getLabel(),
			new CFormField($show_problems->getView())
		])
		->addItem([
			$graph_item_problems->getLabel(),
			new CFormField($graph_item_problems->getView())
		])
		->addItem($problemhosts !== null
			? [
				$problemhosts->getLabel(),
				new CFormField($problemhosts->getView())
			]
			: null
		)
		->addItem([
			$severities->getLabel(),
			new CFormField($severities->getView())
		])
		->addItem([
			$problem_name->getLabel(),
			new CFormField($problem_name->getView())
		])
		->addItem([
			$evaltype->getLabel(),
			new CFormField($evaltype->getView())
		])
		->addItem(
			new CFormField($tags->getView())
		);
}

function getOverridesTab(CWidgetFormView $form, array $fields): CFormGrid {
	$overrides = $form->registerField(new CWidgetFieldOverrideView($fields['or']));

	return (new CFormGrid())->addItem([
		$overrides->getLabel(),
		new CFormField($overrides->getView())
	]);
}
