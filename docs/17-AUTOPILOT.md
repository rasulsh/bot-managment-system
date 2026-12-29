# Autopilot

Autopilot (2026.12.36) decides, acts, checks itself and undoes its own mistakes, so that you do not have to read an alert, block an address or
write a rule for the common cases. It is one setting and one page: **Autopilot** in the panel's menu.

| Setting | What it does |
|---|---|
| **Off** | Decides nothing. What it did before stays in force until it ends, and is still undone when it turns out to be wrong |
| **Preview** (after the update) | Acts on nothing. The page shows what it would have done over the **last 7 days**, to how many visitors, and how many of them passed a check, used the basket or paid |
| **On** | Acts on its own |

It runs in the existing search index job (`scripts/logindex-cron.sh`). It uses only what the guard already has: temporary overrides and rules with an
expiry. For these four decisions the guard itself does not change, and nothing is added to a request. The [reading allowance](#the-reading-allowance-20261242), on the same page, is a part of the guard.

## The four decisions

They are made about every 10 minutes, over the last 24 hours, with the numbers at the top of `panel/autopilot.php`.

**1. Stubborn address.** An address that was shown the check at least 200 times, in at least 3 different hours, and where nobody passed it: no
request held a valid token. It gets a **CAPTCHA for 24 hours**, renewed while it goes on. It gets a **block instead** only when both are true:

* the network is **known to be a data centre**, and
* nobody passed the check from that address in the last 7 days (a VPN, an office).

So a mobile network, a home network and **a network whose kind is not known** always get the CAPTCHA. The reason: a block cannot find out that it is wrong. A new customer has no
token, and a blocked one cannot get one, so nothing would ever show that people use the address. A CAPTCHA lets them in, and undoes itself when enough of them solve it.

The kinds come from `geo/asn-kinds.txt`, one network per line: `AS number,kind,short name`, with the kinds `mobile`, `home` and `datacentre`. It starts with the large hosting companies, the
Iranian mobile networks and the large Iranian internet providers; a file that was there before 2026.12.36 gets the new ones added once, at its end, and your lines stay as they are. Add a hosting
company there to have its stubborn addresses blocked. When you correct a network that was wrongly a data centre, a block there is not renewed any more: it ends within 24 hours. Without the GeoIP network
database the network of an address is known only when the guard logged it; otherwise it is a CAPTCHA.

What is left: **people behind a data centre address that is already blocked** (a VPN they start to use) who have never been there before cannot open the site until you press *Undo*. If one of them still
has a valid token from elsewhere, the block becomes a CAPTCHA at once.

**2. Suspicious group that gets pages.** The groups of the *Traffic* page that would raise the alert "Suspected scraper": one User-Agent on one network, or in
one foreign country, that reads clearly more different pages than your other visitors do in as many page views, or whose visitors hardly ever pass the check, from 50 addresses
or more ([the rule](redesign/IMPLEMENTATION.md#the-scraper-rule)). With too few other visitors to compare with, nothing is done. It gets a **CAPTCHA rule** for exactly that User-Agent and network or country, for
7 days, renewed while it matches. The rule is placed before your rules that would let the group through and are in monitor mode. When one of your *enforced* rules
answers these requests first, no rule is made and the alert stays.

**3. Heavy reader that passes the check.** A device that opened far more different product pages than real people do. The limit is **three times** what your
own busiest people read, for a day and for a week. They are measured in two ways:

* **confirmed customers** ([order confirmation](16-ORDER-CONFIRMATION.md)) of the last 30 days, when there are at least 30: their 99th percentile;
* **likely people**, when there are at least 30: visitors with a valid token who were served the checkout, had a low score and did not flood the basket, the devices you labelled human, and the confirmed
  customers: their 95th percentile.

**The higher limit of the two counts until there are 300 confirmed customers** (2026.12.38); from then on they alone give it. Of 30 people the 99th percentile is only the busiest one, so the limit used to
drop on the day the 30th customer was confirmed. With fewer than 30 of both, the limit is not known and this decision does nothing. There is no fixed number behind it.

**The week's limit is never less than seven of the busiest days** (2026.12.38), so that a customer who comes back every day does not meet it. With 17 products on the busiest day and 22 in the busiest week it is
51 a day and 119 a week; it was 66 a week, about 9 a day.

**Your cap** (2026.12.43, `allowance.free_products`, 60; 0 = none): the day's limit is the smaller of the measured one and the cap, and the week's limit at most seven times the cap. It is the cap of the reading allowance's free part, and it holds for decision 4 and for scrapers that drop their cookies as well.
A changed cap counts with the next run. The price in the simulation: a family behind one address whose visits did not overlap that day and that read 68 products together was over it, and would get one CAPTCHA. Without enough people to measure, the cap alone does nothing.

**On whom it was measured** (2026.12.43): the card *Reading allowance* says how many confirmed customers and how many likely people were measured, what 99 % (95 %) of them read at most on their busiest day, how many read more, what the busiest one read, and the same number as it was counted until 2026.12.41.
Under 100 confirmed customers the 99th percentile is one person: the busiest. **The count changed in 2026.12.42:** products a device opened and other products its pages or scripts loaded are now added up; before, only the larger of the two numbers counted. For the same people the result is at most twice as high. Page views inside an app were counted in full before, too.
A limit that more than doubled therefore also has another cause: other people are measured (customers who paid since then, or the likely people giving the higher number).

The action is a **CAPTCHA only**, on that device, for 7 days. One solve ends it, and the device is left alone for 7 days. The weekly limit is for a slow
scraper that stays under the day's limit every day. One that reads less than seven busy days in a week is not caught by it.

### When a scraper drops its cookies

A new cookie is a new device with nothing read yet. So Autopilot also looks at one browser (User-Agent) on one address: when 3 or more cookies there
follow **one after another** (they hardly overlap in time), nearly every product page was opened only once (80 %), and together they are over the limit, they are one reader.
The **address** gets a CAPTCHA for 24 hours, renewed while it goes on. People who share an address do both: their visits overlap, and they meet on the popular products.

What it cannot do:

* **On a mobile address nothing is done for this.** Too many people can be behind it. Each cookie there is judged alone, so a scraper that changes it before the
  limit goes on. The page lists the address under *Left alone on purpose*.
* **A scraper that changes its address with every cookie** is seen only when it is a group (decision 2).
* **A scraper that solves the CAPTCHA** (a person, a paid service) gets 7 quiet days per solve from these decisions. The [reading allowance](#the-reading-allowance-20261242) is the answer to that. With two or more CAPTCHA types in use decision 4 then gives it the next one. If two or more of an address's visitors solve it and they are 20 % or more, Autopilot takes them
  for people, undoes the action and does not repeat it for 30 days. That is on purpose: it would rather miss a bot than keep asking people. You see it in the alert, and can block by hand.

**4. Solved a CAPTCHA and carried on** (2026.12.40). A device, an address or a group that solved a CAPTCHA and then, after that solve, still read more different product pages than the limit of decision 3, on one day or in the week. It gets the **next CAPTCHA
type**: the first one in the order of the [CAPTCHA types](09-ADMIN-PANEL.md#captcha-types-20261239) page that is in use and that it has not solved in the last 30 days. For an outside service it also gets what takes its place when that does not load: a strong puzzle it has not solved, or
*try again later*. That is the choice of the button *Give it another CAPTCHA*.

| Who | What it gets | For how long |
|---|---|---|
| A device | A temporary override | 7 days, or until it solves the type |
| One browser on an address that drops its cookies (never on a mobile address) | An override for the address | 24 hours, renewed while it goes on |
| A group: one browser on one network or in one country | A rule, before your CAPTCHA, browser check and log rules that act on it, never before a block rule | 7 days, renewed while it goes on |

* **It needs two types in use.** With one, the page says so and nothing is done.
* **Who solves the second type is left alone for 7 days**, whatever they read. Only then can a third one follow: never two more within 7 days for one device.
* **No type left:** the page names the client under the setting, one alert says so, and nothing more is done. **It is never blocked for this**, and the first decision does not block an address where a CAPTCHA was solved in the last 30 days.
* **A group gets a rule only when the rule does not meet others.** Its devices that carried on are at least half of all the devices with that browser on that network, or it is a suspicious group that reads clearly more different pages than your other visitors do. No confirmed
  customer may have that browser there. Otherwise each device gets its own override. Many devices that only together read a lot are left alone: people do that.
* An own CAPTCHA of any type that is in force for the same client is replaced. A rule or an override of yours that asks for a type the client has not solved stays, and Autopilot adds nothing.
* A confirmed customer that meets it undoes it, and it is not repeated for 30 days, like *Undo*. When a real share of an address or a group solves the type, it ends and is not counted as a mistake: that is the scraper that learned this one too, or people. They have 7 quiet days.

## The reading allowance (2026.12.42)

Some price scrapers run on a personal computer with a real browser on home internet, and a person solves the CAPTCHA for them. A harder CAPTCHA does not help. So **a solve buys pages, not days**. It is a
setting of its own (*Off* / *Preview* / *On*, on the Autopilot page) and starts in Preview. *Turn off and remove everything* covers it.

**What is counted.** DIFFERENT product pages and DIFFERENT listing pages (category, search, brand, special offers) per client and day, as two numbers. Every served request whose **address** is a full
product or listing page counts, whatever its headers and (since 2026.12.43) its method say: a script reads the same prices with `fetch()` or a POST. Only HEAD does not count: it has no page. Requests with an address of their own (`product/product/review`, `product/question/question_list`, `common/cart/info`, autocomplete) never
count, and a page that was already opened today is free, also after the stop. A listing's next page is another page; another order of the same list is not.

| Step | What a client meets |
|---|---|
| **The free part** | Nothing. For product pages it is the day's limit of decision 3; for listing pages it is measured in the same way. Never more than your cap: `allowance.free_products` (60) and `allowance.free_listings` (0 = no cap) With too few people to measure, nothing is done for that kind of page |
| **Over it** | A CAPTCHA. The first solve of the day buys 60 more product pages and 60 more listing pages, the second 50, the third 40 (settings) |
| **All solves used** | A polite Persian page (429, `Retry-After` until midnight, your contact text) until the next day, for the kind of page that is used up |

**A script over the allowance** (`fetch()`, AJAX, any request that does not ask for a page) gets a short refusal without the page: 403 (`READ_ASK` with `CAPT_NEEDED`) while a CAPTCHA would help, 429 after the stop. The next real page view of a new page shows the CAPTCHA.
If your site itself loads product or listing pages by script (more products, quick view, prefetch), they count too: Preview shows how many were served in the last 7 days, to how many visitors, and the most common addresses; how many were refused (blocked, or sent to a check) stands apart as one number, and bots are in neither. Look there before you choose *On*.

**POST and every other method but HEAD** (2026.12.43): the shop answers them with the page, so on a full product or listing address they are treated like a GET. They need a valid token, they count, and over the allowance they get the short refusal. Without a valid token the answer is the same short 403 (`CAPT_NEEDED`), never the check page, which would lose the body.
This is so only while the allowance is *On* and only for those addresses. Payment callbacks (also with a product in the address), exempt paths and parameters, "add to basket", reviews, questions, login, the APIs and every other POST stay as they are. Preview shows how many such requests there were in 7 days: methods, visitors, how many without a token, and the most common addresses.

**`/index.php/product/<name>`** (2026.12.43) is the same page as `/product/<name>`. OpenCart 4.0.0.0 to 4.0.2.3 opens the product for it behind nginx with the usual rule: all of the path becomes `_route_`, and those versions pass over a word they do not know. Behind Apache with OpenCart's own `.htaccess` it opens the home page, and OpenCart 2, 3 and 4.1 say "not found"; counting it there does no harm. `/index.php/pay/callback` is not touched.

Home, basket, checkout, payment, account, callbacks, the APIs and the AJAX requests with an address of their own stay open. This stop is the one case in which something is refused for reading alone.

**One client is** the device, and also **one browser on one address**, so new cookies or a private window give no new allowance. The stricter of the two counts. On a mobile network, on a network that is not known, and where the visits of that browser
overlap on one of the last 7 days (the test of *When a scraper drops its cookies*), only the device counts.

**A shared address** (home or office, where those visits overlap) can also be several browser profiles of one bot. So the devices that are **new today** share a pool there of different pages: 5 times the free part (`allowance.pool`), for product pages and again for listing pages. It
holds what they read for free, not what a solve bought. When it is used up, a new device has no free part: it gets a CAPTCHA at its first product or listing page, and that solve buys the first package. One that was in the middle of its free part keeps what it read and is asked for the next page. Nobody is stopped because of the pool. A device known from an earlier day keeps its own free part. The pool belongs to one
browser on that address, like everything counted by address. Mobile networks have none.

**How it knows that a device is new:** the token says when it was issued, and its HMAC signature covers the device id and that date. Issued before today: known. A client cannot write an older date or another id without the secret of your installation; a new cookie is always of today. When a known device solves a CAPTCHA
its new token is of today, so the guard writes down in the same moment that it was known. A person whose token ended (after 7 days, `token_ttl`) or who cleared the cookies is new. What a client can do is wait: a profile made yesterday is known today (see the limits below). The preview has no tokens; there a device is new when the log has nothing of it before that day.

**A price watcher** opens the same products again on several days without buying: **20 or more of the same products on 3 or more of the last 7 days**, and they are at least half of what it opens on those days. The 20 becomes more when your own people do more:
it is never under three times what the busiest of them (99 % of the customers, 95 % of the likely people) do, and with fewer than 30 people nobody is called a watcher. The page shows both numbers, and how many of ALL your visitors came back to 5, 10 and 20 of the same products. In the simulation below people come back to 4 to 13, the smallest watcher to 50. "Without buying" means without a confirmed payment. Only a watcher gets the small allowance: 10 product and 10 listing pages a day, and a solve buys it
nothing. The page shows the evidence: how many of the same products, on which days. It is forgotten 30 days after it was last seen.

**Exempt:** confirmed customers (from about a minute after the payment, for 30 days; the browser on the address they paid from for 7 days), what you labelled human, staff, verified crawlers, the bypass list, allowlists and allow overrides, and for 30 days a client
you pressed *Undo* for. Using the basket or solving a CAPTCHA is no exemption: bots do both.

**`captcha.device_budget`:** while the allowance is on, each of the day's three solves lifts the hourly and the daily limit of the device by one more hour's (day's) worth. After that the limit holds. With the allowance Off or in Preview it is as before.

**Many tabs.** An address is shown at most `captcha.ip_budget` CAPTCHAs in 15 minutes (10). Whoever opens twenty tabs at the moment the free part ends gets ten CAPTCHAs and in the other tabs a page that says: answer in one of them, then open this one again. Since 2026.12.46 it also says how long to wait and shows the support message (`strings.sc_help`).

**Preview** plays the rules over the page views of the last 7 days, day by day, as if everybody solved every CAPTCHA, and lists whom it would have asked and stopped, with basket and payment, and a CSV. It also lists the shared and mobile addresses with the most different pages in a day: cookies, how many of them new, pages, solves.

**How it works.** The minute job (`panel/allowance.php`) measures, finds the watchers and publishes one Redis hash, `gv:alc` (at most 20,000 clients, about 80 bytes each; it ends by itself after two days). The guard (`guard/allowance.php`, loaded only while the setting is
On) reads it in the pipeline it sends anyway and writes the page down in its counter pipeline: **no extra round trip** for a page view. A solve costs one, and so does a page that the rate limit refuses. With Redis down, or nothing published, nobody is counted, asked or stopped. The sets
of a day end one hour after midnight.

### What it does to whom

`scripts/allowance-selftest.php` plays 14 days of a made-up shop, the last 4 with the allowance on, with the guard's own functions against a real Redis. One customer in 40 reads 37 products and 45 listing pages there, so the measured numbers are those of a real shop: 111 product and 135 listing pages. With the default cap the free part is **60 product and 135 listing pages**; the last column is the same shop without the cap (`--cap 0`), 111 and 135.

| Client | Clients | Product pages a day (most) | Solves a day (most) | Asked | Stopped | Without the cap: pages, solves, asked, stopped |
|---|---|---|---|---|---|---|
| Customers who pay | 420 | 9.6 (37) | 0 | 0 | 0 | the same |
| **Customers who read 60 and 170, then pay** | 2 | 104 (150) | 1 (2) | 1 | 0 | 104 (150), 0.5 (1), 1, 0 |
| Visitors who do not buy | 160 | 7.9 (14) | 0 | 0 | 0 | the same |
| **Heavy readers who never pay** | 12 | 129.5 (208) | 1.8 (3) | 11 | 0 | 129.5 (208), 0.9 (2), 8, 0 |
| A family of 5, one address, same phones | 5 | 18.8 (24) | 0 | 0 | 0 | the same |
| An office of 30, one address, same PCs | 30 | 9.2 (15) | 0 | 0 | 0 | the same |
| An office of 30, same PCs, all new that day | 30 | 7.8 (13) | 0 | 0 | 0 | the same |
| **An office of 100, same PCs, all new that day** | 100 | 7.7 (15) | 0.5 (1) | 61 | 0 | 7.9 (15), 0.1 (1), 20, 0 |
| 200 people on one mobile address | 200 | 8 (15) | 0 | 0 | 0 | the same |
| Returning, the same 4 to 13 products daily | 10 | 8.5 (13) | 0 | 0 | 0 | the same |
| **The real case: 100 requests in 6 min 41 s** | 1 | 29 | 0 | 0 | 0 | the same |
| **The same for two hours, does not pay** | 1 | 210 | 3 | 1 | 1 | 261, 3, 1, 1 |
| The same for two hours, pays after 20 min | 1 | 522 | 1 | 1 | 0 | 522, 0, 0, 0 |
| Bot: solves all, one browser | 1 | 210 | 3 | 1 | 1 | 261, 3, 1, 1 |
| Bot: solves all, new cookies every 40 pages | 1 | 210 | 3 | 1 | 1 | 261, 3, 1, 1 |
| **Bot: solves all, new cookies and address every 40** | 1 | 1,296 | 0 | 0 | 0 | the same |
| Bot: solves all, new cookies and address every 200 | 1 | 1,296 | 20.8 (21) | 1 | 0 | 1,296, 13 (14), 1, 0 |
| **Bot: solves all, reads through fetch()** | 1 | 210 | 3 | 1 | 1 | 261, 3, 1, 1 |
| Bot: solves all, asks with POST | 1 | 210 | 3 | 1 | 1 | 261, 3, 1, 1 |
| Bot: 5 profiles at once, new, solves all | 1 | 984 | 14 | 1 | 1 | 1,188, 13, 1, 1 |
| Bot: 20 profiles at once, new, solves all | 1 | 1,292 | 18 | 1 | 0 | 1,294, 18, 1, 0 |
| **Bot: 20 profiles at once, new, solves nothing** | 1 | 300 | 0 | 1 | 0 | 555, 0, 1, 0 |
| Bot: 5 profiles at once, a day old, solves all | 1 | 984 | 14 | 1 | 1 | 1,188, 13, 1, 1 |
| Bot: 20 profiles at once, a day old, solves all | 1 | 1,293 | 18 | 1 | 0 | 1,296, 0, 0, 0 |
| **Bot: 20 profiles at once, a day old, solves nothing** | 1 | 1,080 | 0 | 1 | 0 | 1,296, 0, 0, 0 |
| Bot: price watcher, 50 products a day | 1 | 10 | 0 | 0 | 1 | the same |
| Bot: price watcher, 200 products a day | 1 | 10 | 0 | 0 | 1 | the same |
| Bot: price watcher, 1,000 products a day | 1 | 10 | 0 | 0 | 1 | the same |

The offices "all new that day" and the bots with several profiles start at an address the logs have never seen, and the job runs every 10 minutes, as in real life. In the office of 100 the pool of 300 products ended during the morning; from then on each newcomer solved one CAPTCHA, 61 of the 100, and nobody two. If you know such an office among
your customers, raise `allowance.pool` or put its address on an allowlist.

**What the cap costs and gives.** One browser gets 210 products a day instead of 261, 20 new profiles that solve nothing 300 instead of 555, 20 profiles made a day before still 1,080 instead of 1,296. Of the people who never pay, 11 of the 12 heavy readers are asked instead of 8, and more newcomers of the office of 100 (61 instead of 20; the pool is five free parts).

The visitor of the real case for two hours at that speed, without paying: a CAPTCHA after 14, 27 and 38 minutes (60, 120 and 170 products), and the stop after 47 minutes and 210 products. The basket and the checkout stay open, and a payment ends it within about a minute.
If you do not want that, raise `allowance.buy1` to `buy3`, or press *Undo*.

**Memory:** 370 bytes of Redis for a client with 8 product and 3 listing pages, 1.7 kB at the end of the allowance, and each client is counted twice (device, browser on its address): 7 MB for 10,000 clients a day. **Job:** 7 to 9 s every 10 minutes for an index of one million requests
(`scripts/autopilot-bench.php`), nearly nothing in the minutes between.

### What a determined scraper can still do

* **Change its home address together with its cookies** before the free part ends. That is a new client each time.
* **Make its browser profiles a day before.** At a shared address a device of an earlier day has its own free part: 20 such profiles read 1,080 products without one solve, 100 would read five times as many. The list of shared addresses shows it (many cookies, hardly a page twice).
* **Write a word before the address**, on OpenCart 4.0.0.0 to 4.0.2.3: `/x/product/<name>` opens the product there, on Apache and nginx, because the shop passes over `x`. It is not counted, on purpose: a rule "product anywhere in the path" would also meet callbacks like `/pay/product/5`. OpenCart 2 was not tried here: open one on your shop; when it says "not found", this does not concern you.
* **Work on a mobile network**: a new cookie is a new free part there. The same with another User-Agent, at any address (each browser on a shared address has a pool of its own).
* **Solve for each profile**: at one home address 5 profiles with a person who solves 14 CAPTCHAs read 984 products a day, 20 profiles with 18 solves nearly all the 1,296 they wanted. A solve is worth 60 pages, not a day.
* **Buy something cheap**: a confirmed customer is exempt for 30 days.
* **Watch prices only on listing pages**, or a different set of products every day: that is no price watcher. The listing number still holds.
* Product addresses directly under the root, with no section before them, are not recognised as product pages; the page view itself then counts nowhere.
* Two tabs that open in the same instant can both be served when one page is left: the count is read before it is written.

## Who is never touched

* **Verified crawlers**, and anything that uses the name of a crawler the guard knows how to verify (Google, Bing, Meta, ClaudeBot, GPTBot, OAI-SearchBot,
  PerplexityBot, the link previews, and what you added in Settings) and has not been found out as fake.
* The bypass list, the enforced allowlists, an allow override, what you labelled human, and the server itself.
* Staff.
* Confirmed customers: their devices, the address they paid from in the last 7 days, and a group (User-Agent and network) one of them belongs to.

**It never changes a rule, a list or an override of yours.** Where you have an override, Autopilot sets none. When you edit a rule it made, or change the time of an
override it made, it is yours from then on: Autopilot leaves it alone, also when you press *Turn off and remove everything*. (Moving rules up and down does not count as an edit.)

## Download CSV

*What it would have done*, *In force now* and *Ended* each have a **Download CSV** button, for administrators only. The file holds every row (the page shows the first 100) and every column, also those the page
leaves out: the reason in numbers, the percentages behind it, and how many visitors passed a check, used the basket and paid. A text that a spreadsheet would run as a formula (it starts with `=`, `+`, `-` or `@`)
gets an apostrophe in front.

A solved CAPTCHA leaves a client alone, but for decision 4. When a rule or a temporary override asks that client for one CAPTCHA type by name (2026.12.39), only a solve of that type counts.

## Limits and undoing

* **At most 50 new actions a day.** Then it stops for the day and raises one alert.
* Every 2 minutes it looks at what its actions have met. It **undoes** an action when a confirmed customer was among those it met, or when a real share solved the CAPTCHA: at least 20 %, and at least 2
  visitors of an address or 3 of a rule. An undone action is **not repeated for 30 days**, and there is one alert that names how many were undone.
* A block that meets a visitor with a valid token becomes a CAPTCHA at once.
* **Undo** on the page does the same by hand, for one action.
* **Turn off and remove everything** switches Autopilot and the reading allowance off and removes all they made. When Redis does not answer, the rules go at once, and the overrides as soon as it is back; the page says so.
* **Redis down:** nothing is forgotten and nothing is taken for removed. After a restart that lost the overrides, Autopilot sets its own again, for the time they had left.

## Alerts and labels

What Autopilot handled raises **no alert and asks nothing**. The alerts about suspicious groups, CAPTCHAs nobody solves and wrongly stopped visitors stay when they are not about its actions, in Preview
and Off, and when its job has not run for an hour.

You no longer have to label for the bot classifier. An action that stood for a day while its visitors went on and never solved the CAPTCHA labels them **bots**; the visitors who solved it in an action that was undone, and a device you
pressed *Undo* for, are labelled **human**, and that action's bot labels are taken back. They are stored in `analyzer/.autopilot-labels.json`, apart from your own labels, which always win. The Models page counts them as *Autopilot*.

## Files

| File | What |
|---|---|
| `autopilot.json` in the panel's data directory | The setting, what is in force, what ended in the last 30 days. Missing means Preview |
| `autopilot-preview.json` there | The preview, day by day |
| `analyzer/.autopilot-labels.json` | The labels (at most 5,000, for 60 days) |
| `allowance.json` in the panel's data directory | The reading allowance: the measured numbers, price watchers, who was set free, the preview |

Every action is in the audit log with the actor `autopilot`.

## Measured

`scripts/autopilot-selftest.php` plays a week of logs of a shop and then 40 hours with Autopilot on, in which every request is answered from what it has set. Of 107,000 requests:

| Decision | Actions | Bots caught (addresses) | People touched | Undone |
|---|---|---|---|---|
| Stubborn address | 9 | 9 | 9 (two behind a home address, four new people without a token at a home provider and on an unknown network, three in an office), all sharing it with a bot | 4 |
| Suspicious group | 3 | 150 | 11 or so from an advertisement in one app, 1 customer who paid after the CAPTCHA | 2 |
| Heavy reader | 5 | 4 | 1, who really reads that much: one CAPTCHA, then left alone | 0 |

Nobody was touched among twelve customers behind one mobile address, eight people on a VPN exit a bot also uses, 70 heavy shoppers of a sale day, and 97 customers with a payment before. This is a simulation, not your shop: look at Preview first.

How many of that shop's devices each way to set the heavy reader limit meets, in its last week. "Daily customers" are 200 made-up ones who come back on all seven days, each day like the busiest day of somebody
from the busiest tenth of the shop's people:

| Limit | On an ordinary day: a day / a week | People / bots / daily customers met | After a sale day: a day / a week | People / bots / daily customers met |
|---|---|---|---|---|
| Confirmed customers only, week 3 x (until 2026.12.37) | 84 / 165 | 0 / 2 / 30 | 174 / 174 | 0 / 3 / 200 |
| Likely people only, week 3 x (until 2026.12.37) | 78 / 111 | 0 / 2 / 200 | 159 / 162 | 0 / 3 / 200 |
| The higher of the two, week 3 x | 84 / 165 | 0 / 2 / 30 | 174 / 174 | 0 / 3 / 200 |
| **The higher of the two, week 7 x the busiest day** (without the cap) | 84 / 196 | 0 / 1 / 0 | 174 / 406 | 0 / 1 / 0 to 4 |

The bots it no longer meets are slow scrapers that read 200 to 250 pages in the week (over the old weekly limit, under the new one). The numbers move by a few from run to run.

### Who sees a second CAPTCHA (2026.12.40)

`scripts/autopilot-next-selftest.php` plays 25 days of a shop with three types in use (shapes, text, Turnstile), 18 of them with Autopilot on. **Everybody** is asked for the shapes on product pages, so everybody has solved one: the hardest case for people. 187,000 requests, limit 60 pages a day (the cap; 84 measured) and 196 a week:

| Who | How many | Saw a second type | Saw a third, 7.1 days later or more |
|---|---|---|---|
| Customers who paid | 400 | 0 | 0 |
| Customers who paid and then read 100 to 180 pages a day | 3 | 0 | 0 |
| Visitors who never paid, 1 to 14 pages a visit | 160 | 0 | 0 |
| One person with a new cookie on each of 25 visits | 25 devices | 0 | 0 |
| Family behind one address | 6 | 0 | 0 |
| **Heavy readers who never paid**, 110 to 215 pages a day | 11 | **11** | **10** |

So 11 of 605 people (1.8 %) saw a second type, all of them made to read more than any customer day after day. All 11 solved it and went on. After the third type they are left alone, because none is left.

| Scraper | Pages it still got on the last day |
|---|---|
| Solves one type (a device; a group of 6) | 0; 0 |
| Solves two types (a device; a group of 6) | 0; 0 |
| Solves all three (a device; a group of 6) | 432; 868: all it asked for. Named on the page, not blocked |
| Solves one type and drops its cookies, on a home address | 58 of about 450 |
| The same on a mobile address | 452: not touched |

This is a simulation, not your shop, and Turnstile was simulated too: look at Preview first.

Job time with 2 million requests in the index, 490,000 of them in the last 24 hours (`scripts/autopilot-bench.php`): deciding 4.4 s every 10 minutes, checking 350 actions 0.4 s, the preview 4 to 6 s in each of its first 7 runs.
