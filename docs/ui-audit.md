# Panel UI/UX audit (Round 8, Phase A)

Audit of the admin panel at version 2026.11.48 (`master` at 4c46b39). Read-only: nothing in `panel/`, `guard/` or `scripts/` was changed. The PR plan
built from these findings is in [ui-roadmap.md](ui-roadmap.md). F-1, F-3, F-4, FL-1, FL-2 and UX-1 were fixed in P0 (2026.11.49); the findings below are kept as
found.

## How the audit was done

- **Environment.** `scripts/setup-dev.sh` (PHP 8.3, Python 3.11 venv, Playwright Chromium). Three throw-away copies of the repository were built
  with exactly the same setup and test data as `scripts/panel-layout-test.sh`:
  - an admin, a Monitoring operator and a Demo user;
  - six rules and two IP lists;
  - 66 log rows today and a compressed day of 400 rows;
  - a dashboard snapshot, job status files, and audit entries with long values.

  Each copy was served with `php -S`. Forms were saved and reloaded in Chromium (Playwright) and over HTTP with a cookie jar. One copy was reserved
  for state-changing POSTs.
- **Limits.**
  - Redis was not running in the copies. The success paths of Temporary decisions, quick block, Live quick actions, Jobs and Models could
    not be run; their error paths and redirects were.
  - The guard `secret` was the placeholder `CHANGE_ME`, the same as the test data (this matters for F-2).
  - The test log is small (66 rows), so large-log numbers below are stated as extrapolations where they are not measured.
  - Screenshots were taken during the audit but are not committed. Phase A delivers these two files only. Every finding has a file:line or
    reproduction steps instead.
- **Severity.**
  - **Critical:** data loss, or a setting that silently does not apply.
  - **High:** a value that cannot be set or looks saved but is not, lost input, a page that is unusable at a common width, or a blocking
    accessibility failure.
  - **Medium:** a real cost in time or clarity, or a WCAG AA failure with a workaround.
  - **Low:** polish.
- **IDs.** F = forms, UX = UI/UX, NAV = navigation, FL = filters, TB = tables, RA = responsive and accessibility, PF = performance. The roadmap
  refers to these IDs.

## Summary

| Severity | Findings |
|---|---|
| Critical | **F-1** Settings save reverts settings the user did not touch (stale page or concurrent edit) |
| High | **F-3** "name: values" lines silently dropped (bot verification can be lost) · **F-4** IP list entries lost when the list is refused · **FL-1** "Export CSV (this page)" exports a different page · **UX-1** Dashboard summary card stays green while there are Critical alerts, which are far down the page · **RA-1** Request log rows break at 768–899 and 1024–1099 px (the path column is 0 px and Details is unreachable) · **RA-2** Live rows break at 1100–1400 px, 1280 included · **RA-5** 30 inputs have no accessible name because the label is attached to the "?" button · **RA-6** Phone keyboard focus is hidden behind the bottom bar and the Save bar · **PF-2** Request log sends 1 MB and 15.6k DOM nodes for 50 rows |
| Medium | 42 |
| Low | 40 |

## 0. Inventory

### Pages (`?r=`)

The routes come from `panel/acl.php:44-66` and the `switch` in `panel/index.php:270-913`; the menu from `panel/views/layout.php:54-63`.

| Route | Title | View | Access GET / POST | Tabs | Sub-pages and states |
|---|---|---|---|---|---|
| (login) | none | login.php | public | none | none |
| `dashboard` | Dashboard | dashboard.php; demo: demo.php | demo / admin | `dmain` 24 h, 7 d; `dtop` top lists | `kill_confirm=1` |
| `live` | Live traffic | live.php | operator / admin | none | `poll=1` (JSON), details drawer |
| `logs` | Request log | logs.php | operator / admin | none | `export=csv`, pager `pos/dir/first/t/n/x` |
| `identity` | Look up a visitor | identity.php | operator / admin | none | `id=` (visitor page), `shadow=1` |
| `overrides` | Temporary decisions | overrides.php | operator / admin | none | `new=` |
| `rules` | Rules | rules.php | operator / admin | none | `edit=`, `new=1` (+`qua`, `uaft/uact`), `impact=1`, `uapv=1`, `show=`, `test=1` |
| `iplists` | IP lists | iplists.php + iplists_feeds.php | operator / admin | `ipl`: Lists, Editor, Entries, Auto-updated lists, Lookup tester, Compile | `edit=`, `new=1&type=`, `list=`, `new_feed=`, `edit_feed=`, `export=`, `test=1` |
| `captcha_preview` | (PNG) | none | operator / admin | none | none |
| `models` | Bot-detection models | models.php | operator / admin | none | promotion confirmation |
| `replay` | What-if test | replay.php | operator / admin | none | `run=1` |
| `labels` | Your labels | labels.php | operator / admin | none | none |
| `jobs` | Health and tasks | jobs.php | operator / admin | none | `job=` |
| `update` | Updates | update.php | admin / admin | none | `plan=`, `ts=&res=` |
| `settings` | Settings | settings.php | operator / admin | `set`: 14 tabs | `#set-<tab>`, `#f-<field>` |
| `geo` | GeoIP | geo.php | operator / admin | `geo`: Databases, Sources and upload, Lookup tester | `test=1` |
| `users` | Users | users.php | admin / admin | none | none |
| `audit` | Change history | audit.php | operator / admin | none | filter query |
| `account` | My account | account.php | demo / demo (`do=password`) | none | none |
| `config_file` | Config file | config_file.php | admin / admin | none | `backup=` |
| (menu only) | Never-check list | `settings#set-paths` | operator | Settings tab | none |
| unknown | 404 (admin), 403 (operator, demo) | forbidden.php | none | none | none |

**Roles.**
- **Operator:** 15 menu items, no POST. Buttons are disabled by script (`layout.php:198-205`), but editor links stay live (UX-2).
- **Demo:** Dashboard and My account only.

### Forms

The columns check four behaviours:
- **PRG:** a POST answers with a redirect.
- **Keeps input:** what the user typed is shown again after a server-side error.
- **Locks button:** the submit button is disabled while the request runs.
- **Unsaved warning:** the page warns before leaving with unsaved changes.

| Page | Form (`do=` / `action=`) | Handler | PRG | Keeps input | Locks button | Unsaved warning |
|---|---|---|---|---|---|---|
| Settings | `action=save` (120 fields) | index.php:680-701, config_io.php:217 | yes (error renders on POST) | yes | no | no |
| Settings | `action=reset` | index.php:690-694, config_io.php:280 | yes | n/a | no | n/a |
| Config file | `action=save_file` | index.php:703-730, config_io.php:560 | yes | yes, plus conflict check | no | no |
| Rules | `do=save` / `preview` | index.php:416-480, rules.php:432 | yes | yes | no | no |
| Rules | toggle, delete, duplicate, move, starter, discard_invalid | rules.php:486 | yes | n/a | no | n/a |
| IP lists | `do=preview` → `save` | index.php:551-555, iplists.php:664 | yes | partly (F-4) | no | no |
| IP lists | set, delete, compile, rollback | index.php:556-565 | yes | n/a | no | n/a |
| IP lists | `entry_add` / `entry_remove` | index.php:545-550, iplists.php:644 | yes | no | no | n/a |
| IP lists | `feed_save`, `feed_*` | index.php:522-544, feeds.php:535 | yes | yes | no | no |
| Temporary decisions | `override=allow/deny/challenge/captcha` | index.php:397-404, :978 | yes | no (F-10) | no | no |
| Temporary decisions | `override=retime/clear` | index.php:978 | yes | n/a | no | n/a |
| Look up a visitor | `override=`, `quick=`, `label=` | index.php:371-385 | yes | n/a | no | n/a |
| Live quick actions | `quick=`, `label=` | views/live.php:423-439, overrides.php:90 | yes | n/a | no | n/a |
| GeoIP | upload, compile, delete, rollback | index.php:482-492 | yes | n/a | no | n/a |
| What-if test | `action=apply` / `full` | index.php:633-652 | **no** (F-9) | n/a | no | n/a |
| Models | `job=` (+`confirm`) | index.php:654-678 | yes | n/a | no | n/a |
| Health and tasks | `job=`, `cron_refresh`, `perm_refresh`, `seen` | index.php:884-905 | yes | n/a | no | n/a |
| Users | `do=create` | index.php:732-760 | yes | no (F-6) | no | no |
| Users | role, enable, disable, reset, delete, unlock | index.php:739-757 | yes | n/a | no | n/a |
| My account | `do=password` | index.php:775-789 | yes | no (correct for passwords) | no | no |
| Updates | upload, discard, apply, verify, pip, rollback | index.php:791-847 | yes | no (`confirm[]` lost) | no | n/a |
| Your labels | remove | index.php:867-875 | yes | n/a | no | n/a |
| Dashboard | kill switch (two steps) | index.php:275-288 | yes | n/a | no | n/a |
| Filter forms (GET) | Live, Request log, Rules, IP lists, Entries, Change history, Temporary decisions, Look up a visitor, Users | see section 4 | n/a | n/a | n/a | n/a |

---

## 1. UI/UX

### UX-1 · Dashboard · Summary card is always green, and Critical alerts are far down the page · **High**

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:**
  - The card colour is fixed to the accent (green) tint: `panel/assets/app.src.css:860`. Only the link text turns amber (`:863`).
  - The order is fixed: summary at `views/dashboard.php:81`, chart at `:126`, attention list at `:215`.
  - With the test data (6 Critical alerts, including "Redis down, everyone let through unchecked"), the card reads "… 11 things need your
    attention" on green, and the first alert starts at about y = 1470 px at 1280 px.
