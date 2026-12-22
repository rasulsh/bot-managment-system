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
$F9 = gp_filter_parse(array('ip' => '10.0.0.9'), array('ip' => 'ident')) + $F;
list($rows, $m) = gp_logp_page($F9, $day, 50);
t_ok('a filter that matches a few rows far apart is no longer stopped after 4 MB: within the time budget the whole day is searched, all 30 rows in one page, not capped, no Older link', count($rows) === 30 && !$m['capped'] && !$m['budget_stop'] && $m['older_pos'] === null && $m['scanned_bytes'] === $size);
list($rows, $m) = gp_logp_page($F9, $day, 50, array('budget' => 0));
t_ok('with no time left a filtered scan stops at once and says so (capped, budget_stop), with an Older link where it stopped', count($rows) < 30 && $m['capped'] && $m['budget_stop'] && $m['older_pos'] > 0 && $m['decisions'] > 0);
$seen9 = array_column($rows, 'rid'); $m3 = $m; $hops = 0;
while ($m3['older_pos'] !== null && $hops++ < 1000) { list($rows3, $m3) = gp_logp_page($F9, $day, 50, array('pos' => $m3['older_pos'], 'dir' => 'back', 'budget' => 0)); $seen9 = array_merge($seen9, array_column($rows3, 'rid')); }
t_ok('...following its Older link again and again finds the rest (30 in all, none twice)', count($seen9) === 30 && count(array_unique($seen9)) === 30);
list($rows, $m) = gp_logp_page($F9, $day, 50, array('pos' => 0, 'dir' => 'fwd', 'budget' => 0));
t_ok('...the same forwards (budget_stop, a Newer link)', $m['budget_stop'] && $m['newer_pos'] > 0 && $m['dir'] === 'fwd');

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

// A busy day (2026.12.06): ~20 MB of rows with 512-character User-Agents, as on production (~27,000 rows, ~15 MB a day). A filtered search
// streams through the whole file within its time budget; when the budget stops it, it says how far it got and the link resumes there.
$bday = '20261106';
$bt0 = strtotime('2026-11-06 00:00:00 UTC');
$BN = 36000;
$pad = str_repeat('x', 380);
$bh = fopen($dir . '/logs/guard-' . $bday . '.jsonl', 'w');
$want_first = array(); $want_many = array();
for ($i = 0; $i < $BN; $i++) {
	$ts = $bt0 + $i * 2.4;                            // 36000 rows over the day
	$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 ' . $pad;
	$act = ($i % 9 === 0) ? '403' : 'allow';
	if ($i % 500 === 11 && $ts < $bt0 + 3600) { $ua = 'Mozilla/5.0 Chrome/158.0 ' . $pad; $act = '403'; $want_first[] = sprintf('b%07d', $i); }
	if ($i % 300 === 17) { $ua = 'Mozilla/5.0 Probe/7 ' . $pad; $want_many[] = sprintf('b%07d', $i); }
	$row = array('v' => 4, 'rid' => sprintf('b%07d', $i), 'ts' => $ts, 'ip' => '198.51.100.' . ($i % 200 + 1), 'm' => 'GET', 'p' => '/catalog/item-' . $i . '?ref=list', 'act' => $act, 'sh' => 0, 'ua' => $ua, 'tok' => 'm', 'rs' => array('UA_OK'), 'cc' => 'DE', 'sc' => 10, 'esc' => 0);
	fwrite($bh, json_encode($row) . "\n");
	if ($i % 2 === 0) { fwrite($bh, json_encode(array('o' => 1, 'rid' => $row['rid'], 'st' => 200, 'by' => 1, 'dur' => 1.0, 'ts' => $ts + 0.1)) . "\n"); }
}
fclose($bh);
$bsize = filesize($dir . '/logs/guard-' . $bday . '.jsonl');
t_ok('busy-day fixture: ' . round($bsize / 1048576, 1) . ' MB, ' . $BN . ' rows; the only rows with Action 403 and Chrome/158 are in the first hour (' . count($want_first) . ')', $bsize >= 20 * 1048576 && count($want_first) >= 2);
$BF = gp_filter_parse(array('act' => '403', 'ua' => 'Chrome/158'), array('act' => 'choice', 'ua' => 'text')) + array('date' => $bday);
if (function_exists('memory_reset_peak_usage')) { memory_reset_peak_usage(); }      // PHP 8.2+; on 8.0 / 8.1 the peak may include earlier tests
$mem0 = memory_get_usage();
$tb = microtime(true);
list($rows, $m) = gp_logp_page($BF, $bday, 50);
$tb = microtime(true) - $tb;
t_ok('Action = 403 + User-Agent contains Chrome/158: the first-hour matches are found (all ' . count($want_first) . ', with their outcomes), the whole file scanned, not capped (' . round($tb, 2) . ' s)',
	array_column($rows, 'rid') === array_reverse($want_first) && !$m['capped'] && $m['scanned_bytes'] === $bsize && $m['older_pos'] === null && (int)($rows[0]['_out']['st'] ?? 0) === ((int)substr($rows[0]['rid'], 1) % 2 === 0 ? 200 : 0));
