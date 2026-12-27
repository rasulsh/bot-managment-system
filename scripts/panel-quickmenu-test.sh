#!/usr/bin/env bash
# The "Block / allow" menu in a real browser (panel/quickmenu.php): a popover at 1440 px, a sheet at 360 px. Every top-list row is opened,
# the last one too; nothing may be cut off or cover its own row; keyboard, Esc, focus, the answer with Undo, and no script at all.
#
#   bash scripts/panel-quickmenu-test.sh [screenshot-dir]
#
# Works on a throw-away copy of the panel with its own Redis (scripts/redesign-fixture.sh). Needs php, node, playwright, redis-server.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${QUICKMENU_PORT:-${GV_TEST_PORT:-8163}}"
[ -z "${GV_TEST_PORT:-}" ] || export FX_REDIS_PORT=$((GV_TEST_PORT + 10))      # scripts/test-all.sh: this suite's own ports
WORK="$(mktemp -d)"
cleanup() { bash "$ROOT/scripts/redesign-fixture.sh" "$WORK/fx" stop >/dev/null 2>&1; rm -rf "$WORK"; }
trap cleanup EXIT
bash "$ROOT/scripts/redesign-fixture.sh" "$WORK/fx" normal "$PORT" > "$WORK/fx.log" 2>&1 || { cat "$WORK/fx.log"; echo "ERROR: could not build the sample panel"; exit 2; }
rc=0
node "$ROOT/scripts/panel-quickmenu-test.js" "http://127.0.0.1:$PORT/panel/index.php" admin redesign-pass-12345 "${1:-}" || rc=1
if grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' "$WORK"/fx/*.log 2>/dev/null | sort | uniq -c | head -10 | grep .; then
	echo "FAIL  PHP reported problems while the menu was used"; rc=1
fi
exit $rc
