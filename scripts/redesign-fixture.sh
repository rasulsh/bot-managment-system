#!/usr/bin/env bash
# A throw-away copy of the panel with the shared redesign dataset (docs/redesign/BRIEF.md 6.3), served locally with its own Redis.
#
#   bash scripts/redesign-fixture.sh DEST normal|stress|empty PORT     build DEST (must not exist) and serve http://127.0.0.1:PORT/panel/
#   bash scripts/redesign-fixture.sh DEST stop | start                 stop or start the server and Redis of DEST
#   bash scripts/redesign-fixture.sh DEST redis-down | redis-up        the "Redis down" state
#
# Redis listens on FX_REDIS_PORT, or PORT+1000 (unauthenticated, 127.0.0.1, no persistence). Sign-in: admin / redesign-pass-12345 (admin), viewer / redesign-pass-12345
# (operator), guest / redesign-pass-12345 (demo). Other states: NO_INDEX=1 leaves the search index unbuilt; OLD_SNAPSHOT=1 writes a snapshot as an older version did;
# SWITCHES=off leaves Block, Browser check and Rate limit off (the default is all three on).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="${1:?DEST}"; STATE="${2:?state}"; PORT="${3:-$(cat "$DEST/port" 2>/dev/null)}"
PHP_BIN="${GV_PHP:-php}"; RPORT="${FX_REDIS_PORT:-$((PORT + 1000))}"
PY="$HOME/.cache/bot-guard/venv-py311/bin/python"; [ -x "$PY" ] || PY=python3
redis_up() { redis-server --port "$RPORT" --bind 127.0.0.1 --save '' --appendonly no --daemonize yes --pidfile "$DEST/redis.pid" --dir "$DEST" >/dev/null; sleep 0.3; decisions; }
redis_down() { redis-cli -p "$RPORT" shutdown nosave 2>/dev/null; true; }
serve() {
	PHP_CLI_SERVER_WORKERS=4 setsid "$PHP_BIN" -d upload_max_filesize=32M -d post_max_size=32M -d log_errors=1 -d error_log= -d display_errors=0 -d error_reporting=-1 -S "127.0.0.1:$PORT" -t "$DEST/bg" >>"$DEST/php.log" 2>&1 </dev/null &
	echo $! > "$DEST/php.pid"
}
decisions() {                       # temporary decisions live in Redis only
	[ -f "$DEST/decisions" ] && redis-cli -p "$RPORT" < "$DEST/decisions" >/dev/null
	true
}
case "$STATE" in
	stop) kill -- "-$(cat "$DEST/php.pid")" 2>/dev/null; redis_down; exit 0 ;;
	start) redis_up; serve; exit 0 ;;
	redis-down) redis_down; exit 0 ;;
	redis-up) redis_up; exit 0 ;;
	normal|stress|empty) ;;
	*) echo "unknown state $STATE" >&2; exit 2 ;;
