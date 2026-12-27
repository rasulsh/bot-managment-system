<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// System -> Export (2026.12.16): one JSON file with every setting and the key reports, for the operator to analyse with AI tools.
//
// The file is built in the request that asks for it (a POST of the admin role, with the CSRF token) and sent as a download; nothing is
// written on the server except the audit log line that says it was downloaded. It READS what the panel already reads: the effective
// configuration, the rules, the IP lists, the auto-updated lists, the temporary decisions (Redis), the analyzer's snapshot.json (the
// Dashboard's numbers: no log is scanned here), the job status files and the audit log. Nothing in guard/ or analyzer/ is changed.
//
// Two rules hold for every byte of the file (docs/09-ADMIN-PANEL.md, "Export"):
//   1. No secret, not even part of one. The settings that are secrets are replaced by "[redacted]" by name (gp_export_secret_keys), and
//      then every string of the finished document is checked against every secret VALUE this install has (the token secret, the holdout
//      salt, the Redis password, the operator test key, the staff key, the panel's session secret and password hashes, every user's
//      password hash, the cookies and the CSRF token of this request) and against 12-character pieces of the longer ones; a string that
//      holds one becomes "[redacted]" as a whole (gp_export_scrub). URL parameters and headers that carry keys are redacted too.
//   2. With "Mask IP addresses and device ids" (the default), after the scrub: IPv4 keeps its first three octets (5.114.47.x), IPv6 its
//      first three groups (2001:db8:1::x), a device id its first 6 characters and "…". AS numbers, countries and User-Agent strings are
//      kept as they are. A field that holds an address or a device id is masked as a whole; in free text (a note, a path, an error) an
//      address is masked unless it is right after "/" or a letter, so a browser version such as Chrome/130.0.0.1 stays (gp_export_mask_doc).

define('GP_EXPORT_FORMAT', 1);
define('GP_EXPORT_REDACTED', '[redacted]');
define('GP_EXPORT_LIST_ENTRIES', 200);       // a list's entries are in the file only up to this many
define('GP_EXPORT_CHANGES', 100);            // the newest audit log entries
define('GP_EXPORT_DECISIONS', 1000);         // temporary decisions, at most
define('GP_EXPORT_PARSE_BYTES', 1048576);    // a list source up to this size is read to count its entries

function gp_export_windows() { return array('24h', '7d'); }

// The download name, in the panel's time zone.
function gp_export_filename($now) { return 'bot-guard-export-' . date('Ymd-Hi', (int)$now) . '.json'; }

// ISO 8601 with the panel's offset, or null for "never" (0 or a missing time).
function gp_export_iso($ts) {
	return (is_numeric($ts) && (float)$ts > 0) ? date('c', (int)$ts) : null;
}

// A window label for a number of hours ("24h", "7d", "48h").
function gp_export_window_label($hours) {
	$h = (int)$hours;
	if ($h > 0 && $h % 24 === 0 && $h !== 24) { return ($h / 24) . 'd'; }
	return ($h > 0 ? $h : 24) . 'h';
}

// ---------------------------------------------------------------------------------------------------------------- secrets

// The settings that are secrets: never in the file, whatever their value. 'set' tells whether a real value is configured.
function gp_export_secret_keys() { return array('secret', 'holdout_salt', 'redis.password', 'challenge.test_key'); }

// Every secret value of this install (and of this request), for the scrub. Placeholders and values shorter than 6 characters are left
// out (they cannot be told apart from ordinary words). Same sources as scripts/secret-values.php, plus the request's cookies and token.
function gp_export_secret_values() {
	$out = array();
	$add = function ($v) use (&$out) { if (is_string($v) && strlen($v) >= 6 && !in_array($v, array('CHANGE_ME', 'CHANGE_ME_TOO'), true)) { $out[$v] = true; } };
	$cfg = gp_cfg();
	$add($cfg['secret'] ?? '');
	$add($cfg['holdout_salt'] ?? '');
	$add($cfg['redis']['password'] ?? '');
	$add($cfg['challenge']['test_key'] ?? '');
	if (function_exists('gv_staff_key_read')) { $add(gv_staff_key_read()); }
	if (function_exists('gv_ct_keys_read')) { foreach (gv_ct_keys_read() as $k) { $add($k['secret'] ?? ''); } }          // the outside CAPTCHA services
	$pc = function_exists('gp_panel_config') ? gp_panel_config() : null;
	if (is_array($pc)) { foreach (array('password_hash', 'session_secret', 'password') as $k) { $add($pc[$k] ?? ''); } }
	if (function_exists('gp_users_state')) {
		$us = gp_users_state();
		foreach ((isset($us['users']) && is_array($us['users'])) ? $us['users'] : array() as $u) { if (is_array($u)) { $add($u['password_hash'] ?? ''); } }
	}
	// The request's cookies: the session id, the "known device" cookie, the login form token, the guard's own cookies when the panel shares
	// their path. Only values of 16 characters or more: a session or token value is longer, and a short value ("dark") would match words.
	foreach ((isset($_COOKIE) && is_array($_COOKIE)) ? $_COOKIE : array() as $cv) { if (is_string($cv) && strlen($cv) >= 16) { $add($cv); } }
	if (PHP_SAPI !== 'cli' && function_exists('gp_csrf_token') && gp_current_user() !== null) { $add(gp_csrf_token()); }
	return array_keys($out);
}

// The needles the scrub looks for: every secret value, and every 12-character piece of a value of 16 characters or more (a secret that
// was cut, or printed in part, is still found). A password hash is cut after its algorithm and parameters ("$2y$10$", "$argon2id$v=19$
// m=...$"), which are the same for every hash and say nothing.
function gp_export_needles(array $secrets) {
	$out = array();
	foreach ($secrets as $s) {
		$s = (string)$s;
		$out[$s] = true;
		$body = $s;
		if ($s !== '' && $s[0] === '$' && ($cut = strrpos($s, '$')) !== false && $cut > 0) { $body = substr($s, $cut + 1); }
		if (strlen($body) >= 16) {
			for ($i = 0, $n = strlen($body) - 12; $i <= $n; $i++) { $out[substr($body, $i, 12)] = true; }
		}
	}
	return array_keys($out);
}

// Query parameters and words that carry a key: their value is redacted wherever it appears (a feed URL, a job's error text).
function gp_export_key_param_rx() { return '/((?:^|[?&;\s"\'(])(?:[A-Za-z0-9_.-]*(?:api[_-]?key|apikey|access[_-]?token|auth[_-]?token|token|secret|password|passwd|pwd|passphrase|credential|signature|sig|session(?:id)?|key))=)([^&\s"\'#)]+)/i'; }

function gp_export_scrub_text($s) {
	$s = (string)$s;
	if (strpbrk($s, '=:') === false && stripos($s, 'bearer') === false && stripos($s, 'basic') === false && stripos($s, 'token') === false) { return $s; }
	$s = (string)preg_replace(gp_export_key_param_rx(), '$1' . GP_EXPORT_REDACTED, $s);
	// A header written out ("Authorization: Bearer ...", "X-Api-Key: ..."): the value when it looks like a key (12 or more key characters).
	$s = (string)preg_replace('/\b(Bearer|Basic|Token)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 ' . GP_EXPORT_REDACTED, $s);
	$s = (string)preg_replace('/\b((?:x-)?api[_-]?key|apikey|access[_-]?token|auth[_-]?token|password|passwd|secret)(\s*:\s*)[A-Za-z0-9._~+\/=-]{12,}/i', '$1$2' . GP_EXPORT_REDACTED, $s);
	return $s;
}

