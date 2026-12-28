<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/../guard/allowance.php';

// The reading allowance (2026.12.42, docs/17-AUTOPILOT.md): the part that needs the logs. The guard counts pages and asks (guard/allowance.php);
// this file, run every minute by the index job, says what it counts against:
//   * how many different product and listing pages the shop's own people open a day (the free part), measured like Autopilot's limit;
//   * who is exempt: confirmed customers, what the owner labelled human or set free here;
//   * who is a price watcher: the same products again on several days, without buying;
//   * at which addresses the visits of one browser overlap, so that only the device counts there; which networks are mobile.
// While the setting is "on" that goes to Redis (gv:alc). In Preview nothing goes there: the same rules are played over the logged days instead.
// The state is allowance.json in the panel's data directory, written under a lock.

define('GP_AL_DAYS', 7);                 // the days a price watcher is looked for in, and the days of the preview
define('GP_AL_SAME_DAYS', 3);            // "the same product" is one it opened on this many of them
define('GP_AL_SAME_MIN', 20);            // a watcher opens at least this many such products ...
define('GP_AL_SAME_MORE', 3);            // ... and this many times what the busiest of the shop's people do ...
define('GP_AL_SAME_SHARE', 0.5);         // ... and on those days they are at least this share of the products it opens
define('GP_AL_KEEP', 2592000);           // a watcher that is not seen any more is forgotten after 30 days; Undo lasts as long
define('GP_AL_PUBLISH_TTL', 172800);     // the job stopped for two days: the guard does nothing any more
define('GP_AL_PUBLISH_MAX', 20000);      // clients in the hash at most (about 2 MB of Redis)
define('GP_AL_ITEMS', 300);              // clients kept per day of the preview
define('GP_AL_NETS', 20);                // shared and mobile addresses kept per day of the preview
define('GP_AL_SCRIPTS', 10);             // the most common addresses that scripts load, for the preview

function gp_al_mode() { return (string)(gp_cfg()['allowance']['mode'] ?? 'preview'); }

// ------------------------------------------------------------------ the state

function gp_al_blank() {
	return array('v' => 1, 'at' => 0, 'heavy' => 0, 'seconds' => 0.0, 'error' => '', 'limits' => null, 'people' => null, 'watch' => array(), 'free' => array(), 'shared' => array(), 'active' => array(),
		'sent' => array('sig' => '', 'at' => 0, 'n' => 0), 'days' => array(), 'scripts' => null, 'methods' => null, 'inapp' => 0);
}
function gp_al_state() {
	$s = gp_derived_read('allowance');
	$s = (is_array($s) ? $s : array()) + gp_al_blank();
	foreach (array('watch', 'free', 'shared', 'active', 'sent', 'days') as $k) { if (!is_array($s[$k])) { $s[$k] = gp_al_blank()[$k]; } }
	return $s;
}
function gp_al_tx(callable $fn) {
	$old = umask(0077);
	$lock = @fopen(gv_panel_data_path('allowance.lock'), 'c');
	umask($old);
	if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) { fclose($lock); } return null; }
	try {
		$st = gp_al_state();
		$r = $fn($st);
		$ok = gp_derived_write('allowance', $st);
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
	return $ok ? ($r === null ? true : $r) : null;
}

// ------------------------------------------------------------------ the page views of the log

// Requests whose address may be a product or listing page, whatever their headers and their method said, for gp_al_row(): what the guard counts (another method than GET only
// with a token: without one it is refused). The sections are asked by the start of the path, so that a day of a busy shop is a few ten thousand rows.
function gp_al_rows_sql($db) {
	return 'SELECT r.id AS id, r.ts AS ts, r.dev AS dev, r.ip_id AS ip_id, r.ua_id AS ua_id, r.asn AS asn, r.tok AS tok, r.act AS act, r.sh AS sh, r.rs AS rs, r.botv AS botv, p.p AS p, r.q AS q, r.m AS m, '
		. (gp_lx_has_aj($db) ? 'r.aj' : 'NULL') . ' AS aj FROM requests r JOIN paths p ON p.path_id = r.path_id';
}
function gp_al_rows_where($db) { return "(r.m = 'GET' OR (r.m != 'HEAD' AND r.tok = 'v')) AND " . gp_al_pages_where(); }
function gp_al_pages_where() {
	$w = array("r.q LIKE '%route%product%'", "p.p LIKE '/index.php/%'");
	foreach (array_unique(array_merge(array(gp_product_section(), gp_category_section()), (array)gp_cfg()['allowance']['listing_sections'])) as $s) {
		if (preg_match('/^[A-Za-z0-9_.-]{1,40}$/', (string)$s)) { $w[] = "p.p LIKE '/" . $s . "%'"; }
	}
	return "r.act NOT IN ('allow_bot', 'allow_preview', 'exempt', 'allow_override') AND (" . implode(' OR ', $w) . ')';
}

// The page of one row: array('product' | 'listing' | '', key), with the guard's own function. A query cut at 100 characters in the log can
// make two long addresses one here; the guard sees the whole.
function gp_al_row(array $r) {
	static $memo = array();
	$k = $r['p'] . '?' . $r['q'];
	if (isset($memo[$k])) { return $memo[$k]; }
	if (count($memo) > 50000) { $memo = array(); }
	parse_str((string)$r['q'], $q);
	return $memo[$k] = gv_al_page((string)$r['p'], $q, gp_cfg());
}

// ------------------------------------------------------------------ what people do

// For each of these devices: the most different listing pages it got on one day and in one week, and the most products it opened on
// GP_AL_SAME_DAYS different days of any seven in a row.
function gp_al_reads($db, array $devs, $from, $to) {
	$day = array(); $week = array(); $same = array();
	$where = gp_al_rows_where($db) . ' AND ' . gp_served_sql();
	foreach (array_chunk(array_map('strval', $devs), 400) as $chunk) {
		$cur = null; $l = array(); $p = array();
		$close = function () use (&$cur, &$l, &$p, &$day, &$week, &$same) {
			if ($cur === null) { return; }
			$wk = array();
			foreach ($l as $d => $set) { $day[$cur] = max($day[$cur] ?? 0, count($set)); $wk[intdiv($d, 7)] = ($wk[intdiv($d, 7)] ?? array()) + $set; }
			foreach ($wk as $set) { $week[$cur] = max($week[$cur] ?? 0, count($set)); }
			$same[$cur] = gp_al_same_max($p);
			$l = array(); $p = array();
		};
		foreach ($db->each(gp_al_rows_sql($db) . ' WHERE r.dev IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND r.id >= ? AND r.id < ? AND ' . $where . ' ORDER BY r.dev, r.id',
			array_merge($chunk, array(gp_ap_id($from), gp_ap_id($to)))) as $r) {
			if ($cur !== (string)$r['dev']) { $close(); $cur = (string)$r['dev']; }
			list($kind, $key) = gp_al_row($r);
			$d = intdiv((int)$r['ts'], 86400000);
			if ($kind === 'listing') { $l[$d][$key] = true; } elseif ($kind === 'product') { $p[$d][$key] = true; }
		}
		$close();
	}
	return array($day, $week, $same);
}

