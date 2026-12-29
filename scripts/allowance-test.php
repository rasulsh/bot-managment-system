<?php
// The reading allowance (guard/allowance.php, 2026.12.42) through the real request flow: PHP's built-in server + scripts/dev-router.php and a
// private Redis. Run through allowance-test.sh. What the panel's job publishes is written here by hand (gv:alc); scripts/allowance-selftest.php
// has the job, the scenarios and the numbers. The last part sends one list of requests to the previous release and to this one with "off" and
// "preview": answers, log rows, Redis commands and keys must be the same.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opt = getopt('', array('root:', 'redis-port:', 'http-port:', 'work:', 'prev:'));
$ROOT = rtrim((string)($opt['root'] ?? dirname(__DIR__)), '/');
$RPORT = (int)($opt['redis-port'] ?? 6441);
$PORT = (int)($opt['http-port'] ?? 8171);
$WORK = rtrim((string)($opt['work'] ?? sys_get_temp_dir() . '/gv-allow'), '/');

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require $ROOT . '/guard/guard.php';
require $ROOT . '/guard/allowance.php';
require $ROOT . '/guard/strong.php';
require $ROOT . '/guard/shapes.php';
require __DIR__ . '/geo-fixture.php';
require __DIR__ . '/lib-flowtest.php';

const SECRET = 'allowance-test-secret';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
const HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
foreach (array('', '/logs', '/geo') as $d) { @mkdir($WORK . $d, 0777, true); }
// 5.200.0.0/16 and 5.201.0.0/16: home; 5.120.0.0/16: mobile. Any other address: no network known.
file_put_contents($WORK . '/geo/' . basename(gv_geo_file(GV_GEO_ASN)), gf_pack(2, array(array_merge(gf_cidr4('5.120.0.0/16'), array(44244)), array_merge(gf_cidr4('5.200.0.0/15'), array(58224))), array()));

function config($mode, array $over = array(), array $allow = array()) {
	global $WORK, $RPORT;
	$c = array_replace_recursive(array('secret' => SECRET, 'redis' => array('host' => '127.0.0.1', 'port' => $RPORT, 'timeout' => 0.5), 'log_dir' => $WORK . '/logs', 'holdout_pct' => 0, 'capture_outcomes' => false,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true), 'cdn_ranges' => array('127.0.0.1/32'), 'challenge' => array('pow_bits' => 8, 'bind_ip' => true),
		'limits' => array('window' => 3600, 'device' => 100000, 'ip_ua' => 100000, 'ip' => 100000, 'device_hour' => 100000, 'device_day' => 100000, 'mint' => 100000, 'preview' => 20, 'bot' => 600, 'bot_unverified' => 300),
		'known_bots' => array('googlebot', 'torob'), 'preview_bots' => array('telegrambot'), 'exempt_paths' => array('/exempt-me', '/callback', '/api'), 'exempt_params' => array('route' => array('payment/')),
		'captcha' => array('level' => 3, 'pow_bits' => 8, 'ip_budget' => 1000)), $over);
	if ($mode !== null) { $c['allowance'] = $allow + array('mode' => $mode, 'buy1' => 6, 'buy2' => 5, 'buy3' => 4, 'watcher_products' => 2, 'watcher_listings' => 1, 'pool' => 2); }
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn " . var_export($c, true) . ";\n");
}
$FAILS = 0; $COUNT = 0;
function ok($name, $cond, $detail = '') { global $FAILS, $COUNT; $COUNT++; if (!$cond) { $FAILS++; } echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n"; }
$TL = 'p';                                     // the level of the token the requests carry
$AGO = 0;                                      // and how many seconds ago it was issued
function rows() {
	global $WORK; $out = array();
	foreach (glob($WORK . '/logs/*.jsonl') as $f) { foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) { $r = json_decode($l, true); if (is_array($r) && ($r['o'] ?? 0) !== 1) { $out[] = $r; } } unlink($f); }
	return $out;
}
// One request with the token of a device. $x: more headers. Returns status, headers (name => value), body, row.
function ask($method, $path, $ip, $dev, array $x = array(), $port = null, $ua = UA) {
	global $PORT, $TL, $AGO;
	$h = $x + array('User-Agent' => $ua, 'Accept' => HTML, 'Accept-Language' => 'fa-IR,fa;q=0.9', 'X-Forwarded-For' => $ip);
	if ($dev !== '') { $p = $dev . '.' . (time() - $AGO) . ($TL === 'c' ? '.c' : ''); $h['Cookie'] = '_gv=' . $p . '.' . hash_hmac('sha256', $p, SECRET); }
	rows();
	list($s, $hd, $b) = http($port ?: $PORT, $method, $path, $h);
	$r = rows(); $o = array(); foreach ($hd as $p) { $o[$p[0]] = isset($o[$p[0]]) ? $o[$p[0]] . "\n" . $p[1] : $p[1]; }
	return array('status' => $s, 'headers' => $o, 'body' => $b, 'row' => $r ? end($r) : array());
}
function page($path, $ip, $dev, $port = null) { return ask('GET', $path, $ip, $dev, array(), $port); }
function ajax($path, $ip, $dev) { return ask('GET', $path, $ip, $dev, array('X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*')); }
function has(array $r, $code) { return in_array($code, $r['row']['rs'] ?? array(), true); }
function dev($name) { return substr(md5($name), 0, 24); }
// Solves the CAPTCHA of an answer. The device of the new token.
function solve(array $r, $path, $ip, $dev) {
	if (!preg_match('/\b\d{10}\.[0-9a-f]{16}\.\d+\.\d+\.[0-9a-f]{16}\.[0-9a-f]{64}\b/', $r['body'], $m)) { return ''; }
	for ($i = 0; $i < 100000; $i++) { $a = sprintf('%05d', $i); if (gv_captcha_answer_ok($m[0], SECRET, $a)) { break; } }
	$bits = (int)explode('.', $m[0])[2];
	for ($c = 0; !gv_pow_ok($m[0], (string)$c, $bits); $c++) { }
	$s = ask('POST', $path, $ip, $dev, array('X-GV' => $m[0], 'X-GV-A' => $a, 'X-GV-P' => (string)$c, 'X-GV-S' => 'w0.h0.m0.l0.c0.p0.g0.s0.n0.t4200.i1'));
	return $s['status'] === 204 && preg_match('/_gv=([0-9a-f]{24})\./', $s['headers']['set-cookie'] ?? '', $m) ? $m[1] : '';
}
function publish(array $h) { redis_cmd(array('DEL', gv_key('alc'))); $c = array('HSET', gv_key('alc')); foreach ($h as $k => $v) { $c[] = (string)$k; $c[] = $v; } redis_cmd($c); }
function fresh(array $h = array()) { redis_cmd(array('FLUSHALL')); publish($h + array('_l' => '5|3', 'a44244' => 'm')); }
function item($n) { return '/product/item-' . $n; }
// Opens products until something else than the page comes: array(how many it got, the answer).
function read_on($from, $ip, $dev, $max = 60) { for ($n = 0; $n < $max; $n++) { $r = page(item($from + $n), $ip, $dev); if ($r['status'] !== 200) { return array($n, $r); } } return array($n, $r); }