- **Fix:** tint the card by the worst alert (danger if there is any Critical, warning if there is any Warning). When there is a Critical,
  show the Critical rows directly under the card. The full list stays where it is.

### UX-2 · Rules, IP lists, Look up a visitor, Request log, Live · Read-only roles are offered editors they cannot save · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:**
  - `layout.php:198-205` disables only form buttons.
  - "New rule", "Edit", "New block list", "New allow list" and "Quick block" are links, so an operator opens the full editor; only Save is
    greyed out (`views/identity.php:154-156`).
  - The banner says "you cannot change anything" (`lang.php:1724`).
- **Fix:** check `gp_acl_allows($role, $route, 'POST')`, as `dashboard.php:42` already does:
  - "New …" buttons: hide them for read-only roles.
  - "Edit": show it as "View".
  - Read-only editor: replace the disabled Save with one line saying the page is read only.

### UX-3 · IP lists, Temporary decisions, Users, Rules · Button colours mean different things on different pages · Medium
- **Evidence:**
  - Red is used to *create* a block list and to save it (`views/iplists.php:115`).
  - Blue means Allow on IP lists (`:116`), but Browser check / CAPTCHA on Temporary decisions (`panel/overrides.php:56-59`).
  - Delete is solid red in Users, a ghost button in Rules and IP lists (`views/rules.php:76-79`), and red again for feeds
    (`iplists_feeds.php:67`).
- **Fix:** one scheme for buttons:
  - **primary:** the page's main forward action;
  - **secondary / quiet:** everything else;
  - **danger:** destructive or protection-lowering actions only.

  Allow = blue and block = red stay on **badges** (docs/09 "IP list colours").

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). One scheme: the page's main forward action is primary; everything else is secondary; danger only for removing or protection-lowering actions (Delete on Rules, IP lists, GeoIP, feeds and Temporary decisions; Allow on Temporary decisions). "New block list" / "New allow list" are secondary. Rule and IP list row buttons are named for their object. Allow = blue / block = red stay on badges.

### UX-4 · Rules, Users, Temporary decisions, Look up a visitor, IP lists, Request log, Change history · Several primary buttons per view, and Filter is primary · Medium
- **Evidence:**
  - Rules has "New rule" ×2, Test and Save.
  - Users has Filter and Create user.
  - Temporary decisions has Allow and Filter.
  - Look up a visitor has Search, Allow and Filter.
- **Fix:**
  - One primary per view.
  - Filter, Test and Apply become secondary.
  - "Compile now" is primary only while changes are pending (`index.php:609` already knows).

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). One primary per view: Filter, Apply, Test and the testers are secondary; "New rule" is secondary while the editor is open; "Compile now" is primary only while changes are pending; Search on Look up a visitor is primary only before a visitor is chosen. One page keeps one primary per card on purpose: Bot-detection models (Train for each model; the two cards are separate tasks). A count at 1280 px found at most one visible primary on every other page.

### UX-5 · Models, Request log, Config file, Rules, Change history · Subtitles that do not describe the page · Medium
- **Evidence:**
  - Models repeats the Health and tasks text (`views/models.php:13` = `views/jobs.php:15`).
  - Request log has only a docs link (`views/logs.php:20`).
  - Config file shows a server path (`views/config_file.php:13`).
  - The Rules subtitle leaves out page, country, network and CAPTCHA (`lang.php:666`).
  - Change history has only the append-only note (`views/audit.php:7`).
- **Fix:** one plain sentence of purpose per page. The technical line (file, path, docs link) goes to a grey meta line.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Every page has a page header: one plain sentence of purpose, and a grey meta line for the file, path or docs link (Models, Request log, Config file, Rules, Change history).

### UX-6 · Models · Technical ids as headings; "Promote" is primary and enabled with no candidate · Medium
- **Evidence:**
  - The headings are `ml` / `clf` (`views/models.php:22-24`).
  - "Promote the candidate" is always primary and enabled (`:113-114`), even when "No model is stored".
- **Fix:**
  - Use the plain name as the heading, with the id in grey.
  - Make Train the primary action.
  - Make Promote secondary, and disable it with a reason when there is no candidate.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). The cards are titled "Unusual-behaviour model" and "Bot model" with `ml` / `clf` in grey; Train is primary; Promote is secondary, and disabled with the reason ("Nothing to promote") when there is no candidate.

### UX-7 · Health and tasks · Card titled "Type", raw job ids on buttons, no way back from a job's detail · Medium
- **Evidence:**
  - The start-a-job card is titled "Type" (`views/jobs.php:182`, `lang.php:805`).
  - Its buttons are raw ids (`:185-187`).
  - The list card is titled with the page title (`:196-197`).
  - `&job=` inserts the detail at the top with no back link (`:26-28`).
- **Fix:**
  - Rename the cards "Start a task now" and "Recent tasks".
  - Use the plain job names on the buttons (`gp_job_name_html`).
  - Add a breadcrumb and a back link to the job detail.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). "Start a task now" with the plain task names, "Recent tasks"; a task's page has the breadcrumb "Health and tasks › <task>", an h1 with its name and a back link; the cron table's empty header is "Message".

### UX-8 · Look up a visitor, Request log, Live drawer · Two "block this User-Agent" actions on every row · Medium
- **Evidence:**
  - "Quick block" (`rules&new=1&qua=`) is followed by "Block this User-Agent" and "Send this User-Agent to a browser check"
    (`views/identity.php:154-157`, `gp_ua_actions_html`).
  - 15 rows give about 45 buttons.
  - "Quick block" reads as "block this visitor", but it creates a User-Agent rule.
- **Fix:** keep both flows, but group them per row in one "User-Agent actions" control (or inside the row's details), and rename "Quick
  block" to "New rule from this User-Agent".

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). The User-Agent actions of a row are one "User-Agent actions" control; "Quick block" is now "New rule from this User-Agent". The Request log and Live drawer keep their single detail panel.

### UX-9 · Temporary decisions · Wrong helper text, "Deny" vs "Block", four notes before the form · Low
- **Evidence:**
  - The Visitor field's helper text is `id_first_step`, the subtitle of another page (`panel/overrides.php:48`).
  - The buttons say Deny (`lang.php:292,300`), while the summary and the filter say Block (`lang.php:2063`).
- **Fix:**
  - Helper: "An IP address, a network or a device id."
  - Use one word for the action: Block (the docs/09 word).
  - Fold the notes into one disclosure under the form.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). The helper is "An IP address, a network or a device id."; the action is Block everywhere; the four notes are one disclosure under the form.

### UX-10 · Rules editor · Two preview buttons, two Cancel buttons, id instead of name in the heading · Low
- **Evidence:**
  - Rule editor at 1280 px: "Show what this rule would catch" and "Preview impact" are about 80 px apart, and Cancel appears at the top
    and at the bottom.
  - The heading is "Edit r1a2b3c".
  - The card button says Disable, while docs/09 says "Switch on / off".
- **Fix:**
  - One Preview button.
  - Heading: "Edit rule: <name>", with the id in grey.
  - One label pair for the switch.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). One Preview button (after Save, so Enter still saves); one Cancel; the h1 and the breadcrumb are "Edit rule: <name>" with the id in grey; the switch is "Switch on / Switch off" everywhere.

### UX-11 · Request log · The filter form fills the first screen · Low (see also TB-3)
- **Evidence:** 12 fields are open, and the first row starts at about y = 860 at 1280×900.
- **Fix:** handled by the filter component (P3): quick filters plus "More filters".

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). Quick filters (Action, Path, IP, User-Agent, Query parameter, day and time) plus a closed "More filters" panel; the first row moves up the page.

### UX-12 · Users · Create is below the table; six controls per row · Low
- **Evidence:**
  - Users page (`views/users.php`): a full filter card for 3 accounts, and "Create a user" below the table.
  - Each row has a role select, Set role, Disable, a password box, Reset password and Delete.
- **Fix:**
  - A "New user" action in the page header.
  - Per-row actions behind a "Manage" disclosure.
  - Show the filter only above about 10 users.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). "New user" in the page header; per-row actions behind one closed "Manage" control named for the user; the filter shows only above 10 users.

### UX-13 · Rules, GeoIP, IP lists, Dashboard, Models, Your labels · Duplicated testers and widgets · Low
- **Evidence:**
  - There are three "test a request" boxes: Rules (`index.php:469-474`), GeoIP (`:500-513`) and IP lists.
  - The bot-model labels card is drawn on three pages (`dashboard.php:549`, `models.php:35`, `labels.php:20`).
- **Fix:** keep them, give them the same name ("Test a request"), and link between them.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Every tester is called "Test a request" and links to the other two; the labels card stays on its three pages.

### UX-14 · All pages (operator, demo) · The role banner pushes the page title down · Low

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** the banner is drawn before the view's h1 (`layout.php:96-100`).
- **Fix:** draw it after the page header, or only on pages with actions. The role is already shown in the top bar.

### UX-15 · IP lists · A clean "Preview changes" puts an error badge on the Editor tab · Low (code reading)

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms). Every preview also showed the "Some lines were not accepted" box and its tick when no line was refused; it now shows only when one was.
- **Evidence:** `views/iplists.php:34` passes `max(1, count($errors))` whenever a result exists, and `ui.php:233-236` draws it as an error
  count.
- **Fix:** open the tab with `data-open` and no count when there are no errors.