// The most products that were opened on GP_AL_SAME_DAYS days within seven days in a row. $days: day number => product => true. Pure.
function gp_al_same_max(array $days) {
	$best = 0;
	foreach (array_keys($days) as $first) {
		$n = array();
		foreach ($days as $d => $set) { if ($d >= $first && $d < $first + GP_AL_DAYS) { foreach ($set as $k => $x) { $n[$k] = ($n[$k] ?? 0) + 1; } } }
		$best = max($best, count(array_filter($n, function ($c) { return $c >= GP_AL_SAME_DAYS; })));
	}
	return $best;
}

// What the free part and the watcher's number are made of, worked out every 6 hours: at, product (gp_ap_people), listing (the same for listing
// pages), same (array(top, limit): products the busiest people open on 3 of 7 days, and from how many on a client is a watcher; 0 = not known).
function gp_al_people($db, array $set, $now, $old, $ap_people = null) {
	$ttl = is_array($old) && $old['product']['limit'] > 0 && $old['listing']['limit'] > 0 ? GP_AP_PEOPLE_TTL : 3600;
	$sig = md5(json_encode(array(4, gp_product_section(), gp_category_section(), gp_cfg()['allowance']['listing_sections'])));
	if (is_array($old) && ($old['sig'] ?? '') === $sig && $now - (int)$old['at'] < $ttl) { return $old; }
	$product = gp_ap_people($db, $set, $now, is_array($ap_people) ? $ap_people : null);
	$sides = array();
	$of = function (array $devs, $share, $name) use ($db, $now, &$sides) {
		list($day, $week, $same) = gp_al_reads($db, array_slice(array_keys($devs), -GP_AP_PEOPLE_MAX), $now - 30 * 86400, $now);
		sort($same);
		$sides[$name] = gp_ap_side($day, $share);
		return array(gp_ap_limits($day, $week, $share), count($same) >= GP_AP_PEOPLE_MIN ? (int)$same[max(0, (int)ceil($share * count($same)) - 1)] : null);
	};
	$paid = $of($set['devs'], 0.99, 'paid');
	$likely = $paid[0]['n'] >= GP_AP_PEOPLE_SURE ? array(array('n' => 0), null) : $of(gp_ap_likely_people($db, $now - 7 * 86400, $now) + $set['devs'], 0.95, 'likely');
	$top = $paid[1] === null && $likely[1] === null ? null : max((int)$paid[1], (int)$likely[1]);
	return array('at' => $now, 'sig' => $sig, 'product' => $product, 'listing' => gp_ap_limits_pick($paid[0], $likely[0]) + array('sides' => $sides),
		'same' => ($top === null ? array('top' => 0, 'limit' => 0) : array('top' => $top, 'limit' => max(GP_AL_SAME_MIN, GP_AL_SAME_MORE * $top))) + array('all' => gp_al_back($db, $now)));
}

// The free part of both kinds: what was measured, and the owner's cap when that is smaller (0 = no cap). Too few people: 0, nothing is done.
function gp_al_limits(array $people) {
	$c = gp_cfg()['allowance'];
	return array('product' => (int)gp_ap_capped($people['product'], $c['free_products'])['limit'], 'listing' => (int)gp_ap_capped($people['listing'], $c['free_listings'])['limit']);
}

// On whom the free part was measured, in words: one line for the confirmed customers and one for the likely people (none = not known: worked out
// before 2026.12.43). $sides: gp_ap_side() of 'paid' and 'likely'.
function gp_al_side_words(array $sides, $kind) {
	$out = array();
	foreach (array('paid', 'likely') as $k) {
		if (empty($sides[$k]['n'])) { continue; }
		$x = $sides[$k];
		$out[] = sprintf(gp_t('al_side_' . $kind . '_' . $k), gp_num($x['n']), gp_num($x['top']), gp_num($x['more']), gp_num($x['max'])) . (isset($x['was']) ? ' ' . sprintf(gp_t('al_side_was'), gp_num($x['was'])) : '');
	}
	return $out;
}

// How many of ALL visitors (devices) of the last seven days came back to the same products on GP_AL_SAME_DAYS days: 'number of products' =>
// devices, for the owner to see where people end and watchers begin. It decides nothing. The 5,000 devices with the most page views at most.
function gp_al_back($db, $now) {
	$devs = $db->all('SELECT r.dev AS dev FROM requests r JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND r.id < ? AND r.dev IS NOT NULL AND ' . gp_al_rows_where($db)
		. ' GROUP BY r.dev HAVING COUNT(*) >= ? AND COUNT(DISTINCT r.ts / 86400000) >= ' . (GP_AL_SAME_DAYS - 1) . ' ORDER BY COUNT(*) DESC LIMIT 5000', array(gp_ap_id($now - GP_AL_DAYS * 86400), gp_ap_id($now + 60), 5 * GP_AL_SAME_DAYS));
	$same = gp_al_reads($db, array_column($devs, 'dev'), $now - GP_AL_DAYS * 86400, $now + 60)[2];
	$out = array();
	foreach (array(5, 10, GP_AL_SAME_MIN) as $n) { $out[$n] = count(array_filter($same, function ($x) use ($n) { return $x >= $n; })); }
	return $out;
}

// Whether a User-Agent is the browser inside an Android app: the one that sends the app's package name as X-Requested-With. The WebView says
// "; wv)" or "Version/4.0 Chrome/"; an app that calls itself plain Chrome cannot be told from Chrome. Pure.
function gp_al_app_browser($ua) {
	return strpos((string)$ua, 'Android') !== false && (strpos((string)$ua, '; wv)') !== false || preg_match('~\bVersion/\d+\.\d+ Chrome/~', (string)$ua) || gp_ua_inapp($ua) !== '');
}

