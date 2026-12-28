<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// The "Block / allow" menu of one IP address or device (2026.12.36): Overview > Top lists and the details of a Live row.
//
// The menu is one piece of HTML made here. The script in layout.php opens it over the page (a popover on a wide screen, a sheet at the bottom
// on a phone) and puts the answer of each action in the same place. Without the script the button is a link to the same menu as a page.
//
//   gp_quick_button_html()    the button of a row
//   gp_quick_actions_html()   the menu: who it is, what is in force now, the choices
//   gp_quick_do()             one action: a temporary override, or an entry of a blocklist. Every change goes through the functions the
//                             Temporary overrides and IP lists pages use (their limits, the safety caps, the audit log).
//
// A permanent block is an entry of a blocklist the owner picks: IP addresses only, a device id has no list. guard/ knows nothing of this.

// Temporary choices: key => array(kind, seconds, lang key of the label, lang key of the explanation).
function gp_quick_specs() {
	return array(
		'deny:900'       => array('deny', 900, 'qm_o_15m', 'qm_o_15m_h'),
		'deny:86400'     => array('deny', 86400, 'qm_o_24h', 'qm_o_24h_h'),
		'deny:604800'    => array('deny', 604800, 'qm_o_7d', 'qm_o_7d_h'),
		'challenge:3600' => array('challenge', 3600, 'qm_o_js', 'qm_o_js_h'),
		'captcha:3600'   => array('captcha', 3600, 'qm_o_cap', 'qm_o_cap_h'),
		'allow:3600'     => array('allow', 3600, 'qm_o_allow', 'qm_o_allow_h'),
	);
}

function gp_quick_is_ip($identity) { return filter_var((string)$identity, FILTER_VALIDATE_IP) !== false; }

function gp_quick_url($identity, $back) {
	return 'index.php?r=overrides&act=' . gp_u($identity) . ($back !== '' ? '&back=' . gp_u($back) : '');
}

// The button of a row ('' for a role that cannot act).
function gp_quick_button_html($identity, $back, $role) {
	if ((string)$identity === '' || !gp_acl_allows($role, 'overrides', 'POST')) { return ''; }
	return '<a class="gp-btn gp-btn-ghost gp-btn-sm gp-qa" data-qm="' . gp_e($identity) . '" role="button" aria-haspopup="dialog" aria-label="' . gp_e(gp_t('dash_qa_actions') . ': ' . $identity)
		. '" href="' . gp_e(gp_quick_url($identity, $back)) . '">' . gp_e(gp_t('dash_qa_actions')) . '</a>';
}

// ---------------------------------------------------------------- what is known about it

