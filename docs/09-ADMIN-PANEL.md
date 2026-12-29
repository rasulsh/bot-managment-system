# Phase 5 — admin panel

The panel's words changed in 2026.11.45 and again in 2026.12.28; older names map to the current ones in the [panel glossary](#panel-glossary-and-the-menu-20261228).

Setup is also summarised in the [README](../README.md#26-installation-by-environment) (developers) and [panel tour](../README.md#14-first-login-and-a-tour-of-the-panel) (operators).

Everything the first four phases built is operated from a terminal: `jq` over
JSONL, `ctl.py` for overrides, an editor for `guard/config.php`, `replay.py`
before every threshold change. That works, and it is why the panel adds **no new
detection surface and no new decision authority**. It is a window onto data that
already exists and a controlled writer for settings that already exist.

The panel is **optional**. Delete `panel/` and the guard and analyzer behave
exactly as before; the overlay file simply stops being written and the guard
falls back to `guard/config.php`. Pure PHP 8.0+, no Composer, no vendor
directory, no build step, no CDN — it runs on a server with no outbound network
access at all.

## Two rules it is built around

**It never writes PHP and never runs a shell command.** Settings changed in the
panel are written as **JSON** to `guard/config.local.json`, never as PHP source:
a panel that rewrites executable config from form input is a code-injection hole
in a security tool. Analyzer actions are queued in Redis and drained by
`analyzer/worker.py`, which maps a job type to a Python function called
in-process. No `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`
or backticks appear anywhere in `panel/` — `scripts/panel-selftest.php` fails the
build if one ever does.

**Everything it displays is attacker-controlled.** User agents, paths, referers
and query strings in the logs were written by the bots this system fights. Every
value rendered anywhere goes through `gp_e()`. A stored XSS in the admin panel of
a bot guard would be handing an attacker the console.

## Install the panel

```bash
php panel/setpass.php          # the only terminal command the panel needs
```

It prompts for a username and password, refuses passwords under 12 characters,
generates a session secret distinct from the guard's, and writes
`panel/panel.config.php` at mode 0600. Re-run it to rotate credentials. Then:

> **Installs created before the credential file carried a direct-access guard:**
> the generated file now begins with
> `if (!defined('GP_BOOT')) { http_response_code(404); exit; }`, the same line
> every other file under `panel/` has. An older `panel.config.php` keeps working
> and is unaffected — to pick the guard up, either re-run `setpass.php` or add
> that one line by hand above the `return`.

1. **Add the panel to `exempt_paths` in `guard/config.php`:**

   ```php
   'exempt_paths' => array('/bot-guard/panel/'),   // your panel's URI prefix
   ```

   Being challenged or blocked out of your own admin panel by your own bot guard
   is a real and stupid failure mode. The panel carries its own auth, CSRF and
   login rate limit, so exempting it costs nothing. There is no guard code for
   this on purpose — it is a config line you set.

2. **Add two cron entries** next to the existing analyzer ones:

   ```
   */15 * * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1
   *    * * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh worker   >/dev/null 2>&1
   ```

   `snapshot` writes `analyzer/snapshot.json`, which is the only thing the
   dashboard reads — a busy site's dashboard opens as fast as a quiet one's.
   `worker` drains the job queue; without it the panel's action buttons queue
   jobs that nobody runs. `worker` takes the write lock only around a job that writes models or verdicts (see README Part 2, *The write lock*).

3. Serve `panel/` over HTTPS. The session cookie (`gp_sess`) sets `Secure` on HTTPS, `HttpOnly` and `SameSite=Lax` always, with `Path`
   scoped to the panel directory (Lax so that a link to the panel from a mail or chat does not land on the login page; every POST carries
   the CSRF token, which Lax does not replace). The login CSRF cookie (`gp_login_csrf`), the known-device cookie (`gp_kd`) and the flash
   cookie are `SameSite=Strict`. If your browser's developer tools show `SameSite=None` for them, something between PHP and the browser
   rewrites the header (a CDN or proxy rule, a security module): the panel sends `Lax` / `Strict` (`scripts/panel-smoke.sh` checks the
   real headers).

How to expose the panel on a URL (symlink, permissions, web server settings,
troubleshooting): [13-PANEL-WEB-ACCESS.md](13-PANEL-WEB-ACCESS.md).

`panel/.htaccess` denies everything except `index.php` and the CSS/font assets,
and denies `panel.config.php` and `audit.jsonl` explicitly. If your server
ignores `.htaccess`, put `panel/` outside the document root and alias only
`index.php` and `assets/`.

## Security model

| control | behaviour |
|---|---|
| **No setup wizard** | If `panel/panel.config.php` is absent or malformed, **every panel route returns a bare 404** — no hint that a panel exists. A first-run setup screen reachable by whoever finds the URL first is how admin panels get taken over; one install-time command is the correct trade. |
| **Session** | Signed cookie `gp_sess` = `user.issued_at.hmac`, verified with `hash_equals`, sliding renewal at half of `session_ttl` (default 12 h). Tampering with any part invalidates it. The signature also covers the user's `session_version`, and the user must exist and be enabled: disabling, a role change, a password reset or a password change ends the user's sessions on their next request. |
| **Roles** | Administrator, Monitoring operator, Demo. One permission map (`panel/acl.php`), checked in the router for GET and POST before any handler, deny by default, HTTP 403 plus an `acl_denied` audit line. See [Users and roles](#users-and-roles). |
| **CSRF** | Per-session token in a hidden field on every state-changing POST, verified with `hash_equals`. GET routes never change state. |
| **Login rate limit** | 5 attempts per 15 minutes per IP (`gp:login:{ip}`), 10 per **username** (`gp:login:u:<hash>`, counted the same for names that do not exist), plus a global counter across all addresses (`gp:login:user`) at four times that, so an attempt spread over many IPs is caught too. Wrong user and wrong password give an identical message and an identical response time. Messages are drawn inside the login card (`role="alert"`); after a failed login the typed username is kept (never the password) and the password field takes focus. A locked-out visitor sees a separate message with the minutes left to wait, which is the same whether or not the username exists. |
| **Known-device cookie** | After a successful sign-in the browser gets `gp_kd` = `user.issued.hmac` (HMAC over the username, the issue time and the user's `session_version`, keyed by the panel session secret; 90 days, `HttpOnly`, `SameSite=Strict`, `Secure` on HTTPS). A request that carries a valid one for the username it tries is **exempt from the per-username counter and the panel-wide counter**, so neither someone attacking an administrator's name nor 20 wrong passwords spread over a few addresses can lock the administrator out of their own browser. The **per-IP limit still applies** to it, and its own wrong passwords still count against its address and still bump the panel-wide counter (a stolen cookie guessed from many addresses stays visible). Disabling the user, a password reset, a role change and a password change change `session_version` and so make every old cookie worthless; a cookie for another name, a forged or expired one is simply ignored. It is not a session: it grants nothing. |
| **Clearing a lockout** | Admin only, audited (`login_unlock`): the **Users** page card *Clear a login lockout* (a username, an address, or everything), or from the shell `php panel/setpass.php --unlock-user NAME`, `--unlock-ip ADDRESS`, `--unlock-all` (works when nobody can sign in; reads and writes the same Redis keys and file counters). |
| **Redis down** | The limiter falls back to a **file counter**, not to no limit. This is the one place in the whole system that deliberately does **not** fail open. |
| **IP allowlist** | Optional `ip_allowlist` in `panel/panel.config.php`: IPv4 and IPv6 addresses or CIDR ranges. Empty means no restriction (default, so upgrades lock nobody out); a non-empty list with no valid entry refuses everyone (fail closed). It is checked before any route, login included. `X-Forwarded-For` is read only when the connection comes from an address in `trusted_proxies`, walking from the right past trusted hops. The same address feeds the login rate limit and the audit trail. |
| **Search engines** | `X-Robots-Tag: noindex, nofollow, noarchive, nosnippet` on every response (PHP, and `.htaccess` for assets and server errors) plus a robots meta tag. No `robots.txt`, on purpose. |
| **Audit trail** | Every accepted config change, override, job and login — success *and* failure — appends one JSONL line to `panel/audit.jsonl` with timestamp, actor, key, old value, new value and client IP. Append-only; the panel offers no delete. An untraceable config change in a security tool is unacceptable. |

Nothing sensitive is committed: `panel/panel.config.php`, `panel/audit.jsonl`,
`guard/config.local.json` and `analyzer/snapshot.json` are all git-ignored, and
`scripts/config-dump.php` strips the panel credentials from its output.

## The config overlay and its precedence

```
shipped defaults  →  guard/config.php  →  guard/config.local.json
```

The overlay is a flat JSON object written only by the panel, atomically (temp
file in the same directory, `chmod 0640`, then `rename()`), so a half-written
overlay is never observable by the guard.

- Missing file: ignored silently.
- Unreadable, malformed, or non-object JSON: ignored silently. The guard
  continues on `guard/config.php`. **Never fatal, never a warning that could
  reach output.**
- Only whitelisted keys are read; anything else in the file is discarded. A key
  with the wrong type or an out-of-range value is discarded **individually**, not
  the whole file.

Validation lives in `gv_overlay_validate()` in `guard/guard.php`, not in
`panel/`, and both sides call it. The panel is optional and deleting it must
change nothing — so what the panel accepts on write has to be the same code the
guard runs on read, permanently.

**Whitelist:** `gv_overlay_whitelist()` in `guard/guard.php` is the complete list, with
the type and range of every key, and for a list the most entries it takes (the **Config file** page
prints it too; Settings shows a list's limit under its box, "One per line, at most 64.", and a list
refused for its length says it: "Too many entries (max 64)."). Every shipped default list is at
least 10 entries under its limit (2026.12.14, checked by the panel self-test). It covers
enforcement, signals and weights, every rate limit, the challenge (`pow_bits`, `gate_post`,
`bind_ip`, `token_ttl`, `nonce_ttl`), the challenge page text
(`strings.*`), holdout and outcome capture, exemptions and the honeypot,
`exempt_params_paths`, `cdn_ranges`, `known_bots`, `preview_bots`, `bot_suffixes`, and the
analyzer's operational settings (`analyzer.*`).

Editing `guard/config.php` by hand still works and is still authoritative for
anything not in the overlay. To go back to the file, use **reset to file** in the
settings view — it removes the key from the overlay rather than writing the old
value back.

**What Save writes (2026.11.49).** Each Settings field carries the value it showed when the page was drawn
(`orig[KEY]`, hidden). Save writes only the fields whose value the user changed; an untouched page writes
nothing ("No changes"). If a field the user changed was also changed elsewhere after the page was opened
(another tab, another user, the Config file page), that field is **not** saved: the page names it
("Label (key)"), shows the value now in force under it and keeps the typed value in the box, so pressing Save
again applies it. The user's other changes are saved. A line in a "name: value, value" box (`log_sample_params`,
`bot_suffixes`) without a colon, a name or a value is refused with its line number and nothing is written; before
2026.11.49 such a line was dropped without a word.

## Where each setting lives

| Category | Where | Keys |
|---|---|---|
| **A. Install and secrets** | `guard/config.php`, over SSH | `secret`, `holdout_salt`, `redis.*` (host, port, socket, username, password, db, prefix, timeout, breaker_ttl), `log_dir`, `cookie_name`, `challenge.test_key`, `challenge.trust_headers` (rollback switch that weakens the challenge); the panel login (`setpass.php`); analyzer paths and `php_bin` (`GV_ANALYZER_CONFIG`) |
| **B. Operation** | Panel: **Settings** or **Config file** | everything on the whitelist above |

Category A is what the guard needs before it can read anything else (Redis, the log
directory), or a secret whose change breaks every token or reshuffles the holdout. The
**Settings** page shows their state at the bottom (set / not set, endpoint), never a
secret value.

Precedence, guard: shipped defaults → `guard/config.php` → `guard/config.local.json`.
Precedence, analyzer: `analyzer/config.py` defaults → `GV_ANALYZER_CONFIG` file → panel
(`analyzer.*` keys, read through `scripts/config-dump.php`).

When a change takes effect: the guard reads the overlay on every request (no cache; the
file is JSON, so OPcache does not hold an old copy). The analyzer reads it at the start of
every run. The settings form writes only the keys you changed; a value that comes from
`guard/config.php` stays there.

## The config file editor

**Config file** in the menu edits `guard/config.local.json` as text, with JSON syntax
highlighting and a live syntax check in the browser. The browser check is a convenience;
the server decides. Nothing is written unless the whole file passes:

- strict JSON, one object, no duplicate keys (a parser that reports line and column,
  because `json_decode()` only says "Syntax error");
- every key on the whitelist and every value accepted by `gv_overlay_validate()`;
- the file has not changed since the editor opened it (another tab, the settings form).

Every error is listed with its line and a sentence that says what is wrong; clicking it
selects the line. On success the previous version is copied to `guard/config-backups/`
(newest 20 kept; also on every settings save and reset), the new text is written to a
temp file and renamed into place, and each changed key goes to the audit trail as
`config_file`. A backup can be opened in the editor and saved like any other edit.

The editor is a textarea over a highlighted `<pre>` (about 80 lines of inline JS, no
library). CodeMirror or Monaco would add 150 KB+ of vendored code to a panel that has no
build step and no CDN, for one small JSON file. Without JavaScript the page is a plain
textarea and the server check still applies. It edits JSON only: `guard/config.php` stays
read-only for the panel, because a web form that writes PHP is code execution for anyone
who steals the session.

## What deliberately has no UI

| setting | why |
|---|---|
| `secret`, `holdout_salt`, `redis`, `log_dir`, `cookie_name`, `challenge.test_key`, `challenge.trust_headers` | Not on the whitelist and there is no form for them (category A above). Rotating `secret` invalidates every issued token at once; changing `holdout_salt` silently reshuffles the control group and invalidates the comparison the holdout exists to provide. Both are `openssl rand` + an editor, once. |
| Panel username, password, session secret | `setpass.php` only. A panel that can rewrite its own credentials from a session is one XSS away from a permanent backdoor. |
| Reputation weights (`analyzer/reputation.py`), `DECISION_SPAN`, model internals | Code, not configuration. Changing them changes what every historical score meant, and the honest way to do that is a diff, a replay and a deploy. |
| Log deletion, audit deletion | Append-only by design. Rotation is `scripts/guard-logrotate.sh`. |
| Arbitrary jobs | The queue accepts exactly ten named types — `verify`, `nightly`, `train`, `train_clf`, `replay_full`, `promote_ml`, `promote_clf`, `snapshot`, `geo_compile`, `iplist_compile` (`gp_job_types()` in `panel/jobs.php`, `HANDLERS` in `analyzer/worker.py`). Queued training always writes to `--candidate`, so a job fired from a browser can never make the guard more permissive while nobody is watching. |

## Strong CAPTCHA mode: settings, Try it, funnel, alert (2026.12.29)

- **Settings -> CAPTCHA** starts with *CAPTCHA mode* and shows only the fields of the selected mode (level, length, character set and the drawing
  settings are classic only: the text puzzle of strong mode has fixed, readable settings; a search shows every match). With the secret unset the mode
  is disabled: the guard keeps classic.
- **Try it** (the button on Settings -> CAPTCHA; administrators only) draws real strong-mode puzzles with a key of its own,
  so nothing there is accepted on the site or counted anywhere. It shows the success rate and median time of the last 50 tries, and **Misses per
  shape**: for each shape of the puzzle, how often it was asked and how often it was not tapped (a wrong order alone is counted separately), most often
  missed first, so that a shape people confuse can be seen. This is kept in the panel's data folder only (`captchatry*.json`); *Forget the tries*
  clears it.
- **Funnel** (dashboard details): the image CAPTCHA lists shown, solved, passed, wrong answer, rejected as automated and failed, with the median time.
- **Alert *CAPTCHA solved at scale*:** a browser on one network solved more than `captcha.group_solves` CAPTCHAs in an hour. It shows the numbers and
  suggests changing the rule to Block. It never blocks by itself.

## Paths of a rule (2026.12.40)

A path condition matches every spelling that the web server or the shop opens as the same page. A rule on `/p` also takes `//p`, `/P`, `/%70`, `/./p`, `/x/../p`, `/%2570` and, because OpenCart reads the page from it, `?_route_=p`. Write the path as you
see it in the browser, in any letters. It stays a prefix: `/p` also takes `/product`.

To write a rule about a spelling itself, use the spelling as the value: one with `//`, `/./` or `/../` is compared with the address as it was sent. A rule that only logs, or is in test mode, does not look at `_route_`: a client chooses that parameter and could
otherwise hide the rule after it. What is not covered: [known limits](06-KNOWN-LIMITS.md#paths-of-a-rule-20261240).

## CAPTCHA types (2026.12.39)

Settings -> **CAPTCHA types** (`?r=captcha`; operators read it, administrators change it):

- **Types in use:** on or off, the default, and *Try it* for each. An outside service can be ticked only after its keys passed a real test.
- **Order** (2026.12.40): which type a client that solved one and carried on gets next, from the button below and from [Autopilot](17-AUTOPILOT.md): the first one in this order that is in use and that it has not solved in the last 30 days.
- **Keys of the outside services:** the secret key is write-only. *Test the keys* shows the service as a visitor sees it; solving it once is the test (success, host name, binding). New keys have to pass again. When the service refuses, the test page shows its reply (HTTP status and JSON fields, shortened, without the answer and the keys), to the administrator who tests and nowhere else.
- **Solved it and carried on like a bot:** counted by the index job every half hour over 7 days, with Autopilot's limits. Confirmed customers, verified bots, staff and allowed clients are never in it. *Give it another
  CAPTCHA* opens the rule editor (a group) or the override form (a device or an address), filled in with a type the client has not solved. For an outside service it also says what happens when that does not load: a strong puzzle the client has not solved, or *try again later* when it
  solved both. A client with no known solve gets the puzzle this site does not usually show. Nothing is saved before you save it.
- **The last 7 days:** shown, solved, failed, built-in puzzle instead and the median time, for each type and each rule.
- **Tried the CAPTCHA and could not solve it** (2026.12.46, `panel/captchastuck.php`, counted by the index job every half hour over 7 days): visitors with at least 3 wrong or failed answers and no solve after them. Answers are logged without a device, so they are joined by IP address and User-Agent; the
  devices are those of the page views from the same address and browser. Columns: device, IP address, network, browser, type, tries, first and last, product pages, basket and what asked for the CAPTCHA (a rule, Autopilot, an override, the score, the reading allowance ...).
  *Possible customer* = it has a basket, or it had a normal browser session before its first CAPTCHA (pages served and the shop's own scripts running); not with the traces of a scanner, a flood of baskets or more different product pages than a person reads on one day (the busiest day counts, not the sum of the week).
  That number is what the shop's people read, at least 60. When the reading allowance or Autopilot's reader decision asked, it is the free part and the pages of all solves (60 + 60 + 50 + 40 = 210 as shipped): both ask only who is over the free part. A price watcher (the reading allowance's list) is never one, with a basket or without. They come first, and the Overview counts them in one line.
  Buttons: *Undo* when Autopilot or the reading allowance asked, else *Allow for 7 days* for the device, or for the IP address when no device is known and the network is not a shared one. No button when several devices share address and browser. The list only informs: a bot with a text reader gives wrong answers too, and nothing is decided from it.
- **JS challenge inside Android apps** (2026.12.45, `panel/appcheck.php`, counted by the index job every half hour over 7 days): for each app the visitors (address + User-Agent) that got the browser check on a page view, whose script started, who have no JavaScript (only the `<noscript>` mark),
  who got a token afterwards and who never did; then asked and passed for the visitors that got the page with 200 and with 503, and the difference with its 95 % range (Agresti-Caffo). Under 100 visitors in a half it says so instead. Left out: visitors that also asked for an address only scanners try (`/wp-login.php`,
  `/administrator`, `/.env` ...; not under `exempt_paths`), with their number; and whoever was asked in the last 5 minutes. Not counted: CAPTCHA pages, monitor mode and the test page. The setting is `challenge.app_status`.

**CAPTCHA reachability** (`?r=captcha_reach`, administrators): *Test from this browser* loads each script in a frame of its own and times it (opening the page asks no other site for anything); every visit is kept with the network it came from. *Test from the server* calls the addresses that check answers.

The Rules editor has *CAPTCHA type* and *If it is not available* while the action is CAPTCHA, the Block / allow menu has *CAPTCHA of another type* with a duration. Alerts: a service that does not answer, is over its quota, refuses
the keys or does not load for many browsers; a rule that names a type not in use.

## Panel glossary and the menu (2026.12.28)

The panel uses the terms common in WAF and monitoring tools: **one term for one idea, everywhere**, in short sentences. Only **labels**
changed: language keys, config keys, setting names, routes (`?r=...`), URL parameters, log fields, reason codes, JSON export keys, CLI
commands, stored data and names you gave to rules and lists are as before, and every settings field still shows its key in small grey
monospace under the label and at the end of its `?` tooltip, so these docs, the logs and `ctl.py` still match. The pages a site visitor
sees (JS challenge, CAPTCHA, block page) are not part of this.

### Glossary

| The panel says | It used to say | In config and logs | What it means |
|---|---|---|---|
| **Allowed** | Let in, reached the shop | `allow` | The request reached the site |
| **Challenged** | Checked, asked to prove | `challenge` | It got a JS challenge or a CAPTCHA |
| **Blocked** | Stopped | `403`, `429` | Refused. Rate-limited requests are in this result; the reason column says **Rate limit** |
| **Blocked or challenged** | Stopped or checked | | Either of the two |
| **Suspicious, allowed** | Suspected, let in | | It carried a bot signal and was still allowed |
| **Verified bot** | Good bot, verified crawler | `allow_bot`, `botv=ok` | A crawler confirmed by reverse DNS |
| **Fake bot** | Refuted crawler claim | `BOT_FAKE` | It claimed to be a crawler and is not |
| **Active** / **Monitor** / **Off** | On / Test / Off | `mode: enforce` / `mode: monitor` | A rule or list that acts / only records / does nothing |
| **Monitor mode**, **monitoring only** | Test mode, only testing | `sh=1` | Records what it would do, blocks nobody |
| **Activate** | Switch on | | Change from monitor mode to Active |
| **Log only** | Only record | action `log` | The request is left alone and the match is logged |
| **JS challenge** | Browser check | `challenge`, `enforce.challenge` | The short JavaScript proof-of-work page |
| **Score blocking**, **score block threshold** | Block (the switch), block score | `enforce.block`, `hard_block_score` | 403 for a high risk score only. Rules and blocklists do not need it |
| **Risk score** | Risk score | `score` | How suspicious one request is |
| **Reputation score** | Past-behaviour score | `rep` | How this visitor behaved before |
| **Anomaly model / score** | Unusual-behaviour model / score | `ml` | How different from normal visitors |
| **Bot classifier** | Bot model | `clf` | Learned from your bot and human labels |
| **Honeypot** | Hidden trap link | | A hidden link only automation follows |
| **Bypass list** | Never-check list | `exempt_paths`, `exempt_params` | Paths and query parameters the guard never touches |
| **Allowlist** / **Blocklist** | Allow list / Block list | `lists/` | Named IP lists |
| **User-Agent** | Browser name (the raw string) | `ua` | The **Browser** column keeps the parsed name |
| **IP address**, **IP** | Address | `ip` | Page addresses are a **URL** or a **path** |
| **Network (ASN)** | Network | `asn` | In forms and filters |
| **Reason** | Why | | |
| **Alert** / **Alerts**, **Open alerts**, **Resolved**, **Action** | Case / Cases, Needs your decision, Decided, What should happen? | | New rules made from an alert are named `Alert: ...`; older `Case: ...` rules keep their name |
| **Snooze for 1 day / N days** | Later, Watch for one more day, Only watch, Hide for N days | | Hide an alert for a while |
| **Allow for 24 hours** | Let them in for 24 hours | | |
| **Temporary override** | Temporary decision | `overrides` | Block, allow, challenge or CAPTCHA one IP or device for a while |
| **Possible false positive** | Real people may be blocked | | A visitor the rule stopped solved a CAPTCHA, or is a confirmed customer (2026.12.33) |
| **Possible customer (not confirmed)** | | | Only basket use, a token or a low score, which a bot can all have |
| **Suspected scraper** | Looks like a scraper | | |
| **CAPTCHA not solved by anyone** | Nobody solves the CAPTCHA | | |
| **Ready to activate** | Ready to switch on | | A monitored rule with enough evidence that matched no confirmed customer (2026.12.35) |
| **Already stopped** | | | A suspicious group whose page views are nearly all challenged or blocked: no alert (2026.12.35) |
| **Monitored rule: not enough data** | Test rule: not known yet | | |
| **Signs of automation**, **Signs of real users**, **Signals** | Speaks for a bot, Speaks for people, What speaks for what | | |
| **Site** | Shop | | "Store" stays for the basket, checkout and product pages |
| **Simulation** | What-if test | `replay` | Run past traffic through new settings |
| **Audit log** | Change history | `audit` | Who changed what, and when |
| **Models** | Learning | | The menu group |
| **Overview** | Dashboard | `dashboard` | |
| **Fail-open** | Quick pass, degraded mode | | Allowed unchecked because Redis was unavailable |
| **Control group** | Holdout | `holdout_pct`, `hold=1` | A few visitors never blocked, for comparison |
| **Passive device ID** | Silent visitor ID | `challenge.observe_tokens`, `tok=o` | Recognise a device without any challenge |
| **Challenge share** | Check only N % of visitors | `challenge.pct` | Switch the JS challenge on step by step |
| **Response logging** | Outcome capture | | Log the response status |
| **Solve rate** | Challenge success | | Solved ÷ served |
| **Page views** | Page visits | | |
| **Bot IP ranges** | Crawler ranges | | Published ranges of the known crawlers |
| **Feeds** | Auto-updated lists, automatic feeds | `lists/feeds.json` | IP lists downloaded from a provider |
| **Your labels** | Operator ground truth | `analyzer/ground-truth.txt` | Visitors you marked as bot or human |

`scripts/panel-selftest.php` (section *retired terms*) fails when one of the old words comes back in a visible panel text: the values of
`panel/lang.php`, the visible text of the views, the text in inline scripts and the text the PHP files build. Its exception list is in the
test and short, each entry with the reason: letter case in "Case-sensitive" and similar; `Auto-updated: ` (the note of a list a feed
manages, stored data); "Google common crawlers" (the publisher's own name of the feed); the note a rule made from an alert or an older
case carries; and the words "test rules" where they name an option.

### The protection status

The Overview, the header pill, the demo view and the export take the status from the same function (`gp_protection_state()`):

* **Protection is active**: the JS challenge is on for 100 % of visitors, rate limiting is on, and high risk scores are handled, by score
  blocking **or** by an enforced score CAPTCHA (`captcha.score_mode: enforce`, `captcha.score` above 0 and not above `hard_block_score`,
  and PHP GD able to draw the image). In the CAPTCHA case the note says "High risk scores get a CAPTCHA; score blocking is off."
* **Protection is partially active**: anything else that still acts. The note names exactly what is missing.
* **Monitor mode, nothing is blocked**, **Protection is paused** and the placeholder-secret state are as before.

Rules and blocklists act without the **Score blocking** switch.

Background jobs keep their cron names (`analyzer-cron.sh <name>`); the panel shows a plain name with the cron name next to it in grey:
`verify` Bot verification, `worker` Panel job runner, `snapshot` Overview refresh, `nightly` Nightly analysis, `logrotate` Log compression,
`train` Weekly model training, `train-clf` Weekly bot classifier training, `geo` GeoIP update, `feeds` List updates, `report` Weekly report.

**The menu** (since 2026.12.22; labels of 2026.12.28). The phone's *More* sheet shows the same entries; every route is unchanged:

| Group | Entry: its pages (route) |
|---|---|
| Protect | **Overview** (`dashboard`) · **Alerts** (`dashboard&view=cases`) · **Traffic**: Requests (`logs`), Live traffic (`live`), Look up a visitor (`identity`) · **Rules** (`rules`) · **IP lists** (`iplists`) · **Temporary overrides** (`overrides`) |
| Manage | **Models**: Bot-detection models (`models`), Simulation (`replay`), Your labels (`labels`) · **Health and jobs**: (`jobs`), GeoIP (`geo`), Updates (`update`), Audit log (`audit`), Export (`export`, administrators only) · **Settings**: Settings (`settings`), Config file (`config_file`, administrators), Bypass list (`settings#set-paths`) · **Users**: Users (`users`), My account (`account`) |

Every entry has its own icon. On Settings the highlight follows the section: on `#set-paths` the *Bypass list* entry is the
current one. An address that is not a page (`?r=no-such-page`) answers HTTP 404 with a *Page not found* page inside the layout
and a button back to the Overview; a page the role may not open still answers 403. The first Tab stop on every page is
*Skip to content*, which moves focus to the page body (`main#main`).

## What the panel does

- **Overview** — kill-switch state, every toggle, Redis reachability, and the
  last successful `run_verify` / `run_nightly` / `snapshot` / `worker` times with
  a stale warning. KPI cards, inline-SVG charts generated in PHP, and the
  kill-switch control itself behind a confirm step.
- **Live requests** (route `live`) — the current daily log as a **tail**, for operators and admins (the Demo role is refused by the
  permission map). The page is a shell; the script polls `index.php?r=live&poll=1`, a GET that answers JSON with `Cache-Control:
  no-store`, needs no CSRF token (it only reads) and uses no Redis and writes nothing. **Cursor:** `YYYYMMDD.OFFSET`, the byte after the
  last COMPLETE line delivered, so each poll reads only the new bytes and a line still being written waits for its newline; at the end of a
  day's file the cursor continues at byte 0 of the next day's file (days without traffic are skipped; a half line abandoned at the end of a
  finished day is dropped); a file shorter than the cursor is read again from the start. **Caps per poll:** 500 rows and 1 MiB (`more` makes the
  page ask again at once). **Live** mode starts with the last 1 / 5 / 15 / 60 minutes (read backwards from the end, at most 2 MiB, across
  midnight when needed) and then follows; **Fixed window** takes a start and an end (server time zone; at most two days; found with a binary
  search on the time stamps, replayed forward, "End of the window reached"). Outcome lines (`o` = 1) that arrive in a later poll are merged into
  the rows already shown. **Filters:** every Logs filter with include / exclude (action, reason, method, IP or CIDR, device, path, User-Agent,
  country, ASN, IP list membership, response status, ...) through the same code as the Logs page (the status filter sees only outcomes that
  arrived in the same poll), plus the quick toggles *blocked, challenged, CAPTCHA, rate limited, would-act (a monitored rule or blocklist, the rate limit or the score block would have acted; the built-in check page alone does not count), allowed, verified
  crawlers* (OR among themselves, AND with the filters). A **watched** address or device (kept in this browser only) always passes the filters
  and is marked. Refresh 2 / 5 / 10 / 30 s or paused; the polling also stops while the pointer is over the table and while the tab is hidden.
  Rows kept on screen: 200 / 500 / 1000. **Display:** rows coloured by outcome (allowed, challenged, CAPTCHA, blocked, rate limited,
  monitor-only; the word is always printed), the reason badges of PR F, statistic tiles (requests, per second, count per outcome, distinct
  addresses and devices), an inline-SVG stacked chart of the selected period, **Top right now** (press an entry to add a filter), a details drawer (all fields, the
  rule or list that matched, the identity history, the **Block / allow** menu for the address and the device) and **Export CSV**
  of the rows on screen. Everything a client wrote (User-Agent, path, query) is put on the page with `textContent`, never as markup.
- **Log explorer** — the replacement for `grep` and `jq`. Filters on date, `act`,
  `sh`, `hold`, `ovr`, `tok`, device, IP, path substring, reason, response status
  and score ranges; reverse-streamed with a hard cap of 200 rows per page. It
  never loads a whole log file into memory, and CSV export of the current filter. Reasons are shown as badges with the **full
  name**, the logged code in small monospace, the explanation as a tooltip and a "monitor only" marker for `SH_` codes; a rule or
  IP-list id is resolved to its name and links to it. The Reason filter's pick list shows the full names (the value is the code),
  and so do the Action, Token, Crawler, Monitor and Holdout lists. The detail view spells out `act`, `tok`, `ovr`, `botv`, `sh`,
  `hold`, `cap`. The CSV keeps the short columns and adds `rs_names`. All codes: [14-REASON-CODES.md](14-REASON-CODES.md) (generated from `panel/reasons.php`).
- **Identity drill-down** — every `gv:` verdict for one device or IP on one page:
  the `ctl.py show` output that answers "why was this customer blocked?".
- **Temporary blocks & allows** (route `overrides`) — the `ctl.py allow` / `deny` / `challenge` / `captcha` five-second fix
  for ONE address or ONE device, with a time limit that ends by itself (ceiling 30 days). **Every override acts immediately, also in monitor mode** (the page says so) and for a client in the holdout: deny, challenge and CAPTCHA need no enforce switch, like a rule in enforce mode; only the kill switch (and `guard.off`) stops them. Reasons `OVR_DENY`, `OVR_CHALLENGE`, `OVR_CAPTCHA`, never `SH_`. Precedence: allow > deny >
  CAPTCHA > challenge; a device key and an address key count the same; a verified crawler keeps its pass; an enforced allowlist is
  checked first. The form has the presets 5 min, 15 min, 30 min, 1 h, 6 h, 24 h, 7 d, 30 d and a custom number of minutes (1 to 43200);
  every entry shows the time left and the absolute expiry (UTC) and can be **extended, shortened** (*Set time left*) or removed. For an
  address in `100.64.0.0/10` or in a known mobile network (ASN from the compiled GeoIP ASN database when there is one: MCI, Irancell,
  Rightel and a few large carriers; a hint, not a complete list) the page and the result message warn that many users share the address.
  **The Block / allow menu** (since 2026.12.36; administrators only; on *Overview > Top lists* and in the details of a *Live traffic* row, for an IP address
  or a device): its title is the IP address or device, under it network, country and the result of the last 24 hours. *Block* 15 minutes, 24 hours, 7 days or
  *Permanently*; *Check* with a JS challenge or a CAPTCHA for 1 hour; *Allow* 1 hour; *Custom duration* up to 30 days. A popover next to the row on a
  wide screen, a sheet at the bottom of a phone; without JavaScript the same menu is a page (`?r=overrides&act=`). The answer comes in the same place, with
  Undo; every change is CSRF-checked and in the audit log (temporary ones with `via: quick`).
  *Permanently* puts the IP address on a blocklist of yours (never on a feed's list), or on a new one that is active at once; the last choice is kept per user in
  `data/panel/quick-list.json`. It uses the code of the *IP lists* page: same safety caps, history and audit events. A list that is off or in monitor mode does
  not block, and the menu says so. Undo removes the entry, and the list too if the menu made it and it is empty. Before a permanent block the menu warns, and
  asks once more, when the IP address is on a mobile or shared network, when a visitor on it passed the check in the last 7 days or a customer on it paid in
  the last 30, and when the search index cannot answer that. What is in force already (an override, a list entry, a range or a feed that holds the IP address) is
  shown first, with a button that removes it where that is possible; the other choices are then folded.
  Since 2026.12.13 the form's buttons take the colours of the Overview legend: *Block* red, *Allow* green, *JS challenge* and *CAPTCHA*
  neutral; *Remove* stays red. A decision's row is one line of controls (*Look up a visitor*, the duration and the minutes, *Set time
  left* with its help, *Remove*) that wraps whole controls on a narrow screen, and the list's *Type* filter is one select (*Any*,
  *Allow*, *Block*, *JS challenge*, *CAPTCHA*). Audit events: `override_allow`, `override_deny`,
  `override_challenge`, `override_captcha`, `override_retime`, `override_clear`.
- **Replay** — `replay.py` against real history before a threshold change, run
  natively in PHP through the guard's own `gv_effective_score()` and
  `gv_decide()`, so the preview and the live decision cannot drift.
- **Models** — bundle status, staleness, classifier precision, and the buttons
  that queue training and promotion.
- **Rules** — block / challenge / log by User-Agent or path (see
  [02-ARCHITECTURE.md](02-ARCHITECTURE.md#access-rules) for precedence). Create, edit,
  duplicate, enable/disable, delete (confirmed), reorder (renumbers 10, 20, ...). Every change
  is audited with before/after. Non-blocking warnings before saving: pattern also matches a
  `known_bots`/`preview_bots` entry, matches current real browsers (a fixed sample list in
  `panel/rules.php`), is a `contains` under 4 chars, overlaps an exempt path. A **Test** box
  shows which rule would match a UA/path (and what happens) without changing anything.
  **Install starter set** adds 16 disabled monitor rules (python-requests, python-urllib,
  aiohttp, httpx, Go-http-client, curl/, Wget, Scrapy, HeadlessChrome, PhantomJS, node-fetch,
  axios/, okhttp, Java/, libwww-perl, empty UA). **New rule from this User-Agent** (it was *Quick block*) on a log or identity row opens
  a pre-filled monitor rule (exact UA; a UA cut at 512 chars, or an old row cut at 120 before 2026.12.03, becomes a prefix rule). Hits come
  from the snapshot (log-derived), never from Redis counters. The create/edit/quick-block form
  shows an **impact preview**: what the rule would have matched in the recent logs (requests,
  distinct IPs and devices, top 5 paths, requests that carried a valid token) with the scanned
  time range, using the log explorer's scan caps; red when more than 50 devices or any tokened
  request match. **Preview impact** re-runs it on the form as typed; switching a rule from
  monitor to enforce (or creating one in enforce) requires seeing it and ticking the
  acknowledgement. Regexes are refused on save if they hit the backtrack limit or take more than 1 ms
  for a single match on the stress and real-browser test strings (`regex_slow`). If `guard/rules.json` is
  invalid the page says so and refuses writes until it is fixed or the invalid part discarded.
- **GeoIP** — the active databases (source file, build date, age, IPv4 / IPv6 range counts), the source files in
  `geo/`, upload (the browser refuses a file larger than `geo.upload_max_mb`, default 32 MiB, before sending it, because a web
  server answers a body over ITS limit with its own 413 page that PHP never sees: on LiteSpeed raise **Max Request Body Size**, on Apache
  `LimitRequestBody`, on nginx `client_max_body_size`; PHP's `upload_max_filesize` / `post_max_size` still apply; a bigger file: copy it
  to `geo/` over SFTP). Country + ASN are enough for every rule: the City database (60-70 MB) is not needed. After an upload the page
  says "press Compile now" and a banner shows while any source file is "not compiled yet" (the same warning is on the Overview).
  **Compile now** (queues the `geo_compile` job; the worker cron runs it), the last compile result with
  its errors and the **ignored geoip.dat tags**, one-click **rollback** to the previous compiled file, delete of
  a source file, and a **lookup tester** (address -> country / ASN, and which rule would act on that client, with
  optional UA, path and "verified crawler"). Everything is audited (`geo_upload`, `geo_delete`, `geo_rollback`,
  the job). Warnings (also on the Overview): a database older than 45 days, a rule that needs a database that is
  not installed, a damaged compiled file. Rules gain **Country** and **ASN** conditions (include / exclude);
  the form says that an unknown country never matches. Extra rule warnings: block / challenge by country
  without `skip_verified_bots` (Googlebot and Bingbot crawl from US addresses), "not IR -> block" (blocks
  Iranian visitors on a VPN or foreign proxy: try `challenge` or `monitor` first), a country code that is not in
  the active database. The Rules **Test** box takes an optional client IP. The impact preview works for
  country / ASN conditions: when the log rows carry no `cc` / `asn` yet (Settings -> GeoIP -> log country is off)
  it says so and resolves the logged addresses in the current database, or says it cannot evaluate when there is
  no database - it never shows a bare zero. The Logs page filters by country (`cc`) and ASN (`asn`) and the CSV
  export has both columns.
- **IP feeds** (IP lists -> **Feeds** tab) — provider ranges (Google crawlers, UptimeRobot, ArvanCloud, Cloudflare, Torob presets) fetched from an HTTPS URL into a managed allowlist or into the trusted CDN ranges; see [IP feeds](#ip-feeds) below.
- **IP lists** — named allow / blocklists of addresses and CIDRs, kept as files and compiled into one range file per type
  that the guard searches without Redis (see [02-ARCHITECTURE.md](02-ARCHITECTURE.md#ip-allow--block-lists)). The single-address
  overrides on the Temporary blocks & allows page stay as they are. An entry may carry `# expires=2026-11-30` (end of that day, UTC) or `# expires=2026-11-30T14:30`: the compile (panel and `iplist.py`) ignores an expired entry and removes its line, the Entries tab shows the expiry, and the `worker` job (every minute) recompiles as soon as the earliest expiry stored in `lists/lists-status.json` (`next_expiry`) has passed, so an expired entry stops matching within about a minute (one small file read per run when nothing is pending); the nightly job is the safety net. Tabs: **Lists** (table with type, mode, enabled, entry and address counts,
  hits 24 h / 7 d and last hit from the snapshot; filters name / type / mode / status, each include or exclude, as chips; enable /
  disable, switch monitor / enforce, edit, export, delete; since 2026.12.20 a row shows *Entries* and a "…" menu with the rest, see
  *Row menus* under Layout), **Editor** (name, type, mode, enabled, note; paste text or upload a
  file; the size is checked against `upload_max_filesize` / `post_max_size` and a bigger file is to be copied to `lists/` over SFTP),
  **Entries** (the entries of one list, filter by text and family, include or exclude, the first 200; since 2026.12.21 a whole address
  or CIDR also finds the ranges that hold it: `203.0.113.22` finds `203.0.113.0/27`), **Lookup tester** (an
  address -> which list holds it, the effective decision in the guard's order, and the matching source entry) and **Compile**
  (the compiled files with build time and range counts, rollback to `.prev`, *Compile now*, *use the worker job*, the last compile
  result and its errors). Accepted text: plain text, one IPv4 / IPv6 address or CIDR per line, `#` comments, blank lines, CRLF, an
  optional CSV first column. **Saving checks every line**: invalid lines are listed by line number and *nothing is saved* until
  the operator ticks "save the valid lines only"; a block entry wider than /8 (IPv4) or /32 (IPv6), and any entry that covers
  private, loopback, link-local space, the server's own address or the operator's own address, is refused (listed with the
  reason) unless "Keep entries the safety caps would drop" is ticked (the list's name has to be typed in to confirm); `0.0.0.0/0` and `::/0` are refused even then. The **compile applies the same caps**
  to every file, also one copied over SFTP: allow entries wider than /16 (IPv4) or /32 (IPv6), block entries wider than /8 or /32 and block
  entries covering private, loopback, link-local space or the server's own addresses are dropped unless the list is forced, `0/0` always;
  the Compile tab and the Entries tab show what was dropped (per reason, with samples) and the lines that are not an address. Overlapping
  ranges are merged and the addresses counted. Every change is
  audited (`iplist`, before / after) and compiles at once (or queues the job).
  Warnings on the page: an address in both an allow and a blocklist (the allowlist wins; the overlapping ranges are listed),
  an allow entry wider than /16 (/32 for IPv6), an allow entry in the carrier-grade NAT range `100.64.0.0/10` or inside a mobile
  operator AS, a block entry that covers a verified crawler seen in the recent logs, and a list changed but not yet compiled.
- **CAPTCHA** (Settings tab and a rule action) — Settings -> **CAPTCHA**: the GD status ("CAPTCHA unavailable (GD not installed)" when it is missing),
  a **live preview image** drawn with the values typed in the form (*Update preview*; nothing is saved), the level, every individual value, the per-IP budget,
  the proof-of-work switch, the escalation score, CAPTCHA instead of the device 429, and the **weight of each headless signal**, each with a tooltip.
  The CAPTCHA page texts are in the Strings tab. Rules get the action **Image CAPTCHA**; the form warns when GD is missing, and the **impact preview** shows
  how many of the matching requests would get a CAPTCHA (HTML, gated, no CAPTCHA-level token, not exempt, not allowed, not a verified crawler). Sample images:
  ![level 1](img/captcha-level-1.png) ![level 3](img/captcha-level-3.png) ![level 5](img/captcha-level-5.png).
- **Overrides and Identity** — a deny override for an address (or a device seen on an address) inside an *enforced* IP allowlist has no
  effect, because the allowlist is checked first: the page shows a warning with a link to the list, and so does the flash right after the deny
  is created.
- **Audit** — the append-only trail, searchable (filters: event, user, text; each include or exclude).
- **Jobs** also has a **File permissions** card: group- or world-writable files and directories, cron scripts without the execute bit and secret files readable by everybody, each with the exact commands (cached one hour, **Scan again**, recomputed after an update). The same findings are dashboard alerts.
- **Users** (administrators) and **My account** (everybody) — see [Users and roles](#users-and-roles).
- **Update** — install a newer version from the GitHub ZIP, review it, apply it with your password, roll it back. See [Update from a ZIP](#update-from-a-zip).

## IP feeds

IP lists -> **Feeds** (admin only). A feed has a name, an HTTPS URL, a format (auto-detect, plain text, Google JSON, any JSON), a **destination**, a mode (for an
allowlist), a schedule (manual, daily, weekly, monthly), enabled, a note and, for an allowlist, "accept entries wider than /16 (this feed only)". Every field has a `?` tooltip.
The five presets fill the form with the recommended destination: Google common crawlers, UptimeRobot and Torob (weekly) -> allowlist; ArvanCloud and Cloudflare -> trusted CDN ranges.
Every preset URL (these five and the six crawler range lists) is in one list, `GP_FEED_PRESET_URLS` in `panel/feeds.php`, https only, checked against each
operator's documentation when it changes (2026.12.14: Google's crawler list moved to `/static/crawling/ipranges/`, UptimeRobot's to `cdn.uptimerobot.com`).
A preset only fills the form of a new feed: a feed added before keeps the URL it was saved with; edit its URL when the operator moves the list.

**Warning, shown on the tab and next to a CDN feed that points at an allowlist: CDN ranges do not belong in an allowlist.** If the site is behind that CDN every visitor arrives
from those addresses, so an allowlist would allow the whole site; even if it is not, anyone can send requests from those networks (Cloudflare Workers, WARP) and bypass the guard.
For a CDN the site sits behind use *Trusted CDN ranges* (it only decides whose `X-Forwarded-For` is believed); for a CDN the site does not use, usually add no feed.

The table shows per feed: destination (and the managed list `feed-<id>`), schedule, last run and last good run, the result (added / removed / unchanged, entries, IPv6 dropped,
invalid lines, HTTP status, bytes, duration, format), the error and the number of failures in a row, a **held** update (with *Apply the held update* / *Discard it*) and entries
**held by the cap** (with samples and *Accept them for this feed*). *Update now* fetches in the request (up to about 25 s). Results appear in the row's own section.
A failed fetch keeps the last good entries and is tried again the next day, whatever the schedule; the Overview warns after 2 failures in a row, and while an update is held. The destination cannot be changed after creation.
The managed allowlist is shown in the Lists tab with its own name and cannot be edited there. The Settings -> Network group shows `cdn_ranges_feed` (filled by feeds; the next update replaces a hand edit).

**"The server refused the version of HTTP"** (426): until 2026.12.38 the panel asked over HTTP/1.0, which `crawler.torob.com` refuses. It now speaks HTTP/1.1. A site that wants something newer still needs
*Paste or upload a list*. **"The answer was cut off or damaged"**: the download was shorter than announced or its chunks were broken; nothing of it is used and the last good entries stay.

**A server that cannot reach the site** (`crawler.torob.com` answers only from inside Iran): open the URL in a browser that can, save or copy the answer, and use *Paste or upload a list* on the
row of the feed (allowlist and crawler range feeds). It is checked like a download and shown as added / removed / unchanged; nothing changes until *Apply*. Set the schedule to *Manual*, or the
daily attempt fails and the Overview warns. Save the feed first: the form is on its row.

Crontab: `27 3 * * * bash <install-dir>/scripts/analyzer-cron.sh feeds` (PHP only; once a day is right for every schedule). Without it only **Update now** fetches. See README Part 2, *IP range feeds*, for the fetch rules (SSRF guard, redirects, size cap), parsing and the hold / cap semantics.

## Dashboard, job health and alerts

The layout (12-column grid, spans per card at each breakpoint), the charts, the colours, the `dash` snapshot keys and the empty states are specified in [15-DASHBOARD.md](15-DASHBOARD.md). Since 2026.11.46 the page starts with a plain-language summary, four cards, the people-and-bots chart, the biggest bots, the networks and *Needs your attention* ([15.0](15-DASHBOARD.md#150-the-page-top-to-bottom-20261146)); the cards described below are under the collapsed **Details** section. The ordering below still holds: alerts are live, the reports come from the snapshot.

The Overview is ordered by importance. Anything that decides an alert is read **live** (a file stat or a small read, one
cheap Redis command), never from the snapshot, because the snapshot job is one of the things that can die.

1. **Needs attention** (only when something is wrong; critical red, warning amber, each with an Open link): web exposure;
   Redis down; rows logged in degraded mode in the last 15 minutes; new `guard-errors.log` lines; a background job failing,
   late, or "did nothing useful", or a required job that never ran; panel jobs stuck in the queue (older than 5 minutes);
   free disk below `log_min_free_mb`; logs over the cap; no snapshot or a stale one; analyzer and panel time zones differ;
   **PR 1:** `rules.json` invalid, `rules.cache.php` older than `rules.json` (the guard then reads the JSON on every request);
   **PR 2:** a GeoIP database missing or corrupt while a geo rule is enabled (critical), older than 45 days (warning);
   **PR 6:** a CAPTCHA rule, escalation or the CAPTCHA device budget is enabled but GD is not installed (warning, opens Settings);
   **PR 5:** a compiled IP list file missing or corrupt while its list is enabled (critical), the last IP list compile failed or its
   worker job failed (critical), entries dropped by the safety caps (warning; **critical** when an allowlist lost an entry wider than /8),
   lists changed more than 10 minutes ago and still not compiled (warning);
   `secret` or `holdout_salt` still the placeholder; Redis not on `maxmemory-policy noeviction` (read with `CONFIG GET`, unknown
   when forbidden); crontab entries missing (critical), disabled, pointing at another install, running too rarely, or
   `GV_PYTHON` missing or invalid (warnings).
2. **Protection state:** the kill switch (prominent), each enforce toggle, enabled rules by mode and action, and a global summary:
   *monitor only* (also when `secret` is the placeholder, which forces it), *partly enforcing*, *enforcing*.
3. **Last 24 hours:** requests, allowed, blocked (403), rate-limited (429), challenged, challenge success rate, rule hits, (plus a CAPTCHA row when there was CAPTCHA activity: shown, solved, failed attempts, expired, solve rate, median solve time; a rate near 100 % with very short times looks like a solving service)
   honeypot hits and degraded rows, each against the 24 hours before (from the snapshot).
4. **Top lists** (each entry opens the Logs page with the matching filter): rules by hits, reasons, addresses, devices and
   User-Agents being acted on, countries (needs *log country*), paths hit by blocked clients.
5. **Details** (collapsible): the job table, data pipeline, log storage, system status, signals, models, coverage and charts.

A **Cron setup** card shows when a required job has never run or the crontab check found a problem: the exact lines to add for
what is missing, built from this install's real directory and starting with the `GV_PYTHON=` line, and the command to open the
editor (`crontab -e`).

**The web server's PHP (Jobs page, card *The web server's PHP*).** PHP version, `opcache.enable`, `opcache.validate_timestamps`, `opcache.revalidate_freq`, GD, ZipArchive and zlib,
read **inside the panel request**, so they describe the PHP that serves the site (`php -i` over SSH shows the command-line PHP, which can differ). With
`opcache.validate_timestamps = 0` the Overview raises a warning: PHP keeps the old code after an update and after a change of rules, lists or settings
until OPcache is reset or PHP restarts (the updater and the panel do call `opcache_invalidate`, which only reaches the pool that serves the panel).

**Classifier labels.** The Models page (classifier card) and the Overview details show how far the supervised classifier is from having enough labels: `0 / 50 positives`, the count per source (honeypot hits, refuted
crawler claims, operator ground truth), the number of human-labelled sessions and a link to *Classifier labels: how each source is set up* in `docs/08-ANALYZER-PHASES.md`. Every nightly run records it.
A classifier skipped for lack of labels is an **informational note** on the job (Jobs page, shown as *Notes*), not a "did nothing useful" warning, as long as the rest of nightly scored devices and wrote reputations;
a run that did nothing else keeps the warning. **File permissions** scans every file of the install except `.venv`, `.git` and `logs/` (analyzer data files and dotfiles included), always the same set; a directory
the PHP user cannot read, or a tree too large to finish, makes the scan **incomplete** (own alert) instead of claiming "No permission problems found".

**Skipped by lock.** A job whose only firings so far were skipped because the write lock was busy has the state **skipped by lock** (not "never ran, check the crontab"):
the Overview alert says the crontab is fine, names the job that held `analyzer/.write.lock` when known, and a job that is late because its last firing was skipped says so too.

**Running and stuck** (2026.12.32). One run of the **Panel job runner** can take far longer than its minute (it drains up to 4 queued jobs; a training alone
takes minutes), and the firings meanwhile are skipped by its own lock, `analyzer/.worker.lock`. Such a skip records since when the live run holds that lock
(`analyzer/.worker.lock.holder`, trusted only while its process is alive): the job reads **running** ("Running since 14:05 UTC" on the Jobs page), raises no
alert, and jobs waiting behind it are not a stuck queue. **Next expected** says "after this run" meanwhile: "last success + interval" is often already past. After **one hour** (`GP_JOB_RUN_MAX`, 4 jobs of 15 minutes) it reads **stuck**, critical for a required
job. A run that died leaves no live holder, so the job is *late* as before; so is one cron no longer starts. Other jobs skipped by their own lock work the same.
The crontab check accepts entries prefixed with `sleep N;` / `sleep N &&` and the `PATH=`, `SHELL=` and `MAILTO=` lines. The Overview *Cron setup* card shows only when a required job
never ran; with nothing to add it gives the reason instead of an empty box. *File permissions* shows the real age of the scan ("not scanned yet" without one).

**Jobs page.** The crontab check runs `scripts/cron-check.sh` through `proc_open` (argv array, stderr to `/dev/null`, 3 s read limit,
SIGTERM then SIGKILL after 1 s for a child that hangs); the result is cached in `analyzer/.cron-check-live.json` for 5 minutes, so the Overview
and the Jobs page never start a process per view, and **Check again** (CSRF, audit-logged, once per 30 s for everyone) refreshes it. If the live check cannot run,
the copy the cron wrapper writes is shown. A table per job (state, last success, last failure, next expected run, first line of the last error; the
expected interval is editable in Settings -> Analyzer), the crontab check, the queue (length and age of the oldest job) and the
jobs started from the panel (they now record exit code, duration, warnings and the result of a training run). A job's detail
shows the captured error text (secrets redacted, shown escaped), the last runs from `logs/jobs.log`, and **Mark this error as
seen** (audit-logged: it silences the alert for that failure; a newer failure raises it again). `proc_open` is used in exactly
one place, with an argv array, to run `scripts/cron-check.sh`.

## Autopilot (2026.12.36)

One setting (*Off* / *Preview* / *On*) and one page, `?r=autopilot`. It lists what Autopilot did, why in one sentence, when it ends, and *Undo*; in Preview, what it would have done over the last 7 days, with links
to the requests. The Monitoring operator sees the page and changes nothing. The logic is in `panel/autopilot.php`, run by the search index job after the groups are counted. Everything else:
[17-AUTOPILOT.md](17-AUTOPILOT.md).

**Reading allowance** (2026.12.42), a card on the same page: its own *Off* / *Preview* / *On*, the free part (measured, your cap, and on whom it was measured), whom it asked or stopped (in Preview: would have), the price watchers with how many of the same products on which days, *Undo* per client, and in Preview the product and listing pages that scripts loaded and the shared and mobile addresses with the most pages. Each list has a CSV file. The numbers and
texts are in Settings -> *Reading allowance* and *Texts*. `panel/allowance.php`, `panel/views/allowance_card.php`.

**The alert that a limit blocks a visitor who may be a customer** shows under *Why* what these visitors did in 24 hours: page views and AJAX requests apart, different product and listing pages, how many different products they put in the basket (known for requests since 2026.12.42: the log field `bp`),
and whether they opened the same products on the 6 days before.

## Order confirmation (2026.12.33)

The shop's PHP can mark a payment it has verified with `gv_confirm_customer()` ([16-ORDER-CONFIRMATION.md](16-ORDER-CONFIRMATION.md)). The
panel reads these marks from the daily logs of the last 30 days (kept in `marks.json` in the panel's data, read again only where a file grew).

* **Health and jobs, card Order confirmation:** *Connected* (a visitor was marked), *Server calls only* or *Not connected*; the marks of the
  last 24 hours (from a customer's browser, from a server, from staff) and the time of the last one.
* **Cases:** a block that stopped a confirmed customer is a *Possible false positive* with the evidence *Confirmed customer*, listed before
  the others, raised for a single stopped request, whatever their score or basket use; *Keep the block* stays preselected. A solved CAPTCHA
  without a mark stays *Likely customer*. A case you kept earlier comes back when a confirmed customer is stopped.
* **Monitored rules and lists (2026.12.35):** one that matched a confirmed customer in the last 7 days is never *Ready to activate*; the alert, *Details* and
  the rule editor name them and link to their requests.
* **Visitor page and request details:** the sign *Confirmed customer: your shop verified a payment*, or a note that the payment of this request
  was sent by a server or by staff.
* **Models:** says whether order confirmation is connected for the classifier's labels.

## Layout, tabs, tooltips and filters

* **Width.** The content is up to 1680 px wide (fluid below that); card grids use 1 column on a phone, 2 from
  1024 px and 3 from 1500 px; tables scroll inside their card, never the page.
* **Tabs.** Settings has one tab per group (enforcement ... analyzer, GeoIP). The GeoIP page has
  Databases / Sources and upload / Lookup tester. (The Rules editor has no tabs: one page with the sections *When*, *Then* and
  *More settings*, 2026.11.55.) One form, one Save button:
  a rejected save opens the tab that holds the first error and puts an error count on every tab with errors.
  The active tab is kept in the URL hash (`#set-limits`). Without JavaScript every section is
  shown, stacked. Keyboard: arrow keys, Home and End (`role="tablist"`).
* **Static assets and caching.** Every asset URL the panel emits goes through `gp_asset_url()` (`panel/ui.php`): `assets/panel.css?v=<VERSION>-<8 hex of the file's contents>`, computed once per request; the fonts are declared in `views/layout.php` (not in `panel.css`) so their URLs are versioned too. The URL changes exactly when the file or `VERSION` changes, so a browser or LiteSpeed can never show an old copy after an update (the first page load after an update already carries the new URLs). `panel/assets/.htaccess` lets a **versioned** request be cached for a year (`public, max-age=31536000, immutable`) and makes an unversioned one revalidate (`no-cache`); nginx: README §2.6. Every panel response carries `Cache-Control: no-store` and `X-LiteSpeed-Cache-Control: no-cache` (LSCache caches on its own header). The guard's challenge and CAPTCHA pages are self-contained (inline CSS and script, `data:` images): they load no static asset, so there is nothing to version. panel-selftest fails on a view, a script or a stylesheet that names an asset any other way.
* **Tooltips.** A `?` next to every setting, rule field, GeoIP field and filter. The text (lang.php key
  `tip_<name>`) says what the field does, a safe value, and the risk of a wrong one. It opens on hover, on keyboard
  focus and on tap; Esc or a tap elsewhere closes it. The bubble is `position: fixed` and placed from the button's rectangle, so a
  scrolling table or a card never clips it, and it stays inside the screen (`aria-describedby`, `role="tooltip"`). A filter's pick list is
  a button inside the value box; the operator and the box share one height. panel-selftest fails if a field has no text.
* **Row menus (2026.12.20).** A table row with more than three actions shows one action as a button and the rest in a "…" menu
  (`gp_row_menu()` in `panel/ui.php`). Today that is the **Lists** table of *IP lists*: *Entries* stays in the row; *Edit* (*View* for a
  read-only role), *Export*, *Switch off* / *Switch on*, *To Active* / *To monitor mode* and *Delete* are in the menu, in three groups, with
  *Delete* last and red. Each entry is the same link or POST form as before (same fields, CSRF token, route and the Delete confirmation),
  so the server sees no difference. The menu is a `<details class="dropdown" data-gp-dropdown>` like the header menus: it opens without
  JavaScript, and the layout script closes it on Esc (focus back to the "…" button), on a click elsewhere and when another opens. With
  JavaScript the list is `position: fixed` and placed from the button's rectangle (like the tooltips), so the table's scrolling box never
  clips it: below the button, or above it when there is no room, inside the screen; it closes when its row scrolls out of the table's
  box or under the header. Keys: Enter or Space opens, ArrowDown / ArrowUp move (and open from the button), Home / End, Tab out closes.
  The button is named "More actions: <list>" for a screen reader; below 1024 px it and its entries are 40 px tall. No other table has
  more than three row buttons: *Feeds* has three (*Update now*, *Edit*, *Delete*), the rest one or two.
* **Include / exclude filters.** Every list with filters (Logs, Rules, Overrides, Identity, Audit, GeoIP sources)
  has an operator next to each field: choice fields (action, token, status, reason, country, ASN, ...) are
  **is / is not** and take several values separated by commas (OR inside a field); text fields (path, User-Agent,
  search) are **contains / does not contain**; identity fields (address, device) are **is / is not** and an
  address also accepts a CIDR (IPv4 or IPv6); score ranges keep no operator. Fields are AND-ed. The query string
  keeps the field names and adds `<key>_op=not` (absent = include), so older links keep working, and paging, the
  CSV export and *Share link* keep the operators. Active filters show as removable chips above the table, an
  exclude one marked "is not" / "does not contain". An exclude filter can scan more lines before it finds rows; the
  existing "scan limit reached" notice appears when a cap is hit.
* **Query-string filters (2026.11.47).** Live traffic and Requests have *Query string* (`qs`, with `qs_op` = `is` / `not` / `re`;
  absent = contains) matched on the raw logged query (the `q` field: not decoded, at most 100 characters, redacted values hidden; `is (none)` =
  no query), and *Query parameter*: a name (`qpn`, exact) plus contains / is / does not contain on its decoded value (`qp`, `qp_op` = `is` /
  `not`). A name alone finds requests that have the parameter; "does not contain" also lists requests without it. Example: `route` contains
  `psprosms`, `_route_` contains `product/`. A regex is a PCRE pattern, bare (`route=ps.*sms`) or between slashes with flags (`/route=PS/i`); one
  that does not compile is reported under the field and matches nothing. Both ride along in Export CSV, *Share link*, the day pager and the
  removable chips; Live traffic draws chips for all its filters and its *Top right now* panel has a *Query strings* list that adds the filter.
* **Clean filter URLs (2026.11.47).** Every GET form of the panel leaves empty fields out of the address, and sends an operator (`<key>_op`) only
  when its value field is set and the operator is not the default (a small script in the layout disables those fields for the moment of the
  submit). Without JavaScript the empty fields are sent and the server ignores them, as before, so old links with empty parameters keep working.
* **log_skip_ips notice (2026.11.47).** With `log_skip_ips` set, Live traffic and Requests say "Requests from N networks in log_skip_ips
  are never logged (Settings > Log storage)". When the *IP address* filter (is) falls inside one of its entries, the page says so instead of an
  empty table. The *Network (ASN)* filter of Requests looks up the address of a row that has no `asn` (a request a blocklist stopped is written
  before the GeoIP lookup), so those rows are found under their network too.
* **Pick lists.** A choice field has the plain text box (comma list, any value can be typed) and, with JavaScript, a *Pick values* button that opens a
  checkbox list of the usual values (and `(none)` where the field offers it). Ticking a box writes the value into the text box; typing updates the
  boxes; Esc or a click elsewhere closes it and Esc returns focus to the button; boxes are 40 px tall for touch; it follows the light and dark themes.
  It replaces the browser `<datalist>`, which is not a multi-select. Without JavaScript the button stays hidden and the text box works as before.
* **Logs filters added.** *Method* (`GET`, `POST`, `HEAD`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`, or any typed value; always present, so "is not POST"
  includes every other row). *IP list at request time* (`ipl`: `allow`, `block`, `(none)` = on no list) and *IP list name* (`ipln`): read from the row's
  reason codes `IPL_ALLOW:<id>` / `IPL_BLOCK:<id>` (a monitor list logs `SH_IPL_*` and counts too), so they describe the request **when it was made**, not
  today's list contents. A row in an allow and a blocklist matches both kinds. Several values are OR-ed; "is not" excludes rows that match any of them and
  keeps unlisted rows. All three keep their operator through paging, the CSV export and *Share link*, and show as chips.
* **IP list colours.** *Allow* is blue and *Block* is red wherever a list type shows: the new-list buttons and the Save button of the editor
  (`gp-btn-info` / `gp-btn-danger`), the type badge in the lists table, the compile table, the lookup tester, the Overview summary, and the
  `IPL_ALLOW` / `IPL_BLOCK` (and `SH_`) reason badges on Requests, Look up a visitor and the Overview top reasons. The word is always printed too, never colour alone;
  panel-selftest computes the contrast of every pair from the tokens (at least 4.5:1, light and dark).
* **Messages in context.** The result of an action is shown **in the section where the button is**, not at the top of the page. Every POST action maps to a
  section id (`gp_post_section()` in `panel/ui.php`); the view draws the result with `gp_msg('<section>')` (`role="status"` for ok / warning, `role="alert"`
  for an error); the redirect after the action ends in `#msg-<section>`; a small script scrolls the message into view (if it is not already) and focuses it,
  and a message inside a hidden tab opens that tab. A message whose section the page does not draw falls back to the top of the page (`#msg-top`), so
  none is lost. Without JavaScript the fragment still scrolls. Sections: killswitch; identity-override; override-add / override-list / one per row (extend);
  rule-editor, rules-list, rules-file; geo-upload (upload, compile), geo-sources (delete), geo-status (rollback); ipl-editor, ipl-lists, ipl-compile,
  ipl-status (rollback); replay-actions; models-ml / models-clf; settings-save, settings-reset; config-file; users-create, users-unlock, users-list,
  one per user row; account-password; update-upload (upload, discard), update-apply, update-verify, update-history (rollback); jobs-cron (*Check
  again*), jobs-perms, jobs-detail (mark seen), jobs-start. Login and logout keep their own message in the login card.
* **Empty values: unknown versus known.** What an empty value *means* decides how a filter treats it.
  * **Unknown** (the information does not exist): country and ASN (no lookup ran, or none found; ASN 0), the outcome
    status (`capture_outcomes` off or no outcome line), the bot verdict (`botv`, no bot claim). Like the rule engine's
    unknown country, a row **without** the value matches **neither "is" nor "is not"**: "country is not IR" lists
    only rows whose country is known and is not IR, so counts are not inflated by rows that were never looked up.
  * **Known empty** (the empty value is a fact): reasons (a row with no reasons has none), the device id (no device =
    a token-less client), the operator override (none was set), and, on the Rules table, a rule with no country /
    ASN condition. These are plain include / exclude and an empty value equals no real value, so "reason is not
    UA_EMPTY", "device is not X" and "override is not deny" **include** those rows.
  * **`(none)`** (offered in the pick list, explained in the tooltip, valid on all of these fields) means "empty":
    **is (none)** lists those rows, **is not (none)** lists the rows that have a value, and it can be mixed into the
    comma list (`cc=IR,(none)` = Iran or unknown; `reason=(none),UA_SCRIPT` = no reason or UA_SCRIPT).
  * Fields every row always has (action, address, path, User-Agent, token, shadow, holdout) are plain include /
    exclude and need no `(none)`.
  `(none)` survives paging, the CSV export link and *Share link*.

## Users and roles

Pages: **Users** (administrators only, `?r=users`) and **My account** (every role, `?r=account`).

| Role (label) | Can see | Can change |
|---|---|---|
| **Administrator** (`admin`) | everything | everything, including **Users** and **Update** |
| **Monitoring operator** (`operator`) | every report and page an administrator sees, except secrets, the raw **Config file** page, **Update** and **Users** | **nothing** in the protection: no form of any kind, except signing out, changing **their own** password and **their own** saved filters (2026.11.53) |
| **Demo** (`demo`) | only high-level numbers: the Overview's request counts and trends, the protection state and counts of rules, lists and jobs. Never an address, device, User-Agent, path, rule pattern, list entry, log row, error text, file path, setting or another user's name | nothing except signing out |

**Users page.** List (username, role, enabled, created and by whom, last sign-in and address) with include / exclude filters (role, enabled, username contains) and a
tooltip on every field. Per row: set role, disable / enable, reset password, delete (browser confirmation). *Create a user*: username (`[a-z0-9._-]{3,32}`, lowercased,
unique case-insensitively), role, first password (at least 12 characters, not the username). Rules: you cannot disable, demote or delete yourself; the last enabled
administrator cannot be disabled, demoted or deleted; disabling, a role change and a password reset end the user's sessions at once (`session_version`); a disabled user
gets the generic login failure. Every action is audited (`user_*`: actor, target, before / after, never a hash).

**Clear a login lockout** (card on the Users page, admin only; the card first shows the panel-wide counter, whether it is locked and the minutes left, and how many user names and addresses are at their limit; the Overview shows a warning while the panel-wide limit is reached): a username, an address, or *everything* (all per-username, per-address and panel-wide counters).
The result is audited (`login_unlock`: actor, what was cleared). The same from the shell when nobody can sign in: `php panel/setpass.php --unlock-user NAME |
--unlock-ip ADDRESS | --unlock-all`. A browser that already signed in as that user once is also covered by the known-device cookie (see the security table).

**My account.** Role, last sign-in, and *Change password* (current password required; 12 characters minimum; your other sessions end, this one stays signed in).
Read-only roles can use this form.

**Permission table** (route, GET minimum role, POST minimum role; anything not listed: administrator):

| Route | GET | POST |
|---|---|---|
| `dashboard` | demo (the Demo role gets the aggregate view) | admin (kill switch) |
| `account` | demo | demo for `do=password`, admin otherwise |
| `logout` | demo | demo |
| `logs` | operator (CSV export and share links included) | admin |
| `live` | operator (the page and its JSON poll are GET reads of the log) | admin (none used) |
| `identity` | operator | admin (quick block, mark seen) |
| `overrides`, `rules`, `geo`, `iplists`, `replay`, `models`, `settings`, `jobs`, `audit`, `captcha_preview`, `captcha` | operator (the test and lookup boxes, exports and the CAPTCHA sample are GET reads) | admin |
| `config_file` | admin (raw overlay editor) | admin |
| `captcha_reach` | admin | admin |
| `update` | admin | admin |
| `users` | admin | admin |
| `export` | admin (the page; the file carries every setting and report) | admin (the download) |

A test reads every route of the router and fails when one has no explicit entry in `gp_acl_map()`; another walks every route x GET / POST x role (and logged out).

**The Demo dashboard** is rendered from a separate server-side view model (`panel/demo.php`): KPI numbers and their change against the previous period, the protection state
(*Monitoring*, *Partly enforcing*, *Enforcing*) and counts (rules, IP lists, jobs healthy / unhealthy). No address, device id, User-Agent, path, query string, country or ASN of a
client, rule pattern, list entry, log row, error text, file path, host name, setting value, audit entry or other user name is ever read into it. The banner *Demo mode — sensitive
data hidden* is shown on every demo page.

**Operator and secrets.** `secret`, `holdout_salt`, the Redis password and the panel's password hashes never appear on a page an operator can open (Settings shows only whether
a secret is set; the raw Config file page is administrator only; the overlay whitelist contains no secret key, so the audit trail cannot hold one).

**Storage and migration.** `panel/users.json` (see [README §2.12](../README.md#users-roles-and-the-permission-map)); migrated from `panel/panel.config.php` on first load; a damaged store
fails closed. **Recovery:** `php panel/setpass.php` (creates or resets an administrator and re-enables it; can move a damaged store aside; optionally logs out every session).

## Update from a ZIP

Admin-only page **Update** (`?r=update`; an operator or demo user gets HTTP 403). It applies the GitHub ZIP of this repository (Code, Download ZIP, or a release ZIP) and
can undo it. The installed version is the `VERSION` file at the repository root (shown in the footer of every page and on this
page); `CHANGELOG.md` lists what changed, newest first.

| Step | What happens | Changes the install? |
|---|---|---|
| Upload (POST, CSRF) | The ZIP is read, every entry validated, every PHP file parse-checked (`token_get_all` with `TOKEN_PARSE`), the plan computed. Audit: `update_upload` or `update_refused`. | No (staged in `updates/pending/`, discarded after an hour) |
| Review | From and to version, added / changed / removed / protected files, the changelog between the two versions, warnings (downgrade, same version, `.git`, `requirements.txt`, cron scripts, first ZIP update). | No |
| Apply (POST, CSRF, **password again**) | Manifest + backups, recovery scripts, `guard.off`, atomic file swap, OPcache invalidation, then the health check in a fresh request. Audit: `update_apply`, `update_verified` or `update_failed`. | Yes |
| Roll back (POST, CSRF, browser confirm) | Restores the backup of that update and of every newer one. Audit: `update_rollback`. | Yes |

A wrong password counts as a failed login (the same limiter) and writes `reauth_failed`. A downgrade, the same version and a `.git`
directory each need an explicit tick before **Apply**.

**Never overwritten, never deleted.** The list lives in one file, `panel/update-protected.txt` (the updater reads it; the copy
inside the ZIP is read too and a file protected by either is skipped). On top of it, every pattern of the installed and the shipped
`.gitignore` protects a file. `.htaccess` and `.gitkeep` files inside the data directories stay updatable.

```
guard/config.php
guard/config.local.json*
guard/staff.key.php*
guard/captcha.keys.php*
guard/config-backups/
guard/rules.json*
guard/rules.cache.php*
panel/panel.config.php
data/panel/
panel/users.json*
panel/audit.jsonl
panel/jobs-seen.json*
panel/.ratelimit/
panel/*.log
guard.off
lists/*
geo/*
logs/*
analyzer/model.joblib*
analyzer/clf.joblib*
analyzer/*.candidate
analyzer/*.csv
analyzer/snapshot.json*
analyzer/ground-truth.txt
analyzer/.autopilot-labels.json*
analyzer/reports/
analyzer/.jobstatus-*
analyzer/.jobstate-*
analyzer/.cron-check*
analyzer/.perm-check*
analyzer/.lastrun-*
analyzer/.laststats-*
analyzer/.clf-shadow.json*
analyzer/.clf-history.json*
analyzer/.rule-hits.json
analyzer/.venv/
analyzer/venv/
.venv/
venv/
__pycache__/
*.pyc
.git/
updates/
```

**Limits.** ZIP up to 30 MB (and what PHP allows: the smaller of `upload_max_filesize` and `post_max_size`, shown on the page; since
2026.11.49 the page warns "This server accepts uploads up to N MB (PHP upload_max_filesize / post_max_size). Raise it in php.ini or
the hosting panel." when PHP's limit is the smaller one and below 10 MB, e.g. PHP's default 2 MB), at most
3000 files, 10 MB per file, 100 MB unpacked. Allowed top-level folders: `guard`, `panel`, `analyzer`, `scripts`, `docs`, `geo`, `lists`,
`logs`, `updates`; allowed types: `php py sh md txt json css js woff2 ttf png tpl` and the names `.htaccess .gitkeep .gitignore VERSION LICENSE`.
Refused: `..`, absolute paths, backslashes, drive letters, symbolic links, encrypted or ZIP64 entries, duplicate paths, `.git/`.

**The health check.** `updates/verify.php` (written from the *old* code before the files change) loads the new guard and panel in a fresh
request and runs one synthetic request in dry-run mode (no log row). Failure, including a fatal error that kills the request, rolls the
update back automatically; the result page says so. The check does not depend on one web path: if the browser never gets there (a web server rule blocks
`recover.php`, the tab is closed), the Update page shows a red banner with **Run the check now**, which runs the same code inside the signed-in panel request, and
`php <install-dir>/updates/verify.php <stamp>` does it from the shell. An update that waits for its check for more than 2 minutes raises a **critical alert** on the
Update page and the Overview that says the guard is OFF (while `guard.off` exists) and shows that command.

**Recovery when the panel is broken.** After a good check the result page shows a **recovery token once**: valid 24 hours, single use,
stored only as a hash in `updates/recovery.json`. Web: `<panel-address>/recover.php?token=<token>` (an empty 404 without a valid token).
Shell: `php <install-dir>/updates/rollback.php` (`--list` shows the updates, a stamp rolls back that update and all newer ones).
Both use the same script, `updates/rollback.php`, written from the old code before the update, with no dependency on the new code.

**File modes.** The updater never relies on the modes in the ZIP: directories it creates are 0755, files 0644, `scripts/*.sh` 0755, nothing is group- or world-writable (the manifest counts the corrections). Files that did not change are corrected as well; the code directories lose group / world write; `logs/`, `lists/`, `geo/` and `updates/` keep their mode. Protected files are never touched. The result page runs the permission check (below).

**After the update.** When `analyzer/requirements.txt` changed the result page offers a button; only when an administrator presses it (POST, CSRF, audited as `update_pip_queue`) the panel queues the worker job `pip_sync`
(`<python> -m pip install -r analyzer/requirements.txt`, 10 minute limit, output in the job log; a failure raises an Overview warning).
The page prints the exact SSH command as well. The crontab check runs and any missing line is listed.

**Web access.** `updates/` is denied like `guard/` (`updates/.htaccess`, listed in `scripts/exposure-check.sh`); the only web path into it is
`panel/recover.php`, which needs a token. See [13-PANEL-WEB-ACCESS.md](13-PANEL-WEB-ACCESS.md).

## Export (2026.12.16)

**System -> Export** (`?r=export`, administrators only: an operator or demo user gets HTTP 403 and no menu entry) writes one JSON
file with every setting and the key reports, made to be given to an AI tool for analysis. Code: `panel/export.php` (builds the file),
`panel/views/export.php` (the page).

**The page.** Four lines say what the file holds, that secrets are never in it, that addresses and device ids are masked by default
and that it shows the moment of export. Two options: **Report window**, *Last 24 hours* (default) or *Last 7 days*, and **Mask IP
addresses and device ids** (on by default). **Export** is a POST with the CSRF token; the file is built in that request and downloaded as
`bot-guard-export-YYYYMMDD-HHMM.json` (the panel's time zone). Nothing is written on the server except one audit log line,
`export_downloaded` (key *Export downloaded*, new value: window, `masked` yes / no, the file name). A POST without a valid CSRF token
shows the page again with *The request was not valid* and makes no file. A POST without the mask field is masked.

**The file** (UTF-8, pretty-printed; a byte that is not UTF-8 in a log value becomes U+FFFD) has six top-level keys:

| Key | What it holds |
|---|---|
| `meta` | `export_format_version` (1), `bot_guard_version`, `generated_at` (ISO 8601 with the offset), `panel_time_zone` (name, offset), `window`, `masked`, `exported_by`, and a few `about` lines that explain the file to its reader. |
| `settings` | `values`: every setting by its dotted name (`enforce.block`, `limits.window`, `analyzer.purchase_routes` ...) with its effective `value`, its `source` (`default`, `config_file` = `guard/config.php`, `panel` = the overlay written by Settings and the Config file page), whether the panel can edit it and its type. Then `rules` (every rule with its hits 24 h / 7 d / last hit and, in monitor mode, the rollout numbers), `ip_lists` (name, type, mode, status, entry count, hits 24 h / 7 d, last hit; the entries themselves only for a list of at most 200 entries), `auto_updated_lists` (URL, destination, schedule, last run, result, entries, `source` download / manual), `temporary_decisions` (from Redis, at most 1 000), `never_check` (`exempt_paths`, `exempt_params`, `exempt_params_paths`), `known_bots`, `preview_bots`, `bot_suffixes`, `bot_asns`, `bot_ranges`, `purchase_routes`. |
| `reports` | What the Overview shows, from the analyzer snapshot (no log is read): the snapshot's age, `totals` and `per_hour` (people, unverified, bots stopped / let through and every action per hour), the `headline` (the summary sentence, the four cards, the KPI tiles against the previous window, the protection state), `biggest_bots`, `where_requests_come_from` (per network, the people / unverified / bots split with the network's name and kind), the JS challenge and CAPTCHA `funnel`, the `top_lists` (addresses, devices, User-Agents, paths, countries, networks), `busiest_address`, `score_reasons`, `rules_by_hits`, `ready_to_switch_on`, `score_distribution`, `response_status`, `signal_coverage`, `holdout`, `unverified_addresses`, `monitoring_exclusions`. |
| `models` | The Models card: labels per source (identities and sessions, bots and humans, per purchase route), the live and the candidate model of `ml` and `clf` (trained when, features, metrics, eligible or not and why) with every gate (`gate`, `label`, `measured`, `needed`, `result` ok / fail / not_enough_data, and since 2026.12.19 `detail`: what it was measured on), the next training and whether the candidate may be promoted. |
| `system` | Every background job (state, last success / failure, next expected, runs, failures, the last error), the job queue, the crontab check, Redis (reachable, endpoint, database, prefix, password on / off, circuit breaker), the guard (last error, errors in the last hour, degraded requests), log storage, the GeoIP databases (valid, age in days), the feeds that fail or wait, the permission scan, PHP, and the open alerts in the Overview's words. |
| `changes` | The newest 100 audit log entries, newest first, each with an ISO `time`. |

**The window.** The snapshot keeps 7 days only for the per-hour series (and so the totals computed from it) and for the rule and list hits.
With *Last 7 days*, `per_hour` has 168 hours and `totals` covers them; every other report keeps the analyzer's window (normally 24 h). Every
section has its own `window` field, so the reader never has to guess.

**Secrets.** Never in the file, not even in part. The settings `secret`, `holdout_salt`, `redis.password` and `challenge.test_key` are
`"[redacted]"` by name (with `set`: true / false). Then every string of the finished document (values and keys) is checked against every
secret value the install has: those four, the staff bypass key, the panel's session secret, password hash and password, every user's
password hash, and this request's cookies (16 characters or more) and CSRF token; a password hash is matched on its hash part. A string
that holds one of them, or any 12-character piece of one of 16 characters or more, becomes `"[redacted]"` as a whole. The value of a
URL or text parameter whose name says key, token, secret, password, signature or session (`?api_key=...`, `token=...`), a `Bearer` /
`Basic` value and a written-out key header (`X-Api-Key: ...`) are redacted in place. A user name and password in a URL are dropped.

**Masking.** With the box on, after the secret check, by field (`gp_export_mask_doc`). An IPv4 address keeps three octets
(`5.114.47.x`), an IPv6 address its first three groups (`2001:db8:5::x`), a device id its first 6 characters (`a1b2c3…`). AS numbers
and countries are kept.

* **Fields that hold an address or a device id** are masked as a whole: `ip`, `address`, an IP list `entry` (a CIDR keeps its prefix:
  `203.0.113.x/24`), `dev`, `device`, `identity` (a temporary override), the address and device top lists, the identity an override or
  label line of audit log names, and an object key that is itself an address or a device id (a look-up key).
* **User-Agent strings are never changed:** `ua`, `user_agent`, `user_agents`, the User-Agent top list, a rule's User-Agent condition
  and the crawler names (`bot`, `known_bots`, `preview_bots`). A browser version such as `Chrome/130.0.0.1` has the shape of an address
  and is exactly what a bot analysis reads.
* **Every other string is free text** (a rule note, a path, an error, a setting): an IPv4 address in it is masked only where it is
  **not** right after `/` or a letter, and an IPv6 address under the same rule. `from 203.0.113.9`, `?ref=203.0.113.9` and
  `(203.0.113.9)` become `203.0.113.x`; `Chrome/130.0.0.1`, `v1.2.3.4` and `/files/1.2.3.4` stay. Free text is not searched for device
  ids: 24 hex characters in a path are usually a database id (`/item/5f8d0d55b54764421b7156c9`).

**Tests.** `php scripts/export-selftest.php` builds a test install with known secrets placed where a careless export would copy them
(the settings, a rule note, `guard-errors.log`, a job's error, the audit log, a feed URL) and checks: valid JSON with every top-level
key; no secret value, and no 12-character piece of one, in the masked or the unmasked file; none of the install's addresses and device ids
in the masked file, all of them in the unmasked one; outside the User-Agent fields, no full IPv4 address in the masked file that is not
right after `/` or a letter; `Chrome/130.0.0.1` unchanged in a User-Agent while the same visitor's address is masked; an address inside a
rule note masked, a version in the same note not; a database id in a path kept; AS numbers and countries kept; the sections' contents and
windows; the audit log line; admin only. `scripts/panel-export-test.js` (run by `scripts/panel-layout-test.sh`) clicks Export in
Chromium and reads the downloaded file (masked 24 h, then unmasked 7 d, with the same User-Agents), posts without a CSRF token and with a
wrong one (refused, no file), checks the operator gets 403 for the page and for the POST, and finds both exports in the audit log.

### Queries (2026.12.44)

A second section of the same page, administrators only: paste the text with SQL queries that a reviewer sent, press **Run**, press
**Download** and send back one `.txt` file. Code: `panel/queries.php`, `panel/views/queries.php`, `scripts/queries-cron.sh`,
`scripts/queries.php`.

* **The text:** a line `-- name: <title>` before each query, one `SELECT` (or `WITH`, `VALUES`) per query. **Copy the schema** gives the
  reviewer the version, the days in the index, every table and column with its meaning, the row counts and the functions.
* **Daily report** runs `scripts/daily-report.sql.txt` instead of the text: Autopilot in force and ended, the reading allowance (asked, stopped,
  price watchers), CAPTCHAs by type and result, what blocked possible customers, the busiest devices and addresses, new groups, failed jobs.
* **The data:** the search index, the view `log` (requests, addresses, User-Agents and paths joined) and the table `panel` (name, JSON), which
  holds what the panel has stored: Autopilot, allowance, price watchers, groups, cases, rules, lists, feeds, settings, jobs, health, CAPTCHA
  numbers, payment marks without the order, 500 audit entries. Read it with `json_each(panel.json, '$.x')`: write `panel.json`, not `json`.
* **How it runs.** No web request runs a query. The page leaves a request in the panel's data directory; the worker's cron line, which looks every
  minute, starts `scripts/queries-cron.sh`, and that runs each query in a PHP process of its own under `timeout`, at idle priority. No new
  cron line, and no `proc_open`. So a run starts up to a minute after the click; the page shows the result by itself. The result (mode 0600)
  is deleted after a day.
* **Limits:** 60 s per query, 5 minutes per run, 50 queries and 100 KB of text, 300 rows per query (`panel.query_rows`), 900 KB per file (a query that is
  not the last may use half of what is left), 20,000 characters per cell, 256 MB of SQLite memory and of temporary file. What was cut or stopped is said at the query and at the top
  of the file. An error in one query does not stop the others.
* **Read only:** the file is opened read only, `query_only` is set, and an SQLite authorizer allows only `SELECT`, reading the tables of the
  schema, recursion and a list of functions. Not `ATTACH`, `PRAGMA`, `EXPLAIN`, extensions, `hex()`, `char()`, `unicode()`. It needs the PHP extension
  `sqlite3` for the cron job's PHP, or PHP 8.5 with `pdo_sqlite`; otherwise nothing runs and the page says so. It also needs the command `timeout`.
* **Privacy:** the secret check of the export on every cell, title and column name; Iranian mobile numbers become `[phone]`; the values of parameters whose name
  ends in token, key, authority, secret, password, signature or session become `[redacted]`. **Mask IP addresses and device ids** is off here.
  **What this cannot stop:** the rules look at the finished text, so a query that cuts a log value into pieces (`substr`) can still show the pieces. Run only
  queries from somebody you trust with your log. (The table `panel` is cleaned before a query sees it, so this does not apply there.) A bare ten-digit number that begins with 9 is taken for a phone number.
* **Audit log:** one `queries_run` line per run, with the titles, the masking and the SHA-1 of the text. A download writes none.

**What a run costs** (measured: an index of 3.6 million rows, 964 MB; the guard's web server with Redis, the index job and a query that never ends all on **one** CPU core for
60 s; about 400 new log rows a second for the index job). A guard request: median 0.6 ms and 95 % under 0.8 ms, as without the query; 99 % under 4.4 ms instead of
0.9 ms. The index job: 0.42 s instead of 0.28 s per 1,000 rows. The index's `-wal` file grows while a query reads (134 MB in that minute) and is
used again after it. A minute without a request costs one PHP start, about 20 ms. The daily report took 2.7 s.

Tests: `scripts/queries-selftest.php`, `scripts/panel-queries-test.js`.

## Request log search index (2026.12.18)

The Requests page searches **every retained day at once**, newest first, through a SQLite index of the JSONL log. Before, it searched one
day at a time and the operator clicked *Older* / *Newer* from day to day to find an address or a User-Agent. Code: `panel/logindex.php`
(the index: schema, ingest, retention, status), `panel/logsearch.php` (the search, the JSON answer, the Health and jobs card),
`scripts/logindex.php` (the job and its commands), `scripts/logindex-cron.sh` (one run, started by the worker), the views
`panel/views/logs_search.php`, `logs_rows.php` (the rows, shared with the day view) and `logs_ixdetail.php`.

**Three rules it keeps.**

* **The guard does not change.** It writes the JSONL log exactly as before and never reads the index. JSONL stays the source of truth;
  the index is a copy that can be deleted and built again from the logs at any time.
* **Only the background job writes the index.** No web request writes it, the storefront's least of all. The panel opens the file read
  only (`SQLITE_OPEN_READONLY`) with `PRAGMA query_only=1`; a search that needs a TEMP table for a long id list lifts `query_only` for
  those statements only, which still writes nothing to the file. The job is the one writer: see **One writer** below.
* **Nothing breaks without it.** No `pdo_sqlite` and no `sqlite3` extension, a SQLite older than 3.8.3, an index that is missing, being
  built for the first time, switched off or unreadable: the Requests page keeps its JSONL day pager and says why in one line, with a link
  to Health and jobs. All of this is detected at run time (`gp_lx_state`), never a fatal error.

**The file.** `logindex.sqlite` in the panel's data directory, next to `users.json` and `audit.jsonl` (`<install>/data/panel/`, config
key `panel_data_dir`, outside the web root; `GV_LOGINDEX_DB` overrides the path), mode 0600 (the `-wal` and `-shm` files too), WAL
journal, `busy_timeout` 5 s for the job and 3 s for the panel, `auto_vacuum=INCREMENTAL`. Beside it: `logindex.sqlite.status.json` (what
the last run did, read by the panel), `.request.json` (a button pressed on Health and jobs, read by the next run) and `.off` (switched off).

**The job.** No new crontab line. The worker line every install already has (`* * * * * bash .../scripts/analyzer-cron.sh worker`)
starts `scripts/logindex-cron.sh` in the background each minute, before the Python checks (a broken Python never stops the index).
`GV_LOGINDEX=off` in the crontab stops that. One run takes at most 50 seconds (`GV_LOGINDEX_BUDGET`) and is kept gentle on a shared
host, where on CloudLinux the job counts against the same LVE limit as the shop (see **Load on a shared host** below). It is recorded
like every other job (`analyzer/.jobstatus-logindex.json`, `logs/jobs.log`). Each run:

1. **Today and yesterday** (and every day the backfill has finished): reads each day's text from the byte offset it reached last time
   (the `files` table: day, file name, offset, sizes and times of the plain and the compressed file, a SHA-1 of the first line), complete lines
   only, in batches of 1 000 lines (one transaction each; see the limits below). A partial last line waits for the next run. An outcome line (`"o":1`, the HTTP status) is joined to
   its decision row by request id; a decision row waits for its outcome in the `pending` table (an hour at most in the live day).
2. **Rotation and gzip:** when the rotation compresses a day, the archive holds the same text, so the job goes on from the same offset
   inside the decompressed archive; late rows merged into an archive are found the same way, and the moment both files exist is handled
   (the plain file counts only when it is newer than the archive). A day whose first line changed (a replaced file) is read again from
   the start; a day whose files are gone is deleted from the index. A line that is not JSON is skipped and counted (`bad`).
3. **Retention**, once a day: the days older than `log_retention_days` are deleted from the index (in batches), unused User-Agents,
   paths and addresses with them, then `PRAGMA incremental_vacuum` gives the free pages back to the disk.
4. **The backfill**, when it was asked for: the older retained days, newest first, as much as the time allows; the next run goes on.

**The first build and the backfill.** The first runs index **today and yesterday** (a few minutes); until then the Requests page uses the
day pager and says "The search index is not built yet". Older retained days are added by the backfill, started either way:

* **Panel:** *System -> Health and jobs*, card **Request log search index**, button **Build for all retained days** (administrators).
  The card shows the progress (days done of all, rows, an estimate of the time left); **Cancel the build** stops it after the current
  batch. The worker runs it in the background, 50 seconds a minute.
* **Command line** (SSH, as the user that owns the install, from the install directory), faster because it is not split into minutes:
  ```bash
  php scripts/logindex.php backfill
  ```
  It prints its progress and can be stopped with Ctrl-C at any moment: the next run goes on where it stopped. It keeps the same limits
  as the worker's runs (below); `--throttle=100 --max-rows-per-second=0` lifts both on a server of its own.

**One writer.** The button, the command line and the worker's run each minute can all be started at the same moment; only one of them
writes the index at a time, and none of them waits on the others while holding anything:

* `gp_lx_run()` (`panel/logindex.php`) is the only code that opens the file for writing. It first takes an exclusive, non-blocking
  `flock` on `logindex.sqlite.lock`; when another process holds it, it returns at once with `lock=busy` and opens nothing. The
  worker's run then prints "Another index run is in progress; skipped." (its next firing a minute later tries again); the command line
  prints "another run holds the lock; waiting" and tries again every 5 seconds. A run that crashes loses the lock with its process.
* `scripts/logindex-cron.sh` also holds `flock -n` on `analyzer/.logindex.lock`, so two worker firings never even start PHP twice.
* The buttons on Health and jobs write only the small request file (`logindex.sqlite.request.json`), never the index. The run that
  holds the lock takes the request (renamed to a name of its own first, so a button pressed while it is being read is not lost) and
  acts on it. A backfill is stored in the index itself, so whichever run holds the lock next goes on with it: the command line and
  the worker's runs take turns on the same backfill, never on two.
* Inside SQLite the same holds a second time: WAL with `busy_timeout` 5 s, so the panel's read-only searches never block the writer and
  never see half a batch.

`scripts/logindex-writer-test.sh` (suite "logs index: one writer (concurrent runs)") starts all three at once against a growing log
and checks that no two runs ever held the lock together, that every row is in the index exactly once and that the file is intact.

**Load on a shared host.** The backfill reads millions of rows; it must not take the CPU, the disk or the LVE limit from the shop's
own PHP processes. Each run (the worker's and the command line's alike):

* runs at the lowest priority: `nice` / `ionice -c3` from the wrapper when they exist, and `proc_nice(19)` inside PHP, so the command
  line started by hand is low priority too;
* writes in **batches of 1 000 lines** (one transaction each, so the write lock is held for a few milliseconds and the searches go on
  between batches) and then **sleeps**;
* the sleep keeps it to about **half of one CPU** (`--throttle=N`, `GV_LOGINDEX_THROTTLE`, default 50: after each batch it rests as long
  as the batch took) and to at most **5 000 rows a second** (`--max-rows-per-second=N`, `GV_LOGINDEX_MAX_RPS`, default 5 000; 0 = no
  limit). The rows-a-second limit is a token bucket that saves at most one second of credit, so it never catches up in a burst. The
  batch follows the limit (a fifth of a second's rows, 100 to 4 000 lines), so the sleeps are short and frequent;
* stops after 50 seconds (worker) and goes on at the next minute.

At the defaults the backfill of 28 older days (6.7 million rows) takes about 22 minutes on the command line or 27 from the panel; the
live day adds a few rows a second and is never held back. The status file, `php scripts/logindex.php status` and the Health and jobs
card show the limits the last run used.

**Freshness.** The index is as new as the worker's last run: rows the guard wrote after it (up to about a minute) are not found by the
search yet. The results header says so on every search, "Index up to 14:03:01 · newer requests appear within a minute": the time is
when the last complete read of today's log started (`caught_up_at` in the status file), so every row logged before it is in the index.
The *Day view* reads the JSONL itself and shows the newest rows at once. When the index is more than 5 minutes behind the log, a
warning above the search says so too.

Other commands: `php scripts/logindex.php status` (`--json`), `check` (SQLite's integrity check: reads the whole file), `rebuild` (delete
the index and build it again from the logs, then the backfill), `off` / `on`, `cron` (one run, as the worker does).

**Health and jobs.** The card **Request log search index** shows the mode (*Index: every retained day*, or *one day at a time* and
why), the rows, the file size, the days indexed of the days the logs keep, the newest row and how far the index is behind the log (a
warning when it is more than 5 minutes behind), the last run, the job's limits (CPU share, rows a second, batch), the skipped lines, the
backfill and its progress bar, the days on disk that are not indexed yet, the web server's PHP, driver and SQLite and the job's PHP, the
wrapper and the file. Buttons (administrators):
**Build for all retained days** / **Cancel the build**, **Rebuild from the logs** (asks first), **Turn the index off** / **Turn the
index on**. Each button press is an audit log line (`logindex_backfill`, `logindex_rebuild`, `logindex_cancel`, `logindex_off`,
`logindex_on`) and only leaves a request for the next run: the page itself never touches the index.

**The schema** (`gp_lx_schema_sql`, schema version 1 in `meta`):

| Table | Columns | What for |
|---|---|---|
| `requests` | `id` INTEGER PRIMARY KEY (= time in ms × 1024 + n: the id order is the time order, so the primary key is the `(ts, id)` keyset), `ts` (ms), `file_id`, `off` (byte offset of the line in the day's text), `rid`, `ip_id`, `dev`, `ua_id`, `path_id`, `m`, `q`, `act`, `rs` (reason codes, `\x1f`-separated), `sc`, `esc`, `st` (HTTP status), `cc`, `asn`, `tok`, `botv`, `ovr`, `sh`, `hold`, `tl` | one row per decision line |
| `ua` | `ua_id`, `ua` UNIQUE | User-Agents, each once: "User-Agent contains X" finds the matching `ua_id`s here first |
| `paths` | `path_id`, `p` UNIQUE | paths, the same way |
| `ips` | `ip_id`, `ip` UNIQUE, `ipx` (hex of the packed address: `4` + 8 or `6` + 32 digits) | addresses; a CIDR is a range of `ipx` |
| `files` | `file_id`, `day`, `name`, offset, sizes and times of both files, `head` (SHA-1 of the first line), `rows`, `bad`, `min_id`, `max_id`, `done` | where the ingest is in each day; the day and file of a row for its original line |
| `pending` | `rid`, `id`, `file_id` | decision rows still waiting for their outcome line |
| `meta` | `k`, `v` | `schema`, `created`, `ready`, `scope_from` (the oldest day kept up to date), `retention_day` |

Indexes: `ix_r_ip (ip_id)`, `ix_r_dev (dev) WHERE dev IS NOT NULL`, `ix_r_ua (ua_id)`, `ix_r_path (path_id)`, `ix_r_act (act) WHERE act
<> 'allow'`, `ix_ips_x (ipx)`. Every SQLite index ends with the row's id, so `ix_r_ip` is `(ip_id, id)`: the rows of one address in time
order, as asked for `(ip, ts)`. The primary key is the time index.

**The search** (`gp_lx_search`). The filters are the Requests page's own and mean exactly what they mean on the day pager:

1. Each filter becomes SQL where that is exact (`gp_lx_plan`): action, address (exact or CIDR), device, User-Agent and path (contains,
   case-insensitive like the JSONL scan), method, country, network, status, bot verdict, token, override, shadow, holdout, reasons, IP
   list kind, query string and the score ranges. Every value is a bound parameter; `%`, `_` and `\` in a "contains" value are escaped
   (`LIKE ? ESCAPE '\'`). Each row the SQL returns is checked again with the day pager's own `gp_log_match` and the exclusions, so a
   filter SQL cannot express (*would act*, a query-string regex or parameter, an ASN looked up live) still means the same.
2. One index leads (`INDEXED BY`): the address, the device, the User-Agents or paths that contain the text (up to 5 000 of them), or the
   action (any but `allow`); else the primary key. `scripts/logindex-selftest.php` checks every such plan with `EXPLAIN QUERY PLAN`:
   no full scan for address, device, User-Agent, path or action.
3. The scan walks back in time in windows of ids, each one statement with `ORDER BY id DESC LIMIT k`, so no statement is long. A page
   has 2 seconds; when they run out first, the page shows what it found and says how far back it searched, and *Load more* goes on from
   there.
4. **Keyset pagination, no OFFSET:** the next page starts below the id of the last row shown (`before=<id>`). Rows that arrive between
   two pages have higher ids, so they never move a row from one page to the next.
5. The total is counted on the first page only, up to 10 000 ("Matches: 10,000+"), in 0.8 seconds at most.

**The page.** Default range: all retained days, newest first. *From* / *To* (date, or date and time) narrow it. The filter bar is the
Requests page's; the page size is 100. *Apply* searches without reloading the page (`fetch` of `index.php?r=logs&api=search&...` with an
`AbortController`: a new search cancels the one before). While it runs: a spinner, "Searching…", *Apply* disabled and the old rows
dimmed. Then the header says how many rows are shown, the approximate total and the search time. An error shows its message and
**Retry**; no match shows an empty state that says what was searched. The address bar follows the search (`history.replaceState`), so
*Share link* and a reload give the same search. **Load more** appends the next 100 rows (keyset). Without JavaScript the form and *Load
more* are plain links that work the same. *Export CSV* exports the rows shown, each read back from its original line. *Day view*
(`view=day`) opens the old day pager (also used for a link with a byte position: `pos`, `first`, `cursor`). Every existing link into the
Requests page (Overview top lists and cards, *Look up a visitor*, Live traffic, saved filters, the audit log) opens the search with
its filter; an old link with `date=YYYYMMDD` searches that day, `date` + `t=HH:MM` (the Overview chart) that hour.

**Details.** A row's *Details* (`?r=logs&ix=<id>`) is built from the index row, without reading the log. **Load the full original
line** reads the line by its day file and byte offset (`raw=1`; it must still carry the row's request id) and shows it with its outcome
line.

**The JSON endpoint** (`index.php?r=logs&api=search`): the same session, role and ACL checks as the Requests page (operator and up; GET
only, read only), answers 401 `login` without a session, 403 `denied` for a role below operator, 503 `index` when the index cannot be
used (the page then reloads into the day pager), never cached.

**Size and speed.** Measured with `php scripts/logindex-bench.php --cold` (PHP 8.3, SQLite 3.45.1, one core of a 2.1 GHz Xeon,
virtual SSD). The traffic is synthetic: 240 000 requests a day for 30 days, 400 000 addresses, 288 000 devices, 10 550 User-Agents and
60 000 paths, a few of them very busy (one address has 1 % of all rows):

* **Disk:** about **190 MB per 1 million rows**. Rows written by the job's real ingest take 198 bytes each: the row 107, the device
  index 23, the address, User-Agent and path indexes 17 to 18 each, the action index 3, the dictionaries 4, free pages 5. For 30 days
  at 240 000 requests a day (7.2 million rows) that is about **1.4 GB**. The JSONL of the same synthetic days is about 4 GB plain or
  0.5 GB compressed.
* **Ingest:** about 15 000 rows a second on one full CPU (reading the `.gz` or plain day, joining the outcomes, the dictionaries, every
  index). Half a CPU would be about 7 500 rows a second, so at the defaults the 5 000 rows-a-second limit is the one that holds: the
  backfill of 28 older days (6.7 million rows) takes about 22 minutes on the command line and about 27 minutes from the panel (50
  seconds a minute); `--throttle=100 --max-rows-per-second=0` takes about 8 minutes. The live day adds under 3 rows a second, so each
  minute's run takes well under a second.
* **Search on 7.2 million rows:** server time of one JSON answer (`gp_lxs_page` + `gp_lxs_answer` + `json_encode`, a new read-only
  connection each time, the first page of 100 with the total counted up to 10 000), 40 searches of each kind. Targets are half drawn
  by traffic and half uniformly. "Cold" drops the file from the operating system's page cache before every search.

| Search | warm p50 | warm p95 | cold p50 | cold p95 | cold max |
|---|---:|---:|---:|---:|---:|
| Address is | 2 ms | 5 ms | 8 ms | 22 ms | 30 ms |
| User-Agent contains | 7 ms | 25 ms | 34 ms | 85 ms | 277 ms |
| Device is | 2 ms | 4 ms | 8 ms | 19 ms | 33 ms |
| Action is + date range | 5 ms | 6 ms | 28 ms | 33 ms | 35 ms |
| No filter (newest first) | 5 ms | 6 ms | 21 ms | 26 ms | 29 ms |
| Path contains | 13 ms | 38 ms | 38 ms | 201 ms | 222 ms |
| Address is + User-Agent contains | 11 ms | 20 ms | 23 ms | 123 ms | 389 ms |

  *Load more* (the next page) is in the same range. A filter no index leads (for example only a score range or a method) scans back
  in time and stops after 2 seconds with "searched back to ..." and *Load more*. A busy shared server, a slower disk or a cold cache
  of a much larger file will be slower than this, but the indexed searches have a wide margin under the 1-second target.

**Rollback.** The index changes nothing else, so it can be turned off or deleted at any time:

* **Switch it off:** *Turn the index off* on Health and jobs, or `php scripts/logindex.php off`. The Requests page goes back to the day
  pager at once; the file stays (`on` uses it again).
* **Stop the job:** `GV_LOGINDEX=off` on the worker's crontab line (or in its environment): the worker no longer starts it.
* **Delete it:** switch it off, then delete `data/panel/logindex.sqlite*` (the `-wal`, `-shm`, `.status.json`, `.request.json`,
  `.lock` files with it). `on` and the next run build it again from the logs.
* **The release:** Update page *Roll back* to 2026.12.17. The older release ignores the file; delete it as above to free the space.

## Testing

```bash
php scripts/panel-selftest.php     # exit 0 on success
php scripts/queries-selftest.php   # System -> Export -> Queries (forbidden statements, limits, privacy)
php scripts/export-selftest.php    # System -> Export (secrets, masking, sections)
php scripts/logindex-selftest.php  # the Request log index: ingest, search, fallback (needs pdo_sqlite or sqlite3)
bash scripts/panel-logsearch-test.sh   # the Request log search in Chromium
php scripts/logindex-bench.php     # size and speed on 7.2 million synthetic rows (by hand: minutes, 1.5 GB of disk)
```

It covers overlay precedence and the never-fatal rules, that `secret` and
`holdout_salt` are unreachable through the overlay, every whitelist bound, the
atomic write and audit append, the bounded tail reader, session signing and
expiry and tampering, CSRF, the login rate limit with Redis up *and* down, stored
XSS (asserted by parsing the rendered HTML with `DOMDocument` and counting what a
browser would actually execute, not by matching a regex), and a token-level scan
proving no shell function, backtick or `eval` exists under `panel/`.

The panel reads the analyzer's files (`snapshot.json`, the job status files, the log store, `ground-truth.txt`) from
`analyzer/`; `GV_ANALYZER_DIR` points it at another directory. The self-tests and the end-to-end suites use their own
temporary directory for that state (and the analyzer, `GV_ANALYZER_CONFIG`, keeps its state there too), so state left in
a checkout's `analyzer/` by a real install or an earlier run can never change a result. `scripts/test-all.sh` lists
`analyzer/` before and after every suite and fails the row "analyzer/ in the checkout unchanged by the suites" if one
changed it.

## Themes

The top bar, the sign-in page and the error pages have a Light / Dark / Auto switcher. The choice is kept in the browser (`localStorage`, key `gp_theme`) and applied before first paint, so there is no flash. Auto follows the system setting, also when it changes. The head script sets `data-mode` on `<html>`, which switches the colour variables of `panel/assets/panel.css`; the self-test checks the contrast of every text / background pair in both themes (4.5:1 for text, 3:1 for control borders). The switcher needs JavaScript; without it the panel is drawn in the light theme. See [design-system.md](design-system.md).

## Why the panel is still exposed by symlink

Replacing the symlink with an `.htaccess` rewrite was tested on Apache 2.4 with mod_php. A per-directory `RewriteRule` cannot target a path outside the document root: Apache prepends the docroot, so the panel answers 404. `Alias` would work but needs the server or vhost config, which shared hosting does not give you. A small PHP stub in the docroot that `require`s the real panel would work, but it adds a second entry point that must repeat every guard (allowlist, headers, direct-access rules). Not worth the extra attack surface, so the symlink stays. OpenLiteSpeed was not tested.


## Where the panel keeps its data (2026.11.39)

`users.json` (every account's password hash), `audit.jsonl`, `jobs-seen.json` and the sign-in counters live in **`<install>/data/panel/`** (config key `panel_data_dir`), not in `panel/`: `panel/` is the one directory that is published to the web by a symlink or a copy, so a missing server rule there would make the account store downloadable. The first request after the update copies the old files over (once; a file that already exists in the new place is never overwritten), uses the old place when the new one cannot be written, and leaves the old copies in `panel/` for a rollback until the first run of the next release removes them. The Overview checks every 10 minutes, from the server, that `<panel URL>/users.json` and `/audit.jsonl` are not served (403 / 404 is right; a 200 that returns the file is a critical alert; a soft-404 page or no answer is not an alarm). `scripts/exposure-check.sh <URL> <panel path>` probes the same files from outside.

## Staff bypass (2026.12.05)

Settings -> **Staff bypass** (under Protection) shows whether the staff bypass is configured. Configured means the key file
`guard/staff.key.php` exists and holds a key; the tab shows an 8-character fingerprint, a hash of the key and not part of
it. The tab also has the cookie lifetime `staff.ttl` and **Rotate secret**. Rotate secret is for administrators, asks for
confirmation and writes a new key. Every `_gvs` cookie stops working at once, until the operator's next admin page view.
The audit records it as `staff_key_rotated`, without the value. The panel creates a missing key on its first page view after
an install or an update (`staff_key_created`). It never shows the key: the key is not in the overlay, so neither the config
file editor nor an overlay backup holds it. The shop side, and the one manual edit in the OpenCart admin, are described in
[04-CMS-INTEGRATION.md](04-CMS-INTEGRATION.md#staff-bypass-shop-operators-are-never-checked-on-the-storefront-20261205).

## Observe tokens and the challenge share (2026.11.43)

- **Settings -> Tokens and challenge behaviour -> Issue observe tokens while challenges are not enforced** (`challenge.observe_tokens`, default off): a token-less page view the guard lets through without its challenge gets a device-only token (`tok=o`), so device budgets, ml / reputation / classifier verdicts and the analyzer's sessions work in monitor mode. It never passes a challenge.
- **Settings -> Enforcement -> Challenge share (%)** (`challenge.pct`, 0-100, default 100): the share of visitors the guard's own challenge (and the headless CAPTCHA escalation) is served to while `enforce.challenge` is on; the rest are logged `SH_CANARY` (unverified on the Overview, not "would act"; 2026.12.01). Rules, IP lists and overrides are not affected.
- **Overview:** Protection state shows "challenge N %" and "observe tokens on" (both link to the field); the Requests tile shows the share of requests with a real / observe / no token; the funnel notes that it counts the served share. Requests and Live traffic show `tok` = *observe token* and the reason *Challenge share: outside*.

## The bot model's promotion gates (2026.12.19)

A candidate is **eligible** only if it catches bots the current protection misses without making any labelled human stricter (the
`?` next to *Eligible* says so in that sentence). The gate table of the bot classifier card (Models page, `#model-clf`) has five more rows
after the 2026.11.44 ones, each with what was measured (and on what, in small print), what is needed and the result:

| Row | Needed (default) | Setting (Settings -> Analyzer) |
|---|---|---|
| Precision on the later identities (time-forward) | >= `clf_target_precision` (0.98), on >= 20 bot and >= 200 human identities | *Classifier gate: later-period bot identities* (20), *Classifier gate: later-period human identities* (200) |
| Recall on the later identities (time-forward) | >= 0.30 | *Classifier gate: later-period recall* |
| Recall on the test identities | >= 0.30 | *Classifier gate: test recall* |
| Simulation: human-labelled identities made stricter | <= 0 | *Classifier gate: humans made stricter in the simulation* |
| Simulation: catches what the current protection misses (bot-labelled decisions newly caught, or flagged identities nothing stops now) | >= 1 of either | *Classifier gate: new catches in the simulation* |

The result is **ok** (green), **fails** (red) or **not enough data** (amber). Not enough data is **not eligible** either: the
time-forward check did not run or its later identities are fewer than the two minimums, the test identities hold no bot, or the
candidate has no simulation (the training run makes it right after training) or one from before 2026.12.19 (train again).
"Flagged identities nothing stops now": identities the candidate flags, not labelled human, of which at least one decision of the last
7 days was let through by every rule, IP list, rate limit, operator challenge and the score.

When the candidate is not eligible, *Promote the candidate* stays disabled and the failing gates are named next to it
("Not eligible, so it cannot be promoted. Failing gates: ..."); the server refuses a hand-made POST as well, and so do `ctl.py
promote-model clf` and the worker. There is no override. The Export file has the new rows under `models.clf.candidate.gates`
(`result` `not_enough_data` for a gate without enough data, and `detail`).

The six settings are panel keys the guard does not know: `panel/panel_keys.php` adds them to the overlay's whitelist on the panel
side, Settings and the Config file page validate them there, the guard's own reader drops them, and `scripts/config-dump.php` hands
them to the analyzer in its `analyzer` block. Nothing under `guard/` changed.

## The classifier on the Models page (2026.11.44)

- **Why the candidate is or is not ready** (2026.12.31): one sentence per gate it does not pass, with what was measured and what is missing, and the share of the traffic it looks at (sessions of at least `clf_min_requests` requests). The label bar counts only those sessions.
- **Trial run** (2026.12.31): the identities the candidate would flag (the analyzer keeps the first 200; the page lists 25, 10 of them until **Show more**): those nothing else labelled and your protection let through first. Each with score, requests, up to three main reasons, what your protection did, a link to its requests and, for administrators, the **Bot** / **Human** buttons (accessible name *Label as bot* / *Label as human*) that write the ordinary labels (audit-logged, back to this list). A line counts how many of the previously unlabelled ones you confirmed or rejected. Nothing here blocks or challenges anyone. Read from `analyzer/.clf-shadow.json`.
- **The last trainings** (2026.12.31): bot and human identities, precision, recall, recall on newer campaigns, share of requests covered and the gates not passed, up to 20 trainings (`analyzer/.clf-history.json`).
- **Labels** by identity and by session, per class (bot, human) and per source (honeypot, refuted crawler claim, your block rules and lists, operator ground truth; for humans: solved the check and came back, completed a purchase (2026.12.09), or operator ground truth). Since 2026.12.12 the purchase row is split by route, one row per entry of Settings -> Analyzer -> *Purchase routes* ("by route: `checkout/success`", identities and sessions, 0 for a route nobody reached); a buyer counts under every route it reached.
- For the live and the candidate classifier: **Eligible** or not (`?` explains), the **gates** line by line (human identities, bot identities, the largest share of bot sessions held by one identity, bot label sources, test precision; the first three are Settings -> Analyzer; since 2026.12.19 also the time-forward, recall and simulation gates, see below), the **confusion matrix of the test identities**, the **human false-positive rate with its 95 % upper bound** (marked meaningless while the bound is above 5 %), the **behaviour-only** model next to the full one, the time-forward check. A classifier trained before 2026.11.44 shows one line: ungrouped split, retrain.
- **Layout (2026.12.20).** The metrics table (*Full model* / *Behaviour only*: precision, recall, tn / fp / fn / tp) has four columns;
  the human false-positive rate is one line per row under it ("Full model: 0 of 888 human identities, at most 0.3 %", the `?` next to
  the first line). It and the gate table each sit in their own named scroll region inside the card (`role="region"`, focusable, so
  the keyboard can scroll it); the row names and the numbers keep one line. The live and the candidate column stand side by side when
  each is at least 33 rem wide (at 1440 px with the side menu open) and are stacked otherwise, so both tables fit from 576 px up; on a
  narrower phone a table scrolls sideways inside the card instead of squeezing its first column to one letter per line.
- For the candidate: its **Replay of the last 7 days** (what it would have made stricter with `signals.clf` on). *Promote the candidate* opens a confirmation that shows it; only an eligible candidate with a Replay can be confirmed, and the worker refuses the job if the candidate was retrained in between.
- **Settings refuses `signals.clf`** (and so does the config file editor and *Apply* on the Replay page) while the live classifier is not eligible, giving the failed gates. Switching it off always works. If it is on with a non-eligible live classifier, the Overview warns (nightly writes no classifier verdicts then).

## Monitoring pages: phone menu, IP list editor, exclusions, flags, Logs pager (2026.11.42)

* **Phone and tablet menu.** The side menu is shown from 1024 px; below that the bottom bar has the four most used pages (then: Dashboard, Live, Logs, Blocks) and **More**: a sheet above the bar with every page the role may open, in the order of the side menu, scrolling inside itself. It is a `<details>`, so it opens without JavaScript; Esc or a tap outside closes it. Controls are at least 40 px high below 1024 px (the "?" help icons keep their size and have a larger invisible hit area). `scripts/panel-ux-test.js` checks it in a real browser at 390 px, 360 px and 1600 px, light and dark.
  *Since the 2026.12.22 redesign the sheet is gone: below 1024 px the side menu itself slides in from the header's menu button (every page of the role, in its groups; Esc, the backdrop or a followed link closes it, and the focus returns to the button), and up to 700 px a bottom bar holds Overview, Alerts, Traffic and Rules. From 1024 px the same button folds the side menu to its icons, remembered in this browser.*
* **IP list editor.** *Edit* opens with the list's current entries in the box (one per line, each with its comment as written, `# expires=` included; a list over 5 000 lines, `ipl_editor_lines` in `panel.config.php` (100 to 100 000), is not loaded: download it or use the Entries tab). Three modes: **Add these** (the lines are added, nothing is removed; the default only when the box opens empty), **Replace all** (the default when the box holds the list: the list becomes exactly the lines; delete a line to drop it) and **Remove these** (the lines are taken out; an entry matches by its exact text, so removing `203.0.113.7` does not touch `203.0.113.0/24`). *Preview changes* shows Added / Removed / Unchanged and the entries named, and saves nothing; *Confirm and save* applies it. The safety caps judge what is added; taking an entry out is never refused. Every save is audit-logged with the mode and the counts. The **Entries** tab has a remove button per entry and an *add one entry* box (also audit-logged). A save used to drop `# expires=` comments (a temporary entry became permanent); since 2026.11.52 every per-entry comment is kept exactly as written. The old checkbox is **Keep entries the safety caps would drop** and needs the list's name typed in (allow wider than /16 (IPv6 /32), block wider than /8 (IPv6 /32), block covering private, loopback or link-local space, the server or your own address; never `0.0.0.0/0` or `::/0`). A POST without `edit_mode` still replaces, as before.
* **Monitoring exclusions** (Settings -> Monitoring): what the Overview, Live traffic and (optionally) Requests leave out so your own traffic does not hide the traffic you watch: requests to the panel path (its URL prefix is noted in `logs/.panel-prefix`), exempt paths, requests from allowlists (empty pick = every enforced allowlist; picked ids = exactly those, monitor lists too), the server's own addresses (found by PHP: this request's address, the network interfaces, loopback, the ones the panel saved, plus your own list) and verified crawlers. Defaults: panel, server and enforced allowlists hidden; exempt and crawlers shown; Logs shows everything unless *Apply the exclusions in Logs by default* is on. Every view says how many requests it hid and has a link to show them: Logs `x=0` / `x=1` (and the chip), Live traffic a checkbox and a counter, the Overview a line under the tiles that says the numbers exclude them. The Overview numbers are computed by the snapshot (`analyzer/exclusions.py`, the same definition as `panel/monitor.php`); changing the selection makes the next snapshot / verify run rebuild the days of the store once. The rollout readiness table counts every request. Nothing here changes a decision or a log row.
* **Country flags** next to every country code (Requests, Live traffic, Look up a visitor, Overview, GeoIP tester): the circle-flags set (MIT, `panel/assets/flags-LICENSE.txt`) as data-URI SVGs in ONE versioned stylesheet (`assets/flags.css?v=<version>-<hash>`), loaded only by a page that shows a flag; the code stays as text and the country name is the title; no emoji, no request to another site. (A stylesheet and not 265 `.svg` files because the in-panel updater accepts a fixed list of file types and the one already installed judges the next ZIP. `python3 scripts/gen-flags-css.py <circle-flags>/flags > panel/assets/flags.css` rebuilds it.)
* **Logs navigation.** A day picker, a *Jump to time* field (a binary search on the time stamps, as Live does), *First of the day* / *Older* / *Newer* / *Last of the day*, page size 50 / 100 / 200 / 500 and "rows X-Y of ~N in this day (filtered)" (an estimate from the average line length and the share of scanned lines that matched). The position is a byte offset in the URL (`pos`, `dir=back|fwd`), so a page can be shared and reloaded; the old `cursor` link still works. Each unfiltered page scans at most 4 MB / 40 000 lines; when that ends before the page is full the page says so and *Older* / *Newer* continue exactly where the scan stopped (no row is skipped or repeated). With a filter, a plain day is streamed for up to 3 seconds instead (2026.12.06), so a match early in a 15 MB day is found; when the time runs out the page says "Searched 23:59 back to 14:10 (N of ~M rows). Continue older", and the link resumes from the oldest row reached. The Identity page searches today's and yesterday's files with one 3-second budget and lists the days searched (whole day, back to a time, or not searched). A day that exists only as `.jsonl.gz` is read by streaming (the page says jumping is slower there); a day with both files is read from the plain file. The CSV export is the page shown.
* **Overview "Who is the busiest client?"** above the Top IPs table: address (link to its page), requests and share, country, AS number, first and last seen (with the dates when they are on different days, 2026.12.32), the top User-Agents and paths, from the snapshot. The organisation name is not shown: the GeoIP files hold AS numbers only.
* **Job health.** A required job with no record whose first scheduled run is not due yet (the panel remembers when it first saw each job, `data/panel/jobs-first.json`, and allows one interval) reads **not due yet**; an optional job with no crontab entry in the documented set (the report) reads **not scheduled**; both are neutral: counted in neither the healthy nor the unhealthy number (the chip says "N neutral"). A warning that only says the classifier is waiting for labels is a note, never a warning (older status files are read that way too).
* **Log storage card.** Closed days still waiting for compression are counted with their size and the rotation job's own reason (`skipped_notes`); the projected disk use counts every closed day at its compressed size (a day not rotated yet is estimated at the ratio measured on the newest archives, 12 % when there is none).
* **Operator labelling** (administrators only). In the request details of Live (the drawer) and Logs and on the Identity page: *Label as bot* / *Label as human* for the address and for the device, the current label (`labelled: bot`, `labelled: human`, `no label`), *Remove label*. It writes the classifier's existing operator ground truth, `analyzer/ground-truth.txt` (config key `ground_truth_path` of the analyzer; one `identity,label` per line, 1 = bot, 0 = human, `#` comments; git-ignored and listed in `panel/update-protected.txt`, so a release ZIP never contains it and an in-panel update or rollback never overwrites, deletes or restores it), which `analyzer/labels.py` reads and the nightly run and the Models page count as *operator ground truth* and *human-labelled sessions*. It beats every inferred label for the device, the session key and the address. Written under a lock with an atomic rename, every other line kept (the panel adds a `# panel: <time> <user>` note above its own lines), at most 5 000 labels; the file must be writable by the web server user. Every change is an audit event (`label_set` / `label_remove`, with the old and new label). The next nightly run reads it. You can still edit the file by hand. An address that many people share labels all of them: label the device when there is one. The Monitoring operator and Demo roles see the current label on Identity and no buttons, and the POST is admin-only.
* **Block this User-Agent / Send this User-Agent a JS challenge** (administrators only) from the request details of Live traffic, Requests and Look up a visitor: the Rules form prefilled with "User-Agent contains `<token>`", Block or JS challenge, Monitor mode, and a *Preview* of the requests in the last 24 h and 7 d and the five most frequent distinct User-Agents it would match (flagged when they look like a browser). The token is the first product name of the User-Agent and can be edited; one token, matched case-insensitively by the rules engine; refused: under 4 characters and anything that matches a browser word (Mozilla, Chrome, Safari, AppleWebKit, Gecko, Mobile, Firefox, Opera, MSIE, Trident, Android, iPhone, Windows, Linux ..., either way round). The preview reads up to 7 days of logs (plain or compressed) within 12 seconds / 1 GiB and says if it stopped early (the numbers are then a minimum); it runs only when pressed. Saved like any rule (Rules page, `guard/rules.json`, one audit line); there is no separate User-Agent list.

## Round 8 P0 fixes (2026.11.49)

* **Settings:** Save writes only the changed fields and names a field that changed elsewhere instead of overwriting
  it; bad "name: value" lines are refused with their line number (see *What Save writes* above).
* **IP lists editor:** a save refused for the name or the entries keeps the pasted entries and the chosen mode
  (*Add* / *Replace all* / *Remove*) in the form.
* **Requests:** *Export CSV (this page)* and *Share link* carry the page on screen: its position (`pos`, `dir`)
  or the jump time (`t`), the page size (`n`) and the exclusions toggle (`x`), besides the filters. The CSV has the
  same rows as the table; the Share link opens the same page.
* **Overview:** the summary card shows the open alerts by level and is red / amber while one is open; the
  attention list comes right under it, Critical first ([15-DASHBOARD.md](15-DASHBOARD.md#150-the-page-top-to-bottom-20261146)).

## Round 8 P1: foundation (2026.11.50)

The look and the page structure are written down in [design-system.md](design-system.md) (tokens, buttons, fields,
alerts, empty states, tables, responsive and accessibility rules), with render helpers in `panel/ui.php`
(`gp_page_header`, `gp_breadcrumbs`, `gp_button`, `gp_field`, `gp_alert`, `gp_empty_state`).

* **Settings sub-menu:** the 14 tabs are grouped under four headings (*Protection*, *Checks and pages*, *Scoring and
  learning*, *Monitoring and storage*) in a vertical list from 1024 px; below that a *Section* drop-down replaces the
  row of tabs. Every `#set-...` address still opens its tab, and an address that names a field inside a tab (for
  example `#f-challenge-observe_tokens`) opens the tab and scrolls to the field.
* **Where a value comes from:** each Settings field says *From the config file*, or *Set in the panel* with a
  **Reset** button next to it that removes that one key from the panel settings file (the same audited reset as the
  list of panel values at the bottom of the page).
* **Secret not set:** while `secret` in `guard/config.php` is empty or still `CHANGE_ME`, the three *Enforce*
  switches (score blocking, JS challenge, rate limiting) are shown off and cannot be switched on, with a note that says why and
  where to set the secret (ui-audit F-2). Nothing else changes: the guard already ran in monitor mode in that case.
* **Role banner:** the Demo and Monitoring operator banner now comes after the page title and its sentence, not
  above it.
* **Layout:** Requests and Live traffic switch between table and cards by the width of their own box
  (container queries), so the columns no longer collapse at 768 to 1280 px next to the side menu. Every form control
  has a label (`<label for>` or `aria-label`), the focus ring is the browser's own or a 2 px accent outline, small
  help buttons and check boxes have a 24 px target, and a focused field is never hidden behind the top bar, the
  bottom bar (removed in 2026.12.17) or the save bar.

## Round 8 P2: forms (2026.11.51)

Every form behaves the same way. Config keys, setting names, routes, query parameters and POST field names are
unchanged; the server still checks every value, and the browser only mirrors what it says.

* **While a form is sent** its button is disabled and shows "…", and a second press (or Enter again) sends nothing.
  A form that a confirm dialog stopped is not locked; *Back* unlocks it.
* **Unsaved changes:** Settings, the rule editor, the IP list editor, the feed editor, the Config file editor and
  *Create user* ask before you leave the page with a change you have not saved. Saving never asks.
* **A refused save** keeps what you typed and says why next to each field, with one summary at the top that links to
  the fields and takes the focus (a screen reader reads it first). There is never a second banner for the same error.
  Settings: an emptied number field is refused ("Enter a number, or use Reset to go back to the config file value")
  instead of being ignored; an emptied crawler list or honeypot path says that it cannot be empty.
* **No double submit on reload:** the Simulation actions (*Apply these values*, *Run on all data*) now redirect to the
  result page (`?r=replay&run=1&…` with the same values), like every other page.
* **Settings:** *Reset* says "*Label (key)* now follows the config file again". A value saved back to the config file
  value is removed from the panel settings file, so the field says *From the config file* and later edits of
  `guard/config.php` apply again (decision D3).
* **IP lists:** *Edit* opens with the list's entries in the box and *Replace all* chosen, so the box is the list:
  delete a line to remove that entry, add a line to add one; the preview shows what changes and nothing is saved
  before *Confirm* (2026.11.52; before, it opened in *Add these*, where a deleted line stayed in the list). A list too
  big to show in the box opens with an empty box in *Add these*. A comment after an entry (`# expires=2026-11-30`,
  `# customer A`) is kept as written on every save (2026.11.52; before, the expiry was rewritten and other comment text dropped);
  a line that is only a comment is not kept. Under *Replace all* an empty box now empties the list, only through the preview, which says in red
  "Removes all N entries", and *Confirm* (decision D4). A save over a list that someone else changed since you opened
  it is refused with a message, your text kept; *Save again* applies it. An entry that is not an address or a range
  says so (it used to say "refused by the safety caps"), and a refused entry stays in the box. A preview where
  every line was accepted no longer shows the "Some lines were not accepted" box.
* **Rules:** the same check as IP lists for a rule changed by someone else (by its *updated* time). A Priority,
  Expiry or Proof-of-work error has its own message.
* **Temporary overrides:** an empty identity, a text that is not an address or a device id, and Redis being down each
  have their own message, and the typed identity stays in the box. *Clear* on a decision that already expired says so.
* **Users:** a refused *Create user* keeps the name and the role (never the password). The role and
  *Disable* / *Enable* are separate forms, so *Disable* no longer drops a changed role silently.
* **Read-only roles** (Monitoring operator, Demo): Rules and IP lists show *View* instead of *Edit*, no *New …*
  buttons, and an editor that says "Read only" instead of a greyed-out Save. *New rule from this User-Agent* (then *Quick
  block*) is not offered on *Look up a visitor* and Requests.

## Live page redesign (2026.12.30)

* **Order:** the control bar, the period line, the tiles, the chart, **Top right now**, the table.
* **Tiles and chart count the whole selected period**, not only the rows on screen: the first answer also carries the older rows of the
  period in a short form (time, result, address, device). When the answer was cut and they do not reach the start of the period, a line
  says from when the counts start.
* **Chart:** stacked by result with a pattern per result as well as a colour, a y axis, a grid and time labels in the panel's time zone.
  The pointer or the arrow keys show the numbers of one bar. Open by default; open or closed is remembered per browser.
* **Table:** a real table with a sticky header. Which columns show depends on its width (device, then score and HTTP go first; below
  600 px a row is a small block). HTTP is left out while response logging (`capture_outcomes`) is off.

## Round 8 P7: Live traffic controls, Route / query, readable paths (2026.11.57)

* **One slim bar on Live traffic.** *Filters (N)* opens the filter form (and the saved filters) under the bar; the active
  filters stay visible as chips; *Pause* / *Resume* is always there; *View settings* holds the refresh, the rows on screen,
  "Hide what the monitoring exclusions leave out", Watched, *Export CSV* and *Clear screen*. The panel is closed by default
  and the browser remembers whether you left it open.
* **Clear filters** (in the filter panel) removes the filters; **Clear screen** (in View settings) only empties the table:
  Live keeps following from where it was.
* **Top right now** is a closed panel below the table; open it to see the top addresses, devices, paths and reasons (a
  press on an entry still becomes a filter).
* **Route / query** (Live traffic and Requests, after Request): for `/` and `/index.php` the `route` or `_route_` value
  first (`newcheckout/payment/confirm`), then the rest of the query in grey; for other paths the query string. A long value
  is cut to one line; hover shows it whole, and a tap or Enter opens it in place.
* **Readable paths:** `%D8%B3%D9%84%D8%A7%D9%85` is shown as `سلام`. Characters that could hide or reorder text (controls,
  right-to-left overrides, invisible marks) and broken bytes stay encoded. The raw value, as logged, is in Details, in the
  hover title of a decoded path and in Export CSV.
* **Table:** centred column headers, a light line around every cell (light and dark theme), numbers right-aligned. Below
  60rem (Live traffic) / 58rem (Requests) of table width the rows are still cards with the column names.

## Round 8 P6: Change history date range and pager (2026.11.56)

* **Date range:** two day fields, *From* and *To*, in the filter bar (`?r=audit&from=2026-12-01&to=2026-12-07`, days in the
  panel's time zone, both included), each with a chip. A value that is not a real day is ignored and the page says so; a
  reversed range is swapped.
* **Pager:** the page shows the newest 200 entries that match. *Older* (`&before=<byte offset>`) opens the next 200;
  *Newest* returns to the start. An empty older page says "No older entries match." Every link keeps the filters and the
  range.
* The trail (`data/panel/audit.jsonl`) is append-only and in time order: the end of the range is found by a binary search,
  then the page is read backwards from it, at most 4 MiB per page (the page says when it stopped there). A damaged line
  is skipped.
* Read-only: same route, permission (`GET` operator and up) and escaping; nothing in the trail changes.

## Round 8 P5: every page on the shell, the full pass (2026.11.55)

Config keys, setting names, routes, query parameters, POST fields, log fields, reason codes, CLI commands, cron job names, file
formats and the guard's request path are unchanged. The final report is [ui-final-report.md](ui-final-report.md).

* **Page headers and breadcrumbs.** Every page starts with the same header: the title, one plain sentence of what the page is for,
  and a grey line for files, paths and docs links. Sub-pages have a breadcrumb and a title that names the object: *Rules › Edit
  rule: <name>*, *IP lists › Entries of <list>*, *Look up a visitor › Visitor <id>*, *Health and jobs › <task>*, *Settings ›
  Config file*. An IP list link with `edit=`, `new=`, `list=`, `edit_feed=` or `new_feed=` opens its own tab.
* **Buttons.** One primary action per page; filters, testers and *Apply* are secondary; red only for deleting and for actions that
  lower protection (on *Temporary overrides* that is *Allow*; the first button is now *Block*, the word used everywhere, it was
  *Deny*). Row buttons on Rules and IP lists are named for their object for screen readers. On Rules *Disable / Enable* is now
  *Switch off / Switch on*.
* **Pages.**
  * *Bot-detection models:* the cards are titled with the plain model names; *Train* is the main action; *Promote* is greyed out with
    the reason when there is no candidate.
  * *Health and jobs:* "Start a task now" with plain task names, "Recent tasks", and a task's own page with a way back.
  * *Users:* *New user* in the header; each user's actions behind one *Manage* control; the filter only above 10 users.
  * *Look up a visitor:* the User-Agent actions of a row are one *User-Agent actions* menu; *Quick block* is now *New rule from this
    User-Agent* (it always made a User-Agent rule).
  * *Temporary decisions:* the four notes are one *How Block, JS challenge, CAPTCHA and Allow work* disclosure under the form.
  * *Rules editor:* one preview button (after *Save*, so Enter still saves), one *Cancel*.
  * The three request testers (Rules, IP lists, GeoIP) are all called *Test a request* and link to each other.
* **Phone bar.** The *More* sheet starts with *My account*, leaves out the four pages already on the bar and says which page you are
  on. With three pages or fewer (the Demo role) all of them are on the bar and there is no *More*.
* **Accessibility.** The login page has a heading; tab titles are second-level headings; every table column has a name; Escape on a
  help button keeps the focus there; the path on *Config file* wraps on a phone.
* **Speed (PF-5).** The panel reads the config, the rules, the IP list metadata and the Overview snapshot once per request (it was up
  to 23 times for the config on the Overview). A file written during the request is read again.

## Round 8 P4: tables and dashboard (2026.11.54)

Config keys, setting names, the routes, the existing query parameters, POST fields, log fields, reason codes, CLI commands, cron job
names, file formats and the guard's request path are unchanged. Two read-only query parameters are new (decisions D5 and D7).

* **Requests: details on demand** (D5). The page no longer carries every row's detail panel (on a 66-row test day the page went from
  1,055,866 bytes / 16,668 elements to 232,822 bytes / 3,445). Each row has one *Details* control. With JavaScript it fetches
  `?r=logs&date=<YYYYMMDD>&row=<byte offset>&rid=<request id>&frag=1` once and opens the panel in place; pressing it again only closes
  and opens it. Without JavaScript the same link (without `frag=1`) opens the row on a page of its own, with a breadcrumb back. The
  row is read again from the log at that byte offset (plain or `.gz`) and must carry that request id; anything else answers 404 "This
  row is no longer in the log". Same GET permission as the Requests page (operator and up), same escaping; the panel adds *Look up a
  visitor* and, for a role that may change rules, *Quick block* (since 2026.11.55 *New rule from this User-Agent*).
* **Request rows** (Traffic) are a table on a wide screen and two lines per request on a phone; the page never scrolls sideways.
* **Live traffic**: every row has a *Details* button (it was a clickable row); on a phone the drawer is a modal dialog (the rest of the
  page is inert, Tab stays inside, Esc returns to the row's button). The time never wraps; a long device id is cut with the full id on
  hover. Reason codes are 11 px at full contrast.
* **Sorting** (D7): `?sort=<key>` (ascending) or `?sort=-<key>` (descending) on Rules (*Sort*: Priority, Name, Matches (24 h), Last
  changed), IP lists (the Lists table headers), Users and Your labels (the table headers). The filter form keeps the order; an unknown
  key shows the page's own order.
* **Tables**: numbers right-aligned, every time column names its zone ("Last sign-in (UTC)", "When (CET)"), long values cut with the
  full value on hover and on a tap (the audit log's old and new values), row buttons named with their row for a screen reader
  ("Disable: alice"), and on a phone the Users, IP lists and Your labels tables become cards.
* **Overview**: every alert has an *Open* link (Redis and Guard errors: the Redis card in Details, which opens; the snapshot and time
  zone alerts: the snapshot job); the 7-day chart is drawn when its tab is opened; the chart is a `group` (it holds links); the Details
  tiles no longer repeat the totals of the four cards at the top ("Total in the cards above", the trend, change and extras stay);
  the "hidden by the monitoring exclusions" note is one paragraph again.
* **Fix (backend):** when the crontab cannot be read, the live crontab check started bash and Python on every Overview and Jobs view
  (no result was cached). The empty result is now cached for the same 5 minutes (`analyzer/.cron-check-live.json`, `{"none":1}`);
  *Check again* still runs it at once (`panel/health.php`, ui-audit PF-1).

## Round 8 P3: filters (2026.11.53)

Every list page has the same filter bar. Routes, query parameters (`act=403&act_op=not`, `esc_min=30`, ...), the
server-side filtering, the day pager of Requests, *Share link* and *Export CSV* are unchanged: an old link opens the
same rows.

* **Quick filters** on top. Requests and Live traffic: the time range (day and *Jump to time*, or *Live* / *Fixed
  window*), Action, Path, IP address, User-Agent and Query parameter. **More filters** below them (a panel that opens on
  its own when one of its fields is in use, with the number in use): Method, Query string, Device, Country, ASN, Reason
  codes, Response status, IP list at request time, IP list name, Bot verification, Token, Operator temporary override,
  Monitor mode, Would be blocked or challenged, Control group, the **effective score** (`esc_min` / `esc_max`, the number the lists show)
  and the base score (`sc_min` / `sc_max`). Live traffic also has the class toggles, the refresh interval and the rows
  kept there.
* **The right control for each field:** a select ("Any" and the values) for Action, Method, Response status, Bot
  verification and Token (a link with several values, such as `act=403,429`, shows them as one option); a pick list with
  a search box for Country; a multi-select of the full names for Reason codes; name + value for Query parameter; free text
  for Path, User-Agent and IP address. Each field offers only the operators the server has: *is* / *is not* for choices,
  *contains* / *does not contain* for text, and the four query-string operators.
* **A chip for every filter in the URL**, the score ranges ("Effective score ≥ 30") and an older day included, each with
  a remove button, and *Clear all*.
* **On a phone** the fields move into a full-screen drawer behind a *Filters (N)* button; *Apply* and *Clear* stay at
  the foot of the drawer however long it is; Esc or *Close* closes it. The page's own buttons (*Export CSV*, *Share link*,
  *Pause*, ...) and the chips stay on the page. Without JavaScript the fields simply stay on the page.
* **Saved filters** (Requests and Live traffic, administrator and Monitoring operator): *Saved filters* under the bar
  keeps the filter on screen under a name, for you only. A saved filter is a link (it loads like any shared link);
  *Rename* and *Delete* are next to it. Saving under a name you already use on that page replaces it; at most 50 per
  user. They are kept in `data/panel/filters-<username>.json` (never touched by an update), written under a lock and
  replaced atomically, and every change is in the audit log (`filter_save`, `filter_update`, `filter_rename`,
  `filter_delete`). The form posts to `?r=account` with `do=filters`; the ACL map allows that action to operators.
* **Other pages** use the same bar: Rules (the filters are now above the cards and keep the *All / Active / Test / Quiet*
  chip), IP lists (Lists and Entries: Type, Mode, Status and Family are pick lists with the table's own words, *On* /
  *Off*, *IPv4* / *IPv6*), Temporary overrides, Audit log (the Event pick list has every event the panel writes,
  and Actor lists the actors seen), Look up a visitor and Users. An empty list under a filter says "No rows match the
  filters".
* **Fixes:** `act=ALLOW` now finds `allow` rows (FL-11). Live traffic's first load keeps the newest 300 rows that
  **match**, not the newest 300 rows read (a rare match was lost), and says when its 2 MiB read ended before the start
  of the window (FL-5). Temporary overrides filters while it reads Redis and says "200+ (capped)" when it stopped at 200
  (FL-6). Live traffic stops polling and says so when the session has ended, and with nothing matching it says how many
  rows were read instead of "Waiting…" (FL-7); it remembers the refresh interval and rows kept in this browser and says
  that compressed days need the Requests page (FL-13). *Look up a visitor* links to Requests with the visitor and the
  same filters (it reads every day, compressed ones too) (FL-10).

## The Rules page (2026.11.46)

Labels and layout only: `guard/rules.json`, the rule fields, the POST fields and their names, the validation, the precedence, the audit
events and the routes (`?r=rules`, `&edit=`, `&new=1`, `&impact=1`) are unchanged.

* **Filter chips** above the list: *All* · *Active* · *Monitor* · *No matches in 7 days*, each with its count (`?show=active|test|quiet`; the
  quiet count comes from the snapshot's rule hits, a switched-off rule is counted under All only). The older filters (search, action, field
  ...) are under *More filters*, with *Install starter set*.
* **One card per rule**: name, the *Active* / *Monitor* pill (and *Off* / *Expired*), one plain sentence, and the requests in 24 h and in
  7 days and the last match (from the snapshot), then Edit, Duplicate, Switch on / off, Delete (confirmed) and the priority arrows, for the
  roles that have them today. The sentence is built from the rule (`gp_rule_sentence`): "**Block** visitors whose browser name contains
  **python-requests**, **curl/** or **Wget** and 2 more", "**Send** visitors on pages that start with **/wp-login.php** **to a browser
  check**", "**Show a CAPTCHA** to visitors from **US** or **DE**", networks with their short names ("Hetzner (AS24940)"). The starter rules
  keep their names and get a sentence the same way. The rule id stays visible in grey monospace.
* **The editor** opens as a side panel next to the list from 1280 px, below the list on narrower screens:
  * *This rule says*: the sentence of the rule as saved.
  * **When**: one row per condition with the field (browser name, page path, country, network), the match type (contains, is exactly,
    starts with, matches the pattern, or their opposites; *is one of* / *is none of* for country and network) and the values, one per line;
    *Remove this condition*; *+ Add another condition*. The technical names (`ua_type`, `ua_op`, `ua_values` ...) are in grey under each
    field and in its `?` tooltip.
  * **Then**: *What to do* as three large choices (*Block* · *JS challenge* · *CAPTCHA*; *Log only* is shown only on a rule that has it)
    and *How* as two (*Monitor* / *Active*). Switching to Active still needs the acknowledgement it needs today.
  * *More settings* (folded, opens by itself on an error inside): priority, expiry, proof-of-work bits, note, skip verified crawlers,
    switched on.
  * **What this rule would catch** (`#rule-catch`): only when the button is pressed (`&impact=1`, or *Preview*), never on opening the editor.
    It reads the last 7 days of the request log (plain and compressed, within the time and size budget of the User-Agent preview) and shows
    the requests in 7 days and in 24 hours, the addresses, how many of the matched User-Agents look like a real browser, and the five
    most matched User-Agents (each flagged *browser-like* when it is). A verified crawler the rule skips is not counted. The 2-day impact
    details of earlier versions are folded under it.

## Redesign: the shell, Overview, Traffic, Cases, Visitor and Rules (2026.12.22)

The converted pages; the look and its parts are in [design-system.md](design-system.md), the page map in
[redesign/IMPLEMENTATION.md](redesign/IMPLEMENTATION.md). Where the sections above describe the sidebar, the header, the Overview, the
Requests, *Look up a visitor* or the Rules page, this section replaces them.

* **Menu:** Overview, Alerts, Traffic, Rules, IP lists, Temporary overrides, then Models, Health and jobs, Settings, Users. The menu button folds it to
  icons on a wide screen and slides it in on a narrow one; a phone also has a bottom bar (Overview, Alerts, Traffic, Rules). The card at the
  foot of the menu says whether protection is on, how many rules and lists are in monitor mode, and (administrators) pauses or resumes it.
* **Search** (top bar, Ctrl K): an IP address, network (ASN), device id or path filters Traffic; the name of a rule or IP list opens that page; any
  other text is a User-Agent filter. Settings are not searched yet.
* **Overview** (`?r=dashboard`): four numbers, the chart, *Open alerts*, the fastest growing groups and the share that reached the
  site (**Allowed**). Alerts are worked out on the page from the health alerts, the search index and the monitored rules and lists; nothing is stored but the
  count. *Health, funnel and jobs* (`&view=details`) is the previous dashboard.
* **Groups** (`?r=logs&view=groups`): page visits of the last 24 hours by visitors with the same browser and network, compared with the six
  days before. One address opening one product is one visit; the JS challenge's own requests and the page's AJAX calls add none. A group of
  50 or more addresses whose visits are at least 90 % product and category pages is compared with your other visitors who passed the check, at the same number of page
  views (2026.12.38). When it opens **clearly more different pages** than they do, or when **hardly anybody of it passes the check**, it is marked *Suspicious*. Basket and checkout requests clear no group (2026.12.32: until then
  1 % of addresses doing so did; any bot can send them), and those page views are left out of the 90 % share. Without enough other visitors to compare
  with, no group is suspicious. The alert says how it differs from them and how many addresses used the basket, as a fact that can be faked. A suspicious group that is **Already stopped** (2026.12.35: in 24 hours fewer than 20 of its page views, and at most 5 %, were
  allowed) says so and opens no alert; it is one again as soon as more get through ([why these limits](redesign/IMPLEMENTATION.md#the-scraper-rule)). No alert is opened for a group that a CAPTCHA or block rule without a path condition already
  matches; a JS challenge rule does not count, a scripted browser passes it. Many visitors on the same few pages, such as a campaign, are not. Outside the main country the
  same browser across several networks is also listed per country when it is suspicious. **The site's main country** is the one set in
  Settings -> Analyzer (`analyzer.main_country`); left empty it is chosen automatically, as the country that brings the most different small
  networks on a typical day of the last week. The Groups view shows which is in use; set it if you know it ([details](redesign/IMPLEMENTATION.md#cases)). A network not in the log is looked up in the GeoIP
  files; an unknown one is never suspicious. Product and category pages are those whose path starts with `product` or `category`, or `route=product/...`
  (`panel.product_section` and `panel.category_section` in the config change the words).
  When product pages cannot be recognised the page says so. Needs the search index; cached for 10 minutes.
* **Traffic** (`?r=logs`): the Requests page as described above, in one table. A row opens the request beside the list: the signals,
  the group it belongs to, every logged field, labels, and a temporary override for the IP (Block, CAPTCHA, JS challenge, Allow, for a chosen time).
  *Live* opens the Live view (`?r=live`): the newest requests as they arrive, their numbers, a watch list and a fixed time window. Without
  JavaScript every row is a link to its own page.
* **Alerts** (`?r=dashboard&view=cases`): what needs a decision, one alert per thing: a rule, list or limit that blocks likely customers, a
  suspicious group, a rule or list ready to activate, a CAPTCHA nobody solves, a health problem. Each alert shows its signals and offers a few
  choices; the button names the chosen one. A rule made for a group **starts in monitor mode**: it blocks nobody until you activate it. The
  guard applies the first matching rule only, so the new rule is placed before an earlier JS challenge or log rule that would take some of
  the group (never before a CAPTCHA or block rule; only while the global JS challenge is on), and the alert shows the priority, or says
  which rule runs first, before the button ([details](redesign/IMPLEMENTATION.md#where-a-group-cases-rule-goes-20261227)). For a
  group, *Before you act* lists what may speak for real users (an in-app browser, baskets, cookies, ad tags); a bot can copy each of them.
  A customer is *confirmed* only by a solved CAPTCHA; otherwise the alert is *Possible customer (not confirmed)*. *Keep the block* is
  preselected in **both**: programs solve CAPTCHAs too, so allowing or returning a rule to monitor mode is always your click. A *Ready to
  activate* alert with any possible customer preselects *Keep monitoring* and links to their requests in Traffic (8 IPs a link, 40 at most). A visitor who floods the basket (15 `cart/add` within a minute or 40 within ten) is never one.
  A monitored rule that matched a **confirmed** customer is never *Ready to activate*: the alert names the customers and links to their requests (2026.12.35).
  *Resolved* lists the alerts resolved in the last 30 days, with **Undo**. The thresholds and their limits are in
  [redesign/IMPLEMENTATION.md](redesign/IMPLEMENTATION.md#cases).
* **Visitor** (`?r=identity&id=...`, opened from Traffic): first *Signals* and *What blocked or challenged them* (the rule, list, limit or
  override, with a link); then recent requests and *Take action* (Block, CAPTCHA, JS challenge or Allow for a chosen time, as in the request panel), what
  is known about the address or device, the operator label and the User-Agents seen. The filter is folded under *Filter*.
* **Rules** (`?r=rules`): one row per rule with **Active / Monitor / Off**, what it does, and its matches in 24 hours and 7 days. A rule that would
  also stop visitors who passed the JS challenge is not activated from the table: the editor opens with the impact preview. The editor is a
  drawer at the right, with Move up / down, Duplicate and Delete. *Test a request*, the precedence note and the starter rules are below the
  table; sort and filters are under *More filters*.
* **Undo:** the confirmation of an action taken on an alert, the request panel, the visitor view or the Rules table has an *Undo* button.
* **IP lists, Temporary overrides, Health and jobs** (2026.12.23) have the new look too. IP lists is one page (lists, feeds, bypass list,
  address check); a list's editor and entries, a feed and a job open in a panel at the side. A rule or blocklist in monitor mode is called ready
  to activate only with evidence of automation; see [redesign/IMPLEMENTATION.md](redesign/IMPLEMENTATION.md#ready-to-switch-on-20261223).