// Product and listing pages of the last seven days that nobody opened as a page, because they count too. $what 'scripts': loaded by a script (AJAX,
// fetch(): the logged flag aj), which the shop's own pages may do (more products, quick view, prefetch). 'methods': answered to another method
// than GET and HEAD. array(at, n, visitors, busiest (requests of the one with the most), bare (how many had no valid token), methods => name => requests,
// product and listing => array(requests, different pages), top => list(address, kind, requests, visitors)); null: the log has no such flag yet.
// Only what was served counts (2026.12.43); 'scripts' returns how many requests did not get the page (blocked, or sent to a check) as 'refused'.
// Bots are in neither number: verified ones, also in their requests a block or a list answered before the guard verified them (the same address and
// browser), and whoever uses the name of a crawler the guard can verify and was not found out as fake, as in Autopilot.
// $since: from when on the guard logs the page views of in-app browsers as page views (2026.12.43). Before, the flag says "script" for them:
// 'scripts' leaves out the ones that show it in their User-Agent and returns apps => array(requests, visitors) and since.
function gp_al_calls($db, $now, $what, $since = 0) {
	if ($what === 'scripts' && !gp_lx_has_aj($db)) { return null; }
	$args = array(gp_ap_id($now - GP_AL_DAYS * 86400), gp_ap_id($now + 60));
	$good = array();
	foreach ($db->each("SELECT DISTINCT ip_id, ua_id FROM requests WHERE id >= ? AND id < ? AND (botv = 'ok' OR act = 'allow_bot')", $args) as $r) { $good[$r['ip_id'] . ':' . $r['ua_id']] = true; }
	$refused = 0; $uas = array();
	$ua = function ($u) use ($db, &$uas) {                                                       // array(a crawler's name, the browser inside an app)
		if (!isset($uas[$u])) { $x = (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array($u)); $uas[$u] = array(gp_ap_claims_crawler($x), gp_al_app_browser($x)); }
		return $uas[$u];
	};
	$which = $what === 'scripts' ? "r.aj = 1 AND r.m = 'GET'" : "r.m NOT IN ('GET', 'HEAD') AND " . gp_served_sql();       // served: not the answers to a check, which are POSTs to the page they are on
	$apps = array(0, array());
	$who = array(); $kinds = array('product' => array(0, array()), 'listing' => array(0, array())); $at = array(); $n = 0; $bare = 0; $methods = array();
	foreach ($db->each(gp_al_rows_sql($db) . ' WHERE r.id >= ? AND r.id < ? AND ' . $which . ' AND ' . gp_al_pages_where() . " AND COALESCE(r.botv, '') != 'ok' LIMIT 1000000", $args) as $r) {
		if (isset($good[$r['ip_id'] . ':' . $r['ua_id']]) || ((string)$r['botv'] !== 'bad' && $ua((int)$r['ua_id'])[0])) { continue; }
		list($kind, $key) = gp_al_row($r);
		if ($kind === '') { continue; }
		$w = (string)$r['dev'] !== '' ? (string)$r['dev'] : $r['ip_id'] . ':' . $r['ua_id'];
		if (!gp_served((string)$r['act'], $r['sh'])) { $refused++; continue; }
		if ($what === 'scripts' && (int)$r['ts'] < $since * 1000) {
			if ($ua((int)$r['ua_id'])[1]) { $apps[0]++; $apps[1][$w] = true; continue; }
		}
		$n++; $who[$w] = ($who[$w] ?? 0) + 1;
		if ((string)$r['tok'] !== 'v') { $bare++; }
		$methods[(string)$r['m']] = ($methods[(string)$r['m']] ?? 0) + 1;
		$kinds[$kind][0]++; $kinds[$kind][1][$key] = true;
		if (!isset($at[$key])) { if (count($at) >= 100000) { continue; } $at[$key] = array($r['p'] . ((string)$r['q'] !== '' ? '?' . $r['q'] : ''), $kind, 0, array()); }
		$at[$key][2]++; $at[$key][3][$w] = true;
	}
	usort($at, function ($a, $b) { return array(count($b[3]), $b[2]) <=> array(count($a[3]), $a[2]); });
	arsort($methods);
	return ($what === 'scripts' ? array('apps' => array($apps[0], count($apps[1])), 'since' => (int)$since, 'refused' => $refused) : array()) + array('at' => $now, 'n' => $n, 'visitors' => count($who), 'busiest' => $who ? max($who) : 0, 'bare' => $bare, 'methods' => array_slice($methods, 0, GP_AL_SCRIPTS, true),
		'product' => array($kinds['product'][0], count($kinds['product'][1])), 'listing' => array($kinds['listing'][0], count($kinds['listing'][1])),
		'top' => array_map(function ($a) { return array(substr($a[0], 0, 200), $a[1], $a[2], count($a[3])); }, array_slice($at, 0, GP_AL_SCRIPTS)));
}

// ------------------------------------------------------------------ price watchers

// Whether one client's product pages of up to seven days are a watcher's. $days: 'Ymd' => product => true. Null, or array(same (products
// opened on GP_AL_SAME_DAYS days or more), days => 'Ymd' => array(of those, all)). Pure.
function gp_al_watcher(array $days, $limit) {
	if ($limit <= 0 || count($days) < GP_AL_SAME_DAYS) { return null; }
	$n = array();
	foreach ($days as $set) { foreach ($set as $k => $x) { $n[$k] = ($n[$k] ?? 0) + 1; } }
	$core = array_filter($n, function ($c) { return $c >= GP_AL_SAME_DAYS; });
	if (count($core) < $limit) { return null; }
	$out = array(); $on = 0;
	ksort($days);
	foreach ($days as $d => $set) {
		$c = count(array_intersect_key($set, $core));
		$out[$d] = array($c, count($set));
		if ($c >= GP_AL_SAME_SHARE * count($set)) { $on++; }
	}
	return $on >= GP_AL_SAME_DAYS ? array('same' => count($core), 'days' => $out) : null;
}

// The watchers among the clients of [$from, $to): id => array(same, days, dev, ip, ua, asn, last). A client is a device, or one browser on one
// address (not a shared or mobile one). What it asked for counts, also when it did not get the page: a watcher that is stopped after ten
// products still asks for the others. $skip(id): who is exempt.
function gp_al_watchers($db, $from, $to, $limit, array $shared, callable $skip) {
	$out = array();
	if ($limit <= 0) { return $out; }
	$a = gp_ap_id($from); $b = gp_ap_id($to);
	$where = gp_al_rows_where($db) . " AND COALESCE(r.botv, '') != 'ok'";
	$min = GP_AL_SAME_DAYS * $limit;                 // so many product page views at least
	foreach (array('dev' => 'r.dev', 'browser' => 'r.ip_id, r.ua_id') as $kind => $by) {
		$found = $db->all('SELECT r.dev AS dev, r.ip_id AS ip_id, r.ua_id AS ua_id FROM requests r JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND r.id < ? AND ' . $where
			. ($kind === 'dev' ? ' AND r.dev IS NOT NULL' : '') . " GROUP BY $by HAVING COUNT(*) >= ? AND COUNT(DISTINCT r.ts / 86400000) >= " . (GP_AL_SAME_DAYS - 1) . ' ORDER BY COUNT(*) DESC LIMIT 2000', array($a, $b, $min));
		foreach ($found as $c) {
			$days = array(); $last = null;
			foreach ($db->each(gp_al_rows_sql($db) . ' WHERE ' . ($kind === 'dev' ? 'r.dev = ?' : 'r.ip_id = ? AND r.ua_id = ?') . ' AND r.id >= ? AND r.id < ? AND ' . $where . ' ORDER BY r.id',
				array_merge($kind === 'dev' ? array((string)$c['dev']) : array((int)$c['ip_id'], (int)$c['ua_id']), array($a, $b))) as $r) {
				if (strpos((string)$r['rs'], 'IPL_ALLOW:') !== false && strpos((string)$r['rs'], 'SH_IPL_ALLOW:') === false) { continue; }
				$last = $r;
				list($k, $key) = gp_al_row($r);
				if ($k === 'product') { $days[date('Ymd', intdiv((int)$r['ts'], 1000))][$key] = true; }
			}
			$w = $last === null ? null : gp_al_watcher($days, $limit);
			if ($w === null) { continue; }
			$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$last['ip_id']));
			$ua = (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$last['ua_id']));
			$asn = (int)$last['asn'] ?: (int)gv_geo_asn($ip, true);
			$bid = gv_al_browser(gv_ip_net($ip), $ua);
			$id = $kind === 'dev' ? (string)$c['dev'] : $bid;
			if ($kind === 'browser' && (isset($shared[$bid]) || $asn <= 0 || gp_ap_net_kind($asn, $ip) === 'mobile')) { continue; }
			if ($skip($id) || $skip($bid) || gp_ap_claims_crawler($ua)) { continue; }
			$out[$id] = $w + array('dev' => $kind === 'dev' ? $id : '', 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'last' => intdiv((int)$last['ts'], 1000));
		}
	}
	return $out;
}

