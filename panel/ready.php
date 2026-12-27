<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/insights.php';   // gp_shop_sql, gp_groups' cache settings
require_once __DIR__ . '/confirm.php';    // gp_marks: the confirmed customers

// Is a rule or block list in test mode safe to switch on? (2026.12.23) One answer for the case, the Rules page, view=details and the
// export: the counts of the snapshot (matches, valid cookies) and, from the search index, who it matched in the last 7 days. That count
// takes seconds on a big index, so since 2026.12.24 the index job makes and stores it (gp_derive below) and the pages only read it.
//
// A missing cookie says something only when the visitor was asked for one. While the browser check is off or in test mode, nobody is asked,
// so "none of them had passed the check" is true of every real visitor too. "Ready" therefore needs positive evidence of automation:
//   * the check was shown to at least GP_READY_CHECKED of the visitors it matched (at least GP_READY_MIN_ASKED of them) and under
//     GP_READY_PASSED of those passed it; or
//   * at least GP_READY_HIGH of its requests score GP_WRONG_MAX_SCORE or more (they lack what a real browser sends);
//   * at least GP_READY_HIGH of its requests come from visitors that flooded the basket (gp_flooders);
// and nothing much that speaks for people: under 5 % of requests with a passed check, and only a few possible customers (visitors with a
// low score who opened the basket or checkout). Since 2026.12.32 a few of those do not block "ready", because any bot can send those
// requests; they are counted on their own and the panel warns about them. From GP_READY_POSSIBLE_MIN visitors who are also at least
// GP_READY_POSSIBLE of all it matched, the rule looks like it matches ordinary traffic and asks for a look.
//
// A CONFIRMED customer (2026.12.35: the shop called gv_confirm_customer() after a verified payment, panel/confirm.php) is another matter: a bot
// cannot fake the payment. One is enough: whatever else speaks for automation, the rule is never "ready", and the panel names the customers
// and links to their requests (gp_ready_customers). While the payment marks of the last 30 days are not all read, nothing is "ready" either.

define('GP_READY_MIN', 20);            // fewer matches in 7 days: too few to judge
define('GP_READY_MIN_ASKED', 10);      // visitors who were shown the check, before "they did not pass" counts
define('GP_READY_CHECKED', 0.8);       // ... and they are at least this share of all the visitors it matched
define('GP_READY_PASSED', 0.05);       // ... and under this share of them passed
define('GP_READY_HIGH', 0.8);          // share of the scored requests at GP_WRONG_MAX_SCORE or more
define('GP_READY_TOKEN', 5.0);         // percent of requests with a passed check that asks for a look
define('GP_READY_POSSIBLE_MIN', 3);    // possible customers that ask for a look: at least this many ...
define('GP_READY_POSSIBLE', 0.05);     // ... and this share of the visitors it matched
define('GP_READY_CUSTOMERS', 10);      // confirmed customers named per rule (all of them are counted)
define('GP_READY_MARKS_BUDGET', 20.0); // seconds a count spends on reading old payment marks; the next one goes on
define('GP_READY_LINK_IPS', 40);       // the most addresses of possible customers kept for the alert's links to their requests

