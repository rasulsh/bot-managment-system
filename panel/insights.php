<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// What Overview and Traffic's Groups view show (2026.12.22): groups of one browser on one network from the search index, the cases
// that need a decision, and the hourly series. Counting the groups over a big index takes seconds, so a page never does it (2026.12.24):
// the Request log index job (scripts/logindex.php, started every minute by the worker cron line) stores them in groups.json in the panel's
// data directory, and the pages only read that file (gp_derive in panel/ready.php, gp_groups here).

define('GP_GROUPS_TTL', 600);           // the job counts again once a result is this old (seconds)
define('GP_DERIVED_OLD', 1800);         // from this age on, pages say how old the numbers are
define('GP_GROUPS_MIN', 20);            // a group with fewer requests in 24 h is not listed
define('GP_GROUPS_SUS_ADDRESSES', 50);  // suspicious: at least this many addresses ...
define('GP_GROUPS_SUS_SHARE', 0.9);     // ... and this share of its requests on product and category pages, and not a verified crawler ...
define('GP_GROUPS_SUS_NEW', 0.8);       // ... and it walks the catalogue: this share of those requests opened a page the group had not opened yet
define('GP_GROUPS_MAX', 100);
define('GP_PAGES_MIN_N', 100);          // under this many requests in 24 h nothing is said about whether product pages are recognised
define('GP_PAGES_MIN_SHARE', 0.01);     // fewer product pages than this share of all requests: they are not recognised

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

// The SQL test "this request is for a page of this section" over requests r and paths p: array(sql, parameters).
function gp_section_sql($sec) {
	$like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $sec);
	return array("(p.p LIKE ? ESCAPE '\\' OR p.p = ? OR r.q LIKE ? ESCAPE '\\')", array('/' . $like . '/%', '/' . $sec, '%route=' . $like . '/%'));
}

// The two counts "product pages" and "category pages (that are not product pages)" as SELECT columns: array(sql, parameters).
function gp_pages_sql() {
	list($p, $pa) = gp_section_sql(gp_product_section());
	list($c, $ca) = gp_section_sql(gp_category_section());
	return array("SUM(CASE WHEN $p THEN 1 ELSE 0 END) AS product, SUM(CASE WHEN $p THEN 0 WHEN $c THEN 1 ELSE 0 END) AS category",
		array_merge($pa, $pa, $ca));
}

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

// What one group (a browser on a network) asked for since $from: array(shop (product and category requests), pages (different ones),
// tagged (requests that carry an advertising or sharing tag), shoppers (addresses that opened the basket or the checkout)).
function gp_group_walk($db, $ua_id, $asn, $from) {
	list($p, $pa) = gp_section_sql(gp_product_section());
	list($c, $ca) = gp_section_sql(gp_category_section());
	$where = 'r.ua_id = ? AND COALESCE(r.asn, 0) = ? AND r.id >= ?';
	$keys = array(); $shop = 0; $tagged = 0;
	foreach ($db->all("SELECT p.p AS p, r.q AS q, COUNT(*) AS n FROM requests r JOIN paths p ON p.path_id = r.path_id WHERE $where AND ($p OR $c)"
		. ' GROUP BY r.path_id, r.q LIMIT 20000', array_merge(array((int)$ua_id, (int)$asn, $from), $pa, $ca)) as $x) {
		$n = (int)$x['n'];
		$shop += $n;
		$keys[gp_page_key($x['p'], $x['q'])] = true;
		if (preg_match('/(^|&)(fbclid|gclid|igshid|igsh|yclid|ttclid|msclkid|utm_[a-z]+)=/', (string)$x['q'])) { $tagged += $n; }
	}
	list($basket, $checkout) = gp_shop_sql();
	$s = $db->one("SELECT COUNT(DISTINCT r.ip_id) AS n FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE $where AND ($basket OR $checkout)",
		array((int)$ua_id, (int)$asn, $from));
	return array('shop' => $shop, 'pages' => count($keys), 'tagged' => $tagged, 'shoppers' => (int)($s['n'] ?? 0));
}