// The browsers on one address whose visitors overlap: 'b...' => true. The same test as for a scraper that drops its cookies (gp_ap_overlap),
// day by day. Only where enough was read for it to matter ($least requests on that day).
function gp_al_shared($db, $from, $to, $least) {
	$out = array(); $cur = null; $span = array(); $n = 0;
	$ids = array();
	$close = function () use (&$cur, &$span, &$n, &$ids, $least) { if ($cur !== null && $n >= $least && count($span) > 1 && gp_ap_overlap($span)) { $ids[$cur[0] . ':' . $cur[1]] = $cur; } $span = array(); $n = 0; };
	$off = (int)date('Z', $to) * 1000;
	foreach ($db->each("SELECT ip_id, ua_id, (ts + $off) / 86400000 AS d, dev, MIN(ts) AS a, MAX(ts) AS b, COUNT(*) AS n FROM requests WHERE id >= ? AND id < ? AND dev IS NOT NULL AND tok = 'v'
			GROUP BY ip_id, ua_id, d, dev ORDER BY ip_id, ua_id, d, a", array(gp_ap_id($from), gp_ap_id($to))) as $r) {
		$k = array((int)$r['ip_id'], (int)$r['ua_id'], (int)$r['d']);
		if ($cur !== $k) { $close(); $cur = $k; }
		$span[(string)$r['dev']] = array((int)$r['a'], (int)$r['b']);
		$n += (int)$r['n'];
	}
	$close();
	foreach ($ids as $x) { $out[gv_al_browser(gv_ip_net((string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($x[0]))), (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array($x[1])))] = true; }
	return $out;
}

// ------------------------------------------------------------------ who is exempt

// The clients the allowance never touches: id => since when (unix time). Confirmed customers: the device for as long as the payment is
// remembered (30 days), the browser on the address they paid from for 7 days. What the owner labelled human, and what they set free here.
// The bypass list, allowlists, allow overrides, staff and verified crawlers never get as far: the guard lets them in before.
function gp_al_exempt($db, array $marks, array $set, array $free, $now) {
	$out = array();
	foreach ($marks as $m) {
		if (($m['who'] ?? '') !== 'browser') { continue; }
		$t = (int)$m['ts'];
		if ((string)$m['dev'] !== '') { $out[(string)$m['dev']] = min($out[(string)$m['dev']] ?? $t, $t); }
		if ((string)$m['ip'] !== '') {
			foreach (array_keys($set['owner'][$m['ip'] . "\0" . $m['ua']] ?? array()) as $d) { $out[(string)$d] = min($out[(string)$d] ?? $t, $t); }
			if ($now - $t < 7 * 86400) { $b = gv_al_browser(gv_ip_net((string)$m['ip']), (string)$m['ua']); $out[$b] = min($out[$b] ?? $t, $t); }
		}
	}
	foreach (gp_gt_read(true) as $id => $label) {
		if ($label !== 0) { continue; }
		if (filter_var((string)$id, FILTER_VALIDATE_IP) === false) { $out[(string)$id] = 0; continue; }
		foreach ($db->all('SELECT DISTINCT r.dev AS dev, u.ua AS ua FROM requests r JOIN ua u ON u.ua_id = r.ua_id WHERE r.ip_id = (SELECT ip_id FROM ips WHERE ip = ?) AND r.id >= ? LIMIT 500',
			array((string)$id, gp_ap_id($now - 7 * 86400))) as $r) {
			$out[gv_al_browser(gv_ip_net((string)$id), (string)$r['ua'])] = 0;
			if ((string)$r['dev'] !== '') { $out[(string)$r['dev']] = 0; }
		}
	}
	foreach ($free as $id => $x) { if ((int)$x['until'] > $now) { $out[(string)$id] = 0; } }
	return $out;
}

// ------------------------------------------------------------------ what the guard gets

function gp_al_fields(array $s, array $exempt) {
	$h = array('_l' => (int)($s['limits']['product'] ?? 0) . '|' . (int)($s['limits']['listing'] ?? 0));
	foreach (gp_asn_kinds() as $asn => $k) { if ($k[0] === 'mobile') { $h['a' . (int)$asn] = 'm'; } }
	foreach (gp_mobile_asns() as $asn => $x) { $h['a' . (int)$asn] = 'm'; }
	foreach ($s['shared'] as $id => $x) { $h[$id] = 's'; }
	foreach ($s['watch'] as $id => $w) { $h[$id] = 'w'; }
	foreach ($exempt as $id => $t) { $h[$id] = 'x'; }         // last: an exemption wins
	return array_slice($h, 0, GP_AL_PUBLISH_MAX, true);
}

// Write the hash in one step (a new key, renamed over the old one), when it changed, once an hour, or when Redis lost it. Null: Redis did not answer.
function gp_al_publish(array $s, array $exempt, $now) {
	$conn = gp_redis();
	if (!$conn) { return null; }
	$h = gp_al_fields($s, $exempt);
	$sig = md5((string)json_encode($h));
	if ($s['sent']['sig'] === $sig && $now - (int)$s['sent']['at'] < 3600 && gv_redis_cmd($conn, array('EXISTS', gv_key('alc'))) === 1) { return $s['sent']; }
	$tmp = gv_key('alc:new');
	$cmds = array(array('DEL', $tmp));
	foreach (array_chunk($h, 500, true) as $part) { $c = array('HSET', $tmp); foreach ($part as $k => $v) { $c[] = (string)$k; $c[] = $v; } $cmds[] = $c; }
	$cmds[] = array('EXPIRE', $tmp, (string)GP_AL_PUBLISH_TTL);
	$cmds[] = array('RENAME', $tmp, gv_key('alc'));
	$r = gv_redis_pipeline($conn, $cmds);
	if (!is_array($r) || end($r) !== 'OK') { return null; }
	return array('sig' => $sig, 'at' => $now, 'n' => count($h));
}

// ------------------------------------------------------------------ the preview

// The rules played over the page views of one day: whom it would have asked and stopped. Every CAPTCHA counts as solved (the hardest case: a
// person or a bot that solves all). $exempt: id => since when; a customer is exempt only from the payment on, as in real life. At a shared address
// a device is new when the log has nothing of it before this day (the guard reads that from the date in its token).
// Returns array(clients (read a product or listing page), asked, stopped, items, nets (the shared and mobile addresses with the most pages)).
function gp_al_play($db, $from, $to, array $limits, array $watch, array $shared, array $exempt) {
	$packs = gv_al_packs(gp_cfg());
	$small = array('product' => (int)gp_cfg()['allowance']['watcher_products'], 'listing' => (int)gp_cfg()['allowance']['watcher_listings']);
	$ids = array(); $sets = array(); $solves = array(); $people = array(); $pool = array(); $marks = array(); $nets = array(); $known = array();
	$old = function ($dev) use ($db, $from, &$known) { return $known[$dev] ?? ($known[$dev] = $db->one('SELECT 1 AS x FROM requests WHERE dev = ? AND id < ? LIMIT 1', array($dev, gp_ap_id($from))) !== null); };
	foreach ($db->each(gp_al_rows_sql($db) . ' WHERE r.id >= ? AND r.id < ? AND ' . gp_al_rows_where($db) . " AND COALESCE(r.botv, '') != 'ok' AND " . gp_served_sql() . ' ORDER BY r.id', array(gp_ap_id($from), gp_ap_id($to))) as $r) {
		$rs = (string)$r['rs'];
		if ($rs !== '' && (strpos($rs, "\x1fIPL_ALLOW:") !== false || strpos($rs, "\x1fSTAFF") !== false)) { continue; }
		list($kind, $key) = gp_al_row($r);
		if ($kind === '') { continue; }
		$k = $r['ip_id'] . ':' . $r['ua_id'];
		if (!isset($ids[$k])) {
			$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$r['ip_id']));
			$ua = (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$r['ua_id']));
			$asn = (int)$r['asn'] ?: (int)gv_geo_asn($ip, true);
			$b = gv_al_browser(gv_ip_net($ip), $ua);
			$net = $asn <= 0 ? '' : (gp_ap_net_kind($asn, $ip) === 'mobile' ? 'mobile' : (isset($shared[$b]) ? 'shared' : 'one'));
			$ids[$k] = array($net === 'one' ? $b : '', $ip, $ua, $asn, $b, $net);
		}
		list($b, $ip, $ua, $asn, $bx, $net) = $ids[$k];
		$dev = (string)$r['dev'];
		$t = intdiv((int)$r['ts'], 1000);
		$cl = array_values(array_filter(array($dev, $b), 'strlen'));
		$who = $dev !== '' ? $dev : $bx;
		if (!isset($people[$who])) { $people[$who] = array('id' => $who, 'dev' => $dev, 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'product' => array(), 'listing' => array(), 'asked' => 0, 'refused' => array(), 'watch' => false, 'first' => 0); }
		$people[$who][$kind][$key] = true;
		if ($net === 'shared' || $net === 'mobile') {
			if (!isset($nets[$bx])) { $nets[$bx] = array('id' => $bx, 'dev' => '', 'ip' => $ip, 'ua' => $ua, 'asn' => $asn, 'net' => $net, 'ids' => array((int)$r['ip_id'], (int)$r['ua_id']), 'cookies' => array(), 'product' => array(), 'listing' => array(), 'asked' => 0); }
			$nets[$bx][$kind][$key] = true;
			if ($dev !== '') { $nets[$bx]['cookies'][$dev] = true; }
		}
		if (!$cl || (isset($exempt[$dev]) && $exempt[$dev] <= $t) || (isset($exempt[$bx]) && $exempt[$bx] <= $t)) { continue; }
		if ($limits[$kind] <= 0) { continue; }
		$own = $limits[$kind]; $had = count($sets[$dev][$kind] ?? array());
		$new = $net === 'shared' && $dev !== '' && !$old($dev);
		$over = $new && count($pool[$bx][$kind] ?? array()) >= $limits[$kind] * max(1, (int)gp_cfg()['allowance']['pool']);
		if ($over) { $own = $marks[$dev][$kind] = gv_al_free($had, $own, $marks[$dev][$kind] ?? null); }
		while (true) {
			$v = 'ok';
			foreach ($cl as $c) {
				$x = gv_al_judge(count($sets[$c][$kind] ?? array()), isset($sets[$c][$kind][$key]), $solves[$c] ?? 0, isset($watch[$c]) ? 'w' : '', $c === $dev && !isset($watch[$c]) ? $own : $limits[$kind], $small[$kind], $packs);
				if ($x !== 'ok' && ($v === 'ok' || $v === 'ask')) { $v = $x; }
			}
			if ($v !== 'ask') { break; }
			foreach ($cl as $c) { $solves[$c] = ($solves[$c] ?? 0) + 1; }
			$people[$who]['asked']++;
			if (isset($nets[$bx])) { $nets[$bx]['asked']++; }
			if (!$people[$who]['first']) { $people[$who]['first'] = $t; }
		}
		if ($v === 'ok') {
			if ($new && !$over && $had < $limits[$kind] && !isset($sets[$dev][$kind][$key])) { $pool[$bx][$kind][$key] = true; }
			foreach ($cl as $c) { $sets[$c][$kind][$key] = true; }
		}
		else { $people[$who]['refused'][$key] = true; if ($v === 'watch') { $people[$who]['watch'] = true; } if (!$people[$who]['first']) { $people[$who]['first'] = $t; } }
	}
	$met = array_filter($people, function ($p) { return $p['asked'] || $p['refused']; });
	usort($met, function ($a, $b) { return array(count($b['refused']), $b['asked']) <=> array(count($a['refused']), $a['asked']); });
	$out = array('clients' => count($people), 'asked' => count(array_filter($met, function ($p) { return $p['asked'] > 0; })), 'stopped' => count(array_filter($met, function ($p) { return (bool)$p['refused']; })),
		'basket' => 0, 'paid' => 0, 'items' => array(), 'nets' => array());
	usort($nets, function ($a, $b) { return count($b['product']) + count($b['listing']) <=> count($a['product']) + count($a['listing']); });
	foreach (array_slice($nets, 0, GP_AL_NETS) as $x) {
		$x['new'] = count(array_filter(array_keys($x['cookies']), function ($d) use ($old) { return !$old((string)$d); }));
		foreach (array('cookies', 'product', 'listing') as $k) { $x[$k] = count($x[$k]); }
		$x['solved'] = (int)$db->val("SELECT COUNT(*) FROM requests WHERE ip_id = ? AND ua_id = ? AND id >= ? AND id < ? AND cap = 'ok'", array_merge($x['ids'], array(gp_ap_id($from), gp_ap_id($to))));
		unset($x['ids']);
		$out['nets'][] = array('day' => date('Ymd', $from)) + $x;
	}
	foreach ($met as $p) {
		$p['day'] = date('Ymd', $from);
		foreach (array('product', 'listing', 'refused') as $k) { $p[$k] = count($p[$k]); }
		list($p['basket'], $p['added']) = gp_al_basket($db, $p, $from, $to);
		$p['paid'] = isset($exempt[$p['id']]) && $exempt[$p['id']] > 0;
		if ($p['basket']) { $out['basket']++; }
		if ($p['paid']) { $out['paid']++; }
		$p['same'] = $watch[$p['id']] ?? ($watch[gv_al_browser(gv_ip_net($p['ip']), $p['ua'])] ?? null);
		if (is_array($p['same'])) { $p['same'] = array('same' => $p['same']['same'], 'days' => $p['same']['days']); }
		if (count($out['items']) < GP_AL_ITEMS) { $out['items'][] = $p; }
	}
	return $out;
}

