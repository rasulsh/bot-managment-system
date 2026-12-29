<?php
// Several CAPTCHA types at once (guard/captypes.php, 2026.12.39) through the real request flow: PHP's built-in server +
// scripts/dev-router.php, a private Redis and scripts/captcha-standin.php in place of the three outside services. Run through
// captypes-test.sh. The test knows the secret, so it can solve the built-in puzzles from the nonce.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'standin-port:', 'work:', 'prev:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6431);
$PORT = (int)($opt['http-port'] ?? 8181);
$SPORT = (int)($opt['standin-port'] ?? 8186);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-captypes'), '/');

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';
require $ROOT . '/guard/strong.php';
require $ROOT . '/guard/shapes.php';
require $ROOT . '/guard/captypes.php';

const SECRET = 'captypes-test-secret';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const UA2 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
const GOOD = 'w0.h0.m0.l0.c0.p0.g0.s0.n0.t4200.i1';

@mkdir($WORK . '/logs', 0777, true);
@mkdir($WORK . '/geo', 0777, true);
@mkdir($WORK . '/standin', 0777, true);

require __DIR__ . '/lib-flowtest.php';

function write_config(array $captcha = array(), array $over = array()) {
	global $WORK, $RPORT;
	$c = array(
		'secret' => SECRET, 'redis' => array('host' => '127.0.0.1', 'port' => $RPORT, 'timeout' => 0.5), 'log_dir' => $WORK . '/logs', 'holdout_pct' => 0, 'capture_outcomes' => false,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true), 'cdn_ranges' => array('127.0.0.1/32'), 'challenge' => array('pow_bits' => 4, 'bind_ip' => true),
		'limits' => array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000, 'preview' => 20, 'bot' => 600, 'bot_unverified' => 300),
		'known_bots' => array('googlebot'), 'preview_bots' => array(), 'exempt_paths' => array('/shop/callback'), 'exempt_params' => array('route' => array('payment/')), 'exempt_params_paths' => array('/shop/x'),
		'honeypot_path' => '/old-archive',
		'captcha' => $captcha + array('mode' => 'classic', 'type' => 'shapes', 'pow_bits' => 4, 'ip_budget' => 1000, 'group_solves' => 0),
	);
	foreach ($over as $k => $v) { $c[$k] = (is_array($v) && isset($c[$k]) && is_array($c[$k])) ? array_merge($c[$k], $v) : $v; }
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn " . var_export($c, true) . ";\n");
}
const ALL_ON = array('on_classic' => true, 'on_shapes' => true, 'on_text' => true, 'on_arcaptcha' => true, 'on_turnstile' => true, 'on_recaptcha' => true);

function write_keys(array $change = array()) {
	global $WORK;
	$k = array();
	foreach (array('arcaptcha', 'turnstile', 'recaptcha') as $t) { $k[$t] = array('site' => 'site-' . $t, 'secret' => 'secret-' . $t, 'hosts' => array('shop.test'), 'ok' => 1700000000); }
	foreach ($change as $t => $c) { $k[$t] = array_merge($k[$t], $c); }
	file_put_contents($WORK . '/keys.php', gv_ct_keys_text($k));
}

// $rules: path => array(captcha_type, captcha_else) or an action.
function write_type_rules(array $rules) {
	global $WORK;
	$list = array();
	foreach ($rules as $path => $r) {
		$list[] = array('id' => 'r-' . trim(strtr($path, '/.', '--'), '-'), 'name' => $path, 'enabled' => true, 'mode' => 'enforce', 'action' => is_array($r) ? 'captcha' : $r, 'priority' => 10 + count($list),
			'skip_verified_bots' => true, 'ua' => null, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array($path)), 'country' => null, 'asn' => null, 'expires_at' => 0, 'pow_bits' => 0, 'note' => '',
			'created_by' => '', 'created_at' => 0, 'updated_at' => 0) + (is_array($r) ? array_filter(array('captcha_type' => $r[0] ?? '', 'captcha_else' => $r[1] ?? '')) : array());
	}
	file_put_contents($WORK . '/rules.json', json_encode(array('rules' => $list)));
	$read = gv_rules_read($WORK . '/rules.json');
	if (count($read) !== count($list)) { fwrite(STDERR, "captypes: the test rules were not accepted\n"); exit(2); }
	file_put_contents($WORK . '/rules.cache.php', gv_rules_cache_source($read));
}

function start_standin() {
	global $ROOT, $WORK, $SPORT, $SERVERS;
	$cmd = array(PHP_BINARY, '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $SPORT, $ROOT . '/scripts/captcha-standin.php');
	$SERVERS[] = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $WORK . '/standin.log', 'a'), 2 => array('file', $WORK . '/standin.log', 'a')), $pipes, $ROOT,
		array_merge(getenv(), array('GV_STANDIN_DIR' => $WORK . '/standin', 'PHP_CLI_SERVER_WORKERS' => '6')));
	for ($i = 0; $i < 100; $i++) { $s = @fsockopen('127.0.0.1', $SPORT, $e, $m, 0.2); if ($s) { fclose($s); return; } usleep(50000); }
	fwrite(STDERR, "captypes: the stand-in server did not start\n"); exit(2);
}
function mode($m) { global $WORK; if ($m === '') { @unlink($WORK . '/standin/mode'); } else { file_put_contents($WORK . '/standin/mode', $m); } }
function calls() { global $WORK; $f = $WORK . '/standin/calls.log'; $l = is_file($f) ? file($f, FILE_IGNORE_NEW_LINES) : array(); return array_map(function ($x) { return json_decode($x, true); }, $l); }

$FAILS = 0; $COUNT = 0;
function ok($name, $cond, $detail = '') {
	global $FAILS, $COUNT;
	$COUNT++;
	if (!$cond) { $FAILS++; }
	echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n";
}
function head($t) { echo "\n-- $t\n"; }
function log_rows() {
	global $WORK;
	$out = array();
	foreach (glob($WORK . '/logs/*.jsonl') as $f) { foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) { $r = json_decode($l, true); if (is_array($r)) { $out[] = $r; } } unlink($f); }
	return $out;
}
// One request with a body. The status, the headers, the page and its log row.
function req($method, $path, $ip, array $extra = array(), $body = '', $ua = UA, $accept = HTML, $port = null) {
	global $PORT;
	$h = $extra + array('User-Agent' => $ua, 'Accept' => $accept, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	log_rows();
	$s = fsockopen('127.0.0.1', $port ?: $PORT, $e, $m, 2.0);
	stream_set_timeout($s, 12);
	$r = "$method $path HTTP/1.1\r\nHost: shop.test\r\nConnection: close\r\n";
	foreach ($h as $k => $v) { $r .= "$k: $v\r\n"; }
	if ($method === 'POST') { $r .= 'Content-Length: ' . strlen($body) . "\r\n"; }
	fwrite($s, $r . "\r\n" . $body);
	$raw = stream_get_contents($s);
	fclose($s);
	list($head, $b) = array_pad(explode("\r\n\r\n", (string)$raw, 2), 2, '');
	$rows = log_rows();
	return array('status' => (int)(explode(' ', $head)[1] ?? 0), 'head' => $head, 'body' => $b, 'row' => $rows ? end($rows) : array());
}
function has_rs(array $r, $c) { return in_array($c, $r['row']['rs'] ?? array(), true); }
function why(array $r) { return $r['status'] . ' ' . json_encode(array_intersect_key($r['row'], array_flip(array('act', 'rs', 'cap', 'cty', 'cfb', 'tt', 'tl', 'dev')))); }

// A browser: its cookies, address and User-Agent.
final class Client {
	public $jar = array(); public $ip; public $ua; public $port = null;
	public $app = '';                       // the browser inside an Android app: its package name goes along with every request that has no X-Requested-With of its own
	function __construct($ip, $ua = UA) { $this->ip = $ip; $this->ua = $ua; }
	function send($method, $path, array $h = array(), $body = '', $accept = HTML) {
		$c = array();
		foreach ($this->jar as $k => $v) { $c[] = $k . '=' . rawurlencode($v); }
		if ($c) { $h['Cookie'] = implode('; ', $c); }
		if ($this->app !== '') { $h += array('X-Requested-With' => $this->app); }
		$r = req($method, $path, $this->ip, $h, $body, $this->ua, $accept, $this->port);
		preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)(.*)$/mi', $r['head'], $m, PREG_SET_ORDER);
		foreach ($m as $x) { if ($x[2] === '' || $x[2] === 'deleted' || strpos($x[3], 'Max-Age=0') !== false) { unset($this->jar[$x[1]]); } else { $this->jar[$x[1]] = urldecode($x[2]); } }
		return $r;
	}
	function get($path, $accept = HTML) { return $this->send('GET', $path, array(), '', $accept); }
	function xhr($path) { return $this->send('GET', $path, array('X-Requested-With' => 'XMLHttpRequest'), '', '*/*'); }
}
// No page asks for more than 24 bits: more means that a helper read the wrong field of a nonce, and the search would never end.
function pow_of($s, $bits) {
	if ($bits < 0 || $bits > 24) { fwrite(STDERR, "ERROR: proof of work of $bits bits asked for (nonce " . substr($s, 0, 80) . ")\n"); exit(2); }
	for ($c = 0; ; $c++) { if (gv_pow_ok($s, (string)$c, $bits)) { return (string)$c; } }
}

