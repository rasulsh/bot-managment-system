<?php
if (!defined('GV_BOOT')) { http_response_code(404); exit; }

// Strong CAPTCHA mode (captcha.mode = strong, 2026.12.29). Loaded only in strong mode; classic mode never reads this file.
//
// The idea: no CAPTCHA is unbreakable, so a pass is made expensive to get and worth little.
//   * A pass is short (captcha.pass_ttl), small (captcha.pass_pages page views), and bound to one User-Agent and one network
//     (the AS number, or the /24 or IPv6 /48 without GeoIP data). The binding is signed, so it holds with Redis down.
//   * One attempt per picture; the picture is a puzzle (guard/shapes.php) or the text CAPTCHA (captcha.type = text).
//   * A browser that looks automated can be refused (captcha.reject_mode = enforce) with the answer of a wrong one.
//   * A User-Agent on one network that solves more than captcha.group_solves an hour gets one target and 2 PoW bits more, and
//     the panel raises an alert. Nothing is ever blocked by itself.
//
// The pass is the token cookie in another shape: dev.issued.s.ua.net.signature. When the pass ends it stays a valid token of
// level p (gv_tok_parse), so the visitor goes on as after a browser check; nothing errors. A release before 2026.12.29 does not
// read this shape: after a rollback the visitor gets one browser check and a token of the old shape.


define('GV_STRONG_TIME', 120);                   // seconds to answer a puzzle unless captcha.time_limit says otherwise
define('GV_STRONG_OTHER_FACTOR', 5);             // a pass also allows 5 x pass_pages requests that are not page views
define('GV_STRONG_QUICK_MS', 1500);              // no person taps four shapes this fast (server clock, from issue to answer)
define('GV_STRONG_QUICK_TEXT_MS', 1000);

// --------------------------------------------------------------------------
// The page texts: Persian and right to left unless the owner changes them (Settings, strings.sc_*).
// --------------------------------------------------------------------------

function gv_strong_string_defaults() {
	return array(
		'sc_dir' => 'rtl',
		'sc_title' => 'لطفاً تأیید کنید که ربات نیستید',
		'sc_sub' => 'شکل‌های نوار بالا را به همان ترتیب در تصویر پیدا کنید و روی هرکدام بزنید.',
		'sc_sub_text' => 'نوشتهٔ داخل تصویر را وارد کنید.',
		'sc_label' => 'نوشتهٔ تصویر',
		'sc_order' => 'ترتیب انتخاب',
		'sc_board' => 'تصویر شکل‌ها',
		'sc_submit' => 'ادامه',
		'sc_undo' => 'برگرداندن',
		'sc_new' => 'تصویر جدید',
		'sc_keys' => 'با صفحه‌کلید: نشانگر را با کلیدهای جهت‌دار جابه‌جا کنید، با Enter انتخاب کنید و با Backspace برگردانید.',
		'sc_wait' => 'در حال بررسی…',
		'sc_wrong' => 'درست نبود. تصویر تازه‌ای می‌آید.',
		'sc_failed' => 'بررسی انجام نشد. لطفاً تصویر جدید بگیرید.',
		'sc_expired' => 'مهلت این تصویر تمام شد. لطفاً تصویر جدید بگیرید.',
		'sc_nocookie' => 'مرورگر شما کوکی را نگه نمی‌دارد. لطفاً کوکی‌های این سایت را روشن کنید و دوباره تلاش کنید.',
		'sc_help' => '',
	);
}

// The texts to use: what the owner set, else the default. An empty support message shows nothing.
function gv_strong_strings(array $s) {
	$out = array();
	foreach (gv_strong_string_defaults() as $k => $v) {
		$out[$k] = (isset($s[$k]) && is_string($s[$k]) && $s[$k] !== '') ? $s[$k] : $v;
	}
	if ($out['sc_dir'] !== 'ltr') { $out['sc_dir'] = 'rtl'; }
	$out['noscript'] = (isset($s['noscript']) && is_string($s['noscript'])) ? $s['noscript'] : '';
	return $out;
}

// The numbers of the tap order as the page writes them.
function gv_strong_digits(array $t) {
	return $t['sc_dir'] === 'rtl' ? array('۱', '۲', '۳', '۴', '۵') : array('1', '2', '3', '4', '5');
}

// --------------------------------------------------------------------------
// The pass
// --------------------------------------------------------------------------

// The network an address belongs to for the binding: array(type, key). 'a' = its AS number (GeoIP data present and the
// address known), else 'p' = its /24, or its /48 for IPv6. $type asks for one of them (to verify a pass the way it was made).
function gv_pass_net($ip, $type = '') {
	$ip = (string)$ip;
	if ($type === '' || $type === 'a') {
		$asn = is_file(gv_geo_file(GV_GEO_ASN)) ? (int)gv_geo_asn($ip, true) : 0;
		if ($asn > 0) { return array('a', 'AS' . $asn); }
		if ($type === 'a') { return array('a', ''); }              // cannot be checked: never equal
	}
	$bin = @inet_pton($ip);
	if ($bin === false) { return array('p', $ip); }
	return array('p', bin2hex(substr($bin, 0, strlen($bin) === 4 ? 3 : 6)));
}

function gv_pass_hash($secret, $label, $value) { return substr(hash_hmac('sha256', $label . '|' . $value, $secret), 0, 16); }

function gv_pass_make($secret, $dev, $ua, $ip, $issued = null) {
	$net = gv_pass_net($ip);
	$p = $dev . '.' . ($issued === null ? time() : (int)$issued) . '.s.' . gv_pass_hash($secret, 'pass-ua', $ua)
		. '.' . $net[0] . gv_pass_hash($secret, 'pass-net', $net[1]);
	return $p . '.' . hash_hmac('sha256', $p, $secret);
}

