# Bot Guard analyzer (Phase 2)

Out-of-band analysis of the Phase 1 JSONL logs. It reads log files, writes
verdicts to Redis, and stops there. It never sees a live request, never blocks,
never challenges, and cannot make the site slower or break it — the worst a
broken analyzer can do is leave stale verdicts, which expire on their own TTL.

## Install

```bash
python3 -m pip install -r analyzer/requirements.txt   # redis, scikit-learn, numpy
python3 analyzer/selftest.py                          # expect exit 0
```

Python 3.8+. Redis must be reachable by both the PHP guard and this analyzer.
Without Redis the jobs still run, report what they computed, and write nothing.
Without scikit-learn everything except the anomaly model works when you run the programs by hand. The cron wrapper's preflight
(`scripts/lib-jobstatus.sh`) is stricter: `nightly`, `train` and `train-clf` need `numpy` and `scikit-learn` and are recorded as failed
(exit 3, with the fix in the message) without them.

## Modules

| file | role |
|------|------|
| `config.py` | defaults; override with `GV_ANALYZER_CONFIG` or `--config` (.json or .py) |
| `logs.py` | JSONL reading (plain + gzip, a streaming generator, corrupt lines skipped; one source per day) and sessionization |
| `ingest.py` | the incremental store: parses each log byte once (cursor per day file) so the snapshot and bot verification read only new bytes (docs/08-ANALYZER-PHASES.md) |
| `lowprio.py` | `nice 19` for a job started by hand (the cron wrapper also sets `ionice -c3`) |
| `features.py` | pure per-session feature math; `FEATURE_ORDER` is the train/score contract |
| `reputation.py` | additive reputation formula; every weight is a named constant |
| `botverify.py` | forward-confirmed reverse DNS, resolver injectable |
| `model.py` | Isolation Forest train/load/score, guarded scikit-learn import |
| `redis_io.py` | verdict writes/reads; never raises on a Redis outage |
| `run_verify.py` | fast entry point: bot claims → `gv:botok` / `gv:botbad` |
| `run_nightly.py` | daily entry point: sessions → features → `gv:rep`, and `gv:ml` |
| `iplist.py` | IP list compile: `lists/<id>.txt` + `lists/lists.json` → `lists/allow.bin`, `lists/block.bin` (standard library). Job `iplist_compile` |
| `geo.py` | GeoIP compile: `geo/*.mmdb` / `geoip.dat` → `geo/country.bin`, `geo/asn.bin` (standard library; `maxminddb` optional for `.mmdb`). Job `geo_compile`, cron `analyzer-cron.sh geo` |

## Running

```bash
scripts/analyzer-cron.sh verify     # fast reverse-DNS loop
scripts/analyzer-cron.sh nightly    # reputation + anomaly levels
scripts/analyzer-cron.sh train      # nightly run that trains a CANDIDATE model
```

`train` (and `train-clf`) train a candidate, never the live model: like the
panel's train jobs they pass `--candidate`, so the weekly cron cannot silently
replace the live model. Promotion is a separate, explicit step (panel "promote"
or `analyzer/ctl.py promote`).

The wrapper takes a `flock`, so overlapping cron firings never write partial verdicts: `nightly`, `train` and `train-clf` wait for the shared
write lock (`GV_LOCK_WAIT`, default 900 s), the worker takes it itself only around a job that writes models or verdicts, the other modes skip when busy. Both entry points also accept
`--config`, `--log-dir` and `--dry-run` directly.

Cron:

```
PATH=/usr/local/bin:/usr/bin:/bin
*/10 * * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh verify  >/dev/null 2>&1
17 4   * * * bash /full/path/bot-guard/scripts/analyzer-cron.sh nightly >/dev/null 2>&1
41 5   * * 0 bash /full/path/bot-guard/scripts/analyzer-cron.sh train   >/dev/null 2>&1
```

