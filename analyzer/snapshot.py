#!/usr/bin/env python3
"""Write the dashboard snapshot.

The panel's dashboard reads only analyzer/snapshot.json, so its cost is one
small JSON read rather than a log scan - a busy site's dashboard opens as fast
as a quiet one's. This runs from cron after the nightly job and every fifteen
minutes.

generated_at is included on purpose: the panel shows the snapshot's age, and a
stale snapshot is itself a useful alert that the analyzer has stopped.

READ-ONLY with respect to the guard: this reads logs and Redis and writes its own
files (snapshot.json and the derived log store of analyzer/ingest.py, which lets it
read only the bytes appended since its last run). It never touches a verdict.
"""

from __future__ import print_function

import argparse
import datetime
import json
import os
import re
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

if __name__ == '__main__':
    # No bytecode, and files a manual run creates are not group-writable: a __pycache__ made under cron's umask 002 was 0775.
    sys.dont_write_bytecode = True
    os.umask(0o022)

from analyzer import classifier as clf_mod
from analyzer import config as config_mod
from analyzer import fsmode
from analyzer import geo as geo_mod
from analyzer import ingest as ingest_mod
from analyzer import jobreport
from analyzer import lowprio as lowprio_mod
from analyzer import logs as logs_mod
from analyzer import model as model_mod
from analyzer import outcomes as outcomes_mod
from analyzer import redis_io
from analyzer import exclusions as exclusions_mod
from analyzer import wouldact as wouldact_mod

DECISION_ACTS = ('allow', 'challenge', '403', '429')
SCORE_BUCKETS = ((0, 0), (1, 14), (15, 29), (30, 44), (45, 59), (60, 79), (80, 10 ** 9))


def bucket_label(low, high):
    if low == high:
        return str(low)
    if high >= 10 ** 9:
        return '%d+' % low
    return '%d-%d' % (low, high)


def bucketize(values):
    out = {}
    for low, high in SCORE_BUCKETS:
        out[bucket_label(low, high)] = sum(1 for v in values if low <= v <= high)
    return out


RULE_PREFIXES = ('RULE:', 'SH_RULE:')


def rule_ids(row):
    """Access-rule ids a decision row carries (RULE:<id> or SH_RULE:<id>). Pure."""
    out = []
    for reason in (row.get('rs') or []):
        if not isinstance(reason, str):
            continue
        for prefix in RULE_PREFIXES:
            if reason.startswith(prefix) and 0 < len(reason) - len(prefix) <= 16:
                out.append(reason[len(prefix):])
    return out


LIST_PREFIXES = (('IPL_ALLOW:', 'allow'), ('SH_IPL_ALLOW:', 'allow'), ('IPL_BLOCK:', 'block'), ('SH_IPL_BLOCK:', 'block'))


def list_ids(row):
    """IP-list hits a decision row carries: 'allow:<id>' / 'block:<id>' (IPL_* and SH_IPL_* reasons). Pure."""
    out = []
    for reason in (row.get('rs') or []):
        if not isinstance(reason, str):
            continue
        for prefix, kind in LIST_PREFIXES:
            if reason.startswith(prefix) and 0 < len(reason) - len(prefix) <= 24:
                out.append('%s:%s' % (kind, reason[len(prefix):]))
    return out


def count_rule_hits(rows, since=0.0):
    """{id: [hits with ts >= since, last ts]} over decision rows. Pure.

    Access-rule ids are keyed as they are; IP-list hits are keyed 'ipl:<allow|block>:<id>'
    (collect_rule_hits splits them out into the snapshot's 'iplists').
    """
    out = {}
    for row in rows:
        ids = rule_ids(row) + ['ipl:' + x for x in list_ids(row)]
        if not ids:
            continue
        try:
            ts = float(row.get('ts') or 0)
        except (TypeError, ValueError):
            continue
        for rid in ids:
            slot = out.setdefault(rid, [0, 0.0])
            if ts >= since:
                slot[0] += 1
            slot[1] = max(slot[1], ts)
    return out


def fold_rule_hits(totals, counts, recent):
    """Add one day's per-id counts (and the part of them inside the last 24 h) to the running totals. Pure."""
    for rid, pair in counts.items():
        slot = totals.setdefault(rid, {'h24': 0, 'd7': 0, 'last': 0.0})
        slot['d7'] += int(pair[0])
        slot['last'] = max(slot['last'], float(pair[1]))
    for rid, pair in recent.items():
        totals.setdefault(rid, {'h24': 0, 'd7': 0, 'last': 0.0})['h24'] += int(pair[0])


def collect_rule_hits_store(store, now, days=7):
    """collect_rule_hits over the ingest store (analyzer/ingest.py): the same numbers, without reading a log file."""
    today = logs_mod.day_of(now)
    totals = {}
    for offset in range(int(days)):
        key = (today - datetime.timedelta(days=offset)).strftime('%Y%m%d')
        rows = list(store.hit_rows(key))
        fold_rule_hits(totals, count_rule_hits(rows), count_rule_hits(rows, since=now - 86400) if offset < 2 else {})
    for slot in totals.values():
        slot['last'] = round(slot['last'], 3)
    return totals


def collect_rule_hits(log_dir, now, cache_path=None, days=7):
    """Per-rule hit counts for the panel's Rules page: {id: {h24, d7, last}}.

    Hits come from the logs, never from Redis counters in the request path. The
    last two days are always re-read (the 24 h window reaches back into
    yesterday); older finished days are counted once and kept in a small cache
    file. This is the direct-read path (--full-read, or when the incremental store
    is unusable); the normal run takes the same numbers from the store
    (collect_rule_hits_store), which needs no cache file.
    """
    today = logs_mod.day_of(now)
    cache = {}
    if cache_path:
        try:
            with open(cache_path, 'r') as handle:
                loaded = json.load(handle)
            if isinstance(loaded, dict) and isinstance(loaded.get('days'), dict):
                cache = loaded['days']
        except Exception:
            cache = {}
    totals = {}
    fresh = {}
    for offset in range(int(days)):
        day = today - datetime.timedelta(days=offset)
        key = day.strftime('%Y%m%d')
        recent = {}
        if offset >= 2 and isinstance(cache.get(key), dict):
            counts = cache[key]
        else:
            rows = list(logs_mod.read_lines(log_dir, 1, today=day, join_outcomes=False))
            counts = count_rule_hits(rows)
            if offset < 2:
                recent = count_rule_hits(rows, since=now - 86400)
        if offset >= 2:
            fresh[key] = counts
        fold_rule_hits(totals, counts, recent)
    if cache_path:
        try:
            tmp = cache_path + '.tmp'
            with fsmode.open_text(tmp) as handle:
                json.dump({'days': fresh}, handle)
            os.replace(tmp, cache_path)
        except Exception:
            pass
    for slot in totals.values():
        slot['last'] = round(slot['last'], 3)
    return totals


