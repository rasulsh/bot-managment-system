#!/usr/bin/env bash
# Observe tokens (challenge.observe_tokens) and the challenge share (challenge.pct) end to end, through the real request flow.
#
#   bash scripts/observe-e2e.sh
#
# A throw-away PHP built-in server with the guard prepended (scripts/dev-router.php), a private Redis, a temporary rules file and a
# config rewritten between the phases (OPcache off, so every request reads it). Checks: nothing changes with the settings at their
# defaults; the cookie, its attributes and the cache headers of the response that sets it; who never gets one (POST, HEAD, XHR,
# fetch, JSON, exempt path, static file, verified crawler, link preview); the next requests carry tok o, a device id and the
# per-device counters; an observe token never passes an enforced rule, a temporary challenge override or the global challenge;
# solving a real challenge keeps the device id; the share: 0 %, 100 %, a stable 50 %, rules and overrides unaffected, and Replay
# (analyzer/replay.py row_served with analyzer/decision.py) agreeing with what the guard served, row by row.
# Needs: php (8.0+), python3, curl, redis-server, redis-cli. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-2}"
PORT="${OBSERVE_E2E_PORT:-${GV_TEST_PORT:-8141}}"
RPORT="${OBSERVE_E2E_REDIS_PORT:-$((${GV_TEST_PORT:-6384} + 10))}"
WORK="$(mktemp -d)"
UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36'
GBOT='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
SECRET='observe-e2e-secret'

for need in "$PHP_BIN" python3 curl redis-server redis-cli; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
PIDS=()
cleanup() { for p in "${PIDS[@]:-}"; do [ -n "$p" ] && kill "$p" 2>/dev/null; done; rm -rf "$WORK"; }
trap cleanup EXIT
R() { redis-cli -p "$RPORT" "$@"; }

# cfg '<php statements on $c>' -> the config every following request reads.
cfg() {
	cat > "$WORK/config.php" <<CFG
<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }
\$c = require '$ROOT/scripts/config.dev.php';
\$c['secret'] = '$SECRET';
\$c['redis']['port'] = $RPORT; \$c['redis']['timeout'] = 0.5;
\$c['log_dir'] = '$WORK/logs';
\$c['holdout_pct'] = 0;
\$c['capture_outcomes'] = false;
\$c['enforce'] = array('block' => false, 'challenge' => false, 'ratelimit' => false);
\$c['limits'] = array_merge(\$c['limits'], array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000));
\$c['cdn_ranges'] = array('127.0.0.1/32');
$1
return \$c;
CFG
}
write_rules() {   # rules as JSON objects
	printf '{"rules":[%s]}' "$(IFS=,; echo "$*")" > "$WORK/rules.json"
	"$PHP_BIN" -r 'define("GV_BOOT", 1); define("GV_NO_AUTORUN", 1); require $argv[1]."/guard/guard.php";
		file_put_contents($argv[2], gv_rules_cache_source(gv_rules_read($argv[3])));' "$ROOT" "$WORK/rules.cache.php" "$WORK/rules.json"
}
rule() {   # id action ua-token
	printf '{"id":"%s","name":"%s","enabled":true,"mode":"enforce","action":"%s","priority":100,"skip_verified_bots":true,"ua":{"op":"include","type":"contains","values":["%s"]},"path":null,"expires_at":0,"pow_bits":0,"note":"","created_by":"","created_at":0,"updated_at":0}' "$1" "$1" "$2" "$3"
}

mkdir -p "$WORK/logs"
redis-server --port "$RPORT" --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
cfg ''
write_rules
sleep 0.3
GV_RULES="$WORK/rules.json" GV_DEV_CONFIG="$WORK/config.php" "$PHP_BIN" -d opcache.enable=0 -S "127.0.0.1:$PORT" "$ROOT/scripts/dev-router.php" >"$WORK/php.log" 2>&1 &
PIDS+=($!)
up=0
for _ in $(seq 1 50); do if curl -s -o /dev/null "http://127.0.0.1:$PORT/t/404" 2>/dev/null; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test server did not start on port $PORT"; exit 2; }
rup=0
for _ in $(seq 1 30); do if R ping >/dev/null 2>&1; then rup=1; break; fi; sleep 0.1; done
[ "$rup" = 1 ] || { echo "ERROR: the test Redis did not start on port $RPORT"; exit 2; }

PASS=0; FAIL=0
ok() { if [ "$2" = "1" ]; then PASS=$((PASS + 1)); echo "PASS  $1"; else FAIL=$((FAIL + 1)); echo "FAIL  $1"; fi; }
eq() { if [ "$2" = "$3" ]; then ok "$1" 1; else ok "$1 (got '$2', want '$3')" 0; fi; }
yes() { if "$@"; then echo 1; else echo 0; fi; }

