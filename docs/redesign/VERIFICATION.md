# Verification of the redesign (Phase 4)

Independent check of `redesign/panel-v2` before it goes into `master`, following section 10 of [BRIEF.md](BRIEF.md). Where the
brief and [DIRECTION.md](DIRECTION.md) disagree, DIRECTION.md wins. The comparison is against `origin/master` at
**2026.12.21** (what runs in production), wherever the brief says 2026.12.20.

## How it was done

- Four testing agents that do not change code: nothing lost and safety; data and the six jobs; update and rollback on Apache;
  sizes, accessibility and speed. Fixes were made separately, and the reporter re-tested.
- Old and new panels ran side by side on the same throw-away data (`scripts/redesign-fixture.sh`). No production system was touched.
- **A limit of independence:** the session that fixed and wrote this report read `IMPLEMENTATION.md` before its own first pass,
  which section 10 asks not to do. The testing agents were told not to read it.

## Result

The redesign can go into `master`, with the remaining issues below known. The check found defects, several of them High, some of
them made by fixes during the check itself; they were fixed and re-tested. No Critical finding was reported. One High finding
stays partly open: rules and never-check paths written in Persian do not match, which is guard behaviour that 2026.12.21 has
too (the panel now warns). Update and rollback passed on Apache, and `guard/` and `analyzer/` are unchanged.

## Section 10, item by item

| # | Item | Result |
|---|---|---|
| 1 | Nothing lost | Pass after fixes. 339 probes of the inventory; 1,268 old addresses as admin, 1,144 as operator and 54 as demo gave the same status and content type on both panels; no POST action or filter field was lost; CSV header lines are identical. Two Medium gaps (links to the rule or list, rule details in the row) and two Low ones were found and fixed. |
| 2 | Really different | Not applicable: DIRECTION.md says the sameness test (section 4) no longer applies. The look was compared with the approved file instead. |
| 3 | Really better (jobs 1 to 6) | Jobs 1, 2, 4, 5 and 6 take less work. Job 3 takes one click more (3 instead of 2) but no scrolling, stays in place and offers Undo. Table below. |
| 4 | Safe | Pass. 98 POST actions (the new `check_file` among them), 485 requests: a missing or wrong token, no session, operator and demo were all refused with no change. Hostile text seeded in every stored field, 88 addresses per role: nothing injected. CSP and security headers are identical to 2026.12.21. No request leaves the server. |
| 5 | Data is right | Pass after fixes. Overview numbers, hourly chart, groups, rule hits, the customer case, Traffic totals and filters and four CSV exports were checked against an own count of the logs; saving the forms unchanged writes identical files. Two differences remain, both old (remaining issues 2 and 3). |
| 6 | Holds up (stress, seven sizes) | Pass after fixes. No page scrolls sideways at any size; a few boxes scroll inside themselves ("Stress and size tables"). |
| 7 | Accessible | Pass after fixes: the last axe pass is clean in 164 of 164 runs, and the panels work by keyboard. One old item remains (the "Pause protection" confirmation). |
| 8 | Fast | Most pages are the same or faster, and CSS is much smaller. Five pages are heavier, with the reasons under "Performance". |
| 9 | Update and rollback | Pass on Apache 2.4 with the repository’s `.htaccess` (section below). |
| - | `guard/` and `analyzer/` unchanged | `git diff origin/master HEAD -- guard analyzer prepend.php` is empty: no changed line. |
| - | No page computes over the whole index during a request | Pages read the job’s results and stay flat as the index grows. Exceptions: some Traffic searches and filters, and a 24-hour count in the request panel ("Performance"). |

## The six jobs

Walked from start to finish on both panels with the same data. Scrolling time and error counts were not timed.

| Job | 2026.12.21 | Redesign |
|---|---|---|
| 1. Is everything all right? | no click, but scrolling | no click, one screen |
| 2. Who is scraping me now? | no click, scrolling; the mobile scraper group is not surfaced | 0 or 1 click |
| 3. Is this one a bot? Decide and act. | 2 clicks, after about 830 px of scrolling | row, Block, Apply: 3 clicks, in place, with Undo |
| 4. Did I hurt a real customer? Undo it. | filter the log, then the Rules page | Cases, Undo: 2 clicks |
| 5. Turn a pattern into protection. | new rule, type it, save, activate | 4 clicks |
| 6. Keep the machine running. | the side menu needs scrolling | 1 click |

## Targets (BRIEF section 7)

Fully visible without scrolling, normal dataset. The redesign first, then 2026.12.21.

