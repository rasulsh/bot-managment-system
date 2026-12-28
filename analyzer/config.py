"""Analyzer settings.

Defaults live here. An operator can override any of them by pointing the
GV_ANALYZER_CONFIG environment variable (or the --config flag of the entry
points) at a .json file, or at a .py file exposing a CONFIG dict.

Two keys - known_bots and bot_suffixes - are duplicated in guard/config.php.
They describe the same contract seen from both sides and MUST be kept in sync;
the analyzer decides which IPs are impersonators, the guard honours the verdict.
"""

import copy
import json
import os
import re
import sys

from analyzer import botverify
from analyzer import bridge
from analyzer import labels
from analyzer import logs

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

DEFAULTS = {
    # Where the Phase 1 guard writes its JSONL.
    'log_dir': os.path.join(REPO_ROOT, 'logs'),
    # Resolved by load(): these defaults < the guard's own redis block (read through
    # the PHP bridge) < an explicit 'redis' override in the analyzer config file.
    # The analyzer is not in the request path, so socket_timeout keeps its 0.2 s
    # default unless the guard's redis.timeout is larger.
    'redis': {'host': '127.0.0.1', 'port': 6379, 'socket': '', 'username': '',
              'password': '', 'db': 0, 'prefix': '', 'socket_timeout': 0.2},
    # How far back to read logs, and the idle gap that starts a new session.
    'window_days': 7,
    'session_gap_s': 1800,
    # Verdict lifetimes. Every write carries one so a stopped analyzer cannot
    # pin a stale verdict forever.
    'rep_ttl': 1209600,                   # 14 days: twice the window, not a month of stale penalty
    'ml_ttl': 86400,
    # TTL of a bot verdict. 'ok' is a positive, forward-confirmed fact and keeps
    # the long TTL. 'bad' revokes a crawler's pass, so a wrong one must heal
    # quickly: it is retried within the hour. 'unknown' is never stored.
    'botv_ttl': 86400,
    'botbad_ttl': 3600,
    # A name that must resolve on a working resolver; a negative DNS answer only
    # counts as a refutation while this resolves (see botverify.healthy()).
    'dns_canary': 'www.google.com',
    # Reputation is clamped so no single device can dominate the score.
    'rep_clamp': [-50, 80],
    # Below this many clean sessions the "normal" manifold is meaningless.
    'ml_min_train': 200,
    'contamination': 0.05,
    'model_path': os.path.join(REPO_ROOT, 'analyzer', 'model.joblib'),
    # Must match guard/config.php, except the crawlers verified by their network (guard bot_asns, Meta's): the guard
    # verifies those in the request path, so they are deliberately absent here and get no reverse-DNS lookup.
    'known_bots': ['googlebot', 'adsbot-google', 'mediapartners-google',
                   'google-inspectiontool', 'storebot-google', 'googleother',
                   'bingbot', 'adidxbot', 'bingpreview', 'applebot'],
    'bot_suffixes': {
        'googlebot': ['.googlebot.com', '.google.com'],
        'adsbot-google': ['.googlebot.com', '.google.com'],
        'mediapartners-google': ['.googlebot.com', '.google.com'],
        'google-inspectiontool': ['.googlebot.com', '.google.com'],
        'storebot-google': ['.googlebot.com', '.google.com'],
        'googleother': ['.googlebot.com', '.google.com'],
        'bingbot': ['.search.msn.com'],
        'adidxbot': ['.search.msn.com'],
        'bingpreview': ['.search.msn.com'],
        'applebot': ['.applebot.apple.com'],
    },
    # Operator-supplied regexes identifying listing and detail pages. Empty by
    # default: nothing here knows anything about any particular platform.
    'path_listing': [],
    'path_detail': [],
    # The shop's main country, two capital letters ('' = chosen automatically, analyzer/ownerlabels.py): no country group is made of it.
    # A panel setting (Settings -> Analyzer, analyzer.main_country), so this file's value is ignored (FILE_IGNORED).
    'main_country': '',
    # Routes that prove a placed order (label source 'purchased', analyzer/labels.py): the order success pages, which every order
    # reaches whatever it was paid with, and the page a payment gateway sends the customer's own browser back to. '*' is one route
    # segment; a row's route is its ?route=, its _route_ or its path (SEO URLs). Cart and checkout-form routes must not be listed:
    # bots reach those. A panel setting since 2026.12.12 (Settings -> Analyzer, analyzer.purchase_routes): this file's value is
    # ignored with a warning (FILE_IGNORED). Mirrors labels.DEFAULT_PURCHASE_ROUTES and panel gp_analyzer_defaults().
    'purchase_routes': ['checkout/success', 'newcheckout/success', 'payment/*/callback'],

    # --- Phase 3 -----------------------------------------------------------
    # The supervised classifier. Its thresholds are chosen for precision, not
    # accuracy: the cost of a false positive is a paying customer who cannot
    # reach the site, and the classes are heavily imbalanced.
    'clf_path': os.path.join(REPO_ROOT, 'analyzer', 'clf.joblib'),
    'clf_min_positive': 50,
    'clf_test_size': 0.25,
    'clf_target_precision': 0.98,
    # 2026.12.31: the classifier trains on and scores only sessions of at least clf_min_requests requests of the client's own
    # (a panel setting): one or two requests carry no behaviour, rules and alerts cover those. One campaign (a rule, an IP
    # list, or one User-Agent on one network) holds at most clf_max_campaign_share of the identities of its class.
    'clf_min_requests': 5,
    'clf_max_campaign_share': 0.25,
    # 2026.11.44 gates (classifier.gate_status): below them a candidate is written but NOT ELIGIBLE: it cannot be promoted and
    # signals.clf cannot be switched on. Counted in identities (device id, else address), not sessions.
    'clf_min_human_ids': 300,
    'clf_min_bot_ids': 50,
    'clf_max_identity_share': 0.10,
    # 2026.12.19 gates (classifier.gate_status), panel settings like the ones above. Time-forward precision must reach
    # clf_target_precision on a later period of at least clf_tf_min_bot_ids bot and clf_tf_min_human_ids human identities (fewer is
    # "not enough data": not eligible); time-forward and test recall at least clf_tf_min_recall / clf_test_min_recall; in the Replay of
    # the last 7 days at most clf_replay_max_human_ids human-labelled identities stricter, and at least clf_replay_min_added bot-labelled
    # decisions newly caught or flagged identities that nothing stops now.
    'clf_tf_min_bot_ids': 20,
    'clf_tf_min_human_ids': 200,
    'clf_tf_min_recall': 0.30,
    'clf_test_min_recall': 0.30,
    'clf_replay_max_human_ids': 0,
    'clf_replay_min_added': 1,
    # Optional operator label file: one `identity,0|1` per line.
    'ground_truth_path': os.path.join(REPO_ROOT, 'analyzer', 'ground-truth.txt'),
    # How the bridge reaches the guard's effective config. guard_config_path
    # is passed to config-dump.php --config when set.
    'php_bin': 'php',
    'guard_config_path': '',
    # Report defaults.
    'report_days': 7,
    'report_top_n': 20,
    # Below this challenge->token_issued rate the report says so in words:
    # real users are burning on the challenge.
    'challenge_success_target': 0.95,

    # --- Phase 4 -----------------------------------------------------------
    # Extending FEATURE_ORDER makes every existing bundle stale, and load()
    # correctly refuses one. Training writes here first so the live models keep
    # working until the new ones have actually been evaluated; ctl.py
    # promote-model moves a candidate into place.
    #
    # These two are recomputed by load() as the EFFECTIVE model path plus
    # '.candidate' unless the operator names them explicitly - see
    # _derive_candidate_paths(). The literals here are what that computation
    # produces for an untouched install, so nothing moves by default.
    'model_candidate_path': os.path.join(REPO_ROOT, 'analyzer', 'model.joblib.candidate'),
    'clf_candidate_path': os.path.join(REPO_ROOT, 'analyzer', 'clf.joblib.candidate'),

    # --- Phase 5 -----------------------------------------------------------
    # The admin panel's dashboard reads only this file, so its cost is one
    # small JSON read rather than a log scan.
    'snapshot_path': os.path.join(REPO_ROOT, 'analyzer', 'snapshot.json'),
    'snapshot_days': 1,
    # The panel's job queue. The worker calls a Python function in-process for
    # each allowed type and never builds a command line.
    'job_ttl': 86400,
    'worker_max_jobs': 4,
    # Expected run interval of each job in minutes: read by the panel's job health, ignored here.
    'interval_verify': 10, 'interval_worker': 1, 'interval_snapshot': 15, 'interval_nightly': 1440,
    'interval_logrotate': 1440, 'interval_train': 10080, 'interval_train_clf': 10080, 'interval_geo': 43200, 'interval_feeds': 1440,
    'interval_report': 10080,
}

