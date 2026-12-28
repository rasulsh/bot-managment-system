<?php
// Self-test of Autopilot (panel/autopilot.php, 2026.12.36) on a production-like shop: seven days of logs, then 40 simulated hours in which
// every request is answered from what Autopilot has set in a throwaway redis-server and in the rules file, as the guard would answer it.
// Who is a person and who is a bot is known here, so the run ends with a table: per decision the bots caught, the people touched, and
// what was undone.
//   people   confirmed customers (the limit of decision 3 comes from them), twelve customers behind one mobile address, people on a VPN
//            in a data centre next to a bot there, a sale day with heavy shoppers, people behind a home address a bot also uses, an in-app
//            browser campaign that looks like a scraper group, an office behind a blocked address, a person who really reads that much, new
//            people without a token behind a stubborn address of a home provider and of a network nobody knows
//   bots     two stubborn addresses (3,500 requests a day, four rotating User-Agents), the same on a mobile and a home network, a group on
//            90 addresses, a scraper with a real browser, a slow one that stays under the day's limit, one that drops its cookies (at home,
//            and behind a mobile address)
//   others   Googlebot, ClaudeBot, an unverified "GPTBot", staff, an owner's allow override, an allow list
//   php scripts/autopilot-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
@ini_set('memory_limit', '1024M');
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-autopilot-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/data', $dir . '/analyzer', $dir . '/geo', $dir . '/lists') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63883) + 10;      // scripts/test-all.sh gives every suite its own ports
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true)
	. "; \$c['analyzer']['main_country'] = 'IR'; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . $REDIS_PORT . ", 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
foreach (array('GV_CONFIG' => 'cfg.php', 'GV_OVERLAY' => 'ov.json', 'GV_PANEL_DATA' => 'data', 'GV_LOGINDEX_DB' => 'data/logindex.sqlite', 'GV_RULES' => 'data/rules.json', 'GV_IPLISTS' => 'data/iplists.json',
	'GV_AUDIT' => 'data/audit.jsonl', 'GV_ANALYZER_DIR' => 'analyzer', 'GV_GEO_DIR' => 'geo', 'GV_LISTS_DIR' => 'lists') as $k => $v) { putenv($k . '=' . $dir . '/' . $v); }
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
mt_srand(36);

