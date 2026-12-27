<?php
// Self-test of the real download of an IP feed, gp_feed_transport() in panel/feeds.php, against a TLS server on this machine (2026.12.38).
// The panel self-test replaces that function, so it could not see that crawler.torob.com refuses HTTP/1.0 with 426. Here every request goes
// over TLS to a server that answers as real ones do, well and badly. The certificate is made here and trusted by this process only.
//   php scripts/feed-transport-selftest.php
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
$ROOT = dirname(__DIR__);
$PORT = (int)(getenv('GV_TEST_PORT') ?: 63860);                 // scripts/test-all.sh gives every suite its own ports

// ------------------------------------------------------------------ the server (its own process): one connection after another
if (($argv[1] ?? '') === 'server') {
	$s = stream_socket_server('ssl://127.0.0.1:' . $PORT, $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(array('ssl' => array('local_cert' => $argv[2] . '/server.pem'))));
	if (!$s) { fwrite(STDERR, $es . "\n"); exit(1); }
	$list = ''; for ($i = 0; $i < 400; $i++) { $list .= '20.' . intdiv($i, 200) . '.' . ($i % 200) . ".0/24\n"; }
	$chunks = function ($text, $size, $ext = '') { $o = ''; foreach (str_split($text, $size) as $c) { $o .= dechex(strlen($c)) . $ext . "\r\n" . $c . "\r\n"; } return $o; };
	$ok = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n"; $te = $ok . "Transfer-Encoding: chunked\r\n\r\n";
	while (true) {
		$c = @stream_socket_accept($s, 600);                        // a client that refuses the certificate is no connection
		if (!$c) { continue; }
		stream_set_timeout($c, 3);
		$req = ''; while (strpos($req, "\r\n\r\n") === false && ($l = fgets($c)) !== false) { $req .= $l; }
		if (!preg_match('#^GET (\S+) HTTP/(\S+)#', $req, $m)) { fclose($c); continue; }
		$path = $m[1];
		$say = function ($x) use ($c) { return @fwrite($c, $x) === strlen($x); };
		$hold = function () use ($c) { @fread($c, 1); };                // keeps the connection open: until the client closes it, 3 seconds at most
		// Every answer is refused to HTTP/1.0, as crawler.torob.com does.
		if ($m[2] !== '1.1') { $say("HTTP/1.1 426 Upgrade Required\r\nUpgrade: HTTP/2.0\r\nContent-Length: 0\r\n\r\n"); fclose($c); continue; }
		switch ($path) {
			case '/request': $say($ok . 'Content-Length: ' . strlen($req) . "\r\n\r\n" . $req); break;
			case '/length': $say($ok . 'Content-Length: ' . strlen($list) . "\r\n\r\n" . $list); break;
			case '/length-open': $say($ok . 'content-length:' . strlen($list) . "\r\n\r\n" . $list); $hold(); break;       // does not close
			case '/length-long': $say($ok . "Content-Length: 11\r\n\r\n1.1.1.0/24\n9.9.9.0/24\n"); break;
			case '/length-short': $say($ok . 'Content-Length: ' . strlen($list) . "\r\n\r\n" . substr($list, 0, 3000)); break;
			case '/length-two': $say($ok . "Content-Length: 11\r\nContent-Length: 22\r\n\r\n1.1.1.0/24\n9.9.9.0/24\n"); break;
			case '/close': $say($ok . "\r\n" . $list); break;
			case '/chunked': $say($te . $chunks($list, 700) . "0\r\n\r\n"); break;
			case '/chunked-open': $say($te . $chunks($list, 700) . "0\r\n\r\n"); $hold(); break;
			case '/chunked-extra': $say($te . $chunks($list, 700, ';name=value;q="a b"') . "000;last\r\nX-Checksum: abc\r\nExpires: never\r\n\r\n"); break;
			case '/chunked-bytes': foreach (str_split($te . $chunks(substr($list, 0, 300), 7) . "0\r\nX-T: 1\r\n\r\n") as $b) { $say($b); } break;      // every split point
			case '/hints': $say("HTTP/1.1 103 Early Hints\r\nLink: </x>\r\n\r\n" . $te . $chunks($list, 700) . "0\r\n\r\n"); break;
			case '/cut-chunk': $say($te . substr($chunks($list, 700), 0, 2500)); break;
			case '/cut-between': $say($te . $chunks($list, 700)); break;                     // everything but the end: the last chunk is missing
			case '/cut-end': $say($te . $chunks($list, 700) . "0\r\n"); break;
			case '/cut-head': $say("HTTP/1.1 200 OK\r\nContent-Type: te"); break;
			case '/bad-size': $say($te . "zz\r\n1.1.1.0/24\n\r\n0\r\n\r\n"); break;
			case '/bad-negative': $say($te . "-5\r\n1.1.1.0/24\n\r\n0\r\n\r\n"); break;
			case '/bad-end': $say($te . "5\r\n1.1.1.0/24\n\r\n0\r\n\r\n"); break;                // longer than its size says
			case '/bad-trailer': $say($te . $chunks("1.1.1.0/24\n", 700) . "0\r\nnot a header\r\n\r\n"); break;
			case '/gzip': $say($ok . "Content-Encoding: gzip\r\nContent-Length: 5\r\n\r\nabcde"); break;
			case '/gzip-te': $say($ok . "Transfer-Encoding: gzip, chunked\r\n\r\n" . $chunks("1.1.1.0/24\n", 700) . "0\r\n\r\n"); break;
			case '/big-length': $say($ok . "Content-Length: 300000\r\n\r\n" . str_repeat("1.1.1.0/24\n", 100)); break;
			case '/big-chunk': $say($te . "7fffffffffffffffff\r\n1.1.1.0/24\n"); break;
			case '/big-chunks': $say($te); while ($say($chunks(str_repeat("1.1.1.0/24\n", 90), 990))) { } break;
			case '/big-close': $say($ok . "\r\n"); while ($say(str_repeat("1.1.1.0/24\n", 90))) { } break;
			case '/big-raw': $say($te); while ($say("1;" . str_repeat('x', 4000) . "\r\na\r\n")) { } break;     // little in it, much around it
			case '/big-head': $say("HTTP/1.1 200 OK\r\n"); while ($say('X-A: ' . str_repeat('x', 900) . "\r\n")) { } break;
			case '/endless': $say($te); while ($say($chunks("1.1.1.0/24\n", 700))) { usleep(100000); } break;     // a little all the time
			case '/endless-head': $say("HTTP/1.1 200 OK\r\n"); while ($say("X-A: 1\r\n")) { usleep(100000); } break;
			case '/silent': $say($te . $chunks("1.1.1.0/24\n", 700)); $hold(); break;
			case '/moved': $say("HTTP/1.1 302 Found\r\nLocation: /chunked\r\nContent-Length: 999\r\n\r\nmoved"); break;
			case '/moved-http': $say("HTTP/1.1 301 Moved\r\nLocation: http://feeds.test/length\r\nContent-Length: 0\r\n\r\n"); break;
			case '/426': $say("HTTP/1.1 426 Upgrade Required\r\nContent-Length: 0\r\n\r\n"); break;
			case '/data/users.json': $say($ok . "Transfer-Encoding: chunked\r\n\r\n" . $chunks('{"admin":{"password_hash":"x"}}', 700) . "0\r\n\r\n"); break;
			default: $say("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n");
		}
		@fclose($c);
	}
}