// Which page is this? array(type shown, fallback for, flag, nonce)
function shown(array $r) {
	if ($r['status'] === 200 && empty($r['row']['hst'])) { return array('page', '', '', ''); }         // hst: a check page sent with 200 (inside an app)
	if (strpos($r['body'], gv_ct_string_defaults()['ex_later_title']) !== false) { return array('later', '', '', ''); }
	if (!preg_match("/var N = '([^']+)'/", $r['body'], $m)) { return array('http' . $r['status'], '', '', ''); }
	$n = $m[1];
	if ($n[0] === 'E') { return array(gv_ct_name(explode('.', $n)[1]), '', '', $n); }
	if ($n[0] === 'F') { $x = gv_ct_fallback_parse($n); $p = gv_strong_nonce_parse($x[2]); return array($p[0] === 't' ? 'text' : 'shapes', $x[0], $x[1], $n); }
	if ($n[0] === 'S') { return array(gv_strong_nonce_parse($n)[0] === 't' ? 'text' : 'shapes', '', '', $n); }
	return array(substr_count($n, '.') === 5 ? 'classic' : 'check', '', '', $n);
}
// The answer to a built-in puzzle, made from the secret (the text ones by trying the signature of a chosen text).
function builtin_answer($n) {
	$secret = SECRET;
	if ($n[0] === 'F') { $x = gv_ct_fallback_parse($n); $secret = gv_ct_fallback_secret(SECRET, gv_ct_codes()[$x[0]], $x[1]); $n = $x[2]; }
	$p = gv_strong_nonce_parse($n);
	$l = gv_shapes_layout($secret, $p[2], (int)$p[5]);
	$o = array();
	foreach ($l['targets'] as $i) { $c = gv_shapes_center($l, $i); $o[] = (int)round($c[0]) . ',' . (int)round($c[1]); }
	return implode(';', $o);
}
function answer_builtin(Client $c, $path, $n, $answer = null) {
	$x = $n[0] === 'F' ? gv_ct_fallback_parse($n)[2] : $n;
	$bits = $x[0] === 'S' ? gv_strong_nonce_parse($x)[3] : gv_captcha_nonce_parse($x)[2];
	$answer = $answer === null ? builtin_answer($n) : $answer;
	return $c->send('POST', $path, array('X-GV' => $n, 'X-GV-A' => $answer, 'X-GV-P' => pow_of($bits >= GV_CAPTCHA_BOUND_BITS ? $n . ':' . $answer : $n, $bits), 'X-GV-S' => GOOD . '.e0.k0.f600'));
}
// Our own classic nonce with an answer we know: the picture itself is not read.
function classic_solve(Client $c, $path) {
	$n = gv_captcha_nonce_make(SECRET, $c->ua, $c->ip, 4, 180, 'ABCD');
	return $c->send('POST', $path, array('X-GV' => $n, 'X-GV-A' => 'ABCD', 'X-GV-P' => pow_of($n, 4), 'X-GV-S' => GOOD));
}
function ext_answer($n, $how = 'ok') { return $how . '~' . explode('.', $n)[3] . '~' . bin2hex(random_bytes(12)); }
function ext_post(Client $c, $path, $n, $body, array $h = array()) { return $c->send('POST', $path, $h + array('X-GV' => $n, 'X-GV-P' => pow_of($n, (int)explode('.', $n)[4]), 'X-GV-S' => GOOD, 'Content-Type' => 'text/plain'), $body); }
// Open a page and solve whatever is asked, as a person does. Returns the pages seen.
function visit(Client $c, $path, $max = 5) {
	$seen = array();
	for ($i = 0; $i < $max; $i++) {
		$s = shown($c->get($path));
		$seen[] = $s[0] . ($s[1] !== '' ? '(' . $s[1] . $s[2] . $s[0][0] . ')' : '');
		if ($s[0] === 'page' || $s[0] === 'later' || strncmp($s[0], 'http', 4) === 0) { break; }
		if ($s[0] === 'check') { $c->send('POST', $path, array('X-GV' => $s[3], 'X-GV-P' => pow_of($s[3], (int)explode('.', $s[3])[2]))); }
		elseif ($s[0] === 'classic') { classic_solve($c, $path); }
		elseif (gv_ct_is_ext($s[0])) { ext_post($c, $path, $s[3], ext_answer($s[3])); }
		else { answer_builtin($c, $path, $s[3]); }
	}
	return implode(' > ', $seen);
}
function flush_redis() { redis_cmd(array('FLUSHALL')); }
function rget($k) { return redis_cmd(array('GET', gv_key($k))); }

$RULES = array('/ts' => array('turnstile'), '/gg' => array('recaptcha'), '/arc' => array('arcaptcha'), '/sh' => array('shapes'), '/cl' => array('classic'), '/later' => array('turnstile', 'later'), '/any' => array(), '/chk' => 'challenge', '/blk' => 'block');
write_type_rules($RULES);
write_config(ALL_ON);
write_keys();
$ENV_EXT = array('GV_CAPTCHA_KEYS' => $WORK . '/keys.php', 'GV_CAPTCHA_VERIFY_BASE' => 'http://127.0.0.1:' . $SPORT, 'GV_CAPTCHA_SCRIPT_BASE' => 'http://127.0.0.1:' . $SPORT);
start_standin();
start_server($PORT, $ENV_EXT);
start_server($PORT + 1, array_merge($ENV_EXT, array('GV_CAPTCHA_NO_GD' => '1')));

// ------------------------------------------------------------------
head('One type in use: nothing of this exists');
write_config(array());
flush_redis();
$c = new Client('5.0.0.1');
$r = $c->get('/ts');
ok('a rule that names a type that is off shows the default', shown($r)[0] === 'classic' && $r['row']['cty'] === 'classic', why($r));
ok('one type: a solve sets the token cookie and no second cookie', classic_solve($c, '/ts')['status'] === 204 && !isset($c->jar['_gvp']) && count($c->jar) === 1, json_encode($c->jar));
ok('one type: the level c token is the one it always was', strpos($c->jar['_gv'], '.c.') !== false && $c->get('/ts')['status'] === 200);
ok('one type: no outgoing call, no new Redis key', !calls() && !array_filter((array)redis_cmd(array('KEYS', '*')), function ($k) { return strpos($k, ':cx') !== false; }));
write_config(array('mode' => 'strong', 'on_shapes' => true, 'on_turnstile' => true));
write_keys(array('turnstile' => array('ok' => 0)));
$r = (new Client('5.0.0.2'))->get('/ts');
ok('keys that never passed the test: the service is not used', shown($r)[0] === 'shapes' && strpos($r['head'], 'Content-Security-Policy') === false, why($r));

// ------------------------------------------------------------------
head('Each rule gets its type, and only that type opens it');
write_keys();
write_config(ALL_ON);
flush_redis();
foreach (array('/ts' => 'turnstile', '/gg' => 'recaptcha', '/arc' => 'arcaptcha', '/sh' => 'shapes', '/cl' => 'classic', '/any' => 'classic') as $p => $t) {
	$c = new Client('5.1.0.' . ord($p[1]));
	$r = $c->get($p);
	ok("$p shows $t and logs it", shown($r)[0] === $t && $r['status'] === 503 && $r['row']['cty'] === $t && $r['row']['cap'] === 'show' && !isset($r['row']['cfb']), why($r));
	$v = visit($c, $p);
	ok("$p: solved once, then the page", $v === $t . ' > page', $v);
	$r = $c->get($p);
	ok("$p: the row says which type the visitor holds", ($r['row']['tt'] ?? '') === gv_ct_codes()[$t] && ($r['row']['tl'] ?? '') === 'c', why($r));
}
$r = (new Client('5.1.1.1'))->get('/ts');
preg_match('/^Content-Security-Policy: (.*)$/mi', $r['head'], $m);
ok('the CSP is on the service page and names that service only', isset($m[1]) && strpos($m[1], "default-src 'none'") !== false && strpos($m[1], '127.0.0.1:' . $SPORT) !== false && strpos($m[1], 'google') === false);
ok('no CSP header on a built-in puzzle', stripos((new Client('5.1.1.2'))->get('/sh')['head'], 'Content-Security-Policy') === false);
ok('the page holds the site key and not the secret', strpos($r['body'], 'site-turnstile') !== false && strpos($r['body'], 'secret-turnstile') === false && strpos($r['body'], SECRET) === false);