t_ok('...streamed: the memory used stays far below the file size (' . round((memory_get_peak_usage() - $mem0) / 1048576, 1) . ' MB peak growth)', memory_get_peak_usage() - $mem0 < (function_exists('memory_reset_peak_usage') ? 8 : 64) * 1048576);
t_ok('...the unfiltered newest page still reads only what it needs', ($u = gp_logp_page(array('date' => $bday), $bday, 50)[1]) && !$u['capped'] && $u['scanned_bytes'] < 1048576);

// The budget stops the scan: how far it got, and the resume link.
$PF = gp_filter_parse(array('ua' => 'Probe/7'), array('ua' => 'text')) + array('date' => $bday);
list($rows, $m) = gp_logp_page($PF, $bday, 500, array('budget' => 0.005));
t_ok('a budget that runs out: budget_stop, the times searched (newest back to older), rows scanned of ~rows in the day, and an Older link at the oldest row reached',
	$m['budget_stop'] && $m['capped'] && count($rows) > 0 && count($rows) < count($want_many) && $m['ts_from'] > $m['ts_to'] && $m['ts_to'] > $bt0 && $m['decisions'] > 0 && $m['decisions'] < $BN && abs($m['total'] - $BN) / $BN < 0.1 && $m['older_pos'] > 0 && $m['older_pos'] < $bsize);
$got = array_column($rows, 'rid');
list($rows2, $mr) = gp_logp_page($PF, $bday, 500, array('pos' => $m['older_pos'], 'dir' => 'back'));
t_ok('...resuming from that link (the full budget) finds the next matches: older rows only, none repeated, and together every match of the day', $rows2 && !$mr['capped'] && max(array_map(function ($r) { return $r['ts']; }, $rows2)) < $m['ts_to'] + 1
	&& !array_intersect($got, array_column($rows2, 'rid')) && count(array_merge($got, array_column($rows2, 'rid'))) === count($want_many) && array_merge($got, array_column($rows2, 'rid')) === array_reverse($want_many));
list($rows3, $m3) = gp_logp_page($PF, $bday, 500, array('budget' => 0.005, 'pos' => 0, 'dir' => 'fwd'));
t_ok('...forwards too: Searched 00:00 forward, with a Newer link that resumes', $m3['budget_stop'] && $m3['ts_from'] < $m3['ts_to'] && $m3['newer_pos'] > 0);

// F-01 (2026.12.21): a compressed day with more lines than one page reads (GP_MAX_SCAN_LINES = 40,000). The page used to say nothing
// about the lines it left out, so Look up a visitor said "whole day" and "Nothing is recorded" for a visitor of the morning.
$lday = '20261103';
$lt0 = strtotime('2026-11-03 00:00:00 UTC');
$LN = 100000;
$lh = gzopen($dir . '/logs/guard-' . $lday . '.jsonl.gz', 'wb1');
for ($i = 0; $i < $LN; $i++) {
	$lip = ($i >= 100 && $i < 115) ? '198.18.31.35' : (($i === 45000 || $i === 99990) ? '198.18.31.36' : '203.0.113.' . ($i % 200 + 1));
	gzwrite($lh, json_encode(array('v' => 4, 'rid' => sprintf('l%07d', $i), 'ts' => $lt0 + $i * 0.8, 'ip' => $lip, 'p' => '/p' . $i, 'act' => 'allow')) . "\n");
}
gzclose($lh);
$LF = gp_filter_parse(array('ip' => '198.18.31.35'), array('ip' => 'ident')) + array('date' => $lday);
list($rows, $m) = gp_logp_page($LF, $lday, 50);
t_ok('a compressed day of 100,000 lines: a filtered page that read only the newest 40,000 says so (capped) and has an Older link', $rows === array() && $m['gz'] && $m['capped'] && $m['older_pos'] > 0 && $m['scanned_lines'] === GP_MAX_SCAN_LINES);
$hops = 0; $got = array();
while ($m['older_pos'] !== null && $hops++ < 10) { list($rows, $m) = gp_logp_page($LF, $lday, 50, array('pos' => $m['older_pos'], 'dir' => 'back')); $got = array_merge($got, array_column($rows, 'rid')); }
t_ok('...following it reaches the start of the day: all 15 rows, once, and then not capped', $hops === 2 && count($got) === 15 && count(array_unique($got)) === 15 && !$m['capped']);
list($rows, $m) = gp_logp_page(gp_filter_parse(array('ip' => '198.18.31.36'), array('ip' => 'ident')) + array('date' => $lday), $lday, 50, array('pos' => 0, 'dir' => 'fwd'));
t_ok('...the same forwards: capped, with a Newer link', $m['capped'] && $m['newer_pos'] > 0 && count($rows) < 2);
list($ir, $id) = gp_identity_search('198.18.31.35', 60, array(), array($lday), 60);
t_ok('Look up a visitor: requests of the morning of such a day are found (15), newest first, and the day is searched whole', count($ir) === 15 && $ir[0]['rid'] === 'l0000114' && $ir[14]['rid'] === 'l0000100' && $id[0]['state'] === 'all');
list($ir, $id) = gp_identity_search('198.18.31.36', 60, array(), array($lday), 60);
t_ok('...rows in different parts of the day come in one list, none twice', array_column($ir, 'rid') === array('l0099990', 'l0045000') && $id[0]['state'] === 'all');
list($ir, $id) = gp_identity_search('198.18.31.35', 60, array(), array($lday), 0.0001);
t_ok('...when the time runs out first the day is "partial" with the time reached, never "whole day"', $ir === array() && $id[0]['state'] === 'partial' && $id[0]['ts_to'] > $lt0);

