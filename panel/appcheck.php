<?php
// The browser check inside Android apps (2026.12.45): which app the visitors came with, how far the check page got there, who passed, and whether
// the page does better with HTTP 200 than with 503 (challenge.app_status). Counted from the search index by scripts/logindex.php every half hour,
// shown on the page "CAPTCHA types". The name of an app is what the client said (X-Requested-With): anybody can send any name.
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

define('GP_AC_DAYS', 7);
define('GP_AC_TTL', 1800);
define('GP_AC_ROWS', 300000);                   // check pages read for one count
define('GP_AC_APPS', 15);                       // rows of the table; the rest is one row
define('GP_AC_WAIT', 300);                      // a visitor asked less than this many seconds ago may still pass
define('GP_AC_MIN', 100);                       // visitors a half needs before the halves are compared

// Whether this index has the columns and the table (one written by an older version has not, until the cron job opened it).
function gp_ac_ready($db) {
	return gp_lx_has($db, 'hst') && (int)$db->val("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_marks'") > 0;
}

// An address that scanners try and a customer of a shop never opens. $exempt: paths the owner exempted (his own login or a service). A WordPress
// shop calls wp-admin/admin-ajax.php and admin-post.php from its public pages. Pure.
function gp_ac_scan_path($p, array $exempt = array()) {
	$p = strtolower((string)$p);
	if (!preg_match('~/(?:wp-login\.php|xmlrpc\.php|wlwmanifest\.xml|wp-config[^/]*|administrator|phpmyadmin|pma|adminer[^/]*\.php|phpinfo\.php|cgi-bin|vendor/phpunit|_ignition|actuator|boaform|\.env[^/]*|\.git|\.svn|\.aws|\.ssh|\.ds_store)(?:/|$)|/wp-admin(?:/|$)(?!admin-(?:ajax|post)\.php)~', $p)) { return false; }
	return !gv_path_has_prefix($p, array_map('strtolower', $exempt));
}

// The two halves: 'few' (too few visitors to compare), 'same' (the difference may be chance), '200' or '503' (that one is better), with the
// difference in points (200 minus 503) and its 95 % range. Pure.
function gp_ac_compare(array $arms) {
	$a = $arms[200]; $b = $arms[503];
	if (min($a['asked'], $b['asked']) < GP_AC_MIN) { return array('res' => 'few', 'diff' => null, 'lo' => null, 'hi' => null); }
	$p = $a['passed'] / $a['asked']; $q = $b['passed'] / $b['asked'];
	// Agresti-Caffo: it still gives a range when nobody or everybody passed.
	$pp = ($a['passed'] + 1) / ($a['asked'] + 2); $qq = ($b['passed'] + 1) / ($b['asked'] + 2);
	$e = 1.96 * sqrt($pp * (1 - $pp) / ($a['asked'] + 2) + $qq * (1 - $qq) / ($b['asked'] + 2));
	$lo = 100 * ($pp - $qq - $e); $hi = 100 * ($pp - $qq + $e);
	return array('res' => $lo > 0 ? '200' : ($hi < 0 ? '503' : 'same'), 'diff' => 100 * ($p - $q), 'lo' => $lo, 'hi' => $hi);
}

