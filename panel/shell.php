<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// The redesigned panel's shared parts (2026.12.22): icons, the menu, and the short words a request is shown in. Read only.
// Everything a request carries was written by the client being judged: callers print every value through gp_e().

// A Lucide icon as inline SVG (panel/icons.php, generated). Decorative: a control that shows only an icon names itself.
function gp_icon($name, $class = '') {
	static $icons = null;
	if ($icons === null) { $icons = require __DIR__ . '/icons.php'; }
	if (!isset($icons[$name])) { return ''; }
	return '<svg class="g-i' . ($class !== '' ? ' ' . gp_e($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $icons[$name] . '</svg>';
}

// The menu entries. Each: id => array(label key, icon, section, pages) with pages = route => array(label key, href or null, ACL route).
// A page that is not allowed for the role is left out; an entry with no page left is left out; the entry links to its first page.
function gp_nav_model() {
	return array(
		'overview'  => array('nav_overview', 'layout-dashboard', 'protect', array('dashboard' => array('nav_overview'))),
		'cases'     => array('nav_cases', 'inbox', 'protect', array('cases' => array('nav_cases', 'index.php?r=dashboard&view=cases', 'jobs'))),
		'autopilot' => array('nav_autopilot', 'play', 'protect', array('autopilot' => array('nav_autopilot'))),
		'traffic'   => array('nav_traffic', 'activity', 'protect', array('logs' => array('nav_requests'), 'live' => array('nav_live'), 'identity' => array('id_title'))),
		'rules'     => array('nav_rules', 'shield-check', 'protect', array('rules' => array('nav_rules'))),
		'iplists'   => array('nav_iplists', 'list-filter', 'protect', array('iplists' => array('nav_iplists'))),
		'decisions' => array('nav_decisions', 'timer', 'protect', array('overrides' => array('nav_overrides'))),
		'learning'  => array('nav_learning', 'brain', 'manage', array('models' => array('nav_models'), 'replay' => array('nav_replay'), 'labels' => array('nav_labels'))),
		'health'    => array('nav_health', 'heart-pulse', 'manage', array('jobs' => array('nav_jobs'), 'geo' => array('nav_geo'), 'update' => array('nav_update'),
			'audit' => array('nav_audit'), 'export' => array('nav_export'))),
		'settings'  => array('nav_settings', 'settings', 'manage', array('settings' => array('nav_settings'), 'captcha' => array('nav_captcha'), 'captcha_try' => array('nav_captcha_try'), 'captcha_reach' => array('nav_captcha_reach'), 'config_file' => array('nav_config_file'),
			'exempt' => array('nav_exempt', 'index.php?r=settings#set-paths', 'settings'))),
		'users'     => array('nav_users', 'users', 'manage', array('users' => array('nav_users'), 'account' => array('nav_account'))),
	);
}

// The menu as one role sees it: id => array(label, icon, section, href, on, pages: route => array(label, href, on)).
// Labels are translated. $route: the current route ('' = none).
function gp_nav_for($role, $route) {
	$out = array();
	foreach (gp_nav_model() as $id => $e) {
		$pages = array();
		foreach ($e[3] as $r => $p) {
			$acl = isset($p[2]) ? $p[2] : $r;
			if (!gp_acl_allows((string)$role, $acl, 'GET')) { continue; }
			$pages[$r] = array('label' => gp_t($p[0]), 'href' => isset($p[1]) ? $p[1] : 'index.php?r=' . $r, 'on' => $r === (string)$route);
		}
		if (!$pages) { continue; }
		$on = false;
		foreach ($pages as $p) { $on = $on || $p['on']; }
		$first = reset($pages);
		// A role that may not manage users only has its own account under this entry.
		$label = ($id === 'users' && !isset($pages['users'])) ? gp_t('nav_account') : gp_t($e[0]);
		$out[$id] = array('label' => $label, 'icon' => $e[1], 'section' => $e[2], 'href' => $first['href'], 'on' => $on, 'pages' => $pages);
	}
	return $out;
}

// ------------------------------------------------------------------ parts of a converted page

// A side panel (an editor, the entries of a list, one job): part of the page as it loads, so it works without JavaScript; the close
// button and the shade are links back to the page under it. The layout's script adds Escape (never over typed work).
// $sub_html: markup the caller built (already escaped). The returned string is followed by the body, then gp_drawer_end().
function gp_drawer_begin($id, $title, $close_href, $sub_html = '') {
	return '<a class="g-rshade" href="' . gp_e($close_href) . '" tabindex="-1" aria-hidden="true"></a>'
		. '<div class="g-dw g-redit" id="' . gp_e($id) . '" role="dialog" aria-labelledby="' . gp_e($id) . '-h" data-drawer>'
		. '<header class="g-dw-head"><div><h2 id="' . gp_e($id) . '-h"><bdi>' . gp_e($title) . '</bdi></h2>' . ($sub_html !== '' ? '<p>' . $sub_html . '</p>' : '') . '</div>'
		. '<a class="g-ib" href="' . gp_e($close_href) . '" data-close aria-label="' . gp_e(gp_t('close')) . '">' . gp_icon('x') . '</a></header><div class="g-dw-body">';
}
function gp_drawer_end() { return '</div></div>'; }

// ------------------------------------------------------------------ one request in short words

// The result of a request: array(key: in | checked | stopped | good | other, word, badge class).
function gp_result($act) {
	$act = (string)$act;
	if ($act === 'allow_bot') { return array('good', gp_t('res_good'), 'g-blu'); }
	if (in_array($act, array('allow', 'allow_preview', 'allow_override', 'exempt', 'token_issued'), true)) { return array('in', gp_t('res_in'), 'g-ok'); }
	if ($act === 'challenge' || $act === 'mint_limited') { return array('checked', gp_t('res_checked'), 'g-warn'); }
	if (in_array($act, array('403', '404_hp', '429', 'nonce_bad', 'nonce_replay', 'pow_bad'), true)) { return array('stopped', gp_t('res_stopped'), 'g-bad'); }
	return array('other', $act === '' ? gp_t('unknown') : $act, '');
}

// The result seg of Traffic as an Action filter value (a comma list: any of them matches).
function gp_result_acts($key) {
	$map = array('in' => 'allow,allow_bot,allow_preview,allow_override,exempt,token_issued', 'checked' => 'challenge,mint_limited',
		'stopped' => '403,404_hp,429,nonce_bad,nonce_replay,pow_bad');
	return isset($map[$key]) ? $map[$key] : '';
}

// Why a request got its result, in a few words: array(text, is a test). A rule, list or decision first; then what is only being
// tested; the weak signals only when the request was not simply let in.
// The page of the rule or IP list a reason code names, for a role that may open it ('' otherwise: no such code, deleted, no right).
function gp_reason_page($code, $role) {
	$i = gp_reason_info($code);
	if ($i['ref'][0] === '' || !function_exists('gp_acl_allows') || !gp_acl_allows((string)$role, $i['ref'][0] === 'rule' ? 'rules' : 'iplists', 'GET')) { return ''; }
	$t = gp_reason_target($i['ref'][0], $i['ref'][1]);
	return $t[0] === null ? '' : $t[1];
}

function gp_why(array $row) {
	$res = gp_result($row['act'] ?? '');
	$rs = array_values(array_filter((array)($row['rs'] ?? array()), 'is_string'));
	$strong = ''; $test = ''; $weak = '';
	foreach ($rs as $code) {
		$i = gp_reason_info($code);
		if ($i['monitor']) {
			if ($test === '' && ($i['category'] === 'rule' || $i['category'] === 'iplist' || $i['category'] === 'captcha')) { $test = $code; }
			continue;
		}
		if ($i['category'] === 'signal' || $i['category'] === 'token') { if ($weak === '') { $weak = $code; } continue; }
		if ($strong === '') { $strong = $code; }
	}
	$name = function ($code, $bare = false) {
		$i = gp_reason_info($code);
		if ($i['ref'][0] !== '') {
			$t = gp_reason_target($i['ref'][0], $i['ref'][1]);
			$n = $t[0] !== null && $t[0] !== '' ? $t[0] : '#' . $i['ref'][1];
			return $bare ? $n : sprintf(gp_t($i['ref'][0] === 'rule' ? 'why_rule' : 'why_list'), $n);
		}
		return $i['name'];
	};
	$ovr = (string)($row['ovr'] ?? '');
	if ($ovr !== '') { return array(sprintf(gp_t('why_decision'), gp_field_value('ovr', $ovr)), false); }
	if ($res[0] === 'good' && (string)($row['botv'] ?? '') === 'ok') { return array(gp_t('why_verified'), false); }
	// A 429 is a rate limit: it shares the result "Blocked" with a 403, so the reason says which of the two it was.
	if ((string)($row['act'] ?? '') === '429' && ($strong === '' || gp_reason_info($strong)['ref'][0] === '')) {
		return $strong === '' ? array(gp_t('rsn_cat_ratelimit'), false) : array(gp_t('rsn_cat_ratelimit'), false, $strong);
	}
	if ($strong !== '') { return array($name($strong), false, $strong); }
	if ($test !== '') { return array(sprintf(gp_t('why_test'), $name($test, true)), true, $test); }
	if ($res[0] !== 'in' && $weak !== '') { return array($name($weak), false); }
	return array('', false);
}

// The app whose built-in browser this is ('Instagram', 'Facebook', ...), or ''. A script can copy the text: it names, it proves nothing.
function gp_ua_inapp($ua) {
	foreach (array('Instagram' => '/\bInstagram[ \/]\d/', 'Threads' => '/\bBarcelona[ \/]\d/', 'Messenger' => '/FBAN\/Messenger|FB_IAB\/(Orca|Messenger)/i',
		'Facebook' => '/FBAN\/|FBAV\/|FB_IAB\//', 'TikTok' => '/musical_ly|BytedanceWebview|\bTikTok\b/i', 'Snapchat' => '/\bSnapchat\//',
		'LinkedIn' => '/LinkedInApp/', 'Line' => '/\bLine\/\d/', 'Telegram' => '/\bTelegram(-Android)?\//i', 'Google app' => '/\bGSA\/\d/') as $name => $re) {
		if (preg_match($re, (string)$ua)) { return $name; }
	}
	return '';
}

// What speaks for what, in one request: list of array(badge class, word, text, explanation, code). The request panel and the visitor view
// show the same signs.
function gp_row_signs(array $row) {
	$signs = array();
	foreach (array_values(array_filter((array)($row['rs'] ?? array()), 'is_string')) as $code) {
		$i = gp_reason_info($code);
		$text = $i['ref'][0] !== '' ? gp_reason_label($code) : $i['name'];
		if ($i['monitor']) { $signs[] = array('g-pur', gp_t('sign_test'), $text, $i['explain'], $code); }
		elseif ($i['base'] === 'IPL_ALLOW' || $i['base'] === 'STAFF') { $signs[] = array('g-ok', gp_t('sign_allowed'), $text, $i['explain'], $code); }
		else { $signs[] = array('g-bad', gp_t('sign_bot'), $text, $i['explain'], $code); }
	}
	if ((string)($row['botv'] ?? '') === 'ok') { $signs[] = array('g-blu', gp_t('sign_crawler'), gp_t('why_verified'), '', ''); }
	// A passed JS challenge is not proof of a person (automated browsers pass it); a solved CAPTCHA is the only sign that is.
	if ((string)($row['tok'] ?? '') === 'v') { $signs[] = array('', gp_t('sign_weak'), gp_t('sign_cookie'), gp_t('sign_weak_token_x'), ''); }
	if ((string)($row['cap'] ?? '') === 'ok') {
		// Asked for one type by name now (2026.12.39): the one it solved here is the one it had learned.
		$t = function_exists('gp_ct_asked') ? gp_ct_asked(gp_rules_state()['rules'], (string)($row['dev'] ?? ''), (string)($row['ip'] ?? ''), (string)($row['ua'] ?? ''), (int)($row['asn'] ?? 0), (string)($row['cc'] ?? ''), time()) : '';
		if ($t !== '' && (string)($row['cty'] ?? '') !== $t) { $signs[] = array('', gp_t('sign_weak'), gp_t('sign_captcha'), sprintf(gp_t('sign_captcha_old'), gp_ct_label($t)), ''); return $signs; }
		$signs[] = array('g-ok', gp_t('sign_person'), gp_t('sign_captcha'), '', '');
	}
	return $signs;
}

// A browser (or program) from its User-Agent, short enough for a table: "Chrome 143, Android", "Instagram, iPhone", "curl 8.9.1", "Googlebot".
function gp_ua_short($ua) {
	$ua = (string)$ua;
	if (trim($ua) === '') { return gp_t('ua_none'); }
	if (preg_match('/(Googlebot|bingbot|YandexBot|DuckDuckBot|Applebot|AhrefsBot|SemrushBot|GPTBot|ClaudeBot|Amazonbot|Bytespider|facebookexternalhit|Twitterbot|TelegramBot|PetalBot|MJ12bot|DotBot|SeznamBot|Baiduspider)/i', $ua, $m)) { return $m[1]; }
	if (preg_match('/^(curl|Wget|python-requests|python-urllib|Python-urllib|Go-http-client|okhttp|Java|libwww-perl|Scrapy|axios|node-fetch|GuzzleHttp|PostmanRuntime)\/?\s?([\d.]*)/i', $ua, $m)) {
		return trim($m[1] . ' ' . substr($m[2], 0, 10));
	}
	$os = '';
	if (strpos($ua, 'Android') !== false) { $os = 'Android'; }
	elseif (strpos($ua, 'iPhone') !== false) { $os = 'iPhone'; }
	elseif (strpos($ua, 'iPad') !== false) { $os = 'iPad'; }
	elseif (strpos($ua, 'Windows') !== false) { $os = 'Windows'; }
	elseif (strpos($ua, 'Macintosh') !== false) { $os = 'Mac'; }
	elseif (strpos($ua, 'Linux') !== false) { $os = 'Linux'; }
	$app = gp_ua_inapp($ua);
	if ($app !== '') { return $app . ($os !== '' ? ', ' . $os : ''); }
	foreach (array('HeadlessChrome' => 'Headless Chrome', 'Edg' => 'Edge', 'EdgA' => 'Edge', 'SamsungBrowser' => 'Samsung Internet', 'OPR' => 'Opera',
		'FxiOS' => 'Firefox', 'Firefox' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Version' => 'Safari') as $token => $name) {
		if (preg_match('#\b' . $token . '/(\d+)#', $ua, $m)) {
			if ($token === 'Version' && strpos($ua, 'Safari') === false) { continue; }
			return $name . ' ' . $m[1] . ($os !== '' ? ', ' . $os : '');
		}
	}
	return gp_cut($ua, 40);
}

// The network of an address number: its name from the networks list, "AS<n>" without one, "Unknown network" for none.
function gp_net_name($asn) {
	$asn = (int)$asn;
	if ($asn <= 0) { return gp_t('net_unknown'); }
	if (!function_exists('gp_asn_info')) { return 'AS' . $asn; }      // the GeoIP helpers are not loaded (the background job, a test)
	$i = gp_asn_info($asn);
	return $i[0];
}

// Text as the log holds it: a browser sends the letters of a non-English address percent-encoded.
function gp_find_encoded($t) {
	return (string)preg_replace_callback('/[^\x00-\x7F]+/', function ($m) { return rawurlencode($m[0]); }, (string)$t);
}

// $t as a page, taken apart at "?" the way the Page column shows one: array of filter values.
function gp_find_page($t, $has) {
	$cut = strpos($t, '?');
	$path = $cut === false ? $t : substr($t, 0, $cut);
	$out = array();
	if ($path !== '') {
		$enc = gp_find_encoded($path);
		$out['path'] = $enc !== $path && !(is_callable($has) && $has('path', $path) === true) ? $enc : $path;
	}
	if ($cut !== false && $cut + 1 < strlen($t)) { $out['qs'] = gp_find_encoded(substr($t, $cut + 1)); }
	return $out ? $out : array('path' => $t);
}

// The top bar's search (?r=logs&find=): what the text means, as array(route, query) of the page that shows it, or null for empty text.
// An address or network, a device id and a page filter Traffic (a page with its query string too); the id or name of a rule or an IP
// list, or a setting, opens that page; a browser filters by User-Agent. The text is only ever used as a filter value.
function gp_find_target($t, $has = null) {
	$t = trim((string)$t);
	if ($t === '') { return null; }
	$ip = strpos($t, '/') !== false && preg_match('~^([0-9A-Fa-f:.]+)/(\d{1,3})$~', $t, $m) ? $m[1] : $t;
	if (filter_var($ip, FILTER_VALIDATE_IP) !== false) { return array('logs', array('ip' => $t)); }
	if (preg_match('/^[0-9a-fA-F]{24}$/', $t)) { return array('logs', array('dev' => strtolower($t))); }
	if ($t[0] === '/' || ($t[0] !== '?' && strpos($t, '?') !== false && strpos($t, ' ') === false)) { return array('logs', gp_find_page($t, $has)); }
	// The start of an address ("198.18.7" or "198.18.") is the range of addresses that start so.
	if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){0,2})\.$|^(\d{1,3}(?:\.\d{1,3}){1,2})$/', $t, $m)) {
		$oct = explode('.', isset($m[2]) ? $m[2] : $m[1]);
		if (!array_filter($oct, function ($o) { return (int)$o > 255; })) { return array('logs', array('ip' => implode('.', array_pad($oct, 4, '0')) . '/' . (8 * count($oct)))); }
	}
	foreach (array('rules' => array('gp_rules_state', 'rules'), 'iplists' => array('gp_iplists_state', 'lists')) as $route => $src) {
		if (!function_exists($src[0])) { continue; }
		foreach ((array)$src[0]()[$src[1]] as $it) {
			if (strcasecmp((string)($it['id'] ?? ''), $t) === 0 || strcasecmp((string)($it['name'] ?? ''), $t) === 0) { return array($route, array()); }
		}
	}
	// A setting, by its key or its whole name, or by several words of its name. A single other word is more likely a browser.
	$lc = function ($x) { return function_exists('mb_strtolower') ? mb_strtolower($x, 'UTF-8') : strtolower($x); };
	$q = $lc($t);
	foreach (function_exists('gp_overlay_whitelist') ? array_keys(gp_overlay_whitelist()) : array() as $key) {
		$k = 'lbl_' . str_replace('.', '_', $key);
		$label = gp_t($k) === $k ? '' : $lc(gp_t($k));
		if ($q === $lc($key) || ($label !== '' && ($q === $label || (strpos($q, ' ') !== false && strpos($label, $q) !== false)))) { return array('settings', array('find' => $t)); }
	}
	// A browser as the lists write it ("Chrome 124, Android", "curl 8.9.1") is "Chrome/124", "curl/8.9.1" in its User-Agent; the
	// system after the comma is left out, the User-Agent text filter holds one piece only.
	$b = (string)preg_replace('~,\s*(Android|iPhone|iPad|Windows|Mac|Linux)$~i', '', $t);
	$tokens = array('chrome' => 'Chrome', 'firefox' => 'Firefox', 'safari' => 'Version', 'edge' => 'Edg', 'edg' => 'Edg', 'opera' => 'OPR',
		'samsung internet' => 'SamsungBrowser', 'headless chrome' => 'HeadlessChrome');
	if (preg_match('~^(' . implode('|', array_keys($tokens)) . ')[ /](\d+)$~i', $b, $m)) {
		return array('logs', array('ua' => $tokens[strtolower($m[1])] . '/' . $m[2]));
	}
	if (preg_match('~^([A-Za-z][A-Za-z0-9._-]*) (\d+(?:\.\d+)+)$~', $b, $m)) { return array('logs', array('ua' => $m[1] . '/' . $m[2])); }
	if ($b !== $t) { return array('logs', array('ua' => $b)); }
	$browser = preg_match('~^(mozilla|chrome|firefox|safari|edg|edge|opera|curl|wget|python|okhttp|scrapy|headless|android|iphone|ipad|windows|macintosh|linux|instagram|telegram)\b|bot\b|spider|crawler~i', $t);
	if ($browser) { return array('logs', array('ua' => $t)); }
	// Any other text: a page when an address holds it, else a browser when a User-Agent does, else the part after "?" of an
	// address. $has('path'|'ua', word) asks the search index (null: there is none to ask: a page, or a browser for a "/" inside).
	$ask = function ($what, $v) use ($has) { return is_callable($has) ? $has($what, $v) : null; };
	$page = $ask('path', $t);
	if ($page === null) { return array('logs', array((strpos($t, '/') !== false ? 'ua' : 'path') => $t)); }
	if ($page) { return array('logs', array('path' => $t)); }
	$enc = gp_find_encoded($t);
	if ($enc !== $t && $ask('path', $enc)) { return array('logs', array('path' => $enc)); }
	if ($ask('ua', $t)) { return array('logs', array('ua' => $t)); }
	return array('logs', array('qs' => $enc));
}

