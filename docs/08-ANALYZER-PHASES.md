# Analyzer and later phases (Phases 2 to 4)

The offline analyzer, the holdout and overrides, and response outcome capture.
Phase 1 (the guard) is in the [README](../README.md) and
[07-CONFIG-REFERENCE.md](07-CONFIG-REFERENCE.md); Phase 5 (the admin panel) is in
[09-ADMIN-PANEL.md](09-ADMIN-PANEL.md).

## Phase 2 — offline analyzer

Phase 2 adds an **out-of-band Python analyzer** (`analyzer/`) that reads these
same JSONL logs, writes verdicts into Redis, and stops there. It never sees a
live request, never blocks and never challenges — the in-band PHP guard remains
the only component that touches traffic. The guard reads the verdicts as cheap
Redis GETs and folds them into the score it already computes.

Everything Phase 2 adds is **shadow-first**: the verdicts are always logged, but
only change a decision once you switch a `signals` toggle on. See
[`analyzer/README.md`](../analyzer/README.md) for the analyzer's own operator guide.

### Requirements

Python 3.9+ (3.8 is end-of-life) and `python3 -m pip install -r analyzer/requirements.txt` (redis,
scikit-learn, numpy). Redis must be reachable by both the PHP guard and the
analyzer — it is the only channel between them. Without Redis both sides simply
degrade: the guard runs as in Phase 1, the analyzer computes and reports without
storing.

### Verdict contract

All keys are written by Python and read by PHP. All are optional — absence means
no signal — and all carry a TTL, so a stopped analyzer cannot pin a stale
verdict forever.

| key | writer | value | TTL | effect in the guard |
|-----|--------|-------|-----|---------------------|
| `gv:botok:{ip}` | `run_verify` | `"1"` | 86400 | The UA-claimed bot is forward-confirmed. Logged as `botv=ok`; the known-bot pass stands. |
| `gv:botbad:{ip}` | `run_verify` | `"1"` | 3600 (`botbad_ttl`) | The UA claims a known bot but reverse DNS failed. Logged as `botv=bad`; **revokes** the pass and adds `BOT_FAKE` (+35). |
| `gv:rep:{dev}` | `run_nightly` | signed int, clamped [-50, 80] | 1209600 (`rep_ttl`, 14 days) | Behavioural reputation. Logged as `rep`; added to the score when `signals.reputation` is on. |
| `gv:ml:{dev}` | `run_nightly` | int 0..100 | 86400 | Isolation Forest anomaly level. Logged as `ml`; `round(ml * ml_weight)` is added when `signals.ml` is on. |

Positive reputation is suspicious, negative is trustworthy — the same sign
convention the static score uses. `botok`/`botbad` are per IP because bots do
not carry the cookie; `rep`/`ml` are per device because they describe a browsing
identity.

`BOT_FAKE` is deliberately **not** gated by any toggle: it is part of the static
score, because a revoked bot claim is a hard signal. It still does not block on
its own (+35 is below the default `hard_block_score`) — an impersonator is
scored like any other client, not summarily blocked.

### Bot verification is three-state

`run_verify` answers `ok`, `bad` or `unknown`. `bad` is written only on a definitive
refutation (PTR answered and no suffix matches; no PTR record; forward lookup does not
contain the address). Timeouts, SERVFAIL, an unreachable resolver and a known bot with
no `bot_suffixes` entry are `unknown`: nothing is written or deleted and the address is
retried next run. A negative DNS answer only counts while a canary name resolves
(`dns_canary`), because glibc reports a refused resolver as HOST_NOT_FOUND. `ok` keeps
`botv_ttl` (24 h); `bad` uses `botbad_ttl` (1 h) so a wrong verdict heals itself.
`run_verify --recheck` re-resolves addresses that already have a verdict.

### Challenge (what it does and does not do)