// The evidence per rule and block list over the last 7 days: 'rules:<id>' / 'lists:block:<id>' => array(n (requests), visitors (an
// address with its browser), ips, asked (visitors shown the check), passed (visitors with a passed check), checked (either), check
// ('yes' | 'part' | 'no'), possible (possible customers among them), flooders and flood_n (visitors that flooded the basket, and their
// matched requests), possible_ips (the addresses of the possible customers, the most matched requests first, GP_READY_LINK_IPS at most)
// and possible_ips_n (how many there are), scored and hi (scored requests, those at or over the limit), score (the highest, null when none),
// paid (confirmed customers among them, never counted as possible), customers (GP_READY_CUSTOMERS of them: gp_ready_paid) and paid_open
// (true: not every payment mark is read yet)). Null without the index. $now is for tests. $open: paid_open, for the caller.
function gp_ready_compute(array $lx, $now = null, &$open = false) {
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
		foreach (gp_ready_codes($x['rs']) as $k) {
			if (!isset($items[$k])) {
				if (count($items) >= 500) { continue; }
				$items[$k] = array('n' => 0, 'who' => array(), 'who_n' => array(), 'ip' => array(), 'scored' => 0, 'hi' => 0, 'score' => null);
			}
			$items[$k]['n'] += (int)$x['n'];
			$items[$k]['scored'] += (int)$x['scored'];
			$items[$k]['hi'] += (int)$x['hi'];
			if ($x['sc'] !== null) { $items[$k]['score'] = max((int)$items[$k]['score'], (int)$x['sc']); }
			$items[$k]['ip'][(int)$x['ip']] = true;
			$v = $items[$k]['who'][$who] ?? 0;          // bit 1: shown the check, bit 2: passed it
			$items[$k]['who'][$who] = $v | ((int)$x['asked'] > 0 ? 1 : 0) | ((int)$x['passed'] > 0 ? 2 : 0);
			$items[$k]['who_n'][$who] = ($items[$k]['who_n'][$who] ?? 0) + (int)$x['n'];
		}
	}
	if (!$items) { return array(); }
	list($basket, $checkout) = gp_shop_sql();
	$served = gp_served_sql();                 // as for a stopped customer: a page that was only checked or blocked says nothing
	$shop = array(); $shop_ips = array();
	foreach ($db->each("SELECT r.ip_id AS ip, r.ua_id AS ua, MAX(CASE WHEN r.act = '403' AND r.rs LIKE ? ESCAPE '\\' THEN NULL ELSE r.sc END) AS sc
		FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE r.id >= ? AND $served AND ($basket OR $checkout) GROUP BY r.ip_id, r.ua_id",
		array($unscored, $from)) as $v) {
		if ($v['sc'] === null || (int)$v['sc'] < $hi) { $shop[(int)$v['ip'] . ':' . (int)$v['ua']] = true; $shop_ips[(int)$v['ip']] = true; }
	}
	foreach (gp_ignored_checks($db, array_keys($shop_ips), $from) as $who => $unused) { unset($shop[$who]); }
	$flood = gp_flooders($db, $now - 7 * 86400);
	$marks = gp_marks($now, GP_READY_MARKS_BUDGET);
	$open = !$marks['complete'];
	$paid = $marks['marks'] ? gp_ready_paid($db, gp_marks_set($marks['marks'], $db), $now) : array();
	$out = array();
	foreach ($items as $k => $i) {
		$asked = 0; $passed = 0; $checked = 0; $possible = 0; $flooders = 0; $flood_n = 0; $theirs = array();
		foreach ($i['who'] as $who => $bits) {
			if ($bits & 1) { $asked++; }
			if ($bits & 2) { $passed++; }
			if ($bits) { $checked++; }
			if (isset($flood[$who])) { $flooders++; $flood_n += $i['who_n'][$who]; }
			elseif (isset($shop[$who]) && !isset($paid[$k]['who'][$who])) { $possible++; $ip = (int)$who; $theirs[$ip] = ($theirs[$ip] ?? 0) + $i['who_n'][$who]; }
		}
		arsort($theirs);
		$their_ips = array();
		foreach (array_slice(array_keys($theirs), 0, GP_READY_LINK_IPS) as $ip) { $their_ips[] = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($ip)); }
		$visitors = count($i['who']);
		$out[$k] = array('n' => $i['n'], 'visitors' => $visitors, 'ips' => count($i['ip']), 'asked' => $asked, 'passed' => $passed, 'checked' => $checked,
			'check' => $asked === 0 ? 'no' : ($checked >= GP_READY_CHECKED * $visitors ? 'yes' : 'part'),
			'possible' => $possible, 'possible_ips' => $their_ips, 'possible_ips_n' => count($theirs), 'flooders' => $flooders, 'flood_n' => $flood_n, 'scored' => $i['scored'], 'hi' => $i['hi'], 'score' => $i['score'],
			'paid' => $paid[$k]['paid'] ?? 0, 'customers' => $paid[$k]['customers'] ?? array(), 'paid_open' => $open);
	}
	return $out;
}

