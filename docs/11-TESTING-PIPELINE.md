# Testing the data pipeline end to end

"I visited the site and nothing shows in the panel." This page explains where the
data goes, why it may not arrive, and how to prove each stage works.

## The pipeline

| # | Stage | Who | Where the evidence is |
|---|---|---|---|
| 1 | PHP loads the guard (`auto_prepend_file`) | PHP, on every PHP request | a new line in the log (stage 2) |
| 2 | One JSON line per request (plus one outcome line after the page is built) | `guard/log.php` | `logs/guard-YYYYMMDD.jsonl` |
| 3 | Counters and verdicts | Redis | `redis-cli -n <db> keys 'gv:*'` (names depend on your prefix) |
| 4 | Overview numbers | `scripts/analyzer-cron.sh snapshot`, every 15 min | `analyzer/snapshot.json` |
| 5 | Panel pages | `panel/` | **Requests** reads stage 2 live; **Overview** reads stage 4 only |

Two consequences people trip over:

- **Overview numbers lag by up to 15 minutes and are zero until the `snapshot` cron has run once.** The **Requests** page has no such delay.
- A request that never reaches PHP is never logged. That is by design (see below).

## Why your own visits may not appear

Check in this order. The dashboard card **Data pipeline** (and the hint on an empty **Logs** page) shows the verdict for the first four.

1. **Guard not loaded.** `auto_prepend_file` is missing, wrong, or a `.user.ini` change is still cached (PHP waits up to 5 minutes, `user_ini.cache_ttl`). `.user.ini` only applies to PHP files in that directory and below.
2. **Page served from a cache without running PHP** (LiteSpeed Cache, a CDN, a full-page cache plugin). Anonymous visits to cached pages are invisible to the guard; logged-in and uncached URLs are not. Test with a URL that is never cached, e.g. `/?gvtest=1234`.
3. **Log directory missing or not writable** by the PHP user. Look at `logs/guard-errors.log` for `log_write_failed`.
4. **Kill switch on** (`guard.off` exists): the guard returns before logging.
5. **Looking at the wrong day.** The Logs page shows today's file by default. PHP names the file with its own `date.timezone`; the analyzer uses the system time zone of the cron user. Keep both on the same zone.
6. **Overview too early**: see above; run `scripts/analyzer-cron.sh snapshot` by hand.
7. **Your visits come from an address you did not expect.** Behind a CDN or proxy the guard sees the proxy's address unless `cdn_ranges` lists it (the panel has its own `trusted_proxies`, see docs/09). Filter the Logs page by path instead of address.

## Manual test on the real server

Run these on the server, in the guard directory (`cd /home/youruser/bot-guard`).