// The pass among the token cookies that is valid for THIS request: signed, young enough, same User-Agent, same network. Returns
// array(id, dev, issued) or null. The page budget is checked by the caller (Redis).
function gv_pass_read(array $f, array $cfg) {
	$secret = $cfg['secret'];
	foreach ($f['cookies'] as $c) {
		$x = explode('.', (string)$c);
		if (count($x) !== 6 || $x[2] !== 's' || !ctype_digit($x[1])) { continue; }
		$body = $x[0] . '.' . $x[1] . '.' . $x[2] . '.' . $x[3] . '.' . $x[4];
		if (!hash_equals(hash_hmac('sha256', $body, $secret), $x[5])) { continue; }
		$age = time() - (int)$x[1];
		if ($age >= (int)$cfg['captcha']['pass_ttl'] || $age < -30) { continue; }
		if (!hash_equals(gv_pass_hash($secret, 'pass-ua', $f['ua']), $x[3])) { continue; }
		$type = substr($x[4], 0, 1);
		if ($type !== 'a' && $type !== 'p') { continue; }
		$net = gv_pass_net($f['ip'], $type);
		if ($net[1] === '' || !hash_equals(gv_pass_hash($secret, 'pass-net', $net[1]), substr($x[4], 1))) { continue; }
		return array('id' => substr($x[5], 0, 20), 'dev' => $x[0], 'issued' => (int)$x[1]);
	}
	return null;
}

// Whether the page budget of a pass is used up, from the two counters (a missing or unreadable one counts as 0).
function gv_pass_spent($pages, $other, array $cfg) {
	$max = (int)$cfg['captcha']['pass_pages'];
	return (is_numeric($pages) && (int)$pages >= $max) || (is_numeric($other) && (int)$other >= $max * GV_STRONG_OTHER_FACTOR);
}

// --------------------------------------------------------------------------
// Groups: solved CAPTCHAs per exact User-Agent and network, per hour
// --------------------------------------------------------------------------

function gv_group_id(array $f) {
	$net = gv_pass_net($f['ip']);
	return substr(md5($net[1] . '|' . (string)$f['ua']), 0, 20);
}

function gv_group_over($count, array $cfg) {
	$max = (int)$cfg['captcha']['group_solves'];
	return $max > 0 && is_numeric($count) && (int)$count >= $max;
}