### UX-16 · Dashboard · Some alert rows have no "Open" link · Low
- **Evidence:** the Redis Critical row and the guard-errors Warning row have no button; the other rows do.
- **Fix:** every alert links to the page where it is fixed.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Every alert has a link: Redis down, Guard errors and Redis may evict keys open the Redis card in the dashboard's Details (a link into a closed `<details>` opens it); a missing or stale snapshot and the time-zone mismatch open the snapshot job. A self-test fails on an alert added with an empty link.

---

## 2. Forms and persistence

### What works (verified by saving and reloading)

- **Settings booleans.** Each checkbox has its own `present[key]` (`views/settings.php:69-70`), and the server reads it only when present
  (`index.php:1048-1050`). All 21 booleans were saved off and on and reloaded correctly, apart from F-2. `signals.clf` is refused on purpose
  while the classifier is not eligible, with an error under the field.
- **Settings numbers and selects.**
  - Every int and float saves at its minimum, `0` included.
  - The four CAPTCHA selects and `strings.dir` round-trip, including back to `auto`.
  - Out-of-range values are refused by name, never clamped.
- **Settings after an error.**
  - Every typed value is shown again, and the tab with the first error opens.
  - Only changed keys are written (`config_io.php:220-256`).
  - Writes are locked, atomic and backed up.
- **Rules editor.** Every field round-trips, each optional field set and then cleared, and an empty optional box becomes `null`.
- **Config file.** After a JSON error the text is kept, with the line and column. A concurrent change is detected with `base_hash`.
- **Other round-trips.** Feeds, Users role and enable/disable, and the kill-switch confirmation all work.

### F-1 · Settings · Saving reverts settings the user did not touch · **Critical**

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:**
  - The form posts all 120 fields.
  - `gp_config_save` (`panel/config_io.php:217-226`) compares each posted value with the **current** overlay or effective value
    (`gp_overlay_diff`, `:178-191`), not with the value the page was **rendered with**. A value changed elsewhere since the page opened
    therefore counts as the user's change.
  - There is no `base_hash`, unlike the Config file editor (`config_io.php:579-585`).
- **Reproduction:**
  1. Admin tab A opens Settings.
  2. Tab B sets `limits.window` to 77 and saves.
  3. Tab A changes only `holdout_pct` and saves.

  Result: "Settings saved.", the overlay holds `limits.window: 300`, and `audit.jsonl` records `{"actor":"admin","key":"limits.window","old":77,"new":300}`.
- **Who is hit:** two administrators, one administrator with two tabs, or a page left open while the What-if test "Apply" writes values.
- **Fix (smallest):**
  - Render the original value of each field (or one hash per field) as hidden inputs.
  - Write only the keys whose posted value differs from what the page was rendered with.
  - If such a key also changed on the server, refuse that key with a "changed since you opened the page" error.

  This is a backend bug fix under rule 3 (`panel/index.php`, `panel/config_io.php`) and needs a self-test.

### F-2 · Settings › Protection · The three `enforce.*` switches say "Saved" but stay off when the guard secret is not set · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - `gv_cfg_load` forces `enforce.block`, `enforce.challenge` and `enforce.ratelimit` to `false` while `secret` is the placeholder
    (`guard/guard.php:807-812`).
  - The form shows that forced value (`views/settings.php:55-58`).
  - Nothing on Settings says why; only a dashboard alert does (`health.php:603`).
- **Reproduction** (placeholder secret):
  1. Tick "Block (403)" and save: "Settings saved."
  2. Reload: the box is unchecked.
  3. Save any other field: the overlay now holds `enforce.block: false` (through F-1).
- **Why Medium, not High:** production has a real secret, and a site with the placeholder is already flagged Critical on the dashboard.
- **Fix:** F-1 removes the overwrite. In addition, show a note on the Protection tab and disable the three boxes while the secret is unset.

### F-3 · Settings · Lines in the "name: values" boxes are silently dropped · **High**

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:** `gp_parse_params` (`panel/index.php:1094-1110`) skips any line without `:` or with an empty name, and drops empty values.
- **Reproduction:**
  - `bot_suffixes` = `googlebot: .googlebot.com, .google.com` plus `bingbot .search.msn.com` (colon missing): "Settings saved." Only
    googlebot is stored, so bingbot loses verification.
  - `log_skip_params` = `fbclid`: "Nothing to save."
  - `exempt_params` = `:x` plus `route: ,,`: "Settings saved." The result is `{"route":[]}`.
- **Fix:** return the rejected lines from the parser and show them as a field error ("line 2: expected name: value, value"). Small
  backend fix plus a self-test.

### F-4 · IP lists › Editor · Pasted entries are lost when the list is refused (empty or invalid name) · **High**

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:** the draft is built with `'text' => ''` (`panel/iplists.php:674-675`) and returned at `:676-678` before the text is copied
  in. The text is copied only on the preview path (`:737`).
- **Reproduction:**
  1. Open New block list, leave the name empty, and type two entries and a note.
  2. Save.

  Result: the error is shown and the note is kept, but the entries box is empty.
- **Fix:** put `$p['text']` into the draft when it is built (below the box size limit).

### F-5 · IP lists › Editor · "Replace all" with an empty box keeps the entries; deleting a line in the prefilled box removes nothing · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms). Both halves: an empty *Replace all* box empties the list (D4), and the editor opens in *Replace all* while the box holds the whole list, so a deleted line is removed (reported by the operator after P2 was merged; fixed in 2026.11.52).
- **Evidence:**
  - A blank box means "no text" (`iplists.php:698`), so the entries are not touched (`:753`, `:760`), while the help says "the list becomes
    exactly the lines in the box" (`lang.php:1341-1342`).
  - The editor opens prefilled in **Add** mode (`index.php:582`).
- **Reproduction:**
  - Replace all with an empty box, then Preview and Confirm: "No entries to apply", and the list is unchanged.
  - In Add mode, delete a line and save: both entries remain.
- **Fix:** needs a decision (see the roadmap):
  - either an empty Replace-all box empties the list, with the preview showing "Removed: N";
  - or the help says that it keeps the entries.

### F-6 · Users · "Create user" loses the username and role after a server-side error · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** every Users POST redirects (`index.php:759-760`), and the create form has no `value` or `selected` (`views/users.php:77-82`).
- **Reproduction:** `username=newbie01`, `role=admin`, short password. The error is shown, the username is empty and the role is back to
  "operator", so a retry can create the wrong role.
- **Fix:** render on error, with the username and role kept (never the password).

### F-7 · Rules editor · A Priority error shows the pow-bits message · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** priority, expiry and pow_bits all use `out_of_range` (`guard/rules.php:201,224,227`). The view maps it to one string
  (`views/rules.php:16`), "Outside the allowed range (pow bits: 0 or 12-22)." (`lang.php:786`).
- **Reproduction:** set Priority to 0 and save. That message appears under Priority.
- **Fix:** per-field messages in the view (no change to the reason codes).

### F-8 · Rules, IP lists · Two editors of the same item overwrite each other · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** the whole rule is replaced by id (`rules.php:471-479`); IP lists do the same (`iplists.php:766-768`).
- **Reproduction:**
  1. Tab A opens a rule.
  2. Tab B renames it and saves.
  3. Tab A changes the note and saves.

  Result: B's rename is gone, and A sees "Rule saved."
- **Fix:** a hidden `updated_at` in the form; refuse the save when it differs.

### F-9 · What-if test · "Apply these values" and "Run on all data" do not redirect, so a reload sends them again · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** `index.php:633-652` sets a flash and renders with no `gp_redirect`. A POST `action=apply` answers 200.
- **Fix:** `gp_redirect('replay', …)` after both actions.

### F-10 · Temporary decisions · Bad input or Redis down gives no message or a generic one, and the typed identity is lost · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:**
  - An empty identity returns silently (`index.php:982`).
  - A malformed identity and Redis down both give `err_generic` (`data.php:1183,1187`, `index.php:1029`).
  - "Clear" on a missing entry says nothing (`:993-999`).
  - The page always redirects without the input (`:403`).
- **Reproduction:**
  - Identity `"   "`: no message.
  - `not valid!! <x>`: "Something went wrong."
  - The identity field is empty after each case.
- **Fix:**
  - A specific message for each case.
  - Redirect with `new=<identity>` (already supported, `index.php:405-407`).

### F-11 · Settings · "Reset" shows no confirmation · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** `index.php:690-694` flashes only on failure. The reset itself works.
- **Fix:** a success message in the `settings-reset` section.

### F-12 · Settings, Rules, IP lists, Config file · No warning before leaving with unsaved changes · Medium

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** there is no `beforeunload` anywhere in `panel/`. Editing a Settings field and clicking Dashboard loses the edit silently.
  Settings has one Save for 14 tabs.
- **Fix:** one inline script in `layout.php` for `form[data-dirty-guard]`.

### F-13 · All forms · Buttons are not disabled while saving; a repeated POST creates a duplicate rule · Low

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:**
  - No submit lock exists (`layout.php:198-204` handles read-only roles only).
  - Two identical new-rule POSTs over HTTP created two rules (new random id each time, `rules.php:444`).
  - A real double-click in Chromium created one rule (not reproduced in the browser).
- **Fix:** disable the pressed button on submit, carrying its name and value in a hidden input.

### F-14 · Settings · Setting a field back to the config.php value still leaves it "Set in the panel" · Low

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** the value is written even when it equals the file value (`config_io.php:243-249`).
- **Reproduction:** `limits.window` 30, then back to 300 (the file value): the overlay keeps `300` and shadows later config.php edits.
- **Fix:** remove the overlay key when the clean value equals the file value. This needs a decision (see the roadmap).

