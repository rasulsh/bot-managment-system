#!/usr/bin/env bash
# One writer for the Request log index (2026.12.18), with real processes at the same time:
#   - the panel's "Build for all retained days" button: gp_lx_card_action('backfill'), the function the POST handler of
#     index.php?r=jobs calls. It only leaves a request file for the job; the web never opens the database to write;
#   - the SSH backfill: php scripts/logindex.php backfill;
#   - the per-minute worker ingest: bash scripts/logindex-cron.sh, as the worker line starts it (here fired every 0.3 s, each firing in
#     the background like cron does, so firings overlap too);
#   - and the guard, appending to today's log meanwhile.
# Every write goes through gp_lx_run() (panel/logindex.php) under an exclusive flock on <index>.lock that is never waited for; the cron
# wrapper also holds its own analyzer/.logindex.lock (flock -n). The test shows:
#   phase 1, the lock held by the test: the cron run skips and leaves the files alone, the button's request waits in its file, the backfill
#            waits; once the lock is released the backfill goes on, takes the request and finishes;
#   phase 2, everything at once on an empty index: every lock holder logs when it took and released the lock (GV_LOGINDEX_TRACE): no two
#            intervals overlap, the backfill and the cron runs both held it, overlapping cron firings were skipped; at the end the index is
#            exactly the logs: every decision line once (also the lines appended during the race), integrity check ok, the backfill done
#            down to the oldest day, the request taken, nothing left behind.
# Everything is written in a temporary directory. Exit 1 when a check fails.
#   bash scripts/logindex-writer-test.sh
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${GV_PHP:-php}"
command -v flock >/dev/null 2>&1 || { echo "FAIL  flock (util-linux) is needed (run scripts/setup-dev.sh)"; exit 1; }
"$PHP_BIN" -r 'exit(extension_loaded("pdo_sqlite") || extension_loaded("sqlite3") ? 0 : 1);' \
	|| { echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)"; exit 1; }

