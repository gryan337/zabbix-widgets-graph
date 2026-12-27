<?php declare(strict_types = 0);

namespace Modules\RMESvgGraph\Includes;

use CDiv,
	CSpan;

/**
 * Fork provenance: upstream baseline ui/widgets/svggraph/includes/
 * CSvgGraphLegend.php (Zabbix 7.4.15). KEPT as a fork (not replaced by the
 * stock class) because it is a feature layer, not a rename: setPosition() and
 * the right-side legend layout (svg-graph-legend-right, full-height scroll)
 * do not exist in stock 7.4.x, and the helper chains ->setPosition()
 * unconditionally. Other delta: parallel *-rme CSS classes alongside the
 * stock ones so module styling cannot collide with the stock widget's.
 *
 * Considered and rejected: extending the stock class with just the position
 * layer - its state ($legend_items, show_statistic, line/column counts) is
 * private to the stock class, so an extends-shape would need reflection;
 * the full copy is the lower-risk form.
 */
class RMECSvgGraphLegend extends CDiv {

	// Legend single line height is 18px. Value should be synchronized with $svg-legend-line-height in scss.
	private const LINE_HEIGHT = 18;

	private const ZBX_STYLE_CLASS = 'svg-graph-legend';
	private const ZBX_STYLE_SUPP_CLASS = 'svg-graph-legend-rme';

	private const ZBX_STYLE_GRAPH_LEGEND_STATISTIC = 'svg-graph-legend-statistic';
	private const ZBX_STYLE_GRAPH_SUPP_LEGEND_STATISTIC = 'svg-graph-legend-statistic-rme';
	private const ZBX_STYLE_GRAPH_LEGEND_HEADER = 'svg-graph-legend-header';
	private const ZBX_STYLE_GRAPH_SUPP_LEGEND_HEADER = 'svg-graph-legend-header-rme';
	private const ZBX_STYLE_GRAPH_LEGEND_ITEM = 'svg-graph-legend-item';
	private const ZBX_STYLE_GRAPH_SUPP_LEGEND_ITEM = 'svg-graph-legend-item-rme';
	private const ZBX_STYLE_GRAPH_LEGEND_NO_DATA = 'svg-graph-legend-no-data';
	private const ZBX_STYLE_GRAPH_LEGEND_VALUE = 'svg-graph-legend-value';

	private array $legend_items;

	// Ordered statistic column header labels (empty = plain legend).
	private array $stat_headers = [];

	private int $columns_count = 0;
	private int $lines_count = 0;
	private int $lines_mode = 0;
	private bool $show_statistic = false;

	// WidgetForm::LEGEND_POSITION_BOTTOM by default.
	private int $position = WidgetForm::LEGEND_POSITION_BOTTOM;

	/**
	 * @param array  $legend_items
	 * @param string $legend_items[]['name']
	 * @param string $legend_items[]['color']
	 * @param string $legend_items[]['units']
	 * @param string $legend_items[]['min']
	 * @param string $legend_items[]['avg']
	 * @param string $legend_items[]['max']
	 */
	public function __construct(array $legend_items) {
		parent::__construct();

		$this->legend_items = $legend_items;
	}

	public function setColumnsCount(int $columns_count): self {
		$this->columns_count = $columns_count;

		return $this;
	}

	private function getLinesCount(): int {
		if ($this->lines_mode == WidgetForm::LEGEND_LINES_MODE_FIXED) {
			return $this->lines_count;
		}

		return max(WidgetForm::LEGEND_LINES_MIN, min($this->lines_count, $this->show_statistic
			? count($this->legend_items)
			: ceil(count($this->legend_items) / $this->columns_count)
		));
	}

	public function setLinesCount(int $lines_count): self {
		$this->lines_count = $lines_count;

		return $this;
	}

	public function setLinesMode(int $lines_mode): self {
		$this->lines_mode = $lines_mode;

		return $this;
	}

	public function getHeight(): int {
		return ($this->getLinesCount() + ($this->show_statistic ? 1 : 0)) * self::LINE_HEIGHT;
	}

