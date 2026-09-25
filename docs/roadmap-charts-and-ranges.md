# Roadmap: Date Ranges & Chart.js Capabilities

Status: planning — no code written yet.
Baseline: v1.7.4.
Companion doc: `docs/roadmap-print-export.md` (independent; see Interaction note at end).

## Why this ordering

Each phase removes an obstacle for the next. Phase 0 is a prerequisite for
everything else: the same "enumerate all valid cache keys" problem blocks both
long date ranges and segmentation, so it is fixed once, up front, rather than
worked around twice.

---

## Phase 0 — Consolidate date-range definitions (prerequisite)

### Problem

The list of valid ranges is hardcoded in five places:

| Location | Role |
|---|---|
| `includes/class-ga4-analytics-view.php:241` | the `<select>` markup |
| `includes/class-ga4-analytics-view.php:832` | range key → GA4 relative date |
| `includes/class-ga4-analytics-view.php:975` | AJAX allowlist |
| `includes/class-ga4-cache.php:44` | known ranges (drives cache invalidation) |
| `includes/class-ga4-cache.php:445` | a second range → date map |

Adding one range means five correct edits. Missing the cache list (`:44`) is the
dangerous one: data caches but never invalidates, and nothing errors.

There is also a redundant guard at `class-ga4-analytics-view.php:977`:

```php
if ( ! in_array( $date_range, $allowed_ranges, true ) || ! preg_match( '/^(7|30|90)days$/', $date_range ) ) {
```

The `in_array()` against `$allowed_ranges` is the real check. The regex duplicates
it with a hardcoded pattern, so a range added to the allowlist but not the regex
fails as a *logged security event* rather than working — a confusing failure mode
for a legitimate value.

### Work

1. Add a single definition — a `Beardo_GA4_Date_Ranges` class (or a static map on
   an existing class) that owns: key, human label, GA4 start token, default trend
   granularity.
2. Repoint all five sites at it. The `<select>` renders by iterating it; the AJAX
   allowlist reads `array_keys()`; the cache known-ranges list reads the same.
3. Delete the redundant regex at `:977`, keeping `in_array()` and the security
   logging.
4. Confirm `get_cache_key()` (`class-ga4-cache.php:286`) needs no change — it
   hashes whatever range string it is handed, so it is already range-agnostic.

### Acceptance

- Adding a hypothetical range requires exactly one edit.
- Existing cache entries for `7days` / `30days` / `90days` still resolve (the key
  derivation is unchanged, so no migration and no cache bust).
- Tests cover: unknown range rejected + logged; each known range round-trips to
  correct GA4 date tokens.

### Risk

Low. Pure refactor, no behavior change, no new API calls.

---

## Phase 1 — YTD and Last 12 months

Depends on: Phase 0.

### Work

1. Add two entries to the consolidated definition:
   - YTD — GA4 accepts a `YYYY-01-01` start date, computed per request.
   - Last 12 months — `365daysAgo`.
2. **Trend granularity fix (required, not optional).**
   `get_traffic_trend()` (`class-ga4-api.php:1033`) groups by the `date`
   dimension. At 12 months that is ~365 points into a line chart capped at 400px
   (`analytics-view.css:276`) — unreadable, and a large payload to cache. Switch
   to the `yearMonth` dimension (or `yearWeek`) above a threshold, driven by the
   granularity field added to the range definition in Phase 0.
3. Update x-axis label formatting in `renderTrafficChart()`
   (`assets/js/analytics-view.js:313`) to match the active granularity.

### Acceptance

- YTD on Jan 1 does not produce an empty or inverted range (start date equals
  today).
- 12-month trend returns ~12 points, not ~365.
- Cache invalidation clears the new ranges (verifies Phase 0 actually worked).

### Risk

Low-moderate. The granularity switch is the only real logic; the ranges
themselves are strings GA4 accepts directly.

### Explicitly deferred: custom date ranges

Arbitrary user-chosen ranges mint unbounded cache keys. The cleanup routine at
`class-ga4-cache.php:64` finds transients by *enumerating* known ranges, so keys
from arbitrary ranges can never be found or purged — a slow transient leak in the
options table. Revisit only if the presets prove insufficient, and only alongside
a key-prefix-scan cleanup strategy.

---

## Phase 2 — Compare to previous period

Depends on: Phase 1. Best value-to-cost ratio of the chart work.

### Why it is cheaper than it looks

GA4 accepts multiple `dateRanges` in a single request. This is one extra array
entry in the existing report bodies — **no additional API quota, no extra
round-trip.**

### Work

1. Add an optional comparison range to the request builders in
   `class-ga4-api.php` (`get_overview_data`, `get_traffic_trend` at minimum).
2. Parsers currently assume a single range — GA4 returns comparison rows with a
   range index. This is the bulk of the work and the main regression risk.
