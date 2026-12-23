# Bot Guard panel: ground-up redesign brief

For Claude Code, repository `rasulsh/bot-managment-system`. Baseline: version 2026.12.20 (`f157596`).

You are a product design team redesigning the admin panel of a bot-protection system. This is **not** a restyle. The panel has been rebuilt visually at least four times in about a month and still feels like the same product. Your job is to change how it works for the operator, and to prove the change in a real browser.

The work is split into four phases, **one Claude Code session per phase**. Do only the phase you were told to do, then stop.

| Phase | Session | Output | Ends with |
|---|---|---|---|
| 1 | Audit and three directions | `AUDIT.md`, three clickable prototypes | **STOP.** The owner picks a direction |
| 2 | Foundation and the core workflow | New shell, Home, Traffic, Visitor | PR. The owner tests it on staging |
| 3 | Every other page | All remaining pages, old layer deleted | PR. The owner tests it on staging |
| 4 | Independent QA | `VERIFICATION.md`, fixes, final PR to `master` | The owner merges |

---

## 1. Why every redesign looked the same

These findings come from reading the code and measuring the running panel. **Confirm or refute each one yourself in Phase 1**; do not take them on trust.

1. **The test suite enforces the current layout.** `scripts/panel-metis-test.js` fails every page that is not drawn with `header.admin-header`, `aside.admin-sidebar#gp-sidebar` and `main.admin-main`. `scripts/panel-selftest.php` (about line 6880) asserts the exact sidebar markup and seven groups in a fixed order. `scripts/panel-ux-test.js` calls the menu "fixed from now on". `CLAUDE.md` requires zero FAIL and forbids skipping a test. So a really different layout fails the build, and the safe move was always to keep the layout.
2. **The documentation froze the design.** `docs/design-system.md` says it "extends the tokens" and "does not replace them". Decision D6 in `docs/ui-roadmap.md` says the menu "stays fixed after it".
3. **Every round was scoped as "labels and layout only".** The information architecture was never in scope. When the dashboard was simplified (2026.11.46), everything it had shown before moved into a collapsed *Details* section.
4. **One set of helpers draws every page.** `gp_page_header()`, `gp_fbar_html()`, `gp_tabs_*()` and `gp_field()` give all pages the same skeleton. All 21 signed-in page states measured use the same shell, page header and card stack.
5. **Templates were applied as a skin.** Metis replaced Tailwind in 2026.12.17: the markup and CSS changed, the page structure did not.
6. **Changes went back and forth.** Phone cards for tables and the phone bottom bar were added, then removed. There was no usage goal to decide by.
7. **An audit alone does not fix this.** `docs/ui-audit.md` lists 90 findings, and 88 were fixed. They were local defects. None questioned the page model.

### Baseline measurements

Taken with the fixture of `scripts/panel-layout-test.sh`, signed in as admin, Chromium. That fixture has 10 open alerts and no Redis, which makes the dashboard longer than it is in production.

| What | 1920×1080 | 1440×900 | 1366×768 | 390×844 |
|---|---|---|---|---|
| Request log: first row starts at | 872 px | 872 px | 939 px | 856 px |
| Request log: rows visible without scrolling | 3 | **1** | **0** | **0** |
| Live traffic: rows visible without scrolling | 11 | 6 | 4 | 1 |
| Rules: rules fully visible without scrolling | 2 | **1** | **0** | 1 |
| Dashboard: main chart starts at | 1377 px | 1445 px | 1445 px | 1719 px |
| Side menu: content height / visible height | 1136 / 1024 | 1136 / 844 | 1136 / 712 | off-canvas |

Also seen on screen: the *Health and tasks* page is 9 screens long on a phone; *Settings* has two side menus next to each other; a rule card is 151 px high with up to six controls; the visitor page starts with a full-width search form and three empty score cards; the *New rule* editor opens beside the filter, list and tester instead of getting the operator's focus.

---

## 2. What is free to change, and what is not

### Free to change (explicitly authorised by the owner)

