<?php
// Over captcha.ip_budget, and the support message (2026.12.46): PHP's built-in server + scripts/dev-router.php and a private Redis. Run through
// scripts/captcha-help-test.sh budget | browser.
//   requests that never meet a CAPTCHA, and CAPTCHA pages without a support message: the previous release's answer and log row, byte for byte
//   the page: who gets it, the time left, the language, the support message, its cost in Redis commands, without Redis
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:', 'prev:', 'part:', 'shots:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6451);
$PORT = (int)($opt['http-port'] ?? 8201);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-caphelp'), '/');
$PREV = rtrim((string)($opt['prev'] ?? ''), '/');
if ($PREV !== '' && !is_file($PREV . '/guard/guard.php')) { $PREV = ''; }

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';
require_once $ROOT . '/guard/captcha.php';
require_once $ROOT . '/guard/strong.php';
require_once $ROOT . '/guard/captypes.php';
require_once $ROOT . '/guard/allowance.php';
foreach (array('logs', 'geo') as $d) { @mkdir($WORK . '/' . $d, 0777, true); }
require __DIR__ . '/lib-flowtest.php';

const SECRET = 'caphelp-test-secret';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
const DESK = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
const WV = 'Mozilla/5.0 (Linux; Android 12; Pixel 5 Build/SP2A.220505.002; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36';
const GBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
const HELP = 'Call 021-1234 <b>&"now"';
const HELP_HTML = 'Call <bdi dir="ltr">021-1234</bdi> &lt;b&gt;&amp;&quot;now&quot;';
const SHORT = "429 Too Many Requests\n";
$MODES = array('classic' => array(), 'strong shapes' => array('mode' => 'strong'), 'strong text' => array('mode' => 'strong', 'type' => 'text'),
	'several types' => array('on_classic' => true, 'on_shapes' => true, 'on_turnstile' => true, 'mode' => 'strong'));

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
function req($path, $ip, $ua, array $h = array(), $method = 'GET', $port = null) {
	global $PORT;
	log_lines();
	$h += array('User-Agent' => $ua, 'Accept' => HTML, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	list($s, $hd, $b) = http($port ?: $PORT, $method, $path, array_filter($h, 'is_string'));
	$l = log_lines();
	return array('st' => $s, 'h' => $hd, 'b' => $b, 'l' => $l, 'row' => $l ? json_decode(end($l), true) : array());
}
function hget(array $r, $k) { $o = array(); foreach ($r['h'] as $x) { if ($x[0] === $k) { $o[] = $x[1]; } } return implode(' | ', $o); }
function why(array $r) { return $r['st'] . ' ' . hget($r, 'retry-after') . ' ' . json_encode($r['row']) . ' ' . substr($r['b'], 0, 60); }
// What is random or a clock in an answer or a log line.
function mask($s) {
	$s = preg_replace('~data:image/[a-z]+;base64,[A-Za-z0-9+/=]+~', 'IMG', $s);
	$s = preg_replace("/var N = '[^']*'/", "var N = 'N'", $s);
	$s = preg_replace(array('/"(ts|ms)":[0-9.eE+-]+/', '/nonce[-=]"?[A-Za-z0-9+\/=_-]+/'), array('"$1":0', 'nonce'), $s);
	$s = preg_replace('/(name="?(?:n|nonce)"? value=")[^"]*/', '$1', $s);
	return preg_replace(array('/\b[0-9a-f]{12,}\b/', '/\b1[789]\d{8}\b/', '/sha256-[A-Za-z0-9+\/=]+/'), array('HEX', 'TS', 'SHA'), $s);
}
function whole(array $r) { return mask($r['st'] . "\n" . json_encode(array_values(array_filter($r['h'], function ($x) { return !in_array($x[0], array('date', 'x-powered-by', 'host'), true); }))) . "\n" . $r['b'] . "\n" . implode("\n", $r['l'])); }
function is_wait(array $r) { return $r['st'] === 429 && strpos($r['b'], '<!doctype html>') === 0 && hget($r, 'content-type') === 'text/html; charset=utf-8'; }
function is_short(array $r) { return $r['st'] === 429 && $r['b'] === SHORT && hget($r, 'retry-after') === '60' && hget($r, 'content-type') === 'text/plain; charset=utf-8'; }
function fa($n) { return preg_replace_callback('/\d/', function ($d) { return mb_chr(0x6F0 + (int)$d[0]); }, (string)$n); }
// $n CAPTCHA pages of one visitor; the last answer.
function tabs($n, $ip, $ua = IPHONE, array $h = array(), $path = '/shop/x', $port = null) { for ($i = 0; $i < $n; $i++) { $r = req($path . $i, $ip, $ua, $h, 'GET', $port); } return $r; }
function cpi($net) { return gv_key('cpi:' . $net); }
function budget($n, array $cap = array(), array $over = array()) { write_config(array_merge_recursive(array('captcha' => array('ip_budget' => $n) + $cap), $over)); flush_redis(); }

$k = array(); foreach (array('arcaptcha', 'turnstile', 'recaptcha') as $t) { $k[$t] = array('site' => 'site-' . $t, 'secret' => 'secret-' . $t, 'hosts' => array('shop.test'), 'ok' => 1700000000); }
file_put_contents($WORK . '/keys.php', gv_ct_keys_text($k)); putenv('GV_CAPTCHA_KEYS=' . $WORK . '/keys.php');
write_config(); write_rules();
start_server($PORT, array());

// ------------------------------------------------------------------ in a real browser
if (($opt['part'] ?? '') === 'browser') {
	budget(2, array('mode' => 'strong'), array('strings' => array('sc_help' => 'اگر نمی‌توانید آن را حل کنید، در واتساپ یا تلفن پیام بدهید: 021-1234', 'lang' => 'fa', 'dir' => 'rtl')));
	$new = $WORK; $WORK .= '/classic'; @mkdir($WORK . '/logs', 0777, true); write_rules();
	write_config(array('strings' => array('sc_help' => 'If you cannot read it, call 021-1234. ' . str_repeat('support@shop.test ', 6))));
	start_server($PORT + 1, array()); $WORK = $new;
	passthru('node ' . implode(' ', array_map('escapeshellarg', array(__DIR__ . '/captcha-budget-browser.js', "http://127.0.0.1:$PORT", 'http://127.0.0.1:' . ($PORT + 1), (string)($opt['shots'] ?? '')))), $rc);
	exit($rc);
}

// ------------------------------------------------------------------
if ($PREV !== '') {
	head('The answer and the log row of the previous release, byte for byte');
	$new = $ROOT; $ROOT = $PREV; start_server($PORT + 2, array()); $ROOT = $new;
	$xrw = array('X-Requested-With' => 'XMLHttpRequest');
	$never = array(
		'a page view (the browser check)' => array('/page?a=1', DESK), 'an iPhone' => array('/page', IPHONE), 'inside an app' => array('/page', WV, array('X-Requested-With' => 'com.example.app')), 'a browser check rule' => array('/check/x', DESK),
		'a block rule' => array('/blocked/x', DESK), 'an exempt path' => array('/callback', DESK), 'the shop\'s own AJAX' => array('/page', DESK, $xrw + array('Accept' => '*/*')), 'a request without Accept' => array('/page', DESK, array('Accept' => null)),
		'a POST' => array('/page', DESK, array(), 'POST'), 'HEAD' => array('/page', DESK, array(), 'HEAD'), 'curl' => array('/page', 'curl/8.5.0'), 'no User-Agent' => array('/page', '', array('User-Agent' => null)),
		'Googlebot from a wrong address' => array('/page', GBOT), 'a preview bot' => array('/page', 'TelegramBot (like TwitterBot)'), 'over IPv6' => array('/page', DESK, array('X-Forwarded-For' => '2001:db8:1:2::9')),
		'a valid pass' => array('/page', DESK, array('Cookie' => '_gv=' . gv_tok_make(SECRET, '', 'p', '0123456789abcdef01234567'))),
	);
	$asked = array('a CAPTCHA rule' => array('/shop/x', DESK), 'a CAPTCHA rule, over IPv6' => array('/shop/x', DESK, array('X-Forwarded-For' => '2001:db8:1:2::9')), 'AJAX under a CAPTCHA rule' => array('/shop/x', DESK, $xrw), 'a POST under a CAPTCHA rule' => array('/shop/x', DESK, array(), 'POST'));
	foreach ($MODES + array('monitor mode' => array(), 'score CAPTCHA and ignored checks' => array('score' => 40, 'score_mode' => 'enforce')) as $m => $cap) {
		write_config(array('captcha' => $cap) + ($m === 'monitor mode' ? array('enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)) : array()) + ($m === 'score CAPTCHA and ignored checks' ? array('challenge' => array('ignored_max' => 2)) : array()));
		$bad = array();
		foreach ($never + $asked as $name => $q) {
			$got = array();
			foreach (array($PORT + 2, $PORT) as $p) { flush_redis(); for ($i = 0; $i < 3; $i++) { $r = req($q[0], '5.20.0.1', $q[1], $q[2] ?? array(), $q[3] ?? 'GET', $p); $got[$p][] = whole($r); } if (!$r['l']) { $bad[] = "$name: no log row"; } }
			if ($got[$PORT] !== $got[$PORT + 2]) { $a = $got[$PORT + 2][2]; $b = $got[$PORT][2]; for ($i = 0; $i < min(strlen($a), strlen($b)) && $a[$i] === $b[$i]; $i++) { } $bad[] = "$name: " . substr($a, max(0, $i - 40), 120) . ' <> ' . substr($b, max(0, $i - 40), 120); }
		}
		ok("$m: " . count($never) . ' kinds of request that meet no CAPTCHA, and ' . count($asked) . ' that do, without a support message', !$bad, implode("\n", $bad));
	}
	budget(3);
	$a = tabs(5, '5.20.0.2', IPHONE, array(), '/shop/x', $PORT + 2); flush_redis(); $b = tabs(5, '5.20.0.2');
	ok('over the budget: the log row is the one of the previous release', $a['st'] === 429 && $a['b'] === SHORT && $b['st'] === 429 && mask(implode("\n", $a['l'])) === mask(implode("\n", $b['l'])) && in_array('CAPT_BUDGET', $b['row']['rs'], true), why($a) . why($b));
	// What it costs: the commands Redis ran for one request.
	$cost = function ($port, $fn) { redis_cmd(array('CONFIG', 'RESETSTAT')); $fn($port); $o = array(); foreach (explode("\n", (string)redis_cmd(array('INFO', 'commandstats'))) as $l) { if (preg_match('/^cmdstat_([a-z|]+):calls=(\d+)/', $l, $m) && $m[1] !== 'config|resetstat') { $o[$m[1]] = (int)$m[2]; } } ksort($o); return $o; };
	$under = array(); $over = array(); $ajax = array(); $free = array();
	foreach (array($PORT + 2, $PORT) as $p) {
		flush_redis(); tabs(1, '5.20.0.3', IPHONE, array(), '/shop/x', $p);
		$under[] = $cost($p, function ($p) { req('/shop/a', '5.20.0.3', IPHONE, array(), 'GET', $p); }); tabs(3, '5.20.0.3', IPHONE, array(), '/shop/x', $p);
		$keys = redis_cmd(array('DBSIZE')); $left = redis_cmd(array('GET', cpi('5.20.0.3')));
		$over[] = $cost($p, function ($p) { req('/shop/b', '5.20.0.3', IPHONE, array(), 'GET', $p); });
		$same = redis_cmd(array('DBSIZE')) === $keys && redis_cmd(array('GET', cpi('5.20.0.3'))) === $left;
		$ajax[] = $cost($p, function ($p) { req('/shop/b', '5.20.0.3', IPHONE, array('Accept' => '*/*'), 'GET', $p); });
		$free[] = $cost($p, function ($p) { req('/page', '5.20.0.4', IPHONE, array(), 'GET', $p); });
	}
	$pttl = $over[1]['pttl'] ?? 0; $x = $over[1]; unset($x['pttl']);
	ok('Redis: under the budget, for a script and for a page without a CAPTCHA not one command more; the page itself reads the time left in the same round trip (one PTTL) and writes nothing', $under[0] === $under[1] && $ajax[0] === $ajax[1] && $free[0] === $free[1] && $x === $over[0] && $pttl === 1 && $same,
		json_encode(array($under, $over, $ajax, $free, $same)));
}

// ------------------------------------------------------------------
head('Ten tabs from a category page, then one more');
foreach ($MODES as $m => $cap) {
	budget(10, $cap); $st = array();
	for ($i = 1; $i <= 12; $i++) { $r = req('/shop/p' . $i, '5.21.0.1', IPHONE); $st[] = $r['st']; }
	ok("$m: ten CAPTCHA pages, then the page that says so", $st === array_merge(array_fill(0, 10, 503), array(429, 429)) && is_wait($r) && strpos($r['b'], 'تعداد تلاش‌ها بیش از حد شد') !== false && $r['row']['act'] === '429' && in_array('CAPT_BUDGET', $r['row']['rs'], true) && !isset($r['row']['cap']), implode(',', $st) . why($r));
	ok('...no image, no script, no cookie, never cached or indexed', !preg_match('/<img|<script|url\(|var N/', $r['b']) && hget($r, 'set-cookie') === '' && hget($r, 'cache-control') === 'no-store' && hget($r, 'x-robots-tag') === 'noindex' && hget($r, 'x-litespeed-cache-control') === 'no-cache' && strlen($r['b']) < 2500, json_encode($r['h']));
}
$r = req('/shop/p1', '5.21.0.2', IPHONE); ok('another address is not affected', $r['st'] === 503, why($r));

head('The time left');
budget(3); $r = tabs(5, '5.21.1.1'); $ra = (int)hget($r, 'retry-after');
ok('at the start of the window: 15 minutes', $ra >= 895 && $ra <= 900 && strpos($r['b'], fa(15) . ' دقیقه') !== false, why($r));
foreach (array(899000 => array(899, 15), 840000 => array(840, 14), 600500 => array(601, 11), 61000 => array(61, 2), 59900 => array(60, 1), 5000 => array(5, 1)) as $ms => $w) {
	redis_cmd(array('PEXPIRE', cpi('5.21.1.1'), (string)$ms)); $r = req('/shop/x', '5.21.1.1', IPHONE); $e = req('/shop/x', '5.21.1.1', IPHONE, array('Accept-Language' => 'en-US'));
	$ra = (int)hget($r, 'retry-after');
	ok(($ms / 1000) . " s left: $w[1] minute(s) in both languages, Retry-After $w[0]", is_wait($r) && $ra <= $w[0] && $ra >= $w[0] - 1 && strpos($r['b'], ' ' . fa($w[1]) . ' دقیقه') !== false && strpos($e['b'], "wait $w[1] minute" . ($w[1] === 1 ? ' ' : 's ')) !== false, why($r) . why($e));
}
redis_cmd(array('PEXPIRE', cpi('5.21.1.1'), '700')); usleep(900000);
ok('when the window ends the CAPTCHA is back', ($r = req('/shop/x', '5.21.1.1', IPHONE))['st'] === 503, why($r));
tabs(5, '5.21.1.1'); redis_cmd(array('PERSIST', cpi('5.21.1.1'))); $r = req('/shop/x', '5.21.1.1', IPHONE);
ok('a counter without an end says the whole window', hget($r, 'retry-after') === '900', why($r));
$cf = gv_cfg_defaults(array('captcha' => array('ip_window' => 600)));
ok('the counter ends between the two reads: one second; no answer: the whole window; never more than it', array(gv_captcha_budget_left(-2, $cf), gv_captcha_budget_left(false, $cf), gv_captcha_budget_left(null, $cf), gv_captcha_budget_left(0, $cf), gv_captcha_budget_left(1, $cf), gv_captcha_budget_left(9999999, $cf)) === array(1, 600, 600, 1, 1, 600));

head('IPv6');
budget(3); tabs(4, '2001:db8:1:2::1'); $r = req('/shop/x', '2001:db8:1:2:ffff::7', IPHONE); $o = req('/shop/x', '2001:db8:1:3::1', IPHONE);
ok('the budget and the time left are those of the /64; the next /64 is not affected', is_wait($r) && (int)hget($r, 'retry-after') > 890 && $o['st'] === 503, why($r) . why($o));
redis_cmd(array('PEXPIRE', cpi('2001:db8:1:2::/64'), '120000')); $r = req('/shop/x', '2001:db8:1:2::9', IPHONE);
ok('...read from its own counter', is_wait($r) && in_array(hget($r, 'retry-after'), array('119', '120'), true), why($r));
budget(3, array(), array('limits' => array('v6_mint_prefix' => 56))); tabs(4, '2001:db8:1:2::1'); redis_cmd(array('PEXPIRE', cpi('2001:db8:1::/56'), '120000')); $r = req('/shop/x', '2001:db8:1:77::1', IPHONE);
ok('...and with limits.v6_mint_prefix 56 those of the /56', is_wait($r) && in_array(hget($r, 'retry-after'), array('119', '120'), true), why($r));

head('Who gets the page');
$c0 = function ($s) { return preg_replace('/"(ciu|ci)":\d+/', '"$1":0', $s); };      // the two servers count in one Redis
foreach (array('classic' => array(), 'strong' => array('mode' => 'strong'), 'several types' => $MODES['several types']) as $m => $cap) {
	budget(3, $cap); tabs(4, '5.21.2.1'); $bad = array();
	foreach (array('XHR' => array(array('X-Requested-With' => 'XMLHttpRequest')), 'an image' => array(array('Accept' => 'image/avif,*/*')), 'curl' => array(array('Accept' => '*/*')), 'HEAD' => array(array(), 'HEAD'), 'POST' => array(array(), 'POST'), 'fetch() that asks for HTML' => array(array('Sec-Fetch-Mode' => 'cors')), 'no-cors' => array(array('Sec-Fetch-Mode' => 'no-cors'))) as $n => $q) {
		$r = req('/shop/x', '5.21.2.1', IPHONE, $q[0], $q[1] ?? 'GET');
		if (is_wait($r) || ($r['st'] === 429 && !is_short($r) && $n !== 'HEAD')) { $bad[] = "$n " . why($r); }
		if ($PREV !== '') { $p = req('/shop/x', '5.21.2.1', IPHONE, $q[0], $q[1] ?? 'GET', $PORT + 2); if ($c0(whole($p)) !== $c0(whole($r))) { $bad[] = "$n: before " . why($p) . ' now ' . why($r); } }
	}
	ok("$m: a script, an image, HEAD, a POST and a fetch() get the short text of before", !$bad, implode("\n", $bad));
	$r = req('/shop/x', '5.21.2.1', IPHONE, array('Sec-Fetch-Mode' => 'navigate')); ok('...a navigation gets the page', is_wait($r), why($r));
}
foreach (array('test', '200', '503') as $s) {
	budget(3, array(), array('challenge' => array('app_status' => $s))); $h = array('X-Requested-With' => 'com.instagram.android'); $r = tabs(5, '5.21.2.2', WV, $h);
	ok("inside an Android app, challenge.app_status $s: 429, without the marks of the check page", is_wait($r) && strpos($r['b'], 'gv_m') === false && !isset($r['row']['hst']), why($r));
}
budget(2, array('score' => 10, 'score_mode' => 'enforce')); $h = array('Accept-Language' => null); for ($i = 0; $i < 4; $i++) { $r = req('/page', '5.21.2.3', 'python-requests/2.31', $h); }
ok('the score CAPTCHA over the budget: the page, with the time left', is_wait($r) && in_array('CAPT_SCORE', $r['row']['rs'], true) && (int)hget($r, 'retry-after') > 890, why($r));
$dev = '0123456789abcdef01234567'; $ck = array('Cookie' => '_gv=' . gv_tok_make(SECRET, '5.21.2.4', 'p', $dev));
budget(2, array('device_budget' => true), array('limits' => array('device_hour' => 2))); for ($i = 0; $i < 6; $i++) { $r = req('/page', '5.21.2.4', IPHONE, $ck); }
ok('the CAPTCHA in place of a device limit: the same', is_wait($r) && in_array('DEV_HOUR', $r['row']['rs'], true) && (int)hget($r, 'retry-after') > 890, why($r));
budget(2); redis_cmd(array('SETEX', gv_key('chal:5.21.2.5'), '600', 'c')); for ($i = 0; $i < 4; $i++) { $r = req('/page', '5.21.2.5', IPHONE); }
ok('a temporary CAPTCHA on an address: the same', is_wait($r) && in_array('OVR_CAPTCHA', $r['row']['rs'], true) && (int)hget($r, 'retry-after') > 890, why($r));
budget(100000, array(), array('limits' => array('ip' => 2))); $r = tabs(4, '5.21.2.6', IPHONE, array(), '/page');
ok('a 429 of a rate limit is no CAPTCHA budget: the short text as before', is_short($r) && !in_array('CAPT_BUDGET', $r['row']['rs'], true), why($r));

head('"Allow for 7 days" opens the shop at once');
foreach (array('the device' => $dev, 'the address' => '5.21.2.7') as $n => $id) {
	budget(2); $ck = array('Cookie' => '_gv=' . gv_tok_make(SECRET, '5.21.2.7', 'p', $dev)); $a = tabs(4, '5.21.2.7', IPHONE, $ck);
	redis_cmd(array('SETEX', gv_key('allow:' . $id), '604800', '1')); $r = req('/shop/x', '5.21.2.7', IPHONE, $ck);
	ok("an allow override on $n beats the rule and the budget", $a['st'] === 429 && $r['row']['act'] === 'allow_override' && $r['st'] !== 429 && strpos($r['b'], 'var N') === false, why($r));
}

head('The language');
foreach (array(array('fa-IR,fa;q=0.9', 'en', 'fa'), array('en-US,en;q=0.9,fa;q=0.8', 'fa', 'fa'), array('en-US,en;q=0.9', 'fa', 'en'), array('fa', 'en', 'fa'), array('de-DE,de;q=0.9', 'fa', 'fa'), array('de-DE', 'en', 'en'), array('', 'fa', 'fa'), array('', 'en', 'en'),
	array('ar,fa;q=0.5', 'en', 'fa'), array('de,fa;q=0.5,en;q=0.3', 'en', 'en'), array('fa;q=0,en', 'fa', 'en'), array(str_repeat('x', 5000), 'fa', 'fa'), array("fa'\"<b>", 'en', 'fa')) as $c) { $g[] = gv_captcha_budget_lang($c[0], $c[1]) === $c[2]; }
ok('the site\'s language when the browser names it at all or names neither, else the one it names', !in_array(false, $g, true), json_encode($g));
foreach (array(array('classic', array(), array('dir' => 'rtl', 'lang' => 'fa'), 'fa'), array('classic', array(), array('dir' => 'ltr', 'lang' => 'en'), 'en'), array('strong', array('mode' => 'strong'), array('sc_dir' => 'rtl'), 'fa'), array('strong', array('mode' => 'strong'), array('sc_dir' => 'ltr'), 'en')) as $c) {
	budget(1, $c[1], array('strings' => $c[2])); $r = tabs(3, '5.21.3.1', IPHONE, array('Accept-Language' => null)); $e = req('/shop/x', '5.21.3.1', IPHONE, array('Accept-Language' => 'en-GB')); $f = req('/shop/x', '5.21.3.1', IPHONE);
	$is = function ($r, $l) { return is_wait($r) && strpos($r['b'], '<html lang="' . $l . '" dir="' . ($l === 'fa' ? 'rtl' : 'ltr') . '">') !== false && (strpos($r['b'], 'Too many attempts') !== false) === ($l === 'en'); };
	ok("$c[0], a site in $c[3]: no language named, English, Persian", $is($r, $c[3]) && $is($e, 'en') && $is($f, 'fa'), why($r) . why($e) . why($f));
}

head('The support message');
foreach ($MODES as $m => $cap) {
	budget(2, $cap, array('strings' => array('sc_help' => HELP))); $r = req('/shop/x', '5.21.4.1', IPHONE); $w = tabs(3, '5.21.4.1');
	ok("$m: on the CAPTCHA page and on the page over the budget, once, as text", $r['st'] === 503 && substr_count($r['b'], HELP_HTML) === 1 && strpos($r['b'], HELP) === false && is_wait($w) && substr_count($w['b'], HELP_HTML) === 1 && strpos($w['b'], HELP) === false, why($r) . why($w));
	budget(2, $cap); $r = req('/shop/x', '5.21.4.2', IPHONE); $w = tabs(3, '5.21.4.2');
	ok('...not set: nothing in its place', strpos($r['b'], 'class="hint" style="display:block"') === false && strpos($r['b'], 'dir="auto"') === false && strpos($w['b'], 'dir="auto"') === false && is_wait($w), why($w));
}
foreach (array('turnstile', 'recaptcha', 'arcaptcha', 'text', 'classic') as $t) {
	budget(100, array('on_' . $t => true, 'on_shapes' => true) + (gv_ct_is_ext($t) ? array('default' => $t) : ($t === 'text' ? array('mode' => 'strong', 'type' => 'text') : array())), array('strings' => array('sc_help' => HELP))); $r = req('/shop/x', '5.21.4.3', IPHONE);
	ok("several types, $t: the page has it", $r['st'] === 503 && ($r['row']['cty'] ?? '') === $t && substr_count($r['b'], HELP_HTML) === 1, why($r));
}
$h = gv_ct_later_page(gv_ct_strings(array('sc_help' => HELP))); ok('"try again later" has it', substr_count($h, HELP_HTML) === 1);
$t = gv_al_strings(array()); $w = gv_al_page_html($t, 'wait', 125, HELP); $s = gv_al_page_html($t, 'stop', 0, HELP); $t['al_contact'] = HELP; $d = gv_al_page_html($t, 'wait', 125, HELP);
ok('the reading allowance: many tabs waiting for one CAPTCHA has it and the time left, not twice when both texts are the same; the end of the day keeps its own', substr_count($w, HELP_HTML) === 1 && strpos($w, fa(3) . ' دقیقه') !== false && substr_count($d, HELP_HTML) === 1 && strpos($s, HELP_HTML) === false);

$t = 'gv_captcha_help_text';
ok('a telephone number in groups keeps its order in a Persian sentence, with Latin and Persian digits; nothing else changes', $t('تلفن: 021-1234 5678، ساعت 9 تا 17') === 'تلفن: <bdi dir="ltr">021-1234 5678</bdi>، ساعت 9 تا 17' && $t('+98 (21) ' . fa('1234')) === '<bdi dir="ltr">+98 (21) ' . fa('1234') . '</bdi>'
	&& $t('a<b>1') === 'a&lt;b&gt;1' && $t('') === '' && $t("\xff 1-2") === htmlspecialchars("\xff 1-2", ENT_QUOTES, 'UTF-8'), $t('تلفن: 021-1234 5678، ساعت 9 تا 17'));

head('Without Redis');
budget(1, array(), array('redis' => array('port' => $PORT + 16), 'strings' => array('sc_help' => HELP))); $st = array(); for ($i = 0; $i < 4; $i++) { $r = req('/shop/x', '5.21.5.1', IPHONE); $st[] = $r['st']; }
ok('the budget cannot be read: the CAPTCHA page every time, as before, with the support message', $st === array(503, 503, 503, 503) && ($r['row']['cap'] ?? '') === 'show' && in_array('CAPT_DEGRADED', $r['row']['rs'], true) && substr_count($r['b'], HELP_HTML) === 1, implode(',', $st) . why($r));
sleep(2);

if ($PREV !== '') {
	head('Update and rollback');
	budget(2, array(), array('strings' => array('sc_help' => HELP))); tabs(3, '5.21.6.1', IPHONE, array(), '/shop/x', $PORT + 2); $n = req('/shop/x', '5.21.6.1', IPHONE); $o = req('/shop/x', '5.21.6.1', IPHONE, array(), 'GET', $PORT + 2);
	ok('update: the counters of the previous release count on, and its config is enough; rollback: its short text is back', is_wait($n) && strpos($n['b'], HELP_HTML) !== false && $o['st'] === 429 && $o['b'] === SHORT && $c0(mask(implode('', $o['l']))) === $c0(mask(implode('', $n['l']))), why($n) . why($o));
}
foreach ((array)glob($WORK . '/php-*.log') as $f) { $l = (string)file_get_contents($f); ok('no PHP warning or error (' . basename($f) . ')', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $l), substr($l, -600)); }
$l = (string)@file_get_contents($WORK . '/logs/guard-errors.log');
ok('nothing but the missing Redis in the guard\'s error log', !preg_match('/guard_exception|_warn/', $l), substr($l, -500));

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS ? 1 : 0);
