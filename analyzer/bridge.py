"""Load the guard's effective configuration by shelling out to PHP.

Phase 2 duplicated known_bots and bot_suffixes between the two configs and
documented that they must be kept in sync. Phase 3 stops adding to that list:
thresholds - hard_block_score, the signal toggles, the weights - are read from
the guard itself through scripts/config-dump.php, so replay tunes against what
is actually in force rather than a copy that quietly drifted.

When PHP is missing or the dump fails this warns once and falls back to the
analyzer's own defaults. It never raises: an unavailable bridge must degrade to
"tune against the documented defaults", not take down a nightly job.
"""

from __future__ import print_function

import json
import os
import re
import subprocess
import sys

from analyzer import botverify
from analyzer import jobreport
from analyzer import wouldact

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DUMP_SCRIPT = os.path.join(REPO_ROOT, 'scripts', 'config-dump.php')

# Only the keys the decision mirror actually reads. Anything else in the dump
# is informational; taking a narrow slice keeps the coupling small.
GUARD_KEYS = (
    'hard_block_score',
    'signals',
    'ml_weight',
    'clf_weight',
    'holdout_pct',
    'enforce',
    'challenge',
    'known_bots',
    'bot_suffixes',
)

# Used when the bridge cannot reach PHP. Mirrors guard/config.php's shipped
# defaults; the guard's own gv_cfg_defaults remains the source of truth.
FALLBACK = {
    'hard_block_score': 60,
    'signals': {'reputation': False, 'ml': False, 'clf': False},
    'ml_weight': 0.4,
    'clf_weight': 0.5,
    'holdout_pct': 0,
    'enforce': {'block': False, 'challenge': False, 'ratelimit': False},
    'challenge': {'pct': 100, 'gate_post': False, 'observe_tokens': False},
}

_warned = False
_php_warned = set()
last_error = ''          # why the most recent dump_config() failed ('' = it did not)
last_php = {}            # what the PHP binary said about itself in the last dump: sapi, version, binary

PHP_FIX = ('add the line PATH=/usr/local/bin:/usr/bin:/bin at the top of the crontab, or set GV_PHP=/full/path/to/the/php-cli '
           '(or php_bin in the analyzer config)')


def php_binary(cfg=None):
    """Which PHP to run. Order: php_bin in the analyzer config (when set to something other than the default 'php'),
    else GV_PHP from the environment (scripts/analyzer-cron.sh exports it), else 'php'."""
    configured = (cfg or {}).get('php_bin')
    if configured and configured != 'php':
        return configured
    return os.environ.get('GV_PHP') or 'php'


_HEADER_LINE = re.compile(r'^[A-Za-z][A-Za-z0-9-]*:\s?.*$')


def strip_cgi_headers(text):
    """Drop a leading HTTP header block ("X-Powered-By: PHP/8.3", "Content-type: text/html", blank line) that the CGI SAPI
    prints before the script's own output; anything else is returned unchanged. Pure."""
    if text.lstrip().startswith(('{', '[')) or not text.strip():
        return text
    head, sep, rest = text.replace('\r\n', '\n').partition('\n\n')
    lines = [l for l in head.split('\n') if l.strip()]
    if sep and lines and all(_HEADER_LINE.match(l) for l in lines):
        return rest
    i = text.find('{')
    return text[i:] if i >= 0 else text


def _note_php(php, info):
    """Remember what the binary is; a SAPI other than cli gets ONE job warning per binary naming it and the fix."""
    if not isinstance(info, dict):
        return
    last_php.clear()
    last_php.update(info)
    sapi = str(info.get('sapi') or '')
    if sapi and sapi != 'cli' and php not in _php_warned:
        _php_warned.add(php)
        jobreport.warn('php binary %s is the %s SAPI, not the command line one (it prints HTTP headers first): %s'
                       % (info.get('binary') or php, sapi, PHP_FIX))


def _warn_once(message):
    global _warned
    if not _warned:
        print('WARN: ' + str(message), file=sys.stderr)
        print('WARN: falling back to the analyzer defaults; replay results are '
              'only as accurate as those defaults.', file=sys.stderr)
        _warned = True


