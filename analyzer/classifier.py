"""Supervised bot classifier - offline only, like every other model here.

Same discipline as model.py: guarded import, persisted bundle, deterministic
scoring, never invoked in the request path. The guard reads one integer from
Redis and knows nothing about any of this.

ITS OWN FEATURES (2026.12.31)
-----------------------------
An Isolation Forest learns a density - "how unusual is this?" - and a
gradient-boosted classifier learns a boundary - "which side of the labelled
examples does this fall on?". Since the owner's own blocks label bots
(analyzer/ownerlabels.py), most bot examples are clients the guard blocked, so
the classifier no longer takes the anomaly model's inputs: with them it learned
"this session was blocked". It takes features.CLF_FEATURES, which describe what
the client sent and, only where it was served, what it got back.

HOW IT IS EVALUATED
-------------------
One User-Agent on one network is one CAMPAIGN, and so is whatever matched an
access rule that names one exact User-Agent. An IP list, a manual label or a
broad rule is not (2026.12.36): it names many different bots, and tying them
together turned 2,409 labelled bots of a real shop into 18. No campaign is in two of train, validation, test and the time-forward parts, and no
campaign holds more than a share of the identities of its class. Numbers are
still counted per identity.

WHY PRECISION, NOT ACCURACY
---------------------------
The classes are heavily imbalanced, so accuracy is meaningless: a model that
calls everything human scores 97% and is worthless. Worse, the two errors do
not cost the same. A false negative is one scraped page. A false positive is a
paying customer who cannot reach the site and does not come back. So the
operating threshold is chosen as the lowest one that still reaches a target
precision on held-out data, never below THRESHOLD_FLOOR (0.5), and precision,
recall, F1 and PR-AUC at that threshold are printed on every training run.
"""

from __future__ import print_function

import hashlib
import ipaddress
import os
import time

from analyzer import fsmode
from analyzer.features import CLF_OUTCOME_FEATURES, CLF_RESPONSE_FEATURES, FEATURE_ORDER, KNOWN_FEATURES

try:
    import numpy
    import joblib
    from sklearn.ensemble import HistGradientBoostingClassifier
    from sklearn.metrics import average_precision_score, confusion_matrix
    SKLEARN_AVAILABLE = True
    SKLEARN_ERROR = ''
except Exception as exc:                      # pragma: no cover - env dependent
    SKLEARN_AVAILABLE = False
    SKLEARN_ERROR = str(exc)


class ClassifierUnavailable(RuntimeError):
    """Raised when an operation needs scikit-learn and it is not installed."""


def _require_sklearn():
    if not SKLEARN_AVAILABLE:
        raise ClassifierUnavailable('scikit-learn/numpy not available: ' + SKLEARN_ERROR)


def _pick_cut(truth, values, cuts, target_precision):
    """The operating point among `cuts` (ascending; a score >= cut is flagged): the lowest one that reaches the target precision,
    or, when none does, the most precise one. Precision and recall are the ones at that cut."""
    ordered = numpy.sort(values)
    positives = numpy.sort(values[truth == 1])
    cuts = numpy.asarray(cuts, dtype=float)
    flagged = len(ordered) - numpy.searchsorted(ordered, cuts, side='left')
    hit = len(positives) - numpy.searchsorted(positives, cuts, side='left')
    precision = hit / numpy.maximum(flagged, 1).astype(float)
    recall = hit / float(max(len(positives), 1))
    good = numpy.flatnonzero(precision >= target_precision)
    index = int(good[0]) if len(good) else int(numpy.argmax(precision))
    return {'threshold': float(cuts[index]), 'precision': float(precision[index]),
            'recall': float(recall[index]), 'reached_target': bool(len(good))}


def choose_threshold(y_true, scores, target_precision):
    """Lowest probability threshold, never below THRESHOLD_FLOOR, whose precision reaches the target.

    Lowest, not best: among the thresholds that are precise enough we want the
    one that catches the most bots. Never below the floor: with few bot identities
    in validation the lowest cut that is still precise there can be close to 0,
    and on everything validation did not hold such a cut flags people. When the
    choice falls below the floor it is made again among the floor and the scores
    above it. Falls back to the most precise threshold (at or above the floor)
    when nothing reaches the target, and reports the precision it actually
    achieved so the operator is never misled into enabling a signal that did not
    meet its bar.
    """
    truth = numpy.asarray(y_true, dtype=int)
    values = numpy.asarray(scores, dtype=float)
    cuts = sorted(set(values.tolist()))
    chosen = _pick_cut(truth, values, cuts or [1.0], target_precision)
    if chosen['threshold'] < THRESHOLD_FLOOR:
        above = [c for c in cuts if c > THRESHOLD_FLOOR]
        chosen = _pick_cut(truth, values, [THRESHOLD_FLOOR] + above, target_precision)
    return chosen


def operating_threshold(bundle):
    """The threshold a stored bundle flags at, never below THRESHOLD_FLOOR (a bundle written without the floor may hold a lower one)."""
    return max(THRESHOLD_FLOOR, float((bundle or {}).get('threshold', THRESHOLD_FLOOR)))


EVAL_VERSION = 3              # 2026.12.31: campaign split and decision-free features (2 = 2026.11.44: grouped by identity, gates).
                              # A bundle below it still loads and scores, but is never eligible.
# The features a "behaviour only" model leaves out: everything that says how a client announces itself (script UA, few headers, no
# Accept-Language), the guard's own static score and the outcome coverage. What is left is how it browses.
BEHAVIOUR_DROP = ('script_ratio', 'few_hdr_ratio', 'no_al_ratio', 'score_mean', 'outcome_cov',
                  'hdr_script_ratio', 'hdr_few_ratio', 'hdr_no_al_ratio', 'hdr_no_sf_ratio')
THRESHOLD_FLOOR = 0.5         # the operating threshold is never below this: under 0.5 the model itself says "more likely a person"
FPR_CONFIDENCE = 0.95         # one-sided upper bound on the human false-positive rate
FPR_MEANINGFUL = 0.05         # a measured human FPR means something only when its upper bound is at most this
MIN_IDS_PER_CLASS = 3         # one campaign each for train, validation and test
MIN_IDS_WITH_DATA = 10        # a response feature is used only when this many identities of EACH class have a value for it
CAMPAIGN_FLOOR = 5            # the cap on one campaign never goes below this many identities
LINKS_PER_IDENTITY = 8        # how many (User-Agent, network) pairs of one identity can tie it to a campaign