// The rules and block lists named by a row's reasons (acting or only recording): list of 'rules:<id>' and 'lists:block:<id>'.
function gp_ready_codes($rs) {
	$keys = array();
	foreach (explode("\x1f", trim((string)$rs, "\x1f")) as $c) {
		if (strncmp($c, 'SH_', 3) === 0) { $c = substr($c, 3); }
		if (strncmp($c, 'RULE:', 5) === 0) { $keys['rules:' . substr($c, 5)] = true; }
		elseif (strncmp($c, 'IPL_BLOCK:', 10) === 0) { $keys['lists:block:' . substr($c, 10)] = true; }
	}
	return array_keys($keys);
}

// The confirmed customers each rule and block list matched in the last 7 days: 'rules:<id>' / 'lists:block:<id>' => array(paid (how many),
// who ("ip_id:ua_id" of their requests), customers (the GP_READY_CUSTOMERS with the most matched requests: list of array(dev ('' when the
// shop's mark has none), ips (GP_FILTER_MAX_VALUES at most, the most matched requests first), ua, n (matched requests), bare (those of them
// without a device id), last (unix time)))). $set: gp_marks_set(). The same rule as gp_marks_confirms (by device id, or for a request
// without one by address and browser within GP_MARKS_WINDOW of the payment), asked per customer: no limit on rows, so none is missed.
// One customer's requests with and without a device id count as one when their address and browser had one device in the marks.
function gp_ready_paid($db, array $set, $now) {
	$from = $now - 7 * 86400;
	$found = array();
	$cols = 'SELECT r.rs AS rs, r.ip_id AS ip, r.ua_id AS ua, COUNT(*) AS n, MAX(r.ts) AS last FROM requests r WHERE ';
	$ruled = " AND (r.rs LIKE '%RULE:%' OR r.rs LIKE '%IPL!_BLOCK:%' ESCAPE '!') GROUP BY r.rs, r.ip_id, r.ua_id";
	$add = function ($dev, $id, array $x, $bare) use (&$found) {
		foreach (gp_ready_codes($x['rs']) as $k) {
			if (!isset($found[$k][$id])) { $found[$k][$id] = array('dev' => $dev, 'ip' => array(), 'ua' => array(), 'n' => 0, 'bare' => 0, 'last' => 0); }
			$c = &$found[$k][$id];
			$c['n'] += (int)$x['n'];
			if ($bare) { $c['bare'] += (int)$x['n']; }
			$c['last'] = max($c['last'], intdiv((int)$x['last'], 1000));
			$c['ip'][(int)$x['ip']] = ($c['ip'][(int)$x['ip']] ?? 0) + (int)$x['n'];
			$c['ua'][(int)$x['ua']] = ($c['ua'][(int)$x['ua']] ?? 0) + (int)$x['n'];
			$c['who'][(int)$x['ip'] . ':' . (int)$x['ua']] = true;
			unset($c);
		}
	};
	foreach (array_keys($set['devs']) as $dev) {
		$dev = (string)$dev;                                        // an all-digit id is an integer key
		foreach ($db->each($cols . 'r.dev = ? AND r.id >= ?' . $ruled, array($dev, $from * 1000 * GP_LX_ID_MUL)) as $x) { $add($dev, 'd' . $dev, $x, false); }
	}
	// The "+" keeps SQLite on the address: a common browser has far more rows.
	foreach ($set['who'] as $who => $times) {
		// The times around its payments, joined where they overlap so that no request counts twice.
		sort($times, SORT_NUMERIC);
		$spans = array();
		foreach ($times as $t) {
			$a = max($from, $t - GP_MARKS_WINDOW); $b = $t + GP_MARKS_WINDOW;
			if ($b < $from) { continue; }
			$i = count($spans) - 1;
			if ($i >= 0 && $a <= $spans[$i][1]) { $spans[$i][1] = $b; } else { $spans[] = array($a, $b); }
		}
		if (!$spans) { continue; }
		list($ip, $ua) = explode("\0", (string)$who, 2);
		$ids = $db->one('SELECT (SELECT ip_id FROM ips WHERE ip = ?) AS ip, (SELECT ua_id FROM ua WHERE ua = ?) AS ua', array($ip, $ua));
		if (!$ids || $ids['ip'] === null || $ids['ua'] === null) { continue; }
		$own = array_keys($set['owner'][$who] ?? array());
		$dev = count($own) === 1 ? (string)$own[0] : '';
		foreach ($spans as $s) {
			foreach ($db->each($cols . "r.ip_id = ? AND +r.ua_id = ? AND COALESCE(r.dev, '') = '' AND r.id >= ? AND r.id < ?" . $ruled,
				array((int)$ids['ip'], (int)$ids['ua'], (int)($s[0] * 1000) * GP_LX_ID_MUL, (int)($s[1] * 1000 + 1) * GP_LX_ID_MUL)) as $x) {
				$add($dev, $dev !== '' ? 'd' . $dev : 'w' . $who, $x, true);
			}
		}
	}
	$out = array();
	foreach ($found as $k => $all) {
		uasort($all, function ($a, $b) { return ($b['n'] - $a['n']) ?: ($b['last'] - $a['last']); });
		$out[$k] = array('paid' => count($all), 'who' => array(), 'customers' => array());
		foreach ($all as $c) {
			$out[$k]['who'] += $c['who'];
			if (count($out[$k]['customers']) >= GP_READY_CUSTOMERS) { continue; }
			arsort($c['ip']); arsort($c['ua']);
			$ips = array();
			foreach (array_slice(array_keys($c['ip']), 0, GP_FILTER_MAX_VALUES) as $id) { $ips[] = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($id)); }
			$out[$k]['customers'][] = array('dev' => $c['dev'], 'ips' => $ips, 'ua' => (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array(key($c['ua']))),
				'n' => $c['n'], 'bare' => $c['bare'], 'last' => $c['last']);
		}
	}
	return $out;
}