def dump_config(php='php', script=None, config_path=None, timeout=15, extra=None, quiet=False):
    """Run config-dump.php and return the parsed dict, or None on any failure.

    extra: additional argv for the script (the Redis credentials mode). quiet:
    stay silent on failure; used where a missing bridge is an ordinary state.
    """
    script = script or DUMP_SCRIPT
    def warn(message):
        global last_error
        last_error = str(message)
        if not quiet:
            _warn_once(message)
    if not os.path.isfile(script):
        warn('config dump script not found: %s' % script)
        return None
    # -q: no HTTP headers from a CGI build of php (harmless for the CLI). A cPanel cron PATH often finds php-cgi first.
    cmd = [php, '-q', script] + list(extra or [])
    if config_path:
        cmd += ['--config', config_path]
    try:
        proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        out, err = proc.communicate(timeout=timeout)
    except subprocess.TimeoutExpired:
        # communicate(timeout=) does not kill the child; reap it or a hung PHP
        # binary leaks a process on the cron host for every timeout.
        proc.kill()
        try:
            proc.communicate(timeout=5)
        except Exception:
            pass
        warn('config dump timed out after %ss (%s)' % (timeout, ' '.join(cmd)))
        return None
    except Exception as exc:
        warn('could not run the config dump (%s): %s' % (' '.join(cmd), exc))
        return None
    if proc.returncode != 0:
        detail = (err or b'').decode('utf-8', 'replace').strip()
        warn('config dump exited %d: %s' % (proc.returncode, detail))
        return None
    try:
        data = json.loads(strip_cgi_headers((out or b'').decode('utf-8', 'replace')))
    except Exception as exc:
        warn('config dump did not produce valid JSON: %s' % exc)
        return None
    if not isinstance(data, dict):
        warn('config dump did not produce a JSON object')
        return None
    if isinstance(data, dict):
        _note_php(php, data.pop('_php', None))
    # Defence in depth: the dump strips these, and we refuse to carry them even
    # if a future edit forgets to.
    data.pop('secret', None)
    data.pop('holdout_salt', None)
    if isinstance(data.get('captcha_types'), list):
        wouldact.set_types(data['captcha_types'])
    return data


_REDIS_CACHE = {}


def redis_block(php='php', config_path=None):
    """The guard's redis block INCLUDING credentials, or {} when unavailable.

    This is the one place the password crosses from PHP to Python: it is read
    from the dump process's stdout pipe, held in memory and handed to
    redis-py. It is never logged, never printed and never put in a snapshot;
    the default config dump (guard_config, the CLI) strips it. Cached per
    process so the PHP bridge is spawned once, not once per config load.
    """
    return dict(redis_block_status(php, config_path)[0])


def redis_block_status(php='php', config_path=None):
    """(block, error): the guard's redis block and, when it could not be read, why.

    A failure must never look like "the guard has default settings": the caller
    (config.resolve_redis) reports it loudly and refuses to write.
    """
    key = (php, config_path or '')
    if key not in _REDIS_CACHE:
        global last_error
        last_error = ''
        data = dump_config(php=php, config_path=config_path,
                           extra=['--redis-credentials'], quiet=True)
        block = data.get('redis') if isinstance(data, dict) else None
        panel = data.get('analyzer') if isinstance(data, dict) else None
        _TZ_CACHE[key] = str(data.get('php_timezone') or '') if isinstance(data, dict) else ''
        _MON_CACHE[key] = {'monitor': dict(data.get('monitor') or {}) if isinstance(data, dict) and isinstance(data.get('monitor'), dict) else {},
                           'server_addresses': list(data.get('server_addresses') or []) if isinstance(data, dict) and isinstance(data.get('server_addresses'), list) else [],
                           'panel_prefix': str(data.get('panel_prefix') or '') if isinstance(data, dict) else ''}
        _PANEL_CACHE[key] = dict(panel) if isinstance(panel, dict) else {}
        _SHARE_CACHE[key] = str(data.get('challenge_share_key') or '') if isinstance(data, dict) else ''
        _PREVIEW_CACHE[key] = (list(data['preview_bots']) if isinstance(data, dict) and isinstance(data.get('preview_bots'), list)
                               else None)
        if isinstance(block, dict):
            _REDIS_CACHE[key] = (dict(block), '')
        else:
            _REDIS_CACHE[key] = ({}, last_error or 'the config dump produced no redis block')
    block, err = _REDIS_CACHE[key]
    return dict(block), err


_PANEL_CACHE = {}
_SHARE_CACHE = {}
_PREVIEW_CACHE = {}
_TZ_CACHE = {}
_MON_CACHE = {}


def monitor_settings(php='php', config_path=None):
    """The monitoring exclusions of the panel (Settings -> Monitoring), the server's own addresses and the panel's URL prefix, read with the
    same dump as the Redis block: {'monitor': {...}, 'server_addresses': [...], 'panel_prefix': ''}. Empty values when the dump is unavailable."""
    redis_block_status(php, config_path)
    return dict(_MON_CACHE.get((php, config_path or ''), {}))


def share_key(php='php', config_path=None):
    """The key of the challenge share (challenge.pct), read with the same dump as the Redis block, or '' (secret unconfigured, or the dump
    is unavailable). Derived from the guard's secret by a one-way HMAC: it puts visitors in buckets and can do nothing else. Never printed."""
    redis_block_status(php, config_path)
    return _SHARE_CACHE.get((php, config_path or ''), '')


def preview_bots(php='php', config_path=None):
    """The guard's effective preview_bots (config.php and the panel overlay), read with the same dump as the Redis block, or None when the
    dump is unavailable (2026.12.15: a refuted claim of one of these names is no bot label, labels.is_refuted_claim)."""
    redis_block_status(php, config_path)
    got = _PREVIEW_CACHE.get((php, config_path or ''))
    return list(got) if got is not None else None


