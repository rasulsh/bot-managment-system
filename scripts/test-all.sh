#!/usr/bin/env bash
# Run every test suite that can run on this machine and print one summary table.
#
#   bash scripts/test-all.sh            # full run (the default)
#   bash scripts/test-all.sh --quick    # fast suites only (lint, unit self-tests); the rest is listed as SKIPPED
#   bash scripts/test-all.sh -v         # also stream each suite's output (it is always kept in test-results/logs/)
#   bash scripts/test-all.sh --only REGEX   # only the suites whose name matches (the others are listed as SKIPPED)
#
# This replaces the GitHub Actions CI (.github/workflows/ci.yml, which now runs only when started by hand). It runs
# the suites that CI ran, as far as the tools are installed here, and says for every suite that it did not run why
# not (for example "Apache not installed"). A SKIPPED suite never counts as passed. WARNING (the release ZIP over 2 MB) is no failure.
#
# Run scripts/setup-dev.sh first in a new environment. These suites are REQUIRED: when their tool or packages are
# missing they FAIL (with the hint "run scripts/setup-dev.sh") instead of being skipped: shellcheck, php -l and the PHP
# self-tests on the installed PHP 8.x, the analyzer self-test on Python 3.11 (production runs 3.11; the virtualenv
# from setup-dev.sh), the two CAPTCHA-mode flow suites, and the Chromium browser tests. Every other suite may be SKIPPED, with its reason.
#
# Exit code: 0 when no suite failed, 1 when at least one failed, 2 on bad usage.
# The summary is also written to test-results/summary.txt (git-ignored), each suite's output to test-results/logs/.
#
# Environment: TEST_ALL_BASE (default origin/master, the base of the VERSION / CHANGELOG check),
# TEST_ALL_HTTP_PORT (default 8080, the dev router for the HTTP matrix), TEST_ALL_REDIS_PORT (default 6379; a
# redis-server is started there when nothing answers, the suites that need "the default Redis" use it).
# Needs bash 4+. No process substitution (it runs under restricted shells too).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 2

MODE=full
VERBOSE=0
ONLY=""
while [ $# -gt 0 ]; do
	case "$1" in
		--quick) MODE=quick ;;
		--full) MODE=full ;;
		-v|--verbose) VERBOSE=1 ;;
		--only) shift; ONLY="${1:-}"; [ -n "$ONLY" ] || { echo "Usage: --only needs a regular expression" >&2; exit 2; } ;;
		-h|--help) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		*) echo "Unknown option: $1 (try --help)" >&2; exit 2 ;;
	esac
	shift
done

OUT="$ROOT/test-results"
LOGS="$OUT/logs"
rm -rf "$LOGS"
mkdir -p "$LOGS"
WORK="$(mktemp -d)"
HTTP_PORT="${TEST_ALL_HTTP_PORT:-8080}"
REDIS_PORT="${TEST_ALL_REDIS_PORT:-6379}"
BASE_REF="${TEST_ALL_BASE:-origin/master}"
REDIS_PID=""
DEV_PID=""
RUN_START="$(date +%s)"

cleanup() {
	[ -n "$DEV_PID" ] && kill "$DEV_PID" 2>/dev/null
	[ -n "$REDIS_PID" ] && kill "$REDIS_PID" 2>/dev/null
	rm -rf "$WORK"
}
trap cleanup EXIT
trap 'echo; echo "Interrupted."; exit 130' INT TERM

have() { command -v "$1" >/dev/null 2>&1; }

SETUP_HINT="run scripts/setup-dev.sh"
DEV_CACHE="${GV_DEV_CACHE:-$HOME/.cache/bot-guard}"
VENV="${GV_VENV:-$DEV_CACHE/venv-py311}"
# A Playwright that setup-dev.sh installed itself (only when none was installed) lives in its cache.
if [ -d "$DEV_CACHE/node/node_modules/playwright" ]; then export NODE_PATH="$DEV_CACHE/node/node_modules${NODE_PATH:+:$NODE_PATH}"; fi

# ------------------------------------------------------------------ results
NAMES=()
STATUS=()
DURS=()
NOTES=()
record() { NAMES+=("$1"); STATUS+=("$2"); DURS+=("$3"); NOTES+=("$4"); }