// How often a client put something in the basket, and how many different products (null = not known: the log has the product number since 2026.12.42).
function gp_al_basket($db, array $p, $from, $to) {
	$bp = gp_lx_has($db, 'bp') ? 'r.bp' : 'NULL';
	$n = 0; $ids = array(); $known = false;
	foreach ($db->each("SELECT p.p AS p, r.q AS q, $bp AS bp FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE "
		. ($p['dev'] !== '' ? 'r.dev = ?' : 'r.dev IS NULL AND r.ip_id = (SELECT ip_id FROM ips WHERE ip = ?) AND r.ua_id = (SELECT ua_id FROM ua WHERE ua = ?)')
		. " AND r.id >= ? AND r.id < ? AND (r.q LIKE '%cart%' OR r.q LIKE '%basket%' OR p.p LIKE '%cart%' OR p.p LIKE '%basket%')",
		array_merge($p['dev'] !== '' ? array($p['dev']) : array($p['ip'], $p['ua']), array(gp_ap_id($from), gp_ap_id($to)))) as $r) {
		if (!gp_cart_add($r['p'], $r['q'])) { continue; }
		$n++;
		if ((string)$r['bp'] !== '') { $ids[$r['bp']] = true; $known = true; }
	}
	return array($n, $known ? count($ids) : ($n ? null : 0));
}

