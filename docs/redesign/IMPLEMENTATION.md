# Redesign: implementation plan and state

Source of truth: [`DIRECTION.md`](DIRECTION.md), then [`BRIEF.md`](BRIEF.md) and [`AUDIT.md`](AUDIT.md). The look and its parts are described in
[`../design-system.md`](../design-system.md).

## State (2026.12.22, Phase 2)

Built: the new shell, Overview, Traffic (requests past and live, Groups, one request beside the list), Cases, Visitor and Rules. The look was
approved after the first checkpoint (shell, Overview, Traffic). Not started: the other pages (Phase 3).

## Page map

No route, query parameter, POST field or action, config key, file format or cron name changed.

| Menu entry | Routes | Drawn as |
|---|---|---|
| Overview | `dashboard` | new |
| Cases | `dashboard&view=cases` | new |
| Traffic | `logs`, `live`, `identity` | `logs` and `identity` (the visitor view, under Traffic) new; `live` not converted |
| Rules | `rules` | new: a compact table with On / Test / Off, the editor in a drawer |
| IP lists, Decisions | `iplists`, `overrides` | not converted |
| Learning | `models`, `replay`, `labels` | not converted |
| Health and jobs | `jobs`, `geo`, `update`, `audit`, `export` | not converted |
| Settings | `settings`, `config_file` | not converted |
| Users | `users`, `account` | not converted |

New read-only GET parameters (to be listed in the pull request): `r=dashboard&view=details` (the previous dashboard), `r=dashboard&span=7d`,
`r=logs&view=groups`, `r=logs&live=1`, `r=logs&live=1&frag=list` (the rows alone, for the page's script), `r=logs&find=` (the top bar's search),
`r=dashboard&view=cases` (with `case=<id>` and `tab=decided`), `r=rules&show=off`.

New POST actions (all with the CSRF token, roles as `panel/acl.php` already sets them for the route; nothing existing changed):

| Route | Fields | Does |
|---|---|---|
| `dashboard` | `case_decide=1`, `case=<id>`, `choice=<name>` | does what was chosen on a case; only a case that still exists, only a choice the role may make |
| `dashboard` | `case_undo=<id>` | puts back what that decision changed |
| `overrides` | `override=undo`, `identity`, `kind`, `prev_kind`, `prev_ttl` | the Undo of a temporary decision (administrator, as every decision) |
| `rules` | `do=state`, `id`, `state=on\|test\|off`, `mode`, `ack` | On / Test / Off from the table; `mode` and `ack=1` are its Undo |

New audit event: `override_undo`. A case decision writes the same events as the same change made on the Rules, IP lists or Decisions page.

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
| VIS (visitor) | visitor view under Traffic | same |
| RUL | Rules | same |
| IPL, DEC, GEO, LRN, SET, CFG, SYS, USR | not converted | the entry of the same name |