// When the numbers the background job makes (groups, stopped real people, test rules: panel/ready.php gp_derive) were counted, from
// gp_groups()'s and gp_ready_evidence()'s answers: null without the index, 0 while there is no result, else the older of the two.
function gp_derived_at($groups, $ready) {
	$at = array();
	if (is_array($groups)) { $at[] = (int)($groups['at'] ?? 0); }
	if ($ready !== null) { $at[] = $ready === false ? 0 : (int)($ready['@at'] ?? 0); }
	return $at ? min($at) : null;
}

// One line when those numbers are missing or old ($at from gp_derived_at), else ''.
function gp_derived_note($at, $role) {
	if ($at === null) { return ''; }
	$age = gp_derived_age($at);
	if ((int)$at > 0 && $age === 0) { return ''; }
	$text = (int)$at > 0 ? sprintf(gp_t('derived_old'), gp_age($at)) : gp_t('derived_none');
	$link = gp_acl_allows($role, 'jobs', 'GET') ? ' <a href="index.php?r=jobs&amp;job=logindex#job-detail">' . gp_e(gp_t('derived_job')) . '</a>' : '';
	return '<p class="g-note' . ((int)$at > 0 ? ' g-warn' : '') . '" role="status" data-derived="' . ((int)$at > 0 ? 'old' : 'none') . '">' . gp_icon((int)$at > 0 ? 'triangle-alert' : 'info')
		. '<span>' . gp_e($text) . $link . '</span></p>';
}

