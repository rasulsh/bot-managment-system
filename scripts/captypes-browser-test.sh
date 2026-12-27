#!/usr/bin/env bash
# Several CAPTCHA types in a real browser (2026.12.39), with stand-in servers for the outside services.
#
#   bash scripts/captypes-browser-test.sh [screenshot-dir]
#   bash scripts/captypes-browser-test.sh [screenshot-dir] live    # the real Turnstile and Google with their test keys (needs the network)
#
# Runs on a copy of the tree with a private Redis and PHP's built-in server. Needs php (8.0+, with GD), redis-server,
# node and Playwright with Chromium. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${CAPTYPESB_PORT:-${GV_TEST_PORT:-8191}}"
SPORT=$((PORT + 1))
RPORT="${CAPTYPESB_REDIS_PORT:-$((${GV_TEST_PORT:-6441} + 10))}"
SHOTS="${1:-}"
LIVE="${2:-}"

for need in "$PHP_BIN" redis-server redis-cli node tar curl; do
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
if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set CAPTYPESB_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
for _ in $(seq 1 50); do redis-cli -p "$RPORT" ping >/dev/null 2>&1 && break; sleep 0.1; done

"$PHP_BIN" "$WORK/tree/scripts/captypes-browser-setup.php" write "$WORK/run" "$RPORT" "$LIVE" || exit 2
GV_STANDIN_DIR="$WORK/run/standin" "$PHP_BIN" -S "127.0.0.1:$SPORT" "$WORK/tree/scripts/captcha-standin.php" >"$WORK/standin.log" 2>&1 &
PIDS+=($!)
if [ "$LIVE" != live ]; then export GV_CAPTCHA_VERIFY_BASE="http://127.0.0.1:$SPORT" GV_CAPTCHA_SCRIPT_BASE="http://127.0.0.1:$SPORT"; fi
GV_CAPTCHA_KEYS="$WORK/run/keys.php" GV_RULES="$WORK/run/rules.json" GV_DEV_CONFIG="$WORK/run/config.php" GV_OVERLAY="$WORK/run/overlay.json" GV_GEO_DIR="$WORK/run/geo" \
	"$PHP_BIN" -d display_errors=1 -d error_reporting=-1 -S "127.0.0.1:$PORT" -t "$WORK/tree" "$WORK/tree/scripts/dev-router.php" >"$WORK/run/php.log" 2>&1 &
PIDS+=($!)
up=0
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && curl -s -o /dev/null "http://127.0.0.1:$SPORT/" && { up=1; break; }; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test servers did not start" >&2; exit 2; }
[ -n "$SHOTS" ] && mkdir -p "$SHOTS"

rc=0
node "$ROOT/scripts/captypes-browser-test.js" "http://127.0.0.1:$PORT" "$PHP_BIN" "$WORK/tree/scripts/captypes-browser-setup.php" "$WORK/run" "$SHOTS" "$LIVE" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/run/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems:"; grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK/run/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
