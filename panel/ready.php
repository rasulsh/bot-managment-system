<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/insights.php';   // gp_shop_sql, gp_groups' cache settings

// Is a rule or block list in test mode safe to switch on? (2026.12.23) One answer for the case, the Rules page, view=details and the
// export: the counts of the snapshot (matches, valid cookies) and, from the search index, who it matched in the last 7 days.
//
// A missing cookie says something only when the visitor was asked for one. While the browser check is off or in test mode, nobody is asked,
// so "none of them had passed the check" is true of every real visitor too. "Ready" therefore needs positive evidence of automation:
//   * the check was shown to at least GP_READY_CHECKED of the visitors it matched (at least GP_READY_MIN_ASKED of them) and under
//     GP_READY_PASSED of those passed it; or
//   * at least GP_READY_HIGH of its requests score GP_WRONG_MAX_SCORE or more (they lack what a real browser sends);
// and nothing that speaks for people: no visitor with a low score who opened the basket or checkout, under 5 % of requests with a passed check.

define('GP_READY_MIN', 20);            // fewer matches in 7 days: too few to judge
define('GP_READY_MIN_ASKED', 10);      // visitors who were shown the check, before "they did not pass" counts
define('GP_READY_CHECKED', 0.8);       // ... and they are at least this share of all the visitors it matched
define('GP_READY_PASSED', 0.05);       // ... and under this share of them passed
define('GP_READY_HIGH', 0.8);          // share of the scored requests at GP_WRONG_MAX_SCORE or more
define('GP_READY_TOKEN', 5.0);         // percent of requests with a passed check that asks for a look

// The evidence per rule and block list over the last 7 days: 'rules:<id>' / 'lists:block:<id>' => array(n (requests), visitors (an
// address with its browser), ips, asked (visitors shown the check), passed (visitors with a passed check), checked (either), check
// ('yes' | 'part' | 'no'), shoppers (likely customers among them), scored and hi (scored requests, those at or over the limit), score
// (the highest, null when none)). Null without the index. $now is for tests.
function gp_ready_compute(array $lx, $now = null) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$db = $lx['db'];
	$now = $now === null ? time() : (int)$now;
	$from = ($now - 7 * 86400) * 1000 * GP_LX_ID_MUL;
	// A request an enforced IP list refused is not scored (the list acts before the checks).
	$unscored = "%\x1fIPL\\_BLOCK:%";
	$hi = (int)GP_WRONG_MAX_SCORE;
	$items = array();
	foreach ($db->each("SELECT r.rs AS rs, r.ip_id AS ip, r.ua_id AS ua, COUNT(*) AS n, SUM(r.tok = 'v') AS passed,
			SUM(r.act = 'challenge' AND COALESCE(r.sh, 0) = 0) AS asked,
			SUM(CASE WHEN r.act = '403' AND r.rs LIKE ? ESCAPE '\\' THEN 0 ELSE 1 END) AS scored,
			SUM(CASE WHEN r.act = '403' AND r.rs LIKE ? ESCAPE '\\' THEN 0 WHEN r.sc >= $hi THEN 1 ELSE 0 END) AS hi,
			MAX(CASE WHEN r.act = '403' AND r.rs LIKE ? ESCAPE '\\' THEN NULL ELSE r.sc END) AS sc
		FROM requests r WHERE r.id >= ? AND (r.rs LIKE '%RULE:%' OR r.rs LIKE '%IPL!_BLOCK:%' ESCAPE '!')
		GROUP BY r.rs, r.ip_id, r.ua_id", array($unscored, $unscored, $unscored, $from)) as $x) {
		$who = (int)$x['ip'] . ':' . (int)$x['ua'];
		$keys = array();
		foreach (explode("\x1f", trim((string)$x['rs'], "\x1f")) as $c) {
			if (strncmp($c, 'SH_', 3) === 0) { $c = substr($c, 3); }
			if (strncmp($c, 'RULE:', 5) === 0) { $keys['rules:' . substr($c, 5)] = true; }
			elseif (strncmp($c, 'IPL_BLOCK:', 10) === 0) { $keys['lists:block:' . substr($c, 10)] = true; }
		}
		foreach (array_keys($keys) as $k) {
			if (!isset($items[$k])) {
				if (count($items) >= 500) { continue; }
				$items[$k] = array('n' => 0, 'who' => array(), 'ip' => array(), 'scored' => 0, 'hi' => 0, 'score' => null);
			}
			$items[$k]['n'] += (int)$x['n'];
			$items[$k]['scored'] += (int)$x['scored'];
			$items[$k]['hi'] += (int)$x['hi'];
			if ($x['sc'] !== null) { $items[$k]['score'] = max((int)$items[$k]['score'], (int)$x['sc']); }
			$items[$k]['ip'][(int)$x['ip']] = true;
			$v = $items[$k]['who'][$who] ?? 0;          // bit 1: shown the check, bit 2: passed it
			$items[$k]['who'][$who] = $v | ((int)$x['asked'] > 0 ? 1 : 0) | ((int)$x['passed'] > 0 ? 2 : 0);
		}
	}
	if (!$items) { return array(); }
	list($basket, $checkout) = gp_shop_sql();
	$shop = array();
	foreach ($db->each("SELECT r.ip_id AS ip, r.ua_id AS ua, MAX(CASE WHEN r.act = '403' AND r.rs LIKE ? ESCAPE '\\' THEN NULL ELSE r.sc END) AS sc
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND ($basket OR $checkout) GROUP BY r.ip_id, r.ua_id",
		array($unscored, $from)) as $v) {
		if ($v['sc'] === null || (int)$v['sc'] < $hi) { $shop[(int)$v['ip'] . ':' . (int)$v['ua']] = true; }
	}
	$out = array();
	foreach ($items as $k => $i) {
		$asked = 0; $passed = 0; $checked = 0; $shoppers = 0;
		foreach ($i['who'] as $who => $bits) {
			if ($bits & 1) { $asked++; }
			if ($bits & 2) { $passed++; }
			if ($bits) { $checked++; }
			if (isset($shop[$who])) { $shoppers++; }
		}
		$visitors = count($i['who']);
		$out[$k] = array('n' => $i['n'], 'visitors' => $visitors, 'ips' => count($i['ip']), 'asked' => $asked, 'passed' => $passed, 'checked' => $checked,
			'check' => $asked === 0 ? 'no' : ($checked >= GP_READY_CHECKED * $visitors ? 'yes' : 'part'),
			'shoppers' => $shoppers, 'scored' => $i['scored'], 'hi' => $i['hi'], 'score' => $i['score']);
	}
	return $out;
}

