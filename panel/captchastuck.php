<?php
// "Tried the CAPTCHA and could not solve it" (2026.12.46): the visitors of the last 7 days with at least 3 wrong or failed answers and no solve
// after them. Counted from the search index by scripts/logindex.php every half hour, shown on the page "CAPTCHA types", and as one line on the
// Overview when some of them may be customers. It only informs: a bot with a text reader gives wrong answers too, so no decision of the guard, of
// Autopilot or of the reading allowance looks at this list.
//
// An answer is logged without a device (the POST carries none), so a visitor here is an IP address with a User-Agent. Behind a shared address
// two people with the same browser are one visitor: the answers of one count for the other, and so does a solve. The page says so.
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

define('GP_CS_DAYS', 7);
define('GP_CS_TTL', 1800);
define('GP_CS_MIN', 3);                         // wrong or failed answers since the last solve
define('GP_CS_LOOK', 1000);                     // visitors looked at closely (the newest)
define('GP_CS_SHOW', 100);                      // rows of the list
define('GP_CS_ROWS', 5000);                     // requests of one visitor read
define('GP_CS_READS', 60);                      // product pages a day before the CAPTCHA that are still a person's, until the limit is measured (panel/autopilot.php)
define('GP_CS_ALLOW', 604800);

// What one CAPTCHA row says: 'ask' (a CAPTCHA was asked for), 'fail' (a wrong, late or refused answer, or a right one that got no token because of
// the minting limit), 'ok' (solved) or ''. Pure.
function gp_cs_kind($act, $cap) {
	if ($cap === 'show' || $cap === 'esc' || $cap === 'later') { return 'ask'; }
	if ($cap === 'ok') { return $act === 'token_issued' ? 'ok' : ($act === 'mint_limited' ? 'fail' : ''); }
	return in_array($cap, array('wrong', 'fail', 'exp', 'auto', 'inv'), true) ? 'fail' : '';
}

// What asked for the CAPTCHA, from the codes of the row that showed it: array(what, rule id). Pure.
function gp_cs_cause($rs) {
	$rs = (string)$rs;
	$has = function ($c) use ($rs) { return strpos($rs, "\x1f" . $c . "\x1f") !== false; };
	if ($has('READ_ASK')) { return array('allowance', ''); }
	if ($has('OVR_CAPTCHA')) { return array('override', ''); }
	if ($has('CAPT_SCORE')) { return array('score', ''); }
	if (preg_match('/\x1fRULE:([^\x1f]+)\x1f/', $rs, $m)) { return array('rule', $m[1]); }
	if ($has('CAPT_ESC')) { return array('esc', ''); }
	if ($has('CHAL_IGNORED')) { return array('ignored', ''); }
	return $has('DEV_HOUR') || $has('DEV_DAY') ? array('device', '') : array('settings', '');
}

