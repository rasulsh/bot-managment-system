<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// Several CAPTCHA types at the same time (2026.12.39). Loaded only while more than one type is usable or an outside service is the
// default (gv_ct_wanted): with only the present setting in use this file is never read, and every response, cookie and Redis command is
// as before.
//
//   Types       classic, shapes, text (built in) and arcaptcha, turnstile, recaptcha (outside services). captcha.on_<type> switches one
//               on; the default is captcha.mode + captcha.type, or captcha.default when that names an outside service.
//   Which one   a temporary override that names a type, else the access rule's "CAPTCHA type", else the default.
//   The pass    a second signed cookie, <cookie_name>p, lists every type this browser solved, each with its own time and page budget. It
//               is bound to the device id of the token cookie, the User-Agent and the network, like a strong-mode pass. A rule that
//               names a type is satisfied by that type only. The token cookie keeps its old shapes, so an older release reads it as
//               always and never looks at the second cookie.
//   Outside     the answer is checked on this server: our signed nonce, its binding, the proof of work, ONE Redis round trip (single
//   services    use of the nonce and of the answer, counters, limits), a free slot, and only then the call (3 s at most).
//   Fallback    a service that does not work, or a browser that says it cannot load it, gets the strong built-in puzzle. That solve is
//               stored as "fallback for <type>, by <puzzle>" and satisfies the rule that asked for the type, so nobody goes round in circles.
//               A rule can name the puzzle (captcha_else = shapes | text: only that one counts) or say later ("try again later", no puzzle).
//   Claims      what a browser can bring about alone ("it does not load") is worth ONE short pass: the claim gives this browser a signed
//               ticket (<cookie_name>f), the puzzle is shown to its holder only, and a solve uses it up. The passes given that way are
//               counted per address and per device; over captcha.fallback_max an hour the answer is "try again later".

define('GV_CT_EXT_TIME', 600);                   // seconds a service page may stay open before its nonce is too old
define('GV_CT_CALL_MS', 3000);                   // the longest a verification call may take
define('GV_CT_ANSWER_MAX', 8192);                // bytes of a service's answer
define('GV_CT_REPLY_MAX', 16384);                // bytes read of a service's reply
define('GV_CT_ODD_NETS', 3);                      // networks with an unusable reply before the service counts as not working
define('GV_CT_TICKET_TTL', 600);                  // seconds a "does not load" claim is good for one puzzle
define('GV_CT_LATER_TTL', 300);                   // seconds a browser over the limit is asked to try again later (the page's Retry-After)

// type => one-letter code (the pass, the overrides and the log use it).
function gv_ct_codes() { return array('classic' => 'c', 'shapes' => 's', 'text' => 't', 'arcaptcha' => 'a', 'turnstile' => 'u', 'recaptcha' => 'g'); }
function gv_ct_name($code) { $n = array_search((string)$code, gv_ct_codes(), true); return $n === false ? '' : $n; }
function gv_ct_is_ext($type) { return $type === 'arcaptcha' || $type === 'turnstile' || $type === 'recaptcha'; }

// --------------------------------------------------------------------------
// The keys of the services: guard/captcha.keys.php, a PHP exit line and then JSON, like the staff key. Never in the overlay, so no
// settings page, backup, export or audit line holds them. {"turnstile":{"site":"..","secret":"..","hosts":["shop.example"],"ok":<time>}}
// ok: when the panel's real test passed with exactly these keys; 0 or missing = the type cannot be used.
// --------------------------------------------------------------------------

function gv_ct_keys_path() {
	$env = getenv('GV_CAPTCHA_KEYS');               // the test harness keeps them out of the working tree
	return is_string($env) && $env !== '' ? $env : __DIR__ . '/captcha.keys.php';
}