_NESTED = ('redis', 'bot_suffixes')


def _read_overrides(path):
    """Load an override mapping from a .json or .py file."""
    if path.endswith('.json'):
        with open(path, 'r') as fh:
            data = json.load(fh)
        if not isinstance(data, dict):
            raise ValueError('config file must contain a JSON object: ' + path)
        return data
    namespace = {}
    with open(path, 'r') as fh:
        source = fh.read()
    exec(compile(source, path, 'exec'), namespace)
    if isinstance(namespace.get('CONFIG'), dict):
        return namespace['CONFIG']
    return dict((k, v) for k, v in namespace.items() if k in DEFAULTS)


def _merge(base, overrides):
    for key, value in overrides.items():
        if key in _NESTED and isinstance(value, dict) and isinstance(base.get(key), dict):
            merged = dict(base[key])
            merged.update(value)
            base[key] = merged
        else:
            base[key] = value
    return base


def _derive_candidate_paths(cfg, explicit):
    """Keep each candidate beside the live model it is a candidate for.

    The defaults are the repository paths plus '.candidate'. An operator who
    relocates model_path - to a data directory outside the repository, say -
    used to get candidates written back into the repository directory instead.
    Promotion still worked, because it moves candidate to live regardless, so
    nothing broke: a model and its candidate just quietly lived in two
    different places with no warning. Deriving from the effective path keeps
    them together wherever the operator put them.

    An explicitly configured candidate path always wins - someone who names it
    has a reason.
    """
    for live_key, candidate_key in (('model_path', 'model_candidate_path'),
                                    ('clf_path', 'clf_candidate_path')):
        if candidate_key in explicit:
            continue
        live = cfg.get(live_key)
        if isinstance(live, str) and live:
            cfg[candidate_key] = live + '.candidate'
    return cfg


