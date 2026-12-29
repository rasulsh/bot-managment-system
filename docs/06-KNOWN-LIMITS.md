# Known limits and operating requirements

What the guard does not do, what it loses when a dependency is unhealthy, and
what the server around it has to provide. None of this is hidden behaviour; it is
collected here so that nobody has to find it out in production.

## What a challenge can and cannot stop

- A client that runs no JavaScript gets no token and no page. That is the large
  majority of price scrapers.
- A client that solves the challenge pays for it: two requests and a proof of
  work per token (about 60,000 SHA-256 hashes at `pow_bits = 16`; milliseconds in
  compiled code, tens of milliseconds in a script). A token is then bounded by
  `limits.device`, `limits.device_hour` and `limits.device_day`.
- A headless browser that throws its token away when a budget runs out gets a
  fresh one for the same price. The only levers are `challenge.pow_bits` (each
  extra bit doubles the cost, for visitors too) and lower budgets. A patient,
  well-funded scraper with a real browser and many addresses is slowed and made
  visible, not stopped.
- `limits.mint` caps tokens per address (per /64 for IPv6). On a carrier address
  shared by many people it is deliberately generous (300 per window): a low value
  lets one client use the budget up and lock new visitors out for the window.
- **IPv6 and `limits.v6_mint_prefix`.** A client with a routed /48 has 65,536 different /64s, each with its own token
  budget (`limits.mint`) and CAPTCHA page budget (`captcha.ip_budget`). `limits.v6_mint_prefix` 56 or 48 (default 64)
  counts these two budgets, and nothing else, on the wider network. The trade-off: one hostile subscriber can then use
  up the budget of its neighbours in the same /56 or /48, who get no new token until the window ends. Some providers
  hand each customer only a /64, so set it only when you see tokens being collected from many /64s of one network.

## Redis

Redis holds every counter, override and verdict. Requirements:

- **Its own instance or database, with `maxmemory-policy noeviction`.** Under an
  evicting policy a flood of new clients pushes out operator deny overrides,
  verdicts and nonce claims. Every key has a TTL, so `volatile-*` policies evict
  them just the same.
- **`redis.host` must be an IP literal, `localhost` or a socket path.** A host
  name is resolved by the system resolver, which the configured timeout does not
  cover: a slow resolver stalls every request.
- Memory: about two short-lived keys per distinct client per window plus three
  per device token (5 minutes, 1 hour, 24 hours). A million distinct clients in
  one window is a few hundred megabytes.

**Degraded mode** (Redis down, the breaker armed, or Redis refusing writes) keeps
the site up and the stateless challenge working. It switches off:

- every rate limit and device budget,
- operator allow and deny overrides,
- bot verdicts: any User-Agent that names a known crawler takes the crawler pass,
  unmetered, for as long as Redis is down (showing a real crawler 503s for the
  length of an outage costs more),
- link-preview passes (no counter, no pass),
- honeypot history,
- nonce single-use and mint metering (one nonce can be replayed, but always
  yields the same device id).

Rows written in degraded mode carry `rd=1`, and `logs/guard-errors.log` names the
reason at most once a minute per reason. Watch that file.

The breaker arms after two timeouts within ten seconds, or one refused
connection, and then skips Redis for `breaker_ttl` (5 s).

## Reading allowance (2026.12.42)