file_put_contents($WORK . '/rules.json', '{"rules":[]}');
start_server($PORT, array());

// ------------------------------------------------------------------ asked, solved, stopped
config('on'); fresh();
$ip = '5.200.1.9'; $d = dev('a');
list($n, $r) = read_on(100, $ip, $d);
ok('five free product pages, then a CAPTCHA', $n === 5 && $r['status'] === 503 && has($r, 'READ_ASK') && ($r['row']['cap'] ?? '') === 'show', $n . ' ' . $r['status'] . ' ' . json_encode($r['row']['rs'] ?? null));
ok('a page that is already open is still free, also with an advertising parameter', page(item(100), $ip, $d)['status'] === 200 && page(item(101) . '?utm_source=x', $ip, $d)['status'] === 200);
ok('listings have their own number', page('/category/a', $ip, $d)['status'] === 200 && page('/category/b', $ip, $d)['status'] === 200 && page('/category/a?page=2', $ip, $d)['status'] === 200 && page('/category/c', $ip, $d)['status'] === 503);
ok('the requests of a page, a HEAD and other pages never count and are never asked', (function () use ($ip, $d) { foreach (array('product/product/review', 'product/question/question_list', 'common/cart/info', 'product/search/autocomplete') as $i => $q) { if (ajax('/index.php?route=' . $q . '&product_id=' . $i, $ip, $d)['status'] !== 200) { return false; } } return ask('HEAD', item(710), $ip, $d)['status'] === 200 && page('/', $ip, $d)['status'] === 200 && page('/index.php?route=checkout/cart', $ip, $d)['status'] === 200; })()
	&& redis_cmd(array('SCARD', gv_al_key('p', $d, time()))) === 5);
