# Changelog

Newest first. Each entry is one version, written as `## <version>` (the same string as the `VERSION` file).
The Update page of the panel shows the entries between the installed version and the one in the ZIP.
Older history and upgrade steps: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.12.46

**When a customer cannot solve the CAPTCHA:** a page they can read, a way to reach you, and a list that shows you who they are. Requests that never meet a CAPTCHA get the same answer and the same log row as before.

- **Too many CAPTCHA pages (`captcha.ip_budget`):** a page view gets a small page in the visitor's language in place of "429 Too Many Requests": too many attempts, how many minutes to wait, and your support message. The status stays 429, `Retry-After` is the real time left. Scripts and POSTs keep the short text. No image and no key written; the time left is one more read in the round trip that was already made.
- **The support message** (`strings.sc_help`) is on every CAPTCHA page, classic and the outside services included, and can be set in either mode. A telephone number keeps its order inside a Persian sentence.
- **Too many tabs under the reading allowance:** that page has the time left and the support message too.
- **CAPTCHA types page, new list** *Tried the CAPTCHA and could not solve it*: 7 days, at least 3 wrong or failed answers and no solve afterwards, with what asked for the CAPTCHA and an *Undo* or *Allow for 7 days* button where one exists. Those with a basket, or with a normal browser session before their first CAPTCHA, are marked as possible customers and counted in one line on the Overview. A normal session has at most as many product pages on one day as people read; for somebody the reading allowance or Autopilot asked because of their reading, as many as all solves of a day allow. A price watcher is never one. Answers are logged without a device, so they are joined by IP address and User-Agent. Nothing is decided from the list: a bot with a text reader gives wrong answers too.
- **Test:** the simulated app that loads the page again on an HTTP error is counted before it stops reloading; the check failed by chance.

## 2026.12.45

**The browser check inside Android apps: find out why so many visitors there never pass it.** For page views that carry an app's package name (`X-Requested-With`). Every other request gets the same answer and the same log row as before.

- **The log names the app:** `app` in the row, in the search index, in the view `log` and in the schema of the Queries section. Information only: nothing decides on it.
- **A measured test of the status code.** The suspicion: an app shows an error page of its own, or loads the page again, when a page comes with HTTP 503, and the check never finishes. A simulated WebView behaves exactly like that; real visitors have to show it. New setting *JS challenge inside Android apps: HTTP status* (`challenge.app_status`): **`test`** (default) sends the check page with 200 to half of these visitors and with 503 to the other half; `200` and `503` fix it. A visitor stays in one half. The page, its checks and its no-store headers are the same, and the CAPTCHA page follows the setting. Everybody else and all crawlers keep 503.
- **How far the check got:** the page sends one mark when its script starts and one from `<noscript>`. At most one of each per page and 30 per visitor in ten minutes, as lines of their own act. They give no token, do not load the shop, and count in no limit, score, model or visitor number.
- **CAPTCHA types page, new table** *JS challenge inside Android apps*: app, asked, script started, no JavaScript, passed, never passed, and the pass rate with 200 and with 503. Visitors that also asked for addresses only scanners try are left out and counted. Under 100 visitors in a half it says there are too few to compare.
- **What it cannot do:** a WebView with JavaScript switched off cannot pass a JavaScript check with any status. The table shows how many there are.

## 2026.12.44

**Queries on the Export page:** paste the SQL queries your reviewer sent, press *Run*, send back one file. Nothing changes for visitors.

- **One text box**, queries separated by `-- name: <title>`. *Run* shows the result on the page, *Download* gives one `.txt`, *Copy the schema* gives the reviewer the tables, columns, days and row counts. *Daily report* runs a ready set of queries.
- **The data:** the search index, a view `log`, and a table `panel` with what the panel knows (Autopilot, reading allowance, groups, cases, rules, settings, jobs, health, audit entries).
- **Read only:** administrators only, one audit entry per run, one `SELECT` per query, checked by SQLite itself. Without a driver that can do this check nothing runs.
- **No web request runs a query.** The worker's cron line starts them within a minute, each in a process that is stopped after 60 seconds. A run takes 5 minutes at most.
- **Limits:** 300 rows per query (setting *Rows per query*), 900 KB per file. What was cut is written there.
- **Always hidden:** secrets, Iranian mobile numbers, and token, key and authority parameters. IP addresses and device ids are shown unless you tick the box. A query can still cut a log value into pieces that no rule recognises: run only queries from somebody you trust (docs/09).

## 2026.12.43

**The browser inside an Android app is a browser, and the reading allowance counts POST and every other method.** The first two points apply whatever the allowance is set to. The others change nothing in the guard while it is Off or in Preview.

- **In-app browsers (Instagram, Telegram and others) see the CAPTCHA page.** Android sends the app's package name as `X-Requested-With`, and the guard took every such page view for AJAX: a customer got a bare 403, or the page without the CAPTCHA. Now a GET that accepts `text/html` is a page view unless the header is `XMLHttpRequest` (any case). The logged `nav` and `aj` follow.
- **Classic mode: a CAPTCHA rule cannot be read past with `fetch()` any more.** Under a CAPTCHA (rule, override, escalation, ignored checks) a request that is no page view gets the short 403 for the full address of a product or listing page, as in strong mode. The site's other AJAX is as before.
- **Score and models:** what this changes for in-app visitors, and for how long old log rows count: docs/10.
- **The free part has a cap:** two settings, at most 60 product pages (new default) and listing pages (0 = no cap). The smaller of the measured number and the cap counts. **Autopilot's heavy readers use the product cap too**, also while the allowance is Off: at most 60 a day and 420 a week.
- **The card says on whom the free part was measured:** confirmed customers and likely people, how many read more, the busiest, and the number as it was counted until 2026.12.41.
- **"Product and listing pages loaded by scripts" counts only what was served.** Refused requests are one separate number, and verified bots are in neither.
- **The same list** shows the page views of in-app browsers that older rows call scripts apart, with the day of the change.

- **POST, PUT, DELETE, PATCH, OPTIONS ... to a full product or listing address** are treated like a GET while the allowance is On: they need a valid token, they count, and over the allowance they get the short refusal. Without a valid token they get a short 403, not a check page that would lose the body. HEAD is as before. Payment callbacks, exempt paths and parameters, "add to basket", reviews, questions, login, the APIs and every other POST stay as they are.
- **Preview shows them:** how many in 7 days, which methods, from how many visitors, how many without a token, and the most common addresses, with a CSV file.
- **`/index.php/product/<name>`** counts as `/product/<name>`: OpenCart 4.0 behind nginx answers it with the product page.
- **The card *Reading allowance*:** on a wide screen its list stood in narrow columns side by side. It is one line under the other again, with shorter texts.
- **What it does not stop,** new in the list: on OpenCart 4.0 a word before the address (`/x/product/<name>`). docs/17.

## 2026.12.42

**The reading allowance: a solved CAPTCHA buys pages, not days.** For scrapers with a real browser on home internet and a person who solves the CAPTCHA. It starts in Preview; until you choose *On* the guard decides as before.

- **Counted:** different product pages and different listing pages per client and day, as two numbers. Every request for the full address of such a page counts, whatever its headers say (`fetch()` too); reviews, questions and basket info never. Over the allowance a script gets a short refusal without the page. The free part is measured from your own customers, as Autopilot's limit is; without enough of them nothing is done.
- **Over it a CAPTCHA**, and each solve of the day buys fewer pages: 60, 50, 40 (settings). **Then a stop until the next day**, only for those pages, with a polite Persian page (429, Retry-After, your contact text). Home, basket, checkout, payment, account and callbacks stay open.
- **New cookies or a private window are no new allowance:** one browser on one address counts as well. Not on mobile networks. Where people's visits overlap (a family, an office, several profiles of one bot) the devices that are new today share five times the free part (`allowance.pool`); after that a new device starts with a CAPTCHA and is never stopped for it.
- **Price watchers** (20 or more of the same products on 3 or more of the last 7 days, without buying) get 10 product pages a day. The page shows how many of the same products, on which days.
- **Exempt:** confirmed customers, staff, verified crawlers, the bypass list, allowlists, allow overrides, and for 30 days whoever you press *Undo* for.
- **The Autopilot page** has a card for it: Off / Preview / On, whom it asked and stopped (or would have, over 7 days, with basket and payment), and CSV files. Preview also shows the product and listing pages that scripts load, and the shared and mobile addresses with the most pages. *Turn off and remove everything* covers it.
- **`captcha.device_budget`:** while the allowance is on, a solve lifts the hourly and daily limits by one more hour's or day's worth, three times a day, no longer without end.
- **The alert "blocks a visitor who may be a customer"** shows how many requests were page views and how many AJAX, how many different products were put in the basket (new log field `bp`), and whether the same products were opened on the days before.
- **Autopilot:** heavy readers and "carried on" count product pages that a script loaded together with the opened ones (before: the larger of the two numbers).
- **Cost:** no extra Redis round trip for a page view, about 400 bytes per client and day, twice. With Redis down everybody gets through.
- **What it does not stop:** a scraper that changes its home address together with its cookies, that uses many browser profiles made a day before, or that asks with POST. A person who reads about 200 products in a day without paying is stopped until the next day. All of it, with numbers: docs/17.

## 2026.12.41

**ARCaptcha no longer sends its answer before the puzzle is solved, and Settings on a phone shows the values under *Set in the panel* again.** In the guard only the script on the ARCaptcha page changes.

- **Settings, *Set in the panel*:** on a phone the values were missing and left a large blank space, the largest for *Known bots*. Each value is now on one line, shortened when it is long. On a desktop a long value also gets the
  free width (it was cut after a few characters).
- **ARCaptcha, "not_solved":** its widget keeps the id of the puzzle in a hidden field from the moment the puzzle opens, also for a visitor it blocks. The page read that field twice a second and sent the id before the
  puzzle was solved, so ARCaptcha refused it. Now only the widget's callback gives the answer; the field is not read.
  This holds for visitors and for *Test the keys*, which went back to the panel as soon as the puzzle appeared.
- **ARCaptcha blocks a visitor:** the page offers the other way at once (after 8 seconds before).
- ***Test the keys*, when a service refuses:** the test page shows what the service replied: the HTTP status and the JSON fields, shortened, without the answer, the site key and the secret key. Only an
  administrator sees it, once; it is not stored or logged. When the service gives no reason, the page says what to check: the CAPTCHA mode, the strictness and the domain.
- **The help of the ARCaptcha keys** recommends the mode with the puzzle only: the smart mode can let a client through without a puzzle.
- **The self-test of the insights** no longer depends on the time of day. It wrote a log file again with other content after the index had read it; the guard's logs only grow, and now the test's do too. The index is unchanged.

## 2026.12.40

**Autopilot gives the next CAPTCHA type by itself, a rule on a path holds for every spelling of it, and a warning for bots nobody can verify.**

- **Autopilot, fourth decision: solved a CAPTCHA and carried on.** A device, an address or a group that solved one type and still reads far more product pages than people do gets the next type it has not
  solved. It is the choice of the button *Give it another CAPTCHA*, with what takes the place of a service that does not load. Off, Preview, On, the 50 actions a day, *Undo* and the self-check are those of the other
  decisions. It needs two types in use.
- **What it never does:** touch a confirmed customer; give two more types within 7 days; block for this. An address where a CAPTCHA was solved in the last 30 days is not blocked by the stubborn address decision either.
- **No type left:** the page names those clients, one alert says so, and nothing more is done.
- **A group gets a rule only when it is a group of its own:** its devices that carried on are at least half of the devices with that browser there, or it reads more different pages than your other visitors do
  (the scraper rule), and no customer has that browser there. Otherwise each device is asked alone.
- **The order of the types is a setting** on the CAPTCHA types page, for the button and for Autopilot.
- **"Solved it and carried on like a bot"** counts more fairly: a type solved in the last 30 days (was 7) is not given again; what a client read before it solved its newest type no longer counts; and cookies used one after another, or a
  group, are measured by the day and by the week like a device (all 7 days were compared with the limit of one day).
- **Rules on a path** also match the other spellings that open the same page: with a rule on `/p`, `//p`, `/P`, `/%70`, `/./p`, `/x/../p`, `/%2570` and the address behind OpenCart's `_route_` parameter. Different
  pages stay different. The spellings were measured on Apache with OpenCart's rewrite rule and MariaDB. For addresses as browsers send them, a rule decides as before, with one exception: a rule written with capital letters or with
  unencoded non-English letters used to match nothing and now matches.
- **`//index.php/pay/callback?route=...` no longer reads as the exempt path `/pay/callback`.** The guard now reads the path of such an address as the web server does.
- **Known bots that nothing can verify:** a name without a reverse-DNS suffix, a network or an IP range list stays "unknown", and an unknown bot gets the pass: whoever writes the name gets in. Settings names these bots next to *Known bots* and
  asks before it saves one, and so does the config file editor. **How the guard treats them is unchanged.**

## 2026.12.39

**Several CAPTCHA types at the same time, and another type for one bot.** When a bot learns to pass one type, give that bot another one; nobody else
notices. With only the present setting in use nothing changes: every response, cookie and Redis command is that of 2026.12.38. No outside service is
switched on by the update.

- **Six types:** classic text, strong shapes and strong text (built in), ARCaptcha, Cloudflare Turnstile and Google reCAPTCHA v2 (outside services). Any
  number can be in use, one is the default. The new page **Settings -> CAPTCHA types** has the switches, the keys, *Try it* for each type and the numbers.
- **The most specific choice wins:** a temporary override on one IP address or device, then an access rule (new field *CAPTCHA type*, only for the
  action CAPTCHA), then the default. A type that is not in use cannot be chosen; when it is switched off later, its rules use the default and the
  panel says so.
- **The pass says which type was solved.** A rule or an override that names a type is satisfied by that type only; one without a type by any valid
  pass, older tokens included. A visitor who needs two types on two pages keeps both. Every pass has the limits of a strong pass: User-Agent, network,
  time and page views.
- **Outside services are asked by this server only after our own checks** (signature, binding, proof of work, single use, limits), for 3 seconds at
  most and five at a time. The answer must be for this site and, with Turnstile, for this very page. Over its quota a service counts as not working,
  also when it says "success" with an error.
- **When a service does not work** visitors get the strong built-in puzzle, never the classic one, and the service is left alone for 5 minutes. A
  browser that only says "it does not load" gets a short pass (15 minutes, 10 page views): one claim gives one pass, and one IP address or device gets
  20 of them an hour, however often it drops its cookies. A person who reads 60 pages an hour solves 6 puzzles.
- **What takes the place of a service** is a choice of the rule: the built-in puzzle of the settings, shapes, text, or *try again later*. A client never gets a
  puzzle it is known to solve: *Give it another CAPTCHA* and an override pick the other one, or *try again later*, and say so.
  One odd reply, or a full queue of calls, gives only that visitor the short pass, because a bot could provoke it.
- **CAPTCHA reachability:** a page to open on each mobile and home network: does each script load, and how fast. It also tests the calls from the server.
- **"Solved it and carried on like a bot":** who solved a CAPTCHA and then opened far more product pages than your customers do, with the type they
  solved and the button *Give it another CAPTCHA*. It prepares a rule or an override; you save it. From then on a solve of the old type is no sign of a
  person for that client, for the panel, Autopilot and the bot classifier.
- **Numbers for each type and each rule:** shown, solved, failed, built-in puzzle instead, median time. CAPTCHA rows of the log carry `cty`, `cfb` and `tt`.
- **Keys are write-only** and in a file of their own (`guard/captcha.keys.php`), protected from updates, never in a log, an export, the audit log or a page.
- **Applebot is a verified crawler** in the default configuration (`applebot`, reverse DNS `.applebot.apple.com`). An install with its own list keeps that list:
  see the upgrade notes.
- **Without curl** the calls to a CAPTCHA service use HTTP/1.1 and read chunked replies, with the code of the IP feeds (now `guard/httpread.php`).
- **The Autopilot self-test** no longer depends on the time of day it is started at.

## 2026.12.38

**The Torob feed works, and Autopilot's preview no longer takes ordinary shoppers for bots.** The guard does not change: every decision, status and
log line is that of 2026.12.37.

- **IP feeds speak HTTP/1.1** (`Connection: close`). `crawler.torob.com` refuses HTTP/1.0 with *426 Upgrade Required*, so the feed failed. Chunked
  answers are decoded, with chunk extensions and trailers. An answer that is cut off, malformed or shorter than its `Content-Length` is a failure,
  never a partial list. All protections stay: the checked address, TLS and host name, the size limit (now for the decoded list and for all that is
  read), the deadline, the redirect rules, no compression. A 426 is explained in the panel, and so is a damaged answer. A refused certificate is now
  reported as such, not as "could not connect".
