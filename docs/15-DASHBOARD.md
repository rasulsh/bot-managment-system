# 15. The Overview page (the dashboard)

The dashboard (`?r=dashboard`) is one 12-column grid (the spans of 15.2: 2, 3, 4, 5, 6, 7, 12). Every card has a fixed span at each of three breakpoints, cards in a row have equal height,
the gap is one value (`1rem`) everywhere. All charts are server-rendered inline SVG (no library, no JavaScript needed to read them).
Every number names its period and its comparison; every tile and top-list row links to **Requests** (or **Live traffic**) with the matching filter.

The page reads **only** `analyzer/snapshot.json` plus the cheap live checks that already decide alerts (kill switch, Redis, permissions,
storage, job status files). Every new report (hourly buckets, sparklines, rollout readiness, funnel, top lists with outcome mix) is computed
by the analyzer snapshot (`analyzer/snapshot.py`, key `dash`), never in the page request.

## 15.0 The page, top to bottom (2026.11.46)

The first screen answers "how much of my traffic is bots, and what is blocked" in plain words. Everything the dashboard showed before is
still there, in the collapsed **Details** section at the bottom (`#dash-details`).

1. **Header** (the shared page header, `gp_page_header`, since 2026.11.50; the Demo banner comes after it): the title, "Last 24 hours · refreshed N minutes ago · <panel time zone>", the **mode pill** (the protection status: `Protection is active`, `Protection is partially active`, `Monitor mode, nothing is blocked` or `Protection is paused`; log-only rules and allowlists do not count) and **Pause all protection** (the kill switch, with the same confirmation step as before; shown only to a role that may use it, i.e. the administrator).
2. **Summary sentence** (`#dash-summary`), built from the snapshot: "270,274 requests today. About 1 in 4 came from bots (66,173). 41,531 were blocked. 2 things need your attention." The last part links to *Needs your attention*. Since 2026.11.49 (UX-1) the card counts the open alerts by level above the sentence ("1 Critical", "3 Warning"; `data-dash="summary-levels"`) and takes the colour of the worst one: red while a Critical alert is open, amber while only warnings are open (`data-worst` = `critical` / `warning` / `none`). It is never green while an alert is open. Under 100 requests it gives plain counts; the share is said as "fewer than 1 in 100", "about 1 in N" (up to half), "about N in 10" or "almost all". The Demo role gets no attention part.
3. **Four cards** (`data-card`):
   * *All requests*: the 24 h count and the change against the previous 24 h.
   * *From bots*: bots allowed + bots blocked (below), the share of all requests, "would be blocked or challenged if every check were active" (`kpi.cur.would_act`), and the **unverified** requests with their share (2026.12.01), which are not bots.
   * *Blocked*: blocked + rate-limited + failed JS challenges and CAPTCHAs (`failed` of the funnel).
   * *JS challenge*: On / Off / N % (the challenge share); when Off, a link to the rollout guide in Settings.
