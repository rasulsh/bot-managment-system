<?php
// Bot Guard CLI self-test. Run: php scripts/guard-selftest.php
// Exit code 0 when every non-SKIP assertion passes, 1 otherwise.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
require __DIR__ . '/../guard/guard.php';

// Nothing in this suite may touch the repository's logs/ directory: the guard's error
// logger falls back to it when no log_dir is known, so point it at a temp dir.
$GV_TMP_LOGS = sys_get_temp_dir() . '/gv-guard-selftest-logs-' . getmypid();
gv_redis_ctx(array('log_dir' => $GV_TMP_LOGS));
register_shutdown_function(function () use ($GV_TMP_LOGS) {
	foreach ((array)glob($GV_TMP_LOGS . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($GV_TMP_LOGS);
});

$GV_PASS = 0;
$GV_FAIL = 0;
$GV_SKIP = 0;

function t_ok($name, $cond) {
	global $GV_PASS, $GV_FAIL;
	if ($cond) {
		$GV_PASS++;
		echo "PASS  " . $name . "\n";
	} else {
		$GV_FAIL++;
		echo "FAIL  " . $name . "\n";
	}
}

function t_skip($name, $why) {
	global $GV_SKIP;
	$GV_SKIP++;
	echo "SKIP  " . $name . " (" . $why . ")\n";
}

function t_section($name) {
	echo "\n-- " . $name . "\n";
}

// A complete, clean browser facts array. Override any key per test.
function t_facts(array $over = array()) {
	$base = array(
		'ip'      => '203.0.113.7',
		'method'  => 'GET',
		'path'    => '/',
		'query'   => '',
		'params'  => array(),
		'ua'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
			. '(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
		'accept'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'al'      => 'en-US,en;q=0.9',
		'sf'      => 'navigate',
		'xrw'     => '',
		'xgv'     => '',
		'referer' => '',
		'hc'      => 12,
		'https'   => false,
		'cookie'  => '',
	);
	return array_merge($base, $over);
}

$secret = 'selftest-secret';

// --------------------------------------------------------------------------
t_section('Token');

$tok = gv_tok_make($secret);
$dev = gv_tok_check($tok, $secret, 604800);
t_ok('token roundtrip returns a device id', is_string($dev) && strlen($dev) === 24 && ctype_xdigit($dev));

$old  = bin2hex(random_bytes(12)) . '.' . (time() - 1000);
$old .= '.' . hash_hmac('sha256', $old, $secret);
t_ok('token expired by ttl fails', gv_tok_check($old, $secret, 100) === false);
t_ok('token inside ttl passes', gv_tok_check($old, $secret, 5000) !== false);

$parts = explode('.', $tok);
$bad   = $parts[0] . '.' . $parts[1] . '.' . strrev($parts[2]);
t_ok('token with tampered signature fails', gv_tok_check($bad, $secret, 604800) === false);
t_ok('token signed with another secret fails', gv_tok_check($tok, 'other-secret', 604800) === false);
t_ok('malformed token fails', gv_tok_check('not-a-token', $secret, 604800) === false);
t_ok('empty token fails', gv_tok_check('', $secret, 604800) === false);

// --------------------------------------------------------------------------
t_section('Nonce');

$nonce = gv_nonce_make($secret);
t_ok('nonce roundtrip passes', gv_nonce_check($nonce, $secret, 120) === true);

$oldn  = (time() - 500) . '.' . bin2hex(random_bytes(8));
$oldn .= '.' . hash_hmac('sha256', $oldn, $secret);
t_ok('nonce expired by ttl fails', gv_nonce_check($oldn, $secret, 120) === false);
t_ok('nonce with tampered signature fails', gv_nonce_check($nonce . 'x', $secret, 120) === false);
$tv = gv_test_make($secret, 600);
t_ok('test-switch cookie roundtrip passes', gv_test_ok($tv, $secret) === true);
t_ok('test-switch cookie fails with another secret', gv_test_ok($tv, $secret . 'x') === false);
t_ok('test-switch cookie expired fails', gv_test_ok(gv_test_make($secret, -5), $secret) === false);
t_ok('test-switch cookie tampered/garbage fails', gv_test_ok($tv . 'x', $secret) === false && gv_test_ok('', $secret) === false && gv_test_ok('1.2.3', $secret) === false);
t_ok('a nonce is not a valid test-switch cookie', gv_test_ok($nonce, $secret) === false);
t_ok('malformed nonce fails', gv_nonce_check('abc', $secret, 120) === false);

// --------------------------------------------------------------------------
t_section('Nonce binding, difficulty and proof of work');

$UA_A = 'Mozilla/5.0 UA-A';
$UA_B = 'curl/8.0';
$nb = gv_nonce_make($secret, $UA_A, '203.0.113.5', 8);
t_ok('a nonce carries id and difficulty', gv_nonce_parse($nb) !== false && gv_nonce_parse($nb)[1] === 8
	&& strlen(gv_nonce_parse($nb)[0]) === 16);
t_ok('a nonce verifies for the client it was issued to', gv_nonce_check($nb, $secret, 120, $UA_A, '203.0.113.5') === true);
t_ok('a nonce is rejected for another User-Agent', gv_nonce_check($nb, $secret, 120, $UA_B, '203.0.113.5') === false);
t_ok('a nonce is rejected for another IP', gv_nonce_check($nb, $secret, 120, $UA_A, '203.0.113.6') === false);
$nu = gv_nonce_make($secret, $UA_A, '', 8);
t_ok('with IP binding off the IP is ignored but the UA still counts',
	gv_nonce_check($nu, $secret, 120, $UA_A, '') === true && gv_nonce_check($nu, $secret, 120, $UA_B, '') === false);
t_ok('the difficulty cannot be edited without breaking the signature',
	gv_nonce_check(preg_replace('/\.8\./', '.0.', $nb, 1), $secret, 120, $UA_A, '203.0.113.5') === false);
t_ok('the old three-part nonce format is refused', gv_nonce_check(time() . '.abcdef0123456789.' . hash_hmac('sha256', 'x', $secret), $secret, 120) === false);
t_ok('an out-of-range difficulty is refused', gv_nonce_parse(time() . '.0123456789abcdef.25.' . str_repeat('0', 64)) === false);
t_ok('two nonces never share an id', gv_nonce_parse(gv_nonce_make($secret))[0] !== gv_nonce_parse(gv_nonce_make($secret))[0]);

$pw = gv_nonce_make($secret, $UA_A, '203.0.113.5', 12);
$solved = -1;
for ($c = 0; $c < 2000000; $c++) { if (gv_pow_ok($pw, (string)$c, 12)) { $solved = $c; break; } }
t_ok('a counter satisfying 12 bits is found and verifies', $solved >= 0 && gv_pow_ok($pw, (string)$solved, 12));
// Fixed strings, so the result is deterministic: a counter solved for one nonce
// does not (for these inputs) satisfy another.
$fx1 = 'fixed-nonce-one';
$fx2 = 'fixed-nonce-two';
$fxc = -1;
for ($c = 0; $c < 2000000; $c++) { if (gv_pow_ok($fx1, (string)$c, 16)) { $fxc = $c; break; } }
t_ok('a counter solved for one nonce does not satisfy another', $fxc >= 0 && !gv_pow_ok($fx2, (string)$fxc, 16));
t_ok('the counter just below the solution does not satisfy the nonce either',
	$fxc === 0 || !gv_pow_ok($fx1, (string)($fxc - 1), 16));
t_ok('difficulty 0 needs no proof', gv_pow_ok($pw, '', 0) === true && gv_pow_ok($pw, 'junk', 0) === true);
t_ok('a missing proof fails when work is required', gv_pow_ok($pw, '', 12) === false);
t_ok('a non-numeric counter fails', gv_pow_ok($pw, '1e3', 12) === false && gv_pow_ok($pw, '-5', 12) === false
	&& gv_pow_ok($pw, str_repeat('9', 13), 12) === false);
$ref = function ($nonce, $c, $bits) {
	$h = hash('sha256', $nonce . ':' . $c, true);
	$bin = '';
	for ($i = 0; $i < 4; $i++) { $bin .= str_pad(decbin(ord($h[$i])), 8, '0', STR_PAD_LEFT); }
	return substr($bin, 0, $bits) === str_repeat('0', $bits);
};
$agree = true;
for ($bits = 1; $bits <= 24; $bits += 3) {
	for ($c = 0; $c < 300; $c++) {
		if (gv_pow_ok($pw, (string)$c, $bits) !== $ref($pw, $c, $bits)) { $agree = false; }
	}
}
t_ok('gv_pow_ok agrees with a bit-string reference for difficulties 1-24', $agree);

t_section('CIDR matcher');

t_ok('ip inside /24 matches', gv_cidr_match('192.168.1.55', '192.168.1.0/24') === true);
t_ok('ip outside /24 does not match', gv_cidr_match('192.168.2.55', '192.168.1.0/24') === false);
t_ok('/32 exact match', gv_cidr_match('10.0.0.1', '10.0.0.1/32') === true);
t_ok('/32 neighbour does not match', gv_cidr_match('10.0.0.2', '10.0.0.1/32') === false);
t_ok('/0 matches everything', gv_cidr_match('8.8.8.8', '0.0.0.0/0') === true);
t_ok('bare address behaves as /32', gv_cidr_match('10.0.0.1', '10.0.0.1') === true);
t_ok('invalid ip returns false', gv_cidr_match('not-an-ip', '10.0.0.0/8') === false);
t_ok('invalid cidr returns false', gv_cidr_match('10.0.0.1', '10.0.0.0/99') === false);
t_ok('ipv6 input returns false', gv_cidr_match('2001:db8::1', '10.0.0.0/8') === false);

// --------------------------------------------------------------------------
t_section('Client IP resolution');

$srv = array('REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 5.6.7.8');
t_ok('remote addr outside cdn ranges wins',
	gv_client_ip($srv, array('203.0.113.0/24')) === '198.51.100.9');
t_ok('no cdn ranges configured means remote addr wins',
	gv_client_ip($srv, array()) === '198.51.100.9');

$srv2 = array('REMOTE_ADDR' => '203.0.113.10', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 5.6.7.8');
t_ok('remote addr inside cdn range takes last xff entry',
	gv_client_ip($srv2, array('203.0.113.0/24')) === '5.6.7.8');

$srv3 = array('REMOTE_ADDR' => '203.0.113.10', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, junk');
t_ok('invalid last xff entry falls back to remote addr',
	gv_client_ip($srv3, array('203.0.113.0/24')) === '203.0.113.10');

$srv4 = array('REMOTE_ADDR' => '203.0.113.10');
t_ok('missing xff falls back to remote addr',
	gv_client_ip($srv4, array('203.0.113.0/24')) === '203.0.113.10');

// --------------------------------------------------------------------------
t_section('Navigation and AJAX classification');

t_ok('clean browser GET is a navigation', gv_is_nav(t_facts()) === true);
t_ok('clean browser GET is not ajax', gv_is_ajax(t_facts()) === false);
t_ok('x-requested-with marks ajax', gv_is_ajax(t_facts(array('xrw' => 'XMLHttpRequest'))) === true);
t_ok('x-requested-with is never a navigation',
	gv_is_nav(t_facts(array('xrw' => 'XMLHttpRequest'))) === false);
t_ok('...in any case, and with spaces around it', gv_is_ajax(t_facts(array('xrw' => 'xmlhttprequest'))) && gv_is_ajax(t_facts(array('xrw' => ' XMLHTTPREQUEST '))) && !gv_is_nav(t_facts(array('xrw' => 'xmlhttprequest'))));
foreach (array('com.instagram.android', 'org.telegram.messenger', 'com.example.app', 'x') as $x) {
	t_ok("the browser inside an app ($x) opens a page: a navigation, not ajax", gv_is_nav(t_facts(array('xrw' => $x))) === true && gv_is_ajax(t_facts(array('xrw' => $x))) === false);
	t_ok("...its fetch() ($x, Accept: */*) is ajax and its form POST is what it is in any browser", gv_is_ajax(t_facts(array('xrw' => $x, 'accept' => '*/*'))) === true && gv_is_nav(t_facts(array('xrw' => $x, 'accept' => '*/*'))) === false
		&& gv_is_ajax(t_facts(array('xrw' => $x, 'method' => 'POST'))) === gv_is_ajax(t_facts(array('method' => 'POST'))) && gv_is_nav(t_facts(array('xrw' => $x, 'method' => 'POST'))) === false);
}
t_ok('the score: an in-app page view without Accept-Language gets NO_AL like any browser; a real XHR does not', in_array('NO_AL', gv_score(t_facts(array('xrw' => 'com.instagram.android', 'al' => '')), false)[1], true) && !in_array('NO_AL', gv_score(t_facts(array('xrw' => 'XMLHttpRequest', 'al' => '')), false)[1], true));
t_ok('json GET is ajax', gv_is_ajax(t_facts(array('accept' => 'application/json'))) === true);
t_ok('post is never a navigation', gv_is_nav(t_facts(array('method' => 'POST'))) === false);

// The gate decides who must carry a token. It must not read anything the
// client chooses: Accept and X-Requested-With were the bypass.
t_ok('a browser GET is gated', gv_is_gate(t_facts()) === true);
t_ok('a GET that does not ask for HTML is gated (curl / python-requests default)',
	gv_is_gate(t_facts(array('accept' => '*/*'))) === true);
t_ok('a GET with no Accept header at all is gated', gv_is_gate(t_facts(array('accept' => ''))) === true);
t_ok('a GET claiming to be XHR is gated',
	gv_is_gate(t_facts(array('xrw' => 'XMLHttpRequest', 'accept' => 'application/json'))) === true);
// HEAD runs the application like GET. POST and the rest are gated in SHADOW
// until challenge.gate_post is switched on; OPTIONS (CORS preflight) never is.
t_ok('HEAD is gated and enforced like GET',
	gv_is_gate(t_facts(array('method' => 'HEAD'))) === true && gv_gate_enforced(t_facts(array('method' => 'HEAD')), false) === true);
t_ok('a POST is gated, but only enforced with challenge.gate_post',
	gv_is_gate(t_facts(array('method' => 'POST'))) === true
	&& gv_gate_enforced(t_facts(array('method' => 'POST')), false) === false
	&& gv_gate_enforced(t_facts(array('method' => 'POST')), true) === true);
t_ok('PUT, DELETE and unknown methods follow POST',
	gv_is_gate(t_facts(array('method' => 'PUT'))) === true && gv_gate_enforced(t_facts(array('method' => 'FOO')), false) === false);
t_ok('OPTIONS is never gated', gv_is_gate(t_facts(array('method' => 'OPTIONS'))) === false);

// gv_served: the first rule that matches AND is enforced.
$EN = function ($b, $c, $r) { return array('block' => $b, 'challenge' => $c, 'ratelimit' => $r); };
t_ok('all on: served equals decided for every rule',
	gv_served(70, false, true, 'm', 60, '', $EN(true, true, true), 0, true) === '403'
	&& gv_served(0, true, true, 'm', 60, '', $EN(true, true, true), 0, true) === '429'
	&& gv_served(0, false, true, 'm', 60, '', $EN(true, true, true), 0, true) === 'challenge'
	&& gv_served(0, false, true, 'v', 60, '', $EN(true, true, true), 0, true) === 'allow');
t_ok('rate limiting in shadow no longer cancels the challenge for a token-less client over a limit',
	gv_decide(0, true, true, 'm', 60, '') === '429'
	&& gv_served(0, true, true, 'm', 60, '', $EN(true, true, false), 0, true) === 'challenge');
t_ok('blocking in shadow no longer cancels the challenge for a high-scoring token-less client',
	gv_decide(90, false, true, 'm', 60, '') === '403'
	&& gv_served(90, false, true, 'm', 60, '', $EN(false, true, true), 0, true) === 'challenge');
t_ok('...nor the rate limit', gv_served(90, true, true, 'v', 60, '', $EN(false, true, true), 0, true) === '429');
t_ok('everything off: always allow whatever the score and limits matched, EXCEPT an operator deny, which acts anyway',
	gv_served(90, true, true, 'm', 60, '', $EN(false, false, false), 0, true) === 'allow'
	&& gv_served(90, true, true, 'm', 60, 'deny', $EN(false, false, false), 0, true) === '403');
t_ok('a valid token over a shadowed limit is allowed', gv_served(0, true, true, 'v', 60, '', $EN(true, true, false), 0, true) === 'allow');
t_ok('holdout suppresses the score block and the challenge, never a 429 or a deny',
	gv_served(90, false, true, 'm', 60, '', $EN(true, true, true), 1, true) === 'allow'
	&& gv_served(90, true, true, 'm', 60, '', $EN(true, true, true), 1, true) === '429'
	&& gv_served(0, false, true, 'v', 60, 'deny', $EN(true, true, true), 1, true) === '403');
t_ok('an operator deny is an explicit action: it acts with every enforce switch off (monitor mode), applies to any method, and the holdout never suppresses it',
	gv_served(0, false, true, 'v', 60, 'deny', $EN(true, false, false), 0, false) === '403'
	&& gv_served(0, false, true, 'v', 60, 'deny', $EN(false, true, true), 0, false) === '403'
	&& gv_served(0, false, true, 'v', 60, 'deny', $EN(false, false, false), 0, false) === '403'
	&& gv_served(0, false, true, 'v', 60, 'deny', $EN(false, false, false), 1, true) === '403');
t_ok('page rules off for the method (a POST without gate_post): no challenge, no score block, still 429',
	gv_served(90, false, true, 'm', 60, '', $EN(true, true, true), 0, false) === 'allow'
	&& gv_served(90, true, true, 'm', 60, '', $EN(true, true, true), 0, false) === '429');
t_ok('a hard_block_score of 0 or less cannot block everybody through the mask',
	gv_served(0, false, true, 'v', 0, '', $EN(false, true, true), 0, true) === 'allow');

// Exemptions a client cannot award itself.
$EXP = array('/admin/', '/payment-callback');
$EXQ = array('route' => array('payment/', 'api/'));
$FC  = array('/', '/index.php');
$ex  = function ($path, $params = array()) use ($EXP, $EXQ, $FC) {
	return gv_is_exempt(t_facts(array('path' => $path, 'params' => $params)), $EXP, $EXQ, $FC);
};
t_ok('a real exempt path and a real front-controller route are exempt',
	$ex('/admin/index.php') && $ex('/index.php', array('route' => 'payment/zarinpal/callback')) && $ex('/', array('route' => 'api/torob')));
t_ok('?route=payment/x appended to an SEO URL is NOT an exemption',
	!$ex('/product/ps5-slim', array('route' => 'payment/x')) && !$ex('/category/games', array('route' => 'api/x')));
t_ok('a dot segment, an empty segment or an encoded slash/dot never matches an exempt prefix',
	!$ex('/admin/../product/x') && !$ex('/admin/./x') && !$ex('/admin//x') && !$ex('//admin/x')
	&& !$ex('/admin/%2e%2e/product/x') && !$ex('/admin/..%2fproduct') && !$ex('/admin/x\\..\\y'));
t_ok('without a path list (old callers) parameter exemptions behave as before',
	gv_is_exempt(t_facts(array('path' => '/product/x', 'params' => array('route' => 'payment/x'))), $EXP, $EXQ) === true);
t_ok('the front-controller list has a default', gv_cfg_defaults(array())['exempt_params_paths'] === array('/', '/index.php'));

// One spelling per address; IPv6 counted per /64.
t_ok('IPv4 is its own key and its own network', gv_ip_canon('203.0.113.7') === '203.0.113.7' && gv_ip_net('203.0.113.7') === '203.0.113.7');
t_ok('IPv6 spellings collapse to one',
	gv_ip_canon('2001:DB8::7') === '2001:db8::7' && gv_ip_canon('2001:0db8:0:0:0:0:0:7') === '2001:db8::7');
t_ok('an IPv4-mapped IPv6 address is the IPv4 address', gv_ip_canon('::ffff:203.0.113.7') === '203.0.113.7');
t_ok('every address of one /64 shares a network key',
	gv_ip_net('2001:db8:1:2::1') === '2001:db8:1:2::/64' && gv_ip_net('2001:db8:1:2:aaaa:bbbb:cccc:dddd') === '2001:db8:1:2::/64'
	&& gv_ip_net('2001:db8:1:3::1') !== gv_ip_net('2001:db8:1:2::1'));
t_ok('garbage is returned unchanged, never an exception',
	gv_ip_canon('not:an:ip') === 'not:an:ip' && gv_ip_net('') === '' && gv_ip_canon('') === '');

// Cookie candidates.
t_ok('an array cookie (_gv[]=x) yields no candidate and no warning', gv_cookie_values('_gv', array('_gv' => array('x')), '_gv[]=x') === array());
t_ok('PHP\'s pick comes first, then every other value of the same name from the raw header',
	gv_cookie_values('_gv', array('_gv' => 'stale'), 'a=1; _gv=stale; _gv=fresh; b=2') === array('stale', 'fresh'));
t_ok('other cookies and look-alike names are ignored', gv_cookie_values('_gv', array(), 'x_gv=1; _gvx=2; _gv =ok') === array('ok'));
t_ok('at most four candidates, and an oversized header is not parsed',
	count(gv_cookie_values('_gv', array(), '_gv=a; _gv=b; _gv=c; _gv=d; _gv=e; _gv=f')) === 4
	&& gv_cookie_values('_gv', array(), str_repeat('_gv=a; ', 4000)) === array());

// Hand-edited config values.
$hc = gv_cfg_defaults(array('limits' => array('device' => 0, 'ip' => '1,200', 'window' => -5, 'ip_ua' => '250', 'bot' => 'x'),
	'token_ttl' => 'x', 'nonce_ttl' => 0, 'enforce' => array('block' => 'false', 'challenge' => 'on', 'ratelimit' => 0)));
t_ok('a limit that is not a positive whole number falls back to its default',
	$hc['limits']['device'] === 150 && $hc['limits']['ip'] === 1200 && $hc['limits']['window'] === 300 && $hc['limits']['bot'] === 600);
t_ok('a numeric string limit is accepted as its number', $hc['limits']['ip_ua'] === 250);
t_ok('a non-numeric lifetime falls back (a token must expire)', $hc['token_ttl'] === 604800 && $hc['nonce_ttl'] === 120);
t_ok("enforce 'false' / 0 read as off and 'on' as on", $hc['enforce']['block'] === false && $hc['enforce']['ratelimit'] === false && $hc['enforce']['challenge'] === true);

// One nonce, one device.
t_ok('a token made from a nonce id has a device id derived from it, the same every time',
	gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0011'), 's3', 60) === gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0011'), 's3', 60)
	&& gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0011'), 's3', 60) !== gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0012'), 's3', 60)
	&& preg_match('/^[0-9a-f]{24}$/', gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0011'), 's3', 60)) === 1);
t_ok('the derived device id depends on the secret', gv_tok_check(gv_tok_make('s3', 'aabbccddeeff0011'), 's3', 60) !== gv_tok_check(gv_tok_make('s4', 'aabbccddeeff0011'), 's4', 60));
t_ok('without a nonce id the device id is random', gv_tok_check(gv_tok_make('s3'), 's3', 60) !== gv_tok_check(gv_tok_make('s3'), 's3', 60));
$fut = (time() + 600) . '.' . '00112233aabbccdd' . '.0';
$fut .= '.' . hash_hmac('sha256', $fut . '|' . gv_nonce_bind('ua', ''), 's3');
t_ok('a nonce dated well in the future is refused', gv_nonce_check($fut, 's3', 120, 'ua', '') === false);
$near = (time() + 10) . '.' . '00112233aabbccdd' . '.0';
$near .= '.' . hash_hmac('sha256', $near . '|' . gv_nonce_bind('ua', ''), 's3');
t_ok('a few seconds of clock skew are tolerated', gv_nonce_check($near, 's3', 120, 'ua', '') === true);

// Settings that would switch the guard off, or the shop, in one click.
t_ok('the overlay refuses an exempt path that covers the whole site',
	gv_overlay_validate('exempt_paths', array('/'))[0] === false && gv_overlay_validate('exempt_paths', array('/a'))[0] === false
	&& gv_overlay_validate('exempt_paths', array('/admin/'))[0] === true);
t_ok('the overlay refuses a bot fragment that matches every browser',
	gv_overlay_validate('known_bots', array('a'))[0] === false && gv_overlay_validate('known_bots', array('mozilla'))[0] === false
	&& gv_overlay_validate('preview_bots', array('chrome'))[0] === false && gv_overlay_validate('known_bots', array('bingbot'))[0] === true);
// 2026.12.14: the shipped known_bots plus the eight bot_ranges crawlers (21) was over the old limit of 20 and could not be saved.
$kb_lim = (function () {
	$ship = (require __DIR__ . '/../guard/config.php');
	$full = array_values(array_unique(array_merge($ship['known_bots'], array_keys($ship['bot_ranges']))));
	$n = function ($k, array $have) { for ($i = 0; count($have) < $k; $i++) { $have[] = 'testcrawler' . $i; } return $have; };
	$f = sys_get_temp_dir() . '/gv-kblim-' . getmypid() . '.json';
	file_put_contents($f, json_encode(array('known_bots' => $n(64, $full), 'preview_bots' => $n(65, array()))));
	$read = gv_overlay_read($f);
	@unlink($f);
	return count($full) > 20 && gv_overlay_validate('known_bots', $full) === array(true, $full)
		&& gv_overlay_whitelist()['known_bots'] === array('bots', 64) && gv_overlay_whitelist()['preview_bots'] === array('bots', 64)
		&& gv_overlay_whitelist()['bot_suffixes'] === array('suffixes', 64, 20)
		&& gv_overlay_validate('known_bots', $n(65, $full)) === array(false, 'too_many')
		&& count($read['known_bots'] ?? array()) === 64 && !isset($read['preview_bots']);
})();
t_ok('known_bots, preview_bots and bot_suffixes take 64 entries: the shipped known_bots plus the AI crawlers is valid, an overlay of 64 is read, one of 65 is dropped', $kb_lim);
t_ok('the overlay refuses a honeypot on the home page', gv_overlay_validate('honeypot_path', '/')[0] === false && gv_overlay_validate('honeypot_path', '/old-archive')[0] === true);
t_ok('proof-of-work is capped where a phone can still solve it', gv_overlay_validate('challenge.pow_bits', 24)[0] === false && gv_overlay_validate('challenge.pow_bits', 22)[0] === true);
t_ok('gate_post and the unverified-bot budget are tunable; trust_headers still is not',
	gv_overlay_validate('challenge.gate_post', true) === array(true, true) && gv_overlay_validate('limits.bot_unverified', 50) === array(true, 50)
	&& gv_overlay_validate('challenge.trust_headers', true)[0] === false);
$lr = gv_log_row(t_facts(array('method' => str_repeat('M', 500), 'sf' => str_repeat('s', 9000))), gv_state_new(), 'allow', 0, microtime(true));
t_ok('the method and Sec-Fetch-Mode are capped in the log row', strlen($lr['m']) === 16 && strlen($lr['sf']) === 32);
$ua_long = str_repeat('U', 600);
$ua_short = str_repeat('u', 100);
t_ok('2026.12.03: the User-Agent is logged up to 512 characters (a 600-char UA becomes its first 512; a 100-char UA is unchanged)',
	gv_log_row(t_facts(array('ua' => $ua_long)), gv_state_new(), 'allow', 0, microtime(true))['ua'] === substr($ua_long, 0, 512)
	&& gv_log_row(t_facts(array('ua' => $ua_short)), gv_state_new(), 'allow', 0, microtime(true))['ua'] === $ua_short
	&& gv_log_row(t_facts(array('ua' => $ua_long)), gv_state_new(), 'allow', 0, microtime(true))['uah'] === substr(md5($ua_long), 0, 12));
t_ok('trust_headers restores the old rule: only a navigation is gated',
	gv_is_gate(t_facts(), true) === true
	&& gv_is_gate(t_facts(array('accept' => '*/*')), true) === false
	&& gv_is_gate(t_facts(array('xrw' => 'XMLHttpRequest')), true) === false);
t_ok('a header-less GET with no token is challenged, not allowed',
	gv_decide(0, false, gv_is_gate(t_facts(array('accept' => '*/*'))), 'm', 60, '') === 'challenge');
t_ok('a hard score blocks a scripted GET that does not ask for HTML',
	gv_decide(60, false, gv_is_gate(t_facts(array('accept' => '*/*'))), 'm', 60, '') === '403');

// Defaults of the keys added with the gate.
$gate_cfg = gv_cfg_defaults(array());
t_ok('trust_headers defaults to off', $gate_cfg['challenge']['trust_headers'] === false);
t_ok('the long-window device budgets and the preview budget have defaults',
	$gate_cfg['limits']['device_hour'] === 400 && $gate_cfg['limits']['device_day'] === 1500
	&& $gate_cfg['limits']['preview'] === 20 && $gate_cfg['limits']['bot_unverified'] === 300
	&& $gate_cfg['limits']['mint'] === 300 && $gate_cfg['challenge']['gate_post'] === false);
t_ok('a config file without them still gets them (old installs keep working)',
	gv_cfg_defaults(array('limits' => array('device' => 7)))['limits']['device_hour'] === 400
	&& gv_cfg_defaults(array('limits' => array('device' => 7)))['limits']['device'] === 7);
t_ok('preview_bots defaults to an empty list and is forced to a list',
	$gate_cfg['preview_bots'] === array() && gv_cfg_defaults(array('preview_bots' => 'x'))['preview_bots'] === array());
t_ok('every default known bot has a suffix list or an AS list to be verified against',
	count(array_diff((require __DIR__ . '/../guard/config.php')['known_bots'],
		array_keys((require __DIR__ . '/../guard/config.php')['bot_suffixes']),
		array_keys((require __DIR__ . '/../guard/config.php')['bot_asns']))) === 0);
$kb_ship = (require __DIR__ . '/../guard/config.php')['known_bots'];
t_ok('Meta crawlers match a default known bot by name; the AI-training crawler meta-externalagent does not',
	gv_match_bot('meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', $kb_ship) === 'meta-webindexer'
	&& gv_match_bot('facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', $kb_ship) === 'facebookexternalhit'
	&& gv_match_bot('facebookcatalog/1.0', $kb_ship) === 'facebookcatalog'
	&& gv_match_bot('meta-externalads/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', $kb_ship) === 'meta-externalads'
	&& gv_match_bot('meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', $kb_ship) === '');
$asn_cfg = gv_cfg_defaults(array());
t_ok('bot_asns: an install whose config file predates it gets Meta = AS32934, and Googlebot stays on reverse DNS',
	gv_bot_asns($asn_cfg, 'meta-webindexer') === array(32934) && gv_bot_asns($asn_cfg, 'facebookexternalhit') === array(32934)
	&& gv_bot_asns($asn_cfg, 'googlebot') === array() && gv_bot_asns($asn_cfg, 'meta-externalagent') === array()
	&& gv_bot_asns(gv_cfg_defaults(array('bot_asns' => 'x')), 'meta-webindexer') === array()
	&& gv_bot_asns(array('bot_asns' => array('x' => array('32934', 0, -1, 'AS1', 4294967296, 7))), 'x') === array(32934, 7));
$ai_ship = (require __DIR__ . '/../guard/config.php')['bot_ranges'];
t_ok('bot_ranges (2026.12.10): config.php and the built-in defaults list the same eight crawlers and URLs, all https; an old config file gets them',
	$ai_ship === gv_cfg_defaults(array())['bot_ranges'] && count($ai_ship) === 8
	&& !array_filter($ai_ship, function ($u) { return strncmp($u, 'https://', 8) !== 0; })
	&& gv_bot_range_url($asn_cfg, 'claudebot') === 'https://claude.com/crawling/bots.json' && gv_bot_range_url($asn_cfg, 'gptbot') === 'https://openai.com/gptbot.json'
	&& gv_bot_range_url($asn_cfg, 'googlebot') === '' && gv_bot_range_url(array('bot_ranges' => array('x' => 'http://a/b')), 'x') === ''
	&& gv_cfg_defaults(array('bot_ranges' => 'x'))['bot_ranges'] === array());
t_ok('bot_ranges: every AI crawler User-Agent matches its own known_bots name, none another one',
	(function () {
		$kb = array('claudebot', 'claude-searchbot', 'claude-user', 'gptbot', 'oai-searchbot', 'chatgpt-user', 'perplexitybot', 'perplexity-user');
		$ua = array('claudebot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
			'claude-searchbot' => 'Mozilla/5.0 (compatible; Claude-SearchBot/1.0; +Claude-SearchBot@anthropic.com)',
			'claude-user' => 'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)',
			'gptbot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot',
			'oai-searchbot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot',
			'chatgpt-user' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot',
			'perplexitybot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
			'perplexity-user' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)');
		foreach ($ua as $n => $u) { if (gv_match_bot($u, $kb) !== $n) { return false; } }
		return true;
	})());
t_ok('a shared cloud / CDN AS (AWS, Azure, Google Cloud, Cloudflare) is never a bot_asns verification, whatever the config says',
	gv_bot_asns(array('bot_asns' => array('x' => array(16509, 14618, 8075, 15169, 396982, 13335, 32934))), 'x') === array(32934)
	&& count(array_intersect(array(16509, 14618, 8075, 15169, 396982, 13335), gv_shared_asns())) === 6
	&& !array_intersect(array(32934), gv_shared_asns()));
$asn_of = function ($ip) { return array('57.141.0.9' => 32934, '173.252.1.2' => 32934, '198.51.100.7' => 64500)[$ip] ?? 0; };
t_ok('ASN verdict: ok inside the AS, bad in another AS, and NEVER ok without the database or for an address it does not know',
	gv_bot_asn_verdict('57.141.0.9', array(32934), true, $asn_of) === 'ok'
	&& gv_bot_asn_verdict('173.252.1.2', array(32934), true, $asn_of) === 'ok'
	&& gv_bot_asn_verdict('198.51.100.7', array(32934), true, $asn_of) === 'bad'
	&& gv_bot_asn_verdict('57.141.0.9', array(32934), false, $asn_of) === ''
	&& gv_bot_asn_verdict('192.0.2.1', array(32934), true, $asn_of) === ''
	&& gv_bot_asn_verdict('', array(32934), true, $asn_of) === ''
	&& gv_bot_asn_verdict('57.141.0.9', array(), true, $asn_of) === '');
// 2026.12.15: a known_bots name that is also in preview_bots is a link preview when its network check fails, never BOT_FAKE.
$pv_ship = require __DIR__ . '/../guard/config.php';
t_ok('gv_bot_is_preview: only a known_bots name that is itself in preview_bots (any case); a name that merely contains one does not count',
	gv_bot_is_preview($pv_ship, 'facebookexternalhit') && gv_bot_is_preview(array('preview_bots' => array('FacebookExternalHit')), 'facebookexternalhit')
	&& !gv_bot_is_preview($pv_ship, 'meta-webindexer') && !gv_bot_is_preview($pv_ship, 'facebookcatalog') && !gv_bot_is_preview($pv_ship, 'googlebot')
	&& !gv_bot_is_preview($pv_ship, '') && !gv_bot_is_preview(array('preview_bots' => array('twitterbot')), 'twitterbot/1.0')
	&& !gv_bot_is_preview(array(), 'facebookexternalhit') && !gv_bot_is_preview(array('preview_bots' => 'facebookexternalhit'), 'facebookexternalhit'));
t_ok('the shipped config keeps facebookexternalhit in known_bots (crawler pass from AS32934) and in preview_bots (link preview from any other network)',
	in_array('facebookexternalhit', $pv_ship['known_bots'], true) && in_array('facebookexternalhit', $pv_ship['preview_bots'], true)
	&& $pv_ship['bot_asns']['facebookexternalhit'] === array(32934)
	&& gv_match_bot('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_11_1) AppleWebKit/601.2.4 (KHTML, like Gecko) Version/9.0.1 Safari/601.2.4 facebookexternalhit/1.1 Facebot Twitterbot/1.0', $pv_ship['known_bots']) === 'facebookexternalhit');
$pv_src = (string)file_get_contents(__DIR__ . '/../guard/guard.php');
$pv_at = strpos($pv_src, "\$asn_verdict === 'bad' && gv_bot_is_preview(\$cfg, \$bot)");
t_ok('gv_run hands a refuted preview name to the link-preview step before the bot pass can mark it BOT_FAKE',
	$pv_at !== false && $pv_at < strpos($pv_src, "\$st['botv'] = 'bad';") && $pv_at > strpos($pv_src, "\$st['rs'][] = 'BOT_ASN_UNKNOWN';")
	&& $pv_at < strpos($pv_src, "// 5b. Link-preview fetchers"));
t_ok('the Google ad and inspection crawlers match a default known bot',
	gv_match_bot('AdsBot-Google (+http://www.google.com/adsbot.html)',
		(require __DIR__ . '/../guard/config.php')['known_bots']) === 'adsbot-google'
	&& gv_match_bot('Mozilla/5.0 (compatible; Google-InspectionTool/1.0;)',
		(require __DIR__ . '/../guard/config.php')['known_bots']) === 'google-inspectiontool');
t_ok('the overlay accepts the new limits and refuses a zero',
	gv_overlay_validate('limits.device_hour', 200) === array(true, 200)
	&& gv_overlay_validate('limits.device_day', 900) === array(true, 900)
	&& gv_overlay_validate('limits.preview', 30) === array(true, 30)
	&& gv_overlay_validate('limits.device_day', 0)[0] === false);
t_ok('the overlay accepts preview_bots and has no key for trust_headers',
	gv_overlay_validate('preview_bots', array('telegrambot'))[0] === true
	&& gv_overlay_validate('challenge.trust_headers', true)[0] === false);

// --------------------------------------------------------------------------
t_section('Static scoring');

$r = gv_score(t_facts(), false);
t_ok('clean full browser scores 0 with no reasons', $r[0] === 0 && $r[1] === array());

$r = gv_score(t_facts(array('ua' => '')), false);
t_ok('empty UA scores 40 as UA_EMPTY', $r[0] === 40 && $r[1] === array('UA_EMPTY'));

$r = gv_score(t_facts(array('ua' => 'python-requests/2.31.0')), false);
t_ok('scripted UA scores 30 as UA_SCRIPT', $r[0] === 30 && $r[1] === array('UA_SCRIPT'));

$r = gv_score(t_facts(array('ua' => 'curl/8.5.0')), false);
t_ok('curl UA scores 30 as UA_SCRIPT', $r[0] === 30 && $r[1] === array('UA_SCRIPT'));

$r = gv_score(t_facts(array('sf' => '')), false);
t_ok('Chrome 126 without Sec-Fetch-Mode scores 20 as NO_SF', $r[0] === 20 && $r[1] === array('NO_SF'));

$r = gv_score(t_facts(array('ua' => 'Mozilla/5.0 (compatible; Chrome/60.0)', 'sf' => '')), false);
t_ok('old Chrome without Sec-Fetch-Mode is not penalised', $r[0] === 0 && $r[1] === array());

$r = gv_score(t_facts(array('al' => '')), false);
t_ok('navigation without Accept-Language scores 15 as NO_AL', $r[0] === 15 && $r[1] === array('NO_AL'));

$r = gv_score(t_facts(array('al' => '', 'accept' => 'application/json')), false);
t_ok('non-navigation without Accept-Language is not penalised', $r[0] === 0 && $r[1] === array());

$r = gv_score(t_facts(array('hc' => 3)), false);
t_ok('fewer than 5 headers scores 15 as FEW_HDR', $r[0] === 15 && $r[1] === array('FEW_HDR'));

$r = gv_score(t_facts(), true);
t_ok('honeypot history scores 40 as HP_HIST', $r[0] === 40 && $r[1] === array('HP_HIST'));

$r = gv_score(t_facts(array('ua' => '', 'al' => '', 'hc' => 2)), false);
t_ok('empty UA plus no Accept-Language plus few headers reaches the block score',
	$r[0] === 70 && $r[1] === array('UA_EMPTY', 'NO_AL', 'FEW_HDR'));

// --------------------------------------------------------------------------
t_section('PHP 8.4+ compatibility');
// A typed parameter with a null default ("array $x = null") is deprecated from
// PHP 8.4 and prints a notice on every request. Only the newest CI job would
// see it; this scan catches it on any PHP.
$cmp_bad = array();
foreach (array_merge(glob(__DIR__ . '/../guard/*.php'), glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php'), glob(__DIR__ . '/*.php'), array(__DIR__ . '/../prepend.php')) as $cmp_f) {
	if (preg_match_all('/function\s+\w+\s*\([^)]*?(?<![?\w])(?:array|string|int|float|bool|callable|iterable|object|[A-Z]\w*)\s+\$\w+\s*=\s*null/i', file_get_contents($cmp_f), $m)) {
		$cmp_bad[] = basename($cmp_f);
	}
}
t_ok('no implicitly nullable typed parameter' . ($cmp_bad ? ' (' . implode(', ', $cmp_bad) . ')' : ''), !$cmp_bad);

t_section('Log storage settings');
t_ok('log storage defaults: no skipped path, 60 days, no cap, 200 MiB floor',
	gv_cfg_defaults(array())['log_skip_paths'] === array() && gv_cfg_defaults(array())['log_retention_days'] === 60
	&& gv_cfg_defaults(array())['log_max_mb'] === 0 && gv_cfg_defaults(array())['log_min_free_mb'] === 200);
t_ok('a hand-edited invalid value falls back to the default',
	gv_cfg_defaults(array('log_retention_days' => 0, 'log_max_mb' => -5, 'log_min_free_mb' => 'lots'))['log_retention_days'] === 60
	&& gv_cfg_defaults(array('log_max_mb' => -5))['log_max_mb'] === 0 && gv_cfg_defaults(array('log_min_free_mb' => 'lots'))['log_min_free_mb'] === 200);
t_ok('the overlay accepts the log settings and refuses a skip of the whole site',
	gv_overlay_validate('log_skip_paths', array('/gv-admin/'))[0] === true && gv_overlay_validate('log_skip_paths', array('/'))[0] === false
	&& gv_overlay_validate('log_retention_days', 0)[0] === false && gv_overlay_validate('log_retention_days', 365)[0] === true
	&& gv_overlay_validate('log_max_mb', 0)[0] === true && gv_overlay_validate('log_min_free_mb', -1)[0] === false);
t_ok('gv_path_has_prefix refuses dot segments and encoded slashes',
	gv_path_has_prefix('/gv-admin/index.php', array('/gv-admin/')) && !gv_path_has_prefix('/gv-admin/../x', array('/gv-admin/'))
	&& !gv_path_has_prefix('/gv-admin%2f..%2fx', array('/gv-admin')) && !gv_path_has_prefix('/other', array('/gv-admin/')));
$ls_dir = sys_get_temp_dir() . '/gv-ls-' . getmypid();
@mkdir($ls_dir);
gv_log_policy(array('skip' => true, 'min_free' => 0));
gv_log(array('a' => 1), $ls_dir); gv_log_outcome(array('o' => 1), $ls_dir);
t_ok('skip policy: gv_log and gv_log_outcome write nothing', glob($ls_dir . '/guard-*.jsonl') === array());
gv_log_policy(array('skip' => false, 'min_free' => 0));
gv_log(array('a' => 1), $ls_dir);
t_ok('policy cleared: the line is written', count(glob($ls_dir . '/guard-*.jsonl')) === 1);
foreach ((array)glob($ls_dir . '/{,.}*', GLOB_BRACE) as $ls_f) { if (is_file($ls_f)) { @unlink($ls_f); } }
@rmdir($ls_dir);

// Log volume: the panel's own prefix, sampling of exempt requests, a bounded wait for the log file lock.
$lv_dir = sys_get_temp_dir() . '/gv-lv-' . getmypid();
@mkdir($lv_dir);
file_put_contents($lv_dir . '/.panel-path', "/gv-admin/\n");
t_ok('log: the panel prefix the panel wrote is read', gv_panel_prefix($lv_dir) === '/gv-admin/');
file_put_contents($lv_dir . '/.panel-path', "/\n");
t_ok('log: a prefix that would leave the whole site out is refused', gv_panel_prefix($lv_dir) === '');
foreach (array('gv-admin/', '/a/../b/', '/x y/', "/a\n/b/", '//') as $lv_bad) {
	file_put_contents($lv_dir . '/.panel-path', $lv_bad);
	t_ok('log: a malformed panel prefix is ignored (' . json_encode($lv_bad) . ')', gv_panel_prefix($lv_dir) === '');
}
@unlink($lv_dir . '/.panel-path');
t_ok('log: no marker file means no prefix', gv_panel_prefix($lv_dir) === '');
t_ok('log: the new settings default to the old behaviour (panel left out, every exempt request logged, 50 ms)',
	gv_cfg_defaults(array())['log_skip_panel'] === true && gv_cfg_defaults(array())['log_sample']['exempt'] === 1.0 && gv_cfg_defaults(array())['log_write_timeout_ms'] === 50);
t_ok('log: hand-edited nonsense falls back to those defaults',
	gv_cfg_defaults(array('log_sample' => array('exempt' => 7), 'log_write_timeout_ms' => 'long'))['log_sample']['exempt'] === 1.0
	&& gv_cfg_defaults(array('log_write_timeout_ms' => 99999))['log_write_timeout_ms'] === 50 && gv_cfg_defaults(array('log_sample' => 'x'))['log_sample']['exempt'] === 1.0);
t_ok('log: the overlay takes the three new settings and refuses out-of-range values',
	gv_overlay_validate('log_sample.exempt', 0.25)[0] === true && gv_overlay_validate('log_sample.exempt', 1.5)[0] === false
	&& gv_overlay_validate('log_write_timeout_ms', 0)[0] === true && gv_overlay_validate('log_write_timeout_ms', 5000)[0] === false
	&& gv_overlay_validate('log_skip_panel', false)[0] === true);
t_ok('retention: a NEW install (the shipped config.php) keeps 30 days; an install whose config.php does not name it still gets 60, so an update changes nobody\'s retention',
	(require __DIR__ . '/../guard/config.php')['log_retention_days'] === 30 && gv_cfg_defaults(array())['log_retention_days'] === 60
	&& gv_cfg_defaults(array('log_retention_days' => 45))['log_retention_days'] === 45);
// log_skip_params (2026.11.42): the shape and the matching of exempt_params, but only the log row is left out.
$sp_cfg = array('log_skip_params' => array('route' => array('newcheckout/shipping/save', 'api/poll')), 'exempt_params_paths' => array('/', '/index.php'));
$sp_f = function ($path, array $params) { return array('path' => $path, 'params' => $params); };
t_ok('log_skip_params: defaults to empty (nothing skipped, no work), is a whitelisted "params" setting, and an empty list skips nothing',
	gv_cfg_defaults(array())['log_skip_params'] === array() && gv_overlay_validate('log_skip_params', array('route' => array('a/b')))[0] === true && gv_overlay_validate('log_skip_params', 'x')[0] === false
	&& !gv_log_params_skipped($sp_f('/index.php', array('route' => 'newcheckout/shipping/save')), array('log_skip_params' => array(), 'exempt_params_paths' => array('/index.php'))));
t_ok('log_skip_params: route => newcheckout/shipping/save skips that route behind /index.php (a prefix match, like exempt_params), not other routes, not a missing or array parameter',
	gv_log_params_skipped($sp_f('/index.php', array('route' => 'newcheckout/shipping/save')), $sp_cfg) && gv_log_params_skipped($sp_f('/', array('route' => 'newcheckout/shipping/save/extra')), $sp_cfg)
	&& gv_log_params_skipped($sp_f('/index.php', array('route' => 'api/poll')), $sp_cfg) && !gv_log_params_skipped($sp_f('/index.php', array('route' => 'newcheckout/shipping')), $sp_cfg)
	&& !gv_log_params_skipped($sp_f('/index.php', array('route' => 'product/product')), $sp_cfg) && !gv_log_params_skipped($sp_f('/index.php', array()), $sp_cfg)
	&& !gv_log_params_skipped($sp_f('/index.php', array('route' => array('newcheckout/shipping/save'))), $sp_cfg));
t_ok('log_skip_params: like exempt_params it counts only on the front controller: the same parameter on an SEO URL is just something the client typed and is still logged',
	!gv_log_params_skipped($sp_f('/product/some-item', array('route' => 'newcheckout/shipping/save')), $sp_cfg));
t_ok('log_skip_params: it matches exactly what gv_is_exempt does with the same list (one definition of "same shape and matching")',
	(function () use ($sp_cfg, $sp_f) { foreach (array(array('/index.php', 'newcheckout/shipping/save'), array('/', 'api/pollx'), array('/x', 'api/poll'), array('/index.php', 'ap')) as $c) { $f = $sp_f($c[0], array('route' => $c[1]));
		if (gv_log_params_skipped($f, $sp_cfg) !== gv_is_exempt($f, array(), $sp_cfg['log_skip_params'], $sp_cfg['exempt_params_paths'])) { return false; } } return true; })()
	&& strpos(file_get_contents(__DIR__ . '/../guard/guard.php'), 'gv_log_params_skipped($f, $cfg)') !== false);
// log_skip_ips: validated like IP-list entries, matched from a compiled cache, free while empty.
$ks_cache = sys_get_temp_dir() . '/gv-logskip-' . getmypid() . '.php';
putenv('GV_LOGSKIP_CACHE=' . $ks_cache);
t_ok('log_skip_ips: addresses and CIDRs, v4 and v6, are accepted and normalised (host bits masked, duplicates dropped)',
	gv_overlay_validate('log_skip_ips', array('203.0.113.7', '203.0.113.5/28', '2001:db8::1', '2001:db8:1::/48', '::ffff:198.51.100.9', '203.0.113.0/28'))
		=== array(true, array('203.0.113.7', '203.0.113.0/28', '2001:db8::1', '2001:db8:1::/48', '198.51.100.9')));
t_ok('log_skip_ips: nonsense, a range that is far too wide, more than 200 entries and a non-list are refused',
	gv_overlay_validate('log_skip_ips', array('not an ip'))[0] === false && gv_overlay_validate('log_skip_ips', array('1.2.3.4/33'))[0] === false
	&& gv_overlay_validate('log_skip_ips', array('0.0.0.0/0'))[0] === false && gv_overlay_validate('log_skip_ips', array('10.0.0.0/7'))[0] === false
	&& gv_overlay_validate('log_skip_ips', array('::/0'))[0] === false && gv_overlay_validate('log_skip_ips', array('2001:db8::/15'))[0] === false
	&& gv_overlay_validate('log_skip_ips', array_map(function ($i) { return '10.0.' . intdiv($i, 250) . '.' . ($i % 250 + 1); }, range(0, 200)))[0] === false
	&& gv_overlay_validate('log_skip_ips', array_map(function ($i) { return '10.0.' . intdiv($i, 250) . '.' . ($i % 250 + 1); }, range(0, 199)))[0] === true
	&& gv_overlay_validate('log_skip_ips', 'x')[0] === false && gv_overlay_validate('log_skip_ips', array(' ', '1.2.3.4%eth0'))[0] === false);
$ks_list = array('203.0.113.0/28', '198.51.100.9', '2001:db8:1::/48');
t_ok('log_skip_ips: an empty list is free (no cache file is read or written)', gv_ip_log_skipped('203.0.113.1', array()) === false && !is_file($ks_cache));
t_ok('log_skip_ips: the operator\'s /28 matches, its neighbours do not; IPv6 and an IPv4-mapped address match their entries',
	gv_ip_log_skipped('203.0.113.1', $ks_list) && gv_ip_log_skipped('203.0.113.15', $ks_list) && !gv_ip_log_skipped('203.0.113.16', $ks_list) && !gv_ip_log_skipped('203.0.112.255', $ks_list)
	&& gv_ip_log_skipped('198.51.100.9', $ks_list) && !gv_ip_log_skipped('198.51.100.10', $ks_list) && gv_ip_log_skipped('2001:db8:1:ffff::5', $ks_list)
	&& !gv_ip_log_skipped('2001:db8:2::1', $ks_list) && gv_ip_log_skipped('::ffff:198.51.100.9', $ks_list) && !gv_ip_log_skipped('not-an-ip', $ks_list) && !gv_ip_log_skipped('', $ks_list));
t_ok('log_skip_ips: the compiled list is cached in a file together with the list it was built from', is_file($ks_cache) && (include $ks_cache)['list'] === $ks_list);
@unlink($ks_cache);
putenv('GV_LOGSKIP_CACHE');
(function () {
	// The real request flow (gv_run in a child process): a skipped client is decided but not logged, the others are.
	$d = sys_get_temp_dir() . '/gv-ksrun-' . getmypid();
	@mkdir($d . '/logs', 0775, true);
	file_put_contents($d . '/cfg.php', "<?php return array('secret' => 'CHANGE_ME', 'log_dir' => " . var_export($d . '/logs', true) . ", 'log_skip_ips' => array('203.0.113.0/28'), 'redis' => array('port' => 1, 'timeout' => 0.01));");
	file_put_contents($d . '/run.php', "<?php define('GV_BOOT', 1); define('GV_NO_AUTORUN', 1); require " . var_export(dirname(__DIR__) . '/guard/guard.php', true) . ";\n"
		. "\$_SERVER = array('REMOTE_ADDR' => \$argv[1], 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/p', 'HTTP_USER_AGENT' => 'Mozilla/5.0 test', 'HTTP_ACCEPT' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'en');\ngv_run(microtime(true));\n");
	foreach (array('203.0.113.9', '203.0.113.99', '198.51.100.1') as $ip) {
		shell_exec('GV_CONFIG=' . escapeshellarg($d . '/cfg.php') . ' GV_LOGSKIP_CACHE=' . escapeshellarg($d . '/skip.php') . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($d . '/run.php') . ' ' . $ip . ' 2>&1');
	}
	$ips = array();
	foreach ((array)glob($d . '/logs/guard-*.jsonl') as $f) { foreach (file($f) as $l) { $r = json_decode($l, true); if (is_array($r)) { $ips[] = $r['ip']; } } }
	t_ok('log_skip_ips: in the real request flow the skipped client is not logged and the others are (' . implode(',', $ips) . ')', $ips === array('203.0.113.99', '198.51.100.1') && is_file($d . '/skip.php'));
	foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)glob($d . '/logs/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($d . '/logs'); @rmdir($d);
})();
t_ok('log_skip_ips: defaults to none and hand-edited junk becomes none', gv_cfg_defaults(array())['log_skip_ips'] === array() && gv_cfg_defaults(array('log_skip_ips' => 'x'))['log_skip_ips'] === array());
t_ok('log: exempt sampling is all / none / a share', gv_exempt_sampled_out(1.0, 0.99) === false && gv_exempt_sampled_out(0.0, 0.0) === true
	&& gv_exempt_sampled_out(0.1, 0.05) === false && gv_exempt_sampled_out(0.1, 0.5) === true);
gv_log_policy(array('skip' => false, 'min_free' => 0, 'timeout_ms' => 50));
// A second process holds the log file's lock for three seconds: the append must give up after its timeout, drop the row and count it.
$lv_file = $lv_dir . '/guard-' . date('Ymd') . '.jsonl';
touch($lv_file);
$lv_child = proc_open(array(PHP_BINARY, '-r', '$h = fopen($argv[1], "ab"); flock($h, LOCK_EX); echo "locked\n"; fflush(STDOUT); sleep(3);', $lv_file),
	array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $lv_pipes);
if (is_resource($lv_child) && trim((string)fgets($lv_pipes[1])) === 'locked') {
	gv_log_policy(array('timeout_ms' => 30));
	$lv_t = microtime(true);
	gv_log(array('row' => 'while-locked'), $lv_dir);
	$lv_ms = (microtime(true) - $lv_t) * 1000;
	t_ok('log: a busy log file holds the request for about the timeout, not until the lock is free (' . (int)$lv_ms . ' ms)', $lv_ms < 1000);
	t_ok('log: the row that could not be written is dropped, not queued', trim((string)file_get_contents($lv_file)) === '');
	t_ok('log: the drop is counted in guard-errors.log', is_file($lv_dir . '/guard-errors.log') && strpos((string)file_get_contents($lv_dir . '/guard-errors.log'), 'log_write_timeout') !== false);
	proc_close($lv_child);
	gv_log(array('row' => 'after'), $lv_dir);
	t_ok('log: once the lock is free the next row is written again', strpos((string)file_get_contents($lv_file), '"after"') !== false);
} else {
	t_skip('log: a busy log file holds the request for about the timeout', 'cannot start a child PHP');
}
gv_log_policy(array('timeout_ms' => 50));
foreach ((array)glob($lv_dir . '/{,.}*', GLOB_BRACE) as $lv_f) { if (is_file($lv_f)) { @unlink($lv_f); } }
@rmdir($lv_dir);

t_section('Every PHP file under scripts/ refuses a web request');
// scripts/.htaccess says every script refuses a web request on its own; gen-reason-docs.php did not (it overwrote docs/14-REASON-CODES.md as
// the web user). Static: each file names the SAPI before it does anything. Dynamic: each guarded file is requested through PHP's built-in
// web server and answers nothing; docs/14-REASON-CODES.md is untouched. (dev-router.php and config.dev.php exist for the built-in server.)
$sc_files = glob(__DIR__ . '/*.php');
$sc_unguarded = array();
foreach ($sc_files as $sc_f) {
	$head = implode("\n", array_slice(file($sc_f), 0, 40));
	if (strpos($head, 'PHP_SAPI') === false && strpos($head, "defined('GV_BOOT')") === false) { $sc_unguarded[] = basename($sc_f); }
}
t_ok('every script names the SAPI (or GV_BOOT) in its first lines: ' . count($sc_files) . ' files' . ($sc_unguarded ? ', unguarded: ' . implode(' ', $sc_unguarded) : ''), !$sc_unguarded);
$sc_docs = dirname(__DIR__) . '/docs/14-REASON-CODES.md';
$sc_before = array(filemtime($sc_docs), md5_file($sc_docs));
$sc_port = (int)(getenv('GV_TEST_PORT') ?: 18700 + (getmypid() % 200));      // scripts/test-all.sh gives every suite its own ports
$sc_srv = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $sc_port, '-t', __DIR__), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $sc_pipes);
$sc_up = false;
for ($i = 0; $i < 30 && is_resource($sc_srv); $i++) {
	$sock = @fsockopen('127.0.0.1', $sc_port, $en, $es, 0.2);
	if ($sock) { fclose($sock); $sc_up = true; break; }
	usleep(100000);
}
if ($sc_up) {
	$sc_bad = array();
	foreach ($sc_files as $sc_f) {
		$n = basename($sc_f);
		if (in_array($n, array('dev-router.php', 'config.dev.php'), true)) { continue; }
		$ctx = stream_context_create(array('http' => array('timeout' => 20, 'ignore_errors' => true)));
		$body = @file_get_contents('http://127.0.0.1:' . $sc_port . '/' . $n, false, $ctx);
		if ($body === false || trim($body) !== '') { $sc_bad[] = $n; }
	}
	clearstatcache();
	t_ok('a web request to any script prints nothing' . ($sc_bad ? ' (not refused: ' . implode(' ', $sc_bad) . ')' : ''), !$sc_bad);
	t_ok('...and gen-reason-docs.php did not rewrite docs/14-REASON-CODES.md', $sc_before === array(filemtime($sc_docs), md5_file($sc_docs)));
} else {
	t_skip('a web request to any script prints nothing', 'the built-in server did not start');
}
if (is_resource($sc_srv)) { proc_terminate($sc_srv); proc_close($sc_srv); }

t_section('Audit fixes (PR J): guard');

// SEC-10: query-string redaction
$rq = gv_cfg_defaults(array())['log_redact_params'];
t_ok('SEC-10: the value of a sensitive parameter is replaced by ***, the rest of the query is kept as it was',
	gv_redact_query('page=2&token=abc123&sort=asc', $rq) === 'page=2&token=***&sort=asc'
	&& gv_redact_query('email=a%40b.ir&mobile=0912&q=shoes', $rq) === 'email=***&mobile=***&q=shoes');
t_ok('SEC-10: names match case-insensitively, URL-encoded and as name[..]; a parameter without a value and a different name are left alone',
	gv_redact_query('TOKEN=x&to%6Ben=y&pass[]=z&user[password]=w&password&passwordx=ok', $rq) === 'TOKEN=***&to%6Ben=***&pass[]=***&user[password]=w&password&passwordx=ok');
t_ok('SEC-10: the shipped list has the audit\'s names; log_redact_params is configurable (overlay type names) and an empty list redacts nothing',
	count(array_diff(array('token', 'key', 'password', 'pass', 'pwd', 'secret', 'code', 'authority', 'refid', 'resnum', 'trackingcode', 'email', 'mobile', 'phone'), $rq)) === 0
	&& gv_overlay_validate('log_redact_params', array('Coupon', 'sid'))[1] === array('coupon', 'sid') && gv_overlay_validate('log_redact_params', array('bad name'))[0] === false
	&& gv_redact_query('token=abc', array()) === 'token=abc');
$rf = t_facts(array('query' => 'authority=A00000123&page=3'));
$rrow = gv_log_row($rf, gv_state_new(), 'allow', 0, microtime(true));
t_ok('SEC-10: the logged q field is redacted by default and still capped at 100 characters', $rrow['q'] === 'authority=***&page=3'
	&& strlen(gv_log_row(t_facts(array('query' => str_repeat('a=1&', 60))), gv_state_new(), 'allow', 0, microtime(true))['q']) === 100);

// SEC-7: X-Forwarded-Proto only from a listed proxy / CDN
$xs = array('REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https');
$xc = gv_cfg_defaults(array('cdn_ranges' => array('198.51.100.0/24')));
t_ok('SEC-7: any client can send X-Forwarded-Proto; from an address outside cdn_ranges it is ignored (no Secure cookie, no challenge loop)', gv_facts($xs, array(), array(), $xc)['https'] === false);
$xs['REMOTE_ADDR'] = '198.51.100.7';
t_ok('SEC-7: ...from a listed proxy it counts, and a real HTTPS request is HTTPS whoever sent it',
	gv_facts($xs, array(), array(), $xc)['https'] === true && gv_facts(array('REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on'), array(), array(), $xc)['https'] === true
	&& gv_facts(array('REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'), array(), array(), gv_cfg_defaults(array()))['https'] === false);

// LOG-9: honeypot defaults and validation (the keys themselves are tested end to end in redis-selftest.php)
t_ok('LOG-9: honeypot_ip_ttl defaults to one hour, a nonsense value falls back, the overlay takes 60..604800',
	gv_cfg_defaults(array())['honeypot_ip_ttl'] === 3600 && gv_cfg_defaults(array('honeypot_ip_ttl' => 0))['honeypot_ip_ttl'] === 3600 && gv_cfg_defaults(array('honeypot_ip_ttl' => '7200'))['honeypot_ip_ttl'] === 7200
	&& gv_overlay_validate('honeypot_ip_ttl', 30)[0] === false && gv_overlay_validate('honeypot_ip_ttl', 900)[0] === true);

// SEC-2: the panel's runtime data directory
$dd = sys_get_temp_dir() . '/gv-data-' . getmypid();
$od = $dd . '-old';
@mkdir($od, 0775, true);
file_put_contents($od . '/users.json', '{"users":[{"username":"old"}]}');
file_put_contents($od . '/audit.jsonl', "{\"event\":\"old\"}\n");
putenv('GV_PANEL_OLD=' . $od);
putenv('GV_PANEL_DATA=' . $dd);
$dp = gv_panel_data_path('users.json');
t_ok('SEC-2: the first use creates the data directory (0700, with a deny .htaccess), copies the old files in and leaves the old copies where they were',
	$dp === $dd . '/users.json' && is_file($dd . '/users.json') && file_get_contents($dd . '/users.json') === '{"users":[{"username":"old"}]}' && is_file($dd . '/audit.jsonl') && is_file($dd . '/.htaccess')
	&& (fileperms($dd) & 0777) === 0700 && is_file($od . '/users.json') && is_file($dd . '/.migrated'));
file_put_contents($dd . '/users.json', '{"users":[{"username":"changed"}]}');
gv_panel_data_migrate($dd);
t_ok('SEC-2: the migration is idempotent and never overwrites a newer file in the new place', file_get_contents($dd . '/users.json') === '{"users":[{"username":"changed"}]}' && is_file($od . '/users.json'));
$mv = trim((string)file_get_contents(dirname(__DIR__) . '/VERSION'));
file_put_contents($dd . '/.migrated', "2026.01.01\n");
gv_panel_data_migrate($dd);
t_ok('SEC-2: a LATER release removes the old copies (password hashes must not stay in panel/); the new files stay', !is_file($od . '/users.json') && !is_file($od . '/audit.jsonl') && is_file($dd . '/users.json')
	&& trim(file_get_contents($dd . '/.migrated')) === $mv);
putenv('GV_PANEL_DATA=/proc/nonexistent/panel-data');
file_put_contents($od . '/users.json', '{"users":[]}');
t_ok('SEC-2: when the data directory cannot be created the OLD location is used (read and write), so the panel keeps working', gv_panel_data_path('users.json') === $od . '/users.json');
putenv('GV_PANEL_DATA');
putenv('GV_PANEL_OLD');
t_ok('SEC-2: by default the directory is <install>/data/panel (outside panel/, the published one) and panel_data_dir moves it', strpos(gv_panel_data_dir(), '/data/panel') !== false
	&& strpos(gv_panel_data_dir(), '/panel/') === false && gv_cfg_defaults(array())['panel_data_dir'] === '');
foreach (array($dd, $od) as $x) { foreach ((array)glob($x . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($x); }
putenv('GV_PANEL_DATA');

t_section('Exemptions and known bots');

$ex = array('/internal-cron.php', '/rest/');
t_ok('exact exempt path matches', gv_is_exempt(t_facts(array('path' => '/internal-cron.php')), $ex, array()) === true);
t_ok('exempt path prefix matches', gv_is_exempt(t_facts(array('path' => '/rest/v2/posts')), $ex, array()) === true);
t_ok('other path is not exempt', gv_is_exempt(t_facts(array('path' => '/shop')), $ex, array()) === false);

$ep = array('route' => array('payment/', 'api/'));
t_ok('exempt param prefix matches',
	gv_is_exempt(t_facts(array('params' => array('route' => 'payment/callback'))), array(), $ep) === true);
t_ok('other param value is not exempt',
	gv_is_exempt(t_facts(array('params' => array('route' => 'product/product'))), array(), $ep) === false);

$bots = array('googlebot', 'bingbot');
t_ok('googlebot UA matches', gv_match_bot('Mozilla/5.0 (compatible; Googlebot/2.1)', $bots) === 'googlebot');
t_ok('browser UA does not match a bot', gv_match_bot(t_facts()['ua'], $bots) === '');
t_ok('empty UA does not match a bot', gv_match_bot('', $bots) === '');

// --------------------------------------------------------------------------
t_section('RESP serialization');

t_ok('gv_resp_encode produces the exact RESP byte string',
	gv_resp_encode(array('INCR', 'gv:x')) === "*2\r\n\$4\r\nINCR\r\n\$4\r\ngv:x\r\n");
t_ok('gv_resp_encode handles three arguments',
	gv_resp_encode(array('SETEX', 'gv:hp:1.2.3.4', '1')) === "*3\r\n\$5\r\nSETEX\r\n\$13\r\ngv:hp:1.2.3.4\r\n\$1\r\n1\r\n");

// --------------------------------------------------------------------------
t_section('Redis degraded mode');

$t = microtime(true);
$conn = gv_redis_connect(array('host' => '127.0.0.1', 'port' => (int)(getenv('GV_TEST_PORT') ?: 63983) + 16, 'timeout' => 0.05, 'breaker_ttl' => 0));
$took = microtime(true) - $t;
t_ok('connect to a closed port returns false', $conn === false);
t_ok('connect to a closed port fails in under 0.2 s (took '
	. number_format($took, 4) . ' s)', $took < 0.2);
t_ok('commands on a false connection return false', gv_redis_cmd(false, array('PING')) === false);
t_ok('counter bump on a false connection returns 0', gv_bump(false, 'gv:x', 60) === 0);

// --------------------------------------------------------------------------
t_section('Logger');

$tmp = sys_get_temp_dir() . '/gv-selftest-' . getmypid();
$facts = t_facts(array('referer' => 'https://example.com/a/b?c=d'));
$state = array('tok' => 'v', 'dev' => 'abc123', 'sc' => 15, 'rs' => array('FEW_HDR'),
	'cd' => 1, 'ciu' => 2, 'ci' => 3, 'rd' => 0, 'hp' => 0, 'bot' => '',
	'botv' => 'ok', 'rep' => -20, 'ml' => 30, 'clf' => 12, 'esc' => 15,
	'hold' => 0, 'ovr' => '');
gv_log(gv_log_row($facts, $state, 'allow', 0, microtime(true) - 0.01), $tmp);

$file = $tmp . '/guard-' . date('Ymd') . '.jsonl';
t_ok('log file was created', is_file($file));

$lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array();
t_ok('log file holds exactly one line', count($lines) === 1);

$row = count($lines) === 1 ? json_decode($lines[0], true) : null;
t_ok('log line is valid JSON', is_array($row));

$schema = array('v', 'rid', 'ts', 'ip', 'ua', 'uah', 'm', 'p', 'q', 'aj', 'nav', 'gate', 'tok',
	'dev', 'sf', 'al', 'hc', 'sc', 'esc', 'rs', 'cd', 'cdh', 'cdd', 'ciu', 'ci', 'rd', 'hp', 'bot',
	'ref', 'botv', 'rep', 'ml', 'clf', 'hold', 'ovr', 'act', 'sh', 'ms');
t_ok('log line carries every schema key in order', is_array($row) && array_keys($row) === $schema);
t_ok('referer is reduced to its host', is_array($row) && $row['ref'] === 'example.com');
t_ok('navigation and ajax flags are recorded',
	is_array($row) && $row['nav'] === 1 && $row['aj'] === 0);
t_ok('guard wall time is recorded', is_array($row) && $row['ms'] >= 10 && $row['ms'] < 1000);

t_ok('phase 2 verdicts appear in the log row',
	is_array($row) && $row['botv'] === 'ok' && $row['rep'] === -20 && $row['ml'] === 30);
t_ok('static and effective scores are both logged',
	is_array($row) && $row['sc'] === 15 && $row['esc'] === 15);
t_ok('phase 3 fields appear in the log row',
	is_array($row) && $row['clf'] === 12 && $row['hold'] === 0 && $row['ovr'] === '');

if (is_file($file)) { @unlink($file); }
if (is_dir($tmp)) { @rmdir($tmp); }

// --------------------------------------------------------------------------
t_section('Phase 2 score folding (shadow-first)');

$shadow_cfg = gv_cfg_defaults(array());
t_ok('signals default to off', $shadow_cfg['signals']['reputation'] === false
	&& $shadow_cfg['signals']['ml'] === false);
t_ok('ml_weight defaults to 0.4', $shadow_cfg['ml_weight'] === 0.4);
t_ok('bot_suffixes defaults cover googlebot and bingbot',
	isset($shadow_cfg['bot_suffixes']['googlebot'])
	&& isset($shadow_cfg['bot_suffixes']['bingbot']));
t_ok('a phase 1 config without signals still merges cleanly',
	gv_cfg_defaults(array('secret' => 'x'))['signals']['ml'] === false);

// Rounding must not depend on the PHP version (8.4 removed round()'s pre-rounding).
t_ok('gv_round_int: 0.7 * 85 is 60, not 59 (binary noise below .5)', gv_round_int(0.7 * 85) === 60);
t_ok('gv_round_int: the boundaries that differ between PHP versions',
	gv_round_int(50 * 0.29) === 15 && gv_round_int(90 * 0.35) === 32 && gv_round_int(25 * 0.58) === 15 && gv_round_int(45 * 0.70) === 32);
t_ok('gv_round_int: halves go away from zero', gv_round_int(0.5) === 1 && gv_round_int(1.5) === 2 && gv_round_int(-0.5) === -1 && gv_round_int(-1.5) === -2);
t_ok('gv_round_int: ordinary values', gv_round_int(59.4) === 59 && gv_round_int(59.6) === 60 && gv_round_int(0) === 0 && gv_round_int(-59.4) === -59);
$rnd_cfg = array('signals' => array('reputation' => false, 'ml' => true, 'clf' => false), 'ml_weight' => 0.7, 'clf_weight' => 0.5);
t_ok('effective score: ml level 85 at weight 0.7 reaches 60 on every PHP version', gv_effective_score(0, 0, 85, -1, $rnd_cfg) === 60);
t_ok('with signals off a positive reputation does not move the score',
	gv_effective_score(20, 60, -1, -1, $shadow_cfg) === 20);
t_ok('with signals off an anomaly level does not move the score',
	gv_effective_score(20, 0, 100, -1, $shadow_cfg) === 20);
t_ok('with signals off effective equals static even with both verdicts',
	gv_effective_score(20, 60, 100, -1, $shadow_cfg) === 20);

$on_cfg = gv_cfg_defaults(array('signals' => array('reputation' => true, 'ml' => true)));
t_ok('with reputation on a positive verdict is added',
	gv_effective_score(20, 45, -1, -1, $on_cfg) === 65);
t_ok('with reputation on a negative verdict rescues the score',
	gv_effective_score(30, -20, -1, -1, $on_cfg) === 10);
t_ok('with ml on the level scales by ml_weight',
	gv_effective_score(20, 0, 80, -1, $on_cfg) === 52);
t_ok('an ml level of -1 means no verdict and contributes nothing',
	gv_effective_score(20, 0, -1, -1, $on_cfg) === 20);
t_ok('an ml level of 0 is a real verdict and contributes zero',
	gv_effective_score(20, 0, 0, -1, $on_cfg) === 20);
t_ok('both signals fold together',
	gv_effective_score(10, 30, 50, -1, $on_cfg) === 60);

$rep_only = gv_cfg_defaults(array('signals' => array('reputation' => true)));
t_ok('one toggle on does not enable the other',
	gv_effective_score(20, 10, 100, -1, $rep_only) === 30);

$weighted = gv_cfg_defaults(array('signals' => array('ml' => true), 'ml_weight' => 1.0));
t_ok('ml_weight is honoured', gv_effective_score(0, 0, 70, -1, $weighted) === 70);

// --- classifier signal ----------------------------------------------------
t_ok('clf defaults to off', $shadow_cfg['signals']['clf'] === false);
t_ok('clf_weight defaults to 0.5', $shadow_cfg['clf_weight'] === 0.5);
t_ok('with clf off a classifier level does not move the score',
	gv_effective_score(20, 0, -1, 100, $shadow_cfg) === 20);

$clf_cfg = gv_cfg_defaults(array('signals' => array('clf' => true)));
t_ok('with clf on the level scales by clf_weight',
	gv_effective_score(20, 0, -1, 80, $clf_cfg) === 60);
t_ok('a clf level of -1 means no verdict and contributes nothing',
	gv_effective_score(20, 0, -1, -1, $clf_cfg) === 20);
t_ok('a clf level of 0 is a real verdict and contributes zero',
	gv_effective_score(20, 0, -1, 0, $clf_cfg) === 20);
t_ok('clf alone does not enable the other signals',
	gv_effective_score(20, 40, 100, 0, $clf_cfg) === 20);

$all_on = gv_cfg_defaults(array('signals' => array(
	'reputation' => true, 'ml' => true, 'clf' => true)));
t_ok('all three signals fold together',
	gv_effective_score(10, 20, 50, 40, $all_on) === 70);
t_ok('with every signal on and no verdicts the score is untouched',
	gv_effective_score(25, 0, -1, -1, $all_on) === 25);
t_ok('clf_weight is honoured',
	gv_effective_score(0, 0, -1, 60, gv_cfg_defaults(array(
		'signals' => array('clf' => true), 'clf_weight' => 1.0))) === 60);
t_ok('a classifier level can flip a borderline device once enabled',
	gv_decide(gv_effective_score(40, 0, -1, 50, $clf_cfg), false, true, 'v', 60, '') === '403'
	&& gv_decide(gv_effective_score(40, 0, -1, 50, $shadow_cfg), false, true, 'v', 60, '') === 'allow');

// --------------------------------------------------------------------------
t_section('Phase 4 request id and outcome capture');

$rid = gv_rid();
t_ok('gv_rid returns 12 hex characters',
	is_string($rid) && strlen($rid) === 12 && ctype_xdigit($rid));
$rids = array();
for ($i = 0; $i < 5000; $i++) { $rids[gv_rid()] = 1; }
t_ok('gv_rid is unique across 5000 calls', count($rids) === 5000);

t_ok('capture_outcomes defaults to false',
	gv_cfg_defaults(array())['capture_outcomes'] === false);
t_ok('a phase 1-3 config without capture_outcomes still merges',
	gv_cfg_defaults(array('secret' => 'x'))['capture_outcomes'] === false);

// gv_declared_length reads headers_list(), which is empty under CLI, so the
// parsing itself is tested through the same helper the function uses.
t_ok('an absent Content-Length yields null', gv_declared_length() === null);
t_ok('gv_request_ms returns null without REQUEST_TIME_FLOAT',
	!isset($_SERVER['REQUEST_TIME_FLOAT']) ? gv_request_ms() === null : true);

// The decision line now carries the schema version and the correlation id.
$rid_facts = t_facts(array('rid' => $rid));
$rid_state = array('tok' => 'm', 'dev' => '', 'sc' => 0, 'rs' => array(),
	'cd' => 0, 'ciu' => 0, 'ci' => 0, 'rd' => 0, 'hp' => 0, 'bot' => '',
	'botv' => '', 'rep' => 0, 'ml' => -1, 'clf' => -1, 'esc' => 0,
	'hold' => 0, 'ovr' => '');
$rid_row = gv_log_row($rid_facts, $rid_state, 'allow', 0, microtime(true));
$rid_keys = array_keys($rid_row);
t_ok('the decision line starts with v then rid then ts',
	array_slice($rid_keys, 0, 3) === array('v', 'rid', 'ts'));
t_ok('the schema version is 5', $rid_row['v'] === 5);
t_ok('a hand-built state without the schema 5 keys logs them as 0',
	$rid_row['gate'] === 0 && $rid_row['cdh'] === 0 && $rid_row['cdd'] === 0);
t_ok('the decision line carries the request id', $rid_row['rid'] === $rid);
t_ok('a facts array without a rid still logs cleanly',
	gv_log_row(t_facts(), $rid_state, 'allow', 0, microtime(true))['rid'] === '');

// The outcome row shape, written through the real writer.
$out_dir = sys_get_temp_dir() . '/gv-selftest-out-' . getmypid();
$out_row = array('o' => 1, 'rid' => $rid, 'st' => 404, 'by' => 1183,
	'dur' => 38.4, 'ts' => round(microtime(true), 3));
gv_log_outcome($out_row, $out_dir);
$out_file = $out_dir . '/guard-' . date('Ymd') . '.jsonl';
t_ok('gv_log_outcome writes to the same daily file', is_file($out_file));
$out_lines = is_file($out_file) ? file($out_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array();
t_ok('the outcome writer appended exactly one line', count($out_lines) === 1);
$out_back = count($out_lines) === 1 ? json_decode($out_lines[0], true) : null;
t_ok('the outcome line is valid JSON', is_array($out_back));
t_ok('the outcome line has exactly the six documented keys in order',
	is_array($out_back) && array_keys($out_back) === array('o', 'rid', 'st', 'by', 'dur', 'ts'));
t_ok('the outcome line round-trips its values',
	is_array($out_back) && $out_back['o'] === 1 && $out_back['rid'] === $rid
	&& $out_back['st'] === 404 && $out_back['by'] === 1183 && $out_back['dur'] === 38.4);

gv_log_outcome(array('o' => 1, 'rid' => $rid, 'st' => 200, 'by' => null,
	'dur' => null, 'ts' => round(microtime(true), 3)), $out_dir);
$out_lines = file($out_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$null_back = json_decode($out_lines[1], true);
t_ok('an undeclared length is logged as null, never guessed',
	is_array($null_back) && array_key_exists('by', $null_back) && $null_back['by'] === null);
t_ok('a missing duration is logged as null',
	is_array($null_back) && $null_back['dur'] === null);

t_ok('an unwritable outcome directory fails silently',
	gv_log_outcome($out_row, '/proc/nonexistent/gv') === null);
t_ok('an empty outcome directory fails silently',
	gv_log_outcome($out_row, '') === null);
if (is_file($out_file)) { @unlink($out_file); }
if (is_dir($out_dir)) { @rmdir($out_dir); }

// --------------------------------------------------------------------------
t_section('Phase 4 capture safety (static analysis of guard/outcome.php)');

// Tokenise the capture file and inspect ONLY the shutdown closure body.
//
// Scoping matters twice over: comments and string literals are stripped, so the
// notes that MENTION these traps do not trip the check while a real call would;
// and the file-level `if (!defined('GV_BOOT')) { http_response_code(404); exit; }`
// guard that every guard/*.php carries is correctly excluded, because it can
// only run when the file is fetched directly over the web - a context in which
// there is no application response to protect.
$cap_src = file_get_contents(__DIR__ . '/../guard/outcome.php');
$cap_all = token_get_all($cap_src);

$closure_start = -1;
foreach ($cap_all as $index => $tk) {
	if (is_array($tk) && $tk[0] === T_STRING
		&& strtolower($tk[1]) === 'register_shutdown_function') {
		$closure_start = $index;
		break;
	}
}
t_ok('the shutdown closure was located for inspection', $closure_start >= 0);

// Collect the closure body: from its opening brace to the matching close.
$cap_code = array();
if ($closure_start >= 0) {
	$depth = 0;
	$started = false;
	for ($i = $closure_start; $i < count($cap_all); $i++) {
		$tk = $cap_all[$i];
		$text = is_array($tk) ? $tk[1] : $tk;
		if ($text === '{') { $depth++; $started = true; }
		if ($started) {
			if (is_array($tk)) {
				if ($tk[0] !== T_COMMENT && $tk[0] !== T_DOC_COMMENT
					&& $tk[0] !== T_INLINE_HTML && $tk[0] !== T_CONSTANT_ENCAPSED_STRING) {
					$cap_code[] = array('t' => $tk[0], 's' => $tk[1]);
				}
			} else {
				$cap_code[] = array('t' => null, 's' => $tk);
			}
		}
		if ($text === '}') {
			$depth--;
			if ($started && $depth === 0) { break; }
		}
	}
}
t_ok('the closure body is non-trivial and balanced', count($cap_code) > 20);

$cap_names = array();
foreach ($cap_code as $tk) {
	if ($tk['t'] === T_STRING || $tk['t'] === T_ECHO || $tk['t'] === T_PRINT
		|| $tk['t'] === T_EXIT) {
		$cap_names[] = strtolower($tk['s']);
	}
}

$forbidden = array('echo', 'print', 'print_r', 'var_dump', 'printf', 'vprintf',
	'header', 'header_remove', 'setcookie', 'setrawcookie', 'ob_start',
	'ob_end_flush', 'ob_end_clean', 'ob_flush', 'ob_get_clean', 'flush',
	'exit', 'die', 'readfile', 'fpassthru', 'passthru');
$hits = array();
foreach ($forbidden as $bad) {
	if (in_array($bad, $cap_names, true)) { $hits[] = $bad; }
}
t_ok('the shutdown closure calls nothing that can touch the response'
	. (count($hits) ? ' (found: ' . implode(', ', $hits) . ')' : ''), count($hits) === 0);

// http_response_code is allowed only as a READ, with no argument.
$writes_status = false;
for ($i = 0; $i < count($cap_code); $i++) {
	if ($cap_code[$i]['t'] !== T_STRING) { continue; }
	if (strtolower($cap_code[$i]['s']) !== 'http_response_code') { continue; }
	// The next two significant tokens must be exactly '(' and ')'.
	$next = array();
	for ($j = $i + 1; $j < count($cap_code) && count($next) < 2; $j++) {
		if ($cap_code[$j]['t'] === T_WHITESPACE) { continue; }
		$next[] = $cap_code[$j]['s'];
	}
	if ($next !== array('(', ')')) { $writes_status = true; }
}
t_ok('http_response_code is only ever read, never written', $writes_status === false);
t_ok('the closure does read the status code', in_array('http_response_code', $cap_names, true));
t_ok('the closure writes exactly one log line',
	count(array_keys($cap_names, 'gv_log_outcome', true)) === 1);

t_ok('the capture file registers exactly one shutdown function',
	substr_count($cap_src, 'register_shutdown_function(') === 1);
t_ok('the shutdown closure captures by value, never by reference',
	strpos($cap_src, 'use (&') === false);
t_ok('the shutdown closure body is wrapped in a catch-all',
	preg_match('/register_shutdown_function\(function \(\) use \([^)]*\) \{\s*try \{/', $cap_src) === 1);
t_ok('the capture file catches Throwable, not just Exception',
	strpos($cap_src, 'catch (\\Throwable $e)') !== false);
t_ok('the capture file never buffers the response',
	strpos(implode(' ', $cap_names), 'ob_') === false);

// The hook must be armed on every gv_run path that returns, and on none that
// exits. Checked structurally against the source rather than by inspection.
$run_src = file_get_contents(__DIR__ . '/../guard/guard.php');
$run_body = substr($run_src, strpos($run_src, 'function gv_run('));
$run_lines = explode("\n", $run_body);
$armed_returns = 0;
$bare_returns = 0;
$armed_exits = 0;
for ($i = 0; $i < count($run_lines); $i++) {
	$line = trim($run_lines[$i]);
	if (strpos($line, 'gv_arm_outcome(') === 0) {
		$after = isset($run_lines[$i + 1]) ? trim($run_lines[$i + 1]) : '';
		if (strpos($after, 'return;') === 0) { $armed_returns++; }
		if (strpos($after, 'exit;') === 0) { $armed_exits++; }
		continue;
	}
	if (strpos($line, 'return;') === 0) {
		$before = $i > 0 ? trim($run_lines[$i - 1]) : '';
		if (strpos($before, 'gv_arm_outcome(') !== 0) { $bare_returns++; }
	}
}
t_ok('every return path in gv_run arms outcome capture (' . $armed_returns . ' armed)',
	$armed_returns === 9 && $bare_returns === 0);   // 9: the staff bypass (2026.12.05)
t_ok('no exit path arms outcome capture', $armed_exits === 0);

// --------------------------------------------------------------------------
t_section('Phase 3 operator overrides');

t_ok('no override leaves the decision alone',
	gv_decide(0, false, true, 'v', 60, '') === 'allow');
t_ok('a deny override forces 403 on a clean request',
	gv_decide(0, false, true, 'v', 60, 'deny') === '403');
t_ok('a deny override forces 403 on a non-navigation too',
	gv_decide(0, false, false, 'v', 60, 'deny') === '403');
t_ok('a deny override wins over the rate rule',
	gv_decide(0, true, true, 'v', 60, 'deny') === '403');
t_ok('a deny override wins over the challenge rule',
	gv_decide(0, false, true, 'm', 60, 'deny') === '403');
t_ok('an unknown override value is ignored',
	gv_decide(0, false, true, 'v', 60, 'maybe') === 'allow');
t_ok('override reads in degraded mode return no signal',
	gv_override(false, '203.0.113.1', 'devA') === '');

// --------------------------------------------------------------------------
t_section('Fail-open on a stalled Redis read');

// A server that accepts the connection and then never answers. The write
// succeeds, the read times out, and gv_r_get returns false rather than null -
// which is exactly the case that used to be mistaken for a 'bad' verdict.
$stall_errno  = 0;
$stall_errstr = '';
$stall = @stream_socket_server('tcp://127.0.0.1:0', $stall_errno, $stall_errstr);
if (!$stall) {
	t_skip('a stalled redis read yields no verdict', 'could not open a local listening socket');
} else {
	$stall_name = stream_socket_get_name($stall, false);
	$stall_port = (int)substr($stall_name, strrpos($stall_name, ':') + 1);
	$stall_conn = gv_redis_connect(array('host' => '127.0.0.1', 'port' => $stall_port, 'breaker_ttl' => 0,
		'timeout' => 0.05));
	t_ok('connecting to a silent server succeeds', $stall_conn !== false);
	if ($stall_conn) {
		$t_start = microtime(true);
		$stall_reply = gv_r_get($stall_conn, 'gv:botbad:203.0.113.5');
		$stall_took = microtime(true) - $t_start;
		t_ok('a stalled read returns false, not null', $stall_reply === false);
		t_ok('a stalled read gives up quickly (' . number_format($stall_took, 3) . ' s)',
			$stall_took < 1.0);
		t_ok('a stalled read yields no bot verdict rather than a bad one',
			gv_bot_verdict($stall_conn, '203.0.113.5') === '');
		t_ok('a stalled read yields no operator override either',
			gv_override($stall_conn, '203.0.113.5', 'devA') === '');
		gv_redis_close($stall_conn);
	}
	fclose($stall);
}

// --------------------------------------------------------------------------
t_section('Phase 3 holdout membership');

t_ok('holdout is off by default', gv_is_holdout('devA', 'salt', 0) === false);
t_ok('a negative percentage is treated as off', gv_is_holdout('devA', 'salt', -3) === false);
t_ok('an empty identity is never in the holdout', gv_is_holdout('', 'salt', 5) === false);

$ident = 'devA';
$first = gv_is_holdout($ident, 'salt', 5);
$stable = true;
for ($i = 0; $i < 200; $i++) {
	if (gv_is_holdout($ident, 'salt', 5) !== $first) { $stable = false; break; }
}
t_ok('membership is deterministic for the same identity', $stable);

$hits_salt_a = 0;
$hits_salt_b = 0;
for ($i = 0; $i < 2000; $i++) {
	if (gv_is_holdout('dev' . $i, 'salt-a', 5)) { $hits_salt_a++; }
	if (gv_is_holdout('dev' . $i, 'salt-b', 5)) { $hits_salt_b++; }
}
t_ok('changing the salt reshuffles membership', $hits_salt_a !== $hits_salt_b);

// Rate across many synthetic identities should land near the configured target.
$sample = 20000;
$rates  = array();
foreach (array(1, 2, 5) as $pct) {
	$hits = 0;
	for ($i = 0; $i < $sample; $i++) {
		if (gv_is_holdout('device-' . $i, 'measure-salt', $pct)) { $hits++; }
	}
	$rates[$pct] = 100.0 * $hits / $sample;
}
t_ok('1 percent lands near target (' . number_format($rates[1], 2) . '%)',
	abs($rates[1] - 1.0) < 0.5);
t_ok('2 percent lands near target (' . number_format($rates[2], 2) . '%)',
	abs($rates[2] - 2.0) < 0.7);
t_ok('5 percent lands near target (' . number_format($rates[5], 2) . '%)',
	abs($rates[5] - 5.0) < 1.0);

$clamped = 0;
$at_five = 0;
for ($i = 0; $i < 5000; $i++) {
	if (gv_is_holdout('device-' . $i, 'measure-salt', 90)) { $clamped++; }
	if (gv_is_holdout('device-' . $i, 'measure-salt', 5)) { $at_five++; }
}
t_ok('a percentage above 5 is clamped to 5', $clamped === $at_five);
t_ok('the clamped rate stays near 5 percent (' . number_format(100.0 * $clamped / 5000, 2) . '%)',
	abs(100.0 * $clamped / 5000 - 5.0) < 1.0);

// --------------------------------------------------------------------------
t_section('Holdout enforcement gate (FIX #12 pt1)');

// The holdout suppresses the guard's own classifier decisions only; an operator
// deny is an action, not a classification, and a 429 is resource protection -
// neither is ever held out.
// gv_served() is the gate the request path really uses (an unused helper, gv_holdout_suppresses(), was removed: it had tests and no caller).
$hs_enf = array('block' => true, 'challenge' => true, 'ratelimit' => true);
t_ok('a held-out classifier 403 is suppressed', gv_served(70, false, true, 'v', 60, '', $hs_enf, 1, true) === 'allow');
t_ok('a held-out challenge is suppressed', gv_served(0, false, true, '', 60, '', $hs_enf, 1, true) === 'allow');
t_ok('a held-out operator deny is NOT suppressed, so it still enforces', gv_served(0, false, true, 'v', 60, 'deny', $hs_enf, 1, true) === '403');
t_ok('a held-out 429 is never suppressed', gv_served(0, true, true, 'v', 60, '', $hs_enf, 1, true) === '429');
t_ok('outside the holdout the same requests are enforced', gv_served(70, false, true, 'v', 60, '', $hs_enf, 0, true) === '403'
	&& gv_served(0, false, true, '', 60, '', $hs_enf, 0, true) === 'challenge' && gv_served(0, false, true, 'v', 60, 'deny', $hs_enf, 0, true) === '403');
t_ok('an identity in the holdout slice with ovr=deny produces an enforced 403', gv_decide(0, false, true, 'v', 60, 'deny') === '403');

// --------------------------------------------------------------------------
t_section('Phase 2 decision engine');

t_ok('a clean tokened navigation is allowed', gv_decide(0, false, true, 'v', 60, '') === 'allow');
t_ok('a hard score blocks a navigation', gv_decide(60, false, true, 'v', 60, '') === '403');
t_ok('a hard score never blocks a non-navigation',
	gv_decide(90, false, false, 'v', 60, '') === 'allow');
t_ok('an over-limit counter returns 429', gv_decide(0, true, true, 'v', 60, '') === '429');
t_ok('a token-less navigation is challenged', gv_decide(0, false, true, 'm', 60, '') === 'challenge');
t_ok('a token-less non-navigation is never challenged',
	gv_decide(0, false, false, 'm', 60, '') === 'allow');
t_ok('the score rule wins over the rate rule',
	gv_decide(60, true, true, 'm', 60, '') === '403');
t_ok('the rate rule wins over the challenge rule',
	gv_decide(0, true, true, 'm', 60, '') === '429');

// Reputation flipping a borderline decision, end to end through both functions.
// Note the flip lands on 403, not challenge: the challenge rule is gated on the
// token, not on the score, so a device that already holds a token can only be
// moved by the hard-score rule.
$borderline_sc = 40;
t_ok('a borderline tokened device is allowed while reputation is shadowed',
	gv_decide(gv_effective_score($borderline_sc, 30, -1, -1, $shadow_cfg), false, true, 'v', 60, '') === 'allow');
t_ok('the same device is blocked once reputation is enabled',
	gv_decide(gv_effective_score($borderline_sc, 30, -1, -1, $on_cfg), false, true, 'v', 60, '') === '403');
t_ok('an anomaly level alone can flip the same borderline device',
	gv_decide(gv_effective_score($borderline_sc, 0, 60, -1, $on_cfg), false, true, 'v', 60, '') === '403');
t_ok('a trustworthy reputation keeps a scored device out of the block',
	gv_decide(gv_effective_score(65, -20, -1, -1, $on_cfg), false, true, 'v', 60, '') === 'allow');

// --------------------------------------------------------------------------
t_section('Access rules');

function t_rule(array $over = array()) {
	return array_merge(array(
		'id' => 'r-test1', 'name' => 'test', 'enabled' => true, 'mode' => 'enforce', 'action' => 'block',
		'priority' => 100, 'skip_verified_bots' => true,
		'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('badbot')),
		'path' => null, 'expires_at' => 0, 'pow_bits' => 0, 'note' => '', 'created_by' => '',
		'created_at' => 0, 'updated_at' => 0,
	), $over);
}
function t_cond($type, array $values, $op = 'include') {
	return array('op' => $op, 'type' => $type, 'values' => $values);
}
function t_rule_hit(array $rule, $ua, $path = '/') {
	return gv_rule_matches($rule, array('ua' => $ua, 'path' => $path));
}
$now = 1800000000;

// Every UA condition type, both ops, case-insensitive.
t_ok('exact matches the whole UA, any case',
	t_rule_hit(t_rule(array('ua' => t_cond('exact', array('CurL/8.0')))), 'curl/8.0'));
t_ok('exact does not match a longer UA',
	!t_rule_hit(t_rule(array('ua' => t_cond('exact', array('curl/8.0')))), 'curl/8.0.1'));
t_ok('exact does not match a UA with a trailing newline',
	!t_rule_hit(t_rule(array('ua' => t_cond('exact', array('curl')))), "curl\n"));
t_ok('contains matches inside the UA',
	t_rule_hit(t_rule(array('ua' => t_cond('contains', array('HeadlessChrome')))), 'Mozilla/5.0 headlesschrome/120'));
t_ok('contains takes a regex metacharacter literally',
	!t_rule_hit(t_rule(array('ua' => t_cond('contains', array('a.c')))), 'abc')
	&& t_rule_hit(t_rule(array('ua' => t_cond('contains', array('a.c')))), 'xa.cx'));
t_ok('prefix matches only at the start',
	t_rule_hit(t_rule(array('ua' => t_cond('prefix', array('Go-http')))), 'go-http-client/1.1')
	&& !t_rule_hit(t_rule(array('ua' => t_cond('prefix', array('Go-http')))), 'x Go-http-client'));
t_ok('regex matches with the case-insensitive flag',
	t_rule_hit(t_rule(array('ua' => t_cond('regex', array('^python-(requests|urllib)/\d')))), 'Python-Requests/2.31'));
t_ok('regex values are alternatives of one pattern',
	t_rule_hit(t_rule(array('ua' => t_cond('regex', array('^aaa$', '^bbb$')))), 'bbb'));
t_ok('any of several values matches (include)',
	t_rule_hit(t_rule(array('ua' => t_cond('contains', array('one', 'two', 'three')))), 'xx two xx'));
t_ok('exclude matches when NO value matches',
	t_rule_hit(t_rule(array('ua' => t_cond('contains', array('mozilla'), 'exclude'))), 'curl/8')
	&& !t_rule_hit(t_rule(array('ua' => t_cond('contains', array('mozilla'), 'exclude'))), 'Mozilla/5.0'));

// <empty> means a missing or blank UA.
$empty_rule = t_rule(array('ua' => t_cond('exact', array(GV_RULE_EMPTY))));
t_ok('<empty> matches a missing UA', t_rule_hit($empty_rule, ''));
t_ok('<empty> matches a blank UA', t_rule_hit($empty_rule, "  \t"));
t_ok('<empty> does not match a real UA', !t_rule_hit($empty_rule, 'curl/8'));
t_ok('<empty> next to other values: either one matches',
	t_rule_hit(t_rule(array('ua' => t_cond('contains', array('curl', GV_RULE_EMPTY)))), '')
	&& t_rule_hit(t_rule(array('ua' => t_cond('contains', array('curl', GV_RULE_EMPTY)))), 'curl/8'));
t_ok('exclude <empty> matches every non-blank UA',
	t_rule_hit(t_rule(array('ua' => t_cond('exact', array(GV_RULE_EMPTY), 'exclude'))), 'curl/8')
	&& !t_rule_hit(t_rule(array('ua' => t_cond('exact', array(GV_RULE_EMPTY), 'exclude'))), ''));

// Path conditions and AND.
$pr = t_rule(array('ua' => null, 'path' => t_cond('prefix', array('/admin'))));
t_ok('a path prefix matches the raw path', t_rule_hit($pr, 'x', '/admin/login') && !t_rule_hit($pr, 'x', '/shop'));
t_ok('path exclude matches everything outside the prefix',
	t_rule_hit(t_rule(array('ua' => null, 'path' => t_cond('prefix', array('/api/'), 'exclude'))), 'x', '/shop'));
$both = t_rule(array('path' => t_cond('prefix', array('/admin'))));
t_ok('UA and path are AND-ed',
	t_rule_hit($both, 'a badbot b', '/admin') && !t_rule_hit($both, 'a badbot b', '/shop')
	&& !t_rule_hit($both, 'nice', '/admin'));

// A pattern engine error is "no match", never an exception, whatever the op.
$old_bt = ini_get('pcre.backtrack_limit');
$old_jit = ini_get('pcre.jit');
ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '100');
$evil_inc = t_rule(array('ua' => t_cond('regex', array('(a+)+$'))));
$evil_exc = t_rule(array('ua' => t_cond('regex', array('(a+)+$'), 'exclude')));
$ua_evil = str_repeat('a', 40) . '!';
t_ok('a backtrack-limit error counts as no match (include)', !t_rule_hit($evil_inc, $ua_evil));
t_ok('a backtrack-limit error counts as no match (exclude too)', !t_rule_hit($evil_exc, $ua_evil));
t_ok('the error is reported in guard-errors.log',
	is_file($GV_TMP_LOGS . '/guard-errors.log') && strpos((string)file_get_contents($GV_TMP_LOGS . '/guard-errors.log'), 'rules_pcre') !== false);
ini_set('pcre.backtrack_limit', (string)$old_bt);
ini_set('pcre.jit', (string)$old_jit);

// Validation: what the panel writes is what the guard reads.
$v = gv_rule_validate(t_rule(), true);
t_ok('a well-formed rule validates', $v[0] === true);
foreach (array(
	'no condition'            => array('ua' => null, 'path' => null),
	'bad mode'                => array('mode' => 'maybe'),
	'bad action'              => array('action' => 'nuke'),
	'name too long'           => array('name' => str_repeat('n', 81)),
	'empty name'              => array('name' => '  '),
	'bad id'                  => array('id' => 'Bad Id!'),
	'pow_bits 5 is below 12'  => array('pow_bits' => 5),
	'pow_bits 30 is above 22' => array('pow_bits' => 30),
	'non-int priority'        => array('priority' => '5'),
	'non-bool enabled'        => array('enabled' => 'yes'),
	'bad op'                  => array('ua' => array('op' => 'maybe', 'type' => 'exact', 'values' => array('x'))),
	'bad type'                => array('ua' => t_cond('fuzzy', array('x'))),
	'no values'               => array('ua' => t_cond('exact', array())),
	'51 values'               => array('ua' => t_cond('exact', array_map('strval', range(1, 51)))),
	'value of 301 chars'      => array('ua' => t_cond('contains', array(str_repeat('a', 301)))),
	'control char in value'   => array('ua' => t_cond('contains', array("a\nb"))),
	'path without slash'      => array('ua' => null, 'path' => t_cond('prefix', array('admin'))),
	'path with regex type'    => array('ua' => null, 'path' => t_cond('regex', array('/a'))),
	'broken regex'            => array('ua' => t_cond('regex', array('(unclosed'))),
	'regex backreference'     => array('ua' => t_cond('regex', array('(a)\1'))),
	'catastrophic regex'      => array('ua' => t_cond('regex', array('(a+)+$'))),
	'slow but not failing regex' => array('ua' => t_cond('regex', array('(.{1,50}){3}!x'))),
) as $label => $over) {
	$r = gv_rule_validate(t_rule($over), true);
	t_ok('rejected: ' . $label, $r[0] === false);
}
$r = gv_rule_validate(t_rule(array('ua' => t_cond('regex', array('ok', '(.{1,50}){3}!x')))), true);
t_ok('a slow regex is refused with code regex_slow and the measured time', $r[0] === false && $r[1]['ua'] === 'regex_slow' && preg_match('/value 2: one match took [\\d.]+ ms/', $r[2]['ua']) === 1);
$r = gv_rule_validate(t_rule(array('ua' => t_cond('regex', array('ok', '(bad')))), true);
t_ok('a regex error names the offending value', $r[0] === false && isset($r[2]['ua']) && strpos($r[2]['ua'], 'value 2') === 0);
t_ok('the guard-side check does not compile (deep off): a bad regex is caught by the panel',
	gv_rule_validate(t_rule(array('ua' => t_cond('regex', array('(unclosed')))), false)[0] === true);
foreach (array('^python-(requests|urllib)/\\d', 'headless(chrome)?', '^(?:curl|wget)/', '(libwww|okhttp|java)/\\d', '^$') as $fine) {
	t_ok('an ordinary regex is accepted by the timing check: ' . $fine, gv_rule_validate(t_rule(array('ua' => t_cond('regex', array($fine)))), true)[0] === true);
}
t_ok('the regex timing limit is 1 ms', GV_RULES_MAX_MATCH_US === 1000);
t_ok('a regex of 301 chars is refused', gv_rule_validate(t_rule(array('ua' => t_cond('regex', array(str_repeat('a', 301))))), true)[0] === false);
$l = gv_rules_validate_list(array(t_rule(), t_rule()), true);
t_ok('duplicate ids in one list are refused', $l[0] === false);
t_ok('more than 200 rules are refused', gv_rules_validate_list(array_fill(0, 201, t_rule()), false)[0] === false);

// Reading the file: invalid = no rules; one bad rule is dropped alone.
$rf = $GV_TMP_LOGS . '/rules-test.json';
@mkdir($GV_TMP_LOGS, 0775, true);
t_ok('a missing file means no rules', gv_rules_read($GV_TMP_LOGS . '/nope.json') === array());
foreach (array('' => 'empty', 'not json' => 'not json', '[1,2]' => 'a list', '{"rules":"x"}' => 'rules not a list',
	'{"rules":{"a":1}}' => 'rules a map', 'null' => 'null') as $body => $label) {
	file_put_contents($rf, $body);
	t_ok('an invalid file means no rules: ' . $label, gv_rules_read($rf) === array());
}
file_put_contents($rf, str_repeat(' ', GV_RULES_MAX_BYTES + 1));
t_ok('an oversized file means no rules', gv_rules_read($rf) === array());
$good2 = t_rule(array('id' => 'r-test2', 'priority' => 10));
$bad = t_rule(array('id' => 'r-bad', 'mode' => 'nope'));
file_put_contents($rf, json_encode(array('rules' => array(t_rule(), $bad, $good2, t_rule()))));
$read = gv_rules_read($rf);
t_ok('one bad rule and one duplicate are dropped, the rest stay', count($read) === 2);
t_ok('rules come back sorted by priority', $read[0]['id'] === 'r-test2');

// The panel's stamp (a checksum of the rules text) lets the guard skip validation.
$stamp_rules = array(t_rule(array('id' => 'r-s1', 'priority' => 5)), t_rule(array('id' => 'r-s2', 'priority' => 9)));
$stamped = gv_rules_encode($stamp_rules);
file_put_contents($rf, $stamped);
t_ok('a stamped file is read back whole', gv_rules_read($rf) === $stamp_rules);
t_ok('the stamped file is still plain JSON a hand can read', is_array(json_decode($stamped, true)) && json_decode($stamped, true)['v'] === 1);
file_put_contents($rf, preg_replace('/"crc":"[0-9a-f]{8}"/', '"crc":"00000000"', $stamped));
t_ok('a wrong checksum falls back to full validation and still works', count(gv_rules_read($rf)) === 2);
$tampered = str_replace('"mode":"enforce"', '"mode":"bogus!!"', $stamped);
file_put_contents($rf, $tampered);
t_ok('a tampered stamped file fails the check and its invalid rules are dropped by full validation', gv_rules_read($rf) === array());
t_ok('a truncated stamped file is no rules, not an error', (function () use ($rf, $stamped) { file_put_contents($rf, substr($stamped, 0, 120)); return gv_rules_read($rf) === array(); })());

// First match by priority, disabled and expired are ignored.
$rl = array(
	t_rule(array('id' => 'r-a', 'priority' => 10, 'ua' => t_cond('contains', array('zzz')))),
	t_rule(array('id' => 'r-b', 'priority' => 20, 'action' => 'challenge')),
	t_rule(array('id' => 'r-c', 'priority' => 30, 'action' => 'log')),
);
$f = t_facts(array('ua' => 'x badbot x'));
t_ok('the first matching rule by priority wins', gv_rules_match($f, $rl, $now)['id'] === 'r-b');
t_ok('match_all lists every live match in order', count(gv_rules_match_all($f, $rl, $now)) === 2);
$rl[1]['enabled'] = false;
t_ok('a disabled rule is skipped', gv_rules_match($f, $rl, $now)['id'] === 'r-c');
$rl[2]['expires_at'] = $now - 1;
t_ok('an expired rule is skipped', gv_rules_match($f, $rl, $now) === null);
$rl[2]['expires_at'] = $now + 100;
t_ok('a rule that has not expired yet matches', gv_rules_match($f, $rl, $now)['id'] === 'r-c');
t_ok('no rules, no match', gv_rules_match($f, array(), $now) === null);

// What a rule demands (mode, action, token, gate).
$blk = t_rule(array('action' => 'block'));
$chl = t_rule(array('action' => 'challenge'));
$log = t_rule(array('action' => 'log'));
$mon = t_rule(array('mode' => 'monitor', 'action' => 'block'));
t_ok('an enforced block serves 403 whatever the token',
	gv_rule_act($blk, 'v', true, true) === array('403', '403'));
t_ok('a monitor rule never acts', gv_rule_act($mon, 'm', true, true) === array('', ''));
t_ok('a log rule never acts', gv_rule_act($log, 'm', true, true) === array('', ''));
t_ok('a challenge without a token is served', gv_rule_act($chl, 'm', true, true) === array('challenge', 'challenge'));
t_ok('a challenge with a bad token is served', gv_rule_act($chl, 'b', true, true) === array('challenge', 'challenge'));
t_ok('a client holding a valid token is never challenged again (no loop)',
	gv_rule_act($chl, 'v', true, true) === array('', ''));
t_ok('a POST with gate_post off is a shadow challenge: intended, not served',
	gv_rule_act($chl, 'm', true, false) === array('challenge', ''));
t_ok('a request outside the gate is never challenged', gv_rule_act($chl, 'm', false, true) === array('', ''));
t_ok('an enforced block or challenge replaces the bot pass', gv_rule_overrides_pass($blk) && gv_rule_overrides_pass($chl));
t_ok('a monitor or log rule leaves the bot pass alone', !gv_rule_overrides_pass($mon) && !gv_rule_overrides_pass($log));
t_ok('the log reason is RULE:<id> when enforcing, SH_RULE:<id> in monitor',
	gv_rule_reason($blk) === 'RULE:r-test1' && gv_rule_reason($mon) === 'SH_RULE:r-test1');

// The starter set is valid, disabled and in monitor mode.
$starter = gv_rules_validate_list(gv_rules_starter(), true);
t_ok('the starter set validates', $starter[0] === true && count($starter[1]) === 16);
$all_off = true;
foreach (gv_rules_starter() as $s) { if ($s['enabled'] !== false || $s['mode'] !== 'monitor') { $all_off = false; } }
t_ok('every starter rule is disabled and in monitor mode', $all_off);
$ua_samples = array('python-requests/2.31.0' => 'st-pyreq', 'curl/8.4.0' => 'st-curl', '' => 'st-empty',
	'Mozilla/5.0 HeadlessChrome/120.0' => 'st-headless', 'Java/17.0.2' => 'st-java');
foreach ($ua_samples as $ua => $id) {
	$hit = false;
	foreach (gv_rules_starter() as $s) { if ($s['id'] === $id && gv_rule_matches($s, array('ua' => $ua, 'path' => '/'))) { $hit = true; } }
	t_ok('starter ' . $id . ' matches its client', $hit);
}
$browser_hit = false;
foreach (gv_rules_starter() as $s) { if (gv_rule_matches($s, t_facts())) { $browser_hit = true; } }
t_ok('no starter rule matches a current Chrome', !$browser_hit);

// Verified-bot skip, including the degraded-mode policy.
t_ok('a verified verdict skips a rule that asks for it', gv_rule_bot_skip($blk, 'ok', true) === 'verified');
t_ok('a verified verdict does not skip a rule with skip_verified_bots off', gv_rule_bot_skip(array_merge($blk, array('skip_verified_bots' => false)), 'ok', true) === '');
t_ok('an unverified claim (no verdict, Redis alive) is not skipped', gv_rule_bot_skip($blk, '', true) === '');
t_ok('a refuted claim is not skipped', gv_rule_bot_skip($blk, 'bad', true) === '');
t_ok('a refuted claim is not skipped even if Redis then dies', gv_rule_bot_skip($blk, 'bad', false) === '');
t_ok('Redis down and no verdict: the known-bot claim counts as verified (degraded)', gv_rule_bot_skip($blk, '', false) === 'degraded');
t_ok('Redis down, rule with skip_verified_bots off: not skipped', gv_rule_bot_skip(array_merge($blk, array('skip_verified_bots' => false)), '', false) === '');

// The generated cache: guard/rules.cache.php.
$cf_json = $GV_TMP_LOGS . '/cache-rules.json';
$cf_cache = gv_rules_cache_path($cf_json);
putenv('GV_RULES=' . $cf_json);
t_ok('the cache path sits next to the JSON', $cf_cache === $GV_TMP_LOGS . '/cache-rules.cache.php');
@unlink($cf_json); @unlink($cf_cache);
t_ok('no rules.json means no rules (even if a cache exists)', (function () use ($cf_cache) { file_put_contents($cf_cache, '<?php return array(array("id" => "zzz"));'); return gv_rules_load() === array(); })());
$c_rules = array(
	t_rule(array('id' => 'r-c2', 'priority' => 20, 'ua' => t_cond('regex', array('^zz', 'yy$')))),
	t_rule(array('id' => 'r-c1', 'priority' => 10)),
	t_rule(array('id' => 'r-off', 'priority' => 5, 'enabled' => false)),
	t_rule(array('id' => 'r-c3', 'priority' => 30, 'ua' => t_cond('exact', array(GV_RULE_EMPTY, 'x')), 'path' => t_cond('prefix', array('/a')))),
);
file_put_contents($cf_json, gv_rules_encode($c_rules));
$src = gv_rules_cache_source($c_rules);
file_put_contents($cf_cache, $src);
$loaded = gv_rules_load();
t_ok('the cache holds enabled rules only, sorted by priority', array_column($loaded, 'id') === array('r-c1', 'r-c2', 'r-c3'));
t_ok('the cache carries the compiled pattern and blank flag', isset($loaded[1]['ua']['pat']) && $loaded[1]['ua']['blank'] === false && $loaded[2]['ua']['blank'] === true);
t_ok('a cached rule matches exactly like the JSON rule', gv_rule_matches($loaded[0], array('ua' => 'x badbot', 'path' => '/')) && gv_rule_matches($loaded[1], array('ua' => 'zzabc', 'path' => '/'))
	&& gv_rule_matches($loaded[2], array('ua' => '', 'path' => '/a/b')) && !gv_rule_matches($loaded[2], array('ua' => '', 'path' => '/b')));
$cache_idents = array();
foreach (token_get_all(substr($src, strpos($src, 'return array'))) as $tk) {
	if (is_array($tk) && $tk[0] === T_STRING) { $cache_idents[] = strtolower($tk[1]); }
}
t_ok('the cache is generated PHP: a pure array literal (no function call, only true/false/null) guarded by GV_BOOT',
	strpos($src, "if (!defined('GV_BOOT'))") !== false && array_diff($cache_idents, array('true', 'false', 'null')) === array());
t_ok('the cache source is valid PHP that returns an array', (function () use ($cf_cache) { $r = include $cf_cache; return is_array($r) && count($r) === 3; })());
t_ok('with no enabled rule the cache is an empty array and the guard has nothing to do',
	(function () use ($cf_cache) { file_put_contents($cf_cache, gv_rules_cache_source(array(t_rule(array('enabled' => false))))); touch($cf_cache, time() + 5); return gv_rules_load() === array(); })());
file_put_contents($cf_cache, $src);
touch($cf_json, time() + 10);
touch($cf_cache, time() - 10);
$stale_log = $GV_TMP_LOGS . '/guard-errors.log';
@unlink($stale_log);
foreach ((array)glob($GV_TMP_LOGS . '/.err-rules_cache_stale') as $m) { @unlink($m); }
$from_json = gv_rules_load();
t_ok('a cache older than rules.json is not used: the JSON is read directly', count($from_json) === 4);
t_ok('...and the stale cache is reported once in guard-errors.log', is_file($stale_log) && substr_count((string)file_get_contents($stale_log), 'rules_cache_stale') === 1);
gv_rules_load();
t_ok('...rate-limited: a second request adds no second line', substr_count((string)file_get_contents($stale_log), 'rules_cache_stale') === 1);
@unlink($cf_cache);
t_ok('a missing cache falls back to the JSON too', count(gv_rules_load()) === 4);
file_put_contents($cf_cache, '<?php return "not an array";');
touch($cf_cache, time() + 20);
t_ok('a cache that returns a non-array falls back to the JSON', count(gv_rules_load()) === 4);
file_put_contents($cf_cache, '<?php this is broken (');
touch($cf_cache, time() + 20);
t_ok('a cache file that fails to parse is no rules, never a 500', gv_rules_load() === array());
@unlink($cf_json); @unlink($cf_cache); @unlink($stale_log);
putenv('GV_RULES');

// Rules add no Redis round trip: the request-path functions take no connection.
$no_conn = true;
foreach (array('gv_rules_match', 'gv_rule_act', 'gv_rule_matches', 'gv_rule_ua_eval') as $fn) {
	foreach ((new ReflectionFunction($fn))->getParameters() as $p) {
		if (stripos($p->getName(), 'conn') !== false) { $no_conn = false; }
	}
}
t_ok('rule evaluation takes no Redis connection (no extra round trip)', $no_conn);
@unlink($rf);

// --------------------------------------------------------------------------
t_section('GeoIP lookup and country / ASN conditions');

require_once __DIR__ . '/geo-fixture.php';
$GEO_TMP = sys_get_temp_dir() . '/gv-geo-selftest-' . getmypid();
@mkdir($GEO_TMP, 0775, true);
register_shutdown_function(function () use ($GEO_TMP) {
	foreach ((array)glob($GEO_TMP . '/*/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)glob($GEO_TMP . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
	foreach ((array)glob($GEO_TMP . '/*') as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($GEO_TMP);
});
// A fresh directory with the given files; points the lookup at it and forgets what was open.
function t_geo_dir($name, array $files) {
	global $GEO_TMP;
	$d = $GEO_TMP . '/' . $name;
	@mkdir($d, 0775, true);
	foreach ($files as $fn => $bytes) { file_put_contents($d . '/' . $fn, $bytes); }
	putenv('GV_GEO_DIR=' . $d);
	gv_geo_state(true);
	return $d;
}
$g4 = array(gf_cidr4('1.0.0.0/24'), gf_cidr4('5.0.0.0/8'), gf_cidr4('10.0.0.0/8'), gf_cidr4('11.0.0.0/8'),
	gf_cidr4('127.0.0.0/8'), array(4294967295, 4294967295, 'ZZ'));
$g4[0][] = 'AA'; $g4[1][] = 'IR'; $g4[2][] = 'AB'; $g4[3][] = 'BB'; $g4[4][] = 'US';
$a6 = gf_cidr6('2001:db8::/32'); $a6[] = 'DE';
$b6 = gf_cidr6('2a00::/12'); $b6[] = 'IR';
$digits = array('0000000000000000', '0000000000009999', 'TT');           // ASCII-digit keys: must compare as bytes
$c6 = array(str_repeat("\xff", 16), str_repeat("\xff", 16), 'YY');
$g6 = array($digits, $a6, $b6, $c6);
usort($g6, function ($x, $y) { return strcmp($x[0], $y[0]); });
t_geo_dir('ok', array('country.bin' => gf_pack(1, $g4, $g6)));
$cc = function ($ip) { return gv_geo_country($ip, true); };
t_ok('geo: an address inside a range resolves', $cc('5.1.2.3') === 'IR' && $cc('127.0.0.1') === 'US');
t_ok('geo: the first and last address of a range', $cc('5.0.0.0') === 'IR' && $cc('5.255.255.255') === 'IR' && $cc('1.0.0.0') === 'AA' && $cc('1.0.0.255') === 'AA');
t_ok('geo: adjacent ranges do not bleed into each other', $cc('10.255.255.255') === 'AB' && $cc('11.0.0.0') === 'BB');
t_ok('geo: the very last IPv4 address (first and last record of the file)', $cc('255.255.255.255') === 'ZZ');
t_ok('geo: a gap or an address below the first range is unknown', $cc('0.0.0.1') === '' && $cc('4.255.255.255') === '' && $cc('20.0.0.1') === '' && $cc('126.255.255.255') === '');
t_ok('geo: IPv6 ranges', $cc('2001:db8::1') === 'DE' && $cc('2a01::1') === 'IR' && $cc('2b00::1') === '' && $cc('2001:db9::') === '');
t_ok('geo: the last IPv6 address', $cc('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff') === 'YY');
t_ok('geo: IPv4-mapped IPv6 is the IPv4 address it carries', $cc('::ffff:127.0.0.1') === 'US' && $cc('::ffff:20.0.0.1') === '');
t_ok('geo: keys made of ASCII digits compare as bytes, not as numbers', $cc(inet_ntop('0000000000005555')) === 'TT' && $cc(inet_ntop('0000000000009999')) === 'TT' && $cc(inet_ntop('0000000000009a00')) === '');
t_ok('geo: not an address, empty, whitespace: unknown, no exception', $cc('not-an-ip') === '' && $cc('') === '' && $cc(' ') === '' && $cc('999.1.1.1') === '');
t_ok('geo: the header is read back (counts, source name)', (function () {
	$h = gv_geo_header_parse(file_get_contents(gv_geo_file(GV_GEO_COUNTRY), false, null, 0, 128));
	return $h && $h['v4'] === 6 && $h['v6'] === 4 && $h['kind'] === 1 && $h['source'] === 'fixture.dat' && $h['built'] === 1700000000;
})());
t_ok('geo: the lookup is memoised for the request and marks that a lookup ran', gv_geo_ran()['cc'] === true && gv_geo_ran()['asn'] === false);

// ASN file
t_geo_dir('asn', array('asn.bin' => gf_pack(2, array(array(16777216, 33554431, 13335), array(84215040, 84215295, 4200000000)), array())));
t_ok('geo: ASN lookup, incl. an AS number above 2^31', gv_geo_asn('1.2.3.4', true) === 13335 && gv_geo_asn('5.5.5.5', true) === 4200000000 && gv_geo_asn('9.9.9.9', true) === 0);

// Broken files never throw and never match.
$good = gf_pack(1, $g4, $g6);
$errlog = $GV_TMP_LOGS . '/guard-errors.log';
@unlink($errlog);
foreach ((array)glob($GV_TMP_LOGS . '/.err-geo_*') as $mk) { @unlink($mk); }
t_geo_dir('nofile', array());
t_ok('geo: a missing file is unknown (and logged, rate-limited)', gv_geo_country('5.1.2.4') === '' && $cc('5.1.2.3') === '' && is_file($errlog) && strpos(file_get_contents($errlog), 'geo_missing') !== false);
t_geo_dir('magic', array('country.bin' => 'XXXX' . substr($good, 4)));
t_ok('geo: wrong magic is unknown', $cc('5.1.2.3') === '');
t_geo_dir('ver', array('country.bin' => substr($good, 0, 4) . "\x00\x02" . substr($good, 6)));
t_ok('geo: an unknown format version is unknown', $cc('5.1.2.3') === '');
t_geo_dir('trunc', array('country.bin' => substr($good, 0, 128 + 25)));
t_ok('geo: a truncated file is unknown', $cc('5.1.2.3') === '');
t_geo_dir('short', array('country.bin' => 'GVRG'));
t_ok('geo: a file shorter than the header is unknown', $cc('5.1.2.3') === '');
t_geo_dir('empty', array('country.bin' => ''));
t_ok('geo: an empty file is unknown', $cc('5.1.2.3') === '');
t_geo_dir('kind', array('country.bin' => gf_pack(2, array(array(1, 2, 5)), array())));
t_ok('geo: an ASN file used as the country file is refused', $cc('0.0.0.1') === '' && strpos(file_get_contents($errlog), 'geo_corrupt') !== false);
t_geo_dir('junk', array('country.bin' => substr($good, 0, 128) . str_repeat("\xff", 60)));
t_ok('geo: a header that promises more than the file holds is unknown', $cc('5.1.2.3') === '');
t_geo_dir('ok2', array('country.bin' => $good));
t_ok('geo: a good file after a bad one works again (state reset)', $cc('5.1.2.3') === 'IR');

// Unknown never matches, include or exclude.
$cr = function ($op, array $v) { return t_rule(array('ua' => null, 'country' => array('op' => $op, 'type' => 'code', 'values' => $v))); };
$ar = function ($op, array $v) { return t_rule(array('ua' => null, 'asn' => array('op' => $op, 'type' => 'number', 'values' => $v))); };
$m = function (array $r, array $f) { return gv_rule_matches($r, $f); };
t_ok('country include: matches a listed country only', $m($cr('include', array('IR', 'TR')), array('cc' => 'TR')) && !$m($cr('include', array('IR')), array('cc' => 'US')));
t_ok('country exclude: matches every placed country outside the list', $m($cr('exclude', array('IR')), array('cc' => 'US')) && !$m($cr('exclude', array('IR')), array('cc' => 'IR')));
t_ok('UNKNOWN country: never matches include, never matches exclude',
	!$m($cr('include', array('IR')), array('cc' => '')) && !$m($cr('exclude', array('IR')), array('cc' => '')));
t_ok('asn include / exclude and UNKNOWN asn (0)',
	$m($ar('include', array('13335')), array('asn' => 13335)) && !$m($ar('include', array('13335')), array('asn' => 15169))
	&& $m($ar('exclude', array('13335')), array('asn' => 15169)) && !$m($ar('exclude', array('13335')), array('asn' => 0))
	&& !$m($ar('include', array('13335')), array('asn' => 0)));
t_geo_dir('lazy', array('country.bin' => $good));
t_ok('the country comes from the file when the facts do not carry it', $m($cr('include', array('IR')), array('ip' => '5.1.2.3')) && !$m($cr('include', array('IR')), array('ip' => '127.0.0.1')));
t_ok('facts with no address and no country: unknown, no match', !$m($cr('exclude', array('IR')), array()));
t_geo_dir('none', array());
t_ok('no database: a country rule never matches, include or exclude', !$m($cr('include', array('IR')), array('ip' => '5.1.2.3')) && !$m($cr('exclude', array('IR')), array('ip' => '5.1.2.3')));

// Combined conditions, order, and the file is only opened when a rule gets that far.
t_geo_dir('combo', array('country.bin' => $good));
$combo = t_rule(array('id' => 'r-combo', 'ua' => t_cond('contains', array('scraper')), 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR'))));
t_ok('UA + country are AND-ed', $m($combo, array('ua' => 'a scraper', 'ip' => '5.1.2.3', 'path' => '/')) && !$m($combo, array('ua' => 'a scraper', 'ip' => '127.0.0.1', 'path' => '/'))
	&& !$m($combo, array('ua' => 'nice', 'ip' => '5.1.2.3', 'path' => '/')));
t_ok('UA + country + path + asn: all four must hold', $m(t_rule(array('path' => t_cond('prefix', array('/a')), 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR')),
	'asn' => array('op' => 'exclude', 'type' => 'number', 'values' => array('1')))), array('ua' => 'badbot', 'path' => '/a', 'cc' => 'IR', 'asn' => 7)));
t_geo_dir('lazy2', array('country.bin' => $good));
gv_rules_match(array('ua' => 'nothing', 'ip' => '5.1.2.3', 'path' => '/'), array(t_rule()), $now);
t_ok('a UA-only rule list never opens the geo file', gv_geo_ran()['cc'] === false);
gv_rules_match(array('ua' => 'x', 'ip' => '5.1.2.3', 'path' => '/'), array(t_rule(array('ua' => null, 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('US'))))), $now);
t_ok('a country rule that is reached looks the country up (once)', gv_geo_ran()['cc'] === true && gv_geo_ran()['asn'] === false);
t_geo_dir('lazy3', array('country.bin' => $good));
gv_rules_match(array('ua' => 'x', 'ip' => '5.1.2.3', 'path' => '/'), array(t_rule(array('enabled' => false, 'ua' => null, 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('US')))),
	t_rule(array('expires_at' => 1000, 'ua' => null, 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('US'))))), $now);
t_ok('a disabled or expired country rule does not trigger a lookup', gv_geo_ran()['cc'] === false);
t_ok('first match by priority with geo rules', (function () use ($good, $now) {
	t_geo_dir('prio', array('country.bin' => $good));
	$a = t_rule(array('id' => 'r-a', 'priority' => 20, 'ua' => null, 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR'))));
	$b = t_rule(array('id' => 'r-b', 'priority' => 10, 'ua' => null, 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR', 'US'))));
	$w = gv_rules_match(array('ip' => '5.1.2.3'), array($b, $a), $now);
	return $w && $w['id'] === 'r-b';
})());

// Validation.
$v = function (array $over) { return gv_rule_validate(t_rule($over), true); };
t_ok('validate: a country-only rule is valid and keeps its type', $v(array('ua' => null, 'country' => t_cond('code', array('IR', 'US'))))[0] === true);
t_ok('validate: lower-case, 3-letter, numeric and empty country codes are refused',
	!$v(array('country' => t_cond('code', array('ir'))))[0] && !$v(array('country' => t_cond('code', array('IRN'))))[0]
	&& !$v(array('country' => t_cond('code', array('I1'))))[0] && !$v(array('country' => t_cond('code', array())))[0]);
t_ok('validate: bad country reports the field and the value number', (function () use ($v) { $r = $v(array('country' => t_cond('code', array('IR', 'x')))); return !$r[0] && $r[1]['country'] === 'bad_country' && $r[2]['country'] === 'value 2'; })());
t_ok('validate: ASN values are plain decimal numbers 1..4294967295',
	$v(array('asn' => t_cond('number', array('13335', '4294967295'))))[0] && !$v(array('asn' => t_cond('number', array('0'))))[0]
	&& !$v(array('asn' => t_cond('number', array('4294967296'))))[0] && !$v(array('asn' => t_cond('number', array('AS13335'))))[0]
	&& !$v(array('asn' => t_cond('number', array('-5'))))[0] && !$v(array('asn' => t_cond('number', array('1e3'))))[0]);
t_ok('validate: more than 50 country values is refused', !$v(array('country' => t_cond('code', array_map(function ($i) { return chr(65 + intdiv($i, 26)) . chr(65 + $i % 26); }, range(0, 50)))))[0]);
t_ok('validate: a rule with no condition at all is still invalid', !$v(array('ua' => null))[0]);
t_ok('validate: a rule saved before GeoIP (no country / asn keys) is valid and gets null for both', (function () {
	$r = t_rule(); unset($r['country'], $r['asn']);
	$x = gv_rule_validate($r, true);
	return $x[0] && $x[1]['country'] === null && $x[1]['asn'] === null;
})());

// The generated cache.
$gc = array(t_rule(array('id' => 'r-g1', 'priority' => 5, 'ua' => null, 'country' => t_cond('code', array('IR', 'TR'), 'exclude'), 'asn' => t_cond('number', array('13335', '15169')))));
$gsrc = gv_rules_cache_source($gc);
$gcache = $GEO_TMP . '/geo-rules.cache.php';
file_put_contents($gcache, $gsrc);
$gl = include $gcache;
t_ok('cache: country and ASN conditions carry a lookup set', $gl[0]['country']['set'] === array('IR' => true, 'TR' => true) && $gl[0]['asn']['set'] === array(13335 => true, 15169 => true));
$gids = array();
foreach (token_get_all(substr($gsrc, strpos($gsrc, 'return array'))) as $tk) { if (is_array($tk) && $tk[0] === T_STRING) { $gids[] = strtolower($tk[1]); } }
t_ok('cache: still a pure array literal with geo conditions', array_diff($gids, array('true', 'false', 'null')) === array());
t_ok('cache: a cached geo rule matches like the JSON rule',
	$m($gl[0], array('cc' => 'US', 'asn' => 13335)) === $m($gc[0], array('cc' => 'US', 'asn' => 13335))
	&& $m($gl[0], array('cc' => 'US', 'asn' => 13335)) === true && $m($gl[0], array('cc' => 'IR', 'asn' => 13335)) === false
	&& $m($gl[0], array('cc' => '', 'asn' => 13335)) === false && $m($gl[0], array('cc' => 'US', 'asn' => 0)) === false);
t_ok('cache: a cache written by the previous release (no country / asn keys) still works', (function () use ($now) {
	$old = t_rule(); unset($old['country'], $old['asn']);
	return gv_rules_match(array('ua' => 'x badbot', 'path' => '/'), array($old), $now) !== null;
})());

// Log row, config and overlay.
$row_f = t_facts();
t_ok('log row: no cc / asn key when no lookup ran', !array_key_exists('cc', gv_log_row($row_f, gv_state_new(), 'allow', 0, microtime(true))) && !array_key_exists('asn', gv_log_row($row_f, gv_state_new(), 'allow', 0, microtime(true))));
$row_geo = gv_log_row(array_merge($row_f, array('cc' => 'IR', 'asn' => 12880)), gv_state_new(), 'allow', 0, microtime(true));
t_ok('log row: cc and asn when a lookup ran', $row_geo['cc'] === 'IR' && $row_geo['asn'] === 12880);
$row_unk = gv_log_row(array_merge($row_f, array('cc' => '', 'asn' => 0)), gv_state_new(), 'allow', 0, microtime(true));
t_ok('log row: an unknown country is logged as "" (looked up, not placed)', $row_unk['cc'] === '' && $row_unk['asn'] === 0);
t_ok('config: geo.log defaults to off and is a whitelisted bool',
	gv_cfg_defaults(array())['geo'] === array('log' => false, 'upload_max_mb' => 32) && gv_overlay_validate('geo.log', true)[0] === true && gv_overlay_validate('geo.log', 'yes')[0] === false);
t_ok('config: "off" / "false" in a hand-edited geo block read as off', gv_cfg_defaults(array('geo' => array('log' => 'off')))['geo']['log'] === false && gv_cfg_defaults(array('geo' => array('log' => 'true')))['geo']['log'] === true);
t_ok('config: a damaged geo value falls back to the default', gv_cfg_defaults(array('geo' => 'x'))['geo'] === array('log' => false, 'upload_max_mb' => 32));
// Temporary challenge overrides, pure.
t_ok('chal: gv_override_from keeps allow > deny > captcha > challenge, device and ip alike',
	gv_override_from('1', null, '1', null, 'c', '1') === 'allow' && gv_override_from(null, null, null, '1', 'c', '1') === 'deny'
	&& gv_override_from(null, null, null, null, '1', 'c') === 'captcha' && gv_override_from(null, null, null, null, null, '1') === 'challenge'
	&& gv_override_from(null, null, null, null, '1', null) === 'challenge' && gv_override_from(null, null, null, null, 'x', false) === ''
	&& gv_override_from('1', '1', '1', '1') === 'allow' && gv_override_from(null, null, null, null) === '');
t_ok('chal: a challenge override asks the check page of a gated request without a token, never of one holding a token, and only logs on a page the rules do not enforce (a POST)',
	gv_override_act('challenge', 'm', true, true, '', true, true) === array('challenge', 'challenge')
	&& gv_override_act('challenge', 'v', true, true, '', true, true) === array('', '')
	&& gv_override_act('challenge', 'm', false, true, '', true, true) === array('', '')
	&& gv_override_act('challenge', 'm', true, false, '', true, true) === array('challenge', ''));
t_ok('chal: a CAPTCHA override needs a CAPTCHA-level token, asks only a page request, and falls back to the check page without GD',
	gv_override_act('captcha', 'm', true, true, '', true, true) === array('captcha', 'captcha')
	&& gv_override_act('captcha', 'v', true, true, '', true, true) === array('captcha', 'captcha')
	&& gv_override_act('captcha', 'v', true, true, 'c', true, true) === array('', '')
	&& gv_override_act('captcha', 'm', true, true, '', false, true) === array('', '')
	&& gv_override_act('captcha', 'm', true, true, '', true, false) === array('challenge', 'challenge'));
t_ok('chal: it takes no enforce switch (the function has no such argument), and allow / deny / empty ask nothing',
	(new ReflectionFunction('gv_override_act'))->getNumberOfParameters() === 7
	&& gv_override_act('', 'm', true, true, '', true, true) === array('', '') && gv_override_act('deny', 'm', true, true, '', true, true) === array('', '')
	&& gv_override_act('allow', 'm', true, true, '', true, true) === array('', ''));
t_ok('config: geo.upload_max_mb is a number, not a switch: "64" stays 64, junk falls back to 32, the range is clamped',
	gv_cfg_defaults(array('geo' => array('upload_max_mb' => '64')))['geo']['upload_max_mb'] === 64 && gv_cfg_defaults(array('geo' => array('upload_max_mb' => 'x')))['geo']['upload_max_mb'] === 32
	&& gv_cfg_defaults(array('geo' => array('upload_max_mb' => 99999)))['geo']['upload_max_mb'] === 2048 && gv_cfg_defaults(array('geo' => array('upload_max_mb' => 0)))['geo']['upload_max_mb'] === 1);
putenv('GV_GEO_DIR');
gv_geo_state(true);

t_section('Log rotation: the free-disk floor is report-only unless allowed');
t_ok('log_floor_delete defaults to off and log_floor_keep_days to 7', gv_cfg_defaults(array())['log_floor_delete'] === false && gv_cfg_defaults(array())['log_floor_keep_days'] === 7);
t_ok('log_floor_delete: "off" / "false" in a hand-edited config read as off, "true" as on', gv_cfg_defaults(array('log_floor_delete' => 'off'))['log_floor_delete'] === false && gv_cfg_defaults(array('log_floor_delete' => 'false'))['log_floor_delete'] === false && gv_cfg_defaults(array('log_floor_delete' => 'true'))['log_floor_delete'] === true);
t_ok('log_floor_keep_days: below 1 or not a number falls back to 7', gv_cfg_defaults(array('log_floor_keep_days' => 0))['log_floor_keep_days'] === 7 && gv_cfg_defaults(array('log_floor_keep_days' => 'x'))['log_floor_keep_days'] === 7 && gv_cfg_defaults(array('log_floor_keep_days' => 30))['log_floor_keep_days'] === 30);
t_ok('both keys are whitelisted overlay settings with bounds (keep days 1..3650, bool only)', gv_overlay_validate('log_floor_delete', true)[0] === true && gv_overlay_validate('log_floor_delete', 'yes')[0] === false
	&& gv_overlay_validate('log_floor_keep_days', 1)[0] === true && gv_overlay_validate('log_floor_keep_days', 0)[0] === false && gv_overlay_validate('log_floor_keep_days', 3651)[0] === false);

// --------------------------------------------------------------------------
t_section('Redis roundtrip (optional)');

$redis_bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null'));
if ($redis_bin === '') {
	t_skip('redis INCR/EXPIRE roundtrip', 'redis-server not installed in this environment');
} else {
	$port = (int)(getenv('GV_TEST_PORT') ?: 63780) + 10;
	$pid  = sys_get_temp_dir() . '/gv-selftest-redis-' . getmypid() . '.pid';
	@shell_exec(escapeshellarg($redis_bin) . ' --port ' . $port . ' --bind 127.0.0.1'
		. ' --save "" --appendonly no --daemonize yes --pidfile ' . escapeshellarg($pid)
		. ' >/dev/null 2>&1');
	$conn = false;
	for ($i = 0; $i < 50 && !$conn; $i++) {
		$conn = gv_redis_connect(array('host' => '127.0.0.1', 'port' => $port, 'timeout' => 0.2));
		if (!$conn) { usleep(100000); }
	}
	if (!$conn) {
		t_skip('redis INCR/EXPIRE roundtrip', 'local redis-server did not start');
	} else {
		$key = 'gv:selftest:' . getmypid();
		gv_redis_cmd($conn, array('DEL', $key));
		t_ok('redis PING replies PONG', gv_redis_cmd($conn, array('PING')) === 'PONG');
		t_ok('redis INCR returns 1 on a fresh key', gv_r_incr($conn, $key) === 1);
		t_ok('redis INCR returns 2 on the second call', gv_r_incr($conn, $key) === 2);
		t_ok('redis EXPIRE returns 1', gv_r_expire($conn, $key, 60) === 1);
		t_ok('redis TTL is set', (int)gv_redis_cmd($conn, array('TTL', $key)) > 0);
		t_ok('redis GET returns the bulk string', gv_r_get($conn, $key) === '2');
		t_ok('redis GET on a missing key returns null', gv_r_get($conn, $key . ':missing') === null);
		t_ok('redis SETEX returns OK', gv_r_setex($conn, $key . ':hp', 60, '1') === 'OK');
		t_ok('redis error reply returns false', gv_redis_cmd($conn, array('INCR')) === false);
		t_ok('counter bump against live redis counts up', gv_bump($conn, $key . ':b', 60) === 1
			&& gv_bump($conn, $key . ':b', 60) === 2);

		// FIX #10: a counter is created with its TTL in one atomic command, so a
		// key can never exist without an expiry (which became a permanent 429
		// once it crossed the limit).
		$nxk = $key . ':nx';
		gv_redis_cmd($conn, array('DEL', $nxk));
		t_ok('gv_r_set_nx_ex creates a fresh key and returns OK',
			gv_r_set_nx_ex($conn, $nxk, 60, 1) === 'OK');
		t_ok('the created key already carries a ttl',
			(int)gv_redis_cmd($conn, array('TTL', $nxk)) > 0);
		t_ok('gv_r_set_nx_ex on an existing key returns null and leaves it intact',
			gv_r_set_nx_ex($conn, $nxk, 60, 99) === null && gv_r_get($conn, $nxk) === '1');
		$bk = $key . ':bump';
		gv_redis_cmd($conn, array('DEL', $bk));
		t_ok('gv_bump sets a ttl on the very first hit',
			gv_bump($conn, $bk, 60) === 1 && (int)gv_redis_cmd($conn, array('TTL', $bk)) > 0);
		t_ok('gv_bump keeps counting at the same threshold past the first hit',
			gv_bump($conn, $bk, 60) === 2 && gv_bump($conn, $bk, 60) === 3);
		gv_redis_cmd($conn, array('DEL', $nxk, $bk));

		// --- Phase 2 verdict reads against a live keyspace -----------------
		$vip = '203.0.113.77';
		t_ok('no verdict reads as an empty string', gv_bot_verdict($conn, $vip) === '');
		gv_r_setex($conn, 'gv:botok:' . $vip, 60, '1');
		t_ok('a botok verdict reads as ok', gv_bot_verdict($conn, $vip) === 'ok');
		gv_r_setex($conn, 'gv:botbad:' . $vip, 60, '1');
		t_ok('a botbad verdict wins over botok', gv_bot_verdict($conn, $vip) === 'bad');
		gv_redis_cmd($conn, array('DEL', 'gv:botbad:' . $vip));
		gv_redis_cmd($conn, array('DEL', 'gv:botok:' . $vip));
		t_ok('deleting both verdicts returns to no signal', gv_bot_verdict($conn, $vip) === '');
		t_ok('verdict reads in degraded mode return no signal',
			gv_bot_verdict(false, $vip) === '');

		// A revoked bot claim: +35 lands in the static score, so it counts even
		// with every signal toggle off. A typical impersonator sends a bare
		// Googlebot UA with no Accept-Language and few headers.
		$fake_sc = 15 + 15 + 35;                  // NO_AL plus FEW_HDR plus BOT_FAKE
		t_ok('a revoked bot claim blocks even with every signal toggle off',
			gv_decide(gv_effective_score($fake_sc, 0, -1, -1, $shadow_cfg), false, true, 'm', 60, '') === '403');
		t_ok('the same headers without BOT_FAKE are only challenged',
			gv_decide(gv_effective_score(30, 0, -1, -1, $shadow_cfg), false, true, 'm', 60, '') === 'challenge');
		t_ok('BOT_FAKE alone does not block: an impersonator is still judged on its merits',
			gv_decide(gv_effective_score(35, 0, -1, -1, $shadow_cfg), false, true, 'm', 60, '') === 'challenge');

		// --- operator overrides against a live keyspace --------------------
		$odev = 'overridedev';
		$oip  = '203.0.113.88';
		t_ok('no override keys reads as no signal', gv_override($conn, $oip, $odev) === '');
		gv_r_setex($conn, 'gv:deny:' . $oip, 60, '1');
		t_ok('an ip deny is read even without a device',
			gv_override($conn, $oip, '') === 'deny');
		gv_r_setex($conn, 'gv:allow:' . $odev, 60, '1');
		t_ok('a device allow wins over an ip deny',
			gv_override($conn, $oip, $odev) === 'allow');
		gv_r_setex($conn, 'gv:deny:' . $odev, 60, '1');
		t_ok('a device allow wins over a device deny',
			gv_override($conn, $oip, $odev) === 'allow');
		gv_redis_cmd($conn, array('DEL', 'gv:allow:' . $odev));
		t_ok('removing the allow leaves the device deny in force',
			gv_override($conn, $oip, $odev) === 'deny');
		gv_redis_cmd($conn, array('DEL', 'gv:deny:' . $odev, 'gv:deny:' . $oip));
		t_ok('device keys are not read for an empty device id',
			gv_override($conn, $oip, '') === '');

		// A stuck customer who never completed the handshake has only an ip, so
		// gv:allow:{ip} must be honoured and must beat gv:deny:{ip}.
		gv_r_setex($conn, 'gv:allow:' . $oip, 60, '1');
		t_ok('an ip allow is read even without a device',
			gv_override($conn, $oip, '') === 'allow');
		gv_r_setex($conn, 'gv:deny:' . $oip, 60, '1');
		t_ok('an ip allow beats an ip deny',
			gv_override($conn, $oip, '') === 'allow');
		t_ok('an ip allow still applies when a device id is present',
			gv_override($conn, $oip, $odev) === 'allow');
		gv_redis_cmd($conn, array('DEL', 'gv:allow:' . $oip, 'gv:deny:' . $oip));

		// --- temporary challenge / CAPTCHA overrides (chal:<id>, '1' = challenge, 'c' = CAPTCHA) ---------------------------
		gv_r_setex($conn, 'gv:chal:' . $oip, 60, '1');
		t_ok('chal: an ip challenge key is read as a challenge override, with no device', gv_override($conn, $oip, '') === 'challenge');
		gv_r_setex($conn, 'gv:chal:' . $odev, 60, 'c');
		t_ok('chal: a device CAPTCHA key beats an ip challenge key (the CAPTCHA is the stricter)', gv_override($conn, $oip, $odev) === 'captcha');
		gv_r_setex($conn, 'gv:deny:' . $oip, 60, '1');
		t_ok('chal: a deny beats a CAPTCHA and a challenge', gv_override($conn, $oip, $odev) === 'deny');
		gv_r_setex($conn, 'gv:allow:' . $oip, 60, '1');
		t_ok('chal: an allow beats a deny, a CAPTCHA and a challenge (the rescue always works)', gv_override($conn, $oip, $odev) === 'allow');
		gv_redis_cmd($conn, array('DEL', 'gv:allow:' . $oip, 'gv:deny:' . $oip, 'gv:chal:' . $odev));
		t_ok('chal: the ip challenge is left in force', gv_override($conn, $oip, $odev) === 'challenge');
		gv_redis_cmd($conn, array('DEL', 'gv:chal:' . $oip));
		gv_redis_cmd($conn, array('SET', 'gv:chal:' . $oip, '1', 'PX', '150'));
		t_ok('chal: it is read while it lives', gv_override($conn, $oip, '') === 'challenge');
		usleep(300000);
		t_ok('chal: it expires by itself (TTL) and the request is back to normal', gv_override($conn, $oip, '') === '');
		gv_r_setex($conn, 'gv:chal:' . $oip, 60, 'zz');
		t_ok('chal: any other value is no signal (a failed or foreign read never restricts)', gv_override($conn, $oip, '') === '');
		gv_redis_cmd($conn, array('DEL', 'gv:chal:' . $oip));

		$vdev = 'selftestdev';
		gv_r_setex($conn, 'gv:rep:' . $vdev, 60, '-20');
		gv_r_setex($conn, 'gv:ml:' . $vdev, 60, '75');
		t_ok('a signed reputation round-trips through redis',
			(int)gv_r_get($conn, 'gv:rep:' . $vdev) === -20);
		t_ok('an anomaly level round-trips through redis',
			(int)gv_r_get($conn, 'gv:ml:' . $vdev) === 75);
		t_ok('a missing reputation is not numeric and folds as neutral',
			is_numeric(gv_r_get($conn, 'gv:rep:missing')) === false);

		gv_redis_cmd($conn, array('FLUSHALL'));
		gv_redis_cmd($conn, array('SHUTDOWN', 'NOSAVE'));
		gv_redis_close($conn);
	}
	if (is_file($pid)) { @unlink($pid); }
}

// --------------------------------------------------------------------------
t_section('IP lists: compiled allow / block files');

$IPL_TMP = sys_get_temp_dir() . '/gv-iplist-selftest-' . getmypid();
@mkdir($IPL_TMP, 0775, true);
register_shutdown_function(function () use ($IPL_TMP) {
	foreach ((array)glob($IPL_TMP . '/*/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)glob($IPL_TMP . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
	@rmdir($IPL_TMP);
});
function t_ipl_dir($name, array $files) {
	global $IPL_TMP;
	$d = $IPL_TMP . '/' . $name;
	@mkdir($d, 0775, true);
	foreach ($files as $fn => $bytes) { file_put_contents($d . '/' . $fn, $bytes); }
	putenv('GV_LISTS_DIR=' . $d);
	gv_geo_state(true);
	return $d;
}
$MON = 0x8000;
$a4 = array(array_merge(gf_cidr4('198.51.100.0/24'), array(2 | $MON)), array_merge(gf_cidr4('203.0.113.0/24'), array(1)), array(4294967295, 4294967295, 3));
$a6 = array(array_merge(gf_cidr6('2001:db8::/32'), array(1)));
$b4 = array(array_merge(gf_cidr4('0.0.0.0/32'), array(7)), array_merge(gf_cidr4('198.51.100.0/24'), array(9)));
t_ipl_dir('ok', array('allow.bin' => gf_pack(3, $a4, $a6), 'block.bin' => gf_pack(3, $b4, array(), 1700000000, 'iplists-block')));
$ic = function ($ip) { return gv_iplist_check($ip); };
t_ok('iplist: an address inside an allow range is a hit; its index and mode come from the value',
	$ic('203.0.113.77')['allow'] === array('idx' => 1, 'monitor' => false) && $ic('203.0.113.77')['block'] === null);
t_ok('iplist: the monitor bit is read (bit 15), the index is the low 15 bits',
	$ic('198.51.100.5')['allow'] === array('idx' => 2, 'monitor' => true) && $ic('198.51.100.5')['block'] === array('idx' => 9, 'monitor' => false));
t_ok('iplist: first and last address of a range, a gap, below the first range, the very last IPv4 address',
	$ic('203.0.113.0')['allow'] !== null && $ic('203.0.113.255')['allow'] !== null && $ic('203.0.114.0')['allow'] === null && $ic('203.0.112.255')['allow'] === null
	&& $ic('255.255.255.255')['allow']['idx'] === 3 && $ic('0.0.0.0')['block']['idx'] === 7 && $ic('0.0.0.1')['block'] === null);
t_ok('iplist: IPv6, IPv4-mapped IPv6 and a miss', $ic('2001:db8::1')['allow'] !== null && $ic('2001:db9::1')['allow'] === null
	&& $ic('::ffff:203.0.113.5')['allow'] !== null && $ic('::ffff:203.0.114.5')['allow'] === null);
t_ok('iplist: an empty or malformed address is no match, no exception', $ic('') === array('allow' => null, 'block' => null) && $ic('nope')['allow'] === null && $ic('1.2.3')['block'] === null);
t_ok('iplist: the log reason carries IPL_ALLOW / IPL_BLOCK, SH_ for monitor, and the id from lists.json',
	gv_iplist_reason('allow', array('idx' => 1, 'monitor' => false)) === 'IPL_ALLOW:list1' && gv_iplist_reason('block', array('idx' => 5, 'monitor' => true)) === 'SH_IPL_BLOCK:list5');
t_ipl_dir('named', array('lists.json' => json_encode(array('v' => 1, 'lists' => array(array('id' => 'scrapers', 'idx' => 4), array('id' => 'bad id!', 'idx' => 5), array('idx' => 6))))));
t_ok('iplist: the id is looked up in lists.json on a hit; a missing, odd or absent id falls back to list<idx>',
	gv_iplist_id(4) === 'scrapers' && gv_iplist_id(5) === 'list5' && gv_iplist_id(6) === 'list6' && gv_iplist_id(99) === 'list99');
$errlog = $GV_TMP_LOGS . '/guard-errors.log';
@unlink($errlog);
foreach ((array)glob($GV_TMP_LOGS . '/.err-*') as $mk) { @unlink($mk); }
t_ipl_dir('none', array());
t_ok('iplist: no file = no list: no match and NOTHING logged (that is the normal state)', $ic('203.0.113.5') === array('allow' => null, 'block' => null) && !is_file($errlog));
$good_l = gf_pack(3, $a4, $a6);
t_ipl_dir('magic', array('allow.bin' => 'XXXX' . substr($good_l, 4)));
t_ok('iplist: wrong magic is no match', $ic('203.0.113.5')['allow'] === null);
t_ipl_dir('trunc', array('allow.bin' => substr($good_l, 0, 128 + 11)));
t_ok('iplist: a truncated file is no match, and logged once', $ic('203.0.113.5')['allow'] === null && is_file($errlog) && strpos(file_get_contents($errlog), 'geo_corrupt') !== false);
t_ipl_dir('short', array('allow.bin' => 'GVRG'));
t_ok('iplist: a file shorter than the header is no match', $ic('203.0.113.5')['allow'] === null);
t_ipl_dir('kind', array('allow.bin' => gf_pack(2, array(array(1, 2, 5)), array())));
t_ok('iplist: an ASN file used as an IP list is refused', $ic('0.0.0.1')['allow'] === null);
t_ipl_dir('vsize', array('allow.bin' => substr($good_l, 0, 7) . "\x00" . substr($good_l, 8)));
t_ok('iplist: a list file with the wrong value size is refused', $ic('203.0.113.5')['allow'] === null);
t_ipl_dir('ok3', array('allow.bin' => $good_l));
t_ok('iplist: a good file after a bad one works again (state reset)', $ic('203.0.113.5')['allow'] !== null);
t_ipl_dir('onlyblock', array('block.bin' => gf_pack(3, $b4, array())));
t_ok('iplist: only the block file present: allow is null, block works', $ic('198.51.100.9') === array('allow' => null, 'block' => array('idx' => 9, 'monitor' => false)));

// The tail search (64 records or fewer in one read) against a brute-force scan, every table size from 1 to 200.
mt_srand(5);
$bad = 0;
for ($n = 1; $n <= 200; $n += ($n < 70 ? 1 : 13)) {
	$r4 = array(); $pos = 1000;
	for ($i = 0; $i < $n; $i++) { $len = mt_rand(0, 20); $r4[] = array($pos, $pos + $len, $i + 1); $pos += $len + mt_rand(2, 30); }
	t_ipl_dir('scan' . $n, array('allow.bin' => gf_pack(3, $r4, array())));
	for ($q = 900; $q < $pos + 40; $q++) {
		$want = null;
		foreach ($r4 as $r) { if ($q >= $r[0] && $q <= $r[1]) { $want = $r[2]; break; } }
		$got = $ic(long2ip($q))['allow'];
		if (($got === null ? null : $got['idx']) !== $want) { $bad++; }
		if ($q % 7 === 0) { gv_geo_state(true); }
	}
}
t_ok('iplist: the binary search with its in-memory tail agrees with a linear scan on every address of tables of 1..200 ranges (' . $bad . ' mismatches)', $bad === 0);
$big4 = array(); $pos = 16777216;
for ($i = 0; $i < 5000; $i++) { $big4[] = array($pos, $pos + 99, ($i % 40) + 1); $pos += 150; }
t_ipl_dir('big', array('allow.bin' => gf_pack(3, $big4, array())));
$bad = 0;
for ($i = 0; $i < 5000; $i += 7) {
	$s = $big4[$i][0];
	foreach (array($s => true, $s + 99 => true, $s + 100 => false, $s - 1 => false) as $a => $want) {
		if ($i === 0 && $a === $s - 1) { continue; }
		if (($ic(long2ip($a))['allow'] !== null) !== $want) { $bad++; }
	}
}
t_ok('iplist: a 5000-range table, boundaries of every 7th range (' . $bad . ' wrong)', $bad === 0);

// What gv_run does with a hit: spelled out in the source, checked here so the guarantees cannot drift.
$gsrc = file_get_contents(__DIR__ . '/../guard/guard.php');
$strip = function ($code) { return preg_replace('#^\s*//.*$#m', '', $code); };   // code only: the comments talk about Redis and the holdout
$a1 = strpos($gsrc, '// 1b. Enforced IP block list');
$a2 = strpos($gsrc, '// 2. Verify handshake intercept');
$a3 = strpos($gsrc, '// 3a. IP lists');
$a3b = strpos($gsrc, '// 3b. Access rules');
$blk1 = ($a1 !== false && $a2 > $a1) ? $strip(substr($gsrc, $a1, $a2 - $a1)) : '';
$blk = ($a3 !== false && $a3b > $a3) ? $strip(substr($gsrc, $a3, $a3b - $a3)) : '';
t_ok('iplist: the enforced block check (1b) sits before the challenge handshake (2); the allow check (3a) after the exemptions and before the rules and every Redis call',
	$a1 !== false && $a1 < $a2 && $a2 < strpos($gsrc, 'gv_is_exempt($f', $a2) && strpos($gsrc, 'gv_is_exempt($f', $a2) < $a3 && $a3b > $a3 && strpos($gsrc, '$conn = gv_redis_connect($cfg[\'redis\'], $log);', $a3) > $a3b
	&& strpos($gsrc, 'gv_redis_connect', $a1) > $a2);
t_ok('iplist: 1b and 3a make no Redis round trip and no network request', $blk1 !== '' && $blk !== '' && !preg_match('/gv_redis|gv_bump|gv_r_|gethostby|dns_|curl_|fsockopen/', $blk1 . $blk));
t_ok('iplist: an enforced block sends 403 and exits before the handshake; an enforced allow returns before any Redis or rule code; monitor only adds a reason',
	strpos($blk1, "gv_emit(\$f, \$st, '403'") !== false && strpos($blk1, 'gv_send_403();') !== false && strpos($blk1, 'exit;') !== false
	&& strpos($blk, "gv_emit(\$f, \$st, 'allow_override'") !== false && strpos($blk, "['monitor']") !== false && strpos($blk1, "['monitor']") !== false);
t_ok('iplist: the block check keeps the exemptions and lets an enforced allow list win', strpos($blk1, 'gv_is_exempt(') !== false && strpos($blk1, "\$ipl['allow'] === null || \$ipl['allow']['monitor']") !== false);
t_ok('iplist: a block list is not applied while the secret is unconfigured (monitor-first), an allow list is', strpos($blk1, "\$cfg['secret'] !== 'CHANGE_ME'") !== false && strpos($blk, "\$cfg['secret'] !== 'CHANGE_ME'") !== false
	&& strpos($blk, "\$ipl['allow'] !== null") !== false);
t_ok('iplist: lists do not depend on enforce.block / the holdout', strpos($blk1 . $blk, "enforce'") === false && strpos($blk1 . $blk, 'holdout') === false && strpos($blk1 . $blk, 'gv_is_holdout') === false);
putenv('GV_LISTS_DIR');
gv_geo_state(true);

// --------------------------------------------------------------------------
t_section('Image CAPTCHA: image, answer, nonce, token level, rule action, headless score');

$CAP_CFG = gv_cfg_defaults(array('secret' => 'cap-secret'));
$has_gd = function_exists('imagettftext');
t_ok('captcha: the five levels carry the preset table (length, charset, warp, noise, overlap, time)',
	gv_captcha_levels() === array(
		1 => array('length' => 4, 'charset' => 'digits', 'warp' => 'low',    'noise' => 'few',    'overlap' => 'no',     'time' => 180),
		2 => array('length' => 5, 'charset' => 'digits', 'warp' => 'low',    'noise' => 'few',    'overlap' => 'no',     'time' => 150),
		3 => array('length' => 5, 'charset' => 'digits', 'warp' => 'medium', 'noise' => 'medium', 'overlap' => 'slight', 'time' => 120),
		4 => array('length' => 6, 'charset' => 'alnum',  'warp' => 'high',   'noise' => 'many',   'overlap' => 'yes',    'time' => 90),
		5 => array('length' => 7, 'charset' => 'alnum',  'warp' => 'high',   'noise' => 'many',   'overlap' => 'yes',    'time' => 60)));
$cp = function (array $c) use ($CAP_CFG) { return gv_captcha_params(array_merge($CAP_CFG, array('captcha' => array_merge($CAP_CFG['captcha'], $c)))); };
t_ok('captcha: a level sets every value; the default level is 2', $cp(array())['level'] === 2 && $cp(array('level' => 4))['length'] === 6 && $cp(array('level' => 4))['charset'] === 'alnum' && $cp(array('level' => 1))['time'] === 180);
t_ok('captcha: every value can be overridden on top of the level; "auto" and 0 mean the level; junk falls back to the level',
	$cp(array('level' => 1, 'length' => 6, 'charset' => 'alnum', 'warp' => 'high', 'noise' => 'many', 'overlap' => 'yes', 'time_limit' => 45)) === array('length' => 6, 'charset' => 'alnum', 'warp' => 'high', 'noise' => 'many', 'overlap' => 'yes', 'time' => 45, 'level' => 1)
	&& $cp(array('level' => 3, 'length' => 0, 'charset' => 'auto', 'time_limit' => 0))['length'] === 5 && $cp(array('level' => 9))['level'] === 2 && $cp(array('length' => 99, 'warp' => 'x'))['warp'] === 'low' && $cp(array('length' => 99))['length'] === 5);
t_ok('captcha: the answer alphabet has no ambiguous character: digits only, or letters without O I S Z B and digits without 0 1 2 5 8',
	gv_captcha_charset('digits') === '0123456789' && !preg_match('/[OISZB01258]/', gv_captcha_charset('alnum')) && preg_match('/^[A-Z0-9]+$/', gv_captcha_charset('alnum')) === 1);
$amb = 0; $badlen = 0;
for ($i = 0; $i < 400; $i++) {
	$a = gv_captcha_answer(6, 'alnum');
	if (preg_match('/[^34679ACDEFGHJKLMNPQRTUVWXY]/', $a)) { $amb++; }
	if (strlen($a) !== 6 || !ctype_digit(gv_captcha_answer(5, 'digits')) || strlen(gv_captcha_answer(5, 'digits')) !== 5) { $badlen++; }
}
t_ok('captcha: 400 generated answers have the right length and alphabet (' . $amb . ' / ' . $badlen . ' bad)', $amb === 0 && $badlen === 0);
t_ok('captcha: Persian and Arabic-Indic digits become Latin; spaces, zero-width and direction marks go; letters are upper-cased',
	gv_captcha_normalize('۱۲۳۴۵') === '12345' && gv_captcha_normalize('٦٧٨٩٠') === '67890' && gv_captcha_normalize(' 1 ۲ 3 ') === '123' && gv_captcha_normalize("a\xE2\x80\x8Cb\xE2\x80\x8Fc\xC2\xA0d") === 'ABCD'
	&& gv_captcha_normalize('ab3k') === 'AB3K' && gv_captcha_normalize('') === '' && strlen(gv_captcha_normalize(str_repeat('1', 500))) === 64 && gv_captcha_normalize('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩') === '01234567890123456789');
// The image, at every level.
if (!$has_gd) {
	t_skip('captcha: image generation at every level (PNG, size, characters)', 'PHP GD is not installed here: the fallback tests below still run');
} else {
	$bad = array();
	foreach (array(1, 2, 3, 4, 5) as $lv) {
		$pp = $cp(array('level' => $lv));
		$ans = gv_captcha_answer($pp['length'], $pp['charset']);
		$png = gv_captcha_image($ans, $pp, $lv);
		$info = @getimagesizefromstring($png);
		if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n" || !$info || $info[2] !== IMAGETYPE_PNG || $info[1] !== 76 || strlen($ans) !== $pp['length']) { $bad[] = 'level ' . $lv; }
		if ($info && $info[0] < $pp['length'] * 20) { $bad[] = 'width ' . $lv; }
	}
	t_ok('captcha: every level draws a real PNG of the right height, a width that grows with the length, and a bounded size' . ($bad ? ' (bad: ' . implode(',', $bad) . ')' : ''), !$bad);
	$p1 = $cp(array('level' => 1)); $p5 = $cp(array('level' => 5));
	$w1 = getimagesizefromstring(gv_captcha_image('1234', $p1, 1))[0]; $w5 = getimagesizefromstring(gv_captcha_image('ABCDEFG', $p5, 1))[0];
	t_ok('captcha: a longer answer is a wider image (4 chars vs 7 chars)', $w5 > $w1);
	t_ok('captcha: the same text and seed draw the same image, another seed another image, another text another image',
		gv_captcha_image('4821', $p1, 7) === gv_captcha_image('4821', $p1, 7) && gv_captcha_image('4821', $p1, 7) !== gv_captcha_image('4821', $p1, 8) && gv_captcha_image('4821', $p1, 7) !== gv_captcha_image('4822', $p1, 7));
	t_ok('captcha: a harder level draws a busier picture than an easier one (more bytes of PNG: noise, warp, overlap)', strlen(gv_captcha_image('482137', $cp(array('level' => 5, 'length' => 6)), 3)) > strlen(gv_captcha_image('482137', $cp(array('level' => 1, 'length' => 6)), 3)));
	$t0 = microtime(true);
	for ($i = 0; $i < 50; $i++) { gv_captcha_image('48213', $cp(array('level' => 3)), $i); }
	t_ok('captcha: a level 3 image takes well under 20 ms', (microtime(true) - $t0) / 50 < 0.02);
	t_ok('captcha: the shipped font and its licence are in guard/', is_file(GV_CAPTCHA_FONT) && is_file(__DIR__ . '/../guard/captcha-font.LICENSE.txt') && strpos(file_get_contents(__DIR__ . '/../guard/captcha-font.LICENSE.txt'), 'Permission is hereby granted') !== false);
}
// GD missing: the fallback.
putenv('GV_CAPTCHA_NO_GD=1');
t_ok('captcha: with GD "missing" the image is not available and nothing is drawn', gv_captcha_available() === false && gv_captcha_image('1234', $cp(array()), 1) === '');
$fb_f = array('ua' => 'ua', 'ip' => '1.2.3.4');
ob_start(); gv_captcha_serve(array_merge($CAP_CFG, array('secret' => 'cap-secret')), $fb_f, 14); $fb = ob_get_clean();
t_ok('captcha: without GD a captcha action serves the proof-of-work challenge with the requested difficulty (a four-part nonce, no image)',
	preg_match("/var N = '([0-9a-f.]+)', B = 14,/", $fb, $m) === 1 && count(explode('.', $m[1])) === 4 && strpos($fb, 'data:image') === false && strpos($fb, 'gv-cform') === false);
putenv('GV_CAPTCHA_NO_GD');
t_ok('captcha: and the GD check is back on once the knob is gone', gv_captcha_available() === $has_gd);

// The nonce: answer commitment, binding, expiry.
$cn = gv_captcha_nonce_make('cap-secret', 'ua/1', '203.0.113.5', 12, 150, '4821');
$cx = explode('.', $cn);
t_ok('captcha nonce: six parts, the PoW nonce parser refuses it and the CAPTCHA parser refuses a PoW nonce', count($cx) === 6 && gv_nonce_parse($cn) === false && gv_captcha_nonce_parse(gv_nonce_make('cap-secret', 'ua/1', '203.0.113.5', 12)) === false
	&& gv_captcha_nonce_parse($cn)[2] === 12 && gv_captcha_nonce_parse($cn)[3] === 150);
t_ok('captcha nonce: the answer is NOT in the nonce (only an HMAC of it), whatever the case or the digits typed',
	!in_array('4821', $cx, true) && gv_captcha_answer_ok($cn, 'cap-secret', '4821') && gv_captcha_answer_ok($cn, 'cap-secret', ' ۴۸۲۱ ') && gv_captcha_answer_ok($cn, 'cap-secret', '٤٨٢١')
	&& !gv_captcha_answer_ok($cn, 'cap-secret', '4822') && !gv_captcha_answer_ok($cn, 'cap-secret', '') && !gv_captcha_answer_ok($cn, 'other-secret', '4821') && !gv_captcha_answer_ok('garbage', 'cap-secret', '4821'));
$cn2 = gv_captcha_nonce_make('cap-secret', 'ua/1', '203.0.113.5', 0, 60, 'ab3k');
t_ok('captcha nonce: letters are case-insensitive', gv_captcha_answer_ok($cn2, 'cap-secret', 'AB3K') && gv_captcha_answer_ok($cn2, 'cap-secret', 'aB3k') && !gv_captcha_answer_ok($cn2, 'cap-secret', 'AB3L'));
t_ok('captcha nonce: ok for its own UA and IP, bad for another UA, another IP, another secret, a flipped byte, a swapped answer commitment',
	gv_captcha_nonce_state($cn, 'cap-secret', 'ua/1', '203.0.113.5') === 'ok' && gv_captcha_nonce_state($cn, 'cap-secret', 'ua/2', '203.0.113.5') === 'bad' && gv_captcha_nonce_state($cn, 'cap-secret', 'ua/1', '203.0.113.6') === 'bad'
	&& gv_captcha_nonce_state($cn, 'x', 'ua/1', '203.0.113.5') === 'bad' && gv_captcha_nonce_state(substr($cn, 0, -1) . ($cn[strlen($cn) - 1] === '0' ? '1' : '0'), 'cap-secret', 'ua/1', '203.0.113.5') === 'bad'
	&& gv_captcha_nonce_state(implode('.', array($cx[0], $cx[1], $cx[2], $cx[3], str_repeat('0', 16), $cx[5])), 'cap-secret', 'ua/1', '203.0.113.5') === 'bad');
t_ok('captcha nonce: the time limit is part of the signed nonce: ok at 149 s, expired at 150 s, "bad" for a nonce from the future, a limit changed by the client is bad',
	gv_captcha_nonce_state($cn, 'cap-secret', 'ua/1', '203.0.113.5', (int)$cx[0] + 149) === 'ok' && gv_captcha_nonce_state($cn, 'cap-secret', 'ua/1', '203.0.113.5', (int)$cx[0] + 150) === 'exp'
	&& gv_captcha_nonce_state($cn, 'cap-secret', 'ua/1', '203.0.113.5', (int)$cx[0] - 100) === 'bad' && gv_captcha_nonce_state(implode('.', array($cx[0], $cx[1], $cx[2], '3600', $cx[4], $cx[5])), 'cap-secret', 'ua/1', '203.0.113.5') === 'bad');
t_ok('captcha nonce: without bind_ip the IP is not part of the binding (empty on both sides)', gv_captcha_nonce_state(gv_captcha_nonce_make('s', 'u', '', 0, 60, '1234'), 's', 'u', '') === 'ok');
t_ok('captcha nonce: parser limits (bits 0-24, time 1-3600, hex shapes)', gv_captcha_nonce_parse('1.' . str_repeat('a', 16) . '.25.60.' . str_repeat('b', 16) . '.' . str_repeat('c', 64)) === false
	&& gv_captcha_nonce_parse('1.' . str_repeat('a', 16) . '.12.0.' . str_repeat('b', 16) . '.' . str_repeat('c', 64)) === false && gv_captcha_nonce_parse('1.' . str_repeat('a', 16) . '.12.3601.' . str_repeat('b', 16) . '.' . str_repeat('c', 64)) === false
	&& gv_captcha_nonce_parse('1.' . str_repeat('a', 16) . '.12.60.' . str_repeat('b', 15) . '.' . str_repeat('c', 64)) === false && gv_captcha_nonce_parse('') === false);
t_ok('captcha: the escalation flag is a signed expiry that grants nothing', gv_capflag_ok(gv_capflag_make('s'), 's') && !gv_capflag_ok(gv_capflag_make('s'), 't') && !gv_capflag_ok(gv_capflag_make('s', -5), 's') && !gv_capflag_ok('x', 's') && !gv_capflag_ok('', 's'));

// Escalation flag in Redis + the degraded (Redis down) CAPTCHA: the helpers and the wiring.
$bc = array('captcha' => array('require_pow' => 1));
t_ok('captcha bits: the configured difficulty while Redis is up; require_pow off means none',
	gv_captcha_pow_bits($bc, 14, false) === 14 && gv_captcha_pow_bits(array('captcha' => array('require_pow' => 0)), 14, false) === 0);
t_ok('captcha bits: Redis down raises it to at least 20 (also with require_pow off), never lowers a higher one, never above 24',
	gv_captcha_pow_bits($bc, 14, true) === 20 && gv_captcha_pow_bits(array('captcha' => array('require_pow' => 0)), 0, true) === 20
	&& gv_captcha_pow_bits($bc, 22, true) === 22 && gv_captcha_pow_bits($bc, 30, true) === 24);
$bn = 'nonce.abc'; $bl = null;
for ($i = 0; $bl === null; $i++) { if (gv_pow_ok($bn, (string)$i, 8)) { $bl = $i; } }
t_ok('captcha pow: below 20 bits the proof covers the nonce alone (background solving), whatever the answer header says',
	gv_captcha_pow_ok($bn, 'x', (string)$bl, 8) === true && gv_captcha_pow_ok($bn, '', (string)$bl, 8) === true);
$bf = null; for ($i = 0; $i < 20000000 && $bf === null; $i++) { if (gv_pow_ok($bn . ':4821', (string)$i, 20)) { $bf = $i; } }
t_ok('captcha pow: a solved bound proof is good for ITS answer only (another guess needs its own work)',
	$bf !== null && gv_captcha_pow_ok($bn, '4821', (string)$bf, 20) === true && gv_captcha_pow_ok($bn, '4822', (string)$bf, 20) === false && gv_captcha_pow_ok($bn, '', (string)$bf, 20) === false);
$ke = array('ipn' => 'ip1', 'ua' => 'Mozilla A'); $ke2 = array('ipn' => 'ip1', 'ua' => 'Mozilla B'); $ke3 = array('ipn' => 'ip2', 'ua' => 'Mozilla A');
t_ok('escalation flag key: cesc:<md5>, stable for one ip + UA, different for another UA or another IP',
	preg_match('/^.*cesc:[0-9a-f]{32}$/', gv_cesc_key($ke)) === 1 && gv_cesc_key($ke) === gv_cesc_key($ke) && gv_cesc_key($ke) !== gv_cesc_key($ke2) && gv_cesc_key($ke) !== gv_cesc_key($ke3));
$gsrc = file_get_contents(__DIR__ . '/../guard/guard.php');
t_ok('escalation flag: written (SET .. EX 600) or read (GET) inside the handshake pipeline, read in the request pipeline: no extra connect or pipeline',
	strpos($gsrc, "array('SET', gv_cesc_key(\$f), '1', 'EX', '600')") !== false && strpos($gsrc, "array('GET', gv_cesc_key(\$f))") !== false);
$cj = gv_captcha_js('n.n', 20, array());
t_ok('captcha page script: the solver midstate is set up per subject and an answer-bound proof is solved at submit', strpos($cj, 'function setup(') !== false && strpos($cj, 'bound') !== false);
$dg = ''; ob_start(); gv_captcha_serve(array_merge($CAP_CFG, array('secret' => 'cap-secret')), array('ua' => 'ua', 'ip' => '1.2.3.4'), 20); $dg = ob_get_clean();
t_ok('captcha serve: with 20 bits the page carries B = 20 (bound proof) in a six-part nonce',
	!$has_gd || (preg_match("/var N = '([0-9a-f.]+)', B = 20,/", $dg, $m) === 1 && count(explode('.', $m[1])) === 6));
t_ok('captcha degraded length: at least 6 characters, a longer configured length is kept (max 8), the charset is untouched',
	gv_captcha_degraded_length(4) === 6 && gv_captcha_degraded_length(5) === 6 && gv_captcha_degraded_length(6) === 6 && gv_captcha_degraded_length(7) === 7 && gv_captcha_degraded_length(0) === 6);
if ($has_gd) {
	// The answer of a served page is only in the nonce as an HMAC: recover it by brute force for the digit levels.
	$len_of = function ($degraded) use ($CAP_CFG) {
		$cfg = array_merge($CAP_CFG, array('secret' => 'cap-secret', 'captcha' => array_merge($CAP_CFG['captcha'], array('level' => 1))));
		ob_start(); gv_captcha_serve($cfg, array('ua' => 'ua', 'ip' => '1.2.3.4'), 20, $degraded); $pg = ob_get_clean();
		if (!preg_match("/var N = '([0-9a-f.]+)'/", $pg, $mm)) { return 0; }
		for ($n = 3; $n <= 6; $n++) {
			for ($i = 0, $max = (int)pow(10, $n); $i < $max; $i++) {
				if (gv_captcha_answer_ok($mm[1], 'cap-secret', str_pad((string)$i, $n, '0', STR_PAD_LEFT))) { return $n; }
			}
		}
		return 0;
	};
	t_ok('captcha degraded: level 1 asks for 4 digits normally and 6 digits (same charset) when served while Redis is down', $len_of(false) === 4 && $len_of(true) === 6);
}

// Token levels: old tokens are PoW level.
$tp = gv_tok_make('tk'); $tc = gv_tok_make('tk', 'nonceid', 'c'); $tc2 = gv_tok_make('tk', 'nonceid', 'c');
t_ok('token level: a token issued the old way (three parts) is level p, a CAPTCHA token (four parts, third = c) is level c, the device id comes from the nonce', count(explode('.', $tp)) === 3 && count(explode('.', $tc)) === 4 && explode('.', $tc)[2] === 'c'
	&& gv_tok_parse($tp, 'tk', 3600)[1] === 'p' && gv_tok_parse($tc, 'tk', 3600)[1] === 'c' && gv_tok_parse($tc, 'tk', 3600)[0] === gv_tok_parse($tc2, 'tk', 3600)[0] && gv_tok_make('tk', 'nonceid') !== '');
t_ok('token level: gv_tok_check still returns the device id for both levels (every existing caller keeps working)', gv_tok_check($tp, 'tk', 3600) === gv_tok_parse($tp, 'tk', 3600)[0] && gv_tok_check($tc, 'tk', 3600) === gv_tok_parse($tc, 'tk', 3600)[0]);
$tcx = explode('.', $tc);
t_ok('token level: a PoW token cannot be upgraded to c (the signature covers the c), a c token cannot be downgraded, a wrong third part, a tampered or expired token',
	gv_tok_parse($tcx[0] . '.' . $tcx[1] . '.c.' . explode('.', $tp)[2], 'tk', 3600) === false && gv_tok_parse($tcx[0] . '.' . $tcx[1] . '.' . $tcx[3], 'tk', 3600) === false
	&& gv_tok_parse($tcx[0] . '.' . $tcx[1] . '.p.' . $tcx[3], 'tk', 3600) === false && gv_tok_parse($tc, 'other', 3600) === false && gv_tok_parse($tc, 'tk', 0) === false && gv_tok_parse('a.b.c.d.e', 'tk', 3600) === false && gv_tok_parse('', 'tk', 3600) === false);

// The rule action.
$rc = array('mode' => 'enforce', 'action' => 'captcha', 'skip_verified_bots' => true, 'pow_bits' => 0);
t_ok('captcha rule: "captcha" is a rule action and is validated like the others', in_array('captcha', gv_rule_actions(), true) && gv_rule_validate(array('id' => 'cp1', 'name' => 'c', 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha', 'priority' => 5,
	'skip_verified_bots' => true, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('x')), 'path' => null, 'expires_at' => 0, 'pow_bits' => 0, 'note' => ''))[0] === true);
t_ok('captcha rule: no token / a PoW-level token -> a CAPTCHA is asked; only a CAPTCHA-level token satisfies it',
	gv_rule_act($rc, 'm', true, true, '', true, true) === array('captcha', 'captcha') && gv_rule_act($rc, 'v', true, true, '', true, true) === array('captcha', 'captcha') && gv_rule_act($rc, 'b', true, true, '', true, true) === array('captcha', 'captcha')
	&& gv_rule_act($rc, 'v', true, true, 'c', true, true) === array('', ''));
t_ok('captcha rule: a non-HTML request, a request that is not gated, and a monitor rule are never asked',
	gv_rule_act($rc, 'm', true, true, '', false, true) === array('', '') && gv_rule_act($rc, 'm', false, true, '', true, true) === array('', '') && gv_rule_act(array_merge($rc, array('mode' => 'monitor')), 'm', true, true, '', true, true) === array('', ''));
t_ok('captcha rule: a token-less POST with gate_post off is a shadow (intended captcha, nothing served)', gv_rule_act($rc, 'm', true, false, '', true, true) === array('captcha', ''));
t_ok('captcha rule: without GD it is the proof-of-work challenge: any token satisfies it, no token gets the PoW page, a non-HTML request is challenged like a challenge rule',
	gv_rule_act($rc, 'm', true, true, '', true, false) === array('challenge', 'challenge') && gv_rule_act($rc, 'v', true, true, '', true, false) === array('', '') && gv_rule_act($rc, 'm', true, true, '', false, false) === array('challenge', 'challenge'));
t_ok('captcha rule: it takes the place of the bot / preview pass like block and challenge', gv_rule_overrides_pass($rc) === true && gv_rule_overrides_pass(array_merge($rc, array('action' => 'log'))) === false);
t_ok('captcha rule: a verified crawler is skipped EVEN with skip_verified_bots off; so is a known-bot UA while Redis is down; an unverified or refuted claim is not',
	gv_rule_bot_skip(array_merge($rc, array('skip_verified_bots' => false)), 'ok', true) === 'verified' && gv_rule_bot_skip(array_merge($rc, array('skip_verified_bots' => false)), '', false) === 'degraded'
	&& gv_rule_bot_skip(array_merge($rc, array('skip_verified_bots' => false)), '', true) === '' && gv_rule_bot_skip(array_merge($rc, array('skip_verified_bots' => false)), 'bad', true) === ''
	&& gv_rule_bot_skip(array_merge($rc, array('action' => 'block', 'skip_verified_bots' => false)), 'ok', true) === '');
$rcache = gv_rules_cache_source(array(array_merge($rc, array('id' => 'cp1', 'enabled' => true, 'priority' => 1, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('x')), 'path' => null, 'expires_at' => 0))));
t_ok('captcha rule: the generated rules cache carries the action like any other', strpos($rcache, "'action' => 'captcha'") !== false);

// Headless signals: pure scoring.
$W = gv_headless_weights($CAP_CFG);
t_ok('headless: the parser reads the fixed set (letter + whole number), ignores unknown letters, refuses the server-side "u", a bad shape or an oversized header',
	gv_headless_parse('w1.h0.t412.i1') === array('w' => 1, 'h' => 0, 't' => 412, 'i' => 1) && gv_headless_parse('w1.z9.l0') === array('w' => 1, 'l' => 0) && gv_headless_parse('u1.w1') === array('w' => 1)
	&& gv_headless_parse('w1.w0') === array('w' => 1) && gv_headless_parse('') === array() && gv_headless_parse('w1;h1') === array() && gv_headless_parse('W1') === array() && gv_headless_parse('w123456') === array() && gv_headless_parse(str_repeat('w1.', 60)) === array()
	&& gv_headless_parse('w1.' . str_repeat('l0.', 20)) === array());
t_ok('headless: each weight defaults as documented and comes from the config (captcha.w_*), an invalid value falls back',
	$W === array('w' => 40, 'h' => 40, 'm' => 25, 'l' => 15, 'c' => 20, 'p' => 10, 'g' => 15, 's' => 20, 'n' => 15, 't' => 20, 'i' => 20, 'u' => 25)
	&& gv_headless_weights(array('captcha' => array('w_webdriver' => 5, 'w_ua_headless' => 101, 'w_no_chrome' => 'x', 'w_too_fast' => 0)))['w'] === 5 && gv_headless_weights(array('captcha' => array('w_ua_headless' => 101)))['h'] === 40
	&& gv_headless_weights(array('captcha' => array('w_no_chrome' => 'x')))['c'] === 20 && gv_headless_weights(array('captcha' => array('w_too_fast' => 0)))['t'] === 0 && gv_headless_weights(array())['w'] === 40);
t_ok('headless: every signal fires with ITS weight and no other (webdriver, headless UA, mismatch, languages, chrome, plugins, webgl, screen, notification)',
	gv_headless_score(array('w' => 1), $W) === array(40, 'w') && gv_headless_score(array('l' => 1), $W) === array(15, 'l') && gv_headless_score(array('c' => 1), $W) === array(20, 'c') && gv_headless_score(array('p' => 1), $W) === array(10, 'p')
	&& gv_headless_score(array('g' => 1), $W) === array(15, 'g') && gv_headless_score(array('s' => 1), $W) === array(20, 's') && gv_headless_score(array('n' => 1), $W) === array(15, 'n') && gv_headless_score(array('m' => 1), $W) === array(25, 'm'));
t_ok('headless: a signal at 0 and a missing signal are neutral; an empty set scores 0', gv_headless_score(array('w' => 0, 'l' => 0, 'c' => 0, 'g' => 0), $W) === array(0, '') && gv_headless_score(array(), $W) === array(0, ''));
t_ok('headless: "too fast" fires below the threshold only (45 ms by default, below the 50 ms the page waits itself; the caller picks it); "no input" only when the page said 0',
	gv_headless_score(array('t' => 44), $W) === array(20, 't') && gv_headless_score(array('t' => 45), $W) === array(0, '') && gv_headless_score(array('t' => 100), $W) === array(0, '') && gv_headless_score(array('t' => 699), $W, '', 700) === array(20, 't') && gv_headless_score(array('t' => 700), $W, '', 700) === array(0, '')
	&& gv_headless_score(array('i' => 0), $W) === array(20, 'i') && gv_headless_score(array('i' => 1), $W) === array(0, ''));
t_ok('headless: the server-side check: the request UA says HeadlessChrome but the page says it does not (or the reverse) is a spoof; both agreeing is not', gv_headless_score(array('h' => 0), $W, 'Mozilla HeadlessChrome/120') === array(25, 'u')
	&& gv_headless_score(array('h' => 1), $W, 'Mozilla Chrome/120') === array(65, 'hu') && gv_headless_score(array('h' => 1), $W, 'Mozilla HeadlessChrome/120') === array(40, 'h') && gv_headless_score(array('h' => 0), $W, 'Mozilla Chrome/120') === array(0, '') && gv_headless_score(array('t' => 900), $W, 'HeadlessChrome') === array(0, ''));
t_ok('headless: a real headless Chrome (webdriver, HeadlessChrome, no languages, no chrome object, SwiftShader, 0x0) sums its weights; a normal browser scores 0',
	gv_headless_score(gv_headless_parse('w1.h1.m1.l1.c1.p1.g1.s1.n1.t30'), $W, 'HeadlessChrome') === array(40 + 40 + 25 + 15 + 20 + 10 + 15 + 20 + 15 + 20, 'whmlcpgsnt') && gv_headless_score(gv_headless_parse('w0.h0.m0.l0.c0.p0.g0.s0.n0.t1200.i1'), $W, 'Mozilla/5.0 Chrome') === array(0, ''));
t_ok('headless: a changed weight changes the score; a weight of 0 switches the signal off', gv_headless_score(array('w' => 1), array_merge($W, array('w' => 7))) === array(7, 'w') && gv_headless_score(array('w' => 1), array_merge($W, array('w' => 0))) === array(0, 'w'));
// What reaches the log: letters and a number only.
$lr = gv_log_row(array('rid' => 'r', 'ip' => '1.2.3.4', 'ua' => 'u', 'method' => 'POST', 'path' => '/', 'query' => '', 'referer' => '', 'hc' => 5, 'sf' => '', 'al' => 'en', 'xrw' => '', 'accept' => 'text/html'),
	array_merge(gv_state_new(), array('cap' => 'ok', 'ct' => 12, 'tl' => 'c', 'hs' => 105, 'hf' => 'whu')), 'token_issued', 0, microtime(true));
t_ok('log: the CAPTCHA and headless keys are short (cap, ct, tl, hs, hf) and only present when they apply; nothing else about the browser is logged',
	$lr['cap'] === 'ok' && $lr['ct'] === 12 && $lr['tl'] === 'c' && $lr['hs'] === 105 && $lr['hf'] === 'whu' && !array_key_exists('cap', gv_log_row(array('rid' => 'r', 'ip' => '1.2.3.4', 'ua' => 'u', 'method' => 'GET', 'path' => '/', 'query' => '', 'referer' => '', 'hc' => 5, 'sf' => '', 'al' => '', 'xrw' => '', 'accept' => ''), gv_state_new(), 'allow', 0, microtime(true)))
	&& !array_key_exists('hs', gv_log_row(array('rid' => 'r', 'ip' => '1.2.3.4', 'ua' => 'u', 'method' => 'GET', 'path' => '/', 'query' => '', 'referer' => '', 'hc' => 5, 'sf' => '', 'al' => '', 'xrw' => '', 'accept' => ''), gv_state_new(), 'allow', 0, microtime(true))));

// Config.
t_ok('config: captcha.* defaults (level 2, 3 attempts, 10 pages per 900 s, PoW with it, escalation and device budget off) and every key is whitelisted',
	$CAP_CFG['captcha']['level'] === 2 && $CAP_CFG['captcha']['max_attempts'] === 3 && $CAP_CFG['captcha']['ip_budget'] === 10 && $CAP_CFG['captcha']['ip_window'] === 900 && $CAP_CFG['captcha']['require_pow'] === true
	&& $CAP_CFG['captcha']['escalate_score'] === 0 && $CAP_CFG['captcha']['device_budget'] === false && !array_filter(array_keys($CAP_CFG['captcha']), function ($k) { return !isset(gv_overlay_whitelist()['captcha.' . $k]); }));
t_ok('config: captcha.* validation: level 1-5, length 0-8, enums, ranges are REJECTED not clamped, booleans are real booleans',
	gv_overlay_validate('captcha.level', 5)[0] && !gv_overlay_validate('captcha.level', 6)[0] && !gv_overlay_validate('captcha.level', 0)[0] && gv_overlay_validate('captcha.length', 0)[0] && !gv_overlay_validate('captcha.length', 9)[0]
	&& gv_overlay_validate('captcha.charset', 'alnum')[0] && !gv_overlay_validate('captcha.charset', 'letters')[0] && gv_overlay_validate('captcha.warp', 'auto')[0] && !gv_overlay_validate('captcha.noise', 'lots')[0]
	&& !gv_overlay_validate('captcha.max_attempts', 0)[0] && !gv_overlay_validate('captcha.ip_budget', 1001)[0] && !gv_overlay_validate('captcha.ip_window', 59)[0] && gv_overlay_validate('captcha.require_pow', false)[0] && !gv_overlay_validate('captcha.require_pow', 'no')[0]
	&& gv_overlay_validate('captcha.w_webdriver', 100)[0] && !gv_overlay_validate('captcha.w_webdriver', 101)[0] && !gv_overlay_validate('captcha.w_no_chrome', -1)[0] && gv_overlay_validate('captcha.escalate_score', 0)[0] && !gv_overlay_validate('captcha.escalate_score', 201)[0]);
t_ok('config: the literal weight defaults in gv_cfg_defaults are the numbers of gv_headless_weights_default()', (function () use ($CAP_CFG) {
	foreach (gv_headless_weight_keys() as $letter => $key) { if ($CAP_CFG['captcha'][$key] !== gv_headless_weights_default()[$letter]) { return false; } }
	return count(gv_headless_weight_keys()) === count(gv_headless_weights_default());
})());
t_ok('config: "off" / "false" in a hand-edited captcha block read as off', gv_cfg_defaults(array('captcha' => array('require_pow' => 'off', 'device_budget' => 'true')))['captcha']['require_pow'] === false && gv_cfg_defaults(array('captcha' => array('device_budget' => 'true')))['captcha']['device_budget'] === true
	&& gv_cfg_defaults(array('captcha' => 'x'))['captcha']['level'] === 2);
t_ok('config: the CAPTCHA page strings are whitelisted text keys with defaults', gv_overlay_validate('strings.cap_title', 'Prove it')[0] && !gv_overlay_validate('strings.cap_title', str_repeat('x', 201))[0] && isset($CAP_CFG['strings']['cap_wrong']) && isset($CAP_CFG['strings']['cap_expired']));
t_ok('config: no secret reaches the overlay through the new keys', !array_filter(array_keys(gv_overlay_whitelist()), function ($k) { return $k === 'secret' || $k === 'holdout_salt'; }));

// The page.
if ($has_gd) {
	$pg_p = $cp(array('level' => 1));
	$pg_png = gv_captcha_image('4821', $pg_p, 3);
	ob_start(); gv_captcha_render(gv_captcha_nonce_make('s', 'u', '1.1.1.1', 12, 180, '4821'), array_merge($CAP_CFG['strings'], array('cap_title' => 'T <b>x</b> "q"', 'dir' => 'rtl', 'lang' => 'fa')), 12, $pg_png, $pg_p); $pg = ob_get_clean();
	t_ok('captcha page: the image is a data URI, the answer is nowhere in the page, the nonce is, the strings are escaped, lang / dir follow the settings',
		strpos($pg, 'src="data:image/png;base64,') !== false && strpos($pg, '4821') === false && preg_match("/var N = '[0-9a-f.]{80,}', B = 12,/", $pg) === 1 && strpos($pg, '<b>x</b>') === false && strpos($pg, '&lt;b&gt;x&lt;/b&gt;') !== false
		&& strpos($pg, 'lang="fa" dir="rtl"') !== false && strpos($pg, 'inputmode="numeric"') !== false && strpos($pg, 'id="gv-ca"') !== false && strpos($pg, 'noindex') !== false);
	$pg_p5 = $cp(array('level' => 5));
	ob_start(); gv_captcha_render(gv_captcha_nonce_make('s', 'u', '1.1.1.1', 0, 60, 'AB3K7CD'), $CAP_CFG['strings'], 0, gv_captcha_image('AB3K7CD', $pg_p5, 3), $pg_p5); $pg5 = ob_get_clean();
	t_ok('captcha page: a letters-and-digits charset has no numeric keyboard; with no proof of work B is 0; the form has a "new image" button and the shipped texts',
		strpos($pg5, 'inputmode="numeric"') === false && strpos($pg5, 'B = 0,') !== false && strpos($pg5, 'id="gv-cn"') !== false && strpos($pg5, 'Please confirm you are human') !== false);
	t_ok('captcha page: the script has the solver, the signals and the answer header, and encodes the answer (a Persian keyboard)', strpos($pg, 'encodeURIComponent(inp.value)') !== false && strpos($pg, "X-GV-A") !== false && strpos($pg, "X-GV-S") !== false && strpos($pg, 'function sig(cap)') !== false
		&& strpos($pg, 'function solve(done)') !== false && strpos($pg, '}\n})();') !== false || substr_count($pg, '})();') >= 2);
}
t_ok('challenge page: the PoW script now also sends the signals and treats a 202 as "reload" (an escalation)', strpos(gv_challenge_js(), "h['X-GV-S'] = sig(false)") !== false && strpos(gv_challenge_js(), 'r.status === 202') !== false && strpos(gv_challenge_js(), '/*GV_TAIL*/') === false);
t_ok('challenge page: the signals are yes / no answers and one number: no renderer or plugin string is ever sent', preg_match('/getParameter\(ext\.UNMASKED_RENDERER_WEBGL\)\)\)\s*\?\s*1\s*:\s*0/', gv_challenge_js()) === 1 && strpos(gv_challenge_js(), "put('g', /SwiftShader") !== false && strpos(gv_challenge_js(), 'join(\'.\')') !== false);
t_ok('the guard stays fail-open for the new code: a CAPTCHA in front of no GD, a bad header, a bad nonce never throw', (function () use ($CAP_CFG) {
	try { gv_headless_parse("\x00\xff"); gv_headless_score(array('x' => 1), array()); gv_captcha_normalize("\xff\xfe"); gv_captcha_answer_ok("\xff", 's', "\xff"); gv_captcha_nonce_state("\xff", 's'); gv_tok_parse("\xff.\xfe.c.\xfd", 's', 5); return true; } catch (\Throwable $e) { return false; }
})());

// --------------------------------------------------------------------------
t_section('2026.11.43: observe tokens (level o) and the challenge share (challenge.pct)');

$OB_S = 'observe-secret';
$ob_t = gv_tok_make($OB_S, '', 'o');
$ob_p = gv_tok_parse($ob_t, $OB_S, 604800);
t_ok('observe token: four parts, level o, a 24-hex device id', count(explode('.', $ob_t)) === 4 && explode('.', $ob_t)[2] === 'o' && $ob_p !== false && $ob_p[1] === 'o' && strlen($ob_p[0]) === 24 && ctype_xdigit($ob_p[0]));
$ob_x = explode('.', $ob_t);
t_ok('observe token: the level is signed (o -> c, o -> p and c -> o fail), another secret fails, an expired one fails',
	gv_tok_parse($ob_x[0] . '.' . $ob_x[1] . '.c.' . $ob_x[3], $OB_S, 604800) === false && gv_tok_parse($ob_x[0] . '.' . $ob_x[1] . '.' . $ob_x[3], $OB_S, 604800) === false
	&& gv_tok_parse(str_replace('.c.', '.o.', gv_tok_make($OB_S, '', 'c')), $OB_S, 604800) === false && gv_tok_parse($ob_t, 'other', 604800) === false && gv_tok_parse($ob_t, $OB_S, 0) === false
	&& gv_tok_parse($ob_x[0] . '.' . $ob_x[1] . '.x.' . $ob_x[3], $OB_S, 604800) === false);
$ob_real = gv_tok_make($OB_S, 'abcdef0123456789');
$ob_rp = gv_tok_parse($ob_real, $OB_S, 604800);
t_ok('gv_tok_from_cookies: an observe token is tok o with its device id, never v; switched off it is b (what 2026.11.42 made of it)',
	gv_tok_from_cookies(array($ob_t), $OB_S, 604800, true) === array('o', $ob_p[0], '') && gv_tok_from_cookies(array($ob_t), $OB_S, 604800, false) === array('b', '', ''));
t_ok('gv_tok_from_cookies: a real token wins over an observe token in either order; none = m; garbage = b; a CAPTCHA token = v + c',
	gv_tok_from_cookies(array($ob_t, $ob_real), $OB_S, 604800, true) === array('v', $ob_rp[0], '') && gv_tok_from_cookies(array($ob_real, $ob_t), $OB_S, 604800, true) === array('v', $ob_rp[0], '')
	&& gv_tok_from_cookies(array(), $OB_S, 604800, true) === array('m', '', '') && gv_tok_from_cookies(array('x.y'), $OB_S, 604800, true) === array('b', '', '')
	&& gv_tok_from_cookies(array('x.y', $ob_t), $OB_S, 604800, true) === array('o', $ob_p[0], '')
	&& gv_tok_from_cookies(array(gv_tok_make($OB_S, 'n', 'c')), $OB_S, 604800, true)[0] === 'v' && gv_tok_from_cookies(array(gv_tok_make($OB_S, 'n', 'c')), $OB_S, 604800, true)[2] === 'c');
t_ok('gv_tok_make: a given device id is kept (a solved challenge keeps the observe id); a malformed one is not used',
	gv_tok_parse(gv_tok_make($OB_S, 'nonce1', 'p', $ob_p[0]), $OB_S, 604800)[0] === $ob_p[0] && gv_tok_parse(gv_tok_make($OB_S, 'nonce1', 'c', $ob_p[0]), $OB_S, 604800) === array($ob_p[0], 'c')
	&& gv_tok_parse(gv_tok_make($OB_S, 'nonce1', 'p', 'zz'), $OB_S, 604800)[0] === substr(hash_hmac('sha256', 'dev|nonce1', $OB_S), 0, 24)
	&& gv_tok_observe_dev(array('x', $ob_real, $ob_t), $OB_S, 604800) === $ob_p[0] && gv_tok_observe_dev(array($ob_real), $OB_S, 604800) === '');
// An observe token never satisfies a challenge: the decision, an enforced rule, an override.
$OB_EN = array('block' => true, 'challenge' => true, 'ratelimit' => true);
t_ok('an observe token never passes the global challenge (gv_decide / gv_served), an enforced challenge or CAPTCHA rule, or a challenge override',
	gv_decide(0, false, true, 'o', 60, '') === 'challenge' && gv_served(0, false, true, 'o', 60, '', $OB_EN, 0, true) === 'challenge'
	&& gv_rule_act(array('mode' => 'enforce', 'action' => 'challenge'), 'o', true, true) === array('challenge', 'challenge')
	&& gv_rule_act(array('mode' => 'enforce', 'action' => 'captcha'), 'o', true, true, '', true, true) === array('captcha', 'captcha')
	&& gv_override_act('challenge', 'o', true, true, '', true, true) === array('challenge', 'challenge') && gv_override_act('captcha', 'o', true, true, '', true, true) === array('captcha', 'captcha'));
// Who gets one.
$ob_cfg = gv_cfg_defaults(array('secret' => 'real-secret', 'challenge' => array('observe_tokens' => true), 'preview_bots' => array('telegrambot')));
$ob_st = gv_state_new();
$ob_f = t_facts(array('ua' => 'Mozilla/5.0 Chrome/126.0', 'path' => '/product/x'));
t_ok('observe eligible: a token-less GET page view of a browser', gv_observe_eligible($ob_cfg, $ob_f, $ob_st));
t_ok('observe NOT eligible: setting off (the default), the placeholder secret', !gv_observe_eligible(gv_cfg_defaults(array('secret' => 'real-secret')), $ob_f, $ob_st)
	&& !gv_observe_eligible(gv_cfg_defaults(array('challenge' => array('observe_tokens' => true))), $ob_f, $ob_st) && gv_cfg_defaults(array())['challenge']['observe_tokens'] === false);
t_ok('observe NOT eligible: POST, HEAD, XHR (X-Requested-With), Accept without text/html, fetch() (Sec-Fetch-Mode cors / no-cors / same-origin)',
	!gv_observe_eligible($ob_cfg, array_merge($ob_f, array('method' => 'POST')), $ob_st) && !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('method' => 'HEAD')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('xrw' => 'XMLHttpRequest')), $ob_st) && !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('accept' => 'application/json')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('sf' => 'cors')), $ob_st) && !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('sf' => 'no-cors')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('sf' => 'same-origin')), $ob_st) && gv_observe_eligible($ob_cfg, array_merge($ob_f, array('sf' => '')), $ob_st));