### F-15 · Settings · An emptied number field is silently ignored · Low

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** `index.php:1055-1058` (`if ($raw === '') break;`). "Nothing to save." appears and the old value returns.
- **Fix:** a field error "Enter a number, or use Reset to go back to the file value".

### F-16 · Several forms · Wrong or raw message texts · Low

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Feeds:** a failed feed save shows an extra "invalid lines" banner (`lang.php:1869`).
- **IP list entries:**
  - An unparsable entry is reported as "refused by the safety caps" (`lang.php:1364`).
  - The typed entry is lost on the redirect (`index.php:549`).
- **Settings fields:**
  - An emptied `bot_suffixes` says "Must be a list of "name: values" entries." (`guard.php:673`).
  - An emptied `honeypot_path` says "Every entry must be non-empty text."
- **Health and tasks:** an unknown job shows the untranslated "unknown job type".
- **Settings page:**
  - A refused save shows two error banners (`set_errors_below` and `set_invalid`).
  - The "Pending changes" card (`views/settings.php:118-139`) can never appear.

### F-17 · Users · Changing the role and pressing Disable ignores the role · Low

**Fixed in P2 (2026.11.51).** See [ui-roadmap.md](ui-roadmap.md#p2-forms).
- **Evidence:** the role select and the enable/disable buttons share one form (`views/users.php:37-48`); `do=disable` ignores `role`.
- **Fix:** separate forms, or a separate "Set role" action only.

---

## 3. Navigation

### NAV-1 · Never-check list · The menu item is never highlighted; Settings is · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - The item key is `exempt`, its link is `settings#set-paths` (`layout.php:58`), and the active test is `$route === $gp_key` (`:80`).
  - The phone More sheet does the same.
- **Fix:**
  - Mark `[data-nav=exempt]` active when the hash is `#set-paths` (script), and keep it in step on `hashchange`.
  - The route stays `settings`.

### NAV-2 · Settings · A deep link to a field in a hidden tab lands on nothing · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - The tab script reads only `#set-<tab>` (`layout.php:304-307`).
  - The dashboard links to `settings#f-challenge-observe_tokens` (`dashboard.php:264`). The Protection tab opens with the field hidden.
- **Fix:** when the hash names an element inside a tab panel, open that panel and scroll to the element.

### NAV-3 · Settings · 14 tabs wrap to three rows (384 px tall on a phone) · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** the tabs are built at `views/settings.php:170`; they wrap to three rows at 1280 px, and the list is 384 px tall at 390 px.
- **Fix:**
  - A vertical sub-menu with four headed groups on desktop, and a select (or accordion) on a phone.
  - Every `#set-<id>` hash is kept.

### NAV-4 · IP lists · Editor and Entries are sibling tabs of Lists, and the URL and the tab disagree · Medium
- **Evidence:**
  - Editor and Entries only have content for one list (`views/iplists.php:33,113-117`).
  - `?r=iplists&edit=partners-allow` without the hash opens the Lists tab, with the editor hidden.
  - Clicking Lists keeps `edit=` in the URL (`layout.php:302`).
- **Fix:**
  - Tabs: Lists, Auto-updated lists, Lookup tester, Compile.
  - Editing a list becomes a sub-page with a breadcrumb.
  - Short term: the server opens the right tab (`data-open`) when `edit`, `new`, `list`, `edit_feed` or `new_feed` is in the query.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Short-term fix as planned: the server opens the tab of the sub-page (`edit`, `new`, `list`, `edit_feed`, `new_feed`), and the breadcrumb names the list ("IP lists › Entries of <list>"). The tabs stay as they are (no route change).

### NAV-5 · All sub-pages · No breadcrumbs; sub-pages keep the parent's title · Medium
- **Evidence:**
  - No breadcrumb markup exists.
  - The h1 stays Rules, IP lists, Look up a visitor or Health and tasks on `rules&edit=`, `iplists&edit=`, `identity&id=` and `jobs&job=`.
  - On a phone the rule editor sits below all the rule cards (about y = 2600).
- **Fix:** a breadcrumb above the h1 on the sub-pages listed in the target structure below, and an h1 that names the object.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). A breadcrumb above the h1 on the sub-pages (Rules editor, IP list editor / entries / feeds, Look up a visitor with an id, a task's page, Config file), and an h1 that names the object.

### NAV-6 · All pages · My account is in the menu and in the top bar; on a phone the top-bar link is hidden · Low
- **Evidence:** the top-bar link (`layout.php:43`) is `display:none` below `sm` (`app.src.css:251`); the menu item is at `layout.php:61`.
- **Fix:** keep both entries. Put My account first in the phone More sheet.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Both entries stay; My account is first in the phone More sheet.

### NAV-7 · Menu · The System group mixes five kinds of pages · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** `layout.php:60-62` has 8 items: Health and tasks, Updates, Settings, GeoIP, Users, Change history, My account, Config file.
- **Fix:** see the target structure below. This needs a decision, because O1's grouped menu is "keep it".

### NAV-8 · Phone bottom bar · "More" is active on most pages; the sheet scrolls and repeats the bar's items · Low
- **Evidence:** the bar holds dashboard, live, logs and overrides (`layout.php:133`). The sheet is 591 px tall with 699 px of content.
- **Fix:**
  - Mark the current page at the top of the sheet.
  - Leave out the items that are already on the bar.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). The sheet leaves out the four bar items and names the current page at the top ("You are on: …") when it is not on the bar.

### NAV-9 · Settings, Config file · Two entry points with no parent shown · Low
- **Evidence:** the Settings subtitle link and the System menu item both open Config file. Config file has no link back.
- **Fix:** a breadcrumb "Settings › Config file", and the menu item indented under Settings.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Breadcrumb "Settings › Config file"; the menu item was indented under Settings in P1.

### NAV-10 · Menu · Identical icons · Low

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** Request log and Change history both use `&#9776;`; Users and My account both use `&#9786;` (`layout.php:56,61`).
- **Fix:** a distinct glyph per item.

### NAV-11 · Unknown route · 403 for an operator, a bare 404 page without the layout for an admin · Low

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** `acl.php:77` maps an unknown route to admin; `index.php:915-924`.
- **Fix:** keep deny-by-default, and show a "Page not found" page inside the layout (still a 404) for every signed-in role.

### NAV-12 · Demo, phone · The More sheet repeats the only two pages · Low
- **Fix:** with 3 pages or fewer, show them all on the bar and leave out More.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). With three pages or fewer every page is on the bar and More is left out (the Demo role).

### NAV-13 · docs/09 · Describes Rules tabs that do not exist · Low
- **Evidence:** `docs/09-ADMIN-PANEL.md:465-468` describes "Conditions / Action / Advanced" tabs; the editor has When / Then / More
  settings sections.
- **Fix:** correct the docs.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). docs/09 now describes the When / Then / More settings sections, and "New rule from this User-Agent".

### Target structure (removes nothing; routes and hashes unchanged)

**Menu groups**

| Group | Items |
|---|---|
| Overview | Dashboard |
| Traffic | Live traffic · Request log · Look up a visitor |
| Protection | Rules · IP lists · Temporary decisions · Never-check list (highlighted correctly) · GeoIP *(moved from System)* |
| Learning | Bot-detection models · What-if test · Your labels |
| Settings | Settings · Config file (indented, admin) |
| System | Health and tasks · Updates · Change history |
| People | Users · My account (My account also stays in the top bar) |

**Tabs**

| Page | Tabs |
|---|---|
| IP lists | Lists · Auto-updated lists · Lookup tester · Compile. Edit and Entries become a per-list sub-page with its own two tabs. |
| Settings | A vertical sub-menu in four groups: Protection, Checks, Scoring and learning, Monitoring and storage. |
| Dashboard, GeoIP | Unchanged. |
| Health and tasks | Optional: Jobs, Crontab, PHP and permissions, Queue and history. |

**Breadcrumbs**

| Sub-page | Breadcrumb |
|---|---|
| `rules&edit=` | Rules › *rule* |
| `rules&new=1` | Rules › New rule |
| `iplists&edit=` / `list=` | IP lists › *list* › Edit / Entries |
| `iplists&new=1` | IP lists › New … list |
| `iplists&edit_feed=` / `new_feed=` | IP lists › Auto-updated lists › *feed* |
| `identity&id=` | Look up a visitor › *id* |
| `jobs&job=` | Health and tasks › *job* |
| `update&plan=` / `res=` | Updates › Review / Result |
| `config_file` | Settings › Config file |

---

## 4. Filters

### Shared engine (`panel/filters.php`)

- **Parsing** (`gp_filter_parse`, `:26-52`):
  - **Choice and identity fields:**
    - The value is a comma list, cut to 1000 bytes.
    - Each item is cut to 200 bytes; at most 8 items are kept, and extra ones are dropped silently.
    - `(none)` means empty.
    - `ci` fields are upper-cased.
  - **Text fields:** one value, 200 bytes.
  - **Negation:** `<key>_op=not`.
- **Matching** (`gp_filter_test`, `:99-124`):
  - **Inside one field:** OR between the values; "is not" means no value matches.
  - **Choice:** exact match (case-insensitive only for `ci` fields).
  - **Identity:** exact match, or CIDR for a value with `/`.
  - **Text:** case-insensitive "contains".
  - **Optional fields** (country, ASN, status, bot verdict): a row with no value matches neither "is" nor "is not"; only `(none)` selects it.
  - **Between fields:** always AND. There is no OR across fields, and no prefix or regex except the query string.
