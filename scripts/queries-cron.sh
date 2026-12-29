#!/usr/bin/env bash
# The queries of the panel's Export page (panel/queries.php), one run. Started every minute in the background by the worker cron line
# (scripts/analyzer-cron.sh worker); without a request it ends at once.
#
# Every query is a PHP process of its own under `timeout`: SQLite cannot be interrupted from PHP, a process can always be stopped. No
# proc_open is needed. All of it runs at idle priority. GV_QUERY_S (60) is the time of one query, GV_QUERY_RUN_S (300) that of the run.
set -uo pipefail
umask 077

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=lib-jobstatus.sh
. "$REPO/scripts/lib-jobstatus.sh"
js_php_resolve 2>/dev/null
q() { "${GV_PHP:-php}" -q "$REPO/scripts/queries.php" "$@"; }
renice -n 19 $$ >/dev/null 2>&1                        # this shell, and so everything it starts
ionice -c3 -p $$ >/dev/null 2>&1

q pending || exit 0
if ! command -v timeout >/dev/null 2>&1; then q take no-timeout >/dev/null; exit 0; fi
ONE="${GV_QUERY_S:-60}"
END=$((SECONDS + ${GV_QUERY_RUN_S:-300}))
n="$(timeout -k 2 60 "${GV_PHP:-php}" -q "$REPO/scripts/queries.php" take)" || { q finish q_died; exit 1; }
case "$n" in ''|*[!0-9]*) n=0 ;; esac
for ((i = 1; i <= n; i++)); do
	left=$((END - SECONDS))
	if [ "$left" -lt 1 ]; then q stopped "$i" late 0; break; fi
	[ "$left" -gt "$ONE" ] && left="$ONE"
	# 256 MB at most for the temporary file of a sort.
	( ulimit -f 262144; exec timeout -k 2 "$left" "${GV_PHP:-php}" -q "$REPO/scripts/queries.php" query "$i" )
	rc=$?
	[ "$rc" -eq 0 ] || q stopped "$i" "$rc" "$left"
done
q finish
