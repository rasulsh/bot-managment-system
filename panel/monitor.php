<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Monitoring helpers shared by the Dashboard, Live and Logs: what "would act if enforced" means for one log row, and the monitoring
// exclusions (what the operator chose not to look at). The analyzer has the same definition for the dashboard numbers
// (analyzer/wouldact.py): both are tested against the same rows.

// {rule id: action} from rules.json, read once per request ({} when missing or invalid: nothing is known about a rule then).
function gp_rule_actions($reset = false) {
	static $acts = null;
	if ($reset) { $acts = null; }
	if ($acts === null) {
		$acts = array();
		$st = function_exists('gp_rules_state') ? gp_rules_state() : array('rules' => array());
		foreach ($st['rules'] as $r) { if (isset($r['id'], $r['action'])) { $acts[(string)$r['id']] = (string)$r['action']; } }
	}
	return $acts;
}

// Whether something that is switched off (a monitored block list or rule, the rate limit, the score block) would have blocked,
// rate-limited or challenged this request. The built-in check page of an install in monitor mode (a shadow challenge with nothing else on
// the row: nobody holds a token because nobody was ever served the page) does NOT count: see gp_no_token(). Pure given $acts.
function gp_would_act(array $row, ?array $acts = null) {
	$acts = $acts === null ? gp_rule_actions() : $acts;
	$sh = (int)($row['sh'] ?? 0) === 1;
	$act = (string)($row['act'] ?? '');
	$tok = (string)($row['tok'] ?? '');
	foreach ((isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array() as $reason) {
		if (!is_string($reason)) { continue; }
		if (strncmp($reason, 'SH_IPL_BLOCK:', 13) === 0) { return true; }
		// Outside the challenge share (challenge.pct): the guard's own challenge is enforced, only not for this visitor.
		if ($reason === 'SH_CANARY') { return true; }
		if (strncmp($reason, 'SH_RULE:', 8) === 0) {
			$action = $acts[substr($reason, 8)] ?? '';
			if ($action === 'block') { return true; }
			if ($action === 'challenge' && $tok !== 'v') { return true; }
			if ($action === 'captcha' && !($tok === 'v' && (string)($row['tl'] ?? '') === 'c')) { return true; }
		}
	}
	if (!$sh) { return false; }
	if ($act === '429' || in_array($act, array('nonce_bad', 'nonce_replay', 'pow_bad', 'mint_limited'), true)) { return true; }
	if ($act === '403') { return (int)($row['hold'] ?? 0) !== 1; }
	return false;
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
