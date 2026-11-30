#!/usr/bin/env bash
# Self-test for scripts/guard-logrotate.sh: compression, retention, the size
# cap, the .last-rotate marker and reading settings from the guard config.
# Uses temporary directories only. Exit 0 when everything passes.
set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ROT="$REPO/scripts/guard-logrotate.sh"
PASS=0
FAIL=0
ok() { if [ "$2" = 1 ]; then echo "PASS  $1"; PASS=$((PASS + 1)); else echo "FAIL  $1"; FAIL=$((FAIL + 1)); fi; }
yes_if() { if "$@"; then echo 1; else echo 0; fi; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
# The job status files must not land in the repository's analyzer/ directory.
export GV_JOBSTATUS_DIR="$WORK/status"; mkdir -p "$GV_JOBSTATUS_DIR"

day() { date -d "$1 days ago" +%Y%m%d; }
mkfile() {   # <path> <age in days> <size in KiB>
	head -c "$(( $3 * 1024 ))" /dev/urandom | base64 > "$1"
	touch -d "$2 days ago" "$1"
}

# --- 1. compression and retention (environment overrides) ---------------------
L="$WORK/logs1"; mkdir -p "$L"
TODAY="guard-$(date +%Y%m%d).jsonl"
echo '{"a":1}' > "$L/$TODAY"
mkfile "$L/guard-$(day 1).jsonl" 1 4
mkfile "$L/guard-$(day 3).jsonl.gz" 3 4
mkfile "$L/guard-$(day 20).jsonl.gz" 20 4
ln -s /etc/passwd "$L/guard-$(day 5).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" GV_RETENTION_DAYS=10 GV_MAX_MB=0 bash "$ROT" > "$WORK/out1" 2>&1
ok "exit 0" "$(yes_if [ $? -eq 0 ])"
ok "a finished day is gzipped" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a ! -e "$L/guard-$(day 1).jsonl")"
ok "today's file is not touched" "$(yes_if [ -f "$L/$TODAY" ])"
ok "an archive inside the retention window is kept" "$(yes_if [ -f "$L/guard-$(day 3).jsonl.gz" ])"
ok "an archive older than the retention window is deleted" "$(yes_if [ ! -e "$L/guard-$(day 20).jsonl.gz" ])"
ok "a symlink named like a log is left alone" "$(yes_if [ -L "$L/guard-$(day 5).jsonl" ])"
ok "the run writes a valid .last-rotate marker" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["deleted"]==1 and d["compressed"]==1 and d["retention_days"]==10 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"
ok "no temp marker is left behind" "$(yes_if [ ! -e "$L/.last-rotate.tmp" ])"

# --- 2. size cap: oldest archives go first, today's file never ----------------
L="$WORK/logs2"; mkdir -p "$L"
mkfile "$L/$TODAY" 0 300
for n in 2 3 4 5 6; do mkfile "$L/guard-$(day "$n").jsonl.gz" "$n" 400; done
GV_PHP=/nonexistent GV_LOG_DIR="$L" GV_RETENTION_DAYS=60 GV_MAX_MB=2 bash "$ROT" > "$WORK/out2" 2>&1
total=$(find "$L" -maxdepth 1 -type f -name 'guard-*' -printf '%s\n' | awk '{s+=$1} END {print s+0}')
ok "the logs fit under the cap afterwards ($total bytes <= 2 MiB)" "$(yes_if [ "$total" -le 2097152 ])"
ok "the oldest archives were deleted" "$(yes_if [ ! -e "$L/guard-$(day 6).jsonl.gz" ])"
ok "the newest archive was kept" "$(yes_if [ -f "$L/guard-$(day 2).jsonl.gz" ])"
ok "today's file was kept" "$(yes_if [ -f "$L/$TODAY" ])"
ok "the marker counts the capped archives" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["capped"]>=1 and d["over_cap"]==0 and d["max_mb"]==2 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"