$a = new Client('5.2.0.1');
visit($a, '/ts');
$r = $a->get('/gg');
ok('a valid pass of type A does not open a rule for B', shown($r)[0] === 'recaptcha' && $r['status'] === 503, why($r));
ok('nor by asking for something that is not a page', $a->xhr('/gg')['status'] === 403);
ok('nor with another Accept header', $a->get('/gg', '*/*')['status'] === 403);
ok('the rule for A stays open to it, pages and calls', $a->get('/ts')['status'] === 200 && $a->xhr('/ts')['status'] === 200);
$dev = $a->get('/ts')['row']['dev'];
ok('after solving B both are open, again and again: no loop', visit($a, '/gg') === 'recaptcha > page' && visit($a, '/ts') === 'page' && visit($a, '/gg') === 'page' && visit($a, '/sh') === 'shapes > page'
	&& visit($a, '/ts') === 'page' && visit($a, '/gg') === 'page' && visit($a, '/cl') === 'classic > page' && visit($a, '/ts') === 'page' && visit($a, '/sh') === 'page');
$r = $a->get('/any');
ok('a rule without a type accepts any of them', $r['status'] === 200 && $r['row']['tt'] === 'c,g,s,u', why($r));
ok('the visitor keeps one device id through all of it', $r['row']['dev'] === $dev);

head('Old tokens and copied passes');
$o = new Client('5.2.1.1');
$o->jar['_gv'] = gv_tok_make(SECRET, '', 'c');
ok('an old level c token opens a rule without a type', $o->get('/any')['status'] === 200);
ok('an old level c token does not open a rule with one, not even classic', shown($o->get('/ts'))[0] === 'turnstile' && shown($o->get('/cl'))[0] === 'classic');
ok('it keeps its token level after solving the other type', visit($o, '/ts') === 'turnstile > page' && strpos($o->jar['_gv'], '.c.') !== false && $o->get('/any')['status'] === 200);
$o->jar = array('_gv' => gv_pass_make(SECRET, bin2hex(random_bytes(12)), UA, '5.2.1.1'));
ok('nor does a strong pass without a type', shown($o->get('/ts'))[0] === 'turnstile' && $o->get('/any')['status'] === 200);
foreach (array('another browser' => array('5.2.0.1', UA2), 'another network' => array('9.9.9.9', UA)) as $n => $x) {
	$b = new Client($x[0], $x[1]); $b->jar = $a->jar;
	ok("a pass copied to $n does not open the rule", shown($b->get('/ts'))[0] === 'turnstile');
}
$b = new Client('5.2.0.1'); $b->jar = array('_gv' => gv_tok_make(SECRET, '', 'p'), '_gvp' => $a->jar['_gvp']);
ok('the types of another device id do not count', shown($b->get('/ts'))[0] === 'turnstile');
$b->jar = $a->jar; $b->jar['_gvp'] = str_replace('u0-', 'a0-', $a->jar['_gvp']);
ok('a pass with a changed type is refused', shown($b->get('/arc'))[0] === 'arcaptcha' && shown($b->get('/ts'))[0] === 'turnstile');
$b->jar['_gvp'] = '1.x.y.z._.0';
ok('a broken pass cookie is only ignored', shown($b->get('/ts'))[0] === 'turnstile');

head('Time and page budget');
write_config(ALL_ON + array('pass_pages' => 3));
$b = new Client('5.2.2.1');
visit($b, '/ts');                                              // the visit itself reads one page
ok('the pass ends after its pages', $b->get('/ts')['status'] === 200 && $b->get('/ts')['status'] === 200 && shown($b->get('/ts'))[0] === 'turnstile');
ok('and solving it again opens it again', visit($b, '/ts') === 'turnstile > page');
$dv = gv_tok_make(SECRET, '', 'p');
$old = function ($age, $fb = '') use ($dv) { return gv_ct_pass_make(SECRET, explode('.', $dv)[0], UA, '5.2.2.2', array(array('c' => 'u', 'fb' => $fb, 't' => time() - $age, 'id' => '0123456789abcdef'))); };
write_config(ALL_ON + array('pass_ttl' => 3600));
$b = new Client('5.2.2.2');
$b->jar = array('_gv' => $dv, '_gvp' => $old(3500)); $in = $b->get('/ts')['status'];
$b->jar['_gvp'] = $old(3700);
ok('each type has its own time', $in === 200 && shown($b->get('/ts'))[0] === 'turnstile');
$b->jar['_gvp'] = $old(800, 'bs'); $in = $b->get('/ts')['status'];
$b->jar['_gvp'] = $old(1000, 'bs');
ok('a fallback the browser asked for ends after minutes', $in === 200 && shown($b->get('/ts'))[0] === 'turnstile');
write_config(ALL_ON);

// ------------------------------------------------------------------
head('The outgoing call: what comes before it, and what it checks');
flush_redis();
$c = new Client('5.3.0.1');
$n = shown($c->get('/ts'))[3];
$n0 = count(calls());
$good = ext_answer($n);
$cases = array(
	'a nonce with a changed signature' => array(substr($n, 0, -1) . ($n[strlen($n) - 1] === '0' ? '1' : '0'), $good, 403),
	'a nonce of ours for another browser' => array(gv_ct_nonce_make(SECRET, 'turnstile', UA2, $c->ip, 4), $good, 403),
	'a nonce of ours for another address' => array(gv_ct_nonce_make(SECRET, 'turnstile', UA, '5.3.0.2', 4), $good, 403),
	'an empty answer' => array($n, '', 403),
	'an answer that is too long' => array($n, str_repeat('a', 9000), 403),
);
foreach ($cases as $name => $x) { $r = ext_post($c, '/ts', $x[0], $x[1]); ok("$name: refused", $r['status'] === $x[2], why($r)); }
$bad = 0; while (gv_pow_ok($n, (string)$bad, (int)explode('.', $n)[4])) { $bad++; }   // at this low difficulty a fixed number is right now and then
$r = $c->send('POST', '/ts', array('X-GV' => $n, 'X-GV-P' => (string)$bad), $good);
ok('no proof of work: refused', $r['status'] === 403 && $r['row']['act'] === 'pow_bad', why($r));
ok('none of these caused an outgoing call', count(calls()) === $n0);
$r = ext_post($c, '/ts', $n, $good);
ok('the right answer passes', $r['status'] === 204 && $r['row']['act'] === 'token_issued' && $r['row']['cap'] === 'ok' && $r['row']['cty'] === 'turnstile' && isset($r['row']['ct']), why($r));
$k = calls(); $k = end($k);
ok('Turnstile is asked with a form: secret and response, not the visitor\'s address', $k['s'] === 'turnstile' && strpos($k['type'], 'x-www-form-urlencoded') !== false && $k['fields'] === array('secret', 'response') && !$k['ip'], json_encode($k));
$n1 = count(calls());
$r = ext_post($c, '/ts', $n, ext_answer($n));
ok('the same page answers once', $r['status'] === 403 && $r['row']['act'] === 'nonce_replay' && count(calls()) === $n1);
$n2 = shown((new Client('5.3.0.1'))->get('/ts'))[3];
$r = ext_post($c, '/ts', $n2, $good);
ok('an answer used once is refused with a new nonce, without a call', $r['status'] === 403 && count(calls()) === $n1, why($r));
$one = function ($path, $how, $ip) { $c = new Client($ip); $s = shown($c->get($path)); $r = ext_post($c, $path, $s[3], ext_answer($s[3], $how)); return array($r, $c); };
list($r, $c) = $one('/arc', 'ok', '5.3.1.1');
$k = calls(); $k = end($k);
ok('ARCaptcha is asked with JSON: challenge_id, site_key, secret_key', $r['status'] === 204 && $k['fields'] === array('challenge_id', 'site_key', 'secret_key') && $k['type'] === 'application/json', json_encode($k));
foreach (array('not solved' => array('/ts', 'no'), 'the hostname of another site' => array('/ts', 'host'), 'the hostname of another site (Google)' => array('/gg', 'host'), 'an answer the service saw before' => array('/gg', 'dup'),
	'an answer made for another page' => array('/ts', 'other'), 'an answer older than the page' => array('/gg', 'old'), 'not solved (ARCaptcha)' => array('/arc', 'no')) as $name => $x) {
	list($r, $c) = $one($x[0], $x[1], '5.3.2.' . (10 + $COUNT % 200));
	ok("$name: no pass, and the service stays in use", $r['status'] === 422 && $r['row']['cap'] === 'wrong' && !isset($c->jar['_gvp']) && shown($c->get($x[0]))[0] === $r['row']['cty'], why($r));
}
ok('a wrong hostname is named in the log', has_rs($one('/ts', 'host', '5.3.2.9')[0], 'CAPT_HOST'));
write_config(ALL_ON, array('captcha' => array('ip_budget' => 3)));
flush_redis();
$n0 = count(calls());
$codes = array();
for ($i = 0; $i < 5; $i++) { $c = new Client('5.3.3.1'); $n = gv_ct_nonce_make(SECRET, 'turnstile', UA, '5.3.3.1', 4); $codes[] = ext_post($c, '/ts', $n, ext_answer($n, 'no'))['status']; }
ok('an address over its limit causes no more calls', $codes === array(422, 422, 422, 429, 429) && count(calls()) === $n0 + 3, json_encode($codes));
write_config(ALL_ON);

