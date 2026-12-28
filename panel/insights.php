<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/confirm.php';
require_once __DIR__ . '/allowance.php';

// What Overview and Traffic's Groups view show (2026.12.22): groups of one browser on one network from the search index, the cases
// that need a decision, and the hourly series. Counting the groups over a big index takes seconds, so a page never does it (2026.12.24):
// the Request log index job (scripts/logindex.php, started every minute by the worker cron line) stores them in groups.json in the panel's
// data directory, and the pages only read that file (gp_derive in panel/ready.php, gp_groups here).

define('GP_GROUPS_TTL', 600);           // the job counts again once a result is this old (seconds)
define('GP_DERIVED_OLD', 1800);         // from this age on, pages say how old the numbers are
define('GP_GROUPS_MIN', 20);            // a group with fewer page visits in 24 h is not listed
define('GP_GROUPS_SUS_ADDRESSES', 50);  // suspicious: at least this many addresses and product or category page views ...
define('GP_GROUPS_SUS_SHARE', 0.9);     // ... this share of its page views, basket and checkout aside, on those pages, and not a verified crawler ...
// ... and what it opens is compared with the shop's other visitors at the SAME number of page views (2026.12.38, gp_group_sus):
define('GP_GROUPS_SUS_REPEATS', 0.5);   // it opened a page again at most this share as often as they do ...
define('GP_GROUPS_SUS_CHANCE', 0.001);  // ... and chance would do that to a group of them this rarely,
define('GP_GROUPS_SUS_CHANCE_ODD', 0.005); // or this rarely when its pages per address or its passed checks are not theirs either
define('GP_GROUPS_SUS_PASSED', 0.2);    // hardly anybody passes: at most this share of its addresses whose answer to the check is known
define('GP_GROUPS_SUS_FEW', 0.5);       // ... unless it opened at most this share of the different pages they do: the visitors of a campaign
define('GP_BASE_VISITORS', 50);         // the baseline: at least this many other visitors who passed the check ...
define('GP_BASE_VIEWS', 200);           // ... with at least this many product and category page views; with fewer nothing is suspicious
define('GP_BASE_PER_VISITOR', 30);      // one visitor counts with at most this many page views, on both sides of the comparison
// Basket flooding (2026.12.32): one visitor (address and browser) sending this many "add to basket" requests within a minute or within
// ten minutes. A person adds a product, then looks for the next one: 15 in a minute is one every 4 s for the whole minute, 40 in ten
// minutes one every 15 s for all ten. The case that started this sent about 77, several a second. A sign of automation, never of a customer.
define('GP_FLOOD_MINUTE', 15);
define('GP_FLOOD_TEN_MINUTES', 40);
// Already stopped (2026.12.35): a suspicious group is no alert while fewer than GP_GROUPS_LEAK_MAX of its page views in 24 h got the page AND
// those are at most GP_GROUPS_LEAK_SHARE of all of them. Both must hold (gp_group_stopped):
//   * the share is the limit the panel already uses for "nearly none passed the check" (GP_READY_PASSED), so the same traffic is not
//     "stopped" on one page and "gets through" on another. The smallest suspicious group has 50 page views, so there 2 may pass and 3 may not;
//   * a share alone would let a very large group leak: 5 % of 10,000 page views is 500 pages of the catalogue a day. The count is
//     GP_GROUPS_MIN, the number of page views from which the panel lists traffic as a group at all: what gets through is then a group itself.
define('GP_GROUPS_LEAK_MAX', 20);
define('GP_GROUPS_LEAK_SHARE', 0.05);
define('GP_GROUPS_MAX', 100);
define('GP_PAGES_MIN_N', 100);          // under this many page visits in 24 h nothing is said about whether product pages are recognised
define('GP_PAGES_MIN_SHARE', 0.01);     // fewer product pages than this share of all visits: they are not recognised

// "Product pages" and "category pages": the first part of the path (/product/..., /category/...), or of OpenCart's route=. What follows
// does not matter, so a slug in any script counts. Set panel.product_section / panel.category_section in guard/config.php when a shop's
// addresses start differently (a control comes with the Settings pages, Phase 3).
function gp_section($key, $default) {
	$c = gp_cfg();
	$s = isset($c['panel'][$key]) && is_string($c['panel'][$key]) ? $c['panel'][$key] : '';
	return preg_match('/^[A-Za-z0-9_-]{1,40}$/', $s) ? $s : $default;
}
function gp_product_section() { return gp_section('product_section', 'product'); }
function gp_category_section() { return gp_section('category_section', 'category'); }

// Whether product pages are recognised at all, from gp_groups' 'seen': true, false, or null when there is too little traffic to say.
function gp_pages_recognised($seen) {
	if (!is_array($seen) || (int)($seen['n'] ?? 0) < GP_PAGES_MIN_N) { return null; }
	return (int)($seen['product'] ?? 0) >= (int)$seen['n'] * GP_PAGES_MIN_SHARE;
}

// The first parts of the busiest page addresses ('/kala/'), to say what the shop's addresses look like when 'product' finds nothing.
function gp_top_sections(array $rows, $limit) {
	$n = array();
	foreach ($rows as $r) {
		if (preg_match('~^/([^/]{1,60})/.~', (string)($r['p'] ?? ''), $m)) { $k = '/' . $m[1] . '/'; $n[$k] = ($n[$k] ?? 0) + (int)$r['n']; }
	}
	arsort($n);
	return array_slice(array_keys($n), 0, $limit);
}

// Which page a shop request asked for, without what a link adds on the way (fbclid, utm_..., sort): the path, decoded, with a page number
// or an id when the query has one; for OpenCart's route= the product, or the route with its category, brand, search and page.
function gp_page_key($p, $q) {
	$have = array();
	foreach (explode('&', (string)$q) as $kv) {
		$x = explode('=', $kv, 2);
		if (isset($x[1]) && $x[1] !== '') { $have[$x[0]] = rawurldecode($x[1]); }
	}
	if (isset($have['route'])) {
		if (isset($have['product_id'])) { return 'product_id=' . $have['product_id']; }
		$key = $have['route'];
		foreach (array('path', 'manufacturer_id', 'search', 'page') as $k) { if (isset($have[$k])) { $key .= '&' . $k . '=' . $have[$k]; } }
		return $key;
	}
	$key = rtrim(rawurldecode((string)$p), '/');
	foreach (array('product_id', 'id', 'page') as $k) { if (isset($have[$k]) && !($k === 'page' && $have[$k] === '1')) { $key .= '&' . $k . '=' . $have[$k]; } }
	return $key;
}

// ------------------------------------------------------------------ page visits (2026.12.26)

// The check's own requests: the POSTs of the browser check and the CAPTCHA. They are not page views and carry no country and no network
// (the guard writes them before the GeoIP lookup), so groups, shares and page counts leave them out.
define('GP_CHECK_ACTS', "'token_issued','nonce_bad','nonce_replay','pow_bad','mint_limited'");

// The visitor got the page: let in, or a check or block that is only tested (sh = 1). A crawler's page is no visitor's.
function gp_served($act, $sh) {
	return in_array($act, array('allow', 'allow_preview', 'allow_override', 'exempt'), true) || ((int)$sh === 1 && in_array($act, array('challenge', '403', '429'), true));
}
function gp_served_sql() { return "(r.act IN ('allow','allow_preview','allow_override','exempt') OR (r.sh = 1 AND r.act IN ('challenge','403','429')))"; }

// Whether a request is a call a page makes, not a page somebody opened: AJAX, a POST, or an OpenCart route that names a method
// (product/product/review, product/question/question_list, product/product.review).
function gp_is_call($m, $q, $aj) {
	if ((int)$aj === 1 || ($m !== '' && $m !== 'GET' && $m !== 'HEAD')) { return true; }
	if (strpos($q, 'route=') === false || !preg_match('/(?:^|&)route=([^&]*)/', $q, $x)) { return false; }
	$route = rawurldecode($x[1]);
	return substr_count($route, '/') >= 2 || strpbrk($route, '.|') !== false;
}

// 'product', 'category' or 'other': the first part of the path, or of OpenCart's route=.
function gp_page_section($p, $q, $product, $category) {
	$route = strpos($q, 'route=') !== false && preg_match('/(?:^|&)route=([^&]*)/', $q, $x) ? rawurldecode($x[1]) : '';
	foreach (array('product' => $product, 'category' => $category) as $name => $sec) {
		$at = '/' . $sec . '/';
		if (strncasecmp($p, $at, strlen($at)) === 0 || strcasecmp($p, '/' . $sec) === 0 || ($route !== '' && strncasecmp($route, $sec . '/', strlen($sec) + 1) === 0)) { return $name; }
	}
	return 'other';
}

define('GP_V_IN', 1);      // got the page: let in, or a check or block in monitor mode only (gp_served)
define('GP_V_CHECKED', 2); // shown the check instead of the page
define('GP_V_STOPPED', 4);
define('GP_V_TOK', 8);     // with a valid cookie
define('GP_V_GOOD', 16);   // a verified crawler
define('GP_V_TAGGED', 32); // an advertising or sharing tag
define('GP_V_SHOP', 64);   // a basket or checkout page
define('GP_V_AD', '/(^|&)(fbclid|gclid|igshid|igsh|yclid|ttclid|msclkid|utm_[a-z]+)=/');

// Whether a request adds to the basket: OpenCart's checkout/cart/add (cart.add and cart|add in later versions) by route= or _route_,
// or an address ending in /cart/add or /basket/add.
function gp_cart_add($p, $q) {
	if (preg_match('/(?:^|&)(?:_route_|route)=([^&]*)/', (string)$q, $x) && preg_match('~(^|/)(cart|basket)[/.|]add$~i', trim(rawurldecode($x[1]), '/'))) { return true; }
	return (bool)preg_match('~/(cart|basket)/add(/|$)~i', rawurldecode((string)$p));
}

// Whether one visitor's "add to basket" requests at these unix times (in any order) are a flood (GP_FLOOD_MINUTE, GP_FLOOD_TEN_MINUTES).
function gp_basket_flood(array $times) {
	sort($times, SORT_NUMERIC);
	$n = count($times);
	foreach (array(array(GP_FLOOD_MINUTE, 60), array(GP_FLOOD_TEN_MINUTES, 600)) as $limit) {
		for ($i = $limit[0] - 1; $i < $n; $i++) { if ($times[$i] - $times[$i - $limit[0] + 1] <= $limit[1]) { return true; } }
	}
	return false;
}

