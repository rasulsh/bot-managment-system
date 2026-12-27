#!/usr/bin/env bash
# Self-test of the test harness itself (audit LOG-16 / LOG-17): the HTTP matrix must FAIL when a row is wrong, and the end-to-end scripts must
# leave an operator's own guard.off alone, and test-all.sh's "analyzer/ in the checkout unchanged" row must ignore bytecode caches
# (__pycache__/, *.pyc) but see every real change, and "update from previous release" must pick the newest LOWER VERSION in the history,
# and a release ZIP over 2 MB must install and be a WARNING, never a FAIL.
# Throw-away directories, git repositories and a throw-away Python server only.
#   bash scripts/harness-selftest.sh
set -uo pipefail
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d)"
PID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
PASS=0; FAIL=0
ok() { if [ "$2" = 1 ]; then echo "PASS  $1"; PASS=$((PASS + 1)); else echo "FAIL  $1"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 1; else echo 0; fi; }

# A server that answers 200 to everything: row 1 of the matrix (no User-Agent) is documented to be 403 when enforced.
cat > "$WORK/s.py" <<'PY'
import http.server, sys
class H(http.server.BaseHTTPRequestHandler):
    def _r(self):
        self.send_response(200); self.send_header('Content-Length', '2'); self.end_headers(); self.wfile.write(b'ok')
    do_GET = do_POST = do_HEAD = _r
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
PY
PORT="${HARNESS_SELFTEST_PORT:-${GV_TEST_PORT:-8198}}"
python3 "$WORK/s.py" "$PORT" & PID=$!
for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done
out="$(bash "$REPO/scripts/guard-test.sh" "http://127.0.0.1:$PORT" 2>&1)"; rc=$?
ok "guard-test.sh exits non-zero when a row is wrong (it always exited 0)" "$(yes_if [ "$rc" -ne 0 ])"
ok "...and names the failing row and what it expected" "$(grep -q "FAIL  1 GET / with no User-Agent: got '200', expected '403'" <<<"$out" && echo 1 || echo 0)"
GV_MATRIX_ASSERT=0 bash "$REPO/scripts/guard-test.sh" "http://127.0.0.1:$PORT" >/dev/null 2>&1; rc2=$?
ok "GV_MATRIX_ASSERT=0 keeps the old print-only behaviour (for a deployment in monitor mode)" "$(yes_if [ "$rc2" -eq 0 ])"
kill "$PID" 2>/dev/null; wait "$PID" 2>/dev/null; PID=""

# An existing guard.off survives identity-check.sh (the trap used to delete it).
T="$WORK/tree"; mkdir -p "$T/scripts"
cp "$REPO/scripts/identity-check.sh" "$T/scripts/"
printf 'stopped by the operator\n' > "$T/guard.off"
bash "$T/scripts/identity-check.sh" "http://127.0.0.1:1" >/dev/null 2>&1
ok "identity-check.sh puts the operator's guard.off back (content unchanged)" "$(yes_if [ "$(cat "$T/guard.off" 2>/dev/null)" = 'stopped by the operator' ])"
ok "...and leaves no 'saved' copy behind" "$(yes_if test -z "$(find "$T" -name 'guard.off.saved-*')")"
# And the same for rules-e2e.sh's cleanup trap.
grep -q 'guard.off.saved' "$REPO/scripts/rules-e2e.sh" && grep -q 'mv "$SAVED_OFF" "$ROOT/guard.off"' "$REPO/scripts/rules-e2e.sh"
ok "rules-e2e.sh saves and restores guard.off the same way" "$(yes_if [ $? -eq 0 ])"
# monitor-check.sh gives up with an error when its server never answers (it used to sleep 1 second and carry on).
cp "$REPO/scripts/monitor-check.sh" "$REPO/scripts/guard-test.sh" "$REPO/scripts/dev-router.php" "$REPO/scripts/config.dev.php" "$T/scripts/"
mkdir -p "$T/bin"; printf '#!/bin/sh\nexit 1\n' > "$T/bin/php"; chmod +x "$T/bin/php"      # a php that dies at once: the server never comes up
mout="$(PATH="$T/bin:$PATH" bash "$T/scripts/monitor-check.sh" "$((${GV_TEST_PORT:-8195} + 1))" 2>&1)"; mrc=$?
ok "monitor-check.sh fails with an error when its test server does not come up" "$(grep -q 'test server did not start' <<<"$mout" && [ "$mrc" -ne 0 ] && echo 1 || echo 0)"