// ---------------------------------------------------------------------------- protection state (2026.12.25)
// One answer for the side menu, Overview, the full view, Cases and the demo view:
//   paused   the pause switch is on: the guard checks and stops nothing
//   test     nothing is blocked or challenged: no switch, no active rule or blocklist, no enforced score CAPTCHA, no temporary block or challenge
//   partial  something is blocked or challenged, but one of the three parts below is missing
//   on       the JS challenge for everybody, rate limiting, and high risk scores handled: by score blocking or by the score CAPTCHA
//            (2026.12.28; before, the score blocking switch had to be on too)
// $temp says whether a temporary block or check is active (true, false, or null when that could not be read); it may be a function,
// which is then asked only when the answer depends on it. $gd: whether PHP can draw the CAPTCHA image (null: ask this server).
// Pure apart from those two.
function gp_protection_state(array $cfg, array $rules, array $lists, $paused, $temp = false, $now = null, $gd = null) {
	$now = $now === null ? time() : (int)$now;
	$forced = ($cfg['secret'] ?? 'CHANGE_ME') === 'CHANGE_ME';
	$out = array('state' => 'partial', 'forced' => $forced, 'off' => array(), 'share' => null, 'captcha' => false, 'temp' => false,
		'rules' => 0, 'lists' => 0, 'test_rules' => 0, 'test_lists' => 0);
	foreach (array('block', 'challenge', 'ratelimit') as $k) {
		if ($forced || empty($cfg['enforce'][$k])) { $out['off'][] = $k; }
	}
	$pct = isset($cfg['challenge']['pct']) ? max(0, min(100, (int)$cfg['challenge']['pct'])) : 100;
	if (!in_array('challenge', $out['off'], true) && $pct < 100) { $out['share'] = $pct; }
	$out['captcha'] = !$forced && (int)($cfg['captcha']['score'] ?? 0) > 0 && ($cfg['captcha']['score_mode'] ?? '') === 'enforce';
	$out = array_merge($out, gp_protection_high_score($cfg, $forced, $gd));
	foreach ($rules as $r) {
		if (empty($r['enabled']) || (!empty($r['expires_at']) && (int)$r['expires_at'] <= $now)) { continue; }
		if (($r['mode'] ?? '') !== 'enforce') { $out['test_rules']++; }
		elseif (!$forced && ($r['action'] ?? '') !== 'log') { $out['rules']++; }
	}
	foreach ($lists as $l) {
		if (empty($l['enabled'])) { continue; }
		if (($l['mode'] ?? '') !== 'enforce') { $out['test_lists']++; }
		elseif (!$forced && ($l['type'] ?? '') === 'block') { $out['lists']++; }
	}
	if ($paused) { $out['state'] = 'paused'; return $out; }
	if (!$forced && !array_intersect($out['off'], array('challenge', 'ratelimit')) && $out['share'] === null && $out['high'] !== '') { $out['state'] = 'on'; return $out; }
	if (count($out['off']) < 3 || $out['rules'] || $out['lists'] || $out['captcha']) { return $out; }
	$out['temp'] = is_callable($temp) ? $temp() : $temp;
	if ($out['temp'] !== true) { $out['state'] = 'test'; }
	return $out;
}