Exit codes: `0` for a completed run — including one that could not reach Redis
or had no model — and `2` only for the job's own hard failures (bad config,
unreadable log directory).

## Sessionization and features

A session is keyed on the Phase 1 `dev` (the device_id minted by the challenge
handshake) when present, and on `ip|uah` otherwise. An idle gap larger than
`session_gap_s` starts a new session. Features are timing (`gap_mean`,
`gap_std`, `gap_min`, `dur_s`), volume (`n_req`), and behaviour ratios
(`nav_ratio`, `path_uniq_ratio`, `score_mean`, `script_ratio`, `few_hdr_ratio`,
`no_al_ratio`, `detail_no_listing_ratio`) — all derived from fields the guard
already logs.

`path_listing` and `path_detail` are operator-supplied regex lists, empty by
default. Fill them in to enable the "walked straight into detail pages without
browsing a listing" signal; leave them empty and that feature stays a flat 0.0.
Nothing here knows anything about any particular platform.

## Model

Isolation Forest, trained **only on confident-human sessions** (no honeypot hit,
no unsolved challenge, no scripted UA). This is deliberate: the model learns
what normal looks like from whatever it is fed, and in bot-heavy traffic the raw
distribution is partly bot. Training on everything would teach it that scraping
is normal.

Training is refused below `ml_min_train` (default 200) clean sessions — a
manifold fitted on a handful of sessions describes noise. `model.joblib` is
derived from your traffic: it is git-ignored and must never be committed.

Tune `DECISION_SPAN` in `model.py` if the levels in your logs bunch up around 50
(widen it) or saturate at 0 and 100 (narrow it).

## Keeping configs in sync

`known_bots` and `bot_suffixes` exist in **both** `guard/config.php` and
`analyzer/config.py`. They describe one contract seen from two sides: the
analyzer decides which addresses are impersonators, the guard honours the
verdict. If they drift, the guard will keep passing a UA the analyzer never
checks. Change both together.

---

# Phase 3 additions

## The config bridge — thresholds are no longer duplicated

`analyzer/bridge.py` shells out to `php scripts/config-dump.php` and reads the
guard's **effective** configuration: the dump runs through the guard's own
`gv_cfg_load()`, so it reflects the shipped defaults and the forced-monitor
rule. `secret` and `holdout_salt` are stripped unconditionally and there is no
flag to print them.

This is what keeps replay honest — it tunes against the thresholds actually in
force, not a copy that drifted. When PHP is unavailable the bridge warns once
and falls back to the documented defaults; it never raises.

`known_bots` and `bot_suffixes` remain the only intentionally duplicated keys,
because they are the analyzer's own inputs rather than guard thresholds.

## Decision parity

`analyzer/decision.py` mirrors exactly two PHP functions —
`gv_effective_score` and `gv_decide` — and nothing else. Duplicated decision
logic across two languages is a maintenance hazard; the parity test is what
makes it acceptable:

```bash
php scripts/decision-parity.php --emit     # 54 cases of inputs + PHP's answers
python3 analyzer/selftest.py               # recomputes each one and asserts equality
```

The matrix covers every signal-toggle combination, the absent-verdict sentinels
(`rep = 0`, `ml = -1`, `clf = -1`), both sides of `hard_block_score`, every
decision branch, both override values, and the rounding cases — PHP rounds half
away from zero and Python's `round()` does not, which is why
`decision.php_round` exists. If either side changes, the parity test fails
until they match again.

## Replay — never tune a threshold blind

```bash
python3 analyzer/replay.py --set hard_block_score=50
python3 analyzer/replay.py --set signals.clf=true --days 14
python3 analyzer/replay.py --mode full --set ml_weight=0.6
python3 analyzer/replay.py --set enforce.challenge=true --set challenge.pct=10
python3 analyzer/replay.py --set captcha.score=40
```