def split_list_hits(totals):
    """(rule hits, list hits) out of collect_rule_hits' one table. List keys: 'allow:<id>' / 'block:<id>'. Pure."""
    rules, lists = {}, {}
    for key, slot in totals.items():
        if key.startswith('ipl:'):
            lists[key[4:]] = slot
        else:
            rules[key] = slot
    return rules, lists


ALLOW_ACTS = ('allow', 'allow_bot', 'allow_preview', 'allow_override', 'exempt')
SERVED_ACTS = ('403', '429', 'challenge')


def kpi_counts(rows):
    """The dashboard's headline numbers over one window of decision rows. Pure."""
    out = {'requests': 0, 'allowed': 0, 'blocked': 0, 'limited': 0, 'challenged': 0, 'token_issued': 0,
           'rule_hits': 0, 'honeypot': 0, 'degraded': 0, 'would_act': 0, 'no_token': 0,
           'captcha_shown': 0, 'captcha_solved': 0, 'captcha_failed': 0, 'captcha_expired': 0,
           # The token a request CAME with (challenge.observe_tokens): a real token (tok v), an observe token (tok o), none (m / b).
           # observe_issued: responses that set a new observe token (ot = 1).
           'tok_real': 0, 'tok_observe': 0, 'tok_none': 0, 'observe_issued': 0}
    solve_times = []
    for row in rows:
        act = str(row.get('act') or '')
        shadow = int(row.get('sh') or 0) == 1
        out['requests'] += 1
        if act in SERVED_ACTS and not shadow:
            out[{'403': 'blocked', '429': 'limited', 'challenge': 'challenged'}[act]] += 1
        elif act in ALLOW_ACTS or (act in SERVED_ACTS and shadow):
            out['allowed'] += 1
        # would_act: something that is switched off (a monitored rule or block list, the rate limit, the score block) would have acted on
        # this request (analyzer/wouldact.py). no_token: the built-in check page that monitor mode never serves, so nobody holds a token;
        # it was counted as "would act" until 2026.11.42 and is 90 % of the requests of an install in monitor mode.
        if wouldact_mod.would_act(row):
            out['would_act'] += 1
        elif shadow and act == 'challenge':
            out['no_token'] += 1
        if logs_mod.token_was_issued(row):
            out['token_issued'] += 1
        tok = str(row.get('tok') or '')
        if tok == 'v':
            out['tok_real'] += 1
        elif tok == 'o':
            out['tok_observe'] += 1
        else:
            out['tok_none'] += 1
        if int(row.get('ot') or 0) == 1:
            out['observe_issued'] += 1
        if rule_ids(row):
            out['rule_hits'] += 1
        if int(row.get('hp') or 0) == 1:
            out['honeypot'] += 1
        if int(row.get('rd') or 0) == 1:
            out['degraded'] += 1
        # The image CAPTCHA (log key cap): show = a page served, ok = solved (ct = seconds it took), wrong / fail / inv =
        # a failed attempt, exp = answered after the time limit.
        cap = str(row.get('cap') or '')
        if cap == 'show':
            out['captcha_shown'] += 1
        elif cap == 'ok':
            out['captcha_solved'] += 1
            try:
                solve_times.append(float(row.get('ct')))
            except (TypeError, ValueError):
                pass
        elif cap in ('wrong', 'fail', 'inv', 'auto'):
            out['captcha_failed'] += 1
        elif cap == 'exp':
            out['captcha_expired'] += 1
    solve_times.sort()
    if solve_times:
        mid = len(solve_times) // 2
        out['captcha_median_s'] = solve_times[mid] if len(solve_times) % 2 else (solve_times[mid - 1] + solve_times[mid]) / 2.0
    else:
        out['captcha_median_s'] = None
    # Solve rate: solved / shown. A rate of 100 % with very short times looks like a solving service.
    out['captcha_solve_rate'] = (100.0 * out['captcha_solved'] / out['captcha_shown']) if out['captcha_shown'] else None
    out['challenge_success'] = (100.0 * out['token_issued'] / out['challenged']) if out['challenged'] else None
    return out


def _top(counter, n=8):
    return [[key, count] for key, count in sorted(counter.items(), key=lambda kv: (-kv[1], kv[0]))[:n]]


def top_lists(rows):
    """Top lists over one window: rules, reasons, and who/what is being acted on. Pure."""
    rules, reasons, ips, devs, uas, paths, countries = {}, {}, {}, {}, {}, {}, {}

    def bump(table, key):
        if key and (key in table or len(table) < 5000):
            table[key] = table.get(key, 0) + 1
    for row in rows:
        for rid in rule_ids(row):
            bump(rules, rid)
        for reason in (row.get('rs') or []):
            if isinstance(reason, str) and not reason.startswith(RULE_PREFIXES):
                bump(reasons, reason)
        if str(row.get('cc') or ''):
            bump(countries, str(row['cc']))
        if str(row.get('act') or '') in SERVED_ACTS and int(row.get('sh') or 0) != 1:
            bump(ips, str(row.get('ip') or ''))
            bump(devs, str(row.get('dev') or ''))
            bump(uas, str(row.get('ua') or ''))
            bump(paths, str(row.get('p') or ''))
    return {'rules': _top(rules), 'reasons': _top(reasons), 'ips': _top(ips), 'devices': _top(devs),
            'uas': _top(uas), 'paths': _top(paths), 'countries': _top(countries)}


# ---------------------------------------------------------------------------- dashboard v2 data (key "dash")
# Everything the redesigned dashboard shows beyond the KPI tiles is computed HERE, never in the page request.

OUTCOMES = ('a', 'c', 'p', 'b', 'r', 'm')       # allowed, challenged, CAPTCHA, blocked, rate limited, monitor-only AND would act (analyzer/wouldact.py; the bare check page is 'a')
HOUR = 3600
# People, unverified and bots (2026.12.01, wouldact.traffic_kind) per hour, next to the outcome classes: bs = bots that were stopped (blocked,
# rate limited, sent to a browser check or a CAPTCHA), bp = bots let through (would be stopped, or allowed: a verified crawler), u = unverified
# (no signal, only the guard's own browser check). People = n - bs - bp - u. A bucket written before 2026.12.01 lacks these keys.
KINDS = ('u', 'bs', 'bp')
SET_CAP = 2000                                    # distinct-set size cap per rule / list (the count stops growing there)
TOP_KINDS = (('ips', 'ip'), ('devices', 'dev'), ('uas', 'ua'), ('paths', 'p'), ('countries', 'cc'), ('asns', 'asn'))


