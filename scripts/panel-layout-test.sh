#!/usr/bin/env bash
# Panel layout test in a real browser, against a throw-away copy of the panel.
#
#   bash scripts/panel-layout-test.sh [screenshot-dir]
#
# Copies the repository to a temp directory (nothing is written into the working tree),
# installs a panel login and sample data there (scripts/lib-sample-data.sh), serves it with PHP's built-in
# server and runs scripts/panel-layout-test.js (Playwright) at 1600 px and 390 px.
# Needs: php, node, playwright (NODE_PATH or a global install) with Chromium.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
PORT="${LAYOUT_PORT:-8151}"
SHOTS="${1:-}"
for need in "$PHP_BIN" node tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "SKIP: playwright is not installed (set NODE_PATH or npm i playwright)"; exit 0; }
WORK="$(mktemp -d)"
PID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
# shellcheck source=scripts/lib-sample-data.sh
source "$ROOT/scripts/lib-sample-data.sh"
sample_install "$WORK/bg" "$PHP_BIN" || exit 2
"$PHP_BIN" -d log_errors=1 -d error_log= -d display_errors=0 -d error_reporting=-1 -S "127.0.0.1:$PORT" -t "$WORK/bg" >"$WORK/php.log" 2>&1 &
PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/panel/index.php" 2>/dev/null && break; sleep 0.1; done
[ -n "$SHOTS" ] && mkdir -p "$SHOTS"
rc=0
if [ -z "${UX_ONLY:-}" ]; then
	LAYOUT_LOG_FILE="$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl" node "$ROOT/scripts/panel-layout-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 layout-demo demo-layout-pass-12345 || rc=1
fi
# 2026.11.42: the phone menu at 390 and 360 px, flags, monitoring exclusions, the Logs pager, the IP list editor (own file: scripts/panel-ux-test.js).
node "$ROOT/scripts/panel-ux-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 || rc=1
# 2026.12.16: System -> Export: the download, masked and unmasked, the CSRF refusal, 403 for the operator, Change history, screenshots.
node "$ROOT/scripts/panel-export-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$SHOTS" layout-op op-layout-pass-12345 || rc=1
# 2026.11.50 (Round 8 P1): every page at 768, 1024 and 1280 px: no squeezed column, no clipped control, every form control labelled.
if [ -z "${UX_ONLY:-}" ]; then
	node "$ROOT/scripts/panel-sweep-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 || rc=1
	# Every page in the shell at 1440 and 390 px, light, dark and Auto; nothing fetched from outside the panel, no outside resource in
	# any page or stylesheet, no CSP violation; a Persian path shown as its own bidi island.
	LAYOUT_LOG_FILE="$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl" node "$ROOT/scripts/panel-shell-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 layout-op op-layout-pass-12345 layout-demo demo-layout-pass-12345 || rc=1
fi
# Phase 4 QA: the four protection states, ignored settings, the full view's widths, the Config file question, Reset and focus.
# It changes the install, so it runs last.
if [ -z "${UX_ONLY:-}" ]; then
	node "$ROOT/scripts/panel-state-test.js" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$WORK/bg" layout-demo demo-layout-pass-12345 || rc=1
fi
# A PHP warning, notice, deprecation or fatal error on any page is a failure too.
if grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems while the pages were rendered:"; grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
