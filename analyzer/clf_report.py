#!/usr/bin/env python3
"""What the bot classifier's labels and features look like, and whether the model reads the guard's own decision.

    python3 analyzer/clf_report.py [--config FILE] [--log-dir DIR] [--ground-truth FILE] [--min-requests N] [--json]

Read only: it reads the logs of the training window and trains throwaway models in memory. It writes no model, no verdict
and no status file.

First how much of the traffic the classifier covers (sessions of at least clf_min_requests requests). Then per label source
identities, campaigns, sessions, requests per session, the share of blocked requests and the recall (bot sources) or the
false-positive share (human sources), each identity scored by a model that never saw its campaign (grouped K-fold, the same
inputs as training). --min-requests 1 puts every session in scope, for comparison. Then the leakage check: how well the share of blocked requests ALONE separates the labelled bots from the
labelled people, and how many held-out people the model flags when their sessions are presented as the guard would have
left them had it blocked them ("blocked twin").
"""

from __future__ import print_function

import argparse
import json
import os
import shutil
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

if __name__ == '__main__':
    sys.dont_write_bytecode = True
    os.umask(0o022)

from analyzer import classifier as clf_mod
from analyzer import config as config_mod
from analyzer import features as features_mod
from analyzer import labels as labels_mod
from analyzer import run_nightly as nightly

FOLDS = 5
BLOCKED_ACTS = ('403', '429', 'challenge')      # not 404_hp: the honeypot request is the label itself
HANDSHAKE_ACTS = ('token_issued', 'nonce_bad', 'nonce_replay', 'pow_bad', 'mint_limited')


def is_blocked(row):
    """The guard did not let this request through to the shop (a shadow row was served)."""
    return int(row.get('sh') or 0) != 1 and str(row.get('act') or '') in BLOCKED_ACTS


def as_blocked(rows):
    """The same visitor had the guard blocked it: every request answered 403 by an IP block list (nothing is scored, so no
    score and no reason), so no page ever loaded and made its own calls, and nothing came back to record."""
    out = []
    for row in rows:
        if str(row.get('act') or '') in HANDSHAKE_ACTS or int(row.get('aj') or 0) == 1:
            continue
        twin = dict(row, act='403', sh=0, rs=['IPL_BLOCK:twin'], sc=0, tok='', _out=None)
        out.append(twin)
    return out


def collect(spool, cfg, ground_truth, facts=None):
    """(records, scope): one record per labelled identity with a session in scope: label, source, links, sessions in scope."""
    out = []
    scope = nightly.new_scope(cfg['clf_min_requests'])
    for rows in spool.buckets():
        devices = nightly.build_device_view(nightly.logs_mod.sessionize(rows, cfg['session_gap_s']), cfg)
        inside = dict((key, nightly.count_scope(scope, entry)) for key, entry in devices.items())
        for entry, label, source in nightly._labelled(devices, ground_truth, cfg.get('purchase_routes'), facts):
            key = entry['sessions'][0]['key']
            sessions = [s for s, ok in zip(entry['sessions'], inside[key]) if ok]
            if not sessions:
                continue
            all_rows = [r for s in entry['sessions'] for r in s['rows']]
            links = clf_mod.identity_links(all_rows, label, (entry.get('owner') or {}).get('matches') or ())
            out.append({'id': key, 'label': label, 'source': source, 'links': links, 'sessions': sessions})
    out.sort(key=lambda r: r['id'])
    camps = clf_mod.assign_campaigns([r['id'] for r in out], [r['label'] for r in out], [r['links'] for r in out])
    for rec, camp in zip(out, camps):
        rec['campaign'] = camp
    return out, scope


def vector(session, cfg):
    """The classifier's input for one session."""
    return features_mod.model_inputs(session, features_mod.CLF_FEATURES, cfg.get('path_listing'), cfg.get('path_detail'))


def twin_vector(session, cfg):
    rows = as_blocked(session.get('rows') or [])
    if not rows:
        return None
    return vector(dict(session, rows=rows), cfg)


