<?php
// Test tooling for scripts/strong-browser-test.js (the strong CAPTCHA mode in a real browser).
//
//   php scripts/strong-browser-setup.php write WORK REDIS_PORT [POW_BITS] [MODE] [DIR]   write the test config and rules into WORK
//                                                  (MODE strong or classic; DIR rtl or ltr sets the pages' direction)
//   php scripts/strong-browser-setup.php solve NONCE                         the right taps of a shape puzzle
//
// The test knows the secret, so it can "read" a puzzle the way no visitor's browser can: from the nonce id.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
require $ROOT . '/guard/guard.php';
require $ROOT . '/guard/strong.php';
require $ROOT . '/guard/shapes.php';
require __DIR__ . '/lib-flowtest.php';

const SECRET = 'strong-browser-secret';

if (($argv[1] ?? '') === 'solve') {
	$p = gv_strong_nonce_parse($argv[2] ?? '');
	if ($p === false || $p[0] !== 's') { fwrite(STDERR, "not a shape puzzle nonce\n"); exit(1); }
	$l = gv_shapes_layout(SECRET, $p[2], (int)$p[5]);
	$out = array();
	foreach ($l['targets'] as $i) {
		$c = gv_shapes_center($l, $i);
		$out[] = array((int)round($c[0]), (int)round($c[1]));
	}
	echo json_encode($out) . "\n";
	exit(0);
}

if (($argv[1] ?? '') === 'write' && !empty($argv[2])) {
	$WORK = rtrim($argv[2], '/');
	@mkdir($WORK . '/logs', 0777, true);
	$c = array(
		'secret' => SECRET,
		'redis' => array('host' => '127.0.0.1', 'port' => (int)($argv[3] ?? 6408), 'timeout' => 0.5),
		'log_dir' => $WORK . '/logs',
		'holdout_pct' => 0,
		'capture_outcomes' => false,
		'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => false),
		'cdn_ranges' => array('127.0.0.1/32'),
		'challenge' => array('pow_bits' => 8, 'bind_ip' => true),
		'captcha' => array('mode' => ($argv[5] ?? '') === 'classic' ? 'classic' : 'strong', 'pow_bits' => (int)($argv[4] ?? 8), 'ip_budget' => 10000, 'group_solves' => 0),
	);
	if (in_array($argv[6] ?? '', array('rtl', 'ltr'), true)) { $c['strings'] = array('dir' => $argv[6], 'sc_dir' => $argv[6]); }
	file_put_contents($WORK . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn " . var_export($c, true) . ";\n");
	write_rules();
	exit(0);
}
fwrite(STDERR, "Usage: php scripts/strong-browser-setup.php write WORK REDIS_PORT [POW_BITS] [MODE] [DIR] | solve NONCE\n");
exit(2);