# --- 3. live files alone over the cap: reported, not deleted ------------------
L="$WORK/logs3"; mkdir -p "$L"
mkfile "$L/$TODAY" 0 1500
GV_PHP=/nonexistent GV_LOG_DIR="$L" GV_MAX_MB=1 bash "$ROT" > "$WORK/out3" 2>&1
ok "an over-cap live file is reported" "$(grep -q 'WARNING: the uncompressed log files alone exceed' "$WORK/out3" && echo 1 || echo 0)"
ok "and kept" "$(yes_if [ -f "$L/$TODAY" ])"
ok "the marker says over_cap" "$(python3 -c 'import json,sys; sys.exit(0 if json.load(open(sys.argv[1]))["over_cap"]==1 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"

# --- 4. settings from the guard config (config.php + overlay through PHP) ------
if command -v php >/dev/null 2>&1; then
	L="$WORK/logs4"; mkdir -p "$L"
	mkfile "$L/guard-$(day 4).jsonl.gz" 4 4
	mkfile "$L/guard-$(day 2).jsonl.gz" 2 4
	cat > "$WORK/config.php" <<PHP
<?php return array('secret' => 'x', 'log_dir' => '$L', 'log_retention_days' => 3, 'log_max_mb' => 7);
PHP
	GV_CONFIG="$WORK/config.php" bash "$ROT" > "$WORK/out4" 2>&1
	ok "log_dir and log_retention_days are read from the guard config" "$(yes_if test ! -e "$L/guard-$(day 4).jsonl.gz" -a -f "$L/guard-$(day 2).jsonl.gz")"
	ok "log_max_mb is read from the guard config" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["max_mb"]==7 and d["retention_days"]==3 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"
	cat > "$WORK/config-bad.php" <<PHP
<?php return array('secret' => 'x', 'log_dir' => '$L', 'log_retention_days' => 'forever');
PHP
	GV_CONFIG="$WORK/config-bad.php" bash "$ROT" > "$WORK/out5" 2>&1
	ok "an invalid retention value falls back to 60" "$(grep -q 'older than 60 days' "$WORK/out5" && echo 1 || echo 0)"
else
	echo "SKIP  settings from the guard config (php not available)"
fi

# --- 5. a finished day is compressed at the next run, whatever the time zones say ------------------------------------------------
# The guard names its file by PHP's date. When that date is AHEAD of the shell's (a Tehran PHP on a UTC host, from 20:30 UTC), the
# shell's "today" file is already finished; the old script treated it as live and compressed nothing until the next day.
L="$WORK/logs5"; mkdir -p "$L"
printf '{"a":1}\n' > "$L/guard-$(day -1).jsonl"          # the guard's date: tomorrow by the shell's clock; it is the live file
mkfile "$L/guard-$(day 0).jsonl" 0 8                      # the shell's today: finished by the guard's clock
touch -d "3 hours ago" "$L/guard-$(day 0).jsonl"
mkfile "$L/guard-$(day 1).jsonl" 1 8
GV_PHP=/nonexistent GV_LOG_DIR="$L" GV_RETENTION_DAYS=60 bash "$ROT" > "$WORK/out6" 2>&1
ok "a finished day that is 'today' by the shell's clock but older than the newest file is gzipped" "$(yes_if test -f "$L/guard-$(day 0).jsonl.gz" -a ! -e "$L/guard-$(day 0).jsonl")"
ok "yesterday is gzipped too" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a ! -e "$L/guard-$(day 1).jsonl")"
ok "the newest file (the live one) is never touched" "$(yes_if test -f "$L/guard-$(day -1).jsonl")"
ok "the archive is a valid gzip" "$(yes_if gzip -t "$L/guard-$(day 0).jsonl.gz")"
ok "no temporary archive is left" "$(yes_if test -z "$(find "$L" -maxdepth 1 -name '*.tmp')")"
ok "the marker reports the live file and no failures" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["failures"]==0 and d["compressed"]==2 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"
ok "the job result says which file was live" "$(grep -q 'compressed 2 file' "$WORK/out6" && echo 1 || echo 0)"

# A day still being written (idle for less than the threshold) is left for the next run and reported.
L="$WORK/logs6"; mkdir -p "$L"
printf '{"a":1}\n' > "$L/guard-$(day 0).jsonl"
printf '{"b":2}\n' > "$L/guard-$(day 1).jsonl"           # finished, but written to just now (a request in flight at midnight)
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out7" 2>&1
ok "a finished day written to a moment ago is not compressed yet" "$(yes_if test -f "$L/guard-$(day 1).jsonl")"
ok "and the run says so" "$(grep -q 'left for the next run' "$WORK/out7" && echo 1 || echo 0)"