def validate(cfg):
    """Raise ValueError on a configuration that cannot produce useful output."""
    if not isinstance(cfg.get('log_dir'), str) or not cfg['log_dir']:
        raise ValueError('log_dir must be a non-empty string')
    if int(cfg.get('window_days', 0)) < 1:
        raise ValueError('window_days must be >= 1')
    if int(cfg.get('session_gap_s', 0)) < 1:
        raise ValueError('session_gap_s must be >= 1')
    clamp = cfg.get('rep_clamp')
    if not isinstance(clamp, (list, tuple)) or len(clamp) != 2 or clamp[0] > clamp[1]:
        raise ValueError('rep_clamp must be [low, high] with low <= high')
    if not 0.0 < float(cfg.get('contamination', 0)) < 0.5:
        raise ValueError('contamination must be between 0 and 0.5')
    if not isinstance(cfg.get('bot_suffixes'), dict):
        raise ValueError('bot_suffixes must be a mapping of bot name to suffix list')
    for key in ('path_listing', 'path_detail'):
        if not isinstance(cfg.get(key), (list, tuple)):
            raise ValueError(key + ' must be a list of regex strings')
    routes = cfg.get('purchase_routes')
    if not isinstance(routes, (list, tuple)) or labels.clean_routes(routes)[1]:
        raise ValueError('purchase_routes must be a list of route patterns (one per line in Settings -> Analyzer)')
    if not 0.0 < float(cfg.get('clf_target_precision', 0)) <= 1.0:
        raise ValueError('clf_target_precision must be between 0 and 1')
    if not 0.0 < float(cfg.get('clf_test_size', 0)) < 1.0:
        raise ValueError('clf_test_size must be between 0 and 1')
    if int(cfg.get('clf_min_positive', 0)) < 1:
        raise ValueError('clf_min_positive must be >= 1')
    if int(cfg.get('clf_min_requests', 0)) < 2:
        raise ValueError('clf_min_requests must be >= 2')
    if not 0.0 < float(cfg.get('clf_max_campaign_share', 0)) <= 1.0:
        raise ValueError('clf_max_campaign_share must be between 0 and 1')
    if int(cfg.get('clf_min_human_ids', 0)) < 1 or int(cfg.get('clf_min_bot_ids', 0)) < 1:
        raise ValueError('clf_min_human_ids and clf_min_bot_ids must be >= 1')
    if not 0.0 < float(cfg.get('clf_max_identity_share', 0)) <= 1.0:
        raise ValueError('clf_max_identity_share must be between 0 and 1')
    if int(cfg.get('clf_tf_min_bot_ids', 0)) < 1 or int(cfg.get('clf_tf_min_human_ids', 0)) < 1:
        raise ValueError('clf_tf_min_bot_ids and clf_tf_min_human_ids must be >= 1')
    for key in ('clf_tf_min_recall', 'clf_test_min_recall'):
        if not 0.0 < float(cfg.get(key, 0)) <= 1.0:
            raise ValueError(key + ' must be between 0 and 1')
    if int(cfg.get('clf_replay_max_human_ids', -1)) < 0:
        raise ValueError('clf_replay_max_human_ids must be >= 0')
    if int(cfg.get('clf_replay_min_added', 0)) < 1:
        raise ValueError('clf_replay_min_added must be >= 1')
    return cfg


