<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// What Overview and Traffic's Groups view show (2026.12.22): groups of one browser on one network from the search index, the cases
// that need a decision, and the hourly series. Read only, except the small cache of the group counts in the panel's data directory
// (groups.json: the same numbers again within GP_GROUPS_TTL, so the index is not counted on every page view).

define('GP_GROUPS_TTL', 600);
define('GP_GROUPS_MIN', 20);            // a group with fewer requests in 24 h is not listed
define('GP_GROUPS_SUS_ADDRESSES', 50);  // suspicious: at least this many addresses ...
define('GP_GROUPS_SUS_SHARE', 0.9);     // ... and this share of its requests on product pages, and not a verified crawler
define('GP_GROUPS_MAX', 100);

// "Product pages": the first part of the path, or of OpenCart's route=. One setting with the Settings pages (Phase 3).
function gp_product_section() {
	$c = gp_cfg();
	$s = isset($c['panel']['product_section']) && is_string($c['panel']['product_section']) ? $c['panel']['product_section'] : '';
	return preg_match('/^[A-Za-z0-9_-]{1,40}$/', $s) ? $s : 'product';
}

// The groups of the last 24 hours from the search index: array('at', 'groups' => list of array(ua, asn, n, ips, product (share 0..1),
// in, checked, stopped, good, days (the average per day of the 6 days before, null when the index holds none), growth (a ratio, null:
// new), sus)) or null without an index. $now is for tests.
function gp_groups_compute(array $lx, $now = null) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$d1 = ($now - 86400) * 1000 * GP_LX_ID_MUL;
	$d7 = ($now - 7 * 86400) * 1000 * GP_LX_ID_MUL;
	$sec = gp_product_section();
	$like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $sec);
	$in = "'" . implode("','", explode(',', gp_result_acts('in'))) . "'";
	$ck = "'" . implode("','", explode(',', gp_result_acts('checked'))) . "'";
	$st = "'" . implode("','", explode(',', gp_result_acts('stopped'))) . "'";
	$rows = $db->all("SELECT r.ua_id AS ua_id, COALESCE(r.asn, 0) AS asn, COUNT(*) AS n, COUNT(DISTINCT r.ip_id) AS ips,
			SUM(CASE WHEN p.p LIKE ? ESCAPE '\\' OR p.p = ? OR r.q LIKE ? ESCAPE '\\' THEN 1 ELSE 0 END) AS product,
			SUM(r.act IN ($in)) AS let_in, SUM(r.act IN ($ck)) AS checked, SUM(r.act IN ($st)) AS stopped,
			SUM(r.act = 'allow_bot' OR r.botv = 'ok') AS good
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id
		WHERE r.id >= ?
		GROUP BY r.ua_id, COALESCE(r.asn, 0) HAVING COUNT(*) >= " . GP_GROUPS_MIN . " ORDER BY COUNT(*) DESC LIMIT " . GP_GROUPS_MAX,
		array('/' . $like . '/%', '/' . $sec, '%route=' . $like . '/%', $d1));
	$out = array();
	if (!$rows) { return array('at' => $now, 'groups' => $out); }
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
			'product' => (int)$r['product'] / $n, 'in' => (int)$r['let_in'], 'checked' => (int)$r['checked'], 'stopped' => (int)$r['stopped'],
			'good' => (int)$r['good'], 'days' => $avg, 'growth' => ($avg !== null && $avg > 0) ? $n / $avg - 1 : null);
		$g['sus'] = $g['good'] === 0 && $g['ips'] >= GP_GROUPS_SUS_ADDRESSES && $g['product'] >= GP_GROUPS_SUS_SHARE;
		$out[] = $g;
	}
	return array('at' => $now, 'groups' => $out);
}

// gp_groups_compute() through the cache. A missing or unusable index gives null; a cache that cannot be written is not an error.
function gp_groups(array $lx) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$path = gv_panel_data_path('groups.json');
	$key = gp_product_section() . '|' . (string)$lx['path'];
	$c = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
	if (is_array($c) && ($c['key'] ?? '') === $key && time() - (int)($c['at'] ?? 0) < GP_GROUPS_TTL && is_array($c['groups'] ?? null)) { return $c; }
	try { $g = gp_groups_compute($lx); }
	catch (\Throwable $e) { return null; }
	if ($g === null) { return null; }
	$g['key'] = $key;
	$tmp = $path . '.' . getmypid() . '.tmp';
	$json = json_encode($g, JSON_INVALID_UTF8_SUBSTITUTE);
	if (is_string($json) && @file_put_contents($tmp, $json) !== false) { @chmod($tmp, 0600); if (!@rename($tmp, $path)) { @unlink($tmp); } }
	return $g;
}

