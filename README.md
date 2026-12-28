# RME Svg Graph

**RME Graph** is an enhanced Graph (SVG) widget for Zabbix 7.4 and 8.0 dashboards. It starts from the stock Graph widget and adds features that make data exploration easier and more flexible. It installs as its own widget type, so the stock **Graph** widget is left untouched.

[See the video demonstration!](https://www.youtube.com/watch?v=RD2ubhf-Vas)

**Contents:** [Install](#-installation) · [Data Sets](#-data-sets) · [Formulas](#-formula-data-sets) · [Aggregation](#-aggregation) · [Display Menu](#-display-menu) · [Legend](#-interactive-legend) · [Tooltip and Zoom](#-tooltip-and-zoom) · [Display Options](#%EF%B8%8F-display-options) · [Linking Widgets](#-linking-widgets) · [Roadmap](#-project-roadmap)

---

## 📦 Installation

1. Copy the `zabbix-widgets-graph` folder into `ui/modules/` in your Zabbix frontend.
2. Go to **Administration → General → Modules** and click **Scan directory**.
3. Find **RME Graph** and click **Enable**.

Then edit a dashboard, click **Add widget**, pick **RME Graph** as the type, and configure at least one data set.

Draw type, stacking, the **Axes**, **Problems** and **Overrides** tabs, and other familiar settings work as they do in the stock widget. This guide covers what's different.

---

## 🧩 Data Sets

There are three kinds. Click the arrow next to **Add new data set** to choose one.

| Type | Use it to |
|---|---|
| **Pattern** (default) | Find items by host and item patterns |
| **Item list** | Pick exact items, or receive them from another widget |
| **Formula** | Plot a calculated expression |

### Finding items

- **Match by key.** Type `key=app.metric[*]` in **Item patterns** to match on item key instead of name. This helps when names vary between hosts but keys don't.
- **Narrow by tags.** Filter with **Host tags** and **Item tags**.
- **Override host.** Point a single data set at the Dashboard host or another widget. It replaces that data set's host groups, patterns and tags.
- **Item filter.** Show only the items that also appear in another widget's selection. Filter by item IDs, or by the broadcast items' tags. Turn on **Item filter required** to draw nothing until a selection exists.

⚠️ *A pattern data set stays empty until it has at least one host group, host pattern or host tag.*

### Shaping values

- **Multiplier** scales every value in a data set.

  | From | To | Multiplier |
  |---|---|---|
  | bytes/s | bits/s | `8` |
  | 0–1 fraction | percent | `100` |
  | bits/s | total bytes per day | `10800` (with a `1d` interval and `avg` or `sumOfAvg`) |
  | packets per interval (`sum`, `1h`) | packets/s | `0.0002777` |
  | packets/s | total packets per day | `86400` |

- **Invert values** mirrors a data set below the axis, which is ideal for in vs. out traffic. Pair it with the **Unsigned** axis option (Axes tab) so the labels read as positive numbers. Both are Zabbix 8.0 features, brought into this custom widget.

<details>
<summary>Invert values: the fine print</summary>

- Only the drawing flips. The tooltip, legend stats, View data and exports keep the real sign.
- Trigger lines from an inverted series draw at the mirrored level and are labeled "(inverted)".
- Threshold coloring is ignored on inverted data sets.
- Percentile lines are computed over the drawn (mirrored) series.
- An axis minimum of `0` hides an inverted series entirely.
- **Unsigned** changes labels only. On an axis that crosses zero, the numbers repeat (4, 2, 0, 2, 4).
- If the browser has no client render payload (rare), hover labels show the negative values.

</details>

### Macros in labels

Use **Data set label** to control how metrics appear in the legend. It supports `{HOST.NAME}`, `{ITEM.NAME}`, `{ITEM.KEY}`, user macros and macro functions.

- `{ITEM.NAME}` shows only the metric name.
- This shows `MyProcess` instead of `CPU Usage - MyProcess`:

  ```text
  {{ITEM.NAME}.regrepl("CPU Usage - ", "")}
  ```

Without a label, metrics are named by item, with a `host: ` prefix when the graph spans more than one host. **Host names in labels** (Displaying options) can force the prefix on or off. It isn't available on template dashboards.

See [Zabbix Macro Functions Documentation](https://www.zabbix.com/documentation/7.4/en/manual/config/macros/macro_functions) for more.

---

## 🧮 Formula Data Sets

Write a Zabbix calculated-item expression and plot the result as a line, without creating a calculated item.
This feature strictly follows Zabbix' expression parsing rules, so syntax should be familiar.

```text
# This host's share of the group total
100 * last(//app.rate[in]) / sum(last_foreach(/*/app.rate[in]))

# One graph line as a percentage of another
100 * {$DS1} / {$DS0}
```

- `//key` means the **Override host** specified in the configuration form (another widget or the dashboard itself).
- `/*/key` means every host in the formula's host groups and host patterns specified. If the formula has no `//`, an Override host narrows this to that host.
- `{$DS0}`, `{$DS1}`, … reuse lines from other data sets, counted from zero. A formula can only reference another formula that sits above it as they are processed in index order.

Set **Units** to label the result, and **Bucket interval** to snap it to fixed steps. A useful trick is to add `trendavg(//key, 1h:now/h-1w)` as a last-week baseline next to the live line. However, the graph display menu (detailed below) gives specific **Compare** lines dynamically from the graph panel.

<details>
<summary>Formula language quick reference</summary>

| Area | Supported |
|---|---|
| Operators | `+ - * /`, `= <> < <= > >=`, `and or not`, numbers with suffixes |
| Per-item lists | `last_foreach`, `avg_foreach`, `min_foreach`, `max_foreach` |
| Reducing a list | `sum`, `avg`, `min`, `max`, `count`, `stddevpop`, … |
| History | `last`, `avg`, `min`, `change`, `rate`, `percentile`, `nodata`, `item_count`, `countunique`, `count`, `find`, `changecount` |
| Trends | `trendavg`, `trendmin`, `trendmax`, `trendsum`, `trendcount` |
| Prediction | `forecast`, `timeleft` |
| Baselines | `baselinewma`, `baselinedev` |
| Other | `in()`, user macros, time shifts such as `avg(..., 1h:now-1d)` |

**Filtering queries**

Add `?[group="..." and tag="name:value"]` to narrow by host group and tag. The full calculated-item filter grammar works. Filters apply *after* the per-query item limit, so narrow the data set scope if a wide query draws fewer lines than expected. A filter that only excludes can't scope an otherwise unbounded `/*/` query.

**Accuracy**

History functions work on the graph's display buckets, not raw samples.

- For exact values, set **Bucket interval** to the item's collection interval. This matters most for counts, `rate`, `forecast` and `timeleft`.
- `rate` needs at least two samples per window. Use a window that is a whole multiple of the collection interval.
- `_foreach` functions only see values inside the graph's time range.
- On trend-only data, the grid floors to 1h.
- Without a bucket interval, time-shifted data sets draw on a fine fixed grid of about one pixel per step.

**Text items**

`count`, `countunique`, `find`, `change`, `changecount`, `nodata` and `item_count` work on text and log items, using `like`, `regexp`, `iregexp`, `eq` or `ne`:

```text
count(/host/text.item, 1h, "regexp", "timeout|refused")
```

Scans read up to 50,000 of the newest values per item and warn you if they hit the cap. Text can also be tested with `in()`, `=` and `<>`, but not used in arithmetic.

**Behavior worth knowing**

- `forecast` and `timeleft` use the server's fit types and modes. A failed fit, or a threshold that's never reached, draws a gap with an explanation.
- Baselines use trends data and the server's timezone. Seasons without data are skipped.
- `trend*` time-shift rounding is UTC-based, so every viewer sees the same line.
- User macros use the followed host's value when the data set has one, and the global value otherwise.
- Unsupported functions and undefined macros produce a visible error.

</details>

---

## 🔄 Aggregation

### Grouping

Set **Aggregate** on a data set to:

- **Each item** for one line per item.
- **Item name** for one line per resolved label. Combine it with label macros for powerful custom grouping, such as one line per process across all hosts.
- **Data set** for a single line.

![Aggregation Example](./screenshots/AggregateByItem.png)

### Added functions

| Function | What it does |
|---|---|
| `sumOfAvg` | Adds rate metrics (bps, packets/s) correctly, where standard `sum` overshoots |
| `itemCount` | Counts the number of items |
| `p95` / `p99` | Percentiles over time |

⚠️ *Percentiles need raw history. Parts of the window backed by trends are skipped, and the widget header says so. When several items are combined into one line, you see the highest of their percentiles. Use **Item name** grouping for exact per-series values.*

---

## 🎛 Display Menu

A button in the widget header lets you change how the graph looks **without editing the widget**. Pick your options, then press **Apply**. **Cancel** discards them and **Reset** brings back the configured defaults.

| Control | What you can do |
|---|---|
| **View** | Switch between the default view, sum, avg, min, max, or each metric |
| **Interval** | Set the aggregation bucket: Auto, `1m` to `1y`, or custom |
| **Compare** | Overlay dashed "ghost" lines from a timeshifted period |
| **Reference line** | Mark a fixed value on the left axis |
| **Overlays** | Add a trend line, an anomaly band (rolling mean ± 2σ), both, or percentile or forecast |
| **Outlier clipping** | Keep one spike from flattening the graph (Mild or Aggressive) |
| **Draw options** | Change draw type and fill strength |
| **Multiplier** | Scale all drawn values, on top of data set multipliers |
| **Axes** | Set linear or logarithmic scale and fixed min/max per side |

Choices last until you reload the page. Enable **Remember runtime view per user** in the widget settings in 'Displaying options' to have each user's choices restored on their next visit.

![Dynamic Aggregation Toggle](./screenshots/AggregationToggle.webm)

<details>
<summary>Display menu limits and keyboard use</summary>

- **Compare** is disabled when there are too many series. Hide some in the legend to enable it.
- **Overlays** work with up to 3 visible series.
- **Outlier clipping** never overrides a configured axis min or max.
- Fixed axis bounds, clipping and log scales can cut off an anomaly band.
- A reference line outside the visible range is hidden.
- Overlays, the reference line and clipping follow what's visible in the legend.
- Tab moves through the panel, arrow keys move between choices, Enter or Space selects, and Esc closes.

</details>

---

## 📊 Interactive Legend

- **Show only one metric** by clicking it. Click again to bring everything back.
- **Toggle metrics individually** with **Ctrl + click**.
- **Sort** by clicking any legend header. Click again to reverse. Metrics with no data stay at the bottom.
- **Scroll** when there are more metrics than space.
- **Hover** over a truncated name to see it in full.
- **Position** it at the bottom, or on the right with an adjustable width (20–60%).
- **Legend statistics** are no longer limited to **avg**, **min**, and **max**. The layout is customizable
      and you can pick as many statistics columns as you want.
- **Right click** a legend series to be presented with a menu to view item configuration, view the history
      or move the dataset to a different axis dynamically
- **Customize** rows, columns, stat columns and aggregation function prefixes on the **Legend** tab.

When clicking a legend entry your selection is also [broadcast to linked widgets](#-linking-widgets).

*Clicking items in the legend results in a full re-render of the axis and re-drawing of the graph lines on the client side. No more server round trips!*

⚠️ *Legend items must have unique names. Metrics that share a name may not toggle correctly. This can happen if you hide host names on a multi-host graph.*

![Legend Example](./screenshots/LegendInteraction.webm)

---

## 🛠 Tooltip and Zoom

### Tooltip/Hintbox

- The metric row in the hintbox is highlighted based on proximitity to a metric line or point
      or when hovering inside a bar polygon. This enables quick insights on a crowded graph panel
      where colors repeat.
- Names are left-aligned and values right-aligned, so long lists are easy to scan and present neat and tidy.
- Sort entries by name, or by value ascending or descending (see **Displaying options** in the configuration form).

**Click the graph to pin the tooltip.** You can then:

- Drag it anywhere by the strip along its top.
- Hover a row to highlight its line.
- Click a row to isolate that metric, or **Ctrl + click** to toggle it. This also broadcasts the metric 
      just like in Core Zabbix 8.0.
- When the tooltip is frozen a **Copy values** button appears allowing you to copy what is in the tooltip.

Press Esc or the close button to release it.

![Tooltip Example](./screenshots/HintboxImprovements.png)

### Zoom

- **Drag** across the graph to zoom into a time range. Esc cancels.
- **Double-click** to zoom out.
- **Hold the shift key while dragging** to present a statistics popup for the time range you dragged across
      after you release the left mouse button
- **Shared crosshair** when multiple RME Graphs are on one page you will see a shared crosshair on the other widgets
      when hovering with the mouse in the graph canvas 

Linked widgets follow along.

### View Data and Export
 
The **Actions** menu lets you inspect or save what's on the graph:
 
- **View data** shows the graph's data as a **table** or as **JSON**, right in the browser from the dashboard.
- **Download image** saves the graph and bottom legend as a **PNG**.
- **Download CSV** / **Download JSON** export the drawn series.
- **Copy image to clipboard** copies the svg graphic and legend instantly allowing you to paste it anywhere you want.
 
---


## ⚙️ Display Options

These are on the **Displaying options** tab, except where noted.

- **Suppress Zero Values** hides metrics that are `0` for the whole time range, including item-name groups and data sets.
- **Fill gradient** shades fills and bars based on each metric's color. You can set its intensity and direction.
- **Thresholds** draw colored lines, or shaded bands, at values you choose.
- **Color by thresholds** (Data set tab) recolors a metric as it crosses those steps, with hard or gradient transitions.
- **True colors.** With **Aggregate = Data set**, the color you pick is the color you get.
      (I believe Zabbix may have finally fixed this in their core Graph widget as well)

<details>
<summary>How thresholds behave</summary>

- Each value is the **lower bound** of its color zone. `80` yellow and `90` red means 80–90 is yellow and 90+ is red.
- They apply to the left axis, or to the right if every data set uses the right.
- Values are **absolute** (`K`, `M`, `G` suffixes work) or a **percentage** of the current axis range and graph height.
- Suffixes are decimal unless **Binary suffixes** is on. It's applied automatically for `B` and `Bps` axes.
- Use row colors or a color scheme (Turbo, Viridis, RdYlGn and others), optionally reversed with a checkbox.
- **Color by thresholds** only affects non-stacked data sets on the same axis as the thresholds. It takes precedence over fill gradient.
- Thresholds don't appear in the legend or tooltip, and don't stretch the axis range.

</details>

---

## 🚀 Disruptively Innovative Modifications

### 🔗 Linking Widgets

RME Graph can accept many items at once from RME broadcasters such as [RME Item Navigator](https://github.com/gryan337/zabbix-widgets-itemnavigator) and RME Table, and draw each as its own line.

| Receives | Where to set it |
|---|---|
| Time period | **Time period** tab → **Widget** |
| Host groups | Pattern or formula data set → **Host groups** → **Widget** |
| Host | **Override host** → **Widget** or **Dashboard** |
| Items | Item list → **Add widget**, or a pattern data set's **Item filter** |

| Sends | When |
|---|---|
| Time period | You zoom |
| Items and host | You select metrics in the legend or pinned tooltip |

When several metrics are selected, the host sent is that of the first one in legend order. Clearing the selection retracts it.

---

## 🔌 Compatibility

Built for **Zabbix 7.4 and 8.0**.

<details>
<summary>Using Elasticsearch history storage?</summary>

- `sumOfAvg` and `itemCount` query Elasticsearch directly. If that query fails, the data set draws empty without a widget error.
- Trends stay in SQL, so trend-based `sumOfAvg` is unaffected.
- Zabbix core answers **Trends** selections from Elasticsearch history. The legend "total" column is the exception and skips that history.

</details>

---

## 📍 Project Roadmap

**Done**

- [x] Change graph aggregation from the widget header
- [x] Basic documentation and screenshots
- [x] Legend on the right side of the graph

**Planned**

- [ ] Crowd-sourced feature requests
- [ ] Final QA and bug fixes (please submit bugs!)
- [ ] Continuous improvement and listening to what users need
