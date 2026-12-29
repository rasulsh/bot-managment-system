<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// The reading allowance (2026.12.42, docs/17-AUTOPILOT.md): a solved CAPTCHA buys pages, not days.
//
// Counted per client and day: DIFFERENT product pages and DIFFERENT listing pages (category, search, brand ...), two numbers. Every served
// request counts whose ADDRESS is a full product or listing page, whatever its headers and its method say (only HEAD does not): they are the
// client's choice, and the shop answers fetch() or a POST with the same page.
// Requests with an address of their own (reviews, questions, basket info) do not. Up to the free part nothing happens. Over it a CAPTCHA;
// the first solve of the day buys allowance.buy1 pages, the next buy2, the next buy3. After that product and listing pages answer with a
// polite page (429) until the next day; every other page stays open. A page that was already opened today is always free.
//
// A client is the device id of the token, and also one browser on one address ('b' + address network and User-Agent), so that new cookies are
// no new allowance. The address counts only when its network is known, is not a mobile one and its visitors do not overlap; the panel's job says which.
// Where they do overlap (a family, an office, or several profiles of one bot) the devices that are new today share a pool: the set of the browser on
// that address, allowance.pool times the free part. When it is used up a new device has no free part any more and starts with a CAPTCHA; nobody is
// stopped for it. A device is known when its token was issued before today: the signature covers that date, so a client cannot change it.
//
// The guard decides nothing about WHO is a customer or a price watcher and does not measure what people read. The panel's minute job does
// (panel/allowance.php) and publishes one Redis hash, gv:alc:
//     _l            "<free product pages>|<free listing pages>", 0 = not known: nothing is done for that kind of page
//     <client>      x exempt (confirmed customer, or set free in the panel) | w price watcher | s address shared by people
//     a<AS number>  m mobile network
// No hash (never published, the job stopped for two days, Redis restarted) or no Redis: nothing is counted or asked.
//
// Cost: the reads ride in the guard's read pipeline and the writes in its counter pipeline, so a page view needs no extra round trip. This
// file is loaded only while allowance.mode is "on".

define('GV_AL_SOLVES', 3);               // solves a day that buy something

// The texts of the two pages. '' for al_contact shows nothing.
function gv_al_string_defaults() {
	return array(
		'al_title' => 'صفحه‌های امروز شما تمام شد',
		'al_text' => 'امروز صفحه‌های زیادی از محصولات و دسته‌بندی‌ها را باز کرده‌اید. این صفحه‌ها فردا دوباره برای شما باز می‌شوند. صفحهٔ اصلی، سبد خرید، پرداخت و حساب کاربری همین حالا باز هستند.',
		'al_contact' => '',
		'al_home' => 'صفحهٔ اصلی',
		'al_wait_title' => 'لطفاً کمی صبر کنید',
		'al_wait' => 'چند صفحه هم‌زمان منتظر پاسخ شما هستند. در یکی از زبانه‌های باز به پرسش پاسخ دهید و بعد این صفحه را دوباره باز کنید. اگر زبانهٔ دیگری باز نیست، چند دقیقهٔ دیگر امتحان کنید.',
		'al_again' => 'باز کردن دوبارهٔ این صفحه',
	);
}

// --------------------------------------------------------------------------
// Which page
// --------------------------------------------------------------------------

// What a link adds on the way, or that only changes the order of a list: never another page.
function gv_al_param_ignored($k) {
	return in_array($k, array('_route_', 'route', 'sort', 'order', 'limit', 'fbclid', 'gclid', 'gbraid', 'wbraid', 'igshid', 'igsh', 'yclid', 'ttclid', 'msclkid', 'srsltid', 'tracking', 'ref'), true)
		|| strncmp($k, 'utm_', 4) === 0;
}

// OpenCart's route= as OpenCart reads it: it drops every other character, a doubled slash finds the same file, and "index" is the method it
// calls anyway. So product/product/index and product//product! are the product page too. Pure.
function gv_al_route($r) {
	$r = trim((string)preg_replace('~/+~', '/', (string)preg_replace('~[^a-z0-9_/.|]~', '', strtolower((string)$r))), '/.|');
	$r = (string)preg_replace('~(?<=[a-z0-9_])[/.|]index$~D', '', $r);
	$plain = str_replace(array('.', '|'), '', $r);
	return $plain === 'product/product' ? $plain : $r;
}