// ------------------------------------------------------------------ the certificates, then this script again with that authority trusted
if (($argv[1] ?? '') !== 'client') {
	if (!extension_loaded('openssl') || !function_exists('proc_open')) { echo "FAIL  this PHP has no openssl extension or no proc_open\n"; exit(1); }
	$dir = sys_get_temp_dir() . '/gp-feedtls-' . getmypid();
	mkdir($dir, 0700);
	register_shutdown_function(function () use ($dir) { foreach ((array)glob($dir . '/*') as $f) { @unlink($f); } @rmdir($dir); });
	file_put_contents($dir . '/ssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\n[leaf]\nbasicConstraints=CA:FALSE\nsubjectAltName=DNS:feeds.test,IP:127.0.0.1\n");
	$o = array('config' => $dir . '/ssl.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048);
	$sign = function ($cn, $ext, $ca, $cakey) use ($o) {
		$key = openssl_pkey_new($o);
		$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => $cn), $key, $o), $ca, $cakey ?? $key, 2, array('x509_extensions' => $ext) + $o, random_int(1, 1 << 30));
		openssl_x509_export($crt, $pem); openssl_pkey_export($key, $kpem, null, $o);
		return array($crt, $key, $pem, $kpem);
	};
	$ca = $sign('Bot Guard test authority', 'ca', null, null);
	$leaf = $sign('feeds.test', 'leaf', $ca[0], $ca[1]);
	file_put_contents($dir . '/ca.pem', $ca[2]); file_put_contents($dir . '/server.pem', $leaf[2] . $leaf[3]);
	$quiet = array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $dir . '/server.log', 'w'), 2 => array('file', $dir . '/server.log', 'a'));
	$server = proc_open(array(PHP_BINARY, __FILE__, 'server', $dir), $quiet, $pipes);
	for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $PORT, $en, $es, 0.2)); $i++) { usleep(50000); }
	if ($up) { fclose($up); } else { echo 'FAIL  the test server did not start: ' . @file_get_contents($dir . '/server.log') . "\n"; proc_terminate($server, 9); exit(1); }
	$run = proc_open(array(PHP_BINARY, '-d', 'openssl.cafile=' . $dir . '/ca.pem', '-d', 'display_errors=1', '-d', 'error_reporting=-1', __FILE__, 'client'), array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
	$code = proc_close($run);
	proc_terminate($server, 9); proc_close($server);
	exit($code);
}

