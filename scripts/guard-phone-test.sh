#!/usr/bin/env bash
# The pages the guard shows a visitor, on a phone: both CAPTCHA modes, the JavaScript challenge and the block pages, on
# Pixel and iPhone sizes, right to left and left to right. The picture and the field must be on the visible screen.
#
#   bash scripts/guard-phone-test.sh [screenshot-dir]
#
# Runs on a copy of the tree with a private Redis and PHP's built-in server. Needs php (8.0+, with GD), redis-server,
# node and Playwright with Chromium. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${GUARDP_PORT:-${GV_TEST_PORT:-8163}}"          # four servers: this port and the three after it
RPORT="${GUARDP_REDIS_PORT:-$((${GV_TEST_PORT:-6399} + 10))}"
SHOTS="${1:-}"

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

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set GUARDP_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
PIDS+=($!)
for _ in $(seq 1 50); do redis-cli -p "$RPORT" ping >/dev/null 2>&1 && break; sleep 0.1; done

serve() { # name port mode dir
	"$PHP_BIN" "$WORK/tree/scripts/strong-browser-setup.php" write "$WORK/$1" "$RPORT" 8 "$3" "$4" || return 1
	GV_RULES="$WORK/$1/rules.json" GV_DEV_CONFIG="$WORK/$1/config.php" GV_OVERLAY="$WORK/$1/overlay.json" GV_GEO_DIR="$WORK/$1/geo" \
		"$PHP_BIN" -d display_errors=1 -d error_reporting=-1 -S "127.0.0.1:$2" -t "$WORK/tree" "$WORK/tree/scripts/dev-router.php" >"$WORK/$1.log" 2>&1 &
	PIDS+=($!)
	for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$2/" 2>/dev/null && return 0; sleep 0.1; done
	return 1
}
ARGS=()
i=0
for mode in classic strong; do
	for dir in rtl ltr; do
		serve "$mode-$dir" "$((PORT + i))" "$mode" "$dir" || { echo "ERROR: the $mode $dir test server did not start" >&2; exit 2; }
		ARGS+=("$mode" "$dir" "http://127.0.0.1:$((PORT + i))")
		i=$((i + 1))
	done
done
[ -n "$SHOTS" ] && mkdir -p "$SHOTS"

rc=0
node "$ROOT/scripts/guard-phone-test.js" "$SHOTS" "${ARGS[@]}" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK"/*.log >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems:"; grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK"/*.log | sort | uniq -c | head -10
	rc=1
fi
exit $rc