// ------------------------------------------------------------------
head('A service that does not work');
foreach (array('quota' => 'CAPT_FB_QUOTA', 'quotafail' => 'CAPT_FB_QUOTA', 'keys' => 'CAPT_FB_KEYS') as $how => $code) {
	flush_redis();
	list($r, $c) = $one('/gg', $how, '5.4.0.1');
	ok("Google answers \"$how\": never a pass, the page loads again", $r['status'] === 202 && has_rs($r, $code) && $r['row']['cap'] === 'fb' && !isset($c->jar['_gvp']), why($r));
	$alert = json_decode((string)rget('cxe:g'), true);
	ok("$how: an alert is raised and the service is paused for some minutes", isset($alert['r'], $alert['why'], $alert['t']) && redis_cmd(array('TTL', gv_key('cxd:g'))) > 200);
	$n0 = count(calls());
	ok("$how: the visitor gets the strong built-in puzzle, solves it once and is in", visit($c, '/gg') === 'shapes(recaptchafs) > page' && visit($c, '/gg') === 'page');
	$d = new Client('5.4.0.2');
	ok("$how: so does everybody else, with no further call", visit($d, '/gg') === 'shapes(recaptchafs) > page' && count(calls()) === $n0);
}
$dd = $d;
$jd = function ($e) { return gv_ct_judge('arcaptcha', array(200, json_encode(array('success' => false, 'error-codes' => array($e))), 10, ''), array('hosts' => array()), null)[0]; };
ok('"secret key wrong" is about our keys; a reply about the site key can come from a visitor\'s answer and is only a failed answer', $jd('invalid-input-secret') === 'keys' && $jd('sitekey-secret-mismatch') === 'fail' && $jd('invalid site_key') === 'fail');
ok('every error code ARCaptcha documents, and none at all: never a pass, and only the two about the secret key pause the service', array_map($jd, array('missing-input-sitekey', 'missing-input-secret', 'missing-input-response', 'bad-request', 'invalid-input-sitekey', 'invalid-input-secret', 'invalid-input-response', 'timeout-or-duplicate', ''))
	=== array('fail', 'keys', 'fail', 'fail', 'fail', 'keys', 'fail', 'fail', 'fail'));
foreach (array('garbage', '500') as $how) {
	flush_redis();
	list($r, $c) = $one('/gg', $how, '5.4.2.1');
	ok("Google answers \"$how\" to one visitor: never a pass, and no reason to stop using the service for everybody", $r['status'] === 202 && has_rs($r, 'CAPT_FB_DOWN') && !isset($c->jar['_gvp']) && rget('cxd:g') === null
		&& shown((new Client('5.4.2.9'))->get('/gg'))[0] === 'recaptcha', why($r));
	ok("$how: that visitor gets the built-in puzzle with the short pass, once, and is in", visit($c, '/gg') === 'shapes(recaptchabs) > page' && visit($c, '/gg') === 'page');
	// That address is shown the puzzle now; a bot that kept service pages from before can still send their answers.
	$again = array();
	for ($i = 0; $i < 3; $i++) { $n = gv_ct_nonce_make(SECRET, 'recaptcha', UA, '5.4.2.1', 4); $again[] = ext_post(new Client('5.4.2.1'), '/gg', $n, ext_answer($n, $how))['status']; }
	ok("$how: the same address again and again changes nothing for others", $again === array(202, 202, 202) && rget('cxd:g') === null, json_encode($again));
	$one('/gg', $how, '5.4.2.2'); $one('/gg', $how, '5.4.2.3');
	ok("$how: at the third network the service is paused, with an alert", rget('cxd:g') === 'down' && is_array(json_decode((string)rget('cxe:g'), true)) && visit(new Client('5.4.2.8'), '/gg') === 'shapes(recaptchafs) > page');
}
flush_redis();
$one('/gg', 'quota', '5.4.0.1'); $d = $dd; visit($d, '/gg');
$r = $d->get('/gg');
ok('the fallback pass is written down as one', $r['row']['tt'] === 'gfs', why($r));
ok('it does not open a rule for another type', shown($d->get('/ts'))[0] === 'turnstile' && shown($d->get('/sh'))[0] === 'shapes' && shown($d->get('/sh'))[1] === '');
redis_cmd(array('DEL', gv_key('cxd:g')));
ok('after the pause the service is used again', shown((new Client('5.4.0.3'))->get('/gg'))[0] === 'recaptcha');
flush_redis();
$t0 = microtime(true);
list($r, $c) = $one('/ts', 'slow', '5.4.1.1');
$s = microtime(true) - $t0;
ok('a service that never answers: given up after 3 seconds', $r['status'] === 202 && has_rs($r, 'CAPT_FB_DOWN') && $s < 4.0, round($s, 2) . ' s');
ok('its slot is free again', (int)redis_cmd(array('ZCARD', gv_key('cxn'))) === 0);
flush_redis();
for ($i = 0; $i < 5; $i++) { redis_cmd(array('ZADD', gv_key('cxn'), sprintf('%.3f', microtime(true)), 'busy' . $i)); }
$n0 = count(calls());
list($r, $c) = $one('/ts', 'ok', '5.4.1.2');
ok('five calls under way: the sixth visitor gets the built-in puzzle (a short pass: a bot can fill the queue) and no call is made', $r['status'] === 202 && has_rs($r, 'CAPT_FB_BUSY') && count(calls()) === $n0 && visit($c, '/ts') === 'shapes(turnstilebs) > page', why($r));
ok('being busy does not pause the service for others', shown((new Client('5.4.1.3'))->get('/ts'))[0] === 'turnstile');
flush_redis();
for ($i = 0; $i < 5; $i++) { redis_cmd(array('ZADD', gv_key('cxn'), sprintf('%.3f', microtime(true) - 11), 'gone' . $i)); }
ok('calls left behind by a killed worker do not count', $one('/ts', 'ok', '5.4.1.4')[0]['status'] === 204);
// "Try again later"
flush_redis();
redis_cmd(array('SET', gv_key('cxd:u'), 'down', 'EX', '300'));
$c = new Client('5.4.2.1');
$r = $c->get('/later');
ok('a rule set to "later" shows that page, not a puzzle', shown($r)[0] === 'later' && $r['status'] === 503 && $r['row']['cap'] === 'later' && has_rs($r, 'CAPT_LATER') && preg_match('/^Retry-After: 300/mi', $r['head']), why($r));
visit($c, '/ts');
ok('a fallback pass from another rule does not open it', $c->get('/ts')['status'] === 200 && shown($c->get('/later'))[0] === 'later');
redis_cmd(array('DEL', gv_key('cxd:u')));
ok('the type itself does, once the service works', visit($c, '/later') === 'turnstile > page');

// ------------------------------------------------------------------
head('The browser says it cannot load the service');
flush_redis();
$claim = function (Client $c, $path) { $n = shown($c->get($path))[3]; return ext_post($c, $path, $n, '', array('X-GV-A' => 'script')); };
$c = new Client('5.5.0.1');
$n0 = count(calls());
$r = $claim($c, '/ts');
ok('it is told to load again', $r['status'] === 202 && has_rs($r, 'CAPT_FB_BROWSER') && $r['row']['cap'] === 'fb' && count(calls()) === $n0, why($r));
ok('it gets the strong puzzle, never the classic one, and is in after one solve', visit($c, '/ts') === 'shapes(turnstilebs) > page');
$r = $c->get('/ts');
ok('the pass is marked as claimed by the browser', $r['row']['tt'] === 'ubs', why($r));
$n = 2; while ($n < 40 && $c->get('/ts')['status'] === 200) { $n++; }
ok('it lasts few pages', $n === 10, (string)$n);
ok('others still get the service', shown((new Client('5.5.0.2'))->get('/ts'))[0] === 'turnstile');
ok('the token it gives is not CAPTCHA level', strpos($c->jar['_gv'], '.c.') === false && strpos($c->jar['_gv'], '.s.') === false);
$c = new Client('5.5.0.3'); $c->jar['_gv'] = gv_tok_make(SECRET, '', 'c'); $was = $c->jar['_gv'];
$claim($c, '/ts'); visit($c, '/ts');
ok('a better token is left as it is', $c->jar['_gv'] === $was);