// What the panel's alert shows about a group over the limit (kept an hour, written only when such a group solves again).
function gv_group_record(array $f, $count, array $cfg) {
	$net = gv_pass_net($f['ip']);
	return json_encode(array('ua' => gv_cut((string)$f['ua'], 200), 'net' => $net[0] === 'a' ? $net[1] : gv_group_prefix($f['ip']),
		'n' => (int)$count, 'limit' => (int)$cfg['captcha']['group_solves'], 't' => time()), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
}
function gv_group_prefix($ip) {
	$bin = @inet_pton((string)$ip);
	if ($bin === false) { return (string)$ip; }
	$len = strlen($bin) === 4 ? 3 : 6;
	return (string)inet_ntop(substr($bin, 0, $len) . str_repeat("\0", strlen($bin) - $len)) . ($len === 3 ? '/24' : '/48');
}

// --------------------------------------------------------------------------
// The nonce: S . kind . issued_ms . id . bits . time_limit . arg . signature
// kind 's' (shapes; arg = number of targets) or 't' (text; arg = the answer's HMAC). One attempt.
// --------------------------------------------------------------------------

function gv_strong_now_ms() { return sprintf('%.0f', floor(microtime(true) * 1000)); }

function gv_strong_nonce_make($secret, $kind, $ua, $ip, $bits, $time, $arg, $id = '', $issued_ms = '') {
	$p = 'S.' . $kind . '.' . ($issued_ms !== '' ? $issued_ms : gv_strong_now_ms()) . '.' . ($id !== '' ? $id : bin2hex(random_bytes(8)))
		. '.' . max(0, min(24, (int)$bits)) . '.' . (int)$time . '.' . $arg;
	return $p . '.' . hash_hmac('sha256', 'strong|' . $p . '|' . gv_nonce_bind($ua, $ip), $secret);
}

// array(kind, issued_ms, id, bits, time, arg) or false. Does not verify.
function gv_strong_nonce_parse($n) {
	if (!preg_match('/^S\.([st])\.(\d{10,14})\.([0-9a-f]{16})\.(\d{1,2})\.(\d{1,4})\.([0-9a-f]{1,16})\.[0-9a-f]{64}$/', (string)$n, $m)) { return false; }
	if ((int)$m[4] > 24 || (int)$m[5] < 1 || (int)$m[5] > 3600 || ($m[1] === 's' && $m[6] !== '4' && $m[6] !== '5')) { return false; }
	return array($m[1], (float)$m[2], $m[3], (int)$m[4], (int)$m[5], $m[6]);
}

// 'ok', 'bad' or 'exp', like gv_captcha_nonce_state.
function gv_strong_nonce_state($n, $secret, $ua, $ip) {
	$p = gv_strong_nonce_parse($n);
	if ($p === false) { return 'bad'; }
	$cut = strrpos((string)$n, '.');
	if (!hash_equals(hash_hmac('sha256', 'strong|' . substr($n, 0, $cut) . '|' . gv_nonce_bind($ua, $ip), $secret), substr($n, $cut + 1))) { return 'bad'; }
	$age = time() - $p[1] / 1000;
	if ($age < -30) { return 'bad'; }
	return $age >= $p[4] ? 'exp' : 'ok';
}

// Whether the typed text or the tapped points answer the puzzle of this (verified) nonce.
function gv_strong_answer_ok(array $p, $secret, $typed) {
	if ($p[0] === 't') {
		$norm = gv_captcha_normalize($typed);
		return $norm !== '' && hash_equals($p[5], gv_captcha_mac($secret, $p[2], $norm));
	}
	require_once __DIR__ . '/shapes.php';
	$taps = gv_shapes_parse_taps($typed);
	return $taps !== false && gv_shapes_check(gv_shapes_layout($secret, $p[2], (int)$p[5]), $taps);
}

// --------------------------------------------------------------------------
// Signals of an automated browser
// --------------------------------------------------------------------------

// The puzzle's own signals: e events a script fired, k taps with no pointer, touch or key before them, f smallest time between
// two taps (ms), q answered faster than a person can (server clock), z no signals at all.
function gv_strong_weights(array $cfg) {
	$w = gv_headless_weights($cfg);
	foreach (array('e' => array('w_untrusted', 30), 'k' => array('w_no_pointer', 20), 'f' => array('w_fast_taps', 20),
		'q' => array('w_too_quick', 25), 'z' => array('w_no_signals', 20)) as $letter => $d) {
		$v = isset($cfg['captcha'][$d[0]]) ? $cfg['captcha'][$d[0]] : $d[1];
		$w[$letter] = (is_int($v) && $v >= 0 && $v <= 100) ? $v : $d[1];
	}
	return $w;
}

// array(score, letters that fired) for one answer. $raw: the X-GV-S header. $ms: server milliseconds from issue to answer.
// Only small numbers are ever read.
function gv_strong_score($raw, array $cfg, $ua, $kind, $ms) {
	$w = gv_strong_weights($cfg);
	$sig = gv_headless_parse($raw);                                    // the headless signals (unknown letters dropped)
	$extra = array();
	if ($raw !== '' && strlen($raw) <= 120 && preg_match('/^[a-z][0-9]{1,5}(\.[a-z][0-9]{1,5}){0,15}$/', $raw)) {
		foreach (explode('.', $raw) as $part) {
			if (($part[0] === 'e' || $part[0] === 'k' || $part[0] === 'f') && !isset($extra[$part[0]])) { $extra[$part[0]] = (int)substr($part, 1); }
		}
	}
	list($score, $fired) = gv_headless_score($sig, $w, $ua, 700);
	$add = array();
	if (!$sig) { $add[] = 'z'; }
	if (!empty($extra['e'])) { $add[] = 'e'; }
	if (!empty($extra['k'])) { $add[] = 'k'; }
	if ($kind === 's' && isset($extra['f']) && $extra['f'] < 60) { $add[] = 'f'; }
	if ($ms < ($kind === 's' ? GV_STRONG_QUICK_MS : GV_STRONG_QUICK_TEXT_MS)) { $add[] = 'q'; }
	foreach ($add as $letter) { $fired .= $letter; $score += $w[$letter]; }
	return array(min(999, $score), $fired);
}

// Whether that score refuses the answer. One weak signal alone never does, whatever the weights and the limit say: it takes
// two signals, or one that only an automated browser shows (navigator.webdriver, HeadlessChrome).
function gv_strong_is_automated($score, $fired, array $cfg) {
	$limit = (int)$cfg['captcha']['reject_score'];
	return $limit > 0 && $score >= $limit && (strlen($fired) >= 2 || $fired === 'w' || $fired === 'h');
}

// --------------------------------------------------------------------------
// Serving
// --------------------------------------------------------------------------

// Whether this server can draw the configured type.
function gv_strong_available(array $cfg) {
	if ($cfg['captcha']['type'] === 'text') { return gv_captcha_available(); }
	require_once __DIR__ . '/shapes.php';             // only when a puzzle may be drawn or checked
	return gv_shapes_available();
}

// The text CAPTCHA of strong mode (captcha.type = text): the classic drawing with fixed settings, so that it stays readable for a
// person whatever captcha.level says: the warp and noise of level 3, 6 letters and digits, overlap yes. Ready-made OCR reads a few
// in a hundred (docs/06-KNOWN-LIMITS.md, scripts/captcha-bench/). Only the time limit is taken from the settings.
function gv_strong_text_params(array $cfg) {
	$time = isset($cfg['captcha']['time_limit']) ? $cfg['captcha']['time_limit'] : 0;
	return gv_captcha_params(array('captcha' => array('level' => 3, 'length' => 6, 'charset' => 'alnum', 'overlap' => 'yes', 'time_limit' => $time)));
}

// Everything one puzzle needs: array(nonce, bits, kind, images..., ) or null when it cannot be drawn. $hard: the group of this
// visitor is over captcha.group_solves (one more target, 2 more proof-of-work bits). $bind: the address the nonce is bound to.
function gv_strong_puzzle(array $cfg, $secret, $ua, $bind, $bits, $hard, $degraded) {
	$bits = max(0, min(24, (int)$bits));
	if ($hard) { $bits = min(24, $bits + 2); }
	if ($degraded) { $bits = max($bits, GV_CAPTCHA_BOUND_BITS); }      // no single use without Redis: every guess pays its own work
	$limit = (int)$cfg['captcha']['time_limit'];
	$id = bin2hex(random_bytes(8));
	$rtl = gv_strong_strings($cfg['strings'])['sc_dir'] === 'rtl';
	if ($cfg['captcha']['type'] === 'text') {
		if (!gv_captcha_available()) { return null; }
		$p = gv_strong_text_params($cfg);
		if ($hard) { $p['length'] = min(8, $p['length'] + 1); }
		if ($degraded) { $p['length'] = min(8, gv_captcha_degraded_length($p['length'])); }
		$answer = gv_captcha_answer($p['length'], $p['charset']);
		$png = gv_captcha_image($answer, $p);
		if ($png === '') { return null; }
		$arg = gv_captcha_mac($secret, $id, gv_captcha_normalize($answer));
		return array('kind' => 't', 'nonce' => gv_strong_nonce_make($secret, 't', $ua, $bind, $bits, $p['time'], $arg, $id), 'bits' => $bits,
			'image' => $png, 'type' => 'image/png', 'numeric' => false);
	}
	require_once __DIR__ . '/shapes.php';
	$targets = $hard ? 5 : 4;
	$layout = gv_shapes_layout($secret, $id, $targets);
	list($scene, $type) = gv_shapes_scene_image($secret, $id, $layout);
	list($strip, $stype) = gv_shapes_strip_image($secret, $id, $layout, $rtl);
	if ($scene === '' || $strip === '') { return null; }
	return array('kind' => 's', 'nonce' => gv_strong_nonce_make($secret, 's', $ua, $bind, $bits, $limit > 0 ? $limit : GV_STRONG_TIME, (string)$targets, $id),
		'bits' => $bits, 'image' => $scene, 'type' => $type, 'strip' => $strip, 'strip_type' => $stype, 'targets' => $targets);
}

// Send the strong-mode CAPTCHA page. $rule_bits: the matched rule's own proof-of-work difficulty (0 = captcha.pow_bits). Without
// GD it is the proof-of-work challenge, as in classic mode.
// $fallback: array(code, flag) when the puzzle is served in place of an outside service (guard/captypes.php), else null.
function gv_strong_serve(array $cfg, array $f, $log, $rule_bits = 0, $degraded = false, $fallback = null) {
	// The hourly solve count of this visitor's group: its own read, on a response that draws a picture anyway.
	$group = 0;
	if ((int)$cfg['captcha']['group_solves'] > 0 && !$degraded) {
		$conn = gv_redis_connect($cfg['redis'], $log);
		if (gv_redis_alive($conn)) { $group = gv_redis_cmd($conn, array('GET', gv_key('cs:' . gv_group_id($f)))); }
		gv_redis_close($conn);
	}
	$bind = !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '';
	$bits = (int)$rule_bits > 0 ? (int)$rule_bits : (int)$cfg['captcha']['pow_bits'];
	$secret = $fallback === null ? $cfg['secret'] : gv_ct_fallback_secret($cfg['secret'], $fallback[0], $fallback[1]);
	$pz = gv_strong_available($cfg) ? gv_strong_puzzle($cfg, $secret, $f['ua'], $bind, $bits, gv_group_over($group, $cfg), $degraded) : null;
	if ($pz === null) {
		$b = max(0, min(24, (int)$cfg['challenge']['pow_bits']));
		gv_challenge_render(gv_nonce_make($cfg['secret'], $f['ua'], $bind, $b), $cfg['strings'], $b);
		return;
	}
	if (!headers_sent()) {
		http_response_code(gv_page_status());
		header('X-LiteSpeed-Cache-Control: no-cache');
		header('Retry-After: 30');
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
	}
	if ($fallback !== null) { $pz['nonce'] = 'F' . $fallback[0] . $fallback[1] . '.' . $pz['nonce']; }
	echo gv_strong_page($pz, gv_strong_strings($cfg['strings']));
}

function gv_strong_json(array $v) {
	return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

// The styles of the puzzle widget (also used by the panel's "Try it" page, inside .gvp).
function gv_strong_css() {
	return ".gvp{--fg:#1c1e21;--mut:#5a5f66;--line:#c9ced6;--card:#fff;--acc:#1a56db;--err:#b42318;max-width:336px;margin:0 auto;text-align:center}\n"
		. ".gvp [hidden]{display:none!important}.gvp p{margin:.3rem 0;color:var(--mut)}\n"
		. ".gvp img{display:block;width:100%;height:auto;-webkit-user-select:none;user-select:none;-webkit-touch-callout:none;pointer-events:none}\n"
		. ".gvp .strip{border:1px solid var(--line);border-radius:8px;overflow:hidden;background:var(--card);margin:.6rem 0 .1rem}\n"
		. ".gvp .ord{display:flex;margin:0 0 .5rem;padding:0;list-style:none;color:var(--mut);font-size:.95rem}.gvp .ord li{flex:1}\n"
		. ".gvp .board{position:relative;direction:ltr;border:1px solid var(--line);border-radius:8px;overflow:hidden;touch-action:manipulation;cursor:crosshair;-webkit-tap-highlight-color:transparent}\n"
		. ".gvp .board:focus{outline:3px solid var(--acc);outline-offset:2px}\n"
		. ".gvp .mark{position:absolute;width:30px;height:30px;margin:-15px 0 0 -15px;border-radius:50%;background:var(--acc);color:#fff;border:2px solid #fff;box-shadow:0 0 0 1px #000a;font:700 16px/26px system-ui,Tahoma,sans-serif;box-sizing:border-box;pointer-events:none}\n"
		. ".gvp .cur{position:absolute;width:26px;height:26px;margin:-13px 0 0 -13px;border:3px solid #000;box-shadow:0 0 0 3px #fff,inset 0 0 0 3px #fff;border-radius:50%;box-sizing:border-box;pointer-events:none}\n"
		. ".gvp input{font:inherit;font-size:1.3rem;letter-spacing:.2em;text-align:center;width:11rem;max-width:80%;padding:.4rem;border:1px solid var(--line);border-radius:6px;direction:ltr;background:var(--card);color:var(--fg)}\n"
		. ".gvp .btns{display:flex;gap:.5rem;justify-content:center;flex-wrap:wrap;margin-top:.7rem}\n"
		. ".gvp button{font:inherit;min-height:44px;padding:.4rem 1.2rem;border:1px solid var(--acc);border-radius:8px;background:var(--acc);color:#fff;cursor:pointer}\n"
		. ".gvp button.alt{background:transparent;color:var(--acc)}.gvp button[disabled]{opacity:.45;cursor:default}\n"
		. ".gvp .e{color:var(--err)}.gvp .hint{font-size:.85rem;margin-top:.6rem}\n"
		. "@media (pointer:coarse){.gvp .hint{display:none}}\n";
}

// The widget: the strip, the picture to tap (or the text field) and the buttons. $pz: gv_strong_puzzle(), $t: gv_strong_strings().
function gv_strong_widget(array $pz, array $t) {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	$out = '';
	if ($pz['kind'] === 's') {
		$digits = gv_strong_digits($t);
		$out .= '<div class="strip"><img alt="" width="' . GV_SHAPES_W . '" height="' . GV_SHAPES_STRIP_H . '" src="data:' . $pz['strip_type'] . ';base64,' . base64_encode($pz['strip']) . "\"></div>\n"
			. '<ol class="ord" aria-label="' . $e($t['sc_order']) . '">';
		for ($i = 0; $i < $pz['targets']; $i++) { $out .= '<li>' . $digits[$i] . '</li>'; }
		$out .= "</ol>\n" . '<div class="board" id="gv-b" tabindex="0" role="application" aria-label="' . $e($t['sc_board']) . '">'
			. '<img alt="" width="' . GV_SHAPES_W . '" height="' . GV_SHAPES_H . '" src="data:' . $pz['type'] . ';base64,' . base64_encode($pz['image']) . '">'
			. "<span class=\"cur\" id=\"gv-c\" hidden></span></div>\n";
	} else {
		$dim = @getimagesizefromstring($pz['image']);
		$out .= '<div class="strip"><img alt="" width="' . ($dim ? (int)$dim[0] : 158) . '" height="' . ($dim ? (int)$dim[1] : 76) . '" style="max-width:' . ($dim ? 2 * (int)$dim[0] : 316) . 'px;margin:0 auto" src="data:image/png;base64,' . base64_encode($pz['image']) . "\"></div>\n"
			. '<p><label for="gv-a" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap">' . $e($t['sc_label']) . '</label><input id="gv-a" type="text" maxlength="12" autocomplete="off" '
			. 'autocapitalize="characters" autocorrect="off" spellcheck="false"' . (!empty($pz['numeric']) ? ' inputmode="numeric"' : '') . "></p>\n";
	}
	$out .= '<p id="gv-m" role="status" aria-live="polite" hidden></p>' . "\n"
		. '<div class="btns"><button type="button" id="gv-s" disabled>' . $e($t['sc_submit']) . '</button>'
		. ($pz['kind'] === 's' ? '<button type="button" class="alt" id="gv-u" disabled>' . $e($t['sc_undo']) . '</button>' : '')
		. '<button type="button" class="alt" id="gv-n">' . $e($t['sc_new']) . "</button></div>\n"
		. ($pz['kind'] === 's' ? '<p class="hint">' . $e($t['sc_keys']) . "</p>\n" : '');
	return $out;
}

// The tapping (and typing) logic, shared with the panel's "Try it" page. gvPuzzle(n, digits, onReady) wires the widget above and
// returns {answer(), signals(), lock(), ready()}; it sends nothing itself. n: how many taps (0 = the text field).
function gv_strong_board_js() {
	return <<<'JS'
function gvPuzzle(n, digits, onReady) {
	var b = document.getElementById('gv-b'), cur = document.getElementById('gv-c'), inp = document.getElementById('gv-a'),
		undo = document.getElementById('gv-u'), taps = [], marks = [], cx = 168, cy = 156, locked = false,
		bad = 0, blind = 0, lastDown = 0, lastTap = 0, gap = 99999, t0 = Date.now(), moved = 0;
	function ready() { return n ? taps.length === n : inp.value.replace(/\s/g, '') !== ''; }
	function changed() { if (undo) { undo.disabled = locked || !taps.length; } onReady(!locked && ready()); }
	function seen(e) { if (e.isTrusted === false) { bad++; return; } moved = 1; lastDown = Date.now(); }
	var ev = ['pointerdown', 'pointermove', 'touchstart', 'mousedown', 'keydown'], i;
	for (i = 0; i < ev.length; i++) { try { document.addEventListener(ev[i], seen, {passive: true, capture: true}); } catch (x) {} }
	if (!n) {
		inp.addEventListener('input', changed);
		try { inp.focus(); } catch (x) {}
	} else {
		var W = 336, H = 312;
		var place = function (el, x, y) { el.style.left = (100 * x / W) + '%'; el.style.top = (100 * y / H) + '%'; };
		var add = function (x, y) {
			if (locked || taps.length >= n) { return; }
			var now = Date.now();
			if (taps.length) { gap = Math.min(gap, now - lastTap); }
			if (!lastDown || now - lastDown > 3000) { blind++; }
			lastTap = now; lastDown = 0;
			x = Math.max(0, Math.min(W - 1, Math.round(x))); y = Math.max(0, Math.min(H - 1, Math.round(y)));
			taps.push(x + ',' + y);
			var m = document.createElement('span');
			m.className = 'mark'; m.textContent = digits[taps.length - 1]; place(m, x, y);
			b.appendChild(m); marks.push(m);
			changed();
		};
		var back = function () { if (locked || !taps.length) { return; } taps.pop(); b.removeChild(marks.pop()); changed(); };
		b.addEventListener('click', function (e) {
			if (e.isTrusted === false) { bad++; }
			var r = b.getBoundingClientRect();
			cur.hidden = true;
			add((e.clientX - r.left - b.clientLeft) * W / b.clientWidth, (e.clientY - r.top - b.clientTop) * H / b.clientHeight);
		});
		b.addEventListener('keydown', function (e) {
			var s = e.shiftKey ? 30 : 10, k = e.key;
			if (k === 'ArrowLeft') { cx -= s; } else if (k === 'ArrowRight') { cx += s; } else if (k === 'ArrowUp') { cy -= s; } else if (k === 'ArrowDown') { cy += s; }
			else if (k === 'Enter' || k === ' ') { e.preventDefault(); if (e.isTrusted === false) { bad++; } if (!e.repeat) { if (cur.hidden) { cur.hidden = false; place(cur, cx, cy); } else { add(cx, cy); } } return; }
			else if (k === 'Backspace' || k === 'Delete') { e.preventDefault(); back(); return; }
			else { return; }
			e.preventDefault();
			cx = Math.max(4, Math.min(W - 4, cx)); cy = Math.max(4, Math.min(H - 4, cy));
			cur.hidden = false; place(cur, cx, cy);
		});
		undo.addEventListener('click', back);
	}
	changed();
	return {
		ready: ready,
		answer: function () { return n ? taps.join(';') : encodeURIComponent(inp.value); },
		signals: function () { return 'e' + Math.min(9, bad) + '.k' + Math.min(9, blind) + (n > 1 ? '.f' + Math.min(99999, gap) : ''); },
		lock: function () { locked = true; changed(); if (inp) { inp.disabled = true; } }
	};
}
JS;
}

// The whole visitor page. The script holds the nonce, the difficulty and the texts: nothing about the answer.
function gv_strong_page(array $pz, array $t) {
	$e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	$digits = gv_strong_digits($t);
	$raw = gv_challenge_js_raw();
	$core = substr($raw, 0, strpos($raw, '/*GV_TAIL*/'));                // the SHA-256 solver and the headless signals
	$tail = <<<'JS'
var M = __M__, msg = document.getElementById('gv-m'), go = document.getElementById('gv-s'), nw = document.getElementById('gv-n'),
	pc = null, want = false, busy = false, bound = (B >= 20), SC = 'gv_sc',
	P = gvPuzzle(__COUNT__, __D__, function (ok) { if (!busy) { go.disabled = !ok; } });      // calls back at once: go is set first
function say(t, err) { msg.textContent = t; msg.className = err ? 'e' : ''; msg.hidden = false; }
// The times of the puzzles solved in this tab. Two within two minutes and here again: the pass cookie is not being kept. One is
// not enough (a network that changed right after a solve asks once more, rightly).
function solves() { try { return (sessionStorage.getItem(SC) || '').split(',').filter(function (t) { return Date.now() - (+t) < 120000; }); } catch (e) { return []; } }
function mark() { try { sessionStorage.setItem(SC, solves().concat(Date.now()).join(',')); } catch (e) {} }
function cookies() {
	if (!navigator.cookieEnabled) { return false; }
	try {
		document.cookie = 'gv_ck=1; path=/; SameSite=Lax';
		var ok = document.cookie.indexOf('gv_ck=1') >= 0;
		document.cookie = 'gv_ck=; path=/; max-age=0; SameSite=Lax';
		return ok;
	} catch (e) { return false; }
}
nw.onclick = function () { try { sessionStorage.removeItem(SC); } catch (e) {} location.reload(); };
// Cookies off, or the pass cookie of solved puzzles was not kept: say so instead of asking again and again.
if (!cookies() || solves().length >= 2) { P.lock(); go.disabled = true; say(M.nocookie, true); return; }
// The proof of work runs in a worker (the page stays smooth); where a page policy forbids workers, in short slices here.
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
function send() {
	var h = {'X-GV': N, 'X-GV-A': P.answer()};
	if (B > 0) { h['X-GV-P'] = String(pc); }
	try { h['X-GV-S'] = sig(true) + '.' + P.signals(); } catch (e) {}
	fetch(location.href, {method: 'POST', headers: h, credentials: 'same-origin'}).then(function (r) {
		if (r.status === 204) { mark(); location.reload(); }
		else if (r.status === 409) { location.reload(); }
		else if (r.status === 422) { say(M.wrong, true); setTimeout(function () { location.reload(); }, 1600); }
		else { say(r.status === 410 ? M.expired : M.failed, true); }
	}).catch(function () { say(M.failed, true); });
}
if (B > 0 && !bound) { work(N + ':', function (c) { pc = c; if (want) { send(); } }); }
go.onclick = function () {
	if (busy || !P.ready()) { return; }
	busy = true; go.disabled = true; var a = P.answer(); P.lock(); say(M.wait, false); want = true;
	if (bound) { work(N + ':' + a + ':', function (c) { pc = c; send(); }); }
	else if (B === 0 || pc !== null) { send(); }
};
var inp = document.getElementById('gv-a');
if (inp) { inp.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); go.onclick(); } }); }
})();
JS;
	$count = $pz['kind'] === 's' ? (int)$pz['targets'] : 0;
	$js = str_replace(array('__N__', '__B__'), array($pz['nonce'], (string)(int)$pz['bits']), $core)
		. str_replace(array('__M__', '__COUNT__', '__D__'), array(gv_strong_json(array('wrong' => $t['sc_wrong'], 'failed' => $t['sc_failed'],
			'expired' => $t['sc_expired'], 'wait' => $t['sc_wait'], 'nocookie' => $t['sc_nocookie'])), (string)$count, gv_strong_json($digits)), $tail);
	return "<!doctype html>\n<html lang=\"" . ($t['sc_dir'] === 'rtl' ? 'fa' : 'en') . '" dir="' . $t['sc_dir'] . "\">\n<head>\n<meta charset=\"utf-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n<meta name=\"robots\" content=\"noindex,nofollow\">\n"
		. "<meta name=\"color-scheme\" content=\"light dark\">\n<title>" . $e($t['sc_title']) . "</title>\n<style>\n"
		. "html,body{margin:0;min-height:100%}\n"
		. "body{background:#f6f7f9;color:#1c1e21;font:16px/1.7 system-ui,-apple-system,Segoe UI,Tahoma,Arial,sans-serif}\n"
		. "main{padding:1rem 10px 2rem}h1{margin:0 0 .3rem;font-size:1.15rem;font-weight:600}\n"
		. gv_strong_css()
		. "@media (prefers-color-scheme:dark){body{background:#15171a;color:#e8eaed}.gvp{--fg:#e8eaed;--mut:#a9b0b8;--line:#3a3f46;--card:#202327;--acc:#3b74e8;--err:#ff8a80}.gvp button.alt{color:#8ab4ff;border-color:#8ab4ff}}\n"
		. "</style>\n</head>\n<body>\n" . gv_app_marks() . "<main class=\"gvp\">\n<h1>" . $e($t['sc_title']) . "</h1>\n<p>" . $e($pz['kind'] === 's' ? $t['sc_sub'] : $t['sc_sub_text']) . "</p>\n"
		. gv_strong_widget($pz, $t)
		. ($t['sc_help'] !== '' ? '<p class="hint" style="display:block">' . gv_captcha_help_text($t['sc_help']) . "</p>\n" : '')
		. '<noscript><p class="e">' . $e($t['noscript']) . "</p></noscript>\n</main>\n<script>\n" . gv_strong_board_js() . "\n" . $js . "\n</script>\n</body>\n</html>\n";
}

