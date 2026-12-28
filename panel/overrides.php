<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

require_once __DIR__ . '/captypes.php';

// Temporary blocks and allows (the Overrides page): the kinds, the time presets, the form pieces shared by the Temporary blocks page,
// the identity view and the quick actions on a log row, and the warning for an address many people share.
//
// Everything is a per-IP or per-device Redis key with a TTL (allow:<id>, deny:<id>, chal:<id>), read by the guard in its existing
// pipeline. Plain functions that return HTML or data; every word lives in lang.php.

// The kinds an operator can set. 'challenge' and 'captcha' are stored in ONE key family (chal:<id>), value '1' / 'c'.
// A CAPTCHA of one type (2026.12.39) is the kind 'captcha:<type>', value 'c:<code>' (guard/captypes.php); of an outside service also
// 'captcha:<type>:<else>', value 'c:<code>:<s | t | l>': what is shown when the service is not available. Undo, Remove and Change time carry
// it like any other kind.
function gp_override_kinds() { return array('allow', 'deny', 'challenge', 'captcha'); }
function gp_override_base($kind) { return strncmp((string)$kind, 'captcha:', 8) === 0 ? 'captcha' : (string)$kind; }
function gp_override_type($kind) { return strncmp((string)$kind, 'captcha:', 8) === 0 ? explode(':', (string)$kind)[1] : ''; }
function gp_override_else($kind) { return gp_override_base($kind) === 'captcha' ? (string)(explode(':', (string)$kind)[2] ?? '') : ''; }      // '' = not said: the puzzle of the settings
function gp_override_kind_ok($kind) {
	if (in_array($kind, gp_override_kinds(), true)) { return true; }
	$t = gp_override_type($kind); $e = gp_override_else($kind);
	return isset(gv_ct_codes()[$t]) && ($e === '' ? (string)$kind === 'captcha:' . $t : gv_ct_is_ext($t) && in_array($e, array('shapes', 'text', 'later'), true) && (string)$kind === 'captcha:' . $t . ':' . $e);
}
// The kind a stored value of chal:<identity> stands for ('' = nothing the guard reads).
function gp_override_kind_of($v) {
	if ($v === '1') { return 'challenge'; }
	if ($v === 'c') { return 'captcha'; }
	list($t, $e) = gv_ct_override($v, '');
	return $t !== '' ? 'captcha:' . $t . (is_string($v) && strlen($v) > 3 ? ':' . $e : '') : '';
}
function gp_override_kind_label($kind) {
	$t = gp_override_type($kind);
	return gp_t('ovr_k_' . gp_override_base($kind)) . ($t !== '' ? ': ' . gp_ct_label($t) : '');
}
// What a form asks for: its kind and, for a CAPTCHA, the chosen type. A type that is not usable now cannot be chosen: '' = refused. An
// outside service gets what takes its place with it: a built-in puzzle this client has not solved, else "try again later".
function gp_override_kind_post($kind, $type, $identity) {
	$kind = (string)$kind; $type = is_string($type) ? $type : '';
	if ($kind !== 'captcha' || $type === '') { return in_array($kind, gp_override_kinds(), true) ? $kind : ''; }
	if (!isset(gp_ct_choices()[$type])) { return ''; }
	return 'captcha:' . $type . (gv_ct_is_ext($type) ? ':' . gp_ct_else(gp_ct_solved_types($identity)) : '');
}
// "If it does not load: Strong text." for a kind that says so, else ''.
function gp_override_else_text($kind) { $e = gp_override_else($kind); return $e !== '' ? gp_ct_else_text($e) : ''; }
// The choice of a type for the forms ('' while only one type is in use: there is nothing to choose).
function gp_override_type_select($name = 'ctype', $attrs = '', $sel = '') {
	$c = gp_ct_choices();
	if (!$c) { return ''; }
	$h = '<select class="g-inp" name="' . gp_e($name) . '" aria-label="' . gp_e(gp_t('ct_type')) . '"' . $attrs . '><option value="">' . gp_e(gp_t('ct_default_opt')) . '</option>';
	foreach ($c as $t => $l) { $h .= '<option value="' . gp_e($t) . '"' . ($t === $sel ? ' selected' : '') . '>' . gp_e($l) . '</option>'; }
	return $h . '</select>';
}