// Which kind of page a request asks for, and which one: array('product' | 'listing' | '', key). The page the shop opens is looked at (the
// common spelling of the path, _route_ and OpenCart's route=), and a sign of a product in any of them is enough, so a second parameter does
// not hide it. In doubt two spellings are two pages: that costs a client who writes odd addresses, never one who follows links. Pure.
function gv_al_page($path, array $params, array $cfg) {
	$al = $cfg['allowance'];
	$sec = function ($k, $d) use ($cfg) { $s = $cfg['panel'][$k] ?? ''; return is_string($s) && $s !== '' ? strtolower($s) : $d; };
	$psec = $sec('product_section', 'product');
	$csec = $sec('category_section', 'category');
	$one = function ($k) use ($params) { return isset($params[$k]) && is_scalar($params[$k]) ? (string)$params[$k] : ''; };
	list(, $u, $r) = gv_rule_path_forms(array('path' => $path, 'params' => $params));
	// /index.php/product/x: nginx's usual rule hands all of it to the shop as _route_, and OpenCart 4.0 passes over the word it does not know.
	// (Apache's rule leaves such an address alone: the home page. Newer and older versions say "not found".) So it is the same page.
	$u = (string)preg_replace('~^(?:/index\.php)+(?=/)~', '', $u);
	if ($r !== null) { $r = (string)preg_replace('~^(?:/index\.php)+(?=/)~', '', $r); if ($r === $u) { $r = null; } }
	$kind = '';
	foreach ($r === null ? array($u) : array($u, $r) as $p) {
		$x = explode('/', trim($p, '/'), 2);
		if ($x[0] === 'product' && isset($x[1]) && preg_match('~^(?:product|question)/(?!index$)[a-z_]+$~D', $x[1])) { $k = ''; }   // product/product/review: a route written as a path
		elseif ($x[0] === $psec) { $k = isset($x[1]) && $x[1] !== '' ? 'product' : 'listing'; }
		else { $k = $x[0] === $csec || in_array($x[0], $al['listing_sections'], true) ? 'listing' : ''; }
		if ($k === 'product' || $kind === '') { $kind = $k; }
	}
	$route = gv_al_route($one('route'));
	if ($route === 'product/product') { $kind = 'product'; }
	elseif ($kind === '' && in_array($route, array('product/category', 'product/search', 'product/manufacturer', 'product/manufacturer/info', 'product/special', 'product/latest'), true)) { $kind = 'listing'; }
	if ($kind === '') { return array('', 0); }
	$at = rtrim($u, '/') . ($r === null ? '' : '|' . rtrim($r, '/'));
	if ($kind === 'product') {
		// OpenCart's plain form: the number alone says which product (its category and search words come along in the link).
		if ($route === 'product/product' && $r === null && ($at === '' || $at === '/index.php')) { $key = 'id=' . $one('product_id'); }
		else { $key = $at . '|' . $route . '|' . $one('product_id') . '|' . $one('id'); }
	} else {
		$q = array();
		foreach ($params as $k => $v) {
			$k = (string)$k;
			if ($v === '' || gv_al_param_ignored($k) || ($k === 'page' && (string)(is_scalar($v) ? $v : '') === '1')) { continue; }
			$q[$k] = is_scalar($v) ? (string)$v : (string)json_encode($v);
		}
		ksort($q);
		$key = $at . '|' . $route . '|' . http_build_query($q);
	}
	return array($kind, gv_al_hash($kind . '|' . $key));
}

// A page as a number under 2^31: Redis keeps a set of such numbers in 4 bytes each. Two of 300 pages share one with a chance of 1 in 48,000.
function gv_al_hash($s) { return (int)(hexdec(substr(md5((string)$s), 0, 8)) & 0x7FFFFFFF); }

// --------------------------------------------------------------------------
// Who, and the keys
// --------------------------------------------------------------------------

// One browser on one address: 'b' and 20 hex digits (a device id has 24 hex digits, so the two never meet). $ipn: gv_ip_net().
function gv_al_browser($ipn, $ua) { return 'b' . substr(md5($ipn . '|' . substr(md5((string)$ua), 0, 12)), 0, 20); }

// what: p products, l listings, s solves, fp and fl what is left of the free part since the pool is used up (gv_al_free)
function gv_al_key($what, $id, $now) { return gv_key('al' . $what . ':' . date('Ymd', $now) . ':' . $id); }
function gv_al_midnight($now) { return (int)strtotime('tomorrow', $now); }
function gv_al_ttl($now) { return max(60, gv_al_midnight($now) - $now) + 3600; }