// The scrub of rule 1 over a whole document: a string (a value or a key) that holds a needle becomes "[redacted]"; key=value parameters
// and Authorization values that look like keys are redacted in place. Returns the clean document.
function gp_export_scrub($doc, array $needles) {
	// One pass first over all the text of the document joined together: most documents hold no needle at all, and then only the cheap
	// parameter rule runs per string.
	$all = array();
	$collect = function ($v) use (&$collect, &$all) {
		if (is_string($v)) { $all[] = $v; return; }
		if (is_array($v)) { foreach ($v as $k => $x) { if (is_string($k)) { $all[] = $k; } $collect($x); } }
	};
	$collect($doc);
	$blob = implode("\0", $all);
	$hit = array();
	foreach ($needles as $n) { if ($n !== '' && strpos($blob, $n) !== false) { $hit[] = $n; } }
	$fix = function ($s) use ($hit) {
		foreach ($hit as $n) { if (strpos($s, $n) !== false) { return GP_EXPORT_REDACTED; } }
		return gp_export_scrub_text($s);
	};
	$walk = function ($v) use (&$walk, $fix) {
		if (is_string($v)) { return $fix($v); }
		if (!is_array($v)) { return $v; }
		$out = array();
		$n = 0;
		foreach ($v as $k => $x) {
			if (is_string($k)) {
				$k2 = $fix($k);
				if ($k2 !== $k) { $k2 = GP_EXPORT_REDACTED . ' ' . (++$n); }       // two redacted keys must not collapse into one
				$k = $k2;
			}
			$out[$k] = $walk($x);
		}
		return $out;
	};
	return $walk($doc);
}

// The URL of a list as it may be shown: no user name or password, and the value of a key-like query parameter redacted.
function gp_export_url($url) {
	$url = (string)$url;
	$url = preg_replace('~^([a-z][a-z0-9+.-]*://)[^/@?#]*@~i', '$1', $url);
	return gp_export_scrub_text($url);
}

// ---------------------------------------------------------------------------------------------------------------- masking
//
// By FIELD, not by value over the whole file: a User-Agent string is never touched, because its browser version (Chrome/130.0.0.1) has the
// shape of an address and is exactly what a bot analysis reads. With the box on (gp_export_mask_doc):
//   - a field that holds an address or a device id is masked as a whole: the keys ip, address and entry (an IP list entry, a CIDR), dev,
//     device and identity (a temporary decision); the address and device top lists; the identity an override or label line of Change
//     history names; an object key that is itself an address or a device id (a look-up key);
//   - the User-Agent fields are left as they are: the keys ua, user_agent, user_agents, bot (a crawler name), known_bots and
//     preview_bots, and the User-Agent top list;
//   - every other string is free text (a note, a path, an error, a setting): an IPv4 address in it is masked only where it is NOT right
//     after "/" or a letter, and an IPv6 address under the same rule. "Chrome/130.0.0.1", "v1.2.3.4" and "/files/1.2.3.4" stay; "from
//     1.2.3.4", "ip=1.2.3.4" and "(1.2.3.4)" are masked. A device id is not looked for in free text: the guard's ids are 24 hex characters,
//     like a database id in a path (/item/5f8d0d55b54764421b7156c9).

function gp_export_ua_keys() { return array('ua', 'user_agent', 'user_agents', 'bot', 'known_bots', 'preview_bots'); }
function gp_export_addr_keys() { return array('ip', 'address', 'entry'); }
function gp_export_id_keys() { return array('dev', 'device', 'identity'); }

function gp_export_mask_ipv4($ip) {
	$p = explode('.', (string)$ip);
	return count($p) === 4 ? $p[0] . '.' . $p[1] . '.' . $p[2] . '.x' : (string)$ip;
}

function gp_export_mask_ipv6($ip) {
	$bin = @inet_pton((string)$ip);
	if ($bin === false || strlen($bin) !== 16) { return (string)$ip; }
	$g = unpack('n8', $bin);
	return sprintf('%x:%x:%x::x', $g[1], $g[2], $g[3]);
}

// A device id: its first 6 characters and "…" (at most half of a short id, so a short test id is never shown whole).
function gp_export_mask_dev($dev) {
	$dev = (string)$dev;
	if ($dev === '') { return ''; }
	return substr($dev, 0, max(1, min(6, intdiv(strlen($dev), 2)))) . '…';
}

// A field that holds an address: the address, or address/prefix (an IP list entry, a CIDR), masked. Anything else in such a field has
// every address masked wherever it stands, "/" or a letter before it or not: the field is known to hold addresses.
function gp_export_mask_addr($v) {
	$v = (string)$v;
	$p = strpos($v, '/');
	$a = $p === false ? $v : substr($v, 0, $p);
	$len = $p === false ? '' : substr($v, $p);
	if ($len === '' || preg_match('~^/[0-9]{1,3}$~', $len) === 1) {
		if (filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) { return gp_export_mask_ipv4($a) . $len; }
		if (filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) { return gp_export_mask_ipv6($a) . $len; }
	}
	return gp_export_mask_text($v, true);
}

// An identity (an address, a prefix or a device id) masked as a whole.
function gp_export_mask_identity($id) {
	$id = (string)$id;
	if ($id === '') { return ''; }
	$p = strpos($id, '/');
	if (filter_var($p === false ? $id : substr($id, 0, $p), FILTER_VALIDATE_IP) !== false) { return gp_export_mask_addr($id); }
	return gp_export_mask_dev($id);
}

// A look-up key: an object key that is an address, address/prefix or a guard device id (24 lowercase hex characters).
function gp_export_is_identity($k) {
	$k = (string)$k;
	if (preg_match('/^[0-9a-f]{24}$/', $k) === 1) { return true; }
	$p = strpos($k, '/');
	return filter_var($p === false ? $k : substr($k, 0, $p), FILTER_VALIDATE_IP) !== false && ($p === false || preg_match('~^/[0-9]{1,3}$~', substr($k, $p)) === 1);
}

// Free text: every IPv4 address (not part of a longer dotted number) that is not right after "/" or a letter, and every IPv6 address
// (checked by PHP's own validator, so a time such as 12:30:45 or a reason code is left alone) under the same rule. $anywhere: also after
// "/" or a letter (for a field known to hold addresses).
function gp_export_mask_text($s, $anywhere = false) {
	$s = (string)$s;
	$o = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';
	$not4 = $anywhere ? '0-9.' : '0-9.\/A-Za-z';
	$s = preg_replace_callback('/(?<![' . $not4 . '])' . $o . '\.' . $o . '\.' . $o . '\.' . $o . '(?![0-9]|\.[0-9])/', function ($m) { return gp_export_mask_ipv4($m[0]); }, $s);
	if (strpos((string)$s, ':') !== false) {
		$not6 = $anywhere ? '0-9A-Za-z:.' : '0-9A-Za-z:.\/';
		$s = preg_replace_callback('/(?<![' . $not6 . '])[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?![0-9A-Za-z:.])/', function ($m) {
			return (strlen($m[0]) >= 2 && filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) ? gp_export_mask_ipv6($m[0]) : $m[0];
		}, (string)$s);
	}
	return (string)$s;
}

// Every field of a (part of the) document by its kind, as described at the top of this section. $key: the key the value sits under (a
// list's items inherit the list's key, so "ip": ["1.2.3.4", ...] is an address list). Two keys that mask to the same text (two addresses
// of one /24) are both kept: the second gets " (2)", the third " (3)" ...
function gp_export_mask_all($doc, $key = null) {
	if (is_string($key) && in_array($key, gp_export_ua_keys(), true)) { return $doc; }
	if (is_string($doc)) {
		if (is_string($key) && in_array($key, gp_export_addr_keys(), true)) { return gp_export_mask_addr($doc); }
		if (is_string($key) && in_array($key, gp_export_id_keys(), true)) { return gp_export_mask_identity($doc); }
		return gp_export_mask_text($doc);
	}
	if (!is_array($doc)) { return $doc; }
	$out = array();
	foreach ($doc as $k => $v) {
		$mk = $k;
		if (is_string($k)) {
			$mk = gp_export_is_identity($k) ? gp_export_mask_identity($k) : gp_export_mask_text($k);
			for ($n = 2, $base = $mk; array_key_exists($mk, $out); $n++) { $mk = $base . ' (' . $n . ')'; }
		}
		$out[$mk] = gp_export_mask_all($v, is_string($k) ? $k : $key);
	}
	return $out;
}