`captcha.score` (the score CAPTCHA) fills the CAPTCHA column of the decision
table: per decision, how many rows that threshold would send to the CAPTCHA once
`captcha.score_mode` is `enforce` (never a crawler, the control group or a
CAPTCHA-level token; the per-IP CAPTCHA budget is not replayed).

`enforce.*` and `challenge.pct` change what the guard would SERVE (check page,
CAPTCHA, block), printed as a separate "served" section; with a share below 100 %
each visitor is bucketed exactly as the guard does, with the share key read over
the credentials pipe (rows are "unknown" when it cannot be read).

`threshold` mode (the default) is cheap and exact: it reuses the `sc`, `rep`,
`ml` and `clf` already in each log row. Use it for `hard_block_score`, the three
weights and the signal toggles. `full` mode re-derives reputation and anomaly
levels from the window, and is only needed when tuning the reputation weights
themselves.

Replay is **read-only by construction** — it imports no Redis client and opens
no file for writing, and the self-test asserts both.

### Reading the movement table

```
Movement table
  allow->403                      240
  challenge->403                   60

Impact by labelled subset
  bot-labelled rows               260
    newly restricted              240   (recall proxy, higher is better)
  human-labelled rows             560
    newly restricted                0   <-- the number that decides this change
  holdout rows                      60
    would newly be restricted      60   (unenforced slice)
```

The movement table says how much changes; the labelled subsets say whether the
change is good. **The human-labelled row is the one that decides it.** A change
that catches 240 more bot requests and restricts zero human ones is free. The
same change restricting even a handful of human-labelled requests is a
different conversation, because each of those is a real customer.

If the human subset is empty, the report says so explicitly — that means the
window has no confidently-human identities, not that there are no false
positives.

## Labels — and what must never become one

`analyzer/labels.py` produces `1` (bot), `0` (human) or `None` (excluded).

**Positives**, all independent of the guard's own gating: a honeypot hit, a
`botv == 'bad'` refutation (reverse DNS, or the guard's network check of
`bot_asns` / `bot_ranges`), an identity in the operator ground truth, or a
result of Autopilot that held (2026.12.36, `.autopilot-labels.json`). A
refuted claim of a name in the guard's `preview_bots` (`facebookexternalhit`)
is never a positive (2026.12.15): it is a phone prefetching a shared link, and
the guard now treats it as a link preview. `config.load()` reads those names
from the guard (`scripts/config-dump.php`) and hands them to
`labels.configure_preview_bots`; without the dump the shipped five apply.
**Negatives** require positive evidence of a person: solved the
handshake, real median dwell, more than one session in the window, and no
scripted user agent. **Everything else is excluded from training entirely**,
and so is every verified crawler.

`challenge_unsolved` is deliberately not a label. It records that the guard
served a gate and got no answer — the guard's own decision handed back as
ground truth. A model trained on it learns to reproduce the rules that produced
it: it scores brilliantly offline and adds nothing in production, because
everything it flags was already flagged. It also inherits those rules' false
positives, so a real customer whose browser could not run the challenge teaches
the model to block people like them. It stays a reputation input, where its
circularity is visible and bounded by a fixed weight.

### Generating real labels

```
# analyzer/ground-truth.txt - one identity,label per line
# comments and blank lines are ignored
a1b2c3d4e5f6a1b2c3d4e5f6,1
203.0.113.44,1
9f8e7d6c5b4a9f8e7d6c5b4a,0
```

The panel writes this file too: *Label as bot* / *Label as human* in the request details of Live and Logs and on the Identity page (administrators; audit-logged; see docs/09-ADMIN-PANEL.md). Hand edits and panel labels live in the same file.

Point a headless browser or HTTP client **that you control** at a staging copy
of the site, let it browse, then list those device ids or addresses as
positives. Browse the same staging copy yourself and list your device id as a
negative. That is how genuine labels enter the system; the file is optional and
git-ignored.

## Report

```bash
python3 analyzer/report.py
python3 analyzer/report.py --days 14 --html /tmp/guard-report.html
scripts/analyzer-cron.sh report | mail -s "Bot Guard weekly" you@example.com
```