$got = array();
for ($k = 0; $k < 3; $k++) { $d2 = solve($r, item(100 + 900), $ip, $d); if ($k === 0) { ok('the solve keeps the device', $d2 === $d, $d2); } $TL = 'c'; list($n, $r) = read_on(200 + 20 * $k, $ip, $d); $got[] = $n; }          // from here on with the CAPTCHA-level token, as a browser
$TL = 'p';
ok('the solves buy 6, 5 and 4 more', $got === array(6, 5, 4), json_encode($got));
ok('then the stop: 429 with Retry-After until midnight', $r['status'] === 429 && has($r, 'READ_STOP') && abs((int)($r['headers']['retry-after'] ?? 0) - (strtotime('tomorrow') - time())) <= 3 && ($r['headers']['cache-control'] ?? '') === 'no-store', $r['status'] . ' ' . json_encode($r['headers']));
ok('...a polite Persian page, right to left, that is not for search engines', strpos($r['body'], 'صفحه‌های امروز شما تمام شد') !== false && strpos($r['body'], 'lang="fa" dir="rtl"') !== false && ($r['headers']['x-robots-tag'] ?? '') === 'noindex');
for ($n = 0; $n < 40 && ($x = page('/category/z?page=' . (2 + $n), $ip, $d))['status'] === 200; $n++) { }
ok('listings have the same packages: 3 free ones and 15, then their own stop', $n === 15 && $x['status'] === 429 && has($x, 'READ_STOP'), $n . ' ' . $x['status']);
$open = array('/', '/index.php?route=checkout/cart', '/index.php?route=checkout/checkout', '/index.php?route=account/login', '/index.php?route=payment/x/callback', '/callback/bank', '/api/products');
ok('home, basket, checkout, account, payment and the APIs stay open', !array_filter($open, function ($p) use ($ip, $d) { return page($p, $ip, $d)['status'] !== 200; }));
ok('...as do the AJAX requests and a payment callback by POST', ajax('/index.php?route=product/product/review&product_id=1', $ip, $d)['status'] === 200 && ask('POST', '/index.php?route=payment/x/callback', '185.1.1.1', '', array('User-Agent' => 'bank'))['status'] === 200);
ok('...and a page it has open can be loaded again', page(item(200), $ip, $d)['status'] === 200);
config('on', array('strings' => array('al_contact' => 'تلفن <b>۰۲۱</b>')));
$r = page(item(999), $ip, $d);
ok('the contact text of the settings is shown, as text', strpos($r['body'], '<p>تلفن &lt;b&gt;۰۲۱&lt;/b&gt;</p>') !== false);
config('on');

// ------------------------------------------------------------------ the headers do not decide
$ways = array('Accept: */* and Sec-Fetch-Mode: cors' => array('Accept' => '*/*', 'Sec-Fetch-Mode' => 'cors'), 'only X-Requested-With' => array('X-Requested-With' => 'XMLHttpRequest'), 'Accept: application/json' => array('Accept' => 'application/json'));
$k = 30;
foreach ($ways as $name => $h) {
	$k++; $ip2 = "5.200.$k.9"; $d2 = dev($name); $c = array(); $x = null;
	for ($i = 0; $i < 30; $i++) { $q = ask('GET', item($i), $ip2, $d2, $h); $c[] = $q['status']; $x = $x ?? ($q['status'] === 200 ? null : $q); }
	for ($i = 0; $i < 10; $i++) { $l[$i] = ask('GET', '/category/' . $i, $ip2, $d2, $h)['status']; }
	$v = page(item(50), $ip2, $d2);
	ok("$name: five products and three listings, then a short refusal; the next page view shows the CAPTCHA", array_count_values($c) == array(200 => 5, 403 => 25) && array_count_values($l) == array(200 => 3, 403 => 7) && $x['body'] === "403 Forbidden\n" && has($x, 'READ_ASK') && has($x, 'CAPT_NEEDED') && $x['row']['act'] === 'challenge'
		&& $v['status'] === 503 && ($v['row']['cap'] ?? '') === 'show', json_encode(array(array_count_values($c), array_count_values($l), $v['status'])));
}
$x = ask('GET', item(888), $ip, $d, array('Accept' => '*/*'));
ok('after the stop: 429 for a fetch() as well, one line, until midnight', $x['status'] === 429 && has($x, 'READ_STOP') && $x['body'] === "429 Too Many Requests\n" && (int)($x['headers']['retry-after'] ?? 0) === max(1, (int)$x['headers']['retry-after']) && abs((int)$x['headers']['retry-after'] - (strtotime('tomorrow') - time())) <= 3, $x['status'] . ' ' . $x['body']);
redis_cmd(array('HSET', gv_key('alc'), dev('wf'), 'w')); $c = array(); for ($i = 0; $i < 20; $i++) { $c[] = ask('GET', item($i), '5.200.40.9', dev('wf'), array('Accept' => '*/*'))['status']; }
ok('a price watcher with fetch(): its two pages, then 429', array_count_values($c) == array(200 => 2, 429 => 18), json_encode(array_count_values($c)));
config('on', array('challenge' => array('trust_headers' => true))); $c = array(); for ($i = 0; $i < 9; $i++) { $c[] = ask('GET', item($i), '5.200.41.9', dev('trust'), array('Accept' => '*/*'))['status']; } config('on');
ok('...also with challenge.trust_headers', array_count_values($c) == array(200 => 5, 403 => 4), json_encode($c));