# req UA PATH [curl args] -> writes $WORK/h (headers) and $WORK/b (body), prints the status. Browser-like headers: score 0.
# ACCEPT / SFM override the Accept and Sec-Fetch-Mode headers.
req() {
	local ua="$1" path="$2"; shift 2
	curl -s -D "$WORK/h" -o "$WORK/b" -w '%{http_code}' -H "User-Agent: $ua" -H "Accept: ${ACCEPT:-text/html,application/xhtml+xml}" \
		-H 'Accept-Language: en-US,en;q=0.9' -H "Sec-Fetch-Mode: ${SFM:-navigate}" -H 'Sec-Fetch-Site: none' "$@" "http://127.0.0.1:$PORT$path"
}
setck() { grep -i '^set-cookie: _gv=' "$WORK/h" | head -1 | tr -d '\r'; }
ckval() { setck | sed -E 's/^[Ss]et-[Cc]ookie: _gv=([^;]*).*/\1/'; }
hdr() { grep -i "^$1:" "$WORK/h" | tail -1 | cut -d: -f2- | sed 's/^ //' | tr -d '\r'; }
# row Q-MARKER FIELD -> that field of the (last) log row whose query string is exactly Q-MARKER
row() {
	python3 -I - "$WORK/logs" "$1" "$2" <<'PY'
import glob, json, sys
val = ''
for f in sorted(glob.glob(sys.argv[1] + '/guard-*.jsonl')):
    for line in open(f, encoding='utf-8'):
        try:
            r = json.loads(line)
        except ValueError:
            continue
        if r.get('q') == 'q=' + sys.argv[2] and 'act' in r:
            v = r.get(sys.argv[3], '')
            val = json.dumps(v) if isinstance(v, (list, dict)) else str(v)
print(val)
PY
}

echo "== A. defaults (observe tokens off, challenge share 100 %): nothing changes"
eq "A1 a token-less page view in monitor mode: 200" "$(req "$UA" '/p?q=a1' )" 200
ok "A2 ...no cookie is set and no cache header is added" "$(yes test -z "$(setck)" -a -z "$(hdr X-LiteSpeed-Cache-Control)")"
eq "A3 ...Cache-Control is the application's own" "$(hdr Cache-Control)" "no-store"
OTOK=$("$PHP_BIN" -r 'define("GV_BOOT",1); define("GV_NO_AUTORUN",1); require $argv[1]."/guard/guard.php"; echo gv_tok_make($argv[2], "", "o");' "$ROOT" "$SECRET")
req "$UA" '/p?q=a4' -H "Cookie: _gv=$OTOK" >/dev/null
eq "A4 an observe cookie with the setting off counts as no valid token, as in 2026.11.42 (tok b, no device id)" "$(row a4 tok)/$(row a4 dev)" "b/"