// Network, country, the last 24 hours, and the people behind it: visitors who passed a check in 7 days, confirmed customers in 30 days.
// 'known' is false when the search index cannot answer (off, being built): then nobody can say who is behind the address.
function gp_quick_facts($identity, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$id = gp_identity_canon($identity);
	$is_ip = gp_quick_is_ip($id);
	$f = array('is_ip' => $is_ip, 'asn' => 0, 'cc' => '', 'known' => false, 'n' => 0, 'allowed' => 0, 'challenged' => 0, 'blocked' => 0, 'limited' => 0, 'passed' => 0, 'paid' => 0, 'shared' => null);
	$devs = $is_ip ? array() : array($id => true);
	$lx = gp_lx_state();
	if ($lx['mode'] === 'index') {
		try {
			$db = $lx['db'];
			$who = $is_ip ? 'r.ip_id = (SELECT ip_id FROM ips WHERE ip = ?)' : 'r.dev = ?';
			$from = ($now - 86400) * 1000 * GP_LX_ID_MUL;
			$live = 'COALESCE(r.sh, 0) = 0 AND r.act';
			$r = $db->one("SELECT COUNT(*) AS n, SUM($live IN ('403', '404_hp')) AS b, SUM($live IN ('429', 'mint_limited')) AS l,
				SUM($live IN ('challenge', 'nonce_bad', 'nonce_replay', 'pow_bad')) AS c FROM requests r WHERE $who AND r.id >= ?", array($id, $from));
			$f['n'] = (int)$r['n']; $f['blocked'] = (int)$r['b']; $f['limited'] = (int)$r['l']; $f['challenged'] = (int)$r['c'];
			$f['allowed'] = max(0, $f['n'] - $f['blocked'] - $f['limited'] - $f['challenged']);
			$r = $db->one("SELECT r.asn AS asn, r.cc AS cc FROM requests r WHERE $who AND r.asn > 0 ORDER BY r.id DESC LIMIT 1", array($id));
			$f['asn'] = (int)($r['asn'] ?? 0); $f['cc'] = (string)($r['cc'] ?? '');
			foreach ($db->all("SELECT SUM(r.tok = 'v' OR r.act = 'token_issued') AS ok, group_concat(DISTINCT r.dev) AS devs FROM requests r WHERE $who AND r.id >= ? GROUP BY r.ip_id, r.ua_id LIMIT 2000",
				array($id, ($now - 7 * 86400) * 1000 * GP_LX_ID_MUL)) as $v) {
				if ((int)$v['ok'] > 0) { $f['passed']++; }
				if ($is_ip && (string)$v['devs'] !== '') { $devs += array_fill_keys(explode(',', (string)$v['devs']), true); }
			}
			$f['known'] = true;
		} catch (\Throwable $e) { $f['known'] = false; }
	}
	$paid = array();
	foreach (gp_marks($now, 2.0)['marks'] as $m) {
		if (($m['who'] ?? '') === 'browser' && (($is_ip && (string)$m['ip'] === $id) || ((string)$m['dev'] !== '' && isset($devs[(string)$m['dev']])))) {
			$paid[(string)$m['dev'] !== '' ? $m['dev'] : $m['ip'] . "\0" . $m['ua']] = true;
		}
	}
	$f['paid'] = count($paid);
	if ($is_ip) {
		if ($f['asn'] <= 0) { $f['asn'] = (int)gv_geo_asn($id, true); }
		if ($f['cc'] === '') { $f['cc'] = (string)gv_geo_country($id, true); }
		$f['shared'] = gp_override_shared_ip($id);
		if ($f['shared'] === null && gp_asn_info($f['asn'])[1] === 'mobile') { $f['shared'] = array('mobile', gp_asn_info($f['asn'])[0]); }
	}
	return $f;
}

// What must be read before a permanent block: array(code => text). Any of them asks for a confirmation.
function gp_quick_warnings(array $f) {
	$w = array();
	if ($f['shared'] !== null) { $w['shared'] = str_replace('%s', $f['shared'][1], gp_t('ovr_shared_' . $f['shared'][0])) . ' ' . gp_t('qm_w_shared'); }
	if ($f['paid'] > 0) { $w['paid'] = sprintf(gp_t($f['paid'] === 1 ? 'qm_w_paid_1' : 'qm_w_paid_n'), gp_num($f['paid'])); }
	if ($f['passed'] > 0) { $w['passed'] = sprintf(gp_t($f['passed'] === 1 ? 'qm_w_passed_1' : 'qm_w_passed_n'), gp_num($f['passed'])); }
	if (!$f['known']) { $w['unknown'] = gp_t('qm_w_unknown'); }
	return $w;
}

// The line of a list's source that is exactly this IP address: array(its comment), or null. Reads the text, no parse of the whole file.
function gp_quick_line($list_id, $ip) {
	$raw = @file_get_contents(gp_ipl_source_path($list_id));
	if (!is_string($raw) || stripos($raw, $ip) === false) { return null; }
	if (!preg_match('~^[ \t"\']*' . preg_quote($ip, '~') . '[ \t"\']*(?:,[^#\r\n]*)?(?:#([^\r\n]*))?\r?$~mi', $raw, $m)) { return null; }
	return array(trim($m[1] ?? ''));
}

// What is in force for it now: the temporary overrides, and the IP lists that hold it. A list item can be taken off here when the entry is
// this very IP address and no feed keeps the list ('why' => '' | range | feed). 'acts': the list is on and active.
function gp_quick_state($identity) {
	$id = gp_identity_canon($identity);
	$out = array();
	$ap = gp_ap_state()['active'];
	foreach (array('deny', 'challenge', 'allow') as $fam) {
		$p = gp_override_peek($fam, $id);
		if (is_array($p) && $p[0] !== '') {
			$mine = false;
			foreach ($ap as $a) { if (gp_ap_kind($a + array('act' => '')) === $p[0] && ($a['who'] ?? '') === $id) { $mine = true; } }
			$out[] = array('k' => 'ovr', 'kind' => $p[0], 'ttl' => $p[1], 'autopilot' => $mine);
		}
	}
	if (!gp_quick_is_ip($id)) { return $out; }
	$hit = gv_iplist_check($id);
	foreach (gp_iplists_state()['lists'] as $l) {
		$line = gp_quick_line($l['id'], $id);
		$live = $hit[$l['type']] !== null && (int)$hit[$l['type']]['idx'] === (int)$l['idx'];
		if ($line === null && !$live) { continue; }
		$entry = $id;
		if ($line === null) { $rows = gp_iplists_entries($l['id'], array('entry' => array('v' => array($id), 'not' => false)))[0]; $entry = $rows ? $rows[0]['text'] : ''; }
		$out[] = array('k' => 'list', 'type' => $l['type'], 'id' => $l['id'], 'name' => $l['name'], 'entry' => $entry, 'acts' => $l['enabled'] && $l['mode'] === 'enforce', 'enabled' => $l['enabled'],
			'why' => gp_feed_owner($l['id']) !== null ? 'feed' : ($line === null ? 'range' : ''));
	}
	return $out;
}

// The blocklists an entry can be added to: the owner's, not a feed's (a feed replaces its list).
function gp_quick_lists() {
	return array_values(array_filter(gp_iplists_state()['lists'], function ($l) { return $l['type'] === 'block' && gp_feed_owner($l['id']) === null; }));
}

// The list picked last by this user ('' when it is gone), else the first active one, else the first.
function gp_quick_last_list($user, array $lists) {
	$last = (string)(gp_derived_read('quick-list')[(string)$user] ?? '');
	if (gp_ipl_find($lists, $last) !== null) { return $last; }
	foreach ($lists as $l) { if ($l['enabled'] && $l['mode'] === 'enforce') { return $l['id']; } }
	return $lists ? $lists[0]['id'] : '';
}

// ---------------------------------------------------------------- the actions

// One action of the menu. Returns array('msgs' => array(array(kind, text, undo or null)), 'open' => '' | 'perm' | 'custom': the part to show open).
function gp_quick_do(array $post, $user, $ip) {
	$s = function ($k) use ($post) { return isset($post[$k]) && is_string($post[$k]) ? trim($post[$k]) : ''; };
	$fail = function ($text, $open = '') { return array('msgs' => array(array('error', $text, null)), 'open' => $open); };
	gp_quick_fresh();
	$id = gp_identity_canon($s('identity'));
	if ($id === '' || strlen($id) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $id)) { return $fail(gp_t('ovr_err_identity')); }
	$do = $s('do');
	$again = array('from' => 'quick', 'menu' => '1', 'identity' => $id) + (strlen($s('back')) <= 300 && gp_quick_back($s('back')) !== null ? array('back' => $s('back')) : array());
	if (in_array($do, array('perm', 'unlist', 'relist', 'unperm'), true)) { $r = gp_quick_do_list($do, $s, $id, $again, $user, $ip); gp_quick_fresh(); return $r; }
	if (!gp_redis()) { return $fail(gp_t('ovr_err_redis')); }
	if ($do === 'undo') {
		$ok = gp_override_restore($id, $s('kind'), $s('prev_kind'), (int)$s('prev_ttl'), $user, $ip);
		return array('msgs' => array(array($ok ? 'ok' : 'error', gp_t($ok ? 'undo_done' : 'undo_failed'), null)), 'open' => '');
	}
	if ($do === 'drop') {                                        // remove the override of one kind; Undo puts it back with the time it had left
		$kind = $s('kind');
		$prev = gp_override_kind_ok($kind) ? gp_override_peek($kind, $id) : null;
		if ($prev === null || $prev[0] === '') { return array('msgs' => array(array('warn', gp_t('ovr_gone'), null)), 'open' => ''); }
		if (!is_int(gv_redis_cmd(gp_redis(), array('DEL', gp_override_key($prev[0], $id)[0])))) { return $fail(gp_t('err_generic')); }
		gp_temp_stops_forget();
		gp_audit_append(array('event' => 'override_clear', 'actor' => $user, 'ip' => $ip, 'key' => $id, 'old' => array('kind' => $prev[0], 'ttl' => $prev[1]), 'new' => null));
		return array('msgs' => array(array('ok', gp_t('ovr_cleared'), gp_undo('overrides', $again + array('do' => 'undo', 'kind' => $prev[0], 'prev_kind' => $prev[0], 'prev_ttl' => $prev[1])))), 'open' => '');
	}
	if ($do === 'custom') {
		$kind = gp_override_kind_post($s('kind'), $s('ctype'), $id);
		$n = $s('n');
		$unit = array('minute' => 60, 'hour' => 3600, 'day' => 86400)[$s('unit')] ?? 0;
		$ttl = ctype_digit($n) && strlen($n) <= 5 ? (int)$n * $unit : 0;
		if ($kind === '') { return $fail(gp_t($s('ctype') !== '' ? 'ct_not_usable' : 'err_generic'), $s('kind') === 'captcha' && $s('ctype') !== '' ? 'captcha' : 'custom'); }
		if ($ttl < GP_OVERRIDE_MIN_TTL || $ttl > GP_OVERRIDE_MAX_TTL) { return $fail(gp_t('ovr_bad_ttl'), 'custom'); }
	} else {
		$spec = gp_quick_specs()[$s('quick')] ?? null;            // the kind and the time come from the table, never from the request
		if ($spec === null) { return $fail(gp_t('err_generic')); }
		list($kind, $ttl) = $spec;
	}
	$prev = gp_override_peek($kind, $id);
	if (!gp_override_set($kind, $id, $ttl)) { return $fail(gp_t('err_generic')); }
	gp_audit_append(array('event' => 'override_' . gp_override_base($kind), 'actor' => $user, 'ip' => $ip, 'key' => $id, 'old' => null, 'new' => array('ttl' => $ttl, 'via' => 'quick')
		+ (gp_override_type($kind) !== '' ? array('captcha' => gp_override_type($kind)) : array()) + (gp_override_else($kind) !== '' ? array('captcha_else' => gp_override_else($kind)) : array())));
	$undo = $prev === null ? null : gp_undo('overrides', $again + array('do' => 'undo', 'kind' => $kind, 'prev_kind' => $prev[0], 'prev_ttl' => $prev[1]));
	$msgs = array(array('ok', gp_override_type($kind) !== '' ? trim(sprintf(gp_t('qm_done_captcha_t'), gp_ct_label(gp_override_type($kind)), gp_override_ttl_label($ttl)) . ' ' . gp_override_else_text($kind)) : sprintf(gp_t('qm_done_' . $kind), gp_override_ttl_label($ttl)), $undo));
	$state = gp_quick_state($id);
	foreach ($state as $i) {
		// A list is read before any override: an active allowlist makes a block useless, an active blocklist an allow.
		if ($i['k'] === 'list' && $i['acts'] && $i['type'] === ($kind === 'allow' ? 'block' : 'allow')) { $msgs[] = array('warn', sprintf(gp_t($kind === 'allow' ? 'qm_n_blocked' : 'qm_n_allowed'), $i['name']), null); break; }
	}
	$shared = $kind !== 'deny' ? null : gp_override_shared_ip($id);
	if ($shared !== null) { $msgs[] = array('warn', str_replace('%s', $shared[1], gp_t('ovr_shared_' . $shared[0])) . ' ' . gp_t('ovr_shared_advice'), null); }
	return array('msgs' => array_merge($msgs, gp_quick_paused()), 'open' => '');
}

