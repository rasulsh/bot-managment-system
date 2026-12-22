# Panel redesign, Phase 1: audit and three directions

Baseline: version 2026.12.20 (`f157596`). Brief: [BRIEF.md](BRIEF.md). Nothing under `panel/` was changed.

Contents: [1 Summary](#1-summary) · [2 Method and dataset](#2-method-and-dataset) · [3 Jobs today](#3-the-six-jobs-today) · [4 Findings](#4-findings) · [5 Verdict on section 1 of the brief](#5-why-earlier-redesigns-looked-the-same) · [6 Stress test](#6-stress-test-of-the-current-panel) · [7 Test split](#7-layout-tests-and-behaviour-tests) · [8 The three directions](#8-the-three-directions-compared) · [9 Recommendation](#9-recommendation) · [10 Questions](#10-questions-for-the-owner) · [Appendix A Inventory](#appendix-a-inventory) · [Appendix B Test split in detail](#appendix-b-test-split-in-detail)

## 1. Summary

The current panel is well built and robust: no sideways page scroll at seven sizes, no console error, no script from the data ran, in four data states. Its problem is what it is about. Its unit is one request or one address, and it counts everything the guard stopped as a bot. Two results on the test data show what that costs:

- **The scraper cannot be seen.** A ring of 178 mobile addresses made 1,559 requests in seven days. The dashboard says about its network: "2,062 people, 0 bots".
- **The wrongly blocked customer is shown as a success.** A customer stopped 73 times at the checkout, with score 0 and a valid cookie, stands under "Biggest bots today: Stopped". Undoing it takes 7 clicks and 7 page loads.

One bug needs a fix now, whatever is decided about the redesign: on days with more than 40,000 log lines the visitor page can say "Nothing is recorded" for a visitor who has requests (F-01). I reproduced it.

## 2. Method and dataset

- Nine audit roles worked as separate subagents (UX, UI, data visualisation, tables, responsive, accessibility, performance, design system, then the critic, who attacked the other eight). The critic re-ran all nine Critical findings and 17 of the High ones. Severities below follow the critic where the two differ.
- The shared dataset is built by `bash scripts/redesign-fixture.sh DEST normal|stress|empty PORT` (own Redis, about 10 s for *normal*, 45 s for *stress*). Later phases should reuse it.

| State | Content |
|---|---|
| normal | 35,800 requests in 8 days, 14 rules, 5 lists, 6 decisions, 5 saved filters, one scraper ring, one wrongly blocked customer |
| stress | 230,000 requests in 7 days with the search index, 5,000 history entries, 60 rules, 25 lists (one with 50,000 entries), 40 decisions, 30 saved filters (25 on the Request log), 25 users; long, Persian, mixed-direction, emoji, script, null and extreme values in 5 % of visits |
| empty | a new install |
| degraded | *normal* with Redis down, an old snapshot and no index |

**Limits of the evidence.** The data is invented. The generator gives every ring request a valid cookie, so the ring is a scraper that *passes* the browser check. Without the cookie the current panel would count those requests as bots. Both cases must work in the new design. Only Chromium was used; no real operator was watched; there is no usage data.

## 3. The six jobs today

Measured in the browser on *normal* data at 1440×900, from the dashboard, signed in as admin.

| Job | Path | Clicks | Page loads | Scrolling | Remember or retype | Can the operator see that it worked? |
|---|---|---|---|---|---|---|
| 1 All right? | Dashboard. Test-mode rules: open *Details* | 0 (+1) | 1 | about 1,000 px to "what changed", 3,000 px to test mode | nothing | partly: "Settings saved" does not say which |
| 2 Who is scraping? | Dashboard > network > a row's Details > type part of the User-Agent in the filter > Apply | 3 | 3 | about 1,800 px | the network number, the User-Agent text | no: a list of requests without a group total |
| 3 Is it a bot? | Filtered log > Details > Look up a visitor > Block > open in log | 4 | 4 | about 1,000 px | that this address is one of 178 | only that a decision was stored |
| 4 Hurt a customer? | Look up > type the address > rule link > find the rule card > Switch off > Look up > type the address again > Allow | 7 | 7 | about 1,900 px | the address (typed twice), the rule name | no |
| 5 Pattern to protection | Details > New rule from this User-Agent > add the network > preview > Save; later Edit > Active > Save (refused) > tick a box off screen > Save anyway | 11 | 7 | about 5,000 px | the network number, where the rule went | partly |
| 6 Keep it running | One menu entry per task, 20 entries in 7 groups | 1 to 2 | 1 to 2 | menu content 1,136 px in 844 px | nothing | yes, per page |

By keyboard, a block starting from the Request log needs 106 Tab presses.

## 4. Findings

Reported were 119 findings with many duplicates. The merged list is below. *Local* means it can be fixed inside the present pages; *structural* means it follows from the page model. The last column lists the audit roles that found it.

### Root causes

| # | Root cause | A redesign is needed? |
|---|---|---|
| R1 | The unit is one request or one address. No page has a group with size, growth and shared traits. | yes |
| R2 | The guard's own action is treated as the truth: stopped = bot, not flagged = person. There is no "suspected" and no "stopped with little evidence". | yes |
| R3 | Pages follow storage (live file, index, Redis key, rules file), so one case is spread over several pages and context is lost between them. | yes |
| R4 | Evidence, decision, result and undo are never together. Success means "saved", not "worked". | yes |
| R5 | Controls and rare work come before the answers. | partly |
| R6 | No shared definitions: one outcome has several colours, one count several meanings, one period several lengths. | no, but do it now |
| R7 | Layers were added and never removed (two class systems, two token sets, two stacking scales). | no, but do it now |

### Critical

| ID | Finding | Kind | Evidence | Jobs | Found by |
|---|---|---|---|---|---|
| F-01 | The visitor page says "Nothing is recorded" and "whole day" for a visitor with requests, when a compressed day has more than 40,000 lines. | local bug, R3 | `panel/logpage.php:214`, `panel/data.php:714`; stress: 198.18.31.35 has 15 requests on 2026-12-21, the page shows none | 3, 4 | perf, critic, main session |
| F-02 | No page shows a group of visitors; the log cannot count or group what it lists. The ring is 1,559 separate "Allowed" rows. | structural, R1 | the only aggregates sit in the collapsed *Details* of the dashboard, one field at a time | 2, 3, 5 | ux, tables, dataviz, critic |
| F-03 | A wrongly blocked customer is counted and shown as a stopped bot. No number anywhere stands for possible wrong blocks. | structural, R2 | `analyzer/wouldact.py:155`: every 403 is a bot; dashboard "Biggest bots today" | 4 | ux, dataviz, critic |
| F-04 | A scraper that passes the browser check is counted as people, and nothing says "suspected". | structural, R2 | `analyzer/wouldact.py:162-200`; the network card says "0 bots" while a test-mode rule matches every ring request | 1, 2 | dataviz, critic |

### High

| ID | Finding | Kind | Evidence | Jobs | Found by |
|---|---|---|---|---|---|
| F-05 | The User-Agent and the network, the two facts that identify the hard case, are in no log row. | structural, R1 | ring filter result: "AS64496" appears nowhere | 2 | tables, critic |
| F-06 | Results come last. The Request log shows 1 full row at 1440×900 and 0 when filtered; each filter pushes the rows further down (first ring row at 1,205 px). | structural, R5 | section 6 | 2 | tables, ui, a11y, critic |
| F-07 | The visitor page leaves out the deciding evidence (route, User-Agent, network, devices on the address, similar visitors, earlier decisions) and gives its first screen to a search form and three "None" cards. | structural, R3 | `panel/views/identity.php:32-90`; first action at 938 px, evidence at 1,755 px | 3, 4 | ux, ui, responsive, critic |
| F-08 | On a shared mobile address the panel steers the operator to the address, not the device. The warning uses a fixed network list in code, the dashboard an editable file, and from a row it comes only after the block. | structural, R3 | `panel/iplists.php:1058`, `panel/dash.php:391`, `panel/index.php:1221` | 3, 4 | critic |
| F-09 | The undo is spread over three pages, and the reason leads to a rule editor that has no "Switch off". | structural, R4 | section 3, job 4 | 4 | ux |
| F-10 | No action names its result: "Temporary decision added." says neither who, what nor until when; no undo; nothing says whether requests stopped. | structural, R4 | `panel/lang.php:342` | 3, 4, 5 | ux, a11y, critic |
| F-11 | "Turn this into a rule" loses the pattern: only the User-Agent is carried, the network is retyped, and for the ring one shortcut opens an empty rule. | structural, R1 | `panel/uarule.php` | 5 | ux, critic |
| F-12 | Switching on a broad rule loops: the message says "below", the required box is about 1,050 px above and off screen. | local | reproduced twice | 5 | ux, critic |
| F-13 | A browser-check rule has no effect on visitors with a valid cookie, and the panel does not say so where the action is chosen. | structural, R4 | `guard/rules.php:544`; the ring's rule would stop none of its 1,559 matches | 5 | dataviz, main session |
| F-14 | "Stopped" is 202 on a card and 339 in the chart below it; "160 would be stopped" counts requests that were already stopped. | structural, R6 | `panel/dash.php:304` | 1, 5 | dataviz, critic |
| F-15 | "Needs your attention" knows only the machine. The ring and the customer raise nothing. | structural, R2 | `panel/health.php:544` onward | 1, 2, 4 | dataviz |
| F-16 | Evidence against a rule (addresses, valid cookies) is shown only while it is in test mode, and disappears once it can hurt someone. | structural, R2 | readiness data for `r-price` exists and is not shown | 4, 5 | dataviz |
| F-17 | A visitor lookup takes about 3 s and each rule preview about 3 s on 230,000 requests; the index answers the same questions in 1 to 25 ms. | structural, R3 | `panel/logpage.php:214`, `panel/rules.php:660` | 3, 5 | perf, critic |
| F-18 | Live: the drawer's Close button is under the top bar, at every size. | local, R7 | drawer z-index 60, header 1030 | 2, 3 | responsive, a11y, critic |
| F-19 | Live: Blocked, Allowed, CAPTCHA have the same grey badge since the Metis change. No test noticed. | local, R7 | `panel/assets/app.src.css:224` beats `:884-889` | 2, 4 | ui, ds, critic |
| F-20 | On a phone the log and Live show time and action but not who, where or why; about 65 % of the table is off screen. | structural, R5 | overflow tests pass, because the table scrolls in its own box | 2, 3 | responsive, critic |
| F-21 | Evidence and action are 950 px apart at 1366 and 1,790 px at 390 in a row's details. | structural, R4 | 24 buttons in one panel | 3 | responsive |
| F-22 | After a block from an indexed log row the filter and the position are lost. | local | `panel/index.php` sends an empty filter to the details view | 3 | responsive, critic |
| F-23 | Searching a list for 203.0.113.22 says "No entry matches" although it holds 203.0.113.0/27. | local | IP lists, Entries | 4 | tables, critic |
| F-24 | Keyboard: new Live rows push the focused row off screen; on a phone the closed menu holds 20 invisible Tab stops on every page. | structural / local | `panel/views/live.php:665`, `panel/views/layout.php` | 2 | a11y, critic |
| F-25 | Form errors are not linked to their fields. | structural, R7 | `gp_field()`, `panel/ui.php:356`; no `aria-invalid` in `panel/` | 5 | a11y |
| F-26 | Nothing can be selected or acted on in bulk. | structural, R1 | log, lists, decisions | 2, 5 | tables |
| F-27 | State labels are wrong when they matter: "Browser checks: Off" while 305 were served; with Redis down the pill still says rules are active. | structural, R6 | `gp_dash_mode_pill()`, `gp_dash_check_state()` | 1 | dataviz |

### Medium

| ID | Finding | Kind | Found by |
|---|---|---|---|
| F-28 | 20 menu entries with equal weight; rare work is visible, Change history is below the fold. | structural, R5 | ux, responsive |
| F-29 | Live and Request log are one job in two tools with different tables, filters and details. | structural, R3 | ux, tables |
| F-30 | The dashboard is a report: 3.4 screens, 6,500 px and more with *Details* open; the main chart shows customers' daily curve and answers no job. | structural, R5 | ux, dataviz, perf |
| F-31 | Badges carry everything: about 400 for 100 log rows, 59 % of all badges neutral grey, and grey is the strongest one. | structural, R6 | ui, ds |
| F-32 | One outcome has different colours and forms on different pages. | structural, R6 | ui, ds |
| F-33 | One filter form (operator + value per field) for every list, from 230,000 requests to 5 lists. | structural, R5 | ds, ui, responsive |
| F-34 | One long path takes a whole screen; action badges overlap the path. | local | tables, ui, critic |
| F-35 | The rule editor sits after all rule cards on a phone (18,302 px down with 60 rules) and gets no focus. | structural, R5 | responsive, a11y |
| F-36 | Settings at exactly 1024 px: help text 46 px wide, page 9,494 px high. | local | responsive, critic |
| F-37 | "Why was it stopped" is explained only on mouse hover. | structural, R4 | a11y |
| F-38 | Live is a table to the eye and plain text to a screen reader; the visitor page has no headings; every page has the same browser title. | mixed | a11y |
| F-39 | Of 50,000 list entries 49,800 cannot be browsed; the log cannot be sorted and its count stops at 10,000; column headers scroll away. | local | tables |
| F-40 | One rule has two different "7 days" counts; the preview shows figures for two different periods. | local, R6 | dataviz, perf |
| F-41 | 41 KB of script is repeated in every page and never cached; 23.6 % of `metis.css` is matched by any page; 209 KB flag styles for a country code already printed. | structural, R7 | perf, ds |
| F-42 | Two token systems; changing the panel's own tokens changes 5 of 763 elements on the dashboard. | structural, R7 | ds |
| F-43 | The view-only operator gets the admin page with dead buttons. | structural, R5 | critic |
| F-44 | A temporary decision asks for no reason. (Storing one would be new data: question 5.) | structural, R4 | critic |

### Low

Dark theme: red outline buttons 3.66:1. 11 px labels and 10 px codes in rows. 29 font sizes, no type scale. Unused helpers in `panel/ui.php`. Two sets of breakpoints. Two chart gaps drawn as zero.

### What is good and must survive

Rules described as plain sentences. Test mode with counts. The fast index with exact filters, shareable links and saved filters. Decisions that expire. "Pause all protection" as a confirmed step. The refusal to switch on a broad rule without consent. Change history with old and new values. The state "test mode, only 6 rules active". Skip link, focus rings, words beside colours, correct Persian text, themes. Strict roles.

### The case against a redesign

The critic was asked for it: "The worst harm here is not caused by layout. It comes from a few definitions and bugs. Each can be fixed in days, inside the present pages." That is right for R6, R7 and the local findings. It is not right for R1 to R4: a group cannot be a card on a page whose unit is a request, and a case cannot be closed across four pages. **So the redesign should be judged by jobs 2, 3 and 4, not by its looks.**

### Local fixes that should not wait

F-01, F-12, F-18, F-19, F-22, F-23. They are small and independent of the design. I recommend one ordinary patch release on `master` before or beside Phase 2. It is not part of Phase 1, so I did not start it.

## 5. Why earlier redesigns looked the same

| # | Claim in the brief | Verdict | Evidence |
|---|---|---|---|
| 1 | The tests enforce the layout | **Confirmed**, and smaller than it feels | `scripts/panel-metis-test.js:144` runs on every page; `scripts/panel-selftest.php:6882-6917`; `scripts/panel-ux-test.js:24` "fixed from now on". Only 93 of 2,487 checks assert pure looks. The tests were rewritten when Metis came (`8719b0a`), so they raise the cost of change, they do not forbid it. |
| 2 | The documentation froze the design | **Confirmed** | `docs/design-system.md:3-4`, `docs/ui-roadmap.md:255` (D6), comment in `panel/views/layout.php:43` |
| 3 | Every round was "labels and layout only" | **Partly** | True of 2026.11.45 and 2026.11.46 (`CHANGELOG.md:654`, `:629`). Round 8 added filters, sorting and details on demand, but kept routes and pages. The *Details* claim is right (`CHANGELOG.md:639`). |
| 4 | One set of helpers draws every page | **Partly** | 21 of 23 page states have the first card at the same place and width. But cards are written by hand about 100 times; the habit is in the views, not only in the helpers. Changing `panel/ui.php` alone would not change the panel. |
| 5 | Templates were applied as a skin | **Confirmed** | in `8719b0a` 118 of 119 literal ids in the views survived, in the same order |
| 6 | Changes went back and forth | **Confirmed** | phone cards added `3caa1ae`, removed `8719b0a` nine days later; no usage reason is given |
| 7 | An audit alone does not fix this | **Mostly** | 90 found, 88 fixed (`docs/ui-final-report.md:13`). A few did question structure (NAV-7, UX-13), but under the title "removes nothing". |

"Rebuilt at least four times in a month" could not be checked: this clone has no history before 2026-11-22.

**Bootstrap and Metis: drop both.** `metis.css` is 292,051 bytes; any page matches 23.6 % of it (460 of 3,669 rules; no grid, no modal). The CSS grew 3.6 times with Metis (105 KB to 378 KB, without flags) for the same pages.

## 6. Stress test of the current panel

23 page states at 7 sizes in 4 data states: 644 page views, automated, plus menus, dialogs and details opened by hand at 390, 768 and 1366.

| Check | Result |
|---|---|
| Page-level sideways scroll | none |
| Script from the data executed | none |
| Console errors, HTTP errors, PHP warnings | none |
| Content hidden in inner sideways scrollers at 390 px | Live 65 %, Request log 63 %, IP lists 65 %, GeoIP 57 %, Health 55 %, Users 53 %, Labels 47 % |
| Unusable control | Live drawer Close button, at every size (F-18) |
| Cramped menu | Users "Manage": 121 px wide at 390 and 768 |
| Unreadable text | Settings at 1024 px (46 px wide), Health job names at 390 to 1024 (50 px wide) |
| Overlap | action badges over the path in the log (F-34) |
| Slow pages (230,000 requests) | visitor 3 to 4 s, rule preview 2.5 to 3 s, compressed day view 1.2 to 3.2 s; all others under 110 ms |
| Longest pages, stress, 390 px | Change history 29 screens, rule editor 24, Rules 22, visitor 16, dashboard 12.7 |
| Redis down, old snapshot, no index | all pages answer; the state label on the dashboard is misleading (F-27) |

### Measurements

*Brief* is the table in BRIEF.md section 1; the *layout fixture* column repeats it on the same data. They agree except for small shifts from the number of open alerts.

| What | Size | Brief | Layout fixture | Normal | Stress |
|---|---|---|---|---|---|
| Request log: first row / rows visible | 1920x1080 | 872 px / 3 | 847 px / 4 | 776 px / 3 | 776 px / 4 |
| Live: rows visible | 1920x1080 | 11 | not measured | 11 | 10 |
| Rules: rules visible | 1920x1080 | 2 | 2 | 2 | 2 |
| Dashboard: main chart starts at | 1920x1080 | 1377 px | 1433 px | | |
| Request log: first row / rows visible | 1440x900 | 872 px / 1 | 847 px / 0 | 776 px / 1 | 776 px / 1 |
| Live: rows visible | 1440x900 | 6 | not measured | 6 | 7 |
| Rules: rules visible | 1440x900 | 1 | 1 | 1 | 1 |
| Dashboard: main chart starts at | 1440x900 | 1445 px | 1501 px | | |
| Request log: first row / rows visible | 1366x768 | 939 px / 0 | 914 px / 0 | 843 px / 0 | 843 px / 0 |
| Live: rows visible | 1366x768 | 4 | not measured | 4 | 4 |
| Rules: rules visible | 1366x768 | 0 | 0 | 0 | 0 |
| Dashboard: main chart starts at | 1366x768 | 1445 px | 1501 px | | |
| Request log: first row / rows visible | 390x844 | 856 px / 0 | 831 px / 0 | 774 px / 1 | 774 px / 1 |
| Live: rows visible | 390x844 | 1 | not measured | 1 | 3 |
| Rules: rules visible | 390x844 | 1 | 1 | 0 | 0 |
| Dashboard: main chart starts at | 390x844 | 1719 px | 1698 px | | |

Targets in section 7 of the brief: 16 log rows, 16 Live rows and 10 rules at 1440×900. The present panel reaches 1, 6 and 1.

## 7. Layout tests and behaviour tests

Counted from source; no suite was run in Phase 1. Every check is listed in [Appendix B](#appendix-b-test-split-in-detail).

| Class | Checks | In Phase 2 |
|---|---:|---|
| Behaviour (does not depend on the design) | 2,017 | keep as is |
| Mixed (a real behaviour found through a class name, tag or file name of this design) | 377 | port the selector, keep the check |
| Layout (only asserts the present look) | 93 | rewrite for the new design, or delete with it |
| **Total** | **2,487** | |

What Phase 2 has to know first:

1. Give the new views stable `data-*` hooks before porting any test. The 377 mixed checks are the real work.
2. `scripts/panel-metis-test.js:144` runs on 25 pages, so a new shell fails at once. Rewrite it in the same pull request as the shell.
3. Three things the tests forbid today may be wanted later: a bottom bar on phones, phone cards instead of a table, and page views without `gp_page_header()`.
4. A `.js` file is not served today (`panel/.htaccess:31`, `panel/assets/.htaccess:16`). Moving the inline script to a file needs both files and their test changed together. The updater accepts `.js`, not `.html` or `.svg`.
5. Two checks cannot fail today and need a real assertion: `scripts/panel-layout-test.js:396` and `:562`.
6. The XSS checks (`scripts/panel-selftest.php:871-889` and those around them) must render the new views too.

## 8. The three directions compared

Each prototype is one self-contained HTML file on the branch `redesign/prototypes`, made by its own designer who had not seen the current panel or the other two. All three place all 424 inventory items.

| | Current panel | A Investigation console | B Decision queue | C Protection path |
|---|---|---|---|---|
| Shell | left menu, 20 entries | command bar with a query line, permanent evidence pane | thin top strip, five places | strip of ten guard stages |
| Home is organised by | number cards and charts | traffic patterns (one browser on one network), problems in the pane | cases waiting for a decision | the path of a request |
| From signal to decision | open other pages | select a row, act in the pane | open the case, confirm a prepared choice | see where it stops, change that stage |
| Signature items kept | S1 to S9 | none (trace of S6) | none (trace of S4) | none (traces of S3, S7) |

**Block-map check: passed.** A fresh critic got 32 grey-box pictures (four designs, four screens, desktop and phone) in random order and sorted all 32 correctly. Most alike were A and B: 4 of 10 on the desktop, 5 of 10 on the phone. The critic's words: "The phone shells converge": each has a search field on top and a bar with the main jobs below.

### Clicks and page changes per job

From Home, 1440×900. Typing and Enter do not count.

| Job | Current | A | B | C |
|---|---|---|---|---|
| 1 All right? | 1 / 0 | 0 / 0 | 0 / 0 | 0 / 0 |
| 2 Who is scraping? | 3 / 2, no group found | 1 / 0 | 1 / 0 | 1 / 1 |
| 3 Decide on a row and see the effect | 4 / 3, effect not shown | 2 / 0 | 2 / 0 | 2 / 0 |
| 4 Wrongly blocked customer, from Home | not possible | 2 / 1 | 1 / 0 | 2 / 1 |
| 4 The same, by typed address | 7 / 6 | 2 / 1 | 2 / 1 | 2 / 1 |
| 5 Existing test rule switched on with CAPTCHA | not measured | 3 / 1 | 3 / 0 | 3 / 2 |
| 5 New rule, test mode, then on | 11 / 6 | 4 / 1 | 5 / 2 | 5 / 2 |
| Phone: job 4, from Home | not measured | 2 / 1 | 2 / 0 | 2 / 1 |

A page change is a new screen; a row or pane opening in place is none. The prototypes were counted by the critic with one set of rules; the current panel by the UX audit and me (its page loads in section 3 include the first page). The prototypes run on simulated live requests, so "see the effect" is proven as a design, not with a real guard. The last correction round (below) came after this count.

### Targets of section 7 of the brief

Normal data, no scrolling, my own measurement with one script for all three.

| What | Size | Target | Current | A | B | C |
|---|---|---|---|---|---|---|
| Past traffic, rows fully visible | 1440×900 | 16 | 1 | 22 | 26 | 24 |
| | 1366×768 | 12 | 0 | 17 | 22 | 19 |
| | 390×844 | 5 | 1 | 12 | 7 | 8 |
| Live, rows fully visible | 1440×900 | 16 | 6 | 22 | 26 | 24 |
| | 1366×768 | 12 | 4 | 17 | 22 | 19 |
| | 390×844 | 5 | 1 | 12 | 7 | 8 |
| Rules fully visible | 1440×900 | 10 | 1 | 14 (all) | 14 (all) | 14 (all) |
| | 1366×768 | 8 | 0 | 14 (all) | 13 | 12 |
| | 390×844 | 4 | 0 | 12 | 9 | 7 |
| Home: state, problems, main trend | 1440×900 | all | trend at 1,100 px and lower | yes | yes | yes |
| | 1366×768 | all | no | yes | yes | yes |
| Home: state and problems | 390×844 | both | no | yes | yes | yes |
| Main jobs in one tap | 390×844 | yes | no, behind a menu | yes | yes | yes |

A and C use one list for past and live traffic.

No target looks wrong. The strictest is 16 log rows; all three exceed it with rows of 29 to 30 px. On phones rows are taller on purpose.

In three data states, three sizes and both themes, all three showed no console error, no sideways page scroll, no outside request and no script from the data. Not tested: Firefox, a screen reader, axe, a real phone.

### Qualities

Scores 1 to 5 and reasons by the critic from the first walk, before any correction; they were not scored again. The critic did not score the current panel; that column is mine, from the findings in section 4.

| | Current | A | B | C |
|---|---|---|---|---|
| Usability | 2: jobs 2 to 5 cross pages | 4: consistent, terse | 4: guided, weak off the queue | 3: concept first |
| Hierarchy | 2: controls before answers | 3: table competes with problems | 5: one case leads | 3: strip, path and problems compete |
| Growth (rules, lists, users) | 3: search works, pages get very long | 5: dense lists, one query line | 3: queue depends on its detectors | 3: tied to ten stages |
| Visual clarity | 2: about 400 badges on a log page | 4: crowded pane | 5: calm, plain sentences | 3: repeated lines |
| Navigation speed | 2: 20 entries, scrolling menu | 4 | 4 | 4: best for a typed address |
| Small screens | 2: 65 % of the table off screen | 4: actions pinned | 4: long case, actions below | 4: compact |
| Daily fit | 2: a report to read | 4: good for investigation | 4: good routine, false calm | 3: overhead remains |

### Main weakness of each direction, in the critic's words

The critic walked the prototypes twice. After the first walk each designer corrected the defects that made a job fail or mislead. These are the quotes from the second walk:

- **A:** "Home sorts traffic by fixed signs of suspicion and says 'Nothing unusual' about the rest. When I gave the scraper a current browser version and 85% product pages, it was filed there, although it had grown 73%. It still expects an analyst who reads the table."
- **B:** "The queue makes decisions so easy that the owner may not check what they do. A new rule that has never run is preset to start now, and switching on a tested rule from its case creates a second copy. Few will look behind the prepared answer."
- **C:** "The owner must first learn ten internal stages of the guard. The track takes almost half of every traffic row, mostly to draw the same full line, while page and browser names are cut off."

**Corrected after that second walk**, checked by the designers' scripts and by my own run at three sizes, not again by the critic:

- A no longer says "Nothing unusual". Groups show their growth, and fast growers without a known sign get their own section.
- B switches on the tested rule itself (I repeated it: one rule, no copy), and a rule that has never run is preset to "Test first". Tested first and then switched on, job 5 now takes 4 / 0 by the designer's count.
- C shows in place what a rule did after it was switched on, with Undo.

Still true: B is only as good as its case rules, A asks for a reader, C asks for ten stages to be learned. A and C have no way to dismiss a problem.

### Implementation risk

| | A | B | C |
|---|---|---|---|
| New data needed | none: patterns come from the existing index (0.03 s normal, 0.30 s on 230,000 rows for 24 h) | a small panel-owned file for postponed and dismissed cases | counts per stage for allow lists and decisions, which the guard does not record today |
| Hardest part | list and pane that also work without JavaScript; one query line that maps to all present filters | detection rules that miss little and do not cry wolf | drawing every request truthfully; ten stages must stay in step with the guard |
| If the search index is missing | patterns fall away, the list stays | most cases fall away | the path stays, groups fall away |
| Tests | about the same for all: section 7 | same | same |
| Risk | medium | medium to high | high |

## 9. Recommendation

**Build B, with one named part of A: the traffic and rules workspace.** B's queue is Home and the place where cases are decided. Traffic and Rules work as in A: a dense list on the left, a permanent pane with evidence and action on the right, and the list by pattern one click away.

Why:

1. The panel is for one owner who opens it for a few minutes and needs to know what to do. B answers that with sentences and a prepared decision; A answers it with a table to be read.
2. The audit says a case is spread over several pages (R3) and that evidence, decision, result and undo are never together (R4). In B they are one object. Job 4 takes one click from Home; today it takes seven clicks and seven page loads, and only if you know the address.
3. B's Decided page keeps every decision with its effect and its undo. Nothing in the current panel does that.
4. A's list and pane hold growth better: with 60 rules A shows 26 rows on one screen, B 15.

How sure I am: **moderately**. The critic first recommended A, because B's queue then lost a slightly changed scraper without a trace. B now always ends its queue with "groups that grew but match no case", and the critic changed to B, "small margin". Three conditions therefore belong to this choice:

- The line for groups outside all cases stays, so an empty queue never claims that nothing is there.
- A rule that has never run starts in test mode by default.
- Every case says why it is there, and the case rules are tried against your real logs before Phase 3 ends. That happens on your side; real logs never enter this public repository.

**What would change my mind**

- *To A:* real logs fill the queue with false cases; or you use the panel mainly to look around and search, not to clear things.
- *To A as well:* you do not want the panel to store postponed and dismissed cases (question 5). B loses much without that.
- *To C:* you explain a block correctly more often with the path than with a sentence. C's best idea, showing where a request was stopped, can also live inside a case.
- *Against any redesign now:* production shows that the local fixes in section 4 already solve your daily trouble.

## 10. Questions for the owner

**Needed to choose**

1. Which direction: A, B, C, or B with A's traffic and rules workspace (recommended)?
2. Should the six local fixes (F-01, F-12, F-18, F-19, F-22, F-23) go out first as an ordinary patch release? I recommend yes.

**Needed before Phase 2**

3. How many log lines does the shop write per day? Above 40,000, F-01 hides visitors today.
4. Do the scrapers you see hold a valid cookie (they pass the browser check) or not? The test data assumes they do. It decides which action the panel should suggest first.
5. May a temporary decision store a short reason, and may the panel remember postponed or dismissed problems? Both are new data owned by the panel. Without them, those buttons are left out.
6. How does a wrongly blocked customer reach you, and what do they know: the time, the address, the page? A reference code on the blocked page would make job 4 trivial, but it needs a change in the guard, which is out of scope.
7. Which addresses are product pages in your shop? The present panel has no such setting; a general rule (first part of the path) may be good enough.
8. May operators (view only) open the forms for rules and lists to look at them, or should those be hidden?

**A warning that also applies today.** Current versions of Chrome on Android send the text "Android 10; K" for every phone. A rule on that text plus a mobile network, like the test rule in this dataset, would hit ordinary customers. A pattern rule must include the browser version. This is general knowledge about Chrome, not measured on your shop.

## Appendix A: Inventory

Contract for the redesign: every row must have a place in the new panel. Taken from panel/acl.php, panel/index.php, panel/views/ and the helpers they call, then compared with the pages of the running copy (34 URLs, three roles).

Roles: D = demo, O = operator, A = admin. `O view` = the operator sees the control disabled. CONFIRM = a browser dialog asks first. `KEY_op`, `#hash` and parameter names are written as in the URL.

### 1. Routes: lowest role for GET and POST

All routes are `panel/index.php?r=ROUTE`. Each POST needs a CSRF token and answers with a redirect; a role that is too low gets 403 and an audit line.

| ID | Route | GET | POST | POST actions |
|---|---|---|---|---|
| RTE-01 | dashboard | demo | admin | killswitch = stop, start |
| RTE-02 | live | operator | admin | none |
| RTE-03 | logs | operator | admin | none |
| RTE-04 | identity | operator | admin | override = deny, challenge, captcha, allow, clear; label = bot, human, clear |
| RTE-05 | rules | operator | admin | do = save, preview, discard_invalid, duplicate, toggle, delete, move, starter |
| RTE-06 | iplists | operator | admin | do = set, delete, preview, save, entry_add, entry_remove, compile, rollback, feed_save, feed_update, feed_delete, feed_accept_hold, feed_discard_hold, feed_accept_cap, feed_manual |
| RTE-07 | overrides | operator | admin | override = deny, challenge, captcha, allow, retime, clear; from=quick with quick = KIND:SECONDS |
| RTE-08 | geo | operator | admin | do = upload, compile, delete, rollback |
| RTE-09 | models | operator | admin | job = train, train_clf, promote_ml, promote_clf |
| RTE-10 | replay | operator | admin | action = apply, full |
| RTE-11 | labels | operator | admin | label = clear |
| RTE-12 | settings | operator | admin | action = save, reset, staff_rotate |
| RTE-13 | captcha_preview | operator | admin | none (image) |
| RTE-14 | config_file | admin | admin | action = save_file |
| RTE-15 | jobs | operator | admin | job = verify, nightly, snapshot, geo_compile; seen; cron_refresh; perm_refresh; logindex = backfill, cancel, off, on, rebuild |
| RTE-16 | update | admin | admin | do = upload, apply, discard, verify, pip, rollback |
| RTE-17 | audit | operator | admin | none |
| RTE-18 | export | admin | admin | window, mask (download) |
| RTE-19 | users | admin | admin | do = create, role, enable, disable, reset, delete, unlock |
| RTE-20 | account | demo | demo for do=password; operator for do=filters; admin for anything else | do = password; do = filters with op = save, rename, delete |
| RTE-21 | logout | demo | demo | sign out (POST only has an effect) |
| RTE-22 | login | public | public | username, password |
| RTE-23 | recover.php (own file) | token | token | token = roll back an update |

### 2. Shell, navigation, sign-in and shared behaviour

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| NAV-01 | Sidebar group Overview | Dashboard | sidebar -> dashboard | D O A |
| NAV-02 | Sidebar group Traffic | Live traffic, Request log, Look up a visitor | sidebar -> live, logs, identity | O A |
| NAV-03 | Sidebar group Protection | Rules, IP lists, Temporary decisions, Never-check list, GeoIP | sidebar -> rules, iplists, overrides, settings#set-paths, geo | O A |
| NAV-04 | Sidebar group Learning | Bot-detection models, What-if test, Your labels | sidebar -> models, replay, labels | O A |
| NAV-05 | Sidebar group Settings | Settings, Config file | sidebar -> settings, config_file | settings O A; config_file A |
| NAV-06 | Sidebar group System | Health and tasks, Updates, Change history, Export | sidebar -> jobs, update, audit, export | jobs, audit O A; update, export A |
| NAV-07 | Sidebar group People | Users, My account | sidebar -> users, account | users A; account D O A |
| NAV-08 | Role-filtered menu | Entries a role cannot open are left out: 20 for admin, 16 for operator, 2 for demo | layout.php + acl.php | all |
| NAV-09 | Never-check list shortcut | Own menu entry for one Settings section; highlighted while that section is open | settings#set-paths | O A |
| NAV-10 | Sidebar icon mode | From 992 px: full or icons only, remembered; names as tooltips | localStorage gp_sidebar | all |
| NAV-11 | Sidebar on small screens | Below 992 px: slide-in panel, backdrop, Esc, focus returns to the button | layout.php | all |
| NAV-12 | Brand link | Goes to the Dashboard | header | all |
| NAV-13 | Breadcrumb | Group, page and current object | header | all |
| NAV-14 | Theme menu | Light, Dark, Auto (follows the system); no flash on load | localStorage gp_theme; also on login and error pages | all, signed out |
| NAV-15 | User menu | Name, role, My account, Log out | header; POST r=logout (CSRF) | D O A |
| NAV-16 | Version in the footer | Shows the installed version | footer | D O A |
| NAV-17 | Skip link | Jumps to the content | #main | all |
| NAV-18 | Demo banner | Says that sensitive data is hidden | layout.php data-demo-banner | D |
| NAV-19 | Operator banner | Says that the role can see but not change | layout.php data-role-banner | O |
| NAV-20 | Read-only forms | Buttons of POST forms the role may not send are disabled or not drawn; the server refuses them too | body data-readonly, acl.php | O (and D) |
| NAV-21 | Message in context | The result of an action is drawn in its own section, scrolled to and focused; falls back to the page top | #msg-SECTION, signed flash | all |
| NAV-22 | Confirmation dialog | Browser confirm before a destructive action (each one is marked CONFIRM below) | data-confirm | A |
| NAV-23 | Double-send lock | A form is locked while it is being sent | layout.php | all |
| NAV-24 | Unsaved-changes warning | Warns before leaving a changed form: settings, rule, IP list, feed, config file, create user | data-gp-form | A |
| NAV-25 | Error summary | Lists refused fields with links; focused on load | settings, editors | A |
| NAV-26 | Help tips "?" | Explanation on hover, focus or tap; Esc closes; shows the config key where useful | gp_tip | O A |
| NAV-27 | "About this page" | Collapsible explanation on many pages | rules, iplists, geo, labels, settings, update, users | O A |
| NAV-28 | Docs links | Reason codes and classifier label documentation | links to docs on GitHub | O A |
| NAV-29 | Copy link | Copies a share URL | Request log | O A |
| NAV-30 | Filter drawer | Below 640 px filters sit behind "Filters (N)" with Apply, Clear, Close | all filter forms | O A |
| NAV-31 | Filter chips | Each active filter is a removable chip; Clear all | all filter forms | O A |
| NAV-32 | Multi-select pick list | Many values per field; search box when over 20 options | filters | O A |
| NAV-33 | Is / is not operator | Most filter fields can be inverted | KEY_op=not | O A |
| NAV-34 | Clean filter URLs | Empty fields are removed from the URL, so it can be shared | layout.php | O A |
| NAV-35 | Tabs | Hash deep links, arrow keys; a select replaces them on phones; error count on a tab | #GROUP-TAB | O A |
| NAV-36 | Hash opens closed sections | A link to a section inside a closed block opens it | layout.php | O A |
| NAV-37 | Truncated values | Long paths, queries and User-Agents expand in place | gp_trunc | O A |
| NAV-38 | Row "..." menu | Extra row actions; arrow keys, Home, End, Esc | rules, iplists | O A |
| NAV-39 | Sortable headers | Sort asc / desc; state in the URL | sort=KEY or sort=-KEY | O A |
| NAV-40 | Reason badge | Plain name, code, tooltip, "test mode" mark, link to the rule or list it names | reasons.php | O A |
| NAV-41 | Country flags | Flag next to a country or address | rows and lists | O A |
| NAV-42 | Upload size check | The browser checks the file size first; a too-large POST has its own message | geo, iplists, update | A |
| NAV-43 | Time zone label | Time columns and notes say which zone they use | headers | all |
| NAV-44 | Sign-in form | Username, password; username kept after an error; product summary at the side | POST r=login | signed out |
| NAV-45 | Sign-in messages | Wrong password, locked out for N minutes, expired form | r=login | signed out |
| NAV-46 | Return to sign-in | A signed-out visitor goes to login; a signed-in one skips it | index.php | all |
| NAV-47 | Panel IP allowlist | 403 for an address outside the list; bare 404 when the panel is not installed | index.php | all |
| NAV-48 | 403 page | Denied page with links the role may open; audited | any route; event acl_denied | D O |
| NAV-49 | 404 page | Unknown page, same links | any unknown route | D O A |
| NAV-50 | Expired form message | A POST with a bad CSRF token is refused with a message | all POST | all |
| NAV-51 | Update recovery page | Works when the panel does not: verify and roll back with a one-time token; bare 404 without it | recover.php (GET a=verify, ts, k; GET or POST token) | token holder |

### 3. Dashboard

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| DSH-01 | Freshness line | Age of the numbers, time zone, Stale badge | r=dashboard | D O A |
| DSH-02 | Protection mode pill | Active / test mode / paused | header | D O A |
| DSH-03 | Pause all protection | Asks on the page first (Cancel link), then stops the guard | kill_confirm=1; POST killswitch=stop confirm=1 | A |
| DSH-04 | Resume protection | Starts the guard again | POST killswitch=start | A |
| DSH-05 | Summary sentence | One plain sentence, coloured by the worst alert, with critical and warning counts | link to #dash-attention | D O A |
| DSH-06 | Open-to-all-addresses note | Says that the panel has no IP allowlist | dashboard | A O |
| DSH-07 | Needs your attention | List of open alerts: level, text, action; first ones shown, the rest in a disclosure; empty line | #dash-attention | O A |
| DSH-08 | Alert "Open" button | Goes to the page (and section) that fixes the alert | link per alert | O A by route |
| DSH-09 | Alert: retry a feed | Fetches the failing list again | POST r=iplists do=feed_update | A |
| DSH-10 | Alert: remove a feed | CONFIRM; removes the failing list | POST r=iplists do=feed_delete | A |
| DSH-11 | Alert: mark customers | Link when the bot model lacks labels | labels | O A |
| DSH-12 | Alerts: guard and Redis | Redis down, quick pass, guard errors, eviction policy, secret or salt still the default | alert ids redis_down, degraded, guard_errors, evictable, secret_default, salt_default | O A |
| DSH-13 | Alerts: exposure and permissions | Data reachable from the web, secret readable, writable files, cron not executable, incomplete scan | exposed, data_exposed, perm_* | O A |
| DSH-14 | Alerts: jobs and cron | Failing, late, skipped by the lock, warning, never ran; queue stuck; cron missing, wrong, unknown; PHP and Python of cron | job_*, queue_stuck, cron_*, gv_python_* | O A |
| DSH-15 | Alerts: data and storage | Disk low, logs over the cap, snapshot missing or stale, time zone mismatch | disk_low, over_cap, snapshot_*, tz_mismatch | O A |
| DSH-16 | Alerts: rules, lists, geo | Rules invalid or cache stale; list file missing, corrupt, dropped, pending, failed; GeoIP warnings | rules_*, iplist_*, geo_* | O A |
| DSH-17 | Alerts: feeds and crawler ranges | Feed failing or held; ranges missing, invalid, old, without a feed | feed_*, bot_ranges_* | O A |
| DSH-18 | Alerts: other | Bot model not eligible, CAPTCHA without GD, panel-wide sign-in limit, update not verified, rollback or pip failed | clf_ineligible, captcha_gd, login_global, update_* | O A |
| DSH-19 | Cron setup card | Crontab lines to copy while a required job has never run | #cron-setup | O A |
| DSH-20 | Card All requests | 24 h total and change against the previous 24 h | dashboard | D O A |
| DSH-21 | Card From bots | Share, would be stopped, unverified | dashboard | D O A |
| DSH-22 | Card Stopped | Blocked, limited, failed checks | dashboard | D O A |
| DSH-23 | Card Browser checks | State of the check; link to the share setting | settings#f-challenge-pct | D O A (link O A) |
| DSH-24 | Chart People and bots, per hour | Stacked bars: people, unverified, bots let through, bots stopped; tabs 24 h and 7 d | #dmain-h24, #dmain-d7 | D O A |
| DSH-25 | Chart: last-week line | Same hour last week (24 h tab) | chart | D O A |
| DSH-26 | Chart: change markers | Changes from Change history; near ones merge; tooltip lists them; also a list | chart | O A |
| DSH-27 | Chart: tooltip | Numbers on hover, focus or first tap; Esc hides | chart script | D O A |
| DSH-28 | Chart: hour link | A bar opens the Request log at that hour | logs&date=&t= | O A |
| DSH-29 | Chart: Show the numbers | Table: Hour, People, Unverified, Bots let through, Bots stopped, Same hour last week | disclosure | D O A |
| DSH-30 | Table Biggest bots today | Bot, Network, Requests, Status (stopped, would be stopped, let through), Details link | logs&ua= | O A |
| DSH-31 | Where requests come from | Networks: name, kind, AS, count, split bar, legend; empty text says how to set up GeoIP | dashboard | O A |
| DSH-32 | Details block | Collapsed second half of the page | #dash-details | O A |
| DSH-33 | Status strip | Mode, alerts, jobs ok of total, snapshot age, version | chips; Updates link | O A (Updates A) |
| DSH-34 | Six number tiles | Requests, allowed, challenged, blocked, limited, would act: sparkline, change, link to the log | logs with act, sh, wa | O A |
| DSH-35 | Tile extras | Token share, solve rate, no-token count | tiles | O A |
| DSH-36 | Hidden by exclusions | How many requests the monitoring exclusions hide; show them; change them | logs&x=0; settings#set-monitor | O A |
| DSH-37 | Table Ready to switch on? | Rule or list, hits 24 h and 7 d, addresses / devices, valid token share, hint; quiet ones in a disclosure | dashboard | O A |
| DSH-38 | Browser check and CAPTCHA funnel | Served, solved, passed, failed, median seconds, CAPTCHA level share | dashboard | O A |
| DSH-39 | Top lists | Tabs IPs, Devices, User-Agents, Paths, Countries, ASNs; columns Item, Requests, Share, Outcome mix, Quick action | #dtop-ips ... | O A |
| DSH-40 | Top lists: look up and block / allow | Look up; quick decisions for addresses and devices | identity; POST r=overrides from=quick | O A look up; A decide |
| DSH-41 | Top lists: open in log or live | Links for User-Agent, path, country, AS | logs, live&minutes= | O A |
| DSH-42 | Who is the busiest client | Explains the top address or device | dashboard | O A |
| DSH-43 | Background jobs block | State per job, queue | link jobs&job= | O A |
| DSH-44 | System status block | Redis endpoint, auth, breaker, last guard error, enforce and signal switches | #dash-sys-redis | O A |
| DSH-45 | Log storage block | Size and cap, today, compressed and waiting days, projection, free disk, last rotation, pipeline state | dashboard | O A |
| DSH-46 | Models block | Label counts, live and candidate state, next training | models#clf-labels | O A |
| DSH-47 | GeoIP and lists block | Age, scheduled, failing | geo, iplists | O A |
| DSH-48 | Permissions block | Result of the file scan | jobs#perms | O A |
| DSH-49 | More: control group gap | Difference for the control group; empty text links to the setting | settings#set-holdout | O A |
| DSH-50 | More: signal coverage | Share of requests with each verdict; says when a signal is off | bars | O A |
| DSH-51 | More: score distribution | Histogram | chart | O A |
| DSH-52 | More: response status | Bars; empty text links to outcome capture | settings#set-holdout | O A |
| DSH-53 | More: score reasons | Most frequent reasons, linked to the log | logs&reason= | O A |
| DSH-54 | More: rules by hits | Bars, linked | logs&reason= | O A |
| DSH-55 | More: unverified addresses, quick pass | Two counts | dashboard | O A |
| DSH-56 | No or stale snapshot | Notice in place of empty numbers | dashboard | D O A |
| DSH-57 | Demo dashboard | Reduced page: mode, summary, 4 cards, chart without links or markers | views/demo.php | D |
| DSH-58 | Demo: number tiles | 10 counts of the last 24 h, and 5 CAPTCHA counts when there are any | views/demo.php | D |
| DSH-59 | Demo: setup at a glance | Counts of rules, lists, healthy jobs | views/demo.php | D |

### 4. Log filters (one shared set: Request log and Live traffic)

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| FLT-01 | Action | Outcome of the request; many values | act, act_op | O A |
| FLT-02 | Path | Contains / does not contain | path, path_op | O A |
| FLT-03 | IP | Is / is not; address, CIDR, list of both | ip, ip_op | O A |
| FLT-04 | User-Agent | Contains / does not contain | ua, ua_op | O A |
| FLT-05 | Query parameter | Name and value: has, is, is not; name alone means present | qpn, qp, qp_op | O A |
| FLT-06 | Method | Is / is not | method | O A |
| FLT-07 | Query string | Has, is, not, regular expression; a bad pattern gets a message | qs, qs_op | O A |
| FLT-08 | Device | Is / is not | dev | O A |
| FLT-09 | Country | Pick list | cc | O A |
| FLT-10 | AS number | Is / is not | asn | O A |
| FLT-11 | Reason | Pick list with all codes, rules and lists | reason | O A |
| FLT-12 | Response status | 2xx, 3xx, 404, 4xx, 5xx | status | O A |
| FLT-13 | IP list type | Matched an allow or block list | ipl | O A |
| FLT-14 | IP list name | Matched this list | ipln | O A |
| FLT-15 | Bot verification | Not checked, verified, refuted | botv | O A |
| FLT-16 | Token state | Valid, silent visitor id, none, bad | tok | O A |
| FLT-17 | Temporary decision | None, allow, deny, check, CAPTCHA | ovr | O A |
| FLT-18 | Test mode | Active or test mode | sh | O A |
| FLT-19 | Would be stopped | Would have been stopped / only the check page | wa | O A |
| FLT-20 | Control group | Normal or control group | hold | O A |
| FLT-21 | Effective score | From / to | esc_min, esc_max | O A |
| FLT-22 | Base score | From / to | sc_min, sc_max | O A |
| FLT-23 | Show excluded traffic | Shows or hides what monitoring exclusions remove | x=0, x=1 | O A |
| FLT-24 | "(none)" value | Finds rows where a field is empty; at most 8 values per field | any field | O A |
| FLT-25 | Saved filters: use | List per user; a click loads it | panel on logs and live | O A |
| FLT-26 | Saved filters: save | Saves the current filter under a name; audited | POST r=account do=filters op=save | O A |
| FLT-27 | Saved filters: rename | New name | op=rename | O A |
| FLT-28 | Saved filters: delete | Removes it (no confirm) | op=delete | O A |

### 5. Request log

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| LOG-01 | Index search | Default view: all indexed days, newest first | r=logs | O A |
| LOG-02 | From / to | Date and time range | from, to | O A |
| LOG-03 | Load more | Next 100 older rows; without script a link | before= | O A |
| LOG-04 | Back to newest | Note on an older page with a link back | logs | O A |
| LOG-05 | Status line | Rows shown, total, time zone, search time, Searching state | logs | O A |
| LOG-06 | Index freshness | "Index up to HH:MM:SS"; notice when it lags | logs | O A |
| LOG-07 | Coverage notice | Says which days are not indexed or still being built | link jobs#jobs-logindex | O A |
| LOG-08 | Hidden rows line | How many rows exclusions hide; show them | x=0; settings#set-monitor | O A |
| LOG-09 | Skipped addresses notice | Says that some addresses are never logged | log_skip_ips | O A |
| LOG-10 | Partial result, error and Retry | Says why a search is incomplete or failed | logs | O A |
| LOG-11 | Search JSON | Rows and totals; JSON errors 400, 401, 403, 500, 503 | r=logs&api=search | O A |
| LOG-12 | Export CSV | The rows of this page | export=csv | O A |
| LOG-13 | Share link | Copies the URL of this search | logs | O A |
| LOG-14 | Day view | Reads one day's file, works without the index | view=day | O A |
| LOG-15 | Automatic day view | Used when the index is off, building, missing, broken or unsupported; says why | logs | O A |
| LOG-16 | Day view: date and jump to time | Opens a day at a time | date, t | O A |
| LOG-17 | Day view: rows per page | 50, 100, 200, 500 | n | O A |
| LOG-18 | Day view: paging | Newest, Older, Newer, Last of the day | pos, dir, first=1, cursor (old links) | O A |
| LOG-19 | Day view: progress notices | Lines scanned, compressed day, time budget with Continue, scan limit | day view | O A |
| LOG-20 | Day view: empty state | Reason and state of the data pipeline | day view | O A |
| LOG-21 | Day view: search all days | Same filter in the index | link | O A |
| LOG-22 | Rows list | Time, Action, Request, Route / query, IP, Score, HTTP, Details | logs | O A |
| LOG-23 | Row badges | Test mode, control group, temporary decision, reason codes | logs | O A |
| LOG-24 | Filter from a cell | A click on route / query or a badge narrows the search | row links | O A |
| LOG-25 | Row details | Opens in place, or as its own page | row=&rid=, ix=ID, frag=1 | O A |
| LOG-26 | Original log line | Raw JSON line of an index row; notice when it is gone | ix=ID&raw=1 | O A |
| LOG-27 | Details: request fields | Request, identity, score, counters, with raw keys | details | O A |
| LOG-28 | Details: query parameters | Table of names and values | details | O A |
| LOG-29 | Details: response outcome | Status, size, duration when captured | details | O A |
| LOG-30 | Details: look up | Opens the visitor page | identity&id= | O A |
| LOG-31 | Details: new rule from User-Agent | Opens the rule editor filled in | rules&new=1&qua= | A |
| LOG-32 | Details: block User-Agent | Opens a filled block rule | rules&new=1&uaft=&uact=block | A |
| LOG-33 | Details: check User-Agent | Opens a filled browser-check rule | rules&new=1&uaft=&uact=challenge | A |
| LOG-34 | Details: temporary actions | Quick decisions for address and device | POST r=overrides from=quick | A |
| LOG-35 | Details: operator label | Bot, human, clear | POST r=identity label= | A |

### 6. Live traffic

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| LIV-01 | Live stream | New requests as they come | r=live | O A |
| LIV-02 | Poll JSON | Rows, stats, cursor | r=live&poll=1 (cursor, filters, show, watch, mode, minutes, start, end) | O A |
| LIV-03 | State line | Live, paused, hover, hidden, done, error, signed out | live | O A |
| LIV-04 | Pause / Resume | Stops and starts the stream; also on hover and when the tab is hidden | live | O A |
| LIV-05 | Refresh | 2, 5, 10, 30 s, or paused | interval_s, stored | O A |
| LIV-06 | Rows on screen | 200, 500, 1000 | keep, stored | O A |
| LIV-07 | Hide exclusions | Checkbox and hidden count | x | O A |
| LIV-08 | Mode | Follow live, or a fixed window | mode=live, window | O A |
| LIV-09 | Window: last minutes | 1, 5, 15, 60 | minutes | O A |
| LIV-10 | Window: start and end | Exact times; note about compressed days | start, end | O A |
| LIV-11 | Show only | Allowed, checked, CAPTCHA, blocked, rate limited, test mode, verified crawlers | show | O A |
| LIV-12 | Watched list | Up to 20 addresses or devices, marked in the stream | localStorage gp_live_watch | O A |
| LIV-13 | Stats strip | Requests, rate, count per class, addresses, devices | live | O A |
| LIV-14 | Chart per second | Stacked bars with legend | live | O A |
| LIV-15 | Live table | Time, Action, Request, Route / query, IP, Device, Reasons, Score, HTTP, Details; capped notice | live | O A |
| LIV-16 | Top right now | Address, device, User-Agent, path, query, country; a click adds a filter | live | O A |
| LIV-17 | Details drawer | All fields; Esc closes; modal on phones | live | O A |
| LIV-18 | Drawer links | Look up address or device, watch / unwatch, open in the log | live | O A |
| LIV-19 | Drawer actions | User-Agent rule, label, temporary decision | as LOG details | A |
| LIV-20 | Clear screen | Empties the list | live | O A |
| LIV-21 | Export CSV (this view) | The rows on screen, made in the browser | guard-live.csv | O A |
| LIV-22 | Empty and no-script notices | Says why nothing is shown | live | O A |

### 7. Look up a visitor

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| VIS-01 | Search | Address or device id | r=identity&id= | O A |
| VIS-02 | Scores | Past behaviour, unusual behaviour, bot model | visitor page | O A |
| VIS-03 | Bot verification | Verified or refuted crawler; honeypot mark | visitor page | O A |
| VIS-04 | Active temporary decisions | Kind and time left | visitor page | O A |
| VIS-05 | Shared-address warning | Mobile or shared network: a block hits many people | visitor page | O A |
| VIS-06 | Allow-list warning | Says that an allow list makes a decision useless; check link | shadow=1 | O A |
| VIS-07 | Set a decision | Block, Browser check, CAPTCHA, Allow, with preset or minutes | POST r=identity override=, ttl, ttl_minutes | A |
| VIS-08 | Remove decisions | Clears them | POST r=identity override=clear | A |
| VIS-09 | Temporary actions | Block 15 min, check 1 h, CAPTCHA 1 h, allow 1 h | POST r=overrides from=quick quick=KIND:SECONDS | A |
| VIS-10 | Custom... | Opens the full form filled in | overrides&new=ID#override-add | A |
| VIS-11 | Operator label | Label as bot, human, or clear | POST r=identity label= | A sets; O sees |
| VIS-12 | Filter of requests | Action, path | act, path | O A |
| VIS-13 | Recent requests | Action, status, time, path, scores, flag, reasons; says which days were searched | visitor page | O A |
| VIS-14 | Row menu: User-Agent actions | Block or check this User-Agent | rules&new=1&uaft= | A |
| VIS-15 | Open in the log | Same address or device | logs&ip=, logs&dev= | O A |
| VIS-16 | Empty and Redis-down notices | Says what is missing | visitor page | O A |

### 8. Rules

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| RUL-01 | Rule list | Cards: name, mode, off / expired, id, plain sentence, hits 24 h and 7 d, last match, expiry | r=rules | O A |
| RUL-02 | Chips All, Active, Test, Quiet | Counts and quick filter | show | O A |
| RUL-03 | Filters | Action, mode, state, text; more: country, AS, User-Agent | action, mode, state, q, cc, asn, ua | O A |
| RUL-04 | Sort | Priority, name, hits, last changed | sort | O A |
| RUL-05 | New rule | Opens the editor | new=1#rule-editor | A (O sees the page, cannot save) |
| RUL-06 | Edit / View | Opens the editor | edit=ID | A edit; O view |
| RUL-07 | Duplicate | Copies a rule | POST do=duplicate | A |
| RUL-08 | Switch on / off | Toggles it | POST do=toggle | A |
| RUL-09 | Delete | CONFIRM | POST do=delete | A |
| RUL-10 | Move up / down | Changes priority | POST do=move dir= | A |
| RUL-11 | Install starter set | Adds the 16 starter rules | POST do=starter | A |
| RUL-12 | Discard invalid file | CONFIRM; when rules.json cannot be read | POST do=discard_invalid | A |
| RUL-13 | Editor: name | Rule name | name | A |
| RUL-14 | Editor: User-Agent condition | Exact, contains, prefix, regex; include / exclude; many values | ua_type, ua_op, ua_values | A |
| RUL-15 | Editor: path condition | Include / exclude, values | path_op, path_values | A |
| RUL-16 | Editor: country condition | Include / exclude, values | country_op, country_values | A |
| RUL-17 | Editor: AS condition | Include / exclude, values | asn_op, asn_values | A |
| RUL-18 | Editor: add / remove condition | Shows only the used conditions | script | A |
| RUL-19 | Editor: action | Block, browser check, CAPTCHA (log only on old rules) | action | A |
| RUL-20 | Editor: mode | Test or active | mode | A |
| RUL-21 | Editor: more settings | Priority, expiry date, check difficulty, note, skip verified crawlers, enabled | priority, expires_date, pow_bits, note, skip_verified_bots, enabled | A |
| RUL-22 | This rule says | Plain sentence of the rule being edited | editor | O A |
| RUL-23 | Warnings with acknowledge | A broad rule needs "save anyway" | ack checkbox | A |
| RUL-24 | Changed elsewhere | Refuses to overwrite a newer version | base_updated_at | A |
| RUL-25 | Save | Validates and saves | POST do=save | A |
| RUL-26 | What this rule would catch | Requests 7 d and 24 h, addresses, normal browser names, top User-Agents | POST do=preview | A |
| RUL-27 | Impact preview | Requests, addresses, devices, with token, CAPTCHA share, top paths, danger warning, geo note | edit=ID&impact=1 | O A |
| RUL-28 | User-Agent token preview | Rule started from a User-Agent, with its preview | new=1&uaft=&uact=&uapv=1, qua= | O A |
| RUL-29 | Test a request | User-Agent, path, address, verified crawler: which rule wins | test=1&test_ua=&test_path=&test_ip=&test_verified= | O A |
| RUL-30 | Links between testers | To the IP list and GeoIP testers | #rules-test, #ipl-tester, #geo-tester | O A |
| RUL-31 | Invalid file notice | Says that the guard ignores the file | r=rules | O A |

### 9. IP lists

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| IPL-01 | Tabs | Lists, Editor, Entries, Auto-updated lists, Test a request, Compile | #ipl-lists, -editor, -entries, -feeds, -tester, -compile | O A |
| IPL-02 | Lists table | Name, Type, Mode, Status, Entries, Addresses, Hits 24h / 7d, Last hit, Actions | r=iplists | O A |
| IPL-03 | Lists filter | Name, type, mode, status | name, type, mode, status | O A |
| IPL-04 | Lists sort | 8 columns | sort | O A |
| IPL-05 | New block / allow list | Opens the editor | new=1&type= | A (O sees the page) |
| IPL-06 | Edit / View | Opens the editor | edit=ID | A edit; O view |
| IPL-07 | Switch on / off | Toggles the list | POST do=set enabled | A |
| IPL-08 | To active / to test mode | Changes the mode | POST do=set mode | A |
| IPL-09 | Export | Text file of the entries | export=ID | O A |
| IPL-10 | Delete | CONFIRM | POST do=delete | A |
| IPL-11 | Health notices | Waiting for compile, missing or corrupt file, dropped entries, invalid state | r=iplists | O A |
| IPL-12 | Editor: details | Name, type, mode, enabled, note | name, type, mode, enabled, note | A |
| IPL-13 | Editor: content | Add, replace or remove; paste or upload | edit_mode, text, file | A |
| IPL-14 | Editor: preview | Added, removed, unchanged; warning when all is removed; then confirm | POST do=preview | A |
| IPL-15 | Editor: save | Saves; asks to accept only the valid lines when some are refused | POST do=save | A |
| IPL-16 | Editor: force | Allows a risky entry; the list name must be typed | force, force_confirm | A |
| IPL-17 | Editor: changed elsewhere | Refuses a stale version | base_version | A |
| IPL-18 | Editor: refused lines | Table of lines and reasons; note for very large lists | editor | A |
| IPL-19 | Entries table | Line, Entry, Family, Expires, Actions; expired and dropped notes | list=ID | O A |
| IPL-20 | Entries filter | List, entry, family | list, entry, family | O A |
| IPL-21 | Add an entry | One entry to a list | POST do=entry_add | A |
| IPL-22 | Remove an entry | CONFIRM | POST do=entry_remove | A |
| IPL-23 | Managed-by-feed note | Says that a feed owns the list | entries, editor | O A |
| IPL-24 | Feeds table | Name, Destination, Schedule, Last run, Result, Actions | #ipl-feeds | O A |
| IPL-25 | New feed from a preset | Google, UptimeRobot, ArvanCloud, Cloudflare, and the crawler ranges of AI operators | new_feed=1&preset= | A (O sees the page) |
| IPL-26 | Feed editor | Name, URL, format, destination, mode, schedule, enabled, force, note | new_feed=1, edit_feed=ID; POST do=feed_save | A |
| IPL-27 | Feed: update now | Fetches it | POST do=feed_update | A |
| IPL-28 | Feed: delete | CONFIRM | POST do=feed_delete | A |
| IPL-29 | Feed: accept a held update | CONFIRM; when it would remove over half | POST do=feed_accept_hold | A |
| IPL-30 | Feed: discard a held update | Keeps the old entries | POST do=feed_discard_hold | A |
| IPL-31 | Feed: accept over the cap | CONFIRM | POST do=feed_accept_cap | A |
| IPL-32 | Feed: manual content | Paste or upload when the server cannot fetch | POST do=feed_manual | A |
| IPL-33 | Feed warnings | Held, over the cap, CDN, old | #ipl-feeds | O A |
| IPL-34 | Test an address | Result against the live files; table Name, Type, Status, Matching entry | test=1&ip= | O A |
| IPL-35 | Compiled files table | Type, Compiled, IPv4, IPv6, Lists, Actions | #ipl-compile | O A |
| IPL-36 | Roll back a compiled file | CONFIRM | POST do=rollback type= | A |
| IPL-37 | Compile now | Queues a compile | POST do=compile | A |
| IPL-38 | Dropped entries table | Name, Dropped, Skipped, Entry | #ipl-compile | O A |
| IPL-39 | Recent compile jobs | Last runs and results | #ipl-compile | O A |

### 10. Temporary decisions

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| DEC-01 | Add form | Address or device; 8 presets from 5 min to 30 d, or 1 to 43200 minutes | identity, ttl, ttl_minutes; new=ID fills it | A |
| DEC-02 | Four decisions | Block, Browser check, CAPTCHA, Allow | POST override=deny, challenge, captcha, allow | A |
| DEC-03 | How they work | Explanation in a disclosure | r=overrides | O A |
| DEC-04 | Allow-list and shared-address warnings | Before a decision that does nothing or hits many | result message | A |
| DEC-05 | Filter | Kind, identity | kind, identity | O A |
| DEC-06 | Decision list | Identity, kind, time left, look up; note when capped | r=overrides | O A |
| DEC-07 | Change time left | New duration | POST override=retime | A |
| DEC-08 | Remove | CONFIRM | POST override=clear | A |
| DEC-09 | Quick decision endpoint | Used by dashboard, log, live and visitor page; returns to that page | POST from=quick, quick, back | A |
| DEC-10 | Redis-down notice | Says that decisions cannot be read | r=overrides | O A |

### 11. GeoIP

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| GEO-01 | Tabs | Databases, Sources and upload, Test a request | #geo-db, #geo-sources, #geo-tester | O A |
| GEO-02 | Databases table | Database, Source file, Compiled, Age, IPv4, IPv6, Actions | r=geo | O A |
| GEO-03 | Roll back | CONFIRM; country or AS database | POST do=rollback kind= | A |
| GEO-04 | Database warnings | Missing, old, failed compile, ignored tags | r=geo | O A |
| GEO-05 | Upload a source | Size limit and folder check | POST do=upload | A |
| GEO-06 | Compile now | Queues a compile | POST do=compile | A |
| GEO-07 | Source files table | File, Size, Modified, Used for, Actions | #geo-sources | O A |
| GEO-08 | Delete a source | CONFIRM | POST do=delete | A |
| GEO-09 | Sources filter | Name, use (used, unused, new, error) | name, use | O A |
| GEO-10 | Recent compile jobs | Last runs | #geo-sources | O A |
| GEO-11 | Test a request | Address, User-Agent, path, verified: country, AS, winning rule, other matches | test=1&ip=&ua=&path=&verified= | O A |

### 12. Learning: models, What-if test, labels

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| LRN-01 | Unusual-behaviour model | Live and candidate: loads, features, trained, numbers | r=models | O A |
| LRN-02 | Bot model | Live and candidate, eligible or not | r=models | O A |
| LRN-03 | Promotion gates table | Gate, Measured, Needs, result (ok, fails, not enough data) | r=models | O A |
| LRN-04 | Evaluation table | Precision, Recall, confusion; full model and behaviour only; false-positive lines | r=models | O A |
| LRN-05 | Seven-day what-if of the candidate | Identities scored and flagged, decisions stricter, people hit | r=models | O A |
| LRN-06 | Label progress | Bar, sources, table Label and source, Identities, Sessions; per purchase route | #clf-labels (also on dashboard, labels) | O A |
| LRN-07 | Train either model | Queues training | POST job=train, train_clf | A |
| LRN-08 | Promote the unusual-behaviour model | Makes the candidate live | POST job=promote_ml | A |
| LRN-09 | Promote the bot model | Second step with the what-if summary; off while a gate fails | POST job=promote_clf confirm=1 | A |
| LRN-10 | Stale model warnings | Old model or missing files | r=models | O A |
| LRN-11 | What-if form | Block score, days (1, 3, 7, 14), 2 weights, CAPTCHA score, 3 signals | r=replay&run=1&... | O A |
| LRN-12 | What-if result table | Action, Current, Proposed, Change, CAPTCHA | r=replay&run=1 | O A |
| LRN-13 | What-if decision changes | Bars per change | r=replay&run=1 | O A |
| LRN-14 | What-if effect on labelled visitors | Bots, humans, control group; notes for no labels and capped scan | r=replay&run=1 | O A |
| LRN-15 | Apply these values | CONFIRM; writes the settings | POST r=replay action=apply | A |
| LRN-16 | Full what-if test | CONFIRM; queues the analyzer job | POST r=replay action=full | A |
| LRN-17 | Labels table | Visitor, Label, Added, Actions; sort; empty text | r=labels, sort=identity, label, when | O A |
| LRN-18 | Remove a label | CONFIRM | POST r=labels label=clear | A |

### 13. Settings (145 inputs in 15 sections)

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| SET-01 | Section menu | 4 groups; vertical menu, select on small screens; hash per section | #set-ID | O A |
| SET-02 | Protection: 9 inputs | enforce.block, enforce.challenge, enforce.ratelimit; challenge.pct, ignored_max, ignored_window, gate_post; captcha.score, score_mode | #set-enforce | O view, A |
| SET-03 | Rate limits: 10 inputs | limits.window, device, ip_ua, ip, bot, mint, device_hour, device_day, preview, bot_unverified | #set-limits | O view, A |
| SET-04 | Never-check list and honeypot: 5 inputs | exempt_paths, exempt_params, exempt_params_paths, honeypot_path, honeypot_ip_ttl | #set-paths | O view, A |
| SET-05 | Network and proxies: 2 inputs | cdn_ranges, cdn_ranges_feed | #set-network | O view, A |
| SET-06 | Bots and verification: 3 inputs | known_bots, preview_bots, bot_suffixes | #set-bots | O view, A |
| SET-07 | Staff bypass: 1 input | staff.ttl; key status and fingerprint | #set-staff | O view, A |
| SET-08 | Tokens and check behaviour: 5 inputs | challenge.pow_bits, bind_ip, observe_tokens; token_ttl, nonce_ttl | #set-tokens | O view, A |
| SET-09 | Check page text: 16 inputs | strings.*: 8 for the page (lang, dir, title, sub, noscript, failed, nocookie, retry), 8 for the CAPTCHA (cap_*) | #set-strings | O view, A |
| SET-10 | CAPTCHA: 25 inputs | captcha.*: 13 for image, limits and escalation; 12 weights w_* | #set-captcha | O view, A |
| SET-11 | Signals and weights: 6 inputs | signals.reputation, ml, clf; hard_block_score, ml_weight, clf_weight | #set-signals | O view, A |
| SET-12 | Control group and outcomes: 2 inputs | holdout_pct, capture_outcomes | #set-holdout | O view, A |
| SET-13 | Analyzer: 39 inputs | analyzer.*: windows and lifetimes, DNS canary, 13 training and gate limits, purchase_routes, report, paths, 10 job intervals | #set-analyzer | O view, A |
| SET-14 | Monitoring: 8 inputs | monitor.hide_panel, hide_server, server_ips, hide_allow, allow_lists, hide_exempt, hide_crawlers, logs_default | #set-monitor | O view, A |
| SET-15 | Log storage: 12 inputs | log_skip_* (4), log_redact_params, log_sample.exempt, write timeout, retention, size cap, free-space floor (3) | #set-logs | O view, A |
| SET-16 | GeoIP: 2 inputs | geo.log, geo.upload_max_mb | #set-geo | O view, A |
| SET-17 | Field parts | Label, key, help, range, source badge (panel or config file), deep link | #f-KEY | O A |
| SET-18 | Save | Only changed fields | POST action=save | A |
| SET-19 | Changed elsewhere | Refuses a field that somebody else changed since the page was opened | orig[], present[] | A |
| SET-20 | Refused values | Error summary, error at the field, count on the section | settings | A |
| SET-21 | Set in the panel | List of overridden keys, each with Reset | POST action=reset key= | A resets; O sees |
| SET-22 | Rotate staff secret | CONFIRM; ends all staff cookies | POST action=staff_rotate | A |
| SET-23 | Default-secret notice | Protection switches cannot be turned on until the secret is set | #set-enforce | O A |
| SET-24 | Log size projection | Expected size with these values | #set-logs | O A |
| SET-25 | CAPTCHA preview | Image with the chosen level, length, charset, warp, noise, overlap; Update preview | r=captcha_preview (PNG, or 204) | O A |
| SET-26 | CAPTCHA library state | Says when PHP GD is missing | #set-captcha | O A |
| SET-27 | File-only settings | List of keys that only the config file can set, without secret values | settings, bottom | O A |
| SET-28 | Link to the config file | Opens the raw editor | config_file | A |

### 14. Config file

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| CFG-01 | JSON editor | Highlighting, live syntax check, Tab key | r=config_file | A |
| CFG-02 | Validate and save | CONFIRM; refuses a file changed meanwhile | POST action=save_file, base_hash | A |
| CFG-03 | Error list | Jumps to the line | config_file | A |
| CFG-04 | Discard | Back to the saved file | link | A |
| CFG-05 | Allowed keys table | Key, Allowed range | config_file | A |
| CFG-06 | Backups | Newest 20; opens one in the editor | backup=NAME | A |

### 15. System: health, updates, history, export

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| SYS-01 | Job health table | Job, State, Last success, Last failure, Next expected, Last error | r=jobs | O A |
| SYS-02 | Job detail | Times, runs, failures, duration, exit code, notes, result, clock skew | job=NAME#job-detail | O A |
| SYS-03 | Job detail: error output | Captured output of failed runs, secrets removed | job=NAME | O A |
| SYS-04 | Job detail: recent runs table | When, State, exit, Duration, Last error | job=NAME | O A |
| SYS-05 | Mark as seen | Clears a failure from the alerts | POST seen=NAME | A |
| SYS-06 | Search index card | Mode, rows, size, days, newest, last run, lag, bad lines, limits, CLI command, notices | #jobs-logindex | O A |
| SYS-07 | Index: build, cancel | Builds all retained days; stops it; progress | POST logindex=backfill, cancel | A |
| SYS-08 | Index: on / off | Turns the index on or off | POST logindex=on, off | A |
| SYS-09 | Index: rebuild | CONFIRM | POST logindex=rebuild | A |
| SYS-10 | Crontab check | Table Job, State, Schedule, Message; PHP and Python used; lines to add | #cron-check | O A |
| SYS-11 | Crontab: check again | Runs it now | POST cron_refresh=1 | A |
| SYS-12 | Web server PHP | OPcache, GD, Zip, zlib and warnings | #web-php | O A |
| SYS-13 | File permissions | Findings, commands to fix them, incomplete-scan note | #perms | O A |
| SYS-14 | Permissions: scan again | Runs it now | POST perm_refresh=1 | A |
| SYS-15 | Job queue | Length, oldest, stuck warning, Redis notice | r=jobs | O A |
| SYS-16 | Start a task now | Crawler check, nightly learning, dashboard refresh, GeoIP compile | POST job=verify, nightly, snapshot, geo_compile | A |
| SYS-17 | Recent tasks | Status, type, id, time, requested by, duration, output | r=jobs | O A |
| SYS-18 | Update: installed block | Version, ZIP reader, writable, disk, OPcache, git note | r=update | A |
| SYS-19 | Update: upload a ZIP | Checks the file; shows the upload limits | POST do=upload | A |
| SYS-20 | Update: review | Added, changed, removed, protected files; changelog; warnings | plan=ID | A |
| SYS-21 | Update: apply | Needs the password, and a tick for downgrade, same version or git | POST do=apply | A |
| SYS-22 | Update: discard | Drops the plan | POST do=discard | A |
| SYS-23 | Update: result | Success, rolled back or rollback failed; recovery link once; cron lines | res=, ts= | A |
| SYS-24 | Update: health check now | Runs the waiting check | POST do=verify | A |
| SYS-25 | Update: install Python packages | Queues it | POST do=pip | A |
| SYS-26 | Update: roll back | CONFIRM; shell command shown as well | POST do=rollback | A |
| SYS-27 | Update: history table | When, Version, Status, By, Actions | r=update | A |
| SYS-28 | Change history | Event, actor, IP, time, key, old and new value; append-only | r=audit | O A |
| SYS-29 | Change history filter | Event, actor, text, from, to; notice for a bad date | event, actor, q, from, to | O A |
| SYS-30 | Change history paging | Older, Newest; capped notice | before= | O A |
| SYS-31 | Export window | 24 h or 7 d | POST r=export window= | A |
| SYS-32 | Export masking | Masks addresses and device ids (on by default) | mask | A |
| SYS-33 | Export download | One JSON with settings and reports, no secrets; audited | POST r=export, bot-guard-export-*.json | A |
| SYS-34 | Export description | Lists what the file holds | r=export | A |

### 16. People: users and own account

| ID | Item | What it does | Where now | Roles |
|---|---|---|---|---|
| USR-01 | Users table | Username (you), Role, Enabled, Created (by), Last sign-in (IP), Actions | r=users | A |
| USR-02 | Users sort | 5 columns | sort | A |
| USR-03 | Users filter | Role, enabled, text; drawn only above 10 accounts or when set | role, enabled, q | A |
| USR-04 | Create a user | Username, role, password; keeps the input when refused | POST do=create | A |
| USR-05 | Change role | Demo, operator, admin | POST do=role | A |
| USR-06 | Enable / disable | Not for the own account | POST do=enable, disable | A |
| USR-07 | Reset a password | New password for a user | POST do=reset | A |
| USR-08 | Delete a user | CONFIRM; not for the own account | POST do=delete | A |
| USR-09 | Lockouts table | Names and addresses at the limit; panel-wide counter | r=users | A |
| USR-10 | Clear a lockout | By user, address or all | POST do=unlock | A |
| USR-11 | Read-only file notice | When users.json cannot be written | r=users | A |
| USR-12 | Account facts | Username, role, last sign-in | r=account | D O A |
| USR-13 | Change own password | Current, new, repeat; ends the other sessions | POST r=account do=password | D O A |

### 17. Settings inputs: how they were counted

145 inputs. The section list in panel/views/settings.php and the fields drawn on the running page (admin and operator) agree. By control: 84 number, 21 checkbox, 17 textarea, 17 text, 6 select.

| Menu group | Sections (inputs) | Total |
|---|---|---|
| Protection | enforce 9, limits 10, paths 5, network 2, bots 3, staff 1 | 30 |
| Checks | tokens 5, strings 16, captcha 25 | 46 |
| Scoring and learning | signals 6, holdout 2, analyzer 39 | 47 |
| Monitoring and storage | monitor 8, logs 12, geo 2 | 22 |

### 18. Unsure

1. **States not seen on the running copy, taken from the code only:** Redis down, invalid rules file, held or over-cap feed, bot-model promotion, update review and result, day view chosen automatically, stuck queue, lockout table with rows, recover.php. Their rows are right as far as the code says; the exact look was not checked. No POST action was sent.
2. **Operator pages with no use:** an operator can open `rules&new=1`, `iplists&new=1` and `iplists&new_feed=1` by URL and gets a form that cannot be sent. Decide whether the redesign keeps that.
3. **`log` rule action:** offered only on a rule that already has it. The redesign must still show such a rule.
4. **Old links:** `cursor=` in the day view is an older parameter form that still works; bookmarks may use it.
5. **Saved filter delete** has no confirmation, unlike the other deletes. It is listed as it is.
6. **Alerts** are grouped here (7 rows for about 45 alert types). The redesign must draw every type in panel/health.php, not only the ones listed by name.
7. **Not listed one by one:** each help tip, each validation message, and each field of the export file.

## Appendix B: Test split in detail

Read from source on `redesign/panel-v2` (panel 2026.12.20). No suite was run.

**How to read the counts.** One check = one check statement in the source. A statement in a loop counts once, so a run prints many more PASS lines. `panel-selftest.php` was counted with the PHP tokenizer and classed by a selector scan plus a reading of the names of the 549 statements that touch markup, CSS or assets, not of every condition. Borderline LAYOUT / MIXED cases could move by a few.

**Classes**

- **LAYOUT**: only the current design is asserted (shell, menu groups, Metis files, card grid, order, button colour).
- **MIXED**: a real behaviour, found through a class name, exact tag string, section id or file name of the current design.
- **BEHAVIOUR**: independent of the design. Stable hooks (`name=`, `value=`, `role`, `aria-*`, `data-*`, `#msg-*`) count as behaviour: the new views must **keep the hook**, or the check needs a one-line port.

Last column: **Keep** as is; **Port** the selector, same check; **Delete** with the design; **Rewrite** for the new design.

### Summary

| File | Checks | Layout | Mixed | Behaviour |
|---|---:|---:|---:|---:|
| scripts/panel-metis-test.js | 27 | 4 | 16 | 7 |
| scripts/panel-layout-test.js | 130 | 27 | 62 | 41 |
| scripts/panel-ux-test.js | 140 | 11 | 81 | 48 |
| scripts/panel-sweep-test.js | 4 | 0 | 1 | 3 |
| scripts/panel-logsearch-test.js | 60 | 0 | 9 | 51 |
| scripts/panel-export-test.js | 17 | 0 | 2 | 15 |
| scripts/panel-smoke.sh | 119 | 4 | 15 | 100 |
| scripts/panel-selftest.php (whole file) | 1,735 | 46 | 176 | 1,513 |
| **The eight named files** | **2,232** | **92** | **362** | **1,778** |
| Other suites that read the panel (last section) | 255 | 1 | 15 | 239 |
| **Total** | **2,487** | **93** | **377** | **2,017** |

What this means:

1. Section 1 item 1 of the brief is **confirmed**. The three named places exist: `panel-metis-test.js:144`, `panel-selftest.php:6882-6917`, `panel-ux-test.js:24` ("fixed from now on").
2. The lock is **small but sits on every page**. Only 93 checks (4 %) assert pure looks, but `panel-metis-test.js:144` runs for 25 pages x 2 widths x 2 themes, so a new shell fails at once.
3. The real work is the 377 mixed checks. Give the new views stable `data-*` hooks first.
4. 157 self-test statements read the **source text** of `panel/views/`, `panel/assets/`, `ui.php` or `index.php` rather than a rendered page (20 layout, 35 mixed, 102 behaviour, by scan). Prefer a rendered check when porting.
5. Two checks cannot fail today: `panel-layout-test.js:396` and `:562`.

### Hard constraints that stop a new shell today

| # | Constraint | Where |
|---|---|---|
| 1 | Every page needs `body.admin-layout.gp-signed-in`, a fixed `header.admin-header`, `aside.admin-sidebar#gp-sidebar` beside the content from 992 px and off-canvas below, `main.admin-main#main`, a menu button | panel-metis-test.js:82-91, 144-146, 340 |
| 2 | The 404 and 403 pages must be `.error-layout` / `main.error-body`, without sidebar | panel-metis-test.js:141, 348; panel-layout-test.js:732; panel-ux-test.js:481; panel-selftest.php:7243 |
| 3 | Exact sidebar markup (tags, classes, nesting, one active class) | panel-selftest.php:6882-6884 |
| 4 | Seven groups, 20 entries, fixed order, a unique icon each, Config file indented | panel-selftest.php:6887-6893; panel-ux-test.js:25-28, 87, 103; export-selftest.php:359; panel-export-test.js:79 |
| 5 | Header: `button.hamburger-menu`, exact breadcrumb HTML, `details.gp-theme`, `details.gp-usermenu` | panel-selftest.php:6901, 6917 |
| 6 | A phone bottom bar is **forbidden** (any `gp-bottom`, `data-bar-item`) | panel-metis-test.js:89, 146; panel-layout-test.js:173; panel-ux-test.js:76, 102; panel-selftest.php:4192, 6901 |
| 7 | Phone cards instead of tables are **forbidden** (`.gp-table-cards`, `attr(data-label)`) | panel-selftest.php:7612, 7623; panel-ux-test.js:834 |
| 8 | Exactly two stylesheets, Metis first, then `app.css`; the loaded set must be `app.css, flags.css, metis/metis.css` | panel-metis-test.js:127, 148, 371; panel-smoke.sh:39-46, 62; panel-selftest.php:6034 |
| 9 | `assets/metis/` must exist with exactly three css / woff2 files; the login page must name four font URLs | panel-selftest.php:6014, 6029, 6034; panel-smoke.sh:38 |
| 10 | Fonts must be Vazirmatn, then Inter, and the icon font | panel-metis-test.js:148; panel-selftest.php:6959 |
| 11 | Dark mode is `data-bs-theme`; the light and dark blocks must hold the same `--gp-*` token names; exact colour, radius and spacing values are asserted | panel-selftest.php:1491, 6952, 6953 |
| 12 | A **`.js` file is not served**; both `.htaccess` files allow `css` and `woff2` only, and the test compares the rewrite rules character by character | panel/.htaccess:31, 67; panel/assets/.htaccess:16-17, 30; panel-selftest.php:6048, 6051 |
| 13 | The updater refuses other extensions (no `.html`, `.svg`; `.js` is allowed) | panel/update.php:36; panel-selftest.php:6326; update-prev-e2e.sh:97-99 |
| 14 | Every page must call `gp_page_header()`; no view may write its own `<h1>` | panel-selftest.php:7659, 7665 |
| 15 | Exact output of `gp_button`, `gp_empty_state`, `gp_page_header`; the filter bar must be a card with header, sheet, "More filters" and footer chips | panel-selftest.php:7195, 7204, 7211, 7220, 7378 |
| 16 | Dashboard order (summary, four cards, chart, two columns, collapsed Details), 12-column grid, six tiles | panel-selftest.php:4090, 4093, 6987, 7002; panel-layout-test.js:110-119; panel-ux-test.js:199, 200 |
| 17 | The rule editor must sit beside the list on a desktop, below it on a phone | panel-layout-test.js:258 |
| 18 | Settings must have a vertical list of at least 10 tabs in four headed groups; IP lists six tabs, GeoIP three | panel-layout-test.js:219-237, 266, 268; panel-selftest.php:7255; panel-smoke.sh:222 |
| 19 | The content shell must be at least 1,500 px wide on a 1,600 px screen | panel-layout-test.js:100; panel-selftest.php:2564 |
| 20 | Wording is locked: a list of agreed labels, and a list of forbidden old words | panel-selftest.php:6857, 6865 |
| 21 | View files are loaded or read **by file name** (26 distinct paths, `layout.php` 35 times), so renaming or merging a view file breaks unrelated checks | scripts/*.php, `panel/views/<name>.php` |
| 22 | These hooks prove "signed in" and "updated" in other suites: `data-chip="mode"` on the dashboard, `assets/app.css?v=`, `<code class="gp-mono">` around the recovery token, `gp-login-msg` | panel-smoke.sh:89; data-migration-e2e.sh:33, 54, 71; update-prev-e2e.sh:108; update-e2e.sh:96, 103; update-web-e2e.sh:45, 90, 107; exposure-check.sh:154 |

`CLAUDE.md:31-35` and `:42` make these suites required and forbid skipping a test.

**Keep in any design:** the CSP (`panel/index.php:80`), `<html lang="en" dir="ltr"`, the skip link to `#main`, 40 px phone targets, AA contrast, the `#msg-<section>` redirect target.

### panel-metis-test.js (27)

| Lines | What it checks | Class | In the redesign |
|---|---|---|---|
| 127 | Sign-in page: 200, theme, no overflow, stylesheets | Mixed 1 | Port |
| 130, 152 | No outside resource, no CSP violation, per page | Behaviour 2 | Keep |
| 141 | 404 answers 404, right theme, no overflow | Mixed 1 | Port |
| 144 | Every page in the Metis shell | Layout 1 | Rewrite for the new shell. **Keep** its 200, theme and overflow parts as a separate check |
| 148 | Stylesheets versioned; fonts really load; Vazirmatn for Arabic script only | Mixed 1 | Port file and font names |
| 184 | Model tables readable, in a named scroll region | Mixed 1 | Port |
| 188 | Exactly four metric columns, lines under the table | Layout 1 | Rewrite: the values and names must be on the page |
| 205, 224, 229, 248, 258 | IP list row menu: its forms, on screen and not covered, outside click, keyboard, Delete asks first | Mixed 5 | Port to whatever replaces the menu |
| 269 | Phone: button opens the menu, Escape closes it | Mixed 1 | Port |
| 271-273 | Only own origin, no failed request, no console error | Behaviour 3 | Keep |
| 290, 312 | Auto follows the system; Dark is stored; Auto clears it | Mixed 2 | Port |
| 302 | Sidebar folds to icons, remembered | Layout 1 | Delete with the design (or rewrite if the new shell folds) |
| 323 | Persian path decoded, isolated, as text | Mixed 1 | Port |
| 340, 348, 353 | Read-only roles: banner, 403 page, disabled entries | Mixed 3 | Port |
| 355 | Roles: nothing outside, no error | Behaviour 1 | Keep |
| 368 | Each stylesheet: `url()` local, no `@import` | Behaviour 1 | Keep |
| 371 | Exact set of stylesheet names | Layout 1 | Rewrite with the new names |

### panel-layout-test.js (130)

| Lines | What it checks | Class | In the redesign |
|---|---|---|---|
| 71-76 | Failed sign-in: message placed in the card, no overflow, name kept, password empty, focus | Layout 1 (75), Mixed 2, Behaviour 2 | Delete 75; port 71, 74; keep 72, 76 |
| 98-100 | 200, no sideways scroll on every page; wide shell | Behaviour 2, Layout 1 (100) | Keep; delete 100 |
| 110-119, 135-137 | Tile count, tiles per row, equal heights, 7:5 columns, sparklines aligned | Layout 10 | Delete |
| 155-158, 164 | Readiness table: header words, no wrap, no clipping | Layout 2 (155, 158), Mixed 3 | Rewrite 155; delete 158; port the clipping checks |
| 173 | No bottom bar; sidebar off screen; button at least 40 px | Layout 1 | Rewrite: the phone menu is reachable, target 40 px |
| 185, 188 | Row borders align; quiet rows collapsed | Layout 2 | Delete |
| 190, 192 | First critical alert visible; alerts open on a wide screen | Mixed 2 | Port |
| 204, 214 | Tab contrast 4.5:1; no console error or outside request | Mixed 1, Behaviour 1 | Port; keep |
| 219-228, 237 | Settings: at least 10 tabs, four groups, vertical list, select on a phone | Layout 5 | Rewrite: every section is reachable |
| 230-250 | Settings: hash, arrows, End, reload; a refused save opens the section with the error | Mixed 7 | Port |
| 254, 264, 270 | Rule editor fields; error shown at its condition; editor opens from the hash | Mixed 3 | Port |
| 258, 266, 268 | Editor beside the list; number of tabs | Layout 3 | Delete |
| 280-292, 306 | Help bubble: tap, Escape, outside tap, on screen, `aria-describedby` | Mixed 6 | Port |
| 299, 324 | File column width; "not compiled yet" note | Mixed 2 | Port |
| 315 | Operator and value box equally high | Layout 1 | Delete |
| 320, 323 | 40 MiB file refused in the browser; small file accepted | Behaviour 2 | Keep |
| 327-338 | Temporary decisions form; quick actions on a log row and their return | Behaviour 2, Mixed 3 | Keep; port 333, 336, 338 |
| 371-396 | Live: first load, reasons, new row, markup as text, half lines, hover pause | Mixed 9 | Port selector. **396 is `check(..., true)`: write a real check** |
| 402-410, 419, 423, 450 | Live: hidden tab, resume, Paused, drawer fits, Escape, CSV | Behaviour 6 | Keep |
| 414-421, 431-442, 462 | Live: details, quick actions, watch, filter from a top entry, Blocked only, fixed window | Mixed 7 | Port |
| 470-477 | Filter chips, removal, submit | Mixed 2, Behaviour 1 | Port; keep 477 |
| 486-518 | Multi-select, with and without JavaScript | Behaviour 11 | Keep |
| 534, 542 | Message in context: drawn, in view, focused, right hash | Behaviour 2 | Keep |
| 560, 562 | Refused settings save: one focused summary with links | Mixed 2 | Port selector. **562 tests `count() >= 0`: write a real check** |
| 604, 608, 646, 653 | Decision controls do not overlap; colours and contrast | Mixed 4 | Port; keep overlap and contrast, free the colours |
| 613 | Type filter is one select | Behaviour 1 | Keep |
| 664-670 | Pause protection: ask, cancel, confirm | Mixed 3 | Port |
| 677, 680 | Feed preset fills the form; fields have help | Mixed 2 | Port |
| 689-694 | Private feed target refused; no overflow; delete | Behaviour 3 | Keep |
| 720, 721, 735-739, 749, 750, 756 | Roles: 200 / 403, overflow, poll, no write actions, demo leaks nothing | Behaviour 8 | Keep |
| 726 | Role banner comes after the page title | Layout 1 | Rewrite: the banner is shown |
| 732, 742, 743, 752 | Unknown page per role; operator log details; demo numbers | Mixed 4 | Port |

### panel-ux-test.js (140)

| Lines | What it checks | Class | In the redesign |
|---|---|---|---|
| 76, 87, 102, 103 | Sidebar off screen or beside the content, seven groups, fixed order | Layout 4 | Rewrite: every allowed route is reachable from the menu |
| 86, 88, 92, 96, 99, 104 | Phone menu: dialog, 40 px targets, Escape and focus, current page marked, Never-check list | Mixed 6 | Port |
| 132-134 | No overflow; 40 px targets; nothing clipped | Behaviour 1, Mixed 2 | Keep; port |
| 148-159 | Flags: local image, code as text, one stylesheet | Mixed 3, Behaviour 3 | Port; keep |
| 166-181 | Monitoring exclusions: count, "show", dashboard note, Identify hint | Mixed 2, Behaviour 3 | Port; keep |
| 196, 201, 206, 210 | Critical alert first and marked; chart fits, tooltip, link to that hour | Mixed 4 | Port |
| 199, 200 | Dashboard order; four equal cards | Layout 2 | Delete |
| 213 | Summary jumps to the alerts | Behaviour 1 | Keep |
| 222-244 | Pager: Older, Newer, First, size, time jump, compressed day | Mixed 7, Behaviour 1 | Port row selector; keep |
| 250-283 | Labels, audit entry, User-Agent rule: preview and refusals | Behaviour 8, Mixed 2 (280, 283) | Keep; port |
| 291-313 | List editor: modes, preview, add / remove entry; overflow in both themes | Behaviour 7 | Keep |
| 332-395 | Settings: concurrent edits, conflict, bad line, 64-entry limit | Mixed 7, Behaviour 3 | Port the Save button and field selectors; keep |
| 402, 422-431 | Refused list keeps its text; CSV and Share link equal the page | Behaviour 3, Mixed 1 | Keep; port |
| 453, 461 | Focus never hidden behind fixed bars; skip link | Mixed 2 | Port |
| 469, 475, 481 | Current menu entry; link to a field in a closed section; 404 | Mixed 3 | Port |
| 486, 502-589 | Placeholder secret, field source and Reset, submit lock, kept values, unsaved-change warning, error summary | Behaviour 6, Mixed 5 | Keep; port |
| 609-648 | List round trip, removal, empty list; operator is read-only | Behaviour 3, Mixed 2 | Keep; port |
| 667, 677-687 | Phone filters: dialog, Escape, Apply | Mixed 3, Behaviour 1 | Port; keep |
| 689 | Desktop filter bar: quick fields visible, More closed | Layout 1 | Rewrite: first log row starts higher than the baseline |
| 696-728 | Chips, remove one, country search, rule filter, Live chips | Mixed 5 | Port |
| 741-773 | Session end stops polling; saved filters and their audit lines | Behaviour 1, Mixed 3 | Keep; port |
| 786-842 | Log details on demand, 404 fragment, Live details focus, sort, table scroll, lazy chart | Mixed 8, Behaviour 3 | Port; keep. 834 also forbids phone cards: drop that part only |
| 860-901 | Page names its object, named buttons, user actions, day filters | Mixed 7, Behaviour 2 | Port (a breadcrumb may become another "where am I"); keep |
| 939, 941, 960, 1034 | Slim bar, top list below, grid lines, uppercase headers | Layout 4 | Delete with the design; keep "no sideways scroll" from 939 |
| 942-1031 (rest) | Persian and bidi text, `_route_`, full value on press, raw values, filters and view settings by keyboard, Clear screen | Mixed 9, Behaviour 1 | Port; keep |
| 1038 | No console error | Behaviour 1 | Keep |

### panel-sweep-test.js (4), panel-logsearch-test.js (60), panel-export-test.js (17)

| File: lines | What it checks | Class | In the redesign |
|---|---|---|---|
| sweep: 102, 103, 105 | Overflow, squeezed columns, labels, at 768 / 1024 / 1280 px | Behaviour 3 | Keep |
| sweep: 104 | Controls inside their box | Mixed 1 | Port `a.gp-btn` (line 61); otherwise new link buttons go unchecked **without any failure** |
| logsearch: 59-113 | No index: day view and notice; 401 / 403 / 503; index card; roles; coverage | Behaviour 17, Mixed 2 (59, 101) | Keep; port |
| logsearch: 120-209 | Search without reload, abort, Retry, wildcards, Load more, exact totals | Behaviour 15, Mixed 4 (125, 136, 149, 205) | Keep; port |
| logsearch: 216-286 | Details, raw line, links in, CSV, no JavaScript, index on / off, 390 px | Behaviour 14, Mixed 1 (245) | Keep; port |
| logsearch: 307-332 | "Index up to" time; PHP without SQLite | Behaviour 5, Mixed 2 (307, 327) | Keep; port |
| export: 67, 77 | 200; defaults of the form | Behaviour 2 | Keep |
| export: 79 | In the System group after Change history, marked current | Mixed 1 | Port: in the menu and marked current; drop the position |
| export: 82-106 | File name, keys, masking, windows, CSRF, audit; button usable again | Behaviour 7, Mixed 1 (90) | Keep; port |
| export: 112-152 | Operator 403; overflow; console | Behaviour 6 | Keep |

### panel-smoke.sh (119)

| Lines | What it checks | Class | In the redesign |
|---|---|---|---|
| 26, 34, 41 | Login page renders, never cached, no unversioned asset | Behaviour 3 | Keep |
| 36, 38, 44, 52, 58, 61 | `app.css` and fonts versioned, served, cached | Mixed 6 | Port file names and the font count |
| 40, 46, 62, 64 | The Metis stylesheet and licence | Layout 4 | Delete if `assets/metis/` goes; else keep |
| 69-91 | Sign-in, login CSRF, cookies | Behaviour 9 | Keep as is (hook `data-chip="mode"`, line 89) |
| 95-118 | Settings save; temporary decisions; no off-site redirect | Behaviour 6, Mixed 1 (116) | Keep; port the badge class |
| 131-156 | Rule create, test, preview, toggle, delete, CSRF | Behaviour 9, Mixed 1 (150) | Keep; port `>Enable<` |
| 160-187 | CAPTCHA settings and preview; dashboard alerts; jobs; unknown job | Behaviour 11, Mixed 2 (179, 180) | Keep; port |
| 191-218 | GeoIP upload, tester, delete; country rule | Behaviour 7, Mixed 2 (198, 206) | Keep; port the exact `<td>` |
| 222-250 | IP list create, confirm, test, export, delete | Behaviour 9, Mixed 2 (222 six tabs, 244) | Keep; port |
| 258-285 | English, left-to-right, Latin digits; config editor; pause / resume | Behaviour 8 | Keep |
| 294-363 | Users and roles | Behaviour 37 | Keep |
| 371, 379 | Runs the browser layout test; sign-out | Mixed 1, Behaviour 1 | Follows panel-layout-test.js; keep |

### panel-selftest.php (1,735)

Line numbers are the first line of the statement. Checks not named are behaviour: keep as is.

| Lines | Section | Total | Layout | Mixed | In the redesign |
|---|---|---:|---|---|---|
| 97-723 | Overlay, audit file, session, CSRF, flash cookie, login limit | 103 | - | - | Keep |
| 736-930 | Stored XSS, log details | 36 | 858 | 871, 873, 875, 883, 886, 889 | Delete 858; port; **the 29 others are the XSS net: keep, and render the new views in it** |
| 937-1463 | Redis secrets, exposure, no shell, settings and file editor | 93 | - | 1451 | Keep; port |
| 1490-1557 | Theme tokens and contrast | 8 | 1491 | 1518, 1547, 1551 | Rewrite 1491 for the new tokens; port contrast to the new colour pairs |
| 1561-2189 | Allowlist, robots, data pipeline, rules, GeoIP | 183 | - | 2189 | Keep; port |
| 2213-2458 | Filters, chips, multi-select, tabs, tooltips | 69 | - | 2256, 2361, 2365, 2368, 2384, 2436, 2451, 2454, 2458 | Port |
| 2490-2579 | Messages in context, tips, outside resources | 21 | 2564, 2567 | 2500, 2504, 2516, 2519, 2573 | Delete the two; port. 2573 becomes "every wide table scrolls in its own box" |
| 2604-3010 | Jobs, crontab, alerts, model labels | 106 | - | 2906, 2962, 2995, 3004 | Keep; port |
| 3045-3961 | IP lists and feeds | 211 | - | 3480, 3552, 3559, 3563, 3574, 3578, 3580, 3587, 3601 | Keep; port. 3559 and 3563 assert the exact row menu |
| 3981-4060 | Image CAPTCHA | 19 | - | 4021 | Keep; port |
| 4064-4145 | Dashboard v2 | 28 | 4072, 4090, 4093 | 4068, 4102, 4107, 4110, 4111, 4113, 4123, 4135 | Delete the grid checks; port the numbers, links and empty states to where the data goes |
| 4154-4288 | Dashboard review and polish | 41 | 4192, 4224 | 4170, 4179, 4188, 4204, 4210, 4218, 4221, 4222, 4274 | Delete two; port |
| 4295-4353 | Strings, login page | 19 | - | 4307, 4332, 4333 | Port (4307: drop the Bootstrap attribute, keep `lang` and `dir`) |
| 4491-5128 | Updater, permissions, health check | 134 | - | 4844, 4852 | Keep; port |
| 5143-5579 | Roles, demo leakage, lockout | 105 | - | 5316, 5320, 5328, 5331, 5419, 5423 | Keep; port. 5320-5331: which entries each role sees |
| 5618-5805 | Reason codes, GeoIP upload, temporary blocks | 69 | - | 5637, 5641, 5643, 5644, 5654, 5688, 5694, 5695, 5714 | Port |
| 5822-5989 | Live requests | 48 | - | 5987 | Keep. 5978 bans `innerHTML` in the Live script: apply it to **all** new script |
| 5998-6062 | Asset URLs and cache headers | 18 | - | 5998, 5999, 6014, 6025, 6027, 6029, 6034, 6051 | Port to the new file list, and to one `.js` file if it is added |
| 6071-6529 | Audit fixes, exclusions, flags, labels, User-Agent rules | 75 | 6119 | 6309, 6315, 6419, 6425, 6491 | Delete 6119; port |
| 6559-6840 | Model gates | 50 | - | 6593, 6613, 6718, 6723, 6726, 6735 | Keep; port |
| 6857-6962 | Words, menu, tokens, labels page | 22 | 6882, 6887, 6892, 6893, 6917, 6944, 6952, 6953 | 6867, 6894, 6901, 6908, 6911, 6915, 6934, 6959 | **Rewrite the menu block**: each role sees exactly its allowed routes, every route is in the menu or linked, the current page is marked, sign-out posts the token |
| 6972-7329 | Dashboard and Rules redesign, helpers, forms | 73 | 6987, 7002, 7195, 7204, 7211, 7220, 7238 | 6990, 6999, 7008, 7010, 7045, 7105, 7137, 7168, 7188, 7201, 7207, 7235, 7243, 7251, 7255, 7311, 7315 | Rewrite with the new helpers. Keep from 7002 "Critical alert first", from 7195 and 7211 the escaping, from 7238 the demo banner |
| 7338-7509 | Filter bar, saved filters | 38 | 7378 | 7351, 7370, 7387, 7405, 7480 | Rewrite 7378; port |
| 7525-7651 | Tables, details on demand, sort | 29 | 7623 | 7552, 7555, 7561, 7567, 7612, 7616, 7620, 7628, 7644, 7647 | Rewrite 7623 (keep right-aligned numbers and no faded code); port |
| 7659-7919 | Every page on the shell | 44 | 7659, 7665, 7681, 7690, 7691, 7723, 7784 | 7671, 7673, 7676, 7685, 7706, 7716, 7733, 7736, 7746, 7752, 7758, 7764, 7778, 7782, 7788, 7819, 7822, 7824 | Replace 7659 / 7665 with "each rendered page has exactly one `h1`"; delete button-kind checks; port the accessibility ones |
| 7928-8045 | Analyzer directory, Live controls, readable paths | 20 | 8027, 8030, 8043 | 7983, 7989, 8000, 8003, 8015 | Delete the three; port |
| 8090-8364 | Ignored check, network split, staff bypass, score CAPTCHA | 57 | 8216 | 8139, 8142, 8144, 8146, 8191, 8206, 8208, 8211, 8354, 8363 | Delete 8216; port the numbers |
| 8369-8417 | Decision row, button colours | 9 | 8369, 8381, 8396, 8405, 8409, 8414 | 8373, 8400 | Delete the six; port (Remove keeps its confirmation) |
| 8424-8501 | Row menu, model tables | 7 | 8442, 8492 | 8424, 8430, 8438, 8469, 8482 | Delete the CSS checks; port the form, CSRF, confirm and keyboard parts |

### Other suites that read the panel

| File | Checks | What touches the design | Class | In the redesign |
|---|---:|---|---|---|
| scripts/update-e2e.sh | 29 | 97, 101, 112, 114, 116 through the token markup (96); 104 through `app.css?v=` | Mixed 6, Behaviour 23 | Keep the markup or port 96, 103 |
| scripts/update-web-e2e.sh | 27 | 89 through `app.css?v=`; 91, 108, 110, 111 through the token | Mixed 5, Behaviour 22 | Same, lines 45, 90, 107 |
| scripts/update-prev-e2e.sh | 11 | 108 `data-chip="mode"`; the **old** release judges the new ZIP's file types | Behaviour 11 | Keep the hook |
| scripts/data-migration-e2e.sh | 17 | 71 `gp-login-msg`; 33, 54 `data-chip="mode"` | Mixed 1, Behaviour 16 | Port 71 |
| scripts/export-selftest.php | 49 | 359 menu position in the source; 365 exact form markup | Layout 1, Mixed 1, Behaviour 47 | Rewrite 359 as "in the menu"; port 365 |
| scripts/logindex-selftest.php | 70 | 402, 408 row classes in the search answer | Mixed 2, Behaviour 68 | Port |
| scripts/logpage-selftest.php | 43 | 172, 191 source text of `logs.php`, `identity.php` | Behaviour 43 | Keep the hooks |
| scripts/exposure-check-selftest.sh | 6 | None | Behaviour 6 | Keep; add `.js` if one is served |
| panel-layout-test.sh:222; panel-logsearch-test.sh (PHP log, file mode) | 3 | No PHP warning on any page; index file 0600 | Behaviour 3 | Keep |

Not counted: `scripts/exposure-check.sh:154` (site probe, needs `assets/app.css`); `.github/ci/webserver-test.sh:236` (smoke test on real web servers, SKIPPED here). The Redis, guard, rules, pipeline and analyzer suites do not read panel markup.