4. **Humans and bots, per hour** (`#dash-main`), tabs *24 h* / *7 d*: stacked bars *humans*, *unverified*, *bots allowed* and *bots blocked* (one definition of a bot, below; from the buckets' `u`, `bp`, `bs`, an hour written before 2026.12.01 is read the old way: people `a`, let through `m`, stopped `b + r + c + p`); a dashed line for the **same hour last week** (24 h tab only: the 7 d tab would need 14 days); **change markers** from the audit log (a rule or IP list switched between monitor mode and Active, settings saved, an update applied, protection paused or resumed; one per kind per hour), listed under the chart too. Markers closer than about 60 px (in chart units) merge into one marker labelled "N changes"; hovering, focusing or tapping a marker's label shows each change (2026.11.47). Each hour is a link to Requests at that hour (`?r=logs&date=YYYYMMDD&t=HH:00`); hovering, focusing or tapping it shows the exact numbers. *Show the numbers* opens the same data as a table.
5. Two columns:
   * **Top bots today** (`#dash-bots`): bot families of the last 24 h (`dash.families`), with the network (name and kind, below) and the number of IP addresses, requests, a status pill (*Blocked* / *Would be blocked* / *Allowed*: whichever is the larger part; only requests with a bot signal count, 2026.12.01) and *Details*, Requests filtered by the family's User-Agent text (`?r=logs&ua=...`).
   * **Top networks** (`#dash-networks`): the top networks (AS numbers of `dash.top.asns`) with name, kind, requests and a bar of humans / unverified / bots blocked (red) / bots allowed (orange), the colours and legend of the per-hour chart, with the line "N humans · N unverified · N bots blocked · N bots allowed" under it (2026.12.02; `gp_dash_net_split`). Bots and unverified come from `dash.top.asns` entries 7 and 8 (2026.12.01), bots stopped from entry 9 (2026.12.02; let through = bots - stopped). A 2026.12.01 entry takes the stopped requests less the unverified ones as bots stopped; before 2026.12.01, everything that was not allowed counted as bots. A request a blocklist stopped is written before the GeoIP lookup and carries no `asn`; since 2026.11.47 the snapshot looks its address up in `geo/asn.bin` (and `geo/country.bin` for the countries list), so stopped traffic counts in its network. The log line is unchanged.
6. **Needs your attention** (`#dash-attention`): while any alert is open it comes directly under the summary (before the chart and the cron card), Critical alerts first (2026.11.49); with none open it stays here. The open alerts in plain words, each with its own buttons. A failing feed: *Try again* / *Remove this list* (the IP lists page actions, administrator only); the bot classifier below its gates: *Label customers* (Your labels). The first critical alert is always shown, the rest open by themselves from 768 px.
7. **Details** (collapsed): the status strip, the six KPI tiles, the requests-per-hour chart by outcome, *Ready to activate?* (since 2026.12.23 judged on evidence from the search index, see [redesign/IMPLEMENTATION.md](redesign/IMPLEMENTATION.md#ready-to-switch-on-20261223)), the JS challenge funnel, the top lists, the system cards and *More*, exactly as before.

**Why no chart library:** the chart was already drawn as inline SVG by `panel/dash.php`; the new chart is the same code with a third series, a
dashed polyline and markers. The only script is the tooltip (about 2 KB, plain JavaScript, printed inline by the two dashboard views: the
panel serves no `.js` file, `panel/.htaccess` lets only CSS and fonts out of `assets/`). Without it every hour still has its link, its
`<title>` and the numbers table.

**Bot families** (`analyzer/snapshot.py` `bot_family`): a verified crawler (`known_bots` match confirmed by reverse DNS, `botv` `ok`) by its crawler name, "Googlebot" or "bingbot" (2026.12.02, `verified_crawler`: taken from the row's `bot` field, because the guard logged the User-Agent cut to 120 characters before 2026.12.03 and a Googlebot Smartphone User-Agent lost the name there (since 2026.12.03 the log keeps 512 characters; `bot` stays the primary source of the name); its log filter text is the name when the logged User-Agent still holds it, else empty), a link-preview pass (`act` `allow_preview`) by its
preview name, "facebookexternalhit" or "TelegramBot" (2026.12.15, `preview_service`: from the row's `bot` field, the `preview_bots` name the
guard matched; so facebookexternalhit verified from AS32934 and facebookexternalhit prefetched from a visitor's phone are one family, and the
on-device User-Agent "... facebookexternalhit/1.1 Facebot Twitterbot/1.0" is not grouped as "Facebot"), else the value of the rule that matched the request (a plain-text User-Agent value of an
include rule), else any rule value the User-Agent contains, else a known tool (`python-requests`, `curl`, `HeadlessChrome` ...), else a word
ending in bot / spider / crawler / agent / scanner ..., else the first product name of a non-browser User-Agent, else the browser, its major
version and the system ("Chrome 120 on Windows"). A request counts when it carries a bot signal (below).

**What a bot is (2026.12.01, `analyzer/wouldact.py` `traffic_kind`, `panel/monitor.php` `gp_traffic_kind`, tested on the same table):** one
definition for the summary sentence, the *From bots* card, the chart, *Top bots today* and *Top networks*.

| Kind | A request ... |
|---|---|
| **Bot** | carries a signal: an access rule (Active or monitor mode) whose action applies to it (block always; JS challenge without a valid token; CAPTCHA without a CAPTCHA-level token; a log-only rule never), an IP blocklist (`IPL_BLOCK` / `SH_IPL_BLOCK`), a 403 (the score block, also for the control group; a block rule or list; an operator deny), the rate limit (`429`, `mint_limited`), a failed check (`pow_bad`, `nonce_bad`, `nonce_replay`, a wrong / failed / invalid / expired CAPTCHA answer, a fake bot claim `BOT_FAKE`), the headless escalation (`CAPT_ESC`, `SH_CAPT_ESC`), a CAPTCHA served (`cap = show / esc`), the honeypot, a verified crawler (`allow_bot`, `botv = ok`), or a link-preview pass (`allow_preview`, 2026.12.15: counted as let through, under its preview name) |
| **Unverified** | carries none of these, and its only "reason" is the guard's own JS challenge (`act = challenge`): it holds no valid token, whether the page was served, is in monitor mode, or the visitor is outside the challenge share (`SH_CANARY`). A neutral number: most are real visitors who have not solved a check yet |
| **Person** | everything else |

Until 2026.12.01 a request outside the browser-check share counted as "would be stopped" (`would_act`, class `m`) only because it had no
token, and a served check page as "stopped" (`c`): on 10 % share that made real mobile visitors (Chrome 158 on Android, MCI) the biggest
"bot". `SH_CANARY` alone is now "only the check page" (`no_token`), as the *Would be blocked or challenged* tooltip says; with `SH_CAPT_ESC` on
the same row it still counts.

**Network names and kinds:** the name is the short name of `geo/asn-kinds.txt`, else the organisation from the GeoIP ASN database
(`geo/asn-names.json`, written by the GeoIP compile), else `AS12345`. `geo/asn-kinds.txt` is a text file you edit, one network per line,
`AS number,kind,short name`, kinds `mobile`, `home`, `datacentre`; `#` starts a comment. The panel writes it with the seed list the first
time it is missing (MCI, Irancell, Rightel, Shatel Mobile mobile; Iran Telecom, Shatel, Respina, Negintel, Zi-Tel, Fanap Telecom, Pishgaman, Pars
Online, Asiatech, Mobinnet, Sabanet home; Hetzner, OVH, DigitalOcean, Amazon, Microsoft, Google Cloud,
ArvanCloud data centre). `geo/` is kept by the updater, so your edits survive updates. A file from
before 2026.12.36 gets the providers added in that version once, at its end; none of its lines is changed. The kinds also decide what
[Autopilot](17-AUTOPILOT.md) does with a stubborn address: it blocks only in a data centre.

## 15.1 Grid and breakpoints

| Breakpoint | Width | Columns used |
|---|---|---|
| Desktop | 1280 px and wider (designed at 1440 to 1680) | 12 |
| Tablet | 768 to 1279 px | 12 (spans below), most cards full width |
| Mobile | under 768 px (designed at 390) | 12, every card spans all 12 or a half |

## 15.2 Layout spec: grid span per card

| # | Card | Desktop | Tablet | Mobile (390) |
|---|---|---|---|---|
| 0 | **Header**, **summary sentence**, **Humans and bots per hour**, **Needs your attention** (2026.11.46) | 12 | 12 | 12 |
| 0b | **Four cards** (2026.11.46) | 3 each (one row) | 6 each (2 per row, from 560 px) | 12 each |
| 0c | **Top bots today** / **Top networks** (2026.11.46) | 7 / 5 | 12 | 12 |
| 1 | **Status strip** (in Details): protection mode, open alerts (critical / warning), job health, last snapshot age, version | 12 (one row of 5 chips) | 12 (chips wrap, 3 per row) | 12 (2 per row) |
| 2 | **KPI tiles** (6): requests, allowed, challenged (+ solve rate), blocked, rate limited, would be blocked or challenged; each with value, delta and a 24 h sparkline | 2 each (6 x 2) | 4 each (3 x 2) | 6 each (2 x 3) |
| 3 | **Requests per hour** (24 h, toggle 7 d), stacked by outcome, distinct-IP line | 12 | 12 | 12 |
| 4a | **Rollout readiness** (rules and IP lists in monitor mode) | 7 | 12 | 12 |
| 4b | **Challenge and CAPTCHA funnel** | 5 | 12 | 12 |
| 5 | **Top lists** in tabs: IPs, devices, User-Agents, paths, countries, ASNs | 12 | 12 | 12 |
| 6 | **System** (compact): Jobs, Redis and guard, Storage, Models (with classifier label progress), GeoIP and feeds, Permissions | 4 each (3 per row) | 6 each | 12 each |
| 7 | **More** (collapsed): score histograms, status codes, reasons, coverage, holdout | 6 each | 12 | 12 |

The readiness table has six columns: *Rule or list* (with the type chip *Rule* / *IP list · block* / *IP list · allow* under the name), *Hits* (grouped: *24 h*, *7 d*), *IPs / devices* (`60 / 80`), *With valid token*, *Ready to activate?*. Under *Review first* a rule that matched confirmed customers lists them with links to their requests (2026.12.35). Headers never wrap; the table fits the card at 1280 px and wider with the type size of the rest of the page, and would scroll inside the card rather than be clipped. On a phone the bottom bar shows short labels (*Blocks* for *Temporary blocks & allows*) and the page keeps bottom padding equal to the bar.

Rules that apply to every card: a card is a `gp-dcard` (same padding, border, radius and title row); the title row says the period
("Last 24 hours") and the comparison where there is one ("vs previous 24 hours"); a card in a row has the height of the tallest card in
that row (grid `align-items: stretch`, card body is a flex column); no card sets its own width.

## 15.3 Charts

- Inline SVG, `viewBox` scaled to the card, text in the page font via CSS classes (`gp-chart-label`, `gp-chart-axis`).
- **Main chart:** requests per hour, stacked columns (outcome), plus a line for distinct IPs on the same axis; the Y axis has 3 tick labels and
  the unit ("requests / hour"), the X axis has the hour (24 h) or the day (7 d); a legend only because there is more than one series.
- **Sparklines:** one polyline, no axes, in the tile's outcome colour, `aria-label` with the first and last value.
- **Colours** (the outcome colours Live traffic and Requests use, colour-blind-safe pairing, always with a text label, never colour alone):
  allowed = `--gp-chart-ok` (teal green), challenged = `--gp-chart-warn` (amber), CAPTCHA = `--gp-chart-info` (blue), blocked = `--gp-chart-bad`
  (red-rose), rate limited = `--gp-chart-accent` (violet), monitor-only (would act: a rule, list, limit or score; NOT the check page) = `--gp-chart-neutral` (slate, hatched in the stacked chart).
  All six tokens have a light and a dark value in `panel.src.css`.

## 15.4 New snapshot data (`dash`, written by `analyzer/snapshot.py`)

| Key | Content |
|---|---|
| `dash.hours` | 24 hourly buckets (UTC hour start), oldest first: `t`, `n` requests, `a` allowed, `c` challenged, `p` CAPTCHA, `b` blocked, `r` rate limited, `m` monitor-only, `ips` distinct addresses; since 2026.12.01 also `u` unverified, `bs` bots stopped, `bp` bots let through (people = `n - u - bs - bp`; absent in an hour folded before) |
| `dash.days7` | 168 hourly buckets in the same shape for the 7 d view |
| `dash.lastweek` (2026.11.46) | 24 request totals: the same 24 hours one week earlier (the dashed line); the snapshot reads 8 days for it. Empty in a snapshot written before |
| `dash.families` (2026.11.46) | up to 12 bot families of the last 24 h: `[name, requests, allowed, stopped, would be stopped, addresses, top AS number, log filter text]`. Absent in an older snapshot (the card says bots are grouped from the next report on) |
| `dash.readiness` | per rule id and per IP list id that is enabled in monitor mode: `h24`, `d7`, `ips`, `devs` (7 d), `tok` (share of hits that carried a valid token, 7 d) |
| `dash.funnel` | per level (`js`, `captcha`): `served`, `solved`, `passed`, `failed`, `median_s` |
| `dash.top` | per kind (`ips`, `devices`, `uas`, `paths`, `countries`, `asns`): rows `[key, n, allowed, challenged, blocked, limited, monitor, bots, unverified, bots stopped]` (bots and unverified since 2026.12.01, bots stopped since 2026.12.02) |
| `kpi.cur.would_act` / `kpi.prev.would_act` | requests that something switched off WOULD have acted on (`analyzer/wouldact.py`): a monitored blocklist, a monitored rule whose action would apply (block always; challenge with no valid token; CAPTCHA unless a CAPTCHA-level token; a log-only rule never), the rate limit not enforced (shadow 429), a shadow proof-of-work / nonce rejection, the score block not enforced (shadow 403, never for the holdout) |
| `kpi.cur.no_token` | the built-in check page of an install in monitor mode: a shadow challenge with nothing else on the row (nobody is ever served the page, so nobody holds a token, so every gated request would meet it once). It was counted in `would_act` until 2026.11.42, which is how 214 026 of 237 633 requests on one production site (90 %, 0 rules, scores 0) read as "would act" |
| `monitor` | `hidden` requests of the last 24 h that the monitoring exclusions left out of every number above, `by` category (`panel`, `exempt`, `allow`, `server`, `crawler`), `select` the categories in force. Since 2026.12.05 `allow` also counts the shop operators' requests (reason `STAFF`, the staff bypass): the snapshot leaves them out even with every exclusion off (then `select` names `allow`), so an operator is never people, a bot or unverified; the box calls the category "allowlists and staff". The rollout readiness table counts every request |
| `kpi.cur.tok_real` / `tok_observe` / `tok_none` / `observe_issued` (2026.11.43) | requests that carried a real token (`tok=v`), an observe token (`tok=o`), none (no token or one that does not verify), and responses that set an observe token (`ot=1`); the Requests tile shows the three shares when observe tokens are on or any row has one |
| `identify` | the busiest visible address: `n` requests, `first` / `last` seen, `cc`, `asn`, `uas` (top 3), `paths` (top 5); no organisation name (the GeoIP files hold numbers) |

Older snapshots (no `dash`) still render: the cards show an empty state that says the snapshot job has not produced the new data yet.

## 15.4b Funnel stages

Each stage counts distinct visitors (the device id, else the address, because a visitor with no token has no device yet) and is a subset of the stage before, so a number can only go down from left to right:

| Stage | Definition from the log fields |
|---|---|
| Served | `act = challenge` and not monitor-only (check page), or `cap = show` (image CAPTCHA) |
| Solved | a served visitor with a later (or same-time) accepted answer: `act = token_issued` (or a monitor-only issue), or `cap = ok` |
| Passed | a solved visitor with a later allowed request carrying a valid token (`tok = v`) |
| Failed | a served visitor with a refused attempt (`nonce_bad` and the other rejections; `cap` = wrong, fail, inv, exp); not a stage of the chain, always at most Served |

Percentages are of Served, **in visitors** (2026.12.01: the card says so, and the JS challenge tile in Details shows this same solve rate, Solved ÷ Served of the check page, instead of tokens per check-page request, which counted every reload and read 10 % next to the funnel's 61 %). With a challenge share below 100 % (`challenge.pct`) only that share is served the check page, so the funnel describes the served share; the rest are unverified (`SH_CANARY`), not bots. `analyzer/selftest.py` checks `passed <= solved <= served` and `failed <= served` on 300 random logs.

## 15.4c Kill switch and alerts

The button is *Pause all protection* in the page header (2026.11.46; it was a chip of the status strip). Pausing needs a confirmation step on the page itself (no browser dialog): *Pause all protection? Every request is allowed without checks until you resume protection.* [Pause] [Cancel]; the server refuses a stop POST that lacks `confirm=1` by redirecting to the confirmation. Starting needs no confirmation. The alert card always shows the first critical alert; the rest is a list that opens by itself from 768 px upward and stays collapsed on a phone behind *5 critical · 5 warning - show all (N more)*.

## 15.5 Empty and stale states

| Situation | What the page says |
|---|---|
| No snapshot file | "No snapshot yet" with the cron line / **Jobs** link to run the snapshot job |
| Snapshot older than 1 hour | a **Stale** badge in the status strip and in every card title |
| No monitor-mode rule or list | Rollout card: "Nothing is in monitor mode" with links to **Rules** and **IP lists** |
| No countries / ASNs in the logs | "No geo data yet: compile the GeoIP database" with a link to **GeoIP** |
| No CAPTCHA served | Funnel shows the JS level only, with "no CAPTCHA was served in this period" |
| Allowlist in monitor mode | Rollout card shows hits and addresses and the badge "No activation hint" (no valid-token share: it only measures false positives of block / challenge) |
| More rules than hits | Rows with no hit in 7 d collapse into one line "N rules or lists with no hits in 7 d - show" |
| Hour in progress | The last bucket is drawn lighter, labelled "now", with no point on the distinct-addresses line |
| Response status / Holdout gap empty | The card says whether capture / holdout is off (and where to turn it on) or just has no data yet |
| Job without a crontab entry | "not scheduled" in the System card (not "never ran") |
| Demo role | header with the mode pill (no Pause button), summary without the attention part, the four cards and the people-and-bots chart without links or change markers, then the aggregate tiles: no identities, no top lists, no bot families, no networks, no readiness rows, no System card |
| Snapshot older than 2026.11.46 | Top bots: "Bots are grouped from the next report on"; no dashed line until the snapshot has 8 days of logs |
