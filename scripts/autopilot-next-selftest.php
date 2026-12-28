<?php
// Self-test of Autopilot's fourth decision (panel/autopilot.php, 2026.12.40): a client that solved a CAPTCHA and carried on like a bot gets
// the next type by itself. A made-up shop with three types in use (the shapes, the text, Turnstile) asks EVERYBODY for the shapes on its
// product pages, so every person here has solved one: the hardest case for people. After seven days of logs Autopilot looks at them in
// Preview, then is On for 18 simulated days, in which every request is answered from what Autopilot has set in a throwaway redis-server and
// in the rules file, as the guard would answer it. A pass lasts 6 hours and 100 pages. The run ends with a table: who saw a second and a third
// type, and how much each kind of scraper still read.
//   people    customers who paid (some of them read more than everybody else), visitors, a person who starts with a new cookie on every
//             visit, a family behind one address, and heavy readers who never paid: at home, and three with the same browser on one mobile
//             network that many visitors use
//   scrapers  that solve one, two and all three types: single devices, groups of devices, and one that drops its cookies (at home, on a
//             mobile address)
//   php scripts/autopilot-next-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
@ini_set('memory_limit', '1024M');
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-ap-next-' . getmypid();
foreach (array($dir, $dir . '/logs', $dir . '/data', $dir . '/analyzer', $dir . '/geo', $dir . '/lists') as $d) { @mkdir($d); }
$REDIS_PORT = (int)(getenv('GV_TEST_PORT') ?: 63940) + 10;      // scripts/test-all.sh gives every suite its own ports
file_put_contents($dir . '/cfg.php', "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . "; \$c['log_dir'] = "
	. var_export($dir . '/logs', true) . "; \$c['log_retention_days'] = 30; \$c['panel_data_dir'] = " . var_export($dir . '/data', true)
	. "; \$c['analyzer']['main_country'] = 'IR'; \$c['redis'] = array('host' => '127.0.0.1', 'port' => " . $REDIS_PORT . ", 'timeout' => 0.5, 'breaker_ttl' => 1); return \$c;\n");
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
mt_srand(40);

