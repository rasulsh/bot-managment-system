# Autopilot

Autopilot (2026.12.36) decides, acts, checks itself and undoes its own mistakes, so that you do not have to read an alert, block an address or
write a rule for the common cases. It is one setting and one page: **Autopilot** in the panel's menu.

| Setting | What it does |
|---|---|
| **Off** | Decides nothing. What it did before stays in force until it ends, and is still undone when it turns out to be wrong |
| **Preview** (after the update) | Acts on nothing. The page shows what it would have done over the **last 7 days**, to how many visitors, and how many of them passed a check, used the basket or paid |
| **On** | Acts on its own |

It runs in the existing search index job (`scripts/logindex-cron.sh`). It uses only what the guard already has: temporary overrides and rules with an
expiry. The guard itself does not change, and nothing is added to a request.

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
* **A scraper that solves the CAPTCHA** (a person, a paid service) gets 7 quiet days per solve. With two or more CAPTCHA types in use decision 4 then gives it the next one. If two or more of an address's visitors solve it and they are 20 % or more, Autopilot takes them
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
* **Turn off and remove everything** switches Autopilot off and removes all it made. When Redis does not answer, the rules go at once, and the overrides as soon as it is back; the page says so.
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
| **The higher of the two, week 7 x the busiest day** | 84 / 196 | 0 / 1 / 0 | 174 / 406 | 0 / 1 / 0 to 4 |

The bots it no longer meets are slow scrapers that read 200 to 250 pages in the week (over the old weekly limit, under the new one). The numbers move by a few from run to run.

### Who sees a second CAPTCHA (2026.12.40)

`scripts/autopilot-next-selftest.php` plays 25 days of a shop with three types in use (shapes, text, Turnstile), 18 of them with Autopilot on. **Everybody** is asked for the shapes on product pages, so everybody has solved one: the hardest case for people. 187,000 requests, limit 87 pages a day and 203 a week:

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