Eight sections: traffic, decisions split enforced versus shadow, the challenge
funnel judged against the target rate in words, `sc` and `esc` histograms,
verdict coverage, the non-holdout-versus-holdout comparison, top offenders, and
day-over-day anomalies.

`--html` writes **one self-contained static file**: inline CSS, no JavaScript,
no external assets, no fonts, no charting library. Bars are table rows with
proportional-width divs. It is a report to open or email, not a dashboard, and
it has no live data connection of any kind.

## Supervised classifier

```bash
python3 analyzer/run_nightly.py --train-clf --candidate
scripts/analyzer-cron.sh train-clf
```

### How it is evaluated (2026.11.44)

The earlier evaluation reported precision 0.996 / recall 1.000 on 5,352 bot
sessions from 8 addresses against 18 human sessions, and random features gave
the same numbers: the split put sessions of one identity on both sides, the
threshold was chosen and scored on the same test set, nothing weighted the
classes, and every count was in sessions. Now:

- **Split by campaign** (2026.12.31; by identity before), stratified by class:
  identities that share a User-Agent on one network, or matched the same rule
  that names one exact User-Agent, are one campaign (2026.12.36: an IP list, a
  manual label or a broader rule ties nobody together), and a campaign is in one part only: train /
  validation / test (`clf_test_size` each, 0.25). One campaign holds at most
  `clf_max_campaign_share` (0.25) of its class. A class with fewer than 3
  campaigns cannot be held out and nothing is trained. The time-forward check
  is cut by when a campaign was first seen.
- **Threshold on validation, numbers on test.** The operating threshold is the
  lowest that reaches `clf_target_precision` on the validation identities, and
  never below 0.5: with few bot identities in validation the lowest precise cut
  can be close to 0, and on everything validation did not hold such a cut flags
  people. Every reported number comes from the test identities at that final
  threshold, and so do the trial run, the 7-day simulation and the gates (the
  behaviour-only and the time-forward model choose theirs the same way).
- **Per identity.** A device's verdict is its highest session level (that is what
  nightly writes), so the metrics are counted per identity, the same way. The
  session-level confusion matrix is stored too.
- **Class weights**: both classes weigh the same, and within a class every
  identity weighs the same (one scraper with 5,000 sessions is one example).
- **Human false-positive rate** = human test identities flagged / human test
  identities, with its one-sided 95 % Clopper-Pearson upper bound. "0 of 2" is
  "at most 78 %": the rate is called meaningless until the bound is 5 % or less
  (about 60 human identities with no false positive).
- **Behaviour only**: a second model on the same split without the request
  header features (`hdr_*`), reported next to the full one. If the full model is much better only because of these, it
  mostly recognises how clients announce themselves.
- **Time-forward**, when the labelled campaigns span two days or more: trained
  on the campaigns first seen in the first three quarters of the span, tested on
  the later ones.

### Gates: eligible or not

A candidate is written whatever the data (so you can see where it stands), but it
is **eligible** only when every gate holds. In one sentence: a candidate is
eligible only if it catches bots the current protection misses without making
any labelled human stricter.

| gate (name in the metrics and the export) | default | setting |
|---|---|---|
| distinct human identities (`human_ids`) | >= 300 | `clf_min_human_ids` |
| distinct bot identities (`bot_ids`) | >= 50 | `clf_min_bot_ids` |
| largest share of the bot sessions held by one identity (`max_identity_share`) | <= 0.10 | `clf_max_identity_share` |
| bot label sources: honeypot, refuted claim, your blocks, ground truth (`label_sources`) | >= 2 | fixed |
| precision on the test identities (`test_precision`) | >= `clf_target_precision` (0.98) | |
| precision on the later identities, time-forward (`time_forward_precision`), measured only when the later identities hold at least 20 bot and 200 human identities | >= `clf_target_precision` (0.98) | `clf_tf_min_bot_ids` (20), `clf_tf_min_human_ids` (200) |
| recall on the later identities, time-forward (`time_forward_recall`) | >= 0.30 | `clf_tf_min_recall` |
| recall on the test identities (`test_recall`) | >= 0.30 | `clf_test_min_recall` |
| what-if test of the last 7 days: human-labelled identities made stricter (`replay_human_ids_stricter`) | <= 0 | `clf_replay_max_human_ids` |
| what-if test of the last 7 days: catches what the current protection misses (`replay_adds_value`): bot-labelled decisions newly made stricter, **or** flagged identities nothing stops now | >= 1 of either | `clf_replay_min_added` |