// gp_ready_compute() through a small cache (ready.json, the same age as the groups). Null without the index: then nothing is called ready.
function gp_ready_evidence(array $lx) {
	static $memo = array();
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$key = '1|' . (string)$lx['path'];
	if (isset($memo[$key])) { return $memo[$key]; }
	$path = gv_panel_data_path('ready.json');
	$c = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
	if (is_array($c) && ($c['key'] ?? '') === $key && time() - (int)($c['at'] ?? 0) < GP_GROUPS_TTL && is_array($c['items'] ?? null)) { return $memo[$key] = $c['items']; }
	try { $items = gp_ready_compute($lx); }
	catch (\Throwable $e) { return null; }
	if ($items === null) { return null; }
	$json = json_encode(array('key' => $key, 'at' => time(), 'items' => $items), JSON_INVALID_UTF8_SUBSTITUTE);
	$tmp = $path . '.' . getmypid() . '.tmp';
	if (is_string($json) && @file_put_contents($tmp, $json) !== false) { @chmod($tmp, 0600); if (!@rename($tmp, $path)) { @unlink($tmp); } }
	return $memo[$key] = $items;
}

// The evidence of one rule or list out of gp_ready_evidence(): null without the index, an empty record when it matched nothing there.
// $kind: 'rules' | 'lists'.
function gp_ready_of($all, $kind, array $item) {
	if ($all === null) { return null; }
	$key = $kind === 'lists' ? 'lists:' . ($item['type'] ?? '') . ':' . ($item['id'] ?? '') : 'rules:' . ($item['id'] ?? '');
	return $all[$key] ?? array('n' => 0, 'visitors' => 0, 'ips' => 0, 'asked' => 0, 'passed' => 0, 'checked' => 0, 'check' => 'no',
		'shoppers' => 0, 'scored' => 0, 'hi' => 0, 'score' => null);
}