// The whole document masked. The fields that hold an address or a device id under a general name are masked by place first (the "value"
// of the address and device top lists, the "key" of an override or label line of the audit log); the User-Agent top list is set aside
// and put back untouched; then every field by its kind (gp_export_mask_all).
function gp_export_mask_doc(array $doc) {
	$tl = (isset($doc['reports']['top_lists']) && is_array($doc['reports']['top_lists'])) ? $doc['reports']['top_lists'] : null;
	if ($tl !== null) {
		foreach (array('ips', 'devices') as $list) {
			foreach ((isset($tl[$list]) && is_array($tl[$list]) ? $tl[$list] : array()) as $i => $r) {
				if (is_array($r) && isset($r['value'])) { $doc['reports']['top_lists'][$list][$i]['value'] = $list === 'ips' ? gp_export_mask_addr($r['value']) : gp_export_mask_dev($r['value']); }
			}
		}
	}
	foreach ((isset($doc['changes']) && is_array($doc['changes']) ? $doc['changes'] : array()) as $i => $c) {
		$ev = is_array($c) ? (string)($c['event'] ?? '') : '';
		if (isset($c['key']) && is_string($c['key']) && (strncmp($ev, 'override_', 9) === 0 || strncmp($ev, 'label_', 6) === 0)) { $doc['changes'][$i]['key'] = gp_export_mask_identity($c['key']); }
	}
	$uas = ($tl !== null && array_key_exists('user_agents', $tl)) ? $tl['user_agents'] : null;
	$doc = gp_export_mask_all($doc);
	if ($uas !== null) { $doc['reports']['top_lists']['user_agents'] = $uas; }
	return $doc;
}

// ---------------------------------------------------------------------------------------------------------------- settings

// The configuration file as written (no defaults merged), to tell "config file" from "default".
function gp_export_file_raw() {
	$path = getenv('GV_CONFIG');
	if (!is_string($path) || $path === '' || !is_file($path)) { $path = dirname(__DIR__) . '/guard/config.php'; }
	try { $cfg = is_file($path) ? (require $path) : array(); } catch (\Throwable $e) { $cfg = array(); }
	return is_array($cfg) ? $cfg : array();
}

function gp_export_has_path(array $a, $key) {
	$node = $a;
	foreach (explode('.', (string)$key) as $p) {
		if (!is_array($node) || !array_key_exists($p, $node)) { return false; }
		$node = $node[$p];
	}
	return true;
}

// The groups whose members are settings of their own (enforce.block, limits.window ...). Everything else is one setting.
function gp_export_groups() { return array('enforce', 'signals', 'limits', 'challenge', 'redis', 'strings', 'captcha', 'geo', 'log_sample', 'staff', 'monitor', 'analyzer'); }

// Every setting: its effective value and where it comes from. source: panel (Settings or the Config file page: the overlay
// guard/config.local.json), config_file (guard/config.php sets it), default (the shipped default).
function gp_export_settings_values() {
	$eff = gp_effective_config();
	$overlay = gp_overlay_current();
	$raw = gp_export_file_raw();
	$wl = gp_overlay_whitelist();
	$keys = array();
	foreach (array_keys($wl) as $k) { $keys[$k] = true; }
	foreach ($eff as $top => $v) {
		if (!is_string($top)) { continue; }
		if (in_array($top, gp_export_groups(), true) && is_array($v)) {
			foreach (array_keys($v) as $sub) { if (is_string($sub)) { $keys[$top . '.' . $sub] = true; } }
		} else {
			$keys[$top] = true;
		}
	}
	ksort($keys, SORT_STRING);
	$secret = array_flip(gp_export_secret_keys());
	$out = array();
	foreach (array_keys($keys) as $k) {
		$val = gp_effective_value($eff, $k);
		$row = array('value' => $val, 'source' => array_key_exists($k, $overlay) ? 'panel' : (gp_export_has_path($raw, $k) ? 'config_file' : 'default'),
			'panel_editable' => isset($wl[$k]));
		if (isset($wl[$k])) { $row['type'] = (string)$wl[$k][0]; }
		if (isset($secret[$k])) {
			$row['value'] = GP_EXPORT_REDACTED;
			$row['set'] = is_string($val) && $val !== '' && !in_array($val, array('CHANGE_ME', 'CHANGE_ME_TOO'), true);
		}
		if ($k === 'bot_ranges' && is_array($val)) { $row['value'] = array_map('gp_export_url', $val); }
		$out[$k] = $row;
	}
	return $out;
}

// The access rules, with their hits (snapshot: 24 h, 7 d, last hit) and the rollout numbers of a rule in Test mode.
function gp_export_rules(array $snap) {
	$hits = isset($snap['rules']) && is_array($snap['rules']) ? $snap['rules'] : array();
	$rd = isset($snap['dash']['readiness']['rules']) && is_array($snap['dash']['readiness']['rules']) ? $snap['dash']['readiness']['rules'] : array();
	$st = gp_rules_state();
	$out = array();
	foreach ($st['rules'] as $r) {
		$h = isset($hits[$r['id']]) && is_array($hits[$r['id']]) ? $hits[$r['id']] : array();
		$row = $r;
		foreach (array('created_at', 'updated_at', 'expires_at') as $tk) { $row[$tk] = gp_export_iso($r[$tk] ?? 0); }
		$row['hits'] = array('h24' => (int)($h['h24'] ?? 0), 'd7' => (int)($h['d7'] ?? 0), 'last' => gp_export_iso($h['last'] ?? 0));
		if (isset($rd[$r['id']]) && is_array($rd[$r['id']])) { $row['rollout'] = gp_export_ready_numbers($rd[$r['id']]); }
		$out[] = $row;
	}
	return array('state' => $st['state'], 'count' => count($out), 'rules' => $out);
}

function gp_export_ready_numbers(array $h) {
	return array('hits_24h' => (int)($h['h24'] ?? 0), 'hits_7d' => (int)($h['d7'] ?? 0), 'addresses_7d' => (int)($h['ips'] ?? 0),
		'devices_7d' => (int)($h['devs'] ?? 0), 'valid_token_pct' => (float)($h['tok'] ?? 0));
}

// Whether it is safe to switch a test-mode rule or list on, as the panel's cases judge it (panel/ready.php), with what that rests on.
function gp_export_verdict(array $h, $list_type, $ev) {
	$l = gp_ready_lines($h, $list_type, $ev);
	$out = array('verdict' => $l['code'], 'verdict_text' => $l['label'], 'speaks_for_bot' => $l['bot'], 'speaks_for_people' => $l['people'], 'not_known' => $l['unknown']);
	if (is_array($ev) && $l['code'] !== 'allow') {       // false: not worked out yet (gp_ready_of)
		$out['matched_7d'] = array('requests' => $ev['n'], 'visitors' => $ev['visitors'], 'addresses' => $ev['ips'], 'browser_check' => $ev['check'],
			'visitors_shown_the_check' => $ev['asked'], 'visitors_with_a_passed_check' => $ev['passed'], 'confirmed_customers' => $ev['paid'] ?? 0, 'possible_customers' => $ev['possible'], 'basket_flood_visitors' => $ev['flooders'],
			'highest_score' => $ev['score'], 'requests_scored_30_or_more' => $ev['hi'], 'requests_scored' => $ev['scored']);
		if ($l['warn'] !== '') { $out['warning'] = $l['warn']; }
	}
	return $out;
}