The last five came in 2026.12.19, after a candidate with test precision 1.000 but
recall 0.102 (5 of 49 bot identities), time-forward precision 0.333 (4 of 888
human identities flagged) and a what-if test with no bot-labelled decision made
stricter but 82 human-labelled ones (2 identities) was shown as eligible.

Each gate has a result: **ok**, **fails**, or **not enough data**. Not enough data
is not eligible either. It is the result when:

- the time-forward check did not run (the labelled identities span less than two
  days), or its later identities have fewer than `clf_tf_min_bot_ids` bot or
  `clf_tf_min_human_ids` human identities: the time-forward precision gate says
  how many there were (the recall gate is still measured on what there is);
- the test identities hold no bot identity (`test_recall`);
- there is no what-if test (`run_nightly.py` runs it right after training, in the
  nightly run and in `--train-clf --candidate`, the panel's *Train the bot
  model*; a candidate stays without one when that run stopped first), it failed,
  or it was computed before 2026.12.19 and does not count what the new gates
  need: train the candidate again.

"Flagged identities nothing stops now" (`ids_flagged_unstopped` in `replay7`):
identities of the last 7 days at or above the candidate's threshold (the unrounded probability), not labelled
human, of which at least one decision was let through by the current protection:
logged as allowed, no rule, IP list, rate limit, operator challenge or the score
made it stricter, and not a holdout. They are what the candidate would add even
where no bot label exists yet.

