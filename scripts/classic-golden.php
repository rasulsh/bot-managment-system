<?php
// Golden test of the CLASSIC CAPTCHA mode (captcha.mode, 2026.12.29): the guard's answers must be the ones of 2026.12.28.
//
//   bash scripts/classic-golden.sh             # compare this tree with scripts/fixtures/classic-2026.12.28.json
//   bash scripts/classic-golden.sh --record    # write the fixture (only ever from a 2026.12.28 tree)
//
// A fixed list of requests goes through the real request flow (PHP's built-in server + scripts/dev-router.php, a private
// Redis). For every request it keeps: the status, the response headers, the cookies, the page, the log row, the Redis
// commands the request sent and the keys it left behind. Everything that is random or a clock value (nonces, tokens,
// device ids, image bytes, dates, durations) is replaced by a placeholder that keeps its shape and its stated values.
// Run through classic-golden.sh, which makes the tree copy and starts Redis.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:', 'fixture:', 'record'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6397);
$PORT = (int)($opt['http-port'] ?? 8147);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-golden'), '/');
$FIXTURE = (string)($opt['fixture'] ?? __DIR__ . '/fixtures/classic-2026.12.28.json');
$RECORD = isset($opt['record']);

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';

const SECRET = 'classic-golden-secret';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const UA2 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

@mkdir($WORK . '/logs', 0777, true);
@mkdir($WORK . '/geo', 0777, true);

// ------------------------------------------------------------------ servers (scripts/lib-flowtest.php) and config

require __DIR__ . '/lib-flowtest.php';

function write_config(array $over = array()) {
	global $ROOT, $WORK, $RPORT;
	$c = array(
		'secret' => SECRET,
		'redis' => array('host' => '127.0.0.1', 'port' => $RPORT, 'timeout' => 0.5),
		'log_dir' => $WORK . '/logs',
		'holdout_pct' => 0,
		'capture_outcomes' => false,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true),
		'cdn_ranges' => array('127.0.0.1/32'),
		'challenge' => array('pow_bits' => 8, 'bind_ip' => true),
		'limits' => array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000,
			'device_day' => 100000, 'mint' => 100000, 'preview' => 20, 'bot' => 600, 'bot_unverified' => 300),
		'known_bots' => array('googlebot'),
		'preview_bots' => array('telegrambot'),
		'exempt_paths' => array('/exempt-me', '/callback'),
		'exempt_params' => array('route' => array('payment/')),
		'honeypot_path' => '/old-archive',
		'captcha' => array(),
	);
	foreach ($over as $k => $v) {
		$c[$k] = (is_array($v) && isset($c[$k]) && is_array($c[$k])) ? array_merge($c[$k], $v) : $v;
	}
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn "
		. var_export($c, true) . ";\n");
}

function normalize($s) {
	$s = preg_replace('/\b\d{10}\.[0-9a-f]{16}\.(\d+)\.(\d+)\.[0-9a-f]{16}\.[0-9a-f]{64}\b/', '<CNONCE bits=$1 time=$2>', $s);
	$s = preg_replace('/\b\d{10}\.[0-9a-f]{16}\.(\d+)\.[0-9a-f]{64}\b/', '<NONCE bits=$1>', $s);
	$s = preg_replace('/\b[0-9a-f]{24}\.\d{10}((?:\.[a-z])?)\.[0-9a-f]{64}\b/', '<TOKEN$1>', $s);
	$s = preg_replace('/\b\d{10}\.[0-9a-f]{64}\b/', '<SIGNED-TIME>', $s);
	$s = preg_replace_callback('/data:image\/png;base64,([A-Za-z0-9+\/=]+)/', function ($m) {
		$d = @getimagesizefromstring(base64_decode($m[1]));
		return $d ? "data:<PNG {$d[0]}x{$d[1]}>" : 'data:<NOT A PNG>';
	}, $s);
	$s = preg_replace('/expires=[A-Za-z]{3}, [^;]+GMT/', 'expires=<DATE>', $s);
	$s = preg_replace_callback('/Max-Age=(\d+)/i', function ($m) { return 'Max-Age=' . ((int)$m[1] === 0 ? 0 : (int)(ceil($m[1] / 10) * 10)); }, $s);
	return $s;
}

$PAGES = array();                                    // sha of a normalized page -> the page (each stored once)
function page_ref($body) {
	global $PAGES;
	$n = normalize($body);
	$sha = substr(hash('sha256', $n), 0, 20);
	$PAGES[$sha] = $n;
	return $sha;
}

