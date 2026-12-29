<?php
// Bot Guard Redis self-test. Run: php scripts/redis-selftest.php
// Spawns its own throwaway redis-server instances (no auth, requirepass, ACL,
// unix socket) and exercises the guard's Redis contract against each:
// round trips per path, fail-fast, circuit breaker, error log, authentication,
// db selection and key prefix isolation.
// Exit code 0 when every non-SKIP assertion passes, 1 otherwise.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
require __DIR__ . '/../guard/guard.php';

$GV_PASS = 0; $GV_FAIL = 0; $GV_SKIP = 0;
function t_ok($name, $cond) {
	global $GV_PASS, $GV_FAIL;
	if ($cond) { $GV_PASS++; echo "PASS  $name\n"; } else { $GV_FAIL++; echo "FAIL  $name\n"; }
}
function t_skip($name, $why) { global $GV_SKIP; $GV_SKIP++; echo "SKIP  $name ($why)\n"; }
function t_section($name) { echo "\n-- $name\n"; }

// ---- scaffolding ---------------------------------------------------------

$T_DIR = sys_get_temp_dir() . '/gv-redis-selftest-' . getmypid();
// Redis instances on $P to $P + 3; nothing listens on $P + 6, + 7 and + 9. scripts/test-all.sh gives every suite its own ports.
$P = (int)(getenv('GV_TEST_PORT') ?: 63790) + 10;
@mkdir($T_DIR, 0775, true);
$T_PIDS = array();
$T_AUDIT_PATH = gv_panel_data_path('audit.jsonl');
$T_AUDIT_BACKUP = is_file($T_AUDIT_PATH) ? file_get_contents($T_AUDIT_PATH) : null;

function t_cleanup() {
	global $T_DIR, $T_PIDS, $T_AUDIT_BACKUP, $T_AUDIT_PATH;
	// The panel tests enqueue jobs, which append to the real audit trail (data/panel/audit.jsonl):
	// put it back exactly as it was.
	$audit = $T_AUDIT_PATH;
	if ($T_AUDIT_BACKUP === null) { @unlink($audit); } else { @file_put_contents($audit, $T_AUDIT_BACKUP); }
	foreach ((array)@glob($T_DIR . '/redis-*.pid') as $pf) { $T_PIDS[] = (int)trim((string)@file_get_contents($pf)); }
	foreach ($T_PIDS as $pid) { if ($pid > 1) { @posix_kill($pid, 15); } }
	usleep(200000);
	$files = @glob($T_DIR . '/{,.}*', GLOB_BRACE);
	foreach ((array)$files as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)@glob($T_DIR . '/*', GLOB_ONLYDIR) as $d) {
		foreach ((array)@glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
		@rmdir($d);
	}
	@rmdir($T_DIR);
}
register_shutdown_function('t_cleanup');

// Start a redis-server with extra args. Returns array(port, sock) or null.
function t_redis_start($port, array $extra = array(), $sock = '') {
	global $T_DIR, $T_PIDS;
	// GV_REDIS_BIN selects the server under test (CI runs the suite against several
	// Redis major versions).
	$bin = (string)getenv('GV_REDIS_BIN');
	if ($bin === '') { $bin = trim((string)@shell_exec('command -v redis-server 2>/dev/null')); }
	if ($bin === '') { return null; }
	$pid = $T_DIR . '/redis-' . $port . '.pid';
	$cmd = escapeshellarg($bin) . ' --port ' . (int)$port . ' --bind 127.0.0.1 --save "" --appendonly no'
		. ' --daemonize yes --pidfile ' . escapeshellarg($pid) . ' --dir ' . escapeshellarg($T_DIR);
	if ($sock !== '') { $cmd .= ' --unixsocket ' . escapeshellarg($sock) . ' --unixsocketperm 700'; }
	foreach ($extra as $e) { $cmd .= ' ' . $e; }
	@shell_exec($cmd . ' >/dev/null 2>&1');
	for ($i = 0; $i < 50; $i++) {
		$c = @stream_socket_client('tcp://127.0.0.1:' . $port, $en, $es, 0.2);
		if ($c) {
			fclose($c);
			if (is_file($pid)) { $T_PIDS[] = (int)trim(file_get_contents($pid)); }
			return array($port, $sock);
		}
		usleep(100000);
	}
	return null;
}

function t_cfg(array $redis = array(), array $over = array()) {
	global $T_DIR, $P;
	$d = array(
		'secret' => 'rt-secret', 'cookie_name' => '_gv', 'token_ttl' => 604800, 'nonce_ttl' => 120,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true),
		'signals' => array('reputation' => true, 'ml' => true, 'clf' => true),
		'holdout_pct' => 0, 'capture_outcomes' => false,
		'limits' => array('window' => 60, 'device' => 1000, 'ip_ua' => 1000, 'ip' => 1000, 'bot' => 1000),
		'honeypot_path' => '/old-archive', 'exempt_paths' => array(), 'known_bots' => array('googlebot'),
		'log_dir' => $T_DIR . '/logs',
		'redis' => array_merge(array('host' => '127.0.0.1', 'port' => $P, 'timeout' => 0.05,
			'breaker_ttl' => 5), $redis),
	);
	return array_replace_recursive($d, $over);
}

// Write a config file and run one guarded request in a child process.
function t_probe(array $cfg, array $server = array(), array $cookie = array()) {
	global $T_DIR;
	$path = $T_DIR . '/cfg-' . md5(serialize($cfg)) . '.php';
	file_put_contents($path, '<?php if (!defined("GV_BOOT")) { exit; } return ' . var_export($cfg, true) . ';');
	$in = json_encode(array('config' => $path, 'server' => $server, 'cookie' => $cookie));
	// E_ALL with display_errors on: any notice or deprecation the guard raises on
	// the way to the host application would be printed into its response, and
	// shows up here as guard output (bytes > 0).
	$cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 -d html_errors=0 '
		. escapeshellarg(__DIR__ . '/request-probe.php');
	$p = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	fwrite($pipes[0], $in); fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	proc_close($p);
	$lines = array_filter(explode("\n", trim($out)));
	$r = json_decode((string)end($lines), true);
	return is_array($r) ? $r : array('rt' => -1, 'bytes' => -1, 'ms' => -1);
}

// Last decision row in the guard log of $cfg.
function t_lastrow(array $cfg) {
	$files = glob($cfg['log_dir'] . '/guard-*.jsonl');
	if (!$files) { return null; }
	$lines = file(end($files), FILE_IGNORE_NEW_LINES);
	return json_decode(end($lines), true);
}

function t_nav() {
	return array('HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36',
		'HTTP_ACCEPT' => 'text/html,application/xhtml+xml', 'HTTP_ACCEPT_LANGUAGE' => 'en',
		'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_ACCEPT_ENCODING' => 'gzip', 'HTTP_CONNECTION' => 'keep-alive',
		'HTTP_HOST' => 'x', 'HTTP_COOKIE' => 'a=b', 'HTTP_UPGRADE_INSECURE_REQUESTS' => '1');
}

