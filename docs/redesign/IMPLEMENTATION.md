# Redesign: implementation plan and state

Source of truth: [`DIRECTION.md`](DIRECTION.md), then [`BRIEF.md`](BRIEF.md) and [`AUDIT.md`](AUDIT.md). The look and its parts are described in
[`../design-system.md`](../design-system.md).

## State (2026.12.22, first checkpoint of Phase 2)

Built: the new shell, Overview, Traffic (requests past and live, Groups, one request beside the list). **Waiting for the owner's approval of
the look.** Not started: Cases, Visitor, Rules, then the other pages (Phase 3).

## Page map

No route, query parameter, POST field or action, config key, file format or cron name changed.

| Menu entry | Routes | Drawn as |
|---|---|---|
| Overview | `dashboard` | new |
| Cases | `dashboard#cases` | new list on Overview; a page of its own later |
| Traffic | `logs`, `live`, `identity` | `logs` new; `live` and `identity` not converted |
| Rules, IP lists, Decisions | `rules`, `iplists`, `overrides` | not converted |
| Learning | `models`, `replay`, `labels` | not converted |
| Health and jobs | `jobs`, `geo`, `update`, `audit`, `export` | not converted |
| Settings | `settings`, `config_file` | not converted |
| Users | `users`, `account` | not converted |

New read-only GET parameters (to be listed in the pull request): `r=dashboard&view=details` (the previous dashboard), `r=dashboard&span=7d`,
`r=logs&view=groups`, `r=logs&live=1`, `r=logs&live=1&frag=list` (the rows alone, for the page's script), `r=logs&find=` (the top bar's search).

## Where the inventory goes (AUDIT.md appendix A)

| Inventory | Home now | Home at the end of the redesign |
|---|---|---|
| NAV (shell, sign-in, shared behaviour) | new shell; sign-in not converted | same, sign-in in the new look |
| DSH-01..05, 07, 20..22, 24 (protection state, alerts, numbers, chart) | Overview (cards, chart, "Needs your decision", sidebar card) | Overview and Cases |
| DSH-30, 39..42 (biggest bots, top lists) | Overview groups, Traffic > Groups; full lists at `view=details` | Traffic > Groups |
| DSH-37 (ready to switch on) | a case on Overview; the table at `view=details` | Cases and Rules |
| **DSH-06, 08..19, 23, 25..29, 31..36, 38, 43..55 have no place in the direction's menu** | `view=details` | proposal below |
| FLT, LOG (filters, Request log) | Traffic | Traffic |
| LIV (Live traffic) | the Live button in Traffic; `r=live` for statistics, watch list, fixed window, per-second chart | Traffic (merge after approval) |
| VIS (visitor) | `r=identity`, not converted | visitor view under Traffic |
| RUL, IPL, DEC, GEO, LRN, SET, CFG, SYS, USR | not converted | the entry of the same name |

**Proposal for the items without a home** (needs the owner's answer): funnel, signal coverage, score and status charts, rules by hits and
control group to *Learning*; system status, log storage, permissions, cron setup, job states and GeoIP age to *Health and jobs*; networks
("where requests come from") to *Traffic > Groups*; change markers, last-week line and "show the numbers" to the Overview chart; the demo
dashboard (DSH-57..59) stays one page, in the new look.

## Known gaps at this checkpoint

- The top bar's search finds an address, network, device, path, browser, rule and IP list. **It does not find a setting yet** (with Settings).
- The sidebar's case count is the one Overview last worked out (at most an hour old; other pages never pay for it).
- "Product pages" means the path starts with `product` (config `panel.product_section`); there is no control for it yet (with Settings).
- A decision taken in the request panel has no Undo button yet: it is removed under Decisions.

## What moved, or takes one step more, on the converted pages

Nothing was removed; these are no longer where they were, for the owner to judge:

| Before | Now |
|---|---|
| Method, score, HTTP status, reason badges and the shadow / control-group / decision marks in every row | In the request panel; a row has one result word and one reason |
| "Route / query" column, pager above and below | One Page column; pager below |
| One-click quick buttons (Block 15 min, ...) | Choose the action and the time, then Apply (address or device) |
| Labels, quick rule and custom decision links | Under *More actions* in the request panel |
| "Load full original line" | Under *All logged fields* |
| Live statistics, Look up a visitor, Share link, the "exclusions are off" note | Inside *Filters* |
| Country, network and reason on a phone row | In the request panel |
| Header breadcrumbs | The menu marks the page |

The last point of the Overview chart is the hour in progress, so it dips early in an hour.

## Files

- **New:** `panel/shell.php`, `panel/insights.php`, `panel/icons.php` (generated), `panel/views/{overview,overview_case,traffic,traffic_rows,traffic_drawer,traffic_groups}.php`,
  `panel/assets/{panel.src.css,panel.css,outfit-*.woff2,outfit-OFL.txt,lucide-LICENSE.txt,tailadmin-LICENSE.txt}`, `scripts/panel-assets/`.
- **Changed:** `panel/index.php`, `panel/views/layout.php` (shell), `panel/logsearch.php`, `panel/lang.php`, `scripts/build-panel-assets.sh`.
- **Deleted:** `panel/views/{logs,logs_search,logs_rows,logs_row,logs_detail,logs_ixdetail}.php`.
- **Deleted at the end of Phase 3:** `panel/assets/metis/`, `app.css`, `app.src.css`, Bootstrap markup in every view.

## Data the redesign adds

Two small files in the panel's own data folder, both caches that can be deleted at any time: `groups.json` (the groups of the last 24 hours,
10 minutes) and `cases.json` (the case count per role). Read-only queries on the search index; the panel writes nothing to it.