# The row "analyzer/ in the checkout unchanged by the suites" of test-all.sh (scripts/lib-treestate.sh). In a fresh checkout the first
# compileall creates analyzer/__pycache__/, which changes the time of analyzer/ itself: that failed the first full run in every new
# container (2026.12.08). A bytecode cache must not count as a change; an edit of a tracked file must, also one that keeps the size and time.
# shellcheck source=scripts/lib-treestate.sh
source "$REPO/scripts/lib-treestate.sh"
G="$WORK/st"; A="$G/analyzer"; OLD='2001-02-03 04:05:06'
mkdir -p "$A/sub"
printf '__pycache__/\n*.pyc\nanalyzer/.lastrun-*\nanalyzer/rowstore/\n' > "$G/.gitignore"
printf 'X = 1\n' > "$A/mod.py"; printf 'Y = 2\n' > "$A/sub/other.py"; printf 'state\n' > "$A/.lastrun-nightly"
git -C "$G" init -q && git -C "$G" add -A
touch -d "$OLD" "$A/mod.py" "$A/sub/other.py" "$A/.lastrun-nightly" "$A/sub" "$A"
tree_state "$A" > "$WORK/st-0"
ok "tree_state lists a tracked file by its SHA-256, git-ignored state by size and time, a folder by its path" \
	"$(grep -qx "mod.py f sha256 $(sha256sum < "$A/mod.py" | cut -d' ' -f1)" "$WORK/st-0" && grep -q '^\.lastrun-nightly f 6 bytes, modified .* (git-ignored)$' "$WORK/st-0" && grep -qx 'sub d' "$WORK/st-0" && echo 1 || echo 0)"
python3 -m compileall -q "$A" >/dev/null
printf 'stale' > "$A/legacy.pyc"
ok "compileall created analyzer/__pycache__/ and analyzer/sub/__pycache__/ and changed the time of analyzer/ (the fixture is real)" \
	"$([ -d "$A/__pycache__" ] && [ -d "$A/sub/__pycache__" ] && [ "$(stat -c %Y "$A")" != "$(date -d "$OLD" +%s)" ] && echo 1 || echo 0)"
tree_state "$A" > "$WORK/st-1"
ok "a new __pycache__/ (and a *.pyc) does not count as a change of analyzer/" "$(yes_if cmp -s "$WORK/st-0" "$WORK/st-1")"
touch "$A" "$A/sub"; tree_state "$A" > "$WORK/st-1"
ok "...nor does a new modification time of a folder alone" "$(yes_if cmp -s "$WORK/st-0" "$WORK/st-1")"
printf 'X = 2\n' > "$A/mod.py"; touch -d "$OLD" "$A/mod.py"   # the same size and the same time: only the content differs
tree_state "$A" > "$WORK/st-2"
diff "$WORK/st-0" "$WORK/st-2" > "$WORK/st-2.diff"   # not piped: diff exits 1 on a difference, and this script runs with pipefail
ok "an edit of a tracked .py file counts as a change, also with the same size and modification time, and names the file" \
	"$([ "$(stat -c '%s %Y' "$A/mod.py")" = "6 $(date -d "$OLD" +%s)" ] && ! cmp -s "$WORK/st-0" "$WORK/st-2" && grep -q '^> mod\.py f sha256 ' "$WORK/st-2.diff" && echo 1 || echo 0)"