// 2026.12.22: a compressed day larger than the byte cap (GP_LOGP_GZ_MAX_BYTES, 256 MB; lowered here). Only its first part can be
// streamed, so its NEWEST requests are not read: the day must never be called searched whole, on a visitor's page or on the Day view.
$GLOBALS['gp_logp_gz_max'] = 2 * 1048576;                          // the fixture day is about 9 MB of text
$late = gp_filter_parse(array('ip' => '198.18.31.36'), array('ip' => 'ident')) + array('date' => $lday);   // rows 45000 and 99990: both past the cap
list($rows, $m) = gp_logp_page($late, $lday, 50);
t_ok('a .gz day larger than the byte cap: the page says its newest requests were not read, with the time read up to', !empty($m['unread_newer']) && $m['read_to'] > $lt0 && $m['read_to'] < $lt0 + 45000 * 0.8);
list($ir, $id) = gp_identity_search('198.18.31.36', 60, array(), array($lday), 60);
t_ok('...Look up a visitor: the day is "cut", never "whole day" or "the list is full", with the time read up to', $ir === array() && $id[0]['state'] === 'cut' && $id[0]['ts_to'] > $lt0);
list($ir, $id) = gp_identity_search('198.18.31.35', 5, array(), array($lday), 60);
t_ok('...also when the rows of the readable part fill the list: they are not the newest of the day', count($ir) === 5 && $id[0]['state'] === 'cut');
list($rows, $m) = gp_logp_page(array('date' => $lday), $lday, 50);
t_ok('...an unfiltered Day view of such a day says it too', !empty($m['unread_newer']) && count($rows) === 50);
$lsrc = (string)file_get_contents($ROOT . '/panel/views/traffic.php');     // 2026.12.22: the Request log is the Traffic page
$isrc = (string)file_get_contents($ROOT . '/panel/views/identity.php');
$lang = require $ROOT . '/panel/lang.php';
t_ok('...and both pages show a text for it', strpos($lsrc, "gp_t('logs_gz_cut')") !== false && isset($lang['logs_gz_cut'], $lang['id_day_cut']) && preg_match("/'partial', 'skipped', 'cut'/", $isrc) === 1);
unset($GLOBALS['gp_logp_gz_max']);
list($rows, $m) = gp_logp_page($late, $lday, 50);
t_ok('...under the cap the same day is read to its end again (the newest row of the address is found)', empty($m['unread_newer']) && ($rows[0]['rid'] ?? '') === 'l0099990');

// 2026.12.22: a day the rotation has merged (scripts/guard-logrotate.sh: archive + gzip of the late rows) is a .gz with several
// members. Its trailer gives the size of the LAST one only, and the pager took that for the day: it read a few rows of the whole day
// and Look up a visitor called it "whole day".
$mday = '20260915';
$mt0 = strtotime('2026-09-15 00:00:00 UTC');
$mline = function ($i, $ip) use ($mt0) { return json_encode(array('v' => 4, 'rid' => sprintf('m%04d', $i), 'ts' => $mt0 + $i, 'ip' => $ip, 'p' => '/', 'act' => 'allow')) . "\n"; };
$first = '';
for ($i = 0; $i < 300; $i++) { $first .= $mline($i, $i === 7 ? '198.18.31.40' : '203.0.113.9'); }
$late_line = $mline(300, '203.0.113.9');
file_put_contents($dir . '/logs/guard-' . $mday . '.jsonl.gz', gzencode($first, 6) . gzencode($late_line, 6));
list($rows, $m) = gp_logp_page(array('date' => $mday), $mday, 50);
t_ok('a .gz day of several members: the newest page is read from all of them, and its size and position are the whole day\'s', count($rows) === 50 && $rows[0]['rid'] === 'm0300' && $rows[49]['rid'] === 'm0251' && $m['size'] === strlen($first . $late_line) && $m['pos'] === $m['size'] && $m['newer_pos'] === null && $m['older_pos'] > 0 && !$m['capped']);
list($rows2, $m2) = gp_logp_page(array('date' => $mday), $mday, 50, array('pos' => $m['older_pos'], 'dir' => 'back'));
t_ok('...the Older link continues, and that page has a Newer link', $rows2 && $rows2[0]['rid'] === 'm0250' && $m2['newer_pos'] === $m['older_pos']);
list($one, $err) = gp_logp_row($mday, $rows[0]['_s'], 'm0300');
t_ok('...a row past the last member\'s size opens its details', $err === '' && ($one['rid'] ?? '') === 'm0300');
list($ir, $id) = gp_identity_search('198.18.31.40', 60, array(), array($mday), 60);
t_ok('...Look up a visitor finds a request of the first member, and only then calls the day searched whole', array_column($ir, 'rid') === array('m0007') && $id[0]['state'] === 'all');