// ------------------------------------------------------------------ what it does now

// While "on": the clients it asked or stopped in the last 24 hours, from the reasons in the log.
function gp_al_active($db, array $s, $now) {
	$out = array();
	foreach ($db->all("SELECT r.dev AS dev, r.ip_id AS ip_id, r.ua_id AS ua_id, MAX(r.asn) AS asn, SUM(r.rs LIKE '%READ_ASK%' AND r.rs NOT LIKE '%CAPT_NEEDED%') AS asked, SUM(r.rs LIKE '%READ_ASK%' AND r.rs LIKE '%CAPT_NEEDED%') AS calls, SUM(r.rs LIKE '%READ_STOP%') AS stopped, SUM(r.rs LIKE '%READ_WATCH%') AS watched, MAX(r.ts) AS last
			FROM requests r WHERE r.id >= ? AND r.act IN ('challenge', '429') AND r.rs LIKE '%READ!_%' ESCAPE '!' GROUP BY r.dev, r.ip_id, r.ua_id ORDER BY MAX(r.ts) DESC LIMIT " . GP_AL_ITEMS, array(gp_ap_id($now - 86400))) as $r) {
		$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$r['ip_id']));
		$ua = (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$r['ua_id']));
		$b = gv_al_browser(gv_ip_net($ip), $ua);
		$id = (string)$r['dev'] !== '' ? (string)$r['dev'] : $b;
		$w = $s['watch'][$id] ?? ($s['watch'][$b] ?? null);
		$p = array('id' => $id, 'dev' => (string)$r['dev'], 'ip' => $ip, 'ua' => $ua);
		$rows = array('product' => array(), 'listing' => array());
		foreach ($db->each(gp_al_rows_sql($db) . ' WHERE ' . ($p['dev'] !== '' ? 'r.dev = ?' : 'r.dev IS NULL AND r.ip_id = ? AND r.ua_id = ?') . ' AND r.id >= ? AND ' . gp_al_rows_where($db) . ' AND ' . gp_served_sql(),
			array_merge($p['dev'] !== '' ? array($p['dev']) : array((int)$r['ip_id'], (int)$r['ua_id']), array(gp_ap_id($now - 86400)))) as $x) {
			list($kind, $key) = gp_al_row($x);
			if ($kind !== '') { $rows[$kind][$key] = true; }
		}
		list($basket, $added) = gp_al_basket($db, $p, $now - 86400, $now + 60);
		$solved = (int)$db->val("SELECT COUNT(*) FROM requests WHERE id >= ? AND ip_id = ? AND ua_id = ? AND cap = 'ok' AND " . ($p['dev'] !== '' ? 'dev = ?' : 'dev IS NULL'),
			array_merge(array(gp_ap_id($now - 86400), (int)$r['ip_id'], (int)$r['ua_id']), $p['dev'] !== '' ? array($p['dev']) : array()));
		$out[] = $p + array('asn' => (int)$r['asn'], 'asked' => (int)$r['asked'], 'solved' => $solved, 'refused' => (int)$r['calls'] + (int)$r['stopped'] + (int)$r['watched'], 'stop' => (int)$r['stopped'] + (int)$r['watched'] > 0, 'watch' => (int)$r['watched'] > 0,
			'last' => intdiv((int)$r['last'], 1000), 'product' => count($rows['product']), 'listing' => count($rows['listing']), 'basket' => $basket, 'added' => $added,
			'same' => $w === null ? null : array('same' => $w['same'], 'days' => $w['days']));
	}
	return $out;
}

// ------------------------------------------------------------------ the run

