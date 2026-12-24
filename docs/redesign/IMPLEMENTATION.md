# Redesign: implementation plan and state

Source of truth: [`DIRECTION.md`](DIRECTION.md), then [`BRIEF.md`](BRIEF.md) and [`AUDIT.md`](AUDIT.md). The look and its parts are described in
[`../design-system.md`](../design-system.md).

## State (2026.12.24, Phase 3 part 2)

Every page is in the new look and Metis and Bootstrap are gone. The old-to-new list for the pages converted last is
[`INVENTORY-PART2.md`](INVENTORY-PART2.md).

**Open:** the blocks listed under *Homes of the items without a place* are still on `view=details`; they were converted there, not moved.

## Page map

No route, query parameter, POST field or action, config key, file format or cron name changed.

| Menu entry | Routes | Drawn as |
|---|---|---|
| Overview | `dashboard` | new |
| Cases | `dashboard&view=cases` | new |
| Traffic | `logs`, `live`, `identity` | new: `live` is the Live view of Traffic (statistics, watch list, fixed window) |
| Rules | `rules` | new: a compact table with Active / Monitor / Off, the editor in a drawer |
| IP lists, Decisions | `iplists`, `overrides` | new: one page each; editors and entries open in a drawer |
| Learning | `models`, `replay`, `labels` | new: one page per route with a tab strip |
| Health and jobs | `jobs`, `geo`, `update`, `audit`, `export` | new: tabs under the top bar; a job opens in a drawer |
| Settings | `settings`, `config_file` | new: search, changed-only, defaults, the effect of a change before saving |
| Users | `users`, `account` | new; *My account* is in the user menu |