echo "== B. observe tokens on, monitor mode"
cfg "\$c['challenge']['observe_tokens'] = true;"
eq "B1 a token-less page view: 200, nothing else served" "$(req "$UA" '/p?q=b1')" 200
ok "B2 ...the body is the application's" "$(yes grep -q 'Bot Guard dev server' "$WORK/b")"
SC=$(setck); OV=$(ckval)
ok "B3 ...it sets _gv to a level-o token: dev.time.o.signature" "$(yes python3 -c 'import re,sys; sys.exit(0 if re.fullmatch(r"[0-9a-f]{24}\.[0-9]{10}\.o\.[0-9a-f]{64}", sys.argv[1]) else 1)' "$OV")"
ok "B4 ...HttpOnly, SameSite=Lax, Path=/, an expiry about token_ttl away, no Secure on plain http" "$(yes python3 -c '
import sys, time, email.utils
c = sys.argv[1]; low = c.lower()
parts = dict((p.split("=", 1)[0].strip().lower(), p.split("=", 1)[1].strip() if "=" in p else "") for p in c.split(";")[1:])
exp = email.utils.parsedate_to_datetime(parts.get("expires")).timestamp()
ok = "httponly" in parts and parts.get("samesite", "").lower() == "lax" and parts.get("path") == "/" and "secure" not in parts and abs(exp - time.time() - 604800) < 120 and int(parts.get("max-age", 0)) > 604000
sys.exit(0 if ok else 1)' "$SC")"
eq "B5 ...the application's stricter Cache-Control (no-store) is kept" "$(hdr Cache-Control)" 'no-store'
eq "B6 ...and the response is not cacheable by LiteSpeed" "$(hdr X-LiteSpeed-Cache-Control)" "no-cache"
req "$UA" '/t/nolength?q=b6b' >/dev/null
ok "B6b a page whose application sends no Cache-Control: the cookie response is private for every cache" "$(yes test -n "$(setck)" -a "$(hdr Cache-Control)" = 'private, no-cache="Set-Cookie"')"
eq "B7 ...the row has ot 1 and the token state the request came with (m)" "$(row b1 ot)/$(row b1 tok)" "1/m"
req "$UA" '/t/public?q=b8' >/dev/null
ok "B8 a page the application marks public (Cache-Control public + LiteSpeed public): the cookie response is made private again" "$(yes test -n "$(setck)" -a "$(hdr Cache-Control)" = 'private, no-cache="Set-Cookie"' -a "$(hdr X-LiteSpeed-Cache-Control)" = 'no-cache')"
req "$UA" '/t/public?q=b9' -H "Cookie: _gv=$OV" >/dev/null
ok "B9 ...the same page for a visitor who already holds the cookie keeps the application's caching headers (only the one response is touched)" "$(yes test -z "$(setck)" -a "$(hdr Cache-Control)" = 'public, max-age=600' -a "$(hdr X-LiteSpeed-Cache-Control)" = 'public,max-age=600')"
req "$UA" '/p?q=b10' -H 'X-Forwarded-Proto: https' >/dev/null
ok "B10 over https (a trusted proxy): the cookie is Secure, like a real token" "$(yes sh -c "printf '%s' '$(setck)' | grep -qi '; secure'")"
ODEV="${OV%%.*}"
for i in 1 2 3; do req "$UA" "/p?q=b11$i" -H "Cookie: _gv=$OV" >/dev/null; done
eq "B11 the next requests carry tok o and the device id" "$(row b113 tok)/$(row b113 dev)" "o/$ODEV"
eq "B12 ...no new cookie for a visitor that has one" "$(setck)" ""
eq "B13 ...the per-device counters run (rd / rdh / rdd: B9 and these 3 requests)" "$(row b113 cd)/$(row b113 cdh)/$(row b113 cdd)" "4/4/4"
eq "B14 ...in Redis under the device id" "$(R get "gv:rd:$ODEV" | tr -d '\r')/$(R get "gv:rdd:$ODEV" | tr -d '\r')" "4/4"
R set "gv:ml:$ODEV" 42 >/dev/null; R set "gv:clf:$ODEV" 17 >/dev/null; R set "gv:rep:$ODEV" 5 >/dev/null
req "$UA" '/p?q=b15' -H "Cookie: _gv=$OV" >/dev/null
eq "B15 ...and the ml / clf / reputation verdicts of the device are read" "$(row b15 ml)/$(row b15 clf)/$(row b15 rep)" "42/17/5"
ok "B16 ...the row is still a monitor-only check-page row (not 'would act', it is no real token)" "$(yes test "$(row b15 act)/$(row b15 sh)" = "challenge/1")"
# Who never gets one.
nock() { req "$@" >/dev/null; test -z "$(setck)"; }
ok "B20 no cookie on a POST" "$(yes nock "$UA" '/p?q=b20' -X POST -d x=1)"
ok "B21 no cookie on a HEAD" "$(yes nock "$UA" '/p?q=b21' -I)"
ok "B22 no cookie on an XHR (X-Requested-With)" "$(yes nock "$UA" '/p?q=b22' -H 'X-Requested-With: XMLHttpRequest')"
ok "B23 no cookie on fetch() (Sec-Fetch-Mode: cors)" "$(SFM=cors yes nock "$UA" '/p?q=b23')"
ok "B24 no cookie when Accept does not ask for HTML" "$(ACCEPT=application/json yes nock "$UA" '/p?q=b24')"
ok "B25 no cookie on an exempt path" "$(yes nock "$UA" '/exempt-me/x?q=b25')"
ok "B26 no cookie on a static file" "$(yes nock "$UA" '/catalog/view/theme/app.css?q=b26')"
R setex gv:botok:127.0.0.1 120 1 >/dev/null
ok "B27 no cookie for a verified crawler" "$(yes nock "$GBOT" '/p?q=b27')"
R del gv:botok:127.0.0.1 >/dev/null
ok "B28 no cookie for an unverified crawler claim" "$(yes nock "$GBOT" '/p?q=b28')"
ok "B29 no cookie for a link-preview fetcher" "$(yes nock 'TelegramBot (like TwitterBot)' '/p?q=b29')"
eq "B30 ...each of them was still decided and logged as before (exempt / allow_bot / allow_preview)" "$(row b25 act)/$(row b27 act)/$(row b29 act)" "exempt/allow_bot/allow_preview"