// Count the groups, the stopped real people and the evidence of the test rules when they are due, and store them. Called only by the
// index job (scripts/logindex.php), never by a page: one process at a time (a lock that is not waited for). Returns array(ran (names of
// what was counted), busy (another process is counting), error (words, '' when all went well), seconds).
function gp_derive(array $lx, $now = null) {
	$out = array('ran' => array(), 'busy' => false, 'error' => '', 'seconds' => 0.0);
	if (($lx['mode'] ?? '') !== 'index') { return $out; }
	$old = umask(0077);
	$lock = @fopen(gv_panel_data_path('derived.lock'), 'c');
	umask($old);
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
		if ($lock) { fclose($lock); }
		$out['busy'] = true;
		return $out;
	}
	$t0 = microtime(true);
	$now = $now === null ? time() : (int)$now;
	try {
		$since = gp_cases_since();
		$key = gp_groups_key($lx);
		$c = gp_derived_read('groups');
		// A decision or its Undo changes which requests count: count again without waiting.
		if ($c === null || ($c['key'] ?? '') !== $key || ($c['since'] ?? '') !== md5((string)json_encode($since)) || $now - (int)($c['at'] ?? 0) >= GP_GROUPS_TTL) {
			$g = gp_groups_compute($lx, $now);
			if ($g !== null) {
				$g['wrong'] = gp_wrong_compute($lx, $since, $now);
				$g['key'] = $key;
				$g['since'] = md5((string)json_encode($since));
				if (!gp_derived_write('groups', $g)) { $out['error'] = 'cannot write ' . gv_panel_data_path('groups.json'); }
				$out['ran'][] = 'groups';
			}
		}
		$key = gp_ready_key($lx);
		$c = gp_derived_read('ready');
		// Payment marks still to be read: go on with the next run, nothing is called ready until then.
		if ($c === null || ($c['key'] ?? '') !== $key || !empty($c['open']) || $now - (int)($c['at'] ?? 0) >= GP_GROUPS_TTL) {
			$open = false;
			$items = gp_ready_compute($lx, $now, $open);
			if ($items !== null) {
				if (!gp_derived_write('ready', array('key' => $key, 'at' => $now, 'open' => $open, 'items' => $items))) { $out['error'] = 'cannot write ' . gv_panel_data_path('ready.json'); }
				$out['ran'][] = 'test rules';
			}
		}
	} catch (\Throwable $e) {
		$out['error'] = substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
	}
	$out['seconds'] = round(microtime(true) - $t0, 2);
	flock($lock, LOCK_UN);
	fclose($lock);
	return $out;
}

