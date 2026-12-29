<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// What can be decided on a case (panel/insights.php: gp_cases), doing it, and undoing it (2026.12.22). Every step goes through the same
// functions as the Rules, IP lists and Decisions pages, so it is validated and audit-logged like a change made there; the steps are
// remembered in cases.json so that one Undo puts everything back.

define('GP_CASE_ALLOW_TTL', 86400);      // "let them in for 24 hours"
define('GP_CASE_ALLOW_MAX', 10);         // addresses one decision lets in

// The cases as they are now, for the Cases page and a decision on one of them. $lx: the index state, filled for the caller.
function gp_cases_now($role, &$lx = null, &$at = null) {
	$hin = gp_health_inputs();
	$lx = gp_lx_state();
	$gl = gp_groups($lx);
	$ready = gp_ready_evidence($lx);
	$at = gp_derived_at($gl, $ready);
	return gp_cases(array('snapshot' => $hin['snapshot'], 'alerts' => gp_health_alerts($hin), 'groups' => is_array($gl) ? $gl['groups'] : null,
		'seen' => is_array($gl) ? ($gl['seen'] ?? null) : null, 'main' => is_array($gl) ? (string)($gl['main'] ?? '') : '', 'main_set' => !empty($gl['main_set']), 'wrong' => is_array($gl) ? ($gl['wrong'] ?? null) : null,
		'ready' => $ready, 'rules' => gp_rules_state()['rules'], 'lists' => gp_iplists_state()['lists'], 'role' => $role, 'done' => gp_cases_done(),
		'scale' => $hin['captcha_scale'] ?? array(), 'autopilot' => gp_ap_state()));
}

// The choices of one case, the recommended one first: value => array(label, one line, the button's words). Empty: nothing to decide here.
function gp_case_choices(array $case, $role) {
	$out = array();
	$d = (array)$case['data'];
	if (!gp_acl_allows($role, 'dashboard', 'POST')) { return $out; }
	$allow = gp_acl_allows($role, 'overrides', 'POST');
	switch ($case['kind']) {
		case 'wrong':
			// Keeping the block comes first, so it is preselected, in every case (2026.12.32): basket use, a token and a low score are free to
			// fake, and a program can solve a CAPTCHA too. Allowing or returning a rule to monitor mode is never chosen for the owner.
			$out['keep'] = array(gp_t('cc_keep'), gp_t('cc_keep_x'), gp_t('cc_keep'));
			$by = (string)$d['by'];
			if (strncmp($by, 'rule:', 5) === 0) { $out['let_test'] = array(gp_t('cc_let_test_rule'), gp_t('cc_let_test_x'), gp_t('cb_undo_block')); }
			elseif (strncmp($by, 'list:', 5) === 0 && gp_case_list_editable(substr($by, 5))) { $out['let_test'] = array(gp_t('cc_let_test_list'), gp_t('cc_let_test_x'), gp_t('cb_undo_block')); }
			if ($allow) { $out['allow'] = array(gp_t('cc_allow'), gp_t(isset($out['let_test']) ? 'cc_allow_x' : 'cc_allow_x_limit'), gp_t('cb_allow')); }
			break;
		case 'group':
			// A rule that names one exact browser on one network; without both, the Rules page is the place. It only ever starts in test
			// mode (it counts, it stops nobody): switching it on is a second decision, on the Rules page or as a case of its own.
			// A browser spread over a country gets a CAPTCHA rule only: a block there would also meet everyone who runs that browser.
			$spread = ($d['by'] ?? 'net') === 'cc';
			if (($spread ? (string)$d['cc'] !== '' : (int)$d['asn'] > 0) && (string)$d['ua'] !== '') {
				$reach = sprintf(gp_t('cc_reach'), gp_num((int)$d['n']), gp_num((int)$d['ips']));
				$out['captcha'] = array(gp_t('cc_captcha'), $reach, gp_t('cb_test'));
				if (!$spread) { $out['block'] = array(gp_t('cc_block'), $reach, gp_t('cb_test_block')); }
			}
			$out['watch'] = array(gp_t('cc_watch'), gp_t('cc_watch_x'), gp_t('cb_watch'));
			break;
		case 'ready':
			$sure = ($d['state'] ?? '') === 'ready';
			if ($d['of'] === 'rules' || gp_case_list_editable((string)($d['item']['id'] ?? ''))) { $out['enforce'] = array(gp_t('cc_enforce'), gp_t('cc_enforce_x'), gp_t('cc_enforce')); }
			// Without proof that it matches only automated traffic, with possible customers among what it matched (2026.12.32: the title
			// says to check them first), and for a rule that names an app's browser (it may stop the app's visitors), keeping it in
			// monitor mode is the preselected choice.
			$first = !$sure || (string)($d['lines']['warn'] ?? '') !== '' || gp_case_rule_inapp((array)($d['item'] ?? array())) !== '';
			$out['wait'] = array(gp_t('cc_wait'), gp_t($first ? 'cc_wait_unsure_x' : 'cc_wait_x'), gp_t('cb_hide7'));
			if ($first) { $out = array('wait' => $out['wait']) + $out; }
			break;
		case 'captcha':
			$out['hide'] = array(gp_t('cc_bots_only'), gp_t('cc_hide7_x'), gp_t('cb_hide7'));
			break;
		case 'scale':
			$out['later'] = array(gp_t('cc_later'), gp_t('cc_later_x'), gp_t('cb_hide1'));
			break;
		case 'alert':
			if (empty($d['crit'])) { $out['later'] = array(gp_t('cc_later'), gp_t('cc_later_x'), gp_t('cb_hide1')); }
			break;
	}
	return $out;
}

