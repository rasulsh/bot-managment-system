#!/usr/bin/env bash
# The CAPTCHA types pages of the panel in a real browser (panel/captypes.php, 2026.12.39), with stand-in servers for the outside services: keys,
# their test, switching on, the rule editor, the overrides form, the Block / allow menu, "Give it another CAPTCHA" and the reachability page,
# at 1440 and 360 px.
#
#   bash scripts/captypes-panel-test.sh [screenshot-dir]
#   bash scripts/captypes-panel-test.sh [screenshot-dir] live     # only the reachability page, with the real scripts (needs the network)
#
# Works on a throw-away copy of the panel with its own Redis (scripts/redesign-fixture.sh). Needs php, node, playwright, redis-server.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${CAPTYPESP_PORT:-${GV_TEST_PORT:-8171}}"
SPORT=$((PORT + 1))
LIVE="${2:-}"
[ -z "${GV_TEST_PORT:-}" ] || export FX_REDIS_PORT=$((GV_TEST_PORT + 10))      # scripts/test-all.sh: this suite's own ports
WORK="$(mktemp -d)"; SPID=""
cleanup() { bash "$ROOT/scripts/redesign-fixture.sh" "$WORK/fx" stop >/dev/null 2>&1; [ -z "$SPID" ] || kill "$SPID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
mkdir -p "$WORK/standin"
GV_STANDIN_DIR="$WORK/standin" php -S "127.0.0.1:$SPORT" "$ROOT/scripts/captcha-standin.php" >"$WORK/standin.log" 2>&1 &
SPID=$!
if [ "$LIVE" != live ]; then export GV_CAPTCHA_VERIFY_BASE="http://127.0.0.1:$SPORT" GV_CAPTCHA_SCRIPT_BASE="http://127.0.0.1:$SPORT"; fi
bash "$ROOT/scripts/redesign-fixture.sh" "$WORK/fx" normal "$PORT" > "$WORK/fx.log" 2>&1 || { cat "$WORK/fx.log"; echo "ERROR: could not build the sample panel"; exit 2; }
rc=0
node "$ROOT/scripts/captypes-panel-test.js" "http://127.0.0.1:$PORT/panel/index.php" admin redesign-pass-12345 "$WORK/fx/bg" "$WORK/standin" "${1:-}" "$LIVE" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK"/fx/*.log 2>/dev/null | sort | uniq -c | head -10 | grep .; then
	echo "FAIL  PHP reported problems while the pages were used"; rc=1
fi
exit $rc
