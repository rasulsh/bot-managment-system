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
// A catalogue crawler: 60 addresses, one browser, one network, product and category pages only, a new one each time.
for ($i = 0; $i < 60; $i++) {
	$rows[] = row(7000, array('ip' => '198.51.100.' . ($i + 1), 'ua' => 'Scraper/1.0', 'asn' => 64501, 'p' => $PRODUCT . '-' . $i));
	$rows[] = row(6900, array('ip' => '198.51.100.' . ($i + 1), 'ua' => 'Scraper/1.0', 'asn' => 64501, 'p' => $CATEGORY, 'q' => 'page=' . ($i + 1)));
}
// A campaign: 70 phones on one mobile network, the same in-app browser, one of 3 product pages each, no cookie, a click tag per visitor.
// The same visitors with one popular Chrome. And a scraper that copies the in-app browser but walks the catalogue.
$INSTA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 390.0.0.28.85 (iPhone15,2; iOS 18_5; en_US)';
$CHROME = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
for ($i = 0; $i < 70; $i++) {
	foreach (array(array($INSTA, 64510, '10.1.'), array($CHROME, 64511, '10.2.')) as $who) {
		$rows[] = row(6000, array('ip' => $who[2] . ($i + 1) . '.7', 'ua' => $who[0], 'asn' => $who[1], 'tok' => 'n', 'p' => $PRODUCT . '-ad' . ($i % 3), 'q' => 'fbclid=click' . $i));
	}
	$rows[] = row(6000, array('ip' => '10.3.' . ($i + 1) . '.7', 'ua' => $INSTA, 'asn' => 64512, 'tok' => 'n', 'p' => $PRODUCT . '-walk' . $i));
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

// ------------------------------------------------------------------ a scraper walks the catalogue; visitors of a campaign do not
$by_asn = array();
foreach ($g['groups'] as $x) { $by_asn[$x['asn']] = $x; }
$cases = gp_cases(array('groups' => $g['groups'], 'role' => 'admin'));
$case_asns = array();
foreach ($cases as $c) { if ($c['kind'] === 'group') { $case_asns[$c['data']['asn']] = $c; } }
t_ok('70 campaign visitors in the Instagram browser on 3 product pages: no scraper, no case', isset($by_asn[64510]) && !$by_asn[64510]['sus'] && $by_asn[64510]['pages'] === 3 && !isset($case_asns[64510]));
t_ok('the same visitors with one popular Chrome: no case either', isset($by_asn[64511]) && !$by_asn[64511]['sus'] && !isset($case_asns[64511]));
t_ok('a scraper that walks the catalogue opens a case', isset($case_asns[64501]) && $by_asn[64501]['pages'] === 120 && $by_asn[64501]['shop'] === 120);
t_ok('a scraper that copies the Instagram browser and walks the catalogue opens one too', isset($case_asns[64512]));
t_ok('its case says these may be visitors from the app', isset($case_asns[64512]) && in_array(sprintf(gp_t('case_note_app'), 'Instagram'), gp_case_group_notes($case_asns[64512]['data']), true)
	&& isset($case_asns[64501]) && !preg_grep('/Instagram/', gp_case_group_notes($case_asns[64501]['data'])));
t_ok('one page is one page, whatever a link adds to it', gp_page_key('/product/a', 'fbclid=1&utm_source=x') === gp_page_key('/product/a/', 'igshid=2')
	&& gp_page_key('/index.php', 'route=product/product&product_id=5&fbclid=1') === gp_page_key('/index.php', 'route=product%2Fproduct&path=2&product_id=5')
	&& gp_page_key('/index.php', 'route=product/product&product_id=5') !== gp_page_key('/index.php', 'route=product/product&product_id=6')
	&& gp_page_key('/category/x', 'page=2') !== gp_page_key('/category/x', 'page=3') && gp_page_key('/category/x', 'page=1') === gp_page_key('/category/x', ''));
t_ok('in-app browsers have a short name', gp_ua_short($INSTA) === 'Instagram, iPhone' && gp_ua_short('Mozilla/5.0 (Linux; Android 14; wv) Chrome/141 Mobile [FB_IAB/FB4A;FBAV/500.0;]') === 'Facebook, Android'
	&& gp_ua_short('Mozilla/5.0 (iPhone) Mobile/15E148 [FBAN/FBIOS;FBAV/500.0]') === 'Facebook, iPhone' && gp_ua_short($CHROME) === 'Chrome 143, Android');

// A rule made from a group case only counts, even with no cookie and no device in the group.
$sc = $case_asns[64512];
$ch = gp_case_choices($sc, 'admin');
t_ok('the choices of a group case are test rules or watching; the first says what it would have matched', array_keys($ch) === array('captcha', 'block', 'watch')
	&& $ch['captcha'][2] === gp_t('cb_test') && strpos($ch['captcha'][1], '70 requests from 70 addresses') !== false);
$r = gp_case_decide($sc, 'captcha', 'admin', 'admin', '127.0.0.1');
$made = gp_rules_state()['rules'];
t_ok('the rule starts in test mode, and the message says what it would have matched', $r[0] && count($made) === 1 && $made[0]['mode'] === 'monitor' && $made[0]['enabled']
	&& strpos($r[1], 'test mode') !== false && strpos($r[1], '70 requests') !== false);
t_ok('a group that has its rule is not asked about again', gp_group_rule_of($by_asn[64512], $made) !== null && !in_array($sc['id'], array_column(gp_cases(array('groups' => $g['groups'], 'rules' => $made, 'role' => 'admin')), 'id'), true));
t_ok('Undo removes the rule', gp_case_undo($sc['id'], 'admin', '127.0.0.1')[0] && !gp_rules_state()['rules']);
$inapp = array('id' => 'x', 'kind' => 'ready', 'data' => array('of' => 'rules', 'item' => $made[0], 'hits' => array()));
t_ok('switching on a rule that names an app browser is not the recommended choice', array_keys(gp_case_choices($inapp, 'admin')) === array('wait', 'enforce'));

// The case page: one button per choice, named after it (the stylesheet shows the ticked one, without a script).
$sel = $sc['id']; $tab = 'open'; $done = array(); $role = 'admin';
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('the case page names its buttons after the choices', strpos($page, 'g-go-1">' . gp_t('cb_test') . '<') !== false && strpos($page, 'g-go-3">' . gp_t('cb_watch') . '<') !== false
	&& strpos((string)file_get_contents($ROOT . '/panel/assets/panel.css'), '.g-go-1') !== false);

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

// ------------------------------------------------------------------ one visitor: what speaks for what, what stopped them
$vr = function ($act, $rs, $more = array()) use ($NOW) { return $more + array('ts' => $NOW, 'act' => $act, 'rs' => $rs, 'p' => '/product/1', 'q' => ''); };
$vrows = array($vr('403', array('RULE:r-scr'), array('tok' => 'v')), $vr('403', array('RULE:r-scr'), array('tok' => 'v', 'p' => '/checkout/pay')), $vr('allow', array(), array('cap' => 'ok')));
$st = gp_stoppers($vrows, 'admin');
t_ok('a visitor: what stopped them is the rule, with its name, a link to it and the count', count($st) === 1 && $st[0]['stopped'] === 2 && strpos($st[0]['name'], 'Rule r-scr') !== false && $st[0]['href'] === 'index.php?r=rules&edit=r-scr');
t_ok('a visitor: a role that may not open the rule gets its name without a link', gp_stoppers($vrows, 'demo')[0]['href'] === '');
$sg = gp_visitor_signs($vrows);
$sg_text = implode(' | ', array_map(function ($x) { return $x[2] . ' ' . $x[4]; }, $sg));
t_ok('a visitor: the valid cookie, the solved CAPTCHA and the checkout speak for a person; the rule that stopped them is not repeated as a sign',
	count($sg) === 3 && count(array_filter($sg, function ($x) { return $x[0] === 'g-ok'; })) === 3 && strpos($sg_text, gp_t('sign_cookie') . ' 2') !== false && strpos($sg_text, 'r-scr') === false);
$others = gp_stoppers(array($vr('429', array()), $vr('429', array('DEV_DAY')), $vr('challenge', array()), $vr('403', array('IPL_BLOCK:gone')), $vr('403', array('OVR_DENY'))), 'admin');
$keys = array_column($others, 'key'); sort($keys);
t_ok('a visitor: limits, the browser check, a deleted list (no link) and a temporary decision are each named', $keys === array('check', 'decision', 'limit:day', 'limit:minute', 'list:gone')
	&& $others[array_search('list:gone', array_column($others, 'key'), true)]['href'] === '');

// ------------------------------------------------------------------ "Ready to switch on" needs evidence (2026.12.23)
// The reported case: 60 visitors from Google search, Chrome on one mobile network, one product page each, no cookie. The scraper case is
// opened, the default (a CAPTCHA rule in test mode) is taken, and 40 more such visitors arrive. $mode: what the browser check did to
// those 40: 'off' (not shown: test mode), 'pass' (shown, and they passed), 'fail' (shown, nobody passed).
function search_scenario($name, $mode, array $extra = array()) {
	global $dir, $REDIS_PORT, $ROOT, $CHROME, $PRODUCT, $NOW;
	@mkdir($dir . '/logs-' . $name);
	cfg_write($dir . '/cfg-' . $name . '.php', $dir . '/logs-' . $name, $dir . '/data', $REDIS_PORT, $ROOT);
	putenv('GV_CONFIG=' . $dir . '/cfg-' . $name . '.php');
	putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex-' . $name . '.sqlite');
	putenv('GV_RULES=' . $dir . '/data/rules-' . $name . '.json');
	$visit = function ($i, $ago, array $f = array()) use ($CHROME, $PRODUCT) {
		return row($ago, $f + array('ip' => '5.' . (100 + intdiv($i, 200)) . '.' . ($i % 200) . '.9', 'ua' => $CHROME, 'asn' => 197207, 'sc' => 0, 'esc' => 0,
			'p' => $PRODUCT . '-s' . $i, 'ref' => 'www.google.com'));
	};
	$rows = array();
	for ($i = 0; $i < 60; $i++) { $rows[] = $visit($i, 7000 - $i); }
	write_days($dir . '/logs-' . $name, $rows);
	gp_lx_run(array('budget' => 0));
	$lx = gp_lx_state(true);
	$g = gp_groups_compute($lx);
	$cases = gp_cases(array('groups' => $g['groups'], 'role' => 'admin'));
	$group = null;
	foreach ($cases as $c) { if ($c['kind'] === 'group') { $group = $c; } }
	if ($group === null) { return null; }
	$default = array_keys(gp_case_choices($group, 'admin'))[0];
	gp_case_decide($group, $default, 'admin', 'admin', '127.0.0.1');
	$rule = gp_rules_state()['rules'][0];
	$sh = array('SH_RULE:' . $rule['id']);
	for ($i = 60; $i < 100; $i++) {
		if ($mode === 'off') { $rows[] = $visit($i, 3000 - $i, array('act' => 'challenge', 'sh' => 1, 'rs' => $sh)); continue; }
		$rows[] = $visit($i, 3000 - $i, array('act' => 'challenge', 'sh' => 0, 'rs' => $sh));
		if ($mode === 'pass') { $rows[] = $visit($i, 2990 - $i, array('act' => 'allow', 'tok' => 'v', 'dev' => 'd' . $i, 'rs' => $sh)); }
	}
	foreach ($extra as $f) { $rows[] = row(2000, $f + array('rs' => $sh, 'ua' => $CHROME, 'asn' => 197207, 'act' => 'allow', 'sh' => 1)); }
	write_days($dir . '/logs-' . $name, $rows);
	gp_lx_run(array('budget' => 0));
	$lx = gp_lx_state(true);
	// The numbers of the snapshot (analyzer/snapshot.py: readiness): matches, and the share that had passed the check.
	$d7 = 0; $tok = 0;
	foreach ($rows as $r) { if (in_array($sh[0], $r['rs'], true)) { $d7++; $tok += $r['tok'] === 'v' ? 1 : 0; } }
	$hits = array('h24' => $d7, 'd7' => $d7, 'ips' => 40, 'devs' => 0, 'tok' => round(100 * $tok / $d7, 1));
	$ev = gp_ready_compute($lx);
	$cs = gp_cases(array('snapshot' => array('dash' => array('readiness' => array('rules' => array($rule['id'] => $hits), 'lists' => array()))),
		'ready' => $ev, 'rules' => array($rule), 'role' => 'admin'));
	$case = null;
	foreach ($cs as $c) { if ($c['kind'] === 'ready') { $case = $c; } }
	return array('lx' => $lx, 'rule' => $rule, 'hits' => $hits, 'ev' => gp_ready_of($ev, 'rules', $rule), 'case' => $case, 'group' => $group, 'default' => $default);
}
function first_choice($case) { return $case === null ? '' : array_keys(gp_case_choices($case, 'admin'))[0]; }
function said(array $lines, $part) { return (bool)preg_grep('/' . preg_quote($part, '/') . '/', $lines); }

$off = search_scenario('off', 'off');
t_ok('search visitors with one page each still open the scraper case (no reliable signal tells them apart)', $off !== null && $off['default'] === 'captcha');
$notes = gp_case_group_notes($off['group']['data'], array('n' => 50, 'search' => 50));
t_ok('... and the case says so, with how many name a search engine', in_array(gp_t('case_note_search'), $notes, true) && said($notes, '50 of the newest 50'));
putenv('GV_CONFIG=' . $dir . '/cfg-off.php'); putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex-off.sqlite'); $lx_off = gp_lx_state(true);
$refs = gp_case_group_refs($lx_off, $off['group']['data']);
t_ok('the search referrers are read from the original log lines', $refs !== null && $refs['n'] === 50 && $refs['search'] === 50);
t_ok('a search engine host, and only that', gp_case_search_host('www.google.com') && gp_case_search_host('google.de') && gp_case_search_host('search.yahoo.com')
	&& !gp_case_search_host('google.example.com') && !gp_case_search_host('notgoogle.com') && !gp_case_search_host(''));

t_ok('browser check off: 40 matches without a cookie are NOT "ready to switch on"', $off['hits']['tok'] == 0 && gp_dash_ready_hint($off['hits'], '', $off['ev'])[0] === 'unknown');
t_ok('... the case is "not known", says the check was never shown, and "Keep testing" is the default', $off['case'] !== null && $off['case']['data']['state'] === 'unknown'
	&& $off['case']['title'] === gp_t('case_unsure_t') && first_choice($off['case']) === 'wait' && in_array(gp_t('ready_u_nocheck'), $off['case']['data']['lines']['unknown'], true));
$f = $off['case']['data']['lines']['facts'];
t_ok('... and shows the four things to know: requests per address, the check, basket and checkout, scores', count($f) === 4 && said($f, '1.0 per address')
	&& said($f, 'not shown') && said($f, gp_t('ready_f_shop_none')) && said($f, 'up to 0 of 100'));
t_ok('without the search index nothing is called ready', gp_dash_ready_hint($off['hits'], '', null)[0] === 'unknown' && gp_ready_of(null, 'rules', $off['rule']) === null);
$sel = $off['case']['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($off['case']); $lx = null;
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('the case page: "not known", the evidence for and against, "Keep testing" ticked', strpos($page, 'data-case-state="unknown"') !== false && strpos($page, 'data-case-unknown') !== false
	&& strpos($page, 'data-case-facts') !== false && strpos($page, 'name="choice" value="wait" checked') !== false && strpos($page, gp_t('case_h_ready_rule')) === false);

$pass = search_scenario('pass', 'pass');
t_ok('browser check on, the visitors pass it: "review", never ready', $pass !== null && gp_dash_ready_hint($pass['hits'], '', $pass['ev'])[0] === 'review' && $pass['ev']['check'] !== 'no' && $pass['ev']['passed'] === 40);
t_ok('... a rule made from a group case still gets its follow-up: a warning, "Keep testing" first', $pass['case'] !== null && $pass['case']['data']['state'] === 'review' && first_choice($pass['case']) === 'wait');

$fail = search_scenario('fail', 'fail');
t_ok('browser check on and shown to them, nobody passes: ready, "Switch it on" first', $fail !== null && $fail['ev']['check'] === 'yes' && $fail['ev']['asked'] === 40 && $fail['ev']['passed'] === 0
	&& $fail['case'] !== null && $fail['case']['data']['state'] === 'ready' && first_choice($fail['case']) === 'enforce' && said($fail['case']['data']['lines']['bot'], 'none passed'));

$shop = search_scenario('shop', 'fail', array(array('ip' => '5.200.1.1', 'p' => '/cart', 'sc' => 0)));
t_ok('one matched visitor at the basket with a low score: "review", whatever the check says', $shop !== null && $shop['ev']['shoppers'] === 1
	&& gp_dash_ready_hint($shop['hits'], '', $shop['ev'])[0] === 'review' && said($shop['case']['data']['lines']['people'], 'basket or checkout'));

$ev = array('n' => 40, 'visitors' => 40, 'ips' => 40, 'asked' => 0, 'passed' => 0, 'checked' => 0, 'check' => 'no', 'shoppers' => 0, 'scored' => 40, 'hi' => 36, 'score' => 45);
$h = array('d7' => 40, 'tok' => 0);
t_ok('requests that lack what a real browser sends are evidence on their own', gp_dash_ready_hint($h, '', $ev)[0] === 'ready'
	&& gp_dash_ready_hint($h, '', array('hi' => 31) + $ev)[0] === 'unknown');
$ask = array('asked' => 40, 'checked' => 40, 'check' => 'yes', 'hi' => 0) + $ev;
t_ok('the check counts only when it was shown to enough of them', gp_dash_ready_hint($h, '', $ask)[0] === 'ready'
	&& gp_dash_ready_hint($h, '', array('asked' => GP_READY_MIN_ASKED - 1) + $ask)[0] === 'unknown'
	&& gp_dash_ready_hint($h, '', array('check' => 'part', 'asked' => 12, 'checked' => 12) + $ask)[0] === 'unknown'
	&& gp_dash_ready_hint($h, '', array('passed' => 2) + $ask)[0] === 'unknown');

// Back to the first fixture for anything that follows.
putenv('GV_CONFIG=' . $dir . '/cfg.php'); putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite'); putenv('GV_RULES=' . $dir . '/data/rules.json');

// ------------------------------------------------------------------ the counting happens in a job, pages only read (2026.12.24)
$lx = gp_lx_state(true);
$derived = array($dir . '/data/groups.json', $dir . '/data/ready.json');
foreach ($derived as $f) { @unlink($f); }
$gr = gp_groups($lx);
t_ok('no result yet: a page gets "not known yet" and computes nothing', $gr !== null && $gr['at'] === 0 && $gr['groups'] === null
	&& gp_ready_evidence($lx) === false && !is_file($derived[0]) && !is_file($derived[1]));
t_ok('... nothing is called ready then', gp_ready_of(false, 'rules', array('id' => 'r-x')) === false && gp_dash_ready_hint(array('d7' => 40, 'tok' => 0), '', false)[0] === 'unknown'
	&& in_array(gp_t('ready_u_later'), gp_ready_lines(array('d7' => 40, 'tok' => 0), '', false)['unknown'], true));
$lock = fopen($dir . '/data/derived.lock', 'c');
flock($lock, LOCK_EX);
$d = gp_derive($lx);
t_ok('only one process counts at a time: while another holds the lock nothing is counted or written', $d['busy'] === true && $d['ran'] === array() && !is_file($derived[0]) && !is_file($derived[1]));
flock($lock, LOCK_UN); fclose($lock);
$d = gp_derive($lx);
$gr = gp_groups($lx); $ev = gp_ready_evidence($lx);
t_ok('the job counts both and stores them, private', $d['ran'] === array('groups', 'test rules') && $d['error'] === '' && is_array($gr['groups']) && $gr['at'] > 0 && is_array($ev) && $ev['@at'] > 0
	&& (fileperms($derived[0]) & 0777) === 0600 && (fileperms($derived[1]) & 0777) === 0600);
t_ok('... and not again before it is due', gp_derive($lx)['ran'] === array() && gp_derive($lx, time() + GP_GROUPS_TTL + 1)['ran'] === array('groups', 'test rules'));
t_ok('a rule changed after the count is "not known yet", an older one with no matches is counted as none',
	gp_ready_of($ev, 'rules', array('id' => 'r-new', 'updated_at' => $ev['@at'] + 5)) === false && gp_ready_of($ev, 'rules', array('id' => 'r-old', 'updated_at' => $ev['@at'] - 100))['n'] === 0);
t_ok('a result is called old only after GP_DERIVED_OLD', gp_derived_age(time() - 60) === 0 && gp_derived_age(time() - GP_DERIVED_OLD - 60) >= GP_DERIVED_OLD);

// ------------------------------------------------------------------ "switch the browser check on" only where it could teach something
$learn = function ($ev) { return gp_ready_lines(array('d7' => 40, 'tok' => 0), '', $ev)['learn']; };
$base = array('n' => 40, 'visitors' => 40, 'ips' => 40, 'passed' => 0, 'shoppers' => 0, 'scored' => 40, 'hi' => 0, 'score' => 5);
t_ok('the advice to switch the check on: shown to nobody or too few yes; shown to all of them no',
	$learn(array('asked' => 0, 'checked' => 0, 'check' => 'no') + $base) === true && $learn(array('asked' => 3, 'checked' => 3, 'check' => 'yes') + $base) === true
	&& $learn(array('asked' => 40, 'checked' => 40, 'check' => 'yes', 'passed' => 40) + $base) === false && $learn(false) === false && $learn(null) === false);
t_ok('an IP list switch carries an Undo like a rule switch', gp_undo_valid(gp_undo('iplists', array('do' => 'set', 'id' => 'l1', 'enabled' => '1', 'mode' => 'monitor'))) !== null);

echo "PASS " . $PASS . "  FAIL " . $FAIL . "\n";
exit($FAIL === 0 ? 0 : 1);