// The app a rule's browser condition names ('' for none).
function gp_case_rule_inapp(array $item) {
	foreach ((array)($item['ua']['values'] ?? array()) as $v) { $app = gp_ua_inapp((string)$v); if ($app !== '') { return $app; } }
	return '';
}

// What to know before acting on a group: it may be an app's visitors, shoppers, your own advertising or visitors from a search engine.
// $refs: gp_case_group_refs' answer (or null).
function gp_case_group_notes(array $g, $refs = null) {
	$out = array();
	// One or two pages per address: people who arrive from a search engine look exactly like this, and nothing a request carries proves
	// which it is (the referrer and every header can be copied). Said as it is; the case is still shown.
	if (!empty($g['ips']) && $g['n'] / $g['ips'] < 2) {
		$out[] = gp_t('case_note_search');
		if (!empty($refs['search'])) { $out[] = sprintf(gp_t('case_note_refs'), gp_num($refs['search']), gp_num($refs['n'])); }
	}
	$app = gp_ua_inapp((string)$g['ua']);
	if ($app !== '') { $out[] = sprintf(gp_t('case_note_app'), $app); }
	// Basket use is a fact about the group, never a reason to think it is one of customers: any bot can send those requests.
	if (!empty($g['shoppers'])) { $out[] = sprintf(gp_t('case_note_shoppers'), gp_num((int)$g['shoppers']), gp_num((int)$g['ips']), gp_pct_small($g['shoppers'], $g['ips'])); }
	// Passing the browser check proves nothing about a group that walks the catalogue: a scripted browser passes it too.
	if (!empty($g['tok'])) { $out[] = sprintf(gp_t('case_note_cookie'), gp_num((int)$g['tok']), gp_num((int)$g['n'])); }
	if (!empty($g['tagged']) && !empty($g['shop']) && $g['tagged'] >= 0.1 * $g['shop']) { $out[] = sprintf(gp_t('case_note_ads'), (int)round(100 * $g['tagged'] / $g['shop'])); }
	return $out;
}

// A share as whole percent, never "0" for something that is there.
function gp_pct_small($part, $of) {
	$p = 100 * (int)$part / max(1, (int)$of);
	return $p > 0 && $p < 1 ? '<1' : gp_num((int)round($p));
}

// A list an online feed keeps is changed through its feed, not here.
function gp_case_list_editable($id) {
	return $id !== '' && !(function_exists('gp_feed_owner') && gp_feed_owner($id) !== null);
}

// Put one rule in a mode. Returns the mode it had, or null when it could not be changed.
function gp_case_rule_mode($id, $mode, $actor, $ip) {
	$prev = null;
	$r = gp_rules_update(function ($rules) use ($id, $mode, &$prev) {
		foreach ($rules as $i => $x) {
			if ($x['id'] !== $id) { continue; }
			$prev = $x['mode'];
			$rules[$i]['mode'] = $mode;
			$rules[$i]['updated_at'] = time();
			return $rules;
		}
		return 'rule_not_found';
	}, 'rule_update', $actor, $ip);
	return $r[0] ? $prev : null;
}

