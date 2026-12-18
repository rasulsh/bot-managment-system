"""Training-label derivation, and the circularity guard.

WHY challenge_unsolved IS NOT A TRAINING LABEL
----------------------------------------------
challenge_unsolved records that the guard served a gate and got no answer. It
is the guard's own decision handed back as ground truth. A model trained on it
learns to reproduce the rules that produced it - it will score brilliantly
offline, agree with the existing rules almost perfectly, and add nothing
whatsoever in production, because everything it flags was already flagged.
Worse, it inherits every bias of those rules, including their false positives:
a real customer on a locked-down browser who could not run the challenge script
is labelled a bot and teaches the model to block people like them.

It stays a reputation input, where its circularity is visible, bounded by a
fixed weight, and easy to reason about. It never becomes a label.

The positives below are independent of the guard's gating decisions (a request that was served or blocked does not decide them), but not of every FEATURE: the honeypot request and the HP_HIST score it causes used to leak into score_mean and notfound_ratio, which features.clf_features() now removes for the classifier. A
honeypot hit is a link no human can see, a botv=='bad' verdict comes from
reverse DNS the guard never consults in band, and ground truth comes from the
operator. The negatives require evidence of a person, not merely the absence of
evidence of a bot.
"""

from __future__ import print_function

import os
import sys

try:
    from urllib.parse import unquote_plus
except ImportError:            # Python 2
    from urllib import unquote_plus

# A negative needs all of these. Deliberately strict: a wrong negative teaches
# the model that a scraper is a customer, which is the expensive direction.
MIN_HUMAN_DWELL_S = 20.0    # median session dwell that reads as a real visit
MIN_HUMAN_SESSIONS = 2      # one session is not a browsing history

# A completed purchase (2026.12.09). The front-controller routes (?route=..., OpenCart) whose page the customer's OWN browser reaches
# when the payment gateway sends it back to the shop. '*' is exactly one route segment. Only a gateway return counts: a bot can
# reach the cart or the checkout form (it has), but not a gateway's payment page and back. The token cookie is SameSite=Lax, so it
# rides on that top-level GET navigation and never on a gateway's server-to-server call, which is why the row must be a navigation
# (nav 1). Set in the analyzer config file (purchase_routes).
DEFAULT_PURCHASE_ROUTES = ('payment/*/callback',)


def load_ground_truth(path):
    """Read an operator label file into {identity: 0|1}.

    Format: one `key,label` per line; blank lines and # comments ignored.
    A missing or unreadable file yields an empty dict - ground truth is
    optional, and its absence must never be an error.

    This is how real labels enter the system: run a scraper you control against
    a staging copy, then list those device ids or addresses as positives.
    """
    truth = {}
    if not path or not os.path.isfile(path):
        return truth
    try:
        with open(path, 'r') as handle:
            for line in handle:
                line = line.strip()
                if not line or line.startswith('#'):
                    continue
                if ',' not in line:
                    continue
                key, _, label = line.partition(',')
                key = key.strip()
                label = label.strip()
                if not key or label not in ('0', '1'):
                    continue
                truth[key] = int(label)
    except Exception as exc:
        print('WARN: could not read ground truth from %s: %s' % (path, exc), file=sys.stderr)
        return {}
    return truth


SOURCE_GROUND_TRUTH = 'ground_truth'
SOURCE_HONEYPOT = 'honeypot'
SOURCE_REFUTED = 'refuted_claim'
SOURCE_HUMAN = 'human'
SOURCE_PURCHASED = 'purchased'


def query_route(query):
    """The value of the first `route` parameter of a logged query string ('' for none). Pure."""
    for part in str(query or '').split('&'):
        name, eq, value = part.partition('=')
        if eq and name == 'route':
            try:
                return unquote_plus(value)
            except Exception:
                return value
    return ''


def route_matches(route, patterns):
    """Whether a route matches one of the patterns: segment by segment, '*' is any one non-empty segment, the segment count must
    be the same (payment/*/callback matches payment/snapp_financing/callback, not payment/x/callback/y or newcheckout/payment). Pure."""
    segs = str(route or '').strip('/').split('/')
    if segs == ['']:
        return False
    for pattern in patterns or ():
        want = str(pattern or '').strip('/').split('/')
        if len(want) != len(segs):
            continue
        if all((w == '*' and g != '') or w == g for w, g in zip(want, segs)):
            return True
    return False


def is_purchase_row(row, patterns=None):
    """Whether a decision row proves a completed purchase: a page navigation (nav 1) to a purchase route. The nightly spool sets
    `buy` once and drops the query (mark_purchase); a row that still has its query is matched here. Pure."""
    if 'buy' in row:
        return bool(row.get('buy'))
    try:
        nav = int(row.get('nav') or 0)
    except (TypeError, ValueError):
        nav = 0
    if nav != 1:
        return False
    return route_matches(query_route(row.get('q')), DEFAULT_PURCHASE_ROUTES if patterns is None else patterns)


def mark_purchase(row, patterns=None):
    """Replace the row's query by the one-byte `buy` flag (set only when the row is a purchase proof), in place: the nightly job
    keeps a week of rows in memory and needs no other part of the query. Returns the row."""
    if is_purchase_row(row, patterns):
        row['buy'] = 1
    row.pop('q', None)
    return row


def _is_staff(row):
    rs = row.get('rs')
    return isinstance(rs, (list, tuple)) and 'STAFF' in rs