function gp_quick_paused() { return gp_killswitch_on() ? array(array('warn', gp_t('qm_n_paused'), null)) : array(); }

// The compiled lists as they are now: this request may have opened them before it changed them.
function gp_quick_fresh() { $s = &gv_geo_state(); foreach (gv_iplist_types() as $t) { unset($s['open'][gv_iplist_file($t)]); } }

// The actions on a list: perm (add), unperm (its Undo), unlist (take off), relist (its Undo).
function gp_quick_do_list($do, callable $s, $id, array $again, $user, $ip) {
	$msg = function ($kind, $text, $undo = null, $open = '') { return array('msgs' => array(array($kind, $text, $undo)), 'open' => $open); };
	$say = function (array $r) { return gp_t($r[1]) . ($r[2] !== '' ? ': ' . $r[2] : ''); };
	if (!gp_quick_is_ip($id)) { return $msg('error', gp_t('qm_only_ip')); }
	$lid = $s('list');
	$l = $lid !== '' && $lid !== '+' ? gp_ipl_find(gp_iplists_state()['lists'], $lid) : null;
	if ($do === 'unlist') {
		$line = $l !== null ? gp_quick_line($lid, $id) : null;
		if ($line === null) { return $msg('warn', gp_t('qm_not_on')); }
		$r = gp_iplists_entry('entry_remove', $lid, $id, $user, $ip);
		if (!$r[0]) { return $msg('error', $say($r)); }
		return $msg('ok', sprintf(gp_t($l['type'] === 'block' ? 'qm_unlisted' : 'qm_unlisted_allow'), $l['name']), gp_undo('overrides', $again + array('do' => 'relist', 'list' => $lid) + ($line[0] !== '' && strlen($line[0]) <= 200 ? array('note' => $line[0]) : array())));
	}
	if ($do === 'relist' || $do === 'unperm') {
		if ($l === null) { return $msg('error', gp_t('undo_failed')); }
		if ($do === 'relist') {                                  // back with the comment it had (an expiry is part of it)
			$note = $s('note');
			if ($note !== '' && (strlen($note) > 200 || preg_match('/[\x00-\x1F\x7F]/', $note))) { return $msg('error', gp_t('undo_failed')); }
			$r = gp_iplists_save(array('id' => $l['id'], 'name' => $l['name'], 'mode' => $l['mode'], 'enabled' => $l['enabled'] ? '1' : '', 'note' => $l['note'], 'force' => !empty($l['force']) ? '1' : '', 'force_confirm' => $l['name'],
				'text' => $id . ($note !== '' ? '  # ' . $note : '') . "\n", 'edit_mode' => 'add'), null, $user, $ip);
			return $msg($r['ok'] ? 'ok' : 'error', gp_t($r['ok'] ? 'undo_done' : 'undo_failed'));
		}
		if (gp_quick_line($lid, $id) === null) { return $msg('warn', gp_t('qm_not_on')); }
		$r = gp_iplists_entry('entry_remove', $lid, $id, $user, $ip);
		// The list this menu made for the entry goes with it, when nothing else was added to it.
		if ($r[0] && $s('made') === '1' && gp_iplists_entries($lid, array())[2] === 0) { gp_iplists_delete($lid, $user, $ip); }
		return $msg($r[0] ? 'ok' : 'error', gp_t($r[0] ? 'undo_done' : 'undo_failed'));
	}
	// perm
	if ($s('sure') !== '1' && gp_quick_warnings(gp_quick_facts($id))) { return $msg('error', gp_t('qm_read_first'), null, 'perm'); }
	$made = $lid === '+';
	if ($made) {
		$name = $s('name');
		$r = gp_iplists_save(array('name' => $name, 'type' => 'block', 'mode' => 'enforce', 'enabled' => '1', 'note' => gp_t('qm_list_note'), 'text' => $id . "\n"), null, $user, $ip);
		if (!$r['ok']) {
			$why = $r['msg'] === 'ipl_confirm' && !empty($r['report']['refused']) ? gp_t('ipl_entry_refused') . ': ' . gp_t_safe('ipl_why_' . $r['report']['refused'][0][2])
				: ($r['errors'] ? gp_t('qm_bad_name') : gp_t($r['msg']) . ($r['detail'] !== '' ? ': ' . $r['detail'] : ''));
			return $msg('error', $why, null, 'perm');
		}
		$lists = gp_iplists_state()['lists'];
		$l = end($lists);
		$lid = $l['id'];
	} else {
		if ($l === null || $l['type'] !== 'block') { return $msg('error', gp_t('qm_pick'), null, 'perm'); }
		if (gp_quick_line($lid, $id) !== null) { return $msg('warn', sprintf(gp_t('qm_already'), $l['name'])); }
		$r = gp_iplists_entry('entry_add', $lid, $id, $user, $ip);
		if (!$r[0]) { return $msg('error', $say($r), null, 'perm'); }
	}
	gp_derived_write('quick-list', array((string)$user => $lid) + (array)gp_derived_read('quick-list'));
	gp_quick_fresh();
	$undo = gp_undo('overrides', $again + array('do' => 'unperm', 'list' => $lid) + ($made ? array('made' => '1') : array()));
	if (!$l['enabled'] || $l['mode'] !== 'enforce') { $m = array('warn', sprintf(gp_t($l['enabled'] ? 'qm_added_monitor' : 'qm_added_off'), $l['name']), $undo); }
	else {
		// Said only when it is true: the compiled file the guard reads holds it now, or the job still has to build it.
		$hit = gv_iplist_check($id)['block'];
		$m = $hit !== null && !$hit['monitor'] ? array('ok', sprintf(gp_t($made ? 'qm_done_perm_new' : 'qm_done_perm'), $l['name']), $undo) : array('warn', sprintf(gp_t('qm_added_wait'), $l['name']), $undo);
	}
	$msgs = array($m);
	foreach (gp_quick_state($id) as $i) { if ($i['k'] === 'list' && $i['type'] === 'allow' && $i['acts']) { $msgs[] = array('warn', sprintf(gp_t('qm_n_allowed'), $i['name']), null); break; } }
	return array('msgs' => array_merge($msgs, gp_quick_paused()), 'open' => '');
}

