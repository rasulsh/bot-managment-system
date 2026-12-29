<?php
// The reading allowance (guard/allowance.php, panel/allowance.php, 2026.12.42), simulated. A made-up shop is logged for ten days in Preview;
// from those logs the panel's job measures the free part, looks for price watchers and publishes to a throwaway redis-server. Then the
// setting is On for four days: every page view is judged by the guard's own functions against that Redis, with simulated time, and the job
// runs every simulated hour. The clients:
//   people    customers who pay; heavy readers who never pay; a family and an office behind one address; many people on one mobile address;
//             a returning customer who looks at the same few products every day; and the visitor of the real case: 100 requests in 6 min 41 s
//             (35 page views of 29 products, 65 AJAX and basket requests), going on like that for two hours
//   bots      a person solves every CAPTCHA for them at once: one browser; new cookies each time; new cookies and a new home address each
//             time; price watchers with 50, 200 and 1,000 products; one that reads through fetch(); and several browser profiles at once
//             on one home address (5 and 20, new or a day old), so that the address looks shared
//   offices   of 30 and of 100 people with the same browser on one home address nobody has seen before, all of them new on that day
// Not simulated: the drawing and the checking of a CAPTCHA, and the rest of the guard (scripts/allowance-test.php does that over HTTP). It
// ends with a table: product pages a day, solves a day, people stopped.
//   php scripts/allowance-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
@ini_set('memory_limit', '1024M');
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-allow-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/data', $dir . '/analyzer', $dir . '/geo', $dir . '/lists') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63970) + 10;      // scripts/test-all.sh gives every suite its own ports
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true)
	. "; \$c['analyzer']['main_country'] = 'IR'; \$c['token_ttl'] = 2592000; \$c['limits']['device_hour'] = 400; \$c['limits']['device_day'] = 1500; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . $REDIS_PORT . ", 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json',
	'GV_AUDIT' => 'data/audit.jsonl', 'GV_ANALYZER_DIR' => 'analyzer', 'GV_GEO_DIR' => 'geo', 'GV_LISTS_DIR' => 'lists', 'GV_CAPTCHA_KEYS' => 'keys.php') as $k => $v) { putenv($k . '=' . $dir . '/' . $v); }
putenv('GV_LOGINDEX_DRIVER'); putenv('GV_GROUND_TRUTH');
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'filters', 'ui', 'reasons', 'live', 'logpage', 'monitor', 'flags', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'shell',
	'insights', 'cases', 'autopilot') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }

$PASS = 0; $FAIL = 0;
function t_ok($name, $cond, $detail = '') { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n"; } }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f) || is_link($f)) { @unlink($f); } elseif (is_dir($f) && basename($f) !== '.' && basename($f) !== '..') { cleanup($f); @rmdir($f); } } }
function redis_stop() {
	global $dir;
	$pid = (int)@file_get_contents($dir . '/redis.pid');
	if ($pid > 1) { posix_kill($pid, 15); for ($i = 0; $i < 50 && posix_kill($pid, 0); $i++) { usleep(50000); } }
	@unlink($dir . '/redis.pid');
	gp_redis(true);
}
function redis_start() {
	global $dir, $bin, $REDIS_PORT;
	@shell_exec(escapeshellarg($bin) . ' --port ' . $REDIS_PORT . ' --bind 127.0.0.1 --save "" --appendonly no --daemonize yes --pidfile '
		. escapeshellarg($dir . '/redis.pid') . ' --dir ' . escapeshellarg($dir) . ' >/dev/null 2>&1');
	for ($i = 0; $i < 60 && !gp_redis(true); $i++) { usleep(100000); }
}
register_shutdown_function(function () use ($dir) { if (getenv('GV_AP_KEEP') !== '1') { redis_stop(); cleanup($dir); @rmdir($dir); } });
if (GpLxDb::available() === '') { echo "FAIL  this PHP has neither pdo_sqlite nor sqlite3 (run scripts/setup-dev.sh)\n"; exit(1); }
if (!function_exists('posix_kill')) { echo "FAIL  this PHP has no posix extension\n"; exit(1); }
$bin = (string)getenv('GV_REDIS_BIN');
if ($bin === '') { $bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null')); }
if ($bin === '') { echo "FAIL  redis-server not found (run scripts/setup-dev.sh)\n"; exit(1); }
redis_start();
t_ok('a throwaway redis-server answers', (bool)gp_redis());
mt_srand(42);

// ------------------------------------------------------------------ the shop
$off = 20 - (int)gmdate('G'); if ($off > 14) { $off -= 24; } if ($off < -12) { $off += 24; }
date_default_timezone_set('Etc/GMT' . ($off > 0 ? '-' : '+') . abs($off));             // always the same local time of day
$PRE = 10; $LIVE = 4;
$BEGIN = strtotime('today') - ($PRE + $LIVE - 1) * 86400;
$T0 = $BEGIN + $PRE * 86400;                       // switched on at midnight
$END = $BEGIN + ($PRE + $LIVE) * 86400;
const MOBILE = 44244, HOME = 58224;
$CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
$ANDROID = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
$IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
$WHO = array(); $EVENTS = array(); $MARKS = array(); $SEQ = 0; $LOG = array(); $BUDGET = array();
function who($id, $person, $scen, $ip, $ua, $asn, array $o = array()) {
	global $WHO;
	// cookies: a new device after so many pages (0 = keeps it). addresses: a new address with it.
	$WHO[$id] = $o + array('person' => $person, 'scen' => $scen, 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'cookies' => 0, 'addresses' => false, 'fetch' => false, 'profiles' => 0, 'keep' => false, 'solves' => true, 'gen' => 0, 'born' => array(), 'opened' => 0, 'days' => array(), 'story' => array(), 'home' => $ip);
	return $id;
}
function dev($id) { global $WHO; return substr(md5('dev' . $id . '|' . $WHO[$id]['gen']), 0, 24); }
function ev($ts, $id, $kind, $x = '') { global $EVENTS, $BEGIN; $EVENTS[intdiv((int)$ts - $BEGIN, 3600)][] = array($ts, $id, $kind, $x); }       // kind: page | ajax | add
function item($n) { return '/product/item-' . (int)$n; }
function popular() { return (int)floor(3000 * pow(mt_rand() / mt_getrandmax(), 2.5)); }
function visit($id, $ts, $products, $listings = 1, $buy = false) {
	global $MARKS;
	ev($ts, $id, 'page', '/');
	for ($i = 0; $i < $listings; $i++) { ev($ts + 5 + $i * 40, $id, 'page', '/category/c' . mt_rand(1, 60)); }
	for ($i = 0; $i < $products; $i++) { $ts += mt_rand(15, 70); ev($ts, $id, 'page', item(popular())); ev($ts + 1, $id, 'ajax', '/index.php?route=product/product/review&product_id=1'); }
	if ($buy) { ev($ts + 20, $id, 'add', '71'); ev($ts + 60, $id, 'page', '/index.php?route=checkout/checkout'); $MARKS[] = array($ts + 200, $id); }
	return $ts;
}
$ALL = $PRE + $LIVE;
$at = function ($d, $h0 = 9, $h1 = 20) use ($BEGIN) { return $BEGIN + $d * 86400 + mt_rand($h0 * 3600, $h1 * 3600); };
// ---- people. Most read 3 to 17 products; one customer in 40 read 37 products and 45 listing pages, so that the measured numbers are those of the
// real shop in December 2026 (111 and 135) and the cap of 60 product pages decides. --cap N: another cap (0 = none), to compare.
$busy = ($off + 24) % 24; $busy = $busy >= 9 && $busy <= 13 ? 14 : 9;              // the pages of a day are counted by UTC days: not over that midnight
for ($i = 0; $i < 420; $i++) {
	$id = who('cust' . $i, true, 'customers who pay', '5.' . (62 + intdiv($i, 200)) . '.' . $i % 200 . '.9', $i % 2 ? $IPHONE : $CHROME, HOME);
	if ($i % 40 === 0) {
		$t = $at($i % $ALL, $busy, $busy + 3);
		for ($k = 0; $k < 45; $k++) { ev($t + $k * 40, $id, 'page', '/category/c' . ($k + 1)); if ($k < 37) { ev($t + $k * 40 + 15, $id, 'page', item($i * 7 + $k * 60)); } }
		ev($t + 1900, $id, 'page', '/index.php?route=checkout/checkout'); $MARKS[] = array($t + 2000, $id);
		continue;
	}
	visit($id, $at($i % $ALL), 3 + $i % 15, 1 + $i % 7, true);
	if ($i % 3 === 0 && $i % $ALL > 1) { visit($id, $at($i % $ALL - 1), 2 + $i % 9, 2); }
}
for ($i = 0; $i < 2; $i++) { $id = who('keen' . $i, true, 'customers who read 60 and 170, then pay', '5.70.' . $i . '.9', $i % 2 ? $IPHONE : $CHROME, HOME); visit($id, $at($PRE + $i % $LIVE, 9, 16), 60 + 110 * $i, 6, true); }
for ($i = 0; $i < 160; $i++) { $id = who('vis' . $i, true, 'visitors who do not buy', '31.7.' . $i . '.9', $i % 2 ? $ANDROID : $CHROME, $i % 2 ? MOBILE : HOME); for ($d = $i % 4; $d < $ALL; $d += 4) { visit($id, $at($d), mt_rand(1, 14), mt_rand(1, 6)); } }
for ($i = 0; $i < 12; $i++) {                       // 60 to 225 products a day
	$id = who('heavy' . $i, true, 'heavy readers who never pay', '31.8.' . $i . '.9', $i % 2 ? $CHROME . ' h' . $i : $IPHONE, HOME);
	for ($d = $PRE - 2; $d < $ALL; $d++) { visit($id, $at($d, 8, 16), 60 + 15 * $i, 5 + $i); }
}
for ($i = 0; $i < 5; $i++) { $id = who('fam' . $i, true, 'a family of 5, one address, same phones', '31.9.2.2', $IPHONE, HOME); for ($d = $PRE - 3; $d < $ALL; $d++) { visit($id, $at($d, 18, 19), mt_rand(12, 25), 3); } }
for ($i = 0; $i < 30; $i++) { $id = who('off' . $i, true, 'an office of 30, one address, same PCs', '31.9.3.3', $CHROME, HOME); for ($d = $PRE - 3; $d < $ALL; $d++) { visit($id, $at($d, 9, 11), mt_rand(3, 15), 2); } }
// ---- everybody new on the first day of "On", at an address the logs do not know.
foreach (array(30, 100) as $many) { for ($i = 0; $i < $many; $i++) { visit(who('new' . $many . '-' . $i, true, 'an office of ' . $many . ', same PCs, all new that day', '31.9.4.' . $many, $CHROME, HOME), $at($PRE, 9, 11), mt_rand(3, 15), 2); } }
for ($i = 0; $i < 20; $i++) { ev($at($PRE - 2 + $i % 2), 'vis' . $i, 'ajax', '/category/c1?page=2'); }      // the shop's own "more products" button
// Requests of scripts that are no page anybody loaded: 40 a list or a check refused, and bots: one verified, blocked once before the guard had verified it, and one that uses the name of a crawler.
$raw = array(array('scr', $CHROME . ' s', 40, array('act' => '403')), array('good', 'Mozilla/5.0 (compatible; ShopBot/1.0)', 30, array('act' => 'allow_bot', 'botv' => 'ok')), array('good', 'Mozilla/5.0 (compatible; ShopBot/1.0)', 5, array('act' => '403')),
	array('good', 'Mozilla/5.0 (compatible; ShopBot/1.0)', 5, array('act' => 'allow')), array('claim', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 25, array('act' => 'allow')));
foreach ($raw as $k => $x) { $id = who('raw' . $k, false, 'refused scripts and bots', '31.13.' . strlen($x[0]) . '.9', $x[1], HOME, array('bare' => true, 'row' => $x[3])); for ($i = 0; $i < $x[2]; $i++) { ev($BEGIN + ($PRE - 2) * 86400 + 36000 + $k * 600 + $i * 5, $id, 'ajax', '/product/r' . $i); } }
// Page views in the browser of an Android app, as the log had them before 2026.12.43: flagged as AJAX.
foreach (array('Mozilla/5.0 (Linux; Android 14; SM-A546E; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36 Instagram 390.0.0.28.85 Android',
	'Mozilla/5.0 (Linux; Android 12; Pixel 5; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36') as $i => $u) { $id = who('app' . $i, true, 'the browser inside an app', '31.11.' . $i . '.9', $u, HOME); for ($k = 0; $k < 2 + $i; $k++) { ev($at($PRE - 1), $id, 'ajax', '/product/app' . $k); } }
for ($i = 0; $i < 200; $i++) { $id = who('mob' . $i, true, '200 people on one mobile address', '5.120.1.1', $ANDROID, MOBILE); for ($d = $PRE - 2 + $i % 2; $d < $ALL; $d += 2) { visit($id, $at($d), mt_rand(2, 15), 2); } }
for ($i = 0; $i < 10; $i++) {                       // the same 4 to 13 products every day, twice, never buys
	$id = who('ret' . $i, true, 'returning, the same 4 to 13 products daily', '31.10.' . $i . '.9', $i % 2 ? $IPHONE : $CHROME, HOME);
	for ($d = 1; $d < $ALL; $d++) { foreach (array($at($d, 9, 12), $at($d, 15, 20)) as $t) { for ($k = 0; $k < 4 + $i; $k++) { ev($t += 40, $id, 'page', item(100 * $i + $k)); } } }
}
// ---- the real case, and the same visitor for two hours. One round: 100 requests in 401 s, 35 page views (29 products, home, category, 4 already open).
$round = function ($id, $t, $n) {
	$p = function ($k) use ($n) { return item(500000 + $n * 100 + $k); };
	ev($t, $id, 'page', $n ? '/category/figures-' . $n : '/');
	ev($t + 8, $id, 'page', $p(0));                                                       // the ready-made PC, read for 20 s
	for ($k = 1; $k <= 8; $k++) { ev($t + 28 + $k * 0.4, $id, 'page', $p($k)); }             // its parts, in tabs
	for ($k = 1; $k <= 8; $k++) { ev($t + 60 + $k * 12, $id, 'add', (string)(900 + $n * 100 + $k)); }
	for ($k = 1; $k <= 4; $k++) { ev($t + 170 + $k * 10, $id, 'page', $p($k)); }
	ev($t + 225, $id, 'page', '/category/figures');
	for ($k = 9; $k <= 28; $k++) { ev($t + 240 + ($k - 9) * 0.5, $id, 'page', $p($k)); }     // 20 figures of a category, in tabs
	for ($k = 0; $k < 57; $k++) { ev($t + 10 + $k * 6.8, $id, 'ajax', '/index.php?route=common/cart/info'); }
};
$round(who('real', true, 'the real case: 100 requests in 6 min 41 s', '31.11.1.9', $CHROME . ' r1', HOME), $T0 + 10 * 3600, 0);
foreach (array('two' => 'the same for two hours, does not pay', 'twopay' => 'the same for two hours, pays after 20 min') as $id => $s) {
	who($id, true, $s, $id === 'two' ? '31.11.2.9' : '31.11.3.9', $CHROME . ' r2', HOME);
	for ($n = 0; $n < 18; $n++) { $round($id, $T0 + 14 * 3600 + $n * 401, $n); }
}
$MARKS[] = array($T0 + 14 * 3600 + 1200, 'twopay');
// ---- bots. Each wants a page every 40 s for 16 hours a day: 1,440 products a day.
$bot = function ($id, $d0, $base, $days = 99) use ($BEGIN, $ALL) {
	$n = 0; $gap = 40; $listing = 10;
	for ($d = $d0; $d < min($ALL, $d0 + $days); $d++) { for ($t = $BEGIN + $d * 86400 + 7 * 3600; $t < $BEGIN + ($d + 1) * 86400 - 3600; $t += $gap) { ev($t + mt_rand(0, 9), $id, 'page', $n % $listing === 0 ? '/category/all?page=' . (2 + intdiv($n, $listing) % 900) : item($base + $n)); $n++; } }
};
// Two visitors who ask for products with other methods, on the day before "On"; one of them has no token.
foreach (array('POST', 'POST', 'POST', 'PUT') as $k => $m) { ev($T0 - 40000 + $k * 60, $k < 3 ? who('meth', false, 'other methods', '31.12.1.9', $CHROME . ' m', HOME, array('method' => $m)) : who('bare', false, 'other methods, no token', '31.12.2.9', $CHROME . ' n', HOME, array('method' => $m, 'bare' => true)), 'page', $k < 3 ? '/product/m' . $k : '/index.php/product/m0'); }
$bot(who('one', false, 'solves all, one browser', '2.178.1.1', $CHROME . ' b1', HOME), $PRE, 1000000);
$bot(who('drop', false, 'solves all, new cookies every 40 pages', '2.178.1.2', $CHROME . ' b2', HOME, array('cookies' => 40)), $PRE, 2000000);
$bot(who('move', false, 'solves all, new cookies and address every 40', '2.178.1.3', $CHROME . ' b3', HOME, array('cookies' => 40, 'addresses' => true)), $PRE, 3000000);
$bot(who('lazy', false, 'solves all, new cookies and address every 200', '2.178.1.4', $CHROME . ' b4', HOME, array('cookies' => 200, 'addresses' => true)), $PRE, 4000000);
$bot(who('fetch', false, 'solves all, reads through fetch()', '2.178.1.5', $CHROME . ' b5', HOME, array('fetch' => true)), $PRE, 5000000, 2);
$bot(who('post', false, 'solves all, asks with POST', '2.178.1.6', $CHROME . ' b6', HOME, array('fetch' => true, 'method' => 'POST')), $PRE, 5500000, 2);
foreach (array(array(5, false, true), array(20, false, true), array(20, false, false), array(5, true, true), array(20, true, true), array(20, true, false)) as $k => $x) {        // the first day of "On"; kept ones were there the day before
	$bot(who("prof$k", false, $x[0] . ' profiles at once, ' . ($x[1] ? 'a day old' : 'new') . ', ' . ($x[2] ? 'solves all' : 'solves nothing'), '2.178.2.' . (1 + $k), $CHROME . " p$k", HOME, array('profiles' => $x[0], 'keep' => $x[1], 'solves' => $x[2])), $PRE - ($x[1] ? 1 : 0), 7000000 + 100000 * $k, $x[1] ? 2 : 1);
}
foreach (array(50, 200, 1000) as $k => $many) {
	$id = who('watch' . $many, false, 'price watcher, ' . number_format($many) . ' products a day', '2.179.1.' . $many % 251, $CHROME . ' w' . $many, HOME);
	for ($d = 1; $d < $ALL; $d++) { for ($i = 0; $i < $many; $i++) { ev($BEGIN + $d * 86400 + 8 * 3600 + $i * 50, $id, 'page', item(6000000 + $k * 10000 + $i)); } }
}

// ------------------------------------------------------------------ the guard
function guard($ts, $id, $kind, $x) {
	global $WHO, $LOG, $SEQ, $T0, $BUDGET;
	$w = &$WHO[$id];
	$now = (int)$ts; $day = date('Ymd', $now);
	$t = &$w['days'][$day];
	if ($t === null) { $t = array('product' => array(), 'listing' => array(), 'solves' => 0, 'stopped' => 0, 'wait' => 0, 'limit' => 0, 'hour' => array(), 'n' => 0); }
	$cfg = gp_cfg(); $on = $now >= $T0;
	$ajax = $kind !== 'page' || $w['fetch'];
	list($p, $q) = array_pad(explode('?', $kind === 'add' ? '/index.php?route=checkout/cart/add' : $x, 2), 2, '');
	parse_str($q, $params);
	if ($w['profiles']) { $w['gen'] = ($w['keep'] ? '' : $day . '-') . 'p' . (++$w['opened'] % $w['profiles']); }
	if ($kind === 'page' && $w['cookies'] && $w['opened'] >= $w['cookies']) {
		$w['opened'] = 0; $w['gen']++;
		if ($w['addresses']) { $w['ip'] = '2.' . (180 + $w['gen'] % 8) . '.' . intdiv($w['gen'], 8) % 250 . '.' . (1 + $w['gen'] % 200); }
	}
	$put = function (array $f) use (&$LOG, &$w, $id, $ts, $p, $q, &$SEQ, &$ajax, $kind) {
		$LOG[] = $f + ($w['row'] ?? array()) + array('v' => 5, 'rid' => sprintf('%012x', 0xa00000000 + ++$SEQ), 'ts' => round($ts + ($SEQ % 900) / 1000, 3), 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'm' => $kind === 'add' ? 'POST' : ($w['method'] ?? 'GET'), 'p' => $p, 'q' => $q,
			'aj' => $ajax ? 1 : 0, 'nav' => $ajax ? 0 : 1, 'gate' => 1, 'tok' => empty($w['bare']) ? 'v' : 'm', 'dev' => empty($w['bare']) ? dev($id) : '', 'sf' => '', 'al' => 1, 'hc' => 12, 'sc' => 5, 'esc' => 5, 'rs' => array(), 'bot' => '', 'ref' => '', 'botv' => '', 'hold' => 0, 'ovr' => '', 'act' => 'allow', 'sh' => 0,
			'ms' => 1.0, 'cc' => 'IR', 'asn' => $w['asn'], 'tl' => 'p');
	};
	$t['n']++;
	$born = &$w['born'][$w['gen']]; $born = $born ?? $now;          // when the token of this device was issued
	$h = date('H', $now); $t['hour'][$h] = ($t['hour'][$h] ?? 0) + 1;
	$f = array('path' => $p, 'params' => $params, 'ipn' => gv_ip_net($w['ip']), 'ua' => $w['ua']);
	$conn = gp_redis();
	$token = function () use (&$born, $id, $cfg) { $p = dev($id) . '.' . $born; return $p . '.' . hash_hmac('sha256', $p, $cfg['secret']); };
	$f['cookies'] = array($token());
	$page = $kind === 'add' ? array('', 0) : gv_al_page($p, $params, $cfg);
	$story = function ($what) use (&$w, &$t, $ts) { $w['story'][] = array($ts, $what, count($t['product'])); };
	for ($try = 0; $try < 5; $try++) {
		$v = ''; $al = $on ? gv_al_begin($cfg, $f, dev($id), $page, true, $w['asn'], $now) : null;
		if ($al !== null) {
			$r = array_combine(array_keys($al['cmds']), gv_redis_pipeline($conn, array_values($al['cmds'])));
			$v = gv_al_verdict($al, function ($k) use ($r) { return $r[$k] ?? null; }, $cfg);
		}
		$why = '';
		if ($v === 'stop' || $v === 'watch') { $t['stopped']++; if ($t['stopped'] === 1) { $story('stop'); } $put(array('act' => '429', 'rs' => array($v === 'stop' ? 'READ_STOP' : 'READ_WATCH'))); return; }
		if ($v === 'ask') { $why = 'READ_ASK'; }
		elseif ($on) {                                   // the hourly and daily limits of the device, with captcha.device_budget on
			$lift = $al !== null && !$al['exempt'] ? gv_al_lift($t['hour'][$h], $t['n'], $al['solves'], $cfg) : array(true, true);
			if (!$lift[0]) { if ($ajax || !$lift[1]) { $t['limit']++; $put(array('act' => '429', 'rs' => array('DEV_HOUR'))); return; } $why = 'DEV_HOUR'; }
		}
		if ($al !== null && !empty($al['mark'])) { gv_redis_pipeline($conn, $al['mark']); }
		if ($why === '') { break; }
		// fetch() gets the short refusal; the bot then opens that page in the browser, where the person solves the CAPTCHA.
		if ($ajax) { $put(array('act' => 'challenge', 'rs' => array($why, 'CAPT_NEEDED'))); $ajax = false; }
		$b = $w['ip'] . '|' . intdiv($now, 900); $BUDGET[$b] = ($BUDGET[$b] ?? 0) + 1;
		if ($BUDGET[$b] > (int)$cfg['captcha']['ip_budget']) { $t['wait']++; if ($t['wait'] === 1) { $story('wait'); } $put(array('act' => '429', 'rs' => array($why, 'CAPT_BUDGET'))); return; }
		$put(array('act' => 'challenge', 'cap' => 'show', 'rs' => array($why)));
		if (!$w['solves']) { $t['wait']++; return; }
		gv_al_solved($conn, $f, dev($id), $now, $cfg); $born = $now; $f['cookies'] = array($token()); $t['solves']++; $story($why === 'READ_ASK' ? 'solve' : 'solve, hourly limit');
		$put(array('act' => 'token_issued', 'cap' => 'ok', 'ct' => 9));
	}
	if ($al !== null && $v === 'ok') { gv_redis_pipeline($conn, gv_al_add_cmds($al)); }
	list($k, $key) = $page;
	if ($k !== '') { $t[$k][$key] = true; if (!$w['profiles']) { $w['opened']++; } }
	$put($kind === 'add' ? array('bp' => $x) : array());
}
function play($hour) {
	global $EVENTS, $LOG, $dir, $BEGIN, $MARKS, $WHO;
	$LOG = array(); $list = $EVENTS[$hour] ?? array(); unset($EVENTS[$hour]);
	usort($list, function ($a, $b) { return $a[0] <=> $b[0]; });
	foreach ($list as $e) { guard($e[0], $e[1], $e[2], $e[3]); }
	foreach ($MARKS as $m) { $w = $WHO[$m[1]]; if (intdiv((int)$m[0] - $BEGIN, 3600) === $hour) { $LOG[] = array('v' => 5, 'ts' => $m[0], 'o' => 1, 'of' => 'r' . $m[1], 'who' => 'browser', 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'dev' => dev($m[1]), 'paid' => 1); } }
	$by = array(); foreach ($LOG as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
	foreach ($by as $d => $l) { file_put_contents($dir . '/logs/guard-' . $d . '.jsonl', implode("\n", $l) . "\n", FILE_APPEND); }
	return count($LOG);
}
function job($now) { gp_lx_run(array('budget' => 0)); $r = gp_al_run(gp_lx_state(true), $now); if ($r['error'] !== '') { t_ok('the job runs', false, $r['error']); } return $r; }
function day_of($id, $d) { global $WHO, $BEGIN; return $WHO[$id]['days'][date('Ymd', $BEGIN + $d * 86400)] ?? null; }

// ------------------------------------------------------------------ Preview
$cap = ($i = array_search('--cap', $argv, true)) ? (int)$argv[$i + 1] : 60;
t_ok('a new installation: at most 60 free product pages, no cap for listing pages', gp_cfg()['allowance']['free_products'] === 60 && gp_cfg()['allowance']['free_listings'] === 0);
gp_config_save(($cap !== 60 ? array('allowance.free_products' => $cap) : array()) + array('captcha.device_budget' => true, 'panel.product_section' => 'product'), 'owner', '');
$rows = 0; $secs = array();
for ($h = 0; $h < $PRE * 24; $h++) { $rows += play($h); }
gp_lx_request_set('backfill', 'test', 29);
for ($i = 0; $i < 40 && (gp_lx_status()['backfill']['state'] ?? '') !== 'done'; $i++) { gp_lx_run(array('budget' => 0)); }
for ($i = 0; $i < 9; $i++) { $secs[] = job($T0 - 1800 + 60 * $i)['seconds']; }
$s = gp_al_state(); $pe = $s['people'];
t_ok('Preview is the setting a new installation has', gp_al_mode() === 'preview');
t_ok('measured from the people: three times what the busiest open', $pe['product']['measured'] === 111 && $pe['product']['top'] === 37 && $pe['listing']['limit'] === 135, json_encode($pe));
t_ok('the free part is the smaller of the measured limit and the cap; 0 is no cap', $s['limits'] === array('product' => $cap ? min(111, $cap) : 111, 'listing' => 135), json_encode($s['limits']));
$x = $pe['product']['sides'];
t_ok('on whom it was measured is kept: confirmed and likely people, how many read more, the busiest, and the number as counted before', $x['paid']['n'] >= 200 && $x['paid']['top'] === 37 && $x['paid']['more'] === 0 && $x['paid']['max'] === 37 && $x['paid']['was'] === 37 && isset($pe['listing']['sides']['paid']), json_encode($x));
t_ok('from how many same products on a client is a watcher: at least 20, and three times what people do', $pe['same']['limit'] === max(20, 3 * $pe['same']['top']) && $pe['same']['top'] < 20, json_encode($pe['same']));
// Days are UTC days. This test chooses its time zone by the hour it runs in; when UTC midnight then falls into the visiting hours (9 to 21), one visiting day is
// two days, and a heavy customer of two days (heavy10) can have come back on "three": one more with 5 or more, never one more with 10 or 20.
$split = ($off + 24) % 24 >= 9 && ($off + 24) % 24 <= 21;
t_ok('how often all visitors come back to the same products is shown: 9 people with 5 or more, 4 of them with 10 or more, and the three watchers', ($pe['same']['all'] == array(5 => 12, 10 => 7, 20 => 3) || ($split && $pe['same']['all'] == array(5 => 13, 10 => 7, 20 => 3))), json_encode($pe['same']['all']));
printf("      the same products on 3 of 7 days: 5 or more %d visitors, 10 or more %d, 20 or more %d\n", $pe['same']['all'][5], $pe['same']['all'][10], $pe['same']['all'][20]);
t_ok('the three price watchers are found, by device and by address, and nobody else', array_diff(array(dev('watch50'), dev('watch200'), dev('watch1000')), array_keys($s['watch'])) === array() && !array_filter($s['watch'], function ($w) { return strncmp($w['ip'], '2.179.1.', 8) !== 0; }),
	json_encode(array_map(function ($w) { return array($w['ip'], $w['same']); }, $s['watch'])));
$w = $s['watch'][dev('watch200')] ?? array('same' => 0, 'days' => array());
t_ok('the evidence: how many of the same products, on which days', $w['same'] === 200 && count($w['days']) === 7 && reset($w['days']) === array(200, 200) && strpos(gp_al_same_words($w), '200 products opened on 3 days or more: ' . date('Y-m-d', $T0 - 7 * 86400) . ': 200 of its 200') === 0, gp_al_same_words($w));
t_ok('Preview: how many product and listing pages scripts loaded, for how many visitors, and which', array($s['scripts']['n'], $s['scripts']['refused'], $s['scripts']['visitors'], $s['scripts']['listing'], $s['scripts']['top'][0] ?? null) === array(20, 40, 20, array(20, 1), array('/category/c1?page=2', 'listing', 20, 20)), json_encode($s['scripts']));
t_ok('Preview: page views of in-app browsers that older rows call scripts stand apart, with the day of the change', $s['scripts']['apps'] === array(5, 2) && $s['scripts']['since'] === $s['inapp'] && $s['inapp'] === $T0 - 1800, json_encode($s['scripts']));
$late = gp_al_calls(gp_lx_state(true)['db'], $T0, 'scripts', $T0 - 5 * 86400);
t_ok('...rows from after the change are what their flag says, whatever the User-Agent claims', $late['apps'] === array(0, 0) && $late['n'] === 25, json_encode($late));
t_ok('which User-Agents are the browser of an Android app', !array_filter(array($ANDROID => false, $IPHONE => false, $CHROME => false, 'Mozilla/5.0 (Linux; Android 12; x; wv) Chrome/143.0' => true, 'Mozilla/5.0 (Linux; Android 12) Version/4.0 Chrome/143.0 Mobile' => true,
	'Mozilla/5.0 (iPhone) Mobile/15E148 Instagram 390.0' => false, 'Mozilla/5.0 (Linux; Android 14) Chrome/141 Mobile [FB_IAB/FB4A;FBAV/500.0]' => true), function ($want, $ua) { return gp_al_app_browser($ua) !== $want; }, ARRAY_FILTER_USE_BOTH));
$nets = gp_al_nets($s); $of = function ($ip) use ($nets) { foreach ($nets as $a) { if ($a['ip'] === $ip) { return $a; } } return null; };
t_ok('Preview: how many product pages were asked with another method, which methods, from how many visitors, without a token, and which; /index.php/product/x is /product/x', array($s['methods']['n'], $s['methods']['methods'], $s['methods']['visitors'], $s['methods']['bare'], $s['methods']['product'], $s['methods']['top'][0] ?? null)
	=== array(4, array('POST' => 3, 'PUT' => 1), 2, 1, array(4, 3), array('/product/m0', 'product', 2, 2)) && gp_al_csv_rows('methods', $s)[1] === array('/product/m0', 'product', 2, 2), json_encode($s['methods']));
t_ok('Preview: the shared and the mobile addresses with the most pages, their cookies, new ones, pages and solves', ($of('5.120.1.1')['net'] ?? '') === 'mobile' && $of('5.120.1.1')['cookies'] >= 90 && ($of('31.9.3.3')['net'] ?? '') === 'shared' && $of('31.9.3.3')['cookies'] === 30 && $of('31.9.3.3')['product'] > 100, json_encode(array($of('5.120.1.1'), $of('31.9.3.3'))));
t_ok('Preview publishes nothing and counts nothing in Redis', (array)gv_redis_cmd(gp_redis(), array('KEYS', gv_key('al') . '*')) === array());
$items = array(); foreach ($s['days'] as $d) { $items = array_merge($items, $d['items']); }
$scen = function ($ip) use ($WHO) { foreach ($WHO as $w) { if ($w['home'] === $ip) { return $w['scen']; } } return $ip; };
$met = array(); foreach ($items as $it) { $met[$scen($it['ip'])][$it['refused'] ? 'stopped' : 'asked'] = ($met[$scen($it['ip'])][$it['refused'] ? 'stopped' : 'asked'] ?? 0) + 1; }
$allowed = array('heavy readers who never pay', '5 profiles at once, a day old, solves all', '20 profiles at once, a day old, solves all', '20 profiles at once, a day old, solves nothing', 'price watcher, 50 products a day', 'price watcher, 200 products a day', 'price watcher, 1,000 products a day');
t_ok('Preview, 7 days: it would have met only heavy readers, price watchers and the bots of the day before', count($s['days']) === 7 && $met && !array_diff(array_keys($met), $allowed), json_encode($met));
$csv = gp_al_csv_rows('allowance', $s);
t_ok('the CSV has every line with basket and paid', count($csv) === count($items) + 1 && in_array('paid', $csv[0], true) && in_array('added_to_basket', $csv[0], true) && count($csv[1]) === count($csv[0]));
$role = 'admin'; $_SESSION = array('csrf' => 'x');
$page = function () use ($ROOT) { $role = 'admin'; $ap = gp_ap_state(); $al = gp_al_state(); $pv = gp_ap_preview(); $no_index = false; $now = time(); ob_start(); require $ROOT . '/panel/views/autopilot.php'; return ob_get_clean(); };
$html = $page();
t_ok('the page shows the preview and the watchers', strpos($html, 'data-al-table="preview"') !== false && strpos($html, 'data-al-table="watchers"') !== false && strpos($html, 'data-al-mode="preview"') !== false && strpos($html, 'data-al-table="scripts"') !== false && strpos($html, 'data-al-apps="5|2"') !== false && strpos($html, 'data-al-table="methods"') !== false && strpos($html, 'data-al-table="addresses"') !== false && !preg_match('/>\s*(al|ap)_[a-z_]+\s*</', $html));
printf("\nPreview of 7 days: %s\n\n", implode('; ', array_map(function ($k, $v) { return $k . ': ' . json_encode($v); }, array_keys($met), $met)));

// ------------------------------------------------------------------ On
t_ok('switched on', gp_al_set_mode('on', 'owner', ''));
job($T0 - 60);
$h = gv_redis_cmd(gp_redis(), array('HGETALL', gv_key('alc')));
$pub = array(); for ($i = 0; is_array($h) && $i + 1 < count($h); $i += 2) { $pub[$h[$i]] = $h[$i + 1]; }
t_ok('published: the free part, the mobile networks, the watchers, the shared addresses', ($pub['_l'] ?? '') === $s['limits']['product'] . '|' . $s['limits']['listing'] && ($pub['a' . MOBILE] ?? '') === 'm' && ($pub[dev('watch50')] ?? '') === 'w'
	&& ($pub[gv_al_browser('31.9.2.2', $IPHONE)] ?? '') === 's' && ($pub[gv_al_browser('31.9.3.3', $CHROME)] ?? '') === 's' && !isset($pub[dev('fam0')]), json_encode(array_count_values($pub)));
$marks = array_column($MARKS, null, 1);
for ($h = $PRE * 24; $h < $ALL * 24; $h++) {
	$t = $BEGIN + ($h + 1) * 3600;
	if (empty($EVENTS[$h])) { continue; }
	if ($h >= ($PRE + 1) * 24 && $h % 3) { $rows += play($h); continue; }          // after the first day the job runs every three hours: it takes most of the time here
	// Who pays reaches the guard with the next run of the job, a minute later; here the hour is cut at the one payment that matters.
	if ($h === $PRE * 24 + 14) {
		$cut = $T0 + 14 * 3600 + 1260; $list = $EVENTS[$h];
		$EVENTS[$h] = array_filter($list, function ($e) use ($cut) { return $e[0] < $cut; }); $rows += play($h); $x = $MARKS; job($cut);
		$MARKS = array(); $EVENTS[$h] = array_filter($list, function ($e) use ($cut) { return $e[0] >= $cut; }); $rows += play($h); $MARKS = $x;
	} elseif ($h >= $PRE * 24 + 7 && $h < $PRE * 24 + 10) {                 // the morning of the new offices and profiles: the job every 10 minutes, as in real life
		$list = $EVENTS[$h];
		for ($k = 1; $k < 6; $k++) { $a = $t - 3600 + 600 * ($k - 1); $EVENTS[$h] = array_filter($list, function ($e) use ($a) { return $e[0] >= $a && $e[0] < $a + 600; }); $rows += play($h); $secs[] = job($a + 660)['seconds']; }
		$EVENTS[$h] = array_filter($list, function ($e) use ($t) { return $e[0] >= $t - 600; }); $rows += play($h);
	} else { $rows += play($h); }
	$secs[] = job($t - 60)['seconds'];
	if ($h === $PRE * 24 + 20) { $mid = gp_al_state(); $midpage = $page(); }
}
$s = gp_al_state(); $free = $s['limits']['product']; $most = $free + 150;

// ------------------------------------------------------------------ the table
$scens = array();
foreach ($WHO as $id => $w) {
	$k = &$scens[$w['person'] ? 0 : 1][$w['scen']]; $k = $k ?? array('n' => 0, 'days' => 0, 'pages' => 0, 'max' => 0, 'solves' => 0, 'smax' => 0, 'asked' => 0, 'stopped' => 0, 'limit' => 0);
	$k['n']++; $met = false; $stop = false;
	foreach ($w['days'] as $d => $x) {
		if ((string)$d < date('Ymd', $T0)) { continue; }
		$n = count($x['product']);
		$k['days']++; $k['pages'] += $n; $k['max'] = max($k['max'], $n); $k['solves'] += $x['solves']; $k['smax'] = max($k['smax'], $x['solves']); $met = $met || $x['solves'] || $x['wait']; $stop = $stop || $x['stopped']; $k['limit'] += $x['limit'];
	}
	$k['asked'] += $met ? 1 : 0; $k['stopped'] += $stop ? 1 : 0; unset($k);
}
printf("\nOn for %d days. Free: %d product and %d listing pages a day; the solves buy 60, 50, 40; a price watcher gets 10.\n", $LIVE, $free, $s['limits']['listing']);
printf("%-54s %7s %17s %15s %6s %8s\n", 'Client (averages per client and day it came)', 'clients', 'product pages/day', 'solves/day', 'asked', 'stopped');
foreach ($scens as $b => $l) { foreach ($l as $name => $k) { if ($k['days']) { printf("%-54s %7d %9.1f (%5d) %8.1f (%4d) %6d %8d\n", ($b ? 'bot: ' : '') . $name, $k['n'], $k['pages'] / $k['days'], $k['max'], $k['solves'] / $k['days'], $k['smax'], $k['asked'], $k['stopped']); } } }
echo "In brackets: the most on one day.\n";
foreach (array('two' => 'The visitor of the real case for two hours, without paying', 'twopay' => 'The same, paying after 20 minutes') as $id => $name) {
	echo "$name:\n";
	foreach ($WHO[$id]['story'] as $x) { printf("  after %5.1f min and %3d product pages: %s\n", ($x[0] - $T0 - 14 * 3600) / 60, $x[2], array('solve' => 'a CAPTCHA', 'stop' => 'stopped until the next day', 'wait' => 'more tabs than CAPTCHAs: "answer in the other tab"')[$x[1]] ?? 'a CAPTCHA for the hourly limit'); }
	$x = day_of($id, $PRE); printf("  in the end: %d product pages, %d CAPTCHAs, %d pages refused, %d requests over the hourly limit\n", count($x['product']), $x['solves'], $x['stopped'], $x['limit']);
}
echo "\n";
$S = function ($b, $name) use ($scens) { return $scens[$b][$name]; };
t_ok('the real case meets nothing', $WHO['real']['story'] === array() && count(day_of('real', $PRE)['product']) === 29 && day_of('real', $PRE)['n'] === 100, json_encode($WHO['real']['story']));
t_ok('customers who pay, visitors, the family, the office, the mobile address and the returning customers meet nothing', !array_filter(array('customers who pay', 'visitors who do not buy', 'a family of 5, one address, same phones', 'an office of 30, one address, same PCs', '200 people on one mobile address', 'returning, the same 4 to 13 products daily'),
	function ($n) use ($S) { return $S(0, $n)['asked'] + $S(0, $n)['stopped'] > 0; }));
t_ok('two hours without paying: three CAPTCHAs, then the stop, never the hourly limit before', $cap !== 60 || array_column(array_slice(array_filter($WHO['two']['story'], function ($x) { return $x[1] !== 'wait'; }), 0, 4), 1) === array('solve', 'solve', 'solve', 'stop') && count(day_of('two', $PRE)['product']) === $most, json_encode($WHO['two']['story']));
t_ok('two hours, paid after 20 minutes: nothing after the payment', !array_filter($WHO['twopay']['story'], function ($x) use ($T0) { return $x[0] > $T0 + 14 * 3600 + 1260; }) && count(day_of('twopay', $PRE)['product']) === 18 * 29, json_encode(array($WHO['twopay']['story'], count(day_of('twopay', $PRE)['product']))));
t_ok('one browser that solves all: the free part and 150 pages a day, three solves', $S(1, 'solves all, one browser')['max'] === $most && $S(1, 'solves all, one browser')['smax'] === 3);
t_ok('new cookies are no new allowance', $S(1, 'solves all, new cookies every 40 pages')['max'] === $most && $S(1, 'solves all, new cookies every 40 pages')['smax'] >= 3, json_encode($S(1, 'solves all, new cookies every 40 pages')));
foreach (array(50, 200, 1000) as $m) { $k = $S(1, 'price watcher, ' . number_format($m) . ' products a day'); t_ok("the watcher with $m products gets 10 a day and no solve helps", $k['max'] === 10 && $k['solves'] === 0, json_encode($k)); }
t_ok('fetch() counts like a page view: the free part and 150 pages, three solves', $S(1, 'solves all, reads through fetch()')['max'] === $most && $S(1, 'solves all, reads through fetch()')['smax'] === 3, json_encode($S(1, 'solves all, reads through fetch()')));
t_ok('POST counts like a page view too', $S(1, 'solves all, asks with POST')['max'] === $most && $S(1, 'solves all, asks with POST')['smax'] === 3, json_encode($S(1, 'solves all, asks with POST')));
$pool = 5 * $free;
$k = $S(1, '20 profiles at once, new, solves nothing');
t_ok('20 new profiles that solve nothing get the pool and no more', $k['max'] <= $pool && $k['max'] >= $pool - 60, json_encode($k));
$k = $S(1, '20 profiles at once, new, solves all');
t_ok('...and with solves: at most the pool and what each profile bought', $k['smax'] >= 18, json_encode($k));
foreach (array(30, 100) as $m) { $k = $S(0, "an office of $m, same PCs, all new that day"); t_ok("an office of $m new people: nobody is stopped, nobody is asked twice", $k['stopped'] === 0 && $k['smax'] <= 1, json_encode($k)); }
$k = $S(1, '20 profiles at once, a day old, solves nothing');
t_ok('known limit, as it is: profiles made the day before each have their own free part', $k['max'] > 900 && $k['max'] <= 20 * $free, json_encode($k));
t_ok('known limit, as it is: a new address with new cookies is a new client', $S(1, 'solves all, new cookies and address every 40')['asked'] === 0);

t_ok('the page lists who was asked and stopped, with pages, solves and the evidence', count($mid['active']) >= 6 && strpos($midpage, 'data-al-table="active"') !== false && strpos($midpage, 'data-al-item="watch"') !== false && strpos($midpage, 'data-al-item="stop"') !== false);
$a = array_values(array_filter($mid['active'], function ($a) { return $a['dev'] === dev('two'); }))[0] ?? null;
t_ok('...with the different products in the basket', $a !== null && $a['added'] === 18 * 8 && $a['basket'] === 18 * 8 && $a['solved'] === 3, json_encode($a));

// ------------------------------------------------------------------ item 9: what the alert says
$lx = gp_lx_state(true); $db = $lx['db'];
$rid = function ($id) use ($db, $WHO) { return $db->val('SELECT ip_id FROM ips WHERE ip = ?', array($WHO[$id]['home'])) . ':' . $db->val('SELECT ua_id FROM ua WHERE ua = ?', array($WHO[$id]['ua'])); };
$r = gp_wrong_reading($db, array($rid('real')), $T0 + 86000);
t_ok('the alert for the real case: 35 page views, 65 AJAX and basket requests, 29 products, 8 different ones in the basket, none opened before', array($r['views'], $r['calls'], $r['products'], $r['added'], $r['different'], $r['again']) === array(35, 65, 29, 8, 8, 0), json_encode($r));
$r = gp_wrong_reading($db, array($rid('ret4')), $T0 + 86000);
t_ok('...and for one who comes back every day: the same products on all the days before', $r['products'] === 8 && $r['again'] === 8 && $r['again_days'] >= 6 && $r['different'] === 0, json_encode($r));

// ------------------------------------------------------------------ Undo and off
$now = $END - 60; $conn = gp_redis();
$id = dev('watch200');
t_ok('Undo: free at once, and what it read today is forgotten', gp_al_undo($id, 'owner', '', $now) === 'ok' && gv_redis_cmd($conn, array('HGET', gv_key('alc'), $id)) === 'x' && (int)gv_redis_cmd($conn, array('EXISTS', gv_al_key('p', $id, $now))) === 0 && !isset(gp_al_state()['watch'][$id]));
job($now + 700);
t_ok('...and the job does not take it back', gv_redis_cmd($conn, array('HGET', gv_key('alc'), $id)) === 'x' && !isset(gp_al_state()['watch'][$id]));
// Another cap acts with the next run of the job, without measuring again; 0 leaves the measured number; so it does for Autopilot's heavy readers.
$free_now = function (array $set) use ($conn, &$now) { gp_config_save($set, 'owner', ''); $at = gp_al_state()['people']['at']; job($now += 61); return array((string)gv_redis_cmd($conn, array('HGET', gv_key('alc'), '_l')), gp_al_state()['people']['at'] === $at); };
$now += 700; $was = $s['people']['product']['measured'];
$l = array($free_now(array('allowance.free_products' => 40, 'allowance.free_listings' => 30)), $free_now(array('allowance.free_products' => 0, 'allowance.free_listings' => 0)), $free_now(array('allowance.free_products' => 9999)));
t_ok('the cap: 40 and 30 give 40 and 30, 0 and a cap above it the measured numbers, all without measuring again', $l === array(array('40|30', true), array($was . '|135', true), array($was . '|135', true)), json_encode($l));
gp_config_save(array('allowance.free_products' => 30), 'owner', '');
$r = gp_ap_people($db, array('devs' => array()), $now, gp_al_state()['people']['product']);
t_ok('Autopilot: the same cap for heavy readers, seven times as much a week, and the measured numbers stay known', $r['limit'] === 30 && $r['week_limit'] === 210 && $r['measured'] === $was && $r['week_measured'] >= 7 * 37 && $r['top'] === 37, json_encode($r));
t_ok('too few people known: a cap alone is no free part', gp_ap_capped(array('limit' => 0, 'week_limit' => 0), 60)['limit'] === 0);
$html = $page();
t_ok('the page says the cap, the measured number, on whom it was measured, and how it was counted before', strpos($html, 'Free: 30 product pages a day, your cap. Measured: ' . $was . ' (the busiest real people here open 37)') !== false && strpos($html, 'confirmed customers: up to 37 a day; ') !== false && strpos($html, 'Counted as until 2026.12.41: 37.') !== false);
gp_config_save(array('allowance.free_products' => $cap), 'owner', '');
t_ok('Undo of something else is refused', gp_al_undo('../x', 'owner', '', $now) === 'gone');
t_ok('...in the audit log', strpos((string)file_get_contents($dir . '/data/audit.jsonl'), 'allowance_undo') !== false);

// ------------------------------------------------------------------ memory
$mem = function () use ($conn) { return preg_match('/used_memory:(\d+)/', (string)gv_redis_cmd($conn, array('INFO', 'memory')), $m) ? (int)$m[1] : 0; };
$fill = function ($clients, $p, $l) use ($conn, $mem) {
	$a = $mem(); $day = strtotime('+3 day');
	for ($i = 0; $i < $clients; $i++) { $c = array(); foreach (array('p' => $p, 'l' => $l) as $w => $n) { $k = gv_al_key($w, substr(md5('m' . $i . $clients . $p), 0, 24), $day); $x = array('SADD', $k); for ($j = 0; $j < $n; $j++) { $x[] = (string)gv_al_hash("$i|$j|$w"); } $c[] = $x; $c[] = array('EXPIRE', $k, '90000'); } gv_redis_pipeline($conn, $c); }
	return ($mem() - $a) / $clients;
};
$m1 = $fill(5000, 8, 3); $m2 = $fill(2000, $most, 100); $al_n = (int)gv_redis_cmd($conn, array('HLEN', gv_key('alc'))); $m3 = (int)gv_redis_cmd($conn, array('MEMORY', 'USAGE', gv_key('alc')));
printf("Redis memory: %d bytes for a client with 8 product and 3 listing pages, %d for one at the end of its allowance (%d and 100); published: %d entries in %d bytes. A client is counted twice (device, and browser on its address).\n", $m1, $m2, $most, $al_n, $m3);
printf("10,000 ordinary clients a day: %.1f MB. %s log rows; the job: %.2f s on average, %.2f s at most.\n", 2 * 10000 * $m1 / 1048576, number_format($rows), array_sum($secs) / count($secs), max($secs));
t_ok('a client costs less than 500 bytes, one at the end of its allowance less than 3 kB', $m1 < 500 && $m2 < 3000, "$m1 $m2");
$big = array_fill_keys(array_map(function ($i) { return substr(md5((string)$i), 0, 24); }, range(1, 30000)), 0);
t_ok('the published hash is bounded', count(gp_al_fields(array('limits' => array('product' => 1, 'listing' => 1)) + gp_al_blank(), $big)) === GP_AL_PUBLISH_MAX);
$own = gv_key('dev-of-somebody-else'); gv_redis_cmd($conn, array('SET', $own, '1'));
list($ok, $n, $up) = gp_al_off_all('owner', '');
t_ok('Turn off and remove everything: off, no key of the allowance is left, no other key is touched', $ok && $up && $n > 7000 && (array)gv_redis_cmd($conn, array('KEYS', gv_key('al') . '[plsc]*')) === array() && gv_redis_cmd($conn, array('GET', $own)) === '1' && gp_al_mode() === 'off' && gp_al_state()['watch'] === array(), json_encode(array($ok, $n, $up)));
$r = gp_al_run(gp_lx_state(true), $now);
t_ok('Off: the job does nothing', $r['did'] === array() && $r['error'] === '' && gp_al_state()['heavy'] === 0);

// ------------------------------------------------------------------ the rules by themselves
$row = function ($p, $aj) { return array('ts' => 1, 'p' => '/product/' . $p, 'q' => '', 'm' => 'GET', 'act' => 'allow', 'tok' => 'v', 'botv' => '', 'sh' => 0, 'aj' => $aj); };
$sets = array('17 opened in an app' => array(0, 17, 17, 17), '17 opened, 3 fetched' => array(17, 3, 20, 17), '17 opened, 17 others fetched' => array(17, 17, 34, 17));
t_ok('how the count changed in 2026.12.42: an app counted in full before too; opened and fetched are now added, so at most twice as many', !array_filter($sets, function ($x) use ($row) {
	$r = array(); for ($i = 0; $i < $x[0]; $i++) { $r[] = $row('o' . $i, 0); } for ($i = 0; $i < $x[1]; $i++) { $r[] = $row('f' . $i, 1); }
	return array(count(gp_ap_products($r, array('product', 'category'))), count(gp_ap_products($r, array('product', 'category'), false))) !== array($x[2], $x[3]); }));
$j = function ($n, $seen, $s, $k = '') { return gv_al_judge($n, $seen, $s, $k, 51, 10, array(60, 50, 40)); };
t_ok('a solve buys 60, then 50, then 40', array($j(50, false, 0), $j(51, false, 0), $j(110, false, 1), $j(111, false, 1), $j(160, false, 2), $j(161, false, 2), $j(200, false, 3), $j(201, false, 3), $j(201, true, 3)) === array('ok', 'ask', 'ok', 'ask', 'ok', 'ask', 'ok', 'stop', 'ok'));
t_ok('a watcher: ten, and a solve buys it nothing', array($j(9, false, 0, 'w'), $j(10, false, 0, 'w'), $j(10, false, 3, 'w')) === array('ok', 'watch', 'watch'));
$d = function (array $n) { $o = array(); foreach ($n as $i => $set) { $o['2026010' . $i] = array_fill_keys($set, true); } return $o; };
t_ok('watching: 20 of the same on 3 days, and they are at least half of what it opens on those days', gp_al_watcher($d(array(1 => range(1, 20), 2 => range(1, 20), 3 => range(1, 20))), 20)['same'] === 20 && gp_al_watcher($d(array(1 => range(1, 19), 2 => range(1, 19), 3 => range(1, 19))), 20) === null
	&& gp_al_watcher($d(array(1 => range(1, 20), 2 => range(1, 20))), 20) === null && gp_al_watcher($d(array(1 => range(1, 60), 2 => range(1, 60), 3 => range(1, 20) + array_combine(range(100, 140), range(100, 140)))), 20) === null && gp_al_watcher($d(array(1 => range(1, 20), 2 => range(1, 20), 3 => range(1, 20))), 0) === null);
t_ok('a new device when the pool is used up: asked at once, the first solve buys 60, nobody loses what it had', gv_al_free(0, 51, null) === 0 && gv_al_free(30, 51, null) === 30 && gv_al_free(90, 51, '30') === 30 && gv_al_free(80, 51, null) === 51);
$rows_of = function ($a, $b, $aj) { $o = array(); for ($i = $a; $i < $b; $i++) { $o[] = array('ts' => 1, 'p' => '/product/u' . $i, 'q' => '', 'm' => 'GET', 'act' => 'allow', 'tok' => 'v', 'botv' => '', 'sh' => 0, 'aj' => $aj); } return $o; };
t_ok('Autopilot: 30 products opened and 30 others fetched are 60 products', count(gp_ap_products(array_merge($rows_of(0, 30, 0), $rows_of(30, 60, 1)), array('product', 'category'))) === 60);
$c = gp_cfg(); $k = function ($u) use ($c) { list($p, $q) = array_pad(explode('?', $u, 2), 2, ''); parse_str($q, $x); return gv_al_page($p, $x, $c); };
t_ok('which page is which', $k('/product/a')[0] === 'product' && $k('/index.php?route=product/product&product_id=5')[0] === 'product' && $k('/category/x')[0] === 'listing' && $k('/search?q=a')[0] === 'listing' && $k('/index.php?route=product/search&search=a')[0] === 'listing'
	&& $k('/')[0] === '' && $k('/index.php?route=checkout/checkout')[0] === '' && $k('/index.php?route=account/login')[0] === '' && $k('/index.php?route=product/product/review&product_id=5')[0] === '');
t_ok('OpenCart\'s other spellings of the product page are the product page; the requests of a page are not', !array_filter(array('product/product/index', 'product//product', 'product/product!', 'Product/Product', 'product/product.index', '/product/product/', 'product/pro.duct'), function ($r) use ($k) { return $k('/index.php?product_id=5&route=' . rawurlencode($r)) !== $k('/index.php?route=product/product&product_id=5'); })
	&& !array_filter(array('/product/product/review?product_id=5', '/index.php?route=product/product.review&product_id=5', '/index.php?route=product/question/question_list&product_id=5', '/index.php?route=common/cart/info', '/index.php?route=product/search/autocomplete&q=a'), function ($u) use ($k) { return $k($u)[0] !== ''; }));
t_ok('a path after index.php is the page the shop opens for it; the payment address there, and a callback with a product in its address, are no product page', $k('/index.php/product/a') === $k('/product/a') && $k('/index.php/index.php//Product/a') === $k('/product/a') && $k('/index.php/product/a?_route_=index.php/product/a') === $k('/product/a')
	&& $k('/x?_route_=index.php/product/a')[0] === 'product' && $k('/index.php/category/x?page=2') === $k('/category/x?page=2') && !array_filter(array('/index.php/pay/callback', '/index.php/pay/callback?product=5&product_id=5', '/pay/callback/product/5', '/index.php?route=payment/x/callback&product_id=5', '/index.php/', '/index.php/product.php'), function ($u) use ($k) { return $k($u)[0] !== ''; }));
t_ok('the same page with an advertising parameter or another order is the same page; the next page of a list is another', $k('/product/a?utm_source=x') === $k('/product/a') && $k('/category/x?sort=price&order=ASC') === $k('/category/x') && $k('/category/x?page=1') === $k('/category/x') && $k('/category/x?page=2') !== $k('/category/x')
	&& $k('/index.php?route=product/product&product_id=5&path=1_2') === $k('/index.php?route=product/product&path=9&product_id=5'));
echo "\nPASS $PASS  FAIL $FAIL\n";
exit($FAIL ? 1 : 0);