// The groups of the last 24 hours from the search index: array('at', 'seen' => array(n, product, category, top), 'groups' => list of
// array(ua, asn, n, ips, product and category (shares 0..1), in, checked, stopped, good, days (the average per day of the 6 days before,
// null when the index holds none), growth (a ratio, null: new), tok (requests with a valid cookie), sus; for a suspicious candidate also
// gp_group_walk's shop, pages, tagged and shoppers)) or null without an index. 'seen' counts all requests of the 24 h;
// its 'top' (the busiest first parts of the addresses) is filled only when product pages are not recognised. $now is for tests.
function gp_groups_compute(array $lx, $now = null) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	$d7 = ($now - 7 * 86400) * 1000 * GP_LX_ID_MUL;
	list($pages, $pa) = gp_pages_sql();
	$in = "'" . implode("','", explode(',', gp_result_acts('in'))) . "'";
	$ck = "'" . implode("','", explode(',', gp_result_acts('checked'))) . "'";
	$st = "'" . implode("','", explode(',', gp_result_acts('stopped'))) . "'";
	$s = $db->one("SELECT COUNT(*) AS n, $pages FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ?",
		array_merge($pa, array($d1)));
	$seen = array('n' => (int)($s['n'] ?? 0), 'product' => (int)($s['product'] ?? 0), 'category' => (int)($s['category'] ?? 0), 'top' => array());
	if (gp_pages_recognised($seen) === false) {
		$seen['top'] = gp_top_sections($db->all('SELECT p.p AS p, COUNT(*) AS n FROM requests r JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ?'
			. ' GROUP BY r.path_id ORDER BY COUNT(*) DESC LIMIT 1000', array($d1)), 3);
	}
	$rows = $db->all("SELECT r.ua_id AS ua_id, COALESCE(r.asn, 0) AS asn, COUNT(*) AS n, COUNT(DISTINCT r.ip_id) AS ips, $pages,
			SUM(r.act IN ($in)) AS let_in, SUM(r.act IN ($ck)) AS checked, SUM(r.act IN ($st)) AS stopped,
			SUM(r.act = 'allow_bot' OR r.botv = 'ok') AS good, SUM(r.tok = 'v') AS tok
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id
		WHERE r.id >= ?
		GROUP BY r.ua_id, COALESCE(r.asn, 0) HAVING COUNT(*) >= " . GP_GROUPS_MIN . " ORDER BY COUNT(*) DESC LIMIT " . GP_GROUPS_MAX,
		array_merge($pa, array($d1)));
	$out = array();
	if (!$rows) { return array('at' => $now, 'seen' => $seen, 'groups' => $out); }
	$uas = array();
	foreach ($rows as $r) { $uas[(int)$r['ua_id']] = true; }
	$marks = implode(',', array_fill(0, count($uas), '?'));
	// How many of the 6 days before the index actually holds, so that a young index does not read as growth.
	$oldest = $db->one('SELECT MIN(id) AS m FROM requests');
	$oldest_s = $oldest && $oldest['m'] !== null ? intdiv(intdiv((int)$oldest['m'], GP_LX_ID_MUL), 1000) : $now;
	$days = max(0.0, min(6.0, ($now - 86400 - $oldest_s) / 86400));
	$before = array();
	foreach ($db->all("SELECT ua_id, COALESCE(asn, 0) AS asn, COUNT(*) AS n FROM requests WHERE id >= ? AND id < ? AND ua_id IN ($marks) GROUP BY ua_id, COALESCE(asn, 0)",
		array_merge(array($d7, $d1), array_keys($uas))) as $b) { $before[(int)$b['ua_id'] . ':' . (int)$b['asn']] = (int)$b['n']; }
	$names = array();
	foreach ($db->all("SELECT ua_id, ua FROM ua WHERE ua_id IN ($marks)", array_keys($uas)) as $u) { $names[(int)$u['ua_id']] = (string)$u['ua']; }
	foreach ($rows as $r) {
		$n = (int)$r['n'];
		$avg = $days >= 1 ? ($before[(int)$r['ua_id'] . ':' . (int)$r['asn']] ?? 0) / $days : null;
		$g = array('ua' => $names[(int)$r['ua_id']] ?? '', 'asn' => (int)$r['asn'], 'n' => $n, 'ips' => (int)$r['ips'],
			'product' => (int)$r['product'] / $n, 'category' => (int)$r['category'] / $n, 'in' => (int)$r['let_in'], 'checked' => (int)$r['checked'], 'stopped' => (int)$r['stopped'],
			'good' => (int)$r['good'], 'days' => $avg, 'growth' => ($avg !== null && $avg > 0) ? $n / $avg - 1 : null, 'tok' => (int)$r['tok'], 'sus' => false);
		// Catalogue crawlers walk the category lists as well as the product pages: both count. Many addresses on shop pages is not enough
		// (visitors of one campaign look like that too): the group must also keep opening pages it has not opened yet.
		if ($g['good'] === 0 && $g['ips'] >= GP_GROUPS_SUS_ADDRESSES && $g['product'] + $g['category'] >= GP_GROUPS_SUS_SHARE) {
			$g += gp_group_walk($db, $r['ua_id'], $r['asn'], $d1);
			$g['sus'] = $g['shop'] > 0 && $g['pages'] >= GP_GROUPS_SUS_NEW * $g['shop'];
		}
		$out[] = $g;
	}
	return array('at' => $now, 'seen' => $seen, 'groups' => $out);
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

