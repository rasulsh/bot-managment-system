<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// CAPTCHA types (2026.12.39): the page of that name (views/captcha.php), the keys of the outside services, their real test, the
// reachability page, the numbers per type and per rule, and the list "Solved it and carried on like a bot". What a type is, and which one
// a visitor gets, is decided by guard/captypes.php; nothing here repeats it.
//
// Secrets: guard/captcha.keys.php only. The page says whether a secret is stored and never shows it, the audit log gets "changed".

require_once __DIR__ . '/../guard/captypes.php';

define('GP_CT_DAYS', 7);                 // the numbers and the list cover this many days
define('GP_CT_ROWS', 400000);            // CAPTCHA rows read at most
define('GP_CT_CARRIED_TTL', 1800);       // the list is counted again by the index job after this long
define('GP_CT_CARRIED_MAX', 100);
define('GP_CT_SAME', 3);                 // this many listed devices with one browser on one network are one group
define('GP_CT_REACH_KEEP', 60);

define('GP_CT_KNOWN', 30);                // a type solved in this many days is not given to that client again (2026.12.40)

// The settings this page owns: the Settings page has no field for them.
function gp_ct_page_keys() { return array_merge(array('captcha.default', 'panel.captcha_order'), array_map(function ($t) { return 'captcha.on_' . $t; }, array_keys(gv_ct_codes()))); }

function gp_ct_ext() { return array('arcaptcha', 'turnstile', 'recaptcha'); }
function gp_ct_label($type) { return gp_t('ct_t_' . $type); }
function gp_ct_state($cfg = null) { return gv_ct_state($cfg === null ? gp_cfg() : $cfg); }

// The types that can be chosen now: type => name. Empty while only one is in use.
function gp_ct_choices($st = null) {
	$st = $st === null ? gp_ct_state() : $st;
	if (!$st['multi']) { return array(); }
	$out = array();
	foreach (gv_ct_codes() as $t => $_) { if (isset($st['on'][$t])) { $out[$t] = gp_ct_label($t); } }
	return $out;
}
// Whether something names a type that cannot be used now: visitors then get the default.
function gp_ct_off($type) { return $type !== '' && !isset(gp_ct_choices()[$type]); }

// The order in which the next type is given, by the button and by Autopilot (2026.12.40, a setting): every type once.
function gp_ct_order($cfg = null) {
	$cfg = $cfg === null ? gp_cfg() : $cfg;
	$v = gp_overlay_validate('panel.captcha_order', $cfg['panel']['captcha_order'] ?? '');
	return array_values(array_unique(array_merge($v[0] && $v[1] !== '' ? explode(',', $v[1]) : array(), gp_ct_order_builtin())));
}
// The order posted with the types table (ord[type] = a place); a place given twice keeps the present order of the two.
function gp_ct_order_post($ord) {
	$now = array_flip(gp_ct_order());
	$l = array_keys($now);
	if (is_array($ord)) {
		usort($l, function ($a, $b) use ($ord, $now) {
			$p = function ($t) use ($ord, $now) { return is_string($ord[$t] ?? null) && ctype_digit($ord[$t]) ? (int)$ord[$t] : $now[$t] + 1; };
			return array($p($a), $now[$a]) <=> array($p($b), $now[$b]);
		});
	}
	return $l === gp_ct_order_builtin() ? '' : implode(',', $l);
}

// The type to give a client that solved these ones: the first usable one it has not solved ('' = there is none).
function gp_ct_next(array $solved, $st = null) {
	$c = gp_ct_choices($st);
	foreach (gp_ct_order() as $t) { if (isset($c[$t]) && !in_array($t, $solved, true)) { return $t; } }
	return '';
}

// What takes the place of an outside service for a client that solved these types: a built-in puzzle it has not solved, first the one that
// this site does not usually show, else 'later' (try again later). Never one it can already solve.
function gp_ct_else(array $solved) {
	$usual = (string)(gp_cfg()['captcha']['type'] ?? 'shapes');
	foreach ($usual === 'text' ? array('shapes', 'text') : array('text', 'shapes') as $t) { if (!in_array($t, $solved, true)) { return $t; } }
	return 'later';
}
function gp_ct_else_text($else) { return $else === 'later' ? gp_t('ct_else_later') : sprintf(gp_t('ct_else_puzzle'), gp_ct_label($else)); }
// The line under a choice of types for one client: what happens when an outside service does not load for it ('' while none is in use).
function gp_ct_else_note($identity) {
	return array_filter(array_keys(gp_ct_choices()), 'gv_ct_is_ext') ? '<p class="gp-help" data-ct-else>' . gp_e(gp_t('ct_else_of') . ' ' . gp_ct_else_text(gp_ct_else(gp_ct_solved_types($identity)))) . '</p>' : '';
}

// What a row of a solved CAPTCHA proves: its type, or the built-in puzzle that took the place of a service. Pure.
function gp_ct_solved_kind($cty, $cfb) { $p = substr((string)$cfb, 1, 1); return $p === 's' ? 'shapes' : ($p === 't' ? 'text' : (string)$cty); }

// The types that this device or address solved in the last days, from the search index and the counted list (none known without them).
function gp_ct_solved_types($identity, $now = null) {
	$identity = (string)$identity;
	if ($identity === '') { return array(); }
	$out = array();
	foreach (gp_ct_counted()['items'] ?? array() as $it) { if ((string)$it['who'] === $identity) { $out = array_fill_keys($it['types'], true); } }
	$lx = gp_lx_state();
	if (($lx['mode'] ?? '') === 'index') {
		try {
			$ip = filter_var($identity, FILTER_VALIDATE_IP) !== false;
			$id = $ip ? $lx['db']->val('SELECT ip_id FROM ips WHERE ip = ?', array($identity)) : $identity;
			if ($id !== null && $id !== false && gp_lx_has_cty($lx['db'])) {
				$from = (($now === null ? time() : (int)$now) - GP_CT_KNOWN * 86400) * 1000;
				foreach ($lx['db']->all('SELECT DISTINCT cty, cfb FROM requests WHERE ' . ($ip ? 'ip_id' : 'dev') . " = ? AND ts >= ? AND cap = 'ok' AND cty IS NOT NULL", array($ip ? (int)$id : $id, $from)) as $r) { $out[gp_ct_solved_kind($r['cty'], $r['cfb'])] = true; }
			}
		} catch (\Throwable $e) { gv_errlog('captcha_solved', $e->getMessage()); }
	}
	return array_map('strval', array_keys($out));
}