REDIS_GUARD_KEYS = ('host', 'port', 'socket', 'username', 'password', 'db', 'prefix')


def resolve_redis(cfg, explicit):
    """Effective Redis settings: defaults < guard config < explicit override.

    The guard's redis block is the single source of truth for host, socket,
    credentials, db and key prefix; the analyzer only overrides what its own
    config file names. The password travels from PHP to here over a pipe and
    lives only in this dict - it is never printed or written anywhere.
    """
    out = dict(DEFAULTS['redis'])
    guard = {}
    # The operator states the namespace explicitly (even as ''): that is a decision,
    # not a guess, so the bridge is not needed to know it.
    confirmed = 'prefix' in (explicit or {})
    php = bridge.php_binary(cfg)
    guard, err = bridge.redis_block_status(php=php, config_path=cfg.get('guard_config_path') or None)
    if not err:
        confirmed = True
    elif not confirmed:
        # Loud, on EVERY run: connecting with defaults would silently write
        # un-prefixed keys into the wrong namespace.
        print('WARN: could not read the guard\'s Redis settings via PHP (%s): %s\n'
              'WARN: connecting with analyzer defaults / explicit overrides; settings are NOT confirmed, so '
              'commands that write will refuse. Fix: %s, or set redis.prefix explicitly in the analyzer config.' % (php, err, bridge.PHP_FIX), file=sys.stderr)
    cfg['redis_confirmed'] = confirmed
    cfg['redis_bridge_error'] = err if (err and not confirmed) else ''
    for key in REDIS_GUARD_KEYS:
        if key in guard:
            out[key] = guard[key]
    try:
        if float(guard.get('timeout', 0)) > float(out['socket_timeout']):
            out['socket_timeout'] = float(guard['timeout'])
    except (TypeError, ValueError):
        pass
    out.update(explicit or {})
    return out


def load(path=None):
    """Return the effective configuration dict."""
    cfg = copy.deepcopy(DEFAULTS)
    if path is None:
        path = os.environ.get('GV_ANALYZER_CONFIG', '')
    explicit = set()
    explicit_redis = {}
    if path:
        if not os.path.isfile(path):
            raise ValueError('config file not found: ' + path)
        overrides = _read_overrides(path)
        for key in FILE_IGNORED:
            if key in overrides:
                # Moved to the panel: a value here is not used, and saying so on every load keeps it from looking applied.
                cfg['file_ignored'] = sorted(set(cfg.get('file_ignored', [])) | set([key]))
                print('WARN: %s in the analyzer config file (%s) is ignored since %s: set it in the panel, Settings -> Analyzer'
                      % (key, path, FILE_IGNORED[key]), file=sys.stderr)
                overrides.pop(key)
        explicit = set(overrides)
        if isinstance(overrides.get('redis'), dict):
            explicit_redis = dict(overrides['redis'])
        cfg = _merge(cfg, overrides)
    # After the merge, so a relocated model_path takes its candidate with it.
    cfg = _derive_candidate_paths(cfg, explicit)
    cfg['redis'] = resolve_redis(cfg, explicit_redis)
    cfg = apply_panel(cfg)
    # The guard names its daily files by PHP's date; every day this analyzer picks (read_lines, the store, the rule hits) follows it.
    cfg['php_timezone'] = bridge.php_timezone(php=bridge.php_binary(cfg), config_path=cfg.get('guard_config_path') or None)
    logs.configure_timezone(cfg['php_timezone'])
    mon = bridge.monitor_settings(php=bridge.php_binary(cfg), config_path=cfg.get('guard_config_path') or None)
    cfg['monitor_settings'] = mon.get('monitor') or {}
    cfg['server_addresses'] = mon.get('server_addresses') or []
    cfg['panel_prefix'] = mon.get('panel_prefix') or ''
    # The guard's link-preview names (2026.12.15): their refuted claims are no bot label. The shipped list when the dump is unavailable.
    cfg['preview_bots'] = sorted(labels.configure_preview_bots(
        bridge.preview_bots(php=bridge.php_binary(cfg), config_path=cfg.get('guard_config_path') or None)))
    cfg['bot_suffixes'] = botverify.clean_suffixes(cfg.get('bot_suffixes'), warn=lambda text: print('WARN: ' + text, file=sys.stderr))
    return validate(cfg)


