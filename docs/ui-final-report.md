# Round 8 UI: final report (2026.11.55)

Round 8 reworked the admin panel's interface in six pull requests (P0 to P5, versions 2026.11.49 to 2026.11.55), from the
findings in [ui-audit.md](ui-audit.md) and the plan in [ui-roadmap.md](ui-roadmap.md). This report closes the round: what
changed, how the last pass was checked, and what is left.

Unchanged in the whole round: config keys, setting names, routes, log fields, reason codes, CLI commands, cron job names, file
formats, the guard's request path, authentication, roles, CSRF, permission checks, escaping and the updater. Two read-only query
parameters were added with approval (D5: `row`, `rid`, `frag` on the Request log; D7: `sort`).

## 1. Result

- The audit has 90 findings with a heading. 88 carry a "Fixed in P0 … P5" note; the last notes per phase are P0 6, P1 14, P2 15,
  P3 11, P4 19, P5 23. One of the P5 notes (FL-8) closed the finding only in part: its date range and Older pager were **Blocked**
  (new query parameters, not approved then). They were approved and done in P6 (2026.11.56).
- Not planned (decision D8 and the roadmap): PF-4 (move the inline script to a file; it needs the `.htaccess` allow-list
  extended) and PF-6 (compression is the host's; documented only).
- Every row of the roadmap's progress table is **Verified** (Change history since P6).

## 2. What each step changed

| Step | Version | Main changes |
|---|---|---|
| P0 | 2026.11.49 | Settings saves only the fields changed and names fields changed elsewhere (F-1); Export and Share link match the view (FL-1); the dashboard summary shows Critical alerts first (UX-1); F-3, F-4 |
| P1 | 2026.11.50 | Design tokens, the helpers in `panel/ui.php`, skip link and `main#main`, the seven menu groups (D6), the Settings sub-menu, 404 inside the layout, the sweep test at 768 / 1024 / 1280 px |
| P2 | 2026.11.51 | Forms: one shared form script (lock, unsaved warning, error summary), field errors kept with the typed value, read-only roles, F-5 (D4), F-6 to F-17 |
| P3 | 2026.11.53 | One filter bar on every list, chips, a phone drawer, saved filters per user; FL-3 to FL-13, including five backend filter bugs |
| P4 | 2026.11.54 | Tables (numbers, time zones, cut values, phone cards), Request log details on demand (D5), sorting (D7), dashboard cards and alert links, PF-1 |
| P5 | 2026.11.55 | Every page on the page header, breadcrumbs, one button scheme, the remaining pages (UX-3 to UX-13), the phone More sheet, the field helper everywhere, PF-5, the full pass below |

(2026.11.52 was the IP list deletion fix between P2 and P3.)

## 3. The full pass

Run on a throw-away copy of the panel with the layout test's sample data (`scripts/panel-layout-test.sh` setup), PHP's
built-in server, a local `redis-server` and Playwright Chromium. axe-core 4.14.1 was installed only in the session's scratch
directory, not in the repository (no new dependency).

| Check | Scope | Result |
|---|---|---|
| Layout | 25 pages (24 routes and sub-pages plus login) × 320, 375, 768, 1024, 1280, 1440 px × light, dark, as administrator | 0 pages with sideways scroll, 0 controls outside the screen, exactly one h1 on every page, no PHP warning |
| axe (WCAG 2.0 / 2.1 / 2.2 A and AA, best practice) | the same 25 pages × 375 and 1280 px × light, dark | first run: 3 rules (`nested-interactive`, `target-size` on Live and Request log; `scrollable-region-focusable` on GeoIP at 375 px); after the fixes: **0 violations** |
| axe and layout, other roles | Monitoring operator and Demo, 25 pages × 375 and 1280 px × light, dark | operator 0; Demo first run 1 rule (`scrollable-region-focusable`, the dashboard chart at 375 px); after the fix **0** |
| Colour contrast | part of axe in both themes | 0 violations |
| Keyboard | every page at 1280 px, light, three roles: Tab from the top, up to 60 stops or until a control repeats | every focused control was on screen and drew a focus indicator (outline, ring, or the chart's stroke); the first run found the Demo chart hours focusable without a name, now fixed |
| Browser suite | `scripts/panel-layout-test.sh` (layout test, UX test at 1600 / 390 / 360 px, sweep at 768 / 1024 / 1280 px) | 1195 PASS, 0 FAIL, including the new P5 checks |

Fixes made from the pass (all in 2026.11.55):

- Saved filters: the "?" help button was inside the `<summary>` (a control inside a control, and a 20 px target there). The help
  is now a line inside the panel.
- GeoIP: the compiled-files table scrolls on a phone and has no control inside; it now takes focus as a named region. Its source
  filter used two of four grid columns (value boxes about 60 px wide at 1280 px); it now uses two wide columns (309 px).
- Demo dashboard: without links the chart hours were SVG groups that Chrome made focusable (they have a focus listener) with no
  name; they are now `tabindex="0" role="img"` with the hour's numbers as the name.
- Rules: row buttons are named for the rule ("Delete: Scripted clients").
- Temporary decisions: the custom-minutes box cut its placeholder at 375 px; it is now wide enough.

## 4. Actions checked in the browser

With Redis running, at 1280 and 375 px unless noted (scratch scripts; the outcomes are in the progress table's Forms rows):
Request log and Live quick actions (the key appears in Redis); Temporary decisions Set time left (the key's TTL changes) and
Remove (the key is gone); Dashboard Pause all protection (asks on the page) and Start; Config file Save (asks, keeps the content,
says so). At 1280 px: Rules Switch off / on, Duplicate, Delete, Priority; IP lists Switch off / on, To Active, Delete; Look up a
visitor Block 15 min and Label as bot; Your labels Remove; GeoIP upload refused for a file that is not a database, Compile now,
Delete; Models Train, Promote disabled with its reason; Updates upload refused for a file that is not a release; My account
password (wrong current password refused; the new one signs in). 43 checks, 0 failed, no JavaScript error. Update apply,
verify and rollback through the web form are covered by `update-web-e2e` in `scripts/test-all.sh`.

## 5. PF-5, measured

Instrumented copy, counting real loads per request (before: 2026.11.54; after: 2026.11.55):

| Page | Call | Before | After |
|---|---|---|---|
| Dashboard | config load | 23 | 7 |
| Dashboard | rules parsed / IP lists parsed / snapshot decoded | 4 / 3 / 2 | 1 / 1 / 1 |
| Request log | config load / IP lists parsed | 9 / 21 | 5 / 1 |
| Live traffic | IP lists parsed | 20 | 1 |

The remaining config loads come from code that keeps calling the guard's `gv_cfg_load()` (sign-in, demo, monitoring); the
guard's own function is unchanged. The `VERSION` reads and the asset `md5_file` calls were not changed (low cost, not worth a
behaviour risk).

## 6. Decisions kept, and what is left

- **Models keeps two primary buttons**, one *Train* per model card: two independent tasks on one page. Every other page has at
  most one visible primary (counted at 1280 px).
- **Done in P6 (2026.11.56):** Change history date range and Older pager (FL-8), with the query parameters approved for it.
- **Not planned:** PF-4, PF-6.
- **Not run here:** PHP 8.0 and 8.5, Python 3.9, the Redis version matrix and the real web servers (Apache, OpenLiteSpeed) are
  SKIPPED by `scripts/test-all.sh` in this environment (see CLAUDE.md); they can be run with the manual `ci` workflow. The
  full pass used Chromium only (the challenge suite also runs Firefox).
- Screenshots of each step are linked from its pull request and are not kept in the repository.