function gp_ready_key(array $lx) { return '5|' . (string)$lx['path']; }

// The stored evidence, as gp_derive wrote it: the items of gp_ready_compute() plus '@at' (when the count started), false while there is
// no result yet, null without the index. A page never counts anything here.
function gp_ready_evidence(array $lx) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	$c = gp_derived_read('ready');
	if ($c === null || ($c['key'] ?? '') !== gp_ready_key($lx) || !is_array($c['items'] ?? null)) { return false; }
	return $c['items'] + array('@at' => (int)($c['at'] ?? 0));
}

// The evidence of one rule or list out of gp_ready_evidence(): null without the index, false when it is not known yet (no result, or it
// has no record there and was made or changed after the count; a record it does have stays until the next count), an empty record when it matched nothing there. $kind: 'rules' | 'lists'.
function gp_ready_of($all, $kind, array $item) {
	if ($all === null || $all === false) { return $all; }
	$key = $kind === 'lists' ? 'lists:' . ($item['type'] ?? '') . ':' . ($item['id'] ?? '') : 'rules:' . ($item['id'] ?? '');
	if (!isset($all[$key]) && isset($all['@at']) && max((int)($item['created_at'] ?? 0), (int)($item['updated_at'] ?? 0)) >= $all['@at']) { return false; }
	return $all[$key] ?? array('n' => 0, 'visitors' => 0, 'ips' => 0, 'asked' => 0, 'passed' => 0, 'checked' => 0, 'check' => 'no',
		'possible' => 0, 'possible_ips' => array(), 'possible_ips_n' => 0, 'flooders' => 0, 'flood_n' => 0, 'scored' => 0, 'hi' => 0, 'score' => null,
		'paid' => 0, 'customers' => array(), 'paid_open' => false);
}

// The three kinds of positive evidence of automation: array(unsolved (shown the check and did not pass), script (scores), flood (the
// requests come from visitors that flooded the basket)).
function gp_ready_automated(array $ev) {
	return array(
		$ev['check'] === 'yes' && $ev['asked'] >= GP_READY_MIN_ASKED && $ev['passed'] < GP_READY_PASSED * $ev['checked'],
		$ev['scored'] >= GP_READY_MIN && $ev['hi'] >= GP_READY_HIGH * $ev['scored'],
		$ev['n'] >= GP_READY_MIN && ($ev['flood_n'] ?? 0) >= GP_READY_HIGH * $ev['n']);
}

// Whether the possible customers among what a rule matched are too many to call a few (GP_READY_POSSIBLE_MIN, GP_READY_POSSIBLE).
function gp_ready_many_possible(array $ev) {
	$p = (int)($ev['possible'] ?? 0);
	return $p >= GP_READY_POSSIBLE_MIN && $p >= GP_READY_POSSIBLE * (int)($ev['visitors'] ?? 0);
}

// A rule that a case about a group made, or one of the same shape: one exact browser on one network.
function gp_ready_group_rule(array $r) {
	// Both notes: rules made before 2026.12.28 say "case", newer ones "alert".
	if (preg_match('/^Made from (a case|an alert)/', (string)($r['note'] ?? ''))) { return true; }
	return is_array($r['ua'] ?? null) && ($r['ua']['op'] ?? '') === 'include' && ($r['ua']['type'] ?? '') === 'exact'
		&& is_array($r['asn'] ?? null) && ($r['asn']['op'] ?? '') === 'include' && empty($r['path']) && empty($r['country']);
}