// The IP lists: name, type, mode, status, entry count, hits, last hit; the entries themselves for a list of at most 200.
function gp_export_iplists(array $snap) {
	$st = gp_iplists_state();
	$status = gp_iplists_status();
	$rows = gp_iplists_rows($st['lists'], $status, $snap);
	$out = array();
	foreach ($rows as $r) {
		$count = isset($r['stat']['entries']) ? (int)$r['stat']['entries'] : null;
		$entries = null;
		$path = gp_ipl_source_path($r['id']);
		$size = is_file($path) ? (int)@filesize($path) : 0;
		if ($size === 0) { $count = is_file($path) ? 0 : $count; }
		elseif ($size <= GP_EXPORT_PARSE_BYTES) {
			$raw = @file_get_contents($path);
			list($parsed) = gp_ipl_parse_text($raw === false ? '' : $raw);
			$count = count($parsed);
			if ($count <= GP_EXPORT_LIST_ENTRIES) {
				$entries = array();
				foreach ($parsed as $en) {
					$e = array('entry' => gp_ipl_entry_text($en));
					if (!empty($en['exp'])) { $e['expires'] = gp_export_iso($en['exp']); }
					if (isset($en['c']) && $en['c'] !== '') { $e['comment'] = (string)$en['c']; }
					$entries[] = $e;
				}
			}
		}
		$h = is_array($r['hit']) ? $r['hit'] : array();
		$row = array('id' => $r['id'], 'name' => $r['name'], 'type' => $r['type'], 'mode' => $r['mode'], 'status' => $r['enabled'] ? 'enabled' : 'disabled',
			'note' => $r['note'], 'entry_count' => $count, 'addresses' => isset($r['stat']['addresses']) ? (int)$r['stat']['addresses'] : null,
			'hits' => array('h24' => (int)($h['h24'] ?? 0), 'd7' => (int)($h['d7'] ?? 0), 'last' => gp_export_iso($h['last'] ?? 0)),
			'auto_updated' => gp_feed_owner($r['id']) !== null,
			'created_by' => $r['created_by'], 'created_at' => gp_export_iso($r['created_at']), 'updated_at' => gp_export_iso($r['updated_at']),
			'entries' => $entries);
		if ($entries === null) { $row['entries_note'] = 'more than ' . GP_EXPORT_LIST_ENTRIES . ' entries (or too large to read here): only the count is included'; }
		$out[] = $row;
	}
	return array('state' => $st['state'], 'count' => count($out), 'last_compile' => $status ? array('time' => gp_export_iso($status['time'] ?? 0), 'ok' => !empty($status['ok'])) : null,
		'lists' => $out);
}

// The auto-updated lists (IP lists -> Auto-updated lists): URL, destination, schedule, last run, result, entries, where the entries came from.
function gp_export_feeds() {
	$fs = gp_feeds_state();
	$out = array();
	foreach ($fs['feeds'] as $f) {
		$s = $f['st'];
		$result = $s['last_run'] <= 0 ? 'never run' : ($s['error'] !== '' ? 'failed: ' . gp_feed_error_text($s['error']) : ($s['held'] !== '' ? 'held: ' . $s['held'] : 'ok'));
		$out[] = array('id' => $f['id'], 'name' => $f['name'], 'url' => gp_export_url($f['url']), 'destination' => $f['dest'], 'mode' => $f['mode'],
			'enabled' => $f['enabled'], 'schedule' => $f['schedule'], 'format' => $f['format'], 'note' => $f['note'],
			'last_run' => gp_export_iso($s['last_run']), 'last_ok' => gp_export_iso($s['last_ok']), 'result' => $result, 'fail_streak' => (int)$s['fail_streak'],
			'http_status' => (int)$s['http'], 'entries' => (int)$s['applied'], 'found' => (int)$s['found'], 'ipv6_dropped' => (int)$s['v6'], 'invalid' => (int)$s['invalid'],
			'last_change' => array('added' => (int)$s['added'], 'removed' => (int)$s['removed'], 'unchanged' => (int)$s['unchanged']),
			'source' => $s['src'] !== '' ? $s['src'] : ($s['last_ok'] > 0 ? 'download' : null));
	}
	return array('state' => $fs['state'], 'count' => count($out), 'lists' => $out);
}

// The temporary decisions (Redis): kind, identity, seconds left and when it ends.
function gp_export_decisions($now) {
	$meta = null;
	$redis = gp_redis_up();
	$items = $redis ? gp_overrides_list(GP_EXPORT_DECISIONS, array(), $meta) : array();
	$out = array();
	foreach ($items as $it) {
		$out[] = array('kind' => $it['kind'], 'identity' => (string)$it['identity'], 'seconds_left' => $it['ttl'],
			'expires' => $it['ttl'] !== null ? gp_export_iso($now + (int)$it['ttl']) : null);
	}
	return array('redis_reachable' => $redis, 'count' => count($out), 'capped' => is_array($meta) && !empty($meta['capped']), 'decisions' => $out);
}

function gp_export_settings(array $snap, $now) {
	$values = gp_export_settings_values();
	$pick = function ($k) use ($values) { return isset($values[$k]) ? $values[$k] : array('value' => null, 'source' => 'default'); };
	return array(
		'values' => $values,
		'rules' => gp_export_rules($snap),
		'ip_lists' => gp_export_iplists($snap),
		'auto_updated_lists' => gp_export_feeds(),
		'temporary_decisions' => gp_export_decisions($now),
		'never_check' => array('exempt_paths' => $pick('exempt_paths'), 'exempt_params' => $pick('exempt_params'), 'exempt_params_paths' => $pick('exempt_params_paths')),
		'known_bots' => $pick('known_bots'),
		'preview_bots' => $pick('preview_bots'),
		'bot_suffixes' => $pick('bot_suffixes'),
		'bot_asns' => $pick('bot_asns'),
		'bot_ranges' => $pick('bot_ranges'),
		'purchase_routes' => $pick('analyzer.purchase_routes'),
		'main_country' => $pick('analyzer.main_country'),
	);
}

// ---------------------------------------------------------------------------------------------------------------- reports

// One hourly bucket in words.
function gp_export_bucket(array $b, $lastweek = null) {
	$sp = gp_dash_bucket_split($b);
	$o = array('hour' => gp_export_iso($b['t'] ?? 0), 'requests' => (int)($b['n'] ?? 0), 'people' => $sp[0], 'unverified' => $sp[1], 'bots_let_through' => $sp[2],
		'bots_stopped' => $sp[3], 'allowed' => (int)($b['a'] ?? 0), 'challenged' => (int)($b['c'] ?? 0), 'captcha' => (int)($b['p'] ?? 0), 'blocked' => (int)($b['b'] ?? 0),
		'rate_limited' => (int)($b['r'] ?? 0), 'would_act' => (int)($b['m'] ?? 0), 'addresses' => (int)($b['ips'] ?? 0));
	if ($lastweek !== null) { $o['requests_same_hour_last_week'] = (int)$lastweek; }
	return $o;
}

// The totals of a series of hourly buckets.
function gp_export_totals(array $buckets, $window) {
	$t = array('window' => $window, 'requests' => 0, 'people' => 0, 'unverified' => 0, 'bots' => 0, 'bots_stopped' => 0, 'bots_let_through' => 0,
		'allowed' => 0, 'challenged' => 0, 'captcha' => 0, 'blocked' => 0, 'rate_limited' => 0, 'would_act' => 0);
	foreach ($buckets as $b) {
		if (!is_array($b)) { continue; }
		$sp = gp_dash_bucket_split($b);
		$t['requests'] += (int)($b['n'] ?? 0);
		$t['people'] += $sp[0]; $t['unverified'] += $sp[1]; $t['bots_let_through'] += $sp[2]; $t['bots_stopped'] += $sp[3];
		foreach (array('a' => 'allowed', 'c' => 'challenged', 'p' => 'captcha', 'b' => 'blocked', 'r' => 'rate_limited', 'm' => 'would_act') as $k => $name) { $t[$name] += (int)($b[$k] ?? 0); }
	}
	$t['bots'] = $t['bots_stopped'] + $t['bots_let_through'];
	$t['bot_share_pct'] = $t['requests'] > 0 ? round(100.0 * $t['bots'] / $t['requests'], 1) : 0.0;
	$t['unverified_share_pct'] = $t['requests'] > 0 ? round(100.0 * $t['unverified'] / $t['requests'], 1) : 0.0;
	return $t;
}