	/**
	 * Configure the statistic columns (ordered header labels). A non-empty
	 * list puts the legend into statistic mode; rows then carry one value
	 * cell per header (item 'stats': [value, units] per column, null = '-').
	 */
	public function setStatColumns(array $stat_headers): self {
		$this->stat_headers = array_values($stat_headers);
		$this->show_statistic = $this->stat_headers !== [];

		return $this;
	}

	/**
	 * Choose legend placement. When RIGHT, the caller is expected to reserve
	 * horizontal space (see CSvgGraphHelper::get()); this class only tags the DOM
	 * so widget.css can lay it out beside the SVG and let it fill/scroll the full
	 * widget height instead of being capped at --lines * 18px.
	 */
	public function setPosition(int $position): self {
		$this->position = $position;

		return $this;
	}

	private function draw(): void {
		if ($this->show_statistic) {
			$headers = [
				// Name column header (sortable, like the RME pie chart legend).
				// Core pins the FIRST header to grid column 2; widget.css pins
				// this one back onto the name column.
				(new CDiv(_('Name')))
					->addClass(self::ZBX_STYLE_GRAPH_LEGEND_HEADER)
					->addClass(self::ZBX_STYLE_GRAPH_SUPP_LEGEND_HEADER)
					->addClass('svg-graph-legend-header-name')
			];

			foreach ($this->stat_headers as $label) {
				$headers[] = (new CDiv($label))
					->addClass(self::ZBX_STYLE_GRAPH_LEGEND_HEADER)
					->addClass(self::ZBX_STYLE_GRAPH_SUPP_LEGEND_HEADER);
			}

			$this->addItem($headers);
		}

		foreach ($this->legend_items as $item) {
			// border-color is for legend element ::before pseudo element.
			$this->addItem(
				(new CDiv(new CSpan($item['name'])))
					->addClass(self::ZBX_STYLE_GRAPH_LEGEND_ITEM)
					->addClass(self::ZBX_STYLE_GRAPH_SUPP_LEGEND_ITEM)
					->setAttribute('style', '--color: '.$item['color'])
			);

			if (!$this->show_statistic) {
				continue;
			}

			if (array_key_exists('stats', $item)) {
				$cells = [];

				foreach ($item['stats'] as $cell) {
					$cells[] = (new CDiv($cell === null
						? '-'
						: convertUnits([
							'value' => $cell[0],
							'units' => $cell[1],
							'convert' => ITEM_CONVERT_NO_UNITS
						])
					))->addClass(self::ZBX_STYLE_GRAPH_LEGEND_VALUE);
				}

				$this->addItem($cells);
			}
			else {
				$this->addItem(
					(new CDiv('['._('no data').']'))->addClass(self::ZBX_STYLE_GRAPH_LEGEND_NO_DATA)
				);
			}
		}
	}

	public function toString($destroy = true): string {
		$this
			->addClass(self::ZBX_STYLE_CLASS)
			->addClass(self::ZBX_STYLE_SUPP_CLASS)
			->addClass($this->show_statistic ? self::ZBX_STYLE_GRAPH_LEGEND_STATISTIC : null)
			->addClass($this->show_statistic ? self::ZBX_STYLE_GRAPH_SUPP_LEGEND_STATISTIC : null);

		if ($this->position == WidgetForm::LEGEND_POSITION_RIGHT) {
			// Side legend - full height, single column, scrolls; width comes
			// from the flex layout (widget.css .legend-position-right).
			$this->addClass('svg-graph-legend-right');
		}
		else {
			$this->addStyle('--lines: '.($this->getLinesCount() + ($this->show_statistic ? 1 : 0)).';');

			if (!$this->show_statistic) {
				$this->addStyle('--columns: '.min($this->columns_count, count($this->legend_items)).';');
			}
		}

		if ($this->show_statistic) {
			// Consumed by widget.css: grid-template-columns with one
			// max-content track per configured statistic column.
			$this->addStyle('--rme-stat-cols: '.count($this->stat_headers).';');
		}

		$this->draw();

		return parent::toString($destroy);
	}
}
