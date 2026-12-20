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
PORT="${HARNESS_SELFTEST_PORT:-8198}"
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
mout="$(PATH="$T/bin:$PATH" bash "$T/scripts/monitor-check.sh" 8196 2>&1)"; mrc=$?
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
fresh_run() { (cd "$F" && env "$@" bash scripts/test-all.sh --quick --only '^(python compileall|analyzer/ in the checkout unchanged by the suites)$') > "$WORK/fresh.out" 2>&1; }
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
	UPD_OUT="$(RELEASE_ZIP_PAD_BYTES=1200000 UPDATE_PREV_E2E_PORT="${HARNESS_UPDATE_PORT:-8157}" bash "$REPO/scripts/update-prev-e2e.sh" 2>&1)"; urc=$?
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