// The packages in order, up to the first empty one: with buy3 = 0 there are two solves a day. Pure.
function gv_al_packs(array $cfg) {
	$out = array();
	foreach (array('buy1', 'buy2', 'buy3') as $k) { if ((int)$cfg['allowance'][$k] <= 0) { break; } $out[] = (int)$cfg['allowance'][$k]; }
	return $out;
}

// What one client may do with one page. $n: different pages of this kind today. $kind: '' or 'w'. Pure.
//   ok | ask (a CAPTCHA) | stop (all solves used) | watch (a price watcher over its small allowance: a solve buys it nothing)
function gv_al_judge($n, $seen, $solves, $kind, $free, $small, array $packs) {
	if ($seen) { return 'ok'; }
	if ($kind === 'w') { return $n < min($small, $free) ? 'ok' : 'watch'; }
	$solves = max(0, (int)$solves);
	if ($n < $free + array_sum(array_slice($packs, 0, $solves))) { return 'ok'; }
	return $solves < count($packs) ? 'ask' : 'stop';
}

// The free part of a new device at a shared address whose pool is used up: what it had read by then ($mark, written down at that moment), so that
// it is asked now and its first solve buys the whole first package. Never more than the free part. Pure.
function gv_al_free($n, $free, $mark) { return min($free, is_numeric($mark) ? (int)$mark : (int)$n); }

// Whether this device had a token before today. $f['cookies']: only a token with a valid signature counts, and the signature covers the date.
function gv_al_known(array $f, $dev, array $cfg, $now) {
	$day = strtotime('today', $now);
	foreach ((array)($f['cookies'] ?? array()) as $c) {
		$t = gv_tok_parse($c, $cfg['secret'], $cfg['token_ttl']);
		if ($t !== false && $t[0] === $dev && (int)explode('.', (string)$c)[1] < $day) { return true; }
	}
	return false;
}

// --------------------------------------------------------------------------
// One request
// --------------------------------------------------------------------------

// What to read for this request, or null: nothing to do. $page: gv_al_page(), array('', 0) for a HEAD. $budget:
// captcha.device_budget is on, so the solves of the device are needed too. $asn: the network of the address, 0 = not known.
function gv_al_begin(array $cfg, array $f, $dev, array $page, $budget, $asn, $now) {
	list($kind, $key) = $page;
	if ($kind === '' && !($budget && $dev !== '')) { return null; }
	$b = ($kind !== '' && $asn > 0) ? gv_al_browser($f['ipn'], $f['ua']) : '';
	$ids = array_values(array_filter(array($dev, $b), 'strlen'));
	if (!$ids) { return null; }
	$al = array('kind' => $kind, 'page' => $key, 'ids' => $ids, 'b' => $b, 'dev' => (string)$dev, 'now' => $now, 'cmds' => array(), 'known' => $b !== '' && $dev !== '' && gv_al_known($f, $dev, $cfg, $now));
	$al['cmds']['al'] = array_merge(array('HMGET', gv_key('alc'), '_l', 'a' . (int)$asn), $ids);
	foreach ($ids as $i => $id) {
		$al['cmds']['als' . $i] = array('GET', gv_al_key('s', $id, $now));
		if ($kind === '') { continue; }
		$set = gv_al_key($kind === 'product' ? 'p' : 'l', $id, $now);
		$al['cmds']['aln' . $i] = array('SCARD', $set);
		$al['cmds']['alm' . $i] = array('SISMEMBER', $set, (string)$key);
	}
	if ($b !== '' && $dev !== '' && !$al['known']) { $al['cmds']['alf'] = array('GET', gv_al_key($kind === 'product' ? 'fp' : 'fl', $dev, $now)); }
	return $al;
}