// ------------------------------------------------------------------ the shop
$ap_off = (int)(getenv('AP_HOUR') ?: 20) - (int)gmdate('G'); if ($ap_off > 14) { $ap_off -= 24; } if ($ap_off < -12) { $ap_off += 24; }
date_default_timezone_set('Etc/GMT' . ($ap_off > 0 ? '-' : '+') . abs($ap_off));      // always the same local time of day, as in autopilot-selftest.php
$LIVE_D = 18; $STEP = 10800;
$END = intdiv(time(), 3600) * 3600;
$T0 = $END - $LIVE_D * 86400;                      // switched on here
$BEGIN = $T0 - 7 * 86400;
const PASS_S = 21600, PASS_N = 100;
$CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
$ANDROID = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
$IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
$HUMAN = array('shapes' => 0.9, 'text' => 0.85, 'turnstile' => 0.95);
$SEQ = 0; $EVENTS = array(); $MARKS = array(); $WHO = array();
function ev($ts, $id, $p) { global $EVENTS, $STEP, $BEGIN; $EVENTS[intdiv((int)$ts - $BEGIN, $STEP)][] = array($ts, $id, $p); }
function who($id, $person, $scen, $ip, $ua, $asn, $cc, array $can) {
	global $WHO;
	$WHO[$id] = array('id' => $id, 'person' => $person, 'scen' => $scen, 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'cc' => $cc, 'can' => $can, 'dev' => substr(md5('dev' . $id), 0, 16), 'pass' => array(), 'fail' => 0, 'gone' => false,
		'met' => array(), 'read' => 0, 'late' => 0);
	return $id;
}
function product($n) { return '/product/item-' . (int)$n; }
function popular() { return (int)floor(3000 * pow(mt_rand() / mt_getrandmax(), 2.5)); }
function visit($id, $ts, $products, $buy = false, $gap = 0) {
	global $MARKS;
	ev($ts, $id, '/');
	for ($i = 0; $i < $products; $i++) { $ts += $gap ?: mt_rand(15, 70); ev($ts, $id, product(popular())); }
	if ($buy) { ev($ts + 60, $id, '/index.php?route=checkout/checkout'); $MARKS[] = array($ts + 200, $id); }
}
function walk($id, $from, $to, $gap, $base) { $n = 0; for ($t = $from; $t < $to; $t += mt_rand((int)($gap * 0.7), (int)($gap * 1.3))) { ev($t, $id, product($base + $n++)); } }
$DAYS = 7 + $LIVE_D;
$at = function ($d, $h0 = 8, $h1 = 20) use ($BEGIN) { return $BEGIN + $d * 86400 + mt_rand($h0 * 3600, $h1 * 3600); };
// ---- people
for ($i = 0; $i < 400; $i++) {                      // paid once, on one of the days; 3 to 28 products
	$id = who('cust' . $i, true, 'customer', '5.' . (62 + intdiv($i, 200)) . '.' . $i % 200 . '.9', $i % 2 ? $IPHONE : $CHROME, 58224, 'IR', $HUMAN);
	$d = $i < 340 ? $i % 6 : mt_rand(7, $DAYS - 2);
	visit($id, $at($d), 3 + $i % 26, true);
	if ($i % 3 === 0) { visit($id, $at($d + 1), 2 + $i % 12); }
}
for ($i = 0; $i < 3; $i++) {                        // keen customers: they paid in the first week and later read 100 to 190 products a day
	$id = who('keen' . $i, true, 'keen customer', '5.70.' . $i . '.9', $i % 2 ? $IPHONE : $CHROME, 58224, 'IR', $HUMAN);
	visit($id, $at($i % 5), 12, true);
	for ($d = 8 + $i; $d < $DAYS; $d += 2) { visit($id, $at($d, 8, 16), 100 + 40 * $i); }
}
for ($i = 0; $i < 160; $i++) { $id = who('vis' . $i, true, 'visitor', '31.7.' . $i . '.9', $i % 2 ? $ANDROID : $CHROME, $i % 2 ? 44244 : 58224, 'IR', $HUMAN); for ($d = $i % 4; $d < $DAYS; $d += 4) { visit($id, $at($d), mt_rand(1, 14)); } }
for ($d = 0; $d < $DAYS; $d++) { visit(who('fresh' . $d, true, 'new cookie every visit', '31.9.1.1', $CHROME . ' f', 58224, 'IR', $HUMAN), $at($d), 18); }
for ($i = 0; $i < 6; $i++) { $id = who('fam' . $i, true, 'family, one address', '31.9.2.2', $IPHONE, 58224, 'IR', $HUMAN); for ($d = $i % 2; $d < $DAYS; $d += 2) { visit($id, $at($d, 17, 22), mt_rand(10, 30)); } }
for ($i = 0; $i < 8; $i++) {                        // heavy readers who never paid: 110 to 215 products a day, on every day or on every third
	$id = who('heavy' . $i, true, 'heavy reader', '31.8.' . $i . '.9', $i % 2 ? $CHROME . ' h' . $i : $IPHONE, 58224, 'IR', $HUMAN);
	for ($d = 8 + $i; $d < $DAYS; $d += $i % 2 ? 1 : 3) { visit($id, $at($d, 8, 16), 110 + 15 * $i); }
}
for ($i = 0; $i < 3; $i++) { $id = who('mheavy' . $i, true, 'heavy reader, mobile', '5.120.' . $i . '.9', $ANDROID, 44244, 'IR', $HUMAN); for ($d = 9; $d < $DAYS; $d++) { visit($id, $at($d, 8, 16), 120 + 10 * $i); } }
// ---- scrapers
$SHA = array('shapes' => 1.0); $TWO = $SHA + array('text' => 1.0); $ALL = $TWO + array('turnstile' => 1.0);
$D8 = $BEGIN + 5 * 86400;
walk(who('one', false, 'solves one type', '185.10.1.1', $CHROME, 201300, 'IR', $SHA), $D8, $END, 200, 10000);
walk(who('two', false, 'solves two types', '185.10.1.2', $CHROME, 201301, 'IR', $TWO), $D8, $END, 200, 20000);
walk(who('all', false, 'solves all types', '185.10.1.3', $CHROME, 201302, 'IR', $ALL), $D8, $END, 200, 30000);
foreach (array('g1' => array($SHA, 201400, 'group, solves one type'), 'g2' => array($TWO, 201401, 'group, solves two types'), 'g3' => array($ALL, 201402, 'group, solves all types')) as $g => $x) {
	for ($i = 0; $i < 6; $i++) { walk(who($g . $i, false, $x[2], '91.' . $x[1] % 200 . '.' . $i . '.7', 'Mozilla/5.0 (Windows NT 6.1) Chrome/88.0.4324.96 ' . $g, $x[1], 'NL', $x[0]), $D8 + $i * 300, $END, 600, 40000 + crc32($g) % 90 * 10000 + $i * 5000); }
}
foreach (array('drop' => array('2.178.3.3', 58224, 'drops cookies, solves one type'), 'dropm' => array('5.121.9.9', 44244, 'drops cookies, mobile')) as $g => $x) {
	$t = $D8;
	for ($k = 0; $t < $END; $k++) { $id = who($g . $k, false, $x[2], $x[0], $CHROME . ' d', $x[1], 'IR', $SHA); for ($j = 0; $j < 50 && $t < $END; $j++) { ev($t, $id, product(($g === 'drop' ? 2000000 : 3000000) + $k * 50 + $j)); $t += mt_rand(120, 260); } }
}