// A visitor is an IP address with a User-Agent, as in the halves of the test. Asked: the check page was really sent (monitor mode and the panel's
// test page are not, and a CAPTCHA page is not this check). Passed: a token was issued to them afterwards, in any way. One that got pages with both statuses (the setting was changed)
// counts in the table and in neither half. One that also asked for a scanner's address is left out of everything and counted.
function gp_ac_count($db, $now, array $exempt = array()) {
	$out = array('apps' => array(), 'total' => array('asked' => 0, 'js' => 0, 'nojs' => 0, 'passed' => 0, 'never' => 0),
		'arms' => array(200 => array('asked' => 0, 'passed' => 0), 503 => array('asked' => 0, 'passed' => 0)), 'scanners' => 0, 'mixed' => 0, 'capped' => false);
	$from = ($now - GP_AC_DAYS * 86400) * 1000 * GP_LX_ID_MUL; $until = ($now - GP_AC_WAIT) * 1000;
	$who = array(); $page = array(); $n = 0;
	foreach ($db->each("SELECT ts, rid, ip_id, ua_id, app, hst FROM requests WHERE hst IS NOT NULL AND id >= ? AND act = 'challenge' AND cap IS NULL AND COALESCE(sh, 0) = 0"
		. " AND COALESCE(rs, '') NOT LIKE '%' || char(31) || 'TEST' || char(31) || '%' ORDER BY id LIMIT " . GP_AC_ROWS, array($from)) as $r) {
		$n++;
		$k = $r['ip_id'] . ':' . $r['ua_id'];
		if (!isset($who[$k])) {
			if ((int)$r['ts'] > $until) { continue; }
			$who[$k] = array('t' => (int)$r['ts'], 'app' => (string)$r['app'], 'st' => (int)$r['hst'], 'js' => false, 'nojs' => false, 'ok' => false);
		} elseif ($who[$k]['st'] !== (int)$r['hst']) { $who[$k]['st'] = 0; }
		if ($r['rid'] !== null) { $page[(string)$r['rid']] = $k; }
	}
	$out['capped'] = $n >= GP_AC_ROWS;
	if (!$who) { return $out; }
	foreach ($db->each('SELECT act, of FROM app_marks WHERE ts >= ?', array(($now - GP_AC_DAYS * 86400) * 1000)) as $m) {
		if (isset($page[$m['of']])) { $who[$page[$m['of']]][$m['act'] === 'app_js' ? 'js' : 'nojs'] = true; }
	}
	foreach ($db->each("SELECT ts, ip_id, ua_id FROM requests WHERE act = 'token_issued' AND id >= ?", array($from)) as $r) {
		$k = $r['ip_id'] . ':' . $r['ua_id'];
		if (isset($who[$k]) && (int)$r['ts'] >= $who[$k]['t']) { $who[$k]['ok'] = true; }
	}
	$scan = array();
	foreach ($db->each('SELECT path_id, p FROM paths') as $r) { if (gp_ac_scan_path($r['p'], $exempt)) { $scan[] = (int)$r['path_id']; } }
	foreach ($scan as $id) {
		foreach ($db->all('SELECT DISTINCT ip_id, ua_id FROM requests WHERE path_id = ? AND id >= ?', array($id, $from)) as $r) {
			$k = $r['ip_id'] . ':' . $r['ua_id'];
			if (isset($who[$k])) { unset($who[$k]); $out['scanners']++; }
		}
	}
	$apps = array();
	foreach ($who as $w) {
		if (!isset($apps[$w['app']])) { $apps[$w['app']] = array('app' => $w['app'], 'asked' => 0, 'js' => 0, 'nojs' => 0, 'passed' => 0, 'never' => 0); }
		foreach (array('asked' => true, 'js' => $w['js'], 'nojs' => $w['nojs'] && !$w['js'], 'passed' => $w['ok'], 'never' => !$w['ok']) as $c => $yes) {
			if ($yes) { $apps[$w['app']][$c]++; $out['total'][$c]++; }
		}
		if (!isset($out['arms'][$w['st']])) { $out['mixed']++; continue; }
		$out['arms'][$w['st']]['asked']++;
		if ($w['ok']) { $out['arms'][$w['st']]['passed']++; }
	}
	usort($apps, function ($a, $b) { return $b['asked'] <=> $a['asked'] ?: strcmp($a['app'], $b['app']); });
	$out['apps'] = array_slice($apps, 0, GP_AC_APPS);
	if ($rest = array_slice($apps, GP_AC_APPS)) {
		$o = array('app' => '', 'more' => count($rest));                   // no name: the other apps together
		foreach (array('asked', 'js', 'nojs', 'passed', 'never') as $c) { $o[$c] = array_sum(array_column($rest, $c)); }
		$out['apps'][] = $o;
	}
	return $out;
}

// The part of the cron job: '' when there is nothing to do, else a few words for its output.
function gp_ac_run(array $lx, $now = null) {
	$now = $now === null ? time() : (int)$now;
	if (($lx['mode'] ?? '') !== 'index' || !gp_ac_ready($lx['db'])) { return ''; }
	$old = gp_derived_read('app-check');
	if (is_array($old) && $now - (int)($old['at'] ?? 0) < GP_AC_TTL) { return ''; }
	$c = gp_ac_count($lx['db'], $now, (array)gp_cfg()['exempt_paths']);
	gp_derived_write('app-check', array('at' => $now) + $c);
	return $c['total']['asked'] . ' visitors asked';
}
function gp_ac_counted() { $d = gp_derived_read('app-check'); return is_array($d) && is_array($d['apps'] ?? null) && is_array($d['arms'] ?? null) ? $d : null; }