// Everybody with enough failed answers since their last solve: 'ip_id:ua_id' => n, from (first failure), to (last), start (the first CAPTCHA of
// this run), type, rs and esc of the last CAPTCHA page, devs, and who asked for its amount of reading: read (the reading allowance did), ovr (the
// devices an override asked: gp_cs_reader says whether that was Autopilot's reader decision). Newest first.
function gp_cs_visitors($db, $now, &$capped = false) {
	$from = ($now - GP_CS_DAYS * 86400) * 1000;
	$old = $db->val('SELECT ts FROM requests WHERE cty IS NOT NULL AND ts >= ? ORDER BY ts DESC LIMIT 1 OFFSET ' . GP_CT_ROWS, array($from));
	$capped = $old !== null && $old !== false;
	if ($capped) { $from = (int)$old + 1; }
	$who = array();
	foreach ($db->each("SELECT ip_id, ua_id FROM requests WHERE cty IS NOT NULL AND ts >= ? AND (cap IN ('wrong', 'fail', 'exp', 'auto', 'inv') OR (act = 'mint_limited' AND cap = 'ok'))"
		. ' GROUP BY ip_id, ua_id HAVING COUNT(*) >= ' . GP_CS_MIN, array($from)) as $r) { $who[$r['ip_id'] . ':' . $r['ua_id']] = null; }
	if (!$who) { return array(); }
	$new = array('n' => 0, 'from' => 0, 'to' => 0, 'start' => 0, 'type' => '', 'rs' => '', 'esc' => 0, 'devs' => array(), 'read' => false, 'ovr' => array());
	foreach ($db->each('SELECT id, ts, ip_id, ua_id, dev, act, rs, esc, cap, cty, cfb FROM requests WHERE cty IS NOT NULL AND ts >= ? ORDER BY ts, id', array($from)) as $r) {
		$k = $r['ip_id'] . ':' . $r['ua_id'];
		if (!array_key_exists($k, $who)) { continue; }
		$kind = gp_cs_kind((string)$r['act'], (string)$r['cap']);
		if ($kind === '') { continue; }
		if ($kind === 'ok') { $who[$k] = null; continue; }
		$w = $who[$k] ?? $new;
		$t = intdiv((int)$r['ts'], 1000);
		if ($w['start'] === 0) { $w['start'] = $t; }
		if ($kind === 'ask') {
			$w['rs'] = (string)$r['rs']; $w['esc'] = (int)$r['esc'];
			if ((string)$r['dev'] !== '') { $w['devs'][(string)$r['dev']] = true; }
			$by = gp_cs_cause($w['rs'])[0];
			if ($by === 'allowance') { $w['read'] = true; } elseif ($by === 'override' && (string)$r['dev'] !== '') { $w['ovr'][(string)$r['dev']] = true; }
		} else {
			$w['n']++; $w['to'] = $t;
			if ($w['from'] === 0) { $w['from'] = $t; }
			$w['type'] = (string)gp_ct_solved_kind($r['cty'], $r['cfb']);
		}
		$who[$k] = $w;
	}
	$who = array_filter($who, function ($w) { return $w !== null && $w['n'] >= GP_CS_MIN; });
	uasort($who, function ($a, $b) { return $b['to'] <=> $a['to']; });
	return $who;
}