- Shell, navigation model, page boundaries, page composition, density, type, colour, components, interaction patterns.
- Merging, splitting or renaming pages, as long as every old URL still reaches the same function.
- **Metis and Bootstrap.** Metis is no longer the design source. Keep Bootstrap only if you can justify its size (`metis.css` 292 KB plus `app.css` 86 KB) against what is really used.
- `panel/ui.php` helpers, `app.src.css`, `docs/design-system.md`, and decisions D6 and D8 in the roadmap. All of these are **superseded** by this brief.
- **Tests that assert looks or markup.** Split the existing browser and self-tests into two groups and record the split in `AUDIT.md`:
  - *Layout tests* (shell classes, menu groups, Metis files, card and table classes, element positions): rewrite or delete them together with the design they describe.
  - *Behaviour tests* (forms and saved values, CSRF, roles, escaping, filters, export, pager, redirects, no outside requests, CSP, keyboard, labels, overflow): keep every check. Selectors may change; what is checked may not get weaker.
  - List every deleted check in the PR with its reason. The `CLAUDE.md` rule "never skip, disable or quarantine a test" still applies to behaviour tests.

### Must not change

- Nothing under `guard/` or `analyzer/`. If the design needs data that does not exist, list it as a question; do not add it.
- Routes (`?r=`), query parameters, POST fields and actions, config keys, reason codes, log fields, file formats, cron names. New read-only GET parameters are allowed if listed in the PR.
- The three roles and `panel/acl.php`, CSRF, sign-in, the updater, and the rule that `panel/` never runs a shell command.
- **All displayed data is written by attackers.** Every value goes through `gp_e()` or the existing safe helpers, also in anything JavaScript renders. An XSS here is a release blocker.
- No feature may disappear. Phase 1 makes the inventory; Phase 4 checks against it.

### Technical limits

- PHP 8.0+, server-rendered, on cPanel with LiteSpeed or Apache. No framework, no Node at run time, no CDN, no outside request.
- The web server serves only `index.php`, `recover.php`, and `.css` / `.woff2` files from `assets/`. One `.js` file is allowed if it clearly beats inline script; then update both `.htaccess` files and the exposure tests.
- The updater rejects a ZIP that holds file types outside its list. **`.html` and `.svg` are not on the list**, so they must never reach `redesign/panel-v2` or `master`. Icons are inline SVG or a font.
- Every core action must keep working without JavaScript.
- English, left-to-right. Use CSS logical properties so an RTL version stays possible. Persian text appears inside the data and must render correctly.
- Light, dark and automatic theme stay.
- Keep it simple: few files, no component framework, no abstraction with a single user. The new CSS should be smaller than the old total.
- The repository is **public**. Never commit real IP addresses, host names, server paths, logs or anything else from production.

---

## 3. Who uses it and for what

One technical owner, plus occasional view-only operators, protecting a busy online store. The hard case is scrapers on mobile-network addresses that send few requests each and look like normal browsers. A wrong block costs a real sale, so evidence matters more than decoration.

Design for these jobs, in this order. Navigation and pages follow from them, not from the list of existing pages.

1. **Is everything all right?** Is protection on, what is only in test mode, is anything broken, did something change? Answer within five seconds.
2. **Who is scraping me now?** Spot a suspicious visitor, network or pattern in live or past traffic.
3. **Is this one a bot?** Collect the evidence for one visitor, decide, act (block, check, CAPTCHA, allow, label) and see that the action worked.
4. **Did I hurt a real customer?** Find who was stopped, why, and undo it.
5. **Turn a pattern into protection.** Write a rule or list, see what it would catch, run it in test mode, switch it on.
6. **Keep the machine running.** Jobs, models, GeoIP, settings, updates, users. Rare, so it must not compete with jobs 1 to 5.

For each job, write today's path (pages, clicks, scrolling, facts to remember between pages) and the path in the new design.

---

## 4. The sameness test

The current panel has this **signature**:

- **S1** Always-open left text menu with labelled groups
- **S2** Top bar that holds only a breadcrumb and user controls
- **S3** Title, subtitle, meta line and notes above the content on every page
- **S4** Full-width stack of white bordered cards with a header strip
- **S5** Filter form card (an operator select plus a value per field, *Apply* / *Clear*) above the results
- **S6** Row of four equal number tiles with icons
- **S7** A *Details* button in every row as the way to look deeper
- **S8** List, editor, tester and bulk tools stacked on one long page
- **S9** Several badges plus a raw code in one row

Rules:

- Each prototype, and the final design, drops **at least six of the nine**. A kept item needs a reason based on a job in section 3. "It is familiar" is not a reason.
- The three prototypes must differ from **each other** in all three of these: the shell, what the home screen is organised around, and how the operator gets from a signal to a decision.
- **Block-map check:** render each prototype and the current panel as plain grey boxes, with no text, colour or icons. A critic who does not know which is which must separate all four. If two look alike, redo one.

