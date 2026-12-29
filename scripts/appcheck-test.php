<?php
// The browser check inside Android apps (2026.12.45): PHP's built-in server + scripts/dev-router.php and a private Redis. Run through appcheck-test.sh.
//   without the header: byte for byte the answer and the log row of the previous release (random values masked, --prev)
//   inside an app: the status 200 or 503, the marks of the page, what they must not do, and that a made-up app name gains nothing
//   the search index: update from the previous release, rollback and back; the numbers of the panel (panel/appcheck.php)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:', 'prev:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6441);
$PORT = (int)($opt['http-port'] ?? 8191);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-appcheck'), '/');
$PREV = rtrim((string)($opt['prev'] ?? ''), '/');
if ($PREV !== '' && !is_file($PREV . '/guard/guard.php')) { $PREV = ''; }

define('GV_BOOT', 1);
define('GP_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';
foreach (array('logs', 'geo', 'data', 'ixlogs') as $d) { @mkdir($WORK . '/' . $d, 0777, true); }
require __DIR__ . '/lib-flowtest.php';

const SECRET = 'appcheck-test-secret';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
const DESK = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const WV = 'Mozilla/5.0 (Linux; Android 12; Pixel 5 Build/SP2A.220505.002; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36';
const GBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
$APPS = array(
	'Instagram' => array('com.instagram.android', WV . ' Instagram 390.0.0.28.85 Android (34/14; 450dpi; 1080x2125; samsung; SM-A546E; a54x; s5e8835; fa_IR; 700000000)'),
	'Telegram' => array('org.telegram.messenger', 'Mozilla/5.0 (Linux; Android 13; 2201117TG) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36'),
	'a plain WebView' => array('com.example.shop_app', WV),
);

function write_config(array $over = array()) {
	global $WORK, $RPORT;
	$c = array(
		'secret' => SECRET, 'redis' => array('host' => '127.0.0.1', 'port' => $RPORT, 'timeout' => 0.5, 'breaker_ttl' => 1), 'log_dir' => $WORK . '/logs', 'holdout_pct' => 0, 'capture_outcomes' => false,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true), 'cdn_ranges' => array('127.0.0.1/32'), 'challenge' => array('pow_bits' => 4, 'bind_ip' => true),
		'limits' => array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000, 'preview' => 20, 'bot' => 600, 'bot_unverified' => 300),
		'known_bots' => array('googlebot'), 'preview_bots' => array('telegrambot'), 'exempt_paths' => array('/callback'), 'captcha' => array('mode' => 'classic', 'type' => 'shapes', 'pow_bits' => 4, 'ip_budget' => 100000, 'group_solves' => 0),
	);
	foreach ($over as $k => $v) { $c[$k] = is_array($v) && isset($c[$k]) ? array_merge($c[$k], $v) : $v; }
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn " . var_export($c, true) . ";\n");
}
$FAILS = 0; $COUNT = 0;
function ok($name, $cond, $detail = '') {
	global $FAILS, $COUNT;
	$COUNT++;
	if (!$cond) { $FAILS++; }
	echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n";
}
function head($t) { echo "\n-- $t\n"; }
function flush_redis() { redis_cmd(array('FLUSHALL')); }
function log_lines() {
	global $WORK;
	$out = array();
	foreach ((array)glob($WORK . '/logs/guard-2*.jsonl') as $f) { $out = array_merge($out, file($f, FILE_IGNORE_NEW_LINES)); unlink($f); }
	return $out;
}
// One request: status, headers, page, the raw log lines and the last one read.
function req($path, $ip, $ua, array $h = array(), $method = 'GET', $port = null) {
	global $PORT;
	log_lines();
	$h += array('User-Agent' => $ua, 'Accept' => HTML, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	list($s, $hd, $b) = http($port ?: $PORT, $method, $path, array_filter($h, 'is_string'));
	$l = log_lines();
	return array('st' => $s, 'h' => $hd, 'b' => $b, 'l' => $l, 'row' => $l ? json_decode(end($l), true) : array());
}
function app($a) { return array('X-Requested-With' => $a); }
function hget(array $r, $k) { $o = array(); foreach ($r['h'] as $x) { if ($x[0] === $k) { $o[] = $x[1]; } } return implode(' | ', $o); }
function marks(array $r) { return preg_match_all('/\?gv_m=((js|nojs)\.[0-9a-f.]+)/', $r['b'], $m) ? array_combine($m[2], $m[1]) : array(); }
function is_check(array $r) { return strpos($r['b'], "var N = '") !== false && preg_match("/var N = '([^']+)'/", $r['b'], $m) && substr_count($m[1], '.') !== 5; }
function why(array $r) { return $r['st'] . ' ' . json_encode($r['row']); }
// What is random or a clock in an answer or a log line.
function mask($s) {
	$s = preg_replace('~data:image/[a-z]+;base64,[A-Za-z0-9+/=]+~', 'IMG', $s);
	$s = preg_replace("/var N = '[^']*'/", "var N = 'N'", $s);
	$s = preg_replace('/"(ts|ms)":[0-9.eE+-]+/', '"$1":0', $s);
	$s = preg_replace('/(name="?(?:n|nonce)"? value=")[^"]*/', '$1', $s);
	return preg_replace(array('/\b[0-9a-f]{12,}\b/', '/\b1[789]\d{8}\b/'), array('HEX', 'TS'), $s);
}

write_config(); write_rules();
start_server($PORT, array());

// ------------------------------------------------------------------
if ($PREV !== '') {
	head('Without the header: the answer and the log row of the previous release, byte for byte');
	$new = $ROOT; $ROOT = $PREV; start_server($PORT + 2, array()); $ROOT = $new;
	$kinds = array(
		'a page view (the browser check)' => array('/page?a=1', DESK), 'a page view in a WebView whose app sends no header' => array('/page', WV), 'a browser check rule' => array('/check/x', DESK),
		'a CAPTCHA rule' => array('/shop/x', DESK), 'a block rule' => array('/blocked/x', DESK), 'an exempt path' => array('/callback', DESK),
		'the shop\'s own AJAX' => array('/page', DESK, app('XMLHttpRequest') + array('Accept' => '*/*')), 'AJAX in small letters' => array('/page', DESK, app('xmlhttprequest')), 'AJAX under a CAPTCHA rule' => array('/shop/x', DESK, app('XMLHttpRequest')),
		'a request without Accept' => array('/page', DESK, array('Accept' => null)), 'a POST' => array('/page', DESK, array(), 'POST'), 'HEAD' => array('/page', DESK, array(), 'HEAD'),
		'curl' => array('/page', 'curl/8.5.0'), 'no User-Agent' => array('/page', '', array('User-Agent' => null)), 'Googlebot from a wrong address' => array('/page', GBOT), 'a preview bot' => array('/page', 'TelegramBot (like TwitterBot)'),
		'an address with gv_m in it' => array('/page?gv_m=js.0123456789ab.1700000000.0123456789abcdef0123456789abcdef', DESK), 'an empty X-Requested-With' => array('/page', DESK, app('')),
	);
	foreach (array('classic' => array(), 'strong' => array('captcha' => array('mode' => 'strong')), 'several CAPTCHA types' => array('captcha' => array('on_classic' => true, 'on_shapes' => true, 'default' => 'shapes')),
		'monitor mode' => array('enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)), 'with ignored checks and score CAPTCHA' => array('challenge' => array('ignored_max' => 1), 'captcha' => array('score' => 40, 'score_mode' => 'enforce'))) as $m => $over) {
		write_config($over); $bad = array(); $n = 0;
		foreach ($kinds as $name => $k) {
			$got = array();
			foreach (array($PORT + 2, $PORT) as $p) {
				flush_redis();
				for ($i = 0; $i < 3; $i++) {                       // three times: counters show in the row
					$r = req($k[0], '5.20.0.1', $k[1], $k[2] ?? array(), $k[3] ?? 'GET', $p);
					$hd = array_values(array_filter($r['h'], function ($x) { return !in_array($x[0], array('date', 'x-powered-by', 'host'), true); }));
					$got[$p][] = mask($r['st'] . "\n" . json_encode($hd) . "\n" . $r['b'] . "\n" . implode("\n", $r['l']));
				}
				$n++;
				if (!$r['l']) { $bad[] = "$name: no log row"; }
			}
			if ($got[$PORT] !== $got[$PORT + 2]) {
				$a = $got[$PORT + 2][2]; $b = $got[$PORT][2]; for ($i = 0; $i < min(strlen($a), strlen($b)) && $a[$i] === $b[$i]; $i++) { }
				$bad[] = "$name: " . substr($a, max(0, $i - 40), 120) . ' <> ' . substr($b, max(0, $i - 40), 120);
			}
		}
		ok("$m: " . count($kinds) . ' kinds of request, three times each', !$bad, implode("\n", $bad));
	}
	write_config();
}

// ------------------------------------------------------------------
$i = 0;
foreach ($APPS as $name => $a) {
	head("Inside an app: $name");
	flush_redis(); $i++;
	$by = array(200 => 0, 503 => 0); $bad = array(); $ref = array();
	for ($n = 1; $n <= 240; $n++) {
		$ip = "5.21.$i.$n";
		$r = req('/page', $ip, $a[1], app($a[0]));
		if (!is_check($r) || $r['row']['act'] !== 'challenge' || ($r['row']['app'] ?? '') !== $a[0] || ($r['row']['hst'] ?? 0) !== $r['st'] || !isset($by[$r['st']])) { $bad[] = why($r); continue; }
		$by[$r['st']]++; $ref[$r['st']] = $r;
		if ($n <= 40 && (req('/other', $ip, $a[1], app($a[0]))['st'] !== $r['st'] || gv_app_status(gv_cfg_defaults(array('secret' => SECRET)), array('app' => $a[0], 'ipn' => $ip, 'ua' => $a[1], 'method' => 'GET', 'accept' => HTML, 'xrw' => $a[0], 'sf' => '')) !== $r['st'])) { $bad[] = "$ip changed sides"; }
	}
	ok('the check page; the row has "app" and the status that was sent; a visitor stays in one half', !$bad, implode("\n", array_slice($bad, 0, 3)));
	ok('about half of 240 visitors get 200, the others 503', $by[200] >= 85 && $by[503] >= 85, json_encode($by));
	$m = function ($r) { return mask(json_encode(array_values(array_filter($r['h'], function ($x) { return $x[0] !== 'date'; })))) .   // the test server's clock
		 preg_replace('/\?gv_m=[a-z0-9.]+/', '?gv_m=', mask($r['b'])); };
	ok('200 and 503: the same page and the same headers, no-store among them', $m($ref[200]) === $m($ref[503]) && stripos(hget($ref[200], 'cache-control'), 'no-store') !== false, hget($ref[200], 'cache-control'));
	$plain = req('/page', '5.21.9.' . $i, $a[1]);
	$strip = function ($b) { return preg_replace(array("~<script>\(function\(\)\{try\{var u='\?gv_m=.*?</script>\n~s", '~<noscript><img src="\?gv_m=.*?</noscript>\n~s'), '', $b); };
	ok('...and the page is the one everybody gets, plus the two marks', mask($strip($ref[200]['b'])) === mask($plain['b']) && count(marks($ref[200])) === 2 && !marks($plain) && $plain['st'] === 503 && !isset($plain['row']['hst']) && !isset($plain['row']['app']));
	foreach (array('200' => 200, '503' => 503) as $set => $want) {
		write_config(array('challenge' => array('app_status' => $set)));
		$got = array(); for ($n = 1; $n <= 12; $n++) { $got[req('/page', "5.21.$i.$n", $a[1], app($a[0]))['st']] = 1; }
		ok("challenge.app_status $set: every one gets $want", array_keys($got) === array($want), json_encode($got));
	}
	foreach (array('classic' => array(), 'strong' => array('mode' => 'strong'), 'several types' => array('on_classic' => true, 'on_shapes' => true, 'default' => 'shapes')) as $mode => $cap) {
		$got = array();
		foreach (array(200, 503) as $set) {
			write_config(array('challenge' => array('app_status' => $set), 'captcha' => $cap));
			$r = req('/shop/x', "5.21.$i.250", $a[1], app($a[0])); $o = req('/shop/x', "5.21.$i.251", $a[1]);
			$got[] = array($r['st'], $r['row']['hst'] ?? 0, $r['row']['cap'] ?? '', count(marks($r)), $o['st'], count(marks($o)));
		}
		ok("the CAPTCHA page follows the setting ($mode); without the header it is 503", $got === array(array(200, 200, 'show', 2, 503, 0), array(503, 503, 'show', 2, 503, 0)), json_encode($got));
	}
	write_config();
	flush_redis();
}

// ------------------------------------------------------------------
head('The name of the app is information only');
write_config(array('challenge' => array('app_status' => '200')));
foreach (array('Com.X-Y/z <b>"1"' => 'Com.XYzb1', str_repeat('a.b_', 40) => str_repeat('a.b_', 16), '!!! ---' => '', ' XMLHttpRequest ' => '', 'XML-Http-Request' => '') as $sent => $want) {
	$r = req('/page', '5.22.0.1', WV, app($sent));
	ok('stored: ' . json_encode(substr($sent, 0, 30)) . ' as ' . json_encode(substr($want, 0, 30)), ($r['row']['app'] ?? '') === $want, why($r));
}
// hc: how many headers came, as before (one more with it).
$cmp = function (array $r) { $x = $r['row']; unset($x['hc'], $x['ts'], $x['rid'], $x['ms'], $x['app'], $x['hst'], $x['ip'], $x['ip2']); return $x; };
foreach (array('a scraper (python)' => 'python-requests/2.31', 'curl' => 'curl/8.5.0', 'a headless browser' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/126.0.0.0 Safari/537.36', 'a browser' => DESK) as $n => $ua) {
	foreach (array(array(), array('captcha' => array('score' => 40, 'score_mode' => 'enforce'))) as $over) {
		write_config($over); $bad = array(); $n0 = $n . ($over ? ', score CAPTCHA on' : '');
		foreach (array('/page', '/check/x', '/shop/x', '/blocked/x') as $p) {
			flush_redis(); $x = array(); for ($k = 0; $k < 3; $k++) { $x[] = $cmp(req($p, '5.22.1.1', $ua, array('Accept-Language' => null))); }
			flush_redis(); $y = array(); for ($k = 0; $k < 3; $k++) { $r = req($p, '5.22.1.1', $ua, app('com.made.up') + array('Accept-Language' => null)); $y[] = $cmp($r); }
			if ($x !== $y) { $bad[] = json_encode(array($p, $x, $y)); }
			if ($r['st'] === 200 && !preg_match("/var N = '/", $r['b'])) { $bad[] = "$p opened"; }
			if (hget($r, 'set-cookie') !== '') { $bad[] = "$p: a cookie"; }
		}
		ok("$n0: with a made-up app name the same score, reasons and decision, and nothing opens", !$bad, implode("\n", $bad));
	}
}
write_config(array('limits' => array('window' => 60, 'ip_ua' => 5)));
$t = array(); foreach (array(array(), app('com.made.up')) as $h) { flush_redis(); $s = array(); for ($k = 0; $k < 9; $k++) { $s[] = req('/page', '5.22.2.1', DESK, $h)['row']['act']; } $t[] = $s; }
ok('...and the same rate limit', $t[0] === $t[1] && in_array('429', $t[0], true), json_encode($t));
write_config(array('challenge' => array('app_status' => '200')));
foreach (array('Googlebot' => GBOT, 'a preview bot' => 'TelegramBot (like TwitterBot)') as $n => $ua) {
	$bad = array(); foreach (array('/page', '/check/x', '/shop/x') as $p) { $r = req($p, '5.22.3.1', $ua, app('com.made.up')); $o = req($p, '5.22.3.2', $ua); if (isset($r['row']['hst']) || marks($r) || $r['st'] !== $o['st']) { $bad[] = $p . ' ' . why($r) . $o['st']; } }
	ok("$n with an app name: the status and the page as without it", !$bad, implode("\n", $bad));
}
$r = req('/check/x', '5.22.3.3', GBOT, app('com.made.up'));
ok('...a crawler that is asked gets 503', $r['st'] === 503 && $r['row']['act'] === 'challenge', why($r));
foreach (array('XHR' => array('Accept' => '*/*'), 'fetch()' => array('Accept' => '*/*', 'Sec-Fetch-Mode' => 'cors')) as $n => $h) {
	$r = req('/page', '5.22.4.1', WV, app('com.example.app') + $h);
	ok("$n inside an app is no page view: 503 or 403 as before, no marks", in_array($r['st'], array(503, 403), true) && !isset($r['row']['hst']) && !marks($r), why($r));
}
file_put_contents($WORK . '/overlay.json', json_encode(array('challenge.app_status' => '503')));
ok('the panel\'s setting wins over the config file', req('/page', '5.22.5.1', WV, app('com.example.app'))['st'] === 503);
@unlink($WORK . '/overlay.json');
$val = array(); foreach (array('test', '200', '503', 200, '404', '', array(200)) as $v) { $val[] = gv_overlay_validate('challenge.app_status', $v)[0]; }
ok('the setting takes test, 200 and 503 and nothing else; a wrong value in the config file is test', array_slice($val, 0, 3) === array(true, true, true) && array_slice($val, 4) === array(false, false, false)
	&& gv_cfg_defaults(array('challenge' => array('app_status' => 404)))['challenge']['app_status'] === 'test' && gv_cfg_defaults(array('challenge' => array('app_status' => 200)))['challenge']['app_status'] === '200' && gv_cfg_defaults(array())['challenge']['app_status'] === 'test', json_encode($val));

// ------------------------------------------------------------------
head('The marks');
write_config(); flush_redis();
$A = app('com.example.app');
$get = function ($m, $ip = '5.23.0.1', array $h = null) use ($A) { return req('/page?gv_m=' . $m, $ip, WV, $h === null ? $A + array('Accept' => '*/*') : $h); };
$p = req('/page', '5.23.0.1', WV, $A); $mk = marks($p);
$keys0 = redis_cmd(array('KEYS', '*')); sort($keys0); $val0 = array(); foreach ($keys0 as $k) { $val0[$k] = redis_cmd(array('GET', $k)); }
$r = $get($mk['js']);
ok('the script\'s mark: 204, empty, no-store, no cookie, so the shop did not run', $r['st'] === 204 && $r['b'] === '' && stripos(hget($r, 'cache-control'), 'no-store') !== false && hget($r, 'set-cookie') === '', json_encode($r['h']));
ok('...one log line of its own act, no decision line, that names the page', count($r['l']) === 1 && $r['row']['o'] === 1 && $r['row']['act'] === 'app_js' && $r['row']['of'] === $p['row']['rid'] && !isset($r['row']['rid']) && $r['row']['app'] === 'com.example.app', json_encode($r['l']));
ok('...a second one is not written', ($r = $get($mk['js']))['st'] === 204 && !$r['l']);
$r = $get($mk['nojs']);
ok('the <noscript> mark is an act of its own, once', $r['st'] === 204 && ($r['row']['act'] ?? '') === 'app_nojs' && !$get($mk['nojs'])['l'], json_encode($r['l']));
$keys1 = redis_cmd(array('KEYS', '*')); sort($keys1); $changed = array(); foreach ($keys0 as $k) { if (redis_cmd(array('GET', $k)) !== $val0[$k]) { $changed[] = $k; } }
$added = array_values(array_diff($keys1, $keys0));
ok('no counter of the guard moved: only the marks\' own keys are new, and all of them expire', !$changed && count($added) === 3 && !array_filter($added, function ($k) { return !preg_match('/(^|:)(am|amc):/', $k) || redis_cmd(array('TTL', $k)) <= 0; }), json_encode(array($changed, $added)));
$bad = array();
foreach (array('forged' => substr($mk['js'], 0, -1) . ($mk['js'][-1] === '0' ? '1' : '0'), 'for another page' => preg_replace('/\.[0-9a-f]{12}\./', '.0123456789ab.', $mk['js']), 'of the other kind' => 'no' . $mk['js'], 'empty' => '', 'long' => str_repeat('a', 5000)) as $n => $m) {
	$r = $get($m, '5.23.0.2'); if ($r['st'] === 204 || ($r['row']['act'] ?? '') === '' || strncmp($r['row']['act'], 'app_', 4) === 0) { $bad[] = $n . ' ' . why($r); }
}
$r = req('/page?gv_m[]=1', '5.23.0.2', WV, $A); if ($r['st'] === 204 || !$r['row']) { $bad[] = 'a list'; }
$r = req('/page?gv_m=' . $mk['js'], '5.23.0.2', WV, $A, 'POST'); if ($r['st'] === 204) { $bad[] = 'POST'; }
ok('a forged, changed or empty mark is a request like any other', !$bad, implode("\n", $bad));
$old = gv_app_mark_make(SECRET, 'js', '0123456789ab', time() - GV_APP_MARK_TTL - 5);
ok('a mark older than ten minutes: 204, no line', ($r = $get($old))['st'] === 204 && !$r['l']);
flush_redis(); $lines = 0;
for ($n = 0; $n < GV_APP_MARK_MAX + 15; $n++) { $m = marks(req('/page', '5.23.0.3', WV, $A)); $lines += count($get($m['js'], '5.23.0.3')['l']); }
ok('no way to flood the log: one address and browser writes at most ' . GV_APP_MARK_MAX . ' in ten minutes', $lines === GV_APP_MARK_MAX, (string)$lines);
flush_redis(); $m = marks(req('/page', '5.23.0.4', WV, $A)); $lines = 0;
for ($n = 0; $n < 40; $n++) { $lines += count($get($m['js'], '5.23.1.' . $n)['l']); }
ok('...and one page of theirs, sent by 40 addresses, one line', $lines === 1, (string)$lines);
write_config(array('redis' => array('port' => $PORT + 16)));
$r = req('/page', '5.23.0.5', WV, $A); $m = marks($r); $x = $get($m['js'], '5.23.0.5');
ok('without Redis: the page is sent, the mark is answered and not written', is_check($r) && $x['st'] === 204 && !$x['l'], why($r));
sleep(2);                                       // the guard tries Redis again
write_config(array('log_skip_ips' => array('5.23.0.6')));
$r = req('/page', '5.23.0.6', WV, $A);
ok('an address left out of the log gets a page without marks', is_check($r) && !marks($r) && !$r['l']);
write_config(); flush_redis(); $st = array(); $rid = array();
for ($n = 0; $n < 5; $n++) { $r = req('/page', '5.23.0.7', WV, $A); $x = $get(marks($r)['js'], '5.23.0.7'); $st[$r['st']] = 1; $rid[$x['row']['of'] ?? ''] = 1; }
ok('a WebView that keeps no cookies: asked every time with the same status, one mark for each page', count($st) === 1 && count($rid) === 5 && is_check($r), json_encode(array($st, $rid)) . why($x) . json_encode($x['l']));
write_config(array('captcha' => array('on_classic' => true, 'on_shapes' => true, 'default' => 'shapes')));
$r = req('/shop/x', '5.23.0.8', WV, $A);
ok('a CAPTCHA page has marks as well', ($get(marks($r)['nojs'], '5.23.0.8')['row']['act'] ?? '') === 'app_nojs');

// ------------------------------------------------------------------
head('The numbers of the panel, and the search index over an update and a rollback');
foreach (array('data', 'filters', 'logpage', 'logindex', 'appcheck') as $lib) { require_once $ROOT . '/panel/' . $lib . '.php'; }
$now = time(); $L = array(); $seq = 0; $day = array();
$put = function ($t, array $x) use (&$day) { $day[date('Ymd', (int)$t)][] = array($t, json_encode(array('ts' => $t + 0.0) + $x)); };
$row = function ($t, $ip, $ua, $act, array $x = array()) use (&$seq, $put) {
	$rid = sprintf('%012x', ++$seq);
	$put($t, $x + array('rid' => $rid, 'ip' => $ip, 'cc' => 'IR', 'asn' => 1, 'dev' => '', 'ua' => $ua, 'uah' => substr(md5($ua), 0, 12), 'm' => 'GET', 'p' => '/product/a', 'q' => '', 'ref' => '', 'nav' => 1, 'aj' => 0, 'sc' => 0, 'rs' => array('CHAL'), 'tok' => 'm', 'act' => $act, 'sh' => 0));
	return $rid;
};
$mark = function ($t, $rid, $kind) use ($put) { $put($t, array('o' => 1, 'act' => 'app_' . $kind, 'of' => $rid, 'ip' => 'x', 'app' => 'x')); };
$ask = function ($n, $app, $hst, $pass, $kind, array $x = array()) use (&$row, &$mark, $now) {
	static $v = 0;
	for ($i = 0; $i < $n; $i++) {
		$v++; $ip = '10.' . intdiv($v, 250) . '.0.' . ($v % 250); $t = $now - 7200 - $v * 30;
		$rid = $row($t, $ip, WV, 'challenge', $x + array('app' => $app, 'hst' => $hst));
		if ($kind !== '') { $mark($t + 1, $rid, $kind); }
		if ($i < $pass) { $row($t + 3, $ip, WV, 'token_issued', array('app' => $app, 'm' => 'POST')); }
	}
	return $ip;
};
$ask(120, 'com.a', 200, 90, 'js'); $ask(130, 'com.a', 503, 30, 'js'); $ask(10, 'com.b', 503, 0, 'nojs'); $ask(5, 'com.b', 200, 0, '');
$ip = $ask(1, 'com.scan', 200, 0, ''); $row($now - 7000, $ip, WV, 'challenge', array('p' => '/wp-login.php', 'app' => 'com.scan', 'hst' => 200));
$ip = $ask(1, 'com.scan', 200, 0, ''); $row($now - 7000, $ip, WV, '404_hp', array('p' => '/administrator/index.php'));
$ip = $ask(1, 'com.mix', 200, 1, 'js'); $row($now - 7000, $ip, WV, 'challenge', array('app' => 'com.mix', 'hst' => 503));
$ask(3, 'com.not', 200, 0, 'js', array('rs' => array('TEST'))); $ask(3, 'com.not', 200, 0, '', array('sh' => 1)); $ask(3, 'com.not', 200, 0, 'js', array('cap' => 'show', 'cty' => 'classic'));
$row($now - 10, '10.9.9.9', WV, 'challenge', array('app' => 'com.new', 'hst' => 200));
$row($now - 7300, '10.9.9.8', DESK, 'challenge');
$write = function (array $day) use ($WORK) { foreach ($day as $d => $l) { usort($l, function ($a, $b) { return $a[0] <=> $b[0]; }); file_put_contents("$WORK/ixlogs/guard-$d.jsonl", implode("\n", array_column($l, 1)) . "\n"); } };
write_config(array('log_dir' => $WORK . '/ixlogs')); copy($WORK . '/config.php', $WORK . '/ixcfg.php'); write_config();
$env = array('GV_CONFIG' => $WORK . '/ixcfg.php', 'GV_OVERLAY' => $WORK . '/ov.json', 'GV_PANEL_DATA' => $WORK . '/data', 'GV_LOGINDEX_DB' => $WORK . '/data/logindex.sqlite', 'GV_RULES' => $WORK . '/data/rules.json', 'GV_IPLISTS' => $WORK . '/data/iplists.json');
foreach ($env as $k => $v) { putenv("$k=$v"); }
$cron = function ($root) { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/logindex.php') . ' cron --throttle=100 --max-rows-per-second=0 2>&1', $o, $rc); return array($rc, implode("\n", $o)); };
$write($day);
$want = array(array('app' => 'com.a', 'asked' => 250, 'js' => 250, 'nojs' => 0, 'passed' => 120, 'never' => 130), array('app' => 'com.b', 'asked' => 15, 'js' => 0, 'nojs' => 10, 'passed' => 0, 'never' => 15), array('app' => 'com.mix', 'asked' => 1, 'js' => 1, 'nojs' => 0, 'passed' => 1, 'never' => 0));
$same = function ($d) use ($want) { return is_array($d) && $d['apps'] === $want && $d['total'] === array('asked' => 266, 'js' => 251, 'nojs' => 10, 'passed' => 121, 'never' => 145) && $d['scanners'] === 2 && $d['mixed'] === 1 && $d['capped'] === false
	&& $d['arms'] === array(200 => array('asked' => 125, 'passed' => 90), 503 => array('asked' => 140, 'passed' => 30)); };
$read = function () use ($WORK) { $f = $WORK . '/data/app-check.json'; return is_file($f) ? json_decode((string)file_get_contents($f), true) : null; };
$rows = function () use ($WORK) { $db = gp_lx_open_reader($WORK . '/data/logindex.sqlite'); $n = (int)$db->val('SELECT count(*) FROM requests'); $m = gp_ac_ready($db) ? (int)$db->val('SELECT count(*) FROM app_marks') : -1; $db->close(); return array($n, $m); };
if ($PREV !== '') {
	list($rc, $o) = $cron($PREV); $a = $rows();
	ok('the index of the previous release reads these logs: the marks are no requests to it', $rc === 0 && $a === array($seq, -1), $o . json_encode($a) . $seq);
	list($rc, $o) = $cron($ROOT); $a = $rows();
	ok('update: the job adds what is missing and counts without a warning', $rc === 0 && $a[0] === $seq && $a[1] >= 0 && strpos($o, 'WARN') === false && $read() !== null, $o . json_encode($a));
	list($rc, $o) = $cron($PREV);
	$row($now, '10.9.9.7', DESK, 'allow'); $write($day);
	list($rc, $o) = $cron($PREV); $a = $rows();
	ok('rollback: the previous release goes on writing the same index', $rc === 0 && $a[0] === $seq && stripos($o, 'error') === false, $o . json_encode($a));
	$row($now + 1, '10.9.9.6', DESK, 'allow'); $write($day);
	list($rc, $o) = $cron($ROOT); ok('...and so does this one after the next update', $rc === 0 && $rows()[0] === $seq && strpos($o, 'WARN') === false, $o);
	foreach ((array)glob($WORK . '/data/*') as $f) { if (is_file($f)) { unlink($f); } }
}
list($rc, $o) = $cron($ROOT); $d = $read(); $a = $rows();
ok('a new index: every request, and the marks in a table of their own', $rc === 0 && $a[0] === $seq && $a[1] === 267, $o . json_encode($a));
ok('app, asked, script started, no JavaScript, passed, never passed; 200 and 503; scanners left out and counted; the panel\'s test page, monitor mode, CAPTCHA pages, a visitor of this minute and visitors without an app are not in it', $same($d), json_encode($d));
$c = gp_ac_compare($d['arms']);
ok('90 of 125 against 30 of 140: 200 does better', $c['res'] === '200' && round($c['diff']) === 51.0 && $c['lo'] > 35 && $c['hi'] < 65, json_encode($c));
$cr = function ($a, $b, $x, $y) { return gp_ac_compare(array(200 => array('asked' => $a, 'passed' => $b), 503 => array('asked' => $x, 'passed' => $y)))['res']; };
ok('too few to compare below 100 in either half; a small difference is no clear one; the other way round; nobody at all', array($cr(99, 90, 5000, 10), $cr(5000, 10, 99, 90), $cr(200, 100, 200, 104), $cr(200, 40, 200, 100), $cr(0, 0, 0, 0), $cr(200, 0, 200, 0)) === array('few', 'few', 'same', '503', 'few', 'same'));
$yes = array('/wp-login.php', '/blog/wp-login.php', '/administrator', '/administrator/index.php', '/WP-ADMIN/', '/wp-admin/setup-config.php', '/xmlrpc.php', '/.env', '/.env.bak', '/.git/config', '/phpmyadmin/', '/cgi-bin/x', '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php');
$no = array('/', '/product/a', '/wp-admin/admin-ajax.php', '/wp-content/uploads/a.jpg', '/administrators-guide', '/product/wp-login.php-book', '/environment', '/git', '/admin/');
ok('the addresses of scanners, and none of a shop', count(array_filter($yes, 'gp_ac_scan_path')) === count($yes) && !array_filter($no, 'gp_ac_scan_path') && !gp_ac_scan_path('/administrator/x', array('/administrator/')), json_encode(array_values(array_filter($no, 'gp_ac_scan_path'))));

// ------------------------------------------------------------------
if ($PREV !== '') {
	head('Rollback of the guard');
	file_put_contents($WORK . '/overlay.json', json_encode(array('challenge.app_status' => '200')));
	flush_redis();
	$r = req('/page', '5.24.0.1', WV, $A); $m = marks($r); $x = req('/page?gv_m=' . $m['js'], '5.24.0.1', WV, $A, 'GET', $PORT + 2);
	$o = req('/page', '5.24.0.1', WV, $A, 'GET', $PORT + 2);
	ok('the previous release ignores the setting, sends 503 again, and takes a late mark as a page view', $r['st'] === 200 && $o['st'] === 503 && is_check($o) && $x['st'] === 503 && !isset($o['row']['app']), why($o));
	@unlink($WORK . '/overlay.json');
}
foreach ((array)glob($WORK . '/php-*.log') as $f) { $l = (string)file_get_contents($f); ok('no PHP warning or error (' . basename($f) . ')', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $l), substr($l, -600)); }
$l = (string)@file_get_contents($WORK . '/logs/guard-errors.log');
ok('nothing but the missing Redis in the guard\'s error log', !preg_match('/guard_exception|_warn/', $l), substr($l, -500));

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS ? 1 : 0);