// The visitors that flooded the basket since $from (unix time): 'ip_id:ua_id' => their "add to basket" requests since then. Every such
// request counts, served or stopped: sending them is the sign.
function gp_flooders($db, $from) {
	$out = array(); $cur = null; $times = array();
	$close = function ($key, array $times) use (&$out) { if ($key !== null && gp_basket_flood($times)) { $out[$key] = count($times); } };
	foreach ($db->each("SELECT r.ip_id AS ip, r.ua_id AS ua, r.ts AS ts, r.q AS q, p.p AS p FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id
			WHERE r.id >= ? AND (r.q LIKE '%cart%' OR r.q LIKE '%basket%' OR p.p LIKE '%cart%' OR p.p LIKE '%basket%') ORDER BY +r.ip_id, +r.ua_id", array((int)$from * 1000 * GP_LX_ID_MUL)) as $r) {
		if (!gp_cart_add($r['p'], $r['q'])) { continue; }
		$key = (int)$r['ip'] . ':' . (int)$r['ua'];
		if ($key !== $cur) { $close($cur, $times); $cur = $key; $times = array(); }
		$times[] = (int)$r['ts'] / 1000;
	}
	$close($cur, $times);
	return $out;
}

// Add one request of one visitor to $v (array('open' => section => page => flags, 'call' => the same, 'shop' => bool, 'adds' => times of
// its "add to basket" requests), empty to start).
// $sec: array(product section, category section).
function gp_visit_add(array &$v, array $r, array $sec) {
	static $result = null;
	if ($result === null) {
		$result = array_fill_keys(explode(',', gp_result_acts('in')), GP_V_IN) + array_fill_keys(explode(',', gp_result_acts('checked')), GP_V_CHECKED)
			+ array_fill_keys(explode(',', gp_result_acts('stopped')), GP_V_STOPPED);
	}
	$p = (string)$r['p']; $q = (string)$r['q']; $act = (string)$r['act'];
	$flags = gp_served($act, $r['sh']) ? GP_V_IN : ($result[$act] ?? 0);
	if ((string)$r['tok'] === 'v') { $flags |= GP_V_TOK; }
	if ($act === 'allow_bot' || (string)$r['botv'] === 'ok') { $flags |= GP_V_GOOD; }
	if ($q !== '' && preg_match(GP_V_AD, $q)) { $flags |= GP_V_TAGGED; }
	$shop = gp_shop_page($p, $q) !== '';
	if ($shop) { $flags |= GP_V_SHOP; }
	if (empty($v['shop']) && $shop && gp_served($act, $r['sh'])) { $v['shop'] = true; }
	if (isset($r['ts']) && gp_cart_add($p, $q)) { $v['adds'][] = (int)$r['ts'] / 1000; }
	$bag = gp_is_call((string)$r['m'], $q, $r['aj']) ? 'call' : 'open';
	$section = gp_page_section($p, $q, $sec[0], $sec[1]);
	$page = gp_page_key($p, $q);
	$v[$bag][$section][$page] = ($v[$bag][$section][$page] ?? 0) | $flags;
}

// The visits of one visitor: list of array(section, page, flags). One address opening one product is one visit, whatever the check and the
// AJAX calls add. Calls count only where the pages themselves are missing: more products called for than opened (a script that reads the
// catalogue through AJAX), or a visitor who opened no page at all. A page that was stopped when opened and served to a call for the same
// address (a POST, which the check does not stop unless challenge.gate_post is on) got through (2026.12.35).
function gp_visits(array $v) {
	$out = array();
	$opened = !empty($v['open']);
	foreach (array('product', 'category', 'other') as $section) {
		$o = $v['open'][$section] ?? array(); $c = $v['call'][$section] ?? array();
		$take = $section === 'product' ? (count($c) > count($o) ? $c : $o) : ($opened ? $o : $c);
		foreach ($take as $page => $flags) { $out[] = array($section, (string)$page, $flags | (($o[$page] ?? 0) & GP_V_IN) | (($c[$page] ?? 0) & GP_V_IN)); }
	}
	return $out;
}

// The columns gp_visit_add reads, over requests r and paths p ($aj: the index has the AJAX flag).
function gp_visit_columns($db) { return 'r.ts AS ts, r.m AS m, r.q AS q, r.act AS act, r.tok AS tok, r.botv AS botv, r.sh AS sh, ' . (gp_lx_has_aj($db) ? 'r.aj AS aj' : 'NULL AS aj'); }

// ------------------------------------------------------------------ groups

// Large enough to be judged: many addresses, nearly only product and category pages, and not a verified crawler. Basket and checkout
// requests clear nobody (2026.12.32): any bot can send them, and until then a walk was not suspicious as soon as 1 % of its addresses had.
// So they are also left out of the share of product and category pages: one basket page per address would otherwise bring that share under
// the limit. How many used the basket is said on the alert, as a fact that can be faked.
function gp_group_large(array $g) {
	return $g['good'] === 0 && $g['ips'] >= GP_GROUPS_SUS_ADDRESSES && $g['shop'] >= GP_GROUPS_SUS_ADDRESSES
		&& $g['shop'] >= GP_GROUPS_SUS_SHARE * ($g['n'] - (int)($g['basket_views'] ?? 0));
}

// How many different pages are expected among $m page views taken at random from these. $freq: times opened => number of pages opened that often.
// Exact (drawing without putting back), so nothing here is random and the same day always gives the same answer.
function gp_expected_pages(array $freq, $m) {
	$n = 0;
	foreach ($freq as $times => $pages) { $n += $times * $pages; }
	if ($m >= $n) { return (float)array_sum($freq); }
	$out = 0.0;
	foreach ($freq as $times => $pages) {
		$none = 1.0;                                  // the chance that a page opened $times times is not among them
		for ($i = 0; $i < $times && $none > 1e-12; $i++) { $none *= max(0, $n - $m - $i) / ($n - $i); }
		$out += $pages * (1 - $none);
	}
	return $out;
}

// The chance of at most $r repeats where $mean are expected. Repeats are counts (Poisson); $own (0..1) widens that for the error of the
// baseline itself, which is only a sample too (a negative binomial with the variance $mean * (1 + $own)).
function gp_repeats_chance($r, $mean, $own) {
	if ($mean <= 0) { return 1.0; }
	$own = max(0.001, $own);
	$k = $mean / $own;
	$log = -$k * log(1 + $own);
	$sum = exp($log);
	for ($i = 1; $i <= $r; $i++) { $log += log(($k + $i - 1) / $i * $own / (1 + $own)); $sum += exp($log); }
	return min(1.0, $sum);
}

// A group next to the shop's other visitors ($base: gp_groups_baseline), both at the same number of page views $m: array(m, different (pages
// the group opened in as many), usual (what the others do), chance (gp_repeats_chance), more (clearly more different pages than they),
// fewer (at most half as many, as the visitors of a campaign)), or null when either side is too small to say.
function gp_group_compare(array $g, ?array $base) {
	$freq = (array)($g['freq'] ?? array());
	$n = 0;
	foreach ($freq as $times => $pages) { $n += $times * $pages; }
	if ($base === null || $n < 1) { return null; }
	// At most half of the baseline: a sample as large as all of it would say nothing about how much such samples differ.
	$m = min($n, intdiv((int)$base['views'], 2));
	$own = $m / $base['views'];
	$got = gp_expected_pages($freq, $m); $usual = gp_expected_pages($base['freq'], $m);
	$r = $m - $got; $mean = $m - $usual;
	$passed = (int)$g['passed']; $known = $passed + (int)$g['failed'];
	$odd = $g['shop'] / max(1, $g['ips']) <= $base['each'] / 2 || (2 * $known >= $g['ips'] && 2 * $passed < $known);
	$chance = gp_repeats_chance((int)ceil($r - 1e-6), $mean, $own);
	return array('m' => $m, 'different' => (int)round($got), 'usual' => (int)round($usual), 'chance' => $chance,
		'more' => $r <= GP_GROUPS_SUS_REPEATS * $mean && $chance <= ($odd ? GP_GROUPS_SUS_CHANCE_ODD : GP_GROUPS_SUS_CHANCE),
		'fewer' => $got <= GP_GROUPS_SUS_FEW * $usual);
}

// Why a group is suspicious, '' when it is not (2026.12.38). Until then a group that opened 80 % different pages was; but in a small sample
// nearly every page is a new one for people too, so ordinary shoppers with a few hundred page views were called suspicious. Now a large
// group is compared with the shop's other visitors who passed the check:
//   'walk'   it opens clearly more different pages than they do in as many page views. The proof needed is a little smaller when it also has
//            half their pages per address or less, or when less than half of it passed the check. Passing the check clears nobody: a real
//            browser can be a bot;
//   'check'  hardly anybody of those who were asked passes the check, and it does not stay on a few pages as the visitors of a campaign do.
// Without enough other visitors to compare with nothing is suspicious. analyzer/ownerlabels.py decides the same way.
function gp_group_sus(array $g, ?array $base) {
	if (!gp_group_large($g) || ($c = gp_group_compare($g, $base)) === null) { return ''; }
	if ($c['more']) { return 'walk'; }
	$known = (int)$g['passed'] + (int)$g['failed'];
	return !$c['fewer'] && 2 * $known >= $g['ips'] && (int)$g['passed'] <= GP_GROUPS_SUS_PASSED * $known ? 'check' : '';
}

// How the shop's other visitors read: array(visitors, views, each (page views per visitor), freq (times opened => pages)), or null when
// there are too few. $people: visitors who passed the check, as array(their group keys, their page numbers, packed); $skip: keys of the
// groups that are judged, as key => true. None of those is part of the baseline, suspicious or not, so no group moves the line it is
// measured by; and of any other group at most GP_GROUPS_SUS_ADDRESSES visitors count.
function gp_groups_baseline(array $people, array $skip) {
	$visitors = 0; $views = 0; $seen = array(); $of = array();
	uksort($people, function ($a, $b) { return array(crc32($a), $a) <=> array(crc32($b), $b); });      // no order that means anything
	foreach ($people as $x) {
		foreach ($x[0] as $k) { if (isset($skip[$k])) { continue 2; } }
		if (($of[$x[0][0]] = ($of[$x[0][0]] ?? 0) + 1) > GP_GROUPS_SUS_ADDRESSES) { continue; }
		$visitors++;
		foreach (unpack('V*', $x[1]) as $no) { $views++; $seen[$no] = ($seen[$no] ?? 0) + 1; }
	}
	if ($visitors < GP_BASE_VISITORS || $views < GP_BASE_VIEWS) { return null; }
	return array('visitors' => $visitors, 'views' => $views, 'each' => $views / $visitors, 'freq' => array_count_values($seen));
}

// What makes a group suspicious, in words: how it differs from the shop's other visitors. $w: sign, like, passed, known (or a group).
function gp_group_sign_words(array $w) {
	$known = (int)($w['known'] ?? (int)($w['passed'] ?? 0) + (int)($w['failed'] ?? 0));
	if (($w['sign'] ?? '') === 'check') { return sprintf(gp_t('grp_sign_check'), gp_num((int)$w['passed']), gp_num($known)); }
	return is_array($w['like'] ?? null) ? sprintf(gp_t('grp_sign_walk'), gp_num($w['like']['m']), gp_num($w['like']['different']), gp_num($w['like']['usual'])) : '';
}

// A suspicious group whose page views are nearly all stopped already (GP_GROUPS_LEAK_MAX, GP_GROUPS_LEAK_SHARE): shown as "Already stopped"
// on the Groups page, no alert. In both directions: the next count (every GP_GROUPS_TTL) that finds more pages getting through is an alert.
function gp_group_stopped(array $g) {
	return !empty($g['sus']) && $g['in'] < GP_GROUPS_LEAK_MAX && $g['in'] <= GP_GROUPS_LEAK_SHARE * $g['n'];
}

// ------------------------------------------------------------------ the shop's main country (2026.12.32)

// The country set in Settings (analyzer.main_country), in capitals, or '' for the automatic choice.
function gp_main_country_setting() {
	$c = gp_cfg();
	$s = $c['analyzer']['main_country'] ?? '';
	return is_string($s) && preg_match('/^[A-Z]{2}$/', $s) ? $s : '';
}

// For showing it: array(the country in use, '' while not known; whether it is set in Settings). The automatic one is what the last group
// count used.
function gp_main_country_shown(array $lx) {
	$set = gp_main_country_setting();
	if ($set !== '') { return array($set, true); }
	$g = gp_groups($lx);
	return array(is_array($g) ? (string)($g['main'] ?? '') : '', false);
}
// "Iran (chosen automatically)", "Iran (set in Settings)".
function gp_main_country_words($cc, $set) {
	return (string)$cc === '' ? gp_t('main_cc_unknown') : sprintf(gp_t($set ? 'main_cc_set' : 'main_cc_auto'), gp_cc_name($cc));
}

// array(the shop's main country ('' when not known), whether it is set in Settings). The set one always wins. The automatic one is the
// country that brings the most different small networks (IPv4 /24, IPv6 /48; an IPv4 address written as IPv6 is IPv4) on a typical day:
// the median (the lower one) of its daily counts over the days of the last 7 (UTC) that hold any, then the sum of them. Only served page
// views count, and neither the User-Agent nor the basket, which cost nothing to fake: many addresses of one network are one, and a burst on
// one or two days does not move a median. To take it over, a stranger needs more networks than the shop's own visitors bring, on most days
// of the week. analyzer/ownerlabels.py chooses the same way.
function gp_main_country(array $lx, $now) {
	$set = gp_main_country_setting();
	if ($set !== '') { return array($set, true); }
	if (($lx['mode'] ?? '') !== 'index') { return array('', false); }
	$db = $lx['db'];
	$day = 86400 * 1000 * GP_LX_ID_MUL;
	$days = array(); $count = array();
	foreach ($db->each('SELECT DISTINCT r.id / ' . $day . " AS d, COALESCE(r.cc, '') AS cc,"
		// The network, from the address in hex ('4' + 8 digits or '6' + 32): 24 bits of IPv4, 48 of IPv6.
		. " CASE WHEN substr(i.ipx, 1, 1) = '4' THEN substr(i.ipx, 1, 7)"
		. " WHEN substr(i.ipx, 1, 25) = '600000000000000000000ffff' THEN '4' || substr(i.ipx, 26, 6) ELSE substr(i.ipx, 1, 13) END AS net,"
		. " CASE WHEN COALESCE(r.cc, '') = '' THEN i.ip ELSE '' END AS ip"
		. ' FROM requests r JOIN ips i ON i.ip_id = r.ip_id WHERE r.id >= ? AND ' . gp_served_sql()
		. " AND COALESCE(r.aj, 0) != 1 AND COALESCE(r.m, '') IN ('', 'GET', 'HEAD')", array(($now - 7 * 86400) * 1000 * GP_LX_ID_MUL)) as $r) {
		$cc = (string)$r['cc'] !== '' ? (string)$r['cc'] : (string)gv_geo_country((string)$r['ip'], true);
		if ($cc === '' || (string)$r['net'] === '') { continue; }
		$days[(int)$r['d']] = true;
		$count[$cc][(int)$r['d']][(string)$r['net']] = true;
	}
	ksort($count);
	$main = ''; $best = null;
	foreach ($count as $cc => $by_day) {
		$n = array();
		foreach ($days as $d => $_) { $n[] = isset($by_day[$d]) ? count($by_day[$d]) : 0; }
		sort($n);
		$rank = array($n[intdiv(count($n) - 1, 2)], array_sum($n));
		if ($best === null || $rank > $best) { $best = $rank; $main = (string)$cc; }
	}
	return array($main, false);
}

// The groups of the last 24 hours from the search index, counted in page visits (gp_visits), not log rows: array('at', 'seen' => array(n,
// product, category (visits), top), 'main' (the shop's main country, '' when not known), 'groups' => list, the most visits first) or null
// without an index. A group is one browser on one network, or (only when suspicious) one exact User-Agent in one country other than the
// main one, across networks: 'by' => 'net' | 'cc', ua, asn (0: not known, and then never suspicious), cc, nets (networks of a 'cc' group),
// n (visits), ips, product and category (shares 0..1), in (got the page, gp_served), checked, stopped, good, tok (visits with a valid cookie), tagged, shop (product
// and category visits), pages (different ones), shoppers (addresses served the basket or checkout), basket_views (basket and checkout page
// views), passed (visitors with a valid cookie or an accepted answer), failed (asked, and never passed), sign (gp_group_sus) and like (gp_group_compare:
// m, different, usual) of a suspicious one, flooders (addresses that flooded the basket), days (visits per day of the 6 days before, null when not known), growth (a
// ratio, null: new), sus, covered (a network group whose browser is a case of its country; not one that gets through while the country group as
// a whole is stopped, which is its own case).
// An address without a network or country in the log is looked up in the compiled GeoIP files. $now is for tests.
// 'base': how many other visitors and page views the groups were compared with, or null: too few, and then none is suspicious.
// The shop's main country has no country groups: gp_main_country (the one set in Settings, else chosen automatically).
// $opt (Autopilot's look at a day that is over): end (nothing from that unix time on), main (the main country, already known).
function gp_groups_compute(array $lx, $now = null, array $opt = array()) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	$d7 = ($now - 7 * 86400) * 1000 * GP_LX_ID_MUL;
	$end = isset($opt['end']) ? (int)$opt['end'] * 1000 * GP_LX_ID_MUL : PHP_INT_MAX;
	$sec = array(gp_product_section(), gp_category_section());
	$seen = array('n' => 0, 'product' => 0, 'category' => 0, 'top' => array());
	// Per key ("ua:asn" and "ua:CC"): the numbers, the different shop pages, and for a country group its networks.
	$acc = array(); $pages = array(); $nets = array(); $ccs = array(); $page_no = array(); $paths = array();
	$zero = array('n' => 0, 'ips' => 0, 'product' => 0, 'category' => 0, 'in' => 0, 'checked' => 0, 'stopped' => 0, 'asked' => 0, 'good' => 0, 'tok' => 0, 'tagged' => 0,
		'basket_views' => 0, 'shoppers' => 0, 'flooders' => 0, 'passed' => 0, 'failed' => 0, 'rows' => 0, 'looked' => 0);
	$people = array();                                             // the visitors a group can be compared with (gp_groups_baseline)

	$flush = function ($ip_id, $ua_id, array $v, $rows, $asn, $cc) use (&$seen, &$acc, &$pages, &$nets, &$ccs, &$page_no, &$people, $zero, $db) {
		$looked = 0;
		if ($asn <= 0 || $cc === '') {
			$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($ip_id));
			if ($asn <= 0) { $asn = gv_geo_asn($ip, true); $looked = 1; }
			if ($cc === '') { $cc = gv_geo_country($ip, true); }
		}
		$visits = gp_visits($v);
		if (!$visits) { return; }
		$sum = array('n' => 0, 'product' => 0, 'category' => 0, 'in' => 0, 'checked' => 0, 'stopped' => 0, 'asked' => 0, 'good' => 0, 'tok' => 0, 'tagged' => 0, 'basket_views' => 0);
		$shop_pages = array(); $plain = array();                       // $plain: not opened from an advertisement
		$flood = !empty($v['adds']) && gp_basket_flood($v['adds']);
		foreach ($visits as $x) {
			list($section, $page, $f) = $x;
			$sum['n']++;
			if ($section !== 'other') {
				$sum[$section]++;
				if (!isset($page_no[$page])) { $page_no[$page] = count($page_no); }
				$shop_pages[] = $page_no[$page];
				if (!($f & GP_V_TAGGED)) { $plain[] = $page_no[$page]; }
			} elseif ($f & GP_V_SHOP) { $sum['basket_views']++; }
			if ($f & GP_V_IN) { $sum['in']++; } elseif ($f & GP_V_STOPPED) { $sum['stopped']++; } elseif ($f & GP_V_CHECKED) { $sum['checked']++; }
			if ($f & GP_V_CHECKED) { $sum['asked']++; }                  // also a visit that passed and got in
			if ($f & GP_V_GOOD) { $sum['good']++; }
			if ($f & GP_V_TOK) { $sum['tok']++; }
			if ($f & GP_V_TAGGED) { $sum['tagged']++; }
		}
		$seen['n'] += $sum['n']; $seen['product'] += $sum['product']; $seen['category'] += $sum['category'];
		$passed = !empty($v['passed']) || $sum['tok'] > 0;
		$failed = !$passed && $sum['asked'] > 0;
		// Which of a heavy reader's pages count is chosen by address and page, so that two readers do not get the same ones.
		$some = function (array $list) use ($ip_id) {
			if (count($list) <= GP_BASE_PER_VISITOR) { return $list; }
			usort($list, function ($a, $b) use ($ip_id) { return array(crc32($ip_id . ':' . $a), $a) <=> array(crc32($ip_id . ':' . $b), $b); });
			return array_slice($list, 0, GP_BASE_PER_VISITOR);
		};
		$count = array_fill_keys($some($shop_pages), 1);
		$keys = array($ua_id . ':' . $asn);
		if ($cc !== '') {
			$keys[] = $k = $ua_id . ':' . $cc;
			if ($asn > 0) { $nets[$k][$asn] = ($nets[$k][$asn] ?? 0) + $sum['n']; }
			$ccs[$keys[0]][$cc] = ($ccs[$keys[0]][$cc] ?? 0) + 1;
		}
		// An advertised product is opened far more often than people choose it by themselves, so it is not in what the groups are compared with.
		if ($passed && $plain && $sum['good'] === 0 && !$flood) { $people[$ip_id . ':' . $ua_id] = array($keys, pack('V*', ...$some($plain))); }
		foreach ($keys as $k) {
			if (!isset($acc[$k])) { $acc[$k] = $zero; }
			foreach ($sum as $name => $n) { $acc[$k][$name] += $n; }
			$acc[$k]['ips']++;
			$acc[$k]['rows'] += $rows;
			$acc[$k]['looked'] += $looked;
			if (!empty($v['shop'])) { $acc[$k]['shoppers']++; }
			if ($flood) { $acc[$k]['flooders']++; }
			if ($passed) { $acc[$k]['passed']++; } elseif ($failed) { $acc[$k]['failed']++; }
			foreach ($shop_pages as $no) { $pages[$k][$no] = ($pages[$k][$no] ?? 0) + ($count[$no] ?? 0); }
		}
	};

	// One visitor (address and browser) after another. The "+" keeps SQLite on the time range instead of the address index.
	$cur = null; $v = array(); $rows = 0; $asn = 0; $cc = '';
	foreach ($db->each('SELECT r.ip_id AS ip_id, r.ua_id AS ua_id, r.path_id AS path_id, r.asn AS asn, r.cc AS cc, ' . gp_visit_columns($db)
		. ' FROM requests r WHERE r.id >= ? AND r.id < ? AND (r.act NOT IN (' . GP_CHECK_ACTS . ") OR r.act = 'token_issued') ORDER BY +r.ip_id, +r.ua_id", array($d1, $end)) as $r) {
		$key = $r['ip_id'] . ':' . $r['ua_id'];
		if ($cur !== null && $cur[0] !== $key) {
			$flush($cur[1], $cur[2], $v, $rows, $asn, $cc);
			$v = array(); $rows = 0; $asn = 0; $cc = '';
		}
		$cur = array($key, (int)$r['ip_id'], (int)$r['ua_id']);
		if ($r['act'] === 'token_issued') { $v['passed'] = true; continue; }        // no page view, but it says who passed the check
		$pid = (int)$r['path_id'];
		if (!isset($paths[$pid])) { $paths[$pid] = (string)$db->val('SELECT p FROM paths WHERE path_id = ?', array($pid)); }
		$r['p'] = $paths[$pid];
		gp_visit_add($v, $r, $sec);
		$rows++;
		if ($asn <= 0 && $r['asn'] !== null) { $asn = (int)$r['asn']; }
		if ($cc === '' && $r['cc'] !== null) { $cc = (string)$r['cc']; }
	}
	if ($cur !== null) { $flush($cur[1], $cur[2], $v, $rows, $asn, $cc); }

	if (gp_pages_recognised($seen) === false) {
		$seen['top'] = gp_top_sections($db->all('SELECT p.p AS p, COUNT(*) AS n FROM requests r JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND r.id < ? AND r.act NOT IN ('
			. GP_CHECK_ACTS . ') GROUP BY r.path_id ORDER BY COUNT(*) DESC LIMIT 1000', array($d1, $end)), 3);
	}
	list($main, $main_set) = isset($opt['main']) ? array((string)$opt['main'], false) : gp_main_country($lx, $now);

	$build = function ($k, $by) use (&$acc, &$pages, &$nets, &$ccs) {
		$a = $acc[$k];
		list($ua_id, $where) = explode(':', $k, 2);
		$g = array('by' => $by, 'ua_id' => (int)$ua_id, 'ua' => '', 'asn' => $by === 'net' ? (int)$where : 0, 'cc' => $by === 'cc' ? $where : '', 'nets' => 0,
			'n' => $a['n'], 'ips' => $a['ips'], 'product' => $a['product'] / $a['n'], 'category' => $a['category'] / $a['n'], 'in' => $a['in'],
			'checked' => $a['checked'], 'stopped' => $a['stopped'], 'asked' => $a['asked'], 'good' => $a['good'], 'tok' => $a['tok'], 'tagged' => $a['tagged'],
			'shop' => $a['product'] + $a['category'], 'pages' => isset($pages[$k]) ? count($pages[$k]) : 0, 'shoppers' => $a['shoppers'],
			'basket_views' => $a['basket_views'], 'flooders' => $a['flooders'], 'passed' => $a['passed'], 'failed' => $a['failed'],
			'days' => null, 'growth' => null, 'sus' => false, 'sign' => '', 'like' => null, 'covered' => false, 'mix' => array(), 'k' => $k,
			'freq' => isset($pages[$k]) ? array_count_values(array_filter($pages[$k])) : array());
		if ($by === 'net' && !empty($ccs[$k])) { arsort($ccs[$k]); $g['cc'] = (string)key($ccs[$k]); }
		if ($by === 'cc') { $g['nets'] = isset($nets[$k]) ? count($nets[$k]) : 0; }
		return $g;
	};
	// Whether these are the visitors of a group that is judged: on a known network, or outside the main country and spread over several
	// networks, none of them holding nearly all of it (then the network's own group says it).
	$judged = function ($k) use (&$acc, &$nets, $main) {
		$where = substr($k, strpos($k, ':') + 1);
		if (ctype_digit($where)) { return (int)$where > 0; }
		return $where !== $main && $acc[$k]['ips'] >= GP_GROUPS_SUS_ADDRESSES && !empty($nets[$k]) && count($nets[$k]) >= 2
			&& max($nets[$k]) < GP_GROUPS_SUS_SHARE * array_sum($nets[$k]);
	};
	$skip = array();
	foreach ($acc as $k => $a) { if ($judged($k) && gp_group_large(array('shop' => $a['product'] + $a['category']) + $a)) { $skip[$k] = true; } }
	$base = $skip ? gp_groups_baseline($people, $skip) : null;
	$people = array();
	$judge = function (array $g) use ($base) {
		$g['sign'] = gp_group_sus($g, $base);
		$g['sus'] = $g['sign'] !== '';
		if ($g['sus']) { $g['like'] = array_intersect_key(gp_group_compare($g, $base), array('m' => 1, 'different' => 1, 'usual' => 1)); }
		return $g;
	};
	// The busiest network groups (and every suspicious one), then the suspicious country groups.
	uasort($acc, function ($a, $b) { return $b['n'] - $a['n']; });
	$list = array(); $listed = 0;
	foreach ($acc as $k => $a) {
		if ($a['n'] < GP_GROUPS_MIN) { break; }
		if (!ctype_digit(substr($k, strpos($k, ':') + 1))) {
			if (isset($skip[$k]) && ($g = $judge($build($k, 'cc')))['sus']) { $list[] = $g; }
			continue;
		}
		$g = $build($k, 'net');
		if (isset($skip[$k])) { $g = $judge($g); }                   // an unknown network is no network: it is never called suspicious
		if ($listed < GP_GROUPS_MAX || $g['sus']) { $list[] = $g; $listed++; }
	}
	$out = array('at' => $now, 'seen' => $seen, 'main' => $main, 'main_set' => $main_set,
		'base' => $base === null ? null : array('visitors' => $base['visitors'], 'views' => $base['views']), 'groups' => array());
	if (!$list) { return $out; }

	$uas = array();
	foreach ($list as $g) { $uas[$g['ua_id']] = true; }
	$in_uas = implode(',', array_keys($uas));                      // integers from the index itself
	// How many of the 6 days before the index actually holds, so that a young index does not read as growth.
	$oldest = $db->one('SELECT MIN(id) AS m FROM requests');
	$oldest_s = $oldest && $oldest['m'] !== null ? intdiv(intdiv((int)$oldest['m'], GP_LX_ID_MUL), 1000) : $now;
	$days = max(0.0, min(6.0, ($now - 86400 - $oldest_s) / 86400));
	$before = array();
	if ($days >= 1) {
		foreach ($db->each('SELECT ua_id, asn, cc, COUNT(*) AS n FROM requests WHERE id >= ? AND id < ? AND +ua_id IN (' . $in_uas . ') AND act NOT IN ('
			. GP_CHECK_ACTS . ') GROUP BY ua_id, asn, cc', array($d7, $d1)) as $b) {
			foreach (array($b['ua_id'] . ':' . (int)$b['asn'], $b['ua_id'] . ':' . (string)$b['cc']) as $k) { $before[$k] = ($before[$k] ?? 0) + (int)$b['n']; }
		}
	}
	$names = array();
	foreach ($db->all('SELECT ua_id, ua FROM ua WHERE ua_id IN (' . $in_uas . ')') as $u) { $names[(int)$u['ua_id']] = (string)$u['ua']; }
	$spread = array();                                             // "ua:CC" of the suspicious country groups => is it stopped already
	foreach ($list as $g) {
		if ($g['by'] === 'cc' && ($names[$g['ua_id']] ?? '') !== '') { $spread[$g['k']] = gp_group_stopped($g); }
	}
	foreach ($list as $g) {
		$a = $acc[$g['k']];
		$g['ua'] = $names[$g['ua_id']] ?? '';
		// Growth compares requests with requests (the days before are not counted in visits). Where most networks had to be looked up,
		// the days before cannot be matched to the group: not known.
		if ($days >= 1 && ($g['by'] === 'cc' || $a['looked'] * 2 <= $a['ips'])) {
			$avg = ($before[$g['k']] ?? 0) / $days;
			$g['days'] = $avg * $g['n'] / max(1, $a['rows']);
			$g['growth'] = $avg > 0 ? $a['rows'] / $avg - 1 : null;
		}
		$whole = $g['by'] === 'net' && $g['sus'] ? ($spread[$g['ua_id'] . ':' . $g['cc']] ?? null) : null;
		$g['covered'] = $whole !== null && (!$whole || gp_group_stopped($g));
		if ($g['by'] === 'cc' && !isset($spread[$g['k']])) { continue; }
		// The networks of a country group, or the countries of a network group: a case's rule is ordered by them (gp_group_some_match).
		if ($g['sus']) { $g['mix'] = array_keys(($g['by'] === 'cc' ? $nets[$g['k']] ?? array() : $ccs[$g['k']] ?? array())); }
		unset($g['ua_id'], $g['k'], $g['freq']);
		$out['groups'][] = $g;
	}
	return $out;
}

