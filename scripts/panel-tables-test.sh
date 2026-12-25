#!/usr/bin/env bash
# Every table of the panel in a real browser: header fit and header / cell alignment (scripts/panel-tables-test.js).
#
#   bash scripts/panel-tables-test.sh
#
# A throw-away install with the sample data (scripts/lib-sample-data.sh) plus scripts/panel-tables-seed.php, served with PHP's
# built-in server with date.timezone=Asia/Tehran (the panel then labels times UTC+03:30, the longest usual label), once with
# response logging off and once with it on.
# Needs: php, node, playwright (NODE_PATH or a global install) with Chromium.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${TABLES_PORT:-8157}"
for need in "$PHP_BIN" node tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "SKIP: playwright is not installed (set NODE_PATH or npm i playwright)"; exit 0; }
REDIS_PORT="${TABLES_REDIS_PORT:-8158}"
WORK="$(mktemp -d)"
PID=""
RPID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; [ -n "$RPID" ] && kill "$RPID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
# shellcheck source=scripts/lib-sample-data.sh
source "$ROOT/scripts/lib-sample-data.sh"
sample_install "$WORK/bg" "$PHP_BIN" || exit 2
# Its own Redis (never one that is already running): the solved-at-scale case reads it. Without redis-server that one table is not checked.
TABLES_REDIS=0
sed -i "s/'port'        => 6379,/'port'        => $REDIS_PORT,/" "$WORK/bg/guard/config.php"
# A secret: without one the guard keeps the CAPTCHA in classic mode, and the case never shows.
sed -i "s/'CHANGE_ME'/'tables-test-only-0123456789abcdef0123456789abcdef'/" "$WORK/bg/guard/config.php"
if command -v redis-server >/dev/null 2>&1; then
	redis-server --port "$REDIS_PORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" > "$WORK/redis.log" 2>&1 &
	RPID=$!
	for _ in $(seq 1 50); do redis-cli -p "$REDIS_PORT" ping >/dev/null 2>&1 && break; sleep 0.1; done
	TABLES_REDIS=1
fi
export TABLES_REDIS
"$PHP_BIN" -d date.timezone=Asia/Tehran -d log_errors=1 -d error_log= -d display_errors=0 -d error_reporting=-1 -S "127.0.0.1:$PORT" -t "$WORK/bg" >"$WORK/php.log" 2>&1 &
PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/panel/index.php" 2>/dev/null && break; sleep 0.1; done
rc=0
for capture in 0 1; do
	"$PHP_BIN" -d date.timezone=Asia/Tehran "$ROOT/scripts/panel-tables-seed.php" "$WORK/bg" "$capture" || exit 2
	# Traffic's grouped view and the Overview's cases read the log index, so it is built after the seed.
	(cd "$WORK/bg" && "$PHP_BIN" -d date.timezone=Asia/Tehran scripts/logindex.php backfill >/dev/null 2>&1) || { echo "ERROR: could not index the sample logs" >&2; exit 2; }
	node "$ROOT/scripts/panel-tables-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$capture" || rc=1
done
if grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems while the pages were rendered:"; grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