// The verdict: '' (nothing to do: exempt, not measured, Redis did not answer), or the strictest of gv_al_judge() over the clients of the
// request. $rv: the replies by label. Fills $al['on'] (the clients that count), $al['fresh'] (those that have not opened this page today) and
// $al['mark'] (a command that has to be sent with the counters whatever the verdict is).
function gv_al_verdict(array &$al, callable $rv, array $cfg) {
	$al['on'] = array(); $al['fresh'] = array(); $al['mark'] = array(); $al['exempt'] = false; $al['solves'] = 0;
	$h = $rv('al');
	if (!is_array($h) || count($h) !== 2 + count($al['ids'])) { return ''; }
	if (is_numeric($rv('als0')) && $al['ids'][0] !== $al['b']) { $al['solves'] = (int)$rv('als0'); }
	if (in_array('x', array_slice($h, 2), true)) { $al['exempt'] = true; return ''; }
	if ($al['kind'] === '') { return ''; }
	$free = explode('|', (string)$h[0]);
	$free = (int)($free[$al['kind'] === 'product' ? 0 : 1] ?? 0);
	if ($free <= 0) { return ''; }
	$small = (int)$cfg['allowance'][$al['kind'] === 'product' ? 'watcher_products' : 'watcher_listings'];
	$rank = array('ok' => 0, 'ask' => 1, 'stop' => 2, 'watch' => 3);
	$out = '';
	$last = count($al['ids']) - 1;                         // the browser on its address, when there is one
	$pool = $al['b'] !== '' && $h[1] !== 'm' && $h[2 + $last] === 's' && !$al['known'] && $rv('alf') !== 'k' && is_int($rv('aln' . $last)) && is_int($rv('alm' . $last));
	$over = $pool && $rv('aln' . $last) >= $free * max(1, (int)$cfg['allowance']['pool']);
	if ($pool && $al['dev'] === '') {                      // no token yet: it has read nothing, and a solve gives it one
		if ($over) { return 'ask'; }
		if ($rv('alm' . $last) === 0) { $al['fresh'][] = $al['b']; }
		return 'ok';
	}
	foreach ($al['ids'] as $i => $id) {
		$tag = is_string($h[2 + $i]) ? $h[2 + $i] : '';
		if ($id === $al['b'] && ($h[1] === 'm' || $tag === 's')) { continue; }
		$n = $rv('aln' . $i); $m = $rv('alm' . $i);
		if (!is_int($n) || !is_int($m)) { continue; }
		$al['on'][] = $id;
		if ($m === 0) { $al['fresh'][] = $id; }
		$own = $free;
		if ($over && $id === $al['dev']) {
			$own = gv_al_free($n, $free, $rv('alf'));
			if (!is_numeric($rv('alf'))) { $al['mark'] = array(array('SET', gv_al_key($al['kind'] === 'product' ? 'fp' : 'fl', $id, $al['now']), (string)$own, 'EX', (string)gv_al_ttl($al['now']), 'NX')); }
		} elseif ($pool && $id === $al['dev'] && $n < $free && $m === 0 && $rv('alm' . $last) === 0) { $al['fresh'][] = $al['b']; }    // what it reads for free is taken from the pool
		$v = gv_al_judge($n, $m === 1, is_numeric($rv('als' . $i)) ? (int)$rv('als' . $i) : 0, $tag, $tag === 'w' ? $free : $own, $small, gv_al_packs($cfg));
		if ($out === '' || $rank[$v] > $rank[$out]) { $out = $v; }
	}
	return $out;
}

// The commands that write the page down (they ride with the counters), and those that take it back when the rate limit refused the request.
function gv_al_add_cmds(array $al) {
	$out = array();
	foreach ($al['fresh'] as $id) {
		$set = gv_al_key($al['kind'] === 'product' ? 'p' : 'l', $id, $al['now']);
		$out[] = array('SADD', $set, (string)$al['page']);
		$out[] = array('EXPIRE', $set, (string)gv_al_ttl($al['now']));
	}
	return $out;
}
function gv_al_undo_cmds(array $al) {
	$out = array();
	foreach ($al['fresh'] as $id) { $out[] = array('SREM', gv_al_key($al['kind'] === 'product' ? 'p' : 'l', $id, $al['now']), (string)$al['page']); }
	return $out;
}

// captcha.device_budget while the allowance is on: how far the hourly and daily limits of a device are lifted. Every solve of the day adds one
// more hour's (day's) worth, three at most. Returns array(within the lifted limits, one more solve would help). Pure.
function gv_al_lift($hour, $day, $solves, array $cfg) {
	$s = min(max(0, (int)$solves), GV_AL_SOLVES);
	$in = $hour <= (int)$cfg['limits']['device_hour'] * (1 + $s) && $day <= (int)$cfg['limits']['device_day'] * (1 + $s);
	return array($in, $in || $s < GV_AL_SOLVES);
}