The nonce is HMAC-bound to User-Agent (and IP), single use (Redis `SET NX`; with Redis
down the handshake stays open), must be accompanied by a SHA-256 proof of work
(`X-GV-P`), and minting is metered per IP. New log acts: `nonce_replay`, `pow_bad`
(403 with `enforce.challenge`, otherwise logged with `sh=1` and the token is still
issued) and `mint_limited` (429 with `enforce.ratelimit`, else `sh=1`). The funnel counts
a shadowed one as an issued token. A JavaScript challenge cannot stop a real headless
browser and a token can still be shared between machines (bounded by `limits.device`
and, over the long run, by `limits.device_hour` / `device_day`). A headless browser that
throws its token away when a budget runs out pays one proof of work per budget; that
price is `challenge.pow_bits`.

### Incremental reading of the logs

At 80 MB of log a day the snapshot (every 15 minutes) used to parse 9 days of JSONL and the bot verification (every 10 minutes) 7 days,
about 700 MB parsed per run and about 6 GB of memory for the snapshot. Now `analyzer/ingest.py` reads each byte **once** and keeps a small
derived store next to the model file:

| Path | What it holds | Size |
|---|---|---|
| `analyzer/.ingest-state.json` | one cursor per day file: byte offset into the (uncompressed) log, a fingerprint of its head, the files' size and mtime | KB |
| `analyzer/rowstore/d-<day>-<hour>.dat`, `o-...` | the decision rows (only the fields the dashboard reads) and the outcome lines of the last 50 hours, as zlib-compressed JSON frames | about a tenth of the log |
| `analyzer/rowstore/h-<day>.dat` | the rows that matched an access rule or an IP list, 9 days (the Rules and readiness numbers) | small |
| `analyzer/daily/<day>.json` | the hourly bucket of every hour that left the row store (the 7-day chart) and the crawler claims per address with counts and last-seen time | KB to a few MB |

* A run parses only the **new complete lines** of each day file. A line the guard is still writing is left for the next run; the next
  day's file starts at byte 0; a day that logrotate compressed is not read again (the cursor is into the uncompressed stream, the head
  fingerprint proves it is the same content); a file that shrank, or is not the file the cursor belongs to, is read again from the start;
  a missing or damaged summary rebuilds that one day; a run that died half-way is detected by a `pending` marker and that day is read again.
* The result equals a full read of the same logs: `analyzer/selftest.py` builds the snapshot both ways at the same instant on a multi-day
  fixture (midnight, gzip, shrink, rebuild, crash included) and compares the whole payload. Two honest differences: rows are ordered by
  hour inside a day (they are file order in a full read; only the cap on very long top lists could notice), and a row stamped more than a
  day in the future is not stored.
* The store is **derived data**. Delete any part of it and the next run rebuilds it from the logs (the first run after an update does
  that once: it reads the 9 days like the old snapshot did, then never again). An older release ignores it, so an update to a previous
  version through the Update page and back needs no step. `snapshot.py --full-read` and `run_verify.py --full-read` read the log files
  directly, and so does either job when the store cannot be used (it says so in the job warnings).
* `read_lines` (nightly, replay, report) is now a generator that reads a day in two passes (outcomes first) instead of holding it, and
  those jobs ask for only the fields they use.