WORK="$(mktemp -d)"
BG=()
cleanup() { for p in "${BG[@]}"; do kill "$p" 2>/dev/null; done; wait 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT
mkdir -p "$WORK/logs" "$WORK/data" "$WORK/js" "$WORK/lock"
export GV_CONFIG="$WORK/cfg.php" GV_OVERLAY="$WORK/ov.json" GV_PANEL_DATA="$WORK/data" GV_LOGINDEX_DB="$WORK/data/logindex.sqlite"
export GV_JOBSTATUS_DIR="$WORK/js" GV_JOBLOG_DIR="$WORK/js" GV_LOCK_DIR="$WORK/lock" GV_PHP="$PHP_BIN"
unset GV_LOGINDEX_DRIVER GV_LOGINDEX GV_LOGINDEX_TRACE GV_LOGINDEX_THROTTLE GV_LOGINDEX_MAX_RPS GV_LOGINDEX_BUDGET
DB="$GV_LOGINDEX_DB"
TODAY="$(date +%Y%m%d)"
PASS=0; FAIL=0
ok() { if [ "$2" = yes ]; then PASS=$((PASS + 1)); echo "PASS  $1"; else FAIL=$((FAIL + 1)); echo "FAIL  $1"; [ -n "${3:-}" ] && echo "      $3"; fi; }
yes_if() { if "$@"; then echo yes; else echo no; fi; }
# The database's files (main file and WAL) and the job's status file: size and modification time, to show a run did not write.
files_sig() { stat -c '%n %s %Y' "$DB" "$DB-wal" "$DB.status.json" 2>/dev/null; }

cat > "$WORK/cfg.php" <<EOF
<?php if (!defined('GV_BOOT')) { exit; }
\$c = require '$ROOT/scripts/config.dev.php';
\$c['log_dir'] = '$WORK/logs'; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = '$WORK/data';
return \$c;
EOF

# PHP helpers: the log days (today plain, five older days compressed, as the rotation leaves them), the guard appending, the panel's button,
# and a look at the finished index.
cat > "$WORK/lib.php" <<'PHP'
<?php
define('GV_BOOT', 1); define('GV_NO_AUTORUN', 1); define('GP_BOOT', 1);
$root = $argv[1];
require_once $root . '/guard/guard.php';
foreach (array('config_io', 'auth', 'data', 'filters', 'ui', 'monitor', 'logpage', 'logindex', 'logsearch') as $lib) { require_once $root . '/panel/' . $lib . '.php'; }
if (!function_exists('gp_t')) { function gp_t($k) { return $k; } }
function wt_lines($n, $t0, $tag, &$seq) {
	$out = '';
	for ($i = 0; $i < $n; $i++) {
		$seq++;
		$rid = sprintf('%s%010x', $tag, $seq);
		$ts = round($t0 + $i * 0.5, 3);
		$out .= json_encode(array('v' => 5, 'rid' => $rid, 'ts' => $ts, 'ip' => '203.0.113.' . ($seq % 200), 'ua' => 'writer-test/' . ($seq % 7), 'uah' => 'x', 'm' => 'GET',
			'p' => '/shop/item-' . ($seq % 50), 'q' => '', 'aj' => 0, 'nav' => 1, 'gate' => 0, 'tok' => 'v', 'dev' => 'dev' . ($seq % 90), 'sf' => '', 'al' => 0, 'hc' => 9,
			'sc' => $seq % 100, 'esc' => $seq % 100, 'rs' => array(), 'rd' => 0, 'hp' => 0, 'bot' => '', 'ref' => '', 'botv' => '', 'rep' => 0, 'ml' => 0, 'clf' => 0,
			'hold' => 0, 'ovr' => '', 'act' => $seq % 5 === 0 ? '403' : 'allow', 'sh' => 0, 'ms' => 1.5), JSON_UNESCAPED_SLASHES) . "\n";
		if ($seq % 10 < 7) { $out .= json_encode(array('o' => 1, 'rid' => $rid, 'st' => 200, 'by' => 'php', 'dur' => 9.5, 'ts' => $ts + 0.01)) . "\n"; }
	}
	return $out;
}
PHP
cat > "$WORK/gen.php" <<'PHP'
<?php
require __DIR__ . '/lib.php';
$dir = $argv[2]; $per = (int)$argv[3]; $seq = 0; $n = 0;
for ($k = 5; $k >= 0; $k--) {
	$day = date('Ymd', strtotime('-' . $k . ' days'));
	$t0 = strtotime(date('Y-m-d', strtotime('-' . $k . ' days')) . ' 00:00:05');
	$cnt = $k === 0 ? intdiv($per, 3) : $per;
	$txt = wt_lines($cnt, $t0, 'd' . $k, $seq);
	$n += $cnt;
	if ($k === 0) { file_put_contents($dir . '/guard-' . $day . '.jsonl', $txt); }
	else { file_put_contents($dir . '/guard-' . $day . '.jsonl.gz', gzencode($txt, 6)); touch($dir . '/guard-' . $day . '.jsonl.gz', $t0 + 86000); }
}
echo $n . "\n";
PHP
cat > "$WORK/append.php" <<'PHP'
<?php
// The guard: $argv[4] ticks of $argv[3] rows to today's file, one write each, 0.1 s apart; the number written goes to $argv[5].
require __DIR__ . '/lib.php';
$f = $argv[2]; $per = (int)$argv[3]; $ticks = (int)$argv[4]; $seq = 0; $n = 0;
for ($i = 0; $i < $ticks; $i++) {
	file_put_contents($f, wt_lines($per, time() - 3600 + $i, 'ap', $seq), FILE_APPEND | LOCK_EX);
	$n += $per;
	file_put_contents($argv[5], $n . "\n");
	usleep(100000);
}
PHP
cat > "$WORK/press.php" <<'PHP'
<?php
// The button on Health and tasks: what index.php's POST handler calls for logindex=<what>.
require __DIR__ . '/lib.php';
$r = gp_lx_card_action($argv[2], 'admin');
echo ($r[0] ? 'ok ' : 'FAILED ') . $r[1] . "\n";
PHP
cat > "$WORK/look.php" <<'PHP'
<?php
// The finished index, as JSON: rows, duplicates, the integrity check, the days, the backfill and the request file.
require __DIR__ . '/lib.php';
$db = gp_lx_open_reader();
$s = gp_lx_status();
echo json_encode(array(
	'rows' => (int)$db->val('SELECT count(*) FROM requests'),
	'dup_rid' => (int)$db->val('SELECT count(*) FROM (SELECT rid FROM requests GROUP BY rid HAVING count(*) > 1)'),
	'dup_off' => (int)$db->val('SELECT count(*) FROM (SELECT file_id, off FROM requests GROUP BY file_id, off HAVING count(*) > 1)'),
	'integrity' => (string)$db->val('PRAGMA integrity_check'),
	'days' => (int)$db->val('SELECT count(*) FROM files'),
	'scope_from' => (string)gp_lx_meta($db, 'scope_from'),
	'oldest' => date('Ymd', strtotime('-5 days')),
	'backfill' => (string)($s['backfill']['state'] ?? ''),
	'ok' => !empty($s['ok']),
	'request' => is_file(gp_lx_request_path()),
	'taken' => count((array)glob(gp_lx_request_path() . '.taken*')),
)) . "\n";
PHP

N_FIX="$("$PHP_BIN" "$WORK/gen.php" "$ROOT" "$WORK/logs" 6000)"
echo "fixture: $N_FIX decision rows in 6 days (today plain, 5 older days gzip), $WORK"
look() { "$PHP_BIN" "$WORK/look.php" "$ROOT"; }
jget() { python3 -c 'import json,sys; d=json.loads(sys.argv[1]); print(d[sys.argv[2]])' "$1" "$2"; }

# ------------------------------------------------------------------ phase 1: the lock held by someone else
echo "--- phase 1: the writer lock held by the test"
bash "$ROOT/scripts/logindex-cron.sh" > "$WORK/c0.out" 2>&1
ok "the first worker run builds the index of today and yesterday" "$(yes_if grep -q 'rows ' "$WORK/c0.out")" "$(tail -3 "$WORK/c0.out")"
flock "$DB.lock" sleep 6 &
HOLD=$!; BG+=("$HOLD")
sleep 0.5
sig0="$(files_sig)"
bash "$ROOT/scripts/logindex-cron.sh" > "$WORK/c1.out" 2>&1
ok "the lock is held: the worker's run skips ('Another index run is in progress; skipped.') and writes nothing (database, WAL, status file unchanged)" \
	"$(yes_if grep -q 'Another index run is in progress; skipped.' "$WORK/c1.out" && [ "$sig0" = "$(files_sig)" ])" "$(cat "$WORK/c1.out")"
"$PHP_BIN" "$WORK/press.php" "$ROOT" backfill > "$WORK/p1.out" 2>&1
ok "the panel's button only leaves a request file for the job (logindex.sqlite.request.json); the database is not touched" \
	"$(yes_if grep -q '^ok lx_req_backfill' "$WORK/p1.out" && [ -f "$DB.request.json" ] && [ "$sig0" = "$(files_sig)" ])" "$(cat "$WORK/p1.out")"
"$PHP_BIN" "$ROOT/scripts/logindex.php" backfill --max-rows-per-second=0 > "$WORK/b1.out" 2>&1 &
BF=$!; BG+=("$BF")
sleep 1.5
ok "the SSH backfill waits for the lock ('another run holds the lock; waiting'), has written nothing, and the request is still there" \
	"$(yes_if grep -q 'another run holds the lock; waiting' "$WORK/b1.out" && kill -0 "$BF" 2>/dev/null && [ "$sig0" = "$(files_sig)" ] && [ -f "$DB.request.json" ])" "$(cat "$WORK/b1.out")"
wait "$HOLD"
t0="$(date +%s)"
wait "$BF"; rc=$?
L="$(look)"
ok "released: the backfill goes on by itself and finishes ($(( $(date +%s) - t0 )) s): every day indexed down to the oldest, the request taken" \
	"$(yes_if [ "$rc" -eq 0 ] && grep -q 'Done.' "$WORK/b1.out" && [ "$(jget "$L" rows)" = "$N_FIX" ] && [ "$(jget "$L" scope_from)" = "$(jget "$L" oldest)" ] \
		&& [ "$(jget "$L" request)" = False ] && [ "$(jget "$L" backfill)" = "done" ])" "$L $(tail -3 "$WORK/b1.out")"

# ------------------------------------------------------------------ phase 2: all at once
echo "--- phase 2: the button, the SSH backfill, the worker every 0.3 s and the guard appending, at the same time"
rm -f "$DB" "$DB-wal" "$DB-shm" "$DB.status.json" "$DB.request.json"
export GV_LOGINDEX_TRACE="$WORK/trace"
: > "$GV_LOGINDEX_TRACE"
# The guard: 30 rows every 0.1 s for 5 s.
"$PHP_BIN" "$WORK/append.php" "$ROOT" "$WORK/logs/guard-$TODAY.jsonl" 30 50 "$WORK/appended" &
AP=$!; BG+=("$AP")
# The worker: a firing every 0.3 s for 9 s, each in the background (cron does not wait for the previous minute's run); short runs (2 s), so
# the worker and the backfill take turns many times.
(
	for _ in $(seq 1 30); do
		GV_LOGINDEX_BUDGET=2 GV_LOGINDEX_MAX_RPS=20000 bash "$ROOT/scripts/logindex-cron.sh" >> "$WORK/cron.out" 2>&1 &
		sleep 0.3
	done
	wait
) &
CR=$!; BG+=("$CR")
sleep 0.4
"$PHP_BIN" "$WORK/press.php" "$ROOT" backfill > "$WORK/p2.out" 2>&1
sleep 0.2
"$PHP_BIN" "$ROOT/scripts/logindex.php" backfill > "$WORK/b2.out" 2>&1 &
BF=$!; BG+=("$BF")
wait "$BF"; rc_bf=$?
wait "$AP"
wait "$CR"
unset GV_LOGINDEX_TRACE
# The appended rows that came after the last run: the next minute's run reads them.
bash "$ROOT/scripts/logindex-cron.sh" > "$WORK/c9.out" 2>&1
N_AP="$(cat "$WORK/appended")"
L="$(look)"
echo "index: $L"
ok "the button's press during the race only left a request" "$(yes_if grep -q '^ok lx_req_backfill' "$WORK/p2.out")" "$(cat "$WORK/p2.out")"
ok "the SSH backfill finished (Done.)" "$(yes_if [ "$rc_bf" -eq 0 ] && grep -q 'Done.' "$WORK/b2.out")" "$(tail -5 "$WORK/b2.out")"
# The lock intervals: "<pid> in <t>" after flock, "<pid> out <t>" before the unlock.
TR="$(python3 - "$WORK/trace" "$BF" <<'PY'
import sys
ev = []
for line in open(sys.argv[1]):
    pid, what, t = line.split()
    ev.append((float(t), 0 if what == 'out' else 1, pid, what))
ev.sort()
depth = 0; worst = 0; held = {}; runs = {}; bad = 0
for t, _, pid, what in ev:
    if what == 'in':
        depth += 1; worst = max(worst, depth); held[pid] = held.get(pid, 0) + 1; runs[pid] = runs.get(pid, 0) + 1
    else:
        depth -= 1; held[pid] = held.get(pid, 0) - 1
        if held[pid] < 0: bad += 1
open_ = sum(1 for v in held.values() if v != 0)
bf = runs.get(sys.argv[2], 0)
other = sum(n for p, n in runs.items() if p != sys.argv[2])
print(worst, sum(runs.values()), bf, other, bad + open_)
PY
)"
read -r t_worst t_runs t_bf t_other t_bad <<<"$TR"
ok "one writer at a time: $t_runs runs held the lock (the SSH backfill $t_bf, the worker's runs $t_other), never two at once, every one released it" \
	"$(yes_if [ "$t_worst" = 1 ] && [ "$t_bf" -ge 1 ] && [ "$t_other" -ge 1 ] && [ "$t_bad" = 0 ])" "trace: worst=$t_worst runs=$t_runs bf=$t_bf other=$t_other unmatched=$t_bad"
