#!/usr/bin/env bash
# gv_confirm_customer() (guard/confirm.php) end to end, the way a shop uses it: the guard loaded by auto_prepend_file in front of a
# small stand-in shop whose payment callback verifies with "the gateway" (a file only the server can write) before it calls the line of
# docs/16-ORDER-CONFIRMATION.md.
#
#   bash scripts/confirm-selftest.sh
#
# Checks: no request, parameter, header, cookie or URL produces a mark (the success page and a faked callback included); the browser
# return (GET with the token cookie, cross-site POST without it) marks that visitor; a gateway's own call, a crawler and an address
# that is not logged mark nobody; one line per request; the response is the same with and without the call; nothing is printed when the
# log cannot be written; guard.off leaves no trace; a marked visitor is still blocked by a rule. The panel's reader (panel/confirm.php)
# and the analyzer's (analyzer/confirm.py) then read the very same log.
# Needs: php (8.0+), python3, curl, redis-server, redis-cli. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${CONFIRM_E2E_PORT:-${GV_TEST_PORT:-8143}}"
RPORT="${CONFIRM_E2E_REDIS_PORT:-$((${GV_TEST_PORT:-6385} + 10))}"
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36'
UA2='Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36'
SECRET='confirm-e2e-secret'

for need in "$PHP_BIN" python3 curl redis-server redis-cli tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
WORK="$(mktemp -d)"
PIDS=()
cleanup() { for p in "${PIDS[@]:-}"; do [ -n "$p" ] && kill "$p" 2>/dev/null; done; rm -rf "$WORK"; }
trap cleanup EXIT
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/tree" || { echo "ERROR: could not copy the tree" >&2; exit 2; }
TREE="$WORK/tree"
mkdir -p "$WORK/logs" "$WORK/bank" "$WORK/shop"

# cfg '<php statements on $c>' -> the config every following request reads.
cfg() {
	cat > "$WORK/config.php" <<CFG
<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }
\$c = require '$TREE/scripts/config.dev.php';
\$c['secret'] = '$SECRET';
\$c['redis']['port'] = $RPORT; \$c['redis']['timeout'] = 0.5;
\$c['log_dir'] = '$WORK/logs';
\$c['holdout_pct'] = 0;
\$c['enforce'] = array('block' => true, 'challenge' => false, 'ratelimit' => false);
\$c['challenge']['observe_tokens'] = true;
\$c['limits'] = array_merge(\$c['limits'], array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000));
\$c['cdn_ranges'] = array('127.0.0.1/32');
$1
return \$c;
CFG
}
write_rules() {   # rules as JSON objects
	printf '{"rules":[%s]}' "$(IFS=,; echo "$*")" > "$WORK/rules.json"
	"$PHP_BIN" -r 'define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); require $argv[1]."/guard/guard.php";
		file_put_contents($argv[2], gv_rules_cache_source(gv_rules_read($argv[3])));' "$TREE" "$WORK/rules.cache.php" "$WORK/rules.json"
}

# The shop. The callback asks "the gateway" (the bank directory) and only then marks the customer; the success page never does.
cat > "$WORK/shop/index.php" <<'PHP'
<?php
$work = getenv('SHOP_WORK');
$route = (string)($_GET['route'] ?? '');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
if ($route === 'payment/mygw/callback') {
	$ref = preg_replace('/[^a-z0-9]/i', '', (string)($_GET['authority'] ?? ($_POST['authority'] ?? '')));
	$paid = $ref !== '' && is_file("$work/bank/$ref.paid");     // the server-side verification; the request's own words count for nothing
	if ($paid) {
		@rename("$work/bank/$ref.paid", "$work/bank/$ref.used");     // only the first time
		if (!is_file("$work/nocall")) {
			if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }
			if (isset($_GET['again'])) { gv_confirm_customer(); gv_confirm_customer(); }
		}
	}
	echo $paid ? "verified\n" : "failed\n";
	return;
}
if ($route === 'noisy') {                       // a shop whose own error handler prints every warning, suppressed or not
	set_error_handler(function ($n, $m) { echo "WARNING: $m\n"; return true; });
	gv_confirm_customer();
	echo "done\n";
	return;
}
echo "<!doctype html><title>Shop</title>", ($route === 'checkout/success' ? "Your order has been placed!" : "Page"), "\n";
PHP

redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
cfg ''
write_rules
SHOP_WORK="$WORK" GV_RULES="$WORK/rules.json" GV_CONFIG="$WORK/config.php" "$PHP_BIN" -d opcache.enable=0 -d display_errors=1 -d error_reporting=32767 \
	-d "auto_prepend_file=$TREE/prepend.php" -S "127.0.0.1:$PORT" -t "$WORK/shop" >"$WORK/php.log" 2>&1 &
