# Panel UI/UX roadmap (Round 8)

The plan for Phase B, built from the findings in [ui-audit.md](ui-audit.md); finding IDs (F-1, RA-5, …) refer to that file. A small P0
with the urgent fixes, then five PRs, in order.
Each is merged and deployed to production before the next starts.

## Rules that apply to every PR

These come from the Round 8 brief.

- **Testing:** `scripts/test-all.sh` in full with 0 FAIL, and its summary in the PR description. `update-prev-e2e` must pass.
- **Release:** `VERSION` and `CHANGELOG.md` are bumped, and the docs are updated.
- **Browser screenshots** of every changed page at 375, 768, 1280 and 1440 px. They are linked from the PR description and **not
  kept in the tree**: they are committed once on the PR branch (so the links work by commit) and removed in the next commit. The
  release ZIP is what the in-panel updater uploads. The updater itself accepts up to 30 MB (`GP_UPD_MAX_ZIP`), but PHP refuses
  a larger upload before the panel sees it: the smaller of `upload_max_filesize` and `post_max_size`, and `upload_max_filesize`
  defaults to 2 MB. **Soft warning, not a rule (2026.12.01):** a release ZIP over 2 MB is allowed (the updater takes up to 30 MB); a PR
  that takes it over 2 MB says so in its description, because a host still on PHP's default upload limit then has to raise
  `upload_max_filesize` and `post_max_size` (or install by hand) before it can update. At 2026.11.49 the ZIP was about 1.85 MB. Since
  2026.11.49 the Update page warns when PHP's limit is below 10 MB.
- **What stays unchanged:** routes, parameters, config keys, reason codes, log fields, file formats, auth, roles, CSRF, escaping and the
  updater.
- **Backend changes** only for a verified bug: the smallest fix, with a test, listed in the report.
- **This progress table** is updated in each PR.

## Order and content

### P0: Urgent fixes (2026.11.49)

Added after Phase A, at the operator's request: only the Critical finding and the High findings that lose or misreport data, each with
a test.

- **F-1** (Settings): the form sends the value each field showed (`orig[KEY]`). Save writes only the fields the user changed. A field that
  was also changed elsewhere after the page opened (another tab, another user, the Config file page) is not saved: the page names it
  ("Label (key)") and shows the value now in force next to it. The user's other changes are saved. An untouched page saves nothing.
- **F-3** (Settings): a line in a "name: value, value" box (`log_sample_params`, `bot_suffixes`) without a colon, without a name or
  without values is refused with its line number. It is no longer silently dropped, and nothing is written.
- **F-4** (IP lists editor): a refused save keeps the pasted entries and the chosen mode in the form.
- **FL-1 / FL-2** (Request log): *Export CSV (this page)* and *Share link* carry the page on screen: position and direction, or the jump
  time, page size and the exclusions toggle. The CSV has the same rows as the table.
- **UX-1** (Dashboard): the summary card counts open alerts by level ("N Critical", "N Warning") and is red while a Critical alert is
  open, amber while only warnings are open, and never green while one is open. The attention list moves directly under the summary
  while alerts are open, with Critical alerts first. The panel's alert levels are Critical and Warning; there is no separate "High"
  level.

Backend files changed for these bugs: `panel/config_io.php` (the Settings form reader, moved from `panel/index.php` so the self-test can
call it), `panel/index.php` (the `settings` POST handler), `panel/iplists.php` (the draft keeps the input). Screenshots at 375, 768,
1280 and 1440 px are in the P0 pull request description (see the screenshot rule above).

### P1: Foundation

1. **`docs/design-system.md`.** Extend the tokens in `app.src.css`; do not replace them. It covers:
   - type scale, spacing, radius and shadows;
   - buttons: primary, secondary, danger and quiet, with one primary per view (UX-3, UX-4);
   - inputs, selects and toggles, with the field pattern `<label for>`, the help button outside the label, the error under the field and a
     summary at the top (RA-5);
   - badges, alerts and toasts;
   - empty, loading and error states;
   - tables, dialogs and filter controls;
   - responsive and accessibility rules: focus ring at 3:1 or better (RA-8), tap targets of 24 px or more (RA-11), scroll padding for the
     fixed bars (RA-6).
2. **Render helpers** in `panel/ui.php`. Extend the existing file first; split it only if it grows past about 400 lines.
   - `gp_page_header(title, description, meta, primary action)`
   - `gp_breadcrumbs()`
   - `gp_button()`
   - `gp_field()` (label, input, help, error)
   - `gp_alert()`
   - `gp_empty_state()`

   The existing `gp_tabs_*`, `gp_msg` and `gp_tip` stay and are reused.
3. **Page shell** in `views/layout.php`:
   - a skip link and `<main id="main">` (RA-7);
   - the role banner after the page header (UX-14);
   - the menu item highlighted by hash for the Never-check list (NAV-1);
   - the tab script opens the panel that holds a `#f-…` deep link (NAV-2);
   - distinct menu icons (NAV-10);
   - `scroll-padding` for the bottom bar and the Save bar (RA-6);
   - a "Page not found" page inside the layout (NAV-11).

   The menu regrouping (NAV-7) is in P1 **only if approved** (decision D6).
