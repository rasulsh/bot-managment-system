<?php
// Self-test of what Overview, Traffic's Groups and the Cases page work out (panel/insights.php, panel/cases.php), in a temporary
// directory with a real search index and a throwaway redis-server:
//   product and category pages recognised from the first part of the path, whatever follows (percent-encoded Persian slugs); said
//   clearly when product pages are not recognised; wrong-block cases only above the thresholds; the chart without the running hour;
//   On / Test / Off of a rule; deciding a case and Undo; Undo of a temporary decision and the Undo a message carries.
//   php scripts/insights-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-insights-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/logs-kala', $dir . '/data', $dir . '/analyzer') as $d) { @mkdir($d); }
$REDIS_PORT = 63890;
function cfg_write($file, $logs, $data, $port, $root) {
	file_put_contents($file, "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($root . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
		. var_export($logs, true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($data, true)
		. "; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . (int)$port . ", 'timeout' => 0.5, 'breaker_ttl' => 5); return \$c;\n");
}
cfg_write($dir . '/cfg.php', $dir . '/logs', $dir . '/data', $REDIS_PORT, $ROOT);
cfg_write($dir . '/cfg-kala.php', $dir . '/logs-kala', $dir . '/data', $REDIS_PORT, $ROOT);
putenv('GV_CONFIG=' . $dir . '/cfg.php');
putenv('GV_OVERLAY=' . $dir . '/ov.json');
putenv('GV_PANEL_DATA=' . $dir . '/data');
putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite');
putenv('GV_LOGINDEX_DRIVER');
putenv('GV_RULES=' . $dir . '/data/rules.json');
putenv('GV_IPLISTS=' . $dir . '/data/iplists.json');
putenv('GV_AUDIT=' . $dir . '/data/audit.jsonl');
putenv('GV_ANALYZER_DIR=' . $dir . '/analyzer');
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'iplists', 'feeds', 'shell', 'insights', 'cases') as $f) {
	require_once $ROOT . '/panel/' . $f . '.php';
}
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond) { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
register_shutdown_function(function () use ($dir) {
	$pid = (int)@file_get_contents($dir . '/redis.pid');
	if ($pid > 1 && function_exists('posix_kill')) { @posix_kill($pid, 15); usleep(200000); }
	cleanup($dir); @rmdir($dir);
});

if (GpLxDb::available() === '') { echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)\n"; exit(1); }
$bin = (string)getenv('GV_REDIS_BIN');
if ($bin === '') { $bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null')); }
if ($bin === '') { echo "FAIL  redis-server not found (run scripts/setup-dev.sh)\n"; exit(1); }
@shell_exec(escapeshellarg($bin) . ' --port ' . $REDIS_PORT . ' --bind 127.0.0.1 --save "" --appendonly no --daemonize yes --pidfile '
	. escapeshellarg($dir . '/redis.pid') . ' --dir ' . escapeshellarg($dir) . ' >/dev/null 2>&1');
for ($i = 0; $i < 50 && !gp_redis(); $i++) { gp_redis(true); usleep(100000); }
t_ok('a throwaway redis-server answers', (bool)gp_redis());

// ------------------------------------------------------------------ the log fixture
$NOW = time();
$SEQ = 0;
// One decision line, $ago seconds before now.
function row($ago, array $f) {
	global $SEQ, $NOW;
	$SEQ++;
	return $f + array('v' => 5, 'rid' => sprintf('%012x', 0xb00000000 + $SEQ), 'ts' => round($NOW - $ago + $SEQ / 100000, 3), 'ip' => '192.0.2.1',
		'ua' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130', 'uah' => 'x', 'm' => 'GET', 'p' => '/', 'q' => '', 'aj' => 0, 'nav' => 1,
		'gate' => 0, 'tok' => 'm', 'dev' => '', 'sf' => '', 'al' => 0, 'hc' => 9, 'sc' => 5, 'esc' => 5, 'rs' => array(), 'bot' => '', 'ref' => '',
		'botv' => '', 'hold' => 0, 'ovr' => '', 'act' => 'allow', 'sh' => 0, 'ms' => 1.0, 'cc' => 'DE', 'asn' => 64500);
}
function write_days($logs, array $rows) {
	$by = array();
	foreach ($rows as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
	foreach ($by as $day => $lines) { file_put_contents($logs . '/guard-' . $day . '.jsonl', implode("\n", $lines) . "\n"); }
}

// Product and category addresses of the shape a shop with non-Latin names has: an ASCII first part, a percent-encoded slug after it.
$PRODUCT = '/product/sample-game-ps5-%DA%A9%D8%A7%D8%B1%DA%A9%D8%B1%D8%AF%D9%87';
$CATEGORY = '/category/%D9%85%D8%A7%D9%86%DB%8C%D8%AA%D9%88%D8%B1-%D8%A7%D8%AE%D8%AA%D8%B5%D8%A7%D8%B5%DB%8C';
$rows = array();
// A catalogue crawler: 60 addresses, one browser, one network, product and category pages only.
for ($i = 0; $i < 60; $i++) {
	$rows[] = row(7000, array('ip' => '198.51.100.' . ($i + 1), 'ua' => 'Scraper/1.0', 'asn' => 64501, 'p' => $PRODUCT));
	$rows[] = row(6900, array('ip' => '198.51.100.' . ($i + 1), 'ua' => 'Scraper/1.0', 'asn' => 64501, 'p' => $CATEGORY));
}
// A: in the basket, then stopped three times by a rule: a case.
$rows[] = row(5000, array('ip' => '203.0.113.10', 'p' => '/cart'));
for ($i = 0; $i < 3; $i++) { $rows[] = row(4000 - $i, array('ip' => '203.0.113.10', 'p' => $PRODUCT, 'act' => '403', 'rs' => array('RULE:r-scr'))); }
// B: at the checkout, stopped twice: under the minimum.
$rows[] = row(5000, array('ip' => '203.0.113.20', 'p' => '/index.php', 'q' => 'route=checkout/checkout'));
for ($i = 0; $i < 2; $i++) { $rows[] = row(4000 - $i, array('ip' => '203.0.113.20', 'p' => $PRODUCT, 'act' => '403', 'rs' => array('RULE:r-two'))); }
// C: a valid cookie but no basket or checkout: a cookie alone is not a customer.
for ($i = 0; $i < 10; $i++) { $rows[] = row(3900 - $i, array('ip' => '203.0.113.30', 'p' => $PRODUCT, 'tok' => 'v', 'act' => '403', 'rs' => array('RULE:r-cookie'))); }
// D: in the basket but a high suspicion score: not a customer.
$rows[] = row(5000, array('ip' => '203.0.113.40', 'p' => '/cart', 'sc' => 80));
for ($i = 0; $i < 5; $i++) { $rows[] = row(3800 - $i, array('ip' => '203.0.113.40', 'p' => '/', 'sc' => 80, 'act' => '403', 'rs' => array('RULE:r-high'))); }
// Visitors who passed the browser check and whose browser a new rule would name.
for ($i = 0; $i < 3; $i++) { $rows[] = row(3000 - $i, array('ip' => '203.0.113.50', 'ua' => 'Cookie-Holder/2.0', 'tok' => 'v', 'dev' => 'dev-holder')); }
write_days($dir . '/logs', $rows);

$st = gp_lx_run(array('budget' => 0));
$lx = gp_lx_state(true);
t_ok('the fixture is indexed', $st['ok'] && $lx['mode'] === 'index');

// ------------------------------------------------------------------ product and category pages
$g = gp_groups_compute($lx);
$scr = null;
foreach ($g['groups'] as $x) { if ($x['ua'] === 'Scraper/1.0') { $scr = $x; } }
t_ok('percent-encoded product and category addresses are recognised by their first part', gp_pages_recognised($g['seen']) === true && $g['seen']['product'] >= 60 && $g['seen']['category'] >= 60);
t_ok('a crawler of product and category pages from 60 addresses is suspicious (half product, half category)', $scr !== null && $scr['sus'] && abs($scr['product'] - 0.5) < 0.001 && abs($scr['category'] - 0.5) < 0.001);

// A shop whose product addresses start differently: the panel says so instead of showing no scraper.
$kala = array();
for ($i = 0; $i < 150; $i++) { $kala[] = row(2000 - $i, array('ip' => '198.51.100.' . ($i % 90 + 1), 'ua' => 'Scraper/1.0', 'p' => '/kala/%DA%A9-' . $i)); }
write_days($dir . '/logs-kala', $kala);
putenv('GV_CONFIG=' . $dir . '/cfg-kala.php');
putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex-kala.sqlite');
gp_lx_run(array('budget' => 0));
$gk = gp_groups_compute(gp_lx_state(true));
putenv('GV_CONFIG=' . $dir . '/cfg.php');
putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite');
$lx = gp_lx_state(true);
t_ok('product pages not recognised: said as such, with the first parts the shop does use', gp_pages_recognised($gk['seen']) === false && $gk['seen']['top'] === array('/kala/'));
$seen = $gk['seen'];
ob_start(); require $ROOT . '/panel/views/pages_note.php'; $note = ob_get_clean();
t_ok('product pages not recognised: the note names the setting and the address shape found', strpos($note, 'data-pages="unknown"') !== false && strpos($note, '/kala/') !== false && strpos($note, 'panel.product_section') !== false);
$cs = gp_cases(array('seen' => $gk['seen'], 'groups' => $gk['groups'], 'role' => 'admin'));
t_ok('product pages not recognised: there is a case for it', in_array('pages_unknown', array_column($cs, 'id'), true));
t_ok('too little traffic says nothing about product pages', gp_pages_recognised(array('n' => GP_PAGES_MIN_N - 1, 'product' => 0)) === null);

// ------------------------------------------------------------------ real people stopped
$w = gp_wrong_compute($lx);
t_ok('a customer (basket, low score) stopped three times by a rule makes one case for that rule', isset($w['rule:r-scr']) && $w['rule:r-scr']['n'] === 3 && $w['rule:r-scr']['visitors'] === 1 && $w['rule:r-scr']['basket'] === 1);
t_ok('two stopped requests are under the minimum of ' . GP_WRONG_MIN, !isset($w['rule:r-two']));
t_ok('a valid cookie alone, without basket or checkout, is no case', !isset($w['rule:r-cookie']));
t_ok('a high suspicion score is no customer, even with a basket', !isset($w['rule:r-high']));
t_ok('after a decision only later requests count', !isset(gp_wrong_compute($lx, array('rule:r-scr' => $NOW))['rule:r-scr']));

// ------------------------------------------------------------------ the chart
$h = (int)floor($NOW / 3600) * 3600;
$hours = array();
for ($t = $h - 50 * 3600; $t <= $h; $t += 3600) { $hours[] = array('t' => $t, 'n' => $t === $h ? 3 : 10, 'b' => 2); }
$s = gp_series(array('generated_at' => $h + 600, 'dash' => array('v' => 1, 'hours' => $hours)), '24h');
t_ok('the chart stops at the last full hour: 24 points, none of the running one, the day before beside them', count($s['t']) === 24 && end($s['t']) === $h - 3600
	&& $s['in'] === array_fill(0, 24, 8) && $s['before'] === array_fill(0, 24, 10));

// ------------------------------------------------------------------ On / Test / Off
function rule($id, $ua, $mode) {
	return array('id' => $id, 'name' => 'Rule ' . $id, 'enabled' => true, 'skip_verified_bots' => true, 'mode' => $mode, 'action' => 'block', 'priority' => 100,
		'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array($ua)), 'path' => null, 'country' => null, 'asn' => null,
		'expires_at' => 0, 'pow_bits' => 0, 'note' => '', 'created_by' => 't', 'created_at' => time(), 'updated_at' => time());
}
$wr = gp_rules_write(array(rule('r-scr', 'Scraper-Nothing', 'enforce'), rule('r-hold', 'Cookie-Holder', 'monitor')));
t_ok('two rules written', $wr[0]);
function rule_of($id) { foreach (gp_rules_state()['rules'] as $r) { if ($r['id'] === $id) { return $r; } } return null; }
$a = gp_rules_set_state('r-scr', 'test', '', false, 't', '127.0.0.1');
t_ok('a rule goes from On to Test, and the answer says where it was', $a[0] && $a[2] === 'on' && rule_of('r-scr')['mode'] === 'monitor' && rule_of('r-scr')['enabled']);
$b = gp_rules_set_state('r-scr', 'off', '', false, 't', '127.0.0.1');
t_ok('and to Off', $b[0] && $b[2] === 'test' && !rule_of('r-scr')['enabled']);
gp_rules_set_state('r-scr', 'on', 'enforce', true, 't', '127.0.0.1');
t_ok('Undo switches it back on', rule_of('r-scr')['enabled'] && rule_of('r-scr')['mode'] === 'enforce');
$d = gp_rules_set_state('r-hold', 'on', '', false, 't', '127.0.0.1');
t_ok('a rule that would stop visitors who passed the browser check is not switched on from the table', !$d[0] && $d[1] === 'rule_state_danger' && rule_of('r-hold')['mode'] === 'monitor');
t_ok('every change of state is in the change history', substr_count((string)file_get_contents($dir . '/data/audit.jsonl'), '"rule_update"') === 3);

// ------------------------------------------------------------------ a case: decide, then Undo
$rules = gp_rules_state()['rules'];
$cs = gp_cases(array('wrong' => $w, 'rules' => $rules, 'role' => 'admin'));
$case = null;
foreach ($cs as $c) { if ($c['kind'] === 'wrong' && $c['data']['by'] === 'rule:r-scr') { $case = $c; } }
t_ok('the case names the rule and shows its signs', $case !== null && strpos($case['text'], 'Rule r-scr') !== false);
$ch = gp_case_choices($case, 'admin');
t_ok('the recommended choice is to put the rule in test mode', array_keys($ch) === array('let_test', 'allow', 'keep') && !gp_case_choices($case, 'operator'));
$r = gp_case_decide($case, 'let_test', 'admin', 'admin', '127.0.0.1');
$peek = gp_override_peek('allow', '203.0.113.10');
t_ok('deciding puts the rule in test mode and lets the customer in for 24 hours', $r[0] && rule_of('r-scr')['mode'] === 'monitor' && $peek[0] === 'allow' && $peek[1] > 86000);
t_ok('the decision is remembered for the Decided tab', isset(gp_cases_done()[$case['id']]));
$u = gp_case_undo($case['id'], 'admin', '127.0.0.1');
t_ok('Undo puts the rule and the decision back and forgets the record', $u[0] && rule_of('r-scr')['mode'] === 'enforce' && gp_override_peek('allow', '203.0.113.10')[0] === '' && !isset(gp_cases_done()[$case['id']]));

// ------------------------------------------------------------------ Undo of a temporary decision, and the Undo a message carries
gp_override_set('challenge', '203.0.113.60', 900);
$before = gp_override_peek('captcha', '203.0.113.60');
gp_override_set('captcha', '203.0.113.60', 3600);
t_ok('Undo of a decision that replaced another restores the earlier one', gp_override_restore('203.0.113.60', 'captcha', $before[0], $before[1], 't', '127.0.0.1')
	&& gp_override_peek('challenge', '203.0.113.60')[0] === 'challenge' && gp_override_peek('challenge', '203.0.113.60')[1] <= 900);
gp_override_set('deny', '203.0.113.61', 600);
t_ok('Undo of a new decision removes it', gp_override_restore('203.0.113.61', 'deny', '', 0, 't', '127.0.0.1') && gp_override_peek('deny', '203.0.113.61')[0] === '');
t_ok('Undo of a decision is in the change history', strpos((string)file_get_contents($dir . '/data/audit.jsonl'), '"override_undo"') !== false);
$flash = gp_flash_decode(gp_flash_encode(array(array('kind' => 'ok', 'message' => 'Done', 'undo' => gp_undo('dashboard', array('case_undo' => 'wrong_1')))), 's'), 's');
t_ok('the Undo survives the message cookie', isset($flash[0]['undo']) && $flash[0]['undo']['r'] === 'dashboard' && $flash[0]['undo']['f'] === array('case_undo' => 'wrong_1'));
t_ok('an Undo to another page or with a CSRF field of its own is refused', gp_undo_valid(gp_undo('users', array('do' => 'delete'))) === null
	&& gp_undo_valid(gp_undo('rules', array('csrf' => 'x'))) === null);

echo "PASS " . $PASS . "  FAIL " . $FAIL . "\n";
exit($FAIL === 0 ? 0 : 1);
