#!/usr/bin/env bash
# Several CAPTCHA types at once (2026.12.39) through the real request flow, with stand-in servers for the outside services.
#
# Runs on a copy of the tree, so no rules, overlay or state of the checkout can change the result. Starts a private
# Redis and PHP's built-in server. Needs php (8.0+, with GD), redis-server. Touches nothing outside a temp dir.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${CAPTYPES_PORT:-${GV_TEST_PORT:-8181}}"
RPORT="${CAPTYPES_REDIS_PORT:-$((${GV_TEST_PORT:-6421} + 10))}"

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

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set CAPTYPES_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
RPID=$!
up=0
for _ in $(seq 1 50); do if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test Redis did not start on port $RPORT" >&2; exit 2; }

# The release before this one, for the rollback and the update (skipped with a note in a shallow clone).
PREV="$(bash "$ROOT/scripts/update-prev-e2e.sh" --print-prev 2>/dev/null | cut -d' ' -f2)"
if [ -n "$PREV" ]; then mkdir -p "$WORK/prev"; git -C "$ROOT" archive "$PREV" | tar -xf - -C "$WORK/prev"; else echo "note  no previous release in the git history: the rollback part is left out"; fi

"$PHP_BIN" "$ROOT/scripts/captypes-test.php" --root "$WORK/tree" --work "$WORK/run" --redis-port "$RPORT" --http-port "$PORT" --standin-port "$((PORT + 5))" --prev "$WORK/prev" \
	"$@"
