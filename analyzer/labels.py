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
reverse DNS the guard never consults in band (or from the crawler's own network,
bot_asns / bot_ranges; never counted for a link-preview name, 2026.12.15), and ground truth comes from the
operator. The negatives require evidence of a person, not merely the absence of
evidence of a bot.
"""

from __future__ import print_function

import json
import os
import sys
import unicodedata

try:
    from urllib.parse import unquote, unquote_plus
except ImportError:            # Python 2
    from urllib import unquote, unquote_plus

# A negative needs all of these. Deliberately strict: a wrong negative teaches
# the model that a scraper is a customer, which is the expensive direction.
MIN_HUMAN_DWELL_S = 20.0    # median session dwell that reads as a real visit
MIN_HUMAN_SESSIONS = 2      # one session is not a browsing history

# A placed order. SINCE 2026.12.33, WHILE THE SHOP SENDS MARKS OF VERIFIED PAYMENTS (gv_confirm_customer(), analyzer/confirm.py), the
# label comes only from those marks and nothing below is used: a page request can be faked, the shop's own PHP cannot. Without marks:
#
# (2026.12.09; the success pages since 2026.12.12). The routes whose page the customer's OWN browser reaches once the
# order is placed: the order success page, which every order reaches whatever it was paid with (OpenCart 2.0.3.1 sends every built-in
# payment method there: bank transfer, cheque, cash on delivery and free checkout through their confirm step, the gateways through
# their return URL; newcheckout/success is the same page of the one-page checkout module), and the page a payment gateway returns the
# customer to (payment/*/callback). '*' is exactly one route segment. OpenCart 2.0.3.1 has three other */success pages and none is an
# order: account/success (an account was created), affiliate/success (an affiliate account was created) and account/voucher/success (a
# gift certificate was put in the cart). Cart and checkout-form routes never count: bots reach them. The row must be a page navigation
# (nav 1): the token cookie is SameSite=Lax, so it rides on a top-level GET and never on a gateway's server-to-server call. Set in the
# panel, Settings -> Analyzer (analyzer.purchase_routes); this default mirrors analyzer/config.py and panel gp_analyzer_defaults().
#
# The success page proves nothing by itself: OpenCart renders checkout/success without an order, so a client can open it directly. A
# success route therefore counts only when the same identity reached a checkout step EARLIER in the label window (CHECKOUT_STEP_PREFIXES:
# any checkout/..., newcheckout/... or payment/... request, page view or XHR, exempt rows included now that they carry dev, but never a
# success route itself and, since 2026.12.32, never the basket: checkout/cart and checkout/cart/add are requests any bot sends).
# Since 2026.12.32 both count only when the request was SERVED (row_served): a challenged or blocked request shows no page. This is
# still not proof of an order, because a client the shop serves can request the two pages in that order: the log cannot tell, so the
# identities that other evidence speaks against are not labelled (ownerlabels.Facts.about). A gateway return (a pattern under payment/, like payment/*/callback) is itself a payment step and counts on its
# own, as in 2026.12.09.
DEFAULT_PURCHASE_ROUTES = ('checkout/success', 'newcheckout/success', 'payment/*/callback')
CHECKOUT_STEP_PREFIXES = ('checkout', 'newcheckout', 'payment')
GATEWAY_PREFIX = 'payment'
MAX_PURCHASE_ROUTES = 20          # the panel's limit (gv_overlay_validate, type routes)
MAX_PURCHASE_ROUTE_LEN = 200
SERVED_ACTS = ('allow', 'allow_preview', 'allow_override', 'exempt')       # panel/insights.php gp_served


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


AUTOPILOT_FILE = '.autopilot-labels.json'


class Truth(dict):
    """The operator's labels ({identity: 0|1}), and in `autopilot` what Autopilot's results say, in the same form."""
    autopilot = {}


def load_autopilot(path):
    """{identity: 0|1} from the file panel/autopilot.php writes: 1 = met an action that held for a day without a sign of a person,
    0 = met one that was undone. {} when missing or unreadable. Never raises."""
    out = {}
    try:
        with open(path, 'r') as handle:
            data = json.load(handle).get('labels')
        for key, item in data.items():
            if key and isinstance(item, list) and item and item[0] in (0, 1):
                out[str(key)] = int(item[0])
    except (OSError, ValueError, AttributeError):
        return {}
    return out


def load_truth(path):
    """The operator's label file and, from the same directory, Autopilot's results."""
    truth = Truth(load_ground_truth(path))
    if path:
        truth.autopilot = load_autopilot(os.path.join(os.path.dirname(os.path.abspath(path)), AUTOPILOT_FILE))
    return truth


SOURCE_GROUND_TRUTH = 'ground_truth'
SOURCE_AUTOPILOT = 'autopilot'        # what Autopilot did and how it ended (load_autopilot, 2026.12.36)
SOURCE_HONEYPOT = 'honeypot'
SOURCE_OWNER = 'owner_rule'           # matched the owner's enforced block, manual block list or unsolved CAPTCHA rule (ownerlabels.py)
SOURCE_REFUTED = 'refuted_claim'

# Link-preview fetchers (the guard's preview_bots, 2026.12.15). A refuted claim (botv bad, BOT_FAKE) of a name that is ALSO one of these
# is never a bot label. Versions 2026.12.07 to 2026.12.14 of the guard refuted facebookexternalhit from any network outside AS32934, and
# most of those requests are the Instagram and Facebook apps prefetching a shared link on a real visitor's phone: on production the
# refuted_claim source jumped from 78 to 665 identities in one day. Since 2026.12.15 the guard handles such a request as a link preview
# (allow_preview), so only the rows logged before carry the verdict; this keeps them out of the labels. config.load() sets the names
# from the guard's effective configuration (bridge.preview_bots); this default, the list guard/config.php ships, applies when the
# config dump is unavailable.
DEFAULT_PREVIEW_BOTS = ('telegrambot', 'whatsapp', 'facebookexternalhit', 'twitterbot', 'linkedinbot')


def clean_preview_bots(names):
    """The preview_bots names as a frozenset of lowercase strings; None means DEFAULT_PREVIEW_BOTS, an empty list means none. Pure."""
    if names is None:
        names = DEFAULT_PREVIEW_BOTS
    if isinstance(names, str) or not isinstance(names, (list, tuple, set, frozenset)):
        return frozenset()
    return frozenset(str(n).strip().lower() for n in names if isinstance(n, str) and str(n).strip())


_preview_bots = clean_preview_bots(None)


def configure_preview_bots(names):
    """Set the preview_bots names bot_label_source uses when it is given none (config.load() calls this with the guard's list)."""
    global _preview_bots
    _preview_bots = clean_preview_bots(names)
    return _preview_bots


def configured_preview_bots():
    return _preview_bots


def is_refuted_claim(row, preview_bots=None):
    """Whether this decision row is independent evidence of a bot: a known-bot claim the guard refuted (botv bad, BOT_FAKE) for a name
    that is not a link-preview fetcher (`bot`, the known_bots name the guard matched, is not in preview_bots). preview_bots None = the
    configured names (configure_preview_bots). A row without its bot field (logged before 2026.12.02) counts as before. Pure given the
    names."""
    if str(row.get('botv') or '') != 'bad':
        return False
    names = _preview_bots if preview_bots is None else clean_preview_bots(preview_bots)
    return str(row.get('bot') or '').strip().lower() not in names
def is_verified_crawler(row):
    """A search engine or another crawler the guard verified: neither a scraper nor a person, so it is left out of training, the
    trial run and every simulation (2026.12.36)."""
    return str(row.get('botv') or '') == 'ok' or str(row.get('act') or '') == 'allow_bot'


SOURCE_HUMAN = 'human'
SOURCE_PURCHASED = 'purchased'


def query_param(query, wanted):
    """The decoded value of the first `wanted` parameter of a logged query string ('' for none). Pure."""
    for part in str(query or '').split('&'):
        name, eq, value = part.partition('=')
        if eq and name == wanted:
            try:
                return unquote_plus(value)
            except Exception:
                return value
    return ''


def query_route(query):
    """The value of the first `route` parameter of a logged query string ('' for none). Pure."""
    return query_param(query, 'route')


def row_routes(row):
    """The routes a decision row names, in this order: the `route` parameter of its logged query (index.php?route=checkout/success),
    its `_route_` parameter and its path, the friendly URL of a shop with SEO URLs (OpenCart rewrites /<path> to
    index.php?_route_=<path>, so both name the same page). Each is decoded and loses its outer slashes; the bare front controller
    (/ and /index.php) is not a route. Pure."""
    out = []
    q = row.get('q')
    for name in ('route', '_route_'):
        value = query_param(q, name).strip('/')
        if value and value not in out:
            out.append(value)
    path = str(row.get('p') or '')
    try:
        path = unquote(path)
    except Exception:
        pass
    path = path.strip('/')
    if path and path != 'index.php' and path not in out:
        out.append(path)
    return out


def route_index(route, patterns):
    """The index of the first pattern a route matches, or -1: segment by segment, '*' is any one non-empty segment, the segment
    count must be the same (payment/*/callback matches payment/snapp_financing/callback, not payment/x/callback/y or
    newcheckout/payment). Pure."""
    segs = str(route or '').strip('/').split('/')
    if segs == ['']:
        return -1
    for i, pattern in enumerate(patterns or ()):
        want = str(pattern or '').strip('/').split('/')
        if len(want) != len(segs):
            continue
        if all((w == '*' and g != '') or w == g for w, g in zip(want, segs)):
            return i
    return -1


def route_matches(route, patterns):
    """Whether a route matches one of the patterns (see route_index). Pure."""
    return route_index(route, patterns) >= 0


def purchase_route_index(row, patterns=None):
    """The index of the purchase route a decision row proves, or -1: a page navigation (nav 1) whose route (row_routes: the query's
    route, its _route_ or the path) matches a pattern. Pure."""
    try:
        nav = int(row.get('nav') or 0)
    except (TypeError, ValueError):
        nav = 0
    if nav != 1:
        return -1
    patterns = DEFAULT_PURCHASE_ROUTES if patterns is None else patterns
    for route in row_routes(row):
        i = route_index(route, patterns)
        if i >= 0:
            return i
    return -1


def needs_checkout_step(pattern):
    """Whether a purchase route is a success page, which counts only after a checkout step: every pattern but a gateway return (a
    pattern under payment/, which counts on its own). Pure."""
    return str(pattern or '').strip('/').split('/')[0] != GATEWAY_PREFIX


def is_checkout_step_route(route):
    """Whether a route is a checkout step: under checkout/, newcheckout/ or payment/ (at least one segment after it), but not the
    basket (checkout/cart, checkout/cart/add, checkout/cart.add). Pure."""
    segs = str(route or '').strip('/').split('/')
    if len(segs) < 2 or segs[0] not in CHECKOUT_STEP_PREFIXES or not all(segs[1:]):
        return False
    return segs[1].split('.')[0].split('|')[0].lower() not in ('cart', 'basket')


def row_served(row):
    """Whether the client got the page it asked for: let through, or challenged / stopped in monitor mode only (sh = 1). Pure."""
    act = str(row.get('act') or '')
    try:
        shadow = int(row.get('sh') or 0)
    except (TypeError, ValueError):
        shadow = 0
    return act in SERVED_ACTS or (shadow == 1 and act in ('challenge', '403', '429'))


def row_marks(row, patterns=None):
    """(proof, needs_step, step) for one decision row:
    proof       the index of the purchase route the row proves (a served page navigation to it), or -1;
    needs_step  that route is a success page, so it counts only after an earlier checkout step (needs_checkout_step);
    step        the row is a served checkout step (page view or XHR, exempt or not, under checkout/, newcheckout/ or payment/,
                not the basket), and none of its routes is a success route (a success page, reloaded or fetched as an XHR, is never its own step).
    A row the nightly spool marked carries the marks (mark_purchase: buy = 1 + the index, bst = needs a step, cks = a step) and no
    query; a row without its query and without marks proves nothing and is no step, as in 2026.12.09: its kept path is never matched
    against other patterns than the ones it was marked with (the spool keeps the path, and the replay reads no query). Pure."""
    if 'buy' in row or 'cks' in row or 'bst' in row:
        try:
            proof = int(row.get('buy') or 0) - 1
        except (TypeError, ValueError):
            proof = -1
        return max(proof, -1), proof >= 0 and bool(row.get('bst')), bool(row.get('cks'))
    if 'q' not in row or not row_served(row):
        return -1, False, False
    patterns = DEFAULT_PURCHASE_ROUTES if patterns is None else patterns
    proof = purchase_route_index(row, patterns)
    success = [p for p in patterns if needs_checkout_step(p)]
    routes = row_routes(row)
    step = any(is_checkout_step_route(r) for r in routes) and not any(route_index(r, success) >= 0 for r in routes)
    return proof, proof >= 0 and needs_checkout_step(patterns[proof]), step


def _ts(row):
    try:
        return float(row.get('ts') or 0)
    except (TypeError, ValueError):
        return 0.0


def is_purchase_row(row, patterns=None):
    """Whether a decision row is a page navigation (nav 1) to a purchase route, on its own (a success route still needs an earlier
    checkout step to count: purchase_proofs). The nightly spool marks the row once and drops the query (mark_purchase); a row that
    still has its query is matched here. Pure."""
    return row_marks(row, patterns)[0] >= 0


def mark_purchase(row, patterns=None):
    """Replace the row's query by its small marks, in place: buy = 1 + the index of the purchase route it proves, bst = 1 when that
    route is a success page (needs an earlier checkout step), cks = 1 when the row is a checkout step; each set only when it applies.
    The nightly job keeps a week of rows in memory and needs no other part of the query. Returns the row."""
    if 'buy' not in row and 'cks' not in row and 'bst' not in row:
        proof, needs_step, step = row_marks(row, patterns)
        if proof >= 0:
            row['buy'] = proof + 1
            if needs_step:
                row['bst'] = 1
        if step:
            row['cks'] = 1
    row.pop('q', None)
    return row


def purchase_proofs(rows, patterns=None):
    """The indexes of the purchase routes an identity's rows prove, sorted, each once: a gateway return on its own, a success route
    only when one of the identity's checkout steps is earlier (by ts) than that page view. The Models card counts an identity under
    every route here. Pure."""
    rows = list(rows or ())
    marks = [row_marks(r, patterns) for r in rows]
    steps = [_ts(r) for r, m in zip(rows, marks) if m[2]]
    first_step = min(steps) if steps else None
    hits = set()
    for r, (proof, needs_step, _step) in zip(rows, marks):
        if proof < 0:
            continue
        if needs_step and (first_step is None or not first_step < _ts(r)):
            continue
        hits.add(proof)
    return sorted(hits)



def clean_routes(value):
    """(good, bad): the purchase route patterns of a setting, normalised as the panel stores them (gv_overlay_validate, type routes:
    percent-decoded, without outer slashes, each once), and the entries refused. A pattern is refused when it is not text, is empty,
    too long, is not UTF-8 once decoded, has a control character, white space, a '%' left after decoding or one of ? # & =, an
    empty segment, a '*' that is not a whole segment, or no segment but '*' (it would match every page of that depth). Pure."""
    good, bad = [], []
    if not isinstance(value, (list, tuple)):
        return good, [value]
    for entry in value:
        text = entry
        if not isinstance(text, str):
            bad.append(entry)
            continue
        try:
            try:
                text = unquote(text.strip(), errors='strict')
            except TypeError:           # Python 2: no errors argument
                text = unquote(text.strip())
        except Exception:
            bad.append(entry)
            continue
        text = text.strip('/')
        segs = text.split('/')
        if (not text or len(text.encode('utf-8')) > MAX_PURCHASE_ROUTE_LEN
                or any(unicodedata.category(ch) == 'Cc' or unicodedata.category(ch).startswith('Z') or ch in '%?#&=' for ch in text)
                or any(s == '' or ('*' in s and s != '*') for s in segs) or all(s == '*' for s in segs)):
            bad.append(entry)
            continue
        if text not in good:
            good.append(text)
    if len(good) > MAX_PURCHASE_ROUTES:
        bad.extend(good[MAX_PURCHASE_ROUTES:])
        good = good[:MAX_PURCHASE_ROUTES]
    return good, bad


def _is_staff(row):
    rs = row.get('rs')
    return isinstance(rs, (list, tuple)) and 'STAFF' in rs


def purchased(session, rows, patterns=None):
    """Whether this identity placed an order in the window, for the human label source 'purchased'.

    A device: its rows prove a purchase route (purchase_proofs: a gateway return on its own, a success page only after an earlier
    checkout step). An address (no device id): the same, AND it has at least one row that is neither exempt nor itself a purchase page
    view, i.e. it browsed the shop itself; a gateway that calls the callback from its own servers never does, nor does a client that
    only fetched the success page. Never an identity with any STAFF row (a shop operator placing an order). Pure."""
    rows = rows or []
    if any(_is_staff(r) for r in rows):
        return False
    if not purchase_proofs(rows, patterns):
        return False
    if (session or {}).get('dev'):
        return True
    return any(not is_purchase_row(r, patterns) and str(r.get('act') or '') != 'exempt' and row_served(r) for r in rows)


def bot_label_source(session, labels, rows, ground_truth=None, session_count=1,
                     median_dwell=None, purchase_routes=None, preview_bots=None, owner=None):
    """(label, source): label is 1 (bot), 0 (human) or None (excluded from training); source says which rule decided it:
    'ground_truth' (the operator), 'honeypot', 'refuted_claim' (the guard refuted a known-bot claim: reverse DNS, or the network
    check of bot_asns / bot_ranges; never for a name in preview_bots, 2026.12.15), 'autopilot' (Autopilot's result, load_autopilot), 'owner_rule' (ownerlabels.Facts.about), 'human',
    'purchased' (placed an order,
    2026.12.09), or None.

    session: a session dict from logs.sessionize
    labels:  the outcome labels from features.session_labels
    rows:    the rows to inspect for independent evidence
    ground_truth: optional {identity: 0|1} from the operator
    session_count: how many sessions this identity has in the window
    median_dwell: median dur_s across the identity's sessions
    purchase_routes: the purchase routes for rows that still carry their query (default DEFAULT_PURCHASE_ROUTES; the nightly job
                     marks its rows with the configured ones, mark_purchase)
    preview_bots: the link-preview names whose refuted claims are no label (default: the configured ones, configure_preview_bots)
    owner: ownerlabels.Facts.about() of the identity's rows: {'owner_bot', 'no_human', 'flooder', 'connected', 'confirmed'};
           None = no owner blocks are considered and no order confirmation. While the shop sends marks ('connected',
           analyzer/confirm.py), 'purchased' comes only from them, never from the checkout and success page requests.
    """
    session = session or {}
    labels = labels or {}
    rows = rows or []
    ground_truth = {} if ground_truth is None else ground_truth

    # Operator ground truth wins over everything inferred.
    for identity in (session.get('dev') or '', session.get('key') or '',
                     session.get('ip') or ''):
        if identity and identity in ground_truth:
            return int(ground_truth[identity]), SOURCE_GROUND_TRUTH

    # Positive: a link no human can see.
    if int(labels.get('hp_any') or 0) == 1:
        return 1, SOURCE_HONEYPOT

    # Positive: the guard refuted a known-bot claim (reverse DNS out of band, or the crawler's own network in band). A claim of a
    # link-preview name (preview_bots: facebookexternalhit) is not one (2026.12.15): it is a phone that prefetched a shared link.
    for row in rows:
        if is_refuted_claim(row, preview_bots):
            return 1, SOURCE_REFUTED

    # Either: what Autopilot did about it and how that ended. A confirmed customer is never a bot because of it.
    results = getattr(ground_truth, 'autopilot', None) or {}
    for identity in (session.get('dev') or '', session.get('key') or ''):
        if identity and identity in results and not (results[identity] == 1 and (owner or {}).get('confirmed')):
            return results[identity], SOURCE_AUTOPILOT

    # Positive: the owner's own block (an enforced block rule, a manual block list, a CAPTCHA rule nobody solves) and no sign of
    # a customer. Never a feed or a monitored rule. A placed order from the same identity contradicts the block: the evidence
    # conflicts, so it gets neither label (a basket flood leaves no conflict).
    owner = owner or {}
    connected = bool(owner.get('connected'))
    if owner.get('owner_bot'):
        # A confirmed customer who matches a block is evidence that the block is wrong: never a bot label.
        if owner.get('confirmed'):
            return None, None
        if not connected and not owner.get('flooder') and purchased(session, rows, purchase_routes):
            return None, None
        return 1, SOURCE_OWNER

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
            and script_ratio == 0.0
            and not owner.get('no_human')):      # a solved JS check proves a browser, not a person: not for a blocked or suspicious one
        return 0, SOURCE_HUMAN

    # Negative: a placed order. With order confirmation connected, only the shop's own mark of a verified payment counts. Without it:
    # the customer's browser went through checkout and reached the order success page, or a payment gateway and came back. One visit
    # is enough either way, so the session-count and dwell rules do not apply. The bot sources above come first, so a device with a
    # honeypot hit or a refuted crawler claim stays a bot whatever it bought; STAFF rows (an operator's order) never count.
    if script_ratio == 0.0 and not owner.get('no_human'):
        if connected:
            bought = bool(owner.get('confirmed')) and not any(_is_staff(r) for r in rows)
        else:
            bought = purchased(session, rows, purchase_routes)
        if bought:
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
               median_dwell=None, preview_bots=None):
    """Return 1 (bot), 0 (human) or None (excluded from training). See bot_label_source for the arguments."""
    return bot_label_source(session, labels, rows, ground_truth, session_count, median_dwell, preview_bots=preview_bots)[0]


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