fmt_dur() {   # milliseconds -> "4.2s" or "2m05s"
	local ms=$1
	if [ "$ms" -lt 60000 ]; then
		printf '%d.%ds' $((ms / 1000)) $(((ms % 1000) / 100))
	else
		printf '%dm%02ds' $((ms / 60000)) $(((ms % 60000) / 1000))
	fi
}

now_ms() { date +%s%3N; }

# skip NAME REASON
skip() {
	record "$1" SKIPPED "-" "$2"
	printf '%-44s SKIPPED  %s\n' "$1" "$2"
}

# required_missing NAME QUICK(yes|no) REASON: a required suite cannot run because its tool or packages are missing: FAIL
# (when the suite is selected at all).
required_missing() {
	selected "$1" "$2" || return 0
	record "$1" FAIL "-" "$3; $SETUP_HINT"
	printf '%-44s FAIL     %s; %s\n' "$1" "$3" "$SETUP_HINT"
}

# selected NAME QUICK(yes|no): whether a suite runs in this mode; records the SKIPPED row when not.
selected() {
	if [ -n "$ONLY" ] && ! grep -Eq -- "$ONLY" <<<"$1"; then skip "$1" "not selected by --only"; return 1; fi
	if [ "$MODE" = quick ] && [ "$2" != yes ]; then skip "$1" "not in the --quick run"; return 1; fi
	return 0
}

# run_suite NAME QUICK(yes|no) COMMAND [ARGS...]: runs the command (a function or a program) from the repository root
# in a subshell, its output in test-results/logs/<name>.log; PASS on exit 0, FAIL otherwise.
run_suite() {
	local name="$1" quick="$2" log t0 t1 rc
	shift 2
	selected "$name" "$quick" || return 0
	analyzer_listing > "$WORK/analyzer-before"
	log="$LOGS/$(tr -c 'A-Za-z0-9._-' '_' <<<"$name" | sed 's/_*$//').log"
	printf '%-44s ' "$name"
	[ "$VERBOSE" = 1 ] && echo
	t0="$(now_ms)"
	if [ "$VERBOSE" = 1 ]; then
		( cd "$ROOT" && "$@" ) 2>&1 | tee "$log"
		rc=${PIPESTATUS[0]}
	else
		( cd "$ROOT" && "$@" ) >"$log" 2>&1 </dev/null
		rc=$?
	fi
	t1="$(now_ms)"
	analyzer_listing > "$WORK/analyzer-after"
	if ! cmp -s "$WORK/analyzer-before" "$WORK/analyzer-after"; then
		{ echo "== $name"; diff "$WORK/analyzer-before" "$WORK/analyzer-after"; } >> "$WORK/analyzer-changes"
	fi
	if [ "$rc" -eq 0 ]; then
		# A suite that passed but had to leave one of its checks out says which, on a line "SKIPPED-PART: ...".
		record "$name" PASS "$(fmt_dur $((t1 - t0)))" "$(sed -n 's/^SKIPPED-PART: //p' "$log" | head -n 1)"
		[ "$VERBOSE" = 1 ] && printf '%-44s ' "$name"
		printf 'PASS     %s\n' "$(fmt_dur $((t1 - t0)))"
	else
		record "$name" FAIL "$(fmt_dur $((t1 - t0)))" "exit $rc, log: test-results/logs/$(basename "$log")"
		[ "$VERBOSE" = 1 ] && printf '%-44s ' "$name"
		printf 'FAIL     %s (exit %s)\n' "$(fmt_dur $((t1 - t0)))" "$rc"
		if [ "$VERBOSE" != 1 ]; then
			echo "    --- last 40 lines of $(basename "$log") ---"
			tail -n 40 "$log" | sed 's/^/    | /'
			echo "    ---"
		fi
	fi
}

# ------------------------------------------------------------------ the suites
PHP_ERR=(-d display_errors=1 -d error_reporting=-1)

lint_php() {
	local bin="$1" out rc
	find . \( -name '*.php' -o -name '*.tpl' \) -not -path './.git/*' -not -path './test-results/*' -not -path '*/node_modules/*' -print0 > "$WORK/php-files"
	echo "php -l with $("$bin" -r 'echo PHP_VERSION;') on $(tr -cd '\0' < "$WORK/php-files" | wc -c) files"
	out="$(xargs -0 -n 1 -P 4 "$bin" -l < "$WORK/php-files" 2>&1)"
	rc=$?
	grep -v '^No syntax errors detected' <<<"$out" | grep -v '^$'
	return "$rc"
}