- **Chips:** drawn only for keys that the page passes labels for (`:149-207`).
- **Pick list:** `gp_multi_input` (`:217-233`) is a text box plus a script-driven checkbox list.
- **Generic form:** `gp_filter_form_html` (`:239-257`), used by Temporary decisions, Change history, Look up a visitor and Users.

### Request log `?r=logs` and Live traffic `?r=live` (same parser and matcher)

Sources:
- **Form:** `views/logs.php:79-131` and `views/live.php:75-141`.
- **Spec:** `data.php:581-598`.
- **Parse:** `data.php:112-146`.
- **Match:** `data.php:631-667`.
- **Live row test:** `live.php:279-286`.

| Field | Param | Operators the backend supports | Notes |
|---|---|---|---|
| Action | `act` | is / is not, several values (OR) | Exact and **case-sensitive** (FL-11). |
| Method | `method` | is / is not, several values | Case-insensitive. |
| IP address | `ip` | is / is not, several values | An exact address or a CIDR (IPv4 or IPv6). Warns when the address is in `log_skip_ips`. |
| Device | `dev` | is / is not, several values | Exact. |
| Path | `path` | contains / does not contain | One value, case-insensitive. No prefix, exact or regex match. |
| User-Agent | `ua` | contains / does not contain | One value. The log keeps the first 512 characters (rows logged before 2026.12.03: 120). |
| Query string | `qs` | contains (`has`), is (exact; `is (none)` means no query), does not contain (`not`), regex (`re`, bare or `/…/flags`) | A regex that does not compile shows an error and matches nothing. |
| Query parameter | `qpn` + `qp` | Name: exact. Value: contains / is / does not contain. A name alone means "present". | `not` also matches requests without the parameter. Only the first 200 pairs are read. |
| Response status | `status` | is / is not on the classes 2xx, 3xx, 404, 4xx (excluding 404), 5xx | Optional field. A literal `200` matches nothing. |
| Country | `cc` | is / is not, several values, `(none)` | Case-insensitive. Optional field. |
| Network (ASN) | `asn` | is / is not, several values, `(none)` | Looked up from the IP when the row has none. |
| Reason codes | `reason` | is / is not, several values | Matches any code of the row, exactly. No prefix match (`RULE:` alone does not match `RULE:r1`). |
| Bot verification | `botv` | is / is not, `(none)` | Optional field. |
| Token | `tok` | is / is not (`v` / `m` / `b`) | |
| Test mode, Holdout | `sh`, `hold` | is / is not (0/1) | No field on Live (FL-3). |
| Would act | `wa` | is / is not (yes / no_token) | Derived from the row. No field on Live. |
| IP list at request time | `ipl` | is / is not (allow / block / `(none)`) | Derived from the `IPL_*` reasons. |
| IP list name | `ipln` | is / is not (list ids, `(none)`) | Derived from the `IPL_*` reasons. |
| Temporary decision | `ovr` | is / is not, `(none)` | **No field on either page** (FL-3). |
| Score range | `sc_min`, `sc_max` | Inclusive integer range on the **static** score `sc` | The list shows the effective score (FL-4). |
| Effective score range | `esc_min`, `esc_max` | Inclusive integer range on `esc` | **Only from the URL** (FL-3). |

What only the Request log has:
- **Date:** `date`, one day file. An invalid value falls back to the newest day.
- **Jump:** `t=HH:MM[:SS]`, a binary search (`logpage.php:147-192`).
- **Page size:** `n` = 50, 100, 200 or 500 (old alias `limit`).
- **Exclusions:** `x` = 0 or 1.
- **Pager:** `pos` + `dir`, `first=1`, and the old `cursor=` link (`index.php:335-341`).
  - Byte offsets, so every page can be reloaded exactly.
  - Scan caps per page, with a "capped" note.
  - `.gz` days are streamed.
  - The range text "rows X–Y of ~N" is an estimate (`logpage.php:293-303`).
- **Share link:** `logs.php:128`. It carries the filters and `date` only.
- **CSV export:** link at `logs.php:125`, handler at `index.php:349-351, 935-973`.
  - Columns: BOM plus `ts, rid, ip, dev, m, p, q, act, sh, hold, ovr, tok, sc, esc, rs, rep, ml, clf, botv, cc, asn, st, by, dur, rs_names`.
  - Formula guard.
  - It carries the filters and `date` only (FL-1).
- **Reset:** `index.php?r=logs`, which also returns to the newest day.

What only Live traffic has:
- **View:** `mode=live|window`.
- **Window:** `minutes` = 1, 5, 15 or 60 (first load: 2 MiB backwards, then the last 300 raw rows; FL-5), or `start`/`end` (at most 2 days, plain
  `.jsonl` days only; FL-13).
- **Show only:** `show` = the classes allowed, challenged, captcha, blocked, ratelimited, monitor and crawler, combined with OR.
- **Watched:** `watch`, up to 20 identities that always show.
- **Client-only settings:** `interval_s` and `keep` (200/500/1000 rows) are not in the URL.
- **Address bar:** the current request is written there with `history.replaceState` (`live.php:492-493`). There is no Share button.
- **CSV:** built in the browser from the rows on screen, with the same columns and formula guard (`live.php:478-486`).
- **Poll:** `?r=live&poll=1&…&cursor=YYYYMMDD.OFFSET` returns JSON (`live.php:340-344`).

### Other filter forms

| Page | Fields (param) and backend operators | Source |
|---|---|---|
| Rules | <ul><li>`action`, `mode`, `state`, `cc`, `asn`: is / is not</li><li>`ua`: contains / does not contain</li><li>`q`: contains, over name, note, User-Agent, country, ASN and path, but **not the rule id**</li><li>`show` chips: all, active, test, quiet</li></ul> | `rules.php:281-311`; `views/rules.php:52-68,111-139` |
| IP lists › Lists | <ul><li>`name`: contains, over name and id</li><li>`type`, `mode`, `status`: is / is not</li></ul> | `iplists.php:868-885`; `views/iplists.php:39-66` |
| IP lists › Entries | <ul><li>`list`: select</li><li>`entry`: contains, as text (no CIDR containment)</li><li>`family`: is / is not v4 or v6, with a plain text box</li><li>Capped at 200 rows</li></ul> | `index.php:593`; `iplists.php:888-903` |
| Change history | <ul><li>`event`: is / is not, from a pick list of 24 names</li><li>`actor`: exact</li><li>`q`: contains, over the entry's JSON</li><li>The last 200 matches</li></ul> | `config_io.php:62-89`; `views/audit.php:10-15` |
| Temporary decisions | <ul><li>`kind`: is / is not</li><li>`identity`: exact or CIDR</li><li>Applied after a cap of 200 (FL-6)</li></ul> | `data.php:672-680,1101-1145` |
| Look up a visitor | <ul><li>`id`: an IP or a device id</li><li>`act`: is / is not</li><li>`path`: contains</li><li>At most 60 rows, from the newest 4 plain days</li></ul> | `data.php:682-693` |
| Users | <ul><li>`role`, `enabled`: is / is not</li><li>`q`: contains, over the username</li></ul> | `index.php:763-771` |
| Your labels, Health and tasks | No filter. | none |

### FL-1 · Request log · "Export CSV (this page)" does not export the page on screen · **High**

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:**
  - The link is `gp_logs_qs($f, ['export'=>'csv'])` (`views/logs.php:125`). It carries only the filters and `date`, not `n`, `pos`/`dir`,
    `first`, `t` or `x`.
  - `index.php:349-351` therefore exports the default page.
  - The label and tip say "this page only" (`lang.php:240-241`).
- **Reproduction:**

  | Page opened | Rows on screen | Rows in the CSV |
  |---|---|---|
  | `?r=logs&n=100&x=0` | 66 | 50 |
  | `?r=logs&first=1&x=0` | the oldest 50 | the newest 50 |
  | `?r=logs&t=12:20&x=0` | 30 | 50 |

- **Fix:** build Export (and Share, FL-2) from the same "current view URL" as the pager. This changes what the export contains, so it needs
  a decision (rule P3 says to keep the export as it behaves today).

### FL-2 · Request log · The Share link drops the position, page size, jump time and exclusions toggle · Medium

**Fixed in P0 (2026.11.49).** See [ui-roadmap.md](ui-roadmap.md#p0-urgent-fixes-20261149).

- **Evidence:** `views/logs.php:128` uses `gp_logs_qs($f)`. On `?r=logs&t=12:20`, Share gives `index.php?r=logs&date=20261210`.
- **Fix:** Share = the current view URL (keep `t` instead of `pos` when the page was opened by a jump). This is the same decision as FL-1.

### FL-3 · Request log, Live · Filters that are active with nothing on screen · Medium
- **Evidence:**
  - `ovr`, `esc_min` and `esc_max` (and on Live also `sh`, `wa`, `hold`, `sc_*`) are applied from the URL but have no field and no chip
    (`views/logs.php:75-77`, `views/live.php:47,53`).
  - They survive every pager and Share link (`filters.php:139-141`).
- **Reproduction:** `?r=logs&ovr=deny` shows 0 rows and no chip; `?r=logs&esc_min=30` shows 20 rows and no chip.
- **Fix:** a chip for every parsed key; fields for `ovr` and the effective score.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). Every parsed key now has a chip (the range keys too), and the effective score, Temporary decision, Test mode, Watch and Holdout have fields under More filters on both pages.

### FL-4 · Request log, Live · The score filter tests the static score while the list shows the effective score · Medium
- **Evidence:**
  - `sc_min`/`sc_max` are mapped to `sc` (`data.php:660-664`).
  - The list shows `esc` (`views/logs.php:230-234`, `live.php:335`).
  - The tip claims both scores (`lang.php:1035`).
