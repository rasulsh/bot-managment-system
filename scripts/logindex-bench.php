<?php
// Benchmark of the Request log index (panel/logindex.php, panel/logsearch.php). Not part of scripts/test-all.sh: it takes minutes of CPU
// and gigabytes of disk. Run it by hand; the numbers go into the pull request and docs/09-ADMIN-PANEL.md.
//
//   php scripts/logindex-bench.php [--rows=7200000] [--days=30] [--runs=40] [--ingest=480000] [--cold] [--dir=DIR] [--keep]
//
// 1. Ingest (--ingest rows, 0 = skip): JSONL days written like the guard writes them (one compressed day, today plain, outcome lines),
//    indexed by the real job (gp_lx_run with the backfill). Reports rows per second and the file size per 1 million rows.
// 2. Search (--rows rows over --days days, default 240,000 a day for 30 days, the production size): a synthetic index written straight into
//    the schema of panel/logindex.php (ids, dictionaries and the secondary indexes exactly as the job makes them; the rows are inserted in
//    time order with every index present, so the pages fill as they do in production), then --runs searches of each kind through the same
//    code the JSON endpoint runs (gp_lxs_page + gp_lxs_answer + json_encode): the first page of 100 rows with the total, and the next page.
//    Reports p50 / p95 / max in milliseconds. Targets drawn half by traffic (busy addresses, devices, user agents) and half uniformly
//    (the long tail: rare ones), so both a bot with 100,000 rows and an address seen twice are in the sample.
//    Every search opens a new read-only connection, as each panel request does (no SQLite page cache carried from one search to the next).
// 3. --cold: the same searches again with a cold cache: before each one the index file's pages are dropped from the operating system's
//    page cache (posix_fadvise DONTNEED, through python3), so every page the search reads comes from the disk. Without --cold the cache is
//    warm after the build (this machine has the RAM for it).
// The size of each table and index is listed when SQLite has the dbstat table.
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$o = getopt('', array('rows:', 'days:', 'runs:', 'ingest:', 'dir:', 'keep', 'cold'));
$N = isset($o['rows']) ? max(1000, (int)$o['rows']) : 7200000;
$D = isset($o['days']) ? max(1, min(30, (int)$o['days'])) : 30;
$RUNS = isset($o['runs']) ? max(5, (int)$o['runs']) : 40;
$ING = isset($o['ingest']) ? max(0, (int)$o['ingest']) : 480000;
$keep = isset($o['keep']);
$COLD = isset($o['cold']);
$dir = isset($o['dir']) ? rtrim((string)$o['dir'], '/') : sys_get_temp_dir() . '/gp-lxbench-' . getmypid();
@mkdir($dir, 0700, true);
foreach (array('logs', 'data', 'ing-logs', 'ing-data') as $s) { @mkdir($dir . '/' . $s, 0700); }
putenv('GV_CONFIG=' . $dir . '/cfg.php');
putenv('GV_OVERLAY=' . $dir . '/ov.json');
putenv('GV_LOGINDEX_DRIVER');
foreach (array('config_io', 'auth', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
function gp_t($k) { return $k; }
function say($s) { echo $s, "\n"; @ob_flush(); flush(); }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
if (!$keep) { register_shutdown_function(function () use ($dir) { cleanup($dir); @rmdir($dir); }); }
if (GpLxDb::available() === '') { fwrite(STDERR, "this PHP has neither pdo_sqlite nor sqlite3\n"); exit(1); }
// Point the configuration (log_dir, panel_data_dir) and the index at one pair of directories. gp_cfg() reloads when the file changes.
function use_dirs($logs, $data) {
	global $ROOT, $dir;
	file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true)
		. "; \$c['log_dir'] = " . var_export($logs, true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($data, true) . "; return \$c;\n");
	putenv('GV_PANEL_DATA=' . $data); putenv('GV_LOGINDEX_DB=' . $data . '/logindex.sqlite');
	gp_lx_state(true);
}
function mb($b) { return number_format($b / 1048576, 1) . ' MB'; }
// Bytes per table and index (dbstat), or '' when this SQLite has no dbstat.
function sizes($path, $rows) {
	try {
		$db = GpLxDb::open($path, true);
		$out = array();
		foreach ($db->all('SELECT name, sum(pgsize) AS b FROM dbstat GROUP BY name ORDER BY b DESC') as $r) {
			if ($r['b'] / max(1, $rows) >= 1) { $out[] = $r['name'] . ' ' . (int)round($r['b'] / max(1, $rows)) . ' B/row'; }
		}
		$free = (int)$db->val('PRAGMA freelist_count') * (int)$db->val('PRAGMA page_size');
		if ($free / max(1, $rows) >= 1) { $out[] = 'free pages ' . (int)round($free / max(1, $rows)) . ' B/row'; }
		$db->close();
		return implode(', ', $out);
	} catch (\Throwable $e) { return ''; }
}

$cpu = preg_match('/model name\s*:\s*(.+)/', (string)@file_get_contents('/proc/cpuinfo'), $cm) ? trim($cm[1]) : php_uname('m');
say('Request log index benchmark: driver ' . GpLxDb::available() . ', SQLite ' . GpLxDb::lib_version() . ', PHP ' . PHP_VERSION . ', ' . $cpu);

// ------------------------------------------------------------------ the synthetic traffic
mt_srand(20261217);
// Pools: addresses, user agents, paths, device ids, networks. zipf($n, $k): an index in [0, n), the small ones far more often (k = skew).
function zipf($n, $k) { return min($n - 1, (int)floor($n * pow(mt_rand() / mt_getrandmax(), $k))); }
function pool_ip($i) {
	if ($i % 5 === 4) { return sprintf('2001:db8:%x:%x::%x', ($i >> 16) & 0xffff, ($i >> 4) & 0xfff, $i & 0xff); }
	$a = array(5, 31, 46, 78, 85, 91, 151, 176, 185, 188, 192, 194, 203, 212);
	return $a[$i % count($a)] . '.' . (($i >> 3) & 255) . '.' . (($i >> 11) & 255) . '.' . (($i * 7) & 255);
}
function pool_ua($i) {
	$v = 100 + $i % 32; $b = 4000 + ($i * 13) % 2000; $c = ($i * 7) % 200;
	switch ($i % 12) {
		case 0: case 1: case 2: return "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/$v.0.$b.$c Safari/537.36";
		case 3: return 'Mozilla/5.0 (iPhone; CPU iPhone OS ' . (15 + $i % 4) . '_' . ($i % 7) . " like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.$c Mobile/15E148 Safari/604.1";
		case 4: case 5: return 'Mozilla/5.0 (Linux; Android ' . (10 + $i % 5) . '; SM-' . chr(65 + $i % 26) . ($i % 999) . ") AppleWebKit/537.36 (KHTML, like Gecko) Chrome/$v.0.$b.$c Mobile Safari/537.36";
		case 6: return 'Mozilla/5.0 (X11; Linux x86_64; rv:' . (100 + $i % 30) . '.0) Gecko/20100101 Firefox/' . (100 + $i % 30) . ".$c";
		case 7: return "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/$v.0.0.0 Safari/537.36 Edg/$v.0.$b.$c";
		case 8: return 'Mozilla/5.0 (compatible; ' . array('Googlebot/2.1', 'bingbot/2.0', 'AhrefsBot/7.0', 'SemrushBot/7~bl', 'YandexBot/3.0', 'MJ12bot/v1.4.8')[$i % 6] . "; +http://example.com/bot-$c)";
		case 9: return array('python-requests/2.', 'curl/8.', 'Go-http-client/1.', 'okhttp/4.', 'Wget/1.')[$i % 5] . ($i % 40) . '.' . $c;
		case 10: return "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.$c Safari/605.1.15";
		default: return "Mozilla/5.0 (Windows NT 6.1; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/$v.0.$b.$c Safari/537.36 OPR/" . (90 + $i % 20) . '.0';
	}
}
function pool_path($i) {
	switch ($i % 8) {
		case 0: return '/product/item-' . $i;
		case 1: return '/index.php';
		case 2: return '/image/cache/catalog/p' . $i . '-500x500.webp';
		case 3: return '/category/c' . ($i % 3000) . '/page-' . ($i % 40);
		case 4: return '/';
		case 5: return '/blog/post-' . $i;
		case 6: return array('/cart', '/checkout', '/account/login', '/wp-login.php', '/xmlrpc.php', '/.env', '/search')[$i % 7];
		default: return '/catalog/view/theme/t' . ($i % 50) . '/file' . $i . '.css';
	}
}
// The number of distinct values grows with the rows: one address per 18 rows (400,000 in 30 days of 240,000), one device per 25, one path per
// 60 (at most 120,000), one User-Agent per 240 (at most 30,000; fewer are distinct). Each phase sizes them from its own row count.
function set_pools($n) {
	global $NIP, $NUA, $NP, $NDEV;
	$NIP = max(100, intdiv($n, 18)); $NUA = max(50, min(30000, intdiv($n, 240))); $NP = max(50, min(120000, intdiv($n, 60))); $NDEV = max(100, intdiv($n, 25));
}
$ACTS = array_merge(array_fill(0, 86, 'allow'), array_fill(0, 6, 'challenge'), array_fill(0, 3, '403'), array_fill(0, 2, '429'), array_fill(0, 2, 'allow_bot'), array('exempt'));
$RS = array_merge(array_fill(0, 40, array()), array(array('RULE:r1'), array('CAPT_SCORE'), array('RATE_IP'), array('IPL_BLOCK:bad'), array('SH_IPL_BLOCK:bad', 'SH_RULE:r2'), array('BOT_FAKE'), array('ASN_DC'), array('STAFF')));
$CC = array('IR', 'IR', 'IR', 'IR', 'US', 'DE', 'NL', 'FR', 'GB', 'TR', 'AE', 'CN', 'RU', 'SG', '');
$ASN = array(12880, 16322, 44244, 197207, 58224, 31549, 13335, 16509, 14061, 24940, 15169, 8075, 0);
$ST = array(200, 200, 200, 200, 200, 200, 200, 304, 301, 302, 404, 403, 429, 500);
function dev_of($i) { return substr(hash('sha256', 'dev' . $i), 0, 16); }
// One decision row as the guard logs it (the keys the index reads, and the rest of a real line so the JSONL has its real size).
// $GLOBALS['IPI'] = the pool index of its address (the ip_id of the synthetic index).
function bench_row($ts, $seq) {
	global $NIP, $NUA, $NP, $NDEV, $ACTS, $RS, $CC, $ASN;
	$ipi = $GLOBALS['IPI'] = zipf($NIP, 3);
	$hasdev = mt_rand(0, 9) < 7;
	$r = array('v' => 5, 'rid' => sprintf('%012x', $seq), 'ts' => round($ts, 3), 'ip' => pool_ip($ipi), 'ua' => pool_ua(zipf($NUA, 4)), 'uah' => 'x',
		'm' => mt_rand(0, 19) === 0 ? 'POST' : 'GET', 'p' => pool_path(zipf($NP, 2)), 'q' => mt_rand(0, 9) < 3 ? 'route=product/product&product_id=' . mt_rand(1, 50000) : '',
		'aj' => 0, 'nav' => 1, 'gate' => 0, 'tok' => mt_rand(0, 9) < 7 ? 'v' : 'm', 'dev' => $hasdev ? dev_of(zipf($NDEV, 2)) : '', 'sf' => '', 'al' => 0, 'hc' => 9,
		'sc' => mt_rand(0, 100), 'esc' => mt_rand(0, 100), 'rs' => $RS[mt_rand(0, count($RS) - 1)], 'cd' => 0, 'cdh' => 0, 'cdd' => 0, 'ciu' => 0, 'ci' => 0, 'rd' => 0,
		'hp' => 0, 'bot' => '', 'ref' => '', 'botv' => '', 'rep' => 0, 'ml' => 0, 'clf' => 0, 'hold' => 0, 'ovr' => '', 'act' => $ACTS[mt_rand(0, 99)], 'sh' => 0,
		'ms' => round(mt_rand(5, 400) / 100, 2), 'cc' => $CC[$ipi % count($CC)], 'asn' => $ASN[$ipi % count($ASN)]);
	return $r;
}

// ------------------------------------------------------------------ 1. the real ingest
if ($ING > 0) {
	use_dirs($dir . '/ing-logs', $dir . '/ing-data');
	set_pools($ING);
	$per = intdiv($ING, 2);
	$bytes_jsonl = 0;
	$seq = 0;
	foreach (array(1, 0) as $back) {
		$day = date('Ymd', time() - $back * 86400);
		$t0 = mktime(0, 0, 0, (int)substr($day, 4, 2), (int)substr($day, 6, 2), (int)substr($day, 0, 4));
		$span = $back ? 86399.0 : max(60.0, (float)(time() - $t0 - 5));
		$out = '';
		$later = array();
		for ($i = 0; $i < $per; $i++) {
			$r = bench_row($t0 + $span * $i / $per, ++$seq);
			$out .= json_encode($r, JSON_UNESCAPED_SLASHES) . "\n";
			if (mt_rand(0, 9) < 9) { $later[] = array($i + mt_rand(0, 3), '{"o":1,"rid":"' . $r['rid'] . '","st":' . $GLOBALS['ST'][mt_rand(0, 13)] . ',"by":"php","dur":12.5,"ts":' . ($r['ts'] + 0.01) . '}'); }
			foreach ($later as $k => $l) { if ($l[0] <= $i) { $out .= $l[1] . "\n"; unset($later[$k]); } }
		}
		foreach ($later as $l) { $out .= $l[1] . "\n"; }
		$bytes_jsonl += strlen($out);
		$f = $dir . '/ing-logs/guard-' . $day . '.jsonl';
		if ($back) { file_put_contents($f . '.gz', gzencode($out, 6)); touch($f . '.gz', $t0 + 86400 + 60); }
		else { file_put_contents($f, $out); }
		unset($out);
	}
	$t = microtime(true);
	$st = gp_lx_run(array('backfill' => true, 'budget' => 0, 'log_dir' => $dir . '/ing-logs'));
	$dt = microtime(true) - $t;
	$db_path = gp_lx_db_path();
	$w = GpLxDb::open($db_path, false);
	$w->sql('PRAGMA wal_checkpoint(TRUNCATE)');
	$rows = (int)$w->val('SELECT count(*) FROM requests');
	$w->close();
	clearstatcache();
	$sz = filesize($db_path);
	say(sprintf('ingest: %s decision rows (2 days, one gzip, %s of JSONL with the outcome lines) in %.1f s = %s rows/s; file %s = %s per 1M rows (%d bytes a row); status %s',
		number_format($rows), mb($bytes_jsonl), $dt, number_format($rows / max(0.001, $dt)), mb($sz), mb($sz / max(1, $rows) * 1e6), (int)round($sz / max(1, $rows)), $st['mode']));
	if (($z = sizes($db_path, $rows)) !== '') { say('  by table and index: ' . $z); }
	cleanup($dir . '/ing-logs'); cleanup($dir . '/ing-data');
}

// ------------------------------------------------------------------ 2. the synthetic index
use_dirs($dir . '/logs', $dir . '/data');
set_pools($N);
$path = gp_lx_db_path();
$db = gp_lx_open_writer($path);
$db->sql('PRAGMA cache_size=-1048576');
$db->sql('PRAGMA synchronous=OFF');
$tb = microtime(true);
$db->sql('BEGIN');
for ($i = 0; $i < $NIP; $i++) { $ip = pool_ip($i); $db->run('INSERT INTO ips (ip_id, ip, ipx) VALUES (?, ?, ?)', array($i + 1, $ip, gp_lx_ipx($ip))); }
for ($i = 0; $i < $NUA; $i++) { $db->run('INSERT OR IGNORE INTO ua (ua) VALUES (?)', array(pool_ua($i))); }
for ($i = 0; $i < $NP; $i++) { $db->run('INSERT OR IGNORE INTO paths (p) VALUES (?)', array(pool_path($i))); }
$db->sql('COMMIT');
// The dictionaries hold distinct values only: a pool entry that repeats (the fixed paths) maps to its first id.
$uaid = array(); foreach ($db->all('SELECT ua_id, ua FROM ua') as $r) { $uaid[$r['ua']] = (int)$r['ua_id']; }
$pid = array(); foreach ($db->all('SELECT path_id, p FROM paths') as $r) { $pid[$r['p']] = (int)$r['path_id']; }
$per = intdiv($N, $D);
$today = date('Ymd');
$seq = 0;
$ins = 'INSERT INTO requests (id, ts, file_id, off, rid, ip_id, dev, ua_id, path_id, m, q, act, rs, sc, esc, st, cc, asn, tok, botv, ovr, sh, hold, tl)'
	. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
$newest = 0;
for ($d = $D - 1; $d >= 0; $d--) {
	$day = date('Ymd', strtotime("-$d days"));
	$t0 = mktime(0, 0, 0, (int)substr($day, 4, 2), (int)substr($day, 6, 2), (int)substr($day, 0, 4));
	$span = $d ? 86399.0 : max(60.0, (float)(time() - $t0 - 5));
	$fid = $D - $d;
	$db->sql('BEGIN');
	$db->run('INSERT INTO files (file_id, day, name, off, rows, done, updated) VALUES (?, ?, ?, 0, 0, 1, ?)', array($fid, $day, 'guard-' . $day . '.jsonl' . ($d ? '.gz' : ''), time()));
	$off = 0; $last = 0; $min = 0;
	for ($i = 0; $i < $per; $i++) {
		$r = bench_row($t0 + $span * $i / $per, ++$seq);
		$ts = (int)round($r['ts'] * 1000);
		$id = $ts * GP_LX_ID_MUL;
		if ($id <= $last) { $id = $last + 1; }
		$last = $id;
		if (!$min) { $min = $id; }
		$rs = $r['rs'] ? "\x1f" . implode("\x1f", $r['rs']) . "\x1f" : null;
		$db->run($ins, array($id, $ts, $fid, $off, $r['rid'], $IPI + 1, $r['dev'] !== '' ? $r['dev'] : null,
			$uaid[$r['ua']], $pid[$r['p']], $r['m'], $r['q'] !== '' ? $r['q'] : null, $r['act'], $rs, $r['sc'], $r['esc'], $ST[mt_rand(0, 13)], $r['cc'] !== '' ? $r['cc'] : null,
			$r['asn'] ?: null, $r['tok'], null, '', null, null, null));
		$off += 900 + ($i % 200);
		if ($i % 50000 === 49999) { $db->sql('COMMIT'); $db->sql('BEGIN'); }
	}
	$db->run('UPDATE files SET off = ?, rows = ?, min_id = ?, max_id = ? WHERE file_id = ?', array($off, $per, $min, $last, $fid));
	$db->sql('COMMIT');
	$newest = $last;
	if ($d % 5 === 0 || $d === $D - 1) { say(sprintf('  built %s rows (%d of %d days) in %.0f s', number_format($seq), $D - $d, $D, microtime(true) - $tb)); }
}
gp_lx_meta_set($db, 'scope_from', date('Ymd', strtotime('-' . ($D - 1) . ' days')));
gp_lx_meta_set($db, 'ready', '1');
$db->sql('PRAGMA wal_checkpoint(TRUNCATE)');
$build = microtime(true) - $tb;
$rows = (int)$db->val('SELECT count(*) FROM requests');
$db->close();
clearstatcache();
$size = filesize($path);
say(sprintf('index: %s rows, %d days, %s distinct addresses, %s user agents, %s paths; built in %.0f s; file %s = %s per 1M rows',
	number_format($rows), $D, number_format($NIP), number_format(count($uaid)), number_format(count($pid)), $build, mb($size), mb($size / $rows * 1e6)));
if (($z = sizes($path, $rows)) !== '') { say('  by table and index: ' . $z); }

// ------------------------------------------------------------------ the searches
// The status file the Health card and the page read (the job would write it); the reader is the panel's.
gp_lx_json_write(gp_lx_status_path(), array('v' => 1, 'mode' => 'index', 'ok' => true, 'error' => '', 'driver' => GpLxDb::available(), 'last_run' => time(),
	'rows' => $rows, 'scope_from' => date('Ymd', strtotime('-' . ($D - 1) . ' days')), 'newest_ts' => intdiv($newest, GP_LX_ID_MUL), 'caught_up_at' => time(),
	'backfill' => array('state' => 'done')));
$lx = gp_lx_state(true);
if ($lx['mode'] !== 'index') { fwrite(STDERR, 'the index is not usable: ' . $lx['mode'] . ' ' . $lx['why'] . ' ' . $lx['error'] . "\n"); exit(1); }
mt_srand(4242);
$pick_ip = function ($k) use ($NIP) { return pool_ip($k % 2 ? zipf($NIP, 3) : mt_rand(0, $NIP - 1)); };
$pick_dev = function ($k) use ($NDEV) { return dev_of($k % 2 ? zipf($NDEV, 2) : mt_rand(0, $NDEV - 1)); };
$ua_terms = array('Googlebot', 'bingbot', 'AhrefsBot', 'python-requests', 'curl/8.', 'Go-http-client', 'iPhone OS 17', 'Firefox/12', 'Edg/1', 'OPR/9', 'SM-K', 'Chrome/131.0.4', 'Version/17.1', 'zz-no-such-agent');
$pick_ua = function ($k) use ($ua_terms, $NUA) {
	if ($k % 3 !== 2) { return $ua_terms[$k % count($ua_terms)]; }
	$u = pool_ua(mt_rand(0, $NUA - 1));
	return substr($u, mt_rand(0, max(0, strlen($u) - 14)), 12);
};
$range = function () use ($D) {
	$a = mt_rand(0, $D - 1); $len = mt_rand(0, min(6, $a));
	return array('from' => date('Y-m-d', strtotime("-$a days")), 'to' => date('Y-m-d', strtotime('-' . ($a - $len) . ' days')));
};
$kinds = array(
	'IP is' => function ($k) use ($pick_ip) { return array('ip' => $pick_ip($k)); },
	'UA contains' => function ($k) use ($pick_ua) { return array('ua' => $pick_ua($k)); },
	'device is' => function ($k) use ($pick_dev) { return array('dev' => $pick_dev($k)); },
	'action is + date range' => function ($k) use ($range) { return array('act' => array('challenge', '403', '429', 'allow_bot')[$k % 4]) + $range(); },
	'(no filter, newest first)' => function ($k) { return array(); },
	'path contains' => function ($k) { return array('path' => array('/wp-login', '/product/item-1', '/.env', '/checkout', 'p77')[$k % 5]); },
	'IP is + UA contains' => function ($k) use ($pick_ip) { return array('ip' => $pick_ip(1), 'ua' => 'Mozilla'); },
);
// One search as the JSON endpoint answers it: a new reader (gp_lx_state opens it, as every panel request does), the page, the answer.
function bench_once(array $get) {
	global $COLD_NOW, $path;
	if ($COLD_NOW) { drop_cache($path); }
	$_GET = $get;
	$t = microtime(true);
	$lx = gp_lx_state(true);
	$f = gp_logs_filter_from_request();
	$m = gp_lxs_page($f, $get, $lx);
	$json = json_encode(gp_lxs_answer($m));
	return array((microtime(true) - $t) * 1000, $m, strlen((string)$json));
}
// Drop the index file's pages from the OS page cache (not dirty: the build checkpointed and closed it).
function drop_cache($file) {
	static $py = null;
	if ($py === null) { $py = trim((string)@shell_exec('command -v python3 2>/dev/null')); }
	if ($py === '') { return; }
	foreach (array($file, $file . '-wal', $file . '-shm') as $f) {
		if (is_file($f)) { @shell_exec(escapeshellarg($py) . ' -I -c ' . escapeshellarg('import os,sys; fd=os.open(sys.argv[1], os.O_RDONLY); os.posix_fadvise(fd, 0, 0, os.POSIX_FADV_DONTNEED)') . ' ' . escapeshellarg($f)); }
	}
}
function pct(array $a, $p) { sort($a); return $a[min(count($a) - 1, (int)floor($p / 100 * (count($a) - 1) + 0.5))]; }
$fail = 0;
$COLD_NOW = false;
foreach ($COLD ? array(false, true) : array(false) as $COLD_NOW) {
	say('');
	say(($COLD_NOW ? 'cold cache (the file dropped from the page cache before each search)' : 'warm cache') . ', a new read-only connection per search:');
	say(sprintf('%-28s %8s %8s %8s %8s %8s %10s %s', 'search (' . $RUNS . ' runs each)', 'p50 ms', 'p95 ms', 'max ms', 'next p50', 'next p95', 'rows/page', 'totals (median), partial pages'));
	foreach ($kinds as $name => $mk) {
		$lat = array(); $lat2 = array(); $shown = array(); $tot = array(); $part = 0; $capped = 0;
		bench_once($mk(0));   // one warm-up
		for ($k = 0; $k < $RUNS; $k++) {
			$get = array('r' => 'logs') + $mk($k);
			list($ms, $m) = bench_once($get);
			$lat[] = $ms; $shown[] = count($m['res']['rows']); $tot[] = (int)$m['res']['total'];
			if ($m['res']['partial']) { $part++; }
			if ($m['res']['total_capped']) { $capped++; }
			if ($m['res']['next'] !== null) {
				list($ms2, $m2) = bench_once($get + array('before' => (string)$m['res']['next'], 'k' => (string)count($m['res']['rows'])));
				$lat2[] = $ms2;
				if ($m2['res']['partial']) { $part++; }
			}
		}
		say(sprintf('%-28s %8.0f %8.0f %8.0f %8s %8s %10.0f %s', $name, pct($lat, 50), pct($lat, 95), max($lat), $lat2 ? sprintf('%.0f', pct($lat2, 50)) : '-',
			$lat2 ? sprintf('%.0f', pct($lat2, 95)) : '-', pct($shown, 50), number_format(pct($tot, 50)) . ($capped ? " ($capped capped at 10,000)" : '') . ', ' . $part . ' partial'));
		if (in_array($name, array('IP is', 'UA contains', 'device is', 'action is + date range'), true) && pct($lat, 95) >= 1000) { $fail++; }
	}
}
say('');
say($fail ? "FAIL: p95 of $fail indexed search(es) is 1 s or more" : 'OK: p95 under 1 s for every indexed search (IP, user agent, device, action + date range)');
if ($keep) { say('kept: ' . $dir); }
exit($fail ? 1 : 0);