def default_gate_cfg():
    # 2026.12.19: the time-forward, recall and Replay gates (gate_status). A model that is precise on its test identities but catches
    # almost nothing, flags people in the later period, or makes a labelled human stricter in the 7-day Replay is not eligible.
    return {'clf_min_human_ids': 300, 'clf_min_bot_ids': 50, 'clf_max_identity_share': 0.10, 'clf_min_label_sources': 2,
            'clf_target_precision': 0.98,
            'clf_tf_min_bot_ids': 20, 'clf_tf_min_human_ids': 200, 'clf_tf_min_recall': 0.30, 'clf_test_min_recall': 0.30,
            'clf_replay_max_human_ids': 0, 'clf_replay_min_added': 1}


# A gate's result: passes, fails, or cannot be measured on this data ("not enough data"). Only GATE_OK counts towards eligibility.
GATE_OK = 'ok'
GATE_FAIL = 'fail'
GATE_NO_DATA = 'no_data'


def gate_cfg_from(cfg):
    """The gate settings of an analyzer config (config.DEFAULTS has them all)."""
    out = default_gate_cfg()
    for key in out:
        if cfg and cfg.get(key) is not None:
            out[key] = cfg[key]
    return out


def fpr_upper(fp, n, confidence=FPR_CONFIDENCE):
    """One-sided Clopper-Pearson upper bound of a rate fp / n (1.0 for n == 0). Exact, so it stays honest at small n: 0 of 4 is
    "somewhere below 53 %", not "0 %"."""
    n = int(n)
    fp = int(fp)
    if n <= 0:
        return 1.0
    if fp >= n:
        return 1.0
    try:
        from scipy.stats import beta
        return float(beta.ppf(confidence, fp + 1, n - fp))
    except Exception:                         # pragma: no cover - scipy ships with scikit-learn
        if fp == 0:
            return float(1.0 - (1.0 - confidence) ** (1.0 / n))
        return 1.0


def grouped_split(y, groups, val_size=0.25, test_size=0.25, random_state=0):
    """Index arrays (train, val, test) with every identity in exactly one of them.

    A label belongs to an identity (labels.bot_label_source labels the identity, every session of it gets the same label), so a split
    by identity within each class is a stratified GroupShuffleSplit: the identities of each class are shuffled and cut into three
    parts. Returns None when a class has fewer than MIN_IDS_PER_CLASS identities (nothing can be held out honestly).
    """
    y = numpy.asarray(y, dtype=int)
    groups = numpy.asarray([str(g) for g in groups])
    rng = numpy.random.RandomState(random_state)
    part = {}
    for cls in (0, 1):
        ids = sorted(set(groups[y == cls].tolist()))
        if len(ids) < MIN_IDS_PER_CLASS:
            return None
        rng.shuffle(ids)
        n = len(ids)
        n_test = max(1, int(round(n * float(test_size))))
        n_val = max(1, int(round(n * float(val_size))))
        if n - n_test - n_val < 1:
            n_val = max(1, n - n_test - 1)
            n_test = n - n_val - 1
        for g in ids[:n_test]:
            part[g] = 2
        for g in ids[n_test:n_test + n_val]:
            part[g] = 1
        for g in ids[n_test + n_val:]:
            part[g] = 0
    which = numpy.asarray([part[g] for g in groups])
    return (numpy.flatnonzero(which == 0), numpy.flatnonzero(which == 1), numpy.flatnonzero(which == 2))


def balanced_weights(y, groups):
    """Sample weights: both classes weigh the same in total, and within a class every identity weighs the same (so 5,000 sessions
    of one scraper count as one bot, not as 5,000). Equivalent to class_weight="balanced" applied to identities."""
    y = numpy.asarray(y, dtype=int)
    groups = numpy.asarray([str(g) for g in groups])
    w = numpy.zeros(len(y), dtype=float)
    for cls in (0, 1):
        mask = y == cls
        ids = groups[mask]
        if not len(ids):
            continue
        uniq, counts = numpy.unique(ids, return_counts=True)
        per = dict(zip(uniq.tolist(), counts.tolist()))
        n_ids = float(len(uniq))
        for i in numpy.flatnonzero(mask):
            w[i] = 1.0 / (n_ids * per[groups[i]])
    total = w.sum()
    return w * (len(y) / total) if total else w + 1.0


def network_of(ip):
    """The network an address belongs to: /24, or /48 for IPv6."""
    ip = str(ip or '')
    if ':' not in ip:
        return ip.rsplit('.', 1)[0]
    try:
        return str(ipaddress.ip_network(u'%s/48' % ip, strict=False).network_address)
    except ValueError:
        return ip


def identity_links(rows, label, matches=()):
    """What ties one labelled identity to others of its campaign: its (User-Agent, network) pairs and, for a bot, the rules it
    matched that name one exact User-Agent (`matches`: ownerlabels.Facts.about()['campaign'], never an IP list or a broad rule)."""
    out = set()
    for row in rows:
        out.add('u:%s|%s' % (row.get('uah') or '', network_of(row.get('ip'))))
        if len(out) >= LINKS_PER_IDENTITY:
            break
    if int(label) == 1:
        out.update('m:%s' % m for m in matches or ())
    return tuple(sorted(out))


def assign_campaigns(ids, y, links):
    """A campaign name per sample: identities of one class that share a link, directly or through others, are one campaign."""
    parent = {}

    def find(a):
        while parent.setdefault(a, a) != a:
            parent[a] = parent[parent[a]]
            a = parent[a]
        return a

    first = {}
    for ident, label, mine in zip(ids, y, links):
        node = (int(label), str(ident))
        find(node)
        for link in mine or ():
            other = first.setdefault((int(label), link), node)
            a, b = find(node), find(other)
            if a != b:
                parent[max(a, b)] = min(a, b)
    return ['%d:%s' % find((int(label), str(ident))) for ident, label in zip(ids, y)]