# Keys that only the panel sets: the analyzer config file's value is ignored (load() warns). Each with the version that made it so.
FILE_IGNORED = {'purchase_routes': '2026.12.12', 'main_country': '2026.12.32'}

# Analyzer keys the admin panel may set (guard overlay analyzer.*). Paths,
# php_bin and Redis stay file-only: they are installation, not operation.
# The 2026.12.19 gate settings (clf_tf_*, clf_test_min_recall, clf_replay_*) are panel keys the guard does not know: the panel
# validates them (panel/panel_keys.php) and scripts/config-dump.php adds them to the analyzer block, so guard/ is unchanged.
PANEL_KEYS = {
    'window_days': int, 'session_gap_s': int, 'rep_ttl': int, 'ml_ttl': int,
    'botv_ttl': int, 'botbad_ttl': int, 'dns_canary': str, 'ml_min_train': int,
    'contamination': float, 'clf_min_positive': int, 'clf_target_precision': float, 'clf_min_requests': int,
    'clf_min_human_ids': int, 'clf_min_bot_ids': int, 'clf_max_identity_share': float,
    'clf_tf_min_bot_ids': int, 'clf_tf_min_human_ids': int, 'clf_tf_min_recall': float, 'clf_test_min_recall': float,
    'clf_replay_max_human_ids': int, 'clf_replay_min_added': int,
    'path_listing': list, 'path_detail': list, 'main_country': str, 'purchase_routes': list, 'report_days': int, 'report_top_n': int,
    'challenge_success_target': float, 'snapshot_days': int, 'job_ttl': int,
    'worker_max_jobs': int,
    'interval_verify': int, 'interval_worker': int, 'interval_snapshot': int, 'interval_nightly': int,
    'interval_logrotate': int, 'interval_train': int, 'interval_train_clf': int, 'interval_geo': int, 'interval_feeds': int,
    'interval_report': int,
}


def apply_panel(cfg, settings=None):
    """Overlay the settings saved in the admin panel. Precedence:
    defaults < GV_ANALYZER_CONFIG file < panel, the same order as the guard
    (config.php < config.local.json). A value of the wrong type is skipped,
    and a regex Python cannot compile is dropped with a warning."""
    if settings is None:
        settings = bridge.panel_analyzer_settings(php=bridge.php_binary(cfg),
                                                  config_path=cfg.get('guard_config_path') or None)
    for key, value in (settings or {}).items():
        kind = PANEL_KEYS.get(key)
        if kind is None or isinstance(value, bool):
            continue
        if kind is float and isinstance(value, int):
            value = float(value)
        if not isinstance(value, kind):
            continue
        if key in ('path_listing', 'path_detail'):
            good = []
            for pattern in value:
                try:
                    re.compile(pattern)
                    good.append(pattern)
                except (re.error, TypeError):
                    print('WARN: panel setting %s: pattern %r does not compile in Python; ignored'
                          % (key, pattern), file=sys.stderr)
            value = good
        if key == 'main_country' and not re.match(r'[A-Z]{2}\Z', value):
            value = ''                                                   # not a country code: chosen automatically
        if key == 'purchase_routes':
            # Checked like the panel checks them (gv_overlay_validate, type routes); one bad entry is dropped, never the setting.
            value, refused = labels.clean_routes(value)
            for entry in refused:
                print('WARN: panel setting purchase_routes: %r is not a route pattern; ignored' % (entry,), file=sys.stderr)
        cfg[key] = value
    return cfg