// The file a background result is stored in (mode 0600, replaced in one step), and reading it: null when missing or unreadable.
function gp_derived_read($name) {
	$path = gv_panel_data_path($name . '.json');
	clearstatcache(true, $path);
	$c = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
	return is_array($c) ? $c : null;
}
function gp_derived_write($name, array $data) {
	$path = gv_panel_data_path($name . '.json');
	$tmp = $path . '.' . getmypid() . '.tmp';
	$json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
	if (!is_string($json) || @file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
	@chmod($tmp, 0600);
	if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
	return true;
}

// What a stored group count was made for: another section name, main country setting or index means other numbers.
function gp_groups_key(array $lx) {
	return '11|' . gp_product_section() . '|' . gp_category_section() . '|' . gp_main_country_setting() . '|' . (string)$lx['path'];
}

// The groups and the stopped real people as the job last counted them: array(at (unix time the count started), seen, groups, wrong), or
// at 0 with null lists while there is no result yet ("not known yet"), or null without an index. Never counts anything itself.
function gp_groups(array $lx) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$c = gp_derived_read('groups');
	if ($c === null || ($c['key'] ?? '') !== gp_groups_key($lx) || !is_array($c['groups'] ?? null)) {
		return array('at' => 0, 'seen' => null, 'groups' => null, 'wrong' => null);
	}
	// A case decided after this count started: its numbers still hold the requests from before the decision, so they are not shown again.
	foreach (gp_cases_since() as $by => $t) {
		if ($t >= (int)($c['at'] ?? 0)) { unset($c['wrong'][$by]); }
	}
	return $c;
}