// ------------------------------------------------------------------ switching types on and off

// $_POST of the types table: default, on[] . Returns array(ok, message). An outside service needs keys that passed the test.
function gp_ct_save(array $post, $actor, $ip) {
	$codes = gv_ct_codes();
	$on = array();
	foreach (is_array($post['on'] ?? null) ? $post['on'] : array() as $t) { if (is_string($t) && isset($codes[$t])) { $on[$t] = true; } }
	$def = is_string($post['default'] ?? null) && isset($codes[$post['default']]) ? $post['default'] : '';
	if ($def === '') { return array(false, gp_t('err_generic')); }
	$on[$def] = true;
	$keys = gv_ct_keys_read();
	foreach (gp_ct_ext() as $t) { if (isset($on[$t]) && !(isset($keys[$t]) && gv_ct_keys_ready($keys[$t]))) { return array(false, sprintf(gp_t('ct_err_untested'), gp_ct_label($t))); } }
	if (gv_ct_is_ext($def)) { $new = array('captcha.default' => $def); }
	else { $new = array('captcha.default' => '', 'captcha.mode' => $def === 'classic' ? 'classic' : 'strong') + ($def === 'classic' ? array() : array('captcha.type' => $def)); }
	foreach ($codes as $t => $_) { $new['captcha.on_' . $t] = isset($on[$t]); }
	if (isset($post['ord'])) { $new['panel.captcha_order'] = gp_ct_order_post($post['ord']); }
	$r = gp_config_save($new, $actor, $ip);
	if (!$r['ok']) { return array(false, gp_t('err_generic') . ' ' . implode(', ', array_map(function ($k, $c) { return $k . ' (' . $c . ')'; }, array_keys($r['errors']), $r['errors']))); }
	return array(true, gp_t($r['applied'] ? 'ct_saved' : 'ct_same'));
}

// ------------------------------------------------------------------ the keys

// Change the keys file under a lock. $fn gets the keys by reference and returns false to write nothing.
function gp_ct_keys_change(callable $fn) {
	$path = gv_ct_keys_path();
	$old = umask(0077);
	$lock = @fopen($path . '.lock', 'c');
	umask($old);
	if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) { fclose($lock); } return false; }
	try {
		$keys = gv_ct_keys_read();
		if ($fn($keys) === false) { return false; }
		$tmp = $path . '.tmp' . bin2hex(random_bytes(4));
		$old = umask(0077);
		$ok = @file_put_contents($tmp, gv_ct_keys_text($keys)) !== false;
		umask($old);
		if (!$ok || !@rename($tmp, $path)) { @unlink($tmp); return false; }
		return true;
	} finally { flock($lock, LOCK_UN); fclose($lock); }
}

// The host names typed into the form, or null when one is not a name. A full address is cut to its name.
function gp_ct_hosts($text) {
	$out = array();
	foreach (preg_split('/[\s,;]+/', strtolower((string)$text), -1, PREG_SPLIT_NO_EMPTY) as $h) {
		$h = preg_replace('~^https?://|[:/].*$~', '', $h);
		if (!gv_ct_host_ok($h)) { return null; }
		$out[$h] = true;
	}
	return count($out) <= 20 ? array_keys($out) : null;
}
function gp_ct_this_host() {
	$h = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
	$h = strncmp($h, 'www.', 4) === 0 ? substr($h, 4) : $h;
	return gv_ct_host_ok($h) ? $h : '';
}

// Store the keys of one service. An empty secret keeps the stored one. New keys have to pass the test again before the type is used.
function gp_ct_keys_save($type, array $post, $actor, $ip) {
	if (!in_array($type, gp_ct_ext(), true)) { return array(false, gp_t('err_generic')); }
	$s = function ($k) use ($post) { return is_string($post[$k] ?? null) ? trim($post[$k]) : ''; };
	$site = $s('site'); $secret = $s('secret'); $hosts = gp_ct_hosts($s('hosts'));
	if (!gv_ct_key_ok($site)) { return array(false, gp_t('ct_err_site')); }
	if ($secret !== '' && !gv_ct_key_ok($secret)) { return array(false, gp_t('ct_err_secret')); }
	if ($hosts === null || !$hosts) { return array(false, gp_t('ct_err_hosts')); }
	$why = ''; $same = false;
	$ok = gp_ct_keys_change(function (&$keys) use ($type, $site, $secret, $hosts, &$why, &$same) {
		$k = $keys[$type] ?? array('site' => '', 'secret' => '', 'hosts' => array(), 'ok' => 0);
		if ($secret === '' && $k['secret'] === '') { $why = 'ct_err_secret'; return false; }
		$new = array('site' => $site, 'secret' => $secret === '' ? $k['secret'] : $secret, 'hosts' => $hosts, 'ok' => $k['ok']);
		$same = $new === $k;
		if ($new['site'] !== $k['site'] || $new['secret'] !== $k['secret'] || $new['hosts'] !== $k['hosts']) { $new['ok'] = 0; }
		$keys[$type] = $new;
		return true;
	});
	if (!$ok) { return array(false, $why !== '' ? gp_t($why) : sprintf(gp_t('ct_err_write'), gv_ct_keys_path())); }
	if ($same) { return array(true, gp_t('ct_same')); }
	gp_audit_append(array('event' => 'captcha_keys', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => $type, 'old' => null, 'new' => array('site' => $site, 'secret' => $secret === '' ? 'kept' : 'changed', 'hosts' => $hosts)));
	return array(true, sprintf(gp_t('ct_keys_saved'), gp_ct_label($type)));
}

function gp_ct_keys_remove($type, $actor, $ip) {
	if (!in_array($type, gp_ct_ext(), true) || !gp_ct_keys_change(function (&$keys) use ($type) { unset($keys[$type]); return true; })) { return array(false, gp_t('err_generic')); }
	gp_audit_append(array('event' => 'captcha_keys', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => $type, 'old' => null, 'new' => array('removed' => true)));
	return array(true, sprintf(gp_t('ct_keys_removed'), gp_ct_label($type)));
}

// ------------------------------------------------------------------ "Try it" for an outside service: the real test of its keys