function log_rows() {
	global $WORK;
	$out = array();
	foreach (glob($WORK . '/logs/*.jsonl') as $f) {
		foreach (file($f, FILE_IGNORE_NEW_LINES) as $line) {
			$r = json_decode($line, true);
			if (is_array($r) && !(isset($r['o']) && $r['o'] === 1)) { $out[] = $r; }
		}
		unlink($f);
	}
	foreach ($out as &$r) {
		unset($r['ts'], $r['rid'], $r['ms']);
		// 2026.12.39: every CAPTCHA row names its type. The only change to a log row; the response, the cookies and the Redis commands are compared as always.
		if (isset($r['cty'])) { if ($r['cty'] !== 'classic') { $r['cty'] = 'WRONG'; } else { unset($r['cty']); } }
		if (!empty($r['dev'])) { $r['dev'] = '<DEV>'; }
		if (isset($r['ct'])) { $r['ct'] = '<SECONDS>'; }
	}
	unset($r);
	return $out;
}

function redis_commands() {
	$out = array();
	foreach (explode("\n", (string)redis_cmd(array('INFO', 'commandstats'))) as $l) {
		if (preg_match('/^cmdstat_([a-z|_]+):calls=(\d+)/', trim($l), $m) && !in_array($m[1], array('info', 'config|resetstat', 'config', 'keys', 'mget', 'ping'), true)) {
			$out[$m[1]] = (int)$m[2];
		}
	}
	ksort($out);
	return $out;
}

function redis_keys() {
	$keys = redis_cmd(array('KEYS', '*'));
	$out = array();
	foreach ((array)$keys as $k) {
		$n = preg_replace('/(:(?:rd|rdh|rdd|rep|ml|clf|allow|deny|chal|hpd):)[0-9a-f]{24}$/', '$1<DEV>', $k);
		$n = preg_replace('/(:(?:nonce|ca):)[0-9a-f]{16}$/', '$1<NONCE>', $n);
		$v = redis_cmd(array('GET', $k));
		$out[] = $n . '=' . $v;
	}
	sort($out);
	return $out;
}

