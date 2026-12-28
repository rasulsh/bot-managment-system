"""Pure Python mirror of the guard's scoring fold and decision.

This module mirrors the guard's decision functions and nothing else:
gv_effective_score, gv_decide, gv_served, the score CAPTCHA (gv_score_captcha)
and the challenge share (gv_share_ident, gv_share_bucket, gv_share_in). Keeping decision logic in two languages is a
maintenance hazard; scripts/decision-parity.php plus the parity assertions in
selftest.py are what make it acceptable. If you change either function here or
there, the parity test fails until both match again. Do not add behaviour to
this module that the guard does not have.
"""

import hashlib
import hmac
import math


def php_round(value):
    """Round half away from zero, the way PHP's round() does.

    Python's built-in round() is banker's rounding: round(0.5) is 0 and
    round(1.5) is 2. PHP returns 1 and 2. An ml level of 5 at weight 0.1 is
    exactly 0.5, so this is not a theoretical difference - it is the first
    case that breaks a naive port, and the parity matrix tests it directly.
    """
    # PHP pre-rounds to the precision a double can hold before it rounds, so
    # 0.7 * 85 (59.49999999999999 in binary) is 60 there. Without the same step
    # this port said 59, one short of a hard_block_score of 60.
    value = round(float(value), 12)
    if value >= 0:
        return int(math.floor(value + 0.5))
    return int(math.ceil(value - 0.5))


def effective_score(sc, rep, ml, clf, cfg):
    """Mirror of gv_effective_score.

    Shadow-first: each signal contributes only when its toggle is on. rep == 0,
    ml == -1 and clf == -1 are the absent-verdict sentinels and never
    contribute; a level of 0 is a real verdict that happens to be worth zero.
    """
    signals = (cfg or {}).get('signals') or {}
    esc = int(sc)
    if signals.get('reputation') and int(rep) != 0:
        esc += int(rep)
    if signals.get('ml') and int(ml) >= 0:
        esc += php_round(int(ml) * float(cfg.get('ml_weight', 0.4)))
    if signals.get('clf') and int(clf) >= 0:
        esc += php_round(int(clf) * float(cfg.get('clf_weight', 0.5)))
    return esc


def decide(esc, over, nav, tok, hard_block_score, ovr):
    """Mirror of gv_decide. First match wins.

    nav is "this request is subject to the page rules": the guard passes its
    gate (every GET), and replay passes the logged gate.
    """
    if ovr == 'deny':
        return '403'
    if int(esc) >= int(hard_block_score) and nav:
        return '403'
    if over:
        return '429'
    # Only gated requests reach this rule, so a POST is never challenged.
    if nav and tok != 'v':
        return 'challenge'
    return 'allow'


def served(esc, over, gate, tok, hard_block_score, ovr, enforce, hold, page, share_in=True):
    """Mirror of gv_served: the action actually served once switched-off rules are masked.

    share_in is False for a visitor outside the challenge share (challenge.pct): the guard's own
    challenge is then masked exactly like a switched-off one.
    """
    enforce = enforce or {}
    block = bool(enforce.get('block'))
    a = decide(esc if (block and page and int(hold) != 1) else -1,
               bool(over) and bool(enforce.get('ratelimit')),
               bool(gate) and bool(page),
               tok, max(0, int(hard_block_score)), ovr)
    if a == 'challenge' and (not enforce.get('challenge') or int(hold) == 1 or not share_in):
        return 'allow'
    return a


def score_captcha(esc, served_act, nav, tl, cap_ok, hold, crawler, threshold, mode):
    """Mirror of gv_score_captcha (captcha.score, 2026.12.11): 'CAPT_SCORE', 'SH_CAPT_SCORE' or ''.

    served_act is what the guard is about to serve ('allow', 'challenge', '403', '429', 'captcha'); only an allow or a browser
    check can become the CAPTCHA. nav is a gated page navigation, tl the token level ('c' = a CAPTCHA-level token), cap_ok whether
    the image can be drawn, crawler a known crawler still holding its pass. The holdout (hold == 1) and mode 'log' only log.
    """
    if int(threshold) <= 0 or not nav or tl == 'c' or not cap_ok or crawler:
        return ''
    if served_act not in ('allow', 'challenge'):
        return ''
    if int(esc) < int(threshold):
        return ''
    return 'CAPT_SCORE' if (mode == 'enforce' and int(hold) != 1) else 'SH_CAPT_SCORE'


def captcha_needed(strong, gate, method, nav, tl, why, cap_ok):
    """Mirror of gv_captcha_needed (2026.12.29): whether a request that cannot be shown a CAPTCHA page (not an HTML navigation) is
    refused for one that applies to it (why: an enforced captcha rule, a CAPTCHA override, an escalation or ignored checks).
    strong: the refusal applies to this request: captcha.mode = strong, a type that is named, or in classic mode (2026.12.43) the
    full address of a product or listing page. nav is the guard's gv_is_nav, read from the log and never worked out again here.
    tl 'c' = a valid CAPTCHA pass."""
    return bool(strong and gate and tl != 'c' and method in ('GET', 'HEAD') and not nav and why and cap_ok)


def captcha_needed_served(served_act, needed):
    """Mirror of gv_captcha_needed_served: the refusal (reason CAPT_NEEDED, logged as a challenge) takes the place of an allow or
    a browser check; a 403 or a 429 stays what it is."""
    return 'challenge' if needed and served_act in ('allow', 'challenge') else served_act


def captcha_type_ok(codes, code, other='puzzle'):
    """Mirror of gv_ct_satisfied (several CAPTCHA types, 2026.12.39) on the logged codes (tt, 's,ufs'): whether the solved types satisfy a
    request for one (code '' = any). ufs / ubt = a built-in puzzle (s, t) in place of u; other: the puzzle that counts for it (the rule's
    captcha_else): puzzle (either), shapes, text or later (none)."""
    have = [c for c in str(codes or '').split(',') if c]
    if code == '':
        return bool(have)
    takes = {'later': '', 'shapes': 's', 'text': 't'}.get(other, 'st')
    return any(c == code or (len(c) == 3 and c[0] == code and c[2] in takes) for c in have)


def share_ident(dev, ip, uah):
    """Mirror of gv_share_ident: the device id when there is one, else address + User-Agent hash (the log's uah)."""
    return ('d:' + str(dev)) if dev else ('i:' + str(ip or '') + '|' + str(uah or ''))


def share_bucket(key, ident):
    """Mirror of gv_share_bucket: 0..9999 from 28 bits of HMAC-SHA256(key, ident)."""
    digest = hmac.new(str(key).encode('utf-8'), str(ident).encode('utf-8'), hashlib.sha256).hexdigest()
    return int(digest[:7], 16) % 10000


def share_in(key, ident, pct):
    """Mirror of gv_share_in: is this identity inside a challenge share of pct percent?"""
    pct = int(pct)
    if pct >= 100:
        return True
    if pct <= 0:
        return False
    return share_bucket(key, ident) < pct * 100