// What a stored group count was made for: another section name or another index means other numbers.
function gp_groups_key(array $lx) {
	return '4|' . gp_product_section() . '|' . gp_category_section() . '|' . (string)$lx['path'];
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

// The same browser on the same network over 24 h, for one request's panel: array(ips, n, product, category (shares)) or null.
function gp_group_of(array $lx, $ua, $asn) {
	if (($lx['mode'] ?? '') !== 'index' || (string)$ua === '') { return null; }
	try {
		$u = $lx['db']->one('SELECT ua_id FROM ua WHERE ua = ?', array((string)$ua));
		if (!$u) { return null; }
		list($pages, $pa) = gp_pages_sql();
		$r = $lx['db']->one("SELECT COUNT(*) AS n, COUNT(DISTINCT r.ip_id) AS ips, $pages
			FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.ua_id = ? AND COALESCE(r.asn, 0) = ? AND r.id >= ?",
			array_merge($pa, array((int)$u['ua_id'], (int)$asn, (time() - 86400) * 1000 * GP_LX_ID_MUL)));
	} catch (\Throwable $e) { return null; }
	if (!$r || (int)$r['n'] === 0) { return null; }
	return array('ips' => (int)$r['ips'], 'n' => (int)$r['n'], 'product' => (int)$r['product'] / (int)$r['n'], 'category' => (int)$r['category'] / (int)$r['n']);
}

// The Traffic list narrowed to one group.
function gp_group_url(array $g) {
	$q = array('r' => 'logs');
	if ($g['ua'] !== '') { $q['ua'] = $g['ua']; }
	if ($g['asn'] > 0) { $q['asn'] = (string)$g['asn']; }
	return 'index.php?' . http_build_query($q);
}

// The result most of a group's requests got.
function gp_group_result(array $g) {
	if ($g['good'] > $g['n'] / 2) { return gp_result('allow_bot'); }
	$max = max($g['in'], $g['checked'], $g['stopped']);
	return gp_result($g['in'] === $max ? 'allow' : ($g['stopped'] === $max ? '403' : 'challenge'));
}

// Suspicious first, then the fastest growing (a group that is new counts as growing most), then the busiest.
function gp_groups_fastest(array $groups, $limit) {
	$big = array_values(array_filter($groups, function ($g) { return $g['n'] >= 50 || $g['sus']; }));
	if (count($big) < $limit) { $big = $groups; }
	usort($big, function ($a, $b) {
		if ($a['sus'] !== $b['sus']) { return $a['sus'] ? -1 : 1; }
		$ga = $a['days'] === null ? 0 : ($a['growth'] === null ? 1e9 : $a['growth']);
		$gb = $b['days'] === null ? 0 : ($b['growth'] === null ? 1e9 : $b['growth']);
		if ($ga !== $gb) { return $ga < $gb ? 1 : -1; }
		return $b['n'] - $a['n'];
	});
	return array_slice($big, 0, $limit);
}

// Requests of suspicious groups that were let in.
function gp_groups_suspected(array $groups) {
	$n = 0; $before = 0.0; $known = false;
	foreach ($groups as $g) {
		if (!$g['sus']) { continue; }
		$n += $g['in'];
		if ($g['days'] !== null) { $known = true; $before += $g['days'] * ($g['in'] / $g['n']); }
	}
	return array('n' => $n, 'prev' => $known ? $before : null);
}

// ------------------------------------------------------------------ real people stopped

define('GP_WRONG_MIN', 3);           // a case needs at least this many stopped requests of likely customers in 24 h ...
define('GP_WRONG_MAX_SCORE', 30);    // ... and a likely customer's suspicion score stayed under this (one weak header sign at most)

// The pages only a shopper needs: the basket and the checkout (OpenCart routes and the usual addresses). array(basket test, checkout test).
function gp_shop_sql() {
	$basket = "(p.p = '/cart' OR p.p LIKE '/cart/%' OR p.p = '/basket' OR p.p LIKE '/basket/%' OR r.q LIKE '%route=checkout/cart%')";
	$checkout = "(p.p = '/checkout' OR p.p LIKE '/checkout/%' OR r.q LIKE '%route=checkout/%' OR r.q LIKE '%route=newcheckout/%'"
		. " OR r.q LIKE '%route=quickcheckout/%' OR r.q LIKE '%route=payment/%')";
	return array($basket, $checkout);
}

// What stopped a request: 'rule:<id>', 'list:<id>', 'limit:minute|hour|day|captcha', 'score', or '' (not stopped, or stopped by a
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
	foreach (array('DEV_DAY' => 'day', 'DEV_HOUR' => 'hour', 'CAPT_BUDGET' => 'captcha') as $code => $k) { if (isset($has[$code])) { return 'limit:' . $k; } }
	return 'limit:minute';
}