4. **Two pages** use the helpers to prove them:
   - **Dashboard header area:** the summary card tinted by the worst alert, and the Critical rows lifted under it (UX-1).
   - **Settings:**
     - a vertical sub-menu in four groups, with every `#set-…` hash kept (NAV-3);
     - each field's source shown ("from the config file" / "set in the panel"), with Reset next to the field;
     - the F-2 note.
5. **Layout test:** `scripts/panel-layout-test.sh` gains a page sweep at 768 and 1024 px (1280 px added in P1: RA-2 shows there).
   - The sweep checks page overflow, any column under 30 px wide and any control outside its container. It would have caught RA-1 and RA-2.
   - It also checks that every `main` input has a label (RA-5 guard).
   - Budget: the run is about 3.5 min today, and the sweep adds an estimated 20 s. The total must stay under 6 min.

### P2: Forms

1. **Critical and High fixes:**
   - **F-1:** the stale-page overwrite. Backend fix in `index.php` and `config_io.php`, plus a self-test.
   - **F-3:** report the bad "name: values" lines as a field error. Backend fix in `index.php`, plus a self-test.
   - **F-4:** keep the IP list text in the draft. Backend fix in `iplists.php`, plus a self-test.
2. **One form behaviour everywhere** (one inline script, `form[data-gp-form]`):
   - the button is locked while saving (F-13);
   - a warning before leaving with unsaved changes (F-12);
   - the error next to the field plus a summary at the top, and only one banner (F-16);
   - input kept after an error (F-6, F-10, entries);
   - post-redirect-get everywhere, including What-if test (F-9).
3. **Medium fixes:** F-5 (per decision D4), F-7, F-8, F-10, F-11, F-15, F-17, and the F-14 behaviour per decision D3.
4. **Read-only roles:** editors open read-only, and "New …" buttons are hidden for roles without POST (UX-2).
5. **Pages converted to the P1 field helper:** Rules editor, IP list editor, Users, My account, Temporary decisions, Updates, GeoIP. This
   fixes RA-5 and RA-10 on those pages.

**Delivered in 2026.11.51:** items 2 to 4 (item 1 was done in P0). Item 5 is moved to P5: see the progress table.

### P3: Filter system