// ------------------------------------------------------------------ settings: three types in use, and the owner's rule that asks for a CAPTCHA
file_put_contents($dir . '/keys.php', gv_ct_keys_text(array('turnstile' => array('site' => 'site-1', 'secret' => 'secret-0123456789', 'hosts' => array('shop.test'), 'ok' => time()))));
$S = gp_ct_save(array('on' => array('shapes', 'text', 'turnstile'), 'default' => 'shapes'), 'owner', '');
t_ok('three types are in use, and the order is the built-in one', $S[0] && array_keys(gp_ct_choices()) === array('shapes', 'text', 'turnstile') && gp_ct_order() === gp_ct_order_builtin(), json_encode($S));
gp_rules_update(function ($r) { return array(gv_rule_validate(array('id' => 'r-all', 'name' => 'Products', 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha', 'priority' => 50, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/product'))), true)[1]); }, 'rule_create', 'owner', '');
$OWN = gp_rules_state()['rules'];

// ------------------------------------------------------------------ the guard, as far as it matters here
$LOG = array(); $CHAL = array(); $RULES = array();
function read_state() {
	global $CHAL, $RULES;
	$CHAL = array(); $conn = gp_redis();
	foreach ((array)gv_redis_cmd($conn, array('KEYS', gv_key('chal:') . '*')) as $k) { $CHAL[substr($k, strlen(gv_key('chal:')))] = gv_r_get($conn, $k); }
	t_deny((array)gv_redis_cmd($conn, array('KEYS', gv_key('deny:') . '*')));
	$RULES = gp_rules_state()['rules'];
	usort($RULES, function ($a, $b) { return $a['priority'] <=> $b['priority']; });
}
$DENY = 0; function t_deny(array $k) { global $DENY; $DENY += count($k); }
function pass_time($s) {
	$conn = gp_redis();
	foreach ((array)gv_redis_cmd($conn, array('KEYS', gv_key('') . '*')) as $key) {
		if (!preg_match('/^' . preg_quote(gv_key(''), '/') . '(deny|chal|allow):/', $key)) { continue; }
		$ttl = (int)gv_redis_cmd($conn, array('TTL', $key)) - $s;
		gv_redis_cmd($conn, $ttl > 0 ? array('EXPIRE', $key, (string)$ttl) : array('DEL', $key));
	}
}
function answer($ts, $id, $url) {
	global $WHO, $LOG, $CHAL, $RULES, $SEQ, $MODE;
	$w = &$WHO[$id];
	if ($w['gone']) { return; }
	list($p, $q) = array_pad(explode('?', $url, 2), 2, '');
	foreach ($w['pass'] as $t => $x) { if ($x[0] <= $ts || $x[1] <= 0) { unset($w['pass'][$t]); } }
	$codes = gv_ct_codes();
	$put = function (array $f) use (&$LOG, &$w, &$ts, $p, $q, &$SEQ, $codes) {
		$tt = implode(',', array_map(function ($t) use ($codes) { return $codes[$t]; }, array_keys($w['pass'])));
		$LOG[] = $f + array('v' => 5, 'rid' => sprintf('%012x', 0xe00000000 + ++$SEQ), 'ts' => round($ts + ($SEQ % 900) / 1000, 3), 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'm' => 'GET', 'p' => $p, 'q' => $q, 'aj' => 0, 'nav' => 1,
			'gate' => 0, 'tok' => 'v', 'dev' => $w['dev'], 'sf' => '', 'al' => 0, 'hc' => 9, 'sc' => 5, 'esc' => 5, 'rs' => array(), 'bot' => '', 'ref' => '', 'botv' => '', 'hold' => 0, 'ovr' => '', 'act' => 'allow', 'sh' => 0, 'ms' => 1.0,
			'cc' => $w['cc'], 'asn' => $w['asn'], 'tl' => $tt !== '' ? 'c' : 'p') + ($tt !== '' ? array('tt' => $tt) : array());
	};
	$asked = null; $by = '';
	$v = array($CHAL[$w['dev']] ?? null, $CHAL[$w['ip']] ?? null);
	if ($v[0] !== null || $v[1] !== null) { $asked = gv_ct_override_type($v[0], $v[1]); $by = 'OVR_CAPTCHA'; }
	else { foreach ($RULES as $r) { if (($r['expires_at'] === 0 || $r['expires_at'] > $ts) && gv_rule_matches($r, array('ua' => $w['ua'], 'path' => $p, 'cc' => $w['cc'], 'asn' => $w['asn'], 'ip' => $w['ip']))) { $asked = (string)($r['captcha_type'] ?? ''); $by = 'RULE:' . $r['id']; break; } } }
	if ($asked !== null) {
		$ok = $asked === '' ? (bool)$w['pass'] : isset($w['pass'][$asked]);
		if (!$ok) {
			$t = $asked === '' ? 'shapes' : $asked;
			if (!isset($w['met'][$t])) { $w['met'][$t] = $ts; }
			$put(array('act' => 'challenge', 'cap' => 'show', 'cty' => $t, 'rs' => array($by), 'ovr' => $by === 'OVR_CAPTCHA' ? 'captcha' : ''));
			if (mt_rand() / mt_getrandmax() >= ($w['can'][$t] ?? 0)) {
				$ts += 8; $put(array('act' => 'challenge', 'cap' => 'wrong', 'cty' => $t));
				if ($w['person'] && ++$w['fail'] >= 4) { $w['gone'] = true; }                    // four wrong answers in a row: this person leaves
				return;
			}
			$w['fail'] = 0; $ts += 9; $w['pass'][$t] = array($ts + PASS_S, PASS_N);
			$put(array('act' => 'token_issued', 'cap' => 'ok', 'cty' => $t, 'ct' => 9)); $ts += 1;
		}
		foreach ($w['pass'] as $t => $x) { $w['pass'][$t][1]--; }
	}
	$put(array());
	if (strncmp($p, '/product', 8) === 0) { $w['read']++; if ($ts > $GLOBALS['END'] - 86400) { $w['late']++; } }
}
function play($step) {
	global $EVENTS, $LOG, $dir, $BEGIN, $STEP, $MARKS, $WHO;
	$LOG = array(); $list = $EVENTS[$step] ?? array();
	usort($list, function ($a, $b) { return $a[0] <=> $b[0]; });
	foreach ($list as $e) { answer($e[0], $e[1], $e[2]); }
	foreach ($MARKS as $m) { $w = $WHO[$m[1]]; if (intdiv((int)$m[0] - $BEGIN, $STEP) === $step && !$w['gone']) { $LOG[] = array('v' => 5, 'ts' => $m[0], 'o' => 1, 'of' => 'r' . $m[1], 'who' => 'browser', 'ip' => $w['ip'], 'ua' => $w['ua'], 'uah' => substr(md5($w['ua']), 0, 12), 'dev' => $w['dev'], 'paid' => 1); } }
	$by = array(); foreach ($LOG as $r) { $by[date('Ymd', (int)$r['ts'])][] = json_encode($r, JSON_UNESCAPED_SLASHES); }
	foreach ($by as $d => $l) { file_put_contents($dir . '/logs/guard-' . $d . '.jsonl', implode("\n", $l) . "\n", FILE_APPEND); }
	return count($LOG);
}
function job($now) { gp_lx_run(array('budget' => 0)); $lx = gp_lx_state(true); $d = gp_derive($lx, $now); if ($d['error'] !== '') { t_ok('groups are counted', false, $d['error']); } return gp_ap_run($lx, $now); }