New read-only GET parameters (to be listed in the pull request): `r=dashboard&view=details` (the previous dashboard), `r=dashboard&span=7d`,
`r=logs&view=groups`, `r=logs&find=` (the top bar's search),
`r=dashboard&view=cases` (with `case=<id>` and `tab=decided`), `r=rules&show=off`.

New POST actions (all with the CSRF token, roles as `panel/acl.php` already sets them for the route; nothing existing changed):

| Route | Fields | Does |
|---|---|---|
| `dashboard` | `case_decide=1`, `case=<id>`, `choice=<name>` | does what was chosen on a case; only a case that still exists, only a choice the role may make |
| `dashboard` | `case_undo=<id>` | puts back what that decision changed |
| `overrides` | `override=undo`, `identity`, `kind`, `prev_kind`, `prev_ttl` | the Undo of a temporary decision (administrator, as every decision) |
| `rules` | `do=state`, `id`, `state=on\|test\|off`, `mode`, `ack` | Active / Monitor / Off from the table; `mode` and `ack=1` are its Undo |

Phase 3 part 1 adds no route and no query parameter. `r=logs&live=1` now redirects to `r=live` with the same filters, and the
`frag=list` fragment added in Phase 2 is gone. New POST field: the bypass list form on IP lists posts to `r=settings` with `save_never=1` and
`from=iplists` (administrator, as every settings save); it saves those two settings only and returns to IP lists.

New audit event: `override_undo`. A case decision writes the same events as the same change made on the Rules, IP lists or Decisions page.

Phase 3 part 2 adds the read-only GET parameters `r=settings&find=` and `r=settings&changed=1`, no route and no POST field. The top
bar's search also finds a setting (by key, by name, or by several words of a name). The index job now writes what is ready to switch
on and the groups; pages only read them.

## Where the inventory goes (AUDIT.md appendix A)

| Inventory | Home now | Home at the end of the redesign |
|---|---|---|
| NAV (shell, sign-in, shared behaviour) | new shell and sign-in | same |
| DSH-01..05, 07, 20..22, 24 (protection state, alerts, numbers, chart) | Overview (cards, chart, "Needs your decision", sidebar card) | Overview and Cases |
| DSH-30, 39..42 (biggest bots, top lists) | Overview groups, Traffic > Groups; full lists at `view=details` | Traffic > Groups |
| DSH-37 (ready to switch on) | a case on Overview; the table at `view=details` | Cases and Rules |
| **DSH-06, 08..19, 23, 25..29, 31..36, 38, 43..55 have no place in the direction's menu** | `view=details` | proposal below |
| FLT, LOG (filters, Request log) | Traffic | Traffic |
| LIV (Live traffic) | the Live view of Traffic (`r=live`) | same |
| VIS (visitor) | visitor view under Traffic | same |
| RUL | Rules | same |
| IPL, DEC, GEO, SYS | IP lists, Decisions, Health and jobs | same |
| LRN, SET, CFG, USR | the entry of the same name | same |

**Homes of the items without a place in the direction's menu** (agreed by the owner): funnel, signal coverage, score and status charts and the
control group to *Learning*; **"rules by hits" to *Rules*** (the table's 24 h and 7 days columns are that list, sorted by matches under *More
filters*); system status, log storage, permissions, cron setup, job states and GeoIP age to *Health and jobs*; networks ("where requests come
from") to *Traffic > Groups*; change markers, last-week line and "show the numbers" to the Overview chart; the demo dashboard (DSH-57..59)
stays one page, in the new look. **Not done:** they stay at `view=details`, which has the new look; moving them is a separate change.

## Cases

A case is something that needs a decision. At most one case per rule, list or limit, and per suspicious group. Deciding offers a few choices,
the recommended one first; every decision is shown under *Resolved* with **Undo**, and the confirmation message has an Undo too (as does a
temporary decision taken in the request panel or on the visitor view).

**Possible false positive** (one case per thing that did the blocking: a rule, a blocklist, a rate limit, or the score):

- A *visitor* is an address with its browser. It looks like a **customer** only when in the last 24 hours it opened the basket or the checkout
  (`/cart`, `/basket`, `/checkout` or OpenCart's `route=checkout/...`) **and** its suspicion score stayed under 30 (at most one weak header
  sign). A valid cookie is not enough, because a scraper that solved the JS challenge holds one too. Requests stopped by an IP list are not
  scored, so the list's own score is not counted.
- The basket or checkout counts **only when the page was served** (let in, or a check or block only being tested): a request that was only
  challenged or blocked shows nothing about who sent it. A visitor who ignored 10 or more checks and passed none (`GP_WRONG_IGNORED`) is not
  called a customer, and is not one for *Ready to switch on* either.
- A case opens only when **at least 3 requests** of likely customers were stopped by that one thing in 24 hours. A person's own temporary
  decision (a block set by hand) is not a mistake of a rule and never opens one. A rule or list that is already off or in monitor mode opens none.
- The case shows the signs: how often the basket and checkout were opened, the cookie, the highest score, what else was stopped, and the
  newest requests.
- After a decision only requests made after it count. *Keep the block* hides the case for 7 days.

The numbers are constants in `panel/insights.php` (`GP_WRONG_MIN`, `GP_WRONG_MAX_SCORE`).

**Looks like a scraper**: see the next section. **Ready to switch on**: see below. **CAPTCHA never solved**: shown to at least 20 visitors
in 24 hours and none solved it. It also says how many CAPTCHA pages were served (one visitor can load many) and, when there was not even one
wrong answer, that bots may be ignoring it or the CAPTCHA may be broken. Plus the health alerts.

A rate limit is named by its configured window (`limits.window`: "the limit per 5 minutes").

## The scraper rule

A **group** is one browser (the exact User-Agent) on one network in the last 24 hours. It opens a case (and is marked *Suspicious* in
Traffic > Groups) when all of these hold:

1. at least **50 addresses**;
2. at least **90%** of its page visits are to product or category pages;
3. it is **not a verified crawler**;
4. it **walks the catalogue**: distinct shop pages are at least **80%** of its shop visits (`GP_GROUPS_SUS_NEW`), so it nearly always opens
   a page it has not opened before. Two addresses that differ only in tracking parameters (`fbclid`, `utm_*`, ...) are one page;
5. under **1%** of its addresses were served the basket or checkout (`GP_GROUPS_SUS_BUYERS`), in every country and for country groups too.
   Visitors of one big network, or customers behind a VPN who share a common browser, each open other products like a walk; but some of them
   go on to the basket.

At most 4 cases, and only while requests are still let in. A group that a rule already covers opens none: the rule is switched on and not
expired, in either mode, its action is CAPTCHA or block, it has no path condition, and the guard's own matching takes this User-Agent from
this country and network. A rule with a network condition never covers a whole country group. A **browser-check** rule does not cover
(2026.12.27): a scripted browser passes the check, and a group behind such a rule would be let in with nobody told. Nor does a *log* rule.

**Page visits, not log rows** (2026.12.26). One address opening one product is one visit, whatever else the log holds for it. The check's own
requests (`token_issued`, `nonce_bad`, `nonce_replay`, `pow_bad`, `mint_limited`) are left out of groups, shares and page counts: they are
not page views, and the guard writes them before the GeoIP lookup. The check page and the served page of one product are one visit; the AJAX
calls a page makes (`aj` in the log, a POST, or an OpenCart route that names a method such as `product/product/review`) add nothing. Calls
count only when the pages are missing: more products called for than opened, or no page at all.

**Networks and countries.** A row without a network or country is looked up in the compiled GeoIP files by the background job. An address
that is still unknown is listed as *network unknown*, never called one network and never a case. The **main country** is the one whose
addresses were served the basket or checkout most (without any, the one with most addresses). For every other country, one exact
User-Agent **across networks** is a group of its own when it meets rules 1 to 4, is spread over two or more known networks and none holds
90% of it: a scraper spread over many home networks is then one case, not none or one per network. Its rule is *exact User-Agent + country*,
CAPTCHA, in monitor mode. Passing the browser check is no proof of a person, and the case says so.

Rule 4 is what separates a scraper from a campaign: many phones on one mobile network, one in-app browser, one product page each and no
cookie pass rules 1 to 3, but they open the same few pages. The User-Agent exempts nobody, because a scraper can copy it.

**Signals tested** (on synthetic traffic, so the figures show the shape and are not measurements of a shop):

| Group | Distinct / shop visits |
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
every visitor to a different product, and it misses a scraper that also opens the basket from 1% of its addresses. That is why a case only proposes:

* a rule made from a group case **starts in monitor mode** and stops nobody; the choice says how many requests and addresses of the last 24 hours
  it would have matched. Switching it on is a second decision, on the *Rules* page or in its *Ready to switch on* case;
* *Before you act* lists the signs of real users: an in-app browser ("may be visitors from the app"), addresses that opened the basket or
  checkout, requests with a valid cookie, addresses that arrived with an ad or campaign tag (from 10% of the addresses). The search index
  holds no referrer, so where visitors came from is not known beyond such tags.

### Where a group case's rule goes (2026.12.27)

The guard applies the **first** matching rule by priority, whatever its mode (the new rule comes after existing rules of the same priority).
A rule made at the usual priority 100 would never act on visitors an earlier rule takes, so `gp_case_rule_place` (`panel/cases.php`) looks at
the enabled, unexpired rules that take **some or all** of the group: those whose conditions, the path aside, match the browser from any
network a country group was counted on, or from any country a network group was seen in.

* The new rule goes **just before** the first such *JS challenge* or *log* rule without a path condition that would run before it (its
  priority minus 1). With none, it keeps priority 100.
* It is **never** put ahead of a CAPTCHA or block rule that takes some of the group, one with a path condition included. Such a rule behind
  priority 100 moves the new rule to that rule's priority.
* A test-mode rule placed first also keeps the later browser-check rule from acting on what it matches. That is done only while the global
  JS challenge (`enforce.challenge`) is on; the challenge share (`challenge.pct`) applies to it, not to rules.
* With the check off, or with no priority both ahead of the first rule and behind the CAPTCHA and block rules, the rule keeps priority 100 and
  may not act. The case says so, and which rule runs first.

The case shows the priority before the button; it is worked out again from the rule list being written when the rule is made. Existing rules
are not changed, and rules made before 2026.12.27 keep their priority (change it under *Rules*).

## Ready to switch on (2026.12.23)

A rule or blocklist in monitor mode is judged on the 7 days of the search index (`panel/ready.php`), and the case, Rules, `view=details` and
the export show the same answer.

| Answer | When | Offered first |
|---|---|---|
| Ready | at least 20 matches; automation is shown; nothing signs of real users | Activate it |
| May stop people | 5 % or more of the matches had passed the check, or a visitor with a score under 30 opened the basket or checkout | Keep testing |
| Not known | no sign either way, or no search index | Keep testing |
| Too few | under 20 matches | Keep testing |

**Automation is shown** when the JS challenge was shown to at least 10 of the visitors it matched, they are at least 80% of them and under
5% passed; or when at least 80% of its scored requests are at 30 or more. A visitor without a cookie who was never asked for one (the check
off or in monitor mode) counts for nothing: that is true of every real visitor too.

**Search visitors.** Sixty people from a search engine with one product page each look like a scraper to the group rule: many addresses, one
browser, pages not opened before. No signal in the data separates them for certain (the referrer and every header are written by the
sender), so the case says that and shows how many of the newest requests claim a search engine; its rule starts in monitor mode, and nothing
above calls it ready without evidence.

## Visitor

*Signals* and *What blocked or challenged them* stand above everything else, over the requests listed: the signs of the request panel counted,
with the basket and checkout as signs of a person; and each rule, list, limit, temporary decision or check that stopped or checked the
visitor, with a link to it for a role that may open the page. The actions are the request panel's own block (`panel/views/act_form.php`),
with *Custom duration* and, when a decision is active, *Remove the decision*. In-app browsers have short names everywhere ("Instagram,
iPhone").

## Product pages and category pages

"Product pages" are the requests whose path starts with `/product/` (or OpenCart's `route=product/`), "category pages" those that start with
`/category/`; only the first part counts, so a slug in any script works, percent-encoded or not. A shop whose addresses start differently sets
`panel.product_section` / `panel.category_section`, under *Settings -> Monitoring*.

When the last 24 hours hold at least 100 page visits and under 1% of them are product pages, the panel says **product pages are not recognised**
(Overview, Cases, Traffic > Groups) with the first parts the shop's addresses do use, instead of silently showing no scraper.

## Known gaps

- The sidebar's case count is the one Overview or Cases last worked out (at most an hour old; other pages never pay for it).
- The blocks agreed to move off `view=details` have not moved (see above).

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
| IP lists: six tabs | One page with three tabs (lists, feeds, bypass list); without JavaScript all three are on the page. "Which list wins?" and the compile status folded |
| IP lists: Entries button, mode and enable buttons in the row menu | The entry count opens the entries; Active / Monitor / Off in the row |
| Bypass list on Settings only | Also on IP lists |
| Decisions: the time controls in every row | Under *Change time* |
| Decisions: *Look up a visitor* and *Remove* buttons | The row opens the visitor; both are also in the row's menu |
| Decisions: filters under the list | *Search and filter*, above the list |
| Audit log: event codes, old and new values in the row | Words in the row; code, address and exact values behind it |
| Live: a *Details* button in every row; a scrolling box; *Top right now* below it | The row opens the request (its time is the keyboard control); the page scrolls; *Top right now* above |
| Jobs: the internal job name in every row and button | In the job's panel |
| GeoIP: three tabs, long help texts | One page; help folded |
| Job details, cron lines, web server PHP, permissions | A drawer for a job; folded sections, opened when something is wrong |
| Audit log: filter bar | Folded under *More filters*, open while a filter is set |
| Live: several reasons and their codes in a row | One reason and "+N"; codes in the drawer |
| Live: the watch list in the View settings menu | A bar on the page |
| Traffic: the 5-second *Live* mode of the request list | The Live button opens the Live view |

The Overview chart stops at the last full hour, the line of the day before too.

## Files

- **New:** `panel/shell.php`, `panel/insights.php`, `panel/icons.php` (generated), `panel/cases.php`, `panel/views/{overview,overview_case,traffic,traffic_rows,traffic_drawer,traffic_groups,cases,pages_note,act_form}.php`,
  `scripts/insights-selftest.php`,
  `panel/assets/{panel.src.css,panel.css,outfit-*.woff2,outfit-OFL.txt,lucide-LICENSE.txt,tailadmin-LICENSE.txt}`, `scripts/panel-assets/`.
- **Changed:** `panel/index.php`, `panel/views/layout.php` (shell), `panel/logsearch.php`, `panel/lang.php`, `scripts/build-panel-assets.sh`.
- **Deleted:** `panel/views/{logs,logs_search,logs_rows,logs_row,logs_detail,logs_ixdetail}.php`.
- **Deleted in Phase 3 part 2:** `panel/assets/metis/`, `app.css`, `app.src.css`, Bootstrap markup in every view.

## Data the redesign adds

Two small files in the panel's own data folder: `groups.json` (the groups of the last 24 hours, a 10-minute cache) and `cases.json` (the case
count per role and the decisions of the last 30 days with what undoes them; deleting it forgets the *Resolved* list, not the changes). Read-only
queries on the search index; the panel writes nothing to it.
