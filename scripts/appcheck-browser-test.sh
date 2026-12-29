#!/usr/bin/env bash
# The browser check inside an Android app (2026.12.45), with a simulated WebView in Chromium.
#
#   bash scripts/appcheck-browser-test.sh
#
# A real Android WebView does not run here: the test does what such an app does when a page comes with an HTTP error.
#
# Runs on a copy of the tree with a private Redis and PHP's built-in server. Needs php (8.0+), redis-server,
# node and Playwright with Chromium. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${APPCHECKB_PORT:-${GV_TEST_PORT:-8194}}"
RPORT="${APPCHECKB_REDIS_PORT:-$((${GV_TEST_PORT:-6434} + 10))}"

for need in "$PHP_BIN" redis-server redis-cli node tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "ERROR: playwright is not installed (run scripts/setup-dev.sh)" >&2; exit 2; }
WORK="$(mktemp -d)"
PIDS=()
cleanup() { for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; wait "$p" 2>/dev/null; done; rm -rf "$WORK"; }
trap cleanup EXIT

# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/tree" || { echo "ERROR: could not copy the tree" >&2; exit 2; }

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set APPCHECKB_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
for _ in $(seq 1 50); do redis-cli -p "$RPORT" ping >/dev/null 2>&1 && break; sleep 0.1; done

serve() { # work-dir port pow-bits
	"$PHP_BIN" "$WORK/tree/scripts/strong-browser-setup.php" write "$1" "$RPORT" "$3" || return 1
	GV_RULES="$1/rules.json" GV_DEV_CONFIG="$1/config.php" GV_OVERLAY="$1/overlay.json" GV_GEO_DIR="$1/geo" \
		"$PHP_BIN" -d display_errors=1 -d error_reporting=-1 -S "127.0.0.1:$2" -t "$WORK/tree" "$WORK/tree/scripts/dev-router.php" >"$1/php.log" 2>&1 &
	PIDS+=($!)
	for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$2/" 2>/dev/null && return 0; sleep 0.1; done
	return 1
}
serve "$WORK/run" "$PORT" 8 || { echo "ERROR: the test server did not start" >&2; exit 2; }

rc=0
node "$ROOT/scripts/appcheck-browser-test.js" "http://127.0.0.1:$PORT" "$WORK/run" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/run/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems:"; grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/run/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
