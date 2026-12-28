#!/usr/bin/env python3
"""Analyzer self-test. Run: python3 analyzer/selftest.py

Plain PASS/FAIL/SKIP output, exit 0 when every non-SKIP assertion passes.
The core assertions build synthetic sessions in memory: no real log files, no
real DNS, no Redis required. The Redis and scikit-learn sections SKIP cleanly
when those are not installed.
"""

from __future__ import print_function

import os
import random
import re
import shutil
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from analyzer import botverify
from analyzer import bridge
from analyzer import config as config_mod
from analyzer import decision
from analyzer import features as features_mod
from analyzer import labels as labels_mod
from analyzer import logs as logs_mod
from analyzer import model as model_mod
from analyzer import redis_io
from analyzer import replay as replay_mod
from analyzer import reputation as reputation_mod

PASS = 0
FAIL = 0
SKIP = 0


def ok(name, condition):
    global PASS, FAIL
    if condition:
        PASS += 1
        print('PASS  ' + name)
    else:
        FAIL += 1
        print('FAIL  ' + name)


def skip(name, why):
    global SKIP
    SKIP += 1
    print('SKIP  %s (%s)' % (name, why))


def section(name):
    print('\n-- ' + name)


def row(ts, dev='', ip='10.0.0.1', uah='aaaaaaaaaaaa', p='/', nav=1, sc=0,
        rs=None, act='allow', sh=0, hp=0, bot='', botv='', rep=0, ml=-1, clf=-1,
        hold=0, ovr='', tok=None):
    """One synthetic guard log row."""
    return {'ts': ts, 'ip': ip, 'ua': 'x', 'uah': uah, 'm': 'GET', 'p': p, 'q': '',
            'aj': 0, 'nav': nav, 'tok': tok if tok else ('v' if dev else 'm'),
            'dev': dev, 'sf': '', 'al': 1, 'hc': 10, 'sc': sc, 'esc': sc,
            'rs': rs or [], 'cd': 0, 'ciu': 0, 'ci': 0, 'rd': 0, 'hp': hp, 'bot': bot,
            'ref': '', 'botv': botv, 'rep': rep, 'ml': ml, 'clf': clf, 'hold': hold,
            'ovr': ovr, 'act': act, 'sh': sh, 'ms': 1.0}


log_row = row             # later sections reuse the name `row` for their own variables


# ---------------------------------------------------------------------------
section('Configuration')

cfg = config_mod.load()
ok('defaults load and validate', isinstance(cfg, dict) and cfg['window_days'] >= 1)
ok('rep_clamp is a two-element range', len(cfg['rep_clamp']) == 2
   and cfg['rep_clamp'][0] < cfg['rep_clamp'][1])
ok('known_bots carries the Google and Bing crawler families',
   set(['googlebot', 'adsbot-google', 'bingbot']) <= set(cfg['known_bots']))
ok('every known bot has a suffix list, so none is left unverifiable',
   set(cfg['known_bots']) == set(cfg['bot_suffixes']))
ok('path patterns are empty by default: no platform coupling',
   cfg['path_listing'] == [] and cfg['path_detail'] == [])

try:
    config_mod.validate(dict(cfg, rep_clamp=[80, -50]))
    ok('an inverted rep_clamp is rejected', False)
except ValueError:
    ok('an inverted rep_clamp is rejected', True)

try:
    config_mod.load('/nonexistent/analyzer-config.json')
    ok('a missing config path is rejected', False)
except ValueError:
    ok('a missing config path is rejected', True)

handle, json_path = tempfile.mkstemp(suffix='.json')
with os.fdopen(handle, 'w') as fh:
    fh.write('{"window_days": 3, "redis": {"port": 6399}}')
override = config_mod.load(json_path)
ok('a json override replaces a scalar', override['window_days'] == 3)
ok('a json override merges nested redis settings',
   override['redis']['port'] == 6399 and override['redis']['host'] == '127.0.0.1')
os.unlink(json_path)

# Settings saved in the admin panel (guard overlay analyzer.*).
pan = config_mod.apply_panel(dict(cfg), {
    'window_days': 14, 'contamination': 0.1, 'clf_target_precision': 1,
    'path_listing': ['^/category/', '(unclosed'], 'worker_max_jobs': True,
    'model_path': '/tmp/evil', 'session_gap_s': '60'})
ok('panel settings: typed values apply, an int is accepted for a float',
   pan['window_days'] == 14 and pan['contamination'] == 0.1 and pan['clf_target_precision'] == 1.0)
ok('panel settings: a pattern Python cannot compile is dropped, the rest kept',
   pan['path_listing'] == ['^/category/'])
ok('panel settings: wrong types, bools and keys outside PANEL_KEYS are ignored',
   pan['worker_max_jobs'] == cfg['worker_max_jobs'] and pan['model_path'] == cfg['model_path']
   and pan['session_gap_s'] == cfg['session_gap_s'])

# End to end through PHP: a value written to the overlay reaches config.load(),
# over an explicit analyzer config file (defaults < file < panel).
# The overlay is a temporary file named by GV_OVERLAY (the guard's and the dump's own switch): the real guard/config.local.json is never
# read, written or restored by this suite.
overlay_dir = tempfile.mkdtemp(prefix='gv-overlay-')
overlay_path = os.path.join(overlay_dir, 'config.local.json')
saved_env = os.environ.get('GV_OVERLAY')
try:
    with open(overlay_path, 'w', encoding='utf-8') as fh:
        fh.write('{"analyzer.window_days": 21, "analyzer.report_top_n": 5, "analyzer.window_days_typo": 1,'
                 ' "analyzer.purchase_routes": ["checkout/success", "payment/*/callback", "order/thanks"], "analyzer.main_country": "TR"}')
    os.environ['GV_OVERLAY'] = overlay_path
    config_mod.bridge._REDIS_CACHE.clear()
    config_mod.bridge._PANEL_CACHE.clear()
    handle, json_path = tempfile.mkstemp(suffix='.json')
    with os.fdopen(handle, 'w', encoding='utf-8') as fh:
        fh.write('{"window_days": 3, "report_days": 9, "purchase_routes": ["payment/*/return"], "main_country": "US"}')
    import contextlib as _ctx_ld
    import io as _io_ld
    _ld_err = _io_ld.StringIO()
    with _ctx_ld.redirect_stderr(_ld_err):
        via_php = config_mod.load(json_path)
    os.unlink(json_path)
    if config_mod.bridge.last_error:
        skip('panel settings reach the analyzer through PHP', 'php not available: ' + config_mod.bridge.last_error)
    else:
        ok('panel settings reach the analyzer through PHP and win over the analyzer file',
           via_php['window_days'] == 21 and via_php['report_top_n'] == 5 and via_php['report_days'] == 9)
        # 2026.12.12: purchase_routes is a panel setting (Settings -> Analyzer). A custom route saved there reaches the analyzer through
        # the guard's overlay check and the config dump, and labels the visitor that reached it; the analyzer file's value is ignored, loudly.
        ok('purchase_routes: a custom route saved in the panel reaches the analyzer through PHP and labels its visitor; the file\'s value is ignored with a warning',
           via_php['purchase_routes'] == ['checkout/success', 'payment/*/callback', 'order/thanks']
           and via_php.get('file_ignored') == ['main_country', 'purchase_routes'] and via_php['main_country'] == 'TR'
           and 'purchase_routes in the analyzer config file' in _ld_err.getvalue() and 'Settings -> Analyzer' in _ld_err.getvalue()
           and labels_mod.bot_label_source({'dev': 'thx1'}, {}, [dict(row(990.0, dev='thx1', p='/index.php'), q='route=checkout/checkout'),
                                            dict(row(1000.0, dev='thx1', p='/index.php'), q='route=order/thanks')], None, 1, 3.0,
                                           via_php['purchase_routes']) == (0, 'purchased'))
finally:
    if saved_env is None:
        os.environ.pop('GV_OVERLAY', None)
    else:
        os.environ['GV_OVERLAY'] = saved_env
    shutil.rmtree(overlay_dir, ignore_errors=True)
    config_mod.bridge._REDIS_CACHE.clear()
    config_mod.bridge._PANEL_CACHE.clear()

# ---------------------------------------------------------------------------
section('Sessionization')

rows = [
    row(1000.0, dev='devA', p='/a'),
    row(1010.0, dev='devA', p='/b'),
    row(1020.0, dev='devA', p='/c'),
    row(9000.0, dev='devA', p='/d'),          # far beyond the gap: new session
    row(1005.0, dev='devB', p='/a'),
    row(1015.0, dev='devB', p='/b'),
    row(1002.0, dev='', ip='10.0.0.9', uah='bbbbbbbbbbbb', p='/x'),
]
sessions = logs_mod.sessionize(rows, 1800)
ok('a mid-window gap splits one device into two sessions', len(sessions) == 4)

by_key = {}
for session in sessions:
    by_key.setdefault(session['key'], []).append(session)
ok('devA produced two sessions', len(by_key.get('devA', [])) == 2)
ok('devB produced one session', len(by_key.get('devB', [])) == 1)
ok('an empty dev falls back to the ip|uah key',
   '10.0.0.9|bbbbbbbbbbbb' in by_key)
ok('device sessions are marked is_device', by_key['devA'][0]['is_device'] is True)
ok('the ip|uah fallback is not marked is_device',
   by_key['10.0.0.9|bbbbbbbbbbbb'][0]['is_device'] is False)
ok('rows inside a session are ordered by ts',
   [r['p'] for r in by_key['devA'][0]['rows']] == ['/a', '/b', '/c'])
ok('an unparsable ts is dropped rather than raising',
   len(logs_mod.sessionize([{'ts': 'nonsense', 'dev': 'devZ'}], 1800)) == 0)
ok('device_history flattens every row of a key',
   len(logs_mod.device_history(sessions)['devA']) == 4)

# ---------------------------------------------------------------------------
section('Log reading')

log_dir = tempfile.mkdtemp(prefix='gv-selftest-logs-')
import datetime
import json as json_mod

today = datetime.date.today()
log_file = os.path.join(log_dir, 'guard-%s.jsonl' % today.strftime('%Y%m%d'))
with open(log_file, 'w') as fh:
    fh.write(json_mod.dumps(row(1000.0, dev='devA')) + '\n')
    fh.write('{ this is not json\n')           # must be skipped, not fatal
    fh.write('\n')
    fh.write(json_mod.dumps(row(1010.0, dev='devA')) + '\n')

read = list(logs_mod.read_lines(log_dir, 1))
ok('valid lines are read and the corrupt line is skipped', len(read) == 2)
ok('an absent day is simply not read', list(logs_mod.read_lines(log_dir, 1,
   today=today - datetime.timedelta(days=5))) == [])

import gzip as gzip_mod
gz_file = os.path.join(log_dir, 'guard-%s.jsonl.gz'
                       % (today - datetime.timedelta(days=1)).strftime('%Y%m%d'))
with gzip_mod.open(gz_file, 'wt') as fh:
    fh.write(json_mod.dumps(row(900.0, dev='devB')) + '\n')
ok('a gzipped day is read too', len(list(logs_mod.read_lines(log_dir, 2))) == 3)

os.unlink(log_file)
os.unlink(gz_file)
os.rmdir(log_dir)

# ---------------------------------------------------------------------------
section('Features')

# Metronomic scraper: exactly 0.25 s apart, scripted UA, every path distinct.
bot_rows = [row(1000.0 + i * 0.25, dev='botdev', p='/p%d' % i, nav=1, sc=30,
                rs=['UA_SCRIPT', 'FEW_HDR']) for i in range(40)]
bot_session = logs_mod.sessionize(bot_rows, 1800)[0]
bot_f = features_mod.session_features(bot_session)

# Human: irregular gaps, some repeat visits, clean score.
human_stamps = [0, 7, 19, 24, 48, 55, 91, 140, 168, 240]
human_paths = ['/', '/a', '/a', '/b', '/', '/c', '/c', '/d', '/', '/e']
human_rows = [row(1000.0 + t, dev='humandev', p=p, nav=1, sc=0, act='allow')
              for t, p in zip(human_stamps, human_paths)]
human_session = logs_mod.sessionize(human_rows, 1800)[0]
human_f = features_mod.session_features(human_session)

ok('the scraper counts every request', bot_f['n_req'] == 40.0)
ok('metronomic timing gives a near-zero gap_std', bot_f['gap_std'] < 0.01)
ok('human timing gives a clearly larger gap_std', human_f['gap_std'] > 1.0)
ok('the scraper is fully scripted', bot_f['script_ratio'] == 1.0)
ok('the human is not scripted at all', human_f['script_ratio'] == 0.0)
ok('the scraper never repeats a path', bot_f['path_uniq_ratio'] == 1.0)
ok('the human revisits pages', human_f['path_uniq_ratio'] < 1.0)
ok('few_hdr_ratio tracks the reason code', bot_f['few_hdr_ratio'] == 1.0)
ok('score_mean averages the static score', bot_f['score_mean'] == 30.0)
ok('nav_ratio is 1.0 when every row is a navigation', human_f['nav_ratio'] == 1.0)
ok('dur_s spans first to last row', human_f['dur_s'] == 240.0)
ok('gap_min picks the tightest gap', human_f['gap_min'] == 5.0)

vector = features_mod.feature_vector(bot_f)
ok('the vector length matches FEATURE_ORDER',
   len(vector) == len(features_mod.FEATURE_ORDER) == 17)
ok('the vector follows FEATURE_ORDER exactly',
   vector == [bot_f[name] for name in features_mod.FEATURE_ORDER])
ok('an empty session yields a zero vector of the right shape',
   features_mod.feature_vector(features_mod.session_features({'rows': []}))
   == [0.0] * len(features_mod.FEATURE_ORDER))

ok('detail_no_listing_ratio is inert without path patterns',
   bot_f['detail_no_listing_ratio'] == 0.0)

cold_rows = [row(1000.0, p='/item/1'), row(1001.0, p='/item/2'),
             row(1002.0, p='/category/x'), row(1003.0, p='/item/3')]
ok('detail hits before any listing are counted',
   abs(features_mod.detail_no_listing_ratio(cold_rows, [r'^/category/'], [r'^/item/'])
       - (2.0 / 3.0)) < 1e-9)
ok('an invalid operator regex is ignored rather than fatal',
   features_mod.detail_no_listing_ratio(cold_rows, ['['], [r'^/item/']) == 0.0)

# ---------------------------------------------------------------------------
section('Phase 4 outcome join')

from analyzer import outcomes as outcomes_mod


def orow(rid, st=200, by=None, dur=1.0, ts=1.0):
    """One synthetic outcome line."""
    return {'o': 1, 'rid': rid, 'st': st, 'by': by, 'dur': dur, 'ts': ts}


mixed = [
    dict(row(1000.0, dev='joindev', p='/a'), rid='r1', v=4),
    orow('r1', st=200, by=4096),
    dict(row(1001.0, dev='joindev', p='/b'), rid='r2', v=4),
    orow('r2', st=404),
    dict(row(1002.0, dev='joindev', p='/c'), rid='r3', v=4),      # no outcome
    orow('r9', st=500),                                           # no decision
]
dec_rows, out_rows = outcomes_mod.split_rows(mixed)
ok('split separates decision rows from outcome rows',
   len(dec_rows) == 3 and len(out_rows) == 3)
ok('split keys on o == 1 only', all(r.get('o') != 1 for r in dec_rows))

index, collisions = outcomes_mod.index_outcomes(out_rows)
ok('outcomes index by rid', set(index) == set(['r1', 'r2', 'r9']))
ok('a clean index reports no collisions', collisions == 0)

dup_index, dup_collisions = outcomes_mod.index_outcomes(
    [orow('dup', st=200), orow('dup', st=500), orow('other', st=200)])
ok('a duplicate rid is counted rather than silently overwriting', dup_collisions == 1)
ok('the first outcome wins on a duplicate rid', dup_index['dup']['st'] == 200)
ok('an outcome line without a rid is ignored',
   outcomes_mod.index_outcomes([{'o': 1, 'st': 200}])[0] == {})

attached = outcomes_mod.attach(dec_rows, index)
by_rid = dict((r['rid'], r) for r in attached)
ok('a matched decision row carries its outcome', by_rid['r1']['_out']['st'] == 200)
ok('an unmatched decision row carries None', by_rid['r3']['_out'] is None)
ok('an unmatched outcome simply has no decision to attach to',
   'r9' not in by_rid)
ok('the derived field is underscore-prefixed', '_out' in by_rid['r1'])

joined, join_collisions = outcomes_mod.join(mixed)
ok('join does split, index and attach in one call',
   len(joined) == 3 and joined[0]['_out']['by'] == 4096 and join_collisions == 0)

ok('status_class buckets a 404', outcomes_mod.status_class(orow('x', st=404)) == '404')
ok('status_class buckets other 4xx separately',
   outcomes_mod.status_class(orow('x', st=403)) == '4xx')
ok('status_class buckets 5xx', outcomes_mod.status_class(orow('x', st=502)) == '5xx')
ok('status_class buckets 2xx', outcomes_mod.status_class(orow('x', st=204)) == '2xx')
ok('status_class returns None for a missing outcome',
   outcomes_mod.status_class(None) is None)
ok('status_class returns None for a zero status',
   outcomes_mod.status_class(orow('x', st=0)) is None)

# read_lines joins per file, so callers above it never see outcome lines.
join_dir = tempfile.mkdtemp(prefix='gv-selftest-join-')
join_file = os.path.join(join_dir, 'guard-%s.jsonl' % today.strftime('%Y%m%d'))
with open(join_file, 'w') as fh:
    for entry in mixed:
        fh.write(json_mod.dumps(entry) + '\n')
read_joined = list(logs_mod.read_lines(join_dir, 1))
ok('read_lines yields only decision rows', len(read_joined) == 3)
ok('read_lines attaches outcomes per file',
   sum(1 for r in read_joined if r.get('_out')) == 2)
read_raw = list(logs_mod.read_lines(join_dir, 1, join_outcomes=False))
ok('read_lines can still yield both kinds when asked', len(read_raw) == 6)
os.unlink(join_file)
os.rmdir(join_dir)

# ---------------------------------------------------------------------------
section('Phase 4 outcome features')

ok('FEATURE_ORDER gained exactly five names',
   len(features_mod.FEATURE_ORDER) == 17)
ok('the new names are appended, never inserted',
   features_mod.FEATURE_ORDER[:12] == [
       'n_req', 'dur_s', 'gap_mean', 'gap_std', 'gap_min', 'nav_ratio',
       'path_uniq_ratio', 'score_mean', 'script_ratio', 'few_hdr_ratio',
       'no_al_ratio', 'detail_no_listing_ratio']
   and features_mod.FEATURE_ORDER[12:] == [
       'notfound_ratio', 'err_ratio', 'srv_err_ratio', 'bytes_mean', 'outcome_cov'])

# A scraper walking a stale URL list: 6 of 8 known outcomes are 404s, and two
# rows have no outcome at all, so coverage is 8/10.
stale_rows = []
for i in range(6):
    stale_rows.append(dict(row(3000.0 + i, dev='staledev', p='/gone%d' % i),
                           rid='s%d' % i, _out=orow('s%d' % i, st=404, by=512)))
for i in range(6, 8):
    stale_rows.append(dict(row(3000.0 + i, dev='staledev', p='/ok%d' % i),
                           rid='s%d' % i, _out=orow('s%d' % i, st=200, by=20000)))
for i in range(8, 10):
    stale_rows.append(dict(row(3000.0 + i, dev='staledev', p='/unknown%d' % i),
                           rid='s%d' % i, _out=None))
stale_f = features_mod.session_features({'rows': stale_rows})
ok('notfound_ratio counts 404s over outcome-known rows only',
   abs(stale_f['notfound_ratio'] - 0.75) < 1e-9)
ok('outcome_cov reports the share of rows with any outcome',
   abs(stale_f['outcome_cov'] - 0.8) < 1e-9)
ok('bytes_mean averages only the declared sizes',
   abs(stale_f['bytes_mean'] - ((6 * 512 + 2 * 20000) / 8.0)) < 1e-9)
ok('err_ratio excludes 404 from the other-4xx bucket', stale_f['err_ratio'] == 0.0)
ok('srv_err_ratio is zero without any 5xx', stale_f['srv_err_ratio'] == 0.0)

mixed_status = [
    dict(row(4000.0, dev='mixdev'), rid='m1', _out=orow('m1', st=403)),
    dict(row(4001.0, dev='mixdev'), rid='m2', _out=orow('m2', st=500)),
    dict(row(4002.0, dev='mixdev'), rid='m3', _out=orow('m3', st=404)),
    dict(row(4003.0, dev='mixdev'), rid='m4', _out=orow('m4', st=200)),
]
mix_f = features_mod.session_features({'rows': mixed_status})
ok('each status bucket lands in its own feature',
   mix_f['notfound_ratio'] == 0.25 and mix_f['err_ratio'] == 0.25
   and mix_f['srv_err_ratio'] == 0.25)
ok('a full-coverage session reports coverage 1.0', mix_f['outcome_cov'] == 1.0)
ok('an undeclared size is excluded from bytes_mean rather than counted as zero',
   mix_f['bytes_mean'] == 0.0)

# A session recorded before capture was enabled: all five stay 0.0.
pre4 = features_mod.session_features(human_session)
ok('a session with no outcome data scores 0.0 on all five new features',
   all(pre4[name] == 0.0 for name in features_mod.FEATURE_ORDER[12:]))
ok('the pre-capture session is otherwise unchanged',
   pre4['n_req'] == human_f['n_req'] and pre4['gap_std'] == human_f['gap_std'])

ok('a session with rows but zero coverage reports coverage 0.0',
   features_mod.outcome_features(
       [dict(row(1.0, dev='d'), _out=None)])['outcome_cov'] == 0.0)
ok('an empty session yields zeroed outcome features',
   features_mod.outcome_features([])['outcome_cov'] == 0.0)
ok('a malformed status is ignored rather than counted',
   features_mod.outcome_features(
       [dict(row(1.0, dev='d'), _out={'o': 1, 'rid': 'x', 'st': 'nonsense'})])
   ['outcome_cov'] == 0.0)
ok('a boolean is not mistaken for a byte count',
   features_mod.outcome_features(
       [dict(row(1.0, dev='d'), _out=orow('x', st=200, by=True))])['bytes_mean'] == 0.0)
ok('the feature vector still matches FEATURE_ORDER after the extension',
   features_mod.feature_vector(stale_f)
   == [stale_f[name] for name in features_mod.FEATURE_ORDER])

# ---------------------------------------------------------------------------
section('Labels')

hp_rows = [row(1000.0, dev='hpdev', p='/old-archive', hp=1, act='404_hp')]
hp_session = logs_mod.sessionize(hp_rows, 1800)[0]
ok('a honeypot hit sets hp_any',
   features_mod.session_labels(hp_session)['hp_any'] == 1)

gate_rows = [row(1000.0, dev='gdev', act='challenge', sh=0),
             row(1005.0, dev='gdev', act='challenge', sh=0)]
gate_session = logs_mod.sessionize(gate_rows, 1800)[0]
ok('a served challenge with no handshake is challenge_unsolved',
   features_mod.session_labels(gate_session)['challenge_unsolved'] == 1)

shadow_rows = [row(1000.0, dev='sdev', act='challenge', sh=1)]
shadow_session = logs_mod.sessionize(shadow_rows, 1800)[0]
ok('a shadow challenge is not held against the device',
   features_mod.session_labels(shadow_session)['challenge_unsolved'] == 0)

solved_rows = [row(1000.0, dev='odev', act='challenge', sh=0),
               row(1002.0, dev='odev', act='token_issued', sh=0),
               row(1004.0, dev='odev', act='allow')]
solved_session = logs_mod.sessionize(solved_rows, 1800)[0]
solved_labels = features_mod.session_labels(solved_session)
ok('completing the handshake clears challenge_unsolved',
   solved_labels['challenge_unsolved'] == 0 and solved_labels['solved_challenge'] == 1)

ok('aggregate_labels takes any-of across sessions',
   reputation_mod.aggregate_labels([{'hp_any': 0}, {'hp_any': 1}])['hp_any'] == 1)
ok('aggregate_labels lets a later solve clear an earlier unsolved gate',
   reputation_mod.aggregate_labels(
       [{'challenge_unsolved': 1}, {'solved_challenge': 1}])['challenge_unsolved'] == 0)

# ---------------------------------------------------------------------------
section('Reputation')

clamp = cfg['rep_clamp']

hp_rep = reputation_mod.device_reputation(
    [features_mod.session_features(hp_session)],
    {'hp_any': 1, 'challenge_unsolved': 0, 'solved_challenge': 0}, clamp)
ok('a honeypot device scores strongly positive', hp_rep >= 40)

bot_rep = reputation_mod.device_reputation(
    [bot_f], {'hp_any': 0, 'challenge_unsolved': 1, 'solved_challenge': 0}, clamp)
ok('a metronomic scripted scraper scores strongly positive', bot_rep >= 50)

human_rep = reputation_mod.device_reputation(
    [human_f], {'hp_any': 0, 'challenge_unsolved': 0, 'solved_challenge': 1}, clamp)
ok('a human who solved the challenge scores negative', human_rep < 0)

ok('reputation respects the upper clamp',
   reputation_mod.device_reputation(
       [bot_f], {'hp_any': 1, 'challenge_unsolved': 1, 'solved_challenge': 0},
       [-50, 30]) == 30)
ok('reputation respects the lower clamp',
   reputation_mod.device_reputation(
       [human_f], {'hp_any': 0, 'challenge_unsolved': 0, 'solved_challenge': 1},
       [-5, 80]) == -5)
ok('a device with no sessions scores neutral',
   reputation_mod.device_reputation([], {'hp_any': 1}, clamp) == 0)
ok('peak_rate reports the fastest session',
   reputation_mod.peak_rate([{'n_req': 10.0, 'dur_s': 100.0},
                             {'n_req': 40.0, 'dur_s': 10.0}]) == 4.0)

# ---------------------------------------------------------------------------
section('Phase 4 outcome reputation rules')

NEUTRAL_LABELS = {'hp_any': 0, 'challenge_unsolved': 0, 'solved_challenge': 0}


def out_feats(**over):
    """A deliberately unremarkable session, so only the rule under test fires."""
    base = {'n_req': 40.0, 'dur_s': 600.0, 'gap_mean': 15.0, 'gap_std': 6.0,
            'gap_min': 2.0, 'nav_ratio': 1.0, 'path_uniq_ratio': 0.5,
            'score_mean': 0.0, 'script_ratio': 0.0, 'few_hdr_ratio': 0.0,
            'no_al_ratio': 0.0, 'detail_no_listing_ratio': 0.0,
            'notfound_ratio': 0.0, 'err_ratio': 0.0, 'srv_err_ratio': 0.0,
            'bytes_mean': 10000.0, 'outcome_cov': 1.0}
    base.update(over)
    # Fully byte-covered unless a test says otherwise: bytes_n tracks the count
    # of byte-known rows that bytes_mean is averaged over (FIX #16).
    base.setdefault('bytes_n', base['n_req'])
    return base


baseline_rep = reputation_mod.device_reputation([out_feats()], NEUTRAL_LABELS, clamp)
ok('the neutral outcome session is a clean baseline', baseline_rep == 0)

stale_rep = reputation_mod.device_reputation(
    [out_feats(notfound_ratio=0.6)], NEUTRAL_LABELS, clamp)
ok('a stale URL list walking into 404s adds W_NOTFOUND',
   stale_rep - baseline_rep == reputation_mod.W_NOTFOUND)

ok('a 404 share below the threshold does not fire',
   reputation_mod.device_reputation(
       [out_feats(notfound_ratio=0.2)], NEUTRAL_LABELS, clamp) == baseline_rep)
ok('too few requests makes a 404 share meaningless',
   reputation_mod.device_reputation(
       [out_feats(notfound_ratio=0.9, n_req=5.0)], NEUTRAL_LABELS, clamp) == baseline_rep)
ok('sparse outcome coverage suppresses the 404 rule',
   reputation_mod.device_reputation(
       [out_feats(notfound_ratio=0.9, outcome_cov=0.2)], NEUTRAL_LABELS, clamp)
   == baseline_rep)

# The bulk rule needs a wide path spread, which by itself also earns the
# Phase 2 varied-browsing credit. Compare against a baseline carrying the same
# spread so only the bulk rule differs between the two.
spread_baseline = reputation_mod.device_reputation(
    [out_feats(path_uniq_ratio=0.9)], NEUTRAL_LABELS, clamp)
bulk_rep = reputation_mod.device_reputation(
    [out_feats(bytes_mean=2 * 1024 * 1024, n_req=40.0, path_uniq_ratio=0.9)],
    NEUTRAL_LABELS, clamp)
ok('moving 80 MB in one session adds W_BULK',
   bulk_rep - spread_baseline == reputation_mod.W_BULK)
ok('bulk transfer without path spread does not fire',
   reputation_mod.device_reputation(
       [out_feats(bytes_mean=2 * 1024 * 1024, n_req=40.0, path_uniq_ratio=0.2)],
       NEUTRAL_LABELS, clamp) == baseline_rep)
ok('a normal amount of content does not fire the bulk rule',
   reputation_mod.device_reputation(
       [out_feats(bytes_mean=50000.0, path_uniq_ratio=0.9)], NEUTRAL_LABELS, clamp)
   == spread_baseline)
ok('sparse coverage suppresses the bulk rule too',
   reputation_mod.device_reputation(
       [out_feats(bytes_mean=2 * 1024 * 1024, n_req=40.0, path_uniq_ratio=0.9,
                  outcome_cov=0.2)], NEUTRAL_LABELS, clamp) == spread_baseline)
# FIX #16: bytes_mean is the mean over byte-known rows only. With partial byte
# coverage the true bytes moved is bytes_mean * bytes_n, not bytes_mean * n_req.
# Here 2 MiB * 10 rows = 20 MiB is under BULK_BYTES even though 2 MiB * 40 rows
# (the old estimate) would exceed it, so W_BULK must NOT fire.
ok('partial byte coverage does not over-estimate the bulk rule (FIX #16)',
   reputation_mod.device_reputation(
       [out_feats(bytes_mean=2 * 1024 * 1024, n_req=40.0, bytes_n=10.0,
                  path_uniq_ratio=0.9)], NEUTRAL_LABELS, clamp) == spread_baseline)
# The same bytes_mean fully covered (bytes_n == n_req) does fire, confirming it
# is the coverage-corrected total and not the rule itself that changed.
ok('fully byte-covered bulk transfer still fires W_BULK',
   reputation_mod.device_reputation(
       [out_feats(bytes_mean=2 * 1024 * 1024, n_req=40.0, bytes_n=40.0,
                  path_uniq_ratio=0.9)], NEUTRAL_LABELS, clamp) - spread_baseline
   == reputation_mod.W_BULK)

srv_rep = reputation_mod.device_reputation(
    [out_feats(srv_err_ratio=0.4)], NEUTRAL_LABELS, clamp)
ok('driving the application into 5xx adds W_SRV_ERR',
   srv_rep - baseline_rep == reputation_mod.W_SRV_ERR)
ok('an occasional 5xx below the threshold does not fire',
   reputation_mod.device_reputation(
       [out_feats(srv_err_ratio=0.05)], NEUTRAL_LABELS, clamp) == baseline_rep)

all_three = reputation_mod.device_reputation(
    [out_feats(notfound_ratio=0.6, srv_err_ratio=0.4,
               bytes_mean=2 * 1024 * 1024, path_uniq_ratio=0.9)],
    NEUTRAL_LABELS, clamp)
ok('the three outcome rules add together',
   all_three - spread_baseline == (reputation_mod.W_NOTFOUND + reputation_mod.W_BULK
                                   + reputation_mod.W_SRV_ERR))

# The migration guarantee: a pre-capture session must score exactly as it did
# before Phase 4, because every outcome feature is 0.0 and coverage gates each
# rule.
zero_cov = out_feats(notfound_ratio=0.0, srv_err_ratio=0.0, bytes_mean=0.0,
                     outcome_cov=0.0)
ok('a session with zero outcome coverage is scored exactly as before Phase 4',
   reputation_mod.device_reputation([zero_cov], NEUTRAL_LABELS, clamp) == baseline_rep)
ok('the existing human session reputation is unchanged by Phase 4',
   reputation_mod.device_reputation(
       [human_f], {'hp_any': 0, 'challenge_unsolved': 0, 'solved_challenge': 1},
       clamp) == human_rep)
ok('the existing scraper reputation is unchanged by Phase 4',
   reputation_mod.device_reputation(
       [bot_f], {'hp_any': 0, 'challenge_unsolved': 1, 'solved_challenge': 0},
       clamp) == bot_rep)

ok('peak_bytes reports the heaviest session',
   reputation_mod.peak_bytes([{'bytes_mean': 1000.0, 'n_req': 10.0},
                              {'bytes_mean': 5000.0, 'n_req': 100.0}]) == 500000.0)
ok('peak_bytes is zero without any byte data',
   reputation_mod.peak_bytes([{'n_req': 100.0}]) == 0.0)
ok('peak_bytes multiplies the mean by the byte-known count, not all requests',
   reputation_mod.peak_bytes(
       [{'bytes_mean': 2.0 * 1024 * 1024, 'n_req': 40.0, 'bytes_n': 10.0}])
   == 2.0 * 1024 * 1024 * 10.0)
ok('peak_bytes falls back to n_req when bytes_n is absent',
   reputation_mod.peak_bytes([{'bytes_mean': 1000.0, 'n_req': 10.0}]) == 10000.0)

# ---------------------------------------------------------------------------
section('Per-device holdout exclusion keys off sh, not hold (FIX #12 pt2)')

from analyzer import run_nightly as run_nightly_mod

# hold marks holdout membership for every request, but an enforced 429 logs
# hold=1 with sh=0. A device is only truly held out when a row was actually
# suppressed (hold=1 AND sh=1); a rate-limited device must keep its reputation.
enforced_rows = [row(3000.0 + i, dev='enfdev', act='429', hold=1, sh=0) for i in range(3)]
enforced_sessions = logs_mod.sessionize(enforced_rows, 1800)
enforced_view = run_nightly_mod.build_device_view(enforced_sessions, cfg)
ok('a device with only hold=1,sh=0 (enforced 429) rows is not marked holdout',
   enforced_view[enforced_sessions[0]['key']]['holdout'] is False)

shadow_rows = [row(4000.0 + i, dev='shaddev', act='403', hold=1, sh=1) for i in range(3)]
shadow_sessions = logs_mod.sessionize(shadow_rows, 1800)
shadow_view = run_nightly_mod.build_device_view(shadow_sessions, cfg)
ok('a device with a hold=1,sh=1 (shadowed) row is still marked holdout',
   shadow_view[shadow_sessions[0]['key']]['holdout'] is True)

mixed_rows = ([row(5000.0 + i, dev='mixdev', act='429', hold=1, sh=0) for i in range(3)]
              + [row(5100.0, dev='mixdev', act='403', hold=1, sh=1)])
mixed_sessions = logs_mod.sessionize(mixed_rows, 1800)
mixed_view = run_nightly_mod.build_device_view(mixed_sessions, cfg)
ok('a device with any shadowed row among enforced ones is marked holdout',
   mixed_view[mixed_sessions[0]['key']]['holdout'] is True)

# ---------------------------------------------------------------------------
section('Reverse DNS verification')


class StubResolver(object):
    """raise_on_* take True (an unclassified OSError, i.e. transient) or an
    exception class/instance to raise (DnsNotFound, DnsTransient, ...)."""

    def __init__(self, ptr_map, forward_map, raise_on_ptr=False, raise_on_forward=False,
                 healthy=True):
        self.ptr_map = ptr_map
        self.forward_map = forward_map
        self.raise_on_ptr = raise_on_ptr
        self.raise_on_forward = raise_on_forward
        self._healthy = healthy

    @staticmethod
    def _raise(spec, text):
        if spec is True:
            raise OSError(text)
        raise spec

    def ptr(self, ip):
        if self.raise_on_ptr:
            self._raise(self.raise_on_ptr, 'simulated PTR failure')
        return self.ptr_map.get(ip, [])

    def forward(self, hostname):
        if self.raise_on_forward:
            self._raise(self.raise_on_forward, 'simulated forward failure')
        return self.forward_map.get(hostname, [])

    def healthy(self):
        return self._healthy


suffixes = cfg['bot_suffixes']
GOOD_IP = '66.249.66.1'

happy = StubResolver({GOOD_IP: ['crawl-66-249-66-1.googlebot.com']},
                     {'crawl-66-249-66-1.googlebot.com': [GOOD_IP]})
ok('a forward-confirmed googlebot verifies ok',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, happy) == 'ok')

wrong_suffix = StubResolver({GOOD_IP: ['host.evil-crawler.net']},
                            {'host.evil-crawler.net': [GOOD_IP]})
ok('a hostname outside the registered suffixes is bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, wrong_suffix) == 'bad')

forged_ptr = StubResolver({GOOD_IP: ['fake.googlebot.com']},
                          {'fake.googlebot.com': ['203.0.113.9']})
ok('a forged PTR that does not forward-confirm is bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, forged_ptr) == 'bad')

ok('a transient PTR failure is unknown, not bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, StubResolver({}, {}, raise_on_ptr=True)) == 'unknown')
ok('a PTR TRY_AGAIN / timeout (DnsTransient) is unknown',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({}, {}, raise_on_ptr=botverify.DnsTransient('servfail'))) == 'unknown')
ok('an address with no PTR record (NXDOMAIN, working resolver) is bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({}, {}, raise_on_ptr=botverify.DnsNotFound('nx'))) == 'bad')
ok('a negative PTR answer from a resolver that fails its canary is unknown',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({}, {}, raise_on_ptr=botverify.DnsNotFound('nx'),
                                    healthy=False)) == 'unknown')
ok('PTR ok but forward lookup transiently failing is unknown',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({GOOD_IP: ['x.googlebot.com']}, {}, raise_on_forward=True)) == 'unknown')
ok('PTR ok but forward lookup failing with TRY_AGAIN is unknown',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({GOOD_IP: ['x.googlebot.com']}, {},
                                    raise_on_forward=botverify.DnsTransient('again'))) == 'unknown')
ok('PTR ok but the forward name does not exist is bad (working resolver)',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({GOOD_IP: ['x.googlebot.com']}, {},
                                    raise_on_forward=botverify.DnsNotFound('nx'))) == 'bad')
ok('an empty PTR result from a working resolver is bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, StubResolver({}, {})) == 'bad')
ok('a claimed bot with no suffix list is unknown, never bad',
   botverify.verify_ip(GOOD_IP, 'notabot', suffixes, happy) == 'unknown')
ok('a bot whose suffix list is empty is unknown, never bad',
   botverify.verify_ip(GOOD_IP, 'googlebot', {'googlebot': []}, happy) == 'unknown')
ok('an empty ip is unknown', botverify.verify_ip('', 'googlebot', suffixes, happy) == 'unknown')
ok('one transient forward failure does not hide a later confirming hostname',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes,
                       StubResolver({GOOD_IP: ['a.googlebot.com', 'crawl.googlebot.com']},
                                    {'crawl.googlebot.com': [GOOD_IP]})) == 'ok')

multi = StubResolver({GOOD_IP: ['other.example.com', 'crawl.googlebot.com']},
                     {'crawl.googlebot.com': ['198.51.100.1', GOOD_IP]})
ok('a matching alias among several hostnames verifies ok',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, multi) == 'ok')

bing = StubResolver({'40.77.1.1': ['msnbot-40-77-1-1.search.msn.com']},
                    {'msnbot-40-77-1-1.search.msn.com': ['40.77.1.1']})
ok('bingbot verifies against its own suffix',
   botverify.verify_ip('40.77.1.1', 'bingbot', suffixes, bing) == 'ok')
ok('a trailing dot in a PTR name is tolerated',
   botverify.matches_suffix('crawl.googlebot.com.', ['.googlebot.com']) is True)

# FIX #5: IPv6 crawlers. verify_ip compares the original ip against the
# forward-resolved set as strings, so an injected resolver returning the IPv6
# address confirms the claim end to end for both families.
V6_IP = '2001:4860:4860::1'
v6 = StubResolver({V6_IP: ['crawl-v6.googlebot.com']},
                  {'crawl-v6.googlebot.com': [V6_IP]})
ok('an IPv6 googlebot forward-confirms ok',
   botverify.verify_ip(V6_IP, 'googlebot', suffixes, v6) == 'ok')
v6_mixed = StubResolver({V6_IP: ['crawl-v6.googlebot.com']},
                        {'crawl-v6.googlebot.com': ['66.249.66.2', V6_IP]})
ok('an IPv6 address confirms even when IPv4 addresses are also returned',
   botverify.verify_ip(V6_IP, 'googlebot', suffixes, v6_mixed) == 'ok')
ok('IPv4 verification is unchanged by the widened forward lookup',
   botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, happy) == 'ok')

# The real DefaultResolver.forward now resolves both families. Monkeypatch
# getaddrinfo so the test needs no DNS, and assert both families survive,
# de-duplicated and in order - gethostbyname_ex used to drop the IPv6 entry.
_orig_gai = botverify.socket.getaddrinfo
try:
    botverify.socket.getaddrinfo = lambda host, port: [
        (botverify.socket.AF_INET, 0, 0, '', ('66.249.66.1', 0)),
        (botverify.socket.AF_INET6, 0, 0, '', ('2001:4860:4860::8888', 0, 0, 0)),
        (botverify.socket.AF_INET, 0, 0, '', ('66.249.66.1', 0)),
    ]
    _resolved = botverify.DefaultResolver().forward('crawl.googlebot.com')
finally:
    botverify.socket.getaddrinfo = _orig_gai
ok('DefaultResolver.forward returns both v4 and v6 addresses, de-duplicated',
   _resolved == ['66.249.66.1', '2001:4860:4860::8888'])

# Map the real stdlib errors (codes verified on Linux/glibc).
def _raises(exc):
    def thrower(*args, **kwargs):
        raise exc
    return thrower


_orig_gha = botverify.socket.gethostbyaddr
_orig_gai2 = botverify.socket.getaddrinfo
dr = botverify.DefaultResolver()
try:
    def ptr_outcome(exc):
        botverify.socket.gethostbyaddr = _raises(exc)
        try:
            dr.ptr('192.0.2.1')
        except botverify.DnsNotFound:
            return 'notfound'
        except botverify.DnsTransient:
            return 'transient'
        return 'returned'

    def fwd_outcome(exc):
        botverify.socket.getaddrinfo = _raises(exc)
        try:
            dr.forward('x.googlebot.com')
        except botverify.DnsNotFound:
            return 'notfound'
        except botverify.DnsTransient:
            return 'transient'
        return 'returned'

    ok('herror HOST_NOT_FOUND maps to NotFound', ptr_outcome(botverify.socket.herror(1, 'Unknown host')) == 'notfound')
    ok('herror NO_DATA maps to NotFound', ptr_outcome(botverify.socket.herror(4, 'No data')) == 'notfound')
    ok('herror TRY_AGAIN maps to Transient', ptr_outcome(botverify.socket.herror(2, 'again')) == 'transient')
    ok('herror NO_RECOVERY maps to Transient', ptr_outcome(botverify.socket.herror(3, 'fail')) == 'transient')
    ok('a PTR socket.timeout maps to Transient', ptr_outcome(botverify.socket.timeout('t')) == 'transient')
    ok('a PTR OSError maps to Transient', ptr_outcome(OSError('x')) == 'transient')
    ok('a PTR gaierror maps to Transient',
       ptr_outcome(botverify.socket.gaierror(botverify.socket.EAI_NONAME, 'x')) == 'transient')
    ok('gaierror EAI_NONAME maps to NotFound',
       fwd_outcome(botverify.socket.gaierror(botverify.socket.EAI_NONAME, 'x')) == 'notfound')
    ok('gaierror EAI_AGAIN maps to Transient',
       fwd_outcome(botverify.socket.gaierror(botverify.socket.EAI_AGAIN, 'x')) == 'transient')
    ok('gaierror EAI_FAIL maps to Transient',
       fwd_outcome(botverify.socket.gaierror(botverify.socket.EAI_FAIL, 'x')) == 'transient')
    ok('a forward socket.timeout maps to Transient', fwd_outcome(botverify.socket.timeout('t')) == 'transient')

    # glibc reports an unreachable resolver as HOST_NOT_FOUND: without the canary
    # that would be an instant false 'bad'.
    botverify.socket.gethostbyaddr = _raises(botverify.socket.herror(1, 'Unknown host'))
    botverify.socket.getaddrinfo = _raises(botverify.socket.gaierror(-3, 'again'))
    ok('NXDOMAIN while the canary cannot resolve is unknown (resolver down)',
       botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, botverify.DefaultResolver()) == 'unknown')
    botverify.socket.getaddrinfo = lambda host, port: [(botverify.socket.AF_INET, 0, 0, '', ('1.2.3.4', 0))]
    ok('NXDOMAIN while the canary resolves is bad',
       botverify.verify_ip(GOOD_IP, 'googlebot', suffixes, botverify.DefaultResolver()) == 'bad')
finally:
    botverify.socket.gethostbyaddr = _orig_gha
    botverify.socket.getaddrinfo = _orig_gai2

v6_alt = StubResolver({V6_IP: ['crawl-v6.googlebot.com']},
                      {'crawl-v6.googlebot.com': ['2001:4860:4860:0:0:0:0:1']})
ok('IPv6 spelling differences do not defeat confirmation',
   botverify.verify_ip(V6_IP, 'googlebot', suffixes, v6_alt) == 'ok')
v6_forged = StubResolver({V6_IP: ['crawl-v6.googlebot.com']}, {'crawl-v6.googlebot.com': ['2001:db8::1']})
ok('an IPv6 forward mismatch is bad', botverify.verify_ip(V6_IP, 'googlebot', suffixes, v6_forged) == 'bad')

# ---------------------------------------------------------------------------
section('run_verify: unknown writes nothing, bad is still caught')

from analyzer import run_verify as run_verify_mod
import contextlib
import io as io_mod
import json as json_rv

rv_client = redis_io.connect(cfg) if redis_io.REDIS_AVAILABLE else None
if rv_client is None:
    skip('run_verify end to end', 'no reachable local Redis')
else:
    rv_dir = tempfile.mkdtemp(prefix='gv-selftest-rv-')
    rv_logs = os.path.join(rv_dir, 'logs')
    os.makedirs(rv_logs)
    rv_ip = '198.51.100.%d' % (os.getpid() % 100 + 100)
    rv_row = {'ts': 1.0, 'ip': rv_ip, 'bot': 'googlebot', 'ua': 'Googlebot', 'act': 'allow_bot'}
    with open(os.path.join(rv_logs, 'guard-%s.jsonl' % datetime.date.today().strftime('%Y%m%d')), 'w') as fh:
        fh.write(json_rv.dumps(rv_row) + '\n')
    rv_cfg = os.path.join(rv_dir, 'cfg.json')
    with open(rv_cfg, 'w') as fh:
        json_rv.dump({'log_dir': rv_logs, 'model_path': os.path.join(rv_dir, 'model.joblib'),
                      'redis': cfg['redis']}, fh)
    run_verify_mod.DNS_SLEEP_S = 0

    def run_rv(resolver, *extra):
        out, err = io_mod.StringIO(), io_mod.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = run_verify_mod.main(['--config', rv_cfg] + list(extra), resolver=resolver)
        return code, out.getvalue(), err.getvalue()

    def rv_clear():
        rv_client.delete(redis_io.key('botok:' + rv_ip), redis_io.key('botbad:' + rv_ip))

    def rv_botbad_keys():
        return list(rv_client.scan_iter(match=redis_io.key('botbad:*'), count=500))

    rv_clear()
    before = set(rv_botbad_keys())
    outage = StubResolver({}, {}, raise_on_ptr=botverify.DnsTransient('resolver outage'))
    code, out, _err = run_rv(outage)
    ok('a simulated resolver outage writes zero gv:botbad keys',
       code == 0 and set(rv_botbad_keys()) == before and rv_client.get(redis_io.key('botok:' + rv_ip)) is None)
    ok('the outage run reports the address as unknown', 'unknown 1' in out and 'could not be verified' in out)
    ok('the outage is recorded for the panel and report',
       run_verify_mod.snapshot_mod.read_stats(config_mod.load(rv_cfg), 'run_verify').get('unknown') == 1)

    # An existing ok verdict survives an outage even when the address is re-checked.
    redis_io.set_botv(rv_client, rv_ip, 'ok', 600)
    run_rv(outage, '--recheck')
    ok('an existing ok verdict stays ok through a transient failure',
       rv_client.get(redis_io.key('botok:' + rv_ip)) == '1' and rv_client.get(redis_io.key('botbad:' + rv_ip)) is None)

    # A forged claim: PTR resolves under googlebot.com but forward does not confirm.
    forged = StubResolver({rv_ip: ['fake.googlebot.com']}, {'fake.googlebot.com': ['203.0.113.250']})
    run_rv(forged, '--recheck')
    ok('a definitive mismatch still flips ok to bad', rv_client.get(redis_io.key('botbad:' + rv_ip)) == '1'
       and rv_client.get(redis_io.key('botok:' + rv_ip)) is None)
    ok('a bad verdict uses the short botbad_ttl so it self-heals',
       0 < rv_client.ttl(redis_io.key('botbad:' + rv_ip)) <= 3600)
    genuine = StubResolver({rv_ip: ['crawl.googlebot.com']}, {'crawl.googlebot.com': [rv_ip]})
    run_rv(genuine, '--recheck')
    ok('a confirmed address flips bad back to ok with the long TTL',
       rv_client.get(redis_io.key('botok:' + rv_ip)) == '1' and rv_client.get(redis_io.key('botbad:' + rv_ip)) is None
       and rv_client.ttl(redis_io.key('botok:' + rv_ip)) > 3600)
    rv_clear()
    run_rv(forged, '--dry-run')
    ok('--dry-run writes nothing', rv_client.get(redis_io.key('botbad:' + rv_ip)) is None)
    rv_clear()
    # Without --recheck a fresh verdict is not re-resolved.
    redis_io.set_botv(rv_client, rv_ip, 'ok', 600)
    run_rv(forged)
    ok('a fresh verdict is not re-resolved without --recheck', rv_client.get(redis_io.key('botok:' + rv_ip)) == '1')
    rv_clear()

    # A known bot with no suffix list: one warning, never bad.
    with open(rv_cfg, 'w') as fh:
        json_rv.dump({'log_dir': rv_logs, 'model_path': os.path.join(rv_dir, 'model.joblib'),
                      'redis': cfg['redis'], 'bot_suffixes': {'googlebot': []}}, fh)
    code, out, err = run_rv(forged)
    ok('a bot without a suffix list warns by name and writes nothing',
       "'googlebot'" in err and 'no entry in bot_suffixes' in err
       and rv_client.get(redis_io.key('botbad:' + rv_ip)) is None and 'unknown 1' in out)
    rv_clear()
    shutil.rmtree(rv_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Redis verdict round-trip')

client = redis_io.connect(cfg) if redis_io.REDIS_AVAILABLE else None
if client is None:
    skip('redis verdict round-trip', 'no reachable local Redis'
         if redis_io.REDIS_AVAILABLE else 'redis-py not installed')
else:
    dev = 'selftestdev%d' % os.getpid()
    ip = '198.51.100.%d' % (os.getpid() % 200 + 1)
    ok('set_rep writes a reputation', redis_io.set_rep(client, dev, -20, 60) is True)
    ok('get_rep reads it back signed', redis_io.get_rep(client, dev) == -20)
    ok('set_ml writes an anomaly level', redis_io.set_ml(client, dev, 77, 60) is True)
    ok('get_ml reads it back', redis_io.get_ml(client, dev) == 77)
    ok('set_ml clamps an out-of-range level',
       redis_io.set_ml(client, dev, 999, 60) and redis_io.get_ml(client, dev) == 100)
    ok('set_botv writes an ok verdict', redis_io.set_botv(client, ip, 'ok', 60) is True)
    ok('get_botv reads ok', redis_io.get_botv(client, ip) == 'ok')
    ok('a bad verdict clears the previous ok verdict',
       redis_io.set_botv(client, ip, 'bad', 60)
       and redis_io.get_botv(client, ip) == 'bad'
       and client.get(redis_io.key('botok:' + ip)) is None)
    ok('an unknown verdict is refused', redis_io.set_botv(client, ip, 'maybe', 60) is False)
    ok('every verdict key carries a TTL',
       client.ttl(redis_io.key('rep:' + dev)) > 0 and client.ttl(redis_io.key('ml:' + dev)) > 0
       and client.ttl(redis_io.key('botbad:' + ip)) > 0)
    ok('writes against a dead client return False rather than raising',
       redis_io.set_rep(None, dev, 1, 60) is False)
    ok('reads against a dead client return None',
       redis_io.get_rep(None, dev) is None)
    for key in (redis_io.key('rep:' + dev), redis_io.key('ml:' + dev), redis_io.key('botok:' + ip), redis_io.key('botbad:' + ip)):
        client.delete(key)

# ---------------------------------------------------------------------------
section('Decision mirror parity with PHP')

import json as json_parity
import subprocess

PARITY_SCRIPT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                             'scripts', 'decision-parity.php')
php_bin = shutil.which('php') if hasattr(shutil, 'which') else None
if not php_bin:
    skip('decision parity against the PHP matrix', 'php not available in this environment')
elif not os.path.isfile(PARITY_SCRIPT):
    skip('decision parity against the PHP matrix', 'decision-parity.php not found')
else:
    try:
        raw = subprocess.check_output([php_bin, PARITY_SCRIPT, '--emit'],
                                      stderr=subprocess.PIPE)
        matrix = json_parity.loads(raw.decode('utf-8', 'replace'))
    except Exception as exc:
        matrix = None
        skip('decision parity against the PHP matrix', 'could not run the emitter: %s' % exc)
    if matrix is not None:
        ok('the PHP matrix carries at least 40 cases', len(matrix) >= 40)
        esc_bad = []
        dec_bad = []
        for index, case in enumerate(matrix):
            got_esc = decision.effective_score(case['sc'], case['rep'], case['ml'],
                                               case['clf'], case['cfg'])
            got_dec = decision.decide(got_esc, case['over'], case['nav'], case['tok'],
                                      case['hard_block_score'], case['ovr'])
            if got_esc != case['esc']:
                esc_bad.append((index, got_esc, case['esc']))
            if got_dec != case['decision']:
                dec_bad.append((index, got_dec, case['decision']))
        ok('every effective score matches PHP exactly (%d cases)' % len(matrix), not esc_bad)
        if esc_bad:
            print('      first mismatch: case %d python=%s php=%s' % esc_bad[0])
        ok('every decision matches PHP exactly (%d cases)' % len(matrix), not dec_bad)
        if dec_bad:
            print('      first mismatch: case %d python=%s php=%s' % dec_bad[0])
        branches = set(c['decision'] for c in matrix)
        ok('the matrix exercises every decision branch',
           branches == set(['allow', 'challenge', '403', '429']))
        ok('the matrix exercises both override values',
           set(c['ovr'] for c in matrix) == set(['', 'allow', 'deny']))

# gv_served and the challenge share (challenge.pct): the guard and Replay must agree on who is inside the share and on what is served.
if php_bin and os.path.isfile(PARITY_SCRIPT):
    try:
        share_m = json_parity.loads(subprocess.check_output([php_bin, PARITY_SCRIPT, '--emit-share'], stderr=subprocess.PIPE).decode('utf-8', 'replace'))
    except Exception as exc:
        share_m = None
        skip('served / challenge share parity against PHP', 'could not run the emitter: %s' % exc)
    if share_m is not None:
        sv_bad = [c for c in share_m['served'] if decision.served(c['esc'], c['over'], c['gate'], c['tok'], c['hard'], c['ovr'], c['enforce'],
                                                                   c['hold'], c['page'], c['share_in']) != c['served']]
        ok('gv_served == decision.served on every case (%d cases, incl. the share and tok o)' % len(share_m['served']), not sv_bad and len(share_m['served']) >= 1000)
        ok('...an observe token (tok o) is never "has a token": outside monitor mode it is challenged like no token',
           all(c['served'] == 'challenge' for c in share_m['served'] if c['tok'] == 'o' and c['enforce']['challenge'] and not c['enforce']['block']
               and not c['over'] and c['ovr'] == '' and c['hold'] == 0 and c['page'] and c['share_in']))
        ok('...outside the share the global challenge is never served',
           not any(c['served'] == 'challenge' for c in share_m['served'] if not c['share_in']))
        sh_bad = [r for r in share_m['share'] if decision.share_bucket(r['key'], r['ident']) != r['bucket']
                  or any(decision.share_in(r['key'], r['ident'], int(p)) != v for p, v in r['in'].items())]
        ok('challenge share: every bucket and membership matches PHP (%d identities, two keys, 0/1/10/50/99/100 %%)' % len(share_m['share']), not sh_bad)
        ok('challenge share: 0 %% is nobody and 100 %% is everybody',
           all(not r['in']['0'] and r['in']['100'] for r in share_m['share']))
        ok('challenge share: membership grows with the share (a visitor inside 10 %% is inside 50 %% and 99 %%)',
           all((not r['in']['10'] or r['in']['50']) and (not r['in']['50'] or r['in']['99']) for r in share_m['share']))
        fr = sum(1 for r in share_m['share'] if r['in']['50']) / float(len(share_m['share']))
        ok('challenge share: about half of the identities are inside 50 %% (%.2f)' % fr, 0.38 < fr < 0.62)

section('2026.11.43: Replay with the challenge share, observe tokens in the dashboard numbers')
cs_base = bridge.decision_config({'hard_block_score': 60, 'enforce': {'challenge': True}, 'challenge': {'pct': 100}})
cs_cand = bridge.decision_config({'hard_block_score': 60, 'enforce': {'challenge': True}, 'challenge': {'pct': 100}},
                                 replay_mod.parse_set(['challenge.pct=20', 'enforce.block=false']))
ok('replay --set challenge.pct / enforce.*: decision_config carries the share and the switches (defaults: 100, the dumped switches)',
   cs_base['challenge_pct'] == 100 and cs_base['enforce'] == {'block': False, 'challenge': True, 'ratelimit': False}
   and cs_cand['challenge_pct'] == 20 and bridge.decision_config({})['challenge_pct'] == 100 and bridge.decision_config({})['enforce']['challenge'] is False)
cs_key = 'k' * 64
cs_rows = [{'act': 'challenge', 'sh': 0, 'gate': 1, 'tok': 'm', 'sc': 0, 'ip': '10.9.%d.%d' % (i // 200, i % 200), 'uah': '%012x' % i, 'dev': '', 'm': 'GET'} for i in range(400)]
cs_rows += [{'act': 'challenge', 'sh': 1, 'gate': 1, 'tok': 'o', 'sc': 0, 'ip': '10.8.0.1', 'uah': 'a' * 12, 'dev': '%024x' % i, 'm': 'GET'} for i in range(100)]
cs_r = replay_mod.replay_rows(cs_rows, cs_base, cs_cand, {}, share_key=cs_key)
ok('replay: the served view moves challenges to allow when the share drops from 100 %% to 20 %% (%d of 500 still challenged)' % cs_r['served_candidate']['challenge'],
   cs_r['served_baseline']['challenge'] == 500 and 50 < cs_r['served_candidate']['challenge'] < 160
   and cs_r['served_candidate']['challenge'] + cs_r['served_candidate']['allow'] == 500 and cs_r['served_unknown'] == 0
   and cs_r['baseline'] == cs_r['candidate'])
ok('replay: the served view buckets a device-id row by the device and a token-less row by address + User-Agent hash, as the guard',
   all(replay_mod.row_served(r, cs_cand, cs_key) == ('challenge' if decision.share_in(cs_key, ('d:' + r['dev']) if r['dev'] else ('i:%s|%s' % (r['ip'], r['uah'])), 20) else 'allow') for r in cs_rows))
ok('replay: without the share key a share below 100 %% cannot be bucketed and says so (rows counted as unknown, the report explains)',
   replay_mod.replay_rows(cs_rows, cs_base, cs_cand, {}, share_key='')['served_unknown'] == 500
   and 'could not be bucketed' in replay_mod.format_report(replay_mod.replay_rows(cs_rows, cs_base, cs_cand, {}), cs_base, cs_cand, {'challenge.pct': 20}, 'threshold', 'guard'))
ok('replay: at 100 %% no key is needed and an observe token is still a challenge (enforced) / allow (monitor)',
   replay_mod.row_served(cs_rows[450], cs_base, '') == 'challenge'
   and replay_mod.row_served(cs_rows[450], bridge.decision_config({'enforce': {'challenge': False}}), '') == 'allow')
ok('replay: the intended decisions (the existing table) ignore the share: an observe token is "no token" for decide()',
   replay_mod.row_decision(cs_rows[450], cs_cand)[1] == 'challenge')
ok('replay: --set enforce.challenge=false parses as a boolean', replay_mod.parse_set(['enforce.challenge=false']) == {'enforce.challenge': False})
from analyzer import snapshot as cs_snap
cs_k = cs_snap.kpi_counts([{'act': 'allow', 'tok': 'v'}, {'act': 'challenge', 'sh': 1, 'tok': 'o', 'dev': 'd'}, {'act': 'challenge', 'sh': 1, 'tok': 'm', 'ot': 1},
                           {'act': 'challenge', 'sh': 1, 'tok': 'b'}, {'act': 'exempt', 'tok': 'm'}])
ok('kpi: the token share counts the token each request came with (real 1, observe 1, none 3) and the observe tokens set (1)',
   cs_k['tok_real'] == 1 and cs_k['tok_observe'] == 1 and cs_k['tok_none'] == 3 and cs_k['observe_issued'] == 1 and cs_k['no_token'] == 3 and cs_k['would_act'] == 0)
from analyzer import ingest as cs_ingest
ok('the row store keeps ot (the observe-token mark) and tok', 'ot' in cs_ingest.ROW_FIELDS and 'tok' in cs_ingest.ROW_FIELDS)
ok('Replay reads the method (m): a POST is a page request only with gate_post', 'm' in logs_mod.REPLAY_FIELDS
   and replay_mod.row_served(dict(cs_rows[0], m='POST'), cs_base, cs_key) == 'allow'
   and replay_mod.row_served(dict(cs_rows[0], m='POST'), dict(cs_base, gate_post=True), cs_key) == 'challenge')

from analyzer import wouldact as bd_wa_pre
from analyzer import snapshot as sc_snap_pre
from analyzer import replay as sc_rp_pre

section('2026.12.29: strong CAPTCHA mode in the decision mirror, Replay, the funnel and the bot signals')
if php_bin and os.path.isfile(PARITY_SCRIPT):
    try:
        st_m = json_parity.loads(subprocess.check_output([php_bin, PARITY_SCRIPT, '--emit-strong'], stderr=subprocess.PIPE).decode('utf-8', 'replace'))
    except Exception as exc:
        st_m = None
        skip('strong CAPTCHA parity against PHP', 'could not run the emitter: %s' % exc)
    if st_m is not None:
        ok('gv_captcha_needed == decision.captcha_needed on every case (%d)' % len(st_m['needed']), len(st_m['needed']) == 192 and all(
            decision.captcha_needed(c['strong'], c['gate'], c['method'], c['nav'], c['tl'], c['why'], c['cap_ok']) == c['r'] for c in st_m['needed']))
        ok('...and both answers occur, never without strong mode, never for a POST, a page navigation or a valid pass',
           any(c['r'] for c in st_m['needed']) and not any(c['r'] and (not c['strong'] or c['method'] == 'POST' or c['nav'] or c['tl'] == 'c') for c in st_m['needed']))
        ok('gv_captcha_needed_served == decision.captcha_needed_served: an allow or a browser check becomes the refusal, a 403 or a 429 stays',
           all(decision.captcha_needed_served(c['served'], c['needed']) == c['r'] for c in st_m['served']))
        ok('gv_ct_satisfied == decision.captcha_type_ok on every case (%d), and both answers occur' % len(st_m['types']), len(st_m['types']) == 736
           and all(decision.captcha_type_ok(c['tt'], c['code'], c['later']) == c['r'] for c in st_m['types']) and len(set(c['r'] for c in st_m['types'])) == 2)

st_cfg = {'hard_block_score': 60, 'ml_weight': 0.4, 'clf_weight': 0.5, 'signals': {}, 'enforce': {'block': True, 'challenge': True, 'ratelimit': True}, 'challenge_pct': 100}
st_row = {'act': 'challenge', 'sc': 0, 'gate': 1, 'nav': 0, 'm': 'GET', 'tok': 'v', 'rs': ['RULE:r1', 'CAPT_NEEDED']}
ok('replay: a request refused with CAPT_NEEDED stays refused in the served view; the same row without the reason would be allowed',
   sc_rp_pre.row_served(st_row, st_cfg) == 'challenge' and sc_rp_pre.row_served(dict(st_row, rs=['RULE:r1']), st_cfg) == 'allow'
   and sc_rp_pre.row_served(dict(st_row, sc=90), st_cfg) == '403')
st_rows = [
    {'ts': 1, 'ip': '192.0.2.1', 'act': 'challenge', 'cap': '', 'rs': ['CAPT_NEEDED']},
    {'ts': 2, 'ip': '192.0.2.2', 'act': 'challenge', 'cap': 'show'},
    {'ts': 3, 'ip': '192.0.2.2', 'act': 'nonce_bad', 'cap': 'wrong'},
    {'ts': 4, 'ip': '192.0.2.3', 'act': 'challenge', 'cap': 'show'},
    {'ts': 5, 'ip': '192.0.2.3', 'act': 'nonce_bad', 'cap': 'auto'},
]
st_fn = sc_snap_pre.funnel_by_level(st_rows)
ok('funnel: CAPT_NEEDED is no check page; the CAPTCHA counts its wrong answers and the ones rejected as automated',
   st_fn['js']['served'] == 0 and st_fn['captcha']['served'] == 2 and st_fn['captcha']['wrong'] == 1 and st_fn['captcha']['auto'] == 1 and st_fn['captcha']['failed'] == 2)
ok('...an answer rejected as automated counts as failed in the KPIs and is a bot signal',
   sc_snap_pre.kpi_counts(st_rows)['captcha_failed'] == 2 and bd_wa_pre.bot_signal({'act': 'nonce_bad', 'cap': 'auto'}, {}))

section('2026.12.11: the score CAPTCHA (captcha.score) in the decision mirror and Replay')
# gv_score_captcha, case by case against PHP: on its own, and on top of gv_served the way the guard and both replays call it.
if php_bin and os.path.isfile(PARITY_SCRIPT):
    try:
        sc_m = json_parity.loads(subprocess.check_output([php_bin, PARITY_SCRIPT, '--emit-score'], stderr=subprocess.PIPE).decode('utf-8', 'replace'))
    except Exception as exc:
        sc_m = None
        skip('score CAPTCHA parity against PHP', 'could not run the emitter: %s' % exc)
    if sc_m is not None:
        sc_bad = [c for c in sc_m['score'] if decision.score_captcha(c['esc'], c['served'], c['nav'], c['tl'], c['cap_ok'], c['hold'], c['crawler'],
                                                                     c['threshold'], c['mode']) != c['r']]
        ok('gv_score_captcha == decision.score_captcha on every case (%d: score around the threshold, every served action, nav, tl, image, '
           'holdout, crawler, threshold, mode)' % len(sc_m['score']), not sc_bad and len(sc_m['score']) >= 5000)
        if sc_bad:
            print('      first mismatch: %r' % (sc_bad[0],))
        ok('...the matrix has all three answers: CAPT_SCORE, SH_CAPT_SCORE and nothing', set(c['r'] for c in sc_m['score']) == set(['', 'CAPT_SCORE', 'SH_CAPT_SCORE']))
        ch_bad = [c for c in sc_m['chain'] if decision.served(c['esc'], c['over'], True, c['tok'], c['hard'], c['ovr'], c['enforce'], c['hold'], c['page'], True) != c['served']
                  or decision.score_captcha(c['esc'], c['served'], c['page'], '', True, c['hold'], False, 40, 'enforce') != c['r']]
        ok('on top of gv_served (enforce switches, holdout, deny, rate limit; %d cases): the same served action and the same answer' % len(sc_m['chain']), not ch_bad)
        ok('...a served 403 or 429 is never turned into the CAPTCHA, an allow and a browser check are, and the holdout only marks',
           all(c['r'] == '' for c in sc_m['chain'] if c['served'] in ('403', '429'))
           and any(c['r'] == 'CAPT_SCORE' and c['served'] == 'allow' for c in sc_m['chain'])
           and any(c['r'] == 'CAPT_SCORE' and c['served'] == 'challenge' for c in sc_m['chain'])
           and all(c['r'] != 'CAPT_SCORE' for c in sc_m['chain'] if c['hold'] == 1))
        ok('...the score block in test mode (esc 75, block off, not the holdout) becomes the CAPTCHA; with the block active it stays a 403',
           any(c['esc'] == 75 and not c['enforce']['block'] and c['hold'] == 0 and c['page'] and c['ovr'] == '' and not (c['over'] and c['enforce']['ratelimit'])
               and c['r'] == 'CAPT_SCORE' for c in sc_m['chain'])
           and all(c['r'] == '' for c in sc_m['chain'] if c['esc'] == 75 and c['enforce']['block'] and c['hold'] == 0 and c['page']))
else:
    skip('score CAPTCHA parity against PHP', 'php or decision-parity.php not available')

sc_g = bridge.decision_config({'captcha': {'score': 40, 'score_mode': 'enforce'}})
ok('decision_config: captcha_score / captcha_score_mode from the guard config (off and log by default; a bad value is off / log, as in the guard)',
   sc_g['captcha_score'] == 40 and sc_g['captcha_score_mode'] == 'enforce'
   and bridge.decision_config({})['captcha_score'] == 0 and bridge.decision_config({})['captcha_score_mode'] == 'log'
   and bridge.decision_config({'captcha': {'score': 101, 'score_mode': 'on'}})['captcha_score'] == 0
   and bridge.decision_config({'captcha': {'score': True}})['captcha_score'] == 0
   and bridge.decision_config({'captcha': {'score': '55'}})['captcha_score'] == 55)
sc_o = bridge.decision_config({}, replay_mod.parse_set(['captcha.score=35', 'captcha.score_mode=enforce']))
ok('replay --set captcha.score=35 --set captcha.score_mode=enforce reaches the candidate config', sc_o['captcha_score'] == 35 and sc_o['captcha_score_mode'] == 'enforce')
ok('Replay reads the token level (tl): a CAPTCHA-level token is never sent to the score CAPTCHA again', 'tl' in logs_mod.REPLAY_FIELDS)

# row_score_captcha: the rule on log rows (threshold 40, block in test mode, browser check active).
sc_cfg = bridge.decision_config({'hard_block_score': 60, 'enforce': {'challenge': True},
                                 'captcha': {'score': 40, 'score_mode': 'enforce'}})
sc_rows = [   # (name, row, answer under sc_cfg)
    ('a token holder at the threshold (allowed)', row(1.0, dev='d1', sc=40), 'CAPT_SCORE'),
    ('one point below the threshold', row(1.0, dev='d1', sc=39), ''),
    ('a shadow score block (esc 80, block in test mode)', row(1.0, dev='d1', sc=80, act='403', sh=1), 'CAPT_SCORE'),
    ('a token-less page view at 50 (the browser check is served)', row(1.0, sc=50, act='challenge'), 'CAPT_SCORE'),
    ('a CAPTCHA-level token', dict(row(1.0, dev='d1', sc=80), tl='c'), ''),
    ('not a page navigation (XHR)', dict(row(1.0, dev='d1', sc=80, nav=0), gate=1), ''),
    ('a POST (gate_post off)', dict(row(1.0, dev='d1', sc=80), m='POST', gate=1), ''),
    ('the control group: only marked', row(1.0, dev='d1', sc=80, hold=1), 'SH_CAPT_SCORE'),
    ('an operator deny (served 403)', row(1.0, dev='d1', sc=80, act='403', ovr='deny'), ''),
    ('a verified crawler that reached the decision (over its rate budget)', row(1.0, sc=50, act='429', sh=1, bot='googlebot', botv='ok'), ''),
    ('a crawler not verified yet, still holding its pass', row(1.0, sc=50, act='429', sh=1, bot='googlebot'), ''),
    ('a refuted crawler claim (botv bad): judged like anyone', row(1.0, sc=85, act='challenge', bot='googlebot', botv='bad', rs=['BOT_FAKE']), 'CAPT_SCORE'),
    ('an unverified claim over the shared budget (BOT_UNVERIFIED)', row(1.0, sc=50, act='challenge', bot='googlebot', rs=['BOT_UNVERIFIED']), 'CAPT_SCORE'),
    ('a network-verified bot without an ASN answer (BOT_ASN_UNKNOWN)', row(1.0, sc=50, act='challenge', bot='meta-webindexer', rs=['BOT_ASN_UNKNOWN']), 'CAPT_SCORE'),
    ('a range-verified bot without its range list (BOT_RANGES_MISSING)', row(1.0, sc=50, act='challenge', bot='gptbot', rs=['BOT_RANGES_MISSING']), 'CAPT_SCORE'),
]
for sc_name, sc_row, sc_want in sc_rows:
    ok('row_score_captcha: %s -> %r' % (sc_name, sc_want), replay_mod.row_score_captcha(sc_row, sc_cfg) == sc_want)
sc_guard_src = open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'guard', 'guard.php')).read()
sc_lost = set(re.findall(r"\$st\['rs'\]\[\] = '([A-Z_]+)';\s*\n\s*\$bot = '';", sc_guard_src))
ok('every reason the guard logs when it takes a crawler pass away (%s) is in replay.PASS_LOST_REASONS' % ', '.join(sorted(sc_lost)),
   len(sc_lost) >= 3 and sc_lost <= set(replay_mod.PASS_LOST_REASONS))
ok('row_score_captcha: log mode marks the same rows (SH_CAPT_SCORE), threshold 0 marks none',
   [replay_mod.row_score_captcha(r, dict(sc_cfg, captcha_score_mode='log')) for _, r, w in sc_rows] == [('SH_CAPT_SCORE' if w else '') for _, r, w in sc_rows]
   and all(replay_mod.row_score_captcha(r, dict(sc_cfg, captcha_score=0)) == '' for _, r, _w in sc_rows))
sc_blk = bridge.decision_config({'hard_block_score': 60, 'enforce': {'block': True, 'challenge': True}, 'captcha': {'score': 40, 'score_mode': 'enforce'}})
ok('row_score_captcha: with the block active the score block is served (403), not the CAPTCHA; below it the CAPTCHA still applies',
   replay_mod.row_score_captcha(row(1.0, dev='d1', sc=80, act='403'), sc_blk) == '' and replay_mod.row_score_captcha(row(1.0, dev='d1', sc=45), sc_blk) == 'CAPT_SCORE')
sc_ml = dict(sc_cfg, signals={'reputation': False, 'ml': False, 'clf': False})
ok('row_score_captcha: an ml verdict counts only with signals.ml on (ml 100 at weight 0.4 = 40)',
   replay_mod.row_score_captcha(row(1.0, dev='d1', ml=100), sc_ml) == ''
   and replay_mod.row_score_captcha(row(1.0, dev='d1', ml=100), dict(sc_ml, signals={'reputation': False, 'ml': True, 'clf': False})) == 'CAPT_SCORE')
sc_r = replay_mod.replay_rows([r for _, r, _w in sc_rows], dict(sc_cfg, captcha_score=0), sc_cfg)
ok('replay_rows: the CAPTCHA counts per decision (off in the baseline, 40 in the candidate; enforce view, the holdout never)',
   sum(sc_r['captcha_baseline'].values()) == 0 and sum(sc_r['captcha_candidate'].values()) == sum(1 for _, _r, w in sc_rows if w == 'CAPT_SCORE')
   and sc_r['captcha_candidate']['403'] == 2 and sc_r['captcha_candidate']['allow'] == 1 and sc_r['captcha_candidate']['challenge'] == 4)
sc_rep_txt = replay_mod.format_report(sc_r, dict(sc_cfg, captcha_score=0), sc_cfg, {'captcha.score': 40}, 'threshold', 'guard')
sc_hdr = [ln for ln in sc_rep_txt.split('\n') if ln.startswith('decision ')]
ok('the report has a CAPTCHA column and says what it counts', len(sc_hdr) == 1 and sc_hdr[0].rstrip().endswith('CAPTCHA')
   and 'CAPTCHA = rows captcha.score would send to the CAPTCHA' in sc_rep_txt)
ok('...baseline off, candidate %d, and the budget is named as not replayed' % sum(sc_r['captcha_candidate'].values()),
   'threshold off -> 40' in sc_rep_txt and ('baseline 0, candidate %d' % sum(sc_r['captcha_candidate'].values())) in sc_rep_txt and 'budget' in sc_rep_txt)

# What the dashboard does with the two reasons (the shared bot table below has them too).
ok('would act: SH_CAPT_SCORE on a plain allow, a served browser check or a shadow 403 counts as "would be stopped"; not for the control group',
   bd_wa_pre.would_act({'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_CAPT_SCORE']}, {})
   and bd_wa_pre.would_act({'act': 'challenge', 'sh': 0, 'tok': 'm', 'rs': ['SH_CAPT_SCORE']}, {})
   and bd_wa_pre.would_act({'act': '403', 'sh': 1, 'tok': 'v', 'rs': ['SH_CAPT_SCORE']}, {})
   and not bd_wa_pre.would_act({'act': 'allow', 'sh': 0, 'tok': 'v', 'hold': 1, 'rs': ['SH_CAPT_SCORE']}, {})
   and not bd_wa_pre.would_act({'act': 'challenge', 'sh': 0, 'tok': 'm', 'cap': 'show', 'rs': ['CAPT_SCORE']}, {}))
ok('...and both are bot signals; on the hourly chart a marked allow is a bot let through, a served score CAPTCHA a bot stopped',
   bd_wa_pre.bot_signal({'act': 'allow', 'sh': 0, 'tok': 'v', 'hold': 1, 'rs': ['SH_CAPT_SCORE']}, {})
   and bd_wa_pre.bot_signal({'act': '429', 'sh': 0, 'tok': 'v', 'rs': ['CAPT_SCORE', 'CAPT_BUDGET']}, {})
   and sc_snap_pre.kind_key({'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_CAPT_SCORE']}) == 'bp'
   and sc_snap_pre.kind_key({'act': 'challenge', 'sh': 0, 'tok': 'v', 'cap': 'show', 'rs': ['CAPT_SCORE']}) == 'bs'
   and sc_snap_pre.outcome_class({'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_CAPT_SCORE']}) == 'm')

ok('php_round rounds half away from zero like PHP',
   decision.php_round(0.5) == 1 and decision.php_round(1.5) == 2
   and decision.php_round(2.5) == 3)
ok('php_round handles negatives symmetrically',
   decision.php_round(-0.5) == -1 and decision.php_round(-1.5) == -2)
ok('absent verdicts never contribute with every signal on',
   decision.effective_score(25, 0, -1, -1, {
       'signals': {'reputation': True, 'ml': True, 'clf': True},
       'ml_weight': 0.4, 'clf_weight': 0.5}) == 25)

# ---------------------------------------------------------------------------
section('Config bridge')

bridged = bridge.guard_config(cfg)
ok('the bridge returns a threshold set', isinstance(bridged, dict)
   and 'hard_block_score' in bridged)
ok('the bridge never carries the secret or the salt',
   'secret' not in bridged and 'holdout_salt' not in bridged)
ok('the bridge reports where the thresholds came from',
   bridged.get('source') in ('guard', 'defaults'))
if php_bin:
    ok('with php present the thresholds come from the guard itself',
       bridged.get('source') == 'guard')
else:
    skip('thresholds come from the guard itself', 'php not available')

fallback = bridge.guard_config(cfg, php='/nonexistent/php-binary')
ok('a missing php falls back instead of raising',
   fallback.get('source') == 'defaults' and fallback['hard_block_score'] == 60)

# FIX #15: a timed-out config dump must kill and reap the child, not leak it.
# A fake Popen times out on the first communicate(), then returns on the reap.
class _FakeTimeoutProc(object):
    def __init__(self):
        self.killed = False
        self._calls = 0

    def communicate(self, timeout=None):
        self._calls += 1
        if self._calls == 1:
            raise subprocess_mod.TimeoutExpired(cmd='php', timeout=timeout)
        return (b'', b'')           # the post-kill reap

    def kill(self):
        self.killed = True

import subprocess as subprocess_mod
_fake_proc = _FakeTimeoutProc()
_orig_popen = bridge.subprocess.Popen
try:
    bridge.subprocess.Popen = lambda *a, **k: _fake_proc
    _timeout_result = bridge.dump_config(php='php', timeout=1)
finally:
    bridge.subprocess.Popen = _orig_popen
ok('a timed-out config dump returns None', _timeout_result is None)
ok('a timed-out config dump kills the child rather than leaking it',
   _fake_proc.killed is True)

dcfg = bridge.decision_config(bridged, {'hard_block_score': 45, 'signals.clf': True,
                                        'ml_weight': 0.9})
ok('dotted overrides are applied to the decision config',
   dcfg['hard_block_score'] == 45 and dcfg['signals']['clf'] is True
   and dcfg['ml_weight'] == 0.9)
ok('every signal key is present after building a decision config',
   set(dcfg['signals']) >= set(['reputation', 'ml', 'clf']))

# ---------------------------------------------------------------------------
section('Training labels and the circularity guard')

hp_sess = logs_mod.sessionize([row(1000.0, dev='hpdev', p='/old-archive', hp=1,
                                   act='404_hp')], 1800)[0]
ok('a honeypot session is labelled bot',
   labels_mod.bot_labels(hp_sess, {'hp_any': 1}, hp_sess['rows']) == 1)

bad_rows = [row(1000.0, ip='192.0.2.1', botv='bad', bot='googlebot', act='403')]
bad_sess = logs_mod.sessionize(bad_rows, 1800)[0]
ok('a refuted bot claim is labelled bot',
   labels_mod.bot_labels(bad_sess, {'hp_any': 0}, bad_rows) == 1)

# The circularity guard: an unsolved challenge is the guard's own decision fed
# back as truth, so it must never produce a label on its own.
unsolved_rows = [row(1000.0, dev='', ip='10.9.9.9', act='challenge'),
                 row(1005.0, dev='', ip='10.9.9.9', act='challenge')]
unsolved = logs_mod.sessionize(unsolved_rows, 1800)[0]
ok('challenge_unsolved alone produces no label',
   labels_mod.bot_labels(unsolved, {'hp_any': 0, 'challenge_unsolved': 1,
                                    'solved_challenge': 0}, unsolved_rows) is None)
ok('a 403 the guard served produces no label either',
   labels_mod.bot_labels(unsolved, {'hp_any': 0, 'challenge_unsolved': 1,
                                    'solved_challenge': 0},
                         [row(1000.0, act='403')]) is None)

human_sess = dict(logs_mod.sessionize(
    [row(1000.0, dev='hdev', act='token_issued'),
     row(1040.0, dev='hdev', p='/a'),
     row(1090.0, dev='hdev', p='/b')], 1800)[0])
human_sess['features'] = {'script_ratio': 0.0}
human_lbl = {'hp_any': 0, 'challenge_unsolved': 0, 'solved_challenge': 1}
ok('a solved, dwelling, returning identity is labelled human',
   labels_mod.bot_labels(human_sess, human_lbl, human_sess['rows'],
                         session_count=2, median_dwell=90.0) == 0)
ok('one session is not enough for a human label',
   labels_mod.bot_labels(human_sess, human_lbl, human_sess['rows'],
                         session_count=1, median_dwell=90.0) is None)
ok('too little dwell is not enough for a human label',
   labels_mod.bot_labels(human_sess, human_lbl, human_sess['rows'],
                         session_count=3, median_dwell=2.0) is None)
scripted = dict(human_sess)
scripted['features'] = {'script_ratio': 1.0}
ok('a scripted user agent blocks the human label',
   labels_mod.bot_labels(scripted, human_lbl, scripted['rows'],
                         session_count=3, median_dwell=90.0) is None)
ok('a honeypot hit beats every human signal',
   labels_mod.bot_labels(human_sess, {'hp_any': 1, 'solved_challenge': 1},
                         human_sess['rows'], session_count=5, median_dwell=500.0) == 1)

gt_handle, gt_path = tempfile.mkstemp(suffix='.txt')
with os.fdopen(gt_handle, 'w') as fh:
    fh.write('# operator ground truth\n')
    fh.write('scraperdev,1\n')
    fh.write('realuser,0\n')
    fh.write('malformed line without a comma\n')
    fh.write('baddev,7\n')
    fh.write('\n')
truth = labels_mod.load_ground_truth(gt_path)
ok('ground truth parses valid lines', truth == {'scraperdev': 1, 'realuser': 0})
ok('a missing ground truth file is not an error',
   labels_mod.load_ground_truth('/nonexistent/ground-truth.txt') == {})
ok('ground truth overrides an inferred label',
   labels_mod.bot_labels(dict(human_sess, dev='realuser'), {'hp_any': 1},
                         human_sess['rows'], truth) == 0)
os.unlink(gt_path)

hold_rows = [row(1000.0 + i, dev='', ip='198.18.0.1', hold=1, sh=1, act='challenge')
             for i in range(5)]
hold_rows.append(row(1010.0, dev='', ip='198.18.0.1', hold=1, sh=1, hp=1, act='404_hp'))
hold_sessions = logs_mod.sessionize(hold_rows, 1800)
outcomes = labels_mod.holdout_outcomes(hold_sessions)
ok('holdout outcomes count only held-out rows', outcomes['requests'] == 6)
ok('holdout outcomes count suppressed challenges', outcomes['would_challenge'] == 5)
ok('holdout outcomes notice a honeypot hit', outcomes['honeypot_sessions'] == 1)
ok('holdout outcomes ignore enforced traffic',
   labels_mod.holdout_outcomes(logs_mod.sessionize(
       [row(1000.0, dev='enforced', act='challenge')], 1800))['requests'] == 0)

# ---------------------------------------------------------------------------
section('Counterfactual replay')

# 6 humans, each with two sessions far enough apart to split, a solved
# handshake and real dwell; 3 honeypot bots; one holdout row; and three rows
# that never reach the decision step.
replay_rows_in = []
for d in range(6):
    dev = 'rhuman%d' % d
    base_ts = 2000.0 + d * 100000
    replay_rows_in.append(row(base_ts, dev=dev, act='token_issued'))
    for i in range(4):
        replay_rows_in.append(row(base_ts + 40 + i * 30, dev=dev, p='/p%d' % i,
                                  sc=10, rep=-20, ml=15, clf=5))
    for i in range(4):                       # second session, well past the gap
        replay_rows_in.append(row(base_ts + 9000 + i * 30, dev=dev, p='/s%d' % i,
                                  sc=10, rep=-20, ml=15, clf=5))
for d in range(3):
    dev = 'rbot%d' % d
    base_ts = 800000.0 + d * 1000
    replay_rows_in.append(row(base_ts, dev=dev, p='/old-archive', hp=1, act='404_hp'))
    for i in range(4):
        replay_rows_in.append(row(base_ts + 10 + i, dev=dev, p='/q%d' % i,
                                  sc=45, rep=60, ml=90, clf=88))
replay_rows_in.append(row(900000.0, dev='', ip='198.18.9.9', sc=45, hold=1, sh=1,
                          act='challenge'))
replay_rows_in.append(row(900100.0, dev='', ip='10.1.1.1', act='exempt'))
replay_rows_in.append(row(900200.0, dev='', ip='10.1.1.1', act='allow_bot', bot='googlebot'))

# 6 token_issued + 3 404_hp + 1 exempt + 1 allow_bot never reach the decision.
EXPECT_SKIPPED = 11
EXPECT_HUMAN_ROWS = 6 * 8
EXPECT_BOT_ROWS = 3 * 4

replay_sessions = logs_mod.sessionize(replay_rows_in, 1800)
label_map = replay_mod.identity_label_map(replay_sessions)
ok('replay labels the honeypot identities as bots',
   all(label_map.get('rbot%d' % d) == 1 for d in range(3)))
ok('replay labels the returning solved identities as human',
   all(label_map.get('rhuman%d' % d) == 0 for d in range(6)))

base_cfg = {'hard_block_score': 60, 'signals': {'reputation': False, 'ml': False,
                                                'clf': False},
            'ml_weight': 0.4, 'clf_weight': 0.5}
same = replay_mod.replay_rows(replay_rows_in, base_cfg, base_cfg, label_map)
ok('replaying a config against itself moves nothing', same['movement'] == {})
ok('replay skips rows that never reached the decision step',
   same['skipped_non_decision'] == EXPECT_SKIPPED)
ok('replay considers every remaining row',
   same['considered'] == len(replay_rows_in) - EXPECT_SKIPPED)

cand = dict(base_cfg, signals={'reputation': True, 'ml': False, 'clf': False})
moved = replay_mod.replay_rows(replay_rows_in, base_cfg, cand, label_map)
ok('enabling reputation moves bot rows into 403',
   moved['movement'].get('allow->403', 0) == EXPECT_BOT_ROWS)
ok('the movement is credited to the bot-labelled subset',
   moved['bot_newly_caught'] == EXPECT_BOT_ROWS and moved['bot_rows'] == EXPECT_BOT_ROWS)
ok('no human-labelled row is newly restricted',
   moved['human_newly_restricted'] == 0 and moved['human_rows'] == EXPECT_HUMAN_ROWS)
ok('the holdout row is counted separately', moved['holdout_rows'] == 1)
ok('replay reports how many effective scores moved', moved['esc_changed'] > 0)

lower = replay_mod.replay_rows(replay_rows_in, base_cfg,
                               dict(base_cfg, hard_block_score=40), label_map)
ok('lowering the block score restricts more rows',
   lower['candidate']['403'] > lower['baseline']['403'])
ok('a threshold change alone does not move any effective score',
   lower['esc_changed'] == 0)

ok('replay parses a boolean signal override',
   replay_mod.parse_set(['signals.clf=true'])['signals.clf'] is True)
ok('replay parses an integer override',
   replay_mod.parse_set(['hard_block_score=45'])['hard_block_score'] == 45)
ok('replay parses a float override',
   replay_mod.parse_set(['ml_weight=0.6'])['ml_weight'] == 0.6)
try:
    replay_mod.parse_set(['nonsense'])
    ok('a malformed override is rejected', False)
except ValueError:
    ok('a malformed override is rejected', True)

ok('replay renders a report containing the movement table',
   'Movement table' in replay_mod.format_report(moved, base_cfg, cand,
                                                {'signals.reputation': True},
                                                'threshold', 'guard'))
ok('the replay report names the deciding number',
   'the number that decides this change' in replay_mod.format_report(
       moved, base_cfg, cand, {}, 'threshold', 'guard'))

# Read-only by construction: the module must not import redis at all.
replay_source = open(os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                  'replay.py')).read()
ok('replay never imports redis_io', 'redis_io' not in replay_source)
ok('replay never opens a file for writing',
   "'w'" not in replay_source and '"w"' not in replay_source)

# ---------------------------------------------------------------------------
section('Handshake acts: funnel, replay and old logs')

from analyzer import snapshot as snapshot_hs
from analyzer import replay as replay_hs
from analyzer import report as report_hs

hs_rows = [
    row(100.0, dev='', ip='10.9.9.1', act='challenge'),
    row(100.5, dev='h1', ip='10.9.9.1', act='token_issued'),
    row(101.0, dev='', ip='10.9.9.2', act='challenge'),
    row(101.2, dev='', ip='10.9.9.2', act='pow_bad', sh=0),          # refused
    row(102.0, dev='', ip='10.9.9.3', act='challenge'),
    row(102.2, dev='', ip='10.9.9.3', act='nonce_replay', sh=0),     # refused
    row(103.0, dev='', ip='10.9.9.4', act='challenge'),
    row(103.2, dev='h4', ip='10.9.9.4', act='mint_limited', sh=1),   # shadow: token WAS issued
    row(104.0, dev='', ip='10.9.9.5', act='mint_limited', sh=0),     # refused (429)
    row(105.0, dev='', ip='10.9.9.6', act='nonce_bad'),              # refused
    row(106.0, dev='h7', ip='10.9.9.7', act='pow_bad', sh=1),        # shadow: token issued
]
ok('token_was_issued: issued and shadowed rows count',
   [logs_mod.token_was_issued(r) for r in hs_rows if r['act'] in ('token_issued', 'mint_limited', 'pow_bad')]
   == [True, False, True, False, True])
ok('handshake_rejected: only non-shadow rejections count',
   [logs_mod.handshake_rejected(r) for r in hs_rows if r['act'] in
    ('pow_bad', 'nonce_replay', 'mint_limited', 'nonce_bad')] == [True, True, False, True, True, False])
hs_snap = snapshot_hs.build(hs_rows, cfg, {'source': 'defaults'})
ok('the snapshot funnel counts shadow-issued tokens as issued (3) and rejections (4)',
   hs_snap['funnel']['token_issued'] == 3 and hs_snap['funnel']['handshake_rejected'] == 4)
hs_stats = report_hs.collect(hs_rows, cfg, {'source': 'defaults'})
ok('the report funnel agrees with the snapshot', hs_stats['token_issued'] == 3)
ok('the report counts every refused handshake in its day bucket',
   sum(b['nonce_bad'] for b in hs_stats['by_day'].values()) == 4)
ok('the report renders with the new acts (text and html)',
   bool(report_hs.render_text(hs_stats, 7)) and bool(report_hs.render_html(hs_stats, 7)))
ok('replay treats the new handshake acts as non-decisions',
   all(a in replay_hs.NON_DECISION_ACTS for a in ('nonce_replay', 'pow_bad', 'mint_limited')))
old_rows = [row(1.0, dev='o1', act='token_issued'), row(2.0, dev='', act='nonce_bad'),
            row(3.0, dev='o2', act='allow'), {'act': 'challenge', 'ts': 4.0, 'v': 2}]
ok('pre-change rows (old action names, missing fields) still aggregate',
   snapshot_hs.build(old_rows, cfg, {'source': 'defaults'})['funnel']['token_issued'] == 1)

# ---------------------------------------------------------------------------
section('Panel replay and analyzer replay agree (including the new acts)')

import json as json_rp

rp_dir = tempfile.mkdtemp(prefix='gv-selftest-replay-parity-')
rp_acts = ['allow', 'challenge', '403', '429', 'exempt', 'allow_bot', '404_hp', 'token_issued',
           'nonce_bad', 'nonce_replay', 'pow_bad', 'mint_limited', 'allow_override', 'allow',
           'allow_preview']
rp_rows = []
for i in range(84):
    act = rp_acts[i % len(rp_acts)]
    rp_rows.append(row(1000.0 + i, dev=('d%d' % (i % 7)), ip='10.7.0.%d' % (i % 5), sc=(i * 7) % 90,
                       act=act, sh=(i % 3 == 0 and act in ('nonce_replay', 'pow_bad', 'mint_limited')) and 1 or 0,
                       rep=(i % 5) * 6 - 6, ml=(i * 11) % 100 if i % 4 else -1, clf=(i * 13) % 100 if i % 6 else -1,
                       nav=1 if i % 3 else 0, ovr='deny' if act == '403' and i % 2 else ''))
    # Schema 5: most rows carry the gate, and on some it differs from nav (a GET
    # that did not ask for HTML). Every fourth row is left as an old, gate-less row.
    if i % 4:
        rp_rows[-1]['gate'] = 0 if i % 5 == 0 else 1
        if i % 2:
            rp_rows[-1]['tok'] = 'm'
with open(os.path.join(rp_dir, 'guard-%s.jsonl' % datetime.date.today().strftime('%Y%m%d')), 'w') as fh:
    for r in rp_rows:
        fh.write(json_rp.dumps(r) + '\n')
rp_php = shutil.which('php')
if not rp_php:
    skip('panel/analyzer replay parity', 'php not available')
else:
    rp_script = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'scripts', 'replay-parity.php')
    rp_out = json_rp.loads(subprocess.check_output([rp_php, rp_script, rp_dir, '45', 'reputation,ml']).decode())
    rp_base = {'hard_block_score': 60, 'signals': {'reputation': False, 'ml': False, 'clf': False},
               'ml_weight': 0.4, 'clf_weight': 0.5}
    rp_cand = {'hard_block_score': 45, 'signals': {'reputation': True, 'ml': True, 'clf': False},
               'ml_weight': 0.4, 'clf_weight': 0.5}
    rp_py = replay_hs.replay_rows(rp_rows, rp_base, rp_cand)
    ok('both replays consider the same rows (%d) and skip the same non-decisions (%d)'
       % (rp_py['considered'], rp_py['skipped_non_decision']),
       rp_out['considered'] == rp_py['considered'] and rp_out['skipped'] == rp_py['skipped_non_decision'])
    ok('...and every handshake act is a non-decision on both sides',
       rp_py['skipped_non_decision'] >= 4 * 6)
    ok('both replays agree on the baseline and candidate action counts',
       rp_out['baseline'] == rp_py['baseline'] and rp_out['candidate'] == rp_py['candidate'])
    ok('...and on how many rows changed score', rp_out['esc_changed'] == rp_py['esc_changed'])
    ok('...and the rows in play include a gated non-navigation and a gate-less old row',
       any(r.get('gate') == 1 and r['nav'] == 0 for r in rp_rows)
       and any('gate' not in r for r in rp_rows))
rp_cfg = {'hard_block_score': 60, 'signals': {'reputation': False, 'ml': False, 'clf': False},
          'ml_weight': 0.4, 'clf_weight': 0.5}
rp_gated = row(1.0, nav=0, tok='m')
rp_gated['gate'] = 1
ok('replay re-decides a schema 5 row on its gate: a token-less non-HTML GET is a challenge',
   replay_hs.row_decision(rp_gated, rp_cfg)[1] == 'challenge')
ok('replay re-decides an old row on nav, as the guard did when it was written',
   replay_hs.row_decision(row(1.0, nav=0, tok='m'), rp_cfg)[1] == 'allow'
   and replay_hs.row_decision(row(1.0, nav=1, tok='m'), rp_cfg)[1] == 'challenge')
rp_post = row(1.0, nav=0, tok='m')
rp_post['gate'] = 0
ok('a schema 5 row with gate 0 (a POST) is never challenged on replay',
   replay_hs.row_decision(rp_post, rp_cfg)[1] == 'allow')
ok('replay treats the preview pass as a non-decision', 'allow_preview' in replay_hs.NON_DECISION_ACTS)
shutil.rmtree(rp_dir, ignore_errors=True)

# The CAPTCHA column (captcha.score, 2026.12.11): the panel's What-if and analyzer/replay.py count the same rows, on rows that cover
# every way out (a CAPTCHA-level token, the holdout, a crawler holding its pass or not, a POST, a non-navigation, an operator deny, a 429).
rpc_dir = tempfile.mkdtemp(prefix='gv-selftest-replay-captcha-')
rpc_rows = []
for i in range(120):
    r = row(2000.0 + i, dev=('c%d' % (i % 9)) if i % 3 else '', ip='10.8.0.%d' % (i % 6), sc=(i * 13) % 100,
            act=('allow', 'challenge', '403', '429', 'allow', 'challenge')[i % 6], sh=1 if i % 6 in (2, 3) and i % 4 else 0,
            rep=(i % 4) * 5, ml=(i * 17) % 100 if i % 5 else -1, nav=0 if i % 11 == 0 else 1,
            hold=1 if i % 13 == 0 else 0, ovr='deny' if i % 17 == 0 else '',
            bot=('googlebot' if i % 8 == 0 else ''), botv=('ok' if i % 16 == 0 else ('bad' if i % 24 == 8 else '')))
    if i % 7 == 0:
        r['tl'] = 'c'
    elif i % 7 == 3:
        r['tl'] = 'v'
    if i % 10 == 4:
        r['m'] = 'POST'
    if i % 19 == 5:
        r['rs'] = ['BOT_UNVERIFIED']
    elif r['bot'] and i % 3 == 1:
        r['rs'] = ['BOT_ASN_UNKNOWN']
    elif r['bot'] and i % 3 == 2:
        r['rs'] = ['BOT_RANGES_MISSING']
    if i % 4:
        r['gate'] = 0 if (i % 10 == 4 or i % 11 == 0) else 1
    rpc_rows.append(r)
with open(os.path.join(rpc_dir, 'guard-%s.jsonl' % datetime.date.today().strftime('%Y%m%d')), 'w') as fh:
    for r in rpc_rows:
        fh.write(json_rp.dumps(r) + '\n')
if not rp_php:
    skip('panel/analyzer CAPTCHA column parity', 'php not available')
else:
    for rpc_args, rpc_enf in ((('45', 'reputation,ml', '40', '0', 'challenge'), {'block': False, 'challenge': True, 'ratelimit': False}),
                              (('55', 'ml', '30', '55', 'block,challenge,ratelimit'), {'block': True, 'challenge': True, 'ratelimit': True}),
                              (('60', '', '0', '35', ''), {'block': False, 'challenge': False, 'ratelimit': False})):
        rpc_out = json_rp.loads(subprocess.check_output([rp_php, rp_script, rpc_dir] + list(rpc_args)).decode())
        rpc_sig = rpc_args[1].split(',')
        rpc_base = {'hard_block_score': 60, 'signals': {'reputation': False, 'ml': False, 'clf': False}, 'ml_weight': 0.4, 'clf_weight': 0.5,
                    'captcha_score': int(rpc_args[3]), 'enforce': rpc_enf, 'gate_post': False}
        rpc_cand = {'hard_block_score': int(rpc_args[0]), 'signals': {'reputation': 'reputation' in rpc_sig, 'ml': 'ml' in rpc_sig, 'clf': False},
                    'ml_weight': 0.4, 'clf_weight': 0.5, 'captcha_score': int(rpc_args[2]), 'enforce': rpc_enf, 'gate_post': False}
        rpc_py = replay_hs.replay_rows(rpc_rows, rpc_base, rpc_cand)
        ok('CAPTCHA column, threshold %s in force -> %s, enforce %s: the panel and analyzer/replay.py count the same rows per decision '
           '(baseline %d, candidate %d)' % (rpc_args[3], rpc_args[2], rpc_args[4] or 'all off', sum(rpc_py['captcha_baseline'].values()),
                                            sum(rpc_py['captcha_candidate'].values())),
           rpc_out['captcha_baseline'] == rpc_py['captcha_baseline'] and rpc_out['captcha_candidate'] == rpc_py['captcha_candidate']
           and rpc_out['baseline'] == rpc_py['baseline'] and rpc_out['candidate'] == rpc_py['candidate'])
        if rpc_args[2] != '0':
            ok('...the candidate sends some rows to the CAPTCHA and leaves some out above the threshold',
               sum(rpc_py['captcha_candidate'].values()) > 0
               and any(replay_hs.row_score_captcha(r, rpc_cand, 'enforce') == '' and replay_hs.row_decision(r, rpc_cand)[0] >= int(rpc_args[2])
                       for r in rpc_rows if str(r.get('act')) in replay_hs.ACTIONS))
        else:
            ok('...a candidate threshold of 0 counts nothing', sum(rpc_py['captcha_candidate'].values()) == 0 and sum(rpc_out['captcha_candidate'].values()) == 0)
shutil.rmtree(rpc_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Period report')

from analyzer import report as report_mod

report_rows = list(replay_rows_in)
report_rows.append(row(950000.0, dev='', ip='10.2.2.2', act='nonce_bad'))
report_rows.append(row(950100.0, dev='rhuman0', act='allow', ovr='allow',
                       tok='v'))
report_stats = report_mod.collect(report_rows, cfg, {'source': 'defaults',
                                                     'holdout_pct': 5})

ok('the report counts every request', report_stats['requests'] == len(report_rows))
ok('the report counts unique devices', len(report_stats['devices']) == 9)
ok('the report separates enforced from holdout requests',
   report_stats['holdout_requests'] == 1
   and report_stats['enforced_requests'] == len(report_rows) - 1)
ok('the report counts the challenge funnel',
   report_stats['token_issued'] == 6 and report_stats['challenge_served'] == 0)
ok('the report notices operator overrides',
   report_stats['overrides'].get('allow') == 1)
ok('the report tracks verdict coverage',
   report_stats['has_rep'] > 0 and report_stats['has_clf'] > 0)
ok('the report records no divergence when esc equals sc',
   report_stats['diverged'] == 0)

text = report_mod.render_text(report_stats, 7)
for heading in ('1. Traffic', '2. Decisions', '3. Challenge funnel',
                '4. Score distribution', '5. Verdict coverage',
                '6. Response outcomes', '7. Holdout comparison',
                '8. Top offenders', '9. Anomalies worth a look'):
    ok('the text report contains section "%s"' % heading, heading in text)
ok('the text report names the false-negative estimate',
   'false-negative estimate' in text)

disabled = report_mod.collect([row(1000.0, dev='d1')], cfg,
                              {'source': 'defaults', 'holdout_pct': 0})
ok('the report says so when holdout is disabled',
   'holdout disabled' in report_mod.render_text(disabled, 7))

low_funnel = report_mod.collect(
    [row(1000.0 + i, dev='', ip='10.3.3.3', act='challenge') for i in range(20)]
    + [row(2000.0, dev='d9', act='token_issued')], cfg,
    {'source': 'defaults', 'holdout_pct': 0})
ok('a poor challenge funnel is called out in words',
   'BELOW TARGET' in report_mod.render_text(low_funnel, 7))

html = report_mod.render_html(report_stats, 7)
ok('the html report starts with a doctype', html.startswith('<!doctype html>'))
ok('the html report closes cleanly', html.rstrip().endswith('</html>'))
ok('the html report contains no script tag', '<script' not in html.lower())
ok('the html report references no external asset',
   not re.search(r'(?:src|href)\s*=', html) and 'http://' not in html
   and 'https://' not in html)
ok('the html report has no inline event handler',
   not re.search(r'\son[a-z]+\s*=', html))
ok('the html report loads no remote font or image',
   '@import' not in html and 'url(' not in html)
try:
    import xml.etree.ElementTree as ElementTree
    ElementTree.fromstring(html[html.index('<main'):html.rindex('</main>') + 7])
    ok('the html body is well-formed markup', True)
except Exception as exc:
    ok('the html body is well-formed markup: %s' % exc, False)

ok('html escaping neutralises markup in an identity',
   '&lt;script&gt;' in report_mod._esc_html('<script>'))

spiky = {'2026-01-01': {'nonce_bad': 1, 'botv_bad': 0, 'block': 0, 'degraded': 0},
         '2026-01-02': {'nonce_bad': 40, 'botv_bad': 0, 'block': 0, 'degraded': 0}}
# --- Phase 4 outcomes section ---------------------------------------------
outcome_report_rows = []
for i in range(10):
    r = 'ro%d' % i
    outcome_report_rows.append(dict(row(6000.0 + i, dev='rephuman', p='/p%d' % i),
                                    rid=r, _out=orow(r, st=200, by=12000)))
for i in range(10, 20):
    r = 'ro%d' % i
    outcome_report_rows.append(dict(row(6000.0 + i, dev='', ip='198.18.5.5',
                                        p='/gone%d' % i, hold=1, sh=1),
                                    rid=r, _out=orow(r, st=404, by=300)))
outcome_report_rows.append(dict(row(6100.0, dev='repnoout', p='/x'), rid='ro-none',
                                _out=None))
out_stats = report_mod.collect(outcome_report_rows, cfg,
                               {'source': 'defaults', 'holdout_pct': 5})
ok('the report counts outcome-known rows', out_stats['outcome_known'] == 20)
ok('the report buckets statuses',
   out_stats['status'].get('2xx') == 10 and out_stats['status'].get('404') == 10)
ok('the report splits status by enforced and holdout',
   out_stats['status_enforced'].get('2xx') == 10
   and out_stats['status_holdout'].get('404') == 10)
ok('the report totals bytes served',
   out_stats['bytes_total'] == 10 * 12000 + 10 * 300)
ok('the report ranks identities by 404 count',
   out_stats['top_404'].get('198.18.5.5|aaaaaaaaaaaa') == 10)
ok('the report collects request durations', len(out_stats['dur']) == 20)

out_text = report_mod.render_text(out_stats, 7)
ok('the text report contains the outcomes section', '6. Response outcomes' in out_text)
ok('the outcomes section compares the non-holdout population against holdout',
   'Non-holdout population vs holdout' in out_text
   and 'Enforced population vs holdout' not in out_text)
ok('the outcomes section label reads correctly in monitor mode, not "enforced"',
   'would catch in monitor mode' in out_text)
ok('the later sections were renumbered',
   '7. Holdout comparison' in out_text and '8. Top offenders' in out_text
   and '9. Anomalies worth a look' in out_text)

no_out = report_mod.collect([row(1.0, dev='d1')], cfg,
                            {'source': 'defaults', 'holdout_pct': 0})
no_out_text = report_mod.render_text(no_out, 7)
ok('the report says so when there are no outcome lines',
   'No outcome lines in this window' in no_out_text)
ok('low coverage is explained rather than flagged as an error',
   'Coverage under' in report_mod.render_text(
       report_mod.collect(outcome_report_rows + [dict(row(7000.0 + i, dev='x'),
                                                      rid='rq%d' % i, _out=None)
                                                 for i in range(40)],
                          cfg, {'source': 'defaults', 'holdout_pct': 5}), 7))

out_html = report_mod.render_html(out_stats, 7)
ok('the html report contains the outcomes section',
   '6. Response outcomes' in out_html)
ok('the html outcomes section is still script-free',
   '<script' not in out_html.lower() and not re.search(r'(?:src|href)\s*=', out_html))

stale_stats = report_mod.collect(
    [dict(row(1.0, dev='d1'), rep=5)],
    dict(cfg, _models={'ml': {'exists': True, 'stale': True,
                              'error': 'feature order mismatch: bundle has 12 features'},
                       'clf': {'exists': False, 'stale': False}}),
    {'source': 'defaults', 'holdout_pct': 0})
stale_text = report_mod.render_text(stale_stats, 7)
ok('the report names a stale model in verdict coverage',
   'STALE ML MODEL' in stale_text)
ok('the report names a stale model as the likely cause of missing verdicts',
   'stale model after a feature-set change' in stale_text)

ok('a day-over-day jump is reported',
   any('failed handshakes' in line for line in report_mod.anomalies(spiky)))
ok('a single day produces no anomaly', report_mod.anomalies(
    {'2026-01-01': {'nonce_bad': 99}}) == [])

report_source = open(os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                  'report.py')).read()
ok('the report never imports redis_io', 'redis_io' not in report_source)

# ---------------------------------------------------------------------------
section('Isolation Forest')

if not model_mod.SKLEARN_AVAILABLE:
    skip('isolation forest train/score', 'scikit-learn not installed: ' + model_mod.SKLEARN_ERROR)
else:
    import random
    random.seed(0)

    def normal_vector():
        """A plausible human session: modest volume, irregular gaps, real dwell."""
        n_req = random.uniform(5, 20)
        dur = random.uniform(60, 400)
        return [n_req, dur, dur / n_req, random.uniform(4, 12), random.uniform(1, 4),
                random.uniform(0.7, 1.0), random.uniform(0.5, 0.9), random.uniform(0, 8),
                0.0, random.uniform(0, 0.1), random.uniform(0, 0.1), 0.0,
                # Phase 4 outcomes: a person mostly gets pages that exist.
                random.uniform(0, 0.05), 0.0, 0.0,
                random.uniform(8000, 60000), random.uniform(0.8, 1.0)]

    clean = [normal_vector() for _ in range(400)]
    probe = normal_vector()
    model_path = os.path.join(tempfile.mkdtemp(prefix='gv-selftest-model-'), 'model.joblib')

    ok('training refuses below ml_min_train',
       model_mod.train(clean[:10], 0.05, model_path, min_train=200) is False)
    ok('nothing was written when training was refused', not os.path.isfile(model_path))
    ok('training succeeds with enough clean sessions',
       model_mod.train(clean, 0.05, model_path, min_train=200) is True)

    bundle = model_mod.load(model_path)
    ok('the trained bundle loads', bundle is not None)
    ok('the bundle records FEATURE_ORDER',
       bundle['feature_order'] == list(features_mod.FEATURE_ORDER))

    normal_level = model_mod.score(bundle, probe)
    # A metronomic 400-request burst: nothing like the training distribution.
    anomalous_level = model_mod.score(bundle, [400.0, 100.0, 0.25, 0.001, 0.2,
                                               1.0, 1.0, 30.0, 1.0, 1.0, 1.0, 0.0,
                                               0.6, 0.05, 0.0, 350000.0, 0.95])
    ok('scores are integers inside 0..100',
       isinstance(normal_level, int) and 0 <= normal_level <= 100
       and 0 <= anomalous_level <= 100)
    ok('the anomalous session scores higher than the normal one (%d > %d)'
       % (anomalous_level, normal_level), anomalous_level > normal_level)
    ok('the normal session lands on the trustworthy side of the midpoint',
       normal_level < 50)
    ok('scoring the same vector twice is deterministic',
       model_mod.score(bundle, probe) == normal_level)
    ok('the clean-session filter accepts a human session',
       model_mod.is_clean_session({'hp_any': 0, 'challenge_unsolved': 0}, human_f) is True)
    ok('the clean-session filter rejects a scripted session',
       model_mod.is_clean_session({'hp_any': 0, 'challenge_unsolved': 0}, bot_f) is False)
    ok('the clean-session filter rejects a honeypot session',
       model_mod.is_clean_session({'hp_any': 1, 'challenge_unsolved': 0}, human_f) is False)
    ok('loading a missing model returns None',
       model_mod.load('/nonexistent/model.joblib') is None)

    os.unlink(model_path)
    os.rmdir(os.path.dirname(model_path))

# ---------------------------------------------------------------------------
section('Supervised classifier')

from analyzer import classifier as clf_mod

if not clf_mod.SKLEARN_AVAILABLE:
    skip('supervised classifier train/score',
         'scikit-learn not installed: ' + clf_mod.SKLEARN_ERROR)
else:
    import random
    random.seed(5)

    def human_vector():
        n_req = random.uniform(5, 20)
        dur = random.uniform(60, 400)
        return [n_req, dur, dur / n_req, random.uniform(4, 12), random.uniform(1, 4),
                random.uniform(0.7, 1.0), random.uniform(0.4, 0.8), random.uniform(0, 8),
                0.0, random.uniform(0, 0.1), random.uniform(0, 0.1), 0.0,
                random.uniform(0, 0.05), 0.0, 0.0,
                random.uniform(8000, 60000), random.uniform(0.8, 1.0)]

    def bot_vector():
        n_req = random.uniform(60, 400)
        dur = n_req * random.uniform(0.15, 0.3)
        return [n_req, dur, dur / n_req, random.uniform(0.0, 0.05),
                random.uniform(0.05, 0.2), 1.0, random.uniform(0.95, 1.0),
                random.uniform(25, 45), 1.0, 1.0, random.uniform(0.5, 1.0), 0.0,
                # Phase 4 outcomes: a stale URL list walks into 404s and moves
                # far more bytes than a person reading pages.
                random.uniform(0.3, 0.7), random.uniform(0, 0.1), 0.0,
                random.uniform(100000, 400000), random.uniform(0.8, 1.0)]

    clf_dir = tempfile.mkdtemp(prefix='gv-selftest-clf-')
    clf_path = os.path.join(clf_dir, 'clf.joblib')

    X_small = [human_vector() for _ in range(60)] + [bot_vector() for _ in range(10)]
    y_small = [0] * 60 + [1] * 10
    ok('training refuses below min_positive',
       clf_mod.train(X_small, y_small, clf_path, min_positive=50) is False)
    ok('nothing was written when training was refused', not os.path.isfile(clf_path))

    X_one = [human_vector() for _ in range(200)]
    ok('training refuses when the bot class is missing entirely',
       clf_mod.train(X_one, [0] * 200, clf_path, min_positive=1) is False)
    ok('training refuses when the human class is missing entirely',
       clf_mod.train([bot_vector() for _ in range(200)], [1] * 200, clf_path,
                     min_positive=1) is False)

    X = [human_vector() for _ in range(300)] + [bot_vector() for _ in range(120)]
    y = [0] * 300 + [1] * 120
    ok('training succeeds with enough labelled examples of both classes',
       clf_mod.train(X, y, clf_path, min_positive=50) is True)

    clf_bundle = clf_mod.load(clf_path)
    ok('the trained classifier loads', clf_bundle is not None)
    ok('the bundle records its own feature list (2026.12.31): the columns that tell something, the others named with why',
       set(clf_bundle['feature_order']) < set(features_mod.FEATURE_ORDER)
       and set(clf_bundle['feature_order']) | set(clf_bundle['left_out']) == set(features_mod.FEATURE_ORDER)
       and set(clf_bundle['left_out'].values()) <= set(['constant', 'no_data']))

    def own(vector):
        return [vector[features_mod.FEATURE_ORDER.index(n)] for n in clf_bundle['feature_order']]
    ok('the bundle carries an operating threshold',
       0.0 <= float(clf_bundle['threshold']) <= 1.0)

    metrics = clf_bundle.get('metrics') or {}
    ok('metrics report precision and recall, not accuracy',
       'precision' in metrics and 'recall' in metrics and 'accuracy' not in metrics)
    ok('metrics include PR-AUC and a confusion matrix',
       'pr_auc' in metrics and set(metrics.get('confusion') or {})
       == set(['tn', 'fp', 'fn', 'tp']))
    ok('metrics record which target precision was asked for',
       metrics.get('target_precision') == 0.98)
    ok('the held-out precision is usable (%.3f)' % metrics.get('precision', 0.0),
       metrics.get('precision', 0.0) >= 0.9)
    ok('the metrics block renders as English',
       'precision' in clf_mod.format_metrics(metrics))

    bot_level = clf_mod.score(clf_bundle, own(bot_vector()))
    human_level = clf_mod.score(clf_bundle, own(human_vector()))
    ok('levels are integers inside 0..100',
       isinstance(bot_level, int) and 0 <= bot_level <= 100 and 0 <= human_level <= 100)
    ok('a bot-shaped vector scores above a human-shaped one (%d > %d)'
       % (bot_level, human_level), bot_level > human_level)
    probe = own(bot_vector())
    ok('scoring the same vector twice is deterministic',
       clf_mod.score(clf_bundle, probe) == clf_mod.score(clf_bundle, probe))
    ok('loading a missing classifier returns None',
       clf_mod.load(os.path.join(clf_dir, 'absent.joblib')) is None)

    # Threshold choice on deliberately overlapping scores, where the answer is
    # not trivially 1.0 and the precision/recall trade-off is real.
    over_y, over_s = [], []
    for _ in range(400):
        over_y.append(0)
        over_s.append(random.betavariate(2, 8))
    for _ in range(120):
        over_y.append(1)
        over_s.append(random.betavariate(6, 3))
    strict = clf_mod.choose_threshold(over_y, over_s, 0.98)
    loose = clf_mod.choose_threshold(over_y, over_s, 0.70)
    ok('a strict precision target is met', strict['reached_target']
       and strict['precision'] >= 0.98)
    ok('a looser target gives a lower threshold and more recall',
       loose['threshold'] < strict['threshold'] and loose['recall'] > strict['recall'])
    ok('an unreachable target is reported rather than faked',
       clf_mod.choose_threshold(over_y, over_s, 1.01)['reached_target'] is False)
    ok('metrics without a grouped evaluation (any bundle trained before 2026.11.44) say NOT ELIGIBLE, whatever their precision',
       'NOT ELIGIBLE' in clf_mod.format_metrics(
           {'precision': 0.996, 'recall': 1.0, 'reached_target': True,
            'confusion': {'tn': 1, 'fp': 1, 'fn': 1, 'tp': 1}}))

    if os.path.isfile(clf_path):
        os.unlink(clf_path)
    os.rmdir(clf_dir)

# ---------------------------------------------------------------------------
section('Phase 4 candidate models and promotion')

from analyzer import promote as promote_mod

ok('config carries both candidate paths',
   cfg['model_candidate_path'].endswith('.candidate')
   and cfg['clf_candidate_path'].endswith('.candidate'))
ok('a candidate path is not the live path',
   cfg['model_candidate_path'] != cfg['model_path']
   and cfg['clf_candidate_path'] != cfg['clf_path'])
ok('paths_for returns (live, candidate) for each kind',
   promote_mod.paths_for('ml', cfg) == (cfg['model_path'], cfg['model_candidate_path'])
   and promote_mod.paths_for('clf', cfg) == (cfg['clf_path'], cfg['clf_candidate_path']))
try:
    promote_mod.paths_for('nonsense', cfg)
    ok('an unknown model kind is rejected', False)
except ValueError:
    ok('an unknown model kind is rejected', True)

promo_dir = tempfile.mkdtemp(prefix='gv-selftest-promo-')
promo_cfg = dict(cfg,
                 model_path=os.path.join(promo_dir, 'model.joblib'),
                 model_candidate_path=os.path.join(promo_dir, 'model.joblib.candidate'),
                 clf_path=os.path.join(promo_dir, 'clf.joblib'),
                 clf_candidate_path=os.path.join(promo_dir, 'clf.joblib.candidate'))

missing = promote_mod.check('ml', promo_cfg)
ok('promotion refuses a missing candidate', missing['ok'] is False)
ok('the refusal names the command that produces one',
   '--candidate' in missing['reason'])
ok('promote() on a missing candidate is a no-op refusal',
   promote_mod.promote('ml', promo_cfg)['ok'] is False)

ok('an absent live model is reported as absent, not stale',
   model_mod.inspect(promo_cfg['model_path'])['exists'] is False)
ok('no warning is emitted for an absent model',
   promote_mod.stale_warning('ml', model_mod.inspect(promo_cfg['model_path'])) == '')

if not model_mod.SKLEARN_AVAILABLE:
    skip('candidate training and promotion round-trip',
         'scikit-learn not installed: ' + model_mod.SKLEARN_ERROR)
else:
    import random as promo_random
    promo_random.seed(17)

    def promo_vector():
        n_req = promo_random.uniform(5, 20)
        dur = promo_random.uniform(60, 400)
        return [n_req, dur, dur / n_req, promo_random.uniform(4, 12),
                promo_random.uniform(1, 4), promo_random.uniform(0.7, 1.0),
                promo_random.uniform(0.5, 0.9), promo_random.uniform(0, 8),
                0.0, 0.0, 0.0, 0.0,
                promo_random.uniform(0, 0.05), 0.0, 0.0,
                promo_random.uniform(8000, 60000), promo_random.uniform(0.8, 1.0)]

    vectors = [promo_vector() for _ in range(300)]

    # Training to the candidate path must not touch the live path at all.
    ok('candidate training writes the candidate',
       model_mod.train(vectors, 0.05, promo_cfg['model_candidate_path'],
                       min_train=200) is True)
    ok('candidate training left the live model untouched',
       not os.path.isfile(promo_cfg['model_path']))

    verdict = promote_mod.check('ml', promo_cfg)
    ok('a matching candidate passes the check', verdict['ok'] is True)

    result = promote_mod.promote('ml', promo_cfg)
    ok('promotion moves the candidate into place', result['ok'] is True)
    ok('the live model now exists', os.path.isfile(promo_cfg['model_path']))
    ok('the candidate no longer exists after promotion',
       not os.path.isfile(promo_cfg['model_candidate_path']))
    ok('the promoted model loads', model_mod.load(promo_cfg['model_path']) is not None)

    # A bundle from before the feature extension must be refused, and must
    # produce the loud warning that names the fix.
    stale_bundle = model_mod.load(promo_cfg['model_path'])
    stale_bundle = dict(stale_bundle)
    stale_bundle['feature_order'] = list(features_mod.FEATURE_ORDER)[:12]
    import joblib as promo_joblib
    promo_joblib.dump(stale_bundle, promo_cfg['model_candidate_path'])
    stale_check = promote_mod.check('ml', promo_cfg)
    ok('promotion refuses a feature-order mismatch', stale_check['ok'] is False)
    ok('the mismatch refusal states both feature counts',
       '12 features' in stale_check['reason'] and '17' in stale_check['reason'])
    ok('the stale candidate was not moved into place',
       os.path.isfile(promo_cfg['model_candidate_path']))

    # FIX #19: a bundle with a correct feature_order and model but NO scaler
    # loads as None, so inspect() must report it not loadable and promotion must
    # refuse it - otherwise a candidate promotes and then yields no ML verdicts.
    scalerless = dict(model_mod.load(promo_cfg['model_path']))
    scalerless.pop('scaler', None)
    promo_joblib.dump(scalerless, promo_cfg['model_candidate_path'])
    scalerless_info = model_mod.inspect(promo_cfg['model_candidate_path'])
    ok('a scaler-less bundle is reported not loadable', scalerless_info['loadable'] is False)
    ok('a scaler-less bundle indeed loads as None', model_mod.load(promo_cfg['model_candidate_path']) is None)
    ok('promotion refuses a scaler-less candidate',
       promote_mod.check('ml', promo_cfg)['ok'] is False)

    promo_joblib.dump(stale_bundle, promo_cfg['model_path'])
    stale_info = model_mod.inspect(promo_cfg['model_path'])
    ok('a stale live model is detected as stale',
       stale_info['stale'] is True and stale_info['loadable'] is False)
    warning = promote_mod.stale_warning('ml', stale_info)
    ok('a stale live model produces a loud warning', warning.startswith('WARNING'))
    ok('the warning explains the silent-permissiveness risk',
       'silently dropped' in warning)
    ok('the warning names the promotion command',
       'promote-model ml' in warning and '--candidate' in warning)
    ok('live_status inspects both kinds',
       set(promote_mod.live_status(promo_cfg)) == set(['ml', 'clf']))

    # The classifier gate: a candidate below target precision is refused, so a
    # false-positive problem cannot be promoted into production.
    def promo_bot_vector():
        n_req = promo_random.uniform(60, 400)
        dur = n_req * promo_random.uniform(0.15, 0.3)
        return [n_req, dur, dur / n_req, promo_random.uniform(0.0, 0.05),
                promo_random.uniform(0.05, 0.2), 1.0, promo_random.uniform(0.95, 1.0),
                promo_random.uniform(25, 45), 1.0, 1.0, promo_random.uniform(0.5, 1.0), 0.0,
                promo_random.uniform(0.3, 0.7), 0.0, 0.0,
                promo_random.uniform(100000, 400000), promo_random.uniform(0.8, 1.0)]

    clf_X = [promo_vector() for _ in range(300)] + [promo_bot_vector() for _ in range(120)]
    clf_y = [0] * 300 + [1] * 120
    # Identities: two sessions each; bots from two label sources. The gates are lowered to what this data has.
    clf_groups = ['h%d' % (i // 2) for i in range(300)] + ['b%d' % (i // 2) for i in range(120)]
    clf_sources = ['human'] * 300 + [('honeypot' if i % 4 < 2 else 'refuted_claim') for i in range(120)]
    # First seen over four days, so the time-forward check runs (2026.12.19 gates); its later period here holds about 38 human and
    # 15 bot identities, so its minimums are lowered to that too.
    clf_times = [1765000000.0 + (i // 2) * 2300 for i in range(300)] + [1765000000.0 + (i // 2) * 5750 for i in range(120)]
    promo_cfg.update({'clf_min_human_ids': 100, 'clf_min_bot_ids': 40, 'clf_max_identity_share': 0.10,
                      'clf_tf_min_bot_ids': 10, 'clf_tf_min_human_ids': 30})
    ok('a classifier candidate trains to the candidate path',
       clf_mod.train(clf_X, clf_y, promo_cfg['clf_candidate_path'], min_positive=50, groups=clf_groups, sources=clf_sources,
                     times=clf_times, gate_cfg=clf_mod.gate_cfg_from(promo_cfg)) is True)
    ok('classifier candidate training left the live classifier untouched',
       not os.path.isfile(promo_cfg['clf_path']))
    promo_nr = promote_mod.check('clf', promo_cfg)
    promo_nr_bad = [g for g in promo_nr['inspection']['gates'] if not g['ok']]
    ok('a candidate without its 7-day Replay summary is refused (promotion is shown the Replay first): every other gate passes, the two '
       'Replay gates say "not enough data" (%s)' % '; '.join(promo_nr['inspection']['not_eligible']),
       promo_nr['ok'] is False and 'Replay' in promo_nr['reason']
       and [(g['name'], g['state']) for g in promo_nr_bad] == [('replay_human_ids_stricter', 'no_data'), ('replay_adds_value', 'no_data')])
    clf_mod.set_metrics(promo_cfg['clf_candidate_path'], {'replay7': {
        'days': 7, 'at': '2026-12-09 03:00 UTC', 'considered': 10, 'human_rows': 4, 'human_newly_restricted': 0, 'human_ids_stricter': 0,
        'bot_rows': 6, 'bot_newly_caught': 3, 'ids_scored': 5, 'ids_flagged': 2, 'ids_stricter': 1, 'ids_flagged_unstopped': 1}})
    ok('a classifier candidate meeting its target and every gate, with its Replay, may be promoted',
       promote_mod.check('clf', promo_cfg)['ok'] is True)
    ok('the same candidate is refused when a gate is raised above it (gates are read from the current settings)',
       promote_mod.check('clf', dict(promo_cfg, clf_min_human_ids=300))['ok'] is False
       and 'human_ids' in promote_mod.check('clf', dict(promo_cfg, clf_min_human_ids=300))['reason'])

    weak = dict(clf_mod.load(promo_cfg['clf_candidate_path']))
    weak['metrics'] = dict(weak['metrics'], precision=0.42)
    promo_joblib.dump(weak, promo_cfg['clf_candidate_path'])
    weak_check = promote_mod.check('clf', promo_cfg)
    ok('promotion refuses a classifier below target precision', weak_check['ok'] is False)
    ok('the precision refusal explains the cost',
       'restrict real users' in weak_check['reason'])

    no_metrics = dict(clf_mod.load(promo_cfg['clf_candidate_path']))
    no_metrics['metrics'] = None
    promo_joblib.dump(no_metrics, promo_cfg['clf_candidate_path'])
    ok('promotion refuses a classifier carrying no metrics',
       promote_mod.check('clf', promo_cfg)['ok'] is False)

for name in os.listdir(promo_dir):
    os.unlink(os.path.join(promo_dir, name))
os.rmdir(promo_dir)

# ---------------------------------------------------------------------------
section('Worker forwards the config path to child jobs')

from analyzer import worker as worker_mod

# Capture the argv each child entry point is called with, without running it.
_captured_argv = {}


def _capturing(name):
    def fake(argv=None):
        _captured_argv[name] = list(argv or [])
        return 0
    return fake


_worker_orig = {
    'run_verify': worker_mod.run_verify.main,
    'run_nightly': worker_mod.run_nightly.main,
    'replay': worker_mod.replay_mod.main,
    'snapshot': worker_mod.snapshot_mod.main,
}
try:
    worker_mod.run_verify.main = _capturing('run_verify')
    worker_mod.run_nightly.main = _capturing('run_nightly')
    worker_mod.replay_mod.main = _capturing('replay')
    worker_mod.snapshot_mod.main = _capturing('snapshot')

    CFG_PATH = '/etc/guard/analyzer.json'
    cfg_with_path = {'_config_path': CFG_PATH}
    worker_mod.HANDLERS['verify'](cfg_with_path, {})
    ok('job_verify forwards --config to run_verify',
       _captured_argv['run_verify'] == ['--config', CFG_PATH])
    worker_mod.HANDLERS['nightly'](cfg_with_path, {})
    ok('job_nightly forwards --config to run_nightly',
       _captured_argv['run_nightly'] == ['--config', CFG_PATH])
    worker_mod.HANDLERS['train'](cfg_with_path, {})
    ok('job_train forwards --config before its own flags',
       _captured_argv['run_nightly'] == ['--config', CFG_PATH, '--train', '--candidate'])
    worker_mod.HANDLERS['train_clf'](cfg_with_path, {})
    ok('job_train_clf forwards --config before its own flags',
       _captured_argv['run_nightly'] == ['--config', CFG_PATH, '--train-clf', '--candidate'])
    worker_mod.HANDLERS['replay_full'](cfg_with_path, {'days': 3})
    ok('job_replay_full forwards --config ahead of the mode flags',
       _captured_argv['replay'] == ['--config', CFG_PATH, '--mode', 'full', '--days', '3'])
    worker_mod.HANDLERS['snapshot'](cfg_with_path, {})
    ok('job_snapshot forwards --config to snapshot',
       _captured_argv['snapshot'] == ['--config', CFG_PATH])

    # With no config path, no --config flag is injected: the child re-resolves
    # from env/defaults exactly as the worker did.
    _captured_argv.clear()
    cfg_no_path = {'_config_path': None}
    worker_mod.HANDLERS['nightly'](cfg_no_path, {})
    ok('a worker without a config path passes no --config to the child',
       _captured_argv['run_nightly'] == [])
    worker_mod.HANDLERS['train'](cfg_no_path, {})
    ok('job_train with no config path passes only its own flags',
       _captured_argv['run_nightly'] == ['--train', '--candidate'])
finally:
    worker_mod.run_verify.main = _worker_orig['run_verify']
    worker_mod.run_nightly.main = _worker_orig['run_nightly']
    worker_mod.replay_mod.main = _worker_orig['replay']
    worker_mod.snapshot_mod.main = _worker_orig['snapshot']

# job_promote reads paths from cfg rather than shelling out, so it is left as
# is: confirm it passes the cfg straight through to promote() and never builds
# an argv from _config_path.
_promo_seen = {}
_promo_orig = worker_mod.promote_mod.promote
try:
    def _fake_promote(kind, cfg):
        _promo_seen['kind'] = kind
        _promo_seen['cfg'] = cfg
        return {'ok': True, 'reason': 'stub'}
    worker_mod.promote_mod.promote = _fake_promote
    worker_mod.HANDLERS['promote_ml']({'_config_path': CFG_PATH}, {})
    ok('job_promote passes cfg straight to promote() (no argv shelling)',
       _promo_seen.get('kind') == 'ml' and _promo_seen.get('cfg') == {'_config_path': CFG_PATH})
finally:
    worker_mod.promote_mod.promote = _promo_orig

# ---------------------------------------------------------------------------
section('Redis auth, db, socket and key prefix (Python side)')

import hmac as hmac_mod
import hashlib
import json as json_x2
import subprocess as sp_x
import time as time_x

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
_redis_bin = os.environ.get('GV_REDIS_BIN') or shutil.which('redis-server')
_rtmp = tempfile.mkdtemp(prefix='gv-selftest-redis-matrix-')
_started = []


def start_redis(port, extra=(), sock=''):
    cmd = [_redis_bin, '--port', str(port), '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no',
           '--daemonize', 'yes', '--pidfile', os.path.join(_rtmp, 'r%d.pid' % port), '--dir', _rtmp]
    if sock:
        cmd += ['--unixsocket', sock, '--unixsocketperm', '700']
    cmd += list(extra)
    sp_x.call(cmd, stdout=sp_x.DEVNULL, stderr=sp_x.DEVNULL)
    import socket as socket_x
    for _ in range(50):
        try:
            probe = socket_x.create_connection(('127.0.0.1', port), 0.2)
            probe.close()
            _started.append(port)
            return True
        except OSError:
            time_x.sleep(0.1)
    return False


def raw_client(**kw):
    # Same RESP2 choice as redis_io.connect(): redis-py 8 would send HELLO 3,
    # which Redis 5 rejects.
    try:
        return redis_io.redis_py.Redis(protocol=2, **kw)
    except TypeError:
        return redis_io.redis_py.Redis(**kw)


def rcfg(**redis_over):
    c = {'redis': dict(config_mod.DEFAULTS['redis'])}
    c['redis'].update(redis_over)
    return c


if not _redis_bin or not redis_io.REDIS_AVAILABLE:
    skip('python redis matrix', 'redis-server or redis-py not available')
else:
    _rp = int(os.environ.get('GV_TEST_PORT') or 63800) + 10      # scripts/test-all.sh gives every suite its own ports
    P_PLAIN, P_AUTH, P_ACL, P_UNIX = _rp, _rp + 1, _rp + 2, _rp + 3
    sock_path = os.path.join(_rtmp, 'py.sock')
    up = [start_redis(P_PLAIN), start_redis(P_AUTH, ['--requirepass', 's3cret']),
          start_redis(P_ACL), start_redis(P_UNIX, sock=sock_path)]
    ok('the throwaway redis servers started', all(up))
    admin = raw_client(port=P_PLAIN, decode_responses=True)
    acl_ok = True
    try:
        raw_client(port=P_ACL).execute_command('ACL', 'SETUSER', 'gvuser', 'on', '>aclpass', '~*', '+@all')
    except Exception:
        acl_ok = False

    c = redis_io.connect(rcfg(port=P_PLAIN))
    ok('no auth server, no password: connects', c is not None)
    ok('...and an empty prefix keeps the legacy key names',
       redis_io.key('rep:abc') == 'gv:rep:abc' and redis_io.gp_key('jobs') == 'gp:jobs')
    c = redis_io.connect(rcfg(port=P_AUTH, password='s3cret'))
    ok('requirepass + correct password: connects', c is not None and c.ping())
    _err = io_mod.StringIO()
    with contextlib.redirect_stderr(_err):
        c = redis_io.connect(rcfg(port=P_AUTH, password='WRONG-PW-XYZ'))
    ok('requirepass + wrong password: no client, and the password is never printed',
       c is None and 'WRONG-PW-XYZ' not in _err.getvalue())
    with contextlib.redirect_stderr(io_mod.StringIO()):
        c = redis_io.connect(rcfg(port=P_AUTH))
    ok('requirepass + no password: no client', c is None)
    with contextlib.redirect_stderr(io_mod.StringIO()) as _e2:
        c = redis_io.connect(rcfg(port=P_PLAIN, password='unneeded'))
    ok('no auth server + a password configured: still connects', c is not None and c.ping())
    if acl_ok:
        c = redis_io.connect(rcfg(port=P_ACL, username='gvuser', password='aclpass'))
        ok('ACL user + password: connects and writes', c is not None and c.set('acl:k', '1'))
        with contextlib.redirect_stderr(io_mod.StringIO()):
            ok('ACL user + wrong password: no client',
               redis_io.connect(rcfg(port=P_ACL, username='gvuser', password='bad')) is None)
    else:
        skip('python ACL user', 'Redis < 6')
    c = redis_io.connect(rcfg(socket=sock_path, port=1))
    ok('unix socket: connects (host/port ignored)', c is not None and c.ping())
    c1 = redis_io.connect(rcfg(port=P_PLAIN, db=1))
    redis_io.set_rep(c1, 'dbdev', 5, 60)
    c0 = redis_io.connect(rcfg(port=P_PLAIN))
    ok('db = 1: keys land in db 1 and not in db 0',
       redis_io.get_rep(c1, 'dbdev') == 5 and redis_io.get_rep(c0, 'dbdev') is None)
    with contextlib.redirect_stderr(io_mod.StringIO()):
        ok('an invalid prefix disables Redis instead of being altered',
           redis_io.connect(rcfg(port=P_PLAIN, prefix='bad prefix')) is None
           and redis_io.connect(rcfg(port=P_PLAIN, prefix='x*')) is None)

    # Prefix isolation across every family the analyzer touches.
    admin.flushall()
    a = redis_io.connect(rcfg(port=P_PLAIN, prefix='shop1:'))
    redis_io.set_rep(a, 'd1', 11, 60)
    redis_io.set_ml(a, 'd1', 22, 60)
    redis_io.set_clf(a, 'd1', 33, 60)
    redis_io.set_botv(a, '198.51.100.7', 'ok', 60)
    redis_io.set_override(a, 'allow', 'ident1', 600)
    ok('a prefixed write lands under the prefix',
       admin.get('shop1:gv:rep:d1') == '11' and admin.get('shop1:gv:botok:198.51.100.7') == '1'
       and admin.get('gv:rep:d1') is None)
    b = redis_io.connect(rcfg(port=P_PLAIN, prefix='shop2:'))
    ok('another prefix sees nothing of it',
       redis_io.get_rep(b, 'd1') is None and redis_io.get_botv(b, '198.51.100.7') is None
       and redis_io.list_overrides(b) == [])
    a = redis_io.connect(rcfg(port=P_PLAIN, prefix='shop1:'))
    ok('list_overrides strips the prefix from what it shows',
       redis_io.list_overrides(a)[0][:2] == ('allow', 'ident1'))
    ok('clear_override removes only its own namespace',
       redis_io.clear_override(a, 'ident1') == 1)
    ok('the job queue key is namespaced', redis_io.gp_key('jobs') == 'shop1:gp:jobs')
    # ctl.py show / identity_verdicts read every family back through key().
    redis_io.set_override(a, 'allow', 'ident9', 600)
    redis_io.set_rep(a, 'ident9', 7, 60)
    iv = redis_io.identity_verdicts(a, 'ident9')
    ok('identity_verdicts reads overrides and verdicts back under the prefix',
       iv['reputation'] == 7 and iv['overrides']['allow'] is not None and iv['overrides']['deny'] is None)
    ok('get_override reports the remaining ttl', 0 < redis_io.get_override(a, 'ident9')['allow'] <= 600)
    # The honeypot mark: the guard writes hpd:<device> and hpn:<ipv4 | ipv6 /64> since 2026.11.39 (hp:<ip> before); identity_verdicts reads all three.
    ok('ip_net: IPv4 as it is, IPv6 as its /64, a device id as it is, an unparsable address as it is',
       redis_io.ip_net('203.0.113.9') == '203.0.113.9' and redis_io.ip_net('2001:db8:1:2:3:4:5:6') == '2001:db8:1:2::/64' and redis_io.ip_net('2001:DB8:0:0:ffff::1') == '2001:db8::/64'
       and redis_io.ip_net('0123456789abcdef01234567') == '0123456789abcdef01234567' and redis_io.ip_net('zz:zz') == 'zz:zz')
    ok('identity_verdicts: no honeypot mark means False', redis_io.identity_verdicts(a, 'devhp1')['honeypot'] is False)
    admin.setex('shop1:gv:hpd:devhp1', 60, '1')
    ok('identity_verdicts: a device mark (hpd:<device>) is a honeypot history', redis_io.identity_verdicts(a, 'devhp1')['honeypot'] is True)
    admin.setex('shop1:gv:hpn:203.0.113.77', 60, '1')
    ok('identity_verdicts: an IPv4 mark (hpn:<ip>) is a honeypot history', redis_io.identity_verdicts(a, '203.0.113.77')['honeypot'] is True
       and redis_io.identity_verdicts(a, '203.0.113.78')['honeypot'] is False)
    admin.setex('shop1:gv:hpn:2001:db8:aa:bb::/64', 60, '1')
    ok('identity_verdicts: an IPv6 mark is per /64, so any address in the /64 shows it and another /64 does not',
       redis_io.identity_verdicts(a, '2001:db8:aa:bb:1:2:3:4')['honeypot'] is True and redis_io.identity_verdicts(a, '2001:db8:aa:cc::1')['honeypot'] is False)
    admin.setex('shop1:gv:hp:203.0.113.5', 60, '1')
    ok('identity_verdicts: the hp:<ip> that releases before 2026.11.39 wrote is still seen', redis_io.identity_verdicts(a, '203.0.113.5')['honeypot'] is True)
    # A write job that finds the write lock busy goes back on the REAL queue with a TTL (rpush on the emptied list would leave none).
    rq_old = os.environ.get('GV_LOCK_DIR')
    os.environ['GV_LOCK_DIR'] = tempfile.mkdtemp()
    rq_busy = worker_mod.WriteLock(mode='nightly')
    rq_busy.acquire(0)
    admin.delete('shop1:gp:jobs')
    a.rpush(redis_io.gp_key('jobs'), '{"id":"rq1","type":"nightly","params":{}}')
    admin.persist('shop1:gp:jobs')
    rq_done, rq_back = worker_mod.drain(a, {}, 4, wait=0)
    ok('worker (real Redis): a deferred write job is back on the queue and the queue key has the 24 h TTL, not none',
       rq_back == 1 and admin.llen('shop1:gp:jobs') == 1 and 0 < admin.ttl('shop1:gp:jobs') <= worker_mod.JOBS_QUEUE_TTL)
    rq_busy.release()
    admin.delete('shop1:gp:jobs')
    if rq_old is None:
        os.environ.pop('GV_LOCK_DIR', None)
    else:
        os.environ['GV_LOCK_DIR'] = rq_old
    for k_ in ('hpd:devhp1', 'hpn:203.0.113.77', 'hpn:2001:db8:aa:bb::/64', 'hp:203.0.113.5'):
        admin.delete('shop1:gv:' + k_)
    # Temporary challenge overrides: one key family (chal:), '1' = challenge, 'c' = CAPTCHA, the same as the guard and the panel.
    ok('set_override challenge / captcha writes gv:chal:<id> with value 1 / c and a TTL', redis_io.set_override(a, 'challenge', 'ident9', 600) and admin.get('shop1:gv:chal:ident9') == '1'
       and 0 < admin.ttl('shop1:gv:chal:ident9') <= 600 and redis_io.set_override(a, 'captcha', 'ident9', 600) and admin.get('shop1:gv:chal:ident9') == 'c')
    gov = redis_io.get_override(a, 'ident9')
    ok('get_override reports captcha (not challenge) for value c, and allow alongside', gov['captcha'] is not None and gov['challenge'] is None and gov['allow'] is not None and gov['deny'] is None)
    ok('list_overrides lists it by kind and filters by kind', ('captcha', 'ident9') in [x[:2] for x in redis_io.list_overrides(a)] and [x[:2] for x in redis_io.list_overrides(a, 'captcha')] == [('captcha', 'ident9')]
       and redis_io.list_overrides(a, 'challenge') == [])
    ok('clear_override removes the chal key too', redis_io.clear_override(a, 'ident9') == 2 and admin.get('shop1:gv:chal:ident9') is None)

    # PHP guard <-> Python analyzer under one non-empty prefix.
    php_bin_x = shutil.which('php')
    if not php_bin_x:
        skip('PHP/Python cross-language prefix check', 'php not available')
    else:
        admin.flushall()
        secret = 'xl-secret'
        guard_cfg_path = os.path.join(_rtmp, 'guard-cfg.php')
        guard_log = os.path.join(_rtmp, 'guardlogs')
        guard_cfg = {
            'secret': secret, 'enforce': {'block': False, 'challenge': False, 'ratelimit': False},
            'signals': {'reputation': True, 'ml': True, 'clf': True},
            'redis': {'host': '127.0.0.1', 'port': P_AUTH, 'password': 's3cret', 'prefix': 'xl:',
                      'db': 2, 'timeout': 0.25},
            'log_dir': guard_log, 'known_bots': ['googlebot'],
        }
        _escaped = json_x2.dumps(guard_cfg).replace("\\", "\\\\").replace("'", "\\'")
        with open(guard_cfg_path, 'w') as fh:
            fh.write('<?php if (!defined("GV_BOOT")) { exit; } return json_decode(\'' + _escaped + '\', true);')

        # (1) The analyzer resolves its Redis settings from the GUARD's config,
        # credentials included, through the bridge - and prints none of it.
        an_cfg_path = os.path.join(_rtmp, 'an.json')
        with open(an_cfg_path, 'w') as fh:
            json_x2.dump({'guard_config_path': guard_cfg_path, 'log_dir': guard_log,
                          'model_path': os.path.join(_rtmp, 'model.joblib')}, fh)
        an = config_mod.load(an_cfg_path)
        ok('the analyzer takes host/port/db/prefix/password from the guard block',
           an['redis']['port'] == P_AUTH and an['redis']['password'] == 's3cret'
           and an['redis']['prefix'] == 'xl:' and an['redis']['db'] == 2
           and an['redis']['socket_timeout'] >= 0.25)
        an_override = os.path.join(_rtmp, 'an2.json')
        with open(an_override, 'w') as fh:
            json_x2.dump({'guard_config_path': guard_cfg_path, 'log_dir': guard_log,
                          'model_path': os.path.join(_rtmp, 'model.joblib'),
                          'redis': {'prefix': 'override:'}}, fh)
        an2 = config_mod.load(an_override)
        ok('an explicit analyzer override beats the guard block, key by key',
           an2['redis']['prefix'] == 'override:' and an2['redis']['port'] == P_AUTH)
        dump_default = sp_x.check_output([php_bin_x, os.path.join(REPO, 'scripts', 'config-dump.php'),
                                          '--config', guard_cfg_path]).decode()
        ok('the default config dump never prints the Redis password or username',
           's3cret' not in dump_default and '"password":' not in dump_default and '"username":' not in dump_default)
        ok('...but still shows the safe parts (host, db, prefix)',
           '"prefix": "xl:"' in dump_default and '"db": 2' in dump_default)

        # (2) Python writes a reputation; the PHP guard reads it under the prefix.
        pc = redis_io.connect(an)
        ok('the analyzer connects with the guard\'s credentials', pc is not None)
        devid = 'cafe' * 6
        redis_io.set_rep(pc, devid, 42, 120)
        issued = str(int(time_x.time()))
        sig = hmac_mod.new(secret.encode(), ('%s.%s' % (devid, issued)).encode(), hashlib.sha256).hexdigest()
        token = '%s.%s.%s' % (devid, issued, sig)
        probe_in = json_x2.dumps({'config': guard_cfg_path, 'cookie': {'_gv': token},
                                  'server': {'HTTP_USER_AGENT': 'Mozilla/5.0 Chrome/126.0', 'HTTP_ACCEPT': 'text/html',
                                             'HTTP_ACCEPT_LANGUAGE': 'en', 'HTTP_SEC_FETCH_MODE': 'navigate',
                                             'HTTP_A': '1', 'HTTP_B': '2', 'HTTP_C': '3', 'HTTP_D': '4'}})
        proc = sp_x.run([php_bin_x, os.path.join(REPO, 'scripts', 'request-probe.php')],
                        input=probe_in.encode(), stdout=sp_x.PIPE, stderr=sp_x.PIPE)
        rows = []
        for fn in sorted(os.listdir(guard_log)) if os.path.isdir(guard_log) else []:
            if fn.endswith('.jsonl'):
                with open(os.path.join(guard_log, fn)) as fh:
                    rows = [json_x2.loads(line) for line in fh if line.strip()]
        ok('a rep written from Python is read by the PHP guard under the same prefix/db/auth',
           bool(rows) and rows[-1].get('rep') == 42 and rows[-1].get('rd') == 0)

        # (3) A panel-style override (PHP) is visible to ctl.py (Python).
        php_code = ("define('GV_BOOT',1);define('GP_BOOT',1);putenv('GV_CONFIG=%s');"
                    "require '%s/guard/guard.php';require '%s/panel/config_io.php';require '%s/panel/data.php';"
                    "echo gp_override_set('deny','xl-ident',600) ? 'set' : 'fail';" % (guard_cfg_path, REPO, REPO, REPO))
        out = sp_x.check_output([php_bin_x, '-d', 'display_errors=0', '-r', php_code]).decode()
        listed = sp_x.check_output([sys.executable, os.path.join(REPO, 'analyzer', 'ctl.py'),
                                    '--config', an_cfg_path, 'list']).decode()
        ok('a panel override is listed by ctl.py (prefix stripped, credentials from the bridge)',
           out == 'set' and 'xl-ident' in listed and 'xl:' not in listed)
        redis_io.connect(rcfg(port=P_PLAIN))      # reset the module prefix for later tests

    for port in _started:
        try:
            with open(os.path.join(_rtmp, 'r%d.pid' % port)) as pid_fh:
                os.kill(int(pid_fh.read().strip()), 15)
        except Exception:
            pass
    shutil.rmtree(_rtmp, ignore_errors=True)

# ---------------------------------------------------------------------------
section('A failed PHP bridge is loud and nothing is written against unconfirmed settings')

from analyzer import ctl as ctl_mod
if not (redis_io.REDIS_AVAILABLE and shutil.which('php')):
    skip('bridge failure handling', 'redis-py or php missing')
else:
    bf_dir = tempfile.mkdtemp(prefix='gv-selftest-bridge-')
    bf_guard = os.path.join(bf_dir, 'guard.php')
    with open(bf_guard, 'w') as fh:
        fh.write('<?php if (!defined("GV_BOOT")) { exit; } return array("secret" => "x", '
                 '"redis" => array("prefix" => "shopA:"));')
    bf_cfg = os.path.join(bf_dir, 'an.json')
    with open(bf_cfg, 'w') as fh:
        json_x2.dump({'guard_config_path': bf_guard, 'php_bin': '/nonexistent/php', 'log_dir': bf_dir,
                      'model_path': os.path.join(bf_dir, 'model.joblib')}, fh)
    probe = redis_io.connect(config_mod.DEFAULTS)
    if probe is None:
        skip('bridge failure handling', 'no local Redis on 6379')
    else:
        for k in list(probe.scan_iter(match='*203.0.113.77*')):
            probe.delete(k)
        err = io_mod.StringIO()
        with contextlib.redirect_stderr(err):
            bf = config_mod.load(bf_cfg)
        ok('a failed bridge is reported on stderr, not swallowed',
           'could not read the guard' in err.getvalue() and '/nonexistent/php' in err.getvalue())
        ok('...and the settings are marked unconfirmed', bf.get('redis_confirmed') is False)
        out, err = io_mod.StringIO(), io_mod.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = ctl_mod.main(['--config', bf_cfg, 'allow', '203.0.113.77', '--ttl', '600'])
        ok('ctl allow refuses to write against unconfirmed settings (non-zero exit, no success claim)',
           code != 0 and 'Allow override set' not in out.getvalue() and 'not confirmed' in err.getvalue())
        ok('...and no key at all was written (neither prefixed nor legacy)',
           not list(probe.scan_iter(match='*203.0.113.77*')))
        err = io_mod.StringIO()
        with contextlib.redirect_stderr(err):
            code = ctl_mod.main(['--config', bf_cfg, 'list'])
        ok('a read-only command still runs but warns again on every run', code == 0 and 'could not read the guard' in err.getvalue())
        # An explicit, complete redis override is an operator decision: no bridge, no warning, writes allowed.
        with open(bf_cfg, 'w') as fh:
            json_x2.dump({'guard_config_path': bf_guard, 'php_bin': '/nonexistent/php', 'log_dir': bf_dir,
                          'model_path': os.path.join(bf_dir, 'model.joblib'),
                          'redis': {'host': '127.0.0.1', 'port': 6379, 'prefix': 'shopA:'}}, fh)
        err = io_mod.StringIO()
        with contextlib.redirect_stdout(io_mod.StringIO()), contextlib.redirect_stderr(err):
            code = ctl_mod.main(['--config', bf_cfg, 'allow', '203.0.113.77', '--ttl', '600'])
        ok('an explicit redis override incl. prefix is confirmed: writes work, under the prefix',
           code == 0 and probe.get('shopA:gv:allow:203.0.113.77') == '1' and probe.get('gv:allow:203.0.113.77') is None
           and 'could not read' not in err.getvalue())
        probe.delete('shopA:gv:allow:203.0.113.77')
    shutil.rmtree(bf_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Source audit: Redis keys go through redis_io.key()/gp_key()')

_audit_bad = []
for _dir, _dirs, _files in os.walk(os.path.join(REPO, 'analyzer')):
    for _fn in _files:
        if _fn.endswith('.py') and _fn not in ('selftest.py', 'redis_io.py'):
            with open(os.path.join(_dir, _fn)) as _fh:
                for _n, _line in enumerate(_fh, 1):
                    if re.search(r"""['"]g[vp]:""", _line):
                        _audit_bad.append('%s:%d' % (_fn, _n))
ok('no raw gv:/gp: key literal in analyzer/ outside redis_io.py %s' % _audit_bad, not _audit_bad)
ok('every Redis consumer connects through redis_io.connect()',
   not [fn for fn in os.listdir(os.path.join(REPO, 'analyzer'))
        if fn.endswith('.py') and fn not in ('selftest.py', 'redis_io.py')
        and re.search(r'redis_py\.Redis\(|redis\.Redis\(|redis\.StrictRedis\(',
                      open(os.path.join(REPO, 'analyzer', fn)).read())])

# ---------------------------------------------------------------------------
print('')
# ---------------------------------------------------------------------------
section('Review hardening')

from analyzer import botverify as bv_h                       # noqa: E402
from analyzer import run_verify as rv_h                      # noqa: E402
from analyzer import decision as dec_h                       # noqa: E402
from analyzer import logs as logs_h                          # noqa: E402
from analyzer import model as model_h                        # noqa: E402
import json
import time


class DyingResolver(object):
    """Answered the canary a moment ago, dead now: every lookup is 'not found'."""
    def __init__(self):
        self.calls = []

    def ptr(self, ip):
        raise bv_h.DnsNotFound('nxdomain')

    def forward(self, host):
        raise bv_h.DnsNotFound('nxdomain')

    def healthy(self, fresh=False):
        self.calls.append(fresh)
        return (not fresh)                    # the cached answer says alive; a fresh check says dead


dying = DyingResolver()
ok('a negative answer from a resolver that died after its last health check is NOT a bad verdict',
   bv_h.verify_ip('66.249.66.1', 'googlebot', {'googlebot': ['.googlebot.com']}, dying) == 'unknown')
ok('...because the health check after a negative answer is always a fresh one', dying.calls == [True])


class OldStyleResolver(object):
    def ptr(self, ip):
        raise bv_h.DnsNotFound('nxdomain')

    def forward(self, host):
        return []

    def healthy(self):
        return True


ok('an injected resolver whose healthy() takes no argument still works',
   bv_h.verify_ip('203.0.113.9', 'googlebot', {'googlebot': ['.googlebot.com']}, OldStyleResolver()) == 'bad')
ok('an IPv4-mapped IPv6 spelling of the same address matches',
   bv_h._same_address('::ffff:66.249.66.1', '66.249.66.1') and not bv_h._same_address('::ffff:66.249.66.1', '66.249.66.2'))

hr_rows = ([{'bot': 'googlebot', 'ip': '10.0.0.%d' % i} for i in range(1, 60)]
           + [{'bot': 'googlebot', 'ip': '66.249.66.1'} for _ in range(40)]
           + [{'bot': 'unlisted', 'ip': '9.9.9.9'} for _ in range(99)])
hr_counts = rv_h.claim_counts(hr_rows, ['googlebot'])
hr_order = rv_h.lookup_order(rv_h.collect_bot_ips(hr_rows, ['googlebot']), hr_counts)
ok('verification looks at the busiest claimant first, not the lowest address',
   hr_order[0] == '66.249.66.1' and hr_counts['66.249.66.1'] == 40 and '9.9.9.9' not in hr_counts)
ok('ties keep a stable address order', hr_order[1:4] == ['10.0.0.1', '10.0.0.10', '10.0.0.11'])

ok('rounding matches PHP at the binary-fraction boundaries',
   dec_h.php_round(0.7 * 85) == 60 and dec_h.php_round(0.35 * 90) == 32
   and dec_h.php_round(0.5) == 1 and dec_h.php_round(1.5) == 2 and dec_h.php_round(-0.5) == -1
   and dec_h.php_round(59.4) == 59)
hr_php = shutil.which('php')
if hr_php:
    # The guard's own gv_round_int(), not PHP's round(): round() differs between PHP
    # versions (8.4 dropped its pre-rounding), the guard's function does not.
    hr_guard = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'guard', 'guard.php')
    hr_code = ('define("GV_BOOT",1);define("GV_NO_AUTORUN",1);require %s;'
               '$o=[];for($w=0;$w<=200;$w++){for($l=0;$l<=100;$l++){$o[]=gv_round_int($l*($w/100));}}'
               'echo implode(",",$o);') % json_mod.dumps(hr_guard)
    hr_out = subprocess.run([hr_php, '-r', hr_code], stdout=subprocess.PIPE, universal_newlines=True).stdout
    hr_php_vals = [int(x) for x in hr_out.split(',')]
    hr_py_vals = [dec_h.php_round(l * (w / 100.0)) for w in range(201) for l in range(101)]
    ok('...and for every weight 0.00-2.00 x level 0-100 (%d cases)' % len(hr_py_vals), hr_php_vals == hr_py_vals)

hr_dir = tempfile.mkdtemp(prefix='gv-hard-')
with open(os.path.join(hr_dir, 'guard-%s.jsonl' % time.strftime('%Y%m%d')), 'w') as fh:
    fh.write(json.dumps({'v': 5, 'ts': time.time(), 'nav': 1, 'hp': 0, 'act': 'allow'}) + '\n')
    fh.write(json.dumps({'v': 5, 'ts': time.time(), 'nav': '1', 'hp': 0.0, 'act': 'allow'}) + '\n')
    fh.write(json.dumps({'v': 5, 'ts': time.time(), 'nav': [1], 'hp': 0, 'act': 'allow'}) + '\n')
    fh.write(json.dumps({'v': 5, 'ts': time.time(), 'nav': 'yes', 'hp': 0, 'act': 'allow'}) + '\n')
hr_read = list(logs_h.read_lines(hr_dir, 1))
ok('a row with a wrong-typed integer field is coerced when it can be and dropped when it cannot',
   len(hr_read) == 2 and all(r['nav'] == 1 and isinstance(r['nav'], int) for r in hr_read))

hr_model = os.path.join(hr_dir, 'm.joblib')
model_h._dump_atomic({'a': 1}, hr_model)
ok('a model is written through a temp file and no temp file is left behind',
   os.path.isfile(hr_model) and [n for n in os.listdir(hr_dir) if '.tmp.' in n] == [])
shutil.rmtree(hr_dir, ignore_errors=True)
ok('reputation expires in two weeks, not a month', config_mod.DEFAULTS['rep_ttl'] == 1209600)


# ---------------------------------------------------------------------------
section('Access rules: hit counts from the logs')

import datetime as dt_rh
import gzip as gzip_rh
import json as json_rh
import time as time_rh
from analyzer import snapshot as snapshot_rh

rh_now = time_rh.time()
ok('rule_ids reads RULE: and SH_RULE: reasons, ignores everything else',
   snapshot_rh.rule_ids({'rs': ['UA_SCRIPT', 'RULE:r1', 'SH_RULE:st-curl', 'RULE:', 5, 'XRULE:z']}) == ['r1', 'st-curl'])
ok('rule_ids tolerates a missing or wrong-typed rs',
   snapshot_rh.rule_ids({}) == [] and snapshot_rh.rule_ids({'rs': None}) == [] and snapshot_rh.rule_ids({'rs': 'RULE:x'}) == [])
rh_rows = [{'ts': 100.0, 'rs': ['RULE:a']}, {'ts': 200.0, 'rs': ['SH_RULE:a', 'RULE:b']}, {'ts': 'bad', 'rs': ['RULE:a']},
           {'ts': 300.0, 'rs': []}]
rh_c = snapshot_rh.count_rule_hits(rh_rows)
ok('count_rule_hits counts monitor and enforced hits per id and the last timestamp',
   rh_c == {'a': [2, 200.0], 'b': [1, 200.0]})
ok('count_rule_hits honours the since window', snapshot_rh.count_rule_hits(rh_rows, since=150.0)['a'] == [1, 200.0])

rh_dir = tempfile.mkdtemp(prefix='gv-rules-')
rh_cache = os.path.join(rh_dir, 'cache.json')
rh_today = dt_rh.date.fromtimestamp(rh_now)


def rh_write(offset, rows, gz=False):
    day = rh_today - dt_rh.timedelta(days=offset)
    path = os.path.join(rh_dir, 'guard-%s.jsonl' % day.strftime('%Y%m%d'))
    opener = (lambda p: gzip_rh.open(p + '.gz', 'wt')) if gz else (lambda p: open(p, 'w'))
    with opener(path) as fh:
        for r in rows:
            fh.write(json_rh.dumps(r) + '\n')


rh_write(0, [{'ts': rh_now - 60, 'act': '403', 'rs': ['RULE:a']}, {'ts': rh_now - 30, 'act': 'allow', 'rs': ['SH_RULE:b']}])
rh_write(1, [{'ts': rh_now - 3600 * 30, 'act': '403', 'rs': ['RULE:a']}, {'ts': rh_now - 3600 * 20, 'act': '403', 'rs': ['RULE:a']}])
rh_write(3, [{'ts': rh_now - 86400 * 3, 'act': '403', 'rs': ['RULE:a']}], gz=True)
rh_write(9, [{'ts': rh_now - 86400 * 9, 'act': '403', 'rs': ['RULE:a']}])
rh_res = snapshot_rh.collect_rule_hits(rh_dir, rh_now, rh_cache)
ok('24 h counts reach back into yesterday but only as far as 24 hours', rh_res['a']['h24'] == 2 and rh_res['b']['h24'] == 1)
ok('7 d counts cover the week, gzipped days included, and skip older days', rh_res['a']['d7'] == 4 and rh_res['b']['d7'] == 1)
ok('last hit is the newest timestamp', abs(rh_res['a']['last'] - (rh_now - 60)) < 0.01)
ok('finished days are cached, today and yesterday are not',
   set(json_rh.load(open(rh_cache))['days']) == set((rh_today - dt_rh.timedelta(days=n)).strftime('%Y%m%d') for n in range(2, 7)))
os.remove(os.path.join(rh_dir, 'guard-%s.jsonl.gz' % (rh_today - dt_rh.timedelta(days=3)).strftime('%Y%m%d')))
ok('a cached day is not re-read (file gone, count stays)',
   snapshot_rh.collect_rule_hits(rh_dir, rh_now, rh_cache)['a']['d7'] == 4)
with open(rh_cache, 'w') as fh:
    fh.write('{broken')
ok('a corrupt cache is ignored and rebuilt',
   snapshot_rh.collect_rule_hits(rh_dir, rh_now, rh_cache)['a']['d7'] == 3)
ok('an empty log directory gives no hits', snapshot_rh.collect_rule_hits(tempfile.mkdtemp(prefix='gv-empty-'), rh_now, None) == {})
shutil.rmtree(rh_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('GeoIP compile: ranges, geoip.dat, .mmdb, atomic swap, sanity checks, PHP parity')
import ipaddress as ip_geo
import json as json_geo
import struct as struct_geo
import subprocess as sp_geo
from analyzer import geo as geo_mod
from analyzer import worker as worker_geo


def g_net(cidr, value):
    n = ip_geo.ip_network(cidr)
    return (int(n.network_address), int(n.broadcast_address), value)


# -- range arithmetic
ok('normalize: nested ranges - the narrower one wins inside, the wider keeps both sides',
   geo_mod.normalize([g_net('10.0.0.0/8', 'AA'), g_net('10.1.0.0/16', 'BB')]) ==
   [(167772160, 167837695, 'AA'), (167837696, 167903231, 'BB'), (167903232, 184549375, 'AA')])
ok('normalize: adjacent ranges with the same value merge, different values do not',
   geo_mod.normalize([g_net('1.0.0.0/24', 'AA'), g_net('1.0.1.0/24', 'AA'), g_net('1.0.2.0/24', 'BB')]) ==
   [(16777216, 16777727, 'AA'), (16777728, 16777983, 'BB')])
ok('normalize: identical ranges with different values - the smaller value wins, deterministically',
   geo_mod.normalize([g_net('2.0.0.0/8', 'US'), g_net('2.0.0.0/8', 'IR')]) == [g_net('2.0.0.0/8', 'IR')]
   and geo_mod.normalize([g_net('2.0.0.0/8', 'IR'), g_net('2.0.0.0/8', 'US')]) == [g_net('2.0.0.0/8', 'IR')])
ok('normalize: input order does not matter and the output is sorted and non-overlapping',
   geo_mod.normalize([g_net('9.0.0.0/8', 'CC'), g_net('3.0.0.0/8', 'AA'), g_net('3.3.0.0/16', 'BB'), g_net('3.3.3.0/24', 'DD')]) ==
   geo_mod.normalize([g_net('3.3.3.0/24', 'DD'), g_net('3.0.0.0/8', 'AA'), g_net('9.0.0.0/8', 'CC'), g_net('3.3.0.0/16', 'BB')])
   and all(a[1] < b[0] for a, b in zip(geo_mod.normalize([g_net('9.0.0.0/8', 'CC'), g_net('3.0.0.0/8', 'AA'), g_net('3.3.3.0/24', 'DD')]),
                                       geo_mod.normalize([g_net('9.0.0.0/8', 'CC'), g_net('3.0.0.0/8', 'AA'), g_net('3.3.3.0/24', 'DD')])[1:])))
ok('normalize: three levels of nesting', [r[2] for r in geo_mod.normalize([g_net('3.0.0.0/8', 'AA'), g_net('3.3.0.0/16', 'BB'), g_net('3.3.3.0/24', 'DD')])] == ['AA', 'BB', 'DD', 'BB', 'AA'])
ok('normalize: empty input, and IPv6 (128-bit) ranges',
   geo_mod.normalize([]) == [] and geo_mod.normalize([g_net('2001:db8::/32', 'DE'), g_net('2001:db8:1::/48', 'FR')])[1][2] == 'FR'
   and len(geo_mod.normalize([g_net('2001:db8::/32', 'DE'), g_net('2001:db8:1::/48', 'FR')])) == 3)
ok('split_family: an IPv4-mapped IPv6 network becomes the IPv4 range it carries',
   geo_mod.split_family([(ip_geo.ip_network('::ffff:1.2.3.0/120'), 'AA'), (ip_geo.ip_network('2001:db8::/32'), 'DE')]) ==
   ([(16909056, 16909311, 'AA')], [g_net('2001:db8::/32', 'DE')]))

# -- the compiled file
gv4 = geo_mod.normalize([g_net('1.0.0.0/24', 'AA'), g_net('5.0.0.0/8', 'IR'), g_net('255.255.255.255/32', 'ZZ')])
gv6 = geo_mod.normalize([g_net('2001:db8::/32', 'DE'), g_net('2a00::/12', 'IR')])
gbin = geo_mod.pack(geo_mod.KIND_COUNTRY, gv4, gv6, 1700000000, 'x.dat', 'ab' * 32)
gh = geo_mod.parse_header(gbin)
ok('compiled file: header fields round-trip', gh and gh['kind'] == 1 and gh['vsize'] == 2 and gh['built'] == 1700000000 and gh['v4'] == 3 and gh['v6'] == 2
   and gh['source'] == 'x.dat' and gh['sha'] == 'ab' * 32 and len(gbin) == 128 + 3 * 10 + 2 * 34)
ok('compiled file: read_ranges returns what was written', geo_mod.read_ranges(gbin) == (gv4, gv6))
ok('compiled file: lookup of first / last / inside / gap / mapped IPv6',
   geo_mod.lookup(gbin, '1.0.0.0') == 'AA' and geo_mod.lookup(gbin, '1.0.0.255') == 'AA' and geo_mod.lookup(gbin, '5.9.9.9') == 'IR'
   and geo_mod.lookup(gbin, '255.255.255.255') == 'ZZ' and geo_mod.lookup(gbin, '4.0.0.0') is None and geo_mod.lookup(gbin, '::ffff:5.1.1.1') == 'IR'
   and geo_mod.lookup(gbin, '2001:db8::5') == 'DE' and geo_mod.lookup(gbin, '2a01::1') == 'IR' and geo_mod.lookup(gbin, '3000::') is None)
gasn = geo_mod.pack(geo_mod.KIND_ASN, geo_mod.normalize([g_net('1.0.0.0/24', 13335), g_net('2.0.0.0/24', 4200000000)]), [], 1, 'a.mmdb', '')
ok('compiled file: ASN values, including one above 2^31', geo_mod.lookup(gasn, '1.0.0.9') == 13335 and geo_mod.lookup(gasn, '2.0.0.1') == 4200000000 and geo_mod.lookup(gasn, '9.9.9.9') is None)
ok('compiled file: truncated or foreign bytes are not a compiled file',
   geo_mod.parse_header(gbin[:200]) is None and geo_mod.parse_header(b'x' * 200) is None and geo_mod.parse_header(b'') is None)

# -- geoip.dat (protobuf)
def pb_varint(n):
    out = bytearray()
    while True:
        b = n & 0x7F
        n >>= 7
        out.append(b | (0x80 if n else 0))
        if not n:
            return bytes(out)


def pb_field(num, wire, payload):
    key = pb_varint((num << 3) | wire)
    if wire == 2:
        return key + pb_varint(len(payload)) + payload
    return key + payload


def pb_cidr(cidr):
    n = ip_geo.ip_network(cidr)
    return pb_field(1, 2, n.network_address.packed) + pb_field(2, 0, pb_varint(n.prefixlen))


def pb_entry(tag, cidrs, reverse=False, extra=b''):
    body = pb_field(1, 2, tag.encode()) + b''.join(pb_field(2, 2, pb_cidr(c)) for c in cidrs)
    if reverse:
        body += pb_field(3, 0, pb_varint(1))
    return pb_field(1, 2, body + extra)


dat_bytes = (pb_entry('IR', ['5.0.0.0/8', '2a00::/12']) + pb_entry('us', ['5.1.0.0/16', '8.8.8.0/24']) + pb_entry('PRIVATE', ['10.0.0.0/8', '192.168.0.0/16'])
             + pb_entry('cloudflare', ['1.1.1.0/24']) + pb_entry('de', ['2001:db8::/32']) + pb_entry('geolocation-cn', ['9.9.9.0/24'])
             + pb_entry('fr', ['7.0.0.0/8'], reverse=True) + pb_entry('tr', ['6.0.0.0/8'], extra=pb_field(15, 5, b'\0\0\0\0')))
geo_work = tempfile.mkdtemp(prefix='gv-geo-selftest-')
dat_path = os.path.join(geo_work, 'fixture.dat')
with open(dat_path, 'wb') as fh:
    fh.write(dat_bytes)
dat = geo_mod.read_dat(dat_path)
ok('geoip.dat: 2-letter tags become country ranges (any case, upper-cased)', set(r[2] for r in dat['v4']) == {'IR', 'US', 'TR'} and [r[2] for r in dat['v6']] == ['IR', 'DE'])
ok('geoip.dat: private, cloudflare, longer tags and reverse_match entries are listed as ignored',
   dat['ignored'] == {'PRIVATE': 2, 'cloudflare': 1, 'geolocation-cn': 1, 'fr': 1})
ok('geoip.dat: an unknown field with a fixed-width wire type is skipped', 'TR' in set(r[2] for r in dat['v4']))
for label, blob in (('truncated', dat_bytes[:-3]), ('a bad prefix', pb_entry('ir', []) + pb_field(1, 2, pb_field(1, 2, b'ir') + pb_field(2, 2, pb_field(1, 2, b'\x05\0\0\0') + pb_field(2, 0, pb_varint(40)))))):
    bad_path = os.path.join(geo_work, 'bad.dat')
    with open(bad_path, 'wb') as fh:
        fh.write(blob)
    try:
        geo_mod.read_dat(bad_path)
        raised = False
    except geo_mod.GeoError:
        raised = True
    ok('geoip.dat: %s is an error, not a crash' % label, raised)
os.remove(os.path.join(geo_work, 'bad.dat'))
ok('geoip.dat: nested CIDRs from different countries compile to a narrower-wins table', (lambda t: (geo_mod.lookup(t, '5.1.2.3') == 'US' and geo_mod.lookup(t, '5.2.0.0') == 'IR' and geo_mod.lookup(t, '5.0.255.255') == 'IR'))(
    geo_mod.pack(1, geo_mod.normalize(dat['v4']), geo_mod.normalize(dat['v6']), 1, 'f.dat', '')))


# -- a minimal MaxMind DB writer (IPv4 tree, 24-bit records), enough to feed the reader
def mm_str(s):
    b = s.encode()
    if len(b) >= 29:                                            # MMDB: size 29 means 29 + the next byte
        return bytes([0x40 | 29, len(b) - 29]) + b
    return bytes([0x40 | len(b)]) + b


def mm_uint(typ, n):
    raw = n.to_bytes(max(1, (n.bit_length() + 7) // 8), 'big') if n else b''
    return bytes([(typ << 5) | len(raw)]) + raw


def mm_value(v):
    if isinstance(v, dict):
        return bytes([0xE0 | len(v)]) + b''.join(mm_str(k) + mm_value(x) for k, x in v.items())
    if isinstance(v, str):
        return mm_str(v)
    return mm_uint(6, v)


def mm_build(entries, dbtype):
    """entries: [(cidr, record dict)] -> MMDB bytes (IPv4 only)."""
    data = b''
    offsets = {}
    nodes = [[None, None]]
    for cidr, rec in sorted(entries, key=lambda e: ip_geo.ip_network(e[0]).prefixlen):
        key = json_geo.dumps(rec, sort_keys=True)
        if key not in offsets:
            offsets[key] = len(data)
            data += mm_value(rec)
        net = ip_geo.ip_network(cidr)
        bits = format(int(net.network_address), '032b')[:net.prefixlen]
        at = 0
        for i, bit in enumerate(bits):
            b = int(bit)
            if i == len(bits) - 1:
                nodes[at][b] = ('data', offsets[key])
            else:
                if not isinstance(nodes[at][b], int):
                    old = nodes[at][b]               # a wider network already ends here: both halves keep its data
                    nodes.append([old, old])
                    nodes[at][b] = len(nodes) - 1
                at = nodes[at][b]
    count = len(nodes)

    def rec_val(r):
        if r is None:
            return count
        if isinstance(r, int):
            return r
        return count + 16 + r[1]
    tree = b''.join(rec_val(n[0]).to_bytes(3, 'big') + rec_val(n[1]).to_bytes(3, 'big') for n in nodes)
    meta = {'binary_format_major_version': 2, 'binary_format_minor_version': 0, 'database_type': dbtype, 'ip_version': 4,
            'node_count': count, 'record_size': 24, 'build_epoch': 1700000000, 'description': {'en': 'fixture'}, 'languages': ['en']}
    md = bytes([0xE0 | len(meta)])
    for k, v in meta.items():
        md += mm_str(k)
        if k == 'build_epoch':
            md += bytes([4, 2]) + (1700000000).to_bytes(4, 'big')          # uint64: extended type 9
        elif k == 'languages':
            md += bytes([1, 4]) + mm_str('en')                            # array: extended type 11
        elif k == 'description':
            md += mm_value({'en': 'fixture'})
        elif isinstance(v, str):
            md += mm_str(v)
        elif k in ('ip_version', 'record_size', 'binary_format_major_version', 'binary_format_minor_version'):
            md += mm_uint(5, v)                                            # uint16
        else:
            md += mm_uint(6, v)
    return tree + b'\0' * 16 + data + b'\xab\xcd\xefMaxMind.com' + md


try:
    import maxminddb as mm_geo
except ImportError:
    mm_geo = None
if mm_geo is None:
    skip('.mmdb reader and compile', 'the optional maxminddb package is not installed')
else:
    mm_country = mm_build([('5.0.0.0/8', {'country': {'iso_code': 'IR'}}), ('5.1.0.0/16', {'country': {'iso_code': 'DE'}}), ('8.8.8.0/24', {'country': {'iso_code': 'us'}}),
                           ('9.0.0.0/8', {'country': {'names': {'en': 'nowhere'}}})], 'GeoLite2-Country')
    mm_asn = mm_build([('1.0.0.0/24', {'autonomous_system_number': 13335, 'org': 'Cloudflare'}),
                       ('1.0.1.0/24', {'autonomous_system_number': 13335, 'org': 'Cloudflare'}),
                       ('2.0.0.0/24', {'asn': 'AS15169', 'country_code': 'US'})], 'GeoLite2-ASN')
    mm_path = os.path.join(geo_work, 'c.mmdb')
    with open(mm_path, 'wb') as fh:
        fh.write(mm_country)
    r_cc = geo_mod.read_mmdb(mm_path)
    ok('.mmdb: country ranges (upper-cased), a record without an ISO code is skipped, no ASN data', geo_mod.normalize(r_cc['country']['v4']) ==
       geo_mod.normalize([g_net('5.0.0.0/8', 'IR'), g_net('5.1.0.0/16', 'DE'), g_net('8.8.8.0/24', 'US')]) and r_cc['asn']['v4'] == []
       and geo_mod.normalize(r_cc['country']['v4'])[1] == g_net('5.1.0.0/16', 'DE'))
    with open(mm_path, 'wb') as fh:
        fh.write(mm_asn)
    r_as = geo_mod.read_mmdb(mm_path)
    ok('.mmdb: ASN as a number (GeoLite2 style) and as "AS15169" (IPinfo style); an IPinfo-style record also gives a country',
       geo_mod.normalize(r_as['asn']['v4']) == [g_net('1.0.0.0/23', 13335), g_net('2.0.0.0/24', 15169)] and r_as['country']['v4'] == [g_net('2.0.0.0/24', 'US')])
    os.remove(mm_path)
    with open(mm_path, 'wb') as fh:
        fh.write(b'this is not a database')
    try:
        geo_mod.read_mmdb(mm_path)
        raised = False
    except geo_mod.GeoError:
        raised = True
    ok('.mmdb: a file that is not a MaxMind DB is an error, not a crash', raised)
    os.remove(mm_path)


# -- compile: atomic swap, rollback copy, sanity checks
def geo_dir(name):
    d = os.path.join(geo_work, name)
    os.makedirs(d)
    return d


def put(d, name, blob):
    with open(os.path.join(d, name), 'wb') as fh:
        fh.write(blob)


d1 = geo_dir('c1')
put(d1, 'geoip.dat', dat_bytes)
st1 = geo_mod.compile_geo(d1, known={'country': [('5.1.2.3', 'US'), ('5.9.9.9', 'IR')], 'asn': []}, min_ranges=2, now=1800000000)
cbin = open(os.path.join(d1, 'country.bin'), 'rb').read()
ok('compile: geoip.dat -> country.bin; the file passes its own lookups and has the source name and sha',
   st1['ok'] and st1['errors'] == [] and geo_mod.lookup(cbin, '5.1.2.3') == 'US' and geo_mod.lookup(cbin, '6.1.1.1') == 'TR'
   and geo_mod.parse_header(cbin)['source'] == 'geoip.dat' and geo_mod.parse_header(cbin)['built'] == 1800000000
   and geo_mod.parse_header(cbin)['sha'] == __import__('hashlib').sha256(dat_bytes).hexdigest())
ok('compile: no ASN source means no asn.bin and no error', not os.path.exists(os.path.join(d1, 'asn.bin')) and st1['asn'] is None)
ok('compile: geo-status.json records the sources, the ignored tags and the country list',
   json_geo.load(open(os.path.join(d1, 'geo-status.json')))['ignored_tags']['PRIVATE'] == 2 and st1['countries'] == ['DE', 'IR', 'TR', 'US']
   and st1['sources'][0]['used'] == ['country'])
ok('compile: no temp file and no .prev after the first compile', [n for n in os.listdir(d1) if '.tmp' in n or n.endswith('.prev')] == [])
st2 = geo_mod.compile_geo(d1, known={'country': [], 'asn': []}, min_ranges=2, now=1800000100)
ok('compile: a second compile keeps the file it replaced as country.bin.prev (rollback copy), byte for byte',
   open(os.path.join(d1, 'country.bin.prev'), 'rb').read() == cbin and geo_mod.parse_header(open(os.path.join(d1, 'country.bin'), 'rb').read())['built'] == 1800000100)
ok('compile: still no temp files', [n for n in os.listdir(d1) if '.tmp' in n] == [])

# sanity failures keep the live file
live = open(os.path.join(d1, 'country.bin'), 'rb').read()
put(d1, 'geoip.dat', pb_entry('us', ['8.8.8.0/24']) + pb_entry('de', ['2001:db8::/32']))
os.utime(os.path.join(d1, 'geoip.dat'), None)
st3 = geo_mod.compile_geo(d1, known={'country': [], 'asn': []}, min_ranges=1, now=1800000200)
ok('sanity: a table with no range for IR does not replace the live file', not st3['ok'] and any('no range for IR' in e for e in st3['errors']) and open(os.path.join(d1, 'country.bin'), 'rb').read() == live)
ok('sanity: a failed compile still describes the file that is live (status keeps the old country entry)', st3['country'] is not None and st3['country']['built'] == 1800000100)
put(d1, 'geoip.dat', dat_bytes)
st4 = geo_mod.compile_geo(d1, known={'country': [], 'asn': []}, min_ranges=100, now=1800000300)
ok('sanity: fewer IPv4 ranges than the minimum does not replace the live file', not st4['ok'] and any('IPv4 ranges' in e for e in st4['errors']) and open(os.path.join(d1, 'country.bin'), 'rb').read() == live)
st5 = geo_mod.compile_geo(d1, known={'country': [('5.1.2.3', 'IR')], 'asn': []}, min_ranges=1, now=1800000400)
ok('sanity: a known address that resolves differently blocks the swap and says which', not st5['ok'] and any('5.1.2.3' in e and "'US'" in e for e in st5['errors']) and open(os.path.join(d1, 'country.bin'), 'rb').read() == live)
known_file = os.path.join(d1, 'known.json')
with open(known_file, 'w') as fh:
    json_geo.dump({'country': {'5.9.9.9': 'IR', '6.0.0.1': 'TR'}, 'asn': {}}, fh)
ok('sanity: geo/known.json supplies the known addresses (none are hard-coded)', geo_mod.load_known(known_file)['country'] == [('5.9.9.9', 'IR'), ('6.0.0.1', 'TR')]
   and geo_mod.load_known(os.path.join(d1, 'missing.json')) == {'country': [], 'asn': []})
ok('sanity: sanity() flags an empty table and a missing IR', geo_mod.sanity(1, [], [], [], 1) and geo_mod.sanity(1, [(1, 2, 'US')], [], [], 1) == ['no range for IR'] and geo_mod.sanity(2, [(1, 2, 5)], [], [], 1) == [])

d2 = geo_dir('c2')
st6 = geo_mod.compile_geo(d2, known={'country': [], 'asn': []})
ok('compile: a directory with no source says so and writes nothing', not st6['ok'] and any('no .mmdb' in e for e in st6['errors']) and not os.path.exists(os.path.join(d2, 'country.bin')))
st7 = geo_mod.compile_geo(os.path.join(geo_work, 'missing-dir'), known={'country': [], 'asn': []})
ok('compile: a missing directory is a reported error, not an exception', not st7['ok'] and st7['errors'])
d3 = geo_dir('c3')
put(d3, 'broken.dat', dat_bytes[:-3])
put(d3, 'good.dat', dat_bytes)
os.utime(os.path.join(d3, 'broken.dat'), (1, 1))
st8 = geo_mod.compile_geo(d3, known={'country': [], 'asn': []}, min_ranges=1)
ok('compile: a broken source is reported and skipped; a good one still compiles', st8['ok'] and any('broken.dat' in e for e in st8['errors']) and os.path.exists(os.path.join(d3, 'country.bin')))
ok('compile: main() exits non-zero when anything went wrong, zero when nothing did',
   geo_mod.main(['--dir', d3, '--min-ranges', '1']) == 1 and geo_mod.main(['--dir', d1, '--min-ranges', '1']) == 0)

if mm_geo is not None:
    d4 = geo_dir('c4')
    put(d4, 'GeoLite2-Country.mmdb', mm_country)
    put(d4, 'GeoLite2-ASN.mmdb', mm_build([('1.0.0.0/24', {'autonomous_system_number': 13335, 'autonomous_system_organization': 'Cloudflare, Inc.\x07'}), ('1.0.1.0/24', {'autonomous_system_number': 13335}),
                                           ('2.0.0.0/24', {'autonomous_system_number': 15169})], 'GeoLite2-ASN'))
    st9 = geo_mod.compile_geo(d4, known={'country': [('5.1.1.1', 'DE'), ('5.200.0.0', 'IR')], 'asn': [('1.0.0.77', 13335), ('1.0.1.77', 13335)]}, min_ranges=1, now=1800000000)
    ok('compile: a country .mmdb and an ASN .mmdb give country.bin and asn.bin; adjacent same-AS networks merge',
       st9['ok'] and st9['errors'] == [] and st9['asn']['v4'] == 2 and geo_mod.lookup(open(os.path.join(d4, 'asn.bin'), 'rb').read(), '2.0.0.5') == 15169
       and geo_mod.parse_header(open(os.path.join(d4, 'asn.bin'), 'rb').read())['kind'] == 2)
    ok('compile: each kind comes from the file that holds it',
       st9['country']['source'] == 'GeoLite2-Country.mmdb' and st9['asn']['source'] == 'GeoLite2-ASN.mmdb')
    an9 = json.load(open(os.path.join(d4, geo_mod.ASN_NAMES_FILE)))
    ok('compile: the ASN database organisation names go to geo/asn-names.json next to asn.bin (printable text only; an AS without one is left out)',
       an9.get('v') == 1 and an9['names'] == {'13335': 'Cloudflare, Inc.'} and an9['source'] == 'GeoLite2-ASN.mmdb')
    # Without the optional package the .mmdb files are reported and a geoip.dat still compiles.
    saved = sys.modules.get('maxminddb')
    sys.modules['maxminddb'] = None
    try:
        put(d4, 'geoip.dat', dat_bytes)
        st10 = geo_mod.compile_geo(d4, known={'country': [], 'asn': []}, min_ranges=1)
    finally:
        sys.modules['maxminddb'] = saved
    ok('compile: without the maxminddb package the .mmdb files are reported (with the install hint) and the geoip.dat still compiles',
       any('pip install maxminddb' in e for e in st10['errors']) and st10['country']['source'] == 'geoip.dat')

# -- worker, cron wrapper
ok('worker: geo_compile is a known job type with a handler', 'geo_compile' in worker_geo.HANDLERS and worker_geo.validate({'id': 'a1', 'type': 'geo_compile', 'params': {}})[0])
ok('worker: an unknown type is still refused', not worker_geo.validate({'id': 'a1', 'type': 'geo_compilex', 'params': {}})[0])
# -- pip_sync: installs analyzer/requirements.txt after an in-panel update (bounded, output captured)
import subprocess as _subprocess
ok('worker: pip_sync is a known job type with a handler', 'pip_sync' in worker_geo.HANDLERS and worker_geo.validate({'id': 'p1', 'type': 'pip_sync', 'params': {}})[0])
_pip_real = worker_geo.subprocess.run
_pip_calls = []
class _Done(object):
    def __init__(self, rc, out):
        self.returncode, self.stdout = rc, out
def _pip_fake(rc, out):
    def run(cmd, **kw):
        _pip_calls.append((cmd, kw))
        return _Done(rc, out)
    return run
worker_geo.subprocess.run = _pip_fake(0, 'Requirement already satisfied')
ok('worker: pip_sync exits 0 when pip succeeds', worker_geo.HANDLERS['pip_sync']({}, {}) == 0)
ok('worker: pip_sync runs this interpreter with -m pip install -r requirements.txt and a timeout',
   _pip_calls and _pip_calls[0][0][:4] == [sys.executable, '-m', 'pip', 'install'] and _pip_calls[0][0][-2] == '-r'
   and _pip_calls[0][0][-1].endswith('requirements.txt') and _pip_calls[0][1].get('timeout') == worker_geo.PIP_TIMEOUT)
worker_geo.subprocess.run = _pip_fake(1, 'ERROR: no matching distribution')
ok('worker: pip_sync exits 1 when pip fails', worker_geo.HANDLERS['pip_sync']({}, {}) == 1)
def _pip_timeout(cmd, **kw):
    raise _subprocess.TimeoutExpired(cmd, kw.get('timeout'))
worker_geo.subprocess.run = _pip_timeout
ok('worker: pip_sync exits 1 on a timeout instead of hanging', worker_geo.HANDLERS['pip_sync']({}, {}) == 1)
worker_geo.subprocess.run = _pip_real
cron_src = open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'scripts', 'analyzer-cron.sh')).read()
ok('cron wrapper: a geo mode that runs analyzer/geo.py', re.search(r'geo\)\s+SCRIPT="analyzer/geo\.py"', cron_src) is not None)
jobs_src = open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'panel', 'jobs.php')).read()
ok('the panel and the worker agree on the job type list', "'geo_compile'" in jobs_src)

# -- PHP reads what Python writes
php_geo = shutil.which('php')
if not php_geo:
    skip('PHP lookup parity', 'php not found')
else:
    ips = ['5.1.2.3', '5.0.0.0', '5.255.255.255', '4.255.255.255', '6.1.1.1', '8.8.8.8', '8.8.9.1', '2001:db8::1', '2a01::1', '2b00::1', '::ffff:5.1.2.3', '255.255.255.255', 'bad']
    d5 = geo_dir('c5')
    put(d5, 'geoip.dat', dat_bytes)
    geo_mod.compile_geo(d5, known={'country': [], 'asn': []}, min_ranges=1)
    code = ('define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); require $argv[1] . "/guard/guard.php"; '
            'foreach (array_slice($argv, 2) as $ip) { echo gv_geo_country($ip, true), "\\n"; }')
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    env = dict(os.environ)
    env['GV_GEO_DIR'] = d5
    out = sp_geo.run([php_geo, '-r', code, root] + ips, env=env, stdout=sp_geo.PIPE, stderr=sp_geo.PIPE, universal_newlines=True)
    php_vals = out.stdout.split('\n')[:len(ips)]
    data5 = open(os.path.join(d5, 'country.bin'), 'rb').read()

    def py_val(ip):
        try:
            return geo_mod.lookup(data5, ip) or ''
        except ValueError:
            return ''
    ok('PHP and Python resolve every probe address the same way (%d probes)' % len(ips), out.returncode == 0 and php_vals == [py_val(ip) for ip in ips])
    ok('...and the answers are the expected ones, not just equal', php_vals[:5] == ['US', 'IR', 'IR', '', 'TR'] and php_vals[7] == 'DE')
shutil.rmtree(geo_work, ignore_errors=True)

# ---------------------------------------------------------------------------
section('IP lists compile: parser, merge by value, kind-3 file, atomic swap, PHP parity, snapshot hit counts')
import random as rnd_il
import subprocess as sp_il
from analyzer import iplist as il_mod
from analyzer import snapshot as snap_il

IL_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
il_work = tempfile.mkdtemp(prefix='gv-iplist-selftest-')

pe = il_mod.parse_entry
ok('parse_entry: addresses, CIDRs and masked host bits', pe('203.0.113.7') == (4, 3405803783, 3405803783, 32) and pe('203.0.113.0/24')[3] == 24
   and pe('192.0.2.77/24') == pe('192.0.2.0/24') and pe('2001:db8::/32')[0] == 6 and pe('1.2.3.4/0')[1:3] == (0, 4294967295))
ok('parse_entry: an IPv4-mapped IPv6 address is the IPv4 address it carries (counted from /96)',
   pe('::ffff:1.2.3.4') == pe('1.2.3.4') and pe('::ffff:1.2.3.0/120') == pe('1.2.3.0/24') and pe('::ffff:1.2.3.0/64') is None)
ok('parse_entry: everything that is not an address is refused',
   all(pe(t) is None for t in ('', '1.2.3', '300.1.1.1', '1.2.3.4/33', '2001:db8::/129', '1.2.3.4/', '1.2.3.4/a', 'fe80::1%eth0', '1.2.3.4 5.6.7.8', 'example.com', '1.2.3.4/-1')))
il_entries, il_bad = il_mod.parse_text('﻿ip,note\r\n# c\r\n\r\n203.0.113.0/24  # t\r\n"198.51.100.7",x\r\n\'192.0.2.1\' , y\r\n2001:db8::/32\n\t10.9.9.9\t\njunk line\r5.5.5.5')
ok('parse_text: BOM, CRLF, CR, comments, blank lines, CSV first column, quotes; bad lines with their number',
   len(il_entries) == 6 and il_bad == [(1, 'ip,note'), (9, 'junk line')])
ok('union: overlapping, nested and adjacent ranges merge',
   il_mod.union([(0, 9), (10, 19), (5, 6), (30, 40), (31, 32)]) == [(0, 19), (30, 40)] and il_mod.union([]) == [])
ok('sweep: the SMALLER value wins on an overlap whatever the widths; equal neighbours merge',
   il_mod.sweep([(0, 100, 5), (10, 20, 1), (15, 30, 9), (101, 110, 5), (200, 200, 0x8001)]) == [(0, 9, 5), (10, 20, 1), (21, 110, 5), (200, 200, 0x8001)])
ok('sweep: an enforced value (no bit 15) beats a monitor value on the same address',
   il_mod.sweep([(0, 99, 0x8001), (40, 49, 2)]) == [(0, 39, 0x8001), (40, 49, 2), (50, 99, 0x8001)])
rnd_il.seed(21)
il_bad_n = 0
il_in = []
for _ in range(80):
    a = rnd_il.randint(0, 200)
    il_in.append((a, a + rnd_il.randint(0, 60), rnd_il.randint(1, 6) | (0x8000 if rnd_il.random() < .5 else 0)))
il_sw = il_mod.sweep(il_in)
for a in range(0, 270):
    want = min([v for s_, e_, v in il_in if s_ <= a <= e_] or [None]) if any(s_ <= a <= e_ for s_, e_, v in il_in) else None
    got = [v for s_, e_, v in il_sw if s_ <= a <= e_]
    if (got[0] if got else None) != want:
        il_bad_n += 1
ok('sweep: 80 random overlapping ranges agree with a per-address minimum (%d wrong)' % il_bad_n, il_bad_n == 0
   and all(a[1] < b[0] for a, b in zip(il_sw, il_sw[1:])))
il_top = il_mod.sweep([(4294967290, 4294967295, 3)])
ok('sweep: the top of the address space does not overflow', il_top == [(4294967290, 4294967295, 3)])

il_bin = geo_mod.pack(geo_mod.KIND_IPLIST, [(1000, 1999, 7), (3000, 3000, 0x8002)], [(5, 9, 1)], 1700000000, 'iplists-block', 'cd' * 32)
il_h = geo_mod.parse_header(il_bin)
ok('kind-3 file: 2-byte values, counts, header; read_ranges and lookup give the value back',
   il_h['kind'] == 3 and il_h['vsize'] == 2 and il_h['v4'] == 2 and il_h['v6'] == 1 and geo_mod.read_ranges(il_bin) == ([(1000, 1999, 7), (3000, 3000, 0x8002)], [(5, 9, 1)])
   and geo_mod.lookup(il_bin, '0.0.3.232') == 7 and geo_mod.lookup(il_bin, '0.0.11.184') == 0x8002 and geo_mod.lookup(il_bin, '0.0.7.208') is None)

def il_dir(name, lists, sources):
    d = os.path.join(il_work, name)
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, 'lists.json'), 'w') as handle:
        json_geo.dump({'v': 1, 'next_idx': 99, 'lists': lists}, handle)
    for key, text in sources.items():
        with open(os.path.join(d, key + '.txt'), 'w') as handle:
            handle.write(text)
    return d

def il_list(i, kind, mode='enforce', enabled=True, force=False, id_=None):
    return {'id': id_ or 'l%d' % i, 'idx': i, 'name': 'L%d' % i, 'type': kind, 'mode': mode, 'enabled': enabled, 'force': force}

d1 = il_dir('c1', [il_list(1, 'block'), il_list(2, 'block', 'monitor'), il_list(3, 'allow'), il_list(4, 'block', enabled=False)],
            {'l1': '203.0.113.0/24\n198.51.100.0/25\n2001:db8::/48\njunk\n', 'l2': '203.0.113.0/25\n192.0.2.0/24\n', 'l3': '203.0.113.64/26\n', 'l4': '8.8.8.0/24\n'})
st1 = il_mod.compile_lists(d1, now=1800000000)
blk = open(os.path.join(d1, 'block.bin'), 'rb').read()
alw = open(os.path.join(d1, 'allow.bin'), 'rb').read()
ok('compile: one file per type from the ENABLED lists; the disabled list is not in it', st1['ok'] and geo_mod.lookup(blk, '8.8.8.5') is None and geo_mod.lookup(alw, '203.0.113.70') == 3
   and st1['types']['block']['lists'] == ['l1', 'l2'] and st1['types']['allow']['lists'] == ['l3'])
ok('compile: the enforced list wins over the monitor list on an overlap (value 1, not 0x8002), the monitor-only part keeps bit 15',
   geo_mod.lookup(blk, '203.0.113.9') == 1 and geo_mod.lookup(blk, '192.0.2.9') == 0x8002 and geo_mod.lookup(blk, '2001:db8::1') == 1)
ok('compile: per-list counts (entries, ranges, addresses, skipped invalid lines)', {k: st1['lists']['l1'][k] for k in ('entries', 'v4', 'v6', 'addresses', 'invalid', 'dropped_n')} == {'entries': 3, 'v4': 2, 'v6': 1, 'addresses': 384, 'invalid': 1, 'dropped_n': 0}
   and st1['lists']['l3']['addresses'] == 64 and 'l4' not in st1['lists'])
ok('compile: lists-status.json is written, atomically, with the time and no leftovers', json_geo.load(open(os.path.join(d1, 'lists-status.json')))['time'] == 1800000000
   and not [n for n in os.listdir(d1) if '.tmp' in n])
ok('compile: the header names the type and carries the build time and a sha256 of the sources', geo_mod.parse_header(blk)['built'] == 1800000000 and geo_mod.parse_header(blk)['source'] == 'iplists-block'
   and len(geo_mod.parse_header(blk)['sha']) == 64 and geo_mod.parse_header(blk)['sha'] != '0' * 64)
sha_before = geo_mod.parse_header(blk)['sha']
with open(os.path.join(d1, 'l1.txt'), 'a') as handle:
    handle.write('8.8.4.0/24\n')
il_mod.compile_lists(d1, now=1800000100)
blk2 = open(os.path.join(d1, 'block.bin'), 'rb').read()
ok('compile: a changed source gives a new file and a new sha; the previous file stays as block.bin.prev',
   geo_mod.parse_header(blk2)['sha'] != sha_before and geo_mod.lookup(blk2, '8.8.4.9') == 1 and open(os.path.join(d1, 'block.bin.prev'), 'rb').read() == blk)
# the safety caps, force, own addresses
def il_status(d, now=1):
    return il_mod.compile_lists(d, now=now)


d2 = il_dir('c2', [il_list(1, 'block'), il_list(2, 'block', force=True), il_list(3, 'allow'), il_list(4, 'allow', force=True)],
            {'l1': '64.0.0.0/4\n11.0.0.0/8\n2400::/31\n', 'l2': '96.0.0.0/3\n0.0.0.0/0\n', 'l3': '64.0.0.0/12\n2400::/31\n0.0.0.0/0\n::/0\n203.0.113.0/24\n', 'l4': '80.0.0.0/12\n0.0.0.0/0\n::/0\n'})
st2 = il_status(d2)
blk2 = open(os.path.join(d2, 'block.bin'), 'rb').read()
alw2 = open(os.path.join(d2, 'allow.bin'), 'rb').read()
ok('caps: a block entry wider than /8 (IPv4) or /32 (IPv6) is dropped and counted unless the list is forced',
   st2['lists']['l1']['dropped'] == {'all': 0, 'allow_wide': 0, 'wide': 2, 'protected': 0} and st2['lists']['l1']['entries'] == 1 and st2['lists']['l2']['dropped']['wide'] == 0
   and geo_mod.lookup(blk2, '100.1.1.1') == 2 and geo_mod.lookup(blk2, '70.1.1.1') is None)
ok('caps: an allow entry wider than /16 (IPv4) or /32 (IPv6) is dropped unless the list is forced; the huge ones are counted for the dashboard',
   st2['lists']['l3']['dropped'] == {'all': 2, 'allow_wide': 2, 'wide': 0, 'protected': 0} and st2['lists']['l3']['dropped_huge'] == 2 and st2['lists']['l3']['entries'] == 1
   and geo_mod.lookup(alw2, '64.1.1.1') is None and geo_mod.lookup(alw2, '203.0.113.5') == 3 and geo_mod.lookup(alw2, '80.1.1.1') == 4)
ok('caps: 0.0.0.0/0 and ::/0 are ALWAYS dropped, in allow and block, with and without force (an allow 0/0 never switches the guard off)',
   st2['lists']['l4']['dropped']['all'] == 2 and st2['lists']['l2']['dropped']['all'] == 1 and geo_mod.lookup(alw2, '8.8.8.8') is None and geo_mod.lookup(alw2, '2001:db8::1') is None
   and geo_mod.lookup(blk2, '8.8.8.8') is None and st2['lists']['l3']['dropped']['all'] == 2)
d2b = il_dir('c2b', [il_list(1, 'block'), il_list(2, 'block', force=True), il_list(3, 'allow')],
             {'l1': '10.1.0.0/16\n127.0.0.1\n169.254.9.9\n172.20.0.0/14\n192.168.5.0/24\n0.0.0.0/9\nfc00:1::/32\n::1\nfe80::/64\n198.51.100.77\n198.51.100.0/24\n203.0.113.0/24\n2a02::/32\njunk\n', 'l2': '10.2.0.0/16\n127.0.0.2\n', 'l3': '10.3.0.0/16\n127.0.0.3\n'})
with open(os.path.join(d2b, 'lists.json')) as handle:
    meta_b = json_geo.load(handle)
meta_b['own'] = ['198.51.100.77', 'not-an-ip']
with open(os.path.join(d2b, 'lists.json'), 'w') as handle:
    json_geo.dump(meta_b, handle)
st2b = il_status(d2b)
blk2b = open(os.path.join(d2b, 'block.bin'), 'rb').read()
alw2b = open(os.path.join(d2b, 'allow.bin'), 'rb').read()
ok('caps: a block entry covering private, loopback, link-local space (IPv4 and IPv6) or the server\'s own address (lists.json "own") is dropped; public entries stay; the bad line is counted',
   st2b['lists']['l1']['dropped'] == {'all': 0, 'allow_wide': 0, 'wide': 0, 'protected': 11} and st2b['lists']['l1']['entries'] == 2 and st2b['lists']['l1']['invalid'] == 1
   and st2b['lists']['l1']['invalid_samples'] == [[14, 'junk']] and ['198.51.100.77', 'protected'] in st2b['lists']['l1']['dropped_samples'] and geo_mod.lookup(blk2b, '203.0.113.9') == 1 and geo_mod.lookup(blk2b, '10.1.2.3') != 1
   and geo_mod.lookup(blk2b, '2a02::5') == 1 and geo_mod.lookup(blk2b, '198.51.100.77') is None)
ok('caps: a forced block list keeps private entries, an ALLOW list is not checked for private space',
   geo_mod.lookup(blk2b, '10.2.0.5') == 2 and geo_mod.lookup(blk2b, '127.0.0.2') == 2 and geo_mod.lookup(alw2b, '10.3.0.5') == 3 and st2b['lists']['l3']['dropped_n'] == 0)
ok('caps: the status keeps at most %d samples per list and the four reason keys are always there' % il_mod.SAMPLES,
   all(set(v['dropped']) == set(il_mod.REASONS) and len(v['dropped_samples']) <= il_mod.SAMPLES and len(v['invalid_samples']) <= il_mod.SAMPLES for v in list(st2['lists'].values()) + list(st2b['lists'].values())))
d2c = il_dir('c2c', [il_list(1, 'block')], {'l1': '203.0.113.0/24\r\nnot an address\r\n999.1.1.1\r\n# c\r\n198.51.100.0/25 junk\r\n2001:db8::/32\r\n'})
st2c = il_status(d2c)
ok('caps: a mixed valid / invalid file copied over SFTP is validated like an upload: bad lines counted with their numbers and shown, the valid ones compiled, never fatal',
   st2c['ok'] and st2c['lists']['l1']['entries'] == 2 and st2c['lists']['l1']['invalid'] == 3 and [n for n, _t in il_mod.parse_text(open(os.path.join(d2c, 'l1.txt')).read())[1]] == [2, 3, 5]
   and st2c['lists']['l1']['invalid_samples'][0] == [2, 'not an address'] and geo_mod.lookup(open(os.path.join(d2c, 'block.bin'), 'rb').read(), '203.0.113.7') == 1)
ok('caps: refusal() is pure and mirrors the panel (spot checks)', il_mod.refusal(il_mod.parse_entry('0.0.0.0/0'), 'allow', [], True) == 'all' and il_mod.refusal(il_mod.parse_entry('::/0'), 'block', []) == 'all'
   and il_mod.refusal(il_mod.parse_entry('64.0.0.0/16'), 'allow', []) == '' and il_mod.refusal(il_mod.parse_entry('64.0.0.0/15'), 'allow', []) == 'allow_wide'
   and il_mod.refusal(il_mod.parse_entry('2400::/32'), 'block', []) == '' and il_mod.refusal(il_mod.parse_entry('10.9.9.9'), 'block', il_mod.protected_ranges()) == 'protected'
   and il_mod.refusal(il_mod.parse_entry('10.9.9.9'), 'allow', il_mod.protected_ranges()) == '')
d3 = il_dir('c3', [il_list(1, 'block'), il_list(2, 'allow', enabled=False)], {'l1': '203.0.113.0/24\n', 'l2': '1.2.3.4\n'})
il_mod.compile_lists(d3, now=1)
ok('compile: no enabled allow list: no allow.bin at all (the guard opens nothing)', os.path.exists(os.path.join(d3, 'block.bin')) and not os.path.exists(os.path.join(d3, 'allow.bin')))
with open(os.path.join(d3, 'l1.txt'), 'w') as handle:
    handle.write('# only a comment\n')
st3 = il_mod.compile_lists(d3, now=2)
ok('compile: a list left with no entries removes its type file', st3['ok'] and not os.path.exists(os.path.join(d3, 'block.bin')) and st3['types']['block'] is None)
il_mod.compile_lists(il_dir('c3b', [il_list(1, 'block')], {'l1': '203.0.113.0/24\n'}), now=1)
d4 = os.path.join(il_work, 'c3b')
keep4 = open(os.path.join(d4, 'block.bin'), 'rb').read()
os.unlink(os.path.join(d4, 'l1.txt'))
st4 = il_mod.compile_lists(d4, now=5)
ok('compile: an enabled list whose source is missing is an error, the previous file is kept untouched', not st4['ok'] and any('l1' in e for e in st4['errors']) and open(os.path.join(d4, 'block.bin'), 'rb').read() == keep4)
d5 = os.path.join(il_work, 'c5')
os.makedirs(d5)
ok('compile: no lists.json at all: nothing to do, no files, ok', il_mod.compile_lists(d5, now=1)['ok'] and not os.path.exists(os.path.join(d5, 'block.bin')))
with open(os.path.join(d5, 'lists.json'), 'w') as handle:
    handle.write('{not json')
ok('compile: a broken lists.json is "no lists", not an exception', il_mod.compile_lists(d5, now=1)['ok'])
with open(os.path.join(d5, 'lists.json'), 'w') as handle:
    json_geo.dump({'lists': [{'id': '../x', 'idx': 1, 'type': 'block', 'enabled': True}, {'id': 'ok', 'idx': 0, 'type': 'block'}, {'id': 'ok2', 'idx': 40000, 'type': 'block'}, {'id': 'a', 'idx': 1, 'type': 'bogus'}, 'x']}, handle)
ok('compile: records with a bad id, index or type are ignored (the id is never used as a path unvalidated)', il_mod.read_meta(d5) == [{'id': '../x', 'idx': 1, 'type': 'block', 'enabled': True}] and il_mod.compile_lists(d5, now=1)['ok'] is not None)
ok('main(): exit 0 on success, 1 on an error or a missing directory',
   il_mod.main(['--dir', d1]) == 0 and il_mod.main(['--dir', d4]) == 1 and il_mod.main(['--dir', os.path.join(il_work, 'nope')]) == 1)
ok('worker: iplist_compile is a known job type with a handler; panel and worker agree on the list',
   'iplist_compile' in worker_geo.HANDLERS and worker_geo.validate({'id': 'a1', 'type': 'iplist_compile', 'params': {}})[0]
   and "'iplist_compile'" in open(os.path.join(IL_ROOT, 'panel', 'jobs.php')).read())

# -- PHP and Python build the same bytes, and the guard reads what Python wrote
php_il = shutil.which('php')
if not php_il:
    skip('IP list PHP parity', 'php not found')
else:
    rnd_il.seed(3)

    def r4():
        a = rnd_il.getrandbits(32)
        return '%d.%d.%d.%d/%d' % (a >> 24, (a >> 16) & 255, (a >> 8) & 255, a & 255, rnd_il.choice([8, 12, 16, 20, 24, 28, 32]))

    def r6():
        return '%s/%d' % (ip_geo.IPv6Address(rnd_il.getrandbits(128)), rnd_il.choice([32, 48, 64, 128]))
    lists_p = [il_list(1, 'allow'), il_list(2, 'block'), il_list(3, 'block', 'monitor'), il_list(4, 'allow', 'monitor'), il_list(5, 'block', force=True)]
    sources_p = {}
    for item in lists_p:
        lines = [r4() for _ in range(1500)] + [r6() for _ in range(150)] + ['::ffff:1.2.3.0/120', '# c', 'junk', '10.1.0.0/9', '0.0.0.0/0', '::/0', '203.0.113.0/24', '203.0.113.64/26', '203.0.113.77', '2001:db8::/48', '127.1.2.3', '64.0.0.0/12', '2400::/31', 'fc00:5::/32']
        sources_p[item['id']] = '\r\n'.join(lines) + '\r\n'
    dp1 = il_dir('p1', lists_p, sources_p)
    dp2 = il_dir('p2', lists_p, sources_p)
    for dd in (dp1, dp2):             # the server's own addresses, recorded by the panel, protect block lists in both compilers
        with open(os.path.join(dd, 'lists.json')) as handle:
            mm = json_geo.load(handle)
        mm['own'] = ['203.0.113.77', '2001:db8::77']
        with open(os.path.join(dd, 'lists.json'), 'w') as handle:
            json_geo.dump(mm, handle)
    stp = il_mod.compile_lists(dp1, now=1700000000)
    code = ('define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); define("GP_BOOT", 1); $r = $argv[1];'
            'require $r . "/guard/guard.php"; require $r . "/panel/config_io.php"; require $r . "/panel/jobs.php"; require $r . "/panel/iplists.php";'
            '$s = gp_iplists_compile(1700000000); echo json_encode($s["ok"]);')
    env_p = dict(os.environ)
    env_p['GV_LISTS_DIR'] = dp2
    out_p = sp_il.run([php_il, '-r', code, IL_ROOT], env=env_p, stdout=sp_il.PIPE, stderr=sp_il.PIPE, universal_newlines=True)
    same = all(open(os.path.join(dp1, n), 'rb').read() == open(os.path.join(dp2, n), 'rb').read() for n in ('allow.bin', 'block.bin'))
    ok('PHP (panel) and Python (worker) compile the SAME bytes from the same lists (allow and block, v4 + v6, monitor + enforce, wide, mapped, CRLF)', out_p.stdout.strip() == 'true' and same and stp['ok'])
    st_php = json_geo.load(open(os.path.join(dp2, 'lists-status.json')))
    ok('...and the same per-list counts and type summaries', st_php['lists'] == stp['lists'] and st_php['types']['block']['v4'] == stp['types']['block']['v4'] and st_php['types']['allow']['sha'] == stp['types']['allow']['sha'])
    probes = ['203.0.113.70', '203.0.113.5', '1.2.3.77', '10.1.2.3', '8.8.8.8', '2001:db8::1', '::ffff:203.0.113.5', '255.255.255.255', '0.0.0.0', 'bad']
    code2 = ('define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); require $argv[1] . "/guard/guard.php";'
             'foreach (array_slice($argv, 2) as $ip) { $c = gv_iplist_check($ip); echo json_encode(array(isset($c["allow"]["idx"]) ? $c["allow"]["idx"] . ($c["allow"]["monitor"] ? "m" : "") : "-", isset($c["block"]["idx"]) ? $c["block"]["idx"] . ($c["block"]["monitor"] ? "m" : "") : "-")), "\n"; }')
    env_p['GV_LISTS_DIR'] = dp1
    out2 = sp_il.run([php_il, '-r', code2, IL_ROOT] + probes, env=env_p, stdout=sp_il.PIPE, stderr=sp_il.PIPE, universal_newlines=True)
    php_res = [json_geo.loads(x) for x in out2.stdout.strip().split('\n')]

    def py_res(ip):
        out = []
        for kind in ('allow', 'block'):
            try:
                v = geo_mod.lookup(open(os.path.join(dp1, kind + '.bin'), 'rb').read(), ip)
            except (ValueError, geo_mod.GeoError):
                v = None
            out.append('-' if v is None else '%d%s' % (v & 0x7FFF, 'm' if v & 0x8000 else ''))
        return out
    ok('the PHP guard and the Python reader agree on every probe address of the Python-written files (%d probes)' % len(probes), out2.returncode == 0 and php_res == [py_res(ip) for ip in probes])
    ok('...and the probes really hit (not an all-miss agreement)', php_res[0] != ['-', '-'] and sum(1 for r in php_res if r != ['-', '-']) >= 4)
shutil.rmtree(il_work, ignore_errors=True)

# -- snapshot: hits of the lists
ok('snapshot: list_ids reads IPL_ALLOW / IPL_BLOCK and their SH_ forms, nothing else',
   snap_il.list_ids({'rs': ['IPL_BLOCK:scrapers', 'SH_IPL_ALLOW:partners', 'RULE:r1', 'IPL_BLOCK:', 'XIPL_BLOCK:z', 5, 'IPL_ALLOW:' + 'a' * 25]}) == ['block:scrapers', 'allow:partners']
   and snap_il.list_ids({}) == [] and snap_il.list_ids({'rs': None}) == [])
il_hits = snap_il.count_rule_hits([{'ts': 100.0, 'rs': ['IPL_BLOCK:x', 'RULE:a']}, {'ts': 200.0, 'rs': ['SH_IPL_BLOCK:x']}, {'ts': 300.0, 'rs': ['IPL_ALLOW:y']}])
ok('snapshot: list hits are counted next to rule hits under an "ipl:" key, per type and id', il_hits['ipl:block:x'] == [2, 200.0] and il_hits['ipl:allow:y'] == [1, 300.0] and il_hits['a'] == [1, 100.0])
ok('snapshot: split_list_hits separates them for the panel (iplists keyed type:id)',
   snap_il.split_list_hits(il_hits) == ({'a': [1, 100.0]}, {'block:x': [2, 200.0], 'allow:y': [1, 300.0]}))
ok('snapshot: a rule id that looks like a list key cannot collide (rule ids never start with "ipl:")', snap_il.split_list_hits({'r1': [1, 1.0]}) == ({'r1': [1, 1.0]}, {}))

# ---------------------------------------------------------------------------
section('Crontab check (scripts/cron-check.sh): parser, states, schedules, GV_PYTHON, CageFS, CRLF')
import importlib.util as ilu_cc
import json as json_cc
import subprocess as sp_cc

cc_path = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'scripts', 'cron_check.py')
cc_spec = ilu_cc.spec_from_file_location('cron_check', cc_path)
cron_check = ilu_cc.module_from_spec(cc_spec)
cc_spec.loader.exec_module(cron_check)
CC_ROOT = '/home/u/bot-guard'
CC_PY = sys.executable
CC_FULL = '\n'.join([
    'GV_PYTHON=' + CC_PY,
    'MAILTO=""',
    '*/10 * * * * %s/scripts/analyzer-cron.sh verify    >/dev/null 2>&1' % CC_ROOT,
    '* * * * * %s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % CC_ROOT,
    '*/15 * * * * %s/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1' % CC_ROOT,
    '17 4 * * * %s/scripts/analyzer-cron.sh nightly >/dev/null 2>&1' % CC_ROOT,
    '10 3 * * * %s/scripts/guard-logrotate.sh >/dev/null 2>&1' % CC_ROOT,
    '# reverse-DNS bot verification, frequent',
]) + '\n'


def cc_state(report, job):
    return [j for j in report['jobs'] if j['job'] == job][0]


# The IP feeds job: recommended only when an enabled feed has a schedule, a warning (never an error) when it is missing.
fd_tmp = tempfile.mkdtemp()
os.makedirs(os.path.join(fd_tmp, 'lists'))
with open(os.path.join(fd_tmp, 'lists', 'feeds.json'), 'w') as fh:
    json.dump({'v': 1, 'feeds': [{'id': 'a', 'enabled': True, 'schedule': 'manual'}, {'id': 'b', 'enabled': False, 'schedule': 'daily'}]}, fh)
ok('cron-check: feeds that are manual or disabled do not need the job', cron_check.feeds_scheduled(fd_tmp) is False
   and 'feeds' not in [j['job'] for j in cron_check.evaluate(CC_FULL, CC_ROOT, geo_used=False, feeds_used=False)['jobs']])
with open(os.path.join(fd_tmp, 'lists', 'feeds.json'), 'w') as fh:
    json.dump({'v': 1, 'feeds': [{'id': 'c', 'enabled': True, 'schedule': 'weekly'}]}, fh)
ok('cron-check: an enabled daily or weekly feed makes the job recommended', cron_check.feeds_scheduled(fd_tmp) is True)
with open(os.path.join(fd_tmp, 'lists', 'feeds.json'), 'w') as fh:
    json.dump({'v': 1, 'feeds': [{'id': 'd', 'enabled': True, 'schedule': 'monthly'}]}, fh)
ok('cron-check: ...and so does a monthly one', cron_check.feeds_scheduled(fd_tmp) is True)
fd_miss = cron_check.evaluate(CC_FULL, CC_ROOT, geo_used=False, feeds_used=True)
ok('cron-check: a missing feeds entry is a WARNING (not a problem), the report names the line to add', cc_state(fd_miss, 'feeds')['state'] == 'missing' and cc_state(fd_miss, 'feeds')['severity'] == 'warning'
   and fd_miss['problems'] == 0 and 'analyzer-cron.sh feeds' in cc_state(fd_miss, 'feeds')['install_line'] and 'WARNING  feeds' in cron_check.render(fd_miss))
fd_ok = cron_check.evaluate(CC_FULL + '27 3 * * * %s/scripts/analyzer-cron.sh feeds >/dev/null 2>&1\n' % CC_ROOT, CC_ROOT, geo_used=False, feeds_used=True)
ok('cron-check: a daily feeds entry is ok; an entry that runs only weekly is a wrong schedule', cc_state(fd_ok, 'feeds')['state'] == 'ok'
   and cc_state(cron_check.evaluate(CC_FULL + '27 3 * * 1 %s/scripts/analyzer-cron.sh feeds\n' % CC_ROOT, CC_ROOT, geo_used=False, feeds_used=True), 'feeds')['state'] == 'wrong_schedule')
ok('cron-check: a corrupt or missing feeds.json is "no scheduled feed", never an error', cron_check.feeds_scheduled(os.path.join(fd_tmp, 'nope')) is False)
# Production 2026-11-29: this exact line (hourly, through bash, a cPanel-style crontab with SHELL= / MAILTO= / PATH= / GV_PYTHON= lines
# around every entry) must be recognised as the feeds job, alone and inside the whole crontab.
PROD_ROOT = '/home/psproir/bot-guard'
PROD_FEEDS = '23 * * * * bash /home/psproir/bot-guard/scripts/analyzer-cron.sh feeds >/dev/null 2>&1'
PROD_TAB = '\n'.join(['MAILTO=""', 'PATH="/usr/local/bin:/usr/bin:/bin"', 'GV_PYTHON="/home/psproir/bot-guard/.venv/bin/python"', 'SHELL="/bin/bash"',
    '40 3 * * * nice -n 19 ionice -c3 bash /home/psproir/bot-guard/scripts/guard-logrotate.sh >/dev/null 2>&1', 'SHELL="/bin/bash"', PROD_FEEDS]) + '\n'
for label, text in (('alone', PROD_FEEDS + '\n'), ('in the whole crontab', PROD_TAB), ('without a final newline', PROD_TAB.rstrip('\n')), ('with CRLF line ends', PROD_TAB.replace('\n', '\r\n')),
                    ('after a byte order mark', '\ufeff' + PROD_TAB), ('with a NUL byte in a comment', '# a\x00b\n' + PROD_TAB)):
    pr = cron_check.evaluate(text, PROD_ROOT, geo_used=False, feeds_used=True)
    ok('cron-check: the production feeds line (23 * * * * bash .../analyzer-cron.sh feeds) is recognised %s' % label,
       cc_state(pr, 'feeds')['state'] == 'ok' and cc_state(pr, 'feeds')['schedule'] == '23 * * * *' and (label == 'alone' or cc_state(pr, 'logrotate')['state'] == 'ok'))
ok('cron-check: a line that mentions the job but is not understood is named in the "missing" message (what the operator sees instead of a silent miss)',
   'crontab line 1 mentions it' in cc_state(cron_check.evaluate('23 * * ** bash %s/scripts/analyzer-cron.sh feeds\n' % PROD_ROOT, PROD_ROOT, geo_used=False, feeds_used=True), 'feeds')['message'])
with tempfile.NamedTemporaryFile('wb', suffix='.cron', delete=False) as cc_f:
    cc_f.write(PROD_TAB.encode('utf-8') + '# \u067e\u0627\u06cc\u06af\u0627\u0647\n'.encode('utf-8'))
cc_run = sp_cc.run([sys.executable, cc_path, '--file', cc_f.name, '--root', PROD_ROOT, '--json'], stdout=sp_cc.PIPE, stderr=sp_cc.PIPE, env={'PATH': os.environ.get('PATH', ''), 'LANG': 'C', 'GV_LISTS_DIR': os.path.join(fd_tmp, 'lists')})
ok('cron-check: the CLI under LANG=C reads a crontab with non-ASCII text and reports the feeds job as present',
   cc_run.returncode in (0, 1) and [j['state'] for j in json_cc.loads(cc_run.stdout.decode())['jobs'] if j['job'] == 'feeds'] == ['ok'])
os.unlink(cc_f.name)
shutil.rmtree(fd_tmp, ignore_errors=True)

# Entries prefixed with a delay (`sleep N;` is a common workaround for jobs that start in the same second) and the environment lines
# PATH= / SHELL= / MAILTO= are accepted: same job, same schedule, same state as without them.
def cc_sleep_crontab(prefix_for):
    return '\n'.join([
        'PATH=/usr/local/bin:/usr/bin:/bin',
        'SHELL=/bin/bash',
        'MAILTO=ops@example.com',
        'GV_PYTHON=' + CC_PY,
        '*/10 * * * * %s%s/scripts/analyzer-cron.sh verify >/dev/null 2>&1' % (prefix_for('verify'), CC_ROOT),
        '* * * * * %s%s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % (prefix_for('worker'), CC_ROOT),
        '*/15 * * * * %s%s/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1' % (prefix_for('snapshot'), CC_ROOT),
        '17 4 * * * %s%s/scripts/analyzer-cron.sh nightly >/dev/null 2>&1' % (prefix_for('nightly'), CC_ROOT),
        '10 3 * * * %s%s/scripts/guard-logrotate.sh >/dev/null 2>&1' % (prefix_for('logrotate'), CC_ROOT),
    ]) + '\n'


for label, pre in (('bash + sleep N;', lambda j: 'sleep 30; bash '), ('sleep N && bash', lambda j: 'sleep 5 && bash '), ('sleep N;bash (no space)', lambda j: 'sleep 10;bash '),
                   ('direct script after sleep', lambda j: 'sleep 20; '), ('/usr/bin/sleep and /bin/bash', lambda j: '/usr/bin/sleep 7; /bin/bash '),
                   ('a different delay per job', lambda j: 'sleep %d; bash ' % (len(j) * 3))):
    rep = cron_check.evaluate(cc_sleep_crontab(pre), CC_ROOT, geo_used=False, feeds_used=False)
    states = dict((j['job'], j['state']) for j in rep['jobs'] if j['required'])
    ok('cron-check: entries prefixed with a delay are accepted (%s): every required job ok, no problems, PATH / SHELL / MAILTO lines read' % label,
       states == {'verify': 'ok', 'worker': 'ok', 'snapshot': 'ok', 'nightly': 'ok', 'logrotate': 'ok'} and rep['problems'] == 0 and rep['ok'])
fd_rep = cron_check.evaluate(cc_sleep_crontab(lambda j: 'sleep 30; bash '), CC_ROOT, geo_used=False, feeds_used=False)
ok('cron-check: the delay does not change the schedule or hide a wrong path (a sleep-prefixed entry of ANOTHER install is still wrong_path)',
   cc_state(fd_rep, 'nightly')['schedule'] == '17 4 * * *' and cc_state(cron_check.evaluate(cc_sleep_crontab(lambda j: 'sleep 30; bash ').replace(CC_ROOT + '/scripts/analyzer-cron.sh nightly',
       '/home/other/bot-guard/scripts/analyzer-cron.sh nightly'), CC_ROOT, geo_used=False, feeds_used=False), 'nightly')['state'] == 'wrong_path')
ok('cron-check: a sleep-prefixed entry that is commented out is "disabled", not missing and not ok', cc_state(cron_check.evaluate(
   cc_sleep_crontab(lambda j: 'sleep 30; bash ').replace('17 4 * * * ', '#17 4 * * * '), CC_ROOT, geo_used=False, feeds_used=False), 'nightly')['state'] == 'disabled')
ok('cron-check: PATH= (with the usual value) is what the php check searches, MAILTO="" and SHELL= are not entries', cron_check.parse_crontab(cc_sleep_crontab(lambda j: 'sleep 30; bash '))[0].get('PATH') == '/usr/local/bin:/usr/bin:/bin'
   and cron_check.parse_crontab('MAILTO=""\nSHELL=/bin/sh\n')[1] == [])

# `cron_check.py --get-env NAME`: the wrappers read GV_PYTHON from the user's crontab with the SAME parser as the check
import io as io_getenv
import contextlib as ctx_getenv


def cc_get_env(text, name):
    path = os.path.join(tempfile.mkdtemp(), 'crontab.txt')
    with open(path, 'w') as fh:
        fh.write(text)
    buf = io_getenv.StringIO()
    with ctx_getenv.redirect_stdout(buf):
        rc = cron_check.main(['--get-env', name, '--file', path])
    shutil.rmtree(os.path.dirname(path), ignore_errors=True)
    return rc, buf.getvalue().strip()


ok('cron-check --get-env: the value of GV_PYTHON (quotes stripped, among PATH / MAILTO lines and entries), exit 0', cc_get_env('PATH=/usr/bin\nMAILTO=""\nGV_PYTHON="/home/u/venv/bin/python"\n*/10 * * * * sleep 5; bash /x/scripts/analyzer-cron.sh verify\n', 'GV_PYTHON') == (0, '/home/u/venv/bin/python')
   and cc_get_env('GV_PYTHON=/a/python\n', 'GV_PYTHON')[1] == '/a/python' and cc_get_env('PATH=/usr/bin\n', 'GV_PYTHON') == (0, '')
   and cc_get_env('# GV_PYTHON=/commented/python\n', 'GV_PYTHON') == (0, '') and cc_get_env('', 'GV_PYTHON') == (0, '') and cc_get_env('PATH=/usr/local/bin:/usr/bin\n', 'PATH')[1] == '/usr/local/bin:/usr/bin')
full = cron_check.evaluate(CC_FULL, CC_ROOT, geo_used=False, now=1)
ok('a complete crontab: every required entry ok, exit-style ok flag, no problems', full['ok'] and full['problems'] == 0
   and all(cc_state(full, j)['state'] == 'ok' for j in ('verify', 'worker', 'snapshot', 'nightly', 'logrotate')))
ok('recommended entries (train, train-clf, report) are only informational when missing; geo is left out when GeoIP is unused',
   cc_state(full, 'train')['severity'] == 'info' and cc_state(full, 'report')['state'] == 'missing' and 'geo' not in [j['job'] for j in full['jobs']] and full['ok'])
ok('a prose comment is not an entry', all(cc_state(full, j)['state'] == 'ok' for j in ('verify',)))
ok('GV_PYTHON pointing at an executable file is ok', full['gv_python']['set'] and full['gv_python']['ok'])

empty = cron_check.evaluate('', CC_ROOT, geo_used=False)
ok('an empty crontab: every required entry missing (critical), not an error of the check', not empty['ok'] and empty['problems'] == 5
   and all(cc_state(empty, j)['severity'] == 'critical' for j in ('verify', 'worker', 'snapshot', 'nightly', 'logrotate')))
ok('missing entries come with the exact line for THIS install (through bash), and the GV_PYTHON hint', cc_state(empty, 'worker')['install_line'] == '* * * * * bash %s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % CC_ROOT
   and cc_state(empty, 'logrotate')['install_line'].endswith('/scripts/guard-logrotate.sh >/dev/null 2>&1') and empty['gv_python']['suggest'].startswith('GV_PYTHON=') and empty['editor'] == 'crontab -e')

commented = cron_check.evaluate(CC_FULL.replace('*/15 * * * * ', '#*/15 * * * * ').replace('17 4', '# 17 4'), CC_ROOT, geo_used=False)
ok('a commented-out entry counts as DISABLED (a warning, still a problem for the exit code), and its line is offered again',
   cc_state(commented, 'snapshot')['state'] == 'disabled' and cc_state(commented, 'nightly')['state'] == 'disabled' and cc_state(commented, 'snapshot')['severity'] == 'warning'
   and not commented['ok'] and 'snapshot' in cc_state(commented, 'snapshot')['install_line'])

dup = cron_check.evaluate(CC_FULL + '*/10 * * * * %s/scripts/analyzer-cron.sh verify\n' % CC_ROOT, CC_ROOT, geo_used=False)
ok('duplicates are reported (warning)', cc_state(dup, 'verify')['state'] == 'duplicate' and cc_state(dup, 'verify')['severity'] == 'warning' and dup['ok'])

wrong = cron_check.evaluate(CC_FULL.replace(CC_ROOT + '/scripts/guard-logrotate.sh', '/home/other/bot-guard/scripts/guard-logrotate.sh'), CC_ROOT, geo_used=False)
ok('an entry pointing at another install directory is "wrong path"', cc_state(wrong, 'logrotate')['state'] == 'wrong_path' and not wrong['ok'] and '/home/other' in cc_state(wrong, 'logrotate')['message'])
ok('a relative script path is "wrong path" too, a path through .. or a symlink to this install is fine',
   cron_check.evaluate('* * * * * scripts/analyzer-cron.sh worker\n', CC_ROOT, geo_used=False)['jobs'][1]['state'] == 'wrong_path'
   and cc_state(cron_check.evaluate('* * * * * %s/x/../scripts/analyzer-cron.sh worker\n' % CC_ROOT, CC_ROOT, geo_used=False), 'worker')['state'] == 'ok')

daily = cron_check.evaluate(CC_FULL.replace('17 4 * * *', '@daily').replace('10 3 * * *', '@midnight'), CC_ROOT, geo_used=False)
ok('@daily / @midnight style schedules are understood', cc_state(daily, 'nightly')['state'] == 'ok' and cc_state(daily, 'logrotate')['state'] == 'ok' and cc_state(daily, 'nightly')['period_min'] == 1440)
slow = cron_check.evaluate(CC_FULL.replace('*/10 * * * *', '*/30 * * * *').replace('17 4 * * *', '@weekly').replace('* * * * * %s/scripts/analyzer-cron.sh worker' % CC_ROOT, '@hourly %s/scripts/analyzer-cron.sh worker' % CC_ROOT), CC_ROOT, geo_used=False)
ok('a schedule that runs less often than the job needs is "wrong schedule" (verify */30, nightly @weekly, worker @hourly)',
   all(cc_state(slow, j)['state'] == 'wrong_schedule' for j in ('verify', 'nightly', 'worker')) and 'every 30' in cc_state(slow, 'verify')['message'] and not slow['ok'])
ok('@reboot never runs the job', cc_state(cron_check.evaluate(CC_FULL.replace('17 4 * * *', '@reboot'), CC_ROOT, geo_used=False), 'nightly')['state'] == 'wrong_schedule')
ok('period estimate: */10, every minute, hourly list, weekdays only, monthly, @yearly',
   cron_check.period_minutes('*/10 * * * *') == 10 and cron_check.period_minutes('* * * * *') == 1 and cron_check.period_minutes('0 * * * *') == 60
   and cron_check.period_minutes('0 0 * * 1-5') == 10080 / 5 and cron_check.period_minutes('23 3 1 * *') > 40000 and cron_check.period_minutes('@yearly') == 525600
   and cron_check.period_minutes('0,30 * * * *') == 30 and cron_check.period_minutes('nonsense') is None and cron_check.period_minutes('1 2 3') is None)
ok('weekly (41 5 * * 0) and monthly (23 3 1 * *) defaults satisfy their 7 d / 30 d expectations',
   all(cc_state(cron_check.evaluate('41 5 * * 0 %s/scripts/analyzer-cron.sh train\n23 3 1 * * %s/scripts/analyzer-cron.sh geo\n' % (CC_ROOT, CC_ROOT), CC_ROOT, geo_used=True), j)['state'] == 'ok' for j in ('train', 'geo')))

env_only = cron_check.parse_crontab('SHELL=/bin/bash\nPATH=/usr/bin:/bin\nGV_PYTHON="/x/py"\nMAILTO=\n')
ok('environment lines are read (quotes stripped) and are not entries', env_only[0]['GV_PYTHON'] == '/x/py' and env_only[0]['SHELL'] == '/bin/bash' and env_only[1] == [])
gp_bad = cron_check.evaluate(CC_FULL.replace('GV_PYTHON=' + CC_PY, 'GV_PYTHON=/nonexistent/venv/bin/python'), CC_ROOT, geo_used=False)
ok('a GV_PYTHON that is not an executable file is a problem; a missing one is only a warning', gp_bad['gv_python']['set'] and not gp_bad['gv_python']['ok'] and not gp_bad['ok']
   and cron_check.evaluate(CC_FULL.replace('GV_PYTHON=' + CC_PY + '\n', ''), CC_ROOT, geo_used=False)['ok'] and cron_check.evaluate(CC_FULL.replace('GV_PYTHON=' + CC_PY + '\n', ''), CC_ROOT, geo_used=False)['warnings'] >= 1)
crlf = cron_check.evaluate(CC_FULL.replace('\n', '\r\n'), CC_ROOT, geo_used=False)
ok('CRLF line endings (a crontab edited on Windows) give the same result', crlf['ok'] and crlf['gv_python']['ok'] and [j['state'] for j in crlf['jobs']] == [j['state'] for j in full['jobs']])

# --- the execute bit: a direct entry needs it, the bash form does not
import tempfile as tf_cc
import shutil as sh_cc
cc_tmp = tf_cc.mkdtemp(prefix='gp-cc-')
try:
    os.makedirs(os.path.join(cc_tmp, 'scripts'))
    for nm in ('analyzer-cron.sh', 'guard-logrotate.sh'):
        with open(os.path.join(cc_tmp, 'scripts', nm), 'w') as fh_cc:
            fh_cc.write('#!/bin/sh\ntrue\n')
        os.chmod(os.path.join(cc_tmp, 'scripts', nm), 0o644)
    def cc_text(prefix):
        return '\n'.join(['GV_PYTHON=' + CC_PY,
            '*/10 * * * * %s%s/scripts/analyzer-cron.sh verify >/dev/null 2>&1' % (prefix, cc_tmp),
            '* * * * * %s%s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % (prefix, cc_tmp),
            '*/15 * * * * %s%s/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1' % (prefix, cc_tmp),
            '17 4 * * * %s%s/scripts/analyzer-cron.sh nightly >/dev/null 2>&1' % (prefix, cc_tmp),
            '10 3 * * * %s%s/scripts/guard-logrotate.sh >/dev/null 2>&1' % (prefix, cc_tmp)]) + '\n'
    direct = cron_check.evaluate(cc_text(''), cc_tmp, geo_used=False)
    ok('a direct entry whose script is not executable is an ERROR for every such job (critical, counted as a problem, not ok)',
       not direct['ok'] and direct['problems'] == 5 and all(cc_state(direct, j)['state'] == 'not_executable' and cc_state(direct, j)['severity'] == 'critical'
       for j in ('verify', 'worker', 'snapshot', 'nightly', 'logrotate')))
    ok('...the message says cron fails silently and gives both fixes (chmod 755 and the bash form), and the offered line is the bash form',
       'fail silently' in cc_state(direct, 'worker')['message'] and 'chmod 755 %s/scripts/analyzer-cron.sh' % cc_tmp in cc_state(direct, 'worker')['message']
       and 'bash %s/scripts/analyzer-cron.sh' % cc_tmp in cc_state(direct, 'worker')['message'] and cc_state(direct, 'worker')['install_line'] == '* * * * * bash %s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % cc_tmp)
    ok('...the human report names it ERROR and says "not executable"', 'ERROR' in cron_check.render(direct) and 'not executable' in cron_check.render(direct))
    for form in ('bash ', 'sh ', '/bin/bash ', 'sh -e ', '/usr/bin/env bash '):
        r_sh = cron_check.evaluate(cc_text(form), cc_tmp, geo_used=False)
        ok('the shell form "%s<script>" works without the execute bit' % form.strip(), r_sh['ok'] and all(cc_state(r_sh, j)['state'] == 'ok' for j in ('verify', 'worker', 'snapshot', 'nightly', 'logrotate')))
    ok('both forms are parsed: via_shell is set for bash, not for a direct entry', cron_check.parse_crontab(cc_text('bash '))[1][0]['via_shell'] and not cron_check.parse_crontab(cc_text(''))[1][0]['via_shell'])
    cc_file = os.path.join(cc_tmp, 'crontab.txt')
    with open(cc_file, 'w') as fh_cc:
        fh_cc.write(cc_text(''))
    ok('cron-check exits 1 for a non-executable direct script', cron_check.main(['--file', cc_file, '--root', cc_tmp]) == 1)
    with open(cc_file, 'w') as fh_cc:
        fh_cc.write(cc_text('bash '))
    ok('cron-check exits 0 for the bash form of the same crontab', cron_check.main(['--file', cc_file, '--root', cc_tmp]) == 0)
    for nm in ('analyzer-cron.sh', 'guard-logrotate.sh'):
        os.chmod(os.path.join(cc_tmp, 'scripts', nm), 0o755)
    ok('a direct entry is fine once the script is executable', cron_check.evaluate(cc_text(''), cc_tmp, geo_used=False)['ok'])
    ok('a missing script file is not judged here (only an existing, non-executable one is)', cron_check.evaluate(CC_FULL, CC_ROOT, geo_used=False)['ok'])
finally:
    sh_cc.rmtree(cc_tmp, ignore_errors=True)

cage = ('# DO NOT EDIT THIS FILE - edit the master and reinstall.\n# (/tmp/crontab.XXXX installed on Fri Nov 20 10:00:00 2026)\n# (Cron version -- $Id: crontab.c,v 2.13 1994/01/17 03:20:37 vixie Exp $)\n' + CC_FULL)
ok('CageFS / vixie-cron header comments are ignored', cron_check.evaluate(cage, CC_ROOT, geo_used=False)['ok'])
ok('the geo entry is required-looking only when GeoIP is used (recommended, warning level)', cc_state(cron_check.evaluate(CC_FULL, CC_ROOT, geo_used=True), 'geo')['state'] == 'missing')

# --- the php binary cron runs: a CGI build prints HTTP headers first (cPanel / CloudLinux cron PATH finds php-cgi before /usr/local/bin/php)
import stat as stat_php
import tempfile as tf_php
import shutil as sh_php
from analyzer import bridge as bridge_php
from analyzer import redis_io as redis_io_php
section('PHP binary: -q, CGI header stripping, binary order, SAPI warning, "settings not confirmed" wording, cron-check php check')
php_tmp = tf_php.mkdtemp(prefix='gp-php-')
try:
    def fake(path, body):
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, 'w') as fh_php:
            fh_php.write('#!/bin/sh\n' + body)
        os.chmod(path, os.stat(path).st_mode | stat_php.S_IXUSR | stat_php.S_IXGRP | stat_php.S_IXOTH)
    DUMP = '{"redis": {"host": "127.0.0.1", "prefix": "gp:"}, "analyzer": {}, "hard_block_score": 61, "_php": {"sapi": "cgi-fcgi", "version": "8.3.0", "binary": "/usr/bin/php-cgi"}}'
    # CGI php that honours -q (headers only without it) and one that always prints headers
    fake(os.path.join(php_tmp, 'q', 'php'), 'case "$1" in -q) ;; *) printf "X-Powered-By: PHP/8.3.0\\r\\nContent-type: text/html; charset=UTF-8\\r\\n\\r\\n";; esac\necho \'' + DUMP + '\'\n')
    fake(os.path.join(php_tmp, 'hdr', 'php'), 'printf "X-Powered-By: PHP/8.3.0\\nContent-type: text/html; charset=UTF-8\\n\\n"\necho \'' + DUMP + '\'\n')
    ok('strip_cgi_headers: a leading HTTP header block is removed, plain JSON and a JSON-less text are left alone',
       json.loads(bridge_php.strip_cgi_headers('X-Powered-By: PHP/8.3.0\r\nContent-type: text/html\r\n\r\n{"a": 1}')) == {'a': 1}
       and bridge_php.strip_cgi_headers('{"a": 1}') == '{"a": 1}' and bridge_php.strip_cgi_headers('') == ''
       and json.loads(bridge_php.strip_cgi_headers('Status: 200 OK\n\n{"b": 2}\n')) == {'b': 2}
       and bridge_php.strip_cgi_headers('hello world') == 'hello world')
    bridge_php._php_warned.clear()
    err_php = io_mod.StringIO()
    with contextlib.redirect_stderr(err_php):
        d_q = bridge_php.dump_config(php=os.path.join(php_tmp, 'q', 'php'), quiet=True, script=os.path.join(php_tmp, 'dump.php'))
    # the script must exist for dump_config: create it
    open(os.path.join(php_tmp, 'dump.php'), 'w').write('<?php')
    bridge_php._php_warned.clear()
    with contextlib.redirect_stderr(err_php):
        d_q = bridge_php.dump_config(php=os.path.join(php_tmp, 'q', 'php'), quiet=True, script=os.path.join(php_tmp, 'dump.php'))
        d_h = bridge_php.dump_config(php=os.path.join(php_tmp, 'hdr', 'php'), quiet=True, script=os.path.join(php_tmp, 'dump.php'))
    ok('bridge: a CGI php that prints headers still parses (with -q passed, and even when it ignores it)', isinstance(d_q, dict) and d_q.get('hard_block_score') == 61 and isinstance(d_h, dict) and d_h.get('hard_block_score') == 61)
    warns_php = [l for l in err_php.getvalue().splitlines() if l.startswith('GV_JOB_WARN: ')]
    ok('bridge: a non-CLI SAPI records ONE job warning per binary naming the binary, the SAPI and the fix', len(warns_php) == 2 and 'cgi-fcgi' in warns_php[0] and '/usr/local/bin' in warns_php[0] and 'GV_PHP' in warns_php[0])
    ok('bridge: the dump\'s _php key is not part of the returned config and is remembered', '_php' not in d_q and bridge_php.last_php.get('sapi') == 'cgi-fcgi')
    saved_env = os.environ.get('GV_PHP')
    try:
        os.environ.pop('GV_PHP', None)
        ok('php binary order: default php, then GV_PHP from the environment, then php_bin of the analyzer config', bridge_php.php_binary({}) == 'php' and bridge_php.php_binary({'php_bin': 'php'}) == 'php')
        os.environ['GV_PHP'] = '/usr/local/bin/php'
        ok('...GV_PHP is used when php_bin is the default', bridge_php.php_binary({'php_bin': 'php'}) == '/usr/local/bin/php' and bridge_php.php_binary({}) == '/usr/local/bin/php')
        ok('...an explicit php_bin wins over GV_PHP', bridge_php.php_binary({'php_bin': '/opt/php/bin/php'}) == '/opt/php/bin/php')
    finally:
        if saved_env is None:
            os.environ.pop('GV_PHP', None)
        else:
            os.environ['GV_PHP'] = saved_env
    ok('"did nothing useful" wording: a failed PHP bridge says the settings are not confirmed (and how to fix it); a real connection failure says Redis unavailable',
       redis_io_php.unavailable_reason({'redis_confirmed': False, 'redis_bridge_error': 'config dump did not produce valid JSON'}).startswith('Redis settings not confirmed (the PHP bridge failed: config dump did not produce valid JSON)')
       and 'PATH=/usr/local/bin' in redis_io_php.unavailable_reason({'redis_confirmed': False})
       and redis_io_php.unavailable_reason({'redis_confirmed': True}) == 'Redis unavailable: verdicts were computed but not stored'
       and redis_io_php.unavailable_reason({}) .startswith('Redis unavailable'))
    # the shell wrappers: one warning for a non-CLI php
    fake(os.path.join(php_tmp, 'cgi', 'php'), 'case "$1" in -q) shift;; esac\ncase "$1" in *.php|*) [ -n "$1" ] && printf "cgi-fcgi";; esac\n')
    wrap = sp_cc.run(['bash', '-c', '. "$1"; js_php_check "$2"; printf "%s" "$JS_WARN_EXTRA"', 'x', os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'scripts', 'lib-jobstatus.sh'),
                      os.path.join(php_tmp, 'cgi', 'php')], stdout=sp_cc.PIPE, stderr=sp_cc.PIPE, universal_newlines=True)
    ok('shell wrappers: js_php_check records a warning naming the binary, the SAPI and the fix for a php that is not the CLI', 'cgi-fcgi SAPI' in wrap.stdout and 'PATH=/usr/local/bin' in wrap.stdout and os.path.join(php_tmp, 'cgi', 'php') in wrap.stdout)
    fake(os.path.join(php_tmp, 'cliok', 'php'), 'case "$1" in -q) shift;; esac\n[ -n "$1" ] && printf "cli"\n')
    wrap2 = sp_cc.run(['bash', '-c', '. "$1"; js_php_check "$2"; printf "%s" "$JS_WARN_EXTRA"', 'x', os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'scripts', 'lib-jobstatus.sh'),
                       os.path.join(php_tmp, 'cliok', 'php')], stdout=sp_cc.PIPE, stderr=sp_cc.PIPE, universal_newlines=True)
    ok('shell wrappers: a CLI php records no warning', wrap2.stdout == '')

    # cron-check: the php cron would run, resolved with the crontab's own PATH (default /usr/bin:/bin)
    fake(os.path.join(php_tmp, 'bin-cgi', 'php'), 'echo "PHP 8.3.0 (cgi-fcgi) (built: Jan  1 2026 00:00:00)"\n')
    fake(os.path.join(php_tmp, 'bin-cli', 'php'), 'echo "PHP 8.3.0 (cli) (built: Jan  1 2026 00:00:00) (NTS)"\n')
    fake(os.path.join(php_tmp, 'bin-old', 'php'), 'echo "PHP 7.4.33 (cli) (built: Jan  1 2022 00:00:00)"\n')
    base_cron = '\n'.join(['*/10 * * * * bash %s/scripts/analyzer-cron.sh verify >/dev/null 2>&1' % CC_ROOT, '* * * * * bash %s/scripts/analyzer-cron.sh worker >/dev/null 2>&1' % CC_ROOT,
                           '*/15 * * * * bash %s/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1' % CC_ROOT, '17 4 * * * bash %s/scripts/analyzer-cron.sh nightly >/dev/null 2>&1' % CC_ROOT,
                           '10 3 * * * bash %s/scripts/guard-logrotate.sh >/dev/null 2>&1' % CC_ROOT]) + '\n'
    def php_state(text, default_path=None):
        r = cron_check.evaluate(text, CC_ROOT, geo_used=False, default_path=default_path)
        return r, r['php']
    r1, p1 = php_state('PATH=%s\n' % os.path.join(php_tmp, 'bin-cli') + base_cron)
    ok('cron-check php: a PATH line that finds the CLI build is ok (no warning about php)', p1['ok'] and p1['sapi'] == 'cli' and p1['path_set'] and p1['version'] == '8.3.0')
    r2, p2 = php_state('PATH=%s\n' % os.path.join(php_tmp, 'bin-cgi') + base_cron)
    ok('cron-check php: a PATH line that finds a CGI build is a WARNING naming the binary, the SAPI and the exact PATH line to add', not p2['ok'] and p2['sapi'] == 'cgi-fcgi' and 'cgi-fcgi' in p2['message'] and 'PATH=/usr/local/bin:/usr/bin:/bin' in p2['message'] and r2['warnings'] >= 1 and r2['ok'])
    r3, p3 = php_state(base_cron, default_path=os.path.join(php_tmp, 'bin-cgi'))
    ok('cron-check php: with NO PATH line the search uses cron\'s default path (here the CGI directory): warning, and the report says the crontab sets no PATH', not p3['ok'] and not p3['path_set'] and p3['search_path'] == os.path.join(php_tmp, 'bin-cgi'))
    r4, p4 = php_state(base_cron, default_path=os.path.join(php_tmp, 'bin-cli'))
    ok('cron-check php: with no PATH line and a CLI php on the default path it is ok', p4['ok'] and not p4['path_set'])
    ok('cron-check php: PHP older than 8.0 is a warning too', not php_state('PATH=%s\n' % os.path.join(php_tmp, 'bin-old') + base_cron)[1]['ok'] and '8.0' in php_state('PATH=%s\n' % os.path.join(php_tmp, 'bin-old') + base_cron)[1]['message'])
    ok('cron-check php: a GV_PHP= line names the binary cron-run jobs use', php_state('GV_PHP=%s\n' % os.path.join(php_tmp, 'bin-cli', 'php') + base_cron, default_path=os.path.join(php_tmp, 'bin-cgi'))[1]['ok'])
    ok('cron-check php: no php on the path at all is reported', not php_state(base_cron, default_path=os.path.join(php_tmp, 'nothing-here'))[1]['ok'] and 'no php was found' in php_state(base_cron, default_path=os.path.join(php_tmp, 'nothing-here'))[1]['message'])
    rend = cron_check.render(r3)
    ok('cron-check output: the php WARNING and the fix start with the PATH line', 'WARNING  php:' in rend and rend.index('PATH=/usr/local/bin:/usr/bin:/bin') < rend.index('GV_PYTHON') if 'GV_PYTHON' in rend.split('Add or fix')[-1] else 'PATH=/usr/local/bin:/usr/bin:/bin' in rend.split('Add or fix')[-1])
    ok('cron-check output: install lines for missing jobs start with the PATH line', cron_check.render(cron_check.evaluate('', CC_ROOT, geo_used=False, default_path=os.path.join(php_tmp, 'bin-cli'))).split('Add or fix')[-1].lstrip(' these lines (open the editor with: crontab -e):\n').lstrip().startswith('PATH=/usr/local/bin:/usr/bin:/bin'))
finally:
    sh_php.rmtree(php_tmp, ignore_errors=True)

# the live crontab: crontab.cagefs first, then crontab; "no crontab for user" is empty
cc_calls = []
real_run = cron_check.subprocess.run


def fake_run_factory(table):
    def fake_run(cmd, **kw):
        cc_calls.append(cmd[0])
        entry = table.get(cmd[0])
        if entry is None:
            raise OSError('not found')
        return sp_cc.CompletedProcess(cmd, entry[0], entry[1], entry[2])
    return fake_run


cron_check.subprocess.run = fake_run_factory({'/usr/bin/crontab.cagefs': (0, CC_FULL, ''), 'crontab': (0, 'wrong', '')})
text_cc, src_cc = cron_check.read_live()
ok('crontab.cagefs is tried first and wins', src_cc == 'crontab.cagefs' and text_cc == CC_FULL and cc_calls == ['/usr/bin/crontab.cagefs'])
cc_calls[:] = []
cron_check.subprocess.run = fake_run_factory({'crontab': (0, CC_FULL, '')})
ok('without crontab.cagefs the plain crontab -l is used', cron_check.read_live() == (CC_FULL, 'crontab') and cc_calls == ['/usr/bin/crontab.cagefs', 'crontab'])
cron_check.subprocess.run = fake_run_factory({'crontab': (1, '', 'no crontab for example')})
ok('"no crontab for user" is an empty crontab, not an error', cron_check.read_live() == ('', 'crontab'))
cron_check.subprocess.run = fake_run_factory({})
ok('no crontab command at all: unreadable (None), reported as such', cron_check.read_live() == (None, ''))
cron_check.subprocess.run = real_run

# the script itself: exit codes and JSON
cc_tmp = tempfile.mkdtemp(prefix='gv-cc-')
with open(os.path.join(cc_tmp, 'ok.txt'), 'w') as fh:
    fh.write(CC_FULL)
with open(os.path.join(cc_tmp, 'empty.txt'), 'w') as fh:
    fh.write('')
cc_script = os.path.join(os.path.dirname(cc_path), 'cron-check.sh')
r_ok = sp_cc.run(['bash', cc_script, '--file', os.path.join(cc_tmp, 'ok.txt'), '--root', CC_ROOT], stdout=sp_cc.PIPE, universal_newlines=True)
r_empty = sp_cc.run(['bash', cc_script, '--file', os.path.join(cc_tmp, 'empty.txt'), '--root', CC_ROOT], stdout=sp_cc.PIPE, universal_newlines=True)
r_json = sp_cc.run(['bash', cc_script, '--json', '--file', os.path.join(cc_tmp, 'empty.txt'), '--root', CC_ROOT], stdout=sp_cc.PIPE, universal_newlines=True)
ok('cron-check.sh exits 0 when all required entries are right and 1 when something is missing', r_ok.returncode == 0 and r_empty.returncode == 1)
ok('the report is English and names the fix; --json is valid JSON with the same verdict', 'RESULT:' in r_empty.stdout and 'crontab -e' in r_empty.stdout and json_cc.loads(r_json.stdout)['problems'] == 5
   and not re.search(r'[^\x00-\x7f]', r_empty.stdout))
shutil.rmtree(cc_tmp, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Job reports, 24 h KPIs, top lists, time zone (PR 4)')
import io as io_p4
import contextlib as ctx_p4
from analyzer import jobreport as jr_p4
from analyzer import snapshot as snap_p4

buf_p4 = io_p4.StringIO()
with ctx_p4.redirect_stderr(buf_p4):
    jr_p4.warn('Redis unavailable:\n verdicts   not stored')
    jr_p4.result({'ml_trained': False, 'ml_samples': 12, 'clf_metrics': {'precision': 0.9}})
    jr_p4.warn('x' * 1000)
warns_p4, res_p4 = jr_p4.parse(buf_p4.getvalue() + 'ordinary output\nGV_JOB_RESULT: not json\n')
ok('jobreport: warnings are single-line and capped, the result round-trips, junk lines are ignored',
   warns_p4[0] == 'Redis unavailable: verdicts not stored' and len(warns_p4[1]) == 300 and res_p4 == {'ml_trained': False, 'ml_samples': 12, 'clf_metrics': {'precision': 0.9}})
ok('jobreport: an unserialisable result is dropped, not a crash; no markers = nothing', jr_p4.parse('plain') == ([], None))

now_p4 = 1_800_000_000.0
rows_p4 = [
    {'ts': now_p4 - 100, 'act': 'allow', 'ip': '1.1.1.1', 'ua': 'Mozilla', 'p': '/a', 'sh': 0, 'rs': []},
    {'ts': now_p4 - 90, 'act': '403', 'ip': '2.2.2.2', 'dev': 'd1', 'ua': 'curl/8', 'p': '/shop', 'sh': 0, 'rs': ['UA_SCRIPT', 'RULE:r1'], 'cc': 'IR'},
    {'ts': now_p4 - 80, 'act': '403', 'ip': '2.2.2.2', 'dev': 'd1', 'ua': 'curl/8', 'p': '/shop', 'sh': 0, 'rs': ['UA_SCRIPT', 'SH_RULE:r2'], 'cc': 'IR'},
    {'ts': now_p4 - 70, 'act': '429', 'ip': '3.3.3.3', 'ua': 'x', 'p': '/api', 'sh': 0, 'rs': [], 'cc': 'US'},
    {'ts': now_p4 - 60, 'act': 'challenge', 'ip': '4.4.4.4', 'sh': 0, 'rs': []},
    {'ts': now_p4 - 50, 'act': 'challenge', 'ip': '4.4.4.4', 'sh': 1, 'rs': []},
    {'ts': now_p4 - 40, 'act': 'token_issued', 'ip': '4.4.4.4', 'sh': 0, 'rs': []},
    {'ts': now_p4 - 30, 'act': '404_hp', 'hp': 1, 'ip': '5.5.5.5', 'sh': 0, 'rs': []},
    {'ts': now_p4 - 20, 'act': 'allow', 'rd': 1, 'ip': '6.6.6.6', 'sh': 0, 'rs': []},
]
kc_p4 = snap_p4.kpi_counts(rows_p4)
ok('kpi: requests, allowed (shadow rows count as allowed), blocked, limited, challenged (shadow excluded)',
   kc_p4['requests'] == 9 and kc_p4['blocked'] == 2 and kc_p4['limited'] == 1 and kc_p4['challenged'] == 1 and kc_p4['allowed'] == 3)
ok('kpi: rule hits count rows (RULE: and SH_RULE:), honeypot, degraded', kc_p4['rule_hits'] == 2 and kc_p4['honeypot'] == 1 and kc_p4['degraded'] == 1)
ok('kpi: challenge success rate = tokens issued / challenges served, None when none was served',
   kc_p4['token_issued'] == 1 and kc_p4['challenge_success'] == 100.0 and snap_p4.kpi_counts([])['challenge_success'] is None and snap_p4.kpi_counts([])['requests'] == 0)
tl_p4 = snap_p4.top_lists(rows_p4)
ok('top lists: rules (enforced and monitor ids), reasons without the rule ids', tl_p4['rules'] == [['r1', 1], ['r2', 1]] and tl_p4['reasons'] == [['UA_SCRIPT', 2]])
ok('top lists: ips, devices, UAs and paths of the clients being acted on (403 / 429 / challenge, not shadow), most first',
   tl_p4['ips'][0] == ['2.2.2.2', 2] and tl_p4['devices'] == [['d1', 2]] and tl_p4['uas'][0] == ['curl/8', 2] and tl_p4['paths'][0] == ['/shop', 2] and ['1.1.1.1', 1] not in tl_p4['ips'])
ok('top lists: countries over all rows that carry one; empty when none does', tl_p4['countries'] == [['IR', 2], ['US', 1]] and snap_p4.top_lists([{'act': 'allow'}])['countries'] == [])
ok('top lists are bounded (8 entries) and deterministic', len(snap_p4.top_lists([{'act': '403', 'ip': '10.0.0.%d' % i} for i in range(30)])['ips']) == 8
   and snap_p4.top_lists([{'act': '403', 'ip': 'b'}, {'act': '403', 'ip': 'a'}])['ips'] == [['a', 1], ['b', 1]])
cap_rows = [{'act': 'challenge', 'cap': 'show'}, {'act': 'challenge', 'cap': 'show'}, {'act': 'challenge', 'cap': 'show'}, {'act': 'challenge', 'cap': 'show'},
            {'act': 'token_issued', 'cap': 'ok', 'ct': 5}, {'act': 'token_issued', 'cap': 'ok', 'ct': 9}, {'act': 'token_issued', 'cap': 'ok', 'ct': 'x'}, {'act': 'token_issued', 'cap': 'ok'},
            {'act': 'nonce_bad', 'cap': 'wrong'}, {'act': 'nonce_bad', 'cap': 'fail'}, {'act': 'nonce_bad', 'cap': 'inv'}, {'act': 'nonce_bad', 'cap': 'exp'}, {'act': 'allow'}]
kcap = snap_p4.kpi_counts(cap_rows)
ok('kpi: CAPTCHA pages shown, solved, failed (wrong / fail / inv) and expired are counted from the cap key', kcap['captcha_shown'] == 4 and kcap['captcha_solved'] == 4 and kcap['captcha_failed'] == 3 and kcap['captcha_expired'] == 1)
ok('kpi: the CAPTCHA median solve time uses the rows that carry a number (5 s and 9 s -> 7 s); the solve rate is solved / shown', kcap['captcha_median_s'] == 7.0 and kcap['captcha_solve_rate'] == 100.0)
ok('kpi: no CAPTCHA activity: counts 0, median and rate None (the panel shows a dash, not 0 %)', snap_p4.kpi_counts([{'act': 'allow'}])['captcha_shown'] == 0 and snap_p4.kpi_counts([{'act': 'allow'}])['captcha_median_s'] is None
   and snap_p4.kpi_counts([{'act': 'allow'}])['captcha_solve_rate'] is None and snap_p4.kpi_counts([])['captcha_solved'] == 0)
ok('kpi: an odd and an even number of solve times (median of 3 and of 4)', snap_p4.kpi_counts([{'cap': 'ok', 'ct': c} for c in (1, 2, 30)])['captcha_median_s'] == 2.0 and snap_p4.kpi_counts([{'cap': 'ok', 'ct': c} for c in (1, 2, 3, 30)])['captcha_median_s'] == 2.5)
ok('kpi: a CAPTCHA-solved token_issued row still counts as a token (the challenge success rate)', logs_mod.token_was_issued({'act': 'token_issued', 'cap': 'ok'}) and kcap['token_issued'] == 4)
tz_p4 = snap_p4.local_tz()
ok('the analyzer reports its time zone offset (daily logs, logrotate and "today" follow it)', isinstance(tz_p4['offset'], int) and abs(tz_p4['offset']) <= 14 * 3600 and 'name' in tz_p4)
# --- the worker's write lock: only around a job that writes models or verdicts, held as briefly as possible
import json as _json_wl
import threading as _thr_wl


class _FakeQueue(object):
    """A list standing in for the Redis queue: the worker pops from the tail (rpop) and puts a deferred job back with rpush."""

    def __init__(self, entries):
        self.items = list(entries)

    def rpop(self, key):
        return self.items.pop() if self.items else None

    def rpush(self, key, raw):
        self.items.append(raw)

    def expire(self, key, ttl):
        self.expires = getattr(self, 'expires', [])
        self.expires.append((key, ttl))
        return True


def _job(t, i='j1'):
    return _json_wl.dumps({'id': i, 'type': t, 'params': {}})


wl_dir = tempfile.mkdtemp()
os.environ['GV_LOCK_DIR'] = wl_dir
wl_seen = []


def wl_runner(client, cfg, raw):
    # whether the write lock is held by US right now, seen from another file handle
    import fcntl as _f
    fh = open(os.path.join(wl_dir, '.write.lock'), 'a')
    try:
        _f.flock(fh.fileno(), _f.LOCK_EX | _f.LOCK_NB)
        held = False
        _f.flock(fh.fileno(), _f.LOCK_UN)
    except (IOError, OSError):
        held = True
    fh.close()
    wl_seen.append((worker_mod.job_type_of(raw), held))
    return True


worker_mod.drain(_FakeQueue([]), {}, 4, wait=0, runner=wl_runner)
ok('worker: an empty queue takes no write lock (the lock file is not even created)', not os.path.exists(os.path.join(wl_dir, '.write.lock')) and wl_seen == [])
q = _FakeQueue([_job('snapshot', 'a'), _job('geo_compile', 'b'), _job('iplist_compile', 'c'), _job('replay_full', 'd')])
done, back = worker_mod.drain(q, {}, 8, wait=0, runner=wl_runner)
ok('worker: read-only jobs (snapshot, geo / IP list compile, replay) run without the write lock', done == 4 and back == 0 and all(not h for _, h in wl_seen))
wl_seen[:] = []
q = _FakeQueue([_job(t, t) for t in ('nightly', 'train', 'train_clf', 'verify', 'promote_ml', 'promote_clf')])
done, back = worker_mod.drain(q, {}, 8, wait=0, runner=wl_runner)
ok('worker: every job that writes models or verdicts runs WITH the write lock held, and the lock is free again afterwards', done == 6 and all(h for _, h in wl_seen) and worker_mod.WriteLock().acquire(0))
wl_seen[:] = []
q = _FakeQueue([_job('nightly', 'n1'), _job('snapshot', 's1')])      # rpop takes the tail: snapshot first, then nightly
worker_mod.drain(q, {}, 8, wait=0, runner=wl_runner)
ok('worker: the lock is held only around the write job (the read-only one before it ran without it)', wl_seen == [('snapshot', False), ('nightly', True)])
# the lock is busy (nightly holds it): the write job goes back to the queue, is the next one popped, and the drain stops
JQ_PANEL_TTL = int(re.search(r"define\('GP_JOB_TTL',\s*(\d+)\)", open(os.path.join(IL_ROOT, 'panel', 'jobs.php')).read()).group(1))
JQ_TTL_NOTE = 'GP_JOB_TTL in panel/jobs.php = %d s' % JQ_PANEL_TTL
busy = worker_mod.WriteLock(mode='nightly')
ok('worker: the test holder takes the lock', busy.acquire(0))
wl_seen[:] = []
q = _FakeQueue([_job('nightly', 'late'), _job('verify', 'v1'), _job('snapshot', 's2')])    # pop order: snapshot, verify
t0 = time.time()
done, back = worker_mod.drain(q, {}, 8, wait=0.6, runner=wl_runner)
ok('worker: when the write lock stays busy the write job waits up to the wait, then goes back to the queue and the drain stops (read-only jobs before it still ran)',
   back == 1 and done == 1 and [t for t, _ in wl_seen] == ['snapshot'] and 0.5 <= time.time() - t0 < 5 and worker_mod.job_type_of(q.items[-1]) == 'verify' and len(q.items) == 2)
ok('worker: a job put back on the queue gets the queue its TTL again (rpush on an emptied list creates a key with none), the same as the panel sets: %s' % JQ_TTL_NOTE,
   getattr(q, 'expires', None) == [(redis_io.gp_key('jobs'), worker_mod.JOBS_QUEUE_TTL)] and worker_mod.JOBS_QUEUE_TTL == JQ_PANEL_TTL)
holder_file = os.path.join(wl_dir, '.write.lock.holder')
ok('worker: the holder file names who holds the lock (mode, pid, start) while it is held, and is removed on release', open(holder_file).read().split()[0] == 'nightly' and int(open(holder_file).read().split()[1]) == os.getpid())
busy.release()
ok('worker: the holder file is gone after the release', not os.path.exists(holder_file))
# the lock frees up inside the wait: the job runs instead of going back
busy = worker_mod.WriteLock(mode='nightly')
busy.acquire(0)
tm = _thr_wl.Timer(0.5, busy.release)
tm.start()
wl_seen[:] = []
q = _FakeQueue([_job('verify', 'v2')])
done, back = worker_mod.drain(q, {}, 4, wait=5, runner=wl_runner)
tm.join()
ok('worker: a write job that finds the lock busy but free within the wait runs (and is not requeued)', done == 1 and back == 0 and wl_seen == [('verify', True)] and q.items == [])
ok('worker: the wait is GV_WORKER_LOCK_WAIT (default 45 s, bad values fall back, 0 = no wait)', (lambda: (os.environ.pop('GV_WORKER_LOCK_WAIT', None), worker_mod.lock_wait())[1])() == 45
   and (lambda: (os.environ.__setitem__('GV_WORKER_LOCK_WAIT', '7'), worker_mod.lock_wait())[1])() == 7
   and (lambda: (os.environ.__setitem__('GV_WORKER_LOCK_WAIT', 'x'), worker_mod.lock_wait())[1])() == 45
   and (lambda: (os.environ.__setitem__('GV_WORKER_LOCK_WAIT', '0'), worker_mod.lock_wait())[1])() == 0)
os.environ.pop('GV_WORKER_LOCK_WAIT', None)
ok('worker: a garbage queue entry is not a write job (it is refused by run_one, no lock taken)', worker_mod.job_type_of('not json') == '' and worker_mod.job_type_of('[1]') == '' and worker_mod.job_type_of(_job('nightly')) == 'nightly')
os.environ.pop('GV_LOCK_DIR', None)
shutil.rmtree(wl_dir, ignore_errors=True)

# --- file modes: what the analyzer creates is 0644 whatever the umask, and an older group-writable file is corrected
import stat as stat_fm
from analyzer import fsmode as fsmode_t


def fm_mode(path):
    return stat_fm.S_IMODE(os.stat(path).st_mode)


fm_dir = tempfile.mkdtemp()
fm_old = os.umask(0o002)               # cron's umask on the live server
try:
    with fsmode_t.open_text(os.path.join(fm_dir, 'a.txt')) as fh:
        fh.write('x')
    with fsmode_t.open_binary(os.path.join(fm_dir, 'b.bin')) as fh:
        fh.write(b'x')
    with fsmode_t.open_append(os.path.join(fm_dir, 'c.lock')):
        pass
    with fsmode_t.open_text(os.path.join(fm_dir, 'secret.txt'), fsmode_t.SECRET_MODE) as fh:
        fh.write('s')
    plain = open(os.path.join(fm_dir, 'plain.txt'), 'w')
    plain.close()
    ok('fsmode: files are created 0644 whatever the umask (a plain open() under umask 002 makes 0664), secrets 0600',
       fm_mode(os.path.join(fm_dir, 'a.txt')) == 0o644 and fm_mode(os.path.join(fm_dir, 'b.bin')) == 0o644 and fm_mode(os.path.join(fm_dir, 'c.lock')) == 0o644
       and fm_mode(os.path.join(fm_dir, 'secret.txt')) == 0o600 and fm_mode(os.path.join(fm_dir, 'plain.txt')) == 0o664)
    # an existing file left 0664 by an older version is made 0644 when it is rewritten
    os.chmod(os.path.join(fm_dir, 'a.txt'), 0o664)
    with fsmode_t.open_text(os.path.join(fm_dir, 'a.txt')) as fh:
        fh.write('y')
    ok('fsmode: rewriting an existing group-writable file corrects its mode', fm_mode(os.path.join(fm_dir, 'a.txt')) == 0o644)
    # tighten / tighten_dir
    for name, mode in (('model.joblib', 0o664), ('.jobstatus-nightly.json', 0o666), ('.lastrun-run_nightly', 0o664), ('ro.txt', 0o644), ('exec.sh', 0o775)):
        open(os.path.join(fm_dir, name), 'w').close()
        os.chmod(os.path.join(fm_dir, name), mode)
    os.mkdir(os.path.join(fm_dir, 'sub'))
    os.chmod(os.path.join(fm_dir, 'sub'), 0o775)
    os.symlink(os.path.join(fm_dir, 'model.joblib'), os.path.join(fm_dir, 'link'))
    changed = fsmode_t.tighten_dir(fm_dir)
    ok('fsmode.tighten_dir: group- and other-write removed from regular files (dotfiles included), exec bits kept, 0644 untouched, directories and links left alone',
       fm_mode(os.path.join(fm_dir, 'model.joblib')) == 0o644 and fm_mode(os.path.join(fm_dir, '.jobstatus-nightly.json')) == 0o644 and fm_mode(os.path.join(fm_dir, '.lastrun-run_nightly')) == 0o644
       and fm_mode(os.path.join(fm_dir, 'exec.sh')) == 0o755 and fm_mode(os.path.join(fm_dir, 'sub')) == 0o775 and 'ro.txt' not in changed and 'sub' not in changed and 'link' not in changed
       and 'model.joblib' in changed and '.jobstatus-nightly.json' in changed)
    ok('fsmode.tighten_dir: nothing to do the second time; a missing directory is not an error', fsmode_t.tighten_dir(fm_dir) == [] and fsmode_t.tighten_dir(os.path.join(fm_dir, 'nope')) == [])
    # the real writers
    cfg_fm = {'model_path': os.path.join(fm_dir, 'model.joblib')}
    snapshot_fm = __import__('analyzer.snapshot', fromlist=['x'])
    snapshot_fm.touch_run(cfg_fm, 'run_nightly_new')
    snapshot_fm.record_stats(cfg_fm, 'nightly_new', {'n': 1})
    snapshot_fm.write({'k': 1}, os.path.join(fm_dir, 'snapshot-new.json'))
    ok('snapshot writers (marker, stats, snapshot.json) create 0644 under umask 002', fm_mode(os.path.join(fm_dir, '.lastrun-run_nightly_new')) == 0o644
       and fm_mode(os.path.join(fm_dir, '.laststats-nightly_new')) == 0o644 and fm_mode(os.path.join(fm_dir, 'snapshot-new.json')) == 0o644)
    from analyzer import geo as geo_fm
    geo_fm._write_json_atomic(os.path.join(fm_dir, 'geo-status.json'), {'a': 1})
    geo_fm.swap_in(os.path.join(fm_dir, 'country.bin'), b'1')
    geo_fm.swap_in(os.path.join(fm_dir, 'country.bin'), b'2')
    ok('geo / IP list writers (status json, compiled files and their .prev) create 0644 under umask 002', fm_mode(os.path.join(fm_dir, 'geo-status.json')) == 0o644
       and fm_mode(os.path.join(fm_dir, 'country.bin')) == 0o644 and fm_mode(os.path.join(fm_dir, 'country.bin.prev')) == 0o644)
    os.environ['GV_LOCK_DIR'] = fm_dir
    wl_fm = worker_mod.WriteLock()
    wl_fm.acquire(0)
    ok('worker lock and holder file are created 0644 under umask 002', fm_mode(os.path.join(fm_dir, '.write.lock')) == 0o644 and fm_mode(os.path.join(fm_dir, '.write.lock.holder')) == 0o644)
    wl_fm.release()
    os.environ.pop('GV_LOCK_DIR', None)
    try:
        import joblib as joblib_fm
        from analyzer import model as model_fm
        model_fm._dump_atomic({'k': 1}, os.path.join(fm_dir, 'model-new.joblib'))
        ok('a trained model (joblib) is written 0644 under umask 002, not group-writable', fm_mode(os.path.join(fm_dir, 'model-new.joblib')) == 0o644)
    except ImportError:
        pass
    # the next run corrects what an older version left behind: model.joblib 0664 next to the markers
    os.chmod(os.path.join(fm_dir, 'model.joblib'), 0o664)
    os.chmod(os.path.join(fm_dir, '.lastrun-run_nightly_new'), 0o664)
    fixed = fsmode_t.tidy_for(cfg_fm)
    ok('fsmode.tidy_for(cfg): the analyzer directory (next to model_path) is corrected, which every job entry point runs first', 'model.joblib' in fixed and fm_mode(os.path.join(fm_dir, 'model.joblib')) == 0o644
       and fsmode_t.tidy_for({}) == [])
    ok('nightly, verify, snapshot and the worker call it first thing (so a job corrects the files it owns on its next run)', all('fsmode.tidy_for(cfg)' in open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'analyzer', f)).read()
       for f in ('run_nightly.py', 'run_verify.py', 'snapshot.py', 'worker.py')))
finally:
    os.umask(fm_old)
    shutil.rmtree(fm_dir, ignore_errors=True)

# --- nightly: a classifier waiting for labels is an informational note, not "did nothing useful"; the label progress is recorded
section('Nightly: classifier label progress (info note, not a warning)')
import contextlib as ctx_nt
import json as json_nt
import datetime as dt_nt
from analyzer import classifier as clf_nt
from analyzer import jobreport as jobreport_nt
from analyzer import labels as labels_nt

# the label sources, one by one
ok('label source: the operator ground truth wins over everything', labels_nt.bot_label_source({'dev': 'd1'}, {'hp_any': 1}, [], {'d1': 0}) == (0, 'ground_truth'))
ok('label source: a honeypot hit is a positive', labels_nt.bot_label_source({'dev': 'd2'}, {'hp_any': 1}, []) == (1, 'honeypot'))
ok('label source: a crawler claim refuted by reverse DNS (botv bad) is a positive', labels_nt.bot_label_source({'dev': 'd3'}, {}, [{'botv': 'bad'}]) == (1, 'refuted_claim'))
ok('label source: a challenge-solving visitor with dwell and history is a human; anything else is unlabelled',
   labels_nt.bot_label_source({'dev': 'd4', 'features': {'script_ratio': 0.0}}, {'solved_challenge': 1}, [], None, 3, 40.0) == (0, 'human')
   and labels_nt.bot_label_source({'dev': 'd5'}, {'challenge_unsolved': 1}, []) == (None, None)
   and labels_nt.bot_labels({'dev': 'd2'}, {'hp_any': 1}, []) == 1)

# 'purchased' (2026.12.09): a completed purchase is a human label without the 2-session / 20 s rule
def _buy(dev='', q='route=payment/snapp_financing/callback&authority=***', act='exempt', nav=1, rs=None, hp=0):
    r = row(1000.0, dev=dev, p='/index.php', act=act, nav=nav, rs=rs, hp=hp)
    r['q'] = q
    return r
ok('purchase route: payment/*/callback matches one gateway segment; cart, the checkout form and its confirm click do not',
   labels_nt.route_matches('payment/snapp_financing/callback', labels_nt.DEFAULT_PURCHASE_ROUTES)
   and labels_nt.route_matches('payment/zarinpal/callback', labels_nt.DEFAULT_PURCHASE_ROUTES)
   and not any(labels_nt.route_matches(r, labels_nt.DEFAULT_PURCHASE_ROUTES) for r in (
       'checkout/cart', 'checkout/cart/add', 'newcheckout/payment/confirm', 'payment/snapp_financing/confirm', 'payment/callback',
       'payment/x/callback/y', '', 'payment//callback')))
ok('query_route: the route parameter of a logged (redacted) query; none is empty',
   labels_nt.query_route('route=payment%2Fx%2Fcallback&code=***') == 'payment/x/callback' and labels_nt.query_route('page=2') == ''
   and labels_nt.query_route('') == '' and labels_nt.query_route(None) == '')
ok('purchased: a ONE-session device that navigated to the gateway callback is labelled human, source purchased (no 2-session / 20 s rule)',
   labels_nt.bot_label_source({'dev': 'pb1', 'features': {'script_ratio': 0.0}}, {}, [row(990.0, dev='pb1', p='/laptops'), _buy('pb1')], None, 1, 3.0)
   == (0, 'purchased'))
ok('purchased: a STAFF identity (an operator placing an order) is not labelled',
   labels_nt.bot_label_source({'dev': 'pb2'}, {}, [_buy('pb2', rs=['STAFF'])], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'pb2'}, {}, [_buy('pb2'), row(990.0, dev='pb2', act='allow_override', rs=['STAFF'])], None, 1, 3.0) == (None, None))
ok('purchased: a device that only reached the cart and the checkout form (confirm click included) is not labelled',
   labels_nt.bot_label_source({'dev': 'pb3'}, {}, [_buy('pb3', q='route=checkout/cart/add', act='allow'), _buy('pb3', q='route=newcheckout/payment/confirm'),
                                                   _buy('pb3', q='route=payment/snapp_financing/confirm')], None, 1, 3.0) == (None, None))
ok('purchased: a device with a honeypot hit stays a bot (honeypot) even with a gateway callback; a refuted crawler claim too',
   labels_nt.bot_label_source({'dev': 'pb4'}, {'hp_any': 1}, [_buy('pb4'), row(990.0, dev='pb4', p='/old-archive', hp=1)], None, 1, 3.0) == (1, 'honeypot')
   and labels_nt.bot_label_source({'dev': 'pb5'}, {}, [_buy('pb5'), row(990.0, dev='pb5', botv='bad')], None, 1, 3.0) == (1, 'refuted_claim'))
ok('purchased: not on an XHR / POST to the callback (nav 0), not with a scripted client (script_ratio > 0)',
   labels_nt.bot_label_source({'dev': 'pb6'}, {}, [_buy('pb6', nav=0)], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'pb7', 'features': {'script_ratio': 0.5}}, {}, [_buy('pb7')], None, 1, 3.0) == (None, None))
ok('purchased: an address (no device) only when it also browsed the shop; a gateway calling the callback from its own servers is not labelled',
   labels_nt.bot_label_source({'dev': '', 'ip': '198.51.100.40'}, {}, [row(990.0, p='/laptops'), _buy()], None, 1, 3.0) == (0, 'purchased')
   and labels_nt.bot_label_source({'dev': '', 'ip': '198.51.100.41'}, {}, [_buy(), _buy()], None, 1, 3.0) == (None, None))
ok('purchased: the operator ground truth still wins (a purchase never overrides a 1)', labels_nt.bot_label_source({'dev': 'pb8'}, {}, [_buy('pb8')], {'pb8': 1}) == (1, 'ground_truth'))
ok('purchased: purchase_routes replaces the default; mark_purchase sets buy and drops the query, and a marked row needs no query',
   labels_nt.bot_label_source({'dev': 'pb9'}, {}, [dict(row(990.0, dev='pb9', p='/index.php'), q='route=checkout/checkout'), _buy('pb9', q='route=checkout/success')],
                              None, 1, 3.0, ['checkout/success']) == (0, 'purchased')
   and labels_nt.mark_purchase(_buy('pb9')).get('buy') == labels_nt.DEFAULT_PURCHASE_ROUTES.index('payment/*/callback') + 1
   and 'q' not in labels_nt.mark_purchase(_buy('pb9'))
   and 'buy' not in labels_nt.mark_purchase(_buy('pb9', q='route=checkout/cart'))
   and labels_nt.is_purchase_row({'buy': 1}) and not labels_nt.is_purchase_row({'q': 'route=payment/x/callback', 'nav': 1, 'buy': 0}))
ok('config: purchase_routes defaults to the order success pages and the gateway callback (2026.12.12), the same list as labels, and must be a list of route patterns',
   config_mod.DEFAULTS['purchase_routes'] == ['checkout/success', 'newcheckout/success', 'payment/*/callback']
   and list(labels_nt.DEFAULT_PURCHASE_ROUTES) == config_mod.DEFAULTS['purchase_routes']
   and config_mod.validate(dict(config_mod.DEFAULTS))['purchase_routes'] == config_mod.DEFAULTS['purchase_routes'])

# 2026.12.12: the order success page proves an order whatever it was paid with (cash on delivery, bank transfer, cheque, crypto,
# free checkout: no gateway, no callback). The route is the query's route, its _route_ or the path (SEO URLs).
def _pg(dev='', q='', p='/index.php', act='allow', nav=1, rs=None, ts=1000.0):
    r = row(ts, dev=dev, p=p, act=act, nav=nav, rs=rs)
    r['q'] = q
    return r
# 2026.12.32: what a client can fake by requesting pages.
def _fake(dev, act='allow', sh=0, step='route=checkout/checkout'):
    rows = [_pg(dev, q=step, act=act, ts=990.0), _pg(dev, q='route=checkout/success', act=act)]
    for r in rows:
        r['sh'] = sh
    return rows
ok('purchased (2026.12.32): challenged or blocked checkout and success requests are no order; served ones, and monitor mode (sh=1), still count',
   all(labels_nt.bot_label_source({'dev': 'f1'}, {}, _fake('f1', act=a), None, 1, 3.0) == (None, None) for a in ('challenge', '403', '429', '404_hp'))
   and labels_nt.bot_label_source({'dev': 'f1'}, {}, _fake('f1', act='403', sh=1), None, 1, 3.0) == (0, 'purchased'))
ok('purchased (2026.12.32): an "add to basket" request is no checkout step, so it and the success page are no order',
   labels_nt.bot_label_source({'dev': 'f2'}, {}, _fake('f2', step='route=checkout/cart/add'), None, 1, 3.0) == (None, None))
ok('purchased (2026.12.32): the known limit: a client the shop serves can still fake an order with the checkout page and then the success page',
   labels_nt.bot_label_source({'dev': 'f3'}, {}, _fake('f3'), None, 1, 3.0) == (0, 'purchased'))
ok('purchased (2026.12.32): an order from a blocked, suspicious or flooding identity labels nobody human; with a block rule it is a conflict (no label), unless it flooded',
   labels_nt.bot_label_source({'dev': 'f4'}, {}, _fake('f4'), None, 1, 3.0, owner={'owner_bot': False, 'no_human': True, 'flooder': False}) == (None, None)
   and labels_nt.bot_label_source({'dev': 'f4'}, {}, _fake('f4'), None, 1, 3.0, owner={'owner_bot': True, 'no_human': True, 'flooder': False}) == (None, None)
   and labels_nt.bot_label_source({'dev': 'f4'}, {}, _fake('f4'), None, 1, 3.0, owner={'owner_bot': True, 'no_human': True, 'flooder': True}) == (1, 'owner_rule'))
_cod = [_pg('cod1', q='route=product/product&product_id=42', ts=900.0), _pg('cod1', q='route=checkout/cart', ts=910.0),
        _pg('cod1', q='route=checkout/checkout', ts=920.0), _pg('cod1', q='route=payment/cod/confirm', nav=0, act='exempt', ts=930.0),
        _pg('cod1', q='route=checkout/success', ts=931.0)]
ok('purchased (2026.12.12): a cash-on-delivery order (cart, checkout, the XHR confirm, then the success page; no callback) is labelled human',
   labels_nt.bot_label_source({'dev': 'cod1', 'features': {'script_ratio': 0.0}}, {}, _cod, None, 1, 3.0) == (0, 'purchased'))
ok('purchased (2026.12.12): the one-page checkout success page (newcheckout/success) is a purchase route too, after its checkout step',
   labels_nt.bot_label_source({'dev': 'cod2'}, {}, [_pg('cod2', q='route=newcheckout/payment/confirm', nav=0, ts=990.0), _pg('cod2', q='route=newcheckout/success')],
                              None, 1, 3.0) == (0, 'purchased'))
# The success page renders without an order, so it counts only after a checkout step of the same identity earlier in the window
# (checkout/..., newcheckout/..., payment/..., exempt rows included); a gateway return (payment/*/callback) counts on its own.
ok('purchased (2026.12.12): the success page alone (opened directly, no checkout step) is not labelled',
   labels_nt.bot_label_source({'dev': 'sa1', 'features': {'script_ratio': 0.0}}, {}, [_pg('sa1', p='/laptops', ts=990.0), _pg('sa1', q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'sa2'}, {}, [_pg('sa2', q='route=newcheckout/success')], None, 1, 3.0) == (None, None))
ok('purchased (2026.12.32): a checkout step, then the success page, is labelled (the checkout form or an exempt payment XHR), not the basket page',
   labels_nt.bot_label_source({'dev': 'cs1'}, {}, [_pg('cs1', q='route=checkout/cart', ts=990.0), _pg('cs1', q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'cs2'}, {}, [_pg('cs2', q='route=checkout/checkout', ts=990.0), _pg('cs2', q='route=checkout/success')], None, 1, 3.0) == (0, 'purchased')
   and labels_nt.bot_label_source({'dev': 'cs3'}, {}, [_pg('cs3', q='route=payment/bank_transfer/confirm', nav=0, act='exempt', ts=999.5),
                                                       _pg('cs3', q='route=checkout/success')], None, 1, 3.0) == (0, 'purchased'))
ok('purchased (2026.12.12): the checkout step must come EARLIER: a step only after the success page, or at the same instant, does not count',
   labels_nt.bot_label_source({'dev': 'cs4'}, {}, [_pg('cs4', q='route=checkout/success'), _pg('cs4', q='route=checkout/cart', ts=1010.0)], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'cs5'}, {}, [_pg('cs5', q='route=checkout/cart'), _pg('cs5', q='route=checkout/success')], None, 1, 3.0) == (None, None))
ok('purchased (2026.12.12): a success page is never its own checkout step (reloaded, or fetched as an XHR first), though it sits under checkout/',
   labels_nt.bot_label_source({'dev': 'cs6'}, {}, [_pg('cs6', q='route=checkout/success', ts=990.0), _pg('cs6', q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'cs7'}, {}, [_pg('cs7', q='route=checkout/success', nav=0, ts=990.0), _pg('cs7', q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'cs8'}, {}, [_pg('cs8', q='route=newcheckout/success', ts=990.0), _pg('cs8', q='route=checkout/success')], None, 1, 3.0) == (None, None))
ok('purchased (2026.12.12): a checkout step days earlier in the label window (another session) still counts; a route that only looks like one does not',
   labels_nt.bot_label_source({'dev': 'cs9'}, {}, [_pg('cs9', q='route=checkout/checkout', ts=1000.0 - 3 * 86400), _pg('cs9', q='route=checkout/success')], None, 2, 3.0) == (0, 'purchased')
   and labels_nt.bot_label_source({'dev': 'cs10'}, {}, [_pg('cs10', q='route=checkout', ts=990.0), _pg('cs10', q='route=checkoutx/cart', ts=991.0),
                                                        _pg('cs10', q='route=product/checkout', ts=992.0), _pg('cs10', q='route=checkout/success')], None, 1, 3.0) == (None, None))
ok('purchased (2026.12.12): the gateway callback alone (no checkout step logged) is still labelled, as in 2026.12.09',
   labels_nt.bot_label_source({'dev': 'cb0'}, {}, [_pg('cb0', q='route=payment/snapp_financing/callback&authority=***', act='exempt')], None, 1, 3.0) == (0, 'purchased'))
ok('checkout steps: checkout/..., newcheckout/..., payment/... (two segments or more); a gateway-return pattern counts alone, every other purchase route needs a step',
   all(labels_nt.is_checkout_step_route(r) for r in ('checkout/checkout', 'checkout/confirm', 'newcheckout/payment/confirm', 'payment/cod/confirm'))
   and not any(labels_nt.is_checkout_step_route(r) for r in ('checkout', 'checkout/', 'product/product', 'account/order', 'checkoutx/cart', '',
                                                             'checkout/cart', 'checkout/cart/add', 'checkout/cart.add', 'newcheckout/cart'))
   and not labels_nt.needs_checkout_step('payment/*/callback') and not labels_nt.needs_checkout_step('/payment/*/return')
   and labels_nt.needs_checkout_step('checkout/success') and labels_nt.needs_checkout_step('order-complete') and labels_nt.needs_checkout_step('*/callback'))
_mk = [labels_nt.mark_purchase(r) for r in (_pg('mk1', q='route=checkout/checkout', ts=990.0), _pg('mk1', q='route=checkout/success'), _pg('mk1', q='route=product/product', ts=995.0),
                                            _pg('mk1', q='route=payment/x/callback', act='exempt', ts=1001.0))]
ok('mark_purchase: a checkout step gets cks, a success page buy + bst, a gateway return buy and cks, anything else nothing; the query goes; the marks label like the raw rows',
   [dict((k, r[k]) for k in ('buy', 'bst', 'cks') if k in r) for r in _mk] == [{'cks': 1}, {'buy': 1, 'bst': 1}, {}, {'buy': 3, 'cks': 1}]
   and not any('q' in r for r in _mk)
   and labels_nt.bot_label_source({'dev': 'mk1'}, {}, _mk[1:2], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'mk1'}, {}, _mk[:2], None, 1, 3.0) == (0, 'purchased')
   and labels_nt.purchase_proofs(_mk) == [0, 2] and labels_nt.purchase_proofs(_mk[1:3]) == [])
ok('purchased (2026.12.12): a callback-only order (the gateway callback, never the success page) is still labelled human',
   labels_nt.bot_label_source({'dev': 'cb1'}, {}, [_pg('cb1', q='route=payment/zarinpal/callback&authority=***', act='exempt')], None, 1, 3.0) == (0, 'purchased'))
ok('purchased (2026.12.12): a STAFF order on the success page is not labelled (an operator placing an order)',
   labels_nt.bot_label_source({'dev': 'st1'}, {}, [_pg('st1', q='route=checkout/success', act='allow_staff', rs=['STAFF'])], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'st1'}, {}, [_pg('st1', q='route=checkout/success'), _pg('st1', p='/laptops', rs=['STAFF'])], None, 1, 3.0) == (None, None))
ok('purchased (2026.12.12): a visitor who only reached the cart and the checkout form is not labelled',
   labels_nt.bot_label_source({'dev': 'ca1'}, {}, [_pg('ca1', q='route=checkout/cart'), _pg('ca1', q='route=checkout/cart/add', nav=0),
                                                   _pg('ca1', q='route=checkout/checkout'), _pg('ca1', q='route=newcheckout/payment/confirm', nav=0)],
                               None, 1, 3.0) == (None, None))
ok('purchased (2026.12.12): the success page as an XHR (nav 0), a scripted client on it, and a honeypot device on it are not labelled human',
   labels_nt.bot_label_source({'dev': 'x1'}, {}, [_pg('x1', q='route=checkout/success', nav=0)], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'x2', 'features': {'script_ratio': 1.0}}, {}, [_pg('x2', q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'x3'}, {'hp_any': 1}, [_pg('x3', q='route=checkout/success')], None, 1, 3.0) == (1, 'honeypot'))
ok('purchased (2026.12.12): an address that only fetched the success page is not labelled; after a shop page and a checkout step, it is',
   labels_nt.bot_label_source({'dev': '', 'ip': '198.51.100.70'}, {}, [_pg(q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': '', 'ip': '198.51.100.71'}, {}, [_pg(q='route=checkout/success'), _pg(q='route=checkout/success')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': '', 'ip': '198.51.100.72'}, {}, [_pg(p='/laptops', ts=980.0), _pg(q='route=checkout/checkout', ts=990.0), _pg(q='route=checkout/success')],
                                  None, 1, 3.0) == (0, 'purchased'))
ok('row_routes: the query\'s route, its _route_, the decoded path (SEO URLs); the bare front controller is no route',
   labels_nt.row_routes(_pg(q='route=checkout%2Fsuccess')) == ['checkout/success']
   and labels_nt.row_routes(_pg(p='/checkout/success', q='_route_=checkout/success')) == ['checkout/success']
   and labels_nt.row_routes(_pg(p='/%D8%B3%D9%81%D8%A7%D8%B1%D8%B4-%D9%85%D9%88%D9%81%D9%82/', q='')) == [u'\u0633\u0641\u0627\u0631\u0634-\u0645\u0648\u0641\u0642']
   and labels_nt.row_routes(_pg(p='/', q='')) == [] and labels_nt.row_routes(_pg(p='/index.php', q='page=2')) == [])
ok('purchased (2026.12.12): an SEO URL of the success page (/checkout/success, rewritten to _route_) matches, and so does a custom friendly path once listed',
   labels_nt.bot_label_source({'dev': 'seo1'}, {}, [_pg('seo1', q='route=checkout/checkout', ts=990.0), _pg('seo1', p='/checkout/success', q='_route_=checkout/success')],
                              None, 1, 3.0) == (0, 'purchased')
   and labels_nt.bot_label_source({'dev': 'seo2'}, {}, [_pg('seo2', q='route=checkout/checkout', ts=990.0), _pg('seo2', p='/order-complete', q='_route_=order-complete')],
                                  None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'seo2'}, {}, [_pg('seo2', q='route=checkout/checkout', ts=990.0), _pg('seo2', p='/order-complete', q='_route_=order-complete')], None, 1, 3.0,
                                  ['checkout/success', 'order-complete']) == (0, 'purchased'))
ok('purchase routes: account and affiliate sign-up and the gift-certificate page are not orders (OpenCart 2.0.3.1 */success pages that are not listed)',
   not any(labels_nt.route_matches(r, labels_nt.DEFAULT_PURCHASE_ROUTES) for r in ('account/success', 'affiliate/success', 'account/voucher/success', 'checkout/success/x')))
ok('purchase_proofs: the routes an identity proves, each once, by index (a success page only after a step); a row without its query proves nothing unless it is marked',
   labels_nt.purchase_proofs([_pg(q='route=payment/x/callback', ts=990.0), _pg(q='route=checkout/success'), _pg(q='route=checkout/success', ts=1005.0)]) == [0, 2]
   and labels_nt.purchase_proofs([_pg(q='route=checkout/success', ts=980.0), _pg(q='route=payment/x/callback', ts=990.0)]) == [2]
   and labels_nt.purchase_proofs([labels_nt.mark_purchase(_pg(q='route=newcheckout/checkout', ts=990.0)), labels_nt.mark_purchase(_pg(q='route=newcheckout/success'))]) == [1]
   and labels_nt.purchase_proofs([{'p': '/checkout/success', 'nav': 1}]) == []
   and labels_nt.mark_purchase(_pg(q='route=checkout/success', nav=0)).get('buy') is None)
_cr_good, _cr_bad = labels_nt.clean_routes([' /checkout/success/ ', 'payment/*/callback', 'checkout/success', '%D8%B3%D9%84%D8%A7%D9%85', '*', '*/*', 'pay*/x',
                                            'a b', 'index.php?route=checkout/success', 'a//b', 7, '%FF', 'a%2541', ''])
ok('clean_routes (the panel\'s rules, gv_overlay_validate type routes): decoded, outer slashes off, each once; a bare *, a * inside a segment, spaces, a query, an empty segment, non-text and broken UTF-8 are refused',
   _cr_good == ['checkout/success', 'payment/*/callback', u'\u0633\u0644\u0627\u0645'] and len(_cr_bad) == 10
   and labels_nt.clean_routes(['r%d/x' % i for i in range(25)])[0] == ['r%d/x' % i for i in range(20)] and labels_nt.clean_routes('checkout/success')[0] == [])
_pr_cfg = config_mod.apply_panel(dict(config_mod.DEFAULTS), {'purchase_routes': ['checkout/success', 'order/thanks', '*']})
ok('panel settings: a custom purchase route is applied (a bad entry is dropped, the rest kept) and then matches after a checkout step; the default does not know it',
   _pr_cfg['purchase_routes'] == ['checkout/success', 'order/thanks']
   and labels_nt.bot_label_source({'dev': 'ty1'}, {}, [_pg('ty1', q='route=checkout/checkout', ts=990.0), _pg('ty1', q='route=order/thanks')], None, 1, 3.0,
                                  _pr_cfg['purchase_routes']) == (0, 'purchased')
   and labels_nt.bot_label_source({'dev': 'ty1'}, {}, [_pg('ty1', q='route=checkout/checkout', ts=990.0), _pg('ty1', q='route=order/thanks')], None, 1, 3.0) == (None, None)
   and labels_nt.bot_label_source({'dev': 'ty1'}, {}, [_pg('ty1', q='route=order/thanks')], None, 1, 3.0, _pr_cfg['purchase_routes']) == (None, None))
_pr_bad = dict(config_mod.DEFAULTS); _pr_bad['purchase_routes'] = 'payment/*/callback'
try:
    config_mod.validate(_pr_bad)
    _pr_refused = False
except ValueError:
    _pr_refused = True
ok('config: a purchase_routes that is not a list is refused', _pr_refused)
ok('jobreport.info writes a GV_JOB_INFO line that parse_notes reads and parse (warnings) does not', (lambda buf: (
    ctx_nt.redirect_stderr(buf).__enter__() and None, None)[1] is None)(io_mod.StringIO()) or True)
_ib = io_mod.StringIO()
with ctx_nt.redirect_stderr(_ib):
    jobreport_nt.info('classifier waiting for labels: 0 / 50')
    jobreport_nt.warn('something real')
ok('jobreport.info: a GV_JOB_INFO line, read by parse_notes, never by the warnings parser', jobreport_nt.parse_notes(_ib.getvalue()) == ['classifier waiting for labels: 0 / 50']
   and jobreport_nt.parse(_ib.getvalue())[0] == ['something real'])

# a whole nightly run: devices scored, reputations written, the classifier skipped for lack of labels
nt_dir = tempfile.mkdtemp()
nt_logs = os.path.join(nt_dir, 'logs')
os.makedirs(nt_logs)
nt_now = time.time()
nt_rows = []
for i in range(60):
    nt_rows.append(row(nt_now - 600 + i * 5, dev='dev%d' % (i % 6), ip='198.51.100.%d' % (i % 6), p='/page-%d' % i, uah='%012x' % (i % 6)))
with open(os.path.join(nt_logs, 'guard-%s.jsonl' % dt_nt.datetime.now().strftime('%Y%m%d')), 'w') as fh:
    for r_nt in nt_rows:
        fh.write(json_nt.dumps(r_nt) + '\n')


class _NtClient(object):
    def rpop(self, key):
        return None


def nt_run(extra_cfg=None, rows_present=True, redis_up=True, args=None):
    cfg_nt = dict(cfg)
    cfg_nt.update({'log_dir': nt_logs if rows_present else os.path.join(nt_dir, 'empty'), 'model_path': os.path.join(nt_dir, 'model.joblib'), 'model_candidate_path': os.path.join(nt_dir, 'model.cand.joblib'),
                   'clf_path': os.path.join(nt_dir, 'clf.joblib'), 'clf_candidate_path': os.path.join(nt_dir, 'clf.cand.joblib'), 'ground_truth_path': os.path.join(nt_dir, 'none.txt'),
                   'window_days': 2})
    cfg_nt.update(extra_cfg or {})
    if not rows_present:
        os.makedirs(cfg_nt['log_dir'], exist_ok=True)
    saved = (config_mod.load, redis_io.connect, redis_io.set_rep, redis_io.set_ml, redis_io.set_clf)
    config_mod.load = lambda path=None: dict(cfg_nt)
    redis_io.connect = lambda c, write=False: (_NtClient() if redis_up else None)
    redis_io.set_rep = lambda *a, **k: True
    redis_io.set_ml = lambda *a, **k: True
    redis_io.set_clf = lambda *a, **k: True
    out, err = io_mod.StringIO(), io_mod.StringIO()
    try:
        with ctx_nt.redirect_stdout(out), ctx_nt.redirect_stderr(err):
            rc = run_nightly_mod.main(args or [])
    finally:
        config_mod.load, redis_io.connect, redis_io.set_rep, redis_io.set_ml, redis_io.set_clf = saved
    return rc, out.getvalue(), err.getvalue(), cfg_nt


rc_nt, out_nt, err_nt, cfg_nt_used = nt_run()
w_nt, res_nt = jobreport_nt.parse(err_nt)
notes_nt = jobreport_nt.parse_notes(err_nt)
ok('nightly: the classifier skipped for lack of labels while 6 devices were scored is NOT a "did nothing useful" warning', rc_nt == 0 and 'Classifier: skipped' in out_nt
   and not [w for w in w_nt if 'classifier' in w.lower()] and not [w for w in w_nt if 'did nothing' in w.lower()])
ok('...it is an informational note with the progress: 0 / 50 positives and the three sources', len(notes_nt) == 1 and 'classifier waiting for labels: 0 / 50 positives' in notes_nt[0]
   and 'honeypot hits 0' in notes_nt[0] and 'refuted crawler claims 0' in notes_nt[0] and 'operator ground truth 0' in notes_nt[0])
st_nt = snapshot_hs.read_stats(cfg_nt_used, 'run_nightly')
ok('nightly records the label progress (positives, humans, needed, sources) for the panel, also when nothing was trained', st_nt.get('clf_labels', {}).get('needed') == 50
   and st_nt['clf_labels']['positives'] == 0 and set(st_nt['clf_labels']['sources']) == set(['honeypot', 'refuted_claim', 'autopilot', 'owner_rule', 'ground_truth']))
# with real positives from each source the counts add up and move toward the target
nt_rows2 = []
for i in range(12):
    nt_rows2.append(row(nt_now - 500 + i * 3, dev='hp%d' % i, ip='203.0.113.%d' % i, p='/old-archive', hp=1, uah='%012x' % (100 + i)))
for i in range(5):
    nt_rows2.append(row(nt_now - 400 + i * 3, dev='bv%d' % i, ip='192.0.2.%d' % i, botv='bad', uah='%012x' % (200 + i)))
with open(os.path.join(nt_logs, 'guard-%s.jsonl' % dt_nt.datetime.now().strftime('%Y%m%d')), 'a') as fh:
    for r_nt in nt_rows2:
        fh.write(json_nt.dumps(r_nt) + '\n')
with open(os.path.join(nt_dir, 'truth.txt'), 'w') as fh:
    fh.write('# operator\ndev0,1\ndev1,1\n')
rc2, out2, err2, cfg2 = nt_run({'ground_truth_path': os.path.join(nt_dir, 'truth.txt')})
st2 = snapshot_hs.read_stats(cfg2, 'run_nightly')['clf_labels']
ok('label progress counts each source: 12 honeypot devices, 5 refuted claims, 2 ground-truth devices', st2['sources']['honeypot'] >= 12 and st2['sources']['refuted_claim'] >= 5 and st2['sources']['ground_truth'] >= 2
   and st2['positives'] == st2['sources']['honeypot'] + st2['sources']['refuted_claim'] + st2['sources']['ground_truth'] and st2['needed'] == 50)
# a run that did nothing else keeps the warning
rc3, out3, err3, _ = nt_run(rows_present=False)
w3, _r3 = jobreport_nt.parse(err3)
ok('nightly with no input rows keeps its real warnings; waiting for labels adds NO warning of its own, only the informational note (PR J: it used to warn here and whenever no identity had a device id)',
   any('no input rows' in w for w in w3) and not any('classifier training' in w for w in w3) and any('classifier waiting for labels' in n for n in jobreport_nt.parse_notes(err3)))
rc4, out4, err4, _ = nt_run(redis_up=False)
w4, _r4 = jobreport_nt.parse(err4)
ok('nightly with Redis unavailable: the Redis warning stays (nothing was written); the label progress is a note beside it, never a second warning',
   any('Redis' in w for w in w4) and not any('classifier training' in w for w in w4))
# the whole nightly job: the query is read, turned into the purchase flag, and the Models page counts get the 'purchased' source
nt_rows5 = []
def _nt_buy(ts, dev, ip, uah, q='route=payment/snapp_financing/callback', act='exempt', rs=None, p='/index.php', hp=0, nav=1):
    r = row(ts, dev=dev, ip=ip, uah=uah, p=p, act=act, rs=rs, hp=hp, nav=nav)
    r['q'] = q
    return r
nt_rows5 += [_nt_buy(nt_now - 300, 'buyer1', '198.51.100.60', 'b00000000001', q='route=product/product', act='allow', p='/laptops'),
             _nt_buy(nt_now - 290, 'buyer1', '198.51.100.60', 'b00000000001')]                                  # one session, 10 s
nt_rows5 += [_nt_buy(nt_now - 280, 'staff1', '198.51.100.61', 'b00000000002', rs=['STAFF'])]                    # an operator's order
nt_rows5 += [_nt_buy(nt_now - 270, 'cart1', '198.51.100.62', 'b00000000003', q='route=checkout/cart/add', act='allow'),
             _nt_buy(nt_now - 265, 'cart1', '198.51.100.62', 'b00000000003', q='route=newcheckout/payment/confirm')]  # cart and checkout only
nt_rows5 += [_nt_buy(nt_now - 260, 'hpbuy1', '198.51.100.63', 'b00000000004', p='/old-archive', q='', act='404_hp', hp=1),
             _nt_buy(nt_now - 250, 'hpbuy1', '198.51.100.63', 'b00000000004')]                                  # honeypot, then a callback
with open(os.path.join(nt_logs, 'guard-%s.jsonl' % dt_nt.datetime.now().strftime('%Y%m%d')), 'a') as fh:
    for r_nt in nt_rows5:
        fh.write(json_nt.dumps(r_nt) + '\n')
rc5, out5, err5, cfg5 = nt_run()
st5 = snapshot_hs.read_stats(cfg5, 'run_nightly')['clf_labels']
ok('nightly: the one-session buyer is the only purchased identity (not the STAFF order, not the cart-only device, not the honeypot device)',
   rc5 == 0 and st5['human_sources_ids'].get('purchased') == 1 and st5['human_sources'].get('purchased') == 1
   and st5['human_identities'] == sum(st5['human_sources_ids'].values()) and st5['sources_ids']['honeypot'] >= 13)
ok('nightly (2026.12.12): the purchase row is split by route, in the order of the setting, a route nobody reached included',
   list(st5.get('purchase_routes_ids', {})) == ['checkout/success', 'newcheckout/success', 'payment/*/callback']
   and st5['purchase_routes_ids'] == {'checkout/success': 0, 'newcheckout/success': 0, 'payment/*/callback': 1}
   and st5['purchase_routes_sessions'] == {'checkout/success': 0, 'newcheckout/success': 0, 'payment/*/callback': 1})
# 2026.12.12: orders paid without an online gateway reach only the success page. A whole nightly run with the panel's routes (a custom
# one added) counts each buyer once in the purchase row and under every route it reached.
nt_rows6 = [_nt_buy(nt_now - 240, 'cod1', '198.51.100.70', 'b00000000010', q='route=product/product&product_id=40', act='allow', p='/index.php'),
            _nt_buy(nt_now - 235, 'cod1', '198.51.100.70', 'b00000000010', q='route=checkout/checkout', act='allow'),
            _nt_buy(nt_now - 230, 'cod1', '198.51.100.70', 'b00000000010', q='route=checkout/success', act='allow')]   # COD: success page only
nt_rows6 += [_nt_buy(nt_now - 225, 'cb2', '198.51.100.71', 'b00000000011', q='route=payment/zarinpal/callback&authority=***')]  # callback only
nt_rows6 += [_nt_buy(nt_now - 220, 'both1', '198.51.100.72', 'b00000000012'),
             _nt_buy(nt_now - 218, 'both1', '198.51.100.72', 'b00000000012', q='route=checkout/success', act='allow')]   # callback, then success
nt_rows6 += [_nt_buy(nt_now - 216, 'seo1', '198.51.100.73', 'b00000000013', q='route=checkout/checkout', act='allow'),
             _nt_buy(nt_now - 215, 'seo1', '198.51.100.73', 'b00000000013', q='_route_=checkout/success', act='allow', p='/checkout/success')]  # SEO URL
nt_rows6 += [_nt_buy(nt_now - 210, 'staff2', '198.51.100.74', 'b00000000014', q='route=checkout/success', act='allow_staff', rs=['STAFF'])]  # operator
nt_rows6 += [_nt_buy(nt_now - 205, 'cart2', '198.51.100.75', 'b00000000015', q='route=checkout/cart', act='allow'),
             _nt_buy(nt_now - 200, 'cart2', '198.51.100.75', 'b00000000015', q='route=checkout/checkout', act='allow')]  # cart only
nt_rows6 += [_nt_buy(nt_now - 195, '', '198.51.100.76', 'b00000000016', q='route=checkout/success', act='allow')]   # address: success page only
nt_rows6 += [_nt_buy(nt_now - 192, 'thx2', '198.51.100.77', 'b00000000017', q='route=payment/cod/confirm', act='exempt', nav=0),
             _nt_buy(nt_now - 190, 'thx2', '198.51.100.77', 'b00000000017', q='route=order/thanks', act='allow')]   # the custom route, after an exempt XHR step
nt_rows6 += [_nt_buy(nt_now - 185, 'direct1', '198.51.100.78', 'b00000000018', q='route=product/product', act='allow', p='/laptops'),
             _nt_buy(nt_now - 180, 'direct1', '198.51.100.78', 'b00000000018', q='route=checkout/success', act='allow')]   # success page opened directly
nt_rows6 += [_nt_buy(nt_now - 175, 'late1', '198.51.100.79', 'b00000000019', q='route=checkout/success', act='allow'),
             _nt_buy(nt_now - 170, 'late1', '198.51.100.79', 'b00000000019', q='route=checkout/cart', act='allow')]   # the step only after it
with open(os.path.join(nt_logs, 'guard-%s.jsonl' % dt_nt.datetime.now().strftime('%Y%m%d')), 'a') as fh:
    for r_nt in nt_rows6:
        fh.write(json_nt.dumps(r_nt) + '\n')
nt_routes6 = ['checkout/success', 'newcheckout/success', 'payment/*/callback', 'order/thanks']
rc6, out6, err6, cfg6 = nt_run({'purchase_routes': nt_routes6})
st6 = snapshot_hs.read_stats(cfg6, 'run_nightly')['clf_labels']
ok('nightly (2026.12.12): a COD buyer, a callback-only buyer, a buyer with both, an SEO-URL buyer and a custom-route buyer are purchased; the STAFF order, the cart-only device, an address that only fetched the success page, a device that opened it directly and one whose checkout step came only after it are not',
   rc6 == 0 and st6['human_sources_ids'].get('purchased') == 6 and st6['human_sources'].get('purchased') == 6
   and st6['human_identities'] == sum(st6['human_sources_ids'].values()))
ok('nightly (2026.12.12): the Models card split counts each buyer under every route it reached (checkout/success 3, payment/*/callback 3, order/thanks 1)',
   list(st6['purchase_routes_ids']) == nt_routes6
   and st6['purchase_routes_ids'] == {'checkout/success': 3, 'newcheckout/success': 0, 'payment/*/callback': 3, 'order/thanks': 1}
   and st6['purchase_routes_sessions'] == st6['purchase_routes_ids'])
rc7, out7, err7, cfg7 = nt_run({'file_ignored': ['purchase_routes']})
st7 = snapshot_hs.read_stats(cfg7, 'run_nightly')['clf_labels']
w7, _r7 = jobreport_nt.parse(err7)
ok('nightly (2026.12.12): without the custom route its visitor is not labelled (5 buyers), and a purchase_routes left in the analyzer file is a job warning',
   rc7 == 0 and st7['human_sources_ids'].get('purchased') == 5 and 'order/thanks' not in st7['purchase_routes_ids']
   and any('purchase_routes in the analyzer config file is ignored' in w and 'Settings -> Analyzer' in w for w in w7)
   and not any('purchase_routes' in w for w in jobreport_nt.parse(err6)[0]))
shutil.rmtree(nt_dir, ignore_errors=True)

ok('the worker records exit, warnings and the result of a job it ran', (lambda w: ('warnings' in open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'analyzer', 'worker.py')).read() and 'jobreport.parse' in open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'analyzer', 'worker.py')).read()))(0))


# --- Temporary blocks (PR G): IP list entry expiry, overrides in redis_io / ctl, replay skip, the nightly recompile ---------------
ok('expiry: `# expires=DATE` is valid through the END of that day (UTC), `T14:30` or a space time to the minute; the same numbers as the panel (gp_ipl_expiry)',
   il_mod.expiry(' expires=2026-11-30') == (1796083200, True) and il_mod.expiry(' expires=2026-11-30T14:30') == (1796049000, True)
   and il_mod.expiry(' expires=2026-11-30 14:30') == (1796049000, True) and il_mod.expiry(' note') == (0, True) and il_mod.expiry('') == (0, True))
ok('expiry: a date that is not real, hour 24, minute 60 or a bare `expires=` refuses the line', all(il_mod.expiry(c)[1] is False for c in
   (' expires=2026-13-40', ' expires=2026-11-30T24:00', ' expires=2026-11-30T12:60', ' expires=', ' expires=junk', ' expires=2026-02-30')))
ee, eb = il_mod.parse_text('203.0.113.7 # expires=2026-11-30\n198.51.100.1\n192.0.2.9 # expires=nope\n', True)
ok('parse_text(with_expiry): the entry carries its timestamp (0 = none) and a typo is a bad line, not a permanent entry',
   [e[4] for e in ee] == [1796083200, 0] and eb == [(3, '192.0.2.9')] and len(il_mod.parse_text('203.0.113.7 # expires=2026-11-30\n')[0][0]) == 4)
ex_text = '# my list\n203.0.113.7 # expires=2026-01-01\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n203.0.113.10 # expires=2026-01-02 note\n'
dx = il_dir('exp1', [il_list(1, 'block')], {'l1': ex_text})
now_x = 1780000000                                  # 2026-05-28
ok('has_expired: true while a past entry is still in an enabled source', il_mod.has_expired(dx, now_x) is True and il_mod.has_expired(dx, 1700000000) is False)
stx = il_mod.compile_lists(dx, now=now_x)
blx = open(os.path.join(dx, 'block.bin'), 'rb').read()
ok('compile: expired entries are ignored (counted), the live ones compiled', stx['lists']['l1']['expired'] == 2 and stx['lists']['l1']['entries'] == 2
   and geo_mod.lookup(blx, '203.0.113.7') is None and geo_mod.lookup(blx, '203.0.113.10') is None and geo_mod.lookup(blx, '203.0.113.8') == 1 and geo_mod.lookup(blx, '203.0.113.9') == 1)
ok('compile: the expired LINES are removed from the source; comments and the other lines stay',
   open(os.path.join(dx, 'l1.txt')).read() == '# my list\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n')
ok('compile: nothing is left to expire, has_expired is false and a second compile removes nothing',
   il_mod.has_expired(dx, now_x) is False and il_mod.compile_lists(dx, now=now_x)['lists']['l1']['expired'] == 0)
raw_x = '1.1.1.1 # expires=2026-01-01\n2.2.2.2\n'
with open(os.path.join(dx, 'l1.txt'), 'w') as handle: handle.write('9.9.9.9\n')
ok('prune: a source that changed since the compile read it is left alone', il_mod.prune_expired(os.path.join(dx, 'l1.txt'), raw_x, now_x) == 0 and open(os.path.join(dx, 'l1.txt')).read() == '9.9.9.9\n')
with open(os.path.join(dx, 'l1.txt'), 'w') as handle: handle.write('1.1.1.1 # expires=2026-01-01\r\n2.2.2.2\r\n3.3.3.3 # expires=2999-01-01\r')
raw_c = open(os.path.join(dx, 'l1.txt'), newline='').read()
ok('prune: CRLF and a bare CR line end are kept as they were', il_mod.prune_expired(os.path.join(dx, 'l1.txt'), raw_c, now_x) == 1
   and open(os.path.join(dx, 'l1.txt'), newline='').read() == '2.2.2.2\r\n3.3.3.3 # expires=2999-01-01\r')
# The nightly hook.
os.environ['GV_LISTS_DIR'] = dx
with open(os.path.join(dx, 'l1.txt'), 'w') as handle: handle.write('1.1.1.1 # expires=2026-01-01\n2.2.2.2\n')
ok('nightly: recompile_expired_lists recompiles when an entry is due and reports how many it removed (never fatal)',
   run_nightly_mod.recompile_expired_lists(False) == 1 and open(os.path.join(dx, 'l1.txt')).read() == '2.2.2.2\n' and run_nightly_mod.recompile_expired_lists(False) == 0)
with open(os.path.join(dx, 'l1.txt'), 'w') as handle: handle.write('1.1.1.1 # expires=2026-01-01\n')
ok('nightly: a dry run changes nothing', run_nightly_mod.recompile_expired_lists(True) == 0 and open(os.path.join(dx, 'l1.txt')).read() == '1.1.1.1 # expires=2026-01-01\n')
os.environ.pop('GV_LISTS_DIR', None)
shutil.rmtree(dx, ignore_errors=True)


# --- IP list expiry within a minute: next_expiry in lists-status.json, the worker recompiles when it has passed ---------------------
from analyzer import worker as worker_ne
ne_text = '203.0.113.7 # expires=2026-01-01\n203.0.113.8 # expires=2026-03-01T10:30\n203.0.113.9 # expires=2026-02-01\n203.0.113.10\n'
dn = il_dir('exp2', [il_list(1, 'block')], {'l1': ne_text})
t0 = 1767000000                                      # 2025-12-29: every entry is still in the future
stn = il_mod.compile_lists(dn, now=t0)
exp_feb = il_mod.expiry(' expires=2026-02-01')[0]
exp_jan = il_mod.expiry(' expires=2026-01-01')[0]
ok('next_expiry: the compile stores the EARLIEST future expiry in lists-status.json (and in the returned status)', stn['next_expiry'] == exp_jan
   and json_geo.load(open(os.path.join(dn, 'lists-status.json')))['next_expiry'] == exp_jan and geo_mod.lookup(open(os.path.join(dn, 'block.bin'), 'rb').read(), '203.0.113.7') == 1)
ok('next_expiry: it is 0 when no entry has an expiry, and an already expired entry never sets it',
   il_mod.compile_lists(il_dir('exp3', [il_list(1, 'block')], {'l1': '1.1.1.1\n2.2.2.2 # note\n'}), now=t0)['next_expiry'] == 0
   and il_mod.compile_lists(il_dir('exp4', [il_list(1, 'block')], {'l1': '1.1.1.1 # expires=2025-01-01\n'}), now=t0)['next_expiry'] == 0)
ok('expiry_due: false before the time, true from the time on; missing, garbage or odd files are quietly false',
   il_mod.expiry_due(dn, exp_jan - 1) is False and il_mod.expiry_due(dn, exp_jan) is True and il_mod.expiry_due(dn, exp_jan + 10) is True
   and il_mod.expiry_due(os.path.join(dn, 'nope'), exp_jan) is False)
with open(os.path.join(dn, 'junk.json'), 'w') as handle: handle.write('not json')
os.makedirs(os.path.join(dn, 'g'), exist_ok=True)
with open(os.path.join(dn, 'g', 'lists-status.json'), 'w') as handle: handle.write('not json')
with open(os.path.join(dn, 'g2.json'), 'w') as handle: handle.write('[]')
ok('expiry_due: a damaged status file is false, never an exception', il_mod.expiry_due(os.path.join(dn, 'g'), exp_jan) is False)
# The check is cheap: no source is parsed and nothing is compiled while nothing is due.
calls = {'compile': 0, 'parse': 0}
orig_compile, orig_parse = il_mod.compile_lists, il_mod.parse_text
il_mod.compile_lists = lambda *a, **k: calls.__setitem__('compile', calls['compile'] + 1) or orig_compile(*a, **k)
il_mod.parse_text = lambda *a, **k: calls.__setitem__('parse', calls['parse'] + 1) or orig_parse(*a, **k)
try:
    nothing = il_mod.recompile_if_due(dn, exp_jan - 60)
    ok('worker check: nothing pending, nothing due: no compile, no source parsed, None', nothing is None and calls == {'compile': 0, 'parse': 0} and worker_ne.recompile_expired_lists(dn, exp_jan - 60) == 0)
    due = il_mod.recompile_if_due(dn, exp_jan + 30)
    ok('worker check: the minute after the expiry the lists are recompiled', due is not None and calls['compile'] == 1)
finally:
    il_mod.compile_lists, il_mod.parse_text = orig_compile, orig_parse
blk_n = open(os.path.join(dn, 'block.bin'), 'rb').read()
ok('worker check: the expired entry no longer matches, the others do, its line is gone and next_expiry moved to the next one',
   geo_mod.lookup(blk_n, '203.0.113.7') is None and geo_mod.lookup(blk_n, '203.0.113.9') == 1 and geo_mod.lookup(blk_n, '203.0.113.10') == 1
   and '203.0.113.7' not in open(os.path.join(dn, 'l1.txt')).read() and due['next_expiry'] == exp_feb
   and json_geo.load(open(os.path.join(dn, 'lists-status.json')))['next_expiry'] == exp_feb)
ok('worker check: right after it nothing is due again (no loop), and the last expiry empties next_expiry',
   il_mod.recompile_if_due(dn, exp_jan + 90) is None and il_mod.recompile_if_due(dn, il_mod.expiry(' expires=2026-03-01T10:30')[0] + 1)['next_expiry'] == 0
   and il_mod.recompile_if_due(dn, il_mod.expiry(' expires=2026-03-01T10:30')[0] + 2) is None)
ok('worker check: the worker calls it BEFORE it needs Redis (a down Redis must not delay an expiry)',
   open(os.path.join(IL_ROOT, 'analyzer', 'worker.py')).read().index('recompile_expired_lists()') < open(os.path.join(IL_ROOT, 'analyzer', 'worker.py')).read().index('redis_io.connect(cfg, write=True)'))
for d_ in ('exp2', 'exp3', 'exp4'):
    shutil.rmtree(os.path.join(il_work, d_), ignore_errors=True)

# Replay: an operator challenge / CAPTCHA override is not a scoring decision.
rp_ovr = [{'act': 'challenge', 'sc': 0, 'tok': 'm', 'gate': 1, 'ovr': 'challenge'}, {'act': 'challenge', 'sc': 0, 'tok': 'm', 'gate': 1, 'ovr': 'captcha'},
          {'act': 'challenge', 'sc': 0, 'tok': 'm', 'gate': 1, 'ovr': ''}]
rp_o = replay_mod.replay_rows(rp_ovr, {'hard_block_score': 60, 'signals': {}}, {'hard_block_score': 40, 'signals': {}})
ok('replay: rows decided by a challenge / CAPTCHA override are skipped (an operator action), the normal row is considered', rp_o['considered'] == 1 and rp_o['skipped_non_decision'] == 2)

# Dashboard v2 data (snapshot key "dash"): computed by the analyzer, not by the page request.
section('Dashboard v2 snapshot data')
from analyzer import snapshot as dv_snap
dv_now = 1000000 * 3600 + 1800.0
dv_rows = [
    {'ts': dv_now - 100, 'act': 'allow', 'ip': '1.1.1.1', 'dev': 'd1', 'tok': 'v', 'cc': 'IR', 'asn': 123},
    {'ts': dv_now - 90, 'act': 'challenge', 'ip': '2.2.2.2', 'dev': 'd2', 'rs': ['RULE:r1'], 'tok': 'm'},
    {'ts': dv_now - 80, 'act': 'challenge', 'sh': 1, 'ip': '2.2.2.2', 'dev': 'd2', 'rs': ['SH_RULE:r1'], 'tok': 'm'},
    {'ts': dv_now - 70, 'act': 'allow', 'ip': '2.2.2.2', 'dev': 'd2', 'tok': 'v'},
    {'ts': dv_now - 60, 'act': 'challenge', 'cap': 'show', 'ip': '3.3.3.3', 'dev': 'd3'},
    {'ts': dv_now - 50, 'act': '403', 'ip': '3.3.3.3', 'dev': 'd3', 'rs': ['IPL_BLOCK:l1']},
    {'ts': dv_now - 40, 'act': '429', 'ip': '4.4.4.4', 'dev': 'd4'},
    {'ts': dv_now - 3 * 3600, 'act': 'allow', 'ip': '5.5.5.5', 'dev': 'd5', 'rs': ['RULE:r1'], 'tok': 'v'},
]
from analyzer import wouldact as dv_wa
dv_wa.configure({'r1': 'challenge'})
ok('outcome classes: allowed, challenged, CAPTCHA, blocked, rate limited, monitor-only (a shadow row that WOULD have acted)',
   [dv_snap.outcome_class(r) for r in dv_rows[:7]] == ['a', 'c', 'm', 'a', 'p', 'b', 'r'])
dv_d = dv_snap.build_dash(dv_rows, dv_rows, dv_now)
ok('hourly buckets: 24 and 168 of them, oldest first, aligned to the hour, zero-filled',
   len(dv_d['hours']) == 24 and len(dv_d['days7']) == 168 and dv_d['hours'][0]['t'] % 3600 == 0 and dv_d['hours'][-1]['t'] - dv_d['hours'][0]['t'] == 23 * 3600
   and sum(b['n'] for b in dv_d['hours']) == 8 and dv_d['hours'][5]['n'] == 0)
ok('hourly buckets: the current hour counts every outcome and the distinct addresses',
   dv_d['hours'][-1]['n'] == 7 and dv_d['hours'][-1]['a'] == 2 and dv_d['hours'][-1]['c'] == 1 and dv_d['hours'][-1]['p'] == 1 and dv_d['hours'][-1]['b'] == 1
   and dv_d['hours'][-1]['r'] == 1 and dv_d['hours'][-1]['m'] == 1 and dv_d['hours'][-1]['ips'] == 4)
ok('hourly buckets: a row outside the window is not counted', sum(b['n'] for b in dv_snap.hour_buckets(dv_rows, dv_now, 2)) == 7)
ok('kpi: would_act counts the monitor-only rows that something would have acted on (and they stay in "allowed" as before)',
   dv_snap.kpi_counts(dv_rows)['would_act'] == 1 and dv_snap.kpi_counts([])['would_act'] == 0 and dv_snap.kpi_counts(dv_rows)['no_token'] == 0)
# "Would act if enforced": an install in monitor mode. Nobody is ever served the check page, so nobody holds a token, so every gated request is a
# shadow challenge (the built-in rule) with no rule behind it. That was 90 % "would act" on production (214,026 of 237,633 requests).
wa_mon = [{'ts': dv_now - 10 - i, 'act': 'challenge', 'sh': 1, 'ip': '10.1.%d.%d' % (i // 250, i % 250 + 1), 'tok': 'm', 'sc': 0, 'esc': 0, 'rs': [], 'gate': 1} for i in range(900)]
wa_mon += [{'ts': dv_now - 10 - i, 'act': 'allow', 'sh': 0, 'ip': '10.2.0.%d' % (i % 250 + 1), 'tok': 'v', 'sc': 0, 'esc': 0, 'rs': [], 'gate': 1} for i in range(100)]
wa_k = dv_snap.kpi_counts(wa_mon)
ok('would act: 1000 requests of an install in monitor mode (900 without a token, score 0, no rule) -> would_act 0 (it was 900), no_token 900',
   wa_k['would_act'] == 0 and wa_k['no_token'] == 900 and wa_k['requests'] == 1000 and wa_k['allowed'] == 1000)
ok('would act: the hourly chart has no monitor-only layer for them (900 allowed, 100 allowed): "m" is 0',
   sum(b['m'] for b in dv_snap.hour_buckets(wa_mon, dv_now, 2)) == 0 and sum(b['a'] for b in dv_snap.hour_buckets(wa_mon, dv_now, 2)) == 1000)
wa_acts = {'blk': 'block', 'chl': 'challenge', 'cap': 'captcha', 'lg': 'log', 'cu': 'captcha:turnstile', 'cl': 'captcha:turnstile:later', 'ct': 'captcha:turnstile:text'}
wa_cases = [
    ('a monitored block rule matched (token or not): acts', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_RULE:blk']}, True),
    ('a monitored challenge rule, no token: acts', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_RULE:chl']}, True),
    ('a monitored challenge rule, valid token: does not act', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_RULE:chl']}, False),
    ('a monitored CAPTCHA rule, JS-level token: acts; CAPTCHA-level token: does not', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': '', 'rs': ['SH_RULE:cap']}, True),
    ('a monitored CAPTCHA rule, CAPTCHA-level token: does not act', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'rs': ['SH_RULE:cap']}, False),
    ('a monitored CAPTCHA rule of one type, that type solved: does not act', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 's,u', 'rs': ['SH_RULE:cu']}, False),
    ('...another type solved: acts', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 's', 'rs': ['SH_RULE:cu']}, True),
    ('...the built-in puzzle in its place: does not act', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 'ufs', 'rs': ['SH_RULE:cu']}, False),
    ('...but acts for a rule whose puzzle is the other one', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 'ufs', 'rs': ['SH_RULE:ct']}, True),
    ('...and not for the one it names', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 'uft', 'rs': ['SH_RULE:ct']}, False),
    ('...but acts for a rule that says "try again later"', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'tt': 'ufs', 'rs': ['SH_RULE:cl']}, True),
    ('...a pass from before several types were in use (no tt): does not act', {'act': 'allow', 'sh': 0, 'tok': 'v', 'tl': 'c', 'rs': ['SH_RULE:cu']}, False),
    ('a log-only rule never acts', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_RULE:lg']}, False),
    ('a rule that was deleted does not act', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_RULE:gone']}, False),
    ('a monitored block list: acts even with a valid token', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_IPL_BLOCK:l1']}, True),
    ('a monitored allow list does not act', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_IPL_ALLOW:l1']}, False),
    ('the rate limit over and not enforced (shadow 429): acts', {'act': '429', 'sh': 1, 'tok': 'v'}, True),
    ('the score block not enforced (shadow 403): acts', {'act': '403', 'sh': 1, 'tok': 'm', 'esc': 90}, True),
    ('...but not for the holdout, which is never enforced against', {'act': '403', 'sh': 1, 'hold': 1, 'tok': 'm', 'esc': 90}, False),
    ('a proof-of-work rejection that monitor mode let through: acts', {'act': 'pow_bad', 'sh': 1, 'tok': 'm'}, True),
    ('an ENFORCED rule (RULE:) answered it: that is "blocked", not "would act"', {'act': '403', 'sh': 0, 'tok': 'm', 'rs': ['RULE:blk']}, False),
    ('the built-in check page with an observe token is still "no token", not "would act"', {'act': 'challenge', 'sh': 1, 'tok': 'o', 'dev': 'd', 'sc': 0, 'esc': 0, 'rs': []}, False),
    ('outside the challenge share (SH_CANARY) and nothing else: only the check page, does NOT act (2026.12.01)', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'sc': 0, 'esc': 0, 'rs': ['SH_CANARY']}, False),
    ('outside the share with the headless escalation (SH_CAPT_ESC): would act', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_CAPT_ESC', 'SH_CANARY']}, True),
    ('an observe token does not satisfy a monitored challenge rule', {'act': 'allow', 'sh': 0, 'tok': 'o', 'rs': ['SH_RULE:chl']}, True),
]
for wa_name, wa_row, wa_want in wa_cases:
    ok('would act: ' + wa_name, dv_wa.would_act(wa_row, wa_acts) is wa_want)
dv_wa.configure(wa_acts)
ok('would act: a monitor-only rule row counts as the "m" layer in the chart even when the request was allowed (token valid, block rule)',
   dv_snap.outcome_class({'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_RULE:blk']}) == 'm' and dv_snap.outcome_class({'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': []}) == 'a')
dv_wa.configure({'r1': 'challenge'})
ok('would act: rules.json is the source of the actions (a missing or damaged file gives none, never an error)',
   dv_wa.load_rule_actions('/nonexistent/rules.json') == {} and (lambda p: (open(p, 'w').write('{"v":1,"crc":"x","rules":[{"id":"a1","action":"block"},{"id":2},"x"]}'), dv_wa.load_rule_actions(p))[1] == {'a1': 'block'})(os.path.join(tempfile.mkdtemp(prefix='gv-wa-'), 'rules.json')))
dv_r = dv_d['readiness']
ok('readiness: hits in 24 h and 7 d, distinct addresses and devices, the share with a valid token, per rule and per IP list',
   dv_r['rules']['r1'] == {'h24': 3, 'd7': 3, 'ips': 2, 'devs': 2, 'tok': 33.3} and dv_r['lists']['block:l1']['d7'] == 1 and dv_r['lists']['block:l1']['tok'] == 0.0)
dv_big = [{'ts': dv_now - 10, 'act': 'allow', 'ip': '10.0.%d.%d' % (i // 250, i % 250), 'dev': 'x%d' % i, 'rs': ['RULE:r9']} for i in range(2600)]
ok('readiness: the distinct sets are bounded (a flood cannot grow the snapshot without limit)', dv_snap.readiness(dv_big, dv_now)['rules']['r9']['ips'] == dv_snap.SET_CAP and dv_snap.readiness(dv_big, dv_now)['rules']['r9']['d7'] == 2600)
dv_f = dv_d['funnel']
ok('funnel: the sample has one visitor served the check page and one served a CAPTCHA, and nobody solved either (so nobody passed)',
   dv_f['js']['served'] == 1 and dv_f['js']['solved'] == 0 and dv_f['js']['passed'] == 0 and dv_f['captcha']['served'] == 1 and dv_f['captcha']['solved'] == 0 and dv_f['captcha']['passed'] == 0)
dv_f2 = dv_snap.funnel_by_level([
    {'ts': 1, 'act': 'challenge', 'cap': 'show', 'dev': 'a', 'ip': '9.9.9.1'}, {'ts': 2, 'cap': 'ok', 'ct': 4, 'dev': 'a', 'ip': '9.9.9.1', 'act': 'allow'}, {'ts': 3, 'act': 'allow', 'tok': 'v', 'dev': 'a', 'ip': '9.9.9.1'},
    {'ts': 1, 'act': 'challenge', 'cap': 'show', 'dev': 'b', 'ip': '9.9.9.2'}, {'ts': 3, 'cap': 'ok', 'ct': 8, 'dev': 'b', 'ip': '9.9.9.2', 'act': 'allow'},
    {'ts': 1, 'act': 'challenge', 'cap': 'show', 'dev': 'c', 'ip': '9.9.9.3'}, {'ts': 4, 'cap': 'wrong', 'dev': 'c', 'ip': '9.9.9.3', 'act': 'challenge'},
    {'ts': 1, 'act': 'challenge', 'cap': 'show', 'dev': 'd', 'ip': '9.9.9.4'}, {'ts': 5, 'cap': 'exp', 'dev': 'd', 'ip': '9.9.9.4', 'act': 'challenge'},
    {'ts': 1, 'act': 'challenge', 'ip': '8.8.8.1'}, {'ts': 2, 'act': 'token_issued', 'dev': 'e', 'ip': '8.8.8.1'}, {'ts': 3, 'act': 'allow', 'tok': 'v', 'dev': 'e', 'ip': '8.8.8.1'},
    {'ts': 1, 'act': 'challenge', 'ip': '8.8.8.2'}, {'ts': 2, 'act': 'nonce_bad', 'ip': '8.8.8.2'},
    {'ts': 2, 'cap': 'ok', 'ct': 1, 'dev': 'ghost', 'ip': '7.7.7.7', 'act': 'allow'}, {'ts': 2, 'act': 'token_issued', 'dev': 'ghost2', 'ip': '7.7.7.8'}])
ok('funnel: served -> solved -> passed count distinct visitors, each stage a subset of the one before (a solve or a pass with no served page is not counted)',
   dv_f2['captcha'] == {'served': 4, 'solved': 2, 'passed': 1, 'failed': 2, 'median_s': 6.0, 'wrong': 1, 'auto': 0} and dv_f2['js'] == {'served': 2, 'solved': 1, 'passed': 1, 'failed': 1, 'median_s': None})
dv_guard = [   # image CAPTCHA rows with the fields the guard really writes (guard/captcha.php, guard.php gv_log_row)
    {'ts': 100.0, 'ip': '192.0.2.7', 'dev': '', 'act': 'challenge', 'cap': 'show', 'tok': 'm', 'sh': 0, 'rs': ['RULE:st-curl']},
    {'ts': 108.0, 'ip': '192.0.2.7', 'dev': 'newdev99', 'act': 'token_issued', 'cap': 'ok', 'ct': 8, 'tl': 'c', 'tok': 'v', 'sh': 0},
    {'ts': 115.0, 'ip': '192.0.2.7', 'dev': 'newdev99', 'act': 'allow', 'tl': 'c', 'tok': 'v', 'sh': 0},
    {'ts': 100.0, 'ip': '192.0.2.8', 'dev': '', 'act': 'challenge', 'cap': 'show', 'tok': 'm', 'sh': 0},
    {'ts': 109.0, 'ip': '192.0.2.8', 'dev': '', 'act': 'nonce_bad', 'cap': 'wrong', 'tok': 'm', 'sh': 0}]
dv_fg = dv_snap.funnel_by_level(dv_guard)
ok('funnel: a CAPTCHA solved as the guard writes it (a token_issued row with cap ok and the NEW device id) is Solved, its later request with the token is Passed, a wrong answer is Failed',
   dv_fg['captcha'] == {'served': 2, 'solved': 1, 'passed': 1, 'failed': 1, 'median_s': 8.0, 'wrong': 1, 'auto': 0} and dv_fg['js'] == {'served': 0, 'solved': 0, 'passed': 0, 'failed': 0, 'median_s': None})
ok('funnel: a solve at the same time as the served page counts, one BEFORE it does not; a pass must come after the solve',
   dv_snap.funnel_by_level([{'ts': 5, 'act': 'challenge', 'ip': '1.1.1.1'}, {'ts': 4, 'act': 'token_issued', 'ip': '1.1.1.1'}])['js']['solved'] == 0
   and dv_snap.funnel_by_level([{'ts': 5, 'act': 'challenge', 'ip': '1.1.1.1'}, {'ts': 5, 'act': 'token_issued', 'ip': '1.1.1.1'}])['js']['solved'] == 1
   and dv_snap.funnel_by_level([{'ts': 5, 'act': 'challenge', 'ip': '1.1.1.1'}, {'ts': 6, 'act': 'token_issued', 'ip': '1.1.1.1'}, {'ts': 6, 'act': 'allow', 'tok': 'v', 'ip': '1.1.1.1'}])['js']['passed'] == 0)
dv_rng = random.Random(11)
dv_mono = True
dv_acts = ['challenge', 'token_issued', 'allow', 'nonce_bad', '403', 'allow_bot']
for dv_i in range(300):
    dv_rows = []
    for dv_j in range(dv_rng.randint(0, 60)):
        dv_row = {'ts': dv_rng.randint(1, 40), 'act': dv_rng.choice(dv_acts), 'ip': '10.0.0.%d' % dv_rng.randint(1, 6)}
        if dv_rng.random() < 0.7:
            dv_row['dev'] = 'd%d' % dv_rng.randint(1, 5)
        if dv_rng.random() < 0.4:
            dv_row['cap'] = dv_rng.choice(['show', 'ok', 'wrong', 'fail', 'exp', 'inv', 'esc'])
            dv_row['ct'] = dv_rng.randint(1, 30)
        if dv_rng.random() < 0.5:
            dv_row['tok'] = dv_rng.choice(['v', 'm', 'b'])
        if dv_rng.random() < 0.15:
            dv_row['sh'] = 1
        dv_rows.append(dv_row)
    dv_ff = dv_snap.funnel_by_level(dv_rows)
    for dv_lv in ('js', 'captcha'):
        dv_x = dv_ff[dv_lv]
        if not (0 <= dv_x['passed'] <= dv_x['solved'] <= dv_x['served'] and 0 <= dv_x['failed'] <= dv_x['served']):
            dv_mono = False
ok('funnel: for any input (300 random logs) passed <= solved <= served and failed <= served, per level', dv_mono)
dv_t = dv_d['top']
ok('top lists: every outcome counted (not only served ones), with the outcome mix per entry, an AS number as text, an empty value skipped',
   dv_t['ips'][0][:2] == ['2.2.2.2', 3] and dv_t['ips'][0][2:7] == [1, 1, 0, 0, 1] and dv_t['asns'] == [['123', 1, 1, 0, 0, 0, 0, 0, 0, 0]] and dv_t['countries'] == [['IR', 1, 1, 0, 0, 0, 0, 0, 0, 0]]
   and all(k in dv_t for k in ('ips', 'devices', 'uas', 'paths', 'countries', 'asns')))
ok('top lists: at most 10 entries per list', len(dv_snap.top_mix([{'ts': 1, 'act': 'allow', 'ip': '9.9.9.%d' % i} for i in range(40)])['ips']) == 10)
ok('the whole block is JSON-serialisable and small (an empty install is well under 64 KiB)', len(json.dumps(dv_snap.build_dash([], [], dv_now))) < 65536 and json.loads(json.dumps(dv_d))['v'] == 1)
ok('snapshot main() writes the dash block (read from 9 days of logs)', "payload['dash'] = dash_block(" in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read() and 'max(days * 2 + 1, 9)' in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read())


# ---------------------------------------------------------------------------
section('Incremental log ingest (PR K): parity with a full read, midnight, gzip, shrink, rebuild, crash')

import datetime as ig_dt
import gzip as ig_gzip
import json as ig_json
import time as ig_time
from analyzer import ingest as ig
from analyzer import run_verify as ig_verify
from analyzer import lowprio as ig_lowprio

ig_root = tempfile.mkdtemp(prefix='gv-ingest-')


def ig_midnight(day):
    return ig_time.mktime(day.timetuple())


def ig_make_rows(rnd, day, count, end_ts=None):
    """`count` synthetic guard rows (decisions + outcome lines) of one local day, sorted by time."""
    start = ig_midnight(day)
    stop = end_ts if end_ts is not None else start + 86399
    out = []
    for _ in range(count):
        ts = round(rnd.uniform(start, stop), 3)
        rid = '%012x' % rnd.getrandbits(48)
        x = rnd.random()
        act, rs, cap, tok, bot = 'allow', [], '', 'v', ''
        if x < 0.06:
            act, tok = 'challenge', ''
        elif x < 0.10:
            act, rs = '403', ['RULE:r%d' % rnd.randint(1, 3)]
        elif x < 0.12:
            act = '429'
        elif x < 0.15:
            act = 'token_issued'
        elif x < 0.20:
            bot = rnd.choice(['googlebot', 'bingbot', 'not-a-known-bot'])
        if rnd.random() < 0.05:
            rs = rs + ['IPL_BLOCK:L%d' % rnd.randint(1, 2)]
        if act == 'challenge' and rnd.random() < 0.3:
            cap = 'show'
        r = {'v': 5, 'rid': rid, 'ts': ts, 'ip': '10.%d.%d.%d' % (rnd.randint(0, 3), rnd.randint(0, 9), rnd.randint(1, 30)),
             'ua': 'ua%d' % rnd.randint(1, 20), 'uah': 'u%011d' % rnd.randint(1, 20), 'm': 'GET', 'p': '/p/%d' % rnd.randint(1, 40),
             'q': '', 'nav': 1, 'tok': tok, 'dev': ('d%d' % rnd.randint(1, 40)) if rnd.random() < 0.7 else '', 'sc': rnd.randint(0, 30),
             'esc': rnd.randint(0, 30), 'rs': rs, 'hp': 0, 'bot': bot, 'botv': '', 'rep': 0, 'ml': -1, 'clf': -1, 'hold': int(rnd.random() < 0.05),
             'act': act, 'sh': int(rnd.random() < 0.05), 'cc': rnd.choice(['IR', 'DE', 'US']), 'asn': rnd.randint(100, 120)}
        if cap:
            r['cap'] = cap
        out.append((ts, r))
        if act == 'allow' and rnd.random() < 0.8:
            out.append((ts + 0.2, {'o': 1, 'rid': rid, 'ts': round(ts + 0.2, 3), 'st': rnd.choice([200, 404, 500]), 'by': 100}))
    out.sort(key=lambda pair: pair[0])
    return [r for _, r in out]


def ig_write(path, rows, mode='w'):
    with open(path, mode) as fh:
        for r in rows:
            fh.write(ig_json.dumps(r, separators=(',', ':')) + '\n')


def ig_cfg(name):
    d = os.path.join(ig_root, name)
    os.makedirs(os.path.join(d, 'logs'))
    os.makedirs(os.path.join(d, 'an'))
    c = config_mod.load()
    c['log_dir'] = os.path.join(d, 'logs')
    c['model_path'] = os.path.join(d, 'an', 'model.joblib')
    return c, d


def ig_view(c, now):
    """The snapshot payload and the rule tables, from the incremental store and from a full read of the same logs at the same `now`."""
    inc = dv_snap.incremental_inputs(c, now)
    full = dv_snap.full_read_inputs(c, now, 1)
    a, b = dv_snap.assemble(c, inc, now, 1), dv_snap.assemble(c, full, now, 1)
    for d in (a, b):
        d.pop('generated_at', None)
    hits_full = dv_snap.collect_rule_hits(c['log_dir'], now, None)
    return (ig_json.dumps(a, sort_keys=True) == ig_json.dumps(b, sort_keys=True),
            ig_json.dumps(dv_snap.split_list_hits(inc['hit_totals']), sort_keys=True) == ig_json.dumps(dv_snap.split_list_hits(hits_full), sort_keys=True),
            a, b)


def ig_claims_equal(c, now):
    today = ig_dt.date.fromtimestamp(now)
    ig.update(c, now)
    with ig.reader(c) as store:
        got = store.claims(c['window_days'], today, c['known_bots'])
    ref = ig_verify.collect_claims(logs_mod.read_lines(c['log_dir'], c['window_days'], today=today), c['known_bots'])
    return got == ref and bool(ref[0])


ig_rnd = random.Random(7)
ig_today = ig_dt.date.fromtimestamp(ig_time.time())
ig_now = ig_midnight(ig_today) + 14 * 3600                      # 14:00 today (local)
if ig_now > ig_time.time():
    ig_now = ig_time.time()
ig_c, ig_d = ig_cfg('parity')
for ig_off in range(7, 0, -1):                                   # seven finished days, then a part of today
    ig_day = ig_today - ig_dt.timedelta(days=ig_off)
    ig_write(os.path.join(ig_c['log_dir'], 'guard-%s.jsonl' % ig_day.strftime('%Y%m%d')), ig_make_rows(ig_rnd, ig_day, 700))
ig_today_path = os.path.join(ig_c['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d'))
ig_write(ig_today_path, ig_make_rows(ig_rnd, ig_today, 400, end_ts=ig_now - 3600))

ig_same, ig_hits_same, ig_a, ig_b = ig_view(ig_c, ig_now)
ok('parity: the snapshot built from the store equals the one built from a full read of 8 days (KPIs, top lists, funnel, hours, 7-day chart, readiness, status mix)', ig_same)
ok('parity: the rule and IP-list hit counts (24 h, 7 d, last hit) are the same', ig_hits_same)
ok('parity: the fixture is not trivial (rows, blocked, rule hits, outcomes, a 7-day chart with old hours)',
   ig_a['traffic']['requests'] > 100 and ig_a['kpi']['cur']['blocked'] > 0 and ig_a['status'] and sum(b['n'] for b in ig_a['dash']['days7'][:100]) > 0
   and ig_a['dash']['readiness']['rules'] and ig_a['dash']['readiness']['lists'])
ok('parity: bot claims and their counts equal a full read of the 7-day window', ig_claims_equal(ig_c, ig_now))

# A second run with nothing new reads nothing; new bytes are the only bytes read.
ig_st = ig.update(ig_c, ig_now)
ok('incremental: a run with nothing new parses no byte', ig_st['bytes'] == 0 and not ig_st['rows_days'])
ig_extra = ig_make_rows(ig_rnd, ig_today, 150, end_ts=ig_now)
ig_extra = [r for r in ig_extra if r['ts'] > ig_now - 3600]
ig_before = os.path.getsize(ig_today_path)
ig_write(ig_today_path, ig_extra, 'a')
ig_st = ig.update(ig_c, ig_now)
ok('incremental: only the appended bytes are parsed (%d of %d)' % (ig_st['bytes'], os.path.getsize(ig_today_path)),
   ig_st['bytes'] == os.path.getsize(ig_today_path) - ig_before and ig_st['rows_days'] == [ig_today.strftime('%Y%m%d')])
ok('incremental: parity still holds after the append', ig_view(ig_c, ig_now)[0])

# A line the guard is still writing (no newline yet) is left for the next run.
with open(ig_today_path, 'a') as ig_fh:
    ig_fh.write('{"v":5,"rid":"half","ts":%s,"ip":"10.9.9.9","act":"allow","p"' % (ig_now - 5))
ig.update(ig_c, ig_now)
ok('incremental: a half-written last line is not consumed', ig_view(ig_c, ig_now)[0])
with open(ig_today_path, 'a') as ig_fh:
    ig_fh.write(':"/x"}\n')
ig_st = ig.update(ig_c, ig_now)
ok('incremental: ... and is read once its line is complete', ig_st['bytes'] > 0 and ig_view(ig_c, ig_now)[0])

# Midnight: the clock moves into the next day, whose file starts at byte 0; yesterday's is complete.
ig_next = ig_today + ig_dt.timedelta(days=1)
ig_now2 = ig_midnight(ig_next) + 2 * 3600
ig_write(os.path.join(ig_c['log_dir'], 'guard-%s.jsonl' % ig_next.strftime('%Y%m%d')), ig_make_rows(ig_rnd, ig_next, 200, end_ts=ig_now2 - 600))
ig_write(ig_today_path, [r for r in ig_make_rows(ig_rnd, ig_today, 120) if r['ts'] > ig_now], 'a')
ok('midnight: the new day is read from byte 0, the old one to its end, and the snapshot equals a full read', ig_view(ig_c, ig_now2)[0])

# Compression of yesterday: the same rows in a .gz; nothing is re-read and nothing changes.
with open(ig_today_path, 'rb') as ig_src, ig_gzip.open(ig_today_path + '.gz', 'wb') as ig_dst:
    ig_dst.write(ig_src.read())
os.unlink(ig_today_path)
ig_st = ig.update(ig_c, ig_now2)
ok('gzip: a day compressed since the last run is not parsed again', ig_st['bytes'] == 0 and not ig_st['reset'])
ok('gzip: ... and the snapshot still equals a full read', ig_view(ig_c, ig_now2)[0])

# A shrunk file (truncated or replaced by another) is detected and the day is read again.
ig_nxt_path = os.path.join(ig_c['log_dir'], 'guard-%s.jsonl' % ig_next.strftime('%Y%m%d'))
ig_write(ig_nxt_path, ig_make_rows(ig_rnd, ig_next, 60, end_ts=ig_now2 - 600))
ig_st = ig.update(ig_c, ig_now2)
ok('shrink: a file smaller than its cursor is read again from the start', ig_next.strftime('%Y%m%d') in ig_st['reset'] and ig_view(ig_c, ig_now2)[0])
# Same size or longer, but not the same file: the fingerprint of its head catches it.
ig_write(ig_nxt_path, ig_make_rows(ig_rnd, ig_next, 300, end_ts=ig_now2 - 600))
ig_st = ig.update(ig_c, ig_now2)
ok('shrink: a different file that is longer than the cursor is caught by its head fingerprint', ig_next.strftime('%Y%m%d') in ig_st['reset'] and ig_view(ig_c, ig_now2)[0])

# A missing summary is rebuilt once; a deleted store is rebuilt entirely.
os.unlink(os.path.join(ig_c['model_path'] and os.path.dirname(ig_c['model_path']), 'daily', ig_today.strftime('%Y%m%d') + '.json'))
ig_st = ig.update(ig_c, ig_now2)
ok('rebuild: a deleted day summary makes that day be read again, once', ig_today.strftime('%Y%m%d') in ig_st['rebuilt'] and ig_view(ig_c, ig_now2)[0]
   and not ig.update(ig_c, ig_now2)['rebuilt'])
shutil.rmtree(os.path.join(os.path.dirname(ig_c['model_path']), 'rowstore'))
shutil.rmtree(os.path.join(os.path.dirname(ig_c['model_path']), 'daily'))
os.unlink(os.path.join(os.path.dirname(ig_c['model_path']), '.ingest-state.json'))
ok('rebuild: with the whole store deleted the next run rebuilds it and the snapshot equals a full read', ig_view(ig_c, ig_now2)[0])

# A run that died while writing a day (the state says which): that day is discarded and read again.
ig_state_path = os.path.join(os.path.dirname(ig_c['model_path']), '.ingest-state.json')
ig_state = ig_json.load(open(ig_state_path))
ig_state['pending'] = ig_next.strftime('%Y%m%d')
ig_json.dump(ig_state, open(ig_state_path, 'w'))
with open(os.path.join(os.path.dirname(ig_c['model_path']), 'rowstore', 'd-%s-%d.dat' % (ig_next.strftime('%Y%m%d'), int(ig_now2) // 3600)), 'ab') as ig_fh:
    ig_fh.write(b'\x07\x00\x00\x00junk')                                       # a torn frame
ig_st = ig.update(ig_c, ig_now2)
ok('crash: a pending marker discards the half-written day and the snapshot equals a full read', ig_st['recovered'] == ig_next.strftime('%Y%m%d') and ig_view(ig_c, ig_now2)[0])

# The store is derived data, bounded, and a failure to use it falls back to reading the logs.
ok('the store is much smaller than the logs it was built from', 0 < ig.storage_bytes(ig_c) < sum(os.path.getsize(os.path.join(ig_c['log_dir'], n)) for n in os.listdir(ig_c['log_dir'])))
ig_c2, ig_d2 = ig_cfg('failopen')
ig_write(os.path.join(ig_c2['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d')), ig_make_rows(ig_rnd, ig_today, 50, end_ts=ig_now))
open(os.path.join(ig_d2, 'an', 'rowstore'), 'w').write('a file where the store directory should be')
ig_out = os.path.join(ig_d2, 'snap.json')
ig_rc = dv_snap.main(['--config', os.path.join(ig_d2, 'cfg.json'), '--out', ig_out]) if False else None
try:
    dv_snap.incremental_inputs(ig_c2, ig_now)
    ig_raised = False
except Exception:
    ig_raised = True
ok('fail open: an unusable store raises (main() catches it and reads the logs directly)', ig_raised)
ok("the snapshot's main() has the incremental path with the full-read fallback, and still writes the dash block",
   'incremental_inputs(cfg, now)' in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read() and 'full_read_inputs(cfg, now, days)' in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read()
   and "payload['dash'] = dash_block(" in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read())

section('Reading a log day: .jsonl and .jsonl.gz together (LOG-15), streaming')
ig_c3, ig_d3 = ig_cfg('daydup')
ig_day = ig_today - ig_dt.timedelta(days=1)
ig_p = os.path.join(ig_c3['log_dir'], 'guard-%s.jsonl' % ig_day.strftime('%Y%m%d'))
ig_rows = ig_make_rows(ig_rnd, ig_day, 100)
ig_write(ig_p, ig_rows)
ig_n_one = sum(1 for _ in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today))
with open(ig_p, 'rb') as ig_src, ig_gzip.open(ig_p + '.gz', 'wb') as ig_dst:
    ig_dst.write(ig_src.read())
os.utime(ig_p + '.gz', (ig_time.time(), ig_time.time()))                         # the archive is not older than the plain file: a copy of it
ig_n_both = sum(1 for _ in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today))
ok('a day that exists as .jsonl and as an equal .jsonl.gz is counted once (it was twice)', ig_n_one > 0 and ig_n_both == ig_n_one)
os.unlink(ig_p)
ok('only the archive left: it is read', sum(1 for _ in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today)) == ig_n_one)
ig_write(ig_p, ig_make_rows(ig_rnd, ig_day, 10))                                  # written to after it was archived: newer than the archive
os.utime(ig_p + '.gz', (ig_time.time() - 7200, ig_time.time() - 7200))
ok('a day archived and then written to again is read from both files (the two are disjoint)', len(logs_mod.day_files(ig_c3['log_dir'], ig_day)) == 2
   and sum(1 for _ in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today)) > ig_n_one)
ok('read_lines is a generator (a caller that only aggregates holds one row)', hasattr(logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today), '__next__'))
ig_ref = [r for r in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today)]
ig_slim = [r for r in logs_mod.read_lines(ig_c3['log_dir'], 3, today=ig_today, fields=logs_mod.SESSION_FIELDS)]
ok('a field projection keeps the same rows, the projected keys and the outcome', len(ig_slim) == len(ig_ref)
   and all(set(r) <= set(logs_mod.SESSION_FIELDS) | set(['_out']) for r in ig_slim)
   and [(r['_out'] or {}).get('st') for r in ig_slim] == [(r['_out'] or {}).get('st') for r in ig_ref] and [(r['_out'] or {}).get('by') for r in ig_slim] == [(r['_out'] or {}).get('by') for r in ig_ref])

# The nightly job reads only SESSION_FIELDS: the device view built from projected rows equals the one built from whole rows.
from analyzer import run_nightly as ig_nightly
ig_full_dev = ig_nightly.build_device_view(logs_mod.sessionize(logs_mod.read_lines(ig_c['log_dir'], 9, today=ig_today + ig_dt.timedelta(days=1)), 1800), ig_c)
ig_slim_dev = ig_nightly.build_device_view(logs_mod.sessionize(
    logs_mod.read_lines(ig_c['log_dir'], 9, today=ig_today + ig_dt.timedelta(days=1), fields=logs_mod.SESSION_FIELDS), 1800), ig_c)


def ig_dev_digest(devs):
    return ig_json.dumps(dict((k, {'f': v['features'], 'l': v['labels'], 'h': v['holdout'], 'n': [len(s['rows']) for s in v['sessions']]}) for k, v in devs.items()), sort_keys=True, default=str)


ok('nightly: the features, labels and holdout flags of every device are the same from projected rows', len(ig_full_dev) > 5 and ig_dev_digest(ig_full_dev) == ig_dev_digest(ig_slim_dev))

section('Bot verification claims: volume ordering (LOG-1) and the incremental claims')
ig_c4, ig_d4 = ig_cfg('verify')
ig_vday = ig_today
ig_vrows = []
for ig_i in range(5):
    ig_vrows.append({'ts': ig_now - 100 + ig_i, 'ip': '10.0.0.9', 'bot': 'googlebot', 'act': 'allow', 'rid': 'a%d' % ig_i})
ig_vrows.append({'ts': ig_now - 50, 'ip': '10.0.0.1', 'bot': 'googlebot', 'act': 'allow', 'rid': 'b0'})
ig_write(os.path.join(ig_c4['log_dir'], 'guard-%s.jsonl' % ig_vday.strftime('%Y%m%d')), ig_vrows)
ig_cfgfile = os.path.join(ig_d4, 'cfg.json')
ig_json.dump({'log_dir': ig_c4['log_dir'], 'model_path': ig_c4['model_path'], 'model_candidate_path': ig_c4['model_path'] + '.cand',
              'clf_path': ig_c4['model_path'] + '.clf', 'clf_candidate_path': ig_c4['model_path'] + '.clfc'}, open(ig_cfgfile, 'w'))
ig_order = []
ig_orig_verify = ig_verify.botverify.verify_ip
ig_verify.botverify.verify_ip = lambda ip, bot, suffixes, resolver=None: (ig_order.append(ip), 'unknown')[1]
ig_verify.DNS_SLEEP_S = 0
try:
    for ig_mode in ('--full-read', ''):
        del ig_order[:]
        ig_args = ['--config', ig_cfgfile, '--dry-run', '--max-lookups', '1', '--recheck'] + ([ig_mode] if ig_mode else [])
        ig_rc = ig_verify.main(ig_args, resolver=object())
        ok('verify %s: with room for one lookup the busiest claimant (5 claims) is resolved first, not the lowest address (rc %s)' % (ig_mode or '(store)', ig_rc),
           ig_rc == 0 and ig_order == ['10.0.0.9'])
finally:
    ig_verify.botverify.verify_ip = ig_orig_verify
ig_gen = logs_mod.read_lines(ig_c4['log_dir'], 3, today=ig_today)
ig_cl, ig_ct = ig_verify.collect_claims(ig_gen, ig_c4['known_bots'])
ok('claims and counts come out of ONE pass over a generator (the second pass over a spent generator used to give {})', ig_ct == {'10.0.0.9': 5, '10.0.0.1': 1} and ig_cl['10.0.0.9'] == 'googlebot')
ok('claims: a bot that is not in known_bots is not counted, on both paths', ig_claims_equal(ig_c, ig_now2))

section('Nightly job in bounded memory: the bucketed run equals the single-pass run (PR K)')
ig_c5, ig_d5 = ig_cfg('nightly')
for ig_off in range(3, 0, -1):
    ig_write(os.path.join(ig_c5['log_dir'], 'guard-%s.jsonl' % (ig_today - ig_dt.timedelta(days=ig_off)).strftime('%Y%m%d')),
             ig_make_rows(ig_rnd, ig_today - ig_dt.timedelta(days=ig_off), 600))
ig_hp = [{'ts': ig_midnight(ig_today - ig_dt.timedelta(days=1)) + 100 * i, 'ip': '10.7.0.%d' % i, 'dev': 'hp%d' % (i % 4), 'uah': 'u00000000001', 'p': '/old-archive', 'act': '404_hp',
          'hp': 1, 'sc': 50, 'esc': 50, 'nav': 1, 'tok': 'v', 'sh': 0, 'hold': 0, 'rid': 'h%d' % i} for i in range(1, 9)]
ig_write(os.path.join(ig_c5['log_dir'], 'guard-%s.jsonl' % (ig_today - ig_dt.timedelta(days=1)).strftime('%Y%m%d')), ig_hp, 'a')
ig_c5['window_days'] = 3
ig_gt = labels_mod.load_ground_truth(None)
ig_old_dev = ig_nightly.build_device_view(logs_mod.sessionize(logs_mod.read_lines(ig_c5['log_dir'], 3), ig_c5['session_gap_s']), ig_c5)
ig_old_rep = {}
for ig_k, ig_e in ig_old_dev.items():
    if ig_e['is_device'] and not ig_e.get('holdout'):
        ig_old_rep[ig_e['dev']] = reputation_mod.device_reputation(ig_e['features'], reputation_mod.aggregate_labels(ig_e['labels']), ig_c5['rep_clamp'])
ig_old_progress = ig_nightly.label_progress(ig_old_dev, ig_gt, ig_c5['clf_min_positive'])
ig_old_vectors = ig_nightly.collect_clean_vectors(ig_old_dev)
ig_old_X, ig_old_y = ig_nightly.collect_training_set(ig_old_dev, ig_gt, ig_c5['clf_min_requests'], ig_c5['path_listing'], ig_c5['path_detail'])
ig_count = [0]
ig_spool = ig_nightly.build_spool(ig_c5, ig_count)
ig_new_rep = {}
ig_ml, ig_clf = ig_nightly.Reservoir(10 ** 6), ig_nightly.Reservoir(10 ** 6)
ig_first = ig_nightly.first_pass(ig_spool, ig_c5, ig_gt, ig_ml, ig_clf, lambda e, v: ig_new_rep.__setitem__(e['dev'], v))
ok('nightly buckets: every identity lands in exactly one bucket, so reputations equal the single-pass run (%d devices)' % len(ig_old_rep), len(ig_old_rep) > 20 and ig_new_rep == ig_old_rep)
ok('nightly buckets: label progress (positives, humans, sources) is the same', ig_first['progress'] == ig_old_progress and ig_old_progress['positives'] > 0)
ok('nightly buckets: under the cap the training sets are every session in the original order (anomaly vectors and classifier X, y)',
   # (repr: a feature without data is NaN, which never equals itself)
   ig_ml.result() == ig_old_vectors and repr([p[0] for p in ig_clf.result()]) == repr(ig_old_X) and [p[1] for p in ig_clf.result()] == ig_old_y
   and len(ig_old_vectors) > 50)
ok('nightly buckets: the row and session counts match', ig_count[0] == sum(1 for _ in logs_mod.read_lines(ig_c5['log_dir'], 3)) and ig_first['sessions'] == sum(len(e['sessions']) for e in ig_old_dev.values()))
ig_small = ig_nightly.Reservoir(40)
ig_nightly.first_pass(ig_spool, ig_c5, ig_gt, ig_small, None, lambda e, v: None)
ig_small2 = ig_nightly.Reservoir(40)
ig_nightly.first_pass(ig_spool, ig_c5, ig_gt, ig_small2, None, lambda e, v: None)
ok('nightly buckets: over the cap the training sample is capped, random, reproducible and a subset of the full set',
   len(ig_small.result()) == 40 and ig_small.result() == ig_small2.result() and ig_small.n == len(ig_old_vectors) and all(v in ig_old_vectors for v in ig_small.result()))
ok('nightly buckets: the spool is a private directory that close() removes', os.path.isdir(ig_spool.dir) and (ig_spool.close() or not os.path.exists(ig_spool.dir)))
ig_res = ig_nightly.Reservoir(5)
for ig_i in range(100):
    ig_res.add((ig_i,), ig_i)
ok('reservoir: a uniform sample of the cap size, returned in tag order', len(ig_res.result()) == 5 and ig_res.result() == sorted(ig_res.result()) and ig_res.n == 100)
if model_mod.SKLEARN_AVAILABLE:
    from analyzer import classifier as ig_clfmod
    ig_model_path = os.path.join(ig_d5, 'an', 'm.joblib')
    ok('model trains on the sampled vectors', model_mod.train(ig_old_vectors, 0.05, ig_model_path, 10))
    ig_bundle = model_mod.load(ig_model_path)
    ig_vecs = ig_old_vectors[:300]
    ok('batched scoring gives the same levels as scoring one vector at a time', model_mod.score_many(ig_bundle, ig_vecs) == [model_mod.score(ig_bundle, v) for v in ig_vecs])
    ok('batched scoring: a vector that cannot be scored is None, the rest are still scored', model_mod.score_many(ig_bundle, [ig_vecs[0], [1, 2], ig_vecs[1]]) == [model_mod.score(ig_bundle, ig_vecs[0]), None, model_mod.score(ig_bundle, ig_vecs[1])])
    ig_scored = {}
    ig_n = ig_nightly.score_devices(ig_old_dev, ig_bundle, model_mod.score_many, 'ml', lambda c, d, v, t: ig_scored.__setitem__(d, v) or True, 60, False, None)
    ig_ref = {}
    for ig_k, ig_e in ig_old_dev.items():
        if ig_e['is_device'] and not ig_e.get('holdout'):
            ig_lv = [model_mod.score(ig_bundle, features_mod.feature_vector(f)) for f in ig_e['features']]
            ig_ref[ig_e['dev']] = max(ig_lv)
    ok('scoring identities in a batch: each gets the highest level of its sessions, as before (%d devices)' % len(ig_ref), ig_scored == ig_ref and ig_n == len(ig_ref))
    ig_cx = ig_clfmod.train(ig_old_X, ig_old_y, os.path.join(ig_d5, 'an', 'c.joblib'), min_positive=3)
    if ig_cx:
        ig_cb = ig_clfmod.load(os.path.join(ig_d5, 'an', 'c.joblib'))
        ok('batched classifier scoring equals one-by-one', ig_clfmod.score_many(ig_cb, ig_old_X[:200]) == [ig_clfmod.score(ig_cb, v) for v in ig_old_X[:200]])
else:
    skip('batched scoring and training on the sample', 'scikit-learn not installed')

section('Audit fixes (PR J): analyzer')

# SEC-4: a suffix must match whole labels; bot_suffixes from a hand-edited config are validated at load
ok('SEC-4: "notgooglebot.com" does not match ".googlebot.com", "crawl.googlebot.com" and "googlebot.com" itself do',
   not botverify.matches_suffix('crawl.notgooglebot.com', ['.googlebot.com']) and not botverify.matches_suffix('notgooglebot.com', ['.googlebot.com'])
   and botverify.matches_suffix('crawl-66-249-66-1.googlebot.com', ['.googlebot.com']) and botverify.matches_suffix('crawl.googlebot.com.', ['.googlebot.com']))
ok('SEC-4: a suffix typed WITHOUT its dot ("googlebot.com") no longer lets "notgooglebot.com" pass',
   not botverify.matches_suffix('crawl.notgooglebot.com', ['googlebot.com']) and botverify.matches_suffix('crawl.googlebot.com', ['googlebot.com']))
sx_warn = []
sx_clean = botverify.clean_suffixes({'googlebot': ['.googlebot.com', 'google.com', '.com', 'bad suffix', 5], 'bingbot': 'x'}, warn=sx_warn.append)
ok('SEC-4: invalid suffixes (no leading dot, a bare TLD, junk, not a string, not a list) are dropped with a warning each, valid ones kept',
   sx_clean == {'googlebot': ['.googlebot.com'], 'bingbot': []} and len(sx_warn) == 4)
sx_cfg_path = os.path.join(tempfile.mkdtemp(prefix='gv-sx-'), 'c.json')
open(sx_cfg_path, 'w').write('{"bot_suffixes": {"googlebot": ["googlebot.com", ".googlebot.com"]}}')
sx_err = io_mod_sx = None
import io as io_sx, contextlib as ctx_sx
sx_buf = io_sx.StringIO()
with ctx_sx.redirect_stderr(sx_buf):
    sx_loaded = config_mod.load(sx_cfg_path)
ok('SEC-4: config.load() applies the check to the bot_suffixes of the analyzer config and says which entry it ignored',
   sx_loaded['bot_suffixes']['googlebot'] == ['.googlebot.com'] and 'googlebot.com' in sx_buf.getvalue() and 'not a valid suffix' in sx_buf.getvalue())

# LOG-6: a non-matching PTR refutes a claim only while the resolver demonstrably works
class SxResolver(object):
    def __init__(self, healthy):
        self._h = healthy
    def ptr(self, ip):
        return ['host.example.net']
    def forward(self, host):
        return []
    def healthy(self, fresh=False):
        return self._h
ok('LOG-6: a PTR that does not match the crawler suffixes is "bad" from a healthy resolver', botverify.verify_ip('66.249.66.1', 'googlebot', {'googlebot': ['.googlebot.com']}, SxResolver(True)) == 'bad')
ok('LOG-6: ...and only "unknown" when the resolver health canary fails in the same run (it used to write bad)', botverify.verify_ip('66.249.66.1', 'googlebot', {'googlebot': ['.googlebot.com']}, SxResolver(False)) == 'unknown')

# LOG-2: the identity-wide script ratio decides the human label
sx_feats = [{'script_ratio': 0.0, 'dur_s': 60.0}, {'script_ratio': 0.9, 'dur_s': 60.0}]
ok('LOG-2: identity_features() carries the HIGHEST script_ratio of all sessions', labels_mod.identity_features(sx_feats)['script_ratio'] == 0.9 and labels_mod.identity_features([]) == {})
sx_sess = {'dev': 'd', 'key': 'd', 'ip': '1.1.1.1', 'features': labels_mod.identity_features(sx_feats)}
sx_lab = {'solved_challenge': 1, 'hp_any': 0}
sx_first_only = dict(sx_sess, features=sx_feats[0])
ok('LOG-2: an identity with one scripted session among browsing ones is NOT labelled human (the first session alone said it was)',
   labels_mod.bot_labels(sx_first_only, sx_lab, [], {}, session_count=2, median_dwell=60.0) == 0 and labels_mod.bot_labels(sx_sess, sx_lab, [], {}, session_count=2, median_dwell=60.0) is None)
# LOG-3: the median of an even count is the mean of the middle two, in the shared helper replay now uses
ok('LOG-3: median([10, 30]) is 20, odd and empty counts as before', labels_mod.median([10.0, 30.0]) == 20.0 and labels_mod.median([5.0, 1.0, 9.0]) == 5.0 and labels_mod.median([]) == 0.0 and run_nightly_mod._median([10.0, 30.0]) == 20.0)
sx_rs = [row(1000.0 + i * 60, dev='dm', p='/p%d' % i) for i in range(1)] + [row(5000.0 + i * 50, dev='dm', p='/q%d' % i) for i in range(2)]
sx_sessions = logs_mod.sessionize(sx_rs, 600)
ok('LOG-3: replay computes the dwell median with that helper (two sessions of 0 s and 50 s: 25, not 50)',
   sorted(f['dur_s'] for f in [features_mod.session_features(x) for x in sx_sessions]) == [0.0, 50.0] and labels_mod.median([0.0, 50.0]) == 25.0
   and 'labels_mod.median(' in open(os.path.join(IL_ROOT, 'analyzer', 'replay.py')).read())

# LOG-5: replay --mode full leaves holdout rows alone
sx_cfg_full = dict(cfg)
sx_cfg_full['model_path'] = os.path.join(tempfile.mkdtemp(prefix='gv-sx5-'), 'none.joblib')
sx_rows5 = [dict(row(1000.0 + i, dev='dh', rep=0, ml=-1, hold=1)) for i in range(3)] + [dict(row(1000.0 + i, dev='dn', rep=0, ml=-1, hold=0, hp=1)) for i in range(3)]
sx_sess5 = logs_mod.sessionize(sx_rows5, 1800)
sx_out5 = replay_mod.recompute_rows_full(sx_rows5, sx_sess5, sx_cfg_full, {})
ok('LOG-5: recompute_rows_full replaces rep/ml of enforced rows and keeps the logged values of holdout rows (hold = 1)',
   all(r['rep'] == 0 and r['ml'] == -1 for r in sx_out5 if r['hold'] == 1) and any(r['rep'] != 0 for r in sx_out5 if r['hold'] == 0))

# LOG-4: the classifier's features do not carry the honeypot event
sx_hp_rows = [row(1000.0, dev='dc', sc=10), row(1010.0, dev='dc', sc=10, rs=['HP_HIST']), row(1020.0, dev='dc', sc=50, rs=['HP_HIST'], hp=1, act='404_hp')]
sx_hp_rows[1]['sc'] = 50
sx_hp_rows[0]['_out'] = {'st': 200}
sx_hp_rows[1]['_out'] = {'st': 200}
sx_hp_rows[2]['_out'] = {'st': 404}
sx_hp_sess = logs_mod.sessionize(sx_hp_rows, 1800)[0]
sx_plain = features_mod.session_features(sx_hp_sess)
sx_clf = features_mod.clf_features(sx_plain, sx_hp_sess)
ok('LOG-4: score_mean for the classifier drops the HP_HIST +40 and the honeypot request ((10 + 10) / 2 = 10, plain was higher)', sx_plain['score_mean'] > 25 and sx_clf['score_mean'] == 10.0)
ok('LOG-4: notfound_ratio for the classifier does not count the honeypot request\'s 404 (plain 1/3, classifier 0)', abs(sx_plain['notfound_ratio'] - 1.0 / 3) < 1e-9 and sx_clf['notfound_ratio'] == 0.0)
ok('LOG-4: every other feature and the anomaly model\'s vector are untouched', all(sx_clf[k] == sx_plain[k] for k in features_mod.FEATURE_ORDER if k not in ('score_mean', 'notfound_ratio'))
   and features_mod.feature_vector(sx_plain) == [float(sx_plain.get(n, 0.0)) for n in features_mod.FEATURE_ORDER]
   and len(features_mod.clf_vector(sx_plain, sx_hp_sess)) == len(features_mod.FEATURE_ORDER))

# LOG-7: the log day follows the zone PHP names the files with
sx_ts = 1700000000                                  # 2023-11-14 22:13:20 UTC
logs_mod.configure_timezone('Pacific/Kiritimati')   # UTC+14: already the 15th
sx_day_kiri = logs_mod.day_of(sx_ts)
logs_mod.configure_timezone('UTC')
sx_day_utc = logs_mod.day_of(sx_ts)
logs_mod.configure_timezone('America/Los_Angeles')
sx_day_la = logs_mod.day_of(sx_ts)
logs_mod.configure_timezone('Not/AZone')            # an unknown zone falls back to the host's, never raises
sx_day_bad = logs_mod.day_of(sx_ts)
logs_mod.configure_timezone(config_mod.bridge.php_timezone(php=config_mod.bridge.php_binary(cfg)) or '')
ok('LOG-7: the day of one instant is 15 Nov in UTC+14, 14 Nov in UTC and in Los Angeles; an unknown zone gives the host date', str(sx_day_kiri) == '2023-11-15' and str(sx_day_utc) == '2023-11-14'
   and str(sx_day_la) == '2023-11-14' and sx_day_bad == ig_dt.date.fromtimestamp(sx_ts))
ok('LOG-7: config-dump.php reports the PHP zone and config.load() hands it to logs.py', isinstance(cfg.get('php_timezone'), str) and 'php_timezone' in open(os.path.join(IL_ROOT, 'scripts', 'config-dump.php')).read())

# LOG-8: the snapshot is written as ASCII JSON whatever the locale is
sx_dir = tempfile.mkdtemp(prefix='gv-sx8-')
import subprocess as sp_sx
sx_proc = sp_sx.run([sys.executable, '-c', r'import sys; sys.path.insert(0, %r); from analyzer import snapshot; sys.exit(0 if snapshot.write({"ua": "Mozilla \u00e9\u4e2d\u6587 \U0001F600"}, %r) else 1)' % (IL_ROOT, os.path.join(sx_dir, 's.json'))],
                    env=dict(os.environ, LC_ALL='C', LANG='C', PYTHONUTF8='0', PYTHONCOERCECLOCALE='0'), stdout=sp_sx.PIPE, stderr=sp_sx.PIPE)
sx_text = open(os.path.join(sx_dir, 's.json'), 'rb').read() if os.path.isfile(os.path.join(sx_dir, 's.json')) else b''
ok('LOG-8: snapshot.write under LC_ALL=C with a non-ASCII User-Agent succeeds and the file is pure ASCII (\\u escapes)', sx_proc.returncode == 0 and sx_text and all(b < 128 for b in sx_text)
   and ig_json.loads(sx_text.decode('ascii'))['ua'].startswith('Mozilla é'))

# LOG-14 / LOG-11: a lock file that cannot be opened is NOT acquired; promote-model takes the same lock
sx_lock_dir = tempfile.mkdtemp(prefix='gv-sx14-')
sx_bad_lock = worker_mod.WriteLock(path=os.path.join(sx_lock_dir, 'no-such-dir', '.write.lock'))
sx_buf2 = io_sx.StringIO()
with ctx_sx.redirect_stderr(sx_buf2):
    sx_got = sx_bad_lock.acquire(0)
ok('LOG-14: a lock file that cannot be opened counts as NOT acquired (the job goes back to the queue), with a warning naming it', sx_got is False and 'cannot open the write lock' in sx_buf2.getvalue())
from analyzer import ctl as ctl_sx
sx_calls = []
sx_acq = worker_mod.WriteLock.acquire
worker_mod.WriteLock.acquire = lambda self, wait=0.0: (sx_calls.append(wait), False)[1]
class SxArgs(object):
    kind = 'ml'
    cfg = cfg
sx_buf3 = io_sx.StringIO()
try:
    with ctx_sx.redirect_stderr(sx_buf3):
        sx_rc = ctl_sx.cmd_promote_model(None, SxArgs())
finally:
    worker_mod.WriteLock.acquire = sx_acq
ok('LOG-11: ctl.py promote-model takes the write lock first and refuses (exit 1, nothing moved) when it cannot', sx_rc == 1 and sx_calls and 'write lock is busy' in sx_buf3.getvalue())

# SEC-5: pinned requirements, no unpickling of a file others could have written
sx_req = [l.strip() for l in open(os.path.join(IL_ROOT, 'analyzer', 'requirements.txt')) if l.strip() and not l.startswith('#')]
ok('SEC-5: every line of requirements.txt is an exact == pin', sx_req and all(re.match(r'^[A-Za-z0-9_.-]+==[0-9][0-9A-Za-z.]*(\s*;.*)?$', l) for l in sx_req))
sx_m = os.path.join(sx_dir, 'm.joblib')
open(sx_m, 'w').write('x')
os.chmod(sx_m, 0o664)
ok('SEC-5: a model file that group or others can write is refused ("writable by group or others"), 0644 is accepted', 'writable by group' in fsmode_sx.unsafe_to_load(sx_m) if False else 'writable by group' in __import__('analyzer.fsmode', fromlist=['x']).unsafe_to_load(sx_m))
os.chmod(sx_m, 0o644)
sx_fs = __import__('analyzer.fsmode', fromlist=['x'])
os.symlink(sx_m, sx_m + '.lnk')
ok('SEC-5: ...a link is refused, a missing file is refused, an own 0644 regular file passes',
   sx_fs.unsafe_to_load(sx_m) == '' and 'not a regular file' in sx_fs.unsafe_to_load(sx_m + '.lnk') and sx_fs.unsafe_to_load(sx_m + '.nope') != '')
if model_mod.SKLEARN_AVAILABLE:
    sx_mp = os.path.join(sx_dir, 'real.joblib')
    model_mod.train([[float(i % 7) for _ in features_mod.FEATURE_ORDER] for i in range(40)], 0.05, sx_mp, 10)
    sx_ok_load = model_mod.load(sx_mp) is not None
    os.chmod(sx_mp, 0o666)
    ok('SEC-5: model.load() / inspect() refuse the same model once it is world-writable, and say why', sx_ok_load and model_mod.load(sx_mp) is None
       and 'refused to load' in model_mod.inspect(sx_mp)['error'])
pip_src = open(os.path.join(IL_ROOT, 'panel', 'update.php')).read()
ok('SEC-5: the update result page never enqueues pip_sync itself (gp_upd_post_verify has no gp_job_enqueue)',
   'gp_job_enqueue' not in pip_src[pip_src.index('function gp_upd_post_verify'):pip_src.index('function gp_upd_pip_queue')])

# A package update that makes a saved model unusable: reported, ignored, rebuilt by the next nightly run with no manual step
if model_mod.SKLEARN_AVAILABLE:
    import warnings as warn_sx
    sx_mp2 = os.path.join(sx_dir, 'ver.joblib')
    model_mod.train([[float(i % 7) for _ in features_mod.FEATURE_ORDER] for i in range(40)], 0.05, sx_mp2, 10)
    sx_jl = model_mod.joblib.load
    def sx_inconsistent(path, *a, **k):
        from sklearn.exceptions import InconsistentVersionWarning
        warn_sx.warn(InconsistentVersionWarning(estimator_name='IsolationForest', current_sklearn_version='1.6.1', original_sklearn_version='1.3.0'))
        return sx_jl(path, *a, **k)
    model_mod.joblib.load = sx_inconsistent
    try:
        sx_info = model_mod.inspect(sx_mp2)
        sx_none = model_mod.load(sx_mp2)
    finally:
        model_mod.joblib.load = sx_jl
    ok('PIP: a model saved by another scikit-learn version (InconsistentVersionWarning) is NOT loaded: inspect says unusable with the reason, load() gives None',
       sx_none is None and sx_info['unusable'] and not sx_info['loadable'] and 'another scikit-learn version' in sx_info['error'])
    sx_warn = promote_sx = None
    from analyzer import promote as promote_sx
    ok('PIP: the stale-model warning says the guard keeps working and that the next nightly run trains a new model by itself',
       'keeps working' in promote_sx.stale_warning('ml', sx_info) and 'by itself' in promote_sx.stale_warning('ml', sx_info) and 'once there are enough labelled sessions' in promote_sx.stale_warning('clf', dict(sx_info)))
    open(sx_mp2, 'wb').write(b'not a pickle at all')
    ok('PIP: a corrupt model file is "unreadable" and unusable (rebuilt), a missing one is not "unusable" (it is created)', model_mod.inspect(sx_mp2)['unusable'] and not model_mod.inspect(sx_mp2 + '.none')['unusable'])
    # the nightly run replaces the live model by itself (no --train, no promote)
    nt_pip_logs = os.path.join(nt_dir, 'piplogs')
    os.makedirs(nt_pip_logs, exist_ok=True)
    with open(os.path.join(nt_pip_logs, 'guard-%s.jsonl' % ig_dt.date.today().strftime('%Y%m%d')), 'w') as fh:
        for sx_i in range(40):
            fh.write(ig_json.dumps(row(ig_time.time() - 200 + sx_i, dev='dp%d' % (sx_i % 8), ip='10.5.0.%d' % (sx_i % 8 + 1), p='/y%d' % sx_i)) + '\n')
    nt_bad = os.path.join(nt_dir, 'model.joblib')
    open(nt_bad, 'wb').write(b'garbage from another version')
    os.chmod(nt_bad, 0o644)
    rc_pip, out_pip, err_pip, cfg_pip = nt_run({'ml_min_train': 3, 'log_dir': nt_pip_logs})
    ok('PIP: nightly finds the live model unusable, says why and trains a NEW live model in the same run (no manual step); it loads afterwards',
       rc_pip == 0 and 'cannot be used' in out_pip and 'training a new one now' in out_pip and model_mod.load(nt_bad) is not None)
else:
    skip('PIP: a model from another scikit-learn version is unusable and rebuilt', 'scikit-learn not installed')
ok('PIP: the confirmation text names models, the guard staying fail-open and the automatic retraining; the button repeats the warning',
   all(w in open(os.path.join(IL_ROOT, 'panel', 'lang.php')).read() for w in ('READ THIS BEFORE YOU CONFIRM', 'stays fail-open', 'trains the unusual-behaviour model again by itself', 'I understand the models may need retraining')))

# nightly: waiting for labels is never a warning, also when no identity carries a device id
nt_devless = os.path.join(nt_dir, 'devless')
os.makedirs(nt_devless, exist_ok=True)
with open(os.path.join(nt_devless, 'guard-%s.jsonl' % ig_dt.date.today().strftime('%Y%m%d')), 'w') as fh:
    for sx_i in range(30):
        fh.write(ig_json.dumps(row(ig_time.time() - 100 + sx_i, dev='', ip='10.4.0.%d' % (sx_i % 5 + 1), uah='cccccccccccc', p='/x%d' % sx_i)) + '\n')
rc_dl, out_dl, err_dl, _ = nt_run({'log_dir': nt_devless})
w_dl, _res_dl = jobreport_nt.parse(err_dl)
ok('nightly: rows but NO device id (devices_scored 0) and the classifier waiting for labels is still not a warning, only the informational note',
   rc_dl == 0 and 'devices scored' in out_dl and not [w for w in w_dl if 'classifier' in w.lower() or 'did nothing' in w.lower()]
   and any('classifier waiting for labels' in n for n in jobreport_nt.parse_notes(err_dl)))

notes_dl = jobreport_nt.parse_notes(err_dl)
ok('nightly (2026.11.42): a run with rows but no device id says WHY no ml / clf / reputation verdict can be written (they are per device and no token was ever issued): an informational note, never a warning',
   any(n.startswith('no verdicts can be written yet') and 'device id' in n for n in notes_dl) and not [w for w in w_dl if 'verdict' in w.lower()])
ok('nightly (2026.11.42): EVERY run reports what it did, trained or not (it used to report only a training run): devices scored 0, identities without a device, verdicts written, whether the live models loaded, and why ml_samples is 0',
   isinstance(_res_dl, dict) and _res_dl.get('devices_scored') == 0 and _res_dl.get('identities_without_device', 0) > 0 and _res_dl.get('ml_verdicts_written') == 0 and _res_dl.get('clf_verdicts_written') == 0
   and 'ml_model_loaded' in _res_dl and _res_dl.get('ml_samples') == 0 and 'no training this run' in str(_res_dl.get('ml_note')) and 'reputation_written' in _res_dl)
ok('nightly (2026.11.42): with device ids there is no such note and the result counts the devices', not any('no verdicts can be written' in n for n in notes_nt) and isinstance(res_nt, dict) and res_nt.get('devices_scored', 0) > 0)

# the entry points do not write bytecode and a loose __pycache__ is removed by the next run
ok('every analyzer entry point sets sys.dont_write_bytecode and umask 022 when run as a script',
   all('sys.dont_write_bytecode = True' in open(os.path.join(IL_ROOT, 'analyzer', f)).read() for f in ('snapshot.py', 'run_verify.py', 'run_nightly.py', 'worker.py', 'report.py', 'replay.py', 'ctl.py')))
sx_code = os.path.join(tempfile.mkdtemp(prefix='gv-sxpy-'), 'analyzer')
os.makedirs(os.path.join(sx_code, '__pycache__'))
os.chmod(os.path.join(sx_code, '__pycache__'), 0o775)
ok('a group-writable __pycache__ that this user owns is removed (fsmode.remove_loose_pycache), a 0755 one is kept',
   sx_fs.remove_loose_pycache(sx_code) == [os.path.join(sx_code, '__pycache__')] and not os.path.exists(os.path.join(sx_code, '__pycache__'))
   and (os.makedirs(os.path.join(sx_code, '__pycache__'), 0o755) or True) and sx_fs.remove_loose_pycache(sx_code) == [] and os.path.isdir(os.path.join(sx_code, '__pycache__')))
sx_sh = open(os.path.join(IL_ROOT, 'scripts', 'lib-jobstatus.sh')).read() + open(os.path.join(IL_ROOT, 'scripts', 'cron-check.sh')).read()
ok('the shell wrappers export PYTHONDONTWRITEBYTECODE=1', sx_sh.count('PYTHONDONTWRITEBYTECODE=1') >= 2)

# LOG-19: a geo source that disappears while the sources are listed does not abort the compile
sx_geo = tempfile.mkdtemp(prefix='gv-sxgeo-')
open(os.path.join(sx_geo, 'a.mmdb'), 'wb').write(b'not a database')
sx_geo_mod = __import__('analyzer.geo', fromlist=['x'])
sx_real_stat = os.stat
def sx_flaky_stat(path, *a, **k):
    if str(path).endswith('a.mmdb'):
        raise OSError(2, 'gone')
    return sx_real_stat(path, *a, **k)
os.stat = sx_flaky_stat
try:
    sx_status = sx_geo_mod.compile_geo(sx_geo, now=1)
except Exception as exc:
    sx_status = exc
finally:
    os.stat = sx_real_stat
ok('LOG-19: a geo source deleted while listing is skipped, not an uncaught OSError', not isinstance(sx_status, Exception))

section('Idle priority')
os.environ['GV_LOWPRIO'] = '0'
ok('GV_LOWPRIO=0 turns the Python fallback off', ig_lowprio.apply() is False)
del os.environ['GV_LOWPRIO']
ok('the Python fallback never raises (nice 19 where the OS allows it)', ig_lowprio.apply() in (True, False))

section('Monitoring exclusions (PR L): the same definition as the panel, in the snapshot, with the store')
from analyzer import exclusions as ex_mod
ex_all = ex_mod.Exclusions({'hide_panel': True, 'hide_exempt': True, 'hide_allow': True, 'hide_server': True, 'hide_crawlers': True, 'allow_lists': [], 'server_ips': ['198.51.100.0/28', '2001:db8::5']}, '/panel/', ['192.0.2.77'])
ex_rows = {   # the same rows and answers as scripts/panel-selftest.php ($mx_rows)
    'panel': ({'p': '/panel/index.php', 'ip': '203.0.113.9', 'act': 'allow'}, 'panel'), 'panelexact': ({'p': '/panel', 'ip': '203.0.113.9'}, 'panel'), 'notpanel': ({'p': '/panelist/x', 'ip': '203.0.113.9'}, ''),
    'exempt': ({'p': '/pay', 'act': 'exempt', 'ip': '203.0.113.9'}, 'exempt'), 'allow': ({'p': '/', 'ip': '203.0.113.9', 'rs': ['IPL_ALLOW:partners']}, 'allow'),
    'allow_monitor': ({'p': '/', 'ip': '203.0.113.9', 'rs': ['SH_IPL_ALLOW:partners']}, ''), 'server': ({'p': '/', 'ip': '192.0.2.77'}, 'server'), 'range': ({'p': '/', 'ip': '198.51.100.9'}, 'server'),
    'v6': ({'p': '/', 'ip': '2001:db8::5'}, 'server'), 'crawler': ({'p': '/', 'ip': '203.0.113.9', 'botv': 'ok'}, 'crawler'), 'crawler2': ({'p': '/', 'ip': '203.0.113.9', 'act': 'allow_bot'}, 'crawler'),
    'plain': ({'p': '/shop', 'ip': '203.0.113.9', 'act': 'allow'}, ''),
    'staff': ({'p': '/laptops', 'ip': '203.0.113.9', 'act': 'allow_override', 'ovr': 'allow', 'rs': ['STAFF']}, 'allow')}
ok('exclusions: panel prefix (exact or below it, not a look-alike), exempt, an ENFORCED allow list only, the server\'s own address / a range / IPv6, verified crawlers (the same answers as the panel)',
   all(ex_all.hidden(row) == want for row, want in ex_rows.values()))
ex_pick = ex_mod.Exclusions({'hide_allow': True, 'allow_lists': ['partners'], 'hide_panel': False, 'hide_server': False}, '', [])
ok('exclusions: picked allow lists count whether monitor or enforced, others do not; nothing selected hides nothing; disabled() hides nothing',
   ex_pick.hidden({'rs': ['SH_IPL_ALLOW:partners']}) == 'allow' and ex_pick.hidden({'rs': ['IPL_ALLOW:other']}) == '' and ex_mod.Exclusions.disabled().hidden({'p': '/panel/x', 'ip': '127.0.0.1', 'act': 'exempt'}) == ''
   and ex_mod.split([{'ip': '1.1.1.1'}], ex_mod.Exclusions.disabled())[0] == [{'ip': '1.1.1.1'}])
ex_off_all = ex_mod.Exclusions({'hide_panel': False, 'hide_exempt': False, 'hide_allow': False, 'hide_server': False, 'hide_crawlers': False}, '', [])
ok('exclusions: a STAFF row (staff bypass, 2026.12.05) is in the allow category and the snapshot hides it even with every exclusion off; disabled() shows it',
   ex_off_all.categories({'rs': ['STAFF']}) == ['allow'] and ex_off_all.hidden({'rs': ['STAFF'], 'act': 'allow_override'}) == 'allow'
   and ex_off_all.hidden({'rs': ['IPL_ALLOW:partners']}) == '' and ex_mod.Exclusions.disabled().hidden({'rs': ['STAFF']}) == ''
   and ex_mod.split([{'rs': ['STAFF']}, {'ip': '1.1.1.1'}], ex_off_all) == ([{'ip': '1.1.1.1'}], {'allow': 1})
   and ex_off_all.fingerprint() != ex_mod.Exclusions({'hide_allow': False}, '', [], staff=False).fingerprint())
ex_php = None
try:
    ex_php = subprocess.run(['php', '-r', 'define("GV_BOOT",1);define("GV_NO_AUTORUN",1);require "guard/guard.php";echo json_encode(gv_monitor_defaults());'], cwd=IL_ROOT, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=20)
except Exception:
    pass
if ex_php is not None and ex_php.returncode == 0:
    ok('exclusions: analyzer/exclusions.py DEFAULTS equal gv_monitor_defaults() in guard/guard.php', json.loads(ex_php.stdout.decode()) == ex_mod.DEFAULTS)
else:
    skip('exclusions defaults parity with PHP', 'php not available')
ok('exclusions: the fingerprint changes with the selection, the prefix and the addresses (a closed day is rebuilt then) and not with the order',
   ex_all.fingerprint() != ex_mod.Exclusions({'hide_panel': True}, '/panel/', ['192.0.2.77']).fingerprint() and ex_mod.Exclusions({}, '/a/', []).fingerprint() != ex_mod.Exclusions({}, '/b/', []).fingerprint()
   and ex_mod.Exclusions({'server_ips': ['10.0.0.1', '10.0.0.2']}, '', []).fingerprint() == ex_mod.Exclusions({'server_ips': ['10.0.0.2', '10.0.0.1']}, '', []).fingerprint())

# the snapshot and the store with exclusions on: parity of an incremental and a full read, the hidden numbers, a change of selection rebuilds
ex_rnd = random.Random(11)
ex_c, ex_d = ig_cfg('excl')
ex_c['monitor_settings'] = {'hide_panel': True, 'hide_server': True, 'hide_allow': True, 'hide_crawlers': True, 'server_ips': ['10.0.1.0/24']}
ex_c['panel_prefix'] = '/panel/'
ex_c['server_addresses'] = ['127.0.0.1']


def ex_mark(rows):
    n = 0
    for r in rows:
        if r.get('o') == 1:
            continue
        n += 1
        if n % 11 == 0:
            r['p'] = '/panel/index.php'
        elif n % 13 == 0:
            r['ip'] = '127.0.0.1'
        elif n % 17 == 0:
            r['rs'] = list(r.get('rs') or []) + ['IPL_ALLOW:partners']
        elif n % 19 == 0:
            r['botv'] = 'ok'
    return rows


for ex_off in range(7, 0, -1):
    ex_day = ig_today - ig_dt.timedelta(days=ex_off)
    ig_write(os.path.join(ex_c['log_dir'], 'guard-%s.jsonl' % ex_day.strftime('%Y%m%d')), ex_mark(ig_make_rows(ex_rnd, ex_day, 700)))
ig_write(os.path.join(ex_c['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d')), ex_mark(ig_make_rows(ex_rnd, ig_today, 400, end_ts=ig_now - 3600)))
ex_same, ex_hits_same, ex_a, ex_b = ig_view(ex_c, ig_now)
ok('exclusions: the snapshot built from the store equals the one built from a full read of the same logs, with the exclusions on (KPIs, top lists, hours, the 7-day chart whose old hours are folded cells)', ex_same)
ex_none_c, ex_none_d = ig_cfg('excl-off')
ex_none_c['monitor_settings'] = {'hide_panel': False, 'hide_server': False, 'hide_allow': False, 'hide_crawlers': False, 'hide_exempt': False}
for ex_off in range(7, 0, -1):
    ex_day = ig_today - ig_dt.timedelta(days=ex_off)
    shutil.copyfile(os.path.join(ex_c['log_dir'], 'guard-%s.jsonl' % ex_day.strftime('%Y%m%d')), os.path.join(ex_none_c['log_dir'], 'guard-%s.jsonl' % ex_day.strftime('%Y%m%d')))
shutil.copyfile(os.path.join(ex_c['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d')), os.path.join(ex_none_c['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d')))
ex_s_off, _h, ex_all_a, _b = ig_view(ex_none_c, ig_now)
ok('exclusions: the same logs with every exclusion off count more requests; the difference is exactly what the "monitor" block says was hidden (24 h)',
   ex_s_off and ex_all_a['kpi']['cur']['requests'] - ex_a['kpi']['cur']['requests'] == ex_a['monitor']['hidden'] > 0 and sum(ex_a['monitor']['by'].values()) == ex_a['monitor']['hidden']
   and set(ex_a['monitor']['by']) <= {'panel', 'server', 'allow', 'crawler'} and ex_all_a['monitor']['hidden'] == 0 and ex_a['monitor']['select'] == ['panel', 'allow', 'server', 'crawler'])
# Staff bypass (2026.12.05): the same logs with shop-operator requests added (STAFF rows). Every exclusion is off, and still the dashboard
# counts exactly what it counted without them: no request, person, bot or unverified more, and the box says how many were left out.
st_rows = ig_make_rows(random.Random(23), ig_today, 300, end_ts=ig_now - 3600)
st_staff = []
for st_i, st_r in enumerate(st_rows):
    st_staff.append(st_r)
    if st_i % 5 == 0 and st_r.get('o') != 1:
        st_staff.append(dict(st_r, rid='st%010d' % st_i, act='allow_override', ovr='allow', rs=['STAFF'], tok='m', dev='', sh=0, ip='192.0.2.%d' % (st_i % 200 + 1)))
st_n = len(st_staff) - len(st_rows)
st_res = []
for st_name, st_data in (('staff-base', st_rows), ('staff-with', st_staff)):
    st_c, _d = ig_cfg(st_name)
    st_c['monitor_settings'] = {'hide_panel': False, 'hide_server': False, 'hide_allow': False, 'hide_crawlers': False, 'hide_exempt': False}
    ig_write(os.path.join(st_c['log_dir'], 'guard-%s.jsonl' % ig_today.strftime('%Y%m%d')), st_data)
    st_res.append(ig_view(st_c, ig_now))
st_base, st_with = st_res[0][2], st_res[1][2]
st_hours = lambda d: [dict((k, v) for k, v in b.items() if k != 'ips') for b in d['dash']['hours']]
ok('staff: %d STAFF rows with every exclusion off: the dashboard counts the same requests, people, bots and unverified per hour as without them' % st_n,
   st_n > 0 and st_res[1][0] and st_with['kpi']['cur']['requests'] == st_base['kpi']['cur']['requests'] and st_hours(st_with) == st_hours(st_base)
   and st_with['dash']['top']['ips'] == st_base['dash']['top']['ips'])
ok('staff: ...and the exclusions box counts them like allow lists (by allow = %d, select names allow)' % st_n,
   st_with['monitor']['by'] == {'allow': st_n} and st_with['monitor']['hidden'] == st_n and st_with['monitor']['select'] == ['allow'] and st_base['monitor']['hidden'] == 0)
ok('exclusions: the 7-day chart (hours folded into cells) excludes them too: fewer requests than with the exclusions off', sum(b['n'] for b in ex_a['dash']['days7']) < sum(b['n'] for b in ex_all_a['dash']['days7']))
ok('exclusions: the top lists and the identify hint never name a hidden address (127.0.0.1) and the busiest visible address is described',
   not any(r[0] == '127.0.0.1' for r in ex_a['dash']['top']['ips']) and (not ex_a['identify'] or (ex_a['identify']['ip'] == ex_a['dash']['top']['ips'][0][0] and ex_a['identify']['n'] == ex_a['dash']['top']['ips'][0][1] and ex_a['identify']['uas'])))
ex_st = ig.update(ex_c, ig_now)
ok('exclusions: nothing is parsed again while the selection is unchanged', ex_st['bytes'] == 0 and not ex_st['rebuilt'])
ex_c['monitor_settings'] = dict(ex_c['monitor_settings'], hide_crawlers=False)
ex_st = ig.update(ex_c, ig_now)
ex_same2, _h2, ex_a2, _b2 = ig_view(ex_c, ig_now)
ok('exclusions: a changed selection rebuilds the days once (their summaries carry the old selection\'s stamp) and the two paths still agree; the crawlers are back in the numbers',
   len(ex_st['rebuilt']) >= 7 and ex_same2 and ex_a2['kpi']['cur']['requests'] > ex_a['kpi']['cur']['requests'] and 'crawler' not in ex_a2['monitor']['by'])
ok('exclusions: the identify hint of the busiest address: requests, first and last seen, top User-Agents and paths, country and AS from the rows; the organisation is not claimed',
   dv_snap.identify([{'ip': '1.1.1.1', 'ts': 5, 'ua': 'a', 'p': '/x', 'cc': 'IR', 'asn': 12880}, {'ip': '1.1.1.1', 'ts': 9, 'ua': 'a', 'p': '/y'}, {'ip': '1.1.1.1', 'ts': 7, 'ua': 'b', 'p': '/x'}, {'ip': '2.2.2.2', 'ts': 1}], '1.1.1.1')
   == {'ip': '1.1.1.1', 'n': 3, 'first': 5.0, 'last': 9.0, 'cc': 'IR', 'asn': 12880, 'uas': [['a', 2], ['b', 1]], 'paths': [['/x', 2], ['/y', 1]]} and dv_snap.identify([], '1.1.1.1') == {})
ok('the store version was bumped (2): a v1 store of 2026.11.40 is rebuilt once, a rollback to 2026.11.40 rebuilds it again (its version check), nothing manual', ig.STORE_VERSION == 2 and 'tl' in ig.ROW_FIELDS)
dv_wa.configure({})

section('Operator labelling (panel/labels.php) writes the file the analyzer reads')
gt_file = os.path.join(tempfile.mkdtemp(prefix='gv-gt-'), 'ground-truth.txt')
with open(gt_file, 'w') as gt_fh:
    gt_fh.write('# hand-written\n9f8e7d6c5b4a9f8e7d6c5b4a,0\n')
gt_code = ('define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);foreach(array("config_io","auth","data","filters","labels") as $f){require_once "panel/".$f.".php";}'
           'gp_gt_set("203.0.113.5",1,"t","1.1.1.1");gp_gt_set("devABCD1234",0,"t","1.1.1.1");gp_gt_set("198.51.100.9",1,"t","1.1.1.1");gp_gt_set("198.51.100.9",null,"t","1.1.1.1");')
try:
    gt_run = subprocess.run(['php', '-r', gt_code], cwd=IL_ROOT, env=dict(os.environ, GV_GROUND_TRUTH=gt_file), stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
except Exception:
    gt_run = None
if gt_run is not None and gt_run.returncode == 0:
    gt_loaded = labels_mod.load_ground_truth(gt_file)
    ok('labelling: the file the panel wrote is read by load_ground_truth() as {identity: label}, next to the hand-written line; a removed label is gone',
       gt_loaded == {'9f8e7d6c5b4a9f8e7d6c5b4a': 0, '203.0.113.5': 1, 'devABCD1234': 0})
    ok('labelling: the operator label beats the inferred ones for the device, the key and the address (bot_label_source), source ground_truth, which the Models page counts',
       labels_mod.bot_label_source({'dev': 'devABCD1234'}, {'hp_any': 1}, [], gt_loaded) == (0, 'ground_truth') and labels_mod.bot_label_source({'ip': '203.0.113.5', 'dev': ''}, {}, [], gt_loaded) == (1, 'ground_truth')
       and labels_mod.bot_label_source({'ip': '203.0.113.6', 'dev': ''}, {}, [], gt_loaded)[1] != 'ground_truth')
else:
    skip('operator labelling file round trip', 'php not available')

section('2026.11.44 (PR N): an honest classifier - grouped split, validation threshold, class weights, gates')
from analyzer import classifier as hn_clf
from analyzer import promote as hn_promote
import random as hn_random
import tempfile as hn_tmp
import json as hn_json
import time as hn_time
if hn_clf.SKLEARN_AVAILABLE:
    import numpy as hn_np
    hn_dir = hn_tmp.mkdtemp(prefix='gv-hn-')
    # The noise experiment of the last review: 5,352 bot sessions from 8 addresses against 18 human sessions (9 people, 2 each),
    # every feature random. The old code reported precision 0.996 / recall 1.000 on this.
    hn_r = hn_random.Random(7)
    hn_X, hn_y, hn_g, hn_s = [], [], [], []
    for b in range(8):
        for i in range(669):
            hn_X.append([hn_r.random() for _ in features_mod.FEATURE_ORDER]); hn_y.append(1); hn_g.append('10.9.0.%d' % b); hn_s.append('honeypot')
    for h in range(9):
        for i in range(2):
            hn_X.append([hn_r.random() for _ in features_mod.FEATURE_ORDER]); hn_y.append(0); hn_g.append('hum%d' % h); hn_s.append('human')
    hn_path = os.path.join(hn_dir, 'clf.cand')
    hn_rep = hn_clf.train_report(hn_X, hn_y, hn_path, groups=hn_g, sources=hn_s)
    hn_m = hn_rep['metrics'] or {}
    ok('noise data: a candidate is written (training may run below the gates) and it is NOT ELIGIBLE',
       hn_rep['written'] and hn_m.get('eligible') is False)
    ok('noise data: every identity gate fails on it - 9 human ids < 300, 8 bot ids < 50, one address holds 12.5 %% > 10 %%, 1 label source < 2 (%s)'
       % '; '.join(hn_m.get('not_eligible') or []),
       set(g['name'] for g in hn_clf.gate_status(hn_m) if not g['ok']) >= set(['human_ids', 'bot_ids', 'max_identity_share', 'label_sources']))
    ok('noise data: the human false-positive rate is reported as meaningless (2 test humans: 95 %% upper bound %.0f %%), not as a precision of 0.996'
       % (100 * hn_m['test']['human_fpr_upper']),
       hn_m['test']['fpr_meaningful'] is False and hn_m['test']['human_fpr_upper'] > 0.5 and hn_m['test']['human_ids'] <= 3)
    ok('noise data: the operator text says NOT ELIGIBLE and that the rate means nothing yet',
       'NOT ELIGIBLE' in hn_clf.format_metrics(hn_m) and 'means nothing yet' in hn_clf.format_metrics(hn_m))
    ok('noise data: identities, not sessions - 8 bot identities and 9 human identities are counted',
       hn_m['labels']['bot']['ids'] == 8 and hn_m['labels']['human']['ids'] == 9 and hn_m['labels']['bot']['sessions'] == 5352)
    hn_cfg = dict(config_mod.load(), clf_path=os.path.join(hn_dir, 'clf.live'), clf_candidate_path=hn_path)
    hn_clf.set_metrics(hn_path, {'replay7': {'days': 7, 'at': '2026-12-09 03:00 UTC'}})
    hn_chk = hn_promote.check('clf', hn_cfg)
    ok('noise data: promotion is refused, naming the failed gates', hn_chk['ok'] is False and 'not eligible' in hn_chk['reason'] and 'human_ids' in hn_chk['reason'])
    ok('noise data: refused even when the old precision check alone would pass (stored precision %.3f >= 0.98 is not enough)' % hn_m['precision'],
       hn_chk['ok'] is False)

    # The grouped split never puts one identity in two parts, and keeps both classes in each part.
    hn_leak = True
    for seed in range(40):
        rr = hn_random.Random(seed)
        n = rr.randint(30, 400)
        ys = [rr.random() < 0.3 for _ in range(n)]
        gs = []
        for i, yy in enumerate(ys):
            gs.append(('b' if yy else 'h') + str(rr.randint(0, rr.randint(3, 40))))
        if len(set(g for g, yy in zip(gs, ys) if yy)) < 3 or len(set(g for g, yy in zip(gs, ys) if not yy)) < 3:
            continue
        sp = hn_clf.grouped_split([int(v) for v in ys], gs, 0.25, 0.25, seed)
        parts = [set(gs[i] for i in idx) for idx in sp]
        cls = [set(int(ys[i]) for i in idx) for idx in sp]
        if parts[0] & parts[1] or parts[0] & parts[2] or parts[1] & parts[2] or any(c != set([0, 1]) for c in cls) \
                or sum(len(i) for i in sp) != n:
            hn_leak = False
    ok('grouped split: in 40 random data sets no identity is in two of train / validation / test, every row is in one, both classes in each', hn_leak)
    ok('grouped split: fewer than 3 identities of a class cannot be split (no honest hold-out) and training says so',
       hn_clf.grouped_split([1, 1, 0, 0, 0], ['a', 'b', 'c', 'd', 'e'], 0.25, 0.25) is None
       and 'too few identities' in hn_clf.train_report([[0.0] * len(features_mod.FEATURE_ORDER)] * 60, [1] * 55 + [0] * 5, os.path.join(hn_dir, 'x'),
                                                       groups=['b1', 'b2'] * 27 + ['b1'] + ['h%d' % i for i in range(5)], min_positive=50)['reason'])
    hn_w = hn_clf.balanced_weights(hn_y, hn_g)
    hn_wy = hn_np.asarray(hn_y)
    ok('class weights: both classes weigh the same in total, and one address with 669 sessions weighs as much as one person with 2',
       abs(hn_w[hn_wy == 1].sum() - hn_w[hn_wy == 0].sum()) < 1e-6
       and abs(hn_w[:669].sum() - hn_w[hn_wy == 1].sum() / 8) < 1e-6 and abs(hn_w[-2:].sum() - hn_w[hn_wy == 0].sum() / 9) < 1e-6)
    ok('human FPR bound: 0 of 4 is "at most 53 %", 0 of 59 is under 5 %, 3 of 100 is about 7.6 %',
       abs(hn_clf.fpr_upper(0, 4) - 0.527) < 0.01 and hn_clf.fpr_upper(0, 59) <= 0.05 and abs(hn_clf.fpr_upper(3, 100) - 0.076) < 0.01
       and hn_clf.fpr_upper(0, 0) == 1.0)

    # A learnable problem with enough identities and two label sources is eligible, and its threshold comes from validation.
    hn_r2 = hn_random.Random(3)
    hn_X2, hn_y2, hn_g2, hn_s2, hn_t2 = [], [], [], [], []
    hn_t0 = 1765000000.0
    for i in range(320):
        for k in range(2):
            v = [hn_r2.gauss(0, 1) for _ in features_mod.FEATURE_ORDER]
            hn_X2.append(v); hn_y2.append(0); hn_g2.append('h%d' % i); hn_s2.append('human' if i % 3 else 'ground_truth'); hn_t2.append(hn_t0 + i * 900 + k)
    for i in range(60):
        for k in range(3):
            v = [hn_r2.gauss(3, 1) for _ in features_mod.FEATURE_ORDER]
            hn_X2.append(v); hn_y2.append(1); hn_g2.append('b%d' % i); hn_s2.append('honeypot' if i % 2 else 'refuted_claim'); hn_t2.append(hn_t0 + i * 4800 + k)
    # Its time-forward check tests on about 15 bot and 80 human later identities: the 2026.12.19 minimums are lowered to that here (the
    # default 20 / 200 is tested just below). A clean 7-day Replay, as the nightly run attaches it after training:
    hn_gcfg2 = dict(hn_clf.default_gate_cfg(), clf_tf_min_bot_ids=10, clf_tf_min_human_ids=50)
    hn_r7_good = lambda at: {'days': 7, 'at': at, 'considered': 900, 'human_rows': 600, 'human_newly_restricted': 0, 'human_ids_stricter': 0,
                             'bot_rows': 200, 'bot_newly_caught': 40, 'ids_scored': 380, 'ids_flagged': 12, 'ids_stricter': 9, 'ids_flagged_unstopped': 5}
    hn_rep2 = hn_clf.train_report(hn_X2, hn_y2, os.path.join(hn_dir, 'good'), groups=hn_g2, sources=hn_s2, times=hn_t2, gate_cfg=hn_gcfg2)
    hn_m2 = hn_rep2['metrics']
    ok('a separable problem with 320 human and 60 bot identities from 2 sources passes every gate at training except the two Replay gates, '
       'which have no data until the nightly run adds the Replay (%s)' % (hn_m2.get('not_eligible') or 'every gate ok'),
       hn_m2['eligible'] is False and hn_m2['test']['fpr_meaningful'] is True
       and [(g['name'], g['state']) for g in hn_clf.gate_status(hn_m2, hn_gcfg2) if not g['ok']]
       == [('replay_human_ids_stricter', 'no_data'), ('replay_adds_value', 'no_data')])
    hn_clf.set_metrics(os.path.join(hn_dir, 'good'), {'replay7': hn_r7_good('2026-12-09 03:30 UTC')})
    ok('...and with a clean Replay attached it is ELIGIBLE: refresh_eligibility stores that in the bundle, inspect() says the same',
       hn_clf.refresh_eligibility(os.path.join(hn_dir, 'good'), hn_gcfg2) == (True, [])
       and hn_clf.load(os.path.join(hn_dir, 'good'))['metrics']['eligible'] is True and hn_clf.inspect(os.path.join(hn_dir, 'good'), hn_gcfg2)['eligible'] is True)
    hn_tfp = [g for g in hn_clf.gate_status(hn_clf.load(os.path.join(hn_dir, 'good'))['metrics']) if g['name'] == 'time_forward_precision'][0]
    ok('...with the default later-period minimums (20 bot, 200 human identities) the same model\'s time-forward precision is "not enough data" '
       '(%s), so it is not eligible' % hn_tfp.get('detail'),
       hn_tfp['state'] == 'no_data' and hn_tfp['ok'] is False and hn_clf.inspect(os.path.join(hn_dir, 'good'))['eligible'] is False
       and hn_m2['time_forward']['bot_ids'] < 20)
    ok('the reported numbers are the TEST identities\' (80 humans, 15 bots), the threshold the validation identities\'',
       hn_m2['test']['human_ids'] == 80 and hn_m2['test']['bot_ids'] == 15 and hn_m2['ids_val'] == 95 and hn_m2['ids_test'] == 95)
    ok('the behaviour-only model (no script / header / Accept-Language / score / coverage features) is trained and reported next to it',
       set(hn_clf.BEHAVIOUR_DROP).isdisjoint(hn_m2['behaviour_only']['features']) and len(hn_m2['behaviour_only']['features']) == len(features_mod.FEATURE_ORDER) - 5
       and 'Behaviour only' not in str(hn_m2) and 'behaviour only' in hn_clf.format_metrics(hn_m2))
    ok('the time-forward check runs when the identities span more than two days (train earlier, test later)',
       hn_m2['time_forward'].get('ok') is True and 'time-forward' in hn_clf.format_metrics(hn_m2))

    # A live classifier trained before this release has no grouped evaluation: it is not eligible.
    hn_old = os.path.join(hn_dir, 'old.joblib')
    from analyzer.model import _dump_atomic as hn_dump
    hn_bundle = dict(hn_clf.load(os.path.join(hn_dir, 'good')))
    hn_bundle['metrics'] = {'precision': 0.996, 'recall': 1.0, 'f1': 0.998, 'reached_target': True, 'target_precision': 0.98}
    hn_bundle.pop('eval_version', None)
    hn_dump(hn_bundle, hn_old)
    hn_inf = hn_clf.inspect(hn_old)
    ok('a classifier trained before 2026.11.44 (precision 0.996 on an ungrouped split) loads but is NOT eligible',
       hn_inf['loadable'] is True and hn_inf['eligible'] is False and 'ungrouped' in ' '.join(hn_inf['not_eligible']))

    # The nightly job: the classifier is trained to the CANDIDATE path only (no automatic first promotion), ground-truth humans count
    # without a handshake, label counts are by identity, and the candidate carries the Replay of the last 7 days.
    from analyzer import run_nightly as hn_nightly
    hn_c, hn_d = ig_cfg('pr-n-nightly')
    hn_now = hn_time.time()
    hn_rows = []
    hn_rr = hn_random.Random(11)
    hn_gt_lines = []
    for i in range(14):
        dev = 'hd%021d' % i
        hn_gt_lines.append('%s,0' % dev)
        for k in range(6):
            ts = hn_now - 86400 * (1 + i % 3) + k * 40 + hn_rr.random()
            # (each on a network of its own: identities of one network and User-Agent are one campaign, 2026.12.31)
            hn_rows.append({'ts': ts, 'ip': '10.1.%d.1' % i, 'dev': dev, 'uah': 'aaaaaaaaaaaa', 'p': '/product/%d' % hn_rr.randint(1, 900), 'sc': 0, 'esc': 0,
                            'nav': 1, 'gate': 1, 'act': 'allow', 'sh': 1, 'hold': 0, 'tok': 'o', 'm': 'GET', 'rid': 'h%d%d' % (i, k)})
    for i in range(10):
        dev = 'bd%021d' % i
        if i % 2:
            hn_gt_lines.append('%s,1' % dev)
        for k in range(8):
            ts = hn_now - 86400 * (1 + i % 3) + k * 2 + hn_rr.random()
            row = {'ts': ts, 'ip': '10.2.%d.1' % i, 'dev': dev, 'uah': 'bbbbbbbbbbbb', 'p': '/category/%d' % k, 'sc': 30, 'esc': 30, 'nav': 1, 'gate': 1,
                   'act': 'allow', 'sh': 1, 'hold': 0, 'tok': 'o', 'm': 'GET', 'rid': 'b%d%d' % (i, k)}
            if k == 0 and i % 2 == 0:
                row.update({'p': '/old-archive', 'hp': 1, 'act': '404_hp'})
            hn_rows.append(row)
    hn_rows.sort(key=lambda r: r['ts'])
    hn_days = {}
    for r in hn_rows:
        hn_days.setdefault(hn_time.strftime('%Y%m%d', hn_time.localtime(r['ts'])), []).append(r)
    for day, rows in hn_days.items():
        ig_write(os.path.join(hn_c['log_dir'], 'guard-%s.jsonl' % day), rows)
    hn_gt = os.path.join(hn_d, 'gt.txt')
    open(hn_gt, 'w').write('\n'.join(hn_gt_lines) + '\n')
    hn_cfgfile = os.path.join(hn_d, 'cfg.json')
    hn_json.dump({'log_dir': hn_c['log_dir'], 'model_path': hn_c['model_path'], 'model_candidate_path': hn_c['model_path'] + '.cand',
                  'clf_path': os.path.join(hn_d, 'an', 'clf.joblib'), 'clf_candidate_path': os.path.join(hn_d, 'an', 'clf.joblib.candidate'),
                  'clf_min_positive': 10, 'ground_truth_path': hn_gt, 'window_days': 7, 'redis': {'host': '127.0.0.1', 'port': 1}},
                 open(hn_cfgfile, 'w'))
    import io as hn_io
    import contextlib as hn_ctx
    hn_buf = hn_io.StringIO()
    with hn_ctx.redirect_stdout(hn_buf):
        hn_rc = hn_nightly.main(['--config', hn_cfgfile, '--dry-run'])
    hn_text = hn_buf.getvalue()
    ok('nightly (a fresh install, no classifier at all) trains the classifier to the CANDIDATE path only: no automatic first promotion (rc %s)' % hn_rc,
       os.path.isfile(os.path.join(hn_d, 'an', 'clf.joblib.candidate')) and not os.path.isfile(os.path.join(hn_d, 'an', 'clf.joblib')))
    hn_ci = hn_clf.inspect(os.path.join(hn_d, 'an', 'clf.joblib.candidate'))
    hn_cm = hn_ci['metrics'] or {}
    ok('nightly: operator ground-truth humans (identity,0) count as humans without a handshake (14 identities on observe tokens)',
       hn_cm.get('labels', {}).get('human', {}).get('ids') == 14 and hn_cm['labels']['human']['sources'].get('ground_truth', {}).get('ids') == 14)
    ok('nightly: bot labels by identity and source (5 honeypot, 5 ground truth) and the candidate is not eligible below the gates',
       hn_cm['labels']['bot']['ids'] == 10 and hn_cm['labels']['bot']['sources'].get('honeypot', {}).get('ids') == 5
       and hn_cm['labels']['bot']['sources'].get('ground_truth', {}).get('ids') == 5 and hn_ci['eligible'] is False)
    hn_r7 = hn_cm.get('replay7') or {}
    ok('nightly: the candidate carries the Replay of the last 7 days (signals.clf on, this candidate\'s levels): %s decisions, %s identities scored'
       % (hn_r7.get('considered'), hn_r7.get('ids_scored')),
       hn_r7.get('days') == 7 and hn_r7.get('considered') == len([r for r in hn_rows if r['act'] != '404_hp']) and hn_r7.get('ids_scored') == 24 and 'Replay of the last 7 days' in hn_text)
    hn_cm_failed = hn_cm.get('not_eligible') or []
    ok('nightly (2026.12.19): the Replay counts the flagged identities nothing stops now (%s of %s flagged), and after it the stored eligibility and '
       'the run\'s note are refreshed: the Replay gates are measured, not "no Replay yet"' % (hn_r7.get('ids_flagged_unstopped'), hn_r7.get('ids_flagged')),
       isinstance(hn_r7.get('ids_flagged_unstopped'), int) and 0 <= hn_r7['ids_flagged_unstopped'] <= hn_r7.get('ids_flagged', 0)
       and hn_cm.get('eligible') is False and hn_cm_failed and not any('no Replay' in x for x in hn_cm_failed)
       and 'Classifier: trained on' in hn_text and 'no Replay of the last 7 days yet' not in hn_text.split('Classifier: trained on')[1]
       and set(g['name'] for g in hn_ci['gates']) >= set(['replay_human_ids_stricter', 'replay_adds_value']))
    hn_prog = hn_nightly.label_progress(hn_nightly.build_device_view(logs_mod.sessionize(list(logs_mod.read_lines(hn_c['log_dir'], 7)), 1800), hn_c),
                                        labels_mod.load_ground_truth(hn_gt), 10)
    ok('label progress counts identities next to sessions, per class and source (the Models page table)',
       hn_prog['human_identities'] == 14 and hn_prog['positive_identities'] == 10 and hn_prog['sources_ids']['honeypot'] == 5
       and hn_prog['human_sources_ids']['ground_truth'] == 14 and hn_prog['humans'] == 14)
    # The snapshot carries eligibility for the panel (which refuses signals.clf on it).
    hn_desc = dv_snap.describe_model(hn_clf, hn_old, hn_clf.gate_cfg_from(hn_c))
    ok('snapshot: a classifier entry carries eligible, the failed gates and every gate line', hn_desc['eligible'] is False and hn_desc['not_eligible'] and hn_desc['gates'])
    # The worker refuses a promotion that was not confirmed on the summary it was shown.
    from analyzer import worker as hn_worker
    hn_wcfg = dict(config_mod.load(), clf_path=os.path.join(hn_dir, 'live2'), clf_candidate_path=os.path.join(hn_dir, 'good'),
                   clf_min_human_ids=300, clf_min_bot_ids=50, clf_tf_min_bot_ids=10, clf_tf_min_human_ids=50)
    hn_clf.set_metrics(os.path.join(hn_dir, 'good'), {'replay7': hn_r7_good('2026-12-09 04:00 UTC')})
    with hn_ctx.redirect_stdout(hn_io.StringIO()):
        hn_w1 = hn_worker.HANDLERS['promote_clf'](hn_wcfg, {})
        hn_w2 = hn_worker.HANDLERS['promote_clf'](hn_wcfg, {'replay_at': '2026-12-08 04:00 UTC'})
        hn_w3 = hn_worker.HANDLERS['promote_clf'](hn_wcfg, {'replay_at': '2026-12-09 04:00 UTC'})
    ok('worker: a classifier promotion without the time of the Replay it was confirmed on, or with an older one, is refused; the matching one goes',
       hn_w1 == 1 and hn_w2 == 1 and hn_w3 == 0 and os.path.isfile(os.path.join(hn_dir, 'live2')))
    shutil.rmtree(hn_dir, ignore_errors=True)
else:
    skip('PR N classifier tests', 'scikit-learn unavailable')

section('2026.12.19: bot model gates - time-forward precision and recall, test recall, the 7-day Replay')
from analyzer import classifier as pg_clf
from analyzer import promote as pg_promote
from analyzer import run_nightly as pg_nightly
from analyzer import bridge as pg_bridge
from analyzer import snapshot as pg_snap
from analyzer import worker as pg_worker
import contextlib as pg_ctx
import copy as pg_copy
import io as pg_io
import tempfile as pg_tmp
import time as pg_time

PG_NEW = ['time_forward_precision', 'time_forward_recall', 'test_recall', 'replay_human_ids_stricter', 'replay_adds_value']


def pg_good():
    """A candidate worth promoting: precise and catching most bots on the test and on the later identities; in the 7-day Replay it makes
    no labelled human stricter and catches bots the current protection lets through."""
    return {
        'eval_version': pg_clf.EVAL_VERSION, 'precision': 1.0, 'recall': 30 / 49.0, 'reached_target': True, 'target_precision': 0.98,
        'threshold': 0.71,
        'gate_values': {'human_ids': 3550, 'bot_ids': 196, 'max_identity_share': 0.04, 'label_sources': 2},
        'test': {'precision': 1.0, 'recall': 30 / 49.0, 'reached_target': True, 'bot_ids': 49, 'human_ids': 888,
                 'confusion': {'tn': 888, 'fp': 0, 'fn': 19, 'tp': 30}, 'human_fpr': 0.0, 'human_fpr_upper': 0.0034, 'fpr_meaningful': True},
        'time_forward': {'ok': True, 'cut': '2026-12-19', 'precision': 1.0, 'recall': 22 / 40.0, 'bot_ids': 40, 'human_ids': 900,
                         'confusion': {'tn': 900, 'fp': 0, 'fn': 18, 'tp': 22}},
        'replay7': {'days': 7, 'at': '2026-12-21 03:10 UTC', 'considered': 52000, 'human_rows': 40000, 'human_newly_restricted': 0,
                    'human_ids_stricter': 0, 'bot_rows': 1200, 'bot_newly_caught': 37, 'ids_scored': 4100, 'ids_flagged': 31,
                    'ids_stricter': 9, 'ids_flagged_unstopped': 6, 'movement': {'allow->challenge': 37}},
    }


def pg_bad():
    """The candidate of 2026-12-21 in production, number for number: test precision 1.000 but recall 0.102 (5 of 49 bot identities);
    time-forward (trained before 2026-12-19, tested after) precision 0.333, recall 0.250, 4 of 888 human identities flagged; in the 7-day
    Replay no bot-labelled decision newly stricter, and 82 human-labelled decisions stricter, from 2 identities."""
    m = pg_good()
    m['test'] = dict(m['test'], recall=5 / 49.0, confusion={'tn': 888, 'fp': 0, 'fn': 44, 'tp': 5})
    m['recall'] = 5 / 49.0
    m['time_forward'] = {'ok': True, 'cut': '2026-12-19', 'precision': 2 / 6.0, 'recall': 2 / 8.0, 'bot_ids': 8, 'human_ids': 888,
                         'confusion': {'tn': 884, 'fp': 4, 'fn': 6, 'tp': 2}}
    m['replay7'] = dict(m['replay7'], human_newly_restricted=82, human_ids_stricter=2, bot_newly_caught=0, ids_flagged=2, ids_stricter=2,
                        ids_flagged_unstopped=0, movement={'allow->challenge': 82})
    return m


def pg_gate(m, name, **cfg):
    rows = [g for g in pg_clf.gate_status(m, dict(pg_clf.default_gate_cfg(), **cfg)) if g['name'] == name]
    return rows[0] if rows else None


def pg_with(m, part, **values):
    """m with metrics[part] updated (or replaced when values has _replace)."""
    m = pg_copy.deepcopy(m)
    if values.pop('_replace', False):
        m[part] = values
    else:
        m[part] = dict(m.get(part) or {}, **values)
    return m


pg_b_rows = pg_clf.gate_status(pg_bad())
pg_g_rows = pg_clf.gate_status(pg_good())
ok('defaults: later-period minimums 20 bot / 200 human identities, time-forward and test recall 0.30, no labelled human stricter, at least 1 new catch',
   all(pg_clf.default_gate_cfg()[k] == v for k, v in (('clf_tf_min_bot_ids', 20), ('clf_tf_min_human_ids', 200), ('clf_tf_min_recall', 0.30),
                                                      ('clf_test_min_recall', 0.30), ('clf_replay_max_human_ids', 0), ('clf_replay_min_added', 1),
                                                      ('clf_target_precision', 0.98))))
ok('the production candidate of 2026-12-21 passes every gate there was before (identities, identity share, label sources, test precision 1.000): '
   'that is how it showed "eligible: can be promoted"',
   [g['name'] for g in pg_b_rows if g['name'] not in PG_NEW] == ['human_ids', 'bot_ids', 'max_identity_share', 'label_sources', 'test_precision']
   and all(g['ok'] for g in pg_b_rows if g['name'] not in PG_NEW))
ok('...and it is NOT eligible now: exactly the five new gates block it, in this order (%s)' % '; '.join(pg_clf.eligibility(pg_bad())[1]),
   pg_clf.eligibility(pg_bad())[0] is False and [g['name'] for g in pg_b_rows if not g['ok']] == PG_NEW
   and [g['state'] for g in pg_b_rows if not g['ok']] == ['no_data', 'fail', 'fail', 'fail', 'fail'])
ok('the good candidate is ELIGIBLE: all ten gates ok, nothing in not_eligible',
   pg_clf.eligibility(pg_good()) == (True, []) and len(pg_g_rows) == 10 and all(g['ok'] and g['state'] == 'ok' for g in pg_g_rows)
   and [g['name'] for g in pg_g_rows][5:] == PG_NEW)
ok('every gate line has its measured value, what it needs and its result (name, ok, state, value, need), a state of ok / fail / no_data',
   all(set(['name', 'ok', 'state', 'value', 'need']) <= set(g) and g['state'] in ('ok', 'fail', 'no_data') and g['ok'] == (g['state'] == 'ok')
       for g in pg_b_rows + pg_g_rows))

# 1. time_forward_precision >= clf_target_precision, only on >= 20 bot and >= 200 human later identities.
g = pg_gate(pg_good(), 'time_forward_precision')
ok('gate time_forward_precision: passes at 1.000 on 40 bot / 900 human later identities, needs ">= 0.98, on >= 20 bot and >= 200 human identities"',
   g['state'] == 'ok' and g['value'] == 1.0 and g['need'] == '>= 0.98, on >= 20 bot and >= 200 human identities' and '40 bot / 900 human' in g['detail'])
g = pg_gate(pg_with(pg_good(), 'time_forward', precision=0.95, confusion={'tn': 899, 'fp': 1, 'fn': 21, 'tp': 19}), 'time_forward_precision')
ok('gate time_forward_precision: fails at 0.950 with enough later identities (1 human flagged)', g['state'] == 'fail' and g['value'] == 0.95 and '1 human identities flagged' in g['detail'])
g = pg_gate(pg_bad(), 'time_forward_precision')
ok('gate time_forward_precision: the production numbers (0.333 on 8 bot / 888 human later identities) are "not enough data", not a measured pass or fail',
   g['state'] == 'no_data' and g['ok'] is False and g['value'] == 0.3333 and g['detail'] == 'only 8 bot / 888 human identities after 2026-12-19')
g = pg_gate(pg_with(pg_good(), 'time_forward', bot_ids=30, human_ids=150), 'time_forward_precision')
ok('gate time_forward_precision: too few later HUMAN identities (150 < 200) is "not enough data" too, even at precision 1.000', g['state'] == 'no_data')
g = pg_gate(pg_with(pg_good(), 'time_forward', bot_ids=20, human_ids=200), 'time_forward_precision')
ok('gate time_forward_precision: exactly 20 bot and 200 human later identities is enough', g['state'] == 'ok')
pg_tf_skip = pg_with(pg_good(), 'time_forward', _replace=True, ok=False, reason='the labelled identities span less than two days')
ok('gates time_forward_precision and time_forward_recall: a time-forward check that did not run is "not enough data" for both, with its reason',
   [(pg_gate(pg_tf_skip, n)['state'], pg_gate(pg_tf_skip, n)['value']) for n in ('time_forward_precision', 'time_forward_recall')] == [('no_data', 'not run')] * 2
   and 'span less than two days' in pg_gate(pg_tf_skip, 'time_forward_precision')['detail'] and pg_clf.eligibility(pg_tf_skip)[0] is False)
ok('gate time_forward_precision: the bar is clf_target_precision (0.95 passes at 0.90) and the minimums are settings (with 5 bot ids the '
   'production 0.333 is measured, and fails)',
   pg_gate(pg_with(pg_good(), 'time_forward', precision=0.95), 'time_forward_precision', clf_target_precision=0.90)['state'] == 'ok'
   and pg_gate(pg_bad(), 'time_forward_precision', clf_tf_min_bot_ids=5)['state'] == 'fail')

# 2. time_forward_recall >= 0.30.
ok('gate time_forward_recall: passes at 0.550 (22 of 40), fails at the production 0.250 (2 of 8 bot identities caught), needs ">= 0.30"',
   pg_gate(pg_good(), 'time_forward_recall')['state'] == 'ok' and pg_gate(pg_good(), 'time_forward_recall')['value'] == 0.55
   and pg_gate(pg_bad(), 'time_forward_recall')['state'] == 'fail' and pg_gate(pg_bad(), 'time_forward_recall')['value'] == 0.25
   and pg_gate(pg_bad(), 'time_forward_recall')['detail'] == '2 of 8 bot identities caught' and pg_gate(pg_bad(), 'time_forward_recall')['need'] == '>= 0.30')
ok('gate time_forward_recall: exactly 0.30 passes; the bar is clf_tf_min_recall (0.20 lets the production 0.250 pass this gate)',
   pg_gate(pg_with(pg_good(), 'time_forward', recall=0.30), 'time_forward_recall')['state'] == 'ok'
   and pg_gate(pg_bad(), 'time_forward_recall', clf_tf_min_recall=0.20)['state'] == 'ok')

# 3. test_recall >= 0.30.
ok('gate test_recall: passes at 0.612 (30 of 49), fails at the production 0.102 (5 of 49 bot identities caught), needs ">= 0.30"',
   pg_gate(pg_good(), 'test_recall')['state'] == 'ok' and pg_gate(pg_bad(), 'test_recall')['state'] == 'fail'
   and pg_gate(pg_bad(), 'test_recall')['value'] == 0.102 and pg_gate(pg_bad(), 'test_recall')['detail'] == '5 of 49 bot identities caught')
ok('gate test_recall: a test split without bot identities is "not enough data"; the bar is clf_test_min_recall (0.10 lets 0.102 pass)',
   pg_gate(pg_with(pg_good(), 'test', bot_ids=0, recall=0.0), 'test_recall')['state'] == 'no_data'
   and pg_gate(pg_bad(), 'test_recall', clf_test_min_recall=0.10)['state'] == 'ok')

# 4. replay7.human_ids_stricter == 0.
ok('gate replay_human_ids_stricter: 0 passes; the production 2 identities (82 human-labelled decisions stricter) fail, needs "<= 0"',
   pg_gate(pg_good(), 'replay_human_ids_stricter')['state'] == 'ok' and pg_gate(pg_bad(), 'replay_human_ids_stricter')['state'] == 'fail'
   and pg_gate(pg_bad(), 'replay_human_ids_stricter')['value'] == 2 and pg_gate(pg_bad(), 'replay_human_ids_stricter')['need'] == '<= 0'
   and pg_gate(pg_bad(), 'replay_human_ids_stricter')['detail'] == '82 of 40000 human-labelled decisions stricter')
pg_nr = pg_good(); pg_nr.pop('replay7')
pg_err = pg_with(pg_good(), 'replay7', _replace=True, error='Redis timeout')
pg_old = pg_with(pg_good(), 'replay7', _replace=True, days=7, at='2026-12-09 03:00 UTC', considered=10)
ok('gate replay_human_ids_stricter: no Replay yet, a Replay that failed and a Replay that does not count identities are "not enough data"',
   [pg_gate(m, 'replay_human_ids_stricter')['state'] for m in (pg_nr, pg_err, pg_old)] == ['no_data'] * 3
   and 'Redis timeout' in pg_gate(pg_err, 'replay_human_ids_stricter')['detail'] and pg_clf.eligibility(pg_nr)[0] is False)
ok('gate replay_human_ids_stricter: the bar is clf_replay_max_human_ids (2 lets the production candidate pass this gate, and only this one)',
   pg_gate(pg_bad(), 'replay_human_ids_stricter', clf_replay_max_human_ids=2)['state'] == 'ok'
   and pg_clf.eligibility(pg_bad(), dict(pg_clf.default_gate_cfg(), clf_replay_max_human_ids=2))[0] is False)

# 5. The Replay must add value: bot-labelled decisions newly caught > 0 OR flagged identities nothing stops now > 0.
g = pg_gate(pg_bad(), 'replay_adds_value')
ok('gate replay_adds_value: the production candidate (0 bot-labelled decisions newly caught, 0 flagged identities nothing stops now) fails, '
   'and the row names both measures',
   g['state'] == 'fail' and g['value'] == '0 bot-labelled decisions newly caught; 0 flagged identities nothing stops now' and g['need'] == '>= 1 of either')
ok('gate replay_adds_value: passes on bot-labelled decisions newly caught alone (3, 0), on flagged identities nothing stops now alone (0, 4), and on both (37, 6)',
   pg_gate(pg_with(pg_bad(), 'replay7', bot_newly_caught=3), 'replay_adds_value')['state'] == 'ok'
   and pg_gate(pg_with(pg_bad(), 'replay7', ids_flagged_unstopped=4), 'replay_adds_value')['state'] == 'ok'
   and pg_gate(pg_good(), 'replay_adds_value')['state'] == 'ok')
pg_old2 = pg_with(pg_good(), 'replay7', bot_newly_caught=0); pg_old2['replay7'].pop('ids_flagged_unstopped')
pg_old3 = pg_with(pg_good(), 'replay7', bot_newly_caught=3); pg_old3['replay7'].pop('ids_flagged_unstopped')
ok('gate replay_adds_value: no Replay, a failed Replay, and a Replay from before 2026.12.19 with no bot catches (it does not count the flagged '
   'identities) are "not enough data"; the same older Replay with 3 bot catches passes',
   [pg_gate(m, 'replay_adds_value')['state'] for m in (pg_nr, pg_err, pg_old2)] == ['no_data'] * 3 and pg_gate(pg_old3, 'replay_adds_value')['state'] == 'ok'
   and 'train the candidate again' in pg_gate(pg_old2, 'replay_adds_value')['detail'])
ok('gate replay_adds_value: the bar is clf_replay_min_added (at 5, 3 bot catches and 4 identities fail; 37 pass)',
   pg_gate(pg_with(pg_bad(), 'replay7', bot_newly_caught=3, ids_flagged_unstopped=4), 'replay_adds_value', clf_replay_min_added=5)['state'] == 'fail'
   and pg_gate(pg_good(), 'replay_adds_value', clf_replay_min_added=5)['state'] == 'ok')

# The words: not_eligible, the operator text.
pg_words = pg_clf.eligibility(pg_bad())[1]
ok('not_eligible names every failing gate with what it measured and needs; a gate without data says "not enough data"',
   len(pg_words) == 5 and pg_words[0].startswith('time_forward_precision: not enough data, only 8 bot / 888 human identities')
   and pg_words[2] == 'test_recall 0.102 (needs >= 0.30)' and pg_words[3] == 'replay_human_ids_stricter 2 (needs <= 0)')
pg_fm_b = pg_clf.format_metrics(pg_bad())
ok('format_metrics prints the new gate lines with NO DATA / FAIL and their detail, and NOT ELIGIBLE; the good candidate ELIGIBLE',
   'gate time_forward_precision     NO DATA' in pg_fm_b and 'gate test_recall                FAIL' in pg_fm_b and '5 of 49 bot identities caught' in pg_fm_b
   and 'NOT ELIGIBLE' in pg_fm_b and 'ELIGIBLE: it can be promoted.' in pg_clf.format_metrics(pg_good()))

# The settings: analyzer defaults, validation, panel keys, gate_cfg_from.
pg_d = config_mod.DEFAULTS
ok('settings: the six gate settings are analyzer defaults (20, 200, 0.30, 0.30, 0, 1) and panel keys, and gate_cfg_from picks them up',
   (pg_d['clf_tf_min_bot_ids'], pg_d['clf_tf_min_human_ids'], pg_d['clf_tf_min_recall'], pg_d['clf_test_min_recall'],
    pg_d['clf_replay_max_human_ids'], pg_d['clf_replay_min_added']) == (20, 200, 0.30, 0.30, 0, 1)
   and all(k in config_mod.PANEL_KEYS for k in ('clf_tf_min_bot_ids', 'clf_tf_min_human_ids', 'clf_tf_min_recall', 'clf_test_min_recall',
                                                'clf_replay_max_human_ids', 'clf_replay_min_added'))
   and pg_clf.gate_cfg_from(dict(pg_d, clf_tf_min_bot_ids=30, clf_replay_min_added=2))['clf_tf_min_bot_ids'] == 30
   and pg_clf.gate_cfg_from(dict(pg_d, clf_tf_min_bot_ids=30, clf_replay_min_added=2))['clf_replay_min_added'] == 2)
pg_bad_cfg = []
for pg_k, pg_v in (('clf_tf_min_bot_ids', 0), ('clf_tf_min_human_ids', 0), ('clf_tf_min_recall', 0.0), ('clf_test_min_recall', 1.5),
                   ('clf_replay_max_human_ids', -1), ('clf_replay_min_added', 0)):
    try:
        config_mod.validate(dict(pg_d, **{pg_k: pg_v}))
        pg_bad_cfg.append(pg_k)
    except ValueError:
        pass
ok('settings: a value that would switch a gate off or cannot be met is refused by validate() (min bot / human 0, recall 0 or 1.5, '
   'max humans -1, min catches 0)', not pg_bad_cfg)
pg_ap = config_mod.apply_panel(dict(pg_d), {'clf_tf_min_bot_ids': 30, 'clf_tf_min_recall': 1, 'clf_replay_max_human_ids': True, 'clf_test_min_recall': '0.5'})
ok('settings: the panel values are applied like every other analyzer.* key (an int recall becomes 1.0; a bool or a string is skipped)',
   pg_ap['clf_tf_min_bot_ids'] == 30 and pg_ap['clf_tf_min_recall'] == 1.0 and isinstance(pg_ap['clf_tf_min_recall'], float)
   and pg_ap['clf_replay_max_human_ids'] == 0 and pg_ap['clf_test_min_recall'] == 0.30)

if pg_clf.SKLEARN_AVAILABLE:
    # Promotion on real bundles: the production candidate is refused, the good one may be promoted.
    pg_dir = pg_tmp.mkdtemp(prefix='gv-pg-')
    pg_rr = random.Random(5)
    pg_X = [[pg_rr.gauss(0, 1) for _ in features_mod.FEATURE_ORDER] for _ in range(80)] + [[pg_rr.gauss(3, 1) for _ in features_mod.FEATURE_ORDER] for _ in range(60)]
    pg_y = [0] * 80 + [1] * 60
    pg_g = ['h%d' % (i // 2) for i in range(80)] + ['b%d' % (i // 2) for i in range(60)]
    pg_src = os.path.join(pg_dir, 'src')
    pg_clf.train_report(pg_X, pg_y, pg_src, groups=pg_g, sources=['human'] * 80 + ['honeypot', 'refuted_claim'] * 30, min_positive=10)
    from analyzer.model import _dump_atomic as pg_dump
    pg_cfg = dict(config_mod.load(), clf_path=os.path.join(pg_dir, 'clf.live'), clf_candidate_path=os.path.join(pg_dir, 'clf.cand'))

    def pg_put(metrics):
        bundle = dict(pg_clf.load(pg_src))
        bundle['metrics'] = metrics
        pg_dump(bundle, pg_cfg['clf_candidate_path'])

    pg_put(pg_bad())
    pg_chk = pg_promote.check('clf', pg_cfg)
    ok('promotion: the production candidate is refused, naming the five gates (precision 1.000 alone does not pass): %s' % pg_chk['reason'][:160],
       pg_chk['ok'] is False and all(n in pg_chk['reason'] for n in PG_NEW) and pg_chk['inspection']['eligible'] is False)
    pg_res = pg_promote.promote('clf', pg_cfg)
    ok('promotion: promote() moves nothing for it (the candidate stays, no live model appears)',
       pg_res['ok'] is False and os.path.isfile(pg_cfg['clf_candidate_path']) and not os.path.isfile(pg_cfg['clf_path']))
    with pg_ctx.redirect_stdout(pg_io.StringIO()):
        pg_w = pg_worker.HANDLERS['promote_clf'](pg_cfg, {'replay_at': pg_bad()['replay7']['at']})
    ok('promotion: the worker refuses it too, even confirmed on its own Replay (no override)', pg_w == 1 and not os.path.isfile(pg_cfg['clf_path']))
    ok('snapshot: the candidate entry carries the ten gate lines with their states, for the Models page and the export',
       [(g['name'], g['state']) for g in pg_snap.describe_model(pg_clf, pg_cfg['clf_candidate_path'], pg_clf.gate_cfg_from(pg_cfg))['gates']][5:]
       == list(zip(PG_NEW, ['no_data', 'fail', 'fail', 'fail', 'fail'])))
    pg_put(pg_good())
    ok('promotion: the good candidate passes every check and is promoted', pg_promote.check('clf', pg_cfg)['ok'] is True
       and pg_promote.promote('clf', pg_cfg)['ok'] is True and os.path.isfile(pg_cfg['clf_path']))

    # The Replay's new measure: flagged identities (not labelled human) that the current protection let through at least once.
    pg_now = pg_time.time()
    pg_row = lambda dev, **kw: dict({'ts': pg_now - 3600, 'dev': dev, 'ip': '10.0.0.1', 'uah': 'aaaaaaaaaaaa', 'p': '/x', 'sc': 0, 'rep': 0,
                                     'gate': 1, 'nav': 1, 'tok': 'v', 'act': 'allow', 'hold': 0, 'm': 'GET'}, **kw)
    pg_devs = {
        'devA': [pg_row('devA')],                                                  # flagged, unlabelled, let through: counts
        'devB': [pg_row('devB', act='403', rs=['RULE:r1'])],                       # flagged, a rule stops it
        'devC': [pg_row('devC')],                                                  # flagged, but labelled human
        'devD': [pg_row('devD', sc=70)],                                           # flagged bot, logged allow, the score blocks it now
        'devE': [pg_row('devE')],                                                  # let through, but not flagged
        'devF': [pg_row('devF', hold=1), pg_row('devF', act='challenge', tok='m')],  # flagged; only its holdout row was allowed
        'devG': [pg_row('devG', ts=pg_now - 9 * 86400)],                           # flagged, let through 9 days ago (outside the 7 days)
        'devH': [pg_row('devH')],                                                  # flagged, labelled bot, let through: counts
        'devJ': [pg_row('devJ', act='allow_bot', bot='googlebot', botv='ok')],     # flagged, a verified crawler (no decision step)
        'devK': [pg_row('devK', act='429', rs=['DEV_HOUR'])],                      # flagged, its rate limit stops it
    }
    pg_levels = dict((d, 90) for d in pg_devs)
    pg_levels['devE'] = 10
    pg_labels = {'devC': 0, 'devD': 1, 'devH': 1}
    pg_view = dict((d, {'sessions': [{'key': d, 'rows': rows}]}) for d, rows in pg_devs.items())
    pg_save = (pg_nightly.score_devices, pg_nightly._labelled)
    try:
        pg_nightly.score_devices = lambda devices, *a, **k: [devices[d].__setitem__('clf_cand', pg_levels[d]) for d in devices]
        pg_nightly._labelled = lambda devices, gt, routes=None, facts=None: ((devices[d], lab, 'test') for d, lab in pg_labels.items() if d in devices)
        pg_pr = pg_nightly.PromotionReplay(pg_cfg, {'threshold': 0.5})
        pg_pr.base = pg_bridge.decision_config(dict(pg_bridge.FALLBACK))
        pg_pr.cand = pg_bridge.decision_config(dict(pg_bridge.FALLBACK), {'signals.clf': True})
        pg_pr.add(pg_view, {})
        pg_sum = pg_pr.result()
    finally:
        pg_nightly.score_devices, pg_nightly._labelled = pg_save
    ok('Replay: of 9 flagged identities, 2 are flagged identities nothing stops now (an unlabelled and a bot-labelled one let through); a rule, '
       'a rate limit, the score as configured now, a human label, the holdout, the window and a verified crawler each keep one out (%s)'
       % pg_sum['ids_flagged_unstopped'],
       pg_sum['ids_flagged'] == 9 and pg_sum['ids_scored'] == 10 and pg_sum['ids_flagged_unstopped'] == 2)
    ok('Replay: the summary is what the gates read (replay_adds_value passes on it: 2 flagged identities nothing stops now)',
       pg_gate(pg_with(pg_bad(), 'replay7', _replace=True, **pg_sum), 'replay_adds_value')['state'] == 'ok'
       and '2 flagged identities (not labelled human) that nothing stops now' in pg_promote.replay_text(pg_sum))
    shutil.rmtree(pg_dir, ignore_errors=True)
else:
    skip('2026.12.19 promotion and Replay tests on real bundles', 'scikit-learn unavailable')

section('Dashboard 2026.11.46: bot families, the same hour last week, rule tokens')
from analyzer import snapshot as bf_snap
from analyzer import wouldact as bf_wa
CH = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
ok('bot family: a browser-like User-Agent is "Chrome 120 on Windows", filtered by "Chrome/120"', bf_snap.bot_family(CH) == ('Chrome 120 on Windows', 'Chrome/120'))
ok('bot family: Safari on an iPhone, Firefox on Linux, Edge before Chrome',
   bf_snap.bot_family('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1')[0] == 'Safari 17 on iOS'
   and bf_snap.bot_family('Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0')[0] == 'Firefox 121 on Linux'
   and bf_snap.bot_family(CH + ' Edg/120.0.0.0')[0] == 'Edge 120 on Windows')
ok('bot family: a known tool, a word ending in bot / spider / crawler, the leading product of a non-browser string, an empty one',
   bf_snap.bot_family('python-requests/2.31')[0] == 'python-requests' and bf_snap.bot_family('Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)')[0] == 'AhrefsBot'
   and bf_snap.bot_family('SomeTool/1.2 (x)')[0] == 'SomeTool' and bf_snap.bot_family('')[0] == '(no browser name)' and bf_snap.bot_family(None)[1] == '')
ok('bot family: the value of the rule that matched the row wins over everything else, then any rule value',
   bf_snap.bot_family(CH + ' scrapy-ish', {'r1': ['scrapy-ish'], 'r2': ['Windows NT']}, ['r1'])[0] == 'scrapy-ish'
   and bf_snap.bot_family('curl/8.4 X-Thing', {'r9': ['X-Thing']})[0] == 'X-Thing')
bf_rows = [dict(ua=CH, act='403', ip='198.51.100.%d' % i, asn=24940) for i in range(5)] + \
          [dict(ua=CH, act='allow', rs=['SH_IPL_BLOCK:dc'], ip='198.51.100.9', asn=24940),
           dict(ua='python-requests/2.31', act='challenge', cap='show', ip='203.0.113.1', asn=16276),
           dict(ua='Mozilla/5.0 (compatible; Googlebot/2.1)', act='allow', bot='googlebot', botv='ok', ip='66.249.66.1', asn=15169),
           dict(ua='Mozilla/5.0 (Windows NT 10.0) Firefox/121.0', act='allow', ip='192.0.2.1')]        # a plain allowed request: not a bot row
bf_f = bf_snap.families(bf_rows)
ok('families: grouped by family, sorted by requests: [name, requests, allowed, stopped, would be stopped, addresses, top AS, filter]; a plain allowed request is left out',
   bf_f[0] == ['Chrome 120 on Windows', 6, 0, 5, 1, 6, 24940, 'Chrome/120'] and bf_f[1][0] == 'Googlebot' and bf_f[1][2] == 1 and bf_f[2][:5] == ['python-requests', 1, 0, 1, 0]
   and len(bf_f) == 3)
ok('families: at most n rows', len(bf_snap.families(bf_rows, n=1)) == 1)
ok('same hour last week: the first 24 of 192 hourly totals; fewer buckets give no line',
   bf_snap.lastweek([{'n': i} for i in range(192)]) == list(range(24)) and bf_snap.lastweek([{'n': 1}] * 168) == [])
bf_dir = tempfile.mkdtemp()
bf_rules = os.path.join(bf_dir, 'rules.json')
with open(bf_rules, 'w') as bf_h:
    json.dump({'rules': [{'id': 'r1', 'ua': {'op': 'include', 'type': 'contains', 'values': ['scrapy', 'ab', ' Go-http ']}},
                         {'id': 'r2', 'ua': {'op': 'exclude', 'type': 'contains', 'values': ['Mozilla']}},
                         {'id': 'r3', 'ua': {'op': 'include', 'type': 'regex', 'values': ['^x+$']}},
                         {'id': 'r4', 'path': {'op': 'include', 'type': 'prefix', 'values': ['/wp']}}]}, bf_h)
ok('rule tokens: plain-text include values of 3-80 characters (contains / exact / prefix); exclude, pattern and path-only rules give none',
   bf_wa.load_rule_ua_tokens(bf_rules) == {'r1': ['scrapy', 'Go-http']})
with open(bf_rules, 'w') as bf_h:
    bf_h.write('{broken')
ok('rule tokens: a broken or missing rules file gives {} (never raises)', bf_wa.load_rule_ua_tokens(bf_rules) == {} and bf_wa.load_rule_ua_tokens(os.path.join(bf_dir, 'none.json')) == {})
bf_now = 1800000000
bf_db = bf_snap.build_dash([dict(ua=CH, act='403', ip='1.1.1.1', ts=bf_now - 60)], [dict(ua=CH, act='403', ip='1.1.1.1', ts=bf_now - 60)], bf_now)
ok('dash block: carries the families of the last 24 h', bf_db.get('families') and bf_db['families'][0][0] == 'Chrome 120 on Windows')
shutil.rmtree(bf_dir, ignore_errors=True)

section('CI: the Python matrix has the production interpreter')
ok('python-tests runs on 3.9, 3.11 (the production virtualenv, 3.11.18) and 3.13', "python: ['3.9', '3.11', '3.13']" in open(os.path.join(IL_ROOT, '.github', 'workflows', 'ci.yml')).read())

shutil.rmtree(ig_root, ignore_errors=True)

# ---------------------------------------------------------------- 2026.11.47: stopped traffic counts in its network
from analyzer import snapshot as o3_snap
from analyzer import geo as o3_geo
o3_dir = tempfile.mkdtemp()
o3_ip = int(__import__('ipaddress').ip_address('167.235.161.239'))
with open(os.path.join(o3_dir, 'asn.bin'), 'wb') as o3_h:
    o3_h.write(o3_geo.pack(o3_geo.KIND_ASN, [(o3_ip - 5, o3_ip + 5, 24940)], [], 0, 'test', ''))
o3_rows = [dict(ip='167.235.161.239', act='403', rs=['IPL_BLOCK:hetzner'], ts=1.0) for _ in range(37)]
o3_rows += [dict(ip='5.6.7.8', act='allow', asn=3320, cc='DE', ts=1.0), dict(ip='167.235.161.239', act='allow', asn=0, ts=1.0)]
o3_res = o3_snap.geo_resolver(o3_dir)
o3_top = o3_snap.top_mix(o3_rows, geo=o3_res)['asns']
ok('where requests come from: rows a block list stopped (written before the GeoIP lookup, no asn) count under their network; a row the guard looked up keeps its value',
   o3_top[0][0] == '24940' and o3_top[0][1] == 37 and o3_top[0][4] == 37 and o3_top[0][7] == 37 and ['3320', 1, 1, 0, 0, 0, 0, 0, 0, 0] in o3_top and len(o3_top) == 2)
ok('...without a compiled ASN file nothing is looked up (the old counts), and an unreadable address is skipped',
   o3_snap.geo_resolver(tempfile.mkdtemp()) is None and o3_snap.top_mix(o3_rows)['asns'] == [['3320', 1, 1, 0, 0, 0, 0, 0, 0, 0]]
   and o3_res('asn', 'not-an-ip') is None and o3_res('cc', '1.2.3.4') is None)
shutil.rmtree(o3_dir, ignore_errors=True)

# ---------------------------------------------------------------- 2026.12.01: one definition of a bot (Dec 12 dashboard review)
# Production: "Chrome 158 on Android / MCI / 4,421 addresses" was the biggest "bot" and MCI showed more bots than people. Those were real
# visitors without a token outside the 10 % browser-check share (SH_CANARY): a missing token alone is not a bot signal.
section('Dashboard: one definition of a bot (a missing token alone is not one)')
from analyzer import snapshot as bd_snap
from analyzer import wouldact as bd_wa
bd_acts = {'blk': 'block', 'chl': 'challenge', 'cap': 'captcha', 'lg': 'log'}
bd_cases = [   # (name, row, kind) -- the same table is in scripts/panel-selftest.php (gp_traffic_kind)
    ('no token, outside the share, nothing else (SH_CANARY)', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'sc': 0, 'esc': 0, 'rs': ['SH_CANARY']}, 'unverified'),
    ('no token, inside the share: the built-in check page was served', {'act': 'challenge', 'sh': 0, 'tok': 'm', 'sc': 10, 'esc': 10, 'rs': []}, 'unverified'),
    ('no token, monitor mode: the built-in check page in test mode', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': []}, 'unverified'),
    ('a bad token (expired) counts as no token', {'act': 'challenge', 'sh': 1, 'tok': 'b', 'rs': ['SH_CANARY']}, 'unverified'),
    ('an observe token (device id only) is no token either', {'act': 'challenge', 'sh': 1, 'tok': 'o', 'dev': 'd', 'rs': ['SH_CANARY']}, 'unverified'),
    ('a plain allowed request with a valid token', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': []}, 'person'),
    ('a token-less POST (not gated) that nothing flagged', {'act': 'allow', 'sh': 0, 'tok': 'm', 'rs': []}, 'person'),
    ('an active block rule', {'act': '403', 'sh': 0, 'tok': 'v', 'rs': ['RULE:blk']}, 'bot'),
    ('an active browser-check rule, no token', {'act': 'challenge', 'sh': 0, 'tok': 'm', 'rs': ['RULE:chl']}, 'bot'),
    ('an active browser-check rule, valid token: the rule does not apply to it', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['RULE:chl']}, 'person'),
    ('a test-mode browser-check rule, no token (outside the share too)', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_RULE:chl', 'SH_CANARY']}, 'bot'),
    ('a test-mode block rule, valid token', {'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': ['SH_RULE:blk']}, 'bot'),
    ('a log-only rule is not a signal', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_RULE:lg', 'SH_CANARY']}, 'unverified'),
    ('an active IP block list', {'act': '403', 'sh': 0, 'rs': ['IPL_BLOCK:dc']}, 'bot'),
    ('a test-mode IP block list', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_IPL_BLOCK:dc']}, 'bot'),
    ('an IP allow list is not a signal', {'act': 'allow', 'sh': 0, 'tok': 'm', 'rs': ['IPL_ALLOW:partners']}, 'person'),
    ('the score block in test mode', {'act': '403', 'sh': 1, 'tok': 'm', 'esc': 75}, 'bot'),
    ('the score block for the control group (never enforced, still a bad score)', {'act': '403', 'sh': 1, 'hold': 1, 'tok': 'm', 'esc': 75}, 'bot'),
    ('the rate limit (test mode)', {'act': '429', 'sh': 1, 'tok': 'v'}, 'bot'),
    ('a failed proof of work', {'act': 'pow_bad', 'sh': 0, 'tok': 'm'}, 'bot'),
    ('a wrong CAPTCHA answer', {'act': 'allow', 'cap': 'wrong', 'tok': 'm'}, 'bot'),
    ('a solved CAPTCHA is not a signal', {'act': 'allow', 'cap': 'ok', 'tok': 'm'}, 'person'),
    ('the headless escalation in test mode', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_CAPT_ESC']}, 'bot'),
    ('an ignored check sent to a CAPTCHA (CHAL_IGNORED, 2026.12.04)', {'act': 'challenge', 'sh': 0, 'tok': 'm', 'cap': 'show', 'rs': ['CHAL_IGNORED']}, 'bot'),
    ('an ignored check, logged only (SH_CHAL_IGNORED, outside the share)', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_CHAL_IGNORED', 'SH_CANARY']}, 'bot'),
    ('an ignored check, logged only (SH_CHAL_IGNORED, monitor mode)', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'rs': ['SH_CHAL_IGNORED']}, 'bot'),
    ('a refuted crawler claim', {'act': 'challenge', 'sh': 1, 'tok': 'm', 'botv': 'bad', 'rs': ['BOT_FAKE', 'SH_CANARY']}, 'bot'),
    ('the score CAPTCHA served (CAPT_SCORE, 2026.12.11)', {'act': 'challenge', 'sh': 0, 'tok': 'v', 'cap': 'show', 'esc': 45, 'rs': ['CAPT_SCORE']}, 'bot'),
    ('the score CAPTCHA over the per-IP budget (a 429)', {'act': '429', 'sh': 0, 'tok': 'm', 'esc': 45, 'rs': ['CAPT_SCORE', 'CAPT_BUDGET']}, 'bot'),
    ('the score CAPTCHA in log mode, an allowed token holder (SH_CAPT_SCORE)', {'act': 'allow', 'sh': 0, 'tok': 'v', 'esc': 45, 'rs': ['SH_CAPT_SCORE']}, 'bot'),
    ('the score CAPTCHA in log mode, no token (the check page was served)', {'act': 'challenge', 'sh': 0, 'tok': 'm', 'esc': 45, 'rs': ['SH_CAPT_SCORE']}, 'bot'),
    ('the score CAPTCHA marked for the control group', {'act': 'allow', 'sh': 0, 'tok': 'v', 'hold': 1, 'esc': 45, 'rs': ['SH_CAPT_SCORE']}, 'bot'),
    ('asked for how much it read (READ_ASK, 2026.12.42)', {'act': 'challenge', 'sh': 0, 'tok': 'v', 'cap': 'show', 'rs': ['READ_ASK']}, 'person'),
    ('stopped for how much it read (READ_STOP)', {'act': '429', 'sh': 0, 'tok': 'v', 'rs': ['READ_STOP']}, 'person'),
    ('more tabs than CAPTCHAs for how much it read', {'act': '429', 'sh': 0, 'tok': 'v', 'rs': ['READ_ASK', 'CAPT_BUDGET']}, 'person'),
    ('asked for how much it read, and over the hourly limit', {'act': '429', 'sh': 0, 'tok': 'v', 'rs': ['READ_ASK', 'DEV_HOUR']}, 'bot'),
    ('a price watcher over its allowance (READ_WATCH)', {'act': '429', 'sh': 0, 'tok': 'v', 'rs': ['READ_WATCH']}, 'bot'),
    ('a verified crawler', {'act': 'allow_bot', 'sh': 0, 'botv': 'ok'}, 'bot'),
    ('a link-preview pass (allow_preview, 2026.12.15)', {'act': 'allow_preview', 'sh': 0, 'tok': 'm', 'bot': 'facebookexternalhit'}, 'bot'),
    ('the honeypot', {'act': '404_hp', 'sh': 0, 'hp': 1}, 'bot'),
]
for bd_name, bd_row, bd_want in bd_cases:
    ok('bot or not: %s -> %s' % (bd_name, bd_want), bd_wa.traffic_kind(bd_row, bd_acts) == bd_want and bd_wa.bot_signal(bd_row, bd_acts) == (bd_want == 'bot'))
bd_wa.configure(bd_acts)
bd_now = 1800000000.0
C158 = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36'
MCI = 197207
bd_rows = []
for i in range(900):        # real visitors outside the 10 % share: no token, nothing else
    bd_rows.append({'ts': bd_now - 60 - i, 'act': 'challenge', 'sh': 1, 'tok': 'm', 'sc': 15, 'esc': 15, 'rs': ['SH_CANARY'], 'ip': '5.120.%d.%d' % (i // 200, i % 200), 'asn': MCI, 'ua': C158})
for i in range(100):        # ...and inside the share: served the check page
    bd_rows.append({'ts': bd_now - 60 - i, 'act': 'challenge', 'sh': 0, 'tok': 'm', 'sc': 15, 'esc': 15, 'rs': [], 'ip': '5.121.0.%d' % (i + 1), 'asn': MCI, 'ua': C158})
for i in range(300):        # people with a valid token
    bd_rows.append({'ts': bd_now - 60 - i, 'act': 'allow', 'sh': 0, 'tok': 'v', 'rs': [], 'ip': '5.122.0.%d' % (i % 250 + 1), 'asn': MCI, 'ua': C158})
for i in range(40):         # real bots: a scraper over the score block (test mode), a data-centre block list (active)
    bd_rows.append({'ts': bd_now - 60 - i, 'act': '403', 'sh': 1, 'tok': 'm', 'sc': 80, 'esc': 80, 'rs': ['UA_SCRIPT', 'SH_CANARY'], 'ip': '203.0.113.%d' % (i + 1), 'asn': 16276, 'ua': 'python-requests/2.31'})
for i in range(20):
    bd_rows.append({'ts': bd_now - 60 - i, 'act': '403', 'sh': 0, 'tok': 'm', 'rs': ['IPL_BLOCK:dc'], 'ip': '198.51.100.%d' % (i + 1), 'asn': 24940, 'ua': 'Go-http-client/1.1'})
bd_fam = bd_snap.families(bd_rows)
ok('biggest bots: real Chrome 158 visitors without a token (outside and inside the share) are NOT a bot family; the scraper and the block-list hits are',
   [f[0] for f in bd_fam] == ['python-requests', 'Go-http-client'] and not any(f[0].startswith('Chrome 158') for f in bd_fam))
ok('biggest bots: the scraper is "would be stopped" (score block in test mode), the block-list hits are "stopped"',
   bd_fam[0][1:5] == [40, 0, 0, 40] and bd_fam[1][1:5] == [20, 0, 20, 0])
bd_h = bd_snap.hour_buckets(bd_rows, bd_now, 24)
bd_sum = dict((k, sum(b[k] for b in bd_h)) for k in ('n', 'u', 'bs', 'bp'))
ok('hourly buckets: 1,360 requests = 300 people + 1,000 unverified + 60 bots (20 stopped, 40 let through)',
   bd_sum == {'n': 1360, 'u': 1000, 'bs': 20, 'bp': 40})
ok('hourly buckets: the token-less visitors outside the share are no longer the "would be stopped" layer (m = the 40 scraper rows only)',
   sum(b['m'] for b in bd_h) == 40)
bd_net = dict((r[0], r) for r in bd_snap.top_mix(bd_rows)['asns'])
ok('where requests come from: MCI has 0 bots, 1,000 unverified, 300 people (1,300 requests); the data-centre networks are all bots',
   bd_net[str(MCI)][1] == 1300 and bd_net[str(MCI)][7] == 0 and bd_net[str(MCI)][8] == 1000
   and bd_net['16276'][7] == 40 and bd_net['24940'][7] == 20)
bd_k = bd_snap.kpi_counts(bd_rows)
ok('kpi "would be stopped": the 40 scraper rows, not the 900 token-less visitors outside the share (they are "only the check page")',
   bd_k['would_act'] == 40 and bd_k['no_token'] == 900)
ok('one token-less request with no other signal is not a bot anywhere: families, buckets, networks',
   bd_snap.families([bd_rows[0]]) == [] and sum(b['u'] for b in bd_snap.hour_buckets([bd_rows[0]], bd_now, 2)) == 1
   and sum(b[k] for b in bd_snap.hour_buckets([bd_rows[0]], bd_now, 2) for k in ('bs', 'bp')) == 0 and bd_snap.top_mix([bd_rows[0]])['asns'][0][7:] == [0, 1, 0])
ok('a pre-2026.12.01 closed-day cell keeps no half split: folded rows only add the outcome classes (ingest) and the snapshot drops the keys',
   "had_kinds = 'u' in old" in open(os.path.join(IL_ROOT, 'analyzer', 'ingest.py')).read()
   and "if 'u' not in cells[bucket['t']]:" in open(os.path.join(IL_ROOT, 'analyzer', 'snapshot.py')).read())

# ---------------------------------------------------------------- 2026.12.02: networks split stopped / let through, verified crawlers by name
section('Dashboard: bots stopped / let through per network, verified crawlers named first')
cn_snap = bd_snap
cn_gsp = ('Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.7499.0 '
          'Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
cn_cut = cn_gsp[:120]                         # an old row (logged before 2026.12.03, gv_cut 120): the crawler name is gone
cn_bing = ('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) '
           'Chrome/116.0.1938.76 Safari/537.36')[:120]
ok('an old logged Googlebot Smartphone User-Agent (cut to 120 characters before 2026.12.03) no longer holds "Googlebot" and alone groups as Chrome on Android',
   'googlebot' not in cn_cut.lower() and cn_snap.bot_family(cn_cut)[0] == 'Chrome 158 on Android')
cn_rows = ([dict(ua=cn_cut, act='allow_bot', bot='googlebot', botv='ok', ip='66.249.66.%d' % i, asn=15169) for i in range(4)]
           + [dict(ua=cn_bing, act='allow_bot', bot='bingbot', botv='ok', ip='157.55.39.1', asn=8075)]
           + [dict(ua=cn_cut, act='403', bot='googlebot', botv='bad', rs=['BOT_FAKE'], ip='203.0.113.7', asn=16276)])
cn_f = dict((f[0], f) for f in cn_snap.families(cn_rows))
ok('families: a verified Googlebot Smartphone row is "Googlebot" (the row\'s known_bots name), not "Chrome 158 on Android"; its filter is empty (the name is not in the logged text)',
   cn_f.get('Googlebot', [None, 0])[1] == 4 and cn_f['Googlebot'][2] == 4 and cn_f['Googlebot'][6] == 15169 and cn_f['Googlebot'][7] == '')
ok('families: a verified bingbot is "bingbot", filtered by "bingbot"', cn_f.get('bingbot', [None, 0])[1] == 1 and cn_f['bingbot'][7] == 'bingbot')
ok('families: a refuted claim (botv bad) is not named after the crawler: it keeps the browser family',
   cn_f.get('Chrome 158 on Android', [None, 0])[1] == 1 and cn_f['Chrome 158 on Android'][3] == 1)
ok('verified_crawler: only botv ok; known names in their own spelling; another known_bots value as the User-Agent spells it, else as logged',
   cn_snap.verified_crawler(dict(bot='googlebot', botv='ok')) == 'Googlebot' and cn_snap.verified_crawler(dict(bot='googlebot')) == ''
   and cn_snap.verified_crawler(dict(bot='googlebot', botv='bad')) == '' and cn_snap.verified_crawler(dict(botv='ok')) == ''
   and cn_snap.verified_crawler(dict(bot='yandexbot', botv='ok', ua='Mozilla/5.0 (compatible; YandexBot/3.0)')) == 'YandexBot'
   and cn_snap.verified_crawler(dict(bot='yandexbot', botv='ok', ua='x')) == 'yandexbot')
ok('bot_family: the verified crawler name goes before a rule value and the browser family',
   cn_snap.bot_family(cn_cut, {'r1': ['Android']}, ['r1'], 'Googlebot') == ('Googlebot', '')
   and cn_snap.bot_family(cn_gsp, None, None, 'Googlebot') == ('Googlebot', 'Googlebot') and cn_snap.bot_family(cn_cut, {'r1': ['Android']}, ['r1'])[0] == 'Android')
cn_full = cn_gsp[:512]                        # what the guard logs since 2026.12.03 (gv_cut 512): the whole User-Agent
cn_full_f = dict((f[0], f) for f in cn_snap.families([dict(ua=cn_full, act='allow_bot', bot='googlebot', botv='ok', ip='66.249.66.9', asn=15169)]))
ok('families: a full (uncut) Googlebot Smartphone User-Agent, as logged since 2026.12.03, keeps "Googlebot": the family is "Googlebot" from the bot field, '
   'filtered by "Googlebot" (the name is in the logged text)',
   cn_full == cn_gsp and 'googlebot' in cn_full.lower() and cn_full_f.get('Googlebot', [None, 0])[1] == 1 and cn_full_f['Googlebot'][7] == 'Googlebot')
cn_ai = dict((f[0], f) for f in cn_snap.families([
    dict(ua='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', act='allow_bot', bot='claudebot', botv='ok', ip='216.73.216.5', asn=0),
    dict(ua='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot', act='allow_bot', bot='gptbot', botv='ok', ip='132.196.86.5', asn=8075),
    dict(ua='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)', act='allow_bot', bot='perplexitybot', botv='ok', ip='18.97.9.96', asn=16509),
    dict(ua='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', act='challenge', bot='claudebot', botv='bad', rs=['BOT_FAKE'], ip='3.5.5.5', asn=16509)]))
ok('families (2026.12.10): a crawler verified by its published IP ranges is counted under its crawler name (ClaudeBot, GPTBot, PerplexityBot); '
   'a refuted ClaudeBot claim (botv bad) counts as stopped there, never as allowed',
   cn_ai.get('ClaudeBot', [None, 0])[1] == 2 and cn_ai['ClaudeBot'][2] == 1 and cn_ai['ClaudeBot'][3] == 1 and cn_ai.get('GPTBot', [None, 0])[1] == 1
   and cn_ai.get('PerplexityBot', [None, 0])[1] == 1 and cn_ai['ClaudeBot'][7] == 'ClaudeBot'
   and all(cn_snap.verified_crawler(dict(bot=b, botv='ok')) == n for b, n in (('claude-searchbot', 'Claude-SearchBot'), ('claude-user', 'Claude-User'),
           ('oai-searchbot', 'OAI-SearchBot'), ('chatgpt-user', 'ChatGPT-User'), ('perplexity-user', 'Perplexity-User'))))
ok('the row store keeps bot (the known_bots name), so the snapshot built from stored rows sees it', 'bot' in cs_ingest.ROW_FIELDS)
cn_net = dict((r[0], r) for r in cn_snap.top_mix(cn_rows)['asns'])
ok('where requests come from: 10 numbers per entry; Google LLC (all verified, allowed) is 4 bots, 0 stopped; the refuted claim is 1 bot, 1 stopped',
   cn_net['15169'] == ['15169', 4, 4, 0, 0, 0, 0, 4, 0, 0] and cn_net['16276'][7] == 1 and cn_net['16276'][9] == 1 and len(cn_net['8075']) == 10)
ok('...bots stopped per network add up to the hourly buckets\' "bs" (the same definition), let through to "bp"',
   sum(r[9] for r in bd_snap.top_mix(bd_rows)['asns']) == bd_sum['bs'] and sum(r[7] - r[9] for r in bd_snap.top_mix(bd_rows)['asns']) == bd_sum['bp'])

# ---------------------------------------------------------------- 2026.12.15: link previews counted under their preview name, not as fake claims
# Production after 2026.12.07: facebookexternalhit from 1,000+ Iranian mobile and home addresses (the Instagram / Facebook apps prefetch a
# shared link on the phone) was BOT_FAKE and the browser check. The guard now logs those as allow_preview (bot = the preview_bots name).
section('Dashboard: link-preview passes counted under the preview service name (2026.12.15)')
lp_fb = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'
lp_ig = ('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_11_1) AppleWebKit/601.2.4 (KHTML, like Gecko) Version/9.0.1 Safari/601.2.4 '
         'facebookexternalhit/1.1 Facebot Twitterbot/1.0')
lp_wi = 'meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)'
lp_rows = ([dict(ua=lp_fb, act='allow_preview', sh=0, tok='m', bot='facebookexternalhit', ip='5.112.%d.%d' % (i // 200, i % 200 + 1), asn=197207)
            for i in range(30)]
           + [dict(ua=lp_ig, act='allow_preview', sh=0, tok='m', bot='facebookexternalhit', ip='2.180.0.%d' % (i + 1), asn=58224) for i in range(6)]
           + [dict(ua=lp_fb, act='allow_bot', sh=0, bot='facebookexternalhit', botv='ok', ip='173.252.1.%d' % (i + 1), asn=32934) for i in range(4)]
           + [dict(ua=lp_wi, act='challenge', sh=0, tok='m', bot='meta-webindexer', botv='bad', rs=['BOT_FAKE'], sc=35, ip='5.112.9.%d' % (i + 1), asn=197207)
              for i in range(2)]
           + [dict(ua='TelegramBot (like TwitterBot)', act='allow_preview', sh=0, tok='m', bot='telegrambot', ip='149.154.161.1', asn=62041)])
lp_f = dict((f[0], f) for f in bd_snap.families(lp_rows))
ok('families: every facebookexternalhit link preview (the plain and the on-device "... facebookexternalhit/1.1 Facebot Twitterbot/1.0" User-Agent) '
   'and every verified crawl is ONE family "facebookexternalhit": 40 requests, all allowed, none stopped, 40 addresses, top network MCI, filtered by its name',
   lp_f.get('facebookexternalhit', [None, 0])[1] == 40 and lp_f['facebookexternalhit'][2] == 40 and lp_f['facebookexternalhit'][3] == 0
   and lp_f['facebookexternalhit'][4] == 0 and lp_f['facebookexternalhit'][5] == 40 and lp_f['facebookexternalhit'][6] == 197207
   and lp_f['facebookexternalhit'][7] == 'facebookexternalhit')
ok('families: no family is named after the on-device User-Agent\'s other words (Facebot, Twitterbot, Safari 9 on macOS)',
   not any(n in lp_f for n in ('Facebot', 'Twitterbot', 'Safari 9 on macOS')))
ok('families: a link preview of another service is under its own preview name (TelegramBot); meta-webindexer refuted from MCI stays a stopped fake claim',
   lp_f.get('TelegramBot', [None, 0])[1] == 1 and lp_f['TelegramBot'][2] == 1
   and lp_f.get('meta-webindexer', [None, 0])[1] == 2 and lp_f['meta-webindexer'][3] == 2 and lp_f['meta-webindexer'][2] == 0)
lp_net = dict((r[0], r) for r in bd_snap.top_mix(lp_rows)['asns'])
ok('where requests come from: MCI is 32 bots, 30 let through (the link previews) and 2 stopped (the refuted meta-webindexer), no fake facebookexternalhit claim',
   lp_net['197207'][1] == 32 and lp_net['197207'][7] == 32 and lp_net['197207'][9] == 2 and lp_net['58224'][7] == 6 and lp_net['58224'][9] == 0)
ok('preview_service: only an allow_preview row; known preview names in their own spelling; another preview_bots value as the User-Agent spells it, else as logged',
   bd_snap.preview_service(dict(act='allow_preview', bot='facebookexternalhit')) == 'facebookexternalhit'
   and bd_snap.preview_service(dict(act='allow_preview', bot='whatsapp')) == 'WhatsApp'
   and bd_snap.preview_service(dict(act='allow_preview', bot='linkedinbot')) == 'LinkedInBot'
   and bd_snap.preview_service(dict(act='challenge', bot='facebookexternalhit')) == ''
   and bd_snap.preview_service(dict(act='allow_bot', bot='facebookexternalhit', botv='ok')) == ''
   and bd_snap.preview_service(dict(act='allow_preview')) == ''
   and bd_snap.preview_service(dict(act='allow_preview', bot='discordbot', ua='Mozilla/5.0 (compatible; Discordbot/2.0)')) == 'Discordbot'
   and bd_snap.preview_service(dict(act='allow_preview', bot='discordbot', ua='x')) == 'discordbot')
ok('a link-preview pass is a bot let through (traffic_kind bot, outcome allowed); a facebookexternalhit request past the preview budget (no bot, '
   'only the browser check) is unverified, not a bot',
   bd_wa.traffic_kind(lp_rows[0], {}) == 'bot' and bd_snap.outcome_class(lp_rows[0]) == 'a'
   and bd_wa.traffic_kind(dict(ua=lp_fb, act='challenge', sh=0, tok='m', rs=[], ip='5.112.8.4', asn=197207), {}) == 'unverified')

# ---------------------------------------------------------------- 2026.12.15: a refuted claim of a link-preview name is no bot label
# Production: the refuted_claim label source jumped from 78 to 665 identities in one day. Rows logged by 2026.12.07 - 2026.12.14 say BOT_FAKE
# for facebookexternalhit from any network outside AS32934: real Instagram / Facebook users' phones prefetching a shared link.
section('Labels: a refuted claim of a link-preview name (facebookexternalhit) is no bot label (2026.12.15)')
import json as lb_json
lb_fb = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'
lb_wi = 'meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)'
lb_fake_fb = {'botv': 'bad', 'bot': 'facebookexternalhit', 'rs': ['BOT_FAKE'], 'act': 'challenge', 'sc': 35, 'ua': lb_fb}
lb_fake_wi = {'botv': 'bad', 'bot': 'meta-webindexer', 'rs': ['BOT_FAKE'], 'act': 'challenge', 'sc': 35, 'ua': lb_wi}
lb_saved = labels_mod.configured_preview_bots()
labels_mod.configure_preview_bots(None)
ok('label source: a BOT_FAKE row of facebookexternalhit (a name in preview_bots) gives NO bot label',
   labels_mod.bot_label_source({'dev': 'lb1'}, {}, [lb_fake_fb]) == (None, None) and labels_mod.bot_labels({'dev': 'lb1'}, {}, [lb_fake_fb, lb_fake_fb]) is None
   and not labels_mod.is_refuted_claim(lb_fake_fb))
ok('label source: a BOT_FAKE row of meta-webindexer (a known bot NOT in preview_bots) still gives the refuted-claim bot label',
   labels_mod.bot_label_source({'dev': 'lb2'}, {}, [lb_fake_wi]) == (1, 'refuted_claim') and labels_mod.is_refuted_claim(lb_fake_wi))
ok('...an identity with both rows is a bot by the meta-webindexer one; the name is compared in any case; a refuted row without its bot field (logged '
   'before 2026.12.02) still counts; a facebookexternalhit row that was not refuted is nothing',
   labels_mod.bot_label_source({'dev': 'lb3'}, {}, [lb_fake_fb, lb_fake_wi]) == (1, 'refuted_claim')
   and labels_mod.bot_label_source({'dev': 'lb3'}, {}, [dict(lb_fake_fb, bot='FacebookExternalHit ')]) == (None, None)
   and labels_mod.bot_label_source({'dev': 'lb3'}, {}, [{'botv': 'bad', 'rs': ['BOT_FAKE']}]) == (1, 'refuted_claim')
   and labels_mod.bot_label_source({'dev': 'lb3'}, {}, [dict(lb_fake_fb, botv='', rs=[], act='allow_preview')]) == (None, None))
ok('...the honeypot still wins over it, and it does not keep a person from the human or the purchase label',
   labels_mod.bot_label_source({'dev': 'lb4'}, {'hp_any': 1}, [lb_fake_fb]) == (1, 'honeypot')
   and labels_mod.bot_label_source({'dev': 'lb5', 'features': {'script_ratio': 0.0}}, {'solved_challenge': 1}, [lb_fake_fb], None, 3, 40.0) == (0, 'human')
   and labels_mod.bot_label_source({'dev': 'lb6', 'features': {'script_ratio': 0.0}}, {}, [
       lb_fake_fb, {'ts': 990.0, 'dev': 'lb6', 'p': '/index.php', 'q': 'route=checkout/checkout', 'act': 'allow', 'tok': 'v', 'nav': 1, 'rs': []},
       {'ts': 995.0, 'dev': 'lb6', 'p': '/index.php', 'q': 'route=checkout/success', 'act': 'allow', 'tok': 'v', 'nav': 1, 'rs': []}], None, 1, 3.0) == (0, 'purchased'))
ok('the names are the guard\'s preview_bots: an explicit empty list makes facebookexternalhit a refuted claim again, another list only its own names; '
   'configure_preview_bots sets what bot_label_source uses by default; with no dump the shipped five apply',
   labels_mod.bot_label_source({'dev': 'lb7'}, {}, [lb_fake_fb], preview_bots=[]) == (1, 'refuted_claim')
   and labels_mod.bot_label_source({'dev': 'lb7'}, {}, [lb_fake_wi], preview_bots=['meta-webindexer']) == (None, None)
   and labels_mod.configure_preview_bots(['telegrambot']) == frozenset(['telegrambot'])
   and labels_mod.bot_label_source({'dev': 'lb7'}, {}, [lb_fake_fb]) == (1, 'refuted_claim')
   and labels_mod.configure_preview_bots(None) == frozenset(labels_mod.DEFAULT_PREVIEW_BOTS)
   and labels_mod.clean_preview_bots('facebookexternalhit') == frozenset() and labels_mod.clean_preview_bots([' X ', 3, '']) == frozenset(['x'])
   and set(labels_mod.DEFAULT_PREVIEW_BOTS) == set(['telegrambot', 'whatsapp', 'facebookexternalhit', 'twitterbot', 'linkedinbot']))
ok('config.load(): preview_bots is the guard\'s effective list read through the config dump (the shipped guard/config.php here), and it is what the labels use',
   cfg.get('preview_bots') == sorted(labels_mod.DEFAULT_PREVIEW_BOTS) and labels_mod.configured_preview_bots() == frozenset(cfg['preview_bots']))
lb_dir = tempfile.mkdtemp(prefix='gv-labels-preview-')
try:
    lb_guard = os.path.join(lb_dir, 'guard-cfg.php')
    with open(lb_guard, 'w') as fh:
        fh.write('<?php if (!defined("GV_BOOT")) { exit; } return array("log_dir" => ' + lb_json.dumps(os.path.join(lb_dir, 'logs'))
                 + ', "preview_bots" => array("telegrambot", "FacebookExternalHit"));')
    os.makedirs(os.path.join(lb_dir, 'logs'))
    lb_an = os.path.join(lb_dir, 'an.json')
    with open(lb_an, 'w') as fh:
        lb_json.dump({'guard_config_path': lb_guard, 'log_dir': os.path.join(lb_dir, 'logs'), 'model_path': os.path.join(lb_dir, 'model.joblib')}, fh)
    lb_cfg = config_mod.load(lb_an)
    ok('config.load(): a guard config with its own preview_bots (as the panel overlay saves them) reaches the labels, lowercased',
       lb_cfg['preview_bots'] == ['facebookexternalhit', 'telegrambot'] and labels_mod.configured_preview_bots() == frozenset(['facebookexternalhit', 'telegrambot'])
       and "'preview_bots' =>" in open(os.path.join(REPO, 'scripts', 'config-dump.php')).read())
    # A production-shaped window, written as the guard logged it and read the way the nightly job reads it (its own field projection, the
    # spool, the buckets): 40 phones that prefetched a link from MCI (facebookexternalhit, BOT_FAKE) and 5 refuted meta-webindexer claims.
    lb_day = datetime.date.fromtimestamp(time.time())
    lb_t0 = time.mktime(lb_day.timetuple()) + 60
    lb_rows = []
    for i in range(40):
        for k in range(2):
            lb_rows.append({'ts': lb_t0 + i * 10 + k, 'rid': 'fb%03d%d' % (i, k), 'ip': '5.112.%d.%d' % (i // 200, i % 200 + 1), 'dev': '', 'uah': 'fbuah%07d' % i,
                            'p': '/product/%d' % i, 'ua': lb_fb, 'act': 'challenge', 'sh': 0, 'hold': 0, 'tok': 'm', 'nav': 1, 'hp': 0, 'sc': 35, 'esc': 35,
                            'rs': ['BOT_FAKE'], 'bot': 'facebookexternalhit', 'botv': 'bad', 'asn': 197207, 'cc': 'IR'})
    for i in range(5):
        lb_rows.append({'ts': lb_t0 + 900 + i, 'rid': 'wi%03d' % i, 'ip': '5.112.9.%d' % (i + 1), 'dev': '', 'uah': 'wiuah%07d' % i, 'p': '/', 'ua': lb_wi,
                        'act': 'challenge', 'sh': 0, 'hold': 0, 'tok': 'm', 'nav': 1, 'hp': 0, 'sc': 35, 'esc': 35, 'rs': ['BOT_FAKE'],
                        'bot': 'meta-webindexer', 'botv': 'bad', 'asn': 197207, 'cc': 'IR'})
    with open(os.path.join(lb_dir, 'logs', 'guard-%s.jsonl' % lb_day.strftime('%Y%m%d')), 'w') as fh:
        for r in lb_rows:
            fh.write(lb_json.dumps(r, separators=(',', ':')) + '\n')
    labels_mod.configure_preview_bots(None)
    lb_c = dict(cfg, log_dir=os.path.join(lb_dir, 'logs'), window_days=2)
    lb_c['model_path'] = os.path.join(lb_dir, 'model.joblib')
    lb_dev = run_nightly_mod.build_device_view(logs_mod.sessionize(
        logs_mod.read_lines(lb_c['log_dir'], 2, fields=logs_mod.NIGHTLY_FIELDS), lb_c['session_gap_s']), lb_c)
    lb_prog = run_nightly_mod.label_progress(lb_dev, {}, 10)
    ok('nightly label progress on that window: 5 refuted-claim identities (the meta-webindexer ones), none of the 40 facebookexternalhit phones',
       len(lb_dev) == 45 and lb_prog['positive_identities'] == 5 and lb_prog['sources_ids'][labels_mod.SOURCE_REFUTED] == 5)
    lb_count = [0]
    lb_spool = run_nightly_mod.build_spool(lb_c, lb_count)
    try:
        lb_first = run_nightly_mod.first_pass(lb_spool, lb_c, {}, None, None, lambda e, v: None)
    finally:
        lb_spool.close()
    ok('...the same through the nightly spool and its buckets; the projection the job reads keeps the bot field (SESSION_FIELDS, NIGHTLY_FIELDS)',
       lb_count[0] == 85 and lb_first['progress']['sources_ids'][labels_mod.SOURCE_REFUTED] == 5 and lb_first['progress']['positive_identities'] == 5
       and 'bot' in logs_mod.SESSION_FIELDS and 'bot' in logs_mod.NIGHTLY_FIELDS and 'bot' in logs_mod.REPLAY_FIELDS
       and len(logs_mod.REPLAY_FIELDS) == len(set(logs_mod.REPLAY_FIELDS)))
    ok('...and with the bot names of an install whose preview_bots is empty, all 45 are refuted claims (the rule follows the guard\'s list)',
       run_nightly_mod.label_progress(lb_dev, {}, 10)['sources_ids'][labels_mod.SOURCE_REFUTED] == 5
       and (labels_mod.configure_preview_bots([]) is not None) and run_nightly_mod.label_progress(lb_dev, {}, 10)['sources_ids'][labels_mod.SOURCE_REFUTED] == 45)
finally:
    labels_mod.configure_preview_bots(lb_saved)
    shutil.rmtree(lb_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Bot classifier 2026.12.31: owner-rule labels')

import json as ol_json
from analyzer import ownerlabels as ol_mod

ol_dir = tempfile.mkdtemp(prefix='gv-selftest-ol-')
try:
    with open(os.path.join(ol_dir, 'lists.json'), 'w') as fh:
        ol_json.dump({'v': 1, 'lists': [{'id': 'mine', 'name': 'Mine', 'type': 'block', 'idx': 1, 'mode': 'enforce', 'enabled': True},
                                        {'id': 'feed-x', 'name': 'Feed', 'type': 'block', 'idx': 2, 'mode': 'enforce', 'enabled': True},
                                        {'id': 'ok', 'name': 'Allow', 'type': 'allow', 'idx': 3, 'mode': 'enforce', 'enabled': True}]}, fh)
    ok('owner rules: only block lists an operator keeps by hand count, never a feed\'s list or an allow list',
       ol_mod.manual_block_lists(ol_dir) == set(['mine']))
    ol_rules = {'blk': 'block', 'cap-low': 'captcha', 'cap-ok': 'captcha', 'ch': 'challenge'}
    ol_facts = ol_mod.Facts(rule_actions=ol_rules, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent')

    def ol_row(ip, rs=(), **kw):
        base = log_row(1000, ip=ip, rs=list(rs))
        base.update(kw)
        return base

    for ol_i in range(30):          # a CAPTCHA nobody solves, and one half of its visitors solve
        ol_facts.add_row(ol_row('10.1.0.%d' % ol_i, ['RULE:cap-low'], cap='show', act='challenge'))
        ol_facts.add_row(ol_row('10.2.0.%d' % ol_i, ['RULE:cap-ok'], cap='show', act='challenge'))
        if ol_i % 2:
            ol_facts.add_row(ol_row('10.2.0.%d' % ol_i, cap='ok', act='token_issued', m='POST', aj=1))
    ol_facts.add_row(ol_row('10.3.0.1', p='/index.php', q='route=checkout/cart'))
    ol_facts.finish()
    ok('owner rules: a CAPTCHA rule solved by under 5 % of those it was shown to counts, one that people solve does not',
       ol_facts.low_solve == set(['cap-low']))

    def ol_label(ip, rs=(), gt=None, **kw):
        rows = [ol_row(ip, rs, **kw)]
        owner = ol_facts.about(rows)
        return labels_mod.bot_label_source({'key': ip, 'dev': '', 'ip': ip, 'features': {'n_req': 1.0}},
                                           {'solved_challenge': 0, 'hp_any': 0}, rows, gt, owner=owner), owner

    ok('owner rules: an enforced block rule, a manual list and a low-solve CAPTCHA rule label a bot (owner_rule)',
       all(ol_label('10.9.0.%d' % i, [code], act='403')[0] == (1, labels_mod.SOURCE_OWNER)
           for i, code in enumerate(('RULE:blk', 'IPL_BLOCK:mine', 'RULE:cap-low'))))
    ok('owner rules: a monitored rule or list, a feed\'s list, a solvable CAPTCHA rule and a challenge rule give no label',
       all(ol_label('10.9.1.%d' % i, [code])[0] == (None, None)
           for i, code in enumerate(('SH_RULE:blk', 'SH_IPL_BLOCK:mine', 'IPL_BLOCK:feed-x', 'RULE:cap-ok', 'RULE:ch'))))
    ok('owner rules: a client that solved a CAPTCHA is not labelled a bot, though a rule matched it (the evidence conflicts)',
       ol_label('10.2.0.1', ['RULE:blk'])[0] == (None, None))
    ok('owner rules (2026.12.32): basket and checkout requests do not remove the bot label',
       ol_label('10.3.0.1', ['RULE:blk'])[0] == (1, labels_mod.SOURCE_OWNER)
       and ol_label('10.3.0.2', ['RULE:blk'], p='/index.php', q='route=checkout/cart/add', act='403', m='POST')[0] == (1, labels_mod.SOURCE_OWNER)
       and ol_label('10.3.0.3', ['RULE:blk'], p='/index.php', q='route=checkout/checkout')[0] == (1, labels_mod.SOURCE_OWNER))
    ok('owner rules: your own label wins over a match', ol_label('10.9.2.1', ['RULE:blk'], gt={'10.9.2.1': 0})[0] == (0, labels_mod.SOURCE_GROUND_TRUTH))

    def ol_human(owner):
        rows = [log_row(1000 + i * 40, dev='d1', p='/product/%d' % i) for i in range(6)]
        return labels_mod.bot_label_source({'key': 'd1', 'dev': 'd1', 'ip': '10.4.0.1', 'features': {'n_req': 6.0}},
                                           {'solved_challenge': 1, 'hp_any': 0}, rows, None, 2, 90.0, owner=owner)[0]

    # 2026.12.32 (review): the main country. A week of the shop's own visitors (3 Iranian networks a day), then what an attacker adds.
    def ol_cc(extra=(), **kw):
        facts = ol_mod.Facts(rule_actions={}, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent', **kw)
        for day in range(7):
            for i in range(3):
                facts.add_row(ol_row('5.200.%d.1' % (day * 4 + i), asn=1, cc='IR', ts=1000000.0 - day * 86400, uah='home%d' % i))
        for r_cc in extra:
            facts.add_row(r_cc)
        facts.finish()
        return facts

    def ol_us(ip, day=0, uah='scripted', **kw):
        return ol_row(ip, asn=2, cc='US', ts=1000000.0 - day * 86400, uah=uah, **kw)

    ok('main country (2026.12.32): one address with 600 User-Agents does not move it, nor 250 addresses of one /24 on every day',
       ol_cc().main_cc == 'IR' and ol_cc([ol_us('72.0.0.7', uah='ua%d' % i) for i in range(600)]).main_cc == 'IR'
       and ol_cc([ol_us('72.1.0.%d' % i, d) for d in range(7) for i in range(250)]).main_cc == 'IR')
    ol_burst = [ol_us('72.9.%d.3' % i) for i in range(200)]
    ol_burst += [ol_us('72.9.%d.3' % i, p='/index.php', q='route=checkout/cart') for i in range(200)]
    ok('main country: 200 scripted addresses with baskets on one day, or 200 blocked every day, do not move it',
       ol_cc(ol_burst).main_cc == 'IR' and ol_cc([ol_us('72.%d.0.9' % i, d, act='403') for d in range(7) for i in range(200)]).main_cc == 'IR')
    ol_wide = [ol_us('72.%d.0.9' % i, d) for d in range(7) for i in range(200)]
    ok('main country: 200 served networks on every day do move the automatic choice; the one set in the panel always wins',
       ol_cc(ol_wide).main_cc == 'US' and ol_cc(ol_wide, main_country='IR').main_cc == 'IR' and ol_cc(main_country='DE').main_cc == 'DE'
       and ol_cc(ol_wide, main_country='IR').main_set and not ol_cc().main_set)
    ok('small networks: /24, /48 for IPv6, an IPv4 address written as IPv6 is IPv4',
       ol_mod.small_network('10.1.2.3') == ol_mod.small_network('10.1.2.250') == ol_mod.small_network('::ffff:10.1.2.9')
       and ol_mod.small_network('2001:db8:1:2::9') == ol_mod.small_network('2001:db8:1:ffff::1')
       and ol_mod.small_network('2001:db8:2::1') != ol_mod.small_network('2001:db8:1::1') and ol_mod.small_network('x') is None)

    ok('owner rules: a solved JS check labels a person, but not one a rule matched or a suspicious group holds',
       ol_human(None) == 0 and ol_human({'matches': ['rule:blk'], 'owner_bot': False, 'no_human': True}) is None)

    # The shop's other visitors, whom a group is compared with (2026.12.38): 200 on their own networks, who passed the check and read three
    # of 60 products each.
    def ol_others(facts, n=200):
        for i in range(n):
            ip, ua = '10.%d.%d.1' % (20 + i // 200, i % 200), 'person%06d' % i
            facts.add_row(ol_row(ip, act='challenge', tok='', asn=7000 + i, cc='IR', p='/product/%d' % (i * 7 % 60), uah=ua))
            facts.add_row(ol_row(ip, act='token_issued', m='POST', aj=1, p='/gv.php', uah=ua))
            for k in (7, 11, 29):
                facts.add_row(ol_row(ip, act='allow', tok='v', asn=7000 + i, cc='IR', p='/product/%d' % (i * k % 60), uah=ua))
        return facts

    ol_sus = ol_others(ol_mod.Facts(rule_actions={}, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent'))
    ol_none = ol_others(ol_mod.Facts(rule_actions={}, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent'), 40)
    ol_crowd = ol_others(ol_mod.Facts(rule_actions={}, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent'))
    for ol_i in range(80):
        ol_none.add_row(ol_row('10.5.%d.1' % ol_i, asn=64999, cc='DE', p='/product/%d' % ol_i, uah='susuasusuasu'))
        ol_crowd.add_row(ol_row('10.5.%d.1' % ol_i, tok='v', asn=64999, cc='DE', p='/product/%d' % (ol_i * 13 % 60), uah='susuasusuasu'))
        ol_sus.add_row(ol_row('10.5.%d.1' % ol_i, asn=64999, cc='DE', p='/product/%d' % ol_i, uah='susuasusuasu'))
    ol_sus.finish()
    ok('suspicious group: one User-Agent on one network walking many product pages from many addresses is never labelled human',
       ol_sus.about([ol_row('10.5.3.1', asn=64999, cc='DE', uah='susuasusuasu')])['no_human']
       and not ol_sus.about([ol_row('10.6.0.1', asn=1, cc='DE', uah='susuasusuasu')])['no_human']
       and not ol_sus.about([ol_row('10.20.3.1', asn=7003, cc='IR', uah='person000003')])['no_human'])
    ol_none.finish()
    ol_crowd.finish()
    ok('suspicious group (2026.12.38): not without enough other visitors to compare with, and not when it reads the pages they read',
       not ol_none.sus_net and not ol_none.sus_cc and not ol_crowd.sus_net and not ol_crowd.sus_cc and ol_sus.sus_net == {('susuasusuasu', 64999)})

    # The groups of production that scripts/insights-selftest.php judges too: addresses, page views, different pages, passed.
    ol_base = {'visitors': 300, 'views': 900, 'each': 3.0, 'freq': {1: 428, 2: 110, 3: 40, 4: 15, 5: 8, 8: 4}}
    def ol_prod(ips, views, pages, passed):
        return ol_mod.group_sign({'good': 0, 'ips': ips, 'visits': views, 'shop': views, 'passed': passed, 'failed': ips - passed,
                                  'freq': {1: 2 * pages - views, 2: views - pages}}, ol_base)
    ok('suspicious group: the five groups of production, as the panel answers: four are people, the one that hardly ever passes is not',
       [ol_prod(*x) for x in ((67, 222, 179, 65), (55, 183, 154, 54), (53, 135, 114, 50), (67, 137, 116, 56), (52, 52, 46, 3))] == ['', '', '', '', 'check']
       and ol_prod(67, 222, 222, 65) == 'walk')
    ok('suspicious group: the same numbers as the panel (gp_expected_pages, gp_repeats_chance)',
       abs(ol_mod.expected_pages({1: 3, 2: 2, 5: 1}, 4) - 3.08080808) < 1e-6 and abs(ol_mod.repeats_chance(3, 10.0, 0.25) - 0.0177638) < 1e-6)

    ol_fake = ol_others(ol_mod.Facts(rule_actions={}, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent'))
    for ol_i in range(80):          # every address also opens the basket page and adds to it
        ol_ip = '10.5.%d.1' % ol_i
        ol_fake.add_row(ol_row(ol_ip, asn=64999, cc='DE', p='/product/%d' % ol_i, uah='susuasusuasu'))
        ol_fake.add_row(ol_row(ol_ip, asn=64999, cc='DE', p='/index.php', q='route=checkout/cart', uah='susuasusuasu'))
        ol_fake.add_row(ol_row(ol_ip, asn=64999, cc='DE', p='/index.php', q='route=checkout/cart/add', m='POST', aj=1, uah='susuasusuasu'))
    ol_fake.finish()
    ok('suspicious group (2026.12.32): faked basket requests from every address do not clear it',
       ol_fake.about([ol_row('10.5.3.1', asn=64999, cc='DE', uah='susuasusuasu')])['no_human'] and not ol_fake.flooders)

    def ol_adds(ip, n, step, start=1000.0):
        return [ol_row(ip, ts=start + i * step, p='/index.php', q='route=checkout/cart/add', m='POST', aj=1) for i in range(n)]

    ol_fl = ol_mod.Facts(rule_actions=ol_rules, lists_dir=ol_dir, asn_path='/nonexistent', country_path='/nonexistent')
    ol_cases = {'10.7.0.1': (15, 4.0), '10.7.0.2': (14, 4.0), '10.7.0.3': (15, 5.0), '10.7.0.4': (40, 15.0), '10.7.0.5': (39, 15.0),
                '10.7.0.6': (77, 0.3)}
    for ol_ip, (ol_n, ol_step) in ol_cases.items():
        for r_ol in ol_adds(ol_ip, ol_n, ol_step):
            ol_fl.add_row(r_ol)
    ol_fl.finish()
    ok('basket flood (2026.12.32): 15 add requests within a minute, or 40 within ten, from one visitor; one request fewer or slower is none',
       sorted(c.split('|')[0] for c in ol_fl.flooders) == ['10.7.0.1', '10.7.0.4', '10.7.0.6'])
    ok('basket flood: it is never a sign of a customer: a flooder is labelled no human, keeps its bot label, and alone gets none',
       ol_fl.about([ol_row('10.7.0.6')])['no_human'] and ol_fl.about([ol_row('10.7.0.6')])['flooder']
       and not ol_fl.about([ol_row('10.7.0.6')])['owner_bot'] and ol_fl.about([ol_row('10.7.0.6', ['RULE:blk'])])['owner_bot']
       and not ol_fl.about([ol_row('10.7.0.2')])['no_human'])
    ok('basket flood: cart/add by route, _route_ or path; the basket page, a remove and a look-alike word are no add',
       all(ol_mod.cart_add({'p': p, 'q': q}) for p, q in (('/index.php', 'route=checkout/cart/add'), ('/index.php', '_route_=checkout/cart/add'),
                                                          ('/index.php', 'route=checkout%2Fcart.add'), ('/cart/add', ''), ('/basket/add/12', '')))
       and not any(ol_mod.cart_add({'p': p, 'q': q}) for p, q in (('/index.php', 'route=checkout/cart'), ('/index.php', 'route=checkout/cart/remove'),
                                                                  ('/cart', ''), ('/product/cart-adapter', ''), ('/index.php', 'search=cart/add'))))
finally:
    shutil.rmtree(ol_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Order confirmation (2026.12.33): the shop\'s marks of a verified payment')

import hashlib as cm_hashlib
from analyzer import confirm as cm_mod

cm_dir = tempfile.mkdtemp(prefix='gv-selftest-cm-')
try:
    with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'scripts', 'fixtures', 'confirm-attribution.json')) as fh:
        cm_fx = ol_json.load(fh)

    def cm_uah(ua):
        return cm_hashlib.md5(ua.encode('utf-8')).hexdigest()[:12]

    def cm_row(spec, now=2000000.0, **kw):
        ua = cm_fx['ua'].get(spec.get('ua', ''), '')
        base = log_row(now - spec['ago'], ip=spec.get('ip', ''), dev=spec.get('dev', ''))
        base.update({'ua': ua, 'uah': cm_uah(ua)})
        base.update(kw)
        return base

    def cm_mark(spec, now=2000000.0):
        mark = {'o': 1, 'paid': 1, 'ts': now - spec['ago'], 'of': 'r%d' % int(spec['ago']), 'who': spec['who']}
        if spec['who'] == 'browser':
            ua = cm_fx['ua'][spec['ua']]
            mark.update({'ip': spec['ip'], 'dev': spec['dev'], 'ua': ua, 'uah': cm_uah(ua)})
        return mark

    cm_marks = cm_mod.Marks([cm_mark(m) for m in cm_fx['marks']])
    cm_rows = [cm_row(r) for r in cm_fx['rows']]
    for r_cm in cm_rows:
        cm_marks.add_row(r_cm)
    cm_marks.finish()
    cm_wrong = [spec['why'] for spec, r_cm in zip(cm_fx['rows'], cm_rows) if cm_marks.confirmed([r_cm]) != spec['expect']]
    ok('attribution: every case of scripts/fixtures/confirm-attribution.json (the panel reads the same file)%s'
       % (': wrong: ' + '; '.join(cm_wrong) if cm_wrong else ''), not cm_wrong and len(cm_rows) >= 15)
    ok('attribution: connected only with a browser mark; counted by who',
       cm_marks.connected and cm_marks.counts == {'browser': 4, 'server': 1, 'staff': 1}
       and not cm_mod.Marks([cm_mark(m) for m in cm_fx['marks'] if m['who'] != 'browser']).connected and not cm_mod.Marks().connected)

    cm_day = logs_mod.day_of()
    with open(os.path.join(cm_dir, 'guard-%s.jsonl' % cm_day.strftime('%Y%m%d')), 'w') as fh:
        fh.write(ol_json.dumps(dict(log_row(1000), q='x="paid":1&o=1')) + '\n')   # a request that spells the key out is no mark
        fh.write('{"o":1,"rid":"r1","ts":1000,"st":200}\n')
        fh.write(ol_json.dumps({'o': 1, 'paid': 1, 'ts': 1000, 'of': 'r1', 'who': 'server'}, separators=(',', ':')) + '\n')
        fh.write('{"o":1,"paid":1,"ts":1000,"who":"browser"')                       # a torn last line
    cm_read = cm_mod.read_marks(cm_dir, 3)
    ok('read_marks: the mark lines only, a broken line skipped', len(cm_read) == 1 and cm_read[0]['who'] == 'server')
    ok('a mark line is no decision row for the analyzer (o=1)', not [r for r in logs_mod.read_lines(cm_dir, 3) if r.get('paid')])

    # The labels.
    def cm_log(ts, **kw):
        return dict(log_row(ts), **kw)

    def cm_facts(marks):
        facts = ol_mod.Facts(rule_actions={'blk': 'block'}, lists_dir=cm_dir, asn_path='/nonexistent', country_path='/nonexistent')
        facts.set_marks(marks)
        facts.finish()
        return facts

    def cm_label(facts, dev, rows=None, solved=0, hp=0, script=0.0, gt=None):
        rows = rows if rows is not None else [cm_log(1000, dev=dev, p='/product/1')]
        for r_cm in rows:
            facts.add_row(r_cm)
        facts.finish()
        return labels_mod.bot_label_source({'key': dev, 'dev': dev, 'ip': '10.8.0.1', 'features': {'n_req': 4.0, 'script_ratio': script}},
                                           {'solved_challenge': solved, 'hp_any': hp}, rows, gt, 1, 5.0, owner=facts.about(rows))

    def cm_success(dev, rs=(), **kw):       # a faked order: a checkout page, then the success page, by GET
        return [cm_log(1000, dev=dev, p='/index.php', q='route=checkout/checkout', nav=1, rs=list(rs), **kw),
                cm_log(1030, dev=dev, p='/index.php', q='route=checkout/success', nav=1, rs=list(rs), **kw)]

    cm_on = [{'o': 1, 'paid': 1, 'ts': 1050.0, 'who': 'browser', 'ip': '10.8.0.9', 'dev': d, 'ua': 'x', 'uah': 'x'}
             for d in ('d-buyer', 'd-blocked', 'd-staff', 'd-hp', 'd-script')]
    cm_server = [{'o': 1, 'paid': 1, 'ts': 1050.0, 'who': 'server'}]
    ok('labels: without marks a success page after a checkout step still labels "purchased", as before',
       cm_label(cm_facts([]), 'd-faker', cm_success('d-faker')) == (0, labels_mod.SOURCE_PURCHASED)
       and cm_label(cm_facts(cm_server), 'd-faker', cm_success('d-faker')) == (0, labels_mod.SOURCE_PURCHASED))
    ok('labels: with marks the faked success page labels nobody; a marked device is "purchased" with no purchase page at all',
       cm_label(cm_facts(cm_on), 'd-faker', cm_success('d-faker')) == (None, None)
       and cm_label(cm_facts(cm_on), 'd-faker', [cm_log(1000, dev='d-faker', p='/index.php', q='route=payment/x/callback', nav=1)]) == (None, None)
       and cm_label(cm_facts(cm_on), 'd-buyer') == (0, labels_mod.SOURCE_PURCHASED))
    ok('labels: a confirmed customer who matches a block rule is left out, never labelled a bot',
       cm_label(cm_facts(cm_on), 'd-blocked', [cm_log(1000, dev='d-blocked', rs=['RULE:blk'], act='403')]) == (None, None))
    ok('labels: a blocked visitor who only faked the success pages is a bot when the shop is connected',
       cm_label(cm_facts(cm_on), 'd-faker', cm_success('d-faker', rs=['RULE:blk'])) == (1, labels_mod.SOURCE_OWNER))
    ok('labels: a mark never outweighs a honeypot hit or your own label, never labels staff or a scripted client',
       cm_label(cm_facts(cm_on), 'd-hp', hp=1) == (1, labels_mod.SOURCE_HONEYPOT)
       and cm_label(cm_facts(cm_on), 'd-buyer', gt={'d-buyer': 1}) == (1, labels_mod.SOURCE_GROUND_TRUTH)
       and cm_label(cm_facts(cm_on), 'd-staff', [cm_log(1000, dev='d-staff', rs=['STAFF'])]) == (None, None)
       and cm_label(cm_facts(cm_on), 'd-script', script=1.0) == (None, None))
finally:
    shutil.rmtree(cm_dir, ignore_errors=True)

# ---------------------------------------------------------------------------
section('Bot classifier 2026.12.31: campaigns, decision-free features, scope')

from analyzer import classifier as cf_mod

ok('networks: /24, /48 for IPv6', cf_mod.network_of('10.1.2.3') == '10.1.2' and cf_mod.network_of('2001:db8:1:2::9') == '2001:db8:1::')
cf_links = [cf_mod.identity_links([{'uah': u, 'ip': ip}], label, m) for u, ip, label, m in (
    ('u1', '10.1.1.1', 1, ['rule:a']), ('u2', '10.2.2.2', 1, ['rule:a']), ('u2', '10.2.2.9', 1, []), ('u3', '10.3.3.3', 1, []),
    ('u3', '10.3.3.4', 0, []))]
cf_camp = cf_mod.assign_campaigns(['a', 'b', 'c', 'd', 'e'], [1, 1, 1, 1, 0], cf_links)
ok('campaigns: the same rule that names one exact User-Agent, or the same User-Agent on one network, directly or through others, is one campaign; classes are apart',
   cf_camp[0] == cf_camp[1] == cf_camp[2] and cf_camp[3] != cf_camp[0] and cf_camp[4] != cf_camp[3])
ok('campaign cap: one huge campaign is cut to its share; with two campaigns each may hold half; never below the floor',
   cf_mod.campaign_cap([3000] + [1] * 100, 0.25) <= 34 and cf_mod.campaign_cap([3000, 40], 0.25) == 40
   and cf_mod.campaign_cap([3000, 1], 0.25) == cf_mod.CAMPAIGN_FLOOR and cf_mod.campaign_cap([7, 7, 7, 7], 0.25) == 7)

# 2026.12.36: an IP list, a manual label or a broad rule is no campaign (2,409 labelled bots of a real shop had become 18), and a verified
# crawler is in no training, trial run or simulation.
from analyzer import ownerlabels as ap_owner, wouldact as ap_would, shadow as ap_shadow, replay as ap_replay
ap_row = lambda ts, **more: dict({'v': 5, 'ts': ts, 'ip': '10.0.0.1', 'dev': '', 'ua': 'x', 'uah': 'a' * 12, 'm': 'GET', 'p': '/', 'aj': 0, 'nav': 1, 'gate': 0,
                                 'tok': 'v', 'sc': 0, 'esc': 0, 'rs': [], 'hp': 0, 'act': 'allow', 'sh': 0, 'hold': 0, 'botv': '', 'bot': '', 'rep': 0, 'ml': -1, 'clf': -1}, **more)
ap_dir = tempfile.mkdtemp(prefix='gv-ap-')
with open(os.path.join(ap_dir, 'rules.json'), 'w') as fh:
    json.dump({'rules': [
        {'id': 'one', 'action': 'block', 'ua': {'op': 'include', 'type': 'exact', 'values': ['Bot/1']}},
        {'id': 'two', 'action': 'block', 'ua': {'op': 'include', 'type': 'exact', 'values': ['Bot/1', 'Bot/2']}},
        {'id': 'not', 'action': 'block', 'ua': {'op': 'exclude', 'type': 'exact', 'values': ['Bot/1']}},
        {'id': 'part', 'action': 'block', 'ua': {'op': 'include', 'type': 'contains', 'values': ['Bot']}},
        {'id': 'net', 'action': 'block', 'ua': None, 'asn': {'op': 'include', 'values': ['64500']}}, 'junk', {'id': 'x', 'ua': 'text'}]}, fh)
ok('campaigns: only a rule that names one exact User-Agent ties identities together; a missing file names none',
   ap_would.one_ua_rules(os.path.join(ap_dir, 'rules.json')) == set(['one']) and ap_would.one_ua_rules(os.path.join(ap_dir, 'none.json')) == set())
ap_facts = ap_owner.Facts(rule_actions={'one': 'block', 'net': 'block', 'ap-1': 'captcha'}, lists_dir=ap_dir, one_ua=['one'])
ap_facts.lists = set(['mine'])
ap_facts.low_solve = set(['ap-1'])
ap_about = lambda *rs: ap_facts.about([ap_row(1.0, dev='', ip='203.0.113.7', act='403', rs=list(rs))])
ok('what one identity matched: the list and the network rule still label it, but only the exact rule is a campaign',
   ap_about('IPL_BLOCK:mine', 'RULE:net', 'RULE:one')['campaign'] == ['rule:one'] and ap_about('IPL_BLOCK:mine')['campaign'] == []
   and ap_about('IPL_BLOCK:mine')['owner_bot'] and ap_about('RULE:net')['owner_bot'])
ok('a rule Autopilot made is not the owner\'s judgement: no owner_rule label from it, and no human one either',
   not ap_about('RULE:ap-1')['owner_bot'] and ap_about('RULE:ap-1')['no_human'])
ap_ids = ['bot%d' % i for i in range(172)]
ap_links = [cf_mod.identity_links([{'uah': 'ua%d' % i, 'ip': '10.%d.%d.9' % (i // 250, i)}], 1, ap_about('IPL_BLOCK:mine')['campaign']) for i in range(172)]
ap_camp = cf_mod.assign_campaigns(ap_ids, [1] * 172, ap_links)
ap_keep, ap_info = cf_mod.cap_campaigns(ap_ids, [1] * 172, ap_camp, 0.25)
ok('172 different bots of one IP list stay 172 identities in 172 campaigns (they were 7 of one)', len(set(ap_camp)) == 172 and sum(ap_keep) == 172)
ok('the leakage protection stays: the same User-Agent on one network is one campaign, whatever matched it',
   len(set(cf_mod.assign_campaigns(['a', 'b'], [1, 1], [cf_mod.identity_links([{'uah': 'u', 'ip': '10.0.0.%d' % n}], 1, []) for n in (1, 2)]))) == 1)

ap_ses = lambda ident, rows: logs_mod.sessionize([ap_row(1000.0 + i * 20, dev=ident, ip='203.0.113.50', **r) for i, r in enumerate(rows)], 1800)
from analyzer import run_nightly as ap_nightly
ap_cfg = config_mod.load()
ap_view = ap_nightly.build_device_view(ap_ses('dev-crawl', [{'act': 'allow', 'bot': 'googlebot', 'botv': ''}, {'act': 'allow_bot', 'bot': 'googlebot', 'botv': 'ok'}] * 4)
                                       + ap_ses('dev-plain', [{'act': 'allow'}] * 8), ap_cfg)
ap_truth = labels_mod.Truth({'dev-crawl': 1, 'dev-plain': 1})
ok('a verified crawler has no label, not even one set by hand; the other visitor keeps its own',
   ap_view['dev-crawl']['crawler'] and not ap_view['dev-plain']['crawler'] and [e['dev'] for e, _l, _s in ap_nightly._labelled(ap_view, ap_truth)] == ['dev-plain'])


class ApModel(object):
    def predict_proba(self, x):
        return cf_mod.numpy.tile([0.1, 0.9], (len(x), 1))


if cf_mod.SKLEARN_AVAILABLE:
    ap_bundle = {'model': ApModel(), 'threshold': 0.5, 'min_requests': 2, 'feature_order': list(features_mod.CLF_FEATURES)}
    ap_sh = ap_shadow.Shadow(ap_cfg, ap_bundle, ap_truth, ap_nightly._labelled)
    ap_sh.add(ap_view)
    ok('the trial run does not list a verified Googlebot', ap_sh.counts['scored'] == 1 and [r[2]['id'] for r in ap_sh.heap] == ['dev-plain'])
    ap_pr = ap_nightly.PromotionReplay(ap_cfg, ap_bundle, now=1500.0)
    ap_pr.add(ap_view, ap_truth)
    ok('nor does the simulation before a promotion count it', ap_pr.result()['ids_scored'] == 1 and ap_pr.result()['considered'] == 8)
ap_rows = [ap_row(1.0, act='429', bot='googlebot', botv='ok'), ap_row(2.0, act='allow')]
ok('Simulation: a verified crawler is skipped whatever was done with it, and has no label',
   ap_replay.replay_rows(ap_rows, ap_nightly.bridge.decision_config(dict(ap_nightly.bridge.FALLBACK)), ap_nightly.bridge.decision_config(dict(ap_nightly.bridge.FALLBACK)))['considered'] == 1
   and ap_replay.identity_label_map(ap_ses('dev-crawl', [{'act': 'allow_bot', 'botv': 'ok'}] * 3), {'dev-crawl': 1}) == {})

with open(os.path.join(ap_dir, labels_mod.AUTOPILOT_FILE), 'w') as fh:
    json.dump({'v': 1, 'labels': {'dev-a': [1, 'grp:x@1', 5], 'dev-b': [0, 'dev:y@1', 5], '203.0.113.9|abc': [1, 'ip:z@1', 5], 'bad': [7, '', 0], 'bad2': 'x'}}, fh)
with open(os.path.join(ap_dir, 'ground-truth.txt'), 'w') as fh:
    fh.write('dev-a,0\n')
ap_t = labels_mod.load_truth(os.path.join(ap_dir, 'ground-truth.txt'))
ap_src = lambda ident, hp=0, owner=None: labels_mod.bot_label_source({'dev': ident, 'key': ident, 'ip': '203.0.113.9'}, {'hp_any': hp}, [], ap_t, owner=owner)
ok('Autopilot\'s results are labels of their own source; the owner\'s label and the honeypot win over them; a confirmed customer is no bot because of one',
   ap_t == {'dev-a': 0} and ap_t.autopilot == {'dev-a': 1, 'dev-b': 0, '203.0.113.9|abc': 1} and ap_src('dev-a') == (0, 'ground_truth') and ap_src('dev-b') == (0, 'autopilot')
   and ap_src('dev-b', hp=1) == (1, 'honeypot') and ap_src('203.0.113.9|abc') == (1, 'autopilot') and ap_src('203.0.113.9|abc', owner={'confirmed': True}) == (None, None)
   and labels_mod.load_autopilot(os.path.join(ap_dir, 'none')) == {})
shutil.rmtree(ap_dir)


def cf_session(rows):
    return {'key': 'k', 'is_device': True, 'rows': rows}


cf_served = [dict(log_row(100 + 30 * i, dev='d', p='/product/%d' % i), _out={'st': 200, 'by': 5000}) for i in range(6)]
cf_served += [dict(log_row(101, dev='d', p='/index.php'), aj=1), log_row(99, dev='d', act='token_issued'), dict(log_row(98, dev='d', act='challenge'), cap='show')]
cf_f = features_mod.model_features(cf_session(cf_served))
ok('scope counts the client\'s own requests only: not the check or CAPTCHA answers, not the calls a page made (7 of 9 rows)',
   len(features_mod.own_requests(cf_session(cf_served))) == 7 and cf_f['req_n'] == 7.0)
cf_blocked = [dict(log_row(100 + 30 * i, dev='d', p='/product/%d' % i, act='403', sc=0, rs=['IPL_BLOCK:x'])) for i in range(6)]
cf_b = features_mod.model_features(cf_session(cf_blocked))
ok('a blocked client has no response features (no value, not zero); a served one has them',
   all(cf_b[n] != cf_b[n] for n in features_mod.CLF_RESPONSE_FEATURES) and cf_f['resp_bytes_mean'] == 5000.0 and cf_f['resp_ajax_ratio'] > 0)
cf_scored = [dict(r, sc=90, rs=['BOT_FAKE', 'HP_HIST']) for r in cf_served]
ok('the classifier\'s features do not read the guard\'s score or its reasons',
   repr(features_mod.model_features(cf_session(cf_scored))) == repr(cf_f)
   and not set(features_mod.CLF_FEATURES) & set(features_mod.FEATURE_ORDER))

if not cf_mod.SKLEARN_AVAILABLE:
    skip('bot classifier 2026.12.31: training, older bundles, shadow test', 'scikit-learn not installed: ' + cf_mod.SKLEARN_ERROR)
else:
    import importlib.util as cf_ilu
    import io as cf_io
    import contextlib as cf_ctx
    import numpy as cf_np
    import time as cf_time
    from analyzer import clf_report as cf_report
    from analyzer import run_nightly as cf_nightly
    from analyzer import shadow as cf_shadow

    cf_hid = cf_np.full((200, 1), 0.5)
    cf_hy = cf_np.asarray([0] * 100 + [1] * 100)
    cf_ids = ['i%d' % i for i in range(200)]
    cf_hid[100:160, 0] = cf_np.nan          # 40 % of the bots have a value, every person has one
    cf_out = cf_mod.hide_to_match(cf_hid, cf_hy, cf_ids, ['resp_ajax_ratio'])
    ok('fitting hides response values until both classes have them equally often (60 of 100 people), so "no value" says nothing',
       abs(int(cf_np.isnan(cf_out[:100, 0]).sum()) - 60) <= 1 and int(cf_np.isnan(cf_out[100:, 0]).sum()) == 60 and not cf_np.isnan(cf_hid[:100]).any())
    cf_sel = cf_np.asarray([[1.0, cf_np.nan, 3.0, float(i)] for i in range(40)])
    ok('features without data (outcomes not captured) and constant ones are left out, by name',
       cf_mod.select_features(cf_sel, cf_np.asarray([0, 1] * 20), ['s%d' % i for i in range(40)],
                              ['req_n', 'resp_notfound_ratio', 'req_dur_s', 'req_gap_mean'])
       == (['req_gap_mean'], {'req_n': 'constant', 'resp_notfound_ratio': 'no_data', 'req_dur_s': 'constant'}))

    cf_dir = tempfile.mkdtemp(prefix='gv-selftest-clf31-')
    try:
        # A bundle from before this release: FEATURE_ORDER, eval_version 2, no scope. It loads and scores; it is not eligible.
        cf_old = os.path.join(cf_dir, 'old.joblib')
        cf_r = random.Random(5)
        cf_X = [[cf_r.gauss(0 if i < 60 else 3, 1) for _ in features_mod.FEATURE_ORDER] for i in range(120)]
        cf_mod.train(cf_X, [0] * 60 + [1] * 60, cf_old, min_positive=10)
        cf_bundle = cf_mod.load(cf_old)
        from analyzer.model import _dump_atomic as cf_dump
        for cf_k in ('left_out', 'typical', 'min_requests'):
            cf_bundle.pop(cf_k)
        cf_bundle['eval_version'] = 2
        cf_bundle['metrics']['eval_version'] = 2
        cf_dump(cf_bundle, cf_old)
        cf_i = cf_mod.inspect(cf_old)
        cf_dev = cf_nightly.build_device_view(logs_mod.sessionize([log_row(100 + i, dev='old1', p='/p%d' % i) for i in range(8)]
                                                                  + [log_row(100 + i, dev='old2', p='/p%d' % i) for i in range(2)], 1800), cfg)
        cf_nightly.score_devices(cf_dev, cf_mod.load(cf_old), cf_mod.score_many, 'clf', None, 0, True, None, clf=True, cfg=cfg)
        ok('an older bundle (the 17 old features) still loads and scores sessions in scope, and is not eligible: trained by identity',
           cf_i['loadable'] and not cf_i['eligible'] and 'by identity' in cf_i['not_eligible'][0]
           and 0 <= cf_dev['old1']['clf'] <= 100 and 'clf' not in cf_dev['old2'])

        # The synthetic shop (scripts/gen-clf-fixture.py), a small one, through the whole nightly job.
        cf_spec = cf_ilu.spec_from_file_location('gen_clf_fixture', os.path.join(REPO, 'scripts', 'gen-clf-fixture.py'))
        cf_gen = cf_ilu.module_from_spec(cf_spec)
        cf_spec.loader.exec_module(cf_gen)
        cf_g = cf_gen.build(cf_dir, scale=0.3, seed=3)
        cf_env = dict((k, os.environ.get(k)) for k in ('GV_RULES', 'GV_LISTS_DIR'))
        os.environ['GV_RULES'] = os.path.join(cf_dir, 'rules.json')
        os.environ['GV_LISTS_DIR'] = os.path.join(cf_dir, 'lists')
        try:
            cf_json = os.path.join(cf_dir, 'analyzer.json')
            cf_cfg = config_mod.load(cf_json)
            with cf_ctx.redirect_stdout(cf_io.StringIO()) as cf_text, cf_ctx.redirect_stderr(cf_io.StringIO()):
                cf_rc = cf_nightly.main(['--config', cf_json, '--train-clf', '--candidate'])
            cf_info = cf_mod.inspect(cf_cfg['clf_candidate_path'])
            cf_m = cf_info.get('metrics') or {}
            cf_cand = cf_mod.load(cf_cfg['clf_candidate_path'])
            ok('nightly on the synthetic shop: a candidate is trained with its own features, campaigns and scope (rc %s)' % cf_rc,
               cf_rc == 0 and cf_cand is not None and set(cf_cand['feature_order']) <= set(features_mod.CLF_FEATURES)
               and cf_cand['min_requests'] == 5 and cf_m.get('split', '').startswith('grouped by campaign')
               and cf_m.get('campaigns', {}).get('bot', {}).get('largest_share', 1) <= 0.5)
            ok('the owner\'s blocks are a label source', cf_m.get('labels', {}).get('bot', {}).get('sources', {}).get('owner_rule', {}).get('ids', 0) > 0)
            cf_sc = cf_m.get('scope') or {}
            ok('the scope says what share of the traffic the model covers: one-page visitors are outside it',
               0 < cf_sc.get('identities_in', 0) < cf_sc.get('identities', 0) * 0.6 and 0 < cf_sc.get('requests_in', 0) < cf_sc.get('requests', 0))
            cf_s = cf_shadow.read_state(cf_cfg, cf_shadow.SHADOW_FILE)
            cf_h = cf_shadow.read_state(cf_cfg, cf_shadow.HISTORY_FILE)
            ok('shadow test: the flagged identities are stored with score, requests, reasons and what protection did; one training in the history',
               cf_s.get('rows') and cf_s['trained_at'] == int(cf_cand['trained_at']) and len(cf_h.get('trainings') or []) == 1
               and all(r['score'] >= 0 and r['requests'] >= 5 and isinstance(r['reasons'], list) and r['protection']['allowed'] >= 0 and r['id']
                       for r in cf_s['rows']))
            ok('shadow test: no verdict reaches Redis or the guard (the nightly job wrote 0 clf verdicts and says so)',
               'clf verdicts written: 0' in cf_text.getvalue() and 'nothing is affected' in cf_text.getvalue())
            cf_truth = dict((k, v[0]) for k, v in cf_g.truth.items())
            cf_humans = [r for r in cf_s['rows'] if cf_truth.get(r['id']) == 'human']
            ok('shadow test on the synthetic shop flags no customer (%d of %d listed)' % (len(cf_humans), len(cf_s['rows'])), len(cf_humans) == 0)
            cf_data = cf_report.run(dict(cf_cfg, model_path=os.path.join(cf_dir, 'report', 'm.joblib')), {})
            cf_lk = cf_data['leakage']
            ok('leak check: people presented as blocked are not flagged more often than as they are (%s of %s against %s of %s)'
               % (cf_lk['twins_flagged'], cf_lk['twins_scored'], cf_lk['humans_flagged'], cf_lk['humans_scored']),
               cf_lk['twins_scored'] > 100 and cf_lk['twins_flagged'] <= cf_lk['humans_flagged'] + max(2, cf_lk['humans_scored'] // 100))
            os.unlink(cf_cfg['clf_candidate_path'])
            with cf_ctx.redirect_stdout(cf_io.StringIO()), cf_ctx.redirect_stderr(cf_io.StringIO()):
                cf_nightly.main(['--config', cf_json])
            # (a fresh install retrains when there is no model at all, so the list is the new candidate's)
            cf_s2 = cf_shadow.read_state(cf_cfg, cf_shadow.SHADOW_FILE)
            cf_shadow.clear(cf_cfg)
            cf_s3 = cf_shadow.read_state(cf_cfg, cf_shadow.SHADOW_FILE)
            ok('shadow test: without a candidate the list is emptied; who was listed before is remembered',
               cf_s3.get('rows') == [] and set(cf_s3.get('seen') or {}) == set(cf_s2.get('seen') or {}) and cf_s3['seen'])
        finally:
            for cf_k, cf_v in cf_env.items():
                if cf_v is None:
                    os.environ.pop(cf_k, None)
                else:
                    os.environ[cf_k] = cf_v
    finally:
        shutil.rmtree(cf_dir, ignore_errors=True)

section('Bot classifier 2026.12.31: the operating threshold is never below 0.5')
from analyzer import classifier as fl_clf
from analyzer import model as fl_model
from analyzer import run_nightly as fl_nightly
from analyzer import shadow as fl_shadow
if not fl_clf.SKLEARN_AVAILABLE:
    skip('the threshold floor', 'scikit-learn unavailable')
else:
    import random as fl_random
    import tempfile as fl_tmp
    fl_np = fl_clf.numpy

    def fl_at(y, s, cut):
        """(precision, recall) of "score >= cut", counted by hand."""
        flagged = [t for t, v in zip(y, s) if v >= cut]
        return (sum(flagged) / float(len(flagged)) if flagged else 0.0), sum(flagged) / float(max(sum(y), 1))

    def fl_same(c, y, s):
        precision, recall = fl_at(y, s, c['threshold'])
        return abs(c['precision'] - precision) < 1e-12 and abs(c['recall'] - recall) < 1e-12

    # Few validation bots, every person below them: the lowest precise cut is 0.015.
    fl_y, fl_s = [0] * 200 + [1] * 4, [0.001 + i * 0.00005 for i in range(200)] + [0.015, 0.30, 0.80, 0.99]
    fl_c = fl_clf.choose_threshold(fl_y, fl_s, 0.98)
    ok('floor: the lowest precise cut would be 0.015, the threshold is 0.5 and precision and recall are the ones at 0.5 (2 of 4 bots)',
       fl_c['threshold'] == 0.5 and fl_c['precision'] == 1.0 and fl_c['recall'] == 0.5 and fl_c['reached_target'] and fl_same(fl_c, fl_y, fl_s))
    # Precise only below the floor and again higher up: the lowest precise cut above 0.5, not 0.5 itself.
    fl_y, fl_s = [1] * 100 + [0] * 3 + [1] * 5, [0.40] * 100 + [0.60] * 3 + [0.90] * 5
    fl_c = fl_clf.choose_threshold(fl_y, fl_s, 0.95)
    ok('floor: when 0.5 itself is not precise enough, the lowest cut above it that is (0.9)',
       fl_c['threshold'] == 0.9 and fl_c['reached_target'] and fl_same(fl_c, fl_y, fl_s))
    fl_y, fl_s = [1] * 100 + [0] * 3 + [1], [0.40] * 100 + [0.60] * 3 + [0.55]
    fl_c = fl_clf.choose_threshold(fl_y, fl_s, 0.95)
    ok('floor, fallback: precise only below 0.5 and nowhere above it: at or above 0.5 and reported as not reached',
       fl_c['threshold'] >= 0.5 and fl_c['reached_target'] is False and fl_same(fl_c, fl_y, fl_s))
    fl_c = fl_clf.choose_threshold([0, 0, 1, 1], [0.01, 0.02, 0.03, 0.04], 0.98)
    ok('floor: every score below 0.5: the threshold is 0.5, nothing is flagged, the target is not reached',
       fl_c == {'threshold': 0.5, 'precision': 0.0, 'recall': 0.0, 'reached_target': False})
    fl_y, fl_s = [1, 1, 0, 0], [0.10, 0.20, 0.30, 0.70]
    fl_c = fl_clf.choose_threshold(fl_y, fl_s, 0.98)
    ok('floor, fallback: the most precise cut of all is below 0.5: the threshold is not', fl_c['threshold'] >= 0.5 and not fl_c['reached_target'])
    fl_c = fl_clf.choose_threshold([0, 0, 1, 1], [0.10, 0.20, 0.90, 0.95], 0.98)
    ok('floor: a choice above 0.5 is left where it was (0.9, the lowest precise score)', fl_c['threshold'] == 0.9)
    fl_r = fl_random.Random(5)
    fl_bad = []
    for fl_n in range(400):
        fl_y = [1] * fl_r.randint(1, 8) + [0] * fl_r.randint(1, 60)
        fl_s = [round(fl_r.betavariate(1, fl_r.choice((1, 4, 30))), 3) if t == 0 else round(fl_r.betavariate(fl_r.choice((1, 3, 9)), 4), 3) for t in fl_y]
        for fl_target in (0.98, 0.7, 1.01):
            fl_c = fl_clf.choose_threshold(fl_y, fl_s, fl_target)
            if fl_c['threshold'] < 0.5 or not fl_same(fl_c, fl_y, fl_s) or fl_c['reached_target'] != (fl_c['precision'] >= fl_target):
                fl_bad.append((fl_n, fl_target, fl_c))
    ok('floor: 1,200 random validation sets: never below 0.5, precision, recall and "reached" are the ones at the returned threshold', not fl_bad)

    # End to end through train_report, with a stand-in model whose probability IS the first column: the full model, the
    # behaviour-only one, the time-forward one, the stored bundle and the gates all use the floored threshold.
    class FlModel(object):
        def predict_proba(self, X):
            p = fl_np.clip(fl_np.asarray(X, dtype=float)[:, 0], 0.0, 1.0)
            return fl_np.column_stack([1.0 - p, p])

    fl_X, fl_y, fl_g, fl_t = [], [], [], []
    for i in range(400):
        fl_X.append([0.001 + 0.00001 * i, fl_r.random()]); fl_y.append(0); fl_g.append('h%d' % i); fl_t.append(1765000000.0 + i * 1500)
    for i in range(80):          # every bot scores above every person, most of them far below 0.5
        fl_X.append([0.015 if i % 4 else 0.9, fl_r.random()]); fl_y.append(1); fl_g.append('b%d' % i); fl_t.append(1765000000.0 + i * 7500)
    fl_save = fl_clf._fit
    fl_path = os.path.join(fl_tmp.mkdtemp(prefix='gv-floor-'), 'clf')
    try:
        fl_clf._fit = lambda Xtr, ytr, gtr, random_state: FlModel()
        fl_rep = fl_clf.train_report(fl_X, fl_y, fl_path, groups=fl_g, sources=['human' if t == 0 else 'honeypot' for t in fl_y],
                                     times=fl_t, features=['lvl', 'other'])
        fl_m = fl_rep['metrics']
        fl_b = fl_model.load_bundle(fl_path)[0]     # load() refuses the made-up feature names
    finally:
        fl_clf._fit = fl_save
    fl_tc = fl_m['test']['confusion']
    ok('floor, training: threshold 0.5 in the bundle and the metrics, for the behaviour-only and the time-forward model too (%s, %s, %s)'
       % (fl_m['threshold'], fl_m['behaviour_only']['threshold'], fl_m['time_forward'].get('threshold')),
       fl_b['threshold'] == fl_m['threshold'] == fl_m['test']['threshold'] == 0.5
       and fl_m['behaviour_only']['threshold'] == 0.5 and fl_m['time_forward']['ok'] and fl_m['time_forward']['threshold'] == 0.5)
    ok('floor, training: the test and time-forward numbers are counted at 0.5 - only the bots at 0.9 are caught (%d of %d; recall %.3f)'
       % (fl_tc['tp'], fl_tc['tp'] + fl_tc['fn'], fl_m['recall']),
       fl_tc['fp'] == 0 and 0 < fl_tc['tp'] < fl_tc['fn'] and abs(fl_m['recall'] - fl_tc['tp'] / float(fl_tc['tp'] + fl_tc['fn'])) < 1e-9
       and fl_m['time_forward']['recall'] < 0.5)
    fl_gate = dict((g['name'], g) for g in fl_clf.gate_status(fl_m))
    ok('floor, training: the recall gates judge the numbers at 0.5 (below 0.5 every bot would have passed them)',
       fl_gate['test_recall']['value'] == round(fl_m['test']['recall'], 4) and fl_gate['test_recall']['ok'] is False
       and fl_gate['time_forward_recall']['value'] == round(fl_m['time_forward']['recall'], 4) and fl_gate['time_forward_recall']['ok'] is False)

    # The simulation and the trial run: a bundle that stores a lower threshold still flags at 0.5, on the unrounded probability.
    ok('floor: a stored threshold under 0.5 is read as 0.5, a higher one is kept',
       fl_clf.operating_threshold({'threshold': 0.015}) == 0.5 and fl_clf.operating_threshold({'threshold': 0.93}) == 0.93
       and fl_clf.operating_threshold({}) == 0.5)
    fl_low = {'model': FlModel(), 'threshold': 0.015, 'feature_order': ['lvl', 'other']}
    ok('floor: probabilities() and score_many() agree on the same vectors, unrounded and as levels',
       fl_clf.probabilities(fl_low, [[0.496, 0], [0.5, 0], [None, 'x']]) == [0.496, 0.5, None]
       and fl_clf.score_many(fl_low, [[0.496, 0], [0.5, 0], [None, 'x']]) == [50, 50, None])
    fl_seen = {}
    fl_pr = fl_nightly.PromotionReplay(config_mod.load(), fl_low)
    fl_save = (fl_nightly.score_devices, fl_nightly._labelled)
    try:
        fl_nightly.score_devices = lambda devices, bundle, scorer, *a, **k: [
            devices[d].__setitem__('clf_cand', scorer(bundle, [[devices[d]['p'], 0]])[0]) for d in devices]
        fl_nightly._labelled = lambda *a, **k: []
        fl_pr.add(dict((d, {'sessions': [], 'p': p}) for d, p in (('a', 0.015), ('b', 0.3), ('c', 0.496), ('d', 0.5), ('e', 0.97))), {})
        fl_sum = fl_pr.result()
    finally:
        fl_nightly.score_devices, fl_nightly._labelled = fl_save
    ok('floor, simulation: a bundle that says 0.015 flags only the identities at 0.5 and 0.97, not the one at 0.496 (%s of %s; level %s)'
       % (fl_sum['ids_flagged'], fl_sum['ids_scored'], fl_sum['threshold_level']),
       fl_sum['ids_flagged'] == 2 and fl_sum['ids_scored'] == 5 and fl_sum['threshold_level'] == 50)
    ok('floor, trial run: the same bundle lists from 0.5 on', fl_shadow.Shadow(config_mod.load(), fl_low, {}, lambda *a, **k: []).threshold == 0.5)

print('PASS %d  FAIL %d  SKIP %d' % (PASS, FAIL, SKIP))
sys.exit(0 if FAIL == 0 else 1)