def campaign_cap(sizes, share):
    """The most identities one campaign may bring so that none holds more than `share` of its class (with fewer than 1 / share
    campaigns, an equal share each); never below CAMPAIGN_FLOOR."""
    if not sizes:
        return 0
    share = max(float(share), 1.0 / len(sizes))
    cap = max(sizes)
    while True:
        lower = max(CAMPAIGN_FLOOR, int(share * sum(min(n, cap) for n in sizes) + 1e-9))
        if lower >= cap:
            return cap
        cap = lower


def cap_campaigns(ids, y, campaigns, share):
    """(keep, info): keep[i] False for the samples of the identities a campaign brought beyond its cap (the same ones on every
    run: chosen by a hash of the identity); info = {class: {campaigns, identities, largest_share, left_out}}."""
    members = {0: {}, 1: {}}
    for ident, label, camp in zip(ids, y, campaigns):
        members[int(label)].setdefault(camp, set()).add(str(ident))
    dropped, info = set(), {}
    for cls, name in ((0, 'human'), (1, 'bot')):
        cap = campaign_cap([len(v) for v in members[cls].values()], share)
        kept, left = [], 0
        for camp, who in members[cls].items():
            ordered = sorted(who, key=lambda g: hashlib.sha1(g.encode('utf-8', 'replace')).hexdigest())
            dropped.update((cls, g) for g in ordered[cap:])
            left += max(0, len(ordered) - cap)
            kept.append(min(len(ordered), cap))
        total = sum(kept)
        info[name] = {'campaigns': len(kept), 'identities': total, 'left_out': left,
                      'largest_share': round(float(max(kept)) / total, 4) if total else 0.0}
    return [(int(label), str(ident)) not in dropped for ident, label in zip(ids, y)], info


# ---------------------------------------------------------------------------------------------------- features

def select_features(X, y, ids, names):
    """(used names, {left out name: why}). 'no_data': no value in the training window (e.g. outcomes not captured); 'constant':
    the same value everywhere; 'blocked': a response feature that too few identities of one class have, because they were
    blocked (using it would tell the model who was blocked)."""
    ids = numpy.asarray(ids)
    used, left = [], {}
    for i, name in enumerate(names):
        col = X[:, i]
        have = ~numpy.isnan(col)
        if not have.any():
            left[name] = 'no_data'
        elif col[have].min() == col[have].max():
            left[name] = 'constant'
        elif name in CLF_RESPONSE_FEATURES and min(len(set(ids[have & (y == cls)].tolist())) for cls in (0, 1)) < MIN_IDS_WITH_DATA:
            left[name] = 'blocked'
        else:
            used.append(name)
    return used, left


def hide_to_match(X, y, ids, names):
    """A copy of X for FITTING in which both classes have response values equally often: the class that has them more often
    loses them for part of its identities (fixed by a hash of the identity). "No value" then tells the model nothing about the
    class, so a client the guard blocked is not scored as a bot for being blocked. Validation and test stay as they are."""
    out = X.copy()
    weight = balanced_weights(y, ids)
    for block in (['resp_ajax_ratio'], list(CLF_OUTCOME_FEATURES)):
        cols = [names.index(n) for n in block if n in names]
        if not cols:
            continue
        have = ~numpy.isnan(X[:, cols]).all(axis=1)
        total = [weight[y == cls].sum() for cls in (0, 1)]
        if not total[0] or not total[1]:
            continue
        held = [weight[have & (y == cls)].sum() for cls in (0, 1)]
        rate = [held[0] / total[0], held[1] / total[1]]
        high = 0 if rate[0] > rate[1] else 1
        excess = held[high] - rate[1 - high] * total[high]
        if excess <= 1e-9:
            continue
        per = {}
        for i in numpy.flatnonzero(have & (y == high)):
            per.setdefault(str(ids[i]), []).append(int(i))
        for g in sorted(per, key=lambda g: hashlib.sha1((block[0] + '|' + g).encode('utf-8', 'replace')).hexdigest()):
            mass = weight[per[g]].sum()
            if excess < mass / 2.0:
                break
            out[numpy.ix_(per[g], cols)] = numpy.nan
            excess -= mass
    return out


def explain(bundle, vector, top=3):
    """The features that push this vector's score up the most: each is replaced by the typical human value and the drop
    measured. [{feature, value, typical, drop}], value None for "no value"."""
    _require_sklearn()
    names = list(bundle.get('feature_order') or [])
    typical = bundle.get('typical') or {}
    base = list(vector)
    variants, who = [base], []
    for i, name in enumerate(names):
        t = typical.get(name)
        if t is None or base[i] == t:
            continue
        changed = list(base)
        changed[i] = t
        variants.append(changed)
        who.append((i, name, t))
    scores = bundle['model'].predict_proba(numpy.asarray(variants, dtype=float))[:, 1]
    out = []
    for (i, name, t), p in zip(who, scores[1:]):
        drop = float(scores[0] - p)
        if drop >= 0.01:
            value = None if base[i] != base[i] else round(float(base[i]), 4)
            out.append({'feature': name, 'value': value, 'typical': round(float(t), 4), 'drop': round(drop, 3)})
    out.sort(key=lambda r: (-r['drop'], r['feature']))
    return out[:top]


def identity_scores(scores, y, groups):
    """(ids, y_id, score_id): one row per identity, its score the HIGHEST over its sessions, which is what the nightly job writes
    as the device's verdict (run_nightly.score_devices). Metrics are counted per identity for the same reason."""
    best = {}
    lab = {}
    for s, t, g in zip(scores, y, groups):
        g = str(g)
        if g not in best or s > best[g]:
            best[g] = float(s)
        lab[g] = int(t)
    ids = sorted(best)
    return ids, numpy.asarray([lab[g] for g in ids], dtype=int), numpy.asarray([best[g] for g in ids], dtype=float)


def _fit(Xtr, ytr, gtr, random_state):
    model = HistGradientBoostingClassifier(random_state=random_state)
    model.fit(Xtr, ytr, sample_weight=balanced_weights(ytr, gtr))
    return model