// What handles a high risk score: score blocking (a 403), or the score CAPTCHA when it can really reach such a score: its mode is
// Active, its threshold is above 0 and not higher than the score block threshold, and the image can be drawn. array(high => 'block' |
// 'captcha' | '', high_why => why neither does: 'none' | 'log' | 'above' | 'gd' | '', high_at => the CAPTCHA's threshold,
// hard => the score block threshold). Nothing handles it while the secret is the placeholder.
function gp_protection_high_score(array $cfg, $forced, $gd = null) {
	$at = (int)($cfg['captcha']['score'] ?? 0);
	$hard = (int)($cfg['hard_block_score'] ?? 60);
	$out = array('high' => '', 'high_why' => '', 'high_at' => $at, 'hard' => $hard);
	if ($forced) { return $out; }
	if (!empty($cfg['enforce']['block'])) { $out['high'] = 'block'; }
	elseif ($at <= 0) { $out['high_why'] = 'none'; }
	elseif (($cfg['captcha']['score_mode'] ?? '') !== 'enforce') { $out['high_why'] = 'log'; }
	elseif ($at > $hard) { $out['high_why'] = 'above'; }
	elseif (!($gd === null ? (function_exists('gv_captcha_available') && gv_captcha_available()) : $gd)) { $out['high_why'] = 'gd'; }
	else { $out['high'] = 'captcha'; }
	return $out;
}