// Stopped visitors of the last 24 h who look like customers, by what stopped them. A visitor is an address with its browser; it looks like
// a customer when it opened the basket or the checkout and its suspicion score stayed under GP_WRONG_MAX_SCORE. A valid cookie alone is
// not enough: a scraper that solved the browser check holds one too. $since: blocker => unix time, for blockers already decided (only
// later requests count). Returns blocker => array(n, total (all it stopped), visitors, ips (up to 10), basket, checkout (their pages),
// cookie (bool), score (the highest, null when never scored), last, rows (up to 5 newest: id, ts, ip, p, q)), most requests first; only
// blockers with at least GP_WRONG_MIN. Null without the index.
function gp_wrong_compute(array $lx, array $since = array(), $now = null) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	list($basket, $checkout) = gp_shop_sql();
	$shop = $db->all("SELECT r.ip_id AS ip, r.ua_id AS ua, SUM(CASE WHEN $basket THEN 1 ELSE 0 END) AS b,
			SUM(CASE WHEN $basket THEN 0 WHEN $checkout THEN 1 ELSE 0 END) AS c, SUM(r.tok = 'v') AS tok,
			MAX(CASE WHEN r.rs LIKE '%IPL_BLOCK:%' THEN NULL ELSE r.sc END) AS sc
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND ($basket OR $checkout)
		GROUP BY r.ip_id, r.ua_id LIMIT 20000", array($d1));
	$people = array();
	foreach ($shop as $v) {
		if ($v['sc'] !== null && (int)$v['sc'] >= GP_WRONG_MAX_SCORE) { continue; }
		$people[(int)$v['ip'] . ':' . (int)$v['ua']] = array('b' => (int)$v['b'], 'c' => (int)$v['c'], 'tok' => (int)$v['tok'] > 0,
			'sc' => $v['sc'] === null ? null : (int)$v['sc'], 'ip' => (int)$v['ip']);
	}
	if (!$people) { return array(); }
	$ips = array();
	foreach ($people as $v) { $ips[$v['ip']] = true; }
	$stopped = array();
	foreach (array_chunk(array_keys($ips), 400) as $chunk) {
		$marks = implode(',', array_fill(0, count($chunk), '?'));
		foreach ($db->all("SELECT r.id AS id, r.ts AS ts, r.ip_id AS ip_id, r.ua_id AS ua_id, r.act AS act, r.rs AS rs, r.sc AS sc, r.tok AS tok, p.p AS p, r.q AS q, i.ip AS ip
			FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id LEFT JOIN ips i ON i.ip_id = r.ip_id
			WHERE r.ip_id IN ($marks) AND r.id >= ? AND r.act IN ('403', '429') ORDER BY r.id DESC LIMIT 5000", array_merge($chunk, array($d1))) as $r) {
			$key = (int)$r['ip_id'] . ':' . (int)$r['ua_id'];
			if (!isset($people[$key])) { continue; }
			$by = gp_blocker($r['act'], $r['rs']);
			if ($by === '') { continue; }
			// Scored rows of the stopped pages count too: a high score means a script, whatever it asked for.
			if (strncmp($by, 'list:', 5) !== 0) {
				if ((int)$r['sc'] >= GP_WRONG_MAX_SCORE) { $people[$key]['out'] = true; }
				else { $people[$key]['sc'] = max((int)$people[$key]['sc'], (int)$r['sc']); }
			}
			$stopped[] = array($by, $key, $r);
		}
	}
	$out = array();
	foreach ($stopped as $s) {
		list($by, $key, $r) = $s;
		$ts = intdiv((int)$r['ts'], 1000);
		if (!empty($people[$key]['out']) || $ts <= (int)($since[$by] ?? 0)) { continue; }
		if (!isset($out[$by])) { $out[$by] = array('n' => 0, 'total' => 0, 'who' => array(), 'ips' => array(), 'last' => 0, 'rows' => array()); }
		$out[$by]['n']++;
		$out[$by]['who'][$key] = true;
		$out[$by]['ips'][(string)$r['ip']] = true;
		$out[$by]['last'] = max($out[$by]['last'], $ts);
		if (count($out[$by]['rows']) < 5) { $out[$by]['rows'][] = array('id' => (string)$r['id'], 'ts' => $ts, 'ip' => (string)$r['ip'], 'p' => (string)$r['p'], 'q' => (string)$r['q']); }
	}
	foreach ($out as $by => $o) { if ($o['n'] < GP_WRONG_MIN) { unset($out[$by]); } }
	if (!$out) { return array(); }
	foreach ($db->all("SELECT act, rs, COUNT(*) AS n FROM requests WHERE id >= ? AND act IN ('403', '429') GROUP BY act, rs", array($d1)) as $t) {
		$by = gp_blocker($t['act'], $t['rs']);
		if (isset($out[$by])) { $out[$by]['total'] += (int)$t['n']; }
	}
	foreach ($out as $by => $o) {
		$b = 0; $c = 0; $tok = false; $sc = null;
		foreach (array_keys($o['who']) as $key) {
			$v = $people[$key];
			$b += $v['b']; $c += $v['c']; $tok = $tok || $v['tok'];
			if ($v['sc'] !== null) { $sc = max((int)$sc, $v['sc']); }
		}
		$out[$by] = array('n' => $o['n'], 'total' => $o['total'], 'visitors' => count($o['who']), 'ips' => array_slice(array_keys($o['ips']), 0, 10),
			'basket' => $b, 'checkout' => $c, 'cookie' => $tok, 'score' => $sc, 'last' => $o['last'], 'rows' => $o['rows']);
	}
	uasort($out, function ($a, $b) { return $b['n'] - $a['n']; });
	return $out;
}

// The name of what stopped somebody: 'Rule "Scrapers"', 'IP list "Bad ranges"', 'The limit per hour'.
function gp_blocker_name($by, array $rules, array $lists) {
	$p = explode(':', (string)$by, 2);
	if ($p[0] === 'rule' || $p[0] === 'list') {
		$name = (string)$p[1];
		foreach ($p[0] === 'rule' ? $rules : $lists as $it) { if ((string)($it['id'] ?? '') === $p[1]) { $name = (string)($it['name'] ?? $p[1]); } }
		return sprintf(gp_t($p[0] === 'rule' ? 'case_by_rule' : 'case_by_list'), $name);
	}
	return gp_t($p[0] === 'score' ? 'case_by_score' : 'case_by_limit_' . $p[1]);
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

// The rule that already names exactly this browser on this network (switched on, in either mode), or null.
function gp_group_rule_of(array $g, array $rules) {
	foreach ($rules as $r) {
		if (!empty($r['enabled']) && is_array($r['ua'] ?? null) && is_array($r['asn'] ?? null) && $r['ua']['op'] === 'include' && $r['ua']['type'] === 'exact'
			&& $r['asn']['op'] === 'include' && in_array((string)$g['ua'], (array)$r['ua']['values'], true) && in_array((int)$g['asn'], array_map('intval', (array)$r['asn']['values']), true)) { return $r; }
	}
	return null;
}

// ------------------------------------------------------------------ one visitor's evidence

// The basket or the checkout page (the same addresses as gp_shop_sql): 'basket', 'checkout' or ''.
function gp_shop_page($p, $q) {
	$p = (string)$p; $q = (string)$q;
	if (preg_match('~^/(cart|basket)(/|$)~i', $p) || stripos($q, 'route=checkout/cart') !== false) { return 'basket'; }
	return (preg_match('~^/checkout(/|$)~i', $p) || preg_match('~route=(checkout|newcheckout|quickcheckout|payment)/~i', $q)) ? 'checkout' : '';
}

// What speaks for what over a visitor's requests: gp_row_signs counted (list of array(badge class, word, text, explanation, n)), with
// the basket and checkout as signs of a person. A rule, list, limit or decision that acted is not a sign: gp_stoppers names it.
function gp_visitor_signs(array $rows) {
	$out = array(); $shop = array('checkout' => 0, 'basket' => 0);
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
		$page = gp_shop_page($row['p'] ?? '', $row['q'] ?? '');
		if ($page !== '') { $shop[$page]++; }
	}
	foreach ($shop as $page => $n) {
		if ($n > 0) { $out[$page] = array('g-ok', gp_t('sign_person'), sprintf(gp_t($page === 'checkout' ? 'case_ev_checkout' : 'case_ev_basket'), gp_plural($n, 'time')), '', 0); }
	}
	// Signs of a person first: they are what decides whether a block was a mistake.
	uasort($out, function ($a, $b) { return ($a[0] === 'g-ok' ? 0 : 1) - ($b[0] === 'g-ok' ? 0 : 1); });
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
// ready (gp_ready_evidence; without it no test rule is called ready), rules, lists, role, done (gp_cases_done, for the hidden ones).
function gp_cases(array $in) {
	$role = (string)($in['role'] ?? '');
	$rules = (array)($in['rules'] ?? array()); $lists = (array)($in['lists'] ?? array());
	$out = array(); $later = array();
	foreach ((array)($in['wrong'] ?? array()) as $by => $w) {
		$item = gp_blocker_item($by, $rules, $lists);
		if ($item === null && (strncmp($by, 'rule:', 5) === 0 || strncmp($by, 'list:', 5) === 0)) { continue; }   // already off or in test mode
		$out[] = array('id' => gp_case_id('wrong', $by), 'kind' => 'wrong', 'icon' => 'user-check', 'tone' => 'bad', 'title' => gp_t('case_wrong_t'),
			'text' => sprintf(gp_t($w['visitors'] === 1 ? 'case_wrong_one' : 'case_wrong_many'), gp_blocker_name($by, $rules, $lists), gp_plural($w['n'], 'time'), gp_num($w['visitors'])),
			'when' => sprintf(gp_t('case_ago'), gp_age($w['last'])), 'href' => 'index.php?r=logs&act=403%2C429&ip=' . rawurlencode(implode(',', array_slice($w['ips'], 0, 5))),
			'data' => $w + array('by' => $by, 'item' => $item));
	}
	if (gp_pages_recognised($in['seen'] ?? null) === false) {
		$out[] = array('id' => 'pages_unknown', 'kind' => 'pages', 'icon' => 'bot', 'tone' => 'warn', 'title' => gp_t('pages_unknown_t'),
			'text' => gp_t('case_pages_x'), 'when' => gp_t('case_24h'), 'href' => 'index.php?r=logs&view=groups', 'data' => array('seen' => $in['seen']));
	}
	$n_groups = 0;
	foreach ((array)($in['groups'] ?? array()) as $g) {
		if (!$g['sus'] || $g['in'] === 0 || $n_groups >= 4 || gp_group_rule_of($g, $rules) !== null) { continue; }
		$n_groups++;
		$out[] = array('id' => gp_case_id('group', $g['ua'] . '|' . $g['asn']), 'kind' => 'group', 'icon' => 'bot', 'tone' => 'bad', 'title' => gp_t('case_scraper_t'),
			'text' => sprintf(gp_t('case_scraper_x'), gp_num($g['ips']), gp_ua_short($g['ua']), gp_net_name($g['asn'])), 'when' => gp_t('case_24h'),
			'href' => gp_group_url($g), 'data' => $g);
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
		$out[] = array('id' => 'captcha_unsolved', 'kind' => 'captcha', 'icon' => 'puzzle', 'tone' => 'warn', 'title' => gp_t('case_captcha_t'),
			'text' => sprintf(gp_t('case_captcha_x'), gp_num((int)$f['served'])), 'when' => gp_t('case_24h'),
			'href' => 'index.php?r=dashboard&view=details#dash-funnel', 'data' => $f);
	}
	$out = array_merge($out, $later);
	// Test-mode rules and lists that have caught enough to be decided on. "Ready to switch on" only with positive evidence of automation
	// (panel/ready.php); otherwise the case says what is not known and keeping it in test is the choice. One that looks to stop people is a
	// case only when a group case made the rule, so that its follow-up is not lost.
	$rd = isset($in['snapshot']['dash']['readiness']) ? $in['snapshot']['dash']['readiness'] : array();
	$ev_all = $in['ready'] ?? null;
	$ready = array();
	foreach (array('rules' => $rules, 'lists' => $lists) as $kind => $items) {
		foreach ($items as $it) {
			$id = (string)($it['id'] ?? '');
			if (empty($it['enabled']) || ($it['mode'] ?? '') === 'enforce' || !isset($rd[$kind])) { continue; }
			$hits = $rd[$kind][$kind === 'lists' ? (($it['type'] ?? '') . ':' . $id) : $id] ?? null;
			if (!is_array($hits)) { continue; }
			$lines = gp_ready_lines($hits, $kind === 'lists' ? (string)($it['type'] ?? '') : '', gp_ready_of($ev_all, $kind, $it));
			$state = $lines['code'];
			if ($state !== 'ready' && $state !== 'unknown' && !($state === 'review' && $kind === 'rules' && gp_ready_group_rule($it))) { continue; }
			$look = array('ready' => array('toggle-right', 'pur', 'case_ready_t'), 'review' => array('triangle-alert', 'warn', 'case_review_t'),
				'unknown' => array('info', 'pur', $kind === 'lists' ? 'case_unsure_list_t' : 'case_unsure_t'))[$state];
			$ready[] = array('id' => 'ready_' . $kind . '_' . $id, 'kind' => 'ready', 'icon' => $look[0], 'tone' => $look[1], 'title' => gp_t($look[2]),
				'text' => sprintf(gp_t($kind === 'lists' ? 'case_ready_list' : 'case_ready_rule'), (string)($it['name'] ?? $id), gp_num((int)$hits['d7'])),
				'when' => gp_t('case_7d'), 'href' => $kind === 'lists' ? 'index.php?r=iplists' : 'index.php?r=rules',
				'data' => array('of' => $kind, 'item' => $it, 'hits' => $hits, 'state' => $state, 'lines' => $lines), 'd7' => (int)$hits['d7']);
		}
	}
	usort($ready, function ($a, $b) { return (($b['data']['state'] === 'ready') <=> ($a['data']['state'] === 'ready')) ?: ($b['d7'] - $a['d7']); });
	$all = array_merge($out, $ready);
	$done = (array)($in['done'] ?? array());
	$now = (int)($in['now'] ?? time());
	return array_values(array_filter($all, function ($c) use ($done, $now) { return (int)($done[$c['id']]['hide_until'] ?? 0) <= $now; }));
}

// A problem of the health check as a case: a short title and one plain line, by the alert's id, or null for one without words of its own
// (the alert's own sentence is shown then). Paths, job ids and other details stay on the page the case opens.
function gp_case_words($id) {
	foreach (array('job_failing_' => 'job_fail', 'job_late_' => 'job_late', 'job_skipped_' => 'job_skip', 'job_warning_' => 'job_idle', 'job_never_' => 'job_never') as $prefix => $k) {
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
		foreach (array('geo_' => 'geo', 'perm_' => 'perm', 'update_' => 'update', 'iplist_' => 'iplist', 'rules_' => 'rules', 'cron_' => 'cron', 'gv_python' => 'cron',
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
