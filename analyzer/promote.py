"""Candidate model promotion.

Extending FEATURE_ORDER makes every existing bundle stale, and both load()
functions correctly refuse one. Left alone that means gv:ml and gv:clf stop
being written, the keys expire within a day, and - if signals.ml or signals.clf
are enabled - the effective score quietly drops for everyone until retraining
lands. A system silently becoming more permissive is exactly the kind of
failure nobody notices.

So training during a migration writes to a candidate path, the live model keeps
working, and promotion is an explicit act that checks the candidate first.
"""

from __future__ import print_function

import os
import shutil

from analyzer import classifier as clf_mod
from analyzer import features as features_mod
from analyzer import model as model_mod

KINDS = ('ml', 'clf')


def paths_for(kind, cfg):
    """Return (live_path, candidate_path) for a model kind."""
    if kind == 'ml':
        return cfg['model_path'], cfg['model_candidate_path']
    if kind == 'clf':
        return cfg['clf_path'], cfg['clf_candidate_path']
    raise ValueError('unknown model kind: %r' % (kind,))


def check(kind, cfg):
    """Inspect a candidate and decide whether it may be promoted.

    Returns {ok, reason, inspection}. Refuses a missing candidate, a
    feature-order mismatch, and - for the classifier - stored metrics below
    clf_target_precision, because promoting a model that never reached its
    precision bar is how a false-positive problem gets shipped.
    """
    if kind not in KINDS:
        return {'ok': False, 'reason': 'unknown model kind: %s' % kind, 'inspection': None}
    _live, candidate = paths_for(kind, cfg)

    info = model_mod.inspect(candidate) if kind == 'ml' else clf_mod.inspect(candidate, clf_mod.gate_cfg_from(cfg))

    if not info['exists']:
        return {'ok': False,
                'reason': 'no candidate at %s. Train one first with '
                          'run_nightly.py --%s --candidate'
                          % (candidate, 'train' if kind == 'ml' else 'train-clf'),
                'inspection': info}
    if info['stale']:
        return {'ok': False,
                'reason': 'the candidate does not match the current feature set (%s). '
                          'Retrain it: the analyzer now has %d features.'
                          % (info['error'], len(features_mod.FEATURE_ORDER)),
                'inspection': info}
    if not info['loadable']:
        return {'ok': False, 'reason': info['error'] or 'candidate is not usable',
                'inspection': info}

    if kind == 'clf':
        metrics = info.get('metrics') or {}
        target = float(cfg.get('clf_target_precision', 0.98))
        precision = float(metrics.get('precision', 0.0))
        if not metrics:
            return {'ok': False, 'reason': 'the candidate carries no stored metrics',
                    'inspection': info}
        if precision < target:
            return {'ok': False,
                    'reason': 'held-out precision %.3f is below the target %.2f. '
                              'Promoting this would restrict real users.'
                              % (precision, target),
                    'inspection': info}
        # 2026.11.44: the gates (identities, identity share, label sources, test precision on a grouped split) and the Replay of
        # the last 7 days that the operator must have been shown. A bundle trained before has no grouped evaluation at all.
        # 2026.12.19: also time-forward precision (on enough later identities) and recall, test recall, no labelled human made
        # stricter in the Replay, and the Replay must catch something the current protection misses (classifier.gate_status).
        if not info.get('eligible'):
            return {'ok': False,
                    'reason': 'the candidate is not eligible: %s' % '; '.join(info.get('not_eligible') or ['no gate data']),
                    'inspection': info}
        if not isinstance(metrics.get('replay7'), dict) or metrics['replay7'].get('error'):
            return {'ok': False,
                    'reason': 'the candidate has no Replay summary of the last 7 days%s: train it again (it is computed after training)'
                              % ((' (' + str(metrics['replay7'].get('error')) + ')') if isinstance(metrics.get('replay7'), dict) else ''),
                    'inspection': info}

    return {'ok': True, 'reason': 'candidate passes every check', 'inspection': info}


