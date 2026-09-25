# Roadmap: Scheduled Email Reports

Status: planning — no code written yet. Future feature.
Baseline: v1.7.4.
Companion docs: `docs/roadmap-print-export.md`, `docs/roadmap-charts-and-ranges.md`.

Recurring analytics digests (weekly / monthly / quarterly / annually) emailed to
configured recipients.

---

## Framing: this does NOT depend on the print/PDF work

A natural assumption is that email reports follow from PDF export. They do not,
and conflating them leads to the wrong architecture.

The print roadmap deliberately chose **browser print** — the PDF is produced in
the user's browser, on demand. There is no server-side PDF file to attach. Adding
PDF attachments would require server-side rendering (mPDF/Dompdf), which the
print roadmap rejects for good reasons: megabytes of vendored dependencies,
WP.org exposure, new SSRF/local-file-read surface, and it cannot render Chart.js
anyway.

**Decision: HTML email reports, not PDF attachments.**

This is better on its own merits — renders inline with no download step, works on
phones, and reuses the existing email template infrastructure. The two roadmaps
share branding helpers and nothing else.

---

## What already exists (most of the foundation)

| Capability | Location | Reuse |
|---|---|---|
| Branded HTML email assembly | `class-ga4-error-handler.php:215` (`send_notification()`) | Template shape, logo/site/property context wiring |
| Email template renderer | `class-ga4-error-handler.php:383` (`get_email_template()`) | Needs generalizing — see Phase 1 |
| `wp_mail()` + HTML headers + multi-recipient send | `class-ga4-error-handler.php:262-280` | Direct reuse, incl. multisite From handling |
| Site logo resolution (multisite-safe) | `class-ga4-error-handler.php:505` | Shared helper — also promoted by the print roadmap |
| Cron registration precedent | `multisite-analytics-ga4.php:319`, `class-ga4-migrator.php:223` | Pattern to follow |
| Send throttling | `class-ga4-error-handler.php:302` (`should_send_notification()`) | Pattern for duplicate-send guard |
| Global/network-aware options | `class-ga4-options.php` | Settings storage |
| Report data fetch + cache | `class-ga4-analytics-view.php:767` (`fetch_and_cache_data()`) | **Blocked — see Phase 0** |

The genuinely new work is scheduling, per-site preferences, cron fan-out safety,
and unsubscribe — not email rendering.

---

## Phase 0 — Decouple data fetching from the request context (prerequisite)

### Problem

Cron runs with **no logged-in user**. `current_user_can()` returns false for
every capability. The analytics view gates data access on current-user
capability checks in several places (`class-ga4-analytics-view.php:86, 211,
928, 1155`), and `get_widget_data()` sits behind that gating.

A scheduled job cannot call into that path. Two failure modes if this is ignored:

1. Cron silently gets no data (checks fail) — reports send empty.
2. Worse: capability checks are bypassed or loosened to make cron work, and the
   AJAX path inherits the weakened check — a privilege escalation.

### Work

1. Extract a context-free data provider: given `blog_id`, `property_id`, and a
   date range, return report data with **no** `current_user_can()` calls.
2. The existing AJAX/admin paths keep their capability checks and call the
   extracted provider *after* authorizing.
3. Cron calls the provider directly, having authorized differently — by the
   stored configuration itself (an admin configured this schedule and these
   recipients while authenticated).
4. Multisite: the provider must `switch_to_blog()` / `restore_current_blog()`
   around per-blog work, including in error paths (use try/finally).

### Acceptance

- Provider returns correct data with no current user set (test by running under
  `wp_set_current_user( 0 )`).
- Existing AJAX endpoints still reject unauthorized users — capability checks
  unchanged and independently tested.
- No `current_user_can()` call reachable from the cron path.

### Risk

Moderate. Touches the security boundary. This is where a careless refactor
introduces a real vulnerability — review with `wp-plugin-security-rules` applied.

