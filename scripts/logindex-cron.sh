#!/usr/bin/env bash
# shellcheck disable=SC2034  # the JS_* variables are read by scripts/lib-jobstatus.sh
# The Request log index (panel/logindex.php): one run of `php scripts/logindex.php cron`.
#
# No crontab line of its own: the worker line that every install already has (`* * * * * bash .../scripts/analyzer-cron.sh worker`) starts
# this script in the background every minute (GV_LOGINDEX=off in the crontab stops that). It can also be run by hand:
#   bash scripts/analyzer-cron.sh logindex
# The run takes at most GV_LOGINDEX_BUDGET seconds (default 50, so it ends before the next minute), runs at idle priority (nice / ionice)
# at about GV_LOGINDEX_THROTTLE percent of one CPU (default 50) and writes at most GV_LOGINDEX_MAX_RPS rows a second (default 5000;
# scripts/logindex.php reads both). It is recorded for the job-health page like every other job
# (analyzer/.jobstatus-logindex.json, logs/jobs.log); its own numbers (rows, size, lag, backfill progress) are on Health and tasks.
set -uo pipefail
umask 022          # see analyzer-cron.sh; the index itself is created 0600 by the PHP side

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
JS_ROOT="$REPO"
# shellcheck source=lib-jobstatus.sh
. "$REPO/scripts/lib-jobstatus.sh"
js_begin logindex
js_lowprio_detect                    # nice -n 19 / ionice -c3 when they exist (recorded as "lowprio" in the job status)
js_php_resolve
PHP_BIN="${GV_PHP:-php}"
js_php_check "$PHP_BIN"

BUDGET="${GV_LOGINDEX_BUDGET:-50}"
case "$BUDGET" in ''|*[!0-9]*) BUDGET=50 ;; esac
LOCK="${GV_LOCK_DIR:-$REPO/analyzer}/.logindex.lock"
run_job() {
	if ! command -v flock >/dev/null 2>&1; then
		${JS_LOWPRIO[@]+"${JS_LOWPRIO[@]}"} "$PHP_BIN" -q "$REPO/scripts/logindex.php" cron --budget="$BUDGET"
		return $?
	fi
	flock -n -E 99 "$LOCK" ${JS_LOWPRIO[@]+"${JS_LOWPRIO[@]}"} "$PHP_BIN" -q "$REPO/scripts/logindex.php" cron --budget="$BUDGET"
}

js_exec run_job
status="$JS_EXIT"
if [ "$status" -eq 99 ]; then
	echo "Another index run is still in progress; skipping this firing."
	js_skipped
	JS_EXIT=0
	exit 0
fi
exit "$status"