def outcome_class(row):
    """One of OUTCOMES for a decision row (the same classes as the panel's Live page). Pure.

    'm' = monitor-only AND would act (analyzer/wouldact.py). The built-in check page of an install in monitor mode (a shadow challenge
    with no rule behind it) is an allowed request."""
    act = str(row.get('act') or '')
    shadow = int(row.get('sh') or 0) == 1
    if shadow or act in ALLOW_ACTS:
        if wouldact_mod.would_act(row):
            return 'm'
        if shadow and act in SERVED_ACTS:
            return 'a'
    if act in ('403', '404_hp'):
        return 'b'
    if act in ('429', 'mint_limited'):
        return 'r'
    if act == 'challenge':
        return 'p' if str(row.get('cap') or '') in ('show', 'esc', 'fb', 'later') else 'c'
    if act in ('nonce_bad', 'nonce_replay', 'pow_bad'):
        return 'c'
    return 'a'


def _row_ts(row):
    try:
        return float(row.get('ts') or 0)
    except (TypeError, ValueError):
        return 0.0


def kind_key(row, cls=None):
    """'u' / 'bs' / 'bp' (KINDS) for one row, or '' for a person. Pure apart from the configured rule actions."""
    kind = wouldact_mod.traffic_kind(row)
    if kind == 'unverified':
        return 'u'
    if kind == 'bot':
        return 'bs' if (cls or outcome_class(row)) in STOPPED_CLASSES else 'bp'
    return ''


STOPPED_CLASSES = ('b', 'r', 'c', 'p')


def hour_buckets(rows, now, hours):
    """`hours` hourly buckets ending with the current hour, oldest first, zero-filled. Pure."""
    end = int(now) // HOUR * HOUR
    start = end - (hours - 1) * HOUR
    out = [dict({'t': start + i * HOUR, 'n': 0, 'ips': 0}, **dict((k, 0) for k in OUTCOMES + KINDS)) for i in range(hours)]
    sets = [set() for _ in range(hours)]
    for row in rows:
        ts = _row_ts(row)
        idx = int(ts) // HOUR * HOUR
        if idx < start or idx > end:
            continue
        i = (idx - start) // HOUR
        out[i]['n'] += 1
        cls = outcome_class(row)
        out[i][cls] += 1
        kind = kind_key(row, cls)
        if kind:
            out[i][kind] += 1
        ip = str(row.get('ip') or '')
        if ip and len(sets[i]) < SET_CAP:
            sets[i].add(ip)
    for i, b in enumerate(out):
        b['ips'] = len(sets[i])
    return out


def readiness(rows, now):
    """Per access-rule id and per IP list ('allow:<id>' / 'block:<id>'): the numbers that say whether it is safe to enforce. Pure.

    h24 / d7 = hits in the last 24 h / 7 d (rows are the 7 d window), ips / devs = distinct addresses / devices over 7 d,
    tok = hits that carried a valid token (tok = 'v'): a person who solved the check, i.e. the false-positive risk.
    """
    rules, lists = {}, {}

    def slot(table, key):
        if key not in table:
            if len(table) >= 500:
                return None
            table[key] = {'h24': 0, 'd7': 0, 'tok': 0, 'ips': set(), 'devs': set()}
        return table[key]
    for row in rows:
        ts = _row_ts(row)
        targets = [(rules, rid) for rid in rule_ids(row)] + [(lists, lid) for lid in list_ids(row)]
        for table, key in targets:
            sl = slot(table, key)
            if sl is None:
                continue
            sl['d7'] += 1
            if ts >= now - 86400:
                sl['h24'] += 1
            if str(row.get('tok') or '') == 'v':
                sl['tok'] += 1
            ip = str(row.get('ip') or '')
            dev = str(row.get('dev') or '')
            if ip and len(sl['ips']) < SET_CAP:
                sl['ips'].add(ip)
            if dev and len(sl['devs']) < SET_CAP:
                sl['devs'].add(dev)

    def fin(table):
        return dict((k, {'h24': v['h24'], 'd7': v['d7'], 'ips': len(v['ips']), 'devs': len(v['devs']),
                         'tok': round(100.0 * v['tok'] / v['d7'], 1) if v['d7'] else 0.0}) for k, v in table.items())
    return {'rules': fin(rules), 'lists': fin(lists)}


def _idents(row):
    """Who a funnel row belongs to: the device id and the address (a visitor with no token has no device id yet). Pure."""
    out = []
    dev = str(row.get('dev') or '')
    ip = str(row.get('ip') or '')
    if dev:
        out.append('d:' + dev)
    if ip:
        out.append('i:' + ip)
    return out


def _find(table, row):
    """The key of `table` this row belongs to (device first, then address), or None."""
    for key in _idents(row):
        if key in table:
            return key
    return None


def funnel_by_level(rows):
    """Challenge funnel per level over one window. Pure.

    Every stage counts DISTINCT visitors (a device, else an address), and each stage is a subset of the one before it, so the
    numbers can only go down from left to right:
      served  = visitors who were sent the check page (js: act challenge, not monitor-only) or the image CAPTCHA (cap = show);
      solved  = served visitors with a LATER accepted answer: a token was issued (js: act token_issued, or a monitor-only issue)
                or the CAPTCHA was answered correctly (cap = ok);
      passed  = solved visitors with a LATER allowed request carrying a valid token (tok = v).
    failed = served visitors with a refused attempt (js: nonce_bad and the other rejections; captcha: wrong, fail, inv, auto, exp);
    it is not a stage of the chain, only a count of those served. median_s = median seconds a solved CAPTCHA took.
    Of the failed, captcha also counts wrong = served visitors with a wrong answer and auto = those refused as automated (strong
    mode). A request refused for a CAPTCHA it could not be shown (CAPT_NEEDED) is no page and counts nowhere here.
    """
    levels = ('js', 'captcha')
    served = dict((lv, {}) for lv in levels)      # key -> first served ts
    solved = dict((lv, {}) for lv in levels)      # key -> first solved ts after being served
    failed = dict((lv, set()) for lv in levels)
    wrong, auto = set(), set()
    times = []
    ordered = sorted(rows, key=_row_ts)
    for row in ordered:
        ids = _idents(row)
        if not ids:
            continue
        ts = _row_ts(row)
        act = str(row.get('act') or '')
        cap = str(row.get('cap') or '')
        rs = row.get('rs') if isinstance(row.get('rs'), list) else []
        if cap == 'show' or (act == 'challenge' and int(row.get('sh') or 0) != 1 and cap == '' and 'CAPT_NEEDED' not in rs):
            lv = 'captcha' if cap == 'show' else 'js'
            if _find(served[lv], row) is None and len(served[lv]) < 20000:
                served[lv][ids[0]] = ts
        if cap == 'ok':
            k = _find(served['captcha'], row)
            if k is not None and ts >= served['captcha'][k] and k not in solved['captcha']:
                solved['captcha'][k] = ts
                try:
                    times.append(float(row.get('ct')))
                except (TypeError, ValueError):
                    pass
        elif cap in ('wrong', 'fail', 'inv', 'auto', 'exp'):
            k = _find(served['captcha'], row)
            if k is not None:
                failed['captcha'].add(k)
                if cap == 'wrong':
                    wrong.add(k)
                elif cap == 'auto':
                    auto.add(k)
        if logs_mod.token_was_issued(row):
            k = _find(served['js'], row)
            if k is not None and ts >= served['js'][k] and k not in solved['js']:
                solved['js'][k] = ts
        if logs_mod.handshake_rejected(row):
            k = _find(served['js'], row)
            if k is not None:
                failed['js'].add(k)
    passed = dict((lv, set()) for lv in levels)
    for row in ordered:
        if str(row.get('tok') or '') != 'v' or str(row.get('act') or '') not in ALLOW_ACTS:
            continue
        ts = _row_ts(row)
        for lv in levels:
            k = _find(solved[lv], row)
            if k is not None and ts > solved[lv][k]:
                passed[lv].add(k)
    out = {}
    for lv in levels:
        out[lv] = {'served': len(served[lv]), 'solved': len(solved[lv]), 'passed': len(passed[lv]), 'failed': len(failed[lv]), 'median_s': None}
    out['captcha']['wrong'] = len(wrong)
    out['captcha']['auto'] = len(auto)
    times.sort()
    if times:
        mid = len(times) // 2
        out['captcha']['median_s'] = times[mid] if len(times) % 2 else (times[mid - 1] + times[mid]) / 2.0
    return out


