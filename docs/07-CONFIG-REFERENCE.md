# Configuration and operations reference

Every setting of `guard/config.php`, notes per platform, the honeypot, and the
day-to-day commands. For the first install see the Quick Start in the
[README](../README.md); for a step-by-step guide see [03-SETUP.md](03-SETUP.md).

## Requirements and install notes

PHP 8.0+ (no Composer, no extensions, no external dependencies). On older PHP
`prepend.php` returns at once, the host app runs unguarded and one line goes to
`logs/guard-errors.log`. Python 3.9+ for the analyzer. Redis is optional (any
version from 5; AUTH, ACL users, a db number, a unix socket and a key prefix are
all optional).

Keep the directory **outside the web root** (see [03-SETUP.md](03-SETUP.md),
"Layout": the panel is exposed by a symlink or an Alias). The shipped `.htaccess`
files deny everything by default as a safety net, and
`scripts/exposure-check.sh <BASE_URL> [panel-path|none]` verifies it over HTTP.

`auto_prepend_file` is preferred over `require` in a front controller: it runs
before any application code or page cache layer and needs zero host-app changes.

## Configuration table (`guard/config.php`)

**Where each setting lives.** Only these stay in `guard/config.php`, because the guard
needs them before it can start or because they are secrets: `secret`, `holdout_salt`,
`redis` (all of it), `log_dir`, `cookie_name`, `challenge.test_key`, and `challenge.trust_headers` (a rollback switch that weakens the challenge). Every other key below
can be changed in the admin panel (**Settings**, or **Config file** for the raw JSON). A
panel value overrides the file value key by key; **Reset to file value** removes it again.
See [09-ADMIN-PANEL.md](09-ADMIN-PANEL.md#where-each-setting-lives).

| key | meaning |
|-----|---------|
| `secret` | HMAC key for tokens and nonces. While it equals `CHANGE_ME` every enforce toggle is forced off (monitor only). |
| `cookie_name` | Token cookie name. |
| `token_ttl` | Token lifetime in seconds (default 7 days). |
| `nonce_ttl` | Challenge nonce lifetime in seconds. |
| `staff.ttl` | Staff bypass (2026.12.05): the lifetime in seconds of the `_gvs` cookie that `guard/integrations/opencart-staff.php` sets for a signed-in shop operator. Default 43200 (12 hours), range 300 to 604800. Panel: Settings -> Staff bypass. |
| `staff.secret` | Not a config key: the staff bypass key lives in `guard/staff.key.php` (created by the panel, never shown, protected from updates, git-ignored). *Rotate secret* (Settings -> Staff bypass) replaces it. See [04-CMS-INTEGRATION.md](04-CMS-INTEGRATION.md#staff-bypass-shop-operators-are-never-checked-on-the-storefront-20261205). |
| `enforce.block` | Serve 403 on hard-score GETs. Stage 1. |
| `enforce.challenge` | Serve the JS challenge to every token-less GET or HEAD, whatever headers it sends. Stage 2. |
| `enforce.ratelimit` | Serve 429 over the limits. Stage 3. |
| `hard_block_score` | Score at or above which a GET is a block candidate. |
| `limits.window` | Fixed counter window in seconds. |
| `limits.mint` | Tokens minted per IP (IPv6: per /64) per window (default 300; a carrier address is shared by many new visitors). Over it: 429 with `enforce.ratelimit`, logged `mint_limited` with `sh=1` otherwise. An allow-listed IP is never refused. |
| `limits.v6_mint_prefix` | The IPv6 network that shares one `limits.mint` counter and one CAPTCHA page budget (`captcha.ip_budget`): 64 (default), 56 or 48; anything else in `guard/config.php` counts as 64. Every other counter stays per /64, IPv4 is not affected. Trade-off: [06-KNOWN-LIMITS.md](06-KNOWN-LIMITS.md#what-a-challenge-can-and-cannot-stop). |
| `challenge.pow_bits` | Proof-of-work difficulty of the challenge, 0-24 in `guard/config.php` (default 16, 0 = off). The panel and access rules stop at 22 on purpose: above it an old phone takes too long; a file value of 23 or 24 still works. |
| `challenge.bind_ip` | Bind a nonce to the IP it was issued to (default true). |
| `challenge.observe_tokens` | Default false. True: while the guard lets a token-less **GET page view** through without serving its challenge (monitor mode, outside the challenge share), the response sets an **observe token** (level `o`): the same cookie (`cookie_name`, `HttpOnly`, `SameSite=Lax`, `Path=/`, `Secure` on https, lifetime `token_ttl`), a device id, no proof of work, no extra page, no redirect. Never on POST / HEAD, XHR or `fetch()` (X-Requested-With, a `Sec-Fetch-Mode` other than `navigate`), a request whose Accept has no `text/html`, an exempt path, a static file (by extension), a known crawler or link-preview fetcher (unless the crawler claim was refuted), the holdout, or with the secret unconfigured. Later requests carry `tok=o` and the device id: the device counters (`rd`, `rdh`, `rdd`) and the ml / reputation / classifier reads work as for a real token. An observe token **never** satisfies a challenge: the global challenge, an enforced Challenge / CAPTCHA rule and a temporary override still serve the real page. A visitor that solves a real challenge keeps the device id (when Redis confirmed the nonce claim). Panel: Settings -> Tokens and challenge behaviour. Switched off, existing observe cookies are ignored at once (`tok=b`, as in 2026.11.42). |
| `challenge.pct` | The **challenge share**, 0-100 (default 100). While `enforce.challenge` is on, the guard's own challenge (the built-in challenge of a token-less request and the headless escalation to a CAPTCHA, `captcha.escalate_score`) is served only to this percentage of visitors; the others are let through and logged as monitor-only with `SH_CANARY` (on the dashboard: unverified, not a bot and not "would act", unless another signal is on the row; 2026.12.01). A visitor is its device id when it holds a token (real or observe), else its address + a hash of its User-Agent; the side is a keyed hash (a key derived from `secret`), so it is stable. Enforced Challenge / CAPTCHA rules, IP lists and temporary overrides always apply to 100 %. Panel: Settings -> Enforcement -> Challenge share (%). A rollout tool, not protection (docs/06). |
| `challenge.ignored_max` / `challenge.ignored_window` | The **ignored check** (2026.12.04). Default `0` / `3600`: off. With `ignored_max` above 0, every gated **page navigation without a valid token** (GET, `Accept: text/html`, not XHR / `fetch()`; an observe token counts as no token) adds one to a counter per address network + User-Agent hash (Redis key `chi:<md5>`, a fixed window of `ignored_window` seconds, 60-86400, starting with the first count). A token issued for that address + User-Agent (a solved proof of work or CAPTCHA) deletes the counter. When a request finds the counter already at `ignored_max` (so request N+1 onwards) and no enforced rule, override or headless escalation decides first, it is sent to a **CAPTCHA** with reason `CHAL_IGNORED` while `enforce.challenge` is on, the visitor is inside the challenge share (`challenge.pct`) and the image can be drawn; otherwise the row only carries `SH_CHAL_IGNORED`. Both count as a bot on the dashboard (`analyzer/wouldact.py`, `panel/monitor.php`). The CAPTCHA counts against `captcha.ip_budget`, so a client that keeps ignoring it gets a 429 (`CAPT_BUDGET`). Another User-Agent on the same address has its own counter. With `ignored_max` at 0 nothing is read, counted or logged. Suggested value: 30. Panel: Settings -> Enforcement, next to the challenge share. |
| `challenge.app_status` | 2026.12.45. `test` (default), `200` or `503`: the HTTP status of the browser check page and the CAPTCHA page for a page view inside an Android app, that is, one whose `X-Requested-With` is present and not `XMLHttpRequest`. `test` gives 200 to one half and 503 to the other, chosen by a keyed hash of the address (IPv6: its /64) and the User-Agent, so a visitor stays in one half. The page, the checks and the no-store headers are the same. Everybody else, and whoever uses a name of `known_bots` or `preview_bots`, always gets 503. The table on the page *CAPTCHA types* compares the halves ([09](09-ADMIN-PANEL.md)). |
| `captcha.score` / `captcha.score_mode` | The **score CAPTCHA** (2026.12.11). Default `0` / `log`: off. `score` is 0-100; `score_mode` is `log` (the default) or `enforce`. With `score` above 0, a gated **page navigation** (a GET that asks for HTML, `Accept: text/html`, and is not XHR / `fetch()`) whose **effective score** (`gv_effective_score`: the static score plus reputation, `ml` and `clf` only while their `signals.*` switch is on) reaches `score`, and that the guard is about to **allow** or send to its **JS challenge**, is sent to a **CAPTCHA** with reason `CAPT_SCORE` while `score_mode` is `enforce`. In `log` mode, and for the control group (`holdout_pct`), the row only carries `SH_CAPT_SCORE` and the visitor sees no change. Never applies to: a request that already carries a CAPTCHA-level token (`tl` = `c`), a request served a 403 or 429 (the score block with `enforce.block`, a deny, the rate limit), a known crawler still holding its pass (verified, or not yet verified; one that lost it, `BOT_FAKE`, `BOT_UNVERIFIED`, `BOT_ASN_UNKNOWN` or `BOT_RANGES_MISSING`, is judged like anyone), a request let through by an allow list, the staff bypass (`STAFF`), an exempt path or a temporary Allow decision (those return before the decision step), or when the image cannot be drawn (no GD). It does not depend on `enforce.challenge` or `challenge.pct`: `score_mode` is its switch. The CAPTCHA counts against `captcha.ip_budget`, so a client over it gets a 429 (`CAPT_BUDGET`). `CAPT_SCORE` counts as a bot on the dashboard, `SH_CAPT_SCORE` as a bot and as "would be stopped" (`analyzer/wouldact.py`, `panel/monitor.php`). Log mode adds no Redis work; `enforce` reads the per-IP CAPTCHA counter in the same pipeline. Without a `secret` the mode is forced to `log`. What-if (`panel/replay.php`) and `analyzer/replay.py` (`--set captcha.score=N`) show, per proposed decision, how many rows it would send to the CAPTCHA. Panel: Settings -> Enforcement, next to "CAPTCHA after N unsolved browser checks". |
| `challenge.trust_headers` | Default false. `true` restores the old rule (only a GET that asks for HTML is challenged), which any client walks past by not sending `Accept: text/html`. A rollback switch, file-only. |
| `limits.device` / `ip_ua` / `ip` / `bot` | Requests per window per device token, per IP+UA pair, per IP, per known bot. The IP limit is deliberately generous. |
| `limits.device_hour` / `device_day` | Requests per device token per hour (400) and per day (1500), fixed windows. They catch the client that paces itself under `limits.device` and keeps changing address: the count follows the token, not the IP. Over either: 429 with `enforce.ratelimit`, otherwise logged with `sh=1` and `DEV_HOUR` / `DEV_DAY` in `rs`. Exempt your admin path before enforcing. |
| `limits.preview` | Requests per `preview_bots` name per window, **site-wide** (default 20). |
| `limits.bot_unverified` | Requests per `known_bots` name per window, **site-wide**, from addresses the verifier has not confirmed (default 300). Past it an unverified claim is handled like any client. A verified crawler (`botok`) is outside it, so `analyzer-cron.sh verify` must be running. |
| `challenge.gate_post` | Default false: a token-less POST is served and logged as a shadow challenge (`act=challenge, sh=1, m=POST`). True: it is challenged like a GET. Turn it on once the shadow rows show only endpoints you have exempted. |
| `allowance.mode` | 2026.12.42. The [reading allowance](17-AUTOPILOT.md#the-reading-allowance-20261242): `off`, `preview` (default; the guard does nothing, the panel shows what it would do) or `on`. |
| `allowance.free_products` / `free_listings` | 2026.12.43. The free part at most, product pages (60) and listing pages (0). The smaller of this and the measured number counts; 0 = no cap. The first one also caps Autopilot's limit for heavy readers: this many product pages a day, seven times as many a week. Read by the panel's job, which publishes the result. |
| `allowance.buy1` / `buy2` / `buy3` | Different product pages, and as many listing pages, that the first, second and third solve of a day buy: 60, 50, 40 (0 to 10000). 0 ends the list. |
| `allowance.watcher_products` / `watcher_listings` | All the product and listing pages a price watcher gets in a day (10, 10). |
| `allowance.pool` | How many free parts the devices that are new today share at a home or office address where visits overlap (5; 1 to 100). Then a new device starts with a CAPTCHA; nobody is stopped for it. |
| `allowance.listing_sections` | First parts of the addresses that list products, besides the category section and OpenCart's routes (`category`, `search`, `manufacturer`, `brand`, `special`, `latest` ...; at most 40). |
| `panel.product_section`, `panel.category_section` | First part of the product and category addresses. Read by the guard too since 2026.12.42, for the reading allowance. |
| `strings.al_*` | The texts of its two pages: `al_title`, `al_text`, `al_contact` (empty = not shown), `al_home`, `al_wait_title`, `al_wait`, `al_again`. |
| `exempt_params_paths` | The exact paths on which `exempt_params` count (default `/` and `/index.php`). On any other path the parameter is something the client added and exempts nothing. |
| `honeypot_path` | Hidden path that must 404 today. A hit marks the IP for 7 days. |
| `exempt_paths` | URI prefixes the guard skips entirely. |
| `exempt_params` | `param => array of value prefixes` the guard skips, e.g. `'route' => array('payment/')`. |
| `known_bots` | Lowercase UA substrings allowed through under their own bucket. Ships with Applebot and the Google and Bing crawler families (Googlebot, AdsBot, Mediapartners, InspectionTool, StoreBot, GoogleOther, Bingbot, AdIdxBot, BingPreview). Each needs a `bot_suffixes` entry so the claim is verified by reverse DNS out of band (or a `bot_asns` or `bot_ranges` entry). Without any of them the verdict stays unknown and anybody who writes the name gets the pass; Settings warns about it (2026.12.40). At most 64 names (20 before 2026.12.14), enough for the shipped list plus the `bot_ranges` crawlers. |
| `preview_bots` | Lowercase UA substrings of link-preview fetchers (Telegram, WhatsApp, Facebook, X, LinkedIn). They cannot solve a challenge and cannot be verified, so they pass only inside `limits.preview`, a budget shared by every address using that name; past it they are handled like any other client. No Redis, no pass. Logged as `allow_preview`. At most 64 names. A name that is also in `known_bots` (`facebookexternalhit`) gets the crawler pass when its network check (`bot_asns` / `bot_ranges`) passes, and is a link preview when it fails or cannot run: never `BOT_FAKE` (2026.12.15). |
| `cdn_ranges` | IPv4 CIDRs. `X-Forwarded-For` is trusted only when `REMOTE_ADDR` is inside one, and then only its last entry. |
| `cdn_ranges_feed` | IPv4 CIDRs (/8 to /32, at most 100) written by IP feeds whose destination is "Trusted CDN ranges" (panel: IP lists -> Feeds). The guard trusts `cdn_ranges` plus this list; a feed never edits `cdn_ranges`. Overlay key, normally not edited by hand. |
| `analyzer.interval_feeds` | Expected minutes between runs of the `feeds` job (default 1440; the dashboard calls it late after twice this). |
| `redis` | One block shared by guard, panel and analyzer: `host`, `port`, `socket` (unix path, wins over host/port), `username`, `password` (empty = no AUTH sent), `db` (0 = no SELECT), `prefix` (key namespace, `[A-Za-z0-9_.:-]{0,32}`, empty = legacy key names), `timeout` (0.05 s), `breaker_ttl` (seconds to skip Redis after a failure, 0 = off). File-only: never in the panel overlay, never displayed, stripped from `config-dump.php`. |
| `log_dir` | JSONL destination. |
| `strings` | `lang`, `dir`, `title`, `sub`, `noscript`, `failed`, `retry` — the only user-facing text; translate here, the code stays English. |
| `signals.reputation` | Phase 2. Add `gv:rep:{dev}` to the score. Default off (shadow). |
| `signals.ml` | Phase 2. Add the scaled `gv:ml:{dev}` anomaly level to the score. Default off (shadow). |
| `ml_weight` | Phase 2. Multiplier turning an anomaly level of 0..100 into a score contribution. Default 0.4. |
| `bot_suffixes` | Phase 2. Reverse-DNS suffixes per known bot. Consumed by the Python verifier; kept here as one source of truth. At most 64 bots of at most 20 suffixes each (30 and 10 before 2026.12.14). |
| `analyzer.clf_min_human_ids`, `analyzer.clf_min_bot_ids`, `analyzer.clf_max_identity_share` | The classifier's identity gates (2026.11.44; defaults 300, 50, 0.10). A candidate below any of them, or below 2 bot label sources, or below `clf_target_precision` on its test identities, is **not eligible**: it cannot be promoted and `signals.clf` cannot be switched on in the panel. Identities are device ids, else addresses. Settings -> Analyzer. |
| `analyzer.clf_tf_min_bot_ids`, `analyzer.clf_tf_min_human_ids`, `analyzer.clf_tf_min_recall`, `analyzer.clf_test_min_recall`, `analyzer.clf_replay_max_human_ids`, `analyzer.clf_replay_min_added` | The classifier's 2026.12.19 promotion gates (defaults 20, 200, 0.30, 0.30, 0, 1). A candidate is eligible only if it catches bots the current protection misses without making any labelled human stricter: precision on the later identities of the time-forward check >= `clf_target_precision` (0.98), measured only when those hold at least `clf_tf_min_bot_ids` bot and `clf_tf_min_human_ids` human identities (fewer: "not enough data", not eligible); recall on them >= `clf_tf_min_recall`; recall on the test identities >= `clf_test_min_recall`; in the 7-day simulation at most `clf_replay_max_human_ids` human-labelled identities made stricter, and at least `clf_replay_min_added` bot-labelled decisions newly made stricter or flagged identities nothing stops now. Panel keys: written to `guard/config.local.json` by Settings -> Analyzer (ranges 1-100000, 1-1000000, 0.01-1, 0.01-1, 0-1000, 1-100000) and handed to the analyzer by `scripts/config-dump.php`; the guard ignores them (`panel/panel_keys.php`). The analyzer's own config file takes them too; the panel's value wins. See analyzer/README.md, "Gates: eligible or not". |
| `analyzer.clf_min_requests` | 2026.12.31. Default 5 (2 to 1000). The bot classifier learns from and scores only sessions with at least this many requests of the client's own (check page and CAPTCHA answers, a page's background calls and honeypot hits do not count). Shorter visits are left to rules and alerts. Takes effect with the next training. Settings -> Analyzer. |
| `clf_max_campaign_share` | 2026.12.31. Analyzer config file only. Default 0.25. The largest share of a class (bot or human identities) one campaign may hold in training and testing; with fewer than four campaigns each may hold its equal part. |
| `analyzer.main_country` | The site's main country, two capital letters (2026.12.32; a panel setting, Settings -> Analyzer). Default empty = **automatic**: the country that brings the most different small networks (IPv4 /24, IPv6 /48) on a typical day of the last 7, counting served page views only, never User-Agents or basket requests. A browser spread over the networks of another country can raise a group alert and is never labelled human; the main country is not treated that way. When set, the panel and the analyzer always use it. The automatic choice can be moved by someone who sends more networks than your own visitors on most days of a week (or in a one-day burst on an index one day old). The analyzer config file's `main_country` is ignored (with a nightly warning). |
| `analyzer.purchase_routes` | Routes that prove a placed order, for the classifier's human label source `purchased` (2026.12.09; a panel setting since 2026.12.12, Settings -> Analyzer, one pattern per line, at most 20). Default `checkout/success`, `newcheckout/success`, `payment/*/callback`: the order success pages, which every order reaches whatever it was paid with, and the page a payment gateway returns the customer to. `*` is one whole route segment; a pattern of `*` only, a `*` inside a segment, white space and `? & = #` are refused. A row matches by its `?route=`, its `_route_` or its path (SEO URLs), on a page navigation only. A success route (any pattern not under `payment/`) counts only after a checkout step of the same identity earlier in the label window (a `checkout/...`, `newcheckout/...` or `payment/...` request, exempt rows included): OpenCart renders the success page without an order. A gateway return under `payment/` counts on its own. Only requests the shop answered count, and the basket (`checkout/cart*`, `cart/add`) is no checkout step (2026.12.32); a served `checkout/checkout` followed by the success page can still be faked. Never list cart or checkout-form routes. Stored percent-decoded and without outer slashes. The analyzer config file's `purchase_routes` is ignored (with a nightly warning). |
| `analyzer.interval_verify`, `_worker`, `_snapshot`, `_nightly`, `_logrotate`, `_train`, `_train_clf`, `_geo`, `_report` | Expected run interval of each background job in minutes (defaults 10, 1, 15, 1440, 1440, 10080, 10080, 43200, 10080). Read by the panel's job health only: a job is late after twice its interval. Settings -> Analyzer. |
| `geo.upload_max_mb` | Default 32 (1 to 2048). The largest source file the GeoIP page uploads from the browser; a bigger file is refused in the browser with the "copy it over SFTP" hint. Never above PHP's own limit. Settings -> GeoIP. |
| `geo.log` | Default false. Add the country (`cc`) and, when `geo/asn.bin` exists, the AS number (`asn`) to every log row. Without it the lookup only runs for a rule that needs it. Settings -> GeoIP. |
| `capture_outcomes` | Phase 4. Record what the application did with each allowed request as a second tiny log line. Default off. |

## Access rules file (`guard/rules.json`)

Not part of `config.php`: written by the panel (Rules page), read by the guard on every request.
`GV_RULES` (environment) points the guard at another file (tests). Missing, empty or invalid = no rules.

| Field | Meaning |
|---|---|
| `id` | Short generated id (`^[a-z0-9][a-z0-9-]{2,15}$`), used in logs as `RULE:<id>`. |
| `name`, `note` | Text, 80 / 300 chars. |
| `enabled` | Bool. |
| `mode` | `enforce` or `monitor` (monitor only logs `SH_RULE:<id>`). |
| `action` | `block` (403), `challenge`, or `log`. |
| `priority` | 1-100000, lowest first, first match wins. |
| `skip_verified_bots` | Default true: a verified crawler is not touched. |
| `ua` | `{op: include|exclude, type: exact|contains|prefix|regex, values: [...]}` or null. `<empty>` = missing/blank UA. |
| `path` | `{op, type: "prefix", values: ["/x", ...]}` on the raw path, or null. |
| `expires_at` | Unix time, 0 = never. |
| `pow_bits` | 0 (global) or 12-22 for this rule's challenge. |
| `country` | `{op, type: "code", values: ["IR", "US", ...]}` ISO 3166 alpha-2, upper case, or null. Needs `geo/country.bin`. |
| `asn` | `{op, type: "number", values: ["13335", ...]}` AS numbers as decimal strings (1-4294967295, no `AS` prefix), or null. Needs `geo/asn.bin`. |

`guard/rules.cache.php` is generated by the panel from this file on every save (enabled rules only, compiled patterns); do not edit it, it is gitignored and web-protected like the rest of `guard/`.

At least one of `ua` / `path` / `country` / `asn`. An unknown country or ASN matches neither `include` nor `exclude`. Limits: 200 rules, 50 values per condition, 300 chars per value.
Conditions of one rule are AND-ed.

## Job status files (written by the cron wrappers)

| File | Meaning |
|---|---|
| `analyzer/.jobstatus-<mode>.json` | Latest state of a job: status, last start / end / success / failure, exit code, duration, skipped-by-lock count, last error, warnings, result. Modes: `verify nightly train train-clf snapshot worker report geo logrotate`. |
| `analyzer/.jobstate-<mode>` | Numbers that survive runs (last success / failure, skip count, runs, failures). |
| `analyzer/.cron-check.json` | The last crontab check (`scripts/cron-check.sh --json`), refreshed by every cron run at most every 10 minutes. |
| `logs/jobs.log`, `logs/jobs-errors.log` | One JSON line per run; the captured stderr (64 KiB cap, redacted) of a failed run. Rotated and expired like the guard logs. |
| `panel/jobs-seen.json` | Failures an operator marked as seen (panel-written). |

Environment (tests and unusual installs): `GV_JOBSTATUS_DIR` (status files, default `analyzer/`), `GV_JOBLOG_DIR` (default the
configured `log_dir`), `GV_LOCK_DIR` (lock files, default `analyzer/`), `GV_MIN_FREE_MB` (logrotate's disk floor override), `GV_ANALYZER_DIR` (the analyzer directory the panel reads: `snapshot.json`,
the log store, `ground-truth.txt` and, without `GV_JOBSTATUS_DIR`, the status files; default `analyzer/`; the test suites point it at a
temporary directory).

## GeoIP files (`geo/`)

Web-protected like `guard/`. `GV_GEO_DIR` (environment) points the guard and the analyzer at another directory (tests).

| File | Written by | Meaning |
|---|---|---|
| `*.mmdb`, `*.dat` | you (panel upload or SFTP) | Sources: MaxMind DB (GeoLite2 / DB-IP Lite / IPinfo Lite) and V2Ray/Xray `geoip.dat`. |
| `country.bin`, `asn.bin` | `analyzer/geo.py` | Compiled range files the guard searches. `.prev` = the file they replaced (rollback). |
| `geo-status.json` | `analyzer/geo.py` | Last compile: sources, used / unused, ignored `geoip.dat` tags, errors, country list. Read by the panel. |
| `known.json` | you (optional) | `{"country": {"1.1.1.1": "AU"}, "asn": {"1.1.1.1": 13335}}`: addresses that must resolve this way, or the new table is not swapped in. |

Compile: panel -> GeoIP -> **Compile now** (job `geo_compile`) or `scripts/analyzer-cron.sh geo`. Environment knobs for the compile:
`GV_GEO_MIN_RANGES` (default 1000, the smallest table that is accepted; for tests).

## Image CAPTCHA (`captcha.*`, `strings.cap_*`)

All keys are panel-tunable (Settings -> CAPTCHA, overlay keys). A level 1-5 preset sets the values below; every value can be overridden
(`auto` / `0` = take it from the level). The panel validates every value and refuses an out-of-range one (never clamps).

| Key | Default | Meaning |
|---|---|---|
| `captcha.mode` | classic | `classic`: exactly the behaviour of 2026.12.28, except that since 2026.12.43 a request that is no page view gets `CAPT_NEEDED` for the full address of a product or listing page under a CAPTCHA. `strong` (2026.12.29): the pass is short, small and bound to one User-Agent and network, requests that are not pages get `CAPT_NEEDED` (403) instead of passing, one attempt per picture, the automation check below, and the puzzle of `captcha.type`. Forced to `classic` while `secret` is unset. Everything from `type` to `w_no_signals` applies only in `strong`. |
| `captcha.type` | shapes | `shapes`: tap 4 shapes in the order of the strip (5 for a group over `group_solves`). `text`: 6 typed letters and digits (7 for such a group), with the drawing of classic level 3 and overlap `yes`; `level`, `length`, `charset`, `warp`, `noise` and `overlap` do not apply. |
| `captcha.pass_ttl` | 21600 | 300-604800 s a solved CAPTCHA counts. Then the token counts as a browser check (level p) and the normal flow goes on. CAPTCHA tokens issued before strong mode count as level p. |
| `captcha.pass_pages` | 100 | Page views one pass allows (1-100000); other requests (XHR, JSON) five times as many. Counted in Redis. |
| `captcha.reject_score` / `reject_mode` | 40 / log | An answer whose headless score (the weights below) reaches the limit: `log` accepts it and marks `SH_CAPT_AUTOMATED`; `enforce` answers like a wrong answer (`CAPT_AUTOMATED`, `cap` = `auto`). One weak signal alone never reaches it; 0 = off. |
| `captcha.pow_bits` | 19 | Proof of work (0-22), computed in a Web Worker while the visitor solves; a rule's own `pow_bits` replaces it. |
| `captcha.group_solves` | 30 | Solved CAPTCHAs per exact User-Agent + network per hour above which the group gets one more target and 2 more bits, and the panel shows the alert *CAPTCHA solved at scale*. Nothing is blocked. 0 = off. |
| `captcha.w_untrusted` 30, `w_no_pointer` 20, `w_fast_taps` 20, `w_too_quick` 25, `w_no_signals` 20 | | Weights of the puzzle's own signals: events a script fired, taps with no pointer or touch before them, two taps under 60 ms apart, an answer faster than a person (server clock), no signals at all. |
| `strings.sc_dir`, `sc_title`, `sc_sub`, `sc_sub_text`, `sc_label`, `sc_order`, `sc_board`, `sc_submit`, `sc_undo`, `sc_new`, `sc_keys`, `sc_wait`, `sc_wrong`, `sc_failed`, `sc_expired`, `sc_nocookie`, `sc_help` | Persian, `rtl`; `sc_help` empty | The strong-mode page texts. `sc_help` is an optional support message for people who cannot solve it; since 2026.12.46 it is on every CAPTCHA page (classic and the outside services too) and on the page over `captcha.ip_budget`. |
| `captcha.level` | 2 | Preset: 1 = 4 digits, low distortion, few lines, no overlap, 180 s; 2 = 5 digits, low, few, no, 150 s; 3 = 5 digits, medium, medium, slight, 120 s; 4 = 6 letters+digits, high, many, yes, 90 s; 5 = 7 letters+digits, high, many, yes, 60 s. |
| `captcha.length` | 0 | 3-8 characters; 0 = the level's. |
| `captcha.charset` | auto | `digits`, `alnum` (capitals and digits without look-alikes) or `auto`. Answers are case-insensitive; Persian / Arabic-Indic digits are accepted. |
| `captcha.warp` / `noise` / `overlap` | auto | `low` / `medium` / `high`, `few` / `medium` / `many`, `no` / `slight` / `yes`, or `auto`. |
| `captcha.time_limit` | 0 | 20-900 s; 0 = the level's. Part of the signed nonce. |
| `captcha.max_attempts` | 3 | Answers one image accepts (counted in Redis). |
| `captcha.ip_budget` / `ip_window` | 10 / 900 | CAPTCHA pages per address (IPv6 /64, or `limits.v6_mint_prefix`) per window (s). Over it: 429, no CAPTCHA and no key written. A page view gets a page in the visitor's language with the time left (also in `Retry-After`) and `strings.sc_help`; everything else a short text and `Retry-After: 60`. |
| `captcha.require_pow` | true | The proof of work (`challenge.pow_bits`, or the rule's `pow_bits`) is still required with the CAPTCHA. |
| `captcha.escalate_score` | 0 | 0 = off. A proof of work whose headless score reaches it gets a CAPTCHA instead of a token (only while `enforce.challenge` is on). The client (ip + UA) stays escalated for 10 minutes by a Redis flag AND a cookie. |
| `captcha.device_budget` | false | CAPTCHA instead of the hourly / daily device 429; a CAPTCHA-level token is waived from those two budgets. While the reading allowance is on, each solve lifts them by one more hour's (day's) worth, three times a day. |
| `captcha.score` / `score_mode` | 0 / log | The score CAPTCHA (2026.12.11): a CAPTCHA for a page navigation whose effective score reaches `score` (0 = off); `log` only marks the rows (`SH_CAPT_SCORE`), `enforce` serves it (`CAPT_SCORE`). Full description in the Enforcement table above. |
| `captcha.w_webdriver` 40, `w_ua_headless` 40, `w_ua_mismatch` 25, `w_no_languages` 15, `w_no_chrome` 20, `w_no_plugins` 10, `w_webgl_soft` 15, `w_screen_zero` 20, `w_notification` 15, `w_too_fast` 20, `w_no_input` 20, `w_ua_spoof` 25 | | Weight (0-100) of each headless signal; 0 switches it off. |
| `strings.cap_title`, `cap_sub`, `cap_label`, `cap_submit`, `cap_new`, `cap_wrong`, `cap_failed`, `cap_expired` | English / Persian defaults | The CAPTCHA page texts (escaped, any language, RTL follows `strings.dir`). |

Several types (2026.12.39; the first two rows are set on the page *CAPTCHA types*):

| Key | Default | Meaning |
|---|---|---|
| `captcha.on_classic`, `on_shapes`, `on_text`, `on_arcaptcha`, `on_turnstile`, `on_recaptcha` | false | Types in use besides the default. A service counts only when its keys passed the test. |
| `captcha.default` | empty | An outside service as the default; empty = the built-in type of `captcha.mode` and `captcha.type`. |
| `panel.captcha_order` | empty | The order in which a client that solved a type and carried on gets the next one (2026.12.40): type names with commas. Empty = `shapes,text,turnstile,arcaptcha,recaptcha,classic`. Read by the panel only. |
| `panel.query_rows` | 300 | Rows kept of each query under System -> Export -> Queries (10 to 5000; docs/09). Read by the panel only. |
| `captcha.fallback_ttl` / `fallback_pages` / `fallback_max` | 900 / 10 / 20 | The pass of a browser that says a service does not load: seconds, page views, and how many such passes one address, and one device, gets in an hour. |
| `captcha.ext_pause` | 5 | Minutes a service that does not work is left alone. |
| `captcha.ext_calls` | 5 | Calls to outside services at the same time. |
| `strings.ex_sub`, `ex_loading`, `ex_other`, `ex_switch`, `ex_later_title`, `ex_later`, `ex_retry` | Persian texts | The page with an outside service, and "try again later". |

Keys: `guard/captcha.keys.php` (`GV_CAPTCHA_KEYS` in tests), written by the panel. Rule fields: `captcha_type`, `captcha_else` (`shapes`, `text` or `later`; empty = the built-in puzzle of the settings).

Rule action: `captcha` (rules cache like the others). Files: `guard/captcha-font.ttf` + `guard/captcha-font.LICENSE.txt` (DejaVu Sans Mono Bold, free
Bitstream Vera / public-domain licence). Test knob: `GV_CAPTCHA_NO_GD=1` makes the guard behave as if GD were missing.

Redis keys (prefixed): `cpi:<ip net>` pages per window, `ca:<nonce id>` attempts at a nonce, `nonce:<id>` the usual single-use claim, `cesc:<md5(ip net|UA hash)>`
the escalation flag (600 s, deleted when a level-c token is issued). Strong mode adds `pp:<pass>` / `po:<pass>` (page views and other requests of a
pass, `pass_ttl`), `cs:<group>` (solves per hour) and `capscale:<group>` (a group over the limit, 1 hour, read by the panel).
`pow_bits` of 20 or more on a CAPTCHA (also what a CAPTCHA served while Redis is down gets) means the proof of work is bound to the typed answer and solved at submit.
Log row keys (only when they apply): `cap` = `show | ok | wrong | fail | exp | inv | esc | auto`, `ct` seconds a solved CAPTCHA took, `tl` = `c` for a request that
carried a CAPTCHA-level token, `hs` the headless score, `hf` the letters of the signals that fired. Reasons: `CAPT_BUDGET`, `CAPT_ESC`, `SH_CAPT_ESC`, `CHAL_IGNORED`, `SH_CHAL_IGNORED` (`challenge.ignored_max`), `CAPT_SCORE`, `SH_CAPT_SCORE` (`captcha.score`), `CAPT_DEGRADED` (the CAPTCHA was served while Redis was down, with a 20-bit answer-bound proof), and in strong mode `CAPT_NEEDED`, `CAPT_AUTOMATED`, `SH_CAPT_AUTOMATED`.
Token cookie: in strong mode a pass is `device.issued.s.ua-hash.network-hash.signature` (level c while young, from the same User-Agent and network,
and within its page budget; otherwise level p). Else `device.issued.signature` (level p), `device.issued.c.signature` (level c) or `device.issued.o.signature` (level o, an observe token: `challenge.observe_tokens`).
Log row keys of 2026.11.43: `tok` = `o` for a request that carried an observe token (with its `dev`); `ot` = `1` on the row of a response that SET a new observe token
(the row itself keeps the token state the request came with). Reason `SH_CANARY`: outside the challenge share (`challenge.pct`). Escalation flag cookie: `<cookie_name>c` (signed expiry).
Log row keys of 2026.12.45, only on a request with an `X-Requested-With` other than `XMLHttpRequest`: `app` = the app's package name (letters, digits, dot, underscore, 64 at most; whatever the client sent), `hst` = `200` or `503`, the status its check
page or CAPTCHA page was sent with. Mark lines of such a page: `{"o":1,"act":"app_js"|"app_nojs","ts":...,"of":<rid of the page>,"ip":...,"uah":...,"app":...}`; no decision lines. Redis: `am:<kind>:<rid>` (this mark was written, 12 min) and `amc:<md5(ip net|UA hash)>` (at most 30 marks in 10 min).

## IP list files (`lists/`)

Web-protected like `guard/` and `geo/` (`lists/.htaccess`; `scripts/exposure-check.sh` probes it). `GV_LISTS_DIR` (environment)
points the guard, the panel and the analyzer at another directory (tests). No overlay key: everything the operator changes
is a list on the IP lists page.

| File | Written by | Meaning |
|---|---|---|
| `lists.json` | the panel | `own` (the server's own addresses the panel saw, 16 at most: block entries covering them are dropped by the compile) and the lists: `id` (log name, `[a-z0-9-]`, 24 at most), `idx` (the number in the compiled value, never reused), `name`, `type` (`allow` / `block`), `enabled`, `mode` (`enforce` / `monitor`), `force`, `note`, audit fields. 50 lists at most. |
| `<id>.txt` | the panel (or SFTP) | The source of one list: one IPv4 / IPv6 address or CIDR per line. `#` starts a comment, blank lines, CRLF and a BOM are fine, a CSV reads its first column. The panel stores the accepted entries in canonical form. 16 MiB and 300 000 lines at most per list. |
| `allow.bin`, `block.bin` | the panel (small) or `analyzer/iplist.py` (job `iplist_compile`) | Compiled range files (kind 3) from every enabled list of that type. Deleted when no enabled list of the type has entries. `.prev` = the file replaced (rollback). |
| `lists-status.json` | the compiler | Last compile: time, who ran it (`php` / `python`), `ok`, errors, per type the build time / range counts / sha256 / list ids, per list the counts (`entries` kept, `v4` / `v6` ranges, `addresses` (IPv4), `invalid` lines with `invalid_samples`, `dropped` per reason `all` / `allow_wide` / `wide` / `protected`, `dropped_n`, `dropped_huge` (allow entries wider than /8) and `dropped_samples`, 10 samples at most each). |
| `.pending-<token>.txt` | the panel | A text waiting for the operator's confirmation of invalid lines; removed on save or after a day. |
| `.compile.lock`, `.meta.lock` | the panel / the compiler | Locks. |

Safety caps applied by every compile (panel and worker): `0.0.0.0/0` / `::/0` always dropped; allow wider than /16 or /32 dropped; block wider
than /8 or /32 dropped; block covering private / loopback / link-local space or `own` dropped. `force` keeps all but `0/0`.

Log reasons: `IPL_ALLOW:<id>`, `IPL_BLOCK:<id>`, and `SH_IPL_ALLOW:<id>` / `SH_IPL_BLOCK:<id>` for a monitor list.
Job type: `iplist_compile` (no parameters). Audit event: `iplist` (create, edit, toggle, delete, rollback, with before / after).

## Platform notes

- **WordPress**: `auto_prepend_file` recommended. Typical exemptions:
  `/wp-cron.php`, `/xmlrpc.php`, and `/wp-json/` when headless clients exist.
  `admin-ajax.php` POSTs are safe by default: a POST is only challenged when `challenge.gate_post` is on.
- **OpenCart**: `auto_prepend_file`, or the top of the catalog `index.php`.
  Typical exemptions via query param: `'route' => array('payment/', 'api/')`.

**Before enabling `enforce.challenge`, exempt every server-to-server endpoint** —
payment gateway callbacks, webhooks, cron URLs, feeds and REST endpoints. Every
GET (and HEAD) is challenged, whatever `Accept` or `X-Requested-With` it
carries: those headers are chosen by the client, so they cannot decide who is
let through. A POST is only challenged when `challenge.gate_post` is on. A
browser's own XHR and `fetch()` calls carry the token cookie and are unaffected;
a server-to-server GET has no cookie and must be exempted.

## Honeypot

Two one-line additions to the host site. In `robots.txt`:

```
Disallow: /old-archive
```

And in the site template:

```html
<a href="/old-archive" rel="nofollow" tabindex="-1" aria-hidden="true" style="position: absolute;left: 0;top: 0;width: 1px;height: 1px;overflow: hidden;clip-path: inset(50%); white-space: nowrap;">archive</a>
```

Real users never see it; a client that follows it is labelled for 7 days.

## Log rotation

`scripts/guard-logrotate.sh` compresses finished days (`gzip -6`, roughly a tenth of the size),
deletes archives older than `log_retention_days` (60 unless set; the `config.php` of a **new** install sets 30, an existing one keeps what it has) and, when `log_max_mb` is
set, deletes the oldest archives until all log files fit under it. It reads these from the
effective config (`guard/config.php` plus the panel), so changes in **Settings → Log
storage** apply on its next run. Install it once (as the account user):

```
PATH=/usr/local/bin:/usr/bin:/bin
10 3 * * * bash /full/path/bot-guard/scripts/guard-logrotate.sh >/dev/null 2>&1
```

(The `PATH` line is the first line of the crontab: cron's own `PATH` may find a `php` that is not the command line build.)

If `php` is not on cron's PATH, put `GV_PHP=/full/path/to/php` at the top of the crontab;
without PHP the script uses the defaults (60 days, no cap). Each run writes
`logs/.last-rotate`; the dashboard card **Log storage** warns when rotation never ran or
is more than two days old.

**What counts as a finished day.** The guard names its file by *PHP's* date and cron runs in the *shell's* time zone, and the two can
differ (and the command-line PHP may read another `php.ini` than the web server). The script therefore does not use the clock to decide
what is "today": the file with the **newest date in its name is the live one**, every older day is finished, and a finished day is
compressed once it has been idle for `GV_MIN_IDLE_MINUTES` (default 10; a request in flight at midnight). A day is compressed at the
first run after it is finished. The archive is written as `guard-<day>.jsonl.gz.tmp`, verified with `gzip -t`, renamed, and only then
is the plain file removed, so an interruption never leaves a day in two copies the analyzer would count twice; a day that was archived
and then written to again is merged into one archive. The work runs under `nice -n 19` and `ionice -c3` when they exist (recorded as
`lowprio` in the job status). Every skipped or failed day is reported with its reason in the run's output, the job status and
`logs/.last-rotate`.

| Setting | Default | Effect |
|---|---|---|
| `log_skip_paths` | none | Path prefixes never written to the log (e.g. `/gv-admin/`). The guard still checks them; `exempt_paths` is what skips the checks, and those requests are still logged as `exempt`. |
| `panel_data_dir` | `''` = `<install>/data/panel` | Where the panel keeps `users.json`, `audit.jsonl`, `jobs-seen.json` and the sign-in counters. File only (`config.php`), never the panel. Must be outside any web-served directory. Migrated automatically from `panel/`. |
| `honeypot_ip_ttl` | 3600 | Seconds an IPv4 address without a device id stays marked after one client behind it fetched the honeypot (60-604800). A client with a device id is marked by the device, an IPv6 client by its /64, both for 7 days. |
| `log_skip_ips` | none | Client addresses never written to the log: IPv4 / IPv6 addresses and CIDR ranges, one per line, at most 200, validated like IP-list entries (a range wider than /8 IPv4 or /16 IPv6 is refused; host bits are masked). The requests are decided exactly as before, only the log row is left out, so use it for your own network (for example a /28), not for a client you want to investigate. Compiled once into `guard/logskip.cache.php` (rebuilt by itself when the list changes); no cost while the list is empty. Settings -> Log storage. |
| `log_skip_params` | none | Query parameters whose requests are never written to the log, with the shape and the matching of `exempt_params`: `route: newcheckout/shipping/save` leaves every request whose `route` parameter STARTS with that value out of the log (a polling or autosave route behind `/index.php`). Like `exempt_params` it only counts on `exempt_params_paths` (`/`, `/index.php`). The request is decided exactly as before; only its log row (and its outcome line) is left out. Empty = free. Settings -> Log storage. |
| `monitor.hide_panel`, `monitor.hide_server`, `monitor.server_ips`, `monitor.hide_allow`, `monitor.allow_lists`, `monitor.hide_exempt`, `monitor.hide_crawlers`, `monitor.logs_default` | `true`, `true`, `[]`, `true`, `[]`, `false`, `false`, `false` | Monitoring exclusions (Settings -> Monitoring): what the Overview, Live traffic and optionally Requests leave out. `monitor.server_ips`: up to 200 addresses / CIDRs treated as the server's own on top of the ones PHP finds; `monitor.allow_lists`: list ids (empty = every enforced allow list). Panel / analyzer only: never read on a request, no decision and no log row changes. Defaults live in `gv_monitor_defaults()` (guard/guard.php) and `analyzer/exclusions.py`. |
| `ipl_editor_lines` (`panel.config.php`) | `5000` | Lines of an IP list that the editor loads into its box (100 to 100 000); a bigger list is downloaded or managed in the Entries tab. |
| `log_redact_params` | token, key, password, pass, pwd, secret, code, authority, refid, resnum, trackingcode, email, mobile, phone | Query-string parameters whose VALUE is written as `***` in the `q` field of the request log (case-insensitive, URL-decoded name, `name[..]` counts as `name`; at most 60 names). Settings -> Log storage. |
| `log_skip_panel` | true | Leave the admin panel's own page views out of the log. The panel writes its URL prefix (from the web server's `SCRIPT_NAME`, for example `/gv-admin/`) to `logs/.panel-path` when it is opened, and the guard skips that prefix, in addition to `log_skip_paths`. A panel served from the document root is not noted (that would skip everything). Settings -> Log storage. |
| `log_sample.exempt` | 1.0 | The share (0 to 1) of **exempt** requests (payment callbacks, APIs; `exempt_paths` / `exempt_params`) that is logged. 1 = all, 0 = none, 0.1 = about one in ten. Their outcome lines follow the decision line. Exempt traffic is never checked, so full logging of it is rarely needed. |
| `log_write_timeout_ms` | 50 | The longest one log append waits for the file lock (0 to 2000; 0 = one try). After that the line is dropped and counted in `logs/guard-errors.log` (`log_write_timeout`, at most once a minute), so a contended disk never holds a visitor longer than this. It cannot bound a `write()` the operating system itself stalls. |
| `log_retention_days` | 60 (30 in a new install's `config.php`) | Archives older than this are deleted (1-3650). Settings -> Log storage and the dashboard's Log storage card show the **projected disk use**: the average of the last seven finished days times the retention. |
| `log_max_mb` | 0 (off) | Total size cap for all `guard-*` files. Oldest archives go first; today's file is never deleted, and a run where it alone is over the cap says so. |
| `log_floor_delete` | Default false. Lets `scripts/guard-logrotate.sh` delete the oldest archives when free disk space is below `log_min_free_mb`. Off: the condition is only reported. Settings -> Log storage. |
| `log_floor_keep_days` | Default 7, minimum 1. Archives newer than this are never deleted for the disk floor; at most 10 files are deleted per run. Only matters when `log_floor_delete` is on. |
| `log_min_free_mb` | 200 | Below this much free space on the log disk the guard stops writing request logs (the site keeps answering) and writes `disk_low` to `guard-errors.log` (at most once a minute). 0 = off. It sees the file system, not a cPanel quota: use `log_max_mb` for a quota. |

Rough size: a decision line is 450-650 bytes, an outcome line about 80. One million PHP
requests a day is about 0.6 GB for the live day and 60-90 MB per compressed day.

## KPIs

```bash
# 1. Challenge success rate — token_issued vs challenge. Target >= ~95%.
jq -r 'select(.act=="challenge" or .act=="token_issued")|.act' logs/guard-*.jsonl | sort | uniq -c

# 2. Top scored IPs and UA hashes.
jq -r 'select(.sc>=30)|[.sc,.ip,.uah]|@tsv' logs/guard-*.jsonl | sort -k2 | uniq -c -f1 | sort -rn | head -20

# 3. Shadow-action distribution — what enforcement would have done.
jq -r 'select(.sh==1)|.act' logs/guard-*.jsonl | sort | uniq -c | sort -rn
```

To try the guard locally, see "Try it locally" in the [README](../README.md).
The rollout order is in [ROLLOUT.md](../ROLLOUT.md).