// The age in seconds of a result counted at $at when it is old enough to be said (GP_DERIVED_OLD), else 0. $at 0 (no result): 0.
function gp_derived_age($at, $now = null) {
	$age = (int)$at > 0 ? ($now === null ? time() : (int)$now) - (int)$at : 0;
	return $age >= GP_DERIVED_OLD ? $age : 0;
}

// The same browser on the same network over 24 h, for one request's panel, in page visits: array(ips, n, product, category (shares)) or
// null (also for a network that is not known: that is no network).
function gp_group_of(array $lx, $ua, $asn) {
	if (($lx['mode'] ?? '') !== 'index' || (string)$ua === '' || (int)$asn <= 0) { return null; }
	$n = 0; $ips = 0; $product = 0; $category = 0;
	try {
		$db = $lx['db'];
		$u = $db->one('SELECT ua_id FROM ua WHERE ua = ?', array((string)$ua));
		if (!$u) { return null; }
		$sec = array(gp_product_section(), gp_category_section());
		$cur = null; $v = array();
		$count = function (array $v) use (&$n, &$ips, &$product, &$category) {
			$visits = gp_visits($v);
			if (!$visits) { return; }
			$ips++;
			foreach ($visits as $x) { $n++; if ($x[0] === 'product') { $product++; } elseif ($x[0] === 'category') { $category++; } }
		};
		foreach ($db->each('SELECT r.ip_id AS ip_id, p.p AS p, ' . gp_visit_columns($db) . ' FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id'
			. ' WHERE r.ua_id = ? AND r.asn = ? AND r.id >= ? AND r.act NOT IN (' . GP_CHECK_ACTS . ') ORDER BY +r.ip_id LIMIT 50000',
			array((int)$u['ua_id'], (int)$asn, (time() - 86400) * 1000 * GP_LX_ID_MUL)) as $r) {
			if ($cur !== null && $cur !== (int)$r['ip_id']) { $count($v); $v = array(); }
			$cur = (int)$r['ip_id'];
			gp_visit_add($v, $r, $sec);
		}
		if ($cur !== null) { $count($v); }
	} catch (\Throwable $e) { return null; }
	if ($n === 0) { return null; }
	return array('ips' => $ips, 'n' => $n, 'product' => $product / $n, 'category' => $category / $n);
}

// The Traffic list narrowed to one group.
function gp_group_url(array $g) {
	$q = array('r' => 'logs');
	if ($g['ua'] !== '') { $q['ua'] = $g['ua']; }
	if ($g['asn'] > 0) { $q['asn'] = (string)$g['asn']; }
	if (($g['by'] ?? 'net') === 'cc') { $q['cc'] = $g['cc']; }
	return 'index.php?' . http_build_query($q);
}

// Where a group is, in words: its network, or the country and how many networks it is spread over.
function gp_group_where(array $g) {
	if (($g['by'] ?? 'net') === 'cc') { return sprintf(gp_t('grp_spread'), gp_cc_name($g['cc']), gp_num((int)$g['nets'])); }
	return (int)$g['asn'] > 0 ? gp_net_name($g['asn']) : gp_t('grp_net_unknown');
}
function gp_cc_name($cc) {
	$name = function_exists('gp_country_name') ? gp_country_name($cc) : '';
	return $name !== '' ? $name : (string)$cc;
}

// The result most of a group's visits got.
function gp_group_result(array $g) {
	if ($g['good'] > $g['n'] / 2) { return gp_result('allow_bot'); }
	$max = max($g['in'], $g['checked'], $g['stopped']);
	return gp_result($g['in'] === $max ? 'allow' : ($g['stopped'] === $max ? '403' : 'challenge'));
}

// Suspicious ones that get through first, then the fastest growing (a group that is new counts as growing most), then the busiest.
function gp_groups_fastest(array $groups, $limit) {
	$big = array_values(array_filter($groups, function ($g) { return $g['n'] >= 50 || $g['sus']; }));
	if (count($big) < $limit) { $big = $groups; }
	usort($big, function ($a, $b) {
		$sa = $a['sus'] && !gp_group_stopped($a); $sb = $b['sus'] && !gp_group_stopped($b);
		if ($sa !== $sb) { return $sa ? -1 : 1; }
		$ga = $a['days'] === null ? 0 : ($a['growth'] === null ? 1e9 : $a['growth']);
		$gb = $b['days'] === null ? 0 : ($b['growth'] === null ? 1e9 : $b['growth']);
		if ($ga !== $gb) { return $ga < $gb ? 1 : -1; }
		return $b['n'] - $a['n'];
	});
	return array_slice($big, 0, $limit);
}