# --- 6. never two copies of a day (audit LOG-15), and a day written to after it was archived loses nothing -----------------------
L="$WORK/logs7"; mkdir -p "$L"
printf '{"n":1}\n{"n":2}\n' > "$L/guard-$(day 2).jsonl"
gzip -c "$L/guard-$(day 2).jsonl" > "$L/guard-$(day 2).jsonl.gz"          # an interrupted run: archive written and renamed, plain file not yet removed
touch -d "2 hours ago" "$L/guard-$(day 2).jsonl"
printf '{"n":3}\n' > "$L/guard-$(day 3).jsonl.gz.tmp"                      # a half-written archive from an earlier crash
touch -d "2 hours ago" "$L/guard-$(day 3).jsonl.gz.tmp"
printf '{"x":0}\n' > "$L/guard-$(day 0).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out8" 2>&1
ok "archive and plain file both present: the plain file is removed, the archive kept" "$(yes_if test -f "$L/guard-$(day 2).jsonl.gz" -a ! -e "$L/guard-$(day 2).jsonl")"
ok "...and the archive still holds each row exactly once" "$([ "$(zcat "$L/guard-$(day 2).jsonl.gz" | wc -l)" -eq 2 ] && echo 1 || echo 0)"
ok "a stale half-written .gz.tmp is removed" "$(yes_if test ! -e "$L/guard-$(day 3).jsonl.gz.tmp")"

L="$WORK/logs8"; mkdir -p "$L"
printf '{"n":1}\n' | gzip -c > "$L/guard-$(day 2).jsonl.gz"               # compressed once ...
touch -d "5 hours ago" "$L/guard-$(day 2).jsonl.gz"
printf '{"n":2}\n' > "$L/guard-$(day 2).jsonl"                            # ... and written to again afterwards
touch -d "2 hours ago" "$L/guard-$(day 2).jsonl"
printf '{"x":0}\n' > "$L/guard-$(day 0).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out9" 2>&1
ok "a day archived and written to again is merged: no row lost" "$([ "$(zcat "$L/guard-$(day 2).jsonl.gz" | tr -d '\n')" = '{"n":1}{"n":2}' ] && echo 1 || echo 0)"
ok "...and the plain file is gone" "$(yes_if test ! -e "$L/guard-$(day 2).jsonl")"

# A second run at the same time is skipped, not run in parallel.
L="$WORK/logs9"; mkdir -p "$L"
printf '{"x":0}\n' > "$L/guard-$(day 0).jsonl"
if command -v flock >/dev/null 2>&1; then
	( flock -n 8 || exit 1; GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out10" 2>&1 ) 8>"$L/.logrotate.lock"
	ok "a run while another holds the lock is skipped" "$(grep -q 'Another log rotation is already running' "$WORK/out10" && echo 1 || echo 0)"
fi
# The job status records which idle-priority tools were used.
ok "the job status records the idle priority tools used (lowprio)" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if "lowprio" in d else 1)' "$GV_JOBSTATUS_DIR/.jobstatus-logrotate.json" && echo 1 || echo 0)"