printf 'X = 1\n' > "$A/mod.py"; tree_state "$A" > "$WORK/st-2"
ok "...and putting the content back is no change again" "$(yes_if cmp -s "$WORK/st-0" "$WORK/st-2")"
strict=1
check_change() {   # check_change WHAT DO UNDO: DO changes analyzer/ (the listing must differ), UNDO puts it back (the same listing again)
	eval "$2"; tree_state "$A" > "$WORK/st-x"
	if cmp -s "$WORK/st-0" "$WORK/st-x"; then echo "  not seen as a change: $1"; strict=0; fi
	eval "$3"; tree_state "$A" > "$WORK/st-x"
	if ! cmp -s "$WORK/st-0" "$WORK/st-x"; then echo "  fixture not restored after: $1"; strict=0; fi
}
check_change "a tracked file in a subfolder edited" 'printf "Y = 3\n" >> "$A/sub/other.py"' 'printf "Y = 2\n" > "$A/sub/other.py"'
check_change "a tracked file deleted" 'rm "$A/sub/other.py"' 'printf "Y = 2\n" > "$A/sub/other.py"'
check_change "a tracked file replaced by a symbolic link" 'rm "$A/mod.py"; ln -s sub/other.py "$A/mod.py"' 'rm "$A/mod.py"; printf "X = 1\n" > "$A/mod.py"'
check_change "a new file that is not git-ignored" 'printf "Z = 1\n" > "$A/new.py"' 'rm "$A/new.py"'
check_change "new git-ignored state (row store)" 'mkdir "$A/rowstore"; printf "row\n" > "$A/rowstore/2026-12-18.jsonl"' 'rm -r "$A/rowstore"'
check_change "git-ignored state rewritten" 'printf "state2\n" > "$A/.lastrun-nightly"' 'printf "state\n" > "$A/.lastrun-nightly"; touch -d "$OLD" "$A/.lastrun-nightly"'
check_change "git-ignored state touched" 'touch "$A/.lastrun-nightly"' 'touch -d "$OLD" "$A/.lastrun-nightly"'
check_change "a new empty folder" 'mkdir "$A/daily"' 'rmdir "$A/daily"'
ok "every other change of analyzer/ still counts (tracked edit, delete, symbolic link; new file; state; new folder)" "$strict"

# The same through test-all.sh itself, in a fresh tree (no __pycache__/ anywhere): its compileall row, then its analyzer/ row.
F="$WORK/fresh"; mkdir -p "$F/scripts" "$F/analyzer/sub"
cp "$REPO/scripts/test-all.sh" "$REPO/scripts/lib-treestate.sh" "$F/scripts/"; cp "$REPO/VERSION" "$F/"
printf '__pycache__/\n*.pyc\n/test-results/\n' > "$F/.gitignore"
printf 'X = 1\n' > "$F/analyzer/mod.py"; printf 'Y = 2\n' > "$F/analyzer/sub/other.py"
git -C "$F" init -q && git -C "$F" add -A
touch -d "$OLD" "$F/analyzer/mod.py" "$F/analyzer/sub" "$F/analyzer"
cp -a "$F" "$WORK/fresh3"          # the same fresh tree again, for --jobs 3 below
FRESH_JOBS=1
fresh_run() { (cd "$F" && env "$@" bash scripts/test-all.sh --jobs "$FRESH_JOBS" --quick --only '^(python compileall|analyzer/ in the checkout unchanged by the suites)$') > "$WORK/fresh.out" 2>&1; }
row() {   # row NAME: PASS, FAIL or SKIPPED, from the summary of the last fresh_run
	awk -v n="$1" 'index($0, n "  ") == 1 { r = substr($0, length(n) + 1); split(r, f, " "); print f[1]; exit }' "$F/test-results/summary.txt"
}
AROW='analyzer/ in the checkout unchanged by the suites'
fresh_run; frc=$?
ok "test-all.sh in a fresh tree: its compileall creates analyzer/__pycache__/ and the analyzer/ row PASSes (it failed every first run)" \
	"$([ "$frc" -eq 0 ] && [ -d "$F/analyzer/__pycache__" ] && [ "$(row 'python compileall')" = PASS ] && [ "$(row "$AROW")" = PASS ] && echo 1 || echo 0)"
[ "$frc" -eq 0 ] || sed 's/^/    | /' "$WORK/fresh.out"
# A "compileall" that also edits a tracked file (keeping its size and time) must fail the row, naming the suite and the file.
rm -rf "$F/test-results" "$F/analyzer/__pycache__" "$F/analyzer/sub/__pycache__"
mkdir -p "$F/bin"
printf '#!/bin/sh\ncase "$*" in *compileall*) "%s" "$@" || exit; printf "X = 2\\n" > analyzer/mod.py; touch -d "%s" analyzer/mod.py ;; *) exec "%s" "$@" ;; esac\n' \
	"$(command -v python3)" "$OLD" "$(command -v python3)" > "$F/bin/python3"