// The usable shape of a keys file's text. Pure. Anything that is not exactly right is left out.
function gv_ct_keys_parse($raw) {
	$out = array();
	if (!is_string($raw) || strlen($raw) > 16384 || strncmp($raw, "<?php exit; ?>\n", 15) !== 0) { return $out; }
	$j = json_decode(substr($raw, 15), true);
	if (!is_array($j)) { return $out; }
	foreach (array('arcaptcha', 'turnstile', 'recaptcha') as $t) {
		$k = isset($j[$t]) && is_array($j[$t]) ? $j[$t] : array();
		$hosts = array();
		foreach (isset($k['hosts']) && is_array($k['hosts']) ? $k['hosts'] : array() as $h) { if (is_string($h) && gv_ct_host_ok($h)) { $hosts[] = $h; } }
		$key = function ($n) use ($k) { return isset($k[$n]) && is_string($k[$n]) && gv_ct_key_ok($k[$n]) ? $k[$n] : ''; };
		$out[$t] = array('site' => $key('site'), 'secret' => $key('secret'), 'hosts' => $hosts, 'ok' => isset($k['ok']) && is_int($k['ok']) ? $k['ok'] : 0);
	}
	return $out;
}
function gv_ct_keys_text(array $keys) { return "<?php exit; ?>\n" . json_encode($keys, JSON_UNESCAPED_SLASHES) . "\n"; }
function gv_ct_key_ok($v) { return is_string($v) && (bool)preg_match('/^[A-Za-z0-9._-]{4,200}$/', $v); }
function gv_ct_host_ok($h) { return is_string($h) && strlen($h) <= 253 && (bool)preg_match('/^(?=.*[a-z])[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $h); }

function gv_ct_keys_read() {
	$p = gv_ct_keys_path();
	return gv_ct_keys_parse(is_file($p) ? @file_get_contents($p, false, null, 0, 16385) : '');
}

// Whether the keys of a service may be used by the guard: complete, and the real test passed. Pure.
function gv_ct_keys_ready(array $k) { return $k['site'] !== '' && $k['secret'] !== '' && $k['ok'] > 0 && $k['hosts']; }

// --------------------------------------------------------------------------
// Which types are usable, and which one a request is asked for
// --------------------------------------------------------------------------

// The built-in default (captcha.mode + captcha.type): what the present setting serves.
function gv_ct_builtin(array $cfg) { return $cfg['captcha']['mode'] === 'strong' ? $cfg['captcha']['type'] : 'classic'; }

// The configuration as if one built-in type were the setting: the existing drawing and checking code is used as it is.
function gv_ct_cfg(array $cfg, $type) {
	$cfg['captcha']['mode'] = $type === 'classic' ? 'classic' : 'strong';
	if ($type !== 'classic') { $cfg['captcha']['type'] = $type; }
	return $cfg;
}

// array('default' => type, 'on' => array(type => true), 'keys' => ..., 'multi' => bool). A type counts as on when it is switched on (the
// default always is) and works here: an outside service needs keys that passed the test, else the built-in default takes its place.
function gv_ct_state(array $cfg, $keys = null) {
	$c = $cfg['captcha'];
	$keys = $keys === null ? gv_ct_keys_read() : $keys;
	$on = array();
	foreach (gv_ct_codes() as $t => $_) {
		if (empty($c['on_' . $t]) && !(gv_ct_is_ext($t) && $c['default'] === $t)) { continue; }
		if (gv_ct_is_ext($t) && !(isset($keys[$t]) && gv_ct_keys_ready($keys[$t]))) { continue; }
		$on[$t] = true;
	}
	$built = gv_ct_builtin($cfg);
	$def = $c['default'] !== '' && isset($on[$c['default']]) ? $c['default'] : $built;
	$on[$def] = true;
	return array('default' => $def, 'on' => $on, 'keys' => $keys, 'multi' => count($on) > 1 || gv_ct_is_ext($def));
}

// The type a rule or an override asks for, '' = none in particular (also when the type it names cannot be used any more). Pure.
function gv_ct_named(array $ct, $type) { return is_string($type) && $type !== '' && isset($ct['on'][$type]) ? $type : ''; }

// What a temporary override asks for: array(type, else). The device's own value first, then the address's. $dev, $ip: the values of
// chal:<identity>, c:<code> or c:<code>:<s | t | l> (what to show when an outside service is not available: shapes, text or later). Pure.
function gv_ct_override($dev, $ip) {
	foreach (array($dev, $ip) as $v) {
		if (!is_string($v) || $v === '' || $v[0] !== 'c') { continue; }
		if (!preg_match('/^c:([a-z])(?::([stl]))?$/D', $v, $m)) { return array('', 'puzzle'); }
		return array(gv_ct_name($m[1]), array('s' => 'shapes', 't' => 'text', 'l' => 'later')[$m[2] ?? ''] ?? 'puzzle');
	}
	return array('', 'puzzle');
}
function gv_ct_override_type($dev, $ip) { return gv_ct_override($dev, $ip)[0]; }

// The built-in puzzle in place of a service, '' = none ("try again later"). $else: puzzle (the one of the settings), shapes, text or later.
// Never one that this browser has solved for real in the time of its pass: with "puzzle" the other one takes its place. Pure.
function gv_ct_instead(array $cfg, $else, array $stamps) {
	if ($else === 'later') { return ''; }
	$beaten = array();
	foreach ($stamps as $s) { if ($s['fb'] === '') { $beaten[gv_ct_name($s['c'])] = true; } }
	$usual = $cfg['captcha']['type'];
	foreach ($else === 'shapes' || $else === 'text' ? array($else) : array($usual, $usual === 'shapes' ? 'text' : 'shapes') as $t) { if (!isset($beaten[$t])) { return $t; } }
	return '';
}

// What is shown for a type: array(what, fallback). what = a built-in type, an outside service, or 'later'. fallback '' (the type itself),
// 'f' (the service does not work, as this server saw) or 'b' (this visitor's browser said it cannot load it).
//   $instead the puzzle in its place (gv_ct_instead)      $alive  Redis answers (an outside service is never used without it)
//   $down    the service is paused after a failure        $flag   this browser's ticket: '', 'b' or 'x' (over the limit). Pure.
function gv_ct_plan($type, $instead, $alive, $down, $flag) {
	if (!gv_ct_is_ext($type)) { return array($type, ''); }
	$fb = (!$alive || $down) ? 'f' : ($flag !== '' ? 'b' : '');
	if ($fb === '') { return array($type, ''); }
	return array($instead === '' || ($fb === 'b' && $flag === 'x') ? 'later' : $instead, $fb);
}
// The log and pass form of a fallback: f or b, and the puzzle, s or t ('' = the type itself; "later" has no puzzle). Pure.
function gv_ct_fb_word(array $plan) { return $plan[1] === '' ? '' : $plan[1] . ($plan[0] === 'shapes' ? 's' : ($plan[0] === 'text' ? 't' : '')); }

function gv_ct_drawable(array $cfg, $what) {
	return $what === 'later' || gv_ct_is_ext($what) || gv_cap_drawable(gv_ct_cfg($cfg, $what));
}

// --------------------------------------------------------------------------
// The pass with the solved types: <cookie_name>p = 1.dev.ua.net.stamps.signature
// stamps: <code><flag>-<time>-<id>, joined with _ . flag 0 = the type itself, fs ft bs bt = a fallback for it and the puzzle solved. id: the id of the nonce it was
// solved with, so one solved picture is one page budget however often its answer is sent.
// --------------------------------------------------------------------------

function gv_ct_pass_make($secret, $dev, $ua, $ip, array $stamps) {
	$net = gv_pass_net($ip);
	$s = array();
	foreach ($stamps as $x) { $s[] = $x['c'] . ($x['fb'] === '' ? '0' : $x['fb']) . '-' . (int)$x['t'] . '-' . $x['id']; }
	$p = '1.' . $dev . '.' . gv_pass_hash($secret, 'types-ua', $ua) . '.' . $net[0] . gv_pass_hash($secret, 'types-net', $net[1]) . '.' . implode('_', $s);
	return $p . '.' . hash_hmac('sha256', 'types|' . $p, $secret);
}

function gv_ct_pass_ttl(array $cfg, $fb) { return $fb !== '' && $fb[0] === 'b' ? min((int)$cfg['captcha']['fallback_ttl'], (int)$cfg['captcha']['pass_ttl']) : (int)$cfg['captcha']['pass_ttl']; }
function gv_ct_pass_pages(array $cfg, $fb) { return $fb !== '' && $fb[0] === 'b' ? min((int)$cfg['captcha']['fallback_pages'], (int)$cfg['captcha']['pass_pages']) : (int)$cfg['captcha']['pass_pages']; }

// The stamps that are valid for THIS request: signed, made for this device, User-Agent and network, young enough. $dev '' = none.
function gv_ct_pass_read(array $f, array $cfg, $dev, $now = null) {
	$x = explode('.', (string)$f['typeck']);
	if ($dev === '' || count($x) !== 6 || $x[0] !== '1' || strlen($f['typeck']) > 1200) { return array(); }
	$secret = $cfg['secret'];
	$body = implode('.', array_slice($x, 0, 5));
	if (!hash_equals(hash_hmac('sha256', 'types|' . $body, $secret), $x[5]) || !hash_equals((string)$dev, $x[1])) { return array(); }
	if (!hash_equals(gv_pass_hash($secret, 'types-ua', $f['ua']), $x[2])) { return array(); }
	$type = substr($x[3], 0, 1);
	if ($type !== 'a' && $type !== 'p') { return array(); }
	$net = gv_pass_net($f['ip'], $type);
	if ($net[1] === '' || !hash_equals(gv_pass_hash($secret, 'types-net', $net[1]), substr($x[3], 1))) { return array(); }
	$now = $now === null ? time() : (int)$now;
	$out = array();
	foreach (explode('_', $x[4]) as $s) {
		if (!preg_match('/^([a-z])(0|[fb][st])-(\d{9,12})-([0-9a-f]{16})$/', $s, $m) || gv_ct_name($m[1]) === '') { continue; }
		$fb = $m[2] === '0' ? '' : $m[2];
		$age = $now - (int)$m[3];
		if ($age < -30 || $age >= gv_ct_pass_ttl($cfg, $fb)) { continue; }
		$out[] = array('c' => $m[1], 'fb' => $fb, 't' => (int)$m[3], 'id' => $m[4]);
	}
	return $out;
}

// The list with one more solve: the newest of each type (and fallback) is kept, so A and B stay side by side. Pure.
function gv_ct_pass_add(array $stamps, $code, $fb, $id, $now) {
	$out = array_values(array_filter($stamps, function ($x) use ($code, $fb) { return $x['c'] !== $code || $x['fb'] !== $fb; }));
	$out[] = array('c' => $code, 'fb' => $fb, 't' => (int)$now, 'id' => $id);
	return $out;
}

function gv_ct_stamp_spent(array $s, $pages, $other, array $cfg) {
	$max = gv_ct_pass_pages($cfg, $s['fb']);
	return (is_numeric($pages) && (int)$pages >= $max) || (is_numeric($other) && (int)$other >= $max * GV_STRONG_OTHER_FACTOR);
}

// Whether these stamps satisfy a request for a type. '' = any stamp does. $else (gv_ct_instead): with "puzzle" either puzzle in its place
// does, with shapes or text that one only, with later none. Pure.
// analyzer/decision.py captcha_type_ok() and panel/monitor.php use the same rule on the logged codes (tt).
function gv_ct_satisfied(array $stamps, $type, $else = 'puzzle') {
	if ($type === '') { return (bool)$stamps; }
	$code = gv_ct_codes()[$type];
	foreach ($stamps as $s) { if ($s['c'] === $code && ($s['fb'] === '' || gv_ct_else_takes($else, $s['fb']))) { return true; } }
	return false;
}
function gv_ct_else_takes($else, $fb) { return $else !== 'later' && ($else !== 'shapes' || $fb[1] === 's') && ($else !== 'text' || $fb[1] === 't'); }

// The log form of the stamps: the codes, a fallback as the code, its flag and the puzzle ("s,u,ufs"). Pure.
function gv_ct_log_codes(array $stamps) {
	$o = array();
	foreach ($stamps as $s) { $o[$s['c'] . $s['fb']] = true; }
	ksort($o);
	return implode(',', array_keys($o));
}

function gv_ct_cookie(array $cfg, $value, $https) {
	if (headers_sent()) { return; }
	setcookie((string)$cfg['cookie_name'] . 'p', (string)$value, array('expires' => time() + (int)$cfg['captcha']['pass_ttl'], 'path' => '/',
		'secure' => (bool)$https, 'httponly' => true, 'samesite' => 'Lax'));
}

// A CAPTCHA was solved: write both cookies and return the device id. $claimed: Redis confirmed that this answer is used for the first
// time. Then the visitor keeps the device id it has (its history, budgets and overrides stay one identity); without the confirmation the id
// comes from the nonce, as everywhere, so a repeated answer makes no stock of devices. The types solved before are kept either way.
//   The token cookie: classic solved in classic mode = a level c token; a type solved for real, or a fallback this server saw = the
//   strong-mode shape (an older release reads it as a browser check, or as a pass in strong mode); a fallback the browser asked for = the
//   token it had, else a plain one. A level c token is never made weaker.
function gv_ct_issue(array $cfg, array $f, array &$st, $type, $fb, $nonce_id, $claimed) {
	$secret = $cfg['secret'];
	list($tok, $have, $tl) = gv_tok_from_cookies($f['cookies'], $secret, $cfg['token_ttl'], gv_observe_on($cfg));
	$dev = gv_ct_dev($secret, $have, $nonce_id, $claimed);
	$stamps = gv_ct_pass_add(gv_ct_pass_read($f, $cfg, $have), gv_ct_codes()[$type], $fb, $nonce_id, time());
	$classic = $cfg['captcha']['mode'] !== 'strong';
	if ($fb !== '' && $fb[0] === 'b') {
		if ($tok !== 'v' || $dev !== $have) { gv_set_token_cookie($cfg, gv_tok_make($secret, '', 'p', $dev), $f['https']); }
	} elseif ($classic && ($type === 'classic' || ($tok === 'v' && $tl === 'c'))) {
		gv_set_token_cookie($cfg, gv_tok_make($secret, '', 'c', $dev), $f['https']);
	} else {
		gv_set_token_cookie($cfg, gv_pass_make($secret, $dev, $f['ua'], $f['ip']), $f['https']);
	}
	gv_ct_cookie($cfg, gv_ct_pass_make($secret, $dev, $f['ua'], $f['ip'], $stamps), $f['https']);
	gv_capflag_cookie($cfg, '', time() - 3600, $f['https']);
	if ($f['testck'] !== '') { gv_test_cookie($cfg, '', time() - 3600, $f['https']); }
	if ($f['tickck'] !== '') { gv_ct_ticket_cookie($cfg, '', 0, $f['https']); }
	$st['tok'] = 'v';
	$st['dev'] = $dev;
	$st['tl'] = 'c';
	$st['tt'] = gv_ct_log_codes($stamps);
	return $dev;
}

// --------------------------------------------------------------------------
// The built-in puzzle served in place of a service: F<code><flag>.<the strong-mode nonce>. The nonce inside is signed with a secret made
// from the code and the flag, so an answer to an ordinary puzzle can never be passed off as a fallback, or the reverse.
// --------------------------------------------------------------------------

function gv_ct_fallback_secret($secret, $code, $fb) { return hash_hmac('sha256', 'captcha-fallback|' . $code . $fb, $secret); }

// array(type, flag, the nonce inside) of an F nonce, or null. Verifies nothing.
function gv_ct_fallback_parse($n) {
	if (!preg_match('/^F([a-z])([fb])\.(S\..+)$/', (string)$n, $m)) { return null; }
	$t = gv_ct_name($m[1]);
	return gv_ct_is_ext($t) ? array($t, $m[2], $m[3]) : null;
}

// --------------------------------------------------------------------------
// The ticket of a claim: <cookie_name>f = 1.<code><flag>.<id>.<time>.<ua>.<net>.<signature>. flag b = good for one puzzle and one short pass,
// x = over the limit ("try again later"). id: the id of the service page the claim was made on, which is accepted once. Without the cookie
// a browser gets the service again; a copy of it is the same ticket.
// --------------------------------------------------------------------------

function gv_ct_ticket_make($secret, $code, $flag, $id, $ua, $ip, $now = null) {
	$net = gv_pass_net($ip);
	$p = '1.' . $code . $flag . '.' . $id . '.' . ($now === null ? time() : (int)$now) . '.' . gv_pass_hash($secret, 'claim-ua', $ua) . '.' . $net[0] . gv_pass_hash($secret, 'claim-net', $net[1]);
	return $p . '.' . hash_hmac('sha256', 'claim|' . $p, $secret);
}
// array(type, flag, id) of a ticket that is valid for THIS request, else null.
function gv_ct_ticket_read(array $f, array $cfg, $now = null) {
	if ($f['tickck'] === '' || !preg_match('/^(1\.([a-z])([bx])\.([0-9a-f]{16})\.(\d{9,12})\.([^.]+)\.([ap])([^.]+))\.([0-9a-f]{64})$/D', $f['tickck'], $m)) { return null; }
	$secret = $cfg['secret'];
	$net = gv_pass_net($f['ip'], $m[7]);
	$age = ($now === null ? time() : (int)$now) - (int)$m[5];
	$type = gv_ct_name($m[2]);
	if (!hash_equals(hash_hmac('sha256', 'claim|' . $m[1], $secret), $m[9]) || !gv_ct_is_ext($type) || $age < -30 || $age >= ($m[3] === 'b' ? GV_CT_TICKET_TTL : GV_CT_LATER_TTL)
		|| !hash_equals(gv_pass_hash($secret, 'claim-ua', $f['ua']), $m[6]) || $net[1] === '' || !hash_equals(gv_pass_hash($secret, 'claim-net', $net[1]), $m[8])) { return null; }
	return array($type, $m[3], $m[4]);
}
function gv_ct_ticket_cookie(array $cfg, $value, $ttl, $https) {
	if (headers_sent()) { return; }
	setcookie((string)$cfg['cookie_name'] . 'f', (string)$value, array('expires' => $value === '' ? time() - 3600 : time() + (int)$ttl, 'path' => '/', 'secure' => (bool)$https, 'httponly' => true, 'samesite' => 'Lax'));
}
function gv_ct_ticket_key($id) { return gv_key('cxk:' . $id); }

// The short passes given in this hour: the counters of this address (IPv6: its network) and of this device. $dev '' = none.
function gv_ct_short_keys(array $f, array $cfg, $dev) {
	$k = array(gv_key('cxp:' . gv_mint_net($f, $cfg)));
	if ($dev !== '') { $k[] = gv_key('cxpd:' . $dev); }
	return $k;
}
function gv_ct_short_over(array $cfg, array $counts) {
	foreach ($counts as $n) { if (is_numeric($n) && (int)$n >= (int)$cfg['captcha']['fallback_max']) { return true; } }
	return false;
}

// The flag of a ticket for one type, as a page load sees it: '' (none, for another service, or used up), 'b' or 'x'. $used: its key's
// value; $counts: the values of gv_ct_short_keys. Pure.
function gv_ct_ticket_flag($ticket, $type, $used, array $counts, array $cfg) {
	if ($ticket === null || $ticket[0] !== $type || is_string($used)) { return ''; }
	return $ticket[1] === 'x' || gv_ct_short_over($cfg, $counts) ? 'x' : 'b';
}

// A puzzle served on a claim was solved: use up its ticket and count the pass, both in Redis. Returns '' (go on), 'CAPT_FB_USED' (no
// ticket, or it gave its pass already; also without Redis, which cannot tell) or 'CAPT_FB_LIMIT'. $dev: the device the pass is for.
function gv_ct_short_take($conn, array $cfg, array $f, $type, $dev, $allowed) {
	$t = gv_ct_ticket_read($f, $cfg);
	if ($t === null || $t[0] !== $type || $t[1] !== 'b' || !gv_redis_alive($conn)) { return 'CAPT_FB_USED'; }
	if (gv_redis_cmd($conn, array('SET', gv_ct_ticket_key($t[2]), '1', 'EX', (string)(GV_CT_TICKET_TTL + 60), 'NX')) !== 'OK') { return 'CAPT_FB_USED'; }
	$keys = gv_ct_short_keys($f, $cfg, $dev);
	$n = gv_bump_many($conn, array_map(function ($k) { return array($k, 3600); }, $keys));
	if (max($n) <= (int)$cfg['captcha']['fallback_max'] || $allowed) { return ''; }
	foreach ($keys as $k) { gv_redis_cmd($conn, array('DECR', $k)); }
	// Other tickets of this address were solved first: the page says "try again later" at once.
	gv_ct_ticket_cookie($cfg, gv_ct_ticket_make($cfg['secret'], gv_ct_codes()[$type], 'x', bin2hex(random_bytes(8)), $f['ua'], $f['ip']), GV_CT_LATER_TTL, $f['https']);
	return 'CAPT_FB_LIMIT';
}
// The device id a solve is issued to: the one the browser has, else a new one made from the nonce (which was claimed).
function gv_ct_dev($secret, $have, $nonce_id, $claimed) { return $claimed && $have !== '' ? $have : substr(hash_hmac('sha256', 'dev|' . $nonce_id, $secret), 0, 24); }

// --------------------------------------------------------------------------
// The services. One entry each: what the page loads, what the page may contact, how an answer is checked. No SDK.
// --------------------------------------------------------------------------

function gv_ct_adapter($type) {
	$a = array(
		// docs.arcaptcha.co (API v4): the page loads nwidget.arcaptcha.ir, the check is JSON to api.arcaptcha.co. The reply has no hostname
		// and no field of ours, so an ARCaptcha answer is bound to the nonce only by our own single use.
		'arcaptcha' => array('verify' => 'https://api.arcaptcha.co/arcaptcha/api/verify', 'scripts' => array('https://nwidget.arcaptcha.ir/1/api.js'),
			'hosts' => array('https://*.arcaptcha.ir', 'https://*.arcaptcha.co', 'https://*.arcaptcha.net')),
		'turnstile' => array('verify' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			'scripts' => array('https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'), 'hosts' => array('https://challenges.cloudflare.com')),
		// recaptcha.net is Google's own second address for networks that do not reach google.com.
		'recaptcha' => array('verify' => 'https://www.google.com/recaptcha/api/siteverify',
			'scripts' => array('https://www.google.com/recaptcha/api.js?render=explicit&hl=__HL__', 'https://www.recaptcha.net/recaptcha/api.js?render=explicit&hl=__HL__'),
			'hosts' => array('https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/', 'https://www.recaptcha.net/recaptcha/', 'https://recaptcha.google.com/recaptcha/',
				'https://www.gstatic.cn/recaptcha/')),
	)[$type];
	// Stand-in servers for the tests: only the server's own environment can set these.
	$v = getenv('GV_CAPTCHA_VERIFY_BASE');
	if (is_string($v) && $v !== '') { $a['verify'] = $v . '/' . $type . '/verify'; }
	$s = getenv('GV_CAPTCHA_SCRIPT_BASE');
	if (is_string($s) && $s !== '') { $a['scripts'] = array($s . '/' . $type . '/api.js'); $a['hosts'] = array($s); }
	return $a;
}

// POST one body, at most $ms milliseconds in all. array(http status (0 = no answer), body, milliseconds, error). Certificates are
// checked, redirects are not followed, at most GV_CT_REPLY_MAX bytes are read. curl when PHP has it, else a TLS socket.
function gv_ct_post($url, $body, $ctype, $ms = GV_CT_CALL_MS) {
	$t0 = microtime(true);
	$took = function () use ($t0) { return (int)round((microtime(true) - $t0) * 1000); };
	if (function_exists('curl_init')) {
		$buf = '';
		$h = curl_init($url);
		curl_setopt_array($h, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => array('Content-Type: ' . $ctype, 'Accept: application/json', 'Expect:'),
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOSIGNAL => true, CURLOPT_CONNECTTIMEOUT_MS => (int)min($ms, 2000), CURLOPT_TIMEOUT_MS => (int)$ms,
			CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'bot-guard',
			CURLOPT_WRITEFUNCTION => function ($h, $d) use (&$buf) { $buf .= $d; return strlen($buf) > GV_CT_REPLY_MAX ? 0 : strlen($d); }));
		curl_exec($h);
		$no = curl_errno($h);
		$code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
		return $no ? array(0, '', $took(), $no === CURLE_OPERATION_TIMEDOUT ? 'timeout' : (strlen($buf) > GV_CT_REPLY_MAX ? 'too_big' : 'curl_' . $no)) : array($code, $buf, $took(), '');
	}
	$u = parse_url($url);
	$tls = ($u['scheme'] ?? '') === 'https';
	$port = isset($u['port']) ? (int)$u['port'] : ($tls ? 443 : 80);
	$end_at = $t0 + $ms / 1000;
	$s = @stream_socket_client(($tls ? 'tls://' : 'tcp://') . $u['host'] . ':' . $port, $en, $es, min(2.0, $ms / 1000), STREAM_CLIENT_CONNECT,
		stream_context_create(array('ssl' => array('verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $u['host'], 'SNI_enabled' => true))));
	if (!$s) { return array(0, '', $took(), microtime(true) >= $end_at - 0.05 ? 'timeout' : 'connect'); }
	stream_set_blocking($s, false);
	// HTTP/1.1, as a server may refuse 1.0 with 426; one request per connection, no compression.
	$out = 'POST ' . ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '') . " HTTP/1.1\r\nHost: " . $u['host'] . (isset($u['port']) ? ':' . $port : '') . "\r\nUser-Agent: bot-guard\r\nAccept: application/json\r\n"
		. "Accept-Encoding: identity\r\nContent-Type: " . $ctype . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
	require_once __DIR__ . '/httpread.php';
	$head = ''; $status = 0; $b = null; $end = ''; $read = 0;
	while ($end === '') {
		$left = $end_at - microtime(true);
		if ($left <= 0) { $end = 'timeout'; break; }
		if ($out !== '') {
			$n = @fwrite($s, $out);
			if ($n === false) { $end = 'write'; break; }
			$out = (string)substr($out, $n);
			if ($out !== '') { usleep(2000); }
			continue;
		}
		$r = array($s); $w = null; $x = null;
		if (@stream_select($r, $w, $x, 0, (int)min(200000, $left * 1000000)) === false) { $end = 'read'; break; }
		$d = @fread($s, 8192);
		if (!is_string($d) || $d === '') {
			// The connection is closed: the end of a body only when the headers gave no other sign of it.
			if (feof($s)) { $end = $b === null ? 'no_reply' : ($b['mode'] === 'close' ? 'done' : 'broken'); }
			continue;
		}
		$read += strlen($d);
		if ($read > 2 * GV_CT_REPLY_MAX + 8192) { $end = 'too_big'; break; }
		if ($b === null) {
			list($status, $d, $end) = gv_http_head($head, $d);
			if ($end !== '') { $end = $end === 'too_big' ? $end : 'no_reply'; break; }
			if ($status === 0) { continue; }
			$b = gv_http_body_start($head);
			if ($b === null) { $end = 'broken'; break; }
		}
		$end = gv_http_body_add($b, $d, GV_CT_REPLY_MAX);
	}
	fclose($s);
	return $end === 'done' ? array($status, $b['body'], $took(), '') : array(0, '', $took(), $end);
}

// Ask a service about one answer. $k: its keys. $bind: array(nonce id, issued ms) when the page was ours, null = the panel's test (the
// reply is still held to the hostname). array(result, detail, milliseconds, the reply as gv_ct_post gave it: for the panel's test only, never logged):
//   ok     solved, for our hostname (and our nonce, where the service returns it)
//   fail   not solved, not ours, or used before: the visitor tries again
//   down   no usable reply     quota   over the service's quota     keys   the service does not accept our keys
// The last three mean "the service does not work": never a pass.
function gv_ct_verify($type, array $k, $answer, $bind = null, $ms = GV_CT_CALL_MS) {
	$a = gv_ct_adapter($type);
	if ($type === 'arcaptcha') { $r = gv_ct_post($a['verify'], (string)json_encode(array('challenge_id' => $answer, 'site_key' => $k['site'], 'secret_key' => $k['secret'])), 'application/json', $ms); }
	else { $r = gv_ct_post($a['verify'], http_build_query(array('secret' => $k['secret'], 'response' => $answer), '', '&'), 'application/x-www-form-urlencoded', $ms); }
	$x = gv_ct_judge($type, $r, $k, $bind);
	return array($x[0], $x[1], $r[2], $r);
}

// The judgement of a reply. Pure.
function gv_ct_judge($type, array $r, array $k, $bind) {
	if ($r[3] !== '') { return array('down', $r[3]); }
	$j = json_decode($r[1], true);
	if (!is_array($j) || !isset($j['success']) || !is_bool($j['success'])) { return array('down', $r[0] >= 400 ? 'http_' . $r[0] : 'garbage'); }
	$codes = array();
	$ec = isset($j['error-codes']) ? $j['error-codes'] : (isset($j['error_codes']) ? $j['error_codes'] : (isset($j['error']) ? $j['error'] : array()));
	foreach (is_array($ec) ? $ec : array($ec) as $c) { if (is_scalar($c) && (string)$c !== '') { $codes[] = strtolower(substr(preg_replace('/[^A-Za-z0-9 _.:-]/', '', (string)$c), 0, 60)); } }
	$list = implode(',', array_slice($codes, 0, 4));
	if (preg_match('/quota|limit|exceed|billing/', $list)) { return array('quota', $list); }
	if (!$j['success']) {
		// Only what the visitor cannot cause: a reply about the site key can come from an answer made with another site key, and must not pause the service for everybody.
		if (preg_match('/secret|invalid-keys/', $list) && !preg_match('/site[ _-]?key/', $list)) { return array('keys', $list); }
		if (preg_match('/internal|unavailable/', $list) || $r[0] >= 500) { return array('down', $list !== '' ? $list : 'http_' . $r[0]); }
		return array('fail', $list !== '' ? $list : 'not_solved');
	}
	if ($codes) { return array('quota', $list); }              // "success" next to an error: Google over its quota lets everybody through
	if ($type === 'arcaptcha') { return array('ok', ''); }     // the reply names no host and carries nothing of ours
	$host = isset($j['hostname']) && is_string($j['hostname']) ? strtolower($j['hostname']) : '';
	if (!gv_ct_host_match($host, $k['hosts'])) { return array('fail', 'hostname ' . ($host === '' ? '(none)' : substr($host, 0, 100))); }
	if ($bind !== null) {
		// The answer was made after our page (two minutes of clock difference allowed): one collected earlier is refused.
		$ts = isset($j['challenge_ts']) && is_string($j['challenge_ts']) ? strtotime($j['challenge_ts']) : false;
		if ($ts !== false && $ts < $bind[1] / 1000 - 120) { return array('fail', 'older than the page'); }
		if ($type === 'turnstile' && (($j['cdata'] ?? '') !== $bind[0] || ($j['action'] ?? '') !== 'gv')) { return array('fail', 'not from this page'); }
	}
	return array('ok', '');
}

// Whether "down" came as a reply (an error page, garbage), not as silence: a strange answer could be the reason for it. Pure.
function gv_ct_odd_reply($why) { return !preg_match('/^(timeout|connect|write|read|no_reply|broken|curl_\d+)$/', (string)$why); }

// The host itself or a name below it. Pure.
function gv_ct_host_match($host, array $hosts) {
	foreach ($hosts as $h) { if ($host === $h || ($host !== '' && substr($host, -strlen($h) - 1) === '.' . $h)) { return true; } }
	return false;
}

// --------------------------------------------------------------------------
// The nonce of a service page: E.<code>.<issued ms>.<id>.<bits>.<time>.<signature>
// --------------------------------------------------------------------------

function gv_ct_nonce_make($secret, $type, $ua, $ip, $bits) {
	$p = 'E.' . gv_ct_codes()[$type] . '.' . gv_strong_now_ms() . '.' . bin2hex(random_bytes(8)) . '.' . max(0, min(24, (int)$bits)) . '.' . GV_CT_EXT_TIME;
	return $p . '.' . hash_hmac('sha256', 'ext|' . $p . '|' . gv_nonce_bind($ua, $ip), $secret);
}

// array('ok' | 'bad' | 'exp', type, issued ms, id, bits)
function gv_ct_nonce_check($n, $secret, $ua, $ip) {
	if (!preg_match('/^(E\.([a-z])\.(\d{10,14})\.([0-9a-f]{16})\.(\d{1,2})\.(\d{1,4}))\.([0-9a-f]{64})$/', (string)$n, $m)) { return array('bad', '', 0, '', 0); }
	$type = gv_ct_name($m[2]);
	if (!gv_ct_is_ext($type) || !hash_equals(hash_hmac('sha256', 'ext|' . $m[1] . '|' . gv_nonce_bind($ua, $ip), $secret), $m[7])) { return array('bad', '', 0, '', 0); }
	$age = time() - (float)$m[3] / 1000;
	return array($age < -30 ? 'bad' : ($age >= (int)$m[6] ? 'exp' : 'ok'), $type, (float)$m[3], $m[4], (int)$m[5]);
}

// --------------------------------------------------------------------------
// Pages
// --------------------------------------------------------------------------

function gv_ct_string_defaults() {
	return array(
		'ex_sub' => 'برای ادامه، این بررسی کوتاه را انجام دهید.',
		'ex_loading' => 'لطفاً کمی صبر کنید…',
		'ex_other' => 'بررسی باز نمی‌شود؟ روش دیگری را امتحان کنید',
		'ex_switch' => 'این بررسی باز نشد. روش دیگری نمایش داده می‌شود…',
		'ex_later_title' => 'لطفاً کمی بعد دوباره تلاش کنید',
		'ex_later' => 'بررسی امنیتی این صفحه موقتاً در دسترس نیست. چند دقیقهٔ دیگر دوباره امتحان کنید.',
		'ex_retry' => 'تلاش دوباره',
	);
}
function gv_ct_strings(array $s) {
	$t = gv_strong_strings($s);
	foreach (gv_ct_string_defaults() as $k => $v) { $t[$k] = isset($s[$k]) && is_string($s[$k]) && $s[$k] !== '' ? $s[$k] : $v; }
	return $t;
}

function gv_ct_headers($status, $csp = '') {
	if (headers_sent()) { return; }
	http_response_code($status);
	header('X-LiteSpeed-Cache-Control: no-cache');
	header('Retry-After: ' . ($csp !== '' ? '30' : '300'));
	header('Content-Type: text/html; charset=utf-8');
	header('Cache-Control: no-store');
	header('X-Robots-Tag: noindex');
	if ($csp !== '') { header('Content-Security-Policy: ' . $csp); }
}

// The policy of a page with one service on it: our own script by its nonce, and the addresses of that service only.
function gv_ct_csp($type, $script_nonce) {
	$h = implode(' ', gv_ct_adapter($type)['hosts']);
	return "default-src 'none'; script-src 'nonce-$script_nonce' $h; frame-src $h; style-src 'unsafe-inline' $h; img-src data: $h; font-src data: $h; "
		. "connect-src 'self' $h; worker-src blob:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";
}

function gv_ct_shell(array $t, $title, $body, $script = '', $script_nonce = '') {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	return "<!doctype html>\n<html lang=\"" . ($t['sc_dir'] === 'rtl' ? 'fa' : 'en') . '" dir="' . $t['sc_dir'] . "\">\n<head>\n<meta charset=\"utf-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n<meta name=\"robots\" content=\"noindex,nofollow\">\n"
		. "<meta name=\"color-scheme\" content=\"light dark\">\n<title>" . $e($title) . "</title>\n<style>\nhtml,body{margin:0;min-height:100%}\n"
		. "body{background:#f6f7f9;color:#1c1e21;font:16px/1.7 system-ui,-apple-system,Segoe UI,Tahoma,Arial,sans-serif}\nmain{padding:1rem 10px 2rem}h1{margin:0 0 .3rem;font-size:1.15rem;font-weight:600}\n"
		. gv_strong_css() . "#gv-w{min-height:78px;margin:1rem 0;display:flex;justify-content:center}\n"
		. "@media (prefers-color-scheme:dark){body{background:#15171a;color:#e8eaed}.gvp{--fg:#e8eaed;--mut:#a9b0b8;--line:#3a3f46;--card:#202327;--acc:#3b74e8;--err:#ff8a80}.gvp button.alt{color:#8ab4ff;border-color:#8ab4ff}}\n"
		. "</style>\n</head>\n<body>\n" . gv_app_marks($script_nonce) . "<main class=\"gvp\">\n<h1>" . $e($title) . "</h1>\n" . $body . '<noscript><p class="e">' . $e($t['noscript']) . "</p></noscript>\n</main>\n"
		. ($script !== '' ? '<script nonce="' . $script_nonce . "\">\n" . $script . "\n</script>\n" : '') . "</body>\n</html>\n";
}

// "Try again later". Its button only loads the page again.
function gv_ct_later_page(array $t) {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	return gv_ct_shell($t, $t['ex_later_title'], '<p>' . $e($t['ex_later']) . "</p>\n<div class=\"btns\"><button type=\"button\" id=\"gv-r\">" . $e($t['ex_retry']) . "</button></div>\n"
		. ($t['sc_help'] !== '' ? '<p class="hint" style="display:block">' . gv_captcha_help_text($t['sc_help']) . "</p>\n" : ''), "document.getElementById('gv-r').onclick = function () { location.reload(); };");
}

// The script that loads one service, draws its widget and calls done(answer) or gone(why). Shared with the panel's "Try it" and its
// reachability page, so what is tested there is what visitors get. $o: site, cdata, lang.
function gv_ct_widget_js($type, array $o) {
	$scripts = array_map(function ($s) use ($o) { return str_replace('__HL__', $o['lang'], $s); }, gv_ct_adapter($type)['scripts']);
	$head = 'function gvService(el, done, gone, shown) {' . "\n\tvar T = " . gv_strong_json(array('t' => $type, 'site' => $o['site'], 'cd' => $o['cdata'], 'lang' => $o['lang'], 'src' => $scripts)) . ";\n";
	return $head . <<<'JS'
	var ended = false, at = 0, t0 = Date.now();
	function end(why) { if (!ended) { ended = true; gone(why); } }
	function answer(a) { if (!ended && typeof a === 'string' && a) { ended = true; done(a); } }
	function api() { return window[{turnstile: 'turnstile', recaptcha: 'grecaptcha', arcaptcha: 'arcaptcha'}[T.t]]; }
	function draw(w) {
		var dark = window.matchMedia && matchMedia('(prefers-color-scheme:dark)').matches, th = dark ? 'dark' : 'light';
		try {
			if (T.t === 'turnstile') {
				w.render(el, {sitekey: T.site, cData: T.cd, action: 'gv', language: T.lang, theme: th, size: 'normal', callback: answer, 'error-callback': function () { shown('error'); return true; }});
			} else if (T.t === 'recaptcha') {
				w.render(el, {sitekey: T.site, theme: th, callback: answer, 'error-callback': function () { shown('error'); }});
			} else {
				w.render('#' + el.id, {'site-key': T.site, site_key: T.site, lang: T.lang, theme: th, callback: answer, blocked_callback: function () { shown('error'); },
					error_callback: function (x) { if (!x || +x.code !== 203) { shown('error'); } }});      // 203: a wrong try, the puzzle goes on
				// Only the callback gives the answer. The hidden field arcaptcha-token holds the id of the puzzle from the moment it opens: sent before
				// the solve, ARCaptcha says "not solved". It must not be read.
			}
			shown('drawn', Date.now() - t0);
		} catch (x) { end('script'); }
	}
	function wait(n) {
		var w = api();
		if (w && w.render) { draw(w); return; }
		if (n > 100) { end('script'); return; }
		setTimeout(function () { wait(n + 1); }, 100);
	}
	function load() {
		if (at >= T.src.length) { end('script'); return; }
		var s = document.createElement('script'), over = false, next = function () { if (!over) { over = true; load(); } };
		s.src = T.src[at++]; s.async = true;
		s.onload = function () { if (!over) { over = true; wait(0); } };
		s.onerror = next;
		setTimeout(next, window.gvSlow || 10000);
		document.head.appendChild(s);
	}
	load();
}
JS;
}

// The page of an outside service. The answer goes to our own server, never to the service, together with our nonce and the proof of work.
function gv_ct_ext_page($type, $nonce, $bits, $id, $site, array $t, $script_nonce) {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	$raw = gv_challenge_js_raw();
	$core = substr($raw, 0, strpos($raw, '/*GV_TAIL*/'));
	$tail = <<<'JS'
var M = __M__, msg = document.getElementById('gv-m'), other = document.getElementById('gv-o'), nw = document.getElementById('gv-n'), pc = null, ans = null, claim = '', sent = false, SC = 'gv_sc';
function say(t, err) { msg.textContent = t; msg.className = err ? 'e' : ''; msg.hidden = false; }
function solves() { try { return (sessionStorage.getItem(SC) || '').split(',').filter(function (t) { return Date.now() - (+t) < 120000; }); } catch (e) { return []; } }
function mark() { try { sessionStorage.setItem(SC, solves().concat(Date.now()).join(',')); } catch (e) {} }
function again() { nw.hidden = false; }
nw.onclick = function () { try { sessionStorage.removeItem(SC); } catch (e) {} location.reload(); };
if (!navigator.cookieEnabled || solves().length >= 2) { say(M.nocookie, true); again(); return; }
function work(prefix, done) {
	try {
		var src = 'var K=new Uint32Array([' + Array.prototype.join.call(K) + ']),W=new Uint32Array(64),L=0,nfull=0,r=0,mid=new Uint32Array(8),buf=new Uint8Array(128),st=new Uint32Array(8),B=' + B + ';' +
			[compress, loadBlock, setup, test].join('\n') + ';onmessage=function(e){setup(e.data);var c=0;while(!test(c)){c++;}postMessage(c);};';
		var w = new Worker(URL.createObjectURL(new Blob([src], {type: 'text/javascript'})));
		w.onmessage = function (e) { w.terminate(); done(e.data); };
		w.onerror = function (e) { if (e.preventDefault) { e.preventDefault(); } w.terminate(); setup(prefix); solve(done); };
		w.postMessage(prefix);
	} catch (x) { setup(prefix); solve(done); }
}
// One POST per page: the answer, or "it does not load here" (the X-GV-A header, an empty body).
function send() {
	if (sent || (B > 0 && pc === null) || (ans === null && claim === '')) { return; }
	sent = true; other.hidden = true;
	var h = {'X-GV': N, 'Content-Type': 'text/plain'};
	if (B > 0) { h['X-GV-P'] = String(pc); }
	if (claim !== '') { h['X-GV-A'] = claim; }
	try { h['X-GV-S'] = sig(true); } catch (e) {}
	fetch(location.href, {method: 'POST', headers: h, credentials: 'same-origin', body: claim !== '' ? '' : ans}).then(function (r) {
		if (r.status === 204) { mark(); location.reload(); }
		else if (r.status === 202) { say(M.swap, false); setTimeout(function () { location.reload(); }, 900); }
		else { say(r.status === 422 ? M.wrong : (r.status === 410 ? M.expired : M.failed), true); again(); }
	}).catch(function () { say(M.failed, true); again(); });
}
function cannot(why) { if (ans === null && claim === '') { claim = why; if (why === 'script') { slow(true); } say(M.swap, false); send(); } }
other.onclick = function () { cannot('other'); };
setTimeout(function () { if (ans === null && claim === '') { other.hidden = false; } }, 8000);
// A network that blocks the service blocks it on the next page too: for an hour the wait before the other way is 3 seconds, not 10.
function slow(v) { try { if (v) { localStorage.setItem('gv_sx', String(Date.now())); } else { localStorage.removeItem('gv_sx'); } } catch (e) {} }
try { if (Date.now() - (+localStorage.getItem('gv_sx') || 0) < 3600000) { window.gvSlow = 3000; } } catch (e) {}
say(M.load, false);
gvService(document.getElementById('gv-w'), function (a) { ans = a; say(M.wait, false); send(); }, cannot, function (s) {
	if (s === 'drawn') { msg.hidden = true; slow(false); } else if (ans === null) { other.hidden = false; }
});
if (B > 0) { work(N + ':', function (c) { pc = c; send(); }); }
})();
JS;
	$js = gv_ct_widget_js($type, array('site' => $site, 'cdata' => $id, 'lang' => $t['sc_dir'] === 'rtl' ? 'fa' : 'en')) . "\n"
		. str_replace(array('__N__', '__B__'), array($nonce, (string)(int)$bits), $core)
		. str_replace('__M__', gv_strong_json(array('load' => $t['ex_loading'], 'wait' => $t['sc_wait'], 'swap' => $t['ex_switch'], 'wrong' => $t['sc_failed'], 'failed' => $t['sc_failed'],
			'expired' => $t['sc_expired'], 'nocookie' => $t['sc_nocookie'])), $tail);
	return gv_ct_shell($t, $t['sc_title'], '<p>' . $e($t['ex_sub']) . "</p>\n<div id=\"gv-w\" dir=\"ltr\"></div>\n<p id=\"gv-m\" role=\"status\" aria-live=\"polite\" hidden></p>\n"
		. '<div class="btns"><button type="button" class="alt" id="gv-o" hidden>' . $e($t['ex_other']) . '</button><button type="button" id="gv-n" hidden>' . $e($t['ex_retry']) . "</button></div>\n"
		. ($t['sc_help'] !== '' ? '<p class="hint" style="display:block">' . gv_captcha_help_text($t['sc_help']) . "</p>\n" : ''), $js, $script_nonce);
}

// Serve what gv_ct_plan decided. $asked: the type asked for. $rule_bits: the matched rule's own proof-of-work difficulty.
function gv_ct_serve(array $cfg, array $f, $log, array $ct, $asked, array $plan, $rule_bits, $degraded) {
	list($what, $fb) = $plan;
	if ($what === 'later') { gv_ct_headers(gv_page_status()); echo gv_ct_later_page(gv_ct_strings($cfg['strings'])); return; }
	if ($what === 'classic') {
		$pb = (int)$rule_bits > 0 ? (int)$rule_bits : max(0, min(24, (int)$cfg['challenge']['pow_bits']));
		gv_captcha_serve(gv_ct_cfg($cfg, 'classic'), $f, gv_captcha_pow_bits($cfg, $pb, $degraded), $degraded);
		return;
	}
	if (!gv_ct_is_ext($what)) {
		gv_strong_serve(gv_ct_cfg($cfg, $what), $f, $log, $rule_bits, $degraded, $fb === '' ? null : array(gv_ct_codes()[$asked], $fb));
		return;
	}
	$bits = max(0, min(24, (int)$rule_bits > 0 ? (int)$rule_bits : (int)$cfg['captcha']['pow_bits']));
	$nonce = gv_ct_nonce_make($cfg['secret'], $what, $f['ua'], !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '', $bits);
	$sn = bin2hex(random_bytes(12));
	$csp = gv_ct_csp($what, $sn);
	if (gv_app_marks() !== '') { $csp = str_replace('img-src data:', "img-src 'self' data:", $csp); }      // the mark of <noscript>; the one of the script is connect-src 'self'
	gv_ct_headers(gv_page_status(), $csp);
	echo gv_ct_ext_page($what, $nonce, $bits, explode('.', $nonce)[3], $ct['keys'][$what]['site'], gv_ct_strings($cfg['strings']), $sn);
}

// --------------------------------------------------------------------------
// The answer of a service page
// --------------------------------------------------------------------------

// Always ends the request. The order: signature, binding and age of our nonce; proof of work; ONE Redis round trip (single use of the
// nonce, counters); the limits; a free slot and the single use of the answer; only then the call. Statuses: 204 solved, 202 the page loads again and shows the
// built-in puzzle (or "later"), 422 not accepted, 410 expired, 403 refused, 429 too many.
// Log: cap = ok | wrong | fail | exp | inv | fb (reason CAPT_FB_*), cty = the service.
function gv_ct_handshake(array $cfg, array $f, array $st, array $ct, $t0, $log) {
	$secret = $cfg['secret'];
	$conn = null;
	$reply = function ($code, $act, $cap, $why = '') use (&$st, &$conn, $f, $t0, $log) {
		if ($conn !== null) { gv_finish($conn, $st); }
		$st['cap'] = $cap;
		if ($why !== '') { $st['rs'][] = $why; }
		gv_emit($f, $st, $act, 0, $t0, $log);
		if ($code === 429) { gv_send_429(); }
		elseif (!headers_sent()) { http_response_code($code); }
		exit;
	};
	list($state, $type, $issued, $id, $bits) = gv_ct_nonce_check($f['xgv'], $secret, $f['ua'], !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '');
	if ($type !== '') { $st['cty'] = $type; }
	if ($state === 'bad') { $reply(403, 'nonce_bad', 'inv'); }
	if ($state === 'exp') { $reply(410, 'nonce_bad', 'exp'); }
	if ($bits > 0 && !gv_pow_ok($f['xgv'], $f['xgvp'], $bits)) { $reply(403, 'pow_bad', 'inv'); }
	// The headless signals, for the log only: a service often finishes without a touch, and it judges the browser itself.
	$sig = gv_headless_parse($f['xgs']);
	if ($sig) { unset($sig['t'], $sig['i']); list($st['hs'], $st['hf']) = gv_headless_score($sig, gv_headless_weights($cfg), $f['ua'], 0); }
	$claim = $f['xga'] === 'script' || $f['xga'] === 'other';
	$answer = $claim ? '' : (string)@file_get_contents('php://input', false, null, 0, GV_CT_ANSWER_MAX + 1);
	if (!$claim && !preg_match('/^[\x21-\x7E]{10,' . GV_CT_ANSWER_MAX . '}$/', $answer)) { $reply(403, 'nonce_bad', 'inv'); }

	$code = gv_ct_codes()[$type];
	$window = $cfg['limits']['window'];
	$net = gv_mint_net($f, $cfg);
	$dev = gv_tok_from_cookies($f['cookies'], $secret, $cfg['token_ttl'], gv_observe_on($cfg))[1];
	$conn = gv_redis_connect($cfg['redis'], $log);
	$extra = array(array('GET', gv_key('allow:' . $f['ip'])), array('SET', gv_key('nonce:' . $id), '1', 'EX', (string)(GV_CT_EXT_TIME + 60), 'NX'), array('GET', gv_key('cxd:' . $code)));
	foreach (gv_ct_short_keys($f, $cfg, $dev) as $k) { $extra[] = array('GET', $k); }
	$counts = gv_bump_many($conn, array(
		array(gv_key('riu:' . md5($f['ipn'] . '|' . substr(md5((string)$f['ua']), 0, 12))), $window),
		array(gv_key('ri:' . $f['ipn']), $window),
		$claim ? array(gv_key('cxb:' . $net), 3600) : array(gv_key('cxt:' . $net), (int)$cfg['captcha']['ip_window']),
	), $extra, $reads);
	$st['ciu'] = $counts[0];
	$st['ci'] = $counts[1];
	$allowed = ($reads[0] === '1');
	if ($reads[1] === null) { $reply(403, 'nonce_replay', 'fail'); }
	// Without a confirmed claim (Redis down) nothing is sent anywhere: the page loads again and gets the built-in puzzle.
	if ($reads[1] !== 'OK') { $reply(202, 'challenge', 'fb', 'CAPT_FB_DOWN'); }
	// What one visitor can bring about alone is worth one short pass: its browser gets a ticket for one puzzle. Over the limit of short
	// passes of this address or device the ticket says "try again later".
	$short = function () use ($cfg, $f, $secret, $code, $id, $allowed, $reads) {
		$over = !$allowed && gv_ct_short_over($cfg, array_slice($reads, 3));
		gv_ct_ticket_cookie($cfg, gv_ct_ticket_make($secret, $code, $over ? 'x' : 'b', $id, $f['ua'], $f['ip']), $over ? GV_CT_LATER_TTL : GV_CT_TICKET_TTL, $f['https']);
		return $over ? 'CAPT_FB_LIMIT' : '';
	};
	if ($claim) {                                 // anybody can say this
		if ($counts[2] <= (int)$cfg['captcha']['fallback_max']) { gv_bump($conn, gv_key('cxs:' . $code), 3600); }      // for the panel's alert: no single address fills it
		$reply(202, 'challenge', 'fb', $short() ?: 'CAPT_FB_BROWSER');
	}
	if ($counts[2] > (int)$cfg['captcha']['ip_budget'] && !$allowed) { $reply(429, '429', 'fail', 'CAPT_BUDGET'); }
	if (!isset($ct['on'][$type]) || is_string($reads[2])) { $reply(202, 'challenge', 'fb', 'CAPT_FB_DOWN'); }
	// A free slot among the calls under way (all services and all workers together); one older than ten seconds was left behind. And the
	// answer itself: once, whatever nonce it comes with.
	$slots = gv_key('cxn');
	$now = microtime(true);
	$r = gv_redis_pipeline($conn, array(array('ZREMRANGEBYSCORE', $slots, '-inf', sprintf('%.3f', $now - 10)), array('ZADD', $slots, sprintf('%.3f', $now), $id),
		array('ZCARD', $slots), array('EXPIRE', $slots, '60')));
	if (!is_array($r) || !is_int($r[2]) || $r[2] > (int)$cfg['captcha']['ext_calls']) {
		gv_redis_cmd($conn, array('ZREM', $slots, $id));
		$reply(202, 'challenge', 'fb', $short() ?: 'CAPT_FB_BUSY');
	}
	if (gv_redis_cmd($conn, array('SET', gv_key('cxa:' . substr(hash('sha256', $code . '|' . $answer), 0, 32)), '1', 'EX', '3600', 'NX')) !== 'OK') {
		gv_redis_cmd($conn, array('ZREM', $slots, $id));
		$reply(403, 'nonce_replay', 'fail');
	}
	list($res, $why) = gv_ct_verify($type, $ct['keys'][$type], $answer, array($id, $issued));
	gv_redis_cmd($conn, array('ZREM', $slots, $id));
	if ($res === 'fail') {
		$reply(422, 'nonce_bad', 'wrong', strncmp($why, 'hostname', 8) === 0 ? 'CAPT_HOST' : '');
	}
	if ($res !== 'ok') {
		// A reply that cannot be used may be the service's way to refuse one odd answer. It counts as "down" for everybody only when it happens to
		// GV_CT_ODD_NETS networks within the pause time; until then this visitor alone gets the short fallback.
		$odd = false;
		if ($res === 'down' && gv_ct_odd_reply($why)) {
			$k = gv_key('cxw:' . $code);
			$r = gv_redis_pipeline($conn, array(array('SADD', $k, $net), array('SCARD', $k), array('EXPIRE', $k, (string)(60 * (int)$cfg['captcha']['ext_pause']))));
			$odd = is_array($r) && is_int($r[1]) && $r[1] < GV_CT_ODD_NETS;
		}
		$limit = '';
		if ($odd) { $limit = $short(); }
		else { gv_ct_paused($conn, $type, $res, $why, $cfg); }
		$reply(202, 'challenge', 'fb', $limit ?: array('down' => 'CAPT_FB_DOWN', 'quota' => 'CAPT_FB_QUOTA', 'keys' => 'CAPT_FB_KEYS')[$res]);
	}
	$group = gv_group_id($f);
	$n = gv_bump_many($conn, array(array(gv_key('mint:' . $net), $window), array(gv_key('cs:' . $group), 3600)));
	if ($n[0] > (int)$cfg['limits']['mint'] && !$allowed && !empty($cfg['enforce']['ratelimit'])) {
		gv_redis_cmd($conn, array('DECR', gv_key('mint:' . $net)));
		$reply(429, 'mint_limited', 'ok');
	}
	$del = array('DEL');
	if ((int)$cfg['captcha']['escalate_score'] > 0) { $del[] = gv_cesc_key($f); }
	if (gv_ignored_on($cfg)) { $del[] = gv_ignored_key($f); }
	if (isset($del[1])) { gv_redis_cmd($conn, $del); }
	if (gv_group_over($n[1] - 1, $cfg)) { gv_redis_cmd($conn, array('SET', gv_key('capscale:' . $group), gv_group_record($f, $n[1], $cfg), 'EX', '3600')); }
	if ($cfg['allowance']['mode'] === 'on') {                              // the reading allowance (guard/allowance.php)
		require_once __DIR__ . '/allowance.php';
		gv_al_solved($conn, $f, gv_ct_dev($secret, $dev, $id, true), time(), $cfg);
	}
	gv_ct_issue($cfg, $f, $st, $type, '', $id, true);
	$st['ct'] = max(0, (int)round((gv_strong_now_ms() - $issued) / 1000));
	$reply(204, 'token_issued', 'ok');
}

// A service does not work: it is not called for captcha.ext_pause minutes, and the panel raises an alert (kept a day).
function gv_ct_paused($conn, $type, $res, $why, array $cfg) {
	$code = gv_ct_codes()[$type];
	gv_redis_cmd($conn, array('SET', gv_key('cxd:' . $code), $res, 'EX', (string)(60 * (int)$cfg['captcha']['ext_pause'])));
	gv_redis_cmd($conn, array('SET', gv_key('cxe:' . $code), (string)json_encode(array('r' => $res, 'why' => substr((string)$why, 0, 120), 't' => time())), 'EX', '86400'));
	gv_errlog('captcha_service', $type . ' ' . $res . ': ' . substr((string)$why, 0, 120));
}
