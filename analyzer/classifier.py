"""Supervised bot classifier - offline only, like every other model here.

Same discipline as model.py: guarded import, persisted bundle, deterministic
scoring, never invoked in the request path. The guard reads one integer from
Redis and knows nothing about any of this.

WHY A SECOND MODEL ON THE SAME FEATURES
---------------------------------------
Feature vectors come from features.FEATURE_ORDER, unchanged. That is
deliberate. An Isolation Forest learns a density - "how unusual is this?" - and
a gradient-boosted classifier learns a boundary - "which side of the labelled
examples does this fall on?". On identical inputs those are genuinely different
signals, and either can be right when the other is wrong. Adding new features
at the same time would make it impossible to tell whether an improvement came
from the new model or the new inputs.

WHY PRECISION, NOT ACCURACY
---------------------------
The classes are heavily imbalanced, so accuracy is meaningless: a model that
calls everything human scores 97% and is worthless. Worse, the two errors do
not cost the same. A false negative is one scraped page. A false positive is a
paying customer who cannot reach the site and does not come back. So the
operating threshold is chosen as the lowest one that still reaches a target
precision on held-out data, and precision, recall, F1 and PR-AUC are printed on
every training run.
"""

from __future__ import print_function

import os

from analyzer import fsmode
from analyzer.features import FEATURE_ORDER

try:
    import numpy
    import joblib
    from sklearn.ensemble import HistGradientBoostingClassifier
    from sklearn.metrics import (average_precision_score, confusion_matrix,
                                 precision_recall_curve)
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


def choose_threshold(y_true, scores, target_precision):
    """Lowest probability threshold whose precision reaches the target.

    Lowest, not best: among the thresholds that are precise enough we want the
    one that catches the most bots. Falls back to the most precise threshold
    available when nothing reaches the target, and reports the precision it
    actually achieved so the operator is never misled into enabling a signal
    that did not meet its bar.
    """
    precision, recall, thresholds = precision_recall_curve(y_true, scores)
    best = None
    # precision_recall_curve returns len(thresholds) + 1 precision entries.
    for index, cut in enumerate(thresholds):
        if precision[index] >= target_precision:
            if best is None or cut < best[0]:
                best = (float(cut), float(precision[index]), float(recall[index]))
    if best is not None:
        return {'threshold': best[0], 'precision': best[1], 'recall': best[2],
                'reached_target': True}
    # Nothing was precise enough: take the most precise operating point there is.
    index = int(numpy.argmax(precision[:-1])) if len(precision) > 1 else 0
    cut = float(thresholds[index]) if len(thresholds) else 1.0
    return {'threshold': cut, 'precision': float(precision[index]),
            'recall': float(recall[index]), 'reached_target': False}


EVAL_VERSION = 2              # 2026.11.44: grouped three-way split, class weights, gates. A bundle without it is never eligible.
# The features a "behaviour only" model leaves out: everything that says how a client announces itself (script UA, few headers, no
# Accept-Language), the guard's own static score and the outcome coverage. What is left is how it browses.
BEHAVIOUR_DROP = ('script_ratio', 'few_hdr_ratio', 'no_al_ratio', 'score_mean', 'outcome_cov')
FPR_CONFIDENCE = 0.95         # one-sided upper bound on the human false-positive rate
FPR_MEANINGFUL = 0.05         # a measured human FPR means something only when its upper bound is at most this
MIN_IDS_PER_CLASS = 3         # one identity each for train, validation and test


def default_gate_cfg():
    return {'clf_min_human_ids': 300, 'clf_min_bot_ids': 50, 'clf_max_identity_share': 0.10, 'clf_min_label_sources': 2,
            'clf_target_precision': 0.98}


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


def _fit_and_score(matrix, target, groups, split, target_precision, random_state):
    tr, va, te = split
    model = _fit(matrix[tr], target[tr], groups[tr], random_state)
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


