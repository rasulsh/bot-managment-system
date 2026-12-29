#!/usr/bin/env bash
# Run every test suite that can run on this machine and print one summary table.
#
#   bash scripts/test-all.sh            # full run (the default)
#   bash scripts/test-all.sh --quick    # fast suites only (lint, unit self-tests); the rest is listed as SKIPPED
#   bash scripts/test-all.sh -v         # also stream each suite's output (it is always kept in test-results/logs/)
#   bash scripts/test-all.sh --only REGEX   # only the suites whose name matches (the others are listed as SKIPPED)
#   bash scripts/test-all.sh --jobs N   # N suites at a time (default: the number of cores, at least 2); --jobs 1: one after another
#
# With --jobs 2 or more every suite runs in its own copy of the checkout, taken at the start, so that no suite sees the files of
# another; --jobs 1 runs them in the checkout itself. Either way each suite has its own ports (GV_TEST_PORT), temporary directory and
# Redis. The suites that measure time run alone after the others, then the two "unchanged" rows. The table is the same either way.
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
# TEST_ALL_REDIS_PORT (default 6379; a redis-server is started there when nothing answers; the suites that need "the default Redis",
# the panel and the analyzer self-tests, use it one at a time), TEST_ALL_JOBS (the default of --jobs).
# Needs bash 4+. No process substitution (it runs under restricted shells too).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 2

MODE=full
VERBOSE=0
ONLY=""
JOBS="${TEST_ALL_JOBS:-}"
while [ $# -gt 0 ]; do
	case "$1" in
		--quick) MODE=quick ;;
		--full) MODE=full ;;
		-v|--verbose) VERBOSE=1 ;;
		--only) shift; ONLY="${1:-}"; [ -n "$ONLY" ] || { echo "Usage: --only needs a regular expression" >&2; exit 2; } ;;
		-j|--jobs) shift; JOBS="${1:-none}" ;;
		--jobs=*) JOBS="${1#--jobs=}"; JOBS="${JOBS:-none}" ;;
		-h|--help) sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		*) echo "Unknown option: $1 (try --help)" >&2; exit 2 ;;
	esac
	shift
done

if [ -z "$JOBS" ]; then JOBS="$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo 2)"; [ "$JOBS" -ge 2 ] 2>/dev/null || JOBS=2; fi
case "$JOBS" in *[!0-9]*|0*|????*) echo "Usage: --jobs needs a number from 1 to 999" >&2; exit 2 ;; esac

OUT="$ROOT/test-results"
LOGS="$OUT/logs"
rm -rf "$LOGS"
mkdir -p "$LOGS"
WORK="$(mktemp -d)" || exit 1
REDIS_PORT="${TEST_ALL_REDIS_PORT:-6379}"
BASE_REF="${TEST_ALL_BASE:-origin/master}"
REDIS_PID=""
RUN_START="$(date +%s)"

cleanup() {
	local p
	for p in "${RUNNING_PID[@]+"${RUNNING_PID[@]}"}"; do kill -TERM -- "-$p" 2>/dev/null; done      # each suite is a process group of its own
	[ "${#RUNNING_PID[@]}" -eq 0 ] || sleep 1
	[ -n "$REDIS_PID" ] && kill "$REDIS_PID" 2>/dev/null
	rm -rf "$WORK"
}
RUNNING=()          # the jobs that run now, and the process (group) of each
RUNNING_PID=()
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

# The suites are first registered in the order of the table, then run (run_jobs). A job is one command; a row is one or more jobs.
JOB_ROW=()          # the index of its row in NAMES
JOB_LANE=()         # any: beside every other job; redis: uses the shared Redis, one at a time; alone: measures time, nothing else runs
JOB_WEIGHT=()       # about how long it takes (seconds): the longest start first, so that none is left for the end
JOB_PART=()         # the part of the suite, for a suite that is split
JOB_CMD=()          # the command, quoted for eval