3. Trend chart: second dataset, dashed and muted, using existing `--ga4-chart-*`
   tokens so it inherits dark mode for free.
4. Stat cards: delta indicator ("+12% vs. previous period"). This is where most
   of the perceived value lands — consider shipping deltas before the chart
   overlay.
5. UI: a checkbox or small toggle near the date range. Off by default.

### Design note

"Previous period" (prior 30 days) and "previous year" (same 30 days, last year)
are different comparisons. Previous period is the better default; previous year
matters for seasonal businesses. Consider previous-period first, previous-year as
a follow-up select.

### Acceptance

- Comparison off = byte-identical output to today (no regression).
- Deltas handle divide-by-zero (prior period had 0 sessions).
- Comparison data caches under a distinct key — if Phase 3 has not landed,
  comparison must be part of the cache key or it collides.

### Risk

Moderate. Parser changes touch every existing report path.

---

## Phase 3 — Device / segment filtering

Depends on: Phase 0. Highest value, highest cost.

### The blocker to handle first

`get_cache_key()` (`class-ga4-cache.php:286`) hashes only
`blog_id + data_type + date_range`. Segmented data would **silently collide**
with unsegmented data under the same key — wrong numbers displayed, with no
error. The cache key must gain a segment component before any segmented request
is issued. Non-negotiable, and first within the phase.

### Work

1. Extend cache keys with a segment component; default `none` must hash
   identically to today's keys, or every existing cache entry is orphaned.
2. Thread an optional `dimensionFilter` through the report methods in
   `class-ga4-api.php`.
3. **Constrain segment values to a small allowlist** (device category first,
   channel later). Arbitrary segments reintroduce the Phase 1 transient-leak
   problem — bounded values keep cleanup enumerable.
4. Add metrics not currently fetched: `screenPageViewsPerSession` and
   `averageSessionDuration` are absent from `get_overview_data()`
   (`class-ga4-api.php:1004`) and are core to the "iPhone engagement" use case.
5. UI: a select in the header beside the date range — it filters every card, so
   header placement matches the global-filter mental model. Needs an explicit
   "All devices" default and a visible active-filter indicator; a filtered
   dashboard that looks unfiltered is how people misread numbers.

### Acceptance

- "All devices" produces identical output and identical cache keys to pre-change.
- Switching segments does not serve another segment data (the collision test).
- Invalid/unknown segment values are rejected and logged, matching the date-range
  validation pattern.

### Risk

High relative to the others. Touches caching, every report path, and the UI.
Worth doing — after the cheaper wins.

---

## Phase 4 — Additional visualizations

Independent of each other; pick by appetite. Cheapest first.

| Feature | Cost | Notes |
|---|---|---|
| New vs. returning users | Low | One dimension; fits the existing doughnut rendering path. |
| Landing pages | Low | Mirrors the `get_top_pages()` + `render_top_pages()` pattern almost exactly. |
| Geography | Low-moderate | Same table pattern; a map would be a new dependency — use a table. |
| Hour-of-day / day-of-week heatmap | Moderate | Genuinely actionable for a local business. New chart type. |

### Heatmap specifics

- Dimensions: `dayOfWeek` × `hour`. No control needed — fixed axes, its own card.
- Chart.js has no native heatmap. **Avoid adding a Chart.js plugin dependency**
  if a plain CSS grid of divs will do — it themes via `--ga4-*` tokens for free
  and prints reliably.
- Sequential color scale, not the categorical palette. The existing
  `--ga4-chart-1..7` slots are colorblind-validated as *categorical* colors; a
  heatmap needs a new sequential ramp, validated separately, added as its own
  token set in both the light block (`analytics-view.css:18`) and the dark block
  (`:41`).

---

## UI placement summary

Decided in discussion; recorded so it is not relitigated.

- **Header (global filters):** `[Date Range ▾] [All Devices ▾]` — these change
  what data every card shows.
- **Trend chart (local control):** granularity toggle (Daily / Weekly / Monthly),
  placed with the chart it governs, not in the header. It affects one chart only,
  and its valid options depend on the selected range (daily is meaningless at 12
  months; monthly is meaningless at 7 days). Defaults: 7d→daily, 30d→daily,
  90d→weekly, YTD→weekly or monthly, 12mo→monthly. Most users never touch it.
- **Heatmap:** no control; fixed axes.

Rationale: keeps "what data" (header) visually distinct from "how this one chart
draws" (local).

---

## Interaction with the print roadmap

Print styling targets stable markup. Phases 2–4 reshape the dashboard DOM, so the
print stylesheet will need a touch-up after each. Not a reason to delay print
export — it is self-contained and delivers value immediately — but budget a small
revisit. Practical rule: when a phase adds a card, decide at that time whether it
belongs in the printed report and add the print rule in the same commit, rather
than batching it later.