chmod +x "$F/bin/python3"
fresh_run PATH="$F/bin:$PATH"; frc=$?
flog="$F/test-results/logs/analyzer__in_the_checkout_unchanged_by_the_suites.log"
ok "...and a suite there that edits a tracked .py file (same size and time) FAILs the row, naming the suite and the file" \
	"$([ "$frc" -ne 0 ] && grep -qx 'X = 2' "$F/analyzer/mod.py" && [ "$(row "$AROW")" = FAIL ] && grep -qx '== python compileall' "$flog" && grep -q '^> mod\.py f sha256 ' "$flog" && echo 1 || echo 0)"

# The same with several suites at a time: each runs in its own copy of the checkout, and the row still names the suite that wrote there.
# The checkout itself is untouched.
F="$WORK/fresh3"; FRESH_JOBS=3; fresh_run; frc=$?
ok "test-all.sh --jobs 3 in a fresh tree: both rows PASS and the checkout has no __pycache__/ (the suite ran in a copy)" \
	"$([ "$frc" -eq 0 ] && [ ! -d "$F/analyzer/__pycache__" ] && [ "$(row 'python compileall')" = PASS ] && [ "$(row "$AROW")" = PASS ] && echo 1 || echo 0)"
[ "$frc" -eq 0 ] || sed 's/^/    | /' "$WORK/fresh.out"
fresh_run PATH="$WORK/fresh/bin:$PATH"; frc=$?
flog="$F/test-results/logs/analyzer__in_the_checkout_unchanged_by_the_suites.log"
ok "...a suite there that edits a tracked .py file FAILs the row, naming the suite and the file; the checkout keeps its content" \
	"$([ "$frc" -ne 0 ] && grep -qx 'X = 1' "$F/analyzer/mod.py" && [ "$(row "$AROW")" = FAIL ] && grep -qx '== python compileall' "$flog" && grep -q '^> mod\.py f sha256 ' "$flog" && echo 1 || echo 0)"

# The runner of test-all.sh on suites of its own (its list of suites replaced by the ones below): at most N at a time and really at the same
# time, the shared Redis for one at a time, "alone" alone and last; each job its own ports and temporary directory; the table in the order of
# the list with one row for a split suite; a failed part, a killed suite and a suite that writes into the checkout named; --jobs 1 one by one.
cat > "$WORK/suites" <<'SUITES'
job() {   # job NAME SECONDS COMMAND: notes its start and end with the time, its ports and its temporary directory
	local rc
	echo "start $1 $(now_ms) $GV_TEST_PORT $TMPDIR" >> "$FX_EVENTS"; sleep "$2"; eval "$3"; rc=$?; echo "end $1 $(now_ms)" >> "$FX_EVENTS"; return "$rc"
}
run_suite "first" yes job first 0.6 'touch "$TMPDIR/mine"; [ "$(ls "$TMPDIR")" = mine ]'
run_suite -l alone "timing" yes job timing 0.4 true
skip "left out" "not installed"
run_suite -l redis -w 9 "shared one" yes job shared1 0.5 true
run_suite -l redis -w 9 "shared two" yes job shared2 0.5 'echo "SKIPPED-PART: half of it"'
for p in a b c; do run_suite -w 7 -p "$p" "split" yes job "split-$p" 0.4 "echo part-$p; [ '$p' != \"\$FX_BAD\" ]"; done
run_suite "writer" yes job writer 0.4 '[ -z "$FX_WRITE" ] || { echo x > new-file; echo y > logs/x.log; echo z >> analyzer/mod.py; }'
run_suite "killed" yes job killed 0.2 '[ -z "$FX_KILL" ] || kill -9 -- "-$(ps -o pgid= -p "$BASHPID" | tr -d " ")"'
SUITES
from="$(grep -n '^# ---- lint$' "$REPO/scripts/test-all.sh" | cut -d: -f1)"; to="$(grep -n '^run_jobs$' "$REPO/scripts/test-all.sh" | cut -d: -f1)"
RUNS=0
runner() {   # runner "VAR=value ..." OPTIONS: a run in a new tree ($F) of the suites above
	local vars="$1"; shift
	RUNS=$((RUNS + 1)); F="$WORK/run$RUNS"; EVENTS="$F.events"; : > "$EVENTS"
	mkdir -p "$F/scripts" "$F/analyzer" "$F/logs"
	cp "$REPO/scripts/lib-treestate.sh" "$F/scripts/"; cp "$REPO/VERSION" "$F/"
	printf '/test-results/\nlogs/\n' > "$F/.gitignore"; printf 'X = 1\n' > "$F/analyzer/mod.py"
	{ head -n "$from" "$REPO/scripts/test-all.sh"; cat "$WORK/suites"; tail -n "+$to" "$REPO/scripts/test-all.sh"; } > "$F/scripts/test-all.sh"
	git -C "$F" init -q && git -C "$F" add -A
	# shellcheck disable=SC2086  # none, one or more assignments
	(cd "$F" && env FX_EVENTS="$EVENTS" FX_BAD= FX_WRITE= FX_KILL= $vars bash scripts/test-all.sh "$@") > "$F.out" 2>&1
}
names() { sed -n '/^---/,/^$/p' "$F/test-results/summary.txt" | sed '1d;$d' | sed 's/  .*//' | tr '\n' '|'; }
WANT='first|timing|left out|shared one|shared two|split|writer|killed|working tree unchanged by the suites|analyzer/ in the checkout unchanged by the suites|'
cat > "$WORK/overlap.py" <<'PY'
# The most jobs at one time; 1 when the two that use the shared Redis overlapped; 1 when anything overlapped or followed "timing".
import sys
ev = [line.split() for line in open(sys.argv[1])]
s = {e[1]: int(e[2]) for e in ev if e[0] == 'start'}
e = {x[1]: int(x[2]) for x in ev if x[0] == 'end'}
others = [n for n in s if n != 'timing']
print(max(sum(1 for n in s if s[n] <= t < e[n]) for t in s.values()),
      int(s['shared1'] < e['shared2'] and s['shared2'] < e['shared1']),
      int(s['timing'] < max(e[n] for n in others)))