// What this visitor did in the shop: products (different ones opened), basket (0 no, 1 the basket or the checkout opened, 2 something added), adds,
// session (a normal browser session before the first CAPTCHA of this run). $limit: different product pages a person still reads on ONE day of that
// time, the busiest one (the time zone of date(), as the allowance and Autopilot count): somebody who comes every day is no program.
// early: the devices whose pages were served in that time.
// With one known device its requests from other addresses count as well.
function gp_cs_shop($db, array $w, $ip_id, $ua_id, $ua, $now, $limit, array $exempt) {
	$aj = gp_lx_has_aj($db) ? 'r.aj' : 'NULL';
	$sql = "SELECT r.id AS id, r.ts AS ts, r.m AS m, p.p AS p, r.q AS q, r.act AS act, r.sh AS sh, r.sc AS sc, r.tok AS tok, r.cap AS cap, r.dev AS dev, $aj AS aj FROM requests r LEFT JOIN paths p ON p.path_id = r.path_id WHERE ";
	$from = gp_ap_id($now - GP_CS_DAYS * 86400);
	$rows = array();
	foreach ($db->each($sql . 'r.ip_id = ? AND r.ua_id = ? AND r.id >= ? ORDER BY r.id DESC LIMIT ' . GP_CS_ROWS, array((int)$ip_id, (int)$ua_id, $from)) as $r) { $rows[(string)$r['id']] = $r; }
	if (count($w['devs']) === 1) {
		foreach ($db->each($sql . 'r.dev = ? AND r.id >= ? ORDER BY r.id DESC LIMIT ' . GP_CS_ROWS, array((string)key($w['devs']), $from)) as $r) { $rows[(string)$r['id']] = $r; }
	}
	usort($rows, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
	$seen = array(); $before = array(); $early_devs = array(); $adds = array(); $open = 0; $pages = 0; $js = false; $bad = gp_ap_claims_crawler($ua);
	foreach ($rows as $r) {
		$p = (string)$r['p']; $q = (string)$r['q']; $early = intdiv((int)$r['ts'], 1000) < $w['start'];
		if (gp_ac_scan_path($p, $exempt)) { $bad = true; }
		if ($early && (int)$r['sc'] >= GP_WRONG_MAX_SCORE) { $pages = -PHP_INT_MAX; }
		if ($early && ($r['tok'] === 'v' || ($r['act'] === 'token_issued' && (string)$r['cap'] === ''))) { $js = true; }
		if (!gp_served($r['act'], $r['sh'])) { continue; }
		if (gp_cart_add($p, $q)) { $adds[] = (int)$r['ts'] / 1000; continue; }
		if (gp_is_call((string)$r['m'], $q, $r['aj'])) { if ($early && (int)$r['aj'] === 1) { $js = true; } continue; }
		if ($early) { $pages++; if ((string)$r['dev'] !== '') { $early_devs[(string)$r['dev']] = true; } }
		if ($r['tok'] === 'v' && gp_shop_page($p, $q) !== '') { $open = 1; }
		$a = gp_al_row(array('p' => $p, 'q' => $q));
		if ($a[0] === 'product') { $seen[$a[1]] = true; if ($early) { $before[date('Ymd', intdiv((int)$r['ts'], 1000))][$a[1]] = true; } }
	}
	$flood = gp_basket_flood($adds);
	return array('products' => count($seen), 'adds' => count($adds), 'basket' => $bad || $flood ? 0 : ($adds ? 2 : $open),
		'session' => !$bad && !$flood && $js && $pages > 0 && max(array_map('count', $before) ?: array(0)) <= $limit, 'early' => $early_devs);
}

// Whether Autopilot's decision 3 asked this visitor: a device that read more than the shop's people do. $ap: gp_ap_state(). Pure.
function gp_cs_reader(array $w, array $ap) {
	foreach (array(array($ap['active'], true), array($ap['ended'], false)) as $l) {
		foreach ($l[0] as $a) {
			if ((int)($a['d'] ?? 0) === 3 && ($a['kind'] ?? '') === 'reader' && isset($w['ovr'][(string)$a['who']])
				&& ($l[1] || ((int)$a['made'] <= $w['to'] && (int)($a['ended'] ?? 0) >= $w['start']))) { return true; }
		}
	}
	return false;
}

// Product pages a day before the CAPTCHA that are still a person's: array(for most causes, when the reading allowance or Autopilot's decision 3
// asked). Those two ask because somebody read more than the free part, so everybody they ask is over the first number; the second is
// all a client may read on a day: the free part and the pages of every solve. $measured: 0 = too few people so far. Pure.
function gp_cs_limits($measured, array $packs) {
	$base = max((int)$measured, GP_CS_READS);
	return array($base, max($base, ((int)$measured > 0 ? (int)$measured : GP_CS_READS) + array_sum($packs)));
}

// Whether this visitor is on the reading allowance's list of price watchers: the device it was asked on, or its browser on this address; without a
// device on a CAPTCHA page, a device whose pages would speak for it.
function gp_cs_watcher(array $w, array $early, $ip, $ua, array $watch) {
	return isset($watch[gv_al_browser(gv_ip_net($ip), $ua)]) || array_intersect_key($watch, $w['devs'] ?: $early) !== array();
}

// The whole count. items: at most GP_CS_SHOW, possible customers first; n and possible: all that were found.
function gp_cs_count($db, $now, array $exempt = array(), $limit = 0) {
	$out = array('items' => array(), 'n' => 0, 'possible' => 0, 'looked' => 0, 'capped' => false);
	if (!gp_lx_has_cty($db)) { return $out; }
	$who = gp_cs_visitors($db, $now, $out['capped']);
	$out['n'] = count($who);
	$limits = gp_cs_limits($limit, gv_al_packs(gp_cfg())); $ap = gp_ap_state();
	$watch = array_filter(gp_al_state()['watch'], function ($x) use ($now) { return $now - (int)($x['last'] ?? 0) < GP_AL_KEEP; });
	foreach (array_slice($who, 0, GP_CS_LOOK, true) as $k => $w) {
		list($ip_id, $ua_id) = array_map('intval', explode(':', $k));
		$ip = (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array($ip_id)); $ua = (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array($ua_id));
		$s = gp_cs_shop($db, $w, $ip_id, $ua_id, $ua, $now, $limits[$w['read'] || gp_cs_reader($w, $ap) ? 1 : 0], $exempt);
		list($by, $rule) = gp_cs_cause($w['rs']);
		$possible = gp_cs_watcher($w, $s['early'], $ip, $ua, $watch) ? '' : ($s['basket'] > 0 ? 'basket' : ($s['session'] ? 'session' : ''));
		if ($possible !== '') { $out['possible']++; }
		$asn = (int)$db->val('SELECT asn FROM requests WHERE ip_id = ? AND ua_id = ? AND asn IS NOT NULL ORDER BY id DESC LIMIT 1', array($ip_id, $ua_id));
		$out['items'][] = array('id' => substr(sha1($ip . "\0" . $ua), 0, 16), 'ip' => $ip, 'ua' => substr($ua, 0, 512), 'asn' => $asn, 'dev' => count($w['devs']) === 1 ? (string)key($w['devs']) : '', 'devs' => count($w['devs']),
			'type' => $w['type'], 'n' => $w['n'], 'from' => $w['from'], 'to' => $w['to'], 'by' => $by, 'rule' => $rule, 'score' => $w['esc'], 'possible' => $possible,
			'products' => $s['products'], 'basket' => $s['basket'], 'adds' => $s['adds']);
	}
	$out['looked'] = count($out['items']);
	usort($out['items'], function ($a, $b) { return ($b['possible'] !== '') <=> ($a['possible'] !== '') ?: $b['to'] <=> $a['to']; });
	$out['items'] = array_slice($out['items'], 0, GP_CS_SHOW);
	return $out;
}

// The part of the cron job: '' when there is nothing to do, else a few words for its output.
function gp_cs_run(array $lx, $now = null) {
	$now = $now === null ? time() : (int)$now;
	if (($lx['mode'] ?? '') !== 'index' || !gp_lx_has_cty($lx['db'])) { return ''; }
	$old = gp_derived_read('captcha-stuck');
	if (is_array($old) && $now - (int)($old['at'] ?? 0) < GP_CS_TTL) { return ''; }
	$c = gp_cs_count($lx['db'], $now, (array)gp_cfg()['exempt_paths'], (int)(gp_ap_state()['people']['limit'] ?? 0));
	gp_derived_write('captcha-stuck', array('at' => $now) + $c);
	return $c['n'] . ' could not solve it, ' . $c['possible'] . ' possible customers';
}
function gp_cs_counted() { $d = gp_derived_read('captcha-stuck'); return is_array($d) && is_array($d['items'] ?? null) ? $d : null; }

// ------------------------------------------------------------------ what can be done, as things are now

// Autopilot's action behind this CAPTCHA: array(action, still active), or null. An override names a device or an address, a rule a whole group.
function gp_cs_autopilot(array $it, array $ap) {
	foreach (array(array($ap['active'], true), array($ap['ended'], false)) as $l) {
		foreach ($l[0] as $a) {
			if ($it['by'] === 'rule') { if (($a['act'] ?? '') === 'rule' && (string)($a['rule'] ?? '') === $it['rule']) { return array($a, $l[1]); } continue; }
			if ($it['by'] !== 'override' || ($a['act'] ?? '') === 'rule' || (string)$a['who'] === '' || !in_array((string)$a['who'], array($it['dev'], $it['ip']), true)) { continue; }
			if ($l[1] || ((int)$a['made'] <= $it['to'] && (int)($a['ended'] ?? 0) >= $it['from'])) { return array($a, $l[1]); }
		}
	}
	return null;
}

// For every item: auto (gp_cs_autopilot), done ('' | 'allowed' | 'undone'), do (null, or array(what, target): 'ap' an Autopilot action, 'al' the reading
// allowance, 'allow' an override of 7 days, 'group' an Autopilot rule on a whole group) and no ('' or why there is no button: devices, shared).
function gp_cs_live(array $items) {
	$ap = gp_ap_state(); $al = gp_al_mode() === 'on' ? gp_al_state() : null; $now = time();
	$keys = array();
	foreach ($items as $it) { foreach (array($it['dev'], $it['ip']) as $x) { if ($x !== '') { $keys[$x] = gp_override_key('allow', gp_identity_canon($x))[0]; } } }
	$set = array();
	if ($keys && ($conn = gp_redis())) {
		$r = gv_redis_pipeline($conn, array_map(function ($k) { return array('EXISTS', $k); }, array_values($keys)));
		if (is_array($r)) { foreach (array_keys($keys) as $i => $x) { if ((int)$r[$i] === 1) { $set[(string)$x] = true; } } }
	}
	foreach ($items as &$it) {
		$it['auto'] = gp_cs_autopilot($it, $ap); $it['done'] = ''; $it['do'] = null; $it['no'] = '';
		$aid = $it['devs'] > 1 ? '' : ($it['dev'] !== '' ? $it['dev'] : gv_al_browser(gv_ip_net($it['ip']), $it['ua']));
		if (isset($set[$it['dev']]) || isset($set[$it['ip']])) { $it['done'] = 'allowed'; continue; }
		if ($it['by'] === 'allowance' && $al !== null && $aid !== '') {
			if ((int)($al['free'][$aid]['until'] ?? 0) > $now) { $it['done'] = 'undone'; continue; }
			$it['do'] = array('al', $aid); continue;
		}
		if ($it['auto'] !== null && $it['auto'][1] && $it['auto'][0]['act'] !== 'rule') { $it['do'] = array('ap', (string)$it['auto'][0]['key']); continue; }
		if ($it['auto'] !== null && !$it['auto'][1] && $it['auto'][0]['act'] !== 'rule' && ($it['auto'][0]['end'] ?? '') === 'undone_owner') { $it['done'] = 'undone'; }
		if ($it['dev'] !== '') { $it['do'] = array('allow', $it['dev']); continue; }
		if ($it['devs'] === 0 && gp_ap_net_kind($it['asn'], $it['ip']) !== 'mobile') { $it['do'] = array('allow', $it['ip']); continue; }
		if ($it['auto'] !== null && $it['auto'][1]) { $it['do'] = array('group', (string)$it['auto'][0]['key']); continue; }
		$it['no'] = $it['devs'] > 1 ? 'devices' : 'shared';
	}
	unset($it);
	return $items;
}

// Possible customers who still cannot get in: the number of the Overview's line.
function gp_cs_open(?array $counted) {
	if ($counted === null) { return 0; }
	$all = array_filter($counted['items'], function ($it) { return $it['possible'] !== ''; });
	$done = count(array_filter(gp_cs_live($all), function ($it) { return $it['done'] !== ''; }));
	return max(0, (int)$counted['possible'] - $done);
}

// The button of one row. $what is what the button said: when things have changed since the page was opened, nothing is done.
// Returns array(ok, message, undo for the message or null).
function gp_cs_do($id, $what, $actor, $ip) {
	$it = null;
	foreach (gp_cs_counted()['items'] ?? array() as $x) { if ($x['id'] === (string)$id) { $it = gp_cs_live(array($x))[0]; } }
	if ($it === null || $it['do'] === null || $it['do'][0] !== (string)$what) { return array(false, gp_t('cs_gone'), null); }
	list($do, $on) = $it['do'];
	if ($do === 'al') {
		$r = gp_al_undo($on, $actor, $ip);
		return array($r === 'ok' || $r === 'later', gp_t($r === 'ok' ? 'al_undo_ok' : ($r === 'later' ? 'al_undo_later' : 'ap_undo_' . $r)), null);
	}
	if ($do === 'ap' || $do === 'group') { $r = gp_ap_undo($on, $actor, $ip); return array($r === 'ok' || $r === 'later', gp_t('ap_undo_' . $r), null); }
	$s = gp_case_override('allow', $on, GP_CS_ALLOW, $actor, $ip);
	if ($s === null) { return array(false, gp_t('ovr_err_redis'), null); }
	return array(true, sprintf(gp_t('cs_allowed'), $s['identity']), gp_undo('overrides', array('override' => 'undo', 'identity' => $s['identity'], 'kind' => 'allow', 'prev_kind' => $s['prev_kind'], 'prev_ttl' => $s['prev_ttl'])));
}