def purchased(session, rows, patterns=None):
    """Whether this identity completed a purchase in the window, for the human label source 'purchased'.

    A device: one of its rows is a purchase proof. An address (no device id): the same, AND it has at least one row that is not
    exempt, i.e. it browsed the shop itself; a gateway that calls the callback from its own servers never does. Never an identity
    with any STAFF row (a shop operator placing an order). Pure."""
    rows = rows or []
    if any(_is_staff(r) for r in rows):
        return False
    if not any(is_purchase_row(r, patterns) for r in rows):
        return False
    if (session or {}).get('dev'):
        return True
    return any(str(r.get('act') or '') != 'exempt' for r in rows)


def bot_label_source(session, labels, rows, ground_truth=None, session_count=1,
                     median_dwell=None, purchase_routes=None):
    """(label, source): label is 1 (bot), 0 (human) or None (excluded from training); source says which rule decided it:
    'ground_truth' (the operator), 'honeypot', 'refuted_claim' (reverse DNS refuted a known-bot claim), 'human', 'purchased'
    (completed a purchase, 2026.12.09), or None.

    session: a session dict from logs.sessionize
    labels:  the outcome labels from features.session_labels
    rows:    the rows to inspect for independent evidence
    ground_truth: optional {identity: 0|1} from the operator
    session_count: how many sessions this identity has in the window
    median_dwell: median dur_s across the identity's sessions
    purchase_routes: the purchase routes for rows that still carry their query (default DEFAULT_PURCHASE_ROUTES)
    """
    session = session or {}
    labels = labels or {}
    rows = rows or []
    ground_truth = ground_truth or {}

    # Operator ground truth wins over everything inferred.
    for identity in (session.get('dev') or '', session.get('key') or '',
                     session.get('ip') or ''):
        if identity and identity in ground_truth:
            return int(ground_truth[identity]), SOURCE_GROUND_TRUTH

    # Positive: a link no human can see.
    if int(labels.get('hp_any') or 0) == 1:
        return 1, SOURCE_HONEYPOT

    # Positive: reverse DNS refuted a known-bot claim. The guard never does
    # this lookup in band, so the label owes nothing to its decisions.
    for row in rows:
        if str(row.get('botv') or '') == 'bad':
            return 1, SOURCE_REFUTED

    # Negative: evidence of a person. Solved the handshake, browsed for a
    # while, came back more than once, and never announced itself as a client
    # library. challenge_unsolved is deliberately absent from this test.
    script_ratio = 0.0
    try:
        script_ratio = float((session.get('features') or {}).get('script_ratio', 0.0))
    except (TypeError, ValueError):
        script_ratio = 0.0
    if median_dwell is None:
        median_dwell = 0.0

    if (int(labels.get('solved_challenge') or 0) == 1
            and float(median_dwell) >= MIN_HUMAN_DWELL_S
            and int(session_count) >= MIN_HUMAN_SESSIONS
            and script_ratio == 0.0):
        return 0, SOURCE_HUMAN

    # Negative: a completed purchase. The customer's browser went through checkout and a payment gateway and came back: one visit
    # is enough, so the session-count and dwell rules do not apply. The bot sources above come first, so a device with a honeypot
    # hit or a refuted crawler claim stays a bot whatever it bought; STAFF rows (an operator's order) never count.
    if script_ratio == 0.0 and purchased(session, rows, purchase_routes):
        return 0, SOURCE_PURCHASED

    # Everything else, including challenge_unsolved on its own.
    return None, None


def median(values):
    """The median of a list of numbers (the mean of the two middle values for an even count); 0.0 for none. Shared by the nightly
    job, the replay and the reputation formula so they cannot drift."""
    if not values:
        return 0.0
    ordered = sorted(values)
    middle = len(ordered) // 2
    if len(ordered) % 2 == 1:
        return float(ordered[middle])
    return (float(ordered[middle - 1]) + float(ordered[middle])) / 2.0


def identity_features(session_features_list):
    """The features bot_label_source reads for a whole identity: the first session's, with script_ratio the HIGHEST over all of
    its sessions. Every other gate (solved, dwell, session count) is identity-wide and the label is given to every session of the
    identity, so one scripted session among several browsing ones must keep it from being labelled human."""
    feats = list(session_features_list or [])
    if not feats:
        return {}
    merged = dict(feats[0])
    ratios = []
    for f in feats:
        try:
            ratios.append(float((f or {}).get('script_ratio', 0.0)))
        except (TypeError, ValueError):
            ratios.append(0.0)
    merged['script_ratio'] = max(ratios)
    return merged


def bot_labels(session, labels, rows, ground_truth=None, session_count=1,
               median_dwell=None):
    """Return 1 (bot), 0 (human) or None (excluded from training). See bot_label_source for the arguments."""
    return bot_label_source(session, labels, rows, ground_truth, session_count, median_dwell)[0]


def holdout_outcomes(sessions):
    """Aggregate counts over holdout sessions only, for the false-negative
    estimate in the report.

    The holdout is the one slice this system has not already shaped with its
    own enforcement, so it is the only place where "how much did we miss?" has
    an answer. Counts are aggregate on purpose: a holdout identity is never
    challenged, so it never gets a token and has no stable device id.
    """
    out = {
        'sessions': 0,
        'requests': 0,
        'honeypot_sessions': 0,
        'would_challenge': 0,
        'would_403': 0,
        'identities': 0,
    }
    seen = set()
    for session in sessions or []:
        rows = [r for r in (session.get('rows') or []) if int(r.get('hold') or 0) == 1]
        if not rows:
            continue
        out['sessions'] += 1
        out['requests'] += len(rows)
        key = session.get('key') or ''
        if key and key not in seen:
            seen.add(key)
        if any(int(r.get('hp') or 0) == 1 for r in rows):
            out['honeypot_sessions'] += 1
        for row in rows:
            act = str(row.get('act') or '')
            if act == 'challenge':
                out['would_challenge'] += 1
            elif act == '403':
                out['would_403'] += 1
    out['identities'] = len(seen)
    return out
