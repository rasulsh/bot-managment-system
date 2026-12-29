# Upgrade notes

What changed in each release and what to do about it. Newest first.

## When a customer cannot solve the CAPTCHA (2026.12.46)

* **Fill in the support message now:** Settings -> *CAPTCHA pages: support message* (`strings.sc_help`), for example a telephone number. It is empty by default. It is now on every CAPTCHA page, also in classic mode, and on the page "too many attempts". If you wrote one while the site was in classic mode, visitors see it from the update on.
* **The page over `captcha.ip_budget`** replaces the bare "429 Too Many Requests" for page views. The status is still 429; `Retry-After` is now the real time left (up to `captcha.ip_window`) in place of 60. Scripts and POSTs get the short text and 60 as before. The limits did not change.
* **Look at the new list:** *CAPTCHA types* -> *Tried the CAPTCHA and could not solve it*. It fills with the next run of the index job, for the last 7 days, from the rows you already have.
* **Rollback to 2026.12.45:** nothing to undo. The older version leaves `captcha-stuck.json` in the panel's data directory alone; an *Allow for 7 days* stays in force until it ends or you remove it under Overrides.

## The browser check inside Android apps (2026.12.45)

* **A test starts with the update.** Page views from inside an Android app (`X-Requested-With` with a package name) that get the browser check or a CAPTCHA page get it with HTTP 200 for half of the visitors and 503 for the other half. To keep the old behaviour, choose *503 for all of them* in Settings -> *JS challenge inside Android apps: HTTP status*,
  or set `'app_status' => '503'` in the section `challenge` of `guard/config.php` before the update. All other visitors and all crawlers get 503 as before.
* **Look at the table after a few days:** *CAPTCHA types* -> *JS challenge inside Android apps*. When it says that one status does better, choose that one. "Too few visitors to compare" means fewer than 100 in a half.
* **How to read it.** Script started but never passed: the app loads the page again or leaves it. No JavaScript: this visitor cannot pass the check with any status. Neither: the app replaced the page before anything in it loaded, or it is a program that only reads the text.
* **If you count 503 answers in your web server's log** (or alert on them), part of the check pages are now 200. The guard's log has the status in `hst`.
* **Search index:** the job adds two columns and a small table by itself. Rows written before the update have no app; the table fills from the update on.
* **Models and scores:** unchanged. No feature uses the new fields.
* **Rollback to 2026.12.44:** nothing to undo. The setting is unknown there and ignored, every check page is 503 again, the older version goes on with the same index, and the marks in the log are skipped as outcome lines.

## Queries on the Export page (2026.12.44)

* **New section on System -> Export**, for administrators: run SQL queries from a reviewer and download one file. Nothing changes for visitors, and the guard is untouched.
* **It uses the worker's cron line you already have.** No new line, no `proc_open`. The PHP of the cron job needs the extension `sqlite3` (or PHP 8.5 with `pdo_sqlite`) and the server the command `timeout`; without one of them the page says what is missing.
* **The file shows IP addresses and device ids** unless you tick the box. docs/09, "Queries", says what is always hidden and what cannot be.
* **Rollback to 2026.12.43:** nothing to undo. If you changed *Rows per query*, that setting is unknown there and ignored.

## In-app browsers are browsers; the reading allowance counts every method (2026.12.43)

* **Page views from the browser inside an Android app count as page views at once**, whatever the allowance is set to. Android sends the app's package name as `X-Requested-With` (`com.instagram.android`), and until now that made them AJAX. Such a visitor now gets the CAPTCHA page wherever any browser does: rules, overrides, escalation,
  ignored checks, `captcha.score`, the allowance. In classic mode a rule without a type let them through without a CAPTCHA, so expect more CAPTCHAs shown there.
* **The score:** a page view without `Accept-Language` gets `NO_AL` (+15) here too; nothing else in the score changes, and real app browsers send that header. A CAPTCHA pass in strong mode counts their pages as pages (`captcha.pass_pages`), not as other requests. They can get an observe token, and with `challenge.trust_headers` the browser check.
* **The models:** the analyzer reads the logged `nav` and `aj` and never works them out itself, so nothing is to be set. For in-app visitors `nav_ratio` rises and `resp_ajax_ratio` falls; their page views now count as requests of their own (the classifier left them out, and with fewer than 5 left it did not judge the visitor at all); and a customer
  who pays inside an app now gives a "human" label. Old rows keep the old flags. For the length of `analyzer.window_days` (7) the numbers are a mixture, and a model trained before the update knows such visitors only the old way until the next training. The same week applies to the Insights, Cases and Autopilot counts of page views.
* **Classic mode refuses scripts that read whole product or listing pages under a CAPTCHA:** 403 (`CAPT_NEEDED`) until the client solved it on a page. If your site loads full product or listing addresses by script (more products, quick view) and a CAPTCHA rule covers them, that part stays empty until the visitor opens a page there and solves it. HEAD is refused
  as well; POST is not, as in strong mode (while the allowance is On it is). With escalation or ignored checks switched on, such a request reads two or three more keys in the pipeline it sends anyway.
* **The free part gets a cap: at most 60 product pages a day**, after the update at once (Settings -> *Reading allowance* -> *Free part at most*). Listing pages have none until you set one (0). The same cap holds for **Autopilot's heavy readers**: 60 products a day and 420 a week at most, where the limit was the measured one alone.
  If Autopilot is On, it can therefore ask more devices for a CAPTCHA after the update; set the cap to 0 before (or look at its Preview) if you do not want that. The preview is counted again with the new free part.
* **The card says on whom the free part was measured** (confirmed customers, likely people, how many read more) and what the number would be counted as until 2026.12.41. Look there to see why it rose.
* **The allowance itself changes nothing in the guard while it is Off or in Preview.** All other requests are decided as in 2026.12.42, with the same Redis commands.
* **"Product and listing pages loaded by scripts" counts only pages that were served.** Requests that were blocked or sent to a check are one number of their own, and bots (verified ones, and names of crawlers the guard can verify) are in neither. So the numbers are lower than before.
* **In-app page views there:** older rows call the page views of in-app browsers scripts. The card takes out the ones that show it in their User-Agent (Android with `; wv)`, `Version/4.0 Chrome/` or the name of an app) and says how many. An app that calls itself plain Chrome cannot be told apart; the numbers are exact 7 days after the day shown.
* **Before *On*, look at "Product and listing pages asked with another method than GET" on the card.** While it is On, a POST (PUT, ...) to a full product or listing address needs a valid token and counts. A service that sends POST requests to such an address without a browser gets a 403: put its path on the exempt list first. Callbacks at addresses of their own are not concerned.
* **The numbers of the preview are counted again** with the new rule (one day a minute).
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.42:** nothing to undo.

## The reading allowance (2026.12.42)

* **After the update nobody is asked or stopped by it: it starts in Preview.** Open *Autopilot* after about 10 minutes, look at the card *Reading allowance* and its CSV (the seven days come one per minute), and choose *On* when you agree. Write a phone number or another way to reach you in Settings ->
  *Texts* -> *Allowance used up: contact text* first.
* **With Off or Preview the guard decides as in 2026.12.41 and sends the same Redis commands.** The log has one new field, `bp`: the product number of an "add to basket" request.
* **Before *On*, look at "Product and listing pages loaded by scripts" on the card.** Such requests count too, and over the allowance they get a short refusal. If your site loads many of them itself (more products, quick view, prefetch), people use up their allowance faster.
* **Autopilot's heavy readers and "carried on" count product pages loaded by a script together with the opened ones** (before: only the larger of the two numbers). The people it measures are counted in the same way.
* **`captcha.device_budget` changes only while the allowance is On:** a solve then lifts the hourly and daily limits by one more hour's (day's) worth, three times a day, instead of without end.
* **When an address of your shop lists products under its own word** (not category, search, brand, special ...), add it in Settings -> *Reading allowance*. The product section must be right too (it is the one of the Overview page).
* **It needs the order confirmation or enough visitors at the checkout** to know what is normal (30 people). Without that it does nothing.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job. The log index gets one column by itself.
* **Rollback to 2026.12.41:** nothing to undo; the older guard does not read the keys, and they end by themselves within two days.

## ARCaptcha answers, and the Settings page on a phone (2026.12.41)

* **In the guard only the script on the ARCaptcha page changes.** Every decision, status and log line is made as in 2026.12.40. No setting changes.
* **If you use or tried ARCaptcha:** 2026.12.39 and 2026.12.40 sent its answer as soon as the puzzle opened, before it was solved, and ARCaptcha then said "not solved". Press *Test the keys* again after the update. In your ARCaptcha account choose the
  mode with the puzzle only.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.40:** nothing to undo. ARCaptcha has the old fault again there: switch it off first when it is in use.

## Autopilot gives the next CAPTCHA type (2026.12.40)

* **Autopilot keeps the mode it has. If it is On and two or more CAPTCHA types are in use, it starts with the new decision at once.** To see first what it would do, choose *Preview* before the update and look at the line *Solved a CAPTCHA and carried
  on*. With one type in use this decision does nothing, and the page says so.
* **An outside service that is in use can now be given by Autopilot too.** To keep it out, put it last in the order on the CAPTCHA types page, or switch it off there. No service is switched on by the update.
* **Rules on a path match more spellings.** Look once at rules whose path has capital letters or non-English letters that are not percent-encoded: until now they matched nothing, now they do. Regular expressions and User-Agent conditions are unchanged, and so are the
  bypass paths.
* **Known bots:** open Settings -> *Bots and verification*. A warning there names every bot that anybody can pretend to be. For `applebot` add the line `applebot: .applebot.apple.com` to *Reverse-DNS suffixes per bot*.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.39:** press *Turn off and remove everything* on the Autopilot page first when it is On. Otherwise what the new decision made stays in force there until it ends or you press *Undo*. A saved order
  of the types is ignored there, and goes with the next save.

## Several CAPTCHA types (2026.12.39)

* **Nothing changes by itself.** One type stays in use, the one you have. No outside service is switched on, and no request goes to one.
* **To use more types:** Settings -> *CAPTCHA types*, tick them and save. While two or more are in use, a solved CAPTCHA sets a second cookie (`_gvp`), signed and
  readable by the server only, that says which types were solved.
* **To use an outside service:** make the keys at the service, enter them with the host name of your site, press *Test the keys* and solve it once. Before that it cannot
  be switched on. Open *CAPTCHA reachability* on Irancell, MCI and home internet first: a service that does not load there gives its visitors the built-in puzzle.
* **Your server must be able to reach the service** (`challenges.cloudflare.com`, `www.google.com` or `api.arcaptcha.co`, HTTPS). A test says whether it can.
* **Applebot: one thing to do by hand.** It is now a verified crawler in a new install. Your install keeps its own lists (`guard/config.php` is never overwritten, nor what you saved in the panel), so add it: Settings -> *Bots and verification*,
  `applebot` to *Known bots* and the line `applebot: .applebot.apple.com` to *Reverse-DNS suffixes per bot*. After that Apple's crawler is checked by reverse DNS like Googlebot, and Autopilot leaves it alone. Before that Autopilot's preview may
  want to give it a CAPTCHA.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.38:** nothing to undo. The older version ignores the new settings, the second cookie and the type of a rule: such a rule shows its own CAPTCHA. A
  customer with a pass keeps the token; in classic mode a CAPTCHA rule can ask once more. An override of one type is ignored there. Saving such a rule in the older panel drops its type.

## Torob over HTTP/1.1, and an Autopilot that leaves shoppers alone (2026.12.38)

* **The guard does not change**: every decision, status and log line is that of 2026.12.37.
* **Torob ("HTTP error (426)"):** press *Update now* on the feed after the update. Nothing else to do.
* **Fewer suspicious groups:** groups are now compared with your other visitors. The groups and the preview are counted again by the next runs of the index job, within minutes. A group alert that was about
  ordinary shoppers goes away; an alert may also go away on a quiet shop, with fewer than 50 other visitors who passed the check in 24 hours.
* **Autopilot keeps the mode it has.** While it is in *Preview*, look at the new preview (or its *Download CSV*) before you choose *On*. When it is *On*, actions that are in force stay until they end; press *Undo* for one you do not want.
* **The heavy reader limits go up**: see the numbers at the top of the Autopilot page.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.37:** nothing to undo; the older panel counts its own numbers again, and Torob fails again.

## IP feeds: Torob, monthly, paste for an allowlist (2026.12.37)

* **The guard does not change**: every decision, status and log line is that of 2026.12.36. Your feeds, their entries and their schedules stay as they are.
* **To allow Torob's crawler:** IP lists -> Auto-updated lists -> preset *Torob*. A server inside Iran fetches it weekly. A server that cannot reach
  `crawler.torob.com` sets the schedule to *Manual* and uses *Paste or upload a list* on the feed's row.
* **A feed with "any JSON" or auto-detect may gain entries** at its next update when its JSON lists single addresses next to ranges: they were dropped before.
  The row shows how many were added.
* **A weekly feed that fails is tried again the next day**, so one that has been failing shows more failures in a row than before.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.36:** set monthly feeds to *Weekly* first; the older panel does not know "monthly" and refuses the feed file.

## Autopilot (2026.12.36)

* **The guard does not change**, and after the update nothing acts by itself: Autopilot starts in **Preview**. Look at *Autopilot* in the menu after some minutes, and choose *On* when you agree with
  what it shows ([docs/17](17-AUTOPILOT.md)).