function gp_case_list_mode($id, $mode, $actor, $ip) {
	$st = gp_iplists_state();
	$old = gp_ipl_find($st['lists'], $id);
	if ($old === null) { return null; }
	$r = gp_iplists_set(array('id' => $id, 'mode' => $mode), $actor, $ip);
	return $r[0] ? $old['mode'] : null;
}

// Set a temporary decision and give back what undoes it: array(t => 'override', identity, kind, prev_kind, prev_ttl), or null.
function gp_case_override($kind, $identity, $ttl, $actor, $ip) {
	$identity = gp_identity_canon((string)$identity);
	$prev = gp_override_peek($kind, $identity);
	if ($prev === null || !gp_override_set($kind, $identity, $ttl)) { return null; }
	gp_audit_append(array('event' => 'override_' . $kind, 'actor' => $actor, 'ip' => $ip, 'key' => $identity, 'old' => null, 'new' => array('ttl' => $ttl)));
	return array('t' => 'override', 'identity' => $identity, 'kind' => $kind, 'prev_kind' => $prev[0], 'prev_ttl' => $prev[1]);
}

// Do what was chosen. Returns array(ok, message (words), warning (words or '')). On success the decision is remembered with its steps.
function gp_case_decide(array $case, $choice, $role, $actor, $ip) {
	$choices = gp_case_choices($case, $role);
	if (!isset($choices[$choice])) { return array(false, gp_t('case_gone'), ''); }
	$d = (array)$case['data'];
	$steps = array(); $warn = array();
	$now = time();
	$hide = 0; $by_key = '';
	$msg = '';
	if ($case['kind'] === 'wrong') {
		$by_key = (string)$d['by'];
		$id = (string)substr($by_key, 5);
		if ($choice === 'let_test') {
			$list = strncmp($by_key, 'list:', 5) === 0;
			$prev = $list ? gp_case_list_mode($id, 'monitor', $actor, $ip) : gp_case_rule_mode($id, 'monitor', $actor, $ip);
			if ($prev === null) { return array(false, gp_t('write_failed'), ''); }
			$steps[] = array('t' => $list ? 'list_mode' : 'rule_mode', 'id' => $id, 'prev' => $prev);
		}
		if ($choice === 'let_test' || $choice === 'allow') {
			$n = 0;
			foreach (array_slice((array)$d['ips'], 0, GP_CASE_ALLOW_MAX) as $who) {
				$s = gp_case_override('allow', $who, GP_CASE_ALLOW_TTL, $actor, $ip);
				if ($s !== null) { $steps[] = $s; $n++; }
			}
			if ($n === 0) {
				if ($choice === 'allow') { return array(false, gp_t('ovr_err_redis'), ''); }
				$warn[] = gp_t('case_no_allow');
			}
			$msg = sprintf(gp_t($choice === 'allow' ? 'case_done_allow' : 'case_done_test'), gp_plural($n, 'address'));
		} else {
			$hide = $now + 7 * 86400;
			$msg = gp_t('case_done_keep');
		}
	} elseif ($case['kind'] === 'group') {
		if ($choice === 'captcha' || $choice === 'block') {
			$r = gp_case_group_rule($d, $choice, $actor, $ip);
			if ($r === null) { return array(false, gp_t('case_rule_failed'), ''); }
			$steps[] = array('t' => 'rule_delete', 'id' => $r['id']);
			$msg = sprintf(gp_t('case_done_rule_test'), $r['name'], gp_num((int)$d['n']), gp_num((int)$d['ips']));
			$hide = $now + 86400;
		} else {
			$hide = $now + 86400;
			$msg = gp_t('case_done_watch');
		}
	} elseif ($case['kind'] === 'ready') {
		if ($choice === 'enforce') {
			$id = (string)$d['item']['id'];
			$prev = $d['of'] === 'lists' ? gp_case_list_mode($id, 'enforce', $actor, $ip) : gp_case_rule_mode($id, 'enforce', $actor, $ip);
			if ($prev === null) { return array(false, gp_t('write_failed'), ''); }
			$steps[] = array('t' => $d['of'] === 'lists' ? 'list_mode' : 'rule_mode', 'id' => $id, 'prev' => $prev);
			$msg = sprintf(gp_t('case_done_on'), (string)($d['item']['name'] ?? $id));
		} else {
			$hide = $now + 7 * 86400;
			$msg = gp_t('case_done_later');
		}
	} else {
		$hide = $now + ($case['kind'] === 'captcha' ? 7 : 1) * 86400;
		$msg = gp_t('case_done_later');
	}
	$c = gp_cases_cache();
	$done = gp_cases_done();
	$done[$case['id']] = array('at' => $now, 'hide_until' => $hide, 'title' => $case['text'], 'label' => $choices[$choice][0], 'by' => $actor,
		'by_key' => $by_key, 'steps' => $steps);
	$c['done'] = array_slice($done, 0, 100, true);
	if (!gp_cases_write($c)) { $warn[] = gp_t('case_not_remembered'); }
	return array(true, $msg, implode(' ', $warn));
}