// The versions that decide the bytes of a picture. PHP does not report the FreeType or libpng version, so it is read from the name
// of the library the process has loaded (FreeType 2.13.2 is libfreetype.so.6.20.1), from /proc/self/maps. A GD that is part of PHP
// ("bundled") changes with PHP, so then the PHP version counts too. '' in an entry means "cannot tell": never compare then.
function image_build() {
	$gd = function_exists('gd_info') ? gd_info() : array();
	$maps = (string)@file_get_contents('/proc/self/maps');
	$so = function ($lib) use ($maps) { return preg_match('/\/lib' . $lib . '\.so\.([0-9]+(?:\.[0-9]+)+)/', $maps, $m) ? $m[1] : ''; };
	$out = 'gd ' . ($gd['GD Version'] ?? '') . ', freetype lib ' . $so('freetype') . ', libpng lib ' . $so('png16');
	if (stripos((string)($gd['GD Version'] ?? ''), 'bundled') !== false) { $out .= ', php ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION; }
	return $out;
}
function same_build($a, $b) { return $a === $b && !preg_match('/(^gd |lib )(,|$)/', $b); }

$RESULTS = array();
// One step: the request, then everything it produced. $keys: also list every Redis key and value afterwards.
function step($name, $port, $method, $path, array $headers, $keys = false) {
	global $RESULTS;
	redis_cmd(array('CONFIG', 'RESETSTAT'));
	list($status, $h, $body) = http($port, $method, $path, $headers);
	$cmds = redis_commands();
	$hdr = array();
	$cookies = array();
	foreach ($h as $pair) {
		list($k, $v) = $pair;
		if (in_array($k, array('date', 'connection', 'host', 'x-powered-by', 'content-length'), true)) { continue; }
		if ($k === 'set-cookie') { $cookies[] = normalize($v); }
		else { $hdr[] = "$k: " . normalize($v); }
	}
	$row = array('status' => $status, 'headers' => $hdr, 'cookies' => $cookies, 'page' => page_ref($body), 'log' => log_rows(), 'redis' => $cmds);
	if ($keys) { $row['keys'] = redis_keys(); }
	if (isset($RESULTS[$name])) { fwrite(STDERR, "golden: duplicate step $name\n"); exit(2); }
	$RESULTS[$name] = $row;
	return array($status, $h, $body);
}

function hdrs($ip, $extra = array(), $ua = UA, $accept = HTML) {
	$h = array('User-Agent' => $ua, 'Accept' => $accept, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	foreach ($extra as $k => $v) {
		if ($v === null) { unset($h[$k]); } else { $h[$k] = $v; }
	}
	return $h;
}

function set_cookie_of(array $resp, $name) {
	foreach ($resp[1] as $pair) {
		if ($pair[0] === 'set-cookie' && strpos($pair[1], $name . '=') === 0) { return explode(';', substr($pair[1], strlen($name) + 1))[0]; }
	}
	return '';
}
function nonce_of($body, $parts) {
	$re = $parts === 6 ? '/\b\d{10}\.[0-9a-f]{16}\.\d+\.\d+\.[0-9a-f]{16}\.[0-9a-f]{64}\b/' : '/\b\d{10}\.[0-9a-f]{16}\.\d+\.[0-9a-f]{64}\b/';
	return preg_match($re, $body, $m) ? $m[0] : '';
}
function pow_of($subject, $bits) {
	for ($c = 0; ; $c++) { if (gv_pow_ok($subject, (string)$c, $bits)) { return (string)$c; } }
}
// The typed answer of a CAPTCHA nonce, by brute force over the digits (the level used here has 5).
function answer_of($nonce, $len = 5) {
	for ($i = 0; $i < (int)pow(10, $len); $i++) {
		$a = str_pad((string)$i, $len, '0', STR_PAD_LEFT);
		if (gv_captcha_answer_ok($nonce, SECRET, $a)) { return $a; }
	}
	return '';
}
function solve_headers($nonce, $answer, $signals = 'w0.h0.m0.l0.c0.p0.g0.s0.n0.t4200.i1') {
	$x = explode('.', $nonce);
	$bits = (int)$x[2];
	$subject = $bits >= 20 ? $nonce . ':' . rawurlencode($answer) : $nonce;
	$h = array('X-GV' => $nonce, 'X-GV-A' => rawurlencode($answer), 'X-GV-S' => $signals);
	if ($bits > 0) { $h['X-GV-P'] = pow_of($subject, $bits); }
	return $h;
}

// ------------------------------------------------------------------ the scenarios

function scenarios($PORT) {
	global $WORK;
	// --- phase 1: defaults, a captcha rule, a block rule, a check rule
	write_config();
	write_rules();
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.10';
	$r = step('no token, page', $PORT, 'GET', '/', hdrs($ip), true);
	$pow = nonce_of($r[2], 4);
	step('no token, XHR', $PORT, 'GET', '/', hdrs($ip, array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('no token, JSON', $PORT, 'GET', '/', hdrs($ip, array(), UA, 'application/json'));
	step('no token, HEAD', $PORT, 'HEAD', '/', hdrs($ip));
	$r = step('proof of work answer', $PORT, 'POST', '/', hdrs($ip, array('X-GV' => $pow, 'X-GV-P' => pow_of($pow, 8), 'X-GV-S' => 'w0.h0.t300')), true);
	$p = set_cookie_of($r, '_gv');
	$ck = array('Cookie' => '_gv=' . $p);
	step('p token, page', $PORT, 'GET', '/', hdrs($ip, $ck), true);
	step('p token, XHR', $PORT, 'GET', '/', hdrs($ip, $ck + array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('proof of work replayed', $PORT, 'POST', '/', hdrs($ip, array('X-GV' => $pow, 'X-GV-P' => pow_of($pow, 8))));

	// captcha rule: the CAPTCHA for an HTML navigation; in classic mode anything else with a token passes
	step('captcha rule, no token, page', $PORT, 'GET', '/shop/a', hdrs($ip), true);
	step('captcha rule, no token, XHR', $PORT, 'GET', '/shop/a', hdrs($ip, array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('captcha rule, no token, JSON', $PORT, 'GET', '/shop/a', hdrs($ip, array(), UA, 'application/json'));
	$r = step('captcha rule, p token, page', $PORT, 'GET', '/shop/a', hdrs($ip, $ck), true);
	$cn = nonce_of($r[2], 6);
	step('captcha rule, p token, XHR', $PORT, 'GET', '/shop/a', hdrs($ip, $ck + array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'), true);
	step('captcha rule, p token, JSON', $PORT, 'GET', '/shop/a', hdrs($ip, $ck, UA, 'application/json'));
	step('captcha rule, p token, HEAD', $PORT, 'HEAD', '/shop/a', hdrs($ip, $ck));
	step('captcha rule, p token, POST', $PORT, 'POST', '/shop/a', hdrs($ip, $ck));
	step('captcha rule, p token, OPTIONS', $PORT, 'OPTIONS', '/shop/a', hdrs($ip, $ck));

	$answer = answer_of($cn);
	$wrong = $answer === '00000' ? '11111' : '00000';
	step('CAPTCHA wrong answer', $PORT, 'POST', '/shop/a', hdrs($ip, $ck + solve_headers($cn, $wrong)), true);
	step('CAPTCHA other User-Agent', $PORT, 'POST', '/shop/a', hdrs($ip, $ck + solve_headers($cn, $answer), UA2));
	step('CAPTCHA other address', $PORT, 'POST', '/shop/a', hdrs('203.0.113.11', $ck + solve_headers($cn, $answer)));
	step('CAPTCHA without proof of work', $PORT, 'POST', '/shop/a', hdrs($ip, $ck + array('X-GV' => $cn, 'X-GV-A' => $answer, 'X-GV-P' => 'x')));
	// an automated browser with the right answer: classic mode only records the score
	$r = step('CAPTCHA right answer, webdriver signals', $PORT, 'POST', '/shop/a',
		hdrs($ip, $ck + solve_headers($cn, $answer, 'w1.h1.m1.l1.c1.p1.g1.s1.n1.t3.i0')), true);
	$c = set_cookie_of($r, '_gv');
	$ckc = array('Cookie' => '_gv=' . $c);
	step('CAPTCHA answer replayed', $PORT, 'POST', '/shop/a', hdrs($ip, $ck + solve_headers($cn, $answer)));
	step('c token, captcha rule, page', $PORT, 'GET', '/shop/a', hdrs($ip, $ckc), true);
	step('c token, captcha rule, XHR', $PORT, 'GET', '/shop/a', hdrs($ip, $ckc + array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('c token, other network', $PORT, 'GET', '/shop/a', hdrs('198.51.100.7', $ckc));
	step('c token, other User-Agent', $PORT, 'GET', '/shop/a', hdrs($ip, $ckc, UA2));
	step('forged token', $PORT, 'GET', '/shop/a', hdrs($ip, array('Cookie' => '_gv=' . str_repeat('a', 24) . '.' . time() . '.c.' . str_repeat('b', 64))));
	step('expired CAPTCHA nonce', $PORT, 'POST', '/shop/a', hdrs($ip, array('X-GV' => '1000000000.0123456789abcdef.8.150.0123456789abcdef.' . str_repeat('c', 64), 'X-GV-A' => '1')));

	// attempts at one image
	$r = step('second image', $PORT, 'GET', '/shop/b', hdrs('203.0.113.12'));
	$cn2 = nonce_of($r[2], 6);
	$a2 = answer_of($cn2);
	$w2 = $a2 === '00000' ? '11111' : '00000';
	for ($i = 1; $i <= 3; $i++) { step("attempt $i", $PORT, 'POST', '/shop/b', hdrs('203.0.113.12', solve_headers($cn2, $w2))); }
	step('attempt 4, right', $PORT, 'POST', '/shop/b', hdrs('203.0.113.12', solve_headers($cn2, $a2)), true);

	// everything else that never sees a CAPTCHA
	step('exempt path', $PORT, 'GET', '/callback/bank', hdrs($ip, array(), 'curl/8', '*/*'));
	step('exempt parameter', $PORT, 'GET', '/index.php?route=payment/x/callback', hdrs($ip, array(), 'curl/8', '*/*'));
	step('payment POST', $PORT, 'POST', '/index.php?route=payment/x/callback', hdrs($ip, array(), 'curl/8', '*/*'));
	step('crawler on a captcha rule', $PORT, 'GET', '/shop/a', hdrs('66.249.66.1', array(), 'Mozilla/5.0 (compatible; Googlebot/2.1)'));
	step('link preview on a captcha rule', $PORT, 'GET', '/shop/a', hdrs($ip, array(), 'TelegramBot (like TwitterBot)'));
	step('link preview', $PORT, 'GET', '/', hdrs($ip, array(), 'TelegramBot (like TwitterBot)'));
	step('block rule', $PORT, 'GET', '/blocked', hdrs($ip, $ck));
	step('check rule, no token', $PORT, 'GET', '/check', hdrs($ip));
	step('check rule, p token', $PORT, 'GET', '/check', hdrs($ip, $ck));
	step('honeypot', $PORT, 'GET', '/old-archive', hdrs('203.0.113.13'));

	// temporary override: CAPTCHA for this address
	redis_cmd(array('SET', gv_key('chal:203.0.113.14'), 'c', 'EX', '600'));
	$r = step('override captcha, page', $PORT, 'GET', '/', hdrs('203.0.113.14'), true);
	step('override captcha, p token XHR', $PORT, 'GET', '/', hdrs('203.0.113.14', array('Cookie' => '_gv=' . gv_tok_make(SECRET), 'X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('override captcha, p token page', $PORT, 'GET', '/', hdrs('203.0.113.14', array('Cookie' => '_gv=' . gv_tok_make(SECRET))));

	// per-address CAPTCHA budget
	for ($i = 1; $i <= 12; $i++) { step("budget image $i", $PORT, 'GET', '/shop/c', hdrs('203.0.113.15'), $i === 12); }

	// --- phase 2: escalation, score CAPTCHA, ignored checks, device budget (all classic)
	write_config(array('captcha' => array('escalate_score' => 40, 'score' => 30, 'score_mode' => 'enforce', 'device_budget' => true, 'level' => 3),
		'challenge' => array('ignored_max' => 2), 'limits' => array('device_hour' => 3)));
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.20';
	$r = step('escalation: page', $PORT, 'GET', '/', hdrs($ip));
	$pow = nonce_of($r[2], 4);
	$r = step('escalation: headless proof of work', $PORT, 'POST', '/', hdrs($ip, array('X-GV' => $pow, 'X-GV-P' => pow_of($pow, 8), 'X-GV-S' => 'w1.h0.t300')), true);
	$flag = set_cookie_of($r, '_gvc');
	step('escalation: next page', $PORT, 'GET', '/', hdrs($ip, array('Cookie' => '_gvc=' . $flag)), true);
	step('escalation: XHR', $PORT, 'GET', '/', hdrs($ip, array('Cookie' => '_gvc=' . $flag, 'X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('score CAPTCHA page', $PORT, 'GET', '/', hdrs('203.0.113.21', array('Accept-Language' => null), 'python-requests/2.31'), true);
	step('score CAPTCHA XHR', $PORT, 'GET', '/', hdrs('203.0.113.21', array('Accept-Language' => null), 'python-requests/2.31', '*/*'));
	for ($i = 1; $i <= 4; $i++) { step("ignored check $i", $PORT, 'GET', '/', hdrs('203.0.113.22'), $i === 4); }
	step('ignored check, XHR', $PORT, 'GET', '/', hdrs('203.0.113.22', array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	$tk = array('Cookie' => '_gv=' . gv_tok_make(SECRET));
	for ($i = 1; $i <= 5; $i++) { step("device budget $i", $PORT, 'GET', '/', hdrs('203.0.113.23', $tk), $i === 5); }
	step('device budget, XHR', $PORT, 'GET', '/', hdrs('203.0.113.23', $tk + array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	$r = step('level 3 image', $PORT, 'GET', '/shop/a', hdrs('203.0.113.24'));
	$cn = nonce_of($r[2], 6);
	step('level 3 right answer', $PORT, 'POST', '/shop/a', hdrs('203.0.113.24', solve_headers($cn, answer_of($cn))), true);

	// --- phase 3: monitor mode, and captcha.mode "classic" written out with every strong-mode setting beside it
	write_config(array('enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false),
		'captcha' => array('mode' => 'classic', 'type' => 'shapes', 'pass_ttl' => 60, 'pass_pages' => 1, 'reject_score' => 1, 'reject_mode' => 'enforce',
			'pow_bits' => 24, 'group_solves' => 1, 'escalate_score' => 40)));
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.30';
	step('monitor: no token', $PORT, 'GET', '/', hdrs($ip));
	$r = step('monitor, classic written out: captcha rule', $PORT, 'GET', '/shop/a', hdrs($ip), true);
	$cn = nonce_of($r[2], 6);
	$r = step('classic written out: right answer', $PORT, 'POST', '/shop/a', hdrs($ip, solve_headers($cn, answer_of($cn), 'w1.h1.t3.i0')), true);
	$ckc = array('Cookie' => '_gv=' . set_cookie_of($r, '_gv'));
	for ($i = 1; $i <= 3; $i++) { step("classic written out: c token page $i", $PORT, 'GET', '/shop/a', hdrs($ip, $ckc), $i === 3); }
	step('classic written out: c token, other network', $PORT, 'GET', '/shop/a', hdrs('198.51.100.9', $ckc));
	step('classic written out: p token XHR', $PORT, 'GET', '/shop/a', hdrs($ip, array('Cookie' => '_gv=' . gv_tok_make(SECRET), 'X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
}

// --- phase 4 and 5 need other server environments: Redis unreachable, GD missing
function scenarios_degraded($port) {
	write_config(array('redis' => array('host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1)));
	$ip = '203.0.113.40';
	$r = step('Redis down: captcha rule', $port, 'GET', '/shop/a', hdrs($ip));
	step('Redis down: p token XHR', $port, 'GET', '/shop/a', hdrs($ip, array('Cookie' => '_gv=' . gv_tok_make(SECRET), 'X-Requested-With' => 'XMLHttpRequest'), UA, '*/*'));
	step('Redis down: c token page', $port, 'GET', '/shop/a', hdrs($ip, array('Cookie' => '_gv=' . gv_tok_make(SECRET, '', 'c'))));
}
function scenarios_nogd($port) {
	write_config();
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.41';
	step('GD missing: captcha rule', $port, 'GET', '/shop/a', hdrs($ip), true);
	step('GD missing: p token page', $port, 'GET', '/shop/a', hdrs($ip, array('Cookie' => '_gv=' . gv_tok_make(SECRET))), true);
}

write_config();
write_rules();
start_server($PORT, array());
scenarios($PORT);
scenarios_degraded($PORT);
start_server($PORT + 1, array('GV_CAPTCHA_NO_GD' => '1'));
scenarios_nogd($PORT + 1);

// The image itself, drawn with a fixed seed. The bytes depend on the GD / FreeType / libpng build, so their versions are recorded
// with them and the bytes are compared only on the same versions; every other check runs everywhere.
$images = array();
for ($lv = 1; $lv <= 5; $lv++) {
	$params = gv_captcha_params(array('captcha' => array('level' => $lv)));
	$png = gv_captcha_image(substr('3467934', 0, $params['length']), $params, 1000 + $lv);
	$images["level $lv"] = hash('sha256', (string)$png);
}
$build = image_build();

$errors = array();
foreach (glob($WORK . '/logs/guard-errors.log') as $f) {
	foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) { $errors[] = preg_replace('/^\S+ /', '', $l); }
}
$errors = array_values(array_unique($errors));
$phplog = '';
foreach (glob($WORK . '/php-*.log') as $f) { $phplog .= file_get_contents($f); }
if (preg_match('/(PHP )?(Warning|Notice|Deprecated|Fatal error):/', $phplog, $m)) {
	fwrite(STDERR, "golden: PHP printed a warning:\n" . substr($phplog, 0, 4000));
	exit(1);
}

// The steps that matter did reach what they are named for: a fixture that silently skipped the CAPTCHA would prove nothing.
$expect = array('captcha rule, no token, page' => array(503, 'show'), 'captcha rule, p token, page' => array(503, 'show'),
	'captcha rule, p token, XHR' => array(200, null), 'CAPTCHA wrong answer' => array(422, 'wrong'), 'CAPTCHA right answer, webdriver signals' => array(204, 'ok'),
	'c token, captcha rule, page' => array(200, null), 'attempt 3' => array(403, 'fail'), 'override captcha, page' => array(503, 'show'),
	'budget image 12' => array(429, null), 'escalation: headless proof of work' => array(202, 'esc'), 'escalation: next page' => array(503, 'show'),
	'score CAPTCHA page' => array(503, 'show'), 'ignored check 4' => array(503, 'show'), 'level 3 right answer' => array(204, 'ok'),
	'classic written out: right answer' => array(204, 'ok'), 'Redis down: captcha rule' => array(503, 'show'), 'GD missing: captcha rule' => array(503, null));
foreach ($expect as $name => $x) {
	$g = $RESULTS[$name] ?? null;
	$cap = $g['log'][0]['cap'] ?? null;
	if ($g === null || $g['status'] !== $x[0] || ($x[1] !== null && $cap !== $x[1])) {
		fwrite(STDERR, "golden: step '$name' did not do what it is for (status " . ($g['status'] ?? '-') . ", cap " . var_export($cap, true) . ")\n");
		if (!$RECORD) { echo "FAIL  $name: status " . ($g['status'] ?? '-') . "\n"; }
		exit(1);
	}
}

ksort($PAGES);
$got = array('build' => $build, 'images' => $images, 'guard_errors' => $errors, 'steps' => $RESULTS, 'pages' => $PAGES);
if ($RECORD) {
	@mkdir(dirname($FIXTURE), 0777, true);
	file_put_contents($FIXTURE, json_encode($got, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
	echo 'golden: recorded ', count($RESULTS), ' steps, ', count($PAGES), " pages -> $FIXTURE\n";
	exit(0);
}
$want = json_decode((string)@file_get_contents($FIXTURE), true);
if (!is_array($want)) { fwrite(STDERR, "golden: cannot read $FIXTURE\n"); exit(2); }

$fail = 0;
foreach ($want['steps'] as $name => $w) {
	$g = $RESULTS[$name] ?? null;
	if ($g === null) { echo "FAIL  $name: the step did not run\n"; $fail++; continue; }
	$diff = array();
	foreach ($w as $k => $v) {
		if ($k === 'page') {
			if ($g['page'] !== $v) {
				$a = explode("\n", $want['pages'][$v] ?? '');
				$b = explode("\n", $PAGES[$g['page']] ?? '');
				$i = 0;
				while ($i < max(count($a), count($b)) && ($a[$i] ?? null) === ($b[$i] ?? null)) { $i++; }
				$diff[] = 'page differs at line ' . ($i + 1) . ":\n      was: " . substr((string)($a[$i] ?? '<end>'), 0, 200)
					. "\n      now: " . substr((string)($b[$i] ?? '<end>'), 0, 200);
			}
			continue;
		}
		if (($g[$k] ?? null) !== $v) { $diff[] = "$k\n      was: " . json_encode($v, JSON_UNESCAPED_SLASHES) . "\n      now: " . json_encode($g[$k] ?? null, JSON_UNESCAPED_SLASHES); }
	}
	// 2026.12.46: a page view over the CAPTCHA budget gets a small page with the time left in place of the bare text (scripts/captcha-help-test.sh
	// looks at the page itself). Only the headers and the page may differ here, and one read (PTTL) in the same round trip, and only like that: the status and the log row are the ones of 2026.12.28.
	if (preg_match('/^budget image (11|12)$/D', $name) && $g['status'] === 429 && count($diff) === 3 && ($g['redis']['pttl'] ?? 0) === 1 && array_diff_key($g['redis'], array('pttl' => 1)) === $w['redis'] && strncmp($diff[0], "headers\n", 8) === 0 && preg_match('/"retry-after: (\d+)","content-type: text\/html; charset=utf-8"/', (string)json_encode($g['headers'], JSON_UNESCAPED_SLASHES), $ra)
		&& (int)$ra[1] > 800 && (int)$ra[1] <= 900 && strncmp((string)$PAGES[$g['page']], '<!doctype html>', 15) === 0) { $diff = array(); }
	if ($diff) { echo "FAIL  $name\n    " . implode("\n    ", $diff) . "\n"; $fail++; }
	else { echo "PASS  $name (status {$g['status']}" . (isset($g['log'][0]['act']) ? ', act ' . $g['log'][0]['act'] : '') . ")\n"; }
}
foreach (array_diff_key($RESULTS, $want['steps']) as $name => $x) { echo "FAIL  $name: not in the fixture\n"; $fail++; }
$same = same_build($want['build'], $build);
if ($same) {
	if ($want['images'] === $images) { echo "PASS  the image of every level, byte for byte\n"; }
	else { echo "FAIL  the CAPTCHA image of a level differs\n"; $fail++; }
} else {
	echo "SKIPPED-PART: image byte comparison skipped: the fixture was recorded with {$want['build']}, this is $build\n";
}
if ($want['guard_errors'] !== $errors) { echo "FAIL  guard-errors.log\n      was: " . json_encode($want['guard_errors']) . "\n      now: " . json_encode($errors) . "\n"; $fail++; }
echo "\n" . count($want['steps']) . ' steps, ' . $fail . " failed" . ($same ? '' : ' (image byte comparison skipped: other or unknown GD / FreeType build)') . "\n";
exit($fail ? 1 : 0);