// The same browser on the same network over 24 h, for one request's panel: array(ips, n, product (share)) or null.
function gp_group_of(array $lx, $ua, $asn) {
	if (($lx['mode'] ?? '') !== 'index' || (string)$ua === '') { return null; }
	try {
		$u = $lx['db']->one('SELECT ua_id FROM ua WHERE ua = ?', array((string)$ua));
		if (!$u) { return null; }
		$sec = gp_product_section();
		$like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $sec);
		$r = $lx['db']->one("SELECT COUNT(*) AS n, COUNT(DISTINCT r.ip_id) AS ips,
				SUM(CASE WHEN p.p LIKE ? ESCAPE '\\' OR p.p = ? OR r.q LIKE ? ESCAPE '\\' THEN 1 ELSE 0 END) AS product
			FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.ua_id = ? AND COALESCE(r.asn, 0) = ? AND r.id >= ?",
			array('/' . $like . '/%', '/' . $sec, '%route=' . $like . '/%', (int)$u['ua_id'], (int)$asn, (time() - 86400) * 1000 * GP_LX_ID_MUL));
	} catch (\Throwable $e) { return null; }
	if (!$r || (int)$r['n'] === 0) { return null; }
	return array('ips' => (int)$r['ips'], 'n' => (int)$r['n'], 'product' => (int)$r['product'] / (int)$r['n']);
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

// Requests stopped although they carried a valid cookie (someone who had passed the check before): the last 24 h, or null.
function gp_cases_wrong_block(array $lx) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	try {
		$r = $lx['db']->one("SELECT COUNT(*) AS n, COUNT(DISTINCT ip_id) AS ips FROM requests WHERE id >= ? AND act IN ('403', '429') AND tok = 'v'",
			array((time() - 86400) * 1000 * GP_LX_ID_MUL));
	} catch (\Throwable $e) { return null; }
	return $r && (int)$r['n'] > 0 ? array('n' => (int)$r['n'], 'ips' => (int)$r['ips']) : null;
}