| Target (1440 / 1366 / 390) | 1440×900 | 1366×768 | 390×844 |
|---|---|---|---|
| Past-traffic rows (16 / 12 / 5) | 16 (old 1) | 12 (old 0) | 7 (old 0) |
| Live rows (16 / 12 / 5) | 16 (old 6) | 12 (old 4) | 5 (old 1) |
| Rules (10 / 8 / 4) | 11 (old 1) | 9 (old 0) | 4 (old 0) |
| Home: state, problems, main trend | met | met | state and problems met |
| Navigation | no scrolling | no scrolling | main jobs one tap |

**While a "these numbers are N minutes old" warning shows** (the background job has not run), the banner takes one or two
rows: past traffic 14 / 11 / 5, Rules 10 / 8 / **3**. So two targets at desktop size and one on the phone are missed in that state.

## Stress and size tables

Stress data: 50 and more rules, 20 and more IP lists, one list with 50,000 entries, names of 80 characters without spaces,
Persian and right-to-left text, IPv6, hostile strings, a score far out of range. The index was also grown from 231,000 to
1.57 million requests for the query check below.

Sizes: 360×800, 390×844, 768×1024, 1024×768, 1366×768, 1440×900, 1920×1080. On 24 pages at each of the seven sizes (168 runs),
**no page scrolls sideways**. Boxes that scroll sideways inside themselves, on purpose:

| Box | Where |
|---|---|
| The chart and the readiness table of the full view | phones |
| The row of Live numbers | phones |
| The model metric tables | phones |
| The configuration file editor | phones |
| The IP lists table (45 px) and the full view's readiness table (42 px) | only near 701 px wide |

Found by the stress run and fixed: the Overview's middle row, a long rule name in the request panel, Cases on a tablet, and tables
that scrolled on Cases, Users, GeoIP, Live, IP lists, the groups list, the full view and the configuration keys list.

## Accessibility

- **axe 4.14.1**, every page and the main panels and drawers, light and dark, 1440 and 390 px. The first pass was clean in 44
  of 164 runs; after the fixes, the tester’s last pass is clean in 164 of 164 runs, the open phone menu included.
- **Keyboard:** the request, rule, job, list and feed panels take the focus, keep it, close with Escape and give it back to what
  opened them, on the same list, filters and scroll position. The phone menu keeps the focus inside. "Skip to content" is visible.
- Focus is visible on everything tabbed through; no failing text contrast was found in either theme; 200 % zoom causes no
  sideways page scroll; reduced motion is honoured.
- Still open: the "Pause protection" confirmation does not take the focus and Escape does nothing (as in 2026.12.21).

## Performance

Both panels on the same stress data, admin, 1440×900. Server time is the median of 11 to 15 requests. 2026.12.21 > redesign.

| Page | HTML KB | DOM elements | server ms |
|---|---|---|---|
| Overview (was Dashboard) | 414 > 107 | 3188 > 573 | 23 > 17 |
| Full view | 414 > 416 | 3188 > 3257 | 22 > 24 |
| Traffic | 447 > 393 | 6312 > 5782 | 16 > 16 |
| Day view | 340 > 331 | 4808 > 4569 | 14 > 14 |
| Live | 246 > 249 | 3048 > 3073 | 11 > 11 |
| Visitor | 209 > 93 | 1772 > 1039 | 268 > 7 |
| Rules | 247 > 164 | 2767 > 1927 | 5 > 5 |
| IP lists | 162 > 161 | 1801 > 1657 | 4 > 4 |
| List with 50,000 entries | 304 > 361 | 4030 > 4725 | 104 > 84 |
| Decisions | 168 > 202 | 1669 > 2350 | 5 > 6 |
| Labels | 145 > 175 | 1340 > 1659 | 4 > 4 |
| Change history | 227 > 268 | 3548 > 5501 | 9 > 10 |
| Settings | 262 > 395 | 2455 > 3693 | 5 > 8 |
| Users | 149 > 141 | 1236 > 1331 | 4 > 4 |

CSS is smaller on every page (370 to 574 KB before, 122 to 326 KB now), and there is no external script on either panel.

**Five pages are heavier than before** (BRIEF asks for a stated reason; gzip sizes grow by 3 to 13 KB):

- Settings: each of about 150 fields now has a line of help and a folded "More" with the whole help, the key, the default, the
  range, where the value comes from and what Reset will say. Before, the help sat in a tooltip.
- Change history: each change shows its old and new value as labelled pairs, folded under the entry.
- Decisions, Labels, list entries: a row menu with inline icons on every row; on Decisions also a folded "Change time" form.

**Queries during a request.** Overview, Cases, Groups, Rules, the visitor page, IP lists, Decisions, Jobs and Settings stay at
3 to 24 ms with the index grown to 1.57 million requests. These do read more as the data grows:

- A Traffic search with no match, or filtered mainly by country or query string, walks the index: about 0.1 s at 231,000
  requests and 0.5 to 0.6 s at 1.57 million. It stops at 2 s for the page and 0.8 s for the count.
  The redesign also searches query strings for a word that matches no page or browser, so a mistyped word now takes this path.
- The browser and page filters read the whole table of distinct browsers and pages, with no time limit (small: 21 and 3,374 here).
- The request panel counts the same browser and network over 24 hours: 10 to 39 ms, growing with daily traffic.

## Update and rollback (2026.12.21 to 2026.12.25, Apache 2.4 with the real `.htaccess`)

Done on a copy installed from the 2026.12.21 tree, served by Apache with the repository's own `.htaccess` files. Walked twice;
the figures are from the second walk, on commit `3abbef2`, after the panel fixes. One change came after it: the Export fix below.

- Update through **Updates** to 2026.12.25, **Roll back**, and update again: all passed.
- Rules, IP lists, users, settings, labels, decisions and logs were unchanged after the update and after the rollback.
- 53 recorded requests got the same decision before the update, after it and after the rollback: 0 differences in 5 runs.
- All pages worked for the three roles before any background job had run, with no PHP errors on them. The Export download logged
  30 PHP warnings in that state (fixed, with a test, after the walk). `scripts/exposure-check.sh` passed.
- ZIP (2.66 MB): 38 files added, 78 changed, 16 removed.
- After a rollback, a rule that was saved with the Persian letter *م* still applies, but 2026.12.21 cannot save it again from its
  editor. This is in the upgrade notes.
- Not covered: the production web server's own layout, HTTPS, production data volume, PHP 8.0 and 8.5, automatic rollback,
  cron, reverse DNS, model training, copy-install.

The steps to follow are in [../10-UPGRADE-NOTES.md](../10-UPGRADE-NOTES.md), "The redesign: what to do when coming from 2026.12.21".

## Findings and their final state

"Fixed" means the rendered result was checked afterwards, not only the code.

No Critical finding was reported. Every High one is fixed, or is named under "Remaining issues" with the reason.
"Old" means 2026.12.21 behaves the same.

### Known defects from the start of this phase

| # | Defect | State |
|---|---|---|
| A1 | The side menu said "Protection is on" with everything off or in test mode | Fixed: four states, each with its own light |
| A2 | The fixture wrote a nested settings file that the guard ignores, so browser checks ran with every switch off | Fixed; checked with the switches on and off |
| A3 | A settings key the guard ignores was not visible | Fixed: Settings and Health and jobs name it |
| A4 | `view=details`: a button cut off, a table scrolling sideways | Fixed |
| A5 | Config file: asked before validating | Fixed: validates first (one new POST action, `check_file`) |
| A6 | Resetting a switch did not ask | Fixed: asks and names the effect |
| A7 | Focus lost after Escape in a dialog opened from a row menu | Fixed |
| A8 | "Time-forward check skipped: ." with no reason | Fixed |
| A9 | `panel-smoke.sh` failed | Fixed, and now part of `test-all.sh` |

### Found by the testing agents

