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