def geo_resolver(geo_dir=None, max_cache=50000):
    """A lookup for rows that have no cc / asn because no GeoIP lookup ran for them: a request stopped by a block list is decided
    (and written) before the lookup (guard step 1b). Returns fn(field, ip) -> 'CC' / AS number / None, reading geo/country.bin and
    geo/asn.bin once; None when neither file can be read. The log is not changed: only the counts see the looked-up value."""
    geo_dir = geo_dir or geo_mod.default_dir()
    data = {}
    for field, name in (('cc', 'country.bin'), ('asn', 'asn.bin')):
        try:
            with open(os.path.join(geo_dir, name), 'rb') as handle:
                raw = handle.read()
            if geo_mod.parse_header(raw) is not None:
                data[field] = raw
        except (IOError, OSError):
            pass
    if not data:
        return None
    cache = {}

    def resolve(field, ip):
        if field not in data or not ip:
            return None
        key = (field, ip)
        if key in cache:
            return cache[key]
        try:
            val = geo_mod.lookup(data[field], ip)
        except (ValueError, geo_mod.GeoError):
            val = None
        if len(cache) >= max_cache:
            cache.clear()
        cache[key] = val
        return val
    return resolve


def top_mix(rows, n=10, geo=None):
    """Top lists over one window with the outcome mix per entry: [key, requests, a, c(+captcha), b, r, m, bots, unverified, bots stopped].
    Pure apart from geo. bots / unverified (2026.12.01): wouldact.traffic_kind, the dashboard's one definition; people = requests - bots -
    unverified. bots stopped (2026.12.02): the bots whose outcome is in STOPPED_CLASSES, as in the hourly buckets' 'bs'; bots let through =
    bots - bots stopped ('bp').
    geo (geo_resolver): a row WITHOUT the cc / asn key (no lookup ran: a block-list stop) is counted under its looked-up value, so the
    traffic a list stopped shows in its network and country (2026.11.47). A row with the key keeps what the guard wrote."""
    tables = dict((name, {}) for name, _ in TOP_KINDS)
    for row in rows:
        cls = outcome_class(row)
        kind = wouldact_mod.traffic_kind(row)
        for name, field in TOP_KINDS:
            val = row.get(field)
            if geo is not None and field in ('cc', 'asn') and field not in row:
                val = geo(field, row.get('ip'))
            if name == 'asns':
                val = str(int(val)) if isinstance(val, (int, float)) and int(val) > 0 else ''
            else:
                val = str(val or '')
            if not val:
                continue
            tab = tables[name]
            if val not in tab:
                if len(tab) >= 5000:
                    continue
                tab[val] = [0, 0, 0, 0, 0, 0, 0, 0, 0]
            rec = tab[val]
            rec[0] += 1
            rec[{'a': 1, 'c': 2, 'p': 2, 'b': 3, 'r': 4, 'm': 5}[cls]] += 1
            if kind == 'bot':
                rec[6] += 1
                if cls in STOPPED_CLASSES:
                    rec[8] += 1
            elif kind == 'unverified':
                rec[7] += 1
    return dict((name, [[k] + v for k, v in sorted(tab.items(), key=lambda kv: (-kv[1][0], kv[0]))[:n]])
                for name, tab in tables.items())


# ---------------------------------------------------------------------------- bot families (2026.11.46, "Biggest bots today")
# A family is what a person would call the bot: a verified crawler's name (Googlebot, bingbot; 2026.12.02, even when the logged
# User-Agent was cut before it: the log keeps 512 characters, rows logged before 2026.12.03 only 120), the preview name of a link-preview
# pass (facebookexternalhit, TelegramBot; 2026.12.15), the rule value its User-Agent
# matched (TilnoAgent), a known tool or crawler name (curl, Googlebot), the product name a non-browser User-Agent starts with
# (ItechoPriceUpdater/2.1 -> ItechoPriceUpdater), and otherwise the browser, its major version and the system ("Chrome 120 on Windows").
# Raw User-Agents are not grouped by their text.

KNOWN_TOOLS = ('HeadlessChrome', 'python-requests', 'python-urllib', 'aiohttp', 'Go-http-client', 'okhttp', 'axios', 'node-fetch', 'undici',
               'libwww-perl', 'Scrapy', 'Wget', 'curl', 'PhantomJS', 'Java', 'Apache-HttpClient', 'GuzzleHttp', 'Dart', 'PostmanRuntime')
_BOT_WORD = re.compile(r'([A-Za-z][A-Za-z0-9_.-]{1,40}?(?:bot|spider|crawler|agent|fetcher|updater|scanner|checker|scraper))\b', re.I)
_PRODUCT = re.compile(r'^([A-Za-z][A-Za-z0-9_.-]{1,40})(?:/|\s|$)')
_BROWSERS = (('Edge', re.compile(r'Edg(?:e|A|iOS)?/(\d+)')), ('Opera', re.compile(r'OPR/(\d+)')), ('Samsung Internet', re.compile(r'SamsungBrowser/(\d+)')),
             ('Firefox', re.compile(r'(?:Firefox|FxiOS)/(\d+)')), ('Chrome', re.compile(r'(?:Chrome|CriOS)/(\d+)')),
             ('Safari', re.compile(r'Version/(\d+)[.\d]* (?:Mobile/\S+ )?Safari/')))
_SYSTEMS = (('Android', 'Android'), ('iPhone', 'iOS'), ('iPad', 'iPadOS'), ('Windows', 'Windows'), ('Mac OS X', 'macOS'), ('Macintosh', 'macOS'),
            ('CrOS', 'ChromeOS'), ('Linux', 'Linux'))