The eligibility stored with the candidate is computed again right after its
what-if test. The gates are also evaluated against the current settings each time
the analyzer describes the model (the panel's snapshot, `ctl.py promote-model`,
the worker's promotion), so changing a gate setting changes the verdict on the
next snapshot without retraining.

Not eligible: `ctl.py promote-model clf` and the panel refuse it, and the panel
refuses to switch `signals.clf` on. Every classifier trained before 2026.11.44 is
not eligible (it has no grouped evaluation). With `signals.clf` on and a live
classifier that is not eligible, nightly writes no clf verdicts and warns.

### Promotion is manual and shown a Replay first

The classifier is always trained to the candidate path, also on a fresh install
(there is no automatic first promotion). Right after training, nightly scores the
last 7 days of identities with the candidate and replays every decision with
`signals.clf` on (`replay7` in the candidate's metrics: decisions and identities
that become stricter, of human- and bot-labelled identities). `ctl.py
promote-model clf` prints it and asks you to type `promote` (or pass `--yes`);
the panel shows it on a confirmation step, and the worker refuses a promotion
that was confirmed on another candidate's Replay.

### Scope, features and the trial run (2026.12.31)

`HistGradientBoostingClassifier` over its **own features** (`CLF_FEATURES` in
`features.py`), no longer over the Isolation Forest's `FEATURE_ORDER`: several of
those follow from what the guard did (score, served or not), and a model given
them learns "this session was blocked". The new ones describe the client's own
requests (timing, pages, headers) and, for served sessions only, background
calls and response outcomes (`resp_*`, no value otherwise; the fit hides values
until both classes have them equally often). A feature without data or with one
value is left out, and the bundle's `feature_order` is what it used. A bundle
trained before still loads and scores; it is not eligible.

Only sessions with at least `clf_min_requests` (5) requests of the client's own
are trained on and scored. One or two requests show no behaviour.

The label source `owner_rule` (`ownerlabels.py`) is your enforced block rules,
manual blocklists and CAPTCHA rules hardly anybody solves; see docs/08,
"Classifier labels".

After each nightly run `shadow.py` writes what the candidate would flag to
`.clf-shadow.json` and each training's main numbers to `.clf-history.json`, next
to the models, for the panel's Models page only. `clf_report.py` prints labels,
scope and the "does it read the block" check without changing anything.

The operating threshold is the **lowest one that reaches
`clf_target_precision`** (default 0.98) on the validation identities, never below
0.5 — not the most accurate. The classes are heavily imbalanced, so accuracy is meaningless, and
the two errors do not cost the same: a false negative is one scraped page, a
false positive is a paying customer who cannot reach the site. Every training
run prints precision, recall, F1, PR-AUC and the confusion matrix, and says so
every gate line by line, and says in words whether the model is eligible:

```
  gate human_ids            FAIL   9 (needs >= 300)
  ...
  NOT ELIGIBLE: it cannot be promoted and signals.clf cannot be switched on.
```

Training returns without writing when positives are below `clf_min_positive`
(default 50) or when either class is missing. Both are ordinary early in a
deployment, not errors — a model fitted on eleven bots is a random number
generator with a confusion matrix.

Holdout identities are excluded from training and from every per-device verdict:
they have no stable device id, so their data is sound in aggregate only.

## New settings

| key | meaning |
|-----|---------|
| `clf_path` | Where the classifier bundle is persisted. Git-ignored. |
| `clf_min_positive` | Refuse to train below this many bot-labelled sessions. |
| `clf_min_requests`, `clf_max_campaign_share` | 2026.12.31. Sessions below this many requests are out of scope (5); the largest share of a class one campaign may hold (0.25). |
| `clf_test_size` | Held-out fraction for the metrics. |
| `clf_target_precision` | Precision the operating threshold must reach (on validation; the test precision is a gate). |
| `clf_min_human_ids`, `clf_min_bot_ids`, `clf_max_identity_share` | The identity gates (300, 50, 0.10). Below them a candidate is not eligible. |
| `clf_tf_min_bot_ids`, `clf_tf_min_human_ids` | 2026.12.19. The time-forward precision gate is measured only on at least this many bot (20) and human (200) identities first seen after the cut; with fewer it is "not enough data" and the candidate is not eligible. |
| `clf_tf_min_recall`, `clf_test_min_recall` | 2026.12.19. Lowest recall on the later (time-forward) identities and on the test identities (0.30 each). |
| `clf_replay_max_human_ids` | 2026.12.19. Most human-labelled identities the 7-day what-if test may make stricter (0). |
| `clf_replay_min_added` | 2026.12.19. The candidate must add at least this many (1) bot-labelled decisions newly made stricter or flagged identities nothing stops now, in the 7-day what-if test. |
| `purchase_routes` | Routes that prove a placed order (human label source `purchased`; default `checkout/success`, `newcheckout/success`, `payment/*/callback`). A success route counts only after an earlier checkout step (`checkout/...`, `newcheckout/...`, `payment/...`); a gateway return under `payment/` counts alone. Panel only since 2026.12.12 (Settings -> Analyzer): this file's value is ignored with a warning. See docs/08, "Classifier labels". |
| `ground_truth_path` | Optional operator label file. |
| `php_bin`, `guard_config_path` | How the bridge reaches the guard's config. |
| `report_days`, `report_top_n` | Report window and table caps. |
| `challenge_success_target` | Below this rate the report warns in words. |

---

# Phase 4 additions

## Outcome join

The guard now writes two line kinds into the same daily file: the wide decision
line, and a tiny outcome line appended at shutdown, correlated by `rid`.
`analyzer/outcomes.py` splits them, indexes by `rid` and attaches the match as
`_out`.

**The join is per file, not per window.** Both lines for a request come from the
same process moments apart, so they land in the same daily file except for
requests straddling midnight. Joining file by file keeps memory flat on a busy
site — a whole week's rid index would be the analyzer's largest allocation — and
loses only those few, which then simply carry no outcome. `logs.py` does this
before yielding, so every consumer above it sees decision rows with `_out`
already populated and never has to know outcome lines exist.

Duplicate rids are counted rather than silently overwritten. A 12-hex id
collides at a negligible rate, so a collision almost always means a file was
concatenated twice or a deployment is broken.

## Five new features

Appended to `FEATURE_ORDER`, never inserted — the order is the contract between
training and scoring:

| feature | meaning |
|---------|---------|
| `notfound_ratio` | share of outcome-known rows with `st == 404` |
| `err_ratio` | share with `st` in 400..499 excluding 404 |
| `srv_err_ratio` | share with `st >= 500` |
| `bytes_mean` | mean of known `by` values, 0.0 when none are known |
| `outcome_cov` | share of the session's rows that have an outcome at all |

The four ratios are computed over **outcome-known rows only**. Computing them
over all rows would make a session with poor coverage look artificially clean,
because the unknown rows would count as "not a 404". `outcome_cov` is what tells
the model how much the other four are worth, which is why it belongs in the
vector rather than being treated as metadata.

Every one is `0.0` for a session recorded before capture was enabled, so old
sessions stay usable and score exactly as they did before.

`outcome_features` also returns `bytes_n`, the count of rows whose byte size was
known — the rows `bytes_mean` is averaged over. It is **not** in `FEATURE_ORDER`
and never enters a model vector; `peak_bytes` uses it so the content moved in a
session is `bytes_mean * bytes_n` (the exact total) rather than `bytes_mean *
n_req`, which over-estimated transfer — up to ~2× at the coverage gate — when
only some rows carried a size.

## Three new reputation rules

| constant | default | fires when |
|----------|---------|-----------|
| `W_NOTFOUND` | +20 | median `notfound_ratio` > `NOTFOUND_RATIO` (0.3), median `n_req` >= `MIN_REQ_OUTCOME` (10) |
| `W_BULK` | +15 | one session moved more than `BULK_BYTES` (50 MB) with a wide path spread |
| `W_SRV_ERR` | +10 | median `srv_err_ratio` > `SRV_ERR_RATIO` (0.1) |

These are the hardest signals in the formula to fake. Timing can be randomised
and every header forged, but a scraper working from a stale URL list cannot
avoid requesting pages that are not there, and nothing lets it extract content
without transferring the bytes.

All three are gated on `outcome_cov >= MIN_COVERAGE` (0.5), so they are inert
until capture has produced data — enabling Phase 4 cannot move a single existing
reputation on its own.

**`NOTFOUND_RATIO` is the first constant to tune.** A site with genuinely broken
internal links produces human 404s and needs a higher threshold; check the
report's status distribution before assuming a 404 rate is adversarial.

## THE MIGRATION RUNBOOK — do these in order

Extending `FEATURE_ORDER` makes both existing bundles stale, and `load()`
correctly refuses one. Out of order, that opens a window where `gv:ml` and
`gv:clf` stop being written, the keys expire within a day, and — if
`signals.ml` or `signals.clf` are on — **the effective score silently drops for
everyone**. A system quietly becoming more permissive is the failure nobody
notices. So:

1. **Deploy Phase 4 with `capture_outcomes` still false.** Confirm nothing
   changed: same responses, same log schema apart from `v` and `rid`.
2. **Turn `capture_outcomes` on.** Confirm outcome lines appear and that the
   site is byte-identical.
3. **Decide about the signals now.** If `signals.ml` or `signals.clf` are on,
   either turn them off for the migration window, or accept that scores lose
   those contributions once the feature set changes. Write down which you chose.
4. **Let outcomes accumulate for at least two weeks.** The new features are
   worthless on a few days of data.
5. `python3 analyzer/run_nightly.py --train --train-clf --candidate`
   — writes to the candidate paths and leaves the live models untouched.
6. **Evaluate before promoting**: `python3 analyzer/report.py --model candidate`
   and `python3 analyzer/replay.py --mode full --model candidate`. For the
   classifier, read its gates and its 7-day Replay (`run_nightly.py` prints both).
7. `python3 analyzer/ctl.py promote-model ml`, then `clf` (it prints the Replay
   and asks). Promotion refuses a missing candidate, a feature-order mismatch, and
   a classifier that is not eligible or has no Replay.
8. **Re-enable whatever you turned off in step 3, one signal at a time**, as in
   Phase 3.

While a live model is stale, every nightly run prints a loud warning naming the
exact commands to fix it, and the report's verdict-coverage section says a stale
model is the likely cause when reputations are being written but model verdicts
are not.

## New settings

| key | meaning |
|-----|---------|
| `model_candidate_path` | Where `--candidate` writes the anomaly model. Defaults to `model_path` + `.candidate`, so relocating the model takes its candidate with it. Git-ignored. |
| `clf_candidate_path` | Where `--candidate` writes the classifier. Defaults to `clf_path` + `.candidate`. Git-ignored. |


## Bot verification (three-state) and Redis settings

* `verify_ip()` returns `ok`, `bad` or `unknown`. Only a definitive refutation is `bad`;
  transient DNS errors, a dead resolver (detected with the `dns_canary` lookup) and a bot
  without a `bot_suffixes` entry are `unknown`: `run_verify` writes and deletes nothing and
  retries next run. The run summary (`unknown N`) reaches the snapshot, report and panel.
* TTLs: `botv_ttl` (86400) for `ok`, `botbad_ttl` (3600) for `bad`. `--recheck` re-resolves
  addresses that already have a verdict.
* Redis settings resolve as: defaults < the guard's `redis` block (read via
  `scripts/config-dump.php --redis-credentials` over a pipe, never logged) < an explicit
  `redis` override in the analyzer config. All keys go through `redis_io.key()/gp_key()`,
  honouring `redis.prefix`; AUTH, ACL user, db and unix socket are supported. The client
  speaks RESP2 so Redis 5 works with redis-py 5+.