// One claim is one short pass, whatever is copied where.
flush_redis();
$c = new Client('5.5.1.1'); $claim($c, '/ts');
$copy = clone $c;
$p1 = shown($c->get('/ts')); $p2 = shown($copy->get('/ts'));
ok('two tabs of one claim: both show the puzzle', $p1[2] . $p2[2] === 'bb');
$new = new Client('5.5.1.1');
ok('a new cookie jar gets the service again, not the puzzle', shown($new->get('/ts'))[0] === 'turnstile');
$r = answer_builtin($new, '/ts', $p2[3]);
ok('a puzzle solved without the ticket gives nothing', $r['status'] === 409 && has_rs($r, 'CAPT_FB_USED') && !isset($new->jar['_gvp']) && !isset($new->jar['_gv']), why($r));
$p2 = shown($copy->get('/ts'));
ok('a wrong answer does not use the ticket up', answer_builtin($c, '/ts', $p1[3], '1,1;2,2;3,3')['status'] === 422 && shown($c->get('/ts'))[2] === 'b');
ok('the first solve gives the pass', answer_builtin($c, '/ts', shown($c->get('/ts'))[3])['status'] === 204 && !isset($c->jar['_gvf']) && $c->get('/ts')['status'] === 200);
$r = answer_builtin($copy, '/ts', $p2[3]);
ok('the second one, with the same ticket, does not; that browser sees the service again', $r['status'] === 409 && has_rs($r, 'CAPT_FB_USED') && !isset($copy->jar['_gvp']) && shown($copy->get('/ts'))[0] === 'turnstile', why($r));
$tk = function ($ip, $ua, $age = 0, $code = 'u') { return gv_ct_ticket_make(SECRET, $code, 'b', bin2hex(random_bytes(8)), $ua, $ip, time() - $age); };
$see = function ($ticket, $ip = '5.5.1.2', $path = '/ts') { $x = new Client($ip); $x->jar['_gvf'] = $ticket; return shown($x->get($path))[0]; };
ok('a ticket is bound: this browser, this network, this service, ten minutes, our signature', $see($tk('5.5.1.2', UA)) === 'shapes' && $see($tk('5.5.1.2', UA2)) === 'turnstile' && $see($tk('77.5.1.2', UA)) === 'turnstile'
	&& $see($tk('5.5.1.2', UA), '5.5.1.2', '/gg') === 'recaptcha' && $see($tk('5.5.1.2', UA, 601)) === 'turnstile' && $see(substr($tk('5.5.1.2', UA), 0, -1) . 'x') === 'turnstile' && $see('1.ub.x') === 'turnstile');

// The three ways of the review: a program that solves the shapes, says "it does not load" whenever it sees the service, and throws its
// cookies away each time. Every CAPTCHA page limit is out of the way, so only the limit on short passes stops it.
write_config(ALL_ON + array('ip_budget' => 100000));
$abuse = function ($path, callable $ip, array $o = array()) {
	$s = array('claims' => 0, 'passes' => 0, 'pages' => 0, 'last' => '', 'puzzle' => array());
	for ($i = 0; $i < ($o['rounds'] ?? 60); $i++) {
		$c = new Client($ip($i)); $c->jar = $o['jar'] ?? array();
		$p = shown($c->get($path));
		if (gv_ct_is_ext($p[0]) && $s['claims'] < ($o['claims'] ?? 1e9)) { $s['claims']++; ext_post($c, $path, $p[3], '', array('X-GV-A' => 'script')); if (isset($c->jar['_gvf'])) { $s['ticket'] = $c->jar['_gvf']; } $p = shown($c->get($path)); }
		elseif (isset($s['ticket'])) { $c->jar['_gvf'] = $s['ticket']; $p = shown($c->get($path)); }
		$s['last'] = $p[0];
		if (!in_array($p[0], array('shapes', 'text'), true)) { continue; }
		$s['puzzle'][$p[0]] = true;
		if (answer_builtin($c, $path, $p[3])['status'] !== 204) { $s['last'] = 'refused'; continue; }
		$s['passes']++;
		for ($k = 0; $k < 12 && $c->get($path)['status'] === 200; $k++) { $s['pages']++; }
	}
	$s['puzzle'] = implode(',', array_keys($s['puzzle']));
	return $s;
};
$say = function ($name, array $s) { printf("      %-62s %3d claims  %3d puzzles  %4d pages  then: %s\n", $name, $s['claims'], $s['passes'], $s['pages'], $s['last']); };
$one_ip = function () { return '5.20.0.1'; };
$ways = array();
$ways['rule'] = array('/ts', array());
$ways['override on the address'] = array('/home', array(), 'chal:5.20.0.1');
$ways['override on the device'] = array('/home', array('jar' => true));
foreach ($ways as $name => $w) {
	foreach (array('claims once, its ticket copied to every new jar' => 1, 'claims every time' => 1e9) as $how => $claims) {
		flush_redis();
		$o = $w[1] + array('claims' => $claims);
		if (isset($o['jar'])) { $f = new Client('5.20.0.1'); visit($f, '/any'); $o['jar'] = array('_gv' => $f->jar['_gv']); $w[2] = 'chal:' . $f->get('/any')['row']['dev']; }
		if (isset($w[2])) { redis_cmd(array('SET', gv_key($w[2]), 'c:u', 'EX', '600')); }
		$s = $abuse($w[0], $one_ip, $o); $say("$name, $how", $s);
		ok("$name, $how: " . ($claims === 1 ? 'one pass of ten pages' : '20 passes, 200 pages, then "try again later"'), $claims === 1 ? $s['passes'] === 1 && $s['pages'] === 10 && $s['last'] !== 'later' : $s['passes'] === 20 && $s['pages'] === 200 && $s['last'] === 'later', json_encode($s));
	}
}
$c = new Client('5.20.0.1'); $r = $claim($c, '/ts');
ok('over the limit the claim says so, and the browser is asked to come back in five minutes', has_rs($r, 'CAPT_FB_LIMIT') && ($r = $c->get('/ts'))['status'] === 503 && preg_match('/^Retry-After: 300/mi', $r['head']) && $r['row']['cap'] === 'later', why($r));
ok('the service itself still opens it, also at once', visit(new Client('5.20.0.1'), '/ts') === 'turnstile > page' && (function () use ($c) { $n = gv_ct_nonce_make(SECRET, 'turnstile', UA, '5.20.0.1', 4); return ext_post($c, '/ts', $n, ext_answer($n))['status'] === 204 && $c->get('/ts')['status'] === 200; })());
flush_redis();
$s = $abuse('/later', $one_ip, array('rounds' => 5));
ok('"try again later": no puzzle and no page', $s['passes'] === 0 && $s['pages'] === 0 && $s['last'] === 'later', json_encode($s));
$s = $abuse('/ts', function ($i) { return '5.21.0.' . (1 + $i % 4); }, array('rounds' => 120)); $say('rule, four addresses of one network, claims every time', $s);
ok('four addresses of one IPv4 network: each its own 20, no more', $s['passes'] === 80 && $s['pages'] === 800, json_encode($s));
$s = $abuse('/ts', function ($i) { return '2a01:5ec0:1:2::' . dechex($i + 1); }); $say('rule, sixty addresses of one IPv6 /64, claims every time', $s);
ok('sixty addresses of one IPv6 /64 count as one', $s['passes'] === 20 && $s['pages'] === 200, json_encode($s));
$f = new Client('5.22.0.1'); visit($f, '/any');
$s = $abuse('/ts', function ($i) { return '5.22.0.' . ($i + 1); }, array('jar' => array('_gv' => $f->jar['_gv']))); $say('rule, one device on sixty addresses, claims every time', $s);
ok('one device on sixty addresses of its network: 20, by the device', $s['passes'] === 20 && $s['last'] === 'later', json_encode($s));
// Tickets collected first and solved later, or at the same moment: the count is taken when the pass is given.
write_config(ALL_ON + array('ip_budget' => 100000, 'fallback_max' => 3));
flush_redis();
$cs = array(); for ($i = 0; $i < 6; $i++) { $c = new Client('5.23.0.1'); $claim($c, '/ts'); $cs[] = array($c, shown($c->get('/ts'))); }
$got = array(); foreach ($cs as $x) { $got[] = answer_builtin($x[0], '/ts', $x[1][3])['status']; }
ok('six tickets kept from before the limit: three passes', $got === array(204, 204, 204, 409, 409, 409) && shown($cs[4][0]->get('/ts'))[0] === 'later' && (int)rget('cxp:5.23.0.1') === 3, json_encode($got));
flush_redis(); redis_cmd(array('SET', gv_key('allow:5.23.0.2'), '1', 'EX', '600')); redis_cmd(array('SET', gv_key('cxp:5.23.0.2'), '50', 'EX', '600'));
$n = gv_ct_nonce_make(SECRET, 'turnstile', UA, '5.23.0.2', 4); $r = ext_post(new Client('5.23.0.2'), '/ts', $n, '', array('X-GV-A' => 'script'));
ok('an address the owner allowed has no limit', has_rs($r, 'CAPT_FB_BROWSER'), why($r));