// Where the rule of a group case goes among the others (2026.12.27). The guard applies the first matching rule only, so at the usual
// priority 100 an earlier browser-check or log rule would keep the new rule from ever acting. The new rule goes just before the first such
// rule that takes some of the group (rules with a path condition aside), but never ahead of a CAPTCHA or block rule that takes some of it.
// A rule in test mode ahead of a browser-check rule also keeps that rule from acting on what it matches: only done while the global browser
// check ($checks_on: enforce.challenge) is on. Returns array(priority, before (the rule it was put ahead of, or null), first (the rule
// that runs first and may keep it from acting, or null)).
function gp_case_rule_place(array $g, array $rules, $checks_on, $now = null) {
	$now = $now === null ? time() : (int)$now;
	usort($rules, function ($a, $b) { return $a['priority'] <=> $b['priority']; });          // the guard's order (stable)
	$keep = 0;                                        // the last CAPTCHA or block rule for some of the group: stay behind it
	foreach ($rules as $r) {
		if (gv_rule_live($r, $now) && in_array($r['action'], array('captcha', 'block'), true) && gp_group_some_match($r, $g)) { $keep = max($keep, (int)$r['priority']); }
	}
	// The new rule is added last, so it runs after every rule of its own priority.
	$usual = max(100, $keep);
	$first = null;
	foreach ($rules as $r) {
		if ((int)$r['priority'] <= $usual && gv_rule_live($r, $now) && in_array($r['action'], array('challenge', 'log'), true) && empty($r['path'])
			&& gp_group_some_match($r, $g)) { $first = $r; break; }
	}
	if ($first === null) { return array('priority' => $usual, 'before' => null, 'first' => null); }
	$p = (int)$first['priority'] - 1;
	if ($checks_on && $p >= 1 && $p >= $keep) { return array('priority' => $p, 'before' => $first, 'first' => null); }
	return array('priority' => $usual, 'before' => null, 'first' => $first);
}

// gp_case_rule_place with the rules and the browser check switch in force now.
function gp_case_rule_place_now(array $g, $rules = null) {
	return gp_case_rule_place($g, $rules === null ? gp_rules_state()['rules'] : $rules, !empty(gp_cfg()['enforce']['challenge']));
}

// What the case says about that place, before the button: array(warn (bool), words).
function gp_case_place_words(array $place) {
	if ($place['first'] !== null) {
		$off = empty(gp_cfg()['enforce']['challenge']);
		return array(true, sprintf(gp_t($off ? 'case_prio_off' : 'case_prio_stuck'), (string)$place['first']['name'], (int)$place['first']['priority'], (int)$place['priority']));
	}
	if ($place['before'] !== null) {
		return array(false, sprintf(gp_t('case_prio_before'), (int)$place['priority'], (string)$place['before']['name'], (int)$place['before']['priority']));
	}
	return array(false, sprintf(gp_t('case_prio'), (int)$place['priority']));
}