// ---------------------------------------------------------------- the menu

// One row of the menu: the choice, then what it does.
function gp_quick_row($label, $help, $attrs, $cls = '') {
	return '<button type="submit" class="g-qm-o' . ($cls !== '' ? ' ' . $cls : '') . '" ' . $attrs . '><b>' . gp_e($label) . '</b><span>' . gp_e($help) . '</span></button>';
}

// The menu of one IP address or device. $o: user (whose last list is offered first), msgs and open (gp_quick_do()), facts and state (the tests).
function gp_quick_actions_html($identity, $back, $role, array $o = array()) {
	$id = gp_identity_canon((string)$identity);
	if ($id === '' || !gp_acl_allows($role, 'overrides', 'POST')) { return ''; }
	$is_ip = gp_quick_is_ip($id);
	$f = $o['facts'] ?? gp_quick_facts($id);
	$state = $o['state'] ?? gp_quick_state($id);
	$msgs = $o['msgs'] ?? array();
	$open = (string)($o['open'] ?? '');
	$redis = array_key_exists('redis', $o) ? $o['redis'] : gp_redis_up();
	$form = '<form method="post" action="index.php?r=overrides"><input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="menu" value="1"><input type="hidden" name="from" value="quick">'
		. '<input type="hidden" name="identity" value="' . gp_e($id) . '"><input type="hidden" name="back" value="' . gp_e($back) . '">';

	// Who it is.
	$h = '<div class="g-qm" data-qm-root="' . gp_e($id) . '"><div class="g-qm-h"><h2 id="g-qm-t" tabindex="-1"><span class="gp-mono gp-ltr">' . gp_e($id) . '</span> <small>' . gp_e(gp_t($is_ip ? 'ovr_q_ip' : 'ovr_q_dev')) . '</small></h2>';
	$net = array();
	if ($f['cc'] !== '') { $net[] = gp_flag_html($f['cc'], false) . ' ' . gp_e(gp_cc_name($f['cc'])); }
	if ($f['asn'] > 0) {
		$a = gp_asn_info($f['asn']);
		$net[] = '<span class="gp-ltr">' . gp_e($a[0] . ($a[0] !== 'AS' . $f['asn'] ? ' (AS' . $f['asn'] . ')' : '')) . '</span>';
		if ($a[1] !== '') { $net[] = gp_e(gp_t('dash_net_kind_' . $a[1])); }
	}
	$h .= '<p data-qm-net>' . ($net ? implode(' · ', $net) : gp_e(gp_t('qm_net_unknown'))) . '</p><p data-qm-day>';
	if (!$f['known']) { $h .= gp_e(gp_t('qm_day_unknown')); }
	elseif ($f['n'] === 0) { $h .= gp_e(gp_t('qm_day_none')); }
	else {
		$parts = array();
		foreach (array('allowed' => 'ok', 'challenged' => 'warn', 'blocked' => 'bad', 'limited' => 'info') as $k => $c) { if ($f[$k] > 0) { $parts[] = '<span class="g-qm-' . $c . '">' . gp_e(gp_num($f[$k]) . ' ' . gp_t('qm_r_' . $k)) . '</span>'; } }
		$h .= gp_e(sprintf(gp_t($f['n'] === 1 ? 'qm_day_1' : 'qm_day_n'), gp_num($f['n']))) . ' ' . implode(', ', $parts);
	}
	$h .= '</p></div><div class="g-qm-s" data-qm-scroll>';            // the title stays; only what is below it scrolls

	// The answer of the action just made, with its Undo.
	if ($msgs) {
		$h .= '<div class="g-qm-msg" data-qm-msg tabindex="-1">';
		foreach ($msgs as $m) { $h .= '<div class="gp-flash gp-flash-' . gp_e($m[0]) . '" role="' . ($m[0] === 'error' ? 'alert' : 'status') . '"><span>' . gp_e($m[1]) . '</span>' . gp_undo_html(array('undo' => $m[2])) . '</div>'; }
		$h .= '</div>';
	}

	// What is in force now, each with its removal.
	$done = (bool)array_filter($msgs, function ($m) { return $m[2] !== null; });
	$on_block = false;
	if ($state && !$done) {
		$h .= '<div class="g-qm-now" data-qm-now><h3>' . gp_e(gp_t('qm_now')) . '</h3>';
		foreach ($state as $i) {
			if ($i['k'] === 'ovr') {
				$h .= '<div class="g-qm-is" data-qm-is="' . gp_e($i['kind']) . '"><div>' . gp_override_badge($i['kind']) . ' <span>' . gp_e(gp_override_expires_text($i['ttl']) . ($i['autopilot'] ? '. ' . gp_t('qm_by_autopilot') : '') . (gp_override_else($i['kind']) !== '' ? '. ' . gp_override_else_text($i['kind']) : '')) . '</span></div>'
					. $form . '<input type="hidden" name="kind" value="' . gp_e($i['kind']) . '"><button type="submit" class="g-btn g-s" name="do" value="drop">' . gp_e(gp_t('qm_drop_' . gp_override_base($i['kind']))) . '</button></form></div>';
				continue;
			}
			$h .= '<div class="g-qm-is" data-qm-is="list" data-qm-list="' . gp_e($i['id']) . '"><div><span class="gp-badge ' . ($i['acts'] ? ($i['type'] === 'block' ? 'gp-badge-bad' : 'gp-badge-on') : 'gp-badge-off') . '">'
				. gp_e(gp_t($i['acts'] ? ($i['type'] === 'block' ? 'qm_is_perm' : 'qm_is_allowed') : ($i['enabled'] ? 'rules_mode_monitor' : 'off'))) . '</span> <span>'
				. gp_e(sprintf(gp_t($i['type'] === 'block' ? 'qm_on_block' : 'qm_on_allow'), $i['name']) . ($i['why'] === 'range' ? ' ' . sprintf(gp_t('qm_by_range'), $i['entry']) : ($i['why'] === 'feed' ? ' ' . gp_t('qm_by_feed') : ''))
				. ($i['type'] === 'allow' && $i['acts'] ? '. ' . gp_t('qm_wins') : '')) . '</span></div>';
			if ($i['why'] === '') { $h .= $form . '<input type="hidden" name="list" value="' . gp_e($i['id']) . '"><button type="submit" class="g-btn g-s" name="do" value="unlist">' . gp_e(gp_t('qm_unlist')) . '</button></form>'; }
			else { $h .= '<a class="g-btn g-s" href="index.php?r=iplists&amp;list=' . gp_u($i['id']) . '#ipl-entries">' . gp_e(gp_t('qm_open_list')) . '</a>'; }
			$h .= '</div>';
			if ($i['type'] === 'block' && $i['acts']) { $on_block = true; }
		}
		$h .= '</div>';
	}

	// The choices. Folded behind one line when something is in force already, or when an action was just made.
	$fold = ($done || $state) && $open === '';
	$h .= $fold ? '<details class="g-qm-more" data-qm-more><summary>' . gp_e(gp_t('qm_more')) . '</summary>' : '';
	if (!$redis) { $h .= '<p class="g-qm-w" role="status">' . gp_e(gp_t($is_ip ? 'qm_no_redis' : 'ovr_err_redis')) . '</p>'; }
	$sp = gp_quick_specs();
	$row = function ($k) use ($sp, $redis) { return gp_quick_row(gp_t($sp[$k][2]), gp_t($sp[$k][3]), 'name="quick" value="' . gp_e($k) . '"' . ($redis ? '' : ' disabled'), $sp[$k][0] === 'deny' ? 'g-qm-deny' : ($sp[$k][0] === 'allow' ? 'g-qm-allow' : '')); };
	$h .= '<div class="g-qm-g" role="group" aria-labelledby="g-qm-b"><h3 id="g-qm-b">' . gp_e(gp_t('id_deny')) . '</h3>' . $form . $row('deny:900') . $row('deny:86400') . $row('deny:604800') . '</form>';
	if ($is_ip && !$on_block) { $h .= gp_quick_perm_html($form, gp_quick_warnings($f), (string)($o['user'] ?? ''), $open === 'perm'); }
	$h .= '</div><div class="g-qm-g" role="group" aria-labelledby="g-qm-c"><h3 id="g-qm-c">' . gp_e(gp_t('qm_g_check')) . '</h3>' . $form . $row('challenge:3600') . $row('captcha:3600') . '</form>' . gp_quick_captcha_html($form, $redis, $open === 'captcha', $id) . '</div>'
		. '<div class="g-qm-g" role="group" aria-labelledby="g-qm-a"><h3 id="g-qm-a">' . gp_e(gp_t('id_allow')) . '</h3>' . $form . $row('allow:3600') . '</form></div>'
		. '<div class="g-qm-g">';
	$h .= '<details class="g-qm-d" name="g-qm-step" data-qm-step="custom"' . ($open === 'custom' ? ' open' : '') . '><summary class="g-qm-o"><b>' . gp_e(gp_t('qm_o_custom')) . '</b><span>' . gp_e(gp_t('qm_o_custom_h')) . '</span></summary>'
		. $form . '<div class="g-qm-f"><select class="g-inp" name="kind" aria-label="' . gp_e(gp_t('dw_action')) . '">';
	foreach (gp_override_kinds() as $k) { $h .= '<option value="' . $k . '"' . ($k === 'challenge' ? ' selected' : '') . '>' . gp_e(gp_t('ovr_k_' . $k)) . '</option>'; }
	$h .= '</select><input class="g-inp gp-ltr" type="number" name="n" min="1" max="43200" value="2" inputmode="numeric" required aria-label="' . gp_e(gp_t('qm_how_long')) . '"><select class="g-inp" name="unit" aria-label="' . gp_e(gp_t('qm_unit')) . '">';
	foreach (array('minute', 'hour', 'day') as $u) { $h .= '<option value="' . $u . '"' . ($u === 'hour' ? ' selected' : '') . '>' . gp_e(gp_t('unit_' . $u . '_n')) . '</option>'; }
	return $h . '</select></div><button type="submit" class="g-btn g-p g-s" name="do" value="custom"' . ($redis ? '' : ' disabled') . '>' . gp_e(gp_t('qm_apply')) . '</button></form></details></div>' . ($fold ? '</details>' : '') . '</div></div>';
}

