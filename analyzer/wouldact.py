"""What "would act if enforced" means, in one place.

The guard logs one row per request. A row with sh = 1 is a SHADOW row: the decision was computed and not served. Before this module the
dashboard counted every shadow row whose action was a block, a rate limit or a challenge. On an install in monitor mode that is almost
every request, because of the built-in challenge: `gv_decide` intends a challenge for every gated request WITHOUT a valid token, and in
monitor mode nobody is ever served the check page, so nobody ever gets a token, so every request has none (and 0 rules, a score of 0).
That number measured "requests without a token", not "requests something would have acted on".

A request WOULD ACT when one of these is true (each is something the operator can switch on):
  * a monitored IP block list matched it (SH_IPL_BLOCK:<id>): an enforced block list answers 403 before anything else;
  * a monitored access rule matched it (SH_RULE:<id>) and the rule's action would have applied to it: block always; challenge when the
    request carried no valid token; captcha unless it carried a CAPTCHA-level token; log never (a log-only rule acts on nothing);
  * the rate limit was over and not enforced (act 429, shadow), or a proof-of-work / nonce / mint rejection that monitor mode let through;
  * the score reached hard_block_score and the block was not enforced (act 403, shadow), unless the holdout suppressed it (hold = 1: the
    holdout is never enforced against, so it would not act even with every switch on);
  * the score reached captcha.score in log mode (SH_CAPT_SCORE, 2026.12.11, whatever act and sh say), again unless hold = 1.
The built-in "no token yet" challenge (act challenge, shadow, nothing else on the row) is NOT counted as would-act, and neither is the same
challenge outside the challenge share (SH_CANARY alone, 2026.12.01; with SH_CAPT_ESC it counts). It is counted
separately (`no_token`): it is what the first request of every visitor looks like, once per visitor in real enforcement.

A rule id that is not in rules.json (deleted since) does not act. The rule actions come from guard/rules.json (or GV_RULES); a closed
day's hourly summary keeps the actions that were in force when it was written.
"""

import json
import os

from analyzer import decision

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

SERVED_ACTS = ('403', '429', 'challenge')
REJECT_ACTS = {'nonce_bad': '403', 'nonce_replay': '403', 'pow_bad': '403', 'mint_limited': '429'}

# Set by configure(); None = not configured (rule rows are then not counted: nothing is known about their action).
_ACTS = None
# The CAPTCHA types in use (set_types, from scripts/config-dump.php); None = not known. A rule that names another one asks for the default.
_TYPES = None
CAPTCHA_CODES = {'classic': 'c', 'shapes': 's', 'text': 't', 'arcaptcha': 'a', 'turnstile': 'u', 'recaptcha': 'g'}   # guard/captypes.php gv_ct_codes
_CACHE = {'path': None, 'stamp': None, 'acts': None}


def rules_path():
    env = os.environ.get('GV_RULES')
    return env if env else os.path.join(REPO_ROOT, 'guard', 'rules.json')


def set_types(types):
    global _TYPES
    _TYPES = set(str(t) for t in types)


def rule_action_word(rule):
    """The action of a rule. A CAPTCHA rule that names a type in use (2026.12.39) is 'captcha:<type>', with ':<captcha_else>' when that
    is not 'puzzle'; the same words as panel/monitor.php gp_rule_action_word()."""
    kind = rule.get('captcha_type')
    if rule['action'] != 'captcha' or not kind or kind not in CAPTCHA_CODES or (_TYPES is not None and kind not in _TYPES):
        return rule['action']
    return 'captcha:' + kind + (':' + rule['captcha_else'] if rule.get('captcha_else') in ('shapes', 'text', 'later') else '')


def load_rule_actions(path=None):
    """{rule id: action} from rules.json, {} when the file is missing or unreadable. Never raises."""
    path = path or rules_path()
    try:
        st = os.stat(path)
    except OSError:
        return {}
    stamp = (st.st_mtime, st.st_size, None if _TYPES is None else tuple(sorted(_TYPES)))
    if _CACHE['path'] == path and _CACHE['stamp'] == stamp:
        return _CACHE['acts']
    acts = {}
    try:
        with open(path, 'rb') as handle:
            data = json.loads(handle.read().decode('utf-8', 'replace'))
        for rule in (data.get('rules') or []) if isinstance(data, dict) else []:
            if isinstance(rule, dict) and isinstance(rule.get('id'), str) and isinstance(rule.get('action'), str):
                acts[rule['id']] = rule_action_word(rule)
    except (OSError, ValueError):
        acts = {}
    _CACHE.update(path=path, stamp=stamp, acts=acts)
    return acts


_UA_CACHE = {'path': None, 'stamp': None, 'tokens': None}