# run_suite [-l LANE] [-w SECONDS] [-p PART] NAME QUICK(yes|no) COMMAND [ARGS...]: register a command (a function or a program) that runs
# from the root of the checkout in a subshell, its output in test-results/logs/<name>.log; PASS on exit 0, FAIL otherwise. With -p the
# command is one part of a suite: its parts, registered one after another, are one row and one log; one failed part fails the row.
run_suite() {
	local lane=any weight=5 part="" name quick row
	while :; do
		case "$1" in -l) lane="$2" ;; -w) weight="$2" ;; -p) part="$2" ;; *) break ;; esac
		shift 2
	done
	name="$1"; quick="$2"
	shift 2
	row=$((${#NAMES[@]} - 1))
	if [ -z "$part" ] || [ "$row" -lt 0 ] || [ "${NAMES[$row]}" != "$name" ]; then
		selected "$name" "$quick" || return 0
		record "$name" PENDING "-" ""
		row=$((${#NAMES[@]} - 1))
	elif [ "${STATUS[$row]}" != PENDING ]; then return 0
	fi
	JOB_ROW+=("$row"); JOB_LANE+=("$lane"); JOB_WEIGHT+=("$weight"); JOB_PART+=("$part"); JOB_CMD+=("$(printf '%q ' "$@")")
}

log_of() { echo "$LOGS/$(tr -c 'A-Za-z0-9._-' '_' <<<"$1" | sed 's/_*$//').log"; }

# Every job gets its own block of 30 ports in 20000-31999 (below the range the system takes client ports from), one that nothing
# listens in. A suite takes its web servers from +0, its Redis from +10 and "nothing listens here" from +16; with_redis uses +20.
PORT_NEXT=$(($$ % 400))
PORT_BLOCK=0
port_block() {
	local tries=0
	while [ "$tries" -lt 400 ]; do
		PORT_BLOCK=$((20000 + PORT_NEXT * 30))
		PORT_NEXT=$(((PORT_NEXT + 1) % 400)); tries=$((tries + 1))
		block_free "$PORT_BLOCK" && return 0
	done
	return 1
}
block_free() {
	local p hex=""
	if [ -r /proc/net/tcp ]; then
		for ((p = $1; p < $1 + 30; p++)); do hex="$hex|$(printf '%04X' "$p")"; done
		! cat /proc/net/tcp /proc/net/tcp6 2>/dev/null | awk '{ print $2 }' | grep -qE ":(${hex#|})\$"
	else
		for ((p = $1; p < $1 + 30; p++)); do (: < "/dev/tcp/127.0.0.1/$p") 2>/dev/null && return 1; done
		return 0
	fi
}

# What a suite may not change in the checkout it runs in: git status, logs/ and analyzer/ (scripts/lib-treestate.sh).
tree_listing() {   # tree_listing DIR FILE-PREFIX
	(cd "$1" && git status --porcelain > "$2-status" 2>&1; git status --porcelain --ignored -- logs > "$2-logs" 2>&1)
	tree_state "$1/analyzer" > "$2-analyzer"
}

# In the background, for job $1 with its ports from $2: its own checkout (--jobs 1: the checkout), the command, what it changed there.
# The exit code and the milliseconds go to $WORK/<job>/rc, last: the job is over when that file is there.
job_main() {
	local d="$WORK/$1" tree="$ROOT" what t0 t1 rc
	mkdir -p "$d/t"
	export GV_TEST_PORT="$2" TMPDIR="$d/t"
	if [ "$JOBS" -gt 1 ]; then tree="$d/tree"; cp -a "$WORK/tree" "$tree" || { echo "ERROR: could not copy the checkout" > "$d/log"; echo "1 0" > "$d/rc"; return; }; fi
	tree_listing "$tree" "$d/before"
	t0="$(now_ms)"
	( set +m; ROOT="$tree"; cd "$tree" && eval "${JOB_CMD[$1]}" ) > "$d/log" 2>&1 </dev/null
	rc=$?
	t1="$(now_ms)"
	tree_listing "$tree" "$d/after"
	for what in status logs analyzer; do cmp -s "$d/before-$what" "$d/after-$what" || diff "$d/before-$what" "$d/after-$what" > "$d/changed-$what"; done
	rm -rf "$d/tree" "$d/t"
	echo "$rc $((t1 - t0))" > "$d/rc.new"; mv "$d/rc.new" "$d/rc"
}

start_job() {
	port_block || { echo "ERROR: no free block of ports between 20000 and 31999" >&2; exit 1; }
	mkdir -p "$WORK/$1"
	set -m                    # a process group of its own, so that an interrupted run can stop the suite with everything it started
	job_main "$1" "$PORT_BLOCK" &
	RUNNING+=("$1"); RUNNING_PID+=("$!")
	set +m
}

# Take the finished jobs out of RUNNING; a row whose jobs are all over gets its result.
reap_jobs() {
	local k j pid keep=() keep_pid=()
	for k in "${!RUNNING[@]}"; do
		j="${RUNNING[$k]}"; pid="${RUNNING_PID[$k]}"
		if [ -f "$WORK/$j/rc" ]; then :
		elif kill -0 "$pid" 2>/dev/null; then keep+=("$j"); keep_pid+=("$pid"); continue
		elif [ ! -f "$WORK/$j/rc" ]; then echo "ERROR: the suite was killed" >> "$WORK/$j/log"; echo "137 0" > "$WORK/$j/rc"
		fi
		wait "$pid" 2>/dev/null
		kill -TERM -- "-$pid" 2>/dev/null      # a server that the suite left behind (in its process group)
		finish_row "${JOB_ROW[$j]}"
	done
	RUNNING=("${keep[@]+"${keep[@]}"}"); RUNNING_PID=("${keep_pid[@]+"${keep_pid[@]}"}")
}

finish_row() {
	local row="$1" name="${NAMES[$1]}" log rc=0 ms=0 r m j jobs=() failed=""
	for j in "${!JOB_ROW[@]}"; do
		[ "${JOB_ROW[$j]}" = "$row" ] || continue
		[ -f "$WORK/$j/rc" ] || return 0
		jobs+=("$j")
	done
	log="$(log_of "$name")"
	: > "$log"
	for j in "${jobs[@]}"; do
		read -r r m < "$WORK/$j/rc"
		[ -z "${JOB_PART[$j]}" ] || printf '== %s: exit %s, %s\n' "${JOB_PART[$j]}" "$r" "$(fmt_dur "$m")" >> "$log"
		cat "$WORK/$j/log" >> "$log"
		ms=$((ms + m))
		if [ "$r" -ne 0 ]; then rc="$r"; failed="$failed${JOB_PART[$j]:+ ${JOB_PART[$j]}}"; fi
	done
	DURS[row]="$(fmt_dur "$ms")"
	printf '%-44s ' "$name"
	if [ "$rc" -eq 0 ]; then
		# A suite that passed but had to leave one of its checks out says which, on a line "SKIPPED-PART: ...".
		STATUS[row]=PASS; NOTES[row]="$(sed -n 's/^SKIPPED-PART: //p' "$log" | head -n 1)"
		printf 'PASS     %s\n' "${DURS[$row]}"
	else
		STATUS[row]=FAIL; NOTES[row]="exit $rc${failed:+ in$failed}, log: test-results/logs/$(basename "$log")"
		printf 'FAIL     %s (exit %s%s)\n' "${DURS[$row]}" "$rc" "${failed:+ in$failed}"
	fi
	if [ "$VERBOSE" = 1 ]; then sed 's/^/    | /' "$log"
	elif [ "$rc" -ne 0 ]; then
		echo "    --- last 40 lines of $(basename "$log") ---"
		for j in "${jobs[@]}"; do      # of a split suite, those of the parts that failed
			read -r r m < "$WORK/$j/rc"
			[ "$r" -eq 0 ] || tail -n 40 "$WORK/$j/log" | sed 's/^/    | /'
		done
		echo "    ---"
	fi
}

run_jobs() {
	local order=() left=() j k busy started
	[ "${#JOB_ROW[@]}" -gt 0 ] || return 0
	if [ "$JOBS" -eq 1 ]; then
		for j in "${!JOB_ROW[@]}"; do
			start_job "$j"
			while [ "${#RUNNING[@]}" -gt 0 ]; do sleep 0.05; reap_jobs; done
		done
		return 0
	fi
	# One copy of the checkout for the whole run: what is edited meanwhile does not reach half of the suites.
	mkdir "$WORK/tree"
	(cd "$ROOT" && tar --exclude=./test-results --exclude=./node_modules -cf - .) | tar --no-same-owner -xpf - -C "$WORK/tree" || { echo "ERROR: could not copy the checkout to $WORK" >&2; exit 1; }
	[ ! -d "$ROOT/node_modules" ] || ln -s "$ROOT/node_modules" "$WORK/tree/node_modules"
	while read -r _ j; do [ -z "$j" ] || order+=("$j"); done <<<"$(for j in "${!JOB_ROW[@]}"; do [ "${JOB_LANE[$j]}" = alone ] || echo "${JOB_WEIGHT[$j]} $j"; done | sort -s -k1,1nr)"
	while [ "${#order[@]}" -gt 0 ] || [ "${#RUNNING[@]}" -gt 0 ]; do
		left=(); started=0
		for j in "${order[@]+"${order[@]}"}"; do
			busy=0
			if [ "${JOB_LANE[$j]}" = redis ]; then for k in "${RUNNING[@]+"${RUNNING[@]}"}"; do [ "${JOB_LANE[$k]}" != redis ] || busy=1; done; fi
			if [ "$busy" = 1 ] || [ "${#RUNNING[@]}" -ge "$JOBS" ]; then left+=("$j"); else start_job "$j"; started=1; fi
		done
		order=("${left[@]+"${left[@]}"}")
		[ "$started" = 1 ] || sleep 0.1
		reap_jobs
	done
	for j in "${!JOB_ROW[@]}"; do
		[ "${JOB_LANE[$j]}" = alone ] || continue
		start_job "$j"
		while [ "${#RUNNING[@]}" -gt 0 ]; do sleep 0.05; reap_jobs; done
	done
}

# run_now NAME QUICK FUNCTION: a check of the run itself, here and now, after every suite.
run_now() {
	local name="$1" log t0 rc
	selected "$1" "$2" || return 0
	log="$(log_of "$name")"
	printf '%-44s ' "$name"
	t0="$(now_ms)"
	"$3" > "$log" 2>&1; rc=$?
	if [ "$rc" -eq 0 ]; then
		record "$name" PASS "$(fmt_dur $(($(now_ms) - t0)))" ""
		printf 'PASS     %s\n' "${DURS[${#DURS[@]} - 1]}"
	else
		record "$name" FAIL "$(fmt_dur $(($(now_ms) - t0)))" "exit $rc, log: test-results/logs/$(basename "$log")"
		printf 'FAIL     %s (exit %s)\n' "${DURS[${#DURS[@]} - 1]}" "$rc"
		sed 's/^/    | /' "$log" | tail -n 40
	fi
}

# ------------------------------------------------------------------ the suites
PHP_ERR=(-d display_errors=1 -d error_reporting=-1)

lint_php() {
	local bin="$1" out rc
	find . \( -name '*.php' -o -name '*.tpl' \) -not -path './.git/*' -not -path './test-results/*' -not -path '*/node_modules/*' -print0 > "$TMPDIR/php-files"
	echo "php -l with $("$bin" -r 'echo PHP_VERSION;') on $(tr -cd '\0' < "$TMPDIR/php-files" | wc -c) files"
	out="$(xargs -0 -n 1 -P 4 "$bin" -l < "$TMPDIR/php-files" 2>&1)"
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

# with_redis COMMAND [ARGS...]: with a Redis of its own on GV_TEST_PORT + 20, for a suite whose copy of the guard or the panel would
# otherwise use the shared one: scripts/config.dev.php, test_redis_port (scripts/lib-treecopy.sh) and REDIS_ARGS point to it.
with_redis() {
	local port=$((GV_TEST_PORT + 20)) pid rc
	if ! have redis-server; then "$@"; return; fi
	mkdir -p "$TMPDIR/redis"
	redis-server --port "$port" --bind 127.0.0.1 --save "" --appendonly no --dir "$TMPDIR/redis" > "$TMPDIR/redis/log" 2>&1 &
	pid=$!
	for _ in $(seq 1 100); do [ "$(redis-cli -h 127.0.0.1 -p "$port" ping 2>/dev/null)" = PONG ] && break; sleep 0.1; done
	GV_TEST_REDIS_PORT="$port" REDIS_ARGS="-h 127.0.0.1 -p $port" "$@"; rc=$?
	kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null
	return "$rc"
}

# with_router COMMAND [ARGS...]: with the dev router of this checkout (scripts/dev-router.php) on GV_TEST_PORT.
with_router() {
	local pid rc
	"${PHP_MAIN:-php}" -S "127.0.0.1:$GV_TEST_PORT" scripts/dev-router.php > "$TMPDIR/dev-router.log" 2>&1 &
	pid=$!
	for _ in $(seq 1 100); do curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$GV_TEST_PORT/" 2>/dev/null && break; sleep 0.1; done
	"$@"; rc=$?
	kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null
	return "$rc"
}

http_matrix() {
	local rc=0 rows
	# Row 20 runs scripts/verify-e2e.py with `python3`, which needs the analyzer packages (redis): use the 3.11 venv
	# from setup-dev.sh when it is there, otherwise a python3 without them reports "Redis is not reachable".
	local path="$PATH"
	[ -x "$VENV/bin/python3" ] && path="$VENV/bin:$PATH"
	PATH="$path" bash scripts/guard-test.sh "http://127.0.0.1:$GV_TEST_PORT" > "$TMPDIR/matrix.txt" || rc=$?
	cat "$TMPDIR/matrix.txt"
	# Every row is asserted by the script itself; the row count guards against a script that silently stops printing cases.
	rows="$(grep -cE '^[0-9]+[a-z]? ' "$TMPDIR/matrix.txt")"
	echo "matrix rows: $rows (at least 30 expected), guard-test.sh exit $rc"
	[ "$rc" -eq 0 ] || return 1
	[ "$rows" -ge 30 ] || { echo "FAIL: only $rows matrix rows"; return 1; }
	grep -q 'All asserted rows gave the expected answer' "$TMPDIR/matrix.txt" || { echo "FAIL: the closing line is missing"; return 1; }
}

byte_identity() { bash scripts/identity-check.sh "http://127.0.0.1:$GV_TEST_PORT"; }

browser_ok() {   # browser_ok chromium|firefox: Playwright can launch it
	node -e "require('playwright')['$1'].launch().then(b => b.close()).then(() => process.exit(0), () => process.exit(1))" >/dev/null 2>&1
}

# The checkout is listed before and after every suite (tree_listing above; scripts/lib-treestate.sh): git status, logs/ and analyzer/ with
# the content of every file a release carries and the size and time of git-ignored state; bytecode caches and the times of directories
# aside, so the __pycache__/ that the first compileall creates in a fresh checkout is not a change. A suite keeps the analyzer's state
# (row store, daily totals, snapshot, markers, models) in its own temporary directory, so state left in analyzer/ by a real install or an
# earlier run can never change a result. With --jobs 2 or more a suite is judged by its own copy of the checkout, so a change names the
# suite that made it however many ran at that time; the checkout itself is then compared before and after the whole run.
# shellcheck source=scripts/lib-treestate.sh
source "$ROOT/scripts/lib-treestate.sh"

changed_by() {   # changed_by status|logs|analyzer: "== <suite>" and the difference, for every suite that changed it; false when none did
	local j rc=1
	for j in "${!JOB_ROW[@]}"; do
		[ -s "$WORK/$j/changed-$1" ] || continue
		echo "== ${NAMES[${JOB_ROW[$j]}]}"; [ -z "${JOB_PART[$j]}" ] || echo "   (part ${JOB_PART[$j]})"
		cat "$WORK/$j/changed-$1"
		rc=0
	done
	return "$rc"
}

analyzer_unchanged() {
	if changed_by analyzer > "$WORK/changed"; then
		echo "FAIL: these suites wrote into analyzer/ in the checkout (analyzer/ before / after each suite: the SHA-256 of every file a release carries, the size and time of git-ignored files, every path; __pycache__/ and *.pyc aside):"
		cat "$WORK/changed"
		return 1
	fi
	if ! cmp -s "$WORK/before-analyzer" "$WORK/after-analyzer"; then
		echo "FAIL: analyzer/ changed during the run, but no suite changed it in the checkout it ran in: it was edited meanwhile, or a suite wrote there by an absolute path:"
		diff "$WORK/before-analyzer" "$WORK/after-analyzer"
		return 1
	fi
	echo "analyzer/ in the checkout is the same before and after every suite"
}

tree_unchanged() {
	local rc=0
	if changed_by status > "$WORK/changed"; then
		echo "FAIL: these suites changed the working tree (git status --porcelain before / after each suite):"; cat "$WORK/changed"; rc=1
	elif ! cmp -s "$WORK/before-status" "$WORK/after-status"; then
		echo "FAIL: the working tree changed during the run (git status --porcelain before / after). Files were edited or committed while the run was going, or a suite wrote there by an absolute path:"
		diff "$WORK/before-status" "$WORK/after-status"; rc=1
	fi
	if changed_by logs > "$WORK/changed"; then
		echo "FAIL: these suites wrote into logs/ (git status --porcelain --ignored -- logs before / after each suite):"; cat "$WORK/changed"; rc=1
	elif ! cmp -s "$WORK/before-logs" "$WORK/after-logs"; then
		echo "FAIL: logs/ changed during the run (git status --porcelain --ignored -- logs before / after):"
		diff "$WORK/before-logs" "$WORK/after-logs"; rc=1
	fi
	[ "$rc" -ne 0 ] || echo "git status and logs/ are the same as before the run"
	return "$rc"
}

# ------------------------------------------------------------------ start
echo "Bot Guard test run: $MODE, $(date -u '+%Y-%m-%d %H:%M UTC'), commit $(git rev-parse --short HEAD 2>/dev/null || echo unknown), VERSION $(tr -d '[:space:]' < VERSION)"
if [ "$JOBS" -eq 1 ]; then echo "Suites: one after another"; else echo "Suites: $JOBS at a time, each in its own copy of the checkout"; fi
echo "Logs: test-results/logs/   Summary: test-results/summary.txt"
echo
export GIT_OPTIONAL_LOCKS=0          # git status only reads (it would rewrite the index)
tree_listing "$ROOT" "$WORK/before"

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
	run_suite -l alone "guard self-test (PHP $v)" yes php_selftest "$b" scripts/guard-selftest.php
	run_suite -l redis -w 40 "panel self-test (PHP $v)" yes php_selftest "$b" scripts/panel-selftest.php
	run_suite "logs pager self-test (PHP $v)" yes php_selftest "$b" scripts/logpage-selftest.php
	run_suite -l alone "logs index self-test (PHP $v)" yes php_selftest "$b" scripts/logindex-selftest.php
	run_suite "export self-test (PHP $v)" yes php_selftest "$b" scripts/export-selftest.php
	# 2026.12.44: the queries of the Export page; kills a query after 2 seconds, so it is on its own.
	run_suite -l alone "export queries self-test (PHP $v)" yes php_selftest "$b" scripts/queries-selftest.php
	# 2026.12.38: the real download of an IP feed, against a TLS server on this machine (the panel self-test replaces it).
	run_suite "feed download self-test (PHP $v)" yes php_selftest "$b" scripts/feed-transport-selftest.php
	# 2026.12.39: the call to an outside CAPTCHA service, with curl and without, against a server that refuses HTTP/1.0.
	run_suite "CAPTCHA service call self-test (PHP $v)" yes php_selftest "$b" scripts/captypes-post-selftest.php
	# 2026.12.22: cases, product-page detection, rule states and Undo; needs redis-server, like the redis self-test.
	if have redis-server; then
		run_suite "insights self-test (PHP $v)" yes php_selftest "$b" scripts/insights-selftest.php
	else
		required_missing "insights self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.36: Autopilot on a production-like week of logs, with a table of the bots it caught and the people it touched.
	if have redis-server; then
		run_suite -w 45 "autopilot self-test (PHP $v)" yes php_selftest "$b" scripts/autopilot-selftest.php
	else
		required_missing "autopilot self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.40: the next CAPTCHA type for who solved one and carried on, on 25 days of a shop: how many people see a second one.
	if have redis-server; then
		run_suite -w 90 "autopilot next CAPTCHA self-test (PHP $v)" yes php_selftest "$b" scripts/autopilot-next-selftest.php
	else
		required_missing "autopilot next CAPTCHA self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.42: the reading allowance, simulated for customers, heavy readers, shared addresses, scrapers and price watchers.
	if have redis-server; then
		run_suite -w 60 "reading allowance self-test (PHP $v)" yes php_selftest "$b" scripts/allowance-selftest.php
	else
		required_missing "reading allowance self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.39: the CAPTCHA types in the panel: keys, numbers, who solved one and carried on, and what an old solve still says.
	if have redis-server; then
		run_suite -w 8 "CAPTCHA types panel self-test (PHP $v)" yes php_selftest "$b" scripts/captypes-panel-selftest.php
	else
		required_missing "CAPTCHA types panel self-test (PHP $v)" yes "redis-server not installed"
	fi
	# 2026.12.36: the Block / allow menu: what is in force, warnings, the permanent block and every Undo.
	if have redis-server; then
		run_suite -w 8 "block / allow menu self-test (PHP $v)" yes php_selftest "$b" scripts/quickmenu-selftest.php
	else
		required_missing "block / allow menu self-test (PHP $v)" yes "redis-server not installed"
	fi
	if have redis-server; then
		run_suite -l alone "redis self-test (PHP $v)" yes php_selftest "$b" scripts/redis-selftest.php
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
run_suite -l alone "job status self-test" yes bash scripts/jobstatus-selftest.sh
# 2026.12.18: one writer for the Request log index: the panel button, the SSH backfill and the per-minute worker at the same time.
run_suite -l alone "logs index: one writer (concurrent runs)" no bash scripts/logindex-writer-test.sh
run_suite "logrotate self-test" yes bash scripts/logrotate-selftest.sh
if have python3; then
	run_suite -w 38 "test harness self-test" yes with_redis bash scripts/harness-selftest.sh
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
		run_suite -l redis -w 65 "$name" no "$b" analyzer/selftest.py
	fi
done
skip "Redis version matrix (5.0.14, 6.2.14, 7.4.1)" "only the installed redis-server ($(redis-server --version 2>/dev/null | sed -n 's/.*v=\([0-9.]*\).*/\1/p' || true)) is used here; CI built these from source"

# ---- end-to-end suites (each starts its own PHP server and private Redis)
e2e_needs_redis() {   # e2e_needs_redis NAME SCRIPT
	if ! have redis-server; then skip "$1" "redis-server not installed"; else run_suite -w 10 "$1" no bash "$2"; fi
}
e2e_needs_redis "rules end to end" scripts/rules-e2e.sh
e2e_needs_redis "pipeline end to end" scripts/e2e-pipeline.sh
e2e_needs_redis "observe tokens end to end" scripts/observe-e2e.sh
e2e_needs_redis "order confirmation end to end" scripts/confirm-selftest.sh
# captcha.mode (2026.12.29): classic answers exactly as 2026.12.28 did, and the strong mode through the real request flow.
for suite in "classic CAPTCHA golden (2026.12.28):scripts/classic-golden.sh" "strong CAPTCHA request flow:scripts/strong-test.sh" "CAPTCHA types request flow, rollback:scripts/captypes-test.sh" "reading allowance request flow:scripts/allowance-test.sh" "check inside Android apps, request flow, index, rollback:scripts/appcheck-test.sh"; do
	if have redis-server && [ "$HAVE_PHP8" = 1 ]; then run_suite "${suite%%:*}" no bash "${suite#*:}"
	else required_missing "${suite%%:*}" no "needs PHP 8.x and redis-server"; fi
done
# 2026.12.46: the page over the CAPTCHA budget and the support message; who could not solve the CAPTCHA (panel, index, update and rollback).
for suite in "CAPTCHA budget page, support message:budget" "CAPTCHA not solved: the list, update, rollback:list"; do
	if have redis-server && [ "$HAVE_PHP8" = 1 ]; then run_suite "${suite%:*}" no bash scripts/captcha-help-test.sh "${suite##*:}"
	else required_missing "${suite%:*}" no "needs PHP 8.x and redis-server"; fi
done
run_suite "data migration end to end" no with_redis bash scripts/data-migration-e2e.sh
run_suite -w 10 "in-panel updater end to end" no with_redis bash scripts/update-e2e.sh
# The HTTP smoke test on its own sample install. Its browser part is left out here: the "panel layout" suite runs that test.
if ! have redis-server; then skip "panel smoke (HTTP, sample install)" "redis-server not installed"
else run_suite -w 15 "panel smoke (HTTP, sample install)" no env GP_SMOKE_LAYOUT=0 bash scripts/panel-smoke.sh; fi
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
	run_suite "update from previous release ($PREV_FOUND)" no with_redis bash scripts/update-prev-e2e.sh
else
	skip "update from previous release" "no earlier release (a lower VERSION) in the git history (shallow clone: git fetch --unshallow)"
fi

# ---- HTTP: the matrix, byte identity (each with its own dev router), monitor mode
if [ -n "$REDIS_NOTE" ]; then
	skip "HTTP matrix (dev router)" "$REDIS_NOTE"
	skip "byte identity, guard on / off" "$REDIS_NOTE"
else
	run_suite -w 10 "HTTP matrix (dev router)" no with_redis with_router http_matrix
	run_suite "byte identity, guard on / off" no with_redis with_router byte_identity
fi
run_suite "monitor mode is inert" no with_redis bash scripts/monitor-check.sh

# About how long the parts of the two split browser suites take (seconds): only the order in which they start depends on it.
part_weight() {
	case "$1" in
		shell) echo 83 ;; desktop-*) echo 65 ;; ux-*) echo 57 ;; layout-roles) echo 17 ;; layout-*) echo 52 ;;
		phones-*) echo 26 ;; *) echo 10 ;;
	esac
}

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
else run_suite -w 15 "$name" no with_redis node scripts/browser-test.js chromium
fi
name="strong CAPTCHA in the browser (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite -w 85 "$name" no bash scripts/strong-browser-test.sh; fi
# 2026.12.39: several types at once, with stand-ins for ARCaptcha, Turnstile and reCAPTCHA: the visitor's pages, and the panel's.
for suite in "CAPTCHA types in the browser (chromium):scripts/captypes-browser-test.sh" "CAPTCHA types in the panel (chromium, 1440 / 360 px):scripts/captypes-panel-test.sh" "check inside Android apps, simulated WebView (chromium):scripts/appcheck-browser-test.sh" \
	"CAPTCHA budget page (chromium, 1440 / 360 px):scripts/captcha-help-test.sh browser"; do
	name="${suite%:*}"
	if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
	elif ! selected "$name" no; then :
	elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
	elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
	else run_suite -w 45 "$name" no bash ${suite##*:}; fi   # unquoted: a script and its argument
done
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
else run_suite -w 18 "$name" no with_redis node scripts/browser-test.js firefox
fi
name="panel layout + UX in Chromium (1600 / 390 / 360 px)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else for part in $(bash scripts/panel-layout-test.sh --list); do run_suite -w "$(part_weight "$part")" -p "$part" "$name" no with_redis bash scripts/panel-layout-test.sh --part "$part"; done
fi
name="panel tables: header fit and alignment (chromium)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else for part in $(bash scripts/panel-tables-test.sh --list); do run_suite -w "$(part_weight "$part")" -p "$part" "$name" no bash scripts/panel-tables-test.sh --part "$part"; done
fi
name="Block / allow menu in Chromium (1440 / 360 px, no script)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! have redis-server; then required_missing "$name" no "redis-server not installed"
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite -w 20 "$name" no bash scripts/panel-quickmenu-test.sh
fi
name="Request log search in Chromium (index, AJAX, fallback)"
if [ -n "$PW_NOTE" ]; then required_missing "$name" no "$PW_NOTE"
elif ! selected "$name" no; then :
elif ! browser_ok chromium; then required_missing "$name" no "Playwright Chromium is not installed or does not start"
else run_suite -w 20 "$name" no with_redis bash scripts/panel-logsearch-test.sh
fi

# ---- real web servers: .github/ci/webserver-test.sh installs and reconfigures a system web server, so it runs here only
# where that server is already installed and the run has root.
for srv in apache ols; do
	if [ "$srv" = apache ]; then label="Apache 2.4 + mod_php"; bin=apache2; else label="OpenLiteSpeed"; bin=/usr/local/lsws/bin/lswsctrl; fi
	name="real web server: $label"
	if ! have "$bin" && [ ! -x "$bin" ]; then skip "$name" "$label not installed"
	elif [ "$(id -u)" != 0 ]; then skip "$name" "needs root (sudo bash .github/ci/webserver-test.sh $srv)"
	else run_suite -l alone "$name" no bash .github/ci/webserver-test.sh "$srv"
	fi
done

# ---- last: nothing was written into the repository
run_jobs
tree_listing "$ROOT" "$WORK/after"
run_now "working tree unchanged by the suites" yes tree_unchanged
run_now "analyzer/ in the checkout unchanged by the suites" yes analyzer_unchanged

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