// Which puzzle takes the place of the service.
write_config(ALL_ON);
flush_redis();
write_type_rules($RULES + array('/e-s' => array('turnstile', 'shapes'), '/e-t' => array('turnstile', 'text')));
$c = new Client('5.24.0.1'); visit($c, '/sh'); $claim($c, '/ts');
ok('a browser that solved the shapes before gets the text instead', ($p = shown($c->get('/ts')))[0] === 'text' && $p[1] === 'turnstile');
$cf = array('captcha' => array('type' => 'shapes')); $solved = function (...$codes) { return array_map(function ($c) { return array('c' => $c[0], 'fb' => (string)substr($c, 1)); }, $codes); };
ok('with both solved, or the one that a rule names, there is none: later; a solve in place of a service is not one of them', gv_ct_instead($cf, 'puzzle', $solved('s')) === 'text' && gv_ct_instead($cf, 'puzzle', $solved('s', 't')) === '' && gv_ct_instead($cf, 'shapes', $solved('s')) === ''
	&& gv_ct_instead($cf, 'text', $solved('s')) === 'text' && gv_ct_instead($cf, 'puzzle', $solved('ubs', 'ufs', 'c')) === 'shapes' && gv_ct_instead($cf, 'later', array()) === '');
$c = new Client('5.24.0.2'); $claim($c, '/e-t');
$see2 = shown($c->get('/e-t'));
ok('a rule that names the text shows the text', $see2[0] === 'text' && $see2[1] === 'turnstile');
$c = new Client('5.24.0.3'); $claim($c, '/e-s'); $v = visit($c, '/e-s');
ok('a solve of the shapes in its place opens that rule and the ones that take either, not the one that names the text', $v === 'shapes(turnstilebs) > page' && $c->get('/ts')['status'] === 200 && shown($c->get('/e-t'))[0] === 'turnstile', $v);
foreach (array('s' => 'shapes', 't' => 'text', 'l' => 'later') as $k => $want) {
	redis_cmd(array('SET', gv_key('chal:5.24.1.1'), 'c:u:' . $k, 'EX', '600'));
	$c = new Client('5.24.1.1'); $claim($c, '/home'); $p = shown($c->get('/home'));
	ok("an override that says \"$want\" when the service is not available", $p[0] === $want, json_encode($p));
}
redis_cmd(array('SET', gv_key('chal:5.24.1.1'), 'c:u:q', 'EX', '600'));
ok('a value nobody writes is an override without a type', shown((new Client('5.24.1.1'))->get('/home'))[0] !== 'turnstile');
write_type_rules($RULES);

// A person whose network blocks the service, with the limits of a new install. Time is played: a pass is dropped after 15 minutes of reading
// and the 15-minute counter of CAPTCHA pages starts again; everything else is the real flow.
write_config(ALL_ON + array('ip_budget' => 10));
echo "      A person whose network blocks the service (one address, one hour):\n";
$person = function ($per_hour, $people = 1) {
	flush_redis();
	$cs = array(); for ($i = 0; $i < $people; $i++) { $cs[] = array(new Client('5.25.0.1', UA . ' p' . $i), 0); }
	$s = array('pages' => 0, 'puzzles' => 0, 'missed' => 0); $w = 0;
	for ($i = 0; $i < $per_hour; $i++) {
		$t = $i * 3600 / $per_hour;
		if (intdiv((int)$t, 900) > $w) { $w = intdiv((int)$t, 900); redis_cmd(array('DEL', gv_key('cpi:5.25.0.1'), gv_key('cxt:5.25.0.1'))); }
		foreach ($cs as &$x) {
			if ($t - $x[1] >= 900) { unset($x[0]->jar['_gvp']); }
			$r = $x[0]->get('/ts');
			if ($r['status'] !== 200) {
				$p = shown($r);
				if ($p[0] === 'turnstile') { ext_post($x[0], '/ts', $p[3], '', array('X-GV-A' => 'script')); $p = shown($x[0]->get('/ts')); }
				if (in_array($p[0], array('shapes', 'text'), true) && answer_builtin($x[0], '/ts', $p[3])['status'] === 204) { $s['puzzles']++; $x[1] = $t; $r = $x[0]->get('/ts'); }
			}
			$s[$r['status'] === 200 ? 'pages' : 'missed']++;
		}
		unset($x);
	}
	printf("      %3d page views an hour%s: %3d pages, %2d puzzles, %3d not shown\n", $per_hour, $people > 1 ? " each, $people people" : '', $s['pages'], $s['puzzles'], $s['missed']);
	return $s;
};
$h = array(); foreach (array(10, 30, 60, 120, 200) as $n) { $h[$n] = $person($n); }
$h3 = $person(30, 3);
ok('a real person gets in: every page up to 200 an hour, one puzzle for ten pages or 15 minutes', array_sum(array_column($h, 'missed')) === 0 && $h[30]['puzzles'] === 4 && $h[60]['puzzles'] <= 8 && $h[200]['puzzles'] === 20, json_encode($h));
ok('three people behind one address at 30 pages an hour each: nobody is refused', $h3['missed'] === 0 && $h3['puzzles'] === 12, json_encode($h3));
write_config(ALL_ON);
$c = new Client('5.5.1.2');
$claim($c, '/later');
ok('with "later" a claim gives no puzzle at all', shown($c->get('/later'))[0] === 'later');
$f = new Client('5.5.2.1');
$n = shown($f->get('/sh'))[3];
$r = answer_builtin($f, '/ts', $n);
ok('an ordinary puzzle solved for a page of the service counts as that puzzle only', $r['status'] === 204 && shown($f->get('/ts'))[0] === 'turnstile');
$n = shown((new Client('5.5.2.2'))->get('/sh'))[3];
$r = (new Client('5.5.2.2'))->send('POST', '/ts', array('X-GV' => 'Fuf.' . $n, 'X-GV-A' => builtin_answer($n), 'X-GV-P' => pow_of('Fuf.' . $n, 4)));
ok('it cannot be sent as a fallback', $r['status'] === 403 && $r['row']['cap'] === 'inv', why($r));

// ------------------------------------------------------------------
head('Temporary overrides');
flush_redis();
$c = new Client('5.6.0.1');
visit($c, '/any');
$dev = $c->get('/any')['row']['dev'];
redis_cmd(array('SET', gv_key('chal:' . $dev), 'c:g', 'EX', '600'));
$r = $c->get('/home');
ok('an override with a type asks a visitor that solved another one', shown($r)[0] === 'recaptcha' && $r['row']['ovr'] === 'captcha' && has_rs($r, 'OVR_CAPTCHA') && $r['row']['cty'] === 'recaptcha', why($r));
ok('and refuses what is not a page', $c->xhr('/home')['status'] === 403);
ok('it wins over the type of a rule', shown($c->get('/sh'))[0] === 'recaptcha');
ok('solved once, it is satisfied everywhere', visit($c, '/home') === 'recaptcha > page' && visit($c, '/sh') === 'page' && $c->xhr('/home')['status'] === 200);
$d = new Client('5.6.0.2'); visit($d, '/any'); $dd = $d->get('/any')['row']['dev'];
redis_cmd(array('SET', gv_key('chal:5.6.0.2'), 'c:a', 'EX', '600')); redis_cmd(array('SET', gv_key('chal:' . $dd), 'c:s', 'EX', '600'));
ok('the device\'s own override wins over the address\'s', shown($d->get('/home'))[0] === 'shapes');
redis_cmd(array('SET', gv_key('chal:' . $dd), 'c', 'EX', '600')); redis_cmd(array('DEL', gv_key('chal:5.6.0.2')));
ok('an override without a type accepts any solve', $d->get('/home')['status'] === 200);
ok('and leaves the type of a rule alone', shown($d->get('/ts'))[0] === 'turnstile');
write_config(array('on_shapes' => true));
$d = new Client('5.6.0.3'); redis_cmd(array('SET', gv_key('chal:5.6.0.3'), 'c:u', 'EX', '600'));
ok('a type that was switched off: the default', shown($d->get('/home'))[0] === 'classic');
write_config(ALL_ON);

// ------------------------------------------------------------------
head('An outside service as the default');
write_config(array('default' => 'turnstile', 'mode' => 'classic'));
flush_redis();
$c = new Client('5.7.0.1');
ok('a rule without a type shows it', visit($c, '/any') === 'turnstile > page' && $c->get('/any')['status'] === 200);
$d = new Client('5.7.0.2'); $d->jar['_gv'] = gv_tok_make(SECRET, '', 'p');
ok('a browser check alone does not open it, for calls either', shown($d->get('/any'))[0] === 'turnstile' && $d->xhr('/any')['status'] === 403);
$claim($d, '/any');
ok('the fallback opens the rule that asked for it', visit($d, '/any') === 'shapes(turnstilebs) > page');
write_config(array('default' => 'turnstile', 'mode' => 'strong', 'score' => 1, 'score_mode' => 'enforce'));
$d = new Client('5.7.0.3');
$r = $d->send('GET', '/home', array('Accept-Language' => ''));
ok('the score CAPTCHA uses the default type', ($r['row']['cty'] ?? '') === 'turnstile', why($r));