t_ok('observe NOT eligible: static files (css, js, images, fonts, xml), a client with a token (v or o), the holdout',
	!gv_observe_eligible($ob_cfg, array_merge($ob_f, array('path' => '/catalog/view/x.CSS')), $ob_st) && !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('path' => '/a.js')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('path' => '/image/cache/p-500x500.webp')), $ob_st) && !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('path' => '/f.woff2')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('path' => '/sitemap.xml')), $ob_st)
	&& !gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('tok' => 'v'))) && !gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('tok' => 'o')))
	&& !gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('hold' => 1))) && gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('tok' => 'b'))));
t_ok('observe NOT eligible: a verified crawler, an unverified crawler claim, a link-preview fetcher; a REFUTED crawler claim is judged like anyone',
	!gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('bot' => 'googlebot', 'botv' => 'ok'))) && !gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('bot' => 'googlebot')))
	&& !gv_observe_eligible($ob_cfg, array_merge($ob_f, array('ua' => 'TelegramBot (like TwitterBot)')), $ob_st)
	&& gv_observe_eligible($ob_cfg, $ob_f, array_merge($ob_st, array('bot' => 'googlebot', 'botv' => 'bad'))));
// Config.
t_ok('config: challenge.pct defaults to 100, a bad value in config.php falls back to 100; the overlay takes 0..100 and refuses more',
	gv_cfg_defaults(array())['challenge']['pct'] === 100 && gv_cfg_defaults(array('challenge' => array('pct' => 101)))['challenge']['pct'] === 100
	&& gv_cfg_defaults(array('challenge' => array('pct' => '10')))['challenge']['pct'] === 10 && gv_cfg_defaults(array('challenge' => array('pct' => -1)))['challenge']['pct'] === 100
	&& gv_overlay_validate('challenge.pct', 0)[0] && gv_overlay_validate('challenge.pct', 100)[0] && !gv_overlay_validate('challenge.pct', 101)[0]
	&& gv_overlay_validate('challenge.observe_tokens', true)[0] && !gv_overlay_validate('challenge.observe_tokens', 'yes')[0]
	&& gv_cfg_defaults(array('challenge' => array('observe_tokens' => 'off')))['challenge']['observe_tokens'] === false);
