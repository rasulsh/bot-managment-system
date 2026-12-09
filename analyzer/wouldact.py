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
    holdout is never enforced against, so it would not act even with every switch on).
The built-in "no token yet" challenge (act challenge, shadow, nothing else on the row) is NOT counted as would-act. It is counted
separately (`no_token`): it is what the first request of every visitor looks like, once per visitor in real enforcement.

A rule id that is not in rules.json (deleted since) does not act. The rule actions come from guard/rules.json (or GV_RULES); a closed
day's hourly summary keeps the actions that were in force when it was written.
"""

import json
import os

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

SERVED_ACTS = ('403', '429', 'challenge')
REJECT_ACTS = {'nonce_bad': '403', 'nonce_replay': '403', 'pow_bad': '403', 'mint_limited': '429'}

# Set by configure(); None = not configured (rule rows are then not counted: nothing is known about their action).
_ACTS = None
_CACHE = {'path': None, 'stamp': None, 'acts': None}


def rules_path():
    env = os.environ.get('GV_RULES')
    return env if env else os.path.join(REPO_ROOT, 'guard', 'rules.json')


def load_rule_actions(path=None):
    """{rule id: action} from rules.json, {} when the file is missing or unreadable. Never raises."""
    path = path or rules_path()
    try:
        st = os.stat(path)
    except OSError:
        return {}
    stamp = (st.st_mtime, st.st_size)
    if _CACHE['path'] == path and _CACHE['stamp'] == stamp:
        return _CACHE['acts']
    acts = {}
    try:
        with open(path, 'rb') as handle:
            data = json.loads(handle.read().decode('utf-8', 'replace'))
        for rule in (data.get('rules') or []) if isinstance(data, dict) else []:
            if isinstance(rule, dict) and isinstance(rule.get('id'), str) and isinstance(rule.get('action'), str):
                acts[rule['id']] = rule['action']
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
    tok = str(row.get('tok') or '')
    for reason in _reasons(row):
        if reason.startswith('SH_IPL_BLOCK:'):
            return True
        # Outside the challenge share (challenge.pct): the guard's own challenge is enforced, only not for this visitor.
        if reason == 'SH_CANARY':
            return True
        if reason.startswith('SH_RULE:'):
            action = acts.get(reason[len('SH_RULE:'):])
            if action == 'block':
                return True
            if action == 'challenge' and tok != 'v':
                return True
            if action == 'captcha' and not (tok == 'v' and str(row.get('tl') or '') == 'c'):
                return True
    if not sh:
        return False
    if act == '429' or REJECT_ACTS.get(act) is not None:
        return True
    if act == '403':
        return int(row.get('hold') or 0) != 1
    return False


def no_token(row):
    """The built-in challenge in monitor mode: a shadow challenge with no rule or list behind it. Pure."""
    return (int(row.get('sh') or 0) == 1 and str(row.get('act') or '') == 'challenge' and not would_act(row))