def cross_validate(records, cfg):
    """Out-of-fold scores: {identity: (flagged, twin_flagged or None)}; {} when a class has too few campaigns to hold any out."""
    import numpy
    X, y, groups, idents, owner = [], [], [], [], []
    for i, rec in enumerate(records):
        for session in rec['sessions']:
            X.append(vector(session, cfg))
            y.append(rec['label'])
            groups.append(rec['campaign'])
            idents.append(rec['id'])
            owner.append((i, session))
    if not X:
        return {}
    matrix, target = numpy.asarray(X, dtype=float), numpy.asarray(y, dtype=int)
    garr, iarr = numpy.asarray(groups), numpy.asarray(idents)
    keep, _info = clf_mod.cap_campaigns(iarr, target, groups, cfg['clf_max_campaign_share'])
    keep = numpy.asarray(keep, dtype=bool)
    names = list(features_mod.CLF_FEATURES)
    rng = numpy.random.RandomState(0)
    fold_of = {}
    for cls in (0, 1):
        ids = sorted(set(garr[target == cls].tolist()))
        if len(ids) < clf_mod.MIN_IDS_PER_CLASS:
            return {}
        rng.shuffle(ids)
        for k, g in enumerate(ids):
            fold_of[g] = k % min(FOLDS, len(ids))
    folds = numpy.asarray([fold_of[g] for g in groups])
    out = {}
    for k in range(folds.max() + 1):
        test = numpy.flatnonzero(folds == k)
        rest = numpy.flatnonzero((folds != k) & keep)
        split = clf_mod.grouped_split(target[rest], garr[rest], val_size=0.25, test_size=0.0001)
        if not len(test) or split is None:
            continue
        train = rest[numpy.concatenate([split[0], split[2]])]
        val = rest[split[1]]
        used, _left = clf_mod.select_features(matrix[rest], target[rest], iarr[rest], names)
        cols = [names.index(n) for n in used]
        model = clf_mod._fit(clf_mod.hide_to_match(matrix[train][:, cols], target[train], iarr[train], used), target[train], iarr[train], 0)
        _ids, yv, sv = clf_mod.identity_scores(model.predict_proba(matrix[val][:, cols])[:, 1], target[val], iarr[val])
        threshold = clf_mod.choose_threshold(yv, sv, float(cfg['clf_target_precision']))['threshold']
        for j, p in zip(test, model.predict_proba(matrix[test][:, cols])[:, 1]):
            i, session = owner[j]
            slot = out.setdefault(records[i]['id'], [False, None])
            slot[0] = slot[0] or bool(p >= threshold)
            twin = twin_vector(session, cfg) if records[i]['label'] == 0 else None
            if twin is not None:
                hit = bool(model.predict_proba(numpy.asarray([twin], dtype=float)[:, cols])[0][1] >= threshold)
                slot[1] = bool(slot[1]) or hit
    return out


def rank_auc(pos, neg):
    """The chance that a random positive has a higher value than a random negative (ties count half); None without both."""
    if not pos or not neg:
        return None
    values = sorted([(v, 1) for v in pos] + [(v, 0) for v in neg])
    total, i = 0.0, 0
    while i < len(values):
        j = i
        while j < len(values) and values[j][0] == values[i][0]:
            j += 1
        total += sum(f for _v, f in values[i:j]) * ((i + 1 + j) / 2.0)
        i = j
    n = len(pos)
    return (total - n * (n + 1) / 2.0) / (n * len(neg))


def summarise(records, scores):
    """The numbers of the report as plain data."""
    per = {}
    shares = {0: [], 1: []}
    for rec in records:
        rows = [r for s in rec['sessions'] for r in s['rows'] if str(r.get('act') or '') not in HANDSHAKE_ACTS and not features_mod.is_honeypot_row(r)]
        blocked = sum(1 for r in rows if is_blocked(r))
        slot = per.setdefault((rec['label'], rec['source']), {'ids': 0, 'campaigns': set(), 'sessions': 0, 'requests': 0,
                                                             'blocked': 0, 'scored': 0, 'flagged': 0})
        slot['ids'] += 1
        slot['campaigns'].add(rec['campaign'])
        slot['sessions'] += len(rec['sessions'])
        slot['requests'] += len(rows)
        slot['blocked'] += blocked
        if rows:
            shares[rec['label']].append(float(blocked) / len(rows))
        if rec['id'] in scores:
            slot['scored'] += 1
            slot['flagged'] += 1 if scores[rec['id']][0] else 0
    out = {'sources': [], 'leakage': {}}
    for (label, source), s in sorted(per.items(), key=lambda kv: (-kv[0][0], kv[0][1])):
        out['sources'].append({'class': 'bot' if label else 'human', 'source': source, 'identities': s['ids'],
                               'campaigns': len(s['campaigns']), 'sessions': s['sessions'],
                               'requests_per_session': round(float(s['requests']) / max(1, s['sessions']), 1),
                               'blocked_share': round(float(s['blocked']) / max(1, s['requests']), 3),
                               'scored': s['scored'], 'flagged': s['flagged']})
    auc = rank_auc(shares[1], shares[0])
    bots = [r for r in records if r['label'] == 1 and r['id'] in scores]
    heavy = set(r['id'] for r in bots if _blocked_share(r) > 0.5)
    humans = [r for r in records if r['label'] == 0 and r['id'] in scores]
    twins = [r for r in humans if scores[r['id']][1] is not None]
    out['leakage'] = {
        'blocked_share_auc': None if auc is None else round(auc, 3),
        'bots_blocked_scored': len(heavy), 'bots_blocked_flagged': sum(1 for i in heavy if scores[i][0]),
        'bots_served_scored': len(bots) - len(heavy), 'bots_served_flagged': sum(1 for r in bots if r['id'] not in heavy and scores[r['id']][0]),
        'humans_scored': len(humans), 'humans_flagged': sum(1 for r in humans if scores[r['id']][0]),
        'twins_scored': len(twins), 'twins_flagged': sum(1 for r in twins if scores[r['id']][1]),
    }
    return out