// The share.
$sk = gv_share_key('real-secret');
t_ok('share key: derived from the secret, not the secret, and different per secret', strlen($sk) === 64 && $sk !== 'real-secret' && $sk !== gv_share_key('other') && strpos($sk, 'real-secret') === false);
$sh_ids = array();
for ($i = 0; $i < 2000; $i++) { $sh_ids[] = gv_share_ident($i % 3 ? '' : bin2hex(random_bytes(12)), '10.' . ($i % 250) . '.' . intdiv($i, 250) . '.1', substr(md5('ua' . $i), 0, 12)); }
$sh_stable = true; $sh_n10 = 0; $sh_mono = true;
foreach ($sh_ids as $id) {
	$b = gv_share_bucket($sk, $id);
	if ($b !== gv_share_bucket($sk, $id) || $b < 0 || $b > 9999) { $sh_stable = false; }
	if (gv_share_in($sk, $id, 10)) { $sh_n10++; if (!gv_share_in($sk, $id, 50)) { $sh_mono = false; } }
	if (gv_share_in($sk, $id, 0) || !gv_share_in($sk, $id, 100)) { $sh_stable = false; }
}
t_ok('share: a visitor always lands in the same bucket (0..9999); 0 % is nobody, 100 % everybody', $sh_stable);
t_ok('share: about 10 % of 2000 visitors are inside 10 % (' . $sh_n10 . '), and each of them is inside 50 %', $sh_n10 > 140 && $sh_n10 < 260 && $sh_mono);
t_ok('share identity: the device id when there is one, else address + User-Agent hash', gv_share_ident('abc', '1.2.3.4', 'u') === 'd:abc' && gv_share_ident('', '1.2.3.4', 'u') === 'i:1.2.3.4|u');
t_ok('gv_served: outside the share the global challenge is masked; a block, a 429 and an operator deny are not',
	gv_served(0, false, true, 'm', 60, '', $OB_EN, 0, true, false) === 'allow' && gv_served(0, false, true, 'm', 60, '', $OB_EN, 0, true, true) === 'challenge'
	&& gv_served(70, false, true, 'm', 60, '', $OB_EN, 0, true, false) === '403' && gv_served(0, true, true, 'm', 60, '', $OB_EN, 0, true, false) === '429'
	&& gv_served(0, false, true, 'm', 60, 'deny', $OB_EN, 0, true, false) === '403' && gv_served(0, false, true, 'm', 60, '', $OB_EN, 0, true) === 'challenge');