function t_rm_logs() {
	global $T_DIR;
	foreach ((array)glob($T_DIR . '/logs/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
}

// ---- servers --------------------------------------------------------------

$plain = t_redis_start($P);
if (!$plain) {
	t_skip('redis suite', 'redis-server not available');
	echo "\nPASS $GV_PASS  FAIL $GV_FAIL  SKIP $GV_SKIP\n";
	exit(0);
}
$R = array('host' => '127.0.0.1', 'port' => $P);
$cx = gv_redis_connect($R + array('timeout' => 0.2));
gv_redis_cmd($cx, array('FLUSHALL'));

// LOG-9: the honeypot mark is per DEVICE when the client has one, per IPv6 /64, and per IPv4 address with a short TTL
gv_redis_cmd($cx, array('FLUSHALL'));
$c6 = t_cfg(array(), array('honeypot_ip_ttl' => 900));
$hp6 = t_nav(); $hp6['REQUEST_URI'] = '/old-archive'; $hp6['REMOTE_ADDR'] = '2001:db8:aa:bb:1:2:3:4';
t_probe($c6, $hp6);
t_ok('LOG-9: an IPv6 client without a device is marked by its /64 for 7 days (a rotating address inside it keeps the mark)',
	gv_redis_cmd($cx, array('GET', 'gv:hpn:2001:db8:aa:bb::/64')) === '1' && gv_redis_cmd($cx, array('TTL', 'gv:hpn:2001:db8:aa:bb::/64')) > 600000);
$hp4 = t_nav(); $hp4['REQUEST_URI'] = '/old-archive'; $hp4['REMOTE_ADDR'] = '198.51.100.40';
t_probe($c6, $hp4);
t_ok('LOG-9: an IPv4 client without a device is marked for honeypot_ip_ttl (900 s here), not 7 days (everyone behind one carrier address used to get +40 for a week)',
	gv_redis_cmd($cx, array('GET', 'gv:hpn:198.51.100.40')) === '1' && ($ttl4 = gv_redis_cmd($cx, array('TTL', 'gv:hpn:198.51.100.40'))) > 0 && $ttl4 <= 900);
$other = t_nav(); $other['REMOTE_ADDR'] = '198.51.100.40';
$o1 = t_probe($c6, $other);
$ro = t_lastrow($c6);
t_ok('LOG-9: ...and the address is scored with HP_HIST while the mark lives', in_array('HP_HIST', (array)$ro['rs'], true));
gv_redis_cmd($cx, array('DEL', 'gv:hpn:198.51.100.40'));
$o2 = t_probe($c6, $other);
t_ok('LOG-9: ...and without it once the mark has expired', !in_array('HP_HIST', (array)t_lastrow($c6)['rs'], true));
gv_redis_cmd($cx, array('FLUSHALL'));

// --------------------------------------------------------------------------
t_section('Pipeline primitive');

$conn = gv_redis_connect($R + array('timeout' => 0.2));
gv_redis_rt(true);
$r = gv_redis_pipeline($conn, array(array('SET', 'pp:a', '1'), array('GET', 'pp:a'), array('GET', 'pp:none'),
	array('INCR', 'pp:a'), array('INCR', 'pp:x', 'extra'), array('PING')));
t_ok('a pipeline is one round trip', gv_redis_rt() === 1);
t_ok('a pipeline returns one reply per command, in order',
	is_array($r) && $r[0] === 'OK' && $r[1] === '1' && $r[2] === null && $r[3] === 2 && $r[5] === 'PONG');
t_ok('an error reply fails only its own command', $r[4] === false);
t_ok('an error reply does not kill the connection', gv_redis_alive($conn) && gv_r_get($conn, 'pp:a') === '2');
t_ok('an empty pipeline is a no-op', gv_redis_pipeline($conn, array()) === array());
t_ok('a pipeline on a dead connection returns false', gv_redis_pipeline(false, array(array('PING'))) === false);
gv_redis_cmd($conn, array('LPUSH', 'pp:l', 'a', 'b'));
$ml = gv_redis_cmd($conn, array('LRANGE', 'pp:l', '0', '-1'));
t_ok('multi-bulk replies parse into arrays', $ml === array('b', 'a'));
gv_redis_close($conn);

// --------------------------------------------------------------------------
t_section('Counters never exist without a TTL');

$conn = gv_redis_connect($R + array('timeout' => 0.2));
gv_redis_cmd($conn, array('DEL', 'ct:a', 'ct:b'));
t_ok('first bump counts 1, then 2, 3', gv_bump($conn, 'ct:a', 60) === 1 && gv_bump($conn, 'ct:a', 60) === 2
	&& gv_bump($conn, 'ct:a', 60) === 3);
t_ok('the first bump leaves a TTL', (int)gv_redis_cmd($conn, array('TTL', 'ct:a')) > 0);
// The expiry race: the key exists WITHOUT a TTL (as if it expired between SET NX
// and INCR and INCR re-created it bare).
gv_redis_cmd($conn, array('SET', 'ct:b', '5'));
t_ok('a TTL-less counter still counts on', gv_bump($conn, 'ct:b', 60) === 6);
t_ok('a TTL-less counter is repaired with an EXPIRE', (int)gv_redis_cmd($conn, array('TTL', 'ct:b')) > 0);
$counts = gv_bump_many($conn, array(array('ct:m1', 60), array('ct:m2', 60), array('ct:m1', 60)));
t_ok('several counters are bumped in one call, in order', $counts === array(1, 1, 2));
gv_redis_rt(true);
gv_bump_many($conn, array(array('ct:m3', 60), array('ct:m4', 60), array('ct:m5', 60)));
t_ok('three counters cost one round trip', gv_redis_rt() === 1);
gv_redis_close($conn);

// --------------------------------------------------------------------------
t_section('Round trips per request path (healthy Redis)');

$cfg = t_cfg();
$tok = gv_tok_make('rt-secret');
$dev = gv_tok_check($tok, 'rt-secret', 604800);
gv_redis_cmd($cx, array('FLUSHALL'));
t_rm_logs();
$p = t_probe($cfg, t_nav(), array('_gv' => $tok));
$row = t_lastrow($cfg);
t_ok('a tokened navigation costs at most 2 round trips (' . $p['rt'] . ')', $p['rt'] >= 1 && $p['rt'] <= 2);
t_ok('a tokened navigation is allowed with zero guard output', $row['act'] === 'allow' && $p['bytes'] === 0);
t_ok('a tokened navigation counted its three counters', $row['cd'] === 1 && $row['ciu'] === 1 && $row['ci'] === 1 && $row['rd'] === 0);

$p = t_probe($cfg, t_nav());
t_ok('a token-less navigation (challenge) costs at most 2 round trips (' . $p['rt'] . ')', $p['rt'] <= 2);

gv_redis_cmd($cx, array('SET', 'gv:allow:' . $dev, '1', 'EX', '60'));
$p = t_probe($cfg, t_nav(), array('_gv' => $tok));
$row = t_lastrow($cfg);
t_ok('an allow override costs 1 round trip and counts nothing', $p['rt'] === 1 && $row['act'] === 'allow_override' && $row['cd'] === 0);
gv_redis_cmd($cx, array('DEL', 'gv:allow:' . $dev));

$bot = t_nav(); $bot['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
gv_redis_cmd($cx, array('SET', 'gv:botok:198.51.100.9', '1', 'EX', '60'));
gv_redis_cmd($cx, array('DEL', 'gv:rb:198.51.100.9', 'gv:ri:198.51.100.9'));
$p = t_probe($cfg, $bot);
$row = t_lastrow($cfg);
t_ok('a verified bot costs at most 2 round trips (' . $p['rt'] . ')', $p['rt'] <= 2);
t_ok('the bot pass bumps only rb', $row['act'] === 'allow_bot' && $row['botv'] === 'ok'
	&& gv_redis_cmd($cx, array('GET', 'gv:rb:198.51.100.9')) === '1'
	&& gv_redis_cmd($cx, array('GET', 'gv:ri:198.51.100.9')) === null);
gv_redis_cmd($cx, array('DEL', 'gv:botok:198.51.100.9'));

$hp = t_nav(); $hp['REQUEST_URI'] = '/old-archive';
$p = t_probe($cfg, $hp);
$row = t_lastrow($cfg);
t_ok('the honeypot costs at most 2 round trips (' . $p['rt'] . ') and fires', $p['rt'] <= 2 && $row['act'] === '404_hp'
	&& gv_redis_cmd($cx, array('GET', 'gv:hpn:198.51.100.9')) === '1' && gv_redis_cmd($cx, array('TTL', 'gv:hpn:198.51.100.9')) <= 3600
	&& gv_redis_cmd($cx, array('GET', 'gv:hp:198.51.100.9')) === null);
t_ok('the honeypot fires even with every enforce toggle off', (function () use ($cx) {
	global $T_DIR;
	gv_redis_cmd($cx, array('DEL', 'gv:hpn:198.51.100.9'));
	$c = t_cfg(array(), array('enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)));
	$hp = t_nav(); $hp['REQUEST_URI'] = '/old-archive';
	t_probe($c, $hp);
	return gv_redis_cmd($cx, array('GET', 'gv:hpn:198.51.100.9')) === '1';
})());
gv_redis_cmd($cx, array('FLUSHALL'));

// --------------------------------------------------------------------------
t_section('No guard output on any allow path (E_ALL, display_errors=1)');

gv_redis_cmd($cx, array('FLUSHALL'));
$tokq = gv_tok_make('rt-secret');
$devq = gv_tok_check($tokq, 'rt-secret', 604800);
$paths = array();
$paths['allow'] = t_probe(t_cfg(), t_nav(), array('_gv' => $tokq));
$ex = t_nav(); $ex['REQUEST_URI'] = '/exempt-me/x';
$paths['exempt'] = t_probe(t_cfg(array(), array('exempt_paths' => array('/exempt-me'))), $ex);
gv_redis_cmd($cx, array('SET', 'gv:botok:198.51.100.9', '1', 'EX', '60'));
$gb = t_nav(); $gb['HTTP_USER_AGENT'] = 'Googlebot/2.1';
$paths['allow_bot'] = t_probe(t_cfg(), $gb);
gv_redis_cmd($cx, array('DEL', 'gv:botok:198.51.100.9'));
gv_redis_cmd($cx, array('SET', 'gv:allow:' . $devq, '1', 'EX', '60'));
$paths['allow_override'] = t_probe(t_cfg(), t_nav(), array('_gv' => $tokq));
gv_redis_cmd($cx, array('DEL', 'gv:allow:' . $devq));
$paths['monitor allow (challenge would fire)'] = t_probe(t_cfg(array(), array('enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false))), t_nav());
$paths['Redis down'] = t_probe(t_cfg(array('port' => $P + 6), array('log_dir' => $T_DIR . '/q-down')), t_nav(), array('_gv' => $tokq));
$paths['config unreadable (fail-open)'] = t_probe(array('redis' => 'not-an-array', 'secret' => 'x', 'log_dir' => $T_DIR . '/q-bad'), t_nav());
foreach ($paths as $label => $res) {
	t_ok("zero bytes of guard output: $label", $res['bytes'] === 0 && $res['code'] === false);
}

t_section('Swallowed exceptions are logged (config that does not parse)');

$defdir = realpath(__DIR__ . '/..') . '/logs';
$errlog = $defdir . '/guard-errors.log';
$had_dir = is_dir($defdir);
$old_err = is_file($errlog) ? file_get_contents($errlog) : null;
foreach ((array)glob($defdir . '/.err-guard_exception') as $m) { @unlink($m); }
@unlink($errlog);
$badcfg = $T_DIR . '/syntax-error.php';
file_put_contents($badcfg, "<?php if (!defined('GV_BOOT')) { exit; }\nreturn array('secret' => ;\n");
$sock = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$sn = stream_socket_get_name($sock, false);
$sport = (int)substr($sn, strrpos($sn, ':') + 1);
fclose($sock);
$srv = proc_open(escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $sport . ' ' . escapeshellarg(__DIR__ . '/dev-router.php'),
	array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $sp, null, array('GV_DEV_CONFIG' => $badcfg));
usleep(700000);
$resp = @file_get_contents('http://127.0.0.1:' . $sport . '/', false, stream_context_create(array('http' => array('ignore_errors' => true))));
proc_terminate($srv);
t_ok('a config that does not parse still serves the site (fail-open)', is_string($resp) && strpos($resp, 'OK') !== false);
$logged = is_file($errlog) ? file_get_contents($errlog) : '';
t_ok('...and the exception is recorded in guard-errors.log', strpos($logged, 'guard_exception') !== false && strpos($logged, 'ParseError') !== false);
@unlink($errlog);
foreach ((array)glob($defdir . '/.err-guard_exception') as $m) { @unlink($m); }
if ($old_err !== null) { file_put_contents($errlog, $old_err); }
if (!$had_dir) { @rmdir($defdir); }

// --------------------------------------------------------------------------
t_section('Fail-fast and the late-reply hazard');

$hole = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$hn = stream_socket_get_name($hole, false);
$hole_port = (int)substr($hn, strrpos($hn, ':') + 1);
$HR = array('host' => '127.0.0.1', 'port' => $hole_port, 'timeout' => 0.05);
$L = $T_DIR . '/ff';
$conn = gv_redis_connect($HR, $L);
$t = microtime(true);
$a = gv_redis_cmd($conn, array('GET', 'k1'));
$first = microtime(true) - $t;
$t = microtime(true);
$b = gv_redis_cmd($conn, array('GET', 'k2'));
$c2 = gv_redis_pipeline($conn, array(array('GET', 'k3'), array('GET', 'k4')));
$rest = microtime(true) - $t;
t_ok('a stalled command fails after one timeout (' . round($first * 1000) . ' ms)', $a === false && $first < 0.5);
t_ok('the connection is closed after the first failure', !gv_redis_alive($conn));
t_ok('later commands are instant no-ops (' . round($rest * 1000, 2) . ' ms)', $b === false && $c2 === false && $rest < 0.01);

// Late reply: the server answers AFTER the client gave up. Nothing may read it.
$conn = gv_redis_connect($HR, $L, false);
gv_redis_cmd($conn, array('GET', 'late'));            // times out, connection dropped
$srv = @stream_socket_accept($hole, 0.2);
if ($srv) {
	@fwrite($srv, "\$4\r\nLATE\r\n");                  // the late reply
	usleep(20000);
}
$again = gv_redis_cmd($conn, array('GET', 'next'));
t_ok('a late reply is never consumed by a later command', $again === false && !gv_redis_alive($conn));
$conn2 = gv_redis_connect($HR, $L, false);
t_ok('a fresh connection starts clean', $conn2 !== false && gv_redis_alive($conn2));
gv_redis_close($conn2);

// --------------------------------------------------------------------------
t_section('Black hole and refused port (full request)');

$cfgH = t_cfg(array('port' => $hole_port), array('log_dir' => $T_DIR . '/hole'));
@mkdir($T_DIR . '/hole');
$tok = gv_tok_make('rt-secret');
$base = t_probe(t_cfg(array('port' => $P), array('log_dir' => $T_DIR . '/ok')), t_nav(), array('_gv' => $tok));
$p1 = t_probe($cfgH, t_nav(), array('_gv' => $tok));
$row = t_lastrow($cfgH);
t_ok('black hole: the request pays about one timeout, not N (' . $p1['ms'] . ' ms)', $p1['ms'] < 400);
t_ok('black hole: logged degraded (rd=1) and still allowed with zero output',
	$row['rd'] === 1 && $row['act'] === 'allow' && $p1['bytes'] === 0);
// One read that timed out may be a pause, not an outage: it leaves a strike and
// the breaker arms on the second one.
t_ok('black hole: one timeout leaves a strike, the breaker is not armed yet',
	is_file($T_DIR . '/hole/.redis-slow') && !is_file($T_DIR . '/hole/.redis-down'));
$p1b = t_probe($cfgH, t_nav(), array('_gv' => $tok));
t_ok('black hole: the second timeout arms the breaker', is_file($T_DIR . '/hole/.redis-down') && $p1b['bytes'] === 0);
$p2 = t_probe($cfgH, t_nav(), array('_gv' => $tok));
t_ok('black hole: the next request skips Redis entirely (' . $p2['ms'] . ' ms, rt ' . $p2['rt'] . ')',
	$p2['rt'] === 0 && $p2['ms'] < $p1['ms'] && $p2['ms'] < 30);
$row = t_lastrow($cfgH);
t_ok('black hole: a skipped request is still logged rd=1', $row['rd'] === 1);
t_ok('the error log names the failure', is_file($T_DIR . '/hole/guard-errors.log')
	&& strpos(file_get_contents($T_DIR . '/hole/guard-errors.log'), 'redis_timeout') !== false);
fclose($hole);

$dead_port = $P + 9;
$cfgD = t_cfg(array('port' => $dead_port), array('log_dir' => $T_DIR . '/dead'));
$p = t_probe($cfgD, t_nav(), array('_gv' => $tok));
$row = t_lastrow($cfgD);
t_ok('connection refused: no measurable delay (' . $p['ms'] . ' ms) and rd=1', $p['ms'] < 100 && $row['rd'] === 1);
t_ok('connection refused: the error log says redis_connect',
	strpos(file_get_contents($T_DIR . '/dead/guard-errors.log'), 'redis_connect') !== false);

// --------------------------------------------------------------------------
t_section('Circuit breaker window and probe');

$BL = $T_DIR . '/br';
$M = $BL . '/.redis-down';
@mkdir($BL);
$bcfg = $R + array('timeout' => 0.2, 'breaker_ttl' => 5);
touch($M, time() - 2);
t_ok('inside the window the connect is skipped', gv_redis_connect($bcfg, $BL) === false);
touch($M, time() - 10);
$probe = gv_redis_connect($bcfg, $BL);
t_ok('after the window the first request probes', $probe !== false);
clearstatcache(true, $M);
$mt = filemtime($M);
t_ok('the prober refreshed the marker BEFORE probing (no herd)', time() - $mt < 2);
t_ok('a concurrent request still skips', gv_redis_connect($bcfg, $BL) === false);
gv_redis_ctx(array('probe' => true));     // (that call reset the per-request flag; a real request connects once)
gv_redis_cmd($probe, array('PING'));
clearstatcache(true, $M);
t_ok('a successful command clears the marker', !is_file($M));
gv_redis_close($probe);
touch($M, time() - 10);
t_ok('breaker_ttl 0 disables the breaker', ($c = gv_redis_connect($bcfg + array('breaker_ttl' => 0), $BL)) !== false);
gv_redis_close($c);
t_ok('the panel can bypass the breaker', ($c = gv_redis_connect($bcfg, $BL, false)) !== false);
gv_redis_close($c);
@unlink($M);

// --------------------------------------------------------------------------
t_section('Error log');

$EL = $T_DIR . '/el';
gv_errlog('alpha', 'first', $EL);
gv_errlog('alpha', 'second', $EL);
gv_errlog('beta', 'other', $EL);
$lines = file($EL . '/guard-errors.log', FILE_IGNORE_NEW_LINES);
t_ok('one line per code per minute', count($lines) === 2);
t_ok('a line carries timestamp, code and message', preg_match('/^\S+ alpha first$/', $lines[0]) === 1);
gv_errlog('bad code!', "line\nbreak", $EL);
$all = file_get_contents($EL . '/guard-errors.log');
t_ok('codes and messages are sanitised to one line', substr_count($all, "\n") === 3);


// ==========================================================================
// Work item 3: authentication, db selection, key prefix
// ==========================================================================

$ver = '';
$info = (string)gv_redis_cmd($cx, array('INFO', 'server'));
if (preg_match('/redis_version:(\S+)/', $info, $m)) { $ver = $m[1]; }
$major = (int)$ver;
echo "\n(redis-server $ver)\n";

// What does this server really say to AUTH when no password is configured?
$raw = @stream_socket_client('tcp://127.0.0.1:' . $P, $en, $es, 1);
fwrite($raw, gv_resp_encode(array('AUTH', 'whatever')));
echo "(observed reply to AUTH without a configured password: " . trim((string)fgets($raw)) . ")\n";
fclose($raw);

$auth = t_redis_start($P + 1, array('--requirepass', 's3cret'));
$acl  = t_redis_start($P + 2);
$sock = $T_DIR . '/redis.sock';
$unix = t_redis_start($P + 3, array(), $sock);
if ($acl && $major >= 6) {
	$ac = gv_redis_connect(array('port' => $P + 2, 'timeout' => 0.2));
	gv_redis_cmd($ac, array('ACL', 'SETUSER', 'gvuser', 'on', '>aclpass', '~*', '+@all'));
	gv_redis_close($ac);
}

function t_mkdir_log($name) { global $T_DIR; $d = $T_DIR . '/' . $name; @mkdir($d); return $d; }

// --------------------------------------------------------------------------
t_section('Authentication modes');

$LD = t_mkdir_log('auth1');
$c = gv_redis_connect(array('port' => $P, 'timeout' => 0.2), $LD);
t_ok('no auth server, no password: works exactly as before', $c && gv_redis_cmd($c, array('PING')) === 'PONG');
gv_redis_rt(true); gv_redis_close($c);
$c = gv_redis_connect(array('port' => $P, 'timeout' => 0.2), $LD);
t_ok('no password and db 0: the handshake costs zero round trips', gv_redis_rt() === 0);
gv_redis_close($c);

if (!$auth) { t_skip('requirepass matrix', 'could not start a second redis'); }
else {
	$LD = t_mkdir_log('auth2');
	gv_redis_rt(true);
	$c = gv_redis_connect(array('port' => $P + 1, 'timeout' => 0.2, 'password' => 's3cret'), $LD);
	t_ok('requirepass + correct password: works', $c && gv_redis_cmd($c, array('PING')) === 'PONG');
	t_ok('AUTH costs exactly one extra round trip', gv_redis_rt() === 2);
	gv_redis_close($c);

	$LD = t_mkdir_log('auth3');
	$c = gv_redis_connect(array('port' => $P + 1, 'timeout' => 0.2, 'password' => 'WRONG-pass'), $LD);
	t_ok('requirepass + wrong password: degraded (no connection)', $c === false);
	t_ok('wrong password arms the breaker', is_file($LD . '/.redis-down'));
	t_ok('wrong password is logged as redis_auth', strpos((string)@file_get_contents($LD . '/guard-errors.log'), 'redis_auth') !== false);
	t_ok('the password never appears in the error log', strpos((string)@file_get_contents($LD . '/guard-errors.log'), 'WRONG-pass') === false);

	$LD = t_mkdir_log('auth4');
	$c = gv_redis_connect(array('port' => $P + 1, 'timeout' => 0.2), $LD);
	$r = $c ? gv_redis_cmd($c, array('GET', 'x')) : false;
	t_ok('requirepass + no password: the first command fails and the connection dies', $r === false && !gv_redis_alive($c));
	t_ok('requirepass + no password is logged as redis_auth', strpos((string)@file_get_contents($LD . '/guard-errors.log'), 'redis_auth') !== false);

	// Full requests: the site must keep working (200, zero guard output, rd=1).
	$tok = gv_tok_make('rt-secret');
	foreach (array('wrong password' => array('password' => 'nope'), 'no password' => array()) as $label => $extra) {
		$cfgA = t_cfg(array('port' => $P + 1) + $extra, array('log_dir' => t_mkdir_log('auth-' . md5($label))));
		$p = t_probe($cfgA, t_nav(), array('_gv' => $tok));
		$row = t_lastrow($cfgA);
		t_ok("requirepass + $label: the request is allowed, untouched and logged rd=1",
			$p['bytes'] === 0 && $row['act'] === 'allow' && $row['rd'] === 1);
	}
	$cfgA = t_cfg(array('port' => $P + 1, 'password' => 's3cret'), array('log_dir' => t_mkdir_log('auth-ok')));
	$p = t_probe($cfgA, t_nav(), array('_gv' => $tok));
	$row = t_lastrow($cfgA);
	t_ok('requirepass + correct password: a full request counts (rd=0, ci=1), 3 round trips incl. AUTH',
		$row['rd'] === 0 && $row['ci'] === 1 && $p['rt'] === 3);
}

$LD = t_mkdir_log('auth5');
$c = gv_redis_connect(array('port' => $P, 'timeout' => 0.2, 'password' => 'unneeded'), $LD);
t_ok('no auth server + password set: still works', $c && gv_redis_cmd($c, array('PING')) === 'PONG');
t_ok('...and the mismatch is noted once in the error log',
	strpos((string)@file_get_contents($LD . '/guard-errors.log'), 'redis_auth_unneeded') !== false);
t_ok('...without arming the breaker', !is_file($LD . '/.redis-down'));
gv_redis_close($c);

if ($acl && $major >= 6) {
	$LD = t_mkdir_log('acl');
	$c = gv_redis_connect(array('port' => $P + 2, 'timeout' => 0.2, 'username' => 'gvuser', 'password' => 'aclpass'), $LD);
	t_ok('ACL user + password: works', $c && gv_redis_cmd($c, array('SET', 'acl:k', '1')) === 'OK');
	gv_redis_close($c);
	$c = gv_redis_connect(array('port' => $P + 2, 'timeout' => 0.2, 'username' => 'gvuser', 'password' => 'bad'), $LD);
	t_ok('ACL user + wrong password: degraded', $c === false);
} else {
	t_skip('ACL user', 'needs Redis >= 6 (found ' . $ver . ')');
}

if ($unix) {
	$LD = t_mkdir_log('unix');
	$c = gv_redis_connect(array('socket' => $sock, 'port' => 1, 'timeout' => 0.2), $LD);
	t_ok('unix socket: works and ignores host/port', $c && gv_redis_cmd($c, array('PING')) === 'PONG');
	gv_redis_close($c);
	$cfgU = t_cfg(array('socket' => $sock, 'port' => 1), array('log_dir' => t_mkdir_log('unix2')));
	$tok = gv_tok_make('rt-secret');
	$p = t_probe($cfgU, t_nav(), array('_gv' => $tok));
	$row = t_lastrow($cfgU);
	t_ok('unix socket: a full request counts and costs at most 2 round trips', $row['rd'] === 0 && $row['ci'] === 1 && $p['rt'] <= 2);
} else {
	t_skip('unix socket', 'could not start redis on a socket');
}

$LD = t_mkdir_log('db');
$c = gv_redis_connect(array('port' => $P, 'timeout' => 0.2, 'db' => 1), $LD);
gv_redis_cmd($c, array('SET', 'dbtest:k', 'in-db-1'));
gv_redis_close($c);
$c0 = gv_redis_connect(array('port' => $P, 'timeout' => 0.2), $LD);
$c1 = gv_redis_connect(array('port' => $P, 'timeout' => 0.2, 'db' => 1), $LD);
t_ok('db = 1: keys land in db 1 and not in db 0', gv_r_get($c1, 'dbtest:k') === 'in-db-1' && gv_r_get($c0, 'dbtest:k') === null);
gv_redis_close($c0); gv_redis_close($c1);
$c = gv_redis_connect(array('port' => $P, 'timeout' => 0.2, 'db' => 9999), $LD);
t_ok('an impossible db is a failed connection, not a fatal', $c === false);

// --------------------------------------------------------------------------
t_section('Key prefix');

t_ok('an empty prefix gives the legacy key names byte for byte',
	(function () { gv_redis_prefix(''); return gv_key('rb:1.2.3.4') === 'gv:rb:1.2.3.4' && gp_key('jobs') === 'gp:jobs'; })());
foreach (array('shop1:', 'a_b.c-d:', str_repeat('x', 32)) as $good) {
	t_ok("prefix '$good' is accepted", gv_redis_prefix_valid($good));
}
foreach (array('has space', 'glob*', 'q?', 'br[ack]', str_repeat('x', 33), "new\nline", 'ünï', 'back\\slash') as $badp) {
	t_ok('prefix ' . json_encode($badp) . ' is rejected', !gv_redis_prefix_valid($badp));
}
$LD = t_mkdir_log('prefix-bad');
t_ok('an invalid prefix makes Redis unavailable rather than being altered',
	gv_redis_connect(array('port' => $P, 'prefix' => 'bad prefix'), $LD) === false);
t_ok('...and is reported in the error log', strpos((string)@file_get_contents($LD . '/guard-errors.log'), 'redis_prefix') !== false);
gv_redis_prefix('');

// Two installs on one server: counters, overrides, verdicts, honeypot all isolated.
gv_redis_cmd($cx, array('FLUSHALL'));
$tok = gv_tok_make('rt-secret');
$dev = gv_tok_check($tok, 'rt-secret', 604800);
$cfgS1 = t_cfg(array('prefix' => 'shop1:'), array('log_dir' => t_mkdir_log('pfx1')));
$cfgS2 = t_cfg(array('prefix' => 'shop2:'), array('log_dir' => t_mkdir_log('pfx2')));
t_probe($cfgS1, t_nav(), array('_gv' => $tok));
t_probe($cfgS1, t_nav(), array('_gv' => $tok));
t_probe($cfgS2, t_nav(), array('_gv' => $tok));
t_ok('prefix: every counter lands under the prefix',
	gv_redis_cmd($cx, array('GET', 'shop1:gv:ri:198.51.100.9')) === '2'
	&& gv_redis_cmd($cx, array('GET', 'shop2:gv:ri:198.51.100.9')) === '1'
	&& gv_redis_cmd($cx, array('GET', 'gv:ri:198.51.100.9')) === null);
t_ok('prefix: the two installs count independently', t_lastrow($cfgS1)['ci'] === 2 && t_lastrow($cfgS2)['ci'] === 1);
gv_redis_cmd($cx, array('SET', 'shop1:gv:deny:198.51.100.9', '1', 'EX', '60'));
t_probe($cfgS1, t_nav(), array('_gv' => $tok));
t_probe($cfgS2, t_nav(), array('_gv' => $tok));
t_ok('prefix: an override in one install does not touch the other',
	t_lastrow($cfgS1)['ovr'] === 'deny' && t_lastrow($cfgS2)['ovr'] === '');
gv_redis_cmd($cx, array('SET', 'shop2:gv:botok:198.51.100.9', '1', 'EX', '60'));
$bot = t_nav(); $bot['HTTP_USER_AGENT'] = 'Googlebot/2.1';
t_probe($cfgS1, $bot); $r1 = t_lastrow($cfgS1);
t_probe($cfgS2, $bot); $r2 = t_lastrow($cfgS2);
t_ok('prefix: a verdict is only seen by its own install', $r1['botv'] === '' && $r2['botv'] === 'ok');
$noPfx = array();
foreach ((array)gv_redis_cmd($cx, array('KEYS', 'gv:*')) as $k) { $noPfx[] = $k; }
t_ok('prefix: no un-prefixed gv: key leaked while prefixes were in use', $noPfx === array());

// Panel side: listings, overrides, job queue, login limiter, all prefixed.
define('GP_BOOT', 1);
define('GP_SELFTEST', 1);
require_once __DIR__ . '/../panel/config_io.php';
require_once __DIR__ . '/../panel/auth.php';
require_once __DIR__ . '/../panel/data.php';
require_once __DIR__ . '/../panel/jobs.php';
function t_panel_as($prefix, $name) {
	global $T_DIR;
	$path = $T_DIR . '/panelcfg-' . $name . '.php';
	file_put_contents($path, '<?php if (!defined("GV_BOOT")) { exit; } return ' . var_export(t_cfg(array('prefix' => $prefix),
		array('log_dir' => $T_DIR . '/pnl-' . $name)), true) . ';');
	putenv('GV_CONFIG=' . $path);
	gp_redis(true);
	gp_limiter_conn(true);       // one limiter connection per request: a new install context needs a new one
	gp_job_list_forget();
}
gv_redis_cmd($cx, array('FLUSHALL'));
t_panel_as('shop1:', 'a');
t_ok('panel: an override is written under the prefix', gp_override_set('allow', 'ident-one', 3600)
	&& gv_redis_cmd($cx, array('GET', 'shop1:gv:allow:ident-one')) === '1');
t_panel_as('shop2:', 'b');
gp_override_set('deny', 'ident-two', 3600);
$list2 = gp_overrides_list();
t_ok('panel: the listing shows only its own install, prefix stripped',
	count($list2) === 1 && $list2[0]['identity'] === 'ident-two' && $list2[0]['kind'] === 'deny');
t_panel_as('shop1:', 'a');
$list1 = gp_overrides_list();
t_ok('panel: the other install lists its own override', count($list1) === 1 && $list1[0]['identity'] === 'ident-one');
t_ok('panel: ctl-style clear removes only its own', gp_override_clear('ident-one')
	&& gv_redis_cmd($cx, array('GET', 'shop1:gv:allow:ident-one')) === null
	&& gv_redis_cmd($cx, array('GET', 'shop2:gv:deny:ident-two')) === '1');
$job = gp_job_enqueue('snapshot', array(), 'tester');
t_ok('panel: a job lands in the prefixed queue', $job['ok']
	&& (int)gv_redis_cmd($cx, array('LLEN', 'shop1:gp:jobs')) === 1 && gv_redis_cmd($cx, array('LLEN', 'gp:jobs')) === 0);
t_ok('panel: the job list shows it', count(gp_job_list()) === 1);
t_panel_as('shop2:', 'b');
t_ok('panel: the other install sees no jobs', count(gp_job_list()) === 0);
t_ok('panel: login attempts are counted under the prefix', gp_attempts_bump('bucketx', 300) === 1
	&& gv_redis_cmd($cx, array('GET', 'shop2:gp:login:bucketx')) === '1' && gp_attempts_get('bucketx', 300) === 1);
t_panel_as('shop1:', 'a');
t_ok('panel: ...and not visible to the other install', gp_attempts_get('bucketx', 300) === 0);
putenv('GV_CONFIG');
gp_redis(true);

// The memory headroom of the dashboard alert, against the real INFO reply.
require_once __DIR__ . '/../panel/health.php';
t_panel_as('', 'mem');
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '0'));
$mem0 = gp_redis_memory_pct();
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '1073741824'));
$mem1 = gp_redis_memory_pct();
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '1'));
$mem2 = gp_redis_memory_pct();
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '0'));
t_ok('panel: Redis memory in percent of maxmemory; null without a limit', $mem0 === null && is_int($mem1) && $mem1 >= 0 && $mem1 < 10 && is_int($mem2) && $mem2 > 100);
gv_redis_cmd($cx, array('ACL', 'SETUSER', 'noinfo', 'on', '>pw', '~*', '+@all', '-info'));
$memc = $T_DIR . '/panelcfg-noinfo.php';
file_put_contents($memc, '<?php if (!defined("GV_BOOT")) { exit; } return ' . var_export(t_cfg(array('username' => 'noinfo', 'password' => 'pw'), array('log_dir' => $T_DIR . '/pnl-noinfo')), true) . ';');
putenv('GV_CONFIG=' . $memc);
gp_redis(true);
t_ok('panel: ...and null (unknown) when INFO is not allowed or Redis is down', is_resource(gp_redis()) && gp_redis_memory_pct() === null);
gv_redis_cmd($cx, array('ACL', 'DELUSER', 'noinfo'));

