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

**Possible false positive** / **Possible customer (not confirmed)** (one case per thing that did the blocking: a rule, a blocklist, a rate
limit, or the score):

- A *visitor* is an address with its browser. It **may be a customer** only when in the last 24 hours it opened the basket or the checkout
  (`/cart`, `/basket`, `/checkout` or OpenCart's `route=checkout/...`), its suspicion score stayed under 30 (at most one weak header sign)
  **and** it did not flood the basket (below). Requests stopped by an IP list are not scored, so the list's own score is not counted.
- **None of that proves a person** (2026.12.32): a bot can send basket requests, pass the JS challenge and score 0. Only a solved CAPTCHA
  confirms a visitor. With none the case is titled *Possible customer (not confirmed)* and lists its signs as weak and fakeable; with at
  least one it is *Possible false positive*. **In both, *Keep the block* is the first and preselected choice**: a program can solve a CAPTCHA
  too, so it is a stronger sign than the others and no proof, and the panel never chooses "allow" or "monitor mode" for the owner.
- **Basket flooding** (`GP_FLOOD_MINUTE`, `GP_FLOOD_TEN_MINUTES`): one visitor sending at least **15** "add to basket" requests within a
  minute, or **40** within ten minutes, served or stopped. A person adds a product and then looks for the next: 15 in a minute is one every
  4 s for the whole minute, 40 in ten minutes one every 15 s for all ten; the case that started this sent about 77, several a second. These
  are chosen by reasoning and that one case, not measured on a shop. A flooder is no possible customer anywhere (cases, readiness,
  classifier labels) and its signs say *Speaks for a bot*. A bot that spreads the requests over addresses or User-Agents stays under it.
- The basket or checkout counts **only when the page was served** (let in, or a check or block only being tested): a request that was only
  challenged or blocked shows nothing about who sent it. A visitor who ignored 10 or more checks and passed none (`GP_WRONG_IGNORED`) is not
  called a customer, and is not one for *Ready to switch on* either.
- A case opens only when **at least 3 requests** of likely customers were stopped by that one thing in 24 hours. A person's own temporary
  decision (a block set by hand) is not a mistake of a rule and never opens one. A rule or list that is already off or in monitor mode opens none.
- The case shows the signs: how often the basket and checkout were opened, the cookie, the highest score, what else was stopped, and the
  newest requests.
- After a decision only requests made after it count. *Keep the block* changes nothing and hides the case for 7 days.

The numbers are constants in `panel/insights.php` (`GP_WRONG_MIN`, `GP_WRONG_MAX_SCORE`).

**Looks like a scraper**: see the next section. **Ready to switch on**: see below. **CAPTCHA never solved**: shown to at least 20 visitors
in 24 hours and none solved it. It also says how many CAPTCHA pages were served (one visitor can load many) and, when there was not even one
wrong answer, that bots may be ignoring it or the CAPTCHA may be broken. Plus the health alerts.

A rate limit is named by its configured window (`limits.window`: "the limit per 5 minutes").

## The scraper rule

A **group** is one browser (the exact User-Agent) on one network in the last 24 hours. It opens a case (and is marked *Suspicious* in
Traffic > Groups) when all of these hold:

1. at least **50 addresses**;
2. at least **50 product or category page views**, and at least **90%** of its page visits, basket and checkout pages left out, are such pages;
3. it is **not a verified crawler**;
4. **it does not read like the shop's other visitors** (2026.12.38), in one of two ways:
   * **it walks the catalogue:** in the same number of page views it opens a page a second time at most **half** as often as they do, and chance would do that to a group of ordinary visitors in at most
     **1 of 1,000** cases. 5 of 1,000 are enough when it also has half their pages per address or less, or when less than half of it passed the check;
   * **it hardly ever passes the check:** the answer of at least half of its addresses is known, at most **20 %** of those passed, and it did not stay on a few pages as the visitors of a campaign do (at most
     half as many different pages as others open).

Two addresses that differ only in tracking parameters (`fbclid`, `utm_*`, ...) are one page.

**What it is compared with** (`gp_groups_baseline()`): the visitors of the same day who passed the check. Verified crawlers, basket floods and pages opened from an advertisement do not count, nobody of a group
that is large enough to be judged does (suspicious or not), any other group counts with at most 50 visitors, and one visitor with at most 30 pages. So no group moves the line it is measured by. With fewer than
**50 such visitors or 200 page views** there is nothing to compare with, and no group is suspicious. The two sides are compared at the same number of page views by the exact expected number of different pages
in a sample (rarefaction, `gp_expected_pages()`), so the size of the group does not matter and the same day always gives the same answer.

**Why not a fixed share of different pages.** Until 2026.12.37 it was 80 % (`GP_GROUPS_SUS_NEW`). In a small sample nearly every page is a new one for people too: of ordinary shoppers on 6,000 products with
220 page views, 95 % of the groups were over it. Now 1 of 7,980 simulated groups is (300 to 50,000 products, 50 to 5,000 page views; at most 0.25 % for one shop and size; `scripts/insights-selftest.php`).

**Passing the check clears nobody:** a real browser can be a bot. What the comparison cannot see:

* **a small walk by browsers that pass the check.** It is caught from about 50 page views on 1,000 products, 70 on 6,000 and 120 to 140 on 50,000 with 1,000 visitors to compare with. With fewer visitors, or where
  hardly any product is more popular than another, it needs more, up to several hundred;
* a group that passes the check and opens the popular pages as often as people do;
* any group while the shop has too few other visitors to compare with;
* a group that does not pass, but was never shown the check, unless it walks.

`analyzer/ownerlabels.py` applies the same rule to the classifier's training window.

**Basket and checkout requests silence no group** (2026.12.32). Until then a group was not suspicious as soon as 1% of its addresses had
opened the basket or checkout, so 2 of 200 scraper addresses sending one request each ended the alert. The share is now only a fact on the
case, with the note that a bot can send those requests. Real customers behind one VPN exit open the home page, search and the same
popular products as often as others, so rules 2 and 4 keep them out; a crowd that opens nothing but a different product each cannot
be told from a scraper by anything the log holds, and does alert.

| 120 VPN addresses on 5 networks, or 200 scraper addresses (synthetic) | before | after |
|---|---|---|
| Scraper, no basket | alert | alert |
| Scraper, 2 addresses send one `cart/add` | country alert lost | alert |
| Scraper, 10% open the basket page | country alert lost | alert |
| Scraper, every address uses the basket or checkout | **no alert** | alert |
| Shoppers: home, category, popular products; 10% basket, or none | none | none |
| Ad campaign to 5 products, 5% basket | none | none |
| Home, search and 2 rare products each; 10% basket | none | none |
| One unique product each and nothing else; no basket | alert | alert |
| One unique product each and nothing else; 10% basket | none | **alert** |
| 3 rare products, basket and checkout each, nothing else | none | **alert** |

The last two are the price: real visitors who look like that now open a case. It only proposes a test-mode rule.

**Already stopped is no case** (2026.12.35). A suspicious group opens no case while **fewer than 20** of its page views in 24 hours got the page
**and** those are **at most 5 %** of all of them (`GP_GROUPS_LEAK_MAX`, `GP_GROUPS_LEAK_SHARE`, `gp_group_stopped()`); Traffic > Groups and Overview then
say *Already stopped* instead of *Suspicious*. Before, one page view let in was enough for a case, so 437 addresses with 466 page views of
which 465 were stopped opened one every day. Both limits must hold, because each fails alone:

- **5 %** is the limit the panel already uses for "nearly none passed the check" (`GP_READY_PASSED`), so the same traffic is not called stopped in one
  place and getting through in another. It decides for small groups: the smallest suspicious group has 50 page views, where 2 may pass and 3
  open the case.
- **20** decides for large ones, where a share hides a real leak: 5 % of 10,000 page views is 500 catalogue pages a day. 20 is the number from
  which the panel lists page views as a group at all (`GP_GROUPS_MIN`): what gets through is then a group of its own.

| Page views in 24 h | let in | before | after |
|---|---|---|---|
| 466 (the reported group) | 1 (0.2 %) | case | already stopped |
| 466 | 19 (4.1 %) | case | already stopped |
| 466 | 20 (4.3 %) | case | case |
| 55 | 2 (3.6 %) | case | already stopped |
| 55 | 3 (5.5 %) | case | case |
| 10,000 | 19 (0.19 %) | case | already stopped |
| 10,000 | 20 (0.2 %) | case | case |

*Let in* means the visitor got the page: allowed, or a check or block **in monitor mode only**, which stops nobody (until 2026.12.35 such a page
view counted as checked, and a group that was only "checked" in monitor mode opened no case at all). A page that was stopped when opened but
served to a `POST` for the same address counts as let in too. The count is made every 10 minutes over the last 24 hours, so a new leak
opens the case within minutes, and a group stopped by a new rule keeps its case until its earlier page views are a day old. A country group that is
stopped as a whole does not hide one network of it that gets through. Groups that are stopped do not use up one of the 4 cases below.

At most 4 cases (so many groups never mean a flood of alerts). A group that a rule already covers opens none: the rule is switched on and not
expired, in either mode, its action is CAPTCHA or block, it has no path condition, and the guard's own matching takes this User-Agent from
this country and network. A rule with a network condition never covers a whole country group. A **browser-check** rule does not cover
(2026.12.27): a scripted browser passes the check, and a group behind such a rule would be let in with nobody told. Nor does a *log* rule.

**Page visits, not log rows** (2026.12.26). One address opening one product is one visit, whatever else the log holds for it. The check's own
requests (`token_issued`, `nonce_bad`, `nonce_replay`, `pow_bad`, `mint_limited`) are left out of groups, shares and page counts: they are
not page views, and the guard writes them before the GeoIP lookup. The check page and the served page of one product are one visit; the AJAX
calls a page makes (`aj` in the log, a POST, or an OpenCart route that names a method such as `product/product/review`) add nothing. Calls
count only when the pages are missing: more products called for than opened, or no page at all.

**Networks and countries.** A row without a network or country is looked up in the compiled GeoIP files by the background job. An address
that is still unknown is listed as *network unknown*, never called one network and never a case.

The **main country** (it has no country groups; `gp_main_country`, `ownerlabels.automatic_main_country`) is the one set in
`analyzer.main_country`, which always wins, for the panel and the analyzer. Left empty, it is the country that brings the most different
**small networks** (IPv4 /24, IPv6 /48) on a **typical day**: the median (the lower one) of the daily counts over the days of the last 7
(UTC), then their sum. Only served page views count. The User-Agent and the basket are not looked at, because they cost nothing to fake
(2026.12.32: it was the most basket users, then the most User-Agents, and one address could take either over). Many addresses of one network
count once, and a burst on one or two days moves no median. **The limits:** someone who sends more networks than the site's own visitors
bring, on most days of a week, moves it; so does a one-day burst while the index holds one day only; and a country whose customers share few
addresses (mobile carriers) is counted low. Set the country to be safe from all three.

For every other country, one exact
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
every visitor to a different product. A scraper that also opens the home page or other non-shop pages for over a tenth of its visits is not
caught either. That is why a case only proposes:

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
| Ready | at least 20 matches; automation is shown; at most a few possible customers | Activate it; *Keep testing* when there is any possible customer |
| May stop people | **a confirmed customer among what it matched**, or 5 % or more of the matches had passed the check, or at least 3 possible customers who are at least 5 % of the visitors matched | Keep testing |
| Not known | no sign either way, no search index, or the payment marks are not all read yet | Keep testing |
| Too few | under 20 matches | Keep testing |

**Automation is shown** when the JS challenge was shown to at least 10 of the visitors it matched, they are at least 80% of them and under
5% passed; or when at least 80% of its scored requests are at 30 or more; or when at least 80% of its requests come from visitors that
flooded the basket. A **possible customer** (2026.12.32) is a visitor that was served the basket or checkout, scored under 30, did not
ignore 10 checks and did not flood. They are counted on their own, and because a bot can send those requests, one or two of them no longer
block *Ready*: from 3 who are also 5 % of the visitors matched (`GP_READY_POSSIBLE_MIN`, `GP_READY_POSSIBLE`) the rule looks like it
matches ordinary traffic. Below that the case, Rules, `view=details` and the export carry a warning that real customers may be among them.
A visitor without a cookie who was never asked for one (the check
off or in monitor mode) counts for nothing: that is true of every real visitor too.

**Confirmed customers** (2026.12.35). When the shop marks its verified payments (`gv_confirm_customer()`,
[docs/16](../16-ORDER-CONFIRMATION.md)), a rule or blocklist in monitor mode that matched **one** such customer in the last 7 days is never *Ready*, whatever
else speaks for automation: activating it would stop somebody who has paid. The case (*Monitored rule matched a customer*, *Keep monitoring*
preselected), `view=details` and the rule editor name them: the device id, or the address when the mark has none, the browser, the number of
matches, and a link to their requests in Traffic. The ten with the most matches are named, all are counted. A visitor is recognised as
everywhere else (`panel/confirm.php`: by device id for 30 days after a payment, without one by address and browser within 24 hours of it),
and every matched request is looked at, not a sample. A confirmed customer is not counted as a possible one as well. The count is made every
10 minutes, so a customer matched since the last one is not in it yet. While old payment marks are still being read (the first run on a big log), the answer is *Not known*. For an
active rule nothing changes: one that stops a confirmed customer has its own case. The export holds only their number (`confirmed_customers`).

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