// ------------------------------------------------------------------ Preview
$n = 0; $steps = intdiv($END - $BEGIN, $STEP); $s0 = intdiv($T0 - $BEGIN, $STEP);
read_state();
for ($i = 0; $i < $s0; $i++) { $n += play($i); }
gp_lx_request_set('backfill', 'test', 29);
for ($i = 0; $i < 40 && (gp_lx_status()['backfill']['state'] ?? '') !== 'done'; $i++) { gp_lx_run(array('budget' => 0)); }
for ($i = 0; $i < 9; $i++) { job($T0 + 60 * $i); }
$pv = gp_ap_preview(); $p4 = array();
foreach ($pv['items'] as $it) { if ($it['d'] === 4) { $p4[$it['kind']][] = $it; } }
$dev = function ($id) { return substr(md5('dev' . $id), 0, 16); };
t_ok('Preview: the single scrapers, the three groups and the cookie dropper would get the text puzzle next', count(array_intersect(array_column($p4['reader'] ?? array(), 'who'), array($dev('one'), $dev('two'), $dev('all')))) === 3 && count($p4['group'] ?? array()) === 3
	&& in_array('2.178.3.3', array_column($p4['dropper'] ?? array(), 'who'), true) && array_unique(array_column(array_merge(...array_values($p4)), 'ctype')) === array('text'), json_encode(array_map(function ($l) { return array_map(function ($a) { return array($a['who'], $a['g']['ua'] ?? '', $a['ctype']); }, $l); }, $p4)));
