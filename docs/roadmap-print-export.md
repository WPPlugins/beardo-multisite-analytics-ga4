# Roadmap: Branded Print / PDF Export

Status: Phases 1–4 implemented on `feature/print-export` (plus the Phase 5
"Print Report" button). Automated tests pass; the manual cross-browser testing
checklist below has **not** been run yet.
Baseline: v1.7.4.

### Implementation notes (deviations from the plan below)

- **Footer is not `position: fixed`.** A fixed footer repeats on every page but
  overlaps content on page 2 and later. The attribution footer is placed once,
  at the end of the report. Page numbers repeat through an `@page`
  `@bottom-right` margin box (`1 / 2`, so no translation is needed). Margin
  boxes need Chromium 131+. Other browsers leave page numbers out and the rest
  of the report prints normally.
- **Header prints on page 1 only**, for the same overlap reason.
- **Chart repaint turns off Chart.js animation** while printing (`applyPrintOptions()`).
  Without this, the print snapshot can capture a chart partway through its animation.
- **Charts are repainted at their exact print size** (`printChartSizes` in
  analytics-view.js: trend 700×170, category 213×200 CSS px, at 2× pixel density,
  with auto-resize turned off). The first version only scaled the screen-drawn
  image to fit, which left empty space around the charts and made the legends
  tiny. Edge testing on 2026-09-24 showed the 30-day report running to two pages.
- **Print grid uses 3 columns:** the trend chart and Top 5 Pages each take a
  full row, and the three doughnut charts share one row. Each Top Pages row is a
  single line (title, then path). Together these fit the 30-day report on one page.
- **Floating widgets from other plugins** (fixed-position elements added
  directly to `<body>`) are hidden with `body > *:not(:has(.ga4-widget-container))`.
  This rule is kept separate so that a browser without `:has()` ignores only this rule.
- **Logo helper** was promoted to `Beardo_GA4_Error_Handler_Utils::get_site_logo_url()`.
  It now also falls back to the site icon when `custom_logo` points to a deleted
  attachment. Before this change it returned no logo in that case.
- **Not done:** forcing monthly granularity for long ranges (Phase 4, item 4). It
  depends on the charts roadmap, and the longest range available today is 90 days.
  Phase 5 landscape mode and the summary paragraph were also not built.
- Tests: `AnalyticsViewPrintTest` (header, footer, filter, escaping, enqueue),
  `AnalyticsViewPrintJsTest` (Node harness: repaint in dark mode, restore, Safari
  `matchMedia` fallback that runs only once, printing before charts exist, the print
  button, and the range label), and `SiteLogoUrlTest`.
Companion doc: `docs/roadmap-charts-and-ranges.md` (independent; see Interaction note at end).

## Approach decision: browser print, not a PDF library

**Decision: `@media print` stylesheet + "Print → Save as PDF".** No Dompdf, no
mPDF, no vendored dependencies.

### Why a PDF library is not needed

The two concerns that would normally justify one both turn out to be solvable in
CSS, because of the token layer shipped in 1.7.4:

| Concern | Resolution |
|---|---|
| Branding (logo, site name, tagline, footer) | Plain HTML + print CSS. Nothing about branding requires a PDF library. |
| Forcing light theme when the admin is in dark mode | Dark mode is a **body class** (`body.wapc-dark`, `analytics-view.css:41`), not a `prefers-color-scheme` media query, and every color routes through `--ga4-*` tokens on the plugin container. A print block re-declares the tokens and wins on specificity. |

### Why mPDF would actively cost more

- It cannot render Chart.js at all — canvases must be rasterized client-side and
  POSTed back, which reintroduces the JS work *plus* an upload path.
- Megabytes of vendored dependencies in a plugin distributed through WP.org.
- New server-side attack surface (HTML→PDF renderers have a history of SSRF and
  local-file-read issues) in a plugin that already carries manual-review history.

Its only genuine advantage is exact pagination control. Given the trade, that is
not worth it. **Revisit only if** pixel-exact multi-page client deliverables
become the product goal.

---

## Phase 1 — Print stylesheet foundation

### Work

1. New `assets/css/analytics-print.css`, enqueued with `media="print"` so it
   never affects screen rendering.
2. Page box:
   ```css
   @page { size: letter portrait; margin: 0.5in; }
   ```