* **The nightly job runs in bounded memory.** It reads the window once into 128 compressed bucket files (`analyzer/.nightly-spool-<pid>/`,
  removed when the run ends) partitioned by a hash of the identity, then sessionizes and featurises one bucket at a time: every identity
  is wholly inside one bucket, so reputation, labels and the label progress are exactly what a single pass gives. Pass 1 writes the
  reputations and collects the training sets; **the anomaly model and the classifier train on a random but reproducible sample of at most
  200 000 sessions** (a uniform sample, so the classifier's precision estimate is not biased; under the cap it is every session in the
  original order, and the job says "a random sample of N of them" when it was capped); pass 2 scores each identity in batches (one
  scikit-learn call per 20 000 vectors instead of one per session: this, not the reading, was why a night's job ran for hours). The job
  prints and records its phases and peak memory (`Nightly phases`, `analyzer/.laststats-run_nightly`).
* A day that exists as both `guard-<day>.jsonl` and `guard-<day>.jsonl.gz` is read **once** (the plain file when the archive is not older;
  both when the archive is older, which is a day archived and written to again). It used to be counted twice.

The cron wrapper runs every analyzer job under `nice -n 19` and `ionice -c3` when those tools exist (`GV_LOWPRIO=0` turns it off) and
the Python entry points also set `nice 19` for a run started by hand.

### Cron

```
PATH=/usr/local/bin:/usr/bin:/bin
*/10 * * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh verify  >/dev/null 2>&1
17 4   * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh nightly >/dev/null 2>&1
41 5   * * 0 bash /full/path/bot-guard/scripts/analyzer-cron.sh train   >/dev/null 2>&1
```

Each mode takes a `flock`, so overlapping firings never write partial verdicts: nightly / train / train-clf wait for the shared write lock
(`GV_LOCK_WAIT`, default 900 s), the worker takes it only around a job that writes models or verdicts, the other modes skip when their lock is busy. The weekly `train` run trains a **candidate** model,
never the live one; promote it explicitly (panel "promote" or `ctl.py promote`)
to put it in force.

### New log fields

`botv` (`ok` / `bad` / empty), `rep`, `ml` (`-1` means no verdict), and `esc` —
the effective score. `sc` remains the pure static score, so `esc` next to `sc`
shows exactly what the new signals contributed.

```bash
# Distribution of bot verification verdicts.
jq -r 'select(.bot!="")|.botv' logs/guard-*.jsonl | sort | uniq -c | sort -rn

# Requests where the Phase 2 signals actually moved the score.
jq -c 'select(.esc != .sc)|{ip,dev,sc,esc,rep,ml,act,sh}' logs/guard-*.jsonl

# Top devices by anomaly level.
jq -r 'select(.ml>=0)|[.ml,.dev]|@tsv' logs/guard-*.jsonl | sort -rnu | head -20
```

### Keep the two configs in sync

`known_bots` and `bot_suffixes` live in **both** `guard/config.php` and
`analyzer/config.py`. They are one contract seen from two sides: the analyzer
decides which addresses are impersonators, the guard honours the verdict. If
they drift, the guard keeps passing a UA the analyzer never checks.

### Evaluating the signals

To generate labelled bot traffic, point a headless browser or HTTP client you
control at a **staging copy** of the site, let it browse, then run the nightly
job and confirm those device ids come back with a high `ml` and a positive
`rep`. Compare against your own real browsing session on the same staging copy.

### Phase 2 rollout

1. Install the requirements and wire both cron jobs. Leave
   `signals.reputation` and `signals.ml` **off**.
2. Run about two weeks. `botv`, `rep`, `ml` and `esc` appear in every log line
   while `esc` still equals `sc` — nothing can change a decision yet.
3. Read the logs. Check that devices you believe are human carry a negative
   `rep`, and that `esc` would only have moved requests you are happy to move.
4. Enable `signals.reputation`. Watch the `403` and `challenge` rates.
5. Later, enable `signals.ml`, and tune `ml_weight` (and the reputation weights
   in `analyzer/reputation.py`) from what the logs show.

Bot verification needs no toggle and is safe from day one — it only ever
replaces a blind pass with a checked one.


---

## Phase 3 — measure, tune, then classify

Phase 3 adds no new detection surface. It makes the first two phases
**measurable**: a control group that produces unbiased outcome data, a replay
tool that answers "what would this change have done?" against real history, a
report that turns the KPIs into one command, a fast escape hatch for false
positives — and only then a supervised classifier, trained on labels that do
not come from the guard's own decisions.

### Holdout control group

```php
'holdout_pct'  => 0,                 // 1-2 is the right place to start
'holdout_salt' => 'CHANGE_ME_TOO',   // any stable string
```

A deterministic slice of identities is scored and logged exactly as usual, but
never actually challenged or blocked. Those requests carry `hold=1` and the
intended action with `sh=1`, so the report can compare the enforced population
against a population nothing was done to.

**What it costs:** those requests are genuinely unprotected. At 1% that is one
visitor in a hundred, which is why the value is clamped at 5 — it is a
measurement sample, not a bypass.

**What it buys:** the only unbiased outcome data the system has. Every other
label is contaminated by enforcement — `challenge_unsolved` means "we
challenged it and it did not answer", which says as much about the guard as
about the client. The holdout is also the only way to estimate **false
negatives** at all: whatever the holdout shows and the enforced population does
not is what enforcement is hiding from you.

Rate limiting (`429`) is never held out. It is resource protection, not
classification, and the holdout must not become a way to hammer the site.

**Identity limitation:** a holdout identity is never challenged, so it never
receives a token, so it has no stable `dev` and falls back to `ip|uah`. Holdout
data is therefore **sound in aggregate only** — the nightly job deliberately
writes no per-device reputation or classifier verdict from holdout sessions.

Changing `holdout_salt` reshuffles who is in the holdout, so change it rarely.

### Operator overrides

```bash
python3 analyzer/ctl.py show  <device_id|ip>     # run this FIRST
python3 analyzer/ctl.py allow <device_id> --ttl 3600
python3 analyzer/ctl.py deny  <device_id|ip> --ttl 86400
python3 analyzer/ctl.py challenge <device_id|ip> --ttl 3600    # the check page until the client holds a token
python3 analyzer/ctl.py captcha   <device_id|ip> --ttl 3600    # the image CAPTCHA until the client solved one
python3 analyzer/ctl.py list  [--kind allow|deny|challenge|captcha]
python3 analyzer/ctl.py clear <device_id|ip>
```

When someone reports being blocked, `ctl.py show` is the first response: it
prints every `gv:` verdict for that identity — reputation, anomaly level,
classifier level, bot verification, honeypot history and any override — which
usually explains what happened without reading a log line. The device id is the
leading field of the `_gv` cookie.

**Allow is ungated, deny is not.** A permissive override can only ever make the
guard less strict, so it is safe in any mode and takes effect on the customer's
very next request — it is the five-second fix. A restrictive override is an
enforcement action, so it respects `enforce.block` like everything else;
otherwise monitor mode would no longer mean what you were promised. Allow wins
over deny. Every override carries a TTL, and TTLs above 30 days are refused: an
override that never expires is a config change in disguise.

### Classifier labels: how each source is set up

The supervised classifier trains only when the nightly run has at least `clf_min_positive` (default **50**) bot-labelled *sessions* and at least one human-labelled one. Until then
nightly says `Classifier: skipped: 0 bot-labelled sessions ...`: that is **normal on a new install**, it is shown as an informational note (not "did nothing useful") as long as the
rest of nightly did its work, and the Models page and the dashboard details show the progress: `labels: 0 / 50 positives — sources: honeypot hits, refuted crawler claims, your blocks, operator ground truth`.
A positive never comes from what the guard merely did to a visitor (see `analyzer/labels.py` for why *challenge unsolved* is never a label). There are five sources:

1. **Honeypot hits.** A link no human can see. Put an invisible link to the guard's honeypot path in your pages, for example
   `<a href="/old-archive" rel="nofollow" tabindex="-1" aria-hidden="true" style="position: absolute;left: 0;top: 0;width: 1px;height: 1px;overflow: hidden;clip-path: inset(50%); white-space: nowrap;">archive</a>` (the path is `honeypot_path`, default `/old-archive`; it must
   answer 404 today, and `robots.txt` must contain `Disallow: /old-archive` (your `honeypot_path`) so honest crawlers stay away). Every session that requests it is a positive. Nothing else to enable: the guard logs the hit
   (`hp`) whatever `enforce.*` says, and the nightly run reads it.
2. **Refuted crawler claims.** A client that says it is Googlebot (or another entry of `known_bots`) and fails the reverse-DNS check. This needs the `verify` cron job
   (`*/10`, `analyzer-cron.sh verify`) and `known_bots` / `bot_suffixes` in the configuration (shipped for Google, Bing and AdsBot); verdict `bad` is written to the log row (`botv`) and counted.
   The guard's own network checks (`bot_asns`, `bot_ranges`, since 2026.12.07) write the same verdict in the request path. A refuted claim of a name that is also in
   `preview_bots` (`facebookexternalhit`) is **not** a label (2026.12.15): the guard treats such a request as a link preview, and the label builder skips the rows logged
   before that with `botv` `bad` for it (the Instagram and Facebook apps prefetching a shared link on the phone). It reads the names from the guard's configuration
   (`scripts/config-dump.php`), or uses the shipped list.
3. **Your own blocks** (`owner_rule`, 2026.12.31). An identity that matched an **enforced** access rule whose action is *block*, an entry
   of a **manual** IP blocklist, or an enforced CAPTCHA rule that was shown to at least 20 clients and solved by fewer than 5 % of them,
   **and** that never solved a CAPTCHA (nor did another request from its address and User-Agent). Basket and checkout requests do not remove
   this label (2026.12.32): any bot can send them. An identity that matched and solved a CAPTCHA, or has a served order (below) without
   flooding the basket, is **excluded** from both classes rather than labelled human. Lists kept by a feed and monitored rules or lists never count; requests with `STAFF` or an allow override are not
   labelled. The rules are read as they are now (`guard/rules.json`). This is your decision that the traffic is unwanted, so check
   your block rules: a rule that blocks a whole country teaches the classifier that its visitors are bots.
4. **Operator ground truth.** A text file, `analyzer/ground-truth.txt` (the config key `ground_truth_path`, or `--ground-truth FILE` on `run_nightly.py`), one `identity,label` per line, `1` = bot and `0` = human, `#` comments
   allowed. The identity is a device id or an address. The usual way: run a scraper you control against a staging copy, then list its device ids / addresses as `1`. Ground truth wins over every inferred label.
5. **Autopilot** (2026.12.36, [17-AUTOPILOT.md](17-AUTOPILOT.md#alerts-and-labels)). The visitors of an action that stood for a day without one of them solving the CAPTCHA are bots; those who solved it in an action that was undone are human. Kept in
   `analyzer/.autopilot-labels.json`. Your own label, a honeypot hit and a refuted crawler claim win over it, and a confirmed customer is never labelled a bot by it. A rule Autopilot made (`ap-...`) is not one of *your blocks*.

A **verified crawler** has no label at all, and is left out of training, the trial run, the check before a promotion and *Simulation* (2026.12.36).

Humans are labelled only on strong evidence, from two inferred sources (plus the operator's ground truth). **Solved the check, came back, browsed:** solved the handshake, browsed at least 20 s,
came back more than once, never looked like a script library, and (2026.12.31) neither matched one of your blocks above, nor belongs
to a *suspicious group* (one User-Agent on one network, or in one foreign country, reading far more different pages than the other visitors do, or hardly ever
passing the check; the Groups page's rule, compared with the other visitors of the window since 2026.12.38, in which basket use counts for nothing since 2026.12.32), nor flooded the basket (15 `cart/add` within a minute or 40 within
ten; `analyzer/ownerlabels.py`): a solved JS challenge proves a browser, not a person. **Completed a purchase** (2026.12.09, source `purchased`; the order success pages since 2026.12.12): the identity's browser navigated (a GET page view,
`nav` 1) to a route in **Settings -> Analyzer -> Purchase routes** (`analyzer.purchase_routes`, one route pattern per line, `*` = one whole route segment). The default is
`checkout/success`, `newcheckout/success` and `payment/*/callback`: the order success page, which every placed order reaches whatever it was paid with, and the page a payment
gateway sends the customer back to. In OpenCart 2.0.3.1 every built-in payment method ends on `checkout/success`: bank transfer, cheque, cash on delivery and free checkout through
their confirm step (an XHR, which does not count by itself), the gateways through their return URL; `newcheckout/success` is the same page of the one-page checkout module. So an
order paid without an online gateway (bank transfer, cheque, COD, crypto, free checkout) is a label too; `payment/*/callback` alone only ever saw the gateway orders. OpenCart's
other `*/success` pages are not orders and are not listed: `account/success` and `affiliate/success` (an account was created) and `account/voucher/success` (a gift certificate
was put in the cart). Add your checkout's own success route if it differs. **A success page needs an earlier checkout step:** OpenCart renders
`checkout/success` without an order, so a client can open it directly. A success route (every purchase route except a gateway return under `payment/`) counts only
when the same identity reached a checkout step **earlier in the same label window**: a request to a `checkout/...`, `newcheckout/...` or `payment/...` route (two
segments or more; `checkout/cart*` and `cart/add` are no step, 2026.12.32), a page view or an XHR, that the shop answered (let in, exempt
included; a challenged or blocked request proves nothing). The success page itself must be served too. An address without a device id also
needs a served row that is neither exempt nor a purchase page: it browsed the shop itself. A success route itself is never a step, so reloading the success
page, or fetching it as an XHR first, proves nothing. A gateway return (`payment/*/callback`, or any pattern you add under `payment/`) is itself a payment step and counts
on its own, as in 2026.12.09. The steps are matched by route (`?route=`, `_route_`, path), so a checkout whose steps live under other routes never makes its success
page count. **This can still be faked:** a client the shop serves can request `checkout/checkout` and then `checkout/success` (two GETs, no
order) and is labelled human; the log cannot tell that from an order, only an order confirmation from the shop can (below). A gateway callback
counts on its own for the same reason. **Order confirmation (2026.12.33).** When your shop calls `gv_confirm_customer()` after verifying a payment
([16-ORDER-CONFIRMATION.md](16-ORDER-CONFIRMATION.md)) and the label window holds at least one mark of a visitor's browser, `purchased` comes
**only** from those marks: no page request labels anybody, and the Models card shows no per-route rows. A confirmed customer who matches one of
your blocks is excluded from training, never labelled a bot; a honeypot hit, a refuted crawler claim and your own ground truth still win, and
`STAFF` identities and scripted clients are never labelled human. A visitor is matched by the mark's device id, or by its address and User-Agent
on requests without a device id for 24 hours around it. Marks from a server (a gateway's own call) name no visitor; with only those, or none,
the page rule of this paragraph still applies and the Models page says order confirmation is not connected. One visit is enough: the 2-session / 20 s rule does not apply, which is what lets one-page customers
stop looking like bots. Cart and checkout-form routes (`checkout/cart*`, `checkout/checkout`, `newcheckout/*` but its success page, the confirm click `newcheckout/payment/confirm`)
never count, because bots reach them: never list them. A row's route is read from the logged query (`?route=...` on the front controller), from its `_route_` and from the request
path (percent-decoded, without its slashes): a shop with SEO URLs rewrites `/<path>` to `index.php?_route_=<path>`, so a friendly success page is matched by its path
(`order-complete` for `/order-complete`). Gateway callbacks are usually in `exempt_params`; since 2026.12.09 an exempt row carries the `tok` / `dev` of the visitor's token or
observe cookie (log only, nothing is decided on it), so the callback is tied to the customer's device. The token cookie is `SameSite=Lax`: it rides on the browser's return
navigation and never on a gateway's server-to-server call. An identity without a device (an address + User-Agent) counts only if it also has a row that is neither exempt nor itself
a purchase proof (it browsed the shop itself; since 2026.12.12, because the success page is a gated page, a client that fetched only that page does not count). Never labelled: an
identity with any `STAFF` row (an operator's order; since 2026.12.09 an exempt row of a staff browser carries `STAFF` too), a scripted client, and any identity with a bot label
(honeypot, refuted claim, ground truth `1`), whichever it bought. The Models card splits the purchase row by route ("by route: `checkout/success`" with its identities and
sessions, a route nobody reached shows 0), so you can see which routes match on your shop; a buyer that reached the gateway callback and then the success page counts under both,
so the routes can add up to more than the purchase row. `purchase_routes` in the analyzer config file (`GV_ANALYZER_CONFIG`) is ignored since 2026.12.12, with a warning on
the nightly job.
A quiet site may show humans before it shows positives. **Operator ground truth `identity,0` is a human whatever else**, with no handshake needed: on an install in monitor mode, where nobody solves the check, it is the way to
get human labels (with observe tokens on, list device ids). The Models page counts every label twice: in **identities** (the unit of the 2026.11.44 gates: 300 human and 50 bot
identities, no identity above 10 % of the bot sessions, at least 2 bot label sources) and in **sessions** (the unit of `clf_min_positive`). Lowering `clf_min_positive` makes the first classifier cheaper and worse; leaving the signal off
(`signals.clf`, the default) means a classifier that is still waiting changes nothing about enforcement.

### What the classifier learns and how it is tested (2026.12.31)

- **Scope.** Only sessions with at least `analyzer.clf_min_requests` (5) requests of the client's own are training material and are
  scored. A scraper that reads one page per address shows no behaviour to learn: rules and alerts are for it.
- **Features.** Timing, the pages asked for and the request headers; when a session was served, also background calls and (with
  `capture_outcomes`) the responses. No score, reason code, action or token state. A response feature has no value for a blocked
  session, and the fitting step hides values until both classes have them equally often, so "no value" does not mean "bot". A feature
  without data in the window, or the same everywhere, is left out; the bundle stores the list it used.
- **Campaigns.** Identities that share a User-Agent on one network (/24, IPv6 /48), or matched the same rule that names **one exact User-Agent**, are one campaign (an IP list, a manual label or a broader rule is none: 2026.12.36),
  and a campaign is never split between training, validation, test and time-forward. One campaign holds at most
  `clf_max_campaign_share` (0.25) of its class. Test recall is therefore recall on campaigns the model has not seen.
- **Trial run.** After each nightly run the candidate scores every session in scope; the Models page lists what it would flag (at or above its threshold, never below 0.5), with
  the reasons and what your protection did. It asks for no judgement (2026.12.36). Nothing reads the list but that page.
- **Report.** `python3 analyzer/clf_report.py --config <analyzer.json> [--min-requests N] [--json]` prints identities, sessions,
  requests per session, blocked share and recall per label source, and checks whether the model reads "this session was blocked".
  It reads the logs and changes nothing.

### New config keys

| key | meaning |
|-----|---------|
| `holdout_pct` | Percent of identities measured but never enforced against. 0 = off, clamped at 5. |
| `holdout_salt` | Stable string that fixes holdout membership. Changing it reshuffles the sample. |
| `signals.clf` | Add the scaled `gv:clf:{dev}` classifier level to the score. Default off (shadow). |
| `clf_weight` | Multiplier turning a classifier level of 0..100 into a score contribution. Default 0.5. |

### New log fields

`clf` (classifier level, `-1` = no verdict), `hold` (1 = in the holdout) and
`ovr` (`allow` / `deny` / empty). A new action, `allow_override`, appears when a
permissive override short-circuits the request.

### Phase 3 rollout

1. **Enable the holdout first** — `holdout_pct = 1` and a real `holdout_salt` —
   and let it fill for a couple of weeks. Everything downstream reads better
   with a control group in the data.
2. **Never touch a threshold without replaying it.** `analyzer/replay.py` tells
   you exactly what a change would have done to traffic you already have.
3. **Run the report weekly.** It is what turns "enable the next toggle" from a
   leap into a decision.
4. **Enable `signals.clf` last**, and only once an ELIGIBLE classifier has been
   promoted (2026.11.44: split by identity, threshold on validation, never below 0.5 since 2026.12.31, every gate
   passed; the panel refuses the switch otherwise). Since 2026.12.19 the gates
   also ask for precision and recall on the later identities (time-forward),
   recall on the test identities, no human-labelled identity made stricter in
   the 7-day simulation, and something the current protection misses: a
   candidate is eligible only if it catches bots the current protection misses
   without making any labelled human stricter. `run_nightly.py --train-clf
   --candidate` prints the evaluation and the gates on every training run;
   promotion shows the 7-day Replay first. See analyzer/README.md, "How it is
   evaluated".

Bot verification and the holdout need no toggle. Everything else stays
shadow-first.


---

## Phase 4 — response outcome capture

Everything the guard logged before this phase ended at its own decision. A
device that pulls three hundred product pages and a device that walks a stale
URL list into three hundred 404s looked identical. Phase 4 records **what the
host application actually did** with each allowed request.

This is the first guard code that runs *after* the application, so it is held to
one absolute rule: **the capture may never alter the response.** The shutdown
callback emits no bytes, sends no header, sets no cookie, starts no buffer,
never exits, and swallows every Throwable. It does exactly one thing — append
one short line to a file. The test suite compares response bodies and headers
byte-for-byte with capture on and off, across a normal page, a 404, a 500, a
128 KiB body, custom headers and a fatal error.

### Turning it on

```php
'capture_outcomes' => false,   // Phase 4, off by default
```

Off by default, like every other new behaviour. When off, no closure is
registered and nothing changes anywhere.

### Two kinds of log line

The decision line gains `v` (schema version, `4`) and `rid` (12 hex chars),
placed first. A line without `v` predates this phase and simply has no outcome.

The outcome line is separate and deliberately tiny:

```json
{"o":1,"rid":"a1b2c3d4e5f6","st":404,"by":1183,"dur":38.4,"ts":1786134525.912}
```

| key | value |
|-----|-------|
| `o` | always `1`, so the analyzer can split on one cheap key test |
| `rid` | correlation key, matches a decision line in the same file |
| `st` | `http_response_code()` at shutdown |
| `by` | declared `Content-Length`, or `null` |
| `dur` | total request milliseconds |
| `ts` | shutdown timestamp |

A mark of a check page inside an Android app (2026.12.45: `act` `app_js` or `app_nojs`, `of` = the page's `rid`) also has `"o":1` and no `rid`:
every reader passes over it, so it is no request and no feature.

Roughly +40% lines but only a few percent of bytes. The existing rotation
handles it; there is no sampling.

The hook is armed on every path where the guard **returns** and the application
runs — `allow`, `allow_bot`, `exempt`, `allow_override`, and the monitor and
holdout suppressed paths — and on none of the paths where the guard **exits**
having produced the response itself. A `403` or a `challenge` therefore has no
outcome line: `act` already says what happened.

### When there is no outcome line — none of these are bugs

- **The process was killed.** `register_shutdown_function` runs on fatal errors,
  which is exactly why it is the right hook — a request that fataled is itself a
  signal. It does not run on `SIGKILL`, an OOM kill, or a hard server timeout.
  Those requests have no outcome, and the analyzer treats that as unknown.
- **The web server substituted the status.** `http_response_code()` returns what
  PHP knows. A `304` from the server's own cache validation, or an error page it
  generated itself, is invisible here.
- **No `Content-Length` was declared.** `by` is `null`, never guessed. This is
  normal for compressed and streamed responses. Buffering the response to
  measure it would break streaming and downloads, double the memory of large
  pages, and collide with the application's own buffering — so we do not.
  Partial coverage of a safe signal beats full coverage of a dangerous one, and
  the `outcome_cov` feature exists precisely so the model learns how much to
  trust the rest.

If the application calls `fastcgi_finish_request()`, the callback runs after the
client already holds the full response, so the capture costs the visitor nothing.

### Rollout

Outcome capture extends the model feature set, which makes both existing model
bundles stale. **Follow the ordered runbook in [`analyzer/README.md`](../analyzer/README.md)** — getting
it out of order opens a window where the models stop writing verdicts and, if
`signals.ml` or `signals.clf` are on, the effective score silently drops for
everyone.

---
