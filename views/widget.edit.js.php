<?php declare(strict_types = 0);

use Modules\RMESvgGraph\Includes\CWidgetFieldDataSet;
use Modules\RMESvgGraph\Includes\CWidgetFieldLegendStats;
use Modules\RMESvgGraph\Includes\WidgetForm;
use Modules\RMESvgGraph\Widget;

?>

window.widget_form = new class extends CWidgetForm {

	/**
	 * @type {Map<HTMLLIElement, CSortable>}
	 */
	#single_items_sortable = new Map();

	/**
	 * @type {number}
	 */
	#dataset_row_unique_id = 0;

	/**
	 * Thresholds color-source coupling: Scheme mode ignores the row colors, so
	 * grey the pickers out; Custom mode makes the scheme controls meaningless,
	 * so grey those out instead.
	 *
	 * Deliberately CSS-only (class + pointer-events, never the disabled
	 * attribute): disabled controls are excluded from form serialization, so
	 * disabling the pickers would drop every row color from the save and break
	 * the retained-but-ignored round-trip (audit finding). A keyboard user can
	 * still reach a dimmed control - harmless, its value is ignored by design.
	 */
	#updateThresholdControls() {
		const scheme = this._form
			.querySelector('[name="th_source"]:checked')?.value === '<?= Widget::TH_SOURCE_SCHEME ?>';

		const mute = (el, is_muted) => {
			if (!el) {
				return;
			}

			el.classList.toggle('rme-th-muted', is_muted);
			el.setAttribute('aria-disabled', is_muted ? 'true' : 'false');

			// Keyboard: pointer-events only blocks the mouse, so muted controls
			// are also removed from the tab order. tabindex values are saved and
			// restored so custom-element internals keep their own settings.
			const focusables = [
				...(el.matches('button, input, select, textarea, [tabindex]') ? [el] : []),
				...el.querySelectorAll('button, input, select, textarea, [tabindex]')
			];

			for (const f of focusables) {
				if (is_muted) {
					if (!f.hasAttribute('data-rme-prev-tabindex')) {
						f.setAttribute('data-rme-prev-tabindex', f.getAttribute('tabindex') ?? '');
					}
					f.setAttribute('tabindex', '-1');
				}
				else if (f.hasAttribute('data-rme-prev-tabindex')) {
					const prev = f.getAttribute('data-rme-prev-tabindex');

					if (prev === '') {
						f.removeAttribute('tabindex');
					}
					else {
						f.setAttribute('tabindex', prev);
					}
					f.removeAttribute('data-rme-prev-tabindex');
				}
			}
		};

		for (const picker of this._form.querySelectorAll('#thresholds-table z-color-picker')) {
			mute(picker, scheme);
		}

		mute(this._form.querySelector('z-select[name="th_scheme"]'), !scheme);
		mute(this._form.querySelector('[name="th_scheme_reverse"]')?.closest('.form-field')
			?? this._form.querySelector('[name="th_scheme_reverse"]'), !scheme);

		const banded = this._form
			.querySelector('[name="th_fill"]:checked')?.value === '<?= Widget::TH_FILL_BANDED ?>';

		mute(this._form.querySelector('[name="th_fill_opacity"]'), !banded);

		const pct = this._form
			.querySelector('[name="th_mode"]:checked')?.value === '<?= Widget::TH_MODE_PERCENTAGE ?>';

		mute(this._form.querySelector('[name="th_binary"]')?.closest('.form-field')
			?? this._form.querySelector('[name="th_binary"]'), pct);
	}

	init({form_tabs_id, color_palette, templateid}) {
		colorPalette.setThemeColors(color_palette);

		this._$overlay_body = jQuery('.overlay-dialogue-body');
		this._form = this.getForm();
		this._templateid = templateid;
		this._dataset_wrapper = document.getElementById('data_sets');
		this._any_ds_aggregation_function_enabled = false;

		this.#dataset_row_unique_id =
			this._dataset_wrapper.querySelectorAll('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>').length - 1;

		jQuery(`#${form_tabs_id}`)
			.on('change', 'input, textarea, z-color-picker, z-select, .multiselect', () =>
				this.onGraphConfigChange());

		// Thresholds: in Scheme mode the row colors are retained but IGNORED -
		// reflect that in the UI by disabling the row color pickers (and,
		// inversely, disabling the scheme controls in Custom mode). Re-applied
		// when rows are added/removed (dynamicRows rebuilds the pickers).
		this._form.addEventListener('change', e => {
			if (e.target.matches('[name="th_source"], [name="th_fill"], [name="th_mode"]')) {
				this.#updateThresholdControls();
			}
		});
		jQuery('#thresholds-table', this._form)
			.on('afteradd.dynamicRows afterremove.dynamicRows', () => this.#updateThresholdControls());
		this.#updateThresholdControls();

		// Live-preview text fields (fire on each keystroke, not just on blur).
		// The formula expression itself stays on 'change' only - most keystrokes
		// mid-typing produce an unparseable expression, and re-rendering per key
		// would flicker the preview between "error" and "ok".
		this._dataset_wrapper.addEventListener('input', e => {
			if (e.target.matches('input[name$="[data_set_label]"]')
					|| e.target.matches('input[name$="[timeshift]"]')
					|| e.target.matches('input[name$="[formula_units]"]')
					|| e.target.matches('input[name$="[formula_interval]"]')
					|| e.target.matches('input[name*="[host_tags]"]')) {
				this.registerUpdateEvent();
			}
		});

		// Host tags: removing (or adding) a row changes the scope; dynamicRows
		// fires these on the table and jQuery custom events bubble.
		jQuery(this._dataset_wrapper)
			.on('afteradd.dynamicRows afterremove.dynamicRows', '.dataset-host-tags-table', () => {
				this.registerUpdateEvent();
			});

		// Formula textarea: preview when leaving the field, or on Ctrl/Cmd+Enter
		// so users don't have to click away to see the result.
		this._dataset_wrapper.addEventListener('keydown', e => {
			if (e.target.matches('.js-formula-expression')
					&& e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
				e.preventDefault();
				this.onGraphConfigChange();
			}
		});

		// Dataset labels are width-capped and may truncate; surface the full
		// text through the core hintbox. The document-level '[data-hintbox=1]'
		// delegate evaluates its selector only when the event bubbles up, so
		// setting the attributes here, just in time, is enough. Both content
		// attribute names are set: 7.4 reads data-hintbox-contents, 8.0 reads
		// data-hintbox-html.
		this._form.addEventListener('mouseover', e => {
			const label = e.target.closest('.dataset-body .form-grid > label');

			if (label === null || e.target.closest('.btn-icon') !== null) {
				return;
			}

			if (label.scrollWidth > label.clientWidth) {
				const hint_text = label.textContent.trim()
					.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

				label.dataset.hintbox = '1';
				label.dataset.hintboxContents = hint_text;
				label.dataset.hintboxHtml = hint_text;

				// 8.0 init.js puts title=textContent on truncated labels from a
				// document-level handler on this same event; clear it once that
				// handler has run, or the browser tooltip doubles the hintbox.
				setTimeout(() => label.removeAttribute('title'));
			}
			else {
				delete label.dataset.hintbox;
				delete label.dataset.hintboxContents;
				delete label.dataset.hintboxHtml;
			}
		});

		// The item-pattern type-ahead filters on host groups AND host patterns.
		// Host patterns travel via filter_preselect; groupids cannot ride its
		// submit_parameters (getFilterPreselect() drops them whenever the
		// preselect source is empty), so they ride the suggest URL instead,
		// refreshed when the field gains focus. The suggest cache is keyed on
		// search + preselect values only, so it is wiped when the URL changes.
		this._dataset_wrapper.addEventListener('focusin', e => {
			const ms_el = e.target.closest('.js-items-multiselect');

			if (ms_el === null) {
				return;
			}

			const row = ms_el.closest('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>');
			const $groups_ms = row !== null ? jQuery('.js-groupids-multiselect', row) : jQuery();
			const ms = jQuery(ms_el).data('multiSelect');

			if ($groups_ms.length === 0 || ms === undefined) {
				return;
			}

			const [path, query] = ms.options.url.split('?')
			const params = new URLSearchParams(query);

			if (params.get('action') !== 'widget.svggraph-rme.patternselect') {
				return;
			}

			params.delete('groupids[]');

			for (const group of $groups_ms.multiSelect('getData')) {
				params.append('groupids[]', group.id);
			}

			const url = `${path}?${params.toString()}`;

			if (url !== ms.options.url) {
				ms.options.url = url;
				ms.values.searches = {};
				ms.values.searching = {};
			}
		});

		this._datasetTabInit();
		this._problemsTabInit();

		this._updateForm();

		this.ready();
	}

	onGraphConfigChange() {
		this.registerUpdateEvent();

		this._updateForm();
	}

	updateVariableOrder(obj, row_selector, var_prefix) {
		for (const k of [10000, 0]) {
			jQuery(row_selector, obj).each(function(i) {
				if (var_prefix === 'ds') {
					jQuery(this).attr('data-set', i);
					jQuery('.single-item-table', this).attr('data-set', i);
				}

				jQuery('.multiselect[data-params]', this).each(function() {
					const name = jQuery(this).multiSelect('getOption', 'name');

					if (name !== null) {
						jQuery(this).multiSelect('modify', {
							name: name.replace(/([a-z]+\[)\d+(\]\[[a-z_]+\])/, `$1${k + i}$2`)
						});
					}
				});

				['name', 'color-field-name', 'palette-field-name'].forEach(attr => {
					jQuery(`[${attr}^="${var_prefix}["]`, this)
						.filter(function () {
							return jQuery(this).attr(attr).match(/[a-z]+\[\d+\]\[[a-z_]+\]/);
						})
						.each(function () {
							const $this = jQuery(this);
							$this.attr(attr, $this.attr(attr).replace(/([a-z]+\[)\d+(\]\[[a-z_]+\])/, `$1${k + i}$2`));
						});
				});
			});
		}
	}

	_datasetTabInit() {
		this._updateDatasetsLabel();

		const $data_sets = jQuery(this._dataset_wrapper);

		$data_sets
			.on('focus', '.<?= CMultiSelect::ZBX_STYLE_CLASS ?> input.input', function(e) {
				const list_item = e.target.closest('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>');

				if (list_item.classList.contains('<?= ZBX_STYLE_LIST_ACCORDION_ITEM_OPENED ?>')) {
					return;
				}

				$data_sets.zbx_vertical_accordion('expandNth',
					[...list_item.parentElement.children].indexOf(list_item)
				);
			})
			.on('click', '.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>', function(e) {
				const list_item = e.target.closest('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>');

				if (list_item.classList.contains('<?= ZBX_STYLE_LIST_ACCORDION_ITEM_OPENED ?>')) {
					return;
				}

				if (e.target.classList.contains('js-click-expand')
						|| e.target.closest(`.${ZBX_STYLE_COLOR_PICKER}`) !== null) {
					$data_sets.zbx_vertical_accordion('expandNth',
						[...list_item.parentElement.children].indexOf(list_item)
					);
				}
			})
			.on('collapse', function(event, data) {
				jQuery('textarea, .multiselect', data.section).scrollTop(0);
				jQuery(window).trigger('resize');
				const dataset = data.section[0];

				if (dataset.dataset.type == '<?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>') {
					const message_block = dataset.querySelector('.no-items-message');

					if (dataset.querySelectorAll('.single-item-table-row').length == 0) {
						message_block.style.display = 'block';
					}
				}
			})
			.on('expand', function(event, data) {
				jQuery(window).trigger('resize');
				const dataset = data.section[0];

				if (dataset.dataset.type == '<?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>') {
					const message_block = dataset.querySelector('.no-items-message');

					if (dataset.querySelectorAll('.single-item-table-row').length == 0) {
						message_block.style.display = 'none';
					}

					widget_form._initSingleItemSortable(dataset);
				}

				// Re-run the per-dataset enable/disable/hide pass on the newly
				// opened body - the initial pass only saw the first-open one.
				widget_form._updateForm();
			})
			.zbx_vertical_accordion({handler: '.<?= ZBX_STYLE_LIST_ACCORDION_ITEM_TOGGLE ?>'});

		jQuery('.<?= CRangeControl::ZBX_STYLE_CLASS ?>', jQuery(this._dataset_wrapper)).rangeControl();

		this._dataset_wrapper.addEventListener('click', (e) => {
			if (e.target.classList.contains('js-add-item')) {
				this._selectItems();
			}

			if (e.target.classList.contains('js-add-widget')) {
				this._selectWidget();
			}

			if (e.target.matches('.single-item-table-row .table-col-name a')) {
				this._editItem(e.target);
			}

			if (e.target.classList.contains('element-table-remove')) {
				this._removeSingleItem(e.target);
			}

			if (e.target.classList.contains('js-remove')) {
				this._removeDataSet(e.target);
			}
		});

		document
			.getElementById('dataset-add')
			.addEventListener('click', () => {
				this._addDataset(<?= CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM ?>);
			});

		document
			.getElementById('dataset-menu')
			.addEventListener('click', (e) => this._addDatasetMenu(e));

		window.addPopupValues = (list) => {
			if (!isset('object', list) || list.object !== 'itemid') {
				return false;
			}

			for (let i = 0; i < list.values.length; i++) {
				this._addSingleItem({
					itemid: list.values[i].itemid,
					name: list.values[i].name
				});
			}

			this._initSingleItemSortable(this._getOpenedDataset());
		}

		this._updateSingleItemsReferences();

		this._initDataSetSortable();

		this._initSingleItemSortable(this._getOpenedDataset());
	}

	_problemsTabInit() {
		const widget = document.getElementById('problems');

		document.getElementById('show_problems')
			.addEventListener('click', (e) => {
				jQuery('#graph_item_problems, #problem_name, #problemhosts_select').prop('disabled',
					!e.target.checked);

				jQuery('#problemhosts_').multiSelect(e.target.checked ? 'enable' : 'disable');
				jQuery('[name^="severities["]', jQuery(widget)).prop('disabled', !e.target.checked);
				jQuery('[name="evaltype"]', jQuery(widget)).prop('disabled', !e.target.checked);
				jQuery('input, button, z-select', jQuery('#tags_table_tags', jQuery(widget))).prop('disabled',
					!e.target.checked);
			});
	}

	_updateDatasetsLabel() {
		for (const dataset of this._dataset_wrapper.querySelectorAll('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>')) {
			this._updateDatasetLabel(dataset);
			this._addSumWarning(dataset);
		}
	}

	_updateDatasetLabel(dataset) {
		const placeholder_text = <?= json_encode(_('Data set')) ?> + ` #${parseInt(dataset.dataset.set) + 1}`;

		const data_set_label = dataset.querySelector('.js-dataset-label');
		const data_set_label_input = dataset.querySelector(`[name="ds[${dataset.dataset.set}][data_set_label]"]`);

		data_set_label.textContent = data_set_label_input.value !== '' ? data_set_label_input.value : placeholder_text;
		data_set_label_input.placeholder = placeholder_text;
	}

	_addSumWarning(dataset) {
		const aggregation_function = dataset.querySelector(`[name="ds[${dataset.dataset.set}][aggregate_function]"]`);
		const warn_icon = document.getElementById('ds_' + dataset.dataset.set + '-warn-if-sum-aggregation');

		if (warn_icon !== null) {
			warn_icon.style.display = aggregation_function.value == <?= AGGREGATE_SUM ?> ? '' : 'none';
		}
	}

	_addDatasetMenu(e) {
		const menu = [
			{
				items: [
					{
						label: <?= json_encode(_('Item patterns')) ?>,
						clickCallback: () => {
							this._addDataset(<?= CWidgetFieldDataSet::DATASET_TYPE_PATTERN_ITEM ?>);
						}
					},
					{
						label: <?= json_encode(_('Item list')) ?>,
						clickCallback: () => {
							this._addDataset(<?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>);
						}
					},
					{
						label: <?= json_encode(_('Formula')) ?>,
						clickCallback: () => {
							this._addDataset(<?= CWidgetFieldDataSet::DATASET_TYPE_FORMULA ?>);
						}
					}
				]
			},
			{
				items: [
					{
						label: <?= json_encode(_('Clone')) ?>,
						disabled: this._getOpenedDataset() === null,
						clickCallback: () => {
							this._cloneDataset();
						}
					}
				]
			}
		];

		jQuery(e.target).menuPopup(menu, new jQuery.Event(e), {
			position: {
				of: e.target,
				my: 'left top',
				at: 'left bottom',
				within: 'body'
			}
		});
	}

	_addDataset(type) {
		jQuery(this._dataset_wrapper).zbx_vertical_accordion('collapseAll');

		const tmpl_id = (type == <?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>)
			? '#dataset-single-item-tmpl'
			: (type == <?= CWidgetFieldDataSet::DATASET_TYPE_FORMULA ?>)
				? '#dataset-formula-tmpl'
				: '#dataset-pattern-item-tmpl';

		const template = new Template(jQuery(tmpl_id).html());

		const used_colors = [];

		for (const color_picker of this._form.querySelectorAll(`.${ZBX_STYLE_COLOR_PICKER}`)) {
			if (color_picker.color !== '') {
				used_colors.push(color_picker.color);
			}
		}

		const fragment = document.createRange().createContextualFragment(template.evaluate({
			rowNum: ++this.#dataset_row_unique_id,
			color: type == <?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>
				? ''
				: colorPalette.getNextColor(used_colors)
		}));

		this._dataset_wrapper.append(fragment);

		this.updateVariableOrder(this._dataset_wrapper, '.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>', 'ds');
		this._updateDatasetsLabel();

		const dataset = this._getOpenedDataset();

		for (const range_control of dataset.querySelectorAll('.<?= CRangeControl::ZBX_STYLE_CLASS ?>')) {
			jQuery(range_control).rangeControl();
		}

		this._$overlay_body.scrollTop(Math.max(this._$overlay_body.scrollTop(),
			this._form.scrollHeight - this._$overlay_body.height()
		));

		this._initDataSetSortable();
		this._updateForm();

		this.registerUpdateEvent();
	}

	_cloneDataset() {
		const dataset = this._getOpenedDataset();

		this._addDataset(dataset.dataset.type);

		const cloned_dataset = this._getOpenedDataset();

		if (dataset.dataset.type == <?= CWidgetFieldDataSet::DATASET_TYPE_SINGLE_ITEM ?>) {
			for (const row of dataset.querySelectorAll('.single-item-table-row')) {
				this._addSingleItem({
					itemid: row.querySelector(`[name$='[itemids][]']`).value,
					reference: row.querySelector(`[name$='[references][]']`).value,
					name: row.querySelector('.table-col-name a').textContent
				});
			}

			this._initSingleItemSortable(cloned_dataset);
		}
		else if (dataset.dataset.type == <?= CWidgetFieldDataSet::DATASET_TYPE_FORMULA ?>) {
			// The generic name-copy loop below only handles input.type === 'text',
			// so copy the textarea explicitly.
			cloned_dataset.querySelector('.js-formula-expression').value =
				dataset.querySelector('.js-formula-expression').value;

			if (this._templateid === null) {
				jQuery('.js-hosts-multiselect', cloned_dataset).multiSelect('addData',
					jQuery('.js-hosts-multiselect', dataset).multiSelect('getData')
				);

				// Host groups: same rule as pattern - carry only plain group
				// ids; a widget reference isn't cloneable (see comment on the
				// pattern branch below).
				const g_src = jQuery('.js-groupids-multiselect', dataset)
					.multiSelect('getData')
					.filter(e => /^\d+$/.test(String(e.id)));

				if (g_src.length) {
					jQuery('.js-groupids-multiselect', cloned_dataset).multiSelect('addData', g_src);
				}
			}
		}
		else {
			if (this._templateid === null) {
				jQuery('.js-hosts-multiselect', cloned_dataset).multiSelect('addData',
					jQuery('.js-hosts-multiselect', dataset).multiSelect('getData')
				);

				// Host groups: only carry plain group ids across. A widget
				// reference (id like 'ABCDE._hostgroupids') can't be seeded on
				// the clone without reaching into CWidgetFieldMultiselect's
				// private state, so - same as Override host - it isn't cloned.
				const g_src = jQuery('.js-groupids-multiselect', dataset)
					.multiSelect('getData')
					.filter(e => /^\d+$/.test(String(e.id)));

				if (g_src.length) {
					jQuery('.js-groupids-multiselect', cloned_dataset).multiSelect('addData', g_src);
				}
			}

			jQuery('.js-items-multiselect', cloned_dataset).multiSelect('addData',
				jQuery('.js-items-multiselect', dataset).multiSelect('getData')
			);
		}

		// Host tags: copy row-by-row (by position, not by name - source
		// row indices may be sparse after removes). Grow the clone's table
		// to match, then copy tag/operator/value per row. The generic
		// name-copy loop below then skips host_tags names.
		const src_tag_rows = dataset.querySelectorAll('.dataset-host-tags-table .form_row');
		const dst_tag_table = cloned_dataset.querySelector('.dataset-host-tags-table');

		if (dst_tag_table && src_tag_rows.length) {
			const dr = jQuery(dst_tag_table).data('dynamicRows');
			for (let i = dst_tag_table.querySelectorAll('.form_row').length; i < src_tag_rows.length; i++) {
				dr.addRows([{}]);
			}
			const dst_tag_rows = dst_tag_table.querySelectorAll('.form_row');
			src_tag_rows.forEach((src_row, i) => {
				const dst_row = dst_tag_rows[i];
				dst_row.querySelector('[name$="[tag]"]').value =
					src_row.querySelector('[name$="[tag]"]').value;
				dst_row.querySelector('[name$="[value]"]').value =
					src_row.querySelector('[name$="[value]"]').value;
				const op = src_row.querySelector('[name$="[operator]"]').value;
				dst_row.querySelector('[name$="[operator]"]').value = op;
				// Let CTagFilterItem re-evaluate the value-box enable state.
				dst_row.querySelector('[name$="[operator]"]').dispatchEvent(new Event('change'));
			});
		}

		for (const input of dataset.querySelectorAll('[name^=ds]')) {
			// host_tags rows are handled positionally above; row indices in
			// source and clone may not line up, so skip them here.
			if (input.name.indexOf('[host_tags]') !== -1) {
				continue;
			}

			const cloned_name = input.name.replace(/([a-z]+\[)\d+(]\[[a-z_]+])/,
				`$1${cloned_dataset.getAttribute('data-set')}$2`
			);

			if (input.tagName.toLowerCase() === 'z-select') {
				cloned_dataset.querySelector(`[name="${cloned_name}"]`).value = input.value;
			}
			else if (input.type === 'text') {
				cloned_dataset.querySelector(`[name="${cloned_name}"]`).value = input.value;

				if (input.classList.contains('<?= CRangeControl::ZBX_STYLE_CLASS ?>')) {
					cloned_dataset.querySelector(`[name="${cloned_name}"]`).dispatchEvent(new Event('change'));
				}
			}
			else if (input.type === 'checkbox' || input.type === 'radio') {
				cloned_dataset.querySelector(`[name="${cloned_name}"][value="${input.value}"]`).checked = input.checked;
			}
		}

		this._updateDatasetLabel(cloned_dataset);
		this._addSumWarning(cloned_dataset);
	}

	_removeDataSet(obj) {
		const dataset_remove = obj.closest('.list-accordion-item');

		dataset_remove.remove();

		if (this.#single_items_sortable.has(dataset_remove)) {
			this.#single_items_sortable.get(dataset_remove).enable(false);
			this.#single_items_sortable.delete(dataset_remove);
		}

		this.updateVariableOrder(jQuery(this._dataset_wrapper), '.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>', 'ds');
		this._updateDatasetsLabel();

		const dataset = this._getOpenedDataset();

		if (dataset !== null) {
			this._updateSingleItemsOrder(dataset);
			this._initSingleItemSortable(dataset);
		}

		this._initDataSetSortable();
		this.onGraphConfigChange();
	}

	_getOpenedDataset() {
		return this._dataset_wrapper.querySelector('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM_OPENED ?>[data-set]');
	}

	_initDataSetSortable() {
		if (this._sortable_data_set === undefined) {
			this._sortable_data_set = new CSortable(document.querySelector('#data_sets'), {
				selector_handle: '.js-main-drag-icon, .js-dataset-label'
			});

			this._sortable_data_set.on(CSortable.EVENT_SORT, () => {
				this.updateVariableOrder(this._dataset_wrapper, '.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>', 'ds');
				this._updateDatasetsLabel();

				this.registerUpdateEvent();
			});
		}
	}

	_selectItems() {
		if (this._templateid === null) {
			PopUp('popup.generic', {
				srctbl: 'items',
				srcfld1: 'itemid',
				srcfld2: 'name',
				dstfrm: this._form.id,
				numeric: 1,
				writeonly: 1,
				multiselect: 1,
				with_webitems: 1,
				real_hosts: 1,
				resolve_macros: 1
			}, {dialogue_class: 'modal-popup-generic'});
		}
		else {
			PopUp('popup.generic', {
				srctbl: 'items',
				srcfld1: 'itemid',
				srcfld2: 'name',
				dstfrm: this._form.id,
				numeric: 1,
				writeonly: 1,
				multiselect: 1,
				with_webitems: 1,
				hostid: this._templateid,
				hide_host_filter: 1
			}, {dialogue_class: 'modal-popup-generic'});
		}
	}

	_editItem(target) {
		const dataset = this._getOpenedDataset();
		const dataset_index = dataset.getAttribute('data-set');

		const row = target.closest('.single-item-table-row');
		const row_index = row.rowIndex;

		const itemid_input = row.querySelector('input[name$="[itemids][]"]');

		if (itemid_input.value !== '0') {
			const excludeids = [];

			for (const input of dataset.querySelectorAll('.single-item-table-row input[name$="[itemids][]"]')) {
				if (input.value !== '0') {
					excludeids.push(input.value);
				}
			}

			if (this._templateid === null) {
				PopUp('popup.generic', {
					srctbl: 'items',
					srcfld1: 'itemid',
					srcfld2: 'name',
					dstfrm: this._form.id,
					dstfld1: `items_${dataset_index}_${row_index}_itemid`,
					dstfld2: `items_${dataset_index}_${row_index}_name`,
					numeric: 1,
					writeonly: 1,
					with_webitems: 1,
					real_hosts: 1,
					resolve_macros: 1,
					excludeids
				}, {dialogue_class: 'modal-popup-generic'});
			}
			else {
				PopUp('popup.generic', {
					srctbl: 'items',
					srcfld1: 'itemid',
					srcfld2: 'name',
					dstfrm: this._form.id,
					dstfld1: `items_${dataset_index}_${row_index}_itemid`,
					dstfld2: `items_${dataset_index}_${row_index}_name`,
					numeric: 1,
					writeonly: 1,
					with_webitems: 1,
					hostid: this._templateid,
					hide_host_filter: 1,
					excludeids
				}, {dialogue_class: 'modal-popup-generic'});
			}
		}
		else {
			const exclude_typed_references = [];

			for (const input of dataset.querySelectorAll('.single-item-table-row input[name$="[references][]"]')) {
				if (input.value !== '') {
					exclude_typed_references.push(input.value);
				}
			}

			this._selectWidget(row, exclude_typed_references);
		}
	}

	_selectWidget(row = null, exclude_typed_references = []) {
		const widgets = ZABBIX.Dashboard.getReferableWidgets({
			type: CWidgetsData.DATA_TYPE_ITEM_ID,
			widget_context: ZABBIX.Dashboard.getWidgetEditingContext()
		});

		widgets.sort((a, b) => a.getHeaderName().localeCompare(b.getHeaderName()));

		const result = [];

		for (const widget of widgets) {
			const typed_reference = CWidgetBase.createTypedReference({
				reference: widget.getFields().reference,
				type: CWidgetsData.DATA_TYPE_ITEM_ID
			});

			if (exclude_typed_references.includes(typed_reference)) {
				continue;
			}

			result.push({
				id: CWidgetBase.createTypedReference({
					reference: widget.getFields().reference,
					type: CWidgetsData.DATA_TYPE_ITEM_ID
				}),
				name: widget.getHeaderName()
			});
		}

		const popup = new CWidgetSelectPopup(result);

		popup.on('dialogue.submit', (e) => {
			if (row === null) {
				this._addSingleItem({
					reference: e.detail.reference,
					name: e.detail.name
				});
			}
			else {
				const name_col = row.querySelector('.table-col-name');
				const name_col_link = name_col.querySelector('a');
				const references_input = row.querySelector('input[name$="[references][]"]');

				name_col.classList.remove('unavailable-widget');
				name_col_link.textContent = e.detail.name;
				references_input.value = e.detail.reference;
			}
		});
	}

	_addSingleItem({itemid = '0', reference = '', name} = {}) {
		const dataset = this._getOpenedDataset();
		const dataset_index = dataset.getAttribute('data-set');

		const items_tbody = dataset.querySelector('.single-item-table tbody');

		if (itemid !== '0') {
			if (items_tbody.querySelector(`input[name$="[itemids][]"][value="${itemid}"]`) !== null) {
				return;
			}
		}
		else {
			if (items_tbody.querySelector(`input[name$="[references][]"][value="${reference}"]`) !== null) {
				return;
			}
		}

		const items_new_index = items_tbody.rows.length + 1;

		const template = new Template(jQuery('#dataset-item-row-tmpl').html());

		const row = template.evaluateToElement({
			dsNum: dataset_index,
			rowNum: items_new_index,
			itemid,
			reference,
			name
		});

		if (itemid === '0') {
			row.querySelector('.table-col-name .reference-hint').classList.remove(ZBX_STYLE_DISPLAY_NONE);
		}

		items_tbody.appendChild(row);

		const used_colors = [];

		for (const color_picker of this._form.querySelectorAll(`.${ZBX_STYLE_COLOR_PICKER}`)) {
			if (color_picker.color !== '') {
				used_colors.push(color_picker.color);
			}
		}

		row.querySelector(`.${ZBX_STYLE_COLOR_PICKER}`).color = colorPalette.getNextColor(used_colors);

		this.registerUpdateEvent();
	}

	_removeSingleItem(element) {
		element.closest('.single-item-table-row').remove();

		const dataset = this._getOpenedDataset();

		this._updateSingleItemsOrder(dataset);
		this._initSingleItemSortable(dataset);

		this.registerUpdateEvent();
	}

	_initSingleItemSortable(dataset) {
		const rows_container = dataset.querySelector('.single-item-table tbody');

		if (rows_container === null) {
			return;
		}

		if (this.#single_items_sortable.has(dataset)) {
			return;
		}

		const sortable = new CSortable(rows_container, {
			selector_handle: '.table-col-handle'
		});

		sortable.on(CSortable.EVENT_SORT, () => {
			this._updateSingleItemsOrder(dataset);

			this.registerUpdateEvent();
		});

		this.#single_items_sortable.set(dataset, sortable);
	}

	_updateSingleItemsReferences() {
		const widgets = ZABBIX.Dashboard
			.getReferableWidgets({
				type: CWidgetsData.DATA_TYPE_ITEM_ID,
				widget_context: ZABBIX.Dashboard.getWidgetEditingContext()
			})
			.reduce((map, widget) => map.set(widget.getFields().reference, widget.getHeaderName()), new Map());

		for (const dataset of this._dataset_wrapper.querySelectorAll('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>')) {
			for (const row of dataset.querySelectorAll('.single-item-table-row')) {
				const itemid_input = row.querySelector('input[name$="[itemids][]"]');
				const reference_input = row.querySelector('input[name$="[references][]"]');

				if (itemid_input.value !== '0') {
					continue;
				}

				const name_col = row.querySelector('.table-col-name');
				const name_col_link = name_col.querySelector('a');
				const name_col_hint = name_col.querySelector('.reference-hint');

				const {reference} = CWidgetBase.parseTypedReference(reference_input.value);

				if (reference !== '') {
					name_col_link.textContent = widgets.get(reference);
				}
				else {
					name_col.classList.add('unavailable-widget');
					name_col_link.textContent = <?= json_encode(_('Unavailable widget')) ?>;
				}

				name_col_hint.classList.remove(ZBX_STYLE_DISPLAY_NONE);
			}
		}
	}

	_updateSingleItemsOrder(dataset) {
		const dataset_index = dataset.getAttribute('data-set');

		for (const row of dataset.querySelectorAll('.single-item-table-row')) {
			const prefix = `items_${dataset_index}_${row.rowIndex}`;

			row.querySelector('.table-col-no span').textContent = `${row.rowIndex}:`;
			row.querySelector('.table-col-name a').id = `${prefix}_name`;
			row.querySelector('.table-col-action input[name$="[itemids][]"]').id = `${prefix}_itemid`;
			row.querySelector('.table-col-action input[name$="[references][]"]').id = `${prefix}_reference`;
		}
	}

	_updateForm() {
		const axes_used = {<?= GRAPH_YAXIS_SIDE_LEFT ?>: 0, <?= GRAPH_YAXIS_SIDE_RIGHT ?>: 0};

		for (const element of this._form.querySelectorAll('[type=radio], [type=hidden]')) {
			if (element.name.match(/ds\[\d+]\[axisy]/) && element.checked) {
				axes_used[element.value]++;
			}
		}

		for (const element of this._form.querySelectorAll('[type=hidden]')) {
			if (element.name.match(/or\[\d+]\[axisy]/)) {
				axes_used[element.value]++;
			}
		}

		const dataset = this._getOpenedDataset();

		if (dataset !== null) {
			this._updateDatasetLabel(dataset);
			this._addSumWarning(dataset);

			const dataset_index = dataset.getAttribute('data-set');
			const is_formula = dataset.dataset.type == '<?= CWidgetFieldDataSet::DATASET_TYPE_FORMULA ?>';

			const draw_type = dataset.querySelector(`[name="ds[${dataset_index}][type]"]:checked`);
			const is_stacked = dataset.querySelector(`[type=checkbox][name="ds[${dataset_index}][stacked]"]`).checked;

			// Data set tab.
			const aggregate_function_select = dataset.querySelector(`[name="ds[${dataset_index}][aggregate_function]"]`);
			const approximation_select = dataset.querySelector(`[name="ds[${dataset_index}][approximation]"]`);

			// A Formula dataset renders exactly one computed metric; the
			// expression itself is the aggregation. Hide the body rows that
			// have no effect on it so the form doesn't advertise controls that
			// silently do nothing.
			for (const el of [
				dataset.querySelector(`[type=checkbox][name="ds[${dataset_index}][stacked]"]`),
				aggregate_function_select,
				dataset.querySelector(`[name="ds[${dataset_index}][aggregate_interval]"]`),
				dataset.querySelector(`[name="ds[${dataset_index}][aggregate_grouping]"]`),
				approximation_select
			]) {
				if (el === null) continue;

				const ff = el.closest('.form-field');
				const lbl = (ff !== null && ff.previousElementSibling !== null
					&& ff.previousElementSibling.tagName === 'LABEL')
					? ff.previousElementSibling : null;

				if (ff !== null) ff.classList.toggle('<?= ZBX_STYLE_DISPLAY_NONE ?>', is_formula);
				if (lbl !== null) lbl.classList.toggle('<?= ZBX_STYLE_DISPLAY_NONE ?>', is_formula);
			}

			if (is_formula) {
				// Keep the underlying values at their neutral defaults so the
				// (still-present but hidden) controls don't leak state into a
				// clone or into the aggregation-enabled scan below.
				aggregate_function_select.value = <?= AGGREGATE_NONE ?>;
			}

			let stacked_enabled = true;
			let width_enabled = true;
			let pointsize_enabled = true;
			let fill_enabled = true;
			let missingdata_enabled = true;
			let aggregate_none_enabled = true;
			let approximation_all_enabled = true;

			switch (draw_type.value) {
				case '<?= SVG_GRAPH_TYPE_LINE ?>':
					pointsize_enabled = false;
					if (is_stacked) {
						approximation_all_enabled = false;
					}
					break;

				case '<?= SVG_GRAPH_TYPE_POINTS ?>':
					stacked_enabled = false;
					width_enabled = false;
					fill_enabled = false;
					missingdata_enabled = false;
					approximation_all_enabled = false;
					break;

				case '<?= SVG_GRAPH_TYPE_STAIRCASE ?>':
					pointsize_enabled = false;
					approximation_all_enabled = false;
					break;

				case '<?= SVG_GRAPH_TYPE_BAR ?>':
					width_enabled = false;
					pointsize_enabled = false;
					fill_enabled = false;
					missingdata_enabled = false;

					if (is_stacked) {
						aggregate_none_enabled = false;
					}

					approximation_all_enabled = false;
					break;
			}

			if (is_formula) {
				stacked_enabled = false;
			}

			dataset.querySelector(`[type=checkbox][name="ds[${dataset_index}][stacked]"]`).disabled = !stacked_enabled;

			jQuery(`[name="ds[${dataset_index}][width]"]`, dataset).rangeControl(width_enabled ? 'enable' : 'disable');

			jQuery(`[name="ds[${dataset_index}][pointsize]"]`, dataset).rangeControl(
				pointsize_enabled ? 'enable' : 'disable'
			);

			jQuery(`[name="ds[${dataset_index}][fill]"]`, dataset).rangeControl(fill_enabled ? 'enable' : 'disable');

			for (const element of dataset.querySelectorAll(`[name="ds[${dataset_index}][missingdatafunc]"]`)) {
				element.disabled = !missingdata_enabled;
			}

			aggregate_function_select.getOptionByValue(<?= AGGREGATE_NONE ?>).disabled = !aggregate_none_enabled;
			if (!aggregate_none_enabled && aggregate_function_select.value == <?= AGGREGATE_NONE ?>) {
				aggregate_function_select.value = <?= AGGREGATE_AVG ?>;
			}

			const aggregation_enabled = aggregate_function_select.value != <?= AGGREGATE_NONE ?>;

			dataset.querySelector(`[name="ds[${dataset_index}][aggregate_interval]"]`).disabled = !aggregation_enabled;

			for (const element of dataset.querySelectorAll(`[name="ds[${dataset_index}][aggregate_grouping]"]`)) {
				element.disabled = !aggregation_enabled;
			}

			approximation_select.getOptionByValue(<?= APPROXIMATION_ALL ?>).disabled = !approximation_all_enabled;
			if (!approximation_all_enabled && approximation_select.value == <?= APPROXIMATION_ALL ?>) {
				approximation_select.value = <?= APPROXIMATION_AVG ?>;
			}
		}

		const all_datasets = this._dataset_wrapper.querySelectorAll('.<?= ZBX_STYLE_LIST_ACCORDION_ITEM ?>');

		this._any_ds_aggregation_function_enabled = false;

		for (const ds of all_datasets) {
			const ds_index = ds.getAttribute('data-set');
			const aggregate_function_select = ds.querySelector(`[name="ds[${ds_index}][aggregate_function]"]`);

			if (aggregate_function_select.value != <?= AGGREGATE_NONE ?>) {
				this._any_ds_aggregation_function_enabled = true;
				break;
			}
		}

		const percentile_left_checkbox = document.getElementById('percentile_left');
		percentile_left_checkbox.disabled = !axes_used[<?= GRAPH_YAXIS_SIDE_LEFT ?>];

		document.getElementById('percentile_left_value').disabled = !percentile_left_checkbox.checked
			|| !axes_used[<?= GRAPH_YAXIS_SIDE_LEFT ?>];

		const percentile_right_checkbox = document.getElementById('percentile_right');
		percentile_right_checkbox.disabled = !axes_used[<?= GRAPH_YAXIS_SIDE_RIGHT ?>];

		document.getElementById('percentile_right_value').disabled = !percentile_right_checkbox.checked
			|| !axes_used[<?= GRAPH_YAXIS_SIDE_RIGHT ?>];

		const lefty_checkbox = document.getElementById('lefty');
		lefty_checkbox.disabled = !axes_used[<?= GRAPH_YAXIS_SIDE_LEFT ?>];

		const lefty_on = !lefty_checkbox.disabled && lefty_checkbox.checked;

		if (lefty_checkbox.disabled) {
			lefty_checkbox.checked = true;
		}

		for (const element of document.querySelectorAll(
			'#lefty_scale, #lefty_min, #lefty_max, #lefty_units, #lefty_unsigned'
		)) {
			element.disabled = !lefty_on;
		}

		document.getElementById('lefty_static_units').disabled = !lefty_on
			|| document.getElementById('lefty_units').value != <?= SVG_GRAPH_AXIS_UNITS_STATIC ?>;

		const righty_checkbox = document.getElementById('righty');
		righty_checkbox.disabled = !axes_used[<?= GRAPH_YAXIS_SIDE_RIGHT ?>];

		const righty_on = !righty_checkbox.disabled && righty_checkbox.checked;

		if (righty_checkbox.disabled) {
			righty_checkbox.checked = true;
		}

		for (const element of document.querySelectorAll(
			'#righty_scale, #righty_min, #righty_max, #righty_units, #righty_unsigned'
		)) {
			element.disabled = !righty_on;
		}

		document.getElementById('righty_static_units').disabled = !righty_on
			|| document.getElementById('righty_units').value != <?= SVG_GRAPH_AXIS_UNITS_STATIC ?>;

		const show_legend = document.getElementById('legend').checked;

		const legend_stats_wrap = document.getElementById('legend-stat-cols');
		const legend_statistic_on = legend_stats_wrap.querySelector('.legend-stat-col-row') !== null;

		const legend_position_right =
			document.querySelector('[name=legend_position]:checked')?.value === '<?= WidgetForm::LEGEND_POSITION_RIGHT ?>';
		for (const input of this._form.querySelectorAll('[name=legend_position]')) {
			input.disabled = !show_legend;
		}

		legend_stats_wrap.classList.toggle('disabled', !show_legend);
		for (const el of legend_stats_wrap.querySelectorAll('button, z-select, input')) {
			el.disabled = !show_legend;
		}

		// Rate-total options only matter while a "total" column is selected.
		const total_selected = legend_stats_wrap.querySelector(
			'.legend-stat-col-row[data-stat="<?= CWidgetFieldLegendStats::STAT_TOTAL ?>"]'
		) !== null;
		for (const input of this._form.querySelectorAll('[name=legend_stat_rate_base]')) {
			input.disabled = !show_legend || !total_selected;
		}
		document.getElementById('legend_stat_rate_coverage').disabled = !show_legend || !total_selected;

		document.getElementById('legend_aggregation').disabled = !show_legend
			|| !this._any_ds_aggregation_function_enabled;

		for (const input of this._form.querySelectorAll('[name=legend_lines_mode]')) {
			input.disabled = !show_legend || legend_position_right;
		}

		// Width (%) only applies to the right-placed legend; rows/columns only
		// apply to the bottom-placed legend (a right-side legend fills the full
		// widget height and scrolls).
		jQuery('#legend_width_pct').rangeControl(show_legend && legend_position_right ? 'enable' : 'disable');
		jQuery('#legend_lines').rangeControl(show_legend && !legend_position_right ? 'enable' : 'disable');
		jQuery('#legend_columns').rangeControl(
			show_legend && !legend_statistic_on && !legend_position_right ? 'enable' : 'disable'
		);

		document.querySelector('[for=legend_lines]')
			.textContent = document.querySelector('[name=legend_lines_mode]:checked').value === '1'
				? <?= json_encode(_('Maximum number of rows')) ?>
				: <?= json_encode(_('Number of rows')) ?>;

		document.getElementById('tabs').dispatchEvent(new Event(TAB_INDICATOR_UPDATE_EVENT));
	}
};