def gate_status(metrics, gate_cfg=None):
    """The gates, line by line, for stored metrics against the current settings: list of {name, ok, value, need}. A bundle trained
    before 2026.11.44 (no EVAL_VERSION) fails one line that says so, whatever its stored precision."""
    cfg = dict(default_gate_cfg())
    cfg.update({k: v for k, v in (gate_cfg or {}).items() if k in cfg and v is not None})
    metrics = metrics if isinstance(metrics, dict) else {}
    if int(metrics.get('eval_version') or 0) < EVAL_VERSION:
        return [{'name': 'evaluation', 'ok': False, 'value': 'ungrouped split (before 2026.11.44)',
                 'need': 'grouped train / validation / test split: retrain'}]
    g = metrics.get('gate_values') or {}
    test = metrics.get('test') or {}
    return [
        {'name': 'human_ids', 'ok': int(g.get('human_ids', 0)) >= int(cfg['clf_min_human_ids']),
         'value': int(g.get('human_ids', 0)), 'need': '>= %d' % int(cfg['clf_min_human_ids'])},
        {'name': 'bot_ids', 'ok': int(g.get('bot_ids', 0)) >= int(cfg['clf_min_bot_ids']),
         'value': int(g.get('bot_ids', 0)), 'need': '>= %d' % int(cfg['clf_min_bot_ids'])},
        {'name': 'max_identity_share', 'ok': float(g.get('max_identity_share', 1.0)) <= float(cfg['clf_max_identity_share']),
         'value': round(float(g.get('max_identity_share', 1.0)), 4), 'need': '<= %.2f' % float(cfg['clf_max_identity_share'])},
        {'name': 'label_sources', 'ok': int(g.get('label_sources', 0)) >= int(cfg['clf_min_label_sources']),
         'value': int(g.get('label_sources', 0)), 'need': '>= %d' % int(cfg['clf_min_label_sources'])},
        {'name': 'test_precision', 'ok': bool(test.get('reached_target')) and float(test.get('precision', 0.0)) >= float(cfg['clf_target_precision']),
         'value': round(float(test.get('precision', 0.0)), 4), 'need': '>= %.2f' % float(cfg['clf_target_precision'])},
    ]


def eligibility(metrics, gate_cfg=None):
    """(eligible, [failed gate lines as text]). Not eligible means: it cannot be promoted, and signals.clf cannot be switched on."""
    failed = ['%s %s (needs %s)' % (g['name'], g['value'], g['need']) for g in gate_status(metrics, gate_cfg) if not g['ok']]
    return (not failed), failed


def _time_forward(matrix, target, groups, times, target_precision, random_state):
    """Train on the identities seen first, test on the ones that appeared later (the last quarter of the time span). Skipped with
    a reason when the window spans less than two days or a part lacks identities of a class."""
    if times is None:
        return {'ok': False, 'reason': 'no timestamps'}
    first = {}
    for t, g in zip(times, groups):
        g = str(g)
        if t and (g not in first or t < first[g]):
            first[g] = float(t)
    if not first:
        return {'ok': False, 'reason': 'no timestamps'}
    lo, hi = min(first.values()), max(first.values())
    if hi - lo < 2 * 86400:
        return {'ok': False, 'reason': 'the labelled identities span less than two days'}
    cut = lo + 0.75 * (hi - lo)
    early = numpy.asarray([first.get(str(g), lo) < cut for g in groups])
    late = ~early
    if late.sum() == 0:
        return {'ok': False, 'reason': 'no later identities'}
    split = grouped_split(target[early], groups[early], val_size=0.25, test_size=0.0001, random_state=random_state)
    if split is None or len(set(target[late].tolist())) < 2:
        return {'ok': False, 'reason': 'not enough identities of each class before and after %s' % _day(cut)}
    idx_early = numpy.flatnonzero(early)
    tr = idx_early[numpy.concatenate([split[0], split[2]])]
    va = idx_early[split[1]]
    model, test = _fit_and_score(matrix, target, groups, (tr, va, numpy.flatnonzero(late)), target_precision, random_state)
    test['ok'] = True
    test['cut'] = _day(cut)
    return test


def _day(ts):
    import time as _time
    return _time.strftime('%Y-%m-%d', _time.gmtime(ts))


