<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CButton,
	CButtonIcon,
	CButtonLink,
	CCheckBox,
	CCol,
	CColorPicker,
	CDiv,
	CFormField,
	CFormGrid,
	CHorList,
	CLabel,
	CLink,
	CList,
	CListItem,
	CMultiSelect,
	CPatternSelect,
	CRadioButtonList,
	CRangeControl,
	CRow,
	CScriptTag,
	CSelect,
	CSimpleButton,
	CSpan,
	CTable,
	CTableColumn,
	CTag,
	CTemplateTag,
	CTextArea,
	CTextBox,
	CVar,
	CWidgetFieldMultiSelectGroupView,
	CWidgetFieldMultiSelectItemView,
	CWidgetFieldMultiSelectOverrideHostView,
	CWidgetFieldView,
	CWidgetsData;

use Zabbix\Widgets\CWidgetField;
use Zabbix\Widgets\Fields\CWidgetFieldMultiSelectGroup;
use Zabbix\Widgets\Fields\CWidgetFieldMultiSelectItem;
use Zabbix\Widgets\Fields\CWidgetFieldMultiSelectOverrideHost;

class CWidgetFieldDataSetView extends CWidgetFieldView {

	public function __construct(CWidgetFieldDataSet $field) {
		$this->field = $field;
	}

	public function getView(): CList {
		$view = (new CList())->setId('data_sets');

		$values = $this->field->getValue();

		if (!$values) {
			$values[] = CWidgetFieldDataSet::getDefaults();
		}

		$itemids = [];

		foreach (array_column($values, 'itemids') as $items_spec) {
			foreach ($items_spec as $item_spec) {
				if (!is_array($item_spec)) {
					$itemids[$item_spec] = true;
				}
			}
		}

		$item_names = $itemids
			? CWidgetFieldDataSet::getItemNames(array_keys($itemids), !$this->field->isTemplateDashboard())
			: [];

		$groupids = [];

		foreach (array_column($values, 'groupids') as $ids) {
			if (!is_array($ids) || array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $ids)) {
				continue;
			}

			foreach ($ids as $id) {
				$groupids[$id] = true;
			}
		}

		$groups = $groupids ? CWidgetFieldDataSet::getGroupNames(array_keys($groupids)) : [];

		$group_captions = [];

		foreach ($groups as $gid => $group) {
			$group_captions[$gid] = ['id' => $gid, 'name' => $group['name']];
		}

		foreach ($values as $i => $value) {
			if ($value['dataset_type'] == CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM) {
				$value['item_names'] = $item_names;
			}
			else {
				// Pattern and Formula both carry a broadcast-capable Host
				// groups selector.
				$value['group_captions'] = $group_captions;
			}

			$view->addItem(
				$this->getGraphDataSetLayout($value, $value['dataset_type'], $i == 0, $i)
			);
		}