esac
[ -e "$DEST" ] && { echo "$DEST exists" >&2; exit 2; }
mkdir -p "$DEST/bg"; echo "$PORT" > "$DEST/port"
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$DEST/bg" node_modules/ || exit 2
cd "$DEST/bg" || exit 2
sed -i "s/'port'        => 6379/'port'        => $RPORT/; s/CHANGE_ME[A-Z_]*/redesign-fixture-secret-not-real-0123456789/" guard/config.php
printf 'admin\nredesign-pass-12345\nredesign-pass-12345\n' | "$PHP_BIN" panel/setpass.php >/dev/null 2>&1
export FX_STATE="$STATE" FX_ROOT="$ROOT"
"$PHP_BIN" <<'PHP' || { echo "ERROR: could not create users, rules and lists" >&2; exit 2; }
<?php
define('GP_BOOT', 1); define('GV_BOOT', 1); define('GV_NO_AUTORUN', 1);
foreach (array('config_io','auth','acl','demo','data','jobs','update','replay','filters','ui','reasons','overrides','live','dash','health','geo','rules','iplists','feeds') as $f) { require_once getcwd() . "/panel/$f.php"; }
$state = getenv('FX_STATE'); $stress = $state === 'stress'; $pw = 'redesign-pass-12345'; $bad = array();
foreach (array('viewer' => 'operator', 'guest' => 'demo') as $u => $r) { $x = gp_users_create('admin', $u, $r, $pw); if (!$x[0]) { $bad[] = "user $u"; } }
if ($stress) {      // 25 users in all; the stored hash is reused, so this does not take a minute of hashing
	$p = gp_users_path(); $d = json_decode(file_get_contents($p), true); $k = array_key_last($d['users']);
	for ($i = 1; $i <= 22; $i++) { $c = $d['users'][$k]; $c['username'] = 'user-with-a-rather-long-name-' . $i; $c['role'] = $i % 3 ? 'operator' : 'demo'; $c['enabled'] = $i % 5 !== 0; $d['users'][] = $c; }
	file_put_contents($p, json_encode($d));
}
if ($state === 'empty') { foreach ($bad as $b) { fwrite(STDERR, "$b\n"); } exit($bad ? 1 : 0); }
$mk = function ($id, $name, $action, $mode, $pri, array $o) { $r = gp_rule_blank(); $r['ua'] = null; $r['created_by'] = 'admin'; $r['created_at'] = $r['updated_at'] = time() - 86400 * 9; return array_merge($r, array('id' => $id, 'name' => $name, 'action' => $action, 'mode' => $mode, 'priority' => $pri), $o); };
$ua = function (array $v) { return array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => $v)); };
$path = function (array $v) { return array('path' => array('op' => 'include', 'type' => 'prefix', 'values' => $v)); };
$rs = array(
	$mk('r-scripts', 'Scripted clients', 'block', 'enforce', 10, $ua(array('curl', 'python-requests', 'Go-http-client'))),
	$mk('r-headless', 'Headless browsers', 'captcha', 'enforce', 20, $ua(array('HeadlessChrome', 'PhantomJS'))),
	$mk('r-login', 'WordPress probes', 'block', 'enforce', 30, $path(array('/wp-login', '/xmlrpc.php'))),
	$mk('r-old-chrome', 'Old Chrome on mobile A', 'challenge', 'monitor', 40, $ua(array('Android 10; K')) + array('asn' => array('op' => 'include', 'type' => 'number', 'values' => array('64496')))),
	$mk('r-price', 'Checkout from mobile B', 'block', 'enforce', 50, $path(array('/index.php')) + array('asn' => array('op' => 'include', 'type' => 'number', 'values' => array('64497')), 'note' => 'Added during the price scraping of last week')),
	$mk('r-feed-hog', 'Product feed', 'challenge', 'monitor', 60, $path(array('/feed/'))),
	$mk('r-hosting', 'Hosting networks', 'challenge', 'monitor', 70, array('asn' => array('op' => 'include', 'type' => 'number', 'values' => array('64499', '64500')))),
	$mk('r-api', 'API without a browser', 'log', 'monitor', 80, $path(array('/api/'))));
for ($i = 1; $i <= ($stress ? 50 : 6); $i++) { $rs[] = $mk('r-x' . $i, 'Quiet rule ' . $i, $i % 2 ? 'challenge' : 'block', $i % 3 ? 'monitor' : 'enforce', 100 + $i, $ua(array('never-seen-agent-' . $i)) + array('enabled' => $i % 4 !== 0)); }
if ($stress) {
	$rs[] = $mk('r-long-name', substr(str_repeat('AVeryLongRuleNameWithoutSpaces', 4), 0, 80), 'block', 'enforce', 90, $ua(array_map(function ($i) { return 'agent-value-number-' . $i . '-with-a-long-tail'; }, range(1, 40))) + array('note' => str_repeat('A long note. ', 22)));
	$rs[] = $mk('r-persian', 'قانون آزمایشی برای rule test 😀', 'challenge', 'monitor', 91, $path(array('/محصول/')));
}
$w = gp_rules_write($rs); if (!$w[0]) { $bad[] = 'rules ' . json_encode($w[1]); }
$save = function ($name, $type, $mode, $text, $on = '1') use (&$bad) { $l = gp_iplists_save(array('name' => $name, 'type' => $type, 'mode' => $mode, 'enabled' => $on, 'text' => $text), null, 'admin', '192.0.2.10'); if (!$l['ok']) { $bad[] = "list $name " . $l['msg'] . json_encode($l['errors']); } };
$save('Hosting ranges', 'block', 'enforce', "203.0.113.0/27  # hoster X\n203.0.113.32/28\n");
$save('Cloud ranges', 'block', 'monitor', "198.51.100.0/24\n");
$save('Payment gateways', 'allow', 'enforce', "192.0.2.200/29  # gateway\n");
$save('Office', 'allow', 'enforce', "192.0.2.10\n");
$save('Partners', 'allow', 'monitor', "192.0.2.96/28\n");
if ($stress) {
	$t = ''; for ($i = 0; $i < 50000; $i++) { $t .= '198.19.' . ($i >> 8) . '.' . ($i & 255) . "\n"; }
	$save('Fifty thousand entries', 'block', 'monitor', $t);
	for ($i = 1; $i <= 18; $i++) { $save('List ' . $i . ' with a long descriptive name', $i % 2 ? 'block' : 'allow', $i % 3 ? 'monitor' : 'enforce', '198.19.250.' . ($i * 8) . "/29\n", $i % 5 ? '1' : ''); }
	$save('فهرست فارسی', 'block', 'monitor', "2001:db8:85a3:8d3:1319:8a2e:370:7348/128\n");
}
// compiled GeoIP tables for the fixture's networks (the shape scripts/geo-fixture.php writes), and an install with every switch on
require_once getenv('FX_ROOT') . '/scripts/geo-fixture.php';
$net = array(array('192.0.2.0/25', 'US', 64501), array('192.0.2.128/25', 'IR', 64498), array('198.18.0.0-198.18.7.76', 'IR', 64496), array('198.18.7.77/32', 'IR', 64497), array('198.18.7.78-198.18.31.255', 'IR', 64496), array('198.18.32.0/19', 'IR', 64497), array('198.18.64.0/18', 'IR', 64498),
	array('198.18.128.0/17', 'TR', 64502), array('198.51.100.0/24', 'US', 64500), array('203.0.113.0/24', 'DE', 64499));