// The badge colour of a state.
function gp_protection_badge($state) {
	return array('on' => 'gp-badge-on', 'partial' => 'gp-badge-warn', 'test' => 'gp-badge-off', 'paused' => 'gp-badge-bad')[$state] ?? 'gp-badge-off';
}

// The state in a few words.
function gp_protection_title(array $s) {
	if ($s['state'] === 'test' && $s['temp'] === null) { return gp_t('prot_test_unsure'); }
	return gp_t('prot_' . $s['state']);
}

// What the state means here: what is missing, and how many rules and lists are only monitored.
function gp_protection_note(array $s) {
	if ($s['state'] === 'paused') { return gp_t('prot_note_paused'); }
	$join = function (array $x) { return implode('. ', array_map(function ($p) { return rtrim($p, '.'); }, $x)) . '.'; };
	$testing = array();
	if ($s['test_rules']) { $testing[] = gp_plural($s['test_rules'], 'rule'); }
	if ($s['test_lists']) { $testing[] = gp_plural($s['test_lists'], 'list'); }
	$testing = $testing ? sprintf(gp_t('prot_testing'), implode(' ' . gp_t('prot_and') . ' ', $testing)) : '';
	$out = array();
	if ($s['state'] === 'on') {
		if ($s['high'] === 'captcha') { $out[] = gp_t('prot_note_captcha_high'); }
		if ($testing !== '') { $out[] = $testing; }
		return $join($out ?: array(gp_t('prot_all_on')));
	}
	if ($s['forced']) { $out[] = gp_t('prot_note_forced'); }
	if ($s['state'] === 'test') {
		if ($s['temp'] === null) { $out[] = gp_t('prot_note_temp_unknown'); }
		if ($testing !== '') { $out[] = $testing; }
		elseif (!$out) { $out[] = gp_t('prot_note_nothing'); }
		return $join($out);
	}
	if (!$s['forced']) {
		// Score blocking is not listed as missing by itself: high scores may get a CAPTCHA instead.
		$off = array_values(array_intersect($s['off'], array('challenge', 'ratelimit')));
		if ($off) { $out[] = sprintf(gp_t('prot_note_off'), implode(', ', array_map(function ($k) { return gp_t('prot_sw_' . $k); }, $off))); }
		if ($s['share'] !== null) { $out[] = sprintf(gp_t('prot_note_share'), gp_num($s['share'])); }
		if ($s['high_why'] === 'above') { $out[] = sprintf(gp_t('prot_note_high_above'), gp_num($s['high_at']), gp_num($s['hard'])); }
		elseif ($s['high_why'] !== '') { $out[] = gp_t('prot_note_high_' . $s['high_why']); }
	}
	if (count($s['off']) === 3 && !$s['forced']) {
		$by = array();
		if ($s['rules']) { $by[] = gp_plural($s['rules'], 'rule'); }
		if ($s['lists']) { $by[] = gp_plural($s['lists'], 'list'); }
		if ($s['captcha']) { $by[] = gp_t('prot_by_captcha'); }
		if ($s['temp'] === true) { $by[] = gp_t('prot_by_temp'); }
		$last = array_pop($by);
		$out[] = sprintf(gp_t('prot_note_only'), $by ? implode(', ', $by) . ' ' . gp_t('prot_and') . ' ' . $last : $last);
	}
	if ($testing !== '') { $out[] = $testing; }
	return $join($out);
}

// The state line at the top of Overview and Cases. $hide_on: not drawn on a wide screen while protection is fully on, where the side
// menu already says it (a phone has no side menu on the page).
function gp_protection_bar_html(array $s, $hide_on = false) {
	return '<p class="g-statebar' . ($s['state'] === 'on' && $hide_on ? ' g-statebar-on' : '') . '" role="status" data-ov="state" data-state="' . gp_e($s['state']) . '">'
		. '<i class="g-lamp g-lamp-' . gp_e($s['state']) . '" aria-hidden="true"></i><span><b>' . gp_e(gp_protection_title($s)) . '</b> <span>' . gp_e(gp_protection_note($s)) . '</span></span></p>';
}

// The state as this request sees it.
function gp_protection_now() {
	return gp_protection_state(gp_cfg(), gp_rules_state()['rules'], gp_iplists_state()['lists'], gp_killswitch_on(), 'gp_temp_stops_active');
}

