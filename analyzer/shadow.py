"""The classifier's shadow test, and the history of its trainings (2026.12.31).

After each nightly run the CANDIDATE (not yet eligible, or not yet promoted) scores every identity of the window, and the ones
at or above its threshold are stored in analyzer/.clf-shadow.json for the Models page: score, main reasons, requests and what the
current protection did with them. It asks the operator for nothing (2026.12.36); a label on a visitor's page still counts. Nothing
else happens: no verdict is written to Redis, nothing reaches the guard, no visitor is affected.

analyzer/.clf-history.json keeps the main numbers of the last trainings, so that the page can say how they moved.

Both files are replaced atomically and are bounded in size.
"""

from __future__ import print_function

import heapq
import json
import os
import time

from analyzer import classifier as clf_mod
from analyzer import features as features_mod
from analyzer import fsmode

SHADOW_FILE = '.clf-shadow.json'
HISTORY_FILE = '.clf-history.json'
MAX_ROWS = 200                  # identities listed
MAX_SEEN = 2000                 # identities remembered for the confirmed / rejected count
MAX_TRAININGS = 20
BATCH = 20000


def state_path(cfg, name):
    return os.path.join(os.path.dirname(os.path.abspath(cfg['model_path'])), name)


def read_state(cfg, name):
    try:
        with open(state_path(cfg, name), 'r') as handle:
            data = json.load(handle)
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def write_state(cfg, name, data):
    """True when written. Never fatal: these files are for the panel only."""
    path = state_path(cfg, name)
    tmp = '%s.tmp.%d' % (path, os.getpid())
    try:
        with fsmode.open_text(tmp) as handle:
            json.dump(data, handle, separators=(',', ':'), allow_nan=False)
        os.replace(tmp, path)
        return True
    except Exception:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        return False


def protection(rows):
    """What the current protection did with an identity's requests (check-page and CAPTCHA answers not counted)."""
    out = {'allowed': 0, 'challenged': 0, 'captcha': 0, 'blocked': 0, 'limited': 0, 'honeypot': 0}
    rules, watched = set(), set()
    for row in rows:
        if features_mod.is_handshake_row(row):
            continue
        act, shadow = str(row.get('act') or ''), int(row.get('sh') or 0) == 1
        if act == '404_hp':
            out['honeypot'] += 1
        elif shadow or act not in features_mod.NOT_SERVED_ACTS:
            out['allowed'] += 1
        elif row.get('cap') == 'show':
            out['captcha'] += 1
        elif act == 'challenge':
            out['challenged'] += 1
        elif act == '403':
            out['blocked'] += 1
        else:
            out['limited'] += 1
        for reason in row.get('rs') or ():
            if not isinstance(reason, str):
                continue
            if reason.startswith(('RULE:', 'IPL_BLOCK:')):
                rules.add(reason)
            elif reason.startswith(('SH_RULE:', 'SH_IPL_')):
                watched.add(reason[3:])
    out['rules'] = sorted(rules)[:6]
    out['monitored'] = sorted(watched)[:6]
    return out


