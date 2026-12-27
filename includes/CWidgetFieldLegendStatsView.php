<?php declare(strict_types = 0);


namespace Modules\RMESvgGraph\Includes;

use CButtonIcon,
	CDiv,
	CList,
	CListItem,
	CSelect,
	CSelectOption,
	CSpan,
	CVar,
	CWidgetFieldView;

class CWidgetFieldLegendStatsView extends CWidgetFieldView {

	public function __construct(CWidgetFieldLegendStats $field) {
		$this->field = $field;
	}

	public function getView(): CDiv {
		$list = (new CList())
			->addClass('legend-stat-cols-list')
			->setAttribute('aria-label', _('Statistics columns, drag to reorder'));

		foreach ($this->field->getValue() as $index => $stat) {
			$list->addItem($this->getRow($index, $stat));
		}

		$select = (new CSelect('legend_stat_add'))
			->setId('legend-stat-add')
			->setFocusableElementId('legend-stat-add-focusable')
			->setAttribute('aria-label', _('Add statistics column'))
			->addOption(new CSelectOption(-1, _('Add column')))
			->setValue(-1);

		foreach (CWidgetFieldLegendStats::getPickerLabels() as $stat => $label) {
			$select->addOption(new CSelectOption($stat, $label));
		}

		return (new CDiv([$list, $select]))->setId('legend-stat-cols');
	}

	private function getRow(int $index, int $stat): CListItem {
		$labels = CWidgetFieldLegendStats::getPickerLabels();

		return (new CListItem([
			(new CDiv())->addClass(ZBX_STYLE_DRAG_ICON),
			(new CSpan($labels[$stat] ?? $stat))->addClass('legend-stat-col-label'),
			new CVar($this->field->getName().'['.$index.']', $stat),
			(new CButtonIcon(ZBX_ICON_REMOVE_SMALLER, _('Remove')))->addClass('js-remove')
		]))
			->addClass('legend-stat-col-row')
			->setAttribute('data-stat', $stat);
	}

	public function getJavaScript(): string {
		return '
			(() => {
				const wrap = document.getElementById("legend-stat-cols");
				const list = wrap.querySelector(".legend-stat-cols-list");
				const select = document.getElementById("legend-stat-add");
				const field_name = '.json_encode($this->field->getName()).';
				const labels = '.json_encode(CWidgetFieldLegendStats::getPickerLabels()).';
				const max_columns = '.CWidgetFieldLegendStats::MAX_COLUMNS.';

				const rows = () => [...list.querySelectorAll(".legend-stat-col-row")];

				const refresh = () => {
					const used = new Set(rows().map(li => li.dataset.stat));

					rows().forEach((li, i) => {
						li.querySelector("input[type=hidden]").name = field_name + "[" + i + "]";
					});

					for (const value of Object.keys(labels)) {
						const option = select.getOptionByValue(value);
						if (option) {
							option.hidden = used.has(value);
						}
					}

					select.style.display = rows().length >= max_columns ? "none" : "";
				};

				const addRow = stat => {
					const li = document.createElement("li");
					li.className = "legend-stat-col-row";
					li.dataset.stat = stat;

					const drag = document.createElement("div");
					drag.className = "'.ZBX_STYLE_DRAG_ICON.'";

					const label = document.createElement("span");
					label.className = "legend-stat-col-label";
					label.textContent = labels[stat];

					const input = document.createElement("input");
					input.type = "hidden";
					input.value = stat;

					const remove = document.createElement("button");
					remove.type = "button";
					remove.className = "'.ZBX_STYLE_BTN_ICON.' '.ZBX_ICON_REMOVE_SMALLER.' js-remove";
					remove.setAttribute("aria-label", '.json_encode(_('Remove')).');

					li.append(drag, label, input, remove);
					list.appendChild(li);
				};

				select.addEventListener("change", () => {
					const value = select.value;
					if (value !== "-1" && !list.querySelector(`.legend-stat-col-row[data-stat="${value}"]`)) {
						addRow(value);
					}
					if (value !== "-1") {
						select.value = "-1";
						refresh();
						widget_form.onGraphConfigChange();
					}
				});

				list.addEventListener("click", e => {
					const btn = e.target.closest(".js-remove");
					if (btn) {
						btn.closest(".legend-stat-col-row").remove();
						refresh();
						widget_form.onGraphConfigChange();
					}
				});

				// Core drag-to-reorder mechanism (CSortable + drag-icon handle,
				// the same pair dashboard tabs and dynamicRows lists use).
				const sortable = new CSortable(list, {
					selector_handle: ".'.ZBX_STYLE_DRAG_ICON.'"
				});
				sortable.on(CSortable.EVENT_SORT, () => {
					refresh();
					widget_form.onGraphConfigChange();
				});

				refresh();
			})();
		';
	}
}