// The cap of 60 product pages a day (2026.12.43) is under the 84 measured here. What it costs: a family behind one address whose visits did not overlap
// that day, and that read more than 60 together, is asked for one CAPTCHA.
t_ok('Preview: nobody of the people is on the list yet, but a family that together read more than the cap and less than the measured limit', !array_filter($pv['items'], function ($a) use ($WHO, $dev, $pv) { if ($a['who'] === '31.9.2.2' && $a['why']['pages'] > 60 && $a['why']['pages'] <= $pv['people']['measured']) { return false; } foreach ($WHO as $w) { if ($w['person'] && ($a['who'] === $w['dev'] || $a['who'] === $w['ip'])) { return true; } } return false; }), json_encode($pv['items']));
t_ok('Preview does nothing: no override, no rule, no alert', !(array)gv_redis_cmd(gp_redis(), array('KEYS', gv_key('chal:') . '*')) && gp_rules_state()['rules'] == $OWN && gp_ap_cases(gp_ap_state(), $T0) === array());
$x = $p4['reader'][0];
t_ok('each line says which type it solved, what it read then and what it would get', strpos(gp_ap_why($x), 'It solved Strong shapes, then opened ') === 0 && gp_ap_what($x)[0] === 'CAPTCHA: Strong text' && $x['why']['pages'] > $x['why']['limit'], gp_ap_why($x));
$role = 'admin'; $_SESSION = array('csrf' => 'x');
$page = function () use ($ROOT) { $role = 'admin'; $ap = gp_ap_state(); $pv = gp_ap_preview(); $no_index = false; ob_start(); require $ROOT . '/panel/views/autopilot.php'; return ob_get_clean(); };
$csv = gp_ap_csv_rows('preview', gp_ap_state(), $pv);
$c4 = array_values(array_filter($csv, function ($r) { return $r[0] === 4; }))[0];
t_ok('the page has a line for this decision and the order of the types; the file has the types', strpos($h = $page(), 'data-ap-sum="4"') !== false && strpos($h, 'data-ap-types="3"') !== false && strpos($h, 'Strong shapes, Strong text, Cloudflare Turnstile') !== false
	&& array_slice($csv[0], -3) === array('reason_solved_types', 'reason_next_type', 'reason_instead') && array_slice($c4, -3) === array('shapes', 'text', ''), json_encode($c4));
$keep = json_decode((string)file_get_contents($dir . '/ov.json'), true);
gp_config_save(array('captcha.on_text' => false, 'captcha.on_turnstile' => false), 'owner', '');
$lx = gp_lx_state(true); $cx1 = gp_ap_context($lx['db'], array('active' => array()) + gp_ap_state(), $T0);
$r1 = gp_ap_decide($lx['db'], $cx1, array(), $T0 - 86400, $T0, false);
t_ok('with one type in use this decision does nothing, and the page says why', !array_filter($r1['do'], function ($a) { return $a['d'] === 4; }) && strpos($page(), 'Only one CAPTCHA type is in use') !== false && strpos($page(), 'data-ap-sum="4"') === false);
gp_config_save(array('captcha.on_text' => true, 'captcha.on_turnstile' => true), 'owner', '');