echo "== C. an observe token never passes a challenge"
write_rules "$(rule r-chl challenge ObsRuleUA)" "$(rule r-cap captcha ObsCapUA)"
eq "C1 an enforced challenge rule: the observe-token holder gets the challenge page" "$(req "$UA ObsRuleUA" '/p?q=c1' -H "Cookie: _gv=$OV")" 503
ok "C2 ...the real proof-of-work page" "$(yes grep -q "var N = '" "$WORK/b")"
NONCE=$(sed -n "s/.*var N = '\([0-9a-f.]*\)'.*/\1/p" "$WORK/b" | head -1)
eq "C3 an enforced CAPTCHA rule: the CAPTCHA page" "$(req "$UA ObsCapUA" '/p?q=c3' -H "Cookie: _gv=$OV")" 503
R setex gv:chal:127.0.0.1 120 1 >/dev/null
eq "C4 a temporary challenge override: the challenge page" "$(req "$UA" '/p?q=c4' -H "Cookie: _gv=$OV")" 503
R del gv:chal:127.0.0.1 >/dev/null
# Solve the rule's challenge while holding the observe token: the device id is kept.
POW=$("$PHP_BIN" "$ROOT/scripts/pow-solve.php" "$NONCE")
code=$(curl -s -D "$WORK/h" -o /dev/null -w '%{http_code}' -X POST -H "User-Agent: $UA ObsRuleUA" -H "X-GV: $NONCE" -H "X-GV-P: $POW" -H "Cookie: _gv=$OV" "http://127.0.0.1:$PORT/p?q=c5")
eq "C5 solving the real challenge: a token is issued (204)" "$code" 204
RV=$(ckval)
ok "C6 ...a real (level p) token that keeps the observe device id" "$(yes test "${RV%%.*}" = "$ODEV" -a "$(printf '%s' "$RV" | tr -cd '.' | wc -c | tr -d ' ')" = 2)"
eq "C7 ...the token_issued row carries that device id" "$(row c5 act)/$(row c5 dev)" "token_issued/$ODEV"
eq "C8 the rule no longer asks for it (a real token)" "$(req "$UA ObsRuleUA" '/p?q=c8' -H "Cookie: _gv=$RV")" 200
NONCE2=$(req "$UA ObsRuleUA" '/p?q=c9' >/dev/null; sed -n "s/.*var N = '\([0-9a-f.]*\)'.*/\1/p" "$WORK/b" | head -1)
code=$(curl -s -D "$WORK/h" -o /dev/null -w '%{http_code}' -X POST -H "User-Agent: $UA ObsRuleUA" -H "X-GV: $NONCE2" -H "X-GV-P: $("$PHP_BIN" "$ROOT/scripts/pow-solve.php" "$NONCE2")" "http://127.0.0.1:$PORT/p?q=c9b")
RV2=$(ckval)
ok "C9 without an observe token the device id still comes from the nonce" "$(yes test "$code" = 204 -a -n "$RV2" -a "${RV2%%.*}" != "$ODEV")"
write_rules
cfg "\$c['challenge']['observe_tokens'] = true; \$c['enforce']['challenge'] = true;"
eq "C10 the global challenge enforced (share 100 %): an observe-token holder is challenged" "$(req "$UA" '/p?q=c10' -H "Cookie: _gv=$OV")" 503
ok "C11 ...and gets no new observe token on the challenge page" "$(yes test -z "$(setck)")"
eq "C12 ...a real-token holder is not" "$(req "$UA" '/p?q=c12' -H "Cookie: _gv=$RV")" 200

echo "== D. the challenge share"
cfg "\$c['enforce']['challenge'] = true; \$c['challenge']['pct'] = 0;"
eq "D1 share 0 %: a token-less page view is let through" "$(req "$UA" '/p?q=d1')" 200
eq "D2 ...logged as a monitor-only challenge with SH_CANARY" "$(row d1 act)/$(row d1 sh)/$(row d1 rs)" 'challenge/1/["SH_CANARY"]'
write_rules "$(rule r-chl challenge ObsRuleUA)"
eq "D3 share 0 %: an enforced challenge rule still applies (100 %)" "$(req "$UA ObsRuleUA" '/p?q=d3')" 503
write_rules
R setex gv:chal:127.0.0.1 120 1 >/dev/null
eq "D4 share 0 %: a temporary challenge override still applies" "$(req "$UA" '/p?q=d4')" 503
R del gv:chal:127.0.0.1 >/dev/null
cfg "\$c['enforce']['challenge'] = true; \$c['challenge']['pct'] = 100;"
eq "D5 share 100 %: the challenge page, no SH_CANARY" "$(req "$UA" '/p?q=d5')/$(row d5 rs)" '503/[]'
cfg "\$c['enforce']['challenge'] = true; \$c['challenge']['pct'] = 50;"
same=1; nin=0; nout=0
for i in $(seq 1 40); do
	a=$(req "$UA probe-$i" "/p?q=s$i"); b=$(req "$UA probe-$i" "/p?q=t$i")
	[ "$a" = "$b" ] || same=0
	if [ "$a" = 503 ]; then nin=$((nin + 1)); elif [ "$a" = 200 ]; then nout=$((nout + 1)); fi