// "CAPTCHA of another type": which one and how long. Only while more than one type is in use (2026.12.39).
function gp_quick_captcha_html($form, $redis, $open, $id) {
	$types = gp_override_type_select();
	if ($types === '') { return ''; }
	$h = '<details class="g-qm-d" name="g-qm-step" data-qm-step="captcha"' . ($open ? ' open' : '') . '><summary class="g-qm-o"><b>' . gp_e(gp_t('qm_o_captype')) . '</b><span>' . gp_e(gp_t('qm_o_captype_h')) . '</span></summary>'
		. $form . '<input type="hidden" name="kind" value="captcha"><div class="g-qm-f">' . $types
		. '<input class="g-inp gp-ltr" type="number" name="n" min="1" max="43200" value="1" inputmode="numeric" required aria-label="' . gp_e(gp_t('qm_how_long')) . '"><select class="g-inp" name="unit" aria-label="' . gp_e(gp_t('qm_unit')) . '">';
	foreach (array('minute', 'hour', 'day') as $u) { $h .= '<option value="' . $u . '"' . ($u === 'day' ? ' selected' : '') . '>' . gp_e(gp_t('unit_' . $u . '_n')) . '</option>'; }
	return $h . '</select></div>' . gp_ct_else_note($id) . '<button type="submit" class="g-btn g-p g-s" name="do" value="custom"' . ($redis ? '' : ' disabled') . '>' . gp_e(gp_t('qm_apply')) . '</button></form></details>';
}