		return $view;
	}

	public function getFooterView(): CList {
		return (new CList())
			->addClass(ZBX_STYLE_BTN_SPLIT)
			->addItem(
				(new CSimpleButton(_('Add new data set')))
					->setId('dataset-add')
					->addClass(ZBX_STYLE_BTN_ALT)
					->addClass(ZBX_ICON_PLUS_SMALL)
			)
			->addItem(
				(new CSimpleButton())
					->setId('dataset-menu')
					->addClass(ZBX_STYLE_BTN_ALT)
					->addClass(ZBX_ICON_CHEVRON_DOWN_SMALL)
			);
	}

	public function getTemplates(): array {
		$value = ['color' => '#{color}'] + CWidgetFieldDataSet::getDefaults();

		return [
			new CTemplateTag('dataset-pattern-item-tmpl',
				$this->getGraphDataSetLayout($value, CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM, true)
			),
			new CTemplateTag('dataset-single-item-tmpl',
				$this->getGraphDataSetLayout($value, CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM, true)
			),
			new CTemplateTag('dataset-formula-tmpl',
				$this->getGraphDataSetLayout($value, CWidgetFieldDataSet::DATASET_TYPE_FORMULA, true)
			),
			new CTemplateTag('dataset-item-row-tmpl', $this->getItemRowTemplate()),
			new CTemplateTag('dataset-host-tag-row-tmpl',
				$this->getHostTagRow('#{dsNum}', '#{rowNum}',
					['tag' => '', 'operator' => TAG_OPERATOR_LIKE, 'value' => '']
				)
			),
			new CTemplateTag('dataset-item-tag-row-tmpl',
				$this->getItemTagRow('#{dsNum}', '#{rowNum}',
					['tag' => '', 'operator' => TAG_OPERATOR_LIKE, 'value' => '']
				)
			)
		];
	}

	/**
	 * One row of the per-dataset Item tags table. Same shape as
	 * getHostTagRow() with ds[<dsNum>][item_tags][<tagNum>][...] names.
	 */
	private function getItemTagRow($ds_num, $tag_num, array $tag): CRow {
		$field_name = $this->field->getName();
		$prefix = $field_name.'['.$ds_num.'][item_tags]['.$tag_num.']';

		return (new CRow([
			(new CTextBox($prefix.'[tag]', $tag['tag']))
				->setWidth(120)
				->setAttribute('placeholder', _('tag')),
			(new CSelect($prefix.'[operator]'))
				->addOptions(CSelect::createOptionsFromArray([
					TAG_OPERATOR_EXISTS => _('Exists'),
					TAG_OPERATOR_EQUAL => _('Equals'),
					TAG_OPERATOR_LIKE => _('Contains'),
					TAG_OPERATOR_NOT_EXISTS => _('Does not exist'),
					TAG_OPERATOR_NOT_EQUAL => _('Does not equal'),
					TAG_OPERATOR_NOT_LIKE => _('Does not contain')
				]))
				->setValue((int) $tag['operator']),
			(new CTextBox($prefix.'[value]', $tag['value']))
				->setWidth(120)
				->setAttribute('placeholder', _('value')),
			(new CCol(
						(new CButton(null, _('Remove')))
							->addClass(ZBX_STYLE_BTN_LINK)
							->addClass('element-table-remove')
					))->addClass(ZBX_STYLE_NOWRAP)
				]))->addClass('form_row');
	}

	/**
	 * One row of the per-dataset Host tags table. Names are
	 * ds[<dsNum>][host_tags][<tagNum>][tag|operator|value] so the
	 * existing dataset-index renumbering (updateVariableOrder) rewrites
	 * only the outer <dsNum>.
	 *
	 * @param int|string $ds_num
	 * @param int|string $tag_num
	 * @param array      $tag  ['tag'=>, 'operator'=>, 'value'=>]
	 */
	private function getHostTagRow($ds_num, $tag_num, array $tag): CRow {
		$field_name = $this->field->getName();
		$prefix = $field_name.'['.$ds_num.'][host_tags]['.$tag_num.']';

		return (new CRow([
			(new CTextBox($prefix.'[tag]', $tag['tag']))
				->setWidth(120)
				->setAttribute('placeholder', _('tag')),
			(new CSelect($prefix.'[operator]'))
				->addOptions(CSelect::createOptionsFromArray([
					TAG_OPERATOR_EXISTS => _('Exists'),
					TAG_OPERATOR_EQUAL => _('Equals'),
					TAG_OPERATOR_LIKE => _('Contains'),
					TAG_OPERATOR_NOT_EXISTS => _('Does not exist'),
					TAG_OPERATOR_NOT_EQUAL => _('Does not equal'),
					TAG_OPERATOR_NOT_LIKE => _('Does not contain')
				]))
				->setValue((int) $tag['operator']),
			(new CTextBox($prefix.'[value]', $tag['value']))
				->setWidth(120)
				->setAttribute('placeholder', _('value')),
			(new CCol(
				(new CButton(null, _('Remove')))
					->addClass(ZBX_STYLE_BTN_LINK)
					->addClass('element-table-remove')
			))->addClass(ZBX_STYLE_NOWRAP)
		]))->addClass('form_row');
	}

	private function getGraphDataSetLayout(array $value, int $dataset_type, bool $is_opened,
			$row_num = '#{rowNum}'): CListItem {
		$field_name = $this->field->getName();

		$dataset_head = [
			new CDiv(
				(new CButtonIcon(ZBX_ICON_CHEVRON_UP))->addClass(ZBX_STYLE_LIST_ACCORDION_ITEM_TOGGLE)
			),
			new CVar($field_name.'['.$row_num.'][dataset_type]', $dataset_type, '')
		];

		if ($dataset_type == CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM) {
			if ($this->field->isTemplateDashboard()) {
				$host_pattern_field = null;

				$item_pattern_field = (new CPatternSelect([
					'name' => $field_name.'['.$row_num.'][items][]',
					'object_name' => 'items',
					'data' => $value['items'],
					'placeholder' => _('item patterns or item keys using the format of \'key=<item_key>\''),
					'wildcard_allowed' => 1,
					'popup' => [
						'parameters' => [
							'srctbl' => 'items',
							'srcfld1' => 'name',
							'hostid' => $this->field->getTemplateId(),
							'hide_host_filter' => true,
							'numeric' => 1,
							'dstfrm' => $this->form_name,
							'dstfld1' => zbx_formatDomId($field_name.'['.$row_num.'][items][]')
						]
					],
					'add_post_js' => false
				]))->addClass('js-items-multiselect');
			}
			else {
				$groupids_field = (new CWidgetFieldMultiSelectGroup($field_name.'['.$row_num.'][groupids]'))
					->setValue($value['groupids'])
					->setInType(CWidgetsData::DATA_TYPE_HOST_GROUP_IDS)
					->acceptWidget()
					->setValuesCaptions([ZBX_WIDGET_FIELD_TYPE_GROUP => $value['group_captions'] ?? []]);

				$groupids_field_view = (new CWidgetFieldMultiSelectGroupView($groupids_field))
					->setFormName($this->form_name)
					->setWidth(null);

				$groupids_ms = $groupids_field_view
					->getView()
					->addClass('js-groupids-multiselect');

				// CWidgetFieldMultiSelectView builds the CMultiSelect internally with no
				// way to pass 'placeholder', so patch it after the wrapper's init script.
				$groupids_placeholder_js =
					'(function($ms, txt) {'.
						'var d = $ms.data("multiSelect");'.
						'if (d) { d.options.placeholder = txt; }'.
						'$ms.find("input.input").attr("placeholder", txt);'.
					'})(jQuery("#'.$groupids_ms->getId().'"), '.json_encode(_('host groups')).');';

#				$host_pattern_field = (new CPatternSelect([
				$host_pattern_field = (new CRmeHostPatternSelect([
					'name' => $field_name.'['.$row_num.'][hosts][]',
					'object_name' => 'hosts',
					'data' => $value['hosts'],
					'placeholder' => _('host patterns'),
					'wildcard_allowed' => 1,
					'popup' => [
						'parameters' => [
							'srctbl' => 'hosts',
							'srcfld1' => 'host',
							'dstfrm' => $this->form_name,
							'dstfld1' => zbx_formatDomId($field_name.'['.$row_num.'][hosts][]')
						],
						'filter_preselect' => [
							'id' => $groupids_ms->getId(),
							'accept' => CMultiSelect::FILTER_PRESELECT_ACCEPT_ID,
							'submit_as' => 'groupid'
						]
					],
					'autosuggest' => [
						'filter_preselect' => [
							'id' => $groupids_ms->getId(),
							'accept' => CMultiSelect::FILTER_PRESELECT_ACCEPT_ID,
							'submit_as' => 'groupids',
							'multiple' => true
						]
					],
					'add_post_js' => false
				]))->addClass('js-hosts-multiselect');

				$item_pattern_field = (new CPatternSelect([
					'name' => $field_name.'['.$row_num.'][items][]',
					'object_name' => 'items',
					'data' => $value['items'],
					'placeholder' => _('item patterns or item keys using the format of \'key=<item_key>\''),
					'wildcard_allowed' => 1,
					'popup' => [
						'parameters' => [
							'srctbl' => 'items',
							'srcfld1' => 'name',
							'real_hosts' => 1,
							'numeric' => 1,
							'resolve_macros' => 1,
							'dstfrm' => $this->form_name,
							'dstfld1' => zbx_formatDomId($field_name.'['.$row_num.'][items][]')
						],
						'filter_preselect' => [
							'id' => $host_pattern_field->getId(),
							'submit_as' => 'host_pattern',
							'submit_parameters' => [
								'host_pattern_wildcard_allowed' => 1,
								'host_pattern_multiple' => 1
							],
							'multiple' => true
						]
					],
					'autosuggest' => [
						'filter_preselect' => [
							'id' => $host_pattern_field->getId(),
							'submit_as' => 'host_pattern',
							'submit_parameters' => [
								'host_pattern_wildcard_allowed' => 1,
								'host_pattern_multiple' => 1
							],
							'multiple' => true
						]
					],
					'add_post_js' => false
				]))->addClass('js-items-multiselect');
			}

			$dataset_head[] = (new CColorPicker($field_name.'['.$row_num.'][color]',
				$field_name.'['.$row_num.'][color_palette]')
			)
				->setPalette($value['color_palette'] ?? null)
				->setColor($value['color'] ?? null);

			if ($host_pattern_field !== null) {
				$dataset_head[] = (new CDiv([
					(new CDiv([
						$groupids_ms,
						new CScriptTag($groupids_field_view->getJavaScript()),
						new CScriptTag($groupids_placeholder_js)
					]))->addClass('dataset-pattern-groups'),
					new CDiv([$host_pattern_field, new CScriptTag($host_pattern_field->getPostJS())]),
					new CDiv([$item_pattern_field, new CScriptTag($item_pattern_field->getPostJS())])
				]))->addClass('dataset-pattern-selectors');
			}
			else {
				$dataset_head[] = $item_pattern_field;
				$dataset_head[] = new CScriptTag($item_pattern_field->getPostJS());
			}
		}
		elseif ($dataset_type == CWidgetFieldDataSet::DATASET_TYPE_FORMULA) {
			// One line on the graph, so a single explicit color like a
			// pattern dataset (no palette).
			$dataset_head[] = (new CColorPicker($field_name.'['.$row_num.'][color]',
				$field_name.'['.$row_num.'][color_palette]')
			)
				->setPalette($value['color_palette'] ?? null)
				->setColor($value['color'] ?? null);

			// Same scope trio as a pattern dataset - Host groups (broadcast-
			// capable), host pattern, and Override host (in the shared body).
			// Together they scope /*/key queries in the formula. On a template
			// dashboard the widget-level override host provides the context,
			// so the scope row is omitted there.
			$scope_row = null;
			if (!$this->field->isTemplateDashboard()) {
				$groupids_field = (new CWidgetFieldMultiSelectGroup($field_name.'['.$row_num.'][groupids]'))
					->setValue($value['groupids'])
					->setInType(CWidgetsData::DATA_TYPE_HOST_GROUP_IDS)
					->acceptWidget()
					->setValuesCaptions([ZBX_WIDGET_FIELD_TYPE_GROUP => $value['group_captions'] ?? []]);

				$groupids_field_view = (new CWidgetFieldMultiSelectGroupView($groupids_field))
					->setFormName($this->form_name)
					->setWidth(null);

				$groupids_ms = $groupids_field_view
					->getView()
					->addClass('js-groupids-multiselect');

				$groupids_placeholder_js =
					'(function($ms, txt) {'.
						'var d = $ms.data("multiSelect");'.
						'if (d) { d.options.placeholder = txt; }'.
						'$ms.find("input.input").attr("placeholder", txt);'.
					'})(jQuery("#'.$groupids_ms->getId().'"), '.
						json_encode(_('host groups (scopes /*/key queries)')).');';

#				$host_pattern_field = (new CPatternSelect([
				$host_pattern_field = (new CRmeHostPatternSelect([
					'name' => $field_name.'['.$row_num.'][hosts][]',
					'object_name' => 'hosts',
					'data' => $value['hosts'],
					'placeholder' => _('host patterns (scopes /*/key queries)'),
					'wildcard_allowed' => 1,
					'popup' => [
						'parameters' => [
							'srctbl' => 'hosts',
							'srcfld1' => 'host',
							'dstfrm' => $this->form_name,
							'dstfld1' => zbx_formatDomId($field_name.'['.$row_num.'][hosts][]')
						],
						'filter_preselect' => [
							'id' => $groupids_ms->getId(),
							'accept' => CMultiSelect::FILTER_PRESELECT_ACCEPT_ID,
							'submit_as' => 'groupid'
						]
					],
					'autosuggest' => [
						'filter_preselect' => [
							'id' => $groupids_ms->getId(),
							'accept' => CMultiSelect::FILTER_PRESELECT_ACCEPT_ID,
							'submit_as' => 'groupids',
							'multiple' => true
						]
					],
					'add_post_js' => false
				]))->addClass('js-hosts-multiselect');

				// Layout is carried inline so it renders correctly even if a
				// stale-cached widget.css is served (module CSS is linked
				// without a ?ver= cache-buster, see include/page_header.php).
				// widget.css keeps a matching copy plus the collapsed-state
				// hide rules that inline styles can't express.
				$scope_row = (new CDiv([
					(new CDiv([
						$groupids_ms,
						new CScriptTag($groupids_field_view->getJavaScript()),
						new CScriptTag($groupids_placeholder_js)
					]))->addStyle('min-width: 0;'),
					(new CDiv([
						$host_pattern_field,
						new CScriptTag($host_pattern_field->getPostJS())
					]))->addStyle('min-width: 0;')
				]))
					->addClass('dataset-formula-scope')
					->addStyle('display: grid; grid-template-columns: 1fr 1fr; gap: 10px; min-width: 0;');
			}

			$formula_help = makeHelpIcon([
				_('Zabbix calculated-item syntax, evaluated at each graph tick.'),
				BR(), BR(),
				new CList([
					[
						(new CSpan('{$DSn}'))->addClass(ZBX_STYLE_MONOSPACE_FONT),
						' - ',
						_('the value another data set on this widget already draws (0-based). ')
							.'100 * {$DS1} / {$DS0} '._('is exactly line 2 ÷ line 1. Use this when the operands are already on the panel - it overlays them tick-for-tick and does no extra fetch.')
					],
					[
						(new CSpan('/*/key[*]'))->addClass(ZBX_STYLE_MONOSPACE_FONT),
						' - ',
						_('items across the host set from Host groups + host pattern above (drills to Override host if the formula has no //).')
					],
					[
						(new CSpan('//key'))->addClass(ZBX_STYLE_MONOSPACE_FONT),
						' - ',
						_('the Override host (blank until one is broadcast). If present, /*/ stays at the group scope so you can compare host vs. group.')
					],
					[
						(new CSpan('sum(last_foreach(/*/k[*]))'))->addClass(ZBX_STYLE_MONOSPACE_FONT),
						' - ',
						_('sum across matching items at this tick; also min/max/avg/count/stddev...')
					],
					[
						(new CSpan('trendavg(//k, 24h:now/h)'))->addClass(ZBX_STYLE_MONOSPACE_FONT),
						' - ',
						_('trend baseline at each tick.')
					]
				]),
				BR(),
				_('Bucket interval aligns ticks to that grid (10m, 1h, ...); leave blank to follow the display resolution. On old data (trends) the grid floors to 1h automatically.'),
				BR(), BR(),
				_('Any function the parser accepts but the graph does not implement is named in the error.')
			]);

			$dataset_head[] = (new CDiv([
				$scope_row,
				(new CDiv([
					(new CTextArea($field_name.'['.$row_num.'][formula]', $value['formula']))
						->setAttribute('placeholder',
							"100 * {\$DS1} / {\$DS0}\n"
							.' '._('or')." sum(last_foreach(/*/key.a[*])) / sum(last_foreach(/*/key.b[*]))"
						)
						->setAttribute('rows', 3)
						->setAttribute('spellcheck', 'false')
						->addClass('js-formula-expression')
						->addClass(ZBX_STYLE_MONOSPACE_FONT)
						->addStyle('width: 100%; max-width: none; box-sizing: border-box;'
							.' resize: vertical; padding-right: 24px;'),
					(new CSpan($formula_help))
						->addStyle('position: absolute; top: 4px; right: 6px;')
				]))
					->addClass('dataset-formula-expr')
					->addStyle('min-width: 0; position: relative;')
			]))
				->addClass('dataset-formula-inputs')
				->addStyle('grid-column: 5 / span 2; display: grid;'
					.' grid-template-columns: minmax(0, 1fr); row-gap: 8px; min-width: 0;');
		}
		else {
			$item_rows = [];

			foreach ($value['itemids'] as $i => $item_spec) {
				if (is_array($item_spec)) {
					$itemid = '0';
					$item_reference = $item_spec[CWidgetField::FOREIGN_REFERENCE_KEY];
					$item_name = '';
				}
				else {
					$itemid = $item_spec;
					$item_reference = '';
					$item_name = array_key_exists($itemid, $value['item_names']) ? $value['item_names'][$itemid] : '';
				}

				$item_rows[] = $this->getItemRowTemplate($row_num, ($i + 1), $itemid, $item_reference, $item_name,
					$value['color'][$i]
				);
			}

			$empty_msg_block = (new CDiv(_('No item selected.')))->addClass('no-items-message');

			$items_list = (new CTable())
				->addClass('single-item-table')
				->setAttribute('data-set', $row_num)
				->setColumns([
					(new CTableColumn())->addClass('table-col-handle'),
					(new CTableColumn())->addClass('table-col-color'),
					(new CTableColumn())->addClass('table-col-no'),
					(new CTableColumn(_('Name')))->addClass('table-col-name'),
					(new CTableColumn(_('Action')))->addClass('table-col-action')
				])
				->addItem($item_rows)
				->addItem(
					(new CTag('tfoot', true,
						(new CCol(
							new CHorList([
								(new CButtonLink(_('Add item')))->addClass('js-add-item'),
								(new CButtonLink(_('Add widget')))->addClass('js-add-widget')
							])
						))->setColSpan(5)
					))
				);

			$dataset_head = array_merge($dataset_head, [
				(new CDiv([$empty_msg_block, $items_list]))->addClass('items-list table-forms-separator')
			]);
		}

		$dataset_head[] = (new CDiv(
			(new CButtonIcon(ZBX_ICON_REMOVE_SMALLER, _('Delete')))->addClass('js-remove')
		))->addClass('list-item-actions');

		$override_host_html = [];

		if (!$this->field->isTemplateDashboard()) {
			$override_host_field =
				(new CWidgetFieldMultiSelectOverrideHost($field_name.'['.$row_num.'][override_hostid]'))
					->setValue($value['override_hostid']);

			$override_host_field_view = (new CWidgetFieldMultiSelectOverrideHostView($override_host_field))
				->setFormName($this->form_name)
				->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH);

			foreach ($override_host_field_view->getViewCollection() as
					['label' => $label, 'view' => $view, 'class' => $class]) {
				$override_host_html[] = $label;
				$override_host_html[] = (new CFormField($view))
					->addClass($class)
					->addClass('override-host-field-view');
			}

			$override_host_html[] = implode('', $override_host_field_view->getTemplates());
			$override_host_html[] = new CScriptTag($override_host_field_view->getJavaScript());
		}

		// Pattern-only: optional broadcast-fed Item filter + static Item tags.
		$item_filter_html = [];
		$item_tags_html = [];

		if ($dataset_type == CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM
				&& !$this->field->isTemplateDashboard()) {
			$item_filter_value = (is_array($value['itemids']) && isset($value['itemids'][0])
					&& is_array($value['itemids'][0]))
				? $value['itemids'][0]
				: ((is_array($value['itemids'])
						&& array_key_exists(CWidgetField::FOREIGN_REFERENCE_KEY, $value['itemids']))
					? $value['itemids']
					: []);

			$item_filter_field = (new CWidgetFieldMultiSelectItem(
					$field_name.'['.$row_num.'][itemids][0]', _('Item filter')
				))
				->setValue($item_filter_value)
				->setInType(CWidgetsData::DATA_TYPE_ITEM_ID)
				->preventDefault()
				->acceptWidget()
				->acceptDashboard();

			$item_filter_field_view = (new CWidgetFieldMultiSelectItemView($item_filter_field))
				->setFormName($this->form_name)
				->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH);

			foreach ($item_filter_field_view->getViewCollection() as
					['label' => $label, 'view' => $view, 'class' => $class]) {
				$item_filter_html[] = (new CLabel([_('Item filter'),
					makeHelpIcon(
						_('Optional: bind a widget that broadcasts item IDs. The pattern result is intersected with the broadcast set (Itemids) or narrowed by the broadcast item-tag selection (Tags); an empty broadcast leaves the pattern unfiltered.')
					)
				]));
				$item_filter_html[] = (new CFormField($view))
					->addClass($class)
					->addClass('item-filter-field-view');
			}

			$item_filter_html[] = implode('', $item_filter_field_view->getTemplates());
			$item_filter_html[] = new CScriptTag($item_filter_field_view->getJavaScript());

			$item_filter_html[] = new CLabel([
				_('Item filter required'),
				makeHelpIcon(
					_('When on, this data set draws nothing until the bound widget has a selection. When off, an empty broadcast leaves the pattern unfiltered.'))],
				$field_name.'['.$row_num.'][item_filter_required]'
			);
			$item_filter_html[] = new CFormField([
				(new CVar($field_name.'['.$row_num.'][item_filter_required]', '0'))->removeId(),
				(new CCheckBox($field_name.'['.$row_num.'][item_filter_required]'))
					->setChecked((bool) $value['item_filter_required']),
			]);

			$item_filter_html[] = new CLabel([_('Item filter type'),
				makeHelpIcon([
					_('How the bound widget\'s broadcast is applied to this data set:'),
					(new CList([
						_('Itemids - keep only pattern-matched items whose item ID is in the broadcast. The bound widget must hold items that overlap this data set\'s Item patterns.'),
						_('Tags - merge the broadcast\'s item-tag selection into Item tags (replace by tag name) and re-match. Use when the bound widget holds different item keys that share tags with this data set.')
					]))->addClass(ZBX_STYLE_LIST_DASHED),
					_('With no selection in the bound widget, both modes leave the pattern unfiltered. Item tags below apply in either mode.')
				])
			]);
			$item_filter_html[] = new CFormField(
				(new CRadioButtonList($field_name.'['.$row_num.'][item_filter_type]',
					(int) $value['item_filter_type']
				))
					->addValue(_('Itemids'), CWidgetFieldDataSet::ITEM_FILTER_ITEMIDS)
					->addValue(_('Tags'), CWidgetFieldDataSet::ITEM_FILTER_TAGS)
					->setModern()
			);

			$itags = $value['item_tags']
				?: [['tag' => '', 'operator' => TAG_OPERATOR_LIKE, 'value' => '']];

			$itag_rows = [];
			foreach (array_values($itags) as $i => $tag) {
				$itag_rows[] = $this->getItemTagRow($row_num, $i, $tag);
			}

			$itags_table = (new CTable())
				->setId('ds_'.$row_num.'_item_tags_table')
				->addClass('table-tags')
				->addClass('dataset-item-tags-table')
				->addClass(ZBX_STYLE_TABLE_INITIAL_WIDTH)
				->addItem($itag_rows)
				->addRow(
					(new CCol(
						(new CButton(null, _('Add')))
							->addClass(ZBX_STYLE_BTN_LINK)
							->addClass('element-table-add')
					))->setColSpan(4)
				);

			$itags_init_js = '
				(function() {
					var $t = jQuery(document.getElementById('.json_encode('ds_'.$row_num.'_item_tags_table').'));
					if (!$t.length) { return; }
					$t
						.dynamicRows({
							template: "#dataset-item-tag-row-tmpl",
							allow_empty: true,
							dataCallback: function() {
								return {dsNum: $t.closest("[data-set]").attr("data-set")};
							}
						})
						.on("afteradd.dynamicRows", function() {
							var rows = $t[0].querySelectorAll(".form_row");
							new CTagFilterItem(rows[rows.length - 1]);
						});
					$t[0].querySelectorAll(".form_row").forEach(function(row) {
						new CTagFilterItem(row);
					});
				})();
			';

			$item_tags_html = [
				new CLabel([_('Item tags'),
					makeHelpIcon(
						_('Filter the pattern result by item tag. ANDs with Item patterns. When Item filter type is Tags, the bound widget\'s broadcast tags merge into this set (replace by tag name).')
					)
				]),
				new CFormField(
					(new CRadioButtonList($field_name.'['.$row_num.'][item_tags_evaltype]',
						(int) $value['item_tags_evaltype']
					))
						->addValue(_('And/Or'), TAG_EVAL_TYPE_AND_OR)
						->addValue(_('Or'), TAG_EVAL_TYPE_OR)
						->setModern()
				),
				null,
				new CFormField([$itags_table, new CScriptTag($itags_init_js)])
			];
		}

		// Per-dataset Host tags: further narrows the {Host groups, host
		// pattern} scope in the head. Not shown for single-item datasets
		// (explicit itemids, no host scope) or on template dashboards
		// (widget-level override host provides the context there).
		$host_tags_html = [];

		if ($dataset_type != CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM
				&& !$this->field->isTemplateDashboard()) {
			$tags = $value['host_tags']
				?: [['tag' => '', 'operator' => TAG_OPERATOR_LIKE, 'value' => '']];

			$tag_rows = [];
			foreach (array_values($tags) as $i => $tag) {
				$tag_rows[] = $this->getHostTagRow($row_num, $i, $tag);
			}

			$tags_table = (new CTable())
				->setId('ds_'.$row_num.'_host_tags_table')
				->addClass('table-tags')
				->addClass('dataset-host-tags-table')
				->addClass(ZBX_STYLE_TABLE_INITIAL_WIDTH)
				->addItem($tag_rows)
				->addRow(
					(new CCol(
						(new CButton(null, _('Add')))
							->addClass(ZBX_STYLE_BTN_LINK)
							->addClass('element-table-add')
					))->setColSpan(4)
				);

			// Self-init: dynamicRows adds/removes rows from the shared
			// #dataset-host-tag-row-tmpl template; dsNum is read from the
			// enclosing accordion item at add-time so it survives dataset
			// reordering. CTagFilterItem toggles the value box on Exists /
			// Does not exist.
			$tags_init_js = '
				(function() {
					var $t = jQuery(document.getElementById('.json_encode('ds_'.$row_num.'_host_tags_table').'));
					if (!$t.length) { return; }
					$t
						.dynamicRows({
							template: "#dataset-host-tag-row-tmpl",
							allow_empty: true,
							dataCallback: function() {
								return {dsNum: $t.closest("[data-set]").attr("data-set")};
							}
						})
						.on("afteradd.dynamicRows", function() {
							var rows = $t[0].querySelectorAll(".form_row");
							new CTagFilterItem(rows[rows.length - 1]);
						});
					$t[0].querySelectorAll(".form_row").forEach(function(row) {
						new CTagFilterItem(row);
					});
				})();
			';

			$host_tags_html = [
				new CLabel([_('Host tags'),
					makeHelpIcon(
						_('Filter the host set by host tag. ANDs with Host groups and host pattern. With none of the three set, the data set resolves to nothing.')
					)
				]),
				new CFormField(
					(new CRadioButtonList($field_name.'['.$row_num.'][host_tags_evaltype]',
						(int) $value['host_tags_evaltype']
					))
						->addValue(_('And/Or'), TAG_EVAL_TYPE_AND_OR)
						->addValue(_('Or'), TAG_EVAL_TYPE_OR)
						->setModern()
				),
				null,
				new CFormField([$tags_table, new CScriptTag($tags_init_js)])
			];
		}

		return (new CListItem([
			(new CDiv())
				->addClass(ZBX_STYLE_DRAG_ICON)
				->addClass('js-main-drag-icon'),
			(new CLabel(''))->addClass('js-dataset-label'),
			(new CDiv())
				->addClass(ZBX_STYLE_LIST_ACCORDION_ITEM_HEAD)
				->addClass('dataset-head')
				->addItem($dataset_head),
			(new CDiv())
				->addClass(ZBX_STYLE_LIST_ACCORDION_ITEM_BODY)
				->addClass('dataset-body')
				->addItem([
					(new CFormGrid())
						->addItem([
							new CLabel(_('Draw'), $field_name.'['.$row_num.'][type]'),
							new CFormField(
								(new CRadioButtonList($field_name.'['.$row_num.'][type]', (int) $value['type']))
									->addClass('js-type')
									->addValue(_('Line'), SVG_GRAPH_TYPE_LINE)
									->addValue(_('Points'), SVG_GRAPH_TYPE_POINTS)
									->addValue(_('Staircase'), SVG_GRAPH_TYPE_STAIRCASE)
									->addValue(_('Bar'), SVG_GRAPH_TYPE_BAR)
									->setModern()
							)
						])
						->addItem([
							new CLabel(_('Stacked'), $field_name.'['.$row_num.'][stacked]'),
							new CFormField([
								(new CVar($field_name.'['.$row_num.'][stacked]', '0'))->removeId(),
								(new CCheckBox($field_name.'['.$row_num.'][stacked]'))
									->addClass('js-stacked')
									->setChecked((bool) $value['stacked'])
									->setEnabled($value['type'] != SVG_GRAPH_TYPE_POINTS)
							])
						])
						->addItem([
							new CLabel(_('Width'), $field_name.'['.$row_num.'][width]'),
							new CFormField(
								(new CRangeControl($field_name.'['.$row_num.'][width]', (int) $value['width']))
									->setEnabled(!in_array($value['type'], [SVG_GRAPH_TYPE_POINTS, SVG_GRAPH_TYPE_BAR]))
									->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
									->setStep(1)
									->setMin(0)
									->setMax(10)
							)
						])
						->addItem([
							new CLabel(_('Point size'), $field_name.'['.$row_num.'][pointsize]'),
							new CFormField(
								(new CRangeControl($field_name.'['.$row_num.'][pointsize]', (int) $value['pointsize']))
									->setEnabled($value['type'] == SVG_GRAPH_TYPE_POINTS)
									->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
									->setStep(1)
									->setMin(1)
									->setMax(10)
							)
						])
						->addItem([
							new CLabel(_('Transparency'), $field_name.'['.$row_num.'][transparency]'),
							new CFormField(
								(new CRangeControl($field_name.'['.$row_num.'][transparency]', (int) $value['transparency']))
									->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
									->setStep(1)
									->setMin(0)
									->setMax(10)
							)
						])
						->addItem([
							new CLabel(_('Fill'), $field_name.'['.$row_num.'][fill]'),
							new CFormField(
								(new CRangeControl($field_name.'['.$row_num.'][fill]', (int) $value['fill']))
									->setEnabled(!in_array($value['type'], [SVG_GRAPH_TYPE_POINTS, SVG_GRAPH_TYPE_BAR]))
									->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
									->setStep(1)
									->setMin(0)
									->setMax(10)
							)
						])
						->addItem([
							new CLabel(_('Missing data'), $field_name.'['.$row_num.'][missingdatafunc]'),
							new CFormField(
								(new CRadioButtonList($field_name.'['.$row_num.'][missingdatafunc]', (int) $value['missingdatafunc'])
								)
									->addValue(_('None'), SVG_GRAPH_MISSING_DATA_NONE)
									->addValue(_x('Connected', 'missing data function'), SVG_GRAPH_MISSING_DATA_CONNECTED)
									->addValue(_x('Treat as 0', 'missing data function'), SVG_GRAPH_MISSING_DATA_TREAT_AS_ZERO)
									->addValue(_x('Last known', 'missing data function'), SVG_GRAPH_MISSING_DATA_LAST_KNOWN)
									->setEnabled(!in_array($value['type'], [SVG_GRAPH_TYPE_POINTS, SVG_GRAPH_TYPE_BAR]))
									->setModern()
							)
						])
						->addItem($override_host_html)
						->addItem($item_tags_html)
						->addItem($host_tags_html),
					(new CFormGrid())
						->addItem([
							new CLabel(_('Y-axis'), $field_name.'['.$row_num.'][axisy]'),
							new CFormField(
								(new CRadioButtonList($field_name.'['.$row_num.'][axisy]', (int) $value['axisy']))
									->addValue(_('Left'), GRAPH_YAXIS_SIDE_LEFT)
									->addValue(_('Right'), GRAPH_YAXIS_SIDE_RIGHT)
									->setModern()
							)
						])
						->addItem([
							new CLabel(_('Invert values'), $field_name.'['.$row_num.'][invert_values]'),
							new CFormField([
								(new CVar($field_name.'['.$row_num.'][invert_values]', '0'))->removeId(),
								(new CCheckBox($field_name.'['.$row_num.'][invert_values]'))
									->setChecked((bool) $value['invert_values'])
							])
						])
						->addItem($dataset_type == CWidgetFieldDataSet::DATASET_TYPE_FORMULA
							? [
								new CLabel([_('Units'),
									makeHelpIcon(
										_('Display units for the computed value (e.g. %, B, bps). Same rules as an item\'s Units field; overridden by a static Y-axis unit if one is set.')
									)
								], $field_name.'_'.$row_num.'_formula_units'),
								new CFormField(
									(new CTextBox($field_name.'['.$row_num.'][formula_units]', $value['formula_units']))
										->setId($field_name.'_'.$row_num.'_formula_units')
										->addClass('js-formula-units')
										->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
										->setAttribute('placeholder', _('none'))
								)
							]
							: null
						)
						->addItem($dataset_type == CWidgetFieldDataSet::DATASET_TYPE_FORMULA
							? [
								new CLabel([_('Bucket interval'),
									makeHelpIcon(
										_('Evaluate the formula on fixed-interval buckets (e.g. 10m, 1h) instead of the display grid. Each hist function then sees one aggregated value per interval; leave empty to follow the display resolution.')
									)
								], $field_name.'_'.$row_num.'_formula_interval'),
								new CFormField(
									(new CTextBox($field_name.'['.$row_num.'][formula_interval]', $value['formula_interval']))
										->setId($field_name.'_'.$row_num.'_formula_interval')
										->addClass('js-formula-interval')
										->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
										->setAttribute('placeholder', _('display'))
								)
							]
							: null
						)
						->addItem([
							new CLabel(_('Time shift'), $field_name.'['.$row_num.'][timeshift]'),
							new CFormField(
								(new CTextBox($field_name.'['.$row_num.'][timeshift]', $value['timeshift']))
									->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
									->setAttribute('placeholder', _('none'))
							)
						])
						->addItem([
							new CLabel([_('Multiplier'),
								makeHelpIcon([
									_('Add a multiplier to the data set. Useful for converting from bits -> bytes, or values over time back to absolute values to generate estimates or totals per some time interval'),
									BR(), BR(),
									_('Examples:'),
									BR(),
									(new CList([
										new CListItem([
											_(' - bps -> total bytes: Override axes tab with static unit of "B". To get total bytes per day, set this box to 10800 (1 * 86400 / 8). Set Aggregation function to avg or sumOfAvg and Aggregation interval to 1d')
										]),
										new CListItem([
											_(' - packets -> pps: Override axes tab with static unit of "!pps". Set Aggregation function to sum and Aggregation interval to a minimum of 1h. Set Multiplier to 0.0002777 (1 / 3600). 3600 => 1h, 7200 => 2h etc...')
										]),
										new CListItem([
											_(' - pps -> total packets: Override axes tab with static unit of "!pkts". To get total packets per day, set this box to 86400 (1 * 86400)')
										])
									]))
								])
							], $field_name.'_'.$row_num.'_custom_multiplier'),
							new CFormField(
								(new CTextBox($field_name.'['.$row_num.'][custom_multiplier]', $value['custom_multiplier']))
									->setId($field_name.'_'.$row_num.'_custom_multiplier')
									->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
							)
						])
						->addItem([
							new CLabel(
								[
									_('Aggregation function'),
									(new CSpan(
										makeWarningIcon(_('Use sumOfAvg when summing rate-based metrics (i.e. bps, pps) across multiple hosts, not sum'))
									))->setId($field_name.'_'.$row_num.'-warn-if-sum-aggregation')
								],
								'label-'.$field_name.'_'.$row_num.'_aggregate_function'
							),
							new CFormField(
								(new CSelect($field_name.'['.$row_num.'][aggregate_function]'))
									->setId($field_name.'_'.$row_num.'_aggregate_function')
									->setFocusableElementId('label-'.$field_name.'_'.$row_num.'_aggregate_function')
									->setValue((int) $value['aggregate_function'])
									->addOptions(CSelect::createOptionsFromArray([
										AGGREGATE_NONE => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_NONE),
										AGGREGATE_MIN => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_MIN),
										AGGREGATE_MAX => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_MAX),
										AGGREGATE_AVG => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_AVG),
										AGGREGATE_COUNT => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_COUNT),
										AGGREGATE_SUM => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_SUM),
										AGGREGATE_FIRST => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_FIRST),
										AGGREGATE_LAST => CWidgetFieldDataSet::aggregateFunctionName(AGGREGATE_LAST),
										CWidgetFieldDataSet::AGGREGATE_SUMAVG => CWidgetFieldDataSet::aggregateFunctionName(CWidgetFieldDataSet::AGGREGATE_SUMAVG),
										CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT => CWidgetFieldDataSet::aggregateFunctionName(CWidgetFieldDataSet::AGGREGATE_ITEMCOUNT),
										CWidgetFieldDataSet::AGGREGATE_P95 => CWidgetFieldDataSet::aggregateFunctionName(CWidgetFieldDataSet::AGGREGATE_P95),
										CWidgetFieldDataSet::AGGREGATE_P99 => CWidgetFieldDataSet::aggregateFunctionName(CWidgetFieldDataSet::AGGREGATE_P99)
									]))
									->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
							)
						])
						->addItem([
							new CLabel(_('Aggregation interval'), $field_name.'['.$row_num.'][aggregate_interval]'),
							new CFormField(
								(new CTextBox($field_name.'['.$row_num.'][aggregate_interval]', $value['aggregate_interval']
								))
									->setEnabled($value['aggregate_function'] != AGGREGATE_NONE)
									->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
									->setAttribute('placeholder', GRAPH_AGGREGATE_DEFAULT_INTERVAL)
							)
						])
						->addItem([
							new CLabel(_('Aggregate'), $field_name.'['.$row_num.'][aggregate_grouping]'),
							new CFormField(
								(new CRadioButtonList($field_name.'['.$row_num.'][aggregate_grouping]', (int) $value['aggregate_grouping'])
								)
									->addValue(_('Each item'), GRAPH_AGGREGATE_BY_ITEM)
									->addValue(_('Item name'), CWidgetFieldDataSet::GRAPH_AGGREGATE_BY_NAME)
									->addValue(_('Data set'), GRAPH_AGGREGATE_BY_DATASET)
									->setEnabled($value['aggregate_function'] != AGGREGATE_NONE)
									->setModern()
							)
						])
						->addItem([
							new CLabel(_('Approximation'), 'label-'.$field_name.'_'.$row_num.'_approximation'),
							new CFormField(
								(new CSelect($field_name.'['.$row_num.'][approximation]'))
									->setId($field_name.'_'.$row_num.'_approximation')
									->setFocusableElementId('label-'.$field_name.'_'.$row_num.'_approximation')
									->setValue((int) $value['approximation'])
									->addOptions(CSelect::createOptionsFromArray([
										APPROXIMATION_ALL => [
											'label' => _('all'),
											'disabled' => $value['type'] != SVG_GRAPH_TYPE_LINE || $value['stacked']
										],
										APPROXIMATION_MIN => _('min'),
										APPROXIMATION_AVG => _('avg'),
										APPROXIMATION_MAX => _('max')
									]))
									->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
							)
						])
						->addItem([
							// Thresholds recoloring (THRESHOLDS-DESIGN.md §5):
							// honored for left-axis, non-stacked datasets;
							// otherwise the renderer silently ignores it (core
							// idiom for fields that lose meaning when another
							// option changes).
							new CLabel([
								_('Color by thresholds'),
								makeHelpIcon([
									_('Recolor this data set by value, using the thresholds configured in Displaying options.'), BR(), BR(),
									_(' - Off: the data set keeps its own color everywhere.'), BR(),
									_(' - Hard: the line/fill switches to a threshold color exactly where it crosses that threshold (e.g. turns red above 90).'), BR(),
									_(' - Gradient: the color blends smoothly between the threshold colors as the value rises.'), BR(), BR(),
									_('Below the lowest threshold the data set always keeps its own color.'), BR(),
									_('Only applied to non-stacked data sets on the axis the thresholds are bound to (left Y axis, or right when every data set is assigned to it); ignored otherwise. Legend and tooltip swatches keep the base color.')
								])
							], 'label-'.$field_name.'_'.$row_num.'_threshold_coloring'),
							new CFormField(
								(new CSelect($field_name.'['.$row_num.'][threshold_coloring]'))
									->setId($field_name.'_'.$row_num.'_threshold_coloring')
									->setFocusableElementId('label-'.$field_name.'_'.$row_num.'_threshold_coloring')
									->setValue((int) $value['threshold_coloring'])
									->addOptions(CSelect::createOptionsFromArray([
										CWidgetFieldDataSet::THRESHOLD_COLORING_OFF => _('Off'),
										CWidgetFieldDataSet::THRESHOLD_COLORING_HARD => _('Hard'),
										CWidgetFieldDataSet::THRESHOLD_COLORING_GRADIENT => _x('Gradient', 'threshold coloring')
									]))
									->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
							)
						])
						->addItem([
							new CLabel([
								_('Data set label'),
								makeHelpIcon(_('Also used as legend label for aggregated data sets.'))
							], $field_name.'_'.$row_num.'_data_set_label'),
							new CFormField(
								(new CTextBox($field_name.'['.$row_num.'][data_set_label]', $value['data_set_label']))
									->setId($field_name.'_'.$row_num.'_data_set_label')
									->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
							)
						])
						->addItem($item_filter_html)
				])
			]))
			->addClass(ZBX_STYLE_LIST_ACCORDION_ITEM)
			->addClass($is_opened ? ZBX_STYLE_LIST_ACCORDION_ITEM_OPENED : ZBX_STYLE_LIST_ACCORDION_ITEM_CLOSED)
			->setAttribute('data-set', $row_num)
			->setAttribute('data-type', $dataset_type);
	}

	private function getItemRowTemplate($ds_num = '#{dsNum}', $row_num = '#{rowNum}', $itemid = '#{itemid}',
			$reference = '#{reference}', $name = '#{name}', $color = '#{color}'): CRow {
		return (new CRow([
			(new CCol((new CDiv())->addClass(ZBX_STYLE_DRAG_ICON)))
				->addClass('table-col-handle')
				->addClass(ZBX_STYLE_TD_DRAG_ICON),
			(new CCol(
				(new CColorPicker($this->field->getName().'['.$ds_num.'][color][]'))->setColor($color)
			))->addClass('table-col-color'),
			(new CCol(new CSpan($row_num.':')))->addClass('table-col-no'),
			(new CCol([
				(new CSpan())
					->addClass('reference-hint')
					->addClass(ZBX_ICON_REFERENCE)
					->addClass(ZBX_STYLE_DISPLAY_NONE)
					->setHint(_('Another widget is used as data source.')),
				(new CLink($name))
					->setId('items_'.$ds_num.'_'.$row_num.'_name')
					->addClass('js-click-expand')
			]))->addClass('table-col-name'),
			(new CCol([
				(new CButton('button', _('Remove')))
					->addClass(ZBX_STYLE_BTN_LINK)
					->addClass('element-table-remove'),
				new CVar($this->field->getName().'['.$ds_num.'][itemids][]', $itemid,
					'items_'.$ds_num.'_'.$row_num.'_itemid'
				),
				new CVar($this->field->getName().'['.$ds_num.'][references][]', $reference,
					'items_'.$ds_num.'_'.$row_num.'_reference'
				)
			]))
				->addClass('table-col-action')
				->addClass(ZBX_STYLE_NOWRAP)
		]))->addClass('single-item-table-row');
	}
}