PY
overlap() { python3 -I "$WORK/overlap.py" "$EVENTS"; }
runner "" --jobs 3; rrc=$?; seen="$(overlap)"
ok "test-all.sh --jobs 3: three jobs at a time, never more; the shared Redis one at a time; a suite that measures time alone, after the others ($seen)" "$(yes_if [ "$rrc $seen" = '0 3 0 0' ])"
[ "$rrc" -eq 0 ] || sed 's/^/    | /' "$F.out"
ok "...the table has every row once, in the order of the list, and the note of a part left out" \
	"$([ "$(names)" = "$WANT" ] && grep -qE '^shared two +PASS +[0-9.]+s +half of it$' "$F/test-results/summary.txt" && grep -qE '^left out +SKIPPED +- +not installed$' "$F/test-results/summary.txt" && echo 1 || echo 0)"
ok "...the three parts of a split suite are one row and one log, in order" "$(yes_if [ "$(grep -E '^(== |part-)' "$F/test-results/logs/split.log" | sed 's/:.*//' | tr '\n' ' ')" = '== a part-a == b part-b == c part-c ' ])"
ok "...every job has its own block of ports and its own temporary directory" \
	"$(yes_if [ "$(awk '$1 == "start" { if (($4 - 20000) % 30) bad = 1; p[$4] = 1; t[$5] = 1; n++ } END { print length(p) == n && length(t) == n && !bad ? "yes" : "no" }' "$EVENTS")" = yes ])"
ok "...and nothing is left in the checkout but test-results/" "$(yes_if [ -z "$(git -C "$F" status --porcelain | grep -v '^A ')" ])"
runner "" --jobs 1; rrc=$?
ok "test-all.sh --jobs 1: one job at a time in the order of the list, the same table" \
	"$([ "$rrc" -eq 0 ] && [ "$(names)" = "$WANT" ] && [ "$(awk '$1 == "start" { printf "%s ", $2 }' "$EVENTS")" = 'first timing shared1 shared2 split-a split-b split-c writer killed ' ] && [ "$(overlap | cut -d' ' -f1)" = 1 ] && echo 1 || echo 0)"