// Visits of suspicious groups that were let in (a network group inside a country group is counted once, with its country).
function gp_groups_suspected(array $groups) {
	$n = 0; $before = 0.0; $known = false;
	foreach ($groups as $g) {
		if (!$g['sus'] || !empty($g['covered'])) { continue; }
		$n += $g['in'];
		if ($g['days'] !== null) { $known = true; $before += $g['days'] * ($g['in'] / $g['n']); }
	}
	return array('n' => $n, 'prev' => $known ? $before : null);
}

// ------------------------------------------------------------------ real people stopped

define('GP_WRONG_MIN', 3);           // a case needs at least this many stopped requests of likely customers in 24 h ...
define('GP_WRONG_MAX_SCORE', 30);    // ... and a likely customer's suspicion score stayed under this (one weak header sign at most)
define('GP_WRONG_IGNORED', 10);      // ... and was not shown the check this often in 24 h without ever passing it

// The pages only a shopper needs: the basket and the checkout (OpenCart routes and the usual addresses). array(basket test, checkout test).
function gp_shop_sql() {
	$basket = "(p.p = '/cart' OR p.p LIKE '/cart/%' OR p.p = '/basket' OR p.p LIKE '/basket/%' OR r.q LIKE '%route=checkout/cart%')";
	$checkout = "(p.p = '/checkout' OR p.p LIKE '/checkout/%' OR r.q LIKE '%route=checkout/%' OR r.q LIKE '%route=newcheckout/%'"
		. " OR r.q LIKE '%route=quickcheckout/%' OR r.q LIKE '%route=payment/%')";
	return array($basket, $checkout);
}

// What stopped a request: 'rule:<id>', 'list:<id>', 'limit:minute|hour|day|captcha|pages', 'score', or '' (not stopped, or stopped by a
// person's own temporary block, which is no mistake of a rule). $rs: the codes as the index stores them, or as a list.
function gp_blocker($act, $rs) {
	$act = (string)$act;
	if ($act !== '403' && $act !== '429') { return ''; }
	$codes = is_array($rs) ? $rs : explode("\x1f", trim((string)$rs, "\x1f"));
	$has = array();
	$rule = ''; $list = '';
	foreach ($codes as $c) {
		if (!is_string($c) || $c === '') { continue; }
		if (strncmp($c, 'RULE:', 5) === 0) { $rule = substr($c, 5); }
		elseif (strncmp($c, 'IPL_BLOCK:', 10) === 0) { $list = substr($c, 10); }
		else { $has[$c] = true; }
	}
	if (isset($has['OVR_DENY'])) { return ''; }
	if ($list !== '') { return 'list:' . $list; }
	if ($act === '403') { return $rule !== '' ? 'rule:' . $rule : 'score'; }
	foreach (array('READ_STOP' => 'pages', 'READ_WATCH' => 'pages', 'DEV_DAY' => 'day', 'DEV_HOUR' => 'hour', 'CAPT_BUDGET' => 'captcha') as $code => $k) { if (isset($has[$code])) { return 'limit:' . $k; } }
	return 'limit:minute';
}

// The visitors (address and browser) among these addresses that were shown the check GP_WRONG_IGNORED times or more since $from and never
// passed it: 'ip_id:ua_id' => true. Nobody calls them customers.
function gp_ignored_checks($db, array $ip_ids, $from) {
	$out = array();
	foreach (array_chunk($ip_ids, 400) as $chunk) {
		$marks = implode(',', array_fill(0, count($chunk), '?'));
		foreach ($db->all("SELECT ip_id AS ip, ua_id AS ua FROM requests WHERE ip_id IN ($marks) AND id >= ? GROUP BY ip_id, ua_id
				HAVING SUM(act = 'challenge' AND COALESCE(sh, 0) = 0) >= " . GP_WRONG_IGNORED . " AND SUM(tok = 'v' OR act = 'token_issued') = 0",
			array_merge($chunk, array((int)$from))) as $r) { $out[(int)$r['ip'] . ':' . (int)$r['ua']] = true; }
	}
	return $out;
}

// The visitors among these addresses who solved a CAPTCHA since $from (a request that carried the CAPTCHA-level token): 'ip_id:ua_id' => true.
function gp_captcha_solvers($db, array $ip_ids, $from) {
	$out = array();
	$multi = function_exists('gp_ct_asked') && gp_ct_state()['multi'];
	$rules = $multi ? gp_rules_state()['rules'] : array();
	foreach (array_chunk($ip_ids, 400) as $chunk) {
		$marks = implode(',', array_fill(0, count($chunk), '?'));
		$tts = gp_lx_has_cty($db) ? 'group_concat(DISTINCT tt)' : 'NULL';
		foreach ($db->all("SELECT ip_id AS ip, ua_id AS ua, $tts AS tts, MAX(dev) AS dev, MAX(asn) AS asn, MAX(cc) AS cc FROM requests WHERE ip_id IN ($marks) AND id >= ? AND tl = 'c' GROUP BY ip_id, ua_id",
			array_merge($chunk, array((int)$from))) as $r) {
			// Asked for one type by name: only that one says "a person" (2026.12.39, panel/captypes.php).
			if ($multi) {
				$t = gp_ct_asked($rules, (string)$r['dev'], (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$r['ip'])), (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$r['ua'])), (int)$r['asn'], (string)$r['cc'], time());
				if ($t !== '' && !gp_ct_solved_tt($t, $r['tts'])) { continue; }
			}
			$out[(int)$r['ip'] . ':' . (int)$r['ua']] = true;
		}
	}
	return $out;
}

// Stopped visitors of the last 24 h who may be customers, by what stopped them. A CONFIRMED customer (the shop marked a verified payment,
// panel/confirm.php) needs none of what follows: every stopped request of theirs counts, one is enough for a case, and those cases come
// first ('paid' => confirmed visitors). For the others: a visitor is an address with its browser; it may be a
// customer when it was served the basket or the checkout (gp_served: a page that was only checked or blocked counts for nothing), its
// suspicion score stayed under GP_WRONG_MAX_SCORE, it did not ignore GP_WRONG_IGNORED checks without passing one, and it did not flood
// the basket (gp_flooders). A valid cookie alone is not enough: a scraper that solved the browser check holds one too. None of this is
// proof: a bot can send basket requests, pass the check and score 0. Of these weaker signs only a solved CAPTCHA counts ('confirmed',
// shown as a likely customer).
// $since: blocker => unix time, for blockers already decided (only later requests count). Returns blocker => array(n, total (all it
// stopped), visitors, confirmed (of those, visitors who solved a CAPTCHA), paid (of those, confirmed customers), paid_n (their stopped
// requests; theirs come first in ips and rows), ips (up to 10), basket, checkout (their pages), cookie
// (bool), score (the highest, null when never scored), last, rows (up to 5 newest: id, ts, ip, p, q)), blockers that stopped confirmed
// customers first, then most requests first; only blockers that stopped a confirmed customer or at least GP_WRONG_MIN requests. Null
// without the index.
function gp_wrong_compute(array $lx, array $since = array(), $now = null) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	list($basket, $checkout) = gp_shop_sql();
	$served = gp_served_sql();
	$shop = $db->all("SELECT r.ip_id AS ip, r.ua_id AS ua, SUM(CASE WHEN $basket THEN 1 ELSE 0 END) AS b,
			SUM(CASE WHEN $basket THEN 0 WHEN $checkout THEN 1 ELSE 0 END) AS c, SUM(r.tok = 'v') AS tok,
			MAX(CASE WHEN r.rs LIKE '%IPL_BLOCK:%' THEN NULL ELSE r.sc END) AS sc
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND $served AND ($basket OR $checkout)
		GROUP BY r.ip_id, r.ua_id LIMIT 20000", array($d1));
	$people = array();
	$flood = $shop ? gp_flooders($db, $now - 86400) : array();
	foreach ($shop as $v) {
		if (($v['sc'] !== null && (int)$v['sc'] >= GP_WRONG_MAX_SCORE) || isset($flood[(int)$v['ip'] . ':' . (int)$v['ua']])) { continue; }
		$people[(int)$v['ip'] . ':' . (int)$v['ua']] = array('b' => (int)$v['b'], 'c' => (int)$v['c'], 'tok' => (int)$v['tok'] > 0,
			'sc' => $v['sc'] === null ? null : (int)$v['sc'], 'ip' => (int)$v['ip']);
	}
	list($paid_rows, $paid) = gp_wrong_confirmed($db, $d1, $now);      // id => stopped row of a confirmed customer, visitor => true
	if (!$people && !$paid_rows) { return array(); }
	$ips = array();
	foreach ($people as $v) { $ips[$v['ip']] = true; }
	foreach ($ips ? gp_ignored_checks($db, array_keys($ips), $d1) : array() as $key => $unused) { unset($people[$key]); }
	$solved = $ips ? gp_captcha_solvers($db, array_keys($ips), $d1) : array();
	$stopped = array();
	foreach (array_chunk(array_keys($ips), 400) as $chunk) {
		$marks = implode(',', array_fill(0, count($chunk), '?'));
		foreach ($db->all(gp_wrong_stopped_sql() . " WHERE r.ip_id IN ($marks) AND r.id >= ? AND r.act IN ('403', '429') ORDER BY r.id DESC LIMIT 5000",
			array_merge($chunk, array($d1))) as $r) {
			$key = (int)$r['ip_id'] . ':' . (int)$r['ua_id'];
			if (!isset($people[$key]) || isset($paid_rows[(string)$r['id']])) { continue; }
			$by = gp_blocker($r['act'], $r['rs']);
			if ($by === '') { continue; }
			// Scored rows of the stopped pages count too: a high score means a script, whatever it asked for.
			if (strncmp($by, 'list:', 5) !== 0) {
				if ((int)$r['sc'] >= GP_WRONG_MAX_SCORE) { $people[$key]['out'] = true; }
				else { $people[$key]['sc'] = max((int)$people[$key]['sc'], (int)$r['sc']); }
			}
			$stopped[] = array($by, $key, $r, false);
		}
	}
	// A confirmed customer's stopped requests count whatever the score, the pages or the checks say.
	foreach ($paid_rows as $r) {
		$by = gp_blocker($r['act'], $r['rs']);
		if ($by === '') { continue; }
		$key = (int)$r['ip_id'] . ':' . (int)$r['ua_id'];
		if (!isset($people[$key])) { $people[$key] = array('b' => 0, 'c' => 0, 'tok' => false, 'sc' => null, 'ip' => (int)$r['ip_id']); }
		if (strncmp($by, 'list:', 5) !== 0) { $people[$key]['sc'] = max((int)$people[$key]['sc'], (int)$r['sc']); }
		$stopped[] = array($by, $key, $r, true);
	}
	usort($stopped, function ($a, $b) { return (int)$b[2]['id'] <=> (int)$a[2]['id']; });
	$out = array();
	foreach ($stopped as $s) {
		list($by, $key, $r, $is_paid) = $s;
		$ts = intdiv((int)$r['ts'], 1000);
		if ((!$is_paid && !empty($people[$key]['out'])) || $ts <= (int)($since[$by] ?? 0)) { continue; }
		if (!isset($out[$by])) { $out[$by] = array('n' => 0, 'total' => 0, 'who' => array(), 'paid' => array(), 'paid_n' => 0, 'ips' => array(), 'paid_ips' => array(), 'last' => 0, 'rows' => array(), 'paid_rows' => array()); }
		$out[$by]['n']++;
		$out[$by]['who'][$key] = true;
		$out[$by]['ips'][(string)$r['ip']] = true;
		$out[$by]['last'] = max($out[$by]['last'], $ts);
		$row = array('id' => (string)$r['id'], 'ts' => $ts, 'ip' => (string)$r['ip'], 'p' => (string)$r['p'], 'q' => (string)$r['q']);
		if (count($out[$by]['rows']) < 5) { $out[$by]['rows'][] = $row; }
		if ($is_paid) {
			$out[$by]['paid'][$key] = true;
			$out[$by]['paid_n']++;
			$out[$by]['paid_ips'][(string)$r['ip']] = true;
			if (count($out[$by]['paid_rows']) < 5) { $out[$by]['paid_rows'][] = $row; }
		}
	}
	foreach ($out as $by => $o) { if (!$o['paid'] && $o['n'] < GP_WRONG_MIN) { unset($out[$by]); } }
	if (!$out) { return array(); }
	foreach ($db->all("SELECT act, rs, COUNT(*) AS n FROM requests WHERE id >= ? AND act IN ('403', '429') GROUP BY act, rs", array($d1)) as $t) {
		$by = gp_blocker($t['act'], $t['rs']);
		if (isset($out[$by])) { $out[$by]['total'] += (int)$t['n']; }
	}
	foreach ($out as $by => $o) {
		$b = 0; $c = 0; $tok = false; $sc = null; $confirmed = 0;
		foreach (array_keys($o['who']) as $key) {
			$v = $people[$key];
			if (isset($solved[$key])) { $confirmed++; }
			$b += $v['b']; $c += $v['c']; $tok = $tok || $v['tok'];
			if ($v['sc'] !== null) { $sc = max((int)$sc, $v['sc']); }
		}
		// With a confirmed customer, their addresses and requests are the ones shown first.
		$shown = $o['paid_rows'];
		foreach ($o['rows'] as $row) {
			if (count($shown) < 5 && !in_array($row, $shown, true)) { $shown[] = $row; }
		}
		$out[$by] = array('n' => $o['n'], 'total' => $o['total'], 'visitors' => count($o['who']), 'confirmed' => $confirmed, 'paid' => count($o['paid']), 'paid_n' => $o['paid_n'],
			'ips' => array_slice(array_keys($o['paid_ips'] + $o['ips']), 0, 10), 'basket' => $b, 'checkout' => $c, 'cookie' => $tok, 'score' => $sc, 'last' => $o['last'], 'rows' => $shown,
			'reading' => gp_wrong_reading($db, array_slice(array_map('strval', array_keys($o['paid'] + $o['who'])), 0, GP_WRONG_READ), $now));
	}
	uasort($out, function ($a, $b) { return array(min(1, $b['paid']), $b['n']) <=> array(min(1, $a['paid']), $a['n']); });
	return $out;
}