// ------------------------------------------------------------------ the shop's visitors
$HOUR = 3600;
$STEP = 3600;                                       // the simulated job runs once an hour here (every minute in production)
$LIVE_H = 40;
// The simulated shop always ends on the full hour, at one local time of day (AP_HOUR, by the time zone). The days start at local midnight, so
// where the sale is cut into days, and with it how much the busiest customers read in a day, depended on the minute this test was started at.
$ap_off = (int)(getenv('AP_HOUR') ?: 20) - (int)gmdate('G'); if ($ap_off > 14) { $ap_off -= 24; } if ($ap_off < -12) { $ap_off += 24; }
date_default_timezone_set('Etc/GMT' . ($ap_off > 0 ? '-' : '+') . abs($ap_off));
$END = intdiv(time(), 3600) * 3600;
$T0 = $END - $LIVE_H * $HOUR;                        // Autopilot is switched on here
$BEGIN = strtotime('-6 day', strtotime(date('Y-m-d', $T0)));
$IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
$CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
$ANDROID = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
$INSTA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Instagram 390.0.0.28.85 (iPhone15,2; iOS 18_5; en_US)';
$SEQ = 0; $EVENTS = array(); $MARKS = array(); $WHO = array();
// One planned request. $who: the visitor it belongs to (its device id changes when it solves a CAPTCHA).
function ev($ts, $who, $p, $q = '', array $more = array()) { global $EVENTS, $STEP, $BEGIN; $EVENTS[intdiv((int)$ts - $BEGIN, $STEP)][] = array($ts, $who, $p, $q, $more); }
// A visitor: person (bool), ip, ua, asn, cc, tok ('v' passed the check | 'n' did not | 'm' no check asked), solve (the chance to solve a CAPTCHA), scen.
function who($id, $person, $scen, $ip, $ua, $asn, $cc, $tok, $solve, array $more = array()) {
	global $WHO;
	$WHO[$id] = $more + array('id' => $id, 'person' => $person, 'scen' => $scen, 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'cc' => $cc, 'tok' => $tok, 'solve' => $solve,
		'dev' => $tok === 'v' ? substr(md5('dev' . $id), 0, 16) : '', 'tl' => $tok === 'v' ? 'p' : '', 'gone' => false, 'tries' => 0);
	return $id;
}
function product($n) { return '/product/item-' . (int)$n; }
function popular() { return (int)floor(3000 * pow(mt_rand() / mt_getrandmax(), 2.5)); }      // people meet on the popular ones
// One visit of a person: the home page, a category, some products, now and then the basket and a payment.
function visit($id, $ts, $products, $buy) {
	global $MARKS;
	ev($ts, $id, '/'); ev($ts + 20, $id, '/category/c' . mt_rand(1, 30));
	for ($i = 0; $i < $products; $i++) { $ts += mt_rand(15, 70); ev($ts, $id, product(popular())); }
	if ($buy) { ev($ts + 30, $id, '/index.php', 'route=checkout/cart'); ev($ts + 60, $id, '/index.php', 'route=checkout/checkout'); $MARKS[] = array($ts + 200, $id); }
}
$day = function ($n) use ($BEGIN) { return $BEGIN + $n * 86400; };
$DAYS = (int)ceil(($END - $BEGIN) / 86400);
// Day 6 is the day of $T0; what had been going on for a while then started on day 4.
// 60 customers of the last week: 3 to 28 products on one or two days, every one paid once.
for ($i = 0; $i < 60; $i++) {
	$id = who('cust' . $i, true, 'customer', '5.62.' . $i . '.' . mt_rand(1, 250), $i % 2 ? $IPHONE : $CHROME, $i % 3 ? 58224 : 197207, 'IR', 'v', 0.9);
	$d = mt_rand(0, 5);
	visit($id, $day($d) + mt_rand(8, 20) * 3600, mt_rand(3, 28), true);
	if ($i % 2) { visit($id, $day($d + 1) + mt_rand(8, 20) * 3600, mt_rand(2, 12), false); }
}
// 150 other visitors on their own addresses, every day.
for ($i = 0; $i < 150; $i++) {
	$id = who('vis' . $i, true, 'visitor', '31.7.' . $i . '.' . mt_rand(1, 250), $i % 2 ? $ANDROID : $CHROME, 58224, 'IR', 'v', 0.9);
	for ($d = $i % 4; $d < $DAYS; $d += 4) { visit($id, $day($d) + mt_rand(8, 21) * 3600, mt_rand(1, 14), false); }
}
// Twelve people behind one mobile address with the same phone, all day long; two of them pay.
for ($i = 0; $i < 12; $i++) {
	$id = who('cgn' . $i, true, 'mobile address', '5.120.9.9', $IPHONE, 44244, 'IR', 'v', 0.9);
	for ($d = 0; $d < $DAYS; $d++) { visit($id, $day($d) + mt_rand(7, 22) * 3600, mt_rand(5, 20), $i < 2 && $d === 5); }
}
// A VPN exit in a data centre: eight people, and a bot that never passes the check. A second one: a person was there four days ago, now only a bot.
for ($i = 0; $i < 8; $i++) {
	$id = who('vpn' . $i, true, 'VPN', '88.99.1.1', $i % 2 ? $CHROME : $ANDROID, 24940, 'DE', 'v', 0.9);
	for ($d = 0; $d < $DAYS; $d++) { visit($id, $day($d) + mt_rand(0, 23) * 3600, mt_rand(2, 12), false); }
}
visit(who('vpn9', true, 'VPN', '88.99.1.2', $CHROME, 24940, 'DE', 'v', 0.9), $day(3) + 50000, 5, false);
$every = function ($id, $from, $to, $gap, $path) { $n = 0; for ($t = $from; $t < $to; $t += mt_rand((int)($gap * 0.7), (int)($gap * 1.3))) { ev($t, $id, $path($n++)); } };
$walk = function ($base) { return function ($n) use ($base) { return product($base + $n); }; };
$list = function ($n) { return product(5000 + $n % 400); };                    // the same product list again and again
$every(who('bot-vpn1', false, 'VPN', '88.99.1.1', 'Mozilla/5.0 vpnbot', 24940, 'DE', 'n', 0), $day(1), $END, 200, $list);
$every(who('bot-vpn2', false, 'VPN', '88.99.1.2', 'Mozilla/5.0 vpnbot', 24940, 'DE', 'n', 0), $day(4), $END, 200, $list);
// The two stubborn addresses of the shop (both ArvanCloud, a data centre), 3,500 requests a day each, four rotating User-Agents; and the same on a mobile and a home network.
foreach (array('37.32.14.66' => 202468, '95.38.191.247' => 202468, '5.121.7.7' => 44244, '2.176.7.7' => 58224) as $ip => $asn) {
	for ($u = 0; $u < 4; $u++) {
		$every(who('stub' . $ip . $u, false, 'stubborn', $ip, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/' . (120 + $u) . '.0.0.0', $asn, 'IR', 'n', 0), $day(4) + $u * 7, $END, $asn > 201000 ? 100 : 180, $list);
	}
}
// A home address with a stubborn bot, and, from hour 6 on, five people who had not been there before.
$every(who('bot-home', false, 'shared home address', '2.177.8.8', 'Mozilla/5.0 homebot', 58224, 'IR', 'n', 0), $day(4), $END, 170, $list);
for ($i = 0; $i < 5; $i++) { visit(who('fam' . $i, true, 'shared home address', '2.177.8.8', $i % 2 ? $IPHONE . ' v' . $i : $CHROME . ' v' . $i, 58224, 'IR', 'v', 1), $T0 + (6 + 5 * $i) * 3600, 6, false); }
// The same with people who have never been there and so have no token, from hour 8 on: at a home provider (Shatel), and on a network whose kind
// is not known. A block would lock them out for good: they cannot get a token, so nothing would ever show that it is wrong.
foreach (array('85.15.1.1' => 31549, '85.15.99.9' => 201501) as $ip => $asn) {
	$every(who('bot' . $ip, false, 'new people, no token', $ip, 'Mozilla/5.0 newbot', $asn, 'IR', 'n', 0), $day(4), $END, 170, $list);
	for ($i = 0; $i < 6; $i++) { visit(who('new' . $ip . $i, true, 'new people, no token', $ip, $i % 2 ? $IPHONE . ' n' . $i : $CHROME . ' n' . $i, $asn, 'IR', 'n', 1), $T0 + (8 + 5 * $i) * 3600, 6, false); }
}
// A scraper group: one User-Agent on 90 addresses of one network, new product pages each time.
for ($i = 0; $i < 90; $i++) { $every(who('grp' . $i, false, 'scraper group', '45.140.' . $i . '.5', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/119.0.0.0 grp', 201100, 'NL', 'm', 0), $day(4) + $i * 60, $END, 5400, $walk(10000 + $i * 100)); }
// People from an advertisement in an in-app browser: many addresses, one User-Agent, each on another product; half of them would solve a CAPTCHA.
for ($i = 0; $i < 160; $i++) { ev($T0 - 7200 + $i * 700, who('ad' . $i, true, 'ad campaign', '100.70.' . $i . '.9', $INSTA, 201200, 'TR', 'm', 0.5), product(20000 + $i)); }
// Scrapers with a real browser that pass the check: one page every two minutes, and one of 25 pages a day.
$every(who('real1', false, 'real browser', '185.10.1.1', $CHROME, 201300, 'IR', 'v', 0), $T0 - 86400, $END, 120, $walk(30000));
$every(who('real2', false, 'real browser', '185.10.1.2', $CHROME . ' b', 201300, 'IR', 'v', 0), $T0 + 3 * 3600, $END, 90, $walk(33000));
$every(who('slow1', false, 'slow scraper', '185.10.2.1', $CHROME, 201300, 'IR', 'v', 0), $BEGIN, $END, 2400, $walk(36000));
// The same with cookies thrown away after 40 pages: at home, and behind a mobile address many people use.
foreach (array('drop-home' => array('2.178.3.3', 58224), 'drop-mob' => array('5.120.9.9', 44244)) as $name => $x) {
	$t = $T0 - 20 * 3600;
	for ($k = 0; $t < $END; $k++) {
		$id = who($name . $k, false, $name === 'drop-home' ? 'drops cookies' : 'drops cookies (mobile)', $x[0], $ANDROID, $x[1], 'IR', 'v', 0);
		for ($j = 0; $j < 40 && $t < $END; $j++) { ev($t, $id, product(($name === 'drop-home' ? 40000 : 50000) + $k * 40 + $j)); $t += mt_rand(60, 160); }
	}
}
// An office whose traffic leaves through a data centre, by an address a bot also uses: blocked, then five colleagues come in the morning. A person who really reads that much. A second
// scraper group, with one customer who has the same browser on that network, and pays.
$every(who('bot-office', false, 'office address', '91.98.4.4', 'Mozilla/5.0 officebot', 24940, 'IR', 'n', 0), $day(4), $END, 170, $list);
for ($i = 0; $i < 5; $i++) { $id = who('office' . $i, true, 'office address', '91.98.4.4', $CHROME . ' o' . $i, 24940, 'IR', 'v', 1); visit($id, $T0 + (8 + 2 * $i) * 3600, 4, false); visit($id, $T0 + (9 + 2 * $i) * 3600 + 900, 4, false); }
$every(who('reader', true, 'real heavy reader', '31.8.1.1', $CHROME . ' r', 58224, 'IR', 'v', 1), $T0 + 2 * 3600, $END, 150, $walk(80000));
for ($i = 0; $i < 60; $i++) { $every(who('grq' . $i, false, 'scraper group 2', '45.150.' . $i . '.5', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/118.0.0.0 grq', 201102, 'DE', 'm', 0), $day(4) + $i * 60, $END, 5400, $walk(100000 + $i * 100)); }
visit(who('grqcust', true, 'customer in a group', '45.150.200.7', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/118.0.0.0 grq', 201102, 'DE', 'v', 1), $T0 + 10 * 3600 + 600, 4, true);
// The sale, hours 12 to 24: 70 heavy shoppers read 25 to 60 products each and half of them pay.
for ($i = 0; $i < 70; $i++) { visit(who('sale' . $i, true, 'sale day', '46.100.' . $i . '.' . mt_rand(1, 250), $i % 2 ? $IPHONE : $CHROME, $i % 3 ? 58224 : 197207, 'IR', 'v', 0.9), $T0 + 12 * 3600 + mt_rand(0, 9 * 3600), mt_rand(25, 60), $i % 2 === 0); }
// Never touched.
$every(who('googlebot', false, 'crawler', '66.249.66.1', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 15169, 'US', 'n', 0, array('act' => 'allow_bot', 'botv' => 'ok', 'bot' => 'googlebot')), $day(4), $END, 60, $walk(60000));
$every(who('claudebot', false, 'crawler', '216.73.216.1', 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 16509, 'US', 'v', 0, array('act' => 'allow_bot', 'botv' => 'ok', 'bot' => 'claudebot')), $day(4), $END, 120, $walk(65000));
$every(who('gptclaim', false, 'crawler', '20.171.9.9', 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', 8075, 'US', 'n', 0), $day(4), $END, 150, $list);
$every(who('staff', true, 'staff', '78.38.1.1', $CHROME, 58224, 'IR', 'v', 1, array('act' => 'allow_override', 'rs' => array('STAFF'))), $T0 - 86400, $END, 200, $walk(70000));
$every(who('friend', false, 'owner allowed', '193.5.5.5', 'PriceMonitor/2', 201400, 'IR', 'n', 0), $day(4), $END, 200, $list);
$every(who('partner', false, 'allow list', '193.6.6.6', 'Partner/1', 201401, 'IR', 'n', 0), $day(4), $END, 200, $list);
$SAVE = gp_iplists_save(array('name' => 'Partners', 'type' => 'allow', 'mode' => 'enforce', 'enabled' => '1', 'note' => '', 'text' => "193.6.6.6\n"), null, 'owner', '127.0.0.1');
gp_override_set('allow', '193.5.5.5', 5 * 86400);
gp_rules_update(function ($r) { $x = gv_rule_validate(array('id' => 'r-own', 'name' => 'Mine', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block', 'priority' => 50,
	'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('grp'))), true); return array($x[1]); }, 'rule_create', 'owner', '');
$OWN_RULE = gp_rules_state()['rules'][0];
t_ok('the fixture: an allow list, an allow override and a monitored block rule of the owner', !empty($SAVE['ok']) && gp_iplists_allow_cover('193.6.6.6') !== '' && ($OWN_RULE['id'] ?? '') === 'r-own', json_encode($SAVE));

// ------------------------------------------------------------------ the guard, as far as it matters here
$TOUCHED = array();                               // visitor => array(decision => 'deny' | 'captcha')
$LOG = array();
$CUT = array('deny' => array(), 'chal' => array(), 'allow' => array(), 'rules' => array());
function read_overrides() {
	global $CUT;
	$CUT = array('deny' => array(), 'chal' => array(), 'allow' => array(), 'rules' => array());
	$conn = gp_redis();
	foreach (array('deny', 'chal', 'allow') as $k) {
		foreach ($conn ? (array)gv_redis_cmd($conn, array('KEYS', gv_key($k . ':') . '*')) : array() as $key) { $CUT[$k][substr($key, strlen(gv_key($k . ':')))] = true; }
	}
	foreach (gp_rules_state()['rules'] as $r) { if ($r['mode'] === 'enforce') { $CUT['rules'][] = $r; } }
}
// Overrides live on real time: move their end by the simulated time that passed.
function pass_time($s) {
	$conn = gp_redis();
	foreach ($conn ? (array)gv_redis_cmd($conn, array('KEYS', gv_key('') . '*')) : array() as $key) {
		if (!preg_match('/^' . preg_quote(gv_key(''), '/') . '(deny|chal|allow):/', $key)) { continue; }
		$ttl = (int)gv_redis_cmd($conn, array('TTL', $key)) - $s;
		gv_redis_cmd($conn, $ttl > 0 ? array('EXPIRE', $key, (string)$ttl) : array('DEL', $key));
	}
}
function log_row(array $w, $ts, $p, $q, array $f) {
	global $SEQ;
	return $f + array('v' => 5, 'rid' => sprintf('%012x', 0xc00000000 + ++$SEQ), 'ts' => round($ts + ($SEQ % 900) / 1000, 3), 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'm' => 'GET', 'p' => $p,
		'q' => $q, 'aj' => 0, 'nav' => 1, 'gate' => 0, 'tok' => $w['tok'], 'dev' => $w['dev'], 'sf' => '', 'al' => 0, 'hc' => 9, 'sc' => 5, 'esc' => 5, 'rs' => $w['rs'] ?? array(), 'bot' => $w['bot'] ?? '', 'ref' => '',
		'botv' => $w['botv'] ?? '', 'hold' => 0, 'ovr' => '', 'act' => 'allow', 'sh' => 0, 'ms' => 1.0, 'cc' => $w['cc'], 'asn' => $w['asn']) + ($w['tl'] !== '' ? array('tl' => $w['tl']) : array());
}
function answer($ts, $id, $p, $q) {
	global $WHO, $CUT, $LOG, $TOUCHED;
	$w = &$WHO[$id];
	if ($w['gone']) { return; }
	$put = function (array $f) use (&$LOG, &$w, $ts, $p, $q) { $LOG[] = log_row($w, $ts, $p, $q, $f); };
	if (isset($w['act'])) { $put(array('act' => $w['act'])); return; }
	if (isset($CUT['allow'][$w['ip']])) { $put(array('ovr' => 'allow')); return; }
	if (isset($CUT['deny'][$w['ip']])) { $TOUCHED[$id]['ip'] = 'deny'; $put(array('act' => '403', 'ovr' => 'deny', 'rs' => array('OVR_DENY'))); if ($w['person'] && ++$w['tries'] > 3) { $w['gone'] = true; } return; }
	$why = '';
	if ($w['tl'] !== 'c') {
		if (isset($CUT['chal'][$w['ip']])) { $why = 'OVR_CAPTCHA'; $TOUCHED[$id]['ip'] = 'captcha'; }
		elseif ($w['dev'] !== '' && isset($CUT['chal'][$w['dev']])) { $why = 'OVR_CAPTCHA'; $TOUCHED[$id]['dev'] = 'captcha'; }
		else { foreach ($CUT['rules'] as $r) { if (gv_rule_matches($r, array('ua' => $w['ua'], 'path' => $p, 'cc' => $w['cc'], 'asn' => $w['asn'], 'ip' => $w['ip']))) { $why = 'RULE:' . $r['id']; $TOUCHED[$id]['rule'] = 'captcha'; break; } } }
	}
	if ($why !== '') {
		$put(array('act' => 'challenge', 'cap' => 'show', 'rs' => array($why), 'ovr' => $why === 'OVR_CAPTCHA' ? 'captcha' : ''));
		if (mt_rand() / mt_getrandmax() < $w['solve']) { $w['tok'] = 'v'; $w['tl'] = 'c'; $w['dev'] = substr(md5('solved' . $id), 0, 16); $ts += 9; $put(array('act' => 'token_issued', 'cap' => 'ok')); $ts += 1; $put(array()); }
		elseif ($w['person']) { $w['gone'] = true; }
		return;
	}
	$put($w['tok'] === 'n' ? array('act' => 'challenge') : array());
	if ($w['tok'] === 'n' && $w['person']) { $w['tok'] = 'v'; $w['dev'] = substr(md5('dev' . $id), 0, 16); $ts += 3; $put(array('act' => 'token_issued')); $ts += 1; $put(array()); }      // a real browser passes the check
}
function play($step) {
	global $EVENTS, $LOG, $dir, $BEGIN, $STEP, $MARKS, $WHO;
	$LOG = array();
	$list = $EVENTS[$step] ?? array();
	usort($list, function ($a, $b) { return $a[0] <=> $b[0]; });
	foreach ($list as $e) { answer($e[0], $e[1], $e[2], $e[3]); }
	foreach ($MARKS as $m) {
		$w = $WHO[$m[1]];
		if (intdiv((int)$m[0] - $BEGIN, $STEP) === $step && !$w['gone']) { $LOG[] = array('v' => 5, 'ts' => $m[0], 'o' => 1, 'of' => 'r' . $m[1], 'who' => 'browser', 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'dev' => $w['dev'], 'paid' => 1); }
	}
	$by = array();
	foreach ($LOG as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
	foreach ($by as $d => $lines) { file_put_contents($dir . '/logs/guard-' . $d . '.jsonl', implode("\n", $lines) . "\n", FILE_APPEND); }
	return count($LOG);
}
function job($now) { gp_lx_run(array('budget' => 0)); $lx = gp_lx_state(true); $d = gp_derive($lx, $now); if ($d['error'] !== '') { t_ok('groups are counted', false, $d['error']); } return gp_ap_run($lx, $now); }

// ------------------------------------------------------------------ after the update: Preview
$n = 0;
$s0 = intdiv($T0 - $BEGIN, $STEP);
for ($i = 0; $i < $s0; $i++) { $n += play($i); }
t_ok('after the update Autopilot is in Preview, with nothing done', gp_ap_state()['mode'] === 'preview' && !gp_ap_state()['active'] && !is_file($dir . '/data/autopilot.json'));
// The indexing job counts its days from the real date, and $T0 is two days ago: give it those days first, so that $T0's own week is there.
gp_lx_request_set('backfill', 'test', 10);
for ($i = 0; $i < 20 && (gp_lx_status()['backfill']['state'] ?? '') !== 'done'; $i++) { gp_lx_run(array('budget' => 0)); }
$young = gp_lx_state(true); $young['scope_from'] = date('Ymd', $T0 - 86400);
gp_derive($young, $T0); $runs = array(gp_ap_run($young, $T0));
$first = gp_ap_preview();
t_ok('the first run already shows the last 24 hours, and asks for the older days once', isset($first['days']['now']) && count($first['items']) > 3 && is_array(gp_lx_request_get()) && (int)(gp_lx_request_get()['days'] ?? 0) === 7, json_encode(gp_lx_request_get()));
for ($i = 0; $i < 9; $i++) { $runs[] = job($T0 + 60 * ($i + 1)); }
$pv = gp_ap_preview();
$bf = gp_lx_status()['backfill'];
t_ok('the days of the last week are indexed and looked at, one per run, and no more than that', count($pv['days']) === 7 && ($bf['state'] ?? '') === 'done' && (int)$bf['days'] === 7, json_encode(array(array_keys($pv['days']), $bf['state'] ?? '')));
$items = array(); foreach ($pv['items'] as $it) { $items[$it['who'] !== '' ? $it['who'] : $it['g']['ua']] = $it; }
$x = $items['37.32.14.66'] ?? null;
t_ok('Preview: the two stubborn addresses would be blocked, none of their visitors passed, shopped or paid', $x !== null && $x['act'] === 'deny' && $x['why']['uas'] === 4 && $x['why']['checks'] > 3000 && $x['stats']['visitors'] === 4 && $x['stats']['passed'] === 0
	&& $x['stats']['basket'] === 0 && $x['stats']['paid'] === 0 && $x['days'] >= 2 && ($items['95.38.191.247']['act'] ?? '') === 'deny', json_encode($x));
t_ok('Preview: on a mobile and a home network it is a CAPTCHA, and where a person passed this week too', ($items['5.121.7.7']['act'] ?? '') === 'captcha' && ($items['2.176.7.7']['act'] ?? '') === 'captcha' && ($items['88.99.1.2']['act'] ?? '') === 'captcha'
	&& $items['88.99.1.2']['why']['net'] === 'seen');
t_ok('Preview: on a network whose kind is not known it is a CAPTCHA too, and the page says why', ($items['85.15.99.9']['act'] ?? '') === 'captcha' && ($items['85.15.1.1']['act'] ?? '') === 'captcha' && strpos(gp_ap_why($items['85.15.99.9']), 'It is not known what kind of network this is, so a CAPTCHA') !== false);
t_ok('Preview leaves alone what the owner allows now, although the log of those days does not say so', !isset($items['193.5.5.5']), json_encode($items['193.5.5.5'] ?? null));
t_ok('Preview: each line links to its requests and says why in one sentence', strpos(gp_ap_url($x, $x['from']), 'r=logs&ip=37.32.14.66&from=') !== false && strpos(gp_ap_why($x), 'User-Agents and nobody there passed it.') !== false);
t_ok('Preview does nothing: no override, no rule, no alert', !array_filter(gp_overrides_list(50)['items'] ?? gp_overrides_list(50), function ($o) { return is_array($o) && ($o['identity'] ?? '') !== '193.5.5.5'; }) && count(gp_rules_state()['rules']) === 1
	&& gp_ap_cases(gp_ap_state(), $T0) === array());
$pv_people = $pv['people'];
t_ok('the limit of a heavy reader comes from the confirmed customers and, while they are fewer than 300, from the likely people too', $pv_people['source'] === 'both' && $pv_people['n'] >= 60 && $pv_people['n_likely'] >= $pv_people['n'] && $pv_people['measured'] === 3 * $pv_people['top'] && $pv_people['limit'] === min(60, $pv_people['measured'])
	&& $pv_people['week_limit'] >= 7 * $pv_people['top'] && $pv_people['top'] >= 20 && $pv_people['top'] <= 40, json_encode($pv_people));

// ------------------------------------------------------------------ On, 40 hours
t_ok('switched on, by name in the audit log', gp_ap_set_mode('on', 'owner', '127.0.0.1') && gp_ap_state()['mode'] === 'on' && gp_audit_read(5)[0]['event'] === 'autopilot_mode');
$steps = intdiv($END - $BEGIN, $STEP);
$secs = 0.0; $down = null; $max_day = 0;
for ($i = $s0; $i < $steps; $i++) {
	$t = $BEGIN + ($i + 1) * $STEP;
	// Redis is down in hours 30 to 32 (and comes back empty, as after a restart).
	if ($i === $s0 + 30) { redis_stop(); }
	if ($i === $s0 + 32) { redis_start(); gp_override_set('allow', '193.5.5.5', 5 * 86400); }
	read_overrides();
	$n += play($i);
	pass_time($STEP);
	$before = gp_ap_state();
	$r = job($t);
	$secs += $r['seconds'];
	$st = gp_ap_state();
	$max_day = max($max_day, $st['day']['n']);
	if ($r['error'] !== '') { t_ok('hour ' . ($i - $s0) . ' runs without an error', false, $r['error']); }
	if ($i === $s0 + 31) { $down = array(count($before['active']), count($st['active']), $r['error'], $st['ended'] === $before['ended']); }
	if ($i === $s0 + 32) { t_ok('Redis back after a restart: what it lost is set again', gp_override_peek('deny', '37.32.14.66')[0] === 'deny', json_encode(gp_override_peek('deny', '37.32.14.66'))); }
	if ($i === $s0) { t_ok('hour 1: both stubborn addresses are blocked for 24 hours', gp_override_peek('deny', '37.32.14.66')[0] === 'deny' && gp_override_peek('deny', '95.38.191.247')[0] === 'deny'); }
}
$END = $t;                                          // the last job run: the overrides' time counts from here
$st = gp_ap_state();
$by = array(); foreach ($st['active'] as $a) { $by[$a['who'] !== '' ? $a['who'] : $a['g']['ua']] = $a; }
$ended = array(); foreach ($st['ended'] as $a) { $ended[$a['who'] !== '' ? $a['who'] : $a['g']['ua']][] = $a; }
t_ok('Redis down: no error, nothing forgotten, nothing ended', $down !== null && $down[2] === '' && $down[3] && $down[1] >= $down[0], json_encode($down));
t_ok('1 stubborn: still blocked after 40 hours, renewed while it goes on, and never undone', isset($by['37.32.14.66'], $by['95.38.191.247']) && $by['37.32.14.66']['act'] === 'deny' && $by['37.32.14.66']['renewed'] >= 1 && $by['37.32.14.66']['hits'] > 3000
	&& !isset($ended['37.32.14.66']), json_encode($by['37.32.14.66'] ?? null));
t_ok('1 stubborn: a CAPTCHA on the mobile and the home network', ($by['5.121.7.7']['act'] ?? '') === 'captcha' && ($by['2.176.7.7']['act'] ?? '') === 'captcha');
t_ok('1 stubborn: the VPN address with people on it is not touched', !isset($by['88.99.1.1']) && !isset($ended['88.99.1.1']));
$fam = $ended['2.177.8.8'][0] ?? null;
t_ok('1 stubborn: people turn up behind a home address and solve the CAPTCHA: undone, and not repeated', $fam !== null && $fam['end'] === 'undone' && $fam['reason'] === 'solved' && !isset($by['2.177.8.8']) && ($st['no_repeat']['ip:2.177.8.8'] ?? 0) > $END + 25 * 86400
	&& count($ended['2.177.8.8']) === 1, json_encode($fam));
foreach (array('85.15.1.1' => 'home', '85.15.99.9' => '') as $ip => $net) {
	$x = $ended[$ip][0] ?? null; $met6 = array(); $gone6 = array();
	for ($i = 0; $i < 6; $i++) { $met6[] = $TOUCHED['new' . $ip . $i]['ip'] ?? ''; if ($WHO['new' . $ip . $i]['gone']) { $gone6[] = $i; } }
	t_ok("1 stubborn: six new people without a token behind $ip (" . ($net === '' ? 'a network nobody knows' : 'a home provider') . '): a CAPTCHA, never a block; nobody is locked out, and it is undone once they solve it', !in_array('deny', $met6, true) && !$gone6
		&& $x !== null && $x['act'] === 'captcha' && empty($x['soft']) && $x['why']['net'] === $net && $x['end'] === 'undone' && $x['reason'] === 'solved' && !isset($by[$ip]), json_encode(array($met6, $gone6, $x)));
}
t_ok('1 stubborn: a block is only on a network known as a data centre', !array_filter(array_merge(array_values($st['active']), $st['ended']), function ($a) { return ($a['act'] === 'deny' || !empty($a['soft'])) && gp_ap_net_kind($a['asn'], $a['who']) !== 'datacentre'; })
	&& gp_ap_net_kind(31549, '85.15.1.1') === 'home' && gp_ap_net_kind(0, '85.15.1.1') === '');
$grp = null; $ad = $ended[$INSTA][0] ?? null;
foreach ($by as $k => $a) { if (strpos($k, 'grp') !== false) { $grp = $a; } }
$rule = $grp ? gp_ap_rule_find($grp['rule']) : null;
t_ok('2 group: one CAPTCHA rule for that exact User-Agent on that network, for 7 days, before the owner\'s monitored rule', $rule !== null && $rule['mode'] === 'enforce' && $rule['action'] === 'captcha' && $rule['ua']['type'] === 'exact' && $rule['asn']['values'] === array('201100')
	&& $rule['priority'] < 50 && $rule['created_by'] === 'autopilot' && $rule['expires_at'] - $grp['made'] === 7 * 86400 && $grp['shown'] >= 80 && $grp['solved'] === 0, json_encode(array($grp, $rule)));
t_ok('2 group: people from an advertisement solve it: the rule is gone, not repeated', $ad !== null && $ad['end'] === 'undone' && $ad['reason'] === 'solved' && gp_ap_rule_find($ad['rule']) === null && count($ended[$INSTA]) === 1 && !isset($by[$INSTA]), json_encode($ad));
$dev = function ($id) { return substr(md5('dev' . $id), 0, 16); };
t_ok('3 reader: a scraper with a real browser gets a CAPTCHA, and a slow one that stays under the day\'s limit by its week', ($by[$dev('real1')]['act'] ?? '') === 'captcha' && isset($by[$dev('real2')]) && !empty($by[$dev('slow1')]['why']['week']),
	json_encode(array($by[$dev('slow1')] ?? null)));
$drop = $by['2.178.3.3'] ?? null;
t_ok('3 cookie dropping: many cookies one after another on one address are one reader: a CAPTCHA for the address', $drop !== null && $drop['kind'] === 'dropper' && $drop['act'] === 'captcha' && $drop['why']['cookies'] >= 3, json_encode($drop));
$left = array(); foreach ($st['left'] as $l) { if (is_string($l['who'])) { $left[$l['who']] = $l['why']; } }
t_ok('3 cookie dropping: never on a mobile address many people share', !isset($by['5.120.9.9']) && !isset($ended['5.120.9.9']));
t_ok('left alone, with the reason: the allow override, the allow list, the unverified GPTBot, staff', ($left['193.5.5.5'] ?? '') === 'allow' || !isset($by['193.5.5.5']), json_encode($left));
t_ok('... on the page as well', ($left['193.6.6.6'] ?? '') === 'allow' && ($left['193.5.5.5'] ?? 'allow') === 'allow' && ($left['20.171.9.9'] ?? '') === 'crawler' && in_array('staff', $left, true), json_encode($left));
t_ok('never touched: crawlers, staff, what the owner allowed', !array_filter(array_keys($TOUCHED), function ($id) use ($WHO) { return in_array($WHO[$id]['scen'], array('crawler', 'staff', 'owner allowed', 'allow list'), true); }));
$paid = array(); foreach ($MARKS as $m) { if ($m[0] < $END) { $paid[$m[1]] = true; } }
$met_paid = array_keys(array_intersect_key($TOUCHED, $paid));
t_ok('no confirmed customer was blocked or asked, but the one whose payment came after the CAPTCHA', $met_paid === array('grqcust'), json_encode($met_paid));
t_ok('the sale day, the mobile address and the VPN: nobody touched', !array_filter(array_keys($TOUCHED), function ($id) use ($WHO) { return $WHO[$id]['person'] && in_array($WHO[$id]['scen'], array('sale day', 'mobile address', 'VPN', 'customer', 'visitor'), true); }));
t_ok('the owner\'s rule is as it was', gp_rules_state()['rules'][array_search('r-own', array_column(gp_rules_state()['rules'], 'id'), true)] == $OWN_RULE);
t_ok('under the daily limit', $max_day <= GP_AP_DAILY);

$off4 = $ended['91.98.4.4'][0] ?? null;
t_ok('1 stubborn: a blocked address where people with a valid token turn up gets a CAPTCHA instead, and none at all once they solve it', $off4 !== null && !empty($off4['soft']) && $off4['end'] === 'undone' && $off4['reason'] === 'solved', json_encode($off4));
$rd = $ended[$dev('reader')][0] ?? null;
t_ok('3 reader: a person who really reads that much solves one CAPTCHA and is left alone', $rd !== null && $rd['end'] === 'solved' && count($ended[$dev('reader')]) === 1 && !isset($by[$dev('reader')]) && ($left[substr(md5('solvedreader'), 0, 16)] ?? '') === 'solved'
	&& !array_filter($by, function ($a) { return $a['who'] === substr(md5('solvedreader'), 0, 16); }), json_encode(array($rd, $left)));
$gq = $ended['Mozilla/5.0 (X11; Linux x86_64) Chrome/118.0.0.0 grq'][0] ?? null;
t_ok('2 group: one confirmed customer among those asked undoes the rule', $gq !== null && $gq['end'] === 'undone' && $gq['reason'] === 'paid' && gp_ap_rule_find($gq['rule']) === null, json_encode($gq));

// ---- alerts
$cs = gp_ap_cases($st, $END);
t_ok('one alert for what was undone, none for anything else', count($cs) === 1 && strpos($cs[0]['id'], 'ap_undone_') === 0 && strpos($cs[0]['text'], '6 actions were undone') === 0, json_encode($cs));
$gl = gp_groups(gp_lx_state(true));
$in = array('groups' => $gl['groups'], 'wrong' => $gl['wrong'], 'role' => 'admin', 'rules' => gp_rules_state()['rules'], 'now' => $END, 'snapshot' => array('dash' => array('funnel' => array('captcha' => array('served' => 100, 'solved' => 0)))));
$kinds = function ($ap) use ($in) { return array_count_values(array_column(gp_cases($in + array('autopilot' => $ap)), 'kind')); };
t_ok('nothing is asked about what Autopilot handles; in Preview, and when its job stands still, the alerts are there as before', !isset($kinds($st)['group']) && !isset($kinds($st)['wrong']) && !isset($kinds($st)['captcha'])
	&& isset($kinds(array('mode' => 'preview') + $st)['captcha']) && isset($kinds(array('at' => $END - 7200) + $st)['captcha']), json_encode(array($kinds($st), $kinds(array('mode' => 'preview') + $st))));

// ---- labels
$lab = gp_ap_labels_read();
t_ok('labels: what held is a bot, a heavy reader and the stubborn addresses included', ($lab[$dev('real1')][0] ?? null) === 1 && ($lab['37.32.14.66|' . substr(md5($WHO['stub37.32.14.660']['ua']), 0, 12)][0] ?? null) === 1);
t_ok('labels: who solved it in an undone action is a person, and its bots lost their label', ($lab[substr(md5('solvedfam0'), 0, 16)][0] ?? null) === 0 && !array_filter($lab, function ($l) use ($fam) { return $l[0] === 1 && $l[1] === $fam['key'] . '@' . $fam['made']; }));
$wrong = array(); foreach ($WHO as $w) { if ($w['person'] && ($lab[$w['dev']][0] ?? 0) === 1) { $wrong[] = $w['id']; } }
t_ok('labels: no person is labelled a bot', !$wrong, implode(', ', $wrong));

// ---- the table
$rows = array(1 => array('Stubborn address'), 2 => array('Suspicious group'), 3 => array('Heavy reader'));
$dec = array();
foreach (array_merge(array_values($st['active']), $st['ended']) as $a) { $dec[$a['d']][] = $a; }
$met = array(1 => array(array(), array()), 2 => array(array(), array()), 3 => array(array(), array()));
foreach ($TOUCHED as $id => $t) {
	$w = $WHO[$id];
	foreach ($t as $what => $_) {
		$d = $what === 'rule' ? 2 : ($what === 'dev' ? 3 : (($by[$w['ip']] ?? $ended[$w['ip']][0] ?? array('d' => 1))['d']));
		$met[$d][$w['person'] ? 1 : 0][$w['dev'] !== '' && !$w['person'] ? $w['ip'] : ($w['person'] ? $id : $w['ip'])] = array($w['scen'], $w['tl'] === 'c');
	}
}
echo "\nDecision           actions  bots caught (addresses)  people touched   of them solved it  undone\n";
foreach (array(1 => 'stubborn address', 2 => 'suspicious group', 3 => 'heavy reader') as $d => $name) {
	printf("%-18s %7d  %23d  %14d  %18d  %6d\n", $name, count($dec[$d] ?? array()), count($met[$d][0]), count($met[$d][1]), count(array_filter($met[$d][1], function ($x) { return $x[1]; })),
		count(array_filter($dec[$d] ?? array(), function ($a) { return ($a['end'] ?? '') === 'undone'; })));
	foreach (array(0 => 'bots', 1 => 'people') as $k => $label) { $c = array_count_values(array_column($met[$d][$k], 0)); if ($c) { echo '                     ' . $label . ': ' . implode(', ', array_map(function ($a, $b) { return $b . ' ' . $a; }, array_keys($c), $c)) . "\n"; } }
}
echo sprintf("%s log rows, %d confirmed customers, limit %d pages a day / %d a week, %d job runs of %.2f s on average\n\n", number_format($n), count($paid), $st['people']['limit'], $st['people']['week_limit'], $LIVE_H, $secs / $LIVE_H);
t_ok('every kind of bot was caught', count($met[1][0]) >= 6 && count($met[2][0]) >= 90 && count($met[3][0]) >= 4, json_encode(array(count($met[1][0]), count($met[2][0]), count($met[3][0]))));

// ------------------------------------------------------------------ Undo, the limit, the owner's own things, everything off
$lx = gp_lx_state(true);
$key = 'dev:' . $dev('real1');
t_ok('Undo: the CAPTCHA is gone, not repeated for 30 days, and the device is a person for the classifier', ($u = gp_ap_undo($key, 'owner', '127.0.0.1', $END)) === 'ok' && gp_override_peek('captcha', $dev('real1'))[0] === '' && (gp_ap_labels_read()[$dev('real1')][0] ?? null) === 0
	&& gp_ap_undo($key, 'owner', '', $END) === 'gone', json_encode(array($u, gp_override_peek('captcha', $dev('real1')), gp_ap_labels_read()[$dev('real1')] ?? null)));
$cx = gp_ap_context($lx['db'], gp_ap_state(), $END);
$r = gp_ap_decide($lx['db'], $cx, array(), $END - 86400, $END, true);
t_ok('... and the next decision leaves it alone and says so', !in_array($key, array_column($r['do'], 'key'), true) && in_array(array('who' => $dev('real1'), 'why' => 'undone', 'kind' => 'reader'), $r['left'], true));
gp_gt_set($dev('slow1'), 0, 'owner', '');
t_ok('a device the owner labelled human is left alone', gp_ap_owner_safe($dev('slow1')) === 'human' && gp_ap_owner_safe('193.5.5.5') === 'allow' && gp_ap_owner_safe('37.32.14.66') === '');
t_ok('an override of the owner is never replaced', gp_override_set('challenge', '203.0.113.99', 3600) && gp_ap_override_put('deny', '203.0.113.99', 3600) === 'owner' && gp_override_peek('deny', '203.0.113.99')[0] === '' && gp_override_peek('challenge', '203.0.113.99')[0] === 'challenge');
// Moving rules about numbers them all again: that is not a change of Autopilot's rule.
gp_rules_update(function ($rs) use ($grp) { foreach ($rs as $i => $x) { $rs[$i]['priority'] = $x['id'] === $grp['rule'] ? 20 : 10; $rs[$i]['updated_at'] = time() + 5; } return $rs; }, 'rule_update', 'owner', '');
gp_ap_run($lx, $END + 60);
t_ok('the owner reorders the rules: Autopilot still looks after its own', isset(gp_ap_state()['active'][$grp['key']]));
// The owner changes a rule and lengthens an override of Autopilot: both are theirs from then on.
gp_rules_update(function ($rs) use ($grp) { foreach ($rs as $i => $x) { if ($x['id'] === $grp['rule']) { $rs[$i]['name'] = 'Kept by me'; } } return $rs; }, 'rule_update', 'owner', '');
gp_override_retime('deny', '95.38.191.247', 6 * 86400);
gp_ap_run($lx, $END + 200);
$st = gp_ap_state();
$kept = array(); foreach ($st['ended'] as $a) { if ($a['end'] === 'removed' && $a['reason'] === 'changed') { $kept[$a['who'] ?: $a['rule']] = true; } }
t_ok('what the owner changed is the owner\'s: Autopilot lets go of it', isset($kept[$grp['rule']], $kept['95.38.191.247']) && gp_ap_rule_find($grp['rule'])['name'] === 'Kept by me', json_encode($kept));
// A block near its end is renewed while the network is known as a data centre, and not any more when the owner has corrected that.
$near = function ($asn, $now) use ($lx) {
	gp_ap_tx(function (&$s) use ($asn, $now) { $s['active']['ip:37.32.14.66']['asn'] = $asn; $s['active']['ip:37.32.14.66']['until'] = $now + 3600; return true; });
	pass_time(130);
	gp_override_retime('deny', '37.32.14.66', 3600);
	$n = gp_ap_state()['active']['ip:37.32.14.66']['renewed']; gp_ap_run($lx, $now);
	return (gp_ap_state()['active']['ip:37.32.14.66']['renewed'] ?? -1) - $n;
};
$near = array($near(201501, $END + 330), $near(202468, $END + 460));
t_ok('1 stubborn: a block is not renewed on a network that is not known as a data centre any more', $near === array(0, 1), json_encode($near));
// The daily limit.
$many = array(); for ($i = 0; $i < 70; $i++) { $many[] = array('key' => 'ip:203.0.113.' . $i, 'd' => 1, 'kind' => 'stubborn', 'act' => 'captcha', 'who' => '198.18.7.' . $i, 'asn' => 0, 'cc' => '', 'n' => 1, 'why' => array('checks' => 200, 'uas' => 1, 'net' => 'home')); }
gp_ap_tx(function (&$s) use ($many, $cx, $END) { $s['day'] = array('d' => date('Ymd', $END), 'n' => 0, 'left' => 0); return gp_ap_apply($s, array('do' => $many, 'left' => array()), $cx, 1, $END); });
$st = gp_ap_state();
$cs = gp_ap_cases($st, $END);
t_ok('the daily limit: 50 new actions, then it stops and raises one alert', $st['day']['n'] === GP_AP_DAILY && $st['day']['left'] === 20 && count(array_filter($cs, function ($c) { return strpos($c['id'], 'ap_limit_') === 0; })) === 1);
// Everything off while Redis is down, then back.
redis_stop();
$off = gp_ap_off_all('owner', '127.0.0.1', $END + 300);
$st = gp_ap_state();
t_ok('off and remove everything, Redis down: the rules go now, the rest waits', $off[0] && $off[2] > 40 && $st['mode'] === 'off' && !array_filter(gp_rules_state()['rules'], function ($x) use ($grp) { return strncmp($x['id'], 'ap-', 3) === 0 && $x['id'] !== $grp['rule']; }), json_encode($off));
redis_start();
$r = gp_ap_run(gp_lx_state(true), $END + 600);
t_ok('... and is finished by the job when Redis is back, although Autopilot is off', !gp_ap_state()['active'] && $r['error'] === '', json_encode(array(count(gp_ap_state()['active']), $r)));
$ids = array_column(gp_rules_state()['rules'], 'id'); sort($ids);
gp_ap_tx(function (&$s) { $s['day'] = array('d' => '', 'n' => 0, 'left' => 0); });      // another day
t_ok('the owner\'s rule and the one they took over are still there', $ids === array($grp['rule'], 'r-own') || $ids === array('r-own', $grp['rule']), json_encode($ids));
gp_ap_set_mode('on', 'owner', ''); $again = gp_ap_run(gp_lx_state(true), $END + 700);
$on = count(gp_ap_state()['active']);
$off = gp_ap_off_all('owner', '', $END + 800);
$conn = gp_redis(); $keys = array_merge((array)gv_redis_cmd($conn, array('KEYS', gv_key('deny:') . '*')), (array)gv_redis_cmd($conn, array('KEYS', gv_key('chal:') . '*')));
t_ok('off and remove everything with Redis: not one override of Autopilot is left', $on >= 3 && $off[1] >= $on && $off[2] === 0 && !$keys && !gp_ap_state()['active'], json_encode(array($again, $on, $off, $keys, gp_ap_state()['day'])));
t_ok('Off: the job does nothing', gp_ap_run(gp_lx_state(true), $END + 900)['did'] === array());

$lx = gp_lx_state(true);
// ---- too few people: no fixed number, no decision 3
$few = gp_ap_people($lx['db'], array('devs' => array('nobody' => true), 'who' => array(), 'owner' => array()), $BEGIN + 86400);
t_ok('too few people known: heavy readers are not judged at all', $few['limit'] === 0 && $few['source'] === '', json_encode($few));
$lik = gp_ap_people($lx['db'], array('devs' => array(), 'who' => array(), 'owner' => array()), $END);
t_ok('without confirmed customers the likely people (checkout, your human labels) give the limit', $lik['source'] === 'likely' && $lik['limit'] >= 60 && $lik['limit'] <= 180, json_encode($lik));

// ---- which limit: how many devices of the last week of this shop each choice meets (the people are known here)
$who = array(); foreach ($WHO as $w) { if (!isset($w['act'])) { $who[substr(md5('dev' . $w['id']), 0, 16)] = $w; } }
$known = gp_marks_set(gp_marks($END, 10.0)['marks'], $lx['db']);
$table = function ($at, $name) use ($lx, $who, $known, $day) {
	global $BEGIN;
	$set = array('devs' => array(), 'who' => array(), 'owner' => array());
	foreach ($known['devs'] as $d => $_) { if (isset($who[$d]) && $lx['db']->one("SELECT 1 AS x FROM requests WHERE dev = ? AND id < ? LIMIT 1", array((string)$d, gp_ap_id($at))) !== null) { $set['devs'][$d] = true; } }
	$of = function ($devs, $share) use ($lx, $at) { list($d, $w) = gp_ap_day_reads($lx['db'], array_map('strval', array_keys($devs)), $at - 30 * 86400, $at); return array(gp_ap_limits($d, $w, $share), $d, $w); };
	$paid = $of($set['devs'], 0.99)[0]; $likely = $of(gp_ap_likely_people($lx['db'], $at - 7 * 86400, $at) + $set['devs'], 0.95)[0];
	list(, $d, $w) = $of($who, 1);
	$both = gp_ap_limits_pick($paid, $likely);
	// 200 keen customers, who come back on every day of the week: each of their days is like the busiest day of somebody from the busiest tenth of this shop's people.
	$busy = array(); foreach ($d as $dev => $n) { if ($who[$dev]['person']) { $busy[] = $n; } } sort($busy); $busy = array_slice($busy, (int)floor(count($busy) * 0.9));
	mt_srand(5); $keen = array(); for ($i = 0; $i < 200; $i++) { $k = array(); for ($j = 0; $j < 7; $j++) { $k[] = $busy[mt_rand(0, count($busy) - 1)]; } $keen[] = array(max($k), array_sum($k)); }
	echo "\nHeavy reader limits, $name (" . $paid['n'] . ' confirmed customers, ' . $likely['n'] . " likely people)   a day  a week   people met  bots met  daily customers met, of 200\n";
	$out = array();
	foreach (array('confirmed only, week 3 x (until .37)' => array($paid['limit'], 3 * $paid['week_top']), 'likely only, week 3 x (until .37)' => array($likely['limit'], 3 * $likely['week_top']),
		'the higher, week 3 x' => array(max($paid['limit'], $likely['limit']), 3 * max($paid['week_top'], $likely['week_top'])), 'the higher, week 7 x busiest day (chosen)' => array($both['limit'], $both['week_limit']),
		'the higher, week 7 x the day\'s limit' => array($both['limit'], 7 * $both['limit'])) as $choice => $l) {
		$met = array(0, 0, 0); foreach ($keen as $k) { if ($k[0] > $l[0] || $k[1] > $l[1]) { $met[2]++; } }
		foreach ($who as $dev => $x) { if (($d[$dev] ?? 0) > $l[0] || ($w[$dev] ?? 0) > $l[1]) { $met[$x['person'] ? 0 : 1]++; } }
		printf("  %-58s %6d  %6d   %10d  %8d  %27d\n", $choice, $l[0], $l[1], $met[0], $met[1], $met[2]);
		$out[] = $met;
	}
	return $out;
};
$t1 = $table($T0, 'before the sale'); $t2 = $table($END, 'after the sale');
t_ok('the chosen limits meet no more people than any narrower choice, hardly a customer who comes back every day, and still the fast scraper', $t1[3][0] <= min($t1[0][0], $t1[1][0], $t1[2][0]) && $t2[3][0] <= min($t2[0][0], $t2[1][0], $t2[2][0]) && $t1[3][1] >= 1 && $t2[3][1] >= 1 && $t1[3][2] <= 10 && $t2[3][2] <= 10, json_encode(array($t1, $t2)));
// The numbers alone: 17 a day and 22 a week, as on production.
$prod = gp_ap_limits(array_fill(0, 40, 17), array_fill(0, 40, 22), 0.95);
t_ok('17 products a day and 22 a week: the limits are 51 and 119 (it was 66), 17 a day on every day of the week', $prod['limit'] === 51 && $prod['week_limit'] === 119, json_encode($prod));
$side = function ($n, $day, $week) { return array('n' => $n, 'top' => $day, 'limit' => 3 * $day, 'week_top' => $week, 'week_limit' => max(3 * $week, 7 * $day)); };
$p = function ($paid, $likely) { $x = gp_ap_limits_pick($paid, $likely); return array($x['source'], $x['limit'], $x['week_limit']); };
t_ok('30 confirmed customers who read little do not lower the limit; from 300 on they alone give it', $p($side(29, 5, 8), $side(400, 17, 22)) === array('likely', 51, 119) && $p($side(30, 5, 8), $side(400, 17, 22)) === array('both', 51, 119)
	&& $p($side(299, 5, 8), $side(400, 17, 22)) === array('both', 51, 119) && $p($side(300, 5, 8), $side(400, 17, 22)) === array('paid', 15, 35) && $p($side(30, 20, 90), $side(400, 17, 22)) === array('both', 60, 270)
	&& $p($side(40, 9, 20), $side(10, 50, 90)) === array('paid', 27, 63) && $p($side(29, 5, 8), $side(29, 9, 9)) === array('', 0, 0));

// ---- the page
function page($role) {
	global $dir;
	$ap = gp_ap_state(); $pv = gp_ap_preview(); $no_index = false; $indexing = false;
	ob_start();
	(function () use ($role, $ap, $pv, $no_index, $indexing) { require dirname(__DIR__) . '/panel/views/autopilot.php'; })();
	return ob_get_clean();
}
if (!function_exists('gp_docs_link')) { function gp_docs_link() { return ''; } }
gp_ap_set_mode('preview', 'owner', '');
$h = page('admin'); $o = page('operator');
t_ok('the page: Preview with its table and links; no warning; the operator sees it without a button', strpos($h, 'data-ap-table="preview"') !== false && strpos($h, 'r=logs&amp;ip=37.32.14.66') !== false && strpos($h, 'name="off_all"') !== false
	&& strpos($o, 'data-ap-table="preview"') !== false && strpos($o, '<form') === false && strpos($h . $o, 'Warning') === false && !preg_match('/>ap_[a-z_0-9]+</', $h));

// ---- the CSV files: every row and column, nothing a spreadsheet would run, a button only for administrators
$evil = array('=HYPERLINK("http://x")', '+1', '-1+1', '@SUM(1)', "\t=1", ' =1+1', 'x\\",=1+1,"', "a\nb", '"q", r', "\xEF\xBC\x9D1");
$pv = gp_ap_preview(); $ap = gp_ap_state();
$pv['items'] = array();
for ($i = 0; $i < 230; $i++) {
	$pv['items'][] = array('key' => 'k' . $i, 'd' => 2, 'kind' => 'group', 'act' => 'rule', 'who' => '', 'g' => array('ua' => $evil[$i % count($evil)] . $i, 'by' => 'cc', 'asn' => 0, 'cc' => 'US', 'nets' => 18), 'asn' => 0, 'cc' => 'US', 'n' => 52,
		'why' => array('ips' => 52, 'shop' => 52, 'pages' => 46, 'in' => 3, 'sign' => 'check', 'like' => array('m' => 52, 'different' => 46, 'usual' => 48), 'passed' => 3, 'known' => 52), 'from' => $END - 86400, 'to' => $END, 'days' => 1,
		'stats' => array('n' => 60, 'visitors' => 52, 'passed' => 3, 'basket' => 2, 'paid' => 1));
}
$file = function ($list) use ($ap, $pv) { ob_start(); gp_csv_write(gp_ap_csv_rows($list, $ap, $pv)); return ob_get_clean(); };
$read = function ($csv) { $h = fopen('php://temp', 'w+'); fwrite($h, substr($csv, 3)); rewind($h); $o = array(); while (($r = fgetcsv($h, null, ',', '"', '')) !== false) { $o[] = $r; } return $o; };
$csv = $file('preview'); $r = $read($csv);
$shape = count(array_unique(array_map('count', $r))) === 1;
$row = array_combine($r[0], $r[1]);
t_ok('CSV of the preview: all 230 rows (the page shows 100), all columns, Paid included', strncmp($csv, "\xEF\xBB\xBF", 3) === 0 && count($r) === 231 && $shape && $row['paid'] === '1' && $row['used_the_basket'] === '2' && $row['passed_a_check'] === '3' && $row['networks'] === '18'
	&& $row['reason_others_pages'] === '48', json_encode($row));
$bad = array(); foreach ($r as $line) { foreach ($line as $cell) { if (preg_match('/^\s*(?:[=+@-]|\xEF\xBC\x9D)/', $cell)) { $bad[] = $cell; } } }
t_ok('... no cell is a formula, and none breaks out of its place', !$bad && $r[1][4] === "'" . $evil[0] . '0' && $r[7][4] === $evil[6] . '6' && $r[8][4] === $evil[7] . '7', json_encode(array($bad, $r[7][4])));
$a = $read($file('active')); $e = $read($file('ended'));
t_ok('... the actions in force and the ended ones: every row, the same number of cells in each, the way it ended in words', count($a) === count($ap['active']) + 1 && count($e) === count($ap['ended']) + 1 && count($ap['ended']) > 60 && count(array_unique(array_map('count', $a))) === 1
	&& count(array_unique(array_map('count', $e))) === 1 && !preg_grep('/^ap_/', array_merge(...$e)) && in_array(gp_t('ap_end_undone_solved'), array_column($e, array_search('how_in_words', $e[0], true)), true), json_encode(array($a[0], $e[1] ?? null)));
t_ok('... the button is there for an administrator and not for the operator', strpos($h, 'csv=preview') !== false && strpos($h, 'csv=ended') !== false && strpos($o, 'csv=') === false);

echo "\nPASS $PASS  FAIL $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