// The page: what a visitor sees, on this host name, with the same script, policy and binding. Its answer goes to this panel.
function gp_ct_try_page($type, array $k, $ua, $csrf) {
	$t = gv_ct_strings(gp_cfg()['strings']);
	$nonce = gv_ct_nonce_make(gp_try_secret(gp_cfg()), $type, (string)$ua, '', 0);
	$sn = bin2hex(random_bytes(12));
	$back = 'index.php?r=captcha#ct-' . $type;
	$js = gv_ct_widget_js($type, array('site' => $k['site'], 'cdata' => explode('.', $nonce)[3], 'lang' => $t['sc_dir'] === 'rtl' ? 'fa' : 'en')) . "\n"
		. "(function () {\n\tvar P = " . gv_strong_json(array('csrf' => (string)$csrf, 'type' => $type, 'nonce' => $nonce, 'back' => $back, 'gone' => gp_t('ct_try_gone'), 'wait' => $t['sc_wait'], 'load' => $t['ex_loading'], 'err' => gp_t('ct_try_err'), 'said' => gp_t('ct_try_said'), 'again' => gp_t('ct_try_again')))
		. ";\n" . <<<'JS'
	var m = document.getElementById('gv-m');
	function say(x) { m.textContent = x; m.hidden = false; }
	// Not accepted: what the service replied, as text, on this page only.
	function failed(x) {
		var b = document.getElementById('gv-f'), add = function (tag, t) { var e = document.createElement(tag); e.textContent = t; b.appendChild(e); return e; };
		m.hidden = true; document.getElementById('gv-w').hidden = true;
		add('p', x.msg).className = 'e';
		if (x.hint) { add('p', x.hint).id = 'gv-hint'; }
		if (x.reply.length) { add('p', P.said); var l = add('pre', x.reply.join('\n')); l.id = 'gv-reply'; l.style.cssText = 'white-space:pre-wrap;overflow-wrap:anywhere;font-size:.85rem;border:1px solid var(--line);border-radius:8px;padding:.6rem;margin:0 0 1rem'; }
		add('button', P.again).onclick = function () { location.reload(); };
		b.hidden = false; b.focus();
	}
	say(P.load);
	gvService(document.getElementById('gv-w'), function (a) {
		say(P.wait);
		fetch('index.php?r=captcha_try', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'},
			body: 'csrf=' + encodeURIComponent(P.csrf) + '&type=' + P.type + '&nonce=' + encodeURIComponent(P.nonce) + '&answer=' + encodeURIComponent(a)})
			.then(function (r) { if (!/json/.test(r.headers.get('Content-Type') || '')) { location.href = P.back; return; } return r.json().then(failed); }).catch(function () { say(P.gone); });
	}, function () { say(P.gone); }, function (s) { if (s === 'drawn') { m.hidden = true; } else { say(P.err); } });
})();
JS;
	$body = '<p>' . gp_e($t['ex_sub']) . "</p>\n<div id=\"gv-w\" dir=\"ltr\"></div>\n<p id=\"gv-m\" role=\"status\" aria-live=\"polite\" dir=\"auto\" hidden></p>\n<div id=\"gv-f\" role=\"alert\" tabindex=\"-1\" dir=\"ltr\" style=\"text-align:left;outline:none\" hidden></div>\n"
		. '<p class="hint" style="display:block" dir="ltr">' . gp_e(sprintf(gp_t('ct_try_note'), gp_ct_label($type))) . ' <a href="' . gp_e($back) . '" style="color:inherit">' . gp_e(gp_t('ct_try_back')) . "</a></p>\n";
	return array(gv_ct_csp($type, $sn), gv_ct_shell($t, $t['sc_title'], $body, $js, $sn));
}

// Whether a text of the service holds a value we sent (the token, the site key, the secret key), whole or a piece of 8 characters. Pure.
function gp_ct_holds($text, array $ours) {
	foreach (array($text, rawurldecode($text)) as $t) {
		foreach ($ours as $o) {
			$o = (string)$o; $w = min(8, strlen($o));
			for ($i = 0; $w > 0 && $i + $w <= strlen($o); $i++) { if (stripos($t, substr($o, $i, $w)) !== false) { return true; } }
		}
	}
	return false;
}

