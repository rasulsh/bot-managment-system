<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// "Block this User-Agent" / "Challenge this User-Agent" from the request details (Live, Logs, Identity): a prefilled form of the EXISTING rules
// engine (Rules page, guard/rules.json, gv_rule_matches: nothing else decides), with
//   * a token chosen from the User-Agent (editable): the rule is "User-Agent contains <token>", which the engine matches case-insensitively;
//   * a token that is refused: shorter than 4 characters, or one that matches a common browser marker (a rule that would catch real visitors);
//   * mode Monitor by default;
//   * a preview of what it would have matched in the last 24 h and 7 d and the five most frequent distinct User-Agents among those requests,
//     so a token that also catches real browsers shows.
// The save, the audit line and the roles are the Rules page's own: the POST is admin only; the buttons are drawn for an administrator only.

define('GP_UA_TOKEN_MIN', 4);
define('GP_UA_SCAN_SECONDS', 12.0);             // wall time of one preview
define('GP_UA_SCAN_BYTES', 1073741824);         // uncompressed log bytes of one preview (1 GiB)

// The markers every real browser carries: a token that contains one of them, or that is a piece of one, is refused. The first six are the
// ones the rule names (Mozilla, Chrome, Safari, AppleWebKit, Gecko, Mobile); the rest are the other words every browser User-Agent has (the
// other engines and the platform), which would catch real visitors just the same.
function gp_ua_browser_markers() {
	return array('mozilla', 'chrome', 'safari', 'applewebkit', 'gecko', 'mobile',
		'firefox', 'opera', 'msie', 'trident', 'crios', 'fxios', 'android', 'iphone', 'ipad', 'windows', 'linux', 'macintosh');
}

// Why a token is refused: '' (fine), 'empty', 'short' (under 4 characters) or 'browser' (it matches a browser marker, either way round:
// "Chrome/120" contains "chrome", "zilla" is a piece of "mozilla"). Case-insensitive. Pure.
function gp_ua_token_refusal($token) {
	$t = strtolower(trim((string)$token));
	if ($t === '') { return 'empty'; }
	if (strlen($t) < GP_UA_TOKEN_MIN) { return 'short'; }
	foreach (gp_ua_browser_markers() as $m) {
		if (strpos($t, $m) !== false || strpos($m, $t) !== false) { return 'browser'; }
	}
	return '';
}

// A token from a User-Agent: the first product name (split on spaces, ; / ( ) , :) that is long enough, not made of digits and dots only, and
// not refused. "ItechoPriceUpdater/1.0 (+https://x)" -> "ItechoPriceUpdater". '' when the User-Agent has none (a plain browser string has
// none: every part of it is a browser marker or a version). Pure.
function gp_ua_token_suggest($ua) {
	foreach (preg_split('~[\s;/(),:]+~', (string)$ua, -1, PREG_SPLIT_NO_EMPTY) as $part) {
		$part = trim($part, "+.-_\"'[]");
		if (strlen($part) < GP_UA_TOKEN_MIN || !preg_match('/[A-Za-z]{3}/', $part) || preg_match('~^https?$~i', $part) || strpos($part, '@') !== false) { continue; }
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $part) || in_array(strtolower($part), array('x86_64', 'win64', 'wow64', 'khtml', 'like', 'compatible', 'version', 'build', 'intel', 'arm64', 'amd64', 'security'), true)) { continue; }
		if (gp_ua_token_refusal($part) === '') { return substr($part, 0, 60); }
	}
	return '';
}

// The rule the form is prefilled with. $action: block | challenge. Monitor mode, skip verified crawlers (the rules engine's default).
function gp_rule_from_ua_token($token, $action) {
	$rule = gp_rule_blank();
	$action = $action === 'challenge' ? 'challenge' : 'block';
	$rule['name'] = ($action === 'block' ? 'Block UA: ' : 'JS challenge UA: ') . gv_cut((string)$token, 40);
	$rule['mode'] = 'monitor';
	$rule['action'] = $action;
	$rule['ua'] = array('op' => 'include', 'type' => 'contains', 'values' => $token === '' ? array() : array((string)$token));
	return $rule;
}

// The check of a form that came from the details (ua_token=1): one "User-Agent contains" value, and a token the rules above accept.
// Returns '' or the refusal code (also 'shape': not a single include / contains value).
function gp_ua_rule_refusal(array $rule) {
	$ua = isset($rule['ua']) && is_array($rule['ua']) ? $rule['ua'] : null;
	if ($ua === null || ($ua['op'] ?? '') !== 'include' || ($ua['type'] ?? '') !== 'contains' || count((array)($ua['values'] ?? array())) !== 1) { return 'shape'; }
	return gp_ua_token_refusal((string)$ua['values'][0]);
}

// Whether the buttons are drawn for this role: the rules POST is admin only; the operator and the demo role see nothing.
function gp_ua_actions_allowed($role) { return gp_acl_allows($role, 'rules', 'POST'); }