class Shadow(object):
    """Accumulated bucket by bucket in the nightly job's second pass. `labelled` is run_nightly._labelled."""

    def __init__(self, cfg, bundle, ground_truth, labelled, facts=None):
        self.cfg, self.bundle, self.ground_truth, self.labelled, self.facts = cfg, bundle, {} if ground_truth is None else ground_truth, labelled, facts
        self.threshold = clf_mod.operating_threshold(bundle)
        self.min_requests = int(bundle.get('min_requests') or cfg.get('clf_min_requests') or 1)
        self.heap, self.seq = [], 0
        self.counts = {'scored': 0, 'flagged': 0, 'flagged_new': 0, 'flagged_new_unstopped': 0}

    def add(self, devices):
        names = self.bundle.get('feature_order') or []
        known = {}
        for entry, label, source in self.labelled(devices, self.ground_truth, self.cfg.get('purchase_routes'), self.facts):
            known[entry['sessions'][0]['key']] = (label, source)
        vectors, owners = [], []
        for key, entry in devices.items():
            if entry.get('crawler'):
                continue                  # a verified crawler is no finding
            if entry.get('holdout'):
                continue                  # holdout data is aggregate-only, never per identity
            for feats, session in zip(entry['features'], entry['sessions']):
                if len(features_mod.own_requests(session)) < self.min_requests:
                    continue
                vectors.append(features_mod.model_inputs(session, names, self.cfg.get('path_listing'), self.cfg.get('path_detail'),
                                                         features=feats))
                owners.append(key)
        if not vectors:
            return
        best = {}
        scores = []
        for i in range(0, len(vectors), BATCH):
            scores.extend(self.bundle['model'].predict_proba(clf_mod.numpy.asarray(vectors[i:i + BATCH], dtype=float))[:, 1])
        for key, vector, score in zip(owners, vectors, scores):
            if key not in best or score > best[key][0]:
                best[key] = (float(score), vector)
        for key, (score, vector) in best.items():
            self.counts['scored'] += 1
            if score < self.threshold:
                continue
            self.counts['flagged'] += 1
            label, source = known.get(key, (None, ''))
            row = self._row(key, devices[key], score, vector, label, source)
            if label is None:
                self.counts['flagged_new'] += 1
                if row['protection']['allowed']:
                    self.counts['flagged_new_unstopped'] += 1
            # Kept first: not labelled by anything, then let through by the current protection, then the highest score.
            order = (label is None, row['protection']['allowed'] > 0, score, row['requests'])
            self.seq += 1
            heapq.heappush(self.heap, (order, self.seq, row))
            if len(self.heap) > MAX_ROWS:
                heapq.heappop(self.heap)

    def _row(self, key, entry, score, vector, label, source):
        rows = [r for s in entry['sessions'] for r in (s.get('rows') or [])]
        last = max(rows, key=lambda r: float(r.get('ts') or 0))
        ip = str(last.get('ip') or '')
        return {'id': entry['dev'] if entry['is_device'] else ip, 'kind': 'device' if entry['is_device'] else 'address',
                'score': int(round(score * 100)), 'requests': sum(len(features_mod.own_requests(s)) for s in entry['sessions']),
                'sessions': len(entry['sessions']), 'last_seen': int(float(last.get('ts') or 0)), 'ip': ip,
                'ua': str(last.get('ua') or '')[:200], 'label': label, 'source': source, 'protection': protection(rows),
                '_vector': vector}

    def write(self):
        """Store the list and remember who was listed. Returns the stored data."""
        rows, seen_ids = [], set()
        for _order, _seq, row in sorted(self.heap, key=lambda item: (item[0], -item[1]), reverse=True):
            vector = row.pop('_vector')
            if row['id'] in seen_ids:
                continue                  # one address, several User-Agents: the label covers the address
            seen_ids.add(row['id'])
            row['reasons'] = clf_mod.explain(self.bundle, vector)
            rows.append(row)
        now = int(time.time())
        seen = read_state(self.cfg, SHADOW_FILE).get('seen')
        seen = dict(seen) if isinstance(seen, dict) else {}
        for row in rows:
            seen.setdefault(row['id'], {'first': now, 'source': row['source']})
        if len(seen) > MAX_SEEN:
            keep = sorted(seen, key=lambda k: (k in self.ground_truth, seen[k].get('first', 0)), reverse=True)[:MAX_SEEN]
            seen = dict((k, seen[k]) for k in keep)
        data = {'at': now, 'trained_at': int(self.bundle.get('trained_at') or 0), 'threshold': int(round(self.threshold * 100)),
                'min_requests': self.min_requests, 'rows': rows, 'seen': seen}
        data.update(self.counts)
        write_state(self.cfg, SHADOW_FILE, data)
        return data


def clear(cfg):
    """No candidate: the list goes, what was listed before is still remembered."""
    old = read_state(cfg, SHADOW_FILE)
    if old.get('rows') or old.get('trained_at'):
        write_state(cfg, SHADOW_FILE, {'at': int(time.time()), 'rows': [], 'seen': old.get('seen') or {}})


def training_entry(metrics, gates, now=None):
    """The numbers of one training that the history keeps."""
    test = metrics.get('test') or {}
    tf = metrics.get('time_forward') or {}
    values = metrics.get('gate_values') or {}
    camp = metrics.get('campaigns') or {}
    scope = metrics.get('scope') or {}
    replay = metrics.get('replay7') or {}
    return {'at': int(now or time.time()),
            'bot_ids': int(values.get('bot_ids', 0)), 'human_ids': int(values.get('human_ids', 0)),
            'bot_campaigns': int((camp.get('bot') or {}).get('campaigns', 0)),
            'precision': round(float(test.get('precision', 0.0)), 4), 'recall': round(float(test.get('recall', 0.0)), 4),
            'tf_bot_ids': int(tf.get('bot_ids', 0)) if tf.get('ok') else None,
            'tf_recall': round(float(tf.get('recall', 0.0)), 4) if tf.get('ok') else None,
            'replay_human_stricter': replay.get('human_ids_stricter'),
            'coverage': round(float(scope.get('requests_in', 0)) / scope['requests'], 4) if scope.get('requests') else None,
            'failed': [g['name'] for g in gates if not g.get('ok')]}


def add_training(cfg, metrics, gates):
    """Append one training to the history (the last MAX_TRAININGS are kept)."""
    old = read_state(cfg, HISTORY_FILE).get('trainings')
    trainings = (old if isinstance(old, list) else []) + [training_entry(metrics, gates)]
    return write_state(cfg, HISTORY_FILE, {'trainings': trainings[-MAX_TRAININGS:]})