The [reading allowance](17-AUTOPILOT.md#the-reading-allowance-20261242) holds a scraper with a real browser and a person who solves the CAPTCHAs to about 210 product pages a day (60 free, 150 bought), and a price watcher to 10, also when it reads through `fetch()` or with POST. New browser profiles at one home address share five free parts, then every profile needs a solve. It does **not** hold one that changes its home address together with its
cookies, that uses many profiles it made on an earlier day (each has a free part of its own), that writes a word before the address on OpenCart 4.0 (`/x/product/<name>`), that works on a mobile network with new cookies, or that buys something cheap. A site that loads product pages by script itself can use up a visitor's allowance with them: Preview shows it. In a big office whose people are all new on one day the later ones get one CAPTCHA each. It stops a person who reads more than that in one day without paying, until the next day. The free part follows your own customers: when more than 1 % of
the confirmed ones read a lot (or a scraper buys with many devices), it goes up with them, but not over your cap (60 product pages; listing pages have no cap until you set one). The full list: [what a determined scraper can still do](17-AUTOPILOT.md#what-a-determined-scraper-can-still-do).

## Autopilot

[Autopilot](17-AUTOPILOT.md#when-a-scraper-drops-its-cookies) does not act on a scraper that drops its cookies behind a **mobile** address, or that changes its address with every cookie and is no group. A scraper that solves CAPTCHAs is taken for a person.
Without 30 confirmed or likely customers it does not judge heavy readers at all.

## Exemptions

- `exempt_paths` is a prefix match on the raw path: `/admin` also covers
  `/administrator`. End entries with `/` when you mean a directory.
- An exempt request skips everything, including an operator deny.
- `exempt_params` values are prefixes too. **Never exempt `route: feed/`** (or a shorter prefix such as `fe`): OpenCart's
  sitemap and product feeds live there and expose the whole catalogue to anyone, without a token or a limit. Exempt the
  one full route a partner needs. `php scripts/config-audit.php` and the dashboard report such a value as critical.
- Server-to-server GETs (feeds, price APIs, gateway callbacks made by GET, cron
  URLs, uptime monitors, including HEAD checks) have no cookie and must be exempt
  before `enforce.challenge` is switched on.
- Until `challenge.gate_post` is on, a POST is never challenged. If the
  application renders a page for a POST, that is a way round the challenge.

## Access rules

- Rules match the User-Agent, which the client chooses. A UA rule stops lazy tooling, not a
  client that sends a browser UA. Pair it with the challenge and the rate limits.
- During a Redis outage a known-bot UA keeps its pass (as before) and `skip_verified_bots` rules skip it too (row reason `RULE_SKIP_DEGRADED`): a forged Googlebot UA is not caught by rules until Redis is back.
- Exempt paths and the kill switch bypass rules, so a rule never reaches an exempt path.
- Case-insensitivity is ASCII only; a UA is matched as bytes. Regex: no back-references.
- The request path reads the generated `guard/rules.cache.php` (OPcache). Without OPcache, or when the cache is stale and `rules.json` is read instead, 200 rules cost about 1 ms per request; keep the list short and save rules from the panel.
- Hit counts (Rules page) lag by up to one snapshot interval and need the `snapshot` cron job.
- The log append is bounded by `log_write_timeout_ms` only while it waits for the **file lock**. A `write()` that the operating system itself stalls (a hung disk, a frozen network filesystem) cannot be interrupted from PHP; a line is one small append to the page cache, so this needs a storage failure, not just a busy disk.
- `log_sample.exempt` below 1 drops exempt requests at random: a single payment callback may be missing from the log. Leave it at 1 when you need to reconstruct callbacks.
- Why a finished day was not compressed on a given production host cannot be proven from the code; the rotation now reports a reason for every skipped or failed day (output, job status, `logs/.last-rotate`), see docs/07-CONFIG-REFERENCE.md, Log rotation.
- A "Quick block" of a UA of 512 chars or more becomes a prefix rule because the log keeps 512. Rows logged before 2026.12.03 were cut at 120, so a UA of exactly 120 chars also becomes a prefix rule.

## GeoIP

- A country or ASN is a statistical guess from a database: wrong for VPN and proxy users, mobile carriers that
  route through another country, corporate networks and anycast addresses. A country rule that **blocks**
  also blocks every legitimate visitor that appears in that country. Start in `monitor`, then `challenge`.
- "Not IR -> block" blocks Iranian visitors on a VPN or a foreign proxy, and anyone behind a foreign CDN that
  does not pass the real address (set `cdn_ranges` so the real client address is used).
- An address that is not in the database is **unknown** and matches no country or ASN condition, include or
  exclude. This is deliberate (fail-open) and means a gap in the database is a gap in the rule.
- Verified crawlers come from US addresses: a country rule without `skip_verified_bots` blocks them. While
  Redis is down a known-bot UA is treated as verified, so a forged Googlebot UA from any country is not caught by
  a country rule during an outage (same trade-off as the bot pass itself).
- The databases are only as fresh as the last compile. The panel warns at 45 days; the compile is not
  automatic unless the `geo` cron entry is installed (`scripts/analyzer-cron.sh geo`, monthly).
- `geoip.dat` carries no ASN data, and only its 2-letter country tags are used (`private`, `cloudflare`,
  `telegram`, ... are listed on the GeoIP page as ignored). Reading a `.mmdb` needs the optional Python package
  `maxminddb` on the analyzer side; without it the file is reported and skipped.
- Only the newest file that has data of a kind is compiled. An older one is listed as unused.
- With `geo.log` on, every request pays one more small file search (about 0.01 ms warm, 0.05 ms p99); the
  default is off.
- The Rules impact preview reads the country from the log when the row has it; for rows from before
  `geo.log` was on it looks the logged address up in the *current* database, and says so.

## IP lists

- A list is only as good as its source: an address list from a threat feed goes stale, and addresses are reassigned
  (cloud, mobile carriers, home connections). A block list that is not refreshed ends up blocking innocent visitors.
- **Shared addresses.** Everyone behind a carrier-grade NAT or a mobile operator's gateway shares a few addresses. An
  *allow* entry there lets all of them skip the guard; a *block* entry blocks all of them. The panel warns about an allow
  entry in `100.64.0.0/10`, one wider than /16 (IPv4) or /32 (IPv6), and (with the ASN database) one inside a mobile
  operator AS (MCI, Irancell, Rightel: a short fixed list, not complete).
- An allow list is a hole by design: its addresses skip rules, scoring, rate limits and the challenge. Use it for
  monitoring probes and partners, not for "good" countries or big ISPs.
- A block list refuses a verified crawler address too (it is evaluated before the bot pass). The panel warns when a block
  entry covers a verified crawler seen in the recent logs, but only from the logs it can scan.
- The safety caps are enforced by the compile itself, so also for a file copied over SFTP and for the worker: `0.0.0.0/0` and `::/0`
  are always dropped (even for a forced list); allow entries wider than /16 (IPv4) or /32 (IPv6), block entries wider than /8 or /32, and
  block entries covering private, loopback, link-local space or the server's own addresses are dropped unless the list was saved with
  "Keep entries the safety caps would drop" (the list's name must be typed to confirm). Dropped entries and unparseable lines are counted and shown (never fatal) and the dashboard warns; it is
  critical when an allow list lost an entry wider than /8. The "server's own addresses" are the ones the panel saw (`SERVER_ADDR`) and
  stored in `lists/lists.json`: on an install where nothing was ever saved from the panel, only the private ranges are protected.
- Changes apply when the compile finishes. Small lists compile in the save request; a big list (over 512 KiB of source)
  needs the `worker` cron, and until the job runs the guard keeps using the previous compiled files (the dashboard
  warns after 10 minutes).
- Compile status and "the file is missing" can only be seen by the panel, not by the guard: with a deleted compiled file
  the guard fails open and treats the list as empty (a critical dashboard alert says so).
- An enforced block list is decided before the challenge handshake, so a listed address cannot drive handshake `POST`s; a block list
  does not stop a request that never reaches PHP (static files served directly by the web server). The allow list is checked after
  the handshake step, so an allow-listed address can still complete one (it is allowed anyway).
- **An enforced allow list beats a deny override.** The allow list is checked before any Redis override, so a deny override for an
  address (or for a device seen on an address) inside an *enforced* allow list has **no effect**. The panel says so when the deny is
  created and keeps showing it on the Overrides and Identity pages, with a link to the list; remove the address from the list or switch the
  list to monitor if the deny is meant to work. A monitor allow list does not shadow a deny.
- IPv6: one list entry is a range, and a /64 or /48 entry blocks every host in it; the per-/64 grouping used by the rate
  counters does not apply here. The number of addresses in the table is shown for IPv4 only (IPv6 counts ranges).
- A block list that covers the **operator's own address** is refused at save time (and so are private, loopback and
  link-local ranges and the server's own address) unless "Keep entries the safety caps would drop" is ticked. The panel only knows the
  address it sees: an operator behind a proxy the panel does not trust can still lock themselves out. The kill switch
  (`guard.off`) is the way back in.

## Image CAPTCHA and headless signals

- **It raises a cost, it does not stop a determined attacker.** Stealth plugins hide the signals, OCR and paid solving services solve the
  images (a few cents per thousand). The per-IP CAPTCHA budget, the device budgets and the proof of work are what limit volume. Watch the
  dashboard: a solve rate near 100 % with very short median times is a solving service or a bot that reads the image.
- **Accessibility.** An image CAPTCHA excludes people who cannot see it and is hard on small phones at levels 4 and 5. Start at level 2, keep
  the time limit generous, and prefer `challenge` rules where a CAPTCHA is not needed. There is no audio alternative.
- **Redis down.** Binding, expiry and the proof of work still apply, but the attempt counter (`captcha.max_attempts`) and the single-use claim
  need Redis. A CAPTCHA served while Redis is down (`CAPT_DEGRADED`) has a proof of work of at least 20 bits **bound to each typed answer**, so every
  guess costs real CPU instead of being free. **What remains:** (1) a nonce issued while Redis was UP and answered after it went down has the
  normal (unbound, background) proof, so its guesses are unlimited until its time limit ends; the window is at most `captcha time limit` (default
  150 s) after the outage starts. (2) **Enumeration cost.** A CAPTCHA served while Redis is down also has an answer of at least 6 characters (same charset;
  the time limit stays as configured, 60-180 s by level), and each guess needs its own 20-bit proof (about 10^6 hashes: ~1 ms for a native solver at
  ~10^9 hashes/s, ~0.5 s in a browser's JavaScript). Digits: 10^6 answers = ~1000 s of native CPU for the whole space, ~500 s on average, against a
  150 s limit (level 2): about 3-4 native cores finish inside the limit, one core does not. Letters + digits (levels 4-5, 26 symbols, 6-7
  characters): 3.1x10^8 to 8x10^9 answers = 3x10^5 s or more of native CPU, thousands of cores for one image. So this makes an outage guess-farm
  expensive for a single machine, not impossible for a multi-core one; the bits were deliberately kept at 20 (22 would cost real mobile users seconds
  per submit and does not stop a multi-core attacker). Prefer a level with letters if outages are a concern. (3) A
  solved nonce can be replayed until its time limit ends (the single-use claim needs Redis). The per-IP CAPTCHA
  budget is not enforced either (it cannot be read), so pages are served. This is the same fail-open policy as the rest of the guard.
- **GD.** Without it every captcha action is the proof-of-work challenge (the dashboard warns while a CAPTCHA is configured). The panel checks
  GD in the web server's PHP, which is also the guard's; a command-line PHP can differ. A host that serves the shop through a different PHP
  build than the panel (rare) can show a wrong GD status.
- **The page is one self-contained document with a data-URI image.** A site-wide `Content-Security-Policy: img-src 'self'` header added by the
  application (not by this guard) would block the image and the inline script; exempt such pages or allow `data:` images and inline scripts.
- **Shared addresses.** The per-IP budget is per address (an IPv6 /64): a carrier-grade NAT or a school shares it. 10 pages per 15 minutes is
  generous for people and tight for a farm behind one address; raise it before lowering it.
- **The signals are heuristics.** Privacy extensions, unusual browsers, remote desktops, virtual machines with software WebGL and some
  enterprise browsers trip single signals; that is why each has a weight and why escalation needs a *score*, not one signal. Start with
  `captcha.escalate_score` 0 (off), read `hs` / `hf` on the log rows, then try 60 in `monitor` mode (`SH_CAPT_ESC`). A browser with JavaScript
  off cannot be escalated (it cannot get a token either).
- **An escalation needs two page loads** (the handshake answers 202, the next page is the CAPTCHA) and a cookie to keep the token; a browser that
  blocks cookies loops back to the challenge page's own "enable cookies" message.
- **The escalation flag is per ip + UA, for 10 minutes.** Dropping the cookie does not escape it (the Redis key `cesc:` is read on every navigation
  request and in the handshake), but rotating the UA string or the address does (a new key); that is the same ip + UA granularity as the other
  per-client counters. With Redis down the flag cannot be written or read: only the cookie signal works then. The flag is cleared when a level-c
  token is issued; an operator can also `DEL gv:cesc:<md5>`.
- **`captcha.device_budget` is a bypass of the hourly / daily device budgets for anyone who can solve an image** (including a solving
  service) while the reading allowance is Off or in Preview. While it is On, a solve lifts them by one more hour's (day's) worth, three times a day. It is off by default; the per-IP budget still caps the number of images.
- **Classic mode** (the default): a request that is not an HTML page (an XMLHttpRequest, `Accept: application/json`, an image) is never shown a
  CAPTCHA and keeps the normal flow: a scraper that asks for JSON is not stopped by a `captcha` rule (the proof-of-work challenge and the rate limits
  still apply to it). The exception (2026.12.43): the full address of a product or listing page gets the short 403 (`CAPT_NEEDED`), as in strong mode,
  but not for a POST while the reading allowance is not On. Strong mode closes this for every address (below).
- **`X-Requested-With` with anything but `XMLHttpRequest` makes no request AJAX** (2026.12.43): Android's in-app browsers put their package name there.
  A client that writes such a name itself gains nothing: it is judged like a browser and gets the CAPTCHA page.
- **The browser check inside an app** (2026.12.45): a WebView has JavaScript switched off unless its app switches it on, and then no check in
  JavaScript can be passed, with any status. One that drops cookies gets its token and loses it: it counts as *passed* in the table and is asked
  again on every page. An app that opens its page by a POST, or that does not send its name (`X-Requested-With` can be switched off in newer
  WebViews), is not in the test and gets 503. A client that sends a made-up app name may get its check page with 200; it is the same page.
- The tokens of this release are not valid for older guard code: rolling back leaves visitors with a CAPTCHA-level cookie that the old code
  treats as invalid (they get the challenge once and a normal token).

## Strong CAPTCHA mode (`captcha.mode = strong`)

**No CAPTCHA is unbreakable**, and the code (with the drawing method) is assumed to be known to the attacker. Strong mode makes a pass expensive
to get and worth little; it does not make bots impossible. A person or a paid solving service solves it like anyone else.

- **What a solved CAPTCHA is worth:** one User-Agent on one network (the AS number, or the /24 or IPv6 /48 without GeoIP data), for
  `captcha.pass_ttl` (6 hours), `captcha.pass_pages` page views (100) and five times that in other requests. A client that rotates many addresses
  inside one AS with one User-Agent can share a pass within that budget. A visitor whose network changes (mobile to Wi-Fi) solves again.
- **A program solves the shape puzzle.** A trained network does, and so does an OpenCV script that knows the outlines from the source code.
  The puzzle was made easy for people: dark shapes on a calm background, which is easy for a program too. More clutter cost people more than it
  cost a serious attacker. The puzzle stops ready-made OCR and whoever will not write a solver; **the limited pass is the main defence**, with the
  proof of work and the budgets. Where that is not enough, change the rule to Block.
- **Against programs** (`scripts/captcha-bench/`, numbers of this release):

  | Shape puzzle (strong mode), 600 puzzles | Share solved |
  |---|---|
  | ready-made OCR / object detector | 0 % |
  | OpenCV: cut the dark shapes out, compare them with the outlines from the source code | **81.7 %** (93.3 % of single taps) |
  | OpenCV: edge matching of every outline from the source code | **100 %** |
  | small network trained on 22,088 generated shapes, 40 minutes on 4 CPUs | **100 %** (100 % of single taps) |
  | random taps | under 0.1 % |

  | Text CAPTCHA, share of pictures read | ready-made OCR | best of all ways tried |
  |---|---|---|
  | classic level 1 (4 digits, 500 pictures) | 99.2 % | 99.2 % |
  | classic level 2 (5 digits, 500) | 100 % | 100 % |
  | classic level 3 (5 digits, 500) | 72 % | 72 % |
  | classic level 4 (6 letters + digits, 500) | 0.2 % | 0.2 % |
  | classic level 5 (7 letters + digits, 500) | 0 % | 0 % |
  | strong mode, `captcha.type = text` (6 letters + digits, overlap yes, 1,000) | 3.5 % | 5.9 % |

  "Ready-made OCR" is the best of ddddocr and tesseract, each as it is and after a clean-up. "All ways tried" adds a script of our own that
  splits the picture by the colour of each character.

- **Redis down:** the signature still holds the time, the User-Agent and the network, but pages are not counted, and a puzzle can be answered
  more than once until its time limit (with a 20-bit proof of work per answer's page). Same fail-open policy as the rest of the guard.
- **Signals of automation** are reported by the client, so a program that knows the code can send clean ones. They catch off-the-shelf
  automation only. The server-side time check (an answer faster than a person) cannot be faked, but a program can simply wait.
- **Requests that are not pages** (XHR, `fetch()`, `Accept: application/json`, images served through PHP) under a CAPTCHA rule, override,
  escalation or ignored-check decision get a short 403 (`CAPT_NEEDED`) until the client holds a valid pass. The shop's own same-origin AJAX carries
  the pass cookie. A GET callback of a third party on such a path must be in the bypass list or the payment callbacks. POST requests, the bypass
  list, allowlists, verified bots and payment callbacks behave as before; so does the score CAPTCHA (`captcha.score`), which only applies to page loads.
- **Accessibility.** The shape puzzle needs sight. It works by touch, mouse or keyboard (arrow keys and Enter), not with a screen reader, and there
  is no audio alternative. Put a way to reach you in the support message (`strings.sc_help`); it is on every CAPTCHA page and on the "too many attempts" page. `captcha.type = text` has the same limits as classic.
- **"Tried the CAPTCHA and could not solve it"** (2026.12.46): answers are logged without a device, so the list joins them by IP address and User-Agent. Behind a shared address two people with the same browser are one entry, a solve by one of them removes both, and somebody
  whose address changes between two answers is counted in parts. A bot with a text reader is in it too. It is for reading, never for deciding.
- **Cookies blocked:** the page says so and stops asking; no loop.
- **GD missing:** the proof-of-work challenge, as in classic mode; requests that are not pages are not refused.
- **Rollback to 2026.12.28:** that release does not read a strong-mode pass cookie, so a visitor gets one browser check (or, under a CAPTCHA rule,
  one classic CAPTCHA) and then a token of the old shape; an open strong-mode page that is answered after the rollback shows "failed" and reloads into
  the classic page. No error page and no loop. The `captcha.mode` and other new keys stay in `guard/config.local.json`; 2026.12.28 ignores them and
  its dashboard says that part of the file is ignored until you remove them.

## Paths of a rule (2026.12.40)

- **Measured on Apache 2.4 with `mod_php`, OpenCart's rewrite rule and MariaDB 10.11.** The same page as `/p`, and matched: `//p`, `///p`, `/P`, `/%70`, `/%50`, `/./p`, `/x/../p`, `/%2e/p`, `/%2570`, accented Latin letters (`/%E1%B9%95`), `/x?_route_=p`. Not the same page there,
  and still another path: `/p;x`, `/p.`, a space after it, Arabic ي for Persian ی. `/p%2Fitem` is matched as `/p/item`, although Apache answers it with 404. **OpenLiteSpeed and nginx were not measured.**
- **A page has other addresses that are not a spelling of its path**: `index.php?route=product/product&product_id=1` opens the product of `/p/item`. A rule on a path does not take it.
- **A rule cannot tell `/Files/a` from `/files/a`.** On a case-sensitive disk these are two files; the shop's own addresses are not case-sensitive.

## Autopilot and the next CAPTCHA type (2026.12.40)

- **A person who reads far more than your customers and never paid sees a second type, and after 7 days or more perhaps a third.** That is one more CAPTCHA a week at most, and it ends when the types are used up.
- **A program that solves every type is not stopped by this.** Autopilot says so and leaves the decision to you.
- **One that drops its cookies on a mobile address** is not touched as an address, like in the decision about heavy readers.
- The preview looks at each past day alone: it cannot show the 7 quiet days that follow a solve of the type it would have given.

## Several CAPTCHA types and outside services (2026.12.39)

- **ARCaptcha says neither on which site nor for which page an answer was solved.** A solving service can solve it on another page with your site key. Our own nonce, proof of work and single use still
  apply. Google returns the host name but no binding to our page; Turnstile returns both.
- **ARCaptcha's smart mode can let a client through without a puzzle,** and its reply does not say so. Use the mode with the puzzle only. Its script also tries to send a browser fingerprint to
  `jaf.rcap.ir:1443`, outside the addresses the page allows; the widget goes on without it. Whether ARCaptcha's score suffers was not tested.
- **"The script does not load" is a claim of the browser.** A bot can make it and then gets a strong built-in puzzle. One claim gives one pass of 10 page views, and one address or
  device gets 20 an hour: at most 200 pages an hour for a bot that solves the puzzle each time. With N addresses it gets N times that: there is no limit for a whole IPv4 network, because mobile carriers put many customers
  in one. For a bot that already beats a puzzle, name the other one in the rule, or *ask to try again later*. *Give it another CAPTCHA* does this by itself.
- **People share those 20 passes** when they share an address and their network blocks the service. A person who reads 60 pages an hour needs 6. Raise `captcha.fallback_max` if the log shows `CAPT_FB_LIMIT` for real visitors.
- **"Try again later" also stops people** while the service is down or blocked in their network. Use it for a rule about one bot, not for a page everybody opens.
- **A rule for one browser on one network meets everybody with that browser there.** Look at the impact preview before you save.
- **Turnstile and reCAPTCHA see your visitors:** the script comes from Cloudflare or Google, which get their address and browser. This server does not send the address.
- **Statistics:** a solved row does not name its rule. It is counted for the rule that last showed that browser on that address this type.
- **An old solve stops counting** only for a client named by a temporary override, or by an active rule with a User-Agent, network or country condition. A rule about a page names no client.

## Panel filters, tabs and tooltips

- Filters scan the day's log from the end. A filtered page of a plain (not `.gz`) day streams on through the file for
  up to 3 seconds (`GP_LOGP_FILTER_BUDGET`, 2026.12.06) instead of stopping after 4 MB; when that time runs out before
  the page is full it says how far it got ("Searched 23:59 back to 14:10 (N of ~M rows)") with a *Continue older* link
  that resumes exactly there. A compressed day keeps the byte / line caps and the "scan limit reached" notice. The
  Identity page searches today and yesterday with one 3-second budget and names the days (and how far) it searched. Since
  2026.12.21 this holds for a compressed day of more than 40,000 lines too, and an empty list says "nothing is recorded" only when every day was searched to its end.
- On fields whose empty value means *unknown* (country, ASN, outcome status, bot verdict) a row without the value matches
  neither "is" nor "is not", as in the rule engine; use `(none)` to list those rows. So "country is not IR" does not
  count rows that were never looked up, and "is IR" + "is not IR" do not add up to all rows. Fields whose empty value is a
  fact (reasons, device id, override) are plain include / exclude.
- Values containing a comma cannot be used in a multi-value choice field (the comma separates values).
- Tabs, tooltips and *Share link* are JavaScript enhancements. Without JavaScript the tabs stack, tooltips open on
  keyboard focus only, and the link is a plain link.
- The layout test needs a Chromium; without it only the markup and CSS checks of the selftest run.

## Background jobs, dashboard alerts and the crontab check

- A job's state comes from the status file the cron wrapper writes. Run a mode by hand with `python3 analyzer/...` (not through
  `scripts/analyzer-cron.sh`) and it leaves only the old `.lastrun-*` heartbeat, no error log.
- **A run that waits for the write lock starts late.** `nightly`, `train` and `train-clf` wait up to `GV_LOCK_WAIT` seconds (default 900) for
  `analyzer/.write.lock`; if a long job (a big training run) holds it longer they are recorded as *skipped (lock busy after N s)* and
  run at their next firing, so one night's nightly can be missed when training overlaps it. The worker puts a write job back on the queue
  when the lock stays busy for 45 s (`GV_WORKER_LOCK_WAIT`); it runs at the next minute that finds the lock free.
- **Who is a customer cannot be read from the log** (2026.12.32). Basket and checkout requests, a passed JS challenge and a low score can all
  come from a bot; only a solved CAPTCHA confirms a visitor, and CAPTCHA answers can be bought. So real customers who use the basket and match
  one of your block rules are now learned as **bot** by the classifier; a crowd behind one VPN that opens only different products raises a
  group alert; a flooder that changes address or User-Agent stays under the flood limits; and a fake order (`checkout/checkout`, then
  `checkout/success`) from a client the shop serves still counts as a purchase.
- **Without the `verify` cron job** real crawlers stay in the shared `limits.bot_unverified` budget for ever (the dashboard calls
  `verify` required and alerts when it is missing or late).
- The panel's crontab check sees the crontab of the user PHP runs as. On a host where PHP runs as another user than the cron
  jobs, or where `proc_open` is disabled, it can only show the copy the cron wrapper leaves (`analyzer/.cron-check.json`, up to 10
  minutes old) or, without that, just the heartbeats; run `scripts/cron-check.sh` over SSH there.
- The schedule check estimates how often an entry runs from its five fields (a list or step counts runs; a day-of-week or
  day-of-month field restricts them). An unusual schedule such as `0 0 1,15 * 1` is judged approximately.
- "Late" is judged against the interval you set in Settings > Analyzer, not against the real crontab. If you change the crontab,
  change the interval too.
- The dashboard alerts read live files and one cheap Redis command each; a slow disk or Redis makes the dashboard slower, never
  wrong. `CONFIG GET` can be forbidden on a hosted Redis: "noeviction not set" is then unknown, and no alert is raised. The same
  holds for `INFO` and the memory alert (warning from 70 % of `maxmemory`, critical from 90 %).
- **The free-disk floor only reports by default.** The disk is shared with the whole cPanel server: a full disk caused by backups or
  another site must never make the log rotation delete the training history. Below `log_min_free_mb` the guard stops writing logs
  and `guard-logrotate.sh` records a warning (status, `jobs.log`, dashboard alert) and deletes nothing for that reason. Deleting is
  opt-in: **`log_floor_delete`** (Settings -> Log storage, default off). When on, only archives **older than `log_floor_keep_days`**
  (default 7, minimum 1) are eligible, the oldest first, **at most 10 files per run** (the status records when the limit was hit; the next
  run continues), and never an uncompressed file. The size cap (`log_max_mb`) and the retention keep their own rules.
- **`df` and the quota.** `df` (the rotation script) and PHP's `disk_free_space()` (the guard's logging floor, the dashboard) see the
  *filesystem*, not the cPanel / CloudLinux **user quota**. An account at its quota can still show plenty of free disk, and the guard keeps
  trying to log. When `quota` (or `/usr/bin/quota`) exists, the rotation records the user's usage (`quota -s`) in the logrotate status and the
  dashboard's log-storage card shows it; when it does not exist, nothing is recorded and nothing is reported. Check the quota in cPanel.
- A failure can be marked "seen" on the Jobs page: that silences its alert only until the next failure.
- Job status files and `jobs.log` use ASCII only (non-ASCII bytes in error text are dropped) so they are always valid JSON.

## Crawlers

- Only crawlers in `known_bots` pass. Every other crawler, monitor and SEO tool
  gets the 503 challenge page on every visit.
- Meta's crawlers (`bot_asns`, AS32934; 2026.12.07) are verified in the request path by
  the ASN database instead: from AS32934 they pass (`botv` ok), from any other AS the
  claim is refuted (`botv` bad, `BOT_FAKE`), and without `geo/asn.bin` they get no
  crawler pass at all (`BOT_ASN_UNKNOWN`). Meta's AI-training crawler `meta-externalagent`
  is not a known bot.
- A name in both `known_bots` and `preview_bots` (`facebookexternalhit`, 2026.12.15) is a
  crawler only when its network check passes. From any other network (the Instagram and
  Facebook apps prefetch a shared link on the visitor's phone with that User-Agent), or
  without `geo/asn.bin`, it is a link preview: the site-wide `limits.preview` budget of its
  name, then like any other client, never `BOT_FAKE`. So the preview budget is shared by
  every phone that prefetches a link and is used up quickly on a busy day; past it those
  requests get the JS challenge like any visitor without a token, as before 2026.12.07.
  A scraper that borrows the User-Agent shares the same budget, as for any preview name.
- OpenAI, Perplexity and Anthropic crawlers (`bot_ranges`, 2026.12.10) are verified in the
  request path by the IP range list their operator publishes, downloaded by an auto-updated
  list (destination Crawler ranges) or pasted there by hand. Inside the list they pass (`botv`
  ok), outside it the claim is refuted (`BOT_FAKE`); a list of any age keeps working (older
  than 30 days: a Health warning), no list at all gives no pass (`BOT_RANGES_MISSING`). A shared cloud AS is never a verification.
- Every other claim is verified out of band by `analyzer-cron.sh verify` (reverse DNS that
  forward-confirms). Until then it draws on `limits.bot_unverified`, one budget
  per crawler name for the whole site. **Without that cron job a real crawler
  never leaves the shared budget**, and anybody sending the same User-Agent can
  use it up.
- Verification handles 200 addresses per run, busiest first.

## Signals from the analyzer: leave them off for now

`signals.reputation`, `signals.ml` and `signals.clf` add the analyzer's verdicts
to a visitor's score. The review found that, as trained today, they are not safe
to enforce:

- The classifier's "bot" examples are all token-less clients and its "human"
  examples all token-bearing ones, so its measured precision says nothing; fast
  but ordinary shoppers (many tabs, a quick purchase) score as bots. Since
  2026.11.44 the evaluation is grouped by identity and gated (see
  analyzer/README.md): a classifier that has not passed the gates cannot be
  promoted and `signals.clf` cannot be switched on in the panel. The gates do not
  fix biased labels: an eligible model can still learn "has a token" if its
  humans all solved the check, which is what the behaviour-only comparison on the
  Models page is for. Since 2026.12.19 the gates also need the time-forward check
  on at least 20 bot and 200 human later identities, recall of at least 0.30 and a
  simulation that makes no labelled human stricter and catches something the
  current protection misses; they still judge against the labels, and a human the
  labels call a bot is not seen by them. `guard/config.php` edited by hand can still switch
  `signals.clf` on; nightly then writes no verdicts from a non-eligible model.
- Reputation and the anomaly score have no minimum amount of evidence: a visitor
  with one or a handful of requests can receive a strong verdict.
- A scraper that solves the challenge and never touches the honeypot is counted
  as a human, in reputation and in the training data.

The verdicts are still computed and logged (`rep`, `ml`, `clf` on every row) when
the cron jobs run, which is how they can be evaluated. Do not switch the three
`signals.*` toggles on until that has been done on real traffic.

Model files are Python pickles. Loading one runs code, so the `analyzer/`
directory must be writable only by the user the cron jobs run as.

## Other

- **Holdout** (`holdout_pct`, default 0): membership is a hash of the device id
  or address. A client can find an identity that lands in the slice by trying a
  few dozen. Keep it at 0 unless you are measuring, and change `holdout_salt`.
- **Honeypot**: a hit marks the address for seven days. On a carrier address
  that is everybody behind it (+40 on the score, which alone does not block).
- **LiteSpeed Cache / CDN**: a page served from a public cache never reaches PHP,
  so the guard neither sees nor limits it. Guard responses carry
  `Cache-Control: no-store` and `X-LiteSpeed-Cache-Control: no-cache`.
- **Observe tokens** (`challenge.observe_tokens`, 2026.11.43): they cost nothing to get,
  so a bot can hold as many as it likes and start each one fresh. They only give the
  per-device counters and verdicts something to key on; they never pass a challenge.
  The response that sets one is sent `private` / `no-cache="Set-Cookie"`; a CDN that
  ignores `Cache-Control: private` could still cache it (and the cookie) for others.
  The cache guard uses PHP's single `header_register_callback` slot: an application
  that registers its own later replaces it (the headers set beforehand stay).
- **Challenge share** (`challenge.pct`, 2026.11.43): a rollout tool, not a defence. A
  client without a token is bucketed by address + User-Agent, so it can try other
  User-Agents (or clear the cookie) until it lands outside the share. Raise it to
  100 % once the funnel looks right.
- **`.user.ini`** changes take up to five minutes (PHP's `user_ini.cache_ttl`).
  The only instant switch is the kill file: `touch /full/path/bot-guard/guard.off`.
- **File permissions**: `guard/config.php` holds the HMAC secret; `chmod 600` it.
  Logs contain addresses, paths and the first 100 characters of query strings
  (which can include tokens from links in e-mails): keep the project directory
  outside the web root, or verify with `scripts/exposure-check.sh`.
- **Time zones**: log files are named by PHP's date. `guard-logrotate.sh` leaves
  any file written in the last hour alone, so a different system time zone is
  harmless; the analyzer reads the newest files by its own date, so keep PHP and
  the system on the same time zone.
- **PHP 8.0+** is required. Below that `prepend.php` returns at once and the
  guard does nothing; it leaves one line (`php_too_old`) in `logs/guard-errors.log`, at most once an hour.

## The in-panel updater

- **PHP must be able to write the install.** On a host where the web server user cannot write the project files the Update page
  says so and refuses to start; update over SFTP instead.
- **The first ZIP update cannot detect files that upstream removed** (there is no earlier file list); they stay in place. After that
  every update records its file list (`updates/installed.json`) and removals work.
- **The recovery scripts come from the code that is running when you press Apply.** An install that has never used the updater has
  none; copy the first release over by hand once.
- **The health check is one synthetic request through the guard, not a test suite.** It catches broken code, a broken
  configuration and a broken rules / list / GeoIP load; it cannot tell that a new rule behaves differently from the old one. Watch
  the dashboard after an update, as after any change.
- **Allowed top-level folders and file types are a fixed list.** A release that adds a new top-level folder or a new file type needs
  the updater itself to be updated first (one manual copy).
- **A web recovery token that is lost is gone** (only its hash is stored); use the shell command `php <install-dir>/updates/rollback.php`.
- **IP feeds** are IPv4 only (IPv6 entries are dropped and counted). A feed is fetched by the panel / cron PHP, so the server must reach the provider over HTTPS; a host that
  resolves to a private address is refused on purpose. CDN ranges at most 100 in total (`cidrs4` limit), /8 or narrower. A provider that republishes a stub list triggers the
  50 % hold rather than an automatic change; a provider that is down leaves the last good entries in force (and so gets stale).
- **OPcache with `validate_timestamps=0`** keeps old code until PHP restarts; the updater calls `opcache_invalidate()` for every
  changed file, but a restart (or `opcache_reset()` from a web request) is the sure way. `scripts/` and `analyzer/` changes take effect
  at the next cron run.

## Panel users and roles

- **Per-username lockout can be used against a person.** Ten wrong passwords for one name, from any address, lock that name for the window (15 minutes); the same count
  applies to names that do not exist, so it reveals nothing, but someone who knows a name can keep that person out. The per-address and global limits stay as before.
- **Roles are three fixed ones.** There are no custom permissions. The operator role cannot run anything that is a POST, so *Replay* and the other test forms that submit
  data are administrator tools; the pure-read lookup boxes (GET) work for the operator.
- **A rollback to the previous panel version uses `panel/panel.config.php`'s password for the first account** (the panel never rewrites that file); accounts created in
  `users.json` do not exist for the old code.
- **Group-readable backups are not flagged**; `users.json` is mode 0600 and checked by the permission scan like the other secret files.
- **Read-only banners and disabled buttons are courtesy only.** The server refuses with 403; a script that posts directly gets 403 too.