// A CAPTCHA was solved (Redis confirmed that the answer is used for the first time): one more solve today for the device and for its browser on
// this address. The new token is of today, so that the device was known before is written down here. One round trip, on this path only.
function gv_al_solved($conn, array $f, $dev, $now, array $cfg = array()) {
	if (!gv_redis_alive($conn)) { return; }
	$cmds = array();
	if ($cfg && gv_al_known($f, (string)$dev, $cfg, $now)) { foreach (array('fp', 'fl') as $w) { $cmds[] = array('SET', gv_al_key($w, $dev, $now), 'k', 'EX', (string)gv_al_ttl($now)); } }
	foreach (array($dev, gv_al_browser($f['ipn'], $f['ua'])) as $id) {
		if ((string)$id === '') { continue; }
		$k = gv_al_key('s', $id, $now);
		$cmds[] = array('INCR', $k);
		$cmds[] = array('EXPIRE', $k, (string)gv_al_ttl($now));
	}
	gv_redis_pipeline($conn, $cmds);
}

// --------------------------------------------------------------------------
// The two pages
// --------------------------------------------------------------------------

function gv_al_strings(array $s) {
	$out = array();
	foreach (gv_al_string_defaults() as $k => $v) { $out[$k] = isset($s[$k]) && is_string($s[$k]) && $s[$k] !== '' ? $s[$k] : $v; }
	$out['dir'] = ($s['sc_dir'] ?? '') === 'ltr' ? 'ltr' : 'rtl';
	return $out;
}

// 'stop': until tomorrow. 'wait': a CAPTCHA is due, but this address was shown as many as it may see for now (captcha.ip_budget).
// $wait: seconds until the CAPTCHA budget starts again ('wait' only; 0 = not said). $help: strings.sc_help.
function gv_al_page_html(array $t, $what, $wait = 0, $help = '') {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	$title = $what === 'stop' ? $t['al_title'] : $t['al_wait_title'];
	return "<!doctype html>\n<html lang=\"" . ($t['dir'] === 'rtl' ? 'fa' : 'en') . '" dir="' . $t['dir'] . "\">\n<head>\n<meta charset=\"utf-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n<meta name=\"robots\" content=\"noindex,nofollow\">\n<meta name=\"color-scheme\" content=\"light dark\">\n"
		. '<title>' . $e($title) . "</title>\n<style>\nbody{margin:0;background:#f6f7f9;color:#1c1e21;font:16px/1.9 system-ui,-apple-system,Segoe UI,Tahoma,Arial,sans-serif}\n"
		. "main{max-width:32rem;margin:0 auto;padding:3rem 16px}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem}a{color:#1a56db}\n"
		. "@media (prefers-color-scheme:dark){body{background:#15171a;color:#e8eaed}a{color:#8ab4ff}}\n</style>\n</head>\n<body>\n<main>\n<h1>" . $e($title) . "</h1>\n"
		. '<p>' . $e($what === 'stop' ? $t['al_text'] : $t['al_wait']) . "</p>\n"
		. ($what === 'wait' && $wait > 0 ? '<p><strong>' . $e(gv_captcha_wait_words($wait, $t['dir'] === 'rtl' ? 'fa' : 'en')) . "</strong></p>\n" : '')
		. ($t['al_contact'] !== '' ? '<p>' . gv_captcha_help_text($t['al_contact']) . "</p>\n" : '')
		. ($what === 'wait' && $help !== '' && $help !== $t['al_contact'] ? '<p dir="auto">' . gv_captcha_help_text($help) . "</p>\n" : '')
		. ($what === 'stop' ? '<p><a href="/">' . $e($t['al_home']) . '</a></p>' : '<p><a href="">' . $e($t['al_again']) . '</a></p>') . "\n</main>\n</body>\n</html>\n";
}

// $page: the request asks for a page. Anything else (fetch(), an image, JSON) gets the same answer in one line, without the page.
// $wait: seconds until the CAPTCHA budget starts again, said on the 'wait' page and in its Retry-After (2026.12.46).
function gv_al_send(array $cfg, $what, $now, $page = true, $wait = 0) {
	if (!headers_sent()) {
		http_response_code(429);
		header('X-LiteSpeed-Cache-Control: no-cache');
		header('Retry-After: ' . ($what === 'stop' ? max(1, gv_al_midnight($now) - $now) : ($page && $wait > 0 ? $wait : 60)));
		header('Content-Type: text/' . ($page ? 'html' : 'plain') . '; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
		header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
	}
	echo !$page ? "429 Too Many Requests\n" : gv_al_page_html(gv_al_strings($cfg['strings']), $what, $wait, gv_captcha_help($cfg['strings']));
}