// A new observe token of a visitor outside the share keeps it outside.
$ob_keep = true;
for ($i = 0; $i < 200; $i++) {
	$t = gv_tok_observe_make('real-secret', 30, $sk, false);
	$d = gv_tok_parse($t, 'real-secret', 604800);
	if ($d === false || $d[1] !== 'o' || gv_share_in($sk, 'd:' . $d[0], 30)) { $ob_keep = false; }
}
t_ok('observe token for a visitor outside a 30 % share: its device id is outside too (200 of 200), so the next page does not flip it into the challenge', $ob_keep);
t_ok('observe token at 100 % (no share): one draw, a valid level-o token', gv_tok_parse(gv_tok_observe_make('real-secret', 100, '', true), 'real-secret', 604800)[1] === 'o');
// Cache headers on the response that sets the cookie (the header callback is tested end to end in scripts/observe-e2e.sh).
t_ok('static path helper', gv_is_static_path('/a/b.png') && gv_is_static_path('/x.min.JS') && !gv_is_static_path('/product/phone-x') && !gv_is_static_path('/index.php') && !gv_is_static_path('/'));
t_ok('the log row carries ot = 1 only when an observe token was set', gv_log_row(t_facts(), array_merge(gv_state_new(), array('ot' => 1)), 'challenge', 1, microtime(true))['ot'] === 1
	&& !isset(gv_log_row(t_facts(), gv_state_new(), 'challenge', 1, microtime(true))['ot']));

