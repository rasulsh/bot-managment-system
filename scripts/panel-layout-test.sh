#!/usr/bin/env bash
# Panel layout test in a real browser, against a throw-away copy of the panel.
#
#   bash scripts/panel-layout-test.sh [screenshot-dir]
#
# Copies the repository to a temp directory (nothing is written into the working tree),
# installs a panel login there, writes sample log rows, serves it with PHP's built-in
# server and runs scripts/panel-layout-test.js (Playwright) at 1600 px and 390 px.
# Needs: php, node, playwright (NODE_PATH or a global install) with Chromium.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${LAYOUT_PORT:-8151}"
SHOTS="${1:-}"
for need in "$PHP_BIN" node tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "SKIP: playwright is not installed (set NODE_PATH or npm i playwright)"; exit 0; }
WORK="$(mktemp -d)"
PID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
mkdir "$WORK/bg"
# The tree as a release carries it: no git-ignored state from the checkout (analyzer/, data/, logs/) reaches the copy.
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/bg" node_modules/ || { echo "ERROR: could not copy the tree"; exit 2; }
(cd "$WORK/bg" && printf 'admin\nlayout-pass-12345\nlayout-pass-12345\n' | "$PHP_BIN" panel/setpass.php >/dev/null 2>&1)
# A Monitoring operator and a Demo user (the page checks per role run at both widths).
(cd "$WORK/bg" && "$PHP_BIN" -r 'define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);require "panel/config_io.php";require "panel/auth.php";
	$a=gp_users_create("admin","layout-op","operator","op-layout-pass-12345");$b=gp_users_create("admin","layout-demo","demo","demo-layout-pass-12345");exit(($a[0]&&$b[0])?0:1);') \
	|| { echo "ERROR: could not create the role users"; exit 2; }
# Two rules and one IP list in monitor mode (the dashboard's rollout readiness card) and one enforced rule.
(cd "$WORK/bg" && "$PHP_BIN" -r 'define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);
	foreach (array("config_io","auth","acl","demo","data","jobs","update","replay","filters","ui","reasons","overrides","live","dash","health","geo","rules","iplists","feeds") as $f) { require_once "panel/$f.php"; }
	$r1 = gp_rule_blank(); $r1["id"]="r1a2b3c"; $r1["name"]="Scripted clients"; $r1["action"]="block"; $r1["ua"]["values"]=array("curl","python-requests");
	$r2 = gp_rule_blank(); $r2["id"]="st-curl"; $r2["name"]="Headless browsers"; $r2["action"]="captcha"; $r2["ua"]["values"]=array("HeadlessChrome");
	$r3 = gp_rule_blank(); $r3["id"]="enf1abc"; $r3["name"]="Known bad path"; $r3["action"]="block"; $r3["mode"]="enforce"; $r3["priority"]=200; $r3["ua"]=null; $r3["path"]=array("op"=>"include","type"=>"prefix","values"=>array("/wp-login"));
	$rs = array($r1,$r2,$r3);
	for ($qi = 1; $qi <= 3; $qi++) { $q = gp_rule_blank(); $q["id"]="quiet-rule-$qi"; $q["name"]="Quiet rule $qi"; $q["action"]="challenge"; $q["priority"]=300+$qi; $q["ua"]["values"]=array("never-seen-agent-$qi"); $rs[] = $q; }
	$w = gp_rules_write($rs);
	$la = gp_iplists_save(array("name"=>"Partners allow","type"=>"allow","mode"=>"monitor","enabled"=>"1","text"=>"192.0.2.0/28\n"), null, "admin", "127.0.0.1");
	$l = gp_iplists_save(array("name"=>"Hosting ranges","type"=>"block","mode"=>"monitor","enabled"=>"1","text"=>"198.51.100.0/24\n203.0.113.0/28\n"), null, "admin", "127.0.0.1");
	exit(($w[0] && $l["ok"] && $la["ok"]) ? 0 : 1);') || { echo "ERROR: could not create the sample rules and list"; exit 2; }
# Sample traffic so the log, identity and dashboard pages have something to show.
mkdir -p "$WORK/bg/logs"
# Two uploaded GeoIP sources that were never compiled (the GeoIP page warns and shows them in the table).
mkdir -p "$WORK/bg/geo"
printf x > "$WORK/bg/geo/GeoLite2-ASN.mmdb"; printf x > "$WORK/bg/geo/GeoLite2-Country.mmdb"
python3 - "$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl" <<'PY'
import json, os, sys, time
now = time.time()
rows = []
# oldest first, like the guard writes it (the Live page tails the file in order)
for i in range(59, -1, -1):
    bad = i % 3 == 0
    rows.append({'v': 5, 'rid': '%012x' % i, 'ts': now - i * 40, 'ip': '203.0.113.%d' % (5 + i % 4), 'ua': 'curl/8.4.0' if bad else 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0 Safari/537.36',
                 'uah': 'a' * 12, 'm': 'GET', 'p': '/shop/item-%d' % i, 'q': '', 'aj': 0, 'nav': 1, 'gate': 1, 'tok': 'm' if bad else 'v', 'dev': '' if bad else 'dev%d' % (i % 5),
                 'sf': 'navigate', 'al': 1, 'hc': 8, 'sc': 40 if bad else 0, 'esc': 40 if bad else 0, 'rs': ['UA_SCRIPT', 'SH_RULE:r1'] if bad else [], 'cd': 1, 'cdh': 1, 'cdd': 1, 'ciu': 1, 'ci': 1,
                 'rd': 0, 'hp': 0, 'bot': '', 'ref': '', 'botv': '', 'rep': 0, 'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': '403' if bad else 'allow', 'sh': 1 if bad else 0,
                 'cc': 'IR' if i % 2 else 'US', 'asn': 12880 if i % 2 else 15169, 'ms': 1.2})
# Requests the monitoring exclusions leave out by default (2026.11.42): the panel's own page, an enforced allow list, the server itself.
extra = []
for k, (path, ip, rs) in enumerate([('/panel/index.php', '203.0.113.50', []), ('/panel/index.php', '203.0.113.50', []), ('/shop/pay', '192.0.2.5', ['IPL_ALLOW:partners-allow']),
                                    ('/shop/pay', '192.0.2.5', ['IPL_ALLOW:partners-allow']), ('/cron', '127.0.0.1', []), ('/cron', '127.0.0.1', [])]):
    extra.append({'v': 5, 'rid': 'ex%010x' % k, 'ts': now - 3000 - k, 'ip': ip, 'ua': 'Mozilla/5.0 Chrome/130.0', 'uah': 'b' * 12, 'm': 'GET', 'p': path, 'q': '', 'aj': 0, 'nav': 1, 'gate': 1, 'tok': 'v',
                  'dev': 'devx', 'sf': '', 'al': 1, 'hc': 8, 'sc': 0, 'esc': 0, 'rs': rs, 'cd': 1, 'cdh': 1, 'cdd': 1, 'ciu': 1, 'ci': 1, 'rd': 0, 'hp': 0, 'bot': '', 'ref': '', 'botv': '', 'rep': 0,
                  'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': 'allow_override' if rs else 'allow', 'sh': 0, 'cc': 'DE', 'asn': 24940, 'ms': 1.0})
# Route / query and readable paths (2026.11.57): a shop route with the rest of the query, a Persian SEO route, a Persian path and query,
# and a path whose encoded right-to-left override must stay encoded.
rq = []
for k, (path, q) in enumerate([('/index.php', 'route=newcheckout%2Fpayment%2Fconfirm&order_id=12&lang=fa'),
                               ('/', '_route_=%D9%85%D8%AD%D8%B5%D9%88%D9%84%D8%A7%D8%AA%2F%DA%A9%D9%81%D8%B4'),
                               ('/%D8%AC%D8%B3%D8%AA%D8%AC%D9%88', 'q=%D8%B3%D9%84%D8%A7%D9%85&page=2'),
                               ('/a%E2%80%AEtxt.exe', ''),
                               ('/laptops', '_route_=laptops&sort=p')]):      # 2026.12.01: a friendly shop URL, its _route_ only repeats the path
    rq.append({'v': 5, 'rid': 'rq%010x' % k, 'ts': now - 2500 + k, 'ip': '198.51.100.23', 'ua': 'Mozilla/5.0 Chrome/130.0', 'uah': 'c' * 12, 'm': 'GET', 'p': path, 'q': q, 'aj': 0, 'nav': 1, 'gate': 1, 'tok': 'v',
               'dev': 'devrq', 'sf': '', 'al': 1, 'hc': 8, 'sc': 0, 'esc': 0, 'rs': [], 'cd': 1, 'cdh': 1, 'cdd': 1, 'ciu': 1, 'ci': 1, 'rd': 0, 'hp': 0, 'bot': '', 'ref': '', 'botv': '', 'rep': 0,
               'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': 'allow', 'sh': 0, 'cc': 'IR', 'asn': 12880, 'ms': 1.0})
rows = extra + rq + rows
open(sys.argv[1], 'w').write('\n'.join(json.dumps(r) for r in rows) + '\n')
# A finished day that exists only compressed (the Logs pager reads it by streaming).
import gzip, datetime
yday = (datetime.date.today() - datetime.timedelta(days=1)).strftime('%Y%m%d')
older = []
for i in range(400):
    older.append({'v': 5, 'rid': 'gz%010x' % i, 'ts': now - 86400 + i * 30, 'ip': '203.0.113.%d' % (70 + i % 9), 'ua': 'Mozilla/5.0 Chrome/130.0', 'm': 'GET', 'p': '/old/%d' % i, 'tok': 'v', 'act': 'allow', 'sh': 0, 'rs': [], 'cc': 'IR', 'sc': 0, 'esc': 0})
    if i % 4 == 0:
        older.append({'o': 1, 'rid': 'gz%010x' % i, 'st': 200, 'by': 100, 'dur': 3.0, 'ts': now - 86400 + i * 30 + 1})
with gzip.open(os.path.join(os.path.dirname(sys.argv[1]), 'guard-%s.jsonl.gz' % yday), 'wt') as fh:
    fh.write('\n'.join(json.dumps(r) for r in older) + '\n')
open(os.path.join(os.path.dirname(sys.argv[1]), '.panel-prefix'), 'w').write('/panel/\n')
PY
# Job status, a snapshot with 24 h KPIs and top lists, so the dashboard and the Jobs page have real content:
# one job failing, one late, one that did nothing useful, the rest fine.
python3 - "$WORK/bg/analyzer" <<'PY'
import json, os, sys, time
d = sys.argv[1]
now = int(time.time())
def status(mode, **kw):
    base = {'v': 1, 'mode': mode, 'status': 'ok', 'last_start': now - 40, 'last_end': now - 30, 'last_success': now - 30, 'last_failure': 0, 'last_exit': 0,
            'duration': 8, 'skipped': 0, 'runs': 12, 'failures': 0, 'last_error': '', 'warnings': [], 'result_json': '', 'python': '/usr/bin/python3'}
    base.update(kw)
    json.dump(base, open(os.path.join(d, '.jobstatus-%s.json' % mode), 'w'))
for m in ('worker', 'snapshot', 'logrotate'):
    status(m)
status('verify', status='failed', last_exit=1, last_failure=now - 120, last_success=now - 3600, failures=3, last_error='Traceback (most recent call last):\nValueError: redis refused the connection')
status('nightly', last_success=now - 3 * 86400, last_end=now - 3 * 86400)
status('train', status='warning', warnings=['model training produced no candidate: skipped: 12 clean sessions is below ml_min_train=200'], last_error='model training produced no candidate',
       last_success=now - 3600, result_json=json.dumps({'ml_trained': False, 'ml_samples': 12}))
cur = {'requests': 1840, 'allowed': 1500, 'blocked': 210, 'limited': 12, 'challenged': 96, 'challenge_success': 91.4, 'token_issued': 88, 'rule_hits': 140, 'honeypot': 6, 'degraded': 0, 'would_act': 340}
prev = {'requests': 1500, 'allowed': 1320, 'blocked': 120, 'limited': 12, 'challenged': 40, 'challenge_success': 96.0, 'token_issued': 38, 'rule_hits': 0, 'honeypot': 9, 'degraded': 0, 'would_act': 200}
sys.path.insert(0, os.path.dirname(d))
from analyzer import snapshot as snap_mod
import random
rnd = random.Random(7)
syn = []
for h in range(192, -1, -1):          # 8 days: the dashboard draws the same hour last week (2026.11.46)
    base = 40 + int(35 * (1 + __import__('math').sin(h / 3.8)))
    for _ in range(base):
        r = rnd.random()
        ua = 'curl/8.4.0' if r < 0.22 else 'Mozilla/5.0 Chrome/130.0'
        act, sh, rs = 'allow', 0, []
        if r < 0.10: act, rs = '403', ['SH_RULE:r1a2b3c']
        elif r < 0.14: act, sh, rs = '403', 1, ['SH_RULE:r1a2b3c']
        elif r < 0.22: act, sh, rs = 'challenge', 1, ['SH_IPL_BLOCK:hosting-ranges']
        elif 0.60 < r < 0.64: rs = ['SH_IPL_ALLOW:partners-allow']
        elif r < 0.27: act = 'challenge'
        elif r < 0.29: act = '429'
        if act == 'challenge' and not sh and rnd.random() < 0.9:
            t0 = now - h * 3600 + rnd.random() * 3400
            dv, ipx = 'dev%d' % rnd.randint(81, 400), '198.51.100.%d' % rnd.randint(1, 250)
            syn.append({'ts': t0, 'act': 'challenge', 'ip': ipx, 'dev': dv, 'tok': 'm', 'rs': []})
            if rnd.random() < 0.7:
                syn.append({'ts': t0 + 2, 'act': 'token_issued', 'ip': ipx, 'dev': dv, 'tok': 'm', 'rs': []})
                if rnd.random() < 0.8:
                    syn.append({'ts': t0 + 6, 'act': 'allow', 'ip': ipx, 'dev': dv, 'tok': 'v', 'rs': []})
        if rnd.random() < 0.12:
            # an image CAPTCHA the way the guard writes it: the page (act challenge, cap show, no device yet), the right answer
            # (act token_issued, cap ok, ct seconds, tl c, the NEW device id from the token), then a request carrying that token
            t0 = now - h * 3600 + rnd.random() * 3300
            ipx, dv = '192.0.2.%d' % rnd.randint(1, 250), 'cdev%d' % rnd.randint(1, 9999)
            syn.append({'ts': t0, 'act': 'challenge', 'cap': 'show', 'ip': ipx, 'dev': '', 'tok': 'm', 'rs': ['RULE:st-curl'], 'sh': 0})
            q = rnd.random()
            if q < 0.1:
                syn.append({'ts': t0 + 9, 'act': 'nonce_bad', 'cap': 'wrong', 'ip': ipx, 'dev': '', 'tok': 'm', 'rs': [], 'sh': 0})
            elif q < 0.8:
                syn.append({'ts': t0 + 8, 'act': 'token_issued', 'cap': 'ok', 'ct': rnd.randint(3, 20), 'tl': 'c', 'ip': ipx, 'dev': dv, 'tok': 'v', 'rs': [], 'sh': 0})
                if rnd.random() < 0.8:
                    syn.append({'ts': t0 + 15, 'act': 'allow', 'tl': 'c', 'ip': ipx, 'dev': dv, 'tok': 'v', 'rs': [], 'sh': 0})
        syn.append({'ts': now - h * 3600 + rnd.random() * 3500, 'act': act, 'sh': sh, 'rs': rs, 'ip': '203.0.113.%d' % rnd.randint(1, 60), 'dev': 'dev%d' % rnd.randint(1, 80), 'ua': ua,
                    'p': '/shop/item-%d' % rnd.randint(1, 9), 'cc': rnd.choice(['IR', 'US', 'DE', 'IR']), 'asn': rnd.choice([12880, 15169, 24940]), 'tok': 'v' if r > 0.5 else 'm',
                    'cap': ''})
dash = snap_mod.build_dash([x for x in syn if x['ts'] >= now - 86400], syn, now)
# The bot model card (2026.12.20): a live model and a candidate with the grouped evaluation, so the Models page draws its gate and metrics
# tables (the production candidate of 2026.12.19: not eligible). The gate lines are written the way the analyzer's snapshot writes them.
def clf_entry(recall_test, tp, fn, gates, eligible):
    m = {'eval_version': 2, 'precision': 1.0, 'recall': recall_test, 'ids_train': 1873, 'ids_val': 936, 'ids_test': 937,
         'test': {'precision': 1.0, 'recall': recall_test, 'confusion': {'tn': 888, 'fp': 0, 'fn': fn, 'tp': tp}, 'human_ids': 888, 'human_fpr_upper': 0.0034, 'fpr_meaningful': True},
         'behaviour_only': {'precision': 0.97, 'recall': 0.45, 'confusion': {'tn': 887, 'fp': 1, 'fn': 27, 'tp': 22}, 'human_ids': 888, 'human_fpr_upper': 0.0053, 'fpr_meaningful': True},
         'time_forward': {'ok': True, 'cut': '2026-12-19', 'precision': 1.0, 'recall': 0.55, 'confusion': {'fp': 0}, 'human_ids': 900},
         'replay7': {'days': 7, 'at': '2026-12-21 03:10 UTC', 'considered': 52000, 'stricter': 82, 'human_rows': 40000, 'human_newly_restricted': 82, 'human_ids_stricter': 2,
                     'bot_rows': 1200, 'bot_newly_caught': 0, 'ids_scored': 4100, 'ids_flagged': 2, 'ids_stricter': 2, 'ids_flagged_unstopped': 0, 'movement': {'allow->challenge': 82}}}
    return {'exists': True, 'loadable': True, 'stale': False, 'error': '', 'feature_count': 17, 'metrics': m, 'mtime': now - 600, 'eligible': eligible,
            'not_eligible': [] if eligible else ['test_recall 0.102 (needs >= 0.30)'], 'gates': gates}
def gate(name, ok, value, need, detail='', state=''):
    g = {'name': name, 'ok': ok, 'value': value, 'need': need, 'detail': detail}
    if state: g['state'] = state
    return g
common = [gate('human_ids', True, 3550, '>= 300'), gate('bot_ids', True, 196, '>= 50'), gate('max_identity_share', True, 0.04, '<= 0.10'), gate('label_sources', True, 2, '>= 2'),
          gate('test_precision', True, 1, '>= 0.98')]
live_gates = common + [gate('time_forward_precision', True, 1, '>= 0.98, on >= 20 bot and >= 200 human identities', '40 bot / 900 human identities after 2026-12-19; 0 human identities flagged'),
                       gate('time_forward_recall', True, 0.55, '>= 0.30', '22 of 40 bot identities caught'), gate('test_recall', True, 0.6122, '>= 0.30', '30 of 49 bot identities caught'),
                       gate('replay_human_ids_stricter', True, 0, '<= 0', '0 of 40000 human-labelled decisions stricter'),
                       gate('replay_adds_value', True, '37 bot-labelled decisions newly caught; 6 flagged identities nothing stops now', '>= 1 of either', 'of 1200 bot-labelled decisions; 31 identities flagged in all')]
cand_gates = common + [gate('time_forward_precision', False, 0.3333, '>= 0.98, on >= 20 bot and >= 200 human identities', 'only 8 bot / 888 human identities after 2026-12-19', 'no_data'),
                       gate('time_forward_recall', False, 0.25, '>= 0.30', '2 of 8 bot identities caught'), gate('test_recall', False, 0.102, '>= 0.30', '5 of 49 bot identities caught'),
                       gate('replay_human_ids_stricter', False, 2, '<= 0', '82 of 40000 human-labelled decisions stricter'),
                       gate('replay_adds_value', False, '0 bot-labelled decisions newly caught; 0 flagged identities nothing stops now', '>= 1 of either', 'of 1200 bot-labelled decisions; 2 identities flagged in all')]
models = {'ml': {'live': None, 'candidate': None}, 'clf': {'live': clf_entry(30 / 49, 30, 19, live_gates, True), 'candidate': clf_entry(5 / 49, 5, 44, cand_gates, False)}}
json.dump({'generated_at': now - 300, 'dash': dash, 'models': models, 'tz': {'name': 'UTC', 'offset': 0}, 'traffic': {'requests': 1840, 'devices': 310, 'addresses': 280, 'degraded': 0},
           'decisions': {'allow': 1500, '403': 210, 'challenge': 96, '429': 12}, 'kpi': {'cur': cur, 'prev': prev, 'window_h': 24},
           'monitor': {'v': 1, 'hidden': 412, 'by': {'panel': 12, 'server': 300, 'allow': 100}, 'select': ['panel', 'allow', 'server'], 'window_h': 24},
           'identify': snap_mod.identify([x for x in syn if x['ts'] >= now - 86400], '203.0.113.5') or {'ip': '203.0.113.5', 'n': 80, 'first': now - 7200, 'last': now - 60, 'cc': 'IR', 'asn': 12880, 'uas': [['curl/8.4.0', 70]], 'paths': [['/shop/item-1', 40]]},
           'top': {'rules': [['st-curl', 90], ['r1a2b3c', 50]], 'reasons': [['UA_SCRIPT', 190], ['NO_AL', 40]], 'ips': [['203.0.113.5', 80], ['198.51.100.9', 60]], 'devices': [['dev3', 30]],
                   'uas': [['curl/8.4.0', 120], ['python-requests/2.31', 60]], 'paths': [['/shop/item-1', 40], ['/login', 22]], 'countries': [['IR', 900], ['US', 400]]}},
          open(os.path.join(d, 'snapshot.json'), 'w'))
PY
# Audit entries with long unbroken values: they must wrap, not widen the page.
mkdir -p "$WORK/bg/data/panel"
python3 - "$WORK/bg/data/panel/audit.jsonl" <<'PY'
import json, sys, time
rows = [{'ts': time.time() - i, 'event': 'config', 'actor': 'admin', 'ip': '203.0.113.1', 'key': 'exempt_paths',
         'old': ['/a' * 200], 'new': {'x': 'y' * 300, 'list': ['/long-path-%d' % n * 5 for n in range(8)]}} for i in range(5)]
# change markers on the dashboard chart (2026.11.46): a rule switched to Active, protection paused and resumed
rows += [{'ts': time.time() - 5 * 3600, 'event': 'rule_update', 'actor': 'admin', 'ip': '203.0.113.1', 'key': 'r1a2b3c', 'old': {'mode': 'monitor', 'name': 'Scrapers'}, 'new': {'mode': 'enforce', 'name': 'Scrapers'}},
         {'ts': time.time() - 14 * 3600, 'event': 'killswitch', 'actor': 'admin', 'ip': '203.0.113.1', 'old': False, 'new': True},
         {'ts': time.time() - 13 * 3600, 'event': 'killswitch', 'actor': 'admin', 'ip': '203.0.113.1', 'old': True, 'new': False}]
rows.sort(key=lambda r: r['ts'])
open(sys.argv[1], 'w').write('\n'.join(json.dumps(r) for r in rows) + '\n')
PY
"$PHP_BIN" -d log_errors=1 -d error_log= -d display_errors=0 -d error_reporting=-1 -S "127.0.0.1:$PORT" -t "$WORK/bg" >"$WORK/php.log" 2>&1 &
PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/panel/index.php" 2>/dev/null && break; sleep 0.1; done
[ -n "$SHOTS" ] && mkdir -p "$SHOTS"
rc=0
if [ -z "${UX_ONLY:-}" ]; then
	LAYOUT_LOG_FILE="$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl" node "$ROOT/scripts/panel-layout-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 layout-demo demo-layout-pass-12345 || rc=1
fi
# 2026.11.42: the phone menu at 390 and 360 px, flags, monitoring exclusions, the Logs pager, the IP list editor (own file: scripts/panel-ux-test.js).
node "$ROOT/scripts/panel-ux-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 || rc=1
# 2026.12.16: System -> Export: the download, masked and unmasked, the CSRF refusal, 403 for the operator, Change history, screenshots.
node "$ROOT/scripts/panel-export-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 || rc=1
# 2026.11.50 (Round 8 P1): every page at 768, 1024 and 1280 px: no squeezed column, no clipped control, every form control labelled.
if [ -z "${UX_ONLY:-}" ]; then
	node "$ROOT/scripts/panel-sweep-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 || rc=1
	# 2026.12.17 (Metis / Bootstrap 5.3): every page in the Metis layout at 1440 and 390 px, light, dark and Auto; nothing fetched from
	# outside the panel, no outside resource in any page or stylesheet, no CSP violation; a Persian path shown as its own bidi island.
	LAYOUT_LOG_FILE="$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl" node "$ROOT/scripts/panel-metis-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 layout-op op-layout-pass-12345 layout-demo demo-layout-pass-12345 || rc=1
fi
# A PHP warning, notice, deprecation or fatal error on any page is a failure too.
if grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems while the pages were rendered:"; grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
