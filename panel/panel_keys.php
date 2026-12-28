<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Settings the panel and the analyzer own and the guard does not know (2026.12.19).
//
// Every other panel setting is on the guard's overlay whitelist (gv_overlay_whitelist() in guard/guard.php), which decides what
// guard/config.local.json may hold. The bot model's time-forward, recall and Replay gates are read by the analyzer only, and that
// release changed no guard code: so they are listed here instead, saved in the same file, through the same save path (backups, change
// history, reset, the Config file page, System -> Export), and read with the same rules.
//
// The guard reads config.local.json with gv_overlay_read(), which drops a key it does not know without a word ("one bad key, not the
// file"): these keys never reach the request path. scripts/config-dump.php adds them to the analyzer block it hands to
// analyzer/config.py (apply_panel), so the analyzer sees them like any other analyzer.* setting. A guard that whitelists one of them
// later wins: gp_overlay_validate() asks the guard first.
//
// 'int' and 'float' follow the guard's own semantics (gv_overlay_validate): out of range is refused, never clamped. 'section' (2026.12.24)
// is the first part of a shop's page addresses (panel/insights.php), a plain word or '' for the built-in one; only the panel reads it.
// 'types' (2026.12.40) is an order of CAPTCHA types, names with commas between them, each once ('' = the built-in order, gp_ct_order).

function gp_overlay_panel_keys() {
	return array(
		'analyzer.clf_min_requests'         => array('int', 2, 1000),
		'analyzer.clf_tf_min_bot_ids'       => array('int', 1, 100000),
		'analyzer.clf_tf_min_human_ids'     => array('int', 1, 1000000),
		'analyzer.clf_tf_min_recall'        => array('float', 0.01, 1.0),
		'analyzer.clf_test_min_recall'      => array('float', 0.01, 1.0),
		'analyzer.clf_replay_max_human_ids' => array('int', 0, 1000),
		'analyzer.clf_replay_min_added'     => array('int', 1, 100000),
		'panel.product_section'             => array('section', 40),
		'panel.category_section'            => array('section', 40),
		'panel.captcha_order'               => array('types'),
	);
}

// Every key the panel may write: the guard's whitelist, then the panel's own.
function gp_overlay_whitelist() {
	return gv_overlay_whitelist() + gp_overlay_panel_keys();
}

// gv_overlay_validate() for every key the panel may write. array(ok, value_or_error_code).
function gp_overlay_validate($key, $value) {
	$own = gp_overlay_panel_keys();
	if (!isset($own[$key]) || isset(gv_overlay_whitelist()[$key])) { return gv_overlay_validate($key, $value); }
	$spec = $own[$key];
	if ($spec[0] === 'int') {
		if (is_bool($value) || !is_int($value)) { return array(false, 'not_int'); }
		if ($value < $spec[1] || $value > $spec[2]) { return array(false, 'out_of_range'); }
		return array(true, $value);
	}
	if ($spec[0] === 'float') {
		if (is_bool($value) || (!is_int($value) && !is_float($value))) { return array(false, 'not_number'); }
		$value = (float)$value;
		if (!is_finite($value)) { return array(false, 'not_number'); }
		if ($value < $spec[1] || $value > $spec[2]) { return array(false, 'out_of_range'); }
		return array(true, $value);
	}
	if ($spec[0] === 'section') {
		return is_string($value) && preg_match('/^[A-Za-z0-9_-]{0,' . (int)$spec[1] . '}$/D', $value) === 1 ? array(true, $value) : array(false, 'bad_section');
	}
	if ($spec[0] === 'types') {
		$l = $value === '' ? array() : (is_string($value) ? explode(',', $value) : null);
		return $l !== null && count(array_unique($l)) === count($l) && !array_diff($l, gp_ct_order_builtin()) ? array(true, $value) : array(false, 'bad_types');
	}
	return array(false, 'unknown_key');
}

// The built-in order in which a client that beat one CAPTCHA type gets the next one (panel/captypes.php).
function gp_ct_order_builtin() { return array('shapes', 'text', 'turnstile', 'arcaptcha', 'recaptcha', 'classic'); }

// The panel's own keys from an overlay file, validated: the same reading rules as gv_overlay_read() (size limit, a JSON object, one
// bad key is dropped, not the file).
function gp_overlay_read_panel_keys($path) {
	$out = array();
	try {
		if (!is_string($path) || $path === '' || !is_file($path)) { return $out; }
		$raw = @file_get_contents($path);
		if ($raw === false || $raw === '' || strlen($raw) > 262144) { return $out; }
		$data = json_decode($raw, true);
		if (!is_array($data) || !gv_is_assoc($data)) { return $out; }
		foreach (gp_overlay_panel_keys() as $key => $spec) {
			if (!array_key_exists($key, $data)) { continue; }
			$check = gp_overlay_validate($key, $data[$key]);
			if ($check[0]) { $out[$key] = $check[1]; }
		}
	} catch (\Throwable $e) {
		return array();
	}
	return $out;
}

// gv_overlay_read() plus the panel's own keys: the flat validated overlay as the panel manages it.
function gp_overlay_read($path) {
	return gv_overlay_read($path) + gp_overlay_read_panel_keys($path);
}

// A loaded configuration (gv_cfg_load()) with the panel's own keys of the overlay applied, so the panel shows, and the analyzer gets,
// the value in force. $path: the overlay file (default gv_overlay_path()).
function gp_overlay_apply_panel_keys(array $cfg, $path = null) {
	foreach (gp_overlay_read_panel_keys($path === null ? gv_overlay_path() : $path) as $key => $value) {
		$parts = explode('.', $key, 2);
		if (!isset($cfg[$parts[0]]) || !is_array($cfg[$parts[0]])) { $cfg[$parts[0]] = array(); }
		$cfg[$parts[0]][$parts[1]] = $value;
	}
	return $cfg;
}