// What a service replied, for the administrator who tests its keys: the HTTP status and the JSON fields, a line each, shortened, without the
// values we sent. Never stored: not in a log, a cookie, the audit log or an export. $r: of gv_ct_post(). Plain text; the page escapes it. Pure.
function gp_ct_reply_lines(array $r, array $ours) {
	if ($r[3] !== '') { return array(sprintf(gp_t('ct_reply_none'), $r[3])); }
	$out = array('HTTP ' . (int)$r[0]);
	$j = json_decode($r[1], true, 16);
	if (!is_array($j)) { $out[] = sprintf(gp_t('ct_reply_nojson'), gp_num(strlen($r[1]))); return $out; }
	$clean = function ($s, $max) use ($ours) {
		$s = (string)preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($s, 0, 2000));      // no half character at the cut
		if (gp_ct_holds($s, $ours)) { return gp_t('ct_reply_gone'); }
		return gp_flash_cut(trim((string)preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', $s)), $max);
	};
	$walk = function (array $a, $pre, $deep) use (&$walk, &$out, $clean) {
		foreach ($a as $k => $v) {
			if (count($out) > 12) { $out[] = '...'; return false; }
			$name = $pre . $clean((string)$k, 40);
			if (is_array($v) && $v && $deep < 3) { if (!$walk($v, $name . '.', $deep + 1)) { return false; } continue; }
			// A field with the name of something we sent is not shown, whatever it holds.
			if (preg_match('/secret|site[_-]?key|token|challenge_id|^response$/i', (string)$k)) { $v = gp_t('ct_reply_gone'); }
			else { $v = is_string($v) ? '"' . $clean($v, 120) . '"' : $clean((string)json_encode($v), 120); }
			$out[] = $name . ': ' . $v;
		}
		return true;
	};
	$walk($j, '', 0);
	return $out;
}

// The answer of that page. A pass marks exactly these keys as tested. Returns array(ok, message[, lines of the reply, what to check]).
function gp_ct_try_check($type, $nonce, $answer, $ua, $actor, $ip) {
	$keys = gv_ct_keys_read();
	$k = $keys[$type] ?? null;
	if ($k === null || $k['site'] === '' || $k['secret'] === '') { return array(false, gp_t('ct_err_nokeys')); }
	list($state, $nt, $issued, $id) = gv_ct_nonce_check((string)$nonce, gp_try_secret(gp_cfg()), (string)$ua, '');
	if ($state !== 'ok' || $nt !== $type) { return array(false, gp_t('try_res_expired')); }
	if (!is_string($answer) || !preg_match('/^[\x21-\x7E]{10,' . GV_CT_ANSWER_MAX . '}$/', $answer)) { return array(false, gp_t('ct_try_err')); }
	list($res, $why, $ms, $reply) = gv_ct_verify($type, $k, $answer, array($id, $issued));
	$name = gp_ct_label($type);
	if ($res !== 'ok') {
		$ours = array($answer, $k['site'], $k['secret']);
		$hint = $why === 'not_solved' ? sprintf(gp_t($type === 'arcaptcha' ? 'ct_try_hint_arc' : 'ct_try_hint'), implode(', ', $k['hosts'])) : '';
		return array(false, sprintf(gp_t('ct_try_' . $res), $name, $why === '' ? '-' : (gp_ct_holds($why, $ours) ? gp_t('ct_reply_gone') : $why)), gp_ct_reply_lines($reply, $ours), $hint);
	}
	$now = time();
	$ok = gp_ct_keys_change(function (&$keys) use ($type, $k, $now) {
		if (($keys[$type] ?? null) !== $k) { return false; }              // changed while the test ran
		$keys[$type]['ok'] = $now;
		return true;
	});
	if (!$ok) { return array(false, sprintf(gp_t('ct_err_write'), gv_ct_keys_path())); }
	if (!$k['ok']) { gp_audit_append(array('event' => 'captcha_keys', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => $type, 'old' => null, 'new' => array('tested' => true))); }
	return array(true, sprintf(gp_t('ct_try_ok'), $name, gp_num($ms)));
}

// ------------------------------------------------------------------ reachability

// The addresses a visitor's browser loads: id => array(type, url).
function gp_ct_reach_scripts() {
	$out = array();
	foreach (gp_ct_ext() as $t) { foreach (gv_ct_adapter($t)['scripts'] as $i => $u) { $out[$t . $i] = array($t, str_replace('__HL__', 'fa', $u)); } }
	return $out;
}

// A page with one script on it, shown in a frame without rights to the panel (sandbox), under the policy visitors get. It tells the page
// around it when the script had loaded and the service was ready.
function gp_ct_reach_frame($id) {
	$s = gp_ct_reach_scripts()[$id] ?? null;
	if ($s === null) { return null; }
	$sn = bin2hex(random_bytes(12));
	$csp = str_replace("frame-ancestors 'self'", "frame-ancestors 'self'; sandbox allow-scripts", gv_ct_csp($s[0], $sn));
	$js = '(function () { var U = ' . gv_strong_json(array('id' => $id, 'u' => $s[1], 'g' => array('turnstile' => 'turnstile', 'recaptcha' => 'grecaptcha', 'arcaptcha' => 'arcaptcha')[$s[0]])) . ";\n" . <<<'JS'
	var t0 = Date.now(), over = false;
	function say(ok) { if (!over) { over = true; parent.postMessage({ct: U.id, ok: ok, ms: Date.now() - t0}, '*'); } }
	var s = document.createElement('script'); s.src = U.u; s.async = true;
	s.onload = function () { (function wait() { var g = window[U.g]; if (g && g.render) { say(true); } else if (!over) { setTimeout(wait, 50); } })(); };
	s.onerror = function () { say(false); };
	setTimeout(function () { say(false); }, 15000);
	document.head.appendChild(s);
})();
JS;
	return array($csp, "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>-</title></head><body><script nonce=\"$sn\">\n$js\n</script></body></html>\n");
}

// From this server: one call to the address that checks answers, with an answer that is none. Any JSON means it was reached.
function gp_ct_reach_server($type) {
	$u = gv_ct_adapter($type)['verify'];
	$json = $type === 'arcaptcha';
	$r = gv_ct_post($u, $json ? '{"challenge_id":"reachability-test","site_key":"0000000000","secret_key":"0"}' : 'secret=reachability-test&response=reachability-test', $json ? 'application/json' : 'application/x-www-form-urlencoded');
	$ok = $r[3] === '' && is_array(json_decode($r[1], true));
	return array('ok' => $ok, 'ms' => $r[2], 'why' => $ok ? '' : ($r[3] !== '' ? $r[3] : 'http ' . $r[0]));
}

function gp_ct_reach_list() { $d = gp_derived_read('captcha-reach'); return is_array($d['l'] ?? null) ? $d['l'] : array(); }

// Keep one test: t, net, by ('browser' | 'server'), r: id => array(ok, ms). $r comes from the browser and is checked here.
function gp_ct_reach_add($by, array $r, $ip, $now = null) {
	$ids = $by === 'server' ? array_flip(gp_ct_ext()) : gp_ct_reach_scripts();
	$clean = array();
	foreach ($r as $id => $x) { if (isset($ids[$id]) && is_array($x)) { $clean[$id] = array(!empty($x[0]), max(0, min(60000, (int)($x[1] ?? 0)))); } }
	if (!$clean) { return false; }
	$net = '';
	if ($by !== 'server') { $asn = (int)gv_geo_asn($ip, true); $net = $asn > 0 ? gp_net_name($asn) : (string)$ip; }
	$l = gp_ct_reach_list();
	array_unshift($l, array('t' => $now === null ? time() : (int)$now, 'by' => $by === 'server' ? 'server' : 'browser', 'net' => $net, 'r' => $clean));
	return gp_derived_write('captcha-reach', array('l' => array_slice($l, 0, GP_CT_REACH_KEEP)));
}

// ------------------------------------------------------------------ the numbers

function gp_ct_median(array $n) { sort($n); $c = count($n); return $c ? ($c % 2 ? $n[intdiv($c, 2)] : ($n[$c / 2 - 1] + $n[$c / 2]) / 2) : null; }