// Login limiter must stay fail-closed to the file when Redis is down.
t_panel_as('', 'down');
$dead = $T_DIR . '/panelcfg-dead.php';
file_put_contents($dead, '<?php if (!defined("GV_BOOT")) { exit; } return ' . var_export(t_cfg(array('port' => 63998),
	array('log_dir' => $T_DIR . '/pnl-dead')), true) . ';');
putenv('GV_CONFIG=' . $dead);
gp_redis(true);
$bk = 'down-' . bin2hex(random_bytes(3));
$counts = array();
for ($i = 0; $i < GP_LOGIN_MAX_ATTEMPTS + 1; $i++) { $counts[] = gp_attempts_bump($bk, GP_LOGIN_WINDOW); }
t_ok('login limiter with Redis down still counts (file fallback)', $counts[0] === 1 && end($counts) === GP_LOGIN_MAX_ATTEMPTS + 1);
@unlink(gp_attempts_file($bk));
putenv('GV_CONFIG');
gp_redis(true);

// --------------------------------------------------------------------------
t_section('Source audit: every key goes through the helpers');

$offenders = array();
$skip = array(realpath(__DIR__ . '/../guard/redis.php'), realpath(__DIR__ . '/../analyzer/redis_io.py'));
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/..', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
	$path = $f->getPathname();
	if (!preg_match('/\.(php|py|sh)$/', $path)) { continue; }
	if (preg_match('#/(\.git|\.venv|docs|node_modules)/#', $path)) { continue; }
	if (preg_match('#(selftest|guard-test\.sh|identity-check|verify-e2e|redis-selftest|rules-e2e|observe-e2e)#', basename($path))) { continue; }
	if (in_array(realpath($path), $skip, true)) { continue; }
	foreach (file($path) as $n => $line) {
		if (preg_match('/[\'"]g[vp]:/', $line)) { $offenders[] = substr($path, strlen(__DIR__) - 7) . ':' . ($n + 1); }
	}
}
t_ok('no raw gv:/gp: key literal outside the key helpers and tests' . ($offenders ? ' (' . implode(', ', $offenders) . ')' : ''), !$offenders);
$conns = array();
foreach (array('guard', 'panel') as $dir) {
	foreach (glob(__DIR__ . "/../$dir/*.php") as $path) {
		if (basename($path) === 'redis.php') { continue; }
		// panel/feeds.php fetches provider IP ranges over HTTPS: its one socket is checked on its own below (ssl:// only, never Redis).
		if ($dir === 'panel' && basename($path) === 'feeds.php') { continue; }
		// panel/health.php's exposure probe asks the panel's OWN web server (127.0.0.1, HTTP over tcp:// or ssl://): checked on its own below.
		if ($dir === 'panel' && basename($path) === 'health.php') { continue; }
		// guard/captypes.php asks the outside CAPTCHA services (2026.12.39): checked on its own below.
		if ($dir === 'guard' && basename($path) === 'captypes.php') { continue; }
		if (preg_match('/stream_socket_client|pfsockopen|fsockopen|new Redis\b/', file_get_contents($path))) { $conns[] = basename($path); }
	}
}
$hh = file_get_contents(__DIR__ . '/../panel/health.php');
t_ok('the exposure probe in health.php connects to 127.0.0.1 only (one socket call, tcp:// or ssl://, a loopback address, never a Redis port)',
	substr_count($hh, 'stream_socket_client(') === 1 && strpos($hh, "127.0.0.1:' . \$port") !== false && preg_match('/\bnew Redis\b|fsockopen|pfsockopen/', $hh) === 0);
$ch = file_get_contents(__DIR__ . '/../guard/captypes.php');
t_ok('captypes.php has one socket call, to the host of a service address with the certificate checked, and opens no Redis',
	substr_count($ch, 'stream_socket_client(') === 1 && strpos($ch, "'tls://' : 'tcp://') . \$u['host']") !== false && strpos($ch, "'verify_peer' => true, 'verify_peer_name' => true") !== false
	&& preg_match('/\bnew Redis\b|fsockopen|pfsockopen/', $ch) === 0);
t_ok('nothing opens Redis except the shared connect function' . ($conns ? ' (' . implode(', ', $conns) . ')' : ''), !$conns);
$fsrc = (string)file_get_contents(__DIR__ . '/../panel/feeds.php');
t_ok('the IP feed fetcher opens exactly one socket, TLS only (ssl://), and never speaks to Redis', preg_match_all('/stream_socket_client|pfsockopen|fsockopen|new Redis\b/', $fsrc) === 1 && strpos($fsrc, "stream_socket_client('ssl://'") !== false && stripos($fsrc, 'gv_redis') === false);


// ==========================================================================
// Work item 4: the handshake (single use, bound, proof of work, metered)
// ==========================================================================

function t_solve($nonce) {
	$p = gv_nonce_parse($nonce);
	for ($c = 0; $c < 50000000; $c++) { if (gv_pow_ok($nonce, (string)$c, $p[1])) { return (string)$c; } }
	return '0';
}
function t_post(array $cfg, $nonce, $counter, $ua, $ip = '198.51.100.9') {
	return t_probe($cfg, array('REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => $ua, 'HTTP_X_GV' => $nonce,
		'HTTP_X_GV_P' => (string)$counter, 'REMOTE_ADDR' => $ip));
}
function t_rows(array $cfg) {
	$out = array();
	foreach ((array)glob($cfg['log_dir'] . '/guard-*.jsonl') as $f) {
		foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) { $out[] = json_decode($l, true); }
	}
	return $out;
}
$UA = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/126.0 Safari/537.36';

t_section('Handshake: single use, binding, proof of work');

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgH = t_cfg(array(), array('log_dir' => t_mkdir_log('hs1'), 'challenge' => array('pow_bits' => 10),
	'limits' => array('mint' => 100000, 'ip' => 100000, 'ip_ua' => 100000)));
$n = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$c = t_solve($n);
$codes = array();
for ($i = 0; $i < 300; $i++) { $codes[] = t_post($cfgH, $n, $c, $UA)['code']; }
$rows = t_rows($cfgH);
$acts = array_count_values(array_column($rows, 'act'));
t_ok('one nonce replayed 300 times yields exactly 1 token',
	count(array_keys($codes, 204, true)) === 1 && ($acts['token_issued'] ?? 0) === 1);
t_ok('...and 299 logged nonce_replay rejections (403)', ($acts['nonce_replay'] ?? 0) === 299 && count(array_keys($codes, 403, true)) === 299);

$n2 = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$c2 = t_solve($n2);
$p = t_post($cfgH, $n2, $c2, 'curl/8.0');
t_ok('a nonce issued to UA A is rejected from UA B', $p['code'] === 403 && t_lastrow($cfgH)['act'] === 'nonce_bad');
$p = t_post($cfgH, $n2, $c2, $UA, '203.0.113.77');
t_ok('a nonce issued to IP A is rejected from IP B', $p['code'] === 403 && t_lastrow($cfgH)['act'] === 'nonce_bad');
$p = t_post($cfgH, $n2, $c2, $UA);
t_ok('the rejected attempts did not burn the nonce for its rightful owner', $p['code'] === 204);

$n3 = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$p = t_post($cfgH, $n3, '', $UA);
t_ok('no proof of work: rejected (pow_bad)', $p['code'] === 403 && t_lastrow($cfgH)['act'] === 'pow_bad');
$p = t_post($cfgH, $n3, '0123', $UA);
t_ok('a nonce that failed its proof is burned: a later correct proof cannot reuse it',
	$p['code'] === 403 && t_lastrow($cfgH)['act'] === 'nonce_replay');
$n4 = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$wrong = '1';
while (gv_pow_ok($n4, $wrong, 10)) { $wrong = (string)((int)$wrong + 1); }
t_ok('a wrong counter is rejected', t_post($cfgH, $n4, $wrong, $UA)['code'] === 403);

$cfgB = t_cfg(array(), array('log_dir' => t_mkdir_log('hs-bind'), 'challenge' => array('pow_bits' => 0, 'bind_ip' => false)));
$nb = gv_nonce_make('rt-secret', $UA, '', 0);
t_ok('bind_ip = false: the same nonce works from another address', t_post($cfgB, $nb, '', $UA, '203.0.113.200')['code'] === 204);

// Monitor mode: nothing new may block, whatever is wrong with the request.
$cfgM = t_cfg(array(), array('log_dir' => t_mkdir_log('hs-mon'), 'challenge' => array('pow_bits' => 10),
	'enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)));
$nm = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$p1 = t_post($cfgM, $nm, '', $UA);
$r1 = t_lastrow($cfgM);
$p2 = t_post($cfgM, $nm, '', $UA);
$r2 = t_lastrow($cfgM);
t_ok('monitor mode: a missing proof is logged (pow_bad, sh=1) but the token is still issued',
	$p1['code'] === 204 && $r1['act'] === 'pow_bad' && $r1['sh'] === 1);
t_ok('monitor mode: a replay is logged (nonce_replay, sh=1) but not refused',
	$p2['code'] === 204 && $r2['act'] === 'nonce_replay' && $r2['sh'] === 1);
$cfgC = t_cfg(array(), array('log_dir' => t_mkdir_log('hs-chg'), 'secret' => 'CHANGE_ME', 'challenge' => array('pow_bits' => 10)));
$nc = gv_nonce_make('CHANGE_ME', $UA, '198.51.100.9', 10);
$p = t_post($cfgC, $nc, '', $UA);
t_ok('secret = CHANGE_ME forces monitor mode for the new checks too', $p['code'] === 204 && t_lastrow($cfgC)['sh'] === 1);

t_section('Handshake: minting is metered');

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgL = t_cfg(array(), array('log_dir' => t_mkdir_log('mint'), 'challenge' => array('pow_bits' => 0),
	'limits' => array('mint' => 5, 'ip' => 100000, 'ip_ua' => 100000)));
$codes = array();
for ($i = 0; $i < 8; $i++) { $codes[] = t_post($cfgL, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 0), '', $UA)['code']; }
t_ok('more than limits.mint mints per window are refused with 429 when enforce.ratelimit is on',
	array_slice($codes, 0, 5) === array(204, 204, 204, 204, 204) && array_slice($codes, 5) === array(429, 429, 429));
$last = t_lastrow($cfgL);
t_ok('...logged as mint_limited with sh=0', $last['act'] === 'mint_limited' && $last['sh'] === 0);
t_ok('another IP is unaffected', t_post($cfgL, gv_nonce_make('rt-secret', $UA, '198.51.100.55', 0), '', $UA, '198.51.100.55')['code'] === 204);
gv_redis_cmd($cx, array('SET', 'gv:allow:198.51.100.9', '1', 'EX', '60'));
t_ok('an allow-listed IP is never refused a token', t_post($cfgL, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 0), '', $UA)['code'] === 204);
gv_redis_cmd($cx, array('DEL', 'gv:allow:198.51.100.9'));
t_ok('handshake POSTs bump the ordinary ip and ip_ua counters',
	(int)gv_redis_cmd($cx, array('GET', 'gv:ri:198.51.100.9')) >= 9);

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgS = t_cfg(array(), array('log_dir' => t_mkdir_log('mint-shadow'), 'challenge' => array('pow_bits' => 0),
	'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => false),
	'limits' => array('mint' => 3, 'ip' => 100000, 'ip_ua' => 100000)));
$codes = array();
for ($i = 0; $i < 6; $i++) { $codes[] = t_post($cfgS, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 0), '', $UA)['code']; }
$rows = t_rows($cfgS);
t_ok('with enforce.ratelimit off the mint limit only logs (sh=1) and every token is still issued',
	$codes === array(204, 204, 204, 204, 204, 204) && end($rows)['act'] === 'mint_limited' && end($rows)['sh'] === 1);

// Only an issued token counts toward limits.mint.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgM2 = t_cfg(array(), array('log_dir' => t_mkdir_log('mint-pow'), 'challenge' => array('pow_bits' => 10),
	'limits' => array('mint' => 5, 'ip' => 100000, 'ip_ua' => 100000)));
$nm2 = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
for ($i = 0; $i < 100; $i++) { t_post($cfgM2, $nm2, '', $UA); }
t_ok('100 POSTs of one nonce without a proof leave the mint counter at 0',
	(int)gv_redis_cmd($cx, array('GET', 'gv:mint:198.51.100.9')) === 0);
$nh = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
t_ok('...so the next honest visitor on that IP still gets a token', t_post($cfgM2, $nh, t_solve($nh), $UA)['code'] === 204);
t_ok('...and counts exactly once', (int)gv_redis_cmd($cx, array('GET', 'gv:mint:198.51.100.9')) === 1);
$nr = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$cr = t_solve($nr);
t_post($cfgM2, $nr, $cr, $UA);
for ($i = 0; $i < 50; $i++) { t_post($cfgM2, $nr, $cr, $UA); }
t_ok('50 replays of an issued nonce do not add to the mint counter (2 tokens issued)',
	(int)gv_redis_cmd($cx, array('GET', 'gv:mint:198.51.100.9')) === 2);
