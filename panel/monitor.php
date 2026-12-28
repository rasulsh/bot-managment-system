<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

require_once __DIR__ . '/../guard/captypes.php';

// Monitoring helpers shared by the Dashboard, Live and Logs: what "would act if enforced" means for one log row, and the monitoring
// exclusions (what the operator chose not to look at). The analyzer has the same definition for the dashboard numbers
// (analyzer/wouldact.py): both are tested against the same rows.

// {rule id: action} from rules.json; a CAPTCHA rule that names a type in use is "captcha:<type>", with ":<captcha_else>" when that says something else than "puzzle", read once per request ({} when missing or invalid: nothing is known about a rule then).
function gp_rule_actions($reset = false) {
	static $acts = null;
	if ($reset) { $acts = null; }
	if ($acts === null) {
		$acts = array();
		$st = function_exists('gp_rules_state') ? gp_rules_state() : array('rules' => array());
		foreach ($st['rules'] as $r) { if (isset($r['id'], $r['action'])) { $acts[(string)$r['id']] = gp_rule_action_word($r); } }
	}
	return $acts;
}

function gp_rule_action_word(array $r) {
	$t = (string)($r['captcha_type'] ?? '');
	if ((string)$r['action'] !== 'captcha' || $t === '' || (function_exists('gp_ct_off') && gp_ct_off($t))) { return (string)$r['action']; }
	return 'captcha:' . $t . (in_array($r['captcha_else'] ?? '', array('shapes', 'text', 'later'), true) ? ':' . $r['captcha_else'] : '');
}