// A top-list entry ([key, requests, a, c, b, r, m, bots, unverified, bots stopped]) in words.
function gp_export_top_row($kind, array $r, $total, array $asn_names, array $asn_kinds) {
	$n = (int)($r[1] ?? 0);
	$split = gp_dash_net_split($r);
	$o = array('value' => (string)($r[0] ?? ''), 'requests' => $n, 'share_pct' => $total > 0 ? round(100.0 * $n / $total, 1) : null,
		'allowed' => (int)($r[2] ?? 0), 'challenged' => (int)($r[3] ?? 0), 'blocked' => (int)($r[4] ?? 0), 'rate_limited' => (int)($r[5] ?? 0), 'would_act' => (int)($r[6] ?? 0),
		'people' => $split[0], 'unverified' => $split[1], 'bots_stopped' => $split[2], 'bots_let_through' => $split[3]);
	if ($kind === 'devices') { $o['value_kind'] = 'device id'; }
	if ($kind === 'asns') {
		$ai = gp_asn_info((int)$o['value'], $asn_names, $asn_kinds);
		$o['value'] = 'AS' . (int)$o['value'];
		$o['name'] = $ai[0];
		$o['kind'] = $ai[1] !== '' ? $ai[1] : null;
	}
	return $o;
}

function gp_export_reports(array $snap, $window, $now, array $cfg, array $rules, array $lists) {
	$has = $snap !== array();
	$dash = gp_dash_block($snap);
	$dash = is_array($dash) ? $dash : array();
	$kpi = isset($snap['kpi']) && is_array($snap['kpi']) ? $snap['kpi'] : array();
	$kw = gp_export_window_label((int)($kpi['window_h'] ?? 24));                  // the window of the analyzer's own numbers (analyzer.snapshot_days)
	$generated = (float)($snap['generated_at'] ?? 0);
	$hours = isset($dash['hours']) && is_array($dash['hours']) ? $dash['hours'] : array();
	$days7 = isset($dash['days7']) && is_array($dash['days7']) ? $dash['days7'] : array();
	$lastweek = isset($dash['lastweek']) && is_array($dash['lastweek']) ? $dash['lastweek'] : array();
	$asn_names = gp_asn_names();
	$asn_kinds = gp_asn_kinds();
	$out = array();
	$out['snapshot'] = array('available' => $has, 'generated_at' => gp_export_iso($generated), 'age_seconds' => $generated > 0 ? max(0, $now - (int)$generated) : null,
		'stale' => $generated > 0 && ($now - $generated) > 3600, 'dashboard_block' => $dash !== array(),
		'note' => 'Every number below comes from the analyzer snapshot (the Overview page\'s own source). Each section names its own window: the snapshot has 7 days only for the per-hour series, the totals computed from it and the rule / list hits; the other reports always cover the analyzer window (normally 24 h).');
	// Totals and the per-hour series of the chosen window.
	if ($window === '7d') {
		$series = array();
		foreach ($days7 as $b) { if (is_array($b)) { $series[] = gp_export_bucket($b); } }
		$out['totals'] = gp_export_totals($days7, '7d');
		$out['per_hour'] = array('window' => '7d', 'hours' => $series);
	} else {
		$series = array();
		$lw = count($lastweek) === count($hours) && $lastweek;
		foreach ($hours as $i => $b) { if (is_array($b)) { $series[] = gp_export_bucket($b, $lw ? ($lastweek[$i] ?? null) : null); } }
		$out['totals'] = gp_export_totals($hours, '24h');
		$out['per_hour'] = array('window' => '24h', 'hours' => $series);
	}
	// The headline: the summary sentence, the four cards and the KPI tiles of the Overview page.
	$ov = gp_dash_overview($snap);
	$pm = gp_protection_mode($cfg, $rules, $lists, 'gp_temp_stops_active', $now);
	$chk = gp_dash_check_state($cfg, $pm);
	$cur = isset($kpi['cur']) && is_array($kpi['cur']) ? $kpi['cur'] : array();
	$prev = isset($kpi['prev']) && is_array($kpi['prev']) ? $kpi['prev'] : array();
	$sum = gp_dash_summary($ov, null);
	$tiles = array();
	foreach (array('requests', 'allowed', 'challenged', 'blocked', 'limited', 'would_act') as $k) {
		$tiles[$k] = array('value' => isset($cur[$k]) ? $cur[$k] : null, 'previous' => isset($prev[$k]) ? $prev[$k] : null, 'change' => gp_kpi_change($cur[$k] ?? null, $prev[$k] ?? null));
	}
	$solve = gp_dash_solve_rate($dash);
	$out['headline'] = array('window' => '24h', 'summary' => $sum[0],
		'protection' => array('mode' => $pm['mode'], 'forced_monitor' => !empty($pm['forced']), 'enforce_switches_on' => $pm['toggles'], 'enforced_rules' => $pm['enforced_rules'],
			'challenge_share_pct' => $pm['share'], 'observe_tokens' => !empty($pm['observe']), 'browser_checks' => $chk[0], 'paused' => gp_killswitch_on()),
		'cards' => array('all_requests' => $ov['has'] ? $ov['requests'] : null, 'previous_requests' => $ov['prev_requests'], 'bots' => $ov['bots'], 'bot_share_pct' => round(100 * $ov['bot_share'], 1),
			'would_be_stopped' => $ov['would'], 'unverified' => $ov['unverified'], 'unverified_share_pct' => round(100 * $ov['unverified_share'], 1),
			'stopped' => $ov['stopped'], 'blocked' => $ov['blocked'], 'rate_limited' => $ov['limited'], 'failed_checks' => $ov['failed']),
		'kpi_window' => $kw, 'kpi' => $tiles, 'kpi_current' => $cur, 'kpi_previous' => $prev,
		'check_solve_rate_pct' => $solve === null ? null : round($solve, 1),
		'traffic' => array('window' => $kw) + (isset($snap['traffic']) && is_array($snap['traffic']) ? $snap['traffic'] : array()),
		'decisions' => array('window' => $kw) + (isset($snap['decisions']) && is_array($snap['decisions']) ? $snap['decisions'] : array()));
	// Biggest bots.
	$fams = array();
	foreach ((isset($dash['families']) && is_array($dash['families'])) ? $dash['families'] : array() as $f) {
		if (!is_array($f) || count($f) < 8) { continue; }
		$fst = gp_dash_family_status($f);
		$fa = (int)$f[6];
		$fams[] = array('bot' => (string)$f[0], 'requests' => (int)$f[1], 'allowed' => (int)$f[2], 'stopped' => (int)$f[3], 'would_be_stopped' => (int)$f[4], 'addresses' => (int)$f[5],
			'top_asn' => $fa > 0 ? 'AS' . $fa : null, 'top_asn_name' => $fa > 0 ? gp_asn_info($fa, $asn_names, $asn_kinds)[0] : null, 'status' => $fst[0]);
	}
	$out['biggest_bots'] = array('window' => '24h', 'bots' => $fams);
	// Where requests come from: per network, the people / unverified / bots split.
	$nets = array();
	foreach ((isset($dash['top']['asns']) && is_array($dash['top']['asns'])) ? $dash['top']['asns'] : array() as $ar) {
		if (!is_array($ar)) { continue; }
		$an = (int)($ar[0] ?? 0);
		$ai = gp_asn_info($an, $asn_names, $asn_kinds);
		list($pp, $pu, $ps, $pl) = gp_dash_net_split($ar);
		$nets[] = array('asn' => 'AS' . $an, 'name' => $ai[0], 'kind' => $ai[1] !== '' ? $ai[1] : null, 'requests' => (int)($ar[1] ?? 0),
			'people' => $pp, 'unverified' => $pu, 'bots_stopped' => $ps, 'bots_let_through' => $pl);
	}
	$out['where_requests_come_from'] = array('window' => '24h', 'networks' => $nets);
	// The browser check and CAPTCHA funnel (visitors, not requests).
	$fn = isset($dash['funnel']) && is_array($dash['funnel']) ? $dash['funnel'] : array();
	$funnel = array('window' => '24h', 'unit' => 'visitors (a device, or an IP address without one)', 'challenge_share_pct' => $pm['share']);
	foreach (array('js' => 'browser_check', 'captcha' => 'captcha') as $lv => $name) {
		$f = isset($fn[$lv]) && is_array($fn[$lv]) ? $fn[$lv] : array();
		$served = (int)($f['served'] ?? 0);
		$funnel[$name] = array('served' => $served, 'solved' => (int)($f['solved'] ?? 0), 'passed' => (int)($f['passed'] ?? 0), 'failed' => (int)($f['failed'] ?? 0),
			'solve_rate_pct' => $served > 0 ? round(100.0 * (int)($f['solved'] ?? 0) / $served, 1) : null);
		if (array_key_exists('median_s', $f)) { $funnel[$name]['median_solve_seconds'] = $f['median_s']; }
		foreach (array('wrong' => 'wrong_answer', 'auto' => 'rejected_as_automated') as $k => $n) { if (array_key_exists($k, $f)) { $funnel[$name][$n] = (int)$f[$k]; } }
	}
	$out['funnel'] = $funnel;
	// The top lists.
	$total = (int)($cur['requests'] ?? 0);
	$top = array('window' => '24h');
	foreach (array('ips', 'devices', 'uas' => 'user_agents', 'paths', 'countries', 'asns') as $k => $name) {
		if (is_int($k)) { $k = $name; }
		$rows = array();
		foreach ((isset($dash['top'][$k]) && is_array($dash['top'][$k])) ? $dash['top'][$k] : array() as $r) {
			if (!is_array($r)) { continue; }
			$row = gp_export_top_row($k, $r, $total, $asn_names, $asn_kinds);
			if ($k === 'devices') { $row['value'] = (string)$row['value']; }
			$rows[] = $row;
		}
		$top[$name] = $rows;
	}
	$out['top_lists'] = $top;
	$idn = isset($snap['identify']) && is_array($snap['identify']) && !empty($snap['identify']['ip']) ? $snap['identify'] : null;
	$out['busiest_address'] = $idn === null ? null : array('window' => '24h', 'address' => (string)$idn['ip'], 'requests' => (int)($idn['n'] ?? 0),
		'country' => (string)($idn['cc'] ?? ''), 'asn' => !empty($idn['asn']) ? 'AS' . (int)$idn['asn'] : null,
		'first_seen' => gp_export_iso($idn['first'] ?? 0), 'last_seen' => gp_export_iso($idn['last'] ?? 0),
		'user_agents' => array_map(function ($u) { return array('user_agent' => (string)($u[0] ?? ''), 'requests' => (int)($u[1] ?? 0)); }, array_values(array_filter((array)($idn['uas'] ?? array()), 'is_array'))),
		'paths' => array_map(function ($u) { return array('path' => (string)($u[0] ?? ''), 'requests' => (int)($u[1] ?? 0)); }, array_values(array_filter((array)($idn['paths'] ?? array()), 'is_array'))));
	// Most frequent score reasons.
	$reasons = array();
	foreach ((isset($snap['reasons']) && is_array($snap['reasons'])) ? $snap['reasons'] : array() as $code => $n) {
		$reasons[] = array('code' => (string)$code, 'name' => gp_reason_label((string)$code), 'requests' => (int)$n);
	}
	$out['score_reasons'] = array('window' => $kw, 'reasons' => $reasons);
	// Rules by hits: the analyzer window's list, and every rule with its 24 h and 7 d hits.
	$names = array();
	foreach ($rules as $r) { $names[$r['id']] = $r['name']; }
	$rbh = array();
	foreach ((isset($snap['top']['rules']) && is_array($snap['top']['rules'])) ? $snap['top']['rules'] : array() as $r) {
		if (!is_array($r)) { continue; }
		$rbh[] = array('rule_id' => (string)($r[0] ?? ''), 'name' => $names[(string)($r[0] ?? '')] ?? null, 'hits' => (int)($r[1] ?? 0));
	}
	$hw = $window === '7d' ? 'd7' : 'h24';
	$rh = array();
	foreach ($rules as $r) {
		$h = isset($snap['rules'][$r['id']]) && is_array($snap['rules'][$r['id']]) ? $snap['rules'][$r['id']] : array();
		$rh[] = array('rule_id' => $r['id'], 'name' => $r['name'], 'mode' => $r['mode'], 'action' => $r['action'], 'enabled' => !empty($r['enabled']),
			'hits' => (int)($h[$hw] ?? 0), 'hits_24h' => (int)($h['h24'] ?? 0), 'hits_7d' => (int)($h['d7'] ?? 0), 'last_hit' => gp_export_iso($h['last'] ?? 0));
	}
	usort($rh, function ($a, $b) { return $b['hits'] <=> $a['hits']; });
	$out['rules_by_hits'] = array('window' => $kw, 'rules' => $rbh, 'all_rules' => array('window' => $window, 'rules' => $rh));
	// Ready to switch on: the rules and IP lists in Test mode, with what says whether enforcing them is safe.
	$rd = isset($dash['readiness']) && is_array($dash['readiness']) ? $dash['readiness'] : array('rules' => array(), 'lists' => array());
	$ready = array();
	$ev_all = gp_ready_evidence(gp_lx_state());
	$ev_at = is_array($ev_all) && !empty($ev_all['@at']) ? gp_export_iso((int)$ev_all['@at']) : null;   // counted by the background job
	foreach ($rules as $r) {
		if (empty($r['enabled']) || ($r['mode'] ?? '') !== 'monitor') { continue; }
		$h = isset($rd['rules'][$r['id']]) && is_array($rd['rules'][$r['id']]) ? $rd['rules'][$r['id']] : array();
		$ready[] = array('kind' => 'rule', 'id' => $r['id'], 'name' => $r['name'] !== '' ? $r['name'] : $r['id']) + gp_export_ready_numbers($h) + gp_export_verdict($h, '', gp_ready_of($ev_all, 'rules', $r));
	}
	foreach ($lists as $l) {
		if (empty($l['enabled']) || ($l['mode'] ?? '') !== 'monitor') { continue; }
		$h = isset($rd['lists'][$l['type'] . ':' . $l['id']]) && is_array($rd['lists'][$l['type'] . ':' . $l['id']]) ? $rd['lists'][$l['type'] . ':' . $l['id']] : array();
		$ready[] = array('kind' => $l['type'] . ' list', 'id' => $l['id'], 'name' => $l['name'] !== '' ? $l['name'] : $l['id']) + gp_export_ready_numbers($h) + gp_export_verdict($h, $l['type'], gp_ready_of($ev_all, 'lists', $l));
	}
	usort($ready, function ($a, $b) { return $b['hits_7d'] <=> $a['hits_7d']; });
	$out['ready_to_switch_on'] = array('window' => '7d', 'items' => $ready, 'who_matched_worked_out_at' => $ev_at);
	// Score distribution, response classes, signal coverage, the holdout.
	$out['score_distribution'] = array('window' => $kw, 'score' => isset($snap['sc_hist']) && is_array($snap['sc_hist']) ? $snap['sc_hist'] : array(),
		'effective_score' => isset($snap['esc_hist']) && is_array($snap['esc_hist']) ? $snap['esc_hist'] : array());
	$out['response_status'] = array('window' => $kw) + (isset($snap['status']) && is_array($snap['status']) ? $snap['status'] : array());
	$cov = array();
	foreach (gp_dash_coverage_rows(isset($snap['coverage']) && is_array($snap['coverage']) ? $snap['coverage'] : array(), $cfg) as $cv) {
		$cov[$cv[0]] = array('pct' => round((float)$cv[1], 1), 'signal_on' => !$cv[2]);
	}
	$out['signal_coverage'] = array('window' => $kw, 'signals' => $cov, 'outcome_pct' => isset($snap['coverage']['outcome']) ? round((float)$snap['coverage']['outcome'], 1) : null);
	$out['holdout'] = array('window' => $kw) + (isset($snap['holdout']) && is_array($snap['holdout']) ? $snap['holdout'] : array());
	$bv = isset($snap['bot_verify']) && is_array($snap['bot_verify']) ? $snap['bot_verify'] : array();
	$out['unverified_addresses'] = array('window' => 'last bot verification run', 'count' => (int)($bv['unknown'] ?? 0),
		'verified' => (int)($bv['verified'] ?? 0), 'flagged' => (int)($bv['flagged'] ?? 0), 'skipped' => (int)($bv['skipped'] ?? 0), 'candidates' => (int)($bv['candidates'] ?? 0),
		'note' => 'IP addresses that claimed to be a known bot and could not be verified (a temporary DNS error or a missing suffix list); checked again on the next run.');
	$mon = isset($snap['monitor']) && is_array($snap['monitor']) ? $snap['monitor'] : null;
	$out['monitoring_exclusions'] = $mon === null ? null : array('window' => gp_export_window_label((int)($mon['window_h'] ?? 24)), 'hidden_requests' => (int)($mon['hidden'] ?? 0),
		'by_category' => isset($mon['by']) && is_array($mon['by']) ? $mon['by'] : array(), 'categories_hidden' => isset($mon['select']) && is_array($mon['select']) ? $mon['select'] : array());
	if (!empty($snap['traffic']['degraded'])) { $out['degraded_requests'] = array('window' => $kw, 'count' => (int)$snap['traffic']['degraded']); }
	return $out;
}