// The two kinds of positive evidence of automation: array(unsolved (shown the check and did not pass), script (scores)).
function gp_ready_automated(array $ev) {
	return array(
		$ev['check'] === 'yes' && $ev['asked'] >= GP_READY_MIN_ASKED && $ev['passed'] < GP_READY_PASSED * $ev['checked'],
		$ev['scored'] >= GP_READY_MIN && $ev['hi'] >= GP_READY_HIGH * $ev['scored']);
}

// A rule that a case about a group made, or one of the same shape: one exact browser on one network.
function gp_ready_group_rule(array $r) {
	if (strncmp((string)($r['note'] ?? ''), 'Made from a case', 16) === 0) { return true; }
	return is_array($r['ua'] ?? null) && ($r['ua']['op'] ?? '') === 'include' && ($r['ua']['type'] ?? '') === 'exact'
		&& is_array($r['asn'] ?? null) && ($r['asn']['op'] ?? '') === 'include' && empty($r['path']) && empty($r['country']);
}

// What speaks for what, in words: array(code (gp_dash_ready_hint), facts (the four things to know), bot (lines that speak for a bot),
// people (lines that speak for people), unknown (what is not known)). $r: the snapshot's numbers, $ev: gp_ready_of().
function gp_ready_lines(array $r, $list_type, $ev) {
	$hint = gp_dash_ready_hint($r, $list_type, $ev);
	$out = array('code' => $hint[0], 'label' => gp_t($hint[1]), 'facts' => array(), 'bot' => array(), 'people' => array(), 'unknown' => array());
	$tok = (float)($r['tok'] ?? 0);
	if ($tok >= GP_READY_TOKEN) { $out['people'][] = sprintf(gp_t('ready_p_cookie'), gp_num($tok, 1)); }
	if ($ev === null) { $out['unknown'][] = gp_t('ready_u_index'); return $out; }
	if ($ev['n'] === 0) { $out['unknown'][] = gp_t('ready_u_norows'); return $out; }
	$visitors = gp_plural($ev['visitors'], 'visitor');
	$out['facts'][] = sprintf(gp_t('ready_f_traffic'), gp_plural($ev['n'], 'request'), gp_plural($ev['ips'], 'address'), gp_num($ev['n'] / max(1, $ev['ips']), 1));
	$out['facts'][] = $ev['asked'] === 0 ? sprintf(gp_t('ready_f_check_no'), $visitors)
		: sprintf(gp_t('ready_f_check'), gp_num($ev['asked']), $visitors, gp_num($ev['passed']));
	$out['facts'][] = $ev['shoppers'] === 0 ? gp_t('ready_f_shop_none') : sprintf(gp_t('ready_f_shop'), gp_plural($ev['shoppers'], 'visitor'));
	$out['facts'][] = $ev['score'] === null ? gp_t('ready_f_unscored')
		: sprintf(gp_t('ready_f_score'), (int)$ev['score'], (int)round(100 * $ev['hi'] / max(1, $ev['scored'])), (int)GP_WRONG_MAX_SCORE);
	list($unsolved, $script) = gp_ready_automated($ev);
	if ($unsolved) { $out['bot'][] = sprintf(gp_t($ev['passed'] === 0 ? 'ready_b_unsolved' : 'ready_b_fewsolved'), gp_num($ev['asked']), gp_num($ev['passed'])); }
	if ($script) { $out['bot'][] = sprintf(gp_t('ready_b_script'), (int)round(100 * $ev['hi'] / $ev['scored']), (int)GP_WRONG_MAX_SCORE); }
	if ($ev['shoppers'] > 0) { $out['people'][] = sprintf(gp_t('ready_p_shop'), gp_plural($ev['shoppers'], 'visitor')); }
	if (!$unsolved && $ev['check'] === 'no') { $out['unknown'][] = gp_t('ready_u_nocheck'); }
	elseif (!$unsolved && $ev['check'] === 'part') { $out['unknown'][] = sprintf(gp_t('ready_u_partcheck'), gp_num($ev['checked']), $visitors); }
	elseif (!$unsolved && $ev['asked'] < GP_READY_MIN_ASKED) { $out['unknown'][] = sprintf(gp_t('ready_u_fewasked'), gp_num($ev['asked'])); }
	if ($ev['n'] < GP_READY_MIN) { $out['unknown'][] = sprintf(gp_t('ready_u_fewrows'), gp_num($ev['n'])); }
	if (!$unsolved && !$script) { $out['unknown'][] = gp_t('ready_u_nothing'); }
	return $out;
}