// Whether something that is switched off (a monitored block list or rule, the rate limit, the score block) would have blocked,
// rate-limited or challenged this request. The built-in check page of an install in monitor mode (a shadow challenge with nothing else on
// the row: nobody holds a token because nobody was ever served the page) does NOT count: see gp_no_token(). Pure given $acts.
function gp_would_act(array $row, ?array $acts = null) {
	$acts = $acts === null ? gp_rule_actions() : $acts;
	$sh = (int)($row['sh'] ?? 0) === 1;
	$act = (string)($row['act'] ?? '');
	$rs = (isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array();
	foreach ($rs as $reason) {
		if (!is_string($reason)) { continue; }
		if (strncmp($reason, 'SH_IPL_BLOCK:', 13) === 0) { return true; }
		// Outside the challenge share (challenge.pct) the guard's own challenge is enforced, only not for this visitor. On its own that is the
		// built-in "no token yet" check page, which is not counted (2026.12.01: it made every token-less visitor outside the share a "would be
		// stopped" bot). It counts with the headless escalation (SH_CAPT_ESC on the same row): that visitor would have been sent to a CAPTCHA.
		if ($reason === 'SH_CANARY' && in_array('SH_CAPT_ESC', $rs, true)) { return true; }
		// The score CAPTCHA in log mode (SH_CAPT_SCORE, captcha.score): would have been sent to a CAPTCHA, whatever the row's act and sh.
		// Not for the control group (hold 1), which is never enforced against.
		if ($reason === 'SH_CAPT_SCORE' && (int)($row['hold'] ?? 0) !== 1) { return true; }
		if (strncmp($reason, 'SH_RULE:', 8) === 0 && gp_rule_applies($acts[substr($reason, 8)] ?? '', $row)) { return true; }
	}
	if (!$sh) { return false; }
	if ($act === '429' || in_array($act, array('nonce_bad', 'nonce_replay', 'pow_bad', 'mint_limited'), true)) { return true; }
	if ($act === '403') { return (int)($row['hold'] ?? 0) !== 1; }
	return false;
}

// Whether a rule with this action applies to the request (the token it came with decides a browser check or a CAPTCHA). Pure.
function gp_rule_applies($action, array $row) {
	$tok = (string)($row['tok'] ?? '');
	if ($action === 'block') { return true; }
	if ($action === 'challenge') { return $tok !== 'v'; }
	if ($action === 'captcha') { return !($tok === 'v' && (string)($row['tl'] ?? '') === 'c'); }
	// Of one type (2026.12.39): only that type counts (guard/captypes.php gv_ct_satisfied, on the logged codes; none are logged while one type is in use).
	if (strncmp((string)$action, 'captcha:', 8) === 0) {
		$x = explode(':', $action); $tt = (string)($row['tt'] ?? ''); $c = gv_ct_codes()[$x[1]] ?? '?';
		if ($tok !== 'v' || (string)($row['tl'] ?? '') !== 'c') { return true; }
		return $tt !== '' && !array_filter(explode(',', $tt), function ($s) use ($c, $x) { return $s === $c || (strlen($s) === 3 && $s[0] === $c && gv_ct_else_takes($x[2] ?? 'puzzle', substr($s, 1))); });
	}
	return false;
}

// What the dashboard calls a bot (2026.12.01), in one place; analyzer/wouldact.py bot_signal() is the same, both tested on the same rows.
// A request is a BOT when it carries a signal: an access rule (active or test mode) whose action applies to it, an IP block list (active or
// test mode), a 403 (the score block, a block rule or list, an operator deny), the rate limit, a failed check (proof of work, nonce, CAPTCHA
// answer, a refuted crawler claim), the headless escalation to a CAPTCHA, an ignored check (CHAL_IGNORED), the score CAPTCHA (CAPT_SCORE,
// SH_CAPT_SCORE), a CAPTCHA served for any of these, the honeypot, a crawler that was verified as one, or a link-preview pass (allow_preview,
// 2026.12.15). A missing token is NOT a signal. Pure given $acts.
function gp_bot_signal(array $row, ?array $acts = null) {
	$acts = $acts === null ? gp_rule_actions() : $acts;
	if (gp_would_act($row, $acts)) { return true; }
	// The reading allowance (2026.12.42): a client that was asked or stopped for how much it read is no bot for that alone; a price watcher is.
	$rs = (isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array();
	if (((string)($row['act'] ?? '') === '429' && (in_array('READ_STOP', $rs, true) || (in_array('READ_ASK', $rs, true) && in_array('CAPT_BUDGET', $rs, true)))) || (in_array((string)($row['cap'] ?? ''), array('show', 'later'), true) && in_array('READ_ASK', $rs, true))) { $row['act'] = 'allow'; $row['cap'] = ''; }
	if (in_array((string)($row['act'] ?? ''), array('403', '404_hp', '429', 'mint_limited', 'nonce_bad', 'nonce_replay', 'pow_bad', 'allow_bot', 'allow_preview'), true)) { return true; }
	if (in_array((string)($row['cap'] ?? ''), array('show', 'esc', 'wrong', 'fail', 'inv', 'auto', 'exp', 'fb', 'later'), true)) { return true; }
	if ((int)($row['hp'] ?? 0) === 1 || in_array((string)($row['botv'] ?? ''), array('ok', 'bad'), true)) { return true; }
	foreach ((isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array() as $reason) {
		if (!is_string($reason)) { continue; }
		if (in_array($reason, array('CAPT_ESC', 'SH_CAPT_ESC', 'BOT_FAKE', 'CHAL_IGNORED', 'SH_CHAL_IGNORED', 'CAPT_SCORE', 'SH_CAPT_SCORE'), true) || strncmp($reason, 'IPL_BLOCK:', 10) === 0) { return true; }
		if (strncmp($reason, 'RULE:', 5) === 0 && gp_rule_applies($acts[substr($reason, 5)] ?? '', $row)) { return true; }
	}
	return false;
}

// 'bot', 'unverified' (no signal, only the guard's own browser check: it holds no valid token) or 'person'. Pure given $acts.
function gp_traffic_kind(array $row, ?array $acts = null) {
	if (gp_bot_signal($row, $acts)) { return 'bot'; }
	// Asked by the reading allowance (2026.12.42) with a valid token: a person as before.
	if ((string)($row['tok'] ?? '') === 'v' && in_array('READ_ASK', is_array($row['rs'] ?? null) ? $row['rs'] : array(), true)) { return 'person'; }
	return (string)($row['act'] ?? '') === 'challenge' ? 'unverified' : 'person';
}

// The built-in "no token yet" challenge in monitor mode: a shadow challenge that nothing else is behind.
function gp_no_token(array $row, ?array $acts = null) {
	return (int)($row['sh'] ?? 0) === 1 && (string)($row['act'] ?? '') === 'challenge' && !gp_would_act($row, $acts);
}

// ---------------------------------------------------------------------------------------------------------------- exclusions
// What the monitoring pages leave out (Settings -> Monitoring). One definition for Live and Logs here, and for the Dashboard in
// analyzer/exclusions.py (the snapshot): both are tested against the same rows. A hidden request is never lost: every page says how many
// were left out and links to the same view with them shown.

function gp_monitor_categories() { return array('panel', 'exempt', 'allow', 'server', 'crawler'); }

// What the monitoring settings select, prepared once per request: the categories to hide, the panel's URL prefix, the server's own
// addresses (exact ones in a hash, ranges apart) and the allow list ids. $cfg is the 'monitor' block (gv_monitor_cfg) or null = the effective one.
function gp_monitor_ctx(?array $cfg = null, $prefix = null, ?array $server = null, $reset = false) {
	static $cache = null;
	if ($reset) { $cache = null; }
	if ($cfg === null && $cache !== null) { return $cache; }
	$own = $cfg === null;
	if ($cfg === null) { $c = gp_effective_config(); $cfg = $c['monitor']; }
	if ($prefix === null) {
		$logdir = rtrim((string)gv_cfg_load()['log_dir'], '/\\');
		$prefix = trim((string)@file_get_contents($logdir . '/.panel-prefix', false, null, 0, 202));
	}
	if ($server === null) { $server = gv_server_addresses(); }
	$sel = array();
	foreach (array('hide_panel' => 'panel', 'hide_exempt' => 'exempt', 'hide_allow' => 'allow', 'hide_server' => 'server', 'hide_crawlers' => 'crawler') as $k => $cat) {
		if (!empty($cfg[$k])) { $sel[] = $cat; }
	}
	$exact = array(); $ranges = array();
	foreach (array_merge((array)($cfg['server_ips'] ?? array()), $server) as $e) {
		if (!is_string($e) || $e === '') { continue; }
		if (strpos($e, '/') === false) { $exact[gv_ip_canon($e)] = true; } else { $ranges[] = $e; }
	}
	$ctx = array('select' => $sel, 'prefix' => rtrim((string)$prefix, '/'), 'exact' => $exact, 'ranges' => $ranges,
		'lists' => array_values(array_filter((array)($cfg['allow_lists'] ?? array()), 'is_string')), 'logs_default' => !empty($cfg['logs_default']));
	if ($own) { $cache = $ctx; }
	return $ctx;
}

// The categories this row falls in (any of the five), regardless of what is selected. Pure given $ctx.
function gp_monitor_row_categories(array $row, array $ctx) {
	$out = array();
	$p = (string)($row['p'] ?? '');
	if ($ctx['prefix'] !== '' && ($p === $ctx['prefix'] || strncmp($p, $ctx['prefix'] . '/', strlen($ctx['prefix']) + 1) === 0)) { $out[] = 'panel'; }
	if ((string)($row['act'] ?? '') === 'exempt') { $out[] = 'exempt'; }
	foreach ((isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array() as $r) {
		if (!is_string($r)) { continue; }
		// A shop operator with a valid staff cookie (2026.12.05) is hidden with the allow lists here (Live, Request log). The dashboard
		// snapshot (analyzer/exclusions.py) leaves it out whatever is selected.
		if ($r === 'STAFF') { $out[] = 'allow'; break; }
		if (strncmp($r, 'IPL_ALLOW:', 10) === 0 || strncmp($r, 'SH_IPL_ALLOW:', 13) === 0) {
			$id = substr($r, strpos($r, ':') + 1);
			$enforced = $r[0] === 'I';
			if ($ctx['lists'] ? in_array($id, $ctx['lists'], true) : $enforced) { $out[] = 'allow'; break; }
		}
	}
	$ip = (string)($row['ip'] ?? '');
	if ($ip !== '') {
		$hit = isset($ctx['exact'][gv_ip_canon($ip)]);
		if (!$hit) { foreach ($ctx['ranges'] as $c) { if (gp_filter_in_cidr($ip, $c)) { $hit = true; break; } } }
		if ($hit) { $out[] = 'server'; }
	}
	if ((string)($row['botv'] ?? '') === 'ok' || (string)($row['act'] ?? '') === 'allow_bot') { $out[] = 'crawler'; }
	return $out;
}

// The first SELECTED category this row falls in, or '' when it is shown.
function gp_monitor_hidden(array $row, array $ctx) {
	if (!$ctx['select']) { return ''; }
	foreach (gp_monitor_row_categories($row, $ctx) as $c) { if (in_array($c, $ctx['select'], true)) { return $c; } }
	return '';
}

// Whether a view applies the exclusions: the query string wins (x=0 shows everything, x=1 hides), else the default of that view.
function gp_monitor_apply($get, $default) {
	if (isset($get['x']) && is_string($get['x'])) { return $get['x'] !== '0'; }
	return (bool)$default;
}