done
ok "D6 share 50 %: every visitor (address + User-Agent) gets the same answer twice (40 visitors)" "$same"
ok "D7 ...some are inside, some outside ($nin challenged, $nout let through)" "$(yes test "$nin" -ge 8 -a "$nout" -ge 8 -a $((nin + nout)) = 40)"
SHKEY=$("$PHP_BIN" -r 'define("GV_BOOT",1); define("GV_NO_AUTORUN",1); require $argv[1]."/guard/guard.php"; echo gv_share_key($argv[2]);' "$ROOT" "$SECRET")
# Observe tokens with a share: a visitor outside keeps a device id that is outside too.
cfg "\$c['enforce']['challenge'] = true; \$c['challenge']['pct'] = 50; \$c['challenge']['observe_tokens'] = true;"
flips=0; outs=0
for i in $(seq 1 40); do
	a=$(req "$UA probe-$i" "/p?q=u$i")
	if [ "$a" = 200 ]; then
		outs=$((outs + 1)); v=$(ckval)
		[ -n "$v" ] || flips=$((flips + 1))
		for k in 1 2; do [ "$(req "$UA probe-$i" "/p?q=w$i$k" -H "Cookie: _gv=$v")" = 200 ] || flips=$((flips + 1)); done
	fi
done
ok "D8 share 50 % + observe tokens: each visitor outside gets an observe token and stays outside with it ($outs visitors, $flips flips)" "$(yes test "$outs" -ge 8 -a "$flips" = 0)"
# Replay agrees with the guard on every row of phase D and E: what decision.served (with the share) says vs what the guard served.
python3 -I - "$ROOT" "$WORK/logs" "$SHKEY" <<'PY' > "$WORK/replay.txt"
import glob, json, sys
sys.path.insert(0, sys.argv[1])
from analyzer import replay
key = sys.argv[3]
bad = n = canary = 0
for f in glob.glob(sys.argv[2] + '/guard-*.jsonl'):
    for line in open(f, encoding='utf-8'):
        r = json.loads(line)
        q = r.get('q', '')[2:]
        if not q or q[0] not in 'stuw' or r.get('act') not in ('challenge', 'allow'):
            continue
        cfg = {'hard_block_score': 60, 'signals': {}, 'ml_weight': 0.4, 'clf_weight': 0.5,
               'enforce': {'block': False, 'challenge': True, 'ratelimit': False}, 'challenge_pct': 50, 'gate_post': False}
        got = replay.row_served(r, cfg, key)
        want = 'challenge' if (r['act'] == 'challenge' and int(r.get('sh') or 0) == 0) else 'allow'
        n += 1
        canary += 1 if 'SH_CANARY' in (r.get('rs') or []) else 0
        if got != want:
            bad += 1
            print('MISMATCH', q, r.get('act'), r.get('sh'), r.get('dev'), got, want)
print('rows %d mismatches %d canary %d' % (n, bad, canary))
PY
cat "$WORK/replay.txt" | tail -3
ok "D9 Replay (decision.served + the share key) agrees with what the guard served on every row of the 50 % phases" "$(yes grep -qE '^rows ([5-9][0-9]|[1-9][0-9]{2,}) mismatches 0 canary [1-9]' "$WORK/replay.txt")"

echo "== E. back to the defaults"
cfg ''
req "$UA" '/p?q=e1' -H "Cookie: _gv=$OV" >/dev/null
eq "E1 observe tokens switched off: an existing observe cookie is ignored at once (tok b, no device id, no counters)" "$(row e1 tok)/$(row e1 dev)/$(row e1 cd)" "b//0"
eq "E2 ...and no new one is set" "$(setck)" ""

echo
echo "PASS $PASS  FAIL $FAIL"
[ "$FAIL" = 0 ]
