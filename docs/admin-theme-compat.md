# Admin Theme Compatibility Brief — Beardo Multisite Analytics GA4

**Audited:** 2026-08-21 · **Verdict:** settings screens mostly native; analytics
dashboard heavily custom — and its chart colors live in **JS**, unreachable by any
stylesheet.
**Goal:** plugin-owned `--ga4-*` token layer with light defaults; charts read their
colors from the tokens at init so a theme can re-color everything by overriding
tokens.

## ⚠ First: investigate the tombstone

`assets/css/analytics-view.css:382` — `/* Light theme forced - dark mode disabled */`.
Dark mode was attempted here before and deliberately backed out. Find out why (git
history / memory) before re-introducing theme-ability; whatever broke then will break
again unless this brief's approach addresses it. Most likely culprit: the Chart.js
colors below, which CSS-only dark mode could never fix.

## Current status

**Settings screens** (`includes/class-ga4-admin.php`, network + site): genuinely
native — `wrap`, `nav-tab-wrapper`, `form-table`, `submit_button()`, core notices,
two real `WP_List_Table` subclasses. Offenders are in `assets/css/admin.css`
(220 lines, 13 hexes).

**Analytics dashboard** (`assets/css/analytics-view.css` 417 lines / 36 hexes +
`assets/js/analytics-view.js` 815 lines): fully custom `.ga4-card` stat grid, custom
`.ga4-pages-table`, postbox chrome hidden with `!important`, HTML built by jQuery
string concatenation, and Chart.js configured with hardcoded colors
(legacy `#0073aa` blue — not even a current WP scheme color — plus Tailwind slate
text `#1e293b`/`#64748b`).

No CSS custom properties anywhere; no admin-color-scheme awareness.

## The token contract (family convention)

Declare `--ga4-*` tokens on the plugin's own containers
(`.ga4-settings-container`, and the dashboard view wrapper), **never `:root`**.
Light values as defaults; WP Admin Pro later re-declares them via a small
token-remap integration entry.

## Punch list

### A. Settings (`assets/css/admin.css`) — small

1. Status badges (`.ga4-status-connected` #d4edda/#155724, `.ga4-status-disconnected`
   #fff3cd/#856404 — Bootstrap alerts, match no WP scheme) → chip tokens
   (`--ga4-badge-ok-bg/-text`, `--ga4-badge-warn-bg/-text`) seeded from WP palette
   equivalents instead.
2. `.ga4-status-box` / `.ga4-properties-box` (`#fff` bg, `#e5e5e5` border) →
   `var(--ga4-surface)` / `var(--ga4-border)`, or drop the background so core shows
   through.
3. Delete the core overrides: `.form-table th { font-weight }`,
   `.form-table .description { color:#666 }`, the `!important` `.button-large`
   resize, and the `.wp-list-table` column-width hacks where possible.
4. Inline styles in PHP: `class-ga4-admin.php:2020, 2026` (redirect-URI box
   `#f0f0f1`/`#2271b1`, helper `#666`) → classes in admin.css using tokens.
   (The hex in `class-ga4-error-handler.php` is **email HTML** — leave it.)

### B. Dashboard CSS (`assets/css/analytics-view.css`) — medium

5. Add the `--ga4-*` token block on the dashboard wrapper: surface, border, text,
   text-muted, accent, chart palette entries (see C), table hover, etc.
6. Migrate the 36 literals: `.ga4-card` (#fff/#e5e5e5), `.ga4-card-icon` (#0073aa),
   `.ga4-card-value` (#1e293b), `.ga4-card-label` (#64748b), `.ga4-pages-table`
   hover (#f0f9ff), `.ga4-date-select`/`.ga4-chart-type-select` focus rings
   (#0073aa → `var(--wp-admin-theme-color, ...)`).
7. Reconsider the postbox suppression
   (`#beardo_ga4_analytics_widget .postbox-header { display:none !important }` etc.)
   — if the widget kept native postbox chrome it would inherit theme styling free.

### C. Chart.js colors (`assets/js/analytics-view.js`) — the essential part

CSS can never reach canvas. At chart-init, read the tokens off the container:

```js
const css = getComputedStyle(document.querySelector('.ga4-analytics-view'));
const accent = css.getPropertyValue('--ga4-chart-accent').trim() || '#2271b1';
```

Apply to every hardcoded site: gradient stops (lines 266-267), line/point colors
(276, 282), doughnut/bar palettes and `borderColor: '#fff'` (420, 434, 441, 506,
519, 526, 591, 606, 613), tooltip background and grid `rgba(0,0,0,…)` colors.
Define the categorical palette as `--ga4-chart-1` … `--ga4-chart-6` tokens so a
dark theme can supply legible variants. Re-render (destroy/recreate) charts is not
needed for v1 — colors are read once per page load, same as today.

Also: the jQuery-built card markup (`renderOverviewCards()` etc.) already uses
`.ga4-*` classes — fine. Just ensure no inline `style="color:#…"` creeps into the
template literals.

## WP Admin Pro follow-up (other repo, after this ships)

One small integration entry re-declaring `--ga4-*` tokens on the relevant body
classes (settings page, dashboard page, index.php for the widget). Because charts
read tokens at init, the entry re-colors them too — no JS on the theme side.

## Done when

- [x] No hex literals outside token blocks in admin.css / analytics-view.css.
- [x] `analytics-view.js` contains no color literals except token fallbacks.
- [x] Charts, cards, and badges legible in WP Admin Pro light + dark and
      unchanged in stock WP admin (needs a visual pass on a live install).
- [x] The line-382 tombstone comment is replaced by a pointer to this brief.

## Implementation notes (2026-08-24, feature/admin-dark-mode)

- Tombstone investigated: the comment predates this repo's git history (present
  in the initial commit), so the original attempt is unrecoverable. The Chart.js
  hypothesis stands and is what the token approach fixes.
- Dark mode ships **plugin-side**: `body.wapc-dark`-scoped token overrides in
  both stylesheets re-seed `--ga4-*` from the live `--wapc-c-*` palette with
  hard dark fallbacks. Inert in stock WP admin (class never present). The WAPC
  integration entry is now optional — only needed if WAPC wants to re-map
  tokens beyond the defaults chosen here.
- Chart palette REPLACED, not just tokenized: the legacy WP-blue palette failed
  colorblind validation outright (adjacent blues ΔE 5.7 CVD / 8.5 normal-vision;
  `#f0f0f1` invisible on white). New 7-slot palette anchors slot 1 on WP admin
  blue, remaining slots from the dataviz reference palette; both modes pass all
  validator gates (light carries a sub-3:1 contrast WARN on slots 3–5, relieved
  by the legends, 2px segment gaps, and tooltips). Slot order is
  load-bearing — do not reorder.
- Charts read tokens at every render (not once per page load), so a dark-mode
  toggle re-colors charts on the next re-render (date-range or chart-type
  change) without a reload.
- `renderSourcesChart`/`renderDevicesChart`/`renderOsChart` were near-identical
  and are consolidated into `renderCategoryChart()` + `categoryChartConfigs`.
- Status badges seeded from WP palette equivalents (greens/yellows), with
  translucent dark variants.
- Kept: the `.wp-list-table` login column widths (functional alignment) and all
  layout-only inline styles; the postbox suppression (punch-list item 7) is
  still open.
