<?php
// Self-test of System -> Export -> Queries (panel/queries.php, scripts/queries.php, scripts/queries-cron.sh, scripts/daily-report.sql.txt).
//   php scripts/queries-selftest.php
// The text is split as pasted; every statement that is not one SELECT is refused and changes nothing (tried a second time without the check of
// the text, so that SQLite's authorizer is tested alone); a driver without an authorizer refuses the run; a real run by queries-cron.sh stops a
// query that never ends and goes on with the next; rows, cells and the file are cut and say so; secrets, phone numbers and key parameters
// planted in the log and in the panel's own files never come out, in any spelling a query can make; masking; one audit entry per run; the daily
// report runs. Everything that opens a database is done with each driver that has an authorizer: SQLite3, and PDO from PHP 8.5.
// The page itself is tested by scripts/panel-queries-test.js.
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
define('GP_SELFTEST', 1);
define('GP_NO_EXEC', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-queries-' . getmypid();
foreach (array('', '/logs', '/an', '/an/analyzer', '/lists', '/data', '/staff') as $sub) { @mkdir($dir . $sub, 0700, true); }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { $b = basename($f); if ($b === '.' || $b === '..') { continue; } if (is_dir($f) && !is_link($f)) { cleanup($f); @rmdir($f); } else { @unlink($f); } } }
register_shutdown_function(function () use ($dir) { cleanup($dir); @rmdir($dir); });

$SECRET = 'qry-hmac-secret-Q7v2LmZp9RtX4wK8';
$AUTH = 'A00000000000000000000000000217885159';
$cfg = $dir . '/config.php';
file_put_contents($cfg, "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . ";\n"
	. "\$c['secret'] = " . var_export($SECRET, true) . ";\n\$c['redis'] = array('host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.05, 'prefix' => 'gvqry:');\n"
	. "\$c['log_dir'] = " . var_export($dir . '/logs', true) . ";\nreturn \$c;\n");
foreach (array('GV_CONFIG' => $cfg, 'GV_OVERLAY' => $dir . '/config.local.json', 'GV_PANEL_DATA' => $dir . '/data', 'GV_AUDIT' => $dir . '/data/audit.jsonl', 'GV_USERS' => $dir . '/data/users.json',
	'GV_ANALYZER_DIR' => $dir . '/an/analyzer', 'GV_JOBSTATUS_DIR' => $dir . '/an/analyzer', 'GV_LISTS_DIR' => $dir . '/lists', 'GV_RULES' => $dir . '/rules.json', 'GV_STAFF_KEY' => $dir . '/staff/staff.key.php',
	'GV_LOGINDEX_DB' => $dir . '/data/logindex.sqlite', 'GV_PHP' => PHP_BINARY) as $k => $v) { putenv($k . '=' . $v); }
putenv('GV_LOGINDEX_DRIVER');
$GLOBALS['gp_test_panel_cfg'] = array('username' => 'admin', 'password_hash' => password_hash('panel-pass', PASSWORD_DEFAULT), 'session_secret' => 'qry-session-secret-Zx9Cv8Bn7Mq6Lp');