---

## 5. Working rules for all phases

**Branches.** Integration branch `redesign/panel-v2`, created from `origin/master`. Phases 2 and 3 open PRs into it. Only Phase 4 opens a PR into `master`. Prototypes live on `redesign/prototypes`, which is never merged. If this environment only lets you push to a fixed branch prefix, use that prefix with the same names and say so. Never push to `master`. At the start of each phase, merge the current `origin/master` into the integration branch.

**Documents.** Only these four, in `docs/redesign/`: `BRIEF.md` (this file), `AUDIT.md`, `IMPLEMENTATION.md`, `VERIFICATION.md`. Short, factual, in plain English.

**Setup.** Run `bash scripts/setup-dev.sh` first. For browser work, use a throw-away copy of the panel built like `scripts/panel-layout-test.sh` builds it, **with Redis running**, so that job 3 can be tested end to end. Give each agent that changes data its own copy and port. Never touch a production or staging system.

**Subagents.** Use them where this brief says so. Give each one the files it needs, a clear question and an output limit. They write findings to scratch files outside the repository; the main session consolidates. Reviewers are read-only.

**Evidence.** A claim needs a screenshot, a measurement or a test result. Never report a check you did not run. If something could not be tested, say so. Put screenshots in the PR using the method in `docs/ui-roadmap.md`; do not leave them in the tree.

**Test runs.** `bash scripts/test-all.sh` in full before each PR into the integration branch or `master`, summary table in the PR. Bump `VERSION` and `CHANGELOG.md` (the version check also counts `docs/`).

**End of every phase.** Tell the owner: what was done, what is open, links to the PR and screenshots, a suggested commit message, and that the next phase needs a **new session**.

---

## 6. Phase 1: audit and three directions

No change to `panel/` in this phase.

### 6.1 Inventory

List every page, sub-page, form, POST action, dialog, menu, filter, table, chart, export and role difference. Take it from `panel/acl.php`, `panel/index.php` and `panel/views/`, not from the old audit. Give each item an ID. This is the contract for "nothing was lost".

### 6.2 Independent audit

Run these nine roles as separate subagents. Each works alone, in the rendered panel as well as the code, and reports at most 15 findings with evidence and severity. They read `docs/ui-audit.md` only **after** writing their own list. They must judge whether a thing should exist, not only whether it is well made.

| Role | Main question |
|---|---|
| UX architect | Do the pages and the navigation match the six jobs? Where does the operator have to remember or retype something? |
| UI designer | Type, spacing, colour, surfaces, borders, icons, hierarchy: what carries meaning and what is noise? |
| Data visualisation | Which question does each chart, number and badge answer? Which are redundant, misleading or never acted on? |
| Tables and density | Request log, Live, IP list entries, Change history with real volume: columns, scanning, sorting, filtering, paging, bulk work, long values |
| Responsive | Each component at the seven sizes in 6.3: what should it become on a small screen, not just how should it shrink? |
| Accessibility | WCAG 2.2 AA: keyboard, focus, contrast, structure, names, live updates |
| Performance | HTML size, element count, blocking work, polling cost, CSS actually used |
| Design system | Tokens, helpers and class layers (`gp-*` on Bootstrap on Metis): duplication, and what forces sameness |
| Independent critic | Attacks the other eight reports: local fixes dressed up as redesign, missed root causes, weak evidence |

Cover forms (inputs, selects, multi-selects, searchable lists, dates, toggles, validation, busy and disabled states) and interactions (dialogs, confirmations, destructive actions, multi-step work, notifications, errors) as well as visuals.

### 6.3 Stress test of the current panel

Build **one** dataset and reuse it in every phase. Extend `scripts/gen-log-fixture.py` or the layout-test fixture if you can.

- Volume: at least 200,000 log rows over several days (with the search index built), 5,000 change-history entries, 60 rules, 25 IP lists, one list with 50,000 entries, 40 open temporary decisions, 30 saved filters, 25 users.
- Content: 512-character User-Agents, 2,000-character URLs, long unbroken strings, percent-encoded and plain Persian paths, mixed RTL and LTR names, emoji, HTML and script fragments, full IPv6 addresses, long network and rule names, long status texts and alerts.
- Values: missing, null, zero, negative and very large numbers; empty tables; a snapshot from an older version; Redis down; the search index not built.
- Sizes: 1920×1080, 1440×900, 1366×768, 1024×768, 768×1024, 390×844, 360×800.