// array('types' => type => counts, 'rules' => rule id or 'override' or '' (settings) => type => counts, 'capped'), counts: shown, solved,
// failed, fb (shown the built-in puzzle, or "later", in its place), fb_ok (of those, solved), sec (median seconds of a solve).
// A solve does not say which rule asked: it belongs to what that browser on that address was shown last.
function gp_ct_stats($db, $now, $days = GP_CT_DAYS) {
	$new = array('shown' => 0, 'solved' => 0, 'failed' => 0, 'fb' => 0, 'fb_ok' => 0, 'sec' => array());
	$out = array('types' => array(), 'rules' => array(), 'capped' => false);
	if (!gp_lx_has_cty($db)) { return $out; }
	$last = array(); $n = 0;
	foreach ($db->each('SELECT ip_id, ua_id, rs, cap, cty, cfb, ct FROM requests WHERE cty IS NOT NULL AND ts >= ? ORDER BY ts LIMIT ' . GP_CT_ROWS, array(($now - $days * 86400) * 1000)) as $r) {
		$n++;
		$t = (string)$r['cty']; $cap = (string)$r['cap']; $fb = (string)$r['cfb'] !== '';
		$who = $r['ip_id'] . ':' . $r['ua_id'] . ':' . $t;
		if ($cap === 'show' || $cap === 'esc' || $cap === 'later') {
			$by = preg_match('/\x1fRULE:([^\x1f]+)\x1f/', (string)$r['rs'], $m) ? $m[1] : (strpos((string)$r['rs'], "\x1fOVR_CAPTCHA\x1f") !== false ? 'override' : '');
			if (count($last) > 200000) { $last = array(); }
			$last[$who] = $by;
			$k = $fb || $cap === 'later' ? 'fb' : 'shown';
		} elseif ($cap === 'ok') { $k = $fb ? 'fb_ok' : 'solved'; }
		elseif (in_array($cap, array('wrong', 'fail', 'inv'), true)) { $k = 'failed'; }
		else { continue; }
		foreach (array(array('types', $t, null), array('rules', $last[$who] ?? '', $t)) as $p) {
			if ($p[2] === null) { $c = &$out['types'][$t]; } else { $c = &$out['rules'][$p[1]][$t]; }
			if ($c === null) { $c = $new; }
			$c[$k]++;
			if ($k === 'solved' && $r['ct'] !== null && count($c['sec']) < 20000) { $c['sec'][] = (int)$r['ct']; }
			unset($c);
		}
	}
	$out['capped'] = $n >= GP_CT_ROWS;
	foreach ($out['types'] as $t => $c) { $out['types'][$t]['sec'] = gp_ct_median($c['sec']); }
	foreach ($out['rules'] as $r => $ts) { foreach ($ts as $t => $c) { $out['rules'][$r][$t]['sec'] = gp_ct_median($c['sec']); } }
	return $out;
}

// ------------------------------------------------------------------ is a solved CAPTCHA still a sign of a person?

// The type this client is asked for now, by a temporary override or by an access rule about it ('' = none in particular): its solves of
// other types then say nothing. A rule for every visitor of a page is not about this client. Paths are not looked at.
function gp_ct_asked(array $rules, $dev, $ip, $ua, $asn, $cc, $now, $st = null) {
	$st = $st === null ? gp_ct_state() : $st;
	if (!$st['multi']) { return ''; }
	$conn = ($dev !== '' || $ip !== '') ? gp_redis() : null;
	if ($conn) {
		$v = array(null, null);
		foreach (array($dev, $ip) as $i => $id) { if ((string)$id !== '') { $v[$i] = gv_r_get($conn, gv_key('chal:' . $id)); } }
		$t = gv_ct_named($st, gv_ct_override_type($v[0], $v[1]));
		if ($t !== '') { return $t; }
	}
	foreach ($rules as $r) {
		if (($r['action'] ?? '') !== 'captcha' || ($r['mode'] ?? '') !== 'enforce' || !gv_rule_live($r, $now) || (empty($r['ua']) && empty($r['asn']) && empty($r['country']))) { continue; }
		$t = gv_ct_named($st, (string)($r['captcha_type'] ?? ''));
		if ($t === '') { continue; }
		unset($r['path']);
		if ($ua instanceof \Closure) { $ua = $ua(); }
		if (gv_rule_matches($r, array('ua' => (string)$ua, 'path' => '/', 'asn' => (int)$asn, 'cc' => (string)$cc))) { return $t; }
	}
	return '';
}

// SQL over requests r: this request held a solved CAPTCHA that counts. $asked: the type the client is asked for. A pass the browser got by
// saying "it does not load" (flag b) never counts for a named type.
function gp_ct_solved_sql($asked) {
	if ($asked === '') { return "COALESCE(r.tl, '') = 'c'"; }
	$c = gv_ct_codes()[$asked];
	return "((',' || COALESCE(r.tt, '') || ',') LIKE '%,$c,%' OR (',' || COALESCE(r.tt, '') || ',') LIKE '%,{$c}f%')";
}
function gp_ct_solved_tt($asked, $tt) { $c = gv_ct_codes()[$asked]; return (bool)array_intersect(array($c, $c . 'fs', $c . 'ft'), explode(',', (string)$tt)); }

// ------------------------------------------------------------------ solved it and carried on like a bot