- **Fix:** offer the effective score in the UI (the `esc_*` parameters already exist) and correct the tip. The `sc_*` parameters stay.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). Both ranges are offered: "Effective score" (`esc_*`, the number the list shows) and "Base score" (`sc_*`), each with its own tip. The parameters are unchanged.

### FL-5 · Live · The first load of a filtered view misses older matches in the window · Medium (code path, not reproduced)
- **Evidence:** `gp_live_initial` keeps the last 300 raw rows **before** filtering (`live.php:146,184-185`), from at most 2 MiB (`:23,159`).
- **Fix:** filter while scanning backwards, and stop at 300 matches or the byte budget, saying so when it is capped.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). `gp_live_initial` now filters while it scans backwards and keeps the last 300 **matches**; when the 2 MiB budget ends before the window start, the page says the result is capped.

### FL-6 · Temporary decisions · The filter runs after a 200-entry cap, and the count is wrong · Medium
- **Evidence:**
  - `gp_overrides_list($limit = 200)` stops at 200 keys (`data.php:1101,1139`).
  - The filter is applied afterwards (`index.php:405-409`).
  - The page shows "N / 200" (`views/overrides.php:67`).
- **Fix:** filter during the scan; show "200+ (capped)".

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). `gp_overrides_list` filters during the scan; a capped list says "200+ (capped)"; the shadow warning still checks every entry.

### FL-7 · Live · The "session ended" and "no rows match" messages are never shown · Medium
- **Evidence:** the `live_err_session` and `live_empty` labels are sent (`live.php:42-43`) but never used.
  - A login redirect is treated as a read error, and the page retries forever (`live.php:276-278`).
  - With all rows filtered out, it keeps saying "Waiting for requests…" (`:301-302`).
- **Fix:**
  - A non-JSON or redirected answer stops the polling and shows `live_err_session`.
  - Zero matches shows `live_empty` with the number of rows scanned.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). A redirected, 401/403 or non-JSON answer stops the polling and shows `live_err_session` (role=alert); zero matches shows `live_empty_n` with the number of rows scanned.

### FL-8 · Change history · The event pick list is incomplete; User needs an exact match; no date range or pager · Low
- **Evidence:**
  - The view lists 24 events (`views/audit.php:11-13`). The code writes at least 17 more, for example `iplist`, `label_set`, `login_locked`,
    `override_retime`, `config_file` and `rule_discard_invalid`.
  - `actor=adm` gives 0 rows.
- **Fix:**
  - One event registry.
  - A pick list of the actors.
  - A date range and an Older pager (later).

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). One event registry (`gp_audit_events()`, every event the code writes) and a pick list of the actors seen. The date range and an Older pager are not in P3.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). **Blocked** for the rest: the date range and the Older pager need new query parameters, which are not approved.

**Fixed in P6 (2026.11.56).** See [ui-roadmap.md](ui-roadmap.md#p6-change-history-range-and-pager-20261156). The date range (`from`, `to`) and the Newest / Older pager (`before`), read-only query parameters approved for P6.

### FL-9 · Rules · The filter form resets the Active / Test / Quiet chip and sits below the list · Low
- **Evidence:** no hidden `show` field (`views/rules.php:121-122`); the form is in a `<details>` after the cards (`:111`).
- **Fix:** carry `show` in a hidden field; move the filters above the cards.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). The filter keeps `show` in a hidden field and sits above the cards; an empty result says "No rows match the filters".

### FL-10 · Look up a visitor · Misleading empty state; plain days only; case-sensitive action · Low
- **Evidence:**
  - "Nothing is recorded for this identity" appears even when only the filter excluded rows (`views/identity.php:131`).
  - `gp_log_dates(4)` reads `.jsonl` only (`data.php:459-468,684`).
- **Fix:**
  - "No rows match the filters" when a filter is active.
  - A link "Open in Request log with ip=…".

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). An empty filtered result says "No rows match the filters" with a link to the Request log (same IP or device, action and path); the Action filter is a pick list and is no longer case-sensitive. Compressed days are still not read here.

### FL-11 · Request log, Live · Action and reason matching is case-sensitive; country and method are not · Low
- **Evidence:** only `cc`, `method` and `ipl` have the `ci` flag (`data.php:583-584`). `act=ALLOW` gives 0 rows.
- **Fix:** add the `ci` flag to `act`. The values and the URL format stay.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). The Action filter is matched case-insensitively (`act=ALLOW` finds `allow`). The values and the URL stay.

### FL-12 · IP lists › Entries · Detail problems · Low
- **Evidence:**
  - Family is a plain text box for a fixed v4/v6 set, and the table says "IPv4" (`views/iplists.php:270-273,307`).
  - The Status words enabled/disabled differ from the On/Off in the table.
  - There is no "no match" message.
- **Fix:**
  - A pick list for Family.
  - Matching words.
  - An empty-match message.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). Family and Status are pick lists with the table's words (IPv4 / IPv6, On / Off), and an empty filtered list says so.

### FL-13 · Live · A fixed window cannot reach compressed days; Refresh and Rows on screen are not kept · Low
- **Evidence:** `live.php:37-41` uses `gp_log_dates` (plain days only); `live.php:220` leaves out `interval_s` and `keep`.
- **Fix:**
  - Say "compressed days: use Request log".
  - Keep the two client settings in localStorage.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). A note says compressed days are in the Request log; Refresh and Rows on screen are kept in this browser (localStorage).

---

## 5. Tables

### Inventory

| Page | Table | Markup | Sort (backend) | Pagination | Empty state | Phone |
|---|---|---|---|---|---|---|
| Request log | rows | `div` grid, header `aria-hidden` | No (newest first per day) | **Yes**: byte pager First / Older / Newer / Last, `n` 50–500 | yes | stacks, no cell labels |
| Live traffic | rows | `div role=button` grid | No (arrival order) | Client cap of 200/500/1000 | "Waiting…" only (FL-7) | 3-row cards |
| Rules | cards | `article` | No (priority order) | No | yes | cards |
| IP lists | Lists, Entries, compile, feeds | `table.gp-table` | No | Entries: cap of 200, no pager | Lists yes; Entries no on filter | sideways scroll, actions off screen |
| Change history | entries | `div.gp-row` | No (newest first) | Fixed 200, no pager | yes | long JSON unbounded |
| Temporary decisions | list | `div.gp-row` | No | Cap of 200 before the filter | yes | cards |
| Look up a visitor | recent rows | `div.gp-row` | No | Cap of 60, 4 plain days | misleading (FL-10) | cards |
| Your labels | labels | `table`, `scope=col` | No (file order) | **None: the whole file** | yes | fits |
| Health and tasks | health, cron, runs, PHP | `table` | No | No | n/a | sideways scroll |
| Users | accounts | `table` | **Yes: by username** (`index.php:772`) | No | yes | sideways scroll |
| Dashboard | `gp-dtable` | `table` | No | No | yes | the only tables with right-aligned numbers (`app.src.css:771`) |

**Sorting the backend could support cheaply** (server-side, small arrays in memory):
- Rules: priority, name, hits.
- IP lists: name, entries, hits.
- Users: username, role, last sign-in.
- Your labels: when.

The Request log, Live traffic and Change history read files in time order and should keep that order.

### RA-1 / TB-2 · Request log · Rows break at 768–899 px and 1024–1099 px · **High**

**Fixed in P1 (2026.11.50) (the row grid follows the width of the list itself: a container query at 58rem).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - `md:grid-cols-[5rem_10rem_minmax(0,1fr)_9.5rem_4.5rem_3.5rem_11.5rem]` (`panel/assets/app.src.css:408-409`) needs about 810 px.
  - It switches on at a viewport of 768 px, and from 1024 px the side menu takes 256 px.
  - Measured width of the Request column:

    | Viewport | Request column |
    |---|---|
    | 768 px | 0 px |
    | 900 px | 66 px |
    | 1024 px | 0 px |
    | 1100 px | 18 px |
    | 1280 px | 182 px |

  - The path prints one letter per line.
  - At 768 and 1024 px, Details / Look up / Quick block end past the list's right edge. `overflow-hidden` (`:406`) clips them, so Details
    cannot be clicked at its visible part.
- **Fix:**
  - Switch to the wide grid on the list's own width (a container query), or at `xl`.
  - Below that, use a 2–3 line card.
  - Move the three row buttons into one Details control (TB-4).
  - The layout test gets 768 and 1024 px.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The container-query layout of P1 stays; the column header row is now visually hidden while the rows are stacked (screen readers still get it), and the last track is 7rem for the single Details control. The sweep at 768 / 1024 / 1280 px passes.

### RA-2 / TB-1 · Live traffic · Rows break at 1100–about 1400 px, 1280 included · **High**

**Fixed in P1 (2026.11.50) (a container query at 60rem; the side column only from 1500 px).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - At `min-width: 1100px` (`app.src.css:674-675`) the row uses 37.5 rem of fixed tracks.
  - The table only gets the viewport minus the side menu minus the 17 rem "Top right now" panel (`:658`).
  - Computed tracks at 1280 px: `72 176 0 152 96 0 48 56` px. Request and Reasons are 0 px, and a row is 688 px tall. At 1440 px they are
    69 and 73 px.
- **Fix:**
  - A container query on `.gp-live-table` (about 56 rem), with the stacked layout (`:661`) below it.
  - Move the Top panel below the table under about 1500 px.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The P1 container query stays; the desktop grid has a ninth track for the Details button (4.75rem).