// --------------------------------------------------------------------------
t_section('Staff bypass (2026.12.05): _gvs cookie, key file, integration file');
$sk = str_repeat('0f', 32);
$snow = 1800000000;
$sck = function ($uid, $exp, $key) { return $uid . '|' . $exp . '|' . gv_staff_sig((string)$uid, (string)$exp, $key); };
t_ok('staff: a valid cookie verifies', gv_staff_ok($sck(42, $snow + 600, $sk), $sk, $snow));
t_ok('staff: wrong HMAC, other key, expired, at the expiry second, too far ahead, junk: all refused',
	!gv_staff_ok('42|' . ($snow + 600) . '|' . str_repeat('a', 64), $sk, $snow)
	&& !gv_staff_ok($sck(42, $snow + 600, str_repeat('1e', 32)), $sk, $snow)
	&& !gv_staff_ok($sck(42, $snow - 1, $sk), $sk, $snow)
	&& !gv_staff_ok($sck(42, $snow, $sk), $sk, $snow)
	&& !gv_staff_ok($sck(42, $snow + GV_STAFF_TTL_MAX + 301, $sk), $sk, $snow)
	&& !gv_staff_ok('', $sk, $snow) && !gv_staff_ok(array('x'), $sk, $snow) && !gv_staff_ok('42|1|2|3', $sk, $snow)
	&& !gv_staff_ok($sck(0, $snow + 600, $sk), $sk, $snow) && !gv_staff_ok($sck('4a', $snow + 600, $sk), $sk, $snow)
	&& !gv_staff_ok(strtoupper($sck(42, $snow + 600, $sk)), $sk, $snow));