// Time presets in seconds, shortest first, and the custom limit in minutes (30 days).
function gp_override_presets() { return array(300, 900, 1800, 3600, 21600, 86400, 604800, 2592000); }
define('GP_OVERRIDE_MIN_TTL', 60);
define('GP_OVERRIDE_CUSTOM_MAX_MIN', 43200);

// "5 minutes", "1 hour", "7 days" for a number of seconds that is a whole unit.
function gp_override_ttl_label($seconds) {
	$s = (int)$seconds;
	if ($s % 86400 === 0) { return gp_plural(intdiv($s, 86400), 'day'); }
	if ($s % 3600 === 0) { return gp_plural(intdiv($s, 3600), 'hour'); }
	return gp_plural(max(1, intdiv($s, 60)), 'minute');
}

// The time a POST asks for, in seconds: a custom value in minutes when given (1 to 43200), otherwise the chosen preset (or any
// whole number of seconds between 60 and 30 days, which is what older forms and scripts send). 0 = invalid.
function gp_override_ttl_from_post(array $post) {
	$custom = isset($post['ttl_minutes']) && is_string($post['ttl_minutes']) ? trim($post['ttl_minutes']) : '';
	if ($custom !== '') {
		if (!ctype_digit($custom) || strlen($custom) > 6) { return 0; }
		$m = (int)$custom;
		return ($m >= 1 && $m <= GP_OVERRIDE_CUSTOM_MAX_MIN) ? $m * 60 : 0;
	}
	$ttl = isset($post['ttl']) && is_scalar($post['ttl']) ? (string)$post['ttl'] : '3600';
	if (!ctype_digit($ttl) || strlen($ttl) > 9) { return 0; }
	$ttl = (int)$ttl;
	return ($ttl >= GP_OVERRIDE_MIN_TTL && $ttl <= GP_OVERRIDE_MAX_TTL) ? $ttl : 0;
}

// The time chooser: the presets plus a custom value in minutes. $selected is the preset shown first.
function gp_override_ttl_fields($selected = 3600, $select_name = 'ttl', $compact = false) {
	// The select has its own <label for> (the help button sits next to it, not inside it: ui-audit RA-5); the compact row form names it
	// with aria-label. The compact pair (a decision's row) is two fixed-width boxes that wrap as a pair (gp-ttl-compact); the minutes box
	// sits in a plain label (gp-ttl-min), not a spaced gp-field, so it lines up with the select (2026.12.13).
	$sid = gp_fid('ttl');
	$h = ($compact ? '' : '<span class="gp-label"><label for="' . $sid . '">' . gp_e(gp_t('id_ttl')) . '</label>' . gp_tip('ovr_ttl') . '</span>')
		. '<div class="gp-fgroup gp-ttl' . ($compact ? ' gp-ttl-compact' : '') . '"><select class="gp-input g-inp" id="' . $sid . '" name="' . gp_e($select_name) . '"' . ($compact ? ' aria-label="' . gp_e(gp_t('id_ttl')) . '"' : '') . '>';
	foreach (gp_override_presets() as $p) {
		$h .= '<option value="' . (int)$p . '"' . ((int)$p === (int)$selected ? ' selected' : '') . '>' . gp_e(gp_override_ttl_label($p)) . '</option>';
	}
	return $h . '</select><label class="gp-ttl-min"><span class="sr-only">' . gp_e(gp_t('ovr_custom')) . '</span>'
		. '<input class="gp-input gp-ltr g-inp" type="number" name="ttl_minutes" min="1" max="' . GP_OVERRIDE_CUSTOM_MAX_MIN . '" inputmode="numeric" placeholder="' . gp_e(gp_t('ovr_custom_ph')) . '" aria-label="' . gp_e(gp_t('ovr_custom')) . '"></label></div>'
		. ($compact ? '' : '<span class="gp-help">' . gp_e(gp_t('ovr_custom_help')) . gp_tip('ovr_custom') . '</span>');
}

// The button colour of a kind (2026.12.13): the colours of the dashboard legend and of the badges, red = stopped, green = allowed.
// Block is red (gp-btn-danger), Allow is green (gp-btn-allow), Browser check and CAPTCHA are neutral (outline). The word is always
// printed, never colour alone. Used by the form buttons and the quick actions.
function gp_override_btn_class($kind) {
	return $kind === 'deny' ? 'gp-btn-danger' : ($kind === 'allow' ? 'gp-btn-allow' : 'gp-btn-ghost');
}