def _evaluate(model, X, y, groups, threshold):
    """Identity-level and session-level confusion at `threshold`, precision / recall / F1 / PR-AUC per identity, and the human
    false-positive rate (humans flagged / humans) with its one-sided 95 % upper bound."""
    scores = model.predict_proba(X)[:, 1]
    _ids, yi, si = identity_scores(scores, y, groups)
    pi = (si >= threshold).astype(int)
    tn, fp, fn, tp = confusion_matrix(yi, pi, labels=[0, 1]).ravel()
    stn, sfp, sfn, stp = confusion_matrix(y, (scores >= threshold).astype(int), labels=[0, 1]).ravel()
    precision = float(tp) / (tp + fp) if (tp + fp) else 0.0
    recall = float(tp) / (tp + fn) if (tp + fn) else 0.0
    f1 = (2 * precision * recall / (precision + recall)) if (precision + recall) else 0.0
    humans = int(tn + fp)
    upper = fpr_upper(int(fp), humans)
    try:
        pr_auc = float(average_precision_score(yi, si)) if 0 < int(yi.sum()) < len(yi) else 0.0
    except Exception:
        pr_auc = 0.0
    return {
        'precision': precision, 'recall': recall, 'f1': f1, 'pr_auc': pr_auc,
        'confusion': {'tn': int(tn), 'fp': int(fp), 'fn': int(fn), 'tp': int(tp)},
        'confusion_sessions': {'tn': int(stn), 'fp': int(sfp), 'fn': int(sfn), 'tp': int(stp)},
        'human_ids': humans, 'bot_ids': int(fn + tp),
        'human_fpr': (float(fp) / humans) if humans else 0.0,
        'human_fpr_upper': upper,
        'fpr_meaningful': bool(humans and upper <= FPR_MEANINGFUL),
    }


def _fit_and_score(matrix, target, groups, split, target_precision, random_state, names):
    tr, va, te = split
    model = _fit(hide_to_match(matrix[tr], target[tr], groups[tr], names), target[tr], groups[tr], random_state)
    _ids, yv, sv = identity_scores(model.predict_proba(matrix[va])[:, 1], target[va], groups[va])
    chosen = choose_threshold(yv, sv, float(target_precision))
    test = _evaluate(model, matrix[te], target[te], groups[te], chosen['threshold'])
    test['threshold'] = chosen['threshold']
    test['val_precision'] = chosen['precision']
    test['reached_target'] = bool(chosen['reached_target'] and test['precision'] >= float(target_precision))
    return model, test


def label_counts(y, groups, sources=None):
    """Identities and sessions per class, and per label source within each class."""
    out = {'bot': {'ids': 0, 'sessions': 0, 'sources': {}}, 'human': {'ids': 0, 'sessions': 0, 'sources': {}}}
    sources = list(sources) if sources is not None else [''] * len(y)
    seen = set()
    for t, g, src in zip(y, groups, sources):
        side = out['bot' if int(t) == 1 else 'human']
        src = str(src or 'unknown')
        bucket = side['sources'].setdefault(src, {'ids': 0, 'sessions': 0})
        side['sessions'] += 1
        bucket['sessions'] += 1
        if (int(t), str(g)) not in seen:
            seen.add((int(t), str(g)))
            side['ids'] += 1
            bucket['ids'] += 1
    return out


def gate_values(y, groups, sources=None):
    """What the gates are measured on: human and bot identities, the largest share of the bot SESSIONS that one bot identity
    holds, and how many label sources the bot identities come from."""
    counts = label_counts(y, groups, sources)
    per = {}
    for t, g in zip(y, groups):
        if int(t) == 1:
            per[str(g)] = per.get(str(g), 0) + 1
    positives = sum(per.values())
    return {'human_ids': counts['human']['ids'], 'bot_ids': counts['bot']['ids'],
            'max_identity_share': (max(per.values()) / float(positives)) if positives else 1.0,
            'label_sources': len([s for s, v in counts['bot']['sources'].items() if v['ids'] > 0 and s != 'unknown'])}


def _gate(name, passed, value, need, state=None, detail=''):
    """One gate line: {name, ok, state, value, need[, detail]}. state is GATE_OK / GATE_FAIL, or GATE_NO_DATA when the gate cannot
    be measured on this data; ok is True only for GATE_OK, so a gate without data blocks eligibility like a failed one."""
    state = state or (GATE_OK if passed else GATE_FAIL)
    row = {'name': name, 'ok': state == GATE_OK, 'state': state, 'value': value, 'need': need}
    if detail:
        row['detail'] = detail
    return row


def _tf_gates(tf, cfg):
    """time_forward_precision and time_forward_recall, from the time-forward check (train on the identities seen first, test on the
    later ones). Precision counts only on a later period of at least clf_tf_min_bot_ids bot and clf_tf_min_human_ids human
    identities: on fewer it is "not enough data", which is not eligible either."""
    tf = tf if isinstance(tf, dict) else {}
    target = float(cfg['clf_target_precision'])
    min_bot, min_human = int(cfg['clf_tf_min_bot_ids']), int(cfg['clf_tf_min_human_ids'])
    min_recall = float(cfg['clf_tf_min_recall'])
    need_p = '>= %.2f, on >= %d bot and >= %d human identities' % (target, min_bot, min_human)
    need_r = '>= %.2f' % min_recall
    if not tf.get('ok'):
        why = 'the time-forward check did not run: %s' % (tf.get('reason') or 'no result')
        return [_gate('time_forward_precision', False, 'not run', need_p, GATE_NO_DATA, why),
                _gate('time_forward_recall', False, 'not run', need_r, GATE_NO_DATA, why)]
    bots, humans = int(tf.get('bot_ids', 0)), int(tf.get('human_ids', 0))
    c = tf.get('confusion') or {}
    precision, recall = float(tf.get('precision', 0.0)), float(tf.get('recall', 0.0))
    size = '%d bot / %d human identities after %s' % (bots, humans, tf.get('cut', '?'))
    if bots < min_bot or humans < min_human:
        p = _gate('time_forward_precision', False, round(precision, 4), need_p, GATE_NO_DATA, 'only ' + size)
    else:
        p = _gate('time_forward_precision', precision >= target, round(precision, 4), need_p,
                  detail='%s; %d human identities flagged' % (size, int(c.get('fp', 0))))
    r = _gate('time_forward_recall', recall >= min_recall, round(recall, 4), need_r,
              detail='%d of %d bot identities caught' % (int(c.get('tp', 0)), bots))
    return [p, r]