FAMILY_TOP = 12
FAMILY_IP_CAP = 5000
# How the dashboard writes the crawler names of guard/config.php known_bots (the guard logs the lowercase value it matched, field 'bot').
# A name not listed here is shown as the User-Agent spells it, or else as logged.
CRAWLER_NAMES = {'googlebot': 'Googlebot', 'adsbot-google': 'AdsBot-Google', 'mediapartners-google': 'Mediapartners-Google',
                 'google-inspectiontool': 'Google-InspectionTool', 'storebot-google': 'Storebot-Google', 'googleother': 'GoogleOther',
                 'bingbot': 'bingbot', 'adidxbot': 'adidxbot', 'bingpreview': 'BingPreview', 'applebot': 'Applebot',
                 # verified by their operator's published IP ranges (guard bot_ranges, 2026.12.10)
                 'claudebot': 'ClaudeBot', 'claude-searchbot': 'Claude-SearchBot', 'claude-user': 'Claude-User',
                 'gptbot': 'GPTBot', 'oai-searchbot': 'OAI-SearchBot', 'chatgpt-user': 'ChatGPT-User',
                 'perplexitybot': 'PerplexityBot', 'perplexity-user': 'Perplexity-User'}


def verified_crawler(row):
    """The crawler name of a VERIFIED known bot (the guard matched known_bots, field 'bot', and reverse DNS confirmed it, botv 'ok'), or ''.
    The guard logs the User-Agent cut to 512 characters (2026.12.03; rows logged before were cut to 120). At 120 a long crawler User-Agent
    (Googlebot Smartphone: a Chrome on Android string followed by "compatible; Googlebot/2.1") lost its crawler name; the 'bot' field
    keeps it (2026.12.02), and stays the primary source of the name, for those old rows and for any User-Agent longer than 512. Pure."""
    if str(row.get('botv') or '') != 'ok':
        return ''
    bot = str(row.get('bot') or '').strip().lower()
    if not bot or bot in CRAWLER_NAMES:
        return CRAWLER_NAMES.get(bot, '')
    ua = str(row.get('ua') or '')
    at = ua.lower().find(bot)
    return ua[at:at + len(bot)] if at >= 0 else bot


# How the dashboard writes the link-preview names of guard/config.php preview_bots (the guard logs the lowercase value it matched, field
# 'bot', on an allow_preview row). A name not listed here is shown as the User-Agent spells it, or else as logged.
PREVIEW_NAMES = {'telegrambot': 'TelegramBot', 'whatsapp': 'WhatsApp', 'facebookexternalhit': 'facebookexternalhit',
                 'twitterbot': 'Twitterbot', 'linkedinbot': 'LinkedInBot'}


def preview_service(row):
    """The link-preview name of a row the guard let through as a link preview (act allow_preview, field 'bot' = the preview_bots name it
    matched), or ''. 2026.12.15: facebookexternalhit from a visitor's own network (the Instagram / Facebook apps prefetch a link on the
    phone) is a link preview again, counted under that name, not a refuted crawler claim. Pure."""
    if str(row.get('act') or '') != 'allow_preview':
        return ''
    bot = str(row.get('bot') or '').strip().lower()
    if not bot or bot in PREVIEW_NAMES:
        return PREVIEW_NAMES.get(bot, '')
    ua = str(row.get('ua') or '')
    at = ua.lower().find(bot)
    return ua[at:at + len(bot)] if at >= 0 else bot


def bot_family(ua, rule_tokens=None, rule_hits=None, crawler=''):
    """(family name, log filter text) for one User-Agent. rule_tokens: {rule id: [values]}; rule_hits: the rule ids of the row
    (their values are tried first). crawler (verified_crawler, or preview_service for a link-preview pass, 2026.12.15): a verified
    crawler is named by its crawler name before anything else (2026.12.02), a link preview by its preview name; the filter text is
    the name when the logged User-Agent still holds it, else empty. Pure."""
    ua = str(ua or '').strip()
    low = ua.lower()
    if crawler:
        return crawler, (crawler if crawler.lower() in low else '')
    if not ua:
        return '(no browser name)', ''
    tokens = rule_tokens or {}
    order = list(rule_hits or []) + [k for k in sorted(tokens) if k not in (rule_hits or [])]
    for rid in order:
        for tok in tokens.get(rid) or []:
            if tok.lower() in low:
                return tok, tok
    for tool in KNOWN_TOOLS:
        if tool.lower() in low:
            return tool, tool
    m = _BOT_WORD.search(ua)
    if m:
        return m.group(1), m.group(1)
    if not low.startswith('mozilla/'):
        m = _PRODUCT.match(ua)
        if m:
            return m.group(1), m.group(1)
        return ua[:40], ua[:40]
    browser = ''
    for name, rx in _BROWSERS:
        m = rx.search(ua)
        if m:
            browser = '%s %s' % (name, m.group(1))
            needle = m.group(0).split(' ')[0]
            break
    system = ''
    for needle_os, name in _SYSTEMS:
        if needle_os in ua:
            system = name
            break
    if not browser:
        return ('Other browser on %s' % system) if system else 'Other browser', ''
    return (('%s on %s' % (browser, system)) if system else browser), needle


def families(rows, rule_tokens=None, n=FAMILY_TOP):
    """The bot families of one window: [name, requests, allowed, stopped (blocked + limited + checks), would be stopped, addresses,
    top AS number, log filter text]. A row counts when it carries a bot signal (wouldact.bot_signal, the dashboard's one definition since
    2026.12.01): a request without a token and without any other signal is unverified, not a bot. Sorted by requests. Pure."""
    tab = {}
    for row in rows:
        if not wouldact_mod.bot_signal(row):
            continue
        cls = outcome_class(row)
        name, flt = bot_family(row.get('ua'), rule_tokens, rule_ids(row), verified_crawler(row) or preview_service(row))
        rec = tab.get(name)
        if rec is None:
            if len(tab) >= 5000:
                continue
            rec = tab[name] = {'n': 0, 'a': 0, 's': 0, 'm': 0, 'ips': set(), 'asn': {}, 'f': flt}
        rec['n'] += 1
        if cls in STOPPED_CLASSES:
            rec['s'] += 1
        elif cls == 'm':
            rec['m'] += 1
        else:
            rec['a'] += 1
        ip = str(row.get('ip') or '')
        if ip and len(rec['ips']) < FAMILY_IP_CAP:
            rec['ips'].add(ip)
        a = row.get('asn')
        if isinstance(a, (int, float)) and int(a) > 0:
            rec['asn'][int(a)] = rec['asn'].get(int(a), 0) + 1
    out = []
    for name, rec in sorted(tab.items(), key=lambda kv: (-kv[1]['n'], kv[0]))[:n]:
        top_asn = sorted(rec['asn'].items(), key=lambda kv: (-kv[1], kv[0]))[0][0] if rec['asn'] else 0
        out.append([name, rec['n'], rec['a'], rec['s'], rec['m'], len(rec['ips']), top_asn, rec['f']])
    return out