// ------------------------------------------------------------------
head('Never affected');
write_config(ALL_ON + array('default' => 'turnstile'));
flush_redis();
$c = new Client('5.8.0.1');
$r = $c->get('/shop/callback');
ok('an exempt path (payment callback)', $r['status'] === 200 && $r['row']['act'] === 'exempt', why($r));
$r = $c->send('POST', '/ts', array('Content-Type' => 'application/x-www-form-urlencoded'), 'order=1');
ok('a POST from a gateway', $r['status'] === 200, why($r));
redis_cmd(array('SET', gv_key('allow:5.8.0.2'), '1', 'EX', '600'));
ok('an allowed address', (new Client('5.8.0.2'))->get('/ts')['status'] === 200);
redis_cmd(array('SET', gv_key('botok:5.8.0.3'), '1', 'EX', '600'));
ok('a verified crawler', (new Client('5.8.0.3', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'))->get('/ts')['status'] === 200);
ok('a block rule stays a block, a browser check stays one', (new Client('5.8.0.4'))->get('/blk')['status'] === 403 && shown((new Client('5.8.0.4'))->get('/chk'))[0] === 'check');

head('Without GD');
$c = new Client('5.8.1.1'); $c->port = $PORT + 1;
ok('a service needs no picture', visit($c, '/ts') === 'turnstile > page');
redis_cmd(array('SET', gv_key('cxd:g'), 'down', 'EX', '300'));
ok('its fallback cannot be drawn: the browser check, no loop', visit($c, '/gg') === 'page' && in_array(visit((function () { global $PORT; $d = new Client('5.8.1.2'); $d->port = $PORT + 1; return $d; })(), '/gg'), array('check > page'), true));

head('A rollback to an older release');
write_config(ALL_ON);
flush_redis();
$c = new Client('5.9.0.1');
visit($c, '/ts'); visit($c, '/gg');
$t = gv_tok_parse($c->jar['_gv'], SECRET, 86400);
ok('the token cookie has a shape the older release reads', is_array($t) && count(explode('.', $c->jar['_gv'])) === 6);
ok('the older override reading ignores a typed value', gv_override_from(null, null, null, null, 'c:u') === 'captcha');

$PREV = rtrim((string)($opt['prev'] ?? ''), '/');
if ($PREV !== '' && is_file($PREV . '/guard/guard.php')) {
	head('The previous release itself, on what this version left behind, and back');
	// The settings the panel writes, the rules with a type, the overrides, the cookies: all as they are after a rollback. $ROOT is where start_server serves from.
	$new_root = $ROOT; $ROOT = $PREV; start_server($PORT + 2, array()); $ROOT = $new_root;
	write_config();
	file_put_contents($WORK . '/overlay.json', json_encode(array('captcha.default' => 'turnstile', 'captcha.on_turnstile' => true, 'captcha.on_shapes' => true, 'captcha.fallback_pages' => 12, 'strings.ex_sub' => 'x')));
	write_keys();
	flush_redis();
	$ov = shown((new Client('5.9.1.9'))->get('/any'));
	ok('the settings file is in force here', $ov[0] === 'turnstile', json_encode($ov));
	$c = new Client('5.9.1.1');
	$v = visit($c, '/ts') . ' | ' . visit($c, '/sh');
	ok('a customer who solved two types here', $v === 'turnstile > page | shapes > page' && isset($c->jar['_gvp']), $v);
	redis_cmd(array('SET', gv_key('chal:5.9.1.2'), 'c:u', 'EX', '600'));
	$c->port = $PORT + 2;
	// A release from 2026.12.39 on knows the types: it takes the pass with both as it is. One before that asks once with its own CAPTCHA.
	$knows = is_file($PREV . '/guard/captypes.php');
	$codes = array(); foreach (array('/page', '/ts', '/sh', '/any', '/chk') as $p) { $x = $c->get($p); $codes[$p] = $x['status'] . (strpos($x['head'], 'Set-Cookie: _gvp') !== false ? '!' : ''); }
	ok('after the rollback the customer keeps the token: ordinary pages and a browser check rule open at once', $codes['/page'] === '200' && $codes['/chk'] === '200', json_encode($codes));
	if ($knows) { ok('...every CAPTCHA rule is open too, for the types solved here: nothing is asked again', $codes === array('/page' => '200', '/ts' => '200', '/sh' => '200', '/any' => '200', '/chk' => '200'), json_encode($codes)); }
	else { ok('...a CAPTCHA rule asks once, with the CAPTCHA that release has (classic mode), and then every one of them is open: no loop, nobody locked out', $codes['/ts'] === '503' && visit($c, '/ts') === 'classic > page' && $c->get('/sh')['status'] === 200 && $c->get('/any')['status'] === 200 && $c->get('/page')['status'] === 200, json_encode($codes)); }
	$d = new Client('5.9.1.3'); $d->port = $PORT + 2;
	$r = $d->get('/ts');
	ok('a rule with a type still works there, with the CAPTCHA that release has', shown($r)[0] === 'classic' && has_rs($r, 'RULE:r-ts'), why($r));
	ok('...and a new visitor solves it and gets in: nobody is locked out', classic_solve($d, '/ts')['status'] === 204 && $d->get('/ts')['status'] === 200 && $d->get('/page')['status'] === 200);
	$e = new Client('5.9.1.2'); $e->port = $PORT + 2;
	$r = $e->get('/page');
	ok('an override with a type is ignored or a CAPTCHA there, never an error', in_array($r['status'], array(200, 403, 503), true) && in_array(shown($r)[0], array('page', 'check', 'classic'), true), why($r));
	$d->port = null; $c->port = null;
	ok('and forward again: the token of the older release opens what names no type, and a rule of one type asks for it', $d->get('/cl')['status'] !== 0 && visit($d, '/chk') === 'page' && visit($d, '/ts') === 'turnstile > page' && $d->get('/ts')['status'] === 200);
	$v = visit($c, '/ts') . ' | ' . visit($c, '/ts');
	ok($knows ? '...the customer keeps both types all the way' : '...the customer who solved one there (a new device token) solves the named type once more, and no loop', $v === ($knows ? 'page | page' : 'turnstile > page | page'), $v);
	write_config(array('mode' => 'strong'));
	$g = new Client('5.9.1.4'); $v = visit($g, '/ts'); $g->port = $PORT + 2;
	ok('with strong mode as the built-in setting the older release takes the pass as its own: nothing is asked again', $v === 'turnstile > page' && $g->get('/ts')['status'] === 200 && $g->get('/any')['status'] === 200, $v . ' ' . why($g->get('/ts')));
	write_config(ALL_ON);
	$g->port = null;
	ok('...one who solved nothing there is asked nothing', $g->get('/ts')['status'] === 200, why($g->get('/ts')));
	$log = (string)@file_get_contents($WORK . '/php-' . ($PORT + 2) . '.log') . (string)@file_get_contents($WORK . '/logs/guard-errors.log');
	ok('no PHP warning or error in the older release', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)|<b>(Warning|Fatal)/', $log), substr($log, -500));
	@unlink($WORK . '/overlay.json');
}

// ------------------------------------------------------------------
// 2026.12.43: Android's WebView sends the package name of its app as X-Requested-With on page views too. They are page views.
$APPS = array(
	'Instagram' => array('com.instagram.android', 'Mozilla/5.0 (Linux; Android 14; SM-A546E Build/UP1A.231005.007; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36 Instagram 390.0.0.28.85 Android (34/14; 450dpi; 1080x2125; samsung; SM-A546E; a54x; s5e8835; fa_IR; 700000000)'),
	'Telegram' => array('org.telegram.messenger', 'Mozilla/5.0 (Linux; Android 13; 2201117TG) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36'),
	'a plain WebView' => array('com.example.app', 'Mozilla/5.0 (Linux; Android 12; Pixel 5 Build/SP2A.220505.002; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36'),
);
$app = function ($name, $ip) use ($APPS) { $c = new Client($ip, $APPS[$name][1]); $c->app = $APPS[$name][0]; return $c; };
write_type_rules($RULES + array('/product' => array(), '/category' => array(), '/index.php' => array()));
$i = 0;
foreach (array_keys($APPS) as $name) {
	head("The browser inside an app: $name");
	flush_redis(); $i++;
	write_config(array());
	$c = $app($name, "5.11.$i.1");
	$r = $c->get('/page');
	ok('the browser check is shown, and logged as a page view', shown($r)[0] === 'check' && $r['row']['nav'] === 1 && $r['row']['aj'] === 0, why($r));
	ok('...solved, the page opens', visit($c, '/page') === 'check > page' && $c->get('/page')['row']['tok'] === 'v');
	$v = array(visit($c, '/any'), visit($c, '/any'), visit($app($name, "5.11.$i.2"), '/product/a'));
	ok('classic mode, a CAPTCHA rule without a type: the CAPTCHA, solved, the page', $v === array('classic > page', 'page', 'classic > page'), json_encode($v));
	redis_cmd(array('SET', gv_key("chal:5.11.$i.3"), 'c', 'EX', '600'));
	$v = visit($c = $app($name, "5.11.$i.3"), '/page');
	ok('...a CAPTCHA override without a type: the same', $v === 'classic > page' && $c->get('/page')['status'] === 200, $v);
	write_config(array('mode' => 'strong'));
	$v = visit($c = $app($name, "5.11.$i.4"), '/any');
	ok('strong mode: the puzzle, solved, the page', $v === 'shapes > page' && $c->get('/any')['row']['nav'] === 1, $v);
	write_config(ALL_ON);
	$v = visit($app($name, "5.11.$i.5"), '/ts') . ' | ' . visit($app($name, "5.11.$i.6"), '/sh') . ' | ' . visit($app($name, "5.11.$i.6"), '/cl');
	ok('rules that name a type: that CAPTCHA, solved, the page', $v === 'turnstile > page | shapes > page | classic > page', $v);
	redis_cmd(array('SET', gv_key("chal:5.11.$i.7"), 'c:u', 'EX', '600'));
	$v = visit($app($name, "5.11.$i.7"), '/page');
	ok('an override that names a type: the same', $v === 'turnstile > page', $v);
	foreach (array('classic' => array(), 'strong' => array('mode' => 'strong')) as $m => $cap) {
		write_config($cap, array('allowance' => array('mode' => 'on', 'buy1' => 3, 'buy2' => 2, 'buy3' => 2, 'watcher_products' => 2, 'watcher_listings' => 1, 'pool' => 5)));
		write_type_rules($RULES);
		redis_cmd(array('HSET', gv_key('alc'), '_l', '2|2'));
		$c = $app($name, "5.11.$i." . ($m === 'classic' ? 8 : 9)); $v = array();
		foreach (array('a', 'b') as $p) { $v[] = visit($c, '/product/' . $p); }
		$r = $c->get('/product/c'); $v[] = visit($c, '/product/c'); $v[] = visit($c, '/product/d');
		ok("over the reading allowance ($m mode): the CAPTCHA page, no short refusal; solved, it reads on", in_array($r['status'], array(200, 503), true) && $r['row']['hst'] === $r['status'] && has_rs($r, 'READ_ASK') && !has_rs($r, 'CAPT_NEEDED') && $v === array('check > page', 'page', ($m === 'classic' ? 'classic' : 'shapes') . ' > page', 'page'), json_encode($v) . why($r));
		write_type_rules($RULES + array('/product' => array(), '/category' => array(), '/index.php' => array()));
	}
}

// ------------------------------------------------------------------
head('Classic mode: a request that is no page view, for the full address of a product or listing page');
flush_redis(); write_config(array());
$calls = array('XMLHttpRequest' => array('X-Requested-With' => 'XMLHttpRequest'), 'xmlhttprequest' => array('X-Requested-With' => 'xmlhttprequest'), 'XMLHttpRequest, Accept: */*' => array('X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'),
	'fetch()' => array('Accept' => '*/*', 'Sec-Fetch-Mode' => 'cors'), 'fetch() inside an app' => array('X-Requested-With' => 'com.instagram.android', 'Accept' => '*/*'), 'JSON' => array('Accept' => 'application/json'));
$FULL = array('/product/a', '/category/b?page=2', '/index.php?route=product/product&product_id=5', '/index.php?route=product/category&path=7');
$REST = array('/any/ajax', '/any', '/index.php?route=product/product/review&product_id=5', '/index.php?route=common/cart/info', '/index.php?route=product/search/autocomplete&q=a');
$p = new Client('5.12.0.1'); $p->jar['_gv'] = gv_tok_make(SECRET);
$get = function (Client $c, $path, array $h, $m = 'GET') { return $c->send($m, $path, $h, '', $h['Accept'] ?? HTML); };
foreach ($calls as $name => $h) {
	$bad = array();
	foreach ($FULL as $u) { $r = $get($p, $u, $h); if ($r['status'] !== 403 || !has_rs($r, 'CAPT_NEEDED') || $r['row']['act'] !== 'challenge' || substr($r['head'] . $r['body'], -14) !== "403 Forbidden\n" || $r['row']['nav'] !== 0 || $r['row']['aj'] !== 1) { $bad[] = $u . ' ' . why($r); } }
	foreach ($REST as $u) { $r = $get($p, $u, $h); if ($r['status'] !== 200) { $bad[] = $u . ' ' . why($r); } }
	ok("under a CAPTCHA rule, $name: the short refusal; the shop's other AJAX as before", !$bad, implode("\n", $bad));
}
ok('...HEAD as well, as in strong mode', $get($p, '/product/a', array(), 'HEAD')['status'] === 403 && $get($p, '/any', array(), 'HEAD')['status'] === 200);
ok('...without any token too, and the shop\'s callbacks are never asked', $get(new Client('5.12.0.2'), '/product/a', $calls['fetch()'])['status'] === 403 && $get(new Client('5.12.0.2'), '/shop/callback', $calls['fetch()'])['status'] === 200);
$v = visit($p, '/product/a'); $bad = array();
foreach ($calls as $h) { foreach ($FULL as $u) { if ($get($p, $u, $h)['status'] !== 200) { $bad[] = $u; } } }
ok('...once the CAPTCHA is solved, all of them open', $v === 'classic > page' && !$bad, $v . json_encode($bad));
write_type_rules($RULES);
$p = new Client('5.12.0.3'); $p->jar['_gv'] = gv_tok_make(SECRET);
ok('no CAPTCHA decision: such a request opens as before', $get($p, '/product/a', $calls['fetch()'])['status'] === 200 && $get($p, '/category/b', $calls['XMLHttpRequest'])['status'] === 200);
redis_cmd(array('SET', gv_key('chal:5.12.0.3'), 'c', 'EX', '600'));
$r = $get($p, '/product/a', $calls['fetch()']);
ok('under a CAPTCHA override: the refusal, and other AJAX as before', $r['status'] === 403 && has_rs($r, 'CAPT_NEEDED') && has_rs($r, 'OVR_CAPTCHA') && $get($p, '/page', $calls['fetch()'])['status'] === 200, why($r));
write_config(array('escalate_score' => 50));
$p = new Client('5.12.0.4'); $p->jar['_gv'] = gv_tok_make(SECRET); $p->jar['_gvc'] = gv_capflag_make(SECRET, 600);
$r = $get($p, '/product/a', $calls['fetch()']); $q = $get($p, '/page', $calls['fetch()']);
ok('after an escalation: the same', $r['status'] === 403 && has_rs($r, 'CAPT_ESC') && $q['status'] === 200, why($r) . why($q));
write_config(array(), array('challenge' => array('ignored_max' => 2)));
$p = new Client('5.12.0.5'); for ($k = 0; $k < 3; $k++) { $p->get('/page'); }
$r = $get($p, '/product/a', $calls['fetch()']); $q = $get($p, '/page', $calls['fetch()']);
ok('after ignored checks: the same; another address gets the browser check it got before', $r['status'] === 403 && has_rs($r, 'CHAL_IGNORED') && $q['status'] === 503 && !has_rs($q, 'CAPT_NEEDED'), why($r) . why($q));
write_type_rules(array('/product' => array(), '/sh' => array('shapes'))); write_config(ALL_ON);
$p = new Client('5.12.0.6'); $p->jar['_gv'] = gv_tok_make(SECRET);
ok('several types with classic as the default: the same, and a named type refuses every address', $get($p, '/product/a', $calls['fetch()'])['status'] === 403 && $get($p, '/any', $calls['fetch()'])['status'] === 200 && $get($p, '/sh/x', $calls['fetch()'])['status'] === 403);
write_type_rules($RULES);
@unlink($WORK . '/overlay.json');

// ------------------------------------------------------------------
head('Redis down');
write_config(ALL_ON);
flush_redis();
$c = new Client('5.10.0.1');
visit($c, '/ts');
write_config(ALL_ON, array('redis' => array('port' => 1)));
$n0 = count(calls());
ok('a pass made before still holds', $c->get('/ts')['status'] === 200);
$bnd = shown($c->get('/gg'));
ok('a service is not used without Redis: the built-in puzzle, with the larger proof of work', $bnd[0] === 'shapes' && $bnd[1] === 'recaptcha' && $bnd[2] === 'f' && gv_strong_nonce_parse(gv_ct_fallback_parse($bnd[3])[2])[3] === GV_CAPTCHA_BOUND_BITS);
$r = $c->send('POST', '/ts', array('X-GV' => $n = gv_ct_nonce_make(SECRET, 'turnstile', UA, $c->ip, 4), 'X-GV-P' => pow_of($n, 4)), ext_answer($n));
ok('an answer that arrives now causes no call', $r['status'] === 202 && count(calls()) === $n0, why($r));
ok('"later" says later', shown((new Client('5.10.0.2'))->get('/later'))[0] === 'later');
$r = answer_builtin($c, '/gg', $bnd[3]);
ok('the puzzle solved without Redis opens its rule, and the type solved before stays', $r['status'] === 204 && $c->get('/gg')['status'] === 200 && $c->get('/ts')['status'] === 200, why($r));

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS ? 1 : 0);