def _replay_gates(r, cfg):
    """replay_human_ids_stricter and replay_adds_value, from the Replay of the last 7 days (run_nightly.PromotionReplay, stored as
    replay7 after training). A candidate is worth promoting only if it catches bots the current protection misses without making any
    labelled human stricter: no human-labelled identity may get a stricter decision (clf_replay_max_human_ids, 0), and it must catch
    at least clf_replay_min_added (1) of: bot-labelled decisions newly made stricter, or flagged identities (not labelled human) that
    nothing stops now - at least one of their decisions in the window was let through by every rule, IP list, rate limit and the score
    (run_nightly.PromotionReplay, ids_flagged_unstopped)."""
    max_h = int(cfg['clf_replay_max_human_ids'])
    min_add = int(cfg['clf_replay_min_added'])
    need_h = '<= %d' % max_h
    need_v = '>= %d of either' % min_add
    if not isinstance(r, dict) or r.get('error'):
        why = ('the Replay of the last 7 days failed: %s' % r['error']) if isinstance(r, dict) else \
              'no Replay of the last 7 days yet: the nightly run computes it after training'
        return [_gate('replay_human_ids_stricter', False, 'no Replay', need_h, GATE_NO_DATA, why),
                _gate('replay_adds_value', False, 'no Replay', need_v, GATE_NO_DATA, why)]
    out = []
    if 'human_ids_stricter' not in r:
        out.append(_gate('replay_human_ids_stricter', False, 'not counted', need_h, GATE_NO_DATA,
                         'this Replay does not count identities: train the candidate again'))
    else:
        hid = int(r.get('human_ids_stricter') or 0)
        out.append(_gate('replay_human_ids_stricter', hid <= max_h, hid, need_h,
                         detail='%d of %d human-labelled decisions stricter' % (int(r.get('human_newly_restricted') or 0), int(r.get('human_rows') or 0))))
    caught = int(r.get('bot_newly_caught') or 0)
    detail = 'of %d bot-labelled decisions; %d identities flagged in all' % (int(r.get('bot_rows') or 0), int(r.get('ids_flagged') or 0))
    if 'ids_flagged_unstopped' in r:
        unstopped = int(r.get('ids_flagged_unstopped') or 0)
        out.append(_gate('replay_adds_value', caught >= min_add or unstopped >= min_add,
                         '%d bot-labelled decisions newly caught; %d flagged identities nothing stops now' % (caught, unstopped), need_v, detail=detail))
    elif caught >= min_add:
        out.append(_gate('replay_adds_value', True, '%d bot-labelled decisions newly caught; flagged identities not counted' % caught, need_v, detail=detail))
    else:
        out.append(_gate('replay_adds_value', False, '%d bot-labelled decisions newly caught; flagged identities not counted' % caught, need_v,
                         GATE_NO_DATA, 'this Replay is from before 2026.12.19 and does not count the flagged identities nothing stops now: '
                                       'train the candidate again'))
    return out


def gate_status(metrics, gate_cfg=None):
    """The gates, line by line, for stored metrics against the current settings: list of {name, ok, state, value, need[, detail]}.
    A bundle trained before the current EVAL_VERSION fails one line that says so, whatever its stored precision.

    Identity gates (human_ids, bot_ids, max_identity_share, label_sources) and test_precision since 2026.11.44; since 2026.12.19 also
    time_forward_precision, time_forward_recall, test_recall, replay_human_ids_stricter and replay_adds_value. A candidate is eligible
    only when every line is ok: "not enough data" is not eligible either."""
    cfg = dict(default_gate_cfg())
    cfg.update({k: v for k, v in (gate_cfg or {}).items() if k in cfg and v is not None})
    metrics = metrics if isinstance(metrics, dict) else {}
    version = int(metrics.get('eval_version') or 0)
    if version < EVAL_VERSION:
        return [_gate('evaluation', False, 'ungrouped split (before 2026.11.44)' if version < 2 else 'split by identity (before 2026.12.31)',
                      'train / validation / test split grouped by campaign: retrain')]
    g = metrics.get('gate_values') or {}
    test = metrics.get('test') or {}
    tc = test.get('confusion') or {}
    rows = [
        _gate('human_ids', int(g.get('human_ids', 0)) >= int(cfg['clf_min_human_ids']),
              int(g.get('human_ids', 0)), '>= %d' % int(cfg['clf_min_human_ids'])),
        _gate('bot_ids', int(g.get('bot_ids', 0)) >= int(cfg['clf_min_bot_ids']),
              int(g.get('bot_ids', 0)), '>= %d' % int(cfg['clf_min_bot_ids'])),
        _gate('max_identity_share', float(g.get('max_identity_share', 1.0)) <= float(cfg['clf_max_identity_share']),
              round(float(g.get('max_identity_share', 1.0)), 4), '<= %.2f' % float(cfg['clf_max_identity_share'])),
        _gate('label_sources', int(g.get('label_sources', 0)) >= int(cfg['clf_min_label_sources']),
              int(g.get('label_sources', 0)), '>= %d' % int(cfg['clf_min_label_sources'])),
        _gate('test_precision', bool(test.get('reached_target')) and float(test.get('precision', 0.0)) >= float(cfg['clf_target_precision']),
              round(float(test.get('precision', 0.0)), 4), '>= %.2f' % float(cfg['clf_target_precision'])),
    ]
    rows.extend(_tf_gates(metrics.get('time_forward'), cfg))
    need_tr = '>= %.2f' % float(cfg['clf_test_min_recall'])
    if 'recall' not in test or int(test.get('bot_ids', 0)) < 1:
        rows.append(_gate('test_recall', False, 'not measured', need_tr, GATE_NO_DATA, 'no bot identities in the test split'))
    else:
        rows.append(_gate('test_recall', float(test['recall']) >= float(cfg['clf_test_min_recall']), round(float(test['recall']), 4), need_tr,
                          detail='%d of %d bot identities caught' % (int(tc.get('tp', 0)), int(test.get('bot_ids', 0)))))
    rows.extend(_replay_gates(metrics.get('replay7'), cfg))
    return rows


def gate_line(g):
    """A gate that is not ok, in words (the not_eligible list, promotion refusals, the nightly note)."""
    if g.get('state') == GATE_NO_DATA:
        return '%s: not enough data, %s (needs %s)' % (g['name'], g.get('detail') or g['value'], g['need'])
    return '%s %s (needs %s)' % (g['name'], g['value'], g['need'])