php_selftest() { local bin="$1" script="$2"; shift 2; "$bin" "${PHP_ERR[@]}" "$script" "$@"; }

shell_syntax() {
	local f rc=0
	for f in scripts/*.sh .github/ci/*.sh; do bash -n "$f" || rc=1; done
	return "$rc"
}

shellcheck_all() { shellcheck -S warning scripts/*.sh .github/ci/*.sh; }

python_compile() { python3 -m compileall -q analyzer scripts; }

version_check() { bash scripts/version-check.sh "$BASE_REF" HEAD; }

http_matrix() {
	local rc=0 rows
	# Row 20 runs scripts/verify-e2e.py with `python3`, which needs the analyzer packages (redis): use the 3.11 venv
	# from setup-dev.sh when it is there, otherwise a python3 without them reports "Redis is not reachable".
	local path="$PATH"
	[ -x "$VENV/bin/python3" ] && path="$VENV/bin:$PATH"
	PATH="$path" bash scripts/guard-test.sh "http://127.0.0.1:$HTTP_PORT" > "$WORK/matrix.txt" || rc=$?
	cat "$WORK/matrix.txt"
	# Every row is asserted by the script itself; the row count guards against a script that silently stops printing cases.
	rows="$(grep -cE '^[0-9]+[a-z]? ' "$WORK/matrix.txt")"
	echo "matrix rows: $rows (at least 30 expected), guard-test.sh exit $rc"
	[ "$rc" -eq 0 ] || return 1
	[ "$rows" -ge 30 ] || { echo "FAIL: only $rows matrix rows"; return 1; }
	grep -q 'All asserted rows gave the expected answer' "$WORK/matrix.txt" || { echo "FAIL: the closing line is missing"; return 1; }
}

browser_ok() {   # browser_ok chromium|firefox: Playwright can launch it
	node -e "require('playwright')['$1'].launch().then(b => b.close()).then(() => process.exit(0), () => process.exit(1))" >/dev/null 2>&1
}

# The checkout's analyzer/, listed before and after every suite (scripts/lib-treestate.sh): the content of every file a release
# carries, the size and time of git-ignored state; bytecode caches and the times of directories aside, so the __pycache__/ that the
# first compileall creates in a fresh checkout is not a change. A suite keeps the analyzer's state (row store, daily totals,
# snapshot, markers, models) in its own temporary directory, so state left in analyzer/ by a real install or an earlier run can
# never change a result.
# shellcheck source=scripts/lib-treestate.sh
source "$ROOT/scripts/lib-treestate.sh"
analyzer_listing() { tree_state "$ROOT/analyzer"; }

analyzer_unchanged() {
	if [ -s "$WORK/analyzer-changes" ]; then
		echo "FAIL: these suites wrote into analyzer/ in the checkout (analyzer/ before / after each suite: the SHA-256 of every file a release carries, the size and time of git-ignored files, every path; __pycache__/ and *.pyc aside):"
		cat "$WORK/analyzer-changes"
		return 1
	fi
	echo "analyzer/ in the checkout is the same before and after every suite"
}

tree_unchanged() {
	git status --porcelain > "$WORK/status-after"
	git status --porcelain --ignored -- logs > "$WORK/logs-after"
	if ! cmp -s "$WORK/status-before" "$WORK/status-after"; then
		echo "FAIL: the working tree changed during the run (git status --porcelain before / after). A suite wrote into the repository, or files were edited or committed while the run was going:"
		diff "$WORK/status-before" "$WORK/status-after"
		return 1
	fi
	if ! cmp -s "$WORK/logs-before" "$WORK/logs-after"; then
		echo "FAIL: the suites wrote into logs/ (git status --porcelain --ignored -- logs before / after):"
		diff "$WORK/logs-before" "$WORK/logs-after"
		return 1
	fi
	echo "git status and logs/ are the same as before the run"
}

# ------------------------------------------------------------------ start
echo "Bot Guard test run: $MODE, $(date -u '+%Y-%m-%d %H:%M UTC'), commit $(git rev-parse --short HEAD 2>/dev/null || echo unknown), VERSION $(tr -d '[:space:]' < VERSION)"
echo "Logs: test-results/logs/   Summary: test-results/summary.txt"
echo
git status --porcelain > "$WORK/status-before"
git status --porcelain --ignored -- logs > "$WORK/logs-before"

# PHP versions: CI ran lint and the PHP self-tests on 8.0 (the declared floor), 8.3 and 8.5. Every installed version runs;
# the CI versions that are not installed are listed as SKIPPED.
PHP_BINS=()
PHP_VERS=()
for cand in php8.0 php8.1 php8.2 php8.3 php8.4 php8.5 php; do
	have "$cand" || continue
	v="$("$cand" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)" || continue
	dup=0
	for seen in "${PHP_VERS[@]+"${PHP_VERS[@]}"}"; do [ "$seen" = "$v" ] && dup=1; done
	[ "$dup" = 1 ] && continue
	PHP_BINS+=("$cand")
	PHP_VERS+=("$v")
done
PHP_MAIN=""
for i in "${!PHP_VERS[@]}"; do [ "${PHP_VERS[$i]}" = 8.3 ] && PHP_MAIN="${PHP_BINS[$i]}"; done
[ -z "$PHP_MAIN" ] && have php && PHP_MAIN=php

# Redis on the default port, for the suites that expect one (the analyzer self-test, the identity check, the Redis cases of the
# guard and panel self-tests). The end-to-end suites start their own private instances.
REDIS_NOTE=""
if have redis-cli && [ "$(redis-cli -h 127.0.0.1 -p "$REDIS_PORT" ping 2>/dev/null)" = PONG ]; then
	echo "Redis: using the server that already answers on 127.0.0.1:$REDIS_PORT"
elif have redis-server; then
	redis-server --port "$REDIS_PORT" --bind 127.0.0.1 --save "" --appendonly no --dir "$WORK" > "$WORK/redis.log" 2>&1 &
	REDIS_PID=$!
	for _ in $(seq 1 50); do [ "$(redis-cli -h 127.0.0.1 -p "$REDIS_PORT" ping 2>/dev/null)" = PONG ] && break; sleep 0.1; done
	if [ "$(redis-cli -h 127.0.0.1 -p "$REDIS_PORT" ping 2>/dev/null)" = PONG ]; then
		echo "Redis: started a throw-away redis-server on 127.0.0.1:$REDIS_PORT"
	else
		REDIS_NOTE="redis-server did not start on port $REDIS_PORT"
		echo "Redis: $REDIS_NOTE"; cat "$WORK/redis.log"
	fi
else
	REDIS_NOTE="redis-server not installed"
	echo "Redis: not installed"
fi
echo

# ---- lint
for ver in 8.0 8.3 8.5; do
	found=0
	for i in "${!PHP_VERS[@]}"; do [ "${PHP_VERS[$i]}" = "$ver" ] && found=1; done
	[ "$found" = 1 ] || skip "php -l (PHP $ver)" "PHP $ver not installed"
done
# Required: at least one PHP 8.x.
HAVE_PHP8=0
for v in "${PHP_VERS[@]+"${PHP_VERS[@]}"}"; do case "$v" in 8.*) HAVE_PHP8=1 ;; esac; done
[ "$HAVE_PHP8" = 1 ] || required_missing "php -l (PHP 8.x)" yes "no PHP 8.x installed"
for i in "${!PHP_VERS[@]}"; do run_suite "php -l (PHP ${PHP_VERS[$i]})" yes lint_php "${PHP_BINS[$i]}"; done

if have python3; then run_suite "python compileall" yes python_compile; else skip "python compileall" "python3 not installed"; fi
run_suite "shell syntax (bash -n)" yes shell_syntax
if have shellcheck; then run_suite "shellcheck" yes shellcheck_all; else required_missing "shellcheck" yes "shellcheck not installed"; fi

if ! git rev-parse --verify -q "$BASE_REF" >/dev/null; then
	skip "version-check (VERSION, CHANGELOG)" "no $BASE_REF ref (git fetch origin master)"
elif ! git merge-base "$BASE_REF" HEAD >/dev/null 2>&1; then
	skip "version-check (VERSION, CHANGELOG)" "no merge base with $BASE_REF (shallow clone: git fetch --unshallow)"
else
	run_suite "version-check (VERSION, CHANGELOG)" yes version_check
fi

# ---- PHP self-tests, on every installed PHP version
for ver in 8.0 8.3 8.5; do
	found=0
	for i in "${!PHP_VERS[@]}"; do [ "${PHP_VERS[$i]}" = "$ver" ] && found=1; done
	[ "$found" = 1 ] || skip "PHP self-tests (PHP $ver)" "PHP $ver not installed"
done
[ "$HAVE_PHP8" = 1 ] || required_missing "PHP self-tests (PHP 8.x)" yes "no PHP 8.x installed"
for i in "${!PHP_VERS[@]}"; do
	b="${PHP_BINS[$i]}"; v="${PHP_VERS[$i]}"
	run_suite "guard self-test (PHP $v)" yes php_selftest "$b" scripts/guard-selftest.php
	run_suite "panel self-test (PHP $v)" yes php_selftest "$b" scripts/panel-selftest.php
	run_suite "logs pager self-test (PHP $v)" yes php_selftest "$b" scripts/logpage-selftest.php
	run_suite "logs index self-test (PHP $v)" yes php_selftest "$b" scripts/logindex-selftest.php
	run_suite "export self-test (PHP $v)" yes php_selftest "$b" scripts/export-selftest.php
	# 2026.12.22: cases, product-page detection, rule states and Undo; needs redis-server, like the redis self-test.
	if have redis-server; then
		run_suite "insights self-test (PHP $v)" yes php_selftest "$b" scripts/insights-selftest.php
	else
		required_missing "insights self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.36: Autopilot on a production-like week of logs, with a table of the bots it caught and the people it touched.
	if have redis-server; then
		run_suite "autopilot self-test (PHP $v)" yes php_selftest "$b" scripts/autopilot-selftest.php
	else
		required_missing "autopilot self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.36: the Block / allow menu: what is in force, warnings, the permanent block and every Undo.
	if have redis-server; then
		run_suite "block / allow menu self-test (PHP $v)" yes php_selftest "$b" scripts/quickmenu-selftest.php
	else
		required_missing "block / allow menu self-test (PHP $v)" yes "redis-server not installed"
	fi
	if have redis-server; then
		run_suite "redis self-test (PHP $v)" yes php_selftest "$b" scripts/redis-selftest.php
	else
		required_missing "redis self-test (PHP $v)" yes "redis-server not installed"
	fi
done
if [ -n "$PHP_MAIN" ]; then
	run_suite "reason-code docs up to date" yes "$PHP_MAIN" scripts/gen-reason-docs.php --check
else
	required_missing "reason-code docs up to date" yes "PHP not installed"
fi

# ---- shell self-tests
run_suite "job status self-test" yes bash scripts/jobstatus-selftest.sh
# 2026.12.18: one writer for the Request log index: the panel button, the SSH backfill and the per-minute worker at the same time.
run_suite "logs index: one writer (concurrent runs)" no bash scripts/logindex-writer-test.sh
run_suite "logrotate self-test" yes bash scripts/logrotate-selftest.sh
if have python3; then
	run_suite "test harness self-test" yes bash scripts/harness-selftest.sh
	run_suite "exposure-check self-test" yes bash scripts/exposure-check-selftest.sh
else
	skip "test harness self-test" "python3 not installed"
	skip "exposure-check self-test" "python3 not installed"
fi

# ---- Python: CI ran the analyzer self-test (with the PHP / Python decision parity) on Python 3.9, 3.11 and 3.13.
# Python 3.11 is required (production runs 3.11): the virtualenv from setup-dev.sh, else a python3.11 that has the packages.
PY_BINS=()
PY_VERS=()
for cand in "$VENV/bin/python" python3.9 python3.10 python3.11 python3.12 python3.13 python3.14 python3; do
	[ -x "$cand" ] || have "$cand" || continue
	v="$("$cand" -c 'import sys; print("%d.%d" % sys.version_info[:2])' 2>/dev/null)" || continue
	# For 3.11 a system interpreter without the packages must not shadow the virtualenv, and the virtualenv comes first.
	dup=0
	for seen in "${PY_VERS[@]+"${PY_VERS[@]}"}"; do [ "$seen" = "$v" ] && dup=1; done
	[ "$dup" = 1 ] && continue
	if [ "$v" = 3.11 ] && [ "$cand" != "$VENV/bin/python" ] && ! "$cand" -c 'import redis, numpy, sklearn' >/dev/null 2>&1; then
		continue
	fi
	PY_BINS+=("$cand")
	PY_VERS+=("$v")
done
for ver in 3.9 3.13; do
	found=0
	for i in "${!PY_VERS[@]}"; do [ "${PY_VERS[$i]}" = "$ver" ] && found=1; done
	[ "$found" = 1 ] || skip "analyzer self-test (Python $ver)" "Python $ver not installed"
done
found=0
for i in "${!PY_VERS[@]}"; do [ "${PY_VERS[$i]}" = 3.11 ] && found=1; done
[ "$found" = 1 ] || required_missing "analyzer self-test (Python 3.11, required)" no "no Python 3.11 with the analyzer packages ($VENV)"
for i in "${!PY_VERS[@]}"; do
	b="${PY_BINS[$i]}"; v="${PY_VERS[$i]}"
	label="Python $v"
	[ "$b" = "$VENV/bin/python" ] && label="Python $v venv"
	run_suite "access-log report self-test ($label)" yes "$b" -W error scripts/accesslog_selftest.py
	name="analyzer self-test ($label)"
	[ "$v" = 3.11 ] && name="analyzer self-test ($label, required)"
	if [ -n "$REDIS_NOTE" ]; then
		if [ "$v" = 3.11 ]; then required_missing "$name" no "$REDIS_NOTE"; else skip "$name" "$REDIS_NOTE"; fi
	elif ! "$b" -c 'import redis, numpy, sklearn' >/dev/null 2>&1; then
		if [ "$v" = 3.11 ]; then
			required_missing "$name" no "the analyzer packages are missing in $b"
		else
			skip "$name" "Python $v lacks the analyzer packages (pip install -r analyzer/requirements.txt)"
		fi
	else
		run_suite "$name" no "$b" analyzer/selftest.py
	fi
done
skip "Redis version matrix (5.0.14, 6.2.14, 7.4.1)" "only the installed redis-server ($(redis-server --version 2>/dev/null | sed -n 's/.*v=\([0-9.]*\).*/\1/p' || true)) is used here; CI built these from source"

# ---- end-to-end suites (each starts its own PHP server and private Redis)
e2e_needs_redis() {   # e2e_needs_redis NAME SCRIPT
	if ! have redis-server; then skip "$1" "redis-server not installed"; else run_suite "$1" no bash "$2"; fi
}
e2e_needs_redis "rules end to end" scripts/rules-e2e.sh
e2e_needs_redis "pipeline end to end" scripts/e2e-pipeline.sh
e2e_needs_redis "observe tokens end to end" scripts/observe-e2e.sh
e2e_needs_redis "order confirmation end to end" scripts/confirm-selftest.sh
# captcha.mode (2026.12.29): classic answers exactly as 2026.12.28 did, and the strong mode through the real request flow.
for suite in "classic CAPTCHA golden (2026.12.28):scripts/classic-golden.sh" "strong CAPTCHA request flow:scripts/strong-test.sh"; do
	if have redis-server && [ "$HAVE_PHP8" = 1 ]; then run_suite "${suite%%:*}" no bash "${suite#*:}"
	else required_missing "${suite%%:*}" no "needs PHP 8.x and redis-server"; fi
done
run_suite "data migration end to end" no bash scripts/data-migration-e2e.sh
run_suite "in-panel updater end to end" no bash scripts/update-e2e.sh
# The HTTP smoke test on its own sample install. Its browser part is left out here: the "panel layout" suite runs that test.
if ! have redis-server; then skip "panel smoke (HTTP, sample install)" "redis-server not installed"
else run_suite "panel smoke (HTTP, sample install)" no env GP_SMOKE_LAYOUT=0 bash scripts/panel-smoke.sh; fi
# The previous release comes out of git history, chosen by update-prev-e2e.sh itself: the newest commit whose VERSION is lower than
# this tree's (not merely different: a branch that lowered its VERSION still has the higher, never released one in its history).
# The size of the release ZIP (scripts/release-zip.py, as GitHub serves it). Over 2 MB is a soft limit, a WARNING row and never a FAIL
# (CLAUDE.md, docs/ui-roadmap.md): the updater takes up to 30 MB; only a host on PHP's default upload_max_filesize (2M) must raise it.
zip_size_row() {
	local name="release ZIP size (soft limit 2 MB)" bytes log
	selected "$name" yes || return 0
	log="$LOGS/release_ZIP_size.log"
	printf '%-44s ' "$name"
	if ! bytes="$(python3 "$ROOT/scripts/release-zip.py" "$ROOT" "$WORK/release-size.zip" 2>"$log")" || [ -z "$bytes" ]; then
		record "$name" FAIL "-" "the ZIP could not be built, log: test-results/logs/release_ZIP_size.log"; echo FAIL; return 0
	fi
	echo "$bytes bytes" >> "$log"
	if [ "$bytes" -gt 2097152 ]; then
		record "$name" WARNING "-" "$bytes bytes, over 2 MB: hosts on PHP's default upload_max_filesize (2M) must raise it and post_max_size before updating; say so in the PR"
		echo "WARNING  $bytes bytes"
	else
		record "$name" PASS "-" "$bytes bytes"
		echo "PASS     $bytes bytes"
	fi
}
zip_size_row
PREV_FOUND="$(bash scripts/update-prev-e2e.sh --print-prev 2>/dev/null | cut -d' ' -f1)"
if [ -n "$PREV_FOUND" ]; then
	run_suite "update from previous release ($PREV_FOUND)" no bash scripts/update-prev-e2e.sh
else
	skip "update from previous release" "no earlier release (a lower VERSION) in the git history (shallow clone: git fetch --unshallow)"
fi

# ---- HTTP: the dev router, the matrix, byte identity, monitor mode
if selected "HTTP matrix (dev router)" no; then
	if [ -n "$REDIS_NOTE" ]; then
		skip "HTTP matrix (dev router)" "$REDIS_NOTE"
		skip "byte identity, guard on / off" "$REDIS_NOTE"
	elif curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$HTTP_PORT/" 2>/dev/null; then
		record "HTTP matrix (dev router)" FAIL "-" "port $HTTP_PORT is already in use (set TEST_ALL_HTTP_PORT)"
		echo "HTTP matrix (dev router)                     FAIL     port $HTTP_PORT is already in use (set TEST_ALL_HTTP_PORT)"
		skip "byte identity, guard on / off" "the dev router could not start"
	else
		"$PHP_MAIN" -S "127.0.0.1:$HTTP_PORT" scripts/dev-router.php > "$WORK/dev-router.log" 2>&1 &
		DEV_PID=$!
		for _ in $(seq 1 50); do curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$HTTP_PORT/" 2>/dev/null && break; sleep 0.1; done
		run_suite "HTTP matrix (dev router)" no http_matrix
		run_suite "byte identity, guard on / off" no bash scripts/identity-check.sh "http://127.0.0.1:$HTTP_PORT"
		kill "$DEV_PID" 2>/dev/null; wait "$DEV_PID" 2>/dev/null; DEV_PID=""
	fi
elif selected "byte identity, guard on / off" no; then
	skip "byte identity, guard on / off" "needs the dev router of the HTTP matrix (select both)"
fi
run_suite "monitor mode is inert" no bash scripts/monitor-check.sh

# ---- real browsers (Playwright). Chromium is required (FAIL when missing); Firefox may be skipped.
if ! have node; then
	PW_NOTE="node not installed"
elif ! node -e "require('playwright')" >/dev/null 2>&1; then
	PW_NOTE="Playwright not installed"
else
	PW_NOTE=""
fi
name="browser challenge, http and https (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no node scripts/browser-test.js chromium
fi
name="strong CAPTCHA in the browser (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/strong-browser-test.sh; fi
# The bank page on another site: a cross-site POST without the token cookie, and the session flag of docs/16-ORDER-CONFIRMATION.md.
name="order confirmation in the browser (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/confirm-browser-test.sh chromium; fi
name="order confirmation in the browser (firefox)"
if [ -n "$PW_NOTE" ]; then skip "$name" "$PW_NOTE ($SETUP_HINT)"
elif ! selected "$name" no; then :
elif ! have redis-server; then skip "$name" "redis-server not installed"
elif ! browser_ok firefox; then skip "$name" "Playwright Firefox is not installed ($SETUP_HINT)"
else run_suite "$name" no bash scripts/confirm-browser-test.sh firefox; fi
name="guard pages on a phone (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/guard-phone-test.sh; fi
name="browser challenge, http and https (firefox)"
if [ -n "$PW_NOTE" ]; then skip "$name" "$PW_NOTE ($SETUP_HINT)"
elif ! selected "$name" no; then :
elif ! browser_ok firefox; then skip "$name" "Playwright Firefox is not installed ($SETUP_HINT)"
else run_suite "$name" no node scripts/browser-test.js firefox
fi
name="panel layout + UX in Chromium (1600 / 390 / 360 px)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/panel-layout-test.sh
fi
name="panel tables: header fit and alignment (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/panel-tables-test.sh
fi
name="Block / allow menu in Chromium (1440 / 360 px, no script)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/panel-quickmenu-test.sh
fi
name="Request log search in Chromium (index, AJAX, fallback)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite "$name" no bash scripts/panel-logsearch-test.sh
fi

# ---- real web servers: .github/ci/webserver-test.sh installs and reconfigures a system web server, so it runs here only
# where that server is already installed and the run has root.
for srv in apache ols; do
	if [ "$srv" = apache ]; then label="Apache 2.4 + mod_php"; bin=apache2; else label="OpenLiteSpeed"; bin=/usr/local/lsws/bin/lswsctrl; fi
	name="real web server: $label"
	if ! have "$bin" && [ ! -x "$bin" ]; then skip "$name" "$label not installed"
	elif [ "$(id -u)" != 0 ]; then skip "$name" "needs root (sudo bash .github/ci/webserver-test.sh $srv)"
	else run_suite "$name" no bash .github/ci/webserver-test.sh "$srv"
	fi
done

# ---- last: nothing was written into the repository
run_suite "working tree unchanged by the suites" yes tree_unchanged
run_suite "analyzer/ in the checkout unchanged by the suites" yes analyzer_unchanged

# ------------------------------------------------------------------ summary
summary() {
	local i w=5 pass=0 fail=0 skipped=0 warn=0 total
	for i in "${!NAMES[@]}"; do [ "${#NAMES[$i]}" -gt "$w" ] && w=${#NAMES[$i]}; done
	for i in "${!STATUS[@]}"; do
		case "${STATUS[$i]}" in PASS) pass=$((pass + 1)) ;; FAIL) fail=$((fail + 1)) ;; WARNING) warn=$((warn + 1)) ;; *) skipped=$((skipped + 1)) ;; esac
	done
	total=$(( $(date +%s) - RUN_START ))
	echo "Bot Guard test summary"
	echo "Run: $MODE, $(date -u '+%Y-%m-%d %H:%M UTC'), commit $(git rev-parse --short HEAD 2>/dev/null || echo unknown), VERSION $(tr -d '[:space:]' < VERSION), $(fmt_dur $((total * 1000))) in all"
	echo
	printf "%-${w}s  %-7s  %8s  %s\n" "Suite" "Result" "Duration" "Notes"
	printf "%-${w}s  %-7s  %8s  %s\n" "$(printf '%*s' "$w" '' | tr ' ' '-')" "-------" "--------" "-----"
	for i in "${!NAMES[@]}"; do
		printf "%-${w}s  %-7s  %8s  %s\n" "${NAMES[$i]}" "${STATUS[$i]}" "${DURS[$i]}" "${NOTES[$i]}"
	done
	echo
	echo "Totals: $pass PASS, $fail FAIL, $skipped SKIPPED, $warn WARNING (a SKIPPED suite did not run and is not a pass; a WARNING is no failure)."
	if [ "$fail" -gt 0 ]; then echo "Result: FAIL"; else echo "Result: no failures"; fi
}
echo
summary | tee "$OUT/summary.txt"
for s in "${STATUS[@]}"; do [ "$s" = FAIL ] && exit 1; done
exit 0
