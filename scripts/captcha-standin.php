<?php
// Stand-in for the three outside CAPTCHA services (ARCaptcha, Cloudflare Turnstile, Google reCAPTCHA v2), for the tests only:
//   GV_STANDIN_DIR=<dir> PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:<port> scripts/captcha-standin.php
//   POST /<service>/verify   answers like the real API of that service; the first word of the visitor's answer says how
//   GET  /<service>/api.js   a widget with one button that hands out such an answer
// An answer is <how>~<cdata>~<random>. how: ok | no | host | dup | slow | quota | quotafail | garbage | keys | 500 | old | other (made for another page)
// | nocode (success:false and nothing else) | code:<error code> | echo (sends our own values back, and more than a page should show).
// The widget of ARCaptcha also has the real one's hidden field: it holds the id of the puzzle from the moment it opens, before it is solved.
// <dir>/widget: puzzle (the button opens a puzzle with buttons to solve it, to fail, to close it and to let it expire; the callback comes 2.5 s
// after the solve; the id in the field is one the service calls "not solved", so a page that reads the field is caught) | blocked.
// <dir>/mode, when it is there, takes the place of <how>. Every verification call is one line of <dir>/calls.log.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$dir = (string)getenv('GV_STANDIN_DIR');
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!preg_match('#^/(arcaptcha|turnstile|recaptcha)/(verify|api\.js)$#', $path, $m)) { http_response_code(404); exit; }
list(, $svc, $what) = $m;
$forced = is_file($dir . '/mode') ? trim((string)file_get_contents($dir . '/mode')) : '';

if ($what === 'api.js') {
	if ($forced === 'noscript') { http_response_code(503); exit; }
	header('Content-Type: text/javascript');
	if ($svc === 'arcaptcha') {
		echo 'var HOW = ' . json_encode($forced !== '' ? $forced : 'ok') . ', W = ' . json_encode(is_file($dir . '/widget') ? trim((string)file_get_contents($dir . '/widget')) : '') . ";\n" . <<<'JS'
window.arcaptcha = {render: function (el, o) {
	el = document.querySelector(el);
	var f = document.createElement('input'), k = document.createElement('span'), b = document.createElement('button'), id = function (how) { return how + '~~' + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2); };
	f.type = 'hidden'; f.name = f.id = 'arcaptcha-token';
	b.type = 'button'; b.id = 'standin'; b.style.cssText = 'width:304px;height:70px'; b.textContent = 'arcaptcha (stand-in)';
	b.setAttribute('data-site', o.site_key || ''); b.setAttribute('data-lang', o.lang || '');
	k.id = 'st-puzzle'; k.style.display = 'none';
	function shut() { k.style.display = 'none'; b.disabled = false; }
	[['solve', function () { setTimeout(function () { shut(); window.stCalled = true; o.callback(id(HOW)); }, 2500); }],
		['wrong', function () { f.value = id('nocode'); o.error_callback({code: 203, message: 'answer-wrong-error'}); }],
		['close', function () { f.value = ''; shut(); }], ['expire', function () { f.value = ''; shut(); if (o.chlexpired_callback) { o.chlexpired_callback(); } }]].forEach(function (x) {
		var y = document.createElement('button'); y.type = 'button'; y.id = 'st-' + x[0]; y.textContent = x[0]; y.onclick = x[1]; k.appendChild(y);
	});
	b.onclick = function () {
		f.value = id('nocode');
		if (W === 'blocked') { o.blocked_callback(); }
		else if (W === 'puzzle') { k.style.display = ''; b.disabled = true; }
		else { o.callback(id(HOW)); }
	};
	el.appendChild(b); el.appendChild(f); el.appendChild(k); return 'w1';
}};
JS;
		return;
	}
	$api = array('turnstile' => 'turnstile', 'recaptcha' => 'grecaptcha')[$svc];
	echo "window.$api = {render: function (el, o) { if (typeof el === 'string') { el = document.querySelector(el); }\n"
		. "var b = document.createElement('button'); b.type = 'button'; b.id = 'standin'; b.style.cssText = 'width:304px;height:70px'; b.textContent = '$svc (stand-in)';\n"
		. "b.setAttribute('data-site', o.sitekey || ''); b.setAttribute('data-lang', o.language || o.lang || '');\n"
		. "b.onclick = function () { o.callback(" . json_encode($forced !== '' ? $forced : 'ok') . " + '~' + (o.cData || '') + '~' + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)); };\n"
		. "el.appendChild(b); return 'w1'; }};\n";
	return;
}

$raw = (string)file_get_contents('php://input');
$in = $svc === 'arcaptcha' ? (array)json_decode($raw, true) : $_POST;
$ans = (string)($svc === 'arcaptcha' ? ($in['challenge_id'] ?? '') : ($in['response'] ?? ''));
$secret = (string)($svc === 'arcaptcha' ? ($in['secret_key'] ?? '') : ($in['secret'] ?? ''));
$p = explode('~', $ans) + array('', '', '');
$how = $forced !== '' ? $forced : $p[0];
file_put_contents($dir . '/calls.log', json_encode(array('s' => $svc, 'how' => $how, 'type' => (string)($_SERVER['CONTENT_TYPE'] ?? ''), 'fields' => array_keys($in), 'ip' => strpos($raw, 'remoteip') !== false)) . "\n", FILE_APPEND | LOCK_EX);

$reply = function ($ok, array $codes, array $more = array(), $status = 200) use ($svc) {
	http_response_code($status);
	header('Content-Type: application/json');
	$out = array('success' => $ok);
	if ($codes || $svc === 'turnstile') { $out['error-codes'] = $codes; }
	echo json_encode($out + ($svc === 'arcaptcha' ? array() : $more), JSON_UNESCAPED_SLASHES);
};
if ($how === 'slow') { sleep(6); }
if ($how === 'garbage') { echo "<html>Bad gateway</html>"; return; }
if ($how === '500') { http_response_code(502); echo 'upstream error'; return; }
if ($how === 'keys' || substr($secret, 0, 6) !== 'secret') { $reply(false, array('invalid-input-secret')); return; }
if ($how === 'quota') { $reply(true, array('over-free-quota'), array('hostname' => 'shop.test')); return; }
if ($how === 'quotafail') { $reply(false, array('Over free quota.')); return; }
if ($how === 'nocode') { $reply(false, array()); return; }
if (strncmp($how, 'code:', 5) === 0) { $reply(false, array(substr($how, 5))); return; }
if ($how === 'echo') {
	header('Content-Type: application/json');
	echo json_encode(array('success' => false, 'message' => '<b>refused</b>', 'note' => 'for ' . $ans, 'why' => 'bad key ' . substr($secret, 0, 12) . '...', 'site_key' => 'x', 'long' => str_repeat('y', 500), 'data' => array('score' => 0.2, 'for' => rawurlencode((string)($in['site_key'] ?? $secret)))));
	return;
}
if ($how === 'no' || $ans === '') { $reply(false, array('invalid-input-response')); return; }
// Each answer once, as the real services do.
$used = $dir . '/used-' . md5($svc . $ans);
if ($how === 'dup' || is_file($used)) { $reply(false, array('timeout-or-duplicate')); return; }
touch($used);
$more = array('challenge_ts' => gmdate('Y-m-d\TH:i:s\Z', time() - ($how === 'old' ? 600 : 1)), 'hostname' => $how === 'host' ? 'evil.example' : 'shop.test');
if ($svc === 'turnstile') { $more += array('action' => 'gv', 'cdata' => $how === 'other' ? 'someoneelse' : $p[1]); }
$reply(true, array(), $more);