runner FX_BAD=b --jobs 3; rrc=$?
ok "a failed part FAILs the row of its suite and is named; exit code 1, no other row fails" \
	"$([ "$rrc" -eq 1 ] && grep -qE '^split +FAIL +[0-9.]+s +exit 1 in b, log: ' "$F/test-results/summary.txt" && grep -q '^Totals: 8 PASS, 1 FAIL, 1 SKIPPED' "$F/test-results/summary.txt" && echo 1 || echo 0)"
runner FX_KILL=1 --jobs 3; rrc=$?
ok "a suite that is killed is a FAIL, not a hang" "$([ "$rrc" -eq 1 ] && grep -qE '^killed +FAIL ' "$F/test-results/summary.txt" && grep -q '^Totals: 8 PASS, 1 FAIL, 1 SKIPPED' "$F/test-results/summary.txt" && echo 1 || echo 0)"
for n in 3 1; do
	runner FX_WRITE=1 --jobs "$n"; rrc=$?
	wt="$F/test-results/logs/working_tree_unchanged_by_the_suites.log"; at="$F/test-results/logs/analyzer__in_the_checkout_unchanged_by_the_suites.log"
	ok "--jobs $n: a suite that writes into the working tree, logs/ and analyzer/ FAILs both \"unchanged\" rows, which name that suite only" \
		"$([ "$rrc" -eq 1 ] && [ "$(grep -h '^== ' "$wt" "$at" | tr '\n' ' ')" = '== writer == writer == writer ' ] && grep -q '^> ?? new-file$' "$wt" && grep -q '^> !! logs/' "$wt" && grep -q '^> mod\.py f sha256 ' "$at" \
			&& grep -q '^Totals: 7 PASS, 2 FAIL, 1 SKIPPED' "$F/test-results/summary.txt" && echo 1 || echo 0)"
done
bad=""
for a in "--jobs 0" "--jobs x" "--jobs" "--jobs=-1" "--jobs=" "-j 1.5"; do
	# shellcheck disable=SC2086  # an option and its value
	(cd "$F" && bash scripts/test-all.sh $a) > /dev/null 2>&1; [ $? -eq 2 ] || bad="$bad [$a]"
done
ok "--jobs without a whole number from 1 up is a usage error (exit 2)${bad:+: not$bad}" "$(yes_if [ -z "$bad" ])"
F="$WORK/fresh"

# The previous release of "update from previous release" (update-prev-e2e.sh --print-prev, which also names test-all.sh's row): the newest
# commit whose VERSION is LOWER than this tree's. A branch that lowered its VERSION (2026.12.11 -> 2026.12.08, merged first) still has the
# higher, never released one in its history; "different" picked it, and updating from it is a downgrade the updater does not apply.
R="$WORK/rel"; mkdir -p "$R/scripts"
cp "$REPO/scripts/update-prev-e2e.sh" "$REPO/scripts/test-all.sh" "$REPO/scripts/lib-treestate.sh" "$R/scripts/"
printf '/test-results/\n' > "$R/.gitignore"
gitr() { git -C "$R" -c user.name=selftest -c user.email=selftest@localhost "$@"; }
setv() { printf '%s\n' "$1" > "$R/VERSION" && gitr add -A && gitr commit -q -m "VERSION $1"; }
prev() { bash "$R/scripts/update-prev-e2e.sh" --print-prev 2>/dev/null; }
gitr init -q && setv 2026.11.57 && setv 2026.12.07; c07="$(gitr rev-parse HEAD)"
setv 2026.12.08
ok "update-prev-e2e.sh --print-prev: after a plain bump (2026.12.07 -> 2026.12.08) the previous release is 2026.12.07" "$(yes_if [ "$(prev)" = "2026.12.07 $c07" ])"
setv 2026.12.11; setv 2026.12.08
ok "...on a branch that lowered its VERSION (2026.12.07 -> 2026.12.11 -> 2026.12.08) still 2026.12.07, not the never released 2026.12.11" \
	"$(yes_if [ "$(prev)" = "2026.12.07 $c07" ])"
printf '2026.11.01\n' > "$R/VERSION"
ok "...and nothing (exit 1) when no commit has a lower VERSION" "$(prev > "$WORK/prev.out"; rc=$?; [ "$rc" -eq 1 ] && [ ! -s "$WORK/prev.out" ] && echo 1 || echo 0)"
printf '2026.12.08\n' > "$R/VERSION"
(cd "$R" && bash scripts/test-all.sh --quick --only '^none$') > "$WORK/rel.out" 2>&1
ok "test-all.sh names its row after that release: 'update from previous release (2026.12.07)'" \
	"$(yes_if grep -qE '^update from previous release \(2026\.12\.07\) +SKIPPED ' "$R/test-results/summary.txt")"

