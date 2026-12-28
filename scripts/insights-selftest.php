<?php
// Self-test of what Overview, Traffic's Groups and the Cases page work out (panel/insights.php, panel/cases.php), in a temporary
// directory with a real search index and a throwaway redis-server:
//   product and category pages recognised from the first part of the path, whatever follows (percent-encoded Persian slugs); said
//   clearly when product pages are not recognised; wrong-block cases only above the thresholds; the chart without the running hour;
//   On / Test / Off of a rule; deciding a case and Undo; Undo of a temporary decision and the Undo a message carries;
//   2026.12.26: page visits instead of log rows, networks looked up in the GeoIP tables, a browser spread over a country, who is a likely
//   customer, the limit named by its window, CAPTCHA pages and wrong answers;
//   2026.12.35: groups that are already stopped, both limits in both directions; confirmed customers matched by a monitored rule.
//   php scripts/insights-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-insights-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/logs-kala', $dir . '/data', $dir . '/analyzer', $dir . '/geo') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63880) + 10;      // scripts/test-all.sh gives every suite its own ports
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
putenv('GV_GEO_DIR=' . $dir . '/geo');       // empty until the GeoIP fixture below: the checkout's own geo/ never changes a result
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'iplists', 'feeds', 'shell', 'insights', 'cases') as $f) {
	require_once $ROOT . '/panel/' . $f . '.php';
}
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond, $detail = '') { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n"; } }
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
// $append: more lines after those already there. A file the index has read may only grow, as the guard's logs do: the index goes on from its byte offset.
function write_days($logs, array $rows, $append = false) {
	$by = array();
	foreach ($rows as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
	foreach ($by as $day => $lines) { file_put_contents($logs . '/guard-' . $day . '.jsonl', implode("\n", $lines) . "\n", $append ? FILE_APPEND : 0); }
}

// The shop's ordinary visitors, whom every group is compared with (2026.12.38): 150 people who passed the check, three product pages each, the
// popular ones far more often than the others (Zipf, 0.9 on 2,000 products). Five share a User-Agent, so none of them is a listed group.
function shoppers() {
	static $sum = null;
	if ($sum === null) { $sum = array(0.0); for ($i = 1; $i <= 2000; $i++) { $sum[$i] = $sum[$i - 1] + pow($i, -0.9); } }
	$rows = array();
	for ($i = 0; $i < 150; $i++) {
		for ($j = 0, $n = 0, $had = array(); $n < 3; $j++) {
			$x = hexdec(substr(md5('shopper' . $i . '.' . $j), 0, 8)) / 0xffffffff * $sum[2000];
			for ($p = 1; $sum[$p] < $x; $p++) { }
			if (isset($had[$p])) { continue; }
			$had[$p] = true; $n++;
			$rows[] = row(40000 - $i * 60 - $j, array('ip' => '5.77.' . $i . '.9', 'ua' => 'Shopper/' . intdiv($i, 5), 'cc' => 'IR', 'asn' => 197207, 'tok' => 'v', 'dev' => 'shopper' . $i, 'p' => '/product/liked-' . $p));
		}
	}
	return $rows;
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
write_days($dir . '/logs', array_merge($rows, shoppers()));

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
	&& $ch['captcha'][2] === gp_t('cb_test') && strpos($ch['captcha'][1], '70 page views from 70 IPs') !== false);
$r = gp_case_decide($sc, 'captcha', 'admin', 'admin', '127.0.0.1');
$made = gp_rules_state()['rules'];
t_ok('the rule starts in test mode, and the message says what it would have matched', $r[0] && count($made) === 1 && $made[0]['mode'] === 'monitor' && $made[0]['enabled']
	&& strpos($r[1], 'monitor mode') !== false && strpos($r[1], '70 page views') !== false);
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
t_ok('only basket use speaks for this visitor: "Possible customer (not confirmed)", and "Keep the block" is the preselected choice',
	array_keys($ch) === array('keep', 'let_test', 'allow') && !gp_case_choices($case, 'operator') && $case['data']['confirmed'] === 0
	&& $case['title'] === gp_t('case_maybe_t') && $case['tone'] === 'warn' && strpos($case['text'], 'possible customer (not confirmed)') !== false);
t_ok('... its "Keep the block" says what it does, not that the visitors were bots', $ch['keep'][1] === gp_t('cc_keep_x') && stripos($ch['keep'][1], 'bots') === false
	&& stripos($ch['keep'][1], 'snoozed for 7 days') !== false);
$sel = $case['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($case);
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('... the alert page says so too: not confirmed, what can be faked, "Keep the block" ticked, no "Likely customer"', strpos($page, 'data-case-proof="unconfirmed"') !== false
	&& strpos($page, gp_e(gp_t('case_ev_fakeable'))) !== false && strpos($page, 'name="choice" value="keep" checked') !== false && strpos($page, gp_t('case_ev_customer')) === false);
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
$vrows = array($vr('403', array('RULE:r-scr'), array('tok' => 'v')), $vr('403', array('RULE:r-scr'), array('tok' => 'v', 'p' => '/checkout/pay')), $vr('allow', array(), array('cap' => 'ok', 'p' => '/checkout/pay')));
$st = gp_stoppers($vrows, 'admin');
t_ok('a visitor: what stopped them is the rule, with its name, a link to it and the count', count($st) === 1 && $st[0]['stopped'] === 2 && strpos($st[0]['name'], 'Rule r-scr') !== false && $st[0]['href'] === 'index.php?r=rules&edit=r-scr');
t_ok('a visitor: a role that may not open the rule gets its name without a link', gp_stoppers($vrows, 'demo')[0]['href'] === '');
$sg = gp_visitor_signs($vrows);
$sg_text = implode(' | ', array_map(function ($x) { return $x[2] . ' ' . $x[4]; }, $sg));
t_ok('a visitor: only the solved CAPTCHA speaks for a person; the valid cookie and the checkout are weak signs, listed after it; the rule that stopped them is not repeated as a sign',
	count($sg) === 3 && $sg[0][0] === 'g-ok' && $sg[0][2] === gp_t('sign_captcha') && $sg[1][0] === '' && $sg[1][1] === gp_t('sign_weak') && $sg[2][0] === ''
	&& strpos($sg_text, gp_t('sign_cookie') . ' 2') !== false && strpos($sg_text, 'r-scr') === false);
$adds = array();
for ($i = 0; $i < 20; $i++) { $adds[] = $vr('allow', array(), array('ts' => $NOW + $i, 'p' => '/index.php', 'q' => 'route=checkout/cart/add', 'm' => 'POST', 'ip' => '203.0.113.9', 'ua' => 'x')); }
$fs = gp_visitor_signs($adds);
t_ok('a visitor who floods the basket: a sign of automation, never a sign of a person', $fs[0][0] === 'g-bad' && $fs[0][2] === sprintf(gp_t('sign_flood'), '20')
	&& !array_filter($fs, function ($x) { return $x[0] === 'g-ok'; }));
t_ok('a visitor: a checkout that was only stopped or checked is no sign of a person',
	!preg_grep('/checkout/i', array_column(gp_visitor_signs(array($vr('403', array(), array('p' => '/checkout')), $vr('challenge', array(), array('p' => '/checkout')))), 2)));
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
	write_days($dir . '/logs-' . $name, array_merge($rows, shoppers()));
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
	$rows = array();                                 // what arrives after the rule was made
	for ($i = 60; $i < 100; $i++) {
		if ($mode === 'off') { $rows[] = $visit($i, 3000 - $i, array('act' => 'challenge', 'sh' => 1, 'rs' => $sh)); continue; }
		$rows[] = $visit($i, 3000 - $i, array('act' => 'challenge', 'sh' => 0, 'rs' => $sh));
		if ($mode === 'pass') { $rows[] = $visit($i, 2990 - $i, array('act' => 'allow', 'tok' => 'v', 'dev' => 'd' . $i, 'rs' => $sh)); }
	}
	foreach ($extra as $f) { $rows[] = row(2000, $f + array('rs' => $sh, 'ua' => $CHROME, 'asn' => 197207, 'act' => 'allow', 'sh' => 1)); }
	write_days($dir . '/logs-' . $name, $rows, true);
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
t_ok('... and shows the four things to know: requests per address, the check, basket and checkout, scores', count($f) === 4 && said($f, '1.0 per IP')
	&& said($f, 'not served') && said($f, gp_t('ready_f_shop_none')) && said($f, 'up to 0 of 100'));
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
t_ok('one matched visitor at the basket with a low score is a possible customer: it does not block "ready", and the panel warns about it', $shop !== null && $shop['ev']['possible'] === 1
	&& gp_dash_ready_hint($shop['hits'], '', $shop['ev'])[0] === 'ready' && said($shop['case']['data']['lines']['people'], 'basket or checkout')
	&& $shop['case']['data']['lines']['warn'] !== '' && $shop['ev']['possible_ips'] === array('5.200.1.1'));
t_ok('... so "Keep monitoring" is the preselected choice (2026.12.32), "Activate it" stays one click away', array_keys(gp_case_choices($shop['case'], 'admin')) === array('wait', 'enforce')
	&& gp_case_choices($shop['case'], 'admin')['wait'][1] === gp_t('cc_wait_unsure_x'));
$sel = $shop['case']['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($shop['case']); $lx = null;
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('... the warning is on the alert page, and "Keep monitoring" is the ticked one', strpos($page, 'data-case-possible') !== false && strpos($page, gp_e($shop['case']['data']['lines']['warn'])) !== false
	&& strpos($page, 'name="choice" value="wait" checked') !== false && substr_count($page, 'checked') === 1);
// The link under the warning, followed as Traffic reads it: the requests of that visitor, and nobody else's.
$followed = function ($page) {                                    // one array(addresses asked for, addresses shown) per link
	$out = array(); $was = $_GET;
	preg_match_all('/data-case-look>.*?<\/p>/s', $page, $p);
	preg_match_all('/href="index\.php\?([^"]+)"/', $p[0][0] ?? '', $m);
	foreach ($m[1] as $qs) {
		parse_str(htmlspecialchars_decode($qs, ENT_QUOTES), $_GET);
		$res = gp_lxs_page(gp_logs_filter_from_request(), $_GET, gp_lx_state(true))['res'];
		$seen = array_values(array_unique(array_column($res['rows'], 'ip'))); sort($seen);
		$ask = explode(',', $_GET['ip']); sort($ask);
		$out[] = array($ask, $seen, $_GET['r']);
	}
	$_GET = $was;
	return $out;
};
$got = $followed($page);
t_ok('... its link opens the requests of that possible customer in Traffic', count($got) === 1 && $got[0] === array(array('5.200.1.1'), array('5.200.1.1'), 'logs')
	&& strpos($page, gp_t('ready_look')) !== false);
t_ok('... and the title does not call it safe: it asks to check the possible customers first', strpos($page, gp_e(sprintf(gp_t('case_h_ready_warn_rule'), $shop['case']['data']['item']['name']))) !== false && strpos($page, 'looks safe') === false);
t_ok('... and basket use is never shown as a sign of real users', strpos($page, gp_t('case_ev_people')) === false && strpos($page, gp_e($shop['case']['data']['lines']['weak'][0])) === false);
$many = array();
for ($i = 1; $i <= 5; $i++) { $many[] = array('ip' => '5.200.2.' . $i, 'p' => '/cart', 'sc' => 0); }
$lots = search_scenario('shopmany', 'fail', $many);
t_ok('5 possible customers among 45 matched visitors are not "a few": "review"', $lots !== null && $lots['ev']['possible'] === 5
	&& gp_dash_ready_hint($lots['hits'], '', $lots['ev'])[0] === 'review' && $lots['case']['data']['state'] === 'review');
$many = array();
for ($i = 1; $i <= 45; $i++) { $many[] = array('ip' => '5.200.3.' . $i, 'p' => '/cart', 'sc' => 0); }
$many[] = array('ip' => '5.200.3.45', 'p' => '/product/again', 'sc' => 0);         // the one with most matched requests
$big = search_scenario('shopbig', 'fail', $many);
$sel = $big['case']['id']; $cases = array($big['case']);
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
$got = $followed($page);
$linked = array(); foreach ($got as $x) { $linked = array_merge($linked, $x[0]); }
t_ok('45 possible customers: 40 are linked, in parts of 8 that the IP filter takes whole, the busiest first, and the page says so', count($got) === 5 && count(array_unique($linked)) === 40
	&& !array_filter($got, function ($x) { return $x[0] !== $x[1]; }) && $big['ev']['possible_ips'][0] === '5.200.3.45' && $big['ev']['possible_ips_n'] === 45
	&& strpos($page, gp_e(sprintf(gp_t('ready_look_part'), '1', '8'))) !== false && strpos($page, gp_e(sprintf(gp_t('ready_look_capped'), '40', '45'))) !== false);

$ev = array('n' => 40, 'visitors' => 40, 'ips' => 40, 'asked' => 0, 'passed' => 0, 'checked' => 0, 'check' => 'no', 'possible' => 0, 'flooders' => 0, 'flood_n' => 0, 'scored' => 40, 'hi' => 36, 'score' => 45);
$h = array('d7' => 40, 'tok' => 0);
t_ok('requests that lack what a real browser sends are evidence on their own', gp_dash_ready_hint($h, '', $ev)[0] === 'ready'
	&& gp_dash_ready_hint($h, '', array('hi' => 31) + $ev)[0] === 'unknown');
$ask = array('asked' => 40, 'checked' => 40, 'check' => 'yes', 'hi' => 0) + $ev;
t_ok('the check counts only when it was shown to enough of them', gp_dash_ready_hint($h, '', $ask)[0] === 'ready'
	&& gp_dash_ready_hint($h, '', array('asked' => GP_READY_MIN_ASKED - 1) + $ask)[0] === 'unknown'
	&& gp_dash_ready_hint($h, '', array('check' => 'part', 'asked' => 12, 'checked' => 12) + $ask)[0] === 'unknown'
	&& gp_dash_ready_hint($h, '', array('passed' => 2) + $ask)[0] === 'unknown');
t_ok('possible customers ask for a look only from ' . GP_READY_POSSIBLE_MIN . ' and ' . (100 * GP_READY_POSSIBLE) . ' % of the visitors',
	gp_dash_ready_hint($h, '', array('possible' => 2) + $ev)[0] === 'ready' && gp_dash_ready_hint($h, '', array('possible' => 3) + $ev)[0] === 'review'
	&& gp_dash_ready_hint($h, '', array('possible' => 3, 'visitors' => 61) + $ev)[0] === 'ready');
t_ok('a rule whose requests come from basket flooders has positive evidence of automation; a few flooded requests are not enough',
	gp_dash_ready_hint($h, '', array('hi' => 0, 'flooders' => 1, 'flood_n' => 32) + $ev)[0] === 'ready'
	&& gp_dash_ready_hint($h, '', array('hi' => 0, 'flooders' => 1, 'flood_n' => 31) + $ev)[0] === 'unknown'
	&& said(gp_ready_lines($h, '', array('hi' => 0, 'flooders' => 1, 'flood_n' => 36) + $ev)['bot'], 'flooded the basket'));

// Back to the first fixture for anything that follows.
putenv('GV_CONFIG=' . $dir . '/cfg.php'); putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite'); putenv('GV_RULES=' . $dir . '/data/rules.json');
putenv('GV_CONFIG=' . $dir . '/cfg.php'); putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex.sqlite'); putenv('GV_RULES=' . $dir . '/data/rules.json');

// ------------------------------------------------------------------ 2026.12.26: page visits, networks, countries
require_once $ROOT . '/scripts/geo-fixture.php';
// Addresses: 5/8 Iran (AS197207), 72/8 the United States (AS64512 by lookup), 198.18/15 nothing known.
file_put_contents($dir . '/geo/country.bin', gf_pack(1, array(array_merge(gf_cidr4('5.0.0.0/8'), array('IR')), array_merge(gf_cidr4('72.0.0.0/8'), array('US'))), array()));
file_put_contents($dir . '/geo/asn.bin', gf_pack(2, array(array_merge(gf_cidr4('5.0.0.0/8'), array(197207)), array_merge(gf_cidr4('72.0.0.0/8'), array(64512))), array()));
gv_geo_state(true);
// Point the config, the index and the rules at a fresh place and index $rows there.
function scenario($name, array $rows, array $limits = array()) {
	global $dir, $REDIS_PORT, $ROOT;
	@mkdir($dir . '/logs-' . $name);
	cfg_write($dir . '/cfg-' . $name . '.php', $dir . '/logs-' . $name, $dir . '/data', $REDIS_PORT, $ROOT);
	if ($limits) { file_put_contents($dir . '/cfg-' . $name . '.php', str_replace('return $c;', "\$c['limits'] = " . var_export($limits, true) . '; return $c;', file_get_contents($dir . '/cfg-' . $name . '.php'))); }
	putenv('GV_CONFIG=' . $dir . '/cfg-' . $name . '.php');
	putenv('GV_LOGINDEX_DB=' . $dir . '/data/logindex-' . $name . '.sqlite');
	putenv('GV_RULES=' . $dir . '/data/rules-' . $name . '.json');
	write_days($dir . '/logs-' . $name, $rows);
	gp_lx_run(array('budget' => 0, 'backfill' => true));              // the days before yesterday too: the main country is a week's
	return gp_lx_state(true);
}
// The shop's ordinary week: a few Iranian visitors on each of the six days before, each on a network of its own (2026.12.32: the main
// country is the one with the most networks on a typical day, so a fixture of one day would be the scraper's).
function home_week() {
	$rows = array();
	for ($d = 1; $d <= 6; $d++) {
		for ($i = 0; $i < 3; $i++) { $rows[] = row($d * 86400 + 600 + $i, array('ip' => '5.200.' . ($d * 4 + $i) . '.1', 'cc' => 'IR', 'asn' => 197207, 'p' => '/', 'ua' => 'HomeBrowser/' . $i)); }
	}
	return array_merge($rows, shoppers());
}
// One visit to a product as the log holds it: the check page, the accepted answer (written before the GeoIP lookup: no cc, no asn), the
// page, then the two calls the page makes. $aj: false = a log without the AJAX flag.
function visit($ago, $ip, $ua, $cc, $asn, $product, $aj = true) {
	$who = array('ip' => $ip, 'ua' => $ua, 'cc' => $cc, 'asn' => $asn);
	$page = array('p' => '/product/item-' . $product, 'q' => '');
	$issued = row($ago - 1, array('ip' => $ip, 'ua' => $ua, 'm' => 'POST', 'act' => 'token_issued', 'tok' => 'v', 'dev' => 'd' . $ip) + $page);
	unset($issued['cc'], $issued['asn']);
	$rows = array(row($ago, $who + $page + array('act' => 'challenge', 'tok' => 'm')), $issued, row($ago - 2, $who + $page + array('tok' => 'v', 'dev' => 'd' . $ip)));
	foreach (array('product/product/review', 'product/question/question_list') as $route) {
		$rows[] = row($ago - 3, $who + array('p' => '/index.php', 'q' => 'route=' . $route . '&product_id=' . $product, 'aj' => 1, 'nav' => 0, 'tok' => 'v', 'dev' => 'd' . $ip));
	}
	if (!$aj) { foreach ($rows as &$r) { unset($r['aj']); } unset($r); }
	return $rows;
}
$LINUX = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36';
$ISPS = array(7922, 701, 20115, 7018, 22773, 209, 6079, 11351);
$rows = home_week();
// The missed scraper: 400 US addresses on 8 home networks, one exact browser, a different product each.
for ($i = 0; $i < 400; $i++) { $rows = array_merge($rows, visit(9000 - $i, '72.' . intdiv($i, 200) . '.' . ($i % 200) . '.3', $LINUX, 'US', $ISPS[$i % 8], 1000 + $i)); }
// A campaign: 300 visitors of one Iranian mobile network open 3 products from Instagram.
for ($i = 0; $i < 300; $i++) { $rows = array_merge($rows, visit(8000 - $i, '5.' . intdiv($i, 200) . '.' . ($i % 200) . '.4', $INSTA, 'IR', 197207, 1 + $i % 3)); }
for ($i = 0; $i < 5; $i++) { $rows[] = row(7000 - $i, array('ip' => '5.9.9.' . $i, 'cc' => 'IR', 'asn' => 197207, 'p' => '/index.php', 'q' => 'route=checkout/checkout', 'tok' => 'v')); }
$lx = scenario('spread', $rows);
$g = gp_groups_compute($lx);
$by = array();
foreach ($g['groups'] as $x) { $by[$x['by'] . ':' . $x['ua'] . ':' . ($x['by'] === 'cc' ? $x['cc'] : $x['asn'])] = $x; }
$us = $by['cc:' . $LINUX . ':US'] ?? null;
$ir = $by['net:' . $INSTA . ':197207'] ?? null;
t_ok('one address opening one product is one visit, whatever the check, the accepted answer and the two AJAX calls add',
	$us !== null && $us['n'] === 400 && $us['ips'] === 400 && $us['pages'] === 400 && $us['shop'] === 400 && $us['product'] == 1 && $us['in'] === 400 && $us['tok'] === 400
	&& $ir !== null && $ir['n'] === 300 && $ir['ips'] === 300 && $ir['pages'] === 3);
t_ok('a row without an address network (the accepted answer) makes no "unknown network" group', !preg_grep('/^net:.*:0$/', array_keys($by)));
t_ok('the shop\'s main country is the one with the most networks on a typical day, here chosen automatically', $g['main'] === 'IR' && $g['main_set'] === false
	&& !isset($by['cc:' . $INSTA . ':IR']));
t_ok('the US browser spread over 8 networks is one suspicious group for its country', $us !== null && $us['sus'] && $us['nets'] === 8);
$cases = gp_cases(array('groups' => $g['groups'], 'main' => $g['main'], 'role' => 'admin'));
$groupcases = array_values(array_filter($cases, function ($c) { return $c['kind'] === 'group'; }));
t_ok('... and one case, not one per network', count($groupcases) === 1 && $groupcases[0]['data']['by'] === 'cc'
	&& $groupcases[0]['text'] === sprintf(gp_t('case_scraper_cc_x'), '400', 'United States', '8', 'Chrome 159, Linux'));
t_ok('300 visitors of one Iranian mobile network opening 3 products from Instagram: no case', $ir !== null && !$ir['sus']);
t_ok('the suspected visits are counted once', gp_groups_suspected($g['groups'])['n'] === 400);
$sc = $groupcases[0];
t_ok('its choices are a CAPTCHA rule in test mode or watching, no block', array_keys(gp_case_choices($sc, 'admin')) === array('captcha', 'watch'));
t_ok('... it says that passing the JS challenge does not prove a real user', in_array(sprintf(gp_t('case_note_cookie'), '400', '400'), gp_case_group_notes($sc['data']), true)
	&& stripos(gp_t('case_note_cookie'), 'does not prove a real user') !== false);
$ex = gp_case_group_rows($lx, $sc['data'], 3);
t_ok('... its evidence rows are page requests of different addresses, never the accepted answers or the AJAX calls', count($ex) === 3 && strncmp($ex[0]['ip'], '72.', 3) === 0
	&& count(array_unique(array_column($ex, 'ip'))) === 3 && !in_array('token_issued', array_column($ex, 'act'), true) && !array_filter($ex, function ($r) { return strpos($r['p'], '/product/') !== 0; }));
$sel = $sc['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($sc);
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('the case page shows the exact User-Agent, the country, the networks and the main country, and counts every visit that was asked to pass the check',
	strpos($page, gp_e(sprintf(gp_t('case_ev_checked'), '400'))) !== false && strpos($page, $LINUX) !== false && strpos($page, 'United States, 8 networks') !== false
	&& strpos($page, gp_e(sprintf(gp_t('case_ev_abroad'), sprintf(gp_t('main_cc_auto'), 'Iran')))) !== false);
$r = gp_case_decide($sc, 'captcha', 'admin', 'admin', '127.0.0.1');
$made = gp_rules_state()['rules'];
t_ok('the rule: exact User-Agent and country, CAPTCHA, test mode', $r[0] && count($made) === 1 && $made[0]['mode'] === 'monitor' && $made[0]['action'] === 'captcha'
	&& $made[0]['ua'] === array('op' => 'include', 'type' => 'exact', 'values' => array($LINUX)) && $made[0]['country'] === array('op' => 'include', 'type' => 'code', 'values' => array('US')) && $made[0]['asn'] === null);
t_ok('... and the group (nor its networks) is not asked about again', !array_filter(gp_cases(array('groups' => $g['groups'], 'rules' => $made, 'role' => 'admin')), function ($c) { return $c['kind'] === 'group'; }));
$gl = gp_group_of($lx, $INSTA, 197207);
t_ok('the request panel counts page visits too, and says nothing about an unknown network', $gl !== null && $gl['n'] === 300 && $gl['ips'] === 300 && gp_group_of($lx, $INSTA, 0) === null);

// Visitors of one network at home, each on another product: a walk. Basket requests do not change that: any bot sends them.
$rows = array();
for ($i = 0; $i < 80; $i++) { $rows = array_merge($rows, visit(6000 - $i, '5.4.' . $i . '.3', $CHROME, 'IR', 197207, 4000 + $i)); }
$g = gp_groups_compute(scenario('walk', array_merge($rows, shoppers())));
for ($i = 0; $i < 2; $i++) { $rows[] = row(5000 - $i, array('ip' => '5.4.' . $i . '.3', 'ua' => $CHROME, 'cc' => 'IR', 'asn' => 197207, 'p' => '/index.php', 'q' => 'route=checkout/cart', 'tok' => 'v')); }
$buy = gp_groups_compute(scenario('buyers', array_merge($rows, shoppers())));
t_ok('a walk on a main-country network stays suspicious when 2 of its addresses use the basket, and the alert says how many did', $g['main'] === 'IR' && $g['groups'][0]['sus']
	&& $buy['groups'][0]['shoppers'] === 2 && $buy['groups'][0]['sus'] && said(gp_case_group_notes($buy['groups'][0]), '2 of 80 IPs (3%)')
	&& said(gp_case_group_notes($buy['groups'][0]), 'A bot can send these requests'));
for ($i = 2; $i < 80; $i++) { $rows[] = row(5000 - $i, array('ip' => '5.4.' . $i . '.3', 'ua' => $CHROME, 'cc' => 'IR', 'asn' => 197207, 'p' => '/index.php', 'q' => 'route=checkout/cart')); }
for ($i = 0; $i < 80; $i++) { $rows[] = row(4800 - $i, array('ip' => '5.4.' . $i . '.3', 'ua' => $CHROME, 'cc' => 'IR', 'asn' => 197207, 'p' => '/index.php', 'q' => 'route=checkout/checkout')); }
$all = gp_groups_compute(scenario('allfake', array_merge($rows, shoppers())));
t_ok('... also when every address opens the basket and the checkout', $all['groups'][0]['shoppers'] === 80 && $all['groups'][0]['basket_views'] === 160 && $all['groups'][0]['sus']);

// ---- basket use abroad, and rules that already cover a group
$ANDROID = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
$cart = function ($ago, $ip, $ua, $cc, $asn) { return row($ago, array('ip' => $ip, 'ua' => $ua, 'cc' => $cc, 'asn' => $asn, 'p' => '/index.php', 'q' => 'route=checkout/cart', 'tok' => 'v')); };
$home = home_week();                                               // the shop's week: Iran, the main country
for ($i = 0; $i < 20; $i++) { $home[] = $cart(9500 - $i, '5.7.7.' . $i, $CHROME, 'IR', 197207); }
$de = function ($buyers) use ($ANDROID, $cart) {                   // 90 German addresses on 5 networks, one product each
	$rows = array();
	for ($i = 0; $i < 90; $i++) { $rows = array_merge($rows, visit(8000 - $i * 6, '45.1.' . $i . '.3', $ANDROID, 'DE', 61000 + $i % 5, 6000 + $i)); }
	for ($i = 0; $i < $buyers; $i++) { $rows[] = $cart(7000 - $i, '45.1.' . $i . '.3', $ANDROID, 'DE', 61000 + $i % 5); }
	return $rows;
};
$group_cases = function (array $g, array $rules = array()) {
	return array_values(array_filter(gp_cases(array('groups' => $g['groups'], 'main' => $g['main'], 'rules' => $rules, 'role' => 'admin')), function ($c) { return $c['kind'] === 'group'; }));
};
$none = gp_groups_compute(scenario('de0', array_merge($home, $de(0))));
$some = gp_groups_compute(scenario('de9', array_merge($home, $de(9))));
t_ok('90 German addresses on 5 networks, one product each: one alert, with 9 of them at the basket or with none', $some['main'] === 'IR'
	&& count($group_cases($some)) === 1 && $group_cases($some)[0]['data']['shoppers'] === 9 && count($group_cases($none)) === 1 && $group_cases($none)[0]['data']['by'] === 'cc');
$rows = $home;                                                     // one network abroad
for ($i = 0; $i < 60; $i++) { $rows = array_merge($rows, visit(8000 - $i * 6, '72.5.' . $i . '.3', $ANDROID, 'US', $ISPS[0], 7000 + $i)); }
$none = gp_groups_compute(scenario('net0', $rows));
$rows[] = $cart(100, '72.5.1.3', $ANDROID, 'US', $ISPS[0]);
$some = gp_groups_compute(scenario('net1', $rows));
t_ok('a network abroad: 1 basket request in 60 addresses no longer silences it', count($group_cases($none)) === 1 && count($group_cases($some)) === 1);
// Customers behind one VPN: they open the home page, search and the same popular products, and a few use the basket. No alert.
$rows = $home;
for ($i = 0; $i < 90; $i++) {
	$ip = '45.2.' . $i . '.3'; $net = 61000 + $i % 5;
	foreach (array('/', '/product/popular-' . ($i % 12), '/product/popular-' . (($i * 7) % 12)) as $n => $path) { $rows[] = row(8000 - $i * 6 - $n, array('ip' => $ip, 'ua' => $ANDROID, 'cc' => 'DE', 'asn' => $net, 'p' => $path)); }
}
$vpn = gp_groups_compute(scenario('vpn', $rows));
t_ok('customers behind one VPN who open the home page and popular products raise no alert', !$group_cases($vpn) && !array_filter($vpn['groups'], function ($x) { return $x['sus']; }));
// The main country cannot be taken over with basket requests: one scripted browser from 200 US addresses uses the basket everywhere.
$rows = $home;
foreach (array($INSTA, $LINUX, 'Third/1.0') as $n => $ua) { $rows[] = row(9000, array('ip' => '5.8.8.' . $n, 'ua' => $ua, 'cc' => 'IR', 'asn' => 197207, 'p' => '/')); }
for ($i = 0; $i < 200; $i++) {
	$ip = '72.9.' . $i . '.3';
	$rows = array_merge($rows, visit(8000 - $i * 6, $ip, $ANDROID, 'US', $ISPS[$i % 8], 9000 + $i));
	$rows[] = $cart(7000 - $i, $ip, $ANDROID, 'US', $ISPS[$i % 8]);
}
$pois = gp_groups_compute(scenario('poison', $rows));
t_ok('200 scripted addresses with a basket request each do not make their country the main one, and are still one alert', $pois['main'] === 'IR' && count($group_cases($pois)) === 1
	&& $group_cases($pois)[0]['data']['cc'] === 'US');
// 2026.12.32 (review): what costs nothing does not move the automatic choice.
$uas = $rows;                                                      // one US address, 600 requests, each with a different User-Agent
for ($i = 0; $i < 600; $i++) { $uas[] = row(3000 - $i, array('ip' => '72.200.0.7', 'ua' => 'Scripted/' . $i, 'cc' => 'US', 'asn' => $ISPS[0], 'p' => '/')); }
$one_ip = gp_groups_compute(scenario('manyua', $uas));
t_ok('one address with 600 different User-Agents does not take over the main country: the alert stays', $one_ip['main'] === 'IR' && count($group_cases($one_ip)) === 1);
$lan = home_week();                                                // 250 addresses of one /24, on each of the last 7 days
for ($d = 0; $d < 7; $d++) { for ($i = 0; $i < 250; $i++) { $lan[] = row($d * 86400 + 600 + $i, array('ip' => '72.201.0.' . $i, 'ua' => $ANDROID, 'cc' => 'US', 'asn' => $ISPS[0], 'p' => '/')); } }
$one_net = gp_groups_compute(scenario('onenet', $lan));
t_ok('one network with 250 addresses every day counts as one', $one_net['main'] === 'IR');
$v6 = home_week();
for ($d = 0; $d < 7; $d++) { for ($i = 0; $i < 40; $i++) { $v6[] = row($d * 86400 + 600 + $i, array('ip' => sprintf('2001:db8:7:%x::1', $i), 'ua' => $ANDROID, 'cc' => 'US', 'asn' => $ISPS[0], 'p' => '/')); } }
for ($d = 0; $d < 7; $d++) { for ($i = 0; $i < 40; $i++) { $v6[] = row($d * 86400 + 600 + $i, array('ip' => '::ffff:72.202.0.' . $i, 'ua' => $ANDROID, 'cc' => 'US', 'asn' => $ISPS[0], 'p' => '/')); } }
t_ok('... 40 IPv6 addresses of one /48 and 40 IPv4 addresses written as IPv6 in one /24 count as two networks, fewer than the shop\'s three a day',
	gp_groups_compute(scenario('v6', $v6))['main'] === 'IR');
$stopped = home_week();                                            // 200 networks every day, all blocked: nothing was served
for ($d = 0; $d < 7; $d++) { for ($i = 0; $i < 200; $i++) { $stopped[] = row($d * 86400 + 600 + $i, array('ip' => '72.' . $i . '.0.9', 'ua' => $ANDROID, 'cc' => 'US', 'asn' => $ISPS[0], 'p' => '/', 'act' => '403')); } }
t_ok('... nor do 200 networks a day that were all blocked: only served page views count', gp_groups_compute(scenario('stopped', $stopped))['main'] === 'IR');
// The setting wins over all of them, and over real numbers: 200 served networks a day do move the automatic choice (the stated limit).
$big = home_week();
for ($d = 0; $d < 7; $d++) { for ($i = 0; $i < 200; $i++) { $big[] = row($d * 86400 + 600 + $i, array('ip' => '72.' . $i . '.0.9', 'ua' => $ANDROID, 'cc' => 'US', 'asn' => $ISPS[$i % 8], 'p' => '/product/s-' . $d . '-' . $i)); } }
$lx_big = scenario('big', $big);
$auto = gp_groups_compute($lx_big);
$key_auto = gp_groups_key($lx_big);
file_put_contents($dir . '/ov.json', json_encode(array('analyzer.main_country' => 'IR')));
$set = gp_groups_compute($lx_big);
$key_set = gp_groups_key($lx_big);
t_ok('200 served networks a day move the automatic choice to their country; set in Settings, the country stays and they are one alert',
	$auto['main'] === 'US' && $auto['main_set'] === false && !$group_cases($auto) && $set['main'] === 'IR' && $set['main_set'] === true
	&& count($group_cases($set)) === 1 && $group_cases($set)[0]['data']['cc'] === 'US' && $key_set !== $key_auto);
file_put_contents($dir . '/ov.json', json_encode(array('analyzer.main_country' => 'US')));
$lx_pois = scenario('manyua2', $uas);
$forced = gp_groups_compute($lx_pois);
t_ok('... and it wins the other way too: set to US, no US group is made, whatever the traffic says', $forced['main'] === 'US' && $forced['main_set'] === true && !$group_cases($forced)
	&& gp_main_country_words($forced['main'], true) === sprintf(gp_t('main_cc_set'), 'United States'));
unlink($dir . '/ov.json');
$rows = $home;
for ($i = 0; $i < 400; $i++) { $rows = array_merge($rows, visit(9000 - $i, '72.' . intdiv($i, 200) . '.' . ($i % 200) . '.3', $LINUX, 'US', $ISPS[$i % 8], 1000 + $i)); }
for ($i = 0; $i < 2; $i++) { $rows[] = $cart(100 - $i, '72.0.' . $i . '.3', $LINUX, 'US', $ISPS[$i]); }
$us2 = gp_groups_compute(scenario('us2', $rows));
$uc = $group_cases($us2);
t_ok('400 US addresses on 8 networks with 2 at the basket (0.5%) are still exactly one case', count($uc) === 1 && $uc[0]['data']['by'] === 'cc' && $uc[0]['data']['shoppers'] === 2);

$inc = function ($type, $value, $op = 'include') { return array('op' => $op, 'type' => $type, 'values' => array($value)); };
$rule = function (array $f) use ($inc) {                           // the owner's rule, changed by $f
	$r = $f + array('id' => 'own1abc', 'name' => 'Linux outside Iran', 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha',
		'ua' => $inc('contains', 'X11; Linux x86_64'), 'country' => $inc('code', 'IR', 'exclude')) + gp_rule_blank();
	$v = gv_rule_validate($r, true);
	if (!$v[0]) { t_ok('test rule is valid: ' . json_encode($v), false); }
	return $r;
};
$covers = function (array $f) use ($us2, $group_cases, $rule) { return !$group_cases($us2, array($rule($f))); };
t_ok('a rule "User-Agent contains X11; Linux x86_64, country not IR, CAPTCHA" covers the US group: no second rule is offered', $covers(array()));
t_ok('... not when it is disabled, expired, has a path condition or only logs', !$covers(array('enabled' => false)) && !$covers(array('expires_at' => time() - 60))
	&& !$covers(array('path' => $inc('prefix', '/product/'))) && !$covers(array('action' => 'log')));
t_ok('... nor a rule for another country or another browser', !$covers(array('country' => $inc('code', 'DE'))) && !$covers(array('country' => $inc('code', 'US', 'exclude')))
	&& !$covers(array('ua' => $inc('contains', 'Windows NT'))) && !$covers(array('ua' => $inc('contains', 'X11; Linux x86_64', 'exclude'))));
t_ok('a browser-check rule does not cover it, on or in test mode: a scripted browser passes the check', !$covers(array('action' => 'challenge')) && !$covers(array('action' => 'challenge', 'mode' => 'monitor')));
t_ok('block, test mode, and every kind of User-Agent match cover it too', $covers(array('action' => 'block')) && $covers(array('action' => 'block', 'mode' => 'monitor'))
	&& $covers(array('mode' => 'monitor')) && $covers(array('expires_at' => time() + 3600)) && $covers(array('ua' => $inc('exact', $LINUX))) && $covers(array('ua' => $inc('prefix', 'Mozilla/5.0 (X11;')))
	&& $covers(array('ua' => $inc('regex', 'Chrome/15\\d\\.'))) && $covers(array('ua' => $inc('contains', 'Windows NT', 'exclude'))) && $covers(array('country' => $inc('code', 'US')))
	&& $covers(array('country' => null)));
$one = array('by' => 'net', 'ua' => $LINUX, 'cc' => 'US', 'asn' => $ISPS[0]);
t_ok('a rule with a network condition covers that network\'s group, never a whole country group', !$covers(array('asn' => $inc('number', (string)$ISPS[0])))
	&& !$covers(array('asn' => $inc('number', '64999', 'exclude'))) && gp_group_rule_of($one, array($rule(array('asn' => $inc('number', (string)$ISPS[0]))))) !== null
	&& gp_group_rule_of($one, array($rule(array('asn' => $inc('number', (string)$ISPS[0], 'exclude'))))) === null);
t_ok('a network with no known country is not covered by a country condition', gp_group_rule_of(array('cc' => '') + $one, array($rule(array()))) === null);

// ---- 2026.12.27: a browser-check rule hides no group, and the rule made from a case is not shadowed by an earlier rule
$win = function ($v) { return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/' . $v . '.0.0.0 Safari/537.36'; };
$DC = array('24940', '213807', '16276', '14061', '16509', '14618', '202468', '13335', '208555', '39351');
$linux = $rule(array('id' => 'lin1abc', 'name' => 'Linux Chrome from abroad', 'priority' => 25));
$dc_of = function (array $f = array()) use ($rule, $DC) {
	return $rule($f + array('id' => 'dc1abcd', 'name' => 'Data-centre networks', 'priority' => 30, 'action' => 'challenge', 'ua' => null, 'country' => null,
		'asn' => array('op' => 'include', 'type' => 'number', 'values' => $DC)));
};
$dc = $dc_of();
$facts = function ($ua, $cc, $asn) { return array('ua' => $ua, 'cc' => $cc, 'asn' => $asn, 'path' => '/product/item-1', 'ip' => '192.0.2.9'); };
$first_id = function ($ua, $cc, $asn) use ($facts) { $r = gv_rules_match($facts($ua, $cc, $asn), gv_rules_load(), time()); return $r === null ? '' : $r['id']; };

// Chrome 149 on one data-centre network: passes the browser check and is let in.
$rows = $home;
for ($i = 0; $i < 116; $i++) { $rows = array_merge($rows, visit(9000 - $i * 6, '64.1.' . $i . '.3', $win(149), 'US', 14061, 8000 + $i)); }
for ($i = 0; $i < 5; $i++) { $rows = array_merge($rows, visit(3000 - $i * 6, '64.1.' . $i . '.3', $win(149), 'US', 14061, 8500 + $i)); }
$lx = scenario('dc149', $rows);
$g = gp_groups_compute($lx);
$c = $group_cases($g, array($linux, $dc));
t_ok('116 addresses, 121 visits from network 14061 that pass the check: with the two rules the group still opens a case', count($c) === 1
	&& $c[0]['data']['asn'] === 14061 && $c[0]['data']['ips'] === 116 && $c[0]['data']['n'] === 121 && $c[0]['data']['in'] === 121);
$match = function (array $f) use ($rule) { return $rule($f + array('id' => 'cap1abc', 'ua' => null, 'country' => null, 'asn' => array('op' => 'include', 'type' => 'number', 'values' => array('14061')))); };
$hidden = true;
foreach (array('captcha', 'block') as $action) {
	foreach (array('enforce', 'monitor') as $mode) { $hidden = $hidden && !$group_cases($g, array($linux, $dc, $match(array('action' => $action, 'mode' => $mode)))); }
}
t_ok('... not with a matching CAPTCHA or block rule, on or in test mode', $hidden);
$stopped = $g;
foreach ($stopped['groups'] as &$x) { $x['in'] = 0; } unset($x);
t_ok('a suspicious group with no visit let in still opens no case', $stopped['groups'][0]['sus'] && !$group_cases($stopped, array($linux, $dc)));

// ---- 2026.12.35: a group that is already stopped is no alert, and is one again as soon as a meaningful number gets through
// $n page views from $ips addresses on one network abroad; $in of them got the page, the others the check ($how: the fields of those rows).
$walk = function ($name, $n, $ips, $in, array $how = array('act' => 'challenge', 'tok' => 'm')) use ($home, $win) {
	$rows = $home;
	for ($i = 0; $i < $n; $i++) {
		$rows[] = row(80000 - $i % 70000, ($i < $in ? array('act' => 'allow') : $how) + array('ip' => '64.' . (3 + intdiv($i % $ips, 40000)) . '.' . (intdiv($i % $ips, 200) % 200) . '.' . ($i % $ips % 200),
			'ua' => $win(159), 'cc' => 'US', 'asn' => 7922, 'p' => '/product/w-' . $i));
	}
	return gp_groups_compute(scenario($name, $rows));
};
$only = function (array $g) use ($win) { foreach ($g['groups'] as $x) { if ($x['ua'] === $win(159)) { return $x; } } return null; };
$table = function (array $g) use ($ROOT) { $glist = $g['groups']; ob_start(); require $ROOT . '/panel/views/traffic_groups.php'; return ob_get_clean(); };
$g = $walk('stopped1', 466, 437, 1);
$x = $only($g);
t_ok('the reported group (437 IPs, 466 page views, 465 stopped, 1 allowed) is suspicious and already stopped: no alert', $x !== null && $x['sus'] && $x['ips'] === 437 && $x['n'] === 466
	&& $x['in'] === 1 && gp_group_stopped($x) && !$group_cases($g));
$html = $table($g);
t_ok('... the Groups page says "Already stopped" with the numbers, not "Suspicious", and shows no red growth', strpos($html, 'data-group-stopped') !== false && strpos($html, '>' . gp_t('grp_stopped') . '<') !== false
	&& strpos($html, gp_e(sprintf(gp_t('grp_stopped_x'), '1', '466'))) !== false && strpos($html, '>' . gp_t('grp_sus') . '<') === false && strpos($html, 'g-up') === false);
$at = array();
foreach (array(19, 20) as $in) { $g = $walk('leak' . $in, 466, 437, $in); $at[$in] = array(gp_group_stopped($only($g)), count($group_cases($g))); }
t_ok('... with 19 page views let in it is still stopped (4 %), with 20 it is an alert', $at === array(19 => array(true, 0), 20 => array(false, 1)));
$at = array();
foreach (array(2, 3) as $in) { $g = $walk('small' . $in, 55, 55, $in); $at[$in] = array(gp_group_stopped($only($g)), count($group_cases($g))); }
t_ok('a small group (55 page views): 2 let in are under 5 %, 3 are an alert', $at === array(2 => array(true, 0), 3 => array(false, 1)));
$at = array();
foreach (array(19, 20) as $in) { $g = $walk('large' . $in, 10000, 9000, $in); $at[$in] = array(gp_group_stopped($only($g)), count($group_cases($g))); }
t_ok('a very large group (10,000 page views): a leak of 0.2 % (20 page views) is an alert, 19 are not', $at === array(19 => array(true, 0), 20 => array(false, 1)));
$g = $walk('leak20', 466, 437, 20);
$html = $table($g);
t_ok('... the group that leaks is "Suspicious" on the Groups page', strpos($html, '>' . gp_t('grp_sus') . '<') !== false && strpos($html, 'data-group-stopped') === false);
$g = $walk('blocked', 466, 437, 1, array('act' => '403', 'rs' => array('RULE:x')));
t_ok('blocked page views are stopped like challenged ones', gp_group_stopped($only($g)) && !$group_cases($g));
$g = $walk('shadow', 466, 437, 0, array('act' => 'challenge', 'tok' => 'm', 'sh' => 1));
$x = $only($g);
t_ok('a check in monitor mode stops nobody: every page view got the page, so the group is an alert', $x['in'] === 466 && $x['asked'] === 0 && !gp_group_stopped($x) && count($group_cases($g)) === 1
	&& gp_group_result($x)[0] === gp_result('allow')[0]);
// Every page is stopped when opened, and fetched all the same with a POST to the same address.
$rows = $home;
for ($i = 0; $i < 100; $i++) {
	$f = array('ip' => '64.9.' . $i . '.3', 'ua' => $win(159), 'cc' => 'US', 'asn' => 7922, 'p' => '/product/post-' . $i);
	$rows[] = row(5000 - $i, array('act' => 'challenge', 'tok' => 'm') + $f);
	$rows[] = row(4990 - $i, array('act' => 'challenge', 'tok' => 'm', 'sh' => 1, 'm' => 'POST', 'nav' => 0) + $f);
}
$g = gp_groups_compute(scenario('postleak', $rows));
t_ok('pages stopped on GET but served to a POST for the same address got through', $only($g)['n'] === 100 && $only($g)['in'] === 100 && count($group_cases($g)) === 1);
// Five busier groups that are stopped take none of the four places of the alerts.
$x = $only($walk('stopped1', 466, 437, 1));
$many = array('main' => 'IR', 'groups' => array());
for ($i = 0; $i < 5; $i++) { $many['groups'][] = array('ua' => $win(100 + $i), 'n' => 900 - $i) + $x; }
$many['groups'][] = array('ua' => $win(140), 'n' => 200, 'in' => 150) + $x;
$c = $group_cases($many);
t_ok('stopped groups take no place from one that gets through, and it comes first on Overview', count($c) === 1 && $c[0]['data']['ua'] === $win(140) && gp_groups_fastest($many['groups'], 3)[0]['ua'] === $win(140));
// One browser across a country, stopped as a whole, while one of its networks gets through: that network is the alert.
$rows = $home;
for ($i = 0; $i < 700; $i++) {
	$rows[] = row(9000 - $i, array('ip' => '64.' . (20 + intdiv($i, 200)) . '.' . ($i % 200) . '.3', 'ua' => $win(159), 'cc' => 'US', 'asn' => $i < 60 ? 7018 : $ISPS[$i % 3], 'p' => '/product/cc-' . $i)
		+ ($i < 15 ? array('act' => 'allow') : array('act' => 'challenge', 'tok' => 'm')));
}
$g = gp_groups_compute(scenario('ccstop', $rows));
$c = $group_cases($g);
$whole = array_values(array_filter($g['groups'], function ($x) { return $x['by'] === 'cc'; }));
t_ok('a country group that is stopped does not hide one network of it that gets through (15 of 60)', count($whole) === 1 && gp_group_stopped($whole[0]) && count($c) === 1
	&& $c[0]['data']['by'] === 'net' && $c[0]['data']['asn'] === 7018);

// Chrome 151 spread over US networks, half of it in 16509.
$rows = $home;
for ($i = 0; $i < 120; $i++) { $rows = array_merge($rows, visit(9000 - $i * 6, '64.2.' . $i . '.3', $win(151), 'US', $i % 2 ? 16509 : 7922, 9000 + $i)); }
$lx = scenario('c151', $rows);
$g = gp_groups_compute($lx);
$c = $group_cases($g, array($linux, $dc));
$mix = $c ? $c[0]['data']['mix'] : array();
sort($mix);
t_ok('the US group of Chrome 151 knows its networks', count($c) === 1 && $c[0]['data']['by'] === 'cc' && $c[0]['data']['cc'] === 'US' && $mix === array(7922, 16509));
$case = $c[0];
$overlay = function ($on) use ($dir) {
	if ($on === null) { @unlink($dir . '/ov.json'); } else { file_put_contents($dir . '/ov.json', json_encode(array('enforce.challenge' => $on))); }
};
$page_of = function () use ($case, $ROOT) {
	$cases = array($case); $sel = $case['id']; $tab = 'open'; $done = array(); $role = 'admin';
	ob_start(); require $ROOT . '/panel/views/cases.php'; return ob_get_clean();
};
// Write these rules, show the case, decide it: array(the new rule, the page, the ids in the guard's order).
$decide = function (array $rules) use ($case, $page_of) {
	if (!gp_rules_write($rules)[0]) { t_ok('the test rules are written', false); }
	$before = array_column(gp_rules_state()['rules'], 'id');
	$page = $page_of();
	$ok = gp_case_decide($case, 'captcha', 'admin', 'admin', '127.0.0.1')[0];
	$after = gp_rules_state()['rules'];
	$new = null;
	foreach ($after as $r) { if (!in_array($r['id'], $before, true)) { $new = $r; } }
	$ids = array_column($after, 'id');
	t_ok('a rule is made and the order of the existing rules does not change', $ok && $new !== null && array_values(array_diff($ids, array($new['id']))) === $before);
	return array($new, $page);
};
$shows = function ($page, $priority, $warn) {
	$at = strpos($page, 'data-case-priority="' . $priority . '"');
	return $at !== false && $at < strpos($page, 'class="g-decide-foot"') && (strpos($page, 'data-case-shadowed') !== false) === $warn;
};

$overlay(true);
list($new, $page) = $decide(array($linux, $dc));
t_ok('the case says the priority before the button, and which rule the new one goes ahead of', $new['priority'] === 29 && $shows($page, 29, false)
	&& strpos($page, gp_e(sprintf(gp_t('case_prio_before'), 29, 'Data-centre networks', 30))) !== false);
t_ok('the guard takes the new rule first for Chrome 151 / US in 16509 and in 7922', $first_id($win(151), 'US', 16509) === $new['id'] && $first_id($win(151), 'US', 7922) === $new['id']);
t_ok('Chrome 159 / DE / 14061 still meets "Data-centre networks"', $first_id($win(159), 'DE', 14061) === 'dc1abcd');
gp_case_undo($case['id'], 'admin', '127.0.0.1');

$overlay(false);
list($new, $page) = $decide(array($linux, $dc));
t_ok('with the global browser check off the new rule keeps priority 100 and the case says which rule runs first', $new['priority'] === 100 && $shows($page, 100, true)
	&& strpos($page, gp_e(sprintf(gp_t('case_prio_off'), 'Data-centre networks', 30, 100))) !== false
	&& $first_id($win(151), 'US', 16509) === 'dc1abcd' && $first_id($win(151), 'US', 7922) === $new['id']);
gp_case_undo($case['id'], 'admin', '127.0.0.1');
$overlay(true);

// A CAPTCHA rule for one network of the group, behind the browser check: the new rule cannot be ahead of one and behind the other.
$net = function ($action, $priority) use ($rule) {
	return $rule(array('id' => 'net1abc', 'name' => 'One network', 'priority' => $priority, 'action' => $action, 'ua' => null, 'country' => null,
		'asn' => array('op' => 'include', 'type' => 'number', 'values' => array('7922'))));
};
list($new, $page) = $decide(array($linux, $dc, $net('captcha', 40)));
t_ok('no valid position: priority 100, and the case says so', $new['priority'] === 100 && $shows($page, 100, true)
	&& strpos($page, gp_e(sprintf(gp_t('case_prio_stuck'), 'Data-centre networks', 30, 100))) !== false && $first_id($win(151), 'US', 7922) === 'net1abc');
gp_case_undo($case['id'], 'admin', '127.0.0.1');
list($new, $page) = $decide(array($linux, $dc, $net('captcha', 27)));
t_ok('a CAPTCHA rule for part of the group ahead of the browser check stays first; the new rule goes between them', $new['priority'] === 29
	&& $first_id($win(151), 'US', 7922) === 'net1abc' && $first_id($win(151), 'US', 16509) === $new['id']);
gp_case_undo($case['id'], 'admin', '127.0.0.1');
$overlay(null);

$place = function (array $rules, $on = true) use ($case) { return gp_case_rule_place($case['data'], $rules, $on); };
t_ok('the new rule is never put ahead of a block rule behind priority 100', $place(array($net('block', 200)))['priority'] === 200 && $place(array($net('block', 200)))['first'] === null
	&& $place(array($dc, $net('block', 200)))['priority'] === 200 && $place(array($dc, $net('block', 200)))['first']['id'] === 'dc1abcd');
t_ok('a priority-1 browser check leaves no place before it', $place(array($dc_of(array('priority' => 1))))['priority'] === 100 && $place(array($dc_of(array('priority' => 1))))['first'] !== null);
t_ok('a block rule with a path takes part of the group too: not passed', $place(array($dc, $rule(array('id' => 'pth1abc', 'action' => 'block', 'priority' => 50,
	'ua' => null, 'country' => null, 'path' => $inc('prefix', '/checkout')))))['first']['id'] === 'dc1abcd');
t_ok('log rules and test-mode browser checks count; disabled, expired, path, later and other-network rules do not', $place(array($dc_of(array('action' => 'log'))))['priority'] === 29
	&& $place(array($dc_of(array('mode' => 'monitor'))))['priority'] === 29 && $place(array($dc_of(array('enabled' => false))))['priority'] === 100
	&& $place(array($dc_of(array('expires_at' => time() - 60))))['priority'] === 100 && $place(array($dc_of(array('path' => $inc('prefix', '/product/')))))['priority'] === 100
	&& $place(array($dc_of(array('priority' => 101))))['priority'] === 100 && $place(array($dc_of(array('priority' => 100))))['priority'] === 99
	&& $place(array($dc_of(array('asn' => $inc('number', '64999')))))['priority'] === 100);
$one_net = array('by' => 'net', 'ua' => $win(149), 'asn' => 14061, 'cc' => 'US', 'mix' => array('US', 'CA'));
$abroad = $dc_of(array('asn' => null, 'country' => $inc('code', 'CA')));
t_ok('a network group is matched in every country it was seen in', gp_case_rule_place($one_net, array($abroad), true)['priority'] === 29
	&& gp_case_rule_place(array('mix' => array('US')) + $one_net, array($abroad), true)['priority'] === 100);

// Without the AJAX flag (rows indexed before it was kept) the OpenCart route still says what is a call.
$rows = array();
for ($i = 0; $i < 60; $i++) { $rows = array_merge($rows, visit(5000 - $i, '72.3.' . $i . '.3', $LINUX, 'US', $ISPS[0], 2000 + $i, false)); }
$g = gp_groups_compute(scenario('noaj', array_merge($rows, shoppers())));
t_ok('without the AJAX flag: still one visit per product (a method route is a call)', count($g['groups']) === 1 && $g['groups'][0]['n'] === 60 && $g['groups'][0]['sus']);
t_ok('a call is AJAX, a POST or a method route; a page is not', gp_is_call('GET', 'route=product%2Fproduct%2Freview&product_id=5', null) && gp_is_call('GET', 'route=product/product.review', 0)
	&& gp_is_call('POST', '', 0) && gp_is_call('GET', '', 1) && !gp_is_call('GET', 'route=product/product&product_id=5', 0) && !gp_is_call('', 'page=2', null));
// A script that reads the catalogue through the AJAX address, opening one page first: the products it called for are its visits.
$v = array();
gp_visit_add($v, array('p' => '/', 'q' => '', 'm' => 'GET', 'act' => 'allow', 'tok' => '', 'botv' => '', 'sh' => 0, 'aj' => 0), array('product', 'category'));
for ($i = 1; $i <= 5; $i++) { gp_visit_add($v, array('p' => '/index.php', 'q' => 'route=product/product/review&product_id=' . $i, 'm' => 'GET', 'act' => 'allow', 'tok' => '', 'botv' => '', 'sh' => 0, 'aj' => 1), array('product', 'category')); }
t_ok('products only called for, never opened, still count as visits', count(gp_visits($v)) === 6);

// Rows without a network: looked up in the compiled GeoIP tables; still unknown is never one network and never a case.
$rows = array();
for ($i = 0; $i < 60; $i++) {
	foreach (array(array('72.4.' . $i . '.3', 'Looked/1.0'), array('198.18.' . $i . '.3', 'Nowhere/1.0')) as $w) {
		$x = row(4000 - $i, array('ip' => $w[0], 'ua' => $w[1], 'p' => '/product/item-' . $i));
		unset($x['cc'], $x['asn']);
		$rows[] = $x;
	}
	$rows[] = row(3000 - $i, array('ip' => '198.19.' . $i . '.3', 'ua' => 'Answers/1.0', 'm' => 'POST', 'act' => 'token_issued', 'p' => '/product/item-' . $i));
}
$lx = scenario('lookup', array_merge($rows, shoppers()));
$g = gp_groups_compute($lx);
$by = array();
foreach ($g['groups'] as $x) { $by[$x['ua']] = $x; }
t_ok('a row without cc / asn is looked up in the compiled GeoIP tables', isset($by['Looked/1.0']) && $by['Looked/1.0']['asn'] === 64512 && $by['Looked/1.0']['cc'] === 'US' && $by['Looked/1.0']['sus']);
t_ok('... its days before cannot be matched: growth not known', $by['Looked/1.0']['days'] === null);
t_ok('still unknown: listed, never suspicious, never called one network', isset($by['Nowhere/1.0']) && $by['Nowhere/1.0']['asn'] === 0 && !$by['Nowhere/1.0']['sus']
	&& gp_group_where($by['Nowhere/1.0']) === gp_t('grp_net_unknown'));
$texts = array_column(array_filter(gp_cases(array('groups' => $g['groups'], 'role' => 'admin')), function ($c) { return $c['kind'] === 'group'; }), 'text');
t_ok('... and no scraper case for it', count($texts) === 1 && !preg_grep('/Nowhere|Unknown network/', $texts));
t_ok('the accepted answers of the browser check are in no group and no page count', !isset($by['Answers/1.0']) && $g['seen']['n'] === 120 + 450 && $g['seen']['product'] === 120 + 450);

// ------------------------------------------------------------------ 2026.12.38: a group is compared with the shop's other visitors
// The people of a shop: products by popularity (Zipf), three pages each on average, none opened twice by one person.
function zipf($products, $s) { $t = 0.0; $c = array(); for ($i = 1; $i <= $products; $i++) { $t += pow($i, -$s); $c[] = $t; } return $c; }
function rnd() { return mt_rand() / mt_getrandmax(); }
function pick(array $c) { $l = 0; $h = count($c) - 1; $x = rnd() * $c[$h]; while ($l < $h) { $m = ($l + $h) >> 1; if ($c[$m] < $x) { $l = $m + 1; } else { $h = $m; } } return $l; }
function pages_of(array $c, $n) { $p = array(); while (count($p) < $n) { $p[pick($c)] = true; } return array_keys($p); }
function base_of(array $c, $visitors) {
	$p = array();
	for ($i = 0; $i < $visitors; $i++) { $n = 1; while ($n < 30 && rnd() > 1 / 3) { $n++; } $p[$i . ':1'] = array(array('u' . $i . ':1'), pack('V*', ...pages_of($c, $n))); }
	return gp_groups_baseline($p, array());
}
// A group from its visitors' pages, as gp_groups_compute counts it.
function group_of(array $visitors, $passed, $failed) {
	$f = array(); $n = 0;
	foreach ($visitors as $l) { $n += count($l); foreach ($l as $x) { $f[$x] = ($f[$x] ?? 0) + 1; } }
	return array('good' => 0, 'ips' => count($visitors), 'n' => $n, 'shop' => $n, 'basket_views' => 0, 'pages' => count($f), 'passed' => $passed, 'failed' => $failed, 'freq' => array_count_values($f));
}
// $m page views of shoppers from at least 50 addresses.
function shopper_group(array $c, $m) {
	$ips = max(50, (int)round($m / 3)); $left = $m; $v = array();
	for ($i = 0; $i < $ips; $i++) {
		$n = 1; while (rnd() > $ips / max($ips, $m) && $n < 30) { $n++; }
		$n = $i === $ips - 1 ? min($left, 60) : max(1, min($n, $left - ($ips - $i - 1)));
		$v[] = pages_of($c, $n); $left -= $n;
	}
	return group_of($v, (int)round(0.95 * $ips), $ips - (int)round(0.95 * $ips));
}
mt_srand(38);
// The groups of production, 7 days: addresses, page views, different pages, passed the check, the expected answer.
$real = array('Chrome 151 Android, MCI' => array(67, 222, 179, 65, ''), 'Chrome 138 Android, MCI' => array(55, 183, 154, 54, ''), 'Chrome 138 Android, Irancell' => array(53, 135, 114, 50, ''),
	'Chrome 159 Android, Netherlands' => array(67, 137, 116, 56, ''), 'Chrome 145 Windows, US' => array(52, 52, 46, 3, 'check'));
$shop = zipf(6000, 0.8);
foreach ($real as $name => $x) {
	$got = array();
	foreach (array(80, 300, 1500) as $visitors) {
		// $x[1] page views on $x[2] pages: what is over was opened a second time.
		$g = array('good' => 0, 'ips' => $x[0], 'n' => $x[1], 'shop' => $x[1], 'pages' => $x[2], 'passed' => $x[3], 'failed' => $x[0] - $x[3], 'freq' => array(1 => 2 * $x[2] - $x[1], 2 => $x[1] - $x[2]));
		$got[] = gp_group_sus($g, base_of($shop, $visitors));
	}
	t_ok("production, $name ($x[0] addresses, $x[1] page views, $x[2] pages, $x[3] passed): " . ($x[4] === '' ? 'not suspicious' : 'suspicious, because hardly anybody passed'), $got === array($x[4], $x[4], $x[4]));
}
t_ok('the arithmetic: the same numbers as analyzer/ownerlabels.py gives', abs(gp_expected_pages(array(1 => 3, 2 => 2, 5 => 1), 4) - 3.08080808) < 1e-6 && abs(gp_repeats_chance(3, 10.0, 0.25) - 0.0177638) < 1e-6);
// Ordinary shoppers: small and large catalogues, flat and steep popularity, 50 to 5,000 page views. At most 1 % may be called suspicious.
$flagged = 0; $all = 0; $worst = 0.0; $old = 0;
foreach (array(array(300, 0.6), array(300, 1.0), array(1000, 0.8), array(6000, 0.8), array(50000, 0.6), array(50000, 1.0)) as $x) {
	$c = zipf($x[0], $x[1]);
	foreach (array(50 => 400, 135 => 400, 220 => 300, 500 => 150, 1500 => 60, 5000 => 20) as $m => $times) {
		$bad = 0;
		for ($i = 0; $i < $times; $i++) {
			if ($i % 10 === 0) { $base = base_of($c, array(80, 300, 1000)[intdiv($i, 10) % 3]); }
			$g = shopper_group($c, $m);
			if (gp_group_sus($g, $base) !== '') { $bad++; }
			if ($x === array(6000, 0.8) && $m === 220 && $g['pages'] >= 0.8 * $g['shop']) { $old++; }
		}
		$flagged += $bad; $all += $times;
		if ($times >= 300) { $worst = max($worst, $bad / $times); }
	}
}
echo sprintf("      ordinary shoppers: %d of %d groups called suspicious, at most %.2f %% for one shop and size; the rule until 2026.12.37 (80 %% different pages): %d %% at 220 page views\n", $flagged, $all, 100 * $worst, round($old / 3));
t_ok('ordinary shoppers on 300 to 50,000 products with 50 to 5,000 page views: at most 1 % of the groups are suspicious, for every shop and size', $flagged <= 0.01 * $all && $worst <= 0.01);
t_ok('... the old rule called most of them suspicious at 220 page views', $old >= 0.8 * 300);
// Walks: never a page twice, everybody passes the check. From which size on they are caught depends on how often the shop's own visitors meet on a page.
$from = array();
foreach (array(array(1000, 0.8), array(6000, 0.8), array(50000, 0.8)) as $x) {
	$c = zipf($x[0], $x[1]); $bases = array(); for ($i = 0; $i < 10; $i++) { $bases[] = base_of($c, 1000); }
	foreach (array('one' => 1, 'three' => 3) as $name => $each) {
		foreach (array(50, 60, 70, 80, 90, 100, 120, 140, 160, 180, 200, 250, 300, 400) as $m) {
			$v = array(); for ($i = 0; $i < $m; $i++) { $v[$i % max(50, intdiv($m, $each))][] = 1000000 + $i; }
			if (count(array_filter($bases, function ($b) use ($v) { return gp_group_sus(group_of($v, count($v), 0), $b) === 'walk'; })) >= 9) { break; }
		}
		$from[$x[0]][$name] = $m;
	}
}
echo '      a walk where everybody passes the check is caught from (page views; one / three pages per address): ' . json_encode($from) . "\n";
t_ok('a walk where everybody passes the check is caught as soon as the sample can show it, sooner with one page per address', $from[1000]['one'] <= 70 && $from[6000]['one'] <= 100 && $from[6000]['three'] <= 160
	&& $from[50000]['three'] <= 300 && $from[6000]['one'] <= $from[6000]['three']);
// A walk that picks products evenly, not one after another, and a very large group in a small shop.
$c = zipf(6000, 0.8); $base = base_of($c, 300);
$v = array(); for ($i = 0; $i < 600; $i++) { $v[$i % 120][] = mt_rand(0, 5999); }
t_ok('products picked evenly from the whole catalogue, 600 page views, all passed: a walk', gp_group_sus(group_of($v, 120, 0), $base) === 'walk');
$v = array(); for ($i = 0; $i < 9000; $i++) { $v[$i % 900][] = $i % 6000; }
t_ok('a group with ten times the page views of all the others is compared at a size both have', gp_group_sus(group_of($v, 900, 0), $base) === 'walk' && gp_group_compare(group_of($v, 900, 0), $base)['m'] === intdiv($base['views'], 2));
$few = function ($passed, $failed) use ($c) { $v = array(); for ($i = 0; $i < 60; $i++) { $v[] = pages_of($c, 2); } return group_of($v, $passed, $failed); };
t_ok('hardly anybody passes: suspicious with the pages of shoppers too; never asked is not failed', gp_group_sus($few(5, 55), $base) === 'check' && gp_group_sus($few(0, 0), $base) === '' && gp_group_sus($few(30, 30), $base) === '');
$ad = array(); for ($i = 0; $i < 70; $i++) { $ad[] = array($i % 3); }
t_ok('a campaign to 3 pages is no walk, even when nobody passes the check', gp_group_sus(group_of($ad, 0, 70), $base) === '' && gp_group_sus(group_of($ad, 70, 0), $base) === '');
t_ok('not enough other visitors: nothing is suspicious, not even a perfect walk nobody passes', base_of($c, GP_BASE_VISITORS - 1) === null && gp_group_sus(group_of($v, 0, 900), null) === '');
// The baseline: visitors of the groups that are judged are not in it, and one busy network brings at most 50.
$p = array(); $skip = array('9:1' => true);
for ($i = 0; $i < 100; $i++) { $p['s' . $i] = array(array('s' . $i . ':1'), pack('V*', ...pages_of($c, 3))); }
$clean = gp_groups_baseline($p, $skip);
for ($i = 0; $i < 5000; $i++) { $p['w' . $i] = array(array('9:1', '9:US'), pack('V*', 100000 + $i)); }
for ($i = 0; $i < 400; $i++) { $p['x' . $i] = array(array('8:1'), pack('V*', 1)); }
$with = gp_groups_baseline($p, $skip);
t_ok('5,000 visitors of another suspicious group do not move the baseline, and one network adds at most ' . GP_GROUPS_SUS_ADDRESSES, $clean['visitors'] === 100 && $with['visitors'] === 150 && $with['views'] === $clean['views'] + 50);

// From the log to the alert: the same three kinds of group next to the same shoppers.
$rows = home_week();
$c = zipf(2000, 0.9);
for ($i = 0; $i < 70; $i++) { foreach (pages_of($c, 3) as $j => $x) { $rows = array_merge($rows, visit(9000 - $i * 10 - $j, '5.88.' . $i . '.3', $ANDROID, 'IR', 197207, $x + 1)); } }
for ($i = 0; $i < 52; $i++) {                                       // a browser of which 3 of 52 pass
	$rows = array_merge($rows, $i < 3 ? visit(7000 - $i, '72.7.' . $i . '.3', $win(145), 'US', $ISPS[$i % 8], 1 + $i)
		: array(row(7000 - $i, array('ip' => '72.7.' . $i . '.3', 'ua' => $win(145), 'cc' => 'US', 'asn' => $ISPS[$i % 8], 'p' => '/product/item-' . (1 + $i % 46), 'act' => 'challenge', 'tok' => 'm'))));
}
foreach ($rows as &$r) { if (strncmp($r['p'], '/product/item-', 14) === 0) { $r['p'] = '/product/liked-' . substr($r['p'], 14); } } unset($r);
$g = gp_groups_compute(scenario('compare', $rows));
$people = $only2 = null;
foreach ($g['groups'] as $x) { if ($x['ua'] === $ANDROID) { $people = $x; } elseif ($x['ua'] === $win(145)) { $only2 = $x; } }
t_ok('from the log: 70 shoppers of one mobile network (210 page views) are no alert and not marked on the Groups page', $people !== null && $people['ips'] === 70 && $people['shop'] === 210 && $people['passed'] === 70 && !$people['sus']
	&& !array_filter($group_cases($g), function ($c) use ($ANDROID) { return $c['data']['ua'] === $ANDROID; }) && $g['base']['visitors'] === 150, json_encode(array($people, $g['base'])));
$x = $group_cases($g);
t_ok('... 52 US addresses of which 3 pass the check are one, and it says why', count($x) === 1 && $x[0]['data']['ua'] === $win(145) && $only2['sign'] === 'check' && $only2['passed'] === 3 && $only2['failed'] === 49
	&& gp_group_sign_words($only2) === 'Only 3 of its 52 visitors who were given the JS challenge passed it.', json_encode($only2));
$g = gp_groups_compute(scenario('nobase', array_values(array_filter($rows, function ($r) { return strncmp($r['ua'], 'Shopper/', 8) !== 0; }))));
t_ok('... and without other visitors to compare with, neither', $g['base'] === null && !$group_cases($g));

// ------------------------------------------------------------------ who is a likely customer
$stop = function ($ip, $ago) use ($PRODUCT) { $r = array(); for ($i = 0; $i < 3; $i++) { $r[] = row($ago - $i, array('ip' => $ip, 'p' => $PRODUCT, 'act' => '403', 'rs' => array('RULE:r-b'))); } return $r; };
$rows = array();
// The reported bot: hundreds of unanswered checks, never a valid cookie, its checkout requests only checked.
for ($i = 0; $i < 800; $i++) { $rows[] = row(9000 - $i, array('ip' => '203.0.113.90', 'p' => $PRODUCT . '-' . $i, 'act' => 'challenge', 'tok' => 'm')); }
for ($i = 0; $i < 5; $i++) { $rows[] = row(8000 - $i, array('ip' => '203.0.113.90', 'p' => '/index.php', 'q' => 'route=checkout/checkout', 'act' => 'challenge', 'tok' => 'm')); }
$rows = array_merge($rows, $stop('203.0.113.90', 7000));
// The same, but one POST to the basket got through (a POST is not asked for the check).
for ($i = 0; $i < GP_WRONG_IGNORED; $i++) { $rows[] = row(6000 - $i, array('ip' => '203.0.113.91', 'act' => 'challenge', 'tok' => 'm')); }
$rows[] = row(5900, array('ip' => '203.0.113.91', 'm' => 'POST', 'p' => '/index.php', 'q' => 'route=checkout/cart/add', 'tok' => 'm'));
$rows = array_merge($rows, $stop('203.0.113.91', 5800));
// Only ever checked at the checkout, a few times: never served it.
for ($i = 0; $i < 2; $i++) { $rows[] = row(5000 - $i, array('ip' => '203.0.113.92', 'p' => '/checkout', 'act' => 'challenge', 'tok' => 'm')); }
$rows = array_merge($rows, $stop('203.0.113.92', 4900));
$lx = scenario('bot', $rows);
t_ok('a bot that ignored hundreds of checks, or never was served the basket or checkout, is no customer', gp_wrong_compute($lx) === array());
// A person who was shown the check often and passed it, then got to the basket.
for ($i = 0; $i < GP_WRONG_IGNORED + 2; $i++) { $rows[] = row(3000 - $i, array('ip' => '203.0.113.93', 'act' => 'challenge', 'tok' => 'm')); }
$rows[] = row(2500, array('ip' => '203.0.113.93', 'm' => 'POST', 'act' => 'token_issued'));
$rows[] = row(2400, array('ip' => '203.0.113.93', 'p' => '/cart', 'tok' => 'v'));
$w = gp_wrong_compute(scenario('person', array_merge($rows, $stop('203.0.113.93', 2000))));
t_ok('a visitor who passed the check and was served the basket still is one', isset($w['rule:r-b']) && $w['rule:r-b']['visitors'] === 1 && $w['rule:r-b']['basket'] === 1 && $w['rule:r-b']['checkout'] === 0);

// ------------------------------------------------------------------ the limit is named by its window
scenario('five', array(row(10, array())), array('window' => 300, 'device' => 150, 'ip_ua' => 400, 'ip' => 1200, 'mint' => 300, 'bot' => 600));
t_ok('the short limit is named by the configured window', gp_blocker_name('limit:minute', array(), array()) === 'The limit per 5 minutes');
scenario('minute', array(row(10, array())), array('window' => 60, 'device' => 150, 'ip_ua' => 400, 'ip' => 1200, 'mint' => 300, 'bot' => 600));
$one = gp_blocker_name('limit:minute', array(), array());
scenario('odd', array(row(10, array())), array('window' => 90, 'device' => 150, 'ip_ua' => 400, 'ip' => 1200, 'mint' => 300, 'bot' => 600));
t_ok('... one minute, or seconds, said as such', $one === 'The limit per minute' && gp_blocker_name('limit:minute', array(), array()) === 'The limit per 90 seconds');

// ------------------------------------------------------------------ the CAPTCHA nobody solves
$snap = function ($wrong) { return array('dash' => array('funnel' => array('captcha' => array('served' => 20, 'solved' => 0, 'failed' => 0))),
	'kpi' => array('window_h' => 24, 'cur' => array('captcha_shown' => 1099, 'captcha_failed' => $wrong))); };
$cap = function ($s) { foreach (gp_cases(array('snapshot' => $s, 'role' => 'admin')) as $c) { if ($c['kind'] === 'captcha') { return $c; } } return null; };
$c = $cap($snap(0));
t_ok('the CAPTCHA case says both: visitors and pages, and that not one wrong answer came', $c !== null && strpos($c['text'], '20 visitors') !== false && strpos($c['text'], '1,099 CAPTCHA pages') !== false
	&& strpos($c['text'], 'Not even one wrong answer') !== false);
t_ok('... with wrong answers it does not say that', strpos($cap($snap(7))['text'], 'Not even') === false);
$sel = $c['id']; $tab = 'open'; $done = array(); $cases = array($c);
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('... and its page says what that can mean', strpos($page, 'data-case-nowrong') !== false && strpos($page, '1,099 CAPTCHA pages') !== false && stripos($page, 'may be broken') !== false);
$old = $snap(0); unset($old['kpi']);
t_ok('... without page counts it speaks of visitors only', strpos($cap($old)['text'], '20 visitors') !== false && strpos($cap($old)['text'], 'pages') === false);

// ------------------------------------------------------------------ order confirmation (2026.12.33): the shop's marks of a verified payment
require_once $ROOT . '/panel/confirm.php';
$mark = function ($ago, $who, array $f = array()) {
	global $NOW;
	return array('o' => 1, 'paid' => 1, 'ts' => round($NOW - $ago, 3), 'of' => $f['of'] ?? 'no-such-request', 'who' => $who)
		+ ($who === 'browser' ? array('ip' => $f['ip'], 'dev' => $f['dev'] ?? '', 'ua' => $f['ua'], 'uah' => 'x') : array());
};
$fx = json_decode((string)file_get_contents(__DIR__ . '/fixtures/confirm-attribution.json'), true);
$rows = array();
foreach ($fx['rows'] as $r) { $rows[] = row($r['ago'], array('ip' => $r['ip'], 'ua' => $fx['ua'][$r['ua']], 'dev' => $r['dev'])); }
foreach ($fx['marks'] as $m) {
	$rows[] = $mark($m['ago'], $m['who'], $m['who'] === 'browser' ? array('ip' => $m['ip'], 'dev' => $m['dev'], 'ua' => $fx['ua'][$m['ua']]) : array());
}
$lx = scenario('confirmfx', $rows);
$read = gp_marks();
$set = gp_marks_set($read['marks'], $lx['db']);
$wrong = array();
foreach ($fx['rows'] as $r) {
	if (gp_marks_confirms($set, $r['dev'], $r['ip'], $fx['ua'][$r['ua']], $NOW - $r['ago']) !== $r['expect']) { $wrong[] = $r['why']; }
}
t_ok('confirmed customers: every case of fixtures/confirm-attribution.json, as the analyzer answers it' . ($wrong ? ': wrong: ' . implode('; ', $wrong) : ''),
	!$wrong && count($read['marks']) === count($fx['marks']) && $read['complete']);
t_ok('... the mark lines are no requests in the search index', (int)$lx['db']->all('SELECT COUNT(*) AS n FROM requests', array())[0]['n'] === count($fx['rows']));

// A block that stops a confirmed customer.
$UAP = 'Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile';
$deny = function ($ago, $ip, array $f = array()) use ($PRODUCT) { return row($ago, $f + array('ip' => $ip, 'p' => $PRODUCT, 'act' => '403', 'rs' => array('RULE:r-paid'))); };
$rows = array();
// The customer: a verified payment, then blocked ONCE, with a high score and no basket. And one whose stopped request has no device id.
$rows[] = row(5000, array('ip' => '203.0.113.120', 'ua' => $UAP, 'dev' => 'dv-paid', 'tok' => 'v', 'rid' => 'c0ffee000001'));
$rows[] = $mark(5000, 'browser', array('ip' => '203.0.113.120', 'dev' => 'dv-paid', 'ua' => $UAP, 'of' => 'c0ffee000001'));
$rows[] = $deny(4000, '203.0.113.120', array('ua' => $UAP, 'dev' => 'dv-paid', 'tok' => 'v', 'sc' => 90));
$rows[] = $mark(3000, 'browser', array('ip' => '203.0.113.121', 'ua' => $UAP));
$rows[] = $deny(2000, '203.0.113.121', array('ua' => $UAP, 'rs' => array('RULE:r-paid2')));
// A faker who opened the success page and was blocked once: nothing. A CAPTCHA solver blocked often: likely, not confirmed.
$rows[] = row(2500, array('ip' => '203.0.113.122', 'ua' => $UAP, 'p' => '/index.php', 'q' => 'route=checkout/success'));
$rows[] = $deny(2400, '203.0.113.122', array('ua' => $UAP, 'rs' => array('RULE:r-fake')));
$rows[] = row(2300, array('ip' => '203.0.113.123', 'p' => '/cart', 'tl' => 'c', 'tok' => 'v', 'dev' => 'dv-cap'));
for ($i = 0; $i < 6; $i++) { $rows[] = $deny(2200 - $i, '203.0.113.123', array('dev' => 'dv-cap', 'tok' => 'v', 'rs' => array('RULE:r-cap'))); }
// A gateway and a staff order name no visitor.
$rows[] = row(1500, array('ip' => '203.0.113.130', 'ua' => 'PayGateway/1.0', 'act' => 'exempt', 'rid' => 'c0ffee000002'));
$rows[] = $mark(1500, 'server', array('of' => 'c0ffee000002'));
$rows[] = $deny(1400, '203.0.113.130', array('ua' => 'PayGateway/1.0', 'rs' => array('RULE:r-gw')));
$rows[] = $mark(200000, 'staff');
$lx = scenario('confirmed', $rows);
$w = gp_wrong_compute($lx);
t_ok('one stopped request of a confirmed customer raises the alert, whatever the score; those blockers come first',
	count($w) === 3 && array_keys($w)[2] === 'rule:r-cap' && isset($w['rule:r-paid'], $w['rule:r-paid2']));
t_ok('... confirmed by device id, or by address and browser when the request had none', isset($w['rule:r-paid']) && $w['rule:r-paid']['paid'] === 1 && $w['rule:r-paid']['paid_n'] === 1
	&& $w['rule:r-paid']['ips'] === array('203.0.113.120') && isset($w['rule:r-paid2']) && $w['rule:r-paid2']['paid'] === 1);
t_ok('... a faked success page, a gateway and a solved CAPTCHA confirm nobody', !isset($w['rule:r-fake']) && !isset($w['rule:r-gw']) && $w['rule:r-cap']['paid'] === 0 && $w['rule:r-cap']['confirmed'] === 1);
$rules = array();
foreach (array('r-paid', 'r-paid2', 'r-cap') as $id) { $rules[] = array('id' => $id, 'name' => $id, 'enabled' => true, 'mode' => 'enforce', 'action' => 'block') + gp_rule_blank(); }
$cs = array();
foreach (gp_cases(array('wrong' => $w, 'role' => 'admin', 'rules' => $rules)) as $c) { if ($c['kind'] === 'wrong') { $cs[$c['data']['by']] = $c; } }
$pc = $cs['rule:r-paid'] ?? null; $cc = $cs['rule:r-cap'] ?? null;
t_ok('... the case is a "Possible false positive" about a confirmed customer, "Keep the block" still preselected; keeping an earlier weaker one does not hide it', $pc !== null && $cc !== null
	&& $pc['title'] === gp_t('case_wrong_t') && $pc['tone'] === 'bad' && strpos($pc['text'], 'a confirmed customer blocked 1 time') !== false
	&& array_keys(gp_case_choices($pc, 'admin'))[0] === 'keep' && $pc['id'] !== gp_case_id('wrong', 'rule:r-paid') && $cc['id'] === gp_case_id('wrong', 'rule:r-cap'));
$view = function ($c) use ($ROOT) { $sel = $c['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($c); ob_start(); require $ROOT . '/panel/views/cases.php'; return ob_get_clean(); };
$page = $view($pc);
t_ok('... its page says "Confirmed customer" and ticks "Keep the block" only', strpos($page, 'data-case-proof="paid"') !== false && strpos($page, gp_e(gp_t('case_ev_confirmed'))) !== false
	&& strpos($page, gp_e(gp_t('case_ev_customer'))) === false && substr_count($page, 'checked') === 1 && strpos($page, 'name="choice" value="keep" checked') !== false);
$page = $view($cc);
t_ok('... a solved CAPTCHA alone stays "Likely customer"', strpos($page, 'data-case-proof="confirmed"') !== false && strpos($page, gp_e(gp_t('case_ev_customer'))) !== false
	&& strpos($page, gp_e(gp_t('case_ev_confirmed'))) === false);
// ---- 2026.12.35: a monitored rule that matched a confirmed customer is never "ready", and says who they are
// 60 visitors that were shown the check and did not pass (which alone is "ready"), and what $extra adds.
$judge = function ($name, array $extra, $id = 'r-mon', $kind = 'rules') use ($PRODUCT, $UAP) {
	$code = $kind === 'lists' ? 'SH_IPL_BLOCK:' . $id : 'SH_RULE:' . $id;
	$rows = array();
	for ($i = 0; $i < 60; $i++) { $rows[] = row(7000 - $i, array('ip' => '198.51.100.' . $i, 'ua' => 'Walker/1.0', 'p' => $PRODUCT . '-' . $i, 'act' => 'challenge', 'rs' => array($code))); }
	foreach ($extra as $r) { $rows[] = $r; }
	$lx = scenario($name, $rows);
	$ev = gp_ready_compute($lx);
	$hits = array('h24' => 60, 'd7' => 60, 'ips' => 60, 'devs' => 0, 'tok' => 0.0);
	$item = array('id' => $id, 'name' => 'Old Chrome', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block', 'type' => 'block') + ($kind === 'rules' ? gp_rule_blank() : array());
	$in = array('snapshot' => array('dash' => array('readiness' => array('rules' => array($id => $hits), 'lists' => array('block:' . $id => $hits)))), 'ready' => $ev, 'role' => 'admin', $kind => array($item));
	$case = null;
	foreach (gp_cases($in) as $c) { if ($c['kind'] === 'ready') { $case = $c; } }
	$one = gp_ready_of($ev, $kind, $item);
	return array('ev' => $one, 'case' => $case, 'hint' => gp_dash_ready_hint($hits, $kind === 'lists' ? 'block' : '', $one)[0], 'in' => $in, 'hits' => $hits);
};
$hit = function ($ago, array $f, $id = 'r-mon') use ($PRODUCT, $UAP) { return row($ago, $f + array('ip' => '203.0.113.140', 'ua' => $UAP, 'p' => $PRODUCT, 'rs' => array('SH_RULE:' . $id), 'tok' => 'v')); };
$j0 = $judge('paid0', array());
t_ok('without a customer the monitored rule is "Ready to activate"', $j0['hint'] === 'ready' && $j0['case'] !== null && $j0['case']['title'] === gp_t('case_ready_t') && $j0['ev']['paid'] === 0);
$dev = 'dv-named00000001';
$paid2 = array($mark(9 * 86400, 'browser', array('ip' => '203.0.113.99', 'dev' => $dev, 'ua' => $UAP)),        // paid nine days ago, matched today from another address
	$hit(3000, array('dev' => $dev)), $hit(2900, array('dev' => $dev, 'ip' => '203.0.113.141')),
	$mark(2000, 'browser', array('ip' => '203.0.113.150', 'ua' => $UAP)), $hit(2500, array('ip' => '203.0.113.150', 'tok' => 'n')));
$j = $judge('paid1', $paid2);
$cu = $j['ev']['customers'];
t_ok('one that matched confirmed customers is "Review first", whatever else speaks for automation', $j['hint'] === 'review' && $j['ev']['paid'] === 2 && $j['ev']['asked'] === 60 && $j['ev']['passed'] === 2);
t_ok('... each is named: by device id, or by address when the mark has none, with the number of matches', count($cu) === 2 && $cu[0]['dev'] === $dev && $cu[0]['n'] === 2 && $cu[0]['bare'] === 0
	&& count($cu[0]['ips']) === 2 && $cu[1]['dev'] === '' && $cu[1]['ips'] === array('203.0.113.150') && $cu[1]['n'] === 1 && $cu[1]['bare'] === 1 && $cu[1]['ua'] === $UAP);
$c = $j['case'];
t_ok('... the alert stays, says so, and preselects "Keep monitoring"', $c !== null && $c['data']['state'] === 'review' && $c['title'] === gp_t('case_paidrule_t') && $c['id'] === $j0['case']['id']
	&& strpos($c['text'], '2 confirmed customers') !== false && first_choice($c) === 'wait');
$page = $view($c);
t_ok('... its page names them and links to their requests of the last 7 days', strpos($page, 'data-ready-customers="2"') !== false && strpos($page, $dev) !== false && strpos($page, '203.0.113.150') !== false
	&& strpos($page, gp_e('index.php?r=logs&from=' . date('Y-m-d', time() - 7 * 86400) . '&x=0&dev=' . $dev)) !== false && strpos($page, gp_e('&ip=203.0.113.150&ua=' . urlencode($UAP))) !== false
	&& stripos($page, 'looks safe to activate') === false && strpos($page, gp_e(gp_t('case_ready_t'))) === false);
// Who does not count: a customer outside the rule, a request without a device id a week after the payment, a gateway's mark.
$j = $judge('paidno', array($mark(3000, 'browser', array('ip' => '203.0.113.160', 'dev' => 'dv-other', 'ua' => $UAP)), row(2000, array('ip' => '203.0.113.160', 'ua' => $UAP, 'dev' => 'dv-other')),
	$mark(5 * 86400, 'browser', array('ip' => '203.0.113.161', 'ua' => $UAP)), $hit(2000, array('ip' => '203.0.113.161')), $mark(1000, 'server')));
t_ok('a customer the rule did not match, another visitor on the same address days later and a gateway keep nothing back', $j['hint'] === 'ready' && $j['ev']['paid'] === 0);
// One customer, some requests with the device id and some without, two payments a few hours apart: one name, every request once, two links.
$j = $judge('paidboth', array($mark(9000, 'browser', array('ip' => '203.0.113.170', 'dev' => 'dv-both', 'ua' => $UAP)), $mark(1000, 'browser', array('ip' => '203.0.113.170', 'dev' => 'dv-both', 'ua' => $UAP)),
	$hit(5000, array('ip' => '203.0.113.170', 'dev' => 'dv-both')), $hit(5100, array('ip' => '203.0.113.170', 'tok' => 'n'))));
$cu = $j['ev']['customers'];
t_ok('a customer seen with and without the device id is one customer, no request counted twice, with a link for each part', $j['ev']['paid'] === 1 && $cu[0]['n'] === 2 && $cu[0]['bare'] === 1
	&& count(gp_ready_customer_links($cu[0])) === 2 && strpos($j['case']['text'], 'matched a confirmed customer') !== false);
// A confirmed customer who used the basket is not a "possible" one as well.
$j = $judge('paidshop', array($mark(3000, 'browser', array('ip' => '203.0.113.180', 'dev' => 'dv-shop', 'ua' => $UAP)), row(3100, array('ip' => '203.0.113.180', 'ua' => $UAP, 'dev' => 'dv-shop', 'p' => '/cart', 'sc' => 0)),
	$hit(3200, array('ip' => '203.0.113.180', 'dev' => 'dv-shop', 'sc' => 0))));
t_ok('a confirmed customer is not counted again as a possible one', $j['ev']['paid'] === 1 && $j['ev']['possible'] === 0 && $j['hint'] === 'review');
// More customers than are named.
$rows = array();
for ($i = 0; $i < GP_READY_CUSTOMERS + 3; $i++) { $rows[] = $mark(3000 + $i, 'browser', array('ip' => '203.0.113.' . (190 + $i), 'dev' => 'dv-many' . $i, 'ua' => $UAP)); $rows[] = $hit(2000 + $i, array('ip' => '203.0.113.' . (190 + $i), 'dev' => 'dv-many' . $i)); }
$j = $judge('paidmany', $rows);
t_ok('every customer is counted, the first ten are named and the rest are said', $j['ev']['paid'] === GP_READY_CUSTOMERS + 3 && count($j['ev']['customers']) === GP_READY_CUSTOMERS
	&& strpos($view($j['case']), gp_e(sprintf(gp_t('ready_paid_more'), '3'))) !== false);
// A block list, and a rule with too few matches to be judged at all.
$j = $judge('paidlist', array($mark(3000, 'browser', array('ip' => '203.0.113.140', 'dev' => 'dv-list', 'ua' => $UAP)), $hit(2000, array('dev' => 'dv-list', 'rs' => array('SH_IPL_BLOCK:l-mon')))), 'l-mon', 'lists');
t_ok('the same for a monitored block list', $j['hint'] === 'review' && $j['case'] !== null && strpos($j['case']['text'], 'List Old Chrome matched a confirmed customer') === 0
	&& gp_dash_ready_hint($j['hits'], 'allow', $j['ev'])[0] === 'allow');
t_ok('with 1 match in 7 days it is "Review first" in the table too, without an alert', gp_dash_ready_hint(array('d7' => 1), '', $j['ev'])[0] === 'review'
	&& !array_filter(gp_cases(array('snapshot' => array('dash' => array('readiness' => array('lists' => array('block:l-mon' => array('h24' => 1, 'd7' => 1)))))) + $j['in']), function ($c) { return $c['kind'] === 'ready'; }));
// The old marks are not all read yet: not known, never ready.
t_ok('while payment marks are still being read nothing is ready', gp_dash_ready_hint($j0['hits'], '', array('paid_open' => true) + $j0['ev'])[0] === 'unknown'
	&& in_array(gp_t('ready_u_marks'), gp_ready_lines($j0['hits'], '', array('paid_open' => true) + $j0['ev'])['unknown'], true));
$lx = scenario('confirmed', array());                              // back to the marks of the request pages below
$sg = function (array $r) use ($lx) { $s = gp_confirm_signs(array($r), $lx); return $s ? $s[0][2] : ''; };
t_ok('the request pages: the customer is named, the gateway call says no visitor was marked, the faker gets nothing',
	$sg(array('rid' => 'x', 'dev' => 'dv-paid', 'ip' => '203.0.113.120', 'ua' => $UAP, 'ts' => $NOW - 4000)) === gp_t('sign_paid')
	&& $sg(array('rid' => 'c0ffee000002', 'dev' => '', 'ip' => '203.0.113.130', 'ua' => 'PayGateway/1.0', 'ts' => $NOW - 1500)) === gp_t('sign_paid_server')
	&& $sg(array('rid' => 'y', 'dev' => '', 'ip' => '203.0.113.122', 'ua' => $UAP, 'ts' => $NOW - 2500)) === '');
$sum = gp_marks_summary($NOW);
t_ok('Health: the marks of 24 h by where they came from, and the last one', $sum['n24'] === array('browser' => 2, 'server' => 1, 'staff' => 0) && $sum['customers'] === 2
	&& $sum['last'] === (int)($NOW - 1500) && $sum['complete']);
file_put_contents($dir . '/logs-confirmed/guard-' . date('Ymd') . '.jsonl', json_encode($mark(1, 'staff')) . "\n" . '{"o":1,"paid":1', FILE_APPEND);
clearstatcache();
$sum = gp_marks_summary($NOW);
t_ok('... a file that grew is read on from where it was left, a line still being written waits', $sum['n24'] === array('browser' => 2, 'server' => 1, 'staff' => 1) && $sum['last'] === (int)($NOW - 1));
$jobs_page = function ($confirm) use ($ROOT) { $health = array(); $role = 'admin'; $redis_up = true; ob_start(); require $ROOT . '/panel/views/jobs.php'; return ob_get_clean(); };
$none = array('n24' => array('browser' => 0, 'server' => 0, 'staff' => 0), 'last' => 0, 'customers' => 0, 'complete' => true);
$server_only = array('n24' => array('browser' => 0, 'server' => 3, 'staff' => 0), 'last' => (int)$NOW, 'customers' => 0, 'complete' => true);
t_ok('Health: "Connected" with its counts, "Server calls only", "Not connected" with what to do', strpos($jobs_page($sum), 'data-confirm="on"') !== false && strpos($jobs_page($sum), 'data-confirm-n24="4"') !== false
	&& strpos($jobs_page($server_only), 'data-confirm="server"') !== false && strpos($jobs_page($none), 'data-confirm="off"') !== false && strpos($jobs_page($none), gp_e(gp_t('oc_note_off'))) !== false);
$labels = function ($confirm) {
	$s = array('clf_labels' => array('positives' => 1, 'humans' => 2, 'needed' => 50, 'human_identities' => 2, 'positive_identities' => 1) + ($confirm === null ? array() : array('confirm' => $confirm)));
	return gp_clf_labels_html(gp_clf_labels($s));
};
t_ok('Models: not connected (also for a snapshot written before), server marks only, connected', strpos($labels(null), 'data-clf-confirm="off"') !== false
	&& strpos($labels(array('connected' => false, 'server' => 2)), 'data-clf-confirm="server"') !== false
	&& strpos($labels(array('connected' => true, 'browser' => 7)), 'data-clf-confirm="on"') !== false && strpos($labels(array('connected' => true, 'browser' => 7)), gp_e(gp_t('mdl_src_confirmed'))) !== false
	&& strpos($labels(null), gp_e(gp_t('mdl_src_confirmed'))) === false);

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
$base = array('n' => 40, 'visitors' => 40, 'ips' => 40, 'passed' => 0, 'possible' => 0, 'flooders' => 0, 'flood_n' => 0, 'scored' => 40, 'hi' => 0, 'score' => 5);
t_ok('the advice to switch the check on: shown to nobody or too few yes; shown to all of them no',
	$learn(array('asked' => 0, 'checked' => 0, 'check' => 'no') + $base) === true && $learn(array('asked' => 3, 'checked' => 3, 'check' => 'yes') + $base) === true
	&& $learn(array('asked' => 40, 'checked' => 40, 'check' => 'yes', 'passed' => 40) + $base) === false && $learn(false) === false && $learn(null) === false);
t_ok('an IP list switch carries an Undo like a rule switch', gp_undo_valid(gp_undo('iplists', array('do' => 'set', 'id' => 'l1', 'enabled' => '1', 'mode' => 'monitor'))) !== null);

// ------------------------------------------------------------------ 2026.12.32: faked basket requests
$addr = function ($ago, $ip, array $f = array()) { return row($ago, $f + array('ip' => $ip, 'p' => '/index.php', 'q' => 'route=checkout/cart/add', 'm' => 'POST', 'aj' => 1, 'nav' => 0, 'sc' => 0)); };
t_ok('cart/add by route, _route_ or path; the basket page, a remove and a look-alike search are no add',
	gp_cart_add('/index.php', 'route=checkout/cart/add') && gp_cart_add('/index.php', '_route_=checkout/cart/add') && gp_cart_add('/index.php', 'route=checkout%2Fcart.add')
	&& gp_cart_add('/cart/add', '') && gp_cart_add('/basket/add/12', '') && !gp_cart_add('/index.php', 'route=checkout/cart') && !gp_cart_add('/index.php', 'route=checkout/cart/remove')
	&& !gp_cart_add('/cart', '') && !gp_cart_add('/product/cart-adapter', '') && !gp_cart_add('/index.php', 'search=cart/add'));
$every = function ($n, $step) { $t = array(); for ($i = 0; $i < $n; $i++) { $t[] = 1000 + $i * $step; } return $t; };
t_ok('a flood is 15 add requests within a minute or 40 within ten: one fewer, or slower, is none', gp_basket_flood($every(15, 4)) && !gp_basket_flood($every(14, 4))
	&& !gp_basket_flood($every(15, 5)) && gp_basket_flood($every(40, 15)) && !gp_basket_flood($every(39, 15)) && !gp_basket_flood($every(40, 16)) && gp_basket_flood(array_reverse($every(77, 0.3))));
// The production case: one address, about 77 add requests at several per second, then blocked. And a person who added 3 things.
$rows = array();
for ($i = 0; $i < 77; $i++) { $rows[] = $addr(4000 - $i * 0.3, '203.0.113.90'); }
for ($i = 0; $i < 3; $i++) { $rows[] = $addr(4000 - $i * 90, '203.0.113.91'); }
foreach (array('203.0.113.90', '203.0.113.91') as $ip) { for ($i = 0; $i < 4; $i++) { $rows[] = row(3000 - $i, array('ip' => $ip, 'p' => '/product/1', 'act' => '403', 'sc' => 5, 'rs' => array('RULE:r-fl'))); } }
$lx = scenario('flood', $rows);
$wf = gp_wrong_compute($lx);
t_ok('77 add requests in 23 seconds and then blocked: no "possible customer" alert for it; the visitor with 3 adds has one', $wf['rule:r-fl']['visitors'] === 1 && $wf['rule:r-fl']['ips'] === array('203.0.113.91')
	&& $wf['rule:r-fl']['confirmed'] === 0);
t_ok('the flood is counted per visitor over every request', array_values(gp_flooders($lx['db'], time() - 86400)) === array(77));
// The same visitor, confirmed: it also solved a CAPTCHA.
$rows[] = row(2000, array('ip' => '203.0.113.91', 'p' => '/product/1', 'tl' => 'c', 'tok' => 'v', 'sc' => 5));
$wc = gp_wrong_compute(scenario('solved', $rows));
$cs = gp_cases(array('wrong' => $wc, 'role' => 'admin', 'rules' => array(array('id' => 'r-fl', 'name' => 'Flood', 'enabled' => true, 'mode' => 'enforce', 'action' => 'block') + gp_rule_blank())));
$sure = null; foreach ($cs as $c) { if ($c['kind'] === 'wrong') { $sure = $c; } }
t_ok('a visitor who solved a CAPTCHA is a confirmed one: "Possible false positive", and "Keep the block" is still the preselected choice', $wc['rule:r-fl']['confirmed'] === 1 && $sure !== null
	&& $sure['title'] === gp_t('case_wrong_t') && $sure['tone'] === 'bad' && array_keys(gp_case_choices($sure, 'admin')) === array('keep', 'let_test', 'allow'));
$sel = $sure['id']; $tab = 'open'; $done = array(); $role = 'admin'; $cases = array($sure);
ob_start(); require $ROOT . '/panel/views/cases.php'; $page = ob_get_clean();
t_ok('... its page ticks "Keep the block" and nothing else, and says that a program can solve a CAPTCHA too', substr_count($page, 'checked') === 1
	&& strpos($page, 'name="choice" value="keep" checked') !== false && strpos($page, gp_e(gp_t('case_ev_solvable'))) !== false && strpos($page, gp_e(sprintf(gp_t('case_ev_solved'), '1', '1'))) !== false);
// Readiness: a rule that matched a flooder has its requests as evidence, and the flooder is no possible customer.
$rows = array();
for ($i = 0; $i < 40; $i++) { $rows[] = $addr(3000 - $i * 0.5, '203.0.113.92', array('act' => 'allow', 'sh' => 1, 'rs' => array('SH_RULE:r-rd'))); }
for ($i = 0; $i < 3; $i++) { $rows[] = row(2000 - $i, array('ip' => '203.0.113.93', 'p' => '/cart', 'sc' => 0, 'sh' => 1, 'rs' => array('SH_RULE:r-rd'))); }
$rd = gp_ready_compute(scenario('readyfl', $rows));
$item = gp_ready_of($rd + array('@at' => time()), 'rules', array('id' => 'r-rd', 'updated_at' => 0));
t_ok('readiness counts a flooder apart from the possible customers', ($item['flooders'] ?? 0) === 1 && ($item['flood_n'] ?? 0) === 40 && ($item['possible'] ?? 0) === 1 && ($item['visitors'] ?? 0) === 2);

echo "PASS " . $PASS . "  FAIL " . $FAIL . "\n";
exit($FAIL === 0 ? 0 : 1);