3. **Force light tokens regardless of admin theme.** This is the core trick —
   re-declare on both selectors so the dark-mode block cannot win:
   ```css
   @media print {
     .ga4-widget-container,
     body.wapc-dark .ga4-widget-container {
       --ga4-surface: #fff;
       --ga4-text: #1e293b;
       --ga4-chart-text: #646970;
       /* ...full light token set, forced */
     }
   }
   ```
4. `-webkit-print-color-adjust: exact; print-color-adjust: exact;` on chart and
   card containers, or browsers strip backgrounds — including the trend gradient
   built at `assets/js/analytics-view.js:325`.
5. Suppress screen-only chrome: admin nav, the date-range `<select>`, the refresh
   control, the "Updated N minutes ago" line, hover states.
6. `break-inside: avoid` on cards and chart boxes.

### Acceptance

- Printing from dark mode produces a light report (DOM elements).
- No admin nav or form controls in output.
- Screen rendering byte-identical to before (print CSS is `media="print"`).

### Risk

Low. Additive and isolated.

---

## Phase 2 — Chart repaint for print (the one unavoidable JS piece)

### Why CSS alone is insufficient

`getChartTheme()` (`assets/js/analytics-view.js:54`) reads `--ga4-chart-*` off
live computed styles **at render time** and bakes those values into the canvas
bitmap. CSS cannot repaint an already-painted canvas. A user in dark mode who
prints gets light DOM (Phase 1) but still-dark charts.

### Work

1. `window.addEventListener('beforeprint', ...)` — re-render all charts
   (`trafficChart`, `categoryCharts`) with forced light theme values.
2. `afterprint` — restore the live theme so the screen view is unchanged.
3. Refactor `getChartTheme()` to accept a theme override, rather than always
   reading computed styles. The token structure makes this mechanical.
4. Safari does not fire `beforeprint` reliably — fall back to a
   `matchMedia('print')` listener.
5. Guard against the charts-not-yet-rendered case (print triggered during load).

### Acceptance

- Print from dark mode → light charts with readable axis labels.
- Screen charts revert correctly after printing (no stuck light theme).
- Verified in Chrome, Firefox, Safari, Edge.

### Risk

Moderate — the only browser-variance-sensitive part of this roadmap. Budget real
cross-browser testing time here.

---

## Phase 3 — Branded header and footer

All data is already available; **the logo helper already exists.**

### Reuse, do not rewrite

`get_site_logo_url()` (`includes/class-ga4-error-handler.php:505`) already
resolves custom logo → site icon fallback with correct multisite
`switch_to_blog()` / `restore_current_blog()` handling. It is currently `private`
and used for branded error emails. **Promote it to a shared helper** rather than
writing a second copy — the multisite handling is the part that is easy to get
wrong.

### Header (print-only markup, `display: none` on screen)

| Element | Source | Placement |
|---|---|---|
| Logo | `get_site_logo_url()` (promoted) | left |
| Site name | `get_bloginfo( 'name' )` | left, beside logo |
| Tagline | `get_bloginfo( 'description' )` | left, under name |
| Report title | static | right |
| Date range | active range label | right |
| Generated date | `wp_date()` — site timezone, translated | right |

### Footer

- Attribution: "Generated by Beardo.Tools Analytics Dashboard".
- Page numbers via `@page` counters.
- Repeat header/footer across pages with `position: fixed` inside `@media print`
  (the reliable cross-browser approach).

### Footer customization: filter now, settings field only if asked for

Two distinct mechanisms, often conflated. They are not mutually exclusive — the
common pattern is a settings field whose value passes through the filter.

| | PHP filter | Settings field |
|---|---|---|
| Who can change it | Developers (child theme / site plugin) | Any admin, via wp-admin |
| Cost | ~1 line | Field + option + sanitization + UI |
| Effect on attribution | Default survives in practice — almost nobody writes a filter | Anyone can blank it out |
| Delivers white-labeling | No — agency users do not write PHP | Yes |

**Decision: ship the filter alone.**

```php
apply_filters( 'beardo_ga4_report_footer', $default_footer_html );
```

Rationale: the footer default is attribution. A settings field that lets anyone
blank it undercuts that, for a benefit (white-labeling) nobody has asked for yet.
The filter addresses the compliance concern at negligible cost while keeping the
default in place for effectively all installs.