$cc = $as = array(); foreach ($net as $n) { $r = strpos($n[0], '-') ? array_map('ip2long', explode('-', $n[0])) : gf_cidr4($n[0]); $cc[] = array($r[0], $r[1], $n[1]); $as[] = array($r[0], $r[1], $n[2]); }
@mkdir(getcwd() . '/geo'); file_put_contents(getcwd() . '/geo/country.bin', gf_pack(1, $cc, array(), time() - 86400 * 40)); file_put_contents(getcwd() . '/geo/asn.bin', gf_pack(2, $as, array(), time() - 86400 * 40));
// The three switches, as flat dotted keys: the guard reads only those (a nested "enforce" object is an unknown key it drops in silence).
$on = getenv('SWITCHES') !== 'off';
file_put_contents(getcwd() . '/guard/config.local.json', json_encode(array('enforce.block' => $on, 'enforce.challenge' => $on, 'enforce.ratelimit' => $on)));
// The fixture must load what it wrote: a key the guard ignores would silently test the wrong state.
$loaded = gv_cfg_load();
foreach (array('block', 'challenge', 'ratelimit') as $k) { if (!empty($loaded['enforce'][$k]) !== $on) { $bad[] = "enforce.$k is not " . ($on ? 'on' : 'off') . ' after loading'; } }
foreach ($bad as $b) { fwrite(STDERR, "$b\n"); }
exit($bad ? 1 : 0);
PHP
chmod 640 guard/config.php; [ ! -f guard/config.local.json ] || chmod 640 guard/config.local.json; chmod +x scripts/*.sh
mkdir -p logs geo
if [ "$STATE" != empty ]; then
	python3 "$ROOT/scripts/redesign-fixture.py" logs --state "$STATE" --out logs
	python3 "$ROOT/scripts/redesign-fixture.py" meta --state "$STATE" --root .
	python3 - "$STATE" > "$DEST/decisions" <<'PY'
import random, sys
r = random.Random(4); n = 40 if sys.argv[1] == 'stress' else 6
print('SET gv:deny:203.0.113.12 1 EX 3000\nSET gv:chal:198.51.100.7 c EX 9000\nSET gv:allow:192.0.2.77 1 EX 80000')
for i in range(n - 3):
    who = '2001:db8:85a3:8d3:1319:8a2e:370:%x' % (0x7000 + i) if i % 7 == 6 else '%016x' % r.getrandbits(64) if i % 3 == 0 else '198.18.%d.%d' % (r.randint(0, 40), r.randint(1, 250))
    print('SET gv:%s:%s %s EX %d' % (r.choice(['deny', 'chal', 'allow']), who, '1', r.randint(200, 600000)))
PY
fi
redis_up
GV_PHP="$PHP_BIN" "$PY" analyzer/snapshot.py >"$DEST/snapshot.log" 2>&1 || cat "$DEST/snapshot.log" >&2
if [ "$STATE" != empty ]; then
	python3 "$ROOT/scripts/redesign-fixture.py" models --root .
	[ -n "${NO_INDEX:-}" ] || "$PHP_BIN" scripts/logindex.php backfill --throttle=100 --max-rows-per-second=0 >"$DEST/index.log" 2>&1
fi
if [ -n "${OLD_SNAPSHOT:-}" ]; then python3 -c 'import json;p="analyzer/snapshot.json";s=json.load(open(p));json.dump({k:s[k] for k in ("generated_at","traffic","decisions") if k in s},open(p,"w"))'; fi
serve
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/panel/index.php" && break; sleep 0.1; done
echo "ready: http://127.0.0.1:$PORT/panel/ ($STATE)"