def php_timezone(php='php', config_path=None):
    """The time zone name PHP names the guard's daily log files by (read with the same dump as the Redis block), or ''."""
    redis_block_status(php, config_path)
    return _TZ_CACHE.get((php, config_path or ''), '')


def panel_analyzer_settings(php='php', config_path=None):
    """Analyzer settings saved in the admin panel ({} when none or unavailable).

    They are the guard overlay's analyzer.* keys, already validated by PHP's
    gv_overlay_validate() when the panel wrote them and again when the guard
    read them. Read with the same PHP process as the Redis block.
    """
    redis_block_status(php, config_path)
    return dict(_PANEL_CACHE.get((php, config_path or ''), {}))


def guard_config(cfg=None, php=None, config_path=None):
    """Return the guard thresholds, from the dump when possible.

    cfg is the analyzer config; its 'php_bin' and 'guard_config_path' settings
    are used when present. The result always carries every GUARD_KEYS entry the
    dump provided, over the fallback defaults.
    """
    cfg = cfg or {}
    php = php or php_binary(cfg)
    config_path = config_path or cfg.get('guard_config_path') or None

    merged = dict(FALLBACK)
    merged['known_bots'] = list(cfg.get('known_bots') or [])
    merged['bot_suffixes'] = dict(cfg.get('bot_suffixes') or {})

    dumped = dump_config(php=php, config_path=config_path)
    if dumped is None:
        merged['source'] = 'defaults'
        return merged

    for key in GUARD_KEYS:
        if key in dumped:
            merged[key] = dumped[key]
    merged['source'] = 'guard'
    merged['bot_suffixes'] = botverify.clean_suffixes(merged.get('bot_suffixes'), warn=lambda text: print('WARN: ' + text, file=sys.stderr))
    return merged


def decision_config(guard_cfg, overrides=None):
    """Build the small dict decision.effective_score/decide consume.

    overrides is a flat mapping using dotted keys, e.g.
    {'hard_block_score': 50, 'signals.clf': True}, which is exactly what
    replay's --set flag produces.
    """
    out = {
        'hard_block_score': int(guard_cfg.get('hard_block_score', 60)),
        'signals': dict(guard_cfg.get('signals') or {}),
        'ml_weight': float(guard_cfg.get('ml_weight', 0.4)),
        'clf_weight': float(guard_cfg.get('clf_weight', 0.5)),
    }
    for name in ('reputation', 'ml', 'clf'):
        out['signals'].setdefault(name, False)
    # What gv_served needs on top: the enforce switches, the challenge share and whether POSTs are page requests.
    enforce = dict(guard_cfg.get('enforce') or {})
    out['enforce'] = dict((k, bool(enforce.get(k))) for k in ('block', 'challenge', 'ratelimit'))
    chal = guard_cfg.get('challenge') or {}
    try:
        out['challenge_pct'] = max(0, min(100, int(chal.get('pct', 100))))
    except (TypeError, ValueError):
        out['challenge_pct'] = 100
    out['gate_post'] = bool(chal.get('gate_post'))
    # The score CAPTCHA (captcha.score / captcha.score_mode, 2026.12.11): 0 = off; a mode other than 'enforce' is 'log', as in the guard.
    cap = guard_cfg.get('captcha') or {}
    out['captcha_score'] = _captcha_score(cap.get('score', 0))
    out['captcha_score_mode'] = 'enforce' if cap.get('score_mode') == 'enforce' else 'log'

    for key, value in (overrides or {}).items():
        if key.startswith('signals.'):
            out['signals'][key.split('.', 1)[1]] = bool(value)
        elif key == 'hard_block_score':
            out['hard_block_score'] = int(value)
        elif key in ('ml_weight', 'clf_weight'):
            out[key] = float(value)
        elif key.startswith('enforce.') and key.split('.', 1)[1] in out['enforce']:
            out['enforce'][key.split('.', 1)[1]] = bool(value) if not isinstance(value, str) else value.lower() in ('true', 'yes', 'on', '1')
        elif key == 'challenge.pct':
            out['challenge_pct'] = max(0, min(100, int(value)))
        elif key == 'captcha.score':
            out['captcha_score'] = _captcha_score(value)
        elif key == 'captcha.score_mode':
            out['captcha_score_mode'] = 'enforce' if str(value) == 'enforce' else 'log'
    return out


def _captcha_score(value):
    """captcha.score as the guard reads it: a whole number 0-100, anything else 0 (off)."""
    if isinstance(value, bool):
        return 0
    try:
        v = int(value) if isinstance(value, int) or (isinstance(value, str) and value.isdigit()) else -1
    except (TypeError, ValueError):
        v = -1
    return v if 0 <= v <= 100 else 0
