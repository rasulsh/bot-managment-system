<?php
// Self-test of the Request log index (panel/logindex.php, panel/logsearch.php), in a temporary directory:
//   ingest   a fresh index, incremental runs, a partial last line, a day compressed by the rotation, late rows merged into an archive
//            (also the moment both files exist), an older .gz day read by the backfill, a corrupt line skipped, a replaced day, a day whose
//            files are gone, retention, a resumable run with a tiny time budget, a broken database file, a rebuild, file modes 0600
//   search   every filter of the Request log, alone and combined, is / is not / (none), against a brute-force scan of the JSONL with
//            gp_log_match() (same rows, same order); keyset pages; pages while new rows arrive; LIKE escaping; the date range; the time
//            budget; the total; the exclusions; EXPLAIN QUERY PLAN (no full scan for address, device, user agent, path, action)
//   fallback no SQLite extension (simulated), switched off, missing, not built yet; the sqlite3 extension instead of pdo_sqlite
//   php scripts/logindex-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-logindex-' . getmypid();
@mkdir($dir);
@mkdir($dir . '/logs');
@mkdir($dir . '/data');
$cfg = $dir . '/cfg.php';
file_put_contents($cfg, "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true) . "; return \$c;\n");
putenv('GV_CONFIG=' . $cfg);
putenv('GV_OVERLAY=' . $dir . '/ov.json');
putenv('GV_PANEL_DATA=' . $dir . '/data');
putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite');
putenv('GV_LOGINDEX_DRIVER');
foreach (array('config_io', 'auth', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
function gp_t($k) { return $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond) { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
register_shutdown_function(function () use ($dir) { cleanup($dir); @rmdir($dir); });

if (GpLxDb::available() === '') {
	echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)\n";
	exit(1);
}
echo 'driver ' . GpLxDb::available() . ', SQLite ' . GpLxDb::open(':memory:', false)->version() . ', PHP ' . PHP_VERSION . "\n";

// ------------------------------------------------------------------ fixture
mt_srand(20261217);
$DAY0 = date('Ymd');
$DAY1 = date('Ymd', strtotime('-1 day'));
$DAY2 = date('Ymd', strtotime('-2 days'));
$DAY3 = date('Ymd', strtotime('-3 days'));
$pick = function (array $a) { return $a[mt_rand(0, count($a) - 1)]; };
$SEQ = 0;
function fx_row($ts, $pick) {
	global $SEQ;
	$SEQ++;
	$r = array('v' => 5, 'rid' => sprintf('%012x', 0xa00000000 + $SEQ), 'ts' => round($ts, 3),
		'ip' => $pick(array('203.0.113.5', '203.0.113.5', '203.0.113.77', '198.51.100.9', '2001:db8::1', '2001:db8:0:1::ff', '10.1.2.3', '192.0.2.200', '203.0.114.1')),
		'ua' => $pick(array('Mozilla/5.0 Chrome/130', 'Mozilla/5.0 Chrome/130', 'curl/8.4', 'Googlebot/2.1', 'Weird 100% UA', 'under_score UA', 'back\\slash UA', 'MOZILLA upper', '')),
		'uah' => 'x', 'm' => $pick(array('GET', 'GET', 'GET', 'POST', 'HEAD', 'get')),
		'p' => $pick(array('/', '/shop/p1', '/shop/p2', '/cart', '/a%b', '/x_y', '/wp-login.php', '/shop/p1')),
		'q' => $pick(array('', '', 'a=1', 'route=product/search&search=xy', 'q=%25', 'a=10&b=2')),
		'aj' => 0, 'nav' => 1, 'gate' => 0, 'tok' => $pick(array('v', 'v', 'm', 'b', 'o', '')),
		'dev' => $pick(array('', '', 'devA', 'devB', 'devC%_')), 'sf' => '', 'al' => 0, 'hc' => 9,
		'sc' => mt_rand(0, 100), 'esc' => mt_rand(0, 100),
		'rs' => $pick(array(array(), array(), array(), array('RULE:r1'), array('IPL_ALLOW:office'), array('SH_IPL_BLOCK:bad', 'SH_RULE:r2'), array('STAFF'), array('CAPT_SCORE', 'IPL_BLOCK:bad'), array('SH_CAPT_SCORE'))),
		'cd' => 0, 'cdh' => 0, 'cdd' => 0, 'ciu' => 0, 'ci' => 0, 'rd' => 0, 'hp' => 0, 'bot' => '', 'ref' => '',
		'botv' => $pick(array('', '', '', 'ok', 'bad')), 'rep' => 0, 'ml' => 0, 'clf' => 0, 'hold' => $pick(array(0, 0, 0, 1)),
		'ovr' => $pick(array('', '', '', 'allow', 'block')), 'act' => $pick(array('allow', 'allow', 'allow', 'allow', '403', '429', 'challenge', 'allow_bot', 'exempt')),
		'sh' => $pick(array(0, 0, 1)), 'ms' => 1.5);
	$g = mt_rand(0, 9);
	if ($g < 6) { $r['cc'] = $pick(array('IR', 'US', 'de', '')); $r['asn'] = $pick(array(0, 1234, 5678)); }
	if (mt_rand(0, 9) === 0) { $r['tl'] = 'c'; }
	return $r;
}
// One day: $n decision rows from $start (seconds), each with an outcome line most of the time (written a few lines later).
function fx_day($n, $start, $pick, &$rows) {
	$lines = array(); $later = array();
	for ($i = 0; $i < $n; $i++) {
		$r = fx_row($start + $i * 0.137 + mt_rand(0, 99) / 1000.0 * 0.1, $pick);
		$r['ts'] = round($start + $i * 0.137, 3);
		$rows[] = $r;
		$lines[] = json_encode($r, JSON_UNESCAPED_SLASHES);
		if (mt_rand(0, 9) < 7) { $later[] = array($i + mt_rand(0, 3), json_encode(array('o' => 1, 'rid' => $r['rid'], 'st' => $pick(array(200, 200, 200, 301, 404, 403, 500, 429)), 'by' => 'php', 'dur' => 12.5, 'ts' => $r['ts'] + 0.01))); }
		foreach ($later as $k => $o) { if ($o[0] <= $i) { $lines[] = $o[1]; unset($later[$k]); } }
	}
	foreach ($later as $o) { $lines[] = $o[1]; }
	return implode("\n", $lines) . "\n";
}
$ROWS = array();
$t3 = strtotime(substr($DAY3, 0, 4) . '-' . substr($DAY3, 4, 2) . '-' . substr($DAY3, 6, 2) . ' 08:00:00');
$t2 = $t3 + 86400; $t1 = $t2 + 86400; $t0 = $t1 + 86400;
$L = $dir . '/logs/guard-';
file_put_contents($L . $DAY3 . '.jsonl.gz', gzencode(fx_day(1500, $t3, $pick, $ROWS), 6));
file_put_contents($L . $DAY2 . '.jsonl.gz', gzencode(fx_day(3000, $t2, $pick, $ROWS) . "this is not json\n", 6));
file_put_contents($L . $DAY1 . '.jsonl', fx_day(3000, $t1, $pick, $ROWS));
file_put_contents($L . $DAY0 . '.jsonl', fx_day(2500, $t0, $pick, $ROWS) . '{"v":5,"rid":"broken"' . "\n" . '{"o":1,"rid":"nobody","st":200}' . "\n");
touch($L . $DAY3 . '.jsonl.gz', $t3 + 3600); touch($L . $DAY2 . '.jsonl.gz', $t2 + 3600); touch($L . $DAY1 . '.jsonl', $t1 + 3600);
$N_ALL = count($ROWS);

// The brute-force reference: every decision row of the days in $days (all of them by default), outcomes joined by rid, newest first.
function ref_rows(array $days) {
	global $dir;
	$out = array();
	foreach ($days as $d) {
		$src = gp_lx_day_files($dir . '/logs', $d);
		$us = $src['gz'] ? gp_lx_gz_usize($src['gz']['path']) : 0;
		$dec = array(); $outc = array();
		foreach (gp_lx_day_lines($src, 0, $us) as $l) {
			$r = json_decode($l[1], true);
			if (!is_array($r)) { continue; }
			if (isset($r['o']) && $r['o'] === 1) { if (isset($r['rid'])) { $outc[(string)$r['rid']] = $r; } continue; }
			if (!isset($r['ts']) || (float)$r['ts'] <= 0) { continue; }
			$dec[] = $r;
		}
		foreach ($dec as $r) { $r['_out'] = isset($outc[(string)($r['rid'] ?? '')]) ? array('st' => (int)$outc[(string)$r['rid']]['st']) : null; $r['_seq'] = count($out); $out[] = $r; }
	}
	// Newest first; two rows of the same millisecond in the order of the log, the later one first (as their ids).
	usort($out, function ($a, $b) { return ((int)round($b['ts'] * 1000) <=> (int)round($a['ts'] * 1000)) ?: ($b['_seq'] <=> $a['_seq']); });
	return $out;
}
function fq(array $get) { $_GET = $get; $f = gp_logs_filter_from_request(); unset($f['date']); return $f; }
function rids(array $rows) { return array_map(function ($r) { return (string)$r['rid']; }, $rows); }
// Every page of a search (cursor after cursor): array(rows, pages, first page).
function all_pages($db, array $f, array $opt = array(), $limit = 37) {
	$rows = array(); $pages = 0; $first = null; $before = 0;
	do {
		$res = gp_lx_search($db, $f, $opt + array('limit' => $limit, 'before' => $before, 'count' => $pages === 0, 'budget' => 30));
		if ($first === null) { $first = $res; }
		foreach ($res['rows'] as $r) { $rows[] = $r; }
		$before = (int)$res['next'];
		$pages++;
	} while ($res['next'] !== null && $pages < 2000);
	return array($rows, $pages, $first);
}

// ------------------------------------------------------------------ ingest
echo "--- ingest\n";
$DB = gp_lx_db_path();
t_ok('no index yet: the Request log falls back to the JSONL pager (why: missing)', gp_lx_state(true)['mode'] === 'fallback' && gp_lx_state()['why'] === 'missing');
$st = gp_lx_run(array('budget' => 0));
$db = gp_lx_open_reader();
$scope = (string)gp_lx_meta($db, 'scope_from');
$in_scope = array_values(array_filter(array($DAY0, $DAY1, $DAY2, $DAY3), function ($d) use ($scope) { return $d >= $scope; }));
$ref_scope = ref_rows($in_scope);
t_ok('fresh index: the job keeps yesterday and today up to date from the start (scope_from = yesterday), older days wait for the backfill', $scope === $DAY1 && $in_scope === array($DAY0, $DAY1));
t_ok('fresh index: one row per decision line of those days (' . count($ref_scope) . '), no row of an older day', $st['ok'] && $st['rows'] === count($ref_scope) && (int)$db->val('SELECT count(*) FROM requests') === count($ref_scope));
t_ok('fresh index: the broken line and the outcome line without its request are skipped (bad_lines 1), the job is ready and caught up', $st['bad_lines'] === 1 && (string)gp_lx_meta($db, 'ready') === '1' && $st['caught_up_at'] >= time() - 5);
$st_join = 0; foreach ($ref_scope as $r) { if ($r['_out'] !== null) { $st_join++; } }
t_ok('fresh index: every outcome line is joined onto its request (' . $st_join . ' with an HTTP status)', (int)$db->val('SELECT count(*) FROM requests WHERE st IS NOT NULL') === $st_join);
t_ok('files: the database is 0600 (the WAL files take its mode), the status file 0600', (fileperms($DB) & 0777) === 0600 && (!is_file($DB . '-wal') || (fileperms($DB . '-wal') & 0777) === 0600) && (fileperms(gp_lx_status_path()) & 0777) === 0600);
t_ok('the panel opens it read only: a write is refused', (function () use ($db) { try { $db->run('DELETE FROM meta'); return false; } catch (\Throwable $e) { return true; } })());
t_ok('the panel state: index mode, scope_from, no lag', gp_lx_state(true)['mode'] === 'index' && gp_lx_state()['scope_from'] === $DAY1 && gp_lx_state()['lag'] <= 5);
$ids_ok = true; $prev = PHP_INT_MAX;
foreach ($db->each('SELECT id, ts FROM requests ORDER BY id DESC') as $r) { if (intdiv((int)$r['id'], GP_LX_ID_MUL) !== (int)$r['ts'] || (int)$r['id'] >= $prev) { $ids_ok = false; break; } $prev = (int)$r['id']; }
t_ok('ids are the time order: id = ts_ms * 1024 + n, unique', $ids_ok);

$st = gp_lx_run(array('budget' => 0));
t_ok('a second run with nothing new reads nothing and writes no row', $st['ingested'] === 0 && $st['rows'] === count($ref_scope));

// Incremental: new rows, the same millisecond twice, then a line still being written.
$tnow = $t0 + 2500 * 0.137 + 5;
$add = array();
for ($i = 0; $i < 5; $i++) { $r = fx_row($tnow + $i, $pick); $r['ts'] = round($tnow + $i, 3); $add[] = $r; }
$same = fx_row($tnow + 10, $pick); $same['ts'] = round($tnow + 10, 3); $same2 = fx_row($tnow + 10, $pick); $same2['ts'] = $same['ts'];
$fh = fopen($L . $DAY0 . '.jsonl', 'a');
foreach (array_merge($add, array($same, $same2)) as $r) { fwrite($fh, json_encode($r, JSON_UNESCAPED_SLASHES) . "\n"); }
fwrite($fh, json_encode(array('o' => 1, 'rid' => $add[1]['rid'], 'st' => 418)) . "\n");
$part = fx_row($tnow + 20, $pick); $part['ts'] = round($tnow + 20, 3);
$pj = json_encode($part, JSON_UNESCAPED_SLASHES);
fwrite($fh, substr($pj, 0, 40));
fclose($fh);
$st = gp_lx_run(array('budget' => 0));
t_ok('incremental: only the 7 new complete rows are read, the half-written last line waits', $st['ingested'] === 7 && (int)$db->val('SELECT count(*) FROM requests WHERE rid = ?', array($part['rid'])) === 0);
t_ok('incremental: an outcome in a later run joins a row written by an earlier batch (st 418)', (int)$db->val('SELECT st FROM requests WHERE rid = ?', array($add[1]['rid'])) === 418);
$sm = $db->all('SELECT id FROM requests WHERE ts = ? ORDER BY id', array((int)round($same['ts'] * 1000)));
t_ok('two requests in the same millisecond: two ids, in the order of the log', count($sm) === 2 && (int)$sm[1]['id'] === (int)$sm[0]['id'] + 1
	&& (string)$db->val('SELECT rid FROM requests WHERE id = ?', array((int)$sm[0]['id'])) === $same['rid']);
file_put_contents($L . $DAY0 . '.jsonl', substr($pj, 40) . "\n", FILE_APPEND);
$st = gp_lx_run(array('budget' => 0));
t_ok('incremental: the line is read once it is complete', $st['ingested'] === 1 && (int)$db->val('SELECT count(*) FROM requests WHERE rid = ?', array($part['rid'])) === 1);
$ROWS = array_merge($ROWS, $add, array($same, $same2, $part));

// The raw line of a row (Details) from a plain day.
$rid = (string)$db->val('SELECT rid FROM requests WHERE file_id = (SELECT file_id FROM files WHERE day = ?) ORDER BY id LIMIT 1 OFFSET 99', array($DAY1));
$id = (int)$db->val('SELECT id FROM requests WHERE rid = ?', array($rid));
list($raw) = gp_lx_raw($db, $id);
t_ok('Details: the original line is read back by day file and byte offset (all its keys, with the outcome)', is_array($raw) && $raw['rid'] === $rid && isset($raw['uah'], $raw['hc'], $raw['cdh']) && $raw['_day'] === $DAY1);

// The rotation compresses yesterday: same text, now an archive. Nothing is read again, the offsets still point at the right lines.
$off1 = (int)$db->val('SELECT off FROM files WHERE day = ?', array($DAY1));
exec('gzip -6 ' . escapeshellarg($L . $DAY1 . '.jsonl'));
$st = gp_lx_run(array('budget' => 0));
list($raw2) = gp_lx_raw($db, $id);
t_ok('rotation: a day compressed after it was indexed is not read again (no re-index, no new row)', $st['ingested'] === 0 && $st['reindexed'] === array()
	&& (int)$db->val('SELECT off FROM files WHERE day = ?', array($DAY1)) === $off1 && (string)$db->val('SELECT name FROM files WHERE day = ?', array($DAY1)) === 'guard-' . $DAY1 . '.jsonl.gz');
t_ok('rotation: Details reads the same line out of the archive now', is_array($raw2) && $raw2['rid'] === $rid);

// Late rows for yesterday: a new plain file (newer than the archive) follows the archive.
$late = array();
for ($i = 0; $i < 4; $i++) { $r = fx_row($t1 + 80000 + $i, $pick); $r['ts'] = round($t1 + 80000 + $i, 3); $late[] = $r; }
file_put_contents($L . $DAY1 . '.jsonl', implode("\n", array_map(function ($r) { return json_encode($r, JSON_UNESCAPED_SLASHES); }, $late)) . "\n");
touch($L . $DAY1 . '.jsonl', time());
touch($L . $DAY1 . '.jsonl.gz', time() - 600);
$st = gp_lx_run(array('budget' => 0));
t_ok('late rows: a plain file newer than the archive is read after it (4 rows)', $st['ingested'] === 4 && $st['reindexed'] === array());
$late_id = (int)$db->val('SELECT id FROM requests WHERE rid = ?', array($late[2]['rid']));
// The rotation merges them: archive + gzip(plain) as one multi-member archive with the plain file's time; the plain file still exists for a
// moment (it is not newer than the archive): nothing may be counted twice.
$tmp = $L . $DAY1 . '.jsonl.gz.tmp';
exec('{ cat ' . escapeshellarg($L . $DAY1 . '.jsonl.gz') . ' && gzip -6 -c ' . escapeshellarg($L . $DAY1 . '.jsonl') . '; } > ' . escapeshellarg($tmp));
touch($tmp, filemtime($L . $DAY1 . '.jsonl'));
rename($tmp, $L . $DAY1 . '.jsonl.gz');
$st = gp_lx_run(array('budget' => 0));
t_ok('rotation merge, while both files exist (plain not newer than the archive): nothing read twice', $st['ingested'] === 0 && $st['reindexed'] === array());
unlink($L . $DAY1 . '.jsonl');
$st = gp_lx_run(array('budget' => 0));
list($raw3) = gp_lx_raw($db, $late_id);
t_ok('rotation merge done (one multi-member archive): no row twice, the late row is read back from the second gzip member',
	$st['ingested'] === 0 && $st['reindexed'] === array() && is_array($raw3) && $raw3['rid'] === $late[2]['rid']
	&& (int)$db->val('SELECT count(*) FROM requests WHERE rid = ?', array($late[2]['rid'])) === 1);
$ROWS = array_merge($ROWS, $late);

// Backfill: the older (compressed) days, newest first, with progress; a small time budget makes it resumable. The rows-per-second limit
// makes the number of runs independent of the machine's speed: at 4 000 rows a second a batch is 800 lines, and the wait after the first
// batch of a run (its rows are due 0.1 s later) reaches the end of the 0.05 s budget, so every run writes one batch (ten runs here).
gp_lx_request_set('backfill', 'tester');
$runs = 0; $prog = array();
do {
	$st = gp_lx_run(array('budget' => 0.05, 'throttle' => 100, 'max_rps' => 4000));
	$prog[] = $st['backfill'];
	$runs++;
} while (($st['backfill']['state'] ?? '') === 'running' && $runs < 200);
$all_days = array($DAY0, $DAY1, $DAY2, $DAY3);
$ref_all = ref_rows($all_days);
t_ok('backfill (asked for on Health and tasks): every retained day is in the index, ' . $runs . ' runs of 0.05 s, resumed where each stopped', $st['backfill']['state'] === 'done'
	&& $st['rows'] === count($ref_all) && (int)$db->val('SELECT count(*) FROM requests') === count($ref_all) && $runs >= 5);
t_ok('backfill: progress (days done of days total, rows, the user who asked) and scope_from at the oldest day', $prog[0]['days_total'] === 2 && $st['backfill']['days_done'] === 2
	&& $st['backfill']['by'] === 'tester' && $st['backfill']['rows'] === 4500 && (string)gp_lx_meta($db, 'scope_from') === $DAY3);
t_ok('backfill: the corrupt line of the older day is skipped and counted', (int)$db->val('SELECT bad FROM files WHERE day = ?', array($DAY2)) === 1);
t_ok('backfill: no outcome lost at a batch or run boundary', (int)$db->val('SELECT count(*) FROM requests WHERE st IS NOT NULL') === count(array_filter($ref_all, function ($r) { return $r['_out'] !== null; })));
t_ok('backfill: no request id twice', (int)$db->val('SELECT count(*) FROM (SELECT rid FROM requests GROUP BY rid HAVING count(*) > 1)') === 0);

// ------------------------------------------------------------------ search
echo "--- search\n";
$ctx_none = null;
$cases = array(
	array(), array('act' => '403'), array('act' => 'allow'), array('act' => 'allow', 'act_op' => 'not'), array('act' => '403,429'), array('act' => 'ALLOW'), array('act' => '(none)'),
	array('ip' => '203.0.113.5'), array('ip' => '203.0.113.0/24'), array('ip' => '2001:db8::/32'), array('ip' => '203.0.113.5', 'ip_op' => 'not'), array('ip' => '(none)'),
	array('ip' => '10.1.2.3,2001:db8::1'), array('ip' => '1.2.3.4'), array('ip' => '203.0.113.0/33'), array('ip' => '203.0.113.0/24', 'ip_op' => 'not'), array('ip' => '0.0.0.0/0'),
	array('dev' => 'devA'), array('dev' => '(none)'), array('dev' => 'devA', 'dev_op' => 'not'), array('dev' => 'devA,(none)'), array('dev' => '(none)', 'dev_op' => 'not'), array('dev' => 'devC%_'),
	array('ua' => 'chrome'), array('ua' => '%'), array('ua' => '_'), array('ua' => '\\'), array('ua' => 'mozilla'), array('ua' => 'curl', 'ua_op' => 'not'), array('ua' => 'zzz-nothing'),
	array('path' => '/shop'), array('path' => '%'), array('path' => '_'), array('path' => 'shop', 'path_op' => 'not'),
	array('method' => 'GET'), array('method' => 'post', 'method_op' => 'not'), array('method' => '(none)'),
	array('cc' => 'IR'), array('cc' => 'DE'), array('cc' => '(none)'), array('cc' => 'IR', 'cc_op' => 'not'), array('cc' => 'IR,(none)'),
	array('asn' => '1234'), array('asn' => '(none)'), array('asn' => '1234', 'asn_op' => 'not'), array('asn' => 'AS1234'),
	array('status' => '2xx'), array('status' => '404'), array('status' => '4xx'), array('status' => '5xx,3xx'), array('status' => '(none)'), array('status' => '2xx', 'status_op' => 'not'),
	array('botv' => 'ok'), array('botv' => '(none)'), array('botv' => 'ok', 'botv_op' => 'not'),
	array('tok' => 'v'), array('tok' => '(none)'), array('tok' => 'v', 'tok_op' => 'not'),
	array('ovr' => 'allow'), array('ovr' => '(none)'), array('ovr' => '(none)', 'ovr_op' => 'not'),
	array('sh' => '1'), array('hold' => '1'), array('hold' => '1', 'hold_op' => 'not'),
	array('reason' => 'RULE:r1'), array('reason' => '(none)'), array('reason' => 'STAFF', 'reason_op' => 'not'), array('reason' => 'RULE:r1,STAFF'), array('reason' => 'RULE'),
	array('ipl' => 'allow'), array('ipl' => 'block'), array('ipl' => '(none)'), array('ipl' => 'allow', 'ipl_op' => 'not'),
	array('ipln' => 'office'), array('ipln' => 'bad', 'ipln_op' => 'not'), array('ipln' => '(none)'),
	array('wa' => 'yes'), array('wa' => 'no_token'),
	array('qs' => 'route'), array('qs' => 'a=1', 'qs_op' => 'is'), array('qs' => 'a=', 'qs_op' => 'not'), array('qs' => 'search=\\w', 'qs_op' => 're'), array('qs' => '(none)', 'qs_op' => 'is'), array('qs' => '%'),
	array('qpn' => 'search'), array('qpn' => 'a', 'qp' => '1', 'qp_op' => 'is'), array('qp' => 'x', 'qp_op' => 'not'),
	array('sc_min' => '50'), array('sc_max' => '10'), array('esc_min' => '30', 'esc_max' => '60'),
	array('ip' => '203.0.113.5', 'act' => '403'), array('ua' => 'chrome', 'act' => 'allow'), array('dev' => 'devA', 'status' => '2xx'),
	array('path' => '/shop', 'method' => 'GET', 'cc' => 'IR'), array('ip' => '203.0.113.0/24', 'ua' => 'curl', 'ua_op' => 'not'), array('act' => '403', 'sc_min' => '40'),
	array('ua' => 'mozilla', 'path' => 'p1', 'act' => '429,403'), array('dev' => 'devB', 'ip' => '2001:db8::/32', 'tok' => 'v'), array('act' => 'challenge', 'wa' => 'no_token'),
	array('reason' => 'SH_RULE:r2', 'ipl' => 'block', 'qs' => 'a'),
);
$bad = array(); $total_bad = array(); $nexact = 0;
foreach ($cases as $c) {
	$f = fq($c);
	$want = array();
	foreach ($ref_all as $r) { if (gp_log_match($r, $f)) { $want[] = $r; } }
	list($got, $pages, $first) = all_pages($db, $f);
	$k = http_build_query($c);
	if (rids($got) !== rids($want)) { $bad[] = $k . ' (index ' . count($got) . ', JSONL ' . count($want) . ')'; continue; }
	if ($first['exact']) {
		$nexact++;
		$exp = min(GP_LXS_COUNT_CAP, count($want));
		if ($first['total'] !== $exp || $first['total_capped'] !== (count($want) > GP_LXS_COUNT_CAP)) { $total_bad[] = $k . ' total ' . var_export($first['total'], true) . ' want ' . $exp; }
	}
}
t_ok('every filter of the Request log, is / is not / (none), alone and combined (' . count($cases) . ' sets): the index search returns exactly the rows of a '
	. 'brute-force scan of the JSONL with gp_log_match, in the same order, over every retained day' . ($bad ? ' -- ' . implode('; ', $bad) : ''), !$bad);
t_ok('the total of the first page is exact where every filter is in the SQL (' . $nexact . ' sets), "10,000+" past the cap' . ($total_bad ? ' -- ' . implode('; ', $total_bad) : ''), !$total_bad && $nexact > 60);
$fa = fq(array());
$r1 = gp_lx_search($db, $fa, array('count' => true));
t_ok('no filter: 100 rows per page by default, newest first, the total capped at 10,000 ("10,000+"), a cursor for the next page', count($r1['rows']) === GP_LXS_PAGE
	&& $r1['rows'][0]['rid'] === $ref_all[0]['rid'] && $r1['total'] === GP_LXS_COUNT_CAP && $r1['total_capped'] && $r1['next'] === $r1['rows'][99]['_id']);

// Keyset pages while new rows arrive: page 2 continues page 1 exactly; the new rows are only on a new first page.
$fp = fq(array('act' => 'allow'));
$p1 = gp_lx_search($db, $fp, array('limit' => 50));
$extra = array();
for ($i = 0; $i < 30; $i++) { $r = fx_row($tnow + 100 + $i, $pick); $r['ts'] = round($tnow + 100 + $i, 3); $r['act'] = 'allow'; $extra[] = $r; }
file_put_contents($L . $DAY0 . '.jsonl', implode("\n", array_map(function ($r) { return json_encode($r, JSON_UNESCAPED_SLASHES); }, $extra)) . "\n", FILE_APPEND);
gp_lx_run(array('budget' => 0));
$p2 = gp_lx_search($db, $fp, array('limit' => 50, 'before' => $p1['next']));
$want_allow = array_values(array_filter($ref_all, function ($r) use ($fp) { return gp_log_match($r, $fp); }));
t_ok('pages while new rows arrive (30 new rows between page 1 and page 2): page 2 is exactly rows 51-100 of the first search, nothing repeated or skipped',
	rids(array_merge($p1['rows'], $p2['rows'])) === array_slice(rids($want_allow), 0, 100));
$p1b = gp_lx_search($db, $fp, array('limit' => 50));
t_ok('...and a new first page starts with the 30 new rows', array_slice(rids($p1b['rows']), 0, 30) === array_reverse(rids($extra)));
$ROWS = array_merge($ROWS, $extra);
$ref_all = ref_rows($all_days);

// LIKE escaping: % _ \ are literal.
$like = function ($q, $key = 'ua') use ($db) { $res = all_pages($db, fq(array($key => $q)))[0]; return array_values(array_unique(array_map(function ($r) use ($key) { return $key === 'ua' ? $r['ua'] : $r['p']; }, $res))); };
$u1 = $like('%'); $u2 = $like('_'); $u3 = $like('\\'); $p3 = $like('%', 'path');
sort($u1); sort($u2); sort($u3);
t_ok('LIKE escaping: "%" finds only the user agent with a %, "_" only the one with an underscore, "\\" only the one with a backslash, path "%" only /a%b',
	$u1 === array('Weird 100% UA') && $u2 === array('under_score UA') && $u3 === array('back\\slash UA') && $p3 === array('/a%b'));
t_ok('user agent contains is case-insensitive like the JSONL scan ("mozilla" also finds "MOZILLA upper")', in_array('MOZILLA upper', $like('mozilla'), true) && in_array('Mozilla/5.0 Chrome/130', $like('mozilla'), true));

// A term that matches more than GP_LXS_IN_MAX user agents or paths: the id list goes into a TEMP table on the read-only reader.
$extra = array();
for ($i = 0; $i < 260; $i++) {
	$r = fx_row($tnow + 200 + $i * 0.5, $pick); $r['ts'] = round($tnow + 200 + $i * 0.5, 3);
	$r['ua'] = 'ManyAgent/' . $i . ' (test)'; $r['p'] = '/many/' . $i; $r['act'] = 'allow'; $r['dev'] = ''; $r['ovr'] = ''; $r['sh'] = 0; $r['hold'] = 0;
	$extra[] = $r;
}
file_put_contents($L . $DAY0 . '.jsonl', implode("\n", array_map(function ($r) { return json_encode($r, JSON_UNESCAPED_SLASHES); }, $extra)) . "\n", FILE_APPEND);
gp_lx_run(array('budget' => 0));
$ROWS = array_merge($ROWS, $extra);
$ref_all = ref_rows($all_days);
$many_ok = true; $many_n = array();
foreach (array(array('ua' => 'manyagent/'), array('path' => '/many/', 'ua' => 'ManyAgent'), array('ua' => 'ManyAgent', 'ua_op' => 'not'), array('path' => '/many/', 'path_op' => 'not', 'act' => 'allow')) as $c) {
	$f = fq($c);
	list($got, , $first) = all_pages($db, $f);
	$want = array_values(array_filter($ref_all, function ($r) use ($f) { return gp_log_match($r, $f); }));
	$many_n[] = count($got);
	if (rids($got) !== rids($want) || $first['error'] !== '') { $many_ok = false; }
}
$ex = gp_lx_explain($db, fq(array('ua' => 'ManyAgent')));
t_ok('a term matching 260 user agents or paths (more than ' . GP_LXS_IN_MAX . ', a TEMP table on the read-only reader): is and is not give the rows of the JSONL scan (' . implode(' / ', $many_n) . ')',
	$many_ok && $many_n[0] === 260 && $many_n[1] === 260 && $many_n[2] > 1000 && implode(' | ', $ex) !== '' && strpos(implode(' | ', $ex), 'SCAN r') === false);
$wrote = false;
try { $db->temp(function ($d) { $d->run('INSERT INTO meta (k, v) VALUES (?, ?)', array('x', 'y')); }); $wrote = true; } catch (\Throwable $e) { /* refused: the file is open read only */ }
t_ok('the reader still cannot write the index while query_only is lifted for a TEMP table (the file is open read only), and query_only is back on after',
	!$wrote && (int)$db->val('SELECT count(*) FROM meta WHERE k = ?', array('x')) === 0 && (int)$db->val('PRAGMA query_only') === 1);

// The date range.
list($fm, $tm) = gp_lxs_range(array('from' => substr($DAY2, 0, 4) . '-' . substr($DAY2, 4, 2) . '-' . substr($DAY2, 6, 2), 'to' => substr($DAY1, 0, 4) . '-' . substr($DAY1, 4, 2) . '-' . substr($DAY1, 6, 2)));
$fr = fq(array('act' => '403'));
list($got) = all_pages($db, $fr, array('from_ms' => $fm, 'to_ms' => $tm));
$want = array_values(array_filter($ref_all, function ($r) use ($fr, $fm, $tm) { $ms = (int)round($r['ts'] * 1000); return $ms >= $fm && $ms <= $tm && gp_log_match($r, $fr); }));
t_ok('date range (from ' . $DAY2 . ' to ' . $DAY1 . ', action 403): exactly the rows of those two days', rids($got) === rids($want) && count($want) > 100);
list($hm, $hm2) = gp_lxs_range(array('date' => $DAY1, 't' => '09:00'));
t_ok('an old hour link (date=YYYYMMDD&t=HH:MM, the dashboard chart) is that hour; date alone is that day', $hm === mktime(9, 0, 0, (int)substr($DAY1, 4, 2), (int)substr($DAY1, 6, 2), (int)substr($DAY1, 0, 4)) * 1000
	&& $hm2 === $hm + 3600000 - 1 && gp_lxs_range(array('date' => $DAY1))[1] - gp_lxs_range(array('date' => $DAY1))[0] === 86400000 - 1);
t_ok('a range typed backwards is swapped; a bad date is ignored', gp_lxs_range(array('from' => '2026-12-10', 'to' => '2026-12-01'))[0] < gp_lxs_range(array('from' => '2026-12-10', 'to' => '2026-12-01'))[1]
	&& gp_lxs_range(array('from' => '2026-02-30'))[0] === 0 && gp_lxs_range(array('from' => 'x'))[0] === 0);

// The time budget: a search that runs out returns what it has and a cursor that resumes exactly there.
$fb = fq(array('sc_min' => '99', 'act' => 'allow'));
$want = array_values(array_filter($ref_all, function ($r) use ($fb) { return gp_log_match($r, $fb); }));
$got = array(); $before = 0; $parts = 0; $n = 0;
do { $res = gp_lx_search($db, $fb, array('budget' => 0.0, 'limit' => 100, 'before' => $before)); foreach ($res['rows'] as $r) { $got[] = $r; } if ($res['partial']) { $parts++; } $before = (int)$res['next']; } while ($res['next'] !== null && ++$n < 5000);
t_ok('time budget: a search that runs out of time says so (partial, searched_to) and its cursor resumes exactly; all pages together are the full result', $parts > 0 && rids($got) === rids($want));

// The exclusions (hidden rows) are applied after the SQL and counted.
$ctx = gp_monitor_ctx(array('hide_panel' => false, 'hide_exempt' => true, 'hide_allow' => true, 'hide_server' => true, 'server_ips' => array('10.1.2.3'), 'hide_crawlers' => true, 'allow_lists' => array()), '', array(), true);
$fh2 = fq(array('act' => 'allow,exempt,allow_bot,403'));
list($got, , $first) = all_pages($db, $fh2, array('hide' => $ctx), 100);
$want = array(); $hidden = 0;
foreach ($ref_all as $r) { if (!gp_log_match($r, $fh2)) { continue; } if (gp_monitor_hidden($r, $ctx) !== '') { $hidden++; continue; } $want[] = $r; }
t_ok('exclusions (exempt, allow lists and staff, the server, crawlers): the same rows as the JSONL pager would show, the hidden ones counted', rids($got) === rids($want) && $first['hidden'] > 0 && !$first['exact']);
gp_monitor_ctx(null, null, null, true);

// EXPLAIN QUERY PLAN: the indexed filters lead through their index, never a full scan of requests.
$plans = array(
	'IP is' => array(array('ip' => '203.0.113.5'), 'ix_r_ip'), 'IP in a CIDR' => array(array('ip' => '203.0.113.0/24'), 'ix_r_ip'),
	'device is' => array(array('dev' => 'devA'), 'ix_r_dev'), 'UA contains' => array(array('ua' => 'curl'), 'ix_r_ua'),
	'path contains' => array(array('path' => 'wp-login'), 'ix_r_path'), 'action is' => array(array('act' => '403,429'), 'ix_r_act'),
	'action is + IP' => array(array('act' => '403', 'ip' => '198.51.100.9'), 'ix_r_ip'), 'UA contains + action' => array(array('ua' => 'curl', 'act' => '403'), 'ix_r_ua'),
	'device + status' => array(array('dev' => 'devB', 'status' => '4xx'), 'ix_r_dev'),
	'action allow (most rows)' => array(array('act' => 'allow'), 'INTEGER PRIMARY KEY'), 'no filter' => array(array(), 'INTEGER PRIMARY KEY'),
	'method + score' => array(array('method' => 'POST', 'sc_min' => '50'), 'INTEGER PRIMARY KEY'),
);
$pbad = array();
foreach ($plans as $name => $p) {
	$ex = gp_lx_explain($db, fq($p[0]));
	$txt = implode(' | ', $ex);
	if (strpos($txt, $p[1]) === false || preg_match('/\bSCAN (r|requests)\b/', $txt)) { $pbad[] = $name . ': ' . $txt; }
	echo "      plan  $name: $txt\n";
}
t_ok('EXPLAIN QUERY PLAN: address, CIDR, device, user agent, path and action lead through their index; everything else walks the time order (a range of the primary key); no full scan' . ($pbad ? ' -- ' . implode('; ', $pbad) : ''), !$pbad);

// The Details row from the index, the original line on demand.
$ix = gp_lx_row_by_id($db, (int)$r1['rows'][5]['_id']);
list($rawx) = gp_lx_raw($db, (int)$r1['rows'][5]['_id']);
t_ok('Details: built from the index row (no file read), the full original line by its id on demand', is_array($ix) && $ix['rid'] === $r1['rows'][5]['rid'] && !isset($ix['uah'])
	&& is_array($rawx) && $rawx['rid'] === $ix['rid'] && isset($rawx['uah']) && gp_lx_row_by_id($db, 1) === null && gp_lx_raw($db, 1)[0] === null);

// The Request log page and its JSON answer (gp_lxs_page / gp_lxs_answer), as the panel's route builds them.
$lxs = array('mode' => 'index', 'db' => $db, 'scope_from' => (string)gp_lx_meta($db, 'scope_from'), 'status' => null);
$pg = gp_lxs_page(fq(array('act' => '403')), array('act' => '403', 'x' => '0'), $lxs);
$an = gp_lxs_answer($pg);
$want403 = array_values(array_filter($ref_all, function ($r) { return ($r['act'] ?? '') === '403'; }));
t_ok('the JSON answer of a first page: ok, 100 rows rendered (index ids, the date in the time cell), the exact total, the cursor, the address without a cursor',
	$an['ok'] === true && $an['first'] === true && $an['shown'] === 100 && preg_match_all('~<tr data-row data-src="index\.php\?r=logs&amp;ix=\d+&amp;frag=1~', $an['list_html']) === 100 && strpos($an['list_html'], '<table class="g-t" data-logs="table">') !== false
	&& preg_match_all('~<time class="g-ltr" datetime="[^"]+" title="\d{4}-\d\d-\d\d \d\d:\d\d:\d\d">~', $an['list_html']) === 100 && $an['total'] === count($want403) && !$an['total_approx'] && is_string($an['next']) && ctype_digit($an['next'])
	&& strpos($an['url'], 'act=403') !== false && strpos($an['url'], 'before=') === false && strpos($an['more_html'], 'before=' . $an['next']) !== false && isset($an['chips_html'], $an['export_url']));
$pg2 = gp_lxs_page(fq(array('act' => '403')), array('act' => '403', 'x' => '0', 'before' => $an['next'], 'k' => '100'), $lxs);
$an2 = gp_lxs_answer($pg2);
t_ok('...Load more: the next 100 rows for the table and for the phone list only (no table head, no list, no total), nothing of the first page again',
	$an2['first'] === false && !isset($an2['list_html']) && !isset($an2['total']) && substr_count($an2['rows_html'], '<tr data-row ') === min(100, count($want403) - 100)
	&& substr_count($an2['cards_html'], '<a class="g-prow"') === min(100, count($want403) - 100) && strpos($an2['rows_html'], '<table') === false && strpos($an2['rows_html'], '<thead') === false && !array_intersect(rids($pg['res']['rows']), rids($pg2['res']['rows']))
	&& rids(array_merge($pg['res']['rows'], $pg2['res']['rows'])) === array_slice(rids($want403), 0, count($pg['res']['rows']) + count($pg2['res']['rows'])));
$bad = gp_lxs_page(fq(array()), array('before' => '12abc', 'k' => '-3', 'from' => 'yesterday', 'x' => '0'), $lxs);
t_ok('...a cursor, a row number or a range that is not a number is ignored (the first page)', $bad['before'] === '' && $bad['start'] === 0 && $bad['from'] === '' && $bad['res']['total'] !== null);
$json = json_encode(gp_lxs_answer($bad), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
t_ok('...the answer is valid JSON, the cursor a string (an id does not fit a JavaScript number)', is_string($json) && is_array(json_decode($json, true)) && is_string(json_decode($json, true)['next']));
$ev = array('ua' => '<script>alert(1)</script>', 'p' => '/"><img src=x onerror=alert(1)>', 'ip' => '1.2.3.4', 'act' => 'allow', 'rid' => 'x', 'ts' => time(), '_id' => 5, 'rs' => array('<b>X</b>'), 'm' => '<i>');
$eh = gp_lxs_rows_html(array($ev), array('mode' => 'ix', 'wrap' => true));
t_ok('the rows escape what the clients wrote (path, method, reasons)', strpos($eh, '<img') === false && strpos($eh, '<i>') === false && strpos($eh, '<b>X') === false && strpos($eh, '&lt;img') !== false);
$cov0 = gp_lxs_coverage(array('scope_from' => $DAY0, 'status' => null), 0);
$cov1 = gp_lxs_coverage(array('scope_from' => $DAY0, 'status' => null), mktime(0, 0, 0) * 1000 + 1000);
t_ok('coverage: a search reaching days older than the index holds says so (scope, oldest retained day); a range inside the index does not',
	is_array($cov0) && $cov0['scope'] === $DAY0 && $cov0['oldest'] < $DAY0 && $cov1 === null && gp_lxs_coverage(array('scope_from' => '19990101', 'status' => null), 0) === null);
$rm = gp_lx_raw_many($db, $pg['res']['rows']);
$rm_ok = count($rm) === count($pg['res']['rows']);
foreach ($rm as $i => $r) {
	$ixr = $pg['res']['rows'][$i];
	if (!isset($r['uah']) || $r['rid'] !== $ixr['rid'] || (($ixr['_out']['st'] ?? null) !== ($r['_out']['st'] ?? null))) { $rm_ok = false; }
}
t_ok('Export CSV in index mode: the page\'s original lines read in one pass per day file, in the same order, each with its outcome', $rm_ok);
$ca = array(gp_lx_card_action('backfill', 'tester'), gp_lx_request_get());
$cb = array(gp_lx_card_action('cancel', 'tester'), gp_lx_request_get());
$cc = array(gp_lx_card_action('off', 'tester'), gp_lx_is_off(), gp_lx_card_action('on', 'tester'), gp_lx_is_off());
t_ok('Health and tasks actions: Build asks the job (a request file, 0600), Cancel replaces it, Turn off / on is a switch beside the index; nothing else is accepted',
	$ca[0][0] && !empty($ca[1]['backfill']) && $ca[1]['by'] === 'tester' && (fileperms(gp_lx_request_path()) & 0777) === 0600 && $cb[0][0] && !empty($cb[1]['cancel']) && empty($cb[1]['backfill'])
	&& $cc[0][0] && $cc[1] === true && $cc[2][0] && $cc[3] === false && gp_lx_card_action('drop', 'tester')[0] === false);
@unlink(gp_lx_request_path());
$card = gp_lx_card();
t_ok('Health and tasks card: mode, rows, size, the web server\'s PHP and SQLite', $card['state']['mode'] === 'index' && $card['bytes'] > 0 && $card['web']['sqlite'] !== '' && $card['web']['php'] === PHP_VERSION);
gp_lx_state(true);
$lxs['db'] = $db = gp_lx_open_reader();

// The sqlite3 extension gives the same answers.
if (class_exists('SQLite3', false)) {
	putenv('GV_LOGINDEX_DRIVER=sqlite3');
	$db3 = gp_lx_open_reader();
	$same = $db3->kind === 'sqlite3';
	foreach (array(array('ip' => '203.0.113.0/24'), array('ua' => 'chrome', 'act' => 'allow'), array('dev' => '(none)', 'status' => '4xx'), array()) as $c) {
		$f = fq($c);
		if (rids(all_pages($db3, $f)[0]) !== rids(all_pages($db, $f)[0])) { $same = false; }
	}
	$db3->close();
	putenv('GV_LOGINDEX_DRIVER');
	t_ok('the sqlite3 extension (when pdo_sqlite is missing) gives the same rows as pdo_sqlite', $same);
}

// ------------------------------------------------------------------ fallback, retention, broken file, rebuild
echo "--- fallback and maintenance\n";
putenv('GV_LOGINDEX_DRIVER=none');
$s = gp_lx_state(true);
$jr = gp_lx_run(array('budget' => 0));
putenv('GV_LOGINDEX_DRIVER');
t_ok('no SQLite extension (simulated): the Request log falls back (why no_driver) and the job records it, nothing fatal', $s['mode'] === 'fallback' && $s['why'] === 'no_driver' && $jr['mode'] === 'no_driver' && !$jr['ok']);
gp_lx_set_off(true);
$s = gp_lx_state(true);
$jr = gp_lx_run(array('budget' => 0));
gp_lx_set_off(false);
t_ok('switched off on Health and tasks: fallback (why off), the job does nothing', $s['why'] === 'off' && $jr['mode'] === 'off' && gp_lx_state(true)['mode'] === 'index');

// A day whose files are gone, and retention.
$before_rows = (int)$db->val('SELECT count(*) FROM requests');
$d3rows = (int)$db->val('SELECT rows FROM files WHERE day = ?', array($DAY3));
$cfg_txt = file_get_contents($cfg);
file_put_contents($cfg, str_replace("['log_retention_days'] = 30;", "['log_retention_days'] = 3;", $cfg_txt));
$st = gp_lx_run(array('budget' => 0, 'today' => date('Ymd', strtotime('+1 day'))));
file_put_contents($cfg, $cfg_txt);
t_ok('retention (log_retention_days 3, run the next day): the day past the window is deleted from the index, its files untouched', !in_array($DAY3, array_column($st['days'], 'day'), true)
	&& (int)$db->val('SELECT count(*) FROM requests') === $before_rows - $d3rows && is_file($L . $DAY3 . '.jsonl.gz') && !empty($st['retention']['complete']));
t_ok('retention: user agents, paths and addresses no row uses any more are removed, the free pages handed back (incremental vacuum)',
	(int)$db->val('SELECT count(*) FROM ua WHERE NOT EXISTS (SELECT 1 FROM requests WHERE requests.ua_id = ua.ua_id)') === 0 && (int)$db->val('PRAGMA freelist_count') < 64
	&& (int)$db->val('PRAGMA auto_vacuum') === 2);
unlink($L . $DAY3 . '.jsonl.gz');             // the rotation deletes the expired day too
unlink($L . $DAY2 . '.jsonl.gz');
$d2rows = (int)$db->val('SELECT rows FROM files WHERE day = ?', array($DAY2));
$st = gp_lx_run(array('budget' => 0));
t_ok('a day whose files are gone (deleted by the rotation\'s size cap) leaves the index', (int)$db->val('SELECT count(*) FROM files WHERE day = ?', array($DAY2)) === 0
	&& (int)$db->val('SELECT count(*) FROM requests') === $before_rows - $d3rows - $d2rows);

// A replaced day (another first line): read again from its start.
$cnt0 = (int)$db->val('SELECT rows FROM files WHERE day = ?', array($DAY0));
$txt = file_get_contents($L . $DAY0 . '.jsonl');
$first = fx_row($t0 - 1, $pick); $first['ts'] = round($t0 - 1, 3);
file_put_contents($L . $DAY0 . '.jsonl', json_encode($first, JSON_UNESCAPED_SLASHES) . "\n" . $txt);
$st = gp_lx_run(array('budget' => 0));
t_ok('a replaced day (its first line changed) is indexed again from its start, without duplicates', $st['reindexed'] === array($DAY0)
	&& (int)$db->val('SELECT rows FROM files WHERE day = ?', array($DAY0)) === $cnt0 + 1 && (int)$db->val('SELECT count(*) FROM (SELECT rid FROM requests GROUP BY rid HAVING count(*) > 1)') === 0);

// Rebuild (Health and tasks): the file is made again from the logs, with the same rows.
$rows_now = (int)$db->val('SELECT count(*) FROM requests');
$db->close();
gp_lx_request_set('rebuild', 'tester');
$st = gp_lx_run(array('budget' => 0));
$db = gp_lx_open_reader();
t_ok('rebuild: a new file, every retained day read again (the backfill runs at once), the same rows', $st['ok'] && $st['backfill']['state'] === 'done' && (int)$db->val('SELECT count(*) FROM requests') === $rows_now);

// A broken file: the panel falls back (why broken), the job makes a new one.
$db->close();
gp_lx_state(true);
gp_lx_drop($DB);
file_put_contents($DB, str_repeat("not a database\n", 400));
$s = gp_lx_state(true);
$st = gp_lx_run(array('budget' => 0));
$db = gp_lx_open_reader();
t_ok('a corrupt database file: the Request log falls back (why broken) and the next job run builds a new index from the logs', $s['mode'] === 'fallback' && $s['why'] === 'broken'
	&& $st['ok'] && isset($st['rebuilt']) && (int)$db->val('SELECT count(*) FROM requests') > 0 && gp_lx_state(true)['mode'] === 'index');
$db->close();
gp_lx_state(true);

// The job's lock: a second writer at the same time does nothing (scripts/logindex-writer-test.sh runs real processes at the same time).
$lk = fopen($DB . '.lock', 'c'); flock($lk, LOCK_EX);
$m0 = filemtime($DB); $s0 = gp_lx_status();
gp_lx_request_set('backfill', 'tester');
$st = gp_lx_run(array('budget' => 0));
clearstatcache();
flock($lk, LOCK_UN); fclose($lk);
t_ok('one writer: a run while another holds the lock skips without opening the database: file, status and the panel\'s request untouched',
	($st['lock'] ?? '') === 'busy' && filemtime($DB) === $m0 && gp_lx_status() == $s0 && !empty(gp_lx_request_get()['backfill']));
$st = gp_lx_run(array('budget' => 0));
t_ok('...the next run takes the request (the file is gone) and does it', ($st['lock'] ?? '') === '' && gp_lx_request_get() === array() && $st['backfill']['state'] === 'done' && $st['backfill']['by'] === 'tester');
t_ok('...a request is taken by renaming it: nothing is left behind', !glob(gp_lx_request_path() . '.taken*'));

// --------------------------------------------------------------- load on a shared host (2026.12.18)
echo "--- load\n";
$db = gp_lx_open_reader();
$rows_now = (int)$db->val('SELECT count(*) FROM requests');
$ids_now = $db->val('SELECT sum(id % 1000003) FROM requests');
$db->close();
$t = microtime(true);
$st = gp_lx_run(array('budget' => 0, 'throttle' => 100, 'rebuild' => true, 'max_rps' => 2000));
$took = microtime(true) - $t;
$db = gp_lx_open_reader();
t_ok(sprintf('rows-per-second limit: a rebuild of %d rows at --max-rows-per-second=2000 took %.2f s (%d rows/s, at most 2000)', $rows_now, $took, (int)round($rows_now / max(0.001, $took))),
	$st['ok'] && (int)$db->val('SELECT count(*) FROM requests') === $rows_now && $rows_now / $took <= 2000 * 1.03 && $took >= $rows_now / 2000 - 0.05);
t_ok('...the same rows as before (ids included)', $db->val('SELECT sum(id % 1000003) FROM requests') === $ids_now);
t_ok(sprintf('...in batches of 400 lines (a fifth of a second of rows), slept %.2f s between them, recorded in the status', (float)$st['paced_s']),
	$st['batch'] === 400 && $st['max_rps'] === 2000 && $st['paced_s'] > 0.2 && $st['throttle'] === 100);
$db->close();
$t = microtime(true);
$st = gp_lx_run(array('budget' => 0, 'throttle' => 100, 'rebuild' => true, 'max_rps' => 0));
$took0 = microtime(true) - $t;
t_ok(sprintf('...without the limit the same rebuild takes %.2f s, batches of 4000 lines, no sleep', $took0), $st['ok'] && $took0 < $took && $st['batch'] === 4000 && (float)$st['paced_s'] === 0.0);
$t = microtime(true);
$st = gp_lx_run(array('budget' => 0, 'throttle' => 25, 'rebuild' => true, 'max_rps' => 0));
$took25 = microtime(true) - $t;
t_ok(sprintf('...--throttle=25 rests three times as long as each batch took: %.2f s in all, %.2f s of it resting', $took25, (float)$st['rested_s']),
	$st['ok'] && $st['rested_s'] > 0 && $took25 > $took0 && $st['throttle'] === 25);
$cx = gp_lx_cx(null, array('max_rps' => 5000));
t_ok('the default of the command line is 5000 rows a second (GP_LX_MAX_RPS), batches of 1000 lines then', GP_LX_MAX_RPS === 5000 && $cx['batch'] === 1000);
$cx = gp_lx_cx(null, array('max_rps' => 100));
$t = microtime(true); gp_lx_pace($cx, 50); $t1 = microtime(true) - $t;
usleep(1500000);
$t = microtime(true); gp_lx_pace($cx, 150); $t2 = microtime(true) - $t;
t_ok(sprintf('the limit saves at most one second of rows: after 1.5 s idle, 150 rows at 100/s wait %.2f s (not 0)', $t2), $t1 >= 0.45 && $t2 >= 0.45 && $t2 < 0.6);
$cli = (string)file_get_contents($ROOT . '/scripts/logindex.php');
t_ok('the command line: --max-rows-per-second (GV_LOGINDEX_MAX_RPS, default GP_LX_MAX_RPS) on cron, backfill and rebuild, and nice 19 before it writes',
	strpos($cli, "\$opt('max-rows-per-second'") !== false && strpos($cli, 'GV_LOGINDEX_MAX_RPS') !== false && strpos($cli, 'GP_LX_MAX_RPS') !== false
	&& substr_count($cli, "'max_rps' => \$max_rps") === 2 && strpos($cli, 'proc_nice(19)') !== false);

// --------------------------------------------------------------- one visitor on one day (the visitor page, 2026.12.22)
echo "--- visitor lookup from the index\n";
gp_lx_run(array('budget' => 0));
gp_lx_state(true);
$VIP = '203.0.113.5';
$want = function ($day, $ip) { return array_slice(rids(array_values(array_filter(ref_rows(array($day)), function ($r) use ($ip) { return $r['ip'] === $ip; }))), 0, 60); };
list($ir, $id) = gp_identity_search($VIP, 60, array(), array($DAY1), 30);
t_ok('a day the index holds is answered from it: the same newest 60 rows as the file, outcomes joined, state full', rids($ir) === $want($DAY1, $VIP)
	&& $id[0]['source'] === 'index' && $id[0]['state'] === 'full' && count(array_filter($ir, function ($r) { return isset($r['_out']['st']); })) > 0);
// Lines written after the last run are not in the index yet: they are read from the file, newest first.
$late = fx_row(time(), $pick); $late['ip'] = $VIP; $late['rid'] = 'ffffffffffff';
file_put_contents($L . $DAY0 . '.jsonl', json_encode($late, JSON_UNESCAPED_SLASHES) . "\n" . json_encode(array('o' => 1, 'rid' => 'ffffffffffff', 'st' => 418)) . "\n", FILE_APPEND);
gp_lx_state(true);
list($ir, $id) = gp_identity_search($VIP, 60, array(), array($DAY0), 30);
t_ok('...a request the job has not read yet is there too, first, with its outcome', ($ir[0]['rid'] ?? '') === 'ffffffffffff' && (int)($ir[0]['_out']['st'] ?? 0) === 418
	&& $id[0]['source'] === 'index' && count(array_unique(rids($ir))) === count($ir));
list($ir, $id) = gp_identity_search('198.51.100.250', 60, array(), array($DAY0, $DAY1), 30);
t_ok('...an address seen nowhere: both days searched whole, from the index', $ir === array() && $id[0]['state'] === 'all' && $id[1]['state'] === 'all' && $id[0]['source'] === 'index' && $id[1]['source'] === 'index');
list($ir, $id) = gp_identity_search($VIP, 60, array('act' => array('v' => array('403'), 'not' => false)), array($DAY1), 30);
t_ok('...the page\'s action filter applies to index rows', $ir !== array() && count(array_filter($ir, function ($r) { return $r['act'] !== '403'; })) === 0);
$dv = 'devA';
list($ir, $id) = gp_identity_search($dv, 60, array(), array($DAY1), 30);
t_ok('...a device id too', $ir !== array() && count(array_filter($ir, function ($r) use ($dv) { return $r['dev'] !== $dv; })) === 0 && $id[0]['source'] === 'index');
// The day is compressed and bigger than what the file reader may stream: the index still holds all of it.
if (is_file($L . $DAY1 . '.jsonl')) {                     // (an earlier section may have rotated it already)
	file_put_contents($L . $DAY1 . '.jsonl.gz', gzencode((string)file_get_contents($L . $DAY1 . '.jsonl'), 6));
	unlink($L . $DAY1 . '.jsonl');
}
gp_lx_run(array('budget' => 0));
gp_lx_state(true);
$GLOBALS['gp_logp_gz_max'] = 65536;
list($ir, $id) = gp_identity_search($VIP, 60, array(), array($DAY1), 30);
t_ok('...a compressed day past the file reader\'s byte cap: the index answers, newest rows and all', rids($ir) === $want($DAY1, $VIP) && $id[0]['source'] === 'index' && $id[0]['state'] === 'full');
// The archive changed and the job has not read it again: the file answers, and says the day is cut.
touch($L . $DAY1 . '.jsonl.gz', time() - 5);
gp_lx_state(true);
list($ir, $id) = gp_identity_search($VIP, 60, array(), array($DAY1), 30);
t_ok('...an archive that changed since it was indexed is read from the file; past the cap it is "cut", never whole', $id[0]['source'] === 'file' && $id[0]['state'] === 'cut');
unset($GLOBALS['gp_logp_gz_max']);
gp_lx_set_off(true);
gp_lx_state(true);
list($ir, $id) = gp_identity_search($VIP, 60, array(), array($DAY1), 30);
t_ok('...with the index switched off the file answers', $id[0]['source'] === 'file' && rids($ir) === $want($DAY1, $VIP));
gp_lx_set_off(false);
gp_lx_state(true);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