## `php_bin` and the bridge (read this before cron)

The analyzer learns the guard's Redis host, credentials, db and **key prefix** by running
`php scripts/config-dump.php --redis-credentials`. Cron has a minimal `PATH`, so set
`"php_bin": "/usr/bin/php"` (full path) in the analyzer config, and `guard_config_path` if the guard
config is not the default.

If the bridge fails the analyzer says so on stderr **on every run**
(`WARN: could not read the guard's Redis settings via PHP ...`), the settings are marked
unconfirmed, and every command that writes (`ctl.py allow|deny|clear`, `run_verify`, `run_nightly`
without `--dry-run`, `worker`) refuses with `ERROR: the Redis settings are not confirmed`
instead of writing into the wrong namespace. Read-only commands still run. To work without PHP,
state the namespace yourself: an explicit `redis` block with a `prefix` key (even `""`) in the
analyzer config counts as confirmed.


## Security notes (the audit of 2026.11.37)

* A `.py` file named by `GV_ANALYZER_CONFIG` / `--config` is **executed** (`config.py` runs it). That is by design (an operator's own file) and stays; keep that file, and the directory it is in, writable by the analyzer's user only. Use a `.json` file when you do not need code.
* `analyzer/requirements.txt` has exact `==` pins. The in-panel updater never installs packages by itself; an administrator confirms on the Update result page (or you run pip yourself).
* A model file (`model.joblib`, `clf.joblib`, candidates) is a pickle. It is loaded only when it is a regular file, owned by the user running the analyzer, and not writable by group or others; otherwise `inspect` reports `refused to load: ...` and the job continues without that model.