// What stopped visitors did in the last 24 hours, for the alert (2026.12.42): views (page views) and calls (AJAX and basket requests, all that
// a page sends by itself), products and listings (different pages opened), added ("add to basket" requests) and different (different products in
// them, null = not known: the log has the product number since 2026.12.42), again (products of today it also opened in the GP_WRONG_READ_DAYS days
// before) and again_days (on how many of those days), of (visitors counted). $who: 'ip_id:ua_id' keys. A visitor is its address and browser, and
// every other address its devices were seen at.
define('GP_WRONG_READ', 5);
define('GP_WRONG_READ_DAYS', 6);
function gp_wrong_reading($db, array $who, $now) {
	$out = array('of' => count($who), 'views' => 0, 'calls' => 0, 'products' => 0, 'listings' => 0, 'added' => 0, 'different' => 0, 'again' => 0, 'again_days' => 0);
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	$bp = gp_lx_has($db, 'bp') ? 'r.bp' : 'NULL';
	$aj = gp_lx_has_aj($db) ? 'r.aj' : 'NULL';
	$bag = array(); $unknown = false; $days = array();
	foreach ($who as $k) {
		list($ip, $ua) = array_map('intval', explode(':', $k));
		$devs = array_column($db->all("SELECT DISTINCT dev FROM requests WHERE ip_id = ? AND ua_id = ? AND id >= ? AND dev IS NOT NULL LIMIT 20", array($ip, $ua, $d1)), 'dev');
		$where = '((r.ip_id = ? AND r.ua_id = ?)' . ($devs ? ' OR r.dev IN (' . implode(',', array_fill(0, count($devs), '?')) . ')' : '') . ')';
		$args = array_merge(array($ip, $ua), array_map('strval', $devs));
		$open = array('product' => array(), 'listing' => array());
		foreach ($db->each("SELECT r.m AS m, r.q AS q, p.p AS p, $aj AS aj, $bp AS bp FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE $where AND r.id >= ? AND r.act NOT IN (" . GP_CHECK_ACTS . ') LIMIT 50000', array_merge($args, array($d1))) as $r) {
			if (gp_cart_add($r['p'], $r['q'])) { $out['added']++; if ((string)$r['bp'] !== '') { $bag[$r['bp']] = true; } else { $unknown = true; } }
			if (gp_is_call((string)$r['m'], (string)$r['q'], $r['aj'])) { $out['calls']++; continue; }
			$out['views']++;
			list($kind, $key) = gp_al_row($r);
			if ($kind !== '') { $open[$kind][$key] = true; }
		}
		$out['products'] += count($open['product']);
		$out['listings'] += count($open['listing']);
		$again = array();
		if ($open['product']) {
			foreach ($db->each(gp_al_rows_sql($db) . " WHERE $where AND r.id >= ? AND r.id < ? AND " . gp_al_rows_where($db) . ' LIMIT 100000', array_merge($args, array($d1 - GP_WRONG_READ_DAYS * 86400000 * GP_LX_ID_MUL, $d1))) as $r) {
				list($kind, $key) = gp_al_row($r);
				if ($kind === 'product' && isset($open['product'][$key])) { $again[$key] = true; $days[date('Ymd', intdiv((int)$r['ts'], 1000))] = true; }
			}
		}
		$out['again'] += count($again);
	}
	$out['different'] = $unknown ? null : count($bag);
	$out['again_days'] = count($days);
	return $out;
}

// The columns of a stopped request, for gp_wrong_compute.
function gp_wrong_stopped_sql() {
	return 'SELECT r.id AS id, r.ts AS ts, r.ip_id AS ip_id, r.ua_id AS ua_id, r.act AS act, r.rs AS rs, r.sc AS sc, r.tok AS tok, r.dev AS dev, p.p AS p, r.q AS q, i.ip AS ip'
		. ' FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id LEFT JOIN ips i ON i.ip_id = r.ip_id';
}

// The stopped requests (403 / 429, since id $from) of confirmed customers: array(id => row, "ip_id:ua_id" => true).
function gp_wrong_confirmed($db, $from, $now) {
	$marks = gp_marks($now, 10.0);                       // the background job: it may read older days
	if (!$marks['marks']) { return array(array(), array()); }
	$set = gp_marks_set($marks['marks'], $db);
	$found = array();
	foreach (array_chunk(array_map('strval', array_keys($set['devs'])), 400) as $chunk) {
		$in = implode(',', array_fill(0, count($chunk), '?'));
		foreach ($db->all(gp_wrong_stopped_sql() . " WHERE r.dev IN ($in) AND r.id >= ? AND r.act IN ('403', '429') ORDER BY r.id DESC LIMIT 2000",
			array_merge($chunk, array($from))) as $r) { $found[(string)$r['id']] = $r; }
	}
	// Requests without a device id (an IP list answers before the token is read): by the mark's address and browser.
	$ips = array();
	foreach (array_keys($set['who']) as $who) { $ips[(string)strstr($who, "\0", true)] = true; }
	foreach (array_chunk(array_map('strval', array_keys($ips)), 400) as $chunk) {
		$in = implode(',', array_fill(0, count($chunk), '?'));
		foreach ($db->all('SELECT x.*, u.ua AS ua FROM (' . gp_wrong_stopped_sql() . " WHERE r.ip_id IN (SELECT ip_id FROM ips WHERE ip IN ($in)) AND r.dev IS NULL"
			. " AND r.id >= ? AND r.act IN ('403', '429') ORDER BY r.id DESC LIMIT 5000) x JOIN ua u ON u.ua_id = x.ua_id", array_merge($chunk, array($from))) as $r) {
			if (gp_marks_confirms($set, '', $r['ip'], $r['ua'], intdiv((int)$r['ts'], 1000))) { $found[(string)$r['id']] = $r; }
		}
	}
	$who = array();
	foreach ($found as $r) { $who[(int)$r['ip_id'] . ':' . (int)$r['ua_id']] = true; }
	return array($found, $who);
}

// The name of what stopped somebody: 'Rule "Scrapers"', 'IP list "Bad ranges"', 'The limit per hour'.
function gp_blocker_name($by, array $rules, array $lists) {
	$p = explode(':', (string)$by, 2);
	if ($p[0] === 'rule' || $p[0] === 'list') {
		$name = (string)$p[1];
		foreach ($p[0] === 'rule' ? $rules : $lists as $it) { if ((string)($it['id'] ?? '') === $p[1]) { $name = (string)($it['name'] ?? $p[1]); } }
		return sprintf(gp_t($p[0] === 'rule' ? 'case_by_rule' : 'case_by_list'), $name);
	}
	if ($p[0] === 'limit' && $p[1] === 'minute') { return sprintf(gp_t('case_by_limit_window'), gp_limit_window()); }
	return gp_t($p[0] === 'score' ? 'case_by_score' : 'case_by_limit_' . $p[1]);
}

// The short limit's window (limits.window) as words after "per": '5 minutes', 'minute', '90 seconds'.
function gp_limit_window() {
	$c = gp_cfg();
	$s = max(1, (int)($c['limits']['window'] ?? 300));
	foreach (array(3600 => 'hour', 60 => 'minute', 1 => 'second') as $len => $unit) {
		if ($s % $len === 0) { return $s === $len ? gp_t('unit_' . $unit . '_1') : gp_plural(intdiv($s, $len), $unit); }
	}
}

// The rule or list of a blocker while it still stops people (switched on, in enforce mode), else null. Limits and the score have none.
function gp_blocker_item($by, array $rules, array $lists) {
	$p = explode(':', (string)$by, 2);
	if ($p[0] !== 'rule' && $p[0] !== 'list') { return null; }
	foreach ($p[0] === 'rule' ? $rules : $lists as $it) {
		if ((string)($it['id'] ?? '') === $p[1] && !empty($it['enabled']) && ($it['mode'] ?? '') === 'enforce') { return $it; }
	}
	return null;
}

// The rule that already covers this group, or null: switched on, not expired, in either mode, with a CAPTCHA or block action, no path
// condition, and the guard's own matching says it takes this browser from this network and country. A browser check does not cover
// (2026.12.27): a scripted browser passes it, and the group is then let in. A `log` rule asks nothing. A whole country group is on no one
// network, so a rule with a network condition never covers it.
function gp_group_rule_of(array $g, array $rules, $now = null) {
	$now = $now === null ? time() : (int)$now;
	// A network or country not known matches no condition on it (gv_rule_geo_eval), as in the guard.
	$facts = array('ua' => (string)$g['ua'], 'cc' => (string)($g['cc'] ?? ''), 'asn' => ($g['by'] ?? 'net') === 'net' ? (int)$g['asn'] : 0);
	foreach ($rules as $r) {
		if (!gv_rule_live($r, $now) || !in_array($r['action'] ?? '', array('captcha', 'block'), true) || !empty($r['path'])) { continue; }
		if (gv_rule_matches($r, $facts)) { return $r; }
	}
	return null;
}

// Whether the rule's conditions, its path aside, take some or all of the group. A country group is on many networks and a network group
// may be seen in several countries: each one the group was counted in ($g['mix']) is tried with the guard's own matching, and so is "not
// known", which only a rule without that condition matches.
function gp_group_some_match(array $r, array $g) {
	$spread = ($g['by'] ?? 'net') === 'cc';
	unset($r['path']);
	$facts = array('ua' => (string)$g['ua'], 'cc' => $spread ? (string)$g['cc'] : '', 'asn' => $spread ? 0 : (int)$g['asn']);
	$other = $spread ? 'asn' : 'cc';
	foreach (array_merge(array($facts[$other]), (array)($g['mix'] ?? ($spread ? array() : array((string)($g['cc'] ?? ''))))) as $v) {
		$facts[$other] = $v;
		if (gv_rule_matches($r, $facts)) { return true; }
	}
	return false;
}

// ------------------------------------------------------------------ one visitor's evidence

// The basket or the checkout page (the same addresses as gp_shop_sql): 'basket', 'checkout' or ''.
function gp_shop_page($p, $q) {
	$p = (string)$p; $q = (string)$q;
	if (preg_match('~^/(cart|basket)(/|$)~i', $p) || stripos($q, 'route=checkout/cart') !== false) { return 'basket'; }
	return (preg_match('~^/checkout(/|$)~i', $p) || preg_match('~route=(checkout|newcheckout|quickcheckout|payment)/~i', $q)) ? 'checkout' : '';
}