def train_report(X, y, model_path, groups=None, sources=None, times=None, min_positive=50, test_size=0.25,
                 target_precision=0.98, gate_cfg=None, random_state=0):
    """Fit, evaluate honestly, and persist. Returns {written, reason, metrics}.

    * The split is by identity (device id, else address): no identity is in two of train, validation and test.
    * The operating threshold is chosen on the validation identities; every reported number is from the test identities.
    * Classes are weighted (balanced, per identity), so 5,352 sessions of 8 scrapers do not drown 18 human sessions.
    * Gates (human / bot identities, the largest identity share, label sources, test precision) decide whether the model is
      ELIGIBLE: training still writes a candidate below them, so the operator can see where it stands, but it cannot be promoted and
      signals.clf cannot be switched on.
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

    matrix = numpy.asarray(X, dtype=float)
    if matrix.ndim != 2 or matrix.shape[1] != len(FEATURE_ORDER):
        raise ValueError('training vectors must have %d columns' % len(FEATURE_ORDER))
    target = numpy.asarray(y, dtype=int)
    garr = numpy.asarray([str(g) for g in groups])

    split = grouped_split(target, garr, val_size=test_size, test_size=test_size, random_state=random_state)
    values = gate_values(target, garr, sources)
    if split is None:
        return {'written': False, 'metrics': None,
                'reason': 'too few identities to hold any out: %d human and %d bot identities (needs %d of each)'
                          % (values['human_ids'], values['bot_ids'], MIN_IDS_PER_CLASS)}

    model, test = _fit_and_score(matrix, target, garr, split, target_precision, random_state)

    keep = [i for i, name in enumerate(FEATURE_ORDER) if name not in BEHAVIOUR_DROP]
    _bmodel, behaviour = _fit_and_score(matrix[:, keep], target, garr, split, target_precision, random_state)
    behaviour['features'] = [FEATURE_ORDER[i] for i in keep]

    tr, va, te = split
    metrics = {
        'eval_version': EVAL_VERSION,
        'split': 'grouped by identity, stratified; threshold on validation, metrics on test',
        'n_train': int(len(tr)), 'n_val': int(len(va)), 'n_test': int(len(te)),
        'ids_train': int(len(set(garr[tr].tolist()))), 'ids_val': int(len(set(garr[va].tolist()))), 'ids_test': int(len(set(garr[te].tolist()))),
        'n_positive': int(positives), 'n_negative': int(negatives),
        'labels': label_counts(target, garr, sources),
        'gate_values': values,
        'test': test,
        'behaviour_only': behaviour,
        'time_forward': _time_forward(matrix, target, garr, times, target_precision, random_state),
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
    _dump_atomic({'model': model, 'feature_order': list(FEATURE_ORDER), 'threshold': test['threshold'], 'metrics': metrics,
                  'trained_at': None, 'eval_version': EVAL_VERSION}, model_path)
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
    if bundle.get('feature_order') != list(FEATURE_ORDER):
        return None                # feature set changed: the model is stale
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
    if out['feature_order'] != list(FEATURE_ORDER):
        out['stale'] = True
        out['error'] = ('feature order mismatch: bundle has %d features, the '
                        'analyzer now has %d'
                        % (len(out['feature_order'] or []), len(FEATURE_ORDER)))
        return out
    out['loadable'] = True
    out['gates'] = gate_status(out['metrics'], gate_cfg)
    out['eligible'], out['not_eligible'] = eligibility(out['metrics'], gate_cfg)
    return out


SCORE_BATCH = 20000


def score_many(bundle, vectors):
    """score() for many vectors at once (see model.score_many): the same levels, a vector that cannot be scored is None."""
    _require_sklearn()
    if bundle is None:
        raise ClassifierUnavailable('no classifier bundle loaded')
    out = []
    for i in range(0, len(vectors), SCORE_BATCH):
        chunk = vectors[i:i + SCORE_BATCH]
        try:
            matrix = numpy.asarray([list(v) for v in chunk], dtype=float)
            for p in bundle['model'].predict_proba(matrix)[:, 1]:
                out.append(int(max(0, min(100, round(float(p) * 100)))))
        except Exception:
            for v in chunk:
                try:
                    out.append(score(bundle, v))
                except Exception:
                    out.append(None)
    return out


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
    probability = float(bundle['model'].predict_proba(matrix)[0][1])
    return int(max(0, min(100, round(probability * 100))))


def format_metrics(metrics, gate_cfg=None):
    """One English block an operator can read without opening anything."""
    if not metrics:
        return 'No stored metrics.'
    lines = []
    if int(metrics.get('eval_version') or 0) < EVAL_VERSION:
        lines.append('  trained before 2026.11.44 on a split that was not grouped by identity: its numbers do not mean anything.')
        lines.append('  NOT ELIGIBLE: retrain (run_nightly.py --train-clf --candidate) and promote an eligible candidate.')
        return '\n'.join(lines)
    lab = metrics.get('labels') or {}
    for side in ('bot', 'human'):
        part = lab.get(side) or {}
        src = ', '.join('%s %d ids / %d sessions' % (k, v.get('ids', 0), v.get('sessions', 0)) for k, v in sorted((part.get('sources') or {}).items()))
        lines.append('  %-5s %d identities, %d sessions (%s)' % (side, part.get('ids', 0), part.get('sessions', 0), src or 'none'))
    lines.append('  split by identity: train %d / validation %d / test %d identities'
                 % (metrics.get('ids_train', 0), metrics.get('ids_val', 0), metrics.get('ids_test', 0)))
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
    lines.append('  operating threshold %.3f (chosen on validation, target precision %.2f)'
                 % (metrics.get('threshold', 0.0), metrics.get('target_precision', 0.0)))
    for g in gate_status(metrics, gate_cfg):
        lines.append('  gate %-20s %-6s %s (needs %s)' % (g['name'], 'ok' if g['ok'] else 'FAIL', g['value'], g['need']))
    ok, _failed = eligibility(metrics, gate_cfg)
    lines.append('  ELIGIBLE: it can be promoted.' if ok else '  NOT ELIGIBLE: it cannot be promoted and signals.clf cannot be switched on.')
    return '\n'.join(lines)