// Clients and groups that solved a type in the last days and then opened far more different product pages than people do (Autopilot's own
// limits, gp_ap_people). $people: that limit; $set: confirmed customers (gp_marks_set). Items have the shape of Autopilot's.
// 2026.12.40: what counts is what they read after they first solved the newest of the types they solved, on one day or in the week;
// 'types' covers GP_CT_KNOWN days, and 'second' is the time that newest type was first solved when there are two or more (0 = one type), by
// any device it is about. $since: only who was over the limit since then (Autopilot); 'members' are then the devices of a group, one item each.
function gp_ct_carried($db, array $people, array $set, array $groups, array $rules, $now, $since = 0) {
	$out = array();
	$limit = (int)$people['limit']; $week = (int)$people['week_limit'];
	if ($limit <= 0 || !gp_lx_has_cty($db)) { return $out; }
	$st = gp_ct_state();
	$sec = array(gp_product_section(), gp_category_section());
	$from = ($now - GP_CT_DAYS * 86400) * 1000;
	$to = ($now + ($since ? 0 : 86400)) * 1000;
	// When each device, address and browser on a network first solved each type, and with which request.
	$hist = array('dev' => array(), 'ip' => array(), 'net' => array(), 'cc' => array());
	foreach ($db->each("SELECT dev, ip_id, ua_id, asn, cc, cty, cfb, MIN(ts) AS t, MIN(id) AS i FROM requests WHERE cty IS NOT NULL AND ts >= ? AND ts < ? AND cap = 'ok' AND dev IS NOT NULL GROUP BY dev, ip_id, ua_id, asn, cc, cty, cfb",
		array(($now - GP_CT_KNOWN * 86400) * 1000, $to)) as $r) {
		$t = gp_ct_solved_kind($r['cty'], $r['cfb']);
		if (!isset(gv_ct_codes()[$t])) { continue; }
		$d = (string)$r['dev']; $x = array(intdiv((int)$r['t'], 1000), (int)$r['i']);
		$hist['dev'][$d][$t] = min($hist['dev'][$d][$t] ?? $x, $x);
		foreach (array('ip' => $r['ip_id'], 'net' => $r['ua_id'] . ':' . (int)$r['asn'], 'cc' => $r['ua_id'] . ':' . $r['cc']) as $k => $v) { $hist[$k][$v][$d] = true; }
	}
	$second = function (array $devs) use ($hist) {
		$s = 0;
		foreach ($devs as $d) { $h = $hist['dev'][(string)$d] ?? array(); if (count($h) > 1) { $s = max($s, max(array_column($h, 0))); } }
		return $s;
	};
	$hold = function (array $types, array $devs) use ($hist, $second) {              // the same for several devices taken as one
		$h = array();
		foreach ($devs as $d) { foreach ($hist['dev'][(string)$d] ?? array() as $t => $x) { $h[$t] = min($h[$t] ?? $x[0], $x[0]); } }
		return max($second($devs), count($types) > 1 && $h ? max($h) : 0);
	};
	// More than people read, on one day or in the week: array(pages, week (bool)) or null. $days: day => pages.
	$much = function (array $days, $last) use ($limit, $week, $since) {
		$top = 0; $all = array();
		foreach ($days as $day => $p) { if ($day >= intdiv((int)$since, 86400)) { $top = max($top, count($p)); } $all += $p; }
		if ($last < $since) { return null; }
		return $top > $limit ? array($top, false) : (count($all) > $week ? array(count($all), true) : null);
	};
	$solvers = array();
	foreach ($db->each("SELECT dev, ip_id, ua_id, asn, cc, cty, cfb, id FROM requests WHERE cty IS NOT NULL AND ts >= ? AND ts < ? AND cap = 'ok' AND dev IS NOT NULL ORDER BY ts LIMIT 100000", array($from, $to)) as $r) {
		$d = (string)$r['dev'];
		if (!isset($solvers[$d])) { $solvers[$d] = array('ip_id' => (int)$r['ip_id'], 'ua_id' => (int)$r['ua_id'], 'asn' => (int)$r['asn'], 'cc' => (string)$r['cc'], 'first' => (int)$r['id'], 'types' => array_fill_keys(array_keys($hist['dev'][$d] ?? array()), true)); }
	}
	foreach ($solvers as $d => $s) { $solvers[$d]['first'] = max(array_merge(array($s['first']), array_column($hist['dev'][$d] ?? array(), 1))); }
	$ip_of = function ($id) use ($db) { return (string)$db->val('SELECT ip FROM ips WHERE ip_id = ?', array((int)$id)); };
	$ua_of = function ($id) use ($db) { return (string)$db->val('SELECT ua FROM ua WHERE ua_id = ?', array((int)$id)); };
	$sql = gp_ap_rows_sql($db) . " WHERE r.dev = ? AND r.id > ? AND r.id < " . gp_ap_id(intdiv($to, 1000)) . " AND r.tok = 'v' ORDER BY r.id LIMIT 100000";
	$read = array();                                          // device => array(product pages by day)
	$get = function ($d) use (&$read, $solvers, $db, $sql, $sec) {
		if (!isset($read[$d])) {
			$days = array(); $span = array(0, 0);
			foreach ($db->all($sql, array($d, $solvers[$d]['first'])) as $r) { $days[intdiv((int)$r['ts'], 86400000)][] = $r; $span = array($span[0] ?: (int)$r['ts'], (int)$r['ts']); }
			$read[$d] = array(array_map(function ($rows) use ($sec) { return gp_ap_products($rows, $sec); }, $days), $span);
		}
		return $read[$d];
	};
	$busy = array();                                          // devices with enough requests to matter at all
	foreach (array_chunk(array_map('strval', array_keys($solvers)), 400) as $chunk) {
		foreach ($db->all('SELECT dev, COUNT(*) AS n, MAX(ts) AS last FROM requests WHERE dev IN (' . implode(',', array_fill(0, count($chunk), '?')) . ") AND ts >= ? AND ts < ? AND tok = 'v' GROUP BY dev", array_merge($chunk, array($from, $to))) as $r) {
			$busy[(string)$r['dev']] = array((int)$r['n'], intdiv((int)$r['last'], 1000));
		}
	}
	$safe = function ($where, array $args, array $who) use ($db) {
		foreach ($who as $w) { if (gp_ap_owner_safe($w) !== '') { return true; } }
		return gp_ap_rows_safe($db, $where, $args) !== '';
	};
	$item = function (array $it, array $types, $asked) use ($now) {
		$types = array_values(array_filter(array_map('strval', array_keys($types)), function ($t) { return isset(gv_ct_codes()[$t]); }));
		return $it + array('types' => $types, 'asked' => $asked, 'at' => $now);
	};
	$put = function (array $it, array $types, $asked) use (&$out, $item) { $out[$it['key']] = $item($it, $types, $asked); };
	// 1. One device.
	$alone = array();
	foreach ($solvers as $d => $s) {
		$d = (string)$d;
		if (($busy[$d][0] ?? 0) <= min($limit, intdiv($week, 7)) || isset($set['devs'][$d])) { continue; }
		$x = $much($get($d)[0], $busy[$d][1]);
		if ($x === null) { continue; }
		$ip = $ip_of($s['ip_id']);
		if (gp_ap_ip_safe($ip) !== '' || $safe('r.dev = ? AND r.ts >= ?', array($d, $from), array($d, $ip))) { continue; }
		$alone[$s['ua_id'] . ':' . $s['asn']][$d] = array('pages' => $x[0], 'week' => $x[1], 'ip' => $ip);
	}
	foreach ($alone as $k => $devs) {
		list($ua_id, $asn) = array_map('intval', explode(':', $k));
		$ua = $ua_of($ua_id);
		$types = array(); $n = 0; $last = 0; $pages = 0;
		foreach ($devs as $d => $x) { $types += $solvers[$d]['types']; $n += $busy[$d][0]; $last = max($last, $busy[$d][1]); $pages += $x['pages']; }
		$cc = $solvers[array_key_first($devs)]['cc'];
		$one = array();
		foreach ($devs as $d => $x) {
			$one[] = $item(array('key' => 'dev:' . $d, 'kind' => 'reader', 'who' => (string)$d, 'g' => null, 'ip' => $x['ip'], 'ip_id' => $solvers[$d]['ip_id'], 'ua_id' => $ua_id, 'asn' => $asn, 'cc' => $cc, 'n' => $busy[$d][0], 'last' => $busy[$d][1],
				'second' => $second(array($d)), 'why' => array('pages' => $x['pages'], 'devs' => 1, 'limit' => $x['week'] ? $week : $limit, 'week' => $x['week'])), $solvers[$d]['types'], gp_ct_asked($rules, (string)$d, $x['ip'], $ua, $asn, $cc, $now, $st));
		}
		if (count($devs) >= GP_CT_SAME && $asn > 0 && $ua !== '') {
			$g = array('ua' => $ua, 'by' => 'net', 'asn' => $asn, 'cc' => $cc, 'nets' => 1);
			$put(array('key' => gp_ap_group_key($g), 'kind' => 'group', 'who' => '', 'g' => $g, 'asn' => $asn, 'cc' => $cc, 'n' => $n, 'last' => $last, 'second' => max($hold($types, array_keys($devs)), $second(array_keys($hist['net'][$k] ?? array()))),
				'sign' => 'alone') + ($since ? array('members' => $one) : array()) + array('why' => array('pages' => $pages, 'devs' => count($devs), 'limit' => $limit, 'week' => false)),
				$types, gp_ct_asked($rules, '', '', $ua, $asn, $cc, $now, $st));
			continue;
		}
		foreach ($one as $it) { $out[$it['key']] = $it; }
	}
	// 2. One address that solves again and again with new cookies: the cookies do not overlap and hardly any page comes twice.
	$by = array();
	foreach ($solvers as $d => $s) { if (!isset($out['dev:' . $d]) && !isset($set['devs'][(string)$d]) && isset($busy[(string)$d])) { $by[$s['ip_id'] . ':' . $s['ua_id']][] = (string)$d; } }
	foreach ($by as $k => $devs) {
		if (count($devs) < GP_AP_DROP_COOKIES || array_sum(array_map(function ($d) use ($busy) { return $busy[$d][0]; }, $devs)) <= $limit) { continue; }
		$all = array(); $opened = 0; $spans = array(); $types = array(); $n = 0; $last = 0; $by_day = array();
		foreach (array_slice($devs, 0, 500) as $d) {
			list($days, $span) = $get($d);
			$p = array(); foreach ($days as $day => $x) { $p += $x; $by_day[$day] = ($by_day[$day] ?? array()) + $x; }
			if (!$p) { continue; }
			$all += $p; $opened += count($p); $spans[] = $span; $types += $solvers[$d]['types']; $n += $busy[$d][0]; $last = max($last, $busy[$d][1]);
		}
		usort($spans, function ($a, $b) { return $a[0] <=> $b[0]; });
		$until = 0; $over = 0;
		foreach ($spans as $s) { if ($s[0] < $until) { $over++; } $until = max($until, $s[1]); }
		$x = $much($by_day, $last);
		if (count($spans) < GP_AP_DROP_COOKIES || $x === null || count($all) < GP_AP_DROP_NEW * $opened || $over > GP_AP_DROP_OVERLAP * count($spans)) { continue; }
		$s = $solvers[$devs[0]];
		$ip = $ip_of($s['ip_id']);
		if (gp_ap_ip_safe($ip) !== '' || gp_ap_net_kind($s['asn'], $ip) === 'mobile' || $safe('r.ip_id = ? AND r.ts >= ?', array($s['ip_id'], $from), array($ip))) { continue; }
		$put(array('key' => 'ip:' . $ip, 'kind' => 'dropper', 'who' => $ip, 'g' => null, 'asn' => $s['asn'], 'cc' => $s['cc'], 'n' => $n, 'last' => $last, 'second' => $hold($types, array_keys($hist['ip'][$s['ip_id']] ?? array())),
			'why' => array('pages' => $x[0], 'devs' => count($spans), 'limit' => $x[1] ? $week : $limit, 'week' => $x[1])),
			$types, gp_ct_asked($rules, '', $ip, $ua_of($s['ua_id']), $s['asn'], $s['cc'], $now, $st));
	}
	// 3. A group the panel already calls suspicious, whose members solved it and together read that much.
	foreach ($groups as $g) {
		if (empty($g['sus']) || (string)$g['ua'] === '' || gp_ap_claims_crawler($g['ua'])) { continue; }
		$key = gp_ap_group_key($g);
		$cc = ($g['by'] ?? 'net') === 'cc';
		if (isset($out[$key]) || ($cc ? (string)$g['cc'] === '' : (int)$g['asn'] <= 0)) { continue; }
		$ua_id = (int)$db->val('SELECT ua_id FROM ua WHERE ua = ?', array((string)$g['ua']));
		$by_day = array(); $types = array(); $n = 0; $last = 0; $in = 0; $paid = false; $devs = array();
		foreach ($solvers as $d => $s) {
			if ($s['ua_id'] !== $ua_id || ($cc ? $s['cc'] !== (string)$g['cc'] : $s['asn'] !== (int)$g['asn']) || !isset($busy[(string)$d])) { continue; }
			$paid = $paid || isset($set['devs'][(string)$d]);
			if (++$in > 2000) { break; }
			$devs[] = (string)$d;
			foreach ($get((string)$d)[0] as $day => $p) { $by_day[$day] = ($by_day[$day] ?? array()) + $p; }
			$types += $s['types']; $n += $busy[(string)$d][0]; $last = max($last, $busy[(string)$d][1]);
		}
		$x = $paid ? null : $much($by_day, $last);
		if ($x === null) { continue; }
		$who = array('ua' => $g['ua'], 'by' => $g['by'] ?? 'net', 'asn' => (int)$g['asn'], 'cc' => (string)$g['cc'], 'nets' => (int)($g['nets'] ?? 0));
		$put(array('key' => $key, 'kind' => 'group', 'who' => '', 'g' => $who, 'asn' => (int)$g['asn'], 'cc' => (string)$g['cc'], 'n' => $n, 'last' => $last,
			'second' => max($hold($types, $devs), $second(array_keys($hist[$cc ? 'cc' : 'net'][$ua_id . ':' . ($cc ? $g['cc'] : (int)$g['asn'])] ?? array()))), 'sign' => (string)($g['sign'] ?? ''),
			'why' => array('pages' => $x[0], 'devs' => $in, 'limit' => $x[1] ? $week : $limit, 'week' => $x[1])),
			$types, gp_ct_asked($rules, '', '', $g['ua'], (int)$g['asn'], (string)$g['cc'], $now, $st));
	}
	usort($out, function ($a, $b) { return array($a['asked'] !== '', $b['why']['pages']) <=> array($b['asked'] !== '', $a['why']['pages']); });
	return array_slice($out, 0, GP_CT_CARRIED_MAX);
}