// ------------------------------------------------------------------ On
gp_ap_set_mode('on', 'owner', '');
$secs = 0.0; $max_day = 0; $hist = array(); $alerts = array(); $undone_key = 'dev:' . $dev('one'); $jobs = 0;
for ($i = $s0; $i < $steps; $i++) {
	$t = $BEGIN + ($i + 1) * $STEP;
	read_state();
	$n += play($i);
	pass_time($STEP);
	$r = job($t); $jobs++;
	$secs += $r['seconds'];
	if ($r['error'] !== '') { t_ok('step ' . ($i - $s0) . ' runs without an error', false, $r['error']); break; }
	$st = gp_ap_state(); $max_day = max($max_day, $st['day']['n']);
	foreach ($st['active'] as $k => $a) { if ($a['d'] === 4) { $hist[$k][$a['made']] = $a['ctype']; } }
	foreach (gp_ap_cases($st, $t) as $c) { $alerts[$c['id']] = $c; }
	if ($i === $s0) {
		t_ok('the first run: one override for a device and an address, one rule for a group, all for the text puzzle', gv_r_get(gp_redis(), gv_key('chal:' . $dev('one'))) === 'c:t' && gv_r_get(gp_redis(), gv_key('chal:2.178.3.3')) === 'c:t'
			&& count(array_filter(gp_rules_state()['rules'], function ($r) { return $r['created_by'] === 'autopilot' && ($r['captcha_type'] ?? '') === 'text' && $r['priority'] < 50 && $r['expires_at'] === $GLOBALS['t'] + 7 * 86400; })) === 3, json_encode($st['active']));
		t_ok('...written to the audit log with the type', strpos((string)file_get_contents($dir . '/data/audit.jsonl'), '"captcha":"text"') !== false);
	}
}
$st = gp_ap_state();
$types = function ($key) use ($hist) { return array_values($hist[$key] ?? array()); };
$gkey = function ($g, $asn) { return 'grp:' . md5('Mozilla/5.0 (Windows NT 6.1) Chrome/88.0.4324.96 ' . $g . '|' . $asn); };
t_ok('solves one type: gets the text and stays stopped', $types($undone_key) === array('text', 'text') || $types($undone_key) === array('text') || count(array_unique($types($undone_key))) === 1, json_encode($hist[$undone_key] ?? null));
t_ok('solves two: the text, 7 quiet days, then Turnstile', $types('dev:' . $dev('two'))[0] === 'text' && in_array('turnstile', $types('dev:' . $dev('two')), true) && $WHO['two']['met']['turnstile'] - $WHO['two']['met']['text'] >= 7 * 86400 && $WHO['two']['late'] === 0, json_encode($hist['dev:' . $dev('two')] ?? null));
t_ok('solves all: each once, and then nothing more, never a block', $types('dev:' . $dev('all')) === array('text', 'turnstile') && $WHO['all']['late'] > 100 && $DENY === 0, json_encode($hist['dev:' . $dev('all')] ?? null));
t_ok('groups: the same with a rule', array_unique($types($gkey('g1', 201400))) === array('text') && array_values(array_unique($types($gkey('g2', 201401)))) === array('text', 'turnstile') && $types($gkey('g3', 201402)) === array('text', 'turnstile'), json_encode($hist));
$left = array(); foreach ($st['left'] as $l) { $left[is_array($l['who']) ? $l['who']['ua'] : $l['who']] = $l['why']; }
t_ok('no type left: said on the page, with one alert, and nothing done', ($left[$dev('all')] ?? '') === 'notype' && strpos($page(), 'id="ap-notype"') !== false && !isset($st['active']['dev:' . $dev('all')])
	&& count(array_filter(gp_ap_cases($st, $END), function ($c) { return strncmp($c['id'], 'ap_notype_', 10) === 0; })) === 1 && strpos(json_encode(gp_ap_cases($st, $END)), 'Autopilot does not block them') !== false, json_encode($left));