// The page shows it: "Searched HH:MM back to HH:MM (N of ~M rows). Continue older" with the resume link.
$vsrc = (string)file_get_contents($ROOT . '/panel/views/traffic.php');
$lang = require $ROOT . '/panel/lang.php';
$msg = sprintf($lang['logs_searched_back'], date('H:i', (int)$m['ts_from']), date('H:i', (int)$m['ts_to']), gp_num($m['decisions']), gp_num($m['total']));
t_ok('the Request log says how far a stopped search got ("' . $msg . ' ' . $lang['logs_continue_older'] . '") with a link to its older_pos', preg_match('/^Searched \d\d:\d\d back to \d\d:\d\d \([\d,]+ of ~[\d,]+ rows\)\.$/', $msg) === 1
	&& strpos($vsrc, "data-logs=\"continue\"") !== false && strpos($vsrc, "\$bs_back ? \$meta['older_pos'] : \$meta['newer_pos']") !== false && strpos($vsrc, "'logs_continue_older'") !== false);

// Look up / Identity: today and yesterday, one budget; rows that exist only in yesterday's file are found, and the days searched are named.
$today = '20261107';
file_put_contents($dir . '/logs/guard-' . $today . '.jsonl', json_encode(array('v' => 4, 'rid' => 't1', 'ts' => $bt0 + 86400 + 60, 'ip' => '192.0.2.50', 'p' => '/', 'act' => 'allow')) . "\n");
$yip = '198.51.100.7';                                   // rows of the busy day (yesterday) only
$yrows = array(); for ($i = 0; $i < $BN; $i++) { if ($i % 200 === 6) { $yrows[] = sprintf('b%07d', $i); } }
list($ir, $id) = gp_identity_search($yip, 60, array(), array($today, $bday));
t_ok('identity: an address with rows only in yesterday\'s file is found (the newest 60 of its ' . count($yrows) . ' rows of yesterday)', count($ir) === 60 && array_column($ir, 'rid') === array_slice(array_reverse($yrows), 0, 60));
t_ok('...and the page is told which days were searched: today whole day, yesterday until the list was full', $id[0]['date'] === $today && $id[0]['state'] === 'all' && $id[1]['date'] === $bday && $id[1]['state'] === 'full');
list($ir, $id) = gp_identity_search('198.51.100.250', 60, array(), array($today, $bday));
t_ok('...an address seen nowhere: both days searched whole (an honest "nothing is recorded")', $ir === array() && $id[0]['state'] === 'all' && $id[1]['state'] === 'all');
list($ir, $id) = gp_identity_search($yip, 60, array(), array($today, $bday), 0);
t_ok('...no time left: the days not searched say so', $id[1]['state'] === 'skipped' || $id[1]['state'] === 'partial');
list($ir, $id) = gp_identity_search($yip, 60, array(), array('20200101', $bday));
t_ok('...a day without a file says so', $id[0]['state'] === 'missing' && count($ir) === 60);
t_ok('...with the default days (today and yesterday by the server clock)', count(gp_identity_search($yip, 5)[1]) === 2 && gp_identity_search($yip, 5)[1][1]['date'] === date('Ymd', strtotime('-1 day')));
foreach (array('all', 'full', 'partial', 'skipped', 'unneeded', 'missing') as $st) { if (!isset($lang['id_day_' . $st])) { t_ok('string id_day_' . $st, false); } }
$isrc = (string)file_get_contents($ROOT . '/panel/views/identity.php');
t_ok('the identity page names the days searched (data-id="days")', strpos($isrc, 'data-id="days"') !== false && strpos($isrc, "gp_t('id_day_' . \$dd['state'])") !== false);

echo "PASS $PASS  FAIL $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