def lastweek(buckets192):
    """The request totals of the 24 hours one week before the 24 h chart: the first 24 of 192 hourly buckets. Pure."""
    return [int(b.get('n') or 0) for b in buckets192[:24]] if len(buckets192) >= 192 else []


def identify(rows, ip, top_n=3):
    """What the dashboard's "who is the busiest client?" hint shows for one address over one window: requests, country, AS number, first and
    last time seen, the most used User-Agents and paths. The organisation name is not known (the GeoIP files hold numbers). Pure."""
    uas, paths = {}, {}
    n, first, last, cc, asn = 0, None, None, '', 0
    for row in rows:
        if str(row.get('ip') or '') != ip:
            continue
        n += 1
        ts = _row_ts(row)
        first = ts if first is None or ts < first else first
        last = ts if last is None or ts > last else last
        ua = str(row.get('ua') or '')
        if ua and (ua in uas or len(uas) < 200):
            uas[ua] = uas.get(ua, 0) + 1
        path = str(row.get('p') or '')
        if path and (path in paths or len(paths) < 2000):
            paths[path] = paths.get(path, 0) + 1
        cc = str(row.get('cc') or '') or cc
        a = row.get('asn')
        asn = int(a) if isinstance(a, (int, float)) and int(a) > 0 else asn
    if not n:
        return {}
    return {'ip': ip, 'n': n, 'first': first, 'last': last, 'cc': cc, 'asn': asn, 'uas': _top(uas, top_n), 'paths': _top(paths, 5)}


def dash_block(hours, days7, ready, funnel, top, week=None, fams=None):
    """The dashboard v2 report block from its parts. Pure. lastweek / families: 2026.11.46 (an older panel ignores them)."""
    return {'v': 1, 'hours': hours, 'days7': days7, 'readiness': ready, 'funnel': funnel, 'top': top,
            'lastweek': list(week or []), 'families': list(fams or [])}


def build_dash(rows24, rows7, now, rule_tokens=None, geo=None):
    """The dashboard v2 report block (snapshot key 'dash'). rows7 may reach 8 days back (the same hours last week). Pure apart from geo."""
    b192 = hour_buckets(rows7, now, 192)
    return dash_block(hour_buckets(rows24, now, 24), b192[24:], readiness(rows7, now),
                      funnel_by_level(rows24), top_mix(rows24, geo=geo), lastweek(b192), families(rows24, rule_tokens))


def local_tz():
    """The analyzer host's time zone. Reported on the snapshot so the panel can warn when it differs from the panel's. The daily log files are NOT named by it: the guard names them by PHP's date (logs.configure_timezone / logs.day_of read that zone from config-dump.php)."""
    try:
        offset = datetime.datetime.now().astimezone().utcoffset()
        return {'name': time.tzname[0], 'offset': int(offset.total_seconds()) if offset is not None else 0}
    except Exception:
        return {'name': '', 'offset': 0}


def build(rows, cfg, guard_cfg=None):
    """Fold decision rows into the snapshot payload. Pure."""
    rows = list(rows)
    traffic = {'requests': len(rows), 'devices': 0, 'addresses': 0, 'degraded': 0}
    devices = set()
    addresses = set()
    decisions = {}
    reasons = {}
    status = {}
    sc_values = []
    esc_values = []
    timeline = {}
    challenge_served = 0
    token_issued = 0
    handshake_rejected = 0
    has = {'rep': 0, 'ml': 0, 'clf': 0}
    holdout = {'requests': 0, 'challenge': 0, 'honeypot': 0}
    enforced = {'requests': 0, 'challenge': 0, 'honeypot': 0}
    outcome_known = 0

    for row in rows:
        act = str(row.get('act') or '')
        shadow = int(row.get('sh') or 0) == 1
        held = int(row.get('hold') or 0) == 1

        dev = str(row.get('dev') or '')
        if dev:
            devices.add(dev)
        ip = str(row.get('ip') or '')
        if ip:
            addresses.add(ip)
        if int(row.get('rd') or 0) == 1:
            traffic['degraded'] += 1

        decisions[act] = decisions.get(act, 0) + 1
        if act == 'challenge' and not shadow:
            challenge_served += 1
        if logs_mod.token_was_issued(row):
            token_issued += 1
        if logs_mod.handshake_rejected(row):
            handshake_rejected += 1

        for reason in (row.get('rs') or []):
            if isinstance(reason, str):
                reasons[reason] = reasons.get(reason, 0) + 1

        try:
            sc = int(row.get('sc') or 0)
            esc = int(row.get('esc', sc) if row.get('esc') is not None else sc)
        except (TypeError, ValueError):
            sc, esc = 0, 0
        sc_values.append(sc)
        esc_values.append(esc)

        if row.get('rep') is not None and int(row.get('rep') or 0) != 0:
            has['rep'] += 1
        if row.get('ml') is not None and int(row.get('ml', -1)) >= 0:
            has['ml'] += 1
        if row.get('clf') is not None and int(row.get('clf', -1)) >= 0:
            has['clf'] += 1

        side = holdout if held else enforced
        side['requests'] += 1
        if act == 'challenge':
            side['challenge'] += 1
        if int(row.get('hp') or 0) == 1:
            side['honeypot'] += 1

        bucket_name = outcomes_mod.status_class(row.get('_out'))
        if bucket_name is not None:
            outcome_known += 1
            status[bucket_name] = status.get(bucket_name, 0) + 1

        # Hourly buckets for the decisions-over-time chart.
        try:
            # See report.py: the utc* constructor is deprecated as of 3.12, and
            # the module-level UTC alias is 3.11+ while our floor is 3.8.
            hour = datetime.datetime.fromtimestamp(
                float(row.get('ts') or 0), datetime.timezone.utc).strftime('%H:00')
        except Exception:
            hour = '??'
        slot = timeline.setdefault(hour, {})
        if act in DECISION_ACTS:
            slot[act] = slot.get(act, 0) + 1

    traffic['devices'] = len(devices)
    traffic['addresses'] = len(addresses)
    total = max(1, len(rows))

    ordered_hours = sorted(timeline)
    timeline_list = [{'label': hour, 'values': timeline[hour]} for hour in ordered_hours]

    payload = {
        'generated_at': round(time.time(), 3),
        'window_days': int(cfg.get('window_days', 7)),
        'traffic': traffic,
        'decisions': dict(sorted(decisions.items(), key=lambda kv: -kv[1])),
        'reasons': dict(sorted(reasons.items(), key=lambda kv: -kv[1])[:8]),
        'status': status,
        'sc_hist': bucketize(sc_values),
        'esc_hist': bucketize(esc_values),
        'timeline': timeline_list,
        'funnel': {
            'challenge_served': challenge_served,
            'token_issued': token_issued,
            'handshake_rejected': handshake_rejected,
            'success_rate': (100.0 * token_issued / challenge_served)
                            if challenge_served else None,
            'target': float(cfg.get('challenge_success_target', 0.95)) * 100.0,
        },
        'coverage': {
            'rep': 100.0 * has['rep'] / total,
            'ml': 100.0 * has['ml'] / total,
            'clf': 100.0 * has['clf'] / total,
            'outcome': 100.0 * outcome_known / total,
        },
        'holdout': {
            'enabled': holdout['requests'] > 0,
            'holdout_requests': holdout['requests'],
            'enforced_requests': enforced['requests'],
            'holdout_challenge_rate': (100.0 * holdout['challenge'] / holdout['requests'])
                                      if holdout['requests'] else 0.0,
            'enforced_challenge_rate': (100.0 * enforced['challenge'] / enforced['requests'])
                                       if enforced['requests'] else 0.0,
            'holdout_honeypot_rate': (100.0 * holdout['honeypot'] / holdout['requests'])
                                     if holdout['requests'] else 0.0,
            'enforced_honeypot_rate': (100.0 * enforced['honeypot'] / enforced['requests'])
                                      if enforced['requests'] else 0.0,
        },
        'models': model_metadata(cfg),
        'last_runs': read_last_runs(cfg),
        'bot_verify': read_stats(cfg, 'run_verify'),
        # How far the supervised classifier is from enough labels (written by every nightly run): positives of clf_min_positive, by source.
        'clf_labels': read_stats(cfg, 'run_nightly').get('clf_labels'),
        # 2026.12.31: how much of the traffic the classifier looks at.
        'clf_scope': read_stats(cfg, 'run_nightly').get('clf_scope'),
    }
    if guard_cfg:
        payload['guard'] = guard_cfg
    return payload