// ---------------------------------------------------------------------------------------------------------------- models

function gp_export_model(?array $m = null, $kind = '') {
	if ($m === null || empty($m['exists'])) { return array('exists' => false); }
	$o = array('exists' => true, 'loadable' => !empty($m['loadable']), 'stale' => !empty($m['stale']), 'trained_at' => gp_export_iso($m['mtime'] ?? 0),
		'feature_count' => (int)($m['feature_count'] ?? 0), 'error' => (string)($m['error'] ?? ''));
	if ($kind === 'clf') {
		$o['eligible'] = !empty($m['eligible']);
		$o['not_eligible'] = isset($m['not_eligible']) && is_array($m['not_eligible']) ? array_values(array_map('strval', $m['not_eligible'])) : array();
	}
	$gates = array();
	foreach ((isset($m['gates']) && is_array($m['gates'])) ? $m['gates'] : array() as $g) {
		if (!is_array($g)) { continue; }
		$name = (string)($g['name'] ?? '');
		$label = gp_t('mdl_gate_' . $name);
		// result: ok, fail, or not_enough_data (2026.12.19: a gate that cannot be measured on this data, which is not eligible either).
		$gates[] = array('gate' => $name, 'label' => $label === 'mdl_gate_' . $name ? $name : $label, 'measured' => is_scalar($g['value'] ?? null) ? $g['value'] : null,
			'needed' => is_scalar($g['need'] ?? null) ? $g['need'] : null, 'result' => array('ok' => 'ok', 'fail' => 'fail', 'no_data' => 'not_enough_data')[gp_clf_gate_state($g)],
			'detail' => is_scalar($g['detail'] ?? null) ? (string)$g['detail'] : '');
	}
	$o['gates'] = $gates;
	$o['metrics'] = isset($m['metrics']) && is_array($m['metrics']) ? $m['metrics'] : null;
	return $o;
}