1. Make a request that cannot come from a cache and mark it:
   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' -A 'Mozilla/5.0 (X11; Linux x86_64) Chrome/126.0' 'https://YOUR-SITE/?gvtest=step1'
   ```
2. Check it was logged (wait up to 5 minutes after any `.user.ini` change):
   ```bash
   grep gvtest logs/guard-$(date +%Y%m%d).jsonl | tail -3
   ```
   One line expected. If there is none, the cause is stage 1, 2 or 3 above. Nothing else is worth checking before this works.
3. Repeat from another machine or network (a phone on mobile data) with `?gvtest=step3`. The `ip` field must show that machine's address, not yours.
4. Open the site in 3 browser tabs at once, reload each. Expect one line per request, all with the same `dev` value once the browser holds a token (`tok` is `v`).
5. Open the panel, **Logs**, type `gvtest` in the path filter. The same rows appear within a second.
6. Build the dashboard numbers now instead of waiting:
   ```bash
   scripts/analyzer-cron.sh snapshot
   ```
   Reload the **Overview**: *requests* must be at least the number of lines in today's file.

## Automated test (no server needed)

```bash
bash scripts/e2e-pipeline.sh
```

It starts a private PHP server, Redis and log directory, and sends real traffic:

- 5 different client addresses (separate `127.0.0.x` source addresses), 3 requests each
- one browser with 6 parallel tabs sharing a cookie, plus a second browser with its own cookie, checking one token and one device id per browser
- 200 requests, 20 at a time, from 10 addresses, checking no line is lost or torn
- HEAD, an exempt path, and an application 404 with its outcome
- the analyzer snapshot, then the panel's own readers (paging, address, path, status and action filters), comparing counts at every stage

It needs `php`, `curl`, `python3` and `redis-server`. Expected last line: `PASS 35  FAIL 0`.

It cannot test: a real cache or CDN in front of PHP, real browsers, IPv6 on your network, or your server's `auto_prepend_file`. Those need the manual test above.

## Background jobs, job health and the dashboard

```bash
bash scripts/jobstatus-selftest.sh    # status recording: success, failure, crash by signal, lock skip, bad Python, warnings, results, redaction, 64 KiB cap, logrotate fields
python3 analyzer/selftest.py          # includes the crontab parser (CageFS, empty, commented, duplicates, wrong path, @daily, env lines, CRLF), KPI / top-list folding
php scripts/panel-selftest.php        # job health (all states, clock skew, missing / corrupt file), every alert, the cron setup lines, the dashboard and Jobs page in four situations
bash scripts/cron-check.sh            # on a real install: the live crontab report
```

`jobstatus-selftest.sh` uses a fake Python and temporary directories only; it needs `php` (for the secret redaction) and `python3`.
The dashboard is rendered with no snapshot, a stale snapshot, everything healthy and everything failing, with PHP warnings turned into failures.
`panel-layout-test.sh` seeds job status and a snapshot so the dashboard and Jobs pages render with real content, and fails on any PHP warning.

## Panel layout (tabs, tooltips, include / exclude filters)

```bash
php scripts/panel-selftest.php        # filter parser / matchers (every operator), chips, tabs markup, tooltip texts for every field, CSS
bash scripts/panel-layout-test.sh     # real browser (Playwright): every page at 1600 px and 390 px, tabs, tooltips, chips
php scripts/quickmenu-selftest.php    # the Block / allow menu: what is in force, warnings, permanent block, every Undo, Redis down
bash scripts/panel-quickmenu-test.sh  # the same menu in a real browser at 1440 and 360 px: every row, keyboard, focus, no script
bash scripts/panel-smoke.sh <url> <panel-path> <user> <pass>   # also runs the layout test when node + playwright exist
```

`panel-layout-test.sh` copies the repository to a temp directory, installs a login there, writes sample log and audit
rows, serves it with PHP's built-in server and runs `scripts/panel-layout-test.js`: no horizontal page scroll at either
width, the wide layout really uses the screen, no console error, CSP violation or request to another origin, tabs by
click / arrow keys / hash, a rejected Settings or Rules save opening the tab with the error, tooltips (tap, Esc, outside
tap, not cut off), filter chips. It needs `node` and `playwright` with Chromium and skips cleanly without them; `bash scripts/test-all.sh`
runs it (and lists it as SKIPPED, with the reason, where Playwright or Chromium is missing). Pass a directory to keep screenshots. Nothing is written into the working tree.

## Access rules

```bash
php scripts/guard-selftest.php        # engine: every condition, op, <empty>, regex errors, precedence helpers
bash scripts/rules-e2e.sh             # HTTP: block/challenge/log/monitor + the whole precedence chain
bash scripts/bench-gv-run.sh          # gv_run p50/p99 with 0 / 20 / 200 rules (run on both branches)
php scripts/bench-log-append.php      # one log append, previous writer vs now (add a `dd ... oflag=dsync` load on the same disk to see a busy disk)
python3 scripts/gen-log-fixture.py --out /tmp/logs --days 9 --rows-per-day 150000   # about 80 MB a day; then time analyzer/snapshot.py, run_verify.py, run_nightly.py with --config pointing log_dir and model_path at scratch paths
```

GeoIP has its own sections in the same suites: `guard-selftest.php` (lookup edge cases on generated range files:
first / last range, gaps, IPv4-mapped IPv6, corrupt / truncated / missing files, unknown-country semantics,
validation, cache), `panel-selftest.php` (upload, rollback, staleness, warnings, tester, impact preview),
`analyzer/selftest.py` (range merging, `geoip.dat`, a generated `.mmdb`, atomic swap, sanity failures, and a check
that PHP and Python resolve the same addresses from the same file) and `rules-e2e.sh` (country rules over HTTP,
precedence, an unplaced visitor, a broken database, and "country rule + Googlebot UA + Redis down"). The
fixtures are generated in temp directories; nothing binary is committed.
`bash scripts/bench-gv-run.sh` also prints the geo rows (`--geo-log`, `--geo-rules=200`, `--geo-rules=200 --geo-ua`,
`--lookup`); `php scripts/bench-gv-run.php --geo-rules=200 --match` times the rule loop alone.

IP lists: `guard-selftest.php` (lookup edge cases on generated kind-3 files, the search against a brute-force scan for every
table size from 1 to 200, corrupt files, the code of step 3a), `panel-selftest.php` (parser, ranges, the merge by value, refusals,
the save / confirm / accept flow, compile, rollback, health and alerts, warnings, filters, the page), `analyzer/selftest.py`
(parser, merge, compile, atomic swap, **PHP and Python build the same bytes**, the PHP guard reads what Python wrote, snapshot
counts), `rules-e2e.sh` section L over HTTP (block / allow / monitor, allow beats rules and an operator deny, block beats the
known-bot pass, both lists = allow wins with the panel warning, kill switch, exempt paths, holdout, zero Redis commands, broken
files, Redis down) and `panel-smoke.sh` / `panel-layout-test.sh` (the page at desktop and phone width).
`php scripts/bench-gv-run.php --list-lookup` times the lookup alone, `--lists=100000,10000` the whole `gv_run` with an allow and a
block file of 100k IPv4 + 10k IPv6 ranges each. The safety caps are tested in PHP and Python (0/0 in allow with and without force, a /12 in allow, private / loopback / link-local / server address / IPv6 equivalents in block, a mixed valid / invalid SFTP-style file, byte parity of the files and the status, `rules-e2e.sh` L70-L74), the block check before the handshake in `rules-e2e.sh` L60-L68, and the "deny under an allow list" warning in `panel-selftest.php`. All of it works in temp directories (`GV_LISTS_DIR`, `GV_AUDIT`).

Image CAPTCHA: `guard-selftest.php` (the five levels, the answer alphabet, image generation at every level - PNG, size, characters, repeatability -,
normalisation of Persian / Arabic digits, the nonce (answer commitment, binding, expiry, tampering, parser limits), token levels and old-token
compatibility, the rule action matrix, the headless scoring function with every signal and weight, the log keys, config validation, the page, and the
"GD missing" fallback via `GV_CAPTCHA_NO_GD`), `panel-selftest.php` (impact preview, the GD alert, the Settings tab, tooltips, the dashboard KPIs),
`analyzer/selftest.py` (the KPIs), `rules-e2e.sh` sections M and K2 over HTTP (the answer is found by brute force with `scripts/captcha-solve.php`, the proof of
work with `scripts/pow-solve.php`: the whole flow, wrong / right / Persian-digit answers, attempts, single use, the token level, every "never shown" case, the
per-IP budget with no Redis work, escalation (also a client that drops its cookie, the Redis flag, its removal on solve, command and connection counts), the 20-bit answer-bound proof while Redis is down, CAPTCHA instead of the device 429, GD missing, Redis down) and `scripts/browser-test.js` (a real browser
that looks headless is escalated and solves it; one that does not passes without it). `php scripts/bench-gv-run.php --cap-gen` times the page generation per
level, `--cap-rules=20` / `--cap-match` the request path with captcha rules, `--esc` with escalation enforced. CI installs GD (`extensions: gd`); the suites run the "GD missing" case with the knob on a PHP that has it.

`rules-e2e.sh` needs `php`, `python3`, `curl`, `redis-server`; it creates and removes `guard.off` in the project root.