t_ok('drops its cookies on a home address: the address gets the text; on a mobile address nothing is done for that', $types('ip:2.178.3.3')[0] === 'text' && !isset($hist['ip:5.121.9.9']));
$P = array_filter($WHO, function ($w) { return $w['person']; });
$second = array_filter($P, function ($w) { return count($w['met']) > 1; });
$third = array_filter($P, function ($w) { return count($w['met']) > 2; });
$paid = array(); foreach ($MARKS as $m) { $paid[$m[1]] = $m[0]; }
t_ok('no confirmed customer sees a second type, however much they read', !array_intersect_key($second, $paid), implode(', ', array_keys(array_intersect_key($second, $paid))));
t_ok('of the other people only heavy readers do', !array_filter($second, function ($w) { return strncmp($w['scen'], 'heavy reader', 12) !== 0; }), implode(', ', array_keys($second)));
$soon = array(); foreach ($P as $w) { $m = array_values($w['met']); sort($m); for ($i = 2; $i < count($m); $i++) { if ($m[$i] - $m[$i - 1] < 7 * 86400) { $soon[] = $w['id']; } } }
t_ok('never a third one for the same device within 7 days', !$soon, implode(', ', $soon));
t_ok('three heavy readers with the browser of many others on a mobile network: each asked alone, no rule for everybody', !array_filter($hist, function ($_, $k) use ($ANDROID) { return $k === 'grp:' . md5($ANDROID . '|44244'); }, ARRAY_FILTER_USE_BOTH) && isset($hist['dev:' . $dev('mheavy0')]));
t_ok('nobody left the shop over it but by their own four wrong answers in a row', count(array_filter($P, function ($w) { return $w['gone']; })) <= 2, implode(', ', array_keys(array_filter($P, function ($w) { return $w['gone']; }))));
t_ok('no heavy reader is labelled a bot', !array_filter($P, function ($w) { return (gp_ap_labels_read()[$w['dev']][0] ?? 0) === 1; }));
t_ok('the owner\'s rule is as it was, and the daily limit was kept', array_values(array_filter(gp_rules_state()['rules'], function ($r) { return $r['id'] === 'r-all'; })) == array_values($OWN) && $max_day <= GP_AP_DAILY);

// ------------------------------------------------------------------ the table
$scen = array();
foreach ($WHO as $w) {
	$s = &$scen[$w['person'] ? 0 : 1][$w['scen']]; $s = $s ?? array(0, 0, 0, 0, 0);
	$s[0]++; $s[1] += count($w['met']) > 1 ? 1 : 0; $s[2] += count($w['met']) > 2 ? 1 : 0; $s[3] += $w['read']; $s[4] += $w['late']; unset($s);
}
printf("\n%-34s %8s %12s %11s %12s %14s\n", 'Who', 'devices', 'second type', 'third type', 'pages read', 'on the last day');
foreach ($scen as $k => $l) { foreach ($l as $name => $s) { printf("%-34s %8d %12d %11d %12s %14s\n", ($k ? 'bot: ' : '') . $name, $s[0], $s[1], $s[2], number_format($s[3]), number_format($s[4])); } }
printf("%s log rows; %d of %d people saw a second type (%.1f %%), %d a third, the soonest %.1f days after the second; limit %d pages a day / %d a week; %d runs of %.2f s on average\n\n", number_format($n), count($second), count($P), 100 * count($second) / count($P), count($third),
	$third ? min(array_map(function ($w) { $m = array_values($w['met']); sort($m); return ($m[2] - $m[1]) / 86400; }, $third)) : 0, $st['people']['limit'], $st['people']['week_limit'], $jobs, $secs / max(1, $jobs));