$hit = 0;
for ($i = 0; $i < 6; $i++) { $nx = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10); $hit = t_post($cfgM2, $nx, t_solve($nx), $UA)['code']; }
t_ok('refusals at the limit are given back: the counter stays at the limit', $hit === 429
	&& (int)gv_redis_cmd($cx, array('GET', 'gv:mint:198.51.100.9')) === 5);

t_section('Handshake: limits.v6_mint_prefix');

// Two addresses in different /64s of one /56, a third in another /56 of the same /48. Each of the three handshakes (proof of work, classic and
// strong CAPTCHA) counts a token on the network of the setting and gives it back on the same key when the nonce is replayed.
$vm_ip = array('2001:db8:5:101::9', '2001:db8:5:1ff::9', '2001:db8:5:200::9');
$vm_keys = function ($pat) use ($cx) { $o = array(); foreach ((array)gv_redis_cmd($cx, array('KEYS', $pat)) as $k) { $o[$k] = (int)gv_redis_cmd($cx, array('GET', $k)); } ksort($o); return $o; };
$vm_nonce = array(
	'proof of work' => array('classic', function ($ip) use ($UA) { return array(gv_nonce_make('rt-secret', $UA, $ip, 0), ''); }),
	'classic CAPTCHA' => array('classic', function ($ip) use ($UA) { return array(gv_captcha_nonce_make('rt-secret', $UA, $ip, 0, 120, '12345'), '12345'); }),
	'strong CAPTCHA' => array('strong', function ($ip) use ($UA) { $id = bin2hex(random_bytes(8)); return array(gv_strong_nonce_make('rt-secret', 't', $UA, $ip, 0, 120, gv_captcha_mac('rt-secret', $id, gv_captcha_normalize('ABC234')), $id), 'ABC234'); }),
);
foreach ($vm_nonce as $vm_name => $vm) {
	foreach (array('absent' => array('gv:mint:2001:db8:5:101::/64' => 1, 'gv:mint:2001:db8:5:1ff::/64' => 1, 'gv:mint:2001:db8:5:200::/64' => 1),
		64 => array('gv:mint:2001:db8:5:101::/64' => 1, 'gv:mint:2001:db8:5:1ff::/64' => 1, 'gv:mint:2001:db8:5:200::/64' => 1),
		56 => array('gv:mint:2001:db8:5:100::/56' => 2, 'gv:mint:2001:db8:5:200::/56' => 1),
		48 => array('gv:mint:2001:db8:5::/48' => 3)) as $vm_p => $vm_want) {
		gv_redis_cmd($cx, array('FLUSHALL'));
		$vm_l = array('mint' => 100, 'ip' => 100000, 'ip_ua' => 100000);
		if ($vm_p !== 'absent') { $vm_l['v6_mint_prefix'] = $vm_p; }
		$vm_cfg = t_cfg(array(), array('log_dir' => t_mkdir_log('mint-v6'), 'challenge' => array('pow_bits' => 0), 'captcha' => array('mode' => $vm[0]), 'limits' => $vm_l));
		$vm_post = function ($ip, $n) use ($vm_cfg, $UA) { return t_probe($vm_cfg, array('REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => $UA, 'HTTP_X_GV' => $n[0], 'HTTP_X_GV_A' => $n[1], 'REMOTE_ADDR' => $ip))['code']; };
		$vm_codes = array();
		foreach ($vm_ip as $ip) { $n = $vm[1]($ip); $vm_codes[] = $vm_post($ip, $n); }
		$vm_got = $vm_keys('gv:mint:*');
		$vm_ri = $vm_keys('gv:ri:*');
		$vm_re = $vm_post($vm_ip[2], $n);
		t_ok($vm_name . ', v6_mint_prefix ' . $vm_p . ': mint keys ' . implode(' ', array_keys($vm_want)) . ', ri: keys per /64, a replay gives its count back',
			$vm_codes === array(204, 204, 204) && $vm_got === $vm_want && $vm_re === 403 && $vm_keys('gv:mint:*') === $vm_want
			&& array_keys($vm_ri) === array('gv:ri:2001:db8:5:101::/64', 'gv:ri:2001:db8:5:1ff::/64', 'gv:ri:2001:db8:5:200::/64'));
		if ($vm_p === 'absent') { continue; }
		gv_redis_cmd($cx, array('FLUSHALL'));
		$vm_post('198.51.100.9', $vm[1]('198.51.100.9'));
		t_ok('...and an IPv4 address keeps its key', $vm_keys('gv:mint:*') === array('gv:mint:198.51.100.9' => 1));
	}
}
// The CAPTCHA page budget: counted and read on the same key. A budget of 1 page is used up by a neighbour only when it shares the key.
foreach (array(64 => array(503, 503), 56 => array(503, 429), 48 => array(503, 429)) as $vm_p => $vm_want) {
	gv_redis_cmd($cx, array('FLUSHALL'));
	$vm_cfg = t_cfg(array(), array('log_dir' => t_mkdir_log('cpi-v6'), 'captcha' => array('score' => 1, 'score_mode' => 'enforce', 'ip_budget' => 1), 'limits' => array('v6_mint_prefix' => $vm_p)));
	$vm_codes = array();
	foreach (array_slice($vm_ip, 0, 2) as $ip) { $vm_codes[] = t_probe($vm_cfg, array('HTTP_USER_AGENT' => $UA, 'HTTP_ACCEPT' => 'text/html', 'REMOTE_ADDR' => $ip))['code']; }
	$vm_k = array_keys($vm_keys('gv:cpi:*'));
	t_ok('CAPTCHA page budget, v6_mint_prefix ' . $vm_p . ': ' . implode(' ', $vm_k), $vm_codes === $vm_want
		&& $vm_k === array(64 => array('gv:cpi:2001:db8:5:101::/64', 'gv:cpi:2001:db8:5:1ff::/64'), 56 => array('gv:cpi:2001:db8:5:100::/56'), 48 => array('gv:cpi:2001:db8:5::/48'))[$vm_p]);
}
gv_redis_cmd($cx, array('FLUSHALL'));

t_section('Handshake: Redis down');

$cfgD2 = t_cfg(array('port' => $P + 7), array('log_dir' => t_mkdir_log('hs-down'), 'challenge' => array('pow_bits' => 10)));
$nd = gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10);
$cd = t_solve($nd);
$p1 = t_post($cfgD2, $nd, $cd, $UA);
$row = t_lastrow($cfgD2);
t_ok('Redis down: a human still passes the challenge (204, rd=1)', $p1['code'] === 204 && $row['rd'] === 1 && $row['act'] === 'token_issued');
t_ok('Redis down: proof of work and binding still apply',
	t_post($cfgD2, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 10), '', $UA)['code'] === 403
	&& t_post($cfgD2, $nd, $cd, 'curl/8')['code'] === 403);
$hole2 = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$hn2 = stream_socket_get_name($hole2, false);
$cfgH2 = t_cfg(array('port' => (int)substr($hn2, strrpos($hn2, ':') + 1)), array('log_dir' => t_mkdir_log('hs-hole'), 'challenge' => array('pow_bits' => 0)));
$ph = t_post($cfgH2, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 0), '', $UA);
t_ok('Redis stalled: the handshake pays one timeout, then succeeds', $ph['code'] === 204 && $ph['ms'] < 400);
fclose($hole2);

t_section('Handshake: round trips');

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgR = t_cfg(array(), array('log_dir' => t_mkdir_log('hs-rt'), 'challenge' => array('pow_bits' => 0)));
$pr = t_post($cfgR, gv_nonce_make('rt-secret', $UA, '198.51.100.9', 0), '', $UA);
t_ok('a handshake costs one round trip (' . $pr['rt'] . ')', $pr['rt'] === 1 && $pr['code'] === 204);

// --------------------------------------------------------------------------
t_section('Slow-scraper defences: gate, long-window budgets, preview budget');

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgG = t_cfg(array(), array('log_dir' => t_mkdir_log('gate'),
	'limits' => array('device_hour' => 3, 'device_day' => 5, 'preview' => 2),
	'known_bots' => array('googlebot', 'adsbot-google'), 'preview_bots' => array('telegrambot')));
$bare = array('HTTP_USER_AGENT' => t_nav()['HTTP_USER_AGENT'], 'HTTP_ACCEPT' => '*/*', 'HTTP_HOST' => 'x',
	'HTTP_ACCEPT_ENCODING' => 'gzip', 'HTTP_CONNECTION' => 'keep-alive', 'HTTP_ACCEPT_LANGUAGE' => 'en',
	'HTTP_SEC_FETCH_MODE' => 'cors');
$p = t_probe($cfgG, $bare);
$row = t_lastrow($cfgG);
t_ok('a token-less GET with Accept: */* is challenged (503), not served',
	$p['code'] === 503 && $row['act'] === 'challenge' && $row['nav'] === 0 && $row['gate'] === 1);
$xhr = $bare; $xhr['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest'; $xhr['HTTP_ACCEPT'] = 'application/json';
$p = t_probe($cfgG, $xhr);
t_ok('claiming to be XHR does not skip the challenge', $p['code'] === 503);
$noacc = $bare; unset($noacc['HTTP_ACCEPT']);
$p = t_probe($cfgG, $noacc);
t_ok('sending no Accept header does not skip the challenge', $p['code'] === 503);
$p = t_probe($cfgG, array_merge($bare, array('REQUEST_METHOD' => 'POST')));
$row = t_lastrow($cfgG);
t_ok('a token-less POST is served untouched and logged as a shadow challenge',
	$p['bytes'] === 0 && $row['act'] === 'challenge' && $row['sh'] === 1 && $row['gate'] === 1);
$cfgGP = $cfgG; $cfgGP['challenge'] = array('gate_post' => true); $cfgGP['log_dir'] = t_mkdir_log('gate-post');
$p = t_probe($cfgGP, array_merge($bare, array('REQUEST_METHOD' => 'POST')));
t_ok('with challenge.gate_post a token-less POST is challenged', $p['code'] === 503);
$p = t_probe($cfgGP, array_merge($bare, array('REQUEST_METHOD' => 'POST')), array('_gv' => gv_tok_make('rt-secret')));
t_ok('...and a POST carrying a token is not', $p['bytes'] === 0);
$p = t_probe($cfgG, array_merge($bare, array('REQUEST_METHOD' => 'HEAD')));
t_ok('a token-less HEAD is challenged like a GET', $p['code'] === 503);
$p = t_probe($cfgG, array_merge($bare, array('REQUEST_METHOD' => 'OPTIONS')));
$row = t_lastrow($cfgG);
t_ok('OPTIONS (CORS preflight) is never challenged', $p['bytes'] === 0 && $row['act'] === 'allow' && $row['gate'] === 0);
$tokG = gv_tok_make('rt-secret');
$p = t_probe($cfgG, $xhr, array('_gv' => $tokG));
$row = t_lastrow($cfgG);
t_ok('a real browser XHR carries the token and is allowed untouched', $p['bytes'] === 0 && $row['act'] === 'allow');
$cfgT = t_cfg(array(), array('log_dir' => t_mkdir_log('gate-old'), 'challenge' => array('trust_headers' => true)));
$p = t_probe($cfgT, $bare);
$row = t_lastrow($cfgT);
t_ok('trust_headers = true is the old behaviour (rollback switch)',
	$p['bytes'] === 0 && $row['act'] === 'allow' && $row['gate'] === 0);
$cfgM = t_cfg(array(), array('log_dir' => t_mkdir_log('gate-mon'),
	'enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)));
$p = t_probe($cfgM, $bare);
$row = t_lastrow($cfgM);
t_ok('monitor mode only records the would-be challenge (sh=1, zero output)',
	$p['bytes'] === 0 && $row['act'] === 'challenge' && $row['sh'] === 1);

// Long-window budgets: one token, a slow client, addresses changing every request.
gv_redis_cmd($cx, array('FLUSHALL'));
$tokS = gv_tok_make('rt-secret');
$devS = gv_tok_check($tokS, 'rt-secret', 604800);
$acts = array(); $rts = array();
for ($i = 1; $i <= 6; $i++) {
	$srv = t_nav(); $srv['REMOTE_ADDR'] = '203.0.113.' . $i;      // a new address every time
	$p = t_probe($cfgG, $srv, array('_gv' => $tokS));
	$row = t_lastrow($cfgG);
	$acts[] = $row['act']; $rts[] = $p['rt'];
}
t_ok('the hourly device budget follows the token across changing addresses (' . implode(',', $acts) . ')',
	$acts === array('allow', 'allow', 'allow', '429', '429', '429'));
t_ok('the row names the budget and carries both counters',
	in_array('DEV_HOUR', $row['rs'], true) && in_array('DEV_DAY', $row['rs'], true)
	&& $row['cdh'] === 6 && $row['cdd'] === 6 && $row['ci'] === 1);
t_ok('the budgets ride in the existing counter round trip (max ' . max($rts) . ')', max($rts) <= 2);
$ttl_h = gv_redis_cmd($cx, array('TTL', 'gv:rdh:' . $devS));
$ttl_d = gv_redis_cmd($cx, array('TTL', 'gv:rdd:' . $devS));
t_ok('the budget counters expire after an hour and a day', $ttl_h > 3500 && $ttl_h <= 3600 && $ttl_d > 86300 && $ttl_d <= 86400);
gv_redis_cmd($cx, array('SET', 'gv:rdh:' . $devS, '0'));
gv_redis_cmd($cx, array('EXPIRE', 'gv:rdh:' . $devS, '3600'));
$p = t_probe($cfgG, t_nav(), array('_gv' => $tokS));
$row = t_lastrow($cfgG);
t_ok('the daily budget holds on its own after the hour resets',
	$row['act'] === '429' && $row['rs'] === array('DEV_DAY') && $row['cdh'] === 1);
$cfgGM = $cfgG; $cfgGM['enforce']['ratelimit'] = false; $cfgGM['log_dir'] = t_mkdir_log('gate-shadow');
$p = t_probe($cfgGM, t_nav(), array('_gv' => $tokS));
$row = t_lastrow($cfgGM);
t_ok('with enforce.ratelimit off an exhausted budget is shadow only', $p['bytes'] === 0 && $row['act'] === '429' && $row['sh'] === 1);

// Staff bypass (2026.12.05): the same exhausted device, on a storefront URL, with a staff cookie.
t_section('staff bypass (_gvs) against an exceeded rate limit');
$stKeyFile = $T_DIR . '/staff.key.php';
$stKey = str_repeat('ab', 32);
file_put_contents($stKeyFile, gv_staff_key_text($stKey));
putenv('GV_STAFF_KEY=' . $stKeyFile);
$stCk = function ($uid, $exp, $key) { return $uid . '|' . $exp . '|' . gv_staff_sig((string)$uid, (string)$exp, $key); };
$stShop = function () { $s = t_nav(); $s['REQUEST_URI'] = '/laptops/macbook?page=2'; return $s; };
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS));
$row = t_lastrow($cfgG);
t_ok('staff: without the cookie the storefront request is rate-limited (429)', $row['act'] === '429' && $p['code'] === 429);
$rdd0 = (int)gv_redis_cmd($cx, array('GET', 'gv:rdd:' . $devS));
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $stCk(7, time() + 3600, $stKey)));
$row = t_lastrow($cfgG);
t_ok('staff: a valid _gvs passes the exceeded limit: no output, logged allow_override with only STAFF',
	$p['bytes'] === 0 && $p['code'] !== 429 && $row['act'] === 'allow_override' && $row['rs'] === array('STAFF') && $row['ovr'] === 'allow' && $row['sh'] === 0);
t_ok('staff: nothing is scored or counted (no Redis round trip, counters unchanged)',
	$p['rt'] === 0 && $row['sc'] === 0 && $row['cd'] === 0 && $row['cdh'] === 0 && $row['cdd'] === 0 && $row['ci'] === 0
	&& (int)gv_redis_cmd($cx, array('GET', 'gv:rdd:' . $devS)) === $rdd0);
$p = t_probe($cfgG, $stShop(), array('_gvs' => $stCk(7, time() + 3600, $stKey)));
$row = t_lastrow($cfgG);
t_ok('staff: no browser check for a token-less staff browser while the challenge is enforced', $p['bytes'] === 0 && $row['act'] === 'allow_override' && $row['tok'] === 'm');
// The ignored check (2026.12.04, challenge.ignored_max): staff navigations are never counted; the same navigations without the
// cookie are (the control shows the counter works in this setup).
$cfgSI = $cfgG; $cfgSI['challenge'] = array('ignored_max' => 1, 'ignored_window' => 3600); $cfgSI['log_dir'] = t_mkdir_log('staff-ignored');
$chiKeys = function () use ($cx) { $k = gv_redis_cmd($cx, array('KEYS', 'gv:chi:*')); return is_array($k) ? $k : array(); };
foreach ($chiKeys() as $k) { gv_redis_cmd($cx, array('DEL', $k)); }
for ($i = 0; $i < 3; $i++) { t_probe($cfgSI, $stShop(), array('_gvs' => $stCk(7, time() + 3600, $stKey))); }
$siRow = t_lastrow($cfgSI);
t_ok('staff: three token-less staff page views with the ignored check on: no ignored-check counter, no CAPTCHA',
	$chiKeys() === array() && $siRow['act'] === 'allow_override' && $siRow['rs'] === array('STAFF'));