def eligibility(metrics, gate_cfg=None):
    """(eligible, [failed gate lines as text]). Not eligible means: it cannot be promoted, and signals.clf cannot be switched on."""
    failed = [gate_line(g) for g in gate_status(metrics, gate_cfg) if not g['ok']]
    return (not failed), failed


def refresh_eligibility(model_path, gate_cfg=None):
    """Store eligible / not_eligible again in a bundle's metrics, after the Replay of the last 7 days was added (the replay gates have
    no data before it). Returns (eligible, failed) or None when the bundle cannot be read. inspect() always recomputes from the stored
    metrics against the current settings; this only keeps the stored flags and the nightly note honest."""
    from analyzer.model import load_bundle
    bundle, problem = load_bundle(model_path)
    if problem or not isinstance(bundle, dict):
        return None
    ok, failed = eligibility(bundle.get('metrics'), gate_cfg)
    set_metrics(model_path, {'eligible': ok, 'not_eligible': failed})
    return ok, failed


def _time_forward(matrix, target, ids, times, target_precision, random_state, campaigns, names):
    """Train on the campaigns seen first, test on the ones that appeared later (the last quarter of the time span). Skipped with
    a reason when the window spans less than two days or a part lacks campaigns of a class."""
    if times is None:
        return {'ok': False, 'reason': 'no timestamps'}
    groups = campaigns
    first = {}
    for t, g in zip(times, groups):
        g = str(g)
        if t and (g not in first or t < first[g]):
            first[g] = float(t)
    if not first:
        return {'ok': False, 'reason': 'no timestamps'}
    lo, hi = min(first.values()), max(first.values())
    if hi - lo < 2 * 86400:
        return {'ok': False, 'reason': 'the labelled campaigns span less than two days'}
    cut = lo + 0.75 * (hi - lo)
    early = numpy.asarray([first.get(str(g), lo) < cut for g in groups])
    late = ~early
    if late.sum() == 0:
        return {'ok': False, 'reason': 'no campaign started later than the others'}
    split = grouped_split(target[early], groups[early], val_size=0.25, test_size=0.0001, random_state=random_state)
    if split is None or len(set(target[late].tolist())) < 2:
        return {'ok': False, 'reason': 'not enough campaigns of each class before and after %s' % _day(cut)}
    idx_early = numpy.flatnonzero(early)
    tr = idx_early[numpy.concatenate([split[0], split[2]])]
    va = idx_early[split[1]]
    _model, test = _fit_and_score(matrix, target, ids, (tr, va, numpy.flatnonzero(late)), target_precision, random_state, names)
    test['ok'] = True
    test['cut'] = _day(cut)
    return test


def _day(ts):
    return time.strftime('%Y-%m-%d', time.gmtime(ts))