PIDS+=($!)
up=0
for _ in $(seq 1 50); do if curl -s -o /dev/null -A probe "http://127.0.0.1:$PORT/up" 2>/dev/null && redis-cli -p "$RPORT" ping >/dev/null 2>&1; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test server or Redis did not start (ports $PORT, $RPORT)"; exit 2; }

PASS=0; FAIL=0
ok() { if [ "$2" = "1" ]; then PASS=$((PASS + 1)); echo "PASS  $1"; else FAIL=$((FAIL + 1)); echo "FAIL  $1"; fi; }
eq() { if [ "$2" = "$3" ]; then ok "$1" 1; else ok "$1 (got '$2', want '$3')" 0; fi; }
yes() { if "$@"; then echo 1; else echo 0; fi; }

# browser UA PATH [curl args]: a browser's page load -> $WORK/h, $WORK/b, prints the status.
browser() {
	local ua="$1" path="$2"; shift 2
	curl -s -D "$WORK/h" -o "$WORK/b" -w '%{http_code}' -H "User-Agent: $ua" -H 'Accept: text/html,application/xhtml+xml' \
		-H 'Accept-Language: en-US,en;q=0.9' -H 'Sec-Fetch-Mode: navigate' "$@" "http://127.0.0.1:$PORT$path"
}
# server PATH [curl args]: a gateway calling from its own server.
server() {
	local path="$1"; shift
	curl -s -D "$WORK/h" -o "$WORK/b" -w '%{http_code}' -A 'PayGateway-IPN/1.0' "$@" "http://127.0.0.1:$PORT$path"
}
cookie() { grep -i '^set-cookie: _gv=' "$WORK/h" | head -1 | sed -E 's/^[Ss]et-[Cc]ookie: _gv=([^;]*).*/\1/' | tr -d '\r'; }
pay() { : > "$WORK/bank/$1.paid"; }
reset() { rm -f "$WORK"/logs/guard-*; }
# marks FIELD: that field of every mark in the log, one line each ("-" when the line has no such key).
marks() {
	python3 -I - "$WORK/logs" "$1" <<'PY'
import glob, json, sys
for f in sorted(glob.glob(sys.argv[1] + '/guard-*.jsonl')):
    for line in open(f, encoding='utf-8'):
        r = json.loads(line)
        if r.get('paid') == 1:
            print(r.get(sys.argv[2], '-'))
PY
}
nmarks() { marks who | wc -l | tr -d ' '; }
# decision Q-CONTAINS FIELD: that field of the last decision row whose query contains the text.
decision() {
	python3 -I - "$WORK/logs" "$1" "$2" <<'PY'
import glob, json, sys
val = ''
for f in sorted(glob.glob(sys.argv[1] + '/guard-*.jsonl')):
    for line in open(f, encoding='utf-8'):
        r = json.loads(line)
        if 'act' in r and sys.argv[2] in r.get('q', ''):
            val = r.get(sys.argv[3], '')
print(val)
PY
}

echo "== A. nothing a client can send makes a mark"
browser "$UA" '/index.php?route=common/home' >/dev/null
CK="$(cookie)"
ok "A0 the visitor holds a token" "$(yes test -n "$CK")"
eq "A1 the success page opened directly: 200" "$(browser "$UA" '/index.php?route=checkout/success' -H "Cookie: _gv=$CK")" 200
browser "$UA" '/index.php?route=checkout/success&paid=1&gv_confirm_customer=1&status=OK&confirmed=1' -H "Cookie: _gv=$CK; paid=1; gv_paid=1; gv_confirm_customer=1" \
	-H 'X-GV-Paid: 1' -H 'X-Confirm-Customer: 1' -H 'Gv-Confirm-Customer: 1' >/dev/null
browser "$UA" '/index.php?route=payment/mygw/callback&status=OK&authority=A0000FAKE&paid=1' -H "Cookie: _gv=$CK" >/dev/null
eq "A2 a faked gateway return is refused by the shop" "$(cat "$WORK/b")" "failed"
server '/index.php?route=payment/mygw/callback&authority=A0001FAKE&status=OK' --data 'payment_status=Completed' >/dev/null
browser 'Mozilla/5.0 "paid":1,"o":1,"who":"browser"' '/index.php?route=checkout/success&x={"o":1,"paid":1,"who":"browser","ip":"127.0.0.1"}' -g >/dev/null
printf -v INJ '/index.php?route=checkout/success&q=%%0A%%7B%%22o%%22:1,%%22paid%%22:1,%%22ts%%22:1,%%22who%%22:%%22browser%%22%%7D%%0A'
browser "$UA" "$INJ" >/dev/null
eq "A3 parameters, headers, cookies, a User-Agent and a URL that spell the line out: no mark" "$(nmarks)" 0