def _blocked_share(rec):
    rows = [r for s in rec['sessions'] for r in s['rows'] if str(r.get('act') or '') not in HANDSHAKE_ACTS and not features_mod.is_honeypot_row(r)]
    return float(sum(1 for r in rows if is_blocked(r))) / len(rows) if rows else 0.0


def _rate(a, b):
    return '-' if not b else '%.2f (%d of %d)' % (float(a) / b, a, b)


def text(data):
    sc = data.get('scope') or {}
    lines = []
    if sc:
        lines.append('Scope (sessions of at least %d requests): %.0f %% of requests, %d of %d sessions, %d of %d identities' % (
            sc['min_requests'], 100.0 * sc['requests_in'] / max(1, sc['requests']), sc['sessions_in'], sc['sessions'],
            sc['identities_in'], sc['identities']))
    lines += ['%-6s %-14s %10s %9s %9s %9s %8s  %s' % ('class', 'label source', 'identities', 'campaigns', 'sessions', 'req/sess', 'blocked', 'recall / false positives')]
    for s in data['sources']:
        lines.append('%-6s %-14s %10d %9d %9d %9.1f %7.0f%%  %s' % (s['class'], s['source'], s['identities'], s['campaigns'], s['sessions'],
                     s['requests_per_session'], 100 * s['blocked_share'], _rate(s['flagged'], s['scored'])))
    lk = data['leakage']
    lines.append('')
    lines.append('Does the model read "this session was blocked"?')
    lines.append('  share of blocked requests alone, bot vs human (0.5 = tells nothing, 1.0 = tells everything): %s'
                 % ('-' if lk['blocked_share_auc'] is None else '%.3f' % lk['blocked_share_auc']))
    lines.append('  recall on bot identities mostly blocked: %s; mostly served: %s'
                 % (_rate(lk['bots_blocked_flagged'], lk['bots_blocked_scored']), _rate(lk['bots_served_flagged'], lk['bots_served_scored'])))
    lines.append('  held-out people flagged as they are: %s; the same people presented as blocked: %s'
                 % (_rate(lk['humans_flagged'], lk['humans_scored']), _rate(lk['twins_flagged'], lk['twins_scored'])))
    return '\n'.join(lines)


def run(cfg, ground_truth):
    facts = nightly.owner_facts(cfg)
    spool = nightly.build_spool(cfg, [0], facts)
    try:
        records, scope = collect(spool, cfg, ground_truth, facts)
    finally:
        spool.close()
    data = summarise(records, cross_validate(records, cfg))
    data['scope'] = scope
    return data


def main(argv=None):
    ap = argparse.ArgumentParser(description='Labels, scope and leakage of the bot classifier. Read only.')
    ap.add_argument('--config', default=None)
    ap.add_argument('--log-dir', default=None)
    ap.add_argument('--ground-truth', default=None)
    ap.add_argument('--min-requests', type=int, default=None, help='the scope to measure (default: clf_min_requests)')
    ap.add_argument('--json', action='store_true')
    args = ap.parse_args(argv if argv is not None else sys.argv[1:])
    try:
        cfg = config_mod.load(args.config)
    except Exception as exc:
        print('ERROR: bad configuration: %s' % exc, file=sys.stderr)
        return 2
    if args.log_dir:
        cfg['log_dir'] = args.log_dir
    if args.min_requests:
        cfg['clf_min_requests'] = args.min_requests
    if not os.path.isdir(cfg['log_dir']):
        print('ERROR: log directory not readable: %s' % cfg['log_dir'], file=sys.stderr)
        return 2
    if not clf_mod.SKLEARN_AVAILABLE:
        print('ERROR: scikit-learn is not installed for this Python', file=sys.stderr)
        return 2
    # The spool is written to a private temporary directory, never next to the live files.
    work = tempfile.mkdtemp(prefix='clf-report-')
    try:
        cfg = dict(cfg, model_path=os.path.join(work, 'model.joblib'))
        data = run(cfg, labels_mod.load_ground_truth(args.ground_truth or cfg.get('ground_truth_path')))
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print(json.dumps(data, indent=1) if args.json else text(data))
    return 0


if __name__ == '__main__':
    sys.exit(main())