def train_report(X, y, model_path, groups=None, sources=None, times=None, min_positive=50, test_size=0.25,
                 target_precision=0.98, gate_cfg=None, random_state=0, features=None, campaigns=None, max_campaign_share=1.0,
                 min_requests=None):
    """Fit, evaluate honestly, and persist. Returns {written, reason, metrics}.

    * `groups` names the identity of each sample, `campaigns` its campaign (assign_campaigns; the identity itself when not
      given). The split is by campaign: no campaign is in two of train, validation and test, and none holds more than
      `max_campaign_share` of the identities of its class.
    * `features` names the columns of X (FEATURE_ORDER when not given). Columns without data are left out of the model.
    * The operating threshold is chosen on the validation identities and is never below THRESHOLD_FLOOR; every reported number is
      from the test identities, at that final threshold (the behaviour-only and the time-forward model too).
    * Classes are weighted (balanced, per identity), so 5,352 sessions of 8 scrapers do not drown 18 human sessions.
    * Gates (human / bot identities, the largest identity share, label sources, test precision and recall, time-forward precision
      and recall, and since 2026.12.19 the Replay of the last 7 days) decide whether the model is ELIGIBLE: training still writes a
      candidate below them, so the operator can see where it stands, but it cannot be promoted and signals.clf cannot be switched on.
      The Replay gates have no data until run_nightly adds the Replay after training (refresh_eligibility), so the eligibility stored
      here is NOT ELIGIBLE until then.
    * A "behaviour only" model without BEHAVIOUR_DROP is trained on the same split and reported next to it.
    """
    _require_sklearn()
    X = list(X or [])
    y = [int(v) for v in (y or [])]
    if len(X) != len(y):
        raise ValueError('X and y must have the same length')
    groups = list(groups) if groups is not None else ['s%d' % i for i in range(len(y))]
    if len(groups) != len(y):
        raise ValueError('groups and y must have the same length')

    positives = sum(1 for v in y if v == 1)
    negatives = len(y) - positives
    if positives < int(min_positive):
        return {'written': False, 'reason': '%d bot-labelled sessions is below clf_min_positive=%d' % (positives, int(min_positive)), 'metrics': None}
    if negatives == 0 or positives == 0:
        return {'written': False, 'reason': 'one class is missing (%d bot, %d human sessions)' % (positives, negatives), 'metrics': None}

    features = list(FEATURE_ORDER) if features is None else list(features)
    matrix = numpy.asarray(X, dtype=float)
    if matrix.ndim != 2 or matrix.shape[1] != len(features):
        raise ValueError('training vectors must have %d columns' % len(features))
    target = numpy.asarray(y, dtype=int)
    garr = numpy.asarray([str(g) for g in groups])
    campaigns = [str(c) for c in (garr if campaigns is None else campaigns)]
    if len(campaigns) != len(y):
        raise ValueError('campaigns and y must have the same length')

    keep, camp_info = cap_campaigns(garr, target, campaigns, max_campaign_share)
    keep = numpy.asarray(keep, dtype=bool)
    matrix, target, garr = matrix[keep], target[keep], garr[keep]
    carr = numpy.asarray(campaigns)[keep]
    sources = None if sources is None else [v for v, k in zip(sources, keep) if k]
    times = None if times is None else [v for v, k in zip(times, keep) if k]
    positives = int((target == 1).sum())
    negatives = int(len(target) - positives)

    split = grouped_split(target, carr, val_size=test_size, test_size=test_size, random_state=random_state)
    values = gate_values(target, garr, sources)
    if split is None:
        return {'written': False, 'metrics': None,
                'reason': 'too few identities to hold any out: %d human and %d bot identities in %d and %d campaigns (needs %d '
                          'campaigns of each)' % (values['human_ids'], values['bot_ids'], camp_info['human']['campaigns'],
                                                  camp_info['bot']['campaigns'], MIN_IDS_PER_CLASS)}

    used, left_out = select_features(matrix, target, garr, features)
    if not used:
        return {'written': False, 'metrics': None, 'reason': 'no feature has data that tells anything in this window'}
    matrix = matrix[:, [features.index(n) for n in used]]

    model, test = _fit_and_score(matrix, target, garr, split, target_precision, random_state, used)

    plain = [i for i, name in enumerate(used) if name not in BEHAVIOUR_DROP]
    _bmodel, behaviour = _fit_and_score(matrix[:, plain], target, garr, split, target_precision, random_state, [used[i] for i in plain])
    behaviour['features'] = [used[i] for i in plain]
    typical = {}
    for i, name in enumerate(used):
        col = matrix[target == 0, i]
        col = col[~numpy.isnan(col)]
        if len(col):
            typical[name] = float(numpy.median(col))

    tr, va, te = split
    metrics = {
        'eval_version': EVAL_VERSION,
        'split': 'grouped by campaign, stratified; threshold on validation, metrics on test',
        'campaigns': camp_info,
        'campaigns_test': {'bot': int(len(set(carr[te][target[te] == 1].tolist()))), 'human': int(len(set(carr[te][target[te] == 0].tolist())))},
        'features': used,
        'left_out': left_out,
        'min_requests': min_requests,
        'n_train': int(len(tr)), 'n_val': int(len(va)), 'n_test': int(len(te)),
        'ids_train': int(len(set(garr[tr].tolist()))), 'ids_val': int(len(set(garr[va].tolist()))), 'ids_test': int(len(set(garr[te].tolist()))),
        'n_positive': int(positives), 'n_negative': int(negatives),
        'labels': label_counts(target, garr, sources),
        'gate_values': values,
        'test': test,
        'behaviour_only': behaviour,
        'time_forward': _time_forward(matrix, target, garr, times, target_precision, random_state, carr, used),
        'class_weight': 'balanced per identity',
        'target_precision': float(target_precision),
        # The flat keys older readers (the job result, format_metrics, the panel) know, from the TEST identities.
        'precision': test['precision'], 'recall': test['recall'], 'f1': test['f1'], 'pr_auc': test['pr_auc'],
        'confusion': test['confusion'], 'threshold': test['threshold'], 'reached_target': test['reached_target'],
        'human_fpr': test['human_fpr'], 'human_fpr_upper': test['human_fpr_upper'], 'fpr_meaningful': test['fpr_meaningful'],
    }
    ok, failed = eligibility(metrics, dict(gate_cfg or {}, clf_target_precision=target_precision))
    metrics['eligible'] = ok
    metrics['not_eligible'] = failed

    from analyzer.model import _dump_atomic
    _dump_atomic({'model': model, 'feature_order': used, 'threshold': test['threshold'], 'metrics': metrics,
                  'trained_at': time.time(), 'eval_version': EVAL_VERSION, 'left_out': left_out, 'typical': typical,
                  'min_requests': min_requests}, model_path)
    return {'written': True, 'reason': '', 'metrics': metrics}


def train(X, y, model_path, min_positive=50, test_size=0.25, target_precision=0.98, random_state=0, groups=None, sources=None,
          times=None, gate_cfg=None):
    """train_report() that returns True when a bundle was written (the old signature; groups default to one per session, which
    only a test should rely on)."""
    return bool(train_report(X, y, model_path, groups=groups, sources=sources, times=times, min_positive=min_positive,
                             test_size=test_size, target_precision=target_precision, gate_cfg=gate_cfg,
                             random_state=random_state)['written'])


def set_metrics(model_path, extra):
    """Merge `extra` into a stored bundle's metrics (the promotion Replay summary is added after training)."""
    from analyzer.model import _dump_atomic, load_bundle
    bundle, problem = load_bundle(model_path)
    if problem or not isinstance(bundle, dict):
        return False
    metrics = dict(bundle.get('metrics') or {})
    metrics.update(extra)
    bundle['metrics'] = metrics
    _dump_atomic(bundle, model_path)
    return True


def _known_features(names):
    """A bundle carries its own feature list (2026.12.31); an older one carries features.FEATURE_ORDER. Both load."""
    return isinstance(names, list) and bool(names) and all(n in KNOWN_FEATURES for n in names)


def load(model_path):
    """Return the persisted bundle, or None when there is nothing usable."""
    if not SKLEARN_AVAILABLE:
        return None
    from analyzer.model import load_bundle
    bundle, problem = load_bundle(model_path)      # never unpickles a file somebody else could have written; a version mismatch is "unusable"
    if problem:
        return None
    if not isinstance(bundle, dict):
        return None
    if not _known_features(bundle.get('feature_order')):
        return None                # it names a feature this analyzer cannot compute: the model is stale
    if 'model' not in bundle:
        return None
    return bundle


def inspect(model_path, gate_cfg=None):
    """Why a classifier bundle did or did not load. Returns a dict, never raises.

    Same reasoning as model.inspect: a stale classifier stops gv:clf being
    written, and with signals.clf on the effective score silently drops.
    """
    out = {'exists': False, 'loadable': False, 'stale': False, 'unusable': False,
           'feature_order': None, 'metrics': None, 'error': '', 'eligible': False, 'not_eligible': [], 'gates': []}
    if not os.path.isfile(model_path):
        out['error'] = 'no file at %s' % model_path
        return out
    out['exists'] = True
    if not SKLEARN_AVAILABLE:
        out['error'] = 'scikit-learn unavailable'
        return out
    from analyzer.model import load_bundle
    bundle, problem = load_bundle(model_path)
    if problem:
        out['error'] = problem
        out['unusable'] = True
        return out
    if not isinstance(bundle, dict) or 'model' not in bundle:
        out['error'] = 'not a classifier bundle'
        return out
    out['feature_order'] = bundle.get('feature_order')
    out['metrics'] = bundle.get('metrics') if isinstance(bundle.get('metrics'), dict) else None
    if not _known_features(out['feature_order']):
        out['stale'] = True
        out['error'] = 'feature mismatch: the bundle names features this analyzer cannot compute'
        return out
    out['loadable'] = True
    out['gates'] = gate_status(out['metrics'], gate_cfg)
    out['eligible'], out['not_eligible'] = eligibility(out['metrics'], gate_cfg)
    return out