// What speaks for what over a visitor's requests: gp_row_signs counted (list of array(badge class, word, text, explanation, n)), with
// the basket and checkout as weak signs (a bot can send those requests) and a flooded basket as a sign of a bot. Signs of a person first,
// weak signs last. A rule, list, limit or decision that acted is not a sign: gp_stoppers names it.
function gp_visitor_signs(array $rows) {
	$out = array(); $shop = array('checkout' => 0, 'basket' => 0); $adds = array();
	foreach ($rows as $row) {
		foreach (gp_row_signs($row) as $s) {
			if ($s[4] !== '') {
				$i = gp_reason_info($s[4]);
				if (!$i['monitor'] && ($i['base'] === 'IPL_BLOCK' || in_array($i['category'], array('rule', 'override', 'ratelimit'), true))) { continue; }
			}
			$k = $s[0] . '|' . $s[2];
			if (!isset($out[$k])) { $out[$k] = array($s[0], $s[1], $s[2], $s[3], 0); }
			$out[$k][4]++;
		}
		$page = gp_served((string)($row['act'] ?? ''), $row['sh'] ?? 0) ? gp_shop_page($row['p'] ?? '', $row['q'] ?? '') : '';
		if ($page !== '') { $shop[$page]++; }
		if (isset($row['ts']) && gp_cart_add($row['p'] ?? '', $row['q'] ?? '')) { $adds[($row['ip'] ?? '') . '|' . ($row['ua'] ?? '')][] = (float)$row['ts']; }
	}
	foreach ($shop as $page => $n) {
		if ($n > 0) { $out[$page] = array('', gp_t('sign_weak'), sprintf(gp_t($page === 'checkout' ? 'case_ev_checkout' : 'case_ev_basket'), gp_plural($n, 'time')), gp_t('sign_weak_x'), 0); }
	}
	foreach ($adds as $times) {
		if (!gp_basket_flood($times)) { continue; }
		$out['flood'] = array('g-bad', gp_t('sign_bot'), sprintf(gp_t('sign_flood'), gp_num(count($times))), sprintf(gp_t('sign_flood_x'), GP_FLOOD_MINUTE, GP_FLOOD_TEN_MINUTES), 0);
		break;
	}
	// Signs of a person first: they are what decides whether a block was a mistake. Weak signs last.
	$order = function ($s) { return $s[0] === 'g-ok' ? 0 : ($s[0] === '' ? 2 : 1); };
	uasort($out, function ($a, $b) use ($order) { return $order($a) - $order($b); });
	return array_values($out);
}

// What stopped or checked a visitor, over its requests: list of array(name, href ('' when there is no page for it or the role may not
// open it), stopped, checked (requests), last (unix time)), the most requests first. Test mode stops nobody and is not listed.
function gp_stoppers(array $rows, $role) {
	$out = array();
	foreach ($rows as $row) {
		$res = gp_result($row['act'] ?? '')[0];
		if ($res !== 'stopped' && $res !== 'checked') { continue; }
		$codes = array_values(array_filter((array)($row['rs'] ?? array()), 'is_string'));
		$act = (string)($row['act'] ?? '');
		if ((string)($row['ovr'] ?? '') !== '' || preg_grep('/^OVR_/', $codes)) { $key = 'decision'; }
		else {
			// A block or a limit is named as the cases name it (gp_blocker); a check by the list or rule that asked for it.
			$key = gp_blocker($act, $codes);
			if ($key === '' || $key === 'score') {
				foreach ($codes as $c) {
					if (strncmp($c, 'IPL_BLOCK:', 10) === 0) { $key = 'list:' . substr($c, 10); break; }
					if (strncmp($c, 'RULE:', 5) === 0) { $key = 'rule:' . substr($c, 5); }
				}
			}
			if ($key === '') { $key = $act === '404_hp' ? 'honeypot' : 'check'; }
		}
		if (!isset($out[$key])) { $out[$key] = array('key' => $key, 'stopped' => 0, 'checked' => 0, 'last' => 0); }
		$out[$key][$res]++;
		$out[$key]['last'] = max($out[$key]['last'], (int)($row['ts'] ?? 0));
	}
	foreach ($out as $key => $o) {
		$p = explode(':', $key, 2);
		$route = array('rule' => 'rules', 'list' => 'iplists', 'limit' => 'settings', 'score' => 'settings', 'decision' => 'overrides')[$p[0]] ?? '';
		if ($p[0] === 'rule' || $p[0] === 'list') {
			$t = gp_reason_target($p[0], $p[1]);
			$o['name'] = sprintf(gp_t($p[0] === 'rule' ? 'case_by_rule' : 'case_by_list'), $t[0] !== null && $t[0] !== '' ? $t[0] : '#' . $p[1]);
			$o['href'] = $t[0] !== null ? $t[1] : '';          // deleted since: nothing to open
		} else {
			$o['name'] = $p[0] === 'limit' || $p[0] === 'score' ? gp_blocker_name($key, array(), array()) : gp_t('vis_by_' . $p[0]);
			$o['href'] = $route !== '' ? 'index.php?r=' . $route : '';
		}
		if ($o['href'] !== '' && !gp_acl_allows($role, $route, 'GET')) { $o['href'] = ''; }
		$out[$key] = $o;
	}
	usort($out, function ($a, $b) { return ($b['stopped'] + $b['checked']) - ($a['stopped'] + $a['checked']); });
	return $out;
}

function gp_case_id($kind, $key) { return $kind . '_' . substr(md5((string)$key), 0, 8); }

// The cases that need a decision, most urgent first: list of array(id, kind, icon, tone (bad | warn | pur), title, text, when, href (where
// to look), data). $in: snapshot, alerts (gp_health_alerts), groups (gp_groups' list or null), seen (gp_groups'), wrong (gp_wrong_compute),
// main (gp_groups' main country), ready (gp_ready_evidence; without it no test rule is called ready), rules, lists, role, done
// (gp_cases_done, for the hidden ones).
function gp_cases(array $in) {
	$role = (string)($in['role'] ?? '');
	$rules = (array)($in['rules'] ?? array()); $lists = (array)($in['lists'] ?? array());
	$out = array(); $later = array();
	foreach ((array)($in['wrong'] ?? array()) as $by => $w) {
		$item = gp_blocker_item($by, $rules, $lists);
		if ($item === null && (strncmp($by, 'rule:', 5) === 0 || strncmp($by, 'list:', 5) === 0)) { continue; }   // already off or in test mode
		$paid = (int)($w['paid'] ?? 0);        // confirmed customers: the shop marked their payment
		$sure = $paid || !empty($w['confirmed']);       // else: only basket use, a token and a low score, which a bot can all have
		$count = $paid ? $paid : $w['visitors'];
		$times = $paid ? (int)$w['paid_n'] : $w['n'];
		$key = ($paid ? 'case_paid_' : ($sure ? 'case_wrong_' : 'case_maybe_')) . ($count === 1 ? 'one' : 'many');
		$out[] = array('id' => gp_case_id('wrong', ($paid ? 'paid|' : '') . $by), 'kind' => 'wrong', 'icon' => 'user-check', 'tone' => $sure ? 'bad' : 'warn', 'title' => gp_t($sure ? 'case_wrong_t' : 'case_maybe_t'),
			'text' => sprintf(gp_t($key), gp_blocker_name($by, $rules, $lists), gp_plural($times, 'time'), gp_num($count)),
			'when' => sprintf(gp_t('case_ago'), gp_age($w['last'])), 'href' => 'index.php?r=logs&act=403%2C429&ip=' . rawurlencode(implode(',', array_slice($w['ips'], 0, 5))),
			'data' => $w + array('by' => $by, 'item' => $item));
	}
	if (gp_pages_recognised($in['seen'] ?? null) === false) {
		$out[] = array('id' => 'pages_unknown', 'kind' => 'pages', 'icon' => 'bot', 'tone' => 'warn', 'title' => gp_t('pages_unknown_t'),
			'text' => gp_t('case_pages_x'), 'when' => gp_t('case_24h'), 'href' => 'index.php?r=logs&view=groups', 'data' => array('seen' => $in['seen']));
	}
	$n_groups = 0;
	foreach ((array)($in['groups'] ?? array()) as $g) {
		if (!$g['sus'] || !empty($g['covered']) || gp_group_stopped($g) || $n_groups >= 4 || gp_group_rule_of($g, $rules) !== null) { continue; }
		$n_groups++;
		$cc = ($g['by'] ?? 'net') === 'cc';
		$out[] = array('id' => gp_case_id('group', $g['ua'] . '|' . ($cc ? 'cc:' . $g['cc'] : $g['asn'])), 'kind' => 'group', 'icon' => 'bot', 'tone' => 'bad', 'title' => gp_t('case_scraper_t'),
			'text' => $cc ? sprintf(gp_t('case_scraper_cc_x'), gp_num($g['ips']), gp_cc_name($g['cc']), gp_num($g['nets']), gp_ua_short($g['ua']))
				: sprintf(gp_t('case_scraper_x'), gp_num($g['ips']), gp_ua_short($g['ua']), gp_net_name($g['asn'])),
			'when' => gp_t('case_24h'), 'href' => gp_group_url($g), 'data' => $g + array('main' => (string)($in['main'] ?? ''), 'main_set' => !empty($in['main_set'])));
	}
	foreach (gp_dash_attention((array)($in['alerts'] ?? array()), $role) as $a) {
		list($al, $text, $btn) = $a;
		$href = '';
		foreach ($btn as $b) { if ($b[0] === 'link') { $href = $b[2]; } }
		$crit = ($al['level'] ?? '') === 'critical';
		$words = gp_case_words((string)$al['id']);
		$item = array('id' => 'al_' . (string)$al['id'], 'kind' => 'alert', 'icon' => strncmp((string)$al['id'], 'geo_', 4) === 0 ? 'globe' : 'triangle-alert',
			'tone' => $crit ? 'bad' : 'warn', 'title' => $words !== null ? $words[0] : gp_t($crit ? 'case_health_crit' : 'case_health_warn'),
			'text' => $words !== null ? $words[1] : $text, 'when' => gp_t('case_now'),
			'href' => $href !== '' ? $href : 'index.php?r=dashboard&view=details', 'data' => array('full' => $text, 'crit' => $crit, 'buttons' => $btn));
		if ($crit) { $out[] = $item; } else { $later[] = $item; }
	}
	$f = isset($in['snapshot']['dash']['funnel']['captcha']) ? $in['snapshot']['dash']['funnel']['captcha'] : array();
	if ((int)($f['served'] ?? 0) >= 20 && (int)($f['solved'] ?? 0) === 0) {
		// The funnel counts visitors; the pages and wrong answers are counted per request (when the snapshot covers the same 24 h).
		$kpi = isset($in['snapshot']['kpi']) && (int)($in['snapshot']['kpi']['window_h'] ?? 0) === 24 ? (array)($in['snapshot']['kpi']['cur'] ?? array()) : array();
		$f['pages'] = isset($kpi['captcha_shown']) ? (int)$kpi['captcha_shown'] : null;
		$f['wrong'] = isset($kpi['captcha_failed']) ? (int)$kpi['captcha_failed'] : null;
		$text = $f['pages'] === null ? sprintf(gp_t('case_captcha_x'), gp_num((int)$f['served']))
			: sprintf(gp_t('case_captcha_pages_x'), gp_num((int)$f['served']), gp_num($f['pages']));
		if ($f['wrong'] === 0) { $text .= gp_t('case_captcha_nowrong'); }
		$out[] = array('id' => 'captcha_unsolved', 'kind' => 'captcha', 'icon' => 'puzzle', 'tone' => 'warn', 'title' => gp_t('case_captcha_t'),
			'text' => $text, 'when' => gp_t('case_24h'), 'href' => 'index.php?r=dashboard&view=details#dash-funnel', 'data' => $f);
	}
	// Strong mode: CAPTCHAs solved at scale. The numbers, and the suggestion to block: nothing blocks by itself.
	$scale = (array)($in['scale'] ?? array());
	if ($scale) {
		$s = $scale[0];
		$net = preg_match('/^AS(\d+)$/', $s['net'], $m) && function_exists('gp_net_name') ? gp_net_name((int)$m[1]) : $s['net'];
		$text = sprintf(gp_t('case_scale_x'), gp_num($s['n']), gp_ua_short($s['ua']), $net, gp_num($s['limit']));
		if (count($scale) > 1) { $text .= ' ' . sprintf(gp_t('case_scale_more'), gp_num(count($scale) - 1)); }
		$out[] = array('id' => 'captcha_scale', 'kind' => 'scale', 'icon' => 'puzzle', 'tone' => 'bad', 'title' => gp_t('case_scale_t'),
			'text' => $text, 'when' => gp_t('case_now'), 'href' => 'index.php?r=rules', 'data' => array('groups' => $scale));
	}
	$out = array_merge($out, $later);
	// Test-mode rules and lists that have caught enough to be decided on. "Ready to switch on" only with positive evidence of automation
	// (panel/ready.php); otherwise the case says what is not known and keeping it in test is the choice. One that looks to stop people is a
	// case only when a group case made the rule, so that its follow-up is not lost, or when only a confirmed customer keeps it from being one
	// of the other two (2026.12.35): the case then names them, instead of going away without a word.
	$rd = isset($in['snapshot']['dash']['readiness']) ? $in['snapshot']['dash']['readiness'] : array();
	$ev_all = $in['ready'] ?? null;
	$ready = array();
	foreach (array('rules' => $rules, 'lists' => $lists) as $kind => $items) {
		foreach ($items as $it) {
			$id = (string)($it['id'] ?? '');
			if (empty($it['enabled']) || ($it['mode'] ?? '') === 'enforce' || !isset($rd[$kind])) { continue; }
			$hits = $rd[$kind][$kind === 'lists' ? (($it['type'] ?? '') . ':' . $id) : $id] ?? null;
			if (!is_array($hits)) { continue; }
			$type = $kind === 'lists' ? (string)($it['type'] ?? '') : '';
			$ev = gp_ready_of($ev_all, $kind, $it);
			$lines = gp_ready_lines($hits, $type, $ev);
			$state = $lines['code'];
			$paid = $lines['paid'] > 0;
			if ($state !== 'ready' && $state !== 'unknown' && !($state === 'review' && (($kind === 'rules' && gp_ready_group_rule($it))
				|| ($paid && in_array(gp_dash_ready_hint($hits, $type, array('paid' => 0) + $ev)[0], array('ready', 'unknown'), true))))) { continue; }
			$look = array('ready' => array('toggle-right', 'pur', 'case_ready_t'), 'review' => array('triangle-alert', 'warn', 'case_review_t'),
				'unknown' => array('info', 'pur', $kind === 'lists' ? 'case_unsure_list_t' : 'case_unsure_t'))[$state];
			$ready[] = array('id' => 'ready_' . $kind . '_' . $id, 'kind' => 'ready', 'icon' => $look[0], 'tone' => $look[1], 'title' => gp_t($paid ? 'case_paidrule_t' : $look[2]),
				'text' => $paid ? sprintf(gp_t(($kind === 'lists' ? 'case_paidlist_' : 'case_paidrule_') . ($lines['paid'] === 1 ? 'one' : 'many')), (string)($it['name'] ?? $id), gp_num($lines['paid']))
					: sprintf(gp_t($kind === 'lists' ? 'case_ready_list' : 'case_ready_rule'), (string)($it['name'] ?? $id), gp_num((int)$hits['d7'])),
				'when' => gp_t('case_7d'), 'href' => $kind === 'lists' ? 'index.php?r=iplists' : 'index.php?r=rules',
				'data' => array('of' => $kind, 'item' => $it, 'hits' => $hits, 'state' => $state, 'lines' => $lines), 'd7' => (int)$hits['d7']);
		}
	}
	usort($ready, function ($a, $b) { return (($b['data']['state'] === 'ready') <=> ($a['data']['state'] === 'ready')) ?: ($b['d7'] - $a['d7']); });
	$all = array_merge($out, $ready);
	// 2026.12.36: nothing is asked about what Autopilot handles; it has two alerts of its own (gp_ap_cases).
	if (is_array($in['autopilot'] ?? null)) {
		$t = (int)($in['now'] ?? time());
		if (gp_ap_working($in['autopilot'], $t)) { $all = array_values(array_filter($all, function ($c) use ($in) { return !gp_ap_handles($c, $in['autopilot']); })); }
		$all = array_merge(gp_ap_cases($in['autopilot'], $t), $all);
	}
	$done = (array)($in['done'] ?? array());
	$now = (int)($in['now'] ?? time());
	return array_values(array_filter($all, function ($c) use ($done, $now) { return (int)($done[$c['id']]['hide_until'] ?? 0) <= $now; }));
}