### WP.org compliance — prudent, not required

Do not overstate this. The guidelines target promotional content injected into
the **public-facing site** (credit links in the site footer), and admin-area
upselling/clutter. A modest attribution line inside a report the admin explicitly
generated is materially milder, and many plugins do it.

The filter is therefore **prudence, not a review requirement**. Do not build a
settings field on the belief that review would otherwise reject the footer —
that is very likely not the case.

### If a settings field is added later

Promote it when white-labeling is an actual, requested agency feature — at which
point it is a sellable feature rather than a compliance hedge. Plan for:

- It is user-controlled text rendered into a report: escape on output with
  `wp_kses()` against a **narrow** allowed-tag list, never raw HTML. Retrofitting
  this is harder than designing for it.
- Multisite: decide deliberately whether the value is per-site or network-wide
  (`Beardo_GA4_Options::get_global()` vs. per-blog). Per-site is the useful
  choice for agencies, but it is the larger change.
- Keep the filter wrapping the stored value, so both paths remain available.

### Security

Logo URL and site name/tagline are user-controlled. Escape on output:
`esc_url()`, `esc_html()`. External logo URLs will not resolve in some print
contexts — acceptable degradation, but ensure a missing logo does not break
header layout.

### Acceptance

- Header renders with logo, name, tagline, title, range, date.
- Sites with no custom logo fall back to site icon, then to a clean no-logo
  layout.
- Multisite: each blog prints *its own* branding, not the network main site.
- Footer filterable; default includes attribution and page numbers.

### Risk

Low-moderate. Multisite logo resolution is the historically bug-prone part —
mitigated by reusing proven code.

---

## Phase 4 — Single-page fit

### Honest framing

**Design for one page; degrade gracefully to two.** A hard one-page guarantee is
not achievable across all content — a 12-month trend plus a long table cannot
compress to one page without becoming illegible. Guaranteeing it would mean
silently dropping data, which is worse than a second page.

### Work

1. Print-only compact grid: stat cards in a single row, charts side by side.
2. Reduce chart heights for print — currently capped at 400px
   (`analytics-view.css:276`); roughly 2in works for print.
3. Cap table rows in print (top 5, not top 50).
4. For long ranges, force monthly granularity in print regardless of the screen
   toggle (ties to Phase 1 of the charts roadmap).
5. Reduced type scale for print.
6. Page numbers ("Page 1 of 2") so a two-page report still reads as intentional.

### Acceptance

- Default view (30 days, standard cards) fits one page in Chrome, Firefox,
  Safari, Edge.
- 12-month range degrades to two pages with no clipped or overlapping content.
- No orphaned card headers at page breaks.

### Risk

Low-moderate. Mostly iterative layout tuning; budget time for
print-preview cycles across browsers.

---

## Phase 5 — Optional polish

Only if warranted after real use.

| Item | Note |
|---|---|
| "Print Report" button | Calls `window.print()`. Small, and greatly improves discoverability over Ctrl+P. Arguably belongs in Phase 1. |
| Landscape option | Better for wide tables; a second `@page` rule plus a toggle. |
| Print-only summary paragraph | Auto-generated "Sessions up 12% vs. previous period" — depends on Phase 2 of the charts roadmap. |
| Scheduled emailed reports | Significant scope (cron, mail, storage). Separate roadmap if ever pursued. |

---

## Testing checklist

Because this is browser-dependent, test the matrix explicitly:

- Chrome / Firefox / Safari / Edge × light mode / dark mode.
- Multisite: subsite with custom logo, subsite with only a site icon, subsite
  with neither.
- Long-range report (12 months) for graceful two-page degradation.
- Print immediately on page load (charts not yet rendered).
- Verify screen view is unchanged after printing (no stuck print theme).

---

## Interaction with the charts roadmap

Print styling targets stable markup. Phases 2–4 of the charts roadmap reshape the
dashboard DOM, so expect touch-ups. Practical rule: when a charts phase adds a
card, decide at that time whether it belongs in the printed report and add the
print rule in the same commit.

Print export is otherwise fully independent and can ship first — it delivers
user-visible value immediately and has no dependency on the date-range
consolidation.