// The rule a group case makes: this exact browser on this network (or, spread over networks, in this country), in test mode, placed by
// gp_case_rule_place. Returns the rule, or null.
function gp_case_group_rule(array $g, $action, $actor, $ip) {
	$st = gp_rules_state();
	$now = time();
	$spread = ($g['by'] ?? 'net') === 'cc';
	$where = $spread ? (string)$g['cc'] : 'AS' . (int)$g['asn'];
	$rule = array('id' => gp_rule_new_id($st['rules']), 'name' => substr('Alert: ' . gp_ua_short($g['ua']) . ', ' . $where, 0, 80), 'enabled' => true,
		'skip_verified_bots' => true, 'mode' => 'monitor', 'action' => $action, 'priority' => 100,
		'ua' => array('op' => 'include', 'type' => 'exact', 'values' => array((string)$g['ua'])), 'path' => null,
		'country' => $spread ? array('op' => 'include', 'type' => 'code', 'values' => array((string)$g['cc'])) : null,
		'asn' => $spread ? null : array('op' => 'include', 'type' => 'number', 'values' => array((string)(int)$g['asn'])),
		'expires_at' => 0, 'pow_bits' => 0, 'note' => 'Made from an alert on ' . date('Y-m-d', $now), 'created_by' => (string)$actor, 'created_at' => $now, 'updated_at' => $now);
	$v = gv_rule_validate($rule, true);
	if (!$v[0]) { return null; }
	$rule = $v[1];
	$r = gp_rules_update(function ($rules) use (&$rule, $g) {
		$rule['priority'] = gp_case_rule_place_now($g, $rules)['priority'];          // from the list being written
		$rules[] = $rule;
		return $rules;
	}, 'rule_create', $actor, $ip);
	return $r[0] ? $rule : null;
}

// Put back what a decision changed. Returns array(ok, message (words)).
function gp_case_undo($case_id, $actor, $ip) {
	$done = gp_cases_done();
	if (!isset($done[$case_id])) { return array(false, gp_t('case_gone')); }
	$ok = true;
	foreach (array_reverse((array)($done[$case_id]['steps'] ?? array())) as $s) {
		switch ($s['t'] ?? '') {
			case 'rule_mode': $ok = gp_case_rule_mode((string)$s['id'], (string)$s['prev'], $actor, $ip) !== null && $ok; break;
			case 'list_mode': $ok = gp_case_list_mode((string)$s['id'], (string)$s['prev'], $actor, $ip) !== null && $ok; break;
			case 'rule_delete':
				$id = (string)$s['id'];
				$r = gp_rules_update(function ($rules) use ($id) { return array_values(array_filter($rules, function ($x) use ($id) { return $x['id'] !== $id; })); }, 'rule_delete', $actor, $ip);
				$ok = $r[0] && $ok; break;
			case 'override': $ok = gp_override_restore((string)$s['identity'], (string)$s['kind'], (string)$s['prev_kind'], (int)$s['prev_ttl'], $actor, $ip) && $ok; break;
		}
	}
	// A step that could not be undone stays on record, so Undo can be tried again.
	if ($ok) {
		$c = gp_cases_cache();
		unset($done[$case_id]);
		$c['done'] = $done;
		gp_cases_write($c);
	}
	return array($ok, gp_t($ok ? 'undo_done' : 'undo_failed'));
}

// What happened since a decision about a rule or list: how many requests it stopped, and would have stopped (test mode). Null when
// there is nothing to count or no index.
function gp_case_effect(array $rec, array $lx) {
	$by = (string)($rec['by_key'] ?? '');
	if ($by === '') {
		foreach ((array)($rec['steps'] ?? array()) as $s) {
			if (($s['t'] ?? '') === 'rule_delete' || ($s['t'] ?? '') === 'rule_mode') { $by = 'rule:' . $s['id']; }
			elseif (($s['t'] ?? '') === 'list_mode') { $by = 'list:' . $s['id']; }
		}
	}
	if (($lx['mode'] ?? '') !== 'index' || (strncmp($by, 'rule:', 5) !== 0 && strncmp($by, 'list:', 5) !== 0)) { return null; }
	$code = (strncmp($by, 'rule:', 5) === 0 ? 'RULE:' : 'IPL_BLOCK:') . substr($by, 5);
	$like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $code);
	try {
		$r = $lx['db']->one("SELECT SUM(CASE WHEN rs LIKE ? ESCAPE '\\' AND act IN ('403','429','challenge') THEN 1 ELSE 0 END) AS stopped,
				SUM(CASE WHEN rs LIKE ? ESCAPE '\\' THEN 1 ELSE 0 END) AS would FROM requests WHERE id >= ?",
			array("%\x1f" . $like . "\x1f%", "%\x1fSH_" . $like . "\x1f%", (int)$rec['at'] * 1000 * GP_LX_ID_MUL));
	} catch (\Throwable $e) { return null; }
	return array('stopped' => (int)($r['stopped'] ?? 0), 'would' => (int)($r['would'] ?? 0));
}