### TB-3 · Request log, Live (phone) · The filter form pushes results about 1,700 px down; stacked cells have no labels · Medium
- **Evidence:**
  - The Request log form is 1,711 px tall at 375 px (3,245 px with More filters open); the Live form is 1,200 px.
  - The Score and HTTP cells have no label in the stacked view (`views/logs.php:184-192`).
- **Fix:**
  - The P3 filter drawer on a phone.
  - Inline labels in the stacked rows.

**Fixed in P3 (2026.11.53).** See [ui-roadmap.md](ui-roadmap.md#p3-filter-system). On a phone the form folds into a "Filters (N)" button that opens a drawer with Apply and Clear always on screen. The stacked-row cell labels are P4 (rows).

### TB-4 · Request log · Three stacked row buttons make every row 159–219 px tall · Medium
- **Evidence:** `views/logs.php:240-254`, an 11.5 rem column. 50 rows make a page of 8,100–12,000 px.
- **Fix:** one Details toggle per row. Look up and Quick block move into the details.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). One Details control per row (a link without JavaScript, a button with it); Look up a visitor and Quick block moved into the panel.

### TB-5 · Request log, Live · Rows are not tables for assistive technology · Medium
- **Evidence:**
  - The header rows are `aria-hidden` divs (`views/logs.php:184`, `views/live.php:150`).
  - Live rows are `div role=button` with a link inside (`live.php:324`).
- **Fix:**
  - `role=table/row/columnheader/cell` with a visible header.
  - On Live, a real Details `<button>` per row (see RA-12).

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The Request log list is `role="table"` with `aria-rowcount`, a header row of `columnheader` cells, `row` / `cell` roles and `aria-colspan` on the reasons and detail rows. Live rows have a real button (RA-12).

### TB-6 · All `.gp-table` · Numbers are not right-aligned; no sticky headers · Low
- **Evidence:** `app.src.css:386-389` (start alignment everywhere). Numbers are aligned only in `.gp-dtable .gp-num` (`:771`).
- **Fix:**
  - A `.gp-num` cell class with `text-align:end` and `tabular-nums`.
  - A sticky `thead` inside long scrolling tables.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). `.gp-num` (right-aligned, tabular digits) on the numeric columns of IP lists and the Request log; `.gp-table-long` keeps the header in view on long tables.

### TB-7 · Phone · Wide tables scroll sideways with no cue and hide their actions · Low
- **Evidence:**
  - IP lists has 471 px of content in a 341 px box, with the action column off screen.
  - Jobs has 424 px in 341 px; Users has 430 px in 341 px.
  - `app.src.css:385` promises "tables that become cards", but none do.
- **Fix:**
  - Stacked cards under `sm` (with `data-label`), or an edge shadow.
  - Actions first in the row.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). `.gp-table-cards`: below 640px Users, IP lists and Your labels are cards with the column name on each value and the actions right after the first cell.

### TB-8 · Live · The sticky header slides under the top bar; device ids are cut with no full value · Low
- **Evidence:**
  - The header is `top:0; z-index:1` (`app.src.css:677`), and the top bar is `top-0 z-30` (`:243`).
  - Device ids are cut to 10 characters with no title (`live.php:333`).
- **Fix:**
  - Set the header's `top` to the top-bar height.
  - Give the device cell a `title` with the full id.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The Live header is no longer sticky (it slid under the top bar); a cut device id ends with "…" and has the full id in `title`. `gp_trunc()` gives any table cell the full value on hover and tap.

### TB-9 · Change history · Old and new values are printed in full, with `\/` · Low
- **Evidence:** `views/audit.php:42,46` use `json_encode` with no limit and without `JSON_UNESCAPED_SLASHES`.
- **Fix:**
  - A preview with "show full", like `gp_log_value`.
  - Unescaped slashes.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Old and new values are encoded without `\/` (`JSON_UNESCAPED_SLASHES`, `JSON_UNESCAPED_UNICODE`) and cut at 120 characters with the full value on a tap (`gp_log_value`).

### TB-10 · Your labels, Temporary decisions, IP lists · Repeated row buttons share one accessible name · Low
- **Evidence:**
  - "Remove label" (`views/labels.php:41`), "Clear" and "Retime" (`views/overrides.php:94,101`), and the IP list row actions
    (`views/iplists.php:99-104`) repeat the same name on every row.
  - The IP lists actions column header is empty (`:77`).
- **Fix:**
  - `aria-label="<action>: <item>"` on each button.
  - A visually hidden "Actions" header.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Row buttons carry `aria-label="<action>: <row>"` on Users, IP lists, Your labels and Temporary decisions.

### TB-11 · Several tables · Mixed time zones · Low
- **Evidence:**
  - Server local time: Request log, Live, Change history, Look up a visitor.
  - UTC: Jobs (`views/jobs.php:66,87`), entry expiry (`views/iplists.php:308`), rule expiry (`views/rules.php:87`).
- **Fix:** one zone, labelled, or the zone in each column header.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Every time column names its zone in the header (`gp_th_time()`: the server zone, or UTC where the value is UTC: IP list expiry, Jobs), and Look up a visitor says which zone its times are in.

---

## 6. Responsive and accessibility

Checked at 320, 375, 768, 1024, 1280 and 1440 px, in the light and dark themes, with the keyboard, the Chrome accessibility tree and axe-core.
axe-core was installed in a scratch directory only.

**Checked, no finding:**
- **Page overflow:** none on any page at any width, apart from RA-4.
- **Dark theme:** no contrast failures on any page once the page has settled.
- **Colour:** no status shown by colour alone. Badges always carry a word.
- **Tabs and the phone More sheet:** keyboard use is correct (arrows, Home/End, Escape returns focus).
- **Landmarks:** one `main`, a labelled `nav` and a `header` on every page; `lang` and `dir` are set.
- **Labels:** every control on Settings and Live is labelled with `for`/`id`.

### RA-5 · My account, Rules editor, Users, Request log filters, Temporary decisions, GeoIP, IP lists, Updates · 30 inputs have no accessible name · **High**

**Fixed in P1 (2026.11.50) (every control in `main` has a name; the sweep checks it on every page).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - Each input sits in `<label class="gp-field">`, but the label's first labelable descendant is the help `<button class="gp-tip-btn">`
    from `gp_tip()` (`panel/ui.php:220`). The label therefore labels the button.
  - Example: `views/account.php:21-23`. Chrome's accessibility tree gives `input[name=current]` the name `""`, and clicking "Current
    password" opens the help bubble instead of focusing the field.
  - Counts:

    | Page | Inputs without a name |
    |---|---|
    | My account | 2 |
    | Rules editor | 5 |
    | Users | 5 |
    | Request log filters | 3 |
    | GeoIP | 4 |
    | Temporary decisions | 1 |
    | IP lists | 1 |
    | Updates | 1 |

  - axe does not report this.
- **Fix:**
  - One field helper that always emits `<label for>` plus an `id`, with the help button outside the `<label>`.
  - A self-test that fails on any `main` input with no label.

### RA-6 · Settings, Request log, IP lists, Users, Rules (phone) · Keyboard focus lands behind the fixed bottom bar and the sticky Save bar · **High**

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - At 375×812, the focused element was fully hidden for 30 of 65 Tab stops on Settings, 22/115 on Request log, 12/93 on IP lists, 6/93 on
    Users and 3/104 on the Rules editor (WCAG 2.4.11).
  - The bottom bar is fixed (`app.src.css:267-270`) and the Save bar is sticky (`:462-463`); there is no `scroll-padding` anywhere.
- **Fix:**
  - `scroll-padding-bottom` below `lg`, larger on pages with a Save bar.
  - `scroll-padding-top` for the top bar.

### RA-3 · Live (320 px) · The time and IP column shrinks to 15 px on rows with a long action badge · Medium
- **Evidence:** `grid-template-columns: minmax(0,1fr) auto auto` (`app.src.css:661`).
- **Fix:** `minmax(5.5rem,1fr) minmax(0,auto) auto`, and `nowrap` on the time.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The narrow Live grid gives the time its own `minmax(5.5rem,1fr)` track and `white-space: nowrap`; measured at 320 and 375 px with no squeezed column.

### RA-4 · Config file (phone) · The file path scrolls the page sideways · Medium
- **Evidence:** 150 px of overflow at 320 px and 95 px at 375 px, from the `<code class="gp-mono">` path (`views/config_file.php:13`); `.gp-mono`
  does not wrap (`app.src.css:532`).
- **Fix:** `overflow-wrap:anywhere` on code in the page header.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Code in the page header wraps anywhere (`.gp-wrap-any`); the full pass measured 0 px of sideways scroll at 320 and 375 px.

### RA-7 · All pages · No skip link; 26 Tab presses to reach the content on desktop · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** `layout.php:28-90`; `<main>` has no id.
- **Fix:** a "Skip to content" link, and `<main id="main" tabindex="-1">`.

### RA-8 · Inputs, help buttons, danger buttons · The focus ring is under 3:1 · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**

  | Element | Rule | Ratio |
  |---|---|---|
  | Inputs | `ring-accent/30` (`app.src.css:368-373`) | 1.59:1 light |
  | Help button | `ring-accent/60` (`:570`) | 2.79:1 |
  | Danger-ghost button | `danger/.45` (`:859`) | 2.41:1 light, 1.60:1 dark |

  The global `:focus-visible` ring (`:205-208`) is good, but these component rules replace it.
- **Fix:** use the global ring everywhere.