- **The check for an exposed data directory** was the only other request over HTTP/1.0; it uses HTTP/1.1 too.
- **Suspicious groups are compared with the shop's other visitors** who passed the check, at the same number of page views, instead of with a fixed
  80 % of different pages. That share depends on the size of the sample: 95 % of simulated groups of ordinary shoppers with 220 page views on 6,000
  products were over it. A group is suspicious when it opens clearly more different pages than they do, or when hardly anybody of it passes the
  check. Pages per address and the share that passed count too; passing alone, the basket and the checkout clear nobody. With too few other visitors
  to compare with, no group is suspicious. This is one rule for Alerts, Groups, Autopilot and the classifier's labels, and the alert says how the
  group differs. **No longer caught:** small walks by browsers that pass the check (under about 70 page views on 6,000 products, 140 on 50,000,
  more on a quiet shop), and any group on a shop with fewer than 50 other visitors who passed the check or 200 page views by them
  ([the rule](docs/redesign/IMPLEMENTATION.md#the-scraper-rule)).
- **Autopilot, heavy readers:** the higher limit of the confirmed customers and the likely people counts until there are 300 confirmed customers (it
  switched to 30 of them, whose 99th percentile is just the busiest one). The weekly limit is at least seven of the busiest days, so a customer who
  comes back every day does not meet it: 17 products a day and 22 a week give 51 and 119, not 51 and 66. **No longer caught:** a slow scraper between
  the two weekly limits ([the numbers](docs/17-AUTOPILOT.md#measured)).
- **Autopilot: Download CSV** for the preview, the actions in force and the ended ones: every row and every column, for administrators only.
- **Logs, Export CSV:** a logged text with a backslash before a quote could break out of its cell, and a formula after a space or a tab was not
  neutralised. Both files are now written by the same function.
- New self-test `scripts/feed-transport-selftest.php`: the real download against a TLS server on this machine (the panel self-test replaces it, so it
  could not notice the 426).

## 2026.12.37

**IP feeds: Torob, a monthly schedule, single addresses in JSON, and paste or upload for an allowlist.** The guard does not change: every
decision, status and log line is that of 2026.12.36.

- **New preset "Torob"** (`https://crawler.torob.com/ips-v4.json`, allowlist, weekly). The site answers only from inside Iran; a server
  elsewhere uses *Paste or upload a list*.
- **Paste or upload a list** now works for an allowlist feed too, not only for crawler range lists. It is checked like a download and held with
  added / removed / unchanged until you press *Apply*. It says so when the list would remove more than half of the entries in force, and how many
  entries are wider than /16: those stay out of force until you accept them for that feed, as after a download.
- **Fixed: single addresses in JSON were dropped.** `{"ips": ["1.2.3.4"]}` gave no entry. They now count under a key that names addresses (`ip`,
  `ips`, `ipv4`, `prefixes`, `addresses`, `cidrs` ...), in a document that is just an array of addresses, and in an array of addresses with at least
  one range in it. A version number such as `1.2.3.4` anywhere else is never taken.
- **New schedule "monthly"** next to daily and weekly. A monthly crawler range list is called old after 37 days instead of 30, so it does not
  warn before each update.
- **A failed weekly or monthly fetch is tried again the next day**, not a week or a month later. The last good entries stay in force, as before.
- **For developers: `scripts/test-all.sh` runs several suites at a time** (`--jobs N`, default: the number of cores, at least 2; `--jobs 1`: one after
  another). Every suite has its own copy of the checkout, ports, temporary directory and Redis; nine of them used to share four ports. "panel
  layout" and "panel tables" are split into parts, each on its own copy of the panel. Same table, order and exit code, and no check removed. The
  "unchanged" rows name the suite that wrote. `TEST_ALL_HTTP_PORT` is gone: the HTTP matrix has its own port.

## 2026.12.36

**Autopilot: Bot Guard decides, acts, checks itself and undoes its own mistakes.** One setting (Off / Preview / On), one page. **After the update it is
in Preview and acts on nothing**; the page shows what it would have done over the last 7 days. The guard does not change. All of it:
[docs/17-AUTOPILOT.md](docs/17-AUTOPILOT.md).

- **Three decisions.** An address that keeps opening pages and where nobody passes the check: a CAPTCHA for 24 hours,
  and a block only on a network known to be a data centre where nobody passed all week. A suspicious group that gets pages: a CAPTCHA rule for that exact User-Agent and network or country, for 7 days. A device that reads
  far more different products than your own customers do: a CAPTCHA; one solve and it is left alone for 7 days. The first two are renewed while it goes on.
- **More networks are known.** Twelve large Iranian internet providers (Shatel, Respina, Pishgaman, Asiatech, Mobinnet and others) are in `geo/asn-kinds.txt`. An existing file gets them once, at its end;
  your lines do not change.
- **It does not touch** verified crawlers, the bypass and allow lists, staff, confirmed customers, or any rule, list or override of yours. At most 50 new actions a day.
- **It undoes an action by itself** when it met a confirmed customer or when a real share of its visitors solve the CAPTCHA, does not repeat it for 30
  days, and raises an alert only then. **Turn off and remove everything** is one button.
- **Fewer alerts and questions.** With Autopilot on, what it handles raises no alert. The trial run on *Models* no longer asks you to judge its findings: Autopilot's results, those that held and those
  that were undone, are labels for the classifier. Your own labels still win.
- **Fixed: the bot classifier threw away nearly all its labelled bots.** All bots on one IP list, one manual label or one broad rule counted as one campaign, and a campaign may hold at
  most a quarter of its class: 2,409 labelled bots became 18. A campaign is now the same User-Agent on one network, or a rule that names one exact User-Agent. A campaign is still
  never split between training and test, and no gate is lower.
- **Fixed: the trial run listed a verified Googlebot.** Verified crawlers are left out of training, trial runs, the check before a promotion and *Simulation*. The old list stays until the next nightly run.
- **New "Block / allow" menu** on *Overview > Top lists* and in *Live traffic*. One choice per row, each explained: block for 15 minutes, 24 hours, 7 days or **permanently**, check with a
  JS challenge or a CAPTCHA, allow, or a duration of your own. The top shows the network, the country and the last 24 hours. The answer comes in the same place, with Undo, and the page
  does not move. A popover next to the row on a wide screen, a sheet on a phone; it is never cut off and never covers its own row.
- **Permanently** puts an IP address on a blocklist you pick (the last choice is remembered), or on a new one, with the safety caps and the audit log of *IP lists*. The menu warns first when the IP address is
  on a mobile or shared network, or when visitors on it passed the check or paid. One that is already blocked, on a list or under an override says so and offers to remove that instead.

## 2026.12.35

**Fewer alerts that need nothing from you, and no "Ready to activate" for a rule that matched a customer.** Only the panel and the docs change:
the guard, every decision and the log are those of 2026.12.34. The numbers on *Groups* and *Ready to activate?* are counted anew by the first run
of the index job after the update; until then they say so.

- **`challenge.gate_post` off is no alert any more.** It is the recommended default and an information-level risk, but it showed as a warning on
  Overview, in Alerts and in the counters, and came back every day. Information-level risks now appear only next to their setting and in
  `php scripts/config-audit.php`. Critical risks and warnings are alerts as before.
- **A scraper that is already stopped raises no alert.** While fewer than 20 of a suspicious group's page views in 24 hours, and at most 5 %,
  were allowed, *Groups* and *Overview* say **Already stopped** instead of *Suspicious*. As soon as more get through it is an alert again: from 3 of 55 page
  views, from 20 of 466, and from 20 of 10,000 (a 0.2 % leak). Why these limits: [docs/redesign/IMPLEMENTATION.md](docs/redesign/IMPLEMENTATION.md#the-scraper-rule).
- **A challenge or block in monitor mode counts as "allowed" for groups**, because the visitor got the page. **You may see a new alert** for a
  suspicious group that is only "challenged" in monitor mode; until now it raised none.
- **"Ready to activate" looks at confirmed customers.** A monitored rule or blocklist that matched one (`gv_confirm_customer()`, last 7 days) says
  *Review first*, however much speaks for automation. The alert, *Details* and the rule editor name the customers and link to their requests.
  The export has only their number. Nothing changes for a shop that does not confirm its payments.
- **Details, card Models:** the *Sessions* column of the label table ran out of the card into the next one. The table now stays inside the card
  at every width, with five-digit numbers too.
- **Order confirmation for gateways that come back with a POST** ([docs/16](docs/16-ORDER-CONFIRMATION.md#gateways-that-come-back-with-a-post)): browsers do not
  send the guard's cookie on a cross-site POST, so a call in the callback marks the customer without a device id. The guide now recommends to set
  a flag in the session there and to make the call on the success page. **If your bank posts the customer back, move your line**; a line in the
  callback keeps working as before. A new browser test with a bank page on another site shows the difference.

## 2026.12.34

**Bot Guard now tells you about settings that are valid but dangerous.** Nothing is refused or changed because of it, and no request is
treated differently: with the settings you have today every decision, status and log row stays the same.

- **Configuration risks:** a CDN / proxy range wider than /16, a bypass entry that opens catalogue pages (`route: feed/`, `product/`, or a
  prefix of one such as `p`), a bypass entry too short to be meant, `challenge.trust_headers`, a control group that is on, all three
  protection switches off, a classic CAPTCHA below level 4 while one can be served, and (for information) `challenge.gate_post` off while the
  challenge is on. **You may see new alerts on the dashboard**; each links to its setting. Settings and the bypass list also show the
  warning next to the field; the save still succeeds.
- **`php scripts/config-audit.php`** prints the same list over SSH: one line per risk, exit code 2 for a critical one, 1 for warnings, 0 for
  none. Read-only, and it never prints a secret. Run it after every config change and every update.
- **Redis memory:** an alert from 70 % of `maxmemory` (critical from 90 %). With the required `noeviction` policy a full Redis refuses
  counter writes, and every rate limit then silently reads 0.
- **`limits.v6_mint_prefix`** (new, default 64 = as before): 56 or 48 makes a whole IPv6 /56 or /48 share one token budget and one CAPTCHA
  page budget. Everything else stays per /64. The trade-off is in [docs/06](docs/06-KNOWN-LIMITS.md).
- **Docs:** never exempt `feed/`; the panel's limit of 22 for `pow_bits` is deliberate (a file value of 23 or 24 still works).

## 2026.12.33

**Your shop can tell Bot Guard that a payment was verified.** A bot can send any request, the order success page included; it cannot make
your payment gateway confirm a payment. **Nothing changes until your shop calls the new function**, and it never changes a decision.

- **`gv_confirm_customer()`:** call it in your shop's PHP after the gateway verified a payment on the server
  (`if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }`). It takes nothing, marks only the running request with one line in
  the guard's log, never prints or throws, and no request, header, cookie or URL can set the mark. A gateway's server-to-server call marks no
  visitor, so its address never counts as a customer. Guide for OpenCart 2.0.3.1: [docs/16](docs/16-ORDER-CONFIRMATION.md).
- **Confirmed customer:** a block that stops one raises the strongest *Possible false positive* alert, even for one request; *Keep the block*
  stays preselected. A solved CAPTCHA stays *Likely customer*.
- **Classifier labels:** while the shop sends marks, "completed a purchase" comes only from them, not from requests for the checkout and
  success pages, and a confirmed customer who matches a block rule is excluded instead of labelled a bot. Without marks nothing changes, and
  the Models page says order confirmation is not connected.
- **Health and jobs → Order confirmation:** whether marks arrive, the time of the last one and the count of the last 24 hours.

## 2026.12.32

**Basket and checkout requests no longer clear anyone.** Any bot can send them, and some add to the basket on purpose. A panel and
analyzer release: under `guard/` only the validation entry of the new setting is added, and no request is treated differently.

- **Suspicious groups:** basket use no longer silences a group. Until now 2 of 200 scraper addresses sending one basket request each were
  enough. The alert says how many addresses used the basket and that a bot can send those requests. At most 4 group alerts, as before.
  **You may see new alerts** for groups that open only a different product each and use the basket; the rule they offer starts in monitor mode.
- **The site's main country** (it has no country groups) can be set: **Settings -> Analyzer -> Site's main country**, two letters, empty =
  automatic. The panel and the analyzer use the same one; the Groups view and the alert say which and whether it was set. The automatic choice
  was the country with most basket users, which one scraper could decide. It is now the one that brings the most different networks (/24,
  IPv6 /48) on a typical day of the last week, from served page views only: User-Agents and basket requests no longer count.
  **Set it if you know it**: enough real addresses, sustained for days, can still move the automatic choice.
- **Basket flooding** is a sign of automation: 15 `cart/add` requests from one visitor within a minute, or 40 within ten.
- **Possible customer (not confirmed):** the alert for a blocked visitor says this when the only evidence is basket use, a token or a low
  score, and is not raised for a basket flooder. It is *Possible false positive* only when a visitor solved a CAPTCHA. **Keep the block** is
  preselected in every case: a program can solve a CAPTCHA too, and the alert says so. The text under it no longer says "These were bots":
  nothing changes and the alert is snoozed for 7 days.
- **Classifier labels:** a basket or checkout request no longer removes a label from your own block rules; a solved CAPTCHA or a served
  order excludes the identity from training instead. `purchased` now needs requests the shop actually answered (challenged and blocked
  requests gave it before) and the basket is no checkout step. A served `checkout/checkout` followed by `checkout/success` can still fake it.
  Retrain the bot classifier at the next training to use the new labels.
- **Ready to activate:** possible customers are counted on their own with a warning; fewer than 3, or under 5 % of the visitors matched, no
  longer block *Ready*. A rule whose requests come 80 % from basket flooders is ready on that evidence. With any possible customer,
  **Keep monitoring** is preselected instead of *Activate it*, and the alert links to their requests.
- **Panel job runner:** while a job is really running the Jobs page says **Running since ...** and no alert is raised. After one hour it is
  **stuck** (critical); a dead or missing run is *late* as before. **Next expected** says "after this run" meanwhile, not a time already past.
  The lock named in the texts is the right one, `analyzer/.worker.lock`.
- **Who is the busiest client?** shows the dates when first and last seen are on different days.

## 2026.12.31

**The bot classifier gets usable labels, is tested on campaigns it has not seen, and can be watched on a trial run before it is eligible.**
An analyzer and Models page release. No guard decision changes, `signals.clf` stays off and no promotion gate is lowered.
**A classifier trained before this release is not eligible: it is trained again by the next training** (its bundle still loads).

- **New bot label source, your own blocks** (`owner_rule`): an identity that matched an enforced block rule, an entry of a manual IP
  blocklist, or a CAPTCHA rule solved by under 5 % of those shown it, and that never solved a CAPTCHA and never used the basket or
  checkout. Feeds and monitored rules never count, your labels always win, and an identity that matches such a rule or belongs to a
  suspicious group is no longer labelled human just because it passed the JS challenge.
- **No leakage:** train, validation, test and time-forward splits are by campaign (rule or list, User-Agent and network), one campaign
  holds at most a quarter of a class (`clf_max_campaign_share`), and the classifier has its own features, none of which reads the
  guard's decision, score or reasons.
- **The operating threshold is never below 0.5.** With few bot identities in validation the lowest precise cut could be close to 0
  (0.03 on one synthetic data set), and such a cut flags people. Test and time-forward numbers, the trial run, the 7-day simulation
  and the gates all use the final threshold; the simulation now compares the unrounded probability with it (before, a threshold of
  1.000 counted everything from 0.995).
- **Scope:** only sessions with at least 5 requests of the client's own are learned from and scored (**Settings -> Analyzer**,
  `analyzer.clf_min_requests`). The Models page says what share of the traffic that is.
- **Features without data** in the training window (for example the outcome features while `capture_outcomes` is off) are left out;
  every bundle stores its own feature list.
- **Trial run** on the Models page: after each nightly run, the identities the candidate would flag, with score, main reasons,
  requests, what your protection did and **Bot** / **Human** buttons (your ordinary labels); 10 rows, then **Show more**. Nothing is
  blocked or written for the guard.
- **Models page:** why the candidate is not ready, what is missing, and how the numbers moved over the last trainings.
- **Fix:** CAPTCHA rows lost the fields that say a CAPTCHA was shown or solved on their way into the nightly job's label step.
- **Cost:** on a synthetic window of 2 million requests the nightly job takes about 5 minutes and 475 MB at peak (3.5 minutes and
  427 MB before).
- **Report:** `python3 analyzer/clf_report.py --config <analyzer.json>` prints, per label source, identities, sessions, requests per
  session, share of blocked rows and recall, and checks whether the model reads "this session was blocked". It changes nothing.

## 2026.12.30

**The Live page is redesigned: an aligned table, a readable chart and statistics.** A panel release, plus one fix to the classic CAPTCHA page.
No setting changes and nothing to do after updating.

- **Table:** header and rows share the same columns, every header fits on one line and is aligned like its values, the header stays
  in view while you scroll, and the time zone is written once above the table. Request and Route / query get the free width. The HTTP
  column is hidden while response logging is off.
- **Numbers:** tiles for Requests, Per second, Allowed, Challenged, CAPTCHA, Blocked, Rate limited, IPs and Devices (Monitor only when
  above 0), over the whole selected period.
- **Chart:** stacked by result, open by default and collapsible, with a y axis, grid, time labels in the panel's time zone and a tooltip
  (pointer or keyboard). It covers the selected period (5 s per bar for 5 minutes, 60 s for an hour) and says so when the loaded rows do
  not reach that far back.
- **Top right now** is a card of short lists above the table: open on a desktop, closed on a phone or tablet. Open or closed is
  remembered per browser. New rows no longer move what you are reading.
- **Other tables:** headers no longer wrap or misalign (readiness, IP lists, Actions columns), and on Rules the priority stays visible
  beside a long rule name.
- **Classic CAPTCHA page fix:** with `strings.dir` = `rtl` the hidden field label made the page about 10,000 px wide, and it showed blank
  on Android Chrome.

## 2026.12.29

**A strong CAPTCHA mode.** New setting `captcha.mode`: `classic` (default, exactly the behaviour of 2026.12.28) or `strong`. Updating changes nothing
on the site until you select `strong`. No external service and no new PHP extension.

In strong mode only:

- **A pass is worth little:** 6 hours (`captcha.pass_ttl`), 100 page views (`captcha.pass_pages`), one User-Agent and one network (AS number, else /24 or
  IPv6 /48). Signed, so it holds with Redis down. A spent pass counts as a browser check; older CAPTCHA tokens too.
- **No way round a CAPTCHA without an HTML page:** XHR, `fetch()` or `Accept: application/json` under a CAPTCHA decision get a short 403,
  new reason `CAPT_NEEDED`. POST, the bypass list, allowlists, verified bots and payment callbacks are unchanged.
- **Automated browsers** can be refused (`captcha.reject_score` 40, `captcha.reject_mode` `log` by default, `enforce` answers like a wrong answer):
  `CAPT_AUTOMATED` / `SH_CAPT_AUTOMATED`.
- **A new puzzle** (`captcha.type` `shapes`, or `text`): tap four shapes in the shown order, by touch, mouse or keyboard, Persian by default, one
  attempt per picture. It is made to be easy for a person: 14 shapes with everyday names, never two that are easy to confuse in one picture, dark
  shapes on a calm light background with nothing drawn over them. The `text` puzzle is 6 letters and digits at the difficulty of classic level 3.
  **Proof of work** of 19 bits (`captcha.pow_bits`) computed in the background while the visitor solves.
- **Solved at scale:** above `captcha.group_solves` (30) an hour by one User-Agent on one network, one more target and 2 more bits, and a panel alert.
  It never blocks.
- **Panel:** the mode first in Settings -> CAPTCHA with only the fields of that mode, a *Try it* page for administrators (success rate, median time,
  misses per shape), funnel rows for wrong and rejected answers.

**The shape puzzle does not stop a program written for it: a small trained network solves it, and so does a simple OpenCV script.** It stops ready-made
OCR. What protects the shop is that a pass is short, small and bound. Numbers in
[docs/06-KNOWN-LIMITS.md](docs/06-KNOWN-LIMITS.md#strong-captcha-mode-captchamode--strong).

The classic golden test now records the GD, FreeType and libpng versions and compares image bytes only on the same versions; elsewhere it says it
skipped that comparison and keeps every other check.
Rolling back to 2026.12.28: visitors with a pass get one more check, without error or loop.

## 2026.12.28

**Standard security terms, an honest protection status, stacked model cards.** Panel only: nothing under `guard/` or `analyzer/` changed.
No setting, route, config key, log field, reason code or stored data changed, and no page a site visitor sees changed.

- **One term for one idea**, the terms common in WAF and monitoring tools: Allowed, Challenged, Blocked (rate-limited requests are Blocked,
  with the reason "Rate limit"), Verified bot, JS challenge, Active / Monitor / Off, Bypass list, Allowlist / Blocklist, Risk score,
  Reputation score, Anomaly model, Bot classifier, Honeypot, Temporary override, Alert, Snooze, Simulation, Audit log, Models. The full
  glossary is in [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#panel-glossary-and-the-menu-20261228).
- **The "Block" switch is now "Score blocking".** It only returns 403 for a high risk score; rules and blocklists do not need it.
- **The protection status is honest.** "Protection is active" means the JS challenge for 100 % of visitors, rate limiting, and high risk
  scores handled by score blocking **or** by an enforced score CAPTCHA whose threshold is above 0, not above the score block threshold,
  and whose image can be drawn. With the CAPTCHA the note says "High risk scores get a CAPTCHA; score blocking is off." Otherwise the
  status is "Protection is partially active" and the note names what is missing. No protection setting was changed.
- **New rules made from an alert are named `Alert: ...`.** Existing `Case: ...` rules keep their name.
- **Models page:** the live and the candidate model are stacked at full width, live first, with the short facts in one row; long reasons
  and gate names wrap normally.
- **Other squeezed layouts fixed:** settings rows in a narrow card put the name above the control; a rule's name, badge and priority wrap
  instead of running into the next column; the mode help in the rule editor uses the full width; the Block / Allow / CAPTCHA / JS challenge
  control in the request panel and the visitor page fits narrow columns.
- A new self-test fails when a retired term comes back in a visible panel text.

## 2026.12.27

**Group cases, from production data.** Panel only: nothing under `guard/` or `analyzer/` changed.

- **A browser-check rule no longer hides a group case.** Only a CAPTCHA or block rule covers a group. A scripted browser passes the check,
  so a group behind such a rule was let in with no case (for example Chrome on one data-centre network behind a "data-centre networks" check).
- **The rule made from a case is no longer shadowed.** The guard applies the first matching rule only, and the new rule always had priority
  100. It now gets the priority just before the first enabled browser-check or log rule (without a path condition) that takes some or all of
  the group, and is never put ahead of a CAPTCHA or block rule that takes some of it. While it is there, the earlier rule does not act on
  what the new rule matches, so this is done only while the global browser check (`enforce.challenge`) is on.
- The case shows the priority before the button. With the browser check off, or with no valid place, it says which rule runs first and that
  the new rule may not act.
- Existing rules are not changed or reordered; rules already made from a case keep their priority. After the update the groups are counted
  again by the background job; until then the Cases page shows no group cases.

## 2026.12.26

**Fixes from production data.** Panel only: nothing under `guard/` or `analyzer/` changed.

- **No more false "one network" cases.** The browser check's own requests have no country or network in the log, and they were counted as one
  network "unknown". They are now left out of groups, shares and page counts. Other rows without a network are looked up in the GeoIP files;
  an address that stays unknown is never called one network and never opens a case.
- **Page visits, not log rows.** One address opening one product is one visit, whatever the check and the page's AJAX calls add. Groups,
  Traffic and the request panel show visits.
- **A scraper spread over many networks** is one case: for countries other than the shop's main one, one exact User-Agent is also counted per
  country. The case offers a CAPTCHA rule (exact User-Agent plus country) in test mode and says that passing the browser check is no proof of
  a person.
- A group where at least 1% of the addresses got the basket or checkout is not called a catalogue walk: in every country, and for country
  groups too (customers behind a VPN share a browser and each open other products).
- No case for a group that a rule already covers: switched on, not expired, CAPTCHA, browser check or block, without a path condition,
  matching the group's User-Agent (any match type) and its country or network.
- **"Real people may be blocked"** counts the basket and checkout only when the page was served, and does not call a visitor who ignored 10 or
  more checks and passed none a likely customer.
- A rate limit is named by its configured window ("the limit per 5 minutes"), not always "per minute".
- The *CAPTCHA never solved* case says how many visitors saw it and how many pages were served, and when there was not even one wrong answer.
- The background job is faster (about 5 s instead of 23 s at 1.9 million requests) and needs more memory (67 MB instead of 16 MB there); it
  raises PHP's memory limit for itself to 512 MB when the host's is lower. The search index gets one new column (`aj`); it is not rebuilt.

## 2026.12.25

**Fixes from the independent check of the redesign.** Panel and test scripts only: nothing under `guard/` or `analyzer/` changed.

- The side menu says what protection really does: *Protection is on*, *Partly on*, *Test mode, nothing is stopped* or *Paused*,
  each with its own light. It used to say "on" with every switch off and every rule in test mode. Overview, Cases, the full
  numbers view and the demo view say the same.
- *Settings* and *Health and jobs* (and *Cases*) name the lines of `guard/config.local.json` that the guard ignores, for
  example a nested `{"enforce": {...}}` object.
- *Settings*: *Reset* asks first and, for a protection switch, says what will happen.
- *Config file*: the file is checked before you are asked to confirm; a refused or unchanged file is not asked about.
- Full numbers view: the *Details* buttons of *Biggest bots today* and the readiness table are no longer cut off or scrolled
  sideways on a laptop.
- Escape in a dialog opened from a row menu puts the keyboard back on that menu.
- Models: a skipped time-forward check always says why.
- The "inside the web root" case no longer claims that anyone can download the data, and the "product pages are not
  recognised" note points to Settings instead of `guard/config.php`.
- **Rules:** a page path, browser name or other condition holding the Persian letter *م* (or some emoji) was split in two and
  refused as invalid. This was so before the redesign too.
- **Search** finds what is typed: a page (also Persian, and with its query string), the start of an address as a range, a
  browser as the lists write it ("Chrome 124, Android"). On Traffic it keeps the filters in use.
- A rule or never-check path with Persian letters never matched a browser (the guard compares the address percent-encoded, and
  still does): saving such a rule now says so and shows the form to write.
- **Live view:** the numbers are one line and the chart opens under them, so 16 requests fit at 1440x900, 12 at 1366x768 and
  5 on a phone. Its labels are *Let in / Checked / Stopped* like everywhere else.
- **Request panel:** no action is preselected (it was CAPTCHA for every visitor), and it links to the rule or list that decided.
- **Overview:** the share that reached the shop adds up with the numbers above it, and each number opens its 24 hours.
- **Settings:** one line of help per row; the key, range and default are under *More*.
- Saving a user's role unchanged says so; the username box and one help text had a broken pattern or example.
- **Overview:** the two halves of the middle row were out of place (the chart took half the width it should).
- **Keyboard:** the request, rule, job and list panels keep the focus inside while open, close with Escape, and put you back
  on the same list, filters and scroll position. The phone menu keeps the focus inside too, and *Skip to content* is visible.
- **Accessibility:** names that match the visible text, scrollable boxes reachable by keyboard, distinct names for the search
  boxes and model tables.
- **Narrow windows (tablet to laptop):** Cases, Users, GeoIP, Live, IP lists, the groups table, the full view and the config
  file's key list no longer scroll sideways (Live leaves out the device and score columns below 1280 px, and Cases the visitor
  column between 1024 and 1280; both are still in the row's panel). Settings help takes two lines; a long rule name wraps in
  the request panel; the Cases decision box is tighter on a laptop screen.
- *Cancel* in the rule, list and feed panels goes back to the same list, filters and scroll position, like the close button.
- Phone: a search placeholder that fits, an aligned *Change time* form on Decisions, and room for a fifth Live row.
- **Export:** no PHP warnings (and no broken download on a server that shows errors) before the background job has worked out
  what is ready to switch on.

## 2026.12.24

**The redesign is complete, and the slow numbers are computed in the background.** Panel only: nothing under `guard/` changed; no route,
POST field, config key or cron name changed.

**Faster pages.** What is ready to switch on and the network groups took about 5 seconds to work out on a busy site (10 when four
people opened pages at once) and ran inside Overview, Cases, Rules, the full numbers view and Export. The search index job
(`logindex-cron.sh`, already in your crontab) now computes them at most every 10 minutes, one at a time. Pages only read the result, say
how old it is when it is old, and say "not known yet" until the job has run once.

**Fixes.**
- "To find out, switch the browser check on for a while" appears only when the check was not shown to the rule's visitors, or to too few.
- Switching an IP list On / Test / Off now offers *Undo*, as rules do.
- What-if: *Run on all days* no longer asks "Apply?", and *Apply* says what it changes.
- *Remove this list* on an alert asks first and names the list. From *Cases* it removed the list at once; on the full numbers view it
  did so without JavaScript.

**New look** for Learning (bot models, what-if, your labels), Settings and the config file page, Users, My account, sign-in, the demo
view, the full numbers view and the 403, 404 and error pages. Settings has a search box, shows what differs from the default and says
what a change does before you save; the two settings for product and category page addresses are now there too. The top bar's search
finds a setting. On a phone, record tables are stacked and keep their sorting.

**One confirmation dialog** replaces the browser's own boxes. It names the item and what happens to it and works with the keyboard;
without JavaScript the same sentence is shown before the real button.

**Removed:** the old stylesheets (Metis, Bootstrap, Bootstrap Icons, Inter, `app.css`). The panel serves one stylesheet,
`assets/panel.css`. See [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md) if your web server config names the old files.

## 2026.12.23

**"Ready to switch on" no longer recommends blocking real customers, and the rest of the daily pages have the new look.** Panel only:
nothing under `guard/` or `analyzer/` changed; no config key, reason code, log field, file format or cron name changed.

**Fix.** A test rule that had matched visitors who never passed the browser check was called safe to switch on, with *Switch it on* as the
choice offered first, even when nobody had been asked to pass the check. Sixty visitors from a search engine, one product page each, were
enough.

- A missing cookie now counts only when the visitor was actually shown the check in that period. Otherwise it is *unknown*.
- A rule or block list is called ready only when something shows automation (they were shown the check and did not pass it, or their
  requests lack what a real browser sends) and nothing speaks for people (a passed check, or a visitor with a low score who opened the
  basket or checkout). Otherwise the case says what is not known or what speaks for people, and *Keep testing* is offered first.
- The case, the Rules page, *Health, funnel and jobs* and the export use the same answer. The case shows the evidence: visitors, requests per
  address, scores, baskets and checkouts, and whether the check was shown.
- **Limit:** a scraper case can still appear for search visitors who open one page each. No signal that cannot be faked tells them apart,
  so the case says so and shows how many requests say they came from a search engine.

**New look** for IP lists, Decisions, Health and jobs (tasks, cron setup, search index, GeoIP, updates, change history, export) and Live.

- **IP lists:** one page with three tabs (lists with an address check, automatic feeds, never-check list); a list's editor and entries,
  and a feed, open in a panel at the side. On / Test / Off is in each row, and the whole row opens the list.
- **Decisions:** one short form, then what is in force, with its time left. The row opens the visitor; *Change time* is in the row,
  *Remove* is in the row's menu and names what it removes. Search and filter are above the list.
- **Change history** says what happened in words (*Signed in*, *Setting changed*); the event code and the exact old and new values are
  behind each row.
- The panel calls scheduled work *jobs* everywhere (the page was *Health and tasks*).
- **Health and jobs:** six states at the top (scheduled jobs, queue, search index, crontab, file permissions, the web server's PHP), then
  the jobs; a job opens in a panel. Long help is folded.
- **Live** is the Live view of *Traffic*, with the statistics, the watch list and the fixed time window. `?r=live` still works, and
  `?r=logs&live=1` now goes there. The separate 5-second mode of the request list is gone. The whole row opens a request (no *Details*
  button), the page scrolls instead of a box inside it, and *Top right now* is above the table.
- Learning, Settings, Users and sign-in keep the old look inside the new shell for now.
- Fixed on the way: on *Traffic* with nothing logged yet, the notice pushed the page far wider than the screen.

## 2026.12.22

**Panel redesign: the new shell, Overview, Traffic, Cases, the visitor view and Rules.** Panel only: nothing under `guard/` or `analyzer/`
changed; no existing route, parameter, POST field, config key, file format or cron name changed (new ones are listed in
`docs/redesign/IMPLEMENTATION.md`). The other pages sit in the new shell and look as before until they are converted.

- **New look** (direction: `docs/redesign/DIRECTION.md`): Tailwind CSS compiled in development (`panel/assets/panel.css`, served like any
  stylesheet, no Node on the server), the Outfit font and Lucide icons self-hosted, light and dark. Licences are next to the files.
- **Menu:** ten entries (Overview, Cases, Traffic, Rules, IP lists, Decisions, Learning, Health and jobs, Settings, Users), folding to icons;
  on a phone a bottom bar. A search in the top bar finds an address, device, page, browser, rule or IP list (not yet a setting).
- **Overview:** four numbers of the last 24 hours, the traffic chart (24 hours / 7 days), what needs a decision, the fastest growing groups and
  the share that reached the shop. The previous dashboard is at *Health, funnel and jobs* (`?r=dashboard&view=details`).
- **Traffic:** every request, past and live, in one list with the result in one word (Let in, Checked, Stopped, Good bot); a request opens beside
  the list with what speaks for and against it and a decision for its address. **Groups** shows one browser on one network. The Request log's
  filters, saved filters, export, share link and day view are here; the old Live page stays as *Live statistics and watch list*.
- **Cases:** what needs a decision, one case per rule, list or limit that stops likely customers (at least 3 stopped requests of visitors who
  opened the basket or checkout and have a low score), suspicious scraper groups, rules ready to switch on, CAPTCHAs nobody solves and health
  problems. Each shows why, offers a few choices, names its button after the chosen one and can be undone.
- **Scraper groups** must walk the catalogue (most of their requests are pages they have not opened before), so visitors of a campaign who
  open the same few pages are not taken for a scraper. A rule made from such a case **starts in test mode**, and the case says what speaks for
  real people (an in-app browser, baskets, cookies, ad tags).
- **In-app browsers** have short names, such as "Instagram, iPhone".
- **Rules:** a compact table with **On / Test / Off** in each row; the editor opens in a drawer. A rule that would also stop visitors who passed
  the browser check is not switched on from the table. Escape does not close the editor over typed changes.
- **Undo** in the confirmation of a decision taken in a case, the request panel, the visitor view or the Rules table.
- **Product pages** are recognised from the first part of the path (`/product/...`, `/category/...`, any script); when they are not, the panel
  says so instead of showing no scraper.
- **Traffic > Groups** shows every number on a phone, and the Overview chart stops at the last full hour.
- **Visitor view** (*Look up a visitor*) opens under Traffic with the new look. It reads the search index first. A compressed day file over
  256 MB uncompressed is never called searched whole, and a day merged from several compressed parts is read to its end. It starts with what
  speaks for what and what stopped the visitor (with a link to that rule or list), and has the request panel's action block.
- Operators see a *Read only* mark in the top bar on the new pages.
- Fixed on the way: on *Settings* the label column shrank to a few pixels at 1024 px; on *Live* the control bar grew under the pointer below
  1280 px and moved the rows, so a click could miss.

## 2026.12.21

Six **bug fixes in the panel**, found by the audit for the panel redesign (its finding numbers are in brackets). No new feature and no
change of design. Panel only: nothing under `guard/` or `analyzer/` changed, and no setting, route or stored file is new. Each fix has a
regression test that fails on 2026.12.20.

- **Look up a visitor could say "Nothing is recorded" and "whole day" for a visitor who has requests** (F-01), when the day is compressed
  and has more than 40,000 lines: only its newest 40,000 were read, and nothing said so.
  - `gp_identity_search()` (`panel/data.php`) now goes on from where a page stopped until the day is searched, the list is full or its
    3 seconds are up. A day that was not finished says "back to HH:MM; time limit reached".
  - `gp_logp_page()` (`panel/logpage.php`) reports `capped` for such a day, so the Request log's Day view shows its scan limit note, with
    the Older / Newer link going on from there. The lines are kept in a linked list: shifting an array of 40,000 for each line was slow.
  - An empty list on a visitor's page says "No request found in the part of the logs that was searched" when a day was not searched to
    its end, with or without a filter.
- **Switching a broad rule to Active went round in circles** (F-12): the message under Save said "see the warnings below", but the
  warnings and the box to tick were about 1,000 px above, off screen. They are now right above *Save anyway*, below the message
  (`panel/views/rules.php`). The message says to tick the box, and the warnings say the impact is "below", where it is.
- **Live: the Close button of the details panel was under the top bar** (F-18). The panel is now above the bar (z-index 1060).
- **Live: Allowed, Browser check, CAPTCHA and Blocked had the same grey badge** (F-19) since the Metis change (2026.12.17). They have
  their own colours again, in light and dark (`panel/assets/app.src.css`, `app.css` rebuilt).
- **An action from a Request log row lost the filter and the position** (F-22). The Details link now carries the address of its list
  (`back=`, checked by `gp_quick_back()` as before: this panel's own pages only). A temporary decision or a label returns to the same
  search or day, the same page of it, and shows its message at the row. This works in the search of all days, for rows added by *Load
  more*, and in the Day view. A filter of up to 2,000 characters is kept (before: 600).
- **IP lists, Entries: searching for 203.0.113.22 said "No entry matches" in a list with 203.0.113.0/27** (F-23). A whole address or CIDR
  in the filter now also finds the ranges that hold it, and "does not contain" leaves them out. A part of an address is still a text
  search.

## 2026.12.20

Two **panel layout fixes**, no change in behaviour: the **Bot model card's metrics table** keeps its row names on one line and fits
at 1440 px (the false-positive rates are lines under it), and the **IP lists table** shows one action and a **"…" row menu** instead
of six buttons per row. Panel only: nothing under `guard/` or
`analyzer/` changed; every form field, CSRF token, route and confirmation is the same ([docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#layout-tabs-tooltips-and-filters),
"Row menus"; [docs/design-system.md](docs/design-system.md#7-tables-dialogs-filters-tabs)).

- **Models page, Bot model card** (`gp_clf_eval_html()` in `panel/ui.php`, `panel/views/models.php`):
  - The metrics table (*Full model* / *Behaviour only*) squeezed its first column to one letter per line at 1440 px: the nowrap headers
    set the table's width and the row names broke anywhere. The row names (`td.gp-clf-metrics-name`) now keep one line at 8 rem at
    least, and the numbers keep one line.
  - **The human false-positive rate is no longer a column** of that table (its long sentence made the table wider than the column).
    It is one short line per row under the table: "Full model: 0 of 888 human identities, at most 0.3 %", "Behaviour only: …" (with
    "(too few human identities: this rate means nothing yet)" where it applies), in a list named "Human false positives (95 % upper
    bound)" for a screen reader (`ul.gp-clf-fpr`, hooks `data-clf-fpr-lines`, `data-clf-fpr="test"` / `"behaviour_only"`;
    `data-fpr-meaningless` moved from the cell to the line). The "?" help is next to the first line. The table now has four columns
    and fits at 1440 px.
  - The metrics table and the gate table each sit in their own scroll region in the card (`.gp-table-wrap.table-responsive`,
    `role="region"`, `tabindex="0"`, named "Full model and behaviour only, on the test identities" / "Promotion gates"; hooks
    `data-clf-metrics-scroll`, `data-clf-gates-scroll`). A column narrower than a table scrolls it sideways instead of squeezing it.
  - The gate table's names and values keep a readable width (9 / 8 / 7 rem): on a phone the candidate's gate table was cut off at
    the card's edge, and in a box it would have squeezed "Human identities" to a few letters per line.
  - **The two model columns** (live, candidate; `.gp-model-slots`) stand side by side only when each is at least 33 rem wide (from
    about 1390 px with the side menu open, so at 1440 px), and are stacked otherwise; before, they were side by side from 768 px and
    squeezed. A column is never sized to its widest table (`min-width: 0`): on a phone the column grew to its widest table and pushed
    the card past the screen's edge. Measured on the test fixture: both tables fit their column at every width from 576 px up (1920,
    1440, 1366, 1280, 1024, 900, 768, 640, 600, 576 px); below that the gate tables, and below about 480 px the metrics table, scroll
    sideways inside the card.
  - **Export:** unchanged. It reads the model data (`models.clf.*.metrics`), not this page, so `human_fpr_upper` and the confusion
    counts are exported as before.
- **IP lists, Lists table** (`panel/views/iplists.php`): a row had up to six buttons (*Edit*, *Entries*, *Export*, *Switch off*,
  *To Active*, *Delete*) on two lines. It now shows **Entries** and a **"…" menu** ("More actions: <list>") with *Edit* (*View* for a
  read-only role) and *Export*, a line, *Switch off* / *Switch on* and *To Active* / *To test mode*, a line, and **Delete**, last and red.
  Each entry is the same link or POST form as before (`csrf`, `id`, `enabled` / `mode`, `do`; Delete keeps its `data-confirm`
  question). A row is 83 px high at 1440 px instead of 164 px.
- **The row menu** (new `gp_row_menu()`, `gp_row_menu_link()`, `gp_row_menu_post()` in `panel/ui.php`; the script in
  `panel/views/layout.php`; CSS `gp-rowacts`, `gp-rowmenu*`):
  - a `<details class="dropdown" data-gp-dropdown data-row-menu>` whose `<summary>` is the "…" button (an inline SVG; the icon font
    subset has no dots) and whose list is a Bootstrap dropdown menu. No Bootstrap JavaScript, no change to the CSP; it opens
    without JavaScript;
  - the existing header-menu script closes it on Esc (the focus returns to the "…" button), on a click outside and when another
    menu opens;
  - the new script places the open list `position: fixed` from the button's box at rest (the `<details>`, so the 1 px hover lift of
    a Metis button does not move it), below the button or above it when there is no room, inside the window, its end edge under the
    button's: the table's scroll box does not cut it off. It follows scrolling and resizing, and closes when its row scrolls out of the
    table's box or under the header;
  - keys: Enter or Space opens; ArrowDown / ArrowUp move through the entries and open the menu from the button at the first / last
    one; Home / End; moving the focus out (Tab) closes it;
  - *Delete* is `--bs-danger-text-emphasis`, with a `--bs-danger-bg-subtle` hover; the "…" button is as high as *Entries*; below
    1024 px the button and every entry are at least 40 px high.
- **Other tables with more than three row buttons:** none. *Auto-updated lists* has three (*Update now*, *Edit*, *Delete*); every
  other table has one or two. The rule cards on Rules are not a table and keep their buttons.
- **Removed:** the `.gp-td-act-wrap` cell rule, which only the IP lists table used, and the metrics table's fifth column. No `data-`
  hook was removed or renamed (`data-fpr-meaningless` moved from that column's cell to its line); new hooks: `data-row-menu`,
  `data-ipl="row-actions"`, `data-clf-metrics-scroll`, `data-clf-gates-scroll`, `data-clf-fpr-lines`, `data-clf-fpr`. New words in `panel/lang.php`:
  `tbl_more_actions`, `mdl_metrics_region`, `mdl_gates_region`.
- **Tests:**
  - `scripts/panel-metis-test.js` (1440 and 390 px, light and dark): the Bot model card's row names on one line and at least 7 rem
    wide, both tables in named scroll regions inside the card, fitting at 1440 px and the metrics table scrolling at 390 px, the gate
    names at least 8.5 rem, the card inside the screen; the metrics table's four columns and the two false-positive lines under it
    (their wording, the list's name, the "?" on the first line only, one line each at 1440 px). On IP lists: every row shows Entries and the menu, equally high; the menu's links and forms field by field; open, the
    list is fixed, next to its button, inside the screen and not covered, Delete last and red, 40 px at 390 px; an outside click closes
    it; the keys (light theme); Delete asks first and, dismissed, deletes nothing; a read-only operator gets *View*, *Export* and
    disabled form buttons.
  - `scripts/panel-layout-test.sh`: its fixture snapshot now has a live and a candidate bot model, so the browser tests draw the card.
  - `scripts/panel-selftest.php`: the Lists table's rows (one Entries link and one menu, escaped names, the forms and their fields,
    the confirmation, the danger class, the order), the helpers' markup and escaping, the script, the CSS (source and built) and the
    Models page with a fixture snapshot (the scroll regions, the four columns, the false-positive lines and the one "?").
- **Upgrade:** just update. **Rollback:** install the 2026.12.19 release ZIP from *System -> Update* (or roll the update back there);
  nothing is stored differently.

## 2026.12.19

The **bot model (classifier) has stricter promotion gates**. A candidate is eligible only if it catches bots the current protection misses without making any labelled human stricter. Before, a candidate with test precision 1.000 but recall 0.102 (5 of 49 bot identities) showed "eligible: can be promoted". Its time-forward precision was 0.333 (4 of 888 human identities flagged), and its 7-day what-if test made 82 human-labelled decisions (2 identities) stricter and no bot-labelled one. That candidate is now **not eligible** on five gates. Analyzer and panel only: nothing under `guard/` changed ([docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#the-bot-models-promotion-gates-20261219), analyzer/README.md, "Gates: eligible or not").

- **Five new gates** (`analyzer/classifier.py`, `gate_status`). Each is a row in the gate table, after the 2026.11.44 rows, with measured / needed / result. The defaults are settings:
  - `time_forward_precision` >= `clf_target_precision` (0.98). It counts only when the later identities of the time-forward check hold at least `clf_tf_min_bot_ids` (20) bot and `clf_tf_min_human_ids` (200) human identities. With fewer, the result is "not enough data", and the candidate is not eligible.
  - `time_forward_recall` >= `clf_tf_min_recall` (0.30).
  - `test_recall` >= `clf_test_min_recall` (0.30).
  - `replay_human_ids_stricter` <= `clf_replay_max_human_ids` (0): the 7-day what-if test may make no human-labelled identity stricter.
  - `replay_adds_value` >= `clf_replay_min_added` (1) of either measure: bot-labelled decisions newly made stricter, or flagged identities that nothing stops now. The second measure is new, `replay7.ids_flagged_unstopped`. It counts identities at or above the candidate's threshold that are not labelled human, with at least one decision in the window let through by every rule, IP list, rate limit, operator challenge and the score (not holdout).
- **Three results per gate:** ok, fails, or **not enough data** (`state` `no_data` in the gate line). "Not enough data" is not eligible either. It is the result when:
  - the time-forward check did not run, or ran on too few later identities;
  - the test identities hold no bot identity;
  - the candidate has no what-if test, or its what-if test failed;
  - the what-if test is from before this release, so it does not count what a gate needs.

  Each gate line can carry a `detail`, what it was measured on ("only 8 bot / 888 human identities after 2026-12-19", "5 of 49 bot identities caught").
- **Eligibility after the what-if test.** `run_nightly.py` computes the stored eligibility again right after the candidate's what-if test (`classifier.refresh_eligibility`), so the run's note says "eligible" or "not eligible" with the final gates. `ctl.py promote-model clf` prints both measures and refuses a non-eligible candidate. The worker's promotion job refuses one too.
- **Models page, Bot model card:**
  - Each gate row has its value (and, in small print, what it was measured on), what it needs, and a badge: ok, fails, or not enough data (amber).
  - When the candidate is not eligible, *Promote the candidate* stays disabled. The failing gates are named next to it: "Not eligible, so it cannot be promoted. Failing gates: ...". The server refuses a hand-made POST as well. There is no override.
  - The what-if block also counts the flagged identities nothing stops now.
  - The *Eligible* help starts with the sentence above.
- **Settings -> Analyzer:** six new fields after the identity gates, each with its range, help line and tooltip: `analyzer.clf_tf_min_bot_ids` (20, 1 to 100000), `analyzer.clf_tf_min_human_ids` (200, 1 to 1000000), `analyzer.clf_tf_min_recall` (0.30, 0.01 to 1), `analyzer.clf_test_min_recall` (0.30, 0.01 to 1), `analyzer.clf_replay_max_human_ids` (0, 0 to 1000), `analyzer.clf_replay_min_added` (1, 1 to 100000). The guard's whitelist could not get them (guard/ is unchanged), so they are **panel keys**:
  - `panel/panel_keys.php` adds them to the overlay's whitelist on the panel side (`gp_overlay_whitelist`, `gp_overlay_validate`, `gp_overlay_read`), and Settings, the Config file page, reset and the export use that whitelist;
  - they are stored in `guard/config.local.json` like every setting, and the guard's own reader drops them;
  - `scripts/config-dump.php` adds them to the `analyzer` block the analyzer reads (`analyzer/config.py`, `PANEL_KEYS`). The analyzer's own config file takes them too; the panel's value wins.
- **Export:** `models.clf.candidate.gates` (and `.live.gates`) has the new rows, with `result` `ok` / `fail` / `not_enough_data` and a `detail` field.
- **Tests:**
  - `analyzer/selftest.py`, new section "2026.12.19: bot model gates": the production numbers above come out not eligible on exactly the five new gates, and a good model comes out eligible. Pass, fail and not-enough-data cases for each gate; the settings; promotion refused for a real bundle and by the worker; the snapshot states; and `PromotionReplay` counting `ids_flagged_unstopped` on ten devices.
  - `scripts/panel-selftest.php`: the Models page with both fixtures (rows, states, badges, the disabled button and the failing names, the confirmation step), the settings plumbing (save, guard ignores them, `config-dump.php` hands them on, out of range refused with the range, reset, the Config file page, the Settings fields) and the export rows.
  - `scripts/export-selftest.php`: the new gate rows in a real export.
  - Earlier tests that trained a candidate without time stamps or a full what-if test now give them, so that their "eligible" still means eligible.
- **Upgrade:** just update. A candidate that was eligible may not be any more, and so may the live model: with `signals.clf` on and a live model that is no longer eligible, nightly writes no classifier verdicts and the dashboard warns, as before. Train the candidate again to get the new what-if counts ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#the-bot-models-promotion-gates-20261219)).

## 2026.12.18

The **Request log searches every retained day at once**, newest first, through a SQLite index of the JSONL log, and the search runs without reloading the page. No crontab line to add; the guard is unchanged. Built on 2026.12.17: the search, its rows and the new Health and tasks card use the Metis components. To index the older days once: *System -> Health and tasks*, card *Request log search index*, **Build for all retained days**, or `php scripts/logindex.php backfill` ([docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#request-log-search-index-20261218)).

- **The index** (`panel/logindex.php`): `data/panel/logindex.sqlite` (the panel's data directory, outside the web root; `GV_LOGINDEX_DB`), mode 0600, WAL, `busy_timeout`, incremental auto-vacuum. Tables:
  - `requests`: one row per decision line. The id is the time in ms × 1024 + n, so the primary key is the `(ts, id)` keyset. Each row has the day file and byte offset of its line, and the columns of every filter.
  - `ua`, `paths` and `ips` (each value once; `ipx` for CIDR ranges), `files` (how far each day was read), `pending` (decision rows waiting for their outcome line) and `meta`.
  - Indexes on address, device, User-Agent, path and action (not `allow`). Each ends with the id, so it is the `(column, ts)` index.
- **Only the background job writes it.** The worker line every install already has starts `scripts/logindex-cron.sh` in the background each minute (`GV_LOGINDEX=off` stops that). Each run:
  - reads the new lines of today and yesterday from the byte offset it reached, in batches of 1 000 lines (one transaction each);
  - follows a day into its `.gz` archive at the rotation, finds late rows merged into an archive, and reads a replaced day again;
  - skips and counts a line that is not JSON;
  - once a day, deletes the days older than `log_retention_days` and runs `incremental_vacuum`;
  - takes 50 s at most (`GV_LOGINDEX_BUDGET`).

  The panel opens the file read only. `scripts/logindex.php` adds `backfill`, `rebuild`, `status`, `check`, `off` and `on`.
- **One writer.** `gp_lx_run()` is the only code that writes the index, under an exclusive non-blocking `flock` on `logindex.sqlite.lock` (and the wrapper's own `flock` on `analyzer/.logindex.lock`). The worker's run skips when it is taken ("Another index run is in progress; skipped."); `php scripts/logindex.php backfill` / `rebuild` waits and tries again every 5 s. The Health and tasks buttons only leave a request file, which the run holding the lock claims by renaming it first, so a press is never lost. A backfill lives in the index, so the SSH command and the worker's runs take turns on the same one.
- **Load on a shared host.** Every run is niced (`nice` / `ionice -c3` from the wrapper, `proc_nice(19)` in PHP, so the SSH command too), writes in batches of 1 000 lines and sleeps after each: about half of one CPU (`--throttle`, `GV_LOGINDEX_THROTTLE`, default 50) and at most **5 000 rows a second** (new `--max-rows-per-second=N`, `GV_LOGINDEX_MAX_RPS`, default 5 000, 0 = no limit; a token bucket with at most 1 s of credit; the batch is a fifth of a second's rows, 100 to 4 000 lines). The limits are in the status file, `logindex.php status` and the Health card (*Job limits*). The backfill's time left is estimated from the wall time, sleeps included.
- **Freshness.** The results header shows "Index up to HH:MM:SS · newer requests appear within a minute" on every search (with a tip): rows the guard wrote after the last run are not found yet, and the *Day view* shows them at once. The time (`caught_up_at`) is now when the last complete read of the log started, so every row before it is indexed.
- **The Request log** (`panel/logsearch.php`, `panel/views/logs_search.php`):
  - **Range and filters:** all retained days by default, with optional *From* / *To*. Same filters as before, and they mean the same: SQL where that is exact, then the old row check on each result. Values are bound parameters; LIKE wildcards are escaped.
  - **Pages:** 100 rows, keyset pagination (`before=<id>`, no OFFSET), **Load more**. Each page gets a 2-second budget and says how far back it got.
  - **Header:** rows shown, search time, and a total capped at 10 000 ("10,000+").
  - **Running a search:** *Apply* fetches the JSON endpoint `?r=logs&api=search`, which has the same login and role checks (401 / 403 / 503 as JSON). A new search cancels the previous one. While it runs: a Bootstrap spinner, "Searching…" and *Apply* disabled. Errors show **Retry**, and there is a Metis empty state.
  - **Metis:** the results are the Request log's card (`card gp-log-card`, header, `table-responsive` body, footer with *Load more*); badges, buttons, alerts, form fields and the filter card's chips and count are the 2026.12.17 components, and the rows are drawn by the same code as the day view's. The day view's line that says why it is the day view is one line of small text in the page header (not an alert box), so its rows start where the Metis layout puts them (the panel UX test's "rows start higher" check).
  - **Links and no-JS:** the address bar follows the search, so *Share link* and reload work. Without JavaScript the form and *Load more* are plain links. *Day view* opens the old day pager. Every existing link into the Request log opens the search with its filter.
  - **Details** are built from the index row. **Load the full original line** reads it by file and byte offset.
- **Fallback:** if neither `pdo_sqlite` nor `sqlite3` is loaded, SQLite is older than 3.8.3, or the index is missing, being built, switched off or unreadable, the Request log keeps its JSONL day pager and says why in one line. This is detected at run time and never fatal.
- **Health and tasks:** new card **Request log search index**:
  - **Status:** mode (index or one day at a time, and why), rows, size, days indexed of the days kept, newest row, lag (a warning over 5 minutes), last run, skipped lines, backfill progress, days not indexed yet, and the PHP and SQLite versions of the web server and the job.
  - **Buttons** (administrators, each a Change history line): **Build for all retained days** / **Cancel the build**, **Rebuild from the logs**, **Turn the index off** / **on**.
- **Size and speed** on 7.2 million rows (30 days at 240 000 a day, `scripts/logindex-bench.php`): about 190 MB per million rows (1.4 GB in all). First page with the total, p95: address 5 ms, User-Agent contains 25 ms, device 4 ms, action + date range 6 ms warm; 22 / 85 / 19 / 33 ms with a cold cache. Ingest: about 15 000 rows/s per CPU; at the default limits a backfill of 28 older days takes about 22 minutes over SSH and 27 from the panel.
- **Fixes found before release:**
  - a User-Agent or path term that matched more than 200 values needed a TEMP table, and the read-only connection refused it (found by the benchmark). Now `query_only` is lifted for TEMP statements only; the file stays open read only;
  - `logindex.php rebuild` started while another run held the lock waited, then only went on with the index instead of rebuilding it;
  - a button pressed on Health and tasks between the run reading the request file and deleting it was lost.
- **Icons:** `panel/assets/metis/bootstrap-icons.woff2` and `metis.css` rebuilt by `scripts/build-panel-assets.sh`: the committed subset lacked 11 icons that the 2026.12.17 views use (`bi-check`, `bi-check-lg`, the chevrons, `bi-exclamation-circle`, `bi-person-plus`, `bi-plus-lg`, `bi-shield-lock`, `bi-unlock`), so they showed as empty squares; `--check` now matches.
- **Files:**
  - new: `panel/logindex.php`, `panel/logsearch.php`, the views `logs_search.php`, `logs_rows.php` and `logs_ixdetail.php`, `scripts/logindex.php`, `scripts/logindex-cron.sh`;
  - new test: `scripts/logindex-writer-test.sh`;
  - changed: `panel/index.php`, `panel/views/logs.php`, `logs_row.php`, `jobs.php` and `layout.php` (Details on appended rows, the original line), `panel/ui.php`, `panel/config_io.php` (5 audit events), `panel/savedfilters.php` (`from`, `to`, `view`), `panel/lang.php`, `panel/assets/app.src.css` / `app.css`, `panel/assets/metis/` (the icon subset), `scripts/analyzer-cron.sh` (mode `logindex`, started by `worker`), `scripts/test-all.sh`, `.github/workflows/ci.yml`;
  - docs: docs/09, 03, 10, README.
- **Tests:**
  - New `scripts/logindex-selftest.php` (70 checks), on every PHP version in `scripts/test-all.sh` and in the manual CI workflow:
    - ingest: fresh, incremental, a partial last line, rotation to `.gz`, late rows merged into an archive, a backfilled `.gz` day, a corrupt line skipped, a replaced day, a deleted day, retention, a resumable run with a tiny budget, a broken file rebuilt, rebuild, modes 0600;
    - search: every filter (is / is not / none) and combinations against a brute-force JSONL scan with `gp_log_match` (same rows, same order), keyset pages while new rows arrive, LIKE escaping, more than 200 matching values (TEMP table on the read-only reader, which still cannot write), the date range and hour links, the time budget, the total, the exclusions, and `EXPLAIN QUERY PLAN` (no full scan for address, device, User-Agent, path or action);
    - fallback: no SQLite extension (simulated with `GV_LOGINDEX_DRIVER=none`), switched off, missing, not built yet, and the `sqlite3` extension instead of `pdo_sqlite`;
    - the JSON answer, the Health card and its actions;
    - the lock: a run that finds it taken changes nothing (file, status, request) and the next run takes the request;
    - load: the rows-a-second limit holds (within 3 %) with the same rows as without it, the batch follows the limit, the CPU share rests, the bucket saves at most 1 s.
  - New `scripts/logindex-writer-test.sh` (suite "logs index: one writer (concurrent runs)", 13 checks): with the lock held, the worker's run skips, the button only writes its request and the SSH backfill waits, then finishes and takes the request; then the SSH backfill, a button press and worker firings every 0.3 s run together on a growing log: the trace shows no two runs inside the lock at once, every row is indexed exactly once, the file is intact and 0600.
  - New `scripts/panel-logsearch-test.sh` / `.js` in Chromium (required suite, 62 checks):
    - the fallback day pager before the first run;
    - the coverage note, then the backfill;
    - a search across 4 days (one plain, three compressed), AJAX with spinner and replaceState, Load more without overlap, a new search cancelling the previous one, error and Retry, empty state, Share link and reload, the no-JS form, Details and the original line;
    - login and role checks of the endpoint;
    - the fallback without a SQLite driver;
    - freshness: the "Index up to HH:MM:SS" line matches the status, a row appended after it is not found, and after the next run the same search finds it;
    - the file mode 0600 and no PHP warnings.
  - `scripts/jobstatus-selftest.sh` covers the worker starting the index job.
  - New `scripts/logindex-bench.php` (by hand) measures size, ingest and latency.

## 2026.12.17

The admin panel **looks like the Metis admin template** (Bootstrap 5.3): its layout, side menu, header, cards, tables, forms, buttons, badges, spacing and typography. The markup of every view was rewritten for it. What the panel does is the same: every route and URL, query parameter, form field name, CSRF token, permission, number and text is kept, and so is every id, `data-` attribute and class that a script or a test reads (the ones that moved are listed below, with the scripts and tests changed in the same commits). Nothing to do on an install; the guard, the analyzer and the config keys are unchanged ([docs/design-system.md](docs/design-system.md#0-metis-and-bootstrap-how-a-view-is-marked-up)).

- **Source:** Metis by Colorlib, MIT, version 3.6.0 (tag `v3.6.0`, commit `4c5966d`; `package.json` checked to say 3.6.0), with Bootstrap 5.3.8 and Bootstrap Icons 1.13.1. Only its design (SCSS, layout structure of `src-modern/index.html`, components) is used: no demo page, demo data, screenshot, avatar or flag.
- **Vendor folder `panel/assets/metis/`** (compiled once and committed; production needs no Node and no build step):
  - `metis.css` (291,624 bytes, minified): Bootstrap 5.3 and the Metis layout, with the panel's colours as Bootstrap variables. Bootstrap's smooth scrolling is off (the panel scrolls to messages and anchors itself).
  - `bootstrap-icons.woff2` (4,820 bytes): a subset with only the 40 icons the panel uses.
  - `inter-latin.woff2` (48,256 bytes): Inter, the template's Latin font (variable weight).
  - The licences next to them: `LICENSE` (Metis, MIT), `bootstrap-LICENSE.txt`, `bootstrap-icons-LICENSE.txt`, `inter-OFL.txt`.
  - Vazirmatn stays in `panel/assets/` and is used only for Arabic script (`unicode-range`), so Persian text in a path, a product name or a User-Agent renders in it inside any table.
- **No outside requests:** no CDN, no Google Fonts; every font, icon and stylesheet comes from the panel's own folder, with the version query string. **No Bootstrap JavaScript** and no Alpine.js: the side menu, the header menus, the theme switch and the "About this page" blocks are small vanilla scripts in `layout.php` or plain `<details>`. The Content-Security-Policy is unchanged.
- **Build:** new `scripts/build-panel-assets.sh` builds `metis.css`, the icon subset and the Latin font from a Metis 3.6.0 checkout, and `app.css` from `app.src.css`. `--check` rebuilds into a temporary folder and compares with the committed files. Tailwind is no longer used (`panel/assets/tailwind.config.js` is deleted).
- **Shell** (the Metis `index.html` layout):
  - A fixed **side menu** with the brand block, a section label per group (Traffic, Protection, Learning, Settings, System, People; the Dashboard above them) and a Bootstrap icon on every entry; the current page is drawn active. On a desktop the header's menu button folds it to icons only (remembered per browser in `localStorage` `gp_sidebar`); below 992 px it is an off-canvas panel with a backdrop (Escape and the backdrop close it; the focus moves into it and back to the menu button when it closes).
  - A fixed **header**: the menu button, the page's breadcrumb trail, the **Light / Dark / Auto** switch in a dropdown and the **user menu** (name, role, My account, Sign out; Sign out is still a POST with the CSRF token).
  - The old top bar and the **bottom tab bar on phones (with its "More" sheet) are removed**; every page is in the side menu on every width.
- **Page header** (`gp_page_header()`): the title, a one-line subtitle and the page's main actions on the right, as on the Metis pages. A longer explanation at the top of a page moved, word for word, into a collapsed **"About this page"** block (or the existing "?" help), so the page's content starts above the fold. The breadcrumb trail is in the header; on a phone it is drawn under the title instead.
- **Dashboard:** the KPI row is Metis stat cards (icon tile, big number, a small line under it); every panel is a Metis card with a card header; the attention list uses Metis alerts. The charts keep their own SVG code (no ApexCharts) and use the Metis palette (status green / amber / red / cyan, violet accent, zinc neutral, the 500 shades in the dark theme), dashed grid lines and 12 px axis labels in the panel's font.
- **Tables:** in a card, a light uppercase header row, hover, compact rows, badges for actions and states, numbers right-aligned, a sticky header on long tables. **On a phone every table keeps its columns and scrolls sideways in its card** instead of turning into stacked text: the `gp-table-cards` cards are gone, and the Request log (below about 58rem) and Live traffic (below 60rem) scroll the same way; an open Request log *Details* panel stays as wide as the visible card. A button in a cell never breaks inside its label. Lists of records (temporary decisions, jobs, the audit trail, a visitor's history) are Metis flush lists in their card.
- **Forms:** labels above the fields, help text muted, settings grouped in cards with a card header, a sticky **Save** bar. The Settings page is the Metis settings layout (a section list on the left, one card per section). **Filter forms** are a compact card (header, a grid of fields, Apply / Clear in the footer), like the Metis orders and users filters; on a phone the Request log filters still fold into one "Filters (N)" button.
- **Components:** Metis buttons in one hierarchy (primary, secondary / outline, danger; outline buttons sit on the card colour), badges, tabs, pagination (the Request log pager is `li.page-item > a.page-link`; on a phone its four links wrap as separate buttons), empty states (an icon, a title, a line) and messages as Metis alerts.
- **Sign-in, 404 and "not allowed":** the Metis auth page (brand and theme switch above a bare form) and the Metis error page (a large code, a line, links back), without the side menu.
- **Theme:** Light / Dark / Auto map to Bootstrap's `data-bs-theme` on `<html>`. The choice is stored as before (`localStorage` key `gp_theme`: `light` or `dark`; nothing stored = Auto), so a saved choice carries over. Auto follows the system setting, also when it changes while the page is open. Without JavaScript the panel is light (before, it followed the system setting).
- **Hooks that moved** (each script and test that read one was changed in the same commit):
  - The side menu is `aside.admin-sidebar#gp-sidebar > .sidebar-content > nav.sidebar-nav`, a group label is `.gp-nav-heading`, an entry `li.nav-item > a.nav-link.gp-nav-item` with `<i class="bi bi-… gp-nav-icon">`; `data-nav` and `data-nav-group` are kept.
  - Removed with the bottom bar: `.gp-bottomnav`, `data-bar-item`, `data-more-item`, `data-gp-more`, and the unused strings `nav_overrides_short`, `nav_more`, `nav_live_short`, `nav_logs_short`, `nav_more_here`.
  - The theme switch is `details.dropdown.gp-theme` with `button.gp-theme-btn[data-theme-set=light|dark|system][aria-pressed]`; the user menu is `details.dropdown.gp-usermenu` (with `.gp-logout-form`); the header menus are `details[data-gp-dropdown]`; the menu button is `[data-gp-sidebar-toggle]`, the backdrop `[data-gp-sidebar-backdrop]`.
  - The header breadcrumb is `ol.breadcrumb[data-header-crumb]`; the phone copy under the title is `nav.gp-crumbs.gp-crumbs-phone`.
  - The 404 and 403 pages are `.error-layout` with `main.error-body#main`, `.error-code` and `[data-error-link]` links (new `views/error_page.php`); the sign-in page is `.auth-layout` with `.auth-body.gp-login-card` and `.auth-form`.
  - The filter bar is a card (`.gp-fbar` with a card header, body and footer); its `data-fbar*` hooks and the Apply button's classes are unchanged.
  - The Request log rows lost their per-cell column labels (`.gp-log-lbl`, only drawn while the rows were stacked); the card body is `.table-responsive.gp-log-scroll`, the Details row `.gp-log-sub.gp-log-sub-detail`.
  - IP lists: the action cell of the lists table is `td.gp-td-act.gp-td-act-wrap`.
- **Right-to-left user data:** a free-text value typed by a person (a rule, list or feed name and note, a saved filter name) is shown and typed with `dir="auto"` or in `<bdi>`, and every cell that shows request data (path, User-Agent, referer) is isolated (`unicode-bidi: isolate`), so Persian text no longer reorders the table around it.
- **Layouts fixed:** IP lists, Entries tab: the **Add entry** box was 9.5 rem wide and the button stretched across the card, so an IPv6 network did not fit (the box now takes the row and the button keeps its width); the IP list *Remove* buttons broke letter by letter on a phone; the dashboard readiness table overflowed its card at 1600 px; the Metis dark theme drew a disabled page link as a light grey box.
- **Files:** `panel/views/*.php` (every page; new `error_page.php`), `panel/ui.php` (helpers: page header with "About this page", `gp_alert_class()`, buttons, tabs, breadcrumbs, fields, empty states), `panel/overrides.php`, `panel/filters.php`, `panel/labels.php`, `panel/lang.php`, `panel/reasons.php`, `panel/savedfilters.php`, `panel/uarule.php`, `panel/assets/app.src.css` and `app.css`, `panel/.htaccess` and `panel/assets/.htaccess` (they serve `assets/metis/*.css` and `*.woff2`, nothing else from that folder); docs/09, docs/10, docs/13, docs/design-system.md, README (licences).
- **Tests:**
  - New `scripts/panel-metis-test.js` (run by `scripts/panel-layout-test.sh`): every page at 1440 and 390 px in light and dark, the sign-in page, the 404 page, and the read-only roles with the operator's 403 page. It checks:
    - each page answers in the Metis layout (side menu, header, no bottom bar) with the right `data-bs-theme`, loads `metis.css` then `app.css` (both versioned), Inter, the icon font, and Vazirmatn for Arabic script only;
    - no Content-Security-Policy violation, no console error, no failed request and no request to another host;
    - no outside URL in any rendered page or in any stylesheet it loads (`url()` only to `data:` or the panel's own files, no `@import`);
    - the phone menu opens and closes (also with Escape), the desktop menu folds to icons and stays folded on the next page, Auto follows the system and switches live, and a Persian path in the Request log is isolated and drawn in Vazirmatn.
  - `scripts/panel-selftest.php`, `scripts/panel-layout-test.js`, `scripts/panel-ux-test.js`, `scripts/panel-sweep-test.js`, `scripts/panel-export-test.js` and `scripts/panel-smoke.sh` follow the new markup. Where the design itself changed, the check changed with it: tables scroll sideways on a phone (TB-7) instead of becoming cards, the breadcrumb is read from the header, the 404 page is the error page, the Request log header is the Metis one, and the sweep accepts a control that is off screen only inside a sideways-scrolling box that is itself on screen.
- **Size:** the release ZIP grows by about 137 KB (2,213,993 to about 2,354,000 bytes, +6.3 %; the updater takes up to 30 MB). It is over PHP's default 2 MB upload limit (it already was on 2026.12.16): a host on PHP's defaults must raise `upload_max_filesize` and `post_max_size` before it can update from the panel.

## 2026.12.16

New page: **System -> Export** (administrators only). One click writes a JSON file with every setting and the key reports, to give to an AI tool for analysis. Nothing to do on an install ([docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#export-20261216)).

- **The page:** four lines on what the file holds, that secrets are never in it, that addresses and device ids are masked by default and that it shows the moment of export. Options: **Report window** (*Last 24 hours*, the default, or *Last 7 days*) and **Mask IP addresses and device ids** (on by default). **Export** is a POST with the CSRF token. The file is built in that request and downloaded as `bot-guard-export-YYYYMMDD-HHMM.json` (panel time zone). No file is kept on the server. Each export is one Change history line, `export_downloaded` (*Export downloaded*, the window, masked yes / no, the file name). An operator or demo user gets no menu entry and HTTP 403 for the page and the POST.
- **The file** (UTF-8 JSON, pretty-printed), six top-level keys:
  - `meta`: format version 1, Bot Guard version, `generated_at` (ISO 8601 with offset), panel time zone, window, masked, who exported, and a few lines that explain the file.
  - `settings`: every setting by its dotted name with its effective value and its source (`default`, `config_file`, `panel`). Also the rules (with hits 24 h / 7 d / last hit, and the rollout numbers of a rule in Test mode), the IP lists (name, type, mode, status, entry count, hits, last hit; the entries only for a list of at most 200), the auto-updated lists (URL, destination, schedule, last run, result, entries, download / manual), the temporary decisions, the never-check lists, `known_bots`, `preview_bots`, `bot_suffixes`, `bot_asns`, `bot_ranges` and the purchase routes.
  - `reports`: everything the Dashboard shows, from the analyzer snapshot. That is the headline and the four cards, totals and people / bots per hour, the biggest bots, where requests come from (per network), the browser check and CAPTCHA funnel, the six top lists, the busiest address, score reasons, rules by hits, ready to switch on, score distribution, response classes, signal coverage, the holdout, the unverified address count and the monitoring exclusions. Each section names its own `window`: with *Last 7 days* the per-hour series (168 hours), the totals and the rule / list hits cover 7 days, and the rest stays at the analyzer's window.
  - `models`: labels per source (identities and sessions), the live and candidate model of `ml` and `clf` with every gate (measured, needed, ok / fail), the next training, and whether the candidate can be promoted.
  - `system`: background jobs, queue, crontab check, Redis (reachable, password on / off, circuit breaker), the guard's last error, log storage, GeoIP database ages, auto-updated lists that fail or wait, the permission scan, and the open alerts.
  - `changes`: the newest 100 Change history entries, each with an ISO time.
- **Secrets, never even in part:** `secret`, `holdout_salt`, `redis.password` and `challenge.test_key` are `"[redacted]"` by name, with `set` true / false. Then every string of the document is checked against every secret value of the install: those four, the staff key, the panel's session secret, password hash and password, every user's password hash, and this request's cookies and CSRF token. A string that holds one, or any 12-character piece of one, becomes `"[redacted]"`. Key-like URL and text parameters (`api_key=`, `token=`, `password=` ...), `Bearer` / `Basic` values and written-out key headers are redacted in place.
- **Masking** (the default), by field, after the secret check. IPv4 keeps three octets (`5.114.47.x`), IPv6 three groups (`2001:db8:5::x`), a device id its first 6 characters (`a1b2c3…`). AS numbers and countries are kept.
  - **Address and device fields** are masked as a whole: `ip`, `address`, IP list entries (`203.0.113.x/24`), `dev`, `device`, temporary decisions, the address and device top lists, the target of an override or label line in Change history, and object keys that are an address or a device id.
  - **User-Agent strings are never changed:** `ua`, `user_agent`, `user_agents`, the User-Agent top list, rule User-Agent conditions and crawler names. A browser version such as `Chrome/130.0.0.1` stays as it is.
  - **Free text** (a rule note, a path, an error, a setting): an IPv4 or IPv6 address is masked only where it is not right after `/` or a letter (`from 203.0.113.9` and `?ref=203.0.113.9` are masked; `Chrome/130.0.0.1`, `v1.2.3.4` and `/files/1.2.3.4` are not). Free text is not searched for device ids: 24 hex characters in a path are usually a database id.
- **Files:** new `panel/export.php` and `panel/views/export.php`; `panel/index.php` (route), `panel/acl.php` (`export`: admin for GET and POST), `panel/views/layout.php` (menu entry), `panel/config_io.php` (audit event `export_downloaded`), `panel/lang.php`; docs/09, docs/10, README.
- **Tests:**
  - New `scripts/export-selftest.php` (in `scripts/test-all.sh` on every PHP version, and in the manual CI workflow). It runs on a test install whose secrets are planted in the settings, a rule note, `guard-errors.log`, a job's error, the Change history and a feed URL. It checks:
    - the file is valid JSON with every top-level key;
    - no secret, and no 12-character piece of one, is in the masked or the unmasked file;
    - the masked file has none of the install's addresses and device ids, and the unmasked file has them all;
    - outside the User-Agent fields, the masked file has no full IPv4 address that is not right after `/` or a letter;
    - `Chrome/130.0.0.1` in a User-Agent is unchanged in the masked file, and the same visitor's address is masked;
    - an address inside a rule note is masked, and a version in the same note is not;
    - a database id in a path is kept, and AS numbers and countries are kept;
    - each section holds what it should, with its window;
    - the Change history line is written, the route is admin only, the page is right, and no file is kept.
  - New `scripts/panel-export-test.js` (run by `scripts/panel-layout-test.sh`) in Chromium:
    - clicking Export downloads `bot-guard-export-YYYYMMDD-HHMM.json`: masked 24 h by default, then unmasked 7 d, with the same User-Agents in both;
    - the button is usable again after the download;
    - a POST without the CSRF token, or with a wrong one, is refused with no file;
    - the operator gets 403 for the page and for the POST, even with a valid token of their own;
    - both exports are in Change history;
    - the page has no sideways scroll at 375 and 1280 px, light and dark.
  - The layout, UX and sweep browser tests include the new page. The operator's 403 list and the side menu order (System: Health and tasks, Updates, Change history, Export) are updated.

## 2026.12.15

Production bug from 2026.12.07: link previews were refuted as fake crawler claims ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#link-previews-are-never-fake-crawler-claims-20261215)). After installing 2026.12.07 or later, requests from 1,000+ Iranian mobile and home addresses whose User-Agent contains `facebookexternalhit` (the Instagram and Facebook apps prefetch a shared link on the phone) were logged as `BOT_FAKE` (+35) and got the browser check: `facebookexternalhit` is in `known_bots` with `bot_asns` AS32934, and the refuted claim never reached the link-preview step. Before 2026.12.07 they were `allow_preview`.

- **Guard:** a `known_bots` name that is also in `preview_bots` never becomes `BOT_FAKE` because its in-band network check failed. Verified (`bot_asns`: in a listed AS; `bot_ranges`: inside the published list) -> `allow_bot`, `botv` `ok`, as before. Refuted -> handled exactly as a link preview, as before 2026.12.07: `allow_preview` on the site-wide `limits.preview` budget of its name, then like any other client; no verdict, no `BOT_FAKE`, no +35, no new reason code. A known bot that is not in `preview_bots` (`meta-webindexer`) from a wrong AS is still `BOT_FAKE`. Reverse-DNS verification (Google, Bing) is unchanged. New pure helper `gv_bot_is_preview()`.
- **Config:** the shipped `known_bots` keeps `facebookexternalhit` (safe there only with this fix; production removed it from its own config as a workaround) and `preview_bots` keeps it too; the comments in `guard/config.php` say what a name in both lists does. An install that removed it from `known_bots` as a workaround can add it back after the update.
- **Dashboard:** a link-preview pass (`allow_preview`) is a bot signal now (`analyzer/wouldact.py` `bot_signal`, `panel/monitor.php` `gp_bot_signal`, the shared table): a bot let through, counted in *Biggest bots today* under its preview name from the row's `bot` field (`analyzer/snapshot.py` `preview_service`, `PREVIEW_NAMES`: `facebookexternalhit`, `TelegramBot`, `WhatsApp`, `Twitterbot`, `LinkedInBot`), not as a fake claim. facebookexternalhit verified from AS32934 and prefetched from a phone are one family; the on-device User-Agent `... facebookexternalhit/1.1 Facebot Twitterbot/1.0` is no longer grouped as "Facebot". Before, a link-preview pass counted as a person, so the bot share of every install goes up by its link previews. The *From bots* tooltip says so.
- **Bot model labels:** a row with `botv` `bad` (`BOT_FAKE`) whose `bot` field (the `known_bots` name the guard matched) is in `preview_bots` is no longer a *refuted crawler claim* label (`analyzer/labels.py` `is_refuted_claim`, used by `bot_label_source`). On production that source jumped from 78 to 665 identities in one day from the rows logged by 2026.12.07 to 2026.12.14: real Instagram / Facebook users' on-device prefetches. A refuted claim of any other known bot (`meta-webindexer`, Googlebot by reverse DNS) is a bot label as before; a row logged before 2026.12.02 (no `bot` field) counts as before; the identity's other rows can still label it. The names are the guard's effective `preview_bots` (`config.php` plus the panel's *Link-preview services*): `scripts/config-dump.php --redis-credentials` reports them, `analyzer/bridge.py` `preview_bots()` reads them, `config.load()` sets them (`labels.configure_preview_bots`, `cfg['preview_bots']`), and the shipped five apply when the dump is unavailable. The nightly job's field projection keeps `bot` now (`analyzer/logs.py` `SESSION_FIELDS`, so `NIGHTLY_FIELDS` and `REPLAY_FIELDS` too). The Models page shows the corrected count after the first nightly run; do not promote a bot-model candidate trained before the update.
- **Panel texts:** the help of Known bots and Link-preview services, and the `BOT_FAKE` explanation (also in `docs/14-REASON-CODES.md`, generated).
- **Test harness:** `scripts/update-e2e.sh` (the in-panel updater end to end) starts its PHP server with `upload_max_filesize` and `post_max_size` at 32M for that process, as `scripts/update-prev-e2e.sh` does since 2026.12.01. Its fixture ZIPs pack the whole tree, so they are as large as a release ZIP; with this change they reached 2,102,663 bytes, over PHP's 2 MB default, and the built-in server dropped every upload before the panel saw it (14 checks failed). A ZIP over 2 MB is a soft warning, never a failure; production allows 30 MB uploads. `scripts/harness-selftest.sh` checks the flags. Not changed: `scripts/update-web-e2e.sh` behind a real Apache or OpenLiteSpeed (the manual `ci` workflow only, not runnable here) uploads the same fixture at those servers' php.ini limits.
- **Files:** `guard/guard.php` (`gv_bot_is_preview`, the bot pass in `gv_run`), `guard/config.php` (comments), `analyzer/wouldact.py`, `analyzer/snapshot.py`, `analyzer/labels.py`, `analyzer/logs.py`, `analyzer/bridge.py`, `analyzer/config.py`, `scripts/config-dump.php`, `scripts/update-e2e.sh`, `scripts/harness-selftest.sh`, `panel/monitor.php`, `panel/lang.php`, `docs/14-REASON-CODES.md` (generated), `analyzer/README.md`, docs/02, docs/03, docs/06, docs/07, docs/08, docs/10, docs/15.
- **Tests:** guard self-test (`gv_bot_is_preview`: a name in preview_bots in any case, not a name that only contains one; the shipped config keeps facebookexternalhit in both lists with AS32934; in `gv_run` the hand-over sits before the refutation and the link-preview step). Redis self-test with a fixture ASN database and real requests: facebookexternalhit from AS32934 -> `allow_bot`, `botv` ok; from an Iranian mobile ASN (MCI, AS197207) -> `allow_preview`, no verdict, no `BOT_FAKE`, score 0, on the `rp:` preview budget and not on the crawler budgets; from a home ASN (TCI, AS58224) with the on-device User-Agent -> `allow_preview`; from another AS with a stored DNS `ok` -> `allow_preview`; past `limits.preview` (3) -> `challenge` like any client, never `BOT_FAKE` or a verdict; with the shipped `known_bots` and `preview_bots` -> `allow_bot` from AS32934, `allow_preview` from MCI; `meta-webindexer` (not in preview_bots) from MCI -> still `botv` bad, `BOT_FAKE`, +35; ChatGPT-User listed by the operator in preview_bots, outside its range list -> `allow_preview`, while GPTBot from the same address is still `BOT_FAKE`. Seven of these fail without the guard change (on 2026.12.14). Analyzer self-test (a production-shaped sample: 36 previews from MCI / TCI and 4 verified crawls are one family "facebookexternalhit", all allowed; no "Facebot" family; TelegramBot under its name; the refuted meta-webindexer stays stopped; MCI's bots are let through except the refuted ones; `preview_service`); the shared bot-or-not table in Python and PHP has the link-preview pass; panel self-test (traffic kind, the tooltip and the `BOT_FAKE` text); analyzer self-test for the labels: a `BOT_FAKE` row for facebookexternalhit gives no bot label, a `BOT_FAKE` row for meta-webindexer still gives *refuted crawler claim*; an identity with both is a bot; the name in any case; a refuted row without `bot` still counts; the honeypot still wins and a person with such a row can still be labelled human or purchased; an explicit or configured `preview_bots` list decides; `config.load()` takes the list from the shipped and from a custom guard config through the dump; and a production-shaped log day read with the nightly job's own projection, through `label_progress` and through the spool and `first_pass`: 40 facebookexternalhit phones from MCI and 5 meta-webindexer claims give 5 refuted-claim identities (45 with an empty `preview_bots`). Seven of these fail without the label change.

## 2026.12.14

Settings -> Bots and verification refused to save `known_bots` with "Too many entries." The shipped list (13 names) plus the eight AI crawlers that the 2026.12.10 upgrade notes ask you to add is 21 names, and the limit was 20 ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#longer-crawler-lists-in-settings-20261214)). Nothing to do on an install: if that save was refused, do it again.

Also: the *Google common crawlers* preset of the auto-updated lists pointed at a URL that answers 404 since Google moved the list, and UptimeRobot publishes its list at a new address. A feed added from either preset before keeps its old URL: edit it ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#feed-presets-google-and-uptimerobot-moved-their-lists-20261214)).

- **Limits:** `known_bots` and `preview_bots` take up to **64** entries (was 20). `bot_suffixes` takes up to **64** crawlers (was 30) of up to **20** suffixes each (was 10). Every list stays bounded. The guard reads the overlay with the same validator, so a list of 65 is still dropped there, and the config file's value stays in force.
- **One place for each limit:** the most entries of a list setting is now part of its whitelist entry (`gv_overlay_whitelist()`: `array('bots', 64)`; a map of lists has the most names and the most values of one name, e.g. `array('suffixes', 64, 20)`) instead of a number written into the validator. The validator, the message, the Settings page and the Config file page all read it from there.
- **Every other list setting checked:** each shipped default, and each built-in default (for a `config.php` that does not name the key), is now at least 10 entries under its own limit. That counts `known_bots` with the `bot_ranges` crawlers and the values of one name of a map. The only other default within 10 of its limit was the per-crawler suffix list of `bot_suffixes` (2 of 10), which is why that limit is now 20. The other limits are unchanged: `exempt_paths` and `log_skip_paths` 50, `exempt_params` and `log_skip_params` 20 names of 50 values, `exempt_params_paths` 20 (2 shipped), `log_redact_params` 60 (14 shipped), `monitor.allow_lists` 60, `log_skip_ips` and `monitor.server_ips` 200, `cdn_ranges` and `cdn_ranges_feed` 100, `analyzer.path_listing` and `analyzer.path_detail` 20, `analyzer.purchase_routes` 20 (3 shipped).
- **Messages:** a list refused for its length names its limit: "Too many entries (max 64).". Too many values for one name of `exempt_params`, `log_skip_params` or `bot_suffixes` has its own message and code: "Too many values for one name (max 20)." (`too_many_values`, was `too_many`). Under every list box Settings shows the limit before you save ("One per line, at most 64.", "One per line: name: value, value (at most 64 names, 20 values each)"). The key list of the Config file page shows it too ("bots, max 64").
- **Feed presets:** every preset URL was checked against its operator's current documentation (2026-12-19).
  - **Google common crawlers:** `https://developers.google.com/static/crawling/ipranges/common-crawlers.json`. The old `.../static/search/apis/ipranges/common-crawlers.json` answers 404.
  - **UptimeRobot:** `https://cdn.uptimerobot.com/api/IPv4.txt`, the list its locations page publishes now. The old `https://uptimerobot.com/inc/files/ips/IPv4.txt` still serves the same 103 ranges today.
  - **Unchanged**, as their operators document them: ArvanCloud (`https://www.arvancloud.ir/en/ips.txt`), Cloudflare (`https://www.cloudflare.com/ips-v4`), Anthropic (`https://claude.com/crawling/bots.json`), OpenAI (`gptbot.json`, `searchbot.json`, `chatgpt-user.json` on `openai.com`), Perplexity (`perplexitybot.json`, `perplexity-user.json` on `www.perplexity.ai`). Every list parses with its preset's format.
  - **One list:** every preset URL is now in one constant, `GP_FEED_PRESET_URLS` (`panel/feeds.php`), and the presets read their URL from it. The six crawler range URLs stay the guard's `bot_ranges` defaults, which are not changed.
  - A preset only fills the form of a new feed: a feed added before keeps the URL it was saved with.
- **Files:** `guard/guard.php` (whitelist, `gv_overlay_validate`), `panel/feeds.php` (`GP_FEED_PRESET_URLS`, `gp_feed_presets`, `gp_feed_bot_presets`), `panel/config_io.php` (`gp_overlay_msg`, new `gp_overlay_list_types`, `gp_overlay_list_max`), `panel/lang.php`, `panel/views/settings.php`, `panel/views/config_file.php`, docs/07, docs/09, docs/10.
- **Tests:**
  - Panel self-test:
    - The full shipped `known_bots` is valid. So is the shipped list plus the `bot_ranges` crawlers (21 names, over the old limit).
    - Both save from the Settings form as a browser posts it, and the guard reads them back. The shipped list leaves the settings file.
    - 64 entries save. 65 are refused by name, nothing is written, and the message is "Too many entries (max 64).".
    - The same for `preview_bots` and `bot_suffixes`, plus 21 suffixes of one crawler ("max 20").
    - The message of other lists names their own limit.
    - No shipped or built-in default list is longer than its validator limit, every one validates, and every one is at least 10 entries under its limit. A fabricated default of 65 crawlers, or a crawler with 21 suffixes, makes that check fail.
    - The copies of a limit outside the whitelist (`GP_FEED_CDN_MAX`, the analyzer's `MAX_PURCHASE_ROUTES`) match it.
    - The Settings and Config file views show the limits.
    - 9 new whitelist cases.
    - Feed presets: every preset URL is https and comes from `GP_FEED_PRESET_URLS` (one entry per preset, in order, each a different URL, none written into the presets themselves).
    - The six crawler range URLs equal the guard's `bot_ranges` defaults (built-in and `guard/config.php`).
    - Google and UptimeRobot have their new URLs, and neither old URL is left in `guard/` or `panel/`.
    - No preset URL is written anywhere else in the panel, and `feeds.php` has no URL literal outside the list.
  - Guard self-test: an overlay with 64 crawlers is read, and one with 65 is dropped.
  - Chromium (panel UX test), on the real Settings page:
    - The shipped list plus the AI crawlers saves and reads back, with "at most 64" under the box.
    - 64 entries save.
    - 65 are refused with "Too many entries (max 64).", the box keeps all 65, and the 64 saved before stay in force.

## 2026.12.13

Temporary decisions and Look up a visitor: the decision controls no longer overlap, button labels stay on one line, the Type filter is one select, and the decision buttons take the colours of the dashboard legend (panel only: labels, markup and CSS; config keys, routes, POST fields, log fields and reason codes are unchanged, nothing to do for an install).

- **Decision row** (Temporary decisions list): one wrapping line of whole controls in the order *Look up a visitor*, the duration preset, the minutes box, *Set time left* with its help, *Remove*. The minutes box (8.5rem) sat in a 6rem grid column and lay under *Set time left*; the row's boxes are now 8.5rem each and as high as the small buttons beside them (36 px, 40 px below 1024 px). On a narrow screen whole controls move to the next line (phone: *Look up a visitor* / the time pair / *Set time left* + help / *Remove*), never on top of each other. The result message of a row is drawn under it.
- **Button labels on one line:** *Look up a visitor* was stretched to the height of the row and could break onto two lines; the buttons of the row, of the decision forms and the quick actions keep their label on one line (`white-space: nowrap`) and their own width.
- **Minutes box aligned:** on the add form and on Look up a visitor the minutes box sat 6 px below the duration select (it was wrapped in a spaced `gp-field`); it is level with it now.
- **Type filter:** one plain select (*Any*, *Allow*, *Block*, *Browser check*, *CAPTCHA*, each with its value) like Action on the Request log and Type on IP lists, instead of a text box with a separate pick-list button. The URL values stay `allow`, `deny`, `challenge`, `captcha`.
- **Colours follow the dashboard legend** (red = stopped, green = allowed), on the Temporary decisions form, the decision form on Look up a visitor and the quick buttons (*Block 15 min*, *Browser check 1 h*, *CAPTCHA 1 h*, *Allow 1 h*, *Custom...*; also in the Request log and Live traffic details): *Block* red (`gp-btn-danger`), *Allow* green (new `gp-btn-allow` on the new tokens `--gp-allow`, `--gp-allow-hover`, `--gp-on-allow`), *Browser check*, *CAPTCHA* and *Custom...* neutral outline; *Remove* keeps its red. This replaces the 2026.11.55 scheme for these buttons (Block primary, Allow red). WCAG 2.2 AA: white on red 8.7:1 (light) / 5.0:1 (dark), white on green 6.5:1 / 5.3:1, hover states 6.4:1 or more; the red and green fills are 3:1 or more against a card in both themes (red 8.7:1 / 3.4:1, green 6.5:1 / 3.2:1), the neutral outline 3.8:1 / 4.5:1.
- **Files:** `panel/overrides.php` (`gp_override_btn_class`, `gp_override_buttons`, `gp_override_ttl_fields`, `gp_quick_actions_html`), `panel/views/overrides.php`, `panel/views/identity.php`, `panel/lang.php` (the Type help text), `panel/assets/app.src.css` and the built `app.css` (Tailwind 3.4.17), docs/09, `docs/design-system.md`.
- **Tests:** panel self-test: the colour of each kind, the form and quick buttons (classes, values, order), the time pair markup, the Type filter as one select with five options and no pick-list box, the row's controls in order and Remove's destructive style, the CSS rules, and the new token pairs in the contrast check (white on `allow` and `allow-hover`, white on `danger-hover`, the `allow` and `danger` fills against `surface`, light and dark). Chromium layout test, with a real decision in the list: at 375, 768, 1280 and 1440 px no two controls of the row overlap or leave it, no button label breaks, the row's buttons are equally high, no sideways scroll, and the same for the quick buttons on Look up a visitor (master fails the overlap and the height check at 768 px and up); the Type filter is one select; in the light and the dark theme the rendered Block, Allow, Browser check, CAPTCHA, Remove and quick buttons have the expected colours, text contrast 4.5:1 and fill / outline 3:1.

## 2026.12.12

Order success pages are purchase labels for the bot model, and the purchase routes are a panel setting ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#order-success-pages-are-purchase-labels-purchase-routes-in-the-panel-20261212)). Follow-up to 2026.12.09: `purchase_routes` = `payment/*/callback` missed every order paid without an online gateway (bank transfer, cheque, cash on delivery, crypto, free checkout, and any future method without a callback). The one step every placed order reaches is the order success page.

- **Default purchase routes:** `checkout/success`, `newcheckout/success` and `payment/*/callback`. In OpenCart 2.0.3.1 every built-in payment method ends on `checkout/success` (the offline ones through their confirm XHR, the gateways through their return URL); `newcheckout/success` is the same page of the one-page checkout module. OpenCart's other `*/success` pages are not orders and are not listed: `account/success`, `affiliate/success` (an account was created) and `account/voucher/success` (a gift certificate was put in the cart).
- **Matching:** a row's route is its `?route=`, its `_route_` or its request path (percent-decoded, without slashes: a shop with SEO URLs rewrites `/<path>` to `index.php?_route_=<path>`), page navigations only (`nav` 1), as in 2026.12.09. `*` is one whole segment.
- **A success page needs an earlier checkout step:** OpenCart renders `checkout/success` without an order, so a client could open it directly. A success route (every purchase route but a gateway return under `payment/`) counts only when the same identity reached a checkout step earlier (by `ts`) in the same label window: any `checkout/...`, `newcheckout/...` or `payment/...` request of two segments or more, page view or XHR, exempt rows included (they carry `dev` since 2026.12.09). A success route is never its own step (a reload, or an XHR to it first). `payment/*/callback` counts on its own, as before. The nightly spool marks each row once while it still has its query (`buy` = 1 + the route index, `bst` = a success page, `cks` = a checkout step), so the rule needs no query afterwards and every caller of the labels (training, the label progress, the promotion Replay) applies it the same way.
- **Panel setting:** Settings -> Analyzer -> *Purchase routes* (`analyzer.purchase_routes`, new overlay type `routes`), one route pattern per line, help text "Routes that prove a placed order. Add your checkout's success route if it differs." The guard validates and normalises it (percent-decoded, outer slashes off, each once, at most 20 of at most 200 bytes); refused with the new message `verr_bad_route`: an empty segment, a `*` inside a segment, a pattern of `*` only (it would match every page of that depth), white space, a control character, a `%` left after decoding, `? # & =`. The analyzer reads it through the config dump like the other `analyzer.*` keys and checks it again (`labels.clean_routes`, same rules; one bad entry is dropped with a warning, never the setting). An empty box means no purchase labels.
- **Moved from the analyzer config file:** `purchase_routes` in `GV_ANALYZER_CONFIG` is ignored (`config.FILE_IGNORED`): a `WARN:` line on every load and a job warning on every nightly run, naming the panel setting, until it is removed.
- **Exclusions kept:** never labelled are identities with a `STAFF` row, scripted clients (`script_ratio` > 0), identities with a bot label (honeypot, refuted claim) and operator ground truth `1`. An address without a device id also needs a row that is neither exempt nor itself a purchase page view (it browsed the shop itself). A row without its query (the what-if replay, or a spool row the nightly job did not mark) proves nothing, as before: its path is never matched against other routes than the ones it was marked with.
- **Models card:** under "Human - completed a purchase", one row per purchase route ("by route: `checkout/success`", identities and sessions, in the setting's order, 0 for a route nobody reached), with a note that a buyer counts under every route it reached (callback, then success page). The nightly job records `purchase_routes_ids` and `purchase_routes_sessions` in the label progress, counting only the routes that count (a success page without an earlier step is not counted under its route, even for a buyer labelled by its callback). A snapshot written before has no split and shows none.
- **Files:** `analyzer/labels.py` (`row_routes`, `query_param`, `route_index`, `purchase_route_index`, `needs_checkout_step`, `is_checkout_step_route`, `row_marks`, `purchase_proofs`, `clean_routes`), `analyzer/config.py`, `analyzer/run_nightly.py`, `guard/guard.php` (whitelist and type `routes`), `panel/config_io.php`, `panel/views/settings.php`, `panel/jobs.php`, `panel/ui.php`, `panel/lang.php`, `analyzer/README.md`, docs/07, docs/08, docs/09, docs/10.
- **Tests:** analyzer self-test: the success page alone (opened directly) is not labelled; a checkout step (the cart page, the checkout form, an exempt payment XHR) and then the success page is; the gateway callback alone still is; a step only after the success page, or at the same instant, does not count; a success page reload or an XHR to it is no step; a step days earlier in the window counts; routes that only look like steps (`checkout`, `checkoutx/cart`, `product/checkout`) do not; the spool marks label like the raw rows; a COD order (cart, checkout, the confirm XHR, then the success page) is labelled human; `newcheckout/success` after its step counts; a callback-only order still does; a STAFF order on the success page is not; a visitor who only reached the cart and the checkout form is not; the success page as an XHR, from a scripted client or from a honeypot device is not human; an address that only fetched the success page is not, one that browsed first is; an SEO URL of the success page matches, a custom friendly path once listed; account / affiliate / voucher success pages do not match; `clean_routes` refuses what the panel refuses; a custom route saved in the panel overlay reaches `config.load()` through PHP and labels its visitor, while the analyzer file's value is ignored with a warning; a whole nightly run counts six buyers (COD, callback only, both, SEO URL, custom route after an exempt XHR step, plus the 2026.12.09 buyer) and not the STAFF order, the cart-only device, the success-page-only address, a device that opened the success page directly or one whose checkout step came only after it, and splits them by route (`checkout/success` 3, `newcheckout/success` 0, `payment/*/callback` 3, `order/thanks` 1); without the custom route its visitor is not labelled; a file `purchase_routes` is a job warning. Panel self-test: the overlay rules for `analyzer.purchase_routes` (10 cases), the setting on the Analyzer tab with its help text and tooltip (which names the checkout-step rule), the refusal message, a custom route saved normalised and read back by the guard, `gp_clf_labels` reading the split (snapshot order, a numeric route kept as text, an older snapshot without it), the Models card rows and note, and an escaped route name.

## 2026.12.11

The score CAPTCHA, off by default ([docs/07-CONFIG-REFERENCE.md](docs/07-CONFIG-REFERENCE.md)): a visitor whose effective score reaches a threshold gets the image CAPTCHA instead of a 403, so a high score can be acted on while `enforce.block` stays off. With `captcha.score` at 0 (the default) nothing changes: no new read, count or log entry.

- **`captcha.score`** (0-100, default `0` = off) and **`captcha.score_mode`** (`log`, the default, or `enforce`); Settings -> Enforcement, next to *CAPTCHA after N unsolved browser checks*. A gated page navigation (a GET that asks for HTML, not XHR / `fetch()`) whose effective score reaches the threshold, and that the guard is about to **allow** or send to its **browser check**, gets the CAPTCHA with the new reason **`CAPT_SCORE`** in `enforce` mode. In `log` mode it is only marked **`SH_CAPT_SCORE`** and no visitor sees a change.
  - The score is the effective score exactly as `gv_effective_score` computes it (the score the block threshold judges): `ml` and `clf` verdicts count only while `signals.ml` / `signals.clf` are on.
  - Judged after the served action is known (`gv_served`): a 403 or a 429 (the score block with `enforce.block`, an operator deny, the rate limit) stays what it is. It does not depend on `enforce.challenge` or `challenge.pct`; `score_mode` is its switch.
  - Never for: a verified crawler or one not verified yet (still holding its pass; a crawler that lost it, `BOT_FAKE`, `BOT_UNVERIFIED`, `BOT_ASN_UNKNOWN` or `BOT_RANGES_MISSING`, is judged like anyone), allow lists, the staff bypass (`STAFF`), exempt paths and temporary Allow decisions (they return before the decision step), a visitor that already holds a CAPTCHA-level token (`tl` = `c`), or when no CAPTCHA can be drawn (no GD).
  - **Control group:** a visitor in the holdout (`holdout_pct`) is only marked `SH_CAPT_SCORE`, even in `enforce` mode; the holdout is never enforced against.
  - The CAPTCHA counts against the existing per-IP budget (`captcha.ip_budget`): a client over it gets a 429, and the row carries `CAPT_SCORE` and `CAPT_BUDGET`.
  - Request path: `log` mode reads nothing new. `enforce` mode reads the per-IP CAPTCHA counter in the existing GET pipeline (no extra round trip) and counts a served CAPTCHA like the device-budget CAPTCHA. Without a `secret` the mode is forced to `log`.
  - **Dashboard:** `CAPT_SCORE` and `SH_CAPT_SCORE` count as a **bot**; `SH_CAPT_SCORE` (not for the control group) also counts as **"would be stopped"** (`analyzer/wouldact.py`, `panel/monitor.php`, both on the shared tables).
- **What-if (`panel/replay.php`) and `analyzer/replay.py`:** a captcha.score field (`--set captcha.score=N` for the analyzer) and a new **CAPTCHA** column: per proposed decision, how many rows the threshold would send to the CAPTCHA once its mode is Active. It assumes the image can be drawn and does not replay the per-IP budget, rules, IP lists or overrides. "Apply these values" also saves `captcha.score`. The analyzer reads `tl` from the log for this.
- **Settings:** an option of a select shows a readable label when the language file has one (`opt_<key>_<value>`): the mode reads *Test mode: only mark the requests (log)* / *Active: show the CAPTCHA*. Other selects still show their values.
- **Backend files:** `guard/guard.php` (defaults and validation, overlay whitelist, `gv_score_captcha_on`, `gv_score_captcha`, the read, the decision, the serve), `analyzer/decision.py` (`score_captcha`), `analyzer/bridge.py`, `analyzer/logs.py`, `analyzer/replay.py`, `analyzer/wouldact.py`, `panel/replay.php`, `panel/views/replay.php`, `panel/views/settings.php`, `panel/monitor.php`, `panel/reasons.php`, `panel/lang.php`, `scripts/gen-reason-docs.php`, `docs/14-REASON-CODES.md` (regenerated), `docs/07-CONFIG-REFERENCE.md`.
- **Tests:** Redis self-test "2026.12.11: the score CAPTCHA" (real requests: off -> nothing new; log mode -> only `SH_CAPT_SCORE`, the same response as off and no budget count; enforce -> the CAPTCHA exactly at the threshold, not one below, also on top of a test-mode score block, for a token-less page view, not for a CAPTCHA-level token, an XHR or with the block active; `signals.ml` off / on; the budget turns repeats into 429; the control group only marked; a verified crawler, a crawler over its budget, a range-verified crawler with its list (and without it, `BOT_RANGES_MISSING`: the CAPTCHA like anyone), STAFF, an IP allow list, a temporary Allow and an exempt path are never affected; config, overlay and secret checks). Decision parity: `scripts/decision-parity.php --emit-score` (7,200 cases of `gv_score_captcha` and 512 on top of `gv_served`) against `analyzer/decision.py`. Replay parity: the panel's and the analyzer's CAPTCHA column on the same rows, three configurations. Analyzer and panel self-tests: the reasons in the shared bot table, would-be-stopped, `row_score_captcha` / `gp_replay_row_captcha` cases, the report column, the What-if page, the settings fields and the reason codes.

## 2026.12.10

AI crawlers verified by the IP ranges their operator publishes, never by the User-Agent alone ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#ai-crawlers-verified-by-their-published-ip-ranges-20261210)). OpenAI (GPTBot, OAI-SearchBot, ChatGPT-User), Perplexity (PerplexityBot, Perplexity-User) and Anthropic (ClaudeBot, Claude-SearchBot, Claude-User) publish JSON range lists and no reverse-DNS names. A shared cloud network (AWS, Azure, Google Cloud, Cloudflare) proves nothing: on production ClaudeBot claims come from AWS addresses, and those addresses are not in Anthropic's list.

- **Guard:** new config key `bot_ranges` (name => the operator's range-list URL; built-in defaults for the eight names above). For a known bot listed there the request path reads its list (`lists/botrange-<hash>.txt`, downloaded or pasted; a local file read): address inside -> `allow_bot`, `botv` `ok`, counted under its name, outside the unverified budget; outside -> `botv` `bad`, `BOT_FAKE` (+35), processed like any client, whatever a stored DNS verdict says. A list keeps working at any age. No list at all (never downloaded nor pasted) or an unreadable one: fail closed, no pass, no verdict, new reason code **`BOT_RANGES_MISSING`**. It wins over `bot_asns` for the same name.
- **Guard:** `bot_asns` ignores shared cloud / CDN AS numbers (AWS, Azure, Google Cloud, Cloudflare, Oracle, DigitalOcean, Hetzner, OVH, Linode, Alibaba, Tencent, Fastly, Akamai: `gv_shared_asns()`), whatever the config says.
- **Auto-updated lists:** a third destination **Crawler ranges** (`bot`) on the existing downloader and schedule: it writes only the range file the guard reads (no allow list, no CDN range; it allows nothing by itself). Six presets (Anthropic, GPTBot, OAI-SearchBot, ChatGPT-User, PerplexityBot, Perplexity-User). Entries wider than /16 are held by the cap; at most 2000 ranges; one list per URL; the file is rewritten on every good download (unchanged or not); a disabled or deleted list removes it.
- **Paste or upload a list:** each Crawler ranges list has *Paste or upload a list*, for a server that cannot reach the operator (production: perplexity.ai "could not connect"). It takes what the operator's URL serves (its JSON) or plain text, one address or CIDR per line, checked exactly like a download (IPv4 only, IPv6 counted and dropped, wider than /16 held back, at most 2000 ranges, 5 MB) and held with its added / removed / unchanged counts until **Apply this list** or **Discard**. The row shows the source (download / manual) and the time of the last good update. A later good download replaces a pasted list.
- **Health:** a warning per range list a known bot needs and cannot use (no auto-updated list for its URL, never downloaded nor pasted, or unreadable: those bots get no pass until it is fixed), and a warning when its last good update is older than 30 days (`GV_BOT_RANGES_WARN_AGE`; the list keeps working; the list row warns too).
- **Dashboard:** the eight crawlers keep their own spelling as family names (ClaudeBot, GPTBot, PerplexityBot, ...).
- **Not changed:** `known_bots` ships without these names; add them on the install (Settings -> Bots and verification) once the range lists are downloaded.
- **Files:** `guard/guard.php`, `guard/config.php`, `panel/feeds.php` (`gp_feed_manual`), `panel/health.php`, `panel/index.php`, `panel/views/iplists_feeds.php`, `panel/lang.php`, `panel/reasons.php`, `docs/14-REASON-CODES.md` (generated), `analyzer/snapshot.py`, README, docs/06, docs/10.
- **Tests:** guard self-test (defaults in config.php and the guard agree; every AI crawler User-Agent matches its own name; shared cloud AS numbers are dropped from `bot_asns`); Redis self-test with real requests: in range -> `allow_bot` / `botv` ok / no unverified budget (ClaudeBot, Claude-User, GPTBot, PerplexityBot); same UA out of range, from IPv6, or from another operator's list -> `botv` bad, `BOT_FAKE`; a list 10 or 31 days old -> still `allow_bot`; list missing or unreadable -> no pass, `BOT_RANGES_MISSING` (also with a stored DNS `ok`); panel self-test (the destination writes only the range file, cap, failure keeps the last good file, unchanged download refreshes it, duplicate URL refused, disable / delete remove it, Health states and the 30-day warning on Health and on the row; paste in JSON and in plain text, upload, the held preview with its counts, Apply, Discard, refusals); analyzer self-test (dashboard families use the crawler name).
## 2026.12.09

Completed purchases are human labels for the bot model ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#completed-purchases-are-human-labels-20261209)). An identity was labelled human only if it solved the check, made at least 2 sessions and had a median dwell of at least 20 s, so one-visit customers were never human labels; on production the bot model scored normal one-page customers 82-100.

- **Analyzer:** new human label source `purchased` (`analyzer/labels.py`): a device (an address only when there is no device id and it also has a non-exempt row) whose browser navigated (`nav` 1) to a route in the new config key `purchase_routes` (default `payment/*/callback`, the page a payment gateway returns the customer to) in the label window. No 2-session / 20 s rule. Never for an identity with a `STAFF` row, a scripted client (`script_ratio` > 0) or a bot label from another source (honeypot, refuted claim, ground truth). Cart and checkout-form routes never count. The nightly job reads the logged query and keeps only a one-byte flag per row (`buy`).
- **Guard (log only):** an `exempt` row carries `tok` / `dev` from the token or observe cookie (the HMAC check, no Redis) and the reason `STAFF` for a valid staff cookie. No decision changes.
- **Panel:** the Models card shows "Human - completed a purchase" with identities and sessions. The eligibility gates and `signals.clf` are unchanged.
- **Files:** `guard/guard.php` (`gv_exempt_log_state`), `analyzer/labels.py`, `analyzer/run_nightly.py`, `analyzer/config.py`, `panel/jobs.php`, `panel/ui.php`, `panel/lang.php`, `docs/14-REASON-CODES.md` (generated), docs/08, docs/10.
- **Tests:** analyzer self-test: a one-session device that reached the gateway callback is labelled human (`purchased`); a STAFF identity is not; a device that only reached the cart / checkout form / confirm click is not; a device with a honeypot hit stays a bot; an XHR to the callback, a scripted client and a gateway calling from its own servers are not; a whole nightly run counts exactly the one buyer. Redis self-test: an exempt request with a token logs `tok` v and its `dev` with no Redis round trip and is still exempt; a forged token logs `tok` b; a staff cookie on an exempt path logs `STAFF` and stays exempt. Panel self-test: the Models card row and an older snapshot without the source.

## 2026.12.08

Test runner only (`scripts/`): the first full `scripts/test-all.sh` run in a fresh container no longer fails "analyzer/ in the checkout unchanged by the suites" (also on untouched master). The row listed the modification time of every entry of `analyzer/`, the folder itself included: the first `compileall` creates `analyzer/__pycache__/`, which changes the time of `analyzer/`, and the row failed naming "python compileall". The second run passed, because the cache was there by then.

- **Check:** the listing (new `scripts/lib-treestate.sh`, `tree_state`) now compares the content of every file a release carries (tracked by git, or new and not git-ignored) by its SHA-256, git-ignored analyzer state (row store, daily totals, snapshot, markers, models) by size and modification time (it is not read, so a large state on a real install stays cheap), symbolic links by their target and folders by their path. Left out: bytecode caches (`__pycache__/`, `*.pyc`) and the times and sizes of folders. Still a FAIL: an edited, deleted or replaced tracked file (also one that keeps its size and time), a new file, new or changed state, a new folder. The FAIL message names the suite and shows the changed lines.
- **Previous release** (the row "update from previous release"): `scripts/update-prev-e2e.sh` takes the newest commit whose VERSION is *lower* than this tree's (`sort -V`), not merely different. A branch that lowered its VERSION (this one: 2026.12.11, then 2026.12.08 to be merged first) still has the higher, never released version in its history; that was picked, and the update from it is a downgrade, which the updater does not apply (the row failed). `update-prev-e2e.sh --print-prev` prints the choice, and `test-all.sh` names its row after it (it had its own copy of the old rule).
- **No change** to `guard/`, `panel/` or `analyzer/` code, and none for an install.
- **Files:** `scripts/lib-treestate.sh` (new), `scripts/test-all.sh`, `scripts/update-prev-e2e.sh`, `scripts/harness-selftest.sh`.
- **Tests:** test harness self-test: in a throw-away git repository a real `compileall` (`__pycache__/` in two folders, the folder time changed), a stray `*.pyc` and a touched folder are no change; an edit of a tracked `.py` file with the same size and time is a change and names the file, and putting it back is none; a tracked file edited, deleted or replaced by a symbolic link, a new file, new, rewritten or touched state and a new folder are each a change. Then `test-all.sh` itself in a fresh tree: its compileall creates `analyzer/__pycache__/` and the analyzer/ row passes (with the previous `test-all.sh` it fails), and a "compileall" that also edits a tracked `.py` file (same size and time) fails the row, naming the suite and the file. In a throw-away git history: after a plain bump (2026.12.07 -> 2026.12.08) the previous release is 2026.12.07; after 2026.12.07 -> 2026.12.11 -> 2026.12.08 it is still 2026.12.07; with no lower VERSION there is none (exit 1); and `test-all.sh` names its row "update from previous release (2026.12.07)".

## 2026.12.07

Meta's crawlers are verified crawlers, like Googlebot ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#meta-crawlers-verified-by-their-network-20261207)). On production `meta-webindexer/1.1` (Meta AI search indexer) fetched a page from 57.141.0.0/16, got the browser check and posted the solution from 173.252.0.0/16; with `challenge.bind_ip` on every solution was rejected as `nonce_bad`. Both ranges are AS32934.

- **Guard:** new config key `bot_asns` (name => AS numbers): a known bot listed there is verified in the request path by the ASN database (`geo/asn.bin`, a local file read) instead of reverse DNS. In a listed AS: `allow_bot`, `botv` `ok`, outside the unverified budget. In another AS: `botv` `bad`, `BOT_FAKE` (+35), processed like any client (no preview pass either), whatever a stored DNS verdict says. No ASN database, or an address it does not know: fail closed, no pass and no verdict, new reason code **`BOT_ASN_UNKNOWN`**; `facebookexternalhit` then keeps its `allow_preview` budget as before.
- **Config:** `known_bots` adds `meta-webindexer`, `facebookexternalhit`, `facebookcatalog`, `meta-externalads`; `bot_asns` maps them to `32934` (also the built-in default, so an existing `config.php` needs only the four names in `known_bots`). `meta-externalagent` (AI training) is not added and gets no pass.
- **Dashboard:** a verified Meta crawler is counted under its crawler name (the existing `botv` = ok path).
- **Files:** `guard/guard.php` (`gv_bot_asns`, `gv_bot_asn_verdict`, the bot pass), `guard/config.php`, `panel/reasons.php`, `panel/lang.php`, `docs/14-REASON-CODES.md` (generated), `analyzer/config.py` (comment), docs/03, docs/06, docs/10.
- **Tests:** guard self-test (Meta UAs match their names and `meta-externalagent` does not; `bot_asns` defaults and sanitising; the ASN verdict is never `ok` without the database or for an unknown address); Redis self-test with a fixture ASN database and real requests: `meta-webindexer` from AS32934 (both ranges) -> `allow_bot`, `botv` ok, no unverified budget; from another AS -> `botv` bad, `BOT_FAKE`, normal processing; `facebookexternalhit` from AS32934 -> `allow_bot`, from another AS -> no pass; `meta-externalagent` from AS32934 -> no pass; no ASN database -> `meta-webindexer` fails closed (also with a stored DNS `ok`) and `facebookexternalhit` still gets `allow_preview`.

## 2026.12.06

Filtered searches read the whole day (panel only). On production a day has ~27,000 log rows (~15 MB), and the Request log scanned only the newest 4 MB (~6,900 rows): "Action = 403 + User-Agent contains Chrome/158" said "Nothing found" while matches existed earlier in the day, and Identity / Look up said "Nothing is recorded" for an address with 4,000 rows the day before.

- **Request log:** with a filter on a plain day file the page streams on through older (or, paging forwards, newer) parts of the file, line by line, until the page is full, the file ends or **3 seconds** (`GP_LOGP_FILTER_BUDGET`) are up; the 4 MB / 40,000-line caps still bound an unfiltered page and a `.gz` day. Memory stays flat (one outcome kept per pending request). When the time stops the scan the page says how far it got: "Searched 23:59 back to 14:10 (N of ~M rows). Continue older", the link resuming from the oldest row reached (forwards: "... forward to ...", *Continue newer*).
- **Identity / Look up:** searches today's and yesterday's files with one shared 3-second budget (it read the newest 4 MB of each of the last four files) and says which days were searched: whole day, newest rows (list full), back to a time (time limit), not searched, or no log file.
- `GP_LIVE_MAX_BYTES` (Live traffic) is unchanged.
- **Files:** `panel/logpage.php`, `panel/data.php` (`gp_identity_search`), `panel/index.php`, `panel/views/logs.php`, `panel/views/identity.php`, `panel/lang.php`, docs/06, docs/09.
- **Tests:** logs pager self-test: a 24.6 MB synthetic day where the only Action 403 + Chrome/158 rows are in the first hour is searched whole and finds them (with flat memory); a budget that runs out reports the times and rows searched and an Older position, and resuming from it finds the next matches (every match once); the same forwards; Identity finds rows that exist only in yesterday's file and reports each day's state. The two pager checks that expected a filtered search to stop at the 4 MB cap now expect the whole day to be searched, and the stop-and-resume path is tested with a zero budget.

## 2026.12.05

Staff bypass via a signed cookie ([docs/04-CMS-INTEGRATION.md](docs/04-CMS-INTEGRATION.md#staff-bypass-shop-operators-are-never-checked-on-the-storefront-20261205), [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#staff-bypass-via-a-signed-cookie-20261205)). Shop operators work in the OpenCart admin (`/admin/`, exempt) and browse the storefront all day; with rate limiting active one got a 429. Operators are now never checked, limited or counted.

- **Cookie:** the new standalone `guard/integrations/opencart-staff.php` (`gv_staff_mark($userId)`) sets `_gvs` = `<user id>|<expiry>|<HMAC-SHA256>`, `Path=/; Secure; HttpOnly; SameSite=Lax`, lifetime `staff.ttl`. It loads no OpenCart class and no guard code, parses on PHP 5.4+, and fails silently (no key, unreadable settings, headers already sent: no cookie, the admin page renders). It sits under `guard/` (denied to the web) because every installed updater refuses a ZIP with an unknown top-level folder.
- **Manual edit (OpenCart 2.0.3.1):** `admin/controller/common/header.php`, at the start of `index()`: when `$this->user->isLogged()` and the file exists, `require_once` the integration file by its absolute path and call `gv_staff_mark($this->user->getId())`, both inside `try { ... } catch (\Throwable $e) { }` so that a damaged integration file (a parse error or any exception, PHP 7+) can never break the admin page. `gv_staff_mark()` returns at once, with no header call and no warning, when output has already started. File-by-file steps in docs/04 and the README.
- **Guard:** a valid `_gvs` (HMAC and expiry) is decided like an enforced allow list (also before an enforced block list): `act` `allow_override`, `ovr` `allow`, new reason **`STAFF`**; no score, browser check, CAPTCHA, rate-limit counting or Redis round trip. An invalid, expired or rotated cookie is ignored (normal processing, no penalty). The key file is read only for a request that carries `_gvs`.
- **Config:** `staff.ttl` (default 43200 s, 300 to 604800; Settings -> Staff bypass). The secret (`staff.secret`) is the file `guard/staff.key.php`, not an overlay key, so no settings page, overlay backup, audit line or the config file editor ever shows it. The panel creates it on its first page view after an install or update; protected from updates, git-ignored, redacted from job errors (`scripts/secret-values.php`).
- **Panel:** Settings -> *Staff bypass*: configured or not (a short fingerprint, never the secret), `staff.ttl`, and **Rotate secret** (administrators; confirmation; audited as `staff_key_rotated` without the value) which ends every staff cookie at once. Reason code `STAFF` in the registry and docs/14.
- **Monitoring:** a STAFF row is in the `allow` exclusion category: Live and the Request log hide it with the allow lists (`monitor.hide_allow`). The dashboard snapshot always leaves it out (also with every exclusion off), so an operator is never people, a bot or unverified; the exclusions box counts it as "allow lists and staff".
- **Backend files:** `guard/guard.php` (`gv_staff_*`, `staff.ttl`), `guard/integrations/opencart-staff.php`, `panel/staff.php`, `panel/index.php`, `panel/views/settings.php`, `panel/reasons.php`, `panel/lang.php`, `panel/monitor.php`, `panel/config_io.php` (audit events), `panel/update-protected.txt`, `analyzer/exclusions.py`, `analyzer/snapshot.py`, `analyzer/ingest.py`, `scripts/secret-values.php`.
- **Tests:** Redis self-test "staff bypass" (a valid cookie on a storefront URL passes an exceeded rate limit without counting; token-less staff page views with the ignored check on (2026.12.04) leave no ignored-check counter, the same views without the cookie do; wrong HMAC, expired, and a cookie from before a rotation get the 429; no key file = off); guard self-test (cookie checks, `staff.ttl`, and the integration file under `php -S`: the real `Set-Cookie` and its flags, the fallback lifetime, no cookie and no error without a key or config, after output, or for user 0); panel self-test (key creation, rotate, audit without the value, the Settings tab, STAFF in the exclusions); analyzer self-test (STAFF rows with every exclusion off leave every dashboard number unchanged and are counted in the box).

## 2026.12.04

The ignored check, off by default ([docs/07-CONFIG-REFERENCE.md](docs/07-CONFIG-REFERENCE.md)), and a clearer *Signal coverage* card. With `challenge.ignored_max` at 0 (the default) the guard reads, counts and logs nothing new.

- **`challenge.ignored_max` / `challenge.ignored_window`** (default `0` = off / `3600` s; Settings -> Enforcement, next to *Check only N % of visitors*; suggested value 30). A client that loads more than N pages without a token from one address + User-Agent within the window, and never solves the browser check in between, is sent to a **CAPTCHA** with the new reason **`CHAL_IGNORED`**. Outside the browser-check share (`challenge.pct`), in monitor mode (`enforce.challenge` off) or where no CAPTCHA can be drawn it is only logged, as **`SH_CHAL_IGNORED`**. Example: 193.186.32.75 sent 27,315 requests in 24 h (about 100 per 5 minutes, far under `limits.ip` 1200), was served the check page almost every time and never solved it; it counted as *unverified*, not as a bot.
  - Counted per address network + User-Agent hash (Redis key `chi:<md5>`, fixed window of `ignored_window` seconds), only for gated page navigations (GET, `Accept: text/html`, not XHR / `fetch()`) **without a valid token**; an observe token counts as no token. Another User-Agent on the same address has its own count.
  - A token issued to that address + User-Agent (a solved proof of work or CAPTCHA) deletes the counter. A refused handshake does not.
  - The read rides in the existing GET pipeline and the count in the existing counter pipeline: no extra round trip on the request path. The proof-of-work handshake keeps its connection open until the token decision (one `DEL` on the token path), only while the feature is on.
  - An enforced rule, an override or the headless escalation decides first. The CAPTCHA counts against `captcha.ip_budget`, so a client that keeps ignoring it gets a 429 (`CAPT_BUDGET`).
  - **Dashboard:** `CHAL_IGNORED` and `SH_CHAL_IGNORED` count as a **bot** (`analyzer/wouldact.py` `BOT_REASONS`, `panel/monitor.php` `gp_bot_signal`, both shared tables).
- **Signal coverage card:** the subtitle now reads "Share of logged requests that carry each signal's verdict" (it said "Share of decisions in which each signal took part", which was wrong for a signal that is switched off). A signal that is off (`signals.reputation` / `ml` / `clf`) shows "(off, not used in scores)": with `signals.clf` off, clf verdicts are logged but `gv_effective_score` adds nothing for them (`panel/dash.php` `gp_dash_coverage_rows`).
- **Backend files:** `guard/guard.php` (defaults, overlay whitelist, `gv_ignored_key`, `gv_ignored_on`, `gv_finish` `$close`, the read, the count, the decision, the reset), `guard/captcha.php` (reset on a CAPTCHA token), `guard/config.php`, `panel/views/settings.php`, `panel/lang.php`, `panel/reasons.php`, `panel/dash.php`, `panel/views/dashboard.php`, `scripts/gen-reason-docs.php`, `docs/14-REASON-CODES.md` (regenerated), `docs/07-CONFIG-REFERENCE.md`.
- **Tests:** Redis self-test "2026.12.04: the ignored check" (real requests: off writes nothing; only gated token-less navigations count; a CAPTCHA with `CHAL_IGNORED` at N+1 inside the share; a mint resets, a refused handshake does not; another User-Agent on the same address is not affected; `SH_CHAL_IGNORED` only, outside the share and in monitor mode; overlay ranges). Analyzer and panel self-tests: the two reasons in the shared bot table; the coverage rows, the subtitle, the settings fields and the reason codes.

## 2026.12.03

The log keeps the first **512** characters of a User-Agent instead of 120 ([docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#user-agent-logged-up-to-512-characters-20261203)). Rule matching is unchanged: rules already use the full User-Agent. Config keys, routes, reason codes and the scan / Live / preview byte budgets are unchanged.

- **Guard:** the log row's `ua` field is cut at 512 characters (`gv_log_row`); `uah` is still the hash of the full User-Agent. Rows logged before this version stay cut at 120.
- **Quick block** (`gp_rule_from_ua`): a logged User-Agent of 512 characters or more becomes a prefix rule, and so does one of exactly 120 (possibly an old cut row); any other stays an exact rule.
- **Texts:** the rule impact note (`rules_impact_note`) and the Request log User-Agent filter tip (`tip_flt_ua`) say 512 and that rows logged before this version are cut at 120. Comments in `panel/rules.php` and `analyzer/snapshot.py`; the crawler name of *Biggest bots today* still comes from the row's `bot` field first.
- **Docs:** README (row format, known limits), docs/06, docs/09, docs/15, docs/ui-audit.
- **Tests:** guard self-test (a 600-character UA is logged as 512, a 100-character one unchanged); panel self-test (quick block of 512 / old 120 / 90 characters); analyzer self-test (the 120-cut Googlebot Smartphone row as an old row, plus a full one).

## 2026.12.02

Dashboard display fix ([docs/15-DASHBOARD.md](docs/15-DASHBOARD.md), [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#bots-stopped--let-through-per-network-crawlers-by-name-20261202)). Labels and display only: config keys, routes, log fields, reason codes, the guard and the bot definition of 2026.12.01 are unchanged.

- **Where requests come from:** each network's bar splits its bots into **bots stopped** (red) and **bots let through** (orange), the colours and the legend of *People and bots, per hour*, and the line under it reads "N people · N unverified · N bots stopped · N bots let through". Allowed verified crawlers (Google LLC AS15169: 4,404 bots, all allowed) were one red bar and looked stopped. Stopped means the same as the chart's red layer (blocked, rate-limited or served a check).
- **Biggest bots today:** a **verified** crawler (it matched `known_bots` and reverse DNS confirmed it, `botv` `ok`) is grouped by its crawler name first ("Googlebot", "bingbot"), before rule values and the browser / system family. The guard logs the User-Agent cut to 120 characters, so a Googlebot Smartphone request (a Chrome on Android string followed by "compatible; Googlebot/2.1") lost the name and was grouped as "Chrome 158 on Android / Google LLC"; the name now comes from the row's `bot` field (the `known_bots` value the guard matched). A refuted claim (`botv` `bad`) keeps its browser family. When the logged User-Agent no longer holds the name, the family's *Details* link opens the Request log without a User-Agent filter.
- **Snapshot data:** each `dash.top` entry adds a 10th number, bots stopped (let through = bots - stopped). The analyzer's row store keeps `bot` (rows stored before the update lack it; they age out within 24 hours). An older snapshot is read as before: a 9-number entry takes the stopped requests less the unverified ones as bots stopped.
- **Backend files:** `analyzer/snapshot.py` (`top_mix`, `verified_crawler`, `bot_family`, `families`), `analyzer/ingest.py` (`ROW_FIELDS`), `panel/dash.php` (`gp_dash_net_split`, `gp_dash_net_legend`), `panel/views/dashboard.php`, `panel/lang.php` (`dash_net_stop`, `dash_net_pass` replace `dash_net_bots`), `panel/assets/app.src.css` / `app.css` (`.gp-dnet-stop`, `.gp-dnet-pass` replace `.gp-dnet-bots`).
- **Tests:** analyzer self-test "Dashboard: bots stopped / let through per network, verified crawlers named first" (the cut Googlebot Smartphone User-Agent, bingbot, a refuted claim, the 10-number entries and their sums against the hourly buckets); panel self-test "2026.12.02" (the split, the text, the bar widths and label, the legend, the colours in both CSS files, a "Googlebot" family).

## 2026.12.01

Dashboard review (Dec 12): one definition of a bot, and the numbers that did not add up ([docs/15-DASHBOARD.md](docs/15-DASHBOARD.md), [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md#one-definition-of-a-bot-on-the-dashboard-20261201)). Config keys, routes, log fields and reason codes are unchanged; the guard is unchanged.

- **A missing token is not a bot.** Real visitors without a `_gv` token outside the 10 % browser-check share (`SH_CANARY`) were counted as "would be stopped" bots (`wouldact.would_act`), and token-less visitors inside it as "stopped" (a served check page): "Chrome 158 on Android / MCI / 4,421 addresses" was the biggest bot and MCI showed more bots than people. A request is now a **bot** only with a signal: an access rule (Active or Test mode) whose action applies, an IP block list, a 403 (score block, block rule or list, operator deny), the rate limit, a failed check (proof of work, nonce, CAPTCHA answer, refuted crawler claim), the headless escalation, a CAPTCHA served, the honeypot or a verified crawler. A request whose only reason is the guard's own browser check is **unverified**, a separate neutral number (`analyzer/wouldact.py` `bot_signal` / `traffic_kind`, `panel/monitor.php` `gp_bot_signal` / `gp_traffic_kind`, one shared test table).
- **The same definition everywhere:** the summary sentence (plus "N more were unverified"), the *From bots* card (plus the unverified count and share), *People and bots per hour* (a neutral *Unverified* layer, legend, tooltip and table column), *Biggest bots today* (only requests with a signal; its status pill follows) and *Where requests come from* (people / unverified / bots per network).
- **"Would be stopped":** `SH_CANARY` alone is "only the check page" (`no_token`), as the tile's tooltip always said; with `SH_CAPT_ESC` on the row it still counts. The Logs filter `wa=yes` and the Live "test mode" class follow.
- **Solve rate in one unit:** the *Browser-checked* tile in Details shows the funnel's solve rate (Solved ÷ Served of the check page, distinct visitors) and says its own number is requests; the funnel says its counts are visitors and its percentages are "% of visitors". (The tile showed tokens per check-page request, 10.2 %, next to the funnel's 61 %.)
- **Details tiles** *Requests*, *Blocked (403)*, *Rate-limited (429)* and *Would be stopped* show their numbers again instead of "Total in the cards above".
- **Models card:** the bot model's candidate (eligible or not, its age), the next run of the weekly `train-clf` job from the crontab (or "not scheduled", or the expected time when the crontab cannot be read), and why new labels do not change the live model: eligibility is fixed at training, training writes a candidate, and the live model changes only when a candidate is promoted. `signals.clf` is not touched.
- **Request log / Live:** the Route / query column leaves out a `_route_` that only repeats the path (a friendly shop URL such as `/laptops?_route_=laptops`); its content starts at the top of the cell.
- **Docs: the honeypot link snippet** (docs/03, 07 and 08) is now the one the operator uses in `footer.tpl`: a 1 px clipped box at the top left (`position: absolute; left: 0; top: 0; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap`), `rel="nofollow" tabindex="-1" aria-hidden="true"`. The old off-screen (`left:-9999px`) and `display:none` variants are gone: the off-screen one broke the storefront layout in production. `robots.txt` must still contain `Disallow: /old-archive`.
- **Docs:** the 2 MB release-ZIP rule is a soft warning (`CLAUDE.md`, `docs/ui-roadmap.md`): the updater takes 30 MB, 2 MB is PHP's default upload limit.
- **Snapshot data:** hourly buckets add `u`, `bs`, `bp`; each `dash.top` entry adds bots and unverified. An older snapshot, and an hour folded before the update, are read the old way.
- **Backend files:** `analyzer/wouldact.py`, `analyzer/snapshot.py`, `analyzer/ingest.py`, `panel/monitor.php`, `panel/dash.php`, `panel/health.php` (`gp_cron_next`, `gp_clf_next_training`), `panel/ui.php`, `panel/views/dashboard.php`, `panel/views/live.php`, `panel/lang.php`, `panel/assets/app.src.css` / `app.css`.
- **Tests:** analyzer self-test "Dashboard: one definition of a bot" (26 cases, and a production-shaped sample: 900 token-less visitors outside the share and 100 inside it are not bots, MCI has 0 bots); panel self-test "2026.12.01" (the same 26 cases in PHP, overview, summary, cards, networks, chart, tiles, solve rate, cron next run, Models card, Route / query); `scripts/panel-ux-test.js` checks the `_route_` rule and the top-aligned cell on Live and the Request log.

## 2026.11.57

Round 8 P7: a more practical Live traffic page, and the same table on Live and the Request log ([docs/ui-roadmap.md](docs/ui-roadmap.md#p7-live-traffic-controls-and-the-route--query-column-20261157), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p7-live-traffic-controls-route--query-readable-paths-20261157)). Labels and presentation only: config keys, setting names, routes, query parameters, POST fields, log fields, reason codes, CLI commands, cron job names, file formats and the guard's request path are unchanged.

- **Live: one slim bar.** The controls start as one line: *Filters (N)* (opens the filter form and the saved filters under it), the active filters as chips, the state, *Pause* / *Resume*, and *View settings* (refresh, rows on screen, the monitoring-exclusions box, Watched, *Export CSV*, *Clear screen*). Open or closed is kept in this browser (`localStorage` `gp_live_ctl`; closed by default). The table starts within the first screen at 1280 × 800 (its top at 421 px, was below the fold).
- **Two Clear buttons, two names:** *Clear filters* (in the filter panel; drops the filters) and *Clear screen* (in View settings; empties the table and keeps following from the same position).
- **Top right now** is a panel below the table, closed by default; the table uses the full width.
- **New column "Route / query"** after Request, on Live and the Request log: for `/` and `/index.php` the value of `route` or `_route_` (e.g. `newcheckout/payment/confirm`) and then the rest of the query, muted; for any other path the query string. One line with "…"; the whole value on hover, and a tap or Enter shows it in place.
- **Readable paths and queries:** percent-encoded UTF-8 is shown decoded in the table (Persian is readable); a broken byte, a control character and every bidirectional or invisible mark (U+202E and the like) stay `%XX`. The raw value is in Details (Live adds the readable lines next to the raw fields), in the hover title of a decoded path, in copy and in Export CSV. Everything is escaped as before (`gp_url_show()`, mirrored in the Live script).
- **Table:** centred header cells, a light border on every cell in both themes (`--gp-grid`), fixed widths for the short columns, numbers right-aligned, long values wrap or are cut inside their own cell.
- **Backend files (presentation only):** `panel/ui.php` (`gp_url_show`, `gp_route_query`, `gp_route_query_html`), `panel/filters.php` (`gp_fbar_html` options `clear_label` and `drawer`), `panel/views/live.php`, `panel/views/logs.php`, `panel/views/layout.php` (a tap shows a cut Route / query), `panel/lang.php`, `panel/assets/app.src.css` / `app.css`.
- **Tests:** panel self-test "Round 8 P7" (the decoder's vectors, Route / query, escaping, both views); `scripts/panel-ux-test.js` "P7" at 375, 768, 1280 and 1440 px in light and dark (slim bar, memory, keyboard, Clear screen, Top right now, the grid, the same texts on both pages, the Live script against the PHP vectors); `scripts/panel-layout-test.js` opens the new panel and menu; four sample rows with a shop route, a Persian route, a Persian path and query, and an encoded right-to-left override.

## 2026.11.56

Round 8 P6: the Change history date range and Older pager, and test suites that keep the analyzer's state out of the checkout ([docs/ui-roadmap.md](docs/ui-roadmap.md#p6-change-history-range-and-pager-20261156), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p6-change-history-date-range-and-pager-20261156)). Config keys, setting names, routes, POST fields, log fields, reason codes, CLI commands, cron job names, file formats and the guard's request path are unchanged; `from`, `to` and `before` on `?r=audit` are new read-only query parameters (approved).

- **Change history date range (FL-8):** *From* and *To* day fields in the filter bar (`from`, `to`: `YYYY-MM-DD` in the panel's time zone, both included), with a chip each; a value that is not a real day is ignored and the page says so; a reversed range is swapped.
- **Change history pager (FL-8):** the newest 200 matching entries, then *Older* (`before=<byte offset>`) and *Newest*; every link keeps the filters and the range. The end of the range is found by a binary search on the append-only trail and the page is read backwards from there, at most 4 MiB per page (said on the page when reached); a damaged line is skipped. Same route, permission (`GET` operator) and escaping.
- **Tests keep the analyzer's state out of the checkout:** *pipeline end to end* runs the analyzer with its own state directory (`GV_ANALYZER_CONFIG` relocates `model_path`, so the row store, daily totals, ingest state, markers and snapshot go there) and the panel readers with `GV_ANALYZER_DIR`; the panel self-test uses a temporary `GV_ANALYZER_DIR` (it wrote `analyzer/snapshot.json`); the suites that run on a copy of the tree (panel layout and UX, in-panel updater, data migration) copy only what git ships (`scripts/lib-treecopy.sh`), so no git-ignored state (analyzer/, data/, logs/) reaches the copy. Leftover row-store files in `analyzer/` had made *pipeline end to end* count every row twice.
- **New check:** `scripts/test-all.sh` lists the checkout's `analyzer/` before and after every suite and fails the row "analyzer/ in the checkout unchanged by the suites", naming the suite, if one changed it.
- **Backend files:** `panel/config_io.php` (`gp_audit_range`, `gp_audit_seek_ts`, `gp_audit_page`, `gp_analyzer_dir`), `panel/index.php` (the `audit` route reads one page), `panel/views/audit.php`, `panel/lang.php`; `panel/data.php`, `panel/health.php`, `panel/labels.php` (their analyzer paths come from `gp_analyzer_dir()`; the default is unchanged).
- **Tests:** panel self-test "FL-8" (range, seek, pager, cap, view; against a linear scan of a 600-entry trail with a damaged line) and "P6" (`GV_ANALYZER_DIR`, the suites' isolation); `scripts/panel-ux-test.js` "FL-8" at 1600, 390 and 360 px.

## 2026.11.55

Round 8 P5: every page on the shell, the full responsive and accessibility pass, the final report ([docs/ui-final-report.md](docs/ui-final-report.md), [docs/ui-roadmap.md](docs/ui-roadmap.md#progress-table), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p5-every-page-on-the-shell-the-full-pass-20261155)). Config keys, setting names, routes, query parameters, POST fields, log fields, reason codes, CLI commands, cron job names, file formats and the guard's request path are unchanged.

- **Page header and breadcrumbs everywhere:** every view uses `gp_page_header()` (one plain sentence, a grey meta line); sub-pages have a breadcrumb and an h1 that names the object (Rules editor, IP list editor / entries / feeds, Look up a visitor with an id, a task's page, Config file) (UX-5, NAV-5, NAV-9, RA-4). An IP list link with `edit` / `new` / `list` / `edit_feed` / `new_feed` opens its tab on the server (NAV-4).
- **Buttons:** one primary per view; Filter, Apply, Test and the testers secondary; danger only for removing and protection-lowering actions; Temporary decisions start with *Block* (was *Deny*) and *Allow* is danger; rule row buttons named for the rule (UX-3, UX-4, UX-9).
- **Pages:** Models (plain names, Train primary, Promote disabled with its reason, UX-6); Health and tasks ("Start a task now", "Recent tasks", a task page with a way back, UX-7); Users (*New user* in the header, one *Manage* per row, the filter above 10 users, UX-12); Look up a visitor (*User-Agent actions*, "New rule from this User-Agent", UX-8); Rules editor (one Preview, one Cancel, "Switch on / off", UX-10); the three testers are "Test a request" and link to each other (UX-13).
- **Field helper (P2 item 5):** the Rules editor, IP list editor, Users, My account, Temporary decisions, Updates, GeoIP and the login draw their fields with `gp_field()`.
- **Phone bar:** the More sheet starts with My account, leaves out the bar's items and names the current page (NAV-6, NAV-8); with three pages or fewer there is no More (NAV-12).
- **Accessibility:** an h1 on the login page and h2 tab titles (RA-14); no empty table header (RA-16); Escape keeps the focus on a help button (RA-17). From the full pass (axe 4.14.1, keyboard, 320 to 1440 px, light and dark, three roles): no button inside the saved-filters `<summary>`; the GeoIP compiled-files table is a focusable region; the Demo dashboard's chart hours are named keyboard stops; the GeoIP source filter uses two wide columns; the custom-minutes field fits its placeholder.
- **Speed (PF-5):** per-request memos for the config (`gp_cfg()` in `panel/config_io.php`, keyed on the file contents), the rules, the IP list metadata and the snapshot (keyed on md5 of the contents). Dashboard config loads 23 → 7, Request log IP list parses 21 → 1.
- **Backend files:** `panel/config_io.php`, `panel/data.php`, `panel/rules.php`, `panel/iplists.php`, `panel/geo.php`, `panel/health.php`, `panel/index.php`, `panel/replay.php` (PF-5); `panel/overrides.php`, `panel/users.php`, `panel/filters.php`, `panel/savedfilters.php`, `panel/dash.php` (presentation). No bug fix needed a backend change.
- **Tests:** panel self-test (a P5 section), `scripts/panel-ux-test.js` (P5: NAV-4, NAV-5, UX-3, UX-7, UX-12, the More sheet), at every width of the UX test.
- **Blocked:** the Change history date range and Older pager (FL-8) need new query parameters, not approved. Not planned: PF-4, PF-6.

## 2026.11.54

Round 8 P4: tables and dashboard ([docs/ui-roadmap.md](docs/ui-roadmap.md#progress-table), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p4-tables-and-dashboard-20261154)). Config keys, setting names, routes, existing query parameters, POST fields, log fields, reason codes, CLI commands, cron job names, file formats and the guard's request path are unchanged; `row` / `rid` / `frag` (D5) and `sort` (D7) are new read-only query parameters.

- **Request log details on demand (D5, PF-2):** the list no longer contains every row's detail panel. Each row has one *Details* control (TB-4) that fetches `?r=logs&date=&row=<byte offset>&rid=<request id>&frag=1` once (the same GET permission and escaping); without JavaScript the link opens the row on its own page (`views/logs_row.php`). The row is read again at that offset (plain or `.gz`) and must carry that request id (`gp_logp_row()` in `panel/logpage.php`; the router in `panel/index.php`); the panel is `views/logs_detail.php`. On a 66-row test day: 1,055,866 → 232,822 bytes, 16,668 → 3,445 elements.
- **Request log rows:** table semantics (`role="table"`, a column header row, `aria-rowcount`) (TB-5); inline column names on a phone; the two pagers are named "(top)" and "(bottom)" (RA-15); the time column names its zone (TB-11).
- **Live traffic:** a real *Details* button per row (RA-12); on a phone the drawer is a modal with the page inert, focus back to the row's button (RA-13); the time never wraps (RA-3); a cut device id has the full id on hover (TB-8); reason codes 11 px at full contrast (RA-9).
- **Sorting (D7):** `?sort=` on Rules, IP lists, Users and Your labels (`gp_sort_get`, `gp_sort_rows`, `gp_sort_th`, `gp_sort_href`, `gp_sort_hidden` in `panel/ui.php`); `aria-sort` on the sorted column; the filter form keeps the order.
- **Table helper:** `.gp-num` (right-aligned, tabular digits, TB-6), `gp_th_time()` / `gp_tz_label()` (the zone in every time header, TB-11), `gp_trunc()` / `gp_cut()` (cut with the full value on hover and tap, TB-8, TB-9: Change history values), `.gp-table-long` (sticky header), `.gp-table-cards` (phone cards with column names: Users, IP lists, Your labels, TB-7), row actions named with their row (TB-10: Users, IP lists, Your labels, Temporary decisions).
- **Dashboard:** every alert links to the place that fixes it (UX-16; a link into the collapsed Details opens it); the 7-day chart tab is sent in a `<template>` and drawn when opened (PF-3); the chart SVG and its change markers are `role="group"` (RA-18); the Details tiles no longer repeat the four top cards' totals; the monitoring-exclusions note is one paragraph again.
- **Bug fix (backend), PF-1:** a live crontab check that gave no report was not cached, so a host that forbids `crontab -l` started bash and Python on every dashboard and Jobs view. `gp_cron_check()` (`panel/health.php`) now caches the empty result for the same 5 minutes; *Check again* bypasses it.
- **Tests:** panel self-test, a P4 section (`gp_logp_row` plain / gz / wrong id / mid-line / outcome line, the route, the list without panels, one Details per row, table roles, pager names, the fragment per role, the sort helpers, `keep`, `gp_trunc` / `gp_tz_label`, Live modal, UX-16, PF-3, RA-18, the tiles) and PF-1 (5 checks; 4 fail on 2026.11.53); the XSS checks now run over the page plus the on-demand fragment. `panel-ux-test.js`: a P4 block (Details fetch once and toggle, the no-JavaScript page, 404, Live button and modal, Users sort, phone cards, the lazy chart tab, a Details link). The layout test opens Details before it checks the quick actions; the sweep skips visually hidden content.
- **Docs:** docs/09 (*Round 8 P4*), `docs/design-system.md` (the table helper), `docs/ui-audit.md` (*Fixed in P4* notes), `docs/ui-roadmap.md` (progress table). Screenshots at 375, 768, 1280 and 1440 px are in the pull request.

## 2026.11.53

Round 8 P3: the filter system ([docs/ui-roadmap.md](docs/ui-roadmap.md#progress-table), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p3-filters-20261153)). Config keys, setting names, routes, query parameters, log fields, reason codes, CLI commands, cron jobs and file formats are unchanged; nothing on the guard's request path changes. Server-side filtering, the Request log's day pager, *Share link* and *Export CSV* behave as before. Auth, roles, CSRF, escaping and the updater are unchanged; the ACL map gains one POST action (`account`, `do=filters`, operator and up). One new file is written: `data/panel/filters-<username>.json`.

- **One filter bar** (`gp_fbar_html()`, `gp_filter_form_html()` in `panel/filters.php`, the drawer script in `panel/views/layout.php`): quick fields, *More filters* (opens when one of its fields is in use, with a count), *Apply* / *Clear*, the page's own buttons, a chip for every key in the URL with *Clear all* (FL-3). On a phone the fields open in a full-screen drawer behind *Filters (N)*, with Apply and Clear pinned to its foot (TB-3, UX-11). Field-aware controls: selects for Action, Method, Response status, Bot verification and Token; a searchable country pick list; the reason multi-select; name + value for Query parameter; text for Path, User-Agent and IP. Used by the Request log, Live traffic, Rules, IP lists (Lists and Entries), Temporary decisions, Change history, Look up a visitor and Users.
- **Request log and Live traffic** share one field list (`gp_log_filter_fields()`); both now offer the effective score range (`esc_min` / `esc_max`) and Operator temporary decision (`ovr`), and Live also Test mode, Would be stopped and Control group (FL-3, FL-4). The base-score tip says it is not the score the list shows (FL-4).
- **Saved filters** per user on the Request log and Live traffic (administrator and Monitoring operator): save, load, rename, delete; at most 50; `data/panel/filters-<username>.json`, written under a lock and replaced atomically; each change audited (`filter_save`, `filter_update`, `filter_rename`, `filter_delete`). New file `panel/savedfilters.php`; the `account` route in `panel/index.php` handles `do=filters`; `panel/acl.php` allows it to the operator.
- **Rules:** the filters are above the cards and keep the *All / Active / Test / Quiet* chip (`show`) (FL-9).
- **IP lists:** Type, Mode, Status and Family are pick lists with the table's words (*On* / *Off*, *IPv4* / *IPv6*; the URL values stay `enabled` / `disabled`, `v4` / `v6`); a filtered empty entry list says so (FL-12).
- **Change history:** the Event pick list is one registry of every event the panel writes (`gp_audit_events()` in `panel/config_io.php`; it had 24 of them), and Actor offers the actors seen (`gp_audit_actors()`) (FL-8).
- **Look up a visitor:** "No rows match the filters" when a filter emptied the list, and a link to the Request log with `ip=` / `dev=` and the same filters (FL-10).
- **Bug fixes (backend):**
  - FL-11: `act=ALLOW` gave no rows. The action filter now compares without case and keeps the link and chip in small letters (`gp_filter_parse` option `lc` in `panel/filters.php`; `gp_log_filter_spec` in `panel/data.php`).
  - FL-5: Live traffic's first load kept the newest 300 rows **read** and filtered afterwards, so older matches in the window were lost. `gp_live_initial` (`panel/live.php`) now filters while it reads backwards, keeps the newest 300 **matches**, and returns `capped` when its 2 MiB budget ended before the start of the window; the page shows a note.
  - FL-6: Temporary decisions read at most 200 keys and filtered afterwards. `gp_overrides_list` (`panel/data.php`) filters during the scan and reports `capped`; the page shows "N+ (capped)" instead of "N / 200" (`panel/index.php`, `panel/views/overrides.php`).
  - FL-7: Live traffic retried a login redirect for ever and kept saying "Waiting…" when everything was filtered out. A redirected or non-JSON answer now stops polling with `live_err_session`; zero matches says how many rows were read (`live_empty_n`).
  - FL-13: Live traffic remembers the refresh interval and rows kept in this browser and says compressed days need the Request log.
- **CSS:** `.gp-fbar*`, `.gp-range-group`, `.gp-ms-search`, `.gp-chip-clear`, `.gp-sf*`; the unused `.gp-rmore` removed. `app.css` rebuilt with Tailwind 3.4.17.
- **Tests:** panel self-test, a new section (FL-3, FL-4, FL-6 view, FL-7, FL-8 (every event written is in the registry), FL-9, FL-10, FL-11, FL-12, FL-13, the controls, the bar, the Request log and Live views, saved filters: cleaning, paths, save / update / rename / delete, refusals, 50 limit, audit, lock and atomic write, the route), FL-5 (rare matches, the cap, hidden rows, the 2 MiB note) and FL-6 (filter during the scan, capped, with Redis). Two older checks were updated for the new ACL action (the operator may now post its own saved filters) and one for the field list that moved to `panel/filters.php`. Panel UX browser test: the drawer at 390 and 360 px, the bar on the desktop, chips and Clear all, saved filters as the operator, the country search, Live's session message and remembered interval. Panel layout test: its Live and Request log steps open *More filters* (and the drawer on a phone) before they change a field there, and its multi-select checks moved from Action and Method (now pick lists) to Reason codes.
- **Docs:** docs/09 (*Round 8 P3: filters*), `docs/design-system.md` (the filter bar), `docs/ui-audit.md` (*Fixed in P3* notes), `docs/ui-roadmap.md` (progress table), README (ACL table). Screenshots at 375, 768, 1280 and 1440 px are in the pull request, not in the tree.

## 2026.11.52

A bug the operator reported in the IP list editor. Config keys, routes, POST fields, file formats and the guard's request path are unchanged.

- **IP lists: a line deleted in the editor is removed.** *Edit* opens with every entry of the list in the box, but the mode was always *Add these*, so a deleted line was just not added again: the preview said "Removed: 0", the save said "List saved" and the entry stayed. The editor now preselects *Replace all* whenever the box holds the whole list (an empty list, or one too big to show, still opens with an empty box in *Add these*); deleting a line removes that entry after the preview ("Removed: 1") and Confirm. Backend: the `iplists` edit page in `panel/index.php`. The browser test that expected *Add these* preselected now expects *Replace all*, and a new one deletes a line and checks it is gone. This is the second half of ui-audit F-5.
- **IP lists: comments survive an edit.** Every save from the editor (and the Entries tab) rewrote each line from the parsed entry: `# expires=2026-11-30` became `# expires=2026-12-01T00:00`, and any other text after `#` (`# customer A, ticket 4711`) was dropped. The parser now keeps each entry's comment as written and the save writes it back, so opening *Edit* and confirming without a change leaves the file byte for byte, and deleting one line leaves the other lines as they were. In *Add these* (and the Entries tab), a bare line for an address the list already has no longer wipes its comment. Backend: `gp_ipl_parse_text`, `gp_ipl_entry_line`, `gp_ipl_apply` in `panel/iplists.php`; the file format is unchanged. Full-line comments (a line that is only `# ...`) are still not kept on a save, as before.
- **Tests:** panel self-test, a Replace-all round trip with expiries and comments (unchanged, then one line deleted) and Add these keeping a comment; the 2026.11.4x check that expected the normalised `expires=...T00:00` now expects the comment as typed. Panel UX browser test, the same round trip through the editor (Edit, no change, Preview, Confirm; then delete another line).

## 2026.11.51

Round 8 P2: forms ([docs/ui-roadmap.md](docs/ui-roadmap.md#p2-forms), [docs/09-ADMIN-PANEL.md](docs/09-ADMIN-PANEL.md#round-8-p2-forms-20261151)). Config keys, setting names, routes, query parameters, POST field names, log fields, reason codes, CLI commands, cron jobs and file formats are unchanged; nothing on the guard's request path changes. Auth, roles, CSRF, permission checks, escaping and the updater are unchanged. The forms send two new hidden fields: `base_updated_at` (rule editor) and `base_version` (IP list editor).

- **One form behaviour everywhere** (an inline script in `panel/views/layout.php`): a POST form is locked while it is sent (the pressed button disabled and busy, a second submit cancelled; a form a confirm dialog stopped stays usable) (F-13); the editors marked `data-gp-form` (Settings, rule, IP list and feed editors, Config file, Create user) ask before the page is left with unsaved changes (F-12); a refused save shows one error summary above the form, with links to the fields, that takes the focus (F-16).
- **What-if test:** *Apply these values* and *Run on all data* redirect to the result page with the same values (`run=1`), so a reload sends nothing again (F-9). Backend: `panel/index.php` (the `replay` route), `gp_replay_query()` in `panel/replay.php`.
- **Temporary decisions:** an empty identity, a malformed one and Redis being down each have their own message, and the typed identity is kept (`?new=`); *Clear* on a decision that is already gone says so (F-10). Backend: `gp_handle_override_post` in `panel/index.php`; `gp_override_clear` in `panel/data.php` returns the number of keys removed.
- **Users:** a refused *Create user* renders the page with the name and role kept (never the password) (F-6); the role and *Disable* / *Enable* are separate forms (F-17). Backend: the `users` route in `panel/index.php`.
- **Rules editor:** a save over a rule that changed since the page opened is refused and the input kept; *Save again* applies it (F-8). Priority, Expiry and Proof-of-work each have their own range message (F-7). Backend: `gp_rules_action` in `panel/rules.php`.
- **IP lists:** the same check for a list (a version of its settings and entries) (F-8); *Replace all* with an empty box empties the list, only through the preview, which says in red "Removes all N entries", and Confirm (F-5, decision D4); an unparsable entry says so instead of "refused by the safety caps", and a refused entry stays in the box (F-16). A clean preview no longer shows the "Some lines were not accepted" box with its tick, nor an error badge on the Editor tab (UX-15; it came with every preview: `panel/views/iplists.php`, and `gp_tabs_begin` in `panel/ui.php` takes -1 for "open without a badge"). Backend: `gp_ipl_version()`, `gp_iplists_save`, `gp_iplists_entry` in `panel/iplists.php`; the `iplists` route in `panel/index.php`. A refused feed says "Not saved: check the fields marked below" (`panel/feeds.php`).
- **Settings:** *Reset* confirms what it did (F-11); a value saved back to the config file value is removed from the panel settings file, so the field follows `guard/config.php` again (F-14, decision D3); an emptied number field is refused with a message instead of being ignored (F-15); an emptied crawler list or honeypot path has a plain message, the second "A value is invalid" banner and the dead "Pending changes" card are gone (F-16). Backend: `gp_file_config()`, `gp_config_save`, `gp_settings_read_post`, `gp_overlay_msg` in `panel/config_io.php`; the `settings` route in `panel/index.php`.
- **Health and tasks:** an unknown task type has a translated message (F-16; `panel/index.php`).
- **Read-only roles (UX-2):** Monitoring operator and Demo see no *New …* buttons on Rules and IP lists, *View* instead of *Edit*, an editor with a "Read only" line instead of a greyed-out Save, and no *Quick block* on *Look up a visitor* and the Request log.
- **CSS:** `.gp-btn-busy`, `.gp-err-list`, `.gp-readonly-note`; `app.css` rebuilt with Tailwind 3.4.17.
- **Tests:** panel self-test (F-5 ×3, F-6 ×2, F-7 ×2, F-8 ×5, F-9, F-10 ×2, F-11, F-12 / F-13 ×2, F-14, F-15, F-16 ×3 (and the entries check now expects the right message), F-17, UX-2, UX-15); panel UX browser test (F-13 with the POST held, F-10, F-6, F-9, F-12 leave and save, F-15 / F-16, F-11, F-14, F-5, UX-2 as operator; `scripts/panel-layout-test.sh` passes the operator login to it); panel layout test: a refused Settings save shows one summary, focused, and no second banner.
- **Docs:** docs/09 (*Round 8 P2: forms*), `docs/design-system.md` (form behaviour, read-only roles), `docs/ui-audit.md` (*Fixed in P2* notes), `docs/ui-roadmap.md` (progress table; P2 item 5, the field-helper rewrite, moved to P5). Screenshots at 375, 768, 1280 and 1440 px are in the pull request, not in the tree.

## 2026.11.50

Round 8 P1: the foundation for the panel redesign ([docs/design-system.md](docs/design-system.md), [docs/ui-roadmap.md](docs/ui-roadmap.md)). Config keys, setting names, routes, query parameters, log fields, reason codes, CLI commands, cron jobs and file formats are unchanged; nothing on the guard's request path changes. Auth, roles, CSRF, permission checks and the updater are unchanged.

- **Design system:** `docs/design-system.md` writes down the tokens (extended, not replaced), the type scale, buttons (primary, secondary, danger, quiet; one primary per view), the field pattern, badges, alerts, empty / loading / error states, tables, dialogs, filters, and the responsive and accessibility rules.
- **Render helpers** in `panel/ui.php`: `gp_page_header`, `gp_breadcrumbs`, `gp_button`, `gp_field`, `gp_alert`, `gp_empty_state` (and `gp_fid` for unique field ids). The Dashboard, Settings and the new 404 page use them.
- **Menu in seven groups (NAV-7, decision D6):** Overview, Traffic, Protection (GeoIP moved here), Learning, Settings (with Config file under it), System, People (Users, My account). Every route is unchanged. Each item has its own icon (NAV-10); on Settings the highlight follows the tab, so the Never-check list lights up on `#set-paths` (NAV-1).
- **Page shell:** a *Skip to content* link and `main#main` (RA-7); the Demo / Monitoring operator banner comes after the page title (UX-14); an address that names a field inside a hidden tab opens the tab and scrolls to it (NAV-2); `scroll-padding` keeps a focused field clear of the top bar, the bottom bar and the Save bar (RA-6).
- **404 inside the layout (NAV-11).** An unknown `?r=` page answered a bare "Not found" (or 403 for a signed-in user); it now answers HTTP 404 with a *Page not found* page inside the layout and a button to the Dashboard. A known page the role may not open still answers 403, and both are still audit-logged. Backend: `panel/index.php` (the ACL deny branch and the final fallback), new view `panel/views/notfound.php`.
- **Settings:** the 14 tabs are a vertical sub-menu in four groups from 1024 px and a *Section* drop-down below it, every `#set-...` hash kept (NAV-3); each field says *From the config file* or *Set in the panel* with a **Reset** button next to it (the existing audited reset, one key); while the guard secret is not set (empty or `CHANGE_ME`) the three *Enforce* switches are shown off and disabled with a note saying why (F-2).
- **Layout fixes found by the new sweep:** the Request log (RA-1) and Live traffic (RA-2) rows use container queries, so their columns no longer collapse to 0 px at 768 to 1280 px next to the side menu; about 40 form controls on Account, GeoIP, IP lists, Auto-updated lists, Request log, Temporary decisions, Rules, Updates, Users and the What-if sliders now have a real label (RA-5, RA-10); the focus ring is the browser's own or a 2 px accent outline (RA-8); check boxes and help buttons have a 24 px target (RA-11). `app.css` rebuilt with Tailwind 3.4.17.
- **Tests:** `scripts/panel-sweep-test.js` (new, run by `scripts/panel-layout-test.sh`) opens every page at 768, 1024 and 1280 px and fails on page overflow, a column under 30 px, a control outside its box or a control in `main` without a name; it failed on master (RA-1, RA-2, RA-5) and passes now. Panel self-test: the helpers, the menu groups and icons, the skip link, the banner order, the 404 route, the Settings source / Reset and F-2. Panel UX browser test: skip link, RA-6 on a phone, NAV-1, NAV-2, NAV-11, F-2 and the field source with Reset. Panel layout test: the Settings sub-menu on desktop and phone, the banner order and the 404 page for each role.
- **Docs:** `docs/design-system.md` (new), docs/09 (*Panel words and the menu*, *Round 8 P1: foundation*), docs/15 (header), `docs/ui-audit.md` (*Fixed in P1* notes), `docs/ui-roadmap.md` (progress table). Screenshots at 375, 768, 1280 and 1440 px are in the pull request, not in the tree.

## 2026.11.49

Round 8 P0: the Critical and High panel findings that lose or misreport data ([docs/ui-audit.md](docs/ui-audit.md), [docs/ui-roadmap.md](docs/ui-roadmap.md)). Config keys, setting names, routes, log fields, reason codes, CLI commands, cron jobs and file formats are unchanged; nothing on the guard's request path changes. The Settings form sends one new hidden field per setting (`orig[KEY]`).

- **Settings no longer reverts settings the user did not touch (F-1, Critical).** Save wrote every field of the page, so a page opened before another change (another tab, another user, the Config file page) put the old values back. It now writes only the fields the user changed. A changed field that was also changed elsewhere since the page opened is not saved: the page names it ("Label (key)") and shows the value now in force; the other changes are saved, and Save again applies the typed value. Backend: the form reader moved from `panel/index.php` to `gp_settings_read_post()` in `panel/config_io.php` so the self-test can call it; the `settings` POST handler in `panel/index.php` uses it.
- **Bad "name: value" lines are refused (F-3).** In `log_sample_params` and `bot_suffixes` a line without a colon, a name or values was dropped without a word; it is now refused with its line number and nothing is written (`gp_parse_params` in `panel/config_io.php`).
- **IP lists editor keeps the input (F-4).** A save refused for the name or the entries emptied the pasted entries; the form now keeps them and the chosen mode (`panel/iplists.php`, the draft).
- **Request log: Export CSV (this page) and Share link carry the view (FL-1, FL-2).** Both used the newest page; they now carry the position or jump time, the page size and the exclusions toggle, so the CSV has the rows on screen and the link opens the same page (`panel/views/logs.php`).
- **Dashboard summary by severity (UX-1).** The summary card was always green. It now counts the open alerts by level ("N Critical", "N Warning"), is red while a Critical alert is open and amber while only warnings are, and the attention list comes right under it with Critical alerts first (`panel/views/dashboard.php`, `panel/assets/app.src.css`, `app.css` rebuilt with Tailwind 3.4.17).
- **Docs:** `docs/ui-audit.md` and `docs/ui-roadmap.md` (Phase A audit, plan, answered decisions and the progress table), docs/09 (*What Save writes*, *Round 8 P0 fixes*), docs/15 (summary card and attention order); screenshots at 375, 768, 1280 and 1440 px are in the pull request, not in the tree (a soft rule: keep the release ZIP under 2 MB, PHP's default `upload_max_filesize`, so a host on PHP's defaults can install it; with the screenshots it was 2.8 MB and `update-prev-e2e` was refused by PHP's limit, not by the updater, whose own cap stays 30 MB).

- **Update page: PHP upload limit warning.** When PHP's own upload limit (the smaller of `upload_max_filesize` and `post_max_size`) is what binds and it is below 10 MB, the upload form says "This server accepts uploads up to N MB (PHP upload_max_filesize / post_max_size). Raise it in php.ini or the hosting panel." The updater's own cap stays 30 MB (`panel/update.php`, `panel/views/update.php`).
- **`scripts/test-all.sh`:** the HTTP matrix ran `scripts/verify-e2e.py` (rows 20a–c) with the first `python3` on PATH, which in a fresh container lacks the `redis` package, so the suite failed with "Redis is not reachable" on master too. It now puts the setup-dev.sh 3.11 virtualenv first on PATH for that suite when it exists.
- **`scripts/version-check.sh`:** with this entry CHANGELOG.md passes 64 KiB, and `git show | grep -q` under `pipefail` then failed at random (about 1 run in 6: `grep -q` stops at the match and `git show` dies of SIGPIPE). `grep` now reads the whole file.

**Tests:** panel self-test (F-1 ×10, F-3 ×4, F-4, UX-1 ×4, the upload limit warning ×8), panel UX browser test (F-1 with two pages, F-3, F-4, FL-1 / FL-2 comparing the CSV rows with the table for five views, UX-1 at every width), `bash scripts/test-all.sh` in full.

## 2026.11.48

Testing moves from GitHub Actions to a local runner. Nothing an install runs changes: no guard, panel or analyzer code, config key, route, log field or reason code.

- **`scripts/test-all.sh`** runs every suite the CI workflow ran that the machine can run: `php -l` on every installed PHP version, the guard / panel / Logs pager / Redis self-tests (a throw-away `redis-server` on 6379 when none answers), the reason-code docs check, the VERSION / CHANGELOG check against `origin/master`, `bash -n` and shellcheck, Python `compileall`, the job status / logrotate / test harness / exposure-check self-tests, the access-log and analyzer self-tests on every installed Python, `rules-e2e`, `e2e-pipeline`, `observe-e2e`, `data-migration-e2e`, `update-e2e`, `update-prev-e2e` (previous release from git), the HTTP matrix with the byte-identity and monitor-mode checks, the browser challenge and the panel layout / UX tests in Playwright Chromium (1600 / 390 / 360 px), the real web server test where Apache or OpenLiteSpeed is installed, and finally that the working tree is unchanged. It ends with a table (suite, PASS / FAIL / SKIPPED, duration, the reason for each SKIPPED suite), writes it to `test-results/summary.txt` (git-ignored) and exits 0 only when nothing failed; a SKIPPED suite never counts as a pass. `--quick` runs only the fast suites, `--only REGEX` a subset, `-v` streams the output.
- **`scripts/setup-dev.sh`** (new, idempotent) prepares a machine for the run: shellcheck and redis-server, a Python 3.11 virtualenv with `analyzer/requirements.txt` (in `~/.cache/bot-guard/venv-py311`, outside the repository; production runs 3.11), and Playwright Chromium and Firefox with the installed Playwright.
- **Required suites FAIL instead of SKIP** when their tool or packages are missing, with the hint "run scripts/setup-dev.sh": shellcheck, `php -l` and the PHP self-tests on the installed PHP 8.x, the analyzer self-test on Python 3.11 (the virtualenv), and the Chromium browser tests. Every other suite may still be SKIPPED with its reason.
- **`scripts/panel-layout-test.sh`**: an early `exit` made its last check dead code. A PHP warning, notice, deprecation or fatal error logged while the pages were rendered now fails the suite again. The test server now logs every error level to that log, whatever the machine's `php.ini` says.
- **`.github/workflows/ci.yml`** has no automatic trigger any more (no push, pull_request or schedule): `workflow_dispatch` only, for a hand-started run of what the local run cannot cover (PHP 8.0 / 8.5, the Redis version matrix, Firefox, real Apache and OpenLiteSpeed). The `version-bump` job compares with `master`.
- **`CLAUDE.md`** (new): a new session runs `scripts/setup-dev.sh` first; before opening or updating a pull request, run `scripts/test-all.sh` in full, read the whole summary, fix every FAIL and paste the table into the pull request description; never report "CI is green". It lists the suites that are SKIPPED in the Claude Code environment and why.
- **Docs:** README §2.14 (the runner), §2.17 (the pull request rule replaces "CI must be green"), §2.5 (what "Tested in CI" means now), the CI badge removed; `docs/11`, `docs/14` (generated header) and `scripts/gen-reason-docs.php` name the local runner.

**Tests:** `bash scripts/test-all.sh` (full run; the summary is in the pull request).

## 2026.11.47

PR O3: small polish. Config keys, routes, log fields and reason codes are unchanged; the only additions are optional query parameters for the new filters (`qs`, `qs_op`, `qpn`, `qp`, `qp_op`). Nothing on the request path changes.

- **Query-string filters** in Live traffic and the Request log ([docs/09](docs/09-ADMIN-PANEL.md)): *Query string* contains / is / does not contain / matches regex on the raw logged query, and *Query parameter*: a name plus contains / is / does not contain on its value (e.g. `route` contains `psprosms`, `_route_` contains `product/`). They work with Export CSV, *Share link*, the day pager and *Top right now* (a new *Query strings* list), and show as removable chips. Live traffic now draws chips for all its filters.
- **Clean URLs**: every GET filter form leaves empty fields out, and an operator (`*_op`) goes only with a value (and not at its default). Old links with empty parameters keep working; without JavaScript the server ignores the empty ones.
- **log_skip_ips**: Live traffic and the Request log say "Requests from N networks in log_skip_ips are never logged (Settings > Log storage)", and a search for an address inside it says so instead of showing an empty table.
- **Chart change markers**: markers closer than about 60 px merge into one "N changes" marker; its tooltip (hover, focus or tap) and the "Changes in this period" list show each change. Markers now have a tooltip at all (they had `pointer-events: none`).
- **Where requests come from** left out traffic a block list stopped: those rows are written before the GeoIP lookup and have no `asn` (e.g. AS24940 Hetzner, 167.235.161.239, ~37,000 requests). The snapshot now looks such rows up in `geo/asn.bin` / `geo/country.bin` for the network and country lists, and the Request log's network filter does the same, so stopped traffic shows in its network.
- **Models card**: the dashboard showed the classifier as "ready" while the Models page said "not eligible"; it now shows the same eligibility (not eligible, with the reasons as a tooltip).

**Tests:** panel self-test (query-string matching and parsing, chips, the query parameters in shared links and the CSV export, log_skip_ips hits, merged markers, the Models card), `analyzer/selftest.py` (stopped rows count under their network), browser layout tests.

## 2026.11.46

PR O2: the dashboard and the Rules page in plain words. Labels and layout only: config keys, setting names, routes (`?r=...`), POST fields, log fields, reason codes, CLI commands and API answers are unchanged. Nothing on the request path changes.

**Dashboard, top to bottom** ([docs/15](docs/15-DASHBOARD.md#150-the-page-top-to-bottom-20261146))
- Header: "Last 24 hours · refreshed N minutes ago · <time zone>", the mode pill (`Active`, or `Test mode — only N rules and M block lists are active`) and **Pause all protection** (the kill switch, same confirmation).
- A summary sentence from the snapshot ("270,274 requests today. About 1 in 4 came from bots (66,173). 41,531 were stopped. 2 things need your attention."), the last part linking to the attention section.
- Four cards: all requests (vs the previous 24 h), from bots (share, and how many would be stopped if every check were active), stopped (blocked + rate-limited + failed checks), browser checks (On / Off / N %, with the rollout guide when Off).
- **People and bots, per hour** (24 h / 7 d): stacked people / bots let through / bots stopped, a dashed line for the same hour last week, change markers from the change history (a rule or list switched mode, settings saved, an update, pause / resume), a tooltip with the exact numbers (hover, focus or tap), and every hour a link to the Request log at that hour. Drawn by the existing inline-SVG chart code; the tooltip is about 2 KB of plain inline JavaScript on the two dashboard pages only (no library, no `.js` file, no CDN).
- **Biggest bots today**, grouped by bot family (the matched rule's value, a known tool or bot name, else "Chrome 120 on Windows"), with network, addresses, requests, a Stopped / Would be stopped / Allowed pill and a Details link to the Request log.
- **Where requests come from**: the top networks with their name (the GeoIP ASN organisation, else `AS12345`) and kind from the editable `geo/asn-kinds.txt` (`ASN,kind,short name`, seeded with MCI, Irancell, Rightel, Iran Telecom, Hetzner, OVH, DigitalOcean, Amazon, Microsoft, Google Cloud, ArvanCloud), and a people-vs-bots bar.
- **Needs your attention**: the alerts in plain words with their own buttons (a failing list: *Try again* / *Remove this list*; the bot model below its gates: *Mark customers*).
- Everything the dashboard showed before is under a collapsed **Details** section.

**Rules page** ([docs/09](docs/09-ADMIN-PANEL.md#the-rules-page-20261146))
- Filter chips with counts: All · Active · Test mode · No matches in 7 days.
- One card per rule: name, Active / Test mode pill, a plain sentence ("**Block** visitors whose browser name contains **curl/**"), requests in 24 h and 7 days, last match. The starter rules keep their names and get sentences too.
- The editor: a side panel from 1280 px, below the list on narrower screens. **When**: field, match type, values, "+ Add another condition". **Then**: Block · Browser check · CAPTCHA, and Test mode / Active as large choices (Active keeps its acknowledgement). **What this rule would catch**, on demand only: requests in 7 days, addresses, browser-like User-Agents matched, the top User-Agents.

**Analyzer:** the snapshot adds `dash.lastweek` (24 hourly totals a week earlier; it reads 8 days) and `dash.families`; the GeoIP compile writes `geo/asn-names.json`. Row store unchanged (no rebuild).

**Roles:** Demo sees the new header, summary, cards and chart without links, markers or alerts; the Monitoring operator sees everything with today's permissions and no longer the Pause / Resume button the server refused for it.

**Tests:** panel self-test (the dashboard numbers equal the snapshot, the summary for zero / small / large, change markers from audit entries, bot families on the page, ASN name and kind fallback, a sentence for every condition type and action, preview on demand only, roles), `analyzer/selftest.py` (bot families, the same hour last week, rule tokens, `asn-names.json`), and the browser layout tests at 1600 / 390 / 360 px.

## 2026.11.45

PR O1: plain words, a grouped menu, design tokens. Labels only: config keys, setting names, routes (`?r=...`), log fields, reason codes, CLI commands, cron job names and API answers are unchanged. Nothing on the request path changes.

**Menu in five groups** (side menu and the phone's More sheet): Overview (Dashboard) · Traffic (Live traffic, Request log, Look up a visitor) · Protection (Rules, IP lists, Temporary decisions, Never-check list) · Learning (Bot-detection models, What-if test, Your labels) · System (Health and tasks, Updates, Settings, GeoIP, Users, Change history, My account, Config file). Each group is a labelled group for screen readers; the current page is `aria-current`. "Never-check list" opens the Settings tab with the exemptions (`settings#set-paths`).

**Plain words everywhere in the panel** (`panel/lang.php`): Monitor -> Test mode, Enforce -> Active, partly enforcing -> Partly active, Would act if enforced -> Would be stopped, Challenge -> Browser check, kill switch / Stop the guard -> Pause all protection, Identity -> Look up a visitor, Temporary blocks & allows / Overrides -> Temporary decisions, Exempt paths / params -> Never-check list, Replay -> What-if test, Rollout readiness -> Ready to switch on?, Holdout -> Control group, Observe tokens -> Silent visitor ID, Challenge share -> Check only N % of visitors, Behaviour reputation -> Past-behaviour score, Anomaly level -> Unusual-behaviour score, Classifier level -> Bot-model score, Operator ground truth -> Your labels, Feeds -> Auto-updated lists, Degraded mode -> Quick pass (database busy), Audit trail -> Change history. Job names: Crawler check (`verify`), Dashboard refresh (`snapshot`), Nightly learning (`nightly`), Log compression (`logrotate`), Weekly model training (`train`), Weekly bot-model training (`train-clf`), GeoIP update (`geo`), List updates (`feeds`), Weekly report (`report`), each with its cron name in grey. Table: docs/09.
- Every settings field keeps its key in grey monospace under the label and now also at the end of its `?` tooltip.
- Status pills: Test mode amber, Active green (Rules, IP lists, the dashboard strip).
- The allow list an auto-updated list manages is named `Auto-updated: <name>` (was `Feed: <name>`); its id is unchanged.

**Your labels** (new page, `?r=labels`): every operator label (`analyzer/ground-truth.txt`), newest first with the date and user the panel wrote, and the label counts. Monitoring operator: read; administrator: a Remove button per row (audit-logged, the same write as on Look up a visitor). Permission map: GET operator, POST admin.

**Design tokens** (`panel/assets/app.src.css`, the one stylesheet; same names in light and dark): ground `#F5F6F8`, cards `#FFFFFF`, border `#E3E6EA`, text `#14181F`, muted `#5B6472`, accent `#0E6B4B` / tint `#E7F3EE`, warning `#8A4B00` on `#FFF4E5`, danger `#8F1D3A` on `#FDE8EC`, chart colours for the dashboard (people `#3B6FD8`, bots let through `#F2994A`, bots stopped `#8F1D3A`, comparison `#8A93A0`), radii 8 / 12 px, spacing 4-32 px. System UI font (no download). No new framework and no new runtime dependency; `app.css` is rebuilt from the same source as before.

**Tests:** panel self-test (glossary in place and no old word left in any label, menu groups per role, Your labels for admin / operator, job names, tokens), the browser UX test (five groups in the side menu and the More sheet, the order, Never-check list link) and the layout test at 1600 / 390 / 360 px.

## 2026.11.44

PR N: an honest classifier. The classifier's reported precision 0.996 / recall 1.000 (5,352 bot sessions from 8 addresses against 18 human sessions) was what random features gave too. Nothing on the request path changes; the guard's decision code is untouched.

**Evaluation** (`analyzer/classifier.py` `train_report`)
- Split by identity (device id, else address), stratified by class: train / validation / test; no identity in two parts (a class with fewer than 3 identities is not trained).
- The threshold is chosen on the validation identities; every reported number is from the test identities, counted per identity (a device's verdict is its highest session level) with the session-level confusion matrix next to it.
- Class weights: both classes weigh the same, every identity within a class the same.
- The human false-positive rate with its one-sided 95 % upper bound (Clopper-Pearson); "meaningless" until the bound is 5 % or less.
- A behaviour-only model (without `script_ratio`, `few_hdr_ratio`, `no_al_ratio`, `score_mean`, `outcome_cov`) on the same split, and a time-forward check when the identities span two days or more.

**Gates** (Settings -> Analyzer: `clf_min_human_ids` 300, `clf_min_bot_ids` 50, `clf_max_identity_share` 0.10; plus 2 bot label sources and test precision >= `clf_target_precision`)
- Below them a candidate is still written but **not eligible**: it cannot be promoted (`ctl.py`, the panel, the worker) and Settings / the config file editor refuse to switch `signals.clf` on, with the failed gates as the reason. Switching it off is never refused.
- Every classifier trained before this release is not eligible. With `signals.clf` on and a non-eligible live classifier, nightly writes no clf verdicts and warns, and the dashboard says so.

**Promotion**
- The classifier is trained only to the candidate path, also on a fresh install: no automatic first promotion.
- After training, nightly replays the last 7 days with the candidate's levels and `signals.clf` on (`replay7`: stricter decisions and identities, of human- and bot-labelled identities). Promotion requires it: the Models page shows it on a confirmation step (the job carries its time, and the worker refuses a candidate retrained since); `ctl.py promote-model clf` prints it and asks (`--yes` to confirm without a terminal).

**Models page**: label counts by identity and by session, per class and source; the gates line by line; the confusion matrix of the test identities, the human FPR with its upper bound, the behaviour-only model next to the full one, the time-forward check; the candidate's 7-day Replay. Operator ground truth `identity,0` counts as human with no handshake (it already did; now tested and shown).

**Tests** (`analyzer/selftest.py`, `scripts/panel-selftest.php`): the noise experiment (5,352 vs 18, random features) is NOT ELIGIBLE with a meaningless FPR; no identity leaks across the split in 40 random data sets; class weights; the FPR bound; an old bundle is not eligible; nightly trains a candidate only, with identity counts and the Replay; the worker refuses an unconfirmed promotion; Settings and the file editor refuse `signals.clf`; the Models page shows every part.

Upgrade, rollback and what to expect: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.11.43

PR M: observe tokens in monitor mode and a percentage canary for the challenge. Both are off until an administrator switches them on: with the defaults (`challenge.observe_tokens` off, `challenge.pct` 100) no decision, header, cookie, log field or Redis key changes.

**Observe tokens** (Settings -> Tokens and challenge behaviour -> *Issue observe tokens while challenges are not enforced*, `challenge.observe_tokens`, default off)

- In monitor mode nobody was served the check page, so nobody had a token: no device id, no device budgets, no ml / reputation / classifier verdicts, and the analyzer's sessions were keyed by carrier-NAT addresses. With the setting on, a token-less **GET page view** that the guard lets through without serving its challenge (the shadow-allow branch: monitor mode, or outside the challenge share) gets a level-`o` token: the same cookie (name, `HttpOnly`, `SameSite=Lax`, `Path=/`, `Secure` on https, lifetime `token_ttl`), no proof of work, no extra page, no redirect, no Redis. Never on POST / HEAD, XHR or `fetch()` (X-Requested-With, `Sec-Fetch-Mode` other than `navigate`), a request without `text/html` in Accept, an exempt path, a static file, a known crawler (unless refuted), a link-preview fetcher, the holdout, or with the secret unconfigured.
- The next requests carry `tok=o` and the device id: the device counters (`rd`, `rdh`, `rdd`), the ml / reputation / classifier reads and the analyzer's device-keyed sessions work as for a real token. The row of the response that set the cookie has `ot=1`.
- An observe token **never** satisfies a challenge: the global challenge, enforced Challenge / CAPTCHA rules and temporary overrides compare with a real token (`tok=v`) and serve the real page.
- A visitor that solves a real challenge (proof of work or CAPTCHA) keeps its observe device id, but only when Redis confirmed the single-use nonce claim (`OK`); otherwise the id comes from the nonce as before (observe tokens are free, so without the claim one solved nonce could become many device ids).
- **Page caches:** the response that sets the cookie is sent with `Cache-Control: private, no-cache="Set-Cookie"` and `X-LiteSpeed-Cache-Control: no-cache`, and a header callback re-checks just before the headers go out, so an application or LiteSpeed Cache plugin that marks the page `public` cannot make it cacheable; the application's stricter `no-store` is kept. Only that one response is touched.
- Switched off, existing observe cookies are ignored at once (`tok=b`, exactly what 2026.11.42 made of them).
- Cost (bench, see the PR): the response that sets the cookie adds one HMAC and no Redis; each later request of an observe-token holder goes from 10 to 26 Redis commands in the same two round trips (7 GETs and 3 counters per device).
- Dashboard: the Requests tile shows the share of requests with a real token, an observe token and none; Logs / Live show `tok` = *observe token (device id only)*.

**Challenge share** (Settings -> Enforcement -> *Challenge share (%)*, `challenge.pct`, 0-100, default 100)

- While `enforce.challenge` is on, the guard's own challenge (the built-in challenge of a token-less request and the headless escalation to a CAPTCHA, `captcha.escalate_score`) is served only to this share of visitors. The rest are let through and logged as monitor-only with the new reason **`SH_CANARY`**, counted under *Would act if enforced*. Enforced Challenge / CAPTCHA rules, IP lists and temporary overrides stay at 100 %.
- Bucket: a keyed hash (HMAC with a key derived from `secret`) of the device id when the request carries a token (real or observe), otherwise of address + User-Agent hash. A visitor stays on the same side; an observe token given to a visitor outside the share is drawn so that its device id is outside too.
- Mirrored in `analyzer/decision.py` (`served`, `share_ident`, `share_bucket`, `share_in`; parity-tested case by case). Replay prints what the guard would SERVE under the baseline and the candidate (`--set challenge.pct=10`, `--set enforce.challenge=true`), bucketing each logged visitor with the share key it reads over the analyzer's credentials pipe (never the secret).
- Dashboard: Protection state shows "challenge N %" (and "observe tokens on"); the Challenge and CAPTCHA funnel says its numbers are for the served share. With a share below 100 % the mode is *partly enforcing*.

**Tests:** `scripts/observe-e2e.sh` (new CI step: cookie and its attributes, cache headers against a page the application marks public, every exclusion, counters and verdicts per device, never a pass, kept device id, 0 / 50 / 100 %, rules and overrides at 100 %, Replay agreeing with the guard row by row); guard and panel self-tests; PHP / Python parity of `gv_served` and the share; "would act" table cases. `scripts/bench-gv-run.sh` has `--tok`, `--observe`, `--pct` and prints Redis commands per request.

Upgrade, rollback and what to expect: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.11.42

Panel UX for production monitoring (PR L) and seven findings from production (2026.11.40). Nothing in the guard's decisions, log fields or Redis keys changed.

**Fixes found on production**

- **"Would act if enforced" counted the built-in check page (about 90 % of the requests).** Production showed 214 026 of 237 633 requests as "would act" with 0 rules and almost every score at 0. What was counted: every shadow row whose action was a block, a rate limit or a challenge. In monitor mode the guard still *intends* a challenge for every gated request that has no valid token (`gv_decide`), and since monitor mode never serves the check page, nobody ever gets a token, so every request of every visitor is that intended challenge. The number measured "requests without a token". A request now **would act** when a monitored block list matched it, a monitored rule matched it and the rule's action would apply to it (a block always; a challenge when there is no valid token; CAPTCHA unless a CAPTCHA-level token; a log-only rule never), the rate limit was over and not enforced, a proof-of-work / nonce rejection was let through, or the score block was not enforced (never for the holdout, which is never enforced against). The built-in check page is counted separately (`kpi.no_token`, shown under the tile and in Logs as *Would act if enforced: only the check page*). The same definition is in `analyzer/wouldact.py` (Dashboard KPIs, hourly chart layer, top-list mix) and `panel/monitor.php` (Logs filter `wa`, Live's "monitor only" colour); the shared table of cases is tested in both languages. A monitored rule that matched a request which had a valid token (so the row says `allow`) is counted now; it was invisible before. The analyzer's store is rebuilt once (version 2).
- **Background jobs card and Job health.** A required job that has not reached its first scheduled run is **not due yet** and an optional job with no crontab line (the report) is **not scheduled**: both neutral, counted in neither the healthy nor the unhealthy number ("N neutral" next to it), no alert. A job whose only warning is that the classifier is waiting for labels (`nightly`, `train-clf` with 0 positives) is **ok with a note**, never "did nothing useful"; status files written by an older analyzer are read that way too. A real warning next to it still counts.
- **The nightly result.** `devices_scored 0`, `ml_samples 0` and `ml_note "not requested"` every night were not a failure of scoring: ml, clf and reputation verdicts are keyed by the device id the guard puts in a token, and an install that has not enforced the challenge has issued no token, so no row carries one; and the nightly job trains only when no live model exists (the weekly `train` job makes candidates), so `ml_samples` is the size of a TRAINING sample and 0 on a night with no training. Verdicts are therefore written only for devices, as designed. The job now says so: an informational note "no verdicts can be written yet: none of the N identities carries a device id ...", and **every** run reports (it reported only a training run) `devices_scored`, `identities_without_device`, `ml_verdicts_written`, `clf_verdicts_written`, `reputation_written`, whether the live models loaded, and "no training this run" instead of "not requested".
- **Panel cookies.** The session cookie `gp_sess` is `SameSite=Lax` (a link from a mail or chat no longer lands on the login page), `gp_login_csrf` stays `Strict`, both `HttpOnly` and `Secure` on https. The code of 2026.11.40 already sent `Strict` for both (checked from the real headers); `SameSite=None` in a browser's tools means a proxy, a CDN rule or a security module between PHP and the browser rewrites the header. `scripts/panel-smoke.sh` now checks the real `Set-Cookie` headers (`Lax` / `Strict`, never `None`). The updater, `recover.php` and the known-device cookie do not use the session cookie (the updater runs through the signed-in POST, recovery through its one-time token): `update-e2e.sh`, `update-prev-e2e.sh` and `data-migration-e2e.sh` pass.
- **`cron-check.sh` started as root** read root's crontab and reported every job missing. It now notices that it runs as root on an install another user owns, does not read root's crontab, names the owner (`sudo -u <owner> bash scripts/cron-check.sh`) and exits 2; the JSON says `wrong_user`; `--as-root` checks root's crontab on purpose.
- **CI:** Python 3.11 (the production virtualenv, 3.11.18) is in the `python-tests` matrix next to 3.9 and 3.13.
- **Log storage card.** It shows how many closed days still wait for compression, their size and the reason the rotation job recorded (`skipped_notes`), and the **projected disk use counts every closed day at its compressed size** (a day not rotated yet is estimated with the ratio measured on the newest archives, 12 % when there is none), so one uncompressed day no longer inflates it.

**Panel UX (PR L)**

- **Phone and tablet menu.** The bottom bar is *Dashboard, Live, Logs, Blocks* and **More**, a sheet with every page the role may open in the order of the side menu (Live requests was unreachable on a phone). Every control is at least 40 px high below 1024 px. Browser test at 390 px and 360 px (every page: no horizontal scroll, no clipped button or table, tap targets, the sheet complete and inside the screen).
- **IP list editor.** *Edit* opens with the current entries in the box (up to 5 000 lines, `ipl_editor_lines` in `panel.config.php`; a bigger list gets a notice, the download and the Entries tab). Three modes, **Add these** (default) / **Replace all** / **Remove these**, and a **preview** (Added / Removed / Unchanged, nothing saved) before *Confirm and save*; audit-logged with the mode and the counts. The Entries tab has a remove button per entry and an *add one entry* box. `# expires=` comments are now kept on save (they were dropped, which made a temporary entry permanent). The "I know what I'm doing" box is **Keep entries the safety caps would drop**, with a tooltip listing exactly what it keeps, and the list's name must be typed to confirm.
- **Monitoring exclusions** (Settings -> Monitoring): hide requests to the panel, exempt paths, requests from allow lists (pick lists, default every enforced one), the server's own addresses (found automatically plus your own list) and verified crawlers, in the Dashboard, Live and optionally Logs. Defaults: panel, server and enforced allow lists. Every view says how many requests it hid and links to show them; the Dashboard says its numbers exclude them. The snapshot applies them (`analyzer/exclusions.py`); a change of the selection makes the next run rebuild the store's days once.
- **Country flags** (local circle-flags SVGs, MIT, in one versioned `flags.css` loaded only by pages that show a flag) next to country codes in Logs, Live, Identity, the Dashboard and the GeoIP tester; the code stays as text, the name is the title, no emoji, no outside request.
- **Logs navigation.** A day picker, *Jump to time*, *First / Older / Newer / Last*, page size 50 / 100 / 200 / 500, "rows X-Y of ~N in this day (filtered)"; the position is a byte offset in the URL; compressed days are readable (streamed, with a note). `scripts/logpage-selftest.php` covers a 6 MB day and a `.gz` day.
- **Dashboard.** Top lists and KPIs respect the exclusions; a "Who is the busiest client?" hint above the top addresses (requests, country, AS, first / last seen, User-Agents, paths).
- **Operator labelling.** *Label as bot* / *Label as human* for an address and for a device, in the request details of Live and Logs and on the Identity page, with the current label shown, *Remove label*, and an audit line for every change (`label_set`, `label_remove`, with the old and the new label). There was no panel mechanism, but the store already existed: the classifier's operator ground truth is the file `analyzer/ground-truth.txt` (`ground_truth_path`; one `identity,label` per line, 1 = bot, 0 = human), read by `analyzer/labels.py` and counted as "operator ground truth" / "human-labelled sessions" by the nightly run and the Models page. The buttons write THAT file (lock, atomic rename, every other line kept, at most 5 000 labels); there is no second store. Administrators only: the Monitoring operator and Demo roles get no buttons and the POST is refused by the permission map. A label is read by the next nightly run; it changes no decision.
- **`log_skip_params`** (Settings -> Log storage): the shape and the matching of `exempt_params` (`route: newcheckout/shipping/save`, a prefix match, only on `exempt_params_paths`), for routes behind `/index.php` that should not be written to the log. The request is decided as before; only its log row is left out. Default empty, and free while empty (one `gv_is_exempt` call, the same function). Tested against `gv_is_exempt` itself.
- **Block / Challenge this User-Agent** from the request details of Live, Logs and Identity (administrators only): opens the existing Rules form prefilled with "User-Agent contains `<token>`" (a token chosen from the User-Agent, editable: `ItechoPriceUpdater/1.0` gives `ItechoPriceUpdater`; a plain browser User-Agent gives none), action Block or Challenge, mode **Monitor**. *Preview* shows the requests it would have matched in the last 24 h and 7 d (plain and compressed days, verified crawlers not counted, within 12 s / 1 GiB, and it says when it stopped early) and the five most frequent distinct User-Agents among them, flagged when they look like a browser. The engine matches case-insensitively. The server refuses a token under 4 characters and one that matches a browser word (Mozilla, Chrome, Safari, AppleWebKit, Gecko, Mobile, and Firefox, Opera, MSIE, Trident, Android, iPhone, Windows, Linux ... either way round). The save, the validation and the audit line are the Rules page's own; there is no separate User-Agent list.
- Fixed comments and texts that these changes made false: README tile description and the IP-list safety-cap checkbox name (README, docs 06 and 09), docs/15 (`would_act`, the chart layer), docs/09 (the session cookie attributes, the Live toggle), `ipl_h_text_edit` ("pasting REPLACES"), the layout and `index.php` cookie comments, `gp_live_class`, the `OUTCOMES` comment, `gp_job_defs` state list.
- Upgrade, rollback and what to expect: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.11.41

Hotfix for 2026.11.40: log rotation still compressed nothing on production (Nov 30 03:40 and a manual run as the cron user).

- **The loop over the day files never ran: process substitution fails on the production host.** The `bash -x` trace of a run as the cron user shows `guard-logrotate.sh: line 183: /dev/fd/62: No such file or directory` (and the same at line 219, the retention loop). The script read its file lists with `done < <(find ...)`, and bash needs `/dev/fd` for that; the host (CageFS) has none, so the loop read an empty stream, never ran (`skipped_live 0`, `compressed 0`) and the run still ended "ok", exit 0. The live file was found anyway because that line used an ordinary pipe. `sort -z` works on that host (checked with `od -c`); an earlier guess blamed it, and the test for it is kept as a general safety. Both loops now walk one plain-text listing held in a variable (a pipe and a variable, no `/dev/fd`, no NUL separators), restricted to real day names (`guard-YYYYMMDD.jsonl`; a stray `guard-backup01.jsonl` is neither the live file nor a day to compress). No other cron script uses process substitution (a test keeps it that way). Why the manual run of Nov 26 07:38 worked is not known from the files: it needs `/dev/fd` to have existed then.
- **A quiet "ok" is no longer possible.** After the loop the script checks that every finished day file that is still plain was reported as waiting for the idle window; anything else is a failure (exit 1, a failed job on the dashboard, the reason in `failed_notes`).
- Tests: `logrotate-selftest.sh` runs the rotation in a mount namespace with `/proc` unmounted, so `/dev/fd` is missing as on production (fails on 2026.11.40 with 0 compressed and exit 0, passes now); a static check that no cron script uses process substitution; a `sort` that rejects `-z`; a stray non-date `guard-*.jsonl`.

## 2026.11.40

Hotfix for 2026.11.39 (production runs 2026.11.38). Three things; nothing else changed.

- **The 2026.11.39 ZIP could not be installed by the in-panel updater of 2026.11.38.** The 2026.11.38 updater refused it with "The ZIP contains a file outside the expected project folders: data/.gitkeep": 2026.11.39 shipped a `data/` folder that only its own updater knows, and the updater that is already installed judges the next ZIP. `data/` is no longer in the repository or the ZIP. The panel creates `data/` and `data/panel/` itself on the first load (mode 0700, each with a deny `.htaccess`; `panel_data_dir` still moves it), and the 2026.11.39 migration of `users.json`, `audit.jsonl` and `jobs-seen.json` works when `data/` does not exist yet (tested through the 2026.11.38 updater). New CI job and test `scripts/update-prev-e2e.sh`: it installs the previous release (found in git), uploads the ZIP of the tree being tested through that release's Update page, applies it and checks the result, so a ZIP the previous updater refuses fails CI.
- **Log files stayed uncompressed.** The code of 2026.11.38 does look at every finished day on every run, so the cause on production could not be proven from the code (the rotation reported `compressed: 0` with exit 0 three nights in a row); what the code does get wrong is fixed: (1) a finished day waited for the idle window by its modification time, so any old day whose mtime was fresh (a restore, a copy, a backup tool, a clock step) stayed plain for good: a day two or more days older than the live file is now compressed whatever its mtime, and only the day next to the live file waits for `GV_MIN_IDLE_MINUTES`; (2) the idle test (`find -mmin`) is replaced by a plain comparison of seconds; (3) retention counted from the time the archive was written, so an archive made late (a manual run) was kept for a further window: it now follows the date in the file name, and an archive keeps the modification time of its day; (4) every run says which file is live, which days waited and how old they were (output, `analyzer/.jobstatus-logrotate.json` `skipped_notes`, `logs/.last-rotate` `newest` / `waiting`). Test: several old plain day files, with old and with fresh mtimes, under a cron-like environment (`env -i`, `nice`, no tty).
- **The crontab check could report a job as "missing" without saying why.** The production line `23 * * * * bash /home/psproir/bot-guard/scripts/analyzer-cron.sh feeds >/dev/null 2>&1` is recognised in every form tested (alone, inside a cPanel-style crontab with `SHELL=`/`MAILTO=`/`PATH=`/`GV_PYTHON=` lines, CRLF, no final newline); what could hide it is now handled: a byte order mark or NUL byte in the crontab, and a crontab with non-ASCII text read under `LANG=C` (cron's locale). A job that is still reported missing names the crontab line that mentions it and was not understood. Tests use the production line.
- Upgrade: nothing to do for the files. Remove nothing by hand: if `data/` already exists on your server (created by 2026.11.39) it is left as it is.

## 2026.11.39

Fixes from the external audit of 2026.11.37 (the items the reviewer confirmed); nothing outside it changed.

- **Security.** *Login CSRF (SEC-1):* the login form carries a token tied to a SameSite=Strict cookie; a POST without both is not an attempt (nothing is counted) and says the session expired. *Panel runtime data (SEC-2):* `users.json` (password hashes), `audit.jsonl`, `jobs-seen.json` and the sign-in counters moved from `panel/` (the directory that is published) to `data/panel/` (`panel_data_dir` in `config.php` moves it; `data/.htaccess` denies it). The first load migrates automatically and idempotently, falls back to the old place when the new one cannot be written, and leaves the old copies for a rollback until the first run of the NEXT release deletes them. The dashboard raises a **critical alert** when the panel's own web server serves `<panel URL>/users.json` or `/audit.jsonl` (checked from the server to 127.0.0.1 every 10 minutes; a soft-404 page is not an alarm). *Bot suffix match (SEC-4):* whole labels only (`notgooglebot.com` no longer matches `.googlebot.com`), and `bot_suffixes` is validated when loaded. *Supply chain (SEC-5):* `analyzer/requirements.txt` has exact pins; the update never installs packages by itself, the result page has a button that an administrator presses; a model file is not unpickled unless it is a regular file owned by the analyzer's user that group and others cannot write. *Scripts (SEC-6):* `gen-reason-docs.php` refuses web requests like every other script and a self-test requests every script through PHP's web server. *Forwarded protocol (SEC-7):* `X-Forwarded-Proto` is believed only from `trusted_proxies` (panel) / `cdn_ranges` (guard). *GeoIP upload (SEC-8):* `geo.upload_max_mb` is enforced on the server. *Exposure check (SEC-9):* the panel probes treat a soft-404 200 as inconclusive and the list has the missing files. *Query strings (SEC-10):* the value of `token`, `key`, `password`, `pass`, `pwd`, `secret`, `code`, `authority`, `refid`, `resnum`, `trackingcode`, `email`, `mobile`, `phone` (and `log_redact_params`) is logged as `***`. *SEC-3* (secret redaction) was checked and is correct: tests with every regex character in the secret were added.
- **Logic.** *LOG-1* (fixed in 2026.11.38). *LOG-2:* the human label uses the highest `script_ratio` over all sessions of the identity. *LOG-3:* the replay median averages the two middle values. *LOG-4:* the classifier's `score_mean` and `notfound_ratio` no longer contain the HP_HIST score or the honeypot request (`features.clf_features`; the anomaly model and reputation are unchanged). *LOG-5:* replay `--mode full` leaves holdout rows alone. *LOG-6:* a non-matching PTR needs the resolver health canary before `bad` is written. *LOG-7:* the analyzer picks log days in the zone PHP names the files with (`config-dump.php` reports it). *LOG-8:* every file the analyzer writes is UTF-8, the snapshot ASCII. *LOG-9:* the honeypot mark is per device (7 days), per IPv6 /64 (7 days) or per IPv4 address for `honeypot_ip_ttl` (default 1 hour; new keys `hpd:` / `hpn:`). *LOG-11:* `ctl.py promote-model` takes the write lock. *LOG-12/13:* a CSRF-rejected POST no longer reports "upload too big"; a long flash message is cut with an ellipsis instead of dropped (and a cookie of the maximum size can be read back). *LOG-14:* a lock file that cannot be opened is "not acquired". *LOG-16..18:* `guard-test.sh` asserts every row and exits 1 on a wrong one (CI no longer greps 12), the end-to-end scripts put an operator's `guard.off` back, `monitor-check.sh` waits for its server. *LOG-19:* geo file stat races, IPv6 comparison and aliases in the access-log report, `verify-e2e.py` without Redis, the selftest overlay (a temp file, UTF-8), the geo step exit code of the pipeline test, the dead `gv_holdout_suppresses`, one user-name definition.
- **Performance (PERF-2..6).** The Overrides page reads TTL and value of a whole SCAN page in one pipelined round trip and caches the allow-list overlap for 2 minutes; the Identity page and the rule editor scan the logs only when asked (buttons); the IP lists warnings are cached per list version; the job list is read once per request with MGET; the sign-in limiter reuses one Redis connection; the geo status is built once per request.
- **Package updates and the saved models.** A model that cannot be used (another scikit-learn / numpy / joblib version cannot unpickle it or warns that it was saved by another one, or the file belongs to another user) is reported with its reason (Models page, nightly warning, stale-model alert) and ignored; the guard stays fail-open; the next nightly run trains the anomaly model again by itself and the classifier as soon as it has enough labels. The confirmation text and button on the Update result page say so before anyone presses it.
- **Pinned dependencies.** `analyzer/requirements.txt` now also pins scipy, joblib, threadpoolctl and cloudpickle (the versions CI installs next to scikit-learn 1.6.1), so a package update cannot change what a saved model needs.
- **Exposure probe answers.** The panel's self-check of its data files says "ok" only when every file was refused (401/403/404/410). A redirect (http to https), a server error, a soft-404 page or no answer is "unknown": nothing is shown and no alert is raised. Only a 200 that serves the account or audit file is a critical alert.
- **First-request migration.** Several overlapping first requests after an update can no longer replace an already-migrated (and newer) data file with a slower copy of the old one; the audit trail is 0600 like the other files in `data/panel/`.
- **Analyzer `identity` lookup and the job queue.** `analyzer/ctl.py show` read the honeypot history from the old `hp:<ip>` key only; it now reads `hpd:<device>`, `hpn:<ip or IPv6 /64>` and the old key, like the guard and the panel. A write job that the worker puts back on the queue (the write lock was busy) now renews the queue key's 24 h TTL, as the panel's enqueue does.
- **Also.** Production findings: nightly never warns "classifier waiting for labels" by itself (it did when no identity had a device id); no `__pycache__` is written by the wrappers or the entry points and a loose one is removed. `promote` is an atomic rename (a copy + rename across file systems). Fixed false comments (audit section 5, items 1-10), the chart's missing CSS rule (VIS-1), `.gitignore`'s repo-wide `*.html`.
- Upgrade, rollback and the details: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.11.38

- **Disk I/O: each log byte is parsed once.** On a site that logs 80 MB a day the snapshot parsed 9 days (about 720 MB) every 15 minutes and used about 6 GB of memory, the bot verification parsed 7 days every 10 minutes. `analyzer/ingest.py` now keeps a derived store (`analyzer/rowstore/`, `analyzer/daily/`, `analyzer/.ingest-state.json`, all safe to delete) fed by a persisted byte-offset cursor per day file, and both jobs read only the new bytes. Midnight, a day compressed by logrotate, a shrunk or replaced file, a missing summary and a run that died half-way are handled; the first run after the update reads the 9 days once. The snapshot built from the store equals one built from a full read of the same logs (tested on a multi-day fixture; payload compared whole). `--full-read` on both jobs, and a fall back when the store cannot be used.
- **Bot verification claims are counted** (audit LOG-1, fixed here because the incremental claims need it): `claim_counts` was always `{}` (a generator read twice), so the busiest crawler claimant was never looked up first. One pass now; per-address counts and last-seen time per day are kept in `analyzer/daily/`.
- **Streaming reads:** `logs.read_lines` is a generator that reads a day in two passes (the outcome lines first) and the nightly, replay and report jobs ask for only the fields they read. A day that exists as `.jsonl` and `.jsonl.gz` is read once (audit LOG-15).
- **Idle priority for every background job:** `analyzer-cron.sh`, `guard-logrotate.sh` and `feeds-cron.sh` run their work under `nice -n 19` and `ionice -c3` when they exist (recorded as `lowprio` in the job status; `GV_LOWPRIO=0` turns it off); the Python jobs also set `nice 19` when started by hand.
- **Log volume:** the panel's own page views are not logged (`log_skip_panel`, default on; the panel writes its prefix to `logs/.panel-path`); `log_sample.exempt` (default 1 = log all exempt requests; 0 = none); `log_write_timeout_ms` (default 50) bounds how long one append waits for the file lock, then drops the row and counts it in `guard-errors.log`. No log field was renamed or shortened.
- **Log rotation:** a finished day is compressed at the next run: the live file is the one with the newest date in its name (not the shell's date), finished days idle for 10 minutes (was 60) are compressed with `gzip -6` at idle priority, atomically (`.gz.tmp` -> `gzip -t` -> rename -> remove), a day archived and written to again is merged, a lock stops parallel runs, and every skipped or failed day is reported with a reason. The reason the production day stayed uncompressed cannot be proven from the code; the new report will name it if it happens again.
- **Retention:** a new install's `config.php` keeps 30 days (was 60); an existing install is not changed. Settings -> Log storage and the dashboard's Log storage card show the projected disk use (average of the last seven finished days times the retention) and the size of the analyzer store.
- **Nightly in bounded memory and minutes.** On a production-size fixture (7 days, 2.2 million rows, 1.9 million sessions) the whole job (read, sessionize, features, reputations, anomaly training, scoring) takes about 5.5 minutes at 566 MB peak; before it needed 5+ GB and did not finish in 35 minutes. The window is spooled into hash buckets by identity and processed one bucket at a time (exact per-identity results); scoring is batched (one scikit-learn call per 20 000 vectors, it was one per session); the models train on a random, reproducible sample of at most 200 000 sessions (every session below that). The job reports its phases and peak memory.
- **`log_skip_ips`** (Settings -> Log storage): up to 200 IPv4 / IPv6 addresses or CIDRs whose requests are still decided but not written to the log; validated like IP-list entries, compiled once into `guard/logskip.cache.php`, free while empty.
- Upgrade, rollback and what to expect: [docs/10-UPGRADE-NOTES.md](docs/10-UPGRADE-NOTES.md).

## 2026.11.37

- **Dashboard polish (from production use of 2026.11.36).** *Rollout readiness:* an **allow** list shows its hits and addresses but no block-oriented hint (the valid-token share is a false-positive signal for block and challenge actions only): badge "No enforce hint" (the chip says IP list · allow), token column "-"; only rows with hits in 7 d are in the table (sorted by hits) and the rest collapse into one line "11 rules or lists with no hits in 7 d - show". *Requests per hour:* the hour in progress is drawn lighter, labelled "now", marked partial in its tooltip and the legend, and left out of the distinct-addresses line, so it no longer looks like a traffic collapse. *Top lists:* the first cell no longer carries the truncation (it moved to the link), so all cells of a row share one border line. *Empty states:* Response status says whether outcome capture is off (with the exact setting, Settings -> Holdout and outcome capture) or still empty; Holdout gap says the holdout is off (0 %) and what to set, or that it fills in; the Countries / ASNs tabs are one sentence with the right link (GeoIP page when no database is compiled, Settings -> GeoIP -> Log the country and ASN when the database is compiled but logging is off, "next snapshot run" when both are on). *Background jobs:* a job with no crontab entry (the crontab check reports it missing or disabled) reads **not scheduled**, not "never ran".

## 2026.11.36

- **Dashboard v2** (`?r=dashboard`): rebuilt on one 12-column grid with equal-height cards and three explicit layouts (desktop 1440-1680, tablet, 390 px phone; spans per card in [docs/15-DASHBOARD.md](docs/15-DASHBOARD.md)). Top to bottom: a **status strip** (protection mode, kill switch with its button, open alerts by level, job health, snapshot age, version) with the alert list collapsible below; **six equal KPI tiles** (requests, allowed, challenged with solve rate, blocked, rate-limited, **would act if enforced** = monitor-only hits), each with its change against the previous 24 h and a 24 h sparkline, each linking to **Logs** with the matching filter; **requests per hour** (24 h, toggle 7 d) stacked by outcome with a line for distinct addresses; **rollout readiness** (every enabled rule and IP list in monitor mode: hits 24 h / 7 d, addresses, devices, share of hits with a valid token, and a "ready to enforce?" hint); the **challenge and CAPTCHA funnel** (served, solved, passed, failed, median solve time, per level); **top lists in tabs** (IPs, devices, User-Agents, paths, countries, ASNs with requests, share, an outcome mix bar and a quick action); a compact **System** section (jobs, Redis and guard, storage, models with the classifier label progress, GeoIP and feeds, permissions) and a collapsed **More**.
- Charts are server-rendered inline SVG (no library, no JavaScript needed to read them) with axis labels, units, a legend only where there is more than one series, and the outcome colours of Logs / Live in light and dark. Empty states say what is missing and how to fix it.
- **Snapshot additions** (`dash` block, computed by `analyzer/snapshot.py`, not by the page): 24 and 168 hourly buckets by outcome with distinct addresses, per-rule and per-list readiness numbers, the funnel by level, top lists with the outcome mix; `kpi.cur.would_act`. The snapshot job now reads 9 days of logs instead of 3. A snapshot from the previous version still renders (the report cards say the next snapshot run adds them).
- **Review fixes on the same release:** the **funnel is now monotonic**: every stage counts distinct visitors (a device, else an address) and is a subset of the one before (*served* = check page / CAPTCHA sent; *solved* = a later accepted answer, a token issued or the CAPTCHA answered; *passed* = a later allowed request carrying that token), percentages are of *Served*, the tooltip defines each stage; the hourly chart scales to the data with four round steps (a maximum of 115 gives 0-120) and its unit is the axis title above the plot, the subtitle says *hours in <panel time zone>*; the KPI help icon no longer pushes a tile down; the readiness table has a *Type* column (*Rule*, *IP list · block*, *IP list · allow*), proper column widths and a badge that does not wrap; the "secret is the placeholder" warning shows once; on a phone the alert list is collapsed to *5 critical · 5 warning - show all (N more)* with the first critical alert always visible; **stopping the guard from the dashboard takes an inline confirmation** (*Stop the guard? This switches off all protection.* Stop / Cancel, no browser dialog) that the server enforces (a stop POST without `confirm=1` only redirects to the confirmation); audit logging is unchanged.
- **Last review round:** the readiness table has fewer columns instead of smaller type (a grouped *Hits* header with *24 h* and *7 d*, one *Addresses / devices* column such as `60 / 80`, the rule / list type as a chip under the name, the full *Ready to enforce* badge, nowrap headers; if a card is ever too narrow the table scrolls inside it and is never clipped); on a phone the bottom bar shows *Blocks* instead of *Temporary blocks & allows* (the side menu and page title keep the full name) and the page always leaves room for the fixed bar; the funnel counts a CAPTCHA solved as the guard writes it (`act token_issued`, `cap ok`, the new device id) as Solved and its later request as Passed (tested with the real field names; the synthetic layout-test log now contains solved CAPTCHAs).
- The Demo role keeps only aggregate tiles and the main chart (hourly counts), no identities. Quick actions can now return to the dashboard.

## 2026.11.35

- **Fix: old CSS after an update.** Every asset URL the panel emits is versioned: `assets/app.css?v=<VERSION>-<8 hex of the file's contents>` through ONE helper (`gp_asset_url()`, computed once per request); the fonts moved from `app.css` into `views/layout.php` so their URLs are versioned too. `panel/assets/.htaccess` caches a versioned asset for a year on Apache (`public, max-age=31536000, immutable`) and makes an unversioned request revalidate; OpenLiteSpeed keeps its own static-file expiry (7 days by default, it ignores `.htaccess` there); nginx equivalent in README §2.6. HTML stays `no-store`, and every panel response now also sends `X-LiteSpeed-Cache-Control: no-cache` so LSCache cannot keep a panel page. The guard's challenge and CAPTCHA pages are self-contained (no static asset). panel-selftest fails on any unversioned asset reference; the webservers job checks the headers on Apache and OpenLiteSpeed.
- One Ctrl+Shift+R is still needed once, in a browser that cached the OLD `app.css`, after this update.

## 2026.11.34

- **Live requests page** (`?r=live`, Monitoring operators and administrators): the current daily log read as a tail from a byte-offset cursor (`panel/live.php`), polled as JSON (`?r=live&poll=1`, a GET, never cached, no Redis, no writes). A line still being written waits for its newline, the cursor crosses midnight and skips days without traffic, caps per poll are 500 rows and 1 MiB, **Live** (last 1 / 5 / 15 / 60 minutes, then follow) or a **fixed start / end** window (binary search on the time stamps); refresh 2 / 5 / 10 / 30 s or paused, paused while the pointer is over the table and stopped while the tab is hidden; 200 / 500 / 1000 rows kept.
- All Logs filters with include / exclude plus quick toggles (blocked, challenged, CAPTCHA, rate limited, monitor-only would-act, allowed, verified crawlers); rows coloured by outcome with full reason names (PR F); a strip with requests per second, counts per outcome, distinct addresses and devices and an inline-SVG per-second chart; **Top right now** (press to filter); a details drawer (all fields, the rule or list that matched, the identity history, the quick actions of *Temporary blocks & allows* for the address and the device); **Watch** an address or device; CSV export of the rows on screen. Client-written text is only ever put on the page as text.

## 2026.11.33

- **Behaviour change: overrides always act.** A deny override no longer waits for `enforce.block`: allow, deny, challenge and CAPTCHA overrides act immediately, also in monitor mode and for a client in the holdout, like a rule in enforce mode. Only the kill switch (`guard.off`) stops them. A deny override now logs `OVR_DENY`. The Temporary blocks & allows page says "Overrides act immediately, also in monitor mode." Existing deny overrides that never acted will start blocking at once (docs/10).
- **IP list expiry within a minute.** The compile stores the earliest future `# expires=` time as `next_expiry` in `lists/lists-status.json`; the every-minute `worker` recompiles when it has passed (one small file read when nothing is pending). The nightly check stays as a safety net.

## 2026.11.32

- **Temporary blocks & allows.** The Overrides page is renamed (route unchanged) with an intro, presets 5 min / 15 min / 30 min / 1 h / 6 h / 24 h / 7 d / 30 d plus a custom number of minutes (max 30 days), the time left and the exact expiry per entry, and extend / shorten / remove.
- **New override kind: Challenge / CAPTCHA** (`gv:chal:<ip|device>`, `1` / `c`): the client is shown the check page / the image CAPTCHA until it holds a token (a CAPTCHA-level one for CAPTCHA). Precedence allow > deny > CAPTCHA > challenge; a rule that blocks still blocks, a CAPTCHA wins over a rule's plain challenge, a verified crawler keeps its pass, an enforced allow list is checked first. Read in the existing Redis pipeline (no extra round trip); logged as `OVR_CHALLENGE` / `OVR_CAPTCHA` with `ovr` = `challenge` / `captcha`; replay skips such rows. `ctl.py challenge|captcha`.
- Warning on the form and in the result for a carrier-grade NAT (`100.64.0.0/10`) or known mobile-network address.
- **Quick actions** (Block 15 min, Challenge 1 h, CAPTCHA 1 h, Allow 1 h, Custom...) on every log row and the Identity page, for the address and the device; admin only, CSRF, audited, they return to the page.
- **IP lists:** optional per-entry expiry `203.0.113.7  # expires=2026-11-30` (or `T14:30`); expired entries are ignored by the compile (panel and Python) and their lines removed; the nightly job recompiles when one has expired; a malformed `expires=` refuses the line.

## 2026.11.31

- **Reason codes in words.** New registry `panel/reasons.php` (data only): every reason code the guard, analyzer and panel emit has a full name, a one-sentence explanation, a category and a colour; `SH_` is rendered as a "monitor only" marker. Logs, Identity and the dashboard show badges with the full name, the code in small monospace and the explanation as a tooltip; a rule or list id is resolved to its name and links to it. The log rows keep their short codes (nothing is renamed).
- The Logs Reason / Action / Token / Crawler / Monitor / Holdout filters list full names (value = code); the log detail spells out `act`, `tok`, `ovr`, `botv`, `sh`, `hold`, `cap`; the CSV export keeps its columns and adds `rs_names`.
- `docs/14-REASON-CODES.md` is generated by `scripts/gen-reason-docs.php` (CI checks it is up to date); `panel-selftest` scans the guard, analyzer and panel source for emitted codes and fails on one missing from the registry.
- **GeoIP page:** a file over `geo.upload_max_mb` (new setting, default 32) is refused in the browser with the "copy it over SFTP" hint, instead of the web server's own 413 page; the page names the web server limit (LiteSpeed Max Request Body Size) and says the City database is not needed. After an upload: "press Compile now", and a banner (also a dashboard warning) while a source file is not compiled.
- UI: the source table keeps a readable File column at 390 px; tooltips are positioned against the viewport and never clipped by a scrolling container; the filter operator and value box share one height and the pick button sits inside the box.

## 2026.11.30

- **File modes.** Cron's umask 002 made `model.joblib`, the job status / state / marker files and the lock holder group-writable. Every wrapper now sets `umask 022`, Python writers create files 0644 explicitly (`analyzer/fsmode.py`), and each job corrects the files it owns on its next run. Logs keep their own modes.
- **File permissions scan** covers the same set every time (all files except `.venv`, `.git`, `logs/`, dotfiles and analyzer data included), reports an unreadable directory or a truncated scan as incomplete (own alert) instead of "No permission problems found", and a 0664 file under `analyzer/` is always reported.
- **Nightly:** a classifier skipped for lack of labels is an informational note (`GV_JOB_INFO`, shown as Notes), not "did nothing useful", when the rest of nightly did its work. The Models page and the dashboard details show the label progress (`0 / 50 positives`, honeypot hits / refuted crawler claims / operator ground truth) with a link to the new docs section "Classifier labels: how each source is set up".

## 2026.11.29

- **Fix: `nightly` never ran.** It started in the same second as the every-minute `worker`, both used `analyzer/.write.lock`, and `nightly` (`flock -n`) lost almost every night. `nightly`, `train` and `train-clf` now **wait** for the lock (`flock -w`, `GV_LOCK_WAIT` seconds, default 900); a run that still cannot get it is recorded as "skipped (lock busy after N s)" with the holder named.
- The worker takes the write lock itself, only around a job that writes models or verdicts and only while it runs (`GV_WORKER_LOCK_WAIT`, default 45 s; the job goes back on the queue when the lock stays busy). An empty queue or a read-only job takes none.
- Job health: a required job whose only runs were lock skips is **skipped by lock**, not "never ran (check the crontab)"; the alert says so and names the other job holding the lock. `cron-check.sh` accepts `sleep N;` prefixes and `PATH=` / `SHELL=` / `MAILTO=` lines (tests added).
- **Running a job by hand from SSH works:** the wrapper picks the Python as `GV_PYTHON` from the environment, else `GV_PYTHON` read from the user's crontab (same parser as `cron-check.sh`), else `<install-dir>/.venv/bin/python`, else `python3`, and records it as `"python": "... (source: crontab)"` in the job status; a non-CLI `php` falls back to `/usr/local/bin/php`. README troubleshooting row added.
- UI: the dashboard *Cron setup* card no longer renders an empty code box; *File permissions* and the IP feeds table no longer show "20,780 days ago" for a zero or double-subtracted timestamp.

## 2026.11.28

- **IP range feeds** (IP lists -> Feeds tab): a provider's IPv4 ranges fetched from an HTTPS URL into ONE destination, either a managed allow list or the trusted CDN ranges (`cdn_ranges_feed`, merged with the manual `cdn_ranges`). Presets: Google common crawlers and UptimeRobot -> allow list, ArvanCloud and Cloudflare -> CDN ranges, with strong warnings against putting a CDN in an allow list.
- Plain text, Google JSON and any JSON are auto-detected; IPv6 and `0.0.0.0/0` are dropped. HTTPS only, 3 redirects, 5 MB, timeouts, SSRF guard (every resolved address must be public). A failed fetch keeps the last good entries (dashboard warning after 2 failures), an update removing more than half of them is held for confirmation, entries wider than /16 in an allow list are held by the compile cap until accepted for that feed.
- New cron mode `analyzer-cron.sh feeds` (PHP only, own job status, `cron-check.sh` recommends it only when an enabled feed has a schedule), `scripts/feeds-sync.php`, setting `analyzer.interval_feeds`.

## 2026.11.27

- **Login lockout resistance, completed:** a known device (valid `gp_kd` cookie for the submitted user name) is now also exempt from the **panel-wide** sign-in limit, so 20 wrong passwords from a few addresses can no longer lock every administrator out of their own browser. The per-IP limit still applies to it, and its own failures still count against its address and the panel-wide counter.
- The Users page shows the current panel-wide, per-user-name and per-address lockouts next to the unlock form; the dashboard raises a warning while the panel-wide limit is reached.

## 2026.11.26

- **Messages in context:** the result of every panel action (save settings, Check again, rule / list save, override, kill switch, users, update ...) is drawn in its own section next to the button, the redirect ends in `#msg-<section>`, and the page scrolls to it and focuses it; a message with no section on the page falls back to the top. The kill switch reports what it did.
- **IP lists:** Allow = blue (`gp-btn-info`), Block = red, in buttons and badges on every page including the Logs reasons `IPL_ALLOW` / `IPL_BLOCK`, the dashboard and the tester; AA contrast checked in both themes.
- **Pick list instead of `<datalist>`** on every choice filter (checkboxes, free text, keyboard, Esc, touch, themes; plain text box without JavaScript).
- **Logs:** new filters *Method* and *IP list at request time* / *IP list name*, with include / exclude, chips, paging, CSV and share link.
- **Jobs / dashboard:** the web server's PHP card (OPcache, GD, ZipArchive) and a warning for `opcache.validate_timestamps = 0`.
- **Login lockout resistance:** a known-device cookie (HMAC, bound to the user and `session_version`, 90 days) exempts the per-username limit only; *Clear a login lockout* on the Users page and `panel/setpass.php --unlock-user|--unlock-ip|--unlock-all` (audited).
- **Cron PHP binary:** `php -q`, CGI header stripping, binary order `php_bin` -> `GV_PHP` -> `php`, SAPI warnings, a `php` check in `cron-check.sh`, a `PATH=` line in every crontab template, and a clear "Redis settings not confirmed (PHP bridge failed)" message.

## 2026.11.25

- **Hotfix: the update health check was blocked by `panel/.htaccess`.** `recover.php` was allowed by the `FilesMatch` block but not by the `RewriteRule` allow-list, so mod_rewrite answered the web server's 403, the update stayed "Waiting for the check" and the guard stayed off. Fixed; an install that is stuck can be repaired with one `sed` line (docs/10-UPGRADE-NOTES.md).
- The check no longer depends on one web path: **Run the check now** runs it inside the panel request; `php updates/verify.php <stamp>` from the shell. An update waiting more than 2 minutes raises a critical alert (the guard is OFF, with the command).
- `exposure-check.sh` requires `recover.php` to answer the application's own bare 404. New `scripts/update-web-e2e.sh` runs the full update flow on real Apache and OpenLiteSpeed in CI.

## 2026.11.24

- **Several panel users, three roles:** Administrator, Monitoring operator (every report except secrets and user management; changes nothing) and Demo (aggregate numbers only). New pages **Users** and **My account**; the updater is administrator only.
- One deny-by-default permission map checked on the server for every GET and POST (HTTP 403 and an audit line on denial). The Demo page is built from a separate, data-minimised view model.
- `panel/users.json` (migrated automatically from `panel/panel.config.php`, nobody changes a password). Disabling a user, a role change and a password reset end their sessions at once. Per-username login limit. `panel/setpass.php` recovers admin access.

## 2026.11.23

- **Updater sets file modes explicitly:** directories 0755, files 0644, every `scripts/*.sh` 0755, nothing group- or world-writable (GitHub ZIPs carry no reliable modes). Unchanged files are corrected too, so the first update repairs an install that was copied with 666 modes. The updater's own workspace is private (0600 / 0644).
- **The crontab goes through bash everywhere** (`bash /path/scripts/analyzer-cron.sh verify`): README, docs, the dashboard "Cron setup" card, `cron-check.sh` output. `cron-check.sh` accepts both forms and reports a direct entry whose script is not executable as an ERROR ("not executable — cron will fail silently", with the fix) and exits 1.
- **File permission health check** (dashboard alerts and a card on the Jobs page): group/world-writable files and directories, cron scripts without the execute bit, secret files readable by everybody, with the exact `chmod` / `find` commands. Cached for one hour, recomputed after an update.

## 2026.11.22

- New admin page **Update**: upload the GitHub ZIP of the repository, review what changes, apply it with your password,
  roll back with one click or from the shell. Protected install files (configuration, rules, lists, logs, models) are never touched.
- `VERSION` file and this changelog; the version is shown in the panel footer.
- New worker job `pip_sync` (installs `analyzer/requirements.txt` after an update that changed it).
- `panel/recover.php` and `updates/` (recovery and health-check scripts the updater writes).
