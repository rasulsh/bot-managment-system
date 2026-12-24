<?php
// The strong CAPTCHA mode (captcha.mode = strong, 2026.12.29) through the real request flow: PHP's built-in server +
// scripts/dev-router.php and a private Redis. Run through strong-test.sh. The test knows the secret, so it can "read" a puzzle
// the way no visitor's browser can: from the nonce id.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6407);
$PORT = (int)($opt['http-port'] ?? 8157);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-strong'), '/');

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';
require $ROOT . '/guard/strong.php';
require $ROOT . '/guard/shapes.php';
require __DIR__ . '/geo-fixture.php';

const SECRET = 'strong-test-secret';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const UA2 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
const GOOD = 'w0.h0.m0.l0.c0.p0.g0.s0.n0.t4200.i1.e0.k0.f600';

@mkdir($WORK . '/logs', 0777, true);
@mkdir($WORK . '/geo', 0777, true);

require __DIR__ . '/lib-flowtest.php';

function write_config(array $captcha = array(), array $over = array()) {
	global $WORK, $RPORT;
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
		'exempt_paths' => array('/exempt-me', '/shop/callback'),
		'exempt_params' => array('route' => array('payment/')),
		'exempt_params_paths' => array('/shop/a'),
		'honeypot_path' => '/old-archive',
		'captcha' => $captcha + array('mode' => 'strong', 'pow_bits' => 8, 'ip_budget' => 1000, 'group_solves' => 0),
	);
	foreach ($over as $k => $v) {
		$c[$k] = (is_array($v) && isset($c[$k]) && is_array($c[$k])) ? array_merge($c[$k], $v) : $v;
	}
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn "
		. var_export($c, true) . ";\n");
}

// ------------------------------------------------------------------ requests

$FAILS = 0;
$COUNT = 0;
function ok($name, $cond, $detail = '') {
	global $FAILS, $COUNT;
	$COUNT++;
	if (!$cond) { $FAILS++; }
	echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n";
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
	return $out;
}