---

## Phase 1 — Generalize the email template

### Problem

`get_email_template()` (`class-ga4-error-handler.php:383`) is error-specific: its
defaults are `error_message`, `steps`, `property_id`. A report needs stats,
tables, and a date range.

Note also that the WP.org review history for this plugin flagged an email
`<style>` block (see project memory). Whatever is done here must respect that
fix — inline styles only, no `<style>` element.

### Work

1. Extract the shared shell (logo header, site name, wrapper, footer) into a
   base template; make the body a slot.
2. Add a report body template: date range, stat cards as a table, top pages, top
   sources.
3. **Email HTML constraints:** tables for layout, inline styles only, no
   `<style>` block, no flexbox/grid, ~600px max width. Dark mode tokens do not
   apply — email clients do not inherit admin CSS.
4. Footer reuses the `beardo_ga4_report_footer` filter from the print roadmap so
   attribution stays consistent across both outputs.

### Charts in email

Email clients block JavaScript, so Chart.js cannot render. Options:

| Option | Cost | Recommendation |
|---|---|---|
| No charts — numbers/tables + "View full report" link | Low | **Start here.** Honest, cheap, and fine for a digest. |
| Server-rendered static chart images | High | Needs an image library or external service; images are blocked by default in many clients anyway. |
| Pre-rendered client-side, stored, attached | High | Requires a browser session — incompatible with cron. |

Start with tables and a dashboard link. Revisit only if users ask.

### Acceptance

- Error emails render identically to before (no regression to existing feature).
- Report email renders correctly in Gmail, Outlook, Apple Mail.
- No `<style>` block in output.

### Risk

Low-moderate. Main risk is regressing existing error notifications — cover them
with tests before refactoring.

---

## Phase 2 — Cron schedules and scheduling engine

### Work

1. **Register custom intervals** via the `cron_schedules` filter. WP ships only
   `hourly`, `twicedaily`, `daily`, `weekly`. Needed: `monthly`, `quarterly`,
   `annually`.
2. **Interval-based cron is approximate.** `wp_schedule_event()` fires on elapsed
   seconds, so "monthly" as 30 days drifts against calendar months. For
   calendar-aligned sends (1st of the month), run a **daily** cron that checks
   whether each schedule is due, rather than registering long intervals. This is
   the more robust design and is recommended.
3. Duplicate-send guard, following the `should_send_notification()` transient
   pattern — WP-Cron can fire twice under load, and duplicate reports are a
   visible embarrassment.
4. Record last-sent timestamp per site per schedule.
5. Handle `DISABLE_WP_CRON` / server-cron setups — document the requirement;
   do not assume WP-Cron fires reliably on low-traffic sites.

### Acceptance

- Schedules fire on the correct calendar boundary, not drifting by interval.
- Double-firing does not produce two emails.
- A site that missed a window (no traffic, cron never ran) sends on next run
  rather than silently skipping forever.

### Risk

Moderate. WP-Cron reliability is the perennial weak point; design defensively.

---

## Phase 3 — Multisite fan-out and API quota safety

This is the real complexity driver, not the email rendering.

### Problem

A network with 200 sites means 200 report generations on the same tick. Naive
implementation: 200 × N GA4 API calls in one cron run → request timeout, and
likely GA4 quota exhaustion (`rate_limited` is already a classified error at
`class-ga4-api.php:569`).

### Work

1. **Batch, do not fan out.** The due-schedule cron enqueues sites into a queue;
   a worker processes a bounded number per run (e.g. 10-20), rescheduling itself
   until drained.
2. Reuse cached data where fresh — `fetch_and_cache_data()` already caches per
   blog/range/type. A report for a range already cached costs zero API calls.
   Consider aligning report sends to just after a cache warm.
3. Respect the existing rate-limit classification: on `rate_limited`, back off
   and requeue rather than dropping the report.