# Release ZIP size (2026.12.10): over 2 MB is a soft warning, never a failure (CLAUDE.md). The update test runs its PHP with 32M upload
# limits, so a 3 MB ZIP is installed by the previous release's updater (and the test says WARNING); test-all.sh shows a WARNING row.
cp "$REPO/scripts/release-zip.py" "$F/scripts/"
size_run() { (cd "$F" && env "$@" bash scripts/test-all.sh --quick --only '^release ZIP size') > "$WORK/size.out" 2>&1; }
ZROW='release ZIP size (soft limit 2 MB)'
size_run RELEASE_ZIP_PAD_BYTES=3200000; src=$?
ok "test-all.sh: a 3 MB release ZIP is a WARNING row with its size, the run has 0 FAIL and exits 0" \
	"$([ "$src" -eq 0 ] && [ "$(row "$ZROW")" = WARNING ] && grep -qE '^release ZIP size \(soft limit 2 MB\) +WARNING +- +3[0-9]{6} bytes, over 2 MB' "$F/test-results/summary.txt" \
		&& grep -q '^Totals: 0 PASS, 0 FAIL, .* 1 WARNING' "$F/test-results/summary.txt" && grep -q '^Result: no failures' "$F/test-results/summary.txt" && echo 1 || echo 0)"
[ "$src" -eq 0 ] || sed 's/^/    | /' "$WORK/size.out"
size_run; src=$?
ok "...and a small one is a PASS row (0 WARNING)" "$([ "$src" -eq 0 ] && [ "$(row "$ZROW")" = PASS ] && grep -q ', 0 WARNING' "$F/test-results/summary.txt" && echo 1 || echo 0)"
if bash "$REPO/scripts/update-prev-e2e.sh" --print-prev >/dev/null 2>&1; then
	UPD_OUT="$(RELEASE_ZIP_PAD_BYTES=1200000 UPDATE_PREV_E2E_PORT="${HARNESS_UPDATE_PORT:-$((${GV_TEST_PORT:-8155} + 2))}" bash "$REPO/scripts/update-prev-e2e.sh" 2>&1)"; urc=$?
	zb="$(sed -n 's/^release ZIP: \([0-9]*\) bytes$/\1/p' <<<"$UPD_OUT")"
	ok "update-prev-e2e.sh: a release ZIP over 3 MB ($zb bytes) is staged and applied by the previous release's updater (32M upload limits) and only WARNs" \
		"$([ "$urc" -eq 0 ] && [ "${zb:-0}" -gt 3145728 ] && grep -q '^PASS .*updater and staged$' <<<"$UPD_OUT" && grep -q '^PASS .*passes the health check in a fresh request' <<<"$UPD_OUT" \
			&& grep -q '^WARNING  the release ZIP is [0-9]* bytes, over 2 MB' <<<"$UPD_OUT" && ! grep -q '^FAIL' <<<"$UPD_OUT" && echo 1 || echo 0)"
	[ "$urc" -eq 0 ] || sed 's/^/    | /' <<<"$UPD_OUT" | tail -15
	ok "...its PHP server is started with upload_max_filesize = post_max_size = 32M (that process only)" \
		"$(yes_if grep -q -- '-d upload_max_filesize=32M -d post_max_size=32M -S ' "$REPO/scripts/update-prev-e2e.sh")"
else
	echo "SKIP  update-prev-e2e.sh with a 3 MB ZIP: no earlier release in the git history (git fetch --unshallow)"
fi
# update-e2e.sh uploads fixture ZIPs of the whole tree (as large as a release ZIP): its PHP server takes the same limits (2026.12.15).
ok "update-e2e.sh: its PHP server is started with upload_max_filesize = post_max_size = 32M too (that process only)" \
	"$(yes_if grep -q -- '-d upload_max_filesize=32M -d post_max_size=32M -S ' "$REPO/scripts/update-e2e.sh")"

echo
echo "PASS $PASS  FAIL $FAIL"
[ "$FAIL" -eq 0 ]