Record overflow, clipping, overlap, wrapping, unusable menus, broken dialogs, unexpected scrolling and slow pages, with screenshots.

### 6.4 Consolidate

Write `AUDIT.md`:

- the inventory;
- findings by severity (Critical, High, Medium, Low), marked *local* or *structural*;
- your verdict on section 1: why earlier redesigns failed, with file and line;
- the split of layout tests and behaviour tests;
- the six jobs with today's paths.

### 6.5 Three working prototypes

Build three directions that rethink the product, not three skins.

**Keep the designers unanchored.** Give each direction to its own subagent, which receives only sections 2, 3, 4 and 7 of this brief, the job paths, a plain list of available data and actions, and the shared dataset. It must **not** open `panel/views/`, `panel/ui.php`, `app.src.css`, `docs/design-system.md`, Metis, or any screenshot of the panel.

Starting points. Replace one if you have a stronger idea, but not with a generic admin template:

- **A. Investigation console.** Everything starts from traffic. Live, history and visitor lookup are one workspace: a one-line query bar, a dense stream, and a permanent evidence-and-action pane for whatever is selected.
- **B. Decision queue.** Everything starts from work waiting for a decision: suspicious visitors, rules ready to be switched on, possible false blocks, failed jobs. Each item carries its evidence and its actions. When the queue is empty, the panel says so and shows little else.
- **C. Protection path.** Everything starts from the route a request takes through the guard, in its real order (`docs/02-ARCHITECTURE.md`): exemptions, allow lists, rules, temporary decisions, limits, score, checks. Each stage shows its volume, its mode and its effect, and opens its own settings, lists and rules.

Each prototype:

- is one self-contained HTML file that opens from disk with no outside request;
- has these working screens: Home, Traffic with one request opened, one Visitor with a decision being made, Rules with a rule being written and tested;
- also shows, simply but honestly, where **every** inventory item lives;
- uses the same realistic dataset, with a switch for *normal*, *stress* and *empty* data;
- works at 1440×900, 1366×768 and 390×844, in light and dark, by keyboard;
- has a deliberate visual point of view that suits a security tool used for hours.

Open every prototype in a browser, walk through jobs 1 to 5 and fix what fails. Then run the block-map check from section 4 with a fresh critic subagent.

### 6.6 Compare and stop

Add to `AUDIT.md` a comparison of the three directions and the current panel:

- clicks and page changes per job;
- the measurements in section 7;
- usability, hierarchy, growth to more features, visual clarity, navigation speed, small screens, fit for daily work;
- the main weakness of each direction, written by the critic;
- implementation risk.

Recommend one direction, or one direction with named parts of another. Say what would make you change your mind.

Commit `BRIEF.md` and `AUDIT.md` to `redesign/panel-v2`, and the prototypes to `redesign/prototypes`. Show the owner screenshots of all three, side by side with the current panel, and send the HTML files if this environment can. **Then stop and wait for the owner's choice. Do not start Phase 2.**

---

## 7. Targets for the chosen design

Measured with the shared dataset, in *normal* state, without scrolling. If a target is wrong for a good reason, say so in Phase 1; do not quietly miss it.

| Target | 1440×900 | 1366×768 | 390×844 |
|---|---|---|---|
| Past-traffic rows fully visible | 16 or more | 12 or more | 5 or more |
| Live rows fully visible | 16 or more | 12 or more | 5 or more |
| Rules fully visible | 10 or more | 8 or more | 4 or more |
| Home: protection state, open problems and the main trend | all visible | all visible | state and problems visible |
| Navigation | no scrolling | no scrolling | main jobs reachable in one tap |

Also:

- From a suspicious row to a finished block, without leaving the page and without losing filters or position.
- From "a customer says he was blocked" to the reason and the undo in one continuous flow.
- One clear main action per screen. Help is available but not always on screen.
- Technical codes appear in the evidence view, not in every row.
- Colour marks state only, always together with a word or shape.
- No page is slower or heavier (HTML size, element count) than today without a stated reason.

---

## 8. Phase 2: foundation and the core workflow

