#!/usr/bin/env bash
# Panel layout test in a real browser, against a throw-away copy of the panel.
#
#   bash scripts/panel-layout-test.sh [screenshot-dir]                  every part, one after another
#   bash scripts/panel-layout-test.sh --part NAME [screenshot-dir]      one part (scripts/test-all.sh runs several at a time)
#   bash scripts/panel-layout-test.sh --list                            the names of the parts
#
# Every part gets its own copy of the repository in a temp directory (nothing is written into the working tree), with a panel login
# and sample data (scripts/lib-sample-data.sh), served by PHP's built-in server. The parts:
#   layout-desktop, layout-mobile    scripts/panel-layout-test.js at 1600 px, at 390 px
#   layout-roles                     ...every page as the operator and as the demo user, at both widths
#   ux-phone390, ux-phone360, ux-desktop, ux-p7
#                                    2026.11.42: scripts/panel-ux-test.js: the phone menu at 390 and 360 px, flags, monitoring exclusions,
#                                    the Logs pager, the IP list editor; Live traffic at four widths
#   export                           2026.12.16: System -> Export: the download, masked and unmasked, the CSRF refusal, 403 for the operator,
#                                    Change history, screenshots
#   sweep                            2026.11.50 (Round 8 P1): every page at 768, 1024 and 1280 px: no squeezed column, no clipped control,
#                                    every form control labelled
#   shell                            every page in the shell at 1440 and 390 px, light, dark and Auto; nothing fetched from outside the panel,
#                                    no outside resource in any page or stylesheet, no CSP violation; a Persian path as its own bidi island
#   state                            Phase 4 QA: the four protection states, ignored settings, the full view's widths, the Config file
#                                    question, Reset and focus
#   allowance                        2026.12.43: the card "Reading allowance" with and without data and On, at four widths, light and dark
# UX_ONLY=1 runs the ux and export parts only.
# Needs: php, node, playwright (NODE_PATH or a global install) with Chromium.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PARTS="layout-desktop layout-mobile layout-roles ux-phone390 ux-phone360 ux-desktop ux-p7 export queries sweep shell state allowance"
PART=""
case "${1:-}" in
	--list) echo "$PARTS"; exit 0 ;;
	--part) PART="${2:-}"; shift 2 2>/dev/null || shift
		case " $PARTS " in *" ${PART:-?} "*) ;; *) echo "Usage: --part needs one of: $PARTS" >&2; exit 2 ;; esac ;;
esac
SHOTS="${1:-}"
PHP_BIN="${GV_PHP:-php}"
PORT="${LAYOUT_PORT:-${GV_TEST_PORT:-8151}}"
for need in "$PHP_BIN" node tar; do
	command -v "$need" >/dev/null 2>&1 || { echo "ERROR: '$need' is required." >&2; exit 2; }
done
node -e "require('playwright')" 2>/dev/null || { echo "SKIP: playwright is not installed (set NODE_PATH or npm i playwright)"; exit 0; }
if [ -z "$PART" ]; then
	rc=0
	for p in $PARTS; do
		case "${UX_ONLY:+$p}" in ""|ux-*|export) ;; *) continue ;; esac
		echo "== $p"
		bash "$ROOT/scripts/panel-layout-test.sh" --part "$p" "$SHOTS" || rc=1
	done
	exit $rc
fi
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
run_js() { local f="$1"; shift; node "$ROOT/scripts/$f" "http://127.0.0.1:$PORT" /panel admin layout-pass-12345 "$@" || rc=1; }
OP=(layout-op op-layout-pass-12345); DEMO=(layout-demo demo-layout-pass-12345)
LAYOUT_LOG_FILE="$WORK/bg/logs/guard-$(date +%Y%m%d).jsonl"
case "$PART" in
	layout-*) export LAYOUT_LOG_FILE; TEST_VIEWS="${PART#layout-}" run_js panel-layout-test.js "$SHOTS" "${OP[@]}" "${DEMO[@]}" ;;
	ux-*) TEST_VIEWS="${PART#ux-}" run_js panel-ux-test.js "$SHOTS" "${OP[@]}" ;;
	export) run_js panel-export-test.js "$SHOTS" "${OP[@]}" ;;
	queries)
		# The background job reads the search index, as in production (scripts/queries-cron.sh, started by the test).
		(cd "$WORK/bg" && "$PHP_BIN" scripts/logindex.php backfill >/dev/null 2>&1) || { echo "FAIL  could not index the sample logs"; rc=1; }
		run_js panel-queries-test.js "$SHOTS" "$WORK/bg" "${OP[@]}" ;;
	sweep) run_js panel-sweep-test.js ;;
	shell) export LAYOUT_LOG_FILE; run_js panel-shell-test.js "${OP[@]}" "${DEMO[@]}" ;;
	allowance)
		# On needs a secret of the installation's own; the sample has the placeholder.
		sed -i "s/CHANGE_ME/$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')/" "$WORK/bg/guard/config.php"
		run_js panel-allowance-test.js "$SHOTS" "$WORK/bg" ;;
	state) run_js panel-state-test.js "$WORK/bg" "${DEMO[@]}" ;;
esac
# A PHP warning, notice, deprecation or fatal error on any page is a failure too.
if grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" >/dev/null 2>&1; then
	echo "FAIL  PHP reported problems while the pages were rendered:"; grep -E 'Warning|Notice|Deprecated|Fatal error|Parse error' "$WORK/php.log" | sort | uniq -c | head -10
	rc=1
fi
exit $rc