def load_rule_ua_tokens(path=None):
    """{rule id: [User-Agent values]} of the rules whose User-Agent condition is an include of plain text (contains / exact / prefix), from
    rules.json; {} when the file is missing or unreadable. The dashboard names a bot family after the rule value its User-Agent matched.
    Never raises."""
    path = path or rules_path()
    try:
        st = os.stat(path)
    except OSError:
        return {}
    stamp = (st.st_mtime, st.st_size)
    if _UA_CACHE['path'] == path and _UA_CACHE['stamp'] == stamp:
        return _UA_CACHE['tokens']
    out = {}
    try:
        with open(path, 'rb') as handle:
            data = json.loads(handle.read().decode('utf-8', 'replace'))
        for rule in (data.get('rules') or []) if isinstance(data, dict) else []:
            if not isinstance(rule, dict) or not isinstance(rule.get('id'), str):
                continue
            ua = rule.get('ua')
            if not isinstance(ua, dict) or ua.get('op') != 'include' or ua.get('type') not in ('contains', 'exact', 'prefix'):
                continue
            vals = [v for v in (ua.get('values') or []) if isinstance(v, str) and 2 < len(v.strip()) <= 80]
            if vals:
                out[rule['id']] = [v.strip() for v in vals]
    except (OSError, ValueError):
        out = {}
    _UA_CACHE.update(path=path, stamp=stamp, tokens=out)
    return out


def typed_client_rules(path=None):
    """{rule id: code} of the enforced CAPTCHA rules that name a type in use and are about a client (a User-Agent, network or country
    condition), not about a page. Never raises."""
    try:
        with open(path or rules_path(), 'rb') as handle:
            data = json.loads(handle.read().decode('utf-8', 'replace'))
    except (OSError, ValueError):
        return {}
    out = {}
    for rule in (data.get('rules') or []) if isinstance(data, dict) else []:
        if not isinstance(rule, dict) or not isinstance(rule.get('action'), str) or rule.get('mode') != 'enforce' or not rule.get('enabled', True):
            continue
        word = rule_action_word(rule)
        if word.startswith('captcha:') and (rule.get('ua') or rule.get('asn') or rule.get('country')):
            out[str(rule.get('id'))] = CAPTCHA_CODES[word.split(':')[1]]
    return out


def one_ua_rules(path=None):
    """The ids of the access rules that name one exact User-Agent: what they match is one campaign (classifier.identity_links).
    Never raises."""
    try:
        with open(path or rules_path(), 'rb') as handle:
            data = json.loads(handle.read().decode('utf-8', 'replace'))
    except (OSError, ValueError):
        return set()
    out = set()
    for rule in (data.get('rules') or []) if isinstance(data, dict) else []:
        ua = rule.get('ua') if isinstance(rule, dict) else None
        if isinstance(ua, dict) and ua.get('op') == 'include' and ua.get('type') == 'exact' and len(ua.get('values') or []) == 1:
            out.add(str(rule.get('id')))
    return out


def configure(acts=None):
    """Use these rule actions from now on (None: read rules.json). Returns them."""
    global _ACTS
    _ACTS = load_rule_actions() if acts is None else dict(acts)
    return _ACTS


def current():
    return _ACTS if _ACTS is not None else {}


def _reasons(row):
    rs = row.get('rs')
    return [r for r in rs if isinstance(r, str)] if isinstance(rs, list) else []


def would_act(row, acts=None):
    """True when something that is switched off would have blocked, rate-limited or challenged this request. Pure given `acts`."""
    acts = current() if acts is None else acts
    sh = int(row.get('sh') or 0) == 1
    act = str(row.get('act') or '')
    for reason in _reasons(row):
        if reason.startswith('SH_IPL_BLOCK:'):
            return True
        # Outside the challenge share (challenge.pct) the guard's own challenge is enforced, only not for this visitor. On its own that is the
        # built-in "no token yet" check page, which is not counted (2026.12.01: it made every token-less visitor outside the share a "would be
        # stopped" bot). It counts with the headless escalation (SH_CAPT_ESC on the same row): that visitor would have been sent to a CAPTCHA.
        if reason == 'SH_CANARY' and 'SH_CAPT_ESC' in _reasons(row):
            return True
        # The score CAPTCHA in log mode (SH_CAPT_SCORE, captcha.score): would have been sent to a CAPTCHA, whatever the row's act and sh.
        # Not for the control group (hold 1), which is never enforced against.
        if reason == 'SH_CAPT_SCORE' and int(row.get('hold') or 0) != 1:
            return True
        if reason.startswith('SH_RULE:'):
            if rule_applies(acts.get(reason[len('SH_RULE:'):]), row):
                return True
    if not sh:
        return False
    if act == '429' or REJECT_ACTS.get(act) is not None:
        return True
    if act == '403':
        return int(row.get('hold') or 0) != 1
    return False