### RA-9 · Request log, Live, Look up a visitor · Reason-code text fails contrast in the light theme · Medium
- **Evidence:** `.gp-reason-code` is 10 px with `opacity-75` (`app.src.css:337`). Ratios are 3.17–4.40:1 (axe: 103 nodes).
- **Fix:** drop the opacity and use 11 px (5.2–7.5:1).

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). `.gp-reason-code` is 11px with no opacity.

### RA-10 · Temporary decisions, Look up a visitor, What-if test · A select and three sliders have no name · Medium

**Fixed in P1 (2026.11.50) (the duration select and the three sliders have labels).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:**
  - The `ttl` select has a `<span>` as its label (`panel/overrides.php:42-43`).
  - Each What-if slider's `<label>` names its `<output>` instead (`views/replay.php:21-26,43,50`).
- **Fix:** `for`/`id`.

### RA-11 · All pages · Help buttons and several checkboxes and radios are 20×20 px · Medium

**Fixed in P1 (2026.11.50).** See [ui-roadmap.md](ui-roadmap.md#p1-foundation).
- **Evidence:** `.gp-tip-btn` is `h-5 w-5` (`app.src.css:568`). On a phone there are 74 targets under 24 px on the dashboard and 36 on Live
  (WCAG 2.5.8).
- **Fix:** keep the circle, and enlarge the hit area with a pseudo-element.

### RA-12 · Live · Rows are `div role=button` with a link inside, and their name does not match the visible text · Medium
- **Evidence:** axe reports `nested-interactive` and `label-content-name-mismatch` (`views/live.php:324`).
- **Fix:** a real Details `<button>` in the row; the row click stays for the mouse.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Each Live row has a `button.gp-live-open` ("Details", `aria-haspopup="dialog"`, named with the time, method, path and address); the row is no longer `role=button` (a click on the row still opens it).

### RA-13 · Live (phone) · The full-screen details drawer does not hold focus · Medium
- **Evidence:** `aria-modal="false"` (`views/live.php:164`). After 13 Tab presses, focus is on controls hidden behind the drawer. Escape and
  returning focus already work.
- **Fix:** modal (`<dialog>` with `showModal()`, or `inert` on the rest of the page) when the drawer is full-screen.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). When the drawer is full width it is `aria-modal="true"` and every other child of `body` is `inert`; Esc and Close return the focus to the row's button and remove `inert`.

### RA-14 · Login, Settings, GeoIP, IP lists · Heading structure · Low
- **Evidence:**
  - The login page has no h1.
  - The pages go from h1 straight to h3 (`views/settings.php:124`, `geo.php:15`, `iplists.php:19`, tab panels from `ui.php:243`).
- **Fix:** an h1 on login; tab panel titles as h2.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). The login page has an h1; tab panel titles are h2.

### RA-15 · Request log · Two pager landmarks with the same name · Low (`views/logs.php:139`)

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The two navs are "Pages of this day (top)" and "(bottom)".

### RA-16 · GeoIP, IP lists · Empty table headers · Low
- **Evidence:** `views/geo.php:32,107`; `views/iplists.php:77,306,350`.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Every action column has a header ("Actions", visually hidden where the table already shows it); a self-test fails on an empty `<th>` in any view.

### RA-17 · All pages · Escape on a help button drops focus to `<body>` · Low (`layout.php:365` calls `blur()`)

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Escape closes the help and keeps the focus on its button (no `blur()`).

### RA-18 · Dashboard · Focusable links inside an SVG with `role="img"` · Low
- **Evidence:** `panel/dash.php:472,545`.
- **Fix:** `role="group"`.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). `role="group"` on the people chart SVG and on its focusable change markers.

---

## 7. Front-end performance (measured)

Measurements: admin at 1280 px, against `php -S` with no compression. Server time is the curl `time_total` minimum–maximum over 5 runs.

| Page | HTML | gzip | Inline JS | DOM nodes | Server ms |
|---|---:|---:|---:|---:|---|
| Dashboard | 285,278 | 38,505 | 21,368 | 3,246 | **58–107** |
| Live traffic | 107,824 | 27,105 | 56,143 | 1,027 | 2–6 |
| Request log (n=50) | **1,007,465** | 42,118 | 16,963 | **15,627** | 7–9 |
| Settings | 188,880 | 33,424 | 16,963 | 1,919 | 1.9–2.6 |
| Look up a visitor | 76,165 | 12,043 | 16,963 | 669 | 2–3 |
| Rules | 57,600 | 11,051 | 16,963 | 569 | 1.4–1.7 |
| IP lists | 52,515 | 12,002 | 16,963 | 496 | 1.5–2.0 |
| Health and tasks | 40,599 | – | 16,963 | 390 | **41–110** |
| Other pages | 31–49 KB | – | 16,963–20,217 | 197–613 | 1–2 |

Assets:
- `app.css` is 90,056 bytes (13,217 gzip) and is cached for a year.
- `flags.css` is 209,067 bytes and is loaded only on pages that show a flag.

The layout test (`scripts/panel-layout-test.sh`) took **3 min 32 s** (792 PASS, 0 FAIL) while other browser scripts shared the CPU.

### PF-2 · Request log · 1 MB of HTML and 15.6k DOM nodes for 50 rows · **High**
- **Evidence:**
  - 863,335 bytes and 13,910 nodes (86 %) are the detail panels, rendered for every row and hidden (`views/logs.php:264-390`).
  - Those panels hold 238 help tooltips and 167 forms.
  - Linear extrapolation (not measured; the test log has 66 rows): n=500 is about 8.6 MB and 140k nodes.
  - At 375 px with the CPU slowed 4×, DOMContentLoaded is 367 ms at n=50.
- **Fix, two options (decision needed):**
  - (a) Put each panel in a `<template>`: no backend change, it cuts the live DOM but not the bytes.
  - (b) Fetch the panel when Details is pressed: this needs a new GET parameter on `?r=logs`, read-only and operator-allowed.

  In both cases, replace the per-field tooltips in the panel with one legend.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). Decision D5 (b): the panel is fetched on demand (`?r=logs&row=&rid=&frag=1`). Same 66-row test day, admin, n=50: 1,055,866 → 232,822 bytes and 16,668 → 3,445 elements (n=500: 1,359,730 → 266,452 bytes).

### PF-1 · Dashboard, Health and tasks · Every view starts bash and Python when the crontab cannot be read · Medium
- **Evidence:**
  - strace shows `scripts/cron-check.sh` and then `cron_check.py` on every dashboard GET; each run takes 38–40 ms.
  - The cause: an `unreadable` report returns `null` (`panel/health.php:352`), so the 5-minute cache (`:282-286`) is never written.
  - Hosts that forbid `crontab -l` pay this on every view.
- **Fix:** cache the negative result for the same TTL. This is a small backend fix (it is repeated server work per page load).

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). `gp_cron_check()` caches the empty result (`{"none":1}`) for the same 5 minutes; *Check again* bypasses it. Self-test "PF-1" (4 of its 5 checks fail on 2026.11.53).

### PF-3 · Dashboard · 285 KB, half of it in hidden tab panels and SVG · Medium
- **Evidence:** the hidden tab panels are 160,564 bytes / 1,687 nodes; the SVG is 138,483 bytes; there are 198 `style=""` attributes.
- **Fix:** render the inactive chart tab lazily (`<template>`). Revisit when the snapshot grows.

**Fixed in P4 (2026.11.54).** See [ui-roadmap.md](ui-roadmap.md#p4-tables-and-dashboard). The 7-day chart tab is sent in `<template data-gp-lazy>` and drawn when the tab opens. Dev panel, admin, 1280 px: 3,269 → 2,222 elements; the bytes stay about the same (295,050 → 300,853: the template still carries the chart, plus the P4 scripts). The other tab sets are unchanged.

### PF-4 · All pages · 17 KB of inline layout script on every page · Low
- **Evidence:** `views/layout.php:163-476`; Live has 56 KB (`views/live.php:173-510`).
- **Fix:** move it to a cached `assets/app.js`. This needs `.htaccess` to allow `js` and an updater test, so it is **not proposed now** (see
  the decision in the roadmap).

### PF-5 · All pages · The same files are read and parsed several times per request · Low
- **Evidence** (instrumented copy):

  | Call | Times per dashboard request |
  |---|---|
  | `gv_cfg_load` | 23 |
  | `gp_rules_state` | 4 |
  | `gp_iplists_state` | 3 |
  | `gp_snapshot` | 2 |
  | `VERSION` opened | 5–7 |

  - `md5_file` runs on `app.css`, the fonts and `flags.css` on every request (`ui.php:35`).
  - Measured cost is small (5.7 µs per config load with OPcache).
- **Fix:** memoize these calls per request. Low priority.

**Fixed in P5 (2026.11.55).** See [ui-roadmap.md](ui-roadmap.md#p5-rollout-responsive-and-accessibility-pass-final-report) and [ui-final-report.md](ui-final-report.md). Per-request memos: `gp_cfg()` (keyed on the config file and overlay contents), `gp_rules_state()`, `gp_iplists_state()` and `gp_snapshot()` (keyed on md5 of the contents, so a write in the same request is seen at once). Measured again with the same instrumented copy: dashboard config loads 23 → 7, rules parsed 4 → 1, IP lists 3 → 1, snapshot 2 → 1; Request log IP lists 21 → 1, config 9 → 5; Live IP lists 20 → 1. The guard's own `gv_cfg_load()` is unchanged; the `VERSION` reads and the asset `md5_file` were not changed.

### PF-6 · All pages · Compression depends on the host · Low
- **Evidence:** no `Content-Encoding` in any response here. Gzip would make the Request log 42 KB.
- **Fix:** document it, and add a health check.