def describe_model(module, path, gate_cfg=None):
    """Metadata for one bundle, shaped for the panel's models page. For the classifier also whether it is ELIGIBLE (promotion and
    signals.clf need it), the failed gates in words, and every gate line by line (2026.11.44)."""
    info = module.inspect(path, gate_cfg) if module is clf_mod else module.inspect(path)
    out = {
        'exists': bool(info.get('exists')),
        'loadable': bool(info.get('loadable')),
        'stale': bool(info.get('stale')),
        'error': info.get('error') or '',
        'feature_count': len(info.get('feature_order') or []),
        'metrics': info.get('metrics') if isinstance(info.get('metrics'), dict) else None,
        'mtime': None,
    }
    if module is clf_mod:
        out['eligible'] = bool(info.get('eligible'))
        out['not_eligible'] = [str(x) for x in (info.get('not_eligible') or [])]
        out['gates'] = list(info.get('gates') or [])
    try:
        if os.path.isfile(path):
            out['mtime'] = round(os.path.getmtime(path), 3)
    except Exception:
        pass
    return out


def model_metadata(cfg):
    return {
        'ml': {
            'live': describe_model(model_mod, cfg['model_path']),
            'candidate': describe_model(model_mod, cfg['model_candidate_path']),
        },
        'clf': {
            'live': describe_model(clf_mod, cfg['clf_path'], clf_mod.gate_cfg_from(cfg)),
            'candidate': describe_model(clf_mod, cfg['clf_candidate_path'], clf_mod.gate_cfg_from(cfg)),
        },
    }


def marker_path(cfg, name):
    return os.path.join(os.path.dirname(os.path.abspath(cfg['model_path'])),
                        '.lastrun-' + name)


def touch_run(cfg, name):
    """Record that a cron mode completed, so the panel can show freshness."""
    try:
        with fsmode.open_text(marker_path(cfg, name)) as handle:
            handle.write(str(round(time.time(), 3)))
    except Exception:
        pass


def stats_path(cfg, name):
    return os.path.join(os.path.dirname(os.path.abspath(cfg['model_path'])),
                        '.laststats-' + name)


def record_stats(cfg, name, stats):
    """Persist a small JSON summary of the last run, for the panel and report."""
    try:
        payload = dict(stats)
        payload['at'] = round(time.time(), 3)
        tmp = stats_path(cfg, name) + '.tmp'
        with fsmode.open_text(tmp) as handle:
            json.dump(payload, handle)
        os.replace(tmp, stats_path(cfg, name))
    except Exception:
        pass


def read_stats(cfg, name):
    try:
        with open(stats_path(cfg, name), 'r') as handle:
            data = json.load(handle)
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def read_last_runs(cfg):
    out = {}
    for name in ('run_verify', 'run_nightly', 'snapshot', 'worker'):
        value = 0.0
        try:
            path = marker_path(cfg, name)
            if os.path.isfile(path):
                with open(path, 'r') as handle:
                    value = float((handle.read() or '0').strip() or 0)
        except Exception:
            value = 0.0
        out[name] = value
    return out


def write(payload, path):
    """Atomic write, so the panel never reads a half-written snapshot."""
    tmp = path + '.tmp'
    try:
        with fsmode.open_text(tmp) as handle:
            json.dump(payload, handle)         # ASCII with \\u escapes: attacker-chosen UAs and paths never depend on the locale
        os.replace(tmp, path)
        return True
    except Exception as exc:
        print('ERROR: could not write the snapshot: %s' % exc, file=sys.stderr)
        try:
            if os.path.isfile(tmp):
                os.unlink(tmp)
        except Exception:
            pass
        return False


def parse_args(argv):
    parser = argparse.ArgumentParser(description='Write the dashboard snapshot.')
    parser.add_argument('--config', default=None)
    parser.add_argument('--log-dir', default=None)
    parser.add_argument('--days', type=int, default=None)
    parser.add_argument('--out', default=None)
    parser.add_argument('--full-read', action='store_true', help='read every log file directly (no incremental store)')
    return parser.parse_args(argv)


def _ts_of(row):
    try:
        return float(row.get('ts') or 0)
    except (TypeError, ValueError):
        return 0.0


def full_read_inputs(cfg, now, days):
    """Everything main() needs, from a direct read of the last max(2 days + 1, 9) log days (the original path).

    Used for --full-read, for --days other than 1, and when the incremental store cannot be used.
    """
    window = days * 86400
    excl = exclusions_mod.from_config(cfg)
    all_seen = list(logs_mod.read_lines(cfg['log_dir'], max(days * 2 + 1, 9), today=logs_mod.day_of(now)))   # 9 days: 24 h + 24 h before it, and 7 d for the dashboard
    all_rows, _ = exclusions_mod.split(all_seen, excl)
    hidden = exclusions_mod.split([r for r in all_seen if _ts_of(r) >= now - window], excl)[1]
    rows = [r for r in all_rows if _ts_of(r) >= now - window]
    prev_rows = [r for r in all_rows if now - 2 * window <= _ts_of(r) < now - window]
    rows24 = [r for r in all_rows if _ts_of(r) >= now - 86400]
    rows8 = [r for r in all_rows if _ts_of(r) >= now - 8 * 86400]
    b192 = hour_buckets(rows8, now, 192)              # 7 d for the chart and the 24 h before them (the same hours last week)
    return {'rows': rows, 'rows24': rows24, 'prev_kpi': kpi_counts(prev_rows), 'any_rows': bool(all_seen), 'hit_totals': None,
            'days7': b192[24:], 'lastweek': lastweek(b192), 'hidden': hidden,
            # the rollout readiness counts EVERY request (a rule's hits do not depend on what the monitoring pages hide), like the store's hit rows
            'readiness': readiness([r for r in all_seen if _ts_of(r) >= now - 7 * 86400], now)}