1. **One filter component**, built on `gp_filter_*`. The URL format, server-side filtering and the day pager stay as they are.
   - **Quick filters** in a toolbar: Action, Path, IP address, User-Agent, Query parameter, time range.
   - **More filters** for the rest:
     - Method, Device, Query string, Country, ASN, Reason codes, Response status;
     - IP list at request time, IP list name, Bot verification, Token;
     - Temporary decision, and the effective-score range (FL-3, FL-4).

     They open in a panel on desktop and in a drawer on a phone, with Apply and Clear always visible (TB-3, UX-11).
   - **Only the operators listed in [ui-audit.md §4](ui-audit.md#4-filters).**
   - **Field-aware controls:**

     | Control | Fields |
     |---|---|
     | Select | Action, Method, Status, Bot verification, Token |
     | Searchable select | Country |
     | Multi-select | Reason codes |
     | Key + value | Query parameter |
     | Text | User-Agent, Path, IP address |

   - **Chips** for every active key, with remove and "Clear all" (FL-3).
2. **Saved filters** per user:
   - stored in `data/panel/filters-<user>.json` (admin and operator only);
   - name, load, rename and delete;
   - written with the same atomic write and lock as the overlay;
   - each action audited.
3. **The component everywhere:** Live traffic, Request log, Rules (FL-9), IP lists (FL-12), Change history (FL-8), Temporary decisions (FL-6),
   Look up a visitor (FL-10) and Users.
4. **Bugs:**
   - FL-1 and FL-2, per decision D1;
   - FL-5, FL-6 and FL-7;
   - FL-11 (`ci` flag on `act`).

**Delivered in 2026.11.53:** items 1 to 4, plus FL-13. Notes:
- Saved filters are on the Request log and Live traffic (the two pages with a long filter). They are sent to `?r=account` with
  `do=filters`, an action the ACL allows for the operator (the rest of the account route stays admin-only); the demo role sees no panel.
- The ui-audit FL-8 "date range and Older pager" for Change history is not done here (done in P6, 2026.11.56).
- The Look up a visitor page still reads plain days only (FL-10); its empty state links to the Request log, which reads compressed days.

### P4: Tables and dashboard

1. **One table helper:**
   - numbers right-aligned with tabular digits (TB-6);
   - truncation with the full value on hover and tap (TB-8, TB-9);
   - a sticky header on long tables;
   - one pager pattern;
   - empty, loading and error states;
   - row actions as labelled buttons (TB-10);
   - cards or a scroll cue on a phone (TB-7).
2. **Request log and Live rows:**
   - container-query layouts that never squeeze a column below its minimum (RA-1, RA-2, RA-3);
   - one Details control per row (TB-4);
   - table semantics (TB-5);
   - a real Details button on Live rows (RA-12);
   - a modal drawer on a phone (RA-13);
   - reason-code contrast (RA-9);
   - Request log details rendered lazily, per decision D5 (PF-2).
3. **Sorting** only where the backend can sort in memory: Rules, IP lists, Users and Your labels. Each needs a decision on the new `sort`
   parameter (D7).
4. **Dashboard:**
   - consistent card sizes;
   - no number repeated between the top and Details;
   - every alert row links to the page that fixes it (UX-16);
   - the inactive chart tab rendered lazily (PF-3);
   - the cron-check negative result cached (PF-1, backend fix plus a test).
5. **Time zone:** one zone, labelled (TB-11).

**Delivered in 2026.11.54:** items 1 to 5, plus RA-15 and RA-18. Notes:
- D5: the Request log row is read again by byte offset and request id (`?r=logs&date=&row=&rid=`, `frag=1` for the bare panel); a row
  that moved (the day was archived or merged) answers 404 with a short note. The page carries no detail panel any more.
- D7: `?sort=` on Rules (a *Sort* row of links above the cards, since Rules has cards, not a table), IP lists (the Lists table),
  Users and Your labels. Other tables are not sortable (the Request log and Live are read in log order).
- "One pager pattern" is the Request log's First / Older / Newer / Last; Change history got its Newest / Older pager in P6 (2026.11.56, ui-audit FL-8); Live traffic is a stream, not paged.
- Cards on a phone are used where a table is a list of records with actions (Users, IP lists, Your labels); the other tables keep
  the scroll box with its cue.
- The dashboard's other tab sets (the top lists) are not lazy; PF-3 asked for the inactive chart tab.

### P5: Rollout, responsive and accessibility pass, final report

1. **Every remaining page** on the shell and the helpers:
   - Models (UX-6), Health and tasks (UX-7), Temporary decisions (UX-9), Rules editor (UX-10), Users (UX-12);
   - testers (UX-13), Change history, Your labels, Updates, Config file (RA-4, NAV-9), GeoIP, the login page (RA-14);
   - breadcrumbs on all sub-pages (NAV-5) and IP lists sub-pages (NAV-4);
   - the phone More sheet (NAV-8, NAV-12) and UX-8;
   - the remaining Low items: RA-14 to RA-18, NAV-13, PF-5.
2. **A full pass** at 320, 375, 768, 1024, 1280 and 1440 px, in light and dark, with the keyboard and with axe.
3. **`docs/ui-final-report.md`**, plus updates to docs/09.

**Not planned** (Low; it would need the `.htaccess` allow-list extended):
- PF-4, the inline script moved to a file (decision D8);
- PF-6, compression (documented only).

**Done in P5 (2026.11.55).** Every item above, with the evidence in the progress table; the full pass and what remains are in
[ui-final-report.md](ui-final-report.md). One part is **Blocked**: the Change history date range and Older pager (FL-8) need new
query parameters, which are not approved. Backend files changed (PF-5 and the button wording, no behaviour change to data):
`panel/config_io.php` (`gp_cfg()`), `panel/data.php`, `panel/rules.php`, `panel/iplists.php`, `panel/geo.php`, `panel/health.php`,
`panel/index.php`, `panel/replay.php` (callers of `gp_cfg()`), `panel/overrides.php` (button order and kinds), `panel/users.php`
(`GP_USERS_FILTER_FROM`), `panel/filters.php` (Apply secondary), `panel/savedfilters.php` (the help line), `panel/dash.php` (named
chart hours for the Demo role).

### P6: Change history range and pager (2026.11.56)

The part of P5 that was Blocked, now approved: new read-only query parameters on `?r=audit`.

- `from` and `to` (a day, `YYYY-MM-DD`, in the panel's time zone; both ends included) as two date fields in the filter bar,
  each with a chip. A value that is not a real day is not used, and the page says so. A reversed range is swapped.
- `before` (a byte offset in the trail): the *Older* link of a full page of 200 entries; *Newest* goes back to the start.
  The trail is append-only and in time order, so the end of the range is found by a binary search on the file and the page
  is read backwards from there; a page reads at most 4 MiB and says so when it stopped there.
- Same route, ACL (`GET` operator), escaping and filters (`event`, `actor`, `q`); every link keeps them.
- Evidence: `panel-selftest.php` "FL-8 range", "FL-8 seek", "FL-8 pager", "FL-8 cap", "FL-8 view" (against a linear scan of
  a 600-entry trail with a damaged line); `panel-ux-test.js` "FL-8" at 1600, 390 and 360 px.
- Backend files: `panel/config_io.php` (`gp_audit_range`, `gp_audit_seek_ts`, `gp_audit_page`), `panel/index.php` (the route
  reads the page), `panel/views/audit.php`, `panel/lang.php`.

### P7: Live traffic controls and the Route / query column (2026.11.57)

Labels and presentation only (no route, setting, log field or query parameter changes).

- Live: the controls collapse into one slim bar (active filter chips, *Filters (N)*, *Pause* / *Resume*, *View settings* for the
  rest); open / closed is kept per browser (`localStorage` `gp_live_ctl`, wrapped in try/catch; closed by default). The table starts
  within the first screen at 1280 px.
- The two Clear buttons are *Clear filters* (filter panel) and *Clear screen* (View settings).
- *Top right now* moves from the side column to a closed panel below the table.
- A *Route / query* column after Request on Live and the Request log; percent-encoded paths and queries shown decoded (bidi and
  control characters stay encoded), the raw value in Details, the hover title, copy and export.
- One table style on both pages: centred headers, a border on every cell (`--gp-grid`), consistent widths, numbers at the end.
- Evidence: `panel-selftest.php` "Round 8 P7"; `panel-ux-test.js` "P7" at 375 / 768 / 1280 / 1440 px, light and dark; screenshots
  linked from the PR.
- Backend files (presentation): `panel/ui.php`, `panel/filters.php`, `panel/views/live.php`, `panel/views/logs.php`,
  `panel/views/layout.php`, `panel/lang.php`, `panel/assets/app.src.css`.

## Decisions needed before P1 (answered)

The operator's answers are in the last column; they replace the recommendations where they differ.

| # | Question | Recommendation | Answer |
|---|---|---|---|
| D1 | **FL-1 / FL-2.** "Export CSV (this page)" and Share do not carry the page position, size, jump time or exclusions toggle. The brief says to keep Share and CSV "exactly as they behave today". Fix them to match their labels, or keep the behaviour and rename the button ("Export CSV: newest page")? | Fix: both use the current view URL. | Fix both to match the view on screen. Done in P0. |
| D2 | **F-1 conflict rule.** Two options: (a) refuse the whole save when anything changed since the page opened; (b) write only the fields this user changed, and refuse just the fields that also changed on the server. | (b): it loses nothing and never blocks an unrelated save. | (b): save only the changed fields; refuse only the fields that also changed elsewhere, naming them. Done in P0. |
| D3 | **F-14.** When a Settings value is set back to the config.php value, should the panel remove the key from the overlay (follow the file again) or keep it pinned as today? | Remove it. The comment in `config_io.php:252-254` already says pinning is unwanted. | Remove the key from the panel settings file and show "from config file" next to the field. In P2 (not P0). |
| D4 | **F-5.** Under "Replace all", should an empty box empty the list (the preview shows "Removed: N", and Confirm is required), or keep the entries, with the help text corrected? | Empty the list, behind the existing preview and Confirm. | Empty the list, only behind the existing preview and Confirm; the preview says in red "removes all N entries". In P2. |
| D5 | **PF-2, the Request log details.** (a) `<template>`: no backend change, fewer DOM nodes, same bytes. (b) Fetch on demand: a new read-only GET parameter on `?r=logs`, about 95 % fewer bytes. | (b), if a new parameter is acceptable under rule 2; otherwise (a). | (b): load each detail panel on demand with the new read-only query parameter; same permissions and escaping. In P4. |
| D6 | **NAV-7.** May the menu be regrouped as in ui-audit.md §3: GeoIP into Protection, and new Settings and People groups? It keeps every item, but changes O1's grouping. | Yes, in P1. | Yes, this regrouping once; the menu stays fixed after it. |
| D7 | **Sorting (P4).** It adds an optional `sort=` parameter to Rules, IP lists, Users and Your labels. | Yes, on those four only. | Yes. |
| D8 | **PF-4.** Move the 17 KB inline layout script to a cached `assets/app.js`? This needs the `.htaccess` allow-list extended and an updater test. | Not in Round 8. | Not in Round 8. |
| D9 | **Known problems** from the operator. The prompt still had the placeholder line, so none are included. | Send them before P1 if there are any. | None for now. |

## Progress table

Status values: Not started / In progress / Implemented / Verified / Blocked. A row is **Verified** only with a test or screenshot as
evidence. At the end of Phase A every row was "Not started"; the evidence column names the audit findings, and for a Verified row the
tests and screenshots.

### P0

| Fix | Page | PR | Status | Evidence |
|---|---|---|---|---|
| F-1 stale save: only changed fields, conflicts named | Settings | P0 | Verified | `panel-selftest.php` "F-1" (10 checks); `panel-ux-test.js` "P0 F-1" (two pages); screenshots `settings-conflict-*` |
| F-3 bad "name: value" lines refused with line number | Settings | P0 | Verified | `panel-selftest.php` "F-3" (4); `panel-ux-test.js` "P0 F-3"; `settings-bad-line-*` |
| F-4 refused save keeps the pasted entries and mode | IP lists editor | P0 | Verified | `panel-selftest.php` "F-4"; `panel-ux-test.js` "P0 F-4"; `iplists-kept-*` |
| FL-1 / FL-2 Export CSV and Share link carry the view | Request log | P0 | Verified | `panel-ux-test.js` "P0 FL-1" (n=100, first page, n=50, jump time, older page: CSV rows = table rows; Share = Export without `export=csv`); `logs-export-*` |
| UX-1 summary by level, never green with an open alert, Critical first | Dashboard | P0 | Verified | `panel-selftest.php` "UX-1" (4); `panel-ux-test.js` UX-1 check at every width; `dashboard-*` |


### Foundation and cross-cutting

| Task | Page or component | PR | Status | Evidence |
|---|---|---|---|---|
| Design system doc | `docs/design-system.md` | P1 | Verified | the document (tokens, type scale, buttons, fields, status, states, tables, dialogs, filters, responsive and accessibility rules) |
| Page header, breadcrumbs, button, field, alert and empty-state helpers | `panel/ui.php` | P1 | Verified | `panel-selftest.php` "gp_field", "gp_fid", "gp_button", "gp_alert", "gp_empty_state", "gp_breadcrumbs", "gp_page_header"; used by Dashboard, Settings and the 404 page |
| Skip link, focus rings, scroll padding, tap targets | layout, `app.src.css` | P1 | Verified | `panel-selftest.php` "RA-7"; `panel-ux-test.js` "P1 RA-7" (first Tab, focus on main) and "P1 RA-6" (40 Tab stops on a phone, none under a bar); RA-8 / RA-11 in the CSS (2 px accent outline, 24 px check boxes and help buttons); screenshots |
| Menu highlight, deep links, icons, 404 inside the layout | layout | P1 | Verified | `panel-selftest.php` "NAV-10" (19 distinct icons), "router: an unknown route answers 404", "layout (operator)"; `panel-ux-test.js` "P1 NAV-1", "P1 NAV-2", "P1 NAV-11"; `panel-layout-test.js` 404 for operator and demo; screenshots `404-*` |
| Menu regrouping | layout | P1 | Verified (D6: yes) | `panel-selftest.php` "menu (admin): seven groups", operator and demo; `panel-ux-test.js` menu groups at every width; screenshots |
| Layout test at 768 and 1024 px (and 1280 px), plus the label check | `scripts/panel-layout-test.*`, `scripts/panel-sweep-test.js` | P1 | Verified | the sweep failed on master (RA-1 at 768 / 1024, RA-2 at 1280, RA-5 on 15 pages) and passes now: "OK: panel sweep at 768 / 1024 / 1280 px passed" |
| Form behaviour script (lock, unsaved warning, PRG, errors) | layout | P2 | Verified | `panel-selftest.php` "F-12/F-13" (the script and `data-gp-form` on the editors); `panel-ux-test.js` "P2 F-13" (POST held 900 ms: button disabled and busy, a second press and a second submit send nothing, 1 POST), "P2 F-12" (leaving a changed Settings form asks; Save does not); `panel-layout-test.js` refused Settings save: one summary, focused |
| Read-only roles: view instead of edit | Rules, IP lists, Look up a visitor, Request log, Live | P2 | Verified | `panel-selftest.php` "UX-2" (rules list and editor, operator and admin); `panel-ux-test.js` "P2 UX-2" as operator (no New buttons on Rules and IP lists, View, read-only note, no Save); Quick block hidden on Look up a visitor and Request log; Live already hid its quick actions; screenshot `p2-rules-readonly-*` |
| P2 item 5: the field helper on Rules editor, IP list editor, Users, My account, Temporary decisions, Updates, GeoIP | those views | P2 → P5 | Verified | the forms call `gp_field()` (and the converted fields `gp_fid()`); `panel-selftest.php` "P2 item 5" (My account, GeoIP, Rules, IP lists, Temporary decisions); the sweep's label check at 768 / 1024 / 1280 px and axe `label` (0 violations) on every page |
| Filter component | `panel/filters.php` | P3 | Verified | `gp_fbar_html` / `gp_filter_form_html`; `panel-selftest.php` "Round 8 P3" section; `panel-ux-test.js` "P3 TB-3", "P3 UX-11", "P3 FL-3 / FL-11" (drawer at 390 / 360 px with Apply and Clear on screen, Esc, chips, Clear all, country search); screenshots `p3-*` |
| Saved filters | `data/panel/` | P3 | Verified | `panel/savedfilters.php` (`filters-<user>.json`, lock + atomic rename, audited `filter_*`); `panel-selftest.php` "Saved filters" (ACL, limits, names, rename clash, other user's file); `panel-ux-test.js` "P3 saved filters (operator)" (save, load, rename, delete, Change history) |
| Table helper | `panel/ui.php`, `app.src.css` | P4 | Verified | `gp_trunc` / `gp_cut`, `gp_th_time` / `gp_tz_label`, `gp_sort_*`, `.gp-num`, `.gp-table-long`, `.gp-table-cards`, `.gp-td-act`; `panel-selftest.php` "Round 8 P4" (TB-6 / TB-7 / TB-8 / TB-9 / TB-10 / TB-11, D7); `panel-ux-test.js` "P4 TB-7" (cards on a phone); sweep at 768 / 1024 / 1280; screenshots `p4-*` |
| Responsive and accessibility pass, final report | all | P5 | Verified | the P5 full pass (axe 4.14.1, 0 violations; keyboard walk; 320 to 1440 px, light and dark; see [ui-final-report.md](ui-final-report.md#3-the-full-pass)); [ui-final-report.md](ui-final-report.md); RA-14, RA-16, RA-17 in `panel-selftest.php` "P5"; RA-18 was fixed in P4 |

### Pages

| Page (`?r=`) | Work | PR | Status | Evidence |
|---|---|---|---|---|
| Login | heading, field helper | P5 | Verified | `panel-selftest.php` "RA-14" and "shell: no view writes its own <h1>"; axe and keyboard in the full pass; screenshots `p5-*` in the pull request |
| Dashboard (`dashboard`) | header (summary by severity and Critical rows first are done in P0) | P1 | Verified | `gp_page_header` with the mode pill and Pause; `panel-ux-test.js` UX-1 and kill-switch checks; screenshots `dashboard-*` |
| Dashboard | cards, duplicated numbers, alert links, lazy tab, cron cache | P4 | Verified | UX-16, PF-1, PF-3, RA-18: `panel-selftest.php` "UX-16" (3), "PF-1" (5), "PF-3", "RA-18", the tiles; `panel-ux-test.js` "P4 PF-3", "P4 UX-16"; 3,269 → 2,222 elements; six tiles of one height at 1280 px; screenshots `p4-*` |
| Dashboard, demo view | shell | P5 | Verified | NAV-12: `panel-selftest.php` "NAV-12" (2 bar items, no More); the demo chart hours are named keyboard stops (`panel-selftest.php` "P5 axe (Demo dashboard)"); full pass as the Demo user: 0 axe violations, 0 layout problems |
| Live traffic (`live`) | filter component | P3 | Verified | `panel-selftest.php` "FL-5"; `panel-ux-test.js` "P3 Live" (chips, Clear all, remembered interval: FL-13), "P3 FL-7" (cookies cleared: polling stops, session message); screenshots `p3-live-*` |
| Live traffic | rows, drawer, contrast | P4 | Verified | RA-2, RA-3, RA-12, RA-13, TB-5, TB-8, RA-9: `panel-selftest.php` "RA-12", "RA-13"; `panel-ux-test.js` "P4 RA-12 / RA-13" (Enter opens, modal and inert on a phone, Esc returns the focus) at 390, 360 and 1600 px; sweep at 1280; screenshots `p4-*` |
| Request log (`logs`) | filter component (Share and CSV are done in P0) | P3 | Verified | `panel-ux-test.js` "P3 TB-3", "P3 UX-11", "P3 FL-3 / FL-11"; P0 FL-1 / FL-2 checks still pass; screenshots `p3-logs-*` |
| Request log | rows, lazy details | P4 | Verified | RA-1, TB-4, TB-5, PF-2 (D5), RA-15: `panel-selftest.php` "D5 gp_logp_row" (plain, gz, wrong id, mid-line, outcome line), "D5 route", "PF-2", "TB-4", "TB-5", "RA-15", the XSS checks over the fragment; `panel-ux-test.js` "P4 D5" (one fetch, toggle, page without JavaScript, 404); 1,055,866 → 232,822 bytes; sweep at 768 / 1024; screenshots `p4-*` |
| Live traffic | slim controls bar, Clear filters / Clear screen, Top right now below the table | P7 | Verified | `panel-selftest.php` "Round 8 P7" (slim bar, View settings, two Clear names, no drawer, Top right now after the table, the script's memory and Clear screen); `panel-ux-test.js` "P7" at 375 / 768 / 1280 / 1440 px, light and dark (closed by default, table top within the first screen, Enter opens, remembered after a reload, Esc returns focus, Clear screen keeps the filters and the position); screenshots in the PR |
| Live traffic and Request log | Route / query column, readable paths, gridded table | P7 | Verified | `panel-selftest.php` "Round 8 P7" (decoder vectors, route / `_route_`, escaping, the Request log column and raw Details); `panel-ux-test.js` "P7" (same texts on both pages, bidi mark stays encoded, the Live script equals the PHP vectors, centred headers, cell borders, numbers at the end, columns line up); FL-1 export check still passes (raw path in the CSV); screenshots in the PR |
| Look up a visitor (`identity`) | breadcrumb, filters, empty state, row actions | P3, P5 | Verified | FL-10 (P3); UX-8 and NAV-5: `panel-selftest.php` "UX-8", breadcrumb "Look up a visitor › Visitor <id>"; full pass; screenshots `p5-*` in the pull request |
| Temporary decisions (`overrides`) | form errors and input, filter cap, wording | P2, P3, P5 | Verified | F-10 (P2), FL-6 (P3); UX-9: `panel-selftest.php` "UX-9"; RA-10 label check; retime and clear in the browser with Redis (see Forms) |
| Rules (`rules`) list | filters, sort, buttons | P3, P4, P5 | Verified | FL-9 (P3), D7 (P4); UX-4: `panel-selftest.php` "UX-4 Rules"; UX-3: row buttons named for the rule (`panel-selftest.php` and `panel-ux-test.js` "P5 UX-3"), Delete is danger |
| Rules editor (`rules&edit=`, `&new=1`) | messages, version check, labels, breadcrumb | P2, P5 | Verified | F-7, F-8, F-13 (P2); UX-10 / NAV-5: `panel-selftest.php` "UX-10 / NAV-5", `panel-ux-test.js` "P5 NAV-5" (breadcrumb and h1 at every width); screenshots `p5-*` in the pull request |
| IP lists (`iplists`) Lists | tabs, sort, buttons | P4, P5 | Verified | P4 rows as before; NAV-4: `panel-selftest.php` "NAV-4", `panel-ux-test.js` "P5 NAV-4" (`?list=` opens Entries, `?edit=` the editor, the breadcrumb names the list); UX-3: create buttons secondary, Delete danger, Compile now primary only while changes are pending |
| IP lists editor | Replace all, version check, clean preview (input kept is done in P0) | P2 | Verified | F-5, F-8 (see the Forms table); UX-15: `panel-selftest.php` "page, a clean preview" (no "lines not accepted" box, no error badge); screenshot `p2-iplists-remove-all-*` |
| IP lists Entries | input kept, filter, messages | P2, P3 | Verified | F-16 (P2); FL-12: `panel-selftest.php` "FL-12" (Family and Status pick lists, no-match message); screenshots `p3-iplists-*` |
| IP lists Auto-updated lists | messages | P2 | Verified | `panel-selftest.php` "F-16": a refused feed says "Not saved: check the fields marked below" (no extra invalid-lines banner) |
| IP lists Lookup tester, Compile | shell | P5 | Verified | UX-13: every tester is "Test a request" with links to the other two (`panel-selftest.php` "UX-13"); RA-16: no empty `<th>` (`panel-selftest.php` "RA-16"); full pass |
| GeoIP (`geo`) | field helper, tester | P2, P5 | Verified | RA-5 and P2 item 5 (`panel-selftest.php`); UX-13; RA-16; the compiled-files table is a focusable region and the source filter uses two wide columns (`panel-selftest.php` "P5 axe (GeoIP)"); screenshots `p5-*` in the pull request |
| What-if test (`replay`) | PRG, slider labels | P2 | Verified | `panel-selftest.php` "F-9" (`gp_replay_query`); `panel-ux-test.js` "P2 F-9" (after the action the page is a GET with `run=1` and the values, message next to the buttons); slider labels by the P1 sweep |
| Bot-detection models (`models`) | headings, Promote | P5 | Verified | UX-5, UX-6: `panel-selftest.php` "UX-6 Models" (plain names as headings, Train primary, Promote secondary and disabled with its reason). Each model card keeps its own Train button, so the page has two primaries, one per card (a decision, see the final report) |
| Your labels (`labels`) | table, row button names, sort | P4 | Verified | TB-10, D7: `panel-selftest.php` "D7 sort= is on ..."; cards on a phone; screenshots `p4-labels-*` |
| Health and tasks (`jobs`) | card titles, breadcrumb, table | P4, P5 | Verified | PF-1, TB-11 (P4); UX-7: `panel-selftest.php` "UX-7", `panel-ux-test.js` "P5 NAV-5 / UX-7" (breadcrumb, h1 with the task name, back link) |
| Updates (`update`) | field helper, confirm ticks kept, breadcrumb | P2, P5 | Verified | the page header, no empty `<th>` (`panel-selftest.php` "RA-16"); the upload field through `gp_field()`; upload refused in the browser (see Forms); full pass |
| Settings (`settings`) | sub-menu, value source and reset | P1 | Verified | `panel-selftest.php` "settings view: four headed groups", "Set in the panel ... Reset", "settings view (F-2)"; `panel-layout-test.js` settings tabs (desktop list, phone select); `panel-ux-test.js` "P1 field source" (change, Reset back), "P1 F-2"; screenshots `settings-*` |
| Settings | reset message, empty number, value from config file (stale save and params are done in P0) | P2 | Verified | `panel-selftest.php` "F-11", "F-14", "F-15", "F-16"; `panel-ux-test.js` "P2 F-15/F-16", "P2 F-11", "P2 F-14"; screenshot `p2-settings-error-summary-*` |
| Config file (`config_file`) | breadcrumb, phone overflow | P5 | Verified | RA-4: the path wraps (`.gp-wrap-any`), 0 px overflow at 320 and 375 px in the full pass; NAV-9: breadcrumb "Settings › Config file" (`panel-selftest.php` "NAV-9") |
| Users (`users`) | create input kept, role and disable, layout | P2, P4, P5 | Verified | F-6, F-17 (P2); P4 rows as before; UX-12: `panel-selftest.php` "UX-12", `panel-ux-test.js` "P5 UX-12" (one closed Manage per row, opens with Enter; New user in the header; the filter only above 10 users) |
| Change history (`audit`) | filter, values, date range, pager | P3, P4, P6 | Verified | FL-8 (registry and actors) Verified in P3; TB-9 Verified in P4; the page header in P5 (`panel-selftest.php` "shell: no view writes its own <h1>"); the date range and the Older pager in P6 (`panel-selftest.php` "FL-8 range / seek / pager / cap / view", `panel-ux-test.js` "FL-8") |
| My account (`account`) | field helper | P2 | Verified | RA-5 / P2 item 5: three `gp_field()` calls (`panel-selftest.php` "My account"); NAV-6: My account is first in the phone More sheet (`panel-selftest.php` sheet check); the password change in the browser (see Forms) |
| Phone bottom bar and More sheet | shell | P5 | Verified | NAV-8: the sheet leaves out the bar's items and names the current page at the top (`panel-selftest.php` "NAV-8", `panel-ux-test.js` More-sheet checks); NAV-12 (demo: no More); screenshots `p5-*` in the pull request |

### Forms

| Form | PR | Status | Evidence |
|---|---|---|---|
| Settings save | P2 | Verified | F-1, F-3 in P0; F-2 in P1; F-12, F-15, F-16 in P2: `panel-selftest.php`, `panel-ux-test.js` "P2", `panel-layout-test.js` (one summary) |
| Settings reset | P2 | Verified | `panel-selftest.php` "F-11", "F-14"; `panel-ux-test.js` "P2 F-11", "P2 F-14" |
| Config file save | P2 | Verified | browser check at 1280 and 375 px: Save asks first, keeps the content and shows the message (P5 action run, screenshot `p5-config-save`) |
| Rules save and preview | P2 | Verified | `panel-selftest.php` "F-7" (priority, expiry, pow bits each with its own message), "F-8" (a save over a newer rule is refused, the form keeps the input); F-13 by the shared script |
| Rules row actions | P2 | Verified | browser check: Switch off / on, Duplicate, Delete (asks first), Priority ↑; every button named for its rule; `panel-ux-test.js` "P5 UX-3" |
| IP list preview and save | P2 | Verified | F-4 in P0; `panel-selftest.php` "F-5" (3), "F-8" (2); `panel-ux-test.js` "P2 F-5": the editor opens in Replace all and a deleted line is removed (Removed: 1, Confirm), then an empty box shows "Removes all 2 entries" in red and Confirm empties the list; screenshot `p2-iplists-remove-all-*` |
| IP list row actions | P2 | Verified | browser check: Switch off / on, To Active, Delete (asks first); named for the list (TB-10, P4) |
| IP list entry add and remove | P2 | Verified | `panel-selftest.php` entries: an unparsable entry says so (`ipl_entry_bad`), not "refused by the safety caps"; a refused entry is kept in the box on the Entries tab |
| Feed save and feed actions | P2 | Verified | `panel-selftest.php` "F-16" (a refused feed: "Not saved: check the fields marked below", one banner) |
| Temporary decision add | P2 | Verified | `panel-selftest.php` "F-10" (empty, malformed, Redis down: one message each, identity kept); `panel-ux-test.js` "P2 F-10", "P2 F-13" |
| Temporary decision retime and clear | P2 | Verified | browser check with Redis at 1280 and 375 px: Set time left changes the key's TTL in Redis; Remove (asks first) deletes it and the list is empty; `panel-selftest.php` "FL-6" with Redis |
| Look up a visitor quick block and label | P2 | Verified | browser check with Redis: Block 15 min saves and shows the decision; Label as bot saves; UX-8 in `panel-selftest.php` |
| Live quick actions | P2 | Verified | browser check with Redis at 1280 and 375 px: a row's drawer, Browser check 1 h, back on Live with the message, the key in Redis |
| GeoIP upload, compile, delete, rollback | P2 | Verified | browser check: a file that is not a database is refused with the message; Compile now queues the task; Delete asks first and removes the file. Rollback: `panel-selftest.php` "rollback: the previous file becomes the live file" and "nothing to roll back to" (the button shows only with a previous build) |
| What-if apply and full run | P2 | Verified | `panel-selftest.php` "F-9"; `panel-ux-test.js` "P2 F-9" |
| Models jobs and promote | P2, P5 | Verified | browser check: Train queues the task; Promote disabled with its reason (no candidate); promote gate in `panel-selftest.php` ("a non-eligible candidate cannot be promoted", "an eligible candidate … can be promoted") |
| Health and tasks actions | P2 | Verified | `panel-selftest.php` "F-16" (an unknown job type has a translated message) |
| Users create | P2 | Verified | `panel-selftest.php` "F-6" (view and router); `panel-ux-test.js` "P2 F-6" (name and role kept, password not) |
| Users role, enable, disable, reset, delete, unlock | P2 | Verified | `panel-selftest.php` "F-17" (the role and Disable / Enable are separate forms) |
| My account password | P2 | Verified | browser check: a wrong current password is refused; a change signs in with the new password |
| Updates upload, apply, verify, rollback | P2 | Verified | browser check: a file that is not a release ZIP is refused and Apply is not offered; apply, verify and rollback through the web form are covered by `update-web-e2e` and `update-e2e` in `scripts/test-all.sh` (the updater is unchanged) |
| Your labels remove | P2, P4 | Verified | TB-10 (P4); browser check: Remove asks first and the label is gone |
| Dashboard kill switch | P2 | Verified | browser check at 1280 and 375 px: Pause asks on the page (alertdialog), the dashboard then says paused, Start resumes |
| Filter forms (9 pages) | P3 | Verified | Request log, Live, Rules, IP lists (Lists and Entries), Change history, Temporary decisions, Look up a visitor and Users use `gp_filter_form_html` / `gp_fbar_html`; the sweep's label and width checks pass on every page |
