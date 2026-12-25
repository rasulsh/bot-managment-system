<?php
// Shared by the request-flow tests (classic-golden.php, strong-test.php): a small Redis client, the test rules, PHP's
// built-in server with scripts/dev-router.php and one raw HTTP request. Test tooling only.
// Uses the globals $ROOT (the tree under test), $WORK (a temp dir) and $RPORT (the test's Redis).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function redis_cmd(array $args) {
	global $RPORT;
	static $s = null;
	if ($s === null) {
		$s = @fsockopen('127.0.0.1', $RPORT, $e, $m, 1.0);
		if (!$s) { fwrite(STDERR, "flow test: no Redis on $RPORT\n"); exit(2); }
		stream_set_timeout($s, 2);
	}
	fwrite($s, gv_resp_encode($args));
	$read = function () use (&$read, &$s) {
		$line = rtrim((string)fgets($s), "\r\n");
		$t = substr($line, 0, 1);
		$v = substr($line, 1);
		if ($t === '+' || $t === '-') { return $v; }
		if ($t === ':') { return (int)$v; }
		if ($t === '$') {
			if ((int)$v < 0) { return null; }
			$n = (int)$v + 2;
			$d = '';
			while (strlen($d) < $n) { $d .= fread($s, $n - strlen($d)); }
			return substr($d, 0, -2);
		}
		if ($t === '*') {
			$out = array();
			for ($i = 0; $i < (int)$v; $i++) { $out[] = $read(); }
			return $out;
		}
		return null;
	};
	return $read();
}

function write_rules() {
	global $WORK, $ROOT;
	$rule = function ($id, $action, $path, $prio) {
		return array('id' => $id, 'name' => $id, 'enabled' => true, 'mode' => 'enforce', 'action' => $action, 'priority' => $prio,
			'skip_verified_bots' => true, 'ua' => null, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array($path)), 'country' => null,
			'asn' => null, 'expires_at' => 0, 'pow_bits' => 0, 'note' => '', 'created_by' => '', 'created_at' => 0, 'updated_at' => 0);
	};
	$rules = array($rule('cap', 'captcha', '/shop', 10), $rule('blk', 'block', '/blocked', 20), $rule('chl', 'challenge', '/check', 30));
	file_put_contents($WORK . '/rules.json', json_encode(array('rules' => $rules)));
	$read = gv_rules_read($WORK . '/rules.json');
	if (count($read) !== 3) { fwrite(STDERR, "flow test: the test rules were not accepted\n"); exit(2); }
	file_put_contents($WORK . '/rules.cache.php', gv_rules_cache_source($read));
}

$SERVERS = array();
function start_server($port, array $env) {
	global $ROOT, $WORK, $SERVERS;
	$env = array_merge(getenv(), array('GV_RULES' => $WORK . '/rules.json', 'GV_DEV_CONFIG' => $WORK . '/config.php',
		'GV_OVERLAY' => $WORK . '/overlay.json', 'GV_GEO_DIR' => $WORK . '/geo', 'PHP_CLI_SERVER_WORKERS' => '1'), $env);
	$cmd = array(PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', '127.0.0.1:' . $port, $ROOT . '/scripts/dev-router.php');
	$p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $WORK . "/php-$port.log", 'a'), 2 => array('file', $WORK . "/php-$port.log", 'a')), $pipes, $ROOT, $env);
	$SERVERS[] = $p;
	for ($i = 0; $i < 100; $i++) {
		$s = @fsockopen('127.0.0.1', $port, $e, $m, 0.2);
		if ($s) { fclose($s); return; }
		usleep(50000);
	}
	fwrite(STDERR, "flow test: the server on port $port did not start\n");
	exit(2);
}
register_shutdown_function(function () { global $SERVERS; foreach ($SERVERS as $p) { if (is_resource($p)) { proc_terminate($p); proc_close($p); } } });

// ------------------------------------------------------------------ one request

// array(status, headers[[name, value]], body)
function http($port, $method, $path, array $headers) {
	$s = fsockopen('127.0.0.1', $port, $e, $m, 2.0);
	if (!$s) { fwrite(STDERR, "flow test: cannot connect to $port\n"); exit(2); }
	stream_set_timeout($s, 10);
	$req = "$method $path HTTP/1.1\r\nHost: shop.test\r\nConnection: close\r\n";
	foreach ($headers as $k => $v) { $req .= "$k: $v\r\n"; }
	if ($method === 'POST') { $req .= "Content-Length: 0\r\n"; }
	fwrite($s, $req . "\r\n");
	$raw = stream_get_contents($s);
	fclose($s);
	list($head, $body) = array_pad(explode("\r\n\r\n", (string)$raw, 2), 2, '');
	$lines = explode("\r\n", $head);
	$status = (int)(explode(' ', array_shift($lines))[1] ?? 0);
	$h = array();
	foreach ($lines as $l) {
		list($k, $v) = array_pad(explode(':', $l, 2), 2, '');
		$h[] = array(strtolower($k), trim($v));
	}
	return array($status, $h, $body);
}