def incremental_inputs(cfg, now):
    """The same inputs from the ingest store: only the bytes appended since the last run are parsed (analyzer/ingest.py)."""
    ingest_mod.update(cfg, now)
    window = 86400
    excl = exclusions_mod.from_config(cfg)

    def shown(it):
        return (r for r in it if not excl.hidden(r)) if excl.active else it
    with ingest_mod.reader(cfg) as store:
        seen = list(store.rows(now - window))
        rows, hidden = exclusions_mod.split(seen, excl)
        prev_kpi = kpi_counts(shown(store.rows(now - 2 * window, until=now - window)))
        edge_ts = store.edge * 3600
        b192 = hour_buckets(shown(store.rows(max(edge_ts, now - 8 * 86400))), now, 192)
        cells = store.cells()
        for bucket in b192:
            if bucket['t'] < edge_ts and bucket['t'] in cells:
                bucket.update(cells[bucket['t']])
                if 'u' not in cells[bucket['t']]:          # written before 2026.12.01: no split, the panel falls back to the outcome classes
                    for k in KINDS:
                        bucket.pop(k, None)
        days7 = b192[24:]
        hits7 = []
        for key, _path in store.hit_days():
            hits7.extend(r for r in store.hit_rows(key) if _ts_of(r) >= now - 7 * 86400)
        hit_totals = collect_rule_hits_store(store, now)
    any_rows = bool(seen) or prev_kpi['requests'] > 0 or any(b['n'] for b in days7)
    return {'rows': rows, 'rows24': rows, 'prev_kpi': prev_kpi, 'any_rows': any_rows, 'hit_totals': hit_totals,
            'days7': days7, 'lastweek': lastweek(b192), 'readiness': readiness(hits7, now), 'hidden': hidden}


def assemble(cfg, inputs, now, days):
    """The snapshot payload (without tz / redis / rule tables) from one set of inputs. Pure."""
    rows, rows24 = inputs['rows'], inputs['rows24']
    payload = build(rows, cfg)
    payload['kpi'] = {'cur': kpi_counts(rows), 'prev': inputs['prev_kpi'], 'window_h': days * 24}
    payload['top'] = top_lists(rows)
    payload['dash'] = dash_block(hour_buckets(rows24, now, 24), inputs['days7'], inputs['readiness'],
                                 funnel_by_level(rows24), top_mix(rows24, geo=geo_resolver()), inputs.get('lastweek'),
                                 families(rows24, wouldact_mod.load_rule_ua_tokens()))
    # What the monitoring exclusions left out of the 24 h numbers above (Settings -> Monitoring). The KPIs, the top lists, the charts and
    # the funnel count the visible requests only; the rule / list readiness table counts every request. `select` lists the categories hidden.
    hidden = dict(inputs.get('hidden') or {})
    excl = exclusions_mod.from_config(cfg)
    payload['monitor'] = {'v': 1, 'hidden': sum(hidden.values()), 'by': hidden, 'select': list(excl.select) + (['allow'] if hidden.get('allow') and 'allow' not in excl.select else []), 'window_h': days * 24}
    ips = (payload['dash'].get('top') or {}).get('ips') or []
    payload['identify'] = identify(rows24, ips[0][0]) if ips else {}
    return payload


def main(argv=None):
    args = parse_args(argv if argv is not None else sys.argv[1:])
    if __name__ == '__main__':
        lowprio_mod.apply()               # idle CPU priority for a run started by hand (the cron wrapper also sets I/O)
    try:
        cfg = config_mod.load(args.config)
    except Exception as exc:
        print('ERROR: bad configuration: %s' % exc, file=sys.stderr)
        return 2
    wouldact_mod.configure()                  # the rule actions "would act" depends on (guard/rules.json)
    # Files an earlier run (cron umask 002) left group- or world-writable in the analyzer directory (the model, the markers, the status
    # files) are corrected now; new files are created 0644 by analyzer/fsmode.py.
    fsmode.tidy_for(cfg)
    if args.log_dir:
        cfg['log_dir'] = args.log_dir
    days = args.days or 1
    if not os.path.isdir(cfg['log_dir']):
        print('ERROR: log directory not readable: %s' % cfg['log_dir'], file=sys.stderr)
        return 2

    # "Last 24 h" is a rolling window of timestamps (not "today's file", which would
    # change meaning at local midnight and differ from the panel's time zone): read
    # enough daily files for the window and the one before it, then cut by ts.
    now = time.time()
    inputs = None
    if days == 1 and not args.full_read:
        try:
            inputs = incremental_inputs(cfg, now)
        except Exception as exc:             # fail open: the logs themselves are always readable
            print('WARNING: the incremental store is unavailable (%s); reading the logs directly.' % exc, file=sys.stderr)
            jobreport.warn('incremental log store unavailable (%s): the snapshot read every log file directly' % exc)
    if inputs is None:
        inputs = full_read_inputs(cfg, now, days)
    rows = inputs['rows']
    payload = assemble(cfg, inputs, now, days)
    payload['tz'] = local_tz()
    payload['redis'] = redis_io.connect(cfg) is not None
    if not payload['redis']:
        jobreport.warn('Redis unreachable: the snapshot has no live Redis status')
    if not inputs['any_rows']:
        jobreport.warn('no log rows in the last %d day(s): the dashboard shows nothing (is the guard logging?)' % (days * 2 + 1))
    try:
        hit_totals = inputs['hit_totals']
        if hit_totals is None:
            hit_totals = collect_rule_hits(
                cfg['log_dir'], time.time(),
                os.path.join(os.path.dirname(os.path.abspath(__file__)), '.rule-hits.json'))
        payload['rules'], payload['iplists'] = split_list_hits(hit_totals)
    except Exception as exc:                  # hit counts are a convenience, never fatal
        print('WARNING: rule hit counts skipped: %s' % exc, file=sys.stderr)

    out_path = args.out or os.path.join(
        os.path.dirname(os.path.abspath(__file__)), 'snapshot.json')
    if not write(payload, out_path):
        return 2
    touch_run(cfg, 'snapshot')
    print('Snapshot written to %s (%d rows, %d decisions).'
          % (out_path, len(rows), sum(payload['decisions'].values())))
    return 0


if __name__ == '__main__':
    sys.exit(main())