// A problem of the health check as a case: a short title and one plain line, by the alert's id, or null for one without words of its own
// (the alert's own sentence is shown then). Paths, job ids and other details stay on the page the case opens.
function gp_case_words($id) {
	foreach (array('job_failing_' => 'job_fail', 'job_late_' => 'job_late', 'job_skipped_' => 'job_skip', 'job_stuck_' => 'job_stuck', 'job_warning_' => 'job_idle', 'job_never_' => 'job_never') as $prefix => $k) {
		if (strncmp($id, $prefix, strlen($prefix)) !== 0) { continue; }
		$job = substr($id, strlen($prefix));
		$defs = gp_job_defs();
		return array(sprintf(gp_t('cw_' . $k . '_t'), isset($defs[$job]) ? gp_t($defs[$job]['label']) : $job), gp_t('cw_' . $k . '_x'));
	}
	$map = array('exposed' => 'open', 'data_exposed' => 'open_panel', 'redis_down' => 'redis', 'evictable' => 'evict', 'degraded' => 'degraded', 'guard_errors' => 'errors',
		'queue_stuck' => 'queue', 'disk_low' => 'disk', 'over_cap' => 'cap', 'snapshot_missing' => 'nonumbers', 'snapshot_stale' => 'oldnumbers', 'tz_mismatch' => 'tz',
		'clf_ineligible' => 'model', 'captcha_gd' => 'gd', 'overlay_ignored' => 'overlay', 'secret_default' => 'secret', 'salt_default' => 'salt', 'login_global' => 'login');
	$k = $map[$id] ?? '';
	if ($k === '') {
		foreach (array('geo_' => 'geo', 'perm_' => 'perm', 'update_' => 'update', 'iplist_' => 'iplist', 'rules_' => 'rules', 'cron_' => 'cron', 'gv_python' => 'cron', 'captcha_svc_' => 'capsvc', 'captcha_type_off' => 'captype',
			'feed_' => 'feed', 'bot_ranges_' => 'ranges') as $prefix => $kind) {
			if (strncmp($id, $prefix, strlen($prefix)) === 0) { $k = $kind; break; }
		}
	}
	return $k === '' ? null : array(gp_t('cw_' . $k . '_t'), gp_t('cw_' . $k . '_x'));
}

// The case count for the menu, from the last time it was worked out (no page pays for it): 0 when unknown or older than an hour.
function gp_cases_count($role) {
	$c = gp_cases_cache();
	return isset($c[$role]) && time() - (int)$c[$role]['at'] < 3600 ? (int)$c[$role]['n'] : 0;
}
// cases.json in the panel's data folder, the one file of the redesign that is not a cache: the count per role, and under 'done' what was
// decided (id => at, hide_until, title, label, by, by_key (the blocker), steps (to undo it)).
function gp_cases_cache() {
	$p = gv_panel_data_path('cases.json');
	$c = is_file($p) ? json_decode((string)@file_get_contents($p), true) : null;
	return is_array($c) ? $c : array();
}
function gp_cases_write(array $c) {
	$p = gv_panel_data_path('cases.json');
	$tmp = $p . '.' . getmypid() . '.tmp';
	$json = json_encode($c, JSON_INVALID_UTF8_SUBSTITUTE);
	if (!is_string($json) || @file_put_contents($tmp, $json) === false) { return false; }
	@chmod($tmp, 0600);
	if (!@rename($tmp, $p)) { @unlink($tmp); return false; }
	return true;
}
function gp_cases_remember($role, $n) {
	$c = gp_cases_cache();
	$c[(string)$role] = array('n' => (int)$n, 'at' => time());
	gp_cases_write($c);
}
// The decisions of the last 30 days, newest first.
function gp_cases_done() {
	$c = gp_cases_cache();
	$done = isset($c['done']) && is_array($c['done']) ? $c['done'] : array();
	$done = array_filter($done, function ($d) { return is_array($d) && time() - (int)($d['at'] ?? 0) < 30 * 86400; });
	uasort($done, function ($a, $b) { return (int)$b['at'] - (int)$a['at']; });
	return $done;
}
// For gp_wrong_compute: blocker => the time it was last decided (only later requests count again).
function gp_cases_since() {
	$since = array();
	foreach (gp_cases_done() as $d) {
		if (!empty($d['by_key'])) { $since[(string)$d['by_key']] = max((int)($since[(string)$d['by_key']] ?? 0), (int)$d['at']); }
	}
	ksort($since);
	return $since;
}

// ------------------------------------------------------------------ the chart

// The hourly series of the snapshot for the chart: span '24h' (the last 24 full hours, with all requests of the day before) or '7d' (up
// to 168). The hour that is still running is left out: a part of an hour reads as a fall in traffic. array(t => list of timestamps, in,
// stopped (and checked), before (list or empty)). $now is for tests; otherwise the snapshot's own time counts.
function gp_series(array $snapshot, $span, $now = null) {
	$dash = gp_dash_block($snapshot);
	if ($now === null) { $now = isset($snapshot['generated_at']) && is_numeric($snapshot['generated_at']) ? (float)$snapshot['generated_at'] : time(); }
	// The 7-day buckets hold the same hours as the 24 h ones, so both charts and the day-before line come from them.
	$all = !empty($dash['days7']) ? (array)$dash['days7'] : (array)($dash['hours'] ?? array());
	$prev = array(); $full = array();
	foreach ($all as $b) {
		$t = (int)($b['t'] ?? 0);
		$prev[$t] = (int)($b['n'] ?? 0);
		if ($t + 3600 <= $now) { $full[] = $b; }
	}
	if ($span !== '7d') { $full = array_slice($full, -24); }
	$s = array('t' => array(), 'in' => array(), 'stopped' => array(), 'before' => array());
	foreach ($full as $b) {
		$t = (int)($b['t'] ?? 0);
		$stopped = (int)($b['c'] ?? 0) + (int)($b['p'] ?? 0) + (int)($b['b'] ?? 0) + (int)($b['r'] ?? 0);
		$s['t'][] = $t;
		$s['in'][] = max(0, (int)($b['n'] ?? 0) - $stopped);
		$s['stopped'][] = $stopped;
		if ($span !== '7d' && isset($prev[$t - 86400])) { $s['before'][] = $prev[$t - 86400]; }
	}
	if (count($s['before']) !== count($s['t'])) { $s['before'] = array(); }
	return $s;
}

// A smooth path through the points of a series, in a 1000 x 100 box (stretched by the SVG). $max: the value at the top.
function gp_path(array $v, $max) {
	$n = count($v);
	if ($n === 0) { return ''; }
	$x = function ($i) use ($n) { return $n === 1 ? 500 : $i * 1000 / ($n - 1); };
	$y = function ($val) use ($max) { return 100 - ($max > 0 ? min(1, $val / $max) * 100 : 0); };
	$d = sprintf('M%.1F %.2F', $x(0), $y($v[0]));
	for ($i = 1; $i < $n; $i++) {
		// Flat tangents at both ends of each step: the curve never dips below zero or overshoots a peak.
		$dx = ($x($i) - $x($i - 1)) * 0.4;
		$d .= sprintf(' C%.1F %.2F %.1F %.2F %.1F %.2F', $x($i - 1) + $dx, $y($v[$i - 1]), $x($i) - $dx, $y($v[$i]), $x($i), $y($v[$i]));
	}
	return $d;
}
