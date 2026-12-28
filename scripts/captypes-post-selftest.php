<?php
// Self-test of the call to an outside CAPTCHA service, gv_ct_post() in guard/captypes.php (2026.12.39), against a small server on this
// machine that writes its answers byte by byte: with curl, and the way of a PHP without curl. Usage: php scripts/captypes-post-selftest.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$OK = '{"success":true,"hostname":"shop.test"}';
// path => pieces of the answer, sent one after another; '' = the connection stays open. A server like Torob's: HTTP/1.0 gets 426 whatever the path.
$REPLIES = array(
	'length'    => array("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($OK) . "\r\n\r\n$OK"),
	'keepopen'  => array("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($OK) . "\r\n\r\n$OK", ''),
	'close'     => array("HTTP/1.1 200 OK\r\n\r\n$OK"),
	'chunked'   => array("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n" . dechex(strlen($OK)) . "\r\n$OK\r\n0\r\n\r\n", ''),
	'pieces'    => array("HTTP/1.1 200 OK\r\nTransfer-Enc", "oding: chunked\r\n\r", "\n5;x=1\r\n" . substr($OK, 0, 3), substr($OK, 3, 2) . "\r", "\n" . strtoupper(dechex(strlen($OK) - 5)) . "\r\n" . substr($OK, 5) . "\r\n0", "\r\nX-T: 1\r\n\r\n"),
	'continue'  => array("HTTP/1.1 100 Continue\r\n\r\n", "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($OK) . "\r\n\r\n$OK"),
	'error502'  => array("HTTP/1.1 502 Bad Gateway\r\nContent-Length: 3\r\n\r\nbad"),
	'cutchunk'  => array("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n" . dechex(strlen($OK)) . "\r\n$OK\r\n"),
	'cutlength' => array("HTTP/1.1 200 OK\r\nContent-Length: 500\r\n\r\n$OK"),
	'badchunk'  => array("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n$OK\r\n0\r\n\r\n"),
	'nothttp'   => array("SSH-2.0-OpenSSH_9.6\r\n\r\n"),
	'empty'     => array(),
	'big'       => array("HTTP/1.1 200 OK\r\nContent-Length: 200000\r\n\r\n" . str_repeat('x', 200000)),
	'bigchunk'  => array("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n" . "30000\r\n" . str_repeat('x', 0x30000) . "\r\n0\r\n\r\n"),
	'slow'      => array("HTTP/1.1 200 OK\r\nContent-Length: 50\r\n\r\n", ''),
);

if (($argv[1] ?? '') === '--serve') {
	$s = stream_socket_server('tcp://127.0.0.1:0');
	echo stream_socket_get_name($s, false) . "\n";
	$open = array();
	while (is_resource(STDIN)) {
		$r = array_merge(array($s, STDIN), array_column($open, 0)); $w = null; $x = null;
		if (!stream_select($r, $w, $x, 30)) { break; }
		if (in_array(STDIN, $r, true)) { break; }                 // the test ended
		if (in_array($s, $r, true)) { $c = stream_socket_accept($s, 1); if ($c) { $open[(int)$c] = array($c, ''); } }
		foreach ($open as $k => $o) {
			if (!in_array($o[0], $r, true)) { continue; }
			$d = fread($o[0], 65536);
			if ($d === '' || $d === false) { fclose($o[0]); unset($open[$k]); continue; }
			$q = $open[$k][1] .= $d;
			$cut = strpos($q, "\r\n\r\n");
			if ($cut === false || strlen($q) < $cut + 4 + (int)(preg_match('/^Content-Length: (\d+)/mi', $q, $m) ? $m[1] : 0)) { continue; }
			$path = ltrim(explode(' ', $q)[1] ?? '', '/');
			$send = strpos(strtok($q, "\r"), 'HTTP/1.0') !== false ? array("HTTP/1.1 426 Upgrade Required\r\nContent-Length: 0\r\n\r\n")
				: ($path === 'echo' ? array("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($q) . "\r\n\r\n$q") : ($REPLIES[$path] ?? array()));
			foreach ($send as $p) { if ($p !== '') { @fwrite($o[0], $p); fflush($o[0]); usleep(15000); } }
			$open[$k][1] = '';
			if (!$send || end($send) !== '') { fclose($o[0]); unset($open[$k]); }
		}
	}
	exit(0);
}

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require __DIR__ . '/../guard/guard.php';
require __DIR__ . '/../guard/captypes.php';
$FAILS = 0; $N = 0;
function t_ok($name, $cond, $detail = '') { global $FAILS, $N; $N++; if (!$cond) { $FAILS++; } echo ($cond ? 'PASS  ' : 'FAIL  ') . $name . ($cond || $detail === '' ? '' : "  [$detail]") . "\n"; }

$curl = function_exists('curl_init');
$how = $curl ? 'curl' : 'no curl';
$p = proc_open(array(PHP_BINARY, __FILE__, '--serve'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => STDERR), $io);
$at = 'http://' . trim((string)fgets($io[1])) . '/';
$post = function ($path, $ms = 1500) use ($at) { return gv_ct_post($at . $path, 'secret=a&response=b', 'application/x-www-form-urlencoded', $ms); };

$r = $post('echo');
t_ok("$how: an HTTP/1.1 request with one Host line, its length and its body", $r[0] === 200 && strncmp($r[1], "POST /echo HTTP/1.1\r\n", 21) === 0 && substr_count($r[1], "\nHost: 127.0.0.1:") === 1 && strpos($r[1], "\nContent-Length: 19\r\n") !== false
	&& strpos($r[1], "\nContent-Type: application/x-www-form-urlencoded\r\n") !== false && substr($r[1], -23) === "\r\n\r\nsecret=a&response=b", json_encode($r));
foreach (array('length' => 'with a length', 'keepopen' => 'with a length, the connection left open', 'close' => 'up to the end of the connection', 'chunked' => 'in chunks, the connection left open', 'pieces' => 'in chunks cut anywhere, with an extension and a trailer', 'continue' => 'after a 100 Continue') as $k => $what) {
	$r = $post($k);
	t_ok("$how: an answer $what", $r[0] === 200 && $r[1] === $OK && $r[3] === '' && $r[2] < 1000, json_encode($r));
}
$r = $post('error502');
t_ok("$how: an error page keeps its status", $r[0] === 502 && $r[1] === 'bad' && $r[3] === '', json_encode($r));
foreach (array('cutchunk' => 'chunks without their end', 'cutlength' => 'shorter than its length', 'badchunk' => 'chunks that break the rules', 'nothttp' => 'not HTTP', 'empty' => 'nothing at all', 'big' => 'too long', 'bigchunk' => 'too long, in one chunk') as $k => $what) {
	$r = $post($k);
	t_ok("$how: $what: an error, never half an answer", $r[0] === 0 && $r[1] === '' && $r[3] !== '' && gv_ct_judge('turnstile', $r, array('hosts' => array('shop.test')), null)[0] === 'down', json_encode(array($r[0], strlen($r[1]), $r[2], $r[3])));
}
$r = $post('slow', 400);
t_ok("$how: a server that stops in the middle: given up in time", $r[0] === 0 && $r[3] === 'timeout' && $r[2] >= 350 && $r[2] < 900, json_encode($r));
$r = gv_ct_post('http://127.0.0.1:1/', 'a=b', 'text/plain', 500);
t_ok("$how: nothing listens there", $r[0] === 0 && $r[3] !== '', json_encode($r));
if (!$curl) {
	$s = stream_socket_client(str_replace('http://', 'tcp://', rtrim($at, '/')));
	fwrite($s, "POST /length HTTP/1.0\r\nContent-Length: 0\r\n\r\n");
	t_ok('the test server refuses HTTP/1.0, as Torob does', strpos((string)stream_get_contents($s), ' 426 ') !== false);
}
fclose($io[0]); proc_close($p);

if ($curl) {
	// Once more in a PHP that has no curl.
	passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=curl_init ' . escapeshellarg(__FILE__), $code);
	if ($code !== 0) { $FAILS++; }
	echo "\n" . ($FAILS ? "$FAILS FAILED" : 'all passed') . " (with and without curl)\n";
} elseif (!extension_loaded('curl')) { echo "note  this PHP has no curl: only that way was tested\n"; }
exit($FAILS ? 1 : 0);