// The cases that need a decision, most urgent first: list of array(id, icon, tone (bad | warn | pur), title, text, href).
// $in: snapshot, alerts (gp_health_alerts), groups (gp_groups' list or null), wrong (gp_cases_wrong_block), rules, lists, role.
function gp_cases(array $in) {
	$role = (string)($in['role'] ?? '');
	$out = array(); $later = array();
	$w = $in['wrong'] ?? null;
	if (is_array($w)) {
		$out[] = array('id' => 'wrong_block', 'icon' => 'user-check', 'tone' => 'bad', 'title' => gp_t('case_wrong_t'),
			'text' => sprintf(gp_t('case_wrong_x'), gp_plural($w['n'], 'request'), gp_plural($w['ips'], 'address')), 'href' => 'index.php?r=logs&act=403%2C429&tok=v');
	}
	foreach ((array)($in['groups'] ?? array()) as $g) {
		if (!$g['sus'] || $g['in'] === 0) { continue; }
		$out[] = array('id' => 'group_' . substr(md5($g['ua'] . '|' . $g['asn']), 0, 8), 'icon' => 'bot', 'tone' => 'bad', 'title' => gp_t('case_scraper_t'),
			'text' => sprintf(gp_t('case_scraper_x'), gp_num($g['ips']), gp_ua_short($g['ua']), gp_net_name($g['asn'])), 'href' => gp_group_url($g));
		if (count($out) >= 4) { break; }
	}
	foreach (gp_dash_attention((array)($in['alerts'] ?? array()), $role) as $a) {
		list($al, $text, $btn) = $a;
		$href = '';
		foreach ($btn as $b) { if ($b[0] === 'link') { $href = $b[2]; } }
		$crit = ($al['level'] ?? '') === 'critical';
		$words = gp_case_words((string)$al['id']);
		if ($words !== null) { $text = $words[1]; }
		$item = array('id' => 'al_' . (string)$al['id'], 'icon' => strncmp((string)$al['id'], 'geo_', 4) === 0 ? 'globe' : 'triangle-alert',
			'tone' => $crit ? 'bad' : 'warn', 'title' => $words !== null ? $words[0] : gp_t($crit ? 'case_health_crit' : 'case_health_warn'), 'text' => $text,
			'href' => $href !== '' ? $href : 'index.php?r=dashboard&view=details');
		if ($crit) { $out[] = $item; } else { $later[] = $item; }
	}
	$f = isset($in['snapshot']['dash']['funnel']['captcha']) ? $in['snapshot']['dash']['funnel']['captcha'] : array();
	if ((int)($f['served'] ?? 0) >= 20 && (int)($f['solved'] ?? 0) === 0) {
		$out[] = array('id' => 'captcha_unsolved', 'icon' => 'puzzle', 'tone' => 'warn', 'title' => gp_t('case_captcha_t'),
			'text' => sprintf(gp_t('case_captcha_x'), gp_num((int)$f['served'])), 'href' => 'index.php?r=dashboard&view=details#dash-funnel');
	}
	$out = array_merge($out, $later);
	// Test-mode rules and lists that have caught enough, and nobody with a valid cookie, to be switched on.
	$rd = isset($in['snapshot']['dash']['readiness']) ? $in['snapshot']['dash']['readiness'] : array();
	$ready = array();
	foreach (array('rules' => (array)($in['rules'] ?? array()), 'lists' => (array)($in['lists'] ?? array())) as $kind => $items) {
		foreach ($items as $it) {
			$id = (string)($it['id'] ?? '');
			if (empty($it['enabled']) || ($it['mode'] ?? '') === 'enforce' || !isset($rd[$kind])) { continue; }
			$hits = $rd[$kind][$kind === 'lists' ? (($it['type'] ?? '') . ':' . $id) : $id] ?? null;
			if (!is_array($hits)) { continue; }
			$hint = gp_dash_ready_hint($hits, $kind === 'lists' ? (string)($it['type'] ?? '') : '');
			if ($hint[0] !== 'ready') { continue; }
			$ready[] = array('id' => 'ready_' . $kind . '_' . $id, 'icon' => 'toggle-right', 'tone' => 'pur', 'title' => gp_t('case_ready_t'),
				'text' => sprintf(gp_t($kind === 'lists' ? 'case_ready_list' : 'case_ready_rule'), (string)($it['name'] ?? $id), gp_num((int)$hits['d7'])),
				'href' => $kind === 'lists' ? 'index.php?r=iplists' : 'index.php?r=rules', 'd7' => (int)$hits['d7']);
		}
	}
	usort($ready, function ($a, $b) { return $b['d7'] - $a['d7']; });
	return array_merge($out, $ready);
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
		'clf_ineligible' => 'model', 'captcha_gd' => 'gd', 'secret_default' => 'secret', 'salt_default' => 'salt', 'login_global' => 'login');
	$k = $map[$id] ?? '';
	if ($k === '') {
		foreach (array('geo_' => 'geo', 'perm_' => 'perm', 'update_' => 'update', 'iplist_' => 'iplist', 'rules_' => 'rules', 'cron_' => 'cron', 'gv_python' => 'cron',
			'feed_' => 'feed', 'bot_ranges_' => 'ranges') as $prefix => $kind) {
			if (strncmp($id, $prefix, strlen($prefix)) === 0) { $k = $kind; break; }
		}
	}
	return $k === '' ? null : array(gp_t('cw_' . $k . '_t'), gp_t('cw_' . $k . '_x'));
}

// The case count for the menu, from the last time Overview worked it out (no page pays for it): 0 when unknown or older than an hour.
function gp_cases_count($role) {
	$c = gp_cases_cache();
	return isset($c[$role]) && time() - (int)$c[$role]['at'] < 3600 ? (int)$c[$role]['n'] : 0;
}
function gp_cases_cache() {
	$p = gv_panel_data_path('cases.json');
	$c = is_file($p) ? json_decode((string)@file_get_contents($p), true) : null;
	return is_array($c) ? $c : array();
}
function gp_cases_remember($role, $n) {
	$c = gp_cases_cache();
	$c[(string)$role] = array('n' => (int)$n, 'at' => time());
	$p = gv_panel_data_path('cases.json');
	if (@file_put_contents($p . '.tmp', json_encode($c)) !== false) { @chmod($p . '.tmp', 0600); if (!@rename($p . '.tmp', $p)) { @unlink($p . '.tmp'); } }
}

// ------------------------------------------------------------------ the chart

// The hourly series of the snapshot: span '24h' (24 points, with all requests of the day before) or '7d' (168 points).
// array(t => list of timestamps, in, stopped (and checked), before (list or empty)).
function gp_series(array $snapshot, $span) {
	$dash = gp_dash_block($snapshot);
	$h = isset($dash[$span === '7d' ? 'days7' : 'hours']) ? (array)$dash[$span === '7d' ? 'days7' : 'hours'] : array();
	$prev = array();
	foreach ((array)($dash['days7'] ?? array()) as $b) { $prev[(int)($b['t'] ?? 0)] = (int)($b['n'] ?? 0); }
	$s = array('t' => array(), 'in' => array(), 'stopped' => array(), 'before' => array());
	foreach ($h as $b) {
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
