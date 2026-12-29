#!/usr/bin/env bash
# People who cannot solve the CAPTCHA (2026.12.46), against the previous release.
#
#   bash scripts/captcha-help-test.sh budget              # the page over captcha.ip_budget, the support message on every CAPTCHA page
#   bash scripts/captcha-help-test.sh list                # "Tried the CAPTCHA and could not solve it": index, buttons, update, rollback
#   bash scripts/captcha-help-test.sh browser [shot-dir]  # the pages in Chromium: Persian and English, 360 and 1440 px, light and dark
#
# Runs on a copy of the tree, so no rules, overlay or state of the checkout can change the result. Starts a private
# Redis and PHP's built-in server. Needs php (8.0+, with GD), redis-server (browser: node, playwright). Touches nothing outside a temp dir.
set -uo pipefail

PART="${1:-budget}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${CAPHELP_PORT:-${GV_TEST_PORT:-8201}}"
RPORT="${CAPHELP_REDIS_PORT:-$((${GV_TEST_PORT:-6441} + 10))}"

case "$PART" in budget|browser) SCRIPT=captcha-budget-test.php ;; list) SCRIPT=captcha-stuck-test.php ;; *) echo "ERROR: unknown part '$PART' (budget, list, browser)" >&2; exit 2 ;; esac
for need in "$PHP_BIN" redis-server redis-cli tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
if [ "$PART" = browser ]; then node -e "require('playwright')" 2>/dev/null || { echo "ERROR: playwright is not installed (run scripts/setup-dev.sh)" >&2; exit 2; }; fi
WORK="$(mktemp -d)"
RPID=""
cleanup() { if [ -n "$RPID" ]; then kill "$RPID" 2>/dev/null; wait "$RPID" 2>/dev/null; fi; rm -rf "$WORK"; }
trap cleanup EXIT

# shellcheck source=scripts/lib-treecopy.sh
source "$ROOT/scripts/lib-treecopy.sh"
copy_tree "$ROOT" "$WORK/tree" || { echo "ERROR: could not copy the tree" >&2; exit 2; }

if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then echo "ERROR: something already answers on port $RPORT (set CAPHELP_REDIS_PORT)" >&2; exit 2; fi
redis-server --port "$RPORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" >"$WORK/redis.log" 2>&1 &
RPID=$!
up=0
for _ in $(seq 1 50); do if redis-cli -p "$RPORT" ping >/dev/null 2>&1; then up=1; break; fi; sleep 0.1; done
[ "$up" = 1 ] || { echo "ERROR: the test Redis did not start on port $RPORT" >&2; exit 2; }

# The release before this one, for the comparison, the update and the rollback (left out with a note in a shallow clone).
# The release before 2026.12.46, not simply the last one: the test is about what 2026.12.46 changed.
PREV="$(bash "$ROOT/scripts/update-prev-e2e.sh" --print-prev 2026.12.46 2>/dev/null | cut -d' ' -f2)"
if [ -n "$PREV" ]; then mkdir -p "$WORK/prev"; git -C "$ROOT" archive "$PREV" | tar -xf - -C "$WORK/prev"; else echo "note  no previous release in the git history: the comparison, the update and the rollback are left out"; fi

"$PHP_BIN" "$ROOT/scripts/$SCRIPT" --root "$WORK/tree" --work "$WORK/run" --redis-port "$RPORT" --http-port "$PORT" --prev "$WORK/prev" --part "$PART" --shots "${2:-}"