// Counted by the index job (scripts/logindex.php), read by the page. Returns words for the job's log.
function gp_ct_run(array $lx, $now = null) {
	$now = $now === null ? time() : (int)$now;
	if (($lx['mode'] ?? '') !== 'index' || !gp_lx_has_cty($lx['db'])) { return ''; }
	$old = gp_derived_read('captcha-types');
	if (is_array($old) && $now - (int)($old['at'] ?? 0) < GP_CT_CARRIED_TTL) { return ''; }
	$db = $lx['db'];
	$items = array(); $people = null;
	if ($db->one("SELECT 1 AS x FROM requests WHERE cty IS NOT NULL AND ts >= ? AND cap = 'ok' LIMIT 1", array(($now - GP_CT_DAYS * 86400) * 1000)) !== null) {
		$set = gp_marks_set(gp_marks($now, 10.0)['marks'], $db);
		$ap = gp_ap_state();
		$people = gp_ap_people($db, $set, $now, $ap['people'] ?? (gp_ap_preview()['people'] ?? ($old['people'] ?? null)));
		$groups = gp_groups($lx);
		$items = gp_ct_carried($db, $people, $set, (array)($groups['groups'] ?? array()), gp_rules_state()['rules'], $now);
	}
	gp_derived_write('captcha-types', array('at' => $now, 'items' => $items, 'people' => $people, 'stats' => gp_ct_stats($db, $now)));
	return count($items) . ' solved and carried on';
}
function gp_ct_counted() { $d = gp_derived_read('captcha-types'); return is_array($d) && is_array($d['items'] ?? null) ? $d : null; }

