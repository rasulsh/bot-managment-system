#!/usr/bin/env python3
"""Nightly job: sessions -> features -> reputation -> anomaly level.

Run daily. Pass --train weekly, or whenever there is no model file yet. Exits
non-zero only on its own hard failure (bad config, unreadable log dir) - a
missing Redis or a missing scikit-learn degrades and is reported.
"""

from __future__ import print_function

import argparse
import os
import random
import resource
import shutil
import sys
import time
import zlib

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

if __name__ == '__main__':
    # No bytecode, and files a manual run creates are not group-writable: a __pycache__ made under cron's umask 002 was 0775.
    sys.dont_write_bytecode = True
    os.umask(0o022)

from analyzer import classifier as clf_mod
from analyzer import config as config_mod
from analyzer import confirm as confirm_mod
from analyzer import fsmode
from analyzer import ingest as ingest_mod
from analyzer import features as features_mod
from analyzer import iplist as iplist_mod
from analyzer import jobreport
from analyzer import lowprio as lowprio_mod
from analyzer import labels as labels_mod
from analyzer import logs as logs_mod
from analyzer import model as model_mod
from analyzer import ownerlabels
from analyzer import promote as promote_mod
from analyzer import redis_io
from analyzer import snapshot as snapshot_mod
from analyzer import reputation as reputation_mod
from analyzer import replay as replay_mod
from analyzer import shadow as shadow_mod
from analyzer import bridge


# ---------------------------------------------------------------------------------------------------- bounded memory
# The window's rows are spooled into SPOOL_BUCKETS files by a hash of the identity (a device id, else address|UA hash), then each
# bucket is sessionized, featurised and reduced on its own: the identities of one bucket never appear in another, so every
# per-identity result is the one a single pass over all rows would give, while memory is one bucket (a hundredth of the window)
# plus what the training needs. Training reads a random but reproducible sample of at most TRAIN_CAP sessions (the same sample for the
# same logs); under the cap it is every session, in the original order.
SPOOL_BUCKETS = 128
SPOOL_FLUSH_ROWS = 1000
TRAIN_CAP = 200000


class Reservoir(object):
    """A uniform random sample of at most `cap` items from a stream (Algorithm R, seeded: same stream, same sample)."""

    def __init__(self, cap, seed=0):
        self.cap, self.rng, self.n, self.items = int(cap), random.Random(seed), 0, []

    def add(self, tag, payload):
        self.n += 1
        if len(self.items) < self.cap:
            self.items.append((tag, payload))
            return
        j = self.rng.randrange(self.n)
        if j < self.cap:
            self.items[j] = (tag, payload)

    def result(self):
        """The sampled payloads in tag order: the order a full pass visits them in (identity key, then session)."""
        self.items.sort(key=lambda pair: pair[0])
        return [payload for _, payload in self.items]


class Spool(object):
    """Rows partitioned by identity into compressed bucket files in a private directory (removed by close())."""

    def __init__(self, base_dir, buckets=SPOOL_BUCKETS):
        self.nb = int(buckets)
        self.dir = os.path.join(base_dir, '.nightly-spool-%d' % os.getpid())
        os.makedirs(self.dir, 0o755)
        self.buffers = [[] for _ in range(self.nb)]

    def _path(self, b):
        return os.path.join(self.dir, '%03d.dat' % b)

    def add(self, row):
        key, _is_device = logs_mod.session_key(row)
        if key in ('', '|'):
            return                                  # sessionize drops these rows too
        b = zlib.crc32(key.encode('utf-8', 'replace')) % self.nb
        self.buffers[b].append(row)
        if len(self.buffers[b]) >= SPOOL_FLUSH_ROWS:
            self._flush(b)

    def _flush(self, b):
        if self.buffers[b]:
            ingest_mod.append_frames(self._path(b), [ingest_mod.frame(self.buffers[b])])
            self.buffers[b] = []

    def seal(self):
        for b in range(self.nb):
            self._flush(b)

    def buckets(self):
        """The rows of each non-empty bucket, one bucket in memory at a time."""
        for b in range(self.nb):
            rows = []
            for frame in ingest_mod.iter_frames(self._path(b)):
                rows.extend(frame)
            if rows:
                yield rows

    def close(self):
        shutil.rmtree(self.dir, ignore_errors=True)


def remove_stale_spools(base_dir, max_age_s=86400):
    """A spool left by a run that was killed: removed once it is a day old."""
    try:
        for name in os.listdir(base_dir):
            path = os.path.join(base_dir, name)
            if name.startswith('.nightly-spool-') and os.path.isdir(path) and time.time() - os.path.getmtime(path) > max_age_s:
                shutil.rmtree(path, ignore_errors=True)
    except OSError:
        pass