// What speaks for what, in words: array(code (gp_dash_ready_hint), facts (the four things to know), bot (lines that speak for a bot),
// people (lines that speak for people), weak (those of them a bot can fake: basket use), unknown (what is not known), warn (words about possible customers, '' when none),
// possible_ips and possible_ips_n (their addresses, as gp_ready_compute()), paid and customers (the confirmed customers, for
// gp_ready_customers_html()).
// $r: the snapshot's numbers, $ev: gp_ready_of().
function gp_ready_lines(array $r, $list_type, $ev) {
	$hint = gp_dash_ready_hint($r, $list_type, $ev);
	$out = array('code' => $hint[0], 'label' => gp_t($hint[1]), 'facts' => array(), 'bot' => array(), 'people' => array(), 'unknown' => array(), 'learn' => false, 'warn' => '', 'weak' => array(), 'paid' => 0, 'customers' => array());
	if ($list_type !== 'allow' && is_array($ev) && !empty($ev['paid'])) {
		$out['paid'] = (int)$ev['paid']; $out['customers'] = (array)($ev['customers'] ?? array());
		$out['people'][] = sprintf(gp_t($out['paid'] === 1 ? 'ready_p_paid_one' : 'ready_p_paid'), gp_num($out['paid']));
	}
	$tok = (float)($r['tok'] ?? 0);
	if ($tok >= GP_READY_TOKEN) { $out['people'][] = sprintf(gp_t('ready_p_cookie'), gp_num($tok, 1)); }
	if ($ev === null) { $out['unknown'][] = gp_t('ready_u_index'); return $out; }
	if ($ev === false) { $out['unknown'][] = gp_t('ready_u_later'); return $out; }
	if ($ev['n'] === 0) { $out['unknown'][] = gp_t('ready_u_norows'); return $out; }
	$visitors = gp_plural($ev['visitors'], 'visitor');
	$out['facts'][] = sprintf(gp_t('ready_f_traffic'), gp_plural($ev['n'], 'request'), gp_plural($ev['ips'], 'address'), gp_num($ev['n'] / max(1, $ev['ips']), 1));
	$out['facts'][] = $ev['asked'] === 0 ? sprintf(gp_t('ready_f_check_no'), $visitors)
		: sprintf(gp_t('ready_f_check'), gp_num($ev['asked']), $visitors, gp_num($ev['passed']));
	$out['facts'][] = $ev['possible'] === 0 ? gp_t('ready_f_shop_none') : sprintf(gp_t('ready_f_shop'), gp_plural($ev['possible'], 'visitor'));
	$out['facts'][] = $ev['score'] === null ? gp_t('ready_f_unscored')
		: sprintf(gp_t('ready_f_score'), (int)$ev['score'], (int)round(100 * $ev['hi'] / max(1, $ev['scored'])), (int)GP_WRONG_MAX_SCORE);
	list($unsolved, $script, $flood) = gp_ready_automated($ev);
	if (!empty($ev['flooders'])) { $out['bot'][] = sprintf(gp_t('ready_b_flood'), gp_plural($ev['flooders'], 'visitor'), gp_num($ev['flood_n']), gp_num($ev['n'])); }
	if ($unsolved) { $out['bot'][] = sprintf(gp_t($ev['passed'] === 0 ? 'ready_b_unsolved' : 'ready_b_fewsolved'), gp_num($ev['asked']), gp_num($ev['passed'])); }
	if ($script) { $out['bot'][] = sprintf(gp_t('ready_b_script'), (int)round(100 * $ev['hi'] / $ev['scored']), (int)GP_WRONG_MAX_SCORE); }
	if ($ev['possible'] > 0) {
		$out['people'][] = $out['weak'][] = sprintf(gp_t('ready_p_shop'), gp_plural($ev['possible'], 'visitor'));
		$out['warn'] = sprintf(gp_t('ready_warn_possible'), gp_plural($ev['possible'], 'visitor'), gp_num($ev['visitors']));
		$out['possible_ips'] = (array)($ev['possible_ips'] ?? array());
		$out['possible_ips_n'] = (int)($ev['possible_ips_n'] ?? 0);
	}
	if (!empty($ev['paid_open'])) { $out['unknown'][] = gp_t('ready_u_marks'); }
	// Switching the check on can only teach something where it was not shown, or shown to too few (2026.12.24).
	if (!$unsolved && $ev['check'] === 'no') { $out['unknown'][] = gp_t('ready_u_nocheck'); $out['learn'] = true; }
	elseif (!$unsolved && $ev['check'] === 'part') { $out['unknown'][] = sprintf(gp_t('ready_u_partcheck'), gp_num($ev['checked']), $visitors); $out['learn'] = true; }
	elseif (!$unsolved && $ev['asked'] < GP_READY_MIN_ASKED) { $out['unknown'][] = sprintf(gp_t('ready_u_fewasked'), gp_num($ev['asked'])); $out['learn'] = true; }
	if ($ev['n'] < GP_READY_MIN) { $out['unknown'][] = sprintf(gp_t('ready_u_fewrows'), gp_num($ev['n'])); }
	if (!$unsolved && !$script && !$flood) { $out['unknown'][] = gp_t('ready_u_nothing'); }
	return $out;
}