// "Permanently": which blocklist, what to know first, and the button.
function gp_quick_perm_html($form, array $warn, $user, $open) {
	$lists = gp_quick_lists();
	$last = gp_quick_last_list($user, $lists);
	$h = '<details class="g-qm-d" name="g-qm-step" data-qm-step="perm"' . ($open ? ' open' : '') . '><summary class="g-qm-o g-qm-deny"><b>' . gp_e(gp_t('qm_o_perm')) . '</b><span>' . gp_e(gp_t('qm_o_perm_h')) . '</span></summary>' . $form;
	foreach ($warn as $k => $w) { $h .= '<p class="g-qm-w" data-qm-warn="' . $k . '">' . gp_e($w) . '</p>'; }
	if ($warn) { $h .= '<input type="hidden" name="sure" value="1">'; }
	if ($lists) {
		$h .= '<label class="g-qm-l"><span>' . gp_e(gp_t('qm_list')) . '</span><select class="g-inp" name="list" data-qm-pick>';
		foreach ($lists as $l) {
			$h .= '<option value="' . gp_e($l['id']) . '"' . ($l['id'] === $last ? ' selected' : '') . '>' . gp_e($l['name'] . ($l['enabled'] && $l['mode'] === 'enforce' ? '' : ' (' . gp_t($l['enabled'] ? 'qm_opt_monitor' : 'qm_opt_off') . ')')) . '</option>';
		}
		$h .= '<option value="+">' . gp_e(gp_t('qm_opt_new')) . '</option></select></label>';
	} else { $h .= '<p class="g-qm-n">' . gp_e(gp_t('qm_no_list')) . '</p><input type="hidden" name="list" value="+">'; }
	return $h . '<label class="g-qm-l" data-qm-new><span>' . gp_e(gp_t('qm_new_name')) . '</span><input class="g-inp" type="text" name="name" maxlength="80" value="' . gp_e(gp_t('qm_new_default')) . '"></label>'
		. '<button type="submit" class="g-btn g-s g-qm-go" name="do" value="perm">' . gp_e(gp_t($warn ? 'qm_perm_anyway' : 'qm_perm_go')) . '</button></form></details>';
}