// The page that prepares "another CAPTCHA" for one item of the list ('' = there is no other type to give).
function gp_ct_give_url(array $it, $st = null) {
	$next = gp_ct_next($it['types'], $st);
	if ($next === '') { return ''; }
	if ($it['kind'] === 'group') { return 'index.php?' . http_build_query(array('r' => 'rules', 'new' => '1', 'ctg' => $it['key'], 'ctype' => $next)) . '#rule-editor'; }
	return 'index.php?' . http_build_query(array('r' => 'overrides', 'new' => $it['who'], 'ctype' => $next)) . '#override-add';
}

// Where a rule for a group goes that has to come before the CAPTCHA, browser-check and log rules which act on some of it now.
function gp_ct_rule_priority(array $rules, array $g, $now) {
	$p = 100;
	foreach ($rules as $r) {
		if (gv_rule_live($r, $now) && in_array($r['action'], array('captcha', 'challenge', 'log'), true) && gp_group_some_match($r, $g)) { $p = min($p, max(1, (int)$r['priority'] - 1)); }
	}
	return $p;
}
// The same for a rule nobody looks at before it is saved (Autopilot), 0 = not possible: a rule that already has priority 1 comes first, or
// the new rule would come before a block rule and give a CAPTCHA to a client that is blocked now.
function gp_ct_rule_priority_safe(array $rules, array $g, $now) {
	$p = gp_ct_rule_priority($rules, $g, $now);
	foreach ($rules as $r) {
		if (!gv_rule_live($r, $now) || !gp_group_some_match($r, $g)) { continue; }
		if ($r['action'] === 'block' && ($r['mode'] ?? '') === 'enforce' ? (int)$r['priority'] > $p : (int)$r['priority'] <= $p && $r['action'] !== 'block') { return 0; }
	}
	return $p;
}

// The rule prepared for a group of the list: this browser on this network (or in this country), a CAPTCHA of the given type, ahead of the
// rules that act on it now. Nothing is saved before the owner presses Save.
function gp_ct_rule_draft($key, $type, array $rules) {
	$it = null;
	foreach (gp_ct_counted()['items'] ?? array() as $x) { if ($x['key'] === $key && $x['kind'] === 'group') { $it = $x; } }
	if ($it === null) { return null; }
	$g = $it['g'];
	$cc = $g['by'] === 'cc';
	$p = gp_ct_rule_priority($rules, $g, time());
	return array('name' => gv_cut(sprintf(gp_t('ct_rule_name'), gp_ua_short($g['ua']), $cc ? $g['cc'] : 'AS' . $g['asn']), 80), 'mode' => 'enforce', 'action' => 'captcha', 'priority' => $p,
		'ua' => array('op' => 'include', 'type' => 'exact', 'values' => array((string)$g['ua'])), 'country' => $cc ? array('op' => 'include', 'type' => 'code', 'values' => array((string)$g['cc'])) : null,
		'asn' => $cc ? null : array('op' => 'include', 'type' => 'number', 'values' => array((string)(int)$g['asn'])), 'captcha_type' => isset(gp_ct_choices()[$type]) ? $type : '')
		+ (gv_ct_is_ext($type) && isset(gp_ct_choices()[$type]) ? array('captcha_else' => gp_ct_else($it['types'])) : array()) + gp_rule_blank();
}

// ------------------------------------------------------------------ alerts

// The services that failed in the last 24 hours: type => array(r (down | quota | keys), why, t, paused (seconds left)).
function gp_ct_trouble() {
	$out = array();
	$conn = gp_redis();
	if (!$conn) { return $out; }
	foreach (gp_ct_ext() as $t) {
		$c = gv_ct_codes()[$t];
		$j = json_decode((string)gv_r_get($conn, gv_key('cxe:' . $c)), true);
		$claims = (int)gv_r_get($conn, gv_key('cxs:' . $c));
		if (is_array($j)) { $out[$t] = array('r' => (string)($j['r'] ?? 'down'), 'why' => (string)($j['why'] ?? ''), 't' => (int)($j['t'] ?? 0), 'paused' => max(0, (int)gv_redis_cmd($conn, array('TTL', gv_key('cxd:' . $c))))); }
		elseif ($claims >= 20) { $out[$t] = array('r' => 'browser', 'why' => (string)$claims, 't' => time(), 'paused' => 0); }
	}
	return $out;
}

// Rules and overrides that name a type which cannot be used: visitors get the default instead.
function gp_ct_unusable(array $rules) {
	$st = gp_ct_state(); $out = array();
	foreach ($rules as $r) { $t = (string)($r['captcha_type'] ?? ''); if ($t !== '' && !empty($r['enabled']) && ($r['action'] ?? '') === 'captcha' && !(isset($st['on'][$t]))) { $out[] = $r; } }
	return $out;
}
