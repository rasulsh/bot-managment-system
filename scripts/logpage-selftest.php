<?php
// Self-test of the Logs pager (panel/logpage.php): byte-offset paging in both directions, jump to a time, First / Last of the day, page sizes,
// the filters, the exclusions, a compressed day and an estimate of "rows X-Y of ~N". A multi-megabyte fixture in a temporary directory.
//   php scripts/logpage-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-logpage-' . getmypid();
@mkdir($dir);
$cfg = $dir . '/cfg.php';
file_put_contents($cfg, "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = " . var_export($dir . '/logs', true) . "; return \$c;\n");
@mkdir($dir . '/logs');
putenv('GV_CONFIG=' . $cfg);
putenv('GV_OVERLAY=' . $dir . '/ov.json');
foreach (array('config_io', 'auth', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
function gp_t($k) { return $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond) { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
register_shutdown_function(function () use ($dir) { cleanup($dir); @rmdir($dir); });

$day = '20261105';
$t0 = strtotime('2026-11-05 00:00:00 UTC');
$N = 30000;
$fh = fopen($dir . '/logs/guard-' . $day . '.jsonl', 'w');
for ($i = 0; $i < $N; $i++) {
	$row = array('v' => 4, 'rid' => sprintf('r%07d', $i), 'ts' => $t0 + $i * 2.5, 'ip' => '203.0.113.' . ($i % 250 + 1), 'p' => '/shop/p' . $i, 'act' => ($i % 7 == 0 ? '403' : 'allow'), 'sh' => 0, 'ua' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0 Safari/537.36', 'tok' => 'm', 'rs' => array(), 'cc' => 'IR');
	if ($i % 1000 == 5) { $row['ip'] = '10.0.0.9'; }
	fwrite($fh, json_encode($row) . "\n");
	if ($i % 3 == 0) { fwrite($fh, json_encode(array('o' => 1, 'rid' => $row['rid'], 'st' => 200, 'by' => 1, 'dur' => 1.0, 'ts' => $t0 + $i * 2.5 + 0.1)) . "\n"); }
}
fclose($fh);
$size = filesize($dir . '/logs/guard-' . $day . '.jsonl');
t_ok('fixture: a plain day of ' . round($size / 1048576, 1) . ' MB (more than the 4 MB one page may scan), 30000 decision rows and their outcome lines', $size > 5 * 1048576 && $N === 30000);
$F = array('date' => $day);

list($rows, $m) = gp_logp_page($F, $day, 50);
t_ok('newest page: 50 rows, newest first, no Newer link, an Older link', count($rows) === 50 && $rows[0]['rid'] === 'r0029999' && $rows[49]['rid'] === 'r0029950' && $m['newer_pos'] === null && $m['older_pos'] > 0 && !$m['gz']);
t_ok('the outcome of a request is joined (the outcome lines are written AFTER their request: a look-ahead past the page finds them)', $rows[2]['rid'] === 'r0029997' && (int)($rows[2]['_out']['st'] ?? 0) === 200 && $rows[1]['_out'] === null);

$seen = array(); $pages = 0; $m2 = $m; $rows2 = $rows;
while (true) {
	foreach ($rows2 as $r) { $seen[] = $r['rid']; }
	$pages++;
	if ($m2['older_pos'] === null || $pages > 100) { break; }
	list($rows2, $m2) = gp_logp_page($F, $day, 500, array('pos' => $m2['older_pos'], 'dir' => 'back'));
}
t_ok('Older, page after page: every row exactly once from the newest to the oldest (30000 rows, ' . $pages . ' pages, no gap and no repeat at a page or chunk boundary)', count($seen) === $N && count(array_unique($seen)) === $N && $seen[0] === 'r0029999' && $seen[$N - 1] === 'r0000000');

list($rows, $m) = gp_logp_page($F, $day, 100, array('pos' => 0, 'dir' => 'fwd'));
t_ok('First of the day: the 100 oldest rows (shown newest first), no Older link, a Newer link', count($rows) === 100 && $rows[0]['rid'] === 'r0000099' && $rows[99]['rid'] === 'r0000000' && $m['older_pos'] === null && $m['newer_pos'] > 0);
t_ok('...with the outcomes of its first rows (read forwards: the outcome comes after the request)', (int)($rows[99]['_out']['st'] ?? 0) === 200 && (int)($rows[96]['_out']['st'] ?? 0) === 200 && $rows[98]['_out'] === null);
$seen = array(); $m2 = $m; $rows2 = $rows; $pages = 0;
while (true) {
	foreach (array_reverse($rows2) as $r) { $seen[] = $r['rid']; }
	if ($m2['newer_pos'] === null || ++$pages > 300) { break; }
	list($rows2, $m2) = gp_logp_page($F, $day, 200, array('pos' => $m2['newer_pos'], 'dir' => 'fwd'));
}
t_ok('Newer, page after page: every row exactly once from the oldest to the newest', count($seen) === $N && count(array_unique($seen)) === $N && $seen[0] === 'r0000000' && $seen[$N - 1] === 'r0029999');

$ts = $t0 + 12 * 3600 + 30 * 60;
list($rows, $m) = gp_logp_page($F, $day, 50, array('jump' => $ts));
$tsl = array_map(function ($r) { return $r['ts']; }, $rows);
t_ok('jump to 12:30: 50 rows, none before 12:30, the oldest one is the first row at or after it, with Older and Newer', count($rows) === 50 && min($tsl) >= $ts && min($tsl) - $ts < 2.5 && $m['older_pos'] !== null && $m['newer_pos'] !== null);
list($rows, $m) = gp_logp_page($F, $day, 50, array('jump' => $t0 + 86400 * 2));
t_ok('jump to a time after the last row: the newest page', count($rows) === 50 && $rows[0]['rid'] === 'r0029999');
$sizes_ok = true; foreach (gp_logp_sizes() as $n) { $sizes_ok = $sizes_ok && count(gp_logp_page($F, $day, $n)[0]) === $n; }
t_ok('page sizes 50, 100, 200 and 500 give exactly that many rows; any other number is 50', $sizes_ok && gp_logp_size(7) === 50 && gp_logp_size('200') === 200 && gp_logp_size(501) === 50);

list($rows, $m) = gp_logp_page(gp_filter_parse(array('act' => '403'), array('act' => 'choice')) + $F, $day, 100);
t_ok('a filter keeps working: act is 403 gives only those rows', count($rows) === 100 && !array_filter($rows, function ($r) { return $r['act'] !== '403'; }));
list($rows, $m) = gp_logp_page(gp_filter_parse(array('ip' => '10.0.0.9'), array('ip' => 'ident')) + $F, $day, 50);
t_ok('a filter that matches a few rows far apart stops at the scan cap and says so (capped), and the Older link continues where the scan stopped', count($rows) >= 10 && count($rows) < 30 && $m['capped'] && $m['older_pos'] > 0);
list($rows3, $m3) = gp_logp_page(gp_filter_parse(array('ip' => '10.0.0.9'), array('ip' => 'ident')) + $F, $day, 50, array('pos' => $m['older_pos'], 'dir' => 'back'));
t_ok('...the next page has the rest (30 in all, none twice)', count($rows) + count($rows3) === 30 && !array_intersect(array_column($rows, 'rid'), array_column($rows3, 'rid')));

$ctx = gp_monitor_ctx(array('hide_panel' => false, 'hide_exempt' => false, 'hide_allow' => false, 'hide_server' => true, 'server_ips' => array('10.0.0.9'), 'hide_crawlers' => false, 'allow_lists' => array()), '', array(), true);
list($rows, $m) = gp_logp_page($F, $day, 500, array('pos' => 0, 'dir' => 'fwd'), $ctx);
t_ok('the exclusions: the rows of a hidden address are not listed, they are COUNTED (hidden, by category), and the page still has its full size', $m['hidden'] === 1 && $m['hidden_by'] === array('server' => 1) && count($rows) === 500 && !array_filter($rows, function ($r) { return $r['ip'] === '10.0.0.9'; }));
list($rows, $m) = gp_logp_page($F, $day, 500, array('pos' => 0, 'dir' => 'fwd'), null);
t_ok('...and with the exclusions off the same rows are listed', $m['hidden'] === 0 && count(array_filter($rows, function ($r) { return $r['ip'] === '10.0.0.9'; })) === 1);
gp_monitor_ctx(null, null, null, true);

list($rows, $m) = gp_logp_page($F, $day, 10, array('pos' => 12345, 'dir' => 'back'));
list($rows_f, $m_f) = gp_logp_page($F, $day, 10, array('pos' => 12345, 'dir' => 'fwd'));
t_ok('a position inside a line (a hand-edited link) moves to a line start: complete rows both ways', count($rows) === 10 && isset($rows[0]['rid']) && count($rows_f) === 10 && isset($rows_f[0]['rid']));
list($rows, $m) = gp_logp_page($F, $day, 50);
t_ok('"rows X-Y of ~N in this day": the newest page is rows 1-50 of about 30000 (within 5 %); a page in the middle sits in the middle (within 3 % of the file)',
	$m['from'] === 1 && $m['to'] === 50 && abs($m['total'] - $N) / $N < 0.05);
list($rows, $m) = gp_logp_page($F, $day, 50, array('jump' => $t0 + 12 * 3600 + 30 * 60));
$expect_from = $N - (int)((12.5 * 3600 / 2.5) + 50);
t_ok('...', abs($m['from'] - $expect_from) / $N < 0.03 && $m['to'] - $m['from'] === 49);

// a compressed day
$gzday = '20261104';
file_put_contents($dir . '/logs/guard-' . $gzday . '.jsonl.gz', gzencode((string)file_get_contents($dir . '/logs/guard-' . $day . '.jsonl'), 6));
$f = gp_logp_find($gzday);
t_ok('a day that exists only as .jsonl.gz is found, with its UNCOMPRESSED size (the gzip trailer) and listed with the plain days', $f && $f['gz'] && $f['size'] === $size && in_array($gzday, gp_logp_dates(), true) && gp_logp_find('20250101') === null);
list($ra, $ma) = gp_logp_page(array('date' => $gzday), $gzday, 50);
t_ok('gz day: the newest page equals the plain day\'s', $ma['gz'] && count($ra) === 50 && $ra[0]['rid'] === 'r0029999' && $ra[49]['rid'] === 'r0029950' && $ma['older_pos'] > 0 && $ma['newer_pos'] === null);
list($ra, $ma) = gp_logp_page(array('date' => $gzday), $gzday, 50, array('pos' => $ma['older_pos'], 'dir' => 'back'));
t_ok('gz day: Older continues exactly (rows 29949 downwards)', $ra[0]['rid'] === 'r0029949' && count($ra) === 50);
list($ra, $ma) = gp_logp_page(array('date' => $gzday), $gzday, 50, array('jump' => $ts));
t_ok('gz day: jump to 12:30 (found by reading up to it)', count($ra) === 50 && min(array_map(function ($r) { return $r['ts']; }, $ra)) >= $ts);
list($ra, $ma) = gp_logp_page(array('date' => $gzday), $gzday, 50, array('pos' => 0, 'dir' => 'fwd'));
t_ok('gz day: First of the day', $ra[49]['rid'] === 'r0000000' && $ma['older_pos'] === null);
file_put_contents($dir . '/logs/guard-' . $gzday . '.jsonl', "{\"ts\":1,\"rid\":\"only-plain\"}\n");
list($rp) = gp_logp_page(array('date' => $gzday), $gzday, 5);
t_ok('a day with BOTH files is read once, from the plain file (LOG-15: never counted twice)', count($rp) === 1 && $rp[0]['rid'] === 'only-plain');
list($none, $mn) = gp_logp_page(array('date' => '20200101'), '20200101', 50);
t_ok('a day without a file: an empty page that says the file does not exist', $none === array() && $mn['exists'] === false);

echo "PASS $PASS  FAIL $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