echo "== B. the customer's browser comes back from the gateway (GET, the token cookie travels)"
reset; browser "$UA" '/index.php?route=checkout/checkout' -H "Cookie: _gv=$CK" >/dev/null
DEV="$(decision 'checkout/checkout' dev)"
ok "B0 the visitor has a device id" "$(yes test -n "$DEV")"
pay r1
browser "$UA" '/index.php?route=payment/mygw/callback&authority=r1' -H "Cookie: _gv=$CK" >/dev/null
eq "B1 the shop verified the payment" "$(cat "$WORK/b")" "verified"
eq "B2 one mark, of the visitor's own browser" "$(nmarks)/$(marks who)" "1/browser"
eq "B3 ...with that visitor's device id, address and User-Agent" "$(marks dev)|$(marks ip)|$(marks ua)" "$DEV|127.0.0.1|$UA"
eq "B4 ...naming the request it was made in (of), never rid, and marked as no decision row (o)" "$(marks of)/$(marks rid)/$(marks o)" "$(decision 'payment/mygw' rid)/-/1"
browser "$UA" '/index.php?route=payment/mygw/callback&authority=r1' -H "Cookie: _gv=$CK" >/dev/null
eq "B5 the same address again (a replay) is not verified twice, so there is no second mark" "$(cat "$WORK/b")/$(nmarks)" "failed/1"
reset; pay r2
browser "$UA" '/index.php?route=payment/mygw/callback&authority=r2&again=1' -H "Cookie: _gv=$CK" >/dev/null
eq "B6 three calls in one request: one line" "$(nmarks)" 1

echo "== C. a cross-site POST return (no cookie), a gateway's server, a crawler"
reset; pay r3
browser "$UA2" '/index.php?route=payment/mygw/callback' --data 'authority=r3' -H 'Origin: https://gateway.example' -H 'Sec-Fetch-Site: cross-site' >/dev/null
eq "C1 the browser posts back without the cookie: still that browser, no device id" "$(marks who)|$(marks dev)|$(marks ua)" "browser||$UA2"
reset; pay r4
server '/index.php?route=payment/mygw/callback' --data 'authority=r4' >/dev/null
eq "C2 the gateway calls from its own server: verified, marked as a server" "$(cat "$WORK/b")/$(marks who)" "verified/server"
eq "C3 ...and no address, User-Agent or device id is written: the gateway is never a customer" "$(marks ip)$(marks ua)$(marks uah)$(marks dev)" "----"
reset; pay r5
curl -s -o /dev/null -A 'Mozilla/4.0 (compatible; Gateway)' -H 'Accept: text/html, */*' "http://127.0.0.1:$PORT/index.php?route=payment/mygw/callback&authority=r5"
eq "C4 a server that calls itself Mozilla but reads no language is a server too" "$(marks who)" "server"
reset; pay r6
browser 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' '/index.php?route=payment/mygw/callback&authority=r6' >/dev/null
eq "C5 a request under a crawler's name never marks a visitor (the guard does not look for crawlers on an exempt callback)" "$(marks who)/$(marks ip)" "server/-"

echo "== D. the call changes nothing and is never seen"
reset; pay d1
browser "$UA" '/index.php?route=payment/mygw/callback&authority=d1' -H "Cookie: _gv=$CK" >/dev/null
grep -viE '^date:' "$WORK/h" > "$WORK/h.call"; cp "$WORK/b" "$WORK/b.call"
touch "$WORK/nocall"; pay d1
browser "$UA" '/index.php?route=payment/mygw/callback&authority=d1' -H "Cookie: _gv=$CK" >/dev/null
rm -f "$WORK/nocall"
grep -viE '^date:' "$WORK/h" > "$WORK/h.nocall"
ok "D1 the response with the call is byte for byte the response without it" "$(yes cmp -s "$WORK/b.call" "$WORK/b")"
ok "D2 ...and so are its headers" "$(yes cmp -s "$WORK/h.call" "$WORK/h.nocall")"
reset; cfg "\$c['capture_outcomes'] = false;"       # the outcome line at shutdown is older than this function and not under test
mkdir "$WORK/logs/guard-$(date +%Y%m%d).jsonl"      # the log cannot be written
eq "D3 the log cannot be written and the shop prints every warning: 200" "$(browser "$UA" '/index.php?route=noisy' -H "Cookie: _gv=$CK")" 200
eq "D4 ...and the page holds only what the shop printed" "$(cat "$WORK/b")" "done"
rmdir "$WORK/logs/guard-$(date +%Y%m%d).jsonl"; cfg ''
reset; cfg "\$c['log_skip_ips'] = array('127.0.0.1');"; pay d5
browser "$UA" '/index.php?route=payment/mygw/callback&authority=d5' >/dev/null
eq "D5 an address that is not logged (the operator's own) leaves no mark" "$(cat "$WORK/b")/$(nmarks)" "verified/0"
cfg ''