* **The job reads up to 7 days of logs once.** When the search index holds fewer days, Autopilot asks for the days up to a week, and the index file grows by them (see [the index](09-ADMIN-PANEL.md#request-log-search-index-20261218)).
* **The bot classifier** is trained on many more bots from the next nightly run on. Its gates are the same. The trial run may list a verified crawler until then.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step, no new cron job.
* **Rollback to 2026.12.35:** press *Turn off and remove everything* on the Autopilot page **first**. The older version does not know Autopilot, so what it made would stay until it expires: overrides within 24 hours (devices: 7 days), rules within 7 days.

## Fewer alerts, confirmed customers and "Ready to activate" (2026.12.35)

* **The guard does not change:** every decision, status and log line is that of 2026.12.34.
* **Alerts go away by themselves:** the one about `challenge.gate_post`, and "Suspected scraper" for groups that are already stopped. A suspicious group
  that is only challenged in monitor mode may raise a new one.
* **If your shop calls `gv_confirm_customer()` in a callback that your bank opens with a `POST`:** change to the session flag,
  [docs/16](16-ORDER-CONFIRMATION.md#gateways-that-come-back-with-a-post). Nothing breaks if you do not.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step. Groups and readiness fill in with the next run of the
  index job (`logindex-cron.sh`), within minutes.
* **Rollback to 2026.12.34:** nothing to undo; the older panel counts its own numbers again.

## Order confirmation (2026.12.33)

* **Nothing changes by updating.** The guard has a new function, `gv_confirm_customer()`, that does nothing until your shop calls it, and it
  never changes a decision. Without a call every response and log line is that of 2026.12.32.
* **To use it:** add one line to your payment gateway's callback, after its server-side verification:
  [docs/16](16-ORDER-CONFIRMATION.md). Then look at *Health and jobs → Order confirmation*.
* **Classifier:** once a visitor mark is in the training window, "completed a purchase" comes only from marks. Retrain at the next training.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step.
* **Rollback to 2026.12.32:** keep the line in the shop (it is behind `function_exists`); the older guard has no such function, and the older
  panel and analyzer ignore the marks already in the log.

## Strong CAPTCHA mode (2026.12.29)

* **Nothing changes by updating:** `captcha.mode` is `classic` until you select `strong` in Settings -> CAPTCHA. Classic decisions, headers,
  cookies and pages are those of 2026.12.28.
* **Before switching:** try the puzzle on Settings -> CAPTCHA -> *Try it* on a phone, and have a few other people try it; *Misses per shape* shows
  a shape they confuse. Check that third-party GET callbacks on paths under a
  CAPTCHA rule are in the bypass list or the payment callbacks. Keep *Automated browser answers* on *Log only* for a week and read the
  `SH_CAPT_AUTOMATED` rows before choosing *Refuse*.
* **After switching:** visitors holding a CAPTCHA token solve once more (their token counts as a browser check). The funnel on the dashboard shows
  shown, solved, wrong, rejected as automated and the median time.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step.
* **Rollback to 2026.12.28:** visitors with a strong-mode pass get one more check; no error, no loop. Remove the new `captcha.*` keys from
  `guard/config.local.json` to clear the "ignored settings" notice. See [docs/06](06-KNOWN-LIMITS.md#strong-captcha-mode-captchamode--strong).

## Standard terms and the protection status (2026.12.28)

* **Labels only, plus the status:** the panel uses the terms common in WAF and monitoring tools; the glossary is in
  [docs/09](09-ADMIN-PANEL.md#panel-glossary-and-the-menu-20261228). The switch "Block" is now **Score blocking**.
* **The status may change:** an install with the JS challenge at 100 %, rate limiting and an enforced score CAPTCHA now reads
  "Protection is active" with score blocking off. No setting is changed by the update.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step.

## The redesign: what to do when coming from 2026.12.21 (2026.12.25)

Covers 2026.12.22 to 2026.12.25. The guard and the analyzer are unchanged.

* **Upload limit:** the release ZIP is about 2.6 MB. PHP's default `upload_max_filesize` is 2 MB: raise it (and
  `post_max_size`) before updating from the panel if your host still has the default.
* **Upgrade:** Update page, upload the ZIP, *Upload and check*, *Apply update*. No shell step.
* **Ready to switch on and the network groups** need the search index job (`logindex-cron.sh`) to have run once; until then
  the pages say "not known yet".
* **Rollback:** Update page, *Earlier updates*, *Roll back* on the row **2026.12.21 → 2026.12.25**.
* **Rollback drops two settings if you save there:** *Product page addresses start with* and *Category page addresses start
  with* (`panel.product_section`, `panel.category_section`) are unknown to 2026.12.21, which removes them from
  `guard/config.local.json` the next time its Settings page is saved.
* **Left behind by a rollback:** `data/panel/cases.json`, `groups.json`, `ready.json` and `derived.lock`. Harmless.
* **A rule saved with the Persian letter *م* in a condition** (possible only since 2026.12.25) keeps working after a rollback,
  but 2026.12.21 refuses to save it again from its editor ("Not valid UTF-8").

## The redesign is complete (2026.12.24)

* **What changed:** the last pages (Learning, Settings, Config file, Users, My account, sign-in, the demo view, the full numbers view
  and the error pages) have the new look. The old stylesheets and the folder `panel/assets/metis/` are gone; the panel serves one
  stylesheet, `panel/assets/panel.css`. The browser's own confirmation boxes are one panel dialog.
* **Faster pages:** what is ready to enforce and the network groups are computed by the search index job (the `logindex-cron.sh` line
  you already have), at most every 10 minutes. Pages only read the result, say how old it is when it is old, and say "not known yet"
  until the job has run once. Without that cron line these two stay "not known yet".
* **Unchanged:** the guard, the routes, the settings and their keys, the crontab.
* **Upgrade:** just update from the panel. The update removes the old files it installed itself. An install that was first set up
  by copying files may keep `panel/assets/metis/`, `panel/assets/app.css` and `panel/assets/app.src.css`: nothing refers to them,
  the panel no longer serves the folder, and you can delete them.
* **If your web server config names the old files** (nginx, or your own cache rule for `assets/app.css`), point it at
  `assets/panel.css`. The versioned-asset rule in README §2.6 already covers it.
* **Rollback:** Update page *Roll back*.

## The bot model's promotion gates (2026.12.19)

* **What changed:** a bot model (classifier) candidate is eligible only if it catches bots the current protection misses without
  making any labelled human stricter. Five gates were added to the 2026.11.44 ones: precision on the later identities of the
  time-forward check >= `clf_target_precision` (0.98), measured only on at least 20 bot and 200 human identities, otherwise "not
  enough data" and not eligible; recall on them >= 0.30; recall on the test identities >= 0.30; in the 7-day what-if test no
  human-labelled identity made stricter; and at least one bot-labelled decision newly made stricter or one flagged identity that
  nothing stops now. Every row shows measured / needed / result (ok, fails, not enough data). The Promote button stays disabled with
  the failing gates named next to it; there is no override. New settings in Settings -> Analyzer (defaults 20, 200, 0.30, 0.30, 0, 1).
  See [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#the-bot-models-promotion-gates-20261219) and analyzer/README.md, "Gates: eligible or not".
* **What you will see:** a candidate that was eligible may now be **not eligible**: it was precise on its test identities but caught
  few bots, or was measured on too few later identities, or its what-if test made a labelled human stricter or added nothing the
  current protection does not already stop. A candidate trained before this release has no "flagged identities nothing stops now"
  count: its what-if gate is "not enough data" unless it newly caught a bot-labelled decision. The live model is judged by the same
  gates: if it is not eligible any more and `signals.clf` is on, nightly writes no classifier verdicts and the dashboard warns, as
  before.
* **Unchanged:** the guard (nothing under `guard/` changed), the request path, how and when models are trained, the 2026.11.44 gates
  and their settings, the crontab.
* **Upgrade:** just update. The next nightly run trains the candidate and its what-if test with the new counts. To judge the current
  candidate at once, train it again: *Models -> Train the bot model* (the same run makes its what-if test), or
  `python3 analyzer/run_nightly.py --train-clf --candidate` as the install's user. The analyzer reads the new settings through
  `scripts/config-dump.php`; no Python packages changed.
* **Rollback:** Update page *Roll back* to 2026.12.18. The new settings stay in `guard/config.local.json` and are harmless there: the
  guard and the older panel's Settings drop them, but the older Config file page lists any you saved as unknown keys; remove them there
  (or use *Reset* on each in Settings before rolling back) to silence that. The candidate's stored eligibility is computed again by the
  older analyzer on its next snapshot.

## Request log search across every retained day (2026.12.18)

* **What changed:** the Request log searches **every retained day at once**, newest first, through a SQLite index of the JSONL
  log (`data/panel/logindex.sqlite`, mode 0600). The search runs without reloading the page: 100 rows, **Load more**, the total
  up to 10,000 and the search time. *From* / *To* narrow the range; *Day view* opens the old day pager. Every existing link into the
  Request log opens the search with its filter. Health and tasks has a new card, **Request log search index**. See
  [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#request-log-search-index-20261218).
* **Unchanged:** the guard (it writes the same JSONL and never reads the index), the log files, config keys, the crontab, and every
  other route. The JSONL log stays the source of truth.
* **Upgrade:** just update. No crontab line to add: the existing `worker` line starts the index job each minute. Within a few
  minutes the index holds today and yesterday; until then the Request log searches one day at a time and says so. **Once**, index
  the older retained days: *System -> Health and tasks -> Request log search index -> Build for all retained days*, or over SSH,
  as the user that owns the install, from the install directory:
  ```bash
  php scripts/logindex.php backfill
  ```
  Plan for the disk: about 190 MB per million logged requests (30 days at 240,000 a day: about 1.4 GB). The job and the panel need
  `pdo_sqlite` or `sqlite3`. Without them nothing breaks: the Request log keeps its day pager, with a one-line notice.
* **Load:** the job runs at the lowest priority, writes in batches of 1,000 lines and sleeps after each, at about half of one CPU
  and at most 5,000 rows a second (30 days of 240,000 requests: about 22 minutes over SSH, 27 from the panel). On a server of its
  own: `--throttle=100 --max-rows-per-second=0` on the command line, or `GV_LOGINDEX_THROTTLE` / `GV_LOGINDEX_MAX_RPS` on the
  worker's crontab line. The button, the SSH command and the worker's run can be started together: one writes, the others skip or wait.
* **Freshness:** the search finds rows up to the worker's last run (about a minute); the results header shows "Index up to
  HH:MM:SS". The *Day view* shows the newest rows at once.
* **Rollback:** *Turn the index off* on Health and tasks (or `php scripts/logindex.php off`) puts the Request log back on the day
  pager at once. `GV_LOGINDEX=off` on the worker's crontab line stops the job. Delete `data/panel/logindex.sqlite*` to free the space.
  Update page *Roll back* to 2026.12.17 also works; the older release ignores the file.

## The panel in the Metis admin template (2026.12.17)

* **What changed:** the admin panel is drawn with the Metis admin template (Bootstrap 5.3, MIT). Its compiled stylesheet, an icon
  subset and the Inter font are in `panel/assets/metis/`, served by the panel itself; nothing is fetched from another host. Every page,
  route, field, permission and number is the same. See [design-system.md](design-system.md#0-metis-and-bootstrap-how-a-view-is-marked-up).
* **What you will see:** the Metis layout. A sidebar with the seven groups and an icon per page (from 992 px its menu button folds it
  to icons; on a phone it slides in from the same button: the bottom bar and its "More" sheet are gone), a header with the
  breadcrumb, the Light / Dark / Auto menu and a user menu (My account, Sign out). Pages open with a title, one sentence and the
  actions on the right; the longer explanation is in a collapsed **About this page**. Tables stay tables on a phone and scroll
  sideways inside their card. "Page not found" and "not allowed" are full error pages without the sidebar.
* **Theme:** the Light / Dark / Auto choice saved in the browser carries over. Without JavaScript the panel is now light (it followed
  the system setting before).
* **Web server:** `panel/.htaccess` and `panel/assets/.htaccess` now also serve `assets/metis/*.css` and `*.woff2` (and nothing else
  from that folder). On nginx the `assets/` location of README §2.6 is a prefix and already covers the new folder. After a manual
  upload, the new folder needs the same permissions as `panel/assets/` (0755, files 0644; see
  [13-PANEL-WEB-ACCESS.md](13-PANEL-WEB-ACCESS.md)).
* **Unchanged:** the guard, the analyzer, config keys, log fields and the Content-Security-Policy.
* **Upgrade:** just update. **Rollback:** Update page *Roll back* to 2026.12.16.

## System -> Export (2026.12.16)

* **What changed:** a new page, **System -> Export** (administrators only), downloads one JSON file with every setting (and
  where it comes from), the rules and lists, the Dashboard reports, the models, the background jobs and the newest 100 Change
  history entries. Secrets are never in it; addresses and device ids are masked unless the box is cleared (User-Agent strings never
  are). Each export is one Change history line (`export_downloaded`). See [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#export-20261216).
* **Unchanged:** the guard, the analyzer, config keys, log fields and every other route.
* **Upgrade:** just update. **Rollback:** Update page *Roll back* to 2026.12.15.

## Link previews are never fake crawler claims (2026.12.15)

* **What changed:** a `known_bots` name that is also in `preview_bots` (in the shipped config: `facebookexternalhit`) is
  a crawler only when its in-band network check passes. When the check refutes it (`bot_asns`: the address is in another
  AS; `bot_ranges`: the address is outside the published list), the request is handled exactly as a link preview, as
  before 2026.12.07: `act` `allow_preview` on the site-wide `limits.preview` budget of its name, then like any other
  client. It gets no verdict (`botv` stays empty), no `BOT_FAKE`, no +35 and no new reason code; the row's `bot` field is
  the preview name when the preview pass is given. From AS32934 it is still a verified crawler (`allow_bot`, `botv` `ok`);
  without the ASN database it is a link preview as since 2026.12.07 (`BOT_ASN_UNKNOWN` on the row). A known bot that is
  **not** in `preview_bots` (`meta-webindexer`, `facebookcatalog`, `meta-externalads`, the AI crawlers) is refuted as
  before (`botv` `bad`, `BOT_FAKE`).
* **Dashboard:** a link-preview pass (`allow_preview`) is now a bot signal: it is counted as a bot **let through**
  (summary, *From bots*, *People and bots per hour*, *Where requests come from*) and in *Biggest bots today* under its
  preview name (`facebookexternalhit`, `TelegramBot`, `WhatsApp`, ...; from the row's `bot` field), not as a fake claim
  and not under a name taken from its User-Agent ("Facebot"). Before, a link-preview pass counted as a person, so every
  install sees its bot share go up by its link previews. A request past the preview budget that only gets the browser
  check stays unverified, as before.
* **Why:** after 2026.12.07, requests from more than 1,000 Iranian mobile and home addresses a day whose User-Agent
  contains `facebookexternalhit` were logged as `BOT_FAKE` (+35) and got the browser check. They are the Instagram and
  Facebook apps prefetching a shared link on the phone, from the visitor's own network, not Meta's crawler; before
  2026.12.07 they were `allow_preview`.
* **Unchanged:** the shipped `known_bots` keeps `facebookexternalhit` (safe there only with this fix), and the shipped
  `preview_bots` keeps it too; both are needed. Google and Bing (reverse DNS) are unchanged: only the in-band
  network checks (`bot_asns`, `bot_ranges`) hand a refuted preview name to the link-preview step.
* **Upgrade:** an install that removed `facebookexternalhit` from `known_bots` as a workaround (production did) can add it
  back after this update (Settings -> Bots and verification -> Known bots), so Meta's real link-preview crawler from AS32934 is a verified
  crawler again instead of drawing on the preview budget. Keep it in *Link-preview services* as well.
* **Bot model labels:** a refuted claim of a name in `preview_bots` is no longer a bot label. The nightly job's label
  builder (`analyzer/labels.py`) skips a row with `botv` `bad` (`BOT_FAKE`) whose `bot` field (the `known_bots` name the
  guard matched) is a link-preview name, whatever refuted it; the identity can still be labelled by its other rows
  (honeypot, another refuted name, ground truth, or as a human). A refuted claim of any other known bot (`meta-webindexer`,
  Googlebot by reverse DNS, ...) is a *refuted crawler claim* label as before. The analyzer reads the names from the guard's
  effective configuration (`config.php` plus the panel's *Link-preview services*, through `scripts/config-dump.php`), or uses
  the shipped five when it cannot read them. Rows logged before 2026.12.02 have no `bot` field and count as before.
* **Data logged before the update:** rows written by 2026.12.07 to 2026.12.14 still carry `botv` `bad` and `BOT_FAKE` for
  these requests. The dashboard shows them as stopped fake claims until they leave its window. The bot model's labels
  ignore them from the first nightly run after the update: on production the *refuted crawler claim* source had jumped
  from 78 to 665 identities in one day, nearly all of them these phones, and the Models page shows the corrected count
  after that run. A bot-model candidate trained before the update (the weekly `train-clf` run) learned those phones as
  bots: do not promote it. Train a new one after the update (Models -> *Train the bot model*, or wait for the next weekly
  run), which uses the corrected labels.

## Longer crawler lists in Settings (2026.12.14)

* **What changed:** `known_bots` and `preview_bots` take up to 64 names (was 20), `bot_suffixes` up to 64 crawlers (was
  30) of up to 20 suffixes each (was 10). A list refused for its length names its limit ("Too many entries (max 64).",
  "Too many values for one name (max 20)."), and Settings shows the limit under every list box. The other limits are
  unchanged.
* **Why:** step 2 of the 2026.12.10 upgrade (the shipped `known_bots` plus the eight AI crawlers, 21 names) was refused
  with "Too many entries.".
* **Upgrade:** nothing to do. If Settings refused step 2 of the 2026.12.10 notes, do that step again now.

## Feed presets: Google and UptimeRobot moved their lists (2026.12.14)

* **What changed:** the preset *Google common crawlers* points at
  `https://developers.google.com/static/crawling/ipranges/common-crawlers.json`. The old URL
  (`.../static/search/apis/ipranges/common-crawlers.json`) answers 404 since Google moved it. The preset *UptimeRobot* points at
  `https://cdn.uptimerobot.com/api/IPv4.txt`, the list UptimeRobot's locations page publishes now; the old
  `https://uptimerobot.com/inc/files/ips/IPv4.txt` still serves the same list today. The other eight presets (ArvanCloud,
  Cloudflare, and the Anthropic, OpenAI and Perplexity crawler range lists) are unchanged: they are the URLs their
  operators document. Every preset URL is now in one list in the code (`GP_FEED_PRESET_URLS`, `panel/feeds.php`).
* **Upgrade:** a preset only fills the form of a new feed, so a feed added before keeps its old URL. On IP lists ->
  Auto-updated lists:
  1. A feed with the old Google URL fails on every run. Open it (**Edit**), set its URL to the new one above, press
     **Save**, then **Update now**. Its allow list, mode and schedule stay as they are.
  2. Optional: do the same for a feed with the old UptimeRobot URL, before UptimeRobot stops serving it.

## AI crawlers verified by their published IP ranges (2026.12.10)

* **What changed:** a new config key `bot_ranges` (name => URL) marks known bots that are verified by the IP range list
  their operator publishes. The list is downloaded by an auto-updated list with the new destination **Crawler ranges**
  (IP lists -> Auto-updated lists; same downloader, same daily schedule), or pasted / uploaded there by hand, into
  `lists/botrange-<hash of the URL>.txt`, and
  the guard reads that file in the request path: an address inside is a verified crawler (`act` `allow_bot`, `botv`
  `ok`, counted under its name on the dashboard, outside `limits.bot_unverified`); the same User-Agent from anywhere
  else is a refuted claim (`botv` `bad`, `BOT_FAKE`, +35, processed like any client). A list keeps working at any age;
  when its last good update (downloaded or pasted) is older than 30 days the Health page and the list row warn. No list
  at all, or an unreadable one, fails **closed**: no pass, no verdict, reason `BOT_RANGES_MISSING`, and a warning on the
  Health page. Built-in defaults:

  | known_bots name | range list (operator documentation) |
  |---|---|
  | `claudebot`, `claude-searchbot`, `claude-user` | `https://claude.com/crawling/bots.json` (one list for all three) |
  | `gptbot` | `https://openai.com/gptbot.json` |
  | `oai-searchbot` | `https://openai.com/searchbot.json` |
  | `chatgpt-user` | `https://openai.com/chatgpt-user.json` |
  | `perplexitybot` | `https://www.perplexity.ai/perplexitybot.json` |
  | `perplexity-user` | `https://www.perplexity.ai/perplexity-user.json` |

  `bot_asns` now ignores shared cloud and CDN AS numbers (AWS, Azure, Google Cloud, Cloudflare and others,
  `gv_shared_asns()`): anyone can rent an address there.
* **Why:** these operators publish no reverse-DNS names, so the analyzer's verifier could never confirm them and every
  claim stayed on the shared unverified budget, open to anyone sending the same User-Agent. ClaudeBot claims on
  production come from AWS addresses; Anthropic's list has no AWS address, so they stay stopped (now as `BOT_FAKE`).
* **Unchanged:** Google and Bing (reverse DNS) and Meta (`bot_asns`, AS32934). `known_bots` does not ship with the new
  names. An existing allow feed for one of these operators (for example a hand-made `feed-perplexitybot`) keeps working
  as an allow list: it lets ANY User-Agent from those addresses through and logs them as `IPL_ALLOW`, not as the crawler.
* **Upgrade, in this order:**
  1. IP lists -> Auto-updated lists: add the six presets "Anthropic (ClaudeBot, Claude-SearchBot, Claude-User)",
     "OpenAI GPTBot", "OpenAI OAI-SearchBot", "OpenAI ChatGPT-User", "Perplexity PerplexityBot", "Perplexity
     Perplexity-User" (destination Crawler ranges, daily: press **Add** on each preset, then **Save**) and press
     **Update now** on each. The feeds cron job (`analyzer-cron.sh feeds`) keeps them fresh.
     **If the server cannot download a list** ("could not connect"): on that list's row open *Paste or upload a list*,
     paste what the operator's URL shows in a browser (its JSON), or upload the saved file, press **Check the list**,
     read the added / removed / unchanged counts, then **Apply this list**. Set that list's schedule to *manual* so the
     daily download stops failing; paste the current list again when the Health page says it is older than 30 days.
  2. Settings -> Bots and verification -> `known_bots`: add the names you want to let through (one per line):
     `claudebot`, `claude-searchbot`, `claude-user`, `gptbot`, `oai-searchbot`, `chatgpt-user`, `perplexitybot`,
     `perplexity-user`. A name added before its list is downloaded or pasted gets no pass (and a Health warning), never a pass
     by User-Agent.
  3. Optional: once PerplexityBot shows as `allow_bot` / `botv` ok, disable an old allow feed for the same addresses.
  `bot_ranges` needs no edit (an existing `config.php` without it gets the defaults).
## Order success pages are purchase labels; purchase routes in the panel (2026.12.12)

* **What changed:** the human label source `purchased` (2026.12.09) matched only `payment/*/callback`, the page an online
  payment gateway returns the customer to, so every order paid without one was missed: bank transfer, cheque, cash on
  delivery, crypto, free checkout, and any future method without a callback. The default purchase routes are now
  `checkout/success`, `newcheckout/success` and `payment/*/callback`: the order success page is the one step every placed
  order reaches. A row's route is its `?route=`, its `_route_` or its path (SEO URLs); page navigations only (`nav` 1).
* **A success page needs a checkout step before it:** OpenCart renders `checkout/success` without an order, so a client
  could open it directly. A success route counts only when the same identity reached a checkout step earlier in the same
  label window: any `checkout/...`, `newcheckout/...` or `payment/...` request (page view or XHR, exempt rows included). The
  success page itself is never a step. A gateway return under `payment/` (`payment/*/callback`) counts on its own, as before.
* **Where it is set:** Settings -> Analyzer -> *Purchase routes* (`analyzer.purchase_routes`), one route pattern per line,
  `*` = one whole segment. "Routes that prove a placed order. Add your checkout's success route if it differs." A pattern of
  `*` alone, a `*` inside a segment, a query (`?`, `&`, `=`, `#`) or a space is refused by name. An empty box means no
  purchase labels.
* **Moved, not copied:** `purchase_routes` in the analyzer config file (`GV_ANALYZER_CONFIG`) is no longer read. A file that
  still sets it gets a warning on every nightly run (status warning) naming the panel setting, and the run uses the panel's
  routes (or the default).
* **Models card:** under "Human - completed a purchase", one row per route with its identities and sessions ("by route:
  `checkout/success`"), a route nobody reached included, so you can see which routes match on your shop. A buyer that
  reached the gateway callback and then the success page counts under both. The split appears after the first nightly
  run of this version.
* **Unchanged exclusions:** never labelled are identities with a `STAFF` row (an operator's order), scripted clients,
  identities with a bot label (honeypot, refuted claim) and operator ground truth `1`. Cart and checkout-form routes never
  count. One tightening: an address without a device id needs a page that is neither exempt nor a purchase proof (the
  success page is a gated page, so a client that fetched only it no longer counts as having browsed the shop).
* **Upgrade:** nothing to do for a standard OpenCart 2.0.3.1 checkout or the one-page `newcheckout` module. If your
  checkout's success page has another route or a friendly URL, add it in Settings -> Analyzer (for `/order-complete`,
  write `order-complete`); its checkout steps must still be `checkout/...`, `newcheckout/...` or `payment/...` routes. If you had set `purchase_routes` in the analyzer config file, copy its routes into the panel
  setting and delete the key from the file. Expect more human labels on the Models card after the next nightly run.

## Completed purchases are human labels (2026.12.09)

* **What changed:** a new human label source for the bot model, `purchased`: an identity (device id; an address only
  when it has no device id and also browsed the shop) whose browser navigated to a payment gateway's return route
  (`purchase_routes`, analyzer config file, default `payment/*/callback`) within the label window. It needs neither two
  sessions nor 20 s of dwell. The Models card shows it as "Human - completed a purchase", identities and sessions.
  Never labelled: identities with a `STAFF` row, a scripted client, or any bot label. Cart and checkout-form routes
  never count.
* **Log rows:** an `exempt` row now carries `tok` and `dev` of the visitor's token / observe cookie (they were always
  `m` and empty), and the reason `STAFF` when the request carries a valid staff cookie. Log only: the request stays
  exempt, with no Redis round trip, score, counter or limit. The dashboard snapshot counts a STAFF exempt row under
  "allow lists and staff" (it always leaves STAFF rows out) instead of "exempt".
* **Unchanged:** every decision of the guard, the eligibility gates (precision >= 0.98, 300 human / 50 bot identities,
  ...), and `signals.clf` (still off by default; nothing switches it on).
* **Upgrade:** nothing to do. If your gateway returns to another route, set `purchase_routes` in the analyzer config
  file (`GV_ANALYZER_CONFIG`), e.g. `["payment/*/callback", "payment/*/return"]`. Do not list cart or checkout routes.
  (Since 2026.12.12 this is a panel setting, Settings -> Analyzer; the file key is ignored.)

## Meta crawlers verified by their network (2026.12.07)

* **What changed:** a new config key `bot_asns` (name => AS numbers) marks known bots that are verified by the network
  they crawl from instead of reverse DNS. The guard checks it in the request path against the ASN database
  (`geo/asn.bin`, GeoIP page): an address in a listed AS is a verified crawler (`act` `allow_bot`, `botv` `ok`, counted
  under its name on the dashboard); an address in any other AS is a refuted claim (`botv` `bad`, `BOT_FAKE`, +35,
  processed like any client); with no ASN database, or an address it does not know, the claim fails **closed**: no
  crawler pass, no verdict, new reason code `BOT_ASN_UNKNOWN`. The shipped default lists Meta's `meta-webindexer`,
  `facebookexternalhit`, `facebookcatalog` and `meta-externalads` with AS32934. Meta's AI-training crawler
  `meta-externalagent` is deliberately not listed.
* **Why:** `meta-webindexer/1.1` fetched a page from 57.141.0.0/16, got the browser check and posted the solution from
  173.252.0.0/16; with `challenge.bind_ip` on every solution was `nonce_bad`. A verified crawler never sees the check.
* **Unchanged:** Google and Bing are still verified by reverse DNS; the analyzer's verifier does not look at the Meta
  names (they are not in its own `known_bots`). Without the ASN database `facebookexternalhit` keeps its
  `allow_preview` budget exactly as before.
* **Upgrade:** `bot_asns` needs no edit (an existing `config.php` without it gets the default). `known_bots` comes from
  `config.php` or the panel, so add the four names there (Settings -> Bots, or copy the list from the shipped
  `guard/config.php`). Install the ASN database if it is not there yet, or the Meta crawlers keep getting the check.

## Staff bypass via a signed cookie (2026.12.05)

* **What changed:** a shop operator signed in to the OpenCart admin can carry a signed cookie (`_gvs`, set by the new
  `guard/integrations/opencart-staff.php`). With a valid one the guard treats the request like an enforced allow list:
  `act` `allow_override`, `ovr` `allow`, `rs` `["STAFF"]`, and no score, browser check, CAPTCHA, rate-limit or
  ignored-check counting. Live and the Request log hide STAFF rows together with the allow lists (`monitor.hide_allow`).
  The dashboard snapshot always leaves them out and counts them in the exclusions box under "allow lists and staff".
* **New:** the setting `staff.ttl` (default 43200 s) and the key file `guard/staff.key.php`. The panel creates the key on
  its first page view after the update, then never shows it; it is protected from updates and git-ignored. Also new:
  the Settings tab *Staff bypass* with **Rotate secret**, the reason code `STAFF` (docs/14), and the audit events
  `staff_key_created` / `staff_key_rotated`.
* **Unchanged:** the log row layout, the existing reason codes, every other decision. Without the manual edit in the
  shop admin nobody gets the cookie, and nothing changes.
* **Upgrade:** update, open the panel once (this creates the key), then make the one edit in
  `admin/controller/common/header.php` described in
  [04-CMS-INTEGRATION.md](04-CMS-INTEGRATION.md#staff-bypass-shop-operators-are-never-checked-on-the-storefront-20261205).
  **Rollback:** *Roll back* on the Update page to 2026.12.04. The `_gvs` cookies are then ignored; the documented admin lines
  check `is_file()` first and run the include inside `try { ... } catch (\Throwable $e) { }`, so the admin keeps working
  even where the integration file is gone or damaged. Remove them when you no
  longer want the bypass.

## User-Agent logged up to 512 characters (2026.12.03)

* **What changed:** the guard logs the first 512 characters of a User-Agent (field `ua`) instead of 120. *Quick block* makes a prefix rule for a logged User-Agent of 512 characters or more, and for one of exactly 120 (an old cut row); otherwise an exact rule.
* **Old rows:** rows logged before this version stay cut at 120 characters; nothing rewrites them. They leave the 24-hour dashboard window within a day, and the Request log shows them as they were logged until the log files age out.
* **Unchanged:** rule matching (rules always used the full User-Agent), config keys, routes, reason codes, `uah`, and the log reader's byte budgets. Log rows are longer for long User-Agents.
* **Upgrade:** just update. **Rollback:** Update page *Roll back* to 2026.12.02 (rows logged meanwhile keep their 512-character `ua`).

## Bots stopped / let through per network, crawlers by name (2026.12.02)

* **What changed:** *Where requests come from* splits each network's bots into *bots stopped* (red) and *bots let through* (orange), with the legend of the per-hour chart. *Biggest bots today* groups a verified crawler (`botv` `ok`) by its crawler name ("Googlebot", "bingbot") before the browser family, also when the logged User-Agent (cut to 120 characters) lost the name.
* **Unchanged:** config keys, routes, log fields, reason codes, the guard and the 2026.12.01 bot definition. The snapshot adds a 10th number (bots stopped) to each `dash.top` entry; the analyzer's row store keeps the row's `bot` field. An older snapshot is read as before.
* **Upgrade:** just update; the bars change at the next dashboard refresh, and verified crawlers stored before the update keep their old family until they leave the 24-hour window. **Rollback:** Update page *Roll back* to 2026.12.01.

## One definition of a bot on the dashboard (2026.12.01)

* **What changed:** the dashboard counts a request as a bot only when it carries a signal (a rule or IP list in either mode, the score block, the rate limit, a failed check, the escalation, the honeypot, a verified crawler). A request whose only reason is the guard's own browser check (no token yet, also outside the browser-check share, `SH_CANARY`) is **unverified**, a separate number. `SH_CANARY` alone no longer counts as "would be stopped": the *Would be stopped* tile, the Logs filter `wa=yes` and the Live "test mode" class drop those rows (`wa=no_token` now matches them). Details tiles show their numbers again; the *Browser-checked* solve rate is the funnel's (visitors); the Models card shows the bot model's candidate and next training.
* **Unchanged:** config keys, routes, log fields and reason codes; the guard. The snapshot adds `u` / `bs` / `bp` to the hourly buckets and two numbers to each `dash.top` entry; the panel reads an older snapshot (and hours folded before the update) the old way.
* **Upgrade:** just update; the numbers change at the next dashboard refresh (snapshot job). **Rollback:** Update page *Roll back* to 2026.11.57.

## Local test runner, no automatic CI (2026.11.48)

* **What changed:** for developers only. `scripts/test-all.sh` runs the test suites locally and prints a summary table; the GitHub Actions workflow runs only when started by hand. See [README §2.14](../README.md#214-testing-and-ci) and `CLAUDE.md`.
* **Unchanged:** everything an install runs. The ZIP adds `scripts/test-all.sh`, `scripts/setup-dev.sh` and `CLAUDE.md` (a Markdown file at the top level, like the README); the 2026.11.47 updater accepts both.
* **Upgrade:** just update. **Rollback:** Update page *Roll back* to 2026.11.47.

## A dashboard in plain words and rule cards (2026.11.46)

* **What changed:** the dashboard starts with a summary sentence, four cards (all requests, from bots, stopped, browser checks), a *People and bots, per hour* chart (same hour last week, change markers, a click opens the Request log at that hour), *Biggest bots today*, *Where requests come from* and *Needs your attention* with its own buttons; the previous cards are under a collapsed **Details** section ([docs/15](15-DASHBOARD.md#150-the-page-top-to-bottom-20261146)). The Rules page shows filter chips and one card per rule with a plain sentence; the editor has When / Then blocks and *What this rule would catch* on demand ([docs/09](09-ADMIN-PANEL.md#the-rules-page-20261146)). *Pause all protection* moved from the status strip to the page header.
* **Unchanged:** config keys, setting names, routes, POST fields, log fields, reason codes, CLI commands, `rules.json`. No guard code on the request path changed. The snapshot keeps every key it had and adds `dash.lastweek` and `dash.families`; the row store format is unchanged (no rebuild).
* **New files (none in the ZIP):** `geo/asn-kinds.txt`, the network kinds you can edit (written with a seed list the first time the dashboard opens, if `geo/` is writable) and `geo/asn-names.json`, the organisation names of the ASN database (written by the next GeoIP compile; until then networks show as `AS12345` or their short name). Both live in `geo/`, which the updater keeps.
* **Roles:** the Monitoring operator no longer sees the *Pause* / *Resume* button, which the server always refused for that role. No button was added anywhere.
* **After the update:** the bot families and the dashed line appear with the next snapshot run (every few minutes); the dashed line needs 8 days of logs.
* **Upgrade:** just update (the ZIP installs with the 2026.11.45 updater; no new folder or file type).
* **Rollback:** Update page *Roll back* to 2026.11.45. Nothing to migrate; the old dashboard ignores the two new snapshot keys and the two files under `geo/`.

## Plain words, a grouped menu and design tokens (2026.11.45)

* **What changed:** labels only. The menu has five groups (Overview, Traffic, Protection, Learning, System) and every page, button and setting uses plain words (Test mode, Active, Browser check, Pause all protection, Temporary decisions, What-if test, Change history ...). The full old -> new table is in [docs/09](09-ADMIN-PANEL.md#panel-glossary-and-the-menu-20261228). New page **Your labels** (`?r=labels`). New colours (design tokens), Test mode pills are amber and Active pills green.
* **Unchanged:** config keys and setting names, routes (`?r=...`; bookmarks keep working), log fields, reason codes, CLI commands, cron job names, API / JSON answers. No guard code on the request path changed, no data or Redis change.
* **One renamed value:** the allow list an auto-updated list (feed) manages is now named `Auto-updated: <name>` instead of `Feed: <name>`; its id (`feed-<id>`, `IPL_ALLOW:feed-<id>` in the log) is unchanged. The name is rewritten at the list's next update.
* **Upgrade:** just update (the ZIP installs with the 2026.11.44 updater; no new folder or file type). Press Ctrl+Shift+R once only if a proxy in front ignores `Cache-Control: no-store`.
* **Rollback:** Update page *Roll back* to 2026.11.44. Nothing to migrate; the old panel shows the old words (and renames a managed list back to `Feed: <name>` at its next update).

## An honest classifier (2026.11.44)

* **What changed:** the classifier is evaluated on a split by identity (train / validation / test, threshold on validation, numbers on test), with class weights, and gated: 300 human identities, 50 bot identities, no bot identity above 10 % of the bot sessions, 2 bot label sources, test precision. New settings (Settings -> Analyzer): `clf_min_human_ids`, `clf_min_bot_ids`, `clf_max_identity_share`. The Models page shows label counts by identity and session, the gates, the confusion matrix of the test identities, the human false-positive rate with its 95 % upper bound, a behaviour-only model and a 7-day Replay. No guard code on the request path changed.
* **What you will see after the update:** the live classifier (if there is one) is **not eligible**: it was trained on the old, ungrouped split. While `signals.clf` is off (the default, and production) it keeps writing its verdicts to the logs as before; Settings refuses to switch `signals.clf` on until an eligible candidate is promoted. If `signals.clf` was on, nightly writes no clf verdicts from it (they expire within `ml_ttl`), the dashboard warns, and the signal adds nothing to the score; switch it off or promote an eligible model.
* **Training:** the classifier is trained only to the candidate path, also on a fresh install (no automatic first promotion). Nightly trains one by itself only when there is neither a live nor a candidate classifier; the weekly `train-clf` job refreshes the candidate. On a monitor-mode install the realistic way to reach 300 human identities is operator ground truth (`identity,0`, no handshake needed) with observe tokens on.
* **Promotion:** only an eligible candidate, only by hand, and only after its Replay of the last 7 days is shown: the Models page asks for a confirmation; `ctl.py promote-model clf` prints it and asks you to type `promote` (or `--yes`; scripts that called it without a terminal now need `--yes`).
* **Upgrade:** just update (ZIP with the 2026.11.43 updater, no new folders or file types). The next nightly or `train-clf` run writes the new candidate.
* **Rollback** to 2026.11.43: the old code ignores the new metrics and settings (the three `analyzer.clf_*` overlay keys are dropped when the old guard reads the overlay) and goes back to the old precision check; a candidate trained by 2026.11.44 still loads there (same features, same file). Nothing to migrate.

## Observe tokens and the challenge share (2026.11.43)

* **What changed:** two new settings, both off by default: `challenge.observe_tokens` (Settings -> Tokens and challenge behaviour) and `challenge.pct` (Settings -> Enforcement, default 100). With the defaults nothing changes: no new cookie, header, log field, reason or Redis key, and no extra work per request (one array lookup each). New when switched on: the token level `o`, the log field `ot`, `tok=o` on rows, the reason `SH_CANARY`.
* **Upgrade:** just update (the ZIP installs with the 2026.11.42 updater: `update-prev-e2e.sh`). No new folder or file type; nothing to configure.
* **Turning observe tokens on (monitor mode):** expect the Requests tile's "observe" share to grow over a day as visitors come back, `dev` on monitor-mode rows, the nightly job writing ml / reputation verdicts per device, and about 2.6 x the Redis commands for those visitors (same two round trips, see the CHANGELOG). If a CDN or proxy in front of the site caches pages, check that it honours `Cache-Control: private` (LiteSpeed's page cache is told `no-cache` explicitly). Switching it off stops it at once: existing cookies are ignored (`tok=b`).
* **Using the challenge share:** set it BEFORE switching `enforce.challenge` on (e.g. 5 or 10), watch the funnel (served share) and *Would act if enforced* (`SH_CANARY`, the rest), then raise it. `python3 analyzer/replay.py --set enforce.challenge=true --set challenge.pct=10` shows what would be served. With a share below 100 % the dashboard says *partly enforcing*.
* **Rollback:** Update page *Roll back* to 2026.11.42. The old guard discards the two overlay keys on read, so the challenge is served to everybody again if `enforce.challenge` is on (**set the share back to 100 % or switch `enforce.challenge` off before rolling back** if you relied on the share). Observe cookies already in browsers are read as `tok=b` (a token that does not verify), exactly as with the setting off; they are not re-issued and expire after `token_ttl`. Rows with `tok=o`, `ot` and `SH_CANARY` stay readable by the old panel (shown as raw codes).

## Panel UX for production monitoring (2026.11.42)

* **What changed:** see the CHANGELOG entry. Operator-visible: (1) the dashboard's **would act if enforced** tile and the chart's monitor-only layer drop from about 90 % of the requests to the requests a rule, list, limit or score would really have acted on (the old number was the check page of an install in monitor mode, now shown under the tile); (2) Job health has neutral states; (3) Settings has a **Monitoring** tab (exclusions: panel, server, enforced allow lists hidden by default); (4) the phone menu has **More**; (5) the IP list editor opens with the entries and previews the change; (6) Logs has First / Older / Newer / Last, a jump-to-time field and page sizes; (7) the session cookie is `SameSite=Lax`.
* **Upgrade:** just update (the ZIP installs with the 2026.11.41 updater: tested by `update-prev-e2e.sh`). The **first** snapshot / verify run after the update rebuilds the analyzer's derived store once (its version is 2: the hourly cells hold the new definitions): it reads the 9 days of logs once at idle priority, as after 2026.11.38. The exclusions apply from that snapshot (at most 15 minutes; **Jobs -> snapshot**). Until then the dashboard says the numbers were made before them. Nothing to configure; nothing in `config.php` or the overlay needs editing (`monitor.*` keys are new and optional).
* **Rollback:** Update page *Roll back* to 2026.11.41. The old code ignores `logs/.panel-prefix`, `data/panel/jobs-first.json`, `analyzer/exclusions.py` / `wouldact.py` and the new overlay keys (`monitor.*`, which the old guard discards on read); it sees the store's version 2 as foreign and rebuilds it once, as it would for any store it did not write. The `snapshot.json` the new code wrote has extra blocks (`monitor`, `identify`, `kpi.no_token`) that the old dashboard ignores. Lists edited with the new editor are plain text files the old editor reads (an `# expires=` comment is kept; the old editor dropped it on its next save).
* **Operator labels:** the panel writes `analyzer/ground-truth.txt` (the classifier's operator ground truth, which already existed as a hand-edited file); the web server user must be able to write it (or the `analyzer/` directory, which it already writes to). Rolling back leaves the file as it is: the old code reads it exactly as before.
* **`log_skip_params`**, **"Block / Challenge this User-Agent"** and the label buttons are new and optional: nothing changes until you use them. The old guard discards the `log_skip_params` overlay key on read, so a rollback just stops skipping those routes.
* **Cron check:** run `scripts/cron-check.sh` as the user that owns the install; as root it now says so and names that user instead of reporting every job missing.
* **If your browser shows `SameSite=None` for the panel cookies:** the panel sends `Lax` (session) and `Strict` (login token, known device); something between PHP and the browser rewrites the header (a CDN or proxy rule, a security module).
## Hotfix (2026.11.41)

* **What changed:** log rotation walks one plain-text listing of the day files (it read them through a process substitution, `< <(find ...)`, which needs `/dev/fd`; the production host has none, so the list was empty and nothing was compressed). A finished day that is still plain without having waited for the idle window now makes the run FAIL instead of reporting ok.
* **Upgrade:** just update; the next run (or `bash scripts/guard-logrotate.sh` by hand) compresses the old days.

## Hotfix (2026.11.40)

* **What changed:** see the CHANGELOG entry. The release ZIP no longer contains a `data/` folder (the 2026.11.38 updater refused it); the panel creates `data/` and `data/panel/` (0700, deny `.htaccess`) on the first request. Log rotation compresses every finished day on every run and reports which days waited and why; retention follows the date in the file name. The crontab check names a crontab line it could not understand.
* **Upgrade:** from 2026.11.38 use the Update page with the ZIP of this release (no editing). From 2026.11.39 just update. A `data/` folder that already exists is kept; if the update lists `data/.htaccess` and `data/.gitkeep` as removed, that is expected (the panel writes `data/.htaccess` again on the next request).
* **Log files:** the first run of `guard-logrotate.sh` after the update compresses the old plain days (170 MB each takes a few seconds at idle priority). Run it once by hand to see the report: `bash scripts/guard-logrotate.sh; cat analyzer/.jobstatus-logrotate.json`.
* **Rollback:** Update page *Roll back*; nothing else changes.

## Audit fixes (2026.11.39)

* **What changed:** see the CHANGELOG entry (security, logic, performance). Things an operator can notice: (1) the panel's runtime files live in **`data/panel/`** (new config key `panel_data_dir`); (2) the sign-in form has a hidden token (a script that logs in with curl must fetch the login page first and send its `csrf` field and cookie); (3) an update that changes `analyzer/requirements.txt` **no longer installs the packages by itself**: the result page has a button (or run `pip install -r analyzer/requirements.txt` yourself); (4) the packages are pinned to exact versions (`scikit-learn==1.6.1` ...: if your environment has newer ones and a saved model loads fine, pip will downgrade them when you press the button, retrain afterwards); (5) `X-Forwarded-Proto` is believed only from `trusted_proxies` / `cdn_ranges`: **behind a TLS-terminating proxy put the proxy's address there**, or the panel and the challenge set non-Secure cookies; (6) query-string values of sensitive parameters are logged as `***` (setting `log_redact_params`); (7) a model file must be owned by the user running the analyzer and not group/world writable, or it is not loaded (`inspect` says "refused to load"); (8) the honeypot mark of an IPv4 address without a device now lasts an hour (`honeypot_ip_ttl`).
* **Upgrade:** just update. The first panel request migrates `users.json`, `audit.jsonl` and `jobs-seen.json` to `data/panel/` (idempotent; the old copies stay in `panel/` for a rollback). The first request after the update that comes from a LATER release removes them. If `data/` cannot be created the panel keeps using `panel/`. Honeypot marks written by the old release (`gv:hp:<ip>`) are ignored; new ones are `gv:hpd:` / `gv:hpn:`.
* **Rollback:** Update page *Roll back*. The old release reads `panel/users.json` and `panel/audit.jsonl` again: those copies are exactly as old as the migration, so a user added or a password changed after the update is **not** in them (copy `data/panel/users.json` over `panel/users.json` by hand if you need it). New config keys are discarded by the old guard.
* **Nothing to configure** unless you use a TLS-terminating proxy (point 5) or want `panel_data_dir` elsewhere.

## Disk I/O and log volume (2026.11.38)

* **What changed:** (1) The snapshot and the bot verification read only the log bytes appended since their last run (a derived store in `analyzer/rowstore/`, `analyzer/daily/`, `analyzer/.ingest-state.json`); on an 80 MB-a-day site the snapshot went from about 6 GB of memory and a minute of CPU every 15 minutes to a few hundred MB and seconds (docs/08-ANALYZER-PHASES.md, Incremental reading). (2) Every background job runs under `nice -n 19` / `ionice -c3` when they exist. (3) The panel's own page views are left out of the request log (`log_skip_panel`, the prefix is noted in `logs/.panel-path` when the panel is opened); `log_sample.exempt` and `log_write_timeout_ms` are new. (4) Log rotation decides what a finished day is without the clock (the newest file name is the live one), writes archives atomically, compresses at idle priority and reports a reason for every day it skipped. (5) A day that exists as both `.jsonl` and `.jsonl.gz` is no longer counted twice. (6) Retention: a **new** install's `config.php` says 30 days; an existing install keeps its value (and the built-in 60 when it names none). Settings -> Log storage and the dashboard card show the projected disk use.
* **Nightly:** the nightly job now runs in bounded memory and in minutes (bucketed by identity, batched scoring, training on a random reproducible sample of at most 200 000 sessions: docs/08-ANALYZER-PHASES.md). The models it trains differ from before only when a window has more than 200 000 sessions of a kind. New setting **`log_skip_ips`** (Settings -> Log storage): addresses and CIDRs whose requests are not written to the log.
* **Upgrade:** just update. The **first** snapshot / verify run after the update reads the 9 days of logs once to build the store (about the cost of one old run, at idle priority); every run after that reads only new bytes. Nothing to configure. Nothing the guard reads changed, no log field was renamed or shortened.
* **Rollback:** Update page *Roll back* to 2026.11.37: the old code ignores the new files (`rowstore/`, `daily/`, `.ingest-state.json`, `logs/.panel-path`, the new overlay keys, which the old guard discards on read) and reads the logs itself as before. Update forward again and the cursors are checked against the files, never trusted. The store can be deleted at any time.
* **Reading `logs/.last-rotate`:** it now also has `skipped_live`, `skipped_idle`, `newest` and `failed_notes`, which say why a day was not compressed.

## Dashboard v2 (2026.11.36)

* **What changed:** the dashboard layout, charts and reports (README 1.5, docs/15). Nothing in the guard, the configuration or the log format changed.
* **Upgrade:** just update. The new reports fill in after the next snapshot run (at most 15 minutes; **Jobs -> snapshot**): until then the cards say "the next snapshot run adds this report". The snapshot job reads 9 days of logs (it read 3), so on a very busy site its run takes a little longer; it stays read-only. (Since 2026.11.38 it reads only the bytes appended since its last run.)
* **Rollback:** Update page *Roll back*. The old dashboard ignores the extra `dash` block in `snapshot.json`.

## Asset cache busting (2026.11.35)

* **Fix:** after an update the panel kept showing old CSS until the operator pressed Ctrl+Shift+R several times (a fixed `assets/app.css` URL, cached by the browser and by LiteSpeed). Every asset URL now carries `?v=<VERSION>-<hash of the file>` (one helper, `gp_asset_url()`), the fonts moved from `app.css` into `views/layout.php` so they are versioned too, and `panel/assets/.htaccess` lets a versioned asset be cached for a year (an unversioned request must revalidate). Every panel response (pages, JSON, CSV, redirects, the recovery pages) also sends `X-LiteSpeed-Cache-Control: no-cache`.
* **Upgrade:** a browser that cached the OLD `assets/app.css` needs one Ctrl+Shift+R after this update (the page it holds already points at the old URL); from then on updates are picked up at once. On nginx add the two lines from README §2.6 (`map $arg_v ...` and the `assets/` location); a CDN or proxy in front must honour `Cache-Control: no-store` for `/gv-admin/`.
* A new file `panel/assets/.htaccess` ships with the update (the updater already allows `.htaccess`). On **Apache** it gives a versioned asset `public, max-age=31536000, immutable` and an unversioned one `no-cache`. **OpenLiteSpeed** answers static files itself and ignores `Header` / `Expires` from `.htaccess` (CI-verified): it keeps its own `max-age=604800` (7 days; raise the virtual host's *Expires Default* if you want longer). Apache with `AllowOverride None` ignores the file too. In every case the versioned URL is what fixes the stale-CSS problem; the long cache is only an optimisation.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`: the old layout references `assets/app.css` and the old `app.css` carries the fonts again, so nothing is left half-way.

## Live requests (2026.11.34)

* **New page: Live requests** (side menu, for Monitoring operators and administrators; the Demo role cannot open it). It tails the current daily log from a byte-offset cursor and polls every 2 / 5 / 10 / 30 seconds (paused while the pointer is over the table or the tab is hidden): it reads only new bytes, uses no Redis and writes nothing. The same filters as Logs, quick toggles, a fixed start / end window, a per-second chart, Top right now, a details drawer with the quick actions of *Temporary blocks & allows* (administrators), Watch and CSV export. Needs `logs/` readable by the panel, like the Logs page.
* **Limits.** At most 500 rows and 1 MiB per poll (the page asks again at once while more is waiting); a window is at most two days; the response-status filter only sees outcomes that arrive in the same poll; a day's file that has been compressed by log rotation is not read (only uncompressed `guard-YYYYMMDD.jsonl`).
* Nothing to do on upgrade. `app.css` is rebuilt.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`; nothing else reads or depends on the page.

## Overrides always act; list expiry within a minute (2026.11.33)

* **Behaviour change.** An operator **deny** override used to follow `enforce.block`: on an install in monitor mode it was only logged. Now every override is an explicit operator action and acts **immediately, also in monitor mode and for a client in the holdout** (like a rule in enforce mode): deny answers 403, challenge shows the check page, CAPTCHA the image test. Only the kill switch (`guard.off`) stops them. **Check the Temporary blocks & allows page after upgrading: a deny override that was set earlier and never acted will start blocking at once.** The log reason is `OVR_DENY` (no `SH_` form); the page says "Overrides act immediately, also in monitor mode."
* **IP list expiry without waiting for the nightly job.** The compile stores the earliest future `# expires=` time as `next_expiry` in `lists/lists-status.json`; the `worker` job (every minute) reads that file (one small read, nothing else when no expiry is pending) and recompiles when the time has passed, so an expired entry stops matching within about a minute. Needs the `worker` cron entry (already required). A list edited by hand over SFTP is picked up at the next compile (any panel save, the nightly job).

**Rollback.** Update page *Roll back* or `php updates/rollback.php`; an older guard gates a deny override on `enforce.block` again, and `next_expiry` is ignored.

## Temporary blocks & allows (2026.11.32)

* **New:** the Overrides page is now **Temporary blocks & allows** (route unchanged): presets from 5 minutes, a custom number of minutes, the time left and the exact expiry, extend / shorten / remove, and a new kind **Challenge** / **CAPTCHA** (`gv:chal:<id>`, value `1` / `c`). Precedence allow > deny > CAPTCHA > challenge; it needs no enforce switch. The guard reads the two new keys in its existing Redis pipeline (no round trip added). An older guard ignores the `gv:chal:` keys, so a rollback only loses the challenges.
* **Quick actions** on every log row and the Identity page; a warning for carrier-grade NAT and known mobile-network addresses.
* **IP lists:** `# expires=2026-11-30` after an entry; the compile ignores and removes expired entries, and the worker recompiles within about a minute (nightly is the safety net). Lines with a malformed `expires=` are refused (they show as invalid lines).
* `ctl.py challenge` / `captcha`; log rows decided by such an override carry `ovr` = `challenge` / `captcha` and are skipped by replay.
* Nothing to do on upgrade.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`; entries with `# expires=` are then plain comments (the entry never expires), so remove those lines first if that matters.

## Readable reason codes, GeoIP page fixes (2026.11.31)

* **Reason codes in words.** The log rows are unchanged (short codes stay: `SH_RULE:<id>`, `IPL_BLOCK:<id>`, `UA_SCRIPT`, ...). The panel now shows the full name, the code, a tooltip
  and a "monitor only" marker for `SH_` codes on Logs, Identity and the dashboard; the Logs Reason, Action, Token, Crawler, Monitor and Holdout pick lists show names. The CSV export gains a
  last column `rs_names`; the existing columns are unchanged. [14-REASON-CODES.md](14-REASON-CODES.md) is generated from `panel/reasons.php`.
* **GeoIP.** New setting `geo.upload_max_mb` (default 32): the page refuses a larger file in the browser instead of reaching the web server's own 413 page. After an upload the page says "press Compile now"
  and warns (also on the dashboard) while a source file is not compiled. The source table no longer squeezes the File column; tooltips are never clipped by a scrolling table; the filter operator and
  value box share one height with the pick button inside the box. `app.css` is rebuilt. Nothing to do on upgrade.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`; an older panel ignores `geo.upload_max_mb` in `config.local.json` (the overlay is validated per key, an unknown key is dropped on the next save).

## File modes of job output, permission scan, classifier labels (2026.11.30)

* **Modes.** On a host whose cron runs with umask 002 the analyzer's files (`analyzer/model.joblib`, `.jobstatus-*.json`, `.jobstate-*`, `.lastrun-*`, `.write.lock.holder`) were group-writable. All wrappers now use
  `umask 022`, Python creates files 0644 explicitly, and every job corrects the files it owns on its next run. Nothing to do; the File permissions check goes quiet after the next nightly / worker run.
* **File permissions scan.** It scans the same set every time (everything except `.venv`, `.git`, `logs/`; dotfiles and analyzer data files included), no longer skips a directory named `venv`, and an unreadable
  directory or a truncated scan is reported as an incomplete scan instead of "No permission problems found".
* **Nightly "did nothing useful".** A classifier that only waits for labels is now an informational note, with the progress (`0 / 50 positives`, per source) on the Models page and the dashboard details.
  How to produce labels: [08-ANALYZER-PHASES.md, Classifier labels](08-ANALYZER-PHASES.md#classifier-labels-how-each-source-is-set-up). Job status files gain a `notes` array.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`; older code ignores the `notes` field and the `clf_labels` entry of the snapshot.

## Job lock waits: nightly never ran (2026.11.29)

**Symptom.** `nightly` (and `train` / `train-clf`) never ran: at 04:17 cron starts `nightly` and `worker` in the same second, both used `analyzer/.write.lock`, the worker won and `nightly`
(which used `flock -n`) was skipped ("another nightly run holds the lock"). With the worker on `* * * * *` that happened almost every night. The dashboard said "never ran (check the crontab)".

**Fix.** `nightly`, `train` and `train-clf` wait for the lock (`flock -w`, `GV_LOCK_WAIT` seconds, default 900); the worker takes the lock itself only while it runs a job that writes models or
verdicts (an empty queue or a read-only job takes none) and puts the job back on the queue if the lock stays busy for 45 s. A run that still cannot get the lock is recorded as *skipped (lock busy
after N s)* and shown as **skipped by lock**, with the holder named. **What to do:** update; if you added a `sleep N;` in front of your entries as a workaround you may remove it (the check accepts both).
To keep the old behaviour for one mode put `GV_LOCK_WAIT=0` in front of it. Also fixed: the dashboard *Cron setup* card no longer shows an empty code box, *File permissions* no longer says
"20,780 days ago", and the IP feeds table showed the same wrong age for its last run.

**Also in this release: running a job by hand.** `bash scripts/analyzer-cron.sh nightly` from an SSH shell used to fall back to the bare `python3` (no packages) and record a failed preflight. The Python is now
`GV_PYTHON` from the environment, else `GV_PYTHON` read from your crontab, else `<install-dir>/.venv/bin/python`, else `python3`; the choice is recorded as `"python": "... (source: ...)"` in the status file. A non-CLI `php` falls back to `/usr/local/bin/php`.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`. The status files gain `lock_holder` and a longer `python` text that older code ignores.

## IP range feeds (2026.11.28)

**New.** IP lists -> **Feeds**: provider IPv4 ranges (Google common crawlers, UptimeRobot, ArvanCloud, Cloudflare presets or your own URL) kept up to date into a managed allow list
or into the trusted CDN ranges. New cron mode `analyzer-cron.sh feeds` (recommended only when an enabled feed has a daily / weekly schedule; add
`27 3 * * * bash <install-dir>/scripts/analyzer-cron.sh feeds >/dev/null 2>&1`). New overlay key `cdn_ranges_feed`, new setting `analyzer.interval_feeds`, new files
`lists/feeds.json`, `lists/feed-<id>.txt`, `panel/feeds.php`, `scripts/feeds-sync.php`, `scripts/feeds-cron.sh`.

**Nothing to do on upgrade**: with no feed configured nothing changes. **Read the CDN warning before adding a CDN feed**: ArvanCloud and Cloudflare ranges belong in *Trusted CDN
ranges*, never in an allow list, and only if the site is behind that CDN.

**Rollback.** Update page *Roll back* or `php updates/rollback.php`. The older code ignores `lists/feeds.json` and `cdn_ranges_feed` (an unknown overlay key is dropped when the old panel next
saves settings, so CDN ranges a feed wrote stop being trusted: re-add them to `cdn_ranges` by hand if the site is behind that CDN). The managed `feed-<id>` lists stay as ordinary allow lists:
delete them if you no longer want them.

## Panel round 3: messages in context, IP list colours, pick lists, Logs filters, lockout resistance, cron PHP (2026.11.26)

**Nothing to do for a normal upgrade** (no configuration change; the Update page is enough). What is new:

* **Results appear where the button is.** Saving settings, *Check again*, saving a rule or a list, an override and the kill switch show their message in the same
  section and bring it into view. The kill switch now says what it did. Old links keep working.
* **IP lists:** *Allow* is blue, *Block* is red everywhere (buttons, badges, Logs reasons, dashboard, tester).
* **Pick lists** replace the browser datalist on every choice filter (checkboxes, free text still allowed, no-JavaScript fallback is the plain text box).
* **Logs:** new filters *Method* and *IP list at request time* / *IP list name* (from the `IPL_ALLOW` / `IPL_BLOCK` reasons).
* **Jobs page:** *The web server's PHP* card; a dashboard warning when `opcache.validate_timestamps = 0`.
* **A person who knows the password can no longer be locked out of their own browser** by someone hammering their username (known-device cookie `gp_kd`,
  90 days; exempt from the per-username and the panel-wide limit, the per-IP limit still applies). The Users page lists the current lockouts and the dashboard warns while the panel-wide limit is reached. *Clear a login lockout*: Users page (admin) or `php panel/setpass.php --unlock-user|--unlock-ip|--unlock-all`.
* **Cron and the PHP binary (fixes "verify: Redis unavailable" on cPanel):** the analyzer runs `php -q`, strips CGI headers, picks the binary from `php_bin`, then
  `GV_PHP`, then `php`, and warns when it is not the command-line build. **Add `PATH=/usr/local/bin:/usr/bin:/bin` as the first line of your crontab** (the
  dashboard Cron setup card and `cron-check.sh` print it) or set `GV_PHP=/usr/local/bin/php`. The wording distinguishes "Redis settings not confirmed (the PHP
  bridge failed)" from "Redis unavailable".

**Rollback.** Use the Update page (*Roll back*) or `php updates/rollback.php`. Nothing in this release writes a new data format; a `gp_kd` cookie is ignored by the
older code, `login_unlock` audit lines are shown as an unknown event by it.

## Hotfix: the update health check was blocked by `panel/.htaccess` (stuck "Waiting for the check")

**Symptom.** After a ZIP update on LiteSpeed / Apache the browser lands on the web server's own 403 page for
`/<panel>/recover.php?a=verify&ts=...&k=...`, the update stays **Waiting for the check**, and the guard stays switched off (`guard.off` exists).

**Cause.** `panel/.htaccess` has two independent mechanisms. The `FilesMatch` block allowed `recover.php`, but the second one, the `RewriteRule`
allow-list (`^(|index\.php|assets/...)$ - [L]` followed by `RewriteRule ^ - [F,L]`), did not, so mod_rewrite answered 403. The files were updated correctly;
only the web path of the check was blocked.

**Fixed in this release.**

* `panel/.htaccess` lists `recover.php` in the RewriteRule allow-list too; every other `.htaccess` of the repository is deny-all (checked, no other mismatch), and a
  self-test fails when the two lists differ.
* The check no longer depends on one web path: **Run the check now** on the Update page is a POST to the panel itself that runs the same verify code inside the
  authenticated request (no `recover.php` needed); `php <install-dir>/updates/verify.php <stamp>` works from the shell.
* An update that waits for its check for **more than 2 minutes** raises a **critical** alert on the Update page and the dashboard: it says the guard is OFF (when
  `guard.off` exists) and shows the exact shell command.
* `scripts/exposure-check.sh` now requires `recover.php` **without a token** to answer the application's own bare 404 (text/plain, empty body): a server 403 fails the
  check (it used to pass any non-200). New `scripts/update-web-e2e.sh` runs the whole update flow (upload, apply, check through `recover.php`, token, in-panel check,
  automatic rollback of a broken update, shell check and rollback) against **real Apache and OpenLiteSpeed** in the CI `webservers` job, in every layout (docroot, symlink,
  alias). `update-e2e.sh` (PHP's built-in server) cannot see `.htaccess`, which is why CI missed this.

**An install that is stuck right now** (an update applied, the page says *Waiting for the check*, `guard.off` exists, or the browser showed a 403 for `recover.php`):

1. Fix the rewrite rule on the server, as the user that owns the install (this is the only line that changes):

   ```bash
   sed -i 's#RewriteRule ^(|index\\.php|assets#RewriteRule ^(|index\\.php|recover\\.php|assets#' <install-dir>/panel/.htaccess
   grep -n 'recover' <install-dir>/panel/.htaccess      # both the FilesMatch line and the RewriteRule line must name recover
   ```

   OpenLiteSpeed reads `.htaccess` at start: restart it (`/usr/local/lsws/bin/lswsctrl restart`). LiteSpeed Enterprise and Apache read it on the next request.
2. Finish the check, any one of these: open **Update** and press **Run the check now** (this release; older versions show the same button as a link to
   `recover.php`, which works after step 1), or on the shell `php <install-dir>/updates/verify.php <stamp>` (the stamp is on the Update page, or the newest directory
   name in `<install-dir>/updates/`). The script was written before the update and exists on every stuck install.
3. A good check removes `guard.off` (only if the updater created it) and the update turns green. Verify: `bash scripts/exposure-check.sh <url> <panel-path>` must
   show `recover.php ... 404 ok (the application's own bare 404)`. If the check fails it rolls the update back by itself.
4. If you cannot do any of this: `php <install-dir>/updates/rollback.php` restores the previous version, and `rm <install-dir>/guard.off` switches the guard on
   again (only if it exists and you do not want it off).

**Rollback.** Restore the previous files (the fix is one rewrite rule, the Update page button and a shell-visible alert).

## Users and roles (panel)

**New**

* **Several panel users with three roles**: Administrator, Monitoring operator (every report except secrets and user management; changes nothing) and Demo (aggregate numbers only,
  from a separate server-side view model). New pages **Users** (administrators) and **My account** (everybody); the top bar shows the user and role. The updater is administrator only.
* **One deny-by-default permission map** (`panel/acl.php`) checked in the router for GET and POST before any handler; a denial is HTTP 403 and an `acl_denied` audit line.
* **User store** `panel/users.json` (git-ignored, protected from updates, mode 0600, atomic writes under a lock). Fails closed when damaged.
* Per-username login limit (10 per 15 minutes) next to the per-address and global limits; a disabled user gets the generic failure.
* `panel/setpass.php` is now also the recovery tool: create or reset an administrator and re-enable it, move a damaged store aside, optionally log out every session.
* New files: `panel/users.php`, `panel/acl.php`, `panel/demo.php`, `panel/views/{users,account,demo,forbidden}.php`. Changed: `panel/auth.php`, `panel/index.php`, `panel/setpass.php`,
  `panel/views/layout.php`, `panel/.htaccess` is unchanged. `scripts/exposure-check.sh` also checks `/panel/users.json`; `scripts/secret-values.php` redacts every account's password hash in job logs.

**Migration (automatic).** On the first request after the upgrade `users.json` is created from `panel/panel.config.php`: that single user becomes an enabled administrator with the same
password hash (the name is lowercased; it may be shorter, longer or use other characters than the rule for new names and still signs in). **Nobody has to change a password.** Open
sessions stay valid (session version 0 signs exactly as before). `panel.config.php` keeps the install settings (`ip_allowlist`, `trusted_proxies`, session secret). If the panel
directory is not writable the migrated administrator still works from memory and the Users page says users cannot be changed until `panel/` is writable (or use `setpass.php`).

**Upgrade**

1. Update from the panel (or copy the files). `users.json` appears on the first request. Make sure it is not web-reachable: `bash scripts/exposure-check.sh <url> <panel>`; on nginx add
   `location = /gv-admin/users.json { return 404; }`.
2. Create the other accounts under **Users**. Give colleagues who only watch the **Monitoring operator** role.
3. If nobody can sign in: `php panel/setpass.php` (README, "Recover admin access").

**Rollback.** Restore the previous files. The previous code reads `panel/panel.config.php` only, so the first account signs in with the password **it had before the upgrade** (run
`php panel/setpass.php` with the same username afterwards if you changed it under *My account*); the other accounts do not exist for the old code. `users.json` can stay; a later
upgrade picks it up again.

## File modes, crontab through bash, permission health check

**Why.** On a live server the files had mode 666 and the cron scripts had no execute bit, so every crontab line that called a script directly
failed silently for days, while the crontab check reported the entries as present. A GitHub ZIP carries no reliable Unix modes (and
`ZipArchive` does not apply them), so an update would have recreated the problem.

**Changed**

* **Updater modes:** every file the updater writes gets an explicit mode: directories it creates 0755, files 0644, `scripts/*.sh` 0755, never group- or
  world-writable. Files the ZIP delivers but that did not change are corrected too, and code directories (`guard`, `panel`, `analyzer`, `scripts`,
  `docs`) lose group / world write; data directories (`logs`, `lists`, `geo`, `updates`) keep the mode you gave them. Protected files (`guard/config.php`,
  `panel/panel.config.php`, `guard/config.local.json`, `panel/users.json`) are never touched. A rollback restores the old bytes without group / world write
  and keeps scripts executable. The Update result page shows how many modes were corrected and the permission findings.
* **Crontab through bash.** The recommended lines are now `*/10 * * * * bash <install-dir>/scripts/analyzer-cron.sh verify >/dev/null 2>&1`
  (README, docs/03, the dashboard card, `cron-check.sh`), so they never depend on the execute bit. **Existing direct lines keep working** as long as the
  scripts are executable; change them when convenient. `analyzer-cron.sh` also runs `cron-check.sh` through bash.
* **`cron-check.sh`** accepts both forms. A direct entry whose script exists but is not executable is an ERROR for every job (required or not): "not executable —
  cron will fail silently", with `chmod 755 <script>` or the bash form; exit code 1; state `not_executable` in `--json` and a critical dashboard alert.
* **Permission health check** (new `panel/perms.php`): dashboard alerts and a card on the **Jobs** page for files or directories writable by group or others
  (`.venv`, `.git`, `logs` skipped), cron scripts without the execute bit, and secret files readable by everybody (world-readable; group-readable is not
  flagged because `0640` is normal when the web server runs under another group), each with the exact commands. The scan is cached in `analyzer/.perm-check.json`
  for one hour and recomputed after an update or with **Scan again**. Group-writable files are sometimes intended (PHP under another account): ignore that finding,
  never a readable secret.

**Upgrade**

1. Update from the panel (or copy the files). If the install was copied with 666 modes, the first update from the panel repairs the scripts and files it delivers; or run
   the commands the Jobs page shows now: `chmod 755 <install-dir>/scripts/*.sh`, `chmod 600 <install-dir>/guard/config.php <install-dir>/panel/panel.config.php`.
2. Edit the crontab (`crontab -e`): put `bash ` before each script path. Check with `bash scripts/cron-check.sh`.
3. Nothing to migrate. `analyzer/.perm-check.json` is a cache (gitignored, protected from updates).

**Rollback.** Restore the previous files. Crontab lines with `bash` keep working with the old code.

## In-panel updater (ZIP), VERSION and CHANGELOG

**New**

* **Update page** (admin): upload the GitHub ZIP, review the plan, apply with your password, roll back with one click. Files:
  `panel/update.php`, `panel/views/update.php`, `panel/update-protected.txt`, `panel/update-rollback.tpl`, `panel/update-verify.tpl`,
  `panel/recover.php`, `updates/` (workspace, web-denied). Full description in [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#update-from-a-zip).
* **`VERSION`** (repository root, date style, e.g. `2026.11.22`) and **`CHANGELOG.md`**. The panel footer and the Update page show the version.
  CI fails a pull request that changes code without bumping `VERSION` and adding the changelog entry (`scripts/version-check.sh`).
* Worker job **`pip_sync`**: `pip install -r analyzer/requirements.txt` with the worker's interpreter, after an update that changed it.
* `guard/guard.php`: the constant `GV_DRY_RUN` (never defined by the guard itself) makes `gv_run()` skip the log row and the outcome capture;
  only the updater's health check uses it.
* Panel: `gp_reauth()` (password asked again before an update; a wrong one counts as a failed login), dashboard alerts `update_unverified`,
  `update_rollback_failed`, `update_pip_failed`, new audit events `update_upload`, `update_refused`, `update_apply`, `update_verified`,
  `update_failed`, `update_rollback`, `reauth_failed`.
* `panel/.htaccess` also serves `recover.php`; `scripts/exposure-check.sh` checks `updates/*`, `VERSION`, `CHANGELOG.md` and `panel/recover.php`.

**Upgrade**

1. Copy this release over the install **by hand once** (the Update page is part of it). Keep `guard/config.php`, `guard/config.local.json`,
   `guard/rules.json`, `lists/`, `geo/`, `panel/panel.config.php` as always. Make sure PHP can write the project (see
   [13-PANEL-WEB-ACCESS.md](13-PANEL-WEB-ACCESS.md), the permissions table).
2. Web server: `updates/` must not be reachable. Apache / LiteSpeed / OpenLiteSpeed read the shipped `updates/.htaccess`; **nginx** needs
   `location ^~ /updates/ { return 404; }` (README §2.6). `panel/recover.php` must stay reachable inside the panel directory.
3. `bash scripts/exposure-check.sh <url> <panel>`; reload PHP (OPcache).
4. From now on update from the panel. The first update has no file list from the previous one, so files removed upstream stay in place (once).

**Rollback of this release.** Restore the previous files (the updater is new code: no data format changes, nothing to migrate). `updates/`
can be deleted; `VERSION` and `CHANGELOG.md` are harmless to keep.

## Login page error message

* The "Wrong username or password." message was drawn by the shared layout, outside the centred login card. It is now inside the card, between the brand
  block and the form, as an alert. The username is kept after a failed login, the password field takes focus, and a rate-limited visitor sees how many
  minutes to wait (`login_locked` now contains `%d`). The IP-blocked page and the bare 404 are plain pages with no flash, so they needed no change.
* `panel/assets/app.css` is rebuilt (one new rule, `.gp-login-msg`). No data, config or Redis change. Roll back by deploying the previous files.

## Image CAPTCHA and headless-browser signals

**New**

* **A self-hosted image CAPTCHA** (PHP GD, no external service) with five difficulty levels, used by a new rule action **Image CAPTCHA**, by an optional
  escalation of headless-looking browsers, and optionally instead of the hourly / daily device 429. See
  [02-ARCHITECTURE.md](02-ARCHITECTURE.md#image-captcha-and-the-headless-signals). New files: `guard/captcha.php`, `guard/captcha-font.ttf` (+ its licence).
  GD is the only extension this project allows and it is **optional**: without it every captcha action is the proof-of-work challenge, and the dashboard
  warns while a CAPTCHA is configured.
* **Never shown to** an enforced allow-list address, an operator allow override, a verified crawler, an exempt path or a non-HTML request; a block-listed
  address gets 403 (decided long before). A captcha rule skips a verified crawler even with `skip_verified_bots` off.
* **Token levels.** A solved CAPTCHA issues a **level c** token (`device.issued.c.signature`); every token issued before this release is **level p** and stays
  valid (a captcha rule still asks for a CAPTCHA, the normal challenge accepts both). `gv_tok_check()` is unchanged for callers.
* **Settings -> CAPTCHA**: level 1-5 and every individual value (length, alphabet, distortion, noise, overlap, time limit), attempts per image, the
  per-IP CAPTCHA budget (default 10 pages per 15 minutes, checked in the existing single pipeline: a client over it gets a 429 with **no Redis work**), the
  proof-of-work switch (default on), the escalation score, CAPTCHA instead of the device 429 (default off), the **weight of every headless signal**, a **live
  preview image**, and the GD status; the CAPTCHA page texts are in the Strings tab (`strings.cap_*`, Persian defaults in the shipped `config.php`).
* Visitors: Persian / Arabic-Indic digits are normalised, answers are case-insensitive, look-alike characters are never used, a numeric keyboard opens for
  digit answers, "New image" is a reload (counted against the per-IP budget).
* **Headless signals** (`X-GV-S`): the challenge script sends yes / no answers and one number (webdriver, HeadlessChrome UA, UA-data mismatch, no languages,
  no `window.chrome`, no plugins, software WebGL, 0x0 screen, notification permission mismatch, time to submit, input events on the CAPTCHA page); the server
  scores them with a pure function and logs `hs` / `hf` (short keys, no raw fingerprint). A browser the script cannot read is neutral.
* **Dashboard**: a CAPTCHA row (shown, solved, failed attempts, expired, solve rate, median solve time, each against the previous 24 h) and an alert when GD is
  missing while a captcha rule, escalation or the CAPTCHA device budget is enabled. The impact preview of a captcha rule shows how many matching requests would
  get a CAPTCHA.
* New log keys (only when they apply): `cap`, `ct`, `tl`, `hs`, `hf`; reasons `CAPT_BUDGET`, `CAPT_ESC`, `SH_CAPT_ESC`, `CAPT_DEGRADED`; Redis keys `cpi:<ip>`, `ca:<id>`, `cesc:<md5>`. The
  snapshot's KPIs gain `captcha_*`. The challenge page script now also sends the signals and treats a 202 as "reload".
* **Review changes (escalation and Redis down).** (1) **Escalation no longer depends on the client keeping a cookie.** An enforced escalation also sets the
  Redis flag `cesc:<md5(ip net|UA hash)>` (600 s), written in the handshake's own pipeline (no extra round trip); while it exists a navigation request from
  that ip + UA without a level-c token gets the CAPTCHA, cookie or not, and a proof-of-work handshake from it is answered 202 (reload into the CAPTCHA) instead of a
  level-p token. The cookie stays as the second signal (it works with Redis down). A level-c token deletes the key. Monitor mode is unchanged (`SH_CAPT_ESC` only).
  (2) **Answer guessing while Redis is down.** A CAPTCHA served while Redis is not alive is issued with `pow_bits = max(configured, 20)` (reason `CAPT_DEGRADED`).
  **Extension to the brief, please review:** the proof of work is bound to the nonce only, so one solved counter would serve every guess; therefore a CAPTCHA nonce
  with 20 or more bits has a proof **bound to the typed answer** (`nonce:answer:counter`), solved by the page on submit, so every guess really costs CPU.
  Below 20 bits nothing changes (background solving). `scripts/pow-solve.php` takes the answer as an optional second argument. The remaining window and the native-solver
  residual are in [06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md). The bits stay at 20 (22 costs real mobile users seconds per submit and does not stop a multi-core attacker); instead a CAPTCHA served while Redis is down also gets an **answer of at least 6 characters** (same charset, time limit as configured), so enumerating it costs ~1000 s of native CPU for digits (3x10^5 s+ for letters + digits) against a 60-180 s limit.
* CI installs GD; `scripts/captcha-solve.php` (test tooling), `rules-e2e.sh` sections M / K2, `browser-test.js` scenarios, `bench-gv-run.php --cap-gen`.

**Compatibility.** Nothing changes until a captcha rule is enabled, `captcha.escalate_score` is above 0 or `captcha.device_budget` is on (all off by default).
Existing tokens, rules, lists and logs are untouched. Rolling back: a level c cookie is invalid for the old code (the visitor gets the challenge once).

**Upgrade steps (existing install `<install-dir>`, monitor mode)**

1. Deploy. Check GD: `php -m | grep -i gd` in the **web server's** PHP (the panel's Settings -> CAPTCHA says so too). Install it if you want the image (otherwise nothing breaks).
   Run `scripts/exposure-check.sh` (it now probes the font and `guard/captcha.php`).
2. Open Settings -> CAPTCHA, look at the preview at levels 1, 2 and 3, keep **level 2**.
3. Create a rule with the action **Image CAPTCHA** in `monitor` mode (for example on `HeadlessChrome`, `python-requests` or the `<empty>` UA), read the **impact
   preview** and the `SH_RULE:` rows. Switch it to `enforce` only after that, and watch the dashboard CAPTCHA row for a day (solve rate, median time, failed).
4. (Escalation) Redis keeps the escalation flag for 10 minutes; nothing to migrate. After deploying, `redis-cli --scan --pattern 'gv:cesc:*'` lists escalated clients.
   Optional: read `hs` / `hf` on the log rows of real visitors for a few days, then set `captcha.escalate_score` to 60 (it only acts while `enforce.challenge` is on;
   in monitor mode it logs `SH_CAPT_ESC`). Leave `captcha.device_budget` off until the device budgets look right.

**Rollback.** Disable or delete the rule; set `captcha.escalate_score` to 0; or switch the kill switch (`guard.off`). Removing GD makes every captcha action the
proof-of-work challenge.

**Cost** (`bash scripts/bench-gv-run.sh`; PHP 8.3 with OPcache, `gv_run` on a request that does NOT get a CAPTCHA, Redis `noeviction`, a fresh request each time,
median of 15 runs of 6000 requests in rotating order, same machine):

| | p50 | p99 |
|---|---|---|
| master | 251 us | 548 us |
| this branch, no captcha rule, escalation off (the default) | 241 us | 515 us |
| this branch, escalation ENFORCED (`escalate_score` 60 + `enforce.challenge`): the request also reads `cesc` and the CAPTCHA budget | 256 us | 495 us |
| this branch, a captcha rule that MATCHES the client, which holds a CAPTCHA-level token (so it is not asked) | 250 us | 584 us |

(Re-run for the review changes on a slower machine than the first run, hence the higher absolute numbers; the master row is the baseline of THIS run. Median of 15 rounds
of 6000 requests, four variants in rotating order, Redis on a local socket with `noeviction`.)

Budget: a request that does not get a CAPTCHA stays within +20 us p50 of master: met (+5 us in the worst case above, escalation enforced; the default configuration is within noise of master). Escalation adds two `GET`s to the existing pipeline only for token-less or level-p navigation requests while it is enabled, never a round trip. A
request that no captcha rule matches pays one extra array test; one that may need a CAPTCHA pays one more GET in the existing pipeline and one `is_file` for the font.
(The first version of this release built the 25 captcha defaults with function calls on every request and cost +12 us p50 on every request; they are a literal now.)

CAPTCHA page generation (`php scripts/bench-gv-run.php --cap-gen`, in-process: the answer, the PNG and the whole HTML page, 400 pages per level, GD 2.3 + FreeType,
median of 3 runs):

| level | p50 (image) | p99 (image) | p50 (whole page) | p99 (whole page) | page size |
|---|---|---|---|---|---|
| 1 (4 digits, light) | 1.4 ms | 2.1 ms | 1.4 ms | 2.2 ms | 16 KB |
| 2 (5 digits, light) | 1.6 ms | 2.4 ms | 1.7 ms | 2.4 ms | 16 KB |
| 3 (5 digits, medium) | 1.8 ms | 2.1 ms | 1.9 ms | 2.1 ms | 19 KB |
| 4 (6 letters+digits, heavy) | 2.2 ms | 3.7 ms | 2.2 ms | 3.7 ms | 22 KB |
| 5 (7 letters+digits, heaviest) | 2.4 ms | 3.3 ms | 2.5 ms | 3.4 ms | 23 KB |

Only a client that is actually shown a CAPTCHA pays this (and the per-IP budget limits how often).

**Known and not changed:** see [06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md#image-captcha-and-headless-signals).

## IP allow / block lists (files)

**New**

* New panel page **IP lists**: named **allow** and **block** lists of IPv4 / IPv6 addresses and CIDRs, each with a mode (`enforce` /
  `monitor`), an enabled flag and a note; paste text or upload a file. They complement the single-address overrides (Redis), which stay
  as they are. See [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#what-the-panel-does) and
  [02-ARCHITECTURE.md](02-ARCHITECTURE.md#ip-allow--block-lists).
* New `guard/iplist.php`, the `lists/` directory (web-protected, probed by `scripts/exposure-check.sh`), `panel/iplists.php`,
  `analyzer/iplist.py` and the worker job `iplist_compile`. The compiled files (`lists/allow.bin`, `lists/block.bin`) use the range
  format of the GeoIP files (kind 3) and the same binary-search lookup; the search got a faster tail (the last 128 records in one read)
  and unbuffered reads, which also speeds up the GeoIP lookup. **No Redis command, no DNS, no file write in the request path**; the lists
  are opened only while an enabled list of that type has entries.
* **Precedence:** kill switch and exempt paths (unchanged) -> **allow list** (like an operator allow override: skips rules, scoring,
  counters, challenge; decided before any Redis connection) -> **block list** (403, before the known-bot pass, no holdout, not gated by
  `enforce.block`; the list's own mode decides) -> everything else as before. An address in both lists is allowed, and the panel warns.
* New log reasons `IPL_ALLOW:<id>` / `IPL_BLOCK:<id>` (`SH_IPL_*` in monitor); the snapshot gains `iplists` (hits per list, 24 h / 7 d / last).
  A list hit that returns early writes the usual single log row (`allow_override` / `403`).
* Saving checks every line: invalid lines are reported by line number and nothing is saved until the operator accepts the valid ones;
  entries over the safety caps (see the review changes below) are refused unless "I know what I'm doing" is ticked, and the compile applies the same caps.
* New dashboard alerts: a compiled list file missing or corrupt while its list is enabled (critical), a failed compile or compile job
  (critical), lists changed and not compiled for more than 10 minutes (warning). The dashboard's protection card counts enabled lists.
* The IP lists page has tabs (Lists / Editor / Entries / Lookup tester / Compile), a tooltip on every field and include / exclude
  filters on its tables. New env knobs for tests: `GV_LISTS_DIR`, `GV_AUDIT`.

**Compatibility.** Nothing changes until a list exists: with no `lists/*.bin` the guard makes two failed `open()` calls per request
(about 1-4 us) and goes on. Existing overrides, rules, GeoIP and the logs are untouched. `scripts/geo-fixture.php` (test tooling) now
packs kind 3 with 2-byte values.

**Upgrade steps (existing install `<install-dir>`, monitor mode)**

1. Deploy the files. Make sure `lists/` is writable by the web user (the panel creates it if the project directory allows) and keep
   `lists/.htaccess`; run `bash scripts/exposure-check.sh` (it probes `lists/` too). No new Python package, no new cron entry: small
   lists compile inside the panel request; for a list of more than 512 KiB the existing `worker` cron runs `iplist_compile`.
2. Create the first list as **block**, mode **monitor**, from a short list you trust (for example the addresses of a scraper you already
   saw in the logs). Read the `SH_IPL_BLOCK:<id>` rows in Logs (reason filter), try addresses in the **Lookup tester**, and read the
   page warnings (conflicts with allow lists, verified crawlers, wide entries).
3. Only then switch the list to **enforce** (one click on the Lists tab). Keep allow lists short and specific: they skip everything.
4. Watch the dashboard for the list alerts for a day.

**Rollback.** Disable or delete the list (the guard stops using it as soon as the compile finishes, a second or two); **Roll back** on the
Compile tab restores `*.bin.prev`; or delete `lists/block.bin` / `lists/allow.bin` (the lists are then simply not applied, and the
dashboard says so). The kill switch (`guard.off`) bypasses all lists.

**Cost** (`bash scripts/bench-gv-run.sh`; PHP 8.3 with OPcache, `gv_run` on an allowed request that no list matches, Redis `noeviction`,
a fresh request each time so the files are re-opened on every request, median of 15 runs of 6000 requests in rotating order, same machine):

| | p50 | p99 |
|---|---|---|
| master (no `iplist.php`) | 265 us | 489 us |
| this branch, no list (two failed `open()` calls) | 277 us | 508 us |
| this branch, a **block** file of 100 000 IPv4 + 10 000 IPv6 ranges | 269 us | 594 us |
| this branch, an **allow and a block** file of 100 000 + 10 000 ranges each (worst case, both searched) | 310 us | 567 us |

The list lookup alone (`php scripts/bench-gv-run.php --list-lookup [--list-types=block]`, random IPv4 / IPv6 addresses, a fresh request each
time: reset, open, header check, search; median of 9 runs of 10 000 lookups):

| | lookup p50 | lookup p99 | files already open p50 / p99 |
|---|---|---|---|
| no list file at all | 6 us | 18 us | - |
| a block file, 100 000 + 10 000 ranges | **15 us** | 39 us | 8 / 27 us |
| an allow and a block file, 100 000 + 10 000 each | **21 us** | 61 us | 17 / 47 us |

Budget: at most 50 us p50 for the lookup with 100k IPv4 + 10k IPv6 entries: met (15 us for one file, 21 us with two). The whole-`gv_run` rows
sit within the run-to-run noise of this shared machine (+/- 15 us p50, much more at p99); the lookup rows are the reliable ones. The
benchmark process used to keep the generated test table (tens of MB) alive next to the timed loop, which inflated every number
by 30-100 us; it is freed now (this also applies to the GeoIP rows of the previous release). A request that a list **hits** costs less than
one it does not: it returns at step 3a, before any Redis connection (0 Redis commands, checked in `rules-e2e.sh`).

**Review changes (same release)**

* **The compile enforces the safety caps, not only the form.** `analyzer/iplist.py` (the worker, and files copied over SFTP) and the panel's compile share
  one rule set (`gp_ipl_refusal()` / `refusal()`, kept in byte-parity by a test): `0.0.0.0/0` and `::/0` are **always** dropped, even with "force"; allow entries
  wider than /16 (IPv4) or /32 (IPv6) are dropped; block entries wider than /8 or /32 are dropped; block entries covering private, loopback, link-local space
  or the server's own addresses are dropped. `force` (panel only, audit-logged) keeps all but `0/0`. Dropped entries and bad lines are counted per list and reason
  in `lists/lists-status.json` (shape changed: `wide` became `dropped` / `dropped_n` / `dropped_huge` / `dropped_samples`, plus `invalid_samples`), shown on the
  Compile and Entries tabs, with a dashboard warning, and a **critical** alert when an allow list lost an entry wider than /8. `lists/lists.json` gains `own` (the server's
  own addresses, written by the panel). **Check after upgrading:** an existing *allow* list with an entry wider than /16 (or a block list with private ranges) now loses it at the next compile
  unless it is saved with the force box ticked; the Compile tab lists what was dropped.
* **The enforced block list is decided before the challenge handshake** (step 1b of `gv_run`), so a block-listed address cannot drive handshake `POST`s (nonce claim,
  counters, a Redis round trip): 403, zero Redis commands. Exempt paths and an enforced allow list still win; a monitor block list leaves the handshake unchanged.
  The allow list stays after the handshake step.
* **Deny override under an enforced allow list:** the Overrides and Identity pages (and the flash after creating the deny) now warn that the deny has no effect, with a link to the list.

**Known and not changed:** see [06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md#ip-lists).

## Dashboard redesign and background job health

**New**

* The dashboard is reordered: critical alerts, protection state, last-24 h KPIs against the previous 24 h, top lists linking to the
  Logs filters, then collapsible details. See [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#dashboard-job-health-and-alerts). It also surfaces the
  alerts of earlier releases: rules file invalid, rules cache stale, GeoIP database missing / corrupt while a geo rule is enabled,
  GeoIP database older than 45 days.
* **Every** cron mode and `guard-logrotate.sh` now record `analyzer/.jobstatus-<mode>.json`, `logs/jobs.log` and (on failure)
  `logs/jobs-errors.log` (see [03-SETUP.md](03-SETUP.md#every-background-job-how-often-and-what-breaks-without-it)). A Python that cannot import the packages is a recorded
  failure (exit 3) instead of a silent success. A run skipped by the lock is counted. Jobs that did nothing useful (no input, Redis
  down, no model, nothing trained) are `warning`s. Training runs record their result; log rotation records its fields and reasons.
* New `scripts/cron-check.sh` (crontab report; `--json`), `scripts/jobstatus-selftest.sh`, `scripts/lib-jobstatus.sh`, `scripts/secret-values.php`.
* The Jobs page shows job health, the crontab check, the queue, error details and "mark as seen". Expected intervals are Settings -> Analyzer
  (`analyzer.interval_*`).
* The snapshot gains `kpi`, `top` and `tz`; its "last 24 h" is now a rolling window of timestamps (it used to be today's file).
* `guard-logrotate.sh` also rotates the job logs and deletes the oldest archives when free disk space is below `log_min_free_mb`.
* The worker records exit code, duration, warnings and the result in the status of each panel job.

**Review changes (same release)**

* **The free-disk floor is report-only by default.** The first version of this release deleted archives when the disk was low; the disk is shared with the
  whole server, so that is now opt-in: new settings `log_floor_delete` (default **off**) and `log_floor_keep_days` (default 7, minimum 1) under Settings -> Log storage.
  With it off, a low disk is only reported (logrotate status *warning*, `jobs.log`, dashboard alert). With it on, only archives older than the keep days are eligible, the
  oldest first, at most **10 files per run** (the limit being hit is recorded). The size cap and retention are unchanged. `df` and the guard's `disk_free_space()` see the
  filesystem, not the cPanel / CloudLinux user quota; where `quota` exists its usage is recorded in the logrotate status and shown on the dashboard
  ([06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md#background-jobs-dashboard-alerts-and-the-crontab-check)).
* **The crontab check is cached and cannot block.** The live result is cached in `analyzer/.cron-check-live.json` for 5 minutes; the Jobs page has **Check again** (CSRF,
  audit-logged, once per 30 s). The child's stderr goes to `/dev/null`, and a child that hangs is killed (SIGTERM, then SIGKILL after 1 s) so `proc_close` cannot wait for ever.
  New ignored file: `analyzer/.cron-check-live.json` (and `.cron-check-refresh`).

**Upgrade steps** (`<install-dir>`, monitor mode)

1. Deploy the files. No config change, no new extension, no new cron entry is required.
2. Run `bash scripts/cron-check.sh` over SSH and fix what it reports (add missing entries, add a `GV_PYTHON=` line if the packages live in a
   virtualenv). Until each job has run once with the new wrapper, the dashboard uses the old `.lastrun-*` heartbeat where there is one and
   says "never ran" otherwise; the **Cron setup** card shows the exact lines.
3. Open the dashboard. Fix what is critical first. Mark a known, understood failure as seen on the Jobs page.
4. If the analyzer and the panel show different time zones, set `date.timezone` (PHP) and `TZ` (crontab) to the same zone.
5. Optional: adjust the expected intervals in Settings -> Analyzer if your crontab differs from the documented one.

**Rollback**: redeploy the previous release. The new files (`.jobstatus-*`, `.jobstate-*`, `.cron-check.json`, `logs/jobs*.log`,
`panel/jobs-seen.json`) are ignored by git and harmless to leave; delete them if you like.

**Cost**: none on the request path. Each cron run adds a few small file writes and, at most every 10 minutes, one run of `cron-check.sh`.
The dashboard performs a few small live reads (status files, the log tails, one `LLEN`/`LINDEX`/`CONFIG GET` each); the crontab check
spawns one bash + python process (3 s limit).

## Panel layout: width, tabs, tooltips, include / exclude filters

**New** (panel only; the guard, the log format and Redis are untouched)

* Content width up to 1680 px, card grids (1 / 2 / 3 columns), tables scroll inside their card.
* Tabs on Settings (one per group), the Rules form (Conditions / Action / Advanced) and the GeoIP page; a rejected save
  opens the tab with the first error and badges every tab with errors; the tab is kept in the URL hash.
* A `?` tooltip with real help text (what it does, a safe value, the risk) on every setting, rule field, GeoIP field and filter.
* Every filtered list (Logs, Rules, Overrides, Identity, Audit, GeoIP sources) has include / exclude operators
  (`<key>_op=not`), multi-value choice fields, CIDR on addresses, removable chips, and keeps them across paging, CSV
  export and a new *Share link*. New Logs filters: User-Agent and the PR 1/2 fields country and ASN; Rules filters by
  country, ASN and UA; Audit filters by event and user.
* `panel/assets/app.css` is rebuilt (`npx tailwindcss@3 -c panel/assets/tailwind.config.js -i panel/assets/app.src.css -o panel/assets/app.css --minify`).
* New test: `scripts/panel-layout-test.sh` (browser, 1600 px / 390 px), also run by `panel-smoke.sh` and in CI.

**Empty values.** The panel distinguishes *unknown* from *known empty*. Country, ASN, outcome status and bot verdict are
**unknown** when empty (no lookup, not captured, no bot claim): a row without the value matches neither "is" nor "is not",
like an unknown country in a rule. Reasons, device id (a token-less client), operator override and a rule with no country /
ASN condition are **known empty**: plain include / exclude, so "reason is not UA_EMPTY", "device is not X" and
"override is not deny" include those rows. The value `(none)` selects empty rows on all of these fields (`is (none)`,
`is not (none)`, or mixed into a list). A saved "is not" link on country, ASN, status or bot verdict now lists fewer rows
than before; links on reasons, device and override behave as they always did.

**Compatibility.** Every existing link keeps working (a bare `act=403` is "is 403"). `gp_log_match()` still accepts the old
scalar filters. `gp_audit_read()` still accepts a search string.

**Upgrade steps** (`<install-dir>`, monitor mode): deploy the files. Nothing to configure, no cron change, no new
extension. Hard-reload the browser once so it loads the new `app.css`.

**Rollback**: redeploy the previous release; nothing was written to the data files.

**Cost**: none on the request path (panel only). Exclude filters on Logs scan more lines to find rows, bounded by the existing
scan caps.

## GeoIP: country and ASN conditions for access rules

**New**

* Rules gain a **Country** and an **ASN** condition (include / exclude), next to the User-Agent and path
  conditions. They work in `monitor` and `enforce` exactly like any rule and follow the same precedence
  ([02-ARCHITECTURE.md](02-ARCHITECTURE.md#geoip-country--asn-conditions)).
* `guard/geo.php` and the `geo/` directory (web-protected). Sources: MaxMind DB `.mmdb` (GeoLite2, DB-IP Lite,
  IPinfo Lite) and V2Ray/Xray `geoip.dat` (2-letter country tags only; other tags are listed as ignored). They are
  compiled **offline** by `analyzer/geo.py` into `geo/country.bin` / `geo/asn.bin`; the guard binary-searches those
  files with `fopen` / `fseek` / `fread`. No PHP extension, no `.mmdb` parsing in PHP, no Redis, no DNS.
* New panel page **GeoIP** (databases, upload, compile, rollback, lookup tester), a GeoIP group in Settings
  (`geo.log`), country / ASN filters and CSV columns in Logs, an optional client IP in the Rules test box, and an
  impact preview that works for country / ASN conditions. A database older than 45 days warns on the dashboard.
* New worker job type `geo_compile` (panel **Compile now**) and cron mode `scripts/analyzer-cron.sh geo`.
* New optional Python package `maxminddb` (in `analyzer/requirements.txt`; without it `.mmdb` files are reported
  as unreadable and a `geoip.dat` still compiles).
* Log rows gain `cc` / `asn` **only when a lookup ran** (a rule needed it, or `geo.log` is on). An unknown
  country is logged as `""`. A row without the key was not looked up. Existing readers ignore unknown keys.
* **An unknown country or ASN matches neither include nor exclude.** "Block everything except IR" never blocks
  a visitor that could not be placed.

**Compatibility.** `guard/rules.json` files and `guard/rules.cache.php` written by the previous release keep working
unchanged (a rule without `country` / `asn` has none). Nothing reads `geo/` unless a rule needs it or `geo.log` is on.

**Upgrade steps (existing install `<install-dir>`, monitor mode)**

1. Deploy the files. `pip install -r analyzer/requirements.txt` in the analyzer's virtualenv (adds `maxminddb`).
   Make sure `geo/` is writable by the web user if you want to upload from the panel; otherwise copy files with SFTP.
   Run `bash scripts/exposure-check.sh` (it now probes `geo/` too).
2. Put a database in `geo/` (panel **GeoIP** -> upload, or SFTP): a country `.mmdb` (and optionally an ASN
   `.mmdb`), or a `geoip.dat`. Press **Compile now** (needs the `worker` cron) or run
   `scripts/analyzer-cron.sh geo`. Check the active database, then try an address in the **Lookup tester**.
   Optional: `geo/known.json` with a few addresses that must resolve a given way before a new table is swapped in.
3. Add the monthly cron line from [03-SETUP.md](03-SETUP.md) (only if you use geo rules).
4. Optional: Settings -> GeoIP -> **log country**, so Logs can filter by country and the impact preview reads real
   data. Costs one small file search per request.
5. Create the first country rule in `monitor` mode, read its hits and the impact preview, then `challenge`, and only
   then `block`. Leave **Skip verified crawlers** ticked. Do not start with "not IR -> block".

**Rollback.** Disable or delete the rule; or roll the database back (**Roll back** on the GeoIP page restores
`*.bin.prev`); or delete `geo/country.bin` (country rules then simply never match). The kill switch bypasses all rules.

**Cost** (`scripts/bench-gv-run.sh`, PHP 8.3 with OPcache, `gv_run` on an allowed request, 150 000 IPv4 + 20 000 IPv6
ranges in the country file, median of 15 interleaved runs of 4000 requests, same machine, Redis `noeviction`; a fresh
request each time, so the file is re-opened on every request):

| | p50 | p99 |
|---|---|---|
| master, no rules | 205 us | 388 us |
| this branch, no rules (nothing reads `geo/`) | 205 us | 431 us |
| master, 200 UA rules x 5 values | 284 us | 527 us |
| this branch, 200 UA rules x 5 values | 299 us | 623 us |
| this branch, `geo.log` on (lookup on every request, no rules) | 226 us | 450 us |
| this branch, 200 country rules (the lookup runs once) | 255 us | 488 us |
| this branch, 200 UA + country rules (the UA misses, the lookup still runs) | 250 us | 493 us |

200 country rules cost +50 us p50 over master with no rules; the lookup is about 20 us of that, so the 200-rule loop
itself is about 30 us (budget 100 us). `--geo-rules=200 --match` measures the loop alone: 20.5 us p50 / 41 us p99, with
the country already known. The lookup alone (`--lookup`): warm file 8-12 us p50, 36-52 us p99; a fresh request
(open + header check + search) 11-17 us p50, 35-57 us p99 (target: p99 well under 200 us). With 200 UA-only rules the
loop got about 15 us slower (two more `isset()` per rule); the p99 columns are noisy on a shared machine.

## Access rules (User-Agent / path)

**New**

* `guard/rules.php` and `guard/rules.json` (written only by the panel): block, challenge or log
  a client by User-Agent (`exact`, `contains`, `prefix`, `regex`, `<empty>`) and/or path prefix,
  each with `include`/`exclude`, a priority, an expiry, and a `monitor` or `enforce` mode.
  See [02-ARCHITECTURE.md](02-ARCHITECTURE.md#access-rules) and [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md).
* `guard/rules.cache.php` (generated, see Cost below).
* New panel page **Rules** (test box, starter set, "Quick block" on log and identity rows).
* Log reasons `RULE:<id>` / `SH_RULE:<id>`; the snapshot gains `rules` (hits per rule, 24 h / 7 d).
* Without `guard/rules.json` nothing changes: no file read beyond one `is_file()`.

**Upgrade steps (existing install, monitor mode)**

1. Deploy the files. No config change, no new cron job, no new extension. Run
   `bash scripts/exposure-check.sh` (it now also probes `guard/rules.json`).
2. Open **Rules**, press **Install starter set** (16 rules, all disabled, monitor mode).
3. Enable the ones you care about, still in monitor mode, and read the hits (Logs filter
   `reason = SH_RULE:<id>`, or the Hits column after the next snapshot run).
4. Switch a rule to `enforce` only after its monitor hits look right. Rule actions do not
   depend on `enforce.block` / `enforce.challenge`: the rule's own mode decides.

**Rollback**: disable or delete the rule in the panel, or delete `guard/rules.json`
(takes effect on the next request). The kill switch (`guard.off`) also bypasses all rules.

**Cost** (`scripts/bench-gv-run.sh`, PHP 8.3 with OPcache, p50 of `gv_run`, allowed request, interleaved
runs on the same machine): master ~0.18 ms; no rules unchanged; 20 rules +0.015 ms; 200 rules x 5 values
+0.09 ms; 200 rules x 50 values +0.15 ms. This relies on the generated `guard/rules.cache.php`: it is written by
the panel on every save and included by the guard (OPcache-friendly). If it is missing or older than
`rules.json` the guard reads the JSON instead (about 1 ms for 200 rules) and logs `rules cache stale`;
saving in the panel rebuilds it. The file is gitignored and covered by `exposure-check.sh`.

**Also**: with Redis down a known-bot UA skips `skip_verified_bots` rules (row reason `RULE_SKIP_DEGRADED`),
matching the existing outage policy for the bot pass. Rules can be previewed against recent logs before saving.

## Log storage limits

**New**

* `log_skip_paths`: path prefixes that are never logged (add `/gv-admin/` so the panel stops
  filling the log). `exempt_paths` still skips the checks and still logs `exempt`.
* `log_retention_days` (default 60) and `log_max_mb` (default 0 = off), applied by
  `guard-logrotate.sh`, which now reads them and `log_dir` from the effective config.
* `log_min_free_mb` (default 200): below this free disk space the guard pauses request logging.
* Dashboard card **Log storage**: sizes, free disk, last rotation, warnings.

**What to do**

* Make sure the `guard-logrotate.sh` cron job exists (the new card says so if it does not).
* If cron cannot find `php`, set `GV_PHP=/full/path/to/php` in the crontab.

## Settings managed in the panel

**New**

* **Settings** now covers every operational setting: tokens and challenge (`token_ttl`, `nonce_ttl`,
  `challenge.bind_ip`), the challenge page text (`strings.*`),
  `exempt_params_paths`, `cdn_ranges`, `bot_suffixes`, and the analyzer (`analyzer.*`). Only install
  settings and secrets stay in `guard/config.php` ([09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#where-each-setting-lives)).
* **Config file** page: edit `guard/config.local.json` as JSON with highlighting and validation.
  Invalid files are never written.
* Every overlay write backs up the previous file to `guard/config-backups/` (newest 20).

**Behaviour that changed**

* The settings form writes only the keys you changed. A value that came from `guard/config.php` is
  no longer copied into the overlay, and no longer blocks a save when it is outside the panel's range.
* Analyzer precedence: defaults → `GV_ANALYZER_CONFIG` → panel. A key set in both the analyzer file
  and the panel now takes the panel value.
* PHP must be able to create `guard/config-backups/` (it already writes `guard/config.local.json`).

## Admin panel in English

**Behaviour that changed**

* **The panel is English and left-to-right.** Every page, the menu, the login page and the messages.
  The visitor-facing challenge page is unchanged (its text is `strings` in `guard/config.php`).
* **Every number uses Latin digits (0-9)**, grouped by thousands where it is read (`12,345`),
  ungrouped in the log explorer so it can be copied into a filter. Percentages use `%`.
* **Log details redesigned.** Each field is a row: label, raw log key (`ua`, `q`, ...), value. Long
  values wrap without breaking the layout and very long ones collapse behind "Show full value". The
  query string is also shown as a decoded parameter table. Raw request data is shown as received.
* **Settings: number fields had `min="0" max="0"`**, so a browser refused to submit the form. Fixed.
* The panel font is the system font; Vazirmatn stays as the fallback for Persian text in log data.

## Panel reachable at its directory URL

**Behaviour that changed**

* **`/gv-admin/` (the directory URL) now opens the panel on Apache.** `panel/.htaccess` granted
  only `index.php`, so Apache 2.4 answered 403 for the directory itself and only
  `/gv-admin/index.php` worked. Copy the new `panel/.htaccess` over the old one.
* `scripts/exposure-check.sh` checks both `/gv-admin/` and `/gv-admin/index.php`.

**New**

* [13-PANEL-WEB-ACCESS.md](13-PANEL-WEB-ACCESS.md): exposing the panel with a symlink, permissions,
  Apache/LiteSpeed settings, checks and troubleshooting.

## Admin panel: themes, IP allowlist, pipeline status

**Behaviour that changed**

* **`ip_allowlist` now takes IPv4 and IPv6 addresses and CIDR ranges.** Empty or absent still means
  no IP restriction. A non-empty list with no valid entry, or a value that is not a list, now
  refuses everyone (it used to be ignored). Check the file after upgrading.
* **New `trusted_proxies`.** `X-Forwarded-For` is read only when the connection comes from one of
  these addresses. Behind your own proxy or CDN, add its address, or the panel sees the proxy as
  the client (login rate limit and audit trail included). Re-running `setpass.php` keeps both lists.
* **Every panel response sends `X-Robots-Tag: noindex, nofollow, noarchive, nosnippet`.** Do not add the
  panel path to `robots.txt`.
* **Logs page: the "Response status" filter works.** It returned nothing before.

**New**

* Light, dark and automatic themes, chosen in the panel header and remembered per browser.
* Dashboard card **Data pipeline**: whether the guard is logging, and when the last request was seen.
* `scripts/e2e-pipeline.sh`, an end-to-end test, and [11-TESTING-PIPELINE.md](11-TESTING-PIPELINE.md).
* Persian wording fixes in the panel (for example "تأثیر قوانین").

**What to do**

* `chmod +x scripts/*.sh` if your copy lost the execute bit, otherwise cron jobs fail silently.
* Review `ip_allowlist` and, behind a proxy, set `trusted_proxies` in `panel/panel.config.php`.

## Review-hardening release

A full review with concurrent testing found the problems below. Behaviour changes are listed
first; everything is covered by tests.

**Behaviour that changed**

* **A rule in shadow no longer cancels the rules below it.** With `enforce.ratelimit` off and
  `enforce.challenge` on, a token-less client that went over a limit was served unchallenged
  for the rest of the window; with `enforce.block` off the worst-scoring clients skipped the
  challenge. Now the first rule that matches *and is enforced* is served. The row carries the
  served action and names the shadowed one in `rs` (`SH_429`, `SH_403`).
* **`exempt_params` only count on the front controller** (`exempt_params_paths`, default `/`
  and `/index.php`). `?route=payment/x` appended to a product URL used to exempt it from
  everything. A path with a dot segment, a doubled slash or an encoded slash/dot is never
  exempt by prefix either. If your callbacks arrive on another path, add it to
  `exempt_params_paths` or use `exempt_paths`.
* **HEAD is gated like GET.** Uptime monitors that use HEAD need an exemption or an allow.
* **POST is shadow-gated.** Most applications render a page for a POST as well, which made
  POST the next way round the challenge. Token-less POSTs are now logged as
  `act=challenge, sh=1`; set `challenge.gate_post` to enforce, after checking
  `jq -r 'select(.m=="POST" and .act=="challenge")|.p+"?"+.q' logs/guard-*.jsonl | sort | uniq -c | sort -rn | head -30`.
* **Unverified crawler claims share one budget** (`limits.bot_unverified`) and an operator deny
  now beats the crawler pass. Run `analyzer-cron.sh verify`.
* **IPv6 clients are counted per /64**, and every address is stored in one canonical spelling
  (an IPv4-mapped address as its IPv4 address), in the guard, the panel and the verifier.
* **Defaults:** `limits.mint` 60 → 300, `limits.preview` 60 → 20, `challenge.pow_bits` maximum
  24 → 22 in the panel.
* **The breaker needs two timeouts within ten seconds** before it switches Redis off for
  `breaker_ttl`; one slow reply used to open a site-wide gap. A refused connection still arms
  it at once. Its marker falls back to the system temp directory when `logs/` is not writable.
* **Monitor mode refuses nothing:** a bad handshake nonce is logged (`nonce_bad`, `sh=1`) and
  the request runs.

**Fixed without a behaviour change you need to act on**

* `Cookie: _gv[]=x` raised a PHP warning; a stale `_gv` cookie in front of a valid one caused
  an endless challenge loop.
* A Redis that answers but refuses writes (read-only replica, out of memory, loading) left
  every counter at 0 with no sign of it: rows are now `rd=1` and `guard-errors.log` says
  `redis_cmd_error`.
* A reply line without an end could exhaust PHP's memory (uncatchable); a breaker marker dated
  in the future kept Redis off; a log that cannot be written now reports `log_write_failed`.
* `config.php` values are sanity-checked: a limit or lifetime that is not a positive whole
  number falls back to its default, `'false'`/`'off'` read as off, an empty secret forces
  monitor mode.
* The panel refuses settings that switch the guard or the shop off in one click (`/` as an
  exempt path or honeypot, a bot fragment like `mozilla`), saves under a lock and writes only
  the keys that changed, bounds audit rows, counts login attempts atomically, lists deny
  overrides first and completely, and neutralises spreadsheet formulas in the CSV export.
* `guard-logrotate.sh` no longer compresses a file that is still being written, never
  overwrites an archive, skips anything that is not a regular file and exits non-zero on
  failure. `GV_LOG_DIR` points it at a non-default directory.
* Analyzer: a DNS failure right after a successful health check can no longer mark a real
  crawler as fake; verification looks at the busiest claimants first; a wrong-typed log field
  no longer kills every job; models are written atomically; rounding matches PHP exactly;
  all writing cron modes share one lock; reputation expires in 14 days.
* `scripts/accesslog_report.py`: see [05-ACCESS-LOG-REPORT.md](05-ACCESS-LOG-REPORT.md) (served-only counting,
  per-client machine signals, `--date`, format and truncation warnings).

**Known and not changed:** see [06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md).

## Slow-scraper release

* **The challenge no longer depends on request headers.** Before, only a GET with
  `Accept: text/html` and no `X-Requested-With` was challenged, so any HTTP library
  with default headers was served without a token. Now every non-exempt GET needs one.
  **Before enabling `enforce.challenge`, list every server-to-server GET** (feeds, price
  APIs, payment callbacks made by GET, cron URLs, uptime monitors) in `exempt_paths` /
  `exempt_params`. In monitor mode they show up as `act=challenge, sh=1, nav=0` rows:
  `jq -r 'select(.act=="challenge" and .nav==0)|.p' logs/guard-*.jsonl | sort | uniq -c | sort -rn | head -30`.
  `challenge.trust_headers = true` is the rollback.
* **Log schema 5:** new fields `gate` (1 = this request needed a token), `cdh` and `cdd`
  (the hourly and daily device counters), new act `allow_preview`. Replay reads `gate`
  and falls back to `nav` on older rows, so existing logs keep replaying.
* **New limits** `device_hour` (400), `device_day` (1500), `preview` (60) and the
  `preview_bots` list are all panel-tunable. The device budgets enforce under
  `enforce.ratelimit`; read the `DEV_HOUR` / `DEV_DAY` shadow rows first, and exempt the
  shop's admin path, where staff legitimately make thousands of requests a day.
* **`known_bots` grew and `preview_bots` is new.** Both lists come from `config.php`
  (or the panel), not from built-in defaults: an existing `config.php` keeps the bots it
  names and has no preview fetchers until you copy the two lists from the shipped
  `guard/config.php`.
* **New tool:** `scripts/accesslog_report.py`, see
  [`05-ACCESS-LOG-REPORT.md`](05-ACCESS-LOG-REPORT.md).

## Production-readiness release

* **Nothing to do by default.** Defaults keep key names, token cookies and behaviour; the
  new `redis` keys, `limits.mint` (60), `challenge.pow_bits` (16) and `bind_ip` (true) have
  safe defaults. PHP 8.0+ is now required (older PHP: guard silently off + note in
  `logs/guard-errors.log`). Python 3.9+.
* **Challenge:** nonce format changed; a visitor mid-challenge during the deploy gets one
  automatic retry. `_gv` tokens stay valid. `pow_bits` can be tuned in the panel.
* **Changing `redis.prefix`** orphans existing counters, verdicts and overrides (they expire
  by TTL). Re-add overrides; the analyzer rebuilds verdicts on its next runs. Raw
  `redis-cli` commands must use the prefixed names.
* **Ops:** run `scripts/exposure-check.sh`; `guard-logrotate.sh` now also rotates
  `guard-errors.log`; no new cron jobs.