**Homes of the items without a place in the direction's menu** (agreed by the owner): funnel, signal coverage, score and status charts and the
control group to *Learning*; **"rules by hits" to *Rules*** (the table's 24 h and 7 days columns are that list, sorted by matches under *More
filters*); system status, log storage, permissions, cron setup, job states and GeoIP age to *Health and jobs*; networks ("where requests come
from") to *Traffic > Groups*; change markers, last-week line and "show the numbers" to the Overview chart; the demo dashboard (DSH-57..59)
stays one page, in the new look. Until Phase 3 moves them they stay at `view=details`.

## Cases

A case is something that needs a decision. At most one case per rule, list or limit, and per suspicious group. Deciding offers a few choices,
the recommended one first; every decision is shown under *Decided* with **Undo**, and the confirmation message has an Undo too (as does a
temporary decision taken in the request panel or on the visitor view).

**Real people may be blocked** (one case per thing that did the blocking: a rule, a block list, a rate limit, or the score):

- A *visitor* is an address with its browser. It looks like a **customer** only when in the last 24 hours it opened the basket or the checkout
  (`/cart`, `/basket`, `/checkout` or OpenCart's `route=checkout/...`) **and** its suspicion score stayed under 30 (at most one weak header
  sign). A valid cookie is not enough, because a scraper that solved the browser check holds one too. Requests stopped by an IP list are not
  scored, so the list's own score is not counted.
- A case opens only when **at least 3 requests** of likely customers were stopped by that one thing in 24 hours. A person's own temporary
  decision (a block set by hand) is not a mistake of a rule and never opens one. A rule or list that is already off or in test mode opens none.
- The case shows the signs: how often the basket and checkout were opened, the cookie, the highest score, what else was stopped, and the
  newest requests.
- After a decision only requests made after it count. *Keep the block* hides the case for 7 days.

The numbers are constants in `panel/insights.php` (`GP_WRONG_MIN`, `GP_WRONG_MAX_SCORE`).

**Looks like a scraper**: see the next section. **Ready to switch on**: a rule or block list in test mode that matched at least 20 times in
7 days with under 5% of those holding a valid cookie. When what it matched is mostly an in-app browser, *Keep testing* is the first choice.
**CAPTCHA never solved**: at least 20 shown in 24 hours and none solved. Plus the health alerts.

## The scraper rule

A **group** is one browser (the exact User-Agent) on one network in the last 24 hours. It opens a case (and is marked *Suspicious* in
Traffic > Groups) when all of these hold:

1. at least **50 addresses**;
2. at least **90%** of its requests are product or category pages;
3. it is **not a verified crawler**;
4. it **walks the catalogue**: distinct shop pages are at least **80%** of its shop requests (`GP_GROUPS_SUS_NEW`), so it nearly always opens
   a page it has not opened before. Two addresses that differ only in tracking parameters (`fbclid`, `utm_*`, ...) are one page.

At most 4 cases, and only while requests are still let in. A group that already has a rule of its own opens none.

Rule 4 is what separates a scraper from a campaign: many phones on one mobile network, one in-app browser, one product page each and no
cookie pass rules 1 to 3, but they open the same few pages. The User-Agent exempts nobody, because a scraper can copy it.

**Signals tested** (on synthetic traffic, so the figures show the shape and are not measurements of a shop):

| Group | Distinct / shop requests |
|---|---|
| Campaign: 70 to 300 people, 3 to 30 products | 0.04 to 0.10 |
| Organic search: 150 to 800 people, 300 to 2,000 products | 0.38 to 0.59 |
| Scraper walking a large catalogue | 0.97 to 1.00 |
| Dynamic ads: every visitor another product of 2,000 | 0.97 |
| Scraper of a 300-product shop, random order | 0.58 |
| Scraper reading 200 products twice | 0.50 |
| Price monitor reading 20 products every hour | 0.04 |

The share of the five most opened pages would also catch a scraper that reads everything twice, but organic search of a small shop comes
close to it, so it was not used. Requests per address does not separate the groups. Valid cookies do not either: a scraper can solve the
browser check.

**Limits.** The rule misses a scraper that reads the same pages again and again (a price monitor, a second full pass) or that walks a small
catalogue in random order; the request limits and the group list are what remain for those. It can be wrong the other way about ads that send
every visitor to a different product. That is why a case only proposes:

* a rule made from a group case **starts in test mode** and stops nobody; the choice says how many requests and addresses of the last 24 hours
  it would have matched. Switching it on is a second decision, on the *Rules* page or in its *Ready to switch on* case;
* *Before you act* lists what speaks for real people: an in-app browser ("may be visitors from the app"), addresses that opened the basket or
  checkout, requests with a valid cookie, addresses that arrived with an ad or campaign tag (from 10% of the addresses). The search index
  holds no referrer, so where visitors came from is not known beyond such tags.

## Visitor

*What speaks for what* and *What stopped them* stand above everything else, over the requests listed: the signs of the request panel counted,
with the basket and checkout as signs of a person; and each rule, list, limit, temporary decision or check that stopped or checked the
visitor, with a link to it for a role that may open the page. The actions are the request panel's own block (`panel/views/act_form.php`),
with *Custom duration* and, when a decision is active, *Remove the decision*. In-app browsers have short names everywhere ("Instagram,
iPhone").

## Product pages and category pages

"Product pages" are the requests whose path starts with `/product/` (or OpenCart's `route=product/`), "category pages" those that start with
`/category/`; only the first part counts, so a slug in any script works, percent-encoded or not. A shop whose addresses start differently sets
`panel.product_section` / `panel.category_section` in `guard/config.php` (a control comes with Settings, Phase 3).

When the last 24 hours hold at least 100 requests and under 1% of them are product pages, the panel says **product pages are not recognised**
(Overview, Cases, Traffic > Groups) with the first parts the shop's addresses do use, instead of silently showing no scraper.

## Known gaps

- The top bar's search finds an address, network, device, path, browser, rule and IP list. **It does not find a setting yet** (with Settings).
- The sidebar's case count is the one Overview or Cases last worked out (at most an hour old; other pages never pay for it).
- The product and category first parts have no control in the panel yet (with Settings).
- *Live statistics and watch list* (`r=live`) and the pages of Phase 3 keep the old look inside the new shell.

## What moved, or takes one step more, on the converted pages

Nothing was removed; these are no longer where they were, for the owner to judge:

| Before | Now |
|---|---|
| Method, score, HTTP status, reason badges and the shadow / control-group / decision marks in every row | In the request panel; a row has one result word and one reason |
| "Route / query" column, pager above and below | One Page column; pager below |
| One-click quick buttons (Block 15 min, ...) in the request list | Choose the action and the time, then Apply (address or device) |
| Labels, quick rule and custom decision links | Under *More actions* in the request panel |
| "Load full original line" | Under *All logged fields* |
| Live statistics, Look up a visitor, Share link, the "exclusions are off" note | Inside *Filters* |
| Country, network and reason on a phone row | In the request panel |
| Header breadcrumbs | The menu marks the page |
| Visitor view: the large search form and empty score cards | A small box when no visitor is chosen; scores shown only when there are some |
| Visitor view: filter form above the list | Folded under *Filter* |
| Visitor view: quick buttons, *Custom...* and the longer form | One action block as in the request panel, with a custom number of minutes |
| Rules: one card per rule with its buttons | A table row; Move up / down, Duplicate and Delete are in the editor drawer |
| Rules: test box, precedence, starter rules, sort and filters | Folded below the table and under *More filters* |

The Overview chart stops at the last full hour, the line of the day before too.

## Files

- **New:** `panel/shell.php`, `panel/insights.php`, `panel/icons.php` (generated), `panel/cases.php`, `panel/views/{overview,overview_case,traffic,traffic_rows,traffic_drawer,traffic_groups,cases,pages_note,act_form}.php`,
  `scripts/insights-selftest.php`,
  `panel/assets/{panel.src.css,panel.css,outfit-*.woff2,outfit-OFL.txt,lucide-LICENSE.txt,tailadmin-LICENSE.txt}`, `scripts/panel-assets/`.
- **Changed:** `panel/index.php`, `panel/views/layout.php` (shell), `panel/logsearch.php`, `panel/lang.php`, `scripts/build-panel-assets.sh`.
- **Deleted:** `panel/views/{logs,logs_search,logs_rows,logs_row,logs_detail,logs_ixdetail}.php`.
- **Deleted at the end of Phase 3:** `panel/assets/metis/`, `app.css`, `app.src.css`, Bootstrap markup in every view.

## Data the redesign adds

Two small files in the panel's own data folder: `groups.json` (the groups of the last 24 hours, a 10-minute cache) and `cases.json` (the case
count per role and the decisions of the last 30 days with what undoes them; deleting it forgets the *Decided* list, not the changes). Read-only
queries on the search index; the panel writes nothing to it.