def promote(kind, cfg):
    """Move a checked candidate over the live path.

    The move is os.replace when candidate and live are on one filesystem (the default paths are siblings in analyzer/): one atomic
    rename. When they are not, shutil.move would copy straight over the live path (not atomic, and a half-written live model is worse
    than a stale one), so the candidate is copied beside the live file first and renamed into place. Callers take the write lock
    (analyzer/worker.py WriteLock) so a training run cannot swap the candidate between check() and the move.
    """
    verdict = check(kind, cfg)
    if not verdict['ok']:
        return verdict
    live, candidate = paths_for(kind, cfg)
    try:
        try:
            os.replace(candidate, live)
        except OSError:
            tmp = '%s.tmp.%d' % (live, os.getpid())
            try:
                shutil.copy2(candidate, tmp)
                os.replace(tmp, live)
            finally:
                if os.path.exists(tmp):
                    os.unlink(tmp)
            os.unlink(candidate)
    except Exception as exc:
        return {'ok': False, 'reason': 'could not move the candidate into place: %s' % exc,
                'inspection': verdict['inspection']}
    verdict['promoted_to'] = live
    verdict['reason'] = 'promoted %s to %s' % (os.path.basename(candidate), live)
    return verdict


def live_status(cfg):
    """Inspect both live models, for the stale-model warning."""
    return {'ml': model_mod.inspect(cfg['model_path']),
            'clf': clf_mod.inspect(cfg['clf_path'], clf_mod.gate_cfg_from(cfg))}


def replay_text(summary):
    """The promotion Replay summary in words (ctl.py promote-model clf prints it before it asks)."""
    if not isinstance(summary, dict):
        return 'No Replay summary.'
    if summary.get('error'):
        return 'Replay summary unavailable: %s' % summary['error']
    lines = ['Replay of the last %d days with this candidate and signals.clf on (computed %s):'
             % (int(summary.get('days', 7)), summary.get('at', '?')),
             '  %d decisions, %d identities scored, %d of them at or above the threshold'
             % (summary.get('considered', 0), summary.get('ids_scored', 0), summary.get('ids_flagged', 0)),
             '  %d decisions would be stricter (%d identities): %s'
             % (summary.get('stricter', 0), summary.get('ids_stricter', 0),
                ', '.join('%s %d' % kv for kv in sorted((summary.get('movement') or {}).items())) or 'none'),
             '  human-labelled: %d of %d decisions stricter (%d identities); bot-labelled: %d of %d'
             % (summary.get('human_newly_restricted', 0), summary.get('human_rows', 0), summary.get('human_ids_stricter', 0),
                summary.get('bot_newly_caught', 0), summary.get('bot_rows', 0))]
    if 'ids_flagged_unstopped' in summary:
        lines.append('  %d flagged identities (not labelled human) that nothing stops now: no rule, IP list, rate limit or score stopped '
                     'at least one of their decisions' % summary.get('ids_flagged_unstopped', 0))
    return '\n'.join(lines)


def stale_warning(kind, info):
    """The loud one-line warning naming the fix, or '' when nothing is wrong."""
    if info and info.get('unusable'):
        return ('WARNING: the live %s model cannot be used (%s). No gv:%s verdicts are written until it is replaced; the guard keeps working '
                'without that signal (nothing is blocked more because of it). The next nightly run trains a new one by itself%s.'
                % (kind, info.get('error', 'unreadable'), kind,
                   '' if kind == 'ml' else ' once there are enough labelled sessions'))
    if not info or not info.get('stale'):
        return ''
    return ('WARNING: the live %s model is stale (%s). No gv:%s verdicts will be '
            'written until it is replaced, and if signals.%s is on the effective '
            'score has silently dropped. Fix: run_nightly.py --%s --candidate, '
            'then ctl.py promote-model %s.'
            % (kind, info.get('error', 'feature order mismatch'), kind, kind,
               'train' if kind == 'ml' else 'train-clf', kind))
