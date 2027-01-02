---
name: artfct-dataviz
description: "Use when building charts, metrics reports, or living dashboards in Artfct: chart selection, finding-as-title, 8-slot CVD-safe palette, keyboard tooltips, table twins, and 3-tier living data."
---

# Data Visualization and Living Dashboards

Follow this workflow whenever you build a chart, metrics report, or ongoing tracker.

## 1. Choose chart geometry before color

- **Comparison across categories:** horizontal ranked bar chart (sorted by value, direct labels on bars).
- **Change over time:** line chart (or small multiples when comparing more than 4 series).
- **Part to whole:** stacked horizontal bar (avoid multi-slice pie or donut charts).
- **Distribution or correlation:** strip plot, dot plot, or scatter plot.
- **Never use dual y-axes.** Split into aligned small multiples or index both series to a common baseline (`100`).

## 2. Lead with the finding

- **Finding as title.** Write the chart heading as the conclusion ("Checkout latency dropped 38% after v4.2"), with the metric unit and time range in the subtitle.
- **Entity-bound series colors.** Bind each entity or series to one `--chart-series-N` slot and keep that binding consistent across every chart on the page.

## 3. Validated 8-slot CVD-safe palette

Check the team's `design_system` for `--chart-*` tokens first (`get_guidance` topic `design`). When none are set, use Artfct's 8-slot colour-blind-safe order (validated for protanopia, deuteranopia, OKLCH chroma/lightness, and WCAG >= 3:1 against light and dark chart surfaces via `skills/artfct-dataviz`):

| Slot | Token              | Light     | Dark      |
| ---- | ------------------ | --------- | --------- |
| 1    | `--chart-series-1` | `#0f5ec4` | `#6ea8ff` |
| 2    | `--chart-series-2` | `#c84c09` | `#ff9a5a` |
| 3    | `--chart-series-3` | `#167c5c` | `#4fd1a5` |
| 4    | `--chart-series-4` | `#9c2d7c` | `#f07cc8` |
| 5    | `--chart-series-5` | `#7a5c00` | `#e6c24a` |
| 6    | `--chart-series-6` | `#4f46b8` | `#a49dff` |
| 7    | `--chart-series-7` | `#0e7490` | `#56cfe1` |
| 8    | `--chart-series-8` | `#b42334` | `#ff7a8a` |

**What is guaranteed.** The order passes the adjacent-pair and contrast checks, which suits lines and bars drawn in slot order. Slots 1 to 4 also pass all pairs. Five or more slots in order do not, so where any two colours can touch (scatter plots, maps), use at most four and check the chosen colours with `validate-palette.mjs --all-pairs` in light and dark.

Status tokens: `--chart-status-good`, `--chart-status-warning`, `--chart-status-serious`, `--chart-status-critical`.

## 4. Accessibility and responsive behavior

- **Zero-CDN responsive SVG.** Render charts with CSS or a minimal `ResizeObserver` SVG renderer in an external `app.js` file so charts re-measure cleanly at `360px`, `720px`, and desktop widths.
- **Keyboard tooltips.** Every interactive data point or crosshair must work with both pointer hover and keyboard focus (`tabindex="0"`, `focus`/`blur` handlers, `aria-live="polite"` readout).
- **Table twin.** Pair every chart with a `<details><summary>Show as table</summary><table>...</table></details>` twin so screen readers, copy-paste, and text search see the exact numbers.

## 5. Three-tier living data model

Separate data by who updates it:

1. **Script-rebuilt metrics (`data.json` or `data.csv`).** Put generated crawl, benchmark, or warehouse snapshots in a sibling file in the bundle and fetch `./data.json` at runtime. Agents can update just the data file without rewriting HTML.
2. **Shared team state (`/__artfct/db/`).** Declare a `db` collection for statuses, owners, blockers, and notes that people or agents update between visits (`get_guidance` topic `data`). Always degrade gracefully to read-only when `db` is unavailable.
3. **Single-viewer convenience (`localStorage` / `sessionStorage`).** Keep active filter tabs or sort state in the viewer's browser.