function gp_export_models(array $snap, array $jobs, array $cron, $now) {
	$ms = isset($snap['models']) && is_array($snap['models']) ? $snap['models'] : array();
	$l = gp_clf_labels($snap);
	$labels = null;
	if ($l !== null) {
		$labels = array('bot_sessions' => $l['positives'], 'needed' => $l['needed'], 'human_sessions' => $l['humans'], 'identities_known' => $l['has_ids'],
			'bot' => array(), 'human' => array(), 'purchase_routes' => $l['purchase_routes']);
		foreach (array('honeypot', 'refuted_claim', 'ground_truth') as $k) { $labels['bot'][$k] = array('identities' => $l['sources_ids'][$k], 'sessions' => $l['sources'][$k]); }
		$labels['bot']['total'] = array('identities' => $l['positive_ids'], 'sessions' => $l['positives']);
		foreach (array('human' => 'browser_check_solved', 'purchased' => 'purchased', 'ground_truth' => 'ground_truth') as $k => $name) {
			$labels['human'][$name] = array('identities' => $l['human_sources_ids'][$k], 'sessions' => $l['human_sources'][$k]);
		}
		$labels['human']['total'] = array('identities' => $l['human_ids'], 'sessions' => $l['humans']);
	}
	$out = array('labels' => $labels);
	foreach (array('ml', 'clf') as $kind) {
		$m = isset($ms[$kind]) && is_array($ms[$kind]) ? $ms[$kind] : array();
		$out[$kind] = array('live' => gp_export_model(isset($m['live']) && is_array($m['live']) ? $m['live'] : null, $kind),
			'candidate' => gp_export_model(isset($m['candidate']) && is_array($m['candidate']) ? $m['candidate'] : null, $kind));
	}
	$out['ml']['note'] = 'The anomaly model has no promotion gates; only the bot classifier (clf) has.';
	$cn = gp_clf_next_training($jobs, $cron, $now);
	$out['clf']['next_training'] = array('kind' => $cn[0], 'at' => $cn[1] !== null ? gp_export_iso($cn[1]) : null, 'schedule' => (string)($cn[2] ?? ''));
	$out['clf']['promotion'] = (function ($g) { return array('ok' => $g['ok'], 'reason' => $g['reason'], 'replay_at' => $g['replay_at']); })(gp_clf_promotion(gp_model_status()));
	return $out;
}

// ---------------------------------------------------------------------------------------------------------------- system