// One run of the background job, every minute. The heavy parts wait GP_GROUPS_TTL (10 minutes); who has just paid reaches the guard with every
// run. Returns array(did (words), error, seconds).
function gp_al_run(array $lx, $now = null) {
	$t0 = microtime(true);
	$now = $now === null ? time() : (int)$now;
	$out = array('did' => array(), 'error' => '', 'seconds' => 0.0);
	$mode = gp_al_mode();
	if (($lx['mode'] ?? '') !== 'index' || $mode === 'off') { return $out; }
	try {
		$db = $lx['db'];
		$st = gp_al_state();
		$m = gp_marks($now, 10.0);
		$set = gp_marks_set($m['marks'], $db);
		$free = array_filter($st['free'], function ($x) use ($now) { return (int)$x['until'] > $now; });
		$exempt = gp_al_exempt($db, $m['marks'], $set, $free, $now);
		$new = array();
		if (!$st['inapp']) { $st['inapp'] = $new['inapp'] = $now; $st['scripts'] = $new['scripts'] = null; }           // the first run of 2026.12.43: the update brought the guard and this file together
		if ($now - (int)$st['heavy'] >= GP_GROUPS_TTL) {
			$new['people'] = gp_al_people($db, $set, $now, $st['people'], gp_ap_state()['people']);
			$new['limits'] = gp_al_limits($new['people']);
			$least = max(1, intdiv(min(array_filter($new['limits']) ?: array(2)), 2));
			$new['shared'] = gp_al_shared($db, $now - GP_AL_DAYS * 86400, $now + 60, $least);
			$first = strtotime('-' . (GP_AL_DAYS - 1) . ' day', strtotime('today', $now));
			$found = gp_al_watchers($db, $first, $now + 60, $new['people']['same']['limit'], $new['shared'], function ($id) use ($exempt) { return isset($exempt[$id]); });
			// One that is not seen any more stays a watcher for 30 days: it cannot show itself while it stays away.
			$new['watch'] = $found + array_filter($st['watch'], function ($w) use ($now) { return $now - (int)$w['last'] < GP_AL_KEEP; });
			foreach (array_keys($new['watch']) as $id) { if (isset($exempt[$id]) || isset($new['shared'][$id])) { unset($new['watch'][$id]); } }      // a shared address is no watcher
			if ($mode === 'preview') { foreach (array('scripts', 'methods') as $k) { if ($now - (int)($st[$k]['at'] ?? 0) >= 3600) { $new[$k] = gp_al_calls($db, $now, $k, (int)$st['inapp']); } } }
			uasort($new['watch'], function ($a, $b) { return $b['same'] <=> $a['same']; });
			$new['heavy'] = $now;
			$new['active'] = $mode === 'on' ? gp_al_active($db, $new + $st, $now) : array();
			$out['did'][] = count($new['watch']) . ' price watchers';
		}
		if (!isset($new['limits']) && is_array($st['people']) && ($l = gp_al_limits($st['people'])) !== $st['limits']) { $new['limits'] = $l; }        // a changed cap counts with the next run
		if ($mode === 'preview') {
			$days = gp_al_preview_step($lx, $new + $st, $m['marks'], $set, $free, $now);
			if ($days !== null) { $new['days'] = $days[1]; $out['did'][] = 'preview: ' . $days[0]; }
		} else {
			$new['sent'] = gp_al_publish($new + $st, $exempt, $now);
			if ($new['sent'] === null) { unset($new['sent']); $out['error'] = 'Redis did not answer'; }
			elseif ($new['sent'] !== $st['sent']) { $out['did'][] = $new['sent']['n'] . ' entries for the guard'; } else { unset($new['sent']); }
		}
		if ($new || $out['error'] !== $st['error']) {
			$sec = round(microtime(true) - $t0, 2);
			if (gp_al_tx(function (&$s) use ($new, $now, $out, $sec) {
				foreach ($new as $k => $v) { $s[$k] = $v; }
				$s['free'] = array_filter($s['free'], function ($x) use ($now) { return (int)$x['until'] > $now; });
				$s['at'] = $now; $s['error'] = $out['error'];
				if (isset($new['heavy'])) { $s['seconds'] = $sec; }
			}) === null) { $out['error'] = 'cannot write ' . gv_panel_data_path('allowance.json'); }
		}
	} catch (\Throwable $e) {
		$out['error'] = substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
		gp_al_tx(function (&$s) use ($out) { $s['error'] = $out['error']; });
	}
	$out['seconds'] = round(microtime(true) - $t0, 2);
	return $out;
}

// One day of the preview per run: today again with every new count, the six days before once each. Null: nothing to do; else array(what, days).
function gp_al_preview_step(array $lx, array $s, array $marks, array $set, array $free, $now) {
	$db = $lx['db'];
	if (!is_array($s['limits']) || ($s['limits']['product'] <= 0 && $s['limits']['listing'] <= 0)) { return null; }
	$sig = md5((string)json_encode(array(3, gp_cfg()['allowance'], gp_product_section(), gp_category_section(), array_keys($free))));
	$days = array_filter($s['days'], function ($d) use ($sig) { return ($d['sig'] ?? '') === $sig; });
	$today = date('Ymd', $now);
	$want = array($today);
	for ($i = 1; $i < GP_AL_DAYS; $i++) { $want[] = date('Ymd', strtotime('-' . $i . ' day', $now)); }
	$days = array_intersect_key($days, array_flip($want));
	$do = null;
	foreach ($want as $d) {
		if ($d < (string)$lx['scope_from']) { continue; }
		// Today, and yesterday until it was counted after it ended.
		if (!isset($days[$d]) || ($d === $today && (int)$days[$d]['at'] < (int)$s['heavy']) || ($d !== $today && (int)$days[$d]['at'] < strtotime('+1 day', strtotime($d)))) { $do = (string)$d; break; }
	}
	if ($do === null) { return count($days) === count($s['days']) ? null : array('old days', $days); }
	$from = strtotime($do); $to = strtotime('+1 day', $from);
	$exempt = gp_al_exempt($db, $marks, $set, $free, $to);
	if ($do === $today) { $watch = $s['watch']; $shared = $s['shared']; }
	else {
		// What was known on that day: the days before it, and who overlapped up to its end.
		$least = max(1, intdiv(min(array_filter($s['limits']) ?: array(2)), 2));
		$shared = gp_al_shared($db, strtotime('-' . (GP_AL_DAYS - 1) . ' day', $from), $to, $least);
		$watch = gp_al_watchers($db, strtotime('-' . GP_AL_DAYS . ' day', $from), $from, (int)($s['people']['same']['limit'] ?? 0), $shared, function ($id) use ($exempt, $from) { return isset($exempt[$id]) && $exempt[$id] <= $from; });
	}
	$days[$do] = array('at' => $now, 'sig' => $sig) + gp_al_play($db, $from, $to, $s['limits'], $watch, $shared, $exempt);
	krsort($days);
	return array($do === $today ? 'today' : $do, $days);
}

// ------------------------------------------------------------------ what the owner can do

// Off, Preview, On: a setting like any other (audit log, reset, export), with its own switch on the Autopilot page. Array(ok, errors).
function gp_al_set_mode($mode, $actor, $ip) {
	if (!in_array($mode, gp_ap_modes(), true)) { return false; }
	$r = gp_config_save(array('allowance.mode' => $mode), $actor, $ip);
	if (empty($r['ok'])) { return false; }
	gp_al_tx(function (&$s) { $s['heavy'] = 0; $s['sent'] = gp_al_blank()['sent']; });           // the next run (a minute) does everything again
	return true;
}