n_skip="$(grep -c 'Another index run is in progress; skipped.' "$WORK/cron.out")"
n_fire="$(grep -c 'Another index run is still in progress; skipping this firing.' "$WORK/cron.out")"
n_wait="$(grep -c 'another run holds the lock; waiting' "$WORK/b2.out")"
ok "the others stood aside: $n_skip worker runs found the index lock taken, $n_fire overlapping firings the wrapper's lock, the backfill waited $n_wait time(s)" \
	"$(yes_if [ $((n_skip + n_fire)) -ge 1 ])"
ok "the index is exactly the logs: $((N_FIX + N_AP)) decision rows ($N_FIX in the days, $N_AP appended during the race), each once (request id, file offset)" \
	"$(yes_if [ "$(jget "$L" rows)" = "$((N_FIX + N_AP))" ] && [ "$(jget "$L" dup_rid)" = 0 ] && [ "$(jget "$L" dup_off)" = 0 ])" "$L"
ok "SQLite's integrity check: ok; 6 days, the backfill done down to the oldest day, the last run ok" \
	"$(yes_if [ "$(jget "$L" integrity)" = ok ] && [ "$(jget "$L" days)" = 6 ] && [ "$(jget "$L" scope_from)" = "$(jget "$L" oldest)" ] \
		&& [ "$(jget "$L" backfill)" = "done" ] && [ "$(jget "$L" ok)" = True ])" "$L"
ok "the button's request was taken once and nothing is left behind (no request file, no .taken file, no temporary file)" \
	"$(yes_if [ "$(jget "$L" request)" = False ] && [ "$(jget "$L" taken)" = 0 ] && [ -z "$(find "$WORK/data" -name '*.tmp*' -print -quit)" ])" "$(ls -la "$WORK/data")"
ok "the index and its side files are 0600" "$(yes_if [ "$(stat -c %a "$DB")" = 600 ] && [ "$(stat -c %a "$DB.status.json")" = 600 ])"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