// ------------------------------------------------------------------ the method does not decide either
$k = 60; $all = array('POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'PROPFIND');
foreach ($all as $m) {
	$k++; $ip2 = "5.200.$k.9"; $d2 = dev("m $m"); $c = array(); $l = array(); $n = array(); $x = null;
	for ($i = 0; $i < 9; $i++) { $q = ask($m, $i % 2 ? item($i) : "/index.php?route=product/product&product_id=$i", $ip2, $d2); $c[] = $q['status']; if ($q['status'] !== 200) { $x = $q; } }
	for ($i = 0; $i < 5; $i++) { $l[] = ask($m, '/category/' . $i, $ip2, $d2)['status']; }
	for ($i = 0; $i < 4; $i++) { $b = ask($m, $i % 2 ? item($i) : "/category/$i", "5.200.$k.7", ''); $n[] = $b['status'] . ' ' . $b['body']; }
	$v = page(item(50), $ip2, $d2);
	ok("$m to a product or listing address counts like a GET and is refused in short over the allowance, and at once without a token", array_count_values($c) == array(200 => 5, 403 => 4) && array_count_values($l) == array(200 => 3, 403 => 2) && $x['body'] === "403 Forbidden\n" && has($x, 'READ_ASK') && has($x, 'CAPT_NEEDED')
		&& array_unique($n) === array("403 403 Forbidden\n") && has($b, 'CAPT_NEEDED') && !has($b, 'READ_ASK') && ($b['row']['cap'] ?? '') === '' && $v['status'] === 503, json_encode(array($c, $l, $n, $b['row']['rs'], $v['status'])));
}
$p = ask('POST', item(0), '5.200.61.8', '', array('Cookie' => '_gv=' . dev('x') . '.' . time() . '.' . str_repeat('a', 64)));
ok('...also with a token that is not signed', $p['status'] === 403 && has($p, 'CAPT_NEEDED'));
$x = ask('POST', item(888), $ip, $d);
ok('after the stop a POST gets the 429 in one line', $x['status'] === 429 && has($x, 'READ_STOP') && $x['body'] === "429 Too Many Requests\n");
ok('a page that is open stays free for a POST, and /index.php/product/x is /product/x', ask('POST', item(200), $ip, $d)['status'] === 200 && ask('POST', '/index.php' . item(200), $ip, $d)['status'] === 200 && ask('POST', '/index.php' . item(887), $ip, $d)['status'] === 429 && page('/index.php' . item(887), $ip, $d)['status'] === 429);
$same = array('/index.php?route=payment/x/callback&product_id=5', '/callback/product/5', '/index.php/pay/callback', '/index.php/pay/callback?product=5', '/pay/callback/product/5', '/index.php?route=checkout/cart/add', '/index.php?route=product/product/review&product_id=5', '/index.php?route=product/product/write&product_id=5',
	'/index.php?route=product/question/question_list&product_id=5', '/index.php?route=account/login', '/index.php?route=api/order', '/api/products', '/', '/anything');
$bad = array(); foreach ($same as $u) { foreach ($all as $m) { foreach (array('', dev('any'), $d) as $who) { $q = ask($m, $u, $ip, $who); if ($q['status'] !== 200) { $bad[] = "$m $u {$q['status']}"; } } } }
ok('every other address stays as it is for every method, with a token, without one and after the stop: payment callbacks (also with a product in the address), basket, reviews, questions, login, the APIs', $bad === array(), json_encode($bad));
ok('HEAD is as before: it needs a token and never counts', ask('HEAD', item(886), $ip, $d)['status'] === 200 && ask('HEAD', item(886), $ip, '')['status'] === 503);
ok('Torob and a confirmed customer: as before', ask('POST', item(1), '5.200.7.9', '', array(), null, 'Torob/1.0 (+https://torob.com)')['status'] === 200 && redis_cmd(array('HSET', gv_key('alc'), dev('cu'), 'x')) >= 0 && !array_filter(range(0, 12), function ($i) { return ask('POST', item($i), '5.200.59.9', dev('cu'))['status'] !== 200; }));
config('on', array('enforce' => array('challenge' => false)));
ok('with the browser check switched off nobody needs a token, as for a GET', ask('POST', item(1), '185.1.1.1', '')['status'] === 200 && page(item(1), '185.1.1.1', '')['status'] === 200);
config('on');

// ------------------------------------------------------------------ one client is
$r = page(item(3000), $ip, dev('new cookie'));
ok('new cookies on the same address: stopped as before', $r['status'] === 429 && has($r, 'READ_STOP'), (string)$r['status']);
ok('another browser on that address: its own allowance', ask('GET', item(3000), $ip, dev('other'), array(), null, str_replace('143', '142', UA))['status'] === 200);
fresh(array(gv_al_browser('5.200.2.9', UA) => 's'));
read_on(100, '5.200.2.9', dev('p1'));
ok('an address with people whose visits overlap: only the device counts', page(item(300), '5.200.2.9', dev('p1'))['status'] === 503 && page(item(300), '5.200.2.9', dev('p2'))['status'] === 200);
// The pool of the new devices there: twice the free part here.
$ip = '5.200.50.9'; $s = array(gv_al_browser($ip, UA) => 's'); fresh($s); $c = array(); $first = null;
for ($i = 0; $i < 70; $i++) { $q = page(item(1000 + $i), $ip, dev('n' . intdiv($i, 4))); $c[] = $q['status']; $first = $first ?? ($q['status'] === 200 ? null : $i); }
ok('a new cookie every 4 pages, no solve: 10 of 70 pages, twice the free part', array_count_values($c) == array(200 => 10, 503 => 60) && $first === 10, json_encode(array_count_values($c)));
$late = page(item(2000), $ip, dev('late'));
$none = page(item(2001), $ip, '');
ok('then a new device is asked at its first page, with or without a token, and is never stopped', $late['status'] === 503 && has($late, 'READ_ASK') && $none['status'] === 503 && has($none, 'READ_ASK') && ask('GET', item(2002), $ip, dev('late2'), array('Accept' => '*/*'))['status'] === 403);
solve($late, item(2000), $ip, dev('late')); $TL = 'c'; list($n, $r) = read_on(2100, $ip, dev('late')); $TL = 'p';
ok('...and its solve buys the first package, all of it', $n === 6 && $r['status'] === 503, "$n {$r['status']}");
$q = page(item(2200), $ip, dev('n1')); solve($q, item(2200), $ip, dev('n1')); $TL = 'c'; list($n, $r) = read_on(2200, $ip, dev('n1')); $TL = 'p';
ok('...also for one that had read four pages when the pool ended', $n === 6, "$n {$r['status']}");
ok('listings have a pool of their own', page('/category/a', $ip, dev('late3'))['status'] === 200);
$AGO = 172800; list($n, $r) = read_on(3000, $ip, dev('old'));
ok('a device known from an earlier day keeps its own free part', $n === 5 && $r['status'] === 503, (string)$n);
solve($r, item(3005), $ip, dev('old')); $AGO = 0; $TL = 'c'; list($n, $r) = read_on(3005, $ip, dev('old')); $TL = 'p';
ok('...also after a solve, when its token is of today: the packages come on top', $n === 6 && redis_cmd(array('GET', gv_al_key('fl', dev('old'), time()))) === 'k' && page('/category/x1', $ip, dev('old'))['status'] === 200, "$n {$r['status']}");
$p = dev('fake') . '.' . (time() - 172800); $real = gv_tok_make(SECRET, '', 'p', dev('fake'));
$forged = $p . '.' . substr($real, -64);
ok('an older date cannot be written into a token: the signature covers it', ask('GET', item(3200), $ip, '', array('Cookie' => '_gv=' . $forged))['status'] === 503 && ask('GET', item(3201), $ip, '', array('Cookie' => '_gv=' . $forged . '; _gv=' . $real))['status'] === 503);
read_on(100, '5.120.2.9', dev('m1'));
ok('a mobile network: the same', page(item(300), '5.120.2.9', dev('m1'))['status'] === 503 && page(item(300), '5.120.2.9', dev('m2'))['status'] === 200);

// ------------------------------------------------------------------ the price watcher, who is exempt
fresh(array(dev('w') => 'w', dev('c') => 'x', gv_al_browser('5.200.4.9', UA) => 'x'));
list($n, $r) = read_on(100, '5.200.3.9', dev('w'));
ok('a price watcher gets two products, then the stop at once', $n === 2 && $r['status'] === 429 && has($r, 'READ_WATCH'), $n . ' ' . $r['status']);
ok('a confirmed customer reads on, by device and by address', read_on(100, '5.200.5.9', dev('c'), 20)[0] === 20 && read_on(100, '5.200.4.9', dev('new'), 20)[0] === 20);
redis_cmd(array('SET', gv_key('allow:' . dev('al')), '1', 'EX', '600'));
ok('an allow override reads on', read_on(100, '5.200.6.9', dev('al'), 20)[0] === 20);
$r = null; for ($i = 0; $i < 12; $i++) { $r = ask('GET', item($i), '5.200.7.9', '', array(), null, 'Torob/1.0 (+https://torob.com)'); if ($r['status'] !== 200) { break; } }
ok('Torob reads on, without a token', $i === 12 && $r['status'] === 200, $i . ' ' . $r['status']);
ok('...and no page of its is written down', (array)redis_cmd(array('KEYS', gv_key('alp') . '*' . gv_al_browser('5.200.7.9', 'Torob/1.0 (+https://torob.com)'))) === array());
redis_cmd(array('SET', gv_key('deny:' . dev('w')), '1', 'EX', '600'));
ok('a block of the owner stays above it', page(item(100), '5.200.3.9', dev('w'))['status'] === 403);

// ------------------------------------------------------------------ nothing measured, Redis down
fresh(array('_l' => '0|0'));
ok('no free part measured: nobody is asked and nothing is written down', read_on(100, '5.200.8.9', dev('z'), 20)[0] === 20 && redis_cmd(array('KEYS', gv_key('alp') . '*')) === array());
redis_cmd(array('DEL', gv_key('alc')));
ok('nothing published: the same', read_on(200, '5.200.8.9', dev('z'), 20)[0] === 20);
config('on', array('redis' => array('port' => 1, 'timeout' => 0.1, 'breaker_ttl' => 1)));
ok('Redis down: everybody gets through', read_on(300, '5.200.8.9', dev('z'), 20)[0] === 20);

foreach (glob($WORK . '/logs/.redis*') as $f) { unlink($f); }              // the breaker of the lost Redis

// ------------------------------------------------------------------ captcha.device_budget is no way around it
config('on', array('captcha' => array('device_budget' => true), 'limits' => array('device_hour' => 4)), array('buy1' => 100)); fresh(array('_l' => '500|500'));
$ip = '5.200.9.9'; $d = dev('b'); $got = array();
for ($k = 0; $k < 4; $k++) { list($n, $r) = read_on(100 + 50 * $k, $ip, $d); $got[] = $n; if ($r['status'] !== 503) { break; } solve($r, item(1), $ip, $d); $TL = 'c'; }
$TL = 'p';
ok('over the hourly limit a solve lifts it by one more hour\'s worth, three times, then the limit holds', count($got) === 4 && max($got) <= 4 && $r['status'] === 429 && has($r, 'DEV_HOUR') && !has($r, 'READ_STOP'), json_encode($got) . ' ' . $r['status'] . ' ' . json_encode($r['row']['rs']));
ok('a page the limit refused is not counted as read', redis_cmd(array('SISMEMBER', gv_al_key('p', $d, time()), (string)gv_al_page(item(100 + 50 * 3 + end($got)), array(), gv_cfg_defaults(array()))[1])) === 0);

// ------------------------------------------------------------------ the strong CAPTCHA mode: a pass is no way around it either
config('on', array('captcha' => array('mode' => 'strong', 'type' => 'shapes', 'pass_pages' => 100, 'group_solves' => 0))); fresh();
$ip = '5.200.13.9'; $d = dev('strong');
$with = function ($n, $method = 'GET', array $x = array()) use ($ip, $d) { return ask($method, item($n), $ip, '', $x + array('Cookie' => '_gv=' . gv_pass_make(SECRET, $d, UA, $ip))); };
for ($n = 0; $n < 20 && ($r = $with(100 + $n))['status'] === 200; $n++) { }
preg_match("/var N = '(S\\.[st]\\.[0-9a-f.]+)'/", $r['body'], $m); $p = gv_strong_nonce_parse($m[1] ?? ''); $a = array();
if ($p !== false) { $l = gv_shapes_layout(SECRET, $p[2], (int)$p[5]); foreach ($l['targets'] as $t) { $c = gv_shapes_center($l, $t); $a[] = (int)round($c[0]) . ',' . (int)round($c[1]); } }
$a = implode(';', $a); $bits = $p === false ? 0 : $p[3]; $sub = $bits >= GV_CAPTCHA_BOUND_BITS ? $m[1] . ':' . $a : ($m[1] ?? '');
for ($c = 0; $bits && !gv_pow_ok($sub, (string)$c, $bits); $c++) { }
$s = $with(900, 'POST', array('X-GV' => $m[1] ?? '', 'X-GV-A' => $a, 'X-GV-P' => (string)$c, 'X-GV-S' => 'w0.h0.m0.l0.c0.p0.g0.s0.n0.t4200.i1.e0.k0.f600'));
for ($k = 0; $k < 20 && ($x = $with(200 + $k))['status'] === 200; $k++) { }
ok('strong mode: a valid pass is asked after five pages all the same, and the solve buys six', $n === 5 && has($r, 'READ_ASK') && $s['status'] === 204 && strpos($s['headers']['set-cookie'] ?? '', $d) !== false && $k === 6 && $x['status'] === 503, "$n {$s['status']} $k {$x['status']}");

// ------------------------------------------------------------------ many tabs at once
config('on', array('captcha' => array('ip_budget' => 3))); fresh();
read_on(100, '5.200.10.9', dev('tabs')); $c = array(); for ($i = 0; $i < 6; $i++) { $r = page(item(400 + $i), '5.200.10.9', dev('tabs')); $c[] = $r['status']; }
ok('more tabs than CAPTCHAs an address may see: a page that says so, how long it takes, and what to do', array_count_values($c) == array(503 => 2, 429 => 4) && strpos($r['body'], 'لطفاً کمی صبر کنید') !== false && (int)($r['headers']['retry-after'] ?? 0) > 890 && (int)$r['headers']['retry-after'] <= 900 && strpos($r['body'], '۱۵ دقیقه') !== false, json_encode($c) . ($r['headers']['retry-after'] ?? ''));

// ------------------------------------------------------------------ the real case, as it was
config('on', array('limits' => array('device_hour' => 400, 'device_day' => 1500)), array('buy1' => 60)); fresh(array('_l' => '51|21'));
$ip = '5.200.11.9'; $d = dev('real'); $bad = 0; $n = 0;
$hit = function ($r) use (&$bad, &$n) { $n++; if ($r['status'] !== 200) { $bad++; } };
$hit(page('/', $ip, $d)); for ($i = 0; $i < 9; $i++) { $hit(page(item(500 + $i), $ip, $d)); } for ($i = 1; $i < 5; $i++) { $hit(page(item(500 + $i), $ip, $d)); }
$hit(page('/category/figures', $ip, $d)); for ($i = 0; $i < 20; $i++) { $hit(page(item(600 + $i), $ip, $d)); } for ($i = 0; $i < 65; $i++) { $hit(ajax('/index.php?route=common/cart/info', $ip, $d)); }
ok('the real case (35 page views, 65 AJAX requests at once): 100 requests, none refused', $n === 100 && $bad === 0 && redis_cmd(array('SCARD', gv_al_key('p', $d, time()))) === 29, "$n $bad");

// ------------------------------------------------------------------ what a request costs
function probe($path, $ip, $dev) {
	global $ROOT, $WORK;
	$in = json_encode(array('config' => $WORK . '/config.php', 'server' => array('REQUEST_URI' => $path, 'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => UA, 'HTTP_ACCEPT' => HTML, 'HTTP_ACCEPT_LANGUAGE' => 'fa'), 'cookie' => array('_gv' => gv_tok_make(SECRET, '', 'p', $dev))));
	$p = proc_open(array(PHP_BINARY, $ROOT . '/scripts/request-probe.php'), array(array('pipe', 'r'), array('pipe', 'w'), array('file', '/dev/null', 'w')), $io, $ROOT, array_merge(getenv(), array('GV_GEO_DIR' => $WORK . '/geo', 'GV_OVERLAY' => $WORK . '/overlay.json', 'GV_RULES' => $WORK . '/rules.json')));
	fwrite($io[0], $in); fclose($io[0]); $r = json_decode((string)stream_get_contents($io[1]), true); proc_close($p);
	return $r;
}
$rt = array(); $ms = array();
foreach (array('off', 'preview', 'on') as $m) { config($m); fresh(array('_l' => '1000|1000')); for ($i = 0; $i < 7; $i++) { $r = probe(item($i), '5.200.12.9', dev('rt')); $rt[$m] = $r['rt'] ?? -1; $ms[$m][] = $r['ms'] ?? 0; } sort($ms[$m]); }
ok('no more Redis round trips for a product page than with the setting off', $rt['on'] === $rt['off'] && $rt['preview'] === $rt['off'] && $rt['off'] > 0, json_encode($rt));
printf("      round trips of a product page: off %d, preview %d, on %d; the guard's time in a fresh process without a code cache: %.1f, %.1f, %.1f ms\n", $rt['off'], $rt['preview'], $rt['on'], $ms['off'][3], $ms['preview'][3], $ms['on'][3]);

// ------------------------------------------------------------------ Off and Preview are the previous release
$PREV = rtrim((string)($opt['prev'] ?? ''), '/');
function norm($s) { return preg_replace(array('/\b\d{10}\.[0-9a-f]{16}\.[0-9.]+(\.[0-9a-f]{16})?\.[0-9a-f]{64}\b/', '/[A-Za-z0-9+\/]{200,}=*/', '/expires=[^;]+/', '/Max-Age=\d+/', '/\b[0-9a-f]{24}\.\d{10}(\.[a-z])?\.[0-9a-f]{64}\b/'), array('<N>', '<IMG>', 'expires', 'age', '<T>'), $s); }
function play($port) {
	$out = array(); redis_cmd(array('FLUSHALL')); publish(array('_l' => '2|2', dev('w') => 'w'));       // what a job of the "on" time left behind
	$list = array();
	for ($i = 0; $i < 8; $i++) { $list[] = array('GET', item($i), '5.200.20.9', dev('q'), array()); }
	for ($i = 0; $i < 4; $i++) { $list[] = array('GET', '/category/' . $i, '5.200.20.9', dev('w'), array()); }
	$xhr = array('X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*');
	array_push($list, array('GET', item(1), '5.200.20.9', '', array()), array('GET', item(1), '5.200.20.9', dev('q'), $xhr), array('POST', '/index.php?route=payment/x/callback', '185.1.1.1', '', array('User-Agent' => 'bank')), array('GET', '/callback/x', '185.1.1.1', '', array()),
		array('GET', '/api/products', '185.1.1.1', '', array('User-Agent' => 'curl/8')), array('GET', item(1), '5.200.21.9', '', array('User-Agent' => 'Torob/1.0')), array('GET', '/', '5.200.20.9', dev('q'), array()), array('POST', '/index.php?route=checkout/cart/add', '5.200.20.9', dev('q'), $xhr));
	foreach (array('POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'PROPFIND', 'HEAD') as $m) { foreach (array('', dev('q')) as $who) { $list[] = array($m, item(2), '5.200.20.9', $who, array()); } }
	array_push($list, array('POST', '/index.php/pay/callback?product=5', '185.1.1.1', '', array()), array('GET', '/index.php' . item(3), '5.200.20.9', dev('q'), array()));
	for ($i = 20; $i < 32; $i++) { $list[] = array('GET', item($i), '5.200.20.9', dev('q'), array()); }                     // over the hourly limit of 15: a CAPTCHA
	foreach ($list as $k => $q) {
		redis_cmd(array('CONFIG', 'RESETSTAT'));
		$r = ask($q[0], $q[1], $q[2], $q[3], $q[4], $port);
		preg_match_all('/^cmdstat_([a-z|_]+):calls=(\d+)/m', (string)redis_cmd(array('INFO', 'commandstats')), $m);
		unset($r['headers']['date'], $r['headers']['x-powered-by'], $r['row']['ts'], $r['row']['rid'], $r['row']['ms'], $r['headers']['content-length']);
		$keys = array(); foreach ((array)redis_cmd(array('KEYS', '*')) as $key) { $keys[] = preg_replace('/(nonce|ca):[0-9a-f]+/', '$1', $key); } sort($keys);
		$out[$k . ' ' . $q[0] . ' ' . $q[1]] = array($r['status'], norm(json_encode($r['headers'])), md5(norm($r['body'])), $r['row'], array_combine($m[1], $m[2]), $keys);
	}
	return $out;
}
$dev_budget = array('captcha' => array('device_budget' => true), 'limits' => array('device_hour' => 15));
config('off', $dev_budget); $off = play($PORT); config('preview', $dev_budget); $pre = play($PORT); config(null, $dev_budget); $none = play($PORT);
ok('Off, Preview and no setting at all: the same answers, log rows, Redis commands and keys', $off === $pre && $off === $none && count($off) === 48);
ok('...and the list does reach the CAPTCHA of the hourly limit', in_array(503, array_column($off, 0), true));
if ($PREV !== '' && is_file($PREV . '/guard/guard.php')) {
	$new = $ROOT; $ROOT = $PREV; start_server($PORT + 1, array()); $ROOT = $new;
	config(null, $dev_budget); $old = play($PORT + 1);
	$diff = array(); foreach ($old as $k => $v) { if ($v !== ($off[$k] ?? null)) { $diff[$k] = array($v, $off[$k] ?? null); } }
	ok('...and the same as the previous release (' . trim((string)@file_get_contents($PREV . '/VERSION')) . ')', $diff === array(), substr(json_encode($diff), 0, 1500));
}

echo "\n$COUNT checks, $FAILS failed\n";
exit($FAILS ? 1 : 0);