// The four action buttons of the form (the value of name="override" is the kind).
function gp_override_buttons($small = false) {
	$h = '';
	foreach (array('deny' => 'id_deny', 'challenge' => 'id_challenge', 'captcha' => 'id_captcha', 'allow' => 'id_allow') as $kind => $label) {
		$h .= '<button class="gp-btn ' . gp_override_btn_class($kind) . ($small ? ' gp-btn-sm' : '')
			. '" type="submit" name="override" value="' . $kind . '">' . gp_e(gp_t($label)) . '</button>';
	}
	return $h;
}

// Colour class and label of a kind (the word is always printed, never colour alone).
function gp_override_badge($kind) {
	$cls = array('allow' => 'gp-badge-on', 'deny' => 'gp-badge-bad', 'challenge' => 'gp-badge-warn', 'captcha' => 'gp-badge-info');
	$b = gp_override_base($kind);
	$k = isset($cls[$b]) ? $b : 'deny';
	return '<span class="gp-badge ' . $cls[$k] . '">' . gp_e(gp_override_kind_label($k === $b ? $kind : $k)) . '</span>';
}

// "in 14 minutes (2026-11-23 08:12 UTC)" for a time left in seconds; unknown when null.
function gp_override_expires_text($ttl, $now = null) {
	if ($ttl === null) { return gp_t('unknown'); }
	$now = $now === null ? time() : (int)$now;
	$s = max(0, (int)$ttl);
	$left = $s < 60 ? gp_plural($s, 'second') : ($s < 3600 ? gp_plural(intdiv($s, 60), 'minute') : ($s < 86400 ? gp_plural(intdiv($s, 3600), 'hour') : gp_plural(intdiv($s, 86400), 'day')));
	return sprintf(gp_t('ovr_left'), $left, gmdate('Y-m-d H:i', $now + $s));
}

// A same-site place to return to after a quick action: only the Logs, Identity, Live, Dashboard and Models pages, a short query of plain characters.
// It may name the section its message goes to (#msg-<section>: the log row the action was pressed on).
// Returns array(route, params, section or '') or null.
function gp_quick_back($back) {
	if (!is_string($back) || strlen($back) > 2000 || !preg_match('/^index\.php\?r=(logs|identity|live|dashboard|models)(?:&[A-Za-z0-9_\[\]=%.,:+~-]*)*(?:#msg-([a-z0-9-]{1,40}))?$/D', $back, $m)) { return null; }
	$q = array();
	parse_str((string)strtok(substr($back, strlen('index.php?')), '#'), $q);
	unset($q['r']);
	foreach ($q as $k => $v) { if (!is_string($v)) { unset($q[$k]); } }
	return array($m[1], $q, isset($m[2]) ? $m[2] : '');
}

// Mobile networks whose addresses are shared by very many people at once (carrier-grade NAT). Not exhaustive: a hint, not a verdict.
function gp_mobile_asns() { return gp_ipl_mobile_asns(); }

// The warning for an address many users may share: array(reason, label) or null. 100.64.0.0/10 is the carrier-grade NAT range; the
// AS number comes from the compiled ASN database when there is one (the guard's lookup), otherwise only the range is known.
function gp_override_shared_ip($identity) {
	$ip = (string)$identity;
	if (filter_var($ip, FILTER_VALIDATE_IP) === false) { return null; }
	$bin = @inet_pton($ip);
	if ($bin !== false && strlen($bin) === 4 && (ord($bin[0]) === 100 && (ord($bin[1]) & 0xC0) === 64)) { return array('cgnat', '100.64.0.0/10'); }
	if (function_exists('gv_geo_asn') && function_exists('gv_geo_file') && defined('GV_GEO_ASN') && is_file(gv_geo_file(GV_GEO_ASN))) {      // no database: no lookup (and no error line in the guard's log)
		$asn = (int)@gv_geo_asn($ip);
		$list = gp_mobile_asns();
		if ($asn > 0 && isset($list[$asn])) { return array('mobile', 'AS' . $asn . ' ' . $list[$asn]); }
	}
	return null;
}

// The warning as markup (empty when the address is not known to be shared).
function gp_override_shared_note($identity) {
	$s = gp_override_shared_ip($identity);
	if ($s === null) { return ''; }
	return '<div class="gp-note gp-note-strong" role="alert" data-shared-ip="' . gp_e($s[0]) . '">'
		. gp_e(str_replace('%s', $s[1], gp_t('ovr_shared_' . $s[0]))) . ' ' . gp_e(gp_t('ovr_shared_advice')) . '</div>';
}