t_ok('staff: no key (missing or malformed key file) refuses every cookie', !gv_staff_ok($sck(42, $snow + 600, $sk), '', $snow)
	&& gv_staff_key_parse('nonsense') === '' && gv_staff_key_parse(gv_staff_key_text('ab')) === '' && gv_staff_key_parse(gv_staff_key_text($sk)) === $sk);
t_ok('staff: the uid and the expiry are signed (moving either breaks it)', !gv_staff_ok('43|' . ($snow + 600) . '|' . gv_staff_sig('42', (string)($snow + 600), $sk), $sk, $snow)
	&& !gv_staff_ok('42|' . ($snow + 900) . '|' . gv_staff_sig('42', (string)($snow + 600), $sk), $sk, $snow));
$sf = t_facts();
t_ok('staff: gv_facts carries _gvs (and only a string)', gv_facts(array('REQUEST_URI' => '/'), array(), array('_gvs' => 'x'), gv_cfg_defaults(array()))['staffck'] === 'x'
	&& gv_facts(array('REQUEST_URI' => '/'), array(), array('_gvs' => array('x')), gv_cfg_defaults(array()))['staffck'] === '');
t_ok('staff: a request without _gvs is never staff', (function () {
	putenv('GV_STAFF_KEY=/nonexistent/dir/staff.key.php'); $r = gv_staff_request(array('staffck' => '')); putenv('GV_STAFF_KEY'); return $r === false; })());
