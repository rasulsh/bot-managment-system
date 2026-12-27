#!/usr/bin/env bash
# The strong CAPTCHA mode through the real request flow (2026.12.29): passes, the non-HTML 403, automation, groups.
#
# Runs on a copy of the tree, so no rules, overlay or state of the checkout can change the result. Starts a private
# Redis and PHP's built-in server. Needs php (8.0+, with GD), redis-server. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${STRONG_PORT:-${GV_TEST_PORT:-8157}}"
RPORT="${STRONG_REDIS_PORT:-$((${GV_TEST_PORT:-6397} + 10))}"

for need in "$PHP_BIN" redis-server redis-cli tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
WORK="$(mktemp -d)"
RPID=""
cleanup() { if [ -n "$RPID" ]; then kill "$RPID" 2>/dev/null; wait "$RPID" 2>/dev/null; fi; rm -rf "$WORK"; }
trap cleanup EXIT

# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/tree" || { echo "ERROR: could not copy the tree" >&2; exit 2; }

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set STRONG_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
RPID=$!
up=0
for _ in $(seq 1 50); do if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test Redis did not start on port $RPORT" >&2; exit 2; }

"$PHP_BIN" "$ROOT/scripts/strong-test.php" --root "$WORK/tree" --work "$WORK/run" --redis-port "$RPORT" --http-port "$PORT" \
	"$@"