t_probe($cfgSI, $stShop());
t_ok('staff: ...while the same page view without the cookie is counted (control)', count($chiKeys()) === 1);
foreach ($chiKeys() as $k) { gv_redis_cmd($cx, array('DEL', $k)); }
$bad = $stCk(7, time() + 3600, $stKey); $bad[strlen($bad) - 1] = ($bad[strlen($bad) - 1] === '0') ? '1' : '0';
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $bad));
$row = t_lastrow($cfgG);
t_ok('staff: a wrong HMAC is ignored: normal processing (429), no STAFF reason', $p['code'] === 429 && $row['act'] === '429' && !in_array('STAFF', $row['rs'], true));
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $stCk(7, time() - 5, $stKey)));
$row = t_lastrow($cfgG);
t_ok('staff: an expired cookie is ignored: normal processing (429)', $p['code'] === 429 && $row['act'] === '429' && !in_array('STAFF', $row['rs'], true));
$oldCk = $stCk(7, time() + 3600, $stKey);
file_put_contents($stKeyFile, gv_staff_key_text(str_repeat('cd', 32)));           // Rotate secret
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $oldCk));
$row = t_lastrow($cfgG);
t_ok('staff: a cookie signed with the secret before rotation is ignored: normal processing (429)', $p['code'] === 429 && $row['act'] === '429' && !in_array('STAFF', $row['rs'], true));
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $stCk(7, time() + 3600, str_repeat('cd', 32))));
t_ok('staff: ...and a cookie signed with the new secret passes', $p['bytes'] === 0 && t_lastrow($cfgG)['act'] === 'allow_override');
@unlink($stKeyFile);
$p = t_probe($cfgG, $stShop(), array('_gv' => $tokS, '_gvs' => $stCk(7, time() + 3600, str_repeat('cd', 32))));
t_ok('staff: with no key file the bypass is off (429)', $p['code'] === 429 && t_lastrow($cfgG)['act'] === '429');
putenv('GV_STAFF_KEY');
gv_redis_cmd($cx, array('SET', 'gv:allow:' . $devS, '1', 'EX', '60'));
$p = t_probe($cfgG, t_nav(), array('_gv' => $tokS));
$row = t_lastrow($cfgG);
t_ok('an operator allow rescues a device that is over its budget', $p['bytes'] === 0 && $row['act'] === 'allow_override');

// Preview fetchers: one small site-wide budget per name, however many addresses.
gv_redis_cmd($cx, array('FLUSHALL'));
$acts = array();
for ($i = 1; $i <= 4; $i++) {
	$srv = array('HTTP_USER_AGENT' => 'TelegramBot (like TwitterBot)', 'HTTP_ACCEPT' => 'text/html',
		'HTTP_HOST' => 'x', 'REMOTE_ADDR' => '203.0.113.' . (50 + $i));
	$p = t_probe($cfgG, $srv);
	$row = t_lastrow($cfgG);
	$acts[] = $row['act'];
}
t_ok('a link preview passes inside the budget, then is treated like anyone else (' . implode(',', $acts) . ')',
	$acts === array('allow_preview', 'allow_preview', 'challenge', 'challenge'));
t_ok('the preview budget is one counter for the name, not one per address',
	gv_redis_cmd($cx, array('GET', 'gv:rp:telegrambot')) === '4');
gv_redis_cmd($cx, array('DEL', 'gv:rp:telegrambot'));
gv_redis_cmd($cx, array('SET', 'gv:deny:203.0.113.99', '1', 'EX', '60'));
$p = t_probe($cfgG, array('HTTP_USER_AGENT' => 'TelegramBot (like TwitterBot)', 'HTTP_ACCEPT' => 'text/html',
	'HTTP_HOST' => 'x', 'REMOTE_ADDR' => '203.0.113.99'));