// One request. Returns array('status', 'headers', 'body', 'row' => its log row).
function req($method, $path, $ip, array $extra = array(), $ua = UA, $accept = HTML, $port = null) {
	global $PORT;
	$h = array('User-Agent' => $ua, 'Accept' => $accept, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	foreach ($extra as $k => $v) { $h[$k] = $v; }
	log_rows();
	list($status, $headers, $body) = http($port ?: $PORT, $method, $path, $h);
	$rows = log_rows();
	return array('status' => $status, 'headers' => $headers, 'body' => $body, 'row' => $rows ? $rows[count($rows) - 1] : array());
}
function xhr($path, $ip, array $extra = array(), $ua = UA) {
	return req('GET', $path, $ip, $extra + array('X-Requested-With' => 'XMLHttpRequest'), $ua, '*/*');
}
function cookie_of(array $r, $name) {
	foreach ($r['headers'] as $p) {
		if ($p[0] === 'set-cookie' && strpos($p[1], $name . '=') === 0) { return urldecode(explode(';', substr($p[1], strlen($name) + 1))[0]); }
	}
	return '';
}
function rs(array $r) { return isset($r['row']['rs']) ? implode(',', $r['row']['rs']) : ''; }
function has_rs(array $r, $code) { return in_array($code, $r['row']['rs'] ?? array(), true); }
function act(array $r) { return (string)($r['row']['act'] ?? ''); }
function is_puzzle(array $r) { return $r['status'] === 503 && preg_match("/var N = '(S\\.[st]\\.[0-9a-f.]+)'/", $r['body']) === 1; }
function nonce_of(array $r) { return preg_match("/var N = '(S\\.[st]\\.[0-9a-f.]+)'/", $r['body'], $m) ? $m[1] : ''; }
function bits_of($nonce) { $p = gv_strong_nonce_parse($nonce); return $p === false ? -1 : $p[3]; }
function targets_of($nonce) { $p = gv_strong_nonce_parse($nonce); return $p === false ? -1 : (int)$p[5]; }

// The right answer of a shape puzzle: the centres of the targets, in order.
function solve($nonce) {
	$p = gv_strong_nonce_parse($nonce);
	$l = gv_shapes_layout(SECRET, $p[2], (int)$p[5]);
	$out = array();
	foreach ($l['targets'] as $i) {
		$c = gv_shapes_center($l, $i);
		$out[] = (int)round($c[0]) . ',' . (int)round($c[1]);
	}
	return implode(';', $out);
}
function wrong_answer($nonce) {
	$a = explode(';', solve($nonce));
	return implode(';', array_reverse($a));
}
function pow_of($subject, $bits) {
	for ($c = 0; ; $c++) { if (gv_pow_ok($subject, (string)$c, $bits)) { return (string)$c; } }
}
function answer_headers($nonce, $answer, $signals = GOOD) {
	$bits = bits_of($nonce);
	$h = array('X-GV' => $nonce, 'X-GV-A' => $answer);
	if ($signals !== null) { $h['X-GV-S'] = $signals; }
	if ($bits > 0) { $h['X-GV-P'] = pow_of($bits >= GV_CAPTCHA_BOUND_BITS ? $nonce . ':' . $answer : $nonce, $bits); }
	return $h;
}

// A browser check solved: the Cookie header of a level-p token.
function pow_token($ip, $ua = UA) {
	$r = req('GET', '/', $ip, array(), $ua);
	if (!preg_match('/\b\d{10}\.[0-9a-f]{16}\.\d+\.[0-9a-f]{64}\b/', $r['body'], $m)) { return ''; }
	$bits = (int)explode('.', $m[0])[2];
	$r = req('POST', '/', $ip, array('X-GV' => $m[0], 'X-GV-P' => pow_of($m[0], $bits)), $ua);
	return cookie_of($r, '_gv');
}
function ck($token) { return array('Cookie' => '_gv=' . $token); }

// A CAPTCHA solved on /shop/a: the pass cookie ('' when it did not work).
function get_pass($ip, $ua = UA, array $extra = array(), $signals = GOOD) {
	$r = req('GET', '/shop/a', $ip, $extra, $ua);
	$n = nonce_of($r);
	if ($n === '') { return ''; }
	$r = req('POST', '/shop/a', $ip, $extra + answer_headers($n, solve($n), $signals), $ua);
	return cookie_of($r, '_gv');
}

// ------------------------------------------------------------------ the scenarios

function scenarios() {
	global $WORK, $PORT;
	write_config(array('pass_pages' => 100));
	write_rules();
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.10';

	// ---- serving and solving
	$p = pow_token($ip);
	ok('the browser check still gives a level-p token', substr_count($p, '.') === 2, $p);
	$r = req('GET', '/shop/a', $ip, ck($p));
	ok('captcha rule: a p token gets the puzzle page', is_puzzle($r) && ($r['row']['cap'] ?? '') === 'show', $r['status'] . ' ' . rs($r));
	$n = nonce_of($r);
	ok('the puzzle has 4 targets and 8 bits', targets_of($n) === 4 && bits_of($n) === 8, targets_of($n) . '/' . bits_of($n));
	$answer = solve($n);
	$leak = strpos($r['body'], $answer) !== false;
	foreach (gv_shapes_kinds() as $k) { if (strlen($k) > 4 && stripos($r['body'], '"' . $k . '"') !== false) { $leak = true; } }
	ok('the page holds nothing of the answer: no coordinates, no shape names, no alt text', !$leak && substr_count($r['body'], 'alt=""') === 2);
	ok('the page is Persian and right to left by default', strpos($r['body'], '<html lang="fa" dir="rtl">') !== false);
	$w = req('POST', '/shop/a', $ip, ck($p) + answer_headers($n, wrong_answer($n)));
	ok('a wrong answer: 422, no cookie', $w['status'] === 422 && cookie_of($w, '_gv') === '' && ($w['row']['cap'] ?? '') === 'wrong', (string)$w['status']);
	$w = req('POST', '/shop/a', $ip, ck($p) + answer_headers($n, $answer));
	ok('one attempt per picture: the right answer afterwards is refused', $w['status'] === 403 && cookie_of($w, '_gv') === '', (string)$w['status']);

	$r = req('GET', '/shop/a', $ip, ck($p));
	$n = nonce_of($r);
	$w = req('POST', '/shop/a', $ip, ck($p) + answer_headers($n, solve($n)), UA2);
	ok('the answer from another User-Agent is refused', $w['status'] === 403);
	$w = req('POST', '/shop/a', '203.0.113.99', ck($p) + answer_headers($n, solve($n)));
	ok('the answer from another address is refused', $w['status'] === 403);
	$w = req('POST', '/shop/a', $ip, ck($p) + array('X-GV' => $n, 'X-GV-A' => solve($n), 'X-GV-P' => 'x'));
	ok('the answer without its proof of work is refused', $w['status'] === 403);
	$w = req('POST', '/shop/a', $ip, ck($p) + answer_headers($n, solve($n)));
	$pass = cookie_of($w, '_gv');
	ok('the right answer: 204 and a pass', $w['status'] === 204 && substr_count($pass, '.') === 5 && act($w) === 'token_issued' && ($w['row']['cap'] ?? '') === 'ok', $w['status'] . ' ' . $pass);
	$w = req('POST', '/shop/a', $ip, ck($p) + answer_headers($n, solve($n)));
	ok('the same answer replayed is refused', $w['status'] === 403);
	$dead = 'S.s.1000000000000.0123456789abcdef.8.120.4.' . str_repeat('c', 64);
	$w = req('POST', '/shop/a', $ip, array('X-GV' => $dead, 'X-GV-A' => '1,1;2,2;3,3;4,4'));
	ok('a forged nonce is refused', $w['status'] === 403);
	$old = gv_strong_nonce_make(SECRET, 's', UA, $ip, 0, 1, '4', '', sprintf('%.0f', (time() - 30) * 1000));
	$w = req('POST', '/shop/a', $ip, answer_headers($old, solve($old)));
	ok('an expired picture: 410', $w['status'] === 410, (string)$w['status']);
	$classic = gv_captcha_nonce_make(SECRET, UA, $ip, 0, 120, '12345');
	$w = req('POST', '/shop/a', $ip, array('X-GV' => $classic, 'X-GV-A' => '12345'));
	ok('a classic CAPTCHA answer is refused in strong mode', $w['status'] === 403 && cookie_of($w, '_gv') === '');

	// ---- what a pass is worth
	$r = req('GET', '/shop/a', $ip, ck($pass));
	ok('the pass opens the captcha rule, logged as CAPTCHA level', $r['status'] === 200 && ($r['row']['tl'] ?? '') === 'c' && ($r['row']['tok'] ?? '') === 'v', (string)$r['status']);
	ok('...and the page view is counted against it', (int)redis_cmd(array('GET', gv_key('pp:') . substr(explode('.', $pass)[5], 0, 20))) === 1);
	$r = xhr('/shop/a', $ip, ck($pass));
	ok("the shop's own AJAX works after a solved CAPTCHA", $r['status'] === 200);
	$r = req('GET', '/shop/a', $ip, ck($pass), UA, 'application/json');
	ok('Accept: application/json with a pass passes', $r['status'] === 200);
	$r = req('GET', '/shop/a', '203.0.113.200', ck($pass));
	ok('same /24, other host: the pass holds (no GeoIP data)', $r['status'] === 200, (string)$r['status']);
	$r = req('GET', '/shop/a', '198.51.100.10', ck($pass));
	ok('another network: the pass is not valid there, the CAPTCHA is shown', is_puzzle($r) && ($r['row']['tl'] ?? '') === '', (string)$r['status']);
	$r = req('GET', '/check/x', '198.51.100.10', ck($pass));
	ok('...and it is still a level-p token: a check rule lets it through', $r['status'] === 200);
	$r = req('GET', '/', '198.51.100.10', ck($pass));
	ok('...as does the rest of the site (no error page)', $r['status'] === 200);
	$r = req('GET', '/shop/a', $ip, ck($pass), UA2);
	ok('another User-Agent: the CAPTCHA', is_puzzle($r));
	$x = explode('.', $pass);
	$forged = gv_pass_make('not-the-secret', $x[0], UA, $ip);
	$r = req('GET', '/shop/a', $ip, ck($forged));
	ok('a pass signed with another secret is nothing', is_puzzle($r) && ($r['row']['tok'] ?? '') === 'b', ($r['row']['tok'] ?? ''));
	$y = explode('.', gv_pass_make(SECRET, $x[0], UA, '198.51.100.10'));
	$tampered = $x[0] . '.' . $x[1] . '.s.' . $x[3] . '.' . $y[4] . '.' . $x[5];
	$r = req('GET', '/shop/a', '198.51.100.10', ck($tampered));
	ok('a pass with its network edited is refused', is_puzzle($r) && ($r['row']['tok'] ?? '') === 'b');
	$aged = gv_pass_make(SECRET, $x[0], UA, $ip, time() - 21601);
	$r = req('GET', '/shop/a', $ip, ck($aged));
	ok('a pass past pass_ttl: the CAPTCHA again', is_puzzle($r));
	$r = req('GET', '/check/x', $ip, ck($aged));
	ok('...and level p elsewhere', $r['status'] === 200);
	$fresh = gv_pass_make(SECRET, $x[0], UA, $ip, time() - 21000);
	$r = req('GET', '/shop/a', $ip, ck($fresh));
	ok('a pass within pass_ttl passes', $r['status'] === 200);
	$legacy = gv_tok_make(SECRET, '', 'c', str_repeat('ab', 12));
	$r = req('GET', '/shop/a', $ip, ck($legacy));
	ok('a CAPTCHA token from before strong mode counts as level p', is_puzzle($r) && ($r['row']['tok'] ?? '') === 'v');
	$r = req('GET', '/check/x', $ip, ck($legacy));
	ok('...and passes a check rule', $r['status'] === 200);

	// ---- the page budget
	write_config(array('pass_pages' => 3));
	$pass = get_pass('203.0.113.20');
	$codes = array();
	for ($i = 0; $i < 4; $i++) { $r = req('GET', '/shop/a', '203.0.113.20', ck($pass)); $codes[] = $r['status']; }
	ok('pass_pages = 3: three page views, then the CAPTCHA', $codes === array(200, 200, 200, 503), implode(',', $codes));
	$r = req('GET', '/check/x', '203.0.113.20', ck($pass));
	ok('a used-up pass is still a level-p token', $r['status'] === 200);
	$r = xhr('/shop/a', '203.0.113.20', ck($pass));
	ok('a used-up pass no longer opens XHR under the rule', $r['status'] === 403 && has_rs($r, 'CAPT_NEEDED'), $r['status'] . ' ' . rs($r));
	$pass = get_pass('203.0.113.21');
	$codes = array();
	for ($i = 0; $i < 16; $i++) { $r = xhr('/shop/a', '203.0.113.21', ck($pass)); $codes[] = $r['status']; }
	ok('other requests on a pass are limited too (5 x pass_pages)', array_count_values($codes) === array(200 => 15, 403 => 1), json_encode(array_count_values($codes)));
	$r = req('GET', '/shop/a', '203.0.113.21', ck($pass));
	ok('...and the next page view asks for the CAPTCHA, so nothing is stuck', is_puzzle($r));
	$pass = get_pass('203.0.113.22');
	for ($i = 0; $i < 5; $i++) { req('GET', '/shop/x.css', '203.0.113.22', ck($pass)); }
	$r = req('GET', '/shop/a', '203.0.113.22', ck($pass));
	ok('static files that reach PHP are not counted', $r['status'] === 200);

	// ---- the non-HTML bypass is closed
	write_config();
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.30';
	$p = pow_token($ip);
	$r = xhr('/shop/a', $ip, ck($p));
	ok('XHR with a p token under a captcha rule: 403 CAPT_NEEDED', $r['status'] === 403 && has_rs($r, 'CAPT_NEEDED') && act($r) === 'challenge', $r['status'] . ' ' . rs($r));
	ok('...short, no page', strlen($r['body']) < 200 && strpos($r['body'], '<html') === false, (string)strlen($r['body']));
	$r = req('GET', '/shop/a', $ip, ck($p), UA, 'application/json');
	ok('Accept: application/json with a p token: 403', $r['status'] === 403 && has_rs($r, 'CAPT_NEEDED'));
	$r = req('HEAD', '/shop/a', $ip, ck($p));
	ok('HEAD with Accept text/html and a p token: 403', $r['status'] === 403, (string)$r['status']);
	$r = xhr('/shop/a', $ip);
	ok('XHR with no token: the same 403', $r['status'] === 403 && has_rs($r, 'CAPT_NEEDED'));
	$r = xhr('/', $ip, ck($p));
	ok('XHR outside the rule is as before', $r['status'] === 200);
	$r = req('POST', '/shop/a', $ip, ck($p));
	ok('POST is as before (gate_post off)', $r['status'] === 200 && !has_rs($r, 'CAPT_NEEDED'));
	$r = req('OPTIONS', '/shop/a', $ip);
	ok('OPTIONS is as before', $r['status'] === 200);
	$r = xhr('/shop/callback', $ip);
	ok('an exempt path is as before', $r['status'] === 200 && act($r) === 'exempt', act($r));
	$r = xhr('/shop/a?route=payment/x', $ip);
	ok('a payment callback (exempt_params) is as before', $r['status'] === 200 && act($r) === 'exempt', act($r));
	$r = req('GET', '/shop/a', '203.0.113.31', array(), 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', '*/*');
	ok('an unverified crawler claim keeps the captcha rule: 403', $r['status'] === 403, (string)$r['status']);
	redis_cmd(array('SET', gv_key('botok:203.0.113.32'), '1', 'EX', '600'));
	$r = req('GET', '/shop/a', '203.0.113.32', array(), 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', '*/*');
	ok('a verified crawler is as before', $r['status'] === 200 && act($r) === 'allow_bot', $r['status'] . ' ' . act($r));
	redis_cmd(array('SET', gv_key('allow:203.0.113.33'), '1', 'EX', '600'));
	$r = xhr('/shop/a', '203.0.113.33');
	ok('an operator allow is as before', $r['status'] === 200 && act($r) === 'allow_override');
	redis_cmd(array('SET', gv_key('chal:') . $ip, 'c', 'EX', '600'));
	$r = xhr('/', $ip, ck($p));
	ok('a CAPTCHA override refuses XHR anywhere', $r['status'] === 403 && has_rs($r, 'OVR_CAPTCHA') && has_rs($r, 'CAPT_NEEDED'), rs($r));
	redis_cmd(array('DEL', gv_key('chal:') . $ip));
	$flag = gv_capflag_make(SECRET);
	$r = xhr('/', $ip, array('Cookie' => '_gv=' . $p . '; _gvc=' . $flag));
	ok('an escalation flag refuses XHR', $r['status'] === 403 && has_rs($r, 'CAPT_ESC'), rs($r));
	$pass = get_pass($ip);
	redis_cmd(array('SET', gv_key('chal:') . $ip, 'c', 'EX', '600'));
	$r = xhr('/', $ip, ck($pass));
	ok('a pass satisfies the override for XHR too', $r['status'] === 200);
	redis_cmd(array('DEL', gv_key('chal:') . $ip));
	write_config(array(), array('challenge' => array('ignored_max' => 2)));
	for ($i = 0; $i < 2; $i++) { req('GET', '/', '203.0.113.34'); }
	$r = xhr('/', '203.0.113.34');
	ok('ignored challenges: a token-less XHR over the limit gets 403', $r['status'] === 403 && has_rs($r, 'CHAL_IGNORED') && has_rs($r, 'CAPT_NEEDED'), $r['status'] . ' ' . rs($r));
	$r = req('GET', '/', '203.0.113.34');
	ok('...and a page view the puzzle', is_puzzle($r));
	write_config(array(), array('enforce' => array('challenge' => false)));
	$r = xhr('/shop/a', '203.0.113.35');
	ok('monitor mode with an enforced captcha rule: the rule still acts', $r['status'] === 403);
	$r = xhr('/', '203.0.113.35');
	ok('...and nothing else does', $r['status'] === 200);

	// ---- automated browsers
	write_config(array('reject_mode' => 'log'));
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.40';
	$r = req('GET', '/shop/a', $ip);
	$n = nonce_of($r);
	$w = req('POST', '/shop/a', $ip, answer_headers($n, solve($n), 'w1.h0.t4000.i1.e0.k0.f600'));
	ok('reject_mode log: webdriver with the right answer passes and is recorded', $w['status'] === 204 && has_rs($w, 'SH_CAPT_AUTOMATED'), $w['status'] . ' ' . rs($w));
	write_config(array('reject_mode' => 'enforce'));
	$r = req('GET', '/shop/a', $ip);
	$n = nonce_of($r);
	$bad = req('POST', '/shop/a', $ip, answer_headers($n, solve($n), 'w1.h0.t4000.i1.e0.k0.f600'));
	$r = req('GET', '/shop/a', $ip);
	$n = nonce_of($r);
	$wr = req('POST', '/shop/a', $ip, answer_headers($n, wrong_answer($n)));
	$strip = function (array $h) { return array_values(array_filter($h, function ($p) { return $p[0] !== 'date'; })); };
	ok('reject_mode enforce: webdriver is refused', $bad['status'] === 422 && cookie_of($bad, '_gv') === '' && has_rs($bad, 'CAPT_AUTOMATED') && ($bad['row']['cap'] ?? '') === 'auto', $bad['status'] . ' ' . rs($bad));
	ok('...with the answer of a wrong one: same status, headers and body', $bad['status'] === $wr['status'] && $strip($bad['headers']) === $strip($wr['headers']) && $bad['body'] === $wr['body']);
	$try = function ($ip, $signals) {
		$r = req('GET', '/shop/a', $ip);
		$n = nonce_of($r);
		return req('POST', '/shop/a', $ip, answer_headers($n, solve($n), $signals));
	};
	$w = $try($ip, GOOD);
	ok('a person (instant answer in this test: one weak signal) is not refused', $w['status'] === 204, $w['status'] . ' ' . rs($w));
	$w = $try($ip, null);
	ok('no signals at all plus an impossibly fast answer is refused', $w['status'] === 422 && ($w['row']['hf'] ?? '') === 'zq', $w['status'] . ' ' . ($w['row']['hf'] ?? ''));
	$w = $try($ip, 'w0.h0.t4000.i1.e4.k4.f600');
	ok('scripted events and blind taps are refused', $w['status'] === 422, $w['status'] . ' ' . ($w['row']['hf'] ?? ''));
	write_config(array('reject_mode' => 'enforce', 'reject_score' => 1));
	$w = $try($ip, GOOD);
	ok('one weak signal never refuses, even with the limit at 1', $w['status'] === 204 && ($w['row']['hf'] ?? '') === 'q', $w['status'] . ' ' . ($w['row']['hf'] ?? ''));

	// ---- solved at scale
	write_config(array('group_solves' => 2));
	redis_cmd(array('FLUSHALL'));
	$ip = '203.0.113.50';
	get_pass($ip);
	get_pass('203.0.113.51');                              // same /24, same User-Agent: the same group
	$r = req('GET', '/shop/a', $ip);
	$n = nonce_of($r);
	ok('over group_solves: one more target and 2 more bits', targets_of($n) === 5 && bits_of($n) === 10, targets_of($n) . '/' . bits_of($n));
	$w = req('POST', '/shop/a', $ip, answer_headers($n, solve($n)));
	ok('...it is solvable and still gives a pass: nothing blocks by itself', $w['status'] === 204);
	$keys = redis_cmd(array('KEYS', gv_key('capscale:*')));
	$rec = $keys ? json_decode((string)redis_cmd(array('GET', $keys[0])), true) : null;
	ok('the group is recorded for the panel alert', is_array($rec) && $rec['n'] === 3 && $rec['limit'] === 2 && $rec['net'] === '203.0.113.0/24' && $rec['ua'] === UA, json_encode($rec));
	$r = req('GET', '/shop/a', '198.51.100.50');
	ok('another network is another group', targets_of(nonce_of($r)) === 4);
	$r = req('GET', '/shop/a', $ip, array(), UA2);
	ok('another User-Agent is another group', targets_of(nonce_of($r)) === 4);

	// ---- GeoIP present: the network is the AS
	$asn = array(array_merge(gf_cidr4('198.51.100.0/24'), array(65001)), array_merge(gf_cidr4('203.0.113.0/24'), array(65001)));
	file_put_contents($WORK . '/geo/asn.bin', gf_pack(2, $asn, array()));
	write_config();
	redis_cmd(array('FLUSHALL'));
	$pass = get_pass('203.0.113.60');
	ok('with GeoIP the pass is bound to the AS', substr(explode('.', $pass)[4] ?? '', 0, 1) === 'a', $pass);
	$r = req('GET', '/shop/a', '198.51.100.60', ck($pass));
	ok('another address of the same AS: the pass holds', $r['status'] === 200, (string)$r['status']);
	$r = req('GET', '/shop/a', '192.0.2.60', ck($pass));
	ok('a pass shared to another AS does not work there', is_puzzle($r));
	unlink($WORK . '/geo/asn.bin');
	$r = req('GET', '/shop/a', '203.0.113.60', ck($pass));
	ok('GeoIP data removed: an AS-bound pass cannot be checked and counts as p', is_puzzle($r) && ($r['row']['tok'] ?? '') === 'v');
	$pass = get_pass('203.0.113.60');
	ok('...and a new pass is bound to the /24', substr(explode('.', $pass)[4] ?? '', 0, 1) === 'p');

	// ---- IPv6 /48
	$pass = get_pass('2001:db8:1:2::5');
	$r = req('GET', '/shop/a', '2001:db8:1:ff::9', ck($pass));
	$r2 = req('GET', '/shop/a', '2001:db8:2:2::5', ck($pass));
	ok('IPv6: the pass holds within the /48 and not outside it', $r['status'] === 200 && is_puzzle($r2), $r['status'] . '/' . $r2['status']);

	// ---- no loop when the network changes in the middle
	$r = req('GET', '/shop/a', '203.0.113.70');
	$n = nonce_of($r);
	$w = req('POST', '/shop/a', '198.51.100.70', answer_headers($n, solve($n)));
	ok('the network changes between the picture and the answer: refused once', $w['status'] === 403);
	$pass = get_pass('198.51.100.70');
	$r = req('GET', '/shop/a', '198.51.100.70', ck($pass));
	ok('...the next picture, from the new network, works', $r['status'] === 200);

	// ---- the text CAPTCHA in strong mode
	write_config(array('type' => 'text', 'level' => 1));
	$r = req('GET', '/shop/a', '203.0.113.80');
	$n = nonce_of($r);
	$parts = gv_strong_nonce_parse($n);
	ok('captcha.type = text: a strong-mode text page', is_puzzle($r) && $parts !== false && $parts[0] === 't' && strpos($r['body'], 'id="gv-a"') !== false);
	// captcha.level is 1 here (4 digits): the strong text puzzle does not follow it.
	$size = preg_match('#data:image/png;base64,([A-Za-z0-9+/=]+)#', $r['body'], $m) ? getimagesizefromstring(base64_decode($m[1])) : false;
	$tp = gv_strong_text_params(array('captcha' => array('level' => 1, 'length' => 3, 'charset' => 'digits', 'overlap' => 'no')));
	ok('...6 letters and digits that overlap, with the drawing of level 3, whatever captcha.level says', $size !== false && $size[0] === 6 * 19 + 44
		&& $tp['length'] === 6 && $tp['charset'] === 'alnum' && $tp['overlap'] === 'yes' && $tp['warp'] === 'medium' && $tp['noise'] === 'medium'
		&& strpos($r['body'], 'inputmode="numeric"') === false, $size === false ? 'no picture' : $size[0] . 'x' . $size[1]);
	ok('...nothing is moved off the screen (in a right-to-left page that makes it thousands of pixels wide)', strpos($r['body'], '-9999px') === false);
	// The answer cannot be searched for (24 to the 6th), so a nonce with a known one is made the way the guard makes it.
	$id = '00112233445566aa';
	$typed = 'ACDE34';
	$n = gv_strong_nonce_make(SECRET, 't', UA, '203.0.113.80', 8, 120, gv_captcha_mac(SECRET, $id, $typed), $id);
	$w = req('POST', '/shop/a', '203.0.113.80', answer_headers($n, strtolower($typed), 'w0.h0.t4000.i1.e0.k0'));
	ok('...the typed answer gives a pass', $w['status'] === 204 && substr_count(cookie_of($w, '_gv'), '.') === 5, (string)$w['status']);

	// ---- minting is limited as before
	write_config(array(), array('limits' => array('mint' => 1)));
	redis_cmd(array('FLUSHALL'));
	get_pass('203.0.113.90');
	$r = req('GET', '/shop/a', '203.0.113.90');
	$n = nonce_of($r);
	$w = req('POST', '/shop/a', '203.0.113.90', answer_headers($n, solve($n)));
	ok('limits.mint holds for passes', $w['status'] === 429 && cookie_of($w, '_gv') === '', (string)$w['status']);

	// ---- the per-address CAPTCHA budget holds
	write_config(array('ip_budget' => 2));
	redis_cmd(array('FLUSHALL'));
	$codes = array();
	for ($i = 0; $i < 3; $i++) { $codes[] = req('GET', '/shop/a', '203.0.113.91')['status']; }
	ok('ip_budget = 2: two pictures, then 429', $codes === array(503, 503, 429), implode(',', $codes));

	// ---- Redis down
	write_config();
	redis_cmd(array('FLUSHALL'));
	$pass = get_pass('203.0.113.95');
	$x = explode('.', $pass);
	write_config(array(), array('redis' => array('port' => 1)));
	$r = req('GET', '/shop/a', '203.0.113.95', ck($pass));
	ok('Redis down: a good pass still passes', $r['status'] === 200 && ($r['row']['rd'] ?? 0) === 1, (string)$r['status']);
	$r = req('GET', '/shop/a', '203.0.113.95', ck(gv_pass_make(SECRET, $x[0], UA, '203.0.113.95', time() - 21601)));
	ok('Redis down: expiry still holds', is_puzzle($r));
	$r2 = req('GET', '/shop/a', '198.51.100.95', ck($pass));
	ok('Redis down: the network binding still holds', is_puzzle($r2));
	ok('Redis down: the picture costs at least 20 bits', bits_of(nonce_of($r)) >= 20 && has_rs($r, 'CAPT_DEGRADED'), (string)bits_of(nonce_of($r)));
	$r = xhr('/shop/a', '203.0.113.95', ck(pow_token_down('203.0.113.95')));
	ok('Redis down: the non-HTML request is still refused', $r['status'] === 403);

	// ---- GD missing
	write_config();
	$nogd = $PORT + 1;
	start_server($nogd, array('GV_CAPTCHA_NO_GD' => '1'));
	$r = req('GET', '/shop/a', '203.0.113.96', array(), UA, HTML, $nogd);
	ok('GD missing: the browser check takes the place of the puzzle', $r['status'] === 503 && !is_puzzle($r) && act($r) === 'challenge', $r['status'] . ' ' . act($r));
	$p = pow_token('203.0.113.96');
	$r = req('GET', '/shop/a', '203.0.113.96', ck($p), UA, HTML, $nogd);
	ok('GD missing: a p token is enough, no error', $r['status'] === 200);
	$r = req('GET', '/shop/a', '203.0.113.96', ck($p) + array('X-Requested-With' => 'XMLHttpRequest'), UA, '*/*', $nogd);
	ok('GD missing: XHR is not refused for a CAPTCHA nobody could solve', $r['status'] === 200);

	// ---- back to classic
	$pass = get_pass('203.0.113.97');
	write_config(array('mode' => 'classic'));
	$r = req('GET', '/check/x', '203.0.113.97', ck($pass));
	ok('switched back to classic: a pass is a level-p token, no new challenge', $r['status'] === 200);
	$r = req('GET', '/shop/a', '203.0.113.97', ck($pass));
	ok('...and a captcha rule shows the classic CAPTCHA', $r['status'] === 503 && !is_puzzle($r) && strpos($r['body'], 'id="gv-cform"') !== false);
}

// A browser check while the server has no Redis (the pages are the same).
function pow_token_down($ip) { return pow_token($ip); }

write_config();
write_rules();
start_server($PORT, array());
scenarios();

// ------------------------------------------------------------------ the shape puzzle is made for people

$allowed = array('ring', 'frame', 'star5', 'burst', 'heart', 'drop', 'pacman', 'crescent', 'uee', 'plus', 'arrow', 'bolt', 'triangle', 'bowtie');
ok('the kinds are only the 14 a person can name at a glance', gv_shapes_kinds() === $allowed, implode(' ', gv_shapes_kinds()));
$group_of = array();
foreach (gv_shapes_groups() as $g => $kinds) { foreach ($kinds as $k) { $group_of[$k] = $g; } }
$bad_count = $bad_group = $bad_targets = $close = $refused = $taps = 0;
$chance = 0.0;
for ($t = 0; $t < 1500; $t++) {
	$targets = ($t % 5 === 0) ? 5 : 4;
	$l = gv_shapes_layout(SECRET, sprintf('%016x', $t), $targets);
	$n = count($l['scene']);
	if ($n < 8 || $n > 9) { $bad_count++; }
	$g = array();
	foreach ($l['scene'] as $s) { $g[] = $group_of[$s['k']]; }
	if (count(array_unique($g)) !== $n) { $bad_group++; }
	if (count(array_unique($l['targets'])) !== $targets) { $bad_targets++; }
	$c = array();
	for ($i = 0; $i < $n; $i++) { $c[] = gv_shapes_center($l, $i); }
	for ($i = 0; $i < $n; $i++) { for ($j = $i + 1; $j < $n; $j++) { if (hypot($c[$i][0] - $c[$j][0], $c[$i][1] - $c[$j][1]) < 68) { $close++; } } }
	$p = 1.0;
	for ($k = 0; $k < $targets; $k++) { $p /= ($n - $k); }
	$chance = max($chance, $p);
	// A tap on a target, four fifths of the way from its centre to its outline, counts.
	foreach ($l['targets'] as $i) {
		foreach (gv_shapes_points($l['scene'][$i], $l['field'])[0] as $q) {
			$x = $c[$i][0] + 0.8 * ($q[0] - $c[$i][0]);
			$y = $c[$i][1] + 0.8 * ($q[1] - $c[$i][1]);
			$near = 0; $best = null;
			foreach ($c as $j => $cc) { $d = hypot($x - $cc[0], $y - $cc[1]); if ($best === null || $d < $best) { $best = $d; $near = $j; } }
			$taps++;
			if ($near !== $i || $best > gv_shapes_hit_radius($l['scene'][$i])) { $refused++; }
		}
	}
}
ok('1,500 puzzles: 8 or 9 shapes, never two kinds that are easy to confuse (nor one twice), the asked ones all different', $bad_count === 0 && $bad_group === 0 && $bad_targets === 0, "$bad_count $bad_group $bad_targets");
ok('the shapes stand apart', $close === 0, (string)$close);
ok('guessing the order of the shapes succeeds less than once in 1,000 tries', $chance > 0 && $chance < 0.001, sprintf('%.6f', $chance));
ok('a tap anywhere on an asked shape counts (tips of the longest ones apart)', $refused <= $taps * 0.002, "$refused of $taps");

$errors = '';
foreach (glob($WORK . '/php-*.log') as $f) {
	foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
		if (preg_match('/PHP (Warning|Notice|Fatal|Parse|Deprecated)|(Warning|Notice|Fatal error|Deprecated):/', $l)) { $errors .= $l . "\n"; }
	}
}
if (is_file($WORK . '/logs/guard-errors.log')) {
	foreach (file($WORK . '/logs/guard-errors.log', FILE_IGNORE_NEW_LINES) as $l) {
		if (strpos($l, 'guard_exception') !== false) { $errors .= $l . "\n"; }
	}
}
ok('no PHP warning, notice or guard exception in the whole run', $errors === '', substr($errors, 0, 600));

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS > 0 ? 1 : 0);
