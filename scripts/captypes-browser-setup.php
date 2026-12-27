<?php
// Test tooling for scripts/captypes-browser-test.js (several CAPTCHA types in a real browser).
//   php scripts/captypes-browser-setup.php write WORK REDIS_PORT [live]   config, keys and rules (live: the published test keys of Turnstile and Google)
//   php scripts/captypes-browser-setup.php solve NONCE                    the right taps of a shape puzzle served in place of a service
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
$ROOT = dirname(__DIR__);
foreach (array('guard', 'strong', 'shapes', 'captypes') as $f) { require $ROOT . '/guard/' . $f . '.php'; }
const SECRET = 'captypes-browser-secret';

if (($argv[1] ?? '') === 'solve') {
	$n = (string)($argv[2] ?? '');
	$x = gv_ct_fallback_parse($n);
	$secret = $x === null ? SECRET : gv_ct_fallback_secret(SECRET, gv_ct_codes()[$x[0]], $x[1]);
	$p = gv_strong_nonce_parse($x === null ? $n : $x[2]);
	$l = gv_shapes_layout($secret, $p[2], (int)$p[5]);
	echo json_encode(array_map(function ($i) use ($l) { $c = gv_shapes_center($l, $i); return array((int)round($c[0]), (int)round($c[1])); }, $l['targets'])) . "\n";
	exit(0);
}
if (($argv[1] ?? '') !== 'write' || empty($argv[2])) { fwrite(STDERR, "Usage: see the top of this file\n"); exit(2); }
$W = rtrim($argv[2], '/');
$live = ($argv[4] ?? '') === 'live';
@mkdir($W . '/logs', 0777, true);
@mkdir($W . '/standin', 0777, true);
$c = array('secret' => SECRET, 'redis' => array('host' => '127.0.0.1', 'port' => (int)$argv[3], 'timeout' => 0.5), 'log_dir' => $W . '/logs', 'holdout_pct' => 0, 'capture_outcomes' => false,
	'enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => false), 'cdn_ranges' => array('127.0.0.1/32'), 'challenge' => array('pow_bits' => 8, 'bind_ip' => true),
	'captcha' => array('mode' => 'strong', 'type' => 'shapes', 'pow_bits' => 12, 'ip_budget' => 10000, 'group_solves' => 0, 'on_turnstile' => true, 'on_recaptcha' => true, 'on_arcaptcha' => true, 'on_text' => true, 'on_classic' => true));
file_put_contents($W . '/config.php', "<?php\nif (!defined('GV_BOOT')) { http_response_code(404); exit; }\nreturn " . var_export($c, true) . ";\n");
$k = array();
foreach (array('arcaptcha', 'turnstile', 'recaptcha') as $t) { $k[$t] = array('site' => 'site-' . $t, 'secret' => 'secret-' . $t, 'hosts' => array('shop.test'), 'ok' => 1700000000); }
if ($live) {
	// The keys both services publish for testing: they answer for these host names whatever page they are on.
	$k['turnstile'] = array('site' => '1x00000000000000000000AA', 'secret' => '1x0000000000000000000000000000000AA', 'hosts' => array('example.com'), 'ok' => 1700000000);
	$k['recaptcha'] = array('site' => '6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI', 'secret' => '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe', 'hosts' => array('testkey.google.com'), 'ok' => 1700000000);
}
file_put_contents($W . '/keys.php', gv_ct_keys_text($k));
$rules = array();
foreach (array('/ts' => 'turnstile', '/gg' => 'recaptcha', '/arc' => 'arcaptcha', '/sh' => 'shapes', '/tx' => 'text', '/cl' => 'classic', '/later' => 'turnstile') as $path => $type) {
	$rules[] = array('id' => 'r' . str_replace('/', '-', $path), 'name' => $path, 'enabled' => true, 'mode' => 'enforce', 'action' => 'captcha', 'priority' => 10 + count($rules), 'skip_verified_bots' => true, 'ua' => null,
		'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array($path)), 'country' => null, 'asn' => null, 'expires_at' => 0, 'pow_bits' => 0, 'captcha_type' => $type, 'captcha_else' => $path === '/later' ? 'later' : 'puzzle',
		'note' => '', 'created_by' => '', 'created_at' => 0, 'updated_at' => 0);
}
file_put_contents($W . '/rules.json', json_encode(array('rules' => $rules)));
$read = gv_rules_read($W . '/rules.json');
if (count($read) !== count($rules)) { fwrite(STDERR, "the test rules were not accepted\n"); exit(2); }
file_put_contents($W . '/rules.cache.php', gv_rules_cache_source($read));