| Severity | Finding | State |
|---|---|---|
| High, old | A rule or ASN name with the Persian letter meem (or some emoji) could not be saved | Fixed |
| High | Search found nothing for ordinary input (Persian pages, text copied from the list, the start of an address) | Fixed |
| High | A search on Traffic dropped the filters in use | Fixed |
| High | Live showed 8 / 3 / 0 rows (target 16 / 12 / 5) | Fixed |
| High | Live numbers drawn over each other on a phone (made by the fix above) | Fixed |
| High, old | A rule or never-check path with Persian letters saves but never matches: the guard compares the address percent-encoded | The panel now says so and shows the form to write. The guard is unchanged |
| Medium | Request rows and panel no longer linked to the rule or list | Fixed |
| Medium | Rule rows no longer showed priority, expiry, last match or id | Fixed. The id is in the tooltip and the editor (no codes in rows) |
| Medium | CAPTCHA preselected for an action, no link to the rule | Fixed: nothing preselected |
| Medium | Three different "Stopped" numbers; the tiles opened unfiltered lists | Fixed on Overview |
| Medium | Settings looked crowded | Fixed: one line of help, the rest under "More" |
| Medium | Never-check note missing on the Settings page | Fixed |
| Low | Escape on a confirm dialog also closed the panel behind it | Fixed |
| Low | IP lists lost sorting by mode and by address count | Fixed |
| Low | Old links `#dash-kill` and `#dash-attention` did not land | Fixed |
| Low | Last hit, Last failure, Next expected hidden at 1366 px | Fixed (still hidden below 1200 px) |
| Low, old | Username box had an invalid pattern | Fixed |
| Low | "Role changed" when nothing changed; a wrong example in a tooltip | Fixed |
| Low | "Anyone on the web can download" said of a case where it is not certain; product-pages note pointed to a file | Fixed |
| High | The Overview's middle row was broken at desktop widths (made by a fix in this check) | Fixed |
| High | Rule, list and job panels did not take, keep or give back the focus | Fixed |
| High | Cases on a tablet was squeezed into a narrow column (made by a fix in this check) | Fixed |
| Medium | Closing a panel lost the list's filters and scroll position | Fixed |
| Medium | "Skip to content" was hidden behind the header | Fixed |
| Medium | axe violations (names, scrollable boxes, landmarks, the drawers' element, empty headers) | Fixed |
| Medium | The phone menu did not keep the focus | Fixed |
| Medium | A long rule name made the request panel scroll sideways | Fixed |
| Medium | Tables scrolled sideways and Settings help was cut between 768 and 1366 px | Fixed |
| Medium | The Cases decision button was below the first screen | Partly: on screen at 1440×900, not at 1366×768 (remaining) |
| Medium | Five pages heavier than before with no stated reason | Reasons stated under "Performance" |
| Medium | Row targets missed while the warning banner shows | Live fixed; past traffic and Rules remain while it shows |
| Low | "Change time" form, phone search placeholder, IP lists tabs at 360 px, mid-word breaks, reduced motion | Fixed |
| Low | Export logged PHP warnings (and broke the download if errors are shown) before the background job had run | Fixed, with a test |

## Tests that could not run

- Production: its web server layout, HTTPS, data volume and data. The largest data tested was a generated set of about 1.5 million requests.
- PHP 8.0 and 8.5, Python 3.9, 3.12 and 3.13 (analyzer self-test), the Redis version matrix and OpenLiteSpeed: not installed here
  (rows marked SKIPPED in the test run).
- The panel in Firefox or Safari, and with a screen reader. Accessibility was checked with axe and by keyboard.
- Automatic rollback of a failed update, cron, reverse DNS, model training and copy-install.
- `recover.php` with a valid token, behaviour with Redis down, the Live view's CSV download, a GeoIP upload, and saving a feed that
  is really fetched from outside.
- Scrolling time and error counts per job (section 10 item 3) were not timed.

## Remaining issues

None of these is Critical. The first is a High finding that stays partly open.

1. **Persian paths in rules and the never-check list do not match** (old, guard behaviour). The panel warns; matching decoded
   text would change which visitors are stopped, so it is a decision for a separate change to `guard/`.
2. Cases and the IP list and rule tables can show different counts for the same list (old: the analyzer counts seven calendar
   days, the panel a rolling period).
3. The full view (`view=details`) says "205 were stopped" where Overview says 189: it includes failed browser checks, and says so
   in its breakdown (old definition).
4. Searching twice adds to the filters in use; an empty search clears nothing (the chips do).
5. Only the Traffic search turns Persian text into the encoded form. The "Page contains" filter field takes the text as typed
   (old).
6. Searching a browser copied as "Chrome 124, Android" drops the system name.
7. Settings help longer than one line is cut with an ellipsis on a desktop; the whole text is under "More".
8. A failed save of the never-check list from IP lists shows the message on Settings.
9. The IP list "Add" box drops lines that are only a comment (old).
10. Decisions accepts an identity starting with `ip:` that the guard never reads (old).
11. With the panel inside the document root, an update's backup folder holds a `.htaccess` that reopens its own static files.
    No data is reachable; a PHP file requested there ends in a fatal error.
12. Two sign-ins by the same user within the same second get the same session token (old).
13. Narrow windows leave columns out (each is in the row's panel): Network in the request table up to 1400 px, device and score
    in Live below 1280 px, the visitor column in Cases between 1024 and 1280 px.
14. Small differences from the approved look: empty space under the Overview chart, one extra line on Traffic, and the floating
    "Save" bar on Settings, kept because the real sections are longer than in the mockup.
15. At 1366×768 the Cases decision buttons are just below the first screen.
16. While the warning that the numbers are old shows, past traffic has 14 / 11 rows (target 16 / 12) and Rules 3 on a phone (4).
17. On a phone, rule rows are taller than in the approved look (125 px), and the full view's readiness table scrolls in its box.
18. The rule tester sits below the whole rule list, far down with many rules; Users and list entries still have their filter
    form above the results.
19. The "Pause protection" confirmation does not take the focus (old).
20. The release ZIP is over 2 MB: a host on PHP's default `upload_max_filesize` must raise it (and `post_max_size`) before
    updating from the panel.

## Test run

`bash scripts/test-all.sh`, the full run. The summary table of the final run, with every SKIPPED and WARNING row and its reason,
is in the pull request description. There is no CI for this repository.