// Undo for one client: it is left alone for 30 days, from this moment on, and what it had read today is forgotten. 'ok' | 'later' (Redis does not
// answer: with the next run of the job) | 'gone' | 'failed'.
function gp_al_undo($id, $actor, $ip, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$id = (string)$id;
	if (!preg_match('/^[0-9a-f]{16,40}$/D', $id)) { return 'gone'; }
	$r = gp_al_tx(function (&$s) use ($id, $actor, $ip, $now) {
		$was = isset($s['watch'][$id]) ? 'watcher' : 'reader';
		$s['free'][$id] = array('until' => $now + GP_AL_KEEP, 'by' => (string)$actor, 'at' => $now);
		$s['free'] = array_slice($s['free'], -5000, null, true);
		unset($s['watch'][$id]);
		$s['active'] = array_values(array_filter($s['active'], function ($a) use ($id) { return $a['id'] !== $id; }));
		$s['days'] = array();                         // the preview without it
		gp_ap_audit('allowance_undo', $actor, $ip, $id, $was, array('until' => $now + GP_AL_KEEP));
	});
	if ($r === null) { return 'failed'; }
	if (gp_al_mode() !== 'on') { return 'ok'; }
	$conn = gp_redis();
	if (!$conn) { return 'later'; }
	$cmds = array(array('HSET', gv_key('alc'), $id, 'x'), array('EXPIRE', gv_key('alc'), (string)GP_AL_PUBLISH_TTL), array_merge(array('DEL'), gp_al_day_keys($id, $now)));
	return is_array(gv_redis_pipeline($conn, $cmds)) ? 'ok' : 'later';
}

// The web server's day and the job's can differ by a time zone: the day before and after as well.
function gp_al_day_keys($id, $now) {
	$k = array();
	foreach (array(-86400, 0, 86400) as $d) { foreach (array('p', 'l', 's', 'fp', 'fl') as $w) { $k[] = gv_al_key($w, $id, $now + $d); } }
	return $k;
}

// "Turn off and remove everything": the setting off, the counters, the hash and the state gone. Array(ok, keys removed, Redis answered).
function gp_al_off_all($actor, $ip) {
	$ok = gp_al_mode() === 'off' || gp_al_set_mode('off', $actor, $ip);
	$n = 0; $up = true;
	$conn = gp_redis();
	if (!$conn) { $up = false; }
	$cur = '0';
	while ($up) {
		$r = gv_redis_cmd($conn, array('SCAN', $cur, 'MATCH', gv_key('al') . '[plscf]*', 'COUNT', '1000'));
		if (!is_array($r) || !is_array($r[1] ?? null)) { $up = false; break; }
		$keys = array_values(array_filter($r[1], function ($k) { return preg_match('/^' . preg_quote(gv_key('al'), '/') . '(?:(?:[pls]|f[pl]):\d{8}:|c(?:$|:new$))/', (string)$k) === 1; }));
		if ($keys) { $n += (int)gv_redis_cmd($conn, array_merge(array('DEL'), $keys)); }
		$cur = (string)$r[0];
		if ($cur === '0') { break; }
	}
	gp_al_tx(function (&$s) { $s = gp_al_blank(); });
	return array($ok, $n, $up);
}

// ------------------------------------------------------------------ words and files

function gp_al_day_words($d) { return strlen((string)$d) === 8 ? substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2) : (string)$d; }

// The evidence of a price watcher in one line: "38 of the same products on 2026-12-24 (36 of 40), ...".
function gp_al_same_words(array $w) {
	$d = array();
	foreach ($w['days'] as $day => $x) { $d[] = sprintf(gp_t('al_same_day'), gp_al_day_words((string)$day), gp_num($x[0]), gp_num($x[1])); }
	return sprintf(gp_t('al_same'), gp_num($w['same'])) . ' ' . implode(', ', $d);
}

// The shared and mobile addresses of the preview, over its days, the most different pages in one day first.
function gp_al_nets(array $s) {
	$out = array();
	foreach ($s['days'] as $d) { $out = array_merge($out, $d['nets'] ?? array()); }
	usort($out, function ($a, $b) { return $b['product'] + $b['listing'] <=> $a['product'] + $a['listing']; });
	return $out;
}

function gp_al_csv_lists() { return array('allowance', 'watchers', 'addresses', 'scripts', 'methods'); }
function gp_al_csv_rows($list, array $s) {
	$days = function ($w) { $o = array(); foreach ($w['days'] ?? array() as $d => $x) { $o[] = gp_al_day_words((string)$d) . ' ' . $x[0] . '/' . $x[1]; } return implode(' ', $o); };
	if ($list === 'watchers') {
		$rows = array(array('client', 'device', 'ip', 'asn', 'network', 'user_agent', 'same_products', 'days_same_of_all', 'last_seen'));
		foreach ($s['watch'] as $id => $w) { $rows[] = array($id, $w['dev'], $w['ip'], $w['asn'] ?: '', $w['asn'] ? gp_net_name($w['asn']) : '', $w['ua'], $w['same'], $days($w), date('Y-m-d H:i:s', (int)$w['last'])); }
		return $rows;
	}
	if ($list === 'scripts' || $list === 'methods') {
		$rows = array(array('address', 'kind', 'requests', 'visitors'));
		foreach ($s[$list]['top'] ?? array() as $x) { $rows[] = $x; }
		return $rows;
	}
	if ($list === 'addresses') {
		$rows = array(array('day', 'ip', 'asn', 'network', 'user_agent', 'kind', 'cookies', 'new_cookies', 'product_pages', 'listing_pages', 'captchas_solved', 'captchas_it_would_have_met'));
		foreach (gp_al_nets($s) as $a) { $rows[] = array(gp_al_day_words($a['day']), $a['ip'], $a['asn'], gp_net_name($a['asn']), $a['ua'], $a['net'], $a['cookies'], $a['new'], $a['product'], $a['listing'], $a['solved'], $a['asked']); }
		return $rows;
	}
	$rows = array(array('day', 'client', 'device', 'ip', 'asn', 'network', 'user_agent', 'product_pages', 'listing_pages', 'captchas', 'pages_refused', 'stopped', 'price_watcher', 'same_products', 'days_same_of_all', 'added_to_basket', 'different_products_in_basket', 'paid'));
	$items = array();
	if (gp_al_mode() === 'on') { $items = $s['active']; } else { foreach ($s['days'] as $d) { $items = array_merge($items, $d['items']); } }
	foreach ($items as $a) {
		$rows[] = array(isset($a['day']) ? gp_al_day_words($a['day']) : 'last 24 h', $a['id'], $a['dev'], $a['ip'], $a['asn'] ?: '', $a['asn'] ? gp_net_name($a['asn']) : '', $a['ua'], $a['product'], $a['listing'], $a['asked'], $a['refused'],
			$a['refused'] ? 1 : 0, $a['watch'] ? 1 : 0, $a['same']['same'] ?? '', $a['same'] ? $days($a['same']) : '', $a['basket'], $a['added'] ?? '', isset($a['paid']) ? (int)$a['paid'] : 0);
	}
	return $rows;
}
