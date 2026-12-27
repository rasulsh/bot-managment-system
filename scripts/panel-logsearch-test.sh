#!/usr/bin/env bash
# The Request log's index search in a real browser (2026.12.18), against a throw-away copy of the panel.
#
#   bash scripts/panel-logsearch-test.sh [screenshot-dir]
#
# Copies the repository to a temp directory (nothing is written into the working tree), installs an admin, an operator and a demo user,
# writes four days of sample log (today plain, three older days compressed), serves the copy with PHP's built-in server and runs
# scripts/panel-logsearch-test.js (Playwright, Chromium) in phases, with the background job run between them as cron would run it:
#   fallback   no index yet: the day view with its one-line notice, the JSON endpoint's 503 / 401 / 403 answers
#   (job)      php scripts/logindex.php cron: today and yesterday
#   coverage   index mode with the coverage notice; Health and tasks: the card, the admin's Build button, the operator's read-only card
#   (job)      php scripts/logindex.php cron: the backfill the button asked for
#   search     the AJAX search: loading state, abort, error + Retry, empty state, LIKE escaping, Load more, Details + original line, the
#              address bar, quick links, export, without JavaScript, and Turn off / on
#   fresh      "Index up to HH:MM:SS": a request logged after the last run is not found yet and the line's time is before it; the phase runs
#              the job once, and Apply on the same page finds it, the line moved on (2026.12.18)
#   nodriver   a second server whose PHP "has no SQLite extension" (GV_LOGINDEX_DRIVER=none): the day view and its notice
# Needs: php (pdo_sqlite or sqlite3), node, playwright with Chromium, python3.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${LOGSEARCH_PORT:-${GV_TEST_PORT:-8161}}"
PORT2=$((PORT + 1))
SHOTS="${1:-}"
for need in "$PHP_BIN" node python3; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "ERROR: playwright is not installed (run scripts/setup-dev.sh)"; exit 2; }
WORK="$(mktemp -d)"
PID=""; PID2=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; [ -n "$PID2" ] && kill "$PID2" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
mkdir "$WORK/bg"
# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/bg" node_modules/ || { echo "ERROR: could not copy the tree"; exit 2; }
test_redis_port "$WORK/bg" || exit 2
(cd "$WORK/bg" && printf 'admin\nsearch-pass-12345\nsearch-pass-12345\n' | "$PHP_BIN" panel/setpass.php >/dev/null 2>&1)
(cd "$WORK/bg" && "$PHP_BIN" -r 'define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);require "panel/config_io.php";require "panel/auth.php";
	$a=gp_users_create("admin","search-op","operator","op-search-pass-12345");$b=gp_users_create("admin","search-demo","demo","demo-search-pass-12345");exit(($a[0]&&$b[0])?0:1);') \
	|| { echo "ERROR: could not create the role users"; exit 2; }
mkdir -p "$WORK/bg/logs"
# Four days of log. The expected counts the test checks are written to expect.json beside them.
python3 - "$WORK/bg/logs" "$WORK/expect.json" <<'PY'
import datetime, gzip, json, os, sys, time
d, exp_path = sys.argv[1], sys.argv[2]
now = int(time.time())
today = datetime.date.today()
UA_STD = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0 Safari/537.36'
expect = {'ip7': 0, 'allow': 0, 'weird': 0, 'ip66': 0, 'total': 0, 'days': [], 'ip7_hour': {}}
def day_rows(k, n, tag):
    day = today - datetime.timedelta(days=k)
    start = int(time.mktime(day.timetuple()))
    end = min(start + 86399, now - 120) if k == 0 else start + 86399
    out = []
    for j in range(n):
        ts = start + 60 + (end - start - 120) * j / max(1, n - 1)
        curl = j % 7 == 0
        act = '403' if curl else ('429' if j % 13 == 0 else ('challenge' if j % 17 == 0 else 'allow'))
        ip = '203.0.113.7' if j % 10 == 3 else ('198.51.100.66' if k == 6 and j % 5 == 1 else '203.0.113.%d' % (20 + j % 30))
        ua = 'curl/8.4.0' if curl else UA_STD
        if j in (5, 9, 15) and k == 1: ua = 'Weird_Bot%v1 (+lit)'
        if j in (6, 10) and k == 1: ua = 'WeirdXBotZv1 (+lit)'
        rid = '%s%06d' % (tag, j)
        row = {'v': 5, 'rid': rid, 'ts': round(ts, 3), 'ip': ip, 'ua': ua, 'uah': 'h' * 12, 'm': 'POST' if j % 19 == 0 else 'GET',
               'p': '/login' if j % 11 == 0 else '/shop/item-%d' % (j % 40), 'q': 'ref=mail&i=%d' % j if j % 4 == 0 else '', 'aj': 0, 'nav': 1, 'gate': 1,
               'tok': 'm' if curl else 'v', 'dev': '' if curl else 'dev-%d' % (j % 9), 'sf': 'navigate', 'al': 1, 'hc': 9, 'sc': 40 if curl else 0,
               'esc': 40 if curl else 0, 'rs': ['UA_SCRIPT'] if curl else [], 'cd': 1, 'cdh': 2, 'cdd': 3, 'ciu': 1, 'ci': 1, 'rd': 0, 'hp': 0, 'bot': '',
               'ref': 'https://example.test/r%d' % j, 'botv': '', 'rep': 7, 'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': act, 'sh': 0,
               'cc': 'IR' if j % 2 else 'US', 'asn': 12880 if j % 2 else 15169, 'ms': 1.5}
        out.append(row)
        if j % 3 != 2:
            out.append({'o': 1, 'rid': rid, 'st': 403 if act == '403' else 200, 'by': 1000 + j, 'dur': 2.5, 'ts': round(ts + 0.2, 3)})
        expect['total'] += 1
        if ip == '203.0.113.7':
            expect['ip7'] += 1
            if k == 1:
                h = time.strftime('%H', time.localtime(int(ts)))
                expect['ip7_hour'][h] = expect['ip7_hour'].get(h, 0) + 1
        if ip == '198.51.100.66': expect['ip66'] += 1
        if act == 'allow': expect['allow'] += 1
        if ua.startswith('Weird_Bot%'): expect['weird'] += 1
    return day.strftime('%Y%m%d'), out
for k, n, tag in ((0, 260, 'td'), (1, 220, 'yd'), (3, 150, 'd3'), (6, 120, 'd6')):
    name, rows = day_rows(k, n, tag)
    text = '\n'.join(json.dumps(r, separators=(',', ':')) for r in rows) + '\n'      # compact, as the guard writes it
    expect['days'].append(name)
    if k == 0:
        open(os.path.join(d, 'guard-%s.jsonl' % name), 'w').write(text)
    else:
        with gzip.open(os.path.join(d, 'guard-%s.jsonl.gz' % name), 'wt') as fh: fh.write(text)
open(os.path.join(d, '.panel-prefix'), 'w').write('/panel/\n')
json.dump(expect, open(exp_path, 'w'))
PY
[ -n "$SHOTS" ] && mkdir -p "$SHOTS"
serve() {   # serve PORT [ENV=VALUE ...]: the copy under PHP's built-in server, every warning to php.log
	local port="$1"; shift
	env "$@" "$PHP_BIN" -d log_errors=1 -d error_log= -d display_errors=0 -d error_reporting=-1 -S "127.0.0.1:$port" -t "$WORK/bg" >>"$WORK/php.log" 2>&1 &
	LAST_PID=$!
	for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$port/panel/index.php" 2>/dev/null && break; sleep 0.1; done
}
job() { (cd "$WORK/bg" && "$PHP_BIN" -d error_reporting=-1 -d display_errors=1 scripts/logindex.php "$@") || { echo "FAIL  the background job: logindex.php $*"; rc=1; }; }
serve "$PORT"; PID=$LAST_PID
rc=0
run_phase() { node "$ROOT/scripts/panel-logsearch-test.js" "$1" "http://127.0.0.1:$2" "$WORK/expect.json" "$SHOTS" || rc=1; }
run_phase fallback "$PORT"
job cron
run_phase coverage "$PORT"
job cron --budget=60
run_phase search "$PORT"
# 2026.12.18: "Index up to HH:MM:SS": the phase logs a request after the last run, then runs the job itself (LX_PHP in LX_BG) once.
LX_PHP="$PHP_BIN" LX_BG="$WORK/bg" run_phase fresh "$PORT"
serve "$PORT2" GV_LOGINDEX_DRIVER=none; PID2=$LAST_PID
run_phase nodriver "$PORT2"
# The index the job wrote: 0600, outside the web root's served paths (data/panel is denied by the panel's .htaccess).
DB="$WORK/bg/data/panel/logindex.sqlite"
if [ "$(stat -c %a "$DB" 2>/dev/null)" = 600 ]; then echo "PASS  the index file is mode 0600 ($DB)"; else echo "FAIL  the index file is not mode 0600: $(stat -c %a "$DB" 2>&1)"; rc=1; fi
# A PHP warning, notice, deprecation or fatal error on any page is a failure too.
if grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems while the pages were rendered:"; grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
else
	echo "PASS  no PHP warning, notice or error in the server log"
fi
exit $rc