echo "== E. guard off"
reset; touch "$TREE/guard.off"; pay e1
eq "E1 guard.off: the shop's line is skipped (function_exists), the page works" "$(browser "$UA" '/index.php?route=payment/mygw/callback&authority=e1')/$(cat "$WORK/b")" "200/verified"
ok "E2 ...and nothing is logged" "$(yes test -z "$(ls "$WORK/logs")")"
rm -f "$TREE/guard.off"
ok "E3 on the command line (a cron job of the shop) the call does nothing and says nothing" "$(yes test -z "$("$PHP_BIN" -d error_reporting=32767 -r '
	define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); require $argv[1] . "/guard/guard.php"; gv_confirm_customer();' "$TREE" 2>&1)")"

echo "== F. a confirmed customer gets no bypass"
reset
write_rules '{"id":"r-chrome","name":"r-chrome","enabled":true,"mode":"enforce","action":"block","priority":100,"skip_verified_bots":true,"ua":{"op":"include","type":"contains","values":["Android 14"]},"path":null,"expires_at":0,"pow_bits":0,"note":"","created_by":"","created_at":0,"updated_at":0}'
pay f1
eq "F1 a rule blocks this browser before the payment" "$(browser "$UA2" '/index.php?route=common/home&n=before')" 403
write_rules; browser "$UA2" '/index.php?route=payment/mygw/callback&authority=f1' >/dev/null
write_rules '{"id":"r-chrome","name":"r-chrome","enabled":true,"mode":"enforce","action":"block","priority":100,"skip_verified_bots":true,"ua":{"op":"include","type":"contains","values":["Android 14"]},"path":null,"expires_at":0,"pow_bits":0,"note":"","created_by":"","created_at":0,"updated_at":0}'
eq "F2 ...the payment is marked" "$(marks who)" "browser"
eq "F3 ...and the rule blocks it after the mark exactly as before" "$(browser "$UA2" '/index.php?route=common/home&n=after')" 403

echo "== G. the panel and the analyzer read the same log"
write_rules; reset; pay g1; pay g2
browser "$UA" '/index.php?route=checkout/checkout&v=buyer' -H "Cookie: _gv=$CK" >/dev/null
browser "$UA" '/index.php?route=payment/mygw/callback&authority=g1' -H "Cookie: _gv=$CK" >/dev/null
server '/index.php?route=payment/mygw/callback' --data 'authority=g2' >/dev/null
browser "$UA2" '/index.php?route=checkout/success&v=faker' >/dev/null
printf '%s\n' "<?php
define('GP_BOOT', 1); define('GV_BOOT', 1); define('GV_NO_AUTORUN', 1);
require '$TREE/guard/guard.php'; require '$TREE/panel/confirm.php';
function gp_log_dir() { return '$WORK/logs'; }
function gp_derived_read(\$n) { return null; }
function gp_derived_write(\$n, array \$d) { return true; }
\$m = gp_marks(); \$set = gp_marks_set(\$m['marks']); \$out = array('n' => count(\$m['marks']), 'who' => array());
foreach (file('$WORK/logs/guard-' . date('Ymd') . '.jsonl') as \$l) {
	\$r = json_decode(\$l, true);
	if (isset(\$r['act']) && preg_match('/v=(buyer|faker)/', \$r['q'], \$v)) { \$out['who'][\$v[1]] = gp_marks_any(\$set, array(\$r)); }
}
ksort(\$out['who']); echo json_encode(\$out);" > "$WORK/panel-read.php"
eq "G1 the panel: two marks, the buyer is a confirmed customer, the success-page visitor is not" "$("$PHP_BIN" "$WORK/panel-read.php")" \
	'{"n":2,"who":{"buyer":true,"faker":false}}'
eq "G2 the analyzer: the same" "$(cd "$TREE" && python3 - "$WORK/logs" <<'PY'
import glob, json, sys
from analyzer import confirm, logs
marks = confirm.Marks(confirm.read_marks(sys.argv[1], 2))
rows = [json.loads(l) for f in glob.glob(sys.argv[1] + '/guard-*.jsonl') for l in open(f)]
rows = [r for r in rows if 'act' in r]
for r in rows:
    marks.add_row(r)
marks.finish()
who = dict((r['q'].split('v=')[1], marks.confirmed([r])) for r in rows if 'v=' in r['q'])
print(marks.connected, marks.counts['browser'], marks.counts['server'], sorted(who.items()))
PY
)" "True 1 1 [('buyer', True), ('faker', False)]"

echo
echo "PASS $PASS  FAIL $FAIL"
[ "$FAIL" = 0 ]