// ------------------------------------------------------------------ the confirmed customers a rule matched, by name (2026.12.35)

// What a customer is called in the panel: the device id, or the address when the shop's mark has none, then the browser.
function gp_ready_customer_name(array $c) {
	return ((string)$c['dev'] !== '' ? (string)$c['dev'] : (string)($c['ips'][0] ?? '')) . ' · ' . gp_ua_short((string)$c['ua']);
}

// The Traffic pages with one customer's requests of the last 7 days: list of array(words, href). By device id; the requests without one by
// address and browser, on a link of their own when there are both. "x=0": nothing is hidden there.
function gp_ready_customer_links(array $c, $now = null) {
	$q = array('r' => 'logs', 'from' => date('Y-m-d', ($now === null ? time() : (int)$now) - 7 * 86400), 'x' => '0');
	$url = function (array $f) use ($q) { return 'index.php?' . http_build_query($q + $f); };
	$out = array();
	if ((string)$c['dev'] !== '') { $out[] = array(gp_t('ready_paid_look'), $url(array('dev' => $c['dev']))); }
	if ((int)$c['bare'] > 0 || !$out) { $out[] = array(gp_t($out ? 'ready_paid_look_bare' : 'ready_paid_look'), $url(array('ip' => implode(',', $c['ips']), 'ua' => $c['ua']))); }
	return $out;
}

// The list of them, for the alert, the readiness table and the rule editor ($l: gp_ready_lines()); '' when there is none. Device ids,
// addresses and browser names come from requests: every value goes through gp_e().
function gp_ready_customers_html(array $l) {
	if (empty($l['paid']) || !$l['customers']) { return ''; }
	$h = '<ul class="g-evl g-paid" data-ready-customers="' . (int)$l['paid'] . '">';
	foreach ($l['customers'] as $c) {
		$h .= '<li><bdi class="g-ltr">' . gp_e(gp_ready_customer_name($c)) . '</bdi>, ' . gp_e(sprintf(gp_t('ready_paid_n'), gp_plural($c['n'], 'request'), gp_age($c['last'])));
		foreach (gp_ready_customer_links($c) as $a) { $h .= ' <a class="g-lnk" href="' . gp_e($a[1]) . '">' . gp_e($a[0]) . '</a>'; }
		$h .= '</li>';
	}
	if ($l['paid'] > count($l['customers'])) { $h .= '<li>' . gp_e(sprintf(gp_t('ready_paid_more'), gp_num($l['paid'] - count($l['customers'])))) . '</li>'; }
	return $h . '</ul>';
}