foreach (array('config_io', 'auth', 'acl', 'demo', 'data', 'jobs', 'update', 'replay', 'filters', 'savedfilters', 'ui', 'reasons', 'overrides', 'labels', 'uarule', 'live', 'flags', 'logpage', 'logindex', 'logsearch', 'dash', 'health',
	'geo', 'rules', 'iplists', 'feeds', 'staff', 'export', 'shell', 'monitor', 'insights', 'ready', 'confirm', 'cases', 'autopilot', 'quickmenu', 'captypes', 'appcheck', 'allowance', 'queries') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$GP_LANG = require $ROOT . '/panel/lang.php';
function gp_t($key) { global $GP_LANG; return isset($GP_LANG[$key]) ? $GP_LANG[$key] : $key; }

$PASS = 0; $FAIL = 0;
function check($name, $ok, $extra = '') { global $PASS, $FAIL; if ($ok) { $PASS++; echo 'PASS  ', $name, "\n"; } else { $FAIL++; echo 'FAIL  ', $name, $extra !== '' ? ' (' . substr($extra, 0, 600) . ')' : '', "\n"; } }

// ---------------------------------------------------------------- the traffic: two days, with what may never come out
$now = microtime(true);
$IP = '203.0.113.77'; $DEV = 'a1b2c3d4e5f6a7b8c9d0e1f2';
$PHONES = array('09121234567', '9121234567', '989121234567', '+98 912 123 4567', '%2B989121234567', '0912-123-4567', '۰۹۱۲۱۲۳۴۵۶۷', '%DB%B0%DB%B9%DB%B1%DB%B2%DB%B1%DB%B2%DB%B3%DB%B4%DB%B5%DB%B6%DB%B7');
$PARAMS = array('token=tok-Leak1', 'user_token=tok-Leak2', 'api_key=tok-Leak3', 'Authority=tok-Leak4', 'x[token]=tok-Leak5', 'x%5Bkey%5D=tok-Leak6', 'next=%2Fa%3Ftoken%3Dtok-Leak7', 'a%20token=tok-Leak8', 'key=tok-Leak9');
$rows = array(); $n = 0;
$add = function ($ts, array $over = array()) use (&$rows, &$n, $IP, $DEV) {
	$n++;
	$rows[] = $over + array('v' => 5, 'rid' => sprintf('%012x', 0xb00000000 + $n), 'ts' => round($ts, 3), 'ip' => $IP, 'ua' => 'Mozilla/5.0 Chrome/130.0.0.1', 'uah' => 'x', 'm' => 'GET', 'p' => '/shop/p' . ($n % 40), 'q' => 'n=' . $n,
		'aj' => 0, 'nav' => 1, 'gate' => 0, 'tok' => 'v', 'dev' => $DEV, 'sf' => '', 'al' => 0, 'hc' => 9, 'sc' => $n % 100, 'esc' => $n % 100, 'rs' => $n % 3 ? array() : array('RULE:r1', 'DEV_DAY'), 'cd' => 0, 'cdh' => 0, 'cdd' => 0, 'ciu' => 0, 'ci' => 0,
		'rd' => 0, 'hp' => 0, 'bot' => '', 'ref' => '', 'botv' => '', 'rep' => 0, 'ml' => 0, 'clf' => 0, 'hold' => 0, 'ovr' => '', 'act' => $n % 5 ? 'allow' : '403', 'sh' => 0, 'ms' => 1.5, 'cc' => 'IR', 'asn' => 64500);
};
for ($i = 0; $i < 1500; $i++) { $add($now - 90000 + $i); }
for ($i = 0; $i < 1500; $i++) { $add($now - 3600 + $i); }
foreach ($PHONES as $k => $p) { $add($now - 600 + $k, array('q' => 'tel=' . $p, 'p' => '/phone')); $add($now - 590 + $k, array('q' => '', 'p' => '/call/' . $p)); }
foreach ($PARAMS as $k => $p) { $add($now - 500 + $k, array('q' => $p . '&ok=1', 'p' => '/param')); }
$add($now - 400, array('p' => '/pay/' . $AUTH, 'q' => ''));
$add($now - 390, array('ua' => 'Agent ' . $SECRET, 'p' => '/ua'));
usort($rows, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
$files = array();
foreach ($rows as $r) { $files[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
foreach ($files as $d => $l) { file_put_contents($dir . '/logs/guard-' . $d . '.jsonl', implode("\n", $l) . "\n"); }
gp_lx_run(array('budget' => 0));
check('the index is ready', gp_lx_state(true)['mode'] === 'index');
$sum = function () use ($dir) { return sha1_file($dir . '/data/logindex.sqlite') . '|' . json_encode(array_map('basename', (array)glob($dir . '/data/*'))); };

// ---------------------------------------------------------------- the text
$s = gp_q_split("intro text\n-- name: One\nSELECT 1;\n\n  --  Name:  Two \r\nSELECT 2 -- name: no\n-- name:\nSELECT 3");
check('split: three titles, the text before the first one is a query of its own (and is refused)', array_column($s, 'title') === array('Query 1', 'One', 'Two', 'Query 4') && gp_q_refuse($s[0]['sql']) !== '', json_encode($s));
check('split: a text without titles is one query, comments alone are none', count(gp_q_split('SELECT 1')) === 1 && gp_q_split("-- hello\n/* x */\n") === array() && gp_q_split(' ') === array());
foreach (array("SELECT 1", "SELECT 1;", "SELECT ';' ; -- done; really\n /* ; */ ", "WITH a AS (SELECT 1) SELECT * FROM a", "VALUES (1)", "/* x */ select ';;' , \"a;b\", [c;d], `e;f`", "SELECT 'it''s; fine'", "SELECT '-- no comment'") as $q) {
	check('one statement: ' . json_encode($q), gp_q_refuse($q) === '', gp_q_refuse($q));
}
foreach (array("SELECT 1; SELECT 2", "SELECT 1; DELETE FROM requests", "SELECT 1;/**/DROP TABLE ips", "SELECT 1 /* ' */; SELECT '2'", "SELECT 1 -- '\n; SELECT 2 -- '", "SELECT ''';'; SELECT 2", "SELECT 1;;;x") as $q) {
	check('two statements are refused: ' . json_encode($q), strpos(gp_q_refuse($q), 'One statement') === 0, gp_q_refuse($q));
}

// ---------------------------------------------------------------- what a query may do, with each driver that has an authorizer
$panel = array('demo' => '{"list":[{"a":1},{"a":2}]}');
$run = function ($sql, $check_text = true) use ($panel) {
	$denied = ''; $out = array();
	if ($check_text && ($e = gp_q_refuse($sql)) !== '') { return $e; }
	try {
		$db = gp_q_open(gp_lx_db_path(), $panel, $denied);
		$db->read_only_rows($sql, function ($r) use (&$out) { $out[] = $r; return count($out) < 5000; });
		$db->close();
	} catch (\Throwable $e) { return 'ERR ' . $denied . '|' . $e->getMessage(); }
	return $out;
};
$other = $dir . '/other.sqlite';
$forbidden = array("INSERT INTO meta VALUES ('a','b')", "UPDATE meta SET v = 'x'", 'DELETE FROM requests', "REPLACE INTO meta VALUES ('a','b')", 'WITH x AS (SELECT 1) DELETE FROM requests', "WITH x AS (SELECT 1) INSERT INTO meta SELECT 'a','b'",
	'DROP TABLE ips', 'DROP VIEW log', 'DROP TABLE panel', 'CREATE TABLE t (a)', 'CREATE TEMP TABLE t (a)', 'CREATE TABLE t AS SELECT * FROM log', 'CREATE VIEW v AS SELECT 1', 'CREATE INDEX ix ON ips(ip)', 'CREATE TRIGGER t AFTER INSERT ON ips BEGIN SELECT 1; END',
	'CREATE VIRTUAL TABLE t USING fts5(a)', 'ALTER TABLE ips RENAME TO x', 'ALTER TABLE ips ADD COLUMN x', "ATTACH '" . $other . "' AS o", "ATTACH DATABASE ':memory:' AS o", 'DETACH main', 'PRAGMA query_only=0', 'PRAGMA query_only', 'PRAGMA journal_mode=DELETE', 'PRAGMA table_info(ips)',
	'PRAGMA writable_schema=1', 'BEGIN', 'BEGIN IMMEDIATE', 'COMMIT', 'ROLLBACK', 'SAVEPOINT s', 'RELEASE s', 'VACUUM', "VACUUM INTO '" . $other . "'", 'ANALYZE', 'REINDEX', 'EXPLAIN SELECT 1', 'EXPLAIN QUERY PLAN SELECT 1', 'EXPLAIN DELETE FROM ips');
$forbidden_select = array("SELECT load_extension('/tmp/x.so')", "SELECT writefile('" . $other . "', 'x')", "SELECT readfile('/etc/passwd')", "SELECT hex('a')", "SELECT unhex('61')", "SELECT char(97)", "SELECT unicode('a')", 'SELECT randomblob(10)', 'SELECT zeroblob(1000000000)',
	"SELECT sqlite_compileoption_get(1)", "SELECT * FROM pragma_table_info('ips')", "SELECT count(*) FROM pragma_database_list", 'SELECT * FROM pragma_query_only', 'SELECT * FROM dbstat', 'SELECT count(*) FROM dbstat', "SELECT * FROM fts3tokenize", 'SELECT * FROM sqlite_stat1', "SELECT edit('a')");
$drivers = array_filter(array('sqlite3', 'pdo'), function ($k) { putenv('GV_LOGINDEX_DRIVER=' . $k); $r = gp_q_driver(); putenv('GV_LOGINDEX_DRIVER'); return $r === $k; });
echo '      drivers with an authorizer here: ', implode(', ', $drivers), "\n";
check('there is a driver with an authorizer; PDO has one from PHP 8.5', $drivers && (PHP_VERSION_ID < 80500 || !class_exists('Pdo\\Sqlite', false) || in_array('pdo', $drivers, true)));
foreach ($drivers as $drv) {
	putenv('GV_LOGINDEX_DRIVER=' . $drv);
	$before = $sum();
	$bad = array(); $bad2 = array();
	foreach ($forbidden as $q) {
		if (!is_string($run($q))) { $bad[] = $q; }
		if (!is_string($run($q, false)) && !preg_match('/^(REINDEX$|EXPLAIN (SELECT|QUERY))/', $q)) { $bad2[] = $q; }      // harmless, and SQLite asks nobody: stopped by the first word
	}
	check("$drv: " . count($forbidden) . ' statements that are no SELECT are refused', !$bad, implode(' / ', $bad));
	check("$drv: the authorizer alone refuses them too", !$bad2, implode(' / ', $bad2));
	$bad = array();
	foreach ($forbidden_select as $q) { if (!is_string($run($q))) { $bad[] = $q; } }
	check("$drv: " . count($forbidden_select) . ' SELECTs of forbidden functions and tables are refused', !$bad, implode(' / ', $bad));
	clearstatcache();
	check("$drv: the index is the same byte for byte, and no file was made", $sum() === $before && !is_file($other) && $run('SELECT count(*) FROM log') === array(array(count($rows))), $before . ' ' . $sum());
	check("$drv: the refusal names what was refused", strpos((string)$run("SELECT load_extension('x')"), 'load_extension') !== false && strpos((string)$run('SELECT * FROM dbstat'), 'dbstat') !== false);
	// What has to work.
	$r = $run("SELECT ip, dev, ua, m, p, q, act, rs, net(asn) FROM log WHERE id >= since(0.5) AND rs <> '' ORDER BY id LIMIT 1");
	check("$drv: the view log joins addresses, User-Agents and paths", is_array($r) && $r[0][0] === $IP && $r[0][1] === $DEV && strpos($r[0][2], 'Chrome') !== false && strpos($r[0][4], '/shop/') === 0 && $r[0][7] === 'RULE:r1 DEV_DAY', json_encode($r));
	$want = count(array_filter($rows, function ($x) use ($now) { return $x['ts'] >= $now - 86400; }));
	check("$drv: since(1) is the last 24 hours", $run('SELECT count(*) FROM requests WHERE id >= since(1)') === array(array($want)), json_encode($run('SELECT count(*) FROM requests WHERE id >= since(1)')) . ' ' . $want);
	$r = $run('SELECT at(id), at(ts), at(ts / 1000), day(ts), ts FROM log ORDER BY id LIMIT 1');
	check("$drv: at() and day() take an id, milliseconds and seconds", $r[0][0] === date('Y-m-d H:i:s', intdiv($r[0][4], 1000)) && $r[0][0] === $r[0][1] && $r[0][1] === $r[0][2] && $r[0][3] === substr($r[0][0], 0, 10), json_encode($r));
	$r = $run("SELECT page_kind('/index.php', 'route=product/product&product_id=5'), page_key('/index.php', 'route=product/product&product_id=5') = page_key('/index.php', 'product_id=5&route=product/product'), page_kind('/x.css', '')");
	check("$drv: page_kind() and page_key() are the guard's own", is_array($r) && $r[0][0] === 'product' && $r[0][1] === 1 && $r[0][2] === null, json_encode($r));
	check("$drv: JSON functions, windows, CTEs and recursion work", $run("SELECT a.value ->> '$.a' FROM panel, json_each(panel.json, '$.list') a") === array(array(1), array(2))
		&& $run('WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c WHERE x < 3) SELECT sum(x), (SELECT count(*) FROM c) FROM c') === array(array(6, 3))
		&& is_array($run('SELECT p, row_number() OVER (ORDER BY count(*) DESC) FROM log GROUP BY p LIMIT 3')));
	putenv('GV_LOGINDEX_DRIVER');
}

// ---------------------------------------------------------------- real runs by the background job
$go = function ($text, array $o = array(), $env = '') use ($ROOT) {
	list($ok, $msg) = gp_q_post(array('q_do' => $o['do'] ?? 'run', 'q_text' => $text, 'q_mask' => $o['mask'] ?? ''), 'admin', '192.0.2.1');
	if (!$ok) { return $msg; }
	exec($env . ' bash ' . escapeshellarg($ROOT . '/scripts/queries-cron.sh') . ' 2>&1', $o2, $rc);
	if ($o2) { echo '      job: ', implode("\n      job: ", $o2), "\n"; }
	return gp_q_result();
};
$audits = function () { return count(array_filter(gp_audit_read(500), function ($e) { return $e['event'] === 'queries_run'; })); };
gp_audit_append(array('event' => 'rule_changed', 'actor' => 'admin', 'ip' => '192.0.2.1', 'key' => 'x', 'old' => 'call 09121234567', 'new' => 'token=tok-Leak-audit and ' . $SECRET));
$endless = 'WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c) SELECT count(*) FROM c';
foreach ($drivers as $drv) {
	$env = 'GV_LOGINDEX_DRIVER=' . $drv;
	$a0 = $audits(); $t0 = microtime(true);
	$r = $go("-- name: good\nSELECT count(*) AS n FROM log;\n-- name: wrong column\nSELECT nope FROM log;\n-- name: endless\n$endless;\n-- name: write\nDELETE FROM requests;\n-- name: two\nSELECT 1; SELECT 2;\n"
		. "-- name: memory\nWITH RECURSIVE c(x) AS (SELECT 'aaaaaaaaaaaaaaaa' UNION ALL SELECT x || x FROM c) SELECT length(x) FROM c;\n-- name: last\nSELECT 'end' AS e;", array(), $env . ' GV_QUERY_S=2');
	$x = is_array($r) ? $r['results'] : array();
	check("$drv: a run with errors ends, and every other query has its result", ($r['state'] ?? '') === 'done' && $r['error'] === '' && count($x) === 7 && $x[1]['rows'] === array(array((string)count($rows))) && $x[7]['rows'] === array(array('end')), json_encode($r));
	check("$drv: each error is written at its query", strpos($x[2]['error'], 'nope') !== false && strpos($x[4]['error'], 'Only SELECT') === 0 && strpos($x[5]['error'], 'One statement') === 0 && $x[6]['error'] !== '' || $x[6]['cut'], json_encode(array_column($x, 'error')));
	check("$drv: the query that never ends was stopped after its time", $x[3]['error'] === sprintf(gp_t('q_stopped'), '2') && microtime(true) - $t0 < 25, $x[3]['error'] . ' ' . (microtime(true) - $t0));
	exec('ps axo args', $ps);
	check("$drv: nothing of the run is left: no process, no temporary file", !preg_grep('~scripts/queries\.php query~', $ps) && !is_file(gp_q_path('panel')) && !is_file(gp_q_path('request')));
	check("$drv: one audit entry per run", $audits() === $a0 + 1);
	check("$drv: the result is readable by its owner only", (fileperms(gp_q_path('result')) & 0777) === 0600);
	$r = $go("-- name: a\n$endless;\n-- name: b\nSELECT 1;\n-- name: c\nSELECT 2;", array(), $env . ' GV_QUERY_S=2 GV_QUERY_RUN_S=2');
	check("$drv: a run over its time says which queries did not run", $r['state'] === 'done' && $r['results'][2]['error'] === gp_t('q_late') && $r['results'][3]['error'] === gp_t('q_late'), json_encode($r['results']));

	// a huge result
	$big = "WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c WHERE x < 5000000) SELECT x, printf('%.4000c', 'y') AS y FROM c";
	$r = $go("-- name: rows\nSELECT id FROM requests;\n-- name: wide\n$big;\n-- name: wide 2\n$big;\n-- name: wide 3\n$big;\n-- name: cell\nSELECT printf('%.50000c', 'z') AS z;\n-- name: small\nSELECT 7 AS seven;", array(), $env);
	$x = $r['results']; $txt = gp_q_file($r);
	check("$drv: 300 rows per query, and the cut is said", count($x[1]['rows']) === 300 && $x[1]['cut'] === array(sprintf(gp_t('q_cut_rows'), '300')), json_encode($x[1]['cut']));
	check("$drv: the file ends at 900 KB, every cut query says it, and a later query still has room", strlen($txt) <= 900 * 1024 && strlen($txt) > 600 * 1024 && count($x[3]['rows']) < 300 && strpos($x[3]['cut'][0], 'Cut after') === 0 && $x[6]['rows'] === array(array('7')),
		strlen($txt) . ' ' . json_encode(array_map(function ($q) { return array(count($q['rows']), $q['cut'], $q['error']); }, $x)));
	check("$drv: a long cell is cut and it is said", mb_strlen($x[5]['rows'][0][0]) < GP_Q_CELL + 20 && count($x[5]['cut']) === 1, json_encode($x[5]['cut']));
	check("$drv: the head of the file names the queries that were cut", (bool)preg_match('/^Cut: queries 1, 2, 3, 4, 5\. Without a result: none\.$/m', $txt), substr($txt, 0, 700));

	// what may never come out
	$leak = array("SELECT p, q, ua FROM log WHERE p LIKE '/phone%' OR p LIKE '/call%' OR p LIKE '/param%' OR p LIKE '/pay%' OR p LIKE '/ua%' ORDER BY id", "SELECT upper(q), lower(p), p || '?' || q, q || ' ' || ua FROM log WHERE p IN ('/phone', '/param', '/ua')",
		"SELECT json_object('q', q, 'p', p), quote(q), json_group_array(p) FROM log WHERE id >= since(0.02) GROUP BY rid HAVING p NOT LIKE '/shop%'", 'SELECT group_concat(q), group_concat(p) FROM log WHERE id >= since(0.02) AND p NOT LIKE \'/shop%\'', 'SELECT p FROM paths', 'SELECT ua AS "token=tok-LeakCol" FROM ua',
		'SELECT name, json FROM panel', "SELECT substr(json, instr(json, 'call '), 9), substr(json, instr(json, 'tok-') , 5) FROM panel WHERE name = 'audit'");
	$text = ''; foreach ($leak as $k => $q) { $text .= '-- name: 0912 123 4567 leak ' . $k . "\n" . $q . ";\n"; }
	$r = $go($text, array(), $env);
	$x = $r['results']; $txt = gp_q_file($r);
	$found = array();
	foreach (array_merge($PHONES, array('912 123', '9121234', 'tok-Leak', 'TOK-LEAK', 'tok-leak', $SECRET, strtoupper($SECRET), substr($SECRET, 4, 14), $AUTH, 'qry-session-secret')) as $needle) { if (stripos($txt, $needle) !== false) { $found[] = $needle; } }
	check("$drv: no phone number, key parameter or secret in the file, from the log, the panel's files, a title or a column name", !$found && substr_count($txt, '[phone]') > 30 && substr_count($txt, '[redacted]') > 30 && !array_filter(array_column($x, 'error')),
		implode(' / ', $found) . ' ' . substr_count($txt, '[phone]') . ' ' . substr_count($txt, '[redacted]') . ' ' . json_encode(array_column($x, 'error')));
	check("$drv: the addresses and device ids are shown when the option is off", strpos(gp_q_file($go('SELECT DISTINCT ip, dev FROM log', array(), $env)), $IP . "\t" . $DEV) !== false);
	$r = $go("SELECT ip, dev, ip || ' ' || dev AS x, ua, json_object('ip', ip) FROM log LIMIT 5;\n-- name: hex\nSELECT ipx FROM ips;\n-- name: panel\nSELECT json FROM panel;", array('mask' => '1'), $env);
	$txt = gp_q_file($r);
	check("$drv: masked: no address and no device id, in any column, and the User-Agent is whole", strpos($txt, $IP) === false && strpos($txt, $DEV) === false && strpos($txt, 'cb00714d') === false && strpos($txt, '203.0.113.x') !== false && strpos($txt, 'Chrome/130.0.0.1') !== false, substr($txt, 0, 900));

	// the daily report
	gp_derived_write('autopilot', array('mode' => 'on', 'at' => time(), 'day' => array('d' => date('Ymd'), 'n' => 3, 'left' => 0),
		'active' => array('k1' => array('d' => 'group', 'kind' => 'heavy', 'act' => 'device', 'who' => $DEV, 'g' => array('ua' => 'BotUA', 'asn' => 64500, 'cc' => 'IR'), 'why' => 'read much', 'made' => time() - 60, 'until' => time() + 600, 'hits' => 12)),
		'ended' => array(array('end' => 'undo', 'reason' => 'by hand', 'kind' => 'heavy', 'who' => $DEV, 'made' => time() - 900, 'ended' => time() - 300), array('end' => 'time', 'kind' => 'old', 'made' => 1, 'ended' => time() - 9 * 86400))));
	gp_derived_write('allowance', array('days' => array(date('Ymd') => array('clients' => 9, 'asked' => 4, 'stopped' => 2, 'basket' => 1, 'paid' => 0, 'items' => array())), 'active' => array(array('id' => 'c1', 'dev' => $DEV, 'ip' => $IP, 'asked' => 5, 'stop' => true, 'last' => time())),
		'watch' => array('w1' => array('same' => 23, 'days' => array(date('Ymd') => array(23, 30)), 'ip' => $IP, 'last' => time()))) + gp_al_blank());
	$r = $go('', array('do' => 'daily'), $env);
	$bad = array_filter(array_column($r['results'], 'error'));
	check("$drv: the daily report: " . $r['n'] . ' queries, no error', $r['state'] === 'done' && $r['n'] >= 12 && count($r['results']) === $r['n'] && !$bad, json_encode($bad));
	$by = array(); foreach (gp_q_split($r['text']) as $k => $q) { $by[$q['title']] = $r['results'][$k + 1]['rows']; }
	$f = $by['Autopilot: in force'][0] ?? array(); $e = $by['Autopilot: ended in the last 7 days']; $w = $by['Price watchers'][0] ?? array(); $al = array();
	foreach ($by as $t => $q) { if (strpos($t, 'Reading allowance') === 0) { $al[] = $q[0] ?? array(); } }
	check("$drv: the daily report shows Autopilot's actions, the allowance and the price watchers", $f && $f[0] === 'heavy' && $f[4] === 'BotUA' && in_array('12', $f, true) && count($e) === 1 && $e[0][0] === 'undo' && $e[0][8] === date('Y-m-d H:i:s', strtotime($e[0][8]))
		&& $w[0] === 'w1' && $w[1] === '23' && $al[0][0] === $DEV && $al[0][6] === '5' && $al[0][8] === '1' && array_slice($al[1], 1, 6) === array(date('Ymd'), '9', '4', '2', '1', '0'), json_encode(array($f, $e, $w, $al)));
	check("$drv: the daily report counts the busiest device and address", $by['Busiest devices, 24 hours'][0][0] === $DEV && $by['Busiest addresses, 24 hours'][0][0] === $IP && count($by['Requests of the last 7 days by day']) >= 2, json_encode($by));
}

check('the daily report needs no newer SQLite than 3.25 (no ->>, no unixepoch)', !preg_match('/->|unixepoch\\(|\bIIF\\(/i', (string)preg_replace('/^--.*$/m', '', gp_q_daily())));

// ---------------------------------------------------------------- refused as a whole
$r = $go('SELECT 1', array(), 'GV_LOGINDEX_DRIVER=none');
check('no driver with an authorizer: nothing runs, and it says why', $r['error'] === 'q_no_auth' && !$r['results'], json_encode($r));
if (PHP_VERSION_ID < 80500) { $r = $go('SELECT 1', array(), 'GV_LOGINDEX_DRIVER=pdo'); check('PDO before PHP 8.5 has no authorizer and is refused', $r['error'] === 'q_no_auth' && !$r['results'], json_encode($r)); }
$a0 = $audits();
check('an empty text is refused', $go(" \n-- nothing\n") === gp_t('q_empty'));
check('a text that is too long is refused', strpos((string)$go(str_repeat("-- name: x\nSELECT 1;\n", 51)), 'Too long') === 0);
check('a refused text writes no audit entry', $audits() === $a0);
gp_derived_write('queries-result', array('state' => 'running', 'started' => time(), 'beat' => time(), 'at_query' => 1, 'n' => 1, 'text' => 'SELECT 1', 'error' => '', 'results' => array()));
check('a second run is refused while one runs', $go('SELECT 1') === gp_t('q_busy') && gp_q_state()[0] === 'running');
gp_derived_write('queries-result', array('state' => 'running', 'started' => time() - 999, 'beat' => time() - 999, 'at_query' => 1, 'n' => 1, 'text' => 'SELECT 1', 'error' => '', 'results' => array()));
check('a run that died is shown as broken off, and the next one can start', gp_q_state()[0] === 'done' && gp_q_state()[1]['error'] === 'q_died' && $go('SELECT 1')['results'][1]['rows'] === array(array('1')));
$r = gp_q_result(); $r['beat'] = time() - 90000; gp_derived_write('queries-result', $r); touch(gp_q_path('result'), time() - 90000);
exec('bash ' . escapeshellarg($ROOT . '/scripts/queries-cron.sh'));
clearstatcache();
check('a result is deleted after a day', !is_file(gp_q_path('result')));
@mkdir($dir . '/bin');                                              // a server without the command `timeout`
foreach (array('bash', 'dirname', 'date', 'renice', 'ionice', 'sed', 'cat', 'tr', 'head') as $c) { $p = trim((string)shell_exec('command -v ' . $c)); if ($p !== '') { symlink($p, $dir . '/bin/' . $c); } }
$r = $go('SELECT 1', array(), 'PATH=' . escapeshellarg($dir . '/bin'));
check('no command `timeout`: nothing runs, and it says why', $r['error'] === 'q_no_timeout' && !$r['results'], json_encode($r));
file_put_contents($dir . '/config.local.json', json_encode(array('panel.query_rows' => 25)));
$r = $go('SELECT id FROM requests');
check('the setting panel.query_rows', count($r['results'][1]['rows']) === 25, json_encode($r['results'][1]['cut']));

// ---------------------------------------------------------------- hiding alone: what must stay
foreach (array('2026-12-29 14:05:00', '1798553100123', '1841718374525952', $DEV, '203.0.113.77', 'product_id=9121234', '/shop/p912', 'monkey', 'keyboard=1 ', 'Chrome/130.0.0.1') as $v) { check('kept: ' . $v, gp_q_hide($v) === $v, gp_q_hide($v)); }
check("the route is the administrator's, for GET and POST", !gp_acl_allows('operator', 'export', 'GET') && !gp_acl_allows('operator', 'export', 'POST') && !gp_acl_allows('demo', 'export', 'POST') && gp_acl_allows('admin', 'export', 'POST'));
$sc = gp_q_schema();
check('the schema: version, days, rows of the tables, every name of "panel"', strpos($sc, trim(file_get_contents($ROOT . '/VERSION'))) !== false && strpos($sc, 'log (' . number_format(count($rows)) . ' rows)') !== false && strpos($sc, 'Days: ' . date('Ymd', (int)($now - 90000))) !== false
	&& !array_filter(array_keys(gp_q_panel_defs()), function ($k) use ($sc) { return strpos($sc, '  ' . $k . ': ') === false; }), $sc);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