function gp_export_system(array $hin, $now, $role) {
	$jobs = array();
	foreach ($hin['jobs'] as $jn => $h) {
		$jobs[$jn] = array('label' => (string)$h['label'], 'required' => !empty($h['required']), 'state' => gp_dash_job_state($jn, $h, $hin['cron']),
			'interval_seconds' => (int)$h['interval'], 'last_success' => gp_export_iso($h['last_success']), 'last_failure' => gp_export_iso($h['last_failure']),
			'last_start' => gp_export_iso($h['last_start']), 'next_expected' => gp_export_iso($h['next_expected']), 'runs' => (int)$h['runs'], 'failures' => (int)$h['failures'],
			'duration_seconds' => (int)$h['duration'], 'last_error' => (string)$h['first_line'], 'warnings' => $h['warnings'], 'notes' => $h['notes'], 'result' => $h['result']);
	}
	$q = $hin['queue'];
	$gh = gp_guard_health();
	$ri = gp_redis_info();
	$geo = gp_geo_status($now);
	$gi = function ($g) { return $g ? array('valid' => !empty($g['valid']), 'age_days' => isset($g['age_days']) ? (int)$g['age_days'] : null, 'built' => gp_export_iso($g['built'] ?? 0)) : null; };
	$st = $hin['storage'];
	$p = $hin['perms'];
	$alerts = array();
	foreach (gp_dash_attention(gp_health_alerts($hin), $role) as $at) {
		$alerts[] = array('id' => (string)$at[0]['id'], 'level' => (string)$at[0]['level'], 'text' => (string)$at[1]);
	}
	$ef = $hin['feeds'];
	return array(
		'jobs' => $jobs,
		'queue' => array('redis' => !empty($q['redis']), 'length' => (int)$q['length'], 'oldest_age_seconds' => $q['oldest_age'], 'stuck' => !empty($q['stuck'])),
		'crontab_check' => array('mode' => (string)($hin['cron']['mode'] ?? 'none'), 'age_seconds' => $hin['cron']['age'] ?? null),
		'redis' => array('reachable' => (bool)$hin['redis_up'], 'endpoint' => $ri['endpoint'], 'db' => $ri['db'], 'prefix' => $ri['prefix'], 'auth' => $ri['auth'] ? 'on' : 'off',
			'circuit_breaker_open' => !empty($gh['breaker']), 'noeviction' => $hin['noeviction']),
		'guard' => array('last_error' => $gh['last_error'] !== '' ? $gh['last_error'] : null, 'errors_last_hour' => $hin['guard_errors'],
			'degraded_15min' => array('requests' => (int)($hin['degraded'][0] ?? 0), 'degraded' => (int)($hin['degraded'][1] ?? 0)), 'paused' => gp_killswitch_on()),
		'log_storage' => array('dir' => $st['dir'], 'total_bytes' => (int)$st['total'], 'today_bytes' => (int)$st['today'], 'live_files' => (int)$st['live_files'], 'archives' => (int)$st['archives'],
			'oldest_day' => $st['oldest'] !== '' ? $st['oldest'] : null, 'retention_days' => (int)$st['retention_days'], 'max_mb' => (int)$st['max_mb'], 'min_free_mb' => (int)$st['min_free_mb'],
			'free_bytes' => $st['free'], 'disk_bytes' => $st['disk'], 'avg_day_bytes' => (int)$st['avg_day'], 'projected_bytes' => (int)$st['projected'],
			'analyzer_store_bytes' => (int)$st['store'], 'waiting_days' => (int)$st['waiting_days'], 'waiting_bytes' => (int)$st['waiting_bytes'],
			'last_rotate' => is_array($st['rotate']) ? gp_export_iso($st['rotate']['ts'] ?? 0) : null, 'warnings' => $st['warnings'], 'pipeline' => gp_pipeline_status($now)['verdict'] ?? null),
		'geoip' => array('country' => $gi($geo['country']), 'asn' => $gi($geo['asn']), 'stale' => !empty($geo['stale']), 'uncompiled_sources' => (int)($geo['uncompiled'] ?? 0),
			'last_compile' => is_array($geo['compile']) ? array('time' => gp_export_iso($geo['compile']['time']), 'ok' => $geo['compile']['ok']) : null,
			'warnings' => $hin['geo_warn']),
		'auto_updated_lists' => array('scheduled' => (int)($ef['scheduled'] ?? 0), 'failing' => array_values((array)($ef['failing'] ?? array())), 'held' => array_values((array)($ef['held'] ?? array()))),
		'permissions' => is_array($p) ? array('scanned_at' => gp_export_iso($p['time'] ?? 0), 'root' => (string)($p['root'] ?? ''), 'entries_scanned' => (int)($p['scanned'] ?? 0),
			'truncated' => !empty($p['truncated']), 'unreadable' => (array)($p['unreadable'] ?? array()), 'group_or_world_writable_dirs' => (int)($p['writable_dirs'] ?? 0),
			'group_or_world_writable_files' => (int)($p['writable_files'] ?? 0), 'writable_sample' => (array)($p['writable_sample'] ?? array()),
			'cron_scripts_not_executable' => (array)($p['cron_not_exec'] ?? array()), 'secret_files_world_readable' => (array)($p['secret_readable'] ?? array()),
			'ok' => !gp_perm_has_issues($p) && empty($p['unreadable'])) : null,
		'php' => array('version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'captcha_gd' => (bool)$hin['captcha_gd']),
		'alerts' => $alerts,
	);
}

// ---------------------------------------------------------------------------------------------------------------- changes

function gp_export_changes() {
	$out = array();
	foreach (gp_audit_read(GP_EXPORT_CHANGES) as $row) {
		$e = array('time' => gp_export_iso($row['ts'] ?? 0));
		foreach ($row as $k => $v) { if ($k !== 'ts') { $e[$k] = $v; } }
		$out[] = $e;
	}
	return $out;
}

// ---------------------------------------------------------------------------------------------------------------- the document

// The whole export as a PHP array. $opt: window ('24h' | '7d'), masked (bool), now, actor, role. Scrubbed (always) and masked (when asked).
function gp_export_build(array $opt = array()) {
	$now = isset($opt['now']) ? (int)$opt['now'] : time();
	$window = (isset($opt['window']) && in_array($opt['window'], gp_export_windows(), true)) ? $opt['window'] : '24h';
	$masked = !array_key_exists('masked', $opt) || !empty($opt['masked']);
	$role = isset($opt['role']) ? (string)$opt['role'] : 'admin';
	$hin = gp_health_inputs($now);
	$snap = is_array($hin['snapshot']) ? $hin['snapshot'] : array();
	$cfg = gp_cfg();
	$rules = gp_rules_state()['rules'];
	$lists = gp_iplists_state()['lists'];
	$doc = array(
		'meta' => array(
			'export_format_version' => GP_EXPORT_FORMAT,
			'bot_guard_version' => function_exists('gp_upd_version') ? gp_upd_version() : '',
			'generated_at' => date('c', $now),
			'panel_time_zone' => array('name' => date_default_timezone_get(), 'offset' => date('P', $now), 'abbreviation' => date('T', $now)),
			'window' => $window,
			'masked' => $masked,
			'exported_by' => isset($opt['actor']) ? (string)$opt['actor'] : '',
			'about' => array(
				'This file is a snapshot of one Bot Guard install at generated_at; nothing in it updates.',
				'Secrets are never included: the token secret, the holdout salt, the Redis password, the operator test key, the staff bypass key, passwords and their hashes, session ids, cookie values and API keys are replaced by "[redacted]".',
				$masked ? 'IP addresses and device ids are masked: IPv4 keeps three octets (a.b.c.x), IPv6 three groups (a:b:c::x), a device id its first 6 characters. A field that holds an IP address or a device id is masked as a whole; in free text an IP address is masked unless it follows "/" or a letter. User-Agent strings, AS numbers and countries are not masked.'
					: 'IP addresses and device ids are NOT masked in this file.',
				'settings: every setting with its effective value and its source (default, config_file = guard/config.php, panel = Settings / Config file), the rules, IP lists, feeds, temporary overrides and the bypass list.',
				'reports: the Overview page numbers from the analyzer snapshot; each section has its own "window" field (the snapshot keeps 7 days only for the per-hour series, the totals and the rule / list hits).',
				'models: the classifier labels and the live and candidate models with every promotion gate. system: background jobs, Redis, the guard, log storage, GeoIP, the permission scan and the open alerts. changes: the newest ' . GP_EXPORT_CHANGES . ' audit log entries.',
			),
		),
		'settings' => gp_export_settings($snap, $now),
		'reports' => gp_export_reports($snap, $window, $now, $cfg, $rules, $lists),
		'models' => gp_export_models($snap, $hin['jobs'], $hin['cron'], $now),
		'system' => gp_export_system($hin, $now, $role),
		'changes' => gp_export_changes(),
	);
	$doc = gp_export_scrub($doc, gp_export_needles(gp_export_secret_values()));
	if ($masked) { $doc = gp_export_mask_doc($doc); }
	return $doc;
}

// The document as the file's text: UTF-8 JSON, pretty-printed. A byte that is not UTF-8 (a log value) becomes U+FFFD. A percentage that
// happens to be whole stays a number with a fraction (75.0), so one field has one type in every file.
function gp_export_json(array $doc) {
	$json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
		| JSON_PRESERVE_ZERO_FRACTION);
	return is_string($json) ? $json . "\n" : "{}\n";
}

// The audit log line of one export (written after the file was built, before it is sent).
function gp_export_audit($actor, $ip, $window, $masked, $file) {
	gp_audit_append(array('event' => 'export_downloaded', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => 'Export downloaded', 'old' => null,
		'new' => array('window' => (string)$window, 'masked' => $masked ? 'yes' : 'no', 'file' => (string)$file)));
}

// The POST handler: build, record, send. Ends the request.
function gp_export_send(array $post, $actor, $ip, $role) {
	@set_time_limit(60);
	$window = (isset($post['window']) && is_string($post['window']) && in_array($post['window'], gp_export_windows(), true)) ? $post['window'] : '24h';
	// The box is ON unless the form says it is off: a POST without the field (a script, an old form) is masked.
	$masked = !(isset($post['mask']) && is_string($post['mask']) && $post['mask'] === '0');
	$now = time();
	$json = gp_export_json(gp_export_build(array('window' => $window, 'masked' => $masked, 'now' => $now, 'actor' => $actor, 'role' => $role)));
	$file = gp_export_filename($now);
	gp_export_audit($actor, $ip, $window, $masked, $file);
	if (!headers_sent()) {
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $file . '"');
		header('Content-Length: ' . strlen($json));
		gp_hardening_headers();
	}
	echo $json;
	exit;
}