# ---------------------------------------------------------------------------------------------------------------- bot or not
# What the dashboard calls a bot (2026.12.01), in one place; panel/monitor.php gp_bot_signal() is the same, both tested on the same rows.
# A request is a BOT when it carries a signal: an access rule (active or test mode) whose action applies to it, an IP block list (active or
# test mode), a 403 (the score block, a block rule or list, an operator deny), the rate limit, a failed check (proof of work, nonce, CAPTCHA
# answer, a refuted crawler claim), the headless escalation to a CAPTCHA, an ignored check (CHAL_IGNORED), the score CAPTCHA (CAPT_SCORE, SH_CAPT_SCORE), a CAPTCHA served
# for any of these, the honeypot, a crawler that was verified as one, or a link-preview pass (allow_preview, 2026.12.15: an automated fetch
# that the guard let through for its preview_bots name, counted under that name in the bot families). A missing token is NOT a signal: a
# request whose only "reason" is the guard's own browser check (served, in test mode, or outside the browser-check share) is UNVERIFIED, a
# separate and neutral number. Everything else is a person.

BOT_ACTS = ('403', '404_hp', '429', 'mint_limited', 'nonce_bad', 'nonce_replay', 'pow_bad', 'allow_bot', 'allow_preview')
BOT_CAPS = ('show', 'esc', 'wrong', 'fail', 'inv', 'auto', 'exp', 'fb', 'later')
# CHAL_IGNORED / SH_CHAL_IGNORED (2026.12.04): more than challenge.ignored_max check pages served to one address + User-Agent, none solved.
# CAPT_SCORE / SH_CAPT_SCORE (2026.12.11): the effective score reached captcha.score (served, or only logged in log mode / the holdout).
BOT_REASONS = ('CAPT_ESC', 'SH_CAPT_ESC', 'BOT_FAKE', 'CHAL_IGNORED', 'SH_CHAL_IGNORED', 'CAPT_SCORE', 'SH_CAPT_SCORE')


def rule_applies(action, row):
    """Whether a rule with this action applies to the request (the token it came with decides a browser check or a CAPTCHA). Pure."""
    tok = str(row.get('tok') or '')
    if action == 'block':
        return True
    if action == 'challenge':
        return tok != 'v'
    if action == 'captcha':
        return not (tok == 'v' and str(row.get('tl') or '') == 'c')
    if str(action or '').startswith('captcha:'):
        # Of one type (2026.12.39): only that type counts. tt is not logged while one type is in use.
        if tok != 'v' or str(row.get('tl') or '') != 'c':
            return True
        part = action.split(':')
        return bool(row.get('tt')) and not decision.captcha_type_ok(str(row['tt']), CAPTCHA_CODES.get(part[1], '?'), part[2] if len(part) > 2 else 'puzzle')
    return False


def bot_signal(row, acts=None):
    """True when this request carries a bot signal (see above); a missing token alone never is one. Pure given `acts`."""
    acts = current() if acts is None else acts
    if would_act(row, acts):
        return True
    # The reading allowance (2026.12.42): a client that was asked or stopped for how much it read is no bot for that alone; a price watcher is.
    read = ((str(row.get('act') or '') == '429' and ('READ_STOP' in _reasons(row) or {'READ_ASK', 'CAPT_BUDGET'} <= set(_reasons(row))))
            or (str(row.get('cap') or '') in ('show', 'later') and 'READ_ASK' in _reasons(row)))
    if not read and str(row.get('act') or '') in BOT_ACTS:
        return True
    if not read and str(row.get('cap') or '') in BOT_CAPS:
        return True
    if int(row.get('hp') or 0) == 1 or str(row.get('botv') or '') in ('ok', 'bad'):
        return True
    for reason in _reasons(row):
        if reason in BOT_REASONS or reason.startswith('IPL_BLOCK:'):
            return True
        if reason.startswith('RULE:') and rule_applies(acts.get(reason[len('RULE:'):]), row):
            return True
    return False


def traffic_kind(row, acts=None):
    """'bot', 'unverified' (no signal, only the guard's own browser check: it holds no valid token) or 'person'. Pure given `acts`."""
    if bot_signal(row, acts):
        return 'bot'
    # Asked by the reading allowance (2026.12.42) with a valid token: a person as before.
    if str(row.get('tok') or '') == 'v' and 'READ_ASK' in _reasons(row):
        return 'person'
    if str(row.get('act') or '') == 'challenge':
        return 'unverified'
    return 'person'


def no_token(row):
    """The built-in challenge in monitor mode: a shadow challenge with no rule or list behind it. Pure."""
    return (int(row.get('sh') or 0) == 1 and str(row.get('act') or '') == 'challenge' and not would_act(row))