// The two buttons for one User-Agent (links to the prefilled form), or '' for a role that may not, or a User-Agent with no usable token
// (the form then opens empty with a note, so the operator can type one: the link is still offered when the UA is not empty).
// $cls: the link class on the redesigned pages (they do not load the old button styles); null = the classic buttons.
function gp_ua_actions_html($ua, $role, $cls = null) {
	$ua = (string)$ua;
	if (!gp_ua_actions_allowed($role) || trim($ua) === '') { return ''; }
	$q = 'index.php?r=rules&amp;new=1&amp;uaft=' . gp_u(substr($ua, 0, 300)) . '&amp;uact=';
	$c = $cls === null ? 'gp-btn gp-btn-ghost gp-btn-sm' : gp_e($cls);
	return '<span class="gp-ua-actions" data-ua-actions>'
		. '<a class="' . $c . '" data-ua-action="block" href="' . $q . 'block">' . gp_e(gp_t('ua_block')) . '</a> '
		. '<a class="' . $c . '" data-ua-action="challenge" href="' . $q . 'challenge">' . gp_e(gp_t('ua_challenge')) . '</a>'
		. gp_tip('ua_actions') . '</span>';
}

// The preview: what would the rule "User-Agent contains <token>" have matched in the last 24 h and 7 d. Streams the day files newest first (a
// plain day, or a day that only exists compressed), asks the cheap question first (does the line contain the token at all?) and only then the
// rules engine (gv_rule_matches, so the answer is the engine's, case-insensitive), within a time and a byte budget. Verified crawlers are not
// counted (the rule skips them). Returns requests24 / requests7 / ips7 / top (the five most frequent distinct User-Agents among the 7-day matches:
// array(ua, count, browser_like)) / complete (every day of the 7 was read in full) / scanned_bytes/ seconds.
// $now, $budget_s and $budget_b are injectable for the test.
function gp_ua_preview($token, $now = null, $budget_s = GP_UA_SCAN_SECONDS, $budget_b = GP_UA_SCAN_BYTES) {
	$now = $now === null ? time() : (int)$now;
	$out = array('requests24' => 0, 'requests7' => 0, 'ips7' => 0, 'top' => array(), 'complete' => true, 'scanned_bytes' => 0, 'seconds' => 0.0, 'token' => (string)$token);
	$token = (string)$token;
	if ($token === '') { return $out; }
	$rule = array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => array($token)), 'path' => null, 'country' => null, 'asn' => null);
	$needles = array(strtolower($token), strtolower(str_replace('/', '\\/', $token)));     // the log is JSON: a slash is written \/
	$ascii = (bool)preg_match('/^[\x20-\x7e]+$/', $token);
	$t0 = microtime(true);
	$ips = array(); $uas = array();
	$cut7 = $now - 7 * 86400; $cut24 = $now - 86400;
	$days = array();
	for ($i = 0; $i < 8; $i++) { $days[] = date('Ymd', $now - $i * 86400); }
	$stop = false;
	foreach ($days as $day) {
		$f = gp_logp_find($day);
		if (!$f) { continue; }
		$gen = $f['gz'] ? gp_logp_gen_gz($f['path'], 0, $budget_b) : gp_logp_gen_fwd($f['path'], 0, $f['size']);
		$oldest_in_day = 0.0;
		foreach ($gen as $l) {
			$out['scanned_bytes'] += $l[2] - $l[0];
			if ($out['scanned_bytes'] > $budget_b || (microtime(true) - $t0) > $budget_s) { $stop = true; break; }
			$line = $l[1];
			if ($ascii && stripos($line, $needles[0]) === false && stripos($line, $needles[1]) === false) { continue; }
			$row = json_decode($line, true);
			if (!is_array($row) || (isset($row['o']) && $row['o'] === 1)) { continue; }
			$ts = (float)($row['ts'] ?? 0);
			if ($ts < $cut7) { continue; }
			if ($oldest_in_day === 0.0 || $ts < $oldest_in_day) { $oldest_in_day = $ts; }
			if ((string)($row['botv'] ?? '') === 'ok') { continue; }
			if (!gv_rule_matches($rule, array('ua' => (string)($row['ua'] ?? '')) + gp_rule_path_facts((string)($row['p'] ?? '/'), (string)($row['q'] ?? '')))) { continue; }
			$out['requests7']++;
			if ($ts >= $cut24) { $out['requests24']++; }
			$ip = (string)($row['ip'] ?? ''); if ($ip !== '' && (isset($ips[$ip]) || count($ips) < 50000)) { $ips[$ip] = true; }
			$ua = (string)($row['ua'] ?? ''); if (isset($uas[$ua]) || count($uas) < 5000) { $uas[$ua] = (isset($uas[$ua]) ? $uas[$ua] : 0) + 1; }
		}
		if ($stop) { $out['complete'] = false; break; }
	}
	arsort($uas);
	foreach (array_slice($uas, 0, 5, true) as $ua => $n) {
		$low = strtolower((string)$ua); $bl = false;
		foreach (gp_ua_browser_markers() as $m) { if (strpos($low, $m) !== false) { $bl = true; } }
		$out['top'][] = array((string)$ua, (int)$n, $bl);
	}
	$out['ips7'] = count($ips);
	$out['seconds'] = round(microtime(true) - $t0, 2);
	return $out;
}