$sd = gv_cfg_defaults(array());
t_ok('staff: staff.ttl defaults to 43200, is clamped to the range, and is a validated overlay key',
	$sd['staff']['ttl'] === 43200 && gv_cfg_defaults(array('staff' => array('ttl' => 10)))['staff']['ttl'] === 43200
	&& gv_cfg_defaults(array('staff' => array('ttl' => '3600')))['staff']['ttl'] === 3600
	&& gv_overlay_validate('staff.ttl', 3600) === array(true, 3600) && gv_overlay_validate('staff.ttl', 100)[0] === false
	&& gv_overlay_validate('staff.ttl', 604801)[0] === false && !isset(gv_overlay_whitelist()['staff.secret']));

// The integration file, as the OpenCart admin runs it: standalone, under a real web SAPI (php -S), so the header is the real one.
$sint = realpath(__DIR__ . '/../guard/integrations/opencart-staff.php');
$sdir = sys_get_temp_dir() . '/gv-staff-int-' . getmypid();
@mkdir($sdir . '/www', 0775, true);
file_put_contents($sdir . '/staff.key.php', gv_staff_key_text($sk));
file_put_contents($sdir . '/overlay.json', json_encode(array('staff.ttl' => 7200)));
file_put_contents($sdir . '/bad.json', '{not json');
$page = '<?php error_reporting(E_ALL); ini_set("display_errors", "1");'
	. ' foreach (array("GV_STAFF_KEY" => "k", "GV_OVERLAY" => "o") as $e => $q) { if (isset($_GET[$q])) { putenv($e . "=" . $_GET[$q]); } }'
	. ' if (isset($_GET["late"])) { echo "x"; flush(); }'
	. ' require_once ' . var_export($sint, true) . ';'
	. ' $r = gv_staff_mark(isset($_GET["uid"]) ? $_GET["uid"] : 42);'
	. ' echo "ADMIN-PAGE-OK r=" . var_export($r, true);';
file_put_contents($sdir . '/www/index.php', $page);
// After output has started: every error is recorded (display_errors stays on, so one would also reach the body), and the
// script reports whether PHP considers the headers sent and which Set-Cookie headers it holds.
file_put_contents($sdir . '/www/late.php', '<?php error_reporting(E_ALL); ini_set("display_errors", "1"); $GLOBALS["gv_errs"] = array();'
	. ' set_error_handler(function ($no, $str) { $GLOBALS["gv_errs"][] = $str; return false; });'
	. ' putenv("GV_STAFF_KEY=" . $_GET["k"]); echo "x"; flush();'
	. ' require_once ' . var_export($sint, true) . ';'
	. ' $r = gv_staff_mark(42);'
	. ' echo " sent=" . (headers_sent() ? 1 : 0) . " r=" . var_export($r, true) . " errs=" . count($GLOBALS["gv_errs"])'
	. ' . " ck=" . count(preg_grep("/^Set-Cookie/i", headers_list()));');
$sport = getenv('GV_TEST_PORT') ? (int)getenv('GV_TEST_PORT') + 1 : 18000 + getmypid() % 1000;
$sproc = proc_open(array(PHP_BINARY, '-n', '-S', '127.0.0.1:' . $sport, '-t', $sdir . '/www'), array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $spipes);
$sget = function ($q) use ($sport) {
	for ($i = 0; $i < 50; $i++) {
		$c = @fsockopen('127.0.0.1', $sport, $en, $es, 0.2);
		if ($c) { break; }
		usleep(100000);
	}
	if (!$c) { return array('', ''); }
	fwrite($c, "GET " . (strncmp($q, '/', 1) === 0 ? $q : '/index.php?' . $q) . " HTTP/1.0\r\nHost: shop.test\r\n\r\n");
	$raw = stream_get_contents($c); fclose($c);
	$p = strpos($raw, "\r\n\r\n");
	return $p === false ? array($raw, '') : array(substr($raw, 0, $p), substr($raw, $p + 4));
};
$scook = function ($head) {
	foreach (explode("\r\n", $head) as $l) { if (stripos($l, 'Set-Cookie: _gvs=') === 0) { return substr($l, 12); } }
	return '';
};
$t0s = time();
list($h, $b) = $sget('k=' . rawurlencode($sdir . '/staff.key.php') . '&o=' . rawurlencode($sdir . '/overlay.json'));
$c = $scook($h);
$cv = preg_match('/^_gvs=([^;]*)/', $c, $m) ? $m[1] : '';
t_ok('integration: gv_staff_mark sets _gvs with Path=/, Secure, HttpOnly, SameSite=Lax and Max-Age = staff.ttl', $c !== ''
	&& strpos($c, '; Path=/;') !== false && strpos($c, '; Secure;') !== false && strpos($c, '; HttpOnly;') !== false
	&& substr($c, -14) === '; SameSite=Lax' && strpos($c, 'Max-Age=7200;') !== false && strpos($b, 'ADMIN-PAGE-OK r=true') !== false);
t_ok('integration: the cookie it sets is accepted by the guard (uid 42, expiry now + staff.ttl)', strncmp($cv, '42|', 3) === 0
	&& gv_staff_ok($cv, $sk, time()) && abs((int)explode('|', $cv)[1] - ($t0s + 7200)) <= 5);
list($h, $b) = $sget('k=' . rawurlencode($sdir . '/staff.key.php') . '&o=' . rawurlencode($sdir . '/bad.json'));
$cv = preg_match('/^_gvs=([^;]*)/', $scook($h), $m) ? $m[1] : '';
t_ok('integration: an unreadable settings file falls back to 12 hours', $cv !== '' && abs((int)explode('|', $cv)[1] - (time() + 43200)) <= 5);
list($h, $b) = $sget('k=' . rawurlencode($sdir . '/missing.key.php') . '&o=' . rawurlencode($sdir . '/missing.json'));
t_ok('integration: no key / no config: no cookie, no error, the admin page renders (r=false)', $scook($h) === '' && strpos($h, ' 200 ') !== false
	&& trim($b) === 'ADMIN-PAGE-OK r=false');
list($h, $b) = $sget('k=' . rawurlencode($sdir . '/staff.key.php') . '&uid=0');
t_ok('integration: no user id (0): no cookie, no error', $scook($h) === '' && trim($b) === 'ADMIN-PAGE-OK r=false');
list($h, $b) = $sget('k=' . rawurlencode($sdir . '/staff.key.php') . '&late=1');
t_ok('integration: headers already sent: no cookie, no warning', $scook($h) === '' && trim($b) === 'xADMIN-PAGE-OK r=false');
list($h, $b) = $sget('/late.php?k=' . rawurlencode($sdir . '/staff.key.php'));
t_ok('integration: gv_staff_mark() after output has started returns false at once: no warning or notice, no Set-Cookie (headers_list and the response)',
	trim($b) === 'x sent=1 r=false errs=0 ck=0' && $scook($h) === '' && stripos($h, 'Set-Cookie') === false, trim($b));