// --------------------------------------------------------------------------
// The answer
// --------------------------------------------------------------------------

// The answer POST of a strong-mode page. Always ends the request. The order is that of gv_captcha_handshake (stateless checks
// first, then ONE pipeline); the differences: every answer claims the nonce (one attempt), an automated browser is refused
// like a wrong answer when captcha.reject_mode is enforce, and success issues a pass instead of a level-c token.
// Statuses: 204 pass issued, 422 wrong (or refused as automated), 410 expired, 403 refused, 409 no short pass for this puzzle (load again), 429 minting limit.
// Log: cap = ok | wrong | auto | fail | exp | inv.
// $ct: gv_ct_state() while several types are in use (guard/captypes.php): the solve is then written down with its type, and the nonce may be
// that of a puzzle served in place of an outside service.
function gv_strong_handshake(array $cfg, array $f, array $st, $t0, $log, $ct = null) {
	$fb = $ct === null ? null : gv_ct_fallback_parse($f['xgv']);
	$nonce = $fb === null ? $f['xgv'] : $fb[2];
	$secret = $fb === null ? $cfg['secret'] : gv_ct_fallback_secret($cfg['secret'], gv_ct_codes()[$fb[0]], $fb[1]);
	$bind = !empty($cfg['challenge']['bind_ip']) ? $f['ip'] : '';
	$reply = function ($code, $act, $cap, $sh = 0) use (&$st, $f, $t0, $log) {
		$st['cap'] = $cap;
		gv_emit($f, $st, $act, $sh, $t0, $log);
		if (!headers_sent()) { http_response_code($code); }
		exit;
	};
	$state = gv_strong_nonce_state($nonce, $secret, $f['ua'], $bind);
	$p = gv_strong_nonce_parse($nonce);
	if ($state !== 'bad') {
		$st['cty'] = $fb !== null ? $fb[0] : ($p[0] === 't' ? 'text' : 'shapes');
		if ($fb !== null) { $st['cfb'] = $fb[1] . $p[0]; }
	}
	if ($state === 'bad') { $reply(403, 'nonce_bad', 'inv'); }
	if ($state === 'exp') { $reply(410, 'nonce_bad', 'exp'); }
	if ($p[3] > 0 && !gv_captcha_pow_ok($f['xgv'], $f['xga'], $f['xgvp'], $p[3])) { $reply(403, 'pow_bad', 'inv'); }
	$correct = gv_strong_answer_ok($p, $secret, $p[0] === 't' ? rawurldecode($f['xga']) : $f['xga']);
	list($st['hs'], $st['hf']) = gv_strong_score($f['xgs'], $cfg, $f['ua'], $p[0], gv_strong_now_ms() - $p[1]);
	$auto = gv_strong_is_automated($st['hs'], $st['hf'], $cfg);
	$refuse = $auto && $cfg['captcha']['reject_mode'] === 'enforce';
	if ($auto) { $st['rs'][] = $refuse ? 'CAPT_AUTOMATED' : 'SH_CAPT_AUTOMATED'; }
	$pass = $correct && !$refuse;

	$window = $cfg['limits']['window'];
	$group = gv_group_id($f);
	$conn = gv_redis_connect($cfg['redis'], $log);
	// One attempt: whatever the answer, this nonce is spent (kept a little longer than it lives).
	$extra = array(array('GET', gv_key('allow:' . $f['ip'])), array('SET', gv_key('nonce:' . $p[2]), '1', 'EX', (string)($p[4] + 60), 'NX'));
	$items = array(
		array(gv_key('riu:' . md5($f['ipn'] . '|' . substr(md5((string)$f['ua']), 0, 12))), $window),
		array(gv_key('ri:' . $f['ipn']), $window),
	);
	if ($pass) {
		$items[] = array(gv_key('mint:' . gv_mint_net($f, $cfg)), $window);
		$items[] = array(gv_key('cs:' . $group), 3600);
	}
	$counts = gv_bump_many($conn, $items, $extra, $reads);
	$st['ciu'] = $counts[0];
	$st['ci'] = $counts[1];
	$allowed_ip = ($reads[0] === '1');
	$replay = ($reads[1] === null);
	$mint_refused = $pass && !$replay && $counts[2] > (int)$cfg['limits']['mint'] && !$allowed_ip && !empty($cfg['enforce']['ratelimit']);
	if ($pass && ($replay || $mint_refused) && gv_redis_alive($conn)) {
		gv_redis_cmd($conn, array('DECR', gv_key('mint:' . gv_mint_net($f, $cfg))));
		gv_redis_cmd($conn, array('DECR', gv_key('cs:' . $group)));
	}
	$issue = $pass && !$replay && !$mint_refused;
	// A puzzle served because the browser said "it does not load": its ticket gives one short pass, and only so many an hour (guard/captypes.php).
	$short = '';
	if ($issue && $fb !== null && $fb[1] === 'b') {
		$have = gv_tok_from_cookies($f['cookies'], $cfg['secret'], $cfg['token_ttl'], gv_observe_on($cfg))[1];
		$short = gv_ct_short_take($conn, $cfg, $f, $fb[0], gv_ct_dev($cfg['secret'], $have, $p[2], $reads[1] === 'OK'), $allowed_ip);
		if ($short !== '') {
			$issue = false;
			if (gv_redis_alive($conn)) { gv_redis_cmd($conn, array('DECR', gv_key('mint:' . gv_mint_net($f, $cfg)))); gv_redis_cmd($conn, array('DECR', gv_key('cs:' . $group))); }
		}
	}
	if ($issue && gv_redis_alive($conn)) {
		if ((int)$cfg['captcha']['escalate_score'] > 0) { gv_redis_cmd($conn, array('DEL', gv_cesc_key($f))); }
		if (gv_ignored_on($cfg)) { gv_redis_cmd($conn, array('DEL', gv_ignored_key($f))); }
		if (gv_group_over($counts[3] - 1, $cfg)) { gv_redis_cmd($conn, array('SET', gv_key('capscale:' . $group), gv_group_record($f, $counts[3], $cfg), 'EX', '3600')); }
	}
	// The reading allowance (guard/allowance.php), only while it is on: as in gv_captcha_handshake.
	$al_dev = '';
	if ($cfg['allowance']['mode'] === 'on' && $issue && $reads[1] === 'OK') {
		require_once __DIR__ . '/allowance.php';
		$al_dev = gv_tok_from_cookies($f['cookies'], $cfg['secret'], $cfg['token_ttl'], gv_observe_on($cfg))[1];
		if ($al_dev === '') { $al_dev = substr(hash_hmac('sha256', 'dev|' . $p[2], $cfg['secret']), 0, 24); }
		gv_al_solved($conn, $f, $al_dev, time(), $cfg);
	}
	gv_finish($conn, $st);

	if ($replay) { $reply(403, 'nonce_replay', 'fail'); }
	if (!$pass) { $reply(422, 'nonce_bad', $refuse ? 'auto' : 'wrong'); }
	if ($mint_refused) {
		$st['cap'] = 'ok';
		gv_emit($f, $st, 'mint_limited', 0, $t0, $log);
		gv_send_429();
		exit;
	}
	if ($short !== '') { $st['rs'][] = $short; $reply(409, 'nonce_replay', 'fail'); }          // the page loads again: this browser may have its pass from another tab
	$st['ct'] = max(0, (int)round((gv_strong_now_ms() - $p[1]) / 1000));
	if ($ct !== null) {
		gv_ct_issue($cfg, $f, $st, $st['cty'], $fb === null ? '' : $fb[1] . $p[0], $p[2], $reads[1] === 'OK');
		$reply(204, 'token_issued', 'ok');
	}
	// An observe token's device id is kept, as in the other handshakes: only when Redis confirmed the single-use claim.
	$keep = ($reads[1] === 'OK' && gv_observe_on($cfg)) ? gv_tok_observe_dev($f['cookies'], $secret, $cfg['token_ttl']) : '';
	if ($al_dev !== '') { $keep = $al_dev; }
	$dev = $keep !== '' ? $keep : substr(hash_hmac('sha256', 'dev|' . $p[2], $secret), 0, 24);
	gv_set_token_cookie($cfg, gv_pass_make($secret, $dev, $f['ua'], $f['ip']), $f['https']);
	gv_capflag_cookie($cfg, '', time() - 3600, $f['https']);
	if ($f['testck'] !== '') { gv_test_cookie($cfg, '', time() - 3600, $f['https']); }
	$st['tok'] = 'v';
	$st['dev'] = $dev;
	$st['tl'] = 'c';
	$reply(204, 'token_issued', 'ok');
}