# --- 7. several old plain day files: every run compresses ALL of them (the 2026-11-29 production listing) ----------------------------------
# guard-20261126/27/28 were still plain after three cron runs. Each run must look at every finished day, not at the latest one only.
L="$WORK/logs10"; mkdir -p "$L"
for n in 2 3 4 5 6; do mkfile "$L/guard-$(day "$n").jsonl" "$n" 64; done                 # five finished days, all plain, old mtimes
printf '{"live":1}\n' > "$L/guard-$(day 1).jsonl"                                        # the live file (newest date)
printf '{"x":1}\n' | gzip -c > "$L/guard-$(day 8).jsonl.gz"; touch -d "8 days ago" "$L/guard-$(day 8).jsonl.gz"
env -i PATH="$PATH" HOME="$HOME" GV_JOBSTATUS_DIR="$GV_JOBSTATUS_DIR" GV_PHP=/nonexistent GV_LOG_DIR="$L" nice -n 19 bash "$ROT" </dev/null > "$WORK/out11" 2>&1
left=0; for n in 2 3 4 5 6; do [ -e "$L/guard-$(day "$n").jsonl" ] && left=$((left + 1)); done
ok "five old plain days are ALL compressed by one run under a cron-like environment ($left left)" "$(yes_if [ "$left" -eq 0 ] )"
ok "...each as a valid archive" "$(n_ok=0; for n in 2 3 4 5 6; do gzip -t "$L/guard-$(day "$n").jsonl.gz" 2>/dev/null && n_ok=$((n_ok + 1)); done; yes_if [ "$n_ok" -eq 5 ])"
ok "...the live file is untouched" "$(yes_if test -f "$L/guard-$(day 1).jsonl")"
ok "...the marker says five compressed and names the live file" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["compressed"]==5 and d["failures"]==0 and d["newest"]=="'"$(day 1)"'" else 1)' "$L/.last-rotate" && echo 1 || echo 0)"
ok "an archive keeps the modification time of its day" "$([ "$(stat -c %Y "$L/guard-$(day 6).jsonl.gz")" -lt "$(( $(date +%s) - 5 * 86400 ))" ] && echo 1 || echo 0)"

# Old plain days whose modification time is RECENT (a backup tool or a restore touched them) are still compressed: nothing writes two days back.
L="$WORK/logs11"; mkdir -p "$L"
for n in 2 3 4; do mkfile "$L/guard-$(day "$n").jsonl" 0 16; done                         # touched just now
printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out12" 2>&1
ok "days two or more days older than the live file are compressed even when their mtime is fresh" "$(yes_if test -f "$L/guard-$(day 2).jsonl.gz" -a -f "$L/guard-$(day 3).jsonl.gz" -a -f "$L/guard-$(day 4).jsonl.gz" -a ! -e "$L/guard-$(day 2).jsonl")"
ok "...but yesterday (next to the live file) still waits for the idle window, and the run says which file and why" "$(yes_if test -f "$L/guard-$(day 0).jsonl")"
L="$WORK/logs12"; mkdir -p "$L"
mkfile "$L/guard-$(day 1).jsonl" 0 16; printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out13" 2>&1
ok "a day next to the live file written to a moment ago waits, and the output names it with its age" "$(grep -q "guard-$(day 1).jsonl: written" "$WORK/out13" && test -f "$L/guard-$(day 1).jsonl" && echo 1 || echo 0)"
touch -d "30 minutes ago" "$L/guard-$(day 1).jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out14" 2>&1
ok "...and the next run compresses it" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a ! -e "$L/guard-$(day 1).jsonl")"

# Retention follows the day in the name, not the moment the archive was written.
L="$WORK/logs13"; mkdir -p "$L"
printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
mkfile "$L/guard-$(day 15).jsonl" 15 4                                                    # a 15-day-old day that was never compressed
mkfile "$L/guard-$(day 5).jsonl" 5 4
GV_PHP=/nonexistent GV_LOG_DIR="$L" GV_RETENTION_DAYS=10 bash "$ROT" > "$WORK/out15" 2>&1
ok "an old plain day is compressed and then deleted by the SAME run when the retention window has passed (named day, not archive time)" "$(yes_if test ! -e "$L/guard-$(day 15).jsonl.gz" -a ! -e "$L/guard-$(day 15).jsonl" -a -f "$L/guard-$(day 5).jsonl.gz")"
ok "...the marker counts the deletion" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["deleted"]==1 and d["compressed"]==2 else 1)' "$L/.last-rotate" && echo 1 || echo 0)"