4. Per-run execution time ceiling; never assume unlimited PHP execution.
5. Failure isolation: one blog erroring must not abort the queue.

### Acceptance

- 200-site network completes without timeout and without quota errors.
- A single failing site logs and continues.
- Re-running the worker does not duplicate sends (Phase 2 guard holds).

### Risk

High. The most likely source of production incidents in this feature.

---

## Phase 4 — Settings UI

### Work

Per-site settings (most useful) with network defaults:

| Setting | Notes |
|---|---|
| Enable scheduled reports | Off by default |
| Frequency | weekly / monthly / quarterly / annually |
| Recipients | Multiple; validate with `sanitize_email()`, reuse existing recipients pattern |
| Date range for the report | Should default sensibly per frequency (weekly→7 days, monthly→30 days) |
| Send day/time | Optional; keep simple initially |

1. Storage via `Beardo_GA4_Options` for network defaults; per-blog options for
   site-level overrides. Decide the precedence rule explicitly and document it.
2. Network admin: allow enabling across all sites with per-site opt-out.
3. Capability checks: `manage_options` per site, `manage_network` for network
   settings — match the existing pattern.
4. Nonces on all saves; sanitize all inputs.

### Acceptance

- Settings save/load correctly on single-site and multisite.
- Recipients validated; invalid addresses rejected with a clear message.
- Disabling stops sends immediately (checked at send time, not only at schedule
  time).

### Risk

Low-moderate. Standard settings work; multisite precedence is the fiddly part.

---

## Phase 5 — Unsubscribe and deliverability

Do not skip. Recurring mail to multiple recipients has obligations that one-off
error notifications do not.

### Work

1. **Unsubscribe link in every report.** A recipient who is not a WP user must be
   able to opt out — signed token (HMAC), not a guessable ID.
2. `List-Unsubscribe` header — meaningfully improves deliverability.
3. Unsubscribe must not require login; the token authorizes the action. Rate-limit
   the endpoint.
4. Bounce/failure handling: `wp_mail()` returning false should log and, after
   repeated failures, disable that recipient rather than retrying forever.
5. Document that reliable delivery needs SMTP configuration — default PHP mail
   from a WP host frequently lands in spam.

### Security

The unsubscribe endpoint is **unauthenticated inbound** — the highest-risk
surface in this feature. Apply `wp-plugin-security-rules`: signed tokens with
expiry, constant-time comparison (`hash_equals()`), no user enumeration through
the response, and rate limiting.

### Acceptance

- Unsubscribe works without login and cannot be forged or enumerated.
- Unsubscribed recipients are excluded from all future sends.
- Send failures are logged and eventually self-disable.

### Risk

Moderate-high — unauthenticated endpoint. Review carefully.

---

## Suggested sequencing

Ships in two meaningful milestones:

**Milestone A — single-site viable:** Phase 0 → 1 → 2 → 4 (single-site only)
→ 5. Delivers working scheduled reports for single-site and small networks.

**Milestone B — network scale:** Phase 3 + network settings. Required before
recommending on large multisite networks.

Milestone A is genuinely shippable alone. Do not attempt Phase 3 speculatively —
build it when a real network needs it, informed by actual data.

---

## Open questions

- Does the report reflect one site, or a network rollup? Per-site is assumed
  here; a network summary is a different (and larger) feature.
- Should reports include comparison deltas? Much more useful, but depends on
  Phase 2 of the charts roadmap. Worth sequencing after it.
- Retention: keep sent-report history, or fire and forget? Fire and forget is
  assumed; history means new storage.

---

## Relationship to other roadmaps

- **Print export:** shares the logo helper and the `beardo_ga4_report_footer`
  filter. Otherwise independent — neither blocks the other.
- **Charts and ranges:** Phase 2 (comparison deltas) would materially improve
  report content. Phase 1 (YTD / 12 months) gives quarterly and annual reports
  sensible ranges — arguably a soft prerequisite for those frequencies.