// ------------------------------------------------------------------ the tests
define('GP_BOOT', 1); define('GV_BOOT', 1); define('GV_NO_AUTORUN', 1);
putenv('GV_CONFIG=' . $ROOT . '/scripts/config.dev.php');
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'iplists', 'feeds', 'health') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$LANG = require $ROOT . '/panel/lang.php';
function gp_t($k) { global $LANG; return isset($LANG[$k]) ? $LANG[$k] : $k; }
$PASS = 0; $FAIL = 0;
function t_ok($name, $cond, $detail = '') { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n"; } }
$list = ''; for ($i = 0; $i < 400; $i++) { $list .= '20.' . intdiv($i, 200) . '.' . ($i % 200) . ".0/24\n"; }
$get = function ($path, $max = 100000, $seconds = 10.0, $host = 'feeds.test') use ($PORT) { return gp_feed_transport('127.0.0.1', $PORT, $host, $path, $max, microtime(true) + $seconds); };
$say = function ($r) { return json_encode(array($r[0], $r[1], strlen($r[2]), $r[3])); };

$old = stream_socket_client('ssl://127.0.0.1:' . $PORT, $en, $es, 5, STREAM_CLIENT_CONNECT, stream_context_create(array('ssl' => array('peer_name' => 'feeds.test'))));
fwrite($old, "GET /length HTTP/1.0\r\nHost: feeds.test\r\n\r\n");
$was = (string)stream_get_contents($old); fclose($old);
t_ok('the test server refuses HTTP/1.0 with 426, as crawler.torob.com does', strncmp($was, 'HTTP/1.1 426 ', 13) === 0, substr($was, 0, 60));
$r = $get('/length');
t_ok('... and the panel gets its list from it: 200, every byte (Content-Length)', $r === array(200, '', $list, ''), $say($r));
$r = $get('/request');
t_ok('the request: HTTP/1.1, the host name, one request per connection, no compression', $r[0] === 200 && strncmp($r[2], "GET /request HTTP/1.1\r\n", 23) === 0 && strpos($r[2], "\r\nHost: feeds.test:" . $PORT . "\r\n") !== false
	&& strpos($r[2], "\r\nConnection: close\r\n") !== false && strpos($r[2], "\r\nAccept-Encoding: identity\r\n") !== false, $r[2]);
foreach (array('/chunked' => 'chunked', '/chunked-extra' => 'chunked with extensions and trailers', '/hints' => 'after a 103 Early Hints', '/close' => 'ended by closing the connection') as $path => $name) {
	$r = $get($path);
	t_ok("the whole list, $name", $r === array(200, '', $list, ''), $say($r));
}
$r = $get('/chunked-bytes');
t_ok('chunks that arrive one byte at a time', $r === array(200, '', substr($list, 0, 300), ''), $say($r));
$r = $get('/length-long');
t_ok('what follows the Content-Length is not part of the list', $r === array(200, '', "1.1.1.0/24\n", ''), $say($r));
foreach (array('/length-open', '/chunked-open') as $path) {
	$t = microtime(true); $r = $get($path); $t = microtime(true) - $t;
	t_ok("$path: a server that keeps the connection open is not waited for", $r === array(200, '', $list, '') && $t < 2, $say($r) . ' ' . round($t, 2) . ' s');
}
foreach (array('/length-short' => 'shorter than its Content-Length', '/cut-chunk' => 'cut inside a chunk', '/cut-between' => 'every chunk but no last one', '/cut-end' => 'the last line missing',
	'/bad-size' => 'a chunk size that is no number', '/bad-negative' => 'a negative chunk size', '/bad-end' => 'a chunk longer than its size', '/bad-trailer' => 'a trailer that is no header',
	'/length-two' => 'two different Content-Lengths', '/gzip' => 'compressed although not asked for', '/gzip-te' => 'a transfer coding that was not asked for') as $path => $name) {
	$r = $get($path);
	t_ok("$name: a failure, and nothing of the list", $r === array(200, '', '', 'broken'), $say($r));
}
$r = $get('/cut-head');
t_ok('cut inside the headers: a failure', $r === array(0, '', '', 'connect'), $say($r));
foreach (array('/big-length' => 'by its Content-Length', '/big-chunk' => 'by one chunk size', '/big-chunks' => 'chunk after chunk', '/big-close' => 'without a length', '/big-raw' => 'small once decoded, but the stream around it is not', '/big-head' => 'headers without an end') as $path => $name) {
	$t = microtime(true); $m = memory_get_usage(); $r = $get($path);
	t_ok("too large, $name: refused, nothing kept", $r[3] === 'too_big' && $r[2] === '' && microtime(true) - $t < 5, $say($r));
}
$r = array($get('/length', strlen($list)), $get('/length', strlen($list) - 1), $get('/chunked', strlen($list)), $get('/chunked', strlen($list) - 1), $get('/close', strlen($list)), $get('/close', strlen($list) - 1));
t_ok('the limit is for the decoded list: exactly that size is taken, one byte more is not', array_column($r, 3) === array('', 'too_big', '', 'too_big', '', 'too_big'), implode(' ', array_map($say, $r)));
foreach (array('/endless' => 'sends a little for ever', '/endless-head' => 'sends headers for ever', '/silent' => 'stops in the middle and keeps the connection') as $path => $name) {
	$t = microtime(true); $r = $get($path, 100000, 1.5); $t = microtime(true) - $t;
	t_ok("a server that $name: a timeout at the deadline, nothing kept", $r[3] === 'timeout' && $r[2] === '' && $t >= 1.4 && $t < 2.2, $say($r) . ' ' . round($t, 2) . ' s');
}
$r = $get('/length', 100000, 10.0, 'other.test');
t_ok('a certificate for another host name is refused', $r === array(0, '', '', 'tls'), $say($r));
$r = proc_open(array(PHP_BINARY, '-r', 'define("GP_BOOT",1);define("GV_BOOT",1);define("GV_NO_AUTORUN",1);foreach(array("config_io","auth","acl","data","jobs","iplists","feeds") as $f){require_once $argv[1]."/panel/".$f.".php";}echo json_encode(gp_feed_transport("127.0.0.1",(int)$argv[2],"feeds.test","/length",100000,microtime(true)+5));',
	$ROOT, (string)$PORT), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
$x = stream_get_contents($pipes[1]); proc_close($r);
t_ok('a certificate of an authority that is not trusted is refused', $x === '[0,"","","tls"]', $x);

// ---- the whole fetch: the redirect rules, and what the panel says. The name resolves to a public address for the check, then to this machine.
$GLOBALS['gp_feed_resolver'] = function ($h) { return array($h === 'feeds.test' ? '20.1.1.1' : '127.0.0.1'); };
$seen = array();
$GLOBALS['gp_feed_transport'] = function ($ip, $port, $host, $path, $max, $deadline) use ($PORT, &$seen) {
	$seen[] = $ip; $hook = $GLOBALS['gp_feed_transport']; unset($GLOBALS['gp_feed_transport']);
	$r = gp_feed_transport('127.0.0.1', $PORT, $host, $path, $max, $deadline);
	$GLOBALS['gp_feed_transport'] = $hook;
	return $r;
};
$r = gp_feed_fetch('https://feeds.test/moved');
t_ok('a redirect is followed, and its own body is not read', $r['ok'] && $r['redirects'] === 1 && $r['body'] === $list && $seen === array('20.1.1.1', '20.1.1.1'), json_encode(array($r['error'], $seen)));
t_ok('... but never to http', gp_feed_fetch('https://feeds.test/moved-http')['error'] === 'scheme');
$r = gp_feed_fetch('https://feeds.test/426');
$text = gp_feed_error_text($r['error'] . ': ' . $r['detail']);
t_ok('426: the panel says what it means and what to do', !$r['ok'] && $r['http'] === 426 && strpos($text, 'version of HTTP') !== false && strpos($text, '426 Upgrade Required') !== false && strpos($text, 'Paste or upload a list') !== false
	&& gp_feed_error_text('http: 503') === gp_t('feed_err_http') . ' (503)', $text);
t_ok('a cut list has its own message', strpos(gp_feed_error_text(gp_feed_fetch('https://feeds.test/cut-chunk')['error']), 'cut off or damaged') !== false);
unset($GLOBALS['gp_feed_transport']);

// ---- the panel's look at its own data directory uses HTTP too: a web server that refuses 1.0 must not hide an exposed file
$r = gp_data_probe_fetch('feeds.test:' . $PORT, '/data/users.json', true);
t_ok('the check for an exposed data directory works with a server that refuses HTTP/1.0', is_array($r) && $r['code'] === 200 && strpos($r['body'], '"password_hash"') !== false, json_encode($r));

echo "\nPASS $PASS  FAIL $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