def peak_rss_mb():
    return int(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss // 1024)


def owner_facts(cfg):
    """An empty ownerlabels.Facts with the shop's page sections (the panel's, else 'product' and 'category')."""
    panel = (bridge.dump_config(php=bridge.php_binary(cfg), config_path=cfg.get('guard_config_path') or None) or {}).get('panel') or {}
    return ownerlabels.Facts(sections=(panel.get('product_section') or 'product', panel.get('category_section') or 'category'),
                             main_country=cfg.get('main_country') or '')


def build_spool(cfg, count, facts=None):
    """Read the window once, in a stream, into a Spool. `count` is a one-element list that receives the number of rows; `facts`
    (ownerlabels.Facts) sees every row with its query, for the labels that need the whole window."""
    spool = Spool(ingest_mod.base_dir(cfg))
    try:
        if facts is not None:       # the shop's verified payments (analyzer/confirm.py), read before the rows they are matched to
            facts.set_marks(confirm_mod.read_marks(cfg['log_dir'], cfg['window_days']))
        routes = cfg.get('purchase_routes', labels_mod.DEFAULT_PURCHASE_ROUTES)
        for row in logs_mod.read_lines(cfg['log_dir'], cfg['window_days'], fields=logs_mod.NIGHTLY_FIELDS + ('q',)):
            count[0] += 1
            if facts is not None:
                facts.add_row(row)
            spool.add(labels_mod.mark_purchase(row, routes))   # the query becomes the small purchase marks (labels 'purchased')
        spool.seal()
        if facts is not None:
            facts.finish()
    except BaseException:
        spool.close()
        raise
    return spool


def score_devices(devices, bundle, scorer, field, write, ttl, dry_run, client, clf=False, cfg=None):
    """Set entry[field] (the highest level over the identity's sessions) with one batched scorer call; returns verdicts written.
    With `clf`, only sessions of at least the model's scope (clf_min_requests requests) are scored, with the inputs the bundle
    lists; an identity without such a session gets no level."""
    cfg = cfg or {}
    if clf:
        names = bundle.get('feature_order') or features_mod.FEATURE_ORDER
        min_requests = int(bundle.get('min_requests') or cfg.get('clf_min_requests') or 1)
    entries, vectors = [], []
    for entry in devices.values():
        if not entry['is_device'] or entry.get('holdout'):
            continue
        start = len(vectors)
        if clf:      # the classifier's own inputs, the anomaly model's are the plain ones
            vectors.extend(features_mod.model_inputs(sess, names, cfg.get('path_listing'), cfg.get('path_detail'), features=f)
                           for f, sess in zip(entry['features'], entry['sessions'])
                           if min_requests <= 1 or len(features_mod.own_requests(sess)) >= min_requests)
        else:
            vectors.extend(features_mod.feature_vector(f) for f in entry['features'])
        entries.append((entry, start, len(vectors)))
    levels = scorer(bundle, vectors) if vectors else []
    written = 0
    for entry, a, b in entries:
        got = [v for v in levels[a:b] if v is not None]
        if not got:
            continue
        entry[field] = max(got)
        if not dry_run and write(client, entry['dev'], entry[field], ttl):
            written += 1
    return written


def build_device_view(sessions, cfg):
    """Group sessions by key and attach features and labels to each device."""
    history = logs_mod.device_history(sessions)
    devices = {}
    for session in sessions:
        feats = features_mod.session_features(
            session, cfg.get('path_listing'), cfg.get('path_detail'))
        labels = features_mod.session_labels(session, history.get(session['key']))
        entry = devices.setdefault(session['key'], {
            'is_device': session['is_device'],
            'dev': session['dev'],
            'features': [],
            'labels': [],
            'sessions': [],
            'holdout': False,
            'crawler': False,
        })
        entry['features'].append(feats)
        entry['labels'].append(labels)
        entry['sessions'].append(session)
        # A row only counts as holdout when it was actually suppressed (sh == 1):
        # hold marks holdout membership for every request, but an enforced 429
        # carries hold=1 with sh=0, and rate limiting is never held out. Keying
        # off hold alone excluded devices whose traffic was in fact fully
        # enforced from their own per-device reputation.
        if any(int(r.get('hold') or 0) == 1 and int(r.get('sh') or 0) == 1
               for r in (session.get('rows') or [])):
            entry['holdout'] = True
        if any(labels_mod.is_verified_crawler(r) for r in (session.get('rows') or [])):
            entry['crawler'] = True
    return devices


_median = labels_mod.median


def _labelled(devices, ground_truth, routes=None, facts=None):
    """Yield (entry, label, source) for every labelled identity. `routes`: the purchase routes, for rows that still carry their
    query (the spool's rows carry the `buy` mark instead, labels.mark_purchase). `facts` (ownerlabels.Facts) adds the source
    'owner_rule' and keeps blocked and suspicious identities out of 'human'; entry['owner'] receives what it says. A verified crawler has no label."""
    for entry in devices.values():
        if entry.get('holdout') or entry.get('crawler'):
            continue
        rows = []
        for session in entry['sessions']:
            rows.extend(session.get('rows') or [])
        agg = reputation_mod.aggregate_labels(entry['labels'])
        median_dwell = _median([f.get('dur_s', 0.0) for f in entry['features']])
        merged = dict(entry['sessions'][0])
        merged['features'] = labels_mod.identity_features(entry['features'])
        owner = entry['owner'] = facts.about(rows) if facts is not None else None
        label, source = labels_mod.bot_label_source(merged, agg, rows, ground_truth,
                                                    session_count=len(entry['sessions']),
                                                    median_dwell=median_dwell, purchase_routes=routes, owner=owner)
        if label is None:
            continue
        yield entry, int(label), source


REPLAY_DAYS = 7


class PromotionReplay(object):
    """What promoting a classifier candidate and switching signals.clf on would have changed over the last REPLAY_DAYS days.

    Accumulated bucket by bucket in the nightly job's second pass (the spool holds the window, so nothing is read twice): each
    device is scored with the CANDIDATE (its highest session level, as score_devices writes it), its rows of the last 7 days get that
    level, and replay.replay_rows compares the guard's decision as configured now with the decision under signals.clf = true.
    Holdout rows keep what they were logged with. Stored in the candidate's metrics as `replay7`; promotion requires it.

    ids_flagged_unstopped (2026.12.19, the gate replay_adds_value): identities at or above the candidate's threshold, not labelled
    human, with at least one decision in the window that the current protection let through - logged as allowed (no rule, IP list,
    rate limit, temporary decision or score stopped it then) and allowed by the score as configured now, judged on the row as logged
    (its own clf level, not the candidate's). Holdout rows and rows that never reached the decision step do not count.
    """

    def __init__(self, cfg, bundle, now=None, facts=None):
        self.bundle = bundle
        self.cfg = cfg
        self.facts = facts
        self.since = (now or time.time()) - REPLAY_DAYS * 86400
        # Flagging compares the unrounded probability with the model's threshold: a level of 50 would include 0.495.
        self.cut = clf_mod.operating_threshold(bundle) * 100
        self.threshold = int(round(self.cut))
        guard = bridge.guard_config(cfg)
        self.source = guard.get('source', 'defaults')
        self.base = bridge.decision_config(guard)
        self.cand = bridge.decision_config(guard, {'signals.clf': True})
        self.sum = {'considered': 0, 'stricter': 0, 'movement': {}, 'human_rows': 0, 'human_newly_restricted': 0,
                    'bot_rows': 0, 'bot_newly_caught': 0, 'ids_scored': 0, 'ids_flagged': 0, 'ids_stricter': 0,
                    'human_ids_stricter': 0, 'ids_flagged_unstopped': 0}

    def _let_through(self, row):
        """True when the current protection let this decision through (see the class docstring)."""
        if int(row.get('hold') or 0) == 1 or str(row.get('act') or '') != 'allow':
            return False
        if str(row.get('ovr') or '') in replay_mod.OPERATOR_CHALLENGE:
            return False
        return replay_mod.row_decision(row, self.base)[1] == 'allow'

    def add(self, devices, ground_truth):
        unrounded = lambda bundle, vectors: [None if p is None else p * 100.0 for p in clf_mod.probabilities(bundle, vectors)]
        score_devices(devices, self.bundle, unrounded, 'clf_cand', None, 0, True, None, clf=True, cfg=self.cfg)
        labels = {}
        for entry, label, _src in _labelled(devices, ground_truth, facts=self.facts):
            labels[entry['sessions'][0]['key']] = label
        for key, entry in devices.items():
            if entry.get('crawler'):
                continue
            level = entry.get('clf_cand')
            flagged = level is not None and level >= self.cut
            if level is not None:
                self.sum['ids_scored'] += 1
                if flagged:
                    self.sum['ids_flagged'] += 1
            # A flagged identity that is not labelled human and that the current protection let through at least once.
            unstopped = False
            rows = []
            for sess in entry['sessions']:
                for row in sess.get('rows') or []:
                    if float(row.get('ts') or 0) < self.since:
                        continue
                    if flagged and not unstopped and labels.get(key) != 0 and self._let_through(row):
                        unstopped = True
                    if level is not None and int(row.get('hold') or 0) != 1:
                        row = dict(row, clf=int(round(level)))
                    rows.append(row)
            if unstopped:
                self.sum['ids_flagged_unstopped'] += 1
            if not rows:
                continue
            part = replay_mod.replay_rows(rows, self.base, self.cand, labels)
            stricter = 0
            for move, n in part['movement'].items():
                before, _, after = move.partition('->')
                self.sum['movement'][move] = self.sum['movement'].get(move, 0) + n
                if replay_mod._is_more_restrictive(before, after):
                    stricter += n
            for k in ('considered', 'human_rows', 'human_newly_restricted', 'bot_rows', 'bot_newly_caught'):
                self.sum[k] += part[k]
            self.sum['stricter'] += stricter
            if stricter:
                self.sum['ids_stricter'] += 1
                if labels.get(key) == 0:
                    self.sum['human_ids_stricter'] += 1

    def result(self):
        out = dict(self.sum)
        out.update({'days': REPLAY_DAYS, 'at': time.strftime('%Y-%m-%d %H:%M UTC', time.gmtime()), 'threshold_level': self.threshold,
                    'guard_config': self.source})
        return out


def gate_cfg(cfg):
    return clf_mod.gate_cfg_from(cfg)


def eligibility_words(eligible, failed):
    """'ELIGIBLE' or 'NOT ELIGIBLE (the failed gates)', for the nightly note."""
    return 'ELIGIBLE' if eligible else 'NOT ELIGIBLE (' + '; '.join(failed or []) + ')'


def new_progress(needed, routes=None):
    """The label progress the Models page and the dashboard show: sessions AND identities, per class and per label source, and
    (2026.12.12) the 'purchased' identities and their sessions per purchase route, in the configured order, a route nobody reached
    included (purchase_routes_ids / purchase_routes_sessions)."""
    routes = list(labels_mod.DEFAULT_PURCHASE_ROUTES if routes is None else routes)
    bot_sources = (labels_mod.SOURCE_HONEYPOT, labels_mod.SOURCE_REFUTED, labels_mod.SOURCE_AUTOPILOT, labels_mod.SOURCE_OWNER, labels_mod.SOURCE_GROUND_TRUTH)
    return {'positives': 0, 'humans': 0, 'needed': int(needed), 'positive_identities': 0, 'human_identities': 0,
            'sources': dict((s, 0) for s in bot_sources),
            'sources_ids': dict((s, 0) for s in bot_sources),
            'human_sources': {labels_mod.SOURCE_AUTOPILOT: 0, labels_mod.SOURCE_HUMAN: 0, labels_mod.SOURCE_PURCHASED: 0, labels_mod.SOURCE_GROUND_TRUTH: 0},
            'human_sources_ids': {labels_mod.SOURCE_AUTOPILOT: 0, labels_mod.SOURCE_HUMAN: 0, labels_mod.SOURCE_PURCHASED: 0, labels_mod.SOURCE_GROUND_TRUTH: 0},
            'purchase_routes_ids': dict((r, 0) for r in routes), 'purchase_routes_sessions': dict((r, 0) for r in routes)}


def count_purchase_routes(progress, entry, routes, n):
    """Add a 'purchased' identity of n sessions to every purchase route it proves (labels.purchase_proofs: a success page only after
    an earlier checkout step; an identity that reached the gateway callback and then the success page counts under both, so the routes
    can add up to more than the 'purchased' row)."""
    routes = list(labels_mod.DEFAULT_PURCHASE_ROUTES if routes is None else routes)
    rows = []
    for session in entry['sessions']:
        rows.extend(session.get('rows') or [])
    ids = progress.setdefault('purchase_routes_ids', {})
    sess = progress.setdefault('purchase_routes_sessions', {})
    for i in labels_mod.purchase_proofs(rows, routes):
        if i < len(routes):
            ids[routes[i]] = ids.get(routes[i], 0) + 1
            sess[routes[i]] = sess.get(routes[i], 0) + n


def count_label(progress, label, source, n):
    """Add one labelled identity of n sessions to the progress."""
    if label == 1:
        progress['positives'] += n
        progress['positive_identities'] += 1
        if source in progress['sources']:
            progress['sources'][source] += n
            progress['sources_ids'][source] += 1
    else:
        progress['humans'] += n
        progress['human_identities'] = progress.get('human_identities', 0) + 1
        hs = progress.setdefault('human_sources', {})
        hi = progress.setdefault('human_sources_ids', {})
        hs[source] = hs.get(source, 0) + n
        hi[source] = hi.get(source, 0) + 1


def label_note(progress, scope=None):
    """One line for the job status and the Models page: where the classifier's labels stand. `scope` (first_pass): how many of
    the labelled sessions are long enough to train on."""
    src = progress['sources']
    return ('classifier waiting for labels: %d / %d positives (honeypot hits %d, refuted crawler claims %d, Autopilot results %d, your blocks %d, operator ground truth %d), '
            '%d human-labelled sessions'
            % (progress['positives'], progress['needed'], src.get('honeypot', 0), src.get('refuted_claim', 0), src.get('autopilot', 0), src.get('owner_rule', 0),
               src.get('ground_truth', 0), progress['humans'])
            + ('' if not scope else '; %d positives are in sessions of at least %d requests, which is what it trains on'
               % (scope['bot_sessions_in'], scope['min_requests'])))


def collect_training_set(devices, ground_truth, min_requests=1, path_listing=None, path_detail=None):
    """Build (X, y) from identities that carry a label independent of the guard, as first_pass samples them.

    Sessions of unlabelled identities are dropped entirely rather than assumed
    human - see analyzer/labels.py for why challenge_unsolved in particular
    never becomes a label.
    """
    X = []
    y = []
    for entry, label, _source in _labelled(devices, ground_truth):
        for sess in entry['sessions']:
            if len(features_mod.own_requests(sess)) < min_requests:
                continue
            X.append(features_mod.model_inputs(sess, features_mod.CLF_FEATURES, path_listing, path_detail))
            y.append(label)
    return X, y


def label_progress(devices, ground_truth, needed, routes=None):
    """How far the supervised classifier is from having enough labels, counted the way training counts them (sessions of labelled
    identities): positives and humans, and where the positives came from. The panel shows it on the Models page and the dashboard."""
    progress = new_progress(needed, routes)
    for entry, label, source in _labelled(devices, ground_truth, routes):
        count_label(progress, label, source, len(entry['features']))
        if source == labels_mod.SOURCE_PURCHASED:
            count_purchase_routes(progress, entry, routes, len(entry['features']))
    return progress


def collect_clean_vectors(devices):
    """Feature vectors of confident-human sessions only, for training."""
    vectors = []
    for entry in devices.values():
        for feats, labels in zip(entry['features'], entry['labels']):
            if model_mod.is_clean_session(labels, feats):
                vectors.append(features_mod.feature_vector(feats))
    return vectors


def parse_args(argv):
    parser = argparse.ArgumentParser(description='Nightly behavioural analysis.')
    parser.add_argument('--config', default=None, help='path to a .json or .py config override')
    parser.add_argument('--log-dir', default=None, help='override the log directory')
    parser.add_argument('--train', action='store_true', help='retrain the anomaly model')
    parser.add_argument('--train-clf', action='store_true',
                        help='retrain the supervised classifier')
    parser.add_argument('--candidate', action='store_true',
                        help='train to the candidate paths and leave the live '
                             'models untouched (the documented default for a '
                             'feature-set migration)')
    parser.add_argument('--ground-truth', default=None, help='operator label file')
    parser.add_argument('--dry-run', action='store_true',
                        help='compute and report without writing verdicts')
    return parser.parse_args(argv)


def recompile_expired_lists(dry_run=False):
    """Recompile the IP lists when an enabled source still holds an entry past its `# expires=` time. Returns the number of expired
    entries that the compile ignored and removed (0 when nothing was due). Never fatal: lists are not what nightly is for."""
    if dry_run:
        return 0
    try:
        lists_dir = iplist_mod.default_dir()
        if not iplist_mod.has_expired(lists_dir):
            return 0
        status = iplist_mod.compile_lists(lists_dir)
        n = sum(int(v.get('expired', 0)) for v in (status.get('lists') or {}).values())
        print('IP lists: %d expired entr%s removed, lists recompiled.' % (n, 'y' if n == 1 else 'ies'))
        if not status.get('ok'):
            jobreport.warn('IP list recompile after an expiry reported errors: %s' % '; '.join(status.get('errors') or [])[:200])
        return n
    except Exception as exc:
        jobreport.warn('IP list expiry check failed: %s' % exc)
        return 0


def main(argv=None):
    args = parse_args(argv if argv is not None else sys.argv[1:])
    if __name__ == '__main__':
        lowprio_mod.apply()               # idle CPU priority for a run started by hand (the cron wrapper also sets I/O)
    try:
        cfg = config_mod.load(args.config)
    except Exception as exc:
        print('ERROR: bad configuration: %s' % exc, file=sys.stderr)
        return 2
    # Files an earlier run (cron umask 002) left group- or world-writable in the analyzer directory (the model, the markers, the status
    # files) are corrected now; new files are created 0644 by analyzer/fsmode.py.
    fsmode.tidy_for(cfg)
    if args.log_dir:
        cfg['log_dir'] = args.log_dir
    if not os.path.isdir(cfg['log_dir']):
        print('ERROR: log directory not readable: %s' % cfg['log_dir'], file=sys.stderr)
        return 2

    phases = {}
    t_phase = time.time()
    remove_stale_spools(ingest_mod.base_dir(cfg))
    row_count = [0]
    facts = owner_facts(cfg)
    try:
        spool = build_spool(cfg, row_count, facts)
    except OSError as exc:
        print('ERROR: cannot spool the window under %s: %s' % (ingest_mod.base_dir(cfg), exc), file=sys.stderr)
        return 2
    print('main country: %s (%s)' % (facts.main_cc or 'not known', 'set in the panel' if facts.main_set else 'chosen automatically'))
    phases['read'] = round(time.time() - t_phase, 1)
    try:
        return run_window(args, cfg, spool, row_count, phases, facts)
    finally:
        spool.close()


def new_scope(min_requests):
    """How much of the traffic the classifier covers: sessions, requests and identities, all of them and those in its scope (a
    session of at least `min_requests` requests of the client's own)."""
    return {'min_requests': int(min_requests), 'sessions': 0, 'sessions_in': 0, 'requests': 0, 'requests_in': 0,
            'identities': 0, 'identities_in': 0,
            # The labelled part of the scope: what a training gets.
            'bot_sessions_in': 0, 'bot_identities_in': 0, 'human_sessions_in': 0, 'human_identities_in': 0}


def count_scope(scope, entry):
    """Add one identity; returns, per session, whether it is in scope."""
    inside = []
    for session in entry['sessions']:
        n = len(features_mod.own_requests(session))
        inside.append(n >= scope['min_requests'])
        scope['sessions'] += 1
        scope['requests'] += n
        if inside[-1]:
            scope['sessions_in'] += 1
            scope['requests_in'] += n
    scope['identities'] += 1
    scope['identities_in'] += 1 if any(inside) else 0
    return inside


def first_pass(spool, cfg, ground_truth, ml_sample, clf_sample, on_rep, facts=None):
    """Pass 1 over the spooled buckets. For every identity with a browsing device and no holdout, on_rep(entry, reputation) is called;
    the clean sessions go to ml_sample and the labelled ones to clf_sample (each a Reservoir, or None when that model is not trained
    this run). Returns the label progress (additive over buckets), the counts and the number of sessions."""
    routes = cfg.get('purchase_routes', labels_mod.DEFAULT_PURCHASE_ROUTES)
    progress = new_progress(cfg['clf_min_positive'], routes)
    connected = False
    if facts is not None:       # order confirmation (the Models page says whether it is connected, and from where the marks come)
        connected = facts.marks.connected
        progress['confirm'] = dict(facts.marks.counts, connected=connected)
        if connected:           # 'purchased' comes from the marks: no route proved anything, so no per-route rows
            progress['purchase_routes_ids'], progress['purchase_routes_sessions'] = {}, {}
    scope = new_scope(cfg['clf_min_requests'])
    holdout_skipped = device_keys = session_count = ip_identities = 0
    for rows in spool.buckets():
        sessions = logs_mod.sessionize(rows, cfg['session_gap_s'])
        session_count += len(sessions)
        devices = build_device_view(sessions, cfg)
        del rows, sessions
        inside = {}
        for key, entry in devices.items():
            inside[key] = count_scope(scope, entry)
            if not entry['is_device']:
                ip_identities += 1
                continue          # rep/ml are per browsing identity, not per IP
            if entry.get('holdout'):
                holdout_skipped += 1
                continue          # holdout data is aggregate-only, never per device
            device_keys += 1
            labels = reputation_mod.aggregate_labels(entry['labels'])
            on_rep(entry, reputation_mod.device_reputation(entry['features'], labels, cfg['rep_clamp']))
        if ml_sample is not None:
            for key, entry in devices.items():
                if entry.get('crawler'):
                    continue
                for i, (feats, labels) in enumerate(zip(entry['features'], entry['labels'])):
                    if model_mod.is_clean_session(labels, feats):
                        ml_sample.add((key, i), features_mod.feature_vector(feats))
        for entry, label, source in _labelled(devices, ground_truth, routes, facts):
            count_label(progress, label, source, len(entry['features']))
            if source == labels_mod.SOURCE_PURCHASED and not connected:
                count_purchase_routes(progress, entry, routes, len(entry['features']))
            # Only sessions in scope are training material.
            key = entry['sessions'][0]['key']
            sessions_in = [sess for sess, ok in zip(entry['sessions'], inside[key]) if ok]
            if not sessions_in:
                continue
            side = 'bot' if label == 1 else 'human'
            scope[side + '_sessions_in'] += len(sessions_in)
            scope[side + '_identities_in'] += 1
            if clf_sample is not None:
                rows = [r for sess in entry['sessions'] for r in (sess.get('rows') or [])]
                links = clf_mod.identity_links(rows, label, (entry.get('owner') or {}).get('campaign') or ())
                for i, sess in enumerate(sessions_in):
                    ts = float((sess.get('rows') or [{}])[0].get('ts') or 0)
                    vector = features_mod.model_inputs(sess, features_mod.CLF_FEATURES, cfg.get('path_listing'), cfg.get('path_detail'))
                    # (vector, label, identity, label source, session start, campaign links)
                    clf_sample.add((key, i), (vector, label, key, source, ts, links))
        del devices
    return {'progress': progress, 'holdout_skipped': holdout_skipped, 'device_keys': device_keys, 'sessions': session_count,
            'ip_identities': ip_identities, 'scope': scope}


def run_window(args, cfg, spool, row_count, phases, facts=None):
    client = redis_io.connect(cfg, write=not args.dry_run)

    # --- IP list entries past their `# expires=` time: recompile, so the compiled files stop matching them and the lines go.
    lists_expired = recompile_expired_lists(args.dry_run)

    # --- what this run trains (decided before the pass: the pass collects the samples) ------------------------------
    ml_train_path = cfg['model_candidate_path'] if args.candidate else cfg['model_path']
    # The classifier is never trained to the live path (2026.11.44): there is no automatic first promotion. Every classifier is a
    # candidate, and promoting it is a manual act that is shown a Replay of the last 7 days first (promote.py).
    clf_train_path = cfg['clf_candidate_path']

    # --candidate never implies training: it only redirects where training
    # writes. Without --train it would otherwise silently start writing a
    # candidate on every nightly run. The second clause is the ONLY path that
    # writes a LIVE model without an explicit --candidate: a genuinely fresh
    # install with no model file yet, where training a first live model is
    # acceptable. Every other training route (panel jobs, the weekly cron) passes
    # --candidate and must be promoted explicitly.
    # A live model that cannot be used (a package update made it unreadable, another user owns it) is rebuilt like a missing one, with no
    # manual step. A model that is only STALE (the feature set changed) keeps the documented candidate + promote path.
    ml_unusable = bool(model_mod.SKLEARN_AVAILABLE and model_mod.inspect(cfg['model_path']).get('unusable'))
    clf_unusable = bool(clf_mod.SKLEARN_AVAILABLE and clf_mod.inspect(cfg['clf_path']).get('unusable'))
    want_train = args.train or (not args.candidate
                                and (not os.path.isfile(cfg['model_path']) or ml_unusable))
    want_clf_train = args.train_clf or (not args.candidate
                                        and (not os.path.isfile(cfg['clf_path']) or clf_unusable)
                                        and not os.path.isfile(cfg['clf_candidate_path']))
    if ml_unusable and not args.candidate:
        print('The live anomaly model cannot be used (%s): training a new one now.' % model_mod.inspect(cfg['model_path'])['error'])
    if clf_unusable and not args.candidate:
        print('The live classifier cannot be used (%s): a candidate is trained when there are enough labels; promote it by hand.' % clf_mod.inspect(cfg['clf_path'])['error'])
    ground_truth = labels_mod.load_truth(
        args.ground_truth or cfg.get('ground_truth_path'))

    # --- pass 1: per bucket: sessions, features, labels -> reputation, label progress, training samples ------------
    t_phase = time.time()
    ml_sample = Reservoir(TRAIN_CAP)
    clf_sample = Reservoir(TRAIN_CAP)
    rep_written = [0]

    def on_rep(entry, value):
        if not args.dry_run and redis_io.set_rep(client, entry['dev'], value, cfg['rep_ttl']):
            rep_written[0] += 1
    first = first_pass(spool, cfg, ground_truth, ml_sample if (want_train and model_mod.SKLEARN_AVAILABLE) else None,
                       clf_sample if (want_clf_train and clf_mod.SKLEARN_AVAILABLE) else None, on_rep, facts)
    progress, holdout_skipped, device_keys, session_count = first['progress'], first['holdout_skipped'], first['device_keys'], first['sessions']
    ip_identities = first.get('ip_identities', 0)
    rep_written = rep_written[0]
    phases['sessions+features'] = round(time.time() - t_phase, 1)

    # --- model ------------------------------------------------------------
    t_phase = time.time()
    trained = False
    train_n = 0
    train_note = 'not requested'
    bundle = None
    if not model_mod.SKLEARN_AVAILABLE:
        train_note = 'scikit-learn unavailable, no ML this run'
    elif want_train:
        vectors = ml_sample.result()
        train_n = ml_sample.n
        try:
            trained = model_mod.train(vectors, cfg['contamination'],
                                      ml_train_path, cfg['ml_min_train'])
            sampled = '' if ml_sample.n == len(vectors) else ' (a random sample of %d of them)' % len(vectors)
            train_note = ('trained on %d clean sessions%s -> %s'
                          % (train_n, sampled, os.path.basename(ml_train_path)) if trained
                          else 'skipped: %d clean sessions is below ml_min_train=%d'
                               % (train_n, cfg['ml_min_train']))
        except Exception as exc:
            train_note = 'failed: %s' % exc
        del vectors
    if model_mod.SKLEARN_AVAILABLE:
        bundle = model_mod.load(cfg['model_path'])

    # --- supervised classifier --------------------------------------------
    clf_note = 'not requested'
    clf_bundle = None
    clf_candidate_written = False
    if not clf_mod.SKLEARN_AVAILABLE:
        clf_note = 'scikit-learn unavailable, no classifier this run'
    elif want_clf_train:
        pairs = clf_sample.result()
        X = [p[0] for p in pairs]
        y = [p[1] for p in pairs]
        groups = [p[2] for p in pairs]
        sources = [p[3] for p in pairs]
        times = [p[4] for p in pairs]
        links = [p[5] for p in pairs]
        del pairs
        positives = sum(1 for v in y if v == 1)
        try:
            report = clf_mod.train_report(X, y, clf_train_path, groups=groups, sources=sources, times=times,
                                          min_positive=cfg['clf_min_positive'], test_size=cfg['clf_test_size'],
                                          target_precision=cfg['clf_target_precision'], gate_cfg=gate_cfg(cfg),
                                          features=features_mod.CLF_FEATURES,
                                          campaigns=clf_mod.assign_campaigns(groups, y, links),
                                          max_campaign_share=cfg['clf_max_campaign_share'],
                                          min_requests=cfg['clf_min_requests'])
            sampled = '' if clf_sample.n == len(y) else ' (a random sample of %d of %d)' % (len(y), clf_sample.n)
            if report['written']:
                clf_candidate_written = True
                clf_mod.set_metrics(clf_train_path, {'scope': first['scope']})
                m = report['metrics']
                clf_trained_note = 'trained on %d labelled sessions%s of %d identities (%d bot, %d human sessions) -> %s' % (
                    len(y), sampled, len(set(groups)), positives, len(y) - positives, os.path.basename(clf_train_path))
                clf_note = clf_trained_note + ', ' + eligibility_words(m.get('eligible'), m.get('not_eligible'))
            else:
                clf_note = 'skipped: ' + report['reason']
        except Exception as exc:
            clf_note = 'failed: %s' % exc
        del X, y, groups, sources, times, links
    clf_live_note = ''
    if clf_mod.SKLEARN_AVAILABLE:
        clf_bundle = clf_mod.load(cfg['clf_path'])
        # 2026.11.44: a live classifier that is not eligible (every one trained before this release: its split was not grouped by
        # identity) keeps writing its verdicts, which only show in the logs while signals.clf is off. With signals.clf ON it writes
        # none, so the classifier adds nothing to any score until an eligible model is promoted (the keys expire within ml_ttl).
        if clf_bundle is not None:
            ok, failed = clf_mod.eligibility(clf_bundle.get('metrics'), gate_cfg(cfg))
            if not ok:
                guard = bridge.guard_config(cfg)
                if guard.get('source') != 'guard' or (guard.get('signals') or {}).get('clf'):
                    clf_bundle = None
                    clf_live_note = ('the live classifier is not eligible (%s) and signals.clf is on (or the guard config could not be read): '
                                     'no clf verdicts are written; promote an eligible candidate' % '; '.join(failed))
    promotion = None
    if clf_candidate_written:
        try:
            cand_bundle = clf_mod.load(clf_train_path)
            promotion = PromotionReplay(cfg, cand_bundle, facts=facts) if cand_bundle is not None else None
        except Exception as exc:
            clf_mod.set_metrics(clf_train_path, {'replay7': {'error': str(exc)[:200]}})
    phases['training'] = round(time.time() - t_phase, 1)

    # --- pass 2: score every identity with the models as they are now -----------------------------------------------
    t_phase = time.time()
    ml_written = clf_written = 0
    # The shadow test: what the candidate (this run's or an earlier one) would flag, for the operator to judge. Writes one file
    # for the panel; no verdict, nothing the guard reads.
    shadow = None
    if clf_mod.SKLEARN_AVAILABLE and not args.dry_run:
        try:
            candidate = clf_mod.load(cfg['clf_candidate_path'])
            if candidate is None:
                shadow_mod.clear(cfg)
            else:
                shadow = shadow_mod.Shadow(cfg, candidate, ground_truth, _labelled, facts)
        except Exception as exc:
            jobreport.warn('classifier shadow test failed: %s' % str(exc)[:200])
    if bundle is not None or clf_bundle is not None or promotion is not None or shadow is not None:
        for rows in spool.buckets():
            devices = build_device_view(logs_mod.sessionize(rows, cfg['session_gap_s']), cfg)
            del rows
            if bundle is not None:
                # The device's most anomalous recent session represents it.
                ml_written += score_devices(devices, bundle, model_mod.score_many, 'ml', redis_io.set_ml, cfg['ml_ttl'], args.dry_run, client)
            if clf_bundle is not None:
                clf_written += score_devices(devices, clf_bundle, clf_mod.score_many, 'clf', redis_io.set_clf, cfg['ml_ttl'], args.dry_run, client,
                                             clf=True, cfg=cfg)
            if promotion is not None:
                promotion.add(devices, ground_truth)
            if shadow is not None:
                try:
                    shadow.add(devices)
                except Exception as exc:
                    jobreport.warn('classifier shadow test failed: %s' % str(exc)[:200])
                    shadow = None
            del devices
    if promotion is not None:
        summary = promotion.result()
        clf_mod.set_metrics(clf_train_path, {'replay7': summary})
        print(promote_mod.replay_text(summary))
    shadow_counts = {}
    if shadow is not None:
        try:
            shadow.write()
            shadow_counts = shadow.counts
        except Exception as exc:
            jobreport.warn('classifier shadow test failed: %s' % str(exc)[:200])
    if clf_candidate_written:
        # 2026.12.19: the Replay gates had no data at training time; with the Replay attached (or its error) the candidate's stored
        # eligibility and this run's note say what the Models page will say.
        refreshed = clf_mod.refresh_eligibility(clf_train_path, gate_cfg(cfg))
        if refreshed is not None:
            clf_note = clf_trained_note + ', ' + eligibility_words(*refreshed)
        info = clf_mod.inspect(clf_train_path, gate_cfg(cfg))
        if info.get('metrics') and not args.dry_run:
            shadow_mod.add_training(cfg, info['metrics'], info.get('gates') or [])
    phases['scoring'] = round(time.time() - t_phase, 1)
    phases['peak_rss_mb'] = peak_rss_mb()
    sessions = range(session_count)

    # --- summary ----------------------------------------------------------
    # A stale live model is the one failure mode that makes the system quietly
    # more permissive, so it is said out loud with the fix attached.
    for kind, info in sorted(promote_mod.live_status(cfg).items()):
        warning = promote_mod.stale_warning(kind, info)
        if warning:
            print(warning, file=sys.stderr)
            print(warning)

    # What a "successful" run that did nothing useful must say out loud (status: warning).
    if client is None:
        reason = redis_io.unavailable_reason(cfg)
        print(reason + '.')
        jobreport.warn(reason)
    if not row_count[0]:
        jobreport.warn('no input rows: the log directory has no decision rows in the last %s day(s)' % cfg['window_days'])
    if 'purchase_routes' in (cfg.get('file_ignored') or ()):
        # 2026.12.12: a panel setting. The run used the panel's routes (or the default), not the file's, and says so until it is moved.
        jobreport.warn('purchase_routes in the analyzer config file is ignored: set the routes in the panel, Settings -> Analyzer '
                       '(now: %s)' % ', '.join(cfg.get('purchase_routes') or []))
    if 'main_country' in (cfg.get('file_ignored') or ()):
        jobreport.warn('main_country in the analyzer config file is ignored: set the country in the panel, Settings -> Analyzer '
                       '(now: %s)' % (cfg.get('main_country') or 'automatic'))
    if not model_mod.SKLEARN_AVAILABLE:
        jobreport.warn('scikit-learn is not installed for this Python: no model or classifier (check GV_PYTHON)')
    elif bundle is None:
        jobreport.warn('model missing: no usable anomaly model at %s (%s)' % (os.path.basename(cfg['model_path']), model_mod.inspect(cfg['model_path'])['error'] or 'run train, then promote'))
    if want_train and model_mod.SKLEARN_AVAILABLE and not trained:
        jobreport.warn('model training produced no candidate: %s' % train_note)
    if clf_live_note:
        jobreport.warn(clf_live_note)
    if want_clf_train and clf_mod.SKLEARN_AVAILABLE and clf_note.startswith('failed'):
        jobreport.warn('classifier training produced no candidate: %s' % clf_note)
    elif want_clf_train and clf_mod.SKLEARN_AVAILABLE and clf_note.startswith('skipped'):
        # Waiting for labels is never a warning by itself: an install with no positive labels yet (no honeypot hit, no refuted crawler,
        # no operator ground truth) has nothing to train on, whatever else the run did. It is the informational note with the progress.
        # (It used to warn whenever no identity carried a device id, i.e. on every install that has not enforced the challenge yet.)
        # Real problems keep their own warnings above: no rows, Redis unreachable, scikit-learn missing, a model that failed to train.
        jobreport.info(label_note(progress, first['scope']))
    # Verdicts (ml:<device>, clf:<device>, rep:<device>) are keyed by the device id the guard puts in a token. An install that has not
    # enforced the challenge has issued no token, so no row carries one: nothing can be scored per device, whatever the models are.
    # That is a state of the install, not a failed run, so it is a note.
    if row_count[0] and not device_keys:
        jobreport.info('no verdicts can be written yet: none of the %d identities in the window carries a device id (a device id exists only after '
                       'a client has been given a token: once the challenge is enforced, or in monitor mode with Settings -> Tokens and challenge behaviour -> '
                       '"Issue observe tokens while challenges are not enforced"), and ml / clf / reputation verdicts are per device'
                       % ip_identities)
    # Every run reports what it did, trained or not (it used to report only a training run, so a nightly that scored devices showed nothing).
    metrics = clf_bundle.get('metrics') if clf_bundle is not None and isinstance(clf_bundle.get('metrics'), dict) else None
    jobreport.result({
        'candidate_mode': bool(args.candidate),
        'ml_trained': bool(trained), 'ml_samples': train_n, 'ml_note': train_note if want_train else 'no training this run (the live model is used; the weekly train job makes a candidate)',
        'ml_model_loaded': bundle is not None, 'ml_verdicts_written': ml_written,
        'clf_note': clf_note, 'clf_model_loaded': clf_bundle is not None, 'clf_verdicts_written': clf_written,
        'clf_metrics': {k: v for k, v in (metrics or {}).items() if isinstance(v, (int, float, str))},
        'rows': row_count[0], 'devices_scored': device_keys, 'identities_without_device': ip_identities,
        'reputation_written': rep_written,
        'clf_labels': progress,
        'clf_scope': first['scope'],
        'clf_shadow': shadow_counts,
        'iplists_expired': lists_expired,
    })
    if not args.dry_run:
        # The label progress for the Models page and the dashboard (snapshot.py copies it); every nightly run, trained or not.
        snapshot_mod.record_stats(cfg, 'run_nightly', {'clf_labels': progress, 'clf_scope': first['scope'], 'devices_scored': device_keys,
                                                       'rows': row_count[0], 'phases': phases})
    if bundle is None and model_mod.SKLEARN_AVAILABLE:
        print('No usable model on disk: skipping ML verdicts. Run with --train.')
    if clf_bundle is None and clf_mod.SKLEARN_AVAILABLE:
        print('No usable classifier on disk: skipping clf verdicts. Run with --train-clf.')
    print('Nightly phases (s): %s' % ', '.join('%s %s' % kv for kv in sorted(phases.items())))
    print('Nightly analysis: %d rows, %d sessions, %d devices scored.'
          % (row_count[0], len(sessions), device_keys))
    if holdout_skipped:
        print('Holdout identities skipped for per-device verdicts: %d '
              '(their data is sound in aggregate only).' % holdout_skipped)
    print('Reputations written: %d. Model: %s. ML verdicts written: %d.'
          % (rep_written, train_note, ml_written))
    print('Classifier: %s. clf verdicts written: %d.' % (clf_note, clf_written))
    sc = first['scope']
    print('Classifier scope (sessions of at least %d requests): %.0f %% of requests, %d of %d sessions, %d of %d identities.'
          % (sc['min_requests'], 100.0 * sc['requests_in'] / max(1, sc['requests']), sc['sessions_in'], sc['sessions'],
             sc['identities_in'], sc['identities']))
    if shadow_counts:
        print('Shadow test (nothing is affected): the candidate flags %d of %d identities, %d of them not labelled by anything, '
              '%d of those not stopped by the current protection.' % (shadow_counts['flagged'], shadow_counts['scored'],
                                                                     shadow_counts['flagged_new'], shadow_counts['flagged_new_unstopped']))
    if clf_bundle is not None and clf_bundle.get('metrics'):
        print('Live classifier, metrics on held-out data:')
        print(clf_mod.format_metrics(clf_bundle['metrics'], gate_cfg(cfg)))
    if clf_candidate_written:
        info = clf_mod.inspect(clf_train_path, gate_cfg(cfg))
        print('Candidate classifier, metrics on held-out identities:')
        print(clf_mod.format_metrics(info.get('metrics'), gate_cfg(cfg)))
    snapshot_mod.touch_run(cfg, 'run_nightly')
    return 0


if __name__ == '__main__':
    sys.exit(main())