if (is_resource($sproc)) { proc_terminate($sproc); proc_close($sproc); }
foreach (array('/www/index.php', '/www/late.php', '/staff.key.php', '/overlay.json', '/bad.json') as $fx) { @unlink($sdir . $fx); }
@rmdir($sdir . '/www'); @rmdir($sdir);
// The edit the docs tell the operator to make, run as written (docs/04, README): inside a stub OpenCart header controller.
$sdoc = (string)file_get_contents(__DIR__ . '/../docs/04-CMS-INTEGRATION.md');
$srd = (string)file_get_contents(__DIR__ . '/../README.md');
$ssnip = preg_match('~at the start of `index\(\)`.*?```php\n(.*?)```~s', $srd, $m1) ? $m1[1] : '';
$sdsnip = preg_match('~add these lines as the first lines inside it:\s*```php\n(.*?)```~s', $sdoc, $m2) ? $m2[1] : '';
t_ok('docs: the admin edit names admin/controller/common/header.php, index(), isLogged(), the absolute path placeholder, is_file(), gv_staff_mark($this->user->getId()); README shows the same lines',
	$sdsnip !== '' && strpos($sdoc, '`admin/controller/common/header.php`') !== false && strpos($sdoc, '`public function index() {`') !== false
	&& strpos($sdsnip, '$this->user->isLogged() && is_file($gv_staff)') !== false && strpos($sdsnip, "'/ABSOLUTE/PATH/TO/bot-guard/guard/integrations/opencart-staff.php'") !== false
	&& strpos($sdsnip, 'gv_staff_mark($this->user->getId());') !== false && trim($ssnip) !== '' && strpos($sdsnip, trim($ssnip)) !== false);
$srun = function ($path, $logged) use ($sdsnip) {
	$code = '<?php class GvU { public $l; function isLogged() { return $this->l; } function getId() { return 7; } }'
		. ' class ControllerCommonHeader { public $user; public function index() {' . str_replace('/ABSOLUTE/PATH/TO/bot-guard/guard/integrations/opencart-staff.php', $path, $sdsnip)
		. ' return "HEADER-OK " . (function_exists("gv_staff_mark") ? "loaded" : "not-loaded"); } }'
		. ' $c = new ControllerCommonHeader(); $c->user = new GvU(); $c->user->l = ' . ($logged ? 'true' : 'false') . '; echo $c->index();';
	$f = tempnam(sys_get_temp_dir(), 'gvsnip'); file_put_contents($f, $code);
	$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg($f) . ' 2>&1');
	@unlink($f);
	return trim((string)$out);
};
t_ok('docs: the include and the call are inside try { ... } catch (\Throwable $e) { }, inside the is_file() check (docs/04 and README)',
	preg_match('~if \(\$this->user->isLogged\(\) && is_file\(\$gv_staff\)\) \{\s*try \{\s*require_once \$gv_staff;\s*gv_staff_mark\(\$this->user->getId\(\)\);\s*\} catch \(\\\\Throwable \$e\) \{\s*\}\s*\}~', $sdsnip) === 1
	&& strpos($sdsnip, trim($ssnip)) !== false);
t_ok('docs: the snippet as written loads the file for a signed-in user, not for a guest, and a missing install never breaks the admin',
	$srun($sint, true) === 'HEADER-OK loaded' && $srun($sint, false) === 'HEADER-OK not-loaded' && $srun('/nonexistent/bot-guard/opencart-staff.php', true) === 'HEADER-OK not-loaded');
// A damaged integration file inside the documented try / catch: the admin page still renders, nothing fatal, nothing printed.
$sbroken = array(
	'a parse error' => "<?php\nfunction gv_staff_mark(\$u) { return ; ; }\n}}} this is not PHP (\n",
	'an exception while it loads' => "<?php\nthrow new RuntimeException('damaged');\n",
	'an Error while it loads (undefined function)' => "<?php\ngv_no_such_function_xyz();\n",
	'gv_staff_mark itself throws' => "<?php\nfunction gv_staff_mark(\$u) { throw new LogicException('boom'); }\n",
	'gv_staff_mark is missing (Error: undefined function)' => "<?php\n// nothing here\n",
);
$sbad = array();
foreach ($sbroken as $sbn => $sbc) {
	$sbf = sys_get_temp_dir() . '/gv-staff-broken-' . getmypid() . '-' . md5($sbn) . '.php';
	file_put_contents($sbf, $sbc);
	$sbo = $srun($sbf, true);
	@unlink($sbf);
	if (strncmp($sbo, 'HEADER-OK ', 10) !== 0 || stripos($sbo, 'fatal') !== false || stripos($sbo, 'error') !== false || stripos($sbo, 'warning') !== false) { $sbad[] = $sbn . ': ' . $sbo; }
}
t_ok('docs: a deliberately broken integration file (' . implode(', ', array_keys($sbroken)) . ') inside the try / catch snippet never breaks the admin page',
	$sbad === array(), implode(' | ', $sbad));
$sraw = str_replace(array("\t\t\ttry {\n", "\t\t\t} catch (\\Throwable \$e) {\n\t\t\t}\n"), '', $sdsnip);
$sfile = sys_get_temp_dir() . '/gv-staff-broken-ctl-' . getmypid() . '.php';
file_put_contents($sfile, $sbroken['a parse error']);
$sctl = (function () use ($sraw, $sfile) {
	$code = '<?php class GvU { function isLogged() { return true; } function getId() { return 7; } }'
		. ' class ControllerCommonHeader { public $user; public function index() {' . str_replace('/ABSOLUTE/PATH/TO/bot-guard/guard/integrations/opencart-staff.php', $sfile, $sraw)
		. ' return "HEADER-OK"; } } $c = new ControllerCommonHeader(); $c->user = new GvU(); echo $c->index();';
	$f = tempnam(sys_get_temp_dir(), 'gvsnip'); file_put_contents($f, $code);
	$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg($f) . ' 2>&1');
	@unlink($f);
	return (string)$out;
})();
@unlink($sfile);
t_ok('docs: ...control: the same snippet WITHOUT the try / catch dies on the parse error (so the test above really exercises the catch)',
	strpos($sraw, 'try {') === false && strpos($sctl, 'HEADER-OK') === false && stripos($sctl, 'Parse error') !== false, trim($sctl));
$slint = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($sint) . ' 2>&1');
t_ok('integration: gv_staff_mark checks headers_sent() before anything else and never calls setcookie()',
	preg_match('~function gv_staff_mark\(\$userId\) \{\s*(//[^\n]*\n\s*)*if \(headers_sent\(\)\) \{ return false; \}~', file_get_contents($sint)) === 1
	&& (function () use ($sint) {
		$code = '';
		foreach (token_get_all(file_get_contents($sint)) as $tk) { if (!is_array($tk) || ($tk[0] !== T_COMMENT && $tk[0] !== T_DOC_COMMENT)) { $code .= is_array($tk) ? $tk[1] : $tk; } }
		return stripos($code, 'setcookie') === false && preg_match_all('~(?<![\w])header\(~', $code) === 1;   // the one raw header() call
	})());
t_ok('integration: the file parses and uses no syntax newer than PHP 5.4 (no ??, no type declarations, no fn)', strpos((string)$slint, 'No syntax errors') !== false
	&& !preg_match('/\?\?|function\s+\w+\s*\([^)]*\b(int|string|array|bool)\s+\$|\bfn\s*\(|\):\s*\w+\s*\{/', file_get_contents($sint)));

// --------------------------------------------------------------------------
// scripts/confirm-selftest.sh runs gv_confirm_customer() through real requests; here: whose request it is, and what is written.
t_section('order confirmation (2026.12.33): gv_confirm_customer()');
$cu = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0.0.0 Safari/537.36';
$cf = function (array $o = array()) use ($cu) { return $o + array('ip' => '203.0.113.7', 'ua' => $cu, 'accept' => 'text/html,application/xhtml+xml', 'al' => 'en', 'rid' => 'abc123'); };
$cs = function (array $o = array()) { return $o + array('rs' => array(), 'bot' => '', 'dev' => ''); };
t_ok('who: a token holder is the visitor\'s browser, whatever the headers (a POST return included)', gv_confirm_who($cf(array('accept' => '*/*', 'al' => '')), $cs(array('dev' => 'd1'))) === 'browser');
t_ok('who: without a token, only a request that loads a page as a browser does (Mozilla/, text/html, a language)', gv_confirm_who($cf(), $cs()) === 'browser'
	&& gv_confirm_who($cf(array('al' => '')), $cs()) === 'server' && gv_confirm_who($cf(array('accept' => '*/*')), $cs()) === 'server'
	&& gv_confirm_who($cf(array('ua' => 'PayPal IPN')), $cs()) === 'server' && gv_confirm_who($cf(array('ua' => '')), $cs()) === 'server');
t_ok('who: a crawler is nobody\'s customer, also on an exempt request where the guard did not look for one', gv_confirm_who($cf(), $cs(array('bot' => 'googlebot', 'dev' => 'd1'))) === 'server'
	&& gv_confirm_who($cf(array('ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1)')), $cs(), array('googlebot')) === 'server');
t_ok('who: a signed-in operator is staff, not a customer', gv_confirm_who($cf(), $cs(array('rs' => array('STAFF'), 'dev' => 'd1'))) === 'staff');
$row = gv_confirm_row($cf(), $cs(array('dev' => 'd1')));
t_ok('row: a browser mark names the visitor and the request; o=1 so no reader takes it for a decision, and no rid', array_keys($row) === array('o', 'paid', 'ts', 'of', 'who', 'ip', 'dev', 'ua', 'uah')
	&& $row['o'] === 1 && $row['of'] === 'abc123' && $row['ip'] === '203.0.113.7' && $row['dev'] === 'd1' && $row['uah'] === substr(md5($cu), 0, 12));
t_ok('row: a server or staff mark holds no address, User-Agent or device id', array_keys(gv_confirm_row($cf(array('al' => '')), $cs())) === array('o', 'paid', 'ts', 'of', 'who')
	&& array_keys(gv_confirm_row($cf(), $cs(array('rs' => array('STAFF'), 'dev' => 'd1')))) === array('o', 'paid', 'ts', 'of', 'who'));
$cd = sys_get_temp_dir() . '/gv-confirm-' . getmypid();
@mkdir($cd);
ob_start(); gv_confirm_customer(); $co = ob_get_clean();
t_ok('without a guarded request the call does nothing and prints nothing', $co === '' && glob($cd . '/*') === array() && gv_confirm_context() === null);
gv_confirm_context(array('f' => $cf(), 'st' => $cs(array('dev' => 'd1')), 'log' => $cd));
ob_start(); gv_confirm_customer(); gv_confirm_customer(); $co = ob_get_clean();
$lines = (array)@file($cd . '/guard-' . date('Ymd') . '.jsonl', FILE_IGNORE_NEW_LINES);
t_ok('one line per request, however often it is called, and nothing printed', $co === '' && count($lines) === 1 && (json_decode($lines[0], true)['who'] ?? '') === 'browser');
array_map('unlink', (array)glob($cd . '/*'));
@rmdir($cd);

// --------------------------------------------------------------------------
t_section('Dangerous settings: gv_config_risks and scripts/config-audit.php');

// The codes a config raises, on top of a config with a real secret and block enforced (which alone raises nothing).
$cr = function (array $over, array $rules = array()) {
	$c = gv_cfg_defaults(array_replace_recursive(array('secret' => 'a-real-secret', 'enforce' => array('block' => true)), $over));
	$o = array(); foreach (gv_config_risks($c, $rules) as $r) { $o[$r[0]] = $r[1]; }
	return $o;
};
t_ok('risks: a config with a real secret and one switch on raises nothing', $cr(array()) === array());
t_ok('cdn_wide: /15 warns (manual or from a feed), /16 does not; an IPv6 entry matches nobody and is not judged',
	$cr(array('cdn_ranges' => array('203.0.0.0/15'))) === array('cdn_wide' => 'warning') && $cr(array('cdn_ranges_feed' => array('10.0.0.0/8'))) === array('cdn_wide' => 'warning')
	&& $cr(array('cdn_ranges' => array('203.0.0.0/16', '203.0.113.7', '2001:db8::/8'), 'cdn_ranges_feed' => array('198.51.100.0/24'))) === array());
$cr_ex = function ($v) use ($cr) { return array_keys($cr(array('exempt_params' => array('route' => array($v))))); };
t_ok('exempt_catalog: a value that opens a catalogue route, or is a prefix of one, is critical',
	$cr(array('exempt_params' => array('route' => array('feed/')))) === array('exempt_catalog' => 'critical')
	&& !array_filter(array('feed/google_sitemap', 'product/', 'product', 'product/product', 'category/', 'common/', 'common/home', 'information/contact'), function ($v) use ($cr_ex) { return $cr_ex($v) !== array('exempt_catalog'); })
	&& $cr_ex('p') === array('exempt_catalog', 'exempt_short') && $cr_ex('fe') === array('exempt_catalog', 'exempt_short'));
t_ok('exempt_catalog: a payment or api route, a similar name and another parameter raise nothing',
	!array_filter(array('payment/zarinpal/callback', 'payment/', 'api/', 'feeds/x', 'common/header'), function ($v) use ($cr_ex) { return $cr_ex($v) !== array(); })
	&& $cr(array('exempt_params' => array('path' => array('feed/')))) === array());
t_ok('exempt_short: a value under 4 characters or a path under 5 warns; 4 and 5 do not; an empty value exempts nothing',
	$cr(array('exempt_params' => array('do' => array('abc')))) === array('exempt_short' => 'warning') && $cr(array('exempt_params' => array('do' => array('abcd', '')))) === array()
	&& $cr(array('exempt_paths' => array('/api'))) === array('exempt_short' => 'warning') && $cr(array('exempt_paths' => array('/api/'))) === array());
t_ok('trust_headers_on: critical when on, nothing when off', $cr(array('challenge' => array('trust_headers' => true))) === array('trust_headers_on' => 'critical')
	&& $cr(array('challenge' => array('trust_headers' => false))) === array());
t_ok('holdout_on: 1 warns, 0 does not', $cr(array('holdout_pct' => 1)) === array('holdout_on' => 'warning') && $cr(array('holdout_pct' => 0)) === array());
t_ok('enforce_all_off: only with a real secret and all three switches off', $cr(array('enforce' => array('block' => false))) === array('enforce_all_off' => 'warning')
	&& $cr(array('enforce' => array('block' => false, 'ratelimit' => true))) === array() && $cr(array('secret' => 'CHANGE_ME', 'enforce' => array('block' => false))) === array());
$cr_rule = array('enabled' => true, 'expires_at' => 0, 'action' => 'captcha', 'mode' => 'enforce');
$cr_cap = function (array $cap, array $over = array(), array $rules = array()) use ($cr) { return $cr(array_merge(array('captcha' => $cap), $over), $rules); };
$cr_on = array('enforce' => array('challenge' => true), 'challenge' => array('gate_post' => true));
t_ok('captcha_weak: classic below level 4, once a CAPTCHA can be served (rule, escalation, device budget, enforced score, ignored check)',
	$cr_cap(array('level' => 3), array(), array($cr_rule)) === array('captcha_weak' => 'warning') && $cr_cap(array('level' => 3, 'escalate_score' => 60)) === array('captcha_weak' => 'warning')
	&& $cr_cap(array('device_budget' => true)) === array('captcha_weak' => 'warning') && $cr_cap(array('score' => 50, 'score_mode' => 'enforce')) === array('captcha_weak' => 'warning')
	&& $cr(array_replace_recursive($cr_on, array('challenge' => array('ignored_max' => 30)))) === array('captcha_weak' => 'warning'));
t_ok('captcha_weak: not at level 4, in strong mode, or while no CAPTCHA can be served (no rule, a monitor or switched-off rule, a logged score)',
	$cr_cap(array('level' => 4), array(), array($cr_rule)) === array() && $cr_cap(array('level' => 3, 'mode' => 'strong'), array(), array($cr_rule)) === array() && $cr_cap(array('level' => 3)) === array()
	&& $cr_cap(array('level' => 3), array(), array(array_merge($cr_rule, array('mode' => 'monitor')), array_merge($cr_rule, array('enabled' => false)))) === array()
	&& $cr_cap(array('score' => 50)) === array() && $cr(array('challenge' => array('ignored_max' => 30))) === array());
t_ok('gate_post_off: info while the challenge is enforced and gate_post is off', $cr(array('enforce' => array('challenge' => true))) === array('gate_post_off' => 'info')
	&& $cr($cr_on) === array());
$cr_full = function ($file, $secret) { $c = require $file; $c['secret'] = $secret; return array_map(function ($r) { return $r[0] . ':' . $r[1]; }, gv_config_risks(gv_cfg_defaults($c))); };
t_ok('the shipped guard/config.php with a real secret raises exactly enforce_all_off; scripts/config.dev.php exactly holdout_on and gate_post_off',
	$cr_full(__DIR__ . '/../guard/config.php', 'a-real-secret') === array('enforce_all_off:warning')
	&& $cr_full(__DIR__ . '/config.dev.php', 'dev-only-secret') === array('holdout_on:warning', 'gate_post_off:info'));
t_ok('hand-edited nonsense (not a list, nested, null) raises nothing and no warning', gv_config_risks(array('cdn_ranges' => null, 'exempt_params' => array('route' => array(array('x'), null)), 'exempt_paths' => 'x/y/z', 'captcha' => 5)) === array());
t_ok('a warning never blocks a save: a /8 in cdn_ranges and a one-character exempt_params value are still accepted',
	gv_overlay_validate('cdn_ranges', array('10.0.0.0/8')) === array(true, array('10.0.0.0/8')) && gv_overlay_validate('exempt_params', array('route' => array('p'))) === array(true, array('route' => array('p'))));

$ca_dir = sys_get_temp_dir() . '/gv-audit-' . getmypid();
@mkdir($ca_dir);
$ca_run = function ($php) use ($ca_dir) {
	file_put_contents($ca_dir . '/c.php', $php);
	$env = array('GV_CONFIG' => $ca_dir . '/c.php', 'GV_OVERLAY' => $ca_dir . '/none.json', 'GV_RULES' => $ca_dir . '/none-rules.json', 'PATH' => (string)getenv('PATH'));
	$p = proc_open(array(PHP_BINARY, __DIR__ . '/config-audit.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $io, null, $env);
	$o = stream_get_contents($io[1]); $e = stream_get_contents($io[2]);
	return array(proc_close($p), $o, $e);
};
$ca_cfg = function (array $over) { return '<?php return ' . var_export(array_replace_recursive(array('secret' => 'dev-only-secret', 'holdout_salt' => 'salt-7781', 'redis' => array('password' => 'redis-pw-5512', 'username' => 'redis-user-19'),
	'enforce' => array('block' => true)), $over), true) . ';'; };
$ca0 = $ca_run($ca_cfg(array()));
$ca0i = $ca_run($ca_cfg(array('enforce' => array('challenge' => true))));
$ca1 = $ca_run($ca_cfg(array('cdn_ranges' => array('10.0.0.0/8'))));
$ca2 = $ca_run($ca_cfg(array('exempt_params' => array('route' => array("fe\ned/", 'feed/')), 'holdout_pct' => 2)));
$cau = $ca_run($ca_cfg(array('secret' => 'CHANGE_ME')));
$cax = $ca_run('<?php return array("secret" => "dev-only-secret" "x");');
t_ok('config-audit: no risk = the OK line and exit 0; INFO only = exit 0', $ca0 === array(0, "OK no configuration risks\n", '') && $ca0i === array(0, "INFO gate_post_off challenge.gate_post\n", ''));
t_ok('config-audit: warnings only = exit 1', $ca1 === array(1, "WARNING cdn_wide 10.0.0.0/8\n", ''));
t_ok('config-audit: a critical risk = exit 2, one line per risk whatever a value holds', $ca2 === array(2, "CRITICAL exempt_catalog route: feed/\nWARNING holdout_on holdout_pct 2\n", ''));
t_ok('config-audit: an unconfigured secret is not "OK" (exit 1); a file that does not parse is exit 3 without quoting it', $cau[0] === 1 && strpos($cau[1], 'WARNING secret_default ') === 0
	&& $cax[0] === 3 && $cax[1] === '' && strpos($cax[2], 'ERROR ') === 0);
$ca_all = json_encode(array($ca0, $ca0i, $ca1, $ca2, $cau, $cax));
t_ok('config-audit: no secret, salt or Redis credential in stdout or stderr', !array_filter(array('dev-only-secret', 'salt-7781', 'redis-pw-5512', 'redis-user-19'), function ($s) use ($ca_all) { return strpos($ca_all, $s) !== false; }));
array_map('unlink', (array)glob($ca_dir . '/*'));
@rmdir($ca_dir);

// --------------------------------------------------------------------------
t_section('limits.v6_mint_prefix');

$mp = function ($ip, $bits = null) { $c = gv_cfg_defaults($bits === null ? array() : array('limits' => array('v6_mint_prefix' => $bits))); return gv_mint_net(array('ip' => $ip, 'ipn' => gv_ip_net($ip)), $c); };
t_ok('default and 64: exactly gv_ip_net()', $mp('2001:db8:5:1ff::9') === '2001:db8:5:1ff::/64' && $mp('2001:db8:5:1ff::9', 64) === gv_ip_net('2001:db8:5:1ff::9'));
t_ok('56 and 48: the wider network', $mp('2001:db8:5:1ff::9', 56) === '2001:db8:5:100::/56' && $mp('2001:db8:5:1ff::9', '56') === '2001:db8:5:100::/56' && $mp('2001:db8:5:1ff::9', 48) === '2001:db8:5::/48');
t_ok('IPv4 and what is no address are unchanged in all three', !array_filter(array(48, 56, 64), function ($b) use ($mp) { return $mp('198.51.100.9', $b) !== '198.51.100.9' || $mp('', $b) !== '' || $mp('not:an:ip', $b) !== 'not:an:ip'; }));
t_ok('config.php: any other value is 64', !array_filter(array(47, 52, 63, 65, 0, '56x', null, true, 128), function ($b) { return gv_cfg_defaults(array('limits' => array('v6_mint_prefix' => $b)))['limits']['v6_mint_prefix'] !== 64; }));
t_ok('overlay: 48, 56 and 64 only', !array_filter(array(48, 56, 64), function ($b) { return gv_overlay_validate('limits.v6_mint_prefix', $b) !== array(true, $b); })
	&& !array_filter(array(47, 52, 63, 65, '56x', '56', 56.0, true, null), function ($b) { return gv_overlay_validate('limits.v6_mint_prefix', $b)[0] !== false; }));

// ---- path rules: other spellings of one page (2026.12.40). What Apache 2.4 + mod_php + OpenCart's rewrite + MariaDB open as /p was measured; the
// list is in docs/06-KNOWN-LIMITS.md.
$pr = function ($op, array $v, $more = array()) { return $more + array('id' => 'r-p', 'enabled' => true, 'mode' => 'enforce', 'action' => 'block', 'priority' => 1, 'skip_verified_bots' => true, 'ua' => null,
	'path' => array('op' => $op, 'type' => 'prefix', 'values' => $v), 'country' => null, 'asn' => null, 'expires_at' => 0, 'pow_bits' => 0); };
$pf = function ($uri) { parse_str((string)substr((string)strstr($uri, '?'), 1), $g);
	return gv_facts(array('REQUEST_URI' => $uri, 'REMOTE_ADDR' => '203.0.113.9'), $g, array(), gv_cfg_defaults(array())); };
$pm = function ($rule, $uri) use ($pf) { return gv_rules_match($pf($uri), array($rule), 1) !== null; };
$miss = array_filter(array('/p', '/p/item', '//p', '///p//item', '/P', '/P/ITEM', '/%70', '/%50', '/./p', '/x/../p', '/%2e/p', '/x/%2e%2e/p', '/%E1%B9%95/item', '/x?_route_=p', '/index.php?_route_=P/item', 'http://shop.example/P', '/p:80', '/p?x=1', '/%2Fp', '/x/./../p'),
	function ($u) use ($pm, $pr) { return !$pm($pr('include', array('/p')), $u); });
t_ok('path rule on /p: every spelling the server or the shop opens as /p matches', !$miss, implode(' ', $miss));
$twice = array('_route_' => 'p') ; $f2 = $pf('/%2570'); $f2['params'] = $twice;
t_ok('... and one that is decoded twice (/%2570, the shop is given _route_=p)', gv_rules_match($f2, array($pr('include', array('/p'))), 1) !== null);
$wrong = array_filter(array('/', '/x', '/x/p', '/;x/p', '/q', '/x?a=/p', '/x?_route_=q', '/%D9%BE', '/..p', '/.p', '/x/..p', '/index.php?route=p', '/x/p/../y', '/p/../x', '/%5Cp', '/x%2F..%2Fy'), function ($u) use ($pm, $pr) { return $pm($pr('include', array('/p')), $u); });
t_ok('... other pages do not', !$wrong, implode(' ', $wrong));
t_ok('every path but /pay: its spellings are left out, a way around it is not', !$pm($pr('exclude', array('/pay')), '/pay/1') && !$pm($pr('exclude', array('/pay')), '//Pay/1') && !$pm($pr('exclude', array('/pay')), '/pay/1?_route_=pay/1')
	&& $pm($pr('exclude', array('/pay')), '/pay/../p') && $pm($pr('exclude', array('/pay')), '/pay?_route_=p') && $pm($pr('exclude', array('/pay')), '/p') && !$pm($pr('exclude', array('/a+b')), '/a+b?_route_=a%20b'));
t_ok('a value about a spelling stays about it: /../ , /./ , // , %, /. (dot files)', gv_rule_path_compile(array('/../', '/x/./y', '/a//b', '/%', '/%D9%8', '/.', '/..')) === array(array('/../', true), array('/x/./y', true), array('/a//b', true), array('/%', true), array('/%D9%8', true), array('/.', true), array('/..', true))
	&& !$pm($pr('include', array('/../')), '/p') && $pm($pr('include', array('/../')), '/../etc') && !$pm($pr('include', array('/.')), '/p') && $pm($pr('include', array('/.')), '/.env') && $pm($pr('include', array('/.git')), '//.GIT/config'));
t_ok('a rule that only logs is not matched through _route_, so it cannot hide the rule after it', gv_rules_match($pf('/p?_route_=a'), array($pr('include', array('/a'), array('id' => 'r-l', 'action' => 'log')), $pr('include', array('/a'), array('id' => 'r-m', 'mode' => 'monitor')), $pr('include', array('/p'))), 1)['id'] === 'r-p');
// The same decisions as before for the addresses a shop links to: the old comparison, on every pair.
$old = function (array $cond, $path) { $hit = false; foreach ($cond['values'] as $v) { if (strncmp($path, $v, strlen($v)) === 0) { $hit = true; break; } } return $cond['op'] === 'include' ? $hit : !$hit; };
$urls = array('/', '/index.php', '/index.php?route=product/product&product_id=5', '/p', '/p/', '/p/item-1', '/product', '/product/phone_2.html', '/products?page=2', '/checkout', '/checkout/success', '/pay/callback?x=1', '/%D9%85%D8%AD%D8%B5%D9%88%D9%84', '/%d9%85%d8%ad%d8%b5%d9%88%d9%84/1',
	'/%D9%84%D9%BE%E2%80%8C%D8%AA%D8%A7%D9%BE/%D8%A7%DB%8C%D8%B3%D9%88%D8%B3', '/a-b/c_d~e', '/a%20b/c', '/a+b', '/a&b', '/caf%C3%A9', '/.well-known/x', '/admin/index.php', '/x.jpg', '/feed/rss', '/image/cache/a-300x300.webp', '/en-gb/p', '/p2', '/tag/%23sale', '/100%25', '/a,b;c=1', '/@user', '/p/item?_route_x=1');
$vals = array('/', '/p', '/p/', '/product', '/prod', '/checkout', '/pay/', '/index.php', '/%D9%85', '/%D9%85%D8%AD%D8%B5%D9%88%D9%84', '/%D9%84%D9%BE%E2%80%8C', '/%D9%8', '/a', '/a%20b', '/a+b', '/a&', '/caf%C3%A9', '/.', '/.well-known', '/admin', '/x.j', '/image/', '/en-gb/', '/tag/%23', '/100%25', '/@', '/nothing');
$diff = array(); $n = 0;
foreach ($urls as $u) {
	foreach (array(false, true) as $rewritten) {                                                                          // as the front controller sees it as well
		$f = $pf($u); $oldpath = (string)parse_url($u, PHP_URL_PATH);
		if ($rewritten && strpos($u, 'index.php') === false) { $f['params'] = array('_route_' => substr(str_replace('+', ' ', rawurldecode(strtok($u, '?'))), 1)) + $f['params']; }
		foreach ($vals as $v) { foreach (array('include', 'exclude') as $op) { $r = $pr($op, array($v)); $n++; if ((gv_rules_match($f, array($r), 1) !== null) !== $old($r['path'], $oldpath)) { $diff[] = $op . ' ' . $v . ' on ' . $u; } } }
	}
}
// The two differences: an escape in small letters is the same page as in capitals, and the shop is given /a+b as "a b" (both measured; missed before).
$diff = array_values(array_unique(array_filter($diff, function ($d) { return strpos($d, '/%d9') === false && $d !== 'include /a%20b on /a+b'; })));
t_ok('existing rules decide the same for normal addresses (' . $n . ' pairs of a rule and an address)', !$diff, implode(' | ', array_slice($diff, 0, 8)));
$src = gv_rules_cache_source(array($pr('include', array('/P/x', '/../')))); $slim = eval(substr($src, strpos($src, 'return ')));
t_ok('the rules cache carries the prefixes made ready; a cache from the previous version (without them) decides the same', $slim[0]['path']['pre'] === array(array('/p/x', false), array('/../', true)) && $slim[0]['path']['values'] === array('/P/x', '/../') && $pm($slim[0], '//p/X1') && $pm($pr('include', array('/P/x')), '//p/X1'));
t_ok('gv_uri_path: the path the server opens, also after two slashes', array_map('gv_uri_path', array('//index.php/pay/callback?route=product/product', '//p', '///', '/a:80', '', '*', '/p#x', '/a%20b?c', 'http://h/x?y')) === array('/index.php/pay/callback', '/p', '/', '/a:80', '/', '*', '/p', '/a%20b', '/x'));
$exc = array('/pay/'); $exp = array('route' => array('payment/')); $exf = array('/', '/index.php');
t_ok('exempt paths: //index.php/pay/callback opens the shop and is not exempt any more; //index.php?route=payment/... (a gateway with one slash too many) still is',
	!gv_is_exempt($pf('//index.php/pay/callback?route=product/product'), $exc, $exp, $exf) && gv_is_exempt($pf('//index.php?route=payment/mellat/callback'), $exc, $exp, $exf) && gv_is_exempt($pf('//pay/callback'), $exc, $exp, $exf) && gv_is_exempt($pf('/pay/callback'), $exc, $exp, $exf));

// --------------------------------------------------------------------------
echo "\n";
echo "PASS " . $GV_PASS . "  FAIL " . $GV_FAIL . "  SKIP " . $GV_SKIP . "\n";
exit($GV_FAIL === 0 ? 0 : 1);