Input: `BRIEF.md`, `AUDIT.md`, the chosen prototype, and the owner's comments on it.

1. **Plan** in `IMPLEMENTATION.md`: new page map, old URL to new place, files to add, change and delete. One page.
2. **Design system.** Rewrite `docs/design-system.md` from the chosen direction: tokens, type scale, density, states, components, small-screen behaviour. Only what the pages need.
3. **Shell and navigation** from the prototype. Write new markup. Do not start from the old views and edit them, and do not keep an old class only because a test reads it.
4. **Home, Traffic (live and past) and Visitor**, complete: filters, saved filters, details, actions, labels, export, share link, paging, and empty, loading, error and no-permission states.
5. **Pages not converted yet** must stay usable inside the new shell.
6. **Tests.** Replace the layout tests for what you changed. Port the behaviour tests.
7. **Check in the browser**, not in the code: each converted page at all seven sizes, light and dark, all three roles, *normal*, *stress* and *empty* data, Redis up and down, keyboard only, no console or network errors. Save something, reload, and confirm it was saved.
8. **Critic.** A fresh read-only subagent compares old and new side by side, runs the sameness test and the targets, and tries to break jobs 1 to 4. Fix, then repeat until nothing Critical or High is left.

Open the PR into `redesign/panel-v2`, with old and new screenshots side by side and the target table filled in. In the PR, tell the owner how to install this branch's ZIP on staging, and give a short list of things to try. Stop.

---

## 9. Phase 3: every other page

Input: the merged result of Phase 2 and the owner's staging feedback. Handle the feedback first.

1. Protection: rules (list, editor, tester, starter set, what it would catch), IP lists with entries and automatic feeds, temporary decisions, never-check list, GeoIP.
2. Learning: models, what-if test, labels.
3. The rest: settings, config file, health and tasks, updates, change history, export, users, account, sign-in, error pages, the demo view.

Rethink each group for its job; do not just move the old page into the new shell. Settings needs special care: about 145 inputs. Make them easy to find, show what differs from the default, and keep the protection against overwriting changes made elsewhere.

Then delete what is no longer used: old helpers, classes, CSS, vendor files, icons, strings, tests, and build steps. Search to prove nothing refers to them. Update `docs/09-ADMIN-PANEL.md`, `docs/15-DASHBOARD.md` and `CLAUDE.md`. Mark `docs/ui-audit.md`, `docs/ui-roadmap.md` and `docs/ui-final-report.md` as history.

Same tests, browser checks and critic loop as Phase 2. PR into `redesign/panel-v2`. Stop.

---

## 10. Phase 4: independent QA

Start in a new session. Assume the redesign is broken and the earlier reports are wrong. Do not read `IMPLEMENTATION.md` before your own first pass.

Read-only subagents test in the browser and report; a separate fixing agent repairs; the reporter re-tests. Repeat until no Critical or High finding is left. An issue is closed by the rendered result, never by a code change.

Verify:

1. **Nothing lost.** Every inventory ID from `AUDIT.md` is found and used in the new panel, for each role. Every old URL still works.
2. **Really different.** Sameness test and block maps, by a critic who has not seen the earlier discussion.
3. **Really better.** Jobs 1 to 6 done from start to finish on the old and the new panel: clicks, page changes, time spent scrolling, errors. Target table filled in.
4. **Safe.** Every POST refused without CSRF and for the wrong role. HTML and script fragments in every displayed field stay text, also in content drawn by JavaScript. CSP unchanged or stricter. No outside request.
5. **Data is right.** Numbers on Home, in Traffic and in the export match the logs. Forms save what they show.
6. **Holds up.** The full stress dataset at all seven sizes: no page-level sideways scrolling, clipping, overlap or unreachable control. Search and paging stay fast with the large log.
7. **Accessible.** axe with no violations on every page in both themes, plus a manual keyboard and focus pass.
8. **Fast.** HTML size, element count, CSS size and response time compared with 2026.12.20.
9. **Updates.** Upgrade from 2026.12.20 through the in-panel updater, then roll back. Both must work.

Write `VERIFICATION.md`: results, stress and size tables, accessibility and performance findings, every finding with its final state, tests that could not run, and remaining issues. Do not hide failures.

Open the PR from `redesign/panel-v2` into `master` with a summary of changes, side-by-side screenshots, the full test table, upgrade and rollback steps, and links to the reports. Do not merge it.