# --- 8. (A first guess at the 2026-11-30 failure, kept because a sort without -z is a real risk too; the proven cause is section 9.) The loop ran ZERO times (skipped_live 0, compressed 0, no failure) while the line that finds
# the live file, on the same directory, worked. The two used different listings: `find -print0 | sort -z` through a process substitution
# for the loop, `find -printf | sort` for the live file. A `sort` that does not understand -z (an old or reduced one, a wrapper on a shared
# host) empties the first and leaves the second intact. The listing is now one plain-text stream, so that sort is never asked for -z.
SHIM="$WORK/shim"; mkdir -p "$SHIM"
cat > "$SHIM/sort" <<'SH'
#!/bin/sh
# a sort that rejects -z, as an old / reduced one does: prints an error and nothing else
for a in "$@"; do case "$a" in -z|-*z*) echo "sort: invalid option -- 'z'" >&2; exit 2 ;; esac; done
exec /usr/bin/sort "$@"
SH
chmod +x "$SHIM/sort"
L="$WORK/logs14"; mkdir -p "$L"
for n in 1 2 3 4; do mkfile "$L/guard-$(day "$n").jsonl" "$n" 64; done
printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
PATH="$SHIM:$PATH" GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out16" 2>&1
ok "with a sort that rejects -z every finished day is still compressed" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a -f "$L/guard-$(day 2).jsonl.gz" -a -f "$L/guard-$(day 3).jsonl.gz" -a -f "$L/guard-$(day 4).jsonl.gz")"
ok "...the live file is untouched and the marker names it" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["compressed"]==4 and d["failures"]==0 and d["newest"]=="'"$(day 0)"'" else 1)' "$L/.last-rotate" && echo 1 || echo 0)"
ok "...and the sort error never reaches the output (the script does not ask that sort for -z at all)" "$(grep -q "invalid option" "$WORK/out16" && echo 0 || echo 1)"

# A name that only looks like a day (guard-backup01.jsonl) is neither the live file (it sorts after every digit) nor a day to compress.
L="$WORK/logs15"; mkdir -p "$L"
for n in 1 2; do mkfile "$L/guard-$(day "$n").jsonl" "$n" 16; done
printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
printf 'x\n' > "$L/guard-backup01.jsonl"
GV_PHP=/nonexistent GV_LOG_DIR="$L" bash "$ROT" > "$WORK/out17" 2>&1
ok "a stray guard-backup01.jsonl is not taken for the live file: the real days are compressed" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a -f "$L/guard-$(day 2).jsonl.gz" -a -f "$L/guard-backup01.jsonl" -a -f "$L/guard-$(day 0).jsonl")"

# --- 9. THE production cause (trace of 2026-11-30): "/dev/fd/62: No such file or directory". On that host (CageFS) /dev/fd does not exist, so
# bash cannot open a process substitution (`done < <(find ...)`): the loop read nothing, the run was "ok", and no day was ever compressed.
# `sort -z` was never the problem (an earlier version of this test blamed it). A cron script must not use process substitution at all.
bad=""; for sc in guard-logrotate.sh lib-jobstatus.sh analyzer-cron.sh feeds-cron.sh cron-check.sh; do grep -nE '<\(|>\(' "$REPO/scripts/$sc" >/dev/null 2>&1 && bad="$bad $sc"; done
ok "no cron script uses process substitution (needs /dev/fd, missing under CageFS):${bad:- none}" "$([ -z "$bad" ] && echo 1 || echo 0)"
if unshare -m true >/dev/null 2>&1 && unshare -m bash -c 'umount -l /proc 2>/dev/null; ! test -e /dev/fd/0' >/dev/null 2>&1; then
	L="$WORK/logs16"; mkdir -p "$L"
	for n in 1 2 3 4; do mkfile "$L/guard-$(day "$n").jsonl" "$n" 64; done
	printf '{"live":1}\n' > "$L/guard-$(day 0).jsonl"
	# a mount namespace without /proc: /dev/fd dangles, exactly like the production host
	unshare -m env GV_JOBSTATUS_DIR="$GV_JOBSTATUS_DIR" GV_PHP=/nonexistent GV_LOG_DIR="$L" bash -c 'umount -l /proc; exec bash "$0"' "$ROT" > "$WORK/out18" 2>&1
	ok "without /dev/fd every finished day is compressed (the production failure: 0 compressed, exit 0)" "$(yes_if test -f "$L/guard-$(day 1).jsonl.gz" -a -f "$L/guard-$(day 4).jsonl.gz" -a ! -e "$L/guard-$(day 4).jsonl")"
	ok "...and nothing in the output says /dev/fd" "$(grep -q '/dev/fd' "$WORK/out18" && echo 0 || echo 1)"
else
	echo "SKIP  without /dev/fd (no mount namespace here); the static check above still runs"
fi

echo
echo "PASS $PASS  FAIL $FAIL"
[ "$FAIL" -eq 0 ]