SCORE_BATCH = 20000


def probabilities(bundle, vectors):
    """The bot probability (0.0 .. 1.0) of many vectors at once; a vector that cannot be scored is None."""
    _require_sklearn()
    if bundle is None:
        raise ClassifierUnavailable('no classifier bundle loaded')
    out = []
    for i in range(0, len(vectors), SCORE_BATCH):
        chunk = vectors[i:i + SCORE_BATCH]
        try:
            matrix = numpy.asarray([list(v) for v in chunk], dtype=float)
            out.extend(float(p) for p in bundle['model'].predict_proba(matrix)[:, 1])
        except Exception:
            for v in chunk:
                try:
                    out.append(float(bundle['model'].predict_proba(numpy.asarray([list(v)], dtype=float))[0][1]))
                except Exception:
                    out.append(None)
    return out


def _level(probability):
    """A probability as the 0..100 bot-likelihood level the guard reads."""
    return int(max(0, min(100, round(probability * 100))))


def score_many(bundle, vectors):
    """score() for many vectors at once (see model.score_many): the same levels, a vector that cannot be scored is None."""
    return [None if p is None else _level(p) for p in probabilities(bundle, vectors)]


def score(bundle, vector):
    """Map one feature vector to a bot-likelihood level in 0..100.

    Straight from predict_proba, so the level is a calibrated-ish probability
    rather than an arbitrary scale, and the same vector always yields the same
    number. The operating threshold lives in the bundle for reporting; the
    guard applies its own weight to the level and does not see the threshold.
    """
    _require_sklearn()
    if bundle is None:
        raise ClassifierUnavailable('no classifier bundle loaded')
    matrix = numpy.asarray([list(vector)], dtype=float)
    return _level(float(bundle['model'].predict_proba(matrix)[0][1]))


def format_metrics(metrics, gate_cfg=None):
    """One English block an operator can read without opening anything."""
    if not metrics:
        return 'No stored metrics.'
    lines = []
    if int(metrics.get('eval_version') or 0) < EVAL_VERSION:
        lines.append('  trained before 2026.12.31 on a split that was not grouped by campaign: its numbers do not mean what they say.')
        lines.append('  NOT ELIGIBLE: retrain (run_nightly.py --train-clf --candidate) and promote an eligible candidate.')
        return '\n'.join(lines)
    lab = metrics.get('labels') or {}
    for side in ('bot', 'human'):
        part = lab.get(side) or {}
        src = ', '.join('%s %d ids / %d sessions' % (k, v.get('ids', 0), v.get('sessions', 0)) for k, v in sorted((part.get('sources') or {}).items()))
        lines.append('  %-5s %d identities, %d sessions (%s)' % (side, part.get('ids', 0), part.get('sessions', 0), src or 'none'))
    lines.append('  split by campaign: train %d / validation %d / test %d identities'
                 % (metrics.get('ids_train', 0), metrics.get('ids_val', 0), metrics.get('ids_test', 0)))
    for side in ('bot', 'human'):
        c = (metrics.get('campaigns') or {}).get(side) or {}
        lines.append('  %-5s %d campaigns, the largest holds %.0f %% of the identities (%d left out by the cap)'
                     % (side, c.get('campaigns', 0), 100 * c.get('largest_share', 0.0), c.get('left_out', 0)))
    if metrics.get('left_out'):
        lines.append('  features left out: %s' % ', '.join('%s (%s)' % kv for kv in sorted(metrics['left_out'].items())))
    for title, part in (('full model', metrics.get('test') or {}), ('behaviour only', metrics.get('behaviour_only') or {})):
        c = part.get('confusion') or {}
        lines.append('  %s, test identities: precision %.3f recall %.3f F1 %.3f PR-AUC %.3f; tn=%d fp=%d fn=%d tp=%d'
                     % (title, part.get('precision', 0.0), part.get('recall', 0.0), part.get('f1', 0.0), part.get('pr_auc', 0.0),
                        c.get('tn', 0), c.get('fp', 0), c.get('fn', 0), c.get('tp', 0)))
        lines.append('    human false positives %d of %d (%.1f %%), 95 %% upper bound %.1f %%%s'
                     % (c.get('fp', 0), part.get('human_ids', 0), 100 * part.get('human_fpr', 0.0), 100 * part.get('human_fpr_upper', 1.0),
                        '' if part.get('fpr_meaningful') else ' - too few human identities: this rate means nothing yet'))
    tf = metrics.get('time_forward') or {}
    if tf.get('ok'):
        lines.append('  time-forward (train before %s, test after): precision %.3f recall %.3f, human FP %d of %d'
                     % (tf.get('cut', '?'), tf.get('precision', 0.0), tf.get('recall', 0.0), (tf.get('confusion') or {}).get('fp', 0), tf.get('human_ids', 0)))
    else:
        lines.append('  time-forward check: skipped (%s)' % tf.get('reason', 'not run'))
    lines.append('  operating threshold %.3f (chosen on validation, never below %.1f, target precision %.2f)'
                 % (metrics.get('threshold', 0.0), THRESHOLD_FLOOR, metrics.get('target_precision', 0.0)))
    for g in gate_status(metrics, gate_cfg):
        state = {GATE_OK: 'ok', GATE_NO_DATA: 'NO DATA'}.get(g.get('state'), 'FAIL')
        lines.append('  gate %-26s %-7s %s (needs %s)%s' % (g['name'], state, g['value'], g['need'],
                                                          (' - ' + g['detail']) if g.get('detail') else ''))
    ok, _failed = eligibility(metrics, gate_cfg)
    lines.append('  ELIGIBLE: it can be promoted.' if ok else '  NOT ELIGIBLE: it cannot be promoted and signals.clf cannot be switched on.')
    return '\n'.join(lines)