$row = t_lastrow($cfgG);
t_ok('an operator deny on the address beats the preview pass', $p['code'] === 403 && $row['act'] === '403' && $row['ovr'] === 'deny');
$cfgPD = t_cfg(array('port' => $P + 7), array('log_dir' => t_mkdir_log('prev-down'), 'preview_bots' => array('telegrambot')));
$p = t_probe($cfgPD, array('HTTP_USER_AGENT' => 'TelegramBot (like TwitterBot)', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x'));
$row = t_lastrow($cfgPD);
t_ok('Redis down: no preview pass, the stateless challenge still applies', $p['code'] === 503 && $row['act'] === 'challenge' && $row['rd'] === 1);
$ads = array('HTTP_USER_AGENT' => 'AdsBot-Google (+http://www.google.com/adsbot.html)', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x');
$p = t_probe($cfgG, $ads);
$row = t_lastrow($cfgG);
t_ok('AdsBot-Google takes the known-bot pass under its own name', $p['bytes'] === 0 && $row['act'] === 'allow_bot' && $row['bot'] === 'adsbot-google');
gv_redis_cmd($cx, array('SET', 'gv:botbad:198.51.100.9', '1', 'EX', '60'));
$p = t_probe($cfgG, $ads);
$row = t_lastrow($cfgG);
t_ok('a forged AdsBot-Google (failed reverse DNS) loses the pass', $row['act'] !== 'allow_bot' && $row['botv'] === 'bad' && $p['bytes'] > 0);
gv_redis_cmd($cx, array('FLUSHALL'));

// --------------------------------------------------------------------------
t_section('Review hardening: shadowed rules, exemptions, networks, bot pass, cookies');

// A rule in shadow must not cancel the rules below it.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgS = t_cfg(array(), array('log_dir' => t_mkdir_log('shadow-rl'), 'limits' => array('ip_ua' => 3),
	'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => false)));
$codes = array();
for ($i = 0; $i < 6; $i++) { $p = t_probe($cfgS, t_nav()); $codes[] = $p['code']; }
$row = t_lastrow($cfgS);
t_ok('rate limit in shadow: a token-less client over the limit is STILL challenged (' . implode(',', $codes) . ')',
	$codes === array(503, 503, 503, 503, 503, 503));
t_ok('...and the row says what was served and what was shadowed', $row['act'] === 'challenge' && $row['sh'] === 0 && in_array('SH_429', $row['rs'], true));
$cfgB = t_cfg(array(), array('log_dir' => t_mkdir_log('shadow-bl'),
	'enforce' => array('block' => false, 'challenge' => true, 'ratelimit' => true)));
$p = t_probe($cfgB, array('HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x'));        // empty UA: score >= 60
$row = t_lastrow($cfgB);
t_ok('block in shadow: the worst-scoring client is still challenged', $p['code'] === 503 && $row['act'] === 'challenge' && in_array('SH_403', $row['rs'], true));
$cfgM2 = t_cfg(array(), array('log_dir' => t_mkdir_log('shadow-all'),
	'enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)));
$p = t_probe($cfgM2, array('HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x'));
$row = t_lastrow($cfgM2);
t_ok('everything in shadow: zero output, the highest would-be action logged', $p['bytes'] === 0 && $row['act'] === '403' && $row['sh'] === 1);

// Exemptions a client cannot award itself.
$cfgE = t_cfg(array(), array('log_dir' => t_mkdir_log('exempt2'), 'exempt_paths' => array('/admin/'),
	'exempt_params' => array('route' => array('payment/'))));
$get = function ($cfg, $uri, $qs, $extra = array()) {
	parse_str($qs, $g);
	return t_probe($cfg, array_merge(t_nav(), array('REQUEST_URI' => $uri . ($qs !== '' ? '?' . $qs : ''), 'QUERY_STRING' => $qs), $extra));
};
$p = $get($cfgE, '/index.php', 'route=payment/zarinpal/callback');
$probe_has_get = (t_lastrow($cfgE)['act'] === 'exempt');
if ($probe_has_get) {
	t_ok('a callback on the front controller is exempt', $p['bytes'] === 0);
	$p = $get($cfgE, '/product/ps5-slim', 'route=payment/x');
	t_ok('the same parameter appended to a product URL is challenged', $p['code'] === 503 && t_lastrow($cfgE)['act'] === 'challenge');
} else {
	t_skip('exempt_params end to end', 'the probe does not populate $_GET');
}
$p = $get($cfgE, '/admin/../product/x', '');
t_ok('a dot-segment path under an exempt prefix is challenged', $p['code'] === 503);
$p = $get($cfgE, '/admin/index.php', '');
t_ok('the real exempt path still is exempt', $p['bytes'] === 0 && t_lastrow($cfgE)['act'] === 'exempt');
// 2026.12.09: an exempt row carries the device id of the token cookie and STAFF for an operator. Log only: still exempt, no output,
// no Redis round trip, nothing scored.
$exTok = gv_tok_make('rt-secret');
$exDev = gv_tok_check($exTok, 'rt-secret', 604800);
$p = t_probe($cfgE, array_merge(t_nav(), array('REQUEST_URI' => '/admin/pay')), array('_gv' => $exTok));
$row = t_lastrow($cfgE);
t_ok('exempt with a token: the row carries tok v and the device id, and it is still exempt with no Redis round trip and no score',
	$p['bytes'] === 0 && $row['act'] === 'exempt' && $row['tok'] === 'v' && $row['dev'] === $exDev && $p['rt'] === 0 && $row['sc'] === 0 && $row['rs'] === array());
$p = t_probe($cfgE, array_merge(t_nav(), array('REQUEST_URI' => '/admin/pay')), array('_gv' => 'forged.1.x'));
$row = t_lastrow($cfgE);
t_ok('exempt with a forged token: tok b, no device id, still exempt (nothing is decided on it)', $p['bytes'] === 0 && $row['act'] === 'exempt' && $row['tok'] === 'b' && $row['dev'] === '');
$exKeyFile = $T_DIR . '/staff-exempt.key.php';
file_put_contents($exKeyFile, gv_staff_key_text(str_repeat('ef', 32)));
putenv('GV_STAFF_KEY=' . $exKeyFile);
$exExp = time() + 3600;
$p = t_probe($cfgE, array_merge(t_nav(), array('REQUEST_URI' => '/admin/pay')),
	array('_gv' => $exTok, '_gvs' => '9|' . $exExp . '|' . gv_staff_sig('9', (string)$exExp, str_repeat('ef', 32))));
$row = t_lastrow($cfgE);
putenv('GV_STAFF_KEY');
@unlink($exKeyFile);
t_ok('exempt with a valid staff cookie: still act exempt, with the reason STAFF and the device id', $p['bytes'] === 0 && $row['act'] === 'exempt'
	&& $row['rs'] === array('STAFF') && $row['dev'] === $exDev && $row['ovr'] === '');

// IPv6: one /64, one counter.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfg6 = t_cfg(array(), array('log_dir' => t_mkdir_log('v6'), 'limits' => array('ip' => 3)));
$tok6 = gv_tok_make('rt-secret');
$acts = array();
for ($i = 1; $i <= 5; $i++) {
	$srv = t_nav(); $srv['REMOTE_ADDR'] = '2001:db8:aa:bb::' . dechex($i * 7919);
	$srv['HTTP_USER_AGENT'] .= ' v' . $i;                       // a new UA too: only the network counter is shared
	t_probe($cfg6, $srv, array('_gv' => $tok6));
	$acts[] = t_lastrow($cfg6)['act'];
}
t_ok('addresses of one IPv6 /64 share the per-IP limit (' . implode(',', $acts) . ')',
	$acts === array('allow', 'allow', 'allow', '429', '429'));
t_ok('the counter key is the /64, and the row keeps the full address',
	gv_redis_cmd($cx, array('GET', 'gv:ri:2001:db8:aa:bb::/64')) === '5' && strpos(t_lastrow($cfg6)['ip'], '2001:db8:aa:bb::') === 0);
$srv = t_nav(); $srv['REMOTE_ADDR'] = '2001:db8:aa:cc::1';
t_probe($cfg6, $srv, array('_gv' => $tok6));
t_ok('a different /64 has its own counter', t_lastrow($cfg6)['ci'] === 1);
gv_redis_cmd($cx, array('SET', 'gv:deny:203.0.113.77', '1', 'EX', '60'));
$srv = t_nav(); $srv['REMOTE_ADDR'] = '::ffff:203.0.113.77';
$p = t_probe($cfg6, $srv, array('_gv' => $tok6));
t_ok('an IPv4-mapped address meets the override set on the IPv4 address', $p['code'] === 403 && t_lastrow($cfg6)['ip'] === '203.0.113.77');

// Bot pass: an operator deny wins, and unverified claims share one budget.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgK = t_cfg(array(), array('log_dir' => t_mkdir_log('botpass'), 'known_bots' => array('googlebot'),
	'limits' => array('bot_unverified' => 3)));
$gb = function ($ip) { return array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
	'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x', 'REMOTE_ADDR' => $ip); };
$acts = array();
for ($i = 1; $i <= 5; $i++) { t_probe($cfgK, $gb('198.51.100.' . $i)); $acts[] = t_lastrow($cfgK)['act']; }
t_ok('unverified Googlebot claims from changing addresses share ONE budget (' . implode(',', $acts) . ')',
	$acts === array('allow_bot', 'allow_bot', 'allow_bot', 'challenge', 'challenge'));
$row = t_lastrow($cfgK);
t_ok('past the budget the claim is judged like any client, and still logged for verification',
	$row['bot'] === 'googlebot' && in_array('BOT_UNVERIFIED', $row['rs'], true));
gv_redis_cmd($cx, array('SET', 'gv:botok:66.249.66.1', '1', 'EX', '60'));
$acts = array();
for ($i = 0; $i < 4; $i++) { $p = t_probe($cfgK, $gb('66.249.66.1')); $acts[] = t_lastrow($cfgK)['act']; }
t_ok('a VERIFIED crawler is outside that budget', $acts === array('allow_bot', 'allow_bot', 'allow_bot', 'allow_bot') && $p['bytes'] === 0);
t_ok('...and does not draw on it', gv_redis_cmd($cx, array('GET', 'gv:rbu:googlebot')) === '5');
gv_redis_cmd($cx, array('SET', 'gv:deny:66.249.66.1', '1', 'EX', '60'));
$p = t_probe($cfgK, $gb('66.249.66.1'));
t_ok('an operator deny beats the bot pass', $p['code'] === 403 && t_lastrow($cfgK)['ovr'] === 'deny');
$cfgKD = t_cfg(array('port' => $P + 7), array('log_dir' => t_mkdir_log('botpass-down'), 'known_bots' => array('googlebot')));
$p = t_probe($cfgKD, $gb('198.51.100.9'));
t_ok('Redis down: the crawler pass stays open (documented)', $p['bytes'] === 0 && t_lastrow($cfgKD)['act'] === 'allow_bot');

// Meta crawlers (2026.12.07): verified in band by their network (bot_asns, AS32934), not by reverse DNS. The config below names no
// bot_asns, so the shipped default applies, as on an install whose config.php predates it.
require_once __DIR__ . '/geo-fixture.php';
$asn_dir = $T_DIR . '/geo-asn'; @mkdir($asn_dir);
// 2026.12.15: an Iranian mobile network (MCI, AS197207) and a home network (TCI, AS58224) too: the Instagram and Facebook apps prefetch a
// shared link on the phone with a facebookexternalhit User-Agent, from the visitor's own address.
$a4 = array(gf_cidr4('2.176.0.0/12'), gf_cidr4('5.112.0.0/12'), gf_cidr4('57.141.0.0/16'), gf_cidr4('173.252.0.0/16'), gf_cidr4('198.51.100.0/24'));
$a4[0][] = 58224; $a4[1][] = 197207; $a4[2][] = 32934; $a4[3][] = 32934; $a4[4][] = 64500;
file_put_contents($asn_dir . '/asn.bin', gf_pack(2, $a4, array()));
$noasn_dir = $T_DIR . '/geo-none'; @mkdir($noasn_dir);
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgM = t_cfg(array(), array('log_dir' => t_mkdir_log('meta'),
	'known_bots' => array('googlebot', 'meta-webindexer', 'facebookexternalhit', 'facebookcatalog', 'meta-externalads'),
	'preview_bots' => array('facebookexternalhit'), 'limits' => array('bot_unverified' => 1000)));
$meta = function ($ua, $ip) { return array('HTTP_USER_AGENT' => $ua, 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x', 'REMOTE_ADDR' => $ip); };
$UA_WI = 'meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)';
$UA_FB = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';
$UA_AG = 'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)';
putenv('GV_GEO_DIR=' . $asn_dir);
$p = t_probe($cfgM, $meta($UA_WI, '57.141.0.9')); $row = t_lastrow($cfgM);
t_ok('meta-webindexer from AS32934 passes as a verified crawler (allow_bot, botv ok, its own name)',
	$p['bytes'] === 0 && $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'meta-webindexer' && ($row['asn'] ?? 0) === 32934);
$p = t_probe($cfgM, $meta($UA_WI, '173.252.1.2')); $row = t_lastrow($cfgM);
t_ok('...also from its other range (the address that posts the challenge solution today)', $row['act'] === 'allow_bot' && $row['botv'] === 'ok');
t_ok('...and a verified Meta crawler does not draw on the unverified budget', gv_redis_cmd($cx, array('GET', 'gv:rbu:meta-webindexer')) === null);
gv_redis_cmd($cx, array('SET', 'gv:botok:198.51.100.7', '1', 'EX', '60'));
$p = t_probe($cfgM, $meta($UA_WI, '198.51.100.7')); $row = t_lastrow($cfgM);
t_ok('meta-webindexer from another AS is a fake claim (botv bad, BOT_FAKE) and is processed normally, whatever a DNS verdict says',
	in_array($row['act'], array('challenge', '403'), true) && $p['code'] === ($row['act'] === '403' ? 403 : 503)
	&& $row['botv'] === 'bad' && $row['bot'] === 'meta-webindexer' && in_array('BOT_FAKE', $row['rs'], true) && $row['sc'] >= 35);
$p = t_probe($cfgM, $meta($UA_FB, '173.252.1.3')); $row = t_lastrow($cfgM);
t_ok('facebookexternalhit from AS32934 passes as a verified crawler', $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'facebookexternalhit');
// 2026.12.15: a name that is ALSO in preview_bots is never a fake claim because its network check failed: it is a link preview, exactly
// as before 2026.12.07 (allow_preview on the site-wide preview budget of its name, no verdict, no BOT_FAKE; past the budget like any client).
$UA_IG = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_11_1) AppleWebKit/601.2.4 (KHTML, like Gecko) Version/9.0.1 Safari/601.2.4 facebookexternalhit/1.1 Facebot Twitterbot/1.0';
$fb_link = function ($row, $p) {
	return $p['bytes'] === 0 && $row['act'] === 'allow_preview' && $row['bot'] === 'facebookexternalhit'
		&& (string)($row['botv'] ?? '') === '' && !in_array('BOT_FAKE', $row['rs'] ?? array(), true) && (int)($row['sc'] ?? 0) === 0;
};
$p = t_probe($cfgM, $meta($UA_FB, '5.112.7.9')); $row = t_lastrow($cfgM);
t_ok('facebookexternalhit from an Iranian mobile network (MCI, AS197207) is a link preview: allow_preview, no verdict, no BOT_FAKE',
	$fb_link($row, $p) && ($row['asn'] ?? 0) === 197207);
t_ok('...it draws on the preview budget of its name, not on the crawler budgets',
	gv_redis_cmd($cx, array('GET', 'gv:rp:facebookexternalhit')) === '1' && gv_redis_cmd($cx, array('GET', 'gv:rbu:facebookexternalhit')) === null
	&& gv_redis_cmd($cx, array('GET', 'gv:rb:5.112.7.9')) === null);
$p = t_probe($cfgM, $meta($UA_IG, '2.180.33.4')); $row = t_lastrow($cfgM);
t_ok('the same from a home network (TCI, AS58224) with the on-device link-preview User-Agent (facebookexternalhit/1.1 Facebot Twitterbot/1.0)',
	$fb_link($row, $p) && ($row['asn'] ?? 0) === 58224 && gv_redis_cmd($cx, array('GET', 'gv:rp:facebookexternalhit')) === '2');
gv_redis_cmd($cx, array('SET', 'gv:botok:198.51.100.8', '1', 'EX', '60'));
$p = t_probe($cfgM, $meta($UA_FB, '198.51.100.8')); $row = t_lastrow($cfgM);
t_ok('facebookexternalhit from any other AS is a link preview too, whatever a stored DNS verdict says (no crawler pass from it)', $fb_link($row, $p));
$p = t_probe($cfgM, $meta($UA_WI, '5.112.7.10')); $row = t_lastrow($cfgM);
t_ok('meta-webindexer (a known bot NOT in preview_bots) from the same Iranian mobile network is still a fake claim (botv bad, BOT_FAKE, +35)',
	in_array($row['act'], array('challenge', '403'), true) && $row['botv'] === 'bad' && $row['bot'] === 'meta-webindexer'
	&& in_array('BOT_FAKE', $row['rs'], true) && $row['sc'] >= 35);
$cfgMP = $cfgM; $cfgMP['log_dir'] = t_mkdir_log('meta-preview-budget'); $cfgMP['limits']['preview'] = 3;
gv_redis_cmd($cx, array('DEL', 'gv:rp:facebookexternalhit'));
$acts = array(); $fakes = 0; $verdicts = 0;
for ($i = 1; $i <= 5; $i++) {
	t_probe($cfgMP, $meta($UA_FB, '5.112.8.' . $i)); $row = t_lastrow($cfgMP);
	$acts[] = $row['act'];
	if (in_array('BOT_FAKE', $row['rs'] ?? array(), true)) { $fakes++; }
	if ((string)($row['botv'] ?? '') !== '') { $verdicts++; }
}
t_ok('past the preview budget (limits.preview 3) such a request is handled like any other client, never as a fake claim (' . implode(',', $acts) . ')',
	$acts === array('allow_preview', 'allow_preview', 'allow_preview', 'challenge', 'challenge') && $fakes === 0 && $verdicts === 0
	&& (string)($row['bot'] ?? '') === '' && (int)$row['sc'] < 35);
$cfgMS = t_cfg(array(), array('log_dir' => t_mkdir_log('meta-shipped'), 'limits' => array('bot_unverified' => 1000)));
$cfgMS['known_bots'] = (require __DIR__ . '/../guard/config.php')['known_bots'];
$cfgMS['preview_bots'] = (require __DIR__ . '/../guard/config.php')['preview_bots'];
gv_redis_cmd($cx, array('DEL', 'gv:rp:facebookexternalhit'));
$p = t_probe($cfgMS, $meta($UA_FB, '173.252.1.4')); $row = t_lastrow($cfgMS);
$ms_ok = $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'facebookexternalhit';
$p = t_probe($cfgMS, $meta($UA_FB, '5.112.9.1')); $row = t_lastrow($cfgMS);
t_ok('the shipped known_bots and preview_bots (facebookexternalhit in both): AS32934 -> allow_bot, an Iranian mobile address -> allow_preview',
	in_array('facebookexternalhit', $cfgMS['known_bots'], true) && in_array('facebookexternalhit', $cfgMS['preview_bots'], true)
	&& $ms_ok && $fb_link($row, $p));
$p = t_probe($cfgM, $meta($UA_AG, '57.141.0.10')); $row = t_lastrow($cfgM);
t_ok('meta-externalagent (AI training) is not a known bot, even from AS32934: no pass',
	$p['code'] === 503 && $row['act'] === 'challenge' && (string)($row['bot'] ?? '') === '' && (string)($row['botv'] ?? '') === '');
putenv('GV_GEO_DIR=' . $noasn_dir);
gv_redis_cmd($cx, array('FLUSHALL'));
$p = t_probe($cfgM, $meta($UA_WI, '57.141.0.9')); $row = t_lastrow($cfgM);
t_ok('no ASN database: meta-webindexer fails CLOSED (no pass, no verdict, BOT_ASN_UNKNOWN)',
	$p['code'] === 503 && $row['act'] === 'challenge' && (string)($row['botv'] ?? '') === '' && in_array('BOT_ASN_UNKNOWN', $row['rs'], true));
gv_redis_cmd($cx, array('SET', 'gv:botok:57.141.0.9', '1', 'EX', '60'));
$p = t_probe($cfgM, $meta($UA_WI, '57.141.0.9')); $row = t_lastrow($cfgM);
t_ok('...a stored reverse-DNS verdict does not open it either', $row['act'] === 'challenge' && in_array('BOT_ASN_UNKNOWN', $row['rs'], true));
$p = t_probe($cfgM, $meta($UA_FB, '173.252.1.3')); $row = t_lastrow($cfgM);
t_ok('no ASN database: facebookexternalhit keeps its link-preview pass (allow_preview), as before',
	$p['bytes'] === 0 && $row['act'] === 'allow_preview' && $row['bot'] === 'facebookexternalhit');
putenv('GV_GEO_DIR');

// AI crawlers (2026.12.10): verified in band by the IP range list their operator publishes (bot_ranges), never by the User-Agent alone.
// The config below names no bot_ranges, so the shipped default applies, as on an install whose config.php predates it.
$rl_dir = $T_DIR . '/lists-botrange'; @mkdir($rl_dir);
putenv('GV_LISTS_DIR=' . $rl_dir);
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgR = t_cfg(array(), array('log_dir' => t_mkdir_log('botranges'),
	'known_bots' => array('googlebot', 'claudebot', 'claude-searchbot', 'claude-user', 'gptbot', 'oai-searchbot', 'chatgpt-user', 'perplexitybot', 'perplexity-user'),
	'limits' => array('bot_unverified' => 1000)));
$UA_CB = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)';
$UA_GPT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot';
$UA_PX = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)';
$CB_URL = 'https://claude.com/crawling/bots.json';
$GPT_URL = 'https://openai.com/gptbot.json';
$PX_URL = 'https://www.perplexity.ai/perplexitybot.json';
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('ClaudeBot, its range list never downloaded: fails CLOSED (no pass, no verdict, BOT_RANGES_MISSING)',
	$p['code'] === 503 && $row['act'] === 'challenge' && (string)($row['botv'] ?? '') === '' && $row['bot'] === 'claudebot' && in_array('BOT_RANGES_MISSING', $row['rs'], true));
gv_redis_cmd($cx, array('SET', 'gv:botok:216.73.216.5', '1', 'EX', '60'));
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('...a stored reverse-DNS verdict does not open it either', $row['act'] === 'challenge' && in_array('BOT_RANGES_MISSING', $row['rs'], true));
file_put_contents(gv_bot_range_file($CB_URL), "#gv-botrange v1 v6=0\n216.73.216.0/22\n34.162.230.222/32\n");
file_put_contents(gv_bot_range_file($GPT_URL), "#gv-botrange v1 v6=0\n132.196.86.0/24\n");
file_put_contents(gv_bot_range_file($PX_URL), "#gv-botrange v1 v6=0\n18.97.9.96/32\n");
gv_redis_cmd($cx, array('FLUSHALL'));
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('ClaudeBot from inside Anthropic\'s published ranges passes as a verified crawler (allow_bot, botv ok, its own name)',
	$p['bytes'] === 0 && $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'claudebot');
t_ok('...and a verified crawler does not draw on the unverified budget', gv_redis_cmd($cx, array('GET', 'gv:rbu:claudebot')) === null);
$p = t_probe($cfgR, $meta('Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)', '34.162.230.222')); $row = t_lastrow($cfgR);
t_ok('Claude-User from an address on the same (shared Anthropic) list passes too', $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'claude-user');
$p = t_probe($cfgR, $meta($UA_GPT, '132.196.86.77')); $row = t_lastrow($cfgR);
t_ok('GPTBot inside OpenAI\'s gptbot.json ranges passes', $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'gptbot');
$p = t_probe($cfgR, $meta($UA_PX, '18.97.9.96')); $row = t_lastrow($cfgR);
t_ok('PerplexityBot on its published /32 passes', $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'perplexitybot');
gv_redis_cmd($cx, array('SET', 'gv:botok:3.5.5.5', '1', 'EX', '60'));
$p = t_probe($cfgR, $meta($UA_CB, '3.5.5.5')); $row = t_lastrow($cfgR);
t_ok('ClaudeBot from an AWS address outside the published ranges is a fake claim (botv bad, BOT_FAKE) and is processed normally, whatever a DNS verdict says',
	in_array($row['act'], array('challenge', '403'), true) && $p['code'] === ($row['act'] === '403' ? 403 : 503)
	&& $row['botv'] === 'bad' && $row['bot'] === 'claudebot' && in_array('BOT_FAKE', $row['rs'], true) && $row['sc'] >= 35);
$p = t_probe($cfgR, $meta($UA_PX, '18.97.9.97')); $row = t_lastrow($cfgR);
t_ok('PerplexityBot one address next to its /32 is a fake claim', $row['botv'] === 'bad' && in_array('BOT_FAKE', $row['rs'], true));
$p = t_probe($cfgR, $meta($UA_GPT, '2001:db8::5')); $row = t_lastrow($cfgR);
t_ok('GPTBot from IPv6 while the list holds no IPv6 range is a fake claim', $row['botv'] === 'bad' && in_array('BOT_FAKE', $row['rs'], true));
$p = t_probe($cfgR, $meta($UA_GPT, '216.73.216.9')); $row = t_lastrow($cfgR);
t_ok('the list of ANOTHER operator verifies nothing: GPTBot from Anthropic\'s range is a fake claim', $row['bot'] === 'gptbot' && $row['botv'] === 'bad');
// 2026.12.15: the same rule as for bot_asns. A range-verified name that the operator ALSO lists in preview_bots (here ChatGPT-User, which
// fetches a page a user shared in a chat) is a link preview when its range check fails, never BOT_FAKE; GPTBot (not in preview_bots) still is.
$CU_URL = 'https://openai.com/chatgpt-user.json';
file_put_contents(gv_bot_range_file($CU_URL), "#gv-botrange v1 v6=0
23.98.142.176/28
");
$cfgRP = $cfgR; $cfgRP['log_dir'] = t_mkdir_log('botranges-preview'); $cfgRP['preview_bots'] = array('chatgpt-user');
$UA_CU = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot';
$p = t_probe($cfgRP, $meta($UA_CU, '23.98.142.180')); $row = t_lastrow($cfgRP);
t_ok('ChatGPT-User (also in preview_bots) inside its published range: allow_bot, botv ok', $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && $row['bot'] === 'chatgpt-user');
$p = t_probe($cfgRP, $meta($UA_CU, '5.112.7.11')); $row = t_lastrow($cfgRP);
t_ok('...outside it: a link preview (allow_preview, its preview budget), no verdict, no BOT_FAKE',
	$p['bytes'] === 0 && $row['act'] === 'allow_preview' && $row['bot'] === 'chatgpt-user' && (string)($row['botv'] ?? '') === ''
	&& !in_array('BOT_FAKE', $row['rs'] ?? array(), true) && gv_redis_cmd($cx, array('GET', 'gv:rp:chatgpt-user')) === '1');
$p = t_probe($cfgRP, $meta($UA_GPT, '5.112.7.12')); $row = t_lastrow($cfgRP);
t_ok('...while GPTBot, not in preview_bots, from the same address is still a fake claim', $row['bot'] === 'gptbot' && $row['botv'] === 'bad' && in_array('BOT_FAKE', $row['rs'], true));
touch(gv_bot_range_file($CB_URL), time() - 10 * 86400);
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('a list last updated 10 days ago (a host that cannot download it) keeps working: allow_bot, botv ok',
	$p['bytes'] === 0 && $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && !in_array('BOT_RANGES_MISSING', $row['rs'] ?? array(), true));
touch(gv_bot_range_file($CB_URL), time() - 31 * 86400);
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('...31 days old: still allow_bot, botv ok (only the panel warns, past GV_BOT_RANGES_WARN_AGE = 30 days)',
	$p['bytes'] === 0 && $row['act'] === 'allow_bot' && $row['botv'] === 'ok' && GV_BOT_RANGES_WARN_AGE === 30 * 86400);
$p = t_probe($cfgR, $meta($UA_CB, '3.5.5.5')); $row = t_lastrow($cfgR);
t_ok('...and an old list still refutes a claim from outside it (botv bad, BOT_FAKE)', $row['botv'] === 'bad' && in_array('BOT_FAKE', $row['rs'], true));
file_put_contents(gv_bot_range_file($CB_URL), "not a range file\n216.73.216.0/22\n");
$p = t_probe($cfgR, $meta($UA_CB, '216.73.216.5')); $row = t_lastrow($cfgR);
t_ok('an unreadable list (no header): fails CLOSED', $row['act'] === 'challenge' && in_array('BOT_RANGES_MISSING', $row['rs'], true));
$cfgR2 = $cfgR; $cfgR2['bot_ranges'] = array('claudebot' => '');
$p = t_probe($cfgR2, $meta($UA_CB, '3.5.5.6')); $row = t_lastrow($cfgR2);
t_ok('bot_ranges emptied for a name: back to the reverse-DNS path (no ranges reason, unverified pass)', $row['act'] === 'allow_bot' && !in_array('BOT_RANGES_MISSING', $row['rs'] ?? array(), true) && (string)($row['botv'] ?? '') === '');
$cfgR3 = $cfgR; $cfgR3['bot_ranges'] = array(); $cfgR3['bot_asns'] = array('claudebot' => array(16509, 14618));
$p = t_probe($cfgR3, $meta($UA_CB, '3.5.5.7')); $row = t_lastrow($cfgR3);
t_ok('a shared cloud AS (AWS) in bot_asns is ignored: it verifies nobody', gv_bot_asns($cfgR3, 'claudebot') === array() && gv_bot_asns(array('bot_asns' => array('x' => array(8075, 15169, 13335, 32934))), 'x') === array(32934)
	&& (string)($row['botv'] ?? '') !== 'ok');
foreach ((array)glob($rl_dir . '/*') as $x) { @unlink($x); }
putenv('GV_LISTS_DIR');

// Cookies.
$cfgC = t_cfg(array(), array('log_dir' => t_mkdir_log('cookie')));
$good = gv_tok_make('rt-secret');
$p = t_probe($cfgC, array_merge(t_nav(), array('HTTP_COOKIE' => '_gv[]=x')), array('_gv' => array('x')));
t_ok('Cookie: _gv[]=x raises no warning: just the challenge page', $p['code'] === 503 && $p['bytes'] > 1000);
$out_len = $p['bytes'];
$p = t_probe($cfgC, t_nav());
t_ok('...byte for byte the size of an ordinary challenge', abs($p['bytes'] - $out_len) < 8);
$p = t_probe($cfgC, array_merge(t_nav(), array('HTTP_COOKIE' => '_gv=stale-junk; _gv=' . $good)), array('_gv' => 'stale-junk'));
t_ok('a stale cookie in front of a valid one no longer locks the visitor in a challenge loop',
	$p['bytes'] === 0 && t_lastrow($cfgC)['act'] === 'allow' && t_lastrow($cfgC)['tok'] === 'v');
$p = t_probe($cfgC, array_merge(t_nav(), array('HTTP_COOKIE' => '_gv=junk1; _gv=junk2')), array('_gv' => 'junk1'));
t_ok('two invalid cookies are still a challenge', $p['code'] === 503 && t_lastrow($cfgC)['tok'] === 'b');

// Handshake in monitor mode.
$cfgHM = t_cfg(array(), array('log_dir' => t_mkdir_log('hs-mon'),
	'enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false)));
$p = t_probe($cfgHM, array('REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'x', 'HTTP_X_GV' => 'garbage', 'HTTP_X_GV_P' => '1'));
$row = t_lastrow($cfgHM);
t_ok('monitor mode refuses nothing: a bad nonce is logged in shadow and the request runs',
	$p['bytes'] === 0 && ($p['code'] ?? 200) !== 403 && $row['act'] === 'nonce_bad' && $row['sh'] === 1);
$p = t_probe($cfgC, array('REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'x', 'HTTP_X_GV' => 'garbage', 'HTTP_X_GV_P' => '1'));
t_ok('with the challenge enforced a bad nonce is still a 403', $p['code'] === 403 && t_lastrow($cfgC)['sh'] === 0);

// Guard answers must not be cacheable by LiteSpeed.
t_ok('403, 429, the challenge page and the answer to a mark of that page send X-LiteSpeed-Cache-Control: no-cache (and the response that sets an observe token, twice: set + header callback)',
	substr_count(file_get_contents(__DIR__ . '/../guard/guard.php'), "header('X-LiteSpeed-Cache-Control: no-cache')") === 4
	&& substr_count(file_get_contents(__DIR__ . '/../guard/challenge.php'), "header('X-LiteSpeed-Cache-Control: no-cache')") === 2);

// --------------------------------------------------------------------------
t_section('Review hardening: a Redis that answers but will not count');

gv_redis_cmd($cx, array('FLUSHALL'));
$cfgO = t_cfg(array(), array('log_dir' => t_mkdir_log('oom')));
$tokO = gv_tok_make('rt-secret');
$old_policy = gv_redis_cmd($cx, array('CONFIG', 'GET', 'maxmemory-policy'));
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory-policy', 'noeviction'));
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '1'));
$p = t_probe($cfgO, t_nav(), array('_gv' => $tokO));
$row = t_lastrow($cfgO);
gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory', '0'));
if (is_array($old_policy) && isset($old_policy[1])) { gv_redis_cmd($cx, array('CONFIG', 'SET', 'maxmemory-policy', $old_policy[1])); }
t_ok('out-of-memory Redis: the request is allowed with zero output', $p['bytes'] === 0 && $row['act'] === 'allow');
t_ok('...but the row is marked degraded instead of looking healthy (rd=1, counters 0)', $row['rd'] === 1 && $row['ci'] === 0);
t_ok('...and guard-errors.log names it', is_file($cfgO['log_dir'] . '/guard-errors.log')
	&& strpos(file_get_contents($cfgO['log_dir'] . '/guard-errors.log'), 'redis_cmd_error') !== false);
$p = t_probe($cfgO, t_nav(), array('_gv' => $tokO));
t_ok('once Redis counts again the row is healthy', t_lastrow($cfgO)['rd'] === 0 && t_lastrow($cfgO)['ci'] === 1);

// Breaker marker: a future mtime is stale, and an unwritable log dir moves it.
$cfgF = t_cfg(array(), array('log_dir' => t_mkdir_log('future')));
touch($cfgF['log_dir'] . '/.redis-down', time() + 3600);
$p = t_probe($cfgF, t_nav(), array('_gv' => $tokO));
t_ok('a breaker marker dated in the future does not switch Redis off', t_lastrow($cfgF)['rd'] === 0 && $p['rt'] >= 1);
gv_redis_ctx(array('log_dir' => $cfgF['log_dir']));
t_ok('the marker lives in the log directory when it is writable', gv_breaker_path() === $cfgF['log_dir'] . '/.redis-down');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	$ro = t_mkdir_log('readonly'); chmod($ro, 0555);
	gv_redis_ctx(array('log_dir' => $ro));
	t_ok('...and moves to the temp directory when it is not',
		strpos(gv_breaker_path(), rtrim(sys_get_temp_dir(), '/')) === 0 && strpos(gv_breaker_path(), $ro) === false);
	chmod($ro, 0755);
} else {
	t_skip('breaker marker fallback', 'running as root: every directory is writable');
}
// --------------------------------------------------------------------------
t_section('Log storage: skipped paths and the free-space floor (real requests)');

$cfgL = t_cfg(array(), array('log_dir' => t_mkdir_log('skip1'), 'capture_outcomes' => true,
	'exempt_paths' => array('/gv-admin/', '/pay/'), 'log_skip_paths' => array('/gv-admin/'), 'log_min_free_mb' => 0));
$r1 = t_nav(); $r1['REQUEST_URI'] = '/gv-admin/index.php?r=logs';
$p = t_probe($cfgL, $r1);
t_ok('a log_skip_paths request writes no line at all (decision or outcome)', t_rows($cfgL) === array() && $p['bytes'] === 0);
$r2 = t_nav(); $r2['REQUEST_URI'] = '/pay/callback';
t_probe($cfgL, $r2);
$rows = t_rows($cfgL);
t_ok('an exempt path that is not skipped is still logged (act=exempt)', count($rows) >= 1 && $rows[0]['act'] === 'exempt' && $rows[0]['p'] === '/pay/callback');
$r3 = t_nav(); $r3['REQUEST_URI'] = '/gv-admin/../product/1';
t_probe($cfgL, $r3);
t_ok('a dot-segment path cannot hide itself under a skipped prefix', (bool)array_filter(t_rows($cfgL), function ($r) { return isset($r['p']) && $r['p'] === '/gv-admin/../product/1'; }));
$r4 = t_nav(); $r4['REQUEST_URI'] = '/product/2';
t_probe($cfgL, $r4);
t_ok('ordinary requests are logged as before', t_lastrow($cfgL)['p'] === '/product/2');

$cfgD = t_cfg(array(), array('log_dir' => t_mkdir_log('diskfloor'), 'log_min_free_mb' => 1000000));
$p = t_probe($cfgD, t_nav());
t_ok('below the free-space floor nothing is logged and the guard still answers', t_rows($cfgD) === array() && $p['rt'] !== -1);
t_ok('...and guard-errors.log says why (disk_low)', is_file($cfgD['log_dir'] . '/guard-errors.log')
	&& strpos(file_get_contents($cfgD['log_dir'] . '/guard-errors.log'), 'disk_low') !== false);
$cfgD['log_min_free_mb'] = 0;
t_probe($cfgD, t_nav());
t_ok('with the floor off (0) the same request is logged', count(t_rows($cfgD)) >= 1);

// --------------------------------------------------------------------------
t_section('2026.12.04: the ignored check (challenge.ignored_max), real requests');

// One address, two User-Agents. ignored_max 3: page views 1-3 get the check page, the 4th (N+1) a CAPTCHA.
$ig_ip = '198.51.100.41';
$ig_ua2 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0';
$ig_nav = function ($ua = null, array $extra = array()) use ($ig_ip) {
	$r = t_nav();
	$r['REMOTE_ADDR'] = $ig_ip;
	if ($ua !== null) { $r['HTTP_USER_AGENT'] = $ua; }
	return array_merge($r, $extra);
};
$ig_key = function ($ua) use ($ig_ip) {
	return gv_ignored_key(array('ipn' => gv_ip_net($ig_ip), 'ua' => $ua));
};
$ig_cnt = function ($ua) use ($cx, $ig_key) { $v = gv_redis_cmd($cx, array('GET', $ig_key($ua))); return is_numeric($v) ? (int)$v : 0; };
$ig_rs = function ($row) { return (isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array(); };
$ig_has = function ($row, $code) use ($ig_rs) { return in_array($code, $ig_rs($row), true); };
$ig_ua1 = t_nav()['HTTP_USER_AGENT'];
$ig_lim = array('ip' => 100000, 'ip_ua' => 100000, 'device' => 100000, 'mint' => 100000);

// Off (the default, ignored_max 0): nothing is read, counted or logged.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgI0 = t_cfg(array(), array('log_dir' => t_mkdir_log('ign0'), 'limits' => $ig_lim));
t_ok('config: challenge.ignored_max defaults to 0 (off) and ignored_window to 3600',
	gv_cfg_defaults(array())['challenge']['ignored_max'] === 0 && gv_cfg_defaults(array())['challenge']['ignored_window'] === 3600);
for ($i = 0; $i < 6; $i++) { t_probe($cfgI0, $ig_nav()); }
$ig_rows = t_rows($cfgI0);
$ig_keys = gv_redis_cmd($cx, array('KEYS', '*chi:*'));
t_ok('ignored_max 0: six unsolved check pages write no counter key and no CHAL_IGNORED / SH_CHAL_IGNORED reason; every row is the plain check page',
	count($ig_rows) === 6 && is_array($ig_keys) && $ig_keys === array()
	&& !array_filter($ig_rows, function ($r) use ($ig_has) { return $ig_has($r, 'CHAL_IGNORED') || $ig_has($r, 'SH_CHAL_IGNORED') || ($r['cap'] ?? '') !== '' || $r['act'] !== 'challenge'; }));

// On, inside the share (pct 100), enforce.challenge on.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgI = t_cfg(array(), array('log_dir' => t_mkdir_log('ign1'), 'limits' => $ig_lim, 'challenge' => array('pow_bits' => 10, 'ignored_max' => 3, 'ignored_window' => 3600)));
for ($i = 0; $i < 3; $i++) { t_probe($cfgI, $ig_nav()); }
$ig_rows = t_rows($cfgI);
$ttl = gv_redis_cmd($cx, array('TTL', $ig_key($ig_ua1)));
t_ok('page views 1-3 without a token: the plain check page each time, the counter is 3 with the window as its TTL',
	count($ig_rows) === 3 && $ig_cnt($ig_ua1) === 3 && is_int($ttl) && $ttl > 3500 && $ttl <= 3600
	&& !array_filter($ig_rows, function ($r) use ($ig_rs) { return $r['act'] !== 'challenge' || ($r['cap'] ?? '') !== '' || $ig_rs($r) !== array(); }));
// Requests that are not gated token-less page navigations do not count.
t_probe($cfgI, $ig_nav(null, array('HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest')));
t_probe($cfgI, $ig_nav(null, array('REQUEST_METHOD' => 'POST')));
t_probe($cfgI, $ig_nav(), array('_gv' => gv_tok_make('rt-secret', 'ign-nonce-1', 'p')));
$ig_rows = t_rows($cfgI);
$ig_tokrow = end($ig_rows);
t_ok('an XHR / JSON GET, a POST and a page view WITH a valid token leave the counter at 3; the token holder is allowed',
	$ig_cnt($ig_ua1) === 3 && $ig_tokrow['tok'] === 'v' && $ig_tokrow['act'] === 'allow' && !$ig_has($ig_tokrow, 'CHAL_IGNORED'));
$p = t_probe($cfgI, $ig_nav());
$ig_r4 = t_lastrow($cfgI);
t_ok('page view N+1 (the 4th) without a token: a CAPTCHA (cap show) with reason CHAL_IGNORED, and the counter is 4',
	$p['code'] === 503 && $p['bytes'] > 0 && $ig_r4['act'] === 'challenge' && ($ig_r4['cap'] ?? '') === 'show' && $ig_has($ig_r4, 'CHAL_IGNORED') && !$ig_has($ig_r4, 'SH_CHAL_IGNORED') && $ig_cnt($ig_ua1) === 4);
t_ok('...and the CAPTCHA page counted against the per-IP CAPTCHA budget (cpi)', (int)gv_redis_cmd($cx, array('GET', gv_key('cpi:' . gv_ip_net($ig_ip)))) === 1);
// Shared address: another User-Agent has its own counter.
t_probe($cfgI, $ig_nav($ig_ua2));
$ig_o = t_lastrow($cfgI);
t_ok('same address, another User-Agent: the plain check page (no CAPTCHA, no CHAL_IGNORED), its own counter at 1, the first one still 4',
	$ig_o['act'] === 'challenge' && ($ig_o['cap'] ?? '') === '' && !$ig_has($ig_o, 'CHAL_IGNORED') && $ig_cnt($ig_ua2) === 1 && $ig_cnt($ig_ua1) === 4);
// Reset on mint: a solved proof of work for this address + User-Agent deletes the counter.
$ig_n = gv_nonce_make('rt-secret', $ig_ua1, $ig_ip, 10);
$p = t_post($cfgI, $ig_n, t_solve($ig_n), $ig_ua1, $ig_ip);
t_ok('a solved check (token issued, 204) resets the counter of that address + User-Agent; the other User-Agent keeps its count',
	$p['code'] === 204 && t_lastrow($cfgI)['act'] === 'token_issued' && gv_redis_cmd($cx, array('EXISTS', $ig_key($ig_ua1))) === 0 && $ig_cnt($ig_ua2) === 1);
t_probe($cfgI, $ig_nav());
$ig_a = t_lastrow($cfgI);
t_ok('...so the next token-less page view from it is the plain check page again (counter 1)',
	$ig_a['act'] === 'challenge' && ($ig_a['cap'] ?? '') === '' && !$ig_has($ig_a, 'CHAL_IGNORED') && $ig_cnt($ig_ua1) === 1);
// A refused handshake (a wrong proof of work, enforce.challenge on: 403) is no token, so it does not reset.
$ig_n = gv_nonce_make('rt-secret', $ig_ua1, $ig_ip, 10);
$p = t_post($cfgI, $ig_n, 'nope', $ig_ua1, $ig_ip);
t_ok('a refused handshake (pow_bad, 403) issues no token and does not reset the counter', $p['code'] === 403 && $ig_cnt($ig_ua1) === 1);
$ig_csrc = (string)file_get_contents(__DIR__ . '/../guard/captcha.php');
t_ok('the CAPTCHA handshake resets the counter on its token path too (source)', strpos($ig_csrc, "array('DEL', gv_ignored_key(\$f))") !== false);

// Outside the share (pct 0): only logged.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgIo = t_cfg(array(), array('log_dir' => t_mkdir_log('ign2'), 'limits' => $ig_lim, 'challenge' => array('pct' => 0, 'ignored_max' => 3)));
for ($i = 0; $i < 4; $i++) { $p = t_probe($cfgIo, $ig_nav()); }
$ig_rows = t_rows($cfgIo);
$ig_last = end($ig_rows);
t_ok('outside the browser-check share: page view N+1 is let through (sh 1, SH_CANARY) and only logged with SH_CHAL_IGNORED, no CAPTCHA',
	count($ig_rows) === 4 && $ig_last['sh'] === 1 && ($ig_last['cap'] ?? '') === '' && $ig_has($ig_last, 'SH_CHAL_IGNORED') && !$ig_has($ig_last, 'CHAL_IGNORED')
	&& $ig_has($ig_last, 'SH_CANARY') && $p['bytes'] === 0 && !$ig_has($ig_rows[2], 'SH_CHAL_IGNORED') && $ig_cnt($ig_ua1) === 4);
// Monitor mode (enforce.challenge off): only logged.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgIm = t_cfg(array(), array('log_dir' => t_mkdir_log('ign3'), 'limits' => $ig_lim, 'enforce' => array('challenge' => false), 'challenge' => array('ignored_max' => 3)));
for ($i = 0; $i < 4; $i++) { $p = t_probe($cfgIm, $ig_nav()); }
$ig_last = t_lastrow($cfgIm);
t_ok('monitor mode (enforce.challenge off): page view N+1 is let through and only logged with SH_CHAL_IGNORED',
	$ig_last['sh'] === 1 && ($ig_last['cap'] ?? '') === '' && $ig_has($ig_last, 'SH_CHAL_IGNORED') && !$ig_has($ig_last, 'CHAL_IGNORED') && $p['bytes'] === 0);
t_ok('overlay: challenge.ignored_max takes 0..100000, ignored_window 60..86400',
	gv_overlay_validate('challenge.ignored_max', 0)[0] && gv_overlay_validate('challenge.ignored_max', 30)[0] && !gv_overlay_validate('challenge.ignored_max', -1)[0]
	&& gv_overlay_validate('challenge.ignored_window', 60)[0] && !gv_overlay_validate('challenge.ignored_window', 59)[0] && !gv_overlay_validate('challenge.ignored_window', 86401)[0]);

t_section('2026.12.11: the score CAPTCHA (captcha.score), real requests');

// The effective score is set exactly through the reputation verdict of a device (signals.reputation is on in t_cfg, and t_nav()
// scores 0): a token whose device has rep:<dev> = N comes in at esc N. A token-less page view with only three headers scores
// 50 (NO_AL 15 + NO_SF 20 + FEW_HDR 15).
$sc_ip = '198.51.100.71';
$sc_lim = array('ip' => 100000, 'ip_ua' => 100000, 'device' => 100000, 'mint' => 100000, 'device_hour' => 100000, 'device_day' => 100000);
$sc_dev = function ($n) { return sprintf('%024x', 0xc0de00 + $n); };
$sc_tok = function ($n, $level = 'p') use ($sc_dev) { return array('_gv' => gv_tok_make('rt-secret', '', $level, $sc_dev($n))); };
$sc_rep = function ($n, $rep) use ($cx, $sc_dev) { gv_redis_cmd($cx, array('SET', gv_key('rep:' . $sc_dev($n)), (string)$rep, 'EX', '600')); };
$sc_nav = function (array $extra = array()) use ($sc_ip) { $r = t_nav(); $r['REMOTE_ADDR'] = $sc_ip; return array_merge($r, $extra); };
$sc_bare = function () use ($sc_ip) { return array('HTTP_USER_AGENT' => t_nav()['HTTP_USER_AGENT'], 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x', 'REMOTE_ADDR' => $sc_ip); };
$sc_rs = function ($row) { return (isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array(); };
$sc_has = function ($row, $code) use ($sc_rs) { return in_array($code, $sc_rs($row), true); };
$sc_none = function ($row) use ($sc_has) { return !$sc_has($row, 'CAPT_SCORE') && !$sc_has($row, 'SH_CAPT_SCORE'); };
$sc_cpi = function () use ($cx, $sc_ip) { $v = gv_redis_cmd($cx, array('GET', gv_key('cpi:' . gv_ip_net($sc_ip)))); return is_numeric($v) ? (int)$v : 0; };
$sc_cfg = function ($name, array $cap, array $over = array()) use ($sc_lim) {
	return t_cfg(array(), array_replace_recursive(array('log_dir' => t_mkdir_log($name), 'limits' => $sc_lim, 'hard_block_score' => 60,
		'enforce' => array('block' => false, 'challenge' => true, 'ratelimit' => true), 'challenge' => array('pow_bits' => 10),
		'captcha' => array_merge(array('ip_budget' => 100, 'ip_window' => 900), $cap)), $over));
};
$sc_run = function (array $cfg, array $server, array $cookie = array()) { $p = t_probe($cfg, $server, $cookie); return array($p, t_lastrow($cfg)); };

// Config: defaults, validation, the overlay, the unconfigured secret.
$sc_d = gv_cfg_defaults(array());
t_ok('config: captcha.score defaults to 0 (off) and captcha.score_mode to log',
	$sc_d['captcha']['score'] === 0 && $sc_d['captcha']['score_mode'] === 'log');
$sc_v = function ($score, $mode) { $c = gv_cfg_defaults(array('captcha' => array('score' => $score, 'score_mode' => $mode))); return array($c['captcha']['score'], $c['captcha']['score_mode']); };
t_ok('config.php: a score that is not a whole number 0-100 is off; a mode other than enforce is log',
	$sc_v(40, 'enforce') === array(40, 'enforce') && $sc_v('55', 'log') === array(55, 'log') && $sc_v(101, 'enforce') === array(0, 'enforce')
	&& $sc_v(-5, 'x') === array(0, 'log') && $sc_v('4.5', 'ENFORCE') === array(0, 'log') && $sc_v(true, true) === array(0, 'log') && $sc_v(100, 'log') === array(100, 'log'));
t_ok('overlay: captcha.score takes the whole numbers 0..100, captcha.score_mode log or enforce',
	gv_overlay_validate('captcha.score', 0)[0] && gv_overlay_validate('captcha.score', 100)[0] && !gv_overlay_validate('captcha.score', 101)[0]
	&& !gv_overlay_validate('captcha.score', -1)[0] && !gv_overlay_validate('captcha.score', '40')[0]
	&& gv_overlay_validate('captcha.score_mode', 'log')[0] && gv_overlay_validate('captcha.score_mode', 'enforce')[0] && !gv_overlay_validate('captcha.score_mode', 'on')[0]);
$sc_cf = $T_DIR . '/cfg-score-unset.php';
file_put_contents($sc_cf, '<?php return ' . var_export(array('secret' => 'CHANGE_ME', 'captcha' => array('score' => 40, 'score_mode' => 'enforce')), true) . ';');
putenv('GV_CONFIG=' . $sc_cf); putenv('GV_OVERLAY=' . $T_DIR . '/no-overlay.json');
$sc_u = gv_cfg_load();
putenv('GV_CONFIG'); putenv('GV_OVERLAY');
t_ok('the secret unconfigured: score_mode is forced to log (the threshold stays, so the rows are still marked)',
	$sc_u['captcha']['score_mode'] === 'log' && $sc_u['captcha']['score'] === 40);

// Off (the default): nothing new on any row, no budget read or count, the same round trips as before.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgS0 = $sc_cfg('score0', array());
$sc_rep(1, 80);
list($p0, $r0) = $sc_run($cfgS0, $sc_nav(), $sc_tok(1));
list($p0b, $r0b) = $sc_run($cfgS0, $sc_bare());
t_ok('off: a token holder at esc 80 (block in test mode) is let through as a shadow 403, a token-less page at 50 gets the browser check; no CAPT_SCORE / SH_CAPT_SCORE, no CAPTCHA',
	$p0['bytes'] === 0 && $r0['esc'] === 80 && $r0['act'] === '403' && $r0['sh'] === 1 && $sc_none($r0) && !isset($r0['cap'])
	&& $p0b['code'] === 503 && $r0b['act'] === 'challenge' && $r0b['sc'] === 50 && $sc_none($r0b) && !isset($r0b['cap']) && $sc_cpi() === 0);

// Log mode: only SH_CAPT_SCORE, nobody sees a change.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgSL = $sc_cfg('scorel', array('score' => 40, 'score_mode' => 'log'));
$sc_rep(1, 80); $sc_rep(2, 50); $sc_rep(3, 39);
list($pl1, $rl1) = $sc_run($cfgSL, $sc_nav(), $sc_tok(1));
list($pl2, $rl2) = $sc_run($cfgSL, $sc_nav(), $sc_tok(2));
list($pl3, $rl3) = $sc_run($cfgSL, $sc_nav(), $sc_tok(3));
list($pl4, $rl4) = $sc_run($cfgSL, $sc_bare());
t_ok('log mode, esc 80 (would be a 403, block in test mode): still let through (shadow 403), the row only adds SH_CAPT_SCORE',
	$pl1['bytes'] === 0 && $rl1['act'] === '403' && $rl1['sh'] === 1 && $sc_has($rl1, 'SH_CAPT_SCORE') && !$sc_has($rl1, 'CAPT_SCORE') && !isset($rl1['cap']));
t_ok('log mode, esc 50 (a plain allow): still allowed, a plain row (sh 0) with SH_CAPT_SCORE; esc 39 (below the threshold) has nothing',
	$pl2['bytes'] === 0 && $rl2['act'] === 'allow' && $rl2['sh'] === 0 && $rl2['esc'] === 50 && $sc_rs($rl2) === array('SH_CAPT_SCORE')
	&& $pl3['bytes'] === 0 && $rl3['act'] === 'allow' && $rl3['esc'] === 39 && $sc_rs($rl3) === array());
t_ok('log mode, a token-less page view at 50: the same browser check page as before (no CAPTCHA) with SH_CAPT_SCORE',
	$pl4['code'] === 503 && $pl4['bytes'] === $p0b['bytes'] && $rl4['act'] === 'challenge' && $rl4['sh'] === 0 && $sc_has($rl4, 'SH_CAPT_SCORE') && !isset($rl4['cap']));
t_ok('log mode: no CAPTCHA was counted against the per-IP budget, and the round trips are those of the feature switched off',
	$sc_cpi() === 0 && $pl1['rt'] === $p0['rt'] && $pl4['rt'] === $p0b['rt']);

// Enforce mode: the CAPTCHA from the threshold on, counted against the budget.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgSE = $sc_cfg('scoree', array('score' => 40, 'score_mode' => 'enforce'));
$sc_rep(1, 40); $sc_rep(2, 39); $sc_rep(3, 80);
list($pe1, $re1) = $sc_run($cfgSE, $sc_nav(), $sc_tok(1));
t_ok('enforce, esc exactly at the threshold (40) with a valid token: a CAPTCHA (cap show, act challenge, sh 0) with CAPT_SCORE, nothing else',
	$pe1['code'] === 503 && $pe1['bytes'] > 0 && $re1['act'] === 'challenge' && $re1['sh'] === 0 && ($re1['cap'] ?? '') === 'show'
	&& $re1['esc'] === 40 && $sc_rs($re1) === array('CAPT_SCORE'));
t_ok('...and the CAPTCHA page counted against the per-IP CAPTCHA budget (cpi 1)', $sc_cpi() === 1);
list($pe2, $re2) = $sc_run($cfgSE, $sc_nav(), $sc_tok(2));
t_ok('enforce, esc 39: allowed, nothing on the row, nothing counted', $pe2['bytes'] === 0 && $re2['act'] === 'allow' && $sc_rs($re2) === array() && $sc_cpi() === 1);
list($pe3, $re3) = $sc_run($cfgSE, $sc_nav(), $sc_tok(3));
t_ok('enforce, esc 80 with the block in test mode: a CAPTCHA instead of the shadow 403 (CAPT_SCORE, and SH_403 names the block it replaces)',
	$pe3['code'] === 503 && ($re3['cap'] ?? '') === 'show' && $re3['act'] === 'challenge' && $re3['sh'] === 0 && $sc_has($re3, 'CAPT_SCORE') && $sc_has($re3, 'SH_403'));
list($pe4, $re4) = $sc_run($cfgSE, $sc_bare());
t_ok('enforce, a token-less page view at 50: the CAPTCHA instead of the browser check',
	$pe4['code'] === 503 && ($re4['cap'] ?? '') === 'show' && $re4['act'] === 'challenge' && $sc_has($re4, 'CAPT_SCORE') && $pe4['bytes'] !== $p0b['bytes']);
$sc_rep(4, 80);
list($pe5, $re5) = $sc_run($cfgSE, $sc_nav(), $sc_tok(4, 'c'));
t_ok('enforce: a visitor that already holds a CAPTCHA-level token (tl c) is never sent to it again', $pe5['bytes'] === 0 && ($re5['tl'] ?? '') === 'c' && $sc_none($re5) && !isset($re5['cap']));
list($pe6, $re6) = $sc_run($cfgSE, $sc_nav(array('HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_MODE' => 'cors')), $sc_tok(3));
t_ok('enforce: an XHR / JSON request at esc 80 is not a page navigation: not sent to the CAPTCHA', $pe6['bytes'] === 0 && $sc_none($re6) && !isset($re6['cap']));
$cfgSB = $sc_cfg('scoreb', array('score' => 40, 'score_mode' => 'enforce'), array('enforce' => array('block' => true)));
list($pe7, $re7) = $sc_run($cfgSB, $sc_nav(), $sc_tok(3));
t_ok('enforce with the block active: esc 80 is still served the 403, no CAPTCHA (only an allow or a browser check becomes the CAPTCHA)',
	$pe7['code'] === 403 && $re7['act'] === '403' && $re7['sh'] === 0 && $sc_none($re7));
t_ok('enforce: the CAPTCHA-level token, the XHR and the 403 counted nothing (cpi 3: the three CAPTCHAs)', $sc_cpi() === 3);

// The effective score exactly as gv_effective_score: an ml verdict counts only with signals.ml on.
gv_redis_cmd($cx, array('FLUSHALL'));
gv_redis_cmd($cx, array('SET', gv_key('ml:' . $sc_dev(5)), '100', 'EX', '600'));
$cfgSM0 = $sc_cfg('scorem0', array('score' => 40, 'score_mode' => 'enforce'), array('signals' => array('ml' => false), 'ml_weight' => 0.4));
$cfgSM1 = $sc_cfg('scorem1', array('score' => 40, 'score_mode' => 'enforce'), array('signals' => array('ml' => true), 'ml_weight' => 0.4));
list($pm0, $rm0) = $sc_run($cfgSM0, $sc_nav(), $sc_tok(5));
list($pm1, $rm1) = $sc_run($cfgSM1, $sc_nav(), $sc_tok(5));
t_ok('an ml verdict of 100 with signals.ml off adds nothing (esc 0, allowed); with signals.ml on at weight 0.4 it is esc 40: the CAPTCHA',
	$rm0['ml'] === 100 && $rm0['esc'] === 0 && $pm0['bytes'] === 0 && $sc_none($rm0)
	&& $rm1['esc'] === 40 && ($rm1['cap'] ?? '') === 'show' && $sc_has($rm1, 'CAPT_SCORE')
	&& $rm1['esc'] === gv_effective_score(0, 0, 100, -1, array('signals' => array('ml' => true), 'ml_weight' => 0.4)));

// The budget: a client that keeps getting the score CAPTCHA reaches captcha.ip_budget and gets a 429 (CAPT_BUDGET).
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgSG = $sc_cfg('scoreg', array('score' => 40, 'score_mode' => 'enforce', 'ip_budget' => 3));
$sc_rep(1, 80);
$sc_codes = array();
for ($i = 0; $i < 5; $i++) { list($pg, $rg) = $sc_run($cfgSG, $sc_nav(), $sc_tok(1)); $sc_codes[] = $pg['code']; }
t_ok('budget 3: CAPTCHA, CAPTCHA, CAPTCHA, then 429 for every repeat (' . implode(',', $sc_codes) . ')', $sc_codes === array(503, 503, 503, 429, 429));
t_ok('...the 429 row carries CAPT_SCORE and CAPT_BUDGET (act 429, no CAPTCHA shown), and the budget stays at 3 (a client over it adds nothing)',
	$rg['act'] === '429' && $rg['sh'] === 0 && $sc_has($rg, 'CAPT_SCORE') && $sc_has($rg, 'CAPT_BUDGET') && !isset($rg['cap']) && $sc_cpi() === 3);

// The holdout (control group) is never enforced against: only marked.
gv_redis_cmd($cx, array('FLUSHALL'));
$sc_hn = 0;
for ($i = 100; $i < 5000; $i++) { if (gv_is_holdout($sc_dev($i), 'hs-salt', 5)) { $sc_hn = $i; break; } }
$cfgSH = $sc_cfg('scoreh', array('score' => 40, 'score_mode' => 'enforce'), array('holdout_pct' => 5, 'holdout_salt' => 'hs-salt'));
$sc_rep($sc_hn, 80);
list($ph, $rh) = $sc_run($cfgSH, $sc_nav(), $sc_tok($sc_hn));
t_ok('enforce, a device in the control group at esc 80: let through (hold 1) and only marked SH_CAPT_SCORE, nothing counted',
	$sc_hn > 0 && $ph['bytes'] === 0 && $rh['hold'] === 1 && $sc_has($rh, 'SH_CAPT_SCORE') && !$sc_has($rh, 'CAPT_SCORE') && !isset($rh['cap']) && $sc_cpi() === 0);

// Never: verified crawlers, STAFF, allow lists, a temporary Allow, exempt paths. The threshold is 10, so every request below scores
// above it; the control (a browser with the same headers) shows that it would otherwise get the CAPTCHA.
gv_redis_cmd($cx, array('FLUSHALL'));
$cfgSN = $sc_cfg('scoren', array('score' => 10, 'score_mode' => 'enforce'), array('exempt_paths' => array('/feed/'), 'limits' => array('bot' => 1)));
$sc_gb = array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x', 'REMOTE_ADDR' => '66.249.66.9');
gv_redis_cmd($cx, array('SET', gv_key('botok:66.249.66.9'), '1', 'EX', '600'));
list($pn1, $rn1) = $sc_run($cfgSN, $sc_gb);
t_ok('a verified crawler (botv ok) scoring ' . $rn1['sc'] . ': its pass (allow_bot), no CAPTCHA', $pn1['bytes'] === 0 && $rn1['act'] === 'allow_bot' && $rn1['botv'] === 'ok' && $sc_none($rn1));
// Over its rate budget with the rate limit and the browser check in test mode, the crawler reaches the decision and would be ALLOWED:
// exactly where the score CAPTCHA applies to anyone else.
$cfgSNr = $sc_cfg('scorenr', array('score' => 10, 'score_mode' => 'enforce'), array('limits' => array('bot' => 1), 'enforce' => array('ratelimit' => false, 'challenge' => false)));
list($pn2, $rn2) = $sc_run($cfgSNr, $sc_gb);
t_ok('...and the same crawler over its rate budget (limits.bot 1, rate limit and browser check in test mode) reaches the decision, scored ' . $rn2['esc'] . ', and is still not sent to the CAPTCHA',
	$pn2['bytes'] === 0 && $rn2['act'] === '429' && $rn2['sh'] === 1 && $rn2['botv'] === 'ok' && $rn2['bot'] === 'googlebot' && $rn2['esc'] >= 10 && $sc_none($rn2) && !isset($rn2['cap']));
list($pn3, $rn3) = $sc_run($cfgSN, array_merge($sc_gb, array('HTTP_USER_AGENT' => t_nav()['HTTP_USER_AGENT'], 'REMOTE_ADDR' => '203.0.113.81')));
t_ok('control: a browser with the same headers and score is sent to the CAPTCHA (CAPT_SCORE)', $pn3['code'] === 503 && $sc_has($rn3, 'CAPT_SCORE'));
// A crawler verified by its operator's range list (bot_ranges, 2026.12.10): without its list it lost the pass (BOT_RANGES_MISSING) and
// is judged like anyone, score CAPTCHA included; with its list, in range, it is a verified crawler and never sent to it.
$sc_rld = $T_DIR . '/score-botrange'; @mkdir($sc_rld);
putenv('GV_LISTS_DIR=' . $sc_rld);
$cfgSNg = $sc_cfg('scoreng', array('score' => 10, 'score_mode' => 'enforce'), array('known_bots' => array('googlebot', 'gptbot')));
$sc_gpt = array('HTTP_USER_AGENT' => $UA_GPT, 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'x', 'REMOTE_ADDR' => '132.196.86.7');
list($pr1, $rr1) = $sc_run($cfgSNg, $sc_gpt);
file_put_contents(gv_bot_range_file($GPT_URL), "#gv-botrange v1 v6=0\n132.196.86.0/24\n");
list($pr2, $rr2) = $sc_run($cfgSNg, $sc_gpt);
putenv('GV_LISTS_DIR');
t_ok('GPTBot without its range list (BOT_RANGES_MISSING, no pass) scoring ' . $rr1['esc'] . ': the CAPTCHA, like anyone (CAPT_SCORE)',
	$pr1['code'] === 503 && $rr1['bot'] === 'gptbot' && $sc_has($rr1, 'BOT_RANGES_MISSING') && $sc_has($rr1, 'CAPT_SCORE') && ($rr1['cap'] ?? '') === 'show');
t_ok('...with its list, in range: a verified crawler (allow_bot, botv ok), no CAPTCHA',
	$pr2['bytes'] === 0 && $rr2['act'] === 'allow_bot' && $rr2['botv'] === 'ok' && $sc_none($rr2));
$stKeyFile2 = $T_DIR . '/staff2.key.php';
$stKey2 = str_repeat('ef', 32);
file_put_contents($stKeyFile2, gv_staff_key_text($stKey2));
putenv('GV_STAFF_KEY=' . $stKeyFile2);
$sc_exp = time() + 3600;
list($pn4, $rn4) = $sc_run($cfgSN, $sc_bare(), array('_gvs' => '9|' . $sc_exp . '|' . gv_staff_sig('9', (string)$sc_exp, $stKey2)));
putenv('GV_STAFF_KEY');
t_ok('STAFF (a valid _gvs cookie): allow_override with only STAFF, no CAPTCHA', $pn4['bytes'] === 0 && $rn4['act'] === 'allow_override' && $rn4['rs'] === array('STAFF'));
$sc_ld = $T_DIR . '/score-lists'; @mkdir($sc_ld);
$sc_al = array(array_merge(gf_cidr4('198.51.100.0/24'), array(1)));
file_put_contents($sc_ld . '/allow.bin', gf_pack(3, $sc_al, array()));
putenv('GV_LISTS_DIR=' . $sc_ld);
list($pn5, $rn5) = $sc_run($cfgSN, $sc_bare());
putenv('GV_LISTS_DIR');
t_ok('an enforced IP allow list: allow_override with IPL_ALLOW, no CAPTCHA', $pn5['bytes'] === 0 && $rn5['act'] === 'allow_override' && $sc_has($rn5, 'IPL_ALLOW:list1') && $sc_none($rn5));
gv_redis_cmd($cx, array('SET', gv_key('allow:' . $sc_ip), '1', 'EX', '60'));
list($pn6, $rn6) = $sc_run($cfgSN, $sc_bare());
gv_redis_cmd($cx, array('DEL', gv_key('allow:' . $sc_ip)));
t_ok('a temporary Allow decision on the address: allow_override, no CAPTCHA', $pn6['bytes'] === 0 && $rn6['act'] === 'allow_override' && $rn6['ovr'] === 'allow' && $sc_none($rn6));
list($pn7, $rn7) = $sc_run($cfgSN, array_merge($sc_bare(), array('REQUEST_URI' => '/feed/rss')));
t_ok('an exempt path: exempt, no CAPTCHA', $pn7['bytes'] === 0 && $rn7['act'] === 'exempt' && $sc_none($rn7));
list($pn8, $rn8) = $sc_run($cfgSN, $sc_bare());
t_ok('...and the same request from that address once the Allow is gone gets the CAPTCHA (CAPT_SCORE)', $pn8['code'] === 503 && $sc_has($rn8, 'CAPT_SCORE'));

gv_redis_ctx(array('log_dir' => $T_DIR));
gv_redis_cmd($cx, array('FLUSHALL'));

echo "\nPASS $GV_PASS  FAIL $GV_FAIL  SKIP $GV_SKIP\n";
exit($GV_FAIL === 0 ? 0 : 1);