// ------------------------------------------------------------------ Undo, the owner's own things, the order, a new type
$lx = gp_lx_state(true);
$act = array_filter($st['active'], function ($a) { return $a['d'] === 4 && $a['kind'] === 'reader'; });
$key = isset($act[$undone_key]) ? $undone_key : (string)array_key_first($act); $who = substr($key, 4);
$items = function ($groups = array()) use ($lx, $END) { $cx = gp_ap_context($lx['db'], gp_ap_state(), $END); return gp_ap_decide($lx['db'], $cx, $groups, $END - 86400, $END, true); };
$find = function (array $r, $k) { foreach ($r['do'] as $a) { if ($a['key'] === $k && $a['d'] === 4) { return $a; } } return null; };
t_ok('Undo: the override is gone, and it is not done again', $key !== '' && gp_ap_undo($key, 'owner', '', $END) === 'ok' && gp_override_peek('captcha', $who)[0] === '' && $find($items(), $key) === null && (gp_ap_labels_read()[$who][0] ?? null) === 0, $key);
gp_ct_save(array('on' => array('shapes', 'text', 'turnstile', 'classic'), 'default' => 'shapes', 'ord' => array('classic' => '1', 'shapes' => '2')), 'owner', '');
t_ok('the order is a setting, and another type in use brings back a client that had solved all', gp_ct_order() === array('classic', 'shapes', 'text', 'turnstile', 'arcaptcha', 'recaptcha') && gp_ct_next(array('shapes')) === 'classic');
$later = $WHO['all']['met']['turnstile'] + 7 * 86400;
$r = $items(); $l = array(); foreach ($r['left'] as $x) { if (is_string($x['who'])) { $l[$x['who']] = $x['why']; } }
$a = $find($r, 'dev:' . $dev('all'));
t_ok('...once its 7 days are over', $later > $END ? ($l[$dev('all')] ?? '') === 'second' : ($a['ctype'] ?? '') === 'classic', json_encode(array($later - $END, $a, $l[$dev('all')] ?? '')));
t_ok('the order on the page of the types', strpos(gp_overlay_msg('bad_types', 'panel.captcha_order'), 'each once') !== false && gp_overlay_validate('panel.captcha_order', 'text,text') === array(false, 'bad_types') && gp_overlay_validate('panel.captcha_order', 'text,evil') === array(false, 'bad_types')
	&& gp_overlay_validate('panel.captcha_order', 'text,shapes') === array(true, 'text,shapes'));
t_ok('Turnstile in the place of a built-in puzzle carries what takes its place, as the button does', (function () { $x = gp_ap_do(array('key' => 'dev:feedfeedfeedfeed', 'd' => 4, 'kind' => 'reader', 'act' => 'captcha', 'who' => 'feedfeedfeedfeed', 'asn' => 1, 'cc' => 'IR', 'n' => 1, 'why' => array(), 'ctype' => 'turnstile', 'celse' => 'later', 'okind' => 'captcha:turnstile:later'), time(), 'x');
	return is_array($x) && gv_r_get(gp_redis(), gv_key('chal:feedfeedfeedfeed')) === 'c:u:l' && gp_ap_override_state($x, time()) === 'ours' && gp_ap_take_back($x, 'autopilot', '', time()) && gp_override_peek('captcha', 'feedfeedfeedfeed')[0] === ''; })());
$g = array('ua' => 'X', 'by' => 'net', 'asn' => 5, 'cc' => 'NL', 'nets' => 1);
$mk = function ($action, $prio, array $o = array()) { return gv_rule_validate($o + array('id' => 'r-x' . $prio . $action, 'asn' => array('op' => 'include', 'type' => 'number', 'values' => array('5')), 'name' => 'x', 'enabled' => true, 'mode' => 'enforce', 'action' => $action, 'priority' => $prio), true)[1]; };
t_ok('its rule never goes ahead of a block rule for the same visitors, and gives up when a rule has priority 1', gp_ct_rule_priority_safe(array($mk('captcha', 50)), $g, $END) === 49 && gp_ct_rule_priority_safe(array($mk('block', 40), $mk('captcha', 50)), $g, $END) === 49
	&& gp_ct_rule_priority_safe(array($mk('block', 60), $mk('captcha', 50)), $g, $END) === 0 && gp_ct_rule_priority_safe(array($mk('captcha', 1)), $g, $END) === 0 && gp_ct_rule_priority_safe(array(), $g, $END) === 100);
list($ok, $gone, $wait) = gp_ap_off_all('owner', '', $END);
t_ok('Turn off and remove everything takes these back too', $ok && $wait === 0 && !(array)gv_redis_cmd(gp_redis(), array('KEYS', gv_key('chal:') . '*')) && array_column(gp_rules_state()['rules'], 'id') === array('r-all'), json_encode(array($ok, $gone, $wait, array_column(gp_rules_state()['rules'], 'id'))));
echo "\nPASS $PASS  FAIL $FAIL\n";
exit($FAIL ? 1 : 0);