// A group's requests without the check's own: array(SQL over requests r, its parameter).
function gp_case_group_where(array $g) {
	$spread = ($g['by'] ?? 'net') === 'cc';
	return array(($spread ? 'r.cc = ?' : 'r.asn = ?') . ' AND r.act NOT IN (' . GP_CHECK_ACTS . ')', $spread ? (string)$g['cc'] : (int)$g['asn']);
}

// How many of a group's newest requests name a search engine as where they came from: array(n (lines read), search), or null. The
// search index holds no referrer, so the original log lines are read.
function gp_case_group_refs(array $lx, array $g, $limit = 50) {
	if (($lx['mode'] ?? '') !== 'index') { return null; }
	try {
		$u = $lx['db']->one('SELECT ua_id FROM ua WHERE ua = ?', array((string)$g['ua']));
		if (!$u) { return null; }
		$rows = array();
		list($where, $arg) = gp_case_group_where($g);
		foreach ($lx['db']->all('SELECT r.id AS id, r.off AS off, r.rid AS rid, f.day AS day FROM requests r JOIN files f ON f.file_id = r.file_id
				WHERE r.ua_id = ? AND ' . $where . ' ORDER BY r.id DESC LIMIT ' . (int)$limit, array((int)$u['ua_id'], $arg)) as $r) {
			$rows[] = array('_id' => (int)$r['id'], '_day' => (string)$r['day'], '_s' => (int)$r['off'], 'rid' => (string)$r['rid']);
		}
		if (!$rows) { return null; }
		$n = 0; $search = 0;
		foreach (gp_lx_raw_many($lx['db'], $rows) as $line) {
			if (!isset($line['ts'])) { continue; }                 // its line could not be read
			$n++;
			if (gp_case_search_host((string)($line['ref'] ?? ''))) { $search++; }
		}
		return array('n' => $n, 'search' => $search);
	} catch (\Throwable $e) { return null; }
}

// The referrer's host is a search engine (or Google's Android search app).
function gp_case_search_host($host) {
	return (bool)preg_match('~(^|\.)(google\.[a-z]{2,3}(\.[a-z]{2})?|bing\.com|duckduckgo\.com|search\.yahoo\.com|yandex\.[a-z]{2,3}|ecosia\.org|search\.brave\.com|baidu\.com)$'
		. '|^com\.google\.android\.(googlequicksearchbox|gm)$~i', (string)$host);
}

// The newest page requests of a group, for its case, one per address: list of array(id, ts, ip, p, q, act). The AJAX calls a page makes
// are left out; they are shown only when the group opened nothing else.
function gp_case_group_rows(array $lx, array $g, $limit = 5) {
	if (($lx['mode'] ?? '') !== 'index') { return array(); }
	try {
		$u = $lx['db']->one('SELECT ua_id FROM ua WHERE ua = ?', array((string)$g['ua']));
		if (!$u) { return array(); }
		$pages = array(); $calls = array();
		list($where, $arg) = gp_case_group_where($g);
		foreach ($lx['db']->all('SELECT r.id AS id, r.ts AS ts, i.ip AS ip, p.p AS p, ' . gp_visit_columns($lx['db']) . ' FROM requests r
				LEFT JOIN paths p ON p.path_id = r.path_id LEFT JOIN ips i ON i.ip_id = r.ip_id
				WHERE r.ua_id = ? AND ' . $where . ' ORDER BY r.id DESC LIMIT 200', array((int)$u['ua_id'], $arg)) as $r) {
			$row = array('id' => (string)$r['id'], 'ts' => intdiv((int)$r['ts'], 1000), 'ip' => (string)$r['ip'], 'p' => (string)$r['p'], 'q' => (string)$r['q'], 'act' => (string)$r['act']);
			if (gp_is_call((string)$r['m'], $row['q'], $r['aj'])) { $calls[$row['ip']] = $calls[$row['ip']] ?? $row; } else { $pages[$row['ip']] = $pages[$row['ip']] ?? $row; }
		}
		return array_slice(array_values($pages ?: $calls), 0, (int)$limit);
	} catch (\Throwable $e) { return array(); }
}
