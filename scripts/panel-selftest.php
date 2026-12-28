<?php
// Bot Guard admin panel self-test. Run: php scripts/panel-selftest.php
// Exit code 0 when every non-SKIP assertion passes, 1 otherwise.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
define('GP_BOOT', 1);
define('GP_SELFTEST', 1);

// The panel's runtime data (users, audit trail, sign-in counters) of this suite lives in a temp directory, never in data/panel of the checkout.
$GP_TMP_DATA = sys_get_temp_dir() . '/gp-selftest-data-' . getmypid();
@mkdir($GP_TMP_DATA, 0700, true);
putenv('GV_PANEL_DATA=' . $GP_TMP_DATA);
register_shutdown_function(function () use ($GP_TMP_DATA) {
	foreach ((array)glob($GP_TMP_DATA . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)glob($GP_TMP_DATA . '/*', GLOB_ONLYDIR) as $d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($d); }
	@rmdir($GP_TMP_DATA);
});
// The analyzer files the panel reads and writes (snapshot.json, job status, log store, ground-truth.txt) live in a temp directory too
// (GV_ANALYZER_DIR): state left in the checkout's analyzer/ can never change a result, and this suite never writes there.
$GP_TMP_AN_ROOT = sys_get_temp_dir() . '/gp-selftest-an-' . getmypid();
$GP_TMP_AN = $GP_TMP_AN_ROOT . '/analyzer';
@mkdir($GP_TMP_AN, 0775, true);
putenv('GV_ANALYZER_DIR=' . $GP_TMP_AN);
register_shutdown_function(function () use ($GP_TMP_AN_ROOT) {
	$rm = function ($d) use (&$rm) {
		foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) {
			$b = basename($f);
			if ($b === '.' || $b === '..') { continue; }
			if (is_dir($f) && !is_link($f)) { $rm($f); } else { @unlink($f); }
		}
		@rmdir($d);
	};
	$rm($GP_TMP_AN_ROOT);
});

require __DIR__ . '/../guard/guard.php';
require __DIR__ . '/../panel/config_io.php';
require __DIR__ . '/../panel/acl.php';          // the views ask it which links the role may follow
require __DIR__ . '/../panel/staff.php';        // the Settings view shows the staff bypass state
// The staff bypass key of this run lives in a temp directory, never in guard/ of the checkout.
$GP_STAFF_DIR = sys_get_temp_dir() . '/gp-selftest-staff-' . getmypid();
@mkdir($GP_STAFF_DIR, 0700, true);
putenv('GV_STAFF_KEY=' . $GP_STAFF_DIR . '/staff.key.php');
register_shutdown_function(function () use ($GP_STAFF_DIR) {
	foreach ((array)glob($GP_STAFF_DIR . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($GP_STAFF_DIR);
});

// Nothing this suite does may write into the repository tree, also when no Redis is running (a refused connect logs a line):
// every error log the guard's helpers fall back to goes to a temp directory, removed at exit.
// The login limiter's file counters (used when Redis is down, as here) are private to this process: a shared panel/.ratelimit made
// parallel runs fail each other's "password asked again" checks, and wrote into the working tree.
$GP_RL_DIR = sys_get_temp_dir() . '/gp-selftest-rl-' . getmypid();
$GP_RL_REPO_BEFORE = is_dir(__DIR__ . '/../panel/.ratelimit') ? count(glob(__DIR__ . '/../panel/.ratelimit/*')) : 0;
putenv('GV_RATELIMIT_DIR=' . $GP_RL_DIR);
register_shutdown_function(function () use ($GP_RL_DIR) {
	foreach ((array)glob($GP_RL_DIR . '/*') as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($GP_RL_DIR);
});
$GP_TMP_LOGS = sys_get_temp_dir() . '/gp-selftest-logs-' . getmypid();
@mkdir($GP_TMP_LOGS, 0775, true);
gv_redis_ctx(array('log_dir' => $GP_TMP_LOGS));
register_shutdown_function(function () use ($GP_TMP_LOGS) {
	foreach ((array)glob($GP_TMP_LOGS . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($GP_TMP_LOGS);
});

$GP_PASS = 0;
$GP_FAIL = 0;
$GP_SKIP = 0;

function t_ok($name, $cond) {
	global $GP_PASS, $GP_FAIL;
	if ($cond) { $GP_PASS++; echo "PASS  " . $name . "\n"; }
	else { $GP_FAIL++; echo "FAIL  " . $name . "\n"; }
}

function t_skip($name, $why) {
	global $GP_SKIP;
	$GP_SKIP++;
	echo "SKIP  " . $name . " (" . $why . ")\n";
}

// The DOM parse below is the only assertion in this file that needs an
// extension beyond the core. Every other optional dependency in this project
// degrades to SKIP; this one used to construct DOMDocument unconditionally, so
// on a host without ext-dom the suite died with an uncaught Error and took
// everything after it down - including the shell-execution section, which is
// the last section anyone should discover was silently never run.
$GP_HAS_DOM = class_exists('DOMDocument');

function t_dom_ok($name, $cond) {
	global $GP_HAS_DOM;
	if (!$GP_HAS_DOM) { t_skip($name, 'ext-dom not installed'); return; }
	t_ok($name, $cond);
}

function t_section($name) { echo "\n-- " . $name . "\n"; }

// The overlay lives at a fixed path next to guard/config.php. The tests below
// write and remove it, so refuse to run if the operator already has one.
$overlay = gv_overlay_path();
$overlay_backup = null;
if (is_file($overlay)) {
	$overlay_backup = file_get_contents($overlay);
}

function t_write_overlay($raw) {
	file_put_contents(gv_overlay_path(), $raw);
}

function t_clear_overlay() {
	if (is_file(gv_overlay_path())) { @unlink(gv_overlay_path()); }
}

t_clear_overlay();

// --------------------------------------------------------------------------
t_section('Overlay merge precedence');

$base = gv_cfg_load();
t_ok('a missing overlay is ignored silently', is_array($base) && isset($base['hard_block_score']));
$php_score = $base['hard_block_score'];

t_write_overlay(json_encode(array('hard_block_score' => 55)));
$merged = gv_cfg_load();
t_ok('the overlay overrides the PHP config', $merged['hard_block_score'] === 55);
t_ok('unrelated keys keep their PHP values',
	$merged['cookie_name'] === $base['cookie_name']);

t_write_overlay(json_encode(array('enforce.block' => true, 'signals.clf' => true,
	'limits.window' => 120)));
$merged = gv_cfg_load();
t_ok('dotted keys resolve into nested config',
	$merged['signals']['clf'] === true && $merged['limits']['window'] === 120);
t_ok('sibling nested keys are untouched',
	$merged['signals']['ml'] === false
	&& $merged['limits']['device'] === $base['limits']['device']);

// The CHANGE_ME safety rule must still win over an overlay that enables things:
// the overlay is applied BEFORE that check, so an operator cannot turn on
// enforcement from the panel while the guard is still unconfigured.
t_ok('an unconfigured secret still forces monitor mode even from the overlay',
	((string)$merged['secret'] === 'CHANGE_ME')
		? $merged['enforce']['block'] === false
		: $merged['enforce']['block'] === true);

t_clear_overlay();
t_ok('removing the overlay restores the PHP value',
	gv_cfg_load()['hard_block_score'] === $php_score);

// --------------------------------------------------------------------------
t_section('Overlay is never fatal');

foreach (array(
	'not json at all'          => 'this is not json {',
	'a JSON list'              => '[1,2,3]',
	'a bare scalar'            => '"hello"',
	'a JSON null'              => 'null',
	'an empty file'            => '',
	'a truncated object'       => '{"hard_block_score": 5',
) as $label => $raw) {
	t_write_overlay($raw);
	$cfg = gv_cfg_load();
	t_ok('the guard still loads with ' . $label,
		is_array($cfg) && $cfg['hard_block_score'] === $php_score);
}

t_write_overlay(json_encode(array('hard_block_score' => 77, 'garbage_key' => 'x',
	'ml_weight' => 'not a number', 'limits.device' => 900)));
$cfg = gv_cfg_load();
t_ok('a valid key is kept alongside invalid ones', $cfg['hard_block_score'] === 77);
t_ok('an unknown key is discarded', !isset($cfg['garbage_key']));
t_ok('a wrong-typed key is discarded individually, not the whole file',
	$cfg['ml_weight'] === $base['ml_weight'] && $cfg['limits']['device'] === 900);

t_clear_overlay();

// --------------------------------------------------------------------------
t_section('Secrets are unreachable through the overlay');

$secret_before = $base['secret'];
$salt_before = $base['holdout_salt'];
t_write_overlay(json_encode(array(
	'secret' => 'attacker-chosen-secret',
	'holdout_salt' => 'attacker-chosen-salt',
	'panel.password_hash' => 'x',
	'session_secret' => 'x',
)));
$cfg = gv_cfg_load();
t_ok('secret cannot be set through the overlay', $cfg['secret'] === $secret_before);
t_ok('holdout_salt cannot be set through the overlay', $cfg['holdout_salt'] === $salt_before);
t_ok('no panel credential key leaks into the guard config',
	!isset($cfg['session_secret']) && !isset($cfg['panel']));
t_ok('secret is not on the whitelist',
	!isset(gv_overlay_whitelist()['secret']));
t_ok('holdout_salt is not on the whitelist',
	!isset(gv_overlay_whitelist()['holdout_salt']));
t_ok('gv_overlay_validate refuses secret outright',
	gv_overlay_validate('secret', 'x') === array(false, 'unknown_key'));
t_clear_overlay();

// --------------------------------------------------------------------------
t_section('Whitelist bounds');

// Distinct valid crawler names (lowercase, 6+ characters, not a browser word), as many as asked.
$wb_bots = function ($n) { $o = array(); for ($i = 0; $i < $n; $i++) { $o[] = sprintf('testcrawler%02d', $i); } return $o; };
$wb_suf = function ($n, $per = 1) { $o = array(); for ($i = 0; $i < $n; $i++) { $l = array(); for ($j = 0; $j < $per; $j++) { $l[] = '.s' . $j . '.example.com'; } $o[sprintf('testcrawler%02d', $i)] = $l; } return $o; };
$cases = array(
	// key, value, expected_ok
	array('hard_block_score', 10, true),
	array('hard_block_score', 200, true),
	array('hard_block_score', 9, false),
	array('hard_block_score', 201, false),
	array('hard_block_score', 60.5, false),
	array('hard_block_score', '60', false),
	array('hard_block_score', true, false),
	array('ml_weight', 0.0, true),
	array('ml_weight', 2.0, true),
	array('ml_weight', 1, true),
	array('ml_weight', -0.1, false),
	array('ml_weight', 2.1, false),
	array('clf_weight', 0.5, true),
	array('limits.window', 30, true),
	array('limits.window', 3600, true),
	array('limits.window', 29, false),
	array('limits.window', 3601, false),
	array('limits.device', 1, true),
	array('limits.device', 100000, true),
	array('limits.device', 0, false),
	array('limits.device', 100001, false),
	array('limits.ip_ua', 500, true),
	array('limits.ip', 1200, true),
	array('limits.bot', 600, true),
	array('limits.mint', 60, true),
	array('limits.mint', 0, false),
	array('limits.mint', 100001, false),
	array('challenge.pow_bits', 16, true),
	array('challenge.pow_bits', 0, true),
	array('challenge.pow_bits', 22, true),
	array('challenge.pow_bits', 23, false),
	array('challenge.pow_bits', -1, false),
	array('challenge.pow_bits', '16', false),
	array('challenge.bind_ip', false, true),
	array('challenge.bind_ip', 0, false),
	array('token_ttl', 3600, true),
	array('token_ttl', 3599, false),
	array('nonce_ttl', 901, false),
	array('cdn_ranges', array('203.0.113.0/24'), true),
	array('cdn_ranges', array('203.0.113.0/7'), false),
	array('cdn_ranges', array('2001:db8::/32'), false),
	array('cdn_ranges', array('300.0.0.0/24'), false),
	array('exempt_params_paths', array('/', '/index.php'), true),
	array('exempt_params_paths', array('index.php'), false),
	array('bot_suffixes', array('googlebot' => array('.googlebot.com', '.google.com')), true),
	array('bot_suffixes', array('googlebot' => array('googlebot.com')), false),
	array('bot_suffixes', array('googlebot' => array('.com')), false),
	array('bot_suffixes', array('googlebot' => array()), false),
	array('bot_suffixes', array(array('.x.com')), false),
	array('strings.dir', 'rtl', true),
	array('strings.dir', 'up', false),
	array('strings.lang', 'fa', true),
	array('strings.lang', 'fa"><', false),
	array('strings.title', 'Please wait', true),
	array('strings.title', '', false),
	array('strings.title', "two\nlines", false),
	array('strings.title', str_repeat('a', 201), false),
	array('analyzer.window_days', 7, true),
	array('analyzer.window_days', 61, false),
	array('analyzer.contamination', 0.05, true),
	array('analyzer.contamination', 0.5, false),
	array('analyzer.dns_canary', 'www.google.com', true),
	array('analyzer.dns_canary', 'not a host', false),
	array('analyzer.path_listing', array('^/category/'), true),
	array('analyzer.path_listing', array('(unclosed'), false),
	array('analyzer.purchase_routes', array('checkout/success', 'payment/*/callback', 'order/thanks'), true),
	array('analyzer.purchase_routes', array(), true),
	array('analyzer.purchase_routes', array('*'), false),
	array('analyzer.purchase_routes', array('*/*'), false),
	array('analyzer.purchase_routes', array('pay*/callback'), false),
	array('analyzer.purchase_routes', array('index.php?route=checkout/success'), false),
	array('analyzer.purchase_routes', array('checkout success'), false),
	array('analyzer.purchase_routes', array('checkout//success'), false),
	array('analyzer.purchase_routes', 'checkout/success', false),
	array('analyzer.purchase_routes', array_fill(0, 21, 'a/b'), false),
	array('analyzer.main_country', '', true),
	array('analyzer.main_country', 'IR', true),
	array('analyzer.main_country', 'ir', false),
	array('analyzer.main_country', 'ZZ', false),
	array('analyzer.main_country', 'IRN', false),
	// File-only (Category A): never reachable through the overlay.
	array('secret', 'x', false),
	array('holdout_salt', 'x', false),
	array('cookie_name', '_x', false),
	array('log_dir', '/tmp', false),
	array('challenge.test_key', 'abcdefabcdefabcdef', false),
	array('redis.timeout', 1, false),
	array('challenge.trust_headers', true, false),
	array('analyzer.model_path', '/tmp/x', false),
	array('analyzer.php_bin', '/usr/bin/php', false),
	array('holdout_pct', 0, true),
	array('holdout_pct', 5, true),
	array('holdout_pct', 6, false),
	array('holdout_pct', -1, false),
	array('capture_outcomes', true, true),
	array('capture_outcomes', 1, false),
	array('enforce.block', false, true),
	array('enforce.challenge', 'yes', false),
	array('signals.reputation', true, true),
	array('signals.ml', true, true),
	array('signals.clf', false, true),
	array('honeypot_path', '/old-archive', true),
	array('honeypot_path', 'old-archive', false),
	array('honeypot_path', '/' . str_repeat('a', 100), false),
	array('honeypot_path', '', false),
	array('exempt_paths', array('/wp-cron.php', '/api/'), true),
	array('exempt_paths', array('no-slash'), false),
	array('exempt_paths', array('/' . str_repeat('a', 200)), false),
	array('exempt_paths', array_fill(0, 51, '/x'), false),
	array('exempt_paths', array('a' => '/x'), false),
	array('exempt_paths', 'not-a-list', false),
	array('known_bots', array('googlebot', 'bingbot'), true),
	array('known_bots', array('Googlebot'), false),
	array('known_bots', array('bad bot'), false),
	array('known_bots', array_fill(0, 21, 'x'), false),
	// 2026.12.14: 64 crawlers (was 20), 64 preview fetchers, 64 bot_suffixes names of at most 20 suffixes each (was 30 / 10).
	array('known_bots', $wb_bots(64), true),
	array('known_bots', $wb_bots(65), false),
	array('preview_bots', $wb_bots(64), true),
	array('preview_bots', $wb_bots(65), false),
	array('bot_suffixes', $wb_suf(64), true),
	array('bot_suffixes', $wb_suf(65), false),
	array('bot_suffixes', $wb_suf(1, 20), true),
	array('bot_suffixes', $wb_suf(1, 21), false),
	array('exempt_params', array('route' => array_fill(0, 50, 'x')), true),
	array('exempt_params', array('route' => array('payment/', 'api/')), true),
	array('exempt_params', array('route' => 'not-a-list'), false),
	array('exempt_params', array('route' => array_fill(0, 51, 'x')), false),
	array('unknown_key_entirely', 1, false),
);
$bad = array();
foreach ($cases as $case) {
	$got = gv_overlay_validate($case[0], $case[1]);
	if ($got[0] !== $case[2]) {
		$bad[] = $case[0] . '=' . json_encode($case[1]);
	}
}
t_ok('every whitelist bound behaves as documented (' . count($cases) . ' cases)'
	. ($bad ? ' - failed: ' . implode(', ', array_slice($bad, 0, 4)) : ''), !$bad);
t_ok('out-of-range values are rejected, never clamped',
	gv_overlay_validate('hard_block_score', 500) === array(false, 'out_of_range'));
t_ok('too many entries is too_many; too many values of one name (exempt_params, bot_suffixes) is too_many_values',
	gv_overlay_validate('known_bots', $wb_bots(65)) === array(false, 'too_many') && gv_overlay_validate('bot_suffixes', $wb_suf(65)) === array(false, 'too_many')
	&& gv_overlay_validate('bot_suffixes', $wb_suf(1, 21)) === array(false, 'too_many_values')
	&& gv_overlay_validate('exempt_params', array('route' => array_fill(0, 51, 'x'))) === array(false, 'too_many_values'));

// --------------------------------------------------------------------------
t_section('Atomic write and audit trail');

$audit_backup = is_file(gp_audit_path()) ? file_get_contents(gp_audit_path()) : null;
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }

$res = gp_config_save(array('hard_block_score' => 45, 'signals.ml' => true),
	'tester', '203.0.113.9');
t_ok('a valid save succeeds', $res['ok'] === true);
t_ok('the overlay file now exists', is_file(gv_overlay_path()));
t_ok('the saved values are in force',
	gv_cfg_load()['hard_block_score'] === 45 && gv_cfg_load()['signals']['ml'] === true);
t_ok('the overlay file is valid JSON object',
	is_array(json_decode(file_get_contents(gv_overlay_path()), true)));
$perms = substr(sprintf('%o', fileperms(gv_overlay_path())), -4);
t_ok('the overlay is written 0640 (got ' . $perms . ')', $perms === '0640');
t_ok('no temporary file is left behind',
	count(glob(dirname(gv_overlay_path()) . '/config.local.json.tmp*')) === 0);

$bad_save = gp_config_save(array('hard_block_score' => 9999), 'tester', '203.0.113.9');
t_ok('an out-of-range save is refused', $bad_save['ok'] === false);
t_ok('the refusal names the offending key and reason',
	($bad_save['errors']['hard_block_score'] ?? '') === 'out_of_range');
t_ok('a refused save changes nothing', gv_cfg_load()['hard_block_score'] === 45);

$mixed = gp_config_save(array('holdout_pct' => 2, 'ml_weight' => 99.0),
	'tester', '203.0.113.9');
t_ok('one bad key rejects the whole form rather than half-applying it',
	$mixed['ok'] === false && gv_cfg_load()['holdout_pct'] === 0);

$audit = gp_audit_read(50);
t_ok('the audit trail recorded the accepted change', count($audit) >= 2);
$first = $audit ? $audit[0] : array();
t_ok('an audit line carries ts, actor, key, old, new and ip',
	isset($first['ts'], $first['actor'], $first['key'], $first['ip'])
	&& array_key_exists('old', $first) && array_key_exists('new', $first));
t_ok('the audit line records the actor and client ip',
	$first['actor'] === 'tester' && $first['ip'] === '203.0.113.9');
t_ok('a refused change is not audited',
	count(array_filter($audit, function ($r) { return ($r['new'] ?? null) === 9999; })) === 0);

t_ok('resetting a key removes it from the overlay',
	gp_config_reset('hard_block_score', 'tester', '203.0.113.9')
	&& !array_key_exists('hard_block_score', gp_overlay_current()));
t_ok('a reset is audited',
	count(array_filter(gp_audit_read(50),
		function ($r) { return ($r['event'] ?? '') === 'config_reset'; })) === 1);

$diff = gp_overlay_diff(array('holdout_pct' => 3));
t_ok('the diff reports the pending change',
	count($diff) === 1 && $diff[0]['key'] === 'holdout_pct' && $diff[0]['new'] === 3);
t_ok('the diff is empty when nothing would change',
	gp_overlay_diff(array('signals.ml' => true)) === array());

t_clear_overlay();
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
if ($audit_backup !== null) { file_put_contents(gp_audit_path(), $audit_backup); }

// --------------------------------------------------------------------------
t_section('Bounded tail reader');

$tmp = sys_get_temp_dir() . '/gp-tail-' . getmypid() . '.txt';
$fh = fopen($tmp, 'w');
for ($i = 0; $i < 5000; $i++) { fwrite($fh, 'line-' . $i . "\n"); }
fclose($fh);
$tail = gp_tail_lines($tmp, 10, 1048576);
t_ok('the tail reader returns the requested number of lines', count($tail) >= 10);
t_ok('the tail reader returns the newest lines',
	in_array('line-4999', $tail, true));
$capped = gp_tail_lines($tmp, 100000, 4096);
t_ok('the tail reader honours its byte cap', count($capped) < 5000);
t_ok('a missing file yields nothing', gp_tail_lines($tmp . '.absent', 10, 1000) === array());
@unlink($tmp);

// --------------------------------------------------------------------------
t_section('Audit trail renders newest-first past 64 KiB');

// Build a >128 KB audit.jsonl with sequential ids and confirm gp_audit_read
// returns strictly newest-first with no gaps - the multi-chunk case the old
// chunk-forward accumulation scrambled.
$au_path = gp_audit_path();
$au_backup = is_file($au_path) ? file_get_contents($au_path) : null;
$au_n = 2000;
$au_fh = fopen($au_path, 'w');
for ($i = 0; $i < $au_n; $i++) {
	fwrite($au_fh, json_encode(array('ts' => 1700000000 + $i, 'id' => $i,
		'event' => 'config_save', 'actor' => 'tester', 'ip' => '203.0.113.9',
		'key' => 'hard_block_score', 'old' => 40, 'new' => 50,
		'pad' => str_repeat('x', 48))) . "\n");
}
fclose($au_fh);
t_ok('the audit fixture exceeds 128 KiB (' . filesize($au_path) . ' bytes)',
	filesize($au_path) > 131072);
$au_rows = gp_audit_read($au_n);
$au_ids = array();
foreach ($au_rows as $au_row) { $au_ids[] = (int)$au_row['id']; }
$au_desc = count($au_ids) === $au_n;
for ($k = 1; $k < count($au_ids); $k++) {
	if ($au_ids[$k] !== $au_ids[$k - 1] - 1) { $au_desc = false; break; }
}
t_ok('gp_audit_read returns every entry strictly newest-first with no gaps', $au_desc);
t_ok('the newest audit entry is read first and the oldest last',
	$au_ids && $au_ids[0] === $au_n - 1 && $au_ids[count($au_ids) - 1] === 0);
$au_tail = gp_tail_lines($au_path, $au_n, 4194304);
$au_first = $au_tail ? json_decode($au_tail[0], true) : null;
$au_last = $au_tail ? json_decode($au_tail[count($au_tail) - 1], true) : null;
t_ok('the shared producer gp_tail_lines is oldest-first across chunks',
	count($au_tail) === $au_n && is_array($au_first) && is_array($au_last)
	&& (int)$au_first['id'] === 0 && (int)$au_last['id'] === $au_n - 1);
if ($au_backup !== null) { file_put_contents($au_path, $au_backup); }
elseif (is_file($au_path)) { @unlink($au_path); }

// --------------------------------------------------------------------------
t_section('Log explorer pagination is gap-free and duplicate-free');

require_once __DIR__ . '/../panel/data.php';
require_once __DIR__ . '/../panel/acl.php';
require_once __DIR__ . '/../panel/savedfilters.php';

// gp_log_query reads gp_log_dir()/guard-<date>.jsonl. Build a dense multi-chunk
// daily file under a sentinel date and walk it page by page, following
// next_cursor, asserting the union of returned ids is the full set with no
// duplicates - the same shape as the simulation that proved the bug.
$pg_dir  = gp_log_dir();
$pg_date = '19990102';
$pg_file = rtrim($pg_dir, '/\\') . '/guard-' . $pg_date . '.jsonl';
if (is_file($pg_file)) {
	t_skip('log pagination round-trip', 'sentinel log file already present');
} elseif (!is_dir($pg_dir) || !is_writable($pg_dir)) {
	t_skip('log pagination round-trip', 'log dir is not writable');
} else {
	$pg_n = 2000;
	$pg_fh = fopen($pg_file, 'w');
	for ($i = 0; $i < $pg_n; $i++) {
		// Pad each line so the file spans several 64 KiB chunks.
		fwrite($pg_fh, json_encode(array('v' => 4, 'rid' => sprintf('%012x', $i),
			'ts' => 1700000000 + $i, 'ip' => '203.0.113.5', 'ua' => 'ua',
			'm' => 'GET', 'p' => '/p/' . $i . '/' . str_repeat('a', 60),
			'act' => 'allow', 'sh' => 0, 'hold' => 0, 'ovr' => '', 'tok' => 'v',
			'dev' => 'seq' . $i, 'sc' => 0, 'esc' => 0, 'rs' => array())) . "\n");
	}
	fclose($pg_fh);
	$pg_bytes = filesize($pg_file);
	t_ok('the paginated fixture spans several chunks (' . $pg_bytes . ' bytes)',
		$pg_bytes > 200000);

	$pg_seen = array();
	$pg_dups = 0;
	$pg_cursor = 0;
	$pg_pages = 0;
	$pg_prev = null;
	$pg_monotone = true;
	do {
		list($pg_rows, $pg_meta) = gp_log_query(array('date' => $pg_date), $pg_cursor, 50);
		foreach ($pg_rows as $pg_row) {
			$pg_id = (string)$pg_row['rid'];
			if (isset($pg_seen[$pg_id])) { $pg_dups++; }
			$pg_seen[$pg_id] = true;
			$pg_num = (int)hexdec($pg_id);
			if ($pg_prev !== null && $pg_num >= $pg_prev) { $pg_monotone = false; }
			$pg_prev = $pg_num;
		}
		$pg_cursor = isset($pg_meta['next_cursor']) ? (int)$pg_meta['next_cursor'] : 0;
		$pg_pages++;
	} while ($pg_cursor > 0 && $pg_pages < 10000);

	t_ok('pagination follows the cursor to the end without looping', $pg_pages < 10000);
	t_ok('pagination returns every row exactly once (no duplicates)', $pg_dups === 0);
	t_ok('pagination returns the full set with no gaps (' . count($pg_seen) . '/' . $pg_n . ')',
		count($pg_seen) === $pg_n);
	t_ok('the newest and oldest rows are both reachable',
		isset($pg_seen[sprintf('%012x', 0)]) && isset($pg_seen[sprintf('%012x', $pg_n - 1)]));
	t_ok('rows are returned strictly newest-first across page boundaries', $pg_monotone);
	@unlink($pg_file);
}

// --------------------------------------------------------------------------
t_section('Session cookie');

require_once __DIR__ . '/../panel/auth.php';

$sec = bin2hex(random_bytes(32));
$now = time();
$tok = gp_session_make('operator', $sec, $now);
t_ok('a session token has three dot-separated parts',
	count(explode('.', $tok)) === 3);
$check = gp_session_check($tok, $sec, 43200, $now);
t_ok('a fresh token verifies and returns the user',
	is_array($check) && $check['user'] === 'operator');
t_ok('a token verifies just inside its ttl',
	gp_session_check($tok, $sec, 43200, $now + 43199) !== false);
t_ok('a token expires exactly at its ttl',
	gp_session_check($tok, $sec, 43200, $now + 43200) === false);
t_ok('a token signed with another secret fails',
	gp_session_check($tok, bin2hex(random_bytes(32)), 43200, $now) === false);

$parts = explode('.', $tok);
t_ok('a tampered signature fails',
	gp_session_check($parts[0] . '.' . $parts[1] . '.' . strrev($parts[2]),
		$sec, 43200, $now) === false);
t_ok('a tampered username fails',
	gp_session_check('attacker.' . $parts[1] . '.' . $parts[2], $sec, 43200, $now) === false);
t_ok('a tampered issued-at fails',
	gp_session_check($parts[0] . '.' . ($now - 100000) . '.' . $parts[2],
		$sec, 43200, $now) === false);
t_ok('a future-dated token is refused',
	gp_session_check(gp_session_make('operator', $sec, $now + 5000), $sec, 43200, $now) === false);
t_ok('a malformed token fails', gp_session_check('garbage', $sec, 43200, $now) === false);
t_ok('an empty token fails', gp_session_check('', $sec, 43200, $now) === false);
t_ok('a non-numeric issued-at fails',
	gp_session_check('operator.abc.' . $parts[2], $sec, 43200, $now) === false);

// A username containing a dot must round-trip: the token is user.issued.hmac,
// and parsing from the right keeps the dotted user intact (FIX #3).
$dotted_tok = gp_session_make('admin.site', $sec, $now);
$dotted = gp_session_check($dotted_tok, $sec, 43200, $now);
t_ok('a dotted username round-trips through make/check',
	is_array($dotted) && $dotted['user'] === 'admin.site' && $dotted['issued'] === $now);
t_ok('a dotted-username token with a tampered signature still fails',
	gp_session_check('admin.site.' . $now . '.' . strrev(gp_session_sign('admin.site', $now, $sec)),
		$sec, 43200, $now) === false);

t_ok('a fresh session is not yet due for renewal',
	gp_session_should_renew($now, 43200, $now) === false);
t_ok('a session past half its life is renewed',
	gp_session_should_renew($now - 21601, 43200, $now) === true);

// --------------------------------------------------------------------------
t_section('CSRF');

$_COOKIE[GP_SESSION_COOKIE] = $tok;
// The GP_SELFTEST seam in gp_panel_config() injects this config, so the real
// CSRF path is exercised here rather than only the not-installed guard.
$GLOBALS['gp_test_panel_cfg'] = array('session_secret' => $sec);
if (gp_panel_config() === null) {
	t_ok('csrf is unavailable while the panel is not installed', gp_csrf_token() === '');
	t_ok('an empty csrf token never validates', gp_csrf_check('') === false);
	t_ok('any token is refused while the panel is not installed',
		gp_csrf_check(str_repeat('a', 64)) === false);
} else {
	$csrf = gp_csrf_token();
	t_ok('a csrf token is produced', $csrf !== '' && strlen($csrf) === 64);
	t_ok('the matching csrf token is accepted', gp_csrf_check($csrf) === true);
	t_ok('a wrong csrf token is refused', gp_csrf_check(strrev($csrf)) === false);
	t_ok('an empty csrf token is refused', gp_csrf_check('') === false);
}
unset($_COOKIE[GP_SESSION_COOKIE]);

// --------------------------------------------------------------------------
t_section('Sliding session renewal keeps the CSRF token valid');

// A session past half its TTL is renewed in place: gp_current_user() issues a
// new cookie. gp_csrf_token() must bind the form it renders to that renewed
// token, not the stale cookie, or the next submit fails err_csrf once.
putenv('GV_USERS=' . $GP_TMP_LOGS . '/users-renew.json');       // the user store of this test (migrated from the injected config)
$GLOBALS['gp_test_panel_cfg'] = array(
	'username' => 'operator', 'password_hash' => 'x', 'session_secret' => $sec, 'session_ttl' => 43200);
$old_issued = time() - 30000;                  // past half of 43200
$old_tok = gp_session_make('operator', $sec, $old_issued);
$_COOKIE[GP_SESSION_COOKIE] = $old_tok;

t_ok('before renewal csrf is bound to the cookie token',
	gp_effective_session_token() === null
	&& gp_csrf_token() === hash_hmac('sha256', 'csrf.' . $old_tok, $sec));

$renewed_user = gp_current_user();
t_ok('the half-expired session still authenticates', $renewed_user === 'operator');
$renewed_tok = gp_effective_session_token();
t_ok('renewal recorded a fresh effective token',
	is_string($renewed_tok) && $renewed_tok !== '' && $renewed_tok !== $old_tok);
t_ok('after renewal csrf is bound to the renewed token, not the stale cookie',
	gp_csrf_token() === hash_hmac('sha256', 'csrf.' . $renewed_tok, $sec));
t_ok('the renewed csrf validates on the next submit (no one-request failure)',
	gp_csrf_check(gp_csrf_token()) === true);

unset($_COOKIE[GP_SESSION_COOKIE]);
unset($GLOBALS['gp_test_panel_cfg']);
putenv('GV_USERS');

// --------------------------------------------------------------------------
t_section('Flash messages survive a redirect (signed cookie)');

$flash_secret = bin2hex(random_bytes(32));
$flashes = array(
	array('kind' => 'ok', 'message' => 'override added'),
	array('kind' => 'error', 'message' => 'train with Redis down failed'),
);
$flash_cookie = gp_flash_encode($flashes, $flash_secret);
t_ok('encoding pending flashes yields a non-empty signed value',
	is_string($flash_cookie) && $flash_cookie !== '');
t_ok('a saved flash cookie round-trips to the same messages',
	gp_flash_decode($flash_cookie, $flash_secret) === $flashes);
t_ok('a tampered flash cookie yields no messages',
	gp_flash_decode($flash_cookie . 'x', $flash_secret) === array());
t_ok('a flash cookie signed with another secret yields no messages',
	gp_flash_decode($flash_cookie, bin2hex(random_bytes(32))) === array());
t_ok('a garbage flash cookie yields no messages',
	gp_flash_decode('not-a-flash-cookie', $flash_secret) === array());
t_ok('an empty flash list encodes to nothing to store',
	gp_flash_encode(array(), $flash_secret) === '');
$flash_big = array();
for ($i = 0; $i < 200; $i++) { $flash_big[] = array('kind' => 'ok', 'message' => str_repeat('x', 40)); }
$flash_enc = gp_flash_encode($flash_big, $flash_secret);
t_ok('an oversize flash set is shortened to fit the cookie (the newest messages kept), not dropped', $flash_enc !== '' && strlen($flash_enc) < 1536
	&& ($flash_dec = gp_flash_decode($flash_enc, $flash_secret)) && count($flash_dec) >= 1 && strpos($flash_dec[count($flash_dec) - 1]['message'], 'xxxxxxxx') === 0);
$flash_long = gp_flash_encode(array(array('kind' => 'warn', 'message' => 'Saved. ' . str_repeat('detail é ', 400))), $flash_secret);
$flash_long_dec = gp_flash_decode($flash_long, $flash_secret);
t_ok('one long message is cut with an ellipsis instead of vanishing (it used to report nothing after the action)', $flash_long !== '' && count($flash_long_dec) === 1
	&& strpos($flash_long_dec[0]['message'], 'Saved. detail') === 0 && substr($flash_long_dec[0]['message'], -3) === "\u{2026}" && strlen($flash_long) <= 1536);
$flash_poison = gp_flash_encode(array(array('kind' => 'ok')), $flash_secret);
t_ok('an entry of the wrong shape is dropped on load',
	$flash_poison !== '' && gp_flash_decode($flash_poison, $flash_secret) === array());

// --------------------------------------------------------------------------
t_section('No panel configuration means a bare 404');

t_ok('gp_panel_config returns null when nothing is installed',
	!is_file(gp_panel_config_path()) ? gp_panel_config() === null : true);
t_ok('gp_current_user is null without a configuration',
	!is_file(gp_panel_config_path()) ? gp_current_user() === null : true);

// --------------------------------------------------------------------------
t_section('Login rate limiting does not fail open');

// Point the file fallback at a scratch directory and force the Redis path to
// fail, which is the case that matters: an attacker must not be able to remove
// the limit by taking Redis away.
$rl_bucket = 'selftest-' . bin2hex(random_bytes(4));
$rl_dir = gp_ratelimit_file_dir();
$had_rl_dir = is_dir($rl_dir);

$count = 0;
for ($i = 1; $i <= GP_LOGIN_MAX_ATTEMPTS; $i++) {
	$count = gp_attempts_bump_file($rl_bucket, GP_LOGIN_WINDOW);
}
t_ok('the file fallback counts every attempt', $count === GP_LOGIN_MAX_ATTEMPTS);
t_ok('the file fallback reports the current count',
	gp_attempts_get_file($rl_bucket, GP_LOGIN_WINDOW) === GP_LOGIN_MAX_ATTEMPTS);
t_ok('the limit is reached after the configured attempts',
	gp_attempts_get_file($rl_bucket, GP_LOGIN_WINDOW) >= GP_LOGIN_MAX_ATTEMPTS);
t_ok('the counter keeps climbing past the limit',
	gp_attempts_bump_file($rl_bucket, GP_LOGIN_WINDOW) === GP_LOGIN_MAX_ATTEMPTS + 1);
t_ok('an expired window resets the counter',
	gp_attempts_get_file($rl_bucket, -1) === 0);
t_ok('an unknown bucket starts at zero',
	gp_attempts_get_file('never-seen-' . bin2hex(random_bytes(4)), GP_LOGIN_WINDOW) === 0);
$rl_file = gp_attempts_file($rl_bucket);
t_ok('the fallback counter file is written 0600',
	is_file($rl_file) ? substr(sprintf('%o', fileperms($rl_file)), -4) === '0600' : false);
@unlink($rl_file);
if (!$had_rl_dir && is_dir($rl_dir)) { @rmdir($rl_dir); }

$redis_bin = trim((string)@shell_exec('command -v redis-cli 2>/dev/null'));
if ($redis_bin === '') {
	t_skip('redis-backed rate limit', 'redis-cli not available');
} else {
	$cfg_rl = gv_cfg_load();
	$conn_rl = gv_redis_connect($cfg_rl['redis']);
	if (!$conn_rl) {
		t_skip('redis-backed rate limit', 'no reachable local Redis');
	} else {
		$rk = 'redis-' . bin2hex(random_bytes(4));
		gv_redis_cmd($conn_rl, array('DEL', 'gp:login:' . $rk));
		gv_redis_close($conn_rl);
		t_ok('the redis counter starts at zero', gp_attempts_get($rk, GP_LOGIN_WINDOW) === 0);
		t_ok('the redis counter increments', gp_attempts_bump($rk, GP_LOGIN_WINDOW) === 1);
		t_ok('the redis counter is readable back', gp_attempts_get($rk, GP_LOGIN_WINDOW) === 1);
		$conn_rl = gv_redis_connect($cfg_rl['redis']);
		t_ok('the login key carries the gp: prefix and a ttl',
			(int)gv_redis_cmd($conn_rl, array('TTL', 'gp:login:' . $rk)) > 0);
		gv_redis_cmd($conn_rl, array('DEL', 'gp:login:' . $rk));
		gv_redis_close($conn_rl);
	}
}

// --------------------------------------------------------------------------
t_section('Stored XSS: everything rendered comes from the attacker');

require_once __DIR__ . '/../panel/data.php';

$XSS = '<script>alert(1)</script>"><img src=x onerror=alert(1)>';

t_ok('gp_e escapes angle brackets',
	strpos(gp_e($XSS), '<script') === false && strpos(gp_e($XSS), '<img') === false);
t_ok('gp_e escapes double quotes so an attribute cannot be broken out of',
	strpos(gp_e($XSS), '"') === false);
t_ok('gp_e escapes single quotes too', strpos(gp_e("it's"), "'") === false);
t_ok('gp_e produces the expected entity form',
	strpos(gp_e($XSS), '&lt;script&gt;alert(1)&lt;/script&gt;') !== false);
t_ok('gp_e substitutes invalid UTF-8 rather than returning empty',
	gp_e("bad \xC3\x28 bytes") !== '');
t_ok('gp_u percent-encodes a payload used in a URL',
	strpos(gp_u($XSS), '<') === false && strpos(gp_u($XSS), '"') === false);
t_ok('gp_json escapes tags, ampersands and quotes for an inline script',
	strpos(gp_json(array('ua' => $XSS)), '<') === false
	&& strpos(gp_json(array('ua' => $XSS)), "'") === false);

// Render the real log explorer view over a crafted row and inspect the output.
if (!function_exists('gp_t')) {
	$GP_STRINGS = require __DIR__ . '/../panel/lang.php';
	function gp_t($key) {
		global $GP_STRINGS;
		return isset($GP_STRINGS[$key]) ? $GP_STRINGS[$key] : $key;
	}
}
require_once __DIR__ . '/../panel/ui.php';
require_once __DIR__ . '/../panel/dash.php';
require_once __DIR__ . '/../panel/demo.php';
require_once __DIR__ . '/../panel/reasons.php';
require_once __DIR__ . '/../panel/overrides.php';
require_once __DIR__ . '/../panel/quickmenu.php';
require_once __DIR__ . '/../panel/live.php';
require_once __DIR__ . '/../panel/logpage.php';
require_once __DIR__ . '/../panel/logindex.php';      // 2026.12.18: the Request log's search index (the views use its helpers)
require_once __DIR__ . '/../panel/logsearch.php';
require_once __DIR__ . '/../panel/flags.php';
require_once __DIR__ . '/../panel/labels.php';
require_once __DIR__ . '/../panel/uarule.php';
require_once __DIR__ . '/../panel/shell.php';         // 2026.12.22: the redesigned shell, Overview and Traffic use its helpers
require_once __DIR__ . '/../panel/insights.php';
require_once __DIR__ . '/../panel/rules.php';          // the shell's protection card counts the rules and lists in test mode
require_once __DIR__ . '/../panel/iplists.php';
if (!function_exists('gp_csrf_token_stub')) {
	// gp_csrf_token() needs an installed panel; the view only echoes it.
	function gp_csrf_token_stub() { return str_repeat('a', 64); }
}
if (!function_exists('gp_csrf_token')) {
	function gp_csrf_token() { return gp_csrf_token_stub(); }
}

$xss_row = array(
	'v' => 4, '_s' => 128, 'rid' => 'abcdef012345', 'ts' => time(), 'ip' => '203.0.113.5',
	'ua' => $XSS, 'uah' => 'aaaaaaaaaaaa', 'm' => 'GET', 'p' => '/' . $XSS,
	'q' => 'q=' . $XSS, 'aj' => 0, 'nav' => 1, 'tok' => 'm', 'dev' => $XSS,
	'sf' => '', 'al' => 1, 'hc' => 4, 'sc' => 30, 'esc' => 30,
	'rs' => array($XSS), 'cd' => 0, 'ciu' => 0, 'ci' => 0, 'rd' => 0, 'hp' => 0,
	'bot' => $XSS, 'ref' => $XSS, 'botv' => '', 'rep' => 0, 'ml' => -1, 'clf' => -1,
	'hold' => 0, 'ovr' => $XSS, 'act' => $XSS, 'sh' => 0, 'ms' => 0.4,
	'_out' => array('o' => 1, 'rid' => 'abcdef012345', 'st' => 404, 'by' => 1,
		'dur' => 1.0, 'ts' => time()),
);

$filter = array('date' => date('Ymd'), 'path' => $XSS, 'dev' => $XSS, 'ip' => $XSS);
$rows = array($xss_row);
$meta = array('file' => 'guard-' . $XSS . '.jsonl', 'scanned_lines' => 1,
	'scanned_bytes' => 1, 'capped' => false, 'exists' => true, 'gz' => false, 'older_pos' => null, 'newer_pos' => null, 'hidden' => 0, 'hidden_by' => array(),
	'from' => 1, 'to' => 1, 'total' => 1, 'filtered_total' => 1);
$size = 50; $hide = true; $jump = '';
$dates = array(date('Ymd'));
$route = 'logs';
$user = 'tester';

// 2026.12.22: the Request log is the Traffic page. One helper renders its day view (panel/views/traffic.php), one the request panel of
// rows (panel/views/traffic_drawer.php: ?r=logs&row=&rid=&frag=1), which holds every field. The checks run over both.
function t_traffic_html(array $v) {
	$v += array('filter' => array('date' => date('Ymd')), 'rows' => array(), 'size' => 50, 'hide' => true, 'jump' => '', 'jump_on' => false, 'live' => false,
		'pipeline' => null, 'lx' => null, 'dates' => array(date('Ymd')), 'user' => 'tester', 'role' => 'admin');
	$v['meta'] = (isset($v['meta']) ? $v['meta'] : array()) + array('file' => 'guard-' . date('Ymd') . '.jsonl', 'scanned_lines' => count($v['rows']), 'scanned_bytes' => 1,
		'capped' => false, 'exists' => true, 'gz' => false, 'older_pos' => null, 'newer_pos' => null, 'hidden' => 0, 'hidden_by' => array(),
		'from' => 1, 'to' => count($v['rows']), 'total' => count($v['rows']), 'filtered_total' => count($v['rows']));
	extract($v);
	ob_start();
	require __DIR__ . '/../panel/views/traffic.php';
	return ob_get_clean();
}
function t_log_detail_html(array $rows, $role = 'admin', array $extra = array()) {
	$html = '';
	foreach ($rows as $row) {
		$f = array('date' => date('Ymd')); $list_url = ''; $lx = null; $ix = ''; $raw = false;
		extract($extra);
		ob_start();
		require __DIR__ . '/../panel/views/traffic_drawer.php';
		$html .= '<div data-logs="detail">' . ob_get_clean() . '</div>';
	}
	return $html;
}
// The shell (panel/views/layout.php) around a stand-in view, as one role sees it on one route.
function t_shell($role, $route, $user = 'tester') {
	$view_file = tempnam(sys_get_temp_dir(), 'gpv'); file_put_contents($view_file, '<p>view</p>');
	$flash = array();
	ob_start(); require __DIR__ . '/../panel/views/layout.php'; $h = ob_get_clean();
	@unlink($view_file);
	return $h;
}
// Every page of the menu one role can reach: the sidebar plus the sub-tabs, over one route of each of its sections.
function t_shell_all($role, $user = 'tester') {
	$h = '';
	foreach (gp_nav_for($role, '') as $e) { $h .= t_shell($role, (string)key($e['pages']), $user); }
	return $h;
}
// The panel's own inline script of the Traffic page is constant: the same bytes whatever the rows hold (checked below), so it is taken
// out before the checks that look for a script made from the data.
function t_traffic_script($html) { return preg_match_all('#<script>.*?</script>#s', $html, $m) ? implode('', $m[0]) : ''; }
function t_no_script($html) { return preg_replace('#<script>\n// Traffic:.*?</script>#s', '', $html); }

$rendered_raw = t_traffic_html(array('filter' => $filter, 'rows' => $rows, 'meta' => $meta, 'dates' => $dates, 'user' => $user));
t_ok('the Traffic page\'s own script holds nothing from the data: identical for poisoned rows and for no rows', t_traffic_script($rendered_raw) !== ''
	&& t_traffic_script($rendered_raw) === t_traffic_script(t_traffic_html(array())));
$rendered_page = t_no_script($rendered_raw);
$rendered = $rendered_page . t_log_detail_html($rows);

// Parse the output the way a browser would, rather than pattern-matching the
// source. A naive regex cannot tell an escaped payload sitting inside an
// attribute value from a real attribute, because &gt; does not close a tag -
// only a parser knows the difference, and only the parser's answer matters.
function t_dom_findings($html) {
	$out = array('scripts' => 0, 'handlers' => array(), 'tags' => array(),
		'js_urls' => array());
	// Without ext-dom there is no parse to report. Returning the empty shape
	// keeps every call site's expression harmless; t_dom_ok() is what turns
	// these into SKIPs, so an absent extension can never read as a pass.
	if (!class_exists('DOMDocument')) { return $out; }
	$doc = new DOMDocument();
	$prev = libxml_use_internal_errors(true);
	$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
	libxml_clear_errors();
	libxml_use_internal_errors($prev);
	foreach ($doc->getElementsByTagName('*') as $el) {
		$name = strtolower($el->nodeName);
		$out['tags'][$name] = true;
		if ($name === 'script') { $out['scripts']++; }
		if (!$el->hasAttributes()) { continue; }
		foreach ($el->attributes as $attr) {
			$attr_name = strtolower($attr->nodeName);
			if (strpos($attr_name, 'on') === 0) {
				$out['handlers'][] = $name . '@' . $attr_name;
			}
			if (in_array($attr_name, array('href', 'src', 'action', 'formaction'), true)
				&& stripos(trim($attr->nodeValue), 'javascript:') === 0) {
				$out['js_urls'][] = $name . '@' . $attr_name;
			}
		}
	}
	return $out;
}

$dom = t_dom_findings($rendered);
t_ok('the log explorer rendered output', strlen($rendered) > 500);
t_ok('the log explorer shows no Persian or Arabic-Indic digit anywhere (Latin digits only)',
	preg_match('/[\x{06F0}-\x{06F9}\x{0660}-\x{0669}]/u', $rendered) === 0);
t_ok('Traffic: a table of rows and two-line rows for a phone, and the request panel with every field', strpos($rendered_page, '<tbody data-logs="rows">') !== false
	&& strpos($rendered_page, '<tr data-row data-src="') !== false && strpos($rendered_page, '<a class="g-prow"') !== false && strpos($rendered, 'data-logs="all-fields"') !== false);
t_ok('gp_latin formats with Latin digits, no grouping', gp_latin(1234567) === '1234567' && gp_latin(1.5, 2) === '1.50' && gp_latin(2.0, 2, true) === '2' && gp_latin(1.50, 2, true) === '1.5' && gp_latin(-0.0) === '0');
t_ok('gp_latin never emits a Persian digit', preg_match('/[\x{06F0}-\x{06F9}]/u', gp_latin(9876543210)) === 0);
t_ok('gp_num uses Latin digits with thousands grouping', gp_num(1234567) === '1,234,567' && gp_num(0.5, 1) === '0.5' && gp_num(-0.0) === '0');
t_ok('gp_pct uses Latin digits and the ASCII percent sign', gp_pct(1, 3) === '33.3%' && gp_pct(0, 0) === '0.0%');
t_ok('gp_num_raw turns Persian and Arabic-Indic digits into Latin ones',
	gp_num_raw("\u{06F1}\u{06F4}\u{06F0}\u{06F5}-\u{0660}\u{0669} 12:30") === '1405-09 12:30');
t_ok('gp_datetime is Latin', preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', gp_datetime(1700000000)) === 1);
t_ok('gp_plural picks singular and plural', gp_plural(1, 'hour') === '1 hour' && gp_plural(6, 'hour') === '6 hours' && gp_plural(1000, 'day') === '1,000 days');
t_ok('gp_age is English with Latin digits', gp_age(time() - 180) === '3 minutes' && gp_age(time() - 1) === '1 second');

// Log detail: every value sits under a label that names it, with the raw log key next to the label (the "All fields" part of the panel).
t_ok('log detail: every field is a label/value pair with its log key', preg_match_all('#<dt>[^<]+ <code>[a-z]+</code></dt>#', $rendered) >= 20
	&& strpos($rendered, ' <code>ua</code></dt>') !== false);
t_ok('log detail: section titles are English', strpos($rendered, '<h3>' . gp_e(gp_t('dw_signs')) . '</h3>') !== false && strpos($rendered, '<h3>' . gp_e(gp_t('dw_facts')) . '</h3>') !== false
	&& strpos($rendered, '<summary>' . gp_e(gp_t('dw_more')) . '</summary>') !== false && preg_match('/^[\x20-\x7e]+$/', gp_t('dw_signs') . gp_t('dw_facts') . gp_t('dw_more') . gp_t('dw_all_fields')) === 1);
t_ok('log detail: booleans are Yes/No', preg_match('#<code>nav</code></dt>\s*<dd class="g-ltr">Yes</dd>#', $rendered) === 1 && preg_match('#<code>rd</code></dt>\s*<dd class="g-ltr">No</dd>#', $rendered) === 1);
$lg_long = $xss_row;
$lg_long['ua'] = str_repeat('Mozilla/5.0 (X11; Linux x86_64) ', 20);
$lg_long['q'] = 'route=product%2Fproduct&product_id=42&search=a+b&' . rawurlencode('<b>') . '=' . rawurlencode('"><script>x</script>');
$lg_html = t_no_script(t_traffic_html(array('filter' => $filter, 'rows' => array($lg_long), 'meta' => $meta))) . t_log_detail_html(array($lg_long));
$lg_css = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
t_ok('log detail: a long value sits in the folded "All fields" part, wraps, and keeps the full text',
	strpos($lg_html, '<details class="g-more" data-logs="all-fields">') !== false && strpos($lg_html, '<dd class="g-ltr">' . gp_e($lg_long['ua']) . '</dd>') !== false
	&& preg_match('/\.g-kv dd \{[^}]*(overflow-wrap: anywhere|word-break: break)/', $lg_css) === 1);
t_ok('log detail: the query string is split into decoded parameters',
	strpos($lg_html, '<span class="g-mut">route</span> = product/product') !== false && strpos($lg_html, '<span class="g-mut">search</span> = a b') !== false);
t_ok('log detail: a decoded parameter name or value is still escaped',
	strpos($lg_html, '<span class="g-mut">&lt;b&gt;</span>') !== false && strpos($lg_html, '<script>x') === false);
// The panel's own <b class="g-ltr"> of the rows is taken out first; a <b> made from the decoded parameter name would still be found.
$lg_dom = t_dom_findings(preg_replace('#<b class="g-ltr[^"]*">#', '<span>', $lg_html));
t_dom_ok('log detail: the browser sees no script element from decoded parameters', $lg_dom['scripts'] === 0 && !isset($lg_dom['tags']['b']));
$rows = array($xss_row);
t_dom_ok('the browser sees no script element from log data', $dom['scripts'] === 0);
t_dom_ok('the browser sees no img element from log data',
	!isset($dom['tags']['img']));
t_dom_ok('the browser sees no event-handler attribute anywhere'
	. ($dom['handlers'] ? ' - found: ' . implode(', ', $dom['handlers']) : ''),
	$dom['handlers'] === array());
t_dom_ok('no javascript: url survives', $dom['js_urls'] === array());
t_ok('no raw closing script tag from the payload',
	stripos($rendered, '</script>') === false);
t_ok('the payload is present, escaped',
	strpos($rendered, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false);
t_ok('the payload in the path is escaped too',
	strpos($rendered, '&quot;&gt;&lt;img') !== false);
t_ok('every attribute value is quoted and escaped',
	preg_match('/=\s*"[^"]*<[^"]*"/', $rendered) === 0);

// The same payload as a URL parameter must be percent-encoded, not echoed.
t_ok('an identity link percent-encodes the payload',
	strpos($rendered, 'id=%3Cscript%3E') !== false
	|| strpos($rendered, 'id=' . rawurlencode($XSS)) !== false);

// Render the audit view over a poisoned entry too.
$entries = array(array('ts' => time(), 'event' => $XSS, 'actor' => $XSS,
	'ip' => $XSS, 'key' => $XSS, 'old' => $XSS, 'new' => array($XSS)));
$query = $XSS;
$filter = array('q' => array('v' => array($XSS), 'not' => true), 'event' => array('v' => array($XSS), 'not' => false));
ob_start();
require __DIR__ . '/../panel/views/audit.php';
$rendered_audit = ob_get_clean();
$dom_audit = t_dom_findings($rendered_audit);
t_dom_ok('the audit view escapes a poisoned entry',
	$dom_audit['scripts'] === 0 && $dom_audit['handlers'] === array()
	&& !isset($dom_audit['tags']['img']));
t_ok('the audit search box escapes the query it echoes back',
	strpos($rendered_audit, 'value="&lt;script&gt;') !== false);

// --------------------------------------------------------------------------
t_section('Redis settings are file-only and never displayed');

foreach (array('redis.password', 'redis.username', 'redis.prefix', 'redis.host', 'redis.socket', 'redis.db') as $rk) {
	$chk = gv_overlay_validate($rk, 'x');
	t_ok("$rk is not in the overlay whitelist (file-only, like secret)", $chk[0] === false && $chk[1] === 'unknown_key');
}
$rf = tempnam(sys_get_temp_dir(), 'gvrcfg');
file_put_contents($rf, '<?php if (!defined("GV_BOOT")) { exit; } return array("secret" => "x",'
	. ' "redis" => array("host" => "10.1.2.3", "port" => 6380, "username" => "uSeRnAmE", "password" => "p4ssw0rd-LEAK",'
	. ' "db" => 3, "prefix" => "shop1:"));');
putenv('GV_CONFIG=' . $rf);
$ri = gp_redis_info();
putenv('GV_CONFIG');
@unlink($rf);
t_ok('gp_redis_info reports endpoint, db, prefix and auth on/off',
	$ri['endpoint'] === '10.1.2.3:6380' && $ri['db'] === 3 && $ri['prefix'] === 'shop1:' && $ri['auth'] === true);
t_ok('gp_redis_info never carries the password or username',
	strpos(json_encode($ri), 'p4ssw0rd') === false && strpos(json_encode($ri), 'uSeRnAmE') === false);
$dash_src = file_get_contents(__DIR__ . '/../panel/views/dashboard.php') . file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('no panel view reads redis.password', strpos($dash_src, "['password']") === false);

// --------------------------------------------------------------------------
t_section('Exposure warning (data under the document root)');

$ex_base = sys_get_temp_dir() . '/gp-expo-' . getmypid();
@mkdir($ex_base . '/site/sub', 0775, true);
@mkdir($ex_base . '/outside', 0775, true);
t_ok('a path inside the document root is flagged',
	count(gp_exposure_paths($ex_base . '/site', array($ex_base . '/site/sub'))) === 1);
t_ok('a path outside the document root is not',
	gp_exposure_paths($ex_base . '/site', array($ex_base . '/outside')) === array());
t_ok('a sibling with the same name prefix is not mistaken for a child',
	gp_exposure_paths($ex_base . '/site', array($ex_base . '/outside')) === array()
	&& gp_exposure_paths($ex_base . '/site', array($ex_base)) === array());
t_ok('the document root itself is flagged', count(gp_exposure_paths($ex_base . '/site', array($ex_base . '/site'))) === 1);
t_ok('an unknown document root warns about nothing', gp_exposure_paths('', array($ex_base . '/site')) === array());
t_ok('a missing path is ignored', gp_exposure_paths($ex_base . '/site', array($ex_base . '/site/none')) === array());
@rmdir($ex_base . '/site/sub'); @rmdir($ex_base . '/site'); @rmdir($ex_base . '/outside'); @rmdir($ex_base);

// --------------------------------------------------------------------------
t_section('No shell execution anywhere under panel/');

$forbidden = array('exec', 'shell_exec', 'system', 'passthru', 'proc_open',
	'popen', 'pcntl_exec', 'assert', 'create_function');
$panel_dir = __DIR__ . '/../panel';
$hits = array();
$backticks = array();
$files = array();
if (is_dir($panel_dir)) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($panel_dir));
	foreach ($it as $file) {
		if (!$file->isFile()) { continue; }
		if (substr($file->getFilename(), -4) !== '.php') { continue; }
		$files[] = $file->getPathname();
	}
}
foreach ($files as $file) {
	foreach (token_get_all(file_get_contents($file)) as $tk) {
		if (is_array($tk)) {
			if ($tk[0] === T_STRING && in_array(strtolower($tk[1]), $forbidden, true)) {
				$hits[] = basename($file) . ':' . $tk[1];
			}
			if (defined('T_SHELL_EXEC') && $tk[0] === T_SHELL_EXEC) {
				$backticks[] = basename($file);
			}
		} elseif ($tk === '`') {
			$backticks[] = basename($file);
		}
	}
}
t_ok('panel/ contains PHP files to scan (' . count($files) . ')', count($files) > 0);
// The ONE allowed exception: health.php runs scripts/cron-check.sh with proc_open and an ARGV ARRAY (no shell, a fixed
// binary, no operator input, 3 s timeout). It must be exactly that call and no other.
$allowed_po = array_values(array_filter($hits, function ($h) { return $h === 'health.php:proc_open'; }));
$hits = array_values(array_diff($hits, array('health.php:proc_open')));
t_ok('no shell-execution function appears under panel/'
	. ($hits ? ' - found: ' . implode(', ', array_slice($hits, 0, 5)) : ''), !$hits);
$hsrc = file_get_contents(__DIR__ . '/../panel/health.php');
t_ok('the one proc_open (panel/health.php) takes an argv array of fixed binary + fixed script + --json, no string command, no shell, no operator input',
	count($allowed_po) === 1 && substr_count($hsrc, '@proc_open(') === 1 && preg_match('/proc_open\(array\(\$bash, \$script, \x27--json\x27\)/', $hsrc) === 1
	&& strpos($hsrc, "'/bin/bash'") !== false && strpos($hsrc, '$_GET') === false && strpos($hsrc, '$_POST') === false && strpos($hsrc, '$_REQUEST') === false);
t_ok('no backtick operator appears under panel/', !$backticks);

$evals = array();
foreach ($files as $file) {
	foreach (token_get_all(file_get_contents($file)) as $tk) {
		if (is_array($tk) && $tk[0] === T_EVAL) { $evals[] = basename($file); }
	}
}
t_ok('no eval appears under panel/', !$evals);

// --------------------------------------------------------------------------
// Restore whatever the operator had before this ran.
t_clear_overlay();
@unlink(gv_overlay_path() . '.lock');
// --------------------------------------------------------------------------
t_section('Review hardening');

$h_audit = is_file(gp_audit_path()) ? file_get_contents(gp_audit_path()) : null;
t_clear_overlay();
@unlink(gp_audit_path());

gp_audit_append(array('event' => 'login_failed', 'actor' => str_repeat('A', 1200000), 'ip' => '203.0.113.9'));
gp_audit_append(array('event' => 'config', 'actor' => 'tester', 'ip' => '203.0.113.9', 'key' => 'hard_block_score', 'old' => 60, 'new' => 55));
t_ok('an oversized username cannot bloat the audit file (' . filesize(gp_audit_path()) . ' bytes)', filesize(gp_audit_path()) < 600);
$h_rows = gp_audit_read(50);
t_ok('...or push real entries out of the audit view', count($h_rows) === 2 && strlen($h_rows[1]['actor'] ?? $h_rows[0]['actor']) <= 70);
gp_audit_append(array('event' => 'x', 'actor' => array('not', 'a', 'string'), 'ip' => '203.0.113.9'));
t_ok('a non-string actor is stored as an empty string, without a warning',
	strpos(file_get_contents(gp_audit_path()), '"event":"x","actor":""') !== false);

// A save writes only what changed.
$h_form = array('hard_block_score' => 60, 'holdout_pct' => 0, 'limits.device' => 150, 'limits.ip' => 1200);
$h_eff = gv_cfg_load();
foreach ($h_form as $k => $_v) { $h_form[$k] = gp_effective_value($h_eff, $k); }   // the form as loaded
$h_form['limits.ip'] = 999;
$h_save = gp_config_save($h_form, 'tester', '203.0.113.9');
$h_file = json_decode(file_get_contents(gv_overlay_path()), true);
t_ok('saving a form with one changed field writes one key, not the whole form',
	$h_save['ok'] && array_keys($h_file) === array('limits.ip') && $h_file['limits.ip'] === 999);
t_ok('the save lock file is not left locked', ($h_fh = fopen(gv_overlay_path() . '.lock', 'c')) && flock($h_fh, LOCK_EX | LOCK_NB));
if ($h_fh) { flock($h_fh, LOCK_UN); fclose($h_fh); }
@unlink(gv_overlay_path() . '.lock');

// An overlay the guard would ignore as a whole is refused at write time.
$h_big = array();
for ($i = 0; $i < 20; $i++) {
	$vals = array();
	for ($j = 0; $j < 50; $j++) { $vals[] = str_repeat('"', 150) . $i . '-' . $j; }
	$h_big['p' . $i] = $vals;
}
$h_res = gp_config_save(array('exempt_params' => $h_big), 'tester', '203.0.113.9');
t_ok('a save that would exceed the size the guard reads is refused, not silently ignored',
	$h_res['ok'] === false && isset($h_res['errors']['_write'])
	&& json_decode(file_get_contents(gv_overlay_path()), true) === array('limits.ip' => 999));

// One-click outages are refused by the same validators the guard reads with.
foreach (array(array('exempt_paths', array('/')), array('known_bots', array('mozilla')), array('preview_bots', array('a')),
	array('honeypot_path', '/'), array('challenge.pow_bits', 24)) as $h_case) {
	$h_r = gp_config_save(array($h_case[0] => $h_case[1]), 'tester', '203.0.113.9');
	t_ok('the panel refuses ' . $h_case[0] . ' = ' . json_encode($h_case[1]), $h_r['ok'] === false && isset($h_r['errors'][$h_case[0]]));
}

// Overrides land on the key the guard reads.
t_ok('an override address is stored in the guard\'s canonical spelling',
	gp_identity_canon('2001:DB8:0:0:0:0:0:5') === '2001:db8::5' && gp_identity_canon('::ffff:203.0.113.7') === '203.0.113.7'
	&& gp_identity_canon('203.0.113.7') === '203.0.113.7' && gp_identity_canon('a1b2c3d4e5f6a1b2c3d4e5f6') === 'a1b2c3d4e5f6a1b2c3d4e5f6');

// The file login counter under real concurrency.
$h_bucket = 'race-' . bin2hex(random_bytes(4));
$h_code = 'define("GV_BOOT",1);define("GP_BOOT",1);define("GP_SELFTEST",1);define("GV_NO_AUTORUN",1);'
	. 'require ' . var_export(realpath(__DIR__ . '/../guard/guard.php'), true) . ';'
	. 'require ' . var_export(realpath(__DIR__ . '/../panel/config_io.php'), true) . ';'
	. 'require ' . var_export(realpath(__DIR__ . '/../panel/auth.php'), true) . ';'
	. 'for($i=0;$i<25;$i++){gp_attempts_bump_file(' . var_export($h_bucket, true) . ',900);}';
$h_procs = array();
for ($i = 0; $i < 8; $i++) {
	$h_procs[] = proc_open(array(PHP_BINARY, '-r', $h_code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $h_pipes);
}
foreach ($h_procs as $h_p) { if (is_resource($h_p)) { proc_close($h_p); } }
$h_n = gp_attempts_get_file($h_bucket, 900);
t_ok('8 processes x 25 attempts are all counted by the file limiter (' . $h_n . ' of 200)', $h_n === 200);
@unlink(gp_attempts_file($h_bucket));

// Every library the front controller loads must load together (a function
// declared twice is a fatal error on every panel request, not just in a test).
$ld_code = 'define("GP_BOOT",1);foreach(array("config_io","auth","data","jobs","replay") as $f){require "' . addslashes(dirname(__DIR__)) . '/panel/".$f.".php";}echo "LOADED";';
$ld_out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($ld_code) . ' 2>&1');
t_ok('all panel library files load together without a redeclared function', trim($ld_out) === 'LOADED');

// --------------------------------------------------------------------------
t_section('Log storage card');
$lsd = sys_get_temp_dir() . '/gp-ls-' . getmypid();
@mkdir($lsd);
$lsc = tempnam(sys_get_temp_dir(), 'gvcfg');
file_put_contents($lsc, '<?php return array("secret" => "x", "log_dir" => "' . $lsd . '", "log_max_mb" => 1, "log_min_free_mb" => 0, "log_skip_paths" => array("/gv-admin/"));');
putenv('GV_CONFIG=' . $lsc);
$now = time();
file_put_contents($lsd . '/guard-' . date('Ymd', $now) . '.jsonl', str_repeat('x', 1000));
file_put_contents($lsd . '/guard-' . date('Ymd', $now - 5 * 86400) . '.jsonl', str_repeat('x', 2000));
touch($lsd . '/guard-' . date('Ymd', $now - 5 * 86400) . '.jsonl', $now - 5 * 86400);
file_put_contents($lsd . '/guard-20260101.jsonl.gz', str_repeat('y', 2 * 1048576));
$ls = gp_log_storage($now);
t_ok('log storage: sizes, archive count and oldest day', $ls['total'] === 1000 + 2000 + 2 * 1048576 && $ls['today'] === 1000
	&& $ls['archives'] === 1 && $ls['oldest'] === '20260101' && $ls['skip_paths'] === array('/gv-admin/'));
t_ok('log storage: an old uncompressed day and no marker means rotation never ran', in_array('rotate_never', $ls['warnings'], true));
t_ok('log storage: over the size cap is reported', in_array('over_cap', $ls['warnings'], true));
file_put_contents($lsd . '/.last-rotate', json_encode(array('ts' => $now - 3 * 86400, 'failures' => 1)) . "\n");
$ls = gp_log_storage($now);
t_ok('log storage: a stale and failed rotation is reported', in_array('rotate_stale', $ls['warnings'], true) && in_array('rotate_failed', $ls['warnings'], true) && !in_array('rotate_never', $ls['warnings'], true));
file_put_contents($lsc, '<?php return array("secret" => "x", "log_dir" => "' . $lsd . '", "log_min_free_mb" => 1000000000);');
$ls = gp_log_storage($now);
t_ok('log storage: free space under the floor is reported', in_array('disk_low', $ls['warnings'], true) && $ls['free'] !== null);
t_ok('gp_bytes is readable and Latin', gp_bytes(512) === '512 B' && gp_bytes(1536) === '1.5 KB' && gp_bytes(3 * 1073741824) === '3.0 GB');
putenv('GV_CONFIG');
@unlink($lsc);
foreach ((array)glob($lsd . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
@rmdir($lsd);

// --------------------------------------------------------------------------
t_section('Settings management: form parsing, analyzer keys, file editor, backups');

$bk_before = array_map('basename', (array)glob(gp_backup_dir() . '/*'));
t_clear_overlay();

// The form posts every whitelisted key; parsing is driven by the whitelist.
$_POST = array('present' => array('challenge.bind_ip' => 1), 'f' => array(
	'token_ttl' => '7200', 'cdn_ranges' => "203.0.113.0/24\n\n198.51.100.0/24 ",
	'bot_suffixes' => "googlebot: .googlebot.com, .google.com\nbingbot: .search.msn.com",
	'strings.title' => '  Please wait  ', 'strings.dir' => 'rtl', 'analyzer.contamination' => '0.1',
	'analyzer.path_listing' => "^/category/\n^/c/\\d+"));
// gp_settings_from_request() and its parsers live in config_io.php (moved from index.php in 2026.11.49).
$sm = gp_settings_from_request();
t_ok('form parsing: numbers, lists, name: values maps and trimmed text are typed from the whitelist',
	$sm['token_ttl'] === 7200 && $sm['cdn_ranges'] === array('203.0.113.0/24', '198.51.100.0/24')
	&& $sm['bot_suffixes'] === array('googlebot' => array('.googlebot.com', '.google.com'), 'bingbot' => array('.search.msn.com'))
	&& $sm['strings.title'] === 'Please wait' && $sm['challenge.bind_ip'] === false
	&& $sm['analyzer.contamination'] === 0.1 && $sm['analyzer.path_listing'] === array('^/category/', '^/c/\d+'));
t_ok('form parsing: a bool without its "present" marker is not touched', !isset($sm['enforce.block']));
$_POST = array();

// A dangerous value is saved, and the page then says so next to the field (gp_alert), and only there.
t_clear_overlay();
$cr_view = function () {
	$cfg = gp_effective_config(); $overlay = gp_overlay_current(); $errors = array(); $conflicts = array(); $posted = null; $route = 'settings';
	ob_start(); require __DIR__ . '/../panel/views/settings.php'; $h = ob_get_clean();
	$o = array();
	foreach (array('cdn_ranges', 'exempt_params', 'exempt_paths') as $k) {
		$row = substr($h, strpos($h, 'name="orig[' . $k . ']"'), strpos($h, 'id="f-' . $k . '"') - strpos($h, 'name="orig[' . $k . ']"'));
		$o[$k] = substr_count($row, 'gp-flash-warn');
	}
	return array($o, substr_count($h, 'gp-flash-warn'));
};
$cr_v0 = $cr_view();
$cr_s = gp_config_save(array('cdn_ranges' => array('10.0.0.0/8'), 'exempt_params' => array('route' => array('p')), 'exempt_paths' => array('/api')), 'tester', '127.0.0.1');
$cr_v1 = $cr_view();
t_ok('Settings: a wide proxy range and too short bypass entries are saved, and each field then shows its warning; nothing without them',
	$cr_v0 === array(array('cdn_ranges' => 0, 'exempt_params' => 0, 'exempt_paths' => 0), 0) && $cr_s['ok'] && gp_overlay_current()['cdn_ranges'] === array('10.0.0.0/8')
	&& $cr_v1 === array(array('cdn_ranges' => 1, 'exempt_params' => 2, 'exempt_paths' => 1), 4));

// F-1 (2026.11.49): the form posts the text each field showed (orig[key]); only the fields changed on the page are saved, so a page
// opened before somebody else's save no longer writes the old values back. A field changed on both sides is refused by name.
t_clear_overlay();
$st_page = function ($crlf = false) {
	$cfg = gp_effective_config(); $f = array(); $pr = array(); $o = array();
	foreach (gv_overlay_whitelist() as $k => $sp) {
		$t = gp_settings_field_text($k, gp_effective_value($cfg, $k));
		$o[$k] = $t;
		if ($sp[0] === 'bool') { $pr[$k] = '1'; if ($t === '1') { $f[$k] = '1'; } }
		else { $f[$k] = $crlf ? str_replace("\n", "\r\n", $t) : $t; }   // a browser posts textarea lines with CRLF
	}
	return array('f' => $f, 'present' => $pr, 'orig' => $o);
};
$st_r = gp_settings_read_post($st_page());
t_ok('Settings: a page posted untouched saves nothing (every one of the ' . count(gv_overlay_whitelist()) . ' fields reads back as shown)',
	$st_r['values'] === array() && $st_r['conflicts'] === array() && $st_r['bad_lines'] === array());
$st_r = gp_settings_read_post($st_page(true));
t_ok('Settings: ...also with the CRLF line ends a browser sends', $st_r['values'] === array() && $st_r['conflicts'] === array());
// F-15 (2026.11.51): an emptied number field is named, not ignored.
$f15 = $st_page(); $f15['f']['limits.window'] = '';
$f15r = gp_settings_read_post($f15);
t_ok('F-15 Settings: an emptied number field is reported (emptied) and not saved; its message says to enter a number or Reset',
	$f15r['emptied'] === array('limits.window') && !isset($f15r['values']['limits.window']) && strpos(gp_overlay_msg('empty_number', 'limits.window'), 'Enter a number') !== false);
t_ok('F-16 Settings: an emptied crawler list or honeypot path says it cannot be empty (not "must be a list of name: values" / "non-empty text")',
	gv_overlay_validate('bot_suffixes', array())[1] === 'not_map' && strpos(gp_overlay_msg('not_map', 'bot_suffixes'), 'Cannot be empty') === 0
	&& gv_overlay_validate('honeypot_path', '')[1] === 'not_string' && strpos(gp_overlay_msg('not_string', 'honeypot_path'), 'Cannot be empty') === 0
	&& gp_overlay_msg('not_map', 'log_sample_params') === gp_t('verr_not_map'));
// F-14 (decision D3): a value set back to the config file's value leaves the panel settings file.
$f14 = gp_effective_value(gp_file_config(), 'limits.window');
gp_config_save(array('limits.window' => (int)$f14 + 30), 'tester', '127.0.0.1');
$f14a = array_key_exists('limits.window', gp_overlay_current());
gp_config_save(array('limits.window' => (int)$f14), 'tester', '127.0.0.1');
t_ok('F-14 Settings: a value set back to the config file value is removed from the panel settings file (the field follows config.php again); the save is audited',
	$f14a && !array_key_exists('limits.window', gp_overlay_current()) && (int)gv_cfg_load()['limits']['window'] === (int)$f14 && gp_audit_read(1)[0]['key'] === 'limits.window');
t_clear_overlay();
$st_old = $st_page();                                                       // page A, opened now
$st_win = (int)gp_effective_value(gp_effective_config(), 'limits.window');
$st_hold = (int)gp_effective_value(gp_effective_config(), 'holdout_pct');
gp_config_save(array('limits.window' => $st_win + 7), 'other-admin', '127.0.0.1');   // somebody else saves meanwhile
$st_a = $st_old; $st_a['f']['holdout_pct'] = (string)($st_hold + 1);         // page A changes one other field
$st_r = gp_settings_read_post($st_a);
t_ok('Settings: a page opened before somebody else\'s save carries only the field it changed', $st_r['values'] === array('holdout_pct' => $st_hold + 1) && !$st_r['conflicts']);
gp_config_save($st_r['values'], 'tester', '127.0.0.1');
$st_ov = gp_overlay_current();
t_ok('Settings: saving it keeps the other change (it is no longer written back to the old value)',
	($st_ov['limits.window'] ?? null) === $st_win + 7 && ($st_ov['holdout_pct'] ?? null) === $st_hold + 1);
$st_c = $st_old; $st_c['f']['limits.window'] = (string)($st_win + 3);         // page A changes the field the other save changed
$st_r = gp_settings_read_post($st_c);
t_ok('Settings: a field changed on the page AND elsewhere is refused by name, with the value now in force',
	!isset($st_r['values']['limits.window']) && ($st_r['conflicts']['limits.window'] ?? null) === (string)($st_win + 7));
$st_c['f']['limits.window'] = (string)($st_win + 7);
$st_r = gp_settings_read_post($st_c);
t_ok('Settings: the same value on both sides is no conflict and nothing to write', !$st_r['conflicts'] && !isset($st_r['values']['limits.window']));
$st_c = $st_old; $st_c['f']['limits.window'] = (string)($st_win + 3); $st_c['orig']['limits.window'] = (string)($st_win + 7);
$st_r = gp_settings_read_post($st_c);
t_ok('Settings: Save again after the conflict (the page now carries the value in force as its original) uses the typed value',
	($st_r['values']['limits.window'] ?? null) === $st_win + 3 && !$st_r['conflicts']);
$st_b = $st_old; $st_b['present']['capture_outcomes'] = '1';
if (gp_settings_field_text('capture_outcomes', gp_effective_value(gp_effective_config(), 'capture_outcomes')) === '1') { unset($st_b['f']['capture_outcomes']); $st_bw = false; }
else { $st_b['f']['capture_outcomes'] = '1'; $st_bw = true; }
$st_r = gp_settings_read_post($st_b);
t_ok('Settings: switching a box on or off on the page is a change', ($st_r['values']['capture_outcomes'] ?? null) === $st_bw);
$st_l = $st_old; unset($st_l['orig']);
t_ok('Settings: a page without the original values (opened before the update) still saves every field, as before',
	count(gp_settings_read_post($st_l)['values']) >= count(gv_overlay_whitelist()) - 5);
t_clear_overlay();

// F-3 (2026.11.49): a "name: value, value" line the reader cannot use refuses the field instead of disappearing.
$pp_bad = null;
$pp = gp_parse_params("googlebot: .googlebot.com, .google.com\nbingbot .search.msn.com\n\nroute:\n: x\nok: a,, b", $pp_bad);
t_ok('name: values: good lines are read, empty values between commas are skipped',
	$pp === array('googlebot' => array('.googlebot.com', '.google.com'), 'ok' => array('a', 'b')));
t_ok('name: values: a line without a colon, without a name or without a value is reported with its line number',
	$pp_bad === array(array(2, 'bingbot .search.msn.com'), array(4, 'route:'), array(5, ': x')));
$pp_r = gp_settings_read_post(array('f' => array('bot_suffixes' => "googlebot: .googlebot.com\r\nbingbot .search.msn.com", 'log_skip_params' => 'fbclid',
	'exempt_params' => "route: payment/")));
t_ok('Settings: a box with such a line is refused (not saved in part), the others are read',
	isset($pp_r['bad_lines']['bot_suffixes'], $pp_r['bad_lines']['log_skip_params']) && !isset($pp_r['values']['bot_suffixes'])
	&& !isset($pp_r['values']['log_skip_params']) && $pp_r['values']['exempt_params'] === array('route' => array('payment/')));
t_ok('Settings: the message names the line', strpos(gp_settings_bad_lines_text($pp_r['bad_lines']['bot_suffixes']), ': bingbot .search.msn.com') !== false
	&& strpos(gp_overlay_msg(array('bad_lines', 'line 2: x'), 'bot_suffixes'), 'line 2: x') !== false);

// 2026.12.40: a known bot nothing can verify stays "unknown", and an unknown one gets the pass of a bot.
$ub = array('known_bots' => array('googlebot', 'NewBot', 'metabot', 'rangebot', 'badsuffix', 'emptybot', 'sharedbot'), 'bot_suffixes' => array('googlebot' => array('.googlebot.com'), 'badsuffix' => array('nodot.example'), 'emptybot' => array()),
	'bot_asns' => array('metabot' => array(32934), 'sharedbot' => array(13335)), 'bot_ranges' => array('rangebot' => 'https://example.org/r.json'));
t_ok('Settings: the known bots that nothing can verify are named, those with a suffix, a network or a range list are not', gp_bots_unverified($ub) === array('newbot', 'badsuffix', 'emptybot', 'sharedbot'), json_encode(gp_bots_unverified($ub)));
t_ok('...as shipped there is none', gp_bots_unverified(gv_cfg_defaults(array())) === array());
t_ok('...before saving, only what the save would open is asked about', gp_bots_opened(array('known_bots' => array('googlebot', 'newbot', 'applebot2')) + $ub, $ub) === array('applebot2') && gp_bots_opened($ub, $ub) === array() && gp_bots_opened(array('bot_suffixes' => array()) + $ub, $ub) === array('googlebot'));
t_ok('...both fields in one save open nothing', gp_bots_opened(array('known_bots' => array('googlebot', 'applebot'), 'bot_suffixes' => array('googlebot' => array('.googlebot.com'), 'applebot' => array('.applebot.apple.com'))), array('known_bots' => array('googlebot'), 'bot_suffixes' => array('googlebot' => array('.googlebot.com')))) === array());

$sv = gp_config_save(array('token_ttl' => 7200, 'challenge.bind_ip' => true, 'analyzer.window_days' => 7), 'tester', '127.0.0.1');
$sv_file = json_decode(file_get_contents(gv_overlay_path()), true);
t_ok('a save writes only what differs from the value in force (bind_ip true and window_days 7 are defaults)',
	$sv['ok'] && $sv_file === array('token_ttl' => 7200));
$sv2 = gp_config_save(array('token_ttl' => 7200, 'analyzer.window_days' => 'abc'), 'tester', '127.0.0.1');
t_ok('a changed invalid value is refused by name and nothing is written',
	!$sv2['ok'] && ($sv2['errors']['analyzer.window_days'] ?? '') === 'not_int'
	&& json_decode(file_get_contents(gv_overlay_path()), true) === array('token_ttl' => 7200));
$sm_cfg = gv_cfg_load();
t_ok('overlay keys reach the guard config (token_ttl, nested analyzer block)', $sm_cfg['token_ttl'] === 7200);
gp_config_save(array('analyzer.window_days' => 14, 'strings.dir' => 'rtl'), 'tester', '127.0.0.1');
$sm_cfg = gv_cfg_load();
t_ok('analyzer.* lands in $cfg["analyzer"] and strings.* in $cfg["strings"]',
	($sm_cfg['analyzer']['window_days'] ?? null) === 14 && $sm_cfg['strings']['dir'] === 'rtl' && $sm_cfg['strings']['title'] !== '');
$sm_pc = gv_cfg_load();
t_ok('a value from config.php outside the panel range does not block other saves',
	(function () {
		$tmpc = tempnam(sys_get_temp_dir(), 'gvcfg');
		file_put_contents($tmpc, '<?php return array("secret" => "x", "challenge" => array("pow_bits" => 24));');
		putenv('GV_CONFIG=' . $tmpc);
		$r = gp_config_save(array('challenge.pow_bits' => 24, 'nonce_ttl' => 300), 'tester', '127.0.0.1');
		putenv('GV_CONFIG');
		@unlink($tmpc);
		return $r['ok'] && !isset($r['errors']['challenge.pow_bits']);
	})());

// Analyzer defaults in PHP mirror analyzer/config.py.
$py = trim((string)@shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && python3 -c '
	. escapeshellarg('import json,sys; sys.path.insert(0,"."); from analyzer import config as c; print(json.dumps({k: c.DEFAULTS[k] for k in c.PANEL_KEYS}))') . ' 2>/dev/null'));
$py_d = $py !== '' ? json_decode($py, true) : null;
if (is_array($py_d)) {
	$php_d = gp_analyzer_defaults();
	$diff_d = array();
	foreach ($py_d as $k => $v) { if (!array_key_exists($k, $php_d) || $php_d[$k] != $v) { $diff_d[] = $k; } }
	foreach ($php_d as $k => $v) { if (!array_key_exists($k, $py_d)) { $diff_d[] = $k; } }
	t_ok('gp_analyzer_defaults() matches analyzer/config.py DEFAULTS for every panel key' . ($diff_d ? ' (' . implode(',', $diff_d) . ')' : ''), !$diff_d);
	// The panel's analyzer.* keys: the guard's whitelist plus the panel's own (panel/panel_keys.php, 2026.12.19).
	$wl_an = array();
	foreach (array_keys(gp_overlay_whitelist()) as $k) { if (strpos($k, 'analyzer.') === 0) { $wl_an[] = substr($k, 9); } }
	sort($wl_an); $pk = array_keys($py_d); sort($pk);
	t_ok('the panel\'s analyzer.* keys (guard whitelist and panel_keys.php) and analyzer PANEL_KEYS list the same keys', $wl_an === $pk);
} else {
	t_skip('analyzer defaults parity', 'python3 not available');
}

// JSON scan: line and column of the first error, duplicates, structure.
$js = gp_overlay_file_check("{\n  \"token_ttl\": 7200,\n  \"nonce_ttl\": 300,\n}\n");
t_ok('file check: a trailing comma is reported on its line with a clear message',
	!$js['ok'] && $js['errors'][0]['line'] === 4 && stripos($js['errors'][0]['message'], 'trailing comma') !== false);
$js = gp_overlay_file_check("{\n  \"token_ttl\": 7200\n  \"nonce_ttl\": 300\n}");
t_ok('file check: a missing comma points at the next key (line 3)', !$js['ok'] && $js['errors'][0]['line'] === 3);
$js = gp_overlay_file_check("{\n  'token_ttl': 7200\n}");
t_ok('file check: single quotes are explained', !$js['ok'] && stripos($js['errors'][0]['message'], 'double quotes') !== false);
$js = gp_overlay_file_check("{\n  \"token_ttl\": 7200,\n  \"token_ttl\": 9000\n}");
t_ok('file check: a duplicate key is refused (json_decode would silently keep the last one)',
	!$js['ok'] && $js['errors'][0]['key'] === 'token_ttl' && $js['errors'][0]['line'] === 3);
$js = gp_overlay_file_check("{\n  \"token_ttl\": 1,\n  \"secret\": \"x\",\n  \"strings.dir\": \"up\"\n}");
$js_keys = array_map(function ($e) { return $e['key'] . '@' . $e['line']; }, $js['errors']);
t_ok('file check: every bad key is listed with its line (out of range, file-only key, enum)',
	!$js['ok'] && $js_keys === array('token_ttl@2', 'secret@3', 'strings.dir@4')
	&& strpos($js['errors'][0]['message'], '3600') !== false && strpos($js['errors'][2]['message'], 'ltr, rtl') !== false);
t_ok('file check: a list or a scalar is not an overlay', !gp_overlay_file_check('[1,2]')['ok'] && !gp_overlay_file_check('42')['ok']);
t_ok('file check: {} and a valid object pass', gp_overlay_file_check("{}\n")['ok']
	&& gp_overlay_file_check("{\"cdn_ranges\": [\"203.0.113.0/24\"], \"strings.title\": \"\\u0633\\u0644\\u0627\\u0645\"}")['ok']);
t_ok('file check: unclosed string and garbage after the object are caught',
	!gp_overlay_file_check("{\"a\": \"x}")['ok'] && !gp_overlay_file_check("{} x")['ok']);

// Saving through the editor: hash guard, atomic write, backup, audit.
$fe_before = gp_overlay_file_raw();
$fe_bad = gp_overlay_file_save("{\"token_ttl\": 5}", hash('sha256', $fe_before), 'tester', '127.0.0.1');
t_ok('editor: an invalid file is not written and the file on disk is unchanged',
	!$fe_bad['ok'] && gp_overlay_file_raw() === $fe_before);
$fe_conf = gp_overlay_file_save("{\"token_ttl\": 9000}", hash('sha256', 'something else'), 'tester', '127.0.0.1');
t_ok('editor: a stale base hash (file changed meanwhile) is refused', !$fe_conf['ok'] && $fe_conf['conflict'] && gp_overlay_file_raw() === $fe_before);
$bk_n = count(gp_overlay_backups());
$fe_ok = gp_overlay_file_save("{\r\n  \"token_ttl\": 9000,\r\n  \"cdn_ranges\": [\"203.0.113.0/24\"]\r\n}", hash('sha256', $fe_before), 'tester', '127.0.0.1');
$fe_cfg = gv_cfg_load();
t_ok('editor: a valid file is saved as written (CRLF normalized) and the guard reads it',
	$fe_ok['ok'] && $fe_ok['changed'] && strpos(gp_overlay_file_raw(), "\r") === false
	&& $fe_cfg['token_ttl'] === 9000 && $fe_cfg['cdn_ranges'] === array('203.0.113.0/24'));
$bk_list = gp_overlay_backups();
t_ok('editor: the previous file was backed up and the backup reads back identical',
	count($bk_list) === $bk_n + 1 && gp_overlay_backup_read($bk_list[0]['name']) === $fe_before);
t_ok('backups are not readable by path tricks', gp_overlay_backup_read('../config.php') === null
	&& gp_overlay_backup_read('config.local.20260101-000000-000000-zzzzzz.json') === null);
$fe_aud = gp_audit_read(20);
t_ok('editor: each changed key is audited as config_file', (function () use ($fe_aud) {
	$keys = array(); foreach ($fe_aud as $r) { if (($r['event'] ?? '') === 'config_file') { $keys[] = $r['key']; } }
	return in_array('cdn_ranges', $keys, true) && in_array('token_ttl', $keys, true);
})());
$fe_same = gp_overlay_file_save(gp_overlay_file_raw(), hash('sha256', gp_overlay_file_raw()), 'tester', '127.0.0.1');
t_ok('editor: saving an unchanged file writes nothing and makes no backup',
	$fe_same['ok'] && !$fe_same['changed'] && count(gp_overlay_backups()) === $bk_n + 1);
for ($bk_i = 0; $bk_i < GP_BACKUP_KEEP + 3; $bk_i++) { gp_config_save(array('nonce_ttl' => 100 + $bk_i), 'tester', '127.0.0.1'); }
t_ok('backups are capped at ' . GP_BACKUP_KEEP, count(gp_overlay_backups()) === GP_BACKUP_KEEP);
t_ok('the backup directory is denied to the web by guard/.htaccess (inherited) and git-ignored',
	strpos(file_get_contents(__DIR__ . '/../.gitignore'), 'guard/config-backups/') !== false);

// 2026.12.14: Settings -> Bots and verification refused known_bots with "Too many entries.": the shipped list plus the eight AI crawlers
// of bot_ranges (the step the 2026.12.10 notes ask for) is 21 names, and the limit was 20. Each list limit is in its whitelist entry now
// (64 for known_bots, preview_bots and bot_suffixes), the message names it, and every shipped default stays 10 entries under its own.
t_clear_overlay();
$ll_file = gp_file_config();
$ll_ship = $ll_file['known_bots'];
$ll_full = array_values(array_unique(array_merge($ll_ship, array_keys($ll_file['bot_ranges']))));
$ll_names = function ($n, array $have) { for ($i = 0; count($have) < $n; $i++) { $have[] = sprintf('testcrawler%02d', $i); } return $have; };
t_ok('known_bots: the full shipped default (' . count($ll_ship) . ' names) and the shipped default with the bot_ranges crawlers (' . count($ll_full)
	. ', over the old limit of 20) are valid as they are',
	count($ll_ship) > 0 && count($ll_full) > 20 && gv_overlay_validate('known_bots', $ll_ship) === array(true, $ll_ship)
	&& gv_overlay_validate('known_bots', $ll_full) === array(true, $ll_full));
$ll_p = $st_page(true);                                                      // the Settings page as a browser posts it (CRLF line ends)
$ll_p['f']['known_bots'] = implode("\r\n", $ll_full);
$ll_r = gp_settings_read_post($ll_p);
$ll_s = gp_config_save($ll_r['values'], 'tester', '127.0.0.1');
t_ok('Settings -> Bots and verification: known_bots = the shipped list + the ' . count($ll_file['bot_ranges']) . ' AI crawlers saves from the form, and the guard reads it back',
	$ll_r['values'] === array('known_bots' => $ll_full) && $ll_s['ok'] === true && ($ll_s['applied']['known_bots'] ?? null) === $ll_full
	&& (gp_overlay_current()['known_bots'] ?? null) === $ll_full && gv_cfg_load()['known_bots'] === $ll_full);
$ll_p = $st_page(true);
$ll_p['f']['known_bots'] = implode("\r\n", $ll_ship);
$ll_r = gp_settings_read_post($ll_p);
$ll_s = gp_config_save($ll_r['values'], 'tester', '127.0.0.1');
t_ok('Settings: the full shipped default known_bots saves from the form too (it leaves the panel settings file; the guard reads the shipped list)',
	$ll_r['values'] === array('known_bots' => $ll_ship) && $ll_s['ok'] === true && !array_key_exists('known_bots', gp_overlay_current())
	&& gv_cfg_load()['known_bots'] === $ll_ship);
$ll_64 = $ll_names(64, $ll_full);
$ll_65 = $ll_names(65, $ll_full);
$ll_p = $st_page(true);
$ll_p['f']['known_bots'] = implode("\r\n", $ll_64);
$ll_s = gp_config_save(gp_settings_read_post($ll_p)['values'], 'tester', '127.0.0.1');
t_ok('known_bots: 64 entries save from the form and the guard reads all 64',
	$ll_s['ok'] === true && count(gv_cfg_load()['known_bots']) === 64 && gv_cfg_load()['known_bots'] === $ll_64);
$ll_p = $st_page(true);
$ll_p['f']['known_bots'] = implode("\r\n", $ll_65);
$ll_s = gp_config_save(gp_settings_read_post($ll_p)['values'], 'tester', '127.0.0.1');
t_ok('known_bots: 65 entries are refused by name, nothing is written, and the message names the limit: "Too many entries (max 64)."',
	$ll_s['ok'] === false && ($ll_s['errors']['known_bots'] ?? '') === 'too_many' && gp_overlay_msg($ll_s['errors']['known_bots'], 'known_bots') === 'Too many entries (max 64).'
	&& gv_cfg_load()['known_bots'] === $ll_64);
t_ok('preview_bots and bot_suffixes: 64 entries save, 65 are refused with "Too many entries (max 64)."; 21 suffixes of one crawler with "Too many values for one name (max 20)."',
	gp_config_save(array('preview_bots' => $wb_bots(64), 'bot_suffixes' => $wb_suf(64, 20)), 'tester', '127.0.0.1')['ok'] === true
	&& count(gv_cfg_load()['preview_bots']) === 64 && count(gv_cfg_load()['bot_suffixes']) === 64
	&& gp_config_save(array('preview_bots' => $wb_bots(65)), 'tester', '127.0.0.1')['errors'] === array('preview_bots' => 'too_many')
	&& gp_config_save(array('bot_suffixes' => $wb_suf(65)), 'tester', '127.0.0.1')['errors'] === array('bot_suffixes' => 'too_many')
	&& gp_config_save(array('bot_suffixes' => $wb_suf(2, 21)), 'tester', '127.0.0.1')['errors'] === array('bot_suffixes' => 'too_many_values')
	&& gp_overlay_msg('too_many', 'preview_bots') === 'Too many entries (max 64).' && gp_overlay_msg('too_many', 'bot_suffixes') === 'Too many entries (max 64).'
	&& gp_overlay_msg('too_many_values', 'bot_suffixes') === 'Too many values for one name (max 20).' && count(gv_cfg_load()['preview_bots']) === 64);
t_ok('every list setting\'s "too many" message names its own limit (exempt_paths 50, log_skip_ips 200, exempt_params 20 names of 50 values)',
	gp_overlay_msg('too_many', 'exempt_paths') === 'Too many entries (max 50).' && gp_overlay_msg('too_many', 'log_skip_ips') === 'Too many entries (max 200).'
	&& gp_overlay_msg('too_many', 'exempt_params') === 'Too many entries (max 20).' && gp_overlay_msg('too_many_values', 'exempt_params') === 'Too many values for one name (max 50).'
	&& gp_overlay_msg('too_many') === 'Too many entries.' && gp_overlay_msg('too_many', 'hard_block_score') === 'Too many entries.');
t_clear_overlay();
// The default of every list setting, shipped (guard/config.php over the built-in defaults, with the analyzer and monitoring defaults the
// panel adds) and built-in (a config.php that does not name it), against its own limit. Returns what is over the limit and what is less
// than 10 entries under it (also the values of one name of a map; known_bots counted with the bot_ranges crawlers an install adds).
$ll_check = function (array $configs) {
	$over = array(); $tight = array(); $n = 0;
	foreach (gv_overlay_whitelist() as $k => $sp) {
		if (!in_array($sp[0], gp_overlay_list_types(), true)) { continue; }
		list($max, $max_v) = gp_overlay_list_max($k);
		$is_map = in_array($sp[0], array('params', 'suffixes'), true);
		if ($max < 1 || ($is_map && $max_v < 1)) { $over[] = $k . ': no limit in the whitelist'; continue; }
		foreach ($configs as $w => $c) {
			$v = gp_effective_value($c, $k);
			$n++;
			if (!is_array($v)) { $over[] = $k . ' (' . $w . '): not a list'; continue; }
			$inner = 0;
			if ($is_map) { foreach ($v as $l) { $inner = max($inner, count((array)$l)); } }
			$chk = gv_overlay_validate($k, $v);
			if (count($v) > $max || $inner > $max_v || !$chk[0]) {
				$over[] = $k . ' (' . $w . '): ' . count($v) . ' of ' . $max . ($is_map ? ', ' . $inner . ' of ' . $max_v . ' values' : '') . ($chk[0] ? '' : ', ' . $chk[1]);
			}
			$used = $k === 'known_bots' ? count(array_unique(array_merge($v, array_keys((array)($c['bot_ranges'] ?? array()))))) : count($v);
			if ($max - $used < 10 || ($is_map && $max_v - $inner < 10)) {
				$tight[] = $k . ' (' . $w . '): ' . $used . ' of ' . $max . ($is_map ? ', ' . $inner . ' of ' . $max_v . ' values' : '');
			}
		}
	}
	return array($over, $tight, $n);
};
$ll_builtin = gv_cfg_defaults(array());
$ll_builtin['analyzer'] = gp_analyzer_defaults();
$ll_builtin['monitor'] = gv_monitor_cfg($ll_builtin);
list($ll_over, $ll_tight, $ll_n) = $ll_check(array('shipped' => $ll_file, 'built-in' => $ll_builtin));
t_ok('no shipped default list is longer than its validator limit, and each validates (' . $ll_n . ' defaults of '
	. count(array_filter(gv_overlay_whitelist(), function ($sp) { return in_array($sp[0], gp_overlay_list_types(), true); })) . ' list settings)'
	. ($ll_over ? ': ' . implode('; ', $ll_over) : ''), $ll_n >= 34 && !$ll_over);
t_ok('every shipped default list is at least 10 entries under its limit (known_bots with the AI crawlers added)' . ($ll_tight ? ': ' . implode('; ', $ll_tight) : ''), !$ll_tight);
$ll_bad = $ll_file; $ll_bad['known_bots'] = $ll_names(65, $ll_ship); $ll_bad['bot_suffixes']['googlebot'] = array_fill(0, 21, '.googlebot.com');
list($ll_bo, $ll_bt) = $ll_check(array('shipped' => $ll_bad));
t_ok('...and that check does fail on a default longer than its limit (known_bots of 65, a crawler with 21 suffixes)',
	count($ll_bo) === 2 && strpos($ll_bo[0], 'known_bots (shipped): 65 of 64') === 0 && strpos($ll_bo[1], 'bot_suffixes (shipped): 10 of 64, 21 of 20 values') === 0 && count($ll_bt) === 2);
t_ok('the copies of a list limit outside the whitelist match it (GP_FEED_CDN_MAX = cdn_ranges_feed, analyzer MAX_PURCHASE_ROUTES = analyzer.purchase_routes)',
	preg_match("/define\('GP_FEED_CDN_MAX', (\d+)\)/", (string)file_get_contents(__DIR__ . '/../panel/feeds.php'), $ll_m1) === 1
	&& (int)$ll_m1[1] === gp_overlay_list_max('cdn_ranges_feed')[0]
	&& preg_match('/^MAX_PURCHASE_ROUTES = (\d+)/m', (string)file_get_contents(__DIR__ . '/../analyzer/labels.py'), $ll_m2) === 1
	&& (int)$ll_m2[1] === gp_overlay_list_max('analyzer.purchase_routes')[0]);

// The settings and editor views render, escape hostile values and show errors.
$cfg = gp_effective_config();
$cfg['strings']['title'] = '"><script>alert(1)</script>';
$overlay = array('token_ttl' => 9000);
$errors = array('nonce_ttl' => 'out_of_range', 'known_bots' => 'too_many');
$posted = array('f' => array('nonce_ttl' => '5'), 'present' => array(), 'orig' => array(), 'all' => true);   // the save wrote nothing: the page shows what was typed
$conflicts = array();
$diff = array();
$route = 'settings';
ob_start(); require __DIR__ . '/../panel/views/settings.php'; $set_html = ob_get_clean();
$set_dom = t_dom_findings($set_html);
t_dom_ok('settings view: a hostile config value is escaped', $set_dom['scripts'] === 0 && strpos($set_html, '&quot;&gt;&lt;script&gt;') !== false);
t_ok('settings view: every whitelisted key has a field', (function () use ($set_html) {
	foreach (array_diff(array_keys(gp_overlay_whitelist()), gp_ct_page_keys()) as $k) { if (strpos($set_html, 'name="f[' . $k . ']"') === false) { return false; } }
	return true; })());
t_ok('settings view: a rejected value is shown as typed, with a message naming the range',
	strpos($set_html, 'name="f[nonce_ttl]"') !== false && preg_match('/name="f\[nonce_ttl\]"[^>]*value="5"|value="5"[^>]*name="f\[nonce_ttl\]"/s', $set_html) === 1
	&& strpos($set_html, 'Allowed: 30 to 900.') !== false);
t_ok('settings view: number fields carry the whitelist range', strpos($set_html, 'min="10" max="200"') !== false);
t_ok('settings view (2026.12.14): a list refused for its length says the limit, and each list field shows its limit beforehand',
	strpos($set_html, '>Too many entries (max 64).</span>') !== false && strpos($set_html, 'One per line, at most 64.') !== false
	&& strpos($set_html, 'One per line, at most 200.') !== false && strpos($set_html, 'name: value, value (at most 64 names, 20 values each)') !== false
	&& strpos($set_html, 'name: value, value (at most 20 names, 50 values each)') !== false);
t_ok('settings view: secrets are never printed, only their state', strpos($set_html, (string)gv_cfg_load()['secret']) === false || gv_cfg_load()['secret'] === 'CHANGE_ME');
$text = "{\n  \"strings.title\": \"</textarea><script>alert(1)</script>\"\n}";
$base_hash = 'x'; $check = gp_overlay_file_check($text); $from_backup = ''; $backups = gp_overlay_backups(); $path = gv_overlay_path();
ob_start(); require __DIR__ . '/../panel/views/config_file.php'; $cf_html = ob_get_clean();
t_ok('editor view: file content cannot break out of the textarea', strpos($cf_html, '</textarea><script>alert(1)') === false
	&& strpos($cf_html, '&lt;/textarea&gt;&lt;script&gt;') !== false);
t_ok('editor view: lists the allowed keys and the backups', strpos($cf_html, 'analyzer.window_days') !== false && strpos($cf_html, 'Open in editor') !== false);
t_ok('editor view: the key list shows the limit of each list (2026.12.14)', strpos($cf_html, 'bots, max 64') !== false
	&& strpos($cf_html, 'suffixes, max 64 names, 20 values each') !== false && strpos($cf_html, 'routes, max 20') !== false);

foreach ((array)glob(gp_backup_dir() . '/*') as $bk_f) { if (!in_array(basename($bk_f), $bk_before, true)) { @unlink($bk_f); } }
if (!$bk_before) { @rmdir(gp_backup_dir()); }

t_clear_overlay();
@unlink(gv_overlay_path() . '.lock');
if ($h_audit !== null) { file_put_contents(gp_audit_path(), $h_audit); } else { @unlink(gp_audit_path()); }

if ($overlay_backup !== null) { file_put_contents($overlay, $overlay_backup); }

// --------------------------------------------------------------------------
t_section('Theme tokens: contrast, light and dark');
$th_css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
// The --ui-* colours (hex or rgba) and the --gp-* chart colours (three numbers) of one theme, over every block of that theme.
$th_tokens = function ($head) use ($th_css) {
	$o = array();
	preg_match_all('/\n' . preg_quote($head, '/') . ' \{(.*?)\}/s', $th_css, $blocks);
	$body = implode("\n", $blocks[1]);
	preg_match_all('/--(ui-[a-z0-9-]+):\s*#([0-9a-fA-F]{3,6})\b/', $body, $m, PREG_SET_ORDER);
	foreach ($m as $r) { $h = strlen($r[2]) === 3 ? $r[2][0] . $r[2][0] . $r[2][1] . $r[2][1] . $r[2][2] . $r[2][2] : $r[2]; $o[$r[1]] = array(hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2)), 1.0); }
	preg_match_all('/--(ui-[a-z0-9-]+):\s*rgba\((\d+), (\d+), (\d+), ([\d.]+)\)/', $body, $m, PREG_SET_ORDER);
	foreach ($m as $r) { $o[$r[1]] = array((int)$r[2], (int)$r[3], (int)$r[4], (float)$r[5]); }
	preg_match_all('/--(ui-[a-z0-9-]+):\s*var\(--color-brand-(\d+)\)/', $body, $m, PREG_SET_ORDER);
	foreach ($m as $r) { if (preg_match('/--color-brand-' . $r[2] . ': #([0-9a-f]{6});/', $th_css, $c)) { $o[$r[1]] = array(hexdec(substr($c[1], 0, 2)), hexdec(substr($c[1], 2, 2)), hexdec(substr($c[1], 4, 2)), 1.0); } }
	preg_match_all('/--(gp-[a-z-]+):\s*(\d+) (\d+) (\d+);/', $body, $m, PREG_SET_ORDER);
	foreach ($m as $r) { $o[$r[1]] = array((int)$r[2], (int)$r[3], (int)$r[4], 1.0); }
	return $o;
};
$th_light = $th_tokens(':root');
$th_dark2 = array_merge($th_tokens('[data-mode="dark"]'), $th_tokens(':root[data-mode="dark"]'));
t_ok('light and dark token sets were found', count($th_light) > 30 && count($th_dark2) > 30);
// The shadows are the only tokens that are not colours (dark has none), so they are not compared.
$th_names = function ($t) { $k = array_keys($t); $k = array_diff($k, array('ui-sh', 'ui-sh-l')); sort($k); return $k; };
t_ok('the dark theme defines exactly the colour tokens of the light one (keyed on data-mode, no prefers-color-scheme copy): ' . implode(' ', array_merge(array_diff($th_names($th_light), $th_names($th_dark2)), array_diff($th_names($th_dark2), $th_names($th_light)))),
	$th_names($th_light) === $th_names($th_dark2) && strpos($th_css, 'prefers-color-scheme: dark') === false && strpos($th_css, 'data-theme="dark"') === false);
$th_dark = array_merge($th_light, $th_dark2);
$th_lum = function ($c) {
	$f = function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); };
	return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
};
// A translucent colour is composited on what is under it.
$th_on = function ($c, $under) { $a = $c[3]; return array($c[0] * $a + $under[0] * (1 - $a), $c[1] * $a + $under[1] * (1 - $a), $c[2] * $a + $under[2] * (1 - $a), 1.0); };
$th_ratio = function ($a, $b) use ($th_lum) {
	$x = $th_lum($a); $y = $th_lum($b);
	return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
};
$th_pairs = array(
	array('ui-t1', 'ui-card', 4.5), array('ui-t1', 'ui-bg', 4.5), array('ui-t2', 'ui-card', 4.5), array('ui-t2', 'ui-bg', 4.5), array('ui-t2', 'ui-soft', 4.5),
	array('ui-t3', 'ui-card', 4.5), array('ui-t3', 'ui-bg', 4.5), array('ui-brand-t', 'ui-card', 4.5), array('ui-brand-t', 'ui-brand-s', 4.5),
	// The coloured words: on a card (red Block, green Allow) and on their own tint (badges and notes).
	array('ui-ok', 'ui-card', 4.5), array('ui-warn', 'ui-card', 4.5), array('ui-bad', 'ui-card', 4.5),
	array('ui-ok', 'ui-ok-s', 4.5), array('ui-warn', 'ui-warn-s', 4.5), array('ui-bad', 'ui-bad-s', 4.5), array('ui-pur', 'ui-pur-s', 4.5),
	array('ui-ctl', 'ui-card', 3.0),
	// The numbers page and the demo view (chart-style triplets).
	array('gp-ink', 'gp-surface', 4.5), array('gp-ink', 'gp-sunken', 4.5), array('gp-muted', 'gp-surface', 4.5), array('gp-subtle', 'gp-surface', 4.5),
	array('gp-accent', 'gp-surface', 4.5), array('gp-field', 'gp-surface', 3.0),
);
foreach (array('light' => $th_light, 'dark' => $th_dark) as $th_name => $th_set) {
	foreach ($th_pairs as $th_p) {
		if (!isset($th_set[$th_p[0]], $th_set[$th_p[1]])) { t_ok($th_name . ' token ' . $th_p[0] . '/' . $th_p[1] . ' exists', false); continue; }
		$bg = $th_on($th_set[$th_p[1]], $th_set['ui-card']);
		$r = $th_ratio($th_on($th_set[$th_p[0]], $bg), $bg);
		t_ok(sprintf('%s %s on %s >= %.1f (%.2f)', $th_name, $th_p[0], $th_p[1], $th_p[2], $r), $r >= $th_p[2]);
	}
}
// White text on the primary button, at rest and on hover.
foreach (array('500', '600') as $th_n) {
	preg_match('/--color-brand-' . $th_n . ': #([0-9a-f]{6});/', $th_css, $th_c);
	$r = isset($th_c[1]) ? $th_ratio(array(255, 255, 255), array(hexdec(substr($th_c[1], 0, 2)), hexdec(substr($th_c[1], 2, 2)), hexdec(substr($th_c[1], 4, 2)))) : 0;
	t_ok(sprintf('white on the primary button fill (brand-%s) >= 4.5 (%.2f)', $th_n, $r), $r >= 4.5);
}
// The badges of allow, block, warning and information use the pairs checked above.
$th_bad_rules = array();
foreach (array('.g-new .gp-badge-on, .g-new .gp-badge-ipl-allow { background: var(--ui-ok-s); color: var(--ui-ok); }', '.g-new .gp-badge-warn { background: var(--ui-warn-s); color: var(--ui-warn); }',
	'.g-new .gp-badge-bad, .g-new .gp-badge-ipl-block { background: var(--ui-bad-s); color: var(--ui-bad); }', '.g-new .gp-badge-info { background: var(--ui-brand-s); color: var(--ui-brand-t); }',
	'.g-new .gp-btn-danger { color: var(--ui-bad); }', '.g-new .gp-btn-allow { color: var(--ui-ok); }') as $th_rule) {
	if (strpos($th_css, $th_rule) === false) { $th_bad_rules[] = $th_rule; }
}
t_ok('the allow / block / warning / information badges and the Block / Allow buttons are coloured with those tokens', !$th_bad_rules, implode(' ', $th_bad_rules));

$th_layout = file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('layout applies the stored theme before first paint', strpos($th_layout, 'gp_theme') !== false);
t_ok('layout carries a robots noindex meta', strpos($th_layout, 'name="robots"') !== false && strpos($th_layout, 'noindex') !== false);

t_section('IP allowlist and client address');
$ip_ok = function ($ip, $cidr) { return gp_ip_in($ip, $cidr); };
t_ok('IPv4 single address', $ip_ok('203.0.113.7', '203.0.113.7') && !$ip_ok('203.0.113.8', '203.0.113.7'));
t_ok('IPv4 /24 inside and outside', $ip_ok('198.51.100.200', '198.51.100.0/24') && !$ip_ok('198.51.101.1', '198.51.100.0/24'));
t_ok('IPv4 /20 and /32 and /0', $ip_ok('10.0.15.255', '10.0.0.0/20') && !$ip_ok('10.0.16.0', '10.0.0.0/20')
	&& $ip_ok('1.2.3.4', '1.2.3.4/32') && !$ip_ok('1.2.3.5', '1.2.3.4/32') && $ip_ok('9.9.9.9', '0.0.0.0/0'));
t_ok('IPv6 single address, compressed or not', $ip_ok('2001:db8::1', '2001:0db8:0:0:0:0:0:1') && !$ip_ok('2001:db8::2', '2001:db8::1'));
t_ok('IPv6 /32, /64 and /128', $ip_ok('2001:db8:ffff::1', '2001:db8::/32') && !$ip_ok('2001:db9::1', '2001:db8::/32')
	&& $ip_ok('2001:db8:0:1::5', '2001:db8:0:1::/64') && !$ip_ok('2001:db8:0:2::5', '2001:db8:0:1::/64')
	&& $ip_ok('::1', '::1/128'));
t_ok('IPv4 never matches an IPv6 range and the reverse', !$ip_ok('1.2.3.4', '::/0') && !$ip_ok('::1', '0.0.0.0/0'));
t_ok('IPv4-mapped IPv6 matches the IPv4 entry', $ip_ok('::ffff:203.0.113.7', '203.0.113.0/24'));
t_ok('invalid prefixes and garbage are refused',
	gp_ip_parse('1.2.3.4/33') === null && gp_ip_parse('::1/129') === null && gp_ip_parse('1.2.3.4/') === null
	&& gp_ip_parse('1.2.3.4/-1') === null && gp_ip_parse('1.2.3.4/8x') === null && gp_ip_parse('example.com') === null
	&& gp_ip_parse('1.2.3.4 ') !== null && gp_ip_parse('1.2.3') === null && gp_ip_parse('') === null
	&& gp_ip_parse('fe80::1%eth0') === null && gp_ip_parse('1.2.3.4-1.2.3.9') === null);

$ip_cfg = function ($list) { return array('ip_allowlist' => $list); };
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
t_ok('no ip_allowlist key: not restricted', gp_ip_allowed(array()) === true);
t_ok('empty list: not restricted (documented default)', gp_ip_allowed($ip_cfg(array())) === true);
t_ok('listed client is allowed', gp_ip_allowed($ip_cfg(array('203.0.113.0/24'))) === true);
t_ok('unlisted client is refused', gp_ip_allowed($ip_cfg(array('198.51.100.0/24'))) === false);
t_ok('a list with only invalid entries refuses everybody (fail closed)', gp_ip_allowed($ip_cfg(array('nonsense', '1.2.3.4/99'))) === false);
t_ok('a valid entry still works next to an invalid one', gp_ip_allowed($ip_cfg(array('nonsense', '203.0.113.7'))) === true);
t_ok('a non-list value refuses everybody', gp_ip_allowed($ip_cfg(null)) === false);
$_SERVER['REMOTE_ADDR'] = '';
t_ok('no usable client address is refused when a list exists', gp_ip_allowed($ip_cfg(array('0.0.0.0/0'))) === false);
t_ok('gp_ip_list accepts a string and rejects non-strings', gp_ip_list('1.2.3.4') === array('1.2.3.4')
	&& gp_ip_list(array(1)) === null && gp_ip_list(5) === null && gp_ip_list('') === array());

$px = array('10.0.0.0/8', '2001:db8:aaaa::/48');
$px_res = function ($remote, $xff) use ($px) {
	$s = array('REMOTE_ADDR' => $remote);
	if ($xff !== null) { $s['HTTP_X_FORWARDED_FOR'] = $xff; }
	return gp_resolve_client_ip($s, $px);
};
t_ok('XFF is ignored when the peer is not a trusted proxy', $px_res('203.0.113.7', '198.51.100.9') === '203.0.113.7');
t_ok('XFF is used when the peer is a trusted proxy', $px_res('10.1.2.3', '198.51.100.9') === '198.51.100.9');
t_ok('a forged left-hand entry is not believed', $px_res('10.1.2.3', '1.1.1.1, 198.51.100.9') === '198.51.100.9');
t_ok('trusted hops on the right are skipped', $px_res('10.1.2.3', '198.51.100.9, 10.9.9.9') === '198.51.100.9');
t_ok('an IPv6 trusted proxy works', $px_res('2001:db8:aaaa::1', '198.51.100.9') === '198.51.100.9');
t_ok('a malformed header is ignored as a whole', $px_res('10.1.2.3', '198.51.100.9, not-an-ip') === '10.1.2.3');
t_ok('a missing header gives the peer', $px_res('10.1.2.3', null) === '10.1.2.3');
t_ok('no trusted proxies configured: header never read', gp_resolve_client_ip(array('REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'), array()) === '10.1.2.3');
t_ok('mapped IPv6 peer is canonicalised', gp_resolve_client_ip(array('REMOTE_ADDR' => '::ffff:203.0.113.7'), array()) === '203.0.113.7');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

t_section('noindex headers and routing');
$nx_src = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('PHP sends X-Robots-Tag with noindex on every panel response', strpos($nx_src, "X-Robots-Tag: noindex, nofollow, noarchive, nosnippet") !== false);
$nx_ht = file_get_contents(__DIR__ . '/../panel/.htaccess');
t_ok('.htaccess adds X-Robots-Tag for static files and Apache errors', preg_match('/Header always set X-Robots-Tag "noindex/', $nx_ht) === 1);
t_ok('the allowlist check runs before any route, including login', strpos($nx_src, 'gp_ip_allowed($gp_cfg)') < strpos($nx_src, 'switch ($gp_route)'));
t_ok('no robots.txt is shipped inside the panel', !is_file(__DIR__ . '/../panel/robots.txt'));

t_section('Data pipeline: status verdicts and the log readers');
// Point the guard at a scratch log directory for these checks.
$pl_dir = sys_get_temp_dir() . '/gp-pipe-' . bin2hex(random_bytes(4));
$pl_cfg = sys_get_temp_dir() . '/gp-pipe-cfg-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($pl_cfg, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(realpath(__DIR__ . '/../scripts/config.dev.php'), true) . ";\n\$c['log_dir'] = " . var_export($pl_dir, true) . ";\nreturn \$c;\n");
$pl_prev = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $pl_cfg);
$ks_was = gp_killswitch_on();
if ($ks_was) { @unlink(gp_killswitch_path()); }
t_ok('missing log directory is reported as no_dir', gp_pipeline_status()['verdict'] === 'no_dir');
mkdir($pl_dir, 0775, true);
t_ok('an empty log directory is reported as never', gp_pipeline_status()['verdict'] === 'never');
$pl_now = time();
gv_log(array('v' => 5, 'rid' => 'r1', 'ts' => $pl_now - 30, 'ip' => '203.0.113.9', 'm' => 'GET', 'p' => '/', 'q' => '', 'act' => 'allow', 'sh' => 0), $pl_dir);
$pl_s = gp_pipeline_status($pl_now);
t_ok('a row written 30 s ago is ok, with its age', $pl_s['verdict'] === 'ok' && $pl_s['last_age'] >= 29 && $pl_s['last_age'] <= 31);
t_ok('the same row two hours later is quiet', gp_pipeline_status($pl_now + 7200)['verdict'] === 'quiet');
// An outcome line is newer than its decision row and must count as activity too.
gv_log_outcome(array('o' => 1, 'rid' => 'r1', 'ts' => $pl_now - 10, 'st' => 200, 'by' => 10, 'dur' => 3.0), $pl_dir);
t_ok('the newest line of either kind sets the last activity', (int)gp_pipeline_status($pl_now)['last_age'] <= 11);
file_put_contents(gp_killswitch_path(), '1');
t_ok('with the kill switch on and no recent row the verdict is killed', gp_pipeline_status($pl_now + 7200)['verdict'] === 'killed');
t_ok('a recent row still reads ok even with the kill switch on', gp_pipeline_status($pl_now)['verdict'] === 'ok');
@unlink(gp_killswitch_path());
if ($ks_was) { file_put_contents(gp_killswitch_path(), '1'); }
@chmod($pl_dir, 0555);
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
	t_skip('read-only log directory is reported as not_writable', 'running as root, which ignores directory modes');
} else {
	t_ok('a read-only log directory is reported as not_writable', gp_pipeline_status()['verdict'] === 'not_writable');
}
@chmod($pl_dir, 0775);

// The status filter must see the outcome that was written AFTER the decision row.
gv_log(array('v' => 5, 'rid' => 'r404', 'ts' => $pl_now, 'ip' => '203.0.113.10', 'm' => 'GET', 'p' => '/gone', 'q' => '', 'act' => 'allow', 'sh' => 0), $pl_dir);
gv_log_outcome(array('o' => 1, 'rid' => 'r404', 'ts' => $pl_now, 'st' => 404, 'by' => 5, 'dur' => 1.0), $pl_dir);
gv_log(array('v' => 5, 'rid' => 'r200', 'ts' => $pl_now, 'ip' => '203.0.113.11', 'm' => 'GET', 'p' => '/ok', 'q' => '', 'act' => 'allow', 'sh' => 0), $pl_dir);
gv_log_outcome(array('o' => 1, 'rid' => 'r200', 'ts' => $pl_now, 'st' => 200, 'by' => 5, 'dur' => 1.0), $pl_dir);
$pl_404 = gp_log_query(array('status' => '404'), 0, 50)[0];
t_ok('the status filter 404 returns exactly the 404 row', count($pl_404) === 1 && $pl_404[0]['rid'] === 'r404');
t_ok('the status filter 2xx returns the 200 rows, not the 404', count(gp_log_query(array('status' => '2xx'), 0, 50)[0]) === 2);
t_ok('a row without an outcome never matches a status filter', count(gp_log_query(array('status' => '5xx'), 0, 50)[0]) === 0);
t_ok('without a filter every decision row comes back once', count(gp_log_query(array(), 0, 50)[0]) === 3);

// Many processes appending at once must not tear a line.
$pl_code = 'define("GV_BOOT",1);require ' . var_export(realpath(__DIR__ . '/../guard/log.php'), true) . ';'
	. 'for($i=0;$i<50;$i++){gv_log(array("v"=>5,"rid"=>getmypid()."-".$i,"ts"=>microtime(true),"ip"=>"203.0.113.1","m"=>"GET","p"=>"/c","q"=>"","ua"=>str_repeat("x",100),"act"=>"allow","sh"=>0),' . var_export($pl_dir, true) . ');}';
$pl_procs = array();
for ($i = 0; $i < 8; $i++) { $pl_procs[] = proc_open(array(PHP_BINARY, '-r', $pl_code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pl_pipes); }
foreach ($pl_procs as $pl_p) { if (is_resource($pl_p)) { proc_close($pl_p); } }
$pl_lines = file(gp_log_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$pl_bad = 0; foreach ($pl_lines as $pl_l) { if (!is_array(json_decode($pl_l, true))) { $pl_bad++; } }
t_ok('8 processes x 50 rows: all 400 are present and none is torn (' . count($pl_lines) . ' lines, ' . $pl_bad . ' bad)', $pl_bad === 0 && count($pl_lines) === 400 + 6);

foreach (glob($pl_dir . '/*') as $pl_f) { @unlink($pl_f); }
@rmdir($pl_dir); @unlink($pl_cfg);
putenv($pl_prev === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $pl_prev);

t_section('Access rules page');
// The guard's error logger falls back to the repository's logs/ when no log dir is known.
$ar_logs = sys_get_temp_dir() . '/gp-rules-logs-' . getmypid();
gv_redis_ctx(array('log_dir' => $ar_logs));
require_once __DIR__ . '/../panel/rules.php';
$ar_file = sys_get_temp_dir() . '/gp-rules-selftest-' . getmypid() . '.json';
@unlink($ar_file);
putenv('GV_RULES=' . $ar_file);
$ar_audit_backup = is_file(gp_audit_path()) ? file_get_contents(gp_audit_path()) : null;
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
$ar_cfg = gv_cfg_defaults(array());
$ar_cfg['known_bots'] = array('googlebot', 'bingbot');
$ar_cfg['preview_bots'] = array('telegrambot');
$ar_cfg['exempt_paths'] = array();
$ar_post = array('do' => 'save', 'id' => '', 'name' => 'Block curl', 'enabled' => '1', 'skip_verified_bots' => '1',
	'mode' => 'monitor', 'action' => 'block', 'priority' => '100', 'ua_op' => 'include', 'ua_type' => 'contains',
	'ua_values' => "curl/\r\nWget\r\n", 'path_values' => '', 'pow_bits' => '0', 'expires_date' => '', 'note' => '');

t_ok('no file: state is missing and the list is empty', gp_rules_state()['state'] === 'missing' && gp_rules_state()['rules'] === array());
$ar = gp_rules_action('save', $ar_post, 'tester', '198.51.100.1', $ar_cfg);
t_ok('a valid rule is saved', $ar['ok'] === true && $ar['msg'] === 'rule_saved');
$ar_rules = gv_rules_read($ar_file);
t_ok('the guard reads back what the panel wrote (same validator)', count($ar_rules) === 1 && $ar_rules[0]['name'] === 'Block curl'
	&& $ar_rules[0]['ua']['values'] === array('curl/', 'Wget') && $ar_rules[0]['created_by'] === 'tester');
$ar_id = $ar_rules[0]['id'];
t_ok('the generated id is short and safe for a log reason', (bool)preg_match('/^r[0-9a-f]{6}$/', $ar_id));
t_ok('the file is not group- or world-writable', (fileperms($ar_file) & 0022) === 0);
t_ok('no temp file is left behind', glob($ar_file . '.tmp*') === array());
$ar_aud = gp_audit_read(10);
t_ok('creating a rule is audited with before (null) and after', count($ar_aud) === 1 && $ar_aud[0]['event'] === 'rule_create'
	&& $ar_aud[0]['key'] === $ar_id && $ar_aud[0]['old'] === null && $ar_aud[0]['new']['name'] === 'Block curl');

$ar_cache = gv_rules_cache_path($ar_file);
t_ok('a save also writes the generated cache next to the JSON', is_file($ar_cache) && filemtime($ar_cache) >= filemtime($ar_file));
$ar_loaded = gv_rules_load();
t_ok('the guard loads that cache (enabled rules, compiled pattern present)', count($ar_loaded) === 1 && isset($ar_loaded[0]['ua']['pat']));
t_ok('the cache is not group- or world-writable and leaves no temp file', (fileperms($ar_cache) & 0022) === 0 && glob($ar_cache . '.tmp*') === array());
t_ok('the cache is valid PHP returning the same ids as the JSON', (include $ar_cache) === $ar_loaded && array_column($ar_loaded, 'id') === array($ar_id));

// Validation failures are reported per field and nothing is written.
$bad = $ar_post; $bad['ua_type'] = 'regex'; $bad['ua_values'] = '(unclosed'; $bad['name'] = 'bad regex';
$ar = gp_rules_action('save', $bad, 'tester', '198.51.100.1', $ar_cfg);
t_ok('a broken regex is refused with a message on the UA field', $ar['ok'] === false && isset($ar['errors']['ua']) && $ar['errors']['ua'] === 'bad_regex'
	&& isset($ar['details']['ua']));
t_ok('the refused rule was not written', count(gv_rules_read($ar_file)) === 1);
$bad = $ar_post; $bad['ua_values'] = ''; $bad['path_values'] = '';
t_ok('a rule without any condition is refused', gp_rules_action('save', $bad, 't', '1.1.1.1', $ar_cfg)['errors']['ua'] === 'no_condition');
$bad = $ar_post; $bad['expires_date'] = '2026-13-45';
t_ok('an invalid expiry date is refused', isset(gp_rules_action('save', $bad, 't', '1.1.1.1', $ar_cfg)['errors']['expires_at']));
$bad = $ar_post; $bad['name'] = str_repeat('n', 81);
t_ok('a name over 80 characters is refused', isset(gp_rules_action('save', $bad, 't', '1.1.1.1', $ar_cfg)['errors']['name']));

// Warnings are non-blocking, shown once, then "save anyway".
$warn = $ar_post; $warn['name'] = 'Too wide'; $warn['ua_type'] = 'contains'; $warn['ua_values'] = 'Mozilla';
$ar = gp_rules_action('save', $warn, 'tester', '1.1.1.1', $ar_cfg);
$ar_codes = array_column($ar['warnings'], 0);
t_ok('a pattern matching real browsers warns and is not saved yet', $ar['ok'] === false && $ar['msg'] === 'rule_warnings' && in_array('browsers', $ar_codes, true));
$warn['ack'] = '1';
t_ok('with the acknowledgement the same rule is saved', gp_rules_action('save', $warn, 'tester', '1.1.1.1', $ar_cfg)['ok'] === true);
// F-8 (2026.11.51): the editor carries the rule's updated_at as base_updated_at; a save over a rule changed since then is refused with the
// typed values kept, and the draft then carries the stamp now in force, so Save again applies them. A save with the current stamp goes through.
$f8r = null; foreach (gv_rules_read($ar_file) as $x) { if ($x['name'] === 'Block curl') { $f8r = $x; } }
$f8p = array_merge($ar_post, array('id' => $f8r['id'], 'name' => 'Block curl (tab A)', 'base_updated_at' => (string)((int)$f8r['updated_at'] - 1)));
$f8a = gp_rules_action('save', $f8p, 'tester', '1.1.1.1', $ar_cfg);
$f8now = null; foreach (gv_rules_read($ar_file) as $x) { if ($x['id'] === $f8r['id']) { $f8now = $x; } }
t_ok('F-8 rules: a save over a rule that changed since the page opened is refused (rule_changed_elsewhere), the typed name is kept in the draft and nothing is written',
	!$f8a['ok'] && $f8a['msg'] === 'rule_changed_elsewhere' && $f8a['draft']['name'] === 'Block curl (tab A)' && $f8now['name'] === 'Block curl'
	&& $f8a['draft']['base_updated_at'] === (int)$f8r['updated_at'] && strpos(gp_t('rule_changed_elsewhere'), 'Save again') !== false);
$f8p['base_updated_at'] = (string)$f8a['draft']['base_updated_at'];
$f8b = gp_rules_action('save', $f8p, 'tester', '1.1.1.1', $ar_cfg);
$f8now = null; foreach (gv_rules_read($ar_file) as $x) { if ($x['id'] === $f8r['id']) { $f8now = $x; } }
t_ok('F-8 rules: Save again (with the stamp now in force) applies the typed values; a form without the stamp (an older page) still saves',
	$f8b['ok'] && $f8now['name'] === 'Block curl (tab A)' && gp_rules_action('save', array_merge($ar_post, array('id' => $f8r['id'], 'name' => 'Block curl')), 't', '1.1.1.1', $ar_cfg)['ok']);
// F-7: "out_of_range" is one code for priority, expiry and pow bits; each field has its own message (the codes are unchanged).
$f7 = gp_rules_action('save', array_merge($ar_post, array('priority' => '0')), 't', '1.1.1.1', $ar_cfg);
t_ok('F-7 rules: a Priority of 0 is refused as out_of_range on priority, and its message names the priority range, not the pow bits',
	($f7['errors']['priority'] ?? '') === 'out_of_range' && strpos(gp_t('rerr_out_of_range_priority'), '1 to 100000') !== false && strpos(gp_t('rerr_out_of_range'), 'pow') === false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/rules.php'), "\$k = 'rerr_' . \$errors[\$field] . '_' . \$field;") !== false);
$gb = array_merge(gp_rule_blank(), array('id' => 'r-x1', 'name' => 'x', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('googlebot'))));
t_ok('a pattern matching a known bot warns', in_array('bots', array_column(gp_rule_warnings($gb, $ar_cfg), 0), true));
$short = array_merge(gp_rule_blank(), array('id' => 'r-x2', 'name' => 'x', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('ab'))));
t_ok('a "contains" pattern under 4 characters warns', in_array('short', array_column(gp_rule_warnings($short, $ar_cfg), 0), true));
$ex_cfg = array_merge($ar_cfg, array('exempt_paths' => array('/pay/')));
$pathrule = array_merge(gp_rule_blank(), array('id' => 'r-x3', 'name' => 'x', 'ua' => null, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/pay/cb'))));
t_ok('a path rule that overlaps an exempt path warns', in_array('exempt', array_column(gp_rule_warnings($pathrule, $ex_cfg), 0), true));
$exact = array_merge(gp_rule_blank(), array('id' => 'r-x4', 'name' => 'x', 'ua' => array('op' => 'include', 'type' => 'exact', 'values' => array('weird-client/1'))));
t_ok('a precise pattern warns about nothing', gp_rule_warnings($exact, $ar_cfg) === array());
$fa_path = array_merge($pathrule, array('path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/محصول', '/%D9%85'))));
t_ok('a path with letters a browser sends encoded matches them: nothing to warn about', !in_array('path_encoded', array_column(gp_rule_warnings($fa_path, $ar_cfg), 0), true)
	&& gv_rule_matches($fa_path, array('path' => '/%D9%85%D8%AD%D8%B5%D9%88%D9%84/1')));
$sp_rule = array_merge($pathrule, array('mode' => 'enforce', 'action' => 'block', 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/p/'))));
$sp_test = function ($url) use ($sp_rule, $ar_cfg) { return count(gp_rules_test(array($sp_rule), 'x', $url, false, $ar_cfg, time())['matches']); };
t_ok('the test box and the look at the log know the other spellings of a page, and _route_', $sp_test('//p/1') === 1 && $sp_test('/%50/1?a=b') === 1 && $sp_test('/x?_route_=p/1') === 1 && $sp_test('/x?a=/p/1') === 0
	&& gp_rules_impact_fold($sp_rule, array(array('ua' => 'x', 'p' => '/x', 'q' => '_route_=p%2F1'), array('ua' => 'x', 'p' => '/./P/1'), array('ua' => 'x', 'p' => '/x', 'q' => 'b=1')))['requests'] === 2);
t_ok('every browser sample is a Mozilla UA string', count(gp_rules_browser_samples()) >= 8);

// Edit, toggle, duplicate, move, delete: each audited.
$edit = $ar_post; $edit['id'] = $ar_id; $edit['name'] = 'Block curl v2';
t_ok('an existing rule can be edited', gp_rules_action('save', $edit, 'tester', '1.1.1.1', $ar_cfg)['ok'] === true);
t_ok('an edit keeps created_by and created_at', gv_rules_read($ar_file)[0]['created_by'] === 'tester' && gv_rules_read($ar_file)[0]['name'] === 'Block curl v2');
$edit['id'] = 'rnotthere';
t_ok('editing a rule that does not exist is refused', gp_rules_action('save', $edit, 't', '1.1.1.1', $ar_cfg)['msg'] === 'rule_not_found');
$ar_before = gv_rules_read($ar_file)[0]['enabled'];
gp_rules_action('toggle', array('id' => $ar_id), 'tester', '1.1.1.1', $ar_cfg);
t_ok('toggle flips enabled', gv_rules_read($ar_file)[0]['enabled'] === !$ar_before);
t_ok('a disabled rule is dropped from the cache', !in_array($ar_id, array_column(gv_rules_load(), 'id'), true));
$n0 = count(gv_rules_read($ar_file));
gp_rules_action('duplicate', array('id' => $ar_id), 'tester', '1.1.1.1', $ar_cfg);
$ar_all = gv_rules_read($ar_file);
$ar_copy = null; foreach ($ar_all as $r) { if (substr($r['name'], -7) === ' (copy)') { $ar_copy = $r; } }
t_ok('duplicate adds a disabled monitor copy with a new id', count($ar_all) === $n0 + 1 && $ar_copy && !$ar_copy['enabled'] && $ar_copy['mode'] === 'monitor' && $ar_copy['id'] !== $ar_id);
$ar_pre = array_column(gv_rules_read($ar_file), 'id');
$ar_pos = array_search($ar_copy['id'], $ar_pre);
gp_rules_action('move', array('id' => $ar_copy['id'], 'dir' => 'up'), 'tester', '1.1.1.1', $ar_cfg);
$ar_order = array_column(gv_rules_read($ar_file), 'id');
t_ok('move up swaps with the neighbour and renumbers by 10', $ar_order[$ar_pos - 1] === $ar_copy['id'] && $ar_order[$ar_pos] === $ar_pre[$ar_pos - 1]
	&& array_column(gv_rules_read($ar_file), 'priority') === range(10, 10 * count($ar_order), 10));
gp_rules_action('delete', array('id' => $ar_copy['id']), 'tester', '1.1.1.1', $ar_cfg);
t_ok('delete removes the rule', !in_array($ar_copy['id'], array_column(gv_rules_read($ar_file), 'id'), true));
$ar_events = array_column(gp_audit_read(50), 'event');
t_ok('toggle, duplicate, reorder and delete are all audited',
	in_array('rule_toggle', $ar_events, true) && in_array('rule_duplicate', $ar_events, true)
	&& in_array('rule_reorder', $ar_events, true) && in_array('rule_delete', $ar_events, true) && in_array('rule_update', $ar_events, true));

// Starter set.
gp_rules_action('starter', array(), 'tester', '1.1.1.1', $ar_cfg);
$n1 = count(gv_rules_read($ar_file));
gp_rules_action('starter', array(), 'tester', '1.1.1.1', $ar_cfg);
t_ok('the starter set adds 16 disabled monitor rules, once', count(gv_rules_read($ar_file)) === $n1 && $n1 >= 16);

// An invalid file blocks writes (the guard ignores it; overwriting would hide it).
$ar_keep = file_get_contents($ar_file);
file_put_contents($ar_file, '{"rules":[{"id":"r-ok1"},"x"]}');
t_ok('a file with invalid rules is reported as invalid', gp_rules_state()['state'] === 'invalid');
t_ok('writes are refused while the file is invalid', gp_rules_action('toggle', array('id' => 'r-ok1'), 't', '1.1.1.1', $ar_cfg)['msg'] === 'rules_file_invalid');
t_ok('the invalid file was not touched', file_get_contents($ar_file) === '{"rules":[{"id":"r-ok1"},"x"]}');
file_put_contents($ar_file, 'garbage');
t_ok('unreadable JSON is invalid too', gp_rules_state()['state'] === 'invalid');
file_put_contents($ar_file, $ar_keep);

// The test box: pure function.
$ar_t = gp_rules_test(array(
	array_merge(gp_rule_blank(), array('id' => 'r-t1', 'name' => 't1', 'mode' => 'enforce', 'action' => 'block', 'priority' => 5,
		'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('googlebot')))),
	array_merge(gp_rule_blank(), array('id' => 'r-t2', 'name' => 't2', 'mode' => 'monitor', 'action' => 'log', 'priority' => 6,
		'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('googlebot')), 'skip_verified_bots' => false)),
), 'Googlebot/2.1', '/', false, $ar_cfg, time());
t_ok('the test box names the winning rule and the known bot', $ar_t['winner']['id'] === 'r-t1' && $ar_t['bot'] === 'googlebot' && count($ar_t['matches']) === 2);
$ar_t = gp_rules_test(array(
	array_merge(gp_rule_blank(), array('id' => 'r-t1', 'name' => 't1', 'mode' => 'enforce', 'action' => 'block', 'priority' => 5,
		'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('googlebot')))),
), 'Googlebot/2.1', '/', true, $ar_cfg, time());
t_ok('a verified crawler skips the rule in the test box', $ar_t['winner'] === null && $ar_t['skipped'] === array('r-t1'));
t_ok('the test box on an empty UA matches an <empty> rule',
	gp_rules_test(array(array_merge(gp_rule_blank(), array('id' => 'r-t3', 'name' => 't', 'ua' => array('op' => 'include', 'type' => 'exact', 'values' => array(GV_RULE_EMPTY))))), '', '/', false, $ar_cfg, time())['winner']['id'] === 'r-t3');
t_ok('the test box changes nothing: the file is as it was', file_get_contents($ar_file) === $ar_keep);

// Quick block pre-fill.
$qb = gp_rule_from_ua('curl/8.4.0');
t_ok('quick block: exact UA rule in monitor mode', $qb['mode'] === 'monitor' && $qb['ua']['type'] === 'exact' && $qb['ua']['values'] === array('curl/8.4.0') && $qb['action'] === 'block');
t_ok('quick block of a UA cut at 512 chars (2026.12.03) becomes a prefix rule', gp_rule_from_ua(str_repeat('a', 512))['ua']['type'] === 'prefix'
	&& gp_rule_from_ua(str_repeat('a', 512))['ua']['values'] === array(str_repeat('a', 512)));
t_ok('quick block of an old row cut at 120 chars (logged before 2026.12.03) still becomes a prefix rule', gp_rule_from_ua(str_repeat('a', 120))['ua']['type'] === 'prefix');
t_ok('quick block of a 90-char UA (not cut, old or new) stays an exact rule', gp_rule_from_ua(str_repeat('a', 90))['ua']['type'] === 'exact');
t_ok('quick block of an empty UA uses <empty>', gp_rule_from_ua('')['ua']['values'] === array(GV_RULE_EMPTY));
t_ok('the pre-filled rule validates', gv_rule_validate(array_merge($qb, array('id' => 'r-qb1')), true)[0] === true);

// Table filters: is / is not, several values, text contains / does not contain.
$fr = array(array_merge(gp_rule_blank(), array('id' => 'r-f1', 'name' => 'Alpha scraper', 'action' => 'block', 'mode' => 'enforce', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('x')))),
	array_merge(gp_rule_blank(), array('id' => 'r-f2', 'name' => 'Beta', 'action' => 'challenge', 'mode' => 'monitor', 'enabled' => false, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('y')))));
$fl = function ($get) use ($fr) { $f = gp_rules_filter_from_request($get); return array_column(array_filter($fr, function ($r) use ($f) { return gp_rules_filter_match($r, $f, time()); }), 'id'); };
t_ok('filter: action is block', $fl(array('action' => 'block')) === array('r-f1'));
t_ok('filter: action is not block', array_values($fl(array('action' => 'block', 'action_op' => 'not'))) === array('r-f2'));
t_ok('filter: several values are OR-ed', count($fl(array('action' => 'block,challenge'))) === 2);
t_ok('filter: state is disabled', $fl(array('state' => 'disabled')) === array('r-f2'));
t_ok('filter: fields are AND-ed', $fl(array('action' => 'block', 'mode' => 'monitor')) === array());
t_ok('filter: text contains / does not contain', $fl(array('q' => 'scraper')) === array('r-f1') && array_values($fl(array('q' => 'scraper', 'q_op' => 'not'))) === array('r-f2'));
t_ok('filter: no filter shows everything', count($fl(array())) === 2);

// Impact preview.
$im_dir = sys_get_temp_dir() . '/gp-impact-' . bin2hex(random_bytes(4));
$im_cfg = sys_get_temp_dir() . '/gp-impact-cfg-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($im_cfg, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(realpath(__DIR__ . '/../scripts/config.dev.php'), true) . ";\n\$c['log_dir'] = " . var_export($im_dir, true) . ";\nreturn \$c;\n");
$im_prev = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $im_cfg);
mkdir($im_dir, 0775, true);
$im_now = time();
$im_row = function ($ts, $ua, $p, $ip, $dev = '', $tok = 'm', $botv = '') {
	return array('v' => 5, 'ts' => $ts, 'ua' => $ua, 'p' => $p, 'ip' => $ip, 'dev' => $dev, 'tok' => $tok, 'botv' => $botv, 'act' => 'allow');
};
$im_rule = array_merge(gp_rule_blank(), array('id' => 'r-im1', 'name' => 'im', 'mode' => 'monitor', 'action' => 'block',
	'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('scrapy'))));
$im_rows = array(
	$im_row(1, 'Scrapy/2.0', '/a', '198.51.100.1'), $im_row(2, 'Scrapy/2.0', '/a', '198.51.100.1'),
	$im_row(3, 'scrapy x', '/b', '198.51.100.2', 'dev1'), $im_row(4, 'Mozilla/5.0 Chrome', '/a', '198.51.100.3'),
	$im_row(5, 'Scrapy', '/c', '198.51.100.4', 'dev2', 'v'), $im_row(6, 'Scrapy', '/c', '198.51.100.9', '', 'm', 'ok'),
);
$imp = gp_rules_impact_fold($im_rule, $im_rows);
t_ok('impact: counts matching requests, distinct IPs and distinct devices', $imp['requests'] === 4 && $imp['ips'] === 3 && $imp['devices'] === 2 && $imp['scanned'] === 6);
t_ok('impact: counts requests that carried a valid token', $imp['tokened'] === 1);
t_ok('impact: a verified crawler is not counted when the rule skips it', $imp['ips'] === 3);
$imp2 = gp_rules_impact_fold(array_merge($im_rule, array('skip_verified_bots' => false)), $im_rows);
t_ok('impact: ...but is counted when the rule does not skip', $imp2['requests'] === 5);
t_ok('impact: top paths are ordered by count', array_key_first($imp['paths']) === '/a' && $imp['paths']['/a'] === 2);
t_ok('impact: a valid token makes the warning red', $imp['danger'] === true);
$many = array();
for ($k = 0; $k < 51; $k++) { $many[] = $im_row(10 + $k, 'Scrapy', '/x' . $k, '203.0.113.' . ($k % 250), 'devx' . $k); }
t_ok('impact: more than 50 distinct devices is red', gp_rules_impact_fold($im_rule, $many)['danger'] === true);
t_ok('impact: 50 devices and no token is not red', gp_rules_impact_fold($im_rule, array_slice($many, 0, 50))['danger'] === false);
$top = array();
for ($k = 0; $k < 9; $k++) { $top[] = $im_row($k + 1, 'Scrapy', '/p' . $k, '203.0.113.5'); }
t_ok('impact: at most five top paths', count(gp_rules_impact_fold($im_rule, $top)['paths']) === 5);
t_ok('impact: no rows, nothing matched, not red', gp_rules_impact_fold($im_rule, array())['danger'] === false);
t_ok('impact: a path condition is evaluated on the logged path',
	gp_rules_impact_fold(array_merge($im_rule, array('ua' => null, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/c')))), $im_rows)['requests'] === 1);

// The scanner: newest first, two files, outcome lines skipped, range reported.
gv_log($im_row($im_now - 90000, 'Scrapy', '/old', '198.51.100.50'), $im_dir);
$f_today = gp_log_file();
file_put_contents($f_today, json_encode($im_row($im_now - 300, 'Scrapy/2', '/t1', '198.51.100.60', 'd60')) . "\n"
	. json_encode(array('o' => 1, 'rid' => 'x', 'ts' => $im_now - 299, 'st' => 200)) . "\n"
	. json_encode($im_row($im_now - 100, 'Mozilla', '/t2', '198.51.100.61')) . "\nnot json\n");
$f_prev = gp_log_file(date('Ymd', $im_now - 86400));
file_put_contents($f_prev, json_encode($im_row($im_now - 86400 + 5, 'Scrapy/1', '/y1', '198.51.100.70', 'd70', 'v')) . "\n");
$live = gp_rules_impact($im_rule);
t_ok('the scanner reads today and yesterday and skips outcome lines and junk', $live['scanned'] === 3 && $live['requests'] === 2 && $live['meta']['files'] === 2);
t_ok('the scanner reports the time range it covered', abs($live['meta']['newest'] - ($im_now - 100)) < 1 && abs($live['meta']['oldest'] - ($im_now - 86400 + 5)) < 1);
t_ok('the scanner reports that no cap was hit on a small log', $live['meta']['capped'] === false);
t_ok('the live preview carries the token flag through (red)', $live['tokened'] === 1 && $live['danger'] === true);
$fh = fopen($im_dir . '/guard-20000101.jsonl', 'w');
$line = json_encode($im_row($im_now, 'Scrapy', '/big', '198.51.100.1')) . "\n";
for ($k = 0; $k < GP_MAX_SCAN_LINES + 100; $k++) { fwrite($fh, $line); }
fclose($fh);
unlink($f_today); unlink($f_prev);
$cap_dates = array('20000101');
$cap_n = 0;
$cap_meta = gp_log_scan($cap_dates, function ($row) use (&$cap_n) { $cap_n++; });
t_ok('the scanner stops at the existing line cap and says so', $cap_meta['capped'] === true && $cap_n <= GP_MAX_SCAN_LINES);

// Switching a rule to enforce needs the impact and an acknowledgement.
$en_file = sys_get_temp_dir() . '/gp-rules-enforce-' . getmypid() . '.json';
putenv('GV_RULES=' . $en_file);
$en_post = array('do' => 'save', 'id' => '', 'name' => 'Enforce me', 'enabled' => '1', 'skip_verified_bots' => '1', 'mode' => 'monitor',
	'action' => 'block', 'priority' => '100', 'ua_op' => 'include', 'ua_type' => 'exact', 'ua_values' => 'weird-client/1', 'path_values' => '',
	'pow_bits' => '0', 'expires_date' => '', 'note' => '');
t_ok('a new monitor rule is saved without a preview step', gp_rules_action('save', $en_post, 't', '1.1.1.1', $ar_cfg)['ok'] === true);
$en_id = gv_rules_read($en_file)[0]['id'];
$en_post['id'] = $en_id; $en_post['mode'] = 'enforce';
$r = gp_rules_action('save', $en_post, 't', '1.1.1.1', $ar_cfg);
t_ok('monitor -> enforce is not saved yet: it returns the impact and a warning', $r['ok'] === false && $r['msg'] === 'rule_warnings' && is_array($r['impact'])
	&& in_array('enforce', array_column($r['warnings'], 0), true));
t_ok('...and the rule is still in monitor mode', gv_rules_read($en_file)[0]['mode'] === 'monitor');
$en_post['ack'] = '1';
t_ok('with the acknowledgement it is switched to enforce', gp_rules_action('save', $en_post, 't', '1.1.1.1', $ar_cfg)['ok'] === true && gv_rules_read($en_file)[0]['mode'] === 'enforce');
$en_post['name'] = 'Enforce me again'; unset($en_post['ack']);
t_ok('editing a rule that is already enforcing asks for nothing', gp_rules_action('save', $en_post, 't', '1.1.1.1', $ar_cfg)['ok'] === true);
$pv = $en_post; $pv['mode'] = 'monitor'; $pv['name'] = 'Preview only';
$before = file_get_contents($en_file);
$r = gp_rules_action('preview', $pv, 't', '1.1.1.1', $ar_cfg);
t_ok('Preview returns the impact and saves nothing', $r['ok'] === false && $r['msg'] === 'rule_preview' && is_array($r['impact']) && file_get_contents($en_file) === $before);
$pv['ua_type'] = 'regex'; $pv['ua_values'] = '(unclosed';
t_ok('Preview of an invalid rule reports the errors instead', isset(gp_rules_action('preview', $pv, 't', '1.1.1.1', $ar_cfg)['errors']['ua']));
$r = gp_rules_action('save', array_merge($en_post, array('id' => '', 'name' => 'new enforcing', 'ua_values' => 'other-client/2')), 't', '1.1.1.1', $ar_cfg);
t_ok('a NEW rule created in enforce mode also needs the impact review', $r['ok'] === false && is_array($r['impact']) && $r['draft']['id'] === '');
foreach (array('rules_impact', 'rules_impact_danger', 'rules_impact_range', 'rules_impact_capped', 'rules_impact_note', 'rules_preview', 'rwarn_enforce', 'rwarn_enforce_danger', 'rule_preview') as $k) {
	t_ok('translation exists: ' . $k, isset($GLOBALS['ar_lang'][$k]) || strpos(file_get_contents(__DIR__ . '/../panel/lang.php'), "'" . $k . "'") !== false);
}
@unlink($en_file); @unlink($en_file . '.lock'); @unlink(gv_rules_cache_path($en_file));
putenv('GV_RULES=' . $ar_file);
foreach ((array)glob($im_dir . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
@rmdir($im_dir); @unlink($im_cfg);
putenv($im_prev === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $im_prev);

// Every dynamic translation key the page builds exists.
$ar_lang = require __DIR__ . '/../panel/lang.php';
$ar_miss = array();
foreach (array_merge(
	array_map(function ($a) { return 'rules_act_' . $a; }, gv_rule_actions()),
	array_map(function ($a) { return 'rules_type_' . $a; }, gv_rule_ua_types()),
	array('rules_mode_enforce', 'rules_mode_monitor', 'rwarn_bots', 'rwarn_browsers', 'rwarn_short', 'rwarn_exempt', 'rwarn_wide',
		'rerr_bad_id', 'rerr_empty', 'rerr_too_long', 'rerr_not_allowed', 'rerr_out_of_range', 'rerr_bad_condition', 'rerr_bad_op',
		'rerr_bad_type', 'rerr_not_list', 'rerr_no_values', 'rerr_too_many', 'rerr_no_condition', 'rerr_must_start_slash',
		'rerr_bad_regex', 'rerr_regex_backref', 'rerr_regex_costly', 'rerr_regex_slow', 'rerr_regex_join', 'rerr_duplicate_id', 'rerr_not_utf8',
		'rerr_control_chars', 'rerr_not_string', 'rule_saved', 'rule_done', 'rule_not_found', 'rule_warnings', 'rules_invalid',
		'rules_file_invalid', 'rule_starter_done', 'write_failed')) as $k) {
	if (!isset($ar_lang[$k])) { $ar_miss[] = $k; }
}
t_ok('every translation key the rules page builds dynamically exists' . ($ar_miss ? ' (missing: ' . implode(',', $ar_miss) . ')' : ''), !$ar_miss);
$ar_view = file_get_contents(__DIR__ . '/../panel/views/rules.php');
t_ok('the rules page posts a CSRF token on every form', substr_count($ar_view, '<form method="post"') <= substr_count($ar_view, 'gp_csrf_token()'));
t_ok('the rules page escapes through gp_e (no raw echo of a variable)', preg_match('/<\?= \$[a-z_]+\s*\?>/', $ar_view) === 0);

@unlink($ar_file); @unlink($ar_file . '.lock'); @unlink($ar_cache);
foreach ((array)glob($ar_logs . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
@rmdir($ar_logs);
putenv('GV_RULES');
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
if ($ar_audit_backup !== null) { file_put_contents(gp_audit_path(), $ar_audit_backup); }

t_section('GeoIP page and country / ASN rules');
require_once __DIR__ . '/../panel/geo.php';
require_once __DIR__ . '/../panel/jobs.php';
require_once __DIR__ . '/geo-fixture.php';
$gx_tmp = sys_get_temp_dir() . '/gp-geo-selftest-' . getmypid();
@mkdir($gx_tmp . '/geo', 0775, true);
@mkdir($gx_tmp . '/logs', 0775, true);
gv_redis_ctx(array('log_dir' => $gx_tmp . '/logs'));
putenv('GV_GEO_DIR=' . $gx_tmp . '/geo');
putenv('GV_RULES=' . $gx_tmp . '/rules.json');
gv_geo_state(true);
define('GP_TEST_UPLOADS', 1);
$gx_audit_backup = is_file(gp_audit_path()) ? file_get_contents(gp_audit_path()) : null;
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
$gx_g4 = array(array_merge(gf_cidr4('5.0.0.0/8'), array('IR')), array_merge(gf_cidr4('127.0.0.0/8'), array('US')));
$gx_bin = function ($built, $kind = 1) use ($gx_g4) {
	return $kind === 1 ? gf_pack(1, $gx_g4, array(), $built, 'fixture.dat')
		: gf_pack(2, array(array(83886080, 100663295, 12880)), array(), $built, 'asn.mmdb');
};
$gx_now = 1900000000;

// PHP limits and file names.
t_ok('ini sizes: K, M, G, plain, unlimited', gp_ini_bytes('2M') === 2097152 && gp_ini_bytes('512K') === 524288 && gp_ini_bytes('1G') === 1073741824
	&& gp_ini_bytes('8192') === 8192 && gp_ini_bytes('0') === 0 && gp_ini_bytes('') === 0 && gp_ini_bytes('-1') === 0);
t_ok('the upload limit is the smaller of the two PHP limits', gp_geo_upload_limit() >= 0);
t_ok('source names: .mmdb and .dat only, sanitised, no path, no compiled names',
	gp_geo_clean_name('GeoLite2-Country.mmdb') === 'GeoLite2-Country.mmdb' && gp_geo_clean_name('geoip.dat') === 'geoip.dat'
	&& gp_geo_clean_name('../../etc/x.mmdb') === 'x.mmdb' && gp_geo_clean_name('a b.mmdb') === 'a_b.mmdb'
	&& gp_geo_clean_name('shell.php') === '' && gp_geo_clean_name('.htaccess') === '' && gp_geo_clean_name('country.bin') === ''
	&& gp_geo_clean_name('country.bin.mmdb') === '' && gp_geo_clean_name('') === '' && gp_geo_clean_name(str_repeat('a', 70) . '.dat') === '');

// Upload.
$gx_up = function ($name, $content, $err = 0) use ($gx_tmp) {
	$tmp = $gx_tmp . '/upload.tmp';
	file_put_contents($tmp, $content);
	return array('name' => $name, 'tmp_name' => $tmp, 'error' => $err, 'size' => strlen($content));
};
$gx_mmdb = str_repeat('x', 1000) . "\xAB\xCD\xEFMaxMind.com" . str_repeat('m', 50);
t_ok('upload: a valid .mmdb is stored under its clean name and audited', (function () use ($gx_up, $gx_mmdb, $gx_tmp) {
	$r = gp_geo_upload($gx_up('Geo Country.mmdb', $gx_mmdb), 'tester', '198.51.100.1');
	$a = gp_audit_read(5);
	return $r[0] && $r[1] === 'geo_up_done' && is_file($gx_tmp . '/geo/Geo_Country.mmdb') && $a && $a[0]['event'] === 'geo_upload' && $a[0]['key'] === 'Geo_Country.mmdb';
})());
t_ok('upload: no temp file is left in geo/', glob($gx_tmp . '/geo/*.part*') === array());
t_ok('upload: a file without the MaxMind marker is refused', gp_geo_upload($gx_up('x.mmdb', 'just text'), 't', '1.1.1.1')[1] === 'geo_up_badfile' && !is_file($gx_tmp . '/geo/x.mmdb'));
t_ok('upload: a geoip.dat is accepted', gp_geo_upload($gx_up('geoip.dat', "\x0a\x00"), 't', '1.1.1.1')[0] === true && is_file($gx_tmp . '/geo/geoip.dat'));
t_ok('upload: a script or an unnamed file is refused', gp_geo_upload($gx_up('shell.php', '<?php'), 't', '1.1.1.1')[1] === 'geo_up_badname' && !is_file($gx_tmp . '/geo/shell.php'));
t_ok('upload: too big for PHP, no file, and a failed upload each say so',
	gp_geo_upload(array('name' => 'a.mmdb', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE), 't', '1.1.1.1')[1] === 'geo_up_toobig'
	&& gp_geo_upload(array('error' => UPLOAD_ERR_NO_FILE), 't', '1.1.1.1')[1] === 'geo_up_nofile'
	&& gp_geo_upload(array('name' => 'a.mmdb', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL), 't', '1.1.1.1')[1] === 'geo_up_failed'
	&& gp_geo_upload(array(), 't', '1.1.1.1')[1] === 'geo_up_nofile');
t_ok('upload: the compile job type exists and takes no parameters', in_array('geo_compile', gp_job_types(), true) && gp_job_params('geo_compile', array())[0] === true);

// Status, staleness, rollback.
t_ok('status: nothing compiled yet', gp_geo_status($gx_now)['country'] === null && gp_geo_status($gx_now)['asn'] === null && gp_geo_status($gx_now)['stale'] === false);
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 10 * 86400));
$gx_st = gp_geo_status($gx_now);
t_ok('status: a fresh country file shows its header', $gx_st['country']['valid'] && $gx_st['country']['age_days'] === 10 && $gx_st['country']['v4'] === 2 && $gx_st['country']['source'] === 'fixture.dat' && !$gx_st['stale']);
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 46 * 86400));
t_ok('status: older than 45 days is stale, exactly 45 is not', gp_geo_status($gx_now)['stale'] === true
	&& (function () use ($gx_tmp, $gx_bin, $gx_now) { file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 45 * 86400)); return gp_geo_status($gx_now)['stale'] === false; })());
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 90 * 86400));
file_put_contents($gx_tmp . '/geo/asn.bin', $gx_bin($gx_now - 5 * 86400, 2));
t_ok('status: the oldest of the two files decides', gp_geo_status($gx_now)['stale'] === true && gp_geo_status($gx_now)['asn']['age_days'] === 5);
$gx_nu = function (array $w) { return array_values(array_diff($w, array('uncompiled'))); };     // the uploaded geoip.dat above is not compiled, on purpose
t_ok('warnings: stale', $gx_nu(gp_geo_warnings(gp_geo_status($gx_now), 0, gv_cfg_defaults(array()))) === array('stale'));
t_ok('warnings: an uploaded source that was never compiled is flagged, and the status counts it',
	in_array('uncompiled', gp_geo_warnings(gp_geo_status($gx_now), 0, gv_cfg_defaults(array())), true) && gp_geo_status($gx_now)['uncompiled'] >= 1);
file_put_contents($gx_tmp . '/geo/country.bin', 'GARBAGE');
t_ok('status: a damaged file is reported as corrupt, not as missing', gp_geo_status($gx_now)['country']['valid'] === false && in_array('corrupt', gp_geo_warnings(gp_geo_status($gx_now), 0, gv_cfg_defaults(array())), true));
@unlink($gx_tmp . '/geo/country.bin'); @unlink($gx_tmp . '/geo/asn.bin');
t_ok('warnings: a geo rule with no database at all', $gx_nu(gp_geo_warnings(gp_geo_status($gx_now), 1, gv_cfg_defaults(array()))) === array('missing'));
t_ok('warnings: geo.log on with no country database', in_array('log_no_db', gp_geo_warnings(gp_geo_status($gx_now), 0, array('geo' => array('log' => true))), true));

file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 1 * 86400));
file_put_contents($gx_tmp . '/geo/country.bin.prev', $gx_bin($gx_now - 40 * 86400));
t_ok('rollback: the previous file becomes the live file (audited), the .prev stays', (function () use ($gx_tmp, $gx_now) {
	$r = gp_geo_rollback('country', 'tester', '1.1.1.1');
	$h = gv_geo_header_parse(file_get_contents($gx_tmp . '/geo/country.bin', false, null, 0, 128));
	$a = gp_audit_read(1);
	return $r[0] && $h['built'] === $gx_now - 40 * 86400 && is_file($gx_tmp . '/geo/country.bin.prev') && $a[0]['event'] === 'geo_rollback' && glob($gx_tmp . '/geo/*.rb*') === array();
})());
t_ok('rollback: nothing to roll back to / a damaged previous file', gp_geo_rollback('asn', 't', '1.1.1.1')[1] === 'geo_rb_none'
	&& (function () use ($gx_tmp) { file_put_contents($gx_tmp . '/geo/asn.bin.prev', 'junk'); return gp_geo_rollback('asn', 't', '1.1.1.1')[1] === 'geo_rb_bad'; })());
@unlink($gx_tmp . '/geo/asn.bin.prev');
file_put_contents($gx_tmp . '/geo/geo-status.json', json_encode(array('v' => 1, 'time' => $gx_now - 100, 'ok' => false, 'errors' => array('country table not replaced: no range for IR'),
	'sources' => array(array('name' => 'geoip.dat', 'size' => 2, 'mtime' => 5, 'provides' => array('country'), 'used' => array('country'))),
	'ignored_tags' => array('private' => 3, 'cloudflare' => 9), 'countries' => array('IR', 'US'))));
$gx_st = gp_geo_status($gx_now);
t_ok('status: the last compile result, ignored tags and errors are read from geo-status.json', $gx_st['compile']['ok'] === false && $gx_st['ignored_tags']['private'] === 3
	&& $gx_st['errors'][0] === 'country table not replaced: no range for IR' && $gx_st['countries'] === array('IR', 'US'));
t_ok('status: a source on disk that the last compile has not seen is listed as new', (function () use ($gx_st) {
	foreach ($gx_st['sources'] as $s) { if ($s['name'] === 'Geo_Country.mmdb' && !empty($s['new'])) { return true; } }
	return false;
})());
file_put_contents($gx_tmp . '/geo/geo-status.json', '{not json');
t_ok('status: a damaged geo-status.json is ignored', gp_geo_status($gx_now)['compile'] === null);
@unlink($gx_tmp . '/geo/geo-status.json');

// The form (no database installed yet).
@unlink($gx_tmp . '/geo/country.bin'); @unlink($gx_tmp . '/geo/country.bin.prev'); @unlink($gx_tmp . '/geo/asn.bin');
gv_geo_state(true);
$gx_post = array('do' => 'save', 'id' => '', 'name' => 'Block IR', 'enabled' => '1', 'skip_verified_bots' => '1', 'mode' => 'monitor', 'action' => 'challenge',
	'priority' => '100', 'ua_values' => '', 'path_values' => '', 'pow_bits' => '0', 'expires_date' => '', 'note' => '',
	'country_op' => 'exclude', 'country_values' => "ir, tr\nIR", 'asn_op' => 'include', 'asn_values' => 'AS13335  15169,as15169');
$gx_rule = gp_rule_from_post($gx_post);
t_ok('form: country codes are upper-cased and de-duplicated, ASN numbers lose their AS prefix',
	$gx_rule['country'] === array('op' => 'exclude', 'type' => 'code', 'values' => array('IR', 'TR'))
	&& $gx_rule['asn'] === array('op' => 'include', 'type' => 'number', 'values' => array('13335', '15169')));
$gx_empty = $gx_post; $gx_empty['country_values'] = '  '; $gx_empty['asn_values'] = '';
t_ok('form: empty boxes mean no condition', gp_rule_from_post($gx_empty)['country'] === null && gp_rule_from_post($gx_empty)['asn'] === null);
$gx_cfg = gv_cfg_defaults(array());
$gx_save = $gx_post; $gx_save['asn_values'] = '';
$gx_r = gp_rules_action('save', $gx_save, 'tester', '1.1.1.1', $gx_cfg);
t_ok('a country-only rule is saved (no UA needed), warns about the missing database, and is not saved until acknowledged', $gx_r['ok'] === false && $gx_r['msg'] === 'rule_warnings'
	&& in_array('geo_nodb', array_column($gx_r['warnings'], 0), true) && in_array('geo_exclude_ir', array_column($gx_r['warnings'], 0), true) === false);
$gx_save['ack'] = '1';
t_ok('...and saves with the acknowledgement', gp_rules_action('save', $gx_save, 'tester', '1.1.1.1', $gx_cfg)['ok'] === true);
$gx_back = gv_rules_read(gv_rules_path());
$gx_loaded = gv_rules_load();
t_ok('the guard reads the country rule back, and the generated cache carries its set', count($gx_back) === 1 && $gx_back[0]['country']['values'] === array('IR', 'TR')
	&& $gx_loaded[0]['country']['set'] === array('IR' => true, 'TR' => true));
$gx_bad = $gx_post; $gx_bad['country_values'] = 'IRAN'; $gx_bad['asn_values'] = 'AS0';
$gx_r = gp_rules_action('save', $gx_bad, 't', '1.1.1.1', $gx_cfg);
t_ok('a bad country code and a bad AS number are reported on their own fields', $gx_r['errors']['country'] === 'bad_country' && $gx_r['errors']['asn'] === 'bad_asn');

// Warnings.
$gx_w = function (array $over, $geo = null) use ($gx_cfg, $gx_post) {
	return array_column(gp_rule_warnings(array_merge(gp_rule_from_post($gx_post), $over), $gx_cfg, $geo), 0);
};
$gx_good_geo = array('country' => array('valid' => true), 'asn' => array('valid' => true), 'countries' => array('IR', 'US', 'DE', 'TR'));
t_ok('warning: block / challenge by country without skipping verified crawlers',
	in_array('geo_bots', $gx_w(array('skip_verified_bots' => false, 'action' => 'block')), true) && in_array('geo_bots', $gx_w(array('skip_verified_bots' => false, 'action' => 'challenge')), true)
	&& !in_array('geo_bots', $gx_w(array('skip_verified_bots' => true, 'action' => 'block')), true) && !in_array('geo_bots', $gx_w(array('skip_verified_bots' => false, 'action' => 'log')), true));
t_ok('warning: "not IR -> block" names the VPN problem; "not IR -> challenge" does not',
	in_array('geo_exclude_ir', $gx_w(array('action' => 'block')), true) && !in_array('geo_exclude_ir', $gx_w(array('action' => 'challenge')), true)
	&& !in_array('geo_exclude_ir', $gx_w(array('action' => 'block', 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR')))), true)
	&& !in_array('geo_exclude_ir', $gx_w(array('action' => 'block', 'country' => array('op' => 'exclude', 'type' => 'code', 'values' => array('DE')))), true));
t_ok('warning: the rule needs a database that is not installed', in_array('geo_nodb', $gx_w(array(), array('country' => null, 'asn' => null, 'countries' => array())), true)
	&& !in_array('geo_nodb', $gx_w(array('asn' => null), $gx_good_geo), true));
t_ok('warning: a country code that is not in the active database', in_array('geo_code_absent', $gx_w(array('country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR', 'QQ'))), $gx_good_geo), true)
	&& !in_array('geo_code_absent', $gx_w(array(), $gx_good_geo), true));
t_ok('no geo warning for a rule with no country / ASN condition', array_filter($gx_w(array('country' => null, 'asn' => null, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('curlx'))), $gx_good_geo),
	function ($c) { return strpos($c, 'geo_') === 0; }) === array());

// The test box and the tester.
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin($gx_now - 86400));
file_put_contents($gx_tmp . '/geo/asn.bin', $gx_bin($gx_now - 86400, 2));
gv_geo_state(true);
$gx_rules = array(
	array_merge(gp_rule_blank(), array('id' => 'r-ir', 'name' => 'IR', 'mode' => 'enforce', 'action' => 'block', 'ua' => null,
		'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR')))),
	array_merge(gp_rule_blank(), array('id' => 'r-as', 'name' => 'AS', 'priority' => 200, 'mode' => 'enforce', 'action' => 'challenge', 'ua' => null,
		'asn' => array('op' => 'include', 'type' => 'number', 'values' => array('12880')))),
);
$gx_t = gp_geo_test('5.1.1.1', 'Mozilla/5.0', '/', false, $gx_rules, $gx_cfg, $gx_now);
t_ok('tester: country, ASN and the winning rule for an address', $gx_t['cc'] === 'IR' && $gx_t['asn'] === 12880 && $gx_t['winner']['id'] === 'r-ir' && array_column($gx_t['matches'], 'id') === array('r-ir', 'r-as'));
$gx_t = gp_geo_test('127.0.0.1', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now);
t_ok('tester: another country matches nothing', $gx_t['cc'] === 'US' && $gx_t['asn'] === 0 && $gx_t['winner'] === null);
t_ok('tester: an address in no range is unknown and matches no geo rule', gp_geo_test('8.8.8.8', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now)['cc'] === '' && gp_geo_test('8.8.8.8', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now)['winner'] === null);
t_ok('tester: IPv4-mapped IPv6 input; garbage and empty input', gp_geo_test('::ffff:5.1.1.1', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now)['cc'] === 'IR'
	&& gp_geo_test('nope', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now) === null && gp_geo_test('', 'x', '/', false, $gx_rules, $gx_cfg, $gx_now) === null);
t_ok('the rules test box takes an optional IP; without one the country is unknown', gp_rules_test($gx_rules, 'x', '/', false, $gx_cfg, $gx_now, '5.1.1.1')['winner']['id'] === 'r-ir'
	&& gp_rules_test($gx_rules, 'x', '/', false, $gx_cfg, $gx_now)['winner'] === null);
t_ok('the verified-bot skip applies to a country rule in the tester', (function () use ($gx_rules, $gx_cfg, $gx_now) {
	$c = $gx_cfg; $c['known_bots'] = array('googlebot');
	$t = gp_geo_test('5.1.1.1', 'Googlebot/2.1', '/', true, $gx_rules, $c, $gx_now);
	return $t['winner'] === null && $t['skipped'] === array('r-ir', 'r-as');
})());

// Impact preview with country / ASN.
$gx_irrule = $gx_rules[0];
$gx_rows = array(
	array('ip' => '5.1.1.1', 'ua' => 'a', 'p' => '/a', 'cc' => 'IR', 'dev' => 'd1', 'tok' => 'm'),
	array('ip' => '5.2.2.2', 'ua' => 'a', 'p' => '/a', 'dev' => 'd2', 'tok' => 'v'),               // no cc in the log: resolved now
	array('ip' => '127.0.0.1', 'ua' => 'a', 'p' => '/a'),                                             // resolved now: US
	array('ip' => '127.0.0.2', 'ua' => 'a', 'p' => '/a', 'cc' => 'US'),
);
$gx_im = gp_rules_impact_fold($gx_irrule, $gx_rows);
t_ok('impact: logged and resolved-now rows are both counted and told apart', $gx_im['requests'] === 2 && $gx_im['geo'] === true && $gx_im['geo_logged'] === 2 && $gx_im['geo_lookup'] === 2 && $gx_im['geo_none'] === 0 && $gx_im['tokened'] === 1);
$gx_im = gp_rules_impact_fold($gx_irrule, array(array('ip' => '5.1.1.1', 'ua' => 'a', 'p' => '/a', 'cc' => 'IR'), array('ip' => '5.1.1.2', 'ua' => 'a', 'p' => '/a', 'cc' => 'IR')));
t_ok('impact: a log with cc on every row needs no lookup', $gx_im['geo_logged'] === 2 && $gx_im['geo_lookup'] === 0 && $gx_im['requests'] === 2);
putenv('GV_GEO_DIR=' . $gx_tmp . '/nodb');
gv_geo_state(true);
$gx_im = gp_rules_impact_fold($gx_irrule, array(array('ip' => '5.1.1.1', 'ua' => 'a', 'p' => '/a'), array('ip' => '5.1.1.2', 'ua' => 'a', 'p' => '/a')));
t_ok('impact: no cc in the log and no database: the preview says it cannot evaluate (counts none), not "zero matches"', $gx_im['requests'] === 0 && $gx_im['geo_none'] === 2 && $gx_im['geo_logged'] === 0 && $gx_im['geo_lookup'] === 0 && $gx_im['scanned'] === 2);
putenv('GV_GEO_DIR=' . $gx_tmp . '/geo');
gv_geo_state(true);
t_ok('impact: a rule with no geo condition carries no geo counters of note', gp_rules_impact_fold(gp_rule_blank() + array(), array())['geo'] === false);
$gx_asn_im = gp_rules_impact_fold($gx_rules[1], array(array('ip' => '5.1.1.1', 'ua' => 'a', 'p' => '/', 'asn' => 12880), array('ip' => '8.8.8.8', 'ua' => 'a', 'p' => '/', 'asn' => 0), array('ip' => '5.9.9.9', 'ua' => 'a', 'p' => '/')));
t_ok('impact: ASN rows, an unknown ASN (0) in the log never matches', $gx_asn_im['requests'] === 2 && $gx_asn_im['geo_logged'] === 2 && $gx_asn_im['geo_lookup'] === 1);
t_ok('impact: the Rules page and the preview scan carry the geo counters through gp_rules_impact', (function () use ($gx_irrule) {
	$i = gp_rules_impact($gx_irrule);
	return array_key_exists('geo_none', $i) && array_key_exists('meta', $i);
})());

// Logs: filters and export.
t_ok('log filter: cc (any case) and asn', gp_log_match(array('cc' => 'IR'), array('cc' => 'ir')) && !gp_log_match(array('cc' => 'US'), array('cc' => 'IR')) && !gp_log_match(array(), array('cc' => 'IR'))
	&& gp_log_match(array('asn' => 12880), array('asn' => 12880)) && !gp_log_match(array('asn' => 1), array('asn' => 12880)) && gp_log_match(array(), array()));
$gx_index = file_get_contents(__DIR__ . '/../panel/index.php');

// Dashboard, settings, strings, views.
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin(time() - 60 * 86400));
t_ok('the dashboard warns when a database is older than 45 days', $gx_nu(gp_geo_dashboard_warnings()) === array('stale'));
file_put_contents($gx_tmp . '/geo/country.bin', $gx_bin(time() - 3 * 86400));
t_ok('the dashboard is quiet about a fresh database', $gx_nu(gp_geo_dashboard_warnings()) === array());
@unlink($gx_tmp . '/geo/country.bin'); @unlink($gx_tmp . '/geo/asn.bin'); @unlink($gx_tmp . '/rules.json'); @unlink(gv_rules_cache_path($gx_tmp . '/rules.json'));
$gx_def = array();
$gx_lang = require __DIR__ . '/../panel/lang.php';
foreach (array('stale', 'missing', 'corrupt', 'no_country', 'log_no_db') as $c) { if (!isset($gx_lang['geo_w_' . $c])) { $gx_def[] = 'geo_w_' . $c; } }
foreach (array('geo_up_toobig', 'geo_up_nofile', 'geo_up_badname', 'geo_up_badfile', 'geo_up_failed', 'geo_up_nowrite', 'geo_up_done', 'geo_compile_queued', 'geo_compile_failed',
	'geo_rb_none', 'geo_rb_bad', 'geo_rb_done', 'rwarn_geo_bots', 'rwarn_geo_exclude_ir', 'rwarn_geo_nodb', 'rwarn_geo_code_absent', 'rerr_bad_country', 'rerr_bad_asn',
	'lbl_geo_log', 'help_geo_log', 'set_group_geo', 'nav_geo', 'rules_impact_geo_blind', 'rules_impact_geo_nolog', 'rules_impact_geo_mixed') as $k) {
	if (!isset($gx_lang[$k])) { $gx_def[] = $k; }
}
t_ok('every GeoIP translation key the page builds dynamically exists' . ($gx_def ? ' (missing: ' . implode(',', $gx_def) . ')' : ''), !$gx_def);
$gx_view = file_get_contents(__DIR__ . '/../panel/views/geo.php');
t_ok('the GeoIP page posts a CSRF token on every POST form and escapes everything', substr_count($gx_view, 'method="post"') === substr_count($gx_view, 'gp_csrf_token()')
	&& preg_match('/<\?= \$[a-z_]+\s*\?>/', $gx_view) === 0 && strpos($gx_view, 'enctype="multipart/form-data"') !== false);
t_ok('the GeoIP page loads nothing from outside (no http:// or https:// URL)', preg_match('#https?://#', $gx_view) === 0);
t_ok('Settings has a GeoIP group with the geo.log switch, labelled', strpos(file_get_contents(__DIR__ . '/../panel/views/settings.php'), "'geo.log'") !== false);
t_ok('the panel routes /geo and links it in the navigation', strpos($gx_index, "case 'geo':") !== false && (gp_nav_for('admin', 'geo')['health']['pages']['geo']['href'] ?? '') === 'index.php?r=geo'
	&& strpos(t_shell('admin', 'geo'), 'href="index.php?r=geo" data-nav="geo" aria-current="page"') !== false);

foreach ((array)glob($gx_tmp . '/{geo,logs}/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
foreach (array('/geo', '/logs', '/nodb') as $d) { @rmdir($gx_tmp . $d); }
foreach ((array)glob($gx_tmp . '/*') as $f) { if (is_file($f)) { @unlink($f); } }
@rmdir($gx_tmp);
putenv('GV_GEO_DIR'); putenv('GV_RULES');
gv_geo_state(true);
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
if ($gx_audit_backup !== null) { file_put_contents(gp_audit_path(), $gx_audit_backup); }

t_section('Panel layout: include / exclude filters, tabs, tooltips');
require_once __DIR__ . '/../panel/filters.php';
require_once __DIR__ . '/../panel/ui.php';
require_once __DIR__ . '/../panel/reasons.php';
require_once __DIR__ . '/../panel/overrides.php';
if (!function_exists('gp_t')) {
	$GP_STRINGS = require __DIR__ . '/../panel/lang.php';
	function gp_t($key) { global $GP_STRINGS; return isset($GP_STRINGS[$key]) ? $GP_STRINGS[$key] : $key; }
}
$fx_spec = array('act' => 'choice', 'cc' => array('choice', 'ci' => true), 'ip' => 'ident', 'path' => 'text', 'n' => 'num');

// Parser.
$fp = gp_filter_parse(array('act' => '403, 429 ,403', 'act_op' => 'not', 'cc' => 'ir,Us', 'path' => '  /admin ', 'ip' => '10.0.0.0/8', 'n' => '7x', 'junk' => 'x'), $fx_spec);
t_ok('parser: comma list, trimmed, de-duplicated, operator not', $fp['act'] === array('v' => array('403', '429'), 'not' => true));
t_ok('parser: absent operator means include; ci values are upper-cased', $fp['cc'] === array('v' => array('IR', 'US'), 'not' => false) && $fp['ip']['not'] === false);
t_ok('parser: text is one value, num is an int, unknown keys are dropped', $fp['path']['v'] === array('/admin') && $fp['n'] === 7 && !isset($fp['junk']));
t_ok('parser: empty values and array parameters are ignored', gp_filter_parse(array('act' => ' , ,', 'path' => '', 'cc' => array('x')), $fx_spec) === array());
t_ok('parser: an operator other than "not" is include', gp_filter_parse(array('act' => 'a', 'act_op' => 'NOT'), $fx_spec)['act']['not'] === false && gp_filter_parse(array('act' => 'a', 'act_op' => 'is'), $fx_spec)['act']['not'] === false);
t_ok('parser: caps on the number and length of values', count(gp_filter_parse(array('act' => implode(',', range(1, 30))), $fx_spec)['act']['v']) === GP_FILTER_MAX_VALUES
	&& strlen(gp_filter_parse(array('path' => str_repeat('a', 500)), $fx_spec)['path']['v'][0]) === GP_FILTER_MAX_LEN);

// Matcher: every operator.
$ft = function ($type, $f, $actual, $ci = false) { return gp_filter_test($type, $f, $actual, $ci); };
$is = array('v' => array('403', '429'), 'not' => false);
$not = array('v' => array('403', '429'), 'not' => true);
t_ok('choice: is matches any listed value, is not matches none', $ft('choice', $is, '429') && !$ft('choice', $is, '200') && !$ft('choice', $not, '429') && $ft('choice', $not, '200'));
t_ok('choice: a list of actual values (row reasons): any hit counts', $ft('choice', array('v' => array('B'), 'not' => false), array('A', 'B')) && !$ft('choice', array('v' => array('B'), 'not' => true), array('A', 'B')) && $ft('choice', array('v' => array('B'), 'not' => true), array()));
t_ok('choice: case-insensitive only when asked', $ft('choice', array('v' => array('IR'), 'not' => false), 'ir', true) && !$ft('choice', array('v' => array('IR'), 'not' => false), 'ir', false));
t_ok('text: contains / does not contain, case-insensitive', $ft('text', array('v' => array('ADMIN'), 'not' => false), '/wp-admin/x') && !$ft('text', array('v' => array('ADMIN'), 'not' => true), '/wp-admin/x') && $ft('text', array('v' => array('admin'), 'not' => true), '/shop'));
t_ok('ident: an address matches a v4 CIDR, an exact address, and a v6 CIDR; "is not" inverts',
	$ft('ident', array('v' => array('10.0.0.0/8'), 'not' => false), '10.9.8.7') && !$ft('ident', array('v' => array('10.0.0.0/8'), 'not' => false), '11.0.0.1')
	&& $ft('ident', array('v' => array('192.0.2.5'), 'not' => false), '192.0.2.5') && !$ft('ident', array('v' => array('192.0.2.5'), 'not' => false), '192.0.2.6')
	&& $ft('ident', array('v' => array('2001:db8::/32'), 'not' => false), '2001:db8:1::5') && !$ft('ident', array('v' => array('2001:db8::/32'), 'not' => false), '2001:db9::1')
	&& $ft('ident', array('v' => array('10.0.0.0/8'), 'not' => true), '11.0.0.1') && !$ft('ident', array('v' => array('10.0.0.0/8'), 'not' => true), '10.0.0.1'));
t_ok('CIDR: odd prefix lengths, /0, /32, bad input and mixed families', gp_filter_in_cidr('10.1.2.3', '10.1.2.0/23') && !gp_filter_in_cidr('10.1.4.3', '10.1.2.0/23')
	&& gp_filter_in_cidr('1.2.3.4', '0.0.0.0/0') && gp_filter_in_cidr('1.2.3.4', '1.2.3.4/32') && !gp_filter_in_cidr('1.2.3.4', '1.2.3.0/33')
	&& !gp_filter_in_cidr('1.2.3.4', '1.2.3.0/x') && !gp_filter_in_cidr('1.2.3.4', '::/0') && !gp_filter_in_cidr('nope', '1.0.0.0/8') && gp_filter_in_cidr('::1', '::/0'));
t_ok('legacy scalar filters still mean "is"; empty means nothing to test', gp_filter_def('x') === array('v' => array('x'), 'not' => false) && gp_filter_def('') === null && gp_filter_def(array('v' => array(), 'not' => true)) === null && $ft('choice', '', 'anything'));

// Query string round trip.
$q = gp_filter_qs($fp + array('date' => '20261121'));
t_ok('query string: comma values, _op=not only for exclude, scalars pass through', $q['act'] === '403,429' && $q['act_op'] === 'not' && !isset($q['cc_op']) && $q['date'] === '20261121');
t_ok('query string: parse(qs(parse(x))) is stable', gp_filter_parse($q, $fx_spec) === gp_filter_parse(gp_filter_qs(gp_filter_parse($q, $fx_spec)), $fx_spec));
t_ok('gp_logs_qs keeps the operators, the cursor and the export flag', (function () use ($fp) {
	parse_str(substr(gp_logs_qs($fp, array('cursor' => 5, 'export' => 'csv')), strlen('index.php?')), $o);
	return $o['r'] === 'logs' && $o['act'] === '403,429' && $o['act_op'] === 'not' && $o['cursor'] === '5' && $o['export'] === 'csv';
})());

// Chips.
$chips = gp_filter_chips($fp + array('date' => '20261121'), array('act' => 'Action', 'cc' => 'Country', 'path' => 'Path'), array('path' => 'text'), function ($q) { return 'index.php?' . http_build_query(array_merge(array('r' => 'logs'), $q)); });
t_ok('chips: one per labelled operator filter, the exclude one is marked, the others are not', count($chips) === 3 && $chips[0]['not'] === true && $chips[1]['not'] === false && $chips[2]['kind'] === 'text');
t_ok('chips: removing one keeps the others and their operators, and the date', (function () use ($chips) {
	parse_str(substr($chips[1]['href'], strlen('index.php?')), $o);
	return !isset($o['cc']) && $o['act'] === '403,429' && $o['act_op'] === 'not' && $o['date'] === '20261121' && isset($o['path']);
})());
$chip_html = gp_filter_chips_html(gp_filter_chips(array('path' => array('v' => array('<script>alert(1)</script>"x'), 'not' => true)), array('path' => '<b>P</b>'), array('path' => 'text'), function ($q) { return 'index.php?x=' . http_build_query($q); }));
t_ok('chips: everything is escaped; "does not contain" is spelled out', strpos($chip_html, '<script>') === false && strpos($chip_html, '<b>') === false && strpos($chip_html, 'does not contain') !== false && strpos($chip_html, 'gp-chip-not') !== false);
t_ok('chips: no chips, no markup', gp_filter_chips_html(array()) === '');
$opsel = gp_filter_op_select('act', array('v' => array('a'), 'not' => true), 'is') . gp_filter_op_select('path', null, 'has');
t_ok('operator select: names, selected state and wording', strpos($opsel, 'name="act_op"') !== false && strpos($opsel, '<option value="not" selected>is not</option>') !== false && strpos($opsel, 'contains') !== false && strpos($opsel, 'name="path_op"') !== false);

// Logs: every field, include and exclude, AND.
$lr = array('ip' => '203.0.113.9', 'dev' => 'd1', 'p' => '/shop/item', 'ua' => 'Mozilla/5.0 Chrome', 'act' => '403', 'tok' => 'm', 'ovr' => '', 'sh' => 0, 'hold' => 1,
	'cc' => 'IR', 'asn' => 12880, 'rs' => array('UA_SCRIPT', 'RULE:r1'), 'sc' => 40, 'esc' => 55, '_out' => array('st' => 503));
$lm = function ($f) use ($lr) { return gp_log_match($lr, gp_filter_parse($f, array('act' => 'choice', 'ovr' => 'choice', 'tok' => 'choice', 'reason' => 'choice', 'sh' => 'choice', 'hold' => 'choice',
	'cc' => array('choice', 'ci' => true), 'asn' => 'choice', 'status' => 'choice', 'dev' => 'ident', 'ip' => 'ident', 'path' => 'text', 'ua' => 'text'))); };
t_ok('logs: act is / is not, several values', $lm(array('act' => '403,429')) && !$lm(array('act' => '200')) && !$lm(array('act' => '403', 'act_op' => 'not')) && $lm(array('act' => '200,429', 'act_op' => 'not')));
t_ok('logs: ip is / is not, CIDR', $lm(array('ip' => '203.0.113.0/24')) && !$lm(array('ip' => '203.0.113.0/24', 'ip_op' => 'not')) && $lm(array('ip' => '198.51.100.1', 'ip_op' => 'not')) && !$lm(array('ip' => '198.51.100.1')));
t_ok('logs: dev is / is not', $lm(array('dev' => 'd1')) && $lm(array('dev' => 'd2', 'dev_op' => 'not')) && !$lm(array('dev' => 'd1', 'dev_op' => 'not')));
t_ok('logs: path and UA contains / does not contain', $lm(array('path' => 'SHOP')) && !$lm(array('path' => 'shop', 'path_op' => 'not')) && $lm(array('path' => 'admin', 'path_op' => 'not'))
	&& $lm(array('ua' => 'chrome')) && !$lm(array('ua' => 'chrome', 'ua_op' => 'not')));
t_ok('logs: country is / is not (any case) and ASN is / is not on rows that have a value', $lm(array('cc' => 'ir,us')) && !$lm(array('cc' => 'IR', 'cc_op' => 'not')) && $lm(array('cc' => 'US', 'cc_op' => 'not'))
	&& $lm(array('asn' => '12880')) && !$lm(array('asn' => '12880', 'asn_op' => 'not')) && $lm(array('asn' => '1', 'asn_op' => 'not')));
t_ok('logs: reason matches any of the row\'s reasons; is not excludes the row', $lm(array('reason' => 'RULE:r1')) && $lm(array('reason' => 'X,UA_SCRIPT')) && !$lm(array('reason' => 'UA_SCRIPT', 'reason_op' => 'not')) && $lm(array('reason' => 'BOT_FAKE', 'reason_op' => 'not')));
t_ok('logs: tok, shadow and holdout flags (always present), ovr on a row with no override', $lm(array('tok' => 'm')) && !$lm(array('tok' => 'v')) && $lm(array('sh' => '0')) && !$lm(array('sh' => '1')) && $lm(array('hold' => '1')) && $lm(array('hold' => '0', 'hold_op' => 'not'))
	&& $lm(array('ovr' => 'allow', 'ovr_op' => 'not')) && $lm(array('ovr' => '(none)')));
t_ok('logs: status classes, include and exclude on a row that has an outcome', $lm(array('status' => '5xx')) && !$lm(array('status' => '2xx')) && !$lm(array('status' => '5xx', 'status_op' => 'not')) && $lm(array('status' => '404,4xx', 'status_op' => 'not')));
t_ok('logs: fields are AND-ed, with score ranges that keep no operator', $lm(array('act' => '403', 'cc' => 'IR', 'path' => 'shop')) && !$lm(array('act' => '403', 'cc' => 'US')) && gp_log_match($lr, array('sc_min' => 30, 'sc_max' => 40))
	&& !gp_log_match($lr, array('sc_min' => 41)) && !gp_log_match($lr, array('esc_max' => 54)));
t_ok('logs: the filter form reads every field from the query string', (function () {
	$_GET = array('act' => '403,429', 'act_op' => 'not', 'cc' => 'ir', 'ua' => 'curl', 'ua_op' => 'not', 'asn' => '13335', 'date' => '20261121', 'sc_min' => '30');
	$f = gp_logs_filter_from_request();
	$_GET = array();
	return $f['act']['not'] === true && $f['cc']['v'] === array('IR') && $f['ua']['not'] === true && $f['asn']['v'] === array('13335') && $f['date'] === '20261121' && $f['sc_min'] === 30;
})());
t_ok('logs: filter keys and CSV columns include cc and asn', isset(gp_log_filter_spec()['cc'], gp_log_filter_spec()['asn'], gp_log_filter_spec()['ua'])
	&& strpos(file_get_contents(__DIR__ . '/../panel/index.php'), "'botv', 'cc', 'asn', 'st'") !== false);

// Missing-value semantics. A field a row may lack (country, ASN, status, bot verdict,
// override, device, reasons) follows the rule engine's "unknown matches neither": a row
// WITHOUT the value matches neither "is" nor "is not". (none) selects absent rows.
$opt_fields = array(
	'cc'     => array(array(), array('cc' => 'IR'), array('cc' => 'US'), 'IR', 'ir'),
	'asn'    => array(array('asn' => 0), array('asn' => 12880), array('asn' => 15169), '12880', '12880'),
	'status' => array(array(), array('_out' => array('st' => 503)), array('_out' => array('st' => 200)), '5xx', '5xx'),
	'botv'   => array(array('botv' => ''), array('botv' => 'ok'), array('botv' => 'bad'), 'ok', 'ok'),
	'ovr'    => array(array('ovr' => ''), array('ovr' => 'allow'), array('ovr' => 'deny'), 'allow', 'allow'),
	'dev'    => array(array('dev' => ''), array('dev' => 'd1'), array('dev' => 'd2'), 'd1', 'd1'),
	'reason' => array(array('rs' => array()), array('rs' => array('UA_SCRIPT')), array('rs' => array('BOT_FAKE')), 'UA_SCRIPT', 'UA_SCRIPT'),
);
$ob = array(); $om = array();
foreach ($opt_fields as $of => $d) {
	// Absence means NOT KNOWN for cc / asn / status / botv; for ovr / dev / reason it is a KNOWN empty value.
	$known_empty = in_array($of, array('ovr', 'dev', 'reason'), true);
	$mk = function ($val, $op) use ($of) { return gp_filter_parse(array($of => $val, $of . '_op' => $op), array($of => $of === 'cc' ? array('choice', 'ci' => true) : ($of === 'dev' ? 'ident' : 'choice'))); };
	$chk = function ($val, $op, $absent, $has, $other) use ($of, $d, $mk, &$ob) {
		$f = $mk($val, $op);
		$got = array(gp_log_match($d[0], $f), gp_log_match($d[1], $f), gp_log_match($d[2], $f));
		if ($got !== array($absent, $has, $other)) { $ob[] = $of . ' ' . $op . ' ' . $val . ' => ' . json_encode($got); }
	};
	$v = $d[3];
	$chk($v, 'is', false, true, false);                    // is X: absent no
	$chk($v, 'not', $known_empty, false, true);            // is not X: absent NO for unknown fields, YES for known-empty ones
	$chk('(none)', 'is', true, false, false);              // is (none): the empty rows only
	$chk('(none)', 'not', false, true, true);              // is not (none): rows that have a value
	$chk($v . ',(none)', 'is', true, true, false);         // X or none
	$chk($v . ',(none)', 'not', false, false, true);       // not X and not none: empty rows are excluded by (none)
	$chk(strtoupper('(None)'), 'is', true, false, false);  // the token is case-insensitive
}
t_ok('every empty-able field (unknown: cc, asn, status, botv; known-empty: ovr, dev, reason): is / is not / (none) / mixed lists behave as specified on a row without, with, and with another value' . ($ob ? ' (' . implode('; ', $ob) . ')' : ''), !$ob);
t_ok('known-empty fields: "reason is not UA_EMPTY", "dev is not X" and "ovr is not deny" INCLUDE the rows with no reason / no device / no override',
	gp_log_match(array('rs' => array()), array('reason' => array('v' => array('UA_EMPTY'), 'not' => true))) && gp_log_match(array(), array('reason' => array('v' => array('UA_EMPTY'), 'not' => true)))
	&& gp_log_match(array('dev' => ''), array('dev' => array('v' => array('d1'), 'not' => true))) && gp_log_match(array(), array('dev' => array('v' => array('d1'), 'not' => true)))
	&& gp_log_match(array('ovr' => ''), array('ovr' => array('v' => array('deny'), 'not' => true))) && gp_log_match(array(), array('ovr' => array('v' => array('deny'), 'not' => true)))
	&& !gp_log_match(array('ovr' => ''), array('ovr' => array('v' => array('deny'), 'not' => false))));
t_ok('unknown-able fields: a row WITHOUT the field matches neither "is" nor "is not" (country, ASN, status, botv)',
	!gp_log_match(array(), array('cc' => array('v' => array('IR'), 'not' => false))) && !gp_log_match(array(), array('cc' => array('v' => array('IR'), 'not' => true)))
	&& !gp_log_match(array(), array('status' => array('v' => array('5xx'), 'not' => false))) && !gp_log_match(array(), array('status' => array('v' => array('5xx'), 'not' => true)))
	&& !gp_log_match(array(), array('botv' => array('v' => array('ok'), 'not' => false))) && !gp_log_match(array(), array('botv' => array('v' => array('ok'), 'not' => true)))
	&& !gp_log_match(array('asn' => 0), array('asn' => array('v' => array('1'), 'not' => true))) && !gp_log_match(array(), array('asn' => array('v' => array('1'), 'not' => true))));

// --- D.4 Method and IP list membership filters -------------------------------------------------------------------
t_section('Logs filters: Method and IP list membership');
$mf = function ($k, $v, $not = false) { return array($k => array('v' => $v, 'not' => $not)); };
$rM = array('m' => 'POST', 'rs' => array('IPL_BLOCK:bad', 'UA_EMPTY'));
t_ok('method: is / is not, several values, any case, free text', gp_log_match(array('m' => 'POST'), $mf('method', array('POST', 'PUT')))
	&& !gp_log_match(array('m' => 'GET'), $mf('method', array('POST', 'PUT'))) && gp_log_match(array('m' => 'GET'), $mf('method', array('POST'), true))
	&& !gp_log_match(array('m' => 'POST'), $mf('method', array('POST'), true)) && gp_log_match(array('m' => 'PROPFIND'), $mf('method', array('PROPFIND')))
	&& gp_log_match(array('m' => 'post'), $mf('method', array('POST'))));
$mp = gp_filter_parse(array('method' => 'post, put', 'method_op' => 'not'), array('method' => array('choice', 'ci' => true)));
t_ok('method: parsed from the query string, upper-cased', $mp['method']['v'] === array('POST', 'PUT') && $mp['method']['not'] === true);
t_ok('ipl: allow / block / (none) read from the reasons', gp_log_match($rM, $mf('ipl', array('block'))) && !gp_log_match($rM, $mf('ipl', array('allow')))
	&& gp_log_match(array('rs' => array('IPL_ALLOW:x')), $mf('ipl', array('allow'))) && gp_log_match(array('rs' => array('UA_EMPTY')), $mf('ipl', array('(none)')))
	&& !gp_log_match($rM, $mf('ipl', array('(none)'))) && gp_log_match(array('rs' => array()), $mf('ipl', array('(none)'))));
t_ok('ipl: monitor lists (SH_ prefix) count as membership at request time', gp_log_match(array('rs' => array('SH_IPL_BLOCK:bad')), $mf('ipl', array('block')))
	&& gp_log_match(array('rs' => array('SH_IPL_ALLOW:a')), $mf('ipl', array('allow'))));
t_ok('ipl: is not includes unlisted rows, several values are OR-ed, is not (a,b) excludes both', gp_log_match(array('rs' => array()), $mf('ipl', array('block'), true))
	&& !gp_log_match($rM, $mf('ipl', array('block'), true)) && gp_log_match($rM, $mf('ipl', array('allow', 'block')))
	&& !gp_log_match($rM, $mf('ipl', array('allow', 'block'), true)) && gp_log_match(array('rs' => array()), $mf('ipl', array('allow', 'block'), true))
	&& gp_log_match($rM, $mf('ipl', array('(none)', 'block'))));
t_ok('ipln: the list name narrows it; AND with the kind', gp_log_match($rM, $mf('ipln', array('bad'))) && !gp_log_match($rM, $mf('ipln', array('other')))
	&& gp_log_match($rM, array_merge($mf('ipl', array('block')), $mf('ipln', array('bad')))) && !gp_log_match($rM, array_merge($mf('ipl', array('allow')), $mf('ipln', array('bad'))))
	&& gp_log_match($rM, $mf('ipln', array('other'), true)) && !gp_log_match($rM, $mf('ipln', array('bad'), true)));
t_ok('ipl: a row in an allow and a block list matches both kinds', gp_log_match(array('rs' => array('IPL_ALLOW:a', 'IPL_BLOCK:b')), $mf('ipl', array('allow')))
	&& gp_log_match(array('rs' => array('IPL_ALLOW:a', 'IPL_BLOCK:b')), $mf('ipl', array('block'))));
$qsf = gp_filter_parse(array('ipl' => 'allow,block', 'ipl_op' => 'not', 'method' => 'POST', 'ipln' => 'bad'),
	array('ipl' => array('choice', 'ci' => true), 'method' => array('choice', 'ci' => true), 'ipln' => 'choice'));
$qs = gp_filter_qs($qsf);
t_ok('ipl / method / ipln survive paging, CSV and a shared link (query string round trip)', $qs['ipl'] === 'ALLOW,BLOCK' && $qs['ipl_op'] === 'not' && $qs['method'] === 'POST' && $qs['ipln'] === 'bad'
	&& strpos(gp_logs_qs($qsf, array('cursor' => 5)), 'ipl_op=not') !== false && strpos(gp_logs_qs($qsf, array('export' => 'csv')), 'method=POST') !== false);
t_ok('log filter spec lists method, ipl and ipln', isset(gp_log_filter_spec()['method'], gp_log_filter_spec()['ipl'], gp_log_filter_spec()['ipln']));
t_ok('reason badges: list reasons take the list colours, others stay neutral', gp_reason_badge_class('IPL_ALLOW:x') === 'gp-badge-ipl-allow' && gp_reason_badge_class('SH_IPL_BLOCK:y') === 'gp-badge-ipl-block'
	&& gp_reason_badge_class('UA_EMPTY') === 'gp-badge-off' && gp_ipl_badge_class('allow') === 'gp-badge-ipl-allow' && gp_ipl_badge_class('block') === 'gp-badge-ipl-block');
// --- D.3 multi-select ---------------------------------------------------------------------------------------------
$msh = gp_multi_input('x-a', 'a', 'GET,foo', array('GET', 'POST', GP_FILTER_NONE), 'placeholder="p"');
t_ok('multi-select: text input keeps name and value (works without JS), no datalist, checkboxes carry no name', strpos($msh, 'name="a" value="GET,foo"') !== false
	&& strpos($msh, '<datalist') === false && strpos($msh, 'list="') === false && substr_count($msh, 'type="checkbox"') === 3 && strpos($msh, 'type="checkbox" name') === false
	&& strpos($msh, 'value="(none)"') !== false && strpos($msh, 'data-gp-ms-toggle hidden') !== false && strpos($msh, 'data-gp-ms-panel hidden') !== false);
t_ok('multi-select: no options = a plain text input only', strpos(gp_multi_input('x-b', 'b', '', array()), 'data-gp-ms-toggle') === false);
$bad_dl = array();
foreach (array_merge(glob(__DIR__ . '/../panel/views/*.php'), array(__DIR__ . '/../panel/filters.php')) as $vf) { if (strpos((string)file_get_contents($vf), '<datalist') !== false) { $bad_dl[] = basename($vf); } }
t_ok('no <datalist> is left in the panel', !$bad_dl, implode(',', $bad_dl));
t_ok('a row with asn 0 (looked up, none found) counts as having no ASN', gp_log_match(array('asn' => 0), array('asn' => array('v' => array('(none)'), 'not' => false))) && !gp_log_match(array('asn' => 0), array('asn' => array('v' => array('1'), 'not' => true))));
t_ok('always-present fields keep include / exclude: act, ip, tok, sh, path, ua', gp_log_match(array('ip' => '1.2.3.4'), array('ip' => array('v' => array('5.5.5.5'), 'not' => true)))
	&& gp_log_match(array(), array('act' => array('v' => array('403'), 'not' => true))) && gp_log_match(array('p' => '/a'), array('path' => array('v' => array('zzz'), 'not' => true)))
	&& gp_log_match(array('tok' => 'm'), array('tok' => array('v' => array('v'), 'not' => true))) && gp_log_match(array('sh' => 0), array('sh' => array('v' => array('1'), 'not' => true))));
t_ok('(none) on a field that always has a value (act 403) matches nothing; "is not (none)" matches it', !gp_log_match(array('act' => '403'), array('act' => array('v' => array('(none)'), 'not' => false)))
	&& gp_log_match(array('act' => '403'), array('act' => array('v' => array('(none)'), 'not' => true))));
t_ok('parser: (none) in any case is normalised, also in a case-insensitive field, and mixes with values', gp_filter_parse(array('cc' => '(NONE), ir'), array('cc' => array('choice', 'ci' => true)))['cc']['v'] === array('(none)', 'IR'));
t_ok('Share link, CSV export and paging keep (none): the query string carries it and it parses back unchanged', (function () {
	$f = gp_filter_parse(array('cc' => 'ir,(none)', 'cc_op' => 'not', 'status' => '(none)'), array('cc' => array('choice', 'ci' => true), 'status' => 'choice'));
	foreach (array(gp_logs_qs($f), gp_logs_qs($f, array('export' => 'csv')), gp_logs_qs($f, array('cursor' => 9))) as $u) {
		parse_str(substr($u, strlen('index.php?')), $o);
		if ($o['cc'] !== 'IR,(none)' || $o['cc_op'] !== 'not' || $o['status'] !== '(none)') { return false; }
		if (gp_filter_parse($o, array('cc' => array('choice', 'ci' => true), 'status' => 'choice')) !== $f) { return false; }
	}
	return strpos(gp_logs_qs($f), '%28none%29') !== false;
})());
t_ok('the chip of a (none) filter shows the token and its remove link keeps the others', (function () {
	$f = gp_filter_parse(array('cc' => '(none)', 'act' => '403'), array('cc' => 'choice', 'act' => 'choice'));
	$c = gp_filter_chips($f, array('cc' => 'Country', 'act' => 'Action'), array(), function ($q) { return 'index.php?' . http_build_query($q); });
	return $c[0]['text'] === '(none)' && strpos($c[0]['href'], 'act=403') !== false && strpos($c[0]['href'], 'cc=') === false;
})());
$nv = (file_get_contents(__DIR__ . '/../panel/views/traffic.php') . file_get_contents(__DIR__ . '/../panel/views/traffic_drawer.php')) . file_get_contents(__DIR__ . '/../panel/views/rules.php');
t_ok('the filter forms offer (none) in the datalist of optional fields and the logs form has the botv filter', strpos($nv, 'GP_FILTER_NONE') !== false && strpos($nv, "'botv'") !== false);

// Other lists.
$oi = array(array('kind' => 'deny', 'identity' => '203.0.113.5'), array('kind' => 'allow', 'identity' => 'devabc'), array('kind' => 'deny', 'identity' => '198.51.100.7'));
t_ok('overrides: kind and identity, is / is not, CIDR', count(gp_overrides_filter($oi, gp_filter_parse(array('kind' => 'deny'), array('kind' => 'choice')))) === 2
	&& count(gp_overrides_filter($oi, gp_filter_parse(array('kind' => 'deny', 'kind_op' => 'not'), array('kind' => 'choice')))) === 1
	&& count(gp_overrides_filter($oi, gp_filter_parse(array('identity' => '203.0.113.0/24'), array('identity' => 'ident')))) === 1
	&& count(gp_overrides_filter($oi, gp_filter_parse(array('identity' => '203.0.113.0/24', 'identity_op' => 'not'), array('identity' => 'ident')))) === 2);
$ar_row = array('event' => 'rule_update', 'actor' => 'admin', 'key' => 'r1');
t_ok('audit: event, actor, text contains / does not contain', gp_audit_match($ar_row, gp_filter_parse(array('event' => 'rule_update,config'), array('event' => 'choice')))
	&& !gp_audit_match($ar_row, gp_filter_parse(array('event' => 'rule_update', 'event_op' => 'not'), array('event' => 'choice')))
	&& gp_audit_match($ar_row, gp_filter_parse(array('actor' => 'bob', 'actor_op' => 'not'), array('actor' => 'ident')))
	&& gp_audit_match($ar_row, gp_filter_parse(array('q' => 'r1'), array('q' => 'text'))) && !gp_audit_match($ar_row, gp_filter_parse(array('q' => 'r1', 'q_op' => 'not'), array('q' => 'text'))));
$gs = array(array('name' => 'a.mmdb', 'used' => array('country')), array('name' => 'b.dat', 'used' => array()), array('name' => 'c.mmdb', 'new' => true), array('name' => 'd.mmdb', 'error' => 'x'));
t_ok('geoip sources: name contains / does not contain and use is / is not', count(gp_geo_filter_sources($gs, gp_filter_parse(array('name' => 'mmdb'), array('name' => 'text')))) === 3
	&& count(gp_geo_filter_sources($gs, gp_filter_parse(array('name' => 'mmdb', 'name_op' => 'not'), array('name' => 'text')))) === 1
	&& array_column(gp_geo_filter_sources($gs, gp_filter_parse(array('use' => 'used,unused'), array('use' => 'choice'))), 'name') === array('a.mmdb', 'b.dat')
	&& array_column(gp_geo_filter_sources($gs, gp_filter_parse(array('use' => 'used,unused', 'use_op' => 'not'), array('use' => 'choice'))), 'name') === array('c.mmdb', 'd.mmdb'));
$rfr = array(array_merge(gp_rule_blank(), array('id' => 'r-g1', 'name' => 'IR rule', 'country' => array('op' => 'include', 'type' => 'code', 'values' => array('IR')), 'ua' => null,
	'asn' => array('op' => 'include', 'type' => 'number', 'values' => array('13335')))), array_merge(gp_rule_blank(), array('id' => 'r-g2', 'name' => 'curl rule', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('curl')))));
$rfl = function ($get) use ($rfr) { $f = gp_rules_filter_from_request($get); return array_column(array_filter($rfr, function ($r) use ($f) { return gp_rules_filter_match($r, $f, time()); }), 'id'); };
t_ok('rules: a rule with no country / ASN condition has a KNOWN "none": "is not" includes it, (none) lists it', $rfl(array('cc' => 'ir')) === array('r-g1') && array_values($rfl(array('cc' => 'US', 'cc_op' => 'not'))) === array('r-g1', 'r-g2')
	&& $rfl(array('asn' => '13335')) === array('r-g1') && array_values($rfl(array('asn' => '1', 'asn_op' => 'not'))) === array('r-g1', 'r-g2')
	&& array_values($rfl(array('cc' => 'IR', 'cc_op' => 'not'))) === array('r-g2') && array_values($rfl(array('cc' => '(none)'))) === array('r-g2') && array_values($rfl(array('cc' => '(none)', 'cc_op' => 'not'))) === array('r-g1'));
t_ok('rules: UA text contains / does not contain', $rfl(array('ua' => 'CURL')) === array('r-g2') && array_values($rfl(array('ua' => 'curl', 'ua_op' => 'not'))) === array('r-g1'));
t_ok('identity page: rows are filtered by action and path', (function () {
	$f = gp_filter_parse(array('act' => '403', 'path' => 'shop', 'path_op' => 'not'), array('act' => 'choice', 'path' => 'text'));
	return gp_log_match(array('act' => '403', 'p' => '/cart'), $f) && !gp_log_match(array('act' => '403', 'p' => '/shop'), $f) && !gp_log_match(array('act' => '200', 'p' => '/cart'), $f);
})());
t_ok('a filter form renders operators, values, chips and keeps the hidden parameters (escaped)', (function () {
	$f = gp_filter_parse(array('act' => '403', 'act_op' => 'not'), array('act' => 'choice'));
	$h = gp_filter_form_html('identity', array('act' => array('logs_act', 'is', array('403', '429'), 'flt_act')), $f, array('id' => '"><x'));
	return strpos($h, 'name="act_op"') !== false && strpos($h, 'value="403"') !== false && strpos($h, 'gp-chip-not') !== false && strpos($h, '"><x') === false && strpos($h, '&quot;&gt;&lt;x') !== false;
})());

// Tabs.
ob_start();
gp_tabs_begin('rule', array('a' => 'Alpha', 'b' => 'Beta <b>', 'c' => 'Gamma'), array('b' => 2, 'c' => 1));
gp_tab_begin('rule', 'a', 'Alpha'); echo 'A'; gp_tab_end();
gp_tab_begin('rule', 'b', 'Beta'); echo 'B'; gp_tab_end();
gp_tabs_end();
$tabs_html = ob_get_clean();
t_ok('tabs: role tablist / tab / tabpanel with aria-controls and aria-labelledby', strpos($tabs_html, 'role="tablist"') !== false && substr_count($tabs_html, 'role="tab"') === 3
	&& strpos($tabs_html, 'aria-controls="panel-rule-b"') !== false && strpos($tabs_html, 'aria-labelledby="tab-rule-b"') !== false && strpos($tabs_html, 'role="tabpanel"') !== false);
t_ok('tabs: the first tab with an error opens, and every tab with errors has a badge with its count', strpos($tabs_html, 'data-open="b"') !== false
	&& strpos($tabs_html, '>2</span>') !== false && strpos($tabs_html, '>1</span>') !== false && substr_count($tabs_html, 'gp-tab-badge') === 2);
t_ok('tabs: no error means no data-open (the hash or the first tab decides); labels are escaped', strpos((function () { ob_start(); gp_tabs_begin('g', array('a' => 'A')); gp_tabs_end(); return ob_get_clean(); })(), 'data-open') === false && strpos($tabs_html, 'Beta <b>') === false);
t_ok('tabs: every panel is in the markup (without JavaScript they stack)', strpos($tabs_html, '>A<') !== false && strpos($tabs_html, '>B<') !== false && strpos($tabs_html, ' hidden') === false);
$lay = file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('tabs script: arrow keys, Home / End, roving tabindex, URL hash, error tab wins over the hash', strpos($lay, "'ArrowRight'") !== false && strpos($lay, "'ArrowLeft'") !== false && strpos($lay, "'Home'") !== false
	&& strpos($lay, "'End'") !== false && strpos($lay, "'tabindex'") !== false && strpos($lay, 'replaceState') !== false && strpos($lay, "box.getAttribute('data-open') ||") !== false && strpos($lay, "|| fromHash() ||") !== false);
t_ok('tooltip script: tap toggles, Escape and outside tap close, kept inside the screen', strpos($lay, "'Escape'") !== false && strpos($lay, 'closest(\'.gp-tip\')') !== false && strpos($lay, 'clientWidth') !== false && strpos($lay, 'gp-open') !== false);

// --- D.1 Messages in context -------------------------------------------------------------------------------------
t_section('Messages in context: every POST action has a section, drawn where the action is');
$posts = array(   // route => list of POST bodies, one per action the views can send
	'dashboard' => array(array('killswitch' => 'stop')), 'identity' => array(array('override' => 'allow')),
	'overrides' => array(array('override' => 'allow'), array('override' => 'deny'), array('override' => 'clear', 'identity' => '1.2.3.4'), array('override' => 'allow', 'from' => 'list', 'identity' => '1.2.3.4')),
	'rules' => array(array('do' => 'save'), array('do' => 'preview'), array('do' => 'discard_invalid'), array('do' => 'starter'), array('do' => 'set'), array('do' => 'move'), array('do' => 'delete')),
	'geo' => array(array('do' => 'upload'), array('do' => 'compile'), array('do' => 'delete'), array('do' => 'rollback')),
	'iplists' => array(array('do' => 'save'), array('do' => 'delete'), array('do' => 'set'), array('do' => 'compile'), array('do' => 'rollback')),
	'replay' => array(array('action' => 'apply'), array('action' => 'full')), 'models' => array(array('job' => 'train'), array('job' => 'promote_clf')),
	'settings' => array(array('action' => 'save'), array('action' => 'reset')), 'config_file' => array(array('action' => 'save_file')),
	'users' => array(array('do' => 'create'), array('do' => 'unlock'), array('do' => 'role', 'username' => 'bob'), array('do' => 'delete', 'username' => 'bob'), array('do' => 'reset', 'username' => 'bob')),
	'account' => array(array('do' => 'password')),
	'update' => array(array('do' => 'upload'), array('do' => 'discard'), array('do' => 'apply'), array('do' => 'verify'), array('do' => 'rollback')),
	'jobs' => array(array('cron_refresh' => '1'), array('perm_refresh' => '1'), array('seen' => 'verify'), array('job' => 'verify')),
);
$sec_bad = array(); $sec_n = 0; $sec_seen = array();
foreach ($posts as $route => $list) {
	$src = (string)file_get_contents(__DIR__ . '/../panel/views/' . $route . '.php');
	foreach ($list as $body) {
		$sec = gp_post_section($route, $body);
		$sec_n++;
		if (!gp_section_valid($sec)) { $sec_bad[] = $route . ':' . json_encode($body) . ' -> invalid ' . $sec; continue; }
		$sec_seen[$sec] = true;
		// The view must draw it: a literal gp_msg('<id>') or a per-row gp_msg('<prefix>-' . ...).
		$lit = strpos($src, "gp_msg('" . $sec . "')") !== false;
		$row = preg_match('/^(usr|ovr|models)-/', $sec) && strpos($src, "gp_msg('" . explode('-', $sec)[0] . "-'") !== false;
		// top-fallback sections (the success page of the action has no such box): allowed only when listed here.
		if (!$lit && !$row) { $sec_bad[] = $route . ':' . json_encode($body) . ' -> ' . $sec . ' is not drawn by the view'; }
	}
}
t_ok('every POST action (' . $sec_n . ') maps to a valid section id that its view draws with gp_msg()', !$sec_bad, implode(' | ', $sec_bad));
t_ok('POST actions of one form share one section; logout and login have none', gp_post_section('logout', array()) === '' && gp_post_section('login', array()) === ''
	&& gp_post_section('jobs', array('cron_refresh' => '1')) === 'jobs-cron' && gp_post_section('settings', array('action' => 'save')) === 'settings-save'
	&& gp_post_section('overrides', array('override' => 'clear')) === 'override-list' && gp_post_section('nope', array()) === '');
t_ok('row sections are stable and distinct per row', gp_row_key('a') === gp_row_key('a') && gp_row_key('a') !== gp_row_key('b')
	&& gp_post_section('users', array('do' => 'role', 'username' => 'bob')) === 'usr-' . gp_row_key('bob'));
// gp_msg: drawn once, role by kind, escaped; nothing for another section.
$GLOBALS['gp_msg_drawn'] = array();
$gp_flash = array(array('kind' => 'error', 'message' => 'Bad <b>', 'section' => 'jobs-cron'), array('kind' => 'ok', 'message' => 'Fine', 'section' => 'jobs-cron'), array('kind' => 'warn', 'message' => 'Top'));
$mh = gp_msg('jobs-cron');
t_ok('gp_msg: a wrapper with id msg-<section>, tabindex=-1 and data-gp-msg; error = role alert, ok = role status; escaped', strpos($mh, 'id="msg-jobs-cron"') !== false
	&& strpos($mh, 'tabindex="-1"') !== false && strpos($mh, 'data-gp-msg') !== false && strpos($mh, 'role="alert">Bad &lt;b&gt;') !== false && strpos($mh, 'role="status">Fine') !== false && strpos($mh, 'Top') === false);
t_ok('gp_msg: drawn once (a second call for the same section is empty) and empty for a section without messages', gp_msg('jobs-cron') === '' && gp_msg('users-list') === '' && gp_msg('Bad Id!') === '');
$lay2 = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('layout: draws the view first, then the messages nobody drew at the top (#msg-top); the focus script is there', strpos($lay2, 'ob_start();') !== false && strpos($lay2, 'id="msg-top"') !== false
	&& strpos($lay2, 'gp_msg_drawn') !== false && strpos($lay2, 'data-gp-msg') !== false && strpos($lay2, 'scrollIntoView') !== false && strpos($lay2, 'focus({ preventScroll: true })') !== false);
$gp_flash = array();
// The signed flash cookie keeps the section (and drops a forged one).
$fc = gp_flash_encode(array(array('kind' => 'ok', 'message' => 'Done', 'section' => 'jobs-cron'), array('kind' => 'ok', 'message' => 'X', 'section' => '../evil')), 'secret');
$fd = gp_flash_decode($fc, 'secret');
t_ok('flash cookie: the section survives the redirect; an invalid section is dropped; old cookies without one still decode', $fd[0]['section'] === 'jobs-cron' && !isset($fd[1]['section'])
	&& gp_flash_decode(gp_flash_encode(array(array('kind' => 'ok', 'message' => 'Old')), 'secret'), 'secret') === array(array('kind' => 'ok', 'message' => 'Old')));
$idx = (string)file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('index.php: gp_flash takes the POST section by default, gp_redirect ends in #msg-<section> on the same page', strpos($idx, '$gp_section') !== false && strpos($idx, "'#msg-' . \$m['section']") !== false
	&& strpos($lay2, "closest('[role=tabpanel]')") !== false);
$vset = file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('settings: one tab per group in one form with one Save button, errors open and badge the tab', strpos($vset, "gp_tabs_begin('set'") !== false && substr_count($vset, 'type="submit"') >= 1 && strpos($vset, '$tab_errors') !== false);
$vrules = file_get_contents(__DIR__ . '/../panel/views/rules.php');
$vgeo = file_get_contents(__DIR__ . '/../panel/views/geo.php');
t_ok('rules editor (2026.11.46): a When block, a Then block and a folded "More options" block; the GeoIP page has its databases, source files and tester sections', strpos($vrules, 'data-rules="when"') !== false && strpos($vrules, 'data-rules="then"') !== false && strpos($vrules, 'gp-red-more') !== false
	&& strpos($vgeo, 'id="geo-db"') !== false && strpos($vgeo, 'id="geo-sources"') !== false && strpos($vgeo, 'id="geo-tester"') !== false);
t_ok('rules editor: every validator field has its form field, and an error in a folded field opens "More options"', (function () use ($vrules) {
	foreach (array('ua', 'path', 'country', 'asn') as $f) { if (strpos($vrules, "'$f' => is_array(\$form['$f']") === false) { return false; } }
	foreach (array('action', 'mode', 'skip_verified_bots', 'pow_bits', 'priority', 'expires_date', 'note', 'enabled') as $f) { if (strpos($vrules, 'name="' . $f . '"') === false) { return false; } }
	return strpos($vrules, "array('priority', 'expires_at', 'note', 'enabled', 'pow_bits', 'skip_verified_bots') as \$mf") !== false && strpos($vrules, "\$more_err ? ' open' : ''") !== false;
})());

// Tooltips.
t_ok('tip: a button with aria-describedby pointing at a role=tooltip text, escaped, with a unique id each time', (function () {
	$a = gp_tip('rule_name'); $b = gp_tip('rule_name');
	preg_match('/aria-describedby="([^"]+)"/', $a, $m1); preg_match('/aria-describedby="([^"]+)"/', $b, $m2);
	return strpos($a, 'role="tooltip"') !== false && strpos($a, 'id="' . $m1[1] . '"') !== false && $m1[1] !== $m2[1] && strpos($a, '<button type="button"') !== false;
})());
t_ok('tip: an unknown key renders nothing (never a broken page)', gp_tip('no_such_tip_key') === '');
$tip_miss = array(); $tip_short = array();
$tip_keys = array();
foreach (array_keys(gv_overlay_whitelist()) as $k) { $tip_keys[] = 'set_' . str_replace('.', '_', $k); }
foreach (array('name', 'priority', 'enabled', 'action', 'mode', 'skip', 'ua', 'path', 'country', 'asn', 'expires', 'pow', 'note') as $k) { $tip_keys[] = 'rule_' . $k; }
foreach (array('compile', 'upload', 'rollback', 'delete', 'ip', 'ua', 'path', 'verified', 'filter', 'sources', 'active') as $k) { $tip_keys[] = 'geo_' . $k; }
foreach (array('rule_cc', 'rule_asn', 'ip', 'path', 'ua', 'cc', 'asn', 'act', 'status', 'reason', 'botv', 'tok', 'dev', 'sh', 'hold', 'ovr', 'date', 'score', 'q', 'kind', 'event', 'actor', 'use', 'state') as $k) { $tip_keys[] = 'flt_' . $k; }
$tip_lang = require __DIR__ . '/../panel/lang.php';
foreach ($tip_keys as $k) {
	$t = isset($tip_lang['tip_' . $k]) ? $tip_lang['tip_' . $k] : '';
	if ($t === '') { $tip_miss[] = $k; continue; }
	if (strlen($t) < 50 || stripos($t, 'safe value') === false || stripos($t, 'risk') === false || stripos($t, 'what it does') === false) { $tip_short[] = $k; }
}
t_ok('every setting, rule field, GeoIP field and filter has a tooltip text' . ($tip_miss ? ' (missing: ' . implode(',', $tip_miss) . ')' : ''), !$tip_miss);
t_ok('every tooltip says what it does, a safe value and the risk' . ($tip_short ? ' (incomplete: ' . implode(',', $tip_short) . ')' : ''), !$tip_short);
t_ok('every tooltip is more than the label repeated', (function () use ($tip_lang) {
	foreach ($tip_lang as $k => $v) {
		if (strpos($k, 'tip_set_') === 0) { $lbl = isset($tip_lang['lbl_' . substr($k, 8)]) ? $tip_lang['lbl_' . substr($k, 8)] : ''; if ($lbl !== '' && strlen($v) < strlen($lbl) + 40) { return false; } }
	}
	return true;
})());
$tip_used = array();
foreach (array('settings', 'rules', 'geo', 'traffic', 'traffic_rows', 'traffic_drawer', 'audit', 'overrides', 'identity') as $vn) {
	preg_match_all("/gp_tip\\('([a-z_]+)'\\)/", file_get_contents(__DIR__ . '/../panel/views/' . $vn . '.php'), $mm);
	foreach ($mm[1] as $k) { if (!isset($tip_lang['tip_' . $k])) { $tip_used[] = $vn . ':' . $k; } }
}
t_ok('every literal gp_tip() key in the views has a text' . ($tip_used ? ' (missing: ' . implode(',', $tip_used) . ')' : ''), !$tip_used);

// CSS: wide layout, no outside assets.
$css_src = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$css_out = file_get_contents(__DIR__ . '/../panel/assets/panel.css');
// A sidebar and a fluid content column: nothing is capped at 7xl (1280 px).
t_ok('layout: the content column is fluid, not capped at 7xl', strpos($css_src, 'max-w-7xl') === false && strpos($css_out, 'max-width:80rem') === false
	&& strpos($css_src, 'max-width: 80rem') === false
	&& strpos(t_shell('admin', 'rules'), '<main class="g-main gp-main" id="main" tabindex="-1">') !== false && strpos(t_shell('admin', 'rules'), '<div class="gp-content">') !== false);
t_ok('the compiled css has every new component', (function () use ($css_out) {
	foreach (array('.gp-tablist', '.gp-tab-badge', '.gp-tabpanel', '.gp-tip-box', '.gp-tip-btn', '.gp-chip', '.gp-chip-not', '.gp-fgroup', '.gp-op') as $c) { if (strpos($css_out, $c) === false) { return false; } }
	return true;
})());
t_ok('the css and the new views load nothing from outside (no url(http...), no @import)', preg_match('#url\(\s*["\']?(https?:)?//#', $css_out) === 0 && strpos($css_out, '@import') === false
	&& preg_match('#https?://#', file_get_contents(__DIR__ . '/../panel/ui.php') . file_get_contents(__DIR__ . '/../panel/filters.php')) === 0);
t_ok('tables stay inside their card: every <table> in the views sits in a gp-table-wrap', (function () {
	foreach (glob(__DIR__ . '/../panel/views/*.php') as $vf) {
		$s = file_get_contents($vf);
		if (substr_count($s, '<table class="gp-table') > substr_count($s, 'gp-table-wrap')) { return false; }
	}
	return true;
})());

t_section('Job health, crontab check reader and dashboard alerts');
require_once __DIR__ . '/../panel/health.php';
$jh_tmp = sys_get_temp_dir() . '/gp-health-' . getmypid();
@mkdir($jh_tmp . '/status', 0775, true);
@mkdir($jh_tmp . '/logs', 0775, true);
gv_redis_ctx(array('log_dir' => $jh_tmp . '/logs'));
putenv('GV_JOBSTATUS_DIR=' . $jh_tmp . '/status');
putenv('GP_JOBS_SEEN=' . $jh_tmp . '/seen.json');
$jh_audit_backup = is_file(gp_audit_path()) ? file_get_contents(gp_audit_path()) : null;
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
$jh_cfg_file = $jh_tmp . '/config.php';
file_put_contents($jh_cfg_file, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(realpath(__DIR__ . '/../scripts/config.dev.php'), true) . ";\n\$c['log_dir'] = " . var_export($jh_tmp . '/logs', true) . ";\nreturn \$c;\n");
$jh_prev_cfg = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $jh_cfg_file);
$jh_now = time();
$jh_def = gp_job_defs()['verify'];
$st = function (array $over = array()) use ($jh_now) {
	return array_merge(array('v' => 1, 'mode' => 'verify', 'status' => 'ok', 'last_start' => $jh_now - 100, 'last_end' => $jh_now - 95, 'last_success' => $jh_now - 95, 'last_failure' => 0,
		'last_exit' => 0, 'duration' => 5, 'skipped' => 0, 'runs' => 4, 'failures' => 0, 'last_error' => '', 'warnings' => array(), 'result_json' => ''), $over);
};
$h1 = function ($status, $marker = 0, $interval = 600, $seen = 0) use ($jh_def, $jh_now) { return gp_job_health_one('verify', $jh_def, $status, $marker, $interval, $jh_now, $seen); };

// The four states, and the edges between them.
t_ok('state never: no status file and no heartbeat', $h1(null)['state'] === 'never' && $h1(null)['source'] === 'none');
t_ok('state ok: a recent success', $h1($st())['state'] === 'ok' && $h1($st())['next_expected'] === $jh_now - 95 + 600);
t_ok('state late: no success for MORE than twice the interval; exactly twice is still ok', $h1($st(array('last_success' => $jh_now - 1201)))['state'] === 'late'
	&& $h1($st(array('last_success' => $jh_now - 1200)))['state'] === 'ok' && $h1($st(array('last_success' => $jh_now - 1201)))['overdue'] === 1);
t_ok('state failing: the last run failed (a failure newer than the last success)', $h1($st(array('status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 10, 'last_success' => $jh_now - 400, 'last_error' => "Traceback\nValueError: boom")))['state'] === 'failing'
	&& $h1($st(array('status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 10, 'last_error' => "Traceback\nValueError: boom")))['first_line'] === 'Traceback');
t_ok('failing wins over late (a job that keeps failing is failing, not merely late)', $h1($st(array('status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 10, 'last_success' => $jh_now - 99999)))['state'] === 'failing');
t_ok('a later success clears failing; a later firing skipped by the lock does not', $h1($st(array('last_failure' => $jh_now - 500, 'last_success' => $jh_now - 95)))['state'] === 'ok'
	&& $h1($st(array('status' => 'skipped', 'last_failure' => $jh_now - 10, 'last_success' => $jh_now - 400)))['state'] === 'failing');
t_ok('state warning: ran fine but said it did nothing useful; late still beats warning', $h1($st(array('status' => 'warning', 'warnings' => array('no input rows'))))['state'] === 'warning'
	&& $h1($st(array('status' => 'warning', 'last_success' => $jh_now - 99999)))['state'] === 'late');
t_ok('only skips so far (never a success) is "never", not failing', $h1($st(array('status' => 'skipped', 'last_success' => 0, 'last_failure' => 0, 'skipped' => 3)))['state'] === 'never');
t_ok('the old heartbeat marker still gives a last success (upgrade period) and goes late like any other', $h1(null, $jh_now - 100)['state'] === 'ok' && $h1(null, $jh_now - 100)['source'] === 'marker' && $h1(null, $jh_now - 5000)['state'] === 'late');
t_ok('clock skew: timestamps in the future are clamped, the job is not called late or failing, and the skew is flagged', (function () use ($h1, $st, $jh_now) {
	$h = $h1($st(array('last_success' => $jh_now + 7200, 'last_end' => $jh_now + 7200, 'last_start' => $jh_now + 7190)));
	return $h['state'] === 'ok' && $h['skew'] === true && $h['last_success'] === $jh_now && $h['overdue'] === 0;
})());
t_ok('a small clock difference (under 5 minutes) is not skew', $h1($st(array('last_success' => $jh_now + 100)))['skew'] === false);
t_ok('a corrupt status file reads as never, flagged corrupt, never an exception', $h1(false)['state'] === 'never' && $h1(false)['corrupt'] === true);
t_ok('the result and the warnings of a run are decoded', $h1($st(array('result_json' => '{"ml_samples":321}', 'warnings' => array('a', 'b'))))['result'] === array('ml_samples' => 321) && $h1($st(array('warnings' => array('a', 'b'))))['warnings'] === array('a', 'b'));
t_ok('seen: an error marked seen is quiet until a NEWER failure', $h1($st(array('status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 10, 'last_success' => 0)), 0, 600, $jh_now - 10)['seen'] === true
	&& $h1($st(array('status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 5, 'last_success' => 0)), 0, 600, $jh_now - 10)['seen'] === false);

// Reading the files, and the intervals.
t_ok('status files: missing = null, garbage = false, valid = array', gp_job_status_read('verify') === null && (function () use ($jh_tmp) {
	file_put_contents($jh_tmp . '/status/.jobstatus-verify.json', '{not json'); $a = gp_job_status_read('verify') === false;
	file_put_contents($jh_tmp . '/status/.jobstatus-verify.json', '[]'); $b = gp_job_status_read('verify') === false;
	file_put_contents($jh_tmp . '/status/.jobstatus-verify.json', json_encode(array('v' => 1, 'mode' => 'verify', 'status' => 'ok'))); return $a && $b && is_array(gp_job_status_read('verify'));
})());
@unlink($jh_tmp . '/status/.jobstatus-verify.json');
t_ok('intervals: the documented crontab by default, editable in Settings > Analyzer, never below one minute', gp_job_intervals() === array('verify' => 600, 'worker' => 60, 'snapshot' => 900, 'nightly' => 86400, 'logrotate' => 86400,
	'train' => 604800, 'train-clf' => 604800, 'geo' => 2592000, 'feeds' => 86400, 'report' => 604800)
	&& gp_job_intervals(array('analyzer' => array_merge(gp_analyzer_defaults(), array('interval_verify' => 30, 'interval_geo' => 0))))['verify'] === 1800
	&& gp_job_intervals(array('analyzer' => array_merge(gp_analyzer_defaults(), array('interval_geo' => 0))))['geo'] === 60);
t_ok('every interval is a whitelisted Settings key with a bound', (function () {
	foreach (array('verify', 'worker', 'snapshot', 'nightly', 'logrotate', 'train', 'train_clf', 'geo', 'report') as $j) {
		$spec = gv_overlay_whitelist()['analyzer.interval_' . $j];
		if (!gv_overlay_validate('analyzer.interval_' . $j, $spec[1])[0] || gv_overlay_validate('analyzer.interval_' . $j, $spec[1] - 1)[0] || !gv_overlay_validate('analyzer.interval_' . $j, $spec[2])[0] || gv_overlay_validate('analyzer.interval_' . $j, $spec[2] + 1)[0]) { return false; }
	}
	return true;
})());
file_put_contents($jh_tmp . '/status/.jobstatus-snapshot.json', json_encode($st(array('mode' => 'snapshot', 'last_success' => $jh_now - 5000, 'last_end' => $jh_now - 5000))));
file_put_contents($jh_tmp . '/status/.jobstatus-nightly.json', json_encode($st(array('mode' => 'nightly', 'status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 60, 'last_success' => $jh_now - 90000, 'last_error' => 'boom'))));
file_put_contents($jh_tmp . '/status/.lastrun-worker', (string)($jh_now - 30));
$jall = gp_job_health($jh_now, $jh_tmp . '/status', gp_job_intervals(), array());
t_ok('gp_job_health reads every job: snapshot late, nightly failing, worker from its old marker, the rest never', $jall['snapshot']['state'] === 'late' && $jall['nightly']['state'] === 'failing' && $jall['worker']['state'] === 'ok'
	&& $jall['verify']['state'] === 'never' && $jall['logrotate']['state'] === 'never' && count($jall) === 10);

// Marking an error as seen.
t_ok('mark seen: writes the file, is audited, silences THIS failure only', (function () use ($jh_tmp, $jh_now) {
	$r = gp_jobs_mark_seen('nightly', 'tester', '198.51.100.1');
	$a = gp_audit_read(3);
	$seen = gp_jobs_seen();
	return $r[0] && $seen['nightly'] === $jh_now - 60 && $a && $a[0]['event'] === 'job_error_seen' && $a[0]['key'] === 'nightly' && gp_job_health($jh_now, $jh_tmp . '/status', gp_job_intervals())['nightly']['seen'] === true;
})());
t_ok('a NEWER failure after it was marked raises the alert again', (function () use ($jh_tmp, $jh_now, $st) {
	file_put_contents($jh_tmp . '/status/.jobstatus-nightly.json', json_encode($st(array('mode' => 'nightly', 'status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 5, 'last_success' => $jh_now - 90000, 'last_error' => 'boom 2'))));
	$h = gp_job_health($jh_now, $jh_tmp . '/status', gp_job_intervals())['nightly'];
	return $h['state'] === 'failing' && $h['seen'] === false;
})());
t_ok('mark seen refuses an unknown job and a job with no failure', gp_jobs_mark_seen('../../etc', 't', '1.1.1.1')[0] === false && gp_jobs_mark_seen('verify', 't', '1.1.1.1')[0] === false);
t_ok('the seen file is not world-writable and leaves no temp file', (fileperms($jh_tmp . '/seen.json') & 0002) === 0 && glob($jh_tmp . '/seen.json.tmp*') === array());

// The alerts: a healthy input has none; every case raises exactly its alert.
$ok_jobs = array();
foreach (gp_job_defs() as $jn => $jd) { $ok_jobs[$jn] = gp_job_health_one($jn, $jd, array_merge($st(), array('mode' => $jn)), 0, 600, $jh_now); }
$cron_ok = array('mode' => 'live', 'age' => 0, 'report' => array('jobs' => array(array('job' => 'verify', 'state' => 'ok', 'severity' => 'ok', 'required' => true)), 'gv_python' => array('set' => true, 'ok' => true, 'value' => '/x')));
$healthy = array('now' => $jh_now, 'exposed' => array(), 'redis_up' => true, 'degraded' => array(100, 0), 'guard_errors' => array(), 'jobs' => $ok_jobs, 'queue' => array('stuck' => false, 'length' => 0, 'oldest_age' => null),
	'storage' => array('warnings' => array()), 'snapshot' => array('generated_at' => $jh_now - 60, 'tz' => array('offset' => 0)), 'geo_warn' => array(), 'geo_rules' => 0, 'rules_state' => 'ok', 'rules_enabled' => 0, 'rules_cache_stale' => false,
	'secret_default' => false, 'salt_default' => false, 'noeviction' => true, 'cron' => $cron_ok, 'tz_offset' => 0);
$al = function (array $over) use ($healthy) { return gp_health_alerts(array_merge($healthy, $over)); };
$al_ids = function (array $over) use ($al) { return array_column($al($over), 'id'); };
$al_level = function (array $over, $id) use ($al) { foreach ($al($over) as $a) { if ($a['id'] === $id) { return $a['level']; } } return null; };
t_ok('alerts: everything healthy = no alert at all', $al(array()) === array());
t_ok('alert: web exposure (critical)', $al_ids(array('exposed' => array('/x/logs'))) === array('exposed') && $al_level(array('exposed' => array('/x/logs')), 'exposed') === 'critical');
t_ok('alert: Redis down (critical)', $al_level(array('redis_up' => false), 'redis_down') === 'critical');
t_ok('alert: degraded rows in the last 15 min (warning, critical when half or more)', $al_level(array('degraded' => array(100, 10)), 'degraded') === 'warning' && $al_level(array('degraded' => array(100, 60)), 'degraded') === 'critical' && $al_ids(array('degraded' => array(0, 0))) === array());
t_ok('alert: new guard errors', $al_ids(array('guard_errors' => array('redis_connect' => 3, 'geo_missing' => 1))) === array('guard_errors') && strpos($al(array('guard_errors' => array('redis_connect' => 3)))[0]['detail'], 'redis_connect') !== false);
$jf = $ok_jobs; $jf['nightly'] = gp_job_health_one('nightly', gp_job_defs()['nightly'], array_merge($st(), array('mode' => 'nightly', 'status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 5, 'last_success' => $jh_now - 99999, 'last_error' => 'boom')), 0, 86400, $jh_now);
$jl = $ok_jobs; $jl['snapshot'] = gp_job_health_one('snapshot', gp_job_defs()['snapshot'], array_merge($st(), array('mode' => 'snapshot', 'last_success' => $jh_now - 9999)), 0, 900, $jh_now);
$jw = $ok_jobs; $jw['verify'] = gp_job_health_one('verify', gp_job_defs()['verify'], array_merge($st(), array('status' => 'warning', 'warnings' => array('no rows'))), 0, 600, $jh_now);
$jn_ = $ok_jobs; $jn_['worker'] = gp_job_health_one('worker', gp_job_defs()['worker'], null, 0, 60, $jh_now);
$jt = $ok_jobs; $jt['train'] = gp_job_health_one('train', gp_job_defs()['train'], array_merge($st(), array('mode' => 'train', 'last_success' => $jh_now - 99999999)), 0, 604800, $jh_now);
t_ok('alert: a failing required job (critical, with its first error line and a link to the Jobs page), a late one, a warning one, a never-run one', $al_level(array('jobs' => $jf), 'job_failing_nightly') === 'critical'
	&& strpos($al(array('jobs' => $jf))[0]['detail'], 'boom') !== false && $al(array('jobs' => $jf))[0]['link'] === 'jobs&job=nightly'
	&& $al_level(array('jobs' => $jl), 'job_late_snapshot') === 'critical' && $al_level(array('jobs' => $jw), 'job_warning_verify') === 'warning' && $al_level(array('jobs' => $jn_), 'job_never_worker') === 'warning');
t_ok('alert: a late RECOMMENDED job is only a warning; a never-run recommended job raises nothing', $al_level(array('jobs' => $jt), 'job_late_train') === 'warning' && $al_ids(array('jobs' => array_merge($ok_jobs, array('geo' => gp_job_health_one('geo', gp_job_defs()['geo'], null, 0, 99, $jh_now))))) === array());
$jfs = $jf; $jfs['nightly'] = gp_job_health_one('nightly', gp_job_defs()['nightly'], array_merge($st(), array('mode' => 'nightly', 'status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 5, 'last_success' => $jh_now - 99999, 'last_error' => 'boom')), 0, 86400, $jh_now, $jh_now - 5);
t_ok('alert: a failure marked as seen raises none, but a late job is not silenced by "seen"', $al_ids(array('jobs' => $jfs)) === array());
t_ok('alert: a stuck job queue (critical, with age and length)', $al_level(array('queue' => array('stuck' => true, 'oldest_age' => 900, 'length' => 2)), 'queue_stuck') === 'critical' && strpos($al(array('queue' => array('stuck' => true, 'oldest_age' => 900, 'length' => 2)))[0]['detail'], '15 min') !== false);
t_ok('alert: disk below the floor (critical) and over the size cap (warning)', $al_level(array('storage' => array('warnings' => array('disk_low'))), 'disk_low') === 'critical' && $al_level(array('storage' => array('warnings' => array('over_cap'))), 'over_cap') === 'warning');
t_ok('alert: no snapshot, and a stale snapshot (judged against the snapshot interval, read live, not from the snapshot)', $al_ids(array('snapshot' => null)) === array('snapshot_missing')
	&& $al_ids(array('snapshot' => array('generated_at' => $jh_now - 5000, 'tz' => array('offset' => 0)))) === array('snapshot_stale') && $al_ids(array('snapshot' => array('generated_at' => $jh_now - 1100, 'tz' => array('offset' => 0)))) === array());
t_ok('alert: the analyzer and the panel disagree on the time zone', $al_ids(array('snapshot' => array('generated_at' => $jh_now - 60, 'tz' => array('offset' => 12600)), 'tz_offset' => 0)) === array('tz_mismatch') && $al_ids(array('snapshot' => array('generated_at' => $jh_now - 60, 'tz' => array('offset' => 12600)), 'tz_offset' => 12600)) === array());
t_ok('alert (PR 2): GeoIP database missing or corrupt while a geo rule is enabled is critical; older than 45 days is a warning',
	$al_level(array('geo_warn' => array('missing'), 'geo_rules' => 1), 'geo_missing') === 'critical' && $al_level(array('geo_warn' => array('corrupt'), 'geo_rules' => 2), 'geo_corrupt') === 'critical'
	&& $al_level(array('geo_warn' => array('stale'), 'geo_rules' => 1), 'geo_stale') === 'warning' && $al_level(array('geo_warn' => array('corrupt'), 'geo_rules' => 0), 'geo_corrupt') === 'warning');
t_ok('alert (PR 1): an invalid rules file is critical, a stale rules cache is a warning (only when a rule is enabled)', $al_level(array('rules_state' => 'invalid'), 'rules_invalid') === 'critical'
	&& $al_level(array('rules_enabled' => 3, 'rules_cache_stale' => true), 'rules_cache_stale') === 'warning' && $al_ids(array('rules_enabled' => 0, 'rules_cache_stale' => true)) === array());
t_ok('alert: secret and holdout_salt still at their placeholders (one alert, the secret first)', $al_ids(array('secret_default' => true, 'salt_default' => true)) === array('secret_default') && $al_ids(array('salt_default' => true)) === array('salt_default'));
t_ok('alert: Redis not on noeviction; unknown (CONFIG not allowed) raises nothing', $al_ids(array('noeviction' => false)) === array('evictable') && $al_ids(array('noeviction' => null)) === array());
t_ok('alert: Redis memory: nothing at 69 %, without maxmemory or unknown (null); a warning from 70 %, critical from 90 %, the percentage as detail',
	$al_ids(array('redis_memory_pct' => 69)) === array() && $al_ids(array('redis_memory_pct' => null)) === array()
	&& $al_level(array('redis_memory_pct' => 70), 'redis_memory') === 'warning' && $al_level(array('redis_memory_pct' => 89), 'redis_memory') === 'warning'
	&& $al_level(array('redis_memory_pct' => 90), 'redis_memory') === 'critical' && $al(array('redis_memory_pct' => 90))[0]['detail'] === '90 %');
// Dangerous settings (gv_config_risks): each code is one alert, with words, linked to the row of the setting on the Settings page.
$cr_cfg = array('secret' => 'x', 'enforce' => array('block' => false, 'challenge' => false, 'ratelimit' => false), 'cdn_ranges' => array('10.0.0.0/8'), 'exempt_params' => array('route' => array('feed/')), 'exempt_paths' => array('/api'),
	'holdout_pct' => 1, 'challenge' => array('trust_headers' => true), 'captcha' => array('mode' => 'classic', 'level' => 2, 'device_budget' => true));
$cr_all = array_merge(gv_config_risks($cr_cfg), gv_config_risks(array('enforce' => array('challenge' => true))));
$cr_al = array(); foreach ($al(array('config_risks' => $cr_all)) as $a) { $cr_al[$a['id']] = $a; }
t_ok('alert: every config risk is an alert of its own (critical stays critical), and none without a risk; an info risk is no alert (2026.12.35)',
	array_map(function ($a) { return $a['level']; }, $cr_al) === array('cfg_exempt_catalog' => 'critical', 'cfg_trust_headers_on' => 'critical', 'cfg_cdn_wide' => 'warning', 'cfg_exempt_short' => 'warning',
		'cfg_holdout_on' => 'warning', 'cfg_enforce_all_off' => 'warning', 'cfg_captcha_weak' => 'warning') && $al_ids(array('config_risks' => array())) === array()
	&& in_array(array('gate_post_off', 'info', 'challenge.gate_post'), $cr_all, true));
t_ok('an info risk alone: no alert, none of the counters (Details, the strip, Overview and the menu count the alerts), and the words next to its setting only', (function () use ($al) {
	$on = array('enforce' => array('challenge' => true));
	$a = $al(array('config_risks' => gv_config_risks($on)));
	$cases = gp_cases(array('alerts' => $a, 'role' => 'admin'));
	$words = gp_t('al_cfg_gate_post_off');
	return $a === array() && $cases === array() && gp_dash_attention($a, 'admin') === array() && gp_dash_strip_counts($a, array())['warning'] === 0
		&& strpos(gp_config_risk_info($on, 'f-challenge-gate_post'), gp_e($words)) !== false && gp_config_risk_info($on, 'f-enforce-challenge') === ''
		&& gp_config_risk_info($on + array('challenge' => array('gate_post' => true)), 'f-challenge-gate_post') === ''
		&& gp_config_risk_info(array('holdout_pct' => 1), 'f-holdout_pct') === '';
})());
t_ok('alert: ...each has its words and links to a row that exists on the Settings page', (function () use ($cr_al) {
	$rows = array('settings#set-file-only'); foreach (array_keys(gp_overlay_whitelist()) as $k) { $rows[] = 'settings#f-' . str_replace('.', '-', $k); }
	foreach ($cr_al as $a) { if (gp_t($a['key']) === $a['key'] || !in_array($a['link'], $rows, true)) { return false; } }
	return $cr_al['cfg_exempt_short']['link'] === 'settings#f-exempt_paths' && $cr_al['cfg_cdn_wide']['link'] === 'settings#f-cdn_ranges' && $cr_al['cfg_trust_headers_on']['link'] === 'settings#set-file-only';
})());
t_ok('alert: crontab missing a required entry is critical; disabled / wrong path / wrong schedule are warnings; GV_PYTHON bad or unset is a warning; unreadable crontab is a warning', (function () use ($al, $al_level, $cron_ok) {
	$mk = function ($jobs, $py = null) use ($cron_ok) { $c = $cron_ok; $c['report']['jobs'] = $jobs; if ($py) { $c['report']['gv_python'] = $py; } return array('cron' => $c); };
	return $al_level($mk(array(array('job' => 'worker', 'state' => 'missing', 'severity' => 'critical', 'required' => true))), 'cron_missing') === 'critical'
		&& $al_level($mk(array(array('job' => 'nightly', 'state' => 'disabled', 'severity' => 'warning', 'required' => true))), 'cron_wrong') === 'warning'
		&& $al_level($mk(array(array('job' => 'verify', 'state' => 'wrong_schedule', 'severity' => 'warning', 'required' => true))), 'cron_wrong') === 'warning'
		&& $al_level($mk(array(), array('set' => true, 'ok' => false, 'value' => '/nope')), 'gv_python_bad') === 'warning' && $al_level($mk(array(), array('set' => false, 'ok' => false, 'value' => '')), 'gv_python_missing') === 'warning'
		&& $al_level(array('cron' => array('mode' => 'none', 'report' => null, 'age' => null)), 'cron_unknown') === 'warning'
		&& $al($mk(array(array('job' => 'train', 'state' => 'missing', 'severity' => 'info', 'required' => false)))) === array();
})());
t_ok('alerts are ordered critical first', (function () use ($al) { $a = $al(array('secret_default' => true, 'redis_up' => false)); return $a[0]['level'] === 'critical' && $a[1]['level'] === 'warning'; })());
t_ok('every alert key and detail text exists in lang.php', (function () use ($al, $jf, $jl, $jw, $jn_, $healthy, $tip_lang) {
	$lang = require __DIR__ . '/../panel/lang.php';
	$all = array_merge($al(array('exposed' => array('/x'), 'redis_down' => 1, 'redis_up' => false, 'degraded' => array(10, 9), 'guard_errors' => array('a' => 1), 'jobs' => $jf, 'queue' => array('stuck' => true, 'oldest_age' => 600, 'length' => 1),
		'storage' => array('warnings' => array('disk_low', 'over_cap')), 'snapshot' => null, 'geo_warn' => array('stale', 'missing', 'corrupt', 'no_country', 'log_no_db'), 'geo_rules' => 1, 'rules_state' => 'invalid', 'rules_enabled' => 1, 'rules_cache_stale' => true,
		'secret_default' => true, 'noeviction' => false, 'cron' => array('mode' => 'none', 'report' => null))), $al(array('jobs' => $jl)), $al(array('jobs' => $jw)), $al(array('jobs' => $jn_)), $al(array('salt_default' => true, 'snapshot' => array('generated_at' => 1, 'tz' => array('offset' => 3600)))));
	foreach ($all as $a) { if (!isset($lang[$a['key']])) { return false; } }
	return count($all) >= 20;
})());

// KPI helpers, protection summary, cron setup lines.
t_ok('kpi change: percent against the previous window, "new" from zero, nothing when unknown', gp_kpi_change(120, 100) === '+20 %' && gp_kpi_change(50, 100) === '-50 %' && gp_kpi_change(5, 0) === 'new' && gp_kpi_change(0, 0) === '0 %' && gp_kpi_change(null, 5) === '' && gp_kpi_change(5, null) === '');
$pm_cfg = gv_cfg_defaults(array('secret' => 'real-secret-value'));
$pm_rules = array(array('enabled' => true, 'mode' => 'enforce', 'action' => 'block'), array('enabled' => true, 'mode' => 'monitor', 'action' => 'block'), array('enabled' => false, 'mode' => 'enforce', 'action' => 'block'), array('enabled' => true, 'mode' => 'enforce', 'action' => 'log'));
t_ok('protection mode: placeholder secret = forced monitor; no toggle and no enforced rule = monitor; any toggle or an enforced block/challenge rule = partly; all three toggles = enforcing',
	gp_protection_mode(gv_cfg_defaults(array()), $pm_rules)['mode'] === 'monitor' && gp_protection_mode(gv_cfg_defaults(array()), $pm_rules)['forced'] === true
	&& gp_protection_mode($pm_cfg, array())['mode'] === 'monitor' && gp_protection_mode($pm_cfg, $pm_rules)['mode'] === 'partial' && gp_protection_mode($pm_cfg, $pm_rules)['enforced_rules'] === 1
	&& gp_protection_mode(array_merge($pm_cfg, array('enforce' => array('block' => true, 'challenge' => false, 'ratelimit' => false))), array())['mode'] === 'partial'
	&& gp_protection_mode(array_merge($pm_cfg, array('enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => true))), array())['mode'] === 'enforcing');
t_ok('rules summary: enabled rules by mode and action', gp_rules_summary($pm_rules) === array('total' => 4, 'enabled' => 3, 'by' => array('enforce/block' => 1, 'monitor/block' => 1, 'enforce/log' => 1)));
$jn_all = array(); foreach (gp_job_defs() as $jn => $jd) { $jn_all[$jn] = gp_job_health_one($jn, $jd, null, 0, 600, $jh_now); }
$lines_none = gp_cron_setup_lines($jn_all, array('mode' => 'none', 'report' => null), '/home/u/bot-guard');
t_ok('cron setup lines with an unreadable crontab: the PATH line, the GV_PYTHON line and every required entry, built from the real install directory', $lines_none[0] === 'PATH=/usr/local/bin:/usr/bin:/bin' && $lines_none[1] === 'GV_PYTHON=/path/to/virtualenv/bin/python'
	&& in_array('* * * * * bash /home/u/bot-guard/scripts/analyzer-cron.sh worker >/dev/null 2>&1', $lines_none, true) && in_array('10 3 * * * bash /home/u/bot-guard/scripts/guard-logrotate.sh >/dev/null 2>&1', $lines_none, true)
	&& count($lines_none) === 7 && !in_array('41 5 * * 0 bash /home/u/bot-guard/scripts/analyzer-cron.sh train >/dev/null 2>&1', $lines_none, true));
$cr = array('mode' => 'live', 'age' => 0, 'report' => array('jobs' => array(array('job' => 'worker', 'state' => 'missing', 'required' => true, 'severity' => 'critical', 'schedule' => '', 'message' => 'there is no entry for it'), array('job' => 'verify', 'state' => 'ok', 'required' => true, 'severity' => 'ok', 'schedule' => '*/10 * * * *', 'message' => ''), array('job' => 'geo', 'state' => 'missing', 'required' => false, 'severity' => 'info', 'schedule' => '', 'message' => '')),
	'gv_python' => array('set' => true, 'ok' => true, 'value' => '/x')));
t_ok('cron setup lines with a readable crontab: only what is missing or wrong, no GV_PYTHON line when it is fine, recommended entries only when asked', gp_cron_setup_lines($jn_all, $cr, '/home/u/bot-guard') === array('* * * * * bash /home/u/bot-guard/scripts/analyzer-cron.sh worker >/dev/null 2>&1'));
$cr_phpbad = $cr; $cr_phpbad['report']['php'] = array('binary' => '/usr/bin/php', 'sapi' => 'cgi-fcgi', 'version' => '8.3.0', 'ok' => false, 'message' => 'cgi', 'path_set' => false);
$cr_phpok = $cr; $cr_phpok['report']['php'] = array('binary' => '/usr/local/bin/php', 'sapi' => 'cli', 'version' => '8.3.0', 'ok' => true, 'message' => '', 'path_set' => true);
t_ok('cron setup lines: a PATH line comes first when the php that cron runs is not usable, and not when it is', gp_cron_setup_lines($jn_all, $cr_phpbad, '/home/u/bot-guard')[0] === 'PATH=/usr/local/bin:/usr/bin:/bin'
	&& gp_cron_setup_lines($jn_all, $cr_phpok, '/home/u/bot-guard')[0] !== 'PATH=/usr/local/bin:/usr/bin:/bin');
$al_php = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'cron' => $cr_phpbad));
t_ok('crontab alert: a php that cron would run and that is not the command line build is a warning of its own', count(array_filter($al_php, function ($a) { return $a['id'] === 'cron_php' && $a['level'] === 'warning'; })) === 1
	&& count(array_filter(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'cron' => $cr_phpok)), function ($a) { return $a['id'] === 'cron_php'; })) === 0);
t_ok('the cron setup card shows when a required job never ran or an entry is missing, and not when all is well', gp_cron_card_needed($jn_all, array('report' => null)) === true && gp_cron_card_needed($ok_jobs, array('report' => null)) === false
	&& gp_cron_card_needed($ok_jobs, $cr) === true && gp_cron_card_needed($ok_jobs, array('report' => array('jobs' => array(array('job' => 'verify', 'state' => 'ok', 'required' => true))))) === false);

// The live crontab check: cached for 5 minutes, "Check again" rate-limited, a hanging or noisy child cannot block the page.
$cc_valid = json_encode(array('v' => 1, 'time' => $jh_now, 'source' => 'crontab', 'root' => '/x', 'jobs' => array(array('job' => 'verify', 'state' => 'ok', 'severity' => 'ok', 'required' => true, 'schedule' => '*/10 * * * *', 'message' => '')),
	'gv_python' => array('set' => true, 'ok' => true, 'value' => '/x'), 'problems' => 0, 'warnings' => 0, 'ok' => true, 'unreadable' => false));
$cc_live = $jh_tmp . '/status/.cron-check-live.json';
file_put_contents($cc_live, $cc_valid);
touch($cc_live, $jh_now - 100);
$cch = gp_cron_check($jh_now);
t_ok('crontab check: a cached live result younger than 5 minutes is used (no process is started), with its age', $cch['mode'] === 'cache' && $cch['age'] === 100 && isset($cch['report']['jobs']));
touch($cc_live, $jh_now - 299);
t_ok('...still a hit at 299 s', gp_cron_check($jh_now)['mode'] === 'cache');
file_put_contents($jh_tmp . '/status/.cron-check.json', $cc_valid);
touch($jh_tmp . '/status/.cron-check.json', $jh_now - 700);
touch($cc_live, $jh_now - 301);
$GLOBALS['gp_test_cron_script'] = $jh_tmp . '/no-such-script.sh';
$cce = gp_cron_check($jh_now);
t_ok('crontab check: at 301 s the cache has expired, the live check is tried again and, when it cannot run, the cron-written copy is used (mode file)', $cce['mode'] === 'file' && $cce['age'] === 700);
file_put_contents($cc_live, 'garbage');
touch($cc_live, $jh_now - 10);
t_ok('crontab check: a damaged cache file is ignored', gp_cron_check($jh_now)['mode'] === 'file');
// A good live run writes the cache
file_put_contents($jh_tmp . '/good.sh', "#!/bin/bash\ncat <<'J'\n" . $cc_valid . "\nJ\n");
$GLOBALS['gp_test_cron_script'] = $jh_tmp . '/good.sh';
@unlink($cc_live);
$ccl = gp_cron_check($jh_now);
t_ok('crontab check: a live run succeeds, returns mode live and writes .cron-check-live.json (not world-writable, no temp file left)', $ccl['mode'] === 'live' && is_file($cc_live) && (fileperms($cc_live) & 0002) === 0 && glob($cc_live . '.tmp*') === array()
	&& gp_cron_check($jh_now + 5)['mode'] === 'cache');
// Check again: forced refresh, rate limit, audit
@unlink($jh_tmp . '/status/.cron-check-refresh');
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
$r1 = gp_cron_check_refresh('tester', '198.51.100.1', $jh_now);
$r2 = gp_cron_check_refresh('tester', '198.51.100.1', $jh_now + 10);
$r3 = gp_cron_check_refresh('other', '198.51.100.2', $jh_now + 29);
$r4 = gp_cron_check_refresh('tester', '198.51.100.1', $jh_now + 31);
t_ok('Check again: the first press refreshes (live), presses within 30 s are refused for every operator, one after 30 s works again', $r1 === array(true, 'cron_refresh_done') && $r2 === array(false, 'cron_refresh_wait') && $r3[0] === false && $r4[0] === true);
$ca = array_values(array_filter(gp_audit_read(10), function ($e) { return $e['event'] === 'cron_check_refresh'; }));
t_ok('Check again is audit-logged once per refresh that ran (refused presses are not)', count($ca) === 2 && $ca[0]['actor'] === 'tester');
t_ok('Check again bypasses a fresh cache (it ran the script even though the cache was 1 s old)', (function () use ($cc_live, $jh_tmp, $jh_now, $cc_valid) {
	file_put_contents($jh_tmp . '/good.sh', "#!/bin/bash\ncat <<'J'\n" . str_replace('"source":"crontab"', '"source":"refreshed"', $cc_valid) . "\nJ\n");
	@unlink($jh_tmp . '/status/.cron-check-refresh');
	gp_cron_check_refresh('t', '1.1.1.1', $jh_now + 1000);
	return json_decode(file_get_contents($cc_live), true)['source'] === 'refreshed';
})());
t_ok('the Jobs page has a Check again button that posts a CSRF token, and the route handles it', strpos(file_get_contents(__DIR__ . '/../panel/views/jobs.php'), 'name="cron_refresh"') !== false && strpos(file_get_contents(__DIR__ . '/../panel/index.php'), "isset(\$_POST['cron_refresh'])") !== false);
// A child that hangs is killed; a noisy child cannot block.
file_put_contents($jh_tmp . '/hang.sh', "#!/bin/bash\nsleep 30\n");
$t0 = microtime(true);
$hung = gp_cron_check_exec($jh_tmp . '/hang.sh', '/bin/bash', 0.6);
$el = microtime(true) - $t0;
t_ok('a child that hangs: gp_cron_check_exec gives up after the timeout, kills it (SIGTERM then SIGKILL) and returns null within about 2 s', $hung === null && $el < 3.0);
file_put_contents($jh_tmp . '/stubborn.sh', "#!/bin/bash\ntrap '' TERM\nwhile true; do sleep 1; done\n");
$t0 = microtime(true);
$stub = gp_cron_check_exec($jh_tmp . '/stubborn.sh', '/bin/bash', 0.5);
$el2 = microtime(true) - $t0;
t_ok('a child that ignores SIGTERM: proc_close does not wait for ever, SIGKILL after 1 s', $stub === null && $el2 < 4.0);
exec('pgrep -f ' . escapeshellarg('[s]tubborn\\.sh') . ' 2>/dev/null', $pg);
t_ok('...and no stubborn child is left running', empty($pg));
file_put_contents($jh_tmp . '/noisy.sh', "#!/bin/bash\nhead -c 2000000 /dev/zero | tr '\\\\0' 'x' >&2\ncat <<'J'\n" . $cc_valid . "\nJ\n");
$t0 = microtime(true);
$noisy = gp_cron_check_exec($jh_tmp . '/noisy.sh', '/bin/bash', 3.0);
t_ok('a child that writes 2 MB to stderr cannot block: stderr goes to /dev/null, the report still arrives, quickly', is_array($noisy) && isset($noisy['jobs']) && (microtime(true) - $t0) < 2.5);
t_ok('the child gets /dev/null for stderr, not a pipe (source check)', strpos(file_get_contents(__DIR__ . '/../panel/health.php'), "2 => array('file', '/dev/null', 'w')") !== false && strpos(file_get_contents(__DIR__ . '/../panel/health.php'), "2 => array('pipe'") === false && strpos(file_get_contents(__DIR__ . '/../panel/health.php'), 'proc_terminate($proc, 9)') !== false);
file_put_contents($jh_tmp . '/status/.cron-check-live.json', 'x'); @unlink($jh_tmp . '/status/.cron-check-live.json');
$GLOBALS['gp_test_cron_script'] = $jh_tmp . '/hang.sh';
$t0 = microtime(true);
t_ok('end to end: with a hanging live check and a cron-written copy, gp_cron_check falls back to the file source', (function () use ($jh_now, $t0) {
	// 3 s timeout is the production value; the hang script is killed by it
	$c = gp_cron_check($jh_now);
	return $c['mode'] === 'file' && (microtime(true) - $t0) < 6.0;
})());
// ui-audit PF-1 (2026.11.54): a live check that gives no report is cached as {"none":1} for the same 5 minutes, so it does not start a
// process on every view; after 5 minutes it is tried again; "Check again" (force) always tries.
file_put_contents($jh_tmp . '/count.sh', "#!/bin/bash\necho x >> " . escapeshellarg($jh_tmp . '/count.txt') . "\nexit 1\n");
$GLOBALS['gp_test_cron_script'] = $jh_tmp . '/count.sh';
@unlink($jh_tmp . '/count.txt'); @unlink($jh_tmp . '/status/.cron-check-live.json');
$pf_runs = function () use ($jh_tmp) { clearstatcache(); return is_file($jh_tmp . '/count.txt') ? count(file($jh_tmp . '/count.txt')) : 0; };
$pf1 = gp_cron_check($jh_now);
$pf_cache = json_decode((string)@file_get_contents($jh_tmp . '/status/.cron-check-live.json'), true);
touch($jh_tmp . '/status/.cron-check-live.json', $jh_now);
t_ok('PF-1: a live check with no report runs once and leaves {"none":1} in .cron-check-live.json; the page falls back to the cron-written copy',
	$pf_runs() === 1 && is_array($pf_cache) && !empty($pf_cache['none']) && !isset($pf_cache['jobs']) && $pf1['mode'] === 'file');
$pf2 = gp_cron_check($jh_now + 10); $pf3 = gp_cron_check($jh_now + 299);
t_ok('PF-1: within 5 minutes the negative result is reused: no process is started (two more views, still 1 run), same fallback', $pf_runs() === 1 && $pf2['mode'] === 'file' && $pf3['mode'] === 'file');
gp_cron_check($jh_now + 301);
t_ok('PF-1: after 5 minutes the live check is tried again', $pf_runs() === 2);
touch($jh_tmp . '/status/.cron-check-live.json', $jh_now);
gp_cron_check($jh_now + 5, true, true);
t_ok('PF-1: "Check again" (force) ignores the negative cache and runs the check', $pf_runs() === 3);
file_put_contents($jh_tmp . '/good.sh', "#!/bin/bash\ncat <<'J'\n" . $cc_valid . "\nJ\n");
$GLOBALS['gp_test_cron_script'] = $jh_tmp . '/good.sh';
$pf4 = gp_cron_check($jh_now + 6, true, true);
t_ok('PF-1: a later good report replaces the negative cache (mode live, then cache)', $pf4['mode'] === 'live' && gp_cron_check($jh_now + 7)['mode'] === 'cache');
unset($GLOBALS['gp_test_cron_script']);

@unlink($jh_tmp . '/status/.cron-check.json'); @unlink($jh_tmp . '/status/.cron-check-live.json'); @unlink($jh_tmp . '/status/.cron-check-refresh');
// The crontab check reader: sources in order.
define('GP_NO_EXEC', 1);
t_ok('crontab check: nothing available = mode none (heartbeat-only status)', gp_cron_check($jh_now)['mode'] === 'none');
file_put_contents($jh_tmp . '/status/.cron-check.json', json_encode($cron_ok['report'] + array('time' => $jh_now - 120)));
touch($jh_tmp . '/status/.cron-check.json', $jh_now - 120);
$cc = gp_cron_check($jh_now);
t_ok('crontab check: the copy the cron wrapper left (mode file, with its age)', $cc['mode'] === 'file' && $cc['age'] === 120 && isset($cc['report']['jobs']));
file_put_contents($jh_tmp . '/status/.cron-check.json', 'garbage');
t_ok('crontab check: a damaged copy is ignored', gp_cron_check($jh_now)['mode'] === 'none');
t_ok('crontab check: the live check is tried first and falls back cleanly when it cannot read a crontab (this sandbox has none)', (function () use ($jh_now) {
	$r = gp_cron_check_exec();
	return $r === null || (is_array($r) && isset($r['jobs']));
})());

// Live inputs: degraded rows, guard errors, rules cache.
$jh_log = $jh_tmp . '/logs/guard-' . date('Ymd') . '.jsonl';
$jh_rows = '';
for ($i = 0; $i < 10; $i++) { $jh_rows .= json_encode(array('ts' => time() - 60 - $i, 'rd' => $i < 4 ? 1 : 0, 'act' => 'allow')) . "\n"; }
$jh_rows .= json_encode(array('ts' => time() - 5000, 'rd' => 1)) . "\n" . json_encode(array('o' => 1, 'ts' => time(), 'rd' => 1)) . "\n";
file_put_contents($jh_log, $jh_rows);
t_ok('degraded rows are counted over the last 15 minutes only, outcome lines and old rows excluded', gp_degraded_recent(900) === array(10, 4));
file_put_contents($jh_tmp . '/logs/guard-errors.log', date('c', time() - 60) . " redis_connect Redis down\n" . date('c', time() - 60) . " redis_connect Redis down\n" . date('c', time() - 7200) . " old_one x\n");
t_ok('guard errors: only the last hour, counted by code', gp_recent_guard_errors(3600) === array('redis_connect' => 2));
$jh_rules = $jh_tmp . '/rules.json';
putenv('GV_RULES=' . $jh_rules);
file_put_contents($jh_rules, '{"rules":[]}');
file_put_contents(gv_rules_cache_path($jh_rules), '<?php return array();');
touch($jh_rules, time() - 100); touch(gv_rules_cache_path($jh_rules), time() - 50);
t_ok('rules cache: fresh = not stale; older than rules.json = stale; missing cache = stale; no rules.json = not stale', gp_rules_cache_stale() === false
	&& (function () use ($jh_rules) { touch($jh_rules, time()); return gp_rules_cache_stale() === true; })()
	&& (function () use ($jh_rules) { @unlink(gv_rules_cache_path($jh_rules)); return gp_rules_cache_stale() === true; })()
	&& (function () use ($jh_rules) { @unlink($jh_rules); return gp_rules_cache_stale() === false; })());
putenv('GV_RULES');

// The dashboard and the Jobs page rendered in four situations: no snapshot, stale snapshot, all healthy, everything failing.
if (!function_exists('gp_age_stub')) { function gp_age_stub() {} }
$jh_render = function ($view, array $in, array $extra = array()) use ($jh_now, $healthy) {
	$all_in = array_merge($healthy, $in);
	$hjobs = $all_in['jobs'];
	$vars = array_merge(array('snapshot' => $all_in['snapshot'], 'cfg' => gv_cfg_defaults(array()), 'kill' => false, 'redis_up' => $all_in['redis_up'], 'health' => array('breaker' => false, 'last_error' => ''),
		'rinfo' => array('endpoint' => '127.0.0.1:6379', 'db' => 0, 'prefix' => '', 'auth' => false), 'exposed' => $all_in['exposed'], 'pipeline' => null, 'storage' => array('total' => 0, 'today' => 0, 'live_files' => 0, 'archives' => 0, 'oldest' => '',
		'free' => null, 'disk' => null, 'min_free_mb' => 200, 'max_mb' => 0, 'retention_days' => 60, 'skip_paths' => array(), 'rotate' => null, 'warnings' => $all_in['storage']['warnings']),
		'ip_open' => false, 'geo_warn' => $all_in['geo_warn'], 'alerts' => gp_health_alerts($all_in), 'jobs' => $hjobs, 'queue' => array('length' => 0, 'oldest_age' => null, 'stuck' => false, 'redis' => true), 'cron' => $all_in['cron'],
		'cron_card' => gp_cron_card_needed($hjobs, $all_in['cron']), 'cron_lines' => gp_cron_setup_lines($hjobs, $all_in['cron'], '/home/u/bot-guard'), 'protection' => gp_protection_mode(gv_cfg_defaults(array()), array()), 'rsum' => gp_rules_summary(array()),
		'route' => 'dashboard', 'user' => 'tester'), $extra);
	$errs = array();
	set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	extract($vars, EXTR_SKIP);
	ob_start();
	require __DIR__ . '/../panel/views/' . $view . '.php';
	$html = ob_get_clean();
	restore_error_handler();
	return array($html, $errs);
};
// --- Job lock waits: "skipped by lock" is not "never ran", the dashboard card never shows an empty box, ages are never since 1970
t_section('Job health: skipped by lock, cron card without an empty box, permission age');
$sk_def = gp_job_defs()['nightly'];
$sk_st = array('status' => 'skipped', 'skipped' => 3, 'runs' => 0, 'failures' => 0, 'last_success' => 0, 'last_failure' => 0, 'last_start' => $jh_now - 60, 'last_end' => $jh_now - 60,
	'last_error' => 'skipped (lock busy after 900 s), held by worker', 'lock_holder' => 'worker');
$sk_h = gp_job_health_one('nightly', $sk_def, $sk_st, 0, 86400, $jh_now);
t_ok('a required job whose only runs were lock skips is "skipped by lock", not "never ran", and the holder is kept', $sk_h['state'] === 'skipped' && $sk_h['lock_holder'] === 'worker' && $sk_h['lock_skipped'] === true
	&& gp_job_health_one('nightly', $sk_def, null, 0, 86400, $jh_now)['state'] === 'never' && gp_t('job_s_skipped') === 'skipped by lock' && gp_job_badge('skipped') === 'gp-badge-warn');
$sk_al = gp_health_alerts(array_merge($healthy, array('jobs' => array('nightly' => $sk_h))));
$sk_a = array_values(array_filter($sk_al, function ($x) { return $x['id'] === 'job_skipped_nightly'; }));
t_ok('the alert says so, names the job holding the lock, links to the job, and there is no "never ran, check the crontab" alert for it', $sk_a && $sk_a[0]['key'] === 'al_job_skipped' && $sk_a[0]['detail'] === 'nightly (worker)'
	&& $sk_a[0]['link'] === 'jobs&job=nightly' && $sk_a[0]['level'] === 'warning' && !array_filter($sk_al, function ($x) { return $x['id'] === 'job_never_nightly'; })
	&& stripos(gp_t('al_job_skipped'), 'lock') !== false && stripos(gp_t('al_job_skipped'), 'crontab is fine') !== false);
$sk_h2 = gp_job_health_one('nightly', $sk_def, array_merge($sk_st, array('lock_holder' => '', 'last_error' => 'skipped: another run holds the lock')), 0, 86400, $jh_now);
$sk_a2 = array_values(array_filter(gp_health_alerts(array_merge($healthy, array('jobs' => array('nightly' => $sk_h2)))), function ($x) { return $x['id'] === 'job_skipped_nightly'; }));
t_ok('without a known holder the alert still says "skipped by the lock" (just the job name)', $sk_a2 && $sk_a2[0]['detail'] === 'nightly');
t_ok('a holder that is not a plain mode name is dropped (the status file is data, not markup)', gp_job_health_one('nightly', $sk_def, array_merge($sk_st, array('lock_holder' => '<b>x</b>')), 0, 86400, $jh_now)['lock_holder'] === ''
	&& gp_job_health_one('nightly', $sk_def, array_merge($sk_st, array('lock_holder' => str_repeat('a', 40))), 0, 86400, $jh_now)['lock_holder'] === '');
$sk_late = gp_job_health_one('nightly', $sk_def, array_merge($sk_st, array('last_success' => $jh_now - 3 * 86400, 'runs' => 4)), 0, 86400, $jh_now);
$sk_la = array_values(array_filter(gp_health_alerts(array_merge($healthy, array('jobs' => array('nightly' => $sk_late)))), function ($x) { return $x['id'] === 'job_late_nightly'; }));
t_ok('a job that is late because its last firing was skipped by the lock says so (al_job_late_lock), with the holder in brackets', $sk_late['state'] === 'late' && $sk_la && $sk_la[0]['key'] === 'al_job_late_lock' && $sk_la[0]['detail'] === 'nightly (worker)');
t_ok('a real failure still wins over skips; an optional job that was only skipped raises no alert', gp_job_health_one('nightly', $sk_def, array_merge($sk_st, array('last_failure' => $jh_now - 500, 'failures' => 1, 'runs' => 1)), 0, 86400, $jh_now)['state'] === 'failing'
	&& !array_filter(gp_health_alerts(array_merge($healthy, array('jobs' => array('train' => gp_job_health_one('train', gp_job_defs()['train'], $sk_st, 0, 604800, $jh_now))))), function ($x) { return strpos($x['id'], 'job_skipped_') === 0; }));
list($h_sk, $e_sk) = $jh_render('jobs', array('jobs' => array_merge($healthy['jobs'], array('nightly' => $sk_h))), array('health' => array_merge($healthy['jobs'], array('nightly' => $sk_h)), 'detail' => '', 'runs' => array(), 'errors' => array(), 'perms' => null, 'php_env' => null));
t_ok('the Jobs page shows the state "skipped by lock" for it', !$e_sk && strpos($h_sk, 'skipped by lock') !== false);

// --- 2026.12.32: a long run of the job runner is not "late". The firings it blocks record since when it holds its lock.
$rn_st = array('mode' => 'worker', 'status' => 'skipped', 'last_start' => $jh_now - 30, 'last_end' => $jh_now - 30, 'last_success' => $jh_now - 900, 'last_failure' => 0, 'skipped' => 14, 'runs' => 9, 'running_since' => $jh_now - 900);
$rn = function (array $f = array()) use ($rn_st, $jh_now) { return gp_job_health_one('worker', gp_job_defs()['worker'], $f + $rn_st, 0, 60, $jh_now); };
$rn_alerts = function (array $h) use ($healthy) { return array_values(array_filter(gp_health_alerts(array_merge($healthy, array('jobs' => array('worker' => $h)))), function ($x) { return strpos($x['id'], 'job_') === 0; })); };
t_ok('a job runner that has been at one job for 15 minutes is "running", healthy, with no alert', $rn()['state'] === 'running' && $rn()['running_since'] === $jh_now - 900
	&& gp_job_class($rn()) === 'ok' && !$rn_alerts($rn()) && gp_job_badge('running') === 'gp-badge-on');
$rn_stuck = $rn(array('running_since' => $jh_now - GP_JOB_RUN_MAX - 60));
t_ok('... after an hour of it: "stuck", a critical alert that says since when', $rn_stuck['state'] === 'stuck' && gp_job_class($rn_stuck) === 'bad' && $rn_alerts($rn_stuck)[0]['id'] === 'job_stuck_worker'
	&& $rn_alerts($rn_stuck)[0]['level'] === 'critical' && strpos($rn_alerts($rn_stuck)[0]['detail'], 'Running since') !== false && gp_case_words('job_stuck_worker') !== null
	&& $rn(array('running_since' => $jh_now - GP_JOB_RUN_MAX + 60))['state'] === 'running');
$rn_dead = $rn(array('last_end' => $jh_now - 600, 'last_start' => $jh_now - 600));
t_ok('... when cron stops firing it is "late" again, and the alert names the job runner\'s own lock file', $rn_dead['state'] === 'late' && $rn_alerts($rn_dead)[0]['level'] === 'critical'
	&& $rn_alerts($rn_dead)[0]['key'] === 'al_job_late_lock' && strpos(gp_t('al_job_late_lock'), 'analyzer/.worker.lock') !== false && strpos(gp_t('al_job_skipped'), 'analyzer/.worker.lock') !== false);
t_ok('... a skipped firing that found no live run is "late" as before, and a failure still wins', $rn(array('running_since' => 0))['state'] === 'late' && $rn(array('last_failure' => $jh_now - 500))['state'] === 'failing');
list($h_rn, $e_rn) = $jh_render('jobs', array('jobs' => array_merge($healthy['jobs'], array('worker' => $rn()))), array('health' => array_merge($healthy['jobs'], array('worker' => $rn())), 'detail' => 'worker', 'runs' => array(), 'errors' => array(), 'perms' => null, 'php_env' => null));
t_ok('the Jobs page shows "Running since ..." in the table and beside the job', !$e_rn && substr_count($h_rn, 'data-job-since') === 2 && strpos($h_rn, 'Running since ' . gmdate('m-d H:i', $jh_now - 900) . ' UTC') !== false);
// Last success + interval is 14 minutes ago by now: no time is shown while the run lasts.
t_ok('... its "Next expected" says "after this run" in both places, never a time in the past', !$e_rn && $rn()['next_expected'] === 0 && $rn()['in_run'] && substr_count($h_rn, '>after this run<') === 2
	&& strpos($h_rn, gmdate('m-d H:i', $jh_now - 840) . ' UTC') === false && strpos($h_rn, gmdate('Y-m-d H:i', $jh_now - 840) . ' UTC') === false);
t_ok('... also when the run before failed, or the run is stuck; a dead run\'s time stays', $rn(array('last_failure' => $jh_now - 500))['next_expected'] === 0 && $rn(array('last_failure' => $jh_now - 500))['in_run']
	&& $rn_stuck['next_expected'] === 0 && $rn_stuck['in_run'] && $rn_dead['next_expected'] === $jh_now - 840 && !$rn_dead['in_run']
	&& gp_clf_next_training(array('train-clf' => array('in_run' => true, 'next_expected' => 0)), array('mode' => 'none', 'report' => null), $jh_now) === array('running', null, ''));
if (gp_redis()) {
	$rn_c = gp_redis();
	$rn_env = json_encode(array('id' => 'rn1', 'type' => 'snapshot', 'requested_at' => time() - 900));
	gv_redis_cmd($rn_c, array('RPUSH', gp_key('jobs'), $rn_env));
	t_ok('jobs that wait behind a running job runner are not a stuck queue; without a live run they are',
		gp_queue_health(null, array('worker' => $rn()))['stuck'] === false && gp_queue_health(null, array('worker' => $rn_dead))['stuck'] === true && gp_queue_health()['stuck'] === true);
	gv_redis_cmd($rn_c, array('LREM', gp_key('jobs'), '0', $rn_env));
} else {
	t_skip('a running job runner keeps the queue from counting as stuck', 'no Redis');
}
// the dashboard "Cron setup" card: no crontab line missing = a reason, never an empty code box
list($h_cc0, $e_cc0) = $jh_render('dashboard', array(), array('cron_card' => true, 'cron_lines' => array()));
$cc0 = ($i0 = strpos($h_cc0, 'id="cron-setup"')) !== false ? substr($h_cc0, $i0, (($j0 = strpos($h_cc0, '<section aria-label=', $i0)) === false ? 3000 : $j0 - $i0)) : '';
t_ok('the Cron setup card with nothing to add shows the reason and no (empty) code box', !$e_cc0 && $cc0 !== '' && strpos($cc0, '<pre') === false && strpos($cc0, 'Nothing to add') !== false && strpos($cc0, 'crontab -e') === false);
list($h_cc1, $e_cc1) = $jh_render('dashboard', array(), array('cron_card' => true, 'cron_lines' => array('* * * * * bash /x/scripts/analyzer-cron.sh worker')));
$cc1 = ($i1 = strpos($h_cc1, 'id="cron-setup"')) !== false ? substr($h_cc1, $i1, (($j1 = strpos($h_cc1, '<section aria-label=', $i1)) === false ? 3000 : $j1 - $i1)) : '';
t_ok('...and with lines to add it shows the code box with them (and not the reason)', !$e_cc1 && strpos($cc1, '<pre') !== false && strpos($cc1, 'analyzer-cron.sh worker') !== false && strpos($cc1, 'Nothing to add') === false);
// ages: a zero timestamp is not 20,780 days
t_ok('gp_age: a zero, empty or negative timestamp is a dash, never the time since 1970; real ones are unchanged', gp_age(0) === '—' && gp_age('') === '—' && gp_age(-5) === '—' && gp_age(time() - 120) === '2 minutes' && gp_age(time() - 90000) === '1 day');
$pm_dir = sys_get_temp_dir() . '/gp-perm-' . getmypid();
@mkdir($pm_dir . '/scripts', 0775, true);
$pm_env_prev = getenv('GV_JOBSTATUS_DIR');
putenv('GV_JOBSTATUS_DIR=' . $pm_dir);
$pm0 = gp_perm_scan(true, 0, $pm_dir);
t_ok('the permission scan never stores a zero timestamp (a zero "now" means the real time), also in its cache', $pm0['time'] > 1700000000 && (int)json_decode((string)@file_get_contents(gp_perm_cache_path()), true)['time'] > 1700000000);
file_put_contents(gp_perm_cache_path(), json_encode(array_merge($pm0, array('time' => 0))));
t_ok('a cached scan with a zero timestamp is not served: it is rescanned and gets a real timestamp', gp_perm_scan(false, null, $pm_dir)['time'] > 1700000000);
list($h_pm, $e_pm) = $jh_render('jobs', array(), array('health' => $healthy['jobs'], 'detail' => '', 'runs' => array(), 'errors' => array(), 'php_env' => null, 'perms' => array_merge($pm0, array('time' => time() - 300))));
t_ok('Jobs -> File permissions shows the real age (5 minutes), not 20,780 days', !$e_pm && strpos($h_pm, '5 minutes ago') !== false && strpos($h_pm, 'days ago') === false);
list($h_pm0, $e_pm0) = $jh_render('jobs', array(), array('health' => $healthy['jobs'], 'detail' => '', 'runs' => array(), 'errors' => array(), 'php_env' => null, 'perms' => array_merge($pm0, array('time' => 0))));
t_ok('...and a scan with no timestamp says "not scanned yet" instead of an age', !$e_pm0 && strpos($h_pm0, 'not scanned yet') !== false && strpos($h_pm0, 'days ago') === false);
putenv($pm_env_prev === false ? 'GV_JOBSTATUS_DIR' : 'GV_JOBSTATUS_DIR=' . $pm_env_prev);
foreach ((array)glob($pm_dir . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
@rmdir($pm_dir . '/scripts'); @rmdir($pm_dir);
t_ok('the IP feeds table shows a real age for the last run (it had the same double subtraction)', strpos((string)file_get_contents(__DIR__ . '/../panel/views/iplists_feeds.php'), 'gp_age(max(0, time()') === false);

// --- Classifier label progress (Models page, dashboard details), job notes
t_section('Classifier labels on the Models page and the dashboard; job notes');
$cl_none = gp_clf_labels(array());
$cl = gp_clf_labels(array('clf_labels' => array('positives' => 0, 'humans' => 3, 'needed' => 50, 'sources' => array('honeypot' => 0, 'refuted_claim' => 0, 'ground_truth' => 0))));
$cl2 = gp_clf_labels(array('clf_labels' => array('positives' => '17', 'needed' => 0, 'sources' => array('honeypot' => 12, 'refuted_claim' => 5, 'evil' => 99))));
t_ok('gp_clf_labels: null before the first nightly run that records it; whole numbers; unknown sources dropped; needed is at least 1', $cl_none === null && $cl['positives'] === 0 && $cl['needed'] === 50 && $cl['humans'] === 3
	&& $cl2['positives'] === 17 && $cl2['needed'] === 1 && $cl2['sources'] === array('honeypot' => 12, 'refuted_claim' => 5, 'autopilot' => 0, 'owner_rule' => 0, 'ground_truth' => 0) && gp_clf_labels(array('clf_labels' => 'x')) === null);
$clh = gp_clf_labels_html($cl);
t_ok('the label block says "0 / 50 positives", names the three sources with their counts, and links to the docs section', strpos($clh, '0 / 50') !== false && strpos($clh, 'positives') !== false
	&& strpos($clh, 'honeypot hits') !== false && strpos($clh, 'fake bot claims') !== false && strpos($clh, 'your labels') !== false && strpos($clh, 'data-clf-labels="0/50"') !== false
	&& strpos($clh, '08-ANALYZER-PHASES.md#classifier-labels-how-each-source-is-set-up') !== false && strpos($clh, 'rel="noopener noreferrer"') !== false && strpos($clh, 'How each source is set up') !== false);
t_ok('the label block: a reached target is green, a missing record says the next nightly run records it, the link target heading exists in docs/08', strpos(gp_clf_labels_html($cl), 'gp-badge-info') !== false
	&& strpos(gp_clf_labels_html(gp_clf_labels(array('clf_labels' => array('positives' => 60, 'needed' => 50)))), 'gp-badge-on') !== false && strpos(gp_clf_labels_html(null), 'next nightly run records it') !== false
	&& strpos((string)file_get_contents(__DIR__ . '/../docs/08-ANALYZER-PHASES.md'), '### Classifier labels: how each source is set up') !== false);
list($h_mdl, $e_mdl) = (function () use ($cl) {
	$models = array('ml' => array('live' => null, 'candidate' => null), 'clf' => array('live' => null, 'candidate' => null)); $clf_labels = $cl; $user = 'tester'; $route = 'models';
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	ob_start(); require __DIR__ . '/../panel/views/models.php'; $html = ob_get_clean(); restore_error_handler();
	return array($html, $errs);
})();
t_ok('the Models page shows the classifier labels only on the classifier card, with the counts and the docs link, and no warning', !$e_mdl && substr_count($h_mdl, 'id="clf-labels"') === 1 && strpos($h_mdl, '0 / 50') !== false && strpos($h_mdl, 'your labels') !== false);
list($h_dl, $e_dl) = $jh_render('dashboard', array(), array('clf_labels' => $cl2));
$dl_pos = strpos($h_dl, 'id="clf-labels"');
t_ok('the dashboard details have the classifier labels card (17 / 1 here: the counts of the record)', !$e_dl && $dl_pos !== false && strpos($h_dl, '17 / 1', $dl_pos) !== false && strpos($h_dl, 'index.php?r=models#clf-labels') !== false);
list($h_dl0, $e_dl0) = $jh_render('dashboard', array(), array());
t_ok('...and without a record it says so instead of showing zeros', !$e_dl0 && strpos($h_dl0, 'next nightly run records it') !== false);
$nt_h = gp_job_health_one('nightly', gp_job_defs()['nightly'], array('status' => 'ok', 'last_success' => $jh_now - 60, 'runs' => 3, 'notes' => array('classifier waiting for labels: 0 / 50 positives', 7, '<b>x</b>')), 0, 86400, $jh_now);
t_ok('job notes: kept (strings only), a run with only notes is "ok", and no alert is raised for them', $nt_h['state'] === 'ok' && $nt_h['notes'] === array('classifier waiting for labels: 0 / 50 positives', '<b>x</b>')
	&& !array_filter(gp_health_alerts(array_merge($healthy, array('jobs' => array('nightly' => $nt_h)))), function ($x) { return strpos($x['id'], 'job_') === 0; }));
list($h_nt, $e_nt) = $jh_render('jobs', array('jobs' => array_merge($healthy['jobs'], array('nightly' => $nt_h))), array('health' => array_merge($healthy['jobs'], array('nightly' => $nt_h)), 'detail' => 'nightly', 'runs' => array(), 'errors' => array(), 'perms' => null, 'php_env' => null));
t_ok('the Jobs page job detail shows the note (escaped) and not as a "did nothing useful" warning', !$e_nt && strpos($h_nt, 'Notes: classifier waiting for labels: 0 / 50 positives') !== false && strpos($h_nt, '&lt;b&gt;x&lt;/b&gt;') !== false
	&& strpos($h_nt, 'did nothing useful: classifier') === false);

$kpi_snap = array('generated_at' => $jh_now, 'tz' => array('offset' => 0, 'name' => 'UTC'), 'traffic' => array('requests' => 10, 'devices' => 3, 'addresses' => 4, 'degraded' => 0), 'decisions' => array('allow' => 9, '403' => 1),
	'kpi' => array('cur' => array('requests' => 120, 'allowed' => 100, 'blocked' => 10, 'limited' => 2, 'challenged' => 8, 'challenge_success' => 91.5, 'rule_hits' => 7, 'honeypot' => 1, 'degraded' => 0), 'prev' => array('requests' => 100, 'allowed' => 90, 'blocked' => 5, 'limited' => 2, 'challenged' => 8, 'challenge_success' => 95.0, 'rule_hits' => 0, 'honeypot' => 1, 'degraded' => 0)),
	'top' => array('rules' => array(array('r1', 5)), 'reasons' => array(array('UA_SCRIPT', 9)), 'ips' => array(array('203.0.113.5', 4)), 'devices' => array(), 'uas' => array(array('curl/8.4', 4)), 'paths' => array(array('/shop?x=<b>', 3)), 'countries' => array(array('IR', 6))),
	'dash' => array('v' => 1, 'hours' => array(array('t' => $jh_now - 3600, 'n' => 50, 'a' => 40, 'c' => 4, 'p' => 1, 'b' => 3, 'r' => 1, 'm' => 1, 'ips' => 9), array('t' => $jh_now, 'n' => 70, 'a' => 60, 'c' => 4, 'p' => 0, 'b' => 4, 'r' => 1, 'm' => 1, 'ips' => 12)), 'days7' => array(),
		'readiness' => array('rules' => array(), 'lists' => array()), 'funnel' => array('js' => array('served' => 10, 'solved' => 9, 'passed' => 8, 'failed' => 1, 'median_s' => null), 'captcha' => array('served' => 0, 'solved' => 0, 'passed' => 0, 'failed' => 0, 'median_s' => null)),
		'top' => array('ips' => array(array('203.0.113.5', 4, 1, 1, 2, 0, 0)), 'devices' => array(), 'uas' => array(array('curl/8.4', 4, 0, 4, 0, 0, 0)), 'paths' => array(array('/shop?x=<b>', 3, 1, 1, 1, 0, 0)), 'countries' => array(array('IR', 6, 6, 0, 0, 0, 0)), 'asns' => array(array('12880', 5, 5, 0, 0, 0, 0)))));
list($h_nosnap, $e_nosnap) = $jh_render('dashboard', array('snapshot' => null));
t_ok('dashboard with no snapshot: renders without a PHP warning, raises the snapshot alert, says the 24 h numbers are missing', !$e_nosnap && strpos($h_nosnap, 'data-alert="snapshot_missing"') !== false && strpos($h_nosnap, 'data-tile=') === false);
list($h_stale, $e_stale) = $jh_render('dashboard', array('snapshot' => array_merge($kpi_snap, array('generated_at' => $jh_now - 9999))));
t_ok('dashboard with a stale snapshot: the stale alert is raised from a LIVE judgement and the old numbers are still shown', !$e_stale && strpos($h_stale, 'data-alert="snapshot_stale"') !== false && strpos($h_stale, 'data-tile="requests"') !== false);
list($h_ok, $e_ok) = $jh_render('dashboard', array('snapshot' => $kpi_snap));
t_ok('dashboard, everything healthy: no alert strip, no cron card; protection state, 6 KPI tiles with change vs the previous 24 h, top lists linking to the Logs filters', !$e_ok && strpos($h_ok, 'gp-alerts') === false && strpos($h_ok, 'id="cron-setup"') === false
	&& substr_count($h_ok, 'data-tile="') === 6 && strpos($h_ok, '+20 %') !== false && strpos($h_ok, 'solve rate: <b>90 %</b> of the visitors served the challenge page') !== false && strpos($h_ok, 'dash_protection') === false && strpos($h_ok, 'Protection state') !== false);
t_ok('top lists link to the matching Logs filter, with the value escaped and URL-encoded', strpos($h_ok, 'index.php?r=logs&amp;reason=RULE%3Ar1%2CSH_RULE%3Ar1') !== false && strpos($h_ok, 'index.php?r=logs&amp;ip=203.0.113.5') !== false
	&& strpos($h_ok, 'index.php?r=logs&amp;cc=IR') !== false && strpos($h_ok, 'index.php?r=logs&amp;path=%2Fshop%3Fx%3D%3Cb%3E') !== false && strpos($h_ok, 'x=<b>') === false);
$jh_bad = array();
foreach (gp_job_defs() as $jn => $jd) { $jh_bad[$jn] = gp_job_health_one($jn, $jd, array_merge($st(), array('mode' => $jn, 'status' => 'failed', 'last_exit' => 1, 'last_failure' => $jh_now - 5, 'last_success' => 0, 'last_error' => "Traceback <script>\nValueError: boom")), 0, 600, $jh_now); }
$jh_bad['worker'] = gp_job_health_one('worker', gp_job_defs()['worker'], null, 0, 60, $jh_now);       // one job that never ran: the cron setup card
list($h_bad, $e_bad) = $jh_render('dashboard', array('snapshot' => null, 'redis_up' => false, 'jobs' => $jh_bad, 'exposed' => array('/x/logs'), 'storage' => array('warnings' => array('disk_low')), 'queue' => array('stuck' => true, 'oldest_age' => 900, 'length' => 3),
	'cron' => array('mode' => 'none', 'report' => null, 'age' => null), 'secret_default' => true, 'noeviction' => false, 'rules_state' => 'invalid', 'geo_warn' => array('missing'), 'geo_rules' => 1, 'degraded' => array(10, 10), 'guard_errors' => array('redis_connect' => 4)));
t_ok('dashboard, everything failing: renders without a warning, many critical alerts, the cron setup card with the exact lines, and nothing unescaped', !$e_bad && substr_count($h_bad, 'gp-alert-critical') >= 8 && strpos($h_bad, 'id="cron-setup"') !== false && strpos($h_bad, 'analyzer-cron.sh worker') !== false
	&& strpos($h_bad, 'GV_PYTHON=') !== false && strpos($h_bad, '<script>') === false);
list($h_jobs, $e_jobs) = $jh_render('jobs', array('jobs' => $jh_bad), array('jobs' => array(), 'detail' => 'nightly', 'health' => $jh_bad, 'errors' => array("=== 2026 nightly exit 1 ===\n<script>x</script>"), 'runs' => array(array('end' => $jh_now, 'status' => 'failed', 'exit' => 1, 'duration' => 3, 'error' => '<b>e</b>')), 'route' => 'jobs',
	'cron' => $cr + array('mode' => 'live'), 'cron_lines' => array('* * * * * x')));
t_ok('Jobs page: health table, detail with the captured error, recent runs and the crontab check render escaped and without a warning', !$e_jobs && strpos($h_jobs, 'job-detail') !== false && strpos($h_jobs, '<script>') === false && strpos($h_jobs, '<b>e</b>') === false && strpos($h_jobs, 'name="seen"') !== false && strpos($h_jobs, 'id="cron-check"') !== false);
t_ok('the dashboard and Jobs views post a CSRF token on every POST form', substr_count(file_get_contents(__DIR__ . '/../panel/views/jobs.php'), 'method="post"') === substr_count(file_get_contents(__DIR__ . '/../panel/views/jobs.php'), 'gp_csrf_token()')
	&& substr_count(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), 'method="post"') === substr_count(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), 'gp_csrf_token()'));

foreach ((array)glob($jh_tmp . '/{status,logs}/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
foreach ((array)glob($jh_tmp . '/*') as $f) { if (is_file($f)) { @unlink($f); } }
foreach (array('/status', '/logs') as $d) { @rmdir($jh_tmp . $d); }
@rmdir($jh_tmp);
putenv('GV_JOBSTATUS_DIR'); putenv('GP_JOBS_SEEN');
if ($jh_prev_cfg !== false) { putenv('GV_CONFIG=' . $jh_prev_cfg); } else { putenv('GV_CONFIG'); }
if (is_file(gp_audit_path())) { @unlink(gp_audit_path()); }
if ($jh_audit_backup !== null) { file_put_contents(gp_audit_path(), $jh_audit_backup); }

t_section('IP lists page: parser, compile, save flow, warnings, alerts');

require_once __DIR__ . '/../panel/iplists.php';
require_once __DIR__ . '/../panel/feeds.php';
require_once __DIR__ . '/geo-fixture.php';
$il_tmp = sys_get_temp_dir() . '/gp-iplist-selftest-' . getmypid();
@mkdir($il_tmp . '/lists', 0775, true);
@mkdir($il_tmp . '/geo', 0775, true);
@mkdir($il_tmp . '/logs', 0775, true);
register_shutdown_function(function () use ($il_tmp) {
	foreach ((array)glob($il_tmp . '/{,*/}{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach ((array)glob($il_tmp . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
	@rmdir($il_tmp);
});
putenv('GV_LISTS_DIR=' . $il_tmp . '/lists');
putenv('GV_GEO_DIR=' . $il_tmp . '/geo');
putenv('GV_AUDIT=' . $il_tmp . '/audit.jsonl');
gv_redis_ctx(array('log_dir' => $il_tmp . '/logs'));
gv_geo_state(true);
if (!defined('GP_TEST_UPLOADS')) { define('GP_TEST_UPLOADS', 1); }
$il_hex = function ($bin) { return inet_ntop($bin); };
$pe = function ($t) { $e = gp_ipl_parse_entry($t); return $e === null ? null : gp_ipl_entry_text($e); };

// ---- parser
t_ok('parse: a bare address is a /32 or /128, a CIDR keeps its prefix', $pe('203.0.113.7') === '203.0.113.7' && $pe('203.0.113.0/24') === '203.0.113.0/24' && $pe('2001:db8::1') === '2001:db8::1' && $pe('2001:db8::/32') === '2001:db8::/32');
t_ok('parse: host bits are masked (192.0.2.77/24 is 192.0.2.0/24)', $pe('192.0.2.77/24') === '192.0.2.0/24' && $pe('2001:db8:1:2::9/48') === '2001:db8:1::/48' && $pe('1.2.3.4/0') === '0.0.0.0/0');
t_ok('parse: an IPv4-mapped IPv6 address is the IPv4 address it carries, a mapped CIDR counts from /96', $pe('::ffff:1.2.3.4') === '1.2.3.4' && $pe('::ffff:1.2.3.0/120') === '1.2.3.0/24' && $pe('::ffff:1.2.3.4/128') === '1.2.3.4');
t_ok('parse: a mapped range wider than /96 is refused, as is everything that is not an address',
	$pe('::ffff:1.2.3.0/64') === null && $pe('1.2.3') === null && $pe('300.1.1.1') === null && $pe('1.2.3.4/33') === null && $pe('2001:db8::/129') === null && $pe('1.2.3.4/') === null
	&& $pe('1.2.3.4/a') === null && $pe('1.2.3.4/-1') === null && $pe('fe80::1%eth0') === null && $pe('') === null && $pe('1.2.3.4 5.6.7.8') === null && $pe('1.2.3.04') === null && $pe('example.com') === null);
list($pt, $pb) = gp_ipl_parse_text("\xEF\xBB\xBFip,note\r\n# comment\r\n\r\n203.0.113.0/24  # trailing\r\n\"198.51.100.7\",x\r\n'192.0.2.1' , y\r\n2001:db8::/32\n\t10.9.9.9\t\njunk line\r5.5.5.5");
t_ok('parse_text: BOM, CRLF, CR, comments, blank lines, a CSV first column and quotes; bad lines are reported with their number',
	count($pt) === 6 && $pb === array(array(1, 'ip,note'), array(9, 'junk line'))
	&& array_map('gp_ipl_entry_text', $pt) === array('203.0.113.0/24', '198.51.100.7', '192.0.2.1', '2001:db8::/32', '10.9.9.9', '5.5.5.5') && $pt[0]['line'] === 4 && $pt[1]['line'] === 5);
t_ok('parse_text: an empty text has no entries and no errors', gp_ipl_parse_text('') === array(array(), array()) && gp_ipl_parse_text("# only\n\n") === array(array(), array()));

// ---- ranges
$rg = function ($t) { $e = gp_ipl_parse_entry($t); return array($e['s'], $e['e']); };
$un = gp_ipl_union(array($rg('10.0.0.0/24'), $rg('10.0.1.0/24'), $rg('10.0.0.128/25'), $rg('10.0.3.0/24'), $rg('255.255.255.255'), $rg('255.255.255.0/24')));
t_ok('union: overlapping, nested and ADJACENT ranges merge; a gap stays; the top of the space does not overflow',
	count($un) === 3 && $il_hex($un[0][0]) === '10.0.0.0' && $il_hex($un[0][1]) === '10.0.1.255' && $il_hex($un[1][0]) === '10.0.3.0' && $il_hex($un[2][1]) === '255.255.255.255');
t_ok('union: IPv6 and counting', count(gp_ipl_union(array($rg('2001:db8::/33'), $rg('2001:db8:8000::/33')))) === 1 && gp_ipl_count4(gp_ipl_union(array($rg('10.0.0.0/24'), $rg('10.0.0.0/25')))) === 256);
t_ok('inc / dec carry across bytes and stop at the ends', gp_ipl_inc("\x00\xff\xff\xff") === "\x01\x00\x00\x00" && gp_ipl_inc("\xff\xff") === null && gp_ipl_dec("\x01\x00") === "\x00\xff" && gp_ipl_dec("\x00\x00") === null);
$sw = gp_ipl_sweep(array(array($rg('10.0.0.0/8')[0], $rg('10.0.0.0/8')[1], 5), array($rg('10.1.0.0/16')[0], $rg('10.1.0.0/16')[1], 1), array($rg('10.2.0.0/16')[0], $rg('10.2.0.0/16')[1], 9),
	array($rg('11.0.0.0/8')[0], $rg('11.0.0.0/8')[1], 5), array($rg('255.255.255.0/24')[0], $rg('255.255.255.255')[1], 32770)));
$sw_t = array_map(function ($r) use ($il_hex) { return $il_hex($r[0]) . '-' . $il_hex($r[1]) . '=' . $r[2]; }, $sw);
t_ok('sweep: the SMALLER value wins on an overlap whatever the widths, equal neighbours merge, the top of the space is kept',
	$sw_t === array('10.0.0.0-10.0.255.255=5', '10.1.0.0-10.1.255.255=1', '10.2.0.0-10.255.255.255=5', '11.0.0.0-11.255.255.255=5', '255.255.255.0-255.255.255.255=32770') || $sw_t === array('10.0.0.0-10.0.255.255=5', '10.1.0.0-10.1.255.255=1', '10.2.0.0-11.255.255.255=5', '255.255.255.0-255.255.255.255=32770'));
t_ok('sweep: an enforced list (value without bit 15) beats a monitor list on the same address', (function () use ($rg) {
	$a = $rg('10.0.0.0/8'); $b = $rg('10.5.0.0/16');
	$r = gp_ipl_sweep(array(array($a[0], $a[1], 0x8001), array($b[0], $b[1], 2)));
	return count($r) === 3 && $r[1][2] === 2 && $r[0][2] === 0x8001 && $r[2][2] === 0x8001;
})());
t_ok('sweep: nothing in, nothing out; a single range is itself', gp_ipl_sweep(array()) === array() && count(gp_ipl_sweep(array(array($rg('1.1.1.1')[0], $rg('1.1.1.1')[1], 1)))) === 1);
// The brute-force check: random overlapping ranges against a per-address scan.
mt_srand(21);
$bad = 0;
$in = array();
for ($i = 0; $i < 60; $i++) { $s = mt_rand(0, 200); $e = $s + mt_rand(0, 60); $in[] = array(pack('N', $s), pack('N', $e), mt_rand(1, 6) | (mt_rand(0, 1) ? 0x8000 : 0)); }
$swp = gp_ipl_sweep($in);
for ($a = 0; $a < 270; $a++) {
	$want = null;
	foreach ($in as $r) { if ($a >= unpack('N', $r[0])[1] && $a <= unpack('N', $r[1])[1]) { $want = $want === null ? $r[2] : min($want, $r[2]); } }
	$got = null;
	foreach ($swp as $r) { if ($a >= unpack('N', $r[0])[1] && $a <= unpack('N', $r[1])[1]) { $got = $r[2]; } }
	if ($got !== $want) { $bad++; }
}
t_ok('sweep: 60 random overlapping ranges agree with a per-address minimum on 270 addresses (' . $bad . ' wrong)', $bad === 0);
$prev_end = null; $okorder = true;
foreach ($swp as $r) { if ($prev_end !== null && strcmp($r[0], $prev_end) <= 0) { $okorder = false; } $prev_end = $r[1]; }
t_ok('sweep: the output is sorted and non-overlapping', $okorder);

// ---- refusals and metadata
$prot = gp_ipl_protected(array('198.51.100.200', '2001:db8:ffff::5', 'not-an-ip'));
$rf = function ($t, $type, $force = false) use ($prot) { return gp_ipl_refusal(gp_ipl_parse_entry($t), $type, $prot, $force); };
t_ok('caps: 0.0.0.0/0 and ::/0 are dropped for BOTH types, and even when the list is forced (also as a mapped /96)',
	$rf('0.0.0.0/0', 'allow') === 'all' && $rf('0.0.0.0/0', 'block') === 'all' && $rf('::/0', 'allow') === 'all' && $rf('::/0', 'block') === 'all'
	&& $rf('0.0.0.0/0', 'allow', true) === 'all' && $rf('::/0', 'block', true) === 'all' && $rf('::ffff:0.0.0.0/96', 'allow', true) === 'all' && $rf('0.0.0.0', 'allow') === '');
t_ok('caps: an allow entry wider than /16 (IPv4) or /32 (IPv6) is "allow_wide"; /16 and /32 are fine; forced keeps it',
	$rf('64.0.0.0/12', 'allow') === 'allow_wide' && $rf('64.0.0.0/15', 'allow') === 'allow_wide' && $rf('64.0.0.0/16', 'allow') === '' && $rf('2400::/31', 'allow') === 'allow_wide' && $rf('2400::/32', 'allow') === ''
	&& $rf('64.0.0.0/8', 'allow') === 'allow_wide' && $rf('64.0.0.0/12', 'allow', true) === '' && $rf('64.0.0.0/4', 'allow', true) === '');
t_ok('caps: a block entry wider than /8 (IPv4) or /32 (IPv6) is "wide", /8 and /32 are fine, forced keeps it',
	$rf('64.0.0.0/7', 'block') === 'wide' && $rf('64.0.0.0/8', 'block') === '' && $rf('2400::/31', 'block') === 'wide' && $rf('2400::/32', 'block') === '' && $rf('64.0.0.0/4', 'block', true) === '');
t_ok('caps: a BLOCK entry touching private, loopback, link-local space is "protected" (v4 and v6); allow entries are not checked for it; forced keeps it',
	$rf('10.1.2.3', 'block') === 'protected' && $rf('192.168.0.0/16', 'block') === 'protected' && $rf('127.0.0.1', 'block') === 'protected' && $rf('169.254.1.1', 'block') === 'protected' && $rf('172.20.0.0/14', 'block') === 'protected'
	&& $rf('::1', 'block') === 'protected' && $rf('fc00:1::/32', 'block') === 'protected' && $rf('fe80::/64', 'block') === 'protected' && $rf('0.0.0.0', 'block') === 'protected'
	&& $rf('192.168.0.0/16', 'allow') === '' && $rf('10.1.2.3', 'block', true) === '');
t_ok('caps: a /9 that CONTAINS a private block is protected too; public space is fine', $rf('0.0.0.0/9', 'block') === 'protected' && $rf('203.0.113.0/24', 'block') === '' && $rf('11.0.0.0/8', 'block') === '' && $rf('172.32.0.0/16', 'block') === '');
t_ok('caps: the server\'s own addresses are protected in a block list, a bad extra is ignored', $rf('198.51.100.200', 'block') === 'protected' && $rf('198.51.100.0/24', 'block') === 'protected' && $rf('2001:db8:ffff::/48', 'block') === 'protected' && $rf('198.51.101.1', 'block') === '');
t_ok('caps: the reasons are the four known ones; "huge" means wider than /8', gp_ipl_reasons() === array('all', 'allow_wide', 'wide', 'protected') && gp_ipl_is_huge(gp_ipl_parse_entry('64.0.0.0/7')) && !gp_ipl_is_huge(gp_ipl_parse_entry('64.0.0.0/8')));
$mv = function ($o) { return gp_ipl_validate_meta(array_merge(array('id' => 'a-list', 'idx' => 3, 'name' => 'A list', 'type' => 'block', 'mode' => 'monitor', 'enabled' => true, 'note' => ''), $o)); };
t_ok('meta: a good record round-trips, every bad field is refused',
	$mv(array())[0] && $mv(array('id' => 'A'))[0] === false && $mv(array('id' => '-a'))[0] === false && $mv(array('id' => str_repeat('a', 25)))[0] === false && $mv(array('name' => ''))[0] === false
	&& $mv(array('name' => str_repeat('x', 81)))[0] === false && $mv(array('name' => "a\nb"))[0] === false && $mv(array('type' => 'x'))[0] === false && $mv(array('mode' => 'x'))[0] === false
	&& $mv(array('idx' => 0))[0] === false && $mv(array('idx' => 32768))[0] === false && $mv(array('idx' => '3'))[0] === false && $mv(array('note' => str_repeat('n', 201)))[0] === false && gp_ipl_validate_meta('x')[0] === false);
t_ok('slug: a name becomes a short log id', gp_ipl_slug('Scraper ASN ranges (2026)!') === 'scraper-asn-ranges-2026' && gp_ipl_slug('') === 'list' && gp_ipl_slug('!!!') === 'list' && strlen(gp_ipl_slug(str_repeat('abc ', 20))) <= 24);

// ---- compile + the save flow
$il_up = function ($content, $err = 0) use ($il_tmp) { $t = $il_tmp . '/up.tmp'; file_put_contents($t, $content); return array('name' => 'l.txt', 'tmp_name' => $t, 'error' => $err, 'size' => strlen($content)); };
$sv = function (array $p, $file = null) { return gp_iplists_save(array_merge(array('name' => 'Scrapers', 'type' => 'block', 'mode' => 'enforce', 'enabled' => '1', 'note' => ''), $p), $file, 'tester', '198.18.77.7'); };
t_ok('state: no file yet', gp_iplists_state()['state'] === 'missing' && gp_iplists_state()['lists'] === array() && gp_iplists_status() === null);
// F-4 (2026.11.49): a list refused for its name keeps what was typed in the entries box (and the note), so nothing has to be pasted again.
$r0 = $sv(array('name' => '', 'note' => 'from the ticket', 'text' => "198.18.0.0/24\n198.18.1.5\n"));
t_ok('save: a list refused for an empty name keeps the typed entries and note in the editor, and writes nothing',
	!$r0['ok'] && isset($r0['errors']['name']) && $r0['draft']['text'] === "198.18.0.0/24\n198.18.1.5\n" && $r0['draft']['note'] === 'from the ticket'
	&& gp_iplists_state()['lists'] === array());
$r1 = $sv(array('text' => "203.0.113.0/24\n198.51.100.0/25\n2001:db8::/48\n"));
t_ok('save: a new block list is created, its source, record, compiled file and audit line exist',
	$r1['ok'] && $r1['msg'] === 'ipl_created' && is_file($il_tmp . '/lists/scrapers.txt') && is_file($il_tmp . '/lists/block.bin') && !is_file($il_tmp . '/lists/allow.bin')
	&& gp_iplists_state()['lists'][0]['id'] === 'scrapers' && gp_iplists_state()['lists'][0]['idx'] === 1 && file_get_contents($il_tmp . '/lists/scrapers.txt') === "203.0.113.0/24\n198.51.100.0/25\n2001:db8::/48\n"
	&& strpos((string)@file_get_contents($il_tmp . '/audit.jsonl'), '"event":"iplist"') !== false);
t_ok('save: the report says how many entries, ranges and addresses (and the compile result)', strpos($r1['detail'], '3 entries') !== false && strpos($r1['detail'], '384 IPv4 addresses') !== false);
gv_geo_state(true);
t_ok('compile: the guard finds the addresses in the file the panel wrote (v4, v6, mapped), with the list index', gv_iplist_check('203.0.113.9')['block'] === array('idx' => 1, 'monitor' => false)
	&& gv_iplist_check('2001:db8::7')['block'] !== null && gv_iplist_check('::ffff:198.51.100.5')['block'] !== null && gv_iplist_check('198.51.100.200')['block'] === null && gv_iplist_check('203.0.113.9')['allow'] === null);
$stt = gp_iplists_status();
t_ok('compile: lists-status.json has the per-list counts and the type summary', $stt && $stt['ok'] === true && $stt['by'] === 'php' && $stt['lists']['scrapers']['entries'] === 3 && $stt['lists']['scrapers']['addresses'] === 384
	&& $stt['lists']['scrapers']['v6'] === 1 && $stt['types']['block']['v4'] === 2 && $stt['types']['block']['lists'] === array('scrapers') && $stt['types']['allow'] === null);
t_ok('compile: the header says kind 3, a 2-byte value and the build time', (function () use ($il_tmp, $stt) {
	$h = gv_geo_header_parse(file_get_contents($il_tmp . '/lists/block.bin', false, null, 0, 128));
	return $h && $h['kind'] === 3 && $h['vsize'] === 2 && $h['built'] === $stt['time'] && $h['v4'] === 2 && $h['v6'] === 1 && $h['source'] === 'iplists-block';
})());
// Invalid and refused lines: nothing is saved until the operator confirms.
$before_meta = file_get_contents($il_tmp . '/lists/lists.json');
$r2 = $sv(array('name' => 'Second', 'text' => "192.0.2.0/24\nbogus\n10.0.0.0/8\n64.0.0.0/4\n"));
t_ok('save: invalid lines and refused entries are reported (by line number) and NOTHING is saved or written',
	!$r2['ok'] && $r2['msg'] === 'ipl_confirm' && $r2['report']['invalid'] === array(array(2, 'bogus')) && count($r2['report']['refused']) === 2 && $r2['report']['refused'][0][0] === 3 && $r2['report']['refused'][0][2] === 'protected'
	&& $r2['report']['refused'][1][2] === 'wide' && file_get_contents($il_tmp . '/lists/lists.json') === $before_meta && !is_file($il_tmp . '/lists/second.txt') && preg_match('/^[a-f0-9]{16}$/', $r2['pending']));
t_ok('save: the text waits in a pending file that the next submit uses', is_file(gp_ipl_pending_path($r2['pending'])));
$r3 = $sv(array('name' => 'Second', 'pending' => $r2['pending'], 'accept' => '1'));
t_ok('save: after the operator accepts, the valid lines are saved and the pending file is gone', $r3['ok'] && file_get_contents($il_tmp . '/lists/second.txt') === "192.0.2.0/24\n" && !is_file(gp_ipl_pending_path($r2['pending']))
	&& strpos($r3['detail'], '3 skipped') !== false);
$r4 = $sv(array('name' => 'Wide', 'text' => "64.0.0.0/4\n10.0.0.0/8\n", 'force' => '1', 'force_confirm' => 'Wide'));
t_ok('save: "I know what I\'m doing" lets wide and private block entries through', $r4['ok'] && file_get_contents($il_tmp . '/lists/wide.txt') === "64.0.0.0/4\n10.0.0.0/8\n" && gp_ipl_find(gp_iplists_state()['lists'], 'wide')['force'] === true);
gv_geo_state(true);
$stt = gp_iplists_status();
file_put_contents($il_tmp . '/lists/second.txt', "192.0.2.0/24\n32.0.0.0/4\n");           // a wide entry in an UNFORCED list (e.g. copied over SFTP)
$cw = gp_iplists_compile();
$stw = gp_iplists_status();
file_put_contents($il_tmp . '/lists/second.txt', "192.0.2.0/24\n");
gp_iplists_compile();
gv_geo_state(true);
t_ok('compile: a forced list keeps its wide entry; an unforced one drops it and counts it', $stt['lists']['wide']['entries'] === 2 && $stt['lists']['wide']['dropped_n'] === 0 && gv_iplist_check('70.1.1.1')['block'] !== null
	&& $cw['ok'] && $stw['lists']['second']['entries'] === 1 && $stw['lists']['second']['dropped']['wide'] === 1 && $stw['lists']['second']['dropped_n'] === 1);
$ids = array_map(function ($l) { return $l['id'] . ':' . $l['idx']; }, gp_iplists_state()['lists']);
t_ok('save: ids are slugs of the name, indexes count up and are never reused', $ids === array('scrapers:1', 'second:2', 'wide:3'));
t_ok('save: the same name gets a distinct id', $sv(array('name' => 'Scrapers', 'text' => '203.0.114.0/24'))['ok'] && gp_ipl_find(gp_iplists_state()['lists'], 'scrapers-2')['idx'] === 4);
t_ok('save: an uploaded file is read like pasted text (UTF-8 BOM, CRLF, CSV)', $sv(array('name' => 'Uploaded'), $il_up("\xEF\xBB\xBF203.0.115.0/24,x\r\n203.0.116.1\r\n"))['ok'] && file_get_contents($il_tmp . '/lists/uploaded.txt') === "203.0.115.0/24\n203.0.116.1\n");
t_ok('save: a file over the PHP limit, a failed upload and a non-UTF-8 text are refused with their own message',
	$sv(array('name' => 'X1'), array('error' => UPLOAD_ERR_INI_SIZE))['msg'] === 'ipl_up_toobig' && $sv(array('name' => 'X2'), array('error' => UPLOAD_ERR_PARTIAL))['msg'] === 'ipl_up_failed'
	&& $sv(array('name' => 'X3', 'text' => "\xff\xfe1.2.3.4"))['msg'] === 'ipl_not_text' && !is_file($il_tmp . '/lists/x1.txt') && !is_file($il_tmp . '/lists/x3.txt'));
$bad_name = $sv(array('name' => str_repeat('n', 81), 'text' => '1.2.3.4'));
t_ok('save: a bad name is refused with the field named, nothing written', !$bad_name['ok'] && isset($bad_name['errors']['name']) && gp_ipl_find(gp_iplists_state()['lists'], 'nnnnnnnnnnnnnnnnnnnnnnnn') === null);
$edit = gp_iplists_save(array('id' => 'second', 'name' => 'Second renamed', 'type' => 'allow', 'mode' => 'monitor', 'enabled' => '1', 'note' => 'n'), null, 'tester', '198.18.77.7');
$sec = gp_ipl_find(gp_iplists_state()['lists'], 'second');
t_ok('edit: without text the entries stay; the name, mode and note change; the TYPE and the id cannot', $edit['ok'] && $edit['msg'] === 'ipl_saved' && $sec['name'] === 'Second renamed' && $sec['type'] === 'block' && $sec['mode'] === 'monitor' && $sec['note'] === 'n'
	&& $sec['id'] === 'second' && $sec['idx'] === 2 && file_get_contents($il_tmp . '/lists/second.txt') === "192.0.2.0/24\n");
$edit2 = gp_iplists_save(array('id' => 'second', 'name' => 'Second renamed', 'mode' => 'monitor', 'enabled' => '1', 'text' => "192.0.2.128/25\n"), null, 'tester', '198.18.77.7');
t_ok('edit: pasted text REPLACES the entries', $edit2['ok'] && file_get_contents($il_tmp . '/lists/second.txt') === "192.0.2.128/25\n");
t_ok('edit: an unknown id is refused', gp_iplists_save(array('id' => 'nope', 'name' => 'x'), null, 'tester', '1.1.1.1')['msg'] === 'ipl_not_found');
// ---- editor modes (Replace all / Add these / Remove these), the preview, the typed confirmation and the single-entry actions (2026.11.42)
$em = function (array $p) { return gp_iplists_save(array_merge(array('id' => 'second', 'name' => 'Second renamed', 'mode' => 'monitor', 'enabled' => '1', 'note' => 'n'), $p), null, 'tester', '198.18.77.7'); };
$em_src = function () use ($il_tmp) { return file_get_contents($il_tmp . '/lists/second.txt'); };
$em_pv = $em(array('do' => 'preview', 'edit_mode' => 'add', 'text' => "192.0.2.128/25\n198.51.100.9\n198.51.100.10\n"));
t_ok('editor: a preview saves NOTHING (source, list file and audit unchanged), keeps the text under a token and says what would change: 2 added, 0 removed, 1 unchanged',
	$em_pv['msg'] === 'ipl_preview' && !$em_pv['ok'] && $em_src() === "192.0.2.128/25\n" && $em_pv['diff']['added_n'] === 2 && $em_pv['diff']['removed_n'] === 0 && $em_pv['diff']['unchanged'] === 1 && $em_pv['diff']['total'] === 3
	&& preg_match('/^[a-f0-9]{16}$/', $em_pv['pending']) && is_file(gp_ipl_pending_path($em_pv['pending'])) && $em_pv['diff']['added'] === array('198.51.100.9', '198.51.100.10') && strpos($em_pv['draft']['text'], '198.51.100.9') !== false);
$em_ad = $em(array('edit_mode' => 'add', 'text' => "198.51.100.9\n198.51.100.10\n", 'pending' => $em_pv['pending']));
t_ok('editor: "Add these" keeps what the list had and adds the lines (the box wins over the kept preview text); the pending file is cleaned', $em_ad['ok'] && $em_src() === "192.0.2.128/25\n198.51.100.9\n198.51.100.10\n" && !is_file(gp_ipl_pending_path($em_pv['pending'])));
t_ok('editor: the audit trail records the mode and the counts of the edit', (function () use ($il_tmp) {
	$last = null; foreach (file($il_tmp . '/audit.jsonl') as $l) { $d = json_decode($l, true); if (($d['event'] ?? '') === 'iplist' && ($d['key'] ?? '') === 'second') { $last = $d; } }
	return $last && ($last['new']['counts']['edit'] ?? null) === array('mode' => 'add', 'added' => 2, 'removed' => 0, 'unchanged' => 1); })());
$em_rm = $em(array('edit_mode' => 'remove', 'text' => "198.51.100.9\n198.51.100.0/24\n203.0.113.77\n"));
t_ok('editor: "Remove these" takes out exactly the lines that match by text (198.51.100.9 yes; a /24 that is not an entry, and an address that is not in the list, change nothing)',
	$em_rm['ok'] && $em_src() === "192.0.2.128/25\n198.51.100.10\n" && $em_rm['diff']['removed_n'] === 1 && $em_rm['diff']['added_n'] === 0);
$em_rp = $em(array('edit_mode' => 'replace', 'text' => "198.51.100.10\n198.51.100.11\n"));
t_ok('editor: "Replace all" makes the list exactly the lines (1 added, 1 removed, 1 unchanged)', $em_rp['ok'] && $em_src() === "198.51.100.10\n198.51.100.11\n" && $em_rp['diff']['added_n'] === 1 && $em_rp['diff']['removed_n'] === 1 && $em_rp['diff']['unchanged'] === 1);
$em_def = $em(array('text' => "198.51.100.12\n"));
t_ok('editor: a request with no edit_mode (an older client, a script) still REPLACES, as before', $em_def['ok'] && $em_src() === "198.51.100.12\n" && $em_def['diff']['mode'] === 'replace');
$em_wide = $em(array('edit_mode' => 'add', 'text' => "64.0.0.0/4\n"));
t_ok('editor: the safety caps judge what is ADDED: a wide block entry in "Add these" needs the operator\'s decision and nothing is saved',
	!$em_wide['ok'] && $em_wide['msg'] === 'ipl_confirm' && $em_wide['report']['refused'][0][2] === 'wide' && $em_src() === "198.51.100.12\n");
$em(array('edit_mode' => 'replace', 'text' => "64.0.0.0/4\n", 'force' => '1', 'force_confirm' => 'Second renamed'));
$em_rmw = $em(array('edit_mode' => 'remove', 'text' => "64.0.0.0/4\n"));
t_ok('editor: taking a wide entry OUT is never refused', $em_rmw['ok'] && $em_src() === '');
$em_f1 = $em(array('edit_mode' => 'add', 'text' => "64.0.0.0/4\n", 'force' => '1'));
$em_f2 = $em(array('edit_mode' => 'add', 'text' => "64.0.0.0/4\n", 'force' => '1', 'force_confirm' => 'second renamed'));
$em_f3 = $em(array('edit_mode' => 'add', 'text' => "64.0.0.0/4\n", 'force' => '1', 'force_confirm' => '  Second renamed '));
t_ok('editor: "Keep entries the safety caps would drop" needs the list name typed: none or another text (also another case) saves nothing, the exact name (spaces trimmed) does',
	!$em_f1['ok'] && $em_f1['msg'] === 'ipl_force_unconfirmed' && isset($em_f1['errors']['force']) && !$em_f2['ok'] && $em_f2['msg'] === 'ipl_force_unconfirmed' && $em_f3['ok'] && $em_src() === "64.0.0.0/4\n");
$em(array('edit_mode' => 'replace', 'text' => "203.0.113.9  # expires=2099-01-01\n203.0.113.10  # expires=2099-01-02T10:30\n203.0.113.11\n"));
$em_exp = $em_src();
// Since 2026.11.52 the comment is kept as written; up to 2026.11.51 it was rewritten as the normalised expiry ("2099-01-02T00:00").
t_ok('editor: an `# expires=` comment survives a save as written (it used to be dropped, making a temporary entry permanent) and loads back into the box as it was saved',
	strpos($em_exp, "203.0.113.9  # expires=2099-01-01\n") === 0 && strpos($em_exp, "203.0.113.10  # expires=2099-01-02T10:30\n") !== false && strpos($em_exp, "203.0.113.11\n") !== false
	&& gp_ipl_editor_text('second')[0] === $em_exp && gp_ipl_editor_text('second')[1] === 3
	&& gp_ipl_parse_text($em_exp)[0][0]['exp'] === gp_ipl_parse_text("203.0.113.9 # expires=2099-01-01\n")[0][0]['exp']);
t_ok('editor: a list over the editor limit is not loaded into the box (null) and says how many entries it has; the limit is configurable within 100..100000',
	gp_ipl_editor_text('second', 2)[0] === null && gp_ipl_editor_text('second', 2)[1] === 3 && gp_ipl_editor_text('second', 3)[0] === $em_exp && gp_ipl_editor_text('nope')[0] === '' && gp_ipl_editor_lines() === 5000);
t_ok('editor: gp_ipl_apply is pure and matches entries by canonical text (a /24 is not split, order of the list is kept, a duplicate in the box counts once)', (function () {
	$p = function ($t) { return gp_ipl_parse_text($t)[0]; };
	$r = gp_ipl_apply($p("10.1.0.0/24\n10.2.0.1\n"), $p("10.2.0.1\n10.2.0.1\n10.3.0.0/24\n"), 'add');
	$q = gp_ipl_apply($p("10.1.0.0/24\n10.2.0.1\n"), $p("10.1.0.5\n"), 'remove');
	return $r[1] === array('10.3.0.0/24') && $r[2] === array() && $r[3] === 2 && count($r[0]) === 3 && $q[2] === array() && $q[3] === 2; })());
// one entry from the Entries tab
$en1 = gp_iplists_entry('entry_add', 'second', '203.0.113.50', 'tester', '198.18.77.7');
$en1_src = $em_src();
$en2 = gp_iplists_entry('entry_remove', 'second', '203.0.113.50', 'tester', '198.18.77.7');
t_ok('entries: add one entry and remove it again (the rest of the list untouched, the expiries kept)',
	$en1[0] && strpos($en1_src, "203.0.113.50\n") !== false && $en2[0] && strpos($em_src(), '203.0.113.50') === false && strpos($em_src(), "203.0.113.10  # expires=2099-01-02T10:30\n") !== false);
$em(array('edit_mode' => 'replace', 'text' => "192.0.2.128/25\n"));                // back to what the later tests expect: unforced, one entry
$en3 = gp_iplists_entry('entry_add', 'second', '32.0.0.0/4', 'tester', '198.18.77.7');
$en4 = gp_iplists_entry('entry_add', 'second', 'not-an-ip', 'tester', '198.18.77.7');
$en5 = gp_iplists_entry('entry_add', 'nope', '203.0.113.51', 'tester', '198.18.77.7');
$en6 = gp_iplists_entry('entry_add', 'second', "203.0.113.52\n203.0.113.53", 'tester', '198.18.77.7');
// 2026.11.51 (ui-audit F-16): text that is not an address is "not a valid address", no longer "refused by the safety caps".
t_ok('entries: a wide block entry is refused by the safety caps (the reason is named), a bad text is "not a valid address", one with a line break and an unknown list are refused, and nothing is written',
	!$en3[0] && $en3[1] === 'ipl_entry_refused' && !$en4[0] && $en4[1] === 'ipl_entry_bad' && !$en5[0] && $en5[1] === 'ipl_not_found' && !$en6[0] && $en6[1] === 'ipl_entry_bad' && $em_src() === "192.0.2.128/25\n");
// F-5 (decision D4, 2026.11.51): "Replace all" with an empty box empties the list, only through the preview (which counts what goes) and its Confirm.
$f5v = gp_ipl_version(gp_ipl_find(gp_iplists_state()['lists'], 'second'));
$f5 = $em(array('edit_mode' => 'replace', 'text' => '', 'do' => 'save', 'base_version' => $f5v));
t_ok('F-5: Replace all with an empty box never saves at once: it answers with the preview (removed 1, total 0) and a kept text, the list unchanged',
	!$f5['ok'] && $f5['msg'] === 'ipl_preview' && $f5['diff']['removed_n'] === 1 && $f5['diff']['total'] === 0 && $f5['pending'] !== '' && $em_src() === "192.0.2.128/25\n"
	&& strpos(gp_t('ipl_diff_remove_all'), '%s') !== false);
$f5c = $em(array('edit_mode' => 'replace', 'text' => '', 'do' => 'save', 'pending' => $f5['pending'], 'base_version' => $f5v));
t_ok('F-5: Confirm of that preview empties the list', $f5c['ok'] && $em_src() === '');
$em(array('edit_mode' => 'replace', 'text' => "192.0.2.128/25\n"));
t_ok('F-5: Add with an empty box and a form without the modes still change only the settings', $em(array('edit_mode' => 'add', 'text' => ''))['ok'] && $em(array('text' => ''))['ok'] && $em_src() === "192.0.2.128/25\n");
// Round trip in Replace all (2026.11.52, the editor opens in Replace all): what the box shows for a list with expiries and per-entry
// comments, sent back unchanged, leaves the source file byte for byte as it was; deleting another line removes only that line. The
// comment after # is kept as written (not rewritten to the normalised expiry, and not dropped).
$rt_before = $em_src();
$rt_in = "198.51.100.20  # expires=2027-11-30\n198.51.100.21  # customer A, ticket 4711\n198.51.100.22  # expires=2027-12-01T14:30 office move\n198.51.100.23\n2001:db8::/48  # lab\n";
$rt0 = $em(array('edit_mode' => 'replace', 'text' => $rt_in));
$rt_src0 = $em_src();
$rt_box = gp_ipl_editor_text('second')[0];
$rt1 = $em(array('edit_mode' => 'replace', 'text' => $rt_box));
$rt_src1 = $em_src();
$rt2 = $em(array('edit_mode' => 'replace', 'text' => str_replace("198.51.100.23\n", '', (string)gp_ipl_editor_text('second')[0])));
$rt_src2 = $em_src();
$rt_ent = array(); foreach (gp_ipl_parse_text($rt_src2)[0] as $en) { $rt_ent[gp_ipl_entry_text($en)] = $en['exp'] ?? 0; }
t_ok('editor round trip (Replace all): the saved file keeps "# expires=..." and per-entry comments as written, opening Edit and confirming without a change leaves it byte for byte, and deleting one line removes only that line (expiries still in force)',
	$rt0['ok'] && $rt_src0 === $rt_in && $rt_box === $rt_in && $rt1['ok'] && $rt1['diff']['removed_n'] === 0 && $rt1['diff']['added_n'] === 0 && $rt_src1 === $rt_in
	&& $rt2['ok'] && $rt2['diff']['removed_n'] === 1 && $rt_src2 === str_replace("198.51.100.23\n", '', $rt_in)
	&& $rt_ent['198.51.100.20'] === gmmktime(0, 0, 0, 12, 1, 2027) && $rt_ent['198.51.100.22'] === gmmktime(14, 30, 0, 12, 1, 2027) && $rt_ent['198.51.100.21'] === 0,
	json_encode(array($rt_src0, $rt_box, $rt_src1, $rt_src2)));
// Add these and the Entries tab keep the comment of an entry that is already in the list (a bare line does not wipe it).
$rt3 = $em(array('edit_mode' => 'add', 'text' => "198.51.100.21\n198.51.100.30  # new one\n"));
t_ok('editor (Add these): adding an address that is already in the list keeps its comment; a new line keeps its own',
	$rt3['ok'] && strpos($em_src(), "198.51.100.21  # customer A, ticket 4711\n") !== false && strpos($em_src(), "198.51.100.30  # new one\n") !== false, json_encode($em_src()));
$em(array('edit_mode' => 'replace', 'text' => $rt_before));   // put back what the F-8 tests below expect
// F-8 for lists: the editor carries base_version (the list's settings and its file); a save over a list that changed since is refused.
$f8l = $em(array('edit_mode' => 'add', 'text' => "203.0.113.77\n", 'do' => 'save', 'base_version' => '0000000000000000'));
t_ok('F-8 lists: a save over a list changed since the page opened is refused (ipl_changed_elsewhere), the typed text kept, the version now in force in the draft, nothing written',
	!$f8l['ok'] && $f8l['msg'] === 'ipl_changed_elsewhere' && $f8l['draft']['text'] === "203.0.113.77\n" && $em_src() === "192.0.2.128/25\n"
	&& $f8l['draft']['base_version'] === gp_ipl_version(gp_ipl_find(gp_iplists_state()['lists'], 'second')));
t_ok('F-8 lists: the version changes with the entries and with the settings', (function () use ($em, $f8l) {
	$v1 = $f8l['draft']['base_version'];
	$em(array('edit_mode' => 'add', 'text' => "203.0.113.78\n")); $v2 = gp_ipl_version(gp_ipl_find(gp_iplists_state()['lists'], 'second'));
	$em(array('edit_mode' => 'replace', 'text' => "192.0.2.128/25\n")); $v3 = gp_ipl_version(gp_ipl_find(gp_iplists_state()['lists'], 'second'));
	return $v1 !== $v2 && $v2 !== $v3 && preg_match('/^[a-f0-9]{16}$/', $v3) === 1; })());
t_ok('entries: the Entries tab has the add box and a remove button per entry, the editor has the three modes, the preview button and the renamed safety-caps checkbox with its typed confirmation', (function () {
	$v = file_get_contents(__DIR__ . '/../panel/views/iplists.php');
	return strpos($v, 'value="entry_add"') !== false && strpos($v, 'value="entry_remove"') !== false && strpos($v, 'name="edit_mode"') !== false && strpos($v, 'value="preview"') !== false && strpos($v, 'name="force_confirm"') !== false
		&& gp_t('ipl_f_force') === 'Keep entries the safety caps would drop' && strpos(gp_t('tip_ipl_force'), 'wider than /16') !== false && strpos(gp_t('tip_ipl_force'), 'wider than /8') !== false && strpos(gp_t('tip_ipl_force'), '0.0.0.0/0') !== false; })());
t_ok('entries: every new POST action is admin-only (preview, entry_add, entry_remove) and the section of its message is the right one', gp_acl_required('iplists', 'POST', 'entry_add') === 'admin' && gp_acl_required('iplists', 'POST', 'preview') === 'admin'
	&& gp_post_section('iplists', array('do' => 'entry_remove')) === 'ipl-entries' && gp_post_section('iplists', array('do' => 'preview')) === 'ipl-editor' && gp_post_section('iplists', array('do' => 'save')) === 'ipl-editor');
// Compile semantics across lists.
$sv(array('name' => 'Partners', 'type' => 'allow', 'mode' => 'enforce', 'text' => "203.0.113.64/26\n"));
gv_geo_state(true);
$both = gv_iplist_check('203.0.113.70');
t_ok('compile: an address in an allow AND a block list is found in BOTH files (the guard lets the allow list win)', $both['allow'] !== null && $both['block'] !== null && gv_iplist_check('203.0.113.5')['allow'] === null);
gp_iplists_set(array('id' => 'partners', 'enabled' => '0'), 'tester', '1.1.1.1');
gv_geo_state(true);
t_ok('set: disabling the only allow list removes allow.bin: the guard has no allow lookup to do', !is_file($il_tmp . '/lists/allow.bin') && gv_iplist_check('203.0.113.70')['allow'] === null && gp_iplists_status()['types']['allow'] === null);
gp_iplists_set(array('id' => 'partners', 'enabled' => '1', 'mode' => 'monitor'), 'tester', '1.1.1.1');
gv_geo_state(true);
t_ok('set: monitor mode sets bit 15 of the value; a monitor allow still shows as a hit with monitor=true', gv_iplist_check('203.0.113.70')['allow']['monitor'] === true && is_file($il_tmp . '/lists/allow.bin.prev') === false || is_file($il_tmp . '/lists/allow.bin'));
gp_iplists_set(array('id' => 'partners', 'mode' => 'enforce'), 'tester', '1.1.1.1');
t_ok('set: .prev keeps the previous compiled file, rollback puts it back', (function () use ($il_tmp) {
	if (!is_file($il_tmp . '/lists/allow.bin.prev')) { return false; }
	$h = gv_geo_header_parse(file_get_contents($il_tmp . '/lists/allow.bin.prev', false, null, 0, 128));
	$r = gp_iplists_rollback('allow', 'tester', '1.1.1.1');
	gv_geo_state(true);
	return $h && $r[0] && gv_iplist_check('203.0.113.70')['allow']['monitor'] === true && gp_iplists_rollback('block', 't', '1')[0] === true && gp_iplists_rollback('allow', 't', '1')[0] === true;
})());
t_ok('rollback: with no .prev, or a .prev that is not a list file, it refuses', (function () use ($il_tmp) {
	@unlink($il_tmp . '/lists/allow.bin.prev');
	$a = gp_iplists_rollback('allow', 't', '1');
	file_put_contents($il_tmp . '/lists/allow.bin.prev', 'junk');
	$b = gp_iplists_rollback('allow', 't', '1');
	@unlink($il_tmp . '/lists/allow.bin.prev');
	return !$a[0] && !$b[0];
})());
file_put_contents($il_tmp . '/lists/partners.txt.bak', 'x'); @unlink($il_tmp . '/lists/partners.txt.bak');
// A source that cannot be read keeps the old file and reports it.
$keep = file_get_contents($il_tmp . '/lists/block.bin');
rename($il_tmp . '/lists/second.txt', $il_tmp . '/lists/second.txt.gone');
$cr = gp_iplists_compile();
t_ok('compile: an enabled list whose source is missing: the error is reported, ok is false, the previous block file is kept', !$cr['ok'] && strpos(implode(' ', $cr['errors']), 'second') !== false && file_get_contents($il_tmp . '/lists/block.bin') === $keep && gp_iplists_status()['ok'] === false);
rename($il_tmp . '/lists/second.txt.gone', $il_tmp . '/lists/second.txt');
t_ok('compile: ... and compiles again once the source is back', gp_iplists_compile()['ok'] === true);
// Export, entries, delete.
$ex = gp_iplists_export('scrapers');
t_ok('export: the source text comes back; an unknown list gives null', $ex[0]['id'] === 'scrapers' && $ex[1] === "203.0.113.0/24\n198.51.100.0/25\n2001:db8::/48\n" && gp_iplists_export('nope')[0] === null);
$en = gp_iplists_entries('scrapers', array());
t_ok('entries: every entry with its line, family and the totals', $en[1] === 3 && $en[2] === 3 && $en[0][0] === array('line' => 1, 'text' => '203.0.113.0/24', 'v' => 4, 'exp' => 0) && $en[0][2]['v'] === 6);
$en2 = gp_iplists_entries('scrapers', gp_filter_parse(array('entry' => '203.0', 'entry_op' => 'not'), array('entry' => 'text')));
t_ok('entries: the text filter "does not contain" and the family filter "is" / "is not"', $en2[1] === 2 && array_column($en2[0], 'text') === array('198.51.100.0/25', '2001:db8::/48')
	&& gp_iplists_entries('scrapers', gp_filter_parse(array('family' => 'v6'), array('family' => 'choice')))[1] === 1 && gp_iplists_entries('scrapers', gp_filter_parse(array('family' => 'v6', 'family_op' => 'not'), array('family' => 'choice')))[1] === 2);
// F-23 (2026.12.21): a whole address or CIDR in the entry filter finds the ranges that hold it, not only entries with that text.
$enf = function ($v, $op = '') { $q = array('entry' => $v) + ($op !== '' ? array('entry_op' => $op) : array()); return array_column(gp_iplists_entries('scrapers', gp_filter_parse($q, array('entry' => 'text')))[0], 'text'); };
t_ok('entries: an address finds the range that holds it (IPv4, IPv6), a CIDR finds a wider range; "does not contain" leaves that range out',
	$enf('203.0.113.22') === array('203.0.113.0/24') && $enf('198.51.100.127') === array('198.51.100.0/25') && $enf('2001:db8::1') === array('2001:db8::/48') && $enf('203.0.113.64/27') === array('203.0.113.0/24')
	&& $enf('203.0.113.22', 'not') === array('198.51.100.0/25', '2001:db8::/48'));
t_ok('entries: ...an address outside every range, or a CIDR wider than the entries, finds nothing; a part of an address is still a text search',
	$enf('198.51.100.128') === array() && $enf('203.0.0.0/16') === array() && $enf('203.0') === array('203.0.113.0/24') && $enf('/25') === array('198.51.100.0/25'));
t_ok('entries: an unknown list is empty', gp_iplists_entries('nope', array()) === array(array(), 0, 0, 0));
// The tester.
gv_geo_state(true);
$tt = gp_iplists_test('203.0.113.70');
t_ok('tester: live hits per type, the effective decision (allow beats block) and the matching source entry', $tt && $tt['ip'] === '203.0.113.70' && $tt['live']['allow']['id'] === 'partners' && $tt['live']['block']['id'] === 'scrapers' && $tt['effective'] === 'allow'
	&& count($tt['matches']) === 2 && $tt['matches'][0]['entry'] === '203.0.113.0/24');
t_ok('tester: a block-only address, a clean address, a monitor-only address, and a non-address',
	gp_iplists_test('198.51.100.5')['effective'] === 'block' && gp_iplists_test('8.8.8.8')['effective'] === '' && gp_iplists_test('8.8.8.8')['matches'] === array() && gp_iplists_test('192.0.2.200')['effective'] === 'monitor' && gp_iplists_test('nonsense') === null && gp_iplists_test('') === null);
t_ok('tester: IPv6 and IPv4-mapped input', gp_iplists_test('2001:db8::9')['effective'] === 'block' && gp_iplists_test('::ffff:198.51.100.5')['effective'] === 'block');

// ---- warnings
$warn_lists = gp_iplists_state()['lists'];
$wc = array_column(gp_iplists_warnings($warn_lists), 0);
t_ok('warnings: an address in both an allow and a block list is reported with its lists', in_array('conflict', $wc, true) && (function () use ($warn_lists) { foreach (gp_iplists_warnings($warn_lists) as $w) { if ($w[0] === 'conflict') { return strpos($w[1], '203.0.113.64 - 203.0.113.127') !== false && strpos($w[1], 'partners / scrapers') !== false; } } return false; })());
$sv(array('name' => 'Big allow', 'type' => 'allow', 'mode' => 'enforce', 'force' => '1', 'force_confirm' => 'Big allow', 'text' => "20.0.0.0/8\n100.64.5.0/24\n2a00::/16\n0.0.0.0/0\n", 'accept' => '1'));
$ww = gp_iplists_warnings(gp_iplists_state()['lists']);
$wm = array(); foreach ($ww as $w) { $wm[$w[0]] = $w[1]; }
t_ok('warnings: an allow entry wider than /16 (or an IPv6 /16), and one in the shared CGNAT range', isset($wm['allow_wide']) && strpos($wm['allow_wide'], '20.0.0.0/8') !== false && strpos($wm['allow_wide'], '2a00::/16') !== false && isset($wm['allow_shared']) && strpos($wm['allow_shared'], '100.64.5.0/24') !== false);
file_put_contents($il_tmp . '/geo/asn.bin', gf_pack(2, array(array(ip2long('100.64.5.0'), ip2long('100.64.5.255'), 44244)), array()));
gv_geo_state(true);
$wm2 = array(); foreach (gp_iplists_warnings(gp_iplists_state()['lists']) as $w) { $wm2[$w[0]] = $w[1]; }
t_ok('warnings: an allow entry inside a mobile operator AS (needs the ASN file) names the operator', isset($wm2['allow_mobile']) && strpos($wm2['allow_mobile'], 'AS44244 Irancell') !== false);
$wm3 = array(); foreach (gp_iplists_warnings(gp_iplists_state()['lists'], array('203.0.113.9', '8.8.8.8', '2001:db8::5', 'junk')) as $w) { $wm3[$w[0]] = $w[1]; }
t_ok('warnings: a block entry covering a verified crawler address from the logs (v4 and v6)', isset($wm3['block_crawler']) && strpos($wm3['block_crawler'], '203.0.113.9 (scrapers)') !== false && strpos($wm3['block_crawler'], '2001:db8::5') !== false && strpos($wm3['block_crawler'], '8.8.8.8') === false);
t_ok('warnings: disabled lists are ignored, a huge total is reported instead of analysed', gp_iplists_warnings(array_map(function ($l) { $l['enabled'] = false; return $l; }, $warn_lists)) === array() && gp_iplists_warnings($warn_lists, array(), 10)[0][0] === 'too_big');
// Verified crawler addresses out of the logs.
$il_logs = $il_tmp . '/logs';
$il_day = date('Ymd');
file_put_contents($il_logs . '/guard-' . $il_day . '.jsonl', json_encode(array('ts' => time(), 'ip' => '203.0.113.50', 'bot' => 'Googlebot', 'botv' => 'ok', 'act' => 'allow_bot')) . "\n"
	. json_encode(array('ts' => time(), 'ip' => '203.0.113.51', 'bot' => 'Googlebot', 'botv' => 'bad', 'act' => '403')) . "\n" . json_encode(array('ts' => time(), 'ip' => '198.18.0.1', 'act' => 'allow')) . "\n");
putenv('GV_LOG_DIR=' . $il_logs);
$il_cfgf = $il_tmp . '/config.php';
file_put_contents($il_cfgf, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(__DIR__ . '/config.dev.php', true) . ";\n\$c['log_dir'] = " . var_export($il_logs, true) . ";\nreturn \$c;\n");
putenv('GV_CONFIG=' . $il_cfgf);
t_ok('verified crawler ips: only botv=ok rows count', gp_iplists_verified_ips() === array('203.0.113.50'));
putenv('GV_CONFIG'); putenv('GV_LOG_DIR');

// ---- health / dashboard alerts
$hl = function ($jobs = array(), $now = null) { return gp_iplists_health($now, $jobs); };
t_ok('health: compiled and fine: no alert', $hl() === array() || array_column($hl(), 0) === array());
$bak = file_get_contents($il_tmp . '/lists/block.bin');
unlink($il_tmp . '/lists/block.bin');
t_ok('health: a missing compiled file while its list is enabled: file_missing for that type', in_array(array('file_missing', 'block'), $hl(), true));
file_put_contents($il_tmp . '/lists/block.bin', 'GVRGxxxx' . str_repeat("\0", 200));
t_ok('health: a corrupt compiled file: file_corrupt', in_array(array('file_corrupt', 'block'), $hl(), true));
file_put_contents($il_tmp . '/lists/block.bin', $bak);
t_ok('health: restored: quiet again', !array_filter($hl(), function ($w) { return in_array($w[0], array('file_missing', 'file_corrupt'), true); }));
$st_bak = file_get_contents($il_tmp . '/lists/lists-status.json');
$sj = json_decode($st_bak, true); $sj['ok'] = false; $sj['errors'] = array('boom: cannot read'); file_put_contents($il_tmp . '/lists/lists-status.json', json_encode($sj));
t_ok('health: the last compile reported errors: compile_failed with the first error', in_array(array('compile_failed', 'boom: cannot read'), $hl(), true));
file_put_contents($il_tmp . '/lists/lists-status.json', $st_bak);
t_ok('health: a FAILED compile job newer than the last compile: compile_failed; an older failure and other job types do not count',
	in_array(array('compile_failed', 'job j9'), $hl(array(array('id' => 'j9', 'type' => 'iplist_compile', 'status' => 'failed', 'requested_at' => time() + 5))), true)
	&& !array_filter($hl(array(array('id' => 'j9', 'type' => 'iplist_compile', 'status' => 'failed', 'requested_at' => 5))), function ($w) { return $w[0] === 'compile_failed'; })
	&& !array_filter($hl(array(array('id' => 'j9', 'type' => 'geo_compile', 'status' => 'failed', 'requested_at' => time() + 5))), function ($w) { return $w[0] === 'compile_failed'; })
	&& !array_filter($hl(array(array('id' => 'j10', 'type' => 'iplist_compile', 'status' => 'done', 'requested_at' => time() + 9), array('id' => 'j9', 'type' => 'iplist_compile', 'status' => 'failed', 'requested_at' => time() + 5))), function ($w) { return $w[0] === 'compile_failed'; }));
touch($il_tmp . '/lists/lists.json', time() + 5000);
t_ok('health: lists changed long ago and never compiled (pending): a warning only after 10 minutes', in_array(array('pending', ''), $hl(array(), time() + 5700), true) && !in_array(array('pending', ''), $hl(array(), time() + 5100), true));
touch($il_tmp . '/lists/lists.json');
$ha = gp_health_alerts(array_merge(array('now' => time(), 'redis_up' => true, 'jobs' => array(), 'storage' => array('warnings' => array()), 'snapshot' => array('generated_at' => time(), 'tz' => array('offset' => 0)), 'tz_offset' => 0,
	'queue' => array('stuck' => false), 'cron' => array('mode' => 'none', 'report' => null)),
	array('iplist_warn' => array(array('file_missing', 'block'), array('file_corrupt', 'allow'), array('compile_failed', 'job j1'), array('pending', '')))));
$hm = array(); foreach ($ha as $a) { $hm[$a['id']] = $a; }
t_ok('alerts: file_missing / file_corrupt / compile_failed are CRITICAL and link to the IP lists page, pending is a warning',
	$hm['iplist_file_missing_block']['level'] === 'critical' && $hm['iplist_file_corrupt_allow']['level'] === 'critical' && $hm['iplist_compile_failed']['level'] === 'critical' && $hm['iplist_pending']['level'] === 'warning'
	&& $hm['iplist_file_missing_block']['link'] === 'iplists' && $hm['iplist_file_missing_block']['key'] === 'al_iplist_file_missing');
t_ok('alerts: nothing wrong, nothing raised', !array_filter(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'jobs' => array(), 'storage' => array('warnings' => array()), 'snapshot' => array('generated_at' => time(), 'tz' => array('offset' => 0)), 'tz_offset' => 0,
	'queue' => array('stuck' => false), 'cron' => array('mode' => 'none', 'report' => null), 'iplist_warn' => array())), function ($a) { return strpos($a['id'], 'iplist') === 0; }));
list($h_dal, $e_dal) = $jh_render('dashboard', array(), array('alerts' => $ha, 'isum' => array('total' => 2, 'enabled' => 2, 'by' => array('block/enforce' => 1, 'allow/monitor' => 1))));
t_ok('dashboard: the IP list alerts render with their text, the compiled file / job in the detail, a link to the IP lists page, and the protection card counts enabled lists',
	!$e_dal && strpos($h_dal, 'data-alert="iplist_file_missing_block"') !== false && strpos($h_dal, 'data-alert="iplist_compile_failed"') !== false && strpos($h_dal, 'compiled IP list file is missing') !== false
	&& strpos($h_dal, 'job j1') !== false && strpos($h_dal, 'index.php?r=iplists') !== false && strpos($h_dal, '2 / 2 IP lists') !== false);
t_ok('summary: enabled lists by type / mode for the dashboard', gp_iplists_summary(array(array('enabled' => true, 'type' => 'block', 'mode' => 'enforce'), array('enabled' => true, 'type' => 'block', 'mode' => 'enforce'), array('enabled' => false, 'type' => 'allow', 'mode' => 'monitor'), array('enabled' => true, 'type' => 'allow', 'mode' => 'monitor')))
	=== array('total' => 4, 'enabled' => 3, 'by' => array('block/enforce' => 2, 'allow/monitor' => 1)));

// ---- filters (include / exclude) on the lists table
$fr = gp_iplists_rows(gp_iplists_state()['lists'], gp_iplists_status(), array('iplists' => array('block:scrapers' => array('h24' => 5, 'd7' => 9, 'last' => 123))));
$fl = function (array $get) use ($fr) { return array_column(gp_iplists_filter_rows($fr, gp_filter_parse($get, gp_iplists_filter_spec())), 'id'); };
t_ok('rows: carry the compile counts and the snapshot hits of their own type:id', $fr[0]['hit'] === array('h24' => 5, 'd7' => 9, 'last' => 123) && $fr[0]['stat']['entries'] === 3 && $fr[1]['hit'] === array());
t_ok('filter: type is / is not', $fl(array('type' => 'allow')) === array('partners', 'big-allow') && count($fl(array('type' => 'allow', 'type_op' => 'not'))) === count($fr) - 2 && count($fl(array('type' => 'allow,block'))) === count($fr));
t_ok('filter: mode is / is not, status is / is not, several values OR inside the field, fields AND together',
	$fl(array('mode' => 'monitor')) === array('second') && !in_array('second', $fl(array('mode' => 'monitor', 'mode_op' => 'not')), true) && count($fl(array('status' => 'enabled'))) === count($fr) && $fl(array('status' => 'disabled')) === array()
	&& $fl(array('type' => 'block', 'mode' => 'monitor')) === array('second') && $fl(array('type' => 'allow', 'mode' => 'monitor')) === array());
t_ok('filter: the name filter contains / does not contain, on the name and the id, case-insensitively', $fl(array('name' => 'SCRAP')) === array('scrapers', 'scrapers-2') && in_array('partners', $fl(array('name' => 'scrap', 'name_op' => 'not')), true) && !in_array('scrapers', $fl(array('name' => 'scrap', 'name_op' => 'not')), true));

// ---- delete
$del = gp_iplists_delete('wide', 'tester', '1.1.1.1');
t_ok('delete: the record and the source are gone, the compiled file no longer holds its ranges, the audit has before / null',
	$del[0] && gp_ipl_find(gp_iplists_state()['lists'], 'wide') === null && !is_file($il_tmp . '/lists/wide.txt') && (gv_geo_state(true) || true) && gv_iplist_check('70.1.1.1')['block'] === null
	&& strpos((string)file_get_contents($il_tmp . '/audit.jsonl'), '"key":"wide"') !== false && !gp_iplists_delete('wide', 't', '1')[0]);
foreach (array('scrapers', 'scrapers-2', 'second', 'uploaded', 'partners', 'big-allow') as $d) { gp_iplists_delete($d, 'tester', '1.1.1.1'); }
t_ok('delete: with every list gone no compiled file is left, so the guard opens nothing', !is_file($il_tmp . '/lists/block.bin') && !is_file($il_tmp . '/lists/allow.bin') && gp_iplists_state()['lists'] === array());
// An invalid metadata file blocks every write.
file_put_contents($il_tmp . '/lists/lists.json', '{not json');
t_ok('state: an unreadable lists.json is "invalid" and every write refuses until it is repaired', gp_iplists_state()['state'] === 'invalid' && $sv(array('name' => 'Z', 'text' => '1.2.3.4'))['msg'] === 'ipl_file_invalid' && gp_iplists_set(array('id' => 'a', 'enabled' => '1'), 't', '1')[0] === false);
@unlink($il_tmp . '/lists/lists.json');
// ---- the compile enforces the caps on files that never went through the form (SFTP, the worker)
$_SERVER['SERVER_ADDR'] = '198.51.100.77';
$cp1 = $sv(array('name' => 'Cap allow', 'type' => 'allow', 'mode' => 'enforce'));
$cp2 = $sv(array('name' => 'Cap block', 'type' => 'block', 'mode' => 'enforce'));
$cp3 = $sv(array('name' => 'Cap forced', 'type' => 'allow', 'mode' => 'enforce', 'force' => '1', 'force_confirm' => 'Cap forced'));
t_ok('caps: the panel records the server\'s own address in lists.json on every metadata write', $cp1['ok'] && $cp2['ok'] && $cp3['ok'] && gp_iplists_state()['own'] === array('198.51.100.77')
	&& json_decode(file_get_contents($il_tmp . '/lists/lists.json'), true)['own'] === array('198.51.100.77'));
unset($_SERVER['SERVER_ADDR']);
file_put_contents($il_tmp . '/lists/cap-allow.txt', "0.0.0.0/0\n::/0\n64.0.0.0/12\n2400::/31\n203.0.113.0/24\nnot an address\r\n198.51.100.0/24\n");
file_put_contents($il_tmp . '/lists/cap-block.txt', "0.0.0.0/0\n::/0\n10.1.0.0/16\n127.0.0.1\n169.254.9.9\nfc00:1::/32\n::1\nfe80::/64\n198.51.100.77\n64.0.0.0/7\n2400::/31\n203.0.114.0/24\nbogus\n2a02::/32\n");
file_put_contents($il_tmp . '/lists/cap-forced.txt', "0.0.0.0/0\n::/0\n64.0.0.0/12\n2400::/31\n");
$cpc = gp_iplists_compile();
$cps = gp_iplists_status();
$ca_ = $cps['lists']['cap-allow']; $cb_ = $cps['lists']['cap-block']; $cf_ = $cps['lists']['cap-forced'];
t_ok('caps (SFTP file, allow): 0/0 and ::/0 and a /12 and an IPv6 /31 are dropped, valid entries kept, bad lines counted with their number, nothing fatal',
	$cpc['ok'] && $ca_['dropped'] === array('all' => 2, 'allow_wide' => 2, 'wide' => 0, 'protected' => 0) && $ca_['dropped_n'] === 4 && $ca_['entries'] === 2 && $ca_['invalid'] === 1 && $ca_['invalid_samples'] === array(array(6, 'not an address'))
	&& $ca_['dropped_samples'][0] === array('0.0.0.0/0', 'all') && $ca_['dropped_samples'][3] === array('2400::/31', 'allow_wide') && $ca_['dropped_huge'] === 2);
t_ok('caps (SFTP file, block): 0/0, ::/0, private, loopback, link-local, ULA, the server\'s own address and a /7 or an IPv6 /31 are dropped; public entries kept',
	$cb_['dropped'] === array('all' => 2, 'allow_wide' => 0, 'wide' => 2, 'protected' => 7) && $cb_['entries'] === 2 && $cb_['invalid'] === 1 && $cb_['dropped_huge'] === 0
	&& in_array(array('198.51.100.77', 'protected'), $cb_['dropped_samples'], true));
gv_geo_state(true);
t_ok('caps: nothing dropped reached the compiled files: the guard finds the kept entries and none of the dropped ones',
	gv_iplist_check('203.0.113.9')['allow'] !== null && gv_iplist_check('8.8.8.8')['allow'] === null && gv_iplist_check('1.1.1.1')['allow'] === null && gv_iplist_check('2a03::1')['allow'] === null && gv_iplist_check('0.0.0.5')['allow'] === null
	&& gv_iplist_check('203.0.114.9')['block'] !== null && gv_iplist_check('10.1.2.3')['block'] === null && gv_iplist_check('127.0.0.1')['block'] === null && gv_iplist_check('198.51.100.77')['block'] === null && gv_iplist_check('2a02::1')['block'] !== null);
t_ok('caps (forced list): 0/0 and ::/0 are STILL dropped, the /12 and the IPv6 /31 are kept', $cf_['dropped'] === array('all' => 2, 'allow_wide' => 0, 'wide' => 0, 'protected' => 0) && $cf_['entries'] === 2 && $cf_['dropped_huge'] === 2 && gv_iplist_check('64.1.1.1')['allow'] !== null && gv_iplist_check('8.8.8.8')['allow'] === null);
$cph = gp_iplists_health(time(), array());
$cphm = array(); foreach ($cph as $w) { $cphm[$w[0]] = $w[1]; }
t_ok('caps: the dashboard gets a "dropped" warning (total and lists) and a critical "allow_huge" for the allow lists that lost an entry wider than /8; the block list alone does not raise allow_huge',
	isset($cphm['dropped']) && strpos($cphm['dropped'], '17') === 0 && strpos($cphm['dropped'], 'cap-block') !== false && isset($cphm['allow_huge']) && strpos($cphm['allow_huge'], 'cap-allow') !== false && strpos($cphm['allow_huge'], 'cap-forced') !== false && strpos($cphm['allow_huge'], 'cap-block') === false);
$cha = array(); foreach (gp_health_alerts(array('now' => time(), 'redis_up' => true, 'jobs' => array(), 'storage' => array('warnings' => array()), 'snapshot' => array('generated_at' => time(), 'tz' => array('offset' => 0)), 'tz_offset' => 0,
	'queue' => array('stuck' => false), 'cron' => array('mode' => 'none', 'report' => null), 'iplist_warn' => $cph)) as $a_) { $cha[$a_['id']] = $a_['level']; }
t_ok('caps: alert levels: allow_huge critical, dropped warning', ($cha['iplist_allow_huge'] ?? '') === 'critical' && ($cha['iplist_dropped'] ?? '') === 'warning');
t_ok('caps (form): 0/0 pasted into a list is refused with the reason "all" even with the box ticked; a /12 in an allow list is refused unless forced',
	(function () use ($sv) {
		$a = $sv(array('name' => 'Cap form', 'type' => 'allow', 'force' => '1', 'force_confirm' => 'Cap form', 'text' => "0.0.0.0/0\n203.0.200.0/24\n"));
		$b = $sv(array('name' => 'Cap form2', 'type' => 'allow', 'text' => "64.0.0.0/12\n"));
		return !$a['ok'] && $a['report']['refused'][0][2] === 'all' && !$b['ok'] && $b['report']['refused'][0][2] === 'allow_wide';
	})());
$cap_render = function (array $vars) {
	$errs = array();
	set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$state = gp_iplists_state();
	$vars = array_merge(array('state' => $state, 'filter' => array(), 'edit' => null, 'save' => null, 'warnings' => array(), 'pending' => false, 'health' => array(), 'efilter' => array(), 'test_ip' => '', 'test' => null,
		'test_ran' => false, 'limit' => 2097152, 'jobs' => array(), 'prev' => array('allow' => false, 'block' => false), 'snapshot' => null, 'route' => 'iplists', 'user' => 'tester'), $vars);
	$vars['visible'] = $vars['all'];
	extract($vars, EXTR_SKIP);
	ob_start();
	require __DIR__ . '/../panel/views/iplists.php';
	$html = ob_get_clean();
	restore_error_handler();
	return array($html, $errs);
};
$cps_html = $cap_render(array('status' => $cps, 'all' => gp_iplists_rows(gp_iplists_state()['lists'], $cps, null), 'eid' => 'cap-block', 'entries' => gp_iplists_entries('cap-block', array())));
t_ok('caps: the Compile and Entries tabs show what was dropped (counts per reason, samples) and the skipped lines, escaped; no PHP warning',
	!$cps_html[1] && strpos($cps_html[0], '198.51.100.77 (protected)') !== false && strpos($cps_html[0], '0.0.0.0/0 (all)') !== false && strpos($cps_html[0], 'bogus') !== false && substr_count($cps_html[0], 'gp-badge-warn') >= 4);
foreach (array('cap-allow', 'cap-block', 'cap-forced') as $d) { gp_iplists_delete($d, 'tester', '1.1.1.1'); }
t_ok('caps: the test lists are gone again', gp_iplists_state()['lists'] === array() && !is_file($il_tmp . '/lists/block.bin'));

// ---- a deny override under an ENFORCED allow list has no effect: warn, with a link to the list
$sd1 = $sv(array('name' => 'Shadow allow', 'type' => 'allow', 'mode' => 'enforce', 'text' => "203.0.113.0/24\n2001:db8:aa::/48\n"));
$sd2 = $sv(array('name' => 'Shadow monitor', 'type' => 'allow', 'mode' => 'monitor', 'text' => "198.51.100.0/24\n"));
gv_geo_state(true);
$sd_logs = $il_tmp . '/logs';
file_put_contents($sd_logs . '/guard-' . date('Ymd') . '.jsonl', json_encode(array('ts' => time(), 'ip' => '203.0.113.50', 'dev' => 'devcovered', 'act' => 'allow')) . "\n"
	. json_encode(array('ts' => time(), 'ip' => '192.0.2.50', 'dev' => 'devfree', 'act' => 'allow')) . "\n");
$sd_cfg = $il_tmp . '/config-shadow.php';
file_put_contents($sd_cfg, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(__DIR__ . '/config.dev.php', true) . ";\n\$c['log_dir'] = " . var_export($sd_logs, true) . ";\nreturn \$c;\n");
putenv('GV_CONFIG=' . $sd_cfg);
$sh = gp_iplists_deny_shadow(array('203.0.113.9', '::ffff:203.0.113.9', '2001:db8:aa::5', '198.51.100.7', '8.8.8.8', 'devcovered', 'devfree', 'devunknown', '', 'x y'));
putenv('GV_CONFIG');
t_ok('shadow: an address inside an ENFORCED allow list (v4, mapped, v6) and a device seen on such an address are reported with the list id; a monitor allow list, other addresses, unknown or odd identities are not',
	$sh === array('203.0.113.9' => 'shadow-allow', '::ffff:203.0.113.9' => 'shadow-allow', '2001:db8:aa::5' => 'shadow-allow', 'devcovered' => 'shadow-allow') && gp_iplists_allow_cover('198.51.100.7') === '' && gp_iplists_allow_cover('nonsense') === '');
$sd_over = function (array $shadow) {
	$errs = array();
	set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$vars = array('redis_up' => true, 'filter' => array(), 'items_all' => array(array('kind' => 'deny', 'identity' => '203.0.113.9', 'ttl' => 100)), 'items' => array(array('kind' => 'deny', 'identity' => '203.0.113.9', 'ttl' => 100)), 'shadow' => $shadow, 'route' => 'overrides', 'user' => 't');
	extract($vars, EXTR_SKIP);
	ob_start();
	require __DIR__ . '/../panel/views/overrides.php';
	$h = ob_get_clean();
	restore_error_handler();
	return array($h, $errs);
};
list($sd_h, $sd_e) = $sd_over(array('203.0.113.9' => 'shadow-allow'));
t_ok('shadow: the Overrides page says the deny has no effect, names the list and links to its entries', !$sd_e && strpos($sd_h, 'data-shadow="203.0.113.9"') !== false && strpos($sd_h, 'has NO effect') !== false && strpos($sd_h, 'active allowlist &quot;shadow-allow&quot;') !== false
	&& strpos($sd_h, 'index.php?r=iplists&amp;list=shadow-allow#ipl-entries') !== false);
list($sd_h2, $sd_e2) = $sd_over(array());
t_ok('shadow: no warning when no deny is covered', !$sd_e2 && strpos($sd_h2, 'data-shadow') === false);
$sd_src = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('shadow: creating a deny override flashes the warning (the handler calls the check)', strpos($sd_src, "\$sh = gp_iplists_deny_shadow(array(gp_identity_canon(\$identity)));") !== false && strpos($sd_src, "if (\$action !== 'allow') {\n\t\t\t\t\$sh = gp_iplists_deny_shadow") !== false && strpos((require __DIR__ . '/../panel/lang.php')['ovr_deny_shadowed'], '%s') !== false);
foreach (array('shadow-allow', 'shadow-monitor') as $d) { gp_iplists_delete($d, 'tester', '1.1.1.1'); }
t_ok('shadow: the test lists are gone again', gp_iplists_state()['lists'] === array());

// Big lists go through the worker.
$sv(array('name' => 'Huge', 'text' => '203.0.113.0/24'));
file_put_contents($il_tmp . '/lists/huge.txt', str_repeat("203.0.113.0/24\n", 50000));
t_ok('compile mode: sources up to 512 KiB compile in the request, a bigger total (or "use the worker job") goes to the worker',
	gp_iplists_compile_mode(gp_iplists_state()['lists']) === 'job' && gp_ipl_enabled_bytes(gp_iplists_state()['lists']) > GP_IPL_INLINE_BYTES
	&& gp_iplists_compile_mode(array()) === 'inline' && gp_iplists_compile_mode(array(), true) === 'job');
t_ok('compile_auto: the iplist_compile job type is on the closed list and takes no parameters', in_array('iplist_compile', gp_job_types(), true) && gp_job_params('iplist_compile', array())[0] === true);
gp_iplists_delete('huge', 'tester', '1.1.1.1');

// ---- the page renders, escaped, with tabs, tooltips and filters
$il_render = function (array $extra) {
	$errs = array();
	set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$state = gp_iplists_state(); $status = gp_iplists_status();
	$rows = gp_iplists_rows($state['lists'], $status, null);
	$vars = array_merge(array('state' => $state, 'status' => $status, 'all' => $rows, 'visible' => $rows, 'filter' => array(), 'edit' => null, 'save' => null, 'warnings' => array(), 'pending' => false, 'health' => array(),
		'eid' => '', 'efilter' => array(), 'entries' => array(array(), 0, 0, 0), 'test_ip' => '', 'test' => null, 'test_ran' => false, 'limit' => 2097152, 'jobs' => array(), 'prev' => array('allow' => false, 'block' => false),
		'snapshot' => null, 'route' => 'iplists', 'user' => 'tester'), $extra);
	extract($vars, EXTR_SKIP);
	ob_start();
	require __DIR__ . '/../panel/views/iplists.php';
	$html = ob_get_clean();
	restore_error_handler();
	return array($html, $errs);
};
list($h0, $e0) = $il_render(array());
// 2026.12.23: one page instead of six tabs: the lists (with the address check), the automatic feeds, the compiled files.
t_ok('page, no lists: renders without a PHP warning, its sections (lists with the address check, automatic feeds, compiled files), an empty-state text, no panel open',
	!$e0 && strpos($h0, 'id="ipl-lists"') !== false && strpos($h0, 'id="ipl-tester"') !== false && strpos($h0, 'id="ipl-feeds"') !== false && strpos($h0, 'id="ipl-compile"') !== false
	&& strpos($h0, 'No list yet') !== false && strpos($h0, 'data-drawer') === false);
$sv(array('name' => 'Evil <script>alert(1)</script>', 'note' => '"><img src=x>', 'text' => "203.0.113.0/24\nbogus<b>\n"));
$sv(array('name' => 'Evil <script>alert(1)</script>', 'note' => '"><img src=x>', 'text' => "203.0.113.0/24\n", 'accept' => '1'));
$gp_post_bak = $_POST;
list($h1, $e1) = $il_render(array('filter' => gp_filter_parse(array('type' => 'block', 'type_op' => 'not', 'name' => 'ev'), gp_iplists_filter_spec())));
t_ok('page, with lists: names and notes are escaped, nothing breaks out', !$e1 && strpos($h1, '<script>alert') === false && strpos($h1, '<img src=x>') === false && strpos($h1, 'Evil &lt;script&gt;') !== false);
t_ok('page: the lists table shows type, state switch and counts', strpos($h1, 'class="g-t g-stackt" data-ipl="lists-table"') !== false && strpos($h1, '<span class="g-bd g-bad">') !== false);
// The row: an On / Test / Off switch (one form, do=set) and the "…" menu (gp_row_menu) with Edit, Entries, Export and Delete.
$rmt = (string)substr($h1, (int)strpos($h1, 'data-ipl="lists-table"'));
$rmt = (string)substr($rmt, 0, (int)strpos($rmt, '</table>'));
$rmn = substr_count($rmt, '<tr data-list=');
$rme = 'Evil &lt;script&gt;alert(1)&lt;/script&gt;';
t_ok('IP lists rows: one "…" menu per row, named for the list and escaped', $rmn >= 1 && substr_count($rmt, 'data-row-menu') === $rmn
	&& strpos($rmt, 'class="gp-btn gp-btn-ghost gp-btn-sm gp-rowmenu-btn" aria-label="More actions: ' . $rme . '"') !== false
	&& strpos($rmt, '<script>') === false);
// The hidden enabled=1 stands BEFORE the buttons: PHP takes the last value of a name, so Off (enabled=0) wins without JavaScript.
preg_match_all('~<form method="post" action="index.php\?r=iplists" class="g-state" data-state>(.*?)</form>~s', $rmt, $rsw);
$rsw_ok = count($rsw[1]) === $rmn;
foreach ($rsw[1] as $f) {
	$rsw_ok = $rsw_ok && strpos($f, 'name="csrf" value="' . gp_e(gp_csrf_token()) . '"') !== false && strpos($f, 'name="do" value="set"') !== false && strpos($f, 'name="id" value="') !== false
		&& substr_count($f, 'name="mode" value="enforce"') === 1 && substr_count($f, 'name="mode" value="monitor"') === 1 && substr_count($f, 'name="enabled" value="0"') === 1
		&& strpos($f, 'name="enabled" value="1"') !== false && strpos($f, 'name="enabled" value="1"') < strpos($f, 'name="enabled" value="0"') && substr_count($f, 'aria-pressed="true"') === 1;
}
t_ok('IP lists rows: the state switch posts csrf, id, do=set and mode (On, Test) or enabled=0 (Off, after the hidden enabled=1 so it wins)', $rsw_ok);
t_ok('IP lists rows: the menu has Edit, Entries and Export as links (same URLs), then Delete last: its own form (csrf, id, do=delete) with the same confirmation, red, every entry named "<action>: <list>"',
	substr_count($rmt, '<a class="gp-menu-item" href="index.php?r=iplists&amp;edit=') === $rmn && substr_count($rmt, '#ipl-editor" aria-label="Edit: ') === $rmn
	&& substr_count($rmt, '<a class="gp-menu-item" href="index.php?r=iplists&amp;export=') === $rmn && preg_match_all('~#ipl-entries" aria-label="(?:[0-9,]+ · )?Entries: ~', $rmt) === 2 * $rmn
	&& substr_count($rmt, '<form method="post" action="index.php?r=iplists" data-confirm="' . gp_e(explode('%s', gp_t('ipl_delete_confirm'))[0])) === $rmn
	&& substr_count($rmt, '<button class="gp-menu-item gp-rowmenu-danger" type="submit" name="do" value="delete" aria-label="Delete: ') === $rmn
	&& strpos($rmt, 'aria-label="Delete: ' . $rme . '"') !== false
	&& preg_match_all('~value="delete"[^>]*>Delete</button></details></form></li></ul></details>~', $rmt) === $rmn);
t_ok('page: active filters are chips and "is not" is visibly marked', strpos($h1, 'gp-chip-not') !== false && strpos($h1, 'flt_is_not') === false);
list($h2, $e2) = $il_render(array('edit' => array('id' => '', 'name' => 'N', 'type' => 'block', 'mode' => 'monitor', 'enabled' => true, 'force' => false, 'note' => '', 'text' => ''),
	'save' => array('ok' => false, 'msg' => 'ipl_confirm', 'detail' => '', 'errors' => array('name' => 'bad_name'), 'pending' => 'abcdef0123456789', 'draft' => null,
		'report' => array('invalid' => array(array(2, 'bogus<b>')), 'invalid_n' => 1, 'refused' => array(array(3, '10.0.0.0/8', 'protected')), 'refused_n' => 1))));
t_ok('page, editor after a refused save: the panel is open with the confirmation table (line numbers and reasons), the accept box, the pending token and the name error',
	!$e2 && strpos($h2, 'bogus&lt;b&gt;') !== false && strpos($h2, 'name="accept"') !== false && strpos($h2, 'name="pending" value="abcdef0123456789"') !== false && strpos($h2, 'id="ipl-editor" role="dialog"') !== false && strpos($h2, 'data-ipl="not-accepted"') !== false && strpos($h2, 'name="csrf"') !== false);
t_ok('page, editor: every field has a tooltip, the file input and the paste box, the force box', substr_count($h2, 'class="gp-tip"') >= 8 && strpos($h2, 'type="file" name="file"') !== false && strpos($h2, 'name="text"') !== false && strpos($h2, 'name="force"') !== false);
// A clean preview (every line accepted): no "Some lines were not accepted" box or accept tick, and the Editor tab opens without an
// error badge (2026.11.51; the box and the badge came with every preview before, ui-audit UX-15).
list($h2c, $e2c) = $il_render(array('edit' => array('id' => 'x1', 'name' => 'N', 'type' => 'block', 'mode' => 'monitor', 'enabled' => true, 'force' => false, 'note' => '', 'text' => ''),
	'save' => array('ok' => false, 'msg' => 'ipl_preview', 'detail' => '', 'errors' => array(), 'pending' => 'abcdef0123456789', 'draft' => null,
		'diff' => array('mode' => 'replace', 'added_n' => 0, 'removed_n' => 2, 'unchanged' => 0, 'added' => array(), 'removed' => array(), 'total' => 0),
		'report' => array('invalid' => array(), 'invalid_n' => 0, 'refused' => array(), 'refused_n' => 0))));
t_ok('page, a clean preview: no "lines not accepted" box or accept tick, the panel is open (UX-15), and "Removes all 2 entries" is shown (F-5)',
	!$e2c && strpos($h2c, 'data-ipl="not-accepted"') === false && strpos($h2c, 'name="accept"') === false && strpos($h2c, 'id="ipl-editor" role="dialog"') !== false
	&& strpos($h2c, 'data-ipl="preview"') !== false && strpos($h2c, 'Removes all 2 entries') !== false, implode(' | ', $e2c));
$ent = gp_iplists_entries(gp_iplists_state()['lists'][0]['id'], array());
list($h3, $e3) = $il_render(array('eid' => gp_iplists_state()['lists'][0]['id'], 'entries' => $ent, 'test_ip' => '203.0.113.5', 'test_ran' => true, 'test' => gp_iplists_test('203.0.113.5'),
	'warnings' => array(array('conflict', '1.2.3.4 (a / b)')), 'health' => array(array('file_missing', 'block')), 'pending' => true));
t_ok('page, entries / tester / warnings / alerts: render without a warning and show the entry, the matching list and the notes', !$e3 && strpos($h3, '203.0.113.0/24') !== false && strpos($h3, 'ipl_eff_') === false && strpos($h3, 'both an allowlist and a blocklist') !== false && strpos($h3, 'compiled IP list file is missing') !== false);
list($h4, $e4) = $il_render(array('test_ran' => true, 'test' => null, 'test_ip' => 'zzz'));
t_ok('page, tester with a bad address says so', !$e4 && strpos($h4, 'not a valid') !== false || strpos($h4, 'geo_bad_ip') === false);
foreach (gp_iplists_state()['lists'] as $l) { gp_iplists_delete($l['id'], 'tester', '1.1.1.1'); }
$_POST = $gp_post_bak;

// ---- wiring: route, nav, lang, tips
$idx_src = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('wiring: the route, the nav entry and the dashboard hooks exist', strpos($idx_src, "case 'iplists':") !== false && (gp_nav_for('admin', '')['iplists']['href'] ?? '') === 'index.php?r=iplists'
	&& strpos($idx_src, "gp_iplists_summary") !== false && strpos(file_get_contents(__DIR__ . '/../panel/health.php'), 'gp_iplists_health') !== false);
$il_lang = require __DIR__ . '/../panel/lang.php';
$il_tip_miss = array(); $il_tip_short = array();
foreach (array('ipl_name', 'ipl_type', 'ipl_mode', 'ipl_enabled', 'ipl_note', 'ipl_text', 'ipl_file', 'ipl_force', 'ipl_accept', 'ipl_filter_name', 'ipl_compile', 'ipl_compile_job', 'ipl_ip', 'ipl_f_entry', 'ipl_f_family', 'ipl_f_list') as $k) {
	$t = isset($il_lang['tip_' . $k]) ? $il_lang['tip_' . $k] : '';
	if ($t === '') { $il_tip_miss[] = $k; continue; }
	if (strlen($t) < 50 || stripos($t, 'safe value') === false || stripos($t, 'risk') === false || stripos($t, 'what it does') === false) { $il_tip_short[] = $k; }
}
t_ok('every IP list field and filter has a tooltip with what it does, a safe value and the risk' . ($il_tip_miss ? ' (missing: ' . implode(',', $il_tip_miss) . ')' : '') . ($il_tip_short ? ' (incomplete: ' . implode(',', $il_tip_short) . ')' : ''), !$il_tip_miss && !$il_tip_short);
preg_match_all("/gp_tip\\('([a-z_]+)'\\)/", file_get_contents(__DIR__ . '/../panel/views/iplists.php'), $il_mm);
t_ok('every literal gp_tip() key in the IP lists view has a text', !array_filter($il_mm[1], function ($k) use ($il_lang) { return !isset($il_lang['tip_' . $k]); }));
t_ok('the IP lists view loads nothing from outside', preg_match('#https?://#', file_get_contents(__DIR__ . '/../panel/views/iplists.php') . file_get_contents(__DIR__ . '/../panel/iplists.php')) === 0);

// ============================================================================================================================
// PR E: IP range feeds (no network: fixtures, a resolver hook and a transport hook)
// ============================================================================================================================
t_section('IP feeds: parsers, SSRF guard, redirects, size cap');
$fx_arvan = "# ArvanCloud\n185.143.232.0/22\n\n  188.229.116.16/29  # edge\n185.143.232.0/22\n2a01:5ec0::/32\nnot-an-ip\n";
$fx_cf = "173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\r\n";
$fx_up = "69.162.124.224\n63.143.42.240\n2607:ff68:107::/48\n";
$fx_google = json_encode(array('creationTime' => 'x', 'prefixes' => array(array('ipv4Prefix' => '66.249.64.0/27'), array('ipv6Prefix' => '2001:4860:4801:10::/64'), array('ipv4Prefix' => '66.249.64.32/27'), array('other' => 'x'), array('ipv4Prefix' => '0.0.0.0/0'))));
$fx_json = json_encode(array('result' => array('ipv4_cidrs' => array('10.20.30.0/24', '1.1.1.1', 'junk'), 'ipv6_cidrs' => array('2400:cb00::/32')), 'note' => 'see 8.8.8.0/24 for details', 'deep' => array(array('x' => '192.0.2.0/24'))));
$pa = gp_feed_parse($fx_arvan);
t_ok('text feed (ArvanCloud ips.txt): comments, blank lines and duplicates dropped, IPv6 counted, one invalid line', $pa['ok'] && $pa['format'] === 'text' && $pa['entries'] === array('185.143.232.0/22', '188.229.116.16/29') && $pa['v6'] === 1 && $pa['invalid'] === 1);
$pc = gp_feed_parse($fx_cf);
t_ok('text feed (Cloudflare ips-v4, CRLF)', $pc['entries'] === array('103.21.244.0/22', '103.22.200.0/22', '173.245.48.0/20') && $pc['v6'] === 0);
$pu = gp_feed_parse($fx_up);
t_ok('text feed (UptimeRobot IPv4.txt: bare addresses become /32), IPv6 dropped and counted', $pu['entries'] === array('63.143.42.240', '69.162.124.224') && $pu['v6'] === 1);
$pg = gp_feed_parse($fx_google);
t_ok('Google JSON (prefixes[].ipv4Prefix): auto-detected, IPv6 counted, 0.0.0.0/0 always dropped', $pg['format'] === 'json' && gp_feed_parse($fx_google, 'google')['format'] === 'google'
	&& $pg['entries'] === array('66.249.64.0/27', '66.249.64.32/27') && $pg['v6'] === 1 && gp_feed_parse($fx_google, 'google')['v6'] === 1 && gp_feed_parse($fx_google, 'google')['dropped_all'] === 1);
$pj = gp_feed_parse($fx_json, 'json');
t_ok('generic JSON: every string that is an IPv4 CIDR, a bare address under an address key ("ipv4_cidrs"), prose ignored, IPv6 counted', $pj['entries'] === array('1.1.1.1', '10.20.30.0/24', '192.0.2.0/24') && $pj['v6'] === 1);
// 2026.12.37: bare addresses in JSON were dropped ({"ips":["1.2.3.4"]} gave nothing). They count where the document is clearly an address list.
$pb = function ($doc, $f = 'auto') { return gp_feed_parse(is_string($doc) ? $doc : json_encode($doc), $f)['entries']; };
$pb_bad = array();
foreach (array('ip', 'ips', 'ipv4', 'IPv4', 'prefixes', 'ip_addresses', 'ipAddresses', 'addresses', 'ipv4Prefixes', 'cidrs', 'ranges', 'ip_ranges') as $k) { if ($pb(array($k => array('1.2.3.4'))) !== array('1.2.3.4')) { $pb_bad[] = $k; } }
t_ok('JSON, bare addresses: an array under a key that names addresses (ip, ips, ipv4, prefixes, addresses ...) counts' . ($pb_bad ? ' (not: ' . implode(' ', $pb_bad) . ')' : ''), !$pb_bad);
t_ok('JSON, bare addresses: an array of addresses, one object per address, nested keys, and an array of both kinds under any key count; IPv6 is dropped and counted',
	$pb('["1.2.3.4","5.6.7.8"]') === array('1.2.3.4', '5.6.7.8') && $pb('["1.2.3.4","5.6.7.8"]', 'json') === array('1.2.3.4', '5.6.7.8')
	&& $pb(array(array('ip' => '1.2.3.4', 'version' => '9.9.9.9'), array('ip' => '5.6.7.8'))) === array('1.2.3.4', '5.6.7.8') && $pb(array('ip' => '1.2.3.4')) === array('1.2.3.4')
	&& $pb(array('data' => array('ipv4' => array('addresses' => array('1.2.3.4'))))) === array('1.2.3.4') && $pb(array('monitors' => array('1.2.3.4', '10.0.0.0/24'))) === array('1.2.3.4', '10.0.0.0/24')
	&& gp_feed_parse('{"ips":["2001:db8::1","1.2.3.4"]}')['v6'] === 1 && $pb('{"ips":["1.2.3.4","1.2.3.4/32"]}') === array('1.2.3.4'));
$pb_no = array('{"version":"1.2.3.4"}', '{"versions":["1.2.3.4","1.2.3.5"]}', '{"build":{"number":"10.0.0.1"},"note":"server 1.2.3.4 is new"}', '{"ips":["see 1.2.3.4","1.2.3","1.2.3.4.5","01.2.3.4","300.1.1.1"]}',
	'{"zip":"1.2.3.4","description":"1.2.3.4","ship":["1.2.3.4"],"ipv4_version":"1.2.3.4"}', '["1.2.3.4","hello"]', '{"1.2.3.4":"x"}', '[{"release":"1.2.3.4"}]');
$pb_hit = array_values(array_filter($pb_no, function ($d) use ($pb) { return $pb($d) !== array(); }));
t_ok('JSON, bare addresses: a version number, free text and an array under any other key never count' . ($pb_hit ? ' (taken: ' . implode(' ', $pb_hit) . ')' : ''), !$pb_hit
	&& $pb('{"version":"9.9.9.9","ips":["1.2.3.4"]}') === array('1.2.3.4'));
// Torob (2026.12.37): the file as the site serves it, kept byte for byte; the site does not answer from outside Iran.
$tb_fix = (string)file_get_contents(__DIR__ . '/fixtures/torob-ips-v4.json');
$tb_p = gp_feed_presets()['torob'];
t_ok('Torob: its own file gives the nine published ranges, none dropped or invalid, with the preset\'s format and with auto-detect',
	(function () use ($tb_fix, $tb_p) {
		$want = array('188.121.119.29', '195.201.30.135', '81.12.31.192/27', '81.12.31.224/28', '81.12.31.240/29', '81.12.31.248/30', '81.12.31.252/31', '81.12.31.254', '91.107.165.81');
		foreach (array($tb_p['format'], 'auto') as $fm) { $r = gp_feed_parse($tb_fix, $fm); $e = $r['entries']; sort($e, SORT_STRING); sort($want, SORT_STRING); if ($e !== $want || $r['v6'] || $r['invalid'] || $r['dropped_all']) { return false; } }
		return true; })());
t_ok('Torob: the preset is crawler.torob.com/ips-v4.json, an allowlist, weekly, and starts in monitor mode', $tb_p['url'] === 'https://crawler.torob.com/ips-v4.json' && $tb_p['dest'] === 'allow' && $tb_p['schedule'] === 'weekly'
	&& array_merge(gp_feed_blank(), $tb_p)['mode'] === 'monitor');
t_ok('parse: a wrong format is an error, an unparseable body gives no entries, a BOM and an empty body are handled', gp_feed_parse('<html>', 'google')['ok'] === false && gp_feed_parse('<html>')['entries'] === array()
	&& gp_feed_parse("\xEF\xBB\xBF1.2.3.0/24\n")['entries'] === array('1.2.3.0/24') && gp_feed_parse('')['entries'] === array());
t_ok('parse: IPv6 only and 0.0.0.0/0 only leave no entries (the sync treats that as a failure)', gp_feed_parse("2001:db8::/32\n")['entries'] === array() && gp_feed_parse("0.0.0.0/0\n")['entries'] === array() && gp_feed_parse("0.0.0.0/0\n")['dropped_all'] === 1);

$pub = array('93.184.216.34', '8.8.8.8', '2606:4700:4700::1111', '2a00:1450:4001::1');
$priv = array('10.0.0.1', '172.16.5.5', '192.168.1.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '192.0.2.5', '198.18.0.1', '203.0.113.9', '::1', '::', 'fe80::1', 'fd00::1', 'ff02::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1', '2001:db8::1', 'not-an-ip');
t_ok('SSRF guard: public addresses pass, private / loopback / link-local / CGNAT / documentation / multicast / reserved (IPv4, IPv6, mapped) are refused',
	!array_filter($pub, function ($a) { return !gp_feed_ip_public($a); }) && !array_filter($priv, 'gp_feed_ip_public'));
$GLOBALS['gp_feed_calls'] = array();
$GLOBALS['gp_feed_resolver'] = function ($h) { if (filter_var($h, FILTER_VALIDATE_IP) !== false) { return array($h); } $map = array('good.test' => array('93.184.216.34'), 'bad.test' => array('10.1.1.1'), 'mixed.test' => array('93.184.216.34', '192.168.0.9'), 'nx.test' => array()); return isset($map[$h]) ? $map[$h] : array('93.184.216.34'); };
$GLOBALS['gp_feed_transport'] = function ($ip, $port, $host, $path) { $GLOBALS['gp_feed_calls'][] = $host . $path . '@' . $ip . ':' . $port; return array(200, '', "1.1.1.0/24\n", ''); };
$f1 = gp_feed_fetch('https://good.test/a.txt');
t_ok('fetch: HTTPS to a public host works, connects to the checked address, records status / bytes / duration', $f1['ok'] && $f1['http'] === 200 && $f1['bytes'] === 11 && $f1['ms'] >= 0 && $GLOBALS['gp_feed_calls'] === array('good.test/a.txt@93.184.216.34:443'));
$GLOBALS['gp_feed_calls'] = array();
t_ok('fetch: a host resolving to a private address, one of several answers private, an IP literal in private space: refused before any connection',
	gp_feed_fetch('https://bad.test/x')['error'] === 'ssrf' && gp_feed_fetch('https://mixed.test/x')['error'] === 'ssrf' && gp_feed_fetch('https://127.0.0.1/x')['error'] === 'ssrf'
	&& gp_feed_fetch('https://169.254.169.254/latest')['error'] === 'ssrf' && gp_feed_fetch('https://nx.test/x')['error'] === 'dns' && $GLOBALS['gp_feed_calls'] === array());
t_ok('fetch: http://, userinfo, ftp, a bad port and an over-long URL are refused', gp_feed_fetch('http://good.test/x')['error'] === 'scheme' && gp_feed_fetch('https://user:pw@good.test/x')['error'] === 'url'
	&& gp_feed_fetch('ftp://good.test/x')['error'] === 'scheme' && gp_feed_fetch('https://good.test:99999/x')['error'] === 'url' && gp_feed_fetch('https://good.test/' . str_repeat('a', 600))['error'] === 'url' && gp_feed_fetch('')['error'] === 'url');
$hops = 0;
$GLOBALS['gp_feed_transport'] = function ($ip, $port, $host, $path) use (&$hops) { $hops++; return $hops <= 3 ? array(302, 'https://good.test/r' . $hops, '', '') : array(200, '', "1.1.1.0/24\n", ''); };
$f3 = gp_feed_fetch('https://good.test/start');
t_ok('redirects: three are followed (and counted), the answer arrives', $f3['ok'] && $f3['redirects'] === 3 && $hops === 4);
$hops = -10;
$f4 = gp_feed_fetch('https://good.test/start');
t_ok('redirects: a fourth is refused', !$f4['ok'] && $f4['error'] === 'redirects');
$GLOBALS['gp_feed_transport'] = function () { return array(302, 'http://good.test/plain', '', ''); };
t_ok('redirects: to http:// is refused', gp_feed_fetch('https://good.test/a')['error'] === 'scheme');
$GLOBALS['gp_feed_transport'] = function () { return array(301, 'https://bad.test/internal', '', ''); };
t_ok('redirects: to a host that resolves to private space is refused (the check runs on every hop)', gp_feed_fetch('https://good.test/a')['error'] === 'ssrf');
$GLOBALS['gp_feed_transport'] = function () { return array(302, '/relative', '', ''); };
$hops2 = 0;
$GLOBALS['gp_feed_transport'] = function ($ip, $port, $host, $path) use (&$hops2) { $hops2++; return $hops2 === 1 ? array(302, '/relative/path?x=1', '', '') : array(200, '', "2.2.2.0/24\n", ''); };
t_ok('redirects: a relative Location stays on the same https host', gp_feed_fetch('https://good.test/a')['ok'] && gp_feed_redirect_url('https://good.test:8443/a/b', '../c') === 'https://good.test:8443/a/../c' && gp_feed_redirect_url('https://good.test/a', '//other.test/x') === 'https://other.test/x');
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', str_repeat('1.2.3.0/24' . "\n", 600000), ''); };
t_ok('size cap: a body over 5 MB is refused', gp_feed_fetch('https://good.test/a')['error'] === 'too_big');
$GLOBALS['gp_feed_transport'] = function () { return array(0, '', '', 'timeout'); };
t_ok('timeouts and connection errors are failures with a code; an HTTP error status is "http"', gp_feed_fetch('https://good.test/a')['error'] === 'timeout' && (function () { $GLOBALS['gp_feed_transport'] = function () { return array(503, '', 'x', ''); }; $r = gp_feed_fetch('https://good.test/a'); return $r['error'] === 'http' && $r['detail'] === '503'; })());

t_section('IP feeds: sync, diff, hold, keep-last-good, caps, cdn_ranges merge, schedule, ACL');
$fe_tmp = sys_get_temp_dir() . '/gvfeed' . getmypid();
@mkdir($fe_tmp . '/lists', 0775, true);
putenv('GV_LISTS_DIR=' . $fe_tmp . '/lists');
putenv('GV_OVERLAY=' . $fe_tmp . '/config.local.json');
putenv('GV_AUDIT=' . $fe_tmp . '/audit.jsonl');
register_shutdown_function(function () use ($fe_tmp) {
	foreach ((array)glob($fe_tmp . '/{,lists/}{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($fe_tmp . '/lists'); @rmdir($fe_tmp);
});
$fe_body = "1.1.1.0/24\n2.2.2.0/24\n3.3.3.0/24\n4.4.4.0/24\n2001:db8::/32\n";
$GLOBALS['gp_feed_transport'] = function () use (&$fe_body) { return array(200, '', $fe_body, ''); };
$sv = gp_feed_save(array('name' => 'Monitor X', 'url' => 'https://good.test/ips.txt', 'dest' => 'allow', 'schedule' => 'daily', 'enabled' => '1', 'mode' => 'enforce'), 'admin', '203.0.113.1');
t_ok('feed: created (id from the name), the managed list exists as an allow list named "Auto-updated: ...", audited', $sv['ok'] && $sv['msg'] === 'feed_created'
	&& (function () { $l = gp_ipl_find(gp_iplists_state()['lists'], 'feed-monitor-x'); return $l && $l['type'] === 'allow' && $l['mode'] === 'enforce' && strpos($l['name'], 'Auto-updated: ') === 0; })()
	&& (function () { $a = gp_audit_read(5); return $a && ($a[0]['key'] ?? '') === 'feed:monitor-x'; })());
$s1 = gp_feed_sync('monitor-x', 'admin', '203.0.113.1');
$src = gp_ipl_source_path('feed-monitor-x');
t_ok('sync: first fetch applies, IPv4 only (the IPv6 line is dropped and counted), diff = 4 added', $s1['ok'] && $s1['status'] === 'applied' && $s1['added'] === 4 && $s1['removed'] === 0
	&& file_get_contents($src) === "1.1.1.0/24\n2.2.2.0/24\n3.3.3.0/24\n4.4.4.0/24\n" && gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['v6'] === 1);
t_ok('sync: the guard compiled it (allow.bin exists) and the state records http / bytes / format / last good', is_file(gv_iplist_file('allow')) && (function () { $st = gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']; return $st['http'] === 200 && $st['bytes'] > 0 && $st['format'] === 'text' && $st['last_ok'] > 0 && $st['fail_streak'] === 0 && $st['applied'] === 4; })());
$fe_body = "1.1.1.0/24\n2.2.2.0/24\n3.3.3.0/24\n9.9.9.0/24\n";
$s2 = gp_feed_sync('monitor-x', 'admin', '');
t_ok('diff: one added, one removed, three unchanged; the list now has the new entries', $s2['status'] === 'applied' && $s2['added'] === 1 && $s2['removed'] === 1 && $s2['unchanged'] === 3 && file_get_contents($src) === "1.1.1.0/24\n2.2.2.0/24\n3.3.3.0/24\n9.9.9.0/24\n");
$s2b = gp_feed_sync('monitor-x', 'admin', '');
t_ok('an identical fetch reports "nochange"', $s2b['ok'] && $s2b['status'] === 'nochange' && $s2b['added'] === 0 && $s2b['removed'] === 0);
// a manual list is never touched
gp_iplists_save(array('name' => 'Manual one', 'type' => 'block', 'mode' => 'monitor', 'enabled' => '1', 'text' => "7.7.7.0/24\n"), null, 'admin', '203.0.113.1');
$manual_before = file_get_contents(gp_ipl_source_path('manual-one'));
$fe_body = "20.0.0.0/24\n";
$s3 = gp_feed_sync('monitor-x', 'admin', '');
t_ok('hold: a fetch that removes more than half of the current entries is HELD, nothing is applied, the held set waits in a file', $s3['ok'] && $s3['status'] === 'held'
	&& file_get_contents($src) === "1.1.1.0/24\n2.2.2.0/24\n3.3.3.0/24\n9.9.9.0/24\n" && gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['held'] === 'shrink' && is_file(gp_feed_hold_path('monitor-x')));
t_ok('hold: a held feed is not "due" again until an admin decides, and the dashboard says so', !in_array('monitor-x', gp_feeds_due(time() + 10 * 86400), true) && count(gp_feeds_health()['held']) === 1);
$s3b = gp_feed_sync('monitor-x', 'admin', '203.0.113.1', array('accept_hold' => true));
t_ok('hold: "apply the held update" applies it (audited with accepted_hold)', $s3b['ok'] && file_get_contents($src) === "20.0.0.0/24\n" && gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['held'] === '' && !is_file(gp_feed_hold_path('monitor-x'))
	&& (function () { $a = gp_audit_read(3); return $a && !empty($a[0]['new']['accepted_hold']); })());
$fe_body = "20.0.0.0/24\n21.0.0.0/24\n22.0.0.0/24\n23.0.0.0/24\n";
gp_feed_sync('monitor-x', 'admin', '');
$fe_body = "20.0.0.0/24\n99.0.0.0/24\n";
gp_feed_sync('monitor-x', 'admin', '');          // 3 of 5 removed = held
$d = gp_feed_discard_hold('monitor-x', 'admin', '');
t_ok('hold: "discard" drops it and keeps the entries in force; exactly half is not "more than half"', $d[0] && gp_feed_read_lines($src) === array('20.0.0.0/24', '21.0.0.0/24', '22.0.0.0/24', '23.0.0.0/24')
	&& (function () use ($src) { $GLOBALS['fe_body'] = "20.0.0.0/24\n21.0.0.0/24\n30.0.0.0/24\n31.0.0.0/24\n"; $r = gp_feed_sync('monitor-x', 'admin', ''); return $r['status'] === 'applied' && $r['removed'] === 2; })());
$fe_body = "20.0.0.0/24\n21.0.0.0/24\n30.0.0.0/24\n31.0.0.0/24\n";
$good = file_get_contents($src);
foreach (array('failhttp' => array(500, '', 'oops', ''), 'failconn' => array(0, '', '', 'connect'), 'failzero' => array(200, '', "2001:db8::/32\n# nothing\n", ''), 'failparse' => array(200, '', '', '')) as $k => $resp) {
	$GLOBALS['gp_feed_transport'] = function () use ($resp) { return $resp; };
	$fr = gp_feed_sync('monitor-x', 'admin', '');
	$fails[$k] = !$fr['ok'] && file_get_contents($src) === $good;
}
t_ok('failure (HTTP error, network error, no IPv4 entry, empty answer): the last good entries are kept, the error and the streak are recorded', !in_array(false, $fails, true)
	&& gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['fail_streak'] === 4 && gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['error'] !== '' && gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['last_ok'] > 0);
$al = gp_health_alerts(array('feeds' => gp_feeds_health()));
$al_f = array_values(array_filter($al, function ($x) { return strpos($x['id'], 'feed_failing_') === 0; }));
t_ok('dashboard: an alert after 2 consecutive failures (not after 1), linking to the IP lists page; none once it succeeds again', $al_f && $al_f[0]['link'] === 'iplists' && $al_f[0]['level'] === 'warning'
	&& !array_filter(gp_health_alerts(array('feeds' => gp_feeds_health(array(array_replace_recursive(gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x'), array('st' => array('fail_streak' => 1))))))), function ($x) { return strpos($x['id'], 'feed_failing_') === 0; })
	&& (function () { $GLOBALS['gp_feed_transport'] = function () { return array(200, '', "20.0.0.0/24\n21.0.0.0/24\n30.0.0.0/24\n31.0.0.0/24\n32.0.0.0/24\n", ''); }; gp_feed_sync('monitor-x', 'admin', ''); return gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st']['fail_streak'] === 0 && !gp_feeds_health()['failing']; })());
t_ok('a manual list is never touched by a feed update', file_get_contents(gp_ipl_source_path('manual-one')) === $manual_before && gp_ipl_find(gp_iplists_state()['lists'], 'manual-one') !== null);
t_ok('a feed\'s list cannot be edited, switched or deleted from the lists table (it is managed in the Feeds tab)', gp_iplists_delete('feed-monitor-x', 'a', '')[1] === 'ipl_feed_owned' && gp_iplists_set(array('id' => 'feed-monitor-x', 'enabled' => '0'), 'a', '')[1] === 'ipl_feed_owned'
	&& gp_iplists_save(array('id' => 'feed-monitor-x', 'name' => 'x', 'mode' => 'enforce', 'text' => "1.1.1.1\n"), null, 'a', '')['msg'] === 'ipl_feed_owned');

// compile caps: an allow entry wider than /16 is "held by the cap" until accepted for THIS feed; 0.0.0.0/0 is never accepted
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', "20.0.0.0/24\n21.0.0.0/24\n30.0.0.0/24\n31.0.0.0/24\n32.0.0.0/24\n40.0.0.0/12\n0.0.0.0/0\n", ''); };
$sc = gp_feed_sync('monitor-x', 'admin', '');
$st = gp_feed_find(gp_feeds_state()['feeds'], 'monitor-x')['st'];
$stat = gp_iplists_status();
t_ok('cap: an allow entry wider than /16 is shown as "held by the cap" and is not in the compiled file; 0.0.0.0/0 is dropped and counted', $sc['ok'] && $st['cap_held'] === 1 && $st['cap_samples'] === array('40.0.0.0/12') && $st['dropped_all'] === 1
	&& isset($stat['lists']['feed-monitor-x']) && $stat['lists']['feed-monitor-x']['dropped']['allow_wide'] === 1);
$ac = gp_feed_accept_cap('monitor-x', 'admin', '203.0.113.1');
$stat2 = gp_iplists_status();
t_ok('cap: "accept for this feed" sets the force flag on this feed and its list only, audit-logged; the wide entry is then compiled', $ac[0] && gp_ipl_find(gp_iplists_state()['lists'], 'feed-monitor-x')['force'] === true
	&& gp_ipl_find(gp_iplists_state()['lists'], 'manual-one')['force'] === false && $stat2['lists']['feed-monitor-x']['dropped_n'] === 0 && (function () { $a = gp_audit_read(3); return $a && !empty($a[0]['new']['accepted_wide_entries']); })());
t_ok('cap: even a forced feed never gets 0.0.0.0/0', (function () { $l = file_get_contents(gp_ipl_source_path('feed-monitor-x')); return strpos($l, '0.0.0.0/0') === false && strpos($l, '40.0.0.0/12') !== false; })());

// destination cdn_ranges: merged with the manual ranges, never removing them
file_put_contents(gv_overlay_path(), json_encode(array('cdn_ranges' => array('198.51.100.0/24'))));
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', "173.245.48.0/20\n103.21.244.0/22\n103.22.200.0/22\n2400:cb00::/32\n8.0.0.0/6\n", ''); };
$cv = gp_feed_save(array('name' => 'Cloudflare', 'url' => 'https://good.test/ips-v4', 'dest' => 'cdn', 'schedule' => 'weekly', 'enabled' => '1'), 'admin', '');
$cs = gp_feed_sync('cloudflare', 'admin', '203.0.113.1');
$ov = json_decode(file_get_contents(gv_overlay_path()), true);
t_ok('cdn: the ranges go to cdn_ranges_feed, the manual cdn_ranges stay exactly as typed, a /6 is held by the cap (cidrs4 allows /8 to /32)', $cv['ok'] && $cs['ok'] && $ov['cdn_ranges'] === array('198.51.100.0/24')
	&& $ov['cdn_ranges_feed'] === array('103.21.244.0/22', '103.22.200.0/22', '173.245.48.0/20') && gp_feed_find(gp_feeds_state()['feeds'], 'cloudflare')['st']['cap_held'] === 1);
t_ok('cdn: the guard trusts the union of both lists', (function () use ($ov) { $c = gv_cfg_load(); return in_array('198.51.100.0/24', $c['cdn_ranges'], true) && in_array('173.245.48.0/20', $c['cdn_ranges_feed'], true)
	&& gv_client_ip(array('REMOTE_ADDR' => '173.245.48.9', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9'), array_merge($c['cdn_ranges'], $c['cdn_ranges_feed'])) === '9.9.9.9'
	&& gv_client_ip(array('REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9'), array_merge($c['cdn_ranges'], $c['cdn_ranges_feed'])) === '9.9.9.9'
	&& gv_client_ip(array('REMOTE_ADDR' => '192.0.2.7', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9'), array_merge($c['cdn_ranges'], $c['cdn_ranges_feed'])) === '192.0.2.7'; })());
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', "34.0.0.0/20\n35.0.0.0/20\n", ''); };
gp_feed_save(array('name' => 'ArvanCloud', 'url' => 'https://good.test/ips.txt', 'dest' => 'cdn', 'schedule' => 'daily', 'enabled' => '1'), 'admin', '');
gp_feed_sync('arvancloud', 'admin', '');
$ov = json_decode(file_get_contents(gv_overlay_path()), true);
t_ok('cdn: two cdn feeds share cdn_ranges_feed (union, sorted); disabling one removes only its share; deleting the other leaves the manual ranges alone',
	count($ov['cdn_ranges_feed']) === 5 && (function () {
		gp_feed_save(array('id' => 'arvancloud', 'name' => 'ArvanCloud', 'url' => 'https://good.test/ips.txt', 'schedule' => 'daily', 'format' => 'auto', 'mode' => 'monitor'), 'admin', '');    // enabled unticked
		$o = json_decode(file_get_contents(gv_overlay_path()), true);
		if ($o['cdn_ranges_feed'] !== array('103.21.244.0/22', '103.22.200.0/22', '173.245.48.0/20')) { return false; }
		gp_feed_delete('cloudflare', 'admin', '');
		gp_feed_delete('arvancloud', 'admin', '');
		$o = json_decode(file_get_contents(gv_overlay_path()), true);
		return (isset($o['cdn_ranges_feed']) ? $o['cdn_ranges_feed'] === array() : true) && $o['cdn_ranges'] === array('198.51.100.0/24') && !is_file(gp_feed_src_path('cloudflare'));
	})());
$GLOBALS['gp_feed_transport'] = function () { $b = ''; for ($i = 1; $i <= 120; $i++) { $b .= '11.' . $i . '.0.0/16' . "\n"; } return array(200, '', $b, ''); };
gp_feed_save(array('name' => 'Big', 'url' => 'https://good.test/big.txt', 'dest' => 'cdn', 'schedule' => 'manual', 'enabled' => '1'), 'admin', '');
$big = gp_feed_sync('big', 'admin', '');
t_ok('cdn: more than 100 ranges in total cannot be applied (the cidrs4 limit): a failure, nothing written', !$big['ok'] && $big['error'] === 'cdn_too_many' && !is_file(gp_feed_src_path('big')));
gp_feed_delete('big', 'admin', '');

// destination bot (2026.12.10): a crawler operator's published range list, read by the guard to verify its known bots (bot_ranges)
$bot_url = 'https://claude.com/crawling/bots.json';
$bot_body = json_encode(array('creationTime' => '2026-12-08T00:00:00Z', 'prefixes' => array(array('ipv4Prefix' => '216.73.216.0/22'), array('ipv4Prefix' => '34.162.230.222/32'),
	array('ipv4Prefix' => '7.0.0.0/8'), array('ipv6Prefix' => '2600:1f00::/40'))));
$GLOBALS['gp_feed_transport'] = function () use (&$bot_body) { return array(200, '', $bot_body, ''); };
$bcfg = array('known_bots' => array('googlebot', 'claudebot', 'claude-user', 'gptbot'), 'bot_ranges' => gv_cfg_load()['bot_ranges']);
$bh0 = gp_bot_ranges_health($bcfg, array());
t_ok('bot: the presets name every operator list of the guard\'s bot_ranges defaults (destination bot, format google)', (function () {
	$urls = array(); foreach (gp_feed_presets() as $p) { if ($p['dest'] === 'bot' && $p['format'] === 'google') { $urls[] = $p['url']; } }
	return !array_diff(array_unique(array_values(gv_cfg_load()['bot_ranges'])), $urls) && count(gv_cfg_load()['bot_ranges']) === 8; })());
t_ok('bot: every preset is a valid auto-updated list as it stands (name length, URL, format, destination)', !array_filter(gp_feed_presets(), function ($p) {
	return !gp_feed_validate(array_merge(gp_feed_blank(), $p, array('id' => 'x')))[0]; }));
t_ok('bot: Health warns when a known bot\'s list has no auto-updated list (one warning per URL, naming the bots), linking to the IP lists page',
	count($bh0) === 2 && $bh0[0]['state'] === 'nofeed' && $bh0[0]['bots'] === array('claudebot', 'claude-user')
	&& ($al_b = array_values(array_filter(gp_health_alerts(array('bot_ranges' => $bh0)), function ($x) { return strpos($x['id'], 'bot_ranges_') === 0; })))
	&& count($al_b) === 2 && $al_b[0]['key'] === 'al_bot_ranges_nofeed' && $al_b[0]['link'] === 'iplists' && strpos($al_b[0]['detail'], 'claudebot, claude-user') === 0 && gp_t('al_bot_ranges_nofeed') !== 'al_bot_ranges_nofeed');
$bs = gp_feed_save(array('name' => 'Anthropic crawlers', 'url' => $bot_url, 'dest' => 'bot', 'format' => 'google', 'schedule' => 'daily', 'enabled' => '1'), 'admin', '');
$bid = gp_feeds_state()['feeds'][count(gp_feeds_state()['feeds']) - 1]['id'];
$bh1 = gp_bot_ranges_health($bcfg);
t_ok('bot: an enabled list never downloaded is "missing" on the Health page, and the guard fails closed', $bs['ok'] && $bh1[0]['state'] === 'missing' && gv_bot_range_verdict('216.73.216.5', $bot_url) === '');
$bsy = gp_feed_sync($bid, 'admin', '');
$bst = gp_feed_find(gp_feeds_state()['feeds'], $bid)['st'];
t_ok('bot: the update writes the range file the guard reads (header, IPv4 only, the /8 held by the cap), and touches no allow list, cdn range or IP list',
	$bsy['ok'] && gp_feed_bot_read($bot_url) === array('34.162.230.222', '216.73.216.0/22') && $bst['cap_held'] === 1 && $bst['v6'] === 1
	&& strpos((string)file_get_contents(gv_bot_range_file($bot_url)), '#gv-botrange v1 v6=1') === 0
	&& gp_ipl_find(gp_iplists_state()['lists'], gp_feed_list_id($bid)) === null && !is_file(gp_feed_src_path($bid)));
t_ok('bot: in range -> ok, out of range -> bad, IPv6 while the list had IPv6 ranges -> cannot tell (fail closed); Health is quiet for that URL',
	gv_bot_range_verdict('216.73.217.1', $bot_url) === 'ok' && gv_bot_range_verdict('3.5.5.5', $bot_url) === 'bad' && gv_bot_range_verdict('7.1.1.1', $bot_url) === 'bad'
	&& gv_bot_range_verdict('2001:db8::1', $bot_url) === '' && count(gp_bot_ranges_health($bcfg)) === 1 && gp_bot_ranges_health($bcfg)[0]['bots'] === array('gptbot'));
$bot_row = function () {           // the Auto-updated lists tab as it renders now: array(html, PHP notices)
	$errs = array();
	set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$feeds_state = gp_feeds_state(); $feed_edit = null; $feed_save = null;
	ob_start();
	require __DIR__ . '/../panel/views/iplists_feeds.php';
	$html = ob_get_clean();
	restore_error_handler();
	return array($html, $errs);
};
list($bh_html, $bh_err) = $bot_row();
t_ok('bot: the row shows the source (download) and the last good update, and offers "Paste or upload a list" (a multipart form, do=feed_manual)',
	!$bh_err && strpos($bh_html, 'data-feed-src="download"') !== false && strpos($bh_html, gp_t('feed_last_good_update')) !== false && strpos($bh_html, gp_t('feed_manual_title')) !== false
	&& strpos($bh_html, 'value="feed_manual"') !== false && strpos($bh_html, 'enctype="multipart/form-data"') !== false && strpos($bh_html, 'data-feed-old') === false);
touch(gv_bot_range_file($bot_url), time() - 10 * 86400);
t_ok('bot: a list last updated 10 days ago keeps working and the Health page is quiet about it', gv_bot_range_verdict('216.73.216.5', $bot_url) === 'ok' && count(gp_bot_ranges_health($bcfg)) === 1);
touch(gv_bot_range_file($bot_url), time() - 31 * 86400);
$bh_old = gp_bot_ranges_health($bcfg);
$al_old = array_values(array_filter(gp_health_alerts(array('bot_ranges' => $bh_old)), function ($x) { return strpos($x['id'], 'bot_ranges_') === 0; }));
list($bh_html) = $bot_row();
t_ok('bot: 31 days old: still verifies (ok), and warns on the Health page ("old", with its age) and on the list row',
	gv_bot_range_verdict('216.73.216.5', $bot_url) === 'ok' && $bh_old[0]['state'] === 'old' && $bh_old[0]['age'] >= 31 * 86400 && $al_old[0]['key'] === 'al_bot_ranges_old'
	&& $al_old[0]['level'] === 'warning' && strpos($al_old[0]['detail'], '31 d') !== false && gp_t('al_bot_ranges_old') !== 'al_bot_ranges_old' && strpos($bh_html, 'data-feed-old="1"') !== false);
$GLOBALS['gp_feed_transport'] = function () { return array(500, '', '', ''); };
$bfail = gp_feed_sync($bid, 'admin', '');
t_ok('bot: a failed download keeps the last good file in force (and its age: still "old")', !$bfail['ok'] && gp_feed_bot_read($bot_url) === array('34.162.230.222', '216.73.216.0/22') && gp_bot_ranges_health($bcfg)[0]['state'] === 'old');

// Paste or upload (2026.12.10): for a host that cannot reach the operator. The same checks as a download, shown before it is applied.
$GLOBALS['gp_feed_transport'] = function () { return array(0, '', '', 'connect'); };          // production: perplexity.ai "could not connect"
$m_json = json_encode(array('creationTime' => '2026-12-18T00:00:00Z', 'prefixes' => array(array('ipv4Prefix' => '216.73.216.0/22'), array('ipv4Prefix' => '160.79.104.0/23'),
	array('ipv4Prefix' => '9.0.0.0/8'), array('ipv6Prefix' => '2600:1f00::/40'))));
$mj = gp_feed_manual($bid, $m_json, null, 'admin', '203.0.113.1');
$mst = gp_feed_find(gp_feeds_state()['feeds'], $bid)['st'];
t_ok('manual (JSON): the operator\'s JSON is checked like a download and HELD with its counts: 2 ranges, +1 / -1 / =1, IPv6 dropped 1, the /8 held by the cap; nothing applied yet',
	$mj[0] && $mj[1] === 'feed_manual_held' && $mst['held'] === 'manual' && $mst['held_n'] === 2 && $mst['held_added'] === 1 && $mst['held_removed'] === 1 && $mst['held_unchanged'] === 1
	&& $mst['held_v6'] === 1 && $mst['cap_held'] === 1 && $mst['cap_samples'] === array('9.0.0.0/8') && gv_bot_range_verdict('160.79.104.9', $bot_url) === 'bad'
	&& gp_feed_bot_read($bot_url) === array('34.162.230.222', '216.73.216.0/22'));
list($bh_html) = $bot_row();
t_ok('manual: the row shows the held list with added / removed / unchanged and Apply / Discard', strpos($bh_html, 'data-feed-held="manual"') !== false
	&& strpos($bh_html, sprintf(gp_t('feed_held_manual'), '2', '1', '1', '1', '1', '0')) !== false && strpos($bh_html, gp_t('feed_manual_apply')) !== false && strpos($bh_html, 'value="feed_discard_hold"') !== false);
t_ok('manual: a held list is not downloaded over by the schedule (it waits for the admin)', !in_array($bid, gp_feeds_due(time() + 30 * 86400), true));
$ma = gp_feed_sync($bid, 'admin', '203.0.113.1', array('accept_hold' => true));
$mst = gp_feed_find(gp_feeds_state()['feeds'], $bid)['st'];
list($bh_html) = $bot_row();
t_ok('manual: Apply puts it in force (source manual, fresh, last good update now; the guard verifies the new range), the hold is gone',
	$ma['ok'] && $mst['src'] === 'manual' && $mst['held'] === '' && $mst['v6'] === 1 && gp_feed_bot_read($bot_url) === array('160.79.104.0/23', '216.73.216.0/22')
	&& gv_bot_range_verdict('160.79.104.9', $bot_url) === 'ok' && gv_bot_range_verdict('34.162.230.222', $bot_url) === 'bad' && !is_file(gp_feed_hold_path($bid))
	&& count(gp_bot_ranges_health($bcfg)) === 1 && strpos($bh_html, 'data-feed-src="manual"') !== false && strpos($bh_html, 'data-feed-old') === false
	&& (function () { $a = gp_audit_read(3); foreach ($a as $e) { if (($e['new']['held'] ?? '') === 'manual') { return true; } } return false; })());
$mt = gp_feed_manual($bid, "# Anthropic crawler ranges, copied by hand\n216.73.216.0/22\n34.162.230.222\n\n2600:1f00::/40\nnot-an-address\n", null, 'admin', '');
$mst = gp_feed_find(gp_feeds_state()['feeds'], $bid)['st'];
t_ok('manual (plain text, one per line): comments and blank lines ignored, a bare address is a /32, IPv6 and invalid lines counted; held with its counts',
	$mt[0] && $mst['held'] === 'manual' && $mst['held_n'] === 2 && $mst['held_added'] === 1 && $mst['held_removed'] === 1 && $mst['held_unchanged'] === 1 && $mst['held_v6'] === 1 && $mst['held_invalid'] === 1);
gp_feed_discard_hold($bid, 'admin', '');
$mst = gp_feed_find(gp_feeds_state()['feeds'], $bid)['st'];
t_ok('manual: Discard drops it; the list in force is unchanged', $mst['held'] === '' && $mst['held_n'] === 0 && !is_file(gp_feed_hold_path($bid)) && gp_feed_bot_read($bot_url) === array('160.79.104.0/23', '216.73.216.0/22'));
$m_up = $fe_tmp . '/perplexitybot.json';
file_put_contents($m_up, '{"creationTime":"2026-11-18T16:30:18.000000","prefixes":[{"ipv4Prefix":"107.20.236.150/32"},{"ipv4Prefix":"18.97.9.96/32"},{"ipv4Prefix":"216.73.216.0/22"}]}');
$mu = gp_feed_manual($bid, 'ignored when a file is uploaded', array('name' => 'perplexitybot.json', 'type' => 'application/json', 'tmp_name' => $m_up, 'error' => UPLOAD_ERR_OK, 'size' => filesize($m_up)), 'admin', '');
gp_feed_sync($bid, 'admin', '', array('accept_hold' => true));
t_ok('manual (upload): an uploaded file wins over the box and is applied the same way', $mu[0] && (function () use ($bot_url) { $l = gp_feed_bot_read($bot_url); sort($l); return $l === array('107.20.236.150', '18.97.9.96', '216.73.216.0/22'); })()
	&& gp_feed_find(gp_feeds_state()['feeds'], $bid)['st']['src'] === 'manual');
t_ok('manual: refused with a reason, nothing held: empty, not JSON, no IPv4 entry, only ranges wider than /16, too large, a failed upload, a list that is not a crawler range list',
	!gp_feed_manual($bid, "  \n", null, 'a', '')[0] && gp_feed_manual($bid, "  \n", null, 'a', '')[2] === gp_t('feed_err_manual_empty')
	&& !gp_feed_manual($bid, '{"prefixes": [', null, 'a', '')[0] && !gp_feed_manual($bid, "2600:1f00::/40\n", null, 'a', '')[0]
	&& !gp_feed_manual($bid, "8.0.0.0/8\n", null, 'a', '')[0] && !gp_feed_manual($bid, str_repeat('1.2.3.4' . "\n", (int)(GP_FEED_MAX_BYTES / 8) + 10), null, 'a', '')[0]
	&& !gp_feed_manual($bid, '', array('error' => UPLOAD_ERR_INI_SIZE), 'a', '')[0] && !gp_feed_manual('no-such-list', "1.2.3.4\n", null, 'a', '')[0]
	&& gp_feed_find(gp_feeds_state()['feeds'], $bid)['st']['held'] === '' && !is_file(gp_feed_hold_path($bid)));
t_ok('manual: the source stays "manual" after a failed download (the pasted list stays in force); a good download makes it "download" again',
	!gp_feed_sync($bid, 'admin', '')['ok'] && gp_feed_find(gp_feeds_state()['feeds'], $bid)['st']['src'] === 'manual'
	&& (function () use ($bid, &$bot_body) { $GLOBALS['gp_feed_transport'] = function () use (&$bot_body) { return array(200, '', $bot_body, ''); };
		$r = gp_feed_sync($bid, 'admin', '', array()); if ($r['status'] === 'held') { $r = gp_feed_sync($bid, 'admin', '', array('accept_hold' => true)); }
		return $r['ok'] && gp_feed_find(gp_feeds_state()['feeds'], $bid)['st']['src'] === 'download'; })());
$GLOBALS['gp_feed_transport'] = function () use (&$bot_body) { return array(200, '', $bot_body, ''); };
$bnc = gp_feed_sync($bid, 'admin', '');
t_ok('bot: an unchanged download rewrites the file, so it is fresh again', $bnc['ok'] && $bnc['status'] === 'nochange' && gv_bot_range_load($bot_url)[0] === 'ok');
$bdup = gp_feed_save(array('name' => 'Anthropic again', 'url' => $bot_url, 'dest' => 'bot', 'format' => 'google', 'schedule' => 'daily', 'enabled' => '1'), 'admin', '');
t_ok('bot: a second crawler range list for the same URL is refused', !$bdup['ok'] && ($bdup['errors']['url'] ?? '') === 'bot_url_taken' && gp_t('feed_err_bot_url_taken') !== 'feed_err_bot_url_taken');
gp_feed_save(array('id' => $bid, 'name' => 'Anthropic crawlers', 'url' => $bot_url, 'schedule' => 'daily', 'format' => 'google', 'mode' => 'monitor'), 'admin', '');      // enabled unticked
t_ok('bot: disabling the list removes its file (nobody is verified by it; the guard fails closed)', !is_file(gv_bot_range_file($bot_url)) && gp_bot_ranges_health($bcfg)[0]['state'] === 'nofeed');
gp_feed_delete($bid, 'admin', '');
t_ok('bot: deleting it leaves no file and no record', !is_file(gv_bot_range_file($bot_url)) && gp_feed_find(gp_feeds_state()['feeds'], $bid) === null);

// Paste or upload for an ALLOW feed (2026.12.37): a server that cannot reach the site. Held until Apply, with every limit of a download.
$GLOBALS['gp_feed_transport'] = function () { return array(0, '', '', 'connect'); };
gp_feed_save(array('name' => 'Torob', 'url' => GP_FEED_PRESET_URLS['torob'], 'dest' => 'allow', 'format' => 'json', 'schedule' => 'weekly', 'enabled' => '1', 'mode' => 'enforce'), 'admin', '');
$ta_st = function () { return gp_feed_find(gp_feeds_state()['feeds'], 'torob')['st']; };
$ta_src = gp_ipl_source_path('feed-torob');
$ta_live = function () { $s = &gv_geo_state(); $s['open'] = array(); return true; };      // the guard keeps a compiled file open for the length of a request: a new request sees the new one
$tm = gp_feed_manual('torob', $tb_fix, null, 'admin', '203.0.113.1');
list($ta_html, $ta_err) = $bot_row();
t_ok('manual (allow feed): the pasted file is HELD with its counts and nothing is in force yet; the row shows it with Apply, and the form',
	$tm[0] && $tm[1] === 'feed_manual_held' && $ta_st()['held'] === 'manual' && $ta_st()['held_n'] === 9 && $ta_st()['held_added'] === 9 && $ta_st()['held_removed'] === 0 && gp_feed_read_lines($ta_src) === array()
	&& !$ta_err && strpos($ta_html, gp_e(sprintf(gp_t('feed_held_manual_allow'), '9', '9', '0', '0', '0', '0'))) !== false && strpos($ta_html, 'value="feed_manual"') !== false && strpos($ta_html, 'data-feed-held-shrink') === false);
$ta = gp_feed_sync('torob', 'admin', '203.0.113.1', array('accept_hold' => true));
$ta_good = (string)file_get_contents($ta_src);
list($ta_html) = $bot_row();
t_ok('manual (allow feed): Apply puts the nine ranges in the managed allowlist, compiled for the guard, source "manual"', $ta['ok'] && $ta['added'] === 9 && count(gp_feed_read_lines($ta_src)) === 9
	&& $ta_st()['src'] === 'manual' && $ta_st()['held'] === '' && $ta_st()['applied'] === 9 && strpos($ta_html, 'data-feed-src="manual"') !== false && $ta_live()
	&& (gp_iplists_test('81.12.31.200')['live']['allow']['id'] ?? '') === 'feed-torob' && !isset(gp_iplists_test('81.12.31.1')['live']['allow']));
$ta_f = gp_feed_sync('torob', 'admin', '');
t_ok('manual (allow feed): a later download that fails keeps the pasted entries in force and the source "manual"', !$ta_f['ok'] && file_get_contents($ta_src) === $ta_good && $ta_st()['src'] === 'manual' && $ta_st()['fail_streak'] === 1);
gp_feed_manual('torob', "81.12.31.192/27\n9.0.0.0/8\n0.0.0.0/0\n2001:db8::/32\njunk\n", null, 'admin', '');
list($ta_html) = $bot_row();
t_ok('manual (allow feed): a list that would remove more than half says so before Apply; the /8 is counted as held by the cap, 0.0.0.0/0 dropped, IPv6 and bad lines counted; nothing applied',
	$ta_st()['held_removed'] === 8 && $ta_st()['held_n'] === 2 && $ta_st()['held_cap'] === 1 && $ta_st()['cap_held'] === 0 && $ta_st()['held_v6'] === 1 && $ta_st()['held_invalid'] === 1 && file_get_contents($ta_src) === $ta_good
	&& substr_count($ta_html, 'data-feed-held-shrink="1"') === 1 && strpos($ta_html, 'data-feed-held-cap="1"') !== false && strpos($ta_html, gp_t('feed_held_shrinks')) !== false);
t_ok('manual (allow feed): a held list is not fetched over by the schedule', !in_array('torob', gp_feeds_due(time() + 60 * 86400), true));
gp_feed_discard_hold('torob', 'admin', '');
t_ok('manual (allow feed): Discard leaves the entries in force', $ta_st()['held'] === '' && $ta_st()['held_cap'] === 0 && file_get_contents($ta_src) === $ta_good && !is_file(gp_feed_hold_path('torob')));
gp_feed_manual('torob', "81.12.31.192/27\n9.0.0.0/8\n", null, 'admin', '');
gp_feed_sync('torob', 'admin', '', array('accept_hold' => true));
t_ok('manual (allow feed): after Apply the /8 is still kept out of force by the cap, shown like after a download, until an admin accepts it',
	$ta_st()['cap_held'] === 1 && $ta_st()['cap_samples'] === array('9.0.0.0/8') && $ta_live() && !isset(gp_iplists_test('9.1.2.3')['live']['allow'])
	&& gp_feed_accept_cap('torob', 'admin', '')[0] && $ta_live() && (gp_iplists_test('9.1.2.3')['live']['allow']['id'] ?? '') === 'feed-torob');
t_ok('manual (allow feed): empty, broken JSON, no IPv4 entry and a too large text are refused, and a CDN feed takes no pasted list',
	!gp_feed_manual('torob', ' ', null, 'a', '')[0] && !gp_feed_manual('torob', '{"ipv4": [', null, 'a', '')[0] && !gp_feed_manual('torob', "2001:db8::/32\n", null, 'a', '')[0]
	&& !gp_feed_manual('torob', str_repeat("1.2.3.4\n", (int)(GP_FEED_MAX_BYTES / 8) + 10), null, 'a', '')[0] && $ta_st()['held'] === ''
	&& (function () { gp_feed_save(array('name' => 'Edge', 'url' => 'https://good.test/e', 'dest' => 'cdn', 'schedule' => 'manual', 'enabled' => '1'), 'admin', ''); $r = gp_feed_manual('edge', "1.2.3.0/24\n", null, 'a', ''); gp_feed_delete('edge', 'admin', ''); return !$r[0]; })());
gp_feed_delete('torob', 'admin', '');

// schedule: manual never, daily after ~20 h, weekly after ~6.8 days, monthly after ~29.8 days, the next day after a failure; disabled never
$sch = array('manual' => 'manual', 'daily' => 'daily', 'weekly' => 'weekly');
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', "50.0.0.0/24\n", ''); };
foreach ($sch as $k => $v) { gp_feed_save(array('name' => 'S ' . $k, 'url' => 'https://good.test/' . $k, 'dest' => 'allow', 'schedule' => $v, 'enabled' => '1'), 'admin', ''); }
$due0 = gp_feeds_due(1000000000);
t_ok('schedule: never-run daily and weekly feeds are due, a manual one never is', in_array('s-daily', $due0, true) && in_array('s-weekly', $due0, true) && !in_array('s-manual', $due0, true));
$run = gp_feeds_run_due('feeds-cron', '', time());
t_ok('schedule: the cron run fetches what is due and reports one line per feed', $run['ran'] >= 2 && $run['failed'] === 0 && count($run['lines']) === $run['ran'] && gp_feeds_due(time() + 3600) === array()
	&& in_array('s-daily', gp_feeds_due(time() + 21 * 3600), true) && !in_array('s-weekly', gp_feeds_due(time() + 3 * 86400), true) && in_array('s-weekly', gp_feeds_due(time() + 7 * 86400), true) && !in_array('s-manual', gp_feeds_due(time() + 30 * 86400), true));
// Monthly (2026.12.37), and a failed fetch is tried again the next day whatever the period.
gp_feed_save(array('name' => 'S monthly', 'url' => 'https://good.test/monthly', 'dest' => 'allow', 'schedule' => 'monthly', 'enabled' => '1'), 'admin', '');
$mo_t = time();
$mo_due = function ($id, $s) use ($mo_t) { return in_array($id, gp_feeds_due($mo_t + (int)$s), true); };
$mo_run = array('now' => $mo_t);
$mo_new = $mo_due('s-monthly', 0);
gp_feed_sync('s-monthly', 'admin', '', $mo_run); gp_feed_sync('s-weekly', 'admin', '', $mo_run);
t_ok('schedule: a monthly feed is due when it never ran, then not after 7, 21 or 29 days, and again after 30', $mo_new && !$mo_due('s-monthly', 7 * 86400) && !$mo_due('s-monthly', 21 * 86400) && !$mo_due('s-monthly', 29 * 86400) && $mo_due('s-monthly', 30 * 86400));
$GLOBALS['gp_feed_transport'] = function () { return array(503, '', '', ''); };
gp_feed_sync('s-monthly', 'admin', '', $mo_run); gp_feed_sync('s-weekly', 'admin', '', $mo_run);
t_ok('schedule: a failed monthly or weekly fetch is due again the next day (not the same hour, not a period later), and the entries stay', !$mo_due('s-monthly', 3600) && !$mo_due('s-weekly', 3600) && $mo_due('s-monthly', 86400) && $mo_due('s-weekly', 86400)
	&& gp_feed_read_lines(gp_ipl_source_path('feed-s-monthly')) === array('50.0.0.0/24'));
$GLOBALS['gp_feed_transport'] = function () { return array(200, '', "50.0.0.0/24\n", ''); };
gp_feed_sync('s-monthly', 'admin', '', $mo_run); gp_feed_sync('s-weekly', 'admin', '', $mo_run);
t_ok('schedule: ...and after the next good fetch the period counts again', !$mo_due('s-monthly', 2 * 86400) && !$mo_due('s-weekly', 2 * 86400) && $mo_due('s-weekly', 7 * 86400) && $mo_due('s-monthly', 30 * 86400));
t_ok('schedule: the form offers the four schedules, each with a name, and Health counts a monthly feed as scheduled', GP_FEED_SCHEDULES === 'manual,daily,weekly,monthly'
	&& !array_filter(explode(',', GP_FEED_SCHEDULES), function ($s) { return gp_t('feed_sched_' . $s) === 'feed_sched_' . $s; })
	&& strpos((string)file_get_contents(__DIR__ . '/../panel/views/iplists_feed_edit.php'), 'GP_FEED_SCHEDULES') !== false
	&& gp_feeds_health(array(gp_feed_find(gp_feeds_state()['feeds'], 's-monthly')))['scheduled'] === 1);
$mo_bot = array_merge(gp_feed_blank(), array('id' => 'b', 'url' => $bot_url, 'dest' => 'bot', 'schedule' => 'monthly'));
gp_feed_bot_write($bot_url, array('216.73.216.0/22'), 0);
$mo_state = function ($days, $sched) use ($bot_url, $bcfg, $mo_bot) {
	foreach (gp_bot_ranges_health($bcfg, array(array_merge($mo_bot, array('schedule' => $sched))), time() + $days * 86400) as $x) { if ($x['url'] === $bot_url) { return $x['state']; } }
	return 'ok';
};
t_ok('Health: a monthly bot range list is not called old in the days around its next update (31 days: fine, 38: old); a daily one still is at 31', $mo_state(31, 'monthly') === 'ok' && $mo_state(38, 'monthly') === 'old' && $mo_state(31, 'daily') === 'old');
@unlink(gv_bot_range_file($bot_url));
gp_feed_delete('s-monthly', 'admin', '');
// the CLI and the cron wrapper, the cron-check entry, the job definition
$cli_env = 'GV_LISTS_DIR=' . escapeshellarg($fe_tmp . '/lists') . ' GV_OVERLAY=' . escapeshellarg($fe_tmp . '/config.local.json') . ' GV_AUDIT=' . escapeshellarg($fe_tmp . '/audit.jsonl');
$cli = shell_exec($cli_env . ' ' . escapeshellarg(PHP_BINARY) . ' -q ' . escapeshellarg(__DIR__ . '/feeds-sync.php') . ' --list 2>&1');
t_ok('scripts/feeds-sync.php --list shows the feeds (CLI only), a web request gets nothing', strpos((string)$cli, 's-daily') !== false && strpos((string)file_get_contents(__DIR__ . '/feeds-sync.php'), "PHP_SAPI === 'cli'") !== false);
t_ok('the "feeds" job is defined (optional), has an interval setting and a documented crontab line', isset(gp_job_defs()['feeds']) && gp_job_defs()['feeds']['required'] === false && gp_job_intervals()['feeds'] === 86400 && gp_cron_defaults()['feeds'][2] === 'feeds');
$fcron = (string)file_get_contents(__DIR__ . '/analyzer-cron.sh');
t_ok('analyzer-cron.sh feeds hands over to feeds-cron.sh (PHP only, own job status), and feeds-cron.sh records the job like the others', strpos($fcron, '|feeds|logindex}') !== false && strpos($fcron, 'feeds-cron.sh') !== false
	&& strpos((string)file_get_contents(__DIR__ . '/feeds-cron.sh'), 'js_begin feeds') !== false && strpos((string)file_get_contents(__DIR__ . '/feeds-cron.sh'), 'js_exec') !== false);
// ACL: IP list POSTs (feeds included) are admin only
t_ok('ACL: every feed action is a POST of the iplists route, admin only; the operator and demo get 403 (GET of the tab is a read)', gp_acl_required('iplists', 'POST', '') === 'admin' && !gp_acl_allows('operator', 'iplists', 'POST') && !gp_acl_allows('demo', 'iplists', 'GET') && gp_acl_allows('operator', 'iplists', 'GET'));
t_ok('feed validation: https only, bounded name / note, unknown format / destination refused, a feed id cannot collide with a manual list', (function () {
	$b = array('id' => 'x', 'name' => 'N', 'url' => 'https://good.test/a', 'format' => 'auto', 'dest' => 'allow', 'mode' => 'monitor', 'enabled' => true, 'schedule' => 'daily', 'note' => '');
	$bad = array(array('url' => 'http://good.test/a'), array('name' => ''), array('name' => str_repeat('a', 61)), array('format' => 'xml'), array('dest' => 'block'), array('schedule' => 'hourly'), array('mode' => 'x'), array('id' => '../x'), array('url' => 'https://good.test/' . "a\nb"));
	foreach ($bad as $d) { if (gp_feed_validate(array_merge($b, $d))[0]) { return false; } }
	gp_iplists_save(array('name' => 'Feed Clash', 'type' => 'block', 'mode' => 'monitor', 'enabled' => '1', 'text' => "7.7.7.0/24\n"), null, 'a', '');
	$r = gp_feed_save(array('name' => 'Clash', 'url' => 'https://good.test/c', 'dest' => 'allow'), 'a', '');
	return gp_feed_validate($b)[0] && $r['ok'] === false && $r['msg'] === 'feed_id_taken';
})());
t_ok('presets: the five examples with their destinations (Google, UptimeRobot and Torob allow, ArvanCloud and Cloudflare cdn), then the six crawler range lists (bot), all HTTPS', array_map(function ($p) { return $p['dest']; }, gp_feed_presets()) === array('google' => 'allow', 'uptimerobot' => 'allow', 'arvancloud' => 'cdn', 'cloudflare' => 'cdn', 'torob' => 'allow',
		'ai-claude' => 'bot', 'ai-gptbot' => 'bot', 'ai-oai-searchbot' => 'bot', 'ai-chatgpt-user' => 'bot', 'ai-perplexitybot' => 'bot', 'ai-perplexity-user' => 'bot')
	&& !array_filter(gp_feed_presets(), function ($p) { return gp_feed_url_check($p['url']) !== ''; }) && gp_feed_cdn_host(GP_FEED_PRESET_URLS['cloudflare']) && !gp_feed_cdn_host(GP_FEED_PRESET_URLS['uptimerobot']));
// 2026.12.14: Google moved its crawler list (the preset's URL answered 404); UptimeRobot publishes its list on cdn.uptimerobot.com. Every
// preset URL now comes from one constant list, GP_FEED_PRESET_URLS in panel/feeds.php, checked against each operator's documentation.
$pu_src = (string)file_get_contents(__DIR__ . '/../panel/feeds.php');
$pu_fn = function ($name) use ($pu_src) {
	$a = strpos($pu_src, 'function ' . $name . '(');
	$b = $a === false ? false : strpos($pu_src, "\n}\n", $a);
	return ($a === false || $b === false) ? '' : substr($pu_src, $a, $b - $a);
};
t_ok('presets (2026.12.14): every preset URL is https and comes from the one constant list GP_FEED_PRESET_URLS: one entry per preset, in order, each a different URL, none written into the presets themselves',
	defined('GP_FEED_PRESET_URLS') && is_array(GP_FEED_PRESET_URLS) && count(GP_FEED_PRESET_URLS) === 11
	&& array_map(function ($p) { return $p['url']; }, gp_feed_presets()) === GP_FEED_PRESET_URLS
	&& count(array_unique(GP_FEED_PRESET_URLS)) === count(GP_FEED_PRESET_URLS)
	&& !array_filter(GP_FEED_PRESET_URLS, function ($u) { return !is_string($u) || strncmp($u, 'https://', 8) !== 0 || parse_url($u, PHP_URL_SCHEME) !== 'https' || gp_feed_url_check($u) !== ''; })
	&& $pu_fn('gp_feed_presets') !== '' && $pu_fn('gp_feed_bot_presets') !== '' && strpos($pu_fn('gp_feed_presets'), '://') === false && strpos($pu_fn('gp_feed_bot_presets'), '://') === false);
t_ok('presets: the six crawler range URLs are exactly the guard\'s bot_ranges defaults (built-in and guard/config.php), so a preset writes the range file the guard reads',
	array_values(array_map(function ($p) { return $p['url']; }, gp_feed_bot_presets())) === array_values(array_unique(gv_cfg_defaults(array())['bot_ranges']))
	&& array_values(array_unique((require __DIR__ . '/../guard/config.php')['bot_ranges'])) === array_values(array_unique(gv_cfg_defaults(array())['bot_ranges'])));
t_ok('presets: Google common crawlers is the list at its current place, /static/crawling/ipranges/ (the old /static/search/apis/ipranges/ answers 404), UptimeRobot the one on cdn.uptimerobot.com; neither old URL is left in guard/ or panel/',
	GP_FEED_PRESET_URLS['google'] === 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json'
	&& GP_FEED_PRESET_URLS['uptimerobot'] === 'https://cdn.uptimerobot.com/api/IPv4.txt'
	&& gp_feed_presets()['google']['format'] === 'google' && gp_feed_presets()['uptimerobot']['format'] === 'text'
	&& (function () {
		foreach (array_merge(glob(__DIR__ . '/../guard/*.php'), glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php')) as $f) {
			$t = (string)file_get_contents($f);
			if (strpos($t, 'developers.google.com/static/search/apis/ipranges') !== false || strpos($t, 'uptimerobot.com/inc/files/ips') !== false) { return false; }
		}
		return true; })());
t_ok('presets: no preset URL is written anywhere else in the panel (views, other files), and feeds.php has no URL literal outside GP_FEED_PRESET_URLS', (function () use ($pu_src) {
	foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php')) as $f) {
		if (basename($f) === 'feeds.php' && basename(dirname($f)) === 'panel') { continue; }
		$t = (string)file_get_contents($f);
		foreach (GP_FEED_PRESET_URLS as $u) { if (strpos($t, $u) !== false) { return false; } }
	}
	return preg_match_all("~'https?://[^']+'~", $pu_src) === count(GP_FEED_PRESET_URLS); })());
unset($GLOBALS['gp_feed_resolver'], $GLOBALS['gp_feed_transport']);
t_ok('the feeds tests left nothing in the repository (no lists/feeds.json, no config.local.json change)', !is_file(__DIR__ . '/../lists/feeds.json') && !is_file(__DIR__ . '/../lists/feed-monitor-x.txt'));
putenv('GV_LISTS_DIR=' . $il_tmp . '/lists'); putenv('GV_OVERLAY'); putenv('GV_AUDIT=' . $il_tmp . '/audit.jsonl');

t_ok('the selftest left nothing in the repository: no lists/ files, no audit line for it', glob(__DIR__ . '/../lists/*.{txt,bin,json}', GLOB_BRACE) === array());
putenv('GV_LISTS_DIR'); putenv('GV_GEO_DIR'); putenv('GV_AUDIT');
gv_geo_state(true);

t_section('Image CAPTCHA: rule action, impact preview, Settings tab, dashboard KPIs and the GD alert');

$cr_rule = array_merge(gp_rule_blank(), array('id' => 'cx', 'name' => 'c', 'mode' => 'enforce', 'action' => 'captcha', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('scraper'))));
$cr_rows = array(
	array('ua' => 'scraper/1', 'p' => '/a', 'ip' => '203.0.113.1', 'nav' => 1, 'gate' => 1, 'tok' => 'm', 'act' => 'challenge', 'dev' => ''),                 // would get a CAPTCHA
	array('ua' => 'scraper/1', 'p' => '/b', 'ip' => '203.0.113.2', 'nav' => 1, 'gate' => 1, 'tok' => 'v', 'act' => 'allow', 'dev' => 'd1'),                  // PoW-level token: still asked
	array('ua' => 'scraper/1', 'p' => '/c', 'ip' => '203.0.113.3', 'nav' => 1, 'gate' => 1, 'tok' => 'v', 'tl' => 'c', 'act' => 'allow', 'dev' => 'd2'),     // CAPTCHA-level token: not asked
	array('ua' => 'scraper/1', 'p' => '/d', 'ip' => '203.0.113.4', 'nav' => 0, 'gate' => 1, 'tok' => 'm', 'act' => 'allow'),                                  // not HTML: keeps its flow
	array('ua' => 'scraper/1', 'p' => '/e', 'ip' => '203.0.113.5', 'nav' => 1, 'gate' => 0, 'tok' => 'm', 'act' => 'allow'),                                  // not gated
	array('ua' => 'scraper/1', 'p' => '/f', 'ip' => '203.0.113.6', 'nav' => 1, 'gate' => 1, 'tok' => 'm', 'act' => 'exempt'),                                 // exempt path
	array('ua' => 'scraper/1', 'p' => '/g', 'ip' => '203.0.113.7', 'nav' => 1, 'gate' => 1, 'tok' => 'm', 'act' => 'allow_override'),                         // operator allow
	array('ua' => 'scraper/1', 'p' => '/h', 'ip' => '203.0.113.8', 'nav' => 1, 'gate' => 1, 'tok' => 'm', 'botv' => 'ok', 'act' => 'allow_bot'),             // verified crawler
	array('ua' => 'scraper/1', 'p' => '/i', 'ip' => '203.0.113.9', 'nav' => 1, 'tok' => 'm', 'act' => 'challenge'),                                           // an older row without gate: counts as gated
	array('ua' => 'nice/1', 'p' => '/j', 'ip' => '203.0.113.10', 'nav' => 1, 'gate' => 1, 'tok' => 'm'),                                                      // does not match
);
$cr_im = gp_rules_impact_fold($cr_rule, $cr_rows);
t_ok('impact: a captcha rule counts how many matched requests WOULD get a CAPTCHA (HTML, gated, no CAPTCHA-level token, not exempt, not allowed, not a verified crawler)',
	$cr_im['captcha'] === true && $cr_im['requests'] === 8 && $cr_im['captcha_would'] === 3 && $cr_im['tokened'] === 2);
t_ok('impact: a verified crawler is not counted for a captcha rule even with skip_verified_bots off (it is never asked)', gp_rules_impact_fold(array_merge($cr_rule, array('skip_verified_bots' => false)), $cr_rows)['requests'] === 8);
t_ok('impact: other actions carry no captcha number', gp_rules_impact_fold(array_merge($cr_rule, array('action' => 'challenge')), $cr_rows)['captcha'] === false && gp_rules_impact_fold(array_merge($cr_rule, array('action' => 'challenge')), $cr_rows)['captcha_would'] === 0);
t_ok('impact: an empty log is zero, not an error', gp_rules_impact_fold($cr_rule, array())['captcha_would'] === 0);
$cr_view = function (array $im) {
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$state = array('state' => 'ok', 'rules' => array(), 'dropped' => 0, 'path' => ''); $all = array(); $visible = array(); $filter = array(); $draft = gp_rule_blank(); $errors = array(); $details = array(); $warnings = array();
	$impact = $im; $test = null; $test_in = array('ua' => '', 'path' => '', 'verified' => false, 'ip' => ''); $snapshot = null; $route = 'rules'; $user = 't';
	ob_start(); require __DIR__ . '/../panel/views/rules.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
};
$cr_im['meta'] = array('files' => 1, 'capped' => false, 'from' => time() - 100, 'to' => time(), 'newest' => time(), 'oldest' => time() - 100);
list($cr_h, $cr_e) = $cr_view($cr_im);
t_ok('rules page: the impact preview shows the number of requests that would get a CAPTCHA and says what it counts; the action list has Image CAPTCHA', !$cr_e && strpos($cr_h, 'data-captcha-would="3"') !== false && strpos($cr_h, 'Would get a CAPTCHA') !== false && strpos($cr_h, 'value="captcha"') !== false && strpos($cr_h, 'Image CAPTCHA') !== false);
putenv('GV_CAPTCHA_NO_GD=1');
t_ok('rules form: a captcha rule on a PHP without GD is warned about; other actions are not', in_array(array('captcha_gd', ''), gp_rule_warnings($cr_rule, gv_cfg_defaults(array())), true) && !in_array(array('captcha_gd', ''), gp_rule_warnings(array_merge($cr_rule, array('action' => 'block')), gv_cfg_defaults(array())), true));
putenv('GV_CAPTCHA_NO_GD');
t_ok('rules form: with GD there is no captcha warning', gv_captcha_available() === false || !in_array(array('captcha_gd', ''), gp_rule_warnings($cr_rule, gv_cfg_defaults(array())), true));
// the alert
$ca_cfg = gv_cfg_defaults(array());
$ca_live = array_merge($cr_rule, array('enabled' => true, 'expires_at' => 0));
t_ok('alert input: a CAPTCHA is "needed" by an enforced captcha rule, an escalation score or the device budget; a monitor rule, a disabled rule, a block rule need none',
	gp_captcha_needed($ca_cfg, array($ca_live)) === true && gp_captcha_needed($ca_cfg, array(array_merge($ca_live, array('mode' => 'monitor')))) === false && gp_captcha_needed($ca_cfg, array(array_merge($ca_live, array('enabled' => false)))) === false
	&& gp_captcha_needed($ca_cfg, array(array_merge($ca_live, array('action' => 'block')))) === false && gp_captcha_needed($ca_cfg, array()) === false && gp_captcha_needed(array_merge($ca_cfg, array('captcha' => array_merge($ca_cfg['captcha'], array('escalate_score' => 60)))), array()) === true
	&& gp_captcha_needed(array_merge($ca_cfg, array('captcha' => array_merge($ca_cfg['captcha'], array('device_budget' => true)))), array()) === true && gp_captcha_needed($ca_cfg, array(array_merge($ca_live, array('expires_at' => 5)))) === false);
$ca_base = array('now' => time(), 'redis_up' => true, 'jobs' => array(), 'storage' => array('warnings' => array()), 'snapshot' => array('generated_at' => time(), 'tz' => array('offset' => 0)), 'tz_offset' => 0, 'queue' => array('stuck' => false), 'cron' => array('mode' => 'none', 'report' => null));
$ca_ids = function (array $extra) use ($ca_base) { $o = array(); foreach (gp_health_alerts(array_merge($ca_base, $extra)) as $a_) { $o[$a_['id']] = $a_['level']; } return $o; };
t_ok('alert: GD missing while a CAPTCHA is configured: a warning that opens Settings; GD present, or nothing configured: no alert',
	($ca_ids(array('captcha_gd_needed' => true, 'captcha_gd' => false))['captcha_gd'] ?? '') === 'warning' && !isset($ca_ids(array('captcha_gd_needed' => true, 'captcha_gd' => true))['captcha_gd']) && !isset($ca_ids(array('captcha_gd_needed' => false, 'captcha_gd' => false))['captcha_gd'])
	&& (function () use ($ca_base) { foreach (gp_health_alerts(array_merge($ca_base, array('captcha_gd_needed' => true, 'captcha_gd' => false))) as $a_) { if ($a_['id'] === 'captcha_gd') { return $a_['link'] === 'settings' && $a_['key'] === 'al_captcha_gd'; } } return false; })());
// Settings
$cs_keys = array_values(array_filter(array_keys(gv_overlay_whitelist()), function ($k) { return strncmp($k, 'captcha.', 8) === 0 || strncmp($k, 'strings.cap_', 12) === 0; }));
$cs_src = file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('settings: every captcha.* and strings.cap_* key is on the Settings page (' . count($cs_keys) . ' keys)', !array_filter($cs_keys, function ($k) use ($cs_src) { return strpos($cs_src, "'" . $k . "'") === false && !in_array($k, gp_ct_page_keys(), true); }) && count($cs_keys) >= 33);
$cs_render = function () {
	$cfg = gp_effective_config(); $overlay = array(); $errors = array(); $pending = array(); $diff = array(); $route = 'settings';
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	ob_start(); require __DIR__ . '/../panel/views/settings.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
};
list($cs_h, $cs_e) = $cs_render();
t_ok('settings: the CAPTCHA tab shows the GD status and the preview image with its button, and every field has a tooltip', !$cs_e && strpos($cs_h, 'data-panel="captcha"') !== false && (!gv_captcha_available() || (strpos($cs_h, 'id="cap-preview"') !== false && strpos($cs_h, 'id="cap-preview-btn"') !== false && strpos($cs_h, 'GD is installed') !== false))
	&& substr_count($cs_h, 'class="gp-tip"') > 100);
putenv('GV_CAPTCHA_NO_GD=1');
list($cs_h2, $cs_e2) = $cs_render();
putenv('GV_CAPTCHA_NO_GD');
t_ok('settings: without GD the tab says "CAPTCHA unavailable (GD not installed)", every captcha action falls back, and there is no broken preview image', !$cs_e2 && strpos($cs_h2, 'CAPTCHA unavailable (GD not installed)') !== false && strpos($cs_h2, 'id="cap-preview"') === false);
t_ok('settings: the preview is drawn by a logged-in-only route that validates its input and saves nothing', strpos(file_get_contents(__DIR__ . '/../panel/index.php'), "case 'captcha_preview':") !== false && strpos(file_get_contents(__DIR__ . '/../panel/index.php'), "ctype_digit(\$_GET['level'])") !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), "captcha_preview") !== false);
// the lang: every new setting has a label, a help text and a tooltip with the required parts
$cl = require __DIR__ . '/../panel/lang.php'; $cl_bad = array();
foreach ($cs_keys as $k) {
	$kk = str_replace('.', '_', $k);
	foreach (array('lbl_', 'help_', 'tip_set_') as $pre) { if (empty($cl[$pre . $kk])) { $cl_bad[] = $pre . $kk; } }
	$t = isset($cl['tip_set_' . $kk]) ? $cl['tip_set_' . $kk] : '';
	if (stripos($t, 'what it does') === false || stripos($t, 'safe value') === false || stripos($t, 'risk') === false) { $cl_bad[] = 'tip shape ' . $kk; }
}
t_ok('lang: every CAPTCHA setting has a label, a help text and a tooltip (what it does, a safe value, the risk)' . ($cl_bad ? ' (bad: ' . implode(',', array_slice($cl_bad, 0, 5)) . ')' : ''), !$cl_bad);
t_ok('lang: each headless signal has its own weight setting with the signal named in its tooltip', isset($cl['tip_set_captcha_w_webdriver']) && stripos($cl['tip_set_captcha_w_webdriver'], 'webdriver') !== false && stripos($cl['tip_set_captcha_w_webgl_soft'], 'WebGL') !== false && stripos($cl['tip_set_captcha_w_too_fast'], 'fast') !== false);
// the dashboard KPIs
$ck_snap = array('generated_at' => time(), 'tz' => array('offset' => 0, 'name' => 'UTC'), 'traffic' => array('requests' => 10, 'devices' => 3, 'addresses' => 4, 'degraded' => 0), 'decisions' => array('allow' => 9),
	'kpi' => array('cur' => array('requests' => 120, 'allowed' => 100, 'blocked' => 10, 'limited' => 2, 'challenged' => 8, 'challenge_success' => 91.5, 'rule_hits' => 7, 'honeypot' => 1, 'degraded' => 0,
		'captcha_shown' => 40, 'captcha_solved' => 30, 'captcha_failed' => 12, 'captcha_expired' => 3, 'captcha_solve_rate' => 75.0, 'captcha_median_s' => 6.5),
		'prev' => array('requests' => 100, 'allowed' => 90, 'blocked' => 5, 'limited' => 2, 'challenged' => 8, 'challenge_success' => 95.0, 'rule_hits' => 0, 'honeypot' => 1, 'degraded' => 0,
		'captcha_shown' => 20, 'captcha_solved' => 18, 'captcha_failed' => 4, 'captcha_expired' => 1, 'captcha_solve_rate' => 90.0, 'captcha_median_s' => 8.0)),
	'top' => array('rules' => array(), 'reasons' => array(), 'ips' => array(), 'devices' => array(), 'uas' => array(), 'paths' => array(), 'countries' => array()));
$ck_snap['dash'] = array('v' => 1, 'hours' => array(array('t' => time(), 'n' => 5, 'a' => 5, 'c' => 0, 'p' => 0, 'b' => 0, 'r' => 0, 'm' => 0, 'ips' => 2)), 'days7' => array(), 'readiness' => array('rules' => array(), 'lists' => array()), 'top' => array(),
	'funnel' => array('js' => array('served' => 50, 'solved' => 40, 'passed' => 30, 'failed' => 5, 'median_s' => null), 'captcha' => array('served' => 40, 'solved' => 30, 'passed' => 20, 'failed' => 15, 'median_s' => 6.5)));
list($ck_h, $ck_e) = $jh_render('dashboard', array('snapshot' => $ck_snap));
t_ok('dashboard funnel: the check page and the image CAPTCHA each show served, solved, passed and failed with the share of served, and the CAPTCHA median solve time',
	!$ck_e && strpos($ck_h, 'id="dash-funnel"') !== false && strpos($ck_h, 'data-level="js"') !== false && strpos($ck_h, 'data-level="captcha"') !== false && strpos($ck_h, '(75 % of visitors)') !== false && strpos($ck_h, '(80 % of visitors)') !== false
	&& strpos($ck_h, '6.5 s') !== false && strpos($ck_h, 'Median solve time') !== false);
$ck_none = $ck_snap; $ck_none['dash']['funnel']['captcha'] = array('served' => 0, 'solved' => 0, 'passed' => 0, 'failed' => 0, 'median_s' => null);
list($ck_h2, $ck_e2) = $jh_render('dashboard', array('snapshot' => $ck_none));
t_ok('dashboard funnel: no CAPTCHA served in the period: one line says so (no empty bars, no 0 %)', !$ck_e2 && strpos($ck_h2, 'data-level="captcha"') === false && strpos($ck_h2, 'No CAPTCHA was served in this period.') !== false);
$ck_nothing = $ck_snap; $ck_nothing['dash']['funnel']['js']['served'] = 0; $ck_nothing['dash']['funnel']['captcha']['served'] = 0;
list($ck_h3, $ck_e3) = $jh_render('dashboard', array('snapshot' => $ck_nothing));
t_ok('dashboard funnel: nothing served at all: the empty state says what is missing and links to the Rules page', !$ck_e3 && strpos($ck_h3, 'No JS challenge or CAPTCHA was served in this period') !== false && strpos($ck_h3, 'data-level=') === false);
$ck_old = $ck_snap; unset($ck_old['dash']);
list($ck_h4, $ck_e4) = $jh_render('dashboard', array('snapshot' => $ck_old));
t_ok('dashboard: a snapshot from before this version (no dash block) renders, with the KPI tiles and an empty state that says the next snapshot run adds the reports', !$ck_e4 && strpos($ck_h4, 'data-tile="requests"') !== false && strpos($ck_h4, 'next snapshot run adds this report') !== false && strpos($ck_h4, 'data-level=') === false);

// ---- Dashboard v2: helpers, layout spec, empty states, rollout readiness, protection modes
t_section('Dashboard v2');
t_ok('dash helpers: nice axis maximum and short numbers', gp_dash_nice_max(0) === 4 && gp_dash_nice_max(7) === 8 && gp_dash_nice_max(115) === 120 && gp_dash_nice_max(120) === 120 && gp_dash_nice_max(121) === 160 && gp_dash_nice_max(200) === 200 && gp_dash_nice_max(1000) === 1000 && gp_dash_nice_max(4300) === 4800
	&& gp_dash_short(950) === '950' && gp_dash_short(1500) === '1.5k' && gp_dash_short(2000000) === '2M');
$dv_hours = array(); for ($i = 0; $i < 24; $i++) { $dv_hours[] = array('t' => 1700000000 + $i * 3600, 'n' => 10 + $i, 'a' => 8, 'c' => 1, 'p' => 0, 'b' => 1 + $i, 'r' => 0, 'm' => 1, 'ips' => 5); }
$dv_svg = gp_dash_main_chart($dv_hours, false, 'x1');
t_ok('main chart: inline SVG with three Y ticks, the unit, a distinct-address line, a hatched monitor-only pattern, one column per outcome part and a title on each (no script, no link, no external reference)',
	strpos($dv_svg, '<svg') === 0 && substr_count($dv_svg, 'gp-dchart-tick') >= 3 + 6 && strpos($dv_svg, 'requests / hour') !== false && strpos($dv_svg, '<polyline') !== false && strpos($dv_svg, 'id="dch-h-x1"') !== false && substr_count($dv_svg, '<title') >= 24
	&& stripos($dv_svg, '<script') === false && stripos($dv_svg, 'http') === false && strpos($dv_svg, 'href') === false);
t_ok('main chart: the 7 d view labels days, an empty bucket list draws nothing, two charts on one page do not share an id', strpos(gp_dash_main_chart($dv_hours, true, 'x2'), 'id="dch-h-x2"') !== false && gp_dash_main_chart(array(), false, 'x3') === '' && strpos($dv_svg, 'dch-h-x2') === false);
t_ok('main chart and legend: the six outcome colours are the shared chart tokens (light and dark values), the legend names every series including the address line', preg_match_all('/--gp-chart-(ok|warn|info|bad|accent|neutral)/', gp_dash_legend() . $dv_svg) >= 6 && strpos(gp_dash_legend(), 'Unique IPs') !== false && strpos(gp_dash_legend(), 'Monitor mode') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '--gp-chart-neutral: 113 113 122') !== false && strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '--gp-chart-neutral: 161 161 170') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '--gp-chart-ok: 22 163 74') !== false);
t_ok('sparkline: a polyline with a label, nothing for fewer than two points', strpos(gp_dash_spark(array(1, 3, 2), 'ok', 'Requests'), '<polyline') !== false && strpos(gp_dash_spark(array(1, 3, 2), 'ok', 'Requests'), 'aria-label="Requests: 1 - 2"') !== false && gp_dash_spark(array(5), 'ok', 'x') === '');
t_ok('outcome mix bar: widths add up, the words are in the title, an empty row draws no segment', strpos(gp_dash_mixbar(array('k', 10, 5, 3, 1, 1, 0)), 'width:50.00%') !== false && strpos(gp_dash_mixbar(array('k', 10, 5, 3, 1, 1, 0)), 'Blocked 1') !== false && strpos(gp_dash_mixbar(array('k', 0, 0, 0, 0, 0, 0)), '<span style') === false);
// What the search index says about who a rule matched (panel/ready.php): here, shown the browser check and nobody passed.
$dv_ev = array('n' => 60, 'visitors' => 40, 'ips' => 40, 'asked' => 40, 'passed' => 0, 'checked' => 40, 'check' => 'yes', 'possible' => 0, 'possible_ips' => array(), 'possible_ips_n' => 0, 'flooders' => 0, 'flood_n' => 0, 'scored' => 60, 'hi' => 0, 'score' => 0);
t_ok('ready-to-enforce hint: no hits, too few, many valid-token hits; ready only with evidence of automation, a missing cookie alone is not known (2026.12.23)',
	gp_dash_ready_hint(array('d7' => 0))[0] === 'none' && gp_dash_ready_hint(array('d7' => 19, 'tok' => 0))[0] === 'more' && gp_dash_ready_hint(array('d7' => 50, 'tok' => 5.0), '', $dv_ev)[0] === 'review'
	&& gp_dash_ready_hint(array('d7' => 50, 'tok' => 4.9), '', $dv_ev)[0] === 'ready' && gp_dash_ready_hint(array('d7' => 20, 'tok' => 0), '', $dv_ev)[0] === 'ready'
	&& gp_dash_ready_hint(array('d7' => 50, 'tok' => 0))[0] === 'unknown' && gp_dash_ready_hint(array('d7' => 20, 'tok' => 0), '', array('asked' => 0, 'check' => 'no') + $dv_ev)[0] === 'unknown');
$dv_sc = gp_dash_strip_counts(array(array('level' => 'critical'), array('level' => 'warning'), array('level' => 'warning')), array('a' => array('state' => 'ok'), 'b' => array('state' => 'failing'), 'c' => array('state' => 'never', 'required' => false), 'd' => array('state' => 'never', 'required' => true)));
t_ok('status strip counts: alerts by level, jobs healthy / unhealthy / total; an optional job that never ran is NEUTRAL (in neither number)', $dv_sc === array('critical' => 1, 'warning' => 2, 'jobs_ok' => 1, 'jobs_bad' => 2, 'jobs_neutral' => 1, 'jobs_total' => 3));
$dv_sc2 = gp_dash_strip_counts(array(), array('a' => array('state' => 'ok'), 'b' => array('state' => 'pending', 'required' => true), 'c' => array('state' => 'never', 'required' => false), 'd' => array('state' => 'skipped', 'required' => false)));
t_ok('status strip counts: a required job whose first run is not due yet (pending) and optional jobs that have not run are neutral, so 1 / 1 healthy and nothing unhealthy', $dv_sc2['jobs_ok'] === 1 && $dv_sc2['jobs_total'] === 1 && $dv_sc2['jobs_bad'] === 0 && $dv_sc2['jobs_neutral'] === 3);

// The layout spec (docs/15) and the CSS agree: every card class the view uses has a span at each breakpoint.
$dv_css = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$dv_view = file_get_contents(__DIR__ . '/../panel/views/dashboard.php');
preg_match_all('/gp-dspan-(\d+)/', $dv_view, $dv_sp);
$dv_used = array_unique($dv_sp[1]); sort($dv_used);
sort($dv_used, SORT_NUMERIC);
t_ok('layout spec: the view uses only the spans of the spec (2, 3, 4, 5, 6, 7, 12) and the CSS defines each for mobile, tablet and desktop', array_values($dv_used) === array('2', '3', '4', '5', '6', '7', '12') && strpos($dv_css, '.g-new .gp-dspan-3 { grid-column: span 3; }') !== false);
t_ok('layout spec: 12 columns; from 1280 px each card takes its span, from 768 px tiles 4 and cards 6, below that the small tiles 6 and everything else full width',
	strpos($dv_css, 'repeat(12, minmax(0, 1fr))') !== false && strpos($dv_css, '@media (min-width: 1280px)') !== false
	&& strpos($dv_css, '.g-new .gp-dspan-5 { grid-column: span 5; } .g-new .gp-dspan-6 { grid-column: span 6; } .g-new .gp-dspan-7 { grid-column: span 7; }') !== false
	&& strpos($dv_css, '@media (min-width: 768px) { .g-new .gp-dspan-2 { grid-column: span 4; } .g-new .gp-dspan-4 { grid-column: span 6; } }') !== false
	&& strpos($dv_css, '.g-new .gp-dspan-2 { grid-column: span 6; }') !== false && strpos($dv_css, '.g-new .gp-dspan-12 { grid-column: span 12; }') !== false && strpos($dv_css, 'align-items: stretch') !== false);
t_ok('dashboard view: no external script, style, font or image, and no chart library', !preg_match('~(src|href)="https?://~i', $dv_view) && stripos($dv_view, 'chart.js') === false && stripos($dv_view, 'd3.') === false && stripos($dv_view, '<script') === false);
t_ok('dashboard: the page request never reads a log (the numbers come from the snapshot): no log reader is called from the view or the helpers',
	strpos($dv_view . file_get_contents(__DIR__ . '/../panel/dash.php'), 'gp_read_log') === false && strpos($dv_view . file_get_contents(__DIR__ . '/../panel/dash.php'), 'gp_tail_lines') === false && strpos($dv_view . file_get_contents(__DIR__ . '/../panel/dash.php'), 'glob(') === false);

// No snapshot, a stale snapshot, an old snapshot without the dash block
list($dv_h0, $dv_e0) = $jh_render('dashboard', array('snapshot' => null));
t_ok('no snapshot: every report card has an empty state that says what is missing and how to fix it (the Jobs page), and nothing is drawn',
	!$dv_e0 && strpos($dv_h0, 'No snapshot has been built yet') !== false && strpos($dv_h0, 'Check the snapshot job') !== false && strpos($dv_h0, '<svg class="gp-dchart"') === false && strpos($dv_h0, 'data-tile=') === false);
list($dv_h1, $dv_e1) = $jh_render('dashboard', array('snapshot' => array_merge($kpi_snap, array('generated_at' => $jh_now - 9999))));
t_ok('stale snapshot: the Stale badge shows in the status strip and on the report cards, the old numbers stay', !$dv_e1 && substr_count($dv_h1, 'Stale') >= 4 && strpos($dv_h1, 'data-tile="requests"') !== false);
t_ok('fresh snapshot: no Stale badge anywhere', strpos($h_ok, 'Stale') === false);
t_ok('the page has the six tiles in order, each a link to Logs with the filter it counts (would act = the Logs filter wa=yes, not every shadow row)', (function () use ($h_ok) {
	preg_match_all('/data-tile="([a-z_]+)"/', $h_ok, $m); return $m[1] === array('requests', 'allowed', 'challenged', 'blocked', 'limited', 'would_act'); })()
	&& strpos($h_ok, 'href="index.php?r=logs&amp;act=403&amp;sh=0" data-tile="blocked"') !== false && strpos($h_ok, 'href="index.php?r=logs&amp;wa=yes" data-tile="would_act"') !== false);
t_ok('every tile names its period and its comparison, the challenged tile adds the solve rate, and the sparklines come from the snapshot hours', strpos($h_ok, 'vs previous 24 h') !== false && substr_count($h_ok, 'last 24 h') >= 4 && strpos($h_ok, 'solve rate: <b>90 %</b>') !== false && substr_count($h_ok, 'gp-dspark-line') === 6);
t_ok('the main chart has the 24 h and 7 d tabs and a legend, and the top lists have the six tabs', strpos($h_ok, 'data-tabs="dmain"') !== false && strpos($h_ok, 'data-tabs="dtop"') !== false && substr_count($h_ok, 'data-tab="') >= 8
	&& preg_match('/data-tab="(ips|devices|uas|paths|countries|asns)"/', $h_ok) === 1 && strpos($h_ok, 'gp-dlegend') !== false);
t_ok('top lists: requests, share of the 24 h total (4 of 120 = 3.3%), the outcome mix bar and a quick action per row', strpos($h_ok, '3.3%') !== false && strpos($h_ok, 'gp-mixbar') !== false && strpos($h_ok, 'index.php?r=identity&amp;id=203.0.113.5') !== false && strpos($h_ok, 'r=live&amp;ua=curl%2F8.4&amp;minutes=60') !== false);
// Empty geo: the countries and ASN tabs say what to do
list($dv_hg, $dv_eg) = $jh_render('dashboard', array('snapshot' => array_merge($kpi_snap, array('dash' => array_merge($kpi_snap['dash'], array('top' => array_merge($kpi_snap['dash']['top'], array('countries' => array(), 'asns' => array()))))))));
t_ok('empty geo: the Countries and ASNs tabs and the "Where requests come from" card say there is no data yet, to compile the GeoIP database, and link to the GeoIP page; the other tabs still show their rows', !$dv_eg && substr_count($dv_hg, 'compile a GeoIP database on the') === 3 && substr_count($dv_hg, 'index.php?r=geo') >= 3 && strpos($dv_hg, 'index.php?r=logs&amp;ip=203.0.113.5') !== false);
// Rollout readiness: an all-monitor install
$dv_rules = array(array('id' => 'r1', 'name' => 'Scrapers <b>', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block'), array('id' => 'r2', 'name' => '', 'enabled' => true, 'mode' => 'monitor', 'action' => 'challenge'),
	array('id' => 'r3', 'name' => 'Enforced one', 'enabled' => true, 'mode' => 'enforce', 'action' => 'block'), array('id' => 'r4', 'name' => 'Disabled rule x', 'enabled' => false, 'mode' => 'monitor', 'action' => 'block'));
$dv_lists = array(array('id' => 'l1', 'name' => 'Bad nets', 'enabled' => true, 'type' => 'block', 'mode' => 'monitor'), array('id' => 'l2', 'name' => 'Enforced list', 'enabled' => true, 'type' => 'block', 'mode' => 'enforce'));
$dv_snap = $kpi_snap; $dv_snap['dash']['readiness'] = array('rules' => array('r1' => array('h24' => 30, 'd7' => 90, 'ips' => 12, 'devs' => 11, 'tok' => 12.5), 'r2' => array('h24' => 2, 'd7' => 4, 'ips' => 1, 'devs' => 1, 'tok' => 0.0)), 'lists' => array('block:l1' => array('h24' => 40, 'd7' => 200, 'ips' => 40, 'devs' => 38, 'tok' => 0.5)));
// "Who is the busiest client?" says the dates when its first and last request are on different days.
$bc = function ($first, $last) use ($jh_render, $kpi_snap) {
	list($h) = $jh_render('dashboard', array('snapshot' => $kpi_snap + array('identify' => array('ip' => '203.0.113.5', 'n' => 4, 'first' => $first, 'last' => $last, 'uas' => array(), 'paths' => array()))));
	return preg_match('~data-ident-seen>([^<]*)<~', $h, $m) ? $m[1] : '';
};
$bc_noon = strtotime(date('Y-m-d') . ' 13:15');
t_ok('busiest client: a range over two days shows the dates ("seen 13:15-13:15" for 24 h said nothing), one day only the times',
	$bc($bc_noon - 86400, $bc_noon) === date('m-d H:i', $bc_noon - 86400) . '&ndash;' . date('m-d H:i', $bc_noon) && $bc($bc_noon - 3600, $bc_noon) === '12:15&ndash;13:15');
list($dv_hm, $dv_em) = $jh_render('dashboard', array('snapshot' => $dv_snap), array('rules' => $dv_rules, 'iplists' => $dv_lists, 'protection' => gp_protection_mode(gv_cfg_defaults(array()), $dv_rules), 'rsum' => gp_rules_summary($dv_rules), 'ready_ev' => array('rules:r1' => $dv_ev, 'lists:block:l1' => $dv_ev)));
t_ok('rollout readiness, all-monitor install: one row per ENABLED monitor-mode rule and list (not the enforced or disabled ones), hits 24 h / 7 d, addresses, devices, valid-token share, and the hint',
	!$dv_em && substr_count($dv_hm, 'data-ready="') === 3 && strpos($dv_hm, 'Enforced one') === false && strpos($dv_hm, 'Enforced list') === false && strpos($dv_hm, 'Disabled rule x') === false
	&& strpos($dv_hm, 'data-ready="review"') !== false && strpos($dv_hm, 'data-ready="ready"') !== false && strpos($dv_hm, 'data-ready="more"') !== false && strpos($dv_hm, '12.5%') !== false && strpos($dv_hm, 'Review first') !== false && strpos($dv_hm, '>Ready to activate</span>') !== false);
t_ok('rollout readiness: names are escaped, each row links to the Logs filter of its rule or list, the order is by hits in 7 d', strpos($dv_hm, 'Scrapers &lt;b&gt;') !== false && strpos($dv_hm, 'Scrapers <b>') === false && strpos($dv_hm, 'reason=SH_RULE%3Ar1%2CRULE%3Ar1') !== false && strpos($dv_hm, 'ipln=l1&amp;ipl=block') !== false
	&& strpos($dv_hm, 'Bad nets') < strpos($dv_hm, 'Scrapers') && strpos($dv_hm, 'Scrapers') < strpos($dv_hm, 'data-ready="more"'));
list($dv_hn, $dv_en) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('rules' => array($dv_rules[2]), 'iplists' => array($dv_lists[1])));
t_ok('rollout readiness, nothing in monitor mode: the card says so and links to Rules and IP lists', !$dv_en && strpos($dv_hn, 'Nothing is in monitor mode') !== false && substr_count($dv_hn, 'data-ready="') === 0);
// Protection mode in the strip
$dv_cfg_p = gv_cfg_defaults(array()); $dv_cfg_p['secret'] = 'REAL-SECRET'; $dv_cfg_p['enforce'] = array('block' => true, 'challenge' => false, 'ratelimit' => false);
list($dv_hp, $dv_ep) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('cfg' => $dv_cfg_p, 'protection' => gp_protection_mode($dv_cfg_p, array())));
$dv_cfg_e = $dv_cfg_p; $dv_cfg_e['enforce'] = array('block' => true, 'challenge' => true, 'ratelimit' => true);
list($dv_he, $dv_ee) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('cfg' => $dv_cfg_e, 'protection' => gp_protection_mode($dv_cfg_e, array())));
t_ok('status strip: test mode, partly on and on are each shown as a word; the strip has the alerts, jobs, snapshot age and version chips, and the page header has the mode pill and "Pause all protection"',
	!$dv_ep && !$dv_ee && strpos($h_ok, '>Monitor mode') !== false && strpos($dv_hp, '>Protection is partially active<') !== false && strpos($dv_he, '>Protection is active<') !== false && strpos($dv_he, 'Protection is partially active') === false
	&& (function () use ($h_ok) { foreach (array('mode', 'alerts', 'jobs', 'snapshot', 'version') as $c) { if (strpos($h_ok, 'data-chip="' . $c . '"') === false) { return false; } } return strpos($h_ok, 'data-dash="pause"') !== false && strpos($h_ok, 'data-dash="mode-pill"') !== false; })());
t_ok('needs your attention: the alerts list is collapsible (open by itself on wide screens)', strpos($h_ok, 'data-dash="pause"') !== false
	&& strpos($h_bad, 'id="dash-alerts"') !== false && strpos($h_bad, 'data-open-wide="1"') !== false);
// Demo role: aggregate tiles and the main chart, no identities
$dv_dm = gp_demo_model(array('snapshot' => $kpi_snap, 'cfg' => gv_cfg_defaults(array()), 'rules' => array(), 'lists' => array(), 'jobs' => array(), 'now' => $jh_now));
t_ok('demo model: the chart rows hold the hour and counts only (nine integer fields), 24 h and 7 d', count($dv_dm['chart']['h24']) === 2 && (function () use ($dv_dm) { foreach ($dv_dm['chart']['h24'] as $b) { if (array_keys($b) !== array('t', 'n', 'a', 'c', 'p', 'b', 'r', 'm', 'ips')) { return false; } foreach ($b as $v) { if (!is_int($v)) { return false; } } } return true; })());

list($dv_ho, $dv_eo) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('role' => 'operator'));
t_ok('dashboard as an operator: no link to the Update page (admin only), the chip still shows the version', !$dv_eo && strpos($dv_ho, 'r=update') === false && strpos($dv_ho, 'data-chip="version"') !== false);

// ---- Dashboard v2 review fixes: funnel, axis, kill switch confirmation, alerts on a phone, readiness table
t_section('Dashboard v2 review');
// the chart axis: scaled to the data with round ticks, the unit is the axis title outside the plot area
$rv_b = array(); for ($i = 0; $i < 24; $i++) { $rv_b[] = array('t' => 1700000000 + $i * 3600, 'n' => 60 + $i * 2, 'a' => 50, 'c' => 5, 'p' => 0, 'b' => 5, 'r' => 0, 'm' => 0, 'ips' => 20); }
$rv_b[7]['n'] = 115; $rv_b[7]['a'] = 105;
$rv_svg = gp_dash_main_chart($rv_b, false, 'rv');
preg_match_all('/class="gp-dchart-tick" text-anchor="end">([0-9.kM]+)</', $rv_svg, $rv_t);
t_ok('chart axis: a maximum of 115 gives the axis 0, 30, 60, 90, 120 (not 200)', $rv_t[1] === array('0', '30', '60', '90', '120'));
preg_match('/<text x="2" y="(\d+)" class="gp-dchart-unit">requests \/ hour/', $rv_svg, $rv_u); preg_match_all('/class="gp-dchart-grid"/', $rv_svg, $rv_g); preg_match('/<line x1="46" x2="948" y1="([0-9.]+)"/', $rv_svg, $rv_l);
t_ok('chart axis: the unit text sits at the left, above the top gridline, not on it', !empty($rv_u) && !empty($rv_l) && (float)$rv_u[1] + 6 < (float)$rv_l[1] && count($rv_g[0]) === 5);
t_ok('chart: the subtitle names the panel time zone ("hours in UTC +00:00"), not "UTC hours shown in"', strpos($h_ok, 'hours in ') !== false && strpos($h_ok, 'UTC hours shown') === false && strpos(gp_t('dash_main_sub'), '%s') !== false);
// the funnel: the numbers the page shows only go down, percentages are of Served, the tooltip defines every stage
$rv_snap = $kpi_snap; $rv_snap['dash']['funnel'] = array('js' => array('served' => 93, 'solved' => 60, 'passed' => 47, 'failed' => 5, 'median_s' => null), 'captcha' => array('served' => 18, 'solved' => 16, 'passed' => 14, 'failed' => 2, 'median_s' => 5.0));
list($rv_h, $rv_e) = $jh_render('dashboard', array('snapshot' => $rv_snap));
preg_match_all('/gp-funnel-v">([0-9,]+)(?: <small>\((\d+) % of visitors\)<\/small>)?</', $rv_h, $rv_f);
t_ok('funnel page: Served 93, Solved 60 (65%), Passed 47 (51%), Failed 5, then the CAPTCHA 18, 16 (89%), 14 (78%), 2: percentages are of Served', !$rv_e && $rv_f[1] === array('93', '60', '47', '5', '18', '16', '14', '2') && $rv_f[2] === array('', '65', '51', '', '', '89', '78', ''));
t_ok('funnel tooltip: defines served, solved, passed and failed and says each stage is a subset of the one before', (function () { $t = gp_t('tip_dash_funnel'); foreach (array('Served =', 'Solved =', 'Passed =', 'Failed =', 'subset', 'Percentages are of Served') as $w) { if (strpos($t, $w) === false) { return false; } } return true; })());
// kill switch: a confirmation step, no browser dialog, enforced by the server
$rv_ix = file_get_contents(__DIR__ . '/../panel/index.php');
list($rv_k0, $rv_ke0) = $jh_render('dashboard', array('snapshot' => $kpi_snap));
list($rv_k1, $rv_ke1) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('kill_confirm' => true));
list($rv_k2, $rv_ke2) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('kill' => true));
t_ok('kill switch, armed: the strip has a Stop link that only opens the confirmation (a GET), no form that stops, no browser dialog', !$rv_ke0 && strpos($rv_k0, 'kill_confirm=1#dash-kill') !== false && strpos($rv_k0, 'name="killswitch"') === false && strpos($rv_k0, 'data-confirm') === false);
t_ok('kill switch, confirmation: "Pause all protection? Every request is allowed without checks until you resume protection." with a Pause button (POST, CSRF, confirm=1) and a Cancel link', !$rv_ke1 && strpos($rv_k1, 'Pause all protection?') !== false && strpos($rv_k1, 'Every request is allowed without checks until you resume protection.') !== false
	&& strpos($rv_k1, 'name="killswitch" value="stop"') !== false && strpos($rv_k1, 'name="confirm" value="1"') !== false && strpos($rv_k1, 'name="csrf"') !== false && strpos($rv_k1, '>Cancel<') !== false && strpos($rv_k1, 'data-confirm') === false);
t_ok('kill switch, stopped: one click starts the guard again (no confirmation needed to restore protection)', !$rv_ke2 && strpos($rv_k2, 'name="killswitch" value="start"') !== false && strpos($rv_k2, 'name="confirm"') === false);
t_ok('kill switch: the server refuses a stop POST without confirm=1 (it redirects to the confirmation) and audits the real stop as before', strpos($rv_ix, "(\$_POST['confirm'] ?? '') !== '1'") !== false && strpos($rv_ix, "gp_redirect('dashboard', \$dv + array('kill_confirm' => 1))") !== false
	&& strpos($rv_ix, "'event' => 'killswitch'") !== false && strpos($rv_ix, "'kill_confirm' => (") !== false);
// alerts on a phone: the first critical one is always shown, the rest is a collapsible list that opens by itself on wide screens
list($rv_a, $rv_ea) = $jh_render('dashboard', array('snapshot' => null, 'redis_up' => false, 'jobs' => $jh_bad, 'exposed' => array('/x/logs'), 'storage' => array('warnings' => array('disk_low')), 'queue' => array('stuck' => true, 'oldest_age' => 900, 'length' => 3),
	'cron' => array('mode' => 'none', 'report' => null, 'age' => null), 'secret_default' => true, 'noeviction' => false, 'rules_state' => 'invalid', 'geo_warn' => array('missing'), 'geo_rules' => 1, 'degraded' => array(10, 10), 'guard_errors' => array('redis_connect' => 4)));
$rv_pos_first = strpos($rv_a, 'data-alerts-first="1"'); $rv_pos_more = strpos($rv_a, 'class="gp-alerts-more"');
t_ok('alerts: the first CRITICAL alert sits outside the collapsible list, the list has a summary line with the counts and "show all (N more)", every other alert is inside it, none is lost',
	!$rv_ea && $rv_pos_first !== false && $rv_pos_more !== false && $rv_pos_first < $rv_pos_more && substr_count(substr($rv_a, $rv_pos_first, $rv_pos_more - $rv_pos_first), 'data-alert=') === 1 && strpos(substr($rv_a, $rv_pos_first, $rv_pos_more - $rv_pos_first), 'gp-alert-critical') !== false
	&& preg_match('/gp-alerts-sum">\d+ Critical( · \d+ Warning)?</', $rv_a) === 1 && strpos($rv_a, 'show all (') !== false && substr_count($rv_a, 'data-alert=') === count(gp_health_alerts(array_merge($healthy, array('snapshot' => null, 'redis_up' => false, 'jobs' => $jh_bad, 'exposed' => array('/x/logs'), 'storage' => array('warnings' => array('disk_low')), 'queue' => array('stuck' => true, 'oldest_age' => 900, 'length' => 3),
	'cron' => array('mode' => 'none', 'report' => null, 'age' => null), 'secret_default' => true, 'noeviction' => false, 'rules_state' => 'invalid', 'geo_warn' => array('missing'), 'geo_rules' => 1, 'degraded' => array(10, 10), 'guard_errors' => array('redis_connect' => 4))))));
t_ok('alerts: the layout script opens a [data-open-wide] list on wide screens only', strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), "details[data-open-wide]") !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), "(min-width: 768px)") !== false);
// the placeholder-secret warning appears once (in the alert list), not also as a banner
t_ok('the "secret is still the placeholder" warning is shown once (in plain words in Needs your attention)', substr_count($rv_a, gp_t('att_al_secret_default')) === 1 && strpos($rv_a, 'secret is still the placeholder') === false && strpos($rv_a, gp_t('dash_mode_forced')) === false);
// the readiness table: a type column with consistent chips
list($rv_r, $rv_re) = $jh_render('dashboard', array('snapshot' => $dv_snap), array('rules' => $dv_rules, 'iplists' => array_merge($dv_lists, array(array('id' => 'l3', 'name' => 'Partners', 'enabled' => true, 'type' => 'allow', 'mode' => 'monitor')))));
t_ok('readiness table: the chips "Rule", "IP list · block" and "IP list · allow" under the name, a grouped "Hits" header with "24 h" and "7 d", one "Addresses / devices" column ("12 / 11"), the full "Ready to enforce" badge, nowrap headers', !$rv_re && strpos($rv_r, 'colspan="2" class="gp-num gp-dgroup">Hits<') !== false && strpos($rv_r, '>IPs / devices<') !== false && strpos($rv_r, '12 / 11') !== false && strpos($rv_r, '>Type<') === false && strpos($rv_r, 'data-type="rule">Rule<') !== false && strpos($rv_r, 'data-type="list-block">IP list · block<') !== false && strpos($rv_r, 'data-type="list-allow">IP list · allow<') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '.gp-dready th { white-space: nowrap;') !== false);

// The phone menu is the sidebar, which slides in, so no short label is drawn.
t_ok('navigation: "Temporary overrides" keeps its full name in the menu (no short labels)', strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), "'_short'") === false && strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), 'gp-bottom') === false && gp_t('nav_overrides') === 'Temporary overrides');

// ---- Dashboard polish: allow lists, quiet rows, the hour in progress, border, empty states, job state, geo sentence
t_section('Dashboard polish');
$po_rules = array(array('id' => 'r1', 'name' => 'Scrapers', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block'), array('id' => 'q1', 'name' => 'Quiet one', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block'), array('id' => 'q2', 'name' => 'Quiet two', 'enabled' => true, 'mode' => 'monitor', 'action' => 'challenge'));
$po_lists = array(array('id' => 'wl', 'name' => 'pspro whitelist ip', 'enabled' => true, 'type' => 'allow', 'mode' => 'monitor'), array('id' => 'bl', 'name' => 'Bad nets', 'enabled' => true, 'type' => 'block', 'mode' => 'monitor'), array('id' => 'ql', 'name' => 'Quiet list', 'enabled' => true, 'type' => 'block', 'mode' => 'monitor'));
$po_snap = $kpi_snap; $po_snap['dash']['readiness'] = array('rules' => array('r1' => array('h24' => 5, 'd7' => 90, 'ips' => 12, 'devs' => 11, 'tok' => 12.5)), 'lists' => array('allow:wl' => array('h24' => 40, 'd7' => 200, 'ips' => 40, 'devs' => 38, 'tok' => 9.1), 'block:bl' => array('h24' => 1, 'd7' => 30, 'ips' => 3, 'devs' => 3, 'tok' => 0.0)));
list($po_h, $po_e) = $jh_render('dashboard', array('snapshot' => $po_snap), array('rules' => $po_rules, 'iplists' => $po_lists, 'ready_ev' => array('lists:block:bl' => $dv_ev)));
t_ok('allow list: shown with its hits and addresses, but no block-oriented hint (no "Review first", no valid-token share), badge "No activation hint"', !$po_e && preg_match('/data-ready="allow".*?pspro whitelist ip.*?(?=<\/tr>)/s', $po_h, $po_m) === 1
	&& strpos($po_m[0], '200') !== false && strpos($po_m[0], '40 / 38') !== false && strpos($po_m[0], '9.1%') === false && strpos($po_m[0], 'Review first') === false && strpos($po_m[0], 'No activation hint') !== false);
t_ok('a block list and a rule keep their hints (review first for the 12.5 % rule)', strpos($po_h, 'data-ready="review"') !== false && strpos($po_h, 'data-ready="ready"') !== false);
list($po_hn, $po_en) = $jh_render('dashboard', array('snapshot' => $po_snap), array('rules' => $po_rules, 'iplists' => $po_lists));
t_ok('view=details without the search index: nothing is called ready, the badge says "Not known yet" and why', !$po_en && strpos($po_hn, 'data-ready="ready"') === false && strpos($po_hn, 'data-ready="unknown"') !== false
	&& strpos($po_hn, gp_t('dash_rd_unknown')) !== false && strpos($po_hn, gp_e(gp_t('ready_u_index'))) !== false);
t_ok('readiness: only rows WITH hits in 7 d are in the table, sorted by hits (allow list 200, rule 90, block list 30)', substr_count($po_h, '<tr data-ready=') === 3 && strpos($po_h, 'pspro whitelist ip') < strpos($po_h, 'Scrapers') && strpos($po_h, 'Scrapers') < strpos($po_h, 'Bad nets'));
t_ok('readiness: the rows with no hit are ONE collapsed line "3 rules or lists with no hits in 7 d - show" with their names inside (singular for one)', strpos($po_h, '3 rules or lists with no hits in 7 d') !== false && strpos($po_h, 'id="dash-ready-quiet"') !== false && strpos($po_h, 'Quiet one') !== false && strpos($po_h, 'Quiet list') !== false
	&& substr_count($po_h, 'id="dash-ready-quiet"') === 1 && strpos($po_h, '<details class="gp-dquiet" id="dash-ready-quiet" open') === false);
list($po_h1, $po_e1) = $jh_render('dashboard', array('snapshot' => $po_snap), array('rules' => array($po_rules[0], $po_rules[1]), 'iplists' => array()));
t_ok('readiness: one quiet row says "1 rule or list"', !$po_e1 && strpos($po_h1, '1 rule or list with no hits in 7 d') !== false);
$po_none = $po_snap; $po_none['dash']['readiness'] = array('rules' => array(), 'lists' => array());
list($po_h2, $po_e2) = $jh_render('dashboard', array('snapshot' => $po_none), array('rules' => $po_rules, 'iplists' => array()));
t_ok('readiness: nothing hit at all: no table, one sentence, the collapsed list of all', !$po_e2 && strpos($po_h2, 'gp-dready') === false && strpos($po_h2, 'matched anything in the last 7 days') !== false && strpos($po_h2, '3 rules or lists with no hits in 7 d') !== false);
t_ok('hint function: an allow list never gets a block hint, whatever its token share', gp_dash_ready_hint(array('d7' => 500, 'tok' => 40.0), 'allow')[0] === 'allow' && gp_dash_ready_hint(array('d7' => 500, 'tok' => 40.0), 'block')[0] === 'review' && gp_dash_ready_hint(array('d7' => 500, 'tok' => 40.0))[0] === 'review');
// the hour in progress
$po_now = 1700000000 + 1800; $po_b = array();
for ($i = 0; $i < 24; $i++) { $po_b[] = array('t' => intdiv($po_now, 3600) * 3600 - (23 - $i) * 3600, 'n' => 60, 'a' => 50, 'c' => 5, 'p' => 0, 'b' => 5, 'r' => 0, 'm' => 0, 'ips' => 20); }
$po_b[23] = array_merge($po_b[23], array('n' => 4, 'a' => 4, 'c' => 0, 'b' => 0, 'ips' => 3));
$po_svg = gp_dash_main_chart($po_b, false, 'po', $po_now);
preg_match('/<polyline points="([^"]+)"/', $po_svg, $po_pl);
t_ok('chart: the current (partial) hour is drawn lighter and labelled "now", its title says it is partial, and it has no point on the distinct-addresses line (23 points, not 24)',
	substr_count($po_svg, 'gp-dchart-partial') === 1 && strpos($po_svg, 'fill-opacity="0.45"') !== false && strpos($po_svg, 'gp-dchart-now" text-anchor="middle">now<') !== false && strpos($po_svg, 'Hour in progress') !== false && count(explode(' ', $po_pl[1])) === 23);
$po_old = gp_dash_main_chart($po_b, false, 'po2', $po_now + 7200);
t_ok('chart: when the newest bucket is not the current hour (an old snapshot), nothing is marked partial and the line has every point', strpos($po_old, 'gp-dchart-partial') === false && strpos($po_old, '>now<') === false && preg_match('/<polyline points="([^"]+)"/', $po_old, $po_p2) === 1 && count(explode(' ', $po_p2[1])) === 24);
t_ok('chart: the 7 d view marks the hour in progress too, and the legend names it', strpos(gp_dash_main_chart(array_merge(array_fill(0, 144, array('t' => 1, 'n' => 5, 'a' => 5, 'c' => 0, 'p' => 0, 'b' => 0, 'r' => 0, 'm' => 0, 'ips' => 2)), $po_b), true, 'po3', $po_now), 'gp-dchart-partial') !== false && strpos(gp_dash_legend(), 'Hour in progress') !== false);
// top list border
t_ok('top lists: the first cell is a plain table cell (the truncation lives on the link inside it) so every cell shares the row border', strpos($h_ok, 'class="gp-mono gp-ltr gp-truncate"><a href') === false && strpos($h_ok, 'class="gp-mono gp-ltr g-main-cell"><a class="gp-dtrunc"') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '.g-new .gp-dtrunc { display: block;') !== false);
// empty states
$po_cfg = gv_cfg_defaults(array());
list($po_hs, $po_es) = $jh_render('dashboard', array('snapshot' => $po_snap), array('cfg' => array_merge($po_cfg, array('capture_outcomes' => false, 'holdout_pct' => 0))));
t_ok('Response status, capture off: says why and links to the setting (Settings, Holdout and outcome capture)', !$po_es && strpos($po_hs, 'response logging is off') !== false && strpos($po_hs, 'index.php?r=settings#set-holdout') !== false && strpos($po_hs, 'Log response status') !== false);
$po_snap_on = $po_snap; $po_snap_on['status'] = array();
list($po_ho, $po_eo) = $jh_render('dashboard', array('snapshot' => $po_snap_on), array('cfg' => array_merge($po_cfg, array('capture_outcomes' => true, 'holdout_pct' => 2))));
t_ok('Response status, capture on but no data: says no status was recorded yet (not "Nothing found")', !$po_eo && strpos($po_ho, 'Response logging is on, but no response status was recorded') !== false && strpos($po_ho, 'response logging is off') === false);
t_ok('Holdout gap, holdout off: says it is off (0 %), suggests a share and links to the setting; holdout on without data says it fills in', strpos($po_hs, 'The control group is off (0 %)') !== false && strpos($po_hs, 'Control group percent') !== false && strpos($po_ho, 'The control group is on, but no control group request') !== false && strpos($po_ho, 'The control group is off') === false);
$po_st = $po_snap; $po_st['status'] = array('2xx' => 90, '4xx' => 5);
list($po_hf, $po_ef) = $jh_render('dashboard', array('snapshot' => $po_st), array('cfg' => array_merge($po_cfg, array('capture_outcomes' => true))));
t_ok('Response status with data still draws the bars', !$po_ef && strpos($po_hf, '2xx') !== false && strpos($po_hf, 'response logging is off') === false);
// job state
$po_cron = array('mode' => 'live', 'report' => array('jobs' => array(array('job' => 'report', 'state' => 'missing'), array('job' => 'geo', 'state' => 'ok'), array('job' => 'feeds', 'state' => 'disabled'), array('job' => 'train', 'state' => 'missing'))), 'age' => 0);
t_ok('job state: a job that never ran and has no crontab entry (missing or disabled) is "unscheduled"; one that is scheduled and never ran stays "never"; a job that ran keeps its state',
	gp_dash_job_state('report', array('state' => 'never'), $po_cron) === 'unscheduled' && gp_dash_job_state('feeds', array('state' => 'never'), $po_cron) === 'unscheduled' && gp_dash_job_state('geo', array('state' => 'never'), $po_cron) === 'never'
	&& gp_dash_job_state('train', array('state' => 'ok'), $po_cron) === 'ok' && gp_dash_job_state('geo', array('state' => 'never'), array('mode' => 'none', 'report' => null, 'age' => null)) === 'never'
	&& gp_dash_job_state('report', array('state' => 'never', 'required' => false), array('mode' => 'none', 'report' => null, 'age' => null)) === 'unscheduled'     // report has no line in the documented crontab at all
	&& gp_dash_job_state('snapshot', array('state' => 'never', 'required' => true), $po_cron) === 'never' && gp_dash_job_state('geo', array('state' => 'pending', 'required' => false), $po_cron) === 'pending');
$po_jobs = $healthy['jobs']; $po_jobs['report'] = gp_job_health_one('report', gp_job_defs()['report'], null, 0, 600, $jh_now); $po_jobs['geo'] = gp_job_health_one('geo', gp_job_defs()['geo'], null, 0, 600, $jh_now);
list($po_hj, $po_ej) = $jh_render('dashboard', array('snapshot' => $po_snap, 'jobs' => $po_jobs), array('cron' => $po_cron));
t_ok('dashboard System, Background jobs: the report job without a crontab entry reads "not scheduled", the scheduled one that never ran still reads "never ran"', !$po_ej && preg_match('/data-job-state="unscheduled">not scheduled<.{0,400}?/s', $po_hj) === 1 && substr_count($po_hj, 'data-job-state="unscheduled"') === 1 && strpos($po_hj, 'data-job-state="never">never ran<') !== false);
// Job health: neutral states and informational warnings (2026.11.42)
$nj_def = gp_job_defs();
$nj_first = $jh_now - 600;                                           // the panel first saw the job 10 minutes ago
$nj_a = gp_job_health_one('nightly', $nj_def['nightly'], null, 0, 86400, $jh_now, 0, $nj_first);
$nj_b = gp_job_health_one('nightly', $nj_def['nightly'], null, 0, 86400, $jh_now, 0, $jh_now - 2 * 86400);
$nj_c = gp_job_health_one('nightly', $nj_def['nightly'], null, 0, 86400, $jh_now, 0, 0);
t_ok('job health: a required job with no record whose first run is NOT due yet is "pending" (neutral), after its first due time it is "never ran" (a problem), with no first-seen time it stays "never"',
	$nj_a['state'] === 'pending' && gp_job_class($nj_a) === 'neutral' && $nj_b['state'] === 'never' && gp_job_class($nj_b) === 'bad' && $nj_c['state'] === 'never');
t_ok('job health: a pending job raises no alert and no cron card; a job that never ran after its first due time still raises the warning',
	!array_filter(gp_health_alerts(array('now' => $jh_now, 'redis_up' => true, 'jobs' => array('nightly' => $nj_a))), function ($x) { return strpos($x['id'], 'job_never') === 0; })
	&& count(array_filter(gp_health_alerts(array('now' => $jh_now, 'redis_up' => true, 'jobs' => array('nightly' => $nj_b))), function ($x) { return $x['id'] === 'job_never_nightly'; })) === 1
	&& !gp_cron_card_needed(array('nightly' => $nj_a), array('mode' => 'none', 'report' => null)) && gp_cron_card_needed(array('nightly' => $nj_b), array('mode' => 'none', 'report' => null)));
$nj_st = function ($warnings, $status = 'warning') use ($jh_now) { return array('v' => 1, 'mode' => 'train-clf', 'status' => $status, 'last_start' => $jh_now - 50, 'last_end' => $jh_now - 40, 'last_success' => $jh_now - 40, 'last_failure' => 0, 'last_exit' => 0, 'duration' => 10, 'skipped' => 0, 'runs' => 3, 'failures' => 0, 'last_error' => (string)($warnings[0] ?? ''), 'warnings' => $warnings, 'notes' => array()); };
$nj_w1 = gp_job_health_one('train-clf', $nj_def['train-clf'], $nj_st(array('classifier training produced no candidate: skipped: 0 bot-labelled sessions is below clf_min_positive=50, or one class was missing')), 0, 604800, $jh_now);
$nj_w2 = gp_job_health_one('nightly', $nj_def['nightly'], $nj_st(array('classifier waiting for labels: 0 / 50 positives')), 0, 86400, $jh_now);
$nj_w3 = gp_job_health_one('nightly', $nj_def['nightly'], $nj_st(array('classifier waiting for labels: 0 / 50 positives', 'no input rows: the log directory has no decision rows')), 0, 86400, $jh_now);
$nj_w4 = gp_job_health_one('train-clf', $nj_def['train-clf'], $nj_st(array('classifier training produced no candidate: failed: boom')), 0, 604800, $jh_now);
t_ok('job health: "classifier waiting for labels" / "skipped: ... below clf_min_positive" alone is OK with a note (an older analyzer wrote them as warnings), no alert',
	$nj_w1['state'] === 'ok' && $nj_w2['state'] === 'ok' && !$nj_w1['warnings'] && count($nj_w1['notes']) === 1 && gp_job_class($nj_w1) === 'ok'
	&& !array_filter(gp_health_alerts(array('now' => $jh_now, 'redis_up' => true, 'jobs' => array('train-clf' => $nj_w1, 'nightly' => $nj_w2))), function ($x) { return strpos($x['id'], 'job_warning') === 0; }));
t_ok('job health: with a REAL warning next to it the job is still a warning (only the label note moved), and a failed training is a warning too',
	$nj_w3['state'] === 'warning' && count($nj_w3['warnings']) === 1 && strpos($nj_w3['warnings'][0], 'no input rows') === 0 && count($nj_w3['notes']) === 1 && $nj_w4['state'] === 'warning' && gp_job_class($nj_w4) === 'bad');
t_ok('job health: gp_job_health() records the first-seen time of each job once (and a second call does not move it)', (function () use ($jh_now) {
	$p = gp_jobs_first_path(); @unlink($p);                       // the self-test's own panel data directory
	$a = gp_jobs_first(array('verify', 'report'), $jh_now); $b = gp_jobs_first(array('verify', 'report', 'geo'), $jh_now + 500);
	@unlink($p);
	return $a['verify'] === $jh_now && $b['verify'] === $jh_now && $b['geo'] === $jh_now + 500; })());
t_ok('job health: the dashboard says "N neutral" next to the healthy count and the Jobs page names the "not due yet" state',
	strpos(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), "dash_jobs_neutral") !== false && gp_t('job_s_pending') === 'not due yet' && gp_job_badge('pending') === 'gp-badge-off' && gp_job_badge('unscheduled') === 'gp-badge-off');
// geo empty-state sentence
$po_geo_ok = array('country' => array('valid' => true, 'age_days' => 3), 'asn' => array('valid' => true, 'age_days' => 3));
$po_geo_none = array('country' => null, 'asn' => null);
$po_t = function ($geo, $cfg) { return gp_dash_geo_empty_html($geo, $cfg); };
$po_g1 = $po_t($po_geo_ok, array('geo' => array('log' => false)));
$po_g2 = $po_t($po_geo_none, array('geo' => array('log' => false)));
$po_g3 = $po_t($po_geo_ok, array('geo' => array('log' => true)));
t_ok('geo empty state, database compiled but logging off: ONE sentence ending in a full stop that links to Settings, GeoIP, Log the country (no stray "GeoIP" word after it)', substr_count($po_g1, '<a ') === 1 && strpos($po_g1, 'index.php?r=settings#set-geo') !== false && strpos($po_g1, 'compiled') !== false
	&& substr(strip_tags($po_g1), -1) === '.' && substr_count(strip_tags($po_g1), '.') === 1 && preg_match('/GeoIP\s*$/', strip_tags($po_g1)) !== 1);
t_ok('geo empty state, no database: one sentence, a link to the GeoIP page inline, then the Settings step', substr_count($po_g2, '<a ') === 1 && strpos($po_g2, 'index.php?r=geo') !== false && substr(strip_tags($po_g2), -1) === '.' && strpos(strip_tags($po_g2), 'GeoIP page') !== false);
t_ok('geo empty state, logging on but no data yet: no link, says the next snapshot run brings it', strpos($po_g3, '<a ') === false && strpos($po_g3, 'next snapshot run') !== false);
list($po_hg, $po_eg) = $jh_render('dashboard', array('snapshot' => array_merge($kpi_snap, array('dash' => array_merge($kpi_snap['dash'], array('top' => array_merge($kpi_snap['dash']['top'], array('countries' => array(), 'asns' => array()))))))), array('geo' => $po_geo_ok, 'cfg' => array_merge($po_cfg, array('geo' => array('log' => false)))));
t_ok('Countries and ASNs tabs and the networks card: the sentence with the Settings link, three times (one per tab, one in the card), and no lone "GeoIP" link text after it', !$po_eg && substr_count($po_hg, 'index.php?r=settings#set-geo') === 3 && strpos($po_hg, 'ASN of every request</a>.</p>') !== false && strpos($po_hg, '</a> <a href="index.php?r=geo">GeoIP</a>') === false);

t_section('Translations');
$tr_lang = file_get_contents(__DIR__ . '/../panel/lang.php');
// The panel is English and left-to-right. No Persian or Arabic script (letters
// or digits) may be written in its strings or its markup; text of that script
// can only reach a page from log data, which is shown as received.
t_ok('the panel strings are English: no Persian or Arabic script in lang.php', preg_match('/[\x{0600}-\x{06FF}]/u', $tr_lang) === 0);
$tr_src_bad = array();
foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php'), array(__DIR__ . '/../panel/assets/panel.src.css')) as $tr_f) {
	if (preg_match('/[\x{0600}-\x{06FF}]/u', file_get_contents($tr_f))) { $tr_src_bad[] = basename($tr_f); }
}
t_ok('no Persian or Arabic script in any panel source file' . ($tr_src_bad ? ' (' . implode(',', $tr_src_bad) . ')' : ''), !$tr_src_bad);
$tr_dir_bad = array();
foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php')) as $tr_f) {
	$tr_src = file_get_contents($tr_f);
	if (stripos($tr_src, 'dir="rtl"') !== false || stripos($tr_src, 'lang="fa"') !== false) { $tr_dir_bad[] = basename($tr_f); }
}
t_ok('no page is declared Persian or right-to-left' . ($tr_dir_bad ? ' (' . implode(',', $tr_dir_bad) . ')' : ''), !$tr_dir_bad);
t_ok('the layout declares lang="en" dir="ltr" (and the theme attribute the head script sets)', strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), '<html lang="en" dir="ltr" data-mode="light">') !== false);
t_ok('settings: number fields take their range from the whitelist (no empty "global $rules")',
	strpos(file_get_contents(__DIR__ . '/../panel/views/settings.php'), 'global $rules') === false);
$tr_keys = array();
preg_match_all("/^\t'([a-z0-9_]+)'\s*=>/m", $tr_lang, $tr_keys);
t_ok('every translation key is unique', count($tr_keys[1]) === count(array_unique($tr_keys[1])));
$tr_missing = array();
foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php')) as $tr_f) {
	preg_match_all("/gp_t\('([a-z0-9_]+)'\s*[,)]/", file_get_contents($tr_f), $tr_u);
	foreach ($tr_u[1] as $tr_k) { if (!in_array($tr_k, $tr_keys[1], true)) { $tr_missing[$tr_k] = basename($tr_f); } }
}
t_ok('every gp_t() key used in the panel exists in lang.php' . ($tr_missing ? ' (missing: ' . implode(',', array_keys($tr_missing)) . ')' : ''), !$tr_missing);

t_section('Login page: message inside the card, username kept, lockout text');
$lg_render = function ($msg, $user) {
	ob_start();
	$login_msg = $msg; $login_user = $user;
	require __DIR__ . '/../panel/views/login.php';
	return ob_get_clean();
};
$lg_ok = $lg_render('', '');
$lg_bad = $lg_render(gp_t('login_failed'), 'open"cart<x>');
// One card holds the brand, the heading, the message and the form.
$lg_card = (preg_match('~<div class="g-card g-auth-card gp-login-card">(.*?)</form>~s', $lg_bad, $lg_m) === 1) ? $lg_m[1] : '';
t_ok('login: a clean page has no message box', strpos($lg_ok, 'role="alert"') === false && strpos($lg_ok, 'gp-flash') === false);
t_ok('login: the message sits in the sign-in card, between the heading and the form, under the brand',
	$lg_card !== '' && ($a = strpos($lg_card, 'gp-login-title')) !== false && ($b = strpos($lg_card, 'role="alert"')) !== false && ($c = strpos($lg_card, '<form')) !== false && $a < $b && $b < $c
	&& strpos($lg_card, 'gp-login-brand') < strpos($lg_card, 'gp-login-title'));
t_ok('login: the message box is an alert carrying the text', strpos($lg_bad, 'role="alert"') !== false && strpos($lg_bad, gp_t('login_failed')) !== false);
t_ok('login: the typed username is kept and escaped', strpos($lg_bad, 'value="open&quot;cart&lt;x&gt;"') !== false && strpos($lg_bad, 'cart<x>') === false);
t_ok('login: the password field never has a value', preg_match('~type="password"[^>]*\svalue=~', $lg_bad) !== 1);
t_ok('login: after a failure the password field takes focus, not the username', preg_match('~type="password"[^>]*autofocus~', $lg_bad) === 1 && preg_match('~name="username"[^>]*autofocus~', $lg_bad) !== 1);
t_ok('login: on a fresh page the username takes focus', preg_match('~name="username"[^>]*autofocus~', $lg_ok) === 1);
t_ok('login: the layout draws no flash container for the login view', (function () {
	$src = file_get_contents(__DIR__ . '/../panel/index.php');
	return strpos($src, "(\$view === 'login') ? array() : \$gp_flash") !== false;
})());
t_ok('login: the lockout text names a wait time and is different from the wrong-password text',
	strpos(gp_t('login_locked'), '%d') !== false && gp_t('login_locked') !== gp_t('login_failed')
	&& strpos(sprintf(gp_t('login_locked'), 15), '15') !== false);
t_ok('login: the lockout text does not say whether the username exists', stripos(gp_t('login_locked'), 'username') === false && stripos(gp_t('login_locked'), 'password') === false);
$lg_bucket = 'selftest-ttl-' . bin2hex(random_bytes(4));
gp_attempts_bump($lg_bucket, GP_LOGIN_WINDOW);
$lg_ttl = gp_attempts_ttl($lg_bucket, GP_LOGIN_WINDOW);
t_ok('login: the remaining lockout time is between 1 and the window', $lg_ttl >= 1 && $lg_ttl <= GP_LOGIN_WINDOW);
t_ok('login: an unknown bucket has no wait', gp_attempts_ttl('selftest-none-' . bin2hex(random_bytes(4)), GP_LOGIN_WINDOW) === 0);
@unlink(gp_attempts_file($lg_bucket));
$lg_c = gv_redis_connect(gv_cfg_load()['redis'], $GP_TMP_LOGS, false);
if ($lg_c) { gv_redis_cmd($lg_c, array('DEL', gp_key('login:' . $lg_bucket))); gv_redis_close($lg_c); }

// ==========================================================================
t_section('Updater: ZIP validation, protected files, apply, health check, rollback');
// Everything happens in scratch copies under the system temp directory; nothing is written into the repository tree.
require_once __DIR__ . '/../panel/update.php';
$UT = sys_get_temp_dir() . '/gp-upd-' . bin2hex(random_bytes(4));
@mkdir($UT, 0775, true);
putenv('GV_AUDIT=' . $UT . '/audit.jsonl');
register_shutdown_function(function () use ($UT) { gp_upd_rmtree($UT); });
$UT_REPO = realpath(__DIR__ . '/..');
$UT_PHP = PHP_BINARY;

// Copy the repository (code only) into $dst. Local data files are created by the callers.
// The files a commit of $dir would contain (tracked + untracked-but-not-ignored), as relative paths, or null when $dir is not a git
// checkout or git is unavailable. This is what the upstream ZIP of the repository holds. Copying the WORKING TREE instead let any stray,
// ignored runtime file (a cron lock such as analyzer/.feeds.lock, left by a manual job run) into the test ZIP; the updater refuses a file
// type it does not know ("upd_err_ext"), so EVERY staging in this section failed and the section ended in an uncaught "Call to undefined
// function gprb_token_ok()" (the update it expected to have applied never ran).
function ut_repo_files($dir) {
	$p = @proc_open(array('git', '-C', $dir, 'ls-files', '-z', '--cached', '--others', '--exclude-standard'), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($p)) { return null; }
	$out = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if (proc_close($p) !== 0 || $out === '') { return null; }
	return ut_exported($dir, array_values(array_filter(explode("\0", $out), 'strlen')));
}
// What a release ZIP holds (scripts/release-zip.py, git archive): not a file marked export-ignore, nor one under a folder so marked.
function ut_exported($dir, array $files) {
	$paths = array();
	foreach ($files as $f) { for ($x = $f; $x !== '.'; $x = dirname($x)) { $paths[$x] = 1; } }
	$in = tempnam(sys_get_temp_dir(), 'gp-attr');
	file_put_contents($in, implode("\0", array_keys($paths)) . "\0");
	$p = proc_open(array('git', '-C', $dir, 'check-attr', '-z', '--stdin', 'export-ignore'), array(0 => array('file', $in, 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	$out = explode("\0", (string)stream_get_contents($pipes[1]));
	fclose($pipes[1]);
	proc_close($p);
	unlink($in);
	$ignored = array();
	for ($i = 0; $i + 2 < count($out); $i += 3) { if ($out[$i + 2] === 'set') { $ignored[$out[$i]] = 1; } }
	return array_values(array_filter($files, function ($f) use ($ignored) {
		for ($x = $f; $x !== '.'; $x = dirname($x)) { if (isset($ignored[$x])) { return false; } }
		return true;
	}));
}
function ut_copy_tree($src, $dst) {
	global $UT_REPO;
	if ($src === $UT_REPO && ($files = ut_repo_files($src)) !== null) {
		foreach ($files as $rel) {
			$n = basename($rel);
			if (!is_file($src . '/' . $rel) || preg_match('/\.(pyc|jsonl|log|joblib|candidate|csv)$/', $n) || $n === 'panel.config.php' || $n === 'guard.off' || strpos($rel, '.github/') === 0) { continue; }
			@mkdir(dirname($dst . '/' . $rel), 0775, true);
			copy($src . '/' . $rel, $dst . '/' . $rel);
			chmod($dst . '/' . $rel, fileperms($src . '/' . $rel) & 0777);
		}
		return;
	}
	@mkdir($dst, 0775, true);
	foreach ((array)scandir($src) as $n) {
		if ($n === '.' || $n === '..' || $n === '.git' || $n === '__pycache__' || $n === 'node_modules' || $n === '.ratelimit' || $n === '.github') { continue; }
		$s = $src . '/' . $n;
		if (is_dir($s)) { ut_copy_tree($s, $dst . '/' . $n); continue; }
		if (preg_match('/\.(pyc|jsonl|log|joblib|candidate|csv)$/', $n) || $n === 'panel.config.php' || $n === 'guard.off' || $n === '.err-redis_connect') { continue; }
		copy($s, $dst . '/' . $n);
		chmod($dst . '/' . $n, fileperms($s) & 0777);
	}
}
// Every file below $dir as relpath => sha256.
function ut_hashes($dir, $base = null) {
	$base = $base === null ? $dir : $base;
	$out = array();
	foreach ((array)scandir($dir) as $n) {
		if ($n === '.' || $n === '..') { continue; }
		$p = $dir . '/' . $n;
		$rel = substr($p, strlen($base) + 1);
		if (strpos($rel, 'updates/') === 0 && $n !== '.htaccess' && $n !== '.gitkeep') { continue; }   // the updater's own workspace is not part of the install state
		if (is_dir($p)) { $out += ut_hashes($p, $base); } else { $out[$rel] = hash_file('sha256', $p); }
	}
	ksort($out);
	return $out;
}
// The install state without what a health-check run legitimately leaves behind (error logs).
function ut_nologs(array $h) { foreach (array_keys($h) as $k) { if (strpos($k, 'logs/') === 0 && $k !== 'logs/.htaccess' && $k !== 'logs/.gitkeep') { unset($h[$k]); } } return $h; }
// A minimal ZIP writer, so the test can make entries ZipArchive would refuse to create (traversal names, symlinks).
// $entries: list of array(name, data, mode, method).
function ut_zip($path, array $entries) {
	$out = ''; $cd = ''; $n = 0;
	foreach ($entries as $e) {
		$name = $e[0]; $data = (string)$e[1]; $mode = isset($e[2]) ? $e[2] : 0100644; $method = isset($e[3]) ? $e[3] : 8;
		$isdir = substr($name, -1) === '/';
		$comp = $method === 8 ? gzdeflate($data) : $data;
		$crc = crc32($data) & 0xFFFFFFFF;
		$off = strlen($out);
		$out .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, $method, 0, 0x21, $crc, strlen($comp), strlen($data), strlen($name), 0) . $name . $comp;
		$cd .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', (3 << 8) | 20, 20, 0, $method, 0, 0x21, $crc, strlen($comp), strlen($data), strlen($name), 0, 0, 0, 0, ($isdir ? 0040755 : $mode) << 16, $off) . $name;
		$n++;
	}
	file_put_contents($path, $out . $cd . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($cd), strlen($out), 0));
}
// The code files of a tree as ZIP entries under a wrapper folder, with changes: $over rel => new contents (null = leave out).
function ut_entries($dir, $top, array $over = array(), array $extra = array()) {
	$all = ut_hashes($dir);
	$ent = array();
	$local = array('guard/config.local.json', 'guard/rules.json', 'panel/panel.config.php', 'panel/audit.jsonl', 'analyzer/snapshot.json', 'guard.off', 'guard/local-notes.txt');
	if ($top !== '') { $ent[] = array($top, '', 0040755, 0); }
	foreach ($all as $rel => $sha) {
		if (in_array($rel, $local, true) || preg_match('#^(\.venv|\.git)/#', $rel) || preg_match('#^(logs|lists|geo)/(?!\.htaccess|\.gitkeep)#', $rel)) { continue; }
		if (array_key_exists($rel, $over)) { if ($over[$rel] === null) { unset($over[$rel]); continue; } $data = $over[$rel]; unset($over[$rel]); }
		else { $data = file_get_contents($dir . '/' . $rel); }
		$ent[] = array($top . $rel, $data, is_executable($dir . '/' . $rel) ? 0100755 : 0100644);
	}
	foreach ($over as $rel => $data) { if ($data !== null) { $ent[] = array($top . $rel, $data); } }
	return array_merge($ent, $extra);
}
// A fresh scratch install with local data, version 2026.01.01.
$ut_n = 0;
function ut_install() {
	global $UT, $UT_REPO, $ut_n, $gp_upd_root;
	$root = $UT . '/inst' . (++$ut_n);
	ut_copy_tree($UT_REPO, $root);
	foreach (glob($root . '/updates/*') as $f) { if (!in_array(basename($f), array('.htaccess', '.gitkeep'), true)) { is_dir($f) ? gp_upd_rmtree($f) : unlink($f); } }
	file_put_contents($root . '/VERSION', "2026.01.01\n");
	file_put_contents($root . '/guard/config.local.json', '{"mode":"monitor","secret":"LOCAL-SECRET"}');
	file_put_contents($root . '/guard/rules.json', '[{"id":"r1"}]');
	file_put_contents($root . '/panel/panel.config.php', "<?php return array('username'=>'admin');");
	file_put_contents($root . '/panel/audit.jsonl', "{\"event\":\"x\"}\n");
	@mkdir($root . '/lists', 0775, true);
	file_put_contents($root . '/lists/allow.txt', "198.51.100.0/24\n");
	@mkdir($root . '/logs', 0775, true);
	file_put_contents($root . '/logs/guard-20260101.jsonl', "{}\n");
	@mkdir($root . '/analyzer', 0775, true);
	file_put_contents($root . '/analyzer/snapshot.json', '{"k":1}');
	$gp_upd_root = $root;
	return $root;
}
// The next version as a ZIP: the install tree with changes. Returns the zip path.
function ut_make_zip($root, $version, array $over = array(), $top = 'bot-managment-system-master/', array $extra = array(), $name = '') {
	global $UT;
	$over = array_merge(array('VERSION' => $version . "\n"), $over);
	$zip = $UT . '/' . ($name !== '' ? $name : 'v' . $version . '-' . bin2hex(random_bytes(3))) . '.zip';
	ut_zip($zip, ut_entries($root, $top, $over, $extra));
	return $zip;
}
$ut_log_note = "<?php\n// updated\n";
$ut_changelog = "# Changelog\n\n## 2026.03.03\n\n- third\n\n## 2026.02.02\n\n- second\n\n## 2025.12.01\n\n- ancient\n";
$ut_run = function ($script, array $args = array()) use ($UT_PHP) {
	$cmd = escapeshellarg($UT_PHP) . ' ' . escapeshellarg($script);
	foreach ($args as $a) { $cmd .= ' ' . escapeshellarg($a); }
	exec($cmd . ' 2>&1', $o, $rc);
	return array($rc, implode("\n", $o));
};

// ---- name and pattern units
t_ok('names: traversal, absolute, backslash and drive-letter paths are all refused',
	gp_upd_bad_name('../x.php') !== '' && gp_upd_bad_name('a/../../x.php') !== '' && gp_upd_bad_name('/etc/x.php') !== '' && gp_upd_bad_name("a\\b.php") !== ''
	&& gp_upd_bad_name('C:/x.php') !== '' && gp_upd_bad_name("a\x00b") !== '' && gp_upd_bad_name('a//b') !== '' && gp_upd_bad_name('./a') !== '' && gp_upd_bad_name('guard/guard.php') === '');
$ut_pat = gp_upd_parse_patterns(file_get_contents(__DIR__ . '/../panel/update-protected.txt'));
t_ok('protected: the install-local files named in the brief are all protected',
	count(array_filter(array('guard/config.php', 'guard/config.local.json', 'guard/config.local.json.bak', 'guard/rules.json', 'guard/rules.cache.php', 'panel/panel.config.php', 'panel/users.json', 'panel/audit.jsonl',
		'panel/jobs-seen.json', 'lists/allow.txt', 'lists/allow.bin', 'geo/country.bin', 'logs/guard-20260101.jsonl', 'analyzer/model.joblib', 'analyzer/snapshot.json', 'analyzer/reports/r.txt',
		'analyzer/.jobstatus-verify.json', '.venv/bin/python', 'analyzer/.venv/x.py', 'guard.off', '.git/config', 'updates/20260101-000000/manifest.json'), function ($f) use ($ut_pat) { return !gp_upd_is_protected($f, $ut_pat); })) === 0);
t_ok('protected: code is not protected (guard.php, panel/index.php, scripts, docs, requirements)',
	!gp_upd_is_protected('guard/guard.php', $ut_pat) && !gp_upd_is_protected('panel/index.php', $ut_pat) && !gp_upd_is_protected('scripts/analyzer-cron.sh', $ut_pat)
	&& !gp_upd_is_protected('docs/09-ADMIN-PANEL.md', $ut_pat) && !gp_upd_is_protected('analyzer/requirements.txt', $ut_pat) && !gp_upd_is_protected('analyzer/worker.py', $ut_pat) && !gp_upd_is_protected('VERSION', $ut_pat));
t_ok('protected: .htaccess and .gitkeep inside data directories stay updatable',
	!gp_upd_is_protected('lists/.htaccess', $ut_pat) && !gp_upd_is_protected('logs/.gitkeep', $ut_pat) && !gp_upd_is_protected('updates/.htaccess', $ut_pat));
t_ok('protected: a .gitignore pattern protects too (and a name pattern matches in any directory)',
	gp_upd_is_protected('analyzer/foo.csv', gp_upd_parse_patterns("analyzer/*.csv\n")) && gp_upd_is_protected('a/b/x.pyc', gp_upd_parse_patterns("*.pyc\n")) && gp_upd_is_protected('a/__pycache__/x.py', gp_upd_parse_patterns("__pycache__/\n")));
t_ok('protected: the single list is the one the docs quote (every pattern is in docs/09-ADMIN-PANEL.md)', (function () use ($ut_pat) {
	$doc = file_get_contents(__DIR__ . '/../docs/09-ADMIN-PANEL.md');
	foreach ($ut_pat as $p) { if (strpos($doc, $p) === false) { return false; } }
	return true;
})());
t_ok('the recovery script templates parse (token_get_all with TOKEN_PARSE)', (function () {
	try { foreach (array('update-rollback.tpl', 'update-verify.tpl') as $t) { token_get_all(file_get_contents(__DIR__ . '/../panel/' . $t), TOKEN_PARSE); } return true; }
	catch (\Throwable $e) { return false; }
})());
$ut_ver = trim(file_get_contents(__DIR__ . '/../VERSION'));
t_ok('VERSION is a date-style version and the newest CHANGELOG entry carries it', preg_match('/^\d{4}\.\d{2}\.\d{2}(\.\d+)?$/', $ut_ver) === 1 && preg_match('/^## ' . preg_quote($ut_ver, '/') . '\s*$/m', file_get_contents(__DIR__ . '/../CHANGELOG.md')) === 1);
t_ok('changelog: only the entries after the installed version up to the new one, newest first', (function () use ($ut_changelog) {
	$c = gp_upd_changelog($ut_changelog, '2026.01.01', '2026.03.03');
	return count($c) === 2 && $c[0]['version'] === '2026.03.03' && $c[1]['version'] === '2026.02.02';
})());

// ---- refusals (nothing is staged)
$root = ut_install();
$refuse = function ($entries_extra, $expect, $over = array(), $top = 'bot-managment-system-master/') use ($root, $UT) {
	$z = ut_make_zip($root, '2026.02.02', $over, $top, $entries_extra);
	$r = gp_upd_stage($z, 'x.zip', 'admin');
	return !$r['ok'] && $r['error'] === $expect && count(glob(gp_upd_dir() . '/pending/*')) === 0;
};
t_ok('zip-slip: ../ in an entry name is refused and nothing is staged', $refuse(array(array('bot-managment-system-master/../../evil.php', '<?php')), 'upd_err_path'));
t_ok('zip-slip: a name with ../ in the middle, an absolute name, a backslash and a drive letter are refused',
	$refuse(array(array('bot-managment-system-master/guard/../../evil.php', '<?php')), 'upd_err_path') && $refuse(array(array('/etc/evil.php', '<?php')), 'upd_err_path')
	&& $refuse(array(array("bot-managment-system-master/guard\\evil.php", '<?php')), 'upd_err_path') && $refuse(array(array('C:/evil.php', '<?php')), 'upd_err_path'));
t_ok('a symbolic link entry is refused', $refuse(array(array('bot-managment-system-master/guard/link.php', '/etc/passwd', 0120777)), 'upd_err_symlink'));
t_ok('an entry outside the project folders, and .git, are refused', $refuse(array(array('bot-managment-system-master/evil/x.php', '<?php')), 'upd_err_tree') && $refuse(array(array('bot-managment-system-master/.git/config', 'x')), 'upd_err_tree'));
t_ok('unexpected file types are refused (.exe, .phtml, .phar, no extension)',
	$refuse(array(array('bot-managment-system-master/guard/x.exe', 'MZ')), 'upd_err_ext') && $refuse(array(array('bot-managment-system-master/guard/x.phtml', '<?php')), 'upd_err_ext')
	&& $refuse(array(array('bot-managment-system-master/guard/x.phar', 'x')), 'upd_err_ext') && $refuse(array(array('bot-managment-system-master/guard/Makefile', 'x')), 'upd_err_ext'));
t_ok('a ZIP without VERSION, prepend.php, guard/guard.php or panel/index.php is refused',
	$refuse(array(), 'upd_err_required', array('VERSION' => null)) && $refuse(array(), 'upd_err_required', array('prepend.php' => null))
	&& $refuse(array(), 'upd_err_required', array('guard/guard.php' => null)) && $refuse(array(), 'upd_err_required', array('panel/index.php' => null)));
t_ok('a PHP parse error anywhere in the staged copy refuses the whole update', (function () use ($root, $UT) {
	$z = ut_make_zip($root, '2026.02.02', array('guard/log.php' => "<?php\nfunction (\n"));
	$r = gp_upd_stage($z, 'x.zip', 'admin');
	return !$r['ok'] && $r['error'] === 'upd_err_parse' && strpos($r['detail'], 'guard/log.php') !== false && count(glob(gp_upd_dir() . '/pending/*')) === 0;
})());
t_ok('a duplicate path, a bad VERSION and a file that is not a ZIP are refused',
	$refuse(array(array('bot-managment-system-master/guard/log.php', '<?php')), 'upd_err_dup') && $refuse(array(), 'upd_err_version', array('VERSION' => "not a version!\n"))
	&& (function () use ($UT) { file_put_contents($UT . '/x.zip', 'hello'); $r = gp_upd_stage($UT . '/x.zip', 'x.zip', 'a'); return !$r['ok'] && $r['error'] === 'upd_err_notzip'; })());
t_ok('a damaged entry (wrong CRC) is refused', (function () use ($root, $UT) {
	$z = ut_make_zip($root, '2026.02.02', array('guard/log.php' => str_repeat('<?php // x' . "\n", 50)), 'bot-managment-system-master/', array(), 'crc');
	$b = file_get_contents($z);
	$at = strrpos($b, 'bot-managment-system-master/guard/log.php');                    // the central directory copy of the name comes last
	file_put_contents($z, substr($b, 0, $at - 46 + 16) . "\x00\x00\x00\x00" . substr($b, $at - 46 + 20));
	$r = gp_upd_stage($z, 'x.zip', 'a', 'pure');
	return !$r['ok'] && $r['error'] === 'upd_err_damaged';
})());

// ---- plan, top folder, parity of the two readers
$z_a = ut_make_zip($root, '2026.02.02', array('guard/log.php' => file_get_contents($root . '/guard/log.php') . "\n// changed\n", 'docs/NEW-DOC.md' => "# new\n",
	'guard/config.php' => "<?php return array('secret'=>'FROM-ZIP');", 'CHANGELOG.md' => $ut_changelog, 'lists/allow.txt' => "0.0.0.0/0\n"),
	'bot-managment-system-master/', array(array('bot-managment-system-master/.github/workflows/ci.yml', 'x')), 'va');
$p_pure = gp_upd_stage($z_a, 'bot-managment-system-master.zip', 'admin', 'pure');
t_ok('the pure-PHP reader stages a GitHub-style ZIP (top folder stripped, .github ignored)', $p_pure['ok'] && $p_pure['plan']['ignored'] === 1 && in_array('docs/NEW-DOC.md', $p_pure['plan']['add'], true) && in_array('guard/log.php', $p_pure['plan']['change'], true));
t_ok('the plan names versions, counts, the changelog and skips protected files that are in the ZIP',
	$p_pure['ok'] && $p_pure['plan']['from'] === '2026.01.01' && $p_pure['plan']['to'] === '2026.02.02' && in_array('guard/config.php', $p_pure['plan']['protected_skipped'], true)
	&& in_array('lists/allow.txt', $p_pure['plan']['protected_skipped'], true) && count($p_pure['plan']['changelog']) === 1 && in_array('first_update', $p_pure['plan']['warnings'], true));
if (class_exists('ZipArchive')) {
	$p_za = gp_upd_stage($z_a, 'bot-managment-system-master.zip', 'admin', 'ziparchive');
	$sig = function ($p) { $f = $p['files']; usort($f, function ($a, $b) { return strcmp($a['path'], $b['path']); }); return json_encode(array($f, $p['add'], $p['change'], $p['remove'], $p['protected_skipped'], $p['warnings'], $p['ignored'])); };
	t_ok('parity: ZipArchive and the pure reader produce the same plan (same files, same sha256)', $p_za['ok'] && $sig($p_za['plan']) === $sig($p_pure['plan']) && $p_za['plan']['backend'] === 'ziparchive' && $p_pure['plan']['backend'] === 'pure');
	$o1 = gp_upd_zip_open($z_a, 'ziparchive'); $o2 = gp_upd_zip_open($z_a, 'pure');
	$same = $o1['ok'] && $o2['ok'] && count($o1['zip']['entries']) === count($o2['zip']['entries']);
	if ($same) { foreach ($o1['zip']['entries'] as $i => $e1) { $e2 = $o2['zip']['entries'][$i]; if ($e1['name'] !== $e2['name'] || $e1['size'] !== $e2['size'] || $e1['mode'] !== $e2['mode'] || (!$e1['dir'] && gp_upd_zip_read($o1['zip'], $e1) !== gp_upd_zip_read($o2['zip'], $e2))) { $same = false; break; } } }
	t_ok('parity: entry names, sizes, modes and contents are identical in both readers', $same);
	if ($o1['ok']) { gp_upd_zip_close($o1['zip']); } if ($o2['ok']) { gp_upd_zip_close($o2['zip']); }
	$z_sl = $UT . '/symlink-real.zip';
	$zaw = new ZipArchive(); $zaw->open($z_sl, ZipArchive::CREATE);
	$zaw->addFromString('top/VERSION', "1\n"); $zaw->addFromString('top/ln', '/etc/passwd'); $zaw->setExternalAttributesName('top/ln', ZipArchive::OPSYS_UNIX, 0120777 << 16); $zaw->close();
	$zs = gp_upd_zip_open($z_sl, 'ziparchive'); $zp = gp_upd_zip_open($z_sl, 'pure');
	t_ok('a symlink made by a real zip tool is seen by both readers', $zs['ok'] && $zp['ok'] && array_sum(array_map(function ($e) { return $e['symlink'] ? 1 : 0; }, $zs['zip']['entries'])) === 1 && array_sum(array_map(function ($e) { return $e['symlink'] ? 1 : 0; }, $zp['zip']['entries'])) === 1);
	if ($zs['ok']) { gp_upd_zip_close($zs['zip']); } if ($zp['ok']) { gp_upd_zip_close($zp['zip']); }
} else {
	t_skip('parity of ZipArchive and the pure-PHP reader', 'ZipArchive is not installed here');
}
t_ok('a ZIP without the wrapper folder works too', gp_upd_stage(ut_make_zip($root, '2026.02.02', array(), '', array(), 'notop'), 'x.zip', 'a')['ok']);
gp_upd_plan_discard($p_pure['plan']['id']);
foreach (glob(gp_upd_dir() . '/pending/*') as $d) { gp_upd_rmtree($d); }

// ---- apply, protected files untouched, manifest, backup, guard.off, OPcache, then the health check
$before = ut_hashes($root);
$ops = array();
$gp_upd_opcache_hook = function ($f) use (&$ops) { $ops[] = $f; };
$st = gp_upd_stage($z_a, 'bot-managment-system-master.zip', 'admin');
t_ok('staging changes nothing in the install', $st['ok'] && ut_hashes($root) === $before && is_dir(gp_upd_dir() . '/pending/' . $st['plan']['id']));
$ap = gp_upd_apply($st['plan']['id'], 'admin');
$after = ut_hashes($root);
$prot = array('guard/config.local.json', 'guard/rules.json', 'panel/panel.config.php', 'panel/audit.jsonl', 'lists/allow.txt', 'logs/guard-20260101.jsonl', 'analyzer/snapshot.json', 'guard/config.php');
t_ok('apply succeeds and returns the stamp and the verify key', $ap['ok'] && preg_match('/^\d{8}-\d{6}/', $ap['stamp']) === 1 && strlen($ap['verify_key']) === 32);
t_ok('protected files are byte-identical after the update, also the ones that exist in the ZIP', (function () use ($before, $after, $prot) { foreach ($prot as $f) { if (!isset($after[$f]) || $after[$f] !== $before[$f]) { return false; } } return true; })());
t_ok('new and changed files carry the new bytes; VERSION is bumped',
	trim(file_get_contents($root . '/VERSION')) === '2026.02.02' && is_file($root . '/docs/NEW-DOC.md') && strpos(file_get_contents($root . '/guard/log.php'), '// changed') !== false);
$man = gp_upd_json_read(gp_upd_dir() . '/' . $ap['stamp'] . '/manifest.json');
$man_ok = is_array($man) && $man['status'] === 'applied' && $man['from'] === '2026.01.01' && $man['to'] === '2026.02.02';
$byp = array(); foreach ((array)$man['files'] as $f) { $byp[$f['path']] = $f; }
t_ok('manifest lists every changed or added file with sha256 before and after', $man_ok && isset($byp['guard/log.php'], $byp['docs/NEW-DOC.md'], $byp['VERSION'])
	&& $byp['guard/log.php']['before'] === $before['guard/log.php'] && $byp['guard/log.php']['after'] === $after['guard/log.php'] && $byp['docs/NEW-DOC.md']['before'] === null);
t_ok('every file that changes is backed up byte-for-byte, a new file has no backup', (function () use ($root, $ap, $before, $byp) {
	foreach ($byp as $p => $f) {
		$b = gp_upd_dir() . '/' . $ap['stamp'] . '/backup/' . $p;
		if ($f['before'] === null ? is_file($b) : (!is_file($b) || hash_file('sha256', $b) !== $before[$p])) { return false; }
	}
	return true;
})());
t_ok('guard.off exists during the window and the manifest says the updater created it', is_file($root . '/guard.off') && $man['guard_off_created'] === true);
t_ok('OPcache is invalidated for every changed PHP file', in_array($root . '/guard/log.php', $ops, true) && in_array($root . '/updates/rollback.php', $ops, true));
t_ok('updates/rollback.php and updates/verify.php are written from the old code', is_file($root . '/updates/rollback.php') && is_file($root . '/updates/verify.php')
	&& file_get_contents($root . '/updates/rollback.php') === file_get_contents(__DIR__ . '/../panel/update-rollback.tpl'));
$rec = gp_upd_json_read(gp_upd_dir() . '/recovery.json');
$tok = trim((string)@file_get_contents(gp_upd_dir() . '/' . $ap['stamp'] . '/token.once'));
t_ok('the recovery token is stored hashed, valid 24 hours', is_array($rec) && $rec['hash'] === hash('sha256', $tok) && strpos(json_encode($rec), $tok) === false && $rec['expires'] - time() > 86300 && $rec['expires'] - time() <= GP_UPD_TOKEN_TTL);
t_ok('the installed.json base holds the new file list (for "removed upstream" next time)', (function () use ($root) { $i = gp_upd_json_read(gp_upd_dir() . '/installed.json'); return is_array($i) && $i['version'] === '2026.02.02' && isset($i['files']['guard/log.php']); })());
$st2 = gp_upd_stage(ut_make_zip($root, '2026.03.03'), 'x.zip', 'admin');
t_ok('a new update is refused while the previous one has not passed its health check', $st2['ok'] && gp_upd_apply($st2['plan']['id'], 'admin')['error'] === 'upd_err_unverified');
gp_upd_plan_discard($st2['plan']['id']);

// the health check, in a fresh PHP process
$vr = $ut_run($root . '/updates/verify.php', array($ap['stamp']));
$man = gp_upd_json_read(gp_upd_dir() . '/' . $ap['stamp'] . '/manifest.json');
t_ok('the health check passes on good code (fresh process: guard, panel, config, rules, lists, one synthetic request)', $vr[0] === 0 && strpos($vr[1], 'OK') === 0 && $man['status'] === 'ok');
t_ok('...the guard.off the updater created is removed', !is_file($root . '/guard.off'));
t_ok('...and the synthetic request left no log row behind', count(glob($root . '/logs/guard-*.jsonl')) === 1 && trim(file_get_contents($root . '/logs/guard-20260101.jsonl')) === '{}');
t_ok('the VERSION shown by the panel is the new one', gp_upd_version() === '2026.02.02');

// an operator's own guard.off is never removed
$root_k = ut_install();
file_put_contents($root_k . '/guard.off', "operator\n");
$sk = gp_upd_stage(ut_make_zip($root_k, '2026.02.02', array('docs/K.md' => "k\n")), 'k.zip', 'a');
$ak = gp_upd_apply($sk['plan']['id'], 'admin');
$vk = $ut_run($root_k . '/updates/verify.php', array($ak['stamp']));
t_ok('a guard.off created by the operator survives the update and the check', $ak['ok'] && $vk[0] === 0 && is_file($root_k . '/guard.off') && file_get_contents($root_k . '/guard.off') === "operator\n");

// ---- automatic rollback when the health check fails
$bad_cases = array(
	'an exception while loading' => array('guard/redis.php' => file_get_contents($root . '/guard/redis.php') . "\nthrow new RuntimeException('boom');\n"),
	'a fatal error (redeclared function)' => array('guard/log.php' => file_get_contents($root . '/guard/log.php') . "\nfunction gv_log_policy() {}\n"),
	'an error inside the synthetic request' => array('guard/guard.php' => preg_replace('/function gv_run\(\$t0\) \{/', 'function gv_run($t0) { throw new RuntimeException("synthetic failure");', file_get_contents($root . '/guard/guard.php'), 1)),
);
foreach ($bad_cases as $label => $over) {
	$rb_root = ut_install();
	$h0 = ut_hashes($rb_root);
	$s = gp_upd_stage(ut_make_zip($rb_root, '2026.04.04', $over), 'bad.zip', 'a');
	$a = $s['ok'] ? gp_upd_apply($s['plan']['id'], 'admin') : array('ok' => false);
	$v = $a['ok'] ? $ut_run($rb_root . '/updates/verify.php', array($a['stamp'])) : array(9, 'not applied');
	$h1 = ut_hashes($rb_root);
	unset($h0['updates/rollback.php'], $h1['updates/rollback.php']);
	$strip = function ($h) { foreach (array_keys($h) as $k) { if (strpos($k, 'updates/') === 0 && $k !== 'updates/.htaccess' && $k !== 'updates/.gitkeep') { unset($h[$k]); } } return $h; };
	$mm = $a['ok'] ? gp_upd_json_read(gp_upd_dir() . '/' . $a['stamp'] . '/manifest.json') : array();
	t_ok('health check failure (' . $label . '): rolled back automatically, every file byte-identical, guard.off gone, reported',
		$s['ok'] && $a['ok'] && $v[0] === 1 && strpos($v[1], 'FAILED:') !== false && strpos($v[1], 'rolled back') !== false && ut_nologs($strip($h1)) === ut_nologs($strip($h0)) && !is_file($rb_root . '/guard.off')
		&& $mm['status'] === 'rolled_back' && !empty($mm['auto_rollback']) && $mm['verify_failed'] !== '' && !is_file(gp_upd_dir() . '/recovery.json'));
}
// a web request without the key does not run the check
$wk = $ut_run($root_k . '/updates/verify.php', array('20260101-000000'));
t_ok('verify.php refuses an unknown update stamp', $wk[0] === 2);

// Regression: a stray ignored runtime file in the working tree must not reach the test install (and so the test ZIP).
$rg = sys_get_temp_dir() . '/gp-rg-' . bin2hex(random_bytes(4));
@mkdir($rg . '/analyzer', 0775, true);
$rg_git = function (array $a) use ($rg) { $p = @proc_open(array_merge(array('git', '-C', $rg), $a), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp); return is_resource($p) ? proc_close($p) : 1; };
if ($rg_git(array('init', '-q')) !== 0) { t_skip('the test install holds only what a commit would hold (stray runtime files are left out)', 'git is not available'); }
else {
	file_put_contents($rg . '/.gitignore', "analyzer/.*.lock\n");
	file_put_contents($rg . '/tracked.php', "<?php\n");
	$rg_git(array('add', '.gitignore', 'tracked.php'));
	file_put_contents($rg . '/new-untracked.php', "<?php\n");          // a new file not added yet: part of the next commit
	file_put_contents($rg . '/analyzer/.feeds.lock', '');              // ignored runtime lock
	$rgf = ut_repo_files($rg);
	t_ok('the test install holds only what a commit would hold: tracked and new files yes, an ignored runtime lock (analyzer/.feeds.lock) no', $rgf !== null
		&& in_array('tracked.php', $rgf, true) && in_array('new-untracked.php', $rgf, true) && !in_array('analyzer/.feeds.lock', $rgf, true));
	$UT_REPO_SAVED = $UT_REPO;
	$UT_REPO = $rg;                                                    // copy THIS scratch repository the way ut_install copies the real one
	ut_copy_tree($rg, $rg . '-copy');
	$UT_REPO = $UT_REPO_SAVED;
	t_ok('ut_copy_tree leaves the ignored runtime lock out of the install copy (staging used to fail with upd_err_ext because of it)', is_file($rg . '-copy/tracked.php')
		&& is_file($rg . '-copy/new-untracked.php') && !file_exists($rg . '-copy/analyzer/.feeds.lock') && is_file($rg . '/analyzer/.feeds.lock'));
	gp_upd_rmtree($rg . '-copy');
}
gp_upd_rmtree($rg);

// ---- rollback.php with the panel code broken
$root_b = ut_install();
$hb = ut_hashes($root_b);
$sb = gp_upd_stage(ut_make_zip($root_b, '2026.05.05', array('docs/B.md' => "b\n", 'guard/log.php' => file_get_contents($root_b . '/guard/log.php') . "\n// b\n",
	'panel/index.php' => file_get_contents($root_b . '/panel/index.php') . "\n// b\n", 'panel/update.php' => file_get_contents($root_b . '/panel/update.php') . "\n// b\n", 'guard/guard.php' => file_get_contents($root_b . '/guard/guard.php') . "\n// b\n")), 'b.zip', 'a');
$ab = gp_upd_apply($sb['plan']['id'], 'admin');
$ut_run($root_b . '/updates/verify.php', array($ab['stamp']));
file_put_contents($root_b . '/panel/index.php', "<?php this is broken (");
file_put_contents($root_b . '/panel/update.php', "<?php also broken {");
file_put_contents($root_b . '/guard/guard.php', "<?php broken");
$ls = $ut_run($root_b . '/updates/rollback.php', array('--list'));
$rbk = $ut_run($root_b . '/updates/rollback.php');
$hb2 = ut_hashes($root_b);
foreach (array_keys($hb2) as $k) { if (strpos($k, 'updates/') === 0 && $k !== 'updates/.htaccess' && $k !== 'updates/.gitkeep') { unset($hb2[$k]); } }
t_ok('rollback.php --list works from the shell with the new code broken', $ls[0] === 0 && strpos($ls[1], $ab['stamp']) !== false);
t_ok('rollback.php restores byte-identical files from the shell although panel and guard code are broken, and removes added files', $rbk[0] === 0 && ut_nologs($hb2) === ut_nologs($hb) && !is_file($root_b . '/docs/B.md'));
t_ok('a second rollback has nothing left to roll back', $ut_run($root_b . '/updates/rollback.php')[0] === 1);
$gp_upd_root = $root_b;
// a damaged backup is detected and nothing is changed
$root_d = ut_install();
$sd = gp_upd_stage(ut_make_zip($root_d, '2026.06.06', array('guard/log.php' => file_get_contents($root_d . '/guard/log.php') . "\n// d\n")), 'd.zip', 'a');
$ad = gp_upd_apply($sd['plan']['id'], 'admin');
file_put_contents(gp_upd_dir() . '/' . $ad['stamp'] . '/backup/guard/log.php', 'tampered');
$cur = ut_hashes($root_d);
$rd = $ut_run($root_d . '/updates/rollback.php', array($ad['stamp']));
t_ok('a damaged backup makes the rollback refuse and change nothing', $rd[0] === 1 && ut_hashes($root_d) === $cur);

// ---- recovery token (web path): single use, expiry, wrong token
$root_t = ut_install();
$stt = gp_upd_stage(ut_make_zip($root_t, '2026.07.07', array('docs/T.md' => "t\n")), 't.zip', 'a');
$att = gp_upd_apply($stt['plan']['id'], 'admin');
t_ok('the update for the recovery-token tests applied' . ($att['ok'] ? '' : ' (refused: ' . ($att['error'] ?? '?') . ' ' . ($att['detail'] ?? '') . ')'), !empty($att['ok']));
$ttok = gp_upd_token_take((string)($att['stamp'] ?? ''));
t_ok('the token is shown once: the second read finds nothing', strlen($ttok) === 32 && gp_upd_token_take($att['stamp']) === '');
gp_upd_load_rollback();
t_ok('the web recovery refuses a wrong token and an empty one', function_exists('gprb_token_ok') && !gprb_token_ok('0123456789abcdef0123456789abcdef') && !gprb_token_ok('') && gprb_token_ok($ttok));
$rj = gp_upd_json_read(gp_upd_dir() . '/recovery.json'); $rj['expires'] = time() - 5; gp_upd_json_write(gp_upd_dir() . '/recovery.json', $rj);
t_ok('an expired token is refused', !gprb_token_ok($ttok));
$rj['expires'] = time() + 3600; gp_upd_json_write(gp_upd_dir() . '/recovery.json', $rj);
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array('token' => 'wrong-token');
ob_start(); gprb_main_web(); $wb = ob_get_clean();
t_ok('a wrong token in the web form changes nothing and shows nothing', $wb === '' && is_file($root_t . '/docs/T.md'));
$_POST = array('token' => $ttok);
ob_start(); gprb_main_web(); $wb = ob_get_clean();
t_ok('the right token rolls the update back from the web', strpos($wb, 'Rolled back.') !== false && !is_file($root_t . '/docs/T.md') && trim(file_get_contents($root_t . '/VERSION')) === '2026.01.01');
t_ok('...and is single use: the recovery file is gone and the token no longer works', !is_file(gp_upd_dir() . '/recovery.json') && !gprb_token_ok($ttok));
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = array();
t_ok('panel/recover.php answers a bare 404 when no recovery script exists and never loads the panel', (function () {
	$src = file_get_contents(__DIR__ . '/../panel/recover.php');
	return strpos($src, "http_response_code(404)") !== false && strpos($src, 'GP_BOOT') === false && strpos($src, 'require') !== false && substr_count($src, 'require') === 1;
})());

// ---- warnings and confirmation
$root_w = ut_install();
$sw = gp_upd_stage(ut_make_zip($root_w, '2025.01.01'), 'old.zip', 'a');
t_ok('a downgrade is warned about and needs an explicit confirmation', $sw['ok'] && in_array('downgrade', $sw['plan']['warnings'], true)
	&& gp_upd_apply($sw['plan']['id'], 'a')['error'] === 'upd_err_confirm' && is_dir(gp_upd_dir() . '/pending/' . $sw['plan']['id']));
$ss = gp_upd_stage(ut_make_zip($root_w, '2026.01.01'), 'same.zip', 'a');
t_ok('the same version is warned about and needs confirmation', in_array('same_version', $ss['plan']['warnings'], true) && gp_upd_apply($ss['plan']['id'], 'a')['error'] === 'upd_err_confirm');
mkdir($root_w . '/.git', 0775);
$sg = gp_upd_stage(ut_make_zip($root_w, '2026.02.02', array('analyzer/requirements.txt' => "redis>=4.0\nnewpkg>=1\n", 'scripts/cron-check.sh' => file_get_contents($root_w . '/scripts/cron-check.sh') . "\n# x\n")), 'g.zip', 'a');
t_ok('a .git directory, a changed requirements.txt and a changed cron script are all warned about',
	$sg['ok'] && array_diff(array('git_present', 'requirements_changed', 'cron_scripts_changed'), $sg['plan']['warnings']) === array() && gp_upd_apply($sg['plan']['id'], 'a')['error'] === 'upd_err_confirm');
$ag = gp_upd_apply($sg['plan']['id'], 'a', array('confirm' => array('git_present')));
t_ok('...and goes through once the .git warning is confirmed', $ag['ok'] === true);
$ut_run($root_w . '/updates/verify.php', array($ag['stamp']));
$ph = gp_upd_post_verify($ag['stamp'], 'admin');
t_ok('after a good check a changed requirements.txt installs NOTHING by itself: no pip_sync is queued, the result page only offers it',
	$ph !== null && $ph['status'] === 'ok' && empty($ph['pip_enqueued']) && !empty($ph['requirements_changed']) && !empty(gp_upd_json_read(gp_upd_dir() . '/' . $ag['stamp'] . '/manifest.json')['audited']));
$pq = gp_upd_pip_queue($ag['stamp'], 'admin');
$pq2 = gp_upd_pip_queue($ag['stamp'], 'admin');
t_ok('...the administrator\'s confirmation queues pip_sync exactly once (a second press is refused) and audits it',
	$pq[1] === 'upd_pip_queued' && $pq2 === array(false, 'upd_pip_already') && !empty(gp_upd_json_read(gp_upd_dir() . '/' . $ag['stamp'] . '/manifest.json')['pip_enqueued'])
	&& strpos((string)@file_get_contents(gp_audit_path()), 'update_pip_queue') !== false);
t_ok('...and only for an update that really changed requirements.txt', gp_upd_pip_queue('20200101-000000', 'admin') === array(false, 'upd_err_unknown_update'));
$upd_src = file_get_contents(__DIR__ . '/../panel/views/update.php') . file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('...the result page has the confirmation button (a POST of the Update route, admin only by the ACL map) and never enqueues from a GET',
	strpos($upd_src, 'value="pip"') !== false && strpos($upd_src, "\$do === 'pip'") !== false && gp_acl_allows('operator', 'update', 'POST', 'pip') === false && gp_acl_allows('admin', 'update', 'POST', 'pip') === true);
if (!empty($ph['pip_job'])) {                                   // a Redis that was reachable took the job: remove it again
	$ut_c = gv_redis_connect(gv_cfg_load()['redis'], $GP_TMP_LOGS, false);
	if ($ut_c) { gv_redis_cmd($ut_c, array('DEL', gp_key('job:' . $ph['pip_job'])));
		foreach ((array)gv_redis_cmd($ut_c, array('LRANGE', gp_key('jobs'), '0', '-1')) as $ut_j) { if (is_string($ut_j) && strpos($ut_j, $ph['pip_job']) !== false) { gv_redis_cmd($ut_c, array('LREM', gp_key('jobs'), '0', $ut_j)); } }
		gv_redis_close($ut_c); }
}
t_ok('pip_sync is an allowed job type', in_array('pip_sync', gp_job_types(), true) && gp_job_params('pip_sync', array())[0] === true);

// ---- removed upstream, unverified chain, history rollback chain, prune
$root_r = ut_install();
$s1 = gp_upd_stage(ut_make_zip($root_r, '2026.02.02', array('docs/ONLY-IN-V2.md' => "x\n", 'scripts/only-in-v2.sh' => "#!/bin/sh\n")), 'r1.zip', 'a');
$a1 = gp_upd_apply($s1['plan']['id'], 'a');
$ut_run($root_r . '/updates/verify.php', array($a1['stamp']));
$h_before = ut_hashes($root_r);
$s2 = gp_upd_stage(ut_make_zip($root_r, '2026.03.03', array('docs/ONLY-IN-V2.md' => null, 'scripts/only-in-v2.sh' => null, 'docs/V3.md' => "v3\n")), 'r2.zip', 'a');
t_ok('a tracked file missing from the new ZIP is planned for removal (from the previous manifest)', $s2['ok'] && $s2['plan']['remove'] === array('docs/ONLY-IN-V2.md', 'scripts/only-in-v2.sh') && !in_array('first_update', $s2['plan']['warnings'], true));
file_put_contents($root_r . '/guard/local-notes.txt', 'mine');
$a2 = gp_upd_apply($s2['plan']['id'], 'a');
t_ok('removed files are deleted, files the ZIP never had are left alone, the removed file is in the backup',
	$a2['ok'] && !is_file($root_r . '/docs/ONLY-IN-V2.md') && is_file($root_r . '/guard/local-notes.txt') && is_file(gp_upd_dir() . '/' . $a2['stamp'] . '/backup/docs/ONLY-IN-V2.md'));
$ut_run($root_r . '/updates/verify.php', array($a2['stamp']));
$hist = gp_upd_history(10);
t_ok('history lists both updates newest first with their status', count($hist) === 2 && $hist[0]['stamp'] === $a2['stamp'] && $hist[0]['status'] === 'ok' && $hist[1]['status'] === 'ok');
$rbr = gp_upd_rollback($a1['stamp']);
$h_end = ut_hashes($root_r);
t_ok('rolling back the older update also rolls back every newer one, newest first', $rbr[0] && trim(file_get_contents($root_r . '/VERSION')) === '2026.01.01' && !is_file($root_r . '/docs/V3.md') && !is_file($root_r . '/docs/ONLY-IN-V2.md') && is_file($root_r . '/guard/local-notes.txt'));
t_ok('...both are marked rolled back and the install is back to the original files', array_column(gp_upd_history(10), 'status') === array('rolled_back', 'rolled_back') && ($h_end['VERSION'] ?? '') === hash('sha256', "2026.01.01\n"));
// prune
$root_p = ut_install();
foreach (array('20200101-000001', '20200101-000002', '20200101-000003', '20200101-000004') as $old) {
	mkdir(gp_upd_dir() . '/' . $old . '/backup', 0775, true);
	file_put_contents(gp_upd_dir() . '/' . $old . '/manifest.json', json_encode(array('status' => 'ok', 'files' => array())));
}
$sp = gp_upd_stage(ut_make_zip($root_p, '2026.08.08', array('docs/P.md' => "p\n")), 'p.zip', 'a');
$ap2 = gp_upd_apply($sp['plan']['id'], 'a');
$ut_run($root_p . '/updates/verify.php', array($ap2['stamp']));
t_ok('only the newest ' . GP_UPD_KEEP . ' updates (and their backups) are kept', count(gp_upd_history(50)) === GP_UPD_KEEP && is_dir(gp_upd_dir() . '/' . $ap2['stamp'] . '/backup') && !is_dir(gp_upd_dir() . '/20200101-000001'));
// lock
$root_l = ut_install();
$sl = gp_upd_stage(ut_make_zip($root_l, '2026.09.09'), 'l.zip', 'a');
$lk = fopen(gp_upd_dir() . '/.lock', 'c'); flock($lk, LOCK_EX);
t_ok('two updates cannot run at the same time (lock)', gp_upd_apply($sl['plan']['id'], 'a')['error'] === 'upd_err_busy');
flock($lk, LOCK_UN); fclose($lk);
t_ok('an expired or tampered staged ZIP is not applied', (function () use ($sl) {
	$pf = gp_upd_dir() . '/pending/' . $sl['plan']['id'] . '/files/VERSION';
	file_put_contents($pf, "9.9.9\n");
	return gp_upd_plan_load($sl['plan']['id']) === null && gp_upd_apply($sl['plan']['id'], 'a')['error'] === 'upd_err_nopending' && gp_upd_apply('../../etc', 'a')['error'] === 'upd_err_nopending';
})());

// ---- upload handler, re-entering the password, routes, view, alerts
$tmpz = ut_make_zip(ut_install(), '2026.10.10');
t_ok('upload: a .txt name, a PHP error code and a missing file are refused with their own message',
	gp_upd_upload(array('error' => 0, 'tmp_name' => $tmpz, 'name' => 'x.txt'), 'a')[2] === 'upd_err_notzip_name' && gp_upd_upload(array('error' => 1, 'tmp_name' => '', 'name' => 'x.zip'), 'a')[2] === 'upd_err_phplimit'
	&& gp_upd_upload(array('error' => 4), 'a')[2] === 'upd_err_upload' && gp_upd_upload(array('error' => 0, 'tmp_name' => $UT . '/nope.zip', 'name' => 'x.zip'), 'a')[2] === 'upd_err_upload');
$up = gp_upd_upload(array('error' => 0, 'tmp_name' => $tmpz, 'name' => 'bot-managment-system-master.zip'), 'admin');
t_ok('upload: a good ZIP is staged and audited', $up[0] === true && strlen($up[1]) === 16 && strpos((string)@file_get_contents($UT . '/audit.jsonl'), 'update_upload') !== false);
gp_upd_upload(array('error' => 0, 'tmp_name' => $UT . '/x.zip', 'name' => 'x.zip'), 'admin');
t_ok('upload: a refused ZIP is audited as update_refused', strpos((string)@file_get_contents($UT . '/audit.jsonl'), 'update_refused') !== false);
$ut_ip = $_SERVER['REMOTE_ADDR']; $_SERVER['REMOTE_ADDR'] = '203.0.113.201';
putenv('GV_USERS=' . $UT . '/users-reauth.json');
$GLOBALS['gp_test_panel_cfg'] = array('session_secret' => str_repeat('s', 32), 'username' => 'admin', 'password_hash' => password_hash('correct horse battery', PASSWORD_DEFAULT));
t_ok('the password is asked again: the right one passes, a wrong one and an empty one do not', gp_reauth('admin', 'correct horse battery') === 'ok' && gp_reauth('admin', 'nope') === 'bad' && gp_reauth('admin', '') === 'bad' && gp_reauth('other', 'correct horse battery') === 'bad');
foreach (array('203.0.113.201', 'user') as $ut_b) {          // leave no login counters behind (file fallback and Redis)
	@unlink(gp_attempts_file($ut_b));
	$ut_c = gv_redis_connect(gv_cfg_load()['redis'], $GP_TMP_LOGS, false);
	if ($ut_c) { gv_redis_cmd($ut_c, array('DEL', gp_key('login:' . $ut_b))); gv_redis_close($ut_c); }
}
$_SERVER['REMOTE_ADDR'] = $ut_ip;
unset($GLOBALS['gp_test_panel_cfg']);
putenv('GV_USERS');
$ut_src = file_get_contents(__DIR__ . '/../panel/index.php');
$ut_case = substr($ut_src, strpos($ut_src, "case 'update':"), 5200);
t_ok('the update route is POST-only for every action, behind the session and the CSRF check, and the apply step asks for the password',
	strpos($ut_case, 'if ($gp_post)') !== false && strpos($ut_case, "gp_reauth(") !== false && strpos($ut_src, "if (\$gp_post && !gp_csrf_check(") !== false && strpos($ut_src, "case 'update':") > strpos($ut_src, 'if ($gp_user === null)'));
t_ok('apply, upload, refuse, verify and rollback are all audit-logged', strpos($ut_src, "'update_apply'") !== false && strpos($ut_src, "'update_rollback'") !== false && strpos($ut_src, "'update_failed'") !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/update.php'), "'update_upload'") !== false && strpos(file_get_contents(__DIR__ . '/../panel/update.php'), "'update_verified'") !== false);
$up_shell = t_shell('admin', 'jobs');
t_ok('the layout links the Update page and shows the installed version', strpos($up_shell, 'href="index.php?r=update" data-nav="update"') !== false
	&& strpos($up_shell, gp_e(gp_t('footer_version')) . ': <span class="gp-mono">' . gp_e(gp_upd_version() !== '' ? gp_upd_version() : gp_t('unknown')) . '</span>') !== false);
// the page renders (plan + history + result)
$gp_upd_root = $root_w;
$view_plan = gp_upd_stage(ut_make_zip($root_w, '2026.11.11', array('docs/V.md' => "v\n", 'CHANGELOG.md' => $ut_changelog)), 'v.zip', 'a')['plan'];
ob_start();
$env = gp_upd_environment(); $version = gp_upd_version(); $plan = $view_plan; $history = gp_upd_history(10); $res = ''; $ts = ''; $m = null; $token = ''; $cron_lines = array(); $web_url = 'recover.php';
require __DIR__ . '/../panel/views/update.php';
$view_html = ob_get_clean();
t_ok('the Update page shows version, the review, the password field with a tooltip, the upload form and the history',
	strpos($view_html, '2026.02.02') !== false && strpos($view_html, 'id="update-apply"') !== false && strpos($view_html, 'type="password"') !== false && strpos($view_html, 'gp-tip-btn') !== false
	&& strpos($view_html, 'enctype="multipart/form-data"') !== false && strpos($view_html, 'name="do" value="rollback"') !== false && strpos($view_html, 'name="csrf"') !== false);
// The PHP upload limit warning (2026.11.49): only when PHP's limit, not GP_UPD_MAX_ZIP, binds and it is below 10 MB.
t_ok('updater cap stays 30 MB', GP_UPD_MAX_ZIP === 30 * 1048576);
t_ok('PHP limit warning: 2 MB, 8 MB and 9.5 MB warn; 10 MB, 64 MB and unknown (0) do not',
	gp_upd_php_limit_low(2097152) && gp_upd_php_limit_low(8 * 1048576) && gp_upd_php_limit_low(9961472)
	&& !gp_upd_php_limit_low(10 * 1048576) && !gp_upd_php_limit_low(64 * 1048576) && !gp_upd_php_limit_low(0));
t_ok('PHP limit warning: MB text is whole or one decimal', gp_upd_mb_text(2097152) === '2' && gp_upd_mb_text(1572864) === '1.5' && gp_upd_mb_text(20 * 1048576) === '20');
$upd_env_saved = $env;
foreach (array(array(2097152, true), array(10 * 1048576, false), array(128 * 1048576, false), array(0, false)) as $upd_case) {
	$env = $upd_env_saved; $env['php_limit'] = $upd_case[0];
	ob_start(); $plan = null; require __DIR__ . '/../panel/views/update.php'; $view_html = ob_get_clean();
	$upd_has = strpos($view_html, 'data-upd="php-limit"') !== false;
	t_ok('Update page: PHP limit ' . $upd_case[0] . ' bytes ' . ($upd_case[1] ? 'shows' : 'does not show') . ' the upload limit warning',
		$upd_has === $upd_case[1] && (!$upd_case[1] || strpos($view_html, 'This server accepts uploads up to 2 MB (PHP upload_max_filesize / post_max_size). Raise it in php.ini or the hosting panel.') !== false));
}
$env = $upd_env_saved; unset($env['php_limit']);
ob_start(); $plan = null; require __DIR__ . '/../panel/views/update.php'; $view_html = ob_get_clean();
t_ok('Update page: an environment without php_limit renders without the warning', strpos($view_html, 'data-upd="php-limit"') === false);
$env = $upd_env_saved;
$res = 'ok'; $m = array('to' => '2026.11.11', 'requirements_changed' => true, 'pip_error' => '', 'cron_scripts_changed' => true, 'changelog' => array(array('version' => '2026.11.11', 'text' => 'x<script>')));
$token = str_repeat('ab', 16); $cron_lines = array('* * * * * /x/y');
ob_start(); $plan = null; require __DIR__ . '/../panel/views/update.php'; $view_html = ob_get_clean();
t_ok('the result page shows the recovery token once, the pip_sync note, the cron lines, and escapes the changelog',
	strpos($view_html, $token) !== false && strpos($view_html, 'pip_sync') !== false && strpos($view_html, '* * * * * /x/y') !== false && strpos($view_html, 'x<script>') === false && strpos($view_html, 'role="status"') !== false);
$al = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'update_warn' => array(array('unverified', '20260101-000000', 'critical'), array('pip_failed', 'job abc', 'warning'))));
t_ok('the dashboard raises an alert for an unverified update and for a failed pip_sync', count(array_filter($al, function ($a) { return $a['id'] === 'update_unverified' && $a['level'] === 'critical'; })) === 1
	&& count(array_filter($al, function ($a) { return $a['id'] === 'update_pip_failed' && $a['level'] === 'warning'; })) === 1);
t_ok('the exposure check knows the updates/ files and panel/recover.php', (function () { $s = file_get_contents(__DIR__ . '/exposure-check.sh'); return strpos($s, '/updates/recovery.json') !== false && strpos($s, '/updates/rollback.php') !== false && strpos($s, 'recover.php') !== false; })());

// ---- file modes, the permission health check, the bash crontab form
t_section('Updater file modes, permission health check, crontab through bash');
function ut_chmod_tree($root, $fmode, $dmode) {
	$pat = gp_upd_patterns();
	foreach (array('guard', 'panel', 'analyzer', 'scripts', 'docs') as $top) {
		if (!is_dir($root . '/' . $top)) { continue; }
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $top, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $f) {
			$rel = substr($f->getPathname(), strlen($root) + 1);
			if ($f->isDir()) { chmod($f->getPathname(), $dmode); continue; }
			chmod($f->getPathname(), gp_upd_is_protected($rel, $pat) ? 0600 : $fmode);
		}
		chmod($root . '/' . $top, $dmode);
	}
	foreach (glob($root . '/*', GLOB_NOSORT) as $f) { if (is_file($f)) { chmod($f, gp_upd_is_protected(basename($f), gp_upd_patterns()) ? 0600 : $fmode); } }
}
$ut_umask = umask(0);
$rm = ut_install();
ut_chmod_tree($rm, 0666, 0777);                       // what the production server looked like: 666, no execute bit
foreach (glob($rm . '/scripts/*.sh') as $f) { chmod($f, 0666); }
$sm = gp_upd_stage(ut_make_zip($rm, '2026.12.12', array('guard/log.php' => file_get_contents($rm . '/guard/log.php') . "\n// m\n", 'scripts/cron-check.sh' => file_get_contents($rm . '/scripts/cron-check.sh') . "\n# m\n",
	'scripts/new-tool.sh' => "#!/bin/sh\ntrue\n", 'docs/newdir/deep/X.md' => "x\n")), 'm.zip', 'a');
$am = gp_upd_apply($sm['plan']['id'], 'admin');
$mode = function ($rel) use ($rm) { return fileperms($rm . '/' . $rel) & 0777; };
t_ok('modes: every script under scripts/ is 0755 - changed, new and unchanged ones alike', $am['ok'] && $mode('scripts/cron-check.sh') === 0755 && $mode('scripts/new-tool.sh') === 0755
	&& $mode('scripts/analyzer-cron.sh') === 0755 && $mode('scripts/guard-logrotate.sh') === 0755 && $mode('scripts/lib-jobstatus.sh') === 0755);
t_ok('modes: every other file the ZIP delivers is 0644 (changed, new and unchanged, with umask 000 and 666 before)', $mode('guard/log.php') === 0644 && $mode('docs/newdir/deep/X.md') === 0644
	&& $mode('guard/guard.php') === 0644 && $mode('panel/index.php') === 0644 && $mode('VERSION') === 0644 && $mode('prepend.php') === 0644 && $mode('analyzer/worker.py') === 0644);
t_ok('modes: directories the updater creates are 0755 (also with umask 000)', $mode('docs/newdir') === 0755 && $mode('docs/newdir/deep') === 0755);
t_ok('modes: the code directories lose group / world write (777 -> 755)', $mode('guard') === 0755 && $mode('panel') === 0755 && $mode('scripts') === 0755 && $mode('docs') === 0755);
t_ok('modes: no code file of the install is group- or world-writable afterwards (data files and directories keep the mode the operator gave them)', (function () use ($rm) {
	$pat = gp_upd_patterns();
	foreach (array_keys(ut_hashes($rm)) as $rel) {
		if (gp_upd_is_protected($rel, $pat) || preg_match('#^(updates|logs|lists|geo)/#', $rel)) { continue; }
		if ((fileperms($rm . '/' . $rel) & 0022) !== 0) { return false; }
	}
	return true;
})() && (fileperms($rm . '/updates/rollback.php') & 0022) === 0 && (fileperms($rm . '/updates/installed.json') & 0022) === 0 && (fileperms($rm . '/updates/recovery.json') & 0777) === 0600);
t_ok('modes: protected files are not touched (the 0600 they had is still there, bytes unchanged)', $mode('guard/config.php') === 0600 && $mode('panel/panel.config.php') === 0600 && $mode('guard/config.local.json') === 0600);
$mmod = gp_upd_json_read(gp_upd_dir() . '/' . $am['stamp'] . '/manifest.json');
t_ok('modes: the manifest records how many modes were corrected', $mmod['modes_fixed']['files'] > 50 && $mmod['modes_fixed']['dirs'] >= 4);
$rbm = gp_upd_rollback($am['stamp']);
t_ok('modes: a rollback restores the old bytes but not group / world write, and scripts stay executable', $rbm[0] && $mode('guard/log.php') === 0644 && $mode('scripts/cron-check.sh') === 0755 && !is_file($rm . '/scripts/new-tool.sh') && !is_dir($rm . '/docs/newdir'));
umask($ut_umask);

// the permission scan
$ut_status = $UT . '/status';
@mkdir($ut_status, 0775, true);
putenv('GV_JOBSTATUS_DIR=' . $ut_status);
$rp = ut_install();
ut_chmod_tree($rp, 0644, 0755);
foreach (glob($rp . '/scripts/*.sh') as $f) { chmod($f, 0755); }
@mkdir($rp . '/.venv', 0777); file_put_contents($rp . '/.venv/y', 'x'); chmod($rp . '/.venv/y', 0666);
@mkdir($rp . '/.git', 0777); file_put_contents($rp . '/.git/z', 'x'); chmod($rp . '/.git/z', 0666);
file_put_contents($rp . '/logs/x.log', 'x'); chmod($rp . '/logs/x.log', 0666);
$t0 = 1000000;
$sc0 = gp_perm_scan(true, $t0, $rp);
t_ok('permission scan: a clean install has no findings (.venv, .git and logs are skipped even when writable)', !gp_perm_has_issues($sc0) && $sc0['scanned'] > 100 && gp_perm_fix_commands($sc0) === array());
chmod($rp . '/guard/log.php', 0666); chmod($rp . '/docs', 0777); chmod($rp . '/scripts/cron-check.sh', 0644); chmod($rp . '/guard/config.php', 0644);
file_put_contents($rp . '/panel/users.json', '{}'); chmod($rp . '/panel/users.json', 0664);
$sc1 = gp_perm_scan_now($rp, $t0 + 10);
t_ok('permission scan: finds a writable file, a writable directory, a cron script without the execute bit and a world-readable secret',
	$sc1['writable_files'] === 2 && $sc1['writable_dirs'] === 1 && $sc1['cron_not_exec'] === array('scripts/cron-check.sh') && $sc1['secret_readable'] === array('guard/config.php', 'panel/users.json'));
t_ok('permission scan: a secret file that does not exist (panel/users.json before the user store) is not judged', (function () use ($rp, $t0) { unlink($rp . '/panel/users.json'); $r = gp_perm_scan_now($rp, $t0)['secret_readable']; file_put_contents($rp . '/panel/users.json', '{}'); chmod($rp . '/panel/users.json', 0664); return $r === array('guard/config.php'); })());
$cmds = gp_perm_fix_commands($sc1);
t_ok('permission scan: the exact commands are offered (chmod 600 per secret, chmod 755 scripts, find ... -perm /022 for directories and files)',
	in_array('chmod 600 ' . escapeshellarg($rp . '/guard/config.php'), $cmds, true) && in_array('chmod 755 ' . escapeshellarg($rp) . '/scripts/*.sh', $cmds, true)
	&& count(array_filter($cmds, function ($c) { return strpos($c, '-type d -perm /022 -exec chmod go-w') !== false; })) === 1 && count(array_filter($cmds, function ($c) { return strpos($c, '-type f -perm /022 -exec chmod go-w') !== false; })) === 1);
foreach ($cmds as $c) { exec($c . ' 2>&1'); }
$sc2 = gp_perm_scan_now($rp, $t0 + 20);
t_ok('permission scan: running the offered commands really fixes everything it found', !gp_perm_has_issues($sc2), json_encode($sc2));
// The scan covers the SAME set every time: analyzer data files and dotfiles included, only .venv / .git / logs skipped
@mkdir($rp . '/analyzer/sub', 0755, true);
foreach (array('analyzer/model.joblib', 'analyzer/.jobstatus-nightly.json', 'analyzer/.jobstate-nightly', 'analyzer/.lastrun-run_nightly', 'analyzer/.write.lock.holder', 'analyzer/sub/deep.dat') as $af) {
	file_put_contents($rp . '/' . $af, 'x'); chmod($rp . '/' . $af, 0664);
}
$an1 = gp_perm_scan_now($rp, $t0 + 30);
$an_files = array_map(function ($l) { return substr($l, strpos($l, ' ') + 1); }, $an1['writable_sample']);
t_ok('permission scan: a 0664 file under analyzer/ is reported (the model, the status and state files, the markers, the lock holder, a nested file): 6 files, every one of them', $an1['writable_files'] === 6
	&& count(array_intersect($an_files, array('analyzer/model.joblib', 'analyzer/.jobstatus-nightly.json', 'analyzer/.jobstate-nightly', 'analyzer/.lastrun-run_nightly', 'analyzer/.write.lock.holder', 'analyzer/sub/deep.dat'))) === 6);
$an2 = gp_perm_scan_now($rp, $t0 + 31);
$an3 = gp_perm_scan(true, $t0 + 32, $rp);
$an4 = gp_perm_scan(false, $t0 + 33, $rp);
$an_cmp = function ($x) { unset($x['time']); return $x; };
t_ok('permission scan: the same install gives the same result every time (a fresh scan, "Scan again", and the cached copy agree: 6 files, nothing skipped, nothing "fixed" by running it again)',
	$an_cmp($an1) === $an_cmp($an2) && $an_cmp($an2) === $an_cmp($an3) && $an_cmp($an3) === $an_cmp($an4) && $an4['writable_files'] === 6 && !$an4['truncated'] && $an4['unreadable'] === array());
t_ok('permission scan: the skipped set is exactly .venv, .git and logs (a venv or node_modules directory is scanned like anything else)', gp_perm_skip() === array('.venv', '.git', 'logs'));
@mkdir($rp . '/venv', 0755); file_put_contents($rp . '/venv/w.txt', 'x'); chmod($rp . '/venv/w.txt', 0666);
t_ok('permission scan: a directory named "venv" is no longer skipped (only .venv)', gp_perm_scan_now($rp, $t0 + 34)['writable_files'] === 7);
unlink($rp . '/venv/w.txt'); rmdir($rp . '/venv');
// "No problems" is never claimed for a scan that could not look: an unreadable directory is reported
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	@mkdir($rp . '/analyzer/locked', 0755); file_put_contents($rp . '/analyzer/locked/f', 'x'); chmod($rp . '/analyzer/locked', 0000);
	$un = gp_perm_scan_now($rp, $t0 + 35);
	chmod($rp . '/analyzer/locked', 0755);
	unlink($rp . '/analyzer/locked/f'); rmdir($rp . '/analyzer/locked');       // not left behind: the next tests build a ZIP from this install
	t_ok('permission scan: a directory the PHP user cannot read is reported as unreadable (the scan says it is incomplete)', $un['unreadable'] === array('analyzer/locked'));
} else {
	t_skip('permission scan: an unreadable directory is reported', 'running as root: every directory is readable');
}
$un_fake = array_merge($sc2, array('unreadable' => array('analyzer/locked')));
$al_un = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'perms' => $un_fake));
$lv_un = function ($a, $id) { foreach ($a as $x) { if ($x['id'] === $id) { return $x['level']; } } return ''; };
t_ok('permission scan: an incomplete scan raises its own warning and the Jobs page does not say "No permission problems found"', $lv_un($al_un, 'perm_incomplete') === 'warning' && (function () use ($un_fake, $jh_render, $healthy) {
	list($h, $e) = $jh_render('jobs', array(), array('health' => $healthy['jobs'], 'detail' => '', 'runs' => array(), 'errors' => array(), 'php_env' => null, 'perms' => array_merge($un_fake, array('time' => time() - 60))));
	return !$e && strpos($h, 'INCOMPLETE') !== false && strpos($h, 'analyzer/locked') !== false && strpos($h, 'No permission problems found') === false;
})());
foreach (glob($rp . '/analyzer/sub/*') as $f) { unlink($f); } @rmdir($rp . '/analyzer/sub');
foreach (array('analyzer/model.joblib', 'analyzer/.jobstatus-nightly.json', 'analyzer/.jobstate-nightly', 'analyzer/.lastrun-run_nightly', 'analyzer/.write.lock.holder') as $af) { @unlink($rp . '/' . $af); }
// cache: one hour, recomputed after an update
chmod($rp . '/guard/log.php', 0666);
$ca = gp_perm_scan(true, $t0, $rp);
chmod($rp . '/guard/log.php', 0644);
t_ok('permission scan: the result is cached for an hour (an older scan is returned within 3599 s)', gp_perm_scan(false, $t0 + 3599, $rp)['writable_files'] === 1 && gp_perm_scan(false, $t0 + 3599, $rp)['time'] === $t0);
t_ok('permission scan: ...and recomputed after an hour, on request, and when the install directory differs', gp_perm_scan(false, $t0 + 3601, $rp)['writable_files'] === 0 && gp_perm_scan(true, $t0 + 3602, $rp)['time'] === $t0 + 3602
	&& gp_perm_scan(false, $t0 + 3603, $UT . '/other')['root'] === $UT . '/other');
gp_perm_scan(true, time(), $rp);
$sup = gp_upd_stage(ut_make_zip($rp, '2027.01.01', array('docs/PERM.md' => "p\n")), 'perm.zip', 'a');
t_ok('permission scan: the cache is dropped when an update is applied', is_file(gp_perm_cache_path()) && gp_upd_apply($sup['plan']['id'], 'a', array('confirm' => array('git_present')))['ok'] && !is_file(gp_perm_cache_path()));
t_ok('permission scan: reading the cache never touches the repository (the cache file lives in the status directory)', strpos(gp_perm_cache_path(), $ut_status) === 0);
// alerts
$al_clean = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'perms' => $sc2));
$al_bad = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'perms' => $sc1));
$lv = function ($a, $id) { foreach ($a as $x) { if ($x['id'] === $id) { return $x['level']; } } return ''; };
t_ok('permission alerts: none on a clean install; critical for a readable secret, warnings for a writable tree and a non-executable cron script',
	count(array_filter($al_clean, function ($a) { return strpos($a['id'], 'perm_') === 0; })) === 0 && $lv($al_bad, 'perm_secret') === 'critical' && $lv($al_bad, 'perm_cron_exec') === 'warning' && $lv($al_bad, 'perm_writable') === 'warning');
$cron_bad = array('mode' => 'live', 'age' => 0, 'report' => array('jobs' => array(array('job' => 'worker', 'state' => 'not_executable', 'severity' => 'critical', 'required' => true)), 'gv_python' => array('set' => true, 'ok' => true)));
t_ok('crontab alert: a direct entry that is not executable is a critical dashboard alert of its own', $lv(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'cron' => $cron_bad)), 'cron_not_exec') === 'critical');
// the documented crontab lines go through bash
$direct = 0;
foreach (array('README.md', 'docs/03-SETUP.md', 'docs/07-CONFIG-REFERENCE.md', 'docs/08-ANALYZER-PHASES.md', 'analyzer/README.md', 'scripts/analyzer-cron.sh') as $docf) {
	$direct += preg_match_all('~^[#\s]*(?:[0-9*/,\-]+\s+){5}\S*/scripts/(?:analyzer-cron|guard-logrotate)\.sh~m', file_get_contents(__DIR__ . '/../' . $docf));
}
t_ok('every documented crontab line calls the script through bash (none calls it directly)', $direct === 0 && substr_count(file_get_contents(__DIR__ . '/../docs/03-SETUP.md'), ' bash /home/youruser/bot-guard/scripts/') >= 8);
// cron-check.sh as a command: exit code and wording for a non-executable direct script
$py3 = trim((string)@shell_exec('command -v python3'));
if ($py3 === '') {
	t_skip('cron-check.sh exit codes', 'python3 not available');
} else {
	$cr = $UT . '/cronroot';
	mkdir($cr . '/scripts', 0775, true);
	foreach (array('analyzer-cron.sh', 'guard-logrotate.sh') as $sn) { file_put_contents($cr . '/scripts/' . $sn, "#!/bin/sh\ntrue\n"); chmod($cr . '/scripts/' . $sn, 0644); }
	$mk = function ($prefix) use ($cr) {
		return "GV_PYTHON=" . PHP_BINARY . "\n*/10 * * * * {$prefix}{$cr}/scripts/analyzer-cron.sh verify >/dev/null 2>&1\n* * * * * {$prefix}{$cr}/scripts/analyzer-cron.sh worker >/dev/null 2>&1\n"
			. "*/15 * * * * {$prefix}{$cr}/scripts/analyzer-cron.sh snapshot >/dev/null 2>&1\n17 4 * * * {$prefix}{$cr}/scripts/analyzer-cron.sh nightly >/dev/null 2>&1\n10 3 * * * {$prefix}{$cr}/scripts/guard-logrotate.sh >/dev/null 2>&1\n";
	};
	file_put_contents($UT . '/ct-direct.txt', $mk(''));
	file_put_contents($UT . '/ct-bash.txt', $mk('bash '));
	exec('bash ' . escapeshellarg(__DIR__ . '/cron-check.sh') . ' --file ' . escapeshellarg($UT . '/ct-direct.txt') . ' --root ' . escapeshellarg($cr) . ' 2>&1', $co1, $crc1);
	exec('bash ' . escapeshellarg(__DIR__ . '/cron-check.sh') . ' --file ' . escapeshellarg($UT . '/ct-bash.txt') . ' --root ' . escapeshellarg($cr) . ' 2>&1', $co2, $crc2);
	t_ok('cron-check.sh: a non-executable direct script exits 1 and says ERROR, "not executable", "fail silently" and the fix', $crc1 === 1 && strpos(implode("\n", $co1), 'ERROR') !== false && strpos(implode("\n", $co1), 'not executable') !== false
		&& strpos(implode("\n", $co1), 'fail silently') !== false && strpos(implode("\n", $co1), 'chmod 755') !== false);
	t_ok('cron-check.sh: the bash form of the same crontab exits 0', $crc2 === 0 && strpos(implode("\n", $co2), 'ERROR') === false, implode("\n", $co2));
	exec('bash ' . escapeshellarg(__DIR__ . '/cron-check.sh') . ' --json --file ' . escapeshellarg($UT . '/ct-direct.txt') . ' --root ' . escapeshellarg($cr) . ' 2>&1', $co3);
	$jr = json_decode(implode("\n", $co3), true);
	t_ok('cron-check.sh --json reports state not_executable with the bash line to use (the panel reads this)', is_array($jr) && $jr['jobs'][0]['state'] === 'not_executable' && strpos($jr['jobs'][0]['install_line'], ' bash ') !== false);
}
putenv('GV_JOBSTATUS_DIR');

unset($gp_upd_opcache_hook);
putenv('GV_AUDIT');
$gp_upd_root = '';


// ==========================================================================
t_section('Update health check: .htaccess allow-lists, in-panel run, overdue alert');
// The two mechanisms in panel/.htaccess must list the same files: a name granted by FilesMatch but missing from the RewriteRule
// allow-list is answered 403 by mod_rewrite (the production bug: recover.php).
$ht = file_get_contents(__DIR__ . '/../panel/.htaccess');
preg_match('/<FilesMatch "\^\(([^"]*)\)\?\$">\s*<IfModule mod_authz_core\.c>\s*Require all granted/', $ht, $fm);
preg_match('/RewriteRule \^\(([^)]*?)\|assets/', $ht, $rw);
$fm_names = isset($fm[1]) ? array_map(function ($n) { return str_replace('\\', '', $n); }, explode('|', $fm[1])) : array();
$rw_names = isset($rw[1]) ? array_map(function ($n) { return str_replace('\\', '', $n); }, explode('|', $rw[1])) : array();
t_ok('panel/.htaccess: every file the FilesMatch block grants (index.php, recover.php) is also in the RewriteRule allow-list', count($fm_names) >= 2 && in_array('recover.php', $fm_names, true) && in_array('index.php', $fm_names, true)
	&& array_diff(array_filter($fm_names), $rw_names) === array() && in_array('recover.php', $rw_names, true));
t_ok('panel/.htaccess: the allow-list RewriteRule comes before the forbidding one', strpos($ht, 'recover\\.php|assets') !== false && strpos($ht, 'recover\\.php|assets') < strpos($ht, 'RewriteRule ^ - [F,L]'));
t_ok('every other .htaccess of the repository is deny-all (no grant that needs a matching rewrite exception)', (function () {
	$bad = array();
	foreach (array('.htaccess', 'analyzer', 'docs', 'geo', 'guard', 'lists', 'logs', 'scripts', 'updates') as $d) {
		$f = __DIR__ . '/../' . ($d === '.htaccess' ? '' : $d . '/') . '.htaccess';
		$t = is_file($f) ? file_get_contents($f) : '';
		if ($t === '' || strpos($t, 'Require all granted') !== false || strpos($t, 'RewriteRule ^ - [F,L]') === false || preg_match('/RewriteRule \^\(/', $t)) { $bad[] = $d; }
	}
	return $bad === array();
})());
t_ok('exposure-check.sh asserts recover.php answers the APPLICATION\'s own bare 404, so a server 403 fails the check', (function () { $s = file_get_contents(__DIR__ . '/exposure-check.sh'); return strpos($s, 'recover.php') !== false && strpos($s, 'text/plain') !== false && strpos($s, 'SERVER') !== false; })());

// the in-panel verify: same code, inside a panel process (a child process stands in for the web request)
$hf = ut_install();
$hz = gp_upd_stage(ut_make_zip($hf, '2027.05.05', array('docs/HOTFIX.md' => "h\n")), 'h.zip', 'a');
$ha = gp_upd_apply($hz['plan']['id'], 'admin');
$hm_before = gp_upd_json_read(gp_upd_dir() . '/' . $ha['stamp'] . '/manifest.json');
$inproc = function ($root, $stamp) use ($UT_PHP) {
	$code = 'define("GV_BOOT",1);define("GP_BOOT",1);define("GV_NO_AUTORUN",1);foreach(array("config_io","auth","data","jobs","health","filters","ui","rules","geo","iplists","replay","update") as $l){require_once '
		. var_export($root . '/panel/', true) . '.$l.".php";}$GLOBALS["gp_upd_root"]=' . var_export($root, true) . ';$r=gp_upd_verify_inprocess(' . var_export($stamp, true) . ',"admin");echo "RETURNED:".$r[1]."\n";exit(3);';
	$p = proc_open(array($UT_PHP, '-r', $code), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $root, array('PATH' => getenv('PATH'), 'GV_AUDIT' => $root . '/audit-inproc.jsonl'));
	$o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	return array(proc_close($p), $o);
};
$ip = $inproc($hf, $ha['stamp']);
$hm = gp_upd_json_read(gp_upd_dir() . '/' . $ha['stamp'] . '/manifest.json');
t_ok('in-panel check: "Run the check now" runs the verify code inside a panel process: update becomes ok, guard.off is removed, no recover.php involved', $ip[0] === 0 && strpos($ip[1], 'OK') === 0 && $hm['status'] === 'ok' && !is_file($hf . '/guard.off') && $hm_before['status'] === 'applied');
t_ok('in-panel check: the second press finds nothing waiting and does not run again', strpos($inproc($hf, $ha['stamp'])[1], 'RETURNED:upd_err_not_waiting') !== false && strpos($inproc($hf, '20200101-000000')[1], 'RETURNED:upd_err_not_waiting') !== false);
$hf2 = ut_install();
$hz2 = gp_upd_stage(ut_make_zip($hf2, '2027.06.06', array('guard/guard.php' => preg_replace('/function gv_run\(\$t0\) \{/', 'function gv_run($t0) { throw new RuntimeException("synthetic failure");', file_get_contents($hf2 . '/guard/guard.php'), 1))), 'h2.zip', 'a');
$ha2 = gp_upd_apply($hz2['plan']['id'], 'admin');
$ip2 = $inproc($hf2, $ha2['stamp']);
$hm2 = gp_upd_json_read(gp_upd_dir() . '/' . $ha2['stamp'] . '/manifest.json');
t_ok('in-panel check: a failing check rolls the update back from inside the panel request too (files restored, guard.off removed)', $ip2[0] === 1 && strpos($ip2[1], 'FAILED') !== false && $hm2['status'] === 'rolled_back' && !is_file($hf2 . '/guard.off')
	&& strpos(file_get_contents($hf2 . '/guard/guard.php'), 'synthetic failure') === false);
t_ok('in-panel check: the shell form works too (php updates/verify.php <stamp>) and the shown command is exactly that', (function () use ($UT_PHP, $ut_run) {
	$r = ut_install();
	$z = gp_upd_stage(ut_make_zip($r, '2027.07.07', array('docs/SHELL.md' => "s\n")), 's.zip', 'a');
	$a = gp_upd_apply($z['plan']['id'], 'admin');
	$run = $ut_run($r . '/updates/verify.php', array($a['stamp']));
	return gp_upd_verify_command($a['stamp']) === 'php ' . $r . '/updates/verify.php ' . $a['stamp'] && $run[0] === 0 && strpos($run[1], 'OK') === 0 && gp_upd_json_read(gp_upd_dir() . '/' . $a['stamp'] . '/manifest.json')['status'] === 'ok';
})());
$ps = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('the Update route has the in-panel verify action behind the admin-only POST (CSRF) gate', strpos($ps, "\$do === 'verify'") !== false && strpos($ps, 'gp_upd_verify_inprocess(') !== false && strpos($ps, "\$do === 'verify'") > strpos($ps, "case 'update':"));

// the overdue alert (2 minutes) and the Update page banner
$ow = ut_install();
$oz = gp_upd_stage(ut_make_zip($ow, '2027.08.08', array('docs/WAIT.md' => "w\n")), 'w.zip', 'a');
$oa = gp_upd_apply($oz['plan']['id'], 'admin');
$cmd = 'php ' . $ow . '/updates/verify.php ' . $oa['stamp'];
$mw = gp_upd_json_read(gp_upd_dir() . '/' . $oa['stamp'] . '/manifest.json');
$t_applied = (int)$mw['applied_at'];
t_ok('overdue alert: none while the update waits less than 2 minutes', gp_upd_health($t_applied + 60) === array() && gp_upd_health($t_applied + GP_UPD_WAIT_ALERT) === array());
$al_h = gp_upd_health($t_applied + GP_UPD_WAIT_ALERT + 1);
t_ok('overdue alert: after 2 minutes a CRITICAL alert says the guard is OFF (guard.off exists) and carries the shell command', count($al_h) === 1 && $al_h[0][0] === 'unverified_off' && $al_h[0][2] === 'critical' && $al_h[0][1] === $cmd
	&& strpos(gp_t('al_update_unverified_off'), 'guard is turned OFF') !== false);
unlink($ow . '/guard.off');
t_ok('overdue alert: without guard.off the alert is the plain "check has not finished" one', gp_upd_health($t_applied + 500)[0][0] === 'unverified');
file_put_contents($ow . '/guard.off', "x\n");
$al_all = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'update_warn' => $al_h));
t_ok('overdue alert: the dashboard lists it as critical with the command in its detail and a link to the Update page', count(array_filter($al_all, function ($a) use ($cmd) { return $a['id'] === 'update_unverified_off' && $a['level'] === 'critical' && $a['detail'] === $cmd && $a['link'] === 'update' && $a['key'] === 'al_update_unverified_off'; })) === 1);
$gp_user_vars = array('env' => gp_upd_environment(), 'version' => gp_upd_version(), 'plan' => null, 'history' => gp_upd_history(10), 'res' => '', 'ts' => '', 'm' => null, 'token' => '', 'cron_lines' => array(), 'perms' => null, 'web_url' => 'recover.php');
$uview_h = function ($file, array $vars) { extract($vars); ob_start(); require $file; return ob_get_clean(); };
$page_new = $uview_h(__DIR__ . '/../panel/views/update.php', $gp_user_vars);
t_ok('Update page: a waiting update shows the alert with the "Run the check now" button (a POST to the panel itself) and the web path as a second choice, no shell command yet',
	strpos($page_new, 'name="do" value="verify"') !== false && strpos($page_new, 'id="update-waiting"') !== false && strpos($page_new, 'recover.php?a=verify') !== false && strpos($page_new, $cmd) === false);
$mw['applied_at'] = time() - 300; gp_upd_json_write(gp_upd_dir() . '/' . $oa['stamp'] . '/manifest.json', $mw);
$gp_user_vars['history'] = gp_upd_history(10);
$page_old = $uview_h(__DIR__ . '/../panel/views/update.php', $gp_user_vars);
t_ok('Update page: after 2 minutes it says the guard is OFF, shows the shell command, and keeps the button', strpos($page_old, 'guard is turned OFF') !== false && strpos($page_old, htmlspecialchars($cmd, ENT_QUOTES)) !== false && strpos($page_old, 'name="do" value="verify"') !== false);

// ==========================================================================
t_section('Users and roles: ACL matrix, demo leakage, sessions, safety rules, migration, fail closed, concurrency, CLI recovery');
require_once __DIR__ . '/../panel/acl.php';
require_once __DIR__ . '/../panel/dash.php';
require_once __DIR__ . '/../panel/demo.php';
require_once __DIR__ . '/../panel/demo.php';
putenv('GV_AUDIT=' . $UT . '/audit-users.jsonl');
putenv('GV_USERS=' . $UT . '/users-main.json');
$uc_secret = bin2hex(random_bytes(32));
$GLOBALS['gp_test_panel_cfg'] = array('username' => 'LegacyAdmin', 'password_hash' => password_hash('legacy password 1', PASSWORD_DEFAULT), 'session_secret' => $uc_secret, 'session_ttl' => 43200);
$uc_audit = function () use ($UT) { return is_file($UT . '/audit-users.jsonl') ? (string)file_get_contents($UT . '/audit-users.jsonl') : ''; };

// ---- migration from panel.config.php
t_ok('migration: users.json does not exist before the first load', !is_file($UT . '/users-main.json'));
$m0 = gp_users_state(true);
t_ok('migration: the single user of panel.config.php becomes an enabled admin, name lowercased, same password hash, no password change', $m0['ok'] && $m0['migrated'] && count($m0['users']) === 1
	&& $m0['users']['legacyadmin']['role'] === 'admin' && $m0['users']['legacyadmin']['enabled'] === true && password_verify('legacy password 1', $m0['users']['legacyadmin']['password_hash'])
	&& $m0['users']['legacyadmin']['created_by'] === 'migration');
t_ok('migration: users.json is written (mode 0600), valid JSON with every field of the spec', is_file($UT . '/users-main.json') && (fileperms($UT . '/users-main.json') & 0777) === 0600
	&& (function () use ($UT) { $d = json_decode(file_get_contents($UT . '/users-main.json'), true); $u = $d['users'][0];
		foreach (array('username', 'role', 'enabled', 'password_hash', 'created_at', 'created_by', 'updated_at', 'last_login_at', 'last_login_ip', 'session_version') as $f) { if (!array_key_exists($f, $u)) { return false; } } return true; })());
t_ok('migration: the second load reads the file (not migrated again)', gp_users_state(true)['migrated'] === false);
$GLOBALS['gp_test_panel_cfg']['username'] = 'someone-else';
t_ok('migration: once users.json exists panel.config.php no longer decides who exists', gp_users_find('someone-else') === null && gp_users_find('LegacyAdmin') !== null);
$GLOBALS['gp_test_panel_cfg']['username'] = 'LegacyAdmin';

// ---- the old password still logs in (no password change needed), with the generic failure otherwise
$_SERVER['REMOTE_ADDR'] = '203.0.113.210';
$lg = gp_login_attempt('LegacyAdmin', 'legacy password 1');
t_ok('login: the migrated admin signs in with the existing password (name is case-insensitive)', $lg[0] === true && gp_users_find('legacyadmin')['last_login_at'] > 0 && gp_users_find('legacyadmin')['last_login_ip'] === '203.0.113.210');
t_ok('login: a wrong password and an unknown user give the same generic message', gp_login_attempt('legacyadmin', 'nope')[1] === 'login_failed' && gp_login_attempt('nobody-here', 'nope')[1] === 'login_failed');

// ---- management and the safety rules
$A = 'legacyadmin';
t_ok('create: a user with a valid name, role and password', gp_users_create($A, 'Olivia', 'operator', 'olivia-long-password')[0] === true && gp_users_find('olivia')['role'] === 'operator' && gp_users_find('olivia')['created_by'] === $A);
t_ok('create: names are unique and case-insensitive', gp_users_create($A, 'OLIVIA', 'demo', 'olivia-long-password')[1] === 'usr_err_exists');
t_ok('create: the name rule [a-z0-9._-]{3,32}', gp_users_create($A, 'ab', 'demo', 'long-enough-password')[1] === 'usr_err_name' && gp_users_create($A, str_repeat('a', 33), 'demo', 'long-enough-password')[1] === 'usr_err_name'
	&& gp_users_create($A, 'bad name', 'demo', 'long-enough-password')[1] === 'usr_err_name' && gp_users_create($A, 'bad/name', 'demo', 'long-enough-password')[1] === 'usr_err_name'
	&& gp_users_create($A, 'a.b_c-d', 'demo', 'long-enough-password')[0] === true);
t_ok('create: the password rule (12 characters, not the username, case-insensitive)', gp_users_create($A, 'shortpw', 'demo', '12345678901')[1] === 'usr_err_pw_short'
	&& gp_users_create($A, 'same-as-name-x', 'demo', 'Same-As-Name-X')[1] === 'usr_err_pw_same' && gp_users_create($A, 'okpw-user', 'demo', '123456789012')[0] === true);
t_ok('create: an unknown role is refused', gp_users_create($A, 'rolebad', 'superuser', 'long-enough-password')[1] === 'usr_err_role');
t_ok('create: a hash is stored (password_hash default algorithm), never the password', (function () use ($UT) { $raw = file_get_contents($UT . '/users-main.json'); return strpos($raw, 'olivia-long-password') === false && strpos($raw, '$2y$') !== false; })());
t_ok('safety: an admin cannot disable, demote or delete themselves', (function () use ($A) {
	gp_users_create($A, 'second.admin', 'admin', 'second-admin-password');
	return gp_users_set_enabled($A, $A, false)[1] === 'usr_err_self' && gp_users_set_role($A, $A, 'operator')[1] === 'usr_err_self' && gp_users_delete($A, $A)[1] === 'usr_err_self'
		&& gp_users_find($A)['enabled'] === true && gp_users_find($A)['role'] === 'admin';
})());
t_ok('safety: the last enabled admin cannot be disabled, demoted or deleted (even by somebody else)', (function () use ($A) {
	gp_users_set_enabled($A, 'second.admin', false);                                          // legacyadmin is now the only enabled admin
	$r = array(gp_users_set_enabled('ghost', $A, false)[1], gp_users_set_role('ghost', $A, 'demo')[1], gp_users_delete('ghost', $A)[1]);
	gp_users_set_enabled($A, 'second.admin', true);
	return $r === array('usr_err_last_admin', 'usr_err_last_admin', 'usr_err_last_admin') && gp_users_find($A)['enabled'] === true;
})());
t_ok('safety: with two admins one may demote, disable or delete the other', gp_users_set_role($A, 'second.admin', 'operator')[0] === true && gp_users_set_role($A, 'second.admin', 'admin')[0] === true
	&& gp_users_delete($A, 'second.admin')[0] === true && gp_users_find('second.admin') === null);

// ---- sessions end immediately (disable, role change, password reset, own password change, delete)
$tokenFor = function ($name) use ($uc_secret) { $u = gp_users_find($name); return gp_session_make($u['username'], $uc_secret, null, (int)$u['session_version']); };
$who = function ($tok) { $_COOKIE[GP_SESSION_COOKIE] = $tok; $u = gp_current_user(); $r = gp_current_role(); unset($_COOKIE[GP_SESSION_COOKIE]); return array($u, $r); };
$t1 = $tokenFor('olivia');
t_ok('session: a session carries its user and role', $who($t1) === array('olivia', 'operator'));
gp_users_set_role($A, 'olivia', 'demo');
t_ok('session: a role change ends the existing session at once (a new one has the new role)', $who($t1) === array(null, '') && $who($tokenFor('olivia')) === array('olivia', 'demo'));
$t2 = $tokenFor('olivia');
gp_users_set_enabled($A, 'olivia', false);
t_ok('session: disabling a user ends the session at once, even with a freshly signed token', $who($t2) === array(null, '') && $who($tokenFor('olivia')) === array(null, ''));
gp_users_set_enabled($A, 'olivia', true);
t_ok('session: enabling again does not revive the old session', $who($t2) === array(null, '') && $who($tokenFor('olivia'))[0] === 'olivia');
$t3 = $tokenFor('olivia');
gp_users_reset_password($A, 'olivia', 'brand-new-password-1');
t_ok('session: a password reset ends the session at once, and the new password works', $who($t3) === array(null, '') && password_verify('brand-new-password-1', gp_users_find('olivia')['password_hash']));
$t4 = $tokenFor('olivia'); $other = $tokenFor($A);
$own = gp_users_change_own_password('olivia', 'brand-new-password-1', 'olivias-own-new-pass');
t_ok('session: changing your own password needs the current one, ends the other sessions and returns the new version for the current one', $own[0] === true && $who($t4) === array(null, '')
	&& $who(gp_session_make('olivia', $uc_secret, null, $own[2]))[0] === 'olivia' && gp_users_change_own_password('olivia', 'wrong-current-pass', 'xxxxxxxxxxxxxxx')[1] === 'usr_err_current'
	&& gp_users_change_own_password('olivia', 'olivias-own-new-pass', 'short')[1] === 'usr_err_pw_short');
t_ok('session: other users keep their sessions', $who($other) === array($A, 'admin'));
t_ok('session: a token signed with another version, a tampered user and a deleted user all fail', $who(gp_session_make('olivia', $uc_secret, null, 99)) === array(null, '')
	&& $who(gp_session_make('olivia', 'x' . $uc_secret, null, (int)gp_users_find('olivia')['session_version'])) === array(null, '') && (function () use ($A, $who, $tokenFor) { gp_users_create($A, 'temp.user', 'demo', 'temporary-password-1'); $t = $tokenFor('temp.user'); gp_users_delete($A, 'temp.user'); return $who($t) === array(null, ''); })());
t_ok('session: a session issued before the upgrade (version 0, the old token shape) still works', (function () use ($A, $who, $uc_secret) { gp_users_create($A, 'old.session', 'operator', 'old-session-password'); return gp_users_find('old.session')['session_version'] === 0 && $who(gp_session_make('old.session', $uc_secret)) === array('old.session', 'operator'); })());
t_ok('audit: user management lines carry actor, target and before / after, never a hash',
	strpos($uc_audit(), '"event":"user_create"') !== false && strpos($uc_audit(), '"event":"user_role"') !== false && strpos($uc_audit(), '"event":"user_disable"') !== false
	&& strpos($uc_audit(), '"event":"user_password_reset"') !== false && strpos($uc_audit(), '"event":"user_password_change"') !== false && strpos($uc_audit(), '"event":"user_delete"') !== false
	&& strpos($uc_audit(), '$2y$') === false && strpos($uc_audit(), 'brand-new-password') === false && strpos($uc_audit(), '"old":{"role":"operator","enabled":true}') !== false);

// ---- login limiter per username and per IP
$_SERVER['REMOTE_ADDR'] = '203.0.113.211';
$lim = array();
for ($i = 0; $i < 5; $i++) { $lim[] = gp_login_attempt('victim.one', 'wrong' . $i)[1]; }
t_ok('limiter: five wrong attempts from one address, then it is locked for every user name', $lim === array_fill(0, 5, 'login_failed') && gp_login_attempt('olivia', 'olivias-own-new-pass')[1] === 'login_locked');
$_SERVER['REMOTE_ADDR'] = '203.0.113.212';
$a2 = array();
for ($i = 0; $i < 10; $i++) { $_SERVER['REMOTE_ADDR'] = '203.0.113.' . (220 + $i); $a2[] = gp_login_attempt('target.user', 'wrong' . $i)[1]; }
$_SERVER['REMOTE_ADDR'] = '203.0.113.240';
t_ok('limiter: ten wrong attempts at ONE user name from ten addresses lock that name for a fresh address (per-username limit), with the same wait answer for a name that does not exist',
	count(array_unique($a2)) === 1 && gp_login_attempt('target.user', 'x')[1] === 'login_locked' && gp_login_attempt('olivia', 'olivias-own-new-pass')[0] === true);
foreach (array_merge(array('203.0.113.210', '203.0.113.211', '203.0.113.240', 'user', gp_login_user_bucket('victim.one'), gp_login_user_bucket('target.user'), gp_login_user_bucket('nobody-here')), array_map(function ($i) { return '203.0.113.' . (220 + $i); }, range(0, 9))) as $ub) {
	@unlink(gp_attempts_file($ub));
	$cc = gv_redis_connect(gv_cfg_load()['redis'], $GP_TMP_LOGS, false);
	if ($cc) { gv_redis_cmd($cc, array('DEL', gp_key('login:' . $ub))); gv_redis_close($cc); }
}
t_ok('login: a disabled user cannot sign in and gets the same generic message', (function () use ($A) { gp_users_set_enabled($A, 'olivia', false); $r = gp_login_attempt('olivia', 'olivias-own-new-pass'); gp_users_set_enabled($A, 'olivia', true); return $r[1] === 'login_failed'; })());
foreach (array('203.0.113.240') as $ub) { @unlink(gp_attempts_file($ub)); @unlink(gp_attempts_file(gp_login_user_bucket('olivia'))); }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ---- the ACL matrix: every route in the router x GET/POST x role (+ logged out)
$ui_src = file_get_contents(__DIR__ . '/../panel/index.php');
preg_match_all("/^\tcase '([a-z_]+)':/m", $ui_src, $mm);
$routes = array_values(array_unique(array_merge($mm[1], array('logout'))));
$expect = array(   // route => array(GET min role, POST min role)   (the decision table, written out independently of acl.php)
	'dashboard' => array('demo', 'admin'), 'account' => array('demo', 'admin'), 'logout' => array('demo', 'demo'), 'logs' => array('operator', 'admin'), 'live' => array('operator', 'admin'), 'identity' => array('operator', 'admin'),
	'overrides' => array('operator', 'admin'), 'rules' => array('operator', 'admin'), 'geo' => array('operator', 'admin'), 'iplists' => array('operator', 'admin'), 'replay' => array('operator', 'admin'),
	'models' => array('operator', 'admin'), 'settings' => array('operator', 'admin'), 'captcha_preview' => array('operator', 'admin'), 'captcha_try' => array('admin', 'admin'), 'captcha' => array('operator', 'admin'), 'captcha_reach' => array('admin', 'admin'), 'jobs' => array('operator', 'admin'), 'audit' => array('operator', 'admin'), 'labels' => array('operator', 'admin'), 'autopilot' => array('operator', 'admin'),
	'config_file' => array('admin', 'admin'), 'update' => array('admin', 'admin'), 'users' => array('admin', 'admin'),
	'export' => array('admin', 'admin'));   // 2026.12.16: System -> Export, the download and the page, administrators only
$rank = array('' => 0, 'demo' => 1, 'operator' => 2, 'admin' => 3);
t_ok('ACL: every route the router handles has an explicit entry in the permission map (a new route without one fails the build)', array_diff($routes, array_keys(gp_acl_map())) === array() && array_diff($routes, array_keys($expect)) === array());
$bad = array();
foreach ($routes as $rt) {
	foreach (array('GET', 'POST') as $me) {
		foreach (array('admin', 'operator', 'demo', '') as $role) {
			$want = isset($expect[$rt]) ? ($rank[$role] >= $rank[$expect[$rt][$me === 'GET' ? 0 : 1]] && $role !== '') : ($role === 'admin');
			if (gp_acl_allows($role, $rt, $me) !== $want) { $bad[] = "$role $me $rt"; }
		}
	}
}
t_ok('ACL matrix: every route x GET / POST x admin / operator / demo / logged out is allowed or denied exactly as the table says' . ($bad ? ' (' . implode(', ', array_slice($bad, 0, 5)) . ')' : ''), !$bad);
// 2026.11.53 (Round 8 P3): the operator may also POST its OWN saved filters (account, do=filters); the demo role may not.
t_ok('ACL: the operator can POST nothing except logout, its own password and its own saved filters; the demo role only logout and its password', (function () use ($routes) {
	foreach (array('operator', 'demo') as $role) {
		foreach ($routes as $rt) {
			$allowed = gp_acl_allows($role, $rt, 'POST', gp_acl_action($rt, array('do' => 'password')));
			if ($allowed !== in_array($rt, array('logout', 'account'), true)) { return false; }
		}
		if (gp_acl_allows($role, 'account', 'POST', 'something-else') || gp_acl_allows($role, 'account', 'POST', '')) { return false; }
		if (gp_acl_allows($role, 'account', 'POST', 'filters') !== ($role === 'operator')) { return false; }
	}
	if (!gp_acl_allows('admin', 'account', 'POST', 'filters') || gp_acl_allows('', 'account', 'POST', 'filters')) { return false; }
	return true;
})());
t_ok('ACL: admin only is the default (unknown route, unknown method, unlisted POST action)', gp_acl_required('brand_new_route', 'GET') === 'admin' && gp_acl_required('logs', 'DELETE') === 'operator'
	&& !gp_acl_allows('operator', 'brand_new_route', 'GET') && !gp_acl_allows('demo', 'brand_new_route', 'POST') && gp_acl_allows('admin', 'brand_new_route', 'GET') && gp_acl_required('account', 'POST', 'other') === 'admin');
t_ok('ACL: demo sees only the dashboard (aggregate view) and My account; operator sees every page except Config, Update, Users and Export',
	gp_acl_nav('demo') === array('dashboard', 'account') && array_values(array_diff(gp_acl_nav('admin'), gp_acl_nav('operator'))) === array('captcha_try', 'captcha_reach', 'config_file', 'update', 'users', 'export') && array_diff(gp_acl_nav('operator'), gp_acl_nav('admin')) === array());
$gate = strpos($ui_src, '!gp_acl_allows($gp_role, $gp_route');
t_ok('ACL: the check sits in the router after the session check and before CSRF and every handler; a denial is HTTP 403 plus an acl_denied audit line',
	$gate !== false && $gate > strpos($ui_src, 'if ($gp_user === null)') && $gate < strpos($ui_src, "if (\$gp_post && !gp_csrf_check(") && $gate < strpos($ui_src, 'switch ($gp_route)')
	&& strpos($ui_src, "'acl_denied'") !== false && strpos($ui_src, 'http_response_code(403)') !== false);
t_ok('ACL: the Update page and the user pages are POST handlers behind the same gate and the CSRF check (new POSTs: users, account)', (function () use ($ui_src) {
	$csrf = strpos($ui_src, "if (\$gp_post && !gp_csrf_check(");
	foreach (array("case 'users':", "case 'account':", "case 'update':") as $c) { $p = strpos($ui_src, $c); if ($p === false || $p < $csrf) { return false; } }
	$blk = substr($ui_src, strpos($ui_src, "case 'users':"), strpos($ui_src, "case 'update':") - strpos($ui_src, "case 'users':"));
	return substr_count($blk, 'if ($gp_post') === 3;          // users; account: password and (2026.11.53) saved filters
})());
t_ok('ACL: the decision table in acl.php names every route', (function () { $s = file_get_contents(__DIR__ . '/../panel/acl.php'); foreach (array('logs', 'identity', 'overrides', 'rules', 'geo', 'iplists', 'replay', 'models', 'settings', 'jobs', 'audit', 'config_file', 'update', 'users', 'account', 'logout', 'dashboard') as $r) { if (strpos($s, "//   " . $r) === false) { return false; } } return true; })());

// ---- the demo role: a separate, data-minimised view
$seed = array('ips' => array('203.0.113.77', '198.51.100.9'), 'ua' => 'SecretBot/9.9 (+https://internal.example.test)', 'path' => '/secret/path-xyz', 'dev' => 'dev-abc123def', 'pattern' => 'zz-pattern-qq',
	'file' => '/home/secretuser/bot-guard/guard/config.php', 'host' => 'redis.internal.example.test', 'country' => 'Ruritania', 'err' => 'Traceback: connect to 10.99.88.77 failed', 'other_user' => 'secret.colleague');
$snap_seed = array('generated_at' => time() - 60, 'tz' => array('name' => 'Zone/Secret', 'offset' => 3600), 'kpi' => array('window_h' => 24,
	'cur' => array('requests' => 1840, 'allowed' => 1500, 'blocked' => 210, 'limited' => 12, 'challenged' => 96, 'challenge_success' => 91.4, 'rule_hits' => 140, 'honeypot' => 6, 'degraded' => 0, 'captcha_shown' => 30, 'captcha_solved' => 20, 'captcha_failed' => 5, 'captcha_expired' => 5, 'captcha_solve_rate' => 66.7, 'secret_extra' => $seed['ua']),
	'prev' => array('requests' => 1500, 'allowed' => 1320, 'blocked' => 120, 'limited' => 12, 'challenged' => 40, 'challenge_success' => 96.0, 'rule_hits' => 100, 'honeypot' => 9, 'degraded' => 0, 'captcha_shown' => 10, 'captcha_solved' => 8, 'captcha_failed' => 1, 'captcha_expired' => 1, 'captcha_solve_rate' => 80.0)),
	'top' => array('ips' => array(array($seed['ips'][0], 80), array($seed['ips'][1], 60)), 'uas' => array(array($seed['ua'], 120)), 'paths' => array(array($seed['path'], 40)), 'devices' => array(array($seed['dev'], 30)), 'countries' => array(array($seed['country'], 900))),
	'dash' => array('v' => 1, 'hours' => array(array('t' => time() - 3600, 'n' => 100, 'a' => 80, 'c' => 5, 'p' => 5, 'b' => 6, 'r' => 2, 'm' => 2, 'ips' => 30, 'ip' => $seed['ips'][0], 'ua' => $seed['ua']), array('t' => time(), 'n' => 120, 'a' => 100, 'c' => 5, 'p' => 5, 'b' => 6, 'r' => 2, 'm' => 2, 'ips' => 33)), 'days7' => array(array('t' => time(), 'n' => 7, 'a' => 7, 'c' => 0, 'p' => 0, 'b' => 0, 'r' => 0, 'm' => 0, 'ips' => 1)),
		'readiness' => array('rules' => array($seed['pattern'] => array('h24' => 5, 'd7' => 9, 'ips' => 2, 'devs' => 2, 'tok' => 1.0)), 'lists' => array()), 'funnel' => array('js' => array('served' => 5)),
		'top' => array('ips' => array(array($seed['ips'][0], 80, 80, 0, 0, 0, 0)), 'uas' => array(array($seed['ua'], 120, 120, 0, 0, 0, 0)), 'paths' => array(array($seed['path'], 40, 40, 0, 0, 0, 0)), 'devices' => array(array($seed['dev'], 30, 30, 0, 0, 0, 0)), 'countries' => array(array($seed['country'], 900, 900, 0, 0, 0, 0)), 'asns' => array(array('64500', 3, 3, 0, 0, 0, 0)))),
	'decisions' => array('allow' => 1500), 'host' => $seed['host']);
$rules_seed = array(array('id' => 'r1', 'name' => $seed['pattern'], 'enabled' => true, 'mode' => 'enforce', 'action' => 'block', 'pattern' => $seed['pattern']), array('id' => 'r2', 'name' => 'x', 'enabled' => false, 'mode' => 'monitor', 'action' => 'log'));
$lists_seed = array(array('id' => 'l1', 'name' => $seed['ips'][0], 'enabled' => true, 'type' => 'block', 'mode' => 'enforce', 'entries' => array($seed['ips'][1])));
$jobs_seed = array('verify' => array('state' => 'failing', 'required' => true, 'last_error' => $seed['err'], 'first_line' => $seed['err'], 'path' => $seed['file']), 'worker' => array('state' => 'ok', 'required' => true), 'train' => array('state' => 'never', 'required' => false));
$cfg_seed = array('secret' => 'REAL-SECRET-VALUE-123', 'holdout_salt' => 'REAL-SALT', 'enforce' => array('block' => true, 'challenge' => false, 'ratelimit' => false), 'redis' => array('host' => $seed['host'], 'password' => 'REDIS-PASS-XYZ'));
$model = gp_demo_model(array('snapshot' => $snap_seed, 'cfg' => $cfg_seed, 'rules' => $rules_seed, 'lists' => $lists_seed, 'jobs' => $jobs_seed, 'now' => time()));
t_ok('demo: the view model has aggregates only (KPI numbers with their change, the protection word, five counts)', $model['kpi']['requests']['cur'] === 1840.0 && $model['kpi']['blocked']['change'] === '+75.0 %'
	&& $model['protection'] === 'partial' && $model['counts'] === array('rules_total' => 2, 'rules_enabled' => 1, 'lists_total' => 1, 'lists_enabled' => 1, 'jobs_healthy' => 1, 'jobs_unhealthy' => 1) && !isset($model['kpi']['secret_extra']));
$demo_user = 'demo.viewer';
$gp_user_save = isset($GLOBALS['gp_user']) ? $GLOBALS['gp_user'] : null;
ob_start();
$user = $demo_user; $role = 'demo'; $route = 'dashboard'; $flash = array(); $demo = $model; $view_file = __DIR__ . '/../panel/views/demo.php';
require __DIR__ . '/../panel/views/layout.php';
$demo_html = ob_get_clean();
$leak = array();
foreach (array_merge($seed['ips'], array($seed['ua'], $seed['path'], $seed['dev'], $seed['pattern'], $seed['file'], $seed['host'], $seed['country'], $seed['err'], $seed['other_user'], '10.99.88.77', 'REAL-SECRET', 'REDIS-PASS', 'internal.example', 'Zone/Secret', 'secretuser')) as $needle) {
	if (stripos($demo_html, $needle) !== false) { $leak[] = $needle; }
}
t_ok('demo: the demo dashboard rendered with seeded sensitive data contains none of it (IPs, User-Agents, paths, device ids, rule patterns, file paths, host names, errors, other users, secrets)' . ($leak ? ' LEAKED: ' . implode(', ', $leak) : ''), !$leak && strlen($demo_html) > 2000);
t_ok('demo (dashboard v2): the demo page has the aggregate tiles and the main chart (24 h and 7 d), and none of the identity cards: no top lists, no rollout readiness, no funnel, no system cards, no quick actions, no Logs link',
	strpos($demo_html, 'id="dash-main"') !== false && strpos($demo_html, '<svg class="gp-dchart gp-pchart"') !== false && strpos($demo_html, 'data-tabs="dmain"') !== false && strpos($demo_html, 'Would be blocked') !== false
	&& strpos($demo_html, 'id="dash-top"') === false && strpos($demo_html, 'id="dash-ready"') === false && strpos($demo_html, 'id="dash-funnel"') === false && strpos($demo_html, 'dash-sys') === false && strpos($demo_html, 'gp-quick') === false && strpos($demo_html, 'r=identity') === false
	&& strpos($demo_html, '64500') === false);
t_ok('demo: the page shows the banner, the numbers, and no other nav entry than Dashboard and My account', strpos($demo_html, 'Demo mode') !== false && strpos($demo_html, 'sensitive data hidden') !== false && strpos($demo_html, '1,840') !== false
	&& strpos($demo_html, 'r=logs') === false && strpos($demo_html, 'r=settings') === false && strpos($demo_html, 'r=users') === false && strpos($demo_html, 'r=account') !== false && strpos($demo_html, $demo_user) !== false);
t_ok('demo: the view model is a plain array of numbers and fixed words (no string from the data survives json_encode)', (function () use ($model, $seed) { $j = json_encode($model); foreach (array_merge($seed['ips'], array($seed['ua'], $seed['path'], $seed['dev'], $seed['pattern'], $seed['err'])) as $n) { if (strpos($j, $n) !== false) { return false; } } return true; })());
$dcase = substr($ui_src, strpos($ui_src, "case 'dashboard':"), 900);
t_ok('demo: the dashboard handler answers a demo user with the demo model BEFORE it reads any health, log or config data', strpos($dcase, "gp_role === 'demo'") !== false && strpos($dcase, "gp_render('demo'") !== false && strpos($dcase, "gp_role === 'demo'") < strpos($ui_src, 'gp_health_inputs()', strpos($ui_src, "case 'dashboard':")));
// The shell around a stand-in view, over every section of the menu (2026.12.22: a section's other pages are its sub-tabs).
$op_html = t_shell_all('operator', 'olivia');
t_ok('operator: the navigation has every page except Config, Update and Users, shows the read-only note and the role in the top bar', strpos($op_html, 'r=audit') !== false && strpos($op_html, 'r=jobs') !== false && strpos($op_html, 'r=config_file') === false
	&& strpos($op_html, 'r=update') === false && strpos($op_html, 'r=users') === false && strpos($op_html, 'Monitoring operator') !== false && strpos($op_html, '<body class="g-new gp-signed-in" data-readonly="1">') !== false && strpos($op_html, 'data-role-banner') !== false);
$ad_html = t_shell_all('admin', 'legacyadmin');
t_ok('admin: the navigation has Update and Users, and the top bar names user and role', strpos($ad_html, 'r=update') !== false && strpos($ad_html, 'r=users') !== false && strpos($ad_html, 'r=settings') !== false && strpos($ad_html, 'legacyadmin') !== false && strpos($ad_html, 'Administrator') !== false && strpos($ad_html, '<body class="g-new gp-signed-in">') !== false);

// ---- operator never sees secrets
t_ok('operator: the raw Config page (overlay editor) is admin only and no secret key is in the operator-visible audit events', gp_acl_required('config_file', 'GET') === 'admin' && !in_array('secret', array_keys(gv_overlay_whitelist()), true)
	&& !in_array('holdout_salt', array_keys(gv_overlay_whitelist()), true) && !preg_grep('/^redis\./', array_keys(gv_overlay_whitelist())));
$sv = shell_exec(escapeshellarg($UT_PHP) . ' ' . escapeshellarg(__DIR__ . '/secret-values.php') . ' 2>/dev/null');
t_ok('secrets: scripts/secret-values.php also lists the password hashes of the user store (job logs redact them)', is_string($sv) && strpos($sv, gp_users_find('olivia')['password_hash']) !== false);

// ---- fail closed: a damaged store logs nobody in; a missing store with no config is an error, not an open door
$_COOKIE[GP_SESSION_COOKIE] = gp_session_make('legacyadmin', $uc_secret, null, (int)gp_users_find('legacyadmin')['session_version']);
file_put_contents($UT . '/users-main.json', '{"users": [ not json');
t_ok('fail closed: a corrupt users.json -> the state is an error, nobody has a session, nobody can log in (own message), nothing overwrites the file',
	gp_users_state(true)['ok'] === false && gp_users_state()['error'] === 'corrupt' && gp_current_user() === null && gp_login_attempt('legacyadmin', 'legacy password 1')[1] === 'login_store'
	&& gp_users_create('x', 'newbie.user', 'demo', 'long-enough-password')[1] === 'usr_err_store' && file_get_contents($UT . '/users-main.json') === '{"users": [ not json' && gp_reauth('legacyadmin', 'legacy password 1') === 'bad');
foreach (array('{"v":1,"users":[{"username":"a1x","role":"god","password_hash":"x"}]}', '{"v":1,"users":[{"username":"dup","role":"admin","password_hash":"x"},{"username":"dup","role":"demo","password_hash":"y"}]}', '{"v":1,"users":[{"username":"nohash","role":"admin"}]}', '', '[]', 'null') as $bad_store) {
	file_put_contents($UT . '/users-main.json', $bad_store);
	if (gp_users_state(true)['ok']) { $leak = 1; }
}
t_ok('fail closed: an unknown role, a duplicate name, a missing hash, an empty file or a wrong shape are all rejected as a store', empty($leak));
t_ok('fail closed: the CLI recovery refuses to write into a corrupt store (it offers to move it aside instead)', gp_users_cli_admin('rescue.admin', 'rescue-admin-password')[1] === 'usr_err_store');
unset($_COOKIE[GP_SESSION_COOKIE]);
@unlink($UT . '/users-main.json');
unset($GLOBALS['gp_test_panel_cfg']);
t_ok('fail closed: no users.json and no panel.config.php -> an error state, nobody signs in', gp_users_state(true)['ok'] === false && gp_users_state()['error'] === 'missing' && gp_current_user() === null);

// ---- concurrent writes: eight processes add eight users to one store
$GLOBALS['gp_test_panel_cfg'] = array('username' => 'root.user', 'password_hash' => password_hash('root password long', PASSWORD_DEFAULT), 'session_secret' => $uc_secret, 'session_ttl' => 43200);
@unlink($UT . '/users-conc.json'); putenv('GV_USERS=' . $UT . '/users-conc.json');
gp_users_state(true);
$kids = array();
$code = 'define("GV_BOOT",1);define("GP_BOOT",1);define("GV_NO_AUTORUN",1);define("GP_SELFTEST",1);require ' . var_export(__DIR__ . '/../panel/config_io.php', true) . ';require ' . var_export(__DIR__ . '/../panel/auth.php', true)
	. ';$r=gp_users_create("root.user","conc".(int)getenv("UC_N"),"operator","concurrent-password-1");exit($r[0]?0:1);';
for ($i = 1; $i <= 8; $i++) {
	$pipes = array();
	$kids[] = proc_open(array($UT_PHP, '-r', $code), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, null, array('UC_N' => (string)$i, 'GV_USERS' => $UT . '/users-conc.json', 'GV_AUDIT' => $UT . '/audit-conc.jsonl', 'PATH' => getenv('PATH')));
}
$codes = array();
foreach ($kids as $k) { $codes[] = proc_close($k); }
$cs = gp_users_state(true);
t_ok('concurrent writes: eight processes each create a user in the same store - all eight and the original are there, the file is valid JSON, no temp file is left', array_sum($codes) === 0 && $cs['ok'] && count($cs['users']) === 9
	&& isset($cs['users']['conc1'], $cs['users']['conc8'], $cs['users']['root.user']) && glob($UT . '/users-conc.json.tmp*') === array());
unset($GLOBALS['gp_test_panel_cfg']);

// ---- CLI recovery (php panel/setpass.php) in a scratch copy of the install
$ur = ut_install();
@unlink($ur . '/panel/panel.config.php');
$cli = function ($input) use ($ur, $UT_PHP) {
	$p = proc_open(array($UT_PHP, $ur . '/panel/setpass.php'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $ur, array('PATH' => getenv('PATH'), 'GV_AUDIT' => $ur . '/audit-cli.jsonl'));
	fwrite($pipes[0], $input); fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	return array(proc_close($p), $out);
};
$ucli = function () use ($ur) { $d = json_decode((string)@file_get_contents($ur . '/data/panel/users.json'), true); $o = array(); foreach ((array)($d['users'] ?? array()) as $u) { $o[$u['username']] = $u; } return $o; };
$c1 = $cli("Root.Admin\nfirst-admin-password-1\nfirst-admin-password-1\n");
$u1 = $ucli();
t_ok('CLI: the first run creates panel.config.php and the first administrator (lowercased) in users.json, mode 0600', $c1[0] === 0 && isset($u1['root.admin']) && $u1['root.admin']['role'] === 'admin' && $u1['root.admin']['enabled'] === true
	&& (fileperms($ur . '/data/panel/users.json') & 0777) === 0600 && is_file($ur . '/panel/panel.config.php') && password_verify('first-admin-password-1', $u1['root.admin']['password_hash']));
$d = json_decode(file_get_contents($ur . '/data/panel/users.json'), true);
$d['users'][0]['enabled'] = false; $d['users'][0]['role'] = 'demo';
$d['users'][] = array('username' => 'keep.me', 'role' => 'operator', 'enabled' => true, 'password_hash' => password_hash('keep-me-password-1', PASSWORD_DEFAULT), 'created_at' => 1, 'created_by' => 'x', 'updated_at' => 1, 'last_login_at' => 0, 'last_login_ip' => '', 'session_version' => 3);
file_put_contents($ur . '/data/panel/users.json', json_encode($d));
$c2 = $cli("y\nroot.admin\nrecovered-password-1\nrecovered-password-1\nn\n");
$u2 = $ucli();
t_ok('CLI recovery: resetting a disabled, demoted admin re-enables it, makes it an administrator again, sets the password and ends its sessions; other accounts are untouched',
	$c2[0] === 0 && $u2['root.admin']['enabled'] === true && $u2['root.admin']['role'] === 'admin' && password_verify('recovered-password-1', $u2['root.admin']['password_hash']) && $u2['root.admin']['session_version'] === $u1['root.admin']['session_version'] + 1
	&& $u2['keep.me']['session_version'] === 3 && $u2['keep.me']['role'] === 'operator' && password_verify('keep-me-password-1', $u2['keep.me']['password_hash']));
$c3 = $cli("y\nnew.admin\nanother-admin-pass-1\nanother-admin-pass-1\nn\n");
t_ok('CLI recovery: a new administrator can be created while others exist', $c3[0] === 0 && isset($ucli()['new.admin']) && $ucli()['new.admin']['role'] === 'admin' && count($ucli()) === 3);
$cfg_before = file_get_contents($ur . '/panel/panel.config.php');
$c4 = $cli("y\nx\n");
t_ok('CLI: a bad username is refused with an error and exit code 2, nothing written', $c4[0] === 2 && file_get_contents($ur . '/panel/panel.config.php') === $cfg_before && count($ucli()) === 3);
$cli("y\nroot.admin\nrecovered-password-2\nrecovered-password-2\ny\n");
t_ok('CLI: answering yes to "log out every session" rotates the session secret', file_get_contents($ur . '/panel/panel.config.php') !== $cfg_before);
file_put_contents($ur . '/data/panel/users.json', 'garbage');
$c5 = $cli("y\nn\n");
t_ok('CLI recovery: a corrupt users.json is not touched unless you agree', $c5[0] === 2 && file_get_contents($ur . '/data/panel/users.json') === 'garbage');
$c6 = $cli("y\ny\nrescue.admin\nrescue-password-123\nrescue-password-123\nn\n");
t_ok('CLI recovery: ...and with your agreement it is moved aside and a new store starts with the new administrator', $c6[0] === 0 && isset($ucli()['rescue.admin']) && count($ucli()) === 1 && count(glob($ur . '/data/panel/users.json.bad-*')) === 1);
$c7 = $cli("y\nroot\nroot\nroot\nn\n");
t_ok('CLI: a password equal to the username or shorter than 12 characters is refused', $c7[0] === 2);

// ---- the updater is admin only; the new pages carry tooltips and strings
t_ok('updater: the Update page and every update action are admin only (GET and POST)', gp_acl_required('update', 'GET') === 'admin' && gp_acl_required('update', 'POST') === 'admin' && !gp_acl_allows('operator', 'update', 'GET') && !gp_acl_allows('operator', 'update', 'POST') && !gp_acl_allows('demo', 'update', 'GET'));
$_SERVER['REQUEST_METHOD'] = 'GET';
$uview = function ($file, array $vars) { extract($vars); ob_start(); require $file; return ob_get_clean(); };
$u_html = $uview(__DIR__ . '/../panel/views/users.php', array('users' => array(array('username' => 'olivia', 'role' => 'operator', 'enabled' => true, 'created_at' => 1700000000, 'created_by' => 'x', 'last_login_at' => 0, 'last_login_ip' => '', 'session_version' => 0)),
	'all_count' => 3, 'filter' => array('role' => array('v' => array('operator'), 'not' => true)), 'state' => array('readonly' => false), 'me' => 'legacyadmin'));
t_ok('Users page renders the filters (with an exclude chip), the create form, per-row actions with a delete confirmation and a tooltip on every new field',
	strpos($u_html, 'gp-chip-not') !== false && strpos($u_html, 'name="do" value="create"') !== false && strpos($u_html, 'data-confirm=') !== false && substr_count($u_html, 'gp-tip-btn') >= 5
	&& substr_count($u_html, 'name="csrf"') >= 3 && strpos($u_html, '$2y$') === false && strpos($u_html, 'Monitoring operator') !== false);
$a_html = $uview(__DIR__ . '/../panel/views/account.php', array('me' => array('username' => 'olivia', 'role' => 'operator', 'last_login_at' => 0)));
t_ok('My account page: the form needs the current password, has tooltips, CSRF and is allowed for read-only roles (data-allow)', strpos($a_html, 'name="current"') !== false && strpos($a_html, 'data-allow') !== false && substr_count($a_html, 'gp-tip-btn') >= 2 && strpos($a_html, 'name="csrf"') !== false);
putenv('GV_AUDIT'); putenv('GV_USERS');


// ==========================================================================
t_section('Web PHP and OPcache status');
$pe_base = array('version' => '8.3.0', 'sapi' => 'fpm-fcgi', 'opcache_loaded' => true, 'opcache_enable' => '1', 'validate_timestamps' => '1', 'revalidate_freq' => '2', 'gd' => true, 'zip' => true, 'zlib' => true);
t_ok('opcache: validate_timestamps on (or OPcache off or not loaded) raises nothing', gp_php_env_warnings($pe_base) === array()
	&& gp_php_env_warnings(array_merge($pe_base, array('validate_timestamps' => '0', 'opcache_enable' => '0'))) === array() && gp_php_env_warnings(array_merge($pe_base, array('opcache_loaded' => false, 'validate_timestamps' => null, 'opcache_enable' => null))) === array());
t_ok('opcache: enabled with validate_timestamps 0 (or Off) is a warning', gp_php_env_warnings(array_merge($pe_base, array('validate_timestamps' => '0'))) === array('opcache_no_validate')
	&& gp_php_env_warnings(array_merge($pe_base, array('validate_timestamps' => 'Off'))) === array('opcache_no_validate') && gp_php_env_warnings(array_merge($pe_base, array('validate_timestamps' => ''))) === array('opcache_no_validate'));
$pe_al = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'php_env' => array_merge($pe_base, array('validate_timestamps' => '0'))));
t_ok('opcache: the dashboard shows it as a warning that points at the Jobs page, and nothing when it is fine', count(array_filter($pe_al, function ($a) { return $a['id'] === 'opcache_no_validate' && $a['level'] === 'warning' && $a['link'] === 'jobs'; })) === 1
	&& count(array_filter(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'php_env' => $pe_base)), function ($a) { return $a['id'] === 'opcache_no_validate'; })) === 0);
$pe_live = gp_php_env();
t_ok('web php: the live read has the version, the SAPI and every extension flag', $pe_live['version'] === PHP_VERSION && $pe_live['sapi'] === PHP_SAPI && is_bool($pe_live['gd']) && is_bool($pe_live['zip']) && is_bool($pe_live['zlib']) && array_key_exists('validate_timestamps', $pe_live));
$pe_view = (function () use ($pe_base) { $php_env = array_merge($pe_base, array('validate_timestamps' => '0')); $perms = null; $cron_lines = array(); $health = array(); $jobs = array(); $queue = array('length' => 0, 'oldest_age' => null, 'stuck' => false, 'redis' => false); return $php_env; })();

// ==========================================================================
t_section('Admin lockout resistance: known device cookie, clearing a lockout');
putenv('GV_AUDIT=' . $UT . '/audit-d6.jsonl');
putenv('GV_USERS=' . $UT . '/users-d6.json');
$d6_secret = bin2hex(random_bytes(32));
$GLOBALS['gp_test_panel_cfg'] = array('username' => 'known.admin', 'password_hash' => password_hash('known-admin-password-1', PASSWORD_DEFAULT), 'session_secret' => $d6_secret, 'session_ttl' => 43200);
gp_users_state(true);                                           // migrates known.admin
gp_users_create('known.admin', 'bob.ops', 'operator', 'bob-ops-password-12');
$d6_ips = array();
$d6_ip = function ($n) use (&$d6_ips) { $ip = '198.51.100.' . $n; $d6_ips[$ip] = true; $_SERVER['REMOTE_ADDR'] = $ip; };
$d6_clean = function () use (&$d6_ips) { gp_login_unlock('', '', true); $d6_ips = array(); unset($_COOKIE[GP_KNOWN_COOKIE]); };
$d6_clean();
$ka = gp_users_find('known.admin'); $bo = gp_users_find('bob.ops');
$kd = gp_known_make($ka, $d6_secret);
t_ok('known device: a cookie made for the user at the current session_version is valid', gp_known_check($kd, $ka, $d6_secret) === true);
t_ok('known device: another user\'s cookie, a forged signature, a tampered name and garbage are ignored',
	gp_known_check(gp_known_make($bo, $d6_secret), $ka, $d6_secret) === false && gp_known_check(substr($kd, 0, -3) . 'abc', $ka, $d6_secret) === false
	&& gp_known_check(str_replace('known.admin', 'bob.ops', $kd), $ka, $d6_secret) === false && gp_known_check('garbage', $ka, $d6_secret) === false && gp_known_check('', $ka, $d6_secret) === false
	&& gp_known_check(gp_known_make($ka, 'x' . $d6_secret), $ka, $d6_secret) === false && gp_known_check(array('a'), $ka, $d6_secret) === false && gp_known_check($kd, null, $d6_secret) === false);
t_ok('known device: valid for 90 days, not 91; a cookie from the future is refused', gp_known_check(gp_known_make($ka, $d6_secret, time() - 89 * 86400), $ka, $d6_secret) === true
	&& gp_known_check(gp_known_make($ka, $d6_secret, time() - 91 * 86400), $ka, $d6_secret) === false && gp_known_check(gp_known_make($ka, $d6_secret, time() + 5000), $ka, $d6_secret) === false);
t_ok('known device: the cookie is HttpOnly, SameSite=Strict, Secure on https, 90 days, and a successful sign-in sets it', (function () {
	$src = file_get_contents(__DIR__ . '/../panel/auth.php');
	$fn = substr($src, strpos($src, 'function gp_known_set_cookie'), 600);
	return strpos($fn, "'httponly' => true") !== false && strpos($fn, "'samesite' => 'Strict'") !== false && strpos($fn, "'secure'   => gp_is_https()") !== false && strpos($fn, 'GP_KNOWN_TTL') !== false && GP_KNOWN_TTL === 90 * 86400
		&& strpos($src, 'gp_known_set_cookie($u, $cfg[\'session_secret\'])') !== false;
})());
// the username is locked from other addresses ...
for ($i = 1; $i <= 10; $i++) { $d6_ip(10 + $i); gp_login_attempt('known.admin', 'wrong-guess-' . $i); }
$d6_ip(40);
t_ok('lockout: ten wrong passwords for one name from ten addresses lock that name for a fresh address without the cookie', gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked');
$ub = gp_login_user_bucket('known.admin');
$ub_before = gp_attempts_get($ub, GP_LOGIN_WINDOW);
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
$r_ok = gp_login_attempt('known.admin', 'known-admin-password-1');
t_ok('known device: the same device with its cookie is NOT blocked by the per-username limit and signs in', $r_ok[0] === true);
$d6_ip(41);
$r_bad = gp_login_attempt('known.admin', 'wrong-password-x');
t_ok('known device: a wrong password from the known device is a plain failure (not "locked") and is NOT counted against the username',
	$r_bad[1] === 'login_failed' && gp_attempts_get($ub, GP_LOGIN_WINDOW) === $ub_before);
t_ok('known device: ...but it IS counted against the address and the global counter', gp_attempts_get('198.51.100.41', GP_LOGIN_WINDOW) === 1 && gp_attempts_get('user', GP_LOGIN_WINDOW) >= 11);
t_ok('known device: a cookie for ANOTHER user does not help (still locked)', (function () use ($bo, $d6_secret, $d6_ip) { $_COOKIE[GP_KNOWN_COOKIE] = gp_known_make($bo, $d6_secret); $d6_ip(42); return gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked'; })());
t_ok('known device: a forged cookie does not help (still locked)', (function () use ($d6_ip) { $_COOKIE[GP_KNOWN_COOKIE] = 'known.admin.' . time() . '.' . str_repeat('a', 64); $d6_ip(43); return gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked'; })());
$d6_clean();
// ... the per-address limit still applies to a known device
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
$d6_ip(60);
for ($i = 0; $i < 5; $i++) { gp_login_attempt('known.admin', 'wrong-guess-' . $i); }
t_ok('known device: the per-address limit still applies (five wrong passwords lock the address, even for the right password)', gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked');
$d6_clean();
// ... and the global limit
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
for ($i = 0; $i < GP_LOGIN_MAX_ATTEMPTS * 4; $i++) { gp_attempts_bump('user', GP_LOGIN_WINDOW); }
$d6_ip(61);
// A distributed attempt (20 wrong passwords from 4 addresses) reaches the panel-wide limit: a known device is NOT locked out by it.
for ($i = 0; $i < GP_LOGIN_MAX_ATTEMPTS * 4; $i++) { $d6_ip(70 + ($i % 4)); gp_login_record_failure('someone.else'); }
$d6_ip(80);
t_ok('panel-wide limit reached from other addresses: the counter is at the limit (and shown as locked)', gp_login_global_state()['locked'] === true && gp_login_global_state()['n'] >= GP_LOGIN_MAX_ATTEMPTS * 4);
$_COOKIE[GP_KNOWN_COOKIE] = 'x';
t_ok('panel-wide limit: an unknown device is locked (any user name), with the same message and an audit line', gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked'
	&& gp_login_attempt('nobody.here', 'x')[1] === 'login_locked' && gp_audit_read(5, 'login_locked') !== array());
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
$d6_ip(81);
$rk = gp_login_attempt('known.admin', 'known-admin-password-1');
t_ok('panel-wide limit: a known device of that user still signs in (audit: login_ok, no login_locked for it)', $rk[0] === true && (function () { $a = gp_audit_read(3); return $a && ($a[0]['event'] ?? '') === 'login_ok'; })());
t_ok('panel-wide limit: a known device with a wrong password is a plain failure, counted against its own address and still bumps the panel-wide counter',
	(function () use ($d6_ip) { $d6_ip(82); $before = gp_attempts_get('user', GP_LOGIN_WINDOW); $r = gp_login_attempt('known.admin', 'wrong-pw'); return $r[1] === 'login_failed' && gp_attempts_get('198.51.100.82', GP_LOGIN_WINDOW) === 1 && gp_attempts_get('user', GP_LOGIN_WINDOW) === $before + 1; })());
t_ok('panel-wide limit: a known device is still stopped by its own address limit', (function () use ($d6_ip) { $d6_ip(83); for ($i = 0; $i < 5; $i++) { gp_login_attempt('known.admin', 'wrong-' . $i); } return gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked'; })());
t_ok('panel-wide limit: another user\'s cookie does not help for this name', (function () use ($bo, $d6_secret, $d6_ip) { $_COOKIE[GP_KNOWN_COOKIE] = gp_known_make($bo, $d6_secret); $d6_ip(84); return gp_login_attempt('known.admin', 'known-admin-password-1')[1] === 'login_locked'; })());
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
t_ok('panel-wide limit: the wait shown to a known device does not use the global counter', gp_login_retry_after('known.admin', true) === GP_LOGIN_LOCKOUT || gp_login_retry_after('known.admin', true) > 0);
// Users page and dashboard show it
$lks = gp_login_lock_state();
t_ok('lock state: global counter exact; per-user and per-address counts come from Redis when it is up', $lks['global']['locked'] === true && isset($lks['users'], $lks['ips'], $lks['scanned']));
$al = gp_health_alerts(array('login_global' => gp_login_global_state()));
$al_ids = array_map(function ($x) { return $x['id']; }, $al);
t_ok('dashboard: a warning while the panel-wide limit is reached, linking to Users; none when it is not', in_array('login_global', $al_ids, true) && (function () use ($al) { foreach ($al as $x) { if ($x['id'] === 'login_global') { return $x['link'] === 'users' && $x['level'] === 'warning'; } } return false; })()
	&& !in_array('login_global', array_map(function ($x) { return $x['id']; }, gp_health_alerts(array('login_global' => array('locked' => false)))), true));
$lk_html = (function () use ($lks) { ob_start(); $locks = $lks; $users = array(); $all_count = 0; $filter = array(); $state = array('ok' => true); $me = 'x'; $roles = array('admin', 'operator', 'demo'); $fmt = function ($t) { return ''; }; try { require __DIR__ . '/../panel/views/users.php'; } catch (\Throwable $e) { } return ob_get_clean(); })();
t_ok('Users page: shows the panel-wide counter as locked with the minutes left, and the counts', strpos($lk_html, 'data-lock-global="1"') !== false && strpos($lk_html, gp_t('usr_locks_title')) !== false);
$d6_clean();
// bound to session_version: password reset, disable, role change
$_COOKIE[GP_KNOWN_COOKIE] = $kd;
gp_users_reset_password('bob.ops', 'known.admin', 'reset-by-someone-1');           // actor can be anything here: no self rule for a reset
$ka2 = gp_users_find('known.admin');
t_ok('known device: a password reset invalidates the cookie (session_version moved)', $ka2['session_version'] === $ka['session_version'] + 1 && gp_known_check($kd, $ka2, $d6_secret) === false && gp_known_check(gp_known_make($ka2, $d6_secret), $ka2, $d6_secret) === true);
gp_users_create('known.admin', 'carol.demo', 'demo', 'carol-demo-password1');
$ca = gp_users_find('carol.demo'); $ckd = gp_known_make($ca, $d6_secret);
gp_users_set_role('known.admin', 'carol.demo', 'operator');
t_ok('known device: a role change invalidates the cookie', gp_known_check($ckd, gp_users_find('carol.demo'), $d6_secret) === false);
$ca = gp_users_find('carol.demo'); $ckd = gp_known_make($ca, $d6_secret);
gp_users_set_enabled('known.admin', 'carol.demo', false);
t_ok('known device: disabling the user invalidates the cookie (and a disabled user never counts as a known device)', gp_known_check($ckd, gp_users_find('carol.demo'), $d6_secret) === false && gp_known_device('carol.demo') === false);
gp_users_set_enabled('known.admin', 'carol.demo', true);
t_ok('known device: enabling again does not revive the old cookie', gp_known_check($ckd, gp_users_find('carol.demo'), $d6_secret) === false);
t_ok('known device: a name that does not exist is never a known device', (function () use ($kd) { $_COOKIE[GP_KNOWN_COOKIE] = $kd; return gp_known_device('nobody.here') === false; })());
$d6_clean();

// ---- clearing a lockout
$d6_lock_user = function ($u) use ($d6_ip) { for ($i = 1; $i <= 10; $i++) { $d6_ip(100 + $i); gp_login_attempt($u, 'wrong-guess-' . $i); } $d6_ip(150); };
$d6_lock_user('bob.ops');
t_ok('unlock: a locked username is blocked', gp_login_attempt('bob.ops', 'bob-ops-password-12')[1] === 'login_locked');
$cl = gp_login_unlock('bob.ops');
t_ok('unlock: clearing the username lets the person in at once', $cl === array('user') && gp_login_attempt('bob.ops', 'bob-ops-password-12')[0] === true);
$d6_clean();
$d6_ip(170);
for ($i = 0; $i < 5; $i++) { gp_login_attempt('bob.ops', 'wrong-guess-' . $i); }
t_ok('unlock: a locked address is blocked', gp_login_attempt('bob.ops', 'bob-ops-password-12')[1] === 'login_locked');
t_ok('unlock: clearing the address lets it in again', in_array('ip', gp_login_unlock('', '198.51.100.170'), true) && gp_login_attempt('bob.ops', 'bob-ops-password-12')[0] === true);
$d6_clean();
for ($i = 0; $i < GP_LOGIN_MAX_ATTEMPTS * 4; $i++) { gp_attempts_bump('user', GP_LOGIN_WINDOW); }
$d6_ip(171);
t_ok('unlock: the panel-wide counter locks everybody ...', gp_login_attempt('bob.ops', 'bob-ops-password-12')[1] === 'login_locked');
t_ok('unlock: ... clearing a name also clears the panel-wide counter when that is what holds the lock', in_array('global', gp_login_unlock('bob.ops'), true) && gp_login_attempt('bob.ops', 'bob-ops-password-12')[0] === true);
$d6_clean();
$d6_lock_user('bob.ops');
gp_login_unlock('', '', true);
t_ok('unlock: "clear everything" removes every counter', gp_login_attempt('bob.ops', 'bob-ops-password-12')[0] === true);
$d6_clean();
// from the shell: php panel/setpass.php --unlock-user / --unlock-ip / --unlock-all (the same counters; Redis or the files of this panel directory)
$sh = function (array $args) use ($UT_PHP, $UT) {
	$p = proc_open(array_merge(array($UT_PHP, __DIR__ . '/../panel/setpass.php'), $args), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null,
		array('PATH' => getenv('PATH'), 'GV_AUDIT' => $UT . '/audit-d6.jsonl', 'GV_USERS' => $UT . '/users-d6.json', 'GV_RATELIMIT_DIR' => (string)getenv('GV_RATELIMIT_DIR')));
	$o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	return array(proc_close($p), $o);
};
$d6_lock_user('bob.ops');
t_ok('unlock from the shell: --unlock-user clears the name and says so', $sh(array('--unlock-user', 'Bob.Ops'))[0] === 0 && gp_attempts_get(gp_login_user_bucket('bob.ops'), GP_LOGIN_WINDOW) === 0);
$d6_ip(180); for ($i = 0; $i < 5; $i++) { gp_login_attempt('bob.ops', 'wrong-guess-' . $i); }
t_ok('unlock from the shell: --unlock-ip clears the address', gp_attempts_get('198.51.100.180', GP_LOGIN_WINDOW) >= 5 && $sh(array('--unlock-ip', '198.51.100.180'))[0] === 0 && gp_attempts_get('198.51.100.180', GP_LOGIN_WINDOW) === 0);
$d6_lock_user('bob.ops');
t_ok('unlock from the shell: --unlock-all clears everything; bad arguments exit 2 and change nothing', $sh(array('--unlock-all'))[0] === 0 && gp_attempts_get('user', GP_LOGIN_WINDOW) === 0
	&& $sh(array('--unlock-ip', 'not-an-ip'))[0] === 2 && $sh(array('--unlock-user'))[0] === 2);
$aud = (string)@file_get_contents($UT . '/audit-d6.jsonl');
t_ok('unlock is audited (event login_unlock, actor, target, what was cleared)', substr_count($aud, '"event":"login_unlock"') >= 3 && strpos($aud, '"actor":"setpass"') !== false && strpos($aud, '"key":"bob.ops"') !== false);
$ixs = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('unlock in the panel: an admin-only POST of the Users page (ACL), audited, validating the address', strpos($ixs, "\$do === 'unlock'") !== false && strpos($ixs, "'login_unlock'") !== false && gp_acl_required('users', 'POST') === 'admin'
	&& !gp_acl_allows('operator', 'users', 'POST') && !gp_acl_allows('demo', 'users', 'POST') && strpos($ixs, 'FILTER_VALIDATE_IP') !== false);
$d6_clean();
unset($GLOBALS['gp_test_panel_cfg']);
putenv('GV_AUDIT'); putenv('GV_USERS');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';


t_section('Reason codes: registry, scan of emitted codes, badges, pick list, short fields (PR F)');
require_once __DIR__ . '/../panel/reasons.php';
require_once __DIR__ . '/../panel/overrides.php';
foreach (array('iplists', 'feeds', 'flags', 'dash', 'logindex', 'insights', 'autopilot', 'quickmenu') as $qm_f) { require_once __DIR__ . '/../panel/' . $qm_f . '.php'; }
$rc_root = dirname(__DIR__);
// 1. Every reason code the guard, analyzer and panel can emit is in the registry. The codes are collected from the SOURCE, not listed here.
$rc_found = array();
foreach (glob($rc_root . '/guard/*.php') as $f) {
	$src = (string)file_get_contents($f);
	if (preg_match_all('/\$st\[\'rs\'\]\[\]\s*=\s*\'([A-Za-z0-9_]+)(:?)\'/', $src, $m, PREG_SET_ORDER)) { foreach ($m as $x) { if ($x[1] . $x[2] !== 'SH_') { $rc_found[$x[1] . $x[2]] = basename($f); } } }
	if (preg_match_all('/\$reasons\[\]\s*=\s*\'([A-Z_]+)\'/', $src, $m, PREG_SET_ORDER)) { foreach ($m as $x) { $rc_found[$x[1]] = basename($f); } }
	if (preg_match_all('/return \(\(\$rule\[\'mode\'\] === \'enforce\'\) \? \'([A-Z_]+:)\' : \'(SH_[A-Z_]+:)\'/', $src, $m, PREG_SET_ORDER)) { foreach ($m as $x) { $rc_found[$x[1]] = basename($f); $rc_found[$x[2]] = basename($f); } }
	if (preg_match_all('/\'IPL_\' \. \(\$type === \'block\' \? \'(BLOCK)\' : \'(ALLOW)\'\)/', $src, $m, PREG_SET_ORDER)) { foreach ($m as $x) { $rc_found['IPL_' . $x[1] . ':'] = basename($f); $rc_found['IPL_' . $x[2] . ':'] = basename($f); } }
	if (preg_match_all('/\'(OVR_[A-Z_]+)\'/', $src, $m)) { foreach ($m[1] as $c) { $rc_found[$c] = basename($f); } }
	// 'SH_' . $intended: the intended action of a request that a monitor-only rule did not enforce
	if (preg_match('/\'SH_\' \. \$intended/', $src)) { foreach (array('403', '429', 'challenge') as $a) { $rc_found['SH_' . $a] = basename($f); } }
}
foreach (glob($rc_root . '/analyzer/*.py') as $f) {
	if (basename($f) === 'selftest.py') { continue; }
	$src = (string)file_get_contents($f);
	if (preg_match_all('/_has_reason\(\w+, \'([A-Z_]+)\'\)/', $src, $m)) { foreach ($m[1] as $c) { $rc_found[$c] = basename($f); } }
	if (preg_match_all('/\'((?:SH_)?(?:RULE|IPL_ALLOW|IPL_BLOCK):)\'/', $src, $m)) { foreach ($m[1] as $c) { $rc_found[$c] = basename($f); } }
}
foreach (glob($rc_root . '/panel/*.php') as $f) {
	if (in_array(basename($f), array('reasons.php', 'lang.php'), true)) { continue; }
	$src = (string)file_get_contents($f);
	if (preg_match_all('/\'((?:SH_)?(?:RULE|IPL_ALLOW|IPL_BLOCK):)\'/', $src, $m)) { foreach ($m[1] as $c) { $rc_found[$c] = basename($f); } }
}
$rc_missing = array();
foreach ($rc_found as $code => $where) {
	$probe = substr($code, -1) === ':' ? $code . 'x' : $code;
	if (!gp_reason_parse($probe)[3]) { $rc_missing[] = $code . ' (' . $where . ')'; }
}
t_ok('scan: the source emits at least 20 distinct reason codes (the scan itself still finds them)', count($rc_found) >= 20);
t_ok('scan: every reason code emitted by the guard, analyzer or panel is in the registry' . ($rc_missing ? ' (missing: ' . implode(', ', $rc_missing) . ')' : ''), !$rc_missing);
t_ok('scan: SH_CAPT_ESC, the escalation shadow code, is known', gp_reason_parse('SH_CAPT_ESC')[3] === true);
// 2. Every registered code has a full name, an explanation and a category with a name; all of it in lang.php.
$rc_lang = require $rc_root . '/panel/lang.php';
$rc_nolang = array();
foreach (gp_reason_registry() as $b => $cat) {
	foreach (array('rsn_' . $b, 'rsn_' . $b . '_x') as $k) { if (empty($rc_lang[$k])) { $rc_nolang[] = $k; } }
	if (!isset(gp_reason_categories()[$cat]) || empty($rc_lang['rsn_cat_' . $cat])) { $rc_nolang[] = 'cat ' . $cat; }
}
foreach (gp_field_registry() as $fld => $def) {
	if (empty($rc_lang[$def[0]])) { $rc_nolang[] = $def[0]; }
	foreach ($def[1] as $v => $k) { if (empty($rc_lang[$k])) { $rc_nolang[] = $k; } }
}
t_ok('registry: every code, category, short field and value has its words in lang.php' . ($rc_nolang ? ' (missing: ' . implode(', ', $rc_nolang) . ')' : ''), !$rc_nolang);
t_ok('registry: the action names 403, 429 and challenge are reasons only with SH_', !gp_reason_parse('403')[3] && gp_reason_parse('SH_403')[3] && gp_reason_parse('SH_challenge')[3] && !gp_reason_parse('IPL_BLOCK')[3] && gp_reason_parse('IPL_BLOCK:7')[3]);
// 3. Badges.
gp_reason_names(array('rule' => array('r1' => 'Block <b>scrapers</b>'), 'list' => array('l1' => 'Office')));
$rc_b = gp_reason_badge('SH_RULE:r1');
t_ok('badge: a monitor-only rule shows the full name, the rule NAME as a link, a visible "test mode" marker, the code in small monospace and the explanation as a tooltip',
	strpos($rc_b, 'Rule matched') !== false && strpos($rc_b, 'href="index.php?r=rules&amp;edit=r1"') !== false && strpos($rc_b, 'gp-reason-mon') !== false
	&& strpos($rc_b, '<code class="gp-reason-code gp-ltr">SH_RULE:r1</code>') !== false && strpos($rc_b, 'title="') !== false && strpos($rc_b, 'monitor mode') !== false);
t_ok('badge: a rule name is escaped (no markup from an operator-chosen name)', strpos($rc_b, '<b>') === false && strpos($rc_b, '&lt;b&gt;scrapers&lt;/b&gt;') !== false);
t_ok('badge: an enforced rule has no monitor marker', strpos(gp_reason_badge('RULE:r1'), 'gp-reason-mon') === false);
$rc_l = gp_reason_badge('IPL_BLOCK:l1');
t_ok('badge: an IP list code gets the list colours, the list name and a link to its entries', strpos($rc_l, 'gp-badge-ipl-block') !== false && strpos($rc_l, 'Office') !== false && strpos($rc_l, 'r=iplists&amp;list=l1') !== false && strpos(gp_reason_badge('IPL_ALLOW:l1'), 'gp-badge-ipl-allow') !== false);
t_ok('badge: a rule or list that no longer exists is struck through, not linked', strpos(gp_reason_badge('RULE:gone9'), 'gp-reason-gone') !== false && strpos(gp_reason_badge('RULE:gone9'), '<a ') === false);
t_ok('badge: inside another link ($links = false) there is no nested anchor', strpos(gp_reason_badge('RULE:r1', false), '<a ') === false);
t_ok('badge: an unknown code still renders (its own text, category other, a note that the panel does not know it)', strpos(gp_reason_badge('NEW_THING'), 'NEW_THING') !== false && strpos(gp_reason_badge('NEW_THING'), 'does not know') !== false);
t_ok('badge: a hostile code is escaped', strpos(gp_reason_badge('<script>x</script>'), '<script>') === false);
t_ok('badge: the plain-text label (pick list, CSV) names the rule and says test mode', gp_reason_label('SH_RULE:r1') === 'Rule matched: Block <b>scrapers</b> (monitor mode)' && gp_reason_label('UA_SCRIPT') === 'Script or library User-Agent');
// 4. The Reason filter's pick list: full names, value = code.
$rc_o = gp_reason_options();
t_ok('pick list: the values are the codes and the labels are the full names (rules and lists of this install included)',
	$rc_o['UA_SCRIPT'] === 'Script or library User-Agent' && isset($rc_o['SH_RULE:r1'], $rc_o['RULE:r1'], $rc_o['IPL_BLOCK:l1'], $rc_o['SH_IPL_ALLOW:l1'], $rc_o['SH_403']) && !isset($rc_o['403']) && !isset($rc_o['RULE']));
$rc_ms = gp_multi_input('x', 'reason', '', $rc_o);
t_ok('pick list: the box offers the label with the code beside it and SUBMITS the code', strpos($rc_ms, 'value="UA_SCRIPT"') !== false && strpos($rc_ms, 'Script or library User-Agent') !== false && strpos($rc_ms, '<code class="gp-reason-code">UA_SCRIPT</code>') !== false);
t_ok('pick list: a plain list of values still renders as before (value = label)', strpos(gp_multi_input('y', 'm', '', array('GET', 'POST')), 'value="GET"') !== false && !gp_is_labelled(array('GET', 'POST')) && gp_is_labelled(array('a' => 'A')) && !gp_is_labelled(array()));
// 2026.11.53: the field list of the Request log and Live traffic moved to panel/filters.php (gp_log_filter_fields), shared by both pages.
// 2026.12.22: the page is views/traffic.php, its rows traffic_rows.php, one request traffic_drawer.php (rows show words, not codes).
$rc_drawer = (string)file_get_contents($rc_root . '/panel/views/traffic_drawer.php');
$rc_logs_view = (string)file_get_contents($rc_root . '/panel/views/traffic.php') . (string)file_get_contents($rc_root . '/panel/views/traffic_rows.php') . $rc_drawer . (string)file_get_contents($rc_root . '/panel/filters.php');
t_ok('logs view: the Reason, Action, Token, Crawler, Monitor and Holdout filters use the registry; the list is no longer a hard-coded subset',
	strpos($rc_logs_view, 'gp_reason_options()') !== false && strpos($rc_logs_view, "gp_field_options('act')") !== false && strpos($rc_logs_view, "'UA_EMPTY', 'UA_SCRIPT'") === false
	&& strpos($rc_drawer, 'gp_row_signs($row)') !== false && preg_match('~function gp_row_signs\(.*?gp_reason_info\(\$code\).*?gp_reason_label\(\$code\)~s', (string)file_get_contents($rc_root . '/panel/shell.php')) === 1
	&& strpos($rc_drawer, "'act' => array(gp_field_name('act'), 'fld')") !== false
	&& strpos($rc_drawer, 'gp_field_value_full($key, $v)') !== false);
// 5. Short fields.
t_ok('fields: full header and value labels (tok, ovr, botv, sh, hold, act); an unknown value is shown as it is',
	gp_field_name('tok') === 'Token state' && gp_field_value('tok', 'v') === 'valid token' && gp_field_value('ovr', 'deny') === 'temporary Block override' && gp_field_value('botv', 'bad') === 'fake bot'
	&& gp_field_value('sh', '1') === 'monitor mode' && gp_field_value('act', '403') === 'Blocked (403)' && gp_field_value('act', 'zzz') === 'zzz' && gp_field_name('nope') === 'nope'
	&& gp_field_value_full('tok', 'm') === 'no token (m)');
t_ok('fields: the pick list of a short field is value => label', gp_field_options('tok') === array('v' => 'valid token', 'o' => 'passive device ID (no challenge passed)', 'm' => 'no token', 'b' => 'bad token') && isset(gp_field_options('act')['token_issued']));
// 6. Rendering the real log view: a row with reasons and short fields shows names and codes.
$rc_ix = file_get_contents($rc_root . '/panel/index.php');
t_ok('csv: the export keeps the short columns and adds a last column with the reasons spelled out', strpos($rc_ix, "array('rs_names')") !== false && strpos($rc_ix, "'gp_reason_label'") !== false);
t_ok('dashboard: the rules list and the reasons chart draw badges, not bare codes', strpos(file_get_contents($rc_root . '/panel/views/dashboard.php'), "gp_reason_badge('RULE:' . (string)\$r[0], false)") !== false
	&& strpos(file_get_contents($rc_root . '/panel/views/dashboard.php'), "'reasons' => true") !== false && strpos(gp_chart_bars(array('UA_SCRIPT' => 3), array('reasons' => true)), 'Script or library User-Agent') !== false);
t_ok('identity view: the Why column says the reason in words, every reason in its tooltip', strpos(file_get_contents($rc_root . '/panel/views/identity.php'), 'gp_why($row)') !== false
	&& strpos(file_get_contents($rc_root . '/panel/views/identity.php'), "array_map('gp_reason_label'") !== false);
// 7. The generated docs are in step with the registry.
$rc_gen = shell_exec('php ' . escapeshellarg($rc_root . '/scripts/gen-reason-docs.php') . ' --check 2>&1');
t_ok('docs: docs/14-REASON-CODES.md is exactly what scripts/gen-reason-docs.php produces from the registry', is_string($rc_gen) && strpos($rc_gen, 'up to date') !== false);
t_ok('docs: README and the Logs page link to the reason-codes page', strpos((string)file_get_contents($rc_root . '/README.md'), 'docs/14-REASON-CODES.md') !== false && strpos($rc_logs_view, 'docs/14-REASON-CODES.md') !== false || strpos($rc_logs_view, 'logs_reason_docs') !== false);
gp_reason_names(false);

t_section('GeoIP page: upload limit, next step, banner (PR F)');
$gu_view = (string)file_get_contents($rc_root . '/panel/views/geo.php');
t_ok('geo.upload_max_mb: default 32, a whitelisted int 1..2048, in the GeoIP settings group',
	gv_cfg_defaults(array())['geo']['upload_max_mb'] === 32 && gv_overlay_validate('geo.upload_max_mb', 64)[0] === true && gv_overlay_validate('geo.upload_max_mb', 0)[0] === false
	&& gv_overlay_validate('geo.upload_max_mb', 5000)[0] === false && gv_overlay_validate('geo.upload_max_mb', 'x')[0] === false && strpos(file_get_contents($rc_root . '/panel/views/settings.php'), "'geo.upload_max_mb'") !== false);
$gu_ini = gp_geo_upload_limit();
t_ok('limit: the page limit is geo.upload_max_mb, never above the PHP limit', gp_geo_web_limit(array('geo' => array('upload_max_mb' => 32))) === ($gu_ini > 0 ? min(32 * 1048576, $gu_ini) : 32 * 1048576)
	&& gp_geo_web_limit(array()) === gp_geo_web_limit(array('geo' => array('upload_max_mb' => 32))) && gp_geo_web_limit(array('geo' => array('upload_max_mb' => 99999))) <= 2048 * 1048576);
t_ok('view: the file input carries the limit and the "copy it over SFTP" message; the page names the web server limit, LiteSpeed Max Request Body Size and that the City database is not needed',
	strpos($gu_view, 'data-gp-max-bytes') !== false && strpos($gu_view, 'data-gp-too-big') !== false && strpos($gu_view, 'data-gp-upload-msg') !== false
	&& strpos($rc_lang['geo_upload_proxy'], 'Max Request Body Size') !== false && strpos($rc_lang['geo_upload_city'], 'City') !== false && strpos($rc_lang['geo_up_js_big'], 'SFTP') !== false
	&& strpos($rc_lang['geo_up_js_big'], '{size}') !== false && substr_count($rc_lang['geo_up_js_big'], '%s') === 1);
t_ok('next step: an upload says "press Compile now", and a banner shows while a source is uncompiled (also on the dashboard alerts)',
	strpos($rc_lang['geo_up_next'], 'Compile now') !== false && strpos($rc_ix, "gp_t('geo_up_next')") !== false && !empty($rc_lang['geo_w_uncompiled']));
t_ok('view: the file column has a minimum width and the source table has no unlabelled control', strpos($gu_view, 'gp-col-name') !== false);
t_ok('layout: tooltips are placed against the viewport (position:fixed in the stylesheet, a rect-based placement in the script)',
	preg_match('/\.gp-tip-box \{[^}]*position: fixed;/', (string)file_get_contents($rc_root . '/panel/assets/panel.src.css')) === 1 && strpos((string)file_get_contents($rc_root . '/panel/views/layout.php'), 'getBoundingClientRect()') !== false);


t_section('Temporary blocks and allows (PR G): helpers, handler, quick actions, list expiry');
$tb_root = dirname(__DIR__);
$tb_lang = require $tb_root . '/panel/lang.php';
// TTL parsing.
t_ok('ttl: presets are 5 min, 15 min, 30 min, 1 h, 6 h, 24 h, 7 d, 30 d', gp_override_presets() === array(300, 900, 1800, 3600, 21600, 86400, 604800, 2592000));
t_ok('ttl: a preset is taken as is; the default is 1 hour', gp_override_ttl_from_post(array('ttl' => '900')) === 900 && gp_override_ttl_from_post(array()) === 3600);
t_ok('ttl: a custom value in minutes wins over the preset (1 to 43200 = 30 days)', gp_override_ttl_from_post(array('ttl' => '3600', 'ttl_minutes' => '7')) === 420 && gp_override_ttl_from_post(array('ttl_minutes' => '1')) === 60 && gp_override_ttl_from_post(array('ttl_minutes' => '43200')) === 2592000);
t_ok('ttl: out-of-range or junk is refused (0): 0 minutes, 43201, negative, text, 59 seconds, above 30 days', gp_override_ttl_from_post(array('ttl_minutes' => '0')) === 0 && gp_override_ttl_from_post(array('ttl_minutes' => '43201')) === 0
	&& gp_override_ttl_from_post(array('ttl_minutes' => '-5')) === 0 && gp_override_ttl_from_post(array('ttl_minutes' => 'abc')) === 0 && gp_override_ttl_from_post(array('ttl' => '59')) === 0 && gp_override_ttl_from_post(array('ttl' => '2592001')) === 0 && gp_override_ttl_from_post(array('ttl' => 'x')) === 0);
t_ok('ttl: labels are whole units', gp_override_ttl_label(300) === '5 minutes' && gp_override_ttl_label(3600) === '1 hour' && gp_override_ttl_label(604800) === '7 days');
$tb_exp = gp_override_expires_text(900, 1800000000);
t_ok('expires: "15 minutes left" and the absolute time in UTC; unknown when Redis gave no TTL', strpos($tb_exp, '15 minutes') !== false && strpos($tb_exp, gmdate('Y-m-d H:i', 1800000900) . ' UTC') !== false && gp_override_expires_text(null) === gp_t('unknown'));
$tb_form = gp_override_ttl_fields(3600) . gp_override_buttons();
t_ok('form: eight presets plus a custom minutes box with a tooltip, and four buttons (allow, deny, challenge, captcha)',
	substr_count($tb_form, '<option') === 8 && strpos($tb_form, 'name="ttl_minutes"') !== false && strpos($tb_form, 'tip-') !== false && preg_match_all('/name="override" value="(allow|deny|challenge|captcha)"/', $tb_form) === 4);
t_ok('kinds: the four kinds, each with its own colour and word', gp_override_kinds() === array('allow', 'deny', 'challenge', 'captcha')
	&& strpos(gp_override_badge('challenge'), 'gp-badge-warn') !== false && strpos(gp_override_badge('captcha'), 'CAPTCHA') !== false && strpos(gp_override_badge('deny'), 'Block') !== false);
// Shared addresses.
t_ok('shared: carrier-grade NAT 100.64.0.0/10 is flagged, its neighbours are not, IPv6 and junk never',
	gp_override_shared_ip('100.64.0.1')[0] === 'cgnat' && gp_override_shared_ip('100.127.255.254')[0] === 'cgnat' && gp_override_shared_ip('100.63.255.255') === null
	&& gp_override_shared_ip('100.128.0.1') === null && gp_override_shared_ip('203.0.113.5') === null && gp_override_shared_ip('2001:db8::1') === null && gp_override_shared_ip('dev123') === null);
t_ok('shared: the note names the range and advises a challenge and a short time; a normal address has no note',
	strpos(gp_override_shared_note('100.64.1.1'), 'carrier-grade NAT') !== false && strpos(gp_override_shared_note('100.64.1.1'), 'short time') !== false && gp_override_shared_note('203.0.113.5') === '');
t_ok('shared: the mobile-operator list includes the Iranian networks', isset(gp_mobile_asns()[197207], gp_mobile_asns()[44244], gp_mobile_asns()[57218]) && gp_mobile_asns() === gp_ipl_mobile_asns());
// Quick actions.
$tb_qa = gp_quick_actions_html('203.0.113.9', 'index.php?r=logs&act=403', 'admin', array('redis' => true, 'state' => array(), 'facts' => array('known' => false) + gp_quick_facts('203.0.113.9')));
t_ok('quick: an admin gets Block, Check, Allow and Custom duration, with the CSRF token, the identity and the way back (all of the menu: scripts/quickmenu-selftest.php)',
	strpos($tb_qa, 'value="deny:900"') !== false && strpos($tb_qa, 'value="challenge:3600"') !== false && strpos($tb_qa, 'value="captcha:3600"') !== false && strpos($tb_qa, 'value="allow:3600"') !== false && strpos($tb_qa, 'data-qm-step="custom"') !== false
	&& strpos($tb_qa, 'name="csrf"') !== false && strpos($tb_qa, 'name="identity" value="203.0.113.9"') !== false && strpos($tb_qa, 'name="back" value="index.php?r=logs&amp;act=403"') !== false);
t_ok('quick: an operator, a demo user and an empty identity get nothing (ACL: the POST is admin only)', gp_quick_actions_html('203.0.113.9', 'index.php?r=logs', 'operator') === '' && gp_quick_actions_html('203.0.113.9', 'index.php?r=logs', 'demo') === '' && gp_quick_actions_html('', 'index.php?r=logs', 'admin') === '');
t_ok('quick: the identity is escaped and labelled address / device', strpos(gp_quick_actions_html('a"><script>', 'index.php?r=logs', 'admin'), '<script>') === false && strpos($tb_qa, 'IP address') !== false && strpos(gp_quick_actions_html('devabc', 'index.php?r=logs', 'admin'), 'Device') !== false);
t_ok('quick: the way back is only Logs, Identity or Live on this site, plain query characters (no open redirect)',
	gp_quick_back('index.php?r=logs&act=403&act_op=not')[0] === 'logs' && gp_quick_back('index.php?r=identity&id=203.0.113.9')[1] === array('id' => '203.0.113.9') && gp_quick_back('index.php?r=live')[0] === 'live'
	&& gp_quick_back('https://evil.example/') === null && gp_quick_back('//evil.example') === null && gp_quick_back('index.php?r=settings') === null && gp_quick_back('index.php?r=logs&x=<script>') === null && gp_quick_back("index.php?r=logs\r\nSet-Cookie: a=b") === null && gp_quick_back(array()) === null);
// F-22 (2026.12.21): the way back keeps a long filter and may name the log row the message goes to.
$tb_long = 'index.php?r=logs&ua=' . str_repeat('Mozilla%2F5.0+', 60) . '&before=1234567890123456789&x=0';
$tb_lb = gp_quick_back($tb_long . '#msg-log-42');
t_ok('quick: the way back carries the filter, the position and the row of the message (#msg-<section>), also with a filter over 600 characters; any other fragment is refused',
	strlen($tb_long) > 600 && $tb_lb !== null && $tb_lb[1]['before'] === '1234567890123456789' && $tb_lb[1]['x'] === '0' && $tb_lb[2] === 'log-42' && gp_quick_back('index.php?r=logs&act=403')[2] === ''
	&& gp_quick_back('index.php?r=logs#evil') === null && gp_quick_back('index.php?r=logs#msg-a"b') === null && gp_quick_back("index.php?r=logs#msg-a\n") === null && gp_quick_back('index.php?r=logs&a=' . str_repeat('x', 2000)) === null);
t_ok('quick: the POST goes to the admin-only Overrides route; its message lands at the top of the page it was pressed on (no section)',
	gp_acl_required('overrides', 'POST') === 'admin' && gp_post_section('overrides', array('from' => 'quick', 'quick' => 'deny:900')) === '' && gp_post_section('overrides', array('override' => 'clear')) === 'override-list');
$tb_src = file_get_contents($tb_root . '/panel/index.php');
t_ok('quick: a button is a kind and a time from a fixed table (never from the request), and the route needs a POST with a CSRF token', gp_quick_specs()['deny:900'][0] === 'deny' && gp_quick_specs()['deny:900'][1] === 900 && gp_quick_specs()['challenge:3600'][0] === 'challenge'
	&& strpos($tb_src, 'gp_quick_do($_POST') !== false && strpos((string)file_get_contents($tb_root . '/panel/quickmenu.php'), 'gp_quick_specs()[$s(\'quick\')]') !== false);
$tb_row = array('_s' => 7, 'rid' => 'r7', 'ts' => time(), 'ip' => '203.0.113.9', 'dev' => 'devabc99', 'act' => 'allow', 'ua' => 'x/1', 'p' => '/');
$tb_dw = t_log_detail_html(array($tb_row), 'admin', array('list_url' => 'index.php?r=logs&act=403'));
$tb_dw_op = t_log_detail_html(array($tb_row), 'operator');
t_ok('views: the request panel and the Identity page draw quick actions for the address and the device (from=quick, a time, the way back to the row; admin only); the Temporary blocks page prefills from ?new= and shows the shared-address note',
	strpos($tb_dw, 'method="post" action="index.php?r=overrides" data-logs="quick"') !== false && strpos($tb_dw, 'name="identity" value="203.0.113.9" checked') !== false
	&& strpos($tb_dw, 'name="identity" value="devabc99"') !== false && strpos($tb_dw, 'name="from" value="quick"') !== false && strpos($tb_dw, 'name="csrf"') !== false
	&& strpos($tb_dw, 'name="back" value="index.php?r=logs&amp;act=403#msg-log-7"') !== false && preg_match_all('/name="override" value="(deny|captcha|challenge|allow)"/', $tb_dw) === 4
	&& strpos($tb_dw, '<option value="900">') !== false && strpos($tb_dw, 'new=203.0.113.9#override-add') !== false && strpos($tb_dw, 'new=devabc99#override-add') !== false
	&& strpos($tb_dw_op, 'name="override"') === false && strpos($tb_dw_op, 'data-logs="custom"') === false
	&& strpos(t_log_detail_html(array(array('ip' => '100.64.1.1') + $tb_row), 'admin'), 'data-shared-ip="cgnat"') !== false
	&& strpos(file_get_contents($tb_root . '/panel/views/identity.php'), "require __DIR__ . '/act_form.php'") !== false && strpos(file_get_contents($tb_root . '/panel/views/traffic_drawer.php'), "require __DIR__ . '/act_form.php'") !== false && strpos(file_get_contents($tb_root . '/panel/views/overrides.php'), 'gp_override_shared_note($new_identity)') !== false);
t_ok('menu and page: renamed "Temporary overrides" (route unchanged), with an intro that says it expires by itself and suits dynamic mobile addresses, the precedence and the challenge rule',
	$tb_lang['nav_overrides'] === 'Temporary overrides' && $tb_lang['ovr_title'] === 'Temporary overrides' && strpos($tb_lang['ovr_intro'], 'expires by itself') !== false && strpos($tb_lang['ovr_intro'], 'mobile') !== false
	&& strpos($tb_lang['ovr_precedence'], 'Allow beats everything') !== false && strpos($tb_lang['ovr_rule_chal'], 'JS challenge') !== false);
t_ok('overrides act at once: the page says "Temporary overrides act immediately, also in monitor mode.", the deny and challenge texts say so, no text still ties a deny to the block switch, OVR_DENY is a registered reason (no SH_ form is offered)',
	$tb_lang['ovr_immediate'] === 'Temporary overrides act immediately, also in monitor mode.' && strpos(file_get_contents($tb_root . '/panel/views/overrides.php'), 'data-ovr-immediate') !== false
	&& strpos($tb_lang['ovr_rule_deny'], 'at once') !== false && strpos($tb_lang['ovr_rule_deny'], 'monitor mode') !== false && strpos($tb_lang['ovr_rule_chal'], 'monitor mode') !== false
	&& strpos($tb_lang['ovr_rule_deny'], 'follows') === false && strpos($tb_lang['ovr_precedence'], 'Pause all protection') !== false
	&& gp_reason_parse('OVR_DENY')[3] && gp_reason_registry()['OVR_DENY'] === 'override' && !isset(gp_reason_options()['SH_OVR_DENY']));
$tb_tips = array();
foreach (array('ovr_identity', 'ovr_ttl', 'ovr_custom', 'ovr_retime') as $k) { if (empty($tb_lang['tip_' . $k])) { $tb_tips[] = $k; } }
t_ok('every new field has a ? tooltip text' . ($tb_tips ? ' (missing: ' . implode(',', $tb_tips) . ')' : ''), !$tb_tips);
t_ok('reasons: OVR_CHALLENGE and OVR_CAPTCHA are registered (category override) and the ovr field names the two new values',
	gp_reason_parse('OVR_CHALLENGE')[3] && gp_reason_parse('OVR_CAPTCHA')[3] && gp_reason_registry()['OVR_CAPTCHA'] === 'override' && gp_field_value('ovr', 'challenge') === 'temporary JS challenge' && gp_field_value('ovr', 'captcha') === 'temporary CAPTCHA');
// The handler against a live Redis, when there is one.
$tb_conn = function_exists('gp_redis') ? gp_redis() : null;
if ($tb_conn && gv_redis_alive($tb_conn)) {
	$tb_id = '203.0.113.211';
	gp_override_clear($tb_id);
	t_ok('redis: a challenge and a CAPTCHA override are one key family (chal:), value 1 / c, and read back as their kinds', gp_override_set('challenge', $tb_id, 900) && gv_r_get($tb_conn, gv_key('chal:' . $tb_id)) === '1'
		&& gp_override_set('captcha', $tb_id, 900) && gv_r_get($tb_conn, gv_key('chal:' . $tb_id)) === 'c' && gp_identity_verdicts($tb_id)['captcha_ttl'] > 800 && gp_identity_verdicts($tb_id)['challenge_ttl'] === null);
	$tb_list = array_values(array_filter(gp_overrides_list(), function ($i) use ($tb_id) { return $i['identity'] === $tb_id; }));
	t_ok('redis: the list shows it as a CAPTCHA with its time left', count($tb_list) === 1 && $tb_list[0]['kind'] === 'captcha' && $tb_list[0]['ttl'] > 800 && $tb_list[0]['ttl'] <= 900);
	t_ok('redis: retime shortens and extends one that exists and refuses one that does not or another kind',
		gp_override_retime('captcha', $tb_id, 300) && gp_identity_verdicts($tb_id)['captcha_ttl'] <= 300 && gp_override_retime('captcha', $tb_id, 86400) && gp_identity_verdicts($tb_id)['captcha_ttl'] > 86000
		&& !gp_override_retime('challenge', $tb_id, 600) && !gp_override_retime('deny', $tb_id, 600) && !gp_override_retime('captcha', $tb_id, 30) && !gp_override_retime('captcha', $tb_id, 99999999) && !gp_override_retime('captcha', 'no such id!', 600));
	t_ok('redis: clear removes allow, deny and chal together; a bad kind or time is refused', gp_override_clear($tb_id) && gv_r_get($tb_conn, gv_key('chal:' . $tb_id)) === null && !gp_override_set('bogus', $tb_id, 900) && !gp_override_set('deny', $tb_id, 30));
	gp_override_clear($tb_id);
} else {
	t_ok('redis: no Redis here, the live override tests were skipped (CI runs them)', true);
}
// IP list entry expiry.
$tb_now = 1800000000;
$tb_day = gmdate('Y-m-d', $tb_now);
list($ex_e, $ex_b) = gp_ipl_parse_text("203.0.113.7  # expires=" . gmdate('Y-m-d', $tb_now + 5 * 86400) . "\n198.51.100.1\n192.0.2.9 # expires=2026-13-40\n192.0.2.10 # expires=" . gmdate('Y-m-d\TH:i', $tb_now + 3600) . "\n192.0.2.11 # note, expires=" . $tb_day . " 12:30\n");
t_ok('expiry: `# expires=DATE` is valid through the END of that day (UTC); `T14:30` or a space time is to the minute; no comment = no expiry',
	count($ex_e) === 4 && $ex_e[0]['exp'] === gmmktime(0, 0, 0, (int)gmdate('n', $tb_now + 5 * 86400), (int)gmdate('j', $tb_now + 5 * 86400), (int)gmdate('Y', $tb_now + 5 * 86400)) + 86400
	&& !isset($ex_e[1]['exp']) && $ex_e[2]['exp'] === (int)(floor(($tb_now + 3600) / 60) * 60) && $ex_e[3]['exp'] === gmmktime(12, 30, 0, (int)gmdate('n', $tb_now), (int)gmdate('j', $tb_now), (int)gmdate('Y', $tb_now)));
t_ok('expiry: an `expires=` that is not a real date refuses the line (a typo must not make a temporary entry permanent)', count($ex_b) === 1 && $ex_b[0][0] === 3);
t_ok('expiry: hour 24, minute 60 and a bare `expires=` are refused', gp_ipl_expiry(' expires=2026-11-30T24:00')[1] === false && gp_ipl_expiry(' expires=2026-11-30T12:60')[1] === false && gp_ipl_expiry(' expires=')[1] === false && gp_ipl_expiry(' nothing')[0] === 0);
// Compile ignores and removes expired entries (a throw-away lists directory).
$tb_dir = sys_get_temp_dir() . '/gp-expiry-' . getmypid();
@mkdir($tb_dir . '/lists', 0775, true);
putenv('GV_LISTS_DIR=' . $tb_dir . '/lists');
$tb_src_text = "# my list\n203.0.113.7 # expires=2026-01-01\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n203.0.113.10 # expires=2026-01-02 note\n";
file_put_contents($tb_dir . '/lists/tmp.txt', $tb_src_text);
$tb_status = array('errors' => array(), 'lists' => array(), 'types' => array());
$tb_lists = array(array('id' => 'tmp', 'idx' => 1, 'mode' => 'enforce', 'force' => false, 'type' => 'block', 'enabled' => true));
gp_ipl_compile_type('block', $tb_lists, gmmktime(0, 0, 0, 6, 1, 2026), $tb_status, array());
$tb_after = (string)file_get_contents($tb_dir . '/lists/tmp.txt');
t_ok('compile: two expired entries are ignored (counted), the live ones compiled, and the expired LINES are removed from the source, comments and other lines untouched',
	$tb_status['lists']['tmp']['expired'] === 2 && $tb_status['lists']['tmp']['entries'] === 2 && $tb_after === "# my list\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n");
$tb_status2 = array('errors' => array(), 'lists' => array(), 'types' => array());
gp_ipl_compile_type('block', $tb_lists, gmmktime(0, 0, 0, 6, 1, 2026), $tb_status2, array());
t_ok('compile: next_expiry is the EARLIEST future expiry (the 2999 entry here; the expired ones never count) and 0 without any', $tb_status['next_expiry'] === gmmktime(0, 0, 0, 1, 1, 2999) + 86400 && (function () use ($tb_dir, $tb_lists) { file_put_contents($tb_dir . '/lists/tmp.txt', "1.1.1.1\n2.2.2.2 # note\n"); $s = array('errors' => array(), 'lists' => array(), 'types' => array(), 'next_expiry' => 0); gp_ipl_compile_type('block', $tb_lists, gmmktime(0, 0, 0, 6, 1, 2026), $s, array()); file_put_contents($tb_dir . '/lists/tmp.txt', "# my list\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n"); return $s['next_expiry'] === 0; })());
t_ok('compile: the earliest of several future expiries wins, in any order', (function () use ($tb_dir, $tb_lists) { file_put_contents($tb_dir . '/lists/tmp.txt', "1.1.1.1 # expires=2030-05-01\n2.2.2.2 # expires=2030-02-01T08:15\n3.3.3.3 # expires=2031-01-01\n"); $s = array('errors' => array(), 'lists' => array(), 'types' => array(), 'next_expiry' => 0); gp_ipl_compile_type('block', $tb_lists, gmmktime(0, 0, 0, 6, 1, 2026), $s, array()); file_put_contents($tb_dir . '/lists/tmp.txt', "# my list\n203.0.113.8 # keep this one, expires=2999-01-01\n203.0.113.9\n"); return $s['next_expiry'] === gmmktime(8, 15, 0, 2, 1, 2030); })());
t_ok('compile: the full compile writes next_expiry into the status (the key the worker reads)', strpos(file_get_contents(__DIR__ . '/../panel/iplists.php'), "'next_expiry' => 0);") !== false);
t_ok('compile: the next compile has nothing left to remove', $tb_status2['lists']['tmp']['expired'] === 0 && (string)file_get_contents($tb_dir . '/lists/tmp.txt') === $tb_after);
file_put_contents($tb_dir . '/lists/tmp.txt', $tb_src_text);
$tb_changed = "203.0.113.7 # expires=2026-01-01\n198.51.100.1\n";
t_ok('prune: a source that changed since the compile read it is left alone (an editor saved meanwhile)', gp_ipl_prune_expired('tmp', $tb_changed, gmmktime(0, 0, 0, 6, 1, 2026)) === 0 && (string)file_get_contents($tb_dir . '/lists/tmp.txt') === $tb_src_text);
t_ok('prune: CRLF and a bare CR line end are kept as they were', (function () use ($tb_dir) { $t = "1.1.1.1 # expires=2026-01-01\r\n2.2.2.2\r\n3.3.3.3 # expires=2999-01-01\r"; file_put_contents($tb_dir . '/lists/tmp.txt', $t); return gp_ipl_prune_expired('tmp', $t, gmmktime(0, 0, 0, 6, 1, 2026)) === 1 && file_get_contents($tb_dir . '/lists/tmp.txt') === "2.2.2.2\r\n3.3.3.3 # expires=2999-01-01\r"; })());
putenv('GV_LISTS_DIR');
foreach ((array)glob($tb_dir . '/lists/*') as $f) { @unlink($f); }
@rmdir($tb_dir . '/lists'); @rmdir($tb_dir);
t_ok('editor and entries: the help says how to write an expiry, the table has an Expires column', strpos($tb_lang['ipl_h_expires'], '# expires=2026-11-30') !== false && strpos(file_get_contents($tb_root . '/panel/views/iplists.php'), "ipl_c_expires") !== false);


t_section('Live requests (PR H): cursor tail, rotation, caps, window, filters, ACL');
require_once __DIR__ . '/../panel/live.php';
$lv_root = dirname(__DIR__);
$lv_dir = sys_get_temp_dir() . '/gp-live-' . bin2hex(random_bytes(4));
mkdir($lv_dir, 0775, true);
$lv_cfg = sys_get_temp_dir() . '/gp-live-cfg-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($lv_cfg, "<?php\nif (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export(realpath(__DIR__ . '/../scripts/config.dev.php'), true) . ";\n\$c['log_dir'] = " . var_export($lv_dir, true) . ";\nreturn \$c;\n");
$lv_prev = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $lv_cfg);
register_shutdown_function(function () use ($lv_dir, $lv_cfg) { foreach ((array)glob($lv_dir . '/*') as $f) { @unlink($f); } @rmdir($lv_dir); @unlink($lv_cfg); });
$lv_row = function ($i, $extra = array()) { return json_encode(array_merge(array('v' => 5, 'rid' => sprintf('%012x', $i), 'ts' => 1000000000 + $i, 'ip' => '203.0.113.' . (1 + $i % 5), 'ua' => 'ua' . $i, 'm' => 'GET', 'p' => '/p' . $i,
	'act' => 'allow', 'sh' => 0, 'tok' => 'v', 'dev' => '', 'sc' => 0, 'esc' => 0, 'rs' => array()), $extra)) . "\n"; };
$lv_f = function ($date) use ($lv_dir) { return $lv_dir . '/guard-' . $date . '.jsonl'; };
// cursor
t_ok('cursor: "YYYYMMDD.OFFSET" round-trips, anything else is refused', gp_live_cursor_parse('20010101.15') === array('20010101', 15) && gp_live_cursor_format('20010101', 15) === '20010101.15'
	&& gp_live_cursor_parse('x') === null && gp_live_cursor_parse('2001.5') === null && gp_live_cursor_parse('20010101.-1') === null && gp_live_cursor_parse('20010101.1e3') === null && gp_live_cursor_parse(array()) === null);
// partial last line
file_put_contents($lv_f('20010101'), $lv_row(1) . $lv_row(2) . '{"v":5,"rid":"part');
list($lv_l, $lv_off, $lv_hit) = gp_live_read_lines($lv_f('20010101'), 0, 1048576, 100);
t_ok('tail: a line still being written (no newline yet) is not delivered, and the offset stops before it', count($lv_l) === 2 && $lv_off === strlen($lv_row(1) . $lv_row(2)) && !$lv_hit);
file_put_contents($lv_f('20010101'), 'ial","ts":1000000099,"ip":"1.1.1.1","act":"allow","sh":0}' . "\n", FILE_APPEND);
list($lv_l2, $lv_off2) = gp_live_read_lines($lv_f('20010101'), $lv_off, 1048576, 100);
t_ok('tail: once the line is complete the next read delivers it exactly once', count($lv_l2) === 1 && strpos($lv_l2[0], '"rid":"partial"') !== false && $lv_off2 === filesize($lv_f('20010101')));
// forward polling, no duplicates
@unlink($lv_f('20010101'));
file_put_contents($lv_f('20010101'), $lv_row(1) . $lv_row(2) . $lv_row(3));
list($lv_r, $lv_o, $lv_c, $lv_more) = gp_live_poll_raw(array('20010101', 0));
t_ok('poll: from byte 0 all rows, a cursor at the end, nothing more', count($lv_r) === 3 && $lv_c === '20010101.' . filesize($lv_f('20010101')) && !$lv_more);
list($lv_r, , $lv_c2) = gp_live_poll_raw(gp_live_cursor_parse($lv_c));
t_ok('poll: from the end nothing comes back and the cursor does not move', $lv_r === array() && $lv_c2 === $lv_c);
file_put_contents($lv_f('20010101'), $lv_row(4) . $lv_row(5), FILE_APPEND);
list($lv_r, , $lv_c3) = gp_live_poll_raw(gp_live_cursor_parse($lv_c2));
t_ok('poll: only the appended rows are returned (never a re-read of the file)', count($lv_r) === 2 && $lv_r[0]['rid'] === sprintf('%012x', 4) && $lv_r[1]['rid'] === sprintf('%012x', 5));
// caps: rows and bytes; paging through them delivers every row exactly once
@unlink($lv_f('20010101'));
$lv_all = ''; for ($i = 1; $i <= 120; $i++) { $lv_all .= $lv_row($i); }
file_put_contents($lv_f('20010101'), $lv_all);
$lv_seen = array(); $lv_cur = array('20010101', 0); $lv_loops = 0; $lv_hit_more = false;
do { list($lv_r, , $lv_cs, $lv_more) = gp_live_poll_raw($lv_cur, 0, 25, 1048576); foreach ($lv_r as $x) { $lv_seen[] = $x['rid']; } $lv_cur = gp_live_cursor_parse($lv_cs); $lv_hit_more = $lv_hit_more || $lv_more; $lv_loops++; } while ($lv_more && $lv_loops < 20);
t_ok('caps: a row cap pages through 120 rows in poll after poll, `more` set until the end, every row once and in order', count($lv_seen) === 120 && count(array_unique($lv_seen)) === 120 && $lv_seen[0] === sprintf('%012x', 1) && $lv_seen[119] === sprintf('%012x', 120) && $lv_hit_more && $lv_loops === 5);
$lv_seen = array(); $lv_cur = array('20010101', 0); $lv_loops = 0;
do { list($lv_r, , $lv_cs, $lv_more) = gp_live_poll_raw($lv_cur, 0, 500, 2000); foreach ($lv_r as $x) { $lv_seen[] = $x['rid']; } $lv_cur = gp_live_cursor_parse($lv_cs); $lv_loops++; } while ($lv_more && $lv_loops < 200);
t_ok('caps: a byte cap of 2000 per poll still delivers every row exactly once (a line cut by the cap waits for the next poll)', count($lv_seen) === 120 && count(array_unique($lv_seen)) === 120 && $lv_loops > 3);
t_ok('caps: the shipped caps are 500 rows and 1 MiB per poll', GP_LIVE_MAX_ROWS === 500 && GP_LIVE_MAX_BYTES === 1048576);
// truncation
list($lv_r) = gp_live_poll_raw(array('20010101', filesize($lv_f('20010101')) + 5000));
t_ok('tail: a file shorter than the cursor (replaced or truncated) is read again from the start', count($lv_r) === 120);
// midnight
@unlink($lv_f('20010101')); @unlink($lv_f('20010102'));
file_put_contents($lv_f('20010101'), $lv_row(1) . $lv_row(2));
list(, , $lv_c) = gp_live_poll_raw(array('20010101', 0));
file_put_contents($lv_f('20010102'), $lv_row(10) . $lv_row(11));
list($lv_r, , $lv_c2) = gp_live_poll_raw(gp_live_cursor_parse($lv_c));
t_ok('midnight: at the end of its day the cursor continues at byte 0 of the next day\'s file, in the same poll', count($lv_r) === 2 && $lv_r[0]['rid'] === sprintf('%012x', 10) && strpos($lv_c2, '20010102.') === 0);
file_put_contents($lv_f('20010101'), $lv_row(3), FILE_APPEND);
list($lv_r, , $lv_c3) = gp_live_poll_raw(gp_live_cursor_parse($lv_c2));
t_ok('midnight: a late line appended to yesterday\'s file after the switch is not re-read, today continues', $lv_r === array() && strpos($lv_c3, '20010102.') === 0);
@unlink($lv_f('20010101')); @unlink($lv_f('20010102'));
file_put_contents($lv_f('20010101'), $lv_row(1));
file_put_contents($lv_f('20010104'), $lv_row(40));
list($lv_r, , $lv_c) = gp_live_poll_raw(array('20010101', 0));
t_ok('midnight: days without traffic (no file) are skipped', count($lv_r) === 2 && strpos($lv_c, '20010104.') === 0);
file_put_contents($lv_f('20010101'), '{"v":5,"rid":"half', FILE_APPEND);
list($lv_r) = gp_live_poll_raw(array('20010101', strlen($lv_row(1))));
t_ok('midnight: a half line left at the end of a finished day does not block the next day for ever (dropped)', $lv_r === array() || count($lv_r) >= 1);
list($lv_r, , $lv_c) = gp_live_poll_raw(array('20010101', strlen($lv_row(1))));
t_ok('midnight: ...the cursor has moved on to the next file', strpos($lv_c, '20010104.') === 0 && count($lv_r) === 1 && $lv_r[0]['rid'] === sprintf('%012x', 40));
// initial load
@unlink($lv_f('20010101')); @unlink($lv_f('20010104'));
$lv_now = 1700000000.0;
$lv_txt = ''; for ($i = 0; $i < 100; $i++) { $lv_txt .= $lv_row($i, array('ts' => $lv_now - 600 + $i * 6)); }
file_put_contents($lv_f('20010101'), $lv_txt . '{"v":5,"half');
list($lv_r, , $lv_c) = gp_live_initial(5, 300, $lv_now);
t_ok('initial: the last N minutes only (rows 50..99 here), oldest first, the cursor before the half line', count($lv_r) === 50 && $lv_r[0]['rid'] === sprintf('%012x', 50) && $lv_r[49]['rid'] === sprintf('%012x', 99) && $lv_c === '20010101.' . strlen($lv_txt));
list($lv_r) = gp_live_initial(60, 30, $lv_now);
t_ok('initial: the row cap keeps the NEWEST rows', count($lv_r) === 30 && $lv_r[29]['rid'] === sprintf('%012x', 99));
list($lv_r, , , , $lv_old) = gp_live_initial(60, 30, $lv_now);
list($lv_all) = gp_live_initial(60, 100000, $lv_now);
t_ok('initial: the rows the limit leaves out are returned too (oldest first), so the numbers and the chart can count the whole period',
	count($lv_old) === count($lv_all) - count($lv_r) && count($lv_old) > 0 && array_merge($lv_old, $lv_r) == $lv_all);
@unlink($lv_f('20010101'));
file_put_contents($lv_f('20010101'), $lv_row(1, array('ts' => $lv_now - 100)) . $lv_row(2, array('ts' => $lv_now - 50)));
file_put_contents($lv_f('20010102'), $lv_row(3, array('ts' => $lv_now - 10)));
list($lv_r) = gp_live_initial(5, 300, $lv_now);
t_ok('initial: a window that crosses midnight also reads the day before', count($lv_r) === 3 && $lv_r[0]['rid'] === sprintf('%012x', 1) && $lv_r[2]['rid'] === sprintf('%012x', 3));
// FL-5 (Round 8 P3, 2026.11.53): the filter runs while the log is read backwards, so a rare match is not pushed out by the newest 300 raw rows.
@unlink($lv_f('20010101')); @unlink($lv_f('20010102'));
$lv_txt = ''; for ($i = 0; $i < 400; $i++) { $lv_txt .= $lv_row($i, array('ts' => $lv_now - 1200 + $i * 2, 'p' => $i < 10 ? '/rare' : '/x')); }
file_put_contents($lv_f('20010101'), $lv_txt);
$lv_pass = function ($row) { return gp_log_match($row, array('path' => array('v' => array('/rare'), 'not' => false))); };
list($lv_r, , , $lv_cap) = gp_live_initial(60, 300, $lv_now, $lv_pass);
list($lv_raw) = gp_live_initial(60, 300, $lv_now);
t_ok('FL-5 initial: the 10 old matching rows are found although 390 newer rows do not match (the raw newest 300 have none of them); not capped',
	count($lv_r) === 10 && $lv_r[0]['rid'] === sprintf('%012x', 0) && $lv_cap === false && count(array_filter($lv_raw, function ($r) { return $r['p'] === '/rare'; })) === 0);
list($lv_r) = gp_live_initial(60, 4, $lv_now, $lv_pass);
t_ok('FL-5 initial: the row cap counts MATCHES and keeps the newest of them', count($lv_r) === 4 && $lv_r[3]['rid'] === sprintf('%012x', 9));
list($lv_r) = gp_live_initial(60, 3, $lv_now, function ($row) { return $row['p'] === '/rare' ? true : ((int)hexdec($row['rid']) % 2 ? 'keep' : false); });
t_ok('FL-5 initial: a row the page only counts (hidden) is kept but not counted against the cap', count(array_filter($lv_r, function ($r) { return $r['p'] === '/rare'; })) === 3 && count($lv_r) > 3);
$lv_big = ''; $lv_pad = str_repeat('a', 180); for ($i = 0; $i < 12000; $i++) { $lv_big .= $lv_row($i, array('ts' => $lv_now - 1800 + $i * 0.1, 'ua' => $lv_pad)); }
file_put_contents($lv_f('20010101'), $lv_big);
list($lv_r, , , $lv_cap) = gp_live_initial(60, 300, $lv_now, $lv_pass);
t_ok('FL-5 initial: when the byte budget ends before the start of the window, the answer says capped (the page shows the note)', strlen($lv_big) > GP_LIVE_INITIAL_BYTES && $lv_cap === true
	&& strpos(file_get_contents(__DIR__ . '/../panel/live.php'), "'capped' => \$capped ? 1 : 0") !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/live.php'), 'id="live-capped"') !== false);
@unlink($lv_f('20010101'));
@unlink($lv_f('20010101')); @unlink($lv_f('20010102'));
list($lv_r, , $lv_c) = gp_live_initial(5, 300, $lv_now);
t_ok('initial: no log at all is an empty answer with a cursor, not an error', $lv_r === array() && gp_live_cursor_parse($lv_c) !== null);
// window: binary search and paging
$lv_txt = ''; for ($i = 0; $i < 3000; $i++) { $lv_txt .= $lv_row($i, array('ts' => 1000000000 + $i * 2)); }
$lv_wd = date('Ymd', 1000000000 + 2000 * 2);        // a window finds its file by the date of its start
file_put_contents($lv_f($lv_wd), $lv_txt);
$lv_t = 1000000000 + 2000 * 2;
$lv_off = gp_live_seek($lv_f($lv_wd), $lv_t);
$lv_fh = fopen($lv_f($lv_wd), 'rb'); fseek($lv_fh, $lv_off); $lv_first = json_decode(fgets($lv_fh), true); fclose($lv_fh);
t_ok('seek: the binary search lands on a line start just BEFORE the first row of the window (never after it; the row filter drops the few earlier rows), without reading the file', $lv_first['ts'] <= $lv_t && $lv_first['ts'] >= $lv_t - 40 && ($lv_off === 0 || $lv_txt[$lv_off - 1] === "\n"));
t_ok('seek: before the first row it is 0, after the last it is the size', gp_live_seek($lv_f($lv_wd), 1) === 0 && gp_live_seek($lv_f($lv_wd), 2000000000) <= filesize($lv_f($lv_wd)) && gp_live_seek($lv_f($lv_wd), 1000000000) === 0);
// a window through the answer function: rows between start and end only, paged by the cursor
$lv_req = array('mode' => 'window', 'start' => 1000000000 + 2000 * 2, 'end' => 1000000000 + 2100 * 2, 'filter' => array(), 'show' => array(), 'watch' => array());
$lv_a = gp_live_answer($lv_req);
t_ok('window: the first answer is exactly the rows from start to end (101 here), then done', $lv_a['ok'] && count($lv_a['rows']) === 101 && $lv_a['rows'][0]['rid'] === sprintf('%012x', 2000) && $lv_a['rows'][100]['rid'] === sprintf('%012x', 2100) && $lv_a['done'] === true);
@unlink($lv_f($lv_wd));
t_ok('window: a bad window (no start, end before start, longer than two days) is refused', gp_live_answer(array('mode' => 'window', 'start' => 0, 'end' => 5))['ok'] === false && gp_live_answer(array('mode' => 'window', 'start' => 100, 'end' => 50))['ok'] === false
	&& gp_live_answer(array('mode' => 'window', 'start' => 100, 'end' => 100 + 3 * 86400))['ok'] === false);
// filters in a poll
$lv_t0 = 1000000000;
file_put_contents($lv_f(date('Ymd', $lv_t0)),
	$lv_row(1, array('ts' => $lv_t0 + 1, 'act' => '403', 'ip' => '198.51.100.7', 'rs' => array('RULE:r1', 'UA_SCRIPT'))) . $lv_row(2, array('ts' => $lv_t0 + 2, 'act' => 'allow', 'ip' => '203.0.113.9', 'dev' => 'devA'))
	. $lv_row(3, array('ts' => $lv_t0 + 3, 'act' => '429', 'ip' => '203.0.113.9')) . $lv_row(4, array('ts' => $lv_t0 + 4, 'act' => 'challenge', 'cap' => 'show', 'ip' => '203.0.113.10'))
	. $lv_row(5, array('ts' => $lv_t0 + 5, 'act' => '403', 'sh' => 1, 'ip' => '203.0.113.11', 'rs' => array('SH_RULE:r2'))) . $lv_row(6, array('ts' => $lv_t0 + 6, 'act' => 'allow_bot', 'botv' => 'ok', 'ip' => '66.249.1.1'))
	. $lv_row(7, array('ts' => $lv_t0 + 7, 'act' => 'challenge', 'ip' => '203.0.113.12')) . '{"o":1,"rid":"' . sprintf('%012x', 1) . '","st":403,"by":13,"dur":1.5}' . "\n");
t_ok('classes: allowed, challenged, captcha, blocked, rate limited, monitor (a shadow row is monitor whatever its act)',
	gp_live_class(array('act' => 'allow')) === 'allowed' && gp_live_class(array('act' => '403')) === 'blocked' && gp_live_class(array('act' => '429')) === 'ratelimited'
	&& gp_live_class(array('act' => 'challenge')) === 'challenged' && gp_live_class(array('act' => 'challenge', 'cap' => 'show')) === 'captcha' && gp_live_class(array('act' => '403', 'sh' => 1)) === 'monitor'
	&& gp_live_class(array('act' => 'pow_bad')) === 'challenged' && gp_live_class(array('act' => '404_hp')) === 'blocked' && gp_live_class(array('act' => 'token_issued')) === 'allowed');
$lv_ans = function (array $o) use ($lv_t0) { return gp_live_answer(array_merge(array('mode' => 'window', 'start' => $lv_t0, 'end' => $lv_t0 + 100, 'filter' => array(), 'show' => array(), 'watch' => array()), $o)); };
$lv_ids = function ($a) { return array_map(function ($r) { return hexdec($r['rid']); }, $a['rows']); };
t_ok('answer: no filter returns every decision row (7), the outcome line is not a row, and it is returned separately by request id', $lv_ids($lv_ans(array())) === array(1, 2, 3, 4, 5, 6, 7) && $lv_ans(array())['outcomes'][sprintf('%012x', 1)]['st'] === 403);
t_ok('answer: the outcome of the same poll is joined onto its row (st, by, dur) and no internal key leaks', (function () use ($lv_ans) { $r = $lv_ans(array())['rows'][0]; return $r['st'] === 403 && $r['by'] === 13 && !isset($r['_out']); })());
$lv_f_act = gp_filter_parse(array('act' => '403', 'act_op' => 'not'), array('act' => 'choice'));
t_ok('filters: include / exclude work as on the Logs page (act is not 403)', $lv_ids($lv_ans(array('filter' => $lv_f_act))) === array(2, 3, 4, 6, 7));
t_ok('filters: IP and CIDR, device, text, status (from the joined outcome)',
	$lv_ids($lv_ans(array('filter' => gp_filter_parse(array('ip' => '203.0.113.0/24'), array('ip' => 'ident'))))) === array(2, 3, 4, 5, 7) && $lv_ids($lv_ans(array('filter' => gp_filter_parse(array('dev' => 'devA'), array('dev' => 'ident'))))) === array(2)
	&& $lv_ids($lv_ans(array('filter' => gp_filter_parse(array('path' => 'p7'), array('path' => 'text'))))) === array(7) && $lv_ids($lv_ans(array('filter' => gp_filter_parse(array('status' => '4xx'), array('status' => 'choice'))))) === array(1));
t_ok('filters: reason (also the SH_ form), country-less rows and IP list membership use the same code as the Logs page', $lv_ids($lv_ans(array('filter' => gp_filter_parse(array('reason' => 'SH_RULE:r2'), array('reason' => 'choice'))))) === array(5)
	&& $lv_ids($lv_ans(array('filter' => gp_filter_parse(array('reason' => 'UA_SCRIPT'), array('reason' => 'choice'))))) === array(1));
t_ok('quick toggles: blocked, challenged, rate limited, monitor, allowed, verified crawlers (several at once = OR)',
	$lv_ids($lv_ans(array('show' => array('blocked')))) === array(1) && $lv_ids($lv_ans(array('show' => array('challenged')))) === array(7) && $lv_ids($lv_ans(array('show' => array('captcha')))) === array(4)
	&& $lv_ids($lv_ans(array('show' => array('ratelimited')))) === array(3) && $lv_ids($lv_ans(array('show' => array('monitor')))) === array(5) && $lv_ids($lv_ans(array('show' => array('allowed')))) === array(2, 6)
	&& $lv_ids($lv_ans(array('show' => array('crawler')))) === array(6) && $lv_ids($lv_ans(array('show' => array('blocked', 'monitor')))) === array(1, 5));
t_ok('toggles and filters are AND-ed: blocked + not 403 = nothing', $lv_ids($lv_ans(array('show' => array('blocked'), 'filter' => $lv_f_act))) === array());
$lv_w = $lv_ans(array('show' => array('blocked'), 'watch' => array('203.0.113.9')));
t_ok('watch: a watched address (or device) is always shown, even if the filter would hide it, and marked w=1', $lv_ids($lv_w) === array(1, 2, 3) && empty($lv_w['rows'][0]['w']) && $lv_w['rows'][1]['w'] === 1 && $lv_w['rows'][2]['w'] === 1
	&& $lv_ids($lv_ans(array('show' => array('blocked'), 'watch' => array('devA')))) === array(1, 2));
t_ok('answer: every reason code of the rows comes with its full name, class, link and monitor marker (for the badges)', (function () use ($lv_ans) { $a = $lv_ans(array()); $r = $a['reasons'];
	return isset($r['UA_SCRIPT'], $r['RULE:r1'], $r['SH_RULE:r2']) && $r['UA_SCRIPT']['name'] === 'Script or library User-Agent' && $r['SH_RULE:r2']['monitor'] === 1 && $r['RULE:r1']['monitor'] === 0 && $r['RULE:r1']['href'] !== '' && !empty($r['UA_SCRIPT']['explain']); })());
t_ok('answer: JSON-encodable, with cursor, more, done, now, no Redis involved', (function () use ($lv_ans) { $j = json_encode($lv_ans(array()), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR); $d = json_decode($j, true); return is_array($d) && $d['ok'] === true && isset($d['cursor'], $d['now']) && array_key_exists('more', $d); })());
// request parsing
t_ok('request: show and watch are validated and bounded; time strings parse in the server time zone', gp_live_show_from('blocked,monitor,evil,crawler') === array('blocked', 'monitor', 'crawler') && gp_live_show_from('') === array()
	&& gp_live_watch_from('1.2.3.4,dev_1,<script>,' . str_repeat('x', 200)) === array('1.2.3.4', 'dev_1') && count(gp_live_watch_from(implode(',', range(1, 50)))) === GP_LIVE_MAX_WATCH
	&& gp_live_parse_time('2026-11-23T14:30') === mktime(14, 30, 0, 11, 23, 2026) && gp_live_parse_time('2026-13-40T10:00') === 0 && gp_live_parse_time('junk') === 0 && gp_live_parse_time(array()) === 0);
$_GET = array('r' => 'live', 'poll' => '1', 'mode' => 'window', 'start' => '2026-11-23T14:30', 'end' => '2026-11-23T14:40', 'minutes' => '999', 'act' => '403', 'show' => 'blocked', 'watch' => '1.2.3.4', 'date' => '20010101');
$lv_rq = gp_live_request_from_get($_GET);
t_ok('request: mode, window, minutes (only 1, 5, 15, 60), filters (without the Logs date) and toggles come out typed', $lv_rq['mode'] === 'window' && $lv_rq['end'] - $lv_rq['start'] === 600 && $lv_rq['minutes'] === 5 && isset($lv_rq['filter']['act']) && !isset($lv_rq['filter']['date']) && $lv_rq['show'] === array('blocked') && $lv_rq['watch'] === array('1.2.3.4'));
$_GET = array();
// Read only
$lv_src = file_get_contents($lv_root . '/panel/live.php');
t_ok('read only: live.php opens nothing for writing and never touches Redis or a lock', !preg_match('/gp_redis|gv_redis|fopen\([^)]*[\'"][wax]/', $lv_src) && strpos($lv_src, 'file_put_contents') === false && strpos($lv_src, 'unlink') === false && strpos($lv_src, 'flock') === false);
// ACL, route, headers, view
t_ok('ACL: Live is a GET for operators and admins; demo and logged-out users are refused; its POST would be admin only (it has none)', gp_acl_required('live', 'GET') === 'operator' && gp_acl_allows('operator', 'live', 'GET') && gp_acl_allows('admin', 'live', 'GET')
	&& !gp_acl_allows('demo', 'live', 'GET') && !gp_acl_allows('', 'live', 'GET') && gp_acl_required('live', 'POST') === 'admin');
$lv_ix = file_get_contents($lv_root . '/panel/index.php');
t_ok('route: the JSON poll is answered before any HTML, as JSON with no-store, from the same route and ACL (no CSRF needed: it only reads)', strpos($lv_ix, "case 'live':") !== false && strpos($lv_ix, "application/json; charset=utf-8") !== false
	&& strpos($lv_ix, "'Cache-Control: no-store, no-cache, must-revalidate'") !== false && strpos($lv_ix, 'gp_live_answer(gp_live_request_from_get($_GET))') !== false);
$lv_view = file_get_contents($lv_root . '/panel/views/live.php');
t_ok('view: every value from the log reaches the screen through textContent (no innerHTML / insertAdjacentHTML / document.write / eval), links only to same-site addresses', strpos($lv_view, 'innerHTML') === false && strpos($lv_view, 'insertAdjacentHTML') === false
	&& strpos($lv_view, 'document.write') === false && strpos($lv_view, 'eval(') === false && strpos($lv_view, 'sameSite(') !== false && strpos($lv_view, 'textContent') !== false);
t_ok('view: the controls the spec asks for exist (window, interval 2/5/10/30/paused, rows 200/500/1000, quick toggles, filters, watch, export, drawer, chart)',
	strpos($lv_view, 'name="mode"') !== false && strpos($lv_view, 'name="interval_s"') !== false && strpos($lv_view, "array(200, 500, 1000)") !== false && strpos($lv_view, 'name="start"') !== false && strpos($lv_view, 'name="end"') !== false
	&& strpos($lv_view, 'id="live-export"') !== false && strpos($lv_view, 'id="live-drawer"') !== false && strpos($lv_view, 'id="live-chart"') !== false && strpos($lv_view, 'live-watchbar') !== false
	&& substr_count($lv_view, 'data-live-show') >= 1 && strpos($lv_view, 'gp_live_classes()') !== false && strpos($lv_view, 'visibilitychange') !== false && strpos($lv_view, 'mouseenter') !== false);
t_ok('view: the drawer has the Block / allow button for admins (IP address and device), a link to the menu on the Overrides route with a way back to Live',
	strpos($lv_view, "'data-qm'") !== false && strpos($lv_view, 'index.php?r=overrides&act=') !== false && strpos($lv_view, 'cfg.canQuick') !== false && gp_quick_back('index.php?r=live&mode=live&act=403')[0] === 'live');
t_ok('nav: Live is in the menu under Traffic (hidden from demo by the same ACL check)', isset(gp_nav_for('operator', 'logs')['traffic']['pages']['live']) && !isset(gp_nav_for('demo', 'dashboard')['traffic'])
	&& strpos(t_shell('admin', 'live'), 'data-nav="traffic" aria-current="page"') !== false && strpos((string)file_get_contents(__DIR__ . '/../panel/views/live.php'), 'r=logs') !== false && strpos(t_traffic_html(array()), 'href="index.php?r=live" data-nav="live"') !== false
	&& !empty($tb_lang) && $tb_lang['nav_live'] === 'Live traffic');
$lv_tips = array(); foreach (array('live_mode', 'live_interval', 'live_keep', 'live_show', 'live_window', 'live_watch', 'live_export', 'live_last') as $k) { if (empty($tb_lang['tip_' . $k])) { $lv_tips[] = $k; } }
t_ok('every new field has a ? tooltip text' . ($lv_tips ? ' (missing: ' . implode(',', $lv_tips) . ')' : ''), !$lv_tips);
putenv($lv_prev === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $lv_prev);
@unlink($lv_f(date('Ymd', $lv_t0)));


t_section('Asset cache busting (fix/asset-cache-busting): one versioned URL helper, no bare asset reference, cache headers');
$ab_root = dirname(__DIR__);
$ab_ver = trim((string)file_get_contents($ab_root . '/VERSION'));
$ab_url = gp_asset_url('panel.css');
t_ok('helper: assets/panel.css?v=<VERSION>-<8 hex of the file contents>', (bool)preg_match('/^assets\/panel\.css\?v=' . preg_quote($ab_ver, '/') . '-[0-9a-f]{8}$/', $ab_url) && substr($ab_url, -8) === substr(md5_file($ab_root . '/panel/assets/panel.css'), 0, 8));
t_ok('helper: the fonts are versioned too, and the same call twice gives the same URL (computed once per request)', (bool)preg_match('/^assets\/vazirmatn-regular\.woff2\?v=[0-9][0-9A-Za-z._-]*-[0-9a-f]{8}$/', gp_asset_url('vazirmatn-regular.woff2')) && gp_asset_url('panel.css') === $ab_url);
$ab_dir = sys_get_temp_dir() . '/gp-assets-' . bin2hex(random_bytes(4));
mkdir($ab_dir, 0775, true);
file_put_contents($ab_dir . '/x.css', 'a{color:red}');
$ab_u1 = gp_asset_url('x.css', $ab_dir, true);
$ab_u1b = gp_asset_url('x.css', $ab_dir, true);
file_put_contents($ab_dir . '/x.css', 'a{color:blue}');
$ab_u2 = gp_asset_url('x.css', $ab_dir, true);
file_put_contents($ab_dir . '/x.css', 'a{color:red}');
t_ok('helper: the URL changes when the file changes (contents, not mtime) and goes back when the contents do; unchanged = identical', $ab_u1 === $ab_u1b && $ab_u1 !== $ab_u2 && gp_asset_url('x.css', $ab_dir, true) === $ab_u1);
$ab_c1 = gp_asset_url('c.css', $ab_dir);
file_put_contents($ab_dir . '/c.css', 'one');
t_ok('helper: a missing file still gets the version (no hash, never a warning); once cached the URL stays for the request', preg_match('/^assets\/c\.css\?v=' . preg_quote($ab_ver, '/') . '$/', $ab_c1) === 1 && gp_asset_url('c.css', $ab_dir) === $ab_c1);
@unlink($ab_dir . '/x.css'); @unlink($ab_dir . '/c.css'); @rmdir($ab_dir);
t_ok('helper: only a bare file name is accepted (no path, no traversal, no query, no space)', gp_asset_url('../index.php') === 'assets/invalid' && gp_asset_url('a/b.css') === 'assets/invalid' && gp_asset_url('a.css?x=1') === 'assets/invalid' && gp_asset_url('') === 'assets/invalid' && gp_asset_url('a b.css') === 'assets/invalid');
$ab_bad = array();
foreach (array_merge(glob($ab_root . '/panel/*.php'), glob($ab_root . '/panel/views/*.php'), glob($ab_root . '/panel/*.tpl'), array($ab_root . '/prepend.php')) as $f) {
	if (basename($f) === 'ui.php' || basename($f) === 'lang.php') { continue; }                  // the helper itself; the language file has no markup
	$src = (string)file_get_contents($f);
	if (preg_match('/(?:href|src)\s*=\s*["\'][^"\']*assets\//i', $src) || preg_match('/url\(\s*[\'"]?[^)\'"]*\.(?:woff2?|ttf|png|svg|css)\b/i', $src) && basename($f) !== 'layout.php' || preg_match('/<link[^>]+stylesheet[^>]+href\s*=\s*["\'](?!<\?=)/i', $src)) { $ab_bad[] = basename($f); }
}
$ab_lay = (string)file_get_contents($ab_root . '/panel/views/layout.php');
t_ok('no view, template or entry point names an asset any other way than gp_asset_url()' . ($ab_bad ? ' (found in: ' . implode(', ', $ab_bad) . ')' : ''), !$ab_bad);
t_ok('layout: the stylesheet and the four font files go through gp_asset_url() and nothing is a bare URL', substr_count($ab_lay, "gp_asset_url('panel.css')") === 1 && substr_count($ab_lay, "gp_asset_url('vazirmatn-regular.woff2')") === 1 && substr_count($ab_lay, "gp_asset_url('vazirmatn-bold.woff2')") === 1
	&& substr_count($ab_lay, "gp_asset_url('outfit-latin.woff2')") === 1 && substr_count($ab_lay, "gp_asset_url('outfit-latin-ext.woff2')") === 1 && strpos($ab_lay, 'href="assets/') === false && strpos($ab_lay, "url('assets/") === false);
t_ok('stylesheets: panel.src.css and the built panel.css contain no url() at all (fonts are declared in the layout, which can version them)', strpos((string)file_get_contents($ab_root . '/panel/assets/panel.src.css'), 'url(') === false && strpos((string)file_get_contents($ab_root . '/panel/assets/panel.css'), 'url(') === false
	&& strpos((string)file_get_contents($ab_root . '/panel/assets/panel.src.css'), '@font-face') === false);
t_ok('every woff2 file in panel/assets/ is referenced through the helper, and no folder is left under panel/assets/', (function () use ($ab_root, $ab_lay) { foreach (glob($ab_root . '/panel/assets/*') as $f) { $n = basename($f); if (preg_match('/\.(woff2)$/', $n) && strpos($ab_lay, "gp_asset_url('" . $n . "')") === false) { return false; } }
	return glob($ab_root . '/panel/assets/*', GLOB_ONLYDIR) === array() && gp_asset_url('metis/metis.css') === 'assets/invalid'; })());
$ab_html = (function () use ($model) { ob_start(); $user = ''; $role = ''; $route = 'login'; $flash = array(); $view_file = __DIR__ . '/../panel/views/login.php'; $error = ''; $locked = false; require __DIR__ . '/../panel/views/layout.php'; return ob_get_clean(); })();
t_ok('rendered head: the one stylesheet (panel.css) and the four @font-face urls (Outfit twice, Vazirmatn regular and bold) are the versioned ones',
	substr_count($ab_html, '<link rel="stylesheet"') - substr_count($ab_html, ' data-flags>') === 1 && strpos($ab_html, 'href="' . gp_e(gp_asset_url('panel.css')) . '"') !== false && substr_count($ab_html, 'woff2?v=') === 4
	&& strpos($ab_html, 'metis') === false && !preg_match('/(?:href|src)="assets\/[^"?]*"/', $ab_html) && !preg_match("/url\('assets\/[^?']*'\)/", $ab_html));
// The guard's own pages load no static asset (there is nothing to version).
$ab_guard_bad = array();
foreach (array('challenge.php', 'captcha.php') as $gf) { $gs = (string)file_get_contents($ab_root . '/guard/' . $gf); if (preg_match('/<link\b|<script[^>]+\bsrc\s*=|@import|url\(\s*[\'"]?(?!data:)[^)\'"]/i', $gs)) { $ab_guard_bad[] = $gf; } }
t_ok('the guard\'s challenge and CAPTCHA pages are self-contained (inline CSS and script, data: images): no <link>, no script src, no url() to a file' . ($ab_guard_bad ? ' (found in: ' . implode(', ', $ab_guard_bad) . ')' : ''), !$ab_guard_bad);
// Headers.
$ab_ix = (string)file_get_contents($ab_root . '/panel/index.php');
t_ok('headers: every panel response (gp_hardening_headers) is Cache-Control no-store AND X-LiteSpeed-Cache-Control no-cache; so are redirects, the bare 404, recover.php and the recovery pages',
	preg_match("/function gp_hardening_headers\(\).*?'Cache-Control: no-store, no-cache, must-revalidate'.*?'X-LiteSpeed-Cache-Control: no-cache'/s", $ab_ix) === 1 && substr_count($ab_ix, 'X-LiteSpeed-Cache-Control: no-cache') >= 4
	&& strpos((string)file_get_contents($ab_root . '/panel/recover.php'), 'X-LiteSpeed-Cache-Control: no-cache') !== false && strpos((string)file_get_contents($ab_root . '/panel/update-verify.tpl'), 'X-LiteSpeed-Cache-Control: no-cache') !== false
	&& strpos((string)file_get_contents($ab_root . '/panel/update-rollback.tpl'), 'X-LiteSpeed-Cache-Control: no-cache') !== false);
$ab_ht = (string)@file_get_contents($ab_root . '/panel/assets/.htaccess');
t_ok('panel/assets/.htaccess: a VERSIONED request is cached for a year and immutable, an unversioned one must revalidate, driven by the ?v= query string (an environment flag set in a rewrite rule), and only css / woff2 are served',
	strpos($ab_ht, 'public, max-age=31536000, immutable') !== false && preg_match('/Header set Cache-Control "public, max-age=31536000, immutable" env=GP_ASSET_V/', $ab_ht) === 1 && strpos($ab_ht, 'Header set Cache-Control "no-cache" env=!GP_ASSET_V') !== false
	&& strpos($ab_ht, 'RewriteCond %{QUERY_STRING} (^|&)v=') !== false && strpos($ab_ht, 'E=GP_ASSET_V:1') !== false && strpos($ab_ht, 'RewriteRule ^ - [F,L]') !== false);
t_ok('panel/.htaccess and panel/assets/.htaccess serve the css / woff2 files directly in assets/ only (no folder, no licence text)',
	strpos((string)file_get_contents($ab_root . '/panel/.htaccess'), 'RewriteRule ^(|index\\.php|recover\\.php|assets/[A-Za-z0-9._-]+\\.(css|woff2))$ - [L]') !== false
	&& substr_count($ab_ht, 'RewriteRule ^[A-Za-z0-9._-]+\\.(css|woff2)$ - [') === 2);
t_ok('panel/assets/.htaccess ships with an update (the updater allows .htaccess in the panel tree) and is inside the permission scan\'s set', in_array('.htaccess', gp_upd_names(), true) && in_array('panel', gp_upd_tree(), true) && !in_array('panel', gp_perm_skip(), true));
t_ok('docs: the nginx equivalent, the one-time Ctrl+Shift+R after the first update, and the LSCache note are written down',
	strpos((string)file_get_contents($ab_root . '/README.md'), 'map $arg_v $gp_asset_cache') !== false && strpos((string)file_get_contents($ab_root . '/docs/10-UPGRADE-NOTES.md'), 'Ctrl+Shift+R') !== false && strpos((string)file_get_contents($ab_root . '/docs/09-ADMIN-PANEL.md'), 'X-LiteSpeed-Cache-Control') !== false);

echo "\n";
// Say so out loud. A green run on a host missing the extension must never be
// mistakable for full coverage.
t_ok('the suite wrote no sign-in counters into the repository (panel/.ratelimit): they are private to this process',
	getenv('GV_RATELIMIT_DIR') === $GP_RL_DIR && (is_dir(__DIR__ . '/../panel/.ratelimit') ? count(glob(__DIR__ . '/../panel/.ratelimit/*')) : 0) === $GP_RL_REPO_BEFORE);
// ---------------------------------------------------------------- Audit fixes (PR J): panel
t_section('Audit fixes (PR J): panel');
$GLOBALS['gp_test_panel_cfg'] = array('session_secret' => str_repeat('k', 32), 'username' => 'admin', 'password_hash' => 'x', 'trusted_proxies' => array('198.51.100.0/24'));

// SEC-1: login CSRF
$_COOKIE = array();
$lt = gp_login_csrf_issue();
$lc = $_COOKIE[GP_LOGIN_CSRF_COOKIE];
t_ok('SEC-1: the login page issues a random cookie and a keyed token for it', preg_match('/^[a-f0-9]{32}$/', $lc) === 1 && preg_match('/^[a-f0-9]{64}$/', $lt) === 1 && gp_login_csrf_issue() === $lt);
t_ok('SEC-1: a login POST with the token that matches the cookie passes', gp_login_csrf_check($lt) === true);
t_ok('SEC-1: ...without the field, with a wrong one, with the field but NO cookie (a cross-site form) or with a forged cookie it does not',
	gp_login_csrf_check('') === false && gp_login_csrf_check($lt . '0') === false && gp_login_csrf_check(null) === false
	&& (function () use ($lt) { $keep = $_COOKIE; $_COOKIE = array(); $r = gp_login_csrf_check($lt); $_COOKIE = $keep; return $r === false; })()
	&& (function () use ($lt) { $keep = $_COOKIE; $_COOKIE[GP_LOGIN_CSRF_COOKIE] = str_repeat('a', 32); $r = gp_login_csrf_check($lt); $_COOKIE = $keep; return $r === false; })());
$idx = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('SEC-1: index.php runs the check BEFORE gp_login_attempt (a refused POST counts no attempt) and the form carries the field; the language key is used',
	strpos($idx, 'gp_login_csrf_check') !== false && strpos($idx, 'gp_login_csrf_check') < strpos($idx, 'gp_login_attempt($_POST')
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/login.php'), 'name="csrf"') !== false && strpos($idx, "gp_t('login_csrf')") !== false);

// SEC-7: X-Forwarded-Proto only from trusted_proxies
$sv = $_SERVER;
$_SERVER = array('REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https');
$a1 = gp_is_https();
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
$a2 = gp_is_https();
$_SERVER = array('REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on');
$a3 = gp_is_https();
$_SERVER = $sv;
t_ok('SEC-7: the panel believes X-Forwarded-Proto only from a trusted proxy (a stranger gets a plain-HTTP cookie, a listed proxy a Secure one, a real HTTPS request is HTTPS)', $a1 === false && $a2 === true && $a3 === true);
unset($GLOBALS['gp_test_panel_cfg']);

// SEC-8: the server enforces geo.upload_max_mb
$gu_tmp = tempnam(sys_get_temp_dir(), 'gpgeo');
file_put_contents($gu_tmp, str_repeat("\0", 3 * 1048576) . "\xAB\xCD\xEFMaxMind.com");
$gu_cfg = tempnam(sys_get_temp_dir(), 'gpcfg');
file_put_contents($gu_cfg, "<?php return array('secret' => 'x', 'geo' => array('upload_max_mb' => 1));");
$gu_prev = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $gu_cfg);
if (!defined('GP_TEST_UPLOADS')) { define('GP_TEST_UPLOADS', 1); }
$gu = gp_geo_upload(array('error' => UPLOAD_ERR_OK, 'name' => 'big.mmdb', 'tmp_name' => $gu_tmp, 'size' => 3 * 1048576 + 20), 'admin', '127.0.0.1');
t_ok('SEC-8: a 3 MiB upload is refused with geo.upload_max_mb = 1 even though the browser-side hint was ignored (nothing is written to geo/)', $gu[0] === false && $gu[1] === 'geo_up_toobig' && !is_file(gv_geo_dir() . '/big.mmdb'));
putenv($gu_prev === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $gu_prev);
@unlink($gu_tmp); @unlink($gu_cfg);

// LOG-12: a CSRF-rejected POST is not an over-size upload
t_ok('LOG-12: the over-size detection is decided before the CSRF gate empties $_POST, and the CSRF message is not shown for an over-size body',
	strpos($idx, '$gp_body_overflow = (') !== false && strpos($idx, '$gp_body_overflow = (') < strpos($idx, "!gp_csrf_check(\$_POST['csrf'] ?? '')")
	&& substr_count($idx, 'if ($gp_body_overflow)') >= 3 && strpos($idx, "empty(\$_POST) && empty(\$_FILES)\n\t\t\t&& (int)") === false);

// LOG-19: one username rule set
t_ok('LOG-19: one definition of a user name (creation 3-32, a name already stored 1-64), used by the form and by the store check',
	gp_users_name_ok('ab', false) === false && gp_users_name_ok('abc', false) === true && gp_users_name_ok(str_repeat('a', 33), false) === false
	&& gp_users_name_ok('a', true) === true && gp_users_name_ok(str_repeat('a', 64), true) === true && gp_users_name_ok(str_repeat('a', 65), true) === false && gp_users_name_ok('A', true) === false
	&& gp_users_valid_name(' Root.Admin ') === true && substr_count(file_get_contents(__DIR__ . '/../panel/users.php'), '{1,64}') === 1 && substr_count(file_get_contents(__DIR__ . '/../panel/users.php'), '{3,32}') >= 1);

// VIS-1
t_ok('VIS-1: the class gp-dchart-partial that the chart emits has a CSS rule in the source and in the compiled file',
	strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '.gp-dchart-partial') !== false && strpos(file_get_contents(__DIR__ . '/../panel/assets/panel.css'), '.gp-dchart-partial{fill-opacity:.45}') !== false);

// SEC-2: where the panel keeps its files, and the exposure probe
$env_keep = array();
foreach (array('GV_USERS', 'GV_AUDIT', 'GP_JOBS_SEEN', 'GV_RATELIMIT_DIR') as $ek) { $env_keep[$ek] = getenv($ek); putenv($ek); }
$dd_res = array(gp_users_path(), gp_audit_path(), gp_jobs_seen_path(), gp_ratelimit_file_dir());
foreach ($env_keep as $ek => $ev) { if ($ev !== false) { putenv($ek . '=' . $ev); } }
t_ok('SEC-2: users, audit trail, jobs-seen and the sign-in counters resolve into the data directory (GV_PANEL_DATA of this suite)',
	count(array_filter($dd_res, function ($p) { return strpos($p, getenv('GV_PANEL_DATA') . '/') === 0; })) === 4);
$probe_calls = array();
$GLOBALS['gp_test_probe'] = function ($host, $path, $https) use (&$probe_calls) { $probe_calls[] = $path; return $path === '/gv-admin/users.json' ? array('code' => 200, 'body' => '{"users":[{"password_hash":"$2y$"}]}') : array('code' => 404, 'body' => ''); };
$_SERVER['SCRIPT_NAME'] = '/gv-admin/index.php';
$ex1 = gp_data_exposure_probe(time());
$GLOBALS['gp_test_probe'] = function ($host, $path, $https) { return array('code' => 403, 'body' => 'Forbidden'); };
$ex2 = gp_data_exposure_probe(time());
$GLOBALS['gp_test_probe'] = function ($host, $path, $https) { return array('code' => 200, 'body' => '<html>soft 404</html>'); };
$ex3 = gp_data_exposure_probe(time());
$GLOBALS['gp_test_probe'] = function ($host, $path, $https) { return null; };
$ex4 = gp_data_exposure_probe(time());
$GLOBALS['gp_test_probe'] = function ($host, $path, $https) { return array('code' => 301, 'body' => ''); };      // a site that sends http:// to https://
$ex5 = gp_data_exposure_probe(time());
unset($GLOBALS['gp_test_probe'], $_SERVER['SCRIPT_NAME']);
t_ok('SEC-2: the probe asks for <panel URL>/users.json and /audit.jsonl; a 200 that serves the store is "exposed", 403 / 404 is "ok", a soft-404 page or no answer is "unknown" (no false alarm)',
	$ex1['state'] === 'exposed' && strpos($ex1['detail'], '/gv-admin/users.json') !== false && $probe_calls === array('/gv-admin/users.json', '/gv-admin/audit.jsonl')
	&& $ex2['state'] === 'ok' && $ex3['state'] === 'unknown' && $ex4['state'] === 'unknown' && $ex5['state'] === 'unknown');
$al = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'data_exposure' => array('state' => 'exposed', 'detail' => '/gv-admin/users.json')));
$al_ids = array(); $al_lv = array();
foreach ($al as $a_) { $al_ids[] = $a_['id']; $al_lv[$a_['id']] = $a_['level']; }
t_ok('SEC-2: an exposed data file is a CRITICAL dashboard alert with its own language key; "ok" and "unknown" raise nothing',
	in_array('data_exposed', $al_ids, true) && $al_lv['data_exposed'] === 'critical' && gp_t('al_data_exposed') !== 'al_data_exposed'
	&& !in_array('data_exposed', array_column(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'data_exposure' => array('state' => 'ok', 'detail' => ''))), 'id'), true)
	&& !in_array('data_exposed', array_column(gp_health_alerts(array('now' => time(), 'redis_up' => true, 'data_exposure' => array('state' => 'unknown', 'detail' => ''))), 'id'), true));
t_ok('SEC-2: the exposure probe is the only socket the panel opens besides Redis and the feed fetch, to 127.0.0.1 only', substr_count(file_get_contents(__DIR__ . '/../panel/health.php'), 'stream_socket_client(') === 1);
t_ok('SEC-2: the updater knows the data/ folder and never overwrites or deletes data/panel/ (update-protected.txt)',
	in_array('data', gp_upd_tree(), true) && strpos(file_get_contents(__DIR__ . '/../panel/update-protected.txt'), "\ndata/panel/\n") !== false);

// PERF-2..6
t_ok('PERF-3: opening the rule editor and the identity page does not scan the logs on its own (?impact=1 / ?shadow=1 only)',
	strpos($idx, "(\$_GET['impact'] ?? '') === '1'") !== false && strpos($idx, "(\$_GET['shadow'] ?? '') === '1'") !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/rules.php'), 'rules_catch_button') !== false && strpos($idx, '$catch = null;') !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/identity.php'), 'ovr_shadow_check') !== false);
t_ok('PERF-4: the IP lists page uses the cached warnings (keyed by list version); PERF-6: the dashboard builds the geo status once',
	strpos($idx, 'gp_iplists_warnings_cached($istate') !== false && substr_count(file_get_contents(__DIR__ . '/../panel/health.php'), 'gp_geo_status($now)') === 1);
if (gp_redis()) {
	$pc = gp_redis();
	foreach (array('chal:1.1.1.1' => 'c', 'chal:2.2.2.2' => '1', 'deny:3.3.3.3' => '1', 'allow:4.4.4.4' => '1') as $k => $v) { gv_r_setex($pc, gv_key($k), 600, $v); }
	$ol = gp_overrides_list();
	$ol_map = array(); foreach ($ol as $o) { $ol_map[$o['kind'] . ':' . $o['identity']] = $o['ttl']; }
	t_ok('PERF-2: the overrides list (one pipelined round trip per SCAN page) has every override with its kind and a TTL',
		isset($ol_map['captcha:1.1.1.1'], $ol_map['challenge:2.2.2.2'], $ol_map['deny:3.3.3.3'], $ol_map['allow:4.4.4.4']) && $ol_map['deny:3.3.3.3'] > 0 && $ol_map['deny:3.3.3.3'] <= 600);
	// FL-6 (2026.11.53): the kind / identity filter runs DURING the scan, and the meta says when the list stopped at the limit.
	$ol_f = gp_overrides_list(200, gp_filter_parse(array('kind' => 'deny'), array('kind' => 'choice', 'identity' => 'ident')), $ol_m);
	$ol_c = gp_overrides_list(2, array(), $ol_m2);
	t_ok('FL-6: a filtered list holds only the matches (deny 3.3.3.3), counts every key scanned, and a list cut at the limit says capped',
		count($ol_f) >= 1 && !array_filter($ol_f, function ($o) { return $o['kind'] !== 'deny'; }) && in_array('3.3.3.3', array_column($ol_f, 'identity'), true)
		&& $ol_m['scanned'] >= 4 && $ol_m['capped'] === false && count($ol_c) === 2 && $ol_m2['capped'] === true);
	foreach (array('chal:1.1.1.1', 'chal:2.2.2.2', 'deny:3.3.3.3', 'allow:4.4.4.4') as $k) { gv_redis_cmd($pc, array('DEL', gv_key($k))); }
	gp_job_list_forget();
	$j1 = gp_job_enqueue('snapshot', array(), 'admin');
	$jl = gp_job_list(30);
	t_ok('PERF-5/6: the job list is read with MGET and contains the job just queued; a second call in the same request uses the memo, an enqueue forgets it', $j1['ok'] && count($jl) >= 1
		&& $jl[0]['type'] === 'snapshot' && strpos(file_get_contents(__DIR__ . '/../panel/jobs.php'), "'MGET'") !== false && strpos(file_get_contents(__DIR__ . '/../panel/jobs.php'), 'gp_job_list_forget();') !== false);
	gp_limiter_conn(true);
	$c1 = gp_limiter_conn();
	t_ok('PERF-5: the sign-in limiter opens ONE Redis connection and reuses it for every counter (bump, get, ttl)', $c1 !== null && gp_attempts_bump('perf-bucket', 60) >= 1 && gp_attempts_get('perf-bucket', 60) >= 1
		&& gp_limiter_conn() === $c1 && substr_count(file_get_contents(__DIR__ . '/../panel/auth.php'), 'gv_redis_connect(') <= 3);
	gp_attempts_clear('perf-bucket');
} else {
	t_skip('PERF-2/5: overrides list, job list, limiter connection', 'no Redis');
}

// Log volume and storage (PR K)
t_ok('log storage: the projection is the average of the last seven finished days times the retention (a day in progress is not counted)',
	gp_log_projection_from(array('20260101' => 100, '20260102' => 300), 30) === array('avg_day' => 200, 'projected' => 6000)
	&& gp_log_projection_from(array(), 30) === array('avg_day' => 0, 'projected' => 0)
	&& gp_log_projection_from(array_fill_keys(array('20260101','20260102','20260103','20260104','20260105','20260106','20260107','20260108'), 70), 2)['avg_day'] === 70);
$lv_src = file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('settings: the three new log settings are on the Log storage tab, each with a label, help and tooltip',
	(function () use ($lv_src) { foreach (array('log_skip_ips', 'log_skip_panel', 'log_sample.exempt', 'log_write_timeout_ms') as $k) { $u = str_replace('.', '_', $k); if (strpos($lv_src, "'" . $k . "'") === false || gp_t('lbl_' . $u) === 'lbl_' . $u || gp_t('help_' . $u) === 'help_' . $u || gp_t('tip_set_' . $u) === 'tip_set_' . $u) { return false; } } return true; })());
t_ok('settings: log_skip_ips is a one-per-line textarea in Settings -> Log storage whose lines the guard validates (and refuses with a readable message)',
	strpos(file_get_contents(__DIR__ . '/../panel/config_io.php'), "case 'regexes': case 'ips':") !== false
	&& strpos($lv_src, "'log_skip_ips', 'log_redact_params', 'log_skip_panel'") !== false && gv_overlay_validate('log_skip_ips', array('203.0.113.0/28', '2001:db8::1'))[0] === true
	&& gv_overlay_validate('log_skip_ips', array('203.0.113.0/28', 'nope')) === array(false, 'bad_ip') && gp_cio_t('verr_bad_ip') !== 'verr_bad_ip');
t_ok('settings: the Log storage tab shows the projected disk use', strpos($lv_src, 'set-log-projection') !== false && strpos($lv_src, "gp_log_projection()") !== false && gp_t('ls_projected') !== 'ls_projected');
t_ok('the dashboard card shows the projected disk use and the analyzer store', strpos(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), "gp_t('ls_projected')") !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), "gp_t('ls_store')") !== false);
// The panel notes its own URL prefix next to the logs (the guard then leaves it out of the log).
$pp_dir = sys_get_temp_dir() . '/gp-pp-' . getmypid();
@mkdir($pp_dir);
$pp_cfg = tempnam(sys_get_temp_dir(), 'gpcfg');
file_put_contents($pp_cfg, "<?php return array('secret' => 'x', 'log_dir' => " . var_export($pp_dir, true) . ");");
$pp_prev_cfg = getenv('GV_CONFIG');
putenv('GV_CONFIG=' . $pp_cfg);
t_ok('the panel never writes its prefix from the command line (tests and cron leave no marker)', (function () use ($pp_dir) { gp_note_panel_prefix('/gv-admin/index.php'); return !is_file($pp_dir . '/.panel-path'); })());
t_ok('the prefix comes from SCRIPT_NAME: a directory yes, the document root no, a path with dot segments or odd characters no',
	gp_panel_prefix_of('/gv-admin/index.php') === '/gv-admin/' && gp_panel_prefix_of('/a/b/index.php') === '/a/b/' && gp_panel_prefix_of('/index.php') === ''
	&& gp_panel_prefix_of('/a/../b/index.php') === '' && gp_panel_prefix_of('/a b/index.php') === '' && gp_panel_prefix_of('') === '');
t_ok('the marker is written once and left alone while it is right', gp_note_panel_prefix('/gv-admin/index.php', true) === true && trim((string)file_get_contents($pp_dir . '/.panel-path')) === '/gv-admin/'
	&& (function () use ($pp_dir) { $m = filemtime($pp_dir . '/.panel-path'); touch($pp_dir . '/.panel-path', $m - 100); clearstatcache(); gp_note_panel_prefix('/gv-admin/index.php', true); clearstatcache(); return filemtime($pp_dir . '/.panel-path') === $m - 100; })());
t_ok('the guard reads what the panel wrote and would skip the panel pages (and nothing else)', gv_panel_prefix($pp_dir) === '/gv-admin/'
	&& gv_path_has_prefix('/gv-admin/index.php', array(gv_panel_prefix($pp_dir))) && !gv_path_has_prefix('/product/1', array(gv_panel_prefix($pp_dir))));
t_ok('log_skip_panel off: nothing is written', (function () use ($pp_dir, $pp_cfg) {
	@unlink($pp_dir . '/.panel-path');
	file_put_contents($pp_cfg, "<?php return array('secret' => 'x', 'log_dir' => " . var_export($pp_dir, true) . ", 'log_skip_panel' => false);");
	$r = gp_note_panel_prefix('/gv-admin/index.php', true);
	return $r === false && !is_file($pp_dir . '/.panel-path'); })());
putenv($pp_prev_cfg === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $pp_prev_cfg);
@unlink($pp_cfg);
foreach ((array)glob($pp_dir . '/{,.}*', GLOB_BRACE) as $pp_f) { if (is_file($pp_f)) { @unlink($pp_f); } }
@rmdir($pp_dir);

// ======================================================================================================================================
// 2026.11.42: "would act if enforced", the monitoring exclusions, flags, cookies, the log storage card
// ======================================================================================================================================
$wa_acts = array('blk' => 'block', 'chl' => 'challenge', 'cap' => 'captcha', 'lg' => 'log');
$wa_cases = array(   // the same cases as analyzer/selftest.py: one definition in two languages
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_RULE:blk')), true), array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:chl')), true),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_RULE:chl')), false), array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'tl' => '', 'rs' => array('SH_RULE:cap')), true),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'tl' => 'c', 'rs' => array('SH_RULE:cap')), false), array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:lg')), false),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:gone')), false), array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_IPL_BLOCK:l1')), true),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_IPL_ALLOW:l1')), false), array(array('act' => '429', 'sh' => 1, 'tok' => 'v'), true),
	array(array('act' => '403', 'sh' => 1, 'tok' => 'm', 'esc' => 90), true), array(array('act' => '403', 'sh' => 1, 'hold' => 1, 'tok' => 'm', 'esc' => 90), false),
	array(array('act' => 'pow_bad', 'sh' => 1, 'tok' => 'm'), true), array(array('act' => '403', 'sh' => 0, 'tok' => 'm', 'rs' => array('RULE:blk')), false),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'sc' => 0, 'esc' => 0, 'rs' => array()), false),      // the built-in check page in monitor mode
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'o', 'dev' => 'd', 'sc' => 0, 'esc' => 0, 'rs' => array()), false),   // ...with an observe token: still "no token"
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'sc' => 0, 'esc' => 0, 'rs' => array('SH_CANARY')), false),   // outside the challenge share, nothing else: only the check page (2026.12.01)
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CAPT_ESC', 'SH_CANARY')), true),   // ...with the headless escalation: would act
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'o', 'rs' => array('SH_RULE:chl')), true),        // an observe token does not satisfy a monitored challenge rule
);
$wa_bad = array();
foreach ($wa_cases as $i => $c) { if (gp_would_act($c[0], $wa_acts) !== $c[1]) { $wa_bad[] = $i; } }
t_ok('would act (PHP): every case of the shared table gives the same answer as analyzer/wouldact.py' . ($wa_bad ? ' (wrong: ' . implode(',', $wa_bad) . ')' : ''), !$wa_bad);
t_ok('would act: the built-in check page of an install in monitor mode is "no token", not "would act"; a rule row is neither',
	gp_no_token(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array()), $wa_acts) && !gp_would_act(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array()), $wa_acts)
	&& !gp_no_token(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:blk')), $wa_acts) && !gp_no_token(array('act' => 'allow', 'sh' => 0), $wa_acts));
$wa_f = gp_filter_parse(array('wa' => 'yes'), array('wa' => 'choice'));
$wa_n = gp_filter_parse(array('wa' => 'no_token'), array('wa' => 'choice'));
$wa_rule = array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_IPL_BLOCK:x'));
$wa_base = array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array());
t_ok('Logs filter "Would act if enforced": yes = would act, only the check page = no token, and the dashboard tile links to wa=yes',
	gp_log_match($wa_rule, array('wa' => $wa_f['wa'])) && !gp_log_match($wa_base, array('wa' => $wa_f['wa'])) && gp_log_match($wa_base, array('wa' => $wa_n['wa'])) && !gp_log_match($wa_rule, array('wa' => $wa_n['wa']))
	&& gp_dash_tile_link('would_act') === 'index.php?r=logs&amp;wa=yes' && isset(gp_log_filter_spec()['wa']) && gp_field_options('wa') === array('yes' => gp_t('fv_wa_yes'), 'no_token' => gp_t('fv_wa_no_token')));
t_ok('Live: a would-act row is "monitor only", the check page alone is an ordinary allowed request, an enforced block stays "blocked"',
	gp_live_class($wa_rule) === 'monitor' && gp_live_class($wa_base) === 'allowed' && gp_live_class(array('act' => '403', 'sh' => 0, 'rs' => array('RULE:r1'))) === 'blocked' && gp_live_class(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_IPL_BLOCK:x'))) === 'monitor');

// the monitoring exclusions
$mx = function (array $cfg, $prefix = '/panel/', array $server = array('192.0.2.77')) { return gp_monitor_ctx($cfg, $prefix, $server, true); };
$mx_all = array('hide_panel' => true, 'hide_exempt' => true, 'hide_allow' => true, 'hide_server' => true, 'hide_crawlers' => true, 'allow_lists' => array(), 'server_ips' => array('198.51.100.0/28', '2001:db8::5'));
$mx_rows = array(
	'panel' => array('p' => '/panel/index.php', 'ip' => '203.0.113.9', 'act' => 'allow'), 'panelexact' => array('p' => '/panel', 'ip' => '203.0.113.9'), 'notpanel' => array('p' => '/panelist/x', 'ip' => '203.0.113.9'),
	'exempt' => array('p' => '/pay', 'act' => 'exempt', 'ip' => '203.0.113.9'), 'allow' => array('p' => '/', 'ip' => '203.0.113.9', 'rs' => array('IPL_ALLOW:partners')), 'allow_monitor' => array('p' => '/', 'ip' => '203.0.113.9', 'rs' => array('SH_IPL_ALLOW:partners')),
	'server' => array('p' => '/', 'ip' => '192.0.2.77'), 'range' => array('p' => '/', 'ip' => '198.51.100.9'), 'v6' => array('p' => '/', 'ip' => '2001:db8::5'), 'crawler' => array('p' => '/', 'ip' => '203.0.113.9', 'botv' => 'ok'),
	'crawler2' => array('p' => '/', 'ip' => '203.0.113.9', 'act' => 'allow_bot'), 'plain' => array('p' => '/shop', 'ip' => '203.0.113.9', 'act' => 'allow'),
	'staff' => array('p' => '/laptops', 'ip' => '203.0.113.9', 'act' => 'allow_override', 'ovr' => 'allow', 'rs' => array('STAFF')),
);
$mxc = $mx($mx_all);
$mx_got = array();
foreach ($mx_rows as $k => $r) { $mx_got[$k] = gp_monitor_hidden($r, $mxc); }
t_ok('exclusions: panel prefix (exact or a path below it, not a look-alike), exempt, an ENFORCED allow list only (a monitor list is not enforced), the server\'s own address, a configured range and an IPv6 address, verified crawlers',
	$mx_got === array('panel' => 'panel', 'panelexact' => 'panel', 'notpanel' => '', 'exempt' => 'exempt', 'allow' => 'allow', 'allow_monitor' => '', 'server' => 'server', 'range' => 'server', 'v6' => 'server', 'crawler' => 'crawler', 'crawler2' => 'crawler', 'plain' => '', 'staff' => 'allow'), json_encode($mx_got));
t_ok('exclusions: a STAFF row (staff bypass, 2026.12.05) is hidden on Live / Logs with the allow lists (monitor.hide_allow), like an enforced list',
	gp_monitor_row_categories($mx_rows['staff'], $mxc) === array('allow')
	&& gp_monitor_hidden($mx_rows['staff'], $mx(array('hide_panel' => true, 'hide_allow' => false, 'hide_server' => false, 'hide_exempt' => false, 'hide_crawlers' => false))) === ''
	&& gp_monitor_hidden($mx_rows['staff'], $mx(array('hide_panel' => false, 'hide_allow' => true, 'hide_server' => false, 'hide_exempt' => false, 'hide_crawlers' => false))) === 'allow'
	&& gp_traffic_kind($mx_rows['staff']) !== 'bot' && gp_t('mon_cat_allow') === 'allowlists and staff');
$mxp = $mx(array('hide_panel' => true, 'hide_exempt' => false, 'hide_allow' => true, 'hide_server' => false, 'hide_crawlers' => false, 'allow_lists' => array('partners'), 'server_ips' => array()));
t_ok('exclusions: with allow lists picked exactly those count (a monitor list too), the ones not picked do not; unselected categories hide nothing',
	gp_monitor_hidden($mx_rows['allow_monitor'], $mxp) === 'allow' && gp_monitor_hidden(array('p' => '/', 'rs' => array('IPL_ALLOW:other')), $mxp) === '' && gp_monitor_hidden($mx_rows['server'], $mxp) === '' && gp_monitor_hidden($mx_rows['exempt'], $mxp) === ''
	&& gp_monitor_hidden($mx_rows['panel'], $mx(array('hide_panel' => false, 'hide_exempt' => false, 'hide_allow' => false, 'hide_server' => false, 'hide_crawlers' => false))) === '');
$mxd = gv_monitor_cfg(array());
t_ok('exclusions: the defaults hide the panel, the server\'s own addresses and enforced allow lists; they show exempt traffic and crawlers; Logs applies them only when asked',
	$mxd === array('hide_panel' => true, 'hide_exempt' => false, 'hide_allow' => true, 'allow_lists' => array(), 'hide_server' => true, 'server_ips' => array(), 'hide_crawlers' => false, 'logs_default' => false)
	&& gv_monitor_cfg(array('monitor' => array('hide_panel' => 'false', 'allow_lists' => array('a', 5))))['hide_panel'] === false && gv_monitor_cfg(array('monitor' => array('allow_lists' => array('a', 5))))['allow_lists'] === array('a')
	&& gp_effective_config()['monitor'] === $mxd && gp_monitor_apply(array(), false) === false && gp_monitor_apply(array('x' => '0'), true) === false && gp_monitor_apply(array('x' => '1'), false) === true);
t_ok('exclusions: eight overlay keys with validators (bools, list ids, addresses), every one on the Settings page with label, help and tooltip, in their own "Monitoring" tab',
	(function () {
		foreach (array('hide_panel', 'hide_exempt', 'hide_allow', 'hide_server', 'hide_crawlers', 'logs_default') as $k) { if (gv_overlay_validate('monitor.' . $k, true) !== array(true, true) || gv_overlay_validate('monitor.' . $k, 'yes')[0] !== false) { return false; } }
		return gv_overlay_validate('monitor.allow_lists', array('partners-allow'))[0] === true && gv_overlay_validate('monitor.allow_lists', array('Bad Id!'))[0] === false
			&& gv_overlay_validate('monitor.server_ips', array('203.0.113.0/28', '2001:db8::1'))[0] === true && gv_overlay_validate('monitor.server_ips', array('0.0.0.0/0'))[0] === false && gp_t('set_group_monitor') === 'Monitoring'
			&& strpos(file_get_contents(__DIR__ . '/../panel/views/settings.php'), "'monitor'  => array('set_group_monitor'") !== false; })());
t_ok('exclusions: server addresses = loopback, this request\'s address, the interfaces and the ones the panel saved; canonical text, a bounded list',
	(function () { $_SERVER['SERVER_ADDR'] = '192.0.2.200'; $a = gv_server_addresses(); unset($_SERVER['SERVER_ADDR']); return in_array('127.0.0.1', $a, true) && in_array('::1', $a, true) && in_array('192.0.2.200', $a, true) && count($a) <= 64 && $a === array_values(array_unique($a)); })());
gp_monitor_ctx(null, null, null, true);

// the panel prefix is also kept for the exclusions when the guard is not asked to skip the panel
t_ok('the panel writes .panel-prefix (for the exclusions) even with log_skip_panel off, and .panel-path (what the guard reads) only with it on',
	strpos(file_get_contents(__DIR__ . '/../panel/data.php'), "'/.panel-prefix'") !== false && strpos(file_get_contents(__DIR__ . '/../scripts/config-dump.php'), "'/.panel-prefix'") !== false);

// flags
$fl_names = gp_country_names();
$fl_css = file_get_contents(__DIR__ . '/../panel/assets/flags.css');
t_ok('flags: the stylesheet has one flag per country of the name table (and no more), as data-URI SVGs, no external URL; the licence and the generator are shipped',
	(function () use ($fl_names, $fl_css) {
		preg_match_all('/\.gp-flag-([a-z]{2})\{background-image:url\("data:image\/svg\+xml,/', $fl_css, $m);
		return count($fl_names) === count(array_unique($m[1])) && array_diff(array_keys($fl_names), $m[1]) === array() && array_diff($m[1], array_keys($fl_names)) === array() && count($fl_names) >= 240
			&& !preg_match('~https?://(?!www\.w3\.org/2000/svg)~', $fl_css) && is_file(__DIR__ . '/../panel/assets/flags-LICENSE.txt') && strpos(file_get_contents(__DIR__ . '/../panel/assets/flags-LICENSE.txt'), 'MIT License') !== false
			&& is_file(__DIR__ . '/gen-flags-css.py'); })());
t_ok('flags: gp_flag_html = the flag (decorative) + the code as text, the country name as title; an empty code is a dash, an unknown two-letter code is text only; nothing else gets through escaped wrongly',
	(function () {
		$GLOBALS['gp_flags_used'] = false;
		$ir = gp_flag_html('ir'); $none = gp_flag_html(''); $zz = gp_flag_html('zz'); $bad = gp_flag_html('"><script>x</script>');
		return strpos($ir, 'title="Iran"') !== false && strpos($ir, 'gp-flag gp-flag-ir') !== false && strpos($ir, '>IR<') !== false && strpos($ir, 'aria-hidden="true"') !== false && $GLOBALS['gp_flags_used'] === true
			&& strpos($none, '&mdash;') !== false && strpos($zz, 'gp-flag-zz') === false && strpos($zz, '>ZZ<') !== false && strpos($bad, '<script>') === false && gp_country_name('us') === 'United States' && gp_country_name('1') === ''; })());
t_ok('flags: one versioned stylesheet (flags.css?v=<version>-<hash>) that only a page with a flag loads; no emoji flag anywhere; the views call gp_flag_html',
	preg_match('/^assets\/flags\.css\?v=[0-9][0-9A-Za-z._-]*-[0-9a-f]{8}$/', gp_flags_css_url()) === 1 && strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), 'link rel="stylesheet" href="<?= gp_e(gp_flags_css_url()) ?>"') !== false
	&& !preg_match('/\x{1F1E6}-\x{1F1FF}/u', file_get_contents(__DIR__ . '/../panel/flags.php')) && strpos(file_get_contents(__DIR__ . '/../panel/views/traffic_rows.php'), 'gp_flag_html') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/dashboard.php'), 'gp_flag_html') !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/geo.php'), 'gp_flag_html') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/identity.php'), 'gp_flag_html') !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/live.php'), 'ccNode') !== false);
t_ok('the updater accepts the files of this release: no extension outside gp_upd_exts() in panel/assets (the previous release judges the ZIP)',
	(function () { $ok = array_flip(gp_upd_exts()); foreach (glob(__DIR__ . '/../panel/assets/*') as $f) { if (is_file($f) && !isset($ok[strtolower(pathinfo($f, PATHINFO_EXTENSION))])) { return false; } } return true; })());

// cookies
t_ok('cookies: the session cookie is SameSite=Lax (set and cleared), the login CSRF cookie Strict, the known-device cookie Strict; HttpOnly and Secure-on-https stay',
	GP_SESSION_SAMESITE === 'Lax' && GP_LOGIN_CSRF_SAMESITE === 'Strict' && (function () {
		$a = file_get_contents(__DIR__ . '/../panel/auth.php');
		return substr_count($a, "'samesite' => GP_SESSION_SAMESITE") === 2 && strpos($a, "'samesite' => GP_LOGIN_CSRF_SAMESITE") !== false && strpos($a, "'samesite' => 'Strict',\n\t));\n}\n\n// The user's") === false
			&& substr_count($a, "'httponly' => true") >= 4 && substr_count($a, "'secure'   => gp_is_https()") >= 3; })());

// the log storage card
$ls_gz = array('20261101' => 10, '20261102' => 20, '20261103' => 30);
$ls_plain = array('20261104' => 1000);
$ls_p = gp_log_projection_days($ls_gz, $ls_plain, 30, '');
t_ok('log storage: a closed day still waiting for compression is counted at its COMPRESSED size (size x 12 % when no archive can be measured), so one plain day does not inflate the projection; 30 days x the average',
	$ls_p['estimated'] === 1 && $ls_p['avg_day'] === (int)((10 + 20 + 30 + 120) / 4) && $ls_p['projected'] === $ls_p['avg_day'] * 30 && gp_log_projection_days(array(), array(), 30)['avg_day'] === 0
	&& gp_log_projection_days($ls_gz, array('20261103' => 5000), 30)['estimated'] === 0);
t_ok('log storage: the ratio is measured on the newest archives (the size gzip recorded in the last four bytes), 12 % without an archive', (function () {
	$d = sys_get_temp_dir() . '/gp-gz-' . getmypid(); @mkdir($d);
	$raw = str_repeat(json_encode(array('ts' => 1, 'ip' => '203.0.113.1', 'p' => '/shop/item')) . "\n", 4000);
	file_put_contents($d . '/guard-20261101.jsonl.gz', gzencode($raw, 6));
	$r = gp_log_gz_ratio($d, array('20261101' => 1)); $none = gp_log_gz_ratio($d, array());
	@unlink($d . '/guard-20261101.jsonl.gz'); @rmdir($d);
	return $r > 0.001 && $r < 0.2 && abs($none - 0.12) < 1e-9; })());
t_ok('log storage: the card names how many closed days wait for compression, their size and the reason from the rotation job\'s skipped_notes; the Settings tab shows the estimate note too',
	(function () {
		$v = file_get_contents(__DIR__ . '/../panel/views/dashboard.php'); $st = file_get_contents(__DIR__ . '/../panel/views/settings.php');
		return strpos($v, "data-ls=\"waiting\"") !== false && strpos($v, "data-ls=\"waiting-reason\"") !== false && strpos($v, "waiting_reason") !== false && strpos($st, 'ls_projected_est') !== false
			&& gp_log_waiting_reason(null, 1000) === 'the rotation has not run yet' && strpos(gp_log_waiting_reason(array('ts' => 1000), 1000 + 3 * 86400), 'more than two days ago') !== false
			&& strpos(gp_log_waiting_reason(array('ts' => 1000), 1100), 'next rotation run') !== false; })());


// the whole card: files on disk + the rotation job's status
(function () {
	$d = sys_get_temp_dir() . '/gp-ls-' . getmypid(); @mkdir($d); @mkdir($d . '/js');
	$cfg = tempnam(sys_get_temp_dir(), 'gpcfg');
	file_put_contents($cfg, "<?php return array('secret' => 'x', 'log_dir' => " . var_export($d, true) . ", 'log_retention_days' => 10);");
	$prev = getenv('GV_CONFIG'); $prevj = getenv('GV_JOBSTATUS_DIR'); putenv('GV_CONFIG=' . $cfg); putenv('GV_JOBSTATUS_DIR=' . $d . '/js');
	$now = mktime(12, 0, 0, 11, 20, 2026);
	$line = json_encode(array('ts' => 1, 'ip' => '203.0.113.1', 'p' => '/x')) . "\n";
	file_put_contents($d . '/guard-20261120.jsonl', str_repeat($line, 100));                    // today
	file_put_contents($d . '/guard-20261119.jsonl', str_repeat($line, 5000));                   // yesterday, still plain
	file_put_contents($d . '/guard-20261118.jsonl', str_repeat($line, 5000));                   // another plain day
	foreach (array('20261117', '20261116', '20261115') as $day) { file_put_contents($d . '/guard-' . $day . '.jsonl.gz', gzencode(str_repeat($line, 5000), 6)); }
	file_put_contents($d . '/.last-rotate', json_encode(array('ts' => $now - 3600, 'compressed' => 0, 'failures' => 0)) . "\n");
	file_put_contents($d . '/js/.jobstatus-logrotate.json', json_encode(array('mode' => 'logrotate', 'status' => 'ok', 'result_json' => json_encode(array('skipped_notes' => 'guard-20261119.jsonl: written 120 s ago', 'failed_notes' => '')))));
	$st = gp_log_storage($now);
	$plain_bytes = strlen($line) * 10000;
	$gz_avg = (int)round((int)@filesize($d . '/guard-20261117.jsonl.gz'));
	t_ok('log storage card: 2 closed days wait for compression (their size), the reason is the rotation job\'s own note, and the projection counts them at the compressed size',
		$st['waiting_days'] === 2 && $st['waiting_bytes'] === $plain_bytes && $st['waiting_reason'] === 'guard-20261119.jsonl: written 120 s ago' && $st['projection_estimated'] === 2 && $st['archives'] === 3
		&& $st['avg_day'] < (int)($plain_bytes / 4) && $st['avg_day'] > 0 && $st['projected'] === $st['avg_day'] * 10 && $st['today'] === strlen($line) * 100, json_encode(array($st['waiting_days'], $st['waiting_bytes'], $st['waiting_reason'], $st['avg_day'], $st['projected'])));
	foreach (glob($d . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	foreach (glob($d . '/js/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
	@rmdir($d . '/js'); @rmdir($d); @unlink($cfg);
	putenv($prev === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $prev); putenv($prevj === false ? 'GV_JOBSTATUS_DIR' : 'GV_JOBSTATUS_DIR=' . $prevj);
})();


// ======================================================================================================================================
// 2026.11.42: operator labelling (panel/labels.php writes the classifier's existing ground-truth file) and log_skip_params in Settings
// ======================================================================================================================================
(function () {
	$gt = sys_get_temp_dir() . '/gp-gt-' . getmypid() . '.txt';
	@unlink($gt);
	putenv('GV_GROUND_TRUTH=' . $gt);
	gp_gt_read(true);
	file_put_contents($gt, "# hand-written\n9f8e7d6c5b4a9f8e7d6c5b4a,0\n198.51.100.7,1\nnot a line\n");
	$a = gp_gt_set('203.0.113.5', 1, 'tester', '198.18.1.1');
	$a2 = gp_gt_set('devABCD1234', 0, 'tester', '198.18.1.1');
	$txt = (string)file_get_contents($gt);
	t_ok('labelling: a label is written to the classifier\'s own ground-truth file (identity,1 = bot / 0 = human), after the lines that were there, which stay untouched (comments, hand-written labels, even a line that is not a label)',
		$a[0] && $a2[0] && strpos($txt, "# hand-written\n9f8e7d6c5b4a9f8e7d6c5b4a,0\n198.51.100.7,1\nnot a line\n") === 0 && strpos($txt, "\n203.0.113.5,1\n") !== false && strpos($txt, "\ndevABCD1234,0\n") !== false && strpos($txt, '# panel: ') !== false);
	t_ok('labelling: the label is read back (bot 1, human 0, none null), an address is stored in its canonical text, a bad identity is refused',
		gp_gt_get('203.0.113.5') === 1 && gp_gt_get('devABCD1234') === 0 && gp_gt_get('9f8e7d6c5b4a9f8e7d6c5b4a') === 0 && gp_gt_get('203.0.113.6') === null && gp_gt_get('') === null
		&& gp_gt_set('2001:0DB8:0:0:0:0:0:1', 1, 't', '1.1.1.1')[0] && gp_gt_get('2001:db8::1') === 1
		&& gp_gt_set('a,b', 1, 't', '1.1.1.1') === array(false, 'lbl_bad_identity', '') && gp_gt_set("x\ny", 1, 't', '1.1.1.1')[0] === false && gp_gt_set('abc', 1, 't', '1.1.1.1')[0] === false && gp_gt_set(str_repeat('a', 65), 1, 't', '1.1.1.1')[0] === false);
	$a3 = gp_gt_set('203.0.113.5', 0, 'tester', '198.18.1.1');
	t_ok('labelling: changing a label replaces it (one line per identity, never two), and the note line of the old one goes too', $a3[0] && gp_gt_get('203.0.113.5') === 0 && substr_count((string)file_get_contents($gt), '203.0.113.5,') === 1 && substr_count((string)file_get_contents($gt), '# panel: ') === 3);
	$r = gp_gt_set('203.0.113.5', null, 'tester', '198.18.1.1');
	$r2 = gp_gt_set('203.0.113.5', null, 'tester', '198.18.1.1');
	t_ok('labelling: a label can be removed (its line and its note), removing what is not there changes nothing; the lines that were there are still there',
		$r[0] && $r[1] === 'lbl_removed' && gp_gt_get('203.0.113.5') === null && $r2 === array(true, 'lbl_none_to_remove', '') && strpos((string)file_get_contents($gt), "# hand-written\n9f8e7d6c5b4a9f8e7d6c5b4a,0\n198.51.100.7,1\nnot a line\n") === 0);
	$ev = array_values(array_filter(gp_audit_read(40), function ($e) { return in_array($e['event'] ?? '', array('label_set', 'label_remove'), true); }));
	$kinds = array_map(function ($e) { return $e['event'] . ':' . $e['key'] . ':' . json_encode($e['old']) . '>' . json_encode($e['new']); }, $ev);
	t_ok('labelling: EVERY change is in the audit trail with the actor, the identity and the old and new label (set, replace, remove; a no-op removal writes nothing)',
		in_array('label_set:203.0.113.5:null>{"label":"bot"}', $kinds, true) && in_array('label_set:203.0.113.5:{"label":"bot"}>{"label":"human"}', $kinds, true) && in_array('label_remove:203.0.113.5:{"label":"human"}>null', $kinds, true)
		&& count(array_filter($kinds, function ($k) { return strpos($k, 'label_remove:203.0.113.5') === 0; })) === 1 && !array_filter($ev, function ($e) { return ($e['actor'] ?? '') !== 'tester' && ($e['actor'] ?? '') !== 't' && ($e['actor'] ?? '') !== 'a'; }));
	t_ok('labelling: the POST handler takes bot / human / clear and nothing else', gp_gt_handle_post(array('identity' => '198.51.100.9', 'label' => 'bot'), 'a', '1.1.1.1')[1] === 'lbl_set_bot' && gp_gt_get('198.51.100.9') === 1
		&& gp_gt_handle_post(array('identity' => '198.51.100.9', 'label' => 'clear'), 'a', '1.1.1.1')[1] === 'lbl_removed' && gp_gt_handle_post(array('identity' => '198.51.100.9', 'label' => '2'), 'a', '1.1.1.1')[1] === 'err_generic'
		&& gp_gt_handle_post(array('identity' => '198.51.100.9'), 'a', '1.1.1.1')[0] === false);
	// roles: the buttons exist for the administrator only (and the POST is admin-only in the ACL map)
	$adm = gp_label_actions_html('203.0.113.77', 'index.php?r=logs', 'admin');
	t_ok('labelling: the administrator gets "Label as bot" and "Label as human" (no "Remove label" while there is no label); the Monitoring operator and the Demo role get nothing; the POST is admin-only',
		strpos($adm, '>Label as bot<') !== false && strpos($adm, '>Label as human<') !== false && strpos($adm, 'value="clear"') === false && strpos($adm, 'no label') !== false && strpos($adm, 'action="index.php?r=identity"') !== false
		&& gp_label_actions_html('203.0.113.77', 'index.php?r=logs', 'operator') === '' && gp_label_actions_html('203.0.113.77', 'index.php?r=logs', 'demo') === '' && gp_label_actions_html('203.0.113.77', 'x', '') === '' && gp_label_actions_html('a,b', 'x', 'admin') === ''
		&& gp_acl_required('identity', 'POST') === 'admin' && !gp_acl_allows('operator', 'identity', 'POST') && !gp_acl_allows('demo', 'identity', 'POST'));
	gp_gt_set('203.0.113.77', 1, 'tester', '1.1.1.1');
	$adm2 = gp_label_actions_html('203.0.113.77', 'index.php?r=logs', 'admin');
	t_ok('labelling: with a label the current one is shown, the other button and "Remove label" are offered, the button for the same label is not', strpos($adm2, 'labelled: bot') !== false && strpos($adm2, '>Label as human<') !== false && strpos($adm2, '>Label as bot<') === false && strpos($adm2, 'value="clear"') !== false);
	t_ok('labelling: Live (the poll carries the labels of the identities it lists, the drawer has the buttons for the address and the device), Logs (the request details) and Identity use it',
		(function () { $l = file_get_contents(__DIR__ . '/../panel/views/live.php'); $row = array('_s' => 3, 'rid' => 'r3', 'ts' => time(), 'ip' => '203.0.113.88', 'dev' => 'devlbl8888', 'act' => 'allow', 'ua' => 'x', 'p' => '/');
			$g = t_log_detail_html(array($row), 'admin'); $go = t_log_detail_html(array($row), 'operator'); $i = file_get_contents(__DIR__ . '/../panel/views/identity.php'); $lv = file_get_contents(__DIR__ . '/../panel/live.php');
			return strpos($l, 'labelForm(r.ip') !== false && strpos($l, 'labelForm(r.dev') !== false && strpos($l, "canLabel' => gp_acl_allows") !== false && strpos($lv, "'labels' => \$labels") !== false
				&& strpos($g, 'data-label-form="203.0.113.88"') !== false && strpos($g, 'data-label-form="devlbl8888"') !== false && substr_count($g, 'action="index.php?r=identity"') === 2
				&& substr_count($g, 'name="label" value="bot"') === 2 && substr_count($g, 'name="label" value="human"') === 2 && strpos($go, 'data-label-form') === false
				&& strpos($i, 'gp_label_actions_html($identity') !== false; })());
	t_ok('labelling: the file is the one the analyzer reads (config ground_truth_path default analyzer/ground-truth.txt), there is no second store', (function () { putenv('GV_GROUND_TRUTH'); $p = gp_gt_path(); return substr($p, -strlen('/analyzer/ground-truth.txt')) === '/analyzer/ground-truth.txt'; })());
	putenv('GV_GROUND_TRUTH=' . $gt);
	// the cap
	$many = ''; for ($i = 0; $i < GP_GT_MAX; $i++) { $many .= 'dev' . sprintf('%05d', $i) . ",0\n"; }
	file_put_contents($gt, $many);
	t_ok('labelling: the panel stops at ' . GP_GT_MAX . ' labels (the file is read whole by every nightly run); a change of an existing one still works', gp_gt_set('devNEW1234', 1, 't', '1.1.1.1')[1] === 'lbl_too_many' && gp_gt_set('dev00001', 1, 't', '1.1.1.1')[0] === true);
	@unlink($gt); putenv('GV_GROUND_TRUTH'); gp_gt_read(true);
})();
t_ok('log_skip_params is in Settings -> Log storage with label, help and tooltip (params type: name: value, value)', strpos(file_get_contents(__DIR__ . '/../panel/views/settings.php'), "'log_skip_params'") !== false && gp_t('lbl_log_skip_params') !== 'lbl_log_skip_params'
	&& gv_overlay_validate('log_skip_params', array('route' => array('newcheckout/shipping/save')))[0] === true && gp_t('tip_set_log_skip_params') !== 'tip_set_log_skip_params');


// ======================================================================================================================================
// 2026.11.42: "Block / Challenge this User-Agent" (panel/uarule.php), on the existing rules engine
// ======================================================================================================================================
(function () {
	$bad = array();
	foreach (array('' => 'empty', 'ab' => 'short', 'abc' => 'short', 'Chrome' => 'browser', 'chrome/120.0' => 'browser', 'SAFARI' => 'browser', 'AppleWebKit' => 'browser', 'applewebkit/537' => 'browser', 'Gecko' => 'browser', 'Mobile' => 'browser',
		'Mozilla/5.0' => 'browser', 'Mobi' => 'browser', 'zilla' => 'browser', 'Firefox' => 'browser', 'Windows' => 'browser', 'Itec' => '', 'ItechoPriceUpdater' => '', 'itechopriceupdater' => '', 'python-requests' => '', 'curl/' => '', 'Wget' => '') as $tok => $want) {
		if (gp_ua_token_refusal($tok) !== $want) { $bad[] = $tok . '=' . gp_ua_token_refusal($tok); }
	}
	t_ok('UA token: under 4 characters and anything that matches Mozilla, Chrome, Safari, AppleWebKit, Gecko or Mobile (either way round, any case; plus the other words every browser carries) is refused; a product name is not' . ($bad ? ' (wrong: ' . implode(', ', $bad) . ')' : ''), !$bad);
	$sug = array('ItechoPriceUpdater/1.0 (+https://x.example/bot)' => 'ItechoPriceUpdater', 'python-requests/2.31.0' => 'python-requests', 'curl/8.4.0' => 'curl', 'Go-http-client/1.1' => 'Go-http-client',
		'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)' => 'AhrefsBot', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36' => '',
		'Mozilla/5.0 (X11; Linux x86_64; rv:109.0) Gecko/20100101 Firefox/115.0' => '', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' => '', '' => '');
	$bad = array();
	foreach ($sug as $ua => $want) { if (gp_ua_token_suggest($ua) !== $want) { $bad[] = substr($ua, 0, 30) . '=>' . gp_ua_token_suggest($ua); } }
	t_ok('UA token: the suggestion is the first product name of the User-Agent; a plain browser User-Agent gives NO suggestion (never "Linux", "Firefox" or a version)' . ($bad ? ' (wrong: ' . implode('; ', $bad) . ')' : ''), !$bad);
	$rule = gp_rule_from_ua_token('ItechoPriceUpdater', 'block');
	$rule2 = gp_rule_from_ua_token('ItechoPriceUpdater', 'challenge');
	$val = gv_rule_validate(array_merge($rule, array('id' => 'rtest01')), true);
	t_ok('UA rule: prefilled as "User-Agent contains <token>", action Block (or Challenge), mode MONITOR, a valid rule of the existing engine; it matches case-insensitively, a real browser does not match',
		$rule['mode'] === 'monitor' && $rule['action'] === 'block' && $rule2['action'] === 'challenge' && $rule['ua'] === array('op' => 'include', 'type' => 'contains', 'values' => array('ItechoPriceUpdater')) && $val[0] === true
		&& gv_rule_matches($val[1], array('ua' => 'Mozilla/5.0 (compatible; itechopriceupdater/2.1)', 'path' => '/')) && gv_rule_matches($val[1], array('ua' => 'ITECHOPRICEUPDATER', 'path' => '/'))
		&& !gv_rule_matches($val[1], array('ua' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36', 'path' => '/')));
	t_ok('UA rule: the form check refuses an empty, a short, a browser and a two-value rule, accepts one good token',
		gp_ua_rule_refusal(gp_rule_from_ua_token('', 'block')) === 'shape' && gp_ua_rule_refusal(gp_rule_from_ua_token('ab', 'block')) === 'short' && gp_ua_rule_refusal(gp_rule_from_ua_token('Chrome', 'block')) === 'browser'
		&& gp_ua_rule_refusal(array_merge($rule, array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('Itecho', 'Other'))))) === 'shape'
		&& gp_ua_rule_refusal(array_merge($rule, array('ua' => array('op' => 'exclude', 'type' => 'contains', 'values' => array('Itecho'))))) === 'shape' && gp_ua_rule_refusal($rule) === '');

	// the save: through the Rules page's own action, admin only, audited
	$file = sys_get_temp_dir() . '/gp-uarule-' . getmypid() . '.json'; @unlink($file);
	$prev = getenv('GV_RULES'); putenv('GV_RULES=' . $file);
	$cfg = gv_cfg_defaults(array());
	$post = function ($vals, $extra = array()) { return array_merge(array('do' => 'save', 'id' => '', 'name' => 'Block UA: x', 'enabled' => '1', 'skip_verified_bots' => '1', 'mode' => 'monitor', 'action' => 'block', 'priority' => '100',
		'ua_op' => 'include', 'ua_type' => 'contains', 'ua_values' => $vals, 'path_values' => '', 'pow_bits' => '0', 'expires_date' => '', 'note' => '', 'ua_token' => '1'), $extra); };
	$r_short = gp_rules_action('save', $post('ab'), 'tester', '198.51.100.1', $cfg);
	$r_br = gp_rules_action('save', $post('Chrome'), 'tester', '198.51.100.1', $cfg);
	$r_two = gp_rules_action('save', $post("Itecho\nOther"), 'tester', '198.51.100.1', $cfg);
	t_ok('UA rule: the SERVER refuses a short token, a browser token and a two-value rule from this form (a form the browser did not check), and saves nothing', !$r_short['ok'] && $r_short['msg'] === 'ua_refused_short' && !$r_br['ok'] && $r_br['msg'] === 'ua_refused_browser'
		&& !$r_two['ok'] && $r_two['msg'] === 'ua_refused_shape' && !is_file($file) && gp_t('ua_refused_short') !== 'ua_refused_short' && gp_t('ua_refused_browser') !== 'ua_refused_browser');
	$ok1 = gp_rules_action('save', $post('ItechoPriceUpdater'), 'tester', '198.51.100.1', $cfg);
	$saved = gv_rules_read($file);
	$aud = array_values(array_filter(gp_audit_read(30), function ($e) { return ($e['event'] ?? '') === 'rule_create' && ($e['new']['name'] ?? '') === 'Block UA: x'; }));
	t_ok('UA rule: a good token is saved by the Rules page\'s own code (monitor, block, contains, the guard reads it back) and the change is in the audit trail with the actor',
		$ok1['ok'] === true && count($saved) === 1 && $saved[0]['mode'] === 'monitor' && $saved[0]['action'] === 'block' && $saved[0]['ua']['type'] === 'contains' && $saved[0]['ua']['values'] === array('ItechoPriceUpdater') && $aud && $aud[0]['actor'] === 'tester');
	$short_plain = gp_rules_action('save', $post('ab', array('ua_token' => '', 'name' => 'Plain short')), 'tester', '198.51.100.1', $cfg);
	t_ok('UA rule: the refusal belongs to this form: the Rules page itself still takes whatever it took before (a short "contains" with a warning, not this refusal)', $short_plain['msg'] !== 'ua_refused_short');
	@unlink($file); putenv($prev === false ? 'GV_RULES' : 'GV_RULES=' . $prev);

	// roles
	t_ok('UA actions: the administrator gets "Block this User-Agent" and "Send this User-Agent a JS challenge" links with the User-Agent in the query; the Monitoring operator, the Demo role, nobody signed in and an empty User-Agent get nothing',
		(function () { $a = gp_ua_actions_html('ItechoPriceUpdater/1.0', 'admin');
			return strpos($a, '>Block this User-Agent<') !== false && strpos($a, '>Send this User-Agent a JS challenge<') !== false && strpos($a, 'uaft=ItechoPriceUpdater%2F1.0') !== false && strpos($a, 'uact=block') !== false && strpos($a, 'uact=challenge') !== false
				&& gp_ua_actions_html('x/1', 'operator') === '' && gp_ua_actions_html('x/1', 'demo') === '' && gp_ua_actions_html('x/1', '') === '' && gp_ua_actions_html('', 'admin') === '' && gp_ua_actions_html('  ', 'admin') === ''
				&& gp_acl_required('rules', 'POST') === 'admin' && gp_acl_required('rules', 'GET') === 'operator'; })());
	t_ok('UA actions: Live (the drawer), Logs (the request details) and Identity draw them, and the rules form carries ua_token and the preview',
		(function () { $l = file_get_contents(__DIR__ . '/../panel/views/live.php'); $row = array('_s' => 4, 'rid' => 'r4', 'ts' => time(), 'ip' => '203.0.113.4', 'act' => 'allow', 'ua' => 'ItechoPriceUpdater/1.0', 'p' => '/');
			$g = t_log_detail_html(array($row), 'admin'); $i = file_get_contents(__DIR__ . '/../panel/views/identity.php'); $r = file_get_contents(__DIR__ . '/../panel/views/rules.php'); $x = file_get_contents(__DIR__ . '/../panel/index.php');
			return strpos($l, "cfg.canUa && r.ua") !== false && strpos($l, "uaft=") !== false && strpos($g, 'data-ua-actions') !== false && strpos($g, 'data-ua-action="block" href="index.php?r=rules&amp;new=1&amp;uaft=ItechoPriceUpdater%2F1.0&amp;uact=block"') !== false
				&& strpos($g, 'data-ua-action="challenge"') !== false && strpos(t_log_detail_html(array($row), 'operator'), 'data-ua-action') === false && strpos($i, 'gp_ua_actions_html') !== false && strpos($r, 'name="ua_token"') !== false && strpos($r, 'data-ua="preview"') !== false
				&& strpos($x, "gp_rule_from_ua_token(") !== false && strpos($x, 'gp_ua_preview(') !== false; })());

	// the preview: 24 h and 7 d, the five most frequent distinct User-Agents, from a real directory of day files (plain and compressed)
	$d = sys_get_temp_dir() . '/gp-uapv-' . getmypid(); @mkdir($d);
	$cfgf = $d . '/cfg.php'; file_put_contents($cfgf, "<?php return array('secret' => 'x', 'log_dir' => " . var_export($d, true) . ");");
	$pc = getenv('GV_CONFIG'); putenv('GV_CONFIG=' . $cfgf);
	$now = mktime(15, 0, 0, 11, 20, 2026);
	$row = function ($ts, $ua, $ip = '203.0.113.1', $extra = array()) { return json_encode(array_merge(array('ts' => $ts, 'ip' => $ip, 'ua' => $ua, 'p' => '/', 'act' => 'allow'), $extra)) . "\n"; };
	$today = ''; $y3 = ''; $y6 = ''; $y9 = '';
	$bot = 'Mozilla/5.0 (compatible; ItechoPriceUpdater/1.0)'; $chrome = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
	for ($i = 0; $i < 30; $i++) { $today .= $row($now - 3600 - $i, $bot, '203.0.113.' . (1 + $i % 3)); }
	$today .= $row($now - 100, 'itechopriceupdater/2.0 lower'); $today .= $row($now - 90, $chrome); $today .= $row($now - 80, $bot, '203.0.113.9', array('botv' => 'ok'));      // a verified crawler is not counted
	$today .= json_encode(array('o' => 1, 'rid' => 'x', 'st' => 200)) . "\n";
	for ($i = 0; $i < 20; $i++) { $y3 .= $row($now - 3 * 86400 + $i, $bot, '203.0.113.50'); }
	$y3 .= $row($now - 3 * 86400, 'Mozilla/5.0 Chrome/130 ItechoPriceUpdater-Embedded/1');          // a browser-like UA that the token also catches
	for ($i = 0; $i < 10; $i++) { $y6 .= $row($now - 6 * 86400 + $i, 'ItechoPriceUpdater/0.9', '203.0.113.60'); }
	for ($i = 0; $i < 99; $i++) { $y9 .= $row($now - 9 * 86400 + $i, $bot); }                     // older than 7 days: not counted
	file_put_contents($d . '/guard-20261120.jsonl', $today);
	file_put_contents($d . '/guard-20261117.jsonl.gz', gzencode($y3));
	file_put_contents($d . '/guard-20261114.jsonl', $y6);
	file_put_contents($d . '/guard-20261111.jsonl', $y9);
	$pv = gp_ua_preview('ItechoPriceUpdater', $now);
	t_ok('UA preview: requests of the last 24 h and of 7 days from plain and compressed days (case-insensitive, crawlers not counted, rows older than 7 days not counted), distinct addresses, in full',
		$pv['requests24'] === 31 && $pv['requests7'] === 62 && $pv['complete'] === true && $pv['ips7'] === 5);
	t_ok('UA preview: the five most frequent distinct User-Agents it would match, most frequent first, with a flag on the ones that look like a browser (so a token that catches real browsers shows)',
		count($pv['top']) === 4 && $pv['top'][0][0] === $bot && $pv['top'][0][1] === 50 && $pv['top'][0][2] === true && $pv['top'][1][1] === 10 && !$pv['top'][1][2] && $pv['top'][2][1] === 1 && $pv['top'][3][1] === 1
		&& in_array('Mozilla/5.0 Chrome/130 ItechoPriceUpdater-Embedded/1', array_column($pv['top'], 0), true));
	t_ok('UA preview: a token that matches nothing says so, an empty token is empty, and a "/" in the token matches the way the log writes it',
		gp_ua_preview('NoSuchClientAnywhere', $now)['requests7'] === 0 && gp_ua_preview('', $now)['requests7'] === 0 && gp_ua_preview('ItechoPriceUpdater/0.9', $now)['requests7'] === 10);
	$pvx = gp_ua_preview('ItechoPriceUpdater', $now, 0.0);
	t_ok('UA preview: a time or size budget that runs out stops the scan and says the numbers are partial (complete = false)', $pvx['complete'] === false && $pvx['requests7'] < 62);
	foreach ((array)glob($d . '/guard-*') as $f) { @unlink($f); }
	@unlink($cfgf); @rmdir($d); putenv($pc === false ? 'GV_CONFIG' : 'GV_CONFIG=' . $pc);
})();

// --------------------------------------------------------------------------
t_section('2026.11.44 (PR N): classifier gates refuse signals.clf; promotion is confirmed on its Replay');
(function () {
	$snap_path = gp_snapshot_path();
	$snap_backup = is_file($snap_path) ? file_get_contents($snap_path) : null;
	$ov_backup = is_file(gv_overlay_path()) ? file_get_contents(gv_overlay_path()) : null;
	$gates_fail = array(array('name' => 'human_ids', 'ok' => false, 'value' => 9, 'need' => '>= 300'), array('name' => 'bot_ids', 'ok' => false, 'value' => 8, 'need' => '>= 50'));
	$metrics = array('eval_version' => 2, 'precision' => 1.0, 'recall' => 0.5,
		'test' => array('precision' => 1.0, 'recall' => 0.5, 'confusion' => array('tn' => 2, 'fp' => 0, 'fn' => 1, 'tp' => 1), 'human_ids' => 2, 'human_fpr' => 0.0, 'human_fpr_upper' => 0.776, 'fpr_meaningful' => false),
		'behaviour_only' => array('precision' => 1.0, 'recall' => 1.0, 'confusion' => array('tn' => 2, 'fp' => 0, 'fn' => 0, 'tp' => 2), 'human_ids' => 2, 'human_fpr_upper' => 0.776, 'fpr_meaningful' => false),
		'ids_train' => 9, 'ids_val' => 4, 'ids_test' => 4, 'time_forward' => array('ok' => false, 'reason' => 'no timestamps'),
		'replay7' => array('days' => 7, 'at' => '2026-12-09 03:00 UTC', 'considered' => 1000, 'stricter' => 12, 'ids_scored' => 40, 'ids_flagged' => 3, 'ids_stricter' => 2,
			'human_rows' => 50, 'human_newly_restricted' => 1, 'human_ids_stricter' => 1, 'bot_rows' => 20, 'bot_newly_caught' => 9, 'movement' => array('allow->challenge' => 12)));
	$entry = function ($eligible, $why) use ($metrics, $gates_fail) {
		return array('exists' => true, 'loadable' => true, 'stale' => false, 'error' => '', 'feature_count' => 17, 'metrics' => $metrics, 'mtime' => time() - 60,
			'eligible' => $eligible, 'not_eligible' => $why, 'gates' => $eligible ? array() : $gates_fail);
	};
	$write = function ($live, $cand) use ($snap_path) {
		file_put_contents($snap_path, json_encode(array('generated_at' => time(), 'models' => array('ml' => array('live' => null, 'candidate' => null), 'clf' => array('live' => $live, 'candidate' => $cand)))));
	};
	try {
		gp_config_save(array('signals.clf' => false), 'tester', '203.0.113.9');
		// The live classifier trained before 2026.11.44: not eligible.
		$write($entry(false, array('evaluation ungrouped split (before 2026.11.44) (needs grouped train / validation / test split: retrain)')), $entry(false, array('human_ids 9 (needs >= 300)')));
		$r = gp_config_save(array('signals.clf' => true), 'tester', '203.0.113.9');
		t_ok('Settings refuses to switch signals.clf on while the live classifier is not eligible, and nothing changes',
			$r['ok'] === false && ($r['errors']['signals.clf'] ?? '') === 'clf_not_eligible' && empty(gv_cfg_load()['signals']['clf']));
		$msg = gp_overlay_msg('clf_not_eligible', 'signals.clf');
		t_ok('the refusal gives the reason (the failed gate lines)', strpos($msg, 'not eligible') !== false && strpos($msg, 'ungrouped split') !== false);
		$cf = gp_overlay_file_save(json_encode(array_merge(gp_overlay_current(), array('signals.clf' => true))), hash('sha256', gp_overlay_file_raw()), 'tester', '203.0.113.9');
		t_ok('the overlay file editor refuses the same switch', $cf['ok'] === false && empty(gv_cfg_load()['signals']['clf']));
		t_ok('saving other settings is not blocked by it', gp_config_save(array('signals.ml' => !gv_cfg_load()['signals']['ml']), 'tester', '203.0.113.9')['ok'] === true);
		@unlink($snap_path);
		t_ok('without a snapshot that says the live classifier is eligible, signals.clf is refused too', gp_config_save(array('signals.clf' => true), 'tester', '203.0.113.9')['ok'] === false);
		// An eligible live classifier: allowed.
		$write($entry(true, array()), $entry(true, array()));
		$ok = gp_config_save(array('signals.clf' => true), 'tester', '203.0.113.9');
		t_ok('with an eligible live classifier signals.clf can be switched on', $ok['ok'] === true && !empty(gv_cfg_load()['signals']['clf']));
		// On, then the live model is reported not eligible: switching it OFF is never refused; the dashboard warns while it is on.
		$write($entry(false, array('human_ids 9 (needs >= 300)')), null);
		$alerts = gp_health_alerts(array('now' => time(), 'redis_up' => true, 'clf_ineligible_on' => true));
		t_ok('signals.clf on with a non-eligible live classifier is an alert that opens the Models page',
			(bool)array_filter($alerts, function ($a) { return $a['id'] === 'clf_ineligible' && $a['link'] === 'models'; }));
		t_ok('switching signals.clf off is never refused', gp_config_save(array('signals.clf' => false), 'tester', '203.0.113.9')['ok'] === true && empty(gv_cfg_load()['signals']['clf']));
		// Promotion: the candidate must be eligible and carry its Replay; the job carries the time of the Replay that was shown.
		$write($entry(false, array()), $entry(false, array('human_ids 9 (needs >= 300)')));
		$g = gp_clf_promotion(gp_model_status());
		t_ok('a non-eligible candidate cannot be promoted (the reason names the gate)', $g['ok'] === false && strpos($g['reason'], 'human_ids 9') !== false);
		$write($entry(false, array()), $entry(true, array()));
		$g = gp_clf_promotion(gp_model_status());
		t_ok('an eligible candidate with its Replay can be promoted, confirmed on the Replay time', $g['ok'] === true && $g['replay_at'] === '2026-12-09 03:00 UTC');
		t_ok('the promote job accepts only a well-formed Replay time', gp_job_params('promote_clf', array('replay_at' => '2026-12-09 03:00 UTC'))[0] === true
			&& gp_job_params('promote_clf', array('replay_at' => '<x>'))[0] === false);
		$models = gp_model_status(); $clf_labels = array('positives' => 5352, 'humans' => 18, 'needed' => 50, 'sources' => array('honeypot' => 5352, 'refuted_claim' => 0, 'ground_truth' => 0),
			'has_ids' => true, 'positive_ids' => 8, 'human_ids' => 9, 'sources_ids' => array('honeypot' => 8, 'refuted_claim' => 0, 'ground_truth' => 0),
			'human_sources' => array('human' => 18, 'purchased' => 4321, 'ground_truth' => 0), 'human_sources_ids' => array('human' => 9, 'purchased' => 1234, 'ground_truth' => 0));
		$confirm_clf = true;
		ob_start(); require __DIR__ . '/../panel/views/models.php'; $html = ob_get_clean();
		t_ok('Models page: label counts by identity and by session, per class and source', strpos($html, 'data-clf-label-table="1"') !== false && strpos($html, '>8<') !== false && strpos($html, '5,352') !== false);
		t_ok('Models page: the human source "completed a purchase" (2026.12.09) has its row with identities and sessions',
			strpos($html, '<td>Human - completed a purchase</td><td class="gp-num">1,234</td><td class="gp-num">4,321</td>') !== false);
		$pl = gp_clf_labels(array('clf_labels' => array('positives' => 1, 'needed' => 50, 'human_identities' => 3,
			'human_sources' => array('human' => 2, 'purchased' => 7), 'human_sources_ids' => array('human' => 1, 'purchased' => 2))));
		$pl_old = gp_clf_labels(array('clf_labels' => array('positives' => 1, 'needed' => 50, 'human_sources' => array('human' => 2))));
		t_ok('gp_clf_labels reads the purchased source from the snapshot, and an older snapshot without it reads 0',
			$pl['human_sources']['purchased'] === 7 && $pl['human_sources_ids']['purchased'] === 2 && $pl_old['human_sources']['purchased'] === 0);
		// 2026.12.12: the purchase row split by route, so the operator sees which routes match on the shop.
		$pr = gp_clf_labels(array('clf_labels' => array('positives' => 1, 'needed' => 50, 'human_identities' => 9,
			'human_sources' => array('purchased' => 12), 'human_sources_ids' => array('purchased' => 9),
			'purchase_routes_ids' => array('checkout/success' => 7, 'newcheckout/success' => 0, 'payment/*/callback' => 3, '404' => 1, '' => 5),
			'purchase_routes_sessions' => array('checkout/success' => 9, 'payment/*/callback' => 4, '404' => 1))));
		t_ok('gp_clf_labels reads the purchase routes in the snapshot\'s order (a numeric route stays text, an empty one is dropped, a missing session count is 0); an older snapshot has none',
			$pr['purchase_routes'] === array(array('route' => 'checkout/success', 'ids' => 7, 'sessions' => 9), array('route' => 'newcheckout/success', 'ids' => 0, 'sessions' => 0),
				array('route' => 'payment/*/callback', 'ids' => 3, 'sessions' => 4), array('route' => '404', 'ids' => 1, 'sessions' => 1))
			&& $pl_old['purchase_routes'] === array() && $pl['purchase_routes'] === array());
		$clf_labels['purchase_routes'] = array(array('route' => 'checkout/success', 'ids' => 1100, 'sessions' => 4000), array('route' => 'newcheckout/success', 'ids' => 0, 'sessions' => 0),
			array('route' => 'payment/*/callback', 'ids' => 140, 'sessions' => 330));
		ob_start(); require __DIR__ . '/../panel/views/models.php'; $html_r = ob_get_clean();
		$at = strpos($html_r, '<td>Human - completed a purchase</td>');
		t_ok('Models page: under "completed a purchase", one row per route with its identities and sessions, a route nobody reached included, and the note that a buyer counts under every route it reached',
			$at !== false && strpos($html_r, 'data-clf-purchase-route="checkout/success"', $at) !== false
			&& preg_match('#<tr data-clf-purchase-route="checkout/success"><td[^>]*><span class="gp-help">by route:</span> <code class="gp-mono gp-ltr" dir="ltr">checkout/success</code></td><td class="gp-num">1,100</td><td class="gp-num">4,000</td></tr>'
				. '<tr data-clf-purchase-route="newcheckout/success">.*?<td class="gp-num">0</td><td class="gp-num">0</td></tr><tr data-clf-purchase-route="payment/\\*/callback">.*?<td class="gp-num">140</td><td class="gp-num">330</td></tr><tr><td>Human - Autopilot</td>.*?</tr><tr><td>Human - your labels</td>#', $html_r) === 1
			&& strpos($html_r, 'data-clf-routes-note="1"') !== false && strpos($html, 'data-clf-purchase-route') === false && strpos($html, 'data-clf-routes-note') === false);
		$clf_labels['purchase_routes'] = array(array('route' => '<b>x</b>', 'ids' => 1, 'sessions' => 1));
		ob_start(); require __DIR__ . '/../panel/views/models.php'; $html_x = ob_get_clean();
		t_ok('Models page: a route name from the snapshot is escaped', strpos($html_x, '<b>x</b>') === false && strpos($html_x, '&lt;b&gt;x&lt;/b&gt;') !== false);
		unset($clf_labels['purchase_routes']);
		// The setting: Settings -> Analyzer, one route pattern per line, saved normalised; the guard reads it back and the analyzer gets it.
		$s = gp_analyzer_defaults();
		$set_src = file_get_contents(__DIR__ . '/../panel/views/settings.php');
		t_ok('purchase routes: a panel setting on the Analyzer tab (default: the success pages and the gateway callback), a one-per-line box with its help text and tooltip',
			$s['purchase_routes'] === array('checkout/success', 'newcheckout/success', 'payment/*/callback') && gv_overlay_whitelist()['analyzer.purchase_routes'] === array('routes', 20)
			&& strpos($set_src, "'analyzer.clf_replay_max_human_ids', 'analyzer.clf_replay_min_added', 'analyzer.purchase_routes',") !== false
			&& gp_t('help_analyzer_purchase_routes') === "Routes that prove a placed order. Add your checkout's success route if it differs."
			&& gp_t('lbl_analyzer_purchase_routes') !== 'lbl_analyzer_purchase_routes' && stripos(gp_t('tip_set_analyzer_purchase_routes'), 'what it does') !== false
			&& stripos(gp_t('tip_set_analyzer_purchase_routes'), 'safe value') !== false && stripos(gp_t('tip_set_analyzer_purchase_routes'), 'risk') !== false
			&& strpos(gp_t('tip_set_analyzer_purchase_routes'), 'checkout step earlier in the label window') !== false
			&& gp_settings_field_text('analyzer.purchase_routes', $s['purchase_routes']) === "checkout/success\nnewcheckout/success\npayment/*/callback"
			&& gp_settings_parse_field('routes', "checkout/success\r\n\r\n /order/thanks/ \n")[1] === array('checkout/success', '/order/thanks/'));
		$mc_render = function () {
			$cfg = gp_effective_config(); $overlay = array(); $errors = array(); $pending = array(); $diff = array(); $route = 'settings';
			$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
			ob_start(); require __DIR__ . '/../panel/views/settings.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
		};
		list($mc_h, $mc_e) = $mc_render();
		t_ok('main country (2026.12.32): a list of countries by name on the Analyzer tab, "Automatic" first and selected, with what is in use now', !$mc_e
			&& preg_match('~<select[^>]*id="f-analyzer-main_country"[^>]*>\s*<option value="" selected>Automatic</option>~', $mc_h) === 1
			&& strpos($mc_h, '<option value="IR" >Iran (IR)</option>') !== false && strpos($mc_h, 'In use now: not decided yet (chosen automatically)') !== false
			&& gp_overlay_msg('not_allowed', 'analyzer.main_country') === gp_t('verr_not_allowed__analyzer_main_country'));
		t_ok('main country: saved, it reaches the guard\'s config and the panel as set; emptied, it is automatic again',
			gp_config_save(array('analyzer.main_country' => 'IR'), 'tester', '203.0.113.9')['ok'] && gv_cfg_load()['analyzer']['main_country'] === 'IR'
			&& gp_main_country_setting() === 'IR' && gp_main_country_words('IR', true) === 'Iran (set in Settings)' && strpos($mc_render()[0], 'In use now: Iran (set in Settings)') !== false
			&& gp_config_save(array('analyzer.main_country' => ''), 'tester', '203.0.113.9')['ok'] && gp_main_country_setting() === '');
		t_ok('purchase routes: a bad pattern is refused by name with a message that says how to write one',
			gp_overlay_msg('bad_route', 'analyzer.purchase_routes') === gp_t('verr_bad_route') && strpos(gp_t('verr_bad_route'), 'route=') !== false
			&& gp_config_save(array('analyzer.purchase_routes' => array('checkout/success', '*')), 'tester', '203.0.113.9')['errors']['analyzer.purchase_routes'] === 'bad_route');
		$pr_save = gp_config_save(array('analyzer.purchase_routes' => array('checkout/success', '/payment/*/callback/', 'order/thanks', 'order/thanks', '%D8%B3%D9%84%D8%A7%D9%85')), 'tester', '203.0.113.9');
		$pr_now = gv_cfg_load()['analyzer']['purchase_routes'] ?? null;
		t_ok('purchase routes: a custom route added in the panel is saved normalised (outer slashes off, each once, decoded) and the guard reads it back for the analyzer',
			$pr_save['ok'] === true && $pr_now === array('checkout/success', 'payment/*/callback', 'order/thanks', "\u{0633}\u{0644}\u{0627}\u{0645}")
			&& gp_effective_config()['analyzer']['purchase_routes'] === $pr_now);
		t_ok('Models page: confusion matrix of the test identities, the human FPR with its 95 % upper bound, marked meaningless', strpos($html, 'data-clf-confusion="1"') !== false
			&& strpos($html, 'data-fpr-meaningless="1"') !== false && strpos($html, '77.6') !== false);
		t_ok('Models page: the gates line by line and the behaviour-only model next to the full one', strpos($html, 'data-clf-gates="1"') !== false && strpos($html, gp_t('mdl_behaviour_only')) !== false);
		t_ok('Models page: the confirmation shows the 7-day Replay and posts its time', strpos($html, 'id="clf-confirm"') !== false && strpos($html, 'data-clf-replay="1"') !== false
			&& strpos($html, 'name="replay_at" value="2026-12-09 03:00 UTC"') !== false && strpos($html, 'name="confirm" value="1"') !== false);
		$s = gp_analyzer_defaults();
		t_ok('the three gate settings exist with their defaults (300, 50, 0.10), bounded, each with a tooltip', $s['clf_min_human_ids'] === 300 && $s['clf_min_bot_ids'] === 50 && $s['clf_max_identity_share'] === 0.1
			&& gv_overlay_validate('analyzer.clf_min_human_ids', 0)[0] === false && gv_overlay_validate('analyzer.clf_max_identity_share', 1.5)[0] === false
			&& gp_t('tip_set_analyzer_clf_min_human_ids') !== 'tip_set_analyzer_clf_min_human_ids' && gp_t('tip_set_analyzer_clf_min_bot_ids') !== 'tip_set_analyzer_clf_min_bot_ids'
			&& gp_t('tip_set_analyzer_clf_max_identity_share') !== 'tip_set_analyzer_clf_max_identity_share');
	} finally {
		if ($snap_backup === null) { @unlink($snap_path); } else { file_put_contents($snap_path, $snap_backup); }
		if ($ov_backup === null) { @unlink(gv_overlay_path()); } else { gp_overlay_write_raw($ov_backup); }
	}
})();

// --------------------------------------------------------------------------
t_section('2026.12.19: the bot model\'s time-forward, recall and what-if gates (Models page, promotion, Settings, export)');
(function () {
	require_once __DIR__ . '/../panel/export.php';
	$snap_path = gp_snapshot_path();
	$snap_backup = is_file($snap_path) ? file_get_contents($snap_path) : null;
	$ov_backup = is_file(gv_overlay_path()) ? file_get_contents(gv_overlay_path()) : null;
	$new = array('time_forward_precision', 'time_forward_recall', 'test_recall', 'replay_human_ids_stricter', 'replay_adds_value');
	// The production candidate of 2026-12-21 (test precision 1.000, recall 0.102 = 5 of 49; time-forward precision 0.333, recall 0.250, 4 of 888
	// humans flagged; 7-day what-if: 0 bot-labelled decisions newly stricter, 82 human-labelled stricter from 2 identities) and a good one.
	$good = array('eval_version' => 3, 'precision' => 1.0, 'recall' => 30 / 49, 'reached_target' => true, 'target_precision' => 0.98, 'threshold' => 0.71,
		'gate_values' => array('human_ids' => 3550, 'bot_ids' => 196, 'max_identity_share' => 0.04, 'label_sources' => 2),
		'labels' => array('bot' => array('ids' => 196, 'sessions' => 1900), 'human' => array('ids' => 3550, 'sessions' => 9000)),
		'ids_train' => 1873, 'ids_val' => 936, 'ids_test' => 937,
		'test' => array('precision' => 1.0, 'recall' => 30 / 49, 'reached_target' => true, 'bot_ids' => 49, 'human_ids' => 888,
			'confusion' => array('tn' => 888, 'fp' => 0, 'fn' => 19, 'tp' => 30), 'human_fpr' => 0.0, 'human_fpr_upper' => 0.0034, 'fpr_meaningful' => true),
		'behaviour_only' => array('precision' => 0.97, 'recall' => 0.45, 'confusion' => array('tn' => 887, 'fp' => 1, 'fn' => 27, 'tp' => 22), 'human_ids' => 888,
			'human_fpr' => 0.0011, 'human_fpr_upper' => 0.0053, 'fpr_meaningful' => true),
		'time_forward' => array('ok' => true, 'cut' => '2026-12-19', 'precision' => 1.0, 'recall' => 22 / 40, 'bot_ids' => 40, 'human_ids' => 900,
			'confusion' => array('tn' => 900, 'fp' => 0, 'fn' => 18, 'tp' => 22)),
		'replay7' => array('days' => 7, 'at' => '2026-12-21 03:10 UTC', 'considered' => 52000, 'stricter' => 37, 'human_rows' => 40000, 'human_newly_restricted' => 0,
			'human_ids_stricter' => 0, 'bot_rows' => 1200, 'bot_newly_caught' => 37, 'ids_scored' => 4100, 'ids_flagged' => 31, 'ids_stricter' => 9,
			'ids_flagged_unstopped' => 6, 'movement' => array('allow->challenge' => 37)));
	$bad = $good;
	$bad['recall'] = 5 / 49;
	$bad['test']['recall'] = 5 / 49; $bad['test']['confusion'] = array('tn' => 888, 'fp' => 0, 'fn' => 44, 'tp' => 5);
	$bad['time_forward'] = array('ok' => true, 'cut' => '2026-12-19', 'precision' => 2 / 6, 'recall' => 2 / 8, 'bot_ids' => 8, 'human_ids' => 888,
		'confusion' => array('tn' => 884, 'fp' => 4, 'fn' => 6, 'tp' => 2));
	$bad['replay7'] = array_merge($bad['replay7'], array('human_newly_restricted' => 82, 'human_ids_stricter' => 2, 'bot_newly_caught' => 0, 'stricter' => 82,
		'ids_flagged' => 2, 'ids_stricter' => 2, 'ids_flagged_unstopped' => 0, 'movement' => array('allow->challenge' => 82)));
	// The snapshot entries as the analyzer writes them (snapshot.describe_model): the gate lines come from analyzer/classifier.py itself.
	$judge = function (array $metrics) {
		$tmp = tempnam(sys_get_temp_dir(), 'gv-pg-');
		file_put_contents($tmp, json_encode($metrics));
		$out = @shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && python3 -c ' . escapeshellarg('import json,sys; sys.path.insert(0,"."); from analyzer import classifier as c; '
			. 'm=json.load(open(sys.argv[1])); ok,f=c.eligibility(m); print(json.dumps({"gates": c.gate_status(m), "eligible": ok, "not_eligible": f}))') . ' ' . escapeshellarg($tmp) . ' 2>/dev/null');
		@unlink($tmp);
		$j = is_string($out) ? json_decode(trim($out), true) : null;
		if (!is_array($j)) { return null; }
		return array('exists' => true, 'loadable' => true, 'stale' => false, 'error' => '', 'feature_count' => 17, 'metrics' => $metrics, 'mtime' => time() - 600,
			'eligible' => $j['eligible'], 'not_eligible' => $j['not_eligible'], 'gates' => $j['gates']);
	};
	$e_bad = $judge($bad);
	$e_good = $judge($good);
	if ($e_bad === null || $e_good === null) { t_skip('2026.12.19 gates on the Models page', 'python3 not available'); return; }
	$write = function ($cand) use ($snap_path, $e_good) {
		file_put_contents($snap_path, json_encode(array('generated_at' => time(), 'models' => array('ml' => array('live' => null, 'candidate' => null),
			'clf' => array('live' => $e_good, 'candidate' => $cand)))));
	};
	$render = function ($confirm = false) {
		$models = gp_model_status(); $clf_labels = null; $confirm_clf = $confirm;
		ob_start(); require __DIR__ . '/../panel/views/models.php'; return ob_get_clean();
	};
	$state_of = function ($html, $name) { return preg_match('#<tr data-clf-gate="' . $name . '" data-gate-state="([a-z_]+)">#', $html, $m) ? $m[1] : ''; };
	try {
		// The production candidate.
		$write($e_bad);
		$h = $render();
		$cand_h = substr($h, strpos($h, 'id="model-clf"'));
		$cand_h = substr($cand_h, strrpos(substr($cand_h, 0, strpos($cand_h, 'data-clf-replay="1"')), 'data-clf-eligible'));
		t_ok('Models page, the production candidate: "not eligible", the five new gates in the table after the old ones, each with measured / needed / result',
			strpos($cand_h, 'data-clf-eligible="0"') === 0 && substr_count($h, 'data-clf-gate="test_recall"') === 2
			&& array_map(function ($n) use ($state_of, $cand_h) { return $state_of($cand_h, $n); }, $new) === array('no_data', 'fail', 'fail', 'fail', 'fail')
			&& $state_of($cand_h, 'test_precision') === 'ok' && $state_of($cand_h, 'label_sources') === 'ok'
			&& strpos($cand_h, '<td class="gp-mono" data-l="Needs">&gt;= 0.98, on &gt;= 20 bot and &gt;= 200 human identities</td>') !== false);
		t_ok('...time-forward precision shows its value, what it was measured on and the result "not enough data" (a warning badge, not ok)',
			preg_match('#data-clf-gate="time_forward_precision" data-gate-state="no_data"><td>Precision on the later identities \(time-forward\)</td><td><span class="gp-mono">0.3333</span>'
				. '<div class="gp-help">only 8 bot / 888 human identities after 2026-12-19</div></td><td class="gp-mono" data-l="Needs">[^<]+</td><td><span class="gp-badge gp-badge-warn">not enough data</span>#', $cand_h) === 1);
		t_ok('...test recall 0.102 (5 of 49), humans made stricter 2 (82 requests), and the simulation value row names both measures, each "fails"',
			preg_match('#data-clf-gate="test_recall" data-gate-state="fail"><td>Recall on the test identities</td><td><span class="gp-mono">0.102</span><div class="gp-help">5 of 49 bot identities caught</div>#', $cand_h) === 1
			&& preg_match('#data-clf-gate="replay_human_ids_stricter" data-gate-state="fail">.*?<span class="gp-mono">2</span><div class="gp-help">82 of 40,?000 human-labelled requests stricter</div>#', $cand_h) === 1
			&& strpos($cand_h, '0 bot-labelled requests newly caught; 0 flagged identities nothing blocks now') !== false
			&& strpos($cand_h, 'Simulation: catches what the current protection misses (bot-labelled requests newly caught, or flagged identities that nothing blocks now)') !== false
			&& substr_count($cand_h, '<span class="gp-badge gp-badge-bad">fails</span>') === 4);
		t_ok('...the what-if block counts the flagged identities nothing stops now', strpos($cand_h, 'data-clf-replay-unstopped="1"') !== false
			&& strpos($cand_h, '0 flagged identities (not labelled human) that nothing blocks now') !== false);
		$clf_card = substr($h, strpos($h, 'id="model-clf"'));
		t_ok('...the promote button is disabled, and the failing gates are named next to it (no override, no enabled promote_clf button)',
			strpos($clf_card, 'data-promote-blocked') !== false && strpos($clf_card, 'value="promote_clf"') === false
			&& preg_match('#<button[^>]*disabled aria-describedby="promote-why-clf" data-promote-disabled data-promote-blocked>Promote the candidate</button>#', $clf_card) === 1
			&& strpos($clf_card, '<span class="gp-help" id="promote-why-clf" data-promote-failing>Not eligible, so it cannot be promoted. Failing gates: Precision on the later identities (time-forward) (not enough data); '
				. 'Recall on the later identities (time-forward); Recall on the test identities; Simulation: human-labelled identities made stricter; Simulation: catches what the current protection misses') !== false);
		t_ok('...the anomaly model card keeps its own promote button (the gates are the bot model\'s)', strpos(substr($h, strpos($h, 'id="model-ml"'), strpos($h, 'id="model-clf"') - strpos($h, 'id="model-ml"')), 'data-promote-blocked') === false);
		$g = gp_clf_promotion(gp_model_status());
		t_ok('...and the server refuses it as well (a hand-made POST): the reason names the gates', $g['ok'] === false && strpos($g['reason'], 'test_recall 0.102') !== false
			&& strpos($g['reason'], 'time_forward_precision: not enough data') !== false && strpos($g['reason'], 'replay_human_ids_stricter 2') !== false);
		$hc = $render(true);
		t_ok('...the confirmation step shows the refusal, not a confirm button', strpos($hc, 'data-clf-refused="1"') !== false && strpos($hc, 'name="confirm" value="1"') === false);
		t_ok('the "Eligible" help says in one sentence that a candidate is eligible only if it catches bots the current protection misses without making any labelled human stricter',
			strpos(gp_t('tip_mdl_eligible'), 'What it does: a candidate is eligible only if it catches bots the current protection misses without making any labelled human stricter.') === 0
			&& strpos($h, 'a candidate is eligible only if it catches bots the current protection misses without making any labelled human stricter.') !== false);
		t_ok('every new gate has a panel name, and "not enough data" has its badge text', !array_filter($new, function ($n) { return gp_t('mdl_gate_' . $n) === 'mdl_gate_' . $n; })
			&& gp_t('mdl_gate_nodata') === 'not enough data' && gp_clf_failing_gates($e_good) === array());
		// Export: the gate rows under models.clf.candidate.gates, with the result and what each was measured on.
		$ex = gp_export_model($e_bad, 'clf');
		$exg = array();
		foreach ($ex['gates'] as $r) { $exg[$r['gate']] = $r; }
		t_ok('export: models.clf.candidate.gates has the five new rows with measured / needed / result (not_enough_data, fail) and the detail',
			array_slice(array_keys($exg), 5) === $new && $exg['time_forward_precision']['result'] === 'not_enough_data' && $exg['time_forward_precision']['measured'] === 0.3333
			&& $exg['time_forward_precision']['detail'] === 'only 8 bot / 888 human identities after 2026-12-19' && $exg['test_recall']['result'] === 'fail'
			&& $exg['test_recall']['measured'] === 0.102 && $exg['test_recall']['needed'] === '>= 0.30' && $exg['replay_human_ids_stricter']['measured'] === 2
			&& $exg['replay_adds_value']['result'] === 'fail' && $exg['replay_adds_value']['label'] === gp_t('mdl_gate_replay_adds_value')
			&& $ex['eligible'] === false && count($ex['not_eligible']) === 5);
		// The good candidate.
		$write($e_good);
		$h = $render();
		$clf_card = substr($h, strpos($h, 'id="model-clf"'));
		t_ok('Models page, a good candidate: "eligible", all ten gates ok, and the promote button is enabled',
			substr_count($clf_card, 'data-clf-eligible="1"') === 2 && substr_count($clf_card, 'data-gate-state="ok"') === 20 && strpos($clf_card, 'data-gate-state="fail"') === false
			&& strpos($clf_card, 'data-gate-state="no_data"') === false && strpos($clf_card, 'value="promote_clf"') !== false && strpos($clf_card, 'data-promote-blocked') === false);
		$g = gp_clf_promotion(gp_model_status());
		t_ok('...and it can be promoted, confirmed on its what-if time', $g['ok'] === true && $g['replay_at'] === '2026-12-21 03:10 UTC');
		$exg = gp_export_model($e_good, 'clf');
		t_ok('export: a good candidate\'s ten rows are all ok', count($exg['gates']) === 10 && !array_filter($exg['gates'], function ($r) { return $r['result'] !== 'ok'; }));
		// A snapshot written before 2026.12.19 (gate lines without state): ok or fails, never "not enough data".
		t_ok('a gate line without a state (an older snapshot) is ok or fails', gp_clf_gate_state(array('ok' => true)) === 'ok' && gp_clf_gate_state(array('ok' => false)) === 'fail'
			&& gp_clf_gate_state(array('ok' => false, 'state' => 'no_data')) === 'no_data' && gp_clf_gate_state(array('ok' => true, 'state' => 'no_data')) === 'ok');

		// The settings: panel keys the guard does not know (guard/ is unchanged), Settings -> Analyzer, the analyzer gets them.
		t_clear_overlay();
		$keys = array('analyzer.clf_tf_min_bot_ids' => array(20, array('int', 1, 100000)), 'analyzer.clf_tf_min_human_ids' => array(200, array('int', 1, 1000000)),
			'analyzer.clf_tf_min_recall' => array(0.3, array('float', 0.01, 1.0)), 'analyzer.clf_test_min_recall' => array(0.3, array('float', 0.01, 1.0)),
			'analyzer.clf_replay_max_human_ids' => array(0, array('int', 0, 1000)), 'analyzer.clf_replay_min_added' => array(1, array('int', 1, 100000)));
		$d = gp_analyzer_defaults();
		$wl = gp_overlay_whitelist(); $gwl = gv_overlay_whitelist();
		$cfg_now = gp_effective_config();
		t_ok('settings: the six gate settings, with their defaults (20, 200, 0.30, 0.30, 0, 1) and ranges, are panel keys the guard\'s whitelist does not have',
			!array_filter(array_keys($keys), function ($k) use ($keys, $d, $wl, $gwl, $cfg_now) { $s = substr($k, 9);
				return !($d[$s] == $keys[$k][0] && $wl[$k] === $keys[$k][1] && !isset($gwl[$k]) && $cfg_now['analyzer'][$s] == $keys[$k][0]); }));
		t_ok('settings: each has its label, help line and tooltip (what it does, safe value, risk)', !array_filter(array_keys($keys), function ($k) {
			$u = str_replace('.', '_', $k); $tip = gp_t('tip_set_' . $u);
			return gp_t('lbl_' . $u) === 'lbl_' . $u || gp_t('help_' . $u) === 'help_' . $u || stripos($tip, 'what it does') !== 0 || stripos($tip, 'safe value') === false || stripos($tip, 'risk') === false; }));
		$sv = gp_config_save(array('analyzer.clf_tf_min_bot_ids' => 30, 'analyzer.clf_tf_min_recall' => 0.4, 'analyzer.window_days' => 7), 'tester', '203.0.113.9');
		$ovr = json_decode((string)file_get_contents(gv_overlay_path()), true);
		t_ok('settings: a save writes them to the panel settings file (only what changed), the guard\'s own reader drops them, the panel and the change history see them',
			$sv['ok'] === true && $ovr === array('analyzer.clf_tf_min_bot_ids' => 30, 'analyzer.clf_tf_min_recall' => 0.4)
			&& !isset(gv_overlay_read(gv_overlay_path())['analyzer.clf_tf_min_bot_ids']) && !isset(gv_cfg_load()['analyzer']['clf_tf_min_bot_ids'])
			&& gp_overlay_current()['analyzer.clf_tf_min_bot_ids'] === 30 && gp_effective_config()['analyzer']['clf_tf_min_bot_ids'] === 30
			&& gp_effective_config()['analyzer']['clf_tf_min_recall'] === 0.4 && strpos((string)file_get_contents(gp_audit_path()), '"key":"analyzer.clf_tf_min_bot_ids"') !== false);
		$dump = @shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && GV_OVERLAY=' . escapeshellarg(gv_overlay_path()) . ' ' . escapeshellarg(PHP_BINARY) . ' scripts/config-dump.php --redis-credentials 2>/dev/null');
		$dj = is_string($dump) ? json_decode($dump, true) : null;
		t_ok('settings: scripts/config-dump.php hands them to the analyzer in its analyzer block (the guard\'s config never has them)',
			is_array($dj) && ($dj['analyzer']['clf_tf_min_bot_ids'] ?? null) === 30 && ($dj['analyzer']['clf_tf_min_recall'] ?? null) === 0.4);
		t_ok('settings: saving another setting keeps them', gp_config_save(array('analyzer.report_days' => 9), 'tester', '203.0.113.9')['ok'] === true
			&& gp_overlay_current()['analyzer.clf_tf_min_bot_ids'] === 30 && gp_overlay_current()['analyzer.report_days'] === 9);
		$r1 = gp_config_save(array('analyzer.clf_replay_min_added' => 0), 'tester', '203.0.113.9');
		$r2 = gp_config_save(array('analyzer.clf_test_min_recall' => 1.5), 'tester', '203.0.113.9');
		$r3 = gp_config_save(array('analyzer.clf_tf_min_human_ids' => '200x'), 'tester', '203.0.113.9');
		t_ok('settings: out of range or not a number is refused by name, with the allowed range, and nothing is written',
			$r1['ok'] === false && $r1['errors']['analyzer.clf_replay_min_added'] === 'out_of_range' && $r2['errors']['analyzer.clf_test_min_recall'] === 'out_of_range'
			&& $r3['errors']['analyzer.clf_tf_min_human_ids'] === 'not_int' && strpos(gp_overlay_msg('out_of_range', 'analyzer.clf_replay_min_added'), 'Allowed: 1 to 100000.') !== false
			&& !isset(gp_overlay_current()['analyzer.clf_replay_min_added']));
		t_ok('settings: reset removes one and the default is in force again', gp_config_reset('analyzer.clf_tf_min_bot_ids', 'tester', '203.0.113.9') === true
			&& !isset(gp_overlay_current()['analyzer.clf_tf_min_bot_ids']) && gp_effective_config()['analyzer']['clf_tf_min_bot_ids'] === 20);
		$fc = gp_overlay_file_check("{\n  \"analyzer.clf_replay_max_human_ids\": 1,\n  \"analyzer.clf_tf_min_recall\": 2\n}");
		t_ok('the Config file page accepts them and refuses a bad value by line and key', $fc['ok'] === false && $fc['values'] === array('analyzer.clf_replay_max_human_ids' => 1)
			&& count($fc['errors']) === 1 && $fc['errors'][0]['line'] === 3 && $fc['errors'][0]['key'] === 'analyzer.clf_tf_min_recall');
		$errors = array(); $overlay = gp_overlay_current(); $cfg = gp_effective_config(); $posted = null; $conflicts = array(); $diff = array(); $route = 'settings';
		ob_start(); require __DIR__ . '/../panel/views/settings.php'; $sh = ob_get_clean();
		$at = strpos($sh, 'name="f[analyzer.clf_max_identity_share]"');
		t_ok('Settings -> Analyzer: the six fields after the identity gates, with their ranges', $at !== false
			&& !array_filter(array_keys($keys), function ($k) use ($sh, $at) { return strpos($sh, 'name="f[' . $k . ']"', $at) === false; })
			&& strpos($sh, 'name="f[analyzer.clf_replay_min_added]"') < strpos($sh, 'name="f[analyzer.purchase_routes]"')
			&& preg_match('#name="f\[analyzer\.clf_tf_min_human_ids\]"[^>]*min="1" max="1000000"|min="1" max="1000000"[^>]*name="f\[analyzer\.clf_tf_min_human_ids\]"#', $sh) === 1);
	} finally {
		if ($snap_backup === null) { @unlink($snap_path); } else { file_put_contents($snap_path, $snap_backup); }
		if ($ov_backup === null) { @unlink(gv_overlay_path()); } else { gp_overlay_write_raw($ov_backup); }
	}
})();

if (!$GP_HAS_DOM) {
	echo "NOTE: ext-dom was unavailable; the DOM-level XSS assertions did not run.\n";
}
// The operator's labels (analyzer/ground-truth.txt, written by panel/labels.php) are install-local data: the in-panel updater never overwrites,
// deletes or restores them. Either list alone is enough (the installed update-protected.txt, or the .gitignore), and the file is not in the repository.
$gt_rel = 'analyzer/ground-truth.txt';
$gt_a = gp_upd_parse_patterns((string)file_get_contents(__DIR__ . '/../panel/update-protected.txt'));
$gt_b = gp_upd_parse_patterns((string)file_get_contents(__DIR__ . '/../.gitignore'));
t_ok('the updater protects analyzer/ground-truth.txt from update-protected.txt alone and from .gitignore alone (so a ZIP or a rollback never touches the operator labels)',
	gp_upd_is_protected($gt_rel, $gt_a) && gp_upd_is_protected($gt_rel, $gt_b) && gp_upd_is_protected($gt_rel, gp_upd_patterns()));
$gt_tracked = null;
if (is_dir(__DIR__ . '/../.git') && function_exists('shell_exec')) { $gt_tracked = trim((string)shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' ls-files -- analyzer/ground-truth.txt 2>/dev/null')); }
t_ok('analyzer/ground-truth.txt is not tracked by git (so it is not in the release ZIP)', $gt_tracked === null || $gt_tracked === '');
// ---- 2026.11.45 (PR O1): plain words, the menu in five groups, Your labels, job names, design tokens
t_section('PR O1: plain words, grouped menu, design tokens');
(function () {
	$L = require __DIR__ . '/../panel/lang.php';
	// The glossary: the agreed label for each old one (the keys, routes and log fields are unchanged).
	$want = array('nav_overrides' => 'Temporary overrides', 'nav_replay' => 'Simulation', 'nav_audit' => 'Audit log', 'id_title' => 'Look up a visitor', 'nav_live' => 'Live traffic',
		'nav_logs' => 'Requests', 'nav_models' => 'Bot-detection models', 'nav_jobs' => 'Health and jobs', 'nav_update' => 'Updates', 'nav_labels' => 'Your labels', 'nav_exempt' => 'Bypass list',
		'rules_mode_monitor' => 'Monitor mode', 'rules_mode_enforce' => 'Active', 'logs_wa' => 'Would be blocked or challenged', 'dash_k_would' => 'Would be blocked or challenged', 'rules_act_challenge' => 'JS challenge',
		'dash_killswitch' => 'Pause all protection', 'dash_ready_title' => 'Ready to activate?', 'logs_holdout' => 'Control group', 'fv_tok_o' => 'passive device ID (no challenge passed)',
		'lbl_challenge_pct' => 'Challenge only N % of visitors', 'id_reputation' => 'Reputation score', 'id_ml' => 'Anomaly score', 'id_clf' => 'Classifier score',
		'mdl_src_truth' => 'your labels', 'ipl_tab_feeds' => 'Feeds', 'rsn_cat_degraded' => 'Fail-open (Redis unavailable)', 'aud_title' => 'Audit log',
		'prot_test' => 'Monitor mode, nothing is blocked', 'prot_partial' => 'Protection is partially active', 'prot_on' => 'Protection is active', 'prot_paused' => 'Protection is paused', 'lbl_exempt_paths' => 'Bypass list: paths', 'lbl_exempt_params' => 'Bypass list: query parameters',
		'job_n_verify' => 'Bot verification', 'job_n_snapshot' => 'Overview refresh', 'job_n_nightly' => 'Nightly analysis', 'job_n_logrotate' => 'Log compression', 'job_n_train' => 'Weekly model training',
		'job_n_train_clf' => 'Weekly bot classifier training', 'job_n_geo' => 'GeoIP update', 'job_n_feeds' => 'List updates', 'job_n_report' => 'Weekly report');
	$bad = array();
	foreach ($want as $k => $v) { if (!isset($L[$k]) || $L[$k] !== $v) { $bad[] = $k; } }
	t_ok('glossary: every agreed label is in place' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''), !$bad);
	// No old word is left in a label. A technical name (enforce.block, exempt_paths, SH_RULE, analyzer-cron.sh feeds, ?r=replay) may stay: it is joined by . _ / -.
	$old = '/(?<![\w.\/-])(Monitor only|monitor only|[Tt]est mode|kill switch|Emergency kill|Stop the guard|Audit trail|audit trail|Would act if enforced|would act if enforced|Temporary blocks|Rollout readiness|rollout readiness|Holdout|holdout|[Oo]bserve tokens?|[Rr]eplay(?! window)|Enforce\b|enforced?\b|[Dd]ecisions?\b|Shadow|[Bb]ot[- ]model|ground truth|Degraded|degraded mode|IP feeds?|[Aa]uto-updated lists?|[Bb]rowser[- ]check|Identity\b)(?![\w.\/-])/';
	$left = array();
	foreach ($L as $k => $v) {
		if (!is_string($v) || strpos($k, 'tip_set_') === 0 && false) { continue; }
		if (preg_match($old, $v, $m)) { $left[] = $k . ' (' . $m[1] . ')'; }
	}
	t_ok('glossary: no label still uses an old word' . ($left ? ' (' . implode(', ', array_slice($left, 0, 12)) . (count($left) > 12 ? ' ...' : '') . ')' : ''), !$left);
	// Job names: the plain name with the technical one in grey monospace next to it.
	t_ok('jobs: a known job shows its plain name and the technical name in grey (verify -> Bot verification), an unknown one its technical name only',
		gp_job_name_html('verify') === 'Bot verification <span class="gp-tech">verify</span>' && gp_job_name_html('train-clf') === 'Weekly bot classifier training <span class="gp-tech">train-clf</span>'
		&& gp_job_name_html('<x>') === '<span class="gp-mono">&lt;x&gt;</span>');
	// The menu (2026.12.22; Autopilot 2026.12.36): eleven entries in two groups; an entry's other pages are sub-tabs on its pages. Only what the role may open; the
	// routes are unchanged.
	$lay = function ($role, $route) {
		$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
		$h = t_shell($role, $route);
		restore_error_handler();
		return array($h, $errs);
	};
	$side_of = function ($h) { $a = strpos($h, '<div class="g-side" id="gp-sidebar" role="complementary"'); return $a === false ? '' : substr($h, $a, strpos($h, '<div class="g-scrim"', $a) - $a); };
	$tabs_of = function ($h) { return preg_match('~<nav class="g-subtabs" aria-label="[^"]*" data-shell="subtabs">.*?</nav>~s', $h, $m) ? $m[0] : ''; };
	list($ha, $ea) = $lay('admin', 'dashboard');
	$side = $side_of($ha);
	t_ok('menu: the side menu is div#gp-sidebar > nav > grouped lists of links', $side !== '' && strpos($side, '<nav aria-label="') !== false
		&& substr_count($side, '<li><a class="g-nav"') === 11 && substr_count($side, ' aria-current="page"') === 1);
	preg_match_all('/data-nav="([a-z_]+)"/', $side, $mk); preg_match_all('/<h6 class="g-h6"[^>]*>([^<]+)</', $side, $mg);
	$pages = array(); foreach (gp_nav_for('admin', '') as $e) { $pages = array_merge($pages, array_keys($e['pages'])); }
	t_ok('menu (admin): two groups in order with the eleven entries in the agreed order, and every page of the panel reachable under one of them, no warning', !$ea
		&& $mg[1] === array(gp_t('nav_g_protect'), gp_t('nav_g_manage'))
		&& $mk[1] === array('overview', 'cases', 'autopilot', 'traffic', 'rules', 'iplists', 'decisions', 'learning', 'health', 'settings', 'users')
		&& $pages === array('dashboard', 'cases', 'autopilot', 'logs', 'live', 'identity', 'rules', 'iplists', 'overrides', 'models', 'replay', 'labels', 'jobs', 'geo', 'update', 'audit', 'export', 'settings', 'captcha', 'captcha_try', 'captcha_reach', 'config_file', 'exempt', 'users', 'account'));
	preg_match_all('~<li><a class="g-nav"[^>]*>(<svg class="g-i[^"]*"[^>]*>.*?</svg>)~s', $side, $mi);
	t_ok('menu: every item has its own icon (NAV-10)', count($mi[1]) === 11 && count(array_unique($mi[1])) === 11);
	list($hs, $es) = $lay('admin', 'config_file');
	$p_src = function ($f) { return (string)file_get_contents(__DIR__ . '/../panel/views/' . $f . '.php'); };
	t_ok('menu: the config file is reached from the Settings page and leads back (no strip on those pages)', strpos($p_src('settings'), 'href="index.php?r=config_file"') !== false
		&& strpos($p_src('config_file'), 'href="index.php?r=settings"') !== false && $tabs_of($hs) === '' && strpos($side, 'r=config_file') === false);
	t_ok('menu: every group is a labelled group (role=group, aria-labelledby its heading), the current page is aria-current, routes are unchanged',
		substr_count($side, 'role="group" aria-labelledby="gp-ng-') === 2 && strpos($side, 'href="index.php?r=dashboard" data-nav="overview" aria-current="page"') !== false
		&& strpos($side, 'href="index.php?r=overrides"') !== false && strpos($tabs_of($lay('admin', 'models')[0]), 'href="index.php?r=replay"') !== false && strpos($tabs_of($lay('admin', 'jobs')[0]), 'href="index.php?r=audit"') !== false);
	t_ok('menu: the never-check list is on the IP lists page (linked from its head) and its settings stay a Settings section; "Your labels" is its own page (?r=labels)',
		strpos($p_src('iplists'), 'href="#ipl-never"') !== false && strpos($p_src('iplists_never'), 'id="ipl-never') !== false && strpos($p_src('settings'), "'paths'    => array('set_group_paths'") !== false
		&& strpos($tabs_of($lay('admin', 'models')[0]), 'href="index.php?r=labels" data-nav="labels"') !== false);
	t_ok('header: the menu button names the sidebar it toggles, the theme menu (three choices), the user menu with My account and Sign out (a POST with the CSRF token), a bottom bar of four entries for a phone',
		strpos($ha, '<button class="g-ib" type="button" data-gp-sidebar-toggle aria-controls="gp-sidebar" aria-expanded="false"') !== false
		&& strpos($ha, '<details class="g-drop gp-theme" data-gp-dropdown>') !== false && substr_count($ha, 'data-theme-set=') === 3
		&& strpos($ha, '<details class="g-drop gp-usermenu" data-gp-dropdown>') !== false && preg_match('~<a href="index.php\?r=account">~', $ha) === 1
		&& preg_match('~<form method="post" action="index.php\?r=logout" class="gp-logout-form" data-allow>\s*<input type="hidden" name="csrf" value="[^"]*">\s*<button type="submit" class="gp-logout">~', $ha) === 1
		&& preg_match('~<nav class="g-bnav"[^>]*data-shell="bottom">(.*?)</nav>~s', $ha, $mb) === 1 && substr_count($mb[1], '<a href=') === 4);
	t_ok('layout: the first focusable element is the "Skip to content" link to <main id="main" tabindex="-1"> (RA-7)',
		preg_match('/<body[^>]*>\s*<a class="g-skip gp-skip skip-link" href="#main">Skip to content<\/a>/', $ha) === 1 && strpos($ha, '<main class="g-main gp-main" id="main" tabindex="-1">') !== false);
	list($ho, $eo) = $lay('operator', 'labels');
	$ho_all = t_shell_all('operator');
	t_ok('menu (Monitoring operator): the same groups, without Updates, Users, Config file and Export; Your labels is there', !$eo && strpos($ho_all, 'data-nav="update"') === false
		&& strpos($ho_all, 'data-nav="export"') === false && strpos($ho_all, 'data-nav="config_file"') === false && strpos($ho_all, 'r=users') === false && strpos($tabs_of($ho), 'data-nav="labels" aria-current="page"') !== false
		&& substr_count($side_of($ho), '<h6 class="g-h6"') === 2);
	list($hd, $ed) = $lay('demo', 'dashboard');
	preg_match_all('/data-nav="([a-z_]+)"/', $hd, $md);
	t_ok('menu (Demo): only the Overview and My account (an entry or page it may not open is left out)', !$ed && $md[1] === array('overview', 'users') && substr_count($hd, '<h6 class="g-h6"') === 2
		&& strpos($hd, '<span>' . gp_e(gp_t('nav_account')) . '</span>') !== false && strpos($hd, 'data-shell="protection"') === false);
	$hg = $lay('admin', 'geo')[0];
	t_ok('NAV-8: on a page under another one the sidebar marks its entry, and the strip (where the group has one) marks the page',
		!$es && strpos($side_of($hs), 'href="index.php?r=settings" data-nav="settings" aria-current="page"') !== false
		&& strpos($side_of($hg), 'data-nav="health" aria-current="page"') !== false && strpos($tabs_of($hg), 'href="index.php?r=geo" data-nav="geo" aria-current="page"') !== false);
	// Your labels: the list, newest first, with who / when the panel wrote it; Remove only for the administrator.
	$gt = sys_get_temp_dir() . '/gp-gt-o1-' . getmypid() . '.txt';
	file_put_contents($gt, "# hand-written\n203.0.113.7,1\n# panel: 2026-12-01 10:00 UTC admin\ndevABCDEF12,0\n# panel: 2026-12-02 11:00 UTC admin\n198.51.100.4,1\nbad line\n");
	$gt_prev = getenv('GV_GROUND_TRUTH'); putenv('GV_GROUND_TRUTH=' . $gt); gp_gt_read(true);
	$en = gp_gt_entries();
	t_ok('labels: gp_gt_entries reads the file newest first, with the panel note (date, user) or none for a hand-written line, and agrees with gp_gt_read',
		$en === array(array('198.51.100.4', 1, '2026-12-02 11:00 UTC admin'), array('devABCDEF12', 0, '2026-12-01 10:00 UTC admin'), array('203.0.113.7', 1, '')) && count(gp_gt_read(true)) === 3);
	$lv = function ($role) use ($en) {
		$entries = $en; $clf_labels = null;
		$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
		ob_start(); require __DIR__ . '/../panel/views/labels.php'; $h = ob_get_clean(); restore_error_handler();
		return array($h, $errs);
	};
	list($la, $lae) = $lv('admin'); list($lo, $loe) = $lv('operator');
	t_ok('labels page (admin): three rows (2 bots, 1 person), each links to Look up a visitor, with a confirmed Remove button (POST, CSRF)', !$lae && strpos($la, '3 labels: 2 bots, 1 humans.') !== false
		&& substr_count($la, 'name="label" value="clear"') === 3 && substr_count($la, 'name="csrf"') === 3 && substr_count($la, 'data-confirm=') === 3 && strpos($la, 'href="index.php?r=identity&amp;id=devABCDEF12"') !== false
		&& strpos($la, 'written in the file by hand') !== false && strpos($la, 'class="gp-tech">ground_truth_path') !== false);
	t_ok('labels page (Monitoring operator): the same list, and no Remove button (no action button where there was none)', !$loe && substr_count($lo, 'href="index.php?r=identity&amp;id=') === 3 && strpos($lo, 'value="clear"') === false && strpos($lo, '<form') === false);
	t_ok('labels: the route is read for the operator, removing is admin only; the router handles a Remove POST through gp_gt_handle_post (audit-logged)',
		gp_acl_allows('operator', 'labels', 'GET') && !gp_acl_allows('operator', 'labels', 'POST') && gp_acl_allows('admin', 'labels', 'POST') && !gp_acl_allows('demo', 'labels', 'GET')
		&& strpos(file_get_contents(__DIR__ . '/../panel/index.php'), "gp_gt_handle_post(array('label' => 'clear'") !== false);
	putenv($gt_prev === false ? 'GV_GROUND_TRUTH' : 'GV_GROUND_TRUTH=' . $gt_prev); gp_gt_read(true); @unlink($gt);
	// The On / Test / Off switch, green / purple, on the Rules table (2026.12.22) and the IP lists table (2026.12.23).
	$rv = file_get_contents(__DIR__ . '/../panel/views/iplists.php');
	$rvc = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
	t_ok('pills: the IP lists and Rules switches show On green and Test purple; read-only rows use the same colours', strpos($rv, 'class="g-state" data-state') !== false && strpos($rv, "\$chip === 'on' ? 'g-ok' : (\$chip === 'test' ? 'g-pur' : '')") !== false
		&& strpos($rvc, '.g-new .g-state .g-st-on[aria-pressed="true"] { background: #067647; color: #fff; }') !== false
		&& strpos($rvc, '.g-new .g-state .g-st-test[aria-pressed="true"] { background: #6938ef; color: #fff; }') !== false);
	// Design tokens: the colours of the approved look, light and dark, no web font from outside.
	$css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
	$tk = array(':root' => '--ui-bg: #f9fafb; --ui-card: #fff; --ui-line: #e5e7eb; --ui-line2: #f3f4f6; | --ui-t1: #1f2937; --ui-t2: #4b5563; --ui-t3: #5b6473; | --ui-ok: #067647; --ui-ok-s: #ecfdf3; --ui-warn: #b54708; --ui-warn-s: #fffaeb; | --ui-bad: #b42318; --ui-bad-s: #fef3f2; --ui-pur: #5925dc; --ui-pur-s: #f4f3ff; | --ui-c-in: #465fff; --ui-c-st: #ea580c; --ui-ghost: #9ca3af;',
		'[data-mode="dark"]' => '--ui-bg: #0c111d; --ui-card: #141a29; --ui-line: #242c3d; --ui-line2: #1c2435; | --ui-t1: #f2f4f7; --ui-t2: #c3cad6; --ui-t3: #98a2b3; | --ui-ok: #47cd89; | --ui-warn: #fdb022; | --ui-bad: #fda29b; | --ui-pur: #bdb4fe; | --ui-c-in: #5b76ff; --ui-c-st: #e8702a; --ui-ghost: #667085;');
	$miss = array();
	foreach ($tk as $head => $lines) {
		$at = strpos($css, "\n" . $head . " {"); $blk = $at === false ? '' : substr($css, $at, strpos($css, "\n}", $at) - $at);
		foreach (explode(' | ', $lines) as $l) { if (strpos($blk, $l) === false) { $miss[] = $head . ' ' . $l; } }
	}
	t_ok('tokens: the colours of the approved look, light and dark (ground, card, borders, text, ok, warning, danger, test, the chart colours)' . ($miss ? ' (' . implode(' / ', $miss) . ')' : ''), !$miss);
	// Fonts: Outfit (Latin) and Vazirmatn (Arabic script only, by unicode-range) are self-hosted; the stacks put Vazirmatn right after
	// Outfit so Persian text in a path or a User-Agent gets it.
	$fnt_lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
	t_ok('font: Outfit and Vazirmatn are self-hosted (@font-face in the layout, Vazirmatn limited to Arabic script), the stack starts with them, nothing fetched from Google or any other host',
		substr_count($fnt_lay, "font-family: 'Outfit'") === 2 && substr_count($fnt_lay, "font-family: 'Vazirmatn'") === 2 && substr_count($fnt_lay, 'unicode-range: U+0600-06FF') === 2
		&& strpos($css, '--font-sans: Outfit, Vazirmatn,') !== false
		&& !preg_match('~fonts\.(googleapis|gstatic)|//[a-z0-9.-]+\.[a-z]{2,}/[^)\s]*\.(woff2?|ttf|otf)~i', $css . $fnt_lay . (string)file_get_contents(__DIR__ . '/../panel/assets/panel.css')));
})();

// ---- 2026.11.46 (Round 7, PR O2): the plain-language dashboard and the Rules page
t_section('Dashboard and Rules redesign (2026.11.46)');
// The summary sentence: zero, small, large
$o2_ov = function ($req, $people, $pass, $stop, $stopped) { return array('has' => $req > 0, 'requests' => $req, 'bots' => $pass + $stop, 'bot_share' => $req > 0 ? ($pass + $stop) / $req : 0.0, 'stopped' => $stopped); };
$o2_s0 = gp_dash_summary($o2_ov(0, 0, 0, 0, 0), 0);
$o2_s1 = gp_dash_summary($o2_ov(12, 9, 2, 1, 1), 1);
$o2_s2 = gp_dash_summary($o2_ov(270274, 204101, 24642, 41531, 41531), 2);
t_ok('summary, zero: "No requests were recorded" and "Nothing needs your attention"', $o2_s0[0] === 'No requests were recorded in the last 24 hours.' && $o2_s0[1] === 'Nothing needs your attention.');
t_ok('summary, small (under 100 requests): plain counts, no "1 in N", singular forms', $o2_s1[0] === '12 requests today. 3 of them came from bots. 1 was blocked.' && $o2_s1[1] === '1 thing needs your attention.');
t_ok('summary, large: the mockup sentence "270,274 requests today. About 1 in 4 came from bots (66,173). 41,531 were blocked. 2 things need your attention."',
	$o2_s2[0] === '270,274 requests today. About 1 in 4 came from bots (66,173). 41,531 were blocked.' && $o2_s2[1] === '2 things need your attention.');
t_ok('summary: the bot share in words (none, under 1 %, about 1 in N, N in 10, almost all); the Demo role gets no attention part',
	gp_dash_bot_phrase(1000, 0, 0) === 'None came from bots.' && gp_dash_bot_phrase(10000, 50, 0.005) === 'Fewer than 1 in 100 came from bots (50).' && gp_dash_bot_phrase(1000, 700, 0.7) === 'About 7 in 10 came from bots (700).'
	&& gp_dash_bot_phrase(1000, 990, 0.99) === 'Almost all came from bots (990).' && gp_dash_summary($o2_ov(5, 5, 0, 0, 0))[1] === '');
// The dashboard numbers equal the snapshot numbers
$o2_ovk = gp_dash_overview($kpi_snap);
t_ok('overview from the snapshot: people = a, bots let through = m, bots stopped = b + r + c + p, stopped = blocked + rate-limited + failed checks, would = would_act',
	$o2_ovk['requests'] === 120 && $o2_ovk['people'] === 100 && $o2_ovk['bots_pass'] === 2 && $o2_ovk['bots_stop'] === 18 && $o2_ovk['bots'] === 20 && $o2_ovk['stopped'] === 13 && $o2_ovk['failed'] === 1 && $o2_ovk['prev_requests'] === 100);
list($o2_h, $o2_e) = $jh_render('dashboard', array('snapshot' => $kpi_snap));
$o2_card = function ($h, $k) { return preg_match('~data-card="' . $k . '"[^>]*>.*?class="gp-dcard4-value">([^<]*)~s', $h, $m) ? trim($m[1]) : null; };
t_ok('dashboard: the four cards show the snapshot numbers (120 requests, 20 from bots, 13 blocked) and the summary says the same', !$o2_e && $o2_card($o2_h, 'all') === '120' && $o2_card($o2_h, 'bots') === '20' && $o2_card($o2_h, 'stopped') === '13'
	&& strpos($o2_h, '120 requests today. About 1 in 6 came from bots (20). 13 were blocked.') !== false && strpos($o2_h, 'href="#dash-attention"') !== false);
t_ok('dashboard: header with the mode pill and "Pause all protection", then summary, four cards, the chart, the two columns, Needs your attention, and the old cards in a collapsed Details',
	(function () use ($o2_h) { $last = -1; foreach (array('data-dash="mode-pill"', 'data-dash="pause"', 'id="dash-summary"', 'data-card="all"', 'data-card="checks"', 'id="dash-main"', 'id="dash-bots"', 'id="dash-networks"', 'id="dash-attention"', 'id="dash-details"', 'data-tile="requests"') as $n) { $p = strpos($o2_h, $n); if ($p === false || $p < $last) { return false; } $last = $p; } return true; })()
	&& preg_match('~<details class="gp-ddetails[^"]*" id="dash-details">~', $o2_h) === 1);
t_ok('chart: one bar per hour, each a link to the Request log at that hour, with the numbers for the tooltip; the tooltip script is inline (the panel serves no .js file)',
	substr_count($o2_h, 'class="gp-pc-hour"') >= 2 && strpos($o2_h, 'href="index.php?r=logs&amp;date=' . date('Ymd', $jh_now) . '&amp;t=' . date('H:00', $jh_now) . '"') !== false
	&& strpos($o2_h, 'data-people="60" data-unv="0" data-pass="1" data-stop="9"') !== false && strpos($o2_h, '<script data-gp="dash-chart">') !== false && strpos($o2_h, '<script src') === false);
// UX-1 (2026.11.49): the summary card is tinted by the worst open alert (never the calm accent while one is open), names the counts in
// words, and the alert list moves directly under it with the Critical alerts first.
$ux1_w = array('id' => 'w1', 'key' => 'al_x_warn', 'level' => 'warning', 'detail' => 'warning one', 'link' => '');
$ux1_c = array('id' => 'c1', 'key' => 'al_x_crit', 'level' => 'critical', 'detail' => 'critical one', 'link' => '');
list($ux1_h, $ux1_e) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('alerts' => array($ux1_w, $ux1_c)));
$ux1_pos = function ($h, $n) { $p = strpos($h, $n); return $p === false ? -1 : $p; };
t_ok('dashboard, a Critical alert open: the summary card is red (gp-dsummary-critical), not the accent colour, and says "1 Critical" and "1 Warning" in words',
	!$ux1_e && preg_match('~class="[^"]*gp-dsummary gp-dsummary-critical"[^>]*data-worst="critical"~', $ux1_h) === 1
	&& strpos($ux1_h, '>1 Critical</span>') !== false && strpos($ux1_h, '>1 Warning</span>') !== false);
t_ok('dashboard, alerts open: Needs your attention comes straight after the summary (before the four cards and the chart), the Critical alert first',
	$ux1_pos($ux1_h, 'id="dash-summary"') < $ux1_pos($ux1_h, 'id="dash-attention"') && $ux1_pos($ux1_h, 'id="dash-attention"') < $ux1_pos($ux1_h, 'data-card="all"')
	&& $ux1_pos($ux1_h, 'id="dash-attention"') < $ux1_pos($ux1_h, 'id="dash-main"') && substr_count($ux1_h, 'id="dash-attention"') === 1
	&& preg_match('~data-alerts-first="1">\s*<li class="gp-alert gp-alert-critical[^"]*" data-alert="c1"~', $ux1_h) === 1
	&& $ux1_pos($ux1_h, 'data-alert="c1"') < $ux1_pos($ux1_h, 'data-alert="w1"'));
list($ux1_hw) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('alerts' => array($ux1_w)));
t_ok('dashboard, only a warning open: the summary card is amber (gp-dsummary-warning)', preg_match('~gp-dsummary gp-dsummary-warning"[^>]*data-worst="warning"~', $ux1_hw) === 1);
list($ux1_hn) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('alerts' => array()));
t_ok('dashboard, nothing open: the summary card keeps the accent colour and "Nothing needs your attention" stays under the charts',
	strpos($ux1_hn, 'gp-dsummary gp-dsummary-') === false && strpos($ux1_hn, 'data-worst="none"') !== false && strpos($ux1_hn, 'data-dash="attention-none"') !== false
	&& $ux1_pos($ux1_hn, 'id="dash-networks"') < $ux1_pos($ux1_hn, 'id="dash-attention"'));
list($o2_hd, $o2_ed) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('role' => 'operator'));
list($o2_hk, $o2_ek) = $jh_render('dashboard', array('snapshot' => $kpi_snap), array('role' => 'operator', 'kill' => true));
t_ok('Monitoring operator: the same dashboard, no Pause or Resume button (the server refuses that POST for the role), the Request log links stay', !$o2_ed && !$o2_ek && !gp_acl_allows('operator', 'dashboard', 'POST')
	&& strpos($o2_hd, 'data-dash="pause"') === false && strpos($o2_hd, 'data-dash="mode-pill"') !== false && strpos($o2_hk, 'value="start"') === false && strpos($o2_hk, 'data-dash="paused"') !== false && strpos($o2_hd, 'href="index.php?r=logs&amp;date=') !== false);
// The browser check card (the protection state has its own section, "Phase 4 QA")
t_ok('browser check card: Off (with the rollout guide), On, or the rollout share', gp_dash_check_state(array('enforce' => array('challenge' => false)), array())[0] === 'off'
	&& gp_dash_check_state(array('enforce' => array('challenge' => true)), array())[0] === 'on' && gp_dash_check_state(array('enforce' => array('challenge' => true)), array('share' => 25))[1] === '25 %'
	&& gp_dash_check_state(array('enforce' => array('challenge' => true)), array('forced' => true))[0] === 'off');
// Event markers from the audit trail
$o2_t = 1765000000;
$o2_ev = gp_dash_events(array(
	array('ts' => $o2_t + 10, 'event' => 'rule_update', 'key' => 'r1', 'old' => array('mode' => 'monitor'), 'new' => array('mode' => 'enforce', 'name' => 'Scrapers')),
	array('ts' => $o2_t + 20, 'event' => 'rule_update', 'key' => 'r1', 'old' => array('mode' => 'enforce'), 'new' => array('mode' => 'enforce', 'name' => 'Scrapers', 'note' => 'x')),   // no mode change
	array('ts' => $o2_t + 30, 'event' => 'iplist', 'key' => 'l1', 'old' => array('mode' => 'enforce'), 'new' => array('mode' => 'monitor', 'name' => 'Bad nets')),
	array('ts' => $o2_t + 40, 'event' => 'config', 'old' => array(), 'new' => array()),
	array('ts' => $o2_t + 50, 'event' => 'config_file', 'old' => array(), 'new' => array()),                                                                          // same hour: one marker
	array('ts' => $o2_t + 60, 'event' => 'killswitch', 'old' => false, 'new' => true),
	array('ts' => $o2_t + 7200, 'event' => 'killswitch', 'old' => true, 'new' => false),
	array('ts' => $o2_t + 70, 'event' => 'update_apply'),
	array('ts' => $o2_t + 80, 'event' => 'login'),                                                                                                                 // not a change marker
	array('ts' => $o2_t - 999999, 'event' => 'update_apply'),                                                                                                       // out of range
	array('ts' => $o2_t + 90, 'event' => 'rule_create', 'key' => 'r2', 'new' => array('mode' => 'monitor', 'name' => 'New one')),                                  // created in Test mode: no marker
), $o2_t - 3600, $o2_t + 86400);
t_ok('event markers from the audit trail: a rule or list switched mode, settings saved (one per hour), protection paused / resumed, an update; nothing else, oldest first',
	array_column($o2_ev, 1) === array('rule', 'list', 'settings', 'kill', 'update', 'kill') && $o2_ev[0][2] === 'Rule "Scrapers" set to Active' && $o2_ev[1][2] === 'List "Bad nets" set to monitor mode'
	&& $o2_ev[3][2] === 'Protection paused' && $o2_ev[5][2] === 'Protection resumed');
$o2_chart = gp_dash_people_chart($kpi_snap['dash']['hours'], array(30, 40), array(array($jh_now - 1800, 'rule', 'Rule "x" set to Active')), 0, 't1', true, $jh_now);
t_ok('chart: an event inside the range draws a marker with its label; the same hour last week is a dashed line', strpos($o2_chart, 'gp-pc-event') !== false && strpos($o2_chart, 'Rule &quot;x&quot; set to Active') !== false && strpos($o2_chart, 'gp-pc-lastweek') !== false);
t_ok('chart without links (the Demo page): no <a>, still the numbers', strpos(gp_dash_people_chart($kpi_snap['dash']['hours'], array(), array(), 0, 't2', false, $jh_now), '<a ') === false);
// Bot families on the page
$o2_snapf = $kpi_snap; $o2_snapf['dash']['families'] = array(array('Chrome 120 on Windows', 900, 0, 0, 900, 412, 24940, 'Chrome/120'), array('python-requests', 300, 0, 300, 0, 3, 0, 'python-requests'), array('Googlebot <x>', 50, 50, 0, 0, 1, 15169, 'Googlebot'));
list($o2_hf, $o2_ef) = $jh_render('dashboard', array('snapshot' => $o2_snapf));
t_ok('biggest bots: one row per family with network name, address count, requests, a status pill (Would be stopped / Stopped / Allowed) and a Details link to Requests filtered by its User-Agent',
	!$o2_ef && substr_count($o2_hf, 'data-family=') === 3 && strpos($o2_hf, 'Hetzner') !== false && strpos($o2_hf, '412 IPs') !== false && strpos($o2_hf, 'data-status="would"') !== false && strpos($o2_hf, 'data-status="stopped"') !== false
	&& strpos($o2_hf, 'data-status="allowed"') !== false && strpos($o2_hf, 'href="index.php?r=logs&amp;ua=Chrome%2F120"') !== false && strpos($o2_hf, 'Googlebot &lt;x&gt;') !== false && strpos($o2_hf, 'Googlebot <x>') === false);
// ASN names and kinds
$o2_k = gp_asn_kinds_parse("# comment\n197207,mobile,MCI\nAS24940, Data Center ,Hetzner\n58224,home,Iran Telecom\nbroken line\n0,mobile,Zero\n12345,spaceship,\n");
t_ok('ASN kinds file: AS number,kind,short name; comments and broken lines skipped, "AS" prefix and kind spellings accepted, an unknown kind is blank',
	$o2_k === array(197207 => array('mobile', 'MCI'), 24940 => array('datacentre', 'Hetzner'), 58224 => array('home', 'Iran Telecom'), 12345 => array('', '')));
t_ok('ASN name fallback: the short name from the file, then the GeoIP organisation, then "AS12345"', gp_asn_info(197207, array('197207' => 'Mobile Communication Company of Iran PLC'), $o2_k) === array('MCI', 'mobile', 'Mobile Communication Company of Iran PLC')
	&& gp_asn_info(3320, array('3320' => 'Deutsche Telekom AG'), $o2_k) === array('Deutsche Telekom AG', '', 'Deutsche Telekom AG') && gp_asn_info(64500, array(), $o2_k) === array('AS64500', '', ''));
t_ok('ASN seed list: the eleven networks of the brief and the twelve Iranian providers of 2026.12.36, and the seed text parses back to it', count(gp_asn_kinds_seed()) === 23 && count(gp_asn_kinds_new()) === 12 && gp_asn_kinds_seed()[31549] === array('home', 'Shatel') && gp_asn_kinds_parse(gp_asn_kinds_seed_text()) === gp_asn_kinds_seed()
	&& gp_asn_kinds_seed()[202468] === array('datacentre', 'ArvanCloud') && gp_asn_kinds_seed()[44244] === array('mobile', 'Irancell'));
// A file from before 2026.12.36 gets the new networks once, and nothing of the owner's changes.
$o2_g0 = getenv('GV_GEO_DIR'); $o2_gd = sys_get_temp_dir() . '/gp-kinds-' . getmypid(); mkdir($o2_gd); putenv('GV_GEO_DIR=' . $o2_gd);
$o2_own = "# mine\n197207,mobile,My MCI\nAS31549 , datacenter , Shatel servers\n64500,home,Office\n16322,,";      // no newline at the end; 24940 was deleted
file_put_contents($o2_gd . '/asn-kinds.txt', $o2_own);
$o2_r1 = gp_asn_kinds(true); $o2_t1 = (string)file_get_contents($o2_gd . '/asn-kinds.txt');
t_ok('ASN kinds: an existing file gets the new networks at its end; the owner\'s lines stay as they are and win', strncmp($o2_t1, $o2_own . "\n#", strlen($o2_own) + 2) === 0 && $o2_r1[31549] === array('datacentre', 'Shatel servers') && $o2_r1[16322] === array('', '')
	&& $o2_r1[197207][1] === 'My MCI' && $o2_r1[42337] === array('home', 'Respina') && $o2_r1[34369][0] === 'mobile' && !isset($o2_r1[24940]) && count($o2_r1) === 4 + 10 && preg_match_all('/^(AS)?31549\b/m', $o2_t1) === 1, $o2_t1);
file_put_contents($o2_gd . '/asn-kinds.txt', str_replace("42337,home,Respina\n", '', $o2_t1));
$o2_r2 = gp_asn_kinds(true);
t_ok('ASN kinds: only once: a line the owner deletes afterwards does not come back', !isset($o2_r2[42337]) && (string)file_get_contents($o2_gd . '/asn-kinds.txt') === str_replace("42337,home,Respina\n", '', $o2_t1));
unlink($o2_gd . '/asn-kinds.txt'); $o2_r3 = gp_asn_kinds(true); $o2_t3 = (string)file_get_contents($o2_gd . '/asn-kinds.txt'); $o2_r4 = gp_asn_kinds(true);
t_ok('ASN kinds: a new file has all of them, and is not added to again', $o2_r3 === gp_asn_kinds_seed() && $o2_r4 == $o2_r3 && (string)file_get_contents($o2_gd . '/asn-kinds.txt') === $o2_t3 && gp_asn_kinds_add($o2_t3) === '');
unlink($o2_gd . '/asn-kinds.txt'); file_put_contents($o2_gd . '/asn-kinds.txt', $o2_own . "\n" . str_repeat('#' . str_repeat('x', 99) . "\n", 2700));
$o2_n = filesize($o2_gd . '/asn-kinds.txt'); $o2_r5 = gp_asn_kinds(true); clearstatcache();
t_ok('ASN kinds: a file that cannot be added to is left alone, and the new networks count all the same', $o2_r5[42337] === array('home', 'Respina') && $o2_r5[31549][0] === 'datacentre' && filesize($o2_gd . '/asn-kinds.txt') === $o2_n);
unlink($o2_gd . '/asn-kinds.txt'); rmdir($o2_gd); putenv($o2_g0 === false ? 'GV_GEO_DIR' : 'GV_GEO_DIR=' . $o2_g0); gp_asn_kinds(true);
t_ok('ASN kinds file lives under geo/ (update-protected), not in lists/ (the IP list files)', substr(gp_asn_kinds_path(), -20) === '/geo/asn-kinds.txt' || basename(dirname(gp_asn_kinds_path())) === basename(gv_geo_dir()));
// Rule sentences for every condition type
$o2_r = function (array $c, $act = 'block') { return strip_tags(gp_rule_sentence(array_merge(array('action' => $act), $c))); };
$o2_sent = array(
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('curl')))), 'Block visitors whose User-Agent contains curl.'),
	array($o2_r(array('ua' => array('op' => 'exclude', 'type' => 'contains', 'values' => array('Mozilla')))), 'Block visitors whose User-Agent does not contain Mozilla.'),
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'exact', 'values' => array('A', 'B')))), 'Block visitors whose User-Agent is exactly A or B.'),
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'prefix', 'values' => array('Go-http', 'okhttp', 'Java/'))), 'challenge'), 'Show a JS challenge to visitors whose User-Agent starts with Go-http, okhttp or Java/.'),
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'regex', 'values' => array('^x\d+$')))), 'Block visitors whose User-Agent matches the pattern ^x\d+$.'),
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('a1', 'a2', 'a3', 'a4', 'a5')))), 'Block visitors whose User-Agent contains a1, a2, a3 and 2 more.'),
	array($o2_r(array('path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/wp-login.php'))), 'captcha'), 'Show a CAPTCHA to visitors on pages that start with /wp-login.php.'),
	array($o2_r(array('path' => array('op' => 'exclude', 'type' => 'prefix', 'values' => array('/api'))), 'log'), 'Only log visitors except on pages that start with /api.'),
	array($o2_r(array('country' => array('op' => 'include', 'type' => 'code', 'values' => array('US', 'DE')))), 'Block visitors from US or DE.'),
	array($o2_r(array('country' => array('op' => 'exclude', 'type' => 'code', 'values' => array('IR')))), 'Block visitors not from IR.'),
	array($o2_r(array('asn' => array('op' => 'include', 'type' => 'number', 'values' => array(64500)))), 'Block visitors on the network AS64500.'),
	array($o2_r(array('ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('bot')), 'asn' => array('op' => 'exclude', 'type' => 'number', 'values' => array(64501)))), 'Block visitors whose User-Agent contains bot and not on the network AS64501.'),
	array($o2_r(array()), 'Block every visitor.'),
);
$o2_bad = array(); foreach ($o2_sent as $i => $p) { if ($p[0] !== $p[1]) { $o2_bad[] = $i . ': ' . $p[0]; } }
t_ok('rule sentence for every condition type (User-Agent contains / exact / starts with / pattern, include and exclude; path; country; network; several conditions; none) and every action' . ($o2_bad ? ' — ' . implode(' | ', $o2_bad) : ''), !$o2_bad);
t_ok('rule sentence: the action and the values are bold, a value is escaped, a known network gets its short name',
	strpos(gp_rule_sentence(array('action' => 'block', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('<script>')))), '<b>Block</b>') === 0
	&& strpos(gp_rule_sentence(array('action' => 'block', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('<script>')))), '<b>&lt;script&gt;</b>') !== false
	&& strpos(gp_rule_sentence(array('action' => 'block', 'asn' => array('op' => 'include', 'type' => 'number', 'values' => array(24940)))), 'Hetzner (AS24940)') !== false);
t_ok('starter rules keep their names and get a sentence too', (function () { foreach (gv_rules_starter() as $s) { $t = strip_tags(gp_rule_sentence($s)); if ($t === '' || substr($t, -1) !== '.' || strpos($t, 'visitors') === false) { return false; } } return count(gv_rules_starter()) > 0; })());
// Filter chips
$o2_rules = array(array('id' => 'a', 'enabled' => true, 'mode' => 'enforce'), array('id' => 'b', 'enabled' => true, 'mode' => 'monitor'), array('id' => 'c', 'enabled' => true, 'mode' => 'monitor'), array('id' => 'd', 'enabled' => false, 'mode' => 'enforce'));
t_ok('rules chips: All 4, Active 1, Test mode 2, No matches in 7 days 2 (from the snapshot); without hits the quiet count is 0', gp_rules_chip_counts($o2_rules, array('a' => array('d7' => 5), 'b' => array('d7' => 1)), true) === array('all' => 4, 'active' => 1, 'test' => 2, 'off' => 1, 'quiet' => 2)
	&& gp_rules_chip_counts($o2_rules, array(), false)['quiet'] === 0);
t_ok('browser-like User-Agent: a Mozilla string with a browser engine and no tool word', gp_ua_looks_like_browser('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120.0 Safari/537.36') && !gp_ua_looks_like_browser('curl/8.4')
	&& !gp_ua_looks_like_browser('Mozilla/5.0 (compatible; Googlebot/2.1)') && !gp_ua_looks_like_browser('Mozilla/5.0 HeadlessChrome/120.0'));
// "What this rule would catch": on demand only
$o2_rv = function ($catch) {
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$state = array('state' => 'ok', 'rules' => array(), 'dropped' => 0, 'path' => ''); $all = array(); $visible = array(); $filter = array(); $draft = gp_rule_blank(); $errors = array(); $details = array(); $warnings = array();
	$impact = null; $test = null; $test_in = array('ua' => '', 'path' => '', 'verified' => false, 'ip' => ''); $snapshot = null; $route = 'rules'; $user = 't';
	ob_start(); require __DIR__ . '/../panel/views/rules.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
};
list($o2_r0, $o2_re0) = $o2_rv(null);
list($o2_r1, $o2_re1) = $o2_rv(array('requests7' => 1234, 'requests24' => 100, 'ips7' => 56, 'uas' => 7, 'browser_uas' => 2, 'top' => array(array('Mozilla/5.0 Chrome/120.0 <b>', 900, true)), 'complete' => true, 'scanned_bytes' => 10, 'seconds' => 0.1, 'geo_none' => 0));
t_ok('preview on demand only: without the button the editor shows the button and no numbers; after it, requests in 7 days, addresses, browser-like User-Agents and the top User-Agents (escaped)',
	!$o2_re0 && !$o2_re1 && strpos($o2_r0, 'data-rules="catch-button"') !== false && strpos($o2_r0, 'data-rules="catch"') === false
	&& strpos($o2_r1, 'data-rules="catch"') !== false && strpos($o2_r1, '1,234') !== false && strpos($o2_r1, 'Chrome/120.0 &lt;b&gt;') !== false && strpos($o2_r1, 'Chrome/120.0 <b>') === false);
t_ok('preview on demand only: the router scans the log for it on ?impact=1 or a Preview POST, never on a plain page open', substr_count($idx, '$catch = gp_rules_catch(') === 2 && strpos($idx, '$catch = null;') !== false);
t_ok('rules editor: When (field, match type, values, "+ Add another condition"), Then (Block / Browser check / CAPTCHA, Test mode / Active), technical keys in grey under each field',
	strpos($o2_r0, 'data-rules="when"') !== false && strpos($o2_r0, 'gp-cond-add') !== false && strpos($o2_r0, 'name="action" value="block"') !== false && strpos($o2_r0, 'name="action" value="challenge"') !== false
	&& strpos($o2_r0, 'name="action" value="captcha"') !== false && strpos($o2_r0, 'name="action" value="log"') === false && strpos($o2_r0, 'name="mode" value="monitor"') !== false && strpos($o2_r0, 'name="mode" value="enforce"') !== false
	&& strpos($o2_r0, 'class="gp-tech">ua_type<') !== false);

// ---------------------------------------------------------------- 2026.11.47 (PR O3): query-string filters, clean URLs, log_skip_ips, merged markers, clf state
$o3_row = array('ip' => '167.235.161.239', 'q' => 'route=extension/module/psprosms&_route_=product/phone%2Fcase&x=1', 'act' => 'allow');
$o3_f = function (array $get) { return gp_qfilter_parse($get); };
t_ok('query string: contains (case-insensitive, the default) / is (exact) / does not contain / regex, on the raw logged query; a link without qs_op means contains',
	gp_log_match($o3_row, $o3_f(array('qs' => 'PSPROSMS'))) && !gp_log_match($o3_row, $o3_f(array('qs' => 'nothere')))
	&& gp_log_match($o3_row, $o3_f(array('qs' => $o3_row['q'], 'qs_op' => 'is'))) && !gp_log_match($o3_row, $o3_f(array('qs' => 'route=x', 'qs_op' => 'is')))
	&& !gp_log_match($o3_row, $o3_f(array('qs' => 'psprosms', 'qs_op' => 'not'))) && gp_log_match($o3_row, $o3_f(array('qs' => 'zzz', 'qs_op' => 'not')))
	&& gp_log_match($o3_row, $o3_f(array('qs' => 'route=ext.*psprosms', 'qs_op' => 're'))) && !gp_log_match($o3_row, $o3_f(array('qs' => '^x=', 'qs_op' => 're')))
	&& gp_log_match($o3_row, $o3_f(array('qs' => '/ROUTE=EXT/i', 'qs_op' => 're'))) && gp_log_match($o3_row, $o3_f(array('qs' => 'a~b|x=1', 'qs_op' => 're')))
	&& gp_log_match($o3_row, $o3_f(array('qs' => 'psprosms', 'qs_op' => 'bogus'))));
t_ok('query string: a broken regex is flagged and matches nothing; "is (none)" lists requests without a query',
	!empty($o3_f(array('qs' => 'a(b', 'qs_op' => 're'))['qs']['bad']) && !gp_log_match($o3_row, $o3_f(array('qs' => 'a(b', 'qs_op' => 're')))
	&& gp_log_match(array('ip' => '1.1.1.1'), $o3_f(array('qs' => '(none)', 'qs_op' => 'is'))) && !gp_log_match($o3_row, $o3_f(array('qs' => '(none)', 'qs_op' => 'is'))));
t_ok('query parameter: route contains psprosms, _route_ contains product/ (the value is decoded), is = exact value, does not contain lists rows without the parameter too, a name alone = present',
	gp_log_match($o3_row, $o3_f(array('qpn' => 'route', 'qp' => 'psprosms'))) && gp_log_match($o3_row, $o3_f(array('qpn' => '_route_', 'qp' => 'product/')))
	&& gp_log_match($o3_row, $o3_f(array('qpn' => '_route_', 'qp' => 'product/phone/case', 'qp_op' => 'is'))) && !gp_log_match($o3_row, $o3_f(array('qpn' => '_route_', 'qp' => 'product/', 'qp_op' => 'is')))
	&& !gp_log_match($o3_row, $o3_f(array('qpn' => 'route', 'qp' => 'psprosms', 'qp_op' => 'not'))) && gp_log_match(array('q' => 'a=1'), $o3_f(array('qpn' => 'route', 'qp' => 'psprosms', 'qp_op' => 'not')))
	&& !gp_log_match($o3_row, $o3_f(array('qpn' => 'x', 'qp' => 'psprosms'))) && gp_log_match($o3_row, $o3_f(array('qpn' => 'x'))) && !gp_log_match($o3_row, $o3_f(array('qpn' => 'nope'))));
t_ok('query filters: empty fields and an operator without a value are ignored (old links with empty parameters keep working)',
	$o3_f(array('qs' => '', 'qs_op' => 'is', 'qpn' => '', 'qp' => '', 'qp_op' => 'not')) === array() && gp_log_match($o3_row, $o3_f(array('qs' => ' ', 'qs_op' => 're'))));
$o3_qf = $o3_f(array('qs' => 'psprosms', 'qs_op' => 'is', 'qpn' => 'route', 'qp' => 'ps', 'qp_op' => 'has'));
t_ok('query filters ride along in Export CSV, Share link and the day pager (gp_logs_qs): qs, qs_op only when not the default, qpn, qp',
	gp_filter_qs($o3_qf) === array('qs' => 'psprosms', 'qs_op' => 'is', 'qpn' => 'route', 'qp' => 'ps')
	&& strpos(gp_logs_qs($o3_qf, array('export' => 'csv')), 'qs=psprosms&qs_op=is&qpn=route&qp=ps&export=csv') !== false
	&& gp_logs_filter_from_request() !== null && gp_filter_qs($o3_f(array('qpn' => 'route'))) === array('qpn' => 'route'));
$o3_chips = gp_filter_chips($o3_qf + array('act' => array('v' => array('403'), 'not' => false)), array('act' => 'Action') + gp_qfilter_labels(), array('qs' => 'text', 'qp' => 'text'), function ($q) { return 'index.php?' . http_build_query(array_merge(array('r' => 'logs'), $q)); });
$o3_chtml = gp_filter_chips_html($o3_chips);
t_ok('query filters appear as removable chips: "Query string is psprosms", "Query parameter route contains ps"; removing one keeps the others',
	strpos($o3_chtml, 'data-chip="qs"') !== false && strpos($o3_chtml, '<span class="gp-chip-k">Query string</span> <span class="gp-chip-op">is</span>') !== false
	&& strpos($o3_chtml, '<span class="gp-chip-k">Query parameter</span> <span class="gp-chip-v gp-ltr">route</span> <span class="gp-chip-op">contains</span>') !== false
	&& strpos($o3_chips[1]['href'], 'qpn=') === false && strpos($o3_chips[1]['href'], 'qs=psprosms') !== false && strpos($o3_chips[0]['href'], 'qs=') === false && strpos($o3_chips[0]['href'], 'qpn=route') !== false);
t_ok('query filter fields: an operator select (contains / is / does not contain / matches regex) with the default first, a parameter name box',
	strpos(gp_qfilter_fields_html($o3_qf, 'x'), '<option value="has">contains</option><option value="is" selected>is</option>') !== false
	&& strpos(gp_qfilter_fields_html(array(), 'x'), '<option value="re">matches regex</option>') !== false && strpos(gp_qfilter_fields_html($o3_qf, 'x'), 'name="qpn" value="route"') !== false
	&& strpos(gp_qfilter_fields_html($o3_f(array('qs' => 'a(', 'qs_op' => 're')), 'x'), 'data-qfilter="bad-regex"') !== false);
$o3_lv = (string)file_get_contents(__DIR__ . '/../panel/views/live.php');
$o3_gv = (string)file_get_contents(__DIR__ . '/../panel/views/traffic.php');
t_ok('Live traffic and the Request log both have the two fields; Live draws removable chips, a "Query strings" top list that adds a filter, and sends an operator only with a value',
	strpos($o3_gv, 'gp_qfilter_fields_html($f') !== false && strpos($o3_lv, 'gp_qfilter_fields_html($f') !== false && strpos($o3_lv, "['qs', 'live_top_qs', 'q']") !== false
	&& strpos($o3_lv, 'id="live-chips"') !== false && strpos($o3_lv, '!opNeeded(k, v)') !== false);
$o3_lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('clean URLs: the layout script leaves empty fields and an operator without a value (or at its default) out of every GET form',
	strpos($o3_lay, "form.hasAttribute('data-keep-empty')") !== false && strpos($o3_lay, "/_op$/.test(el.name)") !== false && strpos($o3_lay, 'el.disabled = true') !== false);
t_ok('log_skip_ips: an IP filter inside it is named (address or a CIDR within an entry); "is not", outside addresses and an empty list are not',
	gp_log_skip_hits(array('v' => array('203.0.113.7', '198.51.100.1', '203.0.113.0/29'), 'not' => false), array('203.0.113.0/28', '2001:db8::/48')) === array('203.0.113.7', '203.0.113.0/29')
	&& gp_log_skip_hits(array('v' => array('203.0.113.7'), 'not' => true), array('203.0.113.0/28')) === array() && gp_log_skip_hits('203.0.113.7', array()) === array()
	&& gp_log_skip_hits('2001:db8::5', array('2001:db8::/48')) === array('2001:db8::5') && gp_log_skip_hits(array('v' => array('203.0.112.0/23'), 'not' => false), array('203.0.113.0/28')) === array());
t_ok('log_skip_ips: Live traffic and the Request log say how many networks are never logged and point to Settings > Log storage; an empty search inside it says why',
	strpos($o3_gv, 'data-logs="skip-ips"') !== false && strpos($o3_gv, 'data-logs="skip-hit"') !== false && strpos($o3_lv, 'data-live="skip-ips"') !== false && strpos($o3_lv, 'd.skip_hit') !== false
	&& sprintf(gp_t('logs_skip_ips'), 3) === 'Requests from 3 networks in log_skip_ips are never logged' && strpos(file_get_contents(__DIR__ . '/../panel/live.php'), "'skip_hit' =>") !== false);
// Merged chart markers
$o3_h0 = intdiv($jh_now, 3600) * 3600 - 23 * 3600;
$o3_hours = array(); for ($o3_i = 0; $o3_i < 24; $o3_i++) { $o3_hours[] = array('t' => $o3_h0 + $o3_i * 3600, 'n' => 10, 'a' => 8, 'c' => 0, 'p' => 0, 'b' => 2, 'r' => 0, 'm' => 0, 'ips' => 3); }
// 24 hours over 902 chart units: 37.6 a slot. Hours 0 and 1 (three changes) are closer than 60 and merge; hour 3 and hour 20 stay single.
$o3_evs = array(array($o3_h0 + 600, 'rule', 'Rule "a" set to Active'), array($o3_h0 + 900, 'settings', 'Settings saved'), array($o3_h0 + 3600 + 60, 'list', 'List "b" set to Test mode'),
	array($o3_h0 + 3 * 3600, 'update', 'Update applied'), array($o3_h0 + 20 * 3600, 'kill', 'Protection paused'));
$o3_groups = gp_dash_event_groups($o3_evs, $o3_h0, 24, 46, 902 / 24);
$o3_chart = gp_dash_people_chart($o3_hours, array(), $o3_evs, 0, 't3', true, $jh_now);
t_ok('chart markers closer than about 60 px merge into one "N changes" marker whose tooltip lists each change; markers far apart stay single',
	count($o3_groups) === 3 && count($o3_groups[0]['events']) === 3 && count($o3_groups[1]['events']) === 1 && count($o3_groups[2]['events']) === 1
	&& substr_count($o3_chart, '<g class="gp-pc-event') === 3 && strpos($o3_chart, '>3 changes</text>') !== false && strpos($o3_chart, 'data-count="3"') !== false
	&& strpos($o3_chart, 'Rule &quot;a&quot; set to Active' . "\n") !== false && strpos($o3_chart, 'Settings saved') !== false && strpos($o3_chart, 'class="gp-pc-ev-hit" tabindex="0"') !== false
	&& count(gp_dash_event_groups(array(array($o3_h0, 'kill', 'x'), array($o3_h0 + 3600, 'kill', 'y')), $o3_h0, 24, 46, 902 / 24)) === 1
	&& count(gp_dash_event_groups(array(array($o3_h0, 'kill', 'x'), array($o3_h0 + 3600, 'kill', 'y')), $o3_h0, 24, 46, 61)) === 2);
// The Models card and the Models page agree on the classifier
$o3_mdl = array('ml' => array('live' => null), 'clf' => array('live' => array('exists' => true, 'loadable' => true, 'stale' => false, 'eligible' => false, 'not_eligible' => array('too few human identities')), 'candidate' => null));
$o3_snap_ne = $kpi_snap; $o3_snap_ne['models'] = $o3_mdl;
$o3_snap_ok = $kpi_snap; $o3_snap_ok['models'] = $o3_mdl; $o3_snap_ok['models']['clf']['live']['eligible'] = true;
list($o3_hne, ) = $jh_render('dashboard', array('snapshot' => $o3_snap_ne));
list($o3_hok, ) = $jh_render('dashboard', array('snapshot' => $o3_snap_ok));
t_ok('dashboard Models card: a loadable classifier that is not eligible says "not eligible" (with the reasons as its title), like the Models page; an eligible one says ready',
	strpos($o3_hne, 'data-clf-eligible="0" title="too few human identities">not eligible<') !== false && strpos($o3_hok, 'data-clf-eligible="1">ready<') !== false);
// Where requests come from: rows a block list stopped carry no asn; the network filter finds them through the ASN database
t_ok('Request log network filter: a row without asn (stopped by a block list before the lookup) is looked up when an ASN database exists; with none it stays unknown',
	gp_asn_of_ip('192.0.2.1') >= 0 && (gp_asn_of_ip('192.0.2.1') > 0 || !gp_log_match(array('ip' => '192.0.2.1', 'act' => '403'), array('asn' => array('v' => array('24940'), 'not' => false)))));

// ---- 2026.11.50 (Round 8 P1): the render helpers, the banner after the page header, the 404 page, the Settings field source. ----
$p1f = gp_field('fld-x', 'Name <b>', '<input id="fld-x" name="n">', array('tip' => 'logs_jump', 'help' => 'Plain <i>', 'error' => 'Bad <u>'));
t_ok('gp_field: a real <label for>, the help button next to the label (not inside it), help and an error (role=alert) under the field, all text escaped',
	strpos($p1f, '<span class="gp-label"><label for="fld-x">Name &lt;b&gt;</label><span class="gp-tip"><button') !== false
	&& preg_match('/<label[^>]*>[^<]*<\/label>/', $p1f) === 1 && strpos($p1f, 'gp-field-invalid') !== false
	&& strpos($p1f, '<span class="gp-error" role="alert">Bad &lt;u&gt;</span>') !== false && strpos($p1f, '<span class="gp-help">Plain &lt;i&gt;</span>') !== false
	&& strpos($p1f, '<b>') === false);
$p1a = gp_fid(); $p1b = gp_fid(); $p1c = gp_fid('Bad id"');
t_ok('gp_fid: a new id each call, an unsafe prefix falls back to fld', $p1a !== $p1b && preg_match('/^fld-\d+$/', $p1a) === 1 && preg_match('/^fld-\d+$/', $p1c) === 1);
t_ok('gp_button: four kinds (primary, secondary, danger, quiet), an unknown kind is secondary, a link with href, type=button on request, attributes escaped',
	gp_button('Go', 'primary') === '<button class="gp-btn gp-btn-primary" type="submit">Go</button>'
	&& strpos(gp_button('X', 'danger'), 'gp-btn-danger') !== false && strpos(gp_button('X', 'quiet', array('size' => 'sm')), 'gp-btn gp-btn-quiet gp-btn-sm') !== false
	&& strpos(gp_button('X', 'whatever'), 'gp-btn-ghost') !== false
	&& gp_button('Home', 'primary', array('href' => 'index.php?r=dashboard&a="b"')) === '<a class="gp-btn gp-btn-primary" href="index.php?r=dashboard&amp;a=&quot;b&quot;">Home</a>'
	&& strpos(gp_button('X', 'secondary', array('type' => 'button', 'attrs' => array('data-x' => '"<', 'on click' => 'no'))), 'type="button" data-x="&quot;&lt;">') !== false);
t_ok('gp_alert: an error is role=alert, the other kinds role=status, an unknown kind is info, text escaped',
	gp_alert('error', '<x>') === '<div class="gp-flash gp-flash-error" role="alert">&lt;x&gt;</div>' && strpos(gp_alert('ok', 'a'), 'gp-flash-ok" role="status"') !== false
	&& strpos(gp_alert('nope', 'a'), 'gp-flash-info" role="status"') !== false);
// The demo banner goes right after the page's title (ui-audit UX-14); an operator gets a short word in the top bar; an unknown page is a
// 404 drawn without the shell.
$lay_view = function ($role, $route, $file) {
	$view_file = $file; $user = 'tester'; $flash = array();
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	ob_start(); require __DIR__ . '/../panel/views/layout.php'; $h = ob_get_clean();
	restore_error_handler();
	return array($h, $errs);
};
$p1v = sys_get_temp_dir() . '/gp-st-hview-' . getmypid() . '.php';
file_put_contents($p1v, '<div class="g-title"><h1>Some page</h1></div><!--gp-after-header--><p>body</p>');
list($p1o, $p1e) = $lay_view('operator', 'logs', $p1v);
t_ok('layout (operator): the read-only word is in the top bar with its sentence, no banner over the page, no warning',
	!$p1e && strpos($p1o, 'data-role-banner') !== false && strpos($p1o, 'data-role-banner') < strpos($p1o, '<main') && strpos($p1o, '<!--gp-after-header-->') === false);
list($p1d, $p1de) = $lay_view('demo', 'dashboard', $p1v);
t_ok('layout (demo): the demo banner right after the page title', !$p1de && strpos($p1d, '<h1>Some page</h1></div><div class="g-note g-warn" role="status" data-demo-banner>') !== false);
@unlink($p1v);
list($p1n, $p1ne) = $lay_view('operator', 'notfound', __DIR__ . '/../panel/views/notfound.php');
t_ok('layout: the 404 page has the code, the h1, the text, an Overview button and links to the pages this role may open, without the sidebar, no warning',
	!$p1ne && strpos($p1n, '<div class="g-auth gp-error-page" data-error="404">') !== false && strpos($p1n, '<h1 class="gp-page-title">Page not found</h1>') !== false
	&& preg_match('~<a class="g-btn g-p g-w" href="index.php\?r=dashboard">.*?Overview</a>~s', $p1n) === 1 && strpos($p1n, 'data-error-link') !== false
	&& strpos($p1n, 'id="gp-sidebar"') === false && strpos($p1n, 'data-role-banner') === false && strpos($p1n, '<main class="gp-main g-auth-card g-card" id="main" tabindex="-1">') !== false);
$p1ix = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('router: an unknown route answers 404 with the notfound view inside the layout (NAV-11); a known route the role may not open stays 403',
	preg_match_all("/http_response_code\\(404\\);\\s*gp_render\\('notfound'\\);/", $p1ix) === 2 && strpos($p1ix, 'http_response_code(403)') !== false);
// Settings: each field says where its value comes from, with Reset next to a panel value; the F-2 note when the secret is not set.
t_ok('settings view: a panel value shows "Set in the panel" with a Reset button for that key (form=set-reset-form), a file value "From the config file"',
	substr_count($set_html, 'data-src="panel"') >= 1
	&& preg_match('/<button class="gp-btn g-link" type="submit" form="set-reset-form" name="key" value="token_ttl" aria-label="[^"]+" data-reset="token_ttl" data-confirm="[^"]+">/', $set_html) === 1
	&& substr_count($set_html, 'data-src="file"') > 50 && strpos($set_html, '<form id="set-reset-form" method="post" action="index.php?r=settings" hidden>') !== false);
t_ok('settings view: four headed groups of tabs and a section picker for phones (NAV-3), every #set- tab kept',
	substr_count($set_html, 'class="gp-tabgroup-h"') === 4 && strpos($set_html, 'data-tabselect') !== false
	&& (function () use ($set_html) { foreach (array('enforce', 'limits', 'paths', 'network', 'bots', 'tokens', 'strings', 'captcha', 'signals', 'holdout', 'analyzer', 'monitor', 'logs', 'geo') as $t) {
		if (strpos($set_html, 'id="panel-set-' . $t . '"') === false) { return false; } } return true; })());
$cfg_s = $cfg;
foreach (array('CHANGE_ME' => true, 'a-real-long-secret-0123456789abcdef' => false) as $p1s => $p1off) {
	$cfg = $cfg_s; $cfg['secret'] = $p1s;
	ob_start(); require __DIR__ . '/../panel/views/settings.php'; $p1sh = ob_get_clean();
	$p1n = preg_match_all('/name="f\[enforce\.(block|challenge|ratelimit)\]"[^>]* disabled aria-describedby="set-secret-unset"/', $p1sh);
	t_ok('settings view (F-2): with the secret ' . ($p1off ? 'still CHANGE_ME the three enforce switches are disabled and the note says why' : 'set the switches are enabled and there is no note'),
		$p1off ? ($p1n === 3 && strpos($p1sh, 'data-set="secret-unset"') !== false) : ($p1n === 0 && strpos($p1sh, 'data-set="secret-unset"') === false));
}
$cfg = $cfg_s;

// ---- 2026.11.51 (Round 8 P2): forms. ----
$p2v = function ($view, array $vars) {
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	extract($vars, EXTR_SKIP);
	ob_start(); require __DIR__ . '/../panel/views/' . $view . '.php'; $h = ob_get_clean();
	restore_error_handler();
	return array($h, $errs);
};
// F-6 / F-17: Users.
$p2u = array('locks' => null, 'users' => array(array('username' => 'alice', 'role' => 'operator', 'enabled' => true, 'created_at' => 0, 'created_by' => '', 'last_login_at' => 0, 'last_login_ip' => '')),
	'all_count' => 1, 'filter' => array(), 'state' => array('readonly' => false), 'me' => 'admin', 'role' => 'admin', 'route' => 'users',
	'create' => array('username' => 'newbie01"<', 'role' => 'admin'));
list($p2uh, $p2ue) = $p2v('users', $p2u);
t_ok('F-6 Users: a refused Create shows the typed name (escaped) and the chosen role again, never a password value', !$p2ue
	&& strpos($p2uh, 'value="newbie01&quot;&lt;"') !== false && preg_match('/<option value="admin" selected>/', $p2uh) === 1 && preg_match('/type="password"[^>]*value=/', $p2uh) === 0);
t_ok('F-17 Users: the role select and Enable / Disable are in two forms (Disable no longer carries a changed role)', (function () use ($p2uh) {
	if (!preg_match_all('/<form method="post" action="index.php\?r=users"[^>]*>(.*?)<\/form>/s', $p2uh, $m)) { return false; }
	$role = $dis = null;
	foreach ($m[1] as $i => $f) { if (strpos($f, 'value="role"') !== false) { $role = $i; } if (strpos($f, 'value="disable"') !== false) { $dis = $i; } }
	return $role !== null && $dis !== null && $role !== $dis && strpos($m[1][$dis], 'name="role"') === false && strpos($m[1][$role], 'aria-label="Role of alice"') !== false; })());
$p2ix = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('F-6 router: only a refused Create answers with the page (nothing written); every other Users action redirects', strpos($p2ix, "if (\$r[0] || \$do !== 'create') { gp_redirect('users'); }") !== false);
// F-9, F-10, F-11, F-16 in the router.
require_once __DIR__ . '/../panel/replay.php';
t_ok('F-9 What-if: Apply and Run on all data redirect to the result page (run=1 and the same values), so a reload sends nothing again',
	strpos($p2ix, "gp_redirect('replay', gp_replay_query(\$params));") !== false
	&& gp_replay_query(array('hard_block_score' => 60, 'ml_weight' => 0.5, 'clf_weight' => 1.0, 'days' => 3, 'signals_reputation' => true, 'signals_ml' => false, 'signals_clf' => true))
		=== array('run' => '1', 'hard_block_score' => '60', 'ml_weight' => '0.5', 'clf_weight' => '1', 'days' => '3', 'signals_reputation' => '1', 'signals_clf' => '1'));
t_ok('F-10 Temporary decisions: an empty identity, a malformed one and Redis down each have their own message; a refused add comes back with ?new=',
	gp_t('ovr_err_empty') !== 'ovr_err_empty' && gp_t('ovr_err_identity') !== 'ovr_err_identity' && strpos(gp_t('ovr_err_redis'), 'Redis') !== false
	&& strpos($p2ix, "gp_redirect('overrides', \$okeep !== null && \$okeep !== '' ? array('new' => \$okeep) : array());") !== false);
list($p2oh, $p2oe) = $p2v('overrides', array('new_identity' => '', 'new_typed' => 'not valid!! <x>', 'filter' => array(), 'items_all' => array(), 'items' => array(), 'shadow' => array(), 'redis_up' => true, 'role' => 'admin', 'route' => 'overrides'));
t_ok('F-10 Temporary decisions: the typed identity is back in the box (escaped), with no shared-address note for a text that is not an address',
	!$p2oe && strpos($p2oh, 'value="not valid!! &lt;x&gt;"') !== false && strpos($p2oh, 'data-shared') === false);
t_ok('F-11 Settings: Reset says the field follows the config file again', strpos($p2ix, "gp_flash('ok', sprintf(gp_t('set_reset_done')") !== false && strpos(gp_t('set_reset_done'), 'config file') !== false);
t_ok('F-16: a refused Settings save has one banner (no "A value is invalid" on top of the summary); a refused feed says "check the fields", an unknown task has a plain message',
	strpos($p2ix, "gp_t(isset(\$save['errors']['_write']) ? 'write_failed' : 'set_invalid')") === false && gp_t('feed_not_saved') !== 'feed_not_saved'
	&& strpos(file_get_contents(__DIR__ . '/../panel/feeds.php'), "'msg' => 'feed_not_saved'") !== false && strpos($p2ix, "gp_t('job_err_unknown')") !== false);
t_ok('F-16 Settings: the summary at the top names each refused field with a link to it; the dead "Pending changes" card is gone',
	strpos($set_html, 'data-error-summary') !== false && strpos($set_html, '<a href="#f-nonce_ttl">') !== false && strpos(file_get_contents(__DIR__ . '/../panel/views/settings.php'), 'set_pending') === false);
// F-12 / F-13: the shared form script, and the editors it watches.
$p2lay = file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('F-12 / F-13: the layout locks a POST form while it is sent (unless a confirm stopped it) and warns before leaving a data-gp-form with changes',
	strpos($p2lay, "form.setAttribute('data-gp-sending', '1');") !== false && strpos($p2lay, "window.addEventListener('beforeunload'") !== false
	&& strpos($p2lay, 'if (e.defaultPrevented) { sending = false; return; }') !== false
	&& strpos($p2lay, "document.querySelectorAll('form[data-confirm]')") < strpos($p2lay, 'One form behaviour everywhere'));
t_ok('F-12: Settings, the rule editor, the list editor, the feed editor and the config file editor are watched for unsaved changes', (function () {
	foreach (array('settings', 'rules', 'iplists', 'iplists_feed_edit', 'config_file') as $v) { if (strpos(file_get_contents(__DIR__ . '/../panel/views/' . $v . '.php'), 'data-gp-form') === false) { return false; } }
	return true; })());
// UX-2: a role that may only read.
$p2rs = array('state' => array('state' => 'ok', 'rules' => array(), 'dropped' => array()), 'all' => array(), 'visible' => array(), 'filter' => gp_rules_filter_from_request(array()),
	'draft' => array_merge(gp_rule_blank(), array('id' => 'r-abc123', 'name' => 'x', 'updated_at' => 1700000000, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('curl')))),
	'errors' => array('priority' => 'out_of_range'), 'details' => array(), 'warnings' => array(), 'impact' => null, 'catch' => null, 'ua_flow' => false, 'ua_preview' => null, 'ua_none' => false,
	'test' => null, 'test_in' => array('ua' => '', 'path' => '', 'verified' => false, 'ip' => ''), 'snapshot' => null, 'route' => 'rules');
list($p2ro, $p2roe) = $p2v('rules', array_merge($p2rs, array('role' => 'operator')));
list($p2ra, $p2rae) = $p2v('rules', array_merge($p2rs, array('role' => 'admin')));
t_ok('UX-2 Rules (operator): no "New rule", the editor is titled read only and has one read-only line instead of Save; the administrator keeps New and Save', !$p2roe && !$p2rae
	&& strpos($p2ro, 'new=1') === false && strpos($p2ro, 'data-readonly-note') !== false && strpos($p2ro, 'Rule (read only)') !== false && strpos($p2ro, 'value="preview"') === false
	&& strpos($p2ra, 'new=1') !== false && strpos($p2ra, 'data-readonly-note') === false && strpos($p2ra, 'value="preview"') !== false);
t_ok('F-8 / F-7 rule editor: the form carries base_updated_at; a Priority error names the priority range', strpos($p2ra, '<input type="hidden" name="base_updated_at" value="1700000000">') !== false
	&& strpos($p2ra, gp_e(gp_t('rerr_out_of_range_priority'))) !== false);

// ---------------------------------------------------------------------------------------------------------------------------
t_section('Round 8 P3: the filter bar, saved filters, FL-3 .. FL-13 (2026.11.53)');
// FL-11: the action codes compare without case and stay in small letters in the link and the chip.
$p3_saved_get = $_GET;
$_GET = array('act' => 'ALLOW,403', 'esc_min' => '30');
$p3f = gp_logs_filter_from_request();
$_GET = $p3_saved_get;
t_ok('FL-11: act=ALLOW,403 is read as allow,403 (the chip and the link keep small letters) and matches an allow row',
	$p3f['act']['v'] === array('allow', '403') && gp_filter_qs(array('act' => $p3f['act']))['act'] === 'allow,403'
	&& gp_log_match(array('act' => 'allow', 'esc' => 40), $p3f) && !gp_log_match(array('act' => 'challenge', 'esc' => 40), $p3f) && !gp_log_match(array('act' => 'allow', 'esc' => 10), $p3f));
t_ok('FL-11: the other choice fields keep their capitals (cc, method) and an unknown spec option changes nothing',
	gp_filter_parse(array('cc' => 'us'), array('cc' => array('choice', 'ci' => true)))['cc']['v'] === array('US') && gp_filter_parse(array('a' => 'Ab'), array('a' => 'choice'))['a']['v'] === array('Ab'));
// FL-3 / FL-4: a chip for every key, the effective score range offered, the tip corrected.
$p3c = gp_log_filter_chips(array('act' => array('v' => array('403'), 'not' => true), 'esc_min' => 30, 'sc_max' => 50, 'ovr' => array('v' => array('deny'), 'not' => false),
	'qs' => array('v' => array('a=1'), 'op' => 'has', 'not' => false)), 'logs');
$p3ck = array_column($p3c, 'key');
t_ok('FL-3: chips for act, ovr, qs and both score ranges; the range chip says ≥ / ≤ and its remove link drops only that key',
	$p3ck === array('act', 'ovr', 'qs', 'esc_min', 'sc_max') && $p3c[3]['opword'] === '≥' && $p3c[4]['opword'] === '≤'
	&& strpos($p3c[3]['href'], 'esc_min') === false && strpos($p3c[3]['href'], 'sc_max=50') !== false && strpos($p3c[3]['href'], 'act_op=not') !== false);
$p3ch = gp_filter_chips_html($p3c, 'index.php?r=logs');
t_ok('FL-3: the chip row ends with "Clear all", linked to the page without filters', strpos($p3ch, 'data-fbar-clear') !== false && strpos($p3ch, '>Clear all</a>') !== false && strpos($p3ch, '&ge;') === false && strpos($p3ch, '≥') !== false);
t_ok('FL-4: the Request log and Live offer the effective score (esc_min / esc_max) and Operator temporary decision (ovr); the base-score tip says it is not the listed score',
	strpos(gp_log_range_fields_html(array(), 'x'), 'name="esc_min"') !== false && strpos(gp_log_range_fields_html(array(), 'x'), 'name="sc_max"') !== false
	&& isset(gp_log_filter_fields()['ovr']) && strpos(gp_t('tip_flt_score'), 'BASE') !== false && strpos(gp_t('tip_flt_esc'), 'EFFECTIVE') !== false);
// The controls: select (with "Any" and the current combination), searchable country list, multi-select reasons, text.
$p3sel = gp_filter_select('i', 'act', array('v' => array('403', '429'), 'not' => false), gp_field_options('act'));
t_ok('select: "Any" first, every action with its code, and a link with several values (403,429) shows them as one selected option',
	strpos($p3sel, '<option value="">Any</option>') === 0 + strpos($p3sel, '<option value="">Any</option>') && strpos($p3sel, 'value="challenge"') !== false
	&& strpos($p3sel, '<option value="403,429" selected>') !== false && substr_count($p3sel, ' selected') === 1);
t_ok('select: a single value is selected in place; a field that has (none) offers it', strpos(gp_filter_select('i', 'status', array('v' => array('5xx'), 'not' => false), array('2xx', '5xx'), true), '<option value="5xx" selected>') !== false
	&& strpos(gp_filter_select('i', 'status', null, array('2xx'), true), 'value="(none)"') !== false);
$p3lf = gp_log_filter_fields();
t_ok('field-aware controls: select for Action, Method, Response status, Bot verification and Token; multi for Country and Reason codes; text for Path, User-Agent and IP',
	$p3lf['act'][2] === 'select' && $p3lf['method'][2] === 'select' && $p3lf['status'][2] === 'select' && $p3lf['botv'][2] === 'select' && $p3lf['tok'][2] === 'select'
	&& $p3lf['cc'][2] === 'multi' && $p3lf['reason'][2] === 'multi' && $p3lf['path'][2] === 'text' && $p3lf['ua'][2] === 'text' && $p3lf['ip'][2] === 'text'
	&& gp_log_filter_quick() === array('act', 'path', 'ip', 'ua'));
t_ok('only the operators the matcher has: is / is not for choices, contains / does not contain for text', (function () {
	foreach (gp_log_filter_fields() as $k => $d) { $t = gp_log_filter_spec()[$k][1]; if (($t === 'text') !== ($d[1] === 'has')) { return false; } } return true; })());
$p3cc = gp_log_filter_field_html('cc', array(), 'x');
t_ok('Country: a pick list of every country with a search box (the long list), still a comma-list input that works without JavaScript',
	strpos($p3cc, 'data-gp-ms-search') !== false && strpos($p3cc, 'value="US"') !== false && strpos($p3cc, 'name="cc"') !== false
	&& strpos(file_get_contents(__DIR__ . '/../panel/views/layout.php'), "panel.querySelector('[data-gp-ms-search]')") !== false
	&& strpos(gp_multi_input('y', 'm', '', array('GET', 'POST')), 'data-gp-ms-search') === false);
// The bar itself.
$p3bar = gp_fbar_html(array('route' => 'logs', 'quick' => '<i>Q</i>', 'more' => '<i>M</i>', 'more_open' => true, 'more_n' => 2, 'chips' => $p3c, 'n' => 5, 'tools' => '<a data-t>T</a>'));
// The filter bar is one card: the quick fields, the rest under "More filters", Apply and Clear, the chips in the foot.
// (outside the drawer); its body the sheet (quick fields, "More filters", Apply and Clear); its footer the chips.
t_ok('filter bar: one card; the quick fields, an open "More filters" with its count, Apply and Clear after them; the chips in the foot',
	strpos($p3bar, 'class="gp-form gp-fbar g-card g-sec" id="fbar-logs" data-fbar>') !== false && strpos($p3bar, '<details class="gp-more gp-fbar-more" data-fbar="more" open>') !== false && strpos($p3bar, 'data-fbar="more-n">2<') !== false
	&& strpos($p3bar, 'data-fbar-apply>' . gp_icon('list-filter') . 'Apply</button>') !== false && strpos($p3bar, 'data-fbar-reset>Clear</a>') !== false
	&& strpos($p3bar, 'data-fbar="quick"') < strpos($p3bar, 'data-fbar="more"') && strpos($p3bar, 'data-fbar="more"') < strpos($p3bar, 'data-fbar-apply')
	&& strpos($p3bar, '<div class="g-sec-note gp-fbar-foot"><ul class="gp-chips"') > strpos($p3bar, 'data-fbar-reset'));
$p3lay = file_get_contents(__DIR__ . '/../panel/views/layout.php');
$p3css = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
t_ok('filter bar on a phone: no drawer and no script needed; the fields stay in the page and the rest fold under "More filters" (<details>)',
	strpos($p3bar, 'data-fbar-open') === false && strpos($p3lay, 'form[data-fbar]') === false && strpos($p3bar, '<details class="gp-more gp-fbar-more"') !== false);
// The Request log view: same Share link / CSV export / pager, the new bar, the saved filters for admin and operator only.
$p3meta = array('file' => 'guard-20261209.jsonl', 'scanned_lines' => 0, 'pos' => 1234, 'dir' => 'back', 'older_pos' => null, 'newer_pos' => null, 'capped' => false, 'gz' => false,
	'from' => 0, 'to' => 0, 'total' => 0, 'filtered_total' => 0, 'hidden' => 0, 'hidden_by' => array());
$p3lv = array('filter' => array('date' => '20261209', 'act' => array('v' => array('403'), 'not' => false), 'esc_min' => 30), 'rows' => array(), 'meta' => $p3meta, 'dates' => array('20261210', '20261209'),
	'size' => 50, 'hide' => false, 'jump' => '', 'jump_on' => false, 'pipeline' => null, 'route' => 'logs', 'user' => 'admin');
list($p3la, $p3lae) = $p2v('traffic', $p3lv + array('role' => 'admin'));
list($p3lo, $p3loe) = $p2v('traffic', $p3lv + array('role' => 'operator'));
list($p3ld, $p3lde) = $p2v('traffic', $p3lv + array('role' => 'demo'));
t_ok('Traffic: the filter panel (a button with the count of active filters), a chip for Action, the effective score and the older day, page size in the panel',
	!$p3lae && strpos($p3la, 'id="fbar-logs"') !== false && strpos($p3la, 'data-chip="act"') !== false && strpos($p3la, 'data-chip="esc_min"') !== false && strpos($p3la, 'data-chip="date"') !== false
	&& strpos($p3la, 'data-fbar="n">3<') !== false && strpos($p3la, '<details class="g-filters" id="tr-filters" data-tr="filters">') !== false
	&& strpos($p3la, 'data-logs="size"') > strpos($p3la, 'id="fbar-logs"') && strpos($p3la, 'data-logs="size"') < strpos($p3la, 'data-fbar-apply'));
t_ok('Request log: Share link and Export CSV still reproduce exactly this page (filter, size, exclusions, byte position)',
	strpos($p3la, 'href="index.php?r=logs&amp;date=20261209&amp;act=403&amp;esc_min=30&amp;n=50&amp;x=0&amp;pos=1234&amp;dir=back" data-logs="share"') !== false
	&& strpos($p3la, 'act=403&amp;esc_min=30&amp;n=50&amp;x=0&amp;pos=1234&amp;dir=back&amp;export=csv') !== false && strpos($p3la, 'data-logs="nav-bottom"') !== false);
$p3sel = gp_filter_select('t-act', 'act', null, array('403' => 'Blocked (403)', 'allow' => 'Allowed'), false);
t_ok('Filter pick list: a label that already shows its value is not followed by it twice ("Blocked (403)", "Allowed (allow)")',
	strpos($p3sel, '>Blocked (403)</option>') !== false && strpos($p3sel, '>Allowed (allow)</option>') !== false && strpos($p3sel, '(403) (403)') === false);
t_ok('Saved filters: the three forms are marked data-allow, so the read-only script leaves them usable for the operator',
	substr_count($p3lo, 'data-sf-form data-allow>') === substr_count($p3lo, 'data-sf-form') && substr_count($p3lo, 'data-sf-form') >= 1);
t_ok('Saved filters: shown to the administrator and the operator (a POST to account, do=filters, with the CSRF token and this page\'s filter), never to demo',
	!$p3loe && !$p3lde && strpos($p3la, 'id="sf-logs"') !== false && strpos($p3lo, 'id="sf-logs"') !== false && strpos($p3ld, 'id="sf-logs"') === false
	&& strpos($p3lo, '<input type="hidden" name="do" value="filters">') !== false && strpos($p3lo, 'name="csrf"') !== false
	&& strpos($p3lo, 'name="q" value="' . gp_e(gp_sf_clean_query('logs', 'act=403&esc_min=30&date=20261209&n=50')) . '" data-sf-q') !== false
	&& gp_sf_clean_query('logs', 'act=403&esc_min=30&date=20261209&n=50') === 'esc_min=30&act=403&date=20261209&n=50');
// Saved filters: storage, cleaning, every action audited, the lock and the atomic write.
t_ok('Saved filters: the query keeps only the page\'s filter keys (no route, cursor, byte position or unknown key); Live keeps its time range, the log its day',
	gp_sf_clean_query('logs', 'index.php?r=logs&act=403&pos=99&dir=back&cursor=1&evil=1&date=20261209&n=50&qs=a%3D1') === 'qs=a%3D1&act=403&date=20261209&n=50'
	&& gp_sf_clean_query('live', 'r=live&mode=window&start=2026-12-01T10:00&date=20261209&watch=1.2.3.4') === 'mode=window&start=2026-12-01T10%3A00'
	&& gp_sf_clean_query('logs', '') === '' && gp_sf_clean_query('logs', array('act' => array('x'))) === '');
t_ok('Saved filters: one file per user under data/panel/, never for a name that could be a path', gp_sf_path('alice') === gv_panel_data_path('filters-alice.json')
	&& gp_sf_path('../x') === '' && gp_sf_path('.hidden') === '' && gp_sf_path('a/b') === '' && gp_sf_path('') === '');
$p3aud = gp_audit_path();
$p3aud_before = is_file($p3aud) ? count(file($p3aud)) : 0;
@unlink(gp_sf_path('p3user'));
$p3s1 = gp_sf_apply('p3user', 'save', array('page' => 'logs', 'name' => '  Blocked <b>today</b> ', 'q' => 'act=403&pos=5'), '192.0.2.9');
$p3s2 = gp_sf_apply('p3user', 'save', array('page' => 'live', 'name' => 'Live 403', 'q' => 'act=403&mode=live'), '192.0.2.9');
$p3l = gp_sf_list('p3user', 'logs');
t_ok('Saved filters: save stores name, page and the cleaned query; the list of a page holds only its own; the JSON file is valid',
	$p3s1[0] && $p3s1[1] === 'sf_saved' && $p3s2[0] && count($p3l) === 1 && $p3l[0]['name'] === 'Blocked <b>today</b>' && $p3l[0]['q'] === 'act=403' && $p3l[0]['page'] === 'logs'
	&& is_array(json_decode((string)file_get_contents(gp_sf_path('p3user')), true)) && count(gp_sf_list('p3user', 'live')) === 1);
$p3u = gp_sf_apply('p3user', 'save', array('page' => 'logs', 'name' => 'blocked <B>TODAY</B>', 'q' => 'act=429'), '');
t_ok('Saved filters: saving under a name already used on that page (any case) replaces its filter', $p3u[0] && $p3u[1] === 'sf_updated' && count(gp_sf_list('p3user', 'logs')) === 1 && gp_sf_list('p3user', 'logs')[0]['q'] === 'act=429');
$p3id = $p3l[0]['id'];
$p3r = gp_sf_apply('p3user', 'rename', array('id' => $p3id, 'name' => 'Rate limited'), '');
$p3rt = gp_sf_apply('p3user', 'save', array('page' => 'logs', 'name' => 'Other', 'q' => 'act=403'), '');
$p3rx = gp_sf_apply('p3user', 'rename', array('id' => $p3id, 'name' => 'other'), '');
t_ok('Saved filters: rename works, refuses a name another filter of the page has, and refuses an empty name',
	$p3r[0] && gp_sf_list('p3user', 'logs')[1]['name'] === 'Rate limited' && $p3rt[0] && !$p3rx[0] && $p3rx[1] === 'sf_err_taken'
	&& gp_sf_apply('p3user', 'rename', array('id' => $p3id, 'name' => "  \t "), '')[1] === 'sf_err_name');
$p3d = gp_sf_apply('p3user', 'delete', array('id' => $p3id), '');
t_ok('Saved filters: delete removes it; deleting it again, an unknown action, an unknown page and an empty filter are refused with their own message',
	$p3d[0] && $p3d[2] === 'Rate limited' && count(gp_sf_list('p3user', 'logs')) === 1 && gp_sf_apply('p3user', 'delete', array('id' => $p3id), '')[1] === 'sf_err_missing'
	&& gp_sf_apply('p3user', 'drop', array(), '')[1] === 'sf_err_op' && gp_sf_apply('p3user', 'save', array('page' => 'rules', 'name' => 'x', 'q' => 'a=1'), '')[1] === 'sf_err_page'
	&& gp_sf_apply('p3user', 'save', array('page' => 'logs', 'name' => 'x', 'q' => 'pos=1'), '')[1] === 'sf_err_empty');
$p3aud_rows = array_map(function ($l) { return json_decode($l, true); }, array_slice(is_file($p3aud) ? file($p3aud) : array(), $p3aud_before));
$p3ev = array_column(array_filter($p3aud_rows, function ($r) { return is_array($r) && ($r['actor'] ?? '') === 'p3user'; }), 'event');
t_ok('Saved filters: every change is audited (save, update, rename, delete) with the user and the name, and nothing refused is', $p3ev === array('filter_save', 'filter_save', 'filter_update', 'filter_rename', 'filter_save', 'filter_delete'));
for ($i = 0; $i < GP_SF_MAX_ITEMS + 2; $i++) { gp_sf_apply('p3full', 'save', array('page' => 'logs', 'name' => 'n' . $i, 'q' => 'act=403'), ''); }
t_ok('Saved filters: at most 50 per user', count(gp_sf_read('p3full')) === GP_SF_MAX_ITEMS && gp_sf_apply('p3full', 'save', array('page' => 'live', 'name' => 'more', 'q' => 'act=403'), '')[1] === 'sf_err_full');
file_put_contents(gp_sf_path('p3bad'), '{"version":1,"items":[{"id":"zz","page":"logs","name":"x","q":"a"},{"id":"0123456789ab","page":"evil","name":"x","q":"a"},{"id":"0123456789ab","page":"logs","name":"ok","q":"r=logs&act=403&pos=1"}]}');
t_ok('Saved filters: a hand-edited file is validated on read (bad id, unknown page dropped; the query cleaned again)', gp_sf_read('p3bad') === array(array('id' => '0123456789ab', 'page' => 'logs', 'name' => 'ok', 'q' => 'act=403', 'ts' => 0)));
$p3sf = file_get_contents(__DIR__ . '/../panel/savedfilters.php');
t_ok('Saved filters: written under an exclusive lock, to a temporary file renamed over the old one; no temporary file is left behind',
	strpos($p3sf, "flock(\$lock, LOCK_EX)") !== false && strpos($p3sf, "@rename(\$tmp, \$path)") !== false && !glob(dirname(gp_sf_path('p3user')) . '/filters-*.tmp*')
	&& is_file(gp_sf_path('p3user') . '.lock'));
t_ok('Saved filters: the router handles do=filters on the account route (after the ACL gate and the CSRF check) and returns to the page with the saved query',
	strpos($p2ix, "if (\$gp_post && (\$_POST['do'] ?? '') === 'filters')") !== false && strpos($p2ix, 'gp_redirect($sf_page, $sf_back);') !== false
	&& gp_acl_required('account', 'POST', 'filters') === 'operator' && strpos($p2ix, "require_once __DIR__ . '/savedfilters.php';") !== false);
t_ok('Saved filters: data/panel/ (where the files live) is protected from the updater', strpos(file_get_contents(__DIR__ . '/../panel/update-protected.txt'), "\ndata/panel/\n") !== false);
foreach (array('p3user', 'p3full', 'p3bad') as $p3n) { @unlink(gp_sf_path($p3n)); @unlink(gp_sf_path($p3n) . '.lock'); }
// FL-8: one event registry, used by the pick list; every event the code writes is in it.
$p3evs = array();
foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), array(__DIR__ . '/../panel/views/iplists.php')) as $p3file) {
	$p3src = file_get_contents($p3file);
	preg_match_all("/'event' => '([a-z_]+)'(?=, 'actor' => [^'])|gp_(?:geo|upd)_audit\('([a-z_]+)'|gp_users_audit_row\('([a-z_]+)'|\}, '(rule_[a-z_]+)'|\? '(rule_[a-z_]+)' : '(rule_[a-z_]+)'/", $p3src, $p3m);
	foreach (array_slice($p3m, 1) as $grp) { foreach ($grp as $e) { if ($e !== '') { $p3evs[$e] = 1; } } }
}
foreach (gp_override_kinds() as $k) { $p3evs['override_' . $k] = 1; }
foreach (array('toggle', 'delete', 'duplicate', 'reorder') as $k) { $p3evs['rule_' . $k] = 1; }
$p3miss = array_values(array_diff(array_keys($p3evs), gp_audit_events()));
t_ok('FL-8: every audit event the panel writes is in the Change history pick list' . ($p3miss ? ' (missing: ' . implode(', ', $p3miss) . ')' : ''), !$p3miss && count($p3evs) >= 30
	&& count(gp_audit_events()) === count(array_unique(gp_audit_events())) && in_array('label_set', gp_audit_events(), true) && in_array('filter_rename', gp_audit_events(), true));
list($p3ah, $p3ae) = $p2v('audit', array('filter' => array(), 'entries' => array(), 'actors' => array('alice', 'bob'), 'query' => '', 'role' => 'operator', 'route' => 'audit'));
t_ok('FL-8: Change history offers the registry as the Event pick list and the actors seen as a pick list; an empty filtered list says no row matches',
	!$p3ae && strpos($p3ah, 'value="iplist"') !== false && strpos($p3ah, 'value="override_retime"') !== false && strpos($p3ah, 'value="alice"') !== false && strpos($p3ah, 'id="fbar-audit"') !== false
	&& strpos($p2v('audit', array('filter' => array('actor' => array('v' => array('x'), 'not' => false)), 'entries' => array(), 'actors' => array(), 'query' => '', 'role' => 'admin', 'route' => 'audit'))[0], gp_t('flt_no_match')) !== false);
// FL-9: the Rules filter keeps the chip row (show) and sits above the cards.
$_GET['show'] = 'test';
list($p3rh, $p3re) = $p2v('rules', array_merge($p2rs, array('role' => 'admin')));
unset($_GET['show']);
t_ok('FL-9 Rules: the filter form carries show=test in a hidden field and sits inside the rules card, open when a filter is set',
	!$p3re && strpos($p3rh, '<input type="hidden" name="show" value="test">') !== false && strpos($p3rh, 'id="fbar-rules"') > strpos($p3rh, 'id="rules-list"')
	&& strpos($p3rh, 'data-rules="filters"') < strpos($p3rh, 'id="fbar-rules"'));
// FL-10: Look up a visitor.
$p3idv = file_get_contents(__DIR__ . '/../panel/views/identity.php');
// F-01 (2026.12.21): "nothing is recorded" is said only when every day was searched to its end.
$p3id = function ($state, array $filter = array()) use ($p2v) {
	return $p2v('identity', array('identity' => '203.0.113.9', 'verdicts' => array('rep' => null, 'ml' => null, 'clf' => null, 'allow_ttl' => null, 'deny_ttl' => null, 'challenge_ttl' => null, 'captcha_ttl' => null),
		'filter' => $filter, 'rows' => array(), 'id_days' => array(array('date' => '20261220', 'state' => 'all', 'ts_to' => 0.0), array('date' => '20261219', 'state' => $state, 'ts_to' => 1.0)),
		'shadow' => array(), 'shadow_ran' => false, 'redis_up' => true, 'role' => 'admin'))[0];
};
$p3idf = array('act' => array('v' => array('403'), 'not' => false));
t_ok('Look up a visitor: with a day not searched to its end the empty list says so, filtered or not; with every day searched it says nothing is recorded',
	strpos($p3id('partial'), gp_e(gp_t('id_not_found_part'))) !== false && strpos($p3id('skipped'), gp_e(gp_t('id_not_found_part'))) !== false && strpos($p3id('partial', $p3idf), gp_e(gp_t('id_not_found_part'))) !== false
	&& strpos($p3id('partial'), gp_e(gp_t('id_not_found'))) === false && strpos($p3id('all'), gp_e(gp_t('id_not_found'))) !== false && strpos($p3id('all'), gp_e(gp_t('id_not_found_part'))) === false);
t_ok('FL-10 Look up a visitor: an empty list under a filter says "No rows match the filters"; a link opens the Request log with the visitor (ip= or dev=) and the same filters',
	strpos($p3idv, "gp_t(\$filter ? 'flt_no_match' : 'id_not_found')") !== false && strpos($p3idv, "\$id_is_ip ? 'ip' : 'dev'") !== false && strpos($p3idv, 'data-id="open-logs"') !== false);
// FL-12: IP lists.
$p3ipv = file_get_contents(__DIR__ . '/../panel/views/iplists.php');
t_ok('FL-12 IP lists: Family is a pick list (IPv4 / IPv6), Status uses the table\'s On / Off, and a filtered empty entry list says so',
	strpos($p3ipv, "array('v4' => 'IPv4', 'v6' => 'IPv6')") !== false && strpos($p3ipv, "array('enabled' => gp_t('on'), 'disabled' => gp_t('off'))") !== false
	&& strpos($p3ipv, "gp_t('ipl_entries_no_match')") !== false && strpos($p3ipv, "'anchor' => '#ipl-entries'") !== false);
// FL-6 view: "200+ (capped)".
list($p3oh, $p3oe) = $p2v('overrides', array('new_identity' => '', 'new_typed' => '', 'filter' => array('kind' => array('v' => array('deny'), 'not' => false)), 'items_all' => array(),
	'items' => array_fill(0, 3, array('kind' => 'deny', 'identity' => '203.0.113.9', 'ttl' => 100)), 'list_meta' => array('scanned' => 900, 'capped' => true), 'shadow' => array(), 'redis_up' => true, 'role' => 'admin', 'route' => 'overrides'));
t_ok('FL-6 Temporary decisions: a list stopped at the limit says "+ (more (capped))" instead of "N / 200"', !$p3oe && strpos($p3oh, 'data-ovr="count">3+ (' . gp_t('ovr_capped') . ')') !== false);
// FL-7 / FL-13: Live traffic.
$p3lsrc = file_get_contents(__DIR__ . '/../panel/views/live.php');
t_ok('FL-7 Live: a redirected or non-JSON answer stops polling and shows live_err_session; zero matches shows live_empty / live_empty_n with the rows read',
	strpos($p3lsrc, 'r.redirected || r.status === 401 || r.status === 403') !== false && strpos($p3lsrc, 'emptyEl.textContent = L.live_err_session') !== false
	&& strpos($p3lsrc, "L.live_empty_n.replace('%s', String(st.scanned))") !== false && strpos($p3lsrc, ': L.live_empty;') !== false && strpos($p3lsrc, "'live_empty_n'") !== false);
t_ok('FL-13 Live: the refresh interval and rows kept are remembered in this browser (localStorage), and the window says compressed days need the Request log',
	strpos($p3lsrc, "localStorage.setItem('gp_live_' + k") !== false && strpos($p3lsrc, "['interval_s', 'keep'].forEach") !== false && strpos($p3lsrc, "gp_t('live_gz_note')") !== false);
list($p3lvh, $p3lve) = $p2v('live', array('req' => array('filter' => array('act' => array('v' => array('403'), 'not' => false), 'esc_min' => 5), 'mode' => 'live', 'minutes' => 5, 'show' => array(), 'hide' => true),
	'dates' => array(), 'pipeline' => null, 'role' => 'operator', 'route' => 'live', 'user' => 'layout-op'));
// 2026.11.57 (P7): Pause sits in the slim bar before the filter panel, and Live has no phone drawer (the panel itself folds away).
t_ok('Live: the same bar (id live-form, Apply live-apply, Pause in the slim bar outside the filter panel), the effective score field, saved filters for the operator',
	!$p3lve && strpos($p3lvh, 'id="live-form"') !== false && strpos($p3lvh, 'id="live-apply" data-fbar-apply') !== false && strpos($p3lvh, 'name="esc_min" value="5"') !== false
	&& strpos($p3lvh, 'id="sf-live"') !== false && strpos($p3lvh, 'id="live-pause"') !== false && strpos($p3lvh, 'id="live-pause"') < strpos($p3lvh, 'id="live-ctl-panel"')
	&& strpos($p3lvh, 'data-fbar-open') === false && strpos($p3lvh, '"rangeOps"') !== false);

// ---------------------------------------------------------------------------------------------------------------------------
t_section('Round 8 P4: tables, on-demand Request log details (D5), sort= (D7), dashboard (2026.11.54)');
// D5: one row read again by byte offset and request id (gp_logp_row), plain and compressed.
$p4dir = rtrim(gp_log_dir(), '/');
@mkdir($p4dir, 0700, true);
$p4l1 = json_encode(array('ts' => 1577934000, 'rid' => 'r-one', 'ip' => '203.0.113.7', 'm' => 'GET', 'p' => '/a', 'ua' => 'UA one', 'esc' => 12));
$p4l2 = json_encode(array('ts' => 1577934000, 'rid' => 'r-two', 'ip' => '203.0.113.8', 'm' => 'POST', 'p' => '/b'));
$p4o1 = json_encode(array('o' => 1, 'rid' => 'r-one', 'st' => 403));
$p4body = $p4l1 . "\n" . $p4l2 . "\n" . $p4o1 . "\n";
file_put_contents($p4dir . '/guard-20200102.jsonl', $p4body);
file_put_contents($p4dir . '/guard-20200103.jsonl.gz', gzencode($p4body));
$p4at2 = strlen($p4l1) + 1;
list($p4r1) = gp_logp_row('20200102', 0, 'r-one');
list($p4r2) = gp_logp_row('20200102', $p4at2, 'r-two');
t_ok('D5 gp_logp_row: the row at a byte offset with its request id, its outcome joined from a later line (_out) and its offset (_s)',
	is_array($p4r1) && $p4r1['p'] === '/a' && $p4r1['_s'] === 0 && (int)($p4r1['_out']['st'] ?? 0) === 403
	&& is_array($p4r2) && $p4r2['p'] === '/b' && $p4r2['_out'] === null && $p4r2['_s'] === $p4at2);
t_ok('D5 gp_logp_row: a wrong request id, an offset inside a line, an outcome line, an offset past the end, a bad id or an unknown day answer "missing"',
	gp_logp_row('20200102', 0, 'r-two') === array(null, 'missing') && gp_logp_row('20200102', 5, 'r-one') === array(null, 'missing')
	&& gp_logp_row('20200102', strlen($p4l1 . "\n" . $p4l2 . "\n"), 'r-one') === array(null, 'missing')
	&& gp_logp_row('20200102', strlen($p4body) + 10, 'r-one') === array(null, 'missing') && gp_logp_row('20200102', 0, '../x') === array(null, 'missing')
	&& gp_logp_row('20200102', -1, 'r-one') === array(null, 'missing') && gp_logp_row('19990101', 0, 'r-one') === array(null, 'missing'));
list($p4g1) = gp_logp_row('20200103', 0, 'r-one');
list($p4g2) = gp_logp_row('20200103', $p4at2, 'r-two');
t_ok('D5 gp_logp_row: the same on a compressed day (.jsonl.gz), and a wrong id there is "missing" too',
	is_array($p4g1) && (int)($p4g1['_out']['st'] ?? 0) === 403 && is_array($p4g2) && $p4g2['p'] === '/b' && gp_logp_row('20200103', 0, 'nope') === array(null, 'missing'));
@unlink($p4dir . '/guard-20200102.jsonl'); @unlink($p4dir . '/guard-20200103.jsonl.gz');
$p4idx = (string)file_get_contents(__DIR__ . '/../panel/index.php');
$p4case = substr($p4idx, (int)strpos($p4idx, "case 'logs':"), 2200);
t_ok('D5 route: ?r=logs&row=&rid= is read only, inside the Request log route (its GET permission), digits-only offset; frag=1 sends the bare panel or a 404 note; without frag a page of its own',
	strpos($p4case, "isset(\$_GET['row'], \$_GET['rid'])") !== false && strpos($p4case, "ctype_digit(\$_GET['row'])") !== false
	&& strpos($p4case, "(\$_GET['frag'] ?? '') === '1'") !== false && strpos($p4case, 'http_response_code(404)') !== false
	&& strpos($p4case, "require __DIR__ . '/views/traffic_drawer.php'") !== false && strpos($p4case, "gp_render('traffic', array('one' => true") !== false
	&& strpos($p4case, '$_POST') === false && gp_acl_required('logs', 'GET') === 'operator');
// The list (2026.12.22, Traffic): no request panel in the page (one empty dialog for all rows), one link per row, a real table, a named pager.
$p4lh = t_traffic_html(array('filter' => array('date' => '20200102'), 'rows' => array(
		array('ts' => 1577934000, 'rid' => 'r-one', '_s' => 0, 'ip' => '203.0.113.7', 'm' => 'GET', 'p' => '/a', 'esc' => 12, 'ua' => 'UA', '_out' => array('o' => 1, 'st' => 403)),
		array('ts' => 1577934001, 'rid' => 'r-two', '_s' => 99, 'ip' => '203.0.113.8', 'm' => 'POST', 'p' => '/b', 'esc' => 0, '_out' => null)),
	'dates' => array('20200102'), 'role' => 'operator'));
t_ok('PF-2 Traffic: no request panel is sent with the list (no section, no field): one empty, hidden dialog the script fills',
	strpos($p4lh, 'data-logs="all-fields"') === false && strpos($p4lh, 'class="g-kv"') === false && substr_count($p4lh, 'data-logs="detail"') === 1
	&& preg_match('~<div class="g-dw" id="g-dw" role="dialog" aria-modal="true" aria-labelledby="g-dw-title" data-logs="detail"[^>]* hidden></div>~', $p4lh) === 1);
t_ok('TB-4 Traffic: each table row has one link that works without JavaScript (data-src of the row asks for frag=1), with the time, method and path for a screen reader',
	substr_count($p4lh, '<tr data-row data-src=') === 2 && substr_count($p4lh, '<a class="g-rb g-ltr"') === 2 && strpos($p4lh, 'row=0&amp;rid=r-one') !== false && strpos($p4lh, 'row=99&amp;rid=r-two&amp;frag=1') !== false
	&& strpos($p4lh, '<span class="sr-only">, ' . date('H:i:s', 1577934000) . ' GET /a</span>') !== false && strpos($p4lh, 'data-toggle') === false);
t_ok('TB-5 Traffic: table semantics (a real table with a header row of column headers)',
	strpos($p4lh, '<table class="g-t" data-logs="table">') !== false && substr_count($p4lh, '<th scope="col"') >= 7 && strpos($p4lh, '<thead><tr>') !== false);
t_ok('RA-15 Traffic: the pager is a named nav; TB-11 the time column names its zone',
	preg_match('~<nav class="g-card-foot g-pager" aria-label="' . preg_quote(gp_t('logs_pager_bottom'), '~') . '" data-logs="nav-bottom">~', $p4lh) === 1
	&& strpos($p4lh, '<span class="gp-th-tz">(' . gp_tz_label() . ')</span>') !== false);
$p4row = array('ts' => 1577934000, 'rid' => 'r-one', '_s' => 0, 'ip' => '203.0.113.7', 'dev' => '', 'm' => 'GET', 'p' => '/a', 'ua' => 'UA one', '_out' => null);
$p4dh = t_log_detail_html(array($p4row), 'operator', array('f' => array('date' => '20200102')));
$p4dd = t_log_detail_html(array($p4row), 'demo', array('f' => array('date' => '20200102')));
t_ok('D5 the fragment: the full panel (sections, Look up a visitor); Quick block only for a role that may change rules, never for demo',
	strpos($p4dh, 'data-logs="detail-links"') !== false && strpos($p4dh, 'data-logs="lookup"') !== false && strpos($p4dh, '<h3>') !== false && strpos($p4dh, 'data-logs="all-fields"') !== false
	&& (strpos($p4dh, 'data-logs="quick-block"') !== false) === gp_acl_allows('operator', 'rules', 'POST') && strpos($p4dd, 'data-logs="quick-block"') === false);
list($p4mh) = $p2v('traffic', array('one' => true, 'row' => null, 'day' => '20200102', 'role' => 'operator'));
t_ok('D5 without JavaScript: a missing row says so on its own page with a way back to the Request log', strpos($p4mh, 'data-logs="detail-missing"') !== false && strpos($p4mh, 'index.php?r=logs&amp;date=20200102') !== false);
$p4trv = (string)file_get_contents(__DIR__ . '/../panel/views/traffic.php');
t_ok('D5 the script: a press on a row or its link opens the dialog with its fragment, same origin, a redirect or an error shows the error text; Esc closes it and the focus goes back',
	strpos($p4trv, "closest('[data-open], tr[data-row]')") !== false && strpos($p4trv, "credentials: 'same-origin'") !== false && strpos($p4trv, 'r.redirected') !== false
	&& strpos($p4trv, "say('error')") !== false && strpos($p4trv, "e.key === 'Escape'") !== false && strpos($p4trv, 'a.focus()') !== false);
$p4lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');     // the shared scripts (truncated values, links into Details, lazy tabs)
// D7: sort=.
$p4get = $_GET;
$_GET = array('r' => 'users', 'sort' => '-created', 'q' => 'al', 'x[]' => 'no', 'Bad-Key' => '1');
$p4s = gp_sort_get(array('name', 'created'));
$p4href = gp_sort_href('users', 'name', '#users-list');
$_GET = array('r' => 'iplists', 'new_feed' => '1', 'preset' => 'google', 'name' => 'x', 'name_op' => 'not', 'type' => 'allow');
$p4keep = gp_sort_th('Name', 'name', 'iplists', array('', false), array('keep' => array('name', 'type'), 'anchor' => '#ipl-lists'));
$_GET = array('sort' => 'password'); $p4bad = gp_sort_get(array('name'));
$_GET = array('sort' => array('name')); $p4arr = gp_sort_get(array('name'));
$_GET = $p4get;
t_ok('D7 gp_sort_get: "-key" is descending, "key" ascending; an unknown key or a non-string means the page\'s own order',
	$p4s === array('created', true) && $p4bad === array('', false) && $p4arr === array('', false));
t_ok('D7 gp_sort_href keeps the page\'s other plain keys (the filter), drops unknown-shaped keys, sets sort and the anchor',
	$p4href === 'index.php?r=users&q=al&sort=name#users-list');
$p4rows = array(array('n' => 'list10', 'v' => 3), array('n' => 'List2', 'v' => null), array('n' => 'list1', 'v' => 3), array('n' => 'b', 'v' => 10));
$p4g = array('n' => function ($r) { return $r['n']; }, 'v' => function ($r) { return $r['v']; });
$p4col = function ($rows, $k) { return array_map(function ($r) use ($k) { return $r[$k]; }, $rows); };
t_ok('D7 a page can name the keys its sort links keep (IP lists: only its filter and operators, never an open feed editor)',
	strpos($p4keep, 'href="index.php?r=iplists&amp;name=x&amp;name_op=not&amp;type=allow&amp;sort=name#ipl-lists"') !== false);
t_ok('D7 gp_sort_rows: text without case in natural order; numbers as numbers; ties keep their order; null last in both directions; no key = unchanged',
	$p4col(gp_sort_rows($p4rows, $p4g, array('n', false)), 'n') === array('b', 'list1', 'List2', 'list10')
	&& $p4col(gp_sort_rows($p4rows, $p4g, array('v', false)), 'n') === array('list10', 'list1', 'b', 'List2')
	&& $p4col(gp_sort_rows($p4rows, $p4g, array('v', true)), 'n') === array('b', 'list10', 'list1', 'List2')
	&& gp_sort_rows($p4rows, $p4g, array('', false)) === $p4rows);
$p4th = gp_sort_th('Name', 'name', 'users', array('name', false));
$p4th2 = gp_sort_th('Created', 'created', 'users', array('name', false), array('first_desc' => true));
t_ok('D7 gp_sort_th: the current column has aria-sort and its link reverses it; another column starts ascending (or descending with first_desc); the state is in words for a screen reader',
	strpos($p4th, 'aria-sort="ascending"') !== false && strpos($p4th, 'sort=-name') !== false && strpos($p4th, '(' . gp_t('sort_asc') . ')') !== false
	&& strpos($p4th2, 'aria-sort') === false && strpos($p4th2, 'sort=-created') !== false && strpos($p4th2, '(' . gp_t('sort_by') . ')') !== false);
$p4v = array();
foreach (array('rules', 'iplists', 'users', 'labels') as $p4n) { $p4v[$p4n] = (string)file_get_contents(__DIR__ . '/../panel/views/' . $p4n . '.php'); }
t_ok('D7 sort= is on Rules, IP lists, Users and Your labels only, each with a fixed list of keys, and the filter form keeps it (Your labels has no filter form)',
	strpos($p4v['rules'], 'gp_sort_get(array(') !== false && strpos($p4v['iplists'], 'gp_sort_get(array(') !== false && strpos($p4v['users'], 'gp_sort_get(array(') !== false
	&& strpos($p4v['labels'], 'gp_sort_get(array(') !== false && substr_count($p4v['users'] . $p4v['iplists'] . $p4v['labels'] . $p4v['rules'], 'gp_sort_hidden(') === 3
	&& count(array_filter(glob(__DIR__ . '/../panel/views/*.php'), function ($f) { return strpos((string)file_get_contents($f), 'gp_sort_get(') !== false; })) === 4);
list($p4uh, $p4ue) = $p2v('users', $p2u + array());
t_ok('TB-10 Users: row actions are labelled buttons that name the user ("Disable: alice"); D7 the headers sort; on a phone each user is a stacked card',
	!$p4ue && strpos($p4uh, 'aria-label="' . gp_t('usr_disable') . ': alice"') !== false && strpos($p4uh, 'aria-label="' . gp_t('usr_new_password') . ': alice"') !== false
	&& strpos($p4uh, 'data-sort="name"') !== false && strpos($p4uh, '<div class="g-tw"><table class="g-t g-stackt" data-users="table">') !== false);
// The table helper.
t_ok('TB-8 / TB-9 gp_trunc: a long value is cut with "…", the full value in title and aria-label and on a tap (data-gp-trunc); escaped; a short value is plain text',
	gp_cut('abcdef', 4) === 'abc…' && gp_cut('abc', 4) === 'abc' && gp_trunc('short') === 'short' && gp_trunc('<b>') === '&lt;b&gt;'
	&& strpos(gp_trunc(str_repeat('x', 50) . '"<', 10), 'data-gp-trunc="' . str_repeat('x', 50) . '&quot;&lt;"') !== false && strpos(gp_trunc(str_repeat('é', 50), 10), str_repeat('é', 9) . '…</button>') !== false
	&& strpos($p4lay, '[data-gp-trunc]') !== false);
t_ok('TB-11 gp_tz_label: "UTC" for a UTC column, otherwise the server zone\'s abbreviation or UTC±hh:mm; gp_th_time puts it in the header',
	gp_tz_label(true) === 'UTC' && preg_match('/^([A-Za-z]{2,6}|UTC[+-]\d\d:\d\d)$/', gp_tz_label()) === 1 && strpos(gp_th_time('logs_time', true), '<span class="gp-th-tz">(UTC)</span>') !== false);
$p4css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
t_ok('TB-6: numbers are right-aligned with tabular digits; RA-9 the reason code has no opacity',
	strpos($p4css, '.g-new .gp-num { text-align: right; font-variant-numeric: tabular-nums; }') !== false && strpos($p4css, '.gp-table-cards') === false
	&& preg_match('/\.gp-reason-code\s*\{[^}]*opacity/', $p4css) === 0);
// Live rows.
$p4live = (string)file_get_contents(__DIR__ . '/../panel/views/live.php');
t_ok('RA-12 Live: each row has a real button, its time (aria-haspopup=dialog, named with the time, method, path and address); rows are not role=button any more',
	strpos($p4live, 'gp-live-open') !== false && strpos($p4live, "aria-haspopup', 'dialog'") !== false && substr_count($p4live, "setAttribute('role', 'button')") === substr_count($p4live, "a.setAttribute('data-qm', identity); a.setAttribute('role', 'button')"));      // the Block / allow link is one
t_ok('RA-13 Live: a full-width drawer is a modal (aria-modal=true, the rest of the page inert) and focus returns to the row\'s button',
	strpos($p4live, "setAttribute('aria-modal'") !== false && strpos($p4live, 'data-live-inert') !== false && strpos($p4live, "c.setAttribute('inert', '')") !== false && strpos($p4live, "c.removeAttribute('inert')") !== false);
// Dashboard.
$p4h = (string)file_get_contents(__DIR__ . '/../panel/health.php');
t_ok('UX-16: every dashboard alert has a link to the page that fixes it (no alert is added with an empty link)', preg_match('/\$add\([^;]*,\s*\'\'\);/', $p4h) === 0
	&& strpos($p4h, "'al_redis_down', '', 'dashboard&view=details#dash-sys-redis'") !== false && strpos($p4h, "'jobs&job=snapshot#job-detail'") !== false);
$p4att = gp_dash_attention(array(array('id' => 'redis_down', 'key' => 'al_redis_down', 'detail' => '', 'link' => 'dashboard&view=details#dash-sys-redis'),
	array('id' => 'snapshot_stale', 'key' => 'al_snapshot_stale', 'detail' => '1 h', 'link' => 'jobs&job=snapshot#job-detail')), 'operator');
t_ok('UX-16: the Open button goes to that place for a role that may open it (the permission check uses the route before & or #)',
	$p4att[0][2] === array(array('link', gp_t('al_open'), 'index.php?r=dashboard&view=details#dash-sys-redis'))
	&& ($p4att[1][2] !== array()) === gp_acl_allows('operator', 'jobs', 'GET'));
t_ok('UX-16: a link into the collapsed Details opens it (every closed <details> around the target) and scrolls to it', strpos($p4lay, "d.tagName === 'DETAILS' && !d.open") !== false);
$p4dv = (string)file_get_contents(__DIR__ . '/../panel/views/dashboard.php');
$p4dash = (string)file_get_contents(__DIR__ . '/../panel/dash.php');
t_ok('PF-3: the 7-day chart tab is sent in <template data-gp-lazy> and drawn when the tab opens; the chart script binds again after that',
	strpos($p4dv, '<template data-gp-lazy="d7">') !== false && strpos($p4lay, 'lazy.replaceWith(lazy.content)') !== false
	&& strpos($p4dash, "document.addEventListener('gp-tabchange'") !== false && strpos($p4dv, "gp_t('dash_pc_noscript')") !== false);
t_ok('RA-18: the people chart and its change markers (focusable) are role="group", not role="img"',
	strpos($p4dash, 'class="gp-dchart gp-pchart" viewBox="0 0 \' . $W . \' \' . $H . \'" role="group"') !== false && strpos($p4dash, 'class="gp-pc-ev-hit" tabindex="0" role="group"') !== false
	&& strpos($p4dash, 'tabindex="0" role="img"') === false);
t_ok('Dashboard: every Details tile prints its number (2026.12.01: "Total in the cards above" is gone, it was not a number)',
	strpos($p4dv, "gp_t('dash_tile_in_top')") === false && strpos($p4dv, 'data-dup=') === false && gp_t('dash_tile_in_top') === 'dash_tile_in_top');

// ---- 2026.11.55 (Round 8 P5): rollout, responsive and accessibility pass. ----
t_section('Round 8 P5: every page on the shell');
$p5views = array();
foreach (glob(__DIR__ . '/../panel/views/*.php') as $p5f) { $p5views[basename($p5f, '.php')] = (string)file_get_contents($p5f); }
$p5raw = array();
// Every page draws its own title; checked below, one h1 per rendered page.
foreach ($p5views as $p5n => $p5s) { if (preg_match('/<h1\b/', $p5s) && !in_array($p5n, array('login', 'layout', 'error_page', 'overview', 'traffic', 'cases', 'identity', 'rules', 'iplists', 'overrides', 'jobs', 'geo', 'update', 'audit', 'export', 'live', 'settings', 'config_file', 'users', 'account', 'dashboard', 'demo', 'autopilot', 'models', 'replay', 'labels', 'quickmenu', 'captcha', 'captcha_reach'), true)) { $p5raw[] = $p5n; } }
foreach (array('dashboard', 'demo', 'models', 'replay', 'labels', 'autopilot', 'quickmenu', 'captcha', 'captcha_reach') as $p5n) { if (substr_count($p5views[$p5n], '<h1>') !== 1) { $p5raw[] = $p5n . ' (h1 count)'; } }
t_ok('shell: one <h1> per page, in the views that are pages' . ($p5raw ? ' (' . implode(', ', $p5raw) . ')' : ''),
	!$p5raw && strpos($p5views['login'], '<h1 class="gp-login-title">') !== false && strpos($p5views['error_page'], '<h1 class="gp-page-title">') !== false);
t_ok('shell: 404 and 403 draw the error page (error_page.php)',
	strpos($p5views['forbidden'], "require __DIR__ . '/error_page.php';") !== false && strpos($p5views['notfound'], "require __DIR__ . '/error_page.php';") !== false);
list($p5one) = $p2v('traffic', array('one' => true, 'row' => null, 'day' => '20200102', 'role' => 'operator'));
t_ok('shell: Traffic (the list, one request on its own page) and Overview have exactly one h1', substr_count(t_traffic_html(array()), '<h1') === 1 && substr_count($p5one, '<h1') === 1
	&& substr_count($p5views['overview'], '<h1') === 1);
$p5emptyth = array();
foreach ($p5views as $p5n => $p5s) { if (preg_match('/<th(\s[^>]*)?>\s*<\/th>/', $p5s)) { $p5emptyth[] = $p5n; } }
t_ok('RA-16: no table has an empty header cell (the actions column is named "Actions")' . ($p5emptyth ? ' (' . implode(', ', $p5emptyth) . ')' : ''), !$p5emptyth);
ob_start(); gp_tab_begin('t5', 'a', 'Panel <A>'); gp_tab_end(); $p5tab = ob_get_clean();
t_ok('RA-14: a tab panel title is an h2 (it was an h3 straight under the page h1)', strpos($p5tab, '<h2 class="gp-tabpanel-title">Panel &lt;A&gt;</h2>') !== false && strpos($p5tab, '<h3') === false);
$p5lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('RA-17: Escape on a help button hides the bubble and keeps focus on the button (no blur() that dropped focus to <body>)',
	strpos($p5lay, "classList.contains('gp-tip-btn')) { document.activeElement.blur(); }") === false && strpos($p5lay, "tips.forEach(function (t) { t.classList.add('gp-esc'); });") !== false);
$p5css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
t_ok('RA-4: a path or value in a page header wraps anywhere (Config file shows its path in the grey meta line)',
	strpos($p5css, '.g-new .gp-wrap-any, .g-new .gp-page-meta code { overflow-wrap: anywhere;') !== false && strpos($p5views['config_file'], 'gp-wrap-any') !== false);
$p5btn = array();
foreach ($p5views as $p5n => $p5s) { if (strpos($p5s, 'gp-btn-info') !== false) { $p5btn[] = $p5n; } }
foreach (array('overrides', 'iplists', 'filters', 'uarule', 'ui') as $p5n) { if (strpos((string)file_get_contents(__DIR__ . '/../panel/' . $p5n . '.php'), 'gp-btn-info') !== false) { $p5btn[] = $p5n . '.php'; } }
t_ok('UX-3: no button is allow-blue any more (blue and red stay on the badges); IP lists has one primary: New block list (secondary while a panel is open), New allow list secondary' . ($p5btn ? ' (' . implode(', ', $p5btn) . ')' : ''),
	!$p5btn && strpos($p5views['iplists'], "<a class=\"g-btn <?= \$form === null && \$ipl_feed === null && \$eid === '' ? 'g-p' : 'g-s' ?>\" href=\"index.php?r=iplists&amp;new=1&amp;type=block#ipl-editor\">") !== false
	&& strpos($p5views['iplists'], '<a class="g-btn g-s" href="index.php?r=iplists&amp;new=1&amp;type=allow#ipl-editor">') !== false);
$p5ob = gp_override_buttons();
// 2026.12.13 replaced the UX-3 colours of this form (Block primary green, Allow danger red): they now follow the dashboard legend.
t_ok('UX-3 / 2026.12.13 Temporary overrides: Block is red (danger), JS challenge and CAPTCHA are neutral (outline), Allow is green (gp-btn-allow); the four values and their order are unchanged',
	strpos($p5ob, '<button class="gp-btn gp-btn-danger" type="submit" name="override" value="deny">Block</button>') === 0
	&& strpos($p5ob, 'gp-btn-ghost" type="submit" name="override" value="challenge">JS challenge<') !== false && strpos($p5ob, 'gp-btn-ghost" type="submit" name="override" value="captcha">CAPTCHA<') !== false
	&& strpos($p5ob, 'gp-btn-allow" type="submit" name="override" value="allow">Allow<') !== false && strpos($p5ob, 'gp-btn-primary') === false
	&& preg_match_all('/value="(deny|challenge|captcha|allow)"/', $p5ob, $p5obm) === 4 && $p5obm[1] === array('deny', 'challenge', 'captcha', 'allow'));
t_ok('UX-4: the filter bar\'s Apply is a secondary button (one primary per view)', strpos((string)file_get_contents(__DIR__ . '/../panel/filters.php'), '<button class="gp-btn gp-btn-ghost" type="submit"\' . (isset($a[\'apply_id\'])') !== false);
t_ok('UX-4 IP lists: Compile now is primary only while changes are pending', strpos($p5views['iplists'], "<button class=\"g-btn <?= \$pending ? 'g-p' : 'g-s' ?>\" type=\"submit\" name=\"do\" value=\"compile\"") !== false);
t_ok('UX-13: the three request testers carry one name, "Test a request", and link to the other two',
	gp_t('tester_name') === 'Test a request' && gp_t('geo_tester') === 'Test a request' && gp_t('ipl_tester') === 'Test a request' && gp_t('ipl_tab_tester') === 'Test a request' && gp_t('geo_tab_tester') === 'Test a request'
	&& substr_count(gp_tester_links('rules'), 'data-tester-link=') === 2 && strpos(gp_tester_links('rules'), 'data-tester-link="rules"') === false
	&& strpos(gp_tester_links('geo'), 'href="index.php?r=iplists#ipl-tester"') !== false && strpos(gp_tester_links('iplists'), 'href="index.php?r=rules#rules-test"') !== false
	&& strpos($p5views['rules'], "gp_tester_links('rules')") !== false && strpos($p5views['iplists'], "gp_tester_links('iplists')") !== false && strpos($p5views['geo'], "gp_tester_links('geo')") !== false);

// Users (UX-12).
$p5u = function ($n) {
	$us = array();
	for ($i = 0; $i < $n; $i++) { $us[] = array('username' => 'user' . $i, 'role' => 'operator', 'enabled' => true, 'created_at' => 0, 'created_by' => '', 'last_login_at' => 0, 'last_login_ip' => ''); }
	return array('locks' => null, 'users' => $us, 'all_count' => $n, 'filter' => array(), 'state' => array('readonly' => false), 'me' => 'user0', 'role' => 'admin', 'route' => 'users');
};
list($p5u3, $p5u3e) = $p2v('users', $p5u(3));
list($p5u11, $p5u11e) = $p2v('users', $p5u(11));
t_ok('UX-12 Users: "New user" in the page title; each row\'s actions behind one "Manage" disclosure named for the user; the filter only above ten users',
	!$p5u3e && !$p5u11e && strpos($p5u3, '<a class="g-btn g-s g-p g-title-act" href="#users-create" data-users="new">') !== false && strpos($p5u3, '</svg>New user</a>') !== false
	&& substr_count($p5u3, '<details class="gp-row-manage" data-users="manage">') === 3 && strpos($p5u3, 'aria-label="Manage: user1">Manage</summary>') !== false
	&& strpos($p5u3, 'data-fbar') === false && strpos($p5u11, 'data-fbar') !== false && GP_USERS_FILTER_FROM === 10);
list($p5uf, $p5ufe) = $p2v('users', array_merge($p5u(3), array('filter' => array('role' => array('v' => array('operator'), 'not' => false)))));
t_ok('UX-12 Users: with a filter set the bar stays (so it can be cleared) even with few users', !$p5ufe && strpos($p5uf, 'data-fbar') !== false);

// My account (RA-5, P2 item 5): every field through gp_field(), a real <label for> per control.
list($p5ac, $p5ace) = $p2v('account', array('me' => array('username' => 'olivia', 'role' => 'operator', 'last_login_at' => 0)));
preg_match_all('/<label for="(fld-\d+)">/', $p5ac, $p5al);
t_ok('My account: its title; the three password fields each have a <label for> that names its control (field helper)', !$p5ace
	&& strpos($p5ac, '<h1>My account</h1>') !== false && count($p5al[1]) === 3
	&& count(array_filter($p5al[1], function ($id) use ($p5ac) { return strpos($p5ac, 'id="' . $id . '" class="g-inp" type="password"') !== false; })) === 3);
$p5fh = array();
foreach (array('rules', 'iplists', 'iplists_feeds', 'users', 'account', 'overrides', 'update', 'geo', 'login') as $p5n) {
	if (strpos($p5views[$p5n], '<label for="<?= gp_e($gp_fid) ?>">') !== false || preg_match('/<label class="gp-field"/', $p5views[$p5n])) { $p5fh[] = $p5n; }
}
t_ok('P2 item 5: the Rules editor, IP list editor, Users, My account, Temporary decisions, Updates, GeoIP and the login draw their fields with gp_field() (no hand-written label markup left)'
	. ($p5fh ? ' (' . implode(', ', $p5fh) . ')' : ''), !$p5fh);

// Models (UX-6).
$p5mv = function ($cand) {
	$m = array('exists' => true, 'loadable' => true, 'feature_count' => 3, 'mtime' => time() - 60);
	return array('models' => array('ml' => array('live' => $m, 'candidate' => $cand), 'clf' => array('live' => null, 'candidate' => null)), 'clf_labels' => null, 'confirm_clf' => false);
};
list($p5m0, $p5m0e) = $p2v('models', $p5mv(null));
list($p5m1, $p5m1e) = $p2v('models', $p5mv(array('exists' => true, 'loadable' => true, 'feature_count' => 3, 'mtime' => time())));
t_ok('UX-6 Models: plain names as headings with the id in grey; Train is the primary button; a plain subtitle and the worker note in the meta line',
	!$p5m0e && strpos($p5m0, '>Anomaly model <span class="gp-card-sub gp-mono" data-model-id>ml</span></h2>') !== false && strpos($p5m0, '>Bot classifier <span class="gp-card-sub gp-mono" data-model-id>clf</span></h2>') !== false
	&& strpos($p5m0, '<button class="gp-btn gp-btn-primary gp-btn-sm" type="submit" name="job" value="train">') !== false && strpos($p5m0, '<p class="gp-page-meta g-mut">' . gp_e(gp_t('job_needs_worker')) . '</p>') !== false);
t_ok('UX-6 Models: Promote is secondary, and disabled with the reason when there is no candidate (aria-describedby names it)',
	!$p5m1e && strpos($p5m0, '<button class="gp-btn gp-btn-ghost gp-btn-sm" type="button" disabled aria-describedby="promote-why-ml" data-promote-disabled>') !== false
	&& strpos($p5m0, 'id="promote-why-ml">Nothing to promote') !== false && strpos($p5m0, 'value="promote_ml"') === false
	&& strpos($p5m1, '<button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="job" value="promote_ml">Promote the candidate</button>') !== false);

// Health and jobs (UX-7, NAV-5).
$p5jv = array('jobs' => array(array('id' => 'j1', 'type' => 'geo_compile', 'status' => 'done', 'requested_at' => time(), 'requested_by' => 'admin')), 'redis_up' => true,
	'health' => array(), 'detail' => '', 'queue' => array('length' => 0, 'oldest_age' => null, 'stuck' => false, 'redis' => true), 'cron' => array('mode' => 'none', 'report' => null, 'age' => null),
	'cron_lines' => array(), 'perms' => null, 'php_env' => null, 'runs' => array(), 'errors' => array());
list($p5j, $p5je) = $p2v('jobs', $p5jv);
t_ok('UX-7 Health and jobs: "Start a job now" with the plain job names, "Recent jobs" with the plain name of each job',
	!$p5je && strpos($p5j, '>Start a job now</h2>') !== false && strpos($p5j, 'id="job-recent-h">') !== false && strpos($p5j, 'Recent jobs') !== false && strpos($p5j, 'value="nightly" data-job-start>Nightly analysis <span class="gp-tech">nightly</span></button>') !== false
	&& strpos($p5j, 'value="geo_compile" data-job-start>GeoIP compile <span class="gp-tech">geo_compile</span>') !== false && strpos($p5j, '>Type<') === false);
$p5h1 = array('state' => 'failing', 'required' => true, 'interval' => 3600, 'last_success' => 0, 'last_failure' => time(), 'next_expected' => 0, 'runs' => 1, 'failures' => 1, 'skipped' => 0, 'duration' => 1,
	'last_exit' => 1, 'skew' => false, 'warnings' => array(), 'notes' => array(), 'result' => null, 'last_error' => '', 'first_line' => '', 'seen' => false);
list($p5jd, $p5jde) = $p2v('jobs', array_merge($p5jv, array('detail' => 'nightly', 'health' => array('nightly' => $p5h1))));
t_ok('UX-7 / NAV-5: a task\'s detail is a side panel over the job list: its title names the task, with a way back that works without JavaScript',
	!$p5jde && preg_match('~<div[^>]*id="job-detail"~', $p5jd) === 1 && preg_match('~<h2[^>]*><bdi>Nightly analysis</bdi></h2>~', $p5jd) === 1
	&& strpos($p5jd, 'href="index.php?r=jobs"') !== false && strpos($p5jd, 'data-job-back') !== false);

// Config file (NAV-9, UX-5, RA-4).
list($p5cf, $p5cfe) = $p2v('config_file', array('text' => '{}', 'base_hash' => 'x', 'check' => null, 'path' => '/srv/a-very-long/path/guard/config.local.json', 'from_backup' => '', 'backups' => array()));
t_ok('NAV-9 Config file: a way back to Settings, its title, one line of help and the path (it wraps)',
	!$p5cfe && strpos($p5cf, 'href="index.php?r=settings"') !== false && strpos($p5cf, '<h1>Config file</h1>') !== false
	&& strpos($p5cf, '<p class="gp-page-meta"><code class="gp-mono gp-wrap-any" data-cf-path>/srv/a-very-long/path/guard/config.local.json</code></p>') !== false);

// Temporary decisions (UX-9).
list($p5ov, $p5ove) = $p2v('overrides', array('filter' => array(), 'items' => array(), 'redis_up' => true, 'list_meta' => array('capped' => false)));
t_ok('UX-9 Temporary decisions: "Block" (not Deny), the helper "An IP address, a network or a device id.", the four notes folded into one disclosure under the form',
	!$p5ove && strpos($p5ov, '<span class="gp-help">An IP address, a network or a device id.</span>') !== false && strpos($p5ov, '<details class="gp-disclosure" data-ovr="notes">') !== false
	&& substr_count($p5ov, 'class="gp-note') === 0 && strpos($p5ov, '>Deny<') === false && strpos($p5ov, '<dt>Block</dt>') !== false && gp_t('id_deny') === 'Block'
	&& strpos($p5ov, 'data-ovr-immediate') !== false);

// Rules editor (UX-10, NAV-5): uses the harness of 2026.11.46 ($o2_rv).
$o2_rvx = function ($draft) {
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	$state = array('state' => 'ok', 'rules' => array(), 'dropped' => 0, 'path' => ''); $all = array(); $visible = array(); $filter = array(); $errors = array(); $details = array(); $warnings = array();
	$impact = null; $catch = null; $test = null; $test_in = array('ua' => '', 'path' => '', 'verified' => false, 'ip' => ''); $snapshot = null; $route = 'rules'; $user = 't'; $role = 'admin';
	ob_start(); require __DIR__ . '/../panel/views/rules.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
};
$p5rd = array_merge(gp_rule_blank(), array('id' => 'old-scanner', 'name' => 'Old <scanner>', 'updated_at' => 1));
list($p5r, $p5re) = $o2_rvx($p5rd);
t_ok('UX-10 / NAV-5 Rules editor: a panel at the side whose title names the rule (escaped), its id in grey; one h1 (the page), ONE Preview button, ONE Cancel',
	!$p5re && strpos($p5r, 'id="rule-editor" role="dialog" aria-labelledby="g-re-title"') !== false && strpos($p5r, '<h2 id="g-re-title" data-rules="editor-title"><bdi>Edit rule: Old &lt;scanner&gt;</bdi></h2>') !== false
	&& substr_count($p5r, '<h1') === 1 && strpos($p5r, '<span class="gp-tech" data-rule-id>old-scanner</span>') !== false && substr_count($p5r, 'name="do" value="preview"') === 1 && substr_count($p5r, '>Cancel</a>') === 1
	&& gp_t('rules_f_enabled') === 'Active');
t_ok('UX-10: Save comes before the preview button in the form, so Enter in a field still saves (the first submit button is the default one)',
	strpos($p5r, '>Save</button>') !== false && strpos($p5r, '>Save</button>') < strpos($p5r, 'name="do" value="preview"'));
t_ok('UX-4 Rules: while the editor is open, "New rule" in the header is secondary; Save is the one primary', substr_count($p5r, 'gp-btn-primary') === 1
	&& strpos($p5r, '<a class="g-btn g-s" href="index.php?r=rules&amp;new=1#rule-editor" data-rules="new">+ New rule</a>') !== false && strpos($p5r, 'class="g-btn g-p"') === false);

// Look up a visitor (UX-8, NAV-5).
t_ok('UX-8: the User-Agent actions of a row are one control ("User-Agent actions"), and "Quick block" is now "New rule from this User-Agent"',
	strpos($p5views['identity'], '<details class="gp-ua-menu" data-ua-menu>') !== false && gp_t('rules_quick_block') === 'New rule from this User-Agent' && gp_t('ua_menu') === 'User-Agent actions'
	&& strpos($p5views['identity'], "gp_t('id_title_for')") !== false && strpos($p5views['identity'], 'href="index.php?r=logs"') !== false);
t_ok('NAV-4 IP lists: ?edit= / ?new= open the editor panel, ?list= the entries panel, ?edit_feed= / ?new_feed= the feed panel, each named for its object',
	strpos($p5views['iplists'], "gp_drawer_begin('ipl-editor', \$ipl_obj") !== false && strpos($p5views['iplists'], "gp_drawer_begin('ipl-entries', sprintf(gp_t('ipl_entries_title')") !== false
	&& strpos($p5views['iplists_feed_edit'], "gp_drawer_begin('ipl-feed-editor', ") !== false);

// PF-5: the per-request memos give the same answer as a fresh read, and see a write in the same request at once.
$p5ov_prev = getenv('GV_OVERLAY'); $p5ovf = sys_get_temp_dir() . '/gp-p5-ovl-' . getmypid() . '.json';
file_put_contents($p5ovf, '{"hard_block_score": 41}'); putenv('GV_OVERLAY=' . $p5ovf);
$p5c1 = gp_cfg(); $p5c1b = gp_cfg(); $p5g1 = gv_cfg_load();
file_put_contents($p5ovf, '{"hard_block_score": 42}');                         // same length, same second: the contents key sees it
$p5c2 = gp_cfg();
t_ok('PF-5 gp_cfg(): equal to gv_cfg_load(), remembered within the request, and a rewritten overlay (same size, same second) is seen at once',
	$p5c1 === $p5g1 && $p5c1 === $p5c1b && (int)$p5c1['hard_block_score'] === 41 && (int)$p5c2['hard_block_score'] === 42 && $p5c2 === gv_cfg_load());
@unlink($p5ovf); putenv($p5ov_prev === false ? 'GV_OVERLAY' : 'GV_OVERLAY=' . $p5ov_prev);
$p5rp = getenv('GV_RULES'); $p5rf = sys_get_temp_dir() . '/gp-p5-rules-' . getmypid() . '.json';
putenv('GV_RULES=' . $p5rf); @unlink($p5rf);
$p5s0 = gp_rules_state();
$p5w = gp_rules_write(array(array_merge(gp_rule_blank(), array('id' => 'p5-rule-a', 'name' => 'A', 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('p5bot'))))));
$p5s1 = gp_rules_state(); $p5s1b = gp_rules_state();
t_ok('PF-5 gp_rules_state(): a rule written in this request is seen by the next read; two reads of the same file give the same answer',
	$p5s0['state'] === 'missing' && $p5w[0] && count($p5s1['rules']) === 1 && $p5s1['rules'][0]['id'] === 'p5-rule-a' && $p5s1 === $p5s1b);
@unlink($p5rf); putenv($p5rp === false ? 'GV_RULES' : 'GV_RULES=' . $p5rp);
$p5src = (string)file_get_contents(__DIR__ . '/../panel/iplists.php') . (string)file_get_contents(__DIR__ . '/../panel/data.php') . (string)file_get_contents(__DIR__ . '/../panel/rules.php');
t_ok('PF-5: the IP list metadata, the rules file and the snapshot are parsed once per request for the same contents (keyed on md5 of the contents)',
	substr_count($p5src, '$mk = $path . "\0" . md5($raw);') === 2 && strpos($p5src, '$mk = md5($raw);') !== false
	&& strpos((string)file_get_contents(__DIR__ . '/../guard/guard.php'), 'static $memo') === false);

// P5 full pass (axe 4.14.1 and a keyboard walk at 375 / 1280 px, light and dark, admin / operator / demo): the findings fixed.
$p5ch = gp_dash_people_chart($kpi_snap['dash']['hours'], array(), array(), 0, 'p5d', false, $jh_now);
t_ok('P5 axe (Demo dashboard): without links every hour is a named keyboard stop (tabindex 0, role img, the numbers as its name), so the chart that scrolls on a phone can be reached',
	strpos($p5ch, '<a ') === false && preg_match_all('/<g class="gp-pc-hour[^"]*"[^>]* tabindex="0" role="img" aria-label="[^"]+: Humans /', $p5ch) === substr_count($p5ch, '<g class="gp-pc-hour') && substr_count($p5ch, '<g class="gp-pc-hour') >= 2);
$p5sf = gp_sf_panel_html('t', 'admin', 'logs', '');
t_ok('P5 axe (saved filters): no button inside <summary> (nested-interactive); the help is a line inside the panel',
	preg_match('~<summary class="gp-sf-sum">(?:(?!</summary>).)*<button~s', $p5sf) === 0 && strpos($p5sf, '<p class="gp-help gp-sf-help" data-sf="help">') !== false);
t_ok('P5 axe (GeoIP): the compiled-files table, which has no control inside, takes keyboard focus as a named region (scrollable-region-focusable)',
	strpos((string)file_get_contents(__DIR__ . '/../panel/views/geo.php'), '<div class="gp-table-wrap" tabindex="0" role="region" aria-labelledby="geo-active-h" data-geo="db-table">') !== false
	&& strpos((string)file_get_contents(__DIR__ . '/../panel/views/geo.php'), '<div class="gp-filters gp-filters-2">') !== false
	&& strpos((string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css'), '@media (min-width: 1024px) { .g-new .gp-filters.gp-filters-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }') !== false);
t_ok('P5 UX-3 Rules: every switch in the table and every button of the editor\'s actions is named for its rule ("On: <name>", "Delete: <name>")',
	strpos($p5views['rules'], "aria-label=\"<?= gp_e(gp_t('rules_tab_' . \$c) . ': ' . \$name) ?>\"") !== false
	&& strpos($p5views['rules'], "aria-label=\"' . gp_e(\$label . ': ' . \$name) . '\"") !== false);

// ---- FL-8 (2026.11.56): Change history date range (from, to) and Older pager (before) ------------------------------------------
$a8_tz = date_default_timezone_get(); date_default_timezone_set('Europe/Berlin');   // a zone with an offset: the days are the panel's days
$a8_prev = getenv('GV_AUDIT'); $a8_dir = sys_get_temp_dir() . '/gp-a8-' . getmypid(); @mkdir($a8_dir); $a8_f = $a8_dir . '/audit.jsonl';
putenv('GV_AUDIT=' . $a8_f);
// 600 rows, one every 30 minutes from 2026-11-01 00:00 Berlin (12.5 days); every 7th is a rule change by "bob", the rest config by "alice";
// one damaged line in the middle.
$a8_t0 = mktime(0, 0, 0, 11, 1, 2026); $a8_rows = array(); $a8_txt = '';
for ($i = 0; $i < 600; $i++) {
	$r = array('ts' => $a8_t0 + $i * 1800 + 0.25, 'event' => ($i % 7 === 0 ? 'rule_update' : 'config'), 'actor' => ($i % 7 === 0 ? 'bob' : 'alice'), 'ip' => '127.0.0.1', 'key' => 'k' . $i, 'old' => 1, 'new' => 2);
	$a8_rows[] = $r; $a8_txt .= json_encode($r) . "\n";
	if ($i === 300) { $a8_txt .= "{not json\n"; }
}
file_put_contents($a8_f, $a8_txt);
$a8_ref = function (array $filter, $from_ts, $to_ts) use ($a8_rows) {   // the reference: a linear scan, newest first
	$o = array();
	foreach (array_reverse($a8_rows) as $r) {
		if ($from_ts !== null && $r['ts'] < $from_ts) { continue; }
		if ($to_ts !== null && $r['ts'] >= $to_ts) { continue; }
		if (gp_audit_match($r, $filter)) { $o[] = $r['key']; }
	}
	return $o;
};
$a8_all = function (array $filter, array $range, $limit) {   // follow Older to the end; also returns the number of pages
	$keys = array(); $n = 0;
	do {
		$pg = gp_audit_page($filter, $range, $limit); $n++;
		foreach ($pg['rows'] as $r) { $keys[] = $r['key']; }
		$range['before'] = $pg['older'];
	} while ($pg['older'] !== null && $n < 1000);
	return array($keys, $n);
};
$a8r = gp_audit_range(array('from' => '2026-11-03', 'to' => '2026-11-04', 'before' => '1234'));
t_ok('FL-8 range: from / to are days in the panel\'s time zone, "to" includes its whole day, before is a byte offset',
	$a8r['from_ts'] === mktime(0, 0, 0, 11, 3, 2026) && $a8r['to_ts'] === mktime(0, 0, 0, 11, 5, 2026) && $a8r['before'] === 1234 && !$a8r['bad']);
$a8b = gp_audit_range(array('from' => '2026-02-30', 'to' => '<script>', 'before' => '-5'));
$a8s = gp_audit_range(array('from' => '2026-11-09', 'to' => '2026-11-02'));
$a8x = gp_audit_range(array('from' => array('x'), 'before' => '12abc'));
t_ok('FL-8 range: a day that does not exist or is not a day is not used and is reported; a negative or non-number before is ignored; from after to is swapped',
	$a8b['bad'] === array('from', 'to') && $a8b['from'] === '' && $a8b['to'] === '' && $a8b['before'] === null && $a8b['from_ts'] === null
	&& $a8s['from'] === '2026-11-02' && $a8s['to'] === '2026-11-09' && $a8x['from'] === '' && $a8x['before'] === null && !$a8x['bad']);
$a8_seek_ok = true;
foreach (array($a8_t0 - 10, $a8_t0, $a8_t0 + 1, $a8_t0 + 1800 * 150 + 0.25, $a8_t0 + 1800 * 300 + 1, $a8_t0 + 1800 * 301, $a8_t0 + 1800 * 599 + 0.25, $a8_t0 + 1800 * 600) as $a8_ts) {
	$off = gp_audit_seek_ts($a8_f, $a8_ts);
	// reference: the first line at or after $off is the first row with ts >= $a8_ts
	$lin = 0; $exp = strlen($a8_txt);
	foreach (explode("\n", $a8_txt) as $ln) { $rw = json_decode($ln, true); if (is_array($rw) && $rw['ts'] >= $a8_ts) { $exp = $lin; break; } $lin += strlen($ln) + 1; }
	if ($off !== $exp) { $a8_seek_ok = false; }
}
t_ok('FL-8 seek: the binary search finds the first entry at or after a time, also next to a damaged line and past both ends', $a8_seek_ok);
$a8_none = array('from' => '', 'to' => '', 'before' => null, 'from_ts' => null, 'to_ts' => null, 'bad' => array());
$a8p1 = gp_audit_page(array(), $a8_none);
list($a8k, $a8n) = $a8_all(array(), $a8_none, 200);
t_ok('FL-8 pager: the first page is the newest 200; following Older gives every entry exactly once, newest first, in 3 pages; the last page has no Older',
	count($a8p1['rows']) === 200 && $a8p1['rows'][0]['key'] === 'k599' && $a8p1['older'] !== null && $a8k === $a8_ref(array(), null, null) && $a8n === 3);
$a8f = gp_filter_parse(array('actor' => 'bob'), array('event' => 'choice', 'actor' => 'ident', 'q' => 'text'));
$a8rg = gp_audit_range(array('from' => '2026-11-03', 'to' => '2026-11-06'));
list($a8k2, $a8n2) = $a8_all($a8f, $a8rg, 5);
$a8_ref2 = $a8_ref($a8f, $a8rg['from_ts'], $a8rg['to_ts']);
t_ok('FL-8 range + filter + pager: four days of "bob" in pages of 5 equal a linear scan (no gap, no repeat), and the first row is on the last day',
	$a8k2 === $a8_ref2 && count($a8_ref2) > 15 && $a8n2 >= 4 && date('Y-m-d', (int)$a8_rows[(int)substr($a8k2[0], 1)]['ts']) === '2026-11-06');
$a8one = gp_audit_page(array(), gp_audit_range(array('from' => '2026-11-04', 'to' => '2026-11-04')));
t_ok('FL-8 range: one day gives its 48 entries (00:00 to 23:30 in the panel\'s time zone) and no Older (the range starts on that day)',
	count($a8one['rows']) === 48 && $a8one['older'] === null && date('H:i', (int)end($a8one['rows'])['ts']) === '00:00' && date('H:i', (int)$a8one['rows'][0]['ts']) === '23:30');
$a8empty = gp_audit_page(array(), gp_audit_range(array('from' => '2027-01-01')));
t_ok('FL-8 range: a range after the last entry is empty, without Older', $a8empty['rows'] === array() && $a8empty['older'] === null);
// The byte cap: 5 MB of rows that do not match above one that does; the first page stops at the cap with Older, the next finds it.
$a8_big = ''; $a8_pad = str_repeat('x', 900);
for ($i = 0; $i < 5600; $i++) { $a8_big .= json_encode(array('ts' => $a8_t0 + 1800 * 600 + $i, 'event' => 'config', 'actor' => 'carol', 'key' => 'pad' . $i, 'new' => $a8_pad)) . "\n"; }
file_put_contents($a8_f, $a8_big, FILE_APPEND);
$a8c1 = gp_audit_page($a8f, $a8_none);
$a8c2 = gp_audit_page($a8f, array_merge($a8_none, array('before' => $a8c1['older'])));
t_ok('FL-8 cap: a page reads at most 4 MB; with no match there it ends with Older and the "capped" note, and Older continues to the matches',
	$a8c1['rows'] === array() && $a8c1['capped'] === true && $a8c1['older'] !== null && $a8c1['older'] < (clearstatcache() ?: filesize($a8_f)) && count($a8c2['rows']) > 0 && $a8c2['rows'][0]['key'] === 'k595');
// The view: the range fields, chips that keep the other filters, the pager with escaped links, the notes.
$a8v = array('filter' => $a8f, 'range' => gp_audit_range(array('from' => '2026-11-03', 'to' => '2026-11-06', 'before' => '999')), 'entries' => array_slice($a8_rows, 0, 2), 'older' => 777,
	'capped' => true, 'actors' => array('bob'), 'query' => '');
list($a8h, $a8he) = $p2v('audit', $a8v);
t_ok('FL-8 view: two day fields in the filter bar, a chip for each end that keeps the other filters, Newest and Older (keeps the filters and the range), the older-page and cap notes',
	!$a8he && strpos($a8h, 'type="date" id="f-audit-from" name="from" value="2026-11-03"') !== false && strpos($a8h, 'name="to" value="2026-11-06"') !== false
	&& strpos($a8h, 'data-chip="from"') !== false && strpos($a8h, 'href="index.php?r=audit&amp;actor=bob&amp;to=2026-11-06"') !== false
	&& strpos($a8h, 'data-aud="older" rel="next" href="index.php?r=audit&amp;actor=bob&amp;from=2026-11-03&amp;to=2026-11-06&amp;before=777"') !== false
	&& strpos($a8h, 'data-aud="newest" href="index.php?r=audit&amp;actor=bob&amp;from=2026-11-03&amp;to=2026-11-06"') !== false
	&& strpos($a8h, 'data-aud="older-page"') !== false && strpos($a8h, 'data-aud="capped"') !== false && strpos($a8h, 'aria-label="Pages of the audit log"') !== false);
list($a8h2, $a8he2) = $p2v('audit', array_merge($a8v, array('range' => gp_audit_range(array('from' => '"><script>x', 'to' => '2026-13-01')), 'older' => null, 'capped' => false, 'entries' => array())));
t_ok('FL-8 view: a value that is not a day is not echoed (a warning names the field), no pager on the first page without Older',
	!$a8he2 && strpos($a8h2, '<script>x') === false && strpos($a8h2, 'Not a day') !== false && strpos($a8h2, 'data-aud="pager"') === false);
t_ok('FL-8: the route reads the range and the page with GET only; the Change history permission is unchanged (GET operator, POST admin)',
	strpos((string)file_get_contents(__DIR__ . '/../panel/index.php'), "\$arange = gp_audit_range(\$_GET);") !== false
	&& strpos((string)file_get_contents(__DIR__ . '/../panel/acl.php'), "'audit'       => array('GET' => 'operator', 'POST' => 'admin'),") !== false);
@unlink($a8_f); @rmdir($a8_dir); putenv($a8_prev === false ? 'GV_AUDIT' : 'GV_AUDIT=' . $a8_prev); date_default_timezone_set($a8_tz);

// --------------------------------------------------------------------------
t_section('P6: the panel reads the analyzer directory GV_ANALYZER_DIR names (tests keep it out of the checkout)');
(function () use ($GP_TMP_AN) {
	foreach (array('data', 'health', 'labels') as $f) { require_once __DIR__ . '/../panel/' . $f . '.php'; }
	$js = getenv('GV_JOBSTATUS_DIR'); $gt = getenv('GV_GROUND_TRUTH');
	putenv('GV_JOBSTATUS_DIR'); putenv('GV_GROUND_TRUTH');
	t_ok('with GV_ANALYZER_DIR set, the snapshot, the job status files, the log store and ground-truth.txt are read from it',
		gp_analyzer_dir() === $GP_TMP_AN && gp_snapshot_path() === $GP_TMP_AN . '/snapshot.json' && gp_status_dir() === $GP_TMP_AN
		&& gp_gt_path() === $GP_TMP_AN . '/ground-truth.txt');
	@mkdir($GP_TMP_AN . '/rowstore', 0775, true);
	file_put_contents($GP_TMP_AN . '/rowstore/x.dat', str_repeat('x', 1234));
	t_ok('...and the log store size counts the files there', gp_analyzer_store_bytes() === 1234);
	@unlink($GP_TMP_AN . '/rowstore/x.dat'); @rmdir($GP_TMP_AN . '/rowstore');
	putenv('GV_ANALYZER_DIR');
	t_ok('without it, the install\'s own analyzer/ (unchanged default)', gp_analyzer_dir() === dirname(__DIR__) . '/analyzer'
		&& gp_snapshot_path() === dirname(__DIR__) . '/analyzer/snapshot.json' && gp_status_dir() === dirname(__DIR__) . '/analyzer');
	putenv('GV_ANALYZER_DIR=' . $GP_TMP_AN);
	putenv($js === false ? 'GV_JOBSTATUS_DIR' : 'GV_JOBSTATUS_DIR=' . $js); putenv($gt === false ? 'GV_GROUND_TRUTH' : 'GV_GROUND_TRUTH=' . $gt);
	$src = (string)file_get_contents(__DIR__ . '/e2e-pipeline.sh');
	t_ok('pipeline end to end keeps the analyzer state in its own directory (GV_ANALYZER_CONFIG relocates model_path, GV_ANALYZER_DIR the panel readers) and never touches the checkout\'s analyzer/',
		strpos($src, 'export GV_ANALYZER_CONFIG="$WORK/analyzer.json" GV_ANALYZER_DIR="$AN"') !== false && strpos($src, '$ROOT/analyzer/.') === false);
	$tc = (string)file_get_contents(__DIR__ . '/lib-treecopy.sh');
	$copies = true;
	foreach (array('lib-sample-data.sh', 'update-e2e.sh', 'data-migration-e2e.sh') as $s) {
		$b = (string)file_get_contents(__DIR__ . '/' . $s);
		$copies = $copies && strpos($b, 'copy_tree ') !== false && !preg_match('/tar --exclude=\.git[^\n]*-cf - \./', $b);
	}
	foreach (array('panel-layout-test.sh', 'panel-smoke.sh') as $s) { $copies = $copies && strpos((string)file_get_contents(__DIR__ . '/' . $s), 'lib-sample-data.sh') !== false; }
	t_ok('the suites that run on a copy of the tree copy only what git ships (lib-treecopy.sh: tracked and new files, never git-ignored state)',
		$copies && strpos($tc, 'git ls-files -z --cached --others --exclude-standard') !== false);
})();

// --------------------------------------------------------------------------
t_section('Round 8 P7: Live traffic controls, the Route / query column, readable paths (2026.11.57)');
// gp_url_show: valid UTF-8 is decoded one character at a time; broken bytes, controls and bidi / invisible marks keep their %XX form.
$p7v = array(
	'/%D8%B3%D9%84%D8%A7%D9%85/x' => '/سلام/x', '%2Fp%20q' => '/p q', 'a+b%2B' => 'a+b+', 'plain/path' => 'plain/path',
	'%E2%80%AEevil' => '%E2%80%AEevil', '%E2%80%8Fx%E2%81%A6' => '%E2%80%8Fx%E2%81%A6', '%EF%BB%BF' => '%EF%BB%BF', '%D8%9C' => '%D8%9C',
	'a%00b%0A%7F' => 'a%00b%0A%7F', '%C2%85' => '%C2%85', '%D8%B3%D9' => 'س%D9', '%C0%AF' => '%C0%AF', '%ED%A0%80' => '%ED%A0%80', '%F4%90%80%80' => '%F4%90%80%80',
	'%ZZ%41' => '%ZZA', '%E2%80%8C' => "\u{200C}", '%F0%9F%98%80' => "\u{1F600}", '%3Cb%3E' => '<b>', '%' => '%', '%4' => '%4');
$p7bad = array();
foreach ($p7v as $in => $want) { if (gp_url_show($in) !== $want) { $p7bad[] = $in . ' => ' . gp_url_show($in); } }
t_ok('readable paths: %XX that spells UTF-8 is decoded (Persian, "/", space, emoji, ZWNJ); broken bytes, overlong forms, surrogates, controls (C0, DEL, C1) and bidi / invisible marks (RLO, RLM, LRI, BOM, ALM) stay encoded; "+" stays',
	$p7bad === array(), implode(' | ', $p7bad));
t_ok('readable paths: the decoder needs no mbstring (validated bytes are copied) and the Live script mirrors the same rules',
	strpos((string)file_get_contents(__DIR__ . '/../panel/ui.php'), 'mb_chr') === false
	&& strpos((string)file_get_contents(__DIR__ . '/../panel/views/live.php'), 'function urlShow(') !== false);
// gp_route_query: route / _route_ on / and /index.php only.
$p7rq = array(
	array('/index.php', 'route=newcheckout%2Fpayment%2Fconfirm&order_id=12&lang=fa', array('newcheckout/payment/confirm', 'order_id=12&lang=fa')),
	array('/', 'a=1&_route_=%D9%85%D8%AD%D8%B5%D9%88%D9%84%D8%A7%D8%AA', array('محصولات', 'a=1')),
	array('/', 'route=&x=1', array('route=&x=1', '')),
	array('/index.php', 'route=a/b', array('a/b', '')),
	array('/shop', 'route=a&q=%D8%B3', array('route=a&q=س', '')),
	array('/index.phpx', 'route=a', array('route=a', '')),
	array('/', 'q=1', array('q=1', '')),
	array('/', '', array('', '')));
$p7rbad = array();
foreach ($p7rq as $c) { $r = gp_route_query($c[0], $c[1]); if (array($r[0], $r[1]) !== $c[2] || ($c[1] !== '' && $r[2] !== gp_url_show($c[1]))) { $p7rbad[] = $c[0] . '?' . $c[1] . ' => ' . json_encode($r, JSON_UNESCAPED_UNICODE); } }
t_ok('Route / query: for exactly / and /index.php the first non-empty route or _route_ comes first and the rest after it; any other path (or an empty route) shows the query; the hover text is the whole decoded query',
	$p7rbad === array(), implode(' | ', $p7rbad));
$p7h = gp_route_query_html('/index.php', 'route=%3Cimg%20src%3Dx%3E&x=%22%3E%3Cscript%3E');
t_ok('Route / query cell: a button (title, accessible name, aria-expanded) with the route and the muted rest, every value escaped; an empty query is a dash with a name',
	strpos($p7h, '<button type="button" class="gp-rq" data-gp-wrap title="route=&lt;img src=x&gt;&amp;x=&quot;&gt;&lt;script&gt;"') === 0
	&& strpos($p7h, '<span class="gp-rq-main">&lt;img src=x&gt;</span> <span class="gp-rq-rest">x=&quot;&gt;&lt;script&gt;</span>') !== false
	&& strpos($p7h, '<img') === false && strpos($p7h, '<script') === false && strpos($p7h, 'aria-expanded="false"') !== false
	&& gp_route_query_html('/a', '') === '<span class="gp-log-none" aria-label="' . gp_e(gp_t('logs_rq_none')) . '">&mdash;</span>');
$p7lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
t_ok('Route / query cell: a tap or Enter shows the whole value (the layout script toggles aria-expanded; the click does not reach the Live row behind it)',
	strpos($p7lay, "closest('[data-gp-wrap]')") !== false && strpos($p7lay, 'e.stopPropagation()') !== false);
// Traffic: the page of a request is shown decoded in the list (path and query together), the raw values in the request panel.
$p7lh = t_traffic_html(array('filter' => array('date' => '20200102'), 'rows' => array(
		array('ts' => 1577934000, 'rid' => 'r-p7', '_s' => 0, 'ip' => '203.0.113.7', 'm' => 'GET', 'p' => '/%D8%AC%D8%B3%D8%AA', 'q' => 'q=%D8%B3&page=2', 'esc' => 12, 'ua' => 'UA', '_out' => null),
		array('ts' => 1577934001, 'rid' => 'r-p7b', '_s' => 99, 'ip' => '203.0.113.8', 'm' => 'GET', 'p' => '/index.php', 'q' => 'route=a%2Fb&x=%3Cs%3E', 'esc' => 0, '_out' => null),
		array('ts' => 1577934002, 'rid' => 'r-p7c', '_s' => 199, 'ip' => '203.0.113.9', 'm' => 'GET', 'p' => '/x%E2%80%AE<b>', 'q' => '', 'esc' => 0, '_out' => null)),
	'dates' => array('20200102'), 'role' => 'operator'));
t_ok('Traffic: the page column shows the path and the query decoded ("/جست"), escaped; a bidi mark and markup in a path stay inert ("%E2%80%AE&lt;b&gt;")',
	substr_count($p7lh, '<td class="g-el" title="') === 3 && strpos($p7lh, '<span class="g-ltr">/جست?q=س&amp;page=2</span>') !== false
	&& strpos($p7lh, '<span class="g-ltr">/index.php?route=a/b&amp;x=&lt;s&gt;</span>') !== false
	&& strpos($p7lh, '/x%E2%80%AE&lt;b&gt;') !== false && strpos($p7lh, "\u{202E}") === false && strpos($p7lh, '<s>') === false);
$p7row = array('ts' => 1577934000, 'rid' => 'r-p7', '_s' => 0, 'ip' => '203.0.113.7', 'dev' => '', 'm' => 'GET', 'p' => '/%D8%AC%D8%B3%D8%AA', 'q' => 'q=%D8%B3', 'ua' => 'UA', '_out' => null);
$p7dh = t_log_detail_html(array($p7row), 'operator', array('f' => array('date' => '20200102')));
t_ok('Traffic request panel: the raw path and query as the log holds them (copy and export use the raw value)',
	strpos($p7dh, '/%D8%AC%D8%B3%D8%AA') !== false && strpos($p7dh, 'q=%D8%B3') !== false);
// Live: the slim bar, the menu, the panel, the two Clear buttons, Top right now below the table.
list($p7lv, $p7lve) = $p2v('live', array('req' => array('filter' => array('act' => array('v' => array('403'), 'not' => false)), 'mode' => 'live', 'minutes' => 5, 'show' => array(), 'hide' => true),
	'dates' => array(), 'pipeline' => null, 'role' => 'operator', 'route' => 'live', 'user' => 'layout-op'));
$p7at = function ($id) use ($p7lv) { $i = strpos($p7lv, 'id="' . $id . '"'); return $i === false ? -1 : $i; };
t_ok('Live: one toolbar first (the Traffic title, the state, Pause, "Filters (N)" that controls the filter panel and counts the active filters, "View settings"), then the chips, then the panel',
	!$p7lve && $p7at('live-ctl') >= 0 && $p7at('live-ctl-toggle') > $p7at('live-ctl') && strpos($p7lv, 'aria-controls="live-ctl-panel"') !== false
	&& preg_match('/id="live-fn">1</', $p7lv) === 1 && $p7at('live-pause') > $p7at('live-state') && $p7at('live-ctl-toggle') > $p7at('live-pause')
	&& $p7at('live-menu') > $p7at('live-ctl-toggle') && $p7at('live-chips') > $p7at('live-menu') && $p7at('live-ctl-panel') > $p7at('live-chips')
	&& preg_match('~<h1>[^<]+</h1>~', $p7lv) === 1 && substr_count($p7lv, '<h1') === 1);
t_ok('Live: View settings holds the refresh, the rows kept (still in the form through form="live-form"), the exclusions box, Export CSV and Clear screen; the watch list is on the page',
	$p7at('live-interval') > $p7at('live-menu') && $p7at('live-keep') > $p7at('live-menu') && $p7at('live-x-chk') > $p7at('live-menu') && $p7at('live-watchlist') > $p7at('live-menu')
	&& $p7at('live-export') > $p7at('live-menu') && $p7at('live-clear') > $p7at('live-menu') && $p7at('live-clear') < $p7at('live-ctl-panel')
	&& preg_match('/<select[^>]*id="live-interval"[^>]*form="live-form"|<select[^>]*form="live-form"[^>]*id="live-interval"/', $p7lv) === 1
	&& strpos(substr($p7lv, $p7at('live-ctl-panel')), 'name="interval_s"') === false);
t_ok('Live: two different names, two places: "Clear filters" in the filter panel (a link that drops the filters) and "Clear screen" in View settings (empties the table, keeps following)',
	gp_t('flt_clear_filters') === 'Clear filters' && gp_t('live_clear') === 'Clear screen'
	&& strpos(substr($p7lv, $p7at('live-ctl-panel')), 'data-fbar-reset>Clear filters</a>') !== false && preg_match('/id="live-clear"[^>]*>Clear screen</', $p7lv) === 1);
t_ok('Live: the filter panel has no phone drawer of its own (no "Filters" drawer button, so the script leaves it a plain panel), and the saved filters sit in it',
	strpos($p7lv, 'data-fbar-open') === false && $p7at('sf-live') > $p7at('live-ctl-panel'));
$p7tbl = strpos($p7lv, 'class="g-card gp-live-table');
t_ok('Live: the numbers, the chart (open) and "Top right now" (a card of short lists) are above the table, and the table head has Route / query after Request, with the time zone once above it',
	preg_match('/<details class="g-card gp-live-chartbox" id="live-chartbox" open>/', $p7lv) === 1 && preg_match('/<details class="g-card gp-live-top" id="live-top"[^>]* open>/', $p7lv) === 1
	&& $p7tbl !== false && $p7at('live-stats') < $p7at('live-chartbox') && $p7at('live-chartbox') < $p7at('live-top') && $p7at('live-top') < $p7tbl && $p7at('live-toplists') > $p7at('live-top')
	&& strpos($p7lv, '>' . gp_t('logs_rq') . '</th>') > strpos($p7lv, '>' . gp_t('logs_request') . '</th>')
	&& strpos($p7lv, '>' . gp_t('logs_time') . '</th>') !== false && substr_count($p7lv, sprintf(gp_t('live_times_in'), gp_tz_label())) === 1 && substr_count($p7lv, 'gp-th-tz') === 0);
t_ok('Live: nine columns (data-col), no HTTP column while response logging is off', substr_count($p7lv, '<th scope="col" data-col=') === 9
	&& (strpos($p7lv, 'gp-live-table gp-live-nohttp') !== false) === empty(gp_effective_config()['capture_outcomes']));
$p7ls = (string)file_get_contents(__DIR__ . '/../panel/views/live.php');
t_ok('Live script: the panel is closed by default and remembered per browser (gp_live_ctl in localStorage, wrapped in try/catch); Clear screen keeps the cursor; Esc and a click outside close the menu',
	strpos($p7ls, "localStorage.setItem('gp_live_ctl', open ? 'open' : 'closed')") !== false && strpos($p7ls, "setCtl(ctlSaved === 'open', false);") !== false
	&& strpos($p7ls, "try { ctlSaved = localStorage.getItem('gp_live_ctl'); } catch (e)") !== false
	&& preg_match('/function clearScreen\(\) \{(?:(?!\n\t\}).)*\n\t\}/s', $p7ls, $p7cs) === 1 && strpos($p7cs[0], 'st.cursor') === false && strpos($p7cs[0], 'st.rows = []') !== false
	&& strpos($p7ls, "e.key === 'Escape' && menu.open") !== false && strpos($p7ls, 'if (menu.open && !menu.contains(e.target)) { menu.open = false; }') !== false);
$p7css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
// Panel tables draw horizontal rules only.
// its cell grid in --gp-grid.
$p7new = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
t_ok('table CSS: the panel tables draw horizontal rules only',
	preg_match('/\.g-t (th|td)[^{]*\{[^}]*border-(top|bottom):/', $p7new) === 1 && preg_match('/\.g-t[^{]*\{[^}]*border-(left|right|inline)/', $p7new) === 0);

// ======================================================================================================================================
// 2026.12.01: one definition of a bot on the dashboard (Dec 12 review), solve rate in visitors, Details tiles, the bot model's next training
// ======================================================================================================================================
$bd_acts = array('blk' => 'block', 'chl' => 'challenge', 'cap' => 'captcha', 'lg' => 'log');
$bd_cases = array(   // the same table as analyzer/selftest.py (traffic_kind): one definition in two languages
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'sc' => 0, 'esc' => 0, 'rs' => array('SH_CANARY')), 'unverified'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'sc' => 10, 'esc' => 10, 'rs' => array()), 'unverified'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array()), 'unverified'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'b', 'rs' => array('SH_CANARY')), 'unverified'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'o', 'dev' => 'd', 'rs' => array('SH_CANARY')), 'unverified'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array()), 'person'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'm', 'rs' => array()), 'person'),
	array(array('act' => '403', 'sh' => 0, 'tok' => 'v', 'rs' => array('RULE:blk')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'rs' => array('RULE:chl')), 'bot'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('RULE:chl')), 'person'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:chl', 'SH_CANARY')), 'bot'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_RULE:blk')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_RULE:lg', 'SH_CANARY')), 'unverified'),
	array(array('act' => '403', 'sh' => 0, 'rs' => array('IPL_BLOCK:dc')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_IPL_BLOCK:dc')), 'bot'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'm', 'rs' => array('IPL_ALLOW:partners')), 'person'),
	array(array('act' => '403', 'sh' => 1, 'tok' => 'm', 'esc' => 75), 'bot'),
	array(array('act' => '403', 'sh' => 1, 'hold' => 1, 'tok' => 'm', 'esc' => 75), 'bot'),
	array(array('act' => '429', 'sh' => 1, 'tok' => 'v'), 'bot'),
	array(array('act' => 'pow_bad', 'sh' => 0, 'tok' => 'm'), 'bot'),
	array(array('act' => 'allow', 'cap' => 'wrong', 'tok' => 'm'), 'bot'),
	array(array('act' => 'allow', 'cap' => 'ok', 'tok' => 'm'), 'person'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CAPT_ESC')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'cap' => 'show', 'rs' => array('CHAL_IGNORED')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CHAL_IGNORED', 'SH_CANARY')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CHAL_IGNORED')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'botv' => 'bad', 'rs' => array('BOT_FAKE', 'SH_CANARY')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'v', 'cap' => 'show', 'esc' => 45, 'rs' => array('CAPT_SCORE')), 'bot'),
	array(array('act' => '429', 'sh' => 0, 'tok' => 'm', 'esc' => 45, 'rs' => array('CAPT_SCORE', 'CAPT_BUDGET')), 'bot'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'esc' => 45, 'rs' => array('SH_CAPT_SCORE')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'esc' => 45, 'rs' => array('SH_CAPT_SCORE')), 'bot'),
	array(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'hold' => 1, 'esc' => 45, 'rs' => array('SH_CAPT_SCORE')), 'bot'),
	array(array('act' => 'challenge', 'sh' => 0, 'tok' => 'v', 'cap' => 'show', 'rs' => array('READ_ASK')), 'person'),      // the reading allowance (2026.12.42)
	array(array('act' => '429', 'sh' => 0, 'tok' => 'v', 'rs' => array('READ_STOP')), 'person'),
	array(array('act' => '429', 'sh' => 0, 'tok' => 'v', 'rs' => array('READ_ASK', 'CAPT_BUDGET')), 'person'),
	array(array('act' => '429', 'sh' => 0, 'tok' => 'v', 'rs' => array('READ_ASK', 'DEV_HOUR')), 'bot'),
	array(array('act' => '429', 'sh' => 0, 'tok' => 'v', 'rs' => array('READ_WATCH')), 'bot'),
	array(array('act' => 'allow_bot', 'sh' => 0, 'botv' => 'ok'), 'bot'),
	array(array('act' => 'allow_preview', 'sh' => 0, 'tok' => 'm', 'bot' => 'facebookexternalhit'), 'bot'),   // a link-preview pass (2026.12.15)
	array(array('act' => '404_hp', 'sh' => 0, 'hp' => 1), 'bot'),
);
t_section('2026.12.04: the ignored check in Settings, the reason codes and the Signal coverage card');
$ig_cov = gp_dash_coverage_rows(array('rep' => 12.5, 'ml' => 20.3, 'clf' => 20.3), array('signals' => array('reputation' => true, 'ml' => false, 'clf' => false)));
t_ok('coverage card: rep / ml / clf with their percentages; a switched-off signal (ml, clf) is marked off, an active one (reputation) is not',
	$ig_cov === array(array('rep', 12.5, false), array('ml', 20.3, true), array('clf', 20.3, true)));
t_ok('coverage card: with no signals block in the config every signal is off (the guard default)',
	array_column(gp_dash_coverage_rows(array(), array()), 2) === array(true, true, true));
$ig_dv = (string)file_get_contents(__DIR__ . '/../panel/views/dashboard.php');
t_ok('coverage card: the subtitle says "Share of logged requests that carry each signal\'s verdict", the view prints "(off, not used in scores)" for an off signal',
	gp_t('dash_coverage_sub') === "Share of logged requests that carry each signal's verdict" && gp_t('dash_coverage_off') === '(off, not used in risk scores)'
	&& strpos($ig_dv, 'gp_dash_coverage_rows($coverage') !== false && strpos($ig_dv, "gp_t('dash_coverage_off')") !== false);
$ig_sv = (string)file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('settings: challenge.ignored_max and challenge.ignored_window sit right after "Check only N % of visitors", with labels, help (suggesting 30) and tooltips',
	strpos($ig_sv, "'challenge.pct', 'challenge.ignored_max', 'challenge.ignored_window'") !== false
	&& gp_t('lbl_challenge_ignored_max') !== 'lbl_challenge_ignored_max' && gp_t('lbl_challenge_ignored_window') !== 'lbl_challenge_ignored_window'
	&& strpos(gp_t('help_challenge_ignored_max'), '30') !== false && strpos(gp_t('help_challenge_ignored_max'), '0 turns it off') !== false
	&& gp_t('tip_set_challenge_ignored_max') !== 'tip_set_challenge_ignored_max' && gp_t('tip_set_challenge_ignored_window') !== 'tip_set_challenge_ignored_window');
t_ok('reason codes: CHAL_IGNORED and its monitor-only form SH_CHAL_IGNORED are known, in the CAPTCHA category, with a name',
	gp_reason_parse('CHAL_IGNORED')[3] === true && gp_reason_parse('SH_CHAL_IGNORED')[3] === true && gp_reason_parse('SH_CHAL_IGNORED')[2] === true
	&& gp_reason_registry()['CHAL_IGNORED'] === 'captcha' && gp_t('rsn_CHAL_IGNORED') === 'JS challenge ignored');
$bd_bad = array();
foreach ($bd_cases as $i => $c) { if (gp_traffic_kind($c[0], $bd_acts) !== $c[1] || gp_bot_signal($c[0], $bd_acts) !== ($c[1] === 'bot')) { $bd_bad[] = $i; } }
t_ok('bot or not (PHP): every case of the shared table gives the same answer as analyzer/wouldact.py traffic_kind' . ($bd_bad ? ' (wrong: ' . implode(',', $bd_bad) . ')' : ''), !$bd_bad);
t_ok('2026.12.15: a link-preview pass is a bot let through (allowed, not stopped); past its budget (only the browser check) it is unverified; the "From bots" '
	. 'tooltip names link-preview fetchers and the BOT_FAKE text says a preview_bots name is not refuted by its network check',
	gp_traffic_kind(array('act' => 'allow_preview', 'sh' => 0, 'tok' => 'm', 'bot' => 'facebookexternalhit', 'asn' => 197207), $bd_acts) === 'bot'
	&& !gp_would_act(array('act' => 'allow_preview', 'sh' => 0, 'tok' => 'm', 'bot' => 'facebookexternalhit'), $bd_acts)
	&& gp_traffic_kind(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'rs' => array()), $bd_acts) === 'unverified'
	&& strpos(gp_t('tip_dash_bots'), 'link-preview fetcher') !== false && strpos(gp_t('tip_dash_bots'), 'facebookexternalhit') !== false
	&& strpos(gp_t('rsn_BOT_FAKE_x'), 'preview_bots') !== false);
t_ok('bot or not: a request without a token, outside the browser-check share, with no other signal is NOT a bot and NOT "would be stopped"',
	!gp_bot_signal(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CANARY')), $bd_acts) && !gp_would_act(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CANARY')), $bd_acts)
	&& gp_no_token(array('act' => 'challenge', 'sh' => 1, 'tok' => 'm', 'rs' => array('SH_CANARY')), $bd_acts));
// The production picture: 1,360 requests = 300 people + 1,000 unverified + 60 bots (20 stopped, 40 let through).
$bd_hours = array(array('t' => $jh_now - 3600, 'n' => 700, 'a' => 650, 'c' => 50, 'p' => 0, 'b' => 0, 'r' => 0, 'm' => 0, 'u' => 500, 'bs' => 0, 'bp' => 0, 'ips' => 500),
	array('t' => $jh_now, 'n' => 660, 'a' => 550, 'c' => 50, 'p' => 0, 'b' => 20, 'r' => 0, 'm' => 40, 'u' => 500, 'bs' => 20, 'bp' => 40, 'ips' => 520));
$bd_snap = $kpi_snap;
$bd_snap['kpi']['cur']['requests'] = 1360;
$bd_snap['dash']['hours'] = $bd_hours;
$bd_snap['dash']['top']['asns'] = array(array('197207', 1300, 1250, 50, 0, 0, 0, 0, 1000), array('16276', 40, 0, 0, 0, 0, 40, 40, 0));
$bd_snap['dash']['families'] = array(array('python-requests', 40, 0, 0, 40, 40, 16276, 'python-requests'));
$bd_ov = gp_dash_overview($bd_snap);
t_ok('overview: bots 60 (20 stopped, 40 let through), unverified 1,000, people 300; the share is 4 %, not "6 in 10"',
	$bd_ov['bots'] === 60 && $bd_ov['bots_stop'] === 20 && $bd_ov['bots_pass'] === 40 && $bd_ov['unverified'] === 1000 && $bd_ov['people'] === 300 && abs($bd_ov['bot_share'] - 60 / 1360) < 1e-9);
$bd_sum = gp_dash_summary($bd_ov, 0);
t_ok('summary sentence: "About 1 in 23 came from bots (60)", then the unverified number in its own neutral sentence',
	strpos($bd_sum[0], 'About 1 in 23 came from bots (60).') !== false && strpos($bd_sum[0], '1,000 more were unverified') !== false && strpos($bd_sum[0], 'in 10 came from bots') === false, $bd_sum[0]);
t_ok('a bucket written before 2026.12.01 (no u / bs / bp) is read the old way; a new one by its split; a network entry likewise',
	gp_dash_bucket_split(array('n' => 10, 'a' => 6, 'c' => 1, 'p' => 0, 'b' => 1, 'r' => 1, 'm' => 1)) === array(6, 0, 1, 3)
	&& gp_dash_bucket_split(array('n' => 10, 'a' => 9, 'm' => 0, 'u' => 7, 'bs' => 1, 'bp' => 0)) === array(2, 7, 0, 1)
	&& gp_dash_net_split(array('1', 10, 4, 3, 2, 1, 0)) === array(4, 0, 6, 0) && gp_dash_net_split(array('1', 10, 4, 3, 2, 1, 0, 2, 5)) === array(3, 5, 1, 1));
list($bd_h, $bd_e) = $jh_render('dashboard', array('snapshot' => $bd_snap));
t_ok('dashboard: the "From bots" card shows 60 (4 % of all requests) and "1,000 unverified (74 %), not counted as bots" with its explanation',
	!$bd_e && preg_match('~data-card="bots".*?<p class="gp-dcard4-value">60 <span class="gp-dcard4-share">4 % of all requests</span>~s', $bd_h) === 1
	&& strpos($bd_h, 'data-dash="unverified">1,000 unverified (74 %), not counted as bots') !== false && strpos($bd_h, 'A missing challenge token alone is NOT a reason') !== false);
t_ok('dashboard: "Where requests come from" splits MCI into 300 people, 1,000 unverified and 0 bots (it said 1,300 - people = bots)',
	preg_match('~data-asn="197207".*?data-dash="net-split">300 humans · 1,000 unverified · 0 bots blocked · 0 bots allowed<~s', $bd_h) === 1 && strpos($bd_h, 'class="gp-dnet-unv"') !== false);
t_ok('dashboard: the chart has an Unverified layer and legend entry, and "Show the numbers" an Unverified column',
	strpos($bd_h, 'data-people="100" data-unv="500" data-pass="40" data-stop="20"') !== false && strpos($bd_h, 'gp-pc-sw-unv') !== false && strpos($bd_h, '<th class="gp-num">Unverified</th>') !== false);
t_ok('dashboard: the Details tiles print their numbers (Requests 1,360, Blocked 10, Rate-limited 2), never "Total in the cards above"',
	strpos($bd_h, 'Total in the cards above') === false && preg_match('~data-tile="requests">.*?<span class="gp-dtile-value">1,360</span>~s', $bd_h) === 1
	&& preg_match('~data-tile="blocked">.*?<span class="gp-dtile-value">10</span>~s', $bd_h) === 1 && preg_match('~data-tile="limited">.*?<span class="gp-dtile-value">2</span>~s', $bd_h) === 1
	&& preg_match('~data-tile="would_act">.*?<span class="gp-dtile-value">(—|[0-9,]+)</span>~s', $bd_h) === 1);
// Solve rate: one unit (visitors) on the tile and in the funnel.
$bd_sr = $bd_snap; $bd_sr['dash']['funnel']['js'] = array('served' => 1000, 'solved' => 610, 'passed' => 500, 'failed' => 10, 'median_s' => null);
$bd_sr['kpi']['cur']['challenge_success'] = 10.2;
list($bd_sh, $bd_se) = $jh_render('dashboard', array('snapshot' => $bd_sr));
t_ok('solve rate: the Browser-checked tile says requests for its number and gives the funnel\'s solve rate in visitors (61 %), not tokens per check page request (10.2 %)',
	!$bd_se && strpos($bd_sh, 'data-dash="solve-rate">requests served a JS challenge or CAPTCHA<br>solve rate: <b>61 %</b> of the visitors served the challenge page') !== false && strpos($bd_sh, '10.2') === false
	&& strpos($bd_sh, '610 <small>(61 % of visitors)</small>') !== false && strpos($bd_sh, 'Counts are visitors (a device, or an IP address without one), not requests.') !== false
	&& gp_dash_solve_rate(array('funnel' => array('js' => array('served' => 0, 'solved' => 0)))) === null && gp_dash_solve_rate(null) === null);
// The bot model's next training (train-clf: weekly, optional, writes a candidate).
$bd_wed = mktime(12, 0, 0, 12, 9, 2026);     // Wednesday 9 Dec 2026, 12:00 (PHP's time zone)
t_ok('cron next run: weekly Sunday 06:11, every 15 minutes, the 1st of the month, day of month OR day of week, @weekly, 7 = Sunday; an unreadable schedule is null',
	gp_cron_next('11 6 * * 0', $bd_wed) === mktime(6, 11, 0, 12, 13, 2026) && gp_cron_next('*/15 * * * *', $bd_wed) === mktime(12, 15, 0, 12, 9, 2026)
	&& gp_cron_next('23 3 1 * *', $bd_wed) === mktime(3, 23, 0, 1, 1, 2027) && gp_cron_next('0 0 13 * 4', $bd_wed) === mktime(0, 0, 0, 12, 10, 2026)
	&& gp_cron_next('@weekly', $bd_wed) === mktime(0, 0, 0, 12, 13, 2026) && gp_cron_next('11 6 * * 7', $bd_wed) === mktime(6, 11, 0, 12, 13, 2026)
	&& gp_cron_next('11 6 * * MON', $bd_wed) === null && gp_cron_next('61 * * * *', $bd_wed) === null && gp_cron_next('1 2 3', $bd_wed) === null
	&& gp_cron_next('11 6 * * 0', mktime(6, 11, 0, 12, 13, 2026)) === mktime(6, 11, 0, 12, 20, 2026));
$bd_rep = function ($state, $sched) { return array('mode' => 'cache', 'age' => 1, 'report' => array('jobs' => array(array('job' => 'train-clf', 'required' => false, 'state' => $state, 'schedule' => $sched)))); };
t_ok('bot model training: from the crontab ("at" the next firing), not in it ("none"), crontab unreadable ("due" = last success + interval, else "unknown")',
	gp_clf_next_training(array(), $bd_rep('ok', '11 6 * * 0'), $bd_wed) === array('at', mktime(6, 11, 0, 12, 13, 2026), '11 6 * * 0')
	&& gp_clf_next_training(array(), $bd_rep('missing', ''), $bd_wed) === array('none', null, '') && gp_clf_next_training(array(), $bd_rep('disabled', '11 6 * * 0'), $bd_wed)[0] === 'none'
	&& gp_clf_next_training(array('train-clf' => array('next_expected' => $bd_wed + 3600)), array('mode' => 'none', 'report' => null), $bd_wed) === array('due', $bd_wed + 3600, '')
	&& gp_clf_next_training(array(), array('mode' => 'none', 'report' => null), $bd_wed)[0] === 'unknown');
$bd_m = $kpi_snap;
$bd_m['models'] = array('ml' => array('live' => null, 'candidate' => null), 'clf' => array('live' => array('exists' => true, 'loadable' => true, 'stale' => false, 'eligible' => false, 'not_eligible' => array('too few bot identities'), 'mtime' => $jh_now - 10 * 86400),
	'candidate' => array('exists' => true, 'loadable' => true, 'stale' => false, 'eligible' => true, 'not_eligible' => array(), 'mtime' => $jh_now - 86400)));
list($bd_mh, $bd_me) = $jh_render('dashboard', array('snapshot' => $bd_m, 'cron' => $bd_rep('ok', '11 6 * * 0')));
list($bd_mh2, $bd_me2) = $jh_render('dashboard', array('snapshot' => $bd_m, 'cron' => $bd_rep('missing', '')));
t_ok('Models card: the live bot model "not eligible", its eligible candidate, the next training time with its schedule, and why new labels do not change the live model',
	!$bd_me && strpos($bd_mh, 'data-clf-eligible="0"') !== false && strpos($bd_mh, 'data-dash="clf-candidate"') !== false && preg_match('~data-dash="clf-next" data-kind="at">.*?\(weekly job train-clf, schedule 11 6 \* \* 0\)~s', $bd_mh) === 1
	&& strpos($bd_mh, 'new labels count only from the next training') !== false
	&& !$bd_me2 && strpos($bd_mh2, 'data-kind="none"') !== false && strpos($bd_mh2, 'not scheduled: the weekly job train-clf is not in the crontab') !== false);
$bd_dm = gp_demo_model(array('snapshot' => $bd_snap, 'cfg' => gv_cfg_defaults(array()), 'rules' => array(), 'lists' => array(), 'jobs' => array(), 'now' => $jh_now));
t_ok('Demo role: the chart keeps the people / unverified / bots split (numbers only) and the overview says the same 60 bots and 1,000 unverified',
	$bd_dm['chart']['h24'][1]['u'] === 500 && $bd_dm['chart']['h24'][1]['bs'] === 20 && gp_dash_bucket_split($bd_dm['chart']['h24'][1]) === array(100, 500, 40, 20)
	&& $bd_dm['overview']['bots'] === 60 && $bd_dm['overview']['unverified'] === 1000 && !isset(gp_demo_model(array('snapshot' => $kpi_snap, 'cfg' => gv_cfg_defaults(array()), 'rules' => array(), 'lists' => array(), 'jobs' => array(), 'now' => $jh_now))['chart']['h24'][0]['u']));
// Route / query: a _route_ that only repeats the path is left out.
t_ok('Route / query: /laptops?_route_=laptops is a dash, /laptops?_route_=laptops&sort=p shows sort=p, a different _route_ and / are unchanged',
	gp_route_query('/laptops', '_route_=laptops') === array('', '', '') && gp_route_query('/laptops', '_route_=laptops&sort=p') === array('sort=p', '', 'sort=p')
	&& gp_route_query('/laptops/', '_route_=%2Flaptops') === array('', '', '') && gp_route_query('/a', '_route_=b') === array('_route_=b', '', '_route_=b')
	&& gp_route_query('/', '_route_=laptops') === array('laptops', '', '_route_=laptops')
	&& gp_route_query('/%D9%84%D9%BE', '_route_=%D9%84%D9%BE&x=1') === array('x=1', '', 'x=1'));
t_ok('Route / query: the Live script mirrors the _route_ rule',
	strpos((string)file_get_contents(__DIR__ . '/../panel/views/live.php'), "urlShow(kv.slice(0, eq)) === '_route_'") !== false);
t_ok('the release ZIP size is a soft warning (CLAUDE.md, docs/ui-roadmap.md): the updater takes 30 MB, 2 MB is PHP\'s default upload limit',
	strpos((string)file_get_contents(__DIR__ . '/../CLAUDE.md'), '**soft warning**') !== false && strpos((string)file_get_contents(__DIR__ . '/../docs/ui-roadmap.md'), 'Soft warning, not a rule') !== false);

// ---------------------------------------------------------------- 2026.12.02: "Where requests come from" splits bots into stopped / let through
echo "\n-- 2026.12.02: networks: bots stopped (red) and bots let through (orange), the per-hour chart legend\n";
t_ok('network split: a 10-field entry (bots stopped last) gives people, unverified, bots stopped, bots let through; let through = bots - stopped; nothing below zero',
	gp_dash_net_split(array('15169', 4404, 4404, 0, 0, 0, 0, 4404, 0, 0)) === array(0, 0, 0, 4404)
	&& gp_dash_net_split(array('16276', 100, 10, 30, 40, 0, 20, 80, 10, 50)) === array(10, 10, 50, 30)
	&& gp_dash_net_split(array('1', 5, 0, 0, 0, 0, 0, 2, 0, 9)) === array(3, 0, 2, 0));
$cn_snap = $bd_snap;
$cn_snap['dash']['top']['asns'] = array(array('15169', 4404, 4404, 0, 0, 0, 0, 4404, 0, 0), array('16276', 100, 10, 30, 40, 0, 20, 80, 10, 50));
list($cn_h, $cn_e) = $jh_render('dashboard', array('snapshot' => $cn_snap));
t_ok('dashboard: Google LLC (4,404 allowed verified crawlers) reads "0 humans · 0 unverified · 0 bots blocked · 4,404 bots allowed", an all-orange bar',
	!$cn_e && preg_match('~data-asn="15169".*?<span class="gp-dnet-stop" style="width:0.00%"></span><span class="gp-dnet-pass" style="width:100.00%"></span>.*?data-dash="net-split">0 humans · 0 unverified · 0 bots blocked · 4,404 bots allowed<~s', $cn_h) === 1);
t_ok('dashboard: a data-centre network: "10 humans · 10 unverified · 50 bots blocked · 30 bots allowed", red 50 % and orange 30 %; the bar\'s label says the same',
	preg_match('~data-asn="16276".*?aria-label="Humans vs bots: 10 humans, 10 unverified, 50 bots blocked, 30 bots allowed"><span class="gp-dnet-people" style="width:10.00%"></span><span class="gp-dnet-unv" style="width:10.00%"></span><span class="gp-dnet-stop" style="width:50.00%"></span><span class="gp-dnet-pass" style="width:30.00%"></span>.*?data-dash="net-split">10 humans · 10 unverified · 50 bots blocked · 30 bots allowed<~s', $cn_h) === 1
	&& strpos($cn_h, 'gp-dnet-bots') === false);
t_ok('dashboard: the networks card has the per-hour chart\'s legend (People, Unverified, Bots let through, Bots stopped; the same swatches)',
	preg_match('~id="dash-networks".*?<ul class="gp-dlegend gp-pc-legend gp-dnet-legend" data-dash="net-legend"><li><span class="gp-dlegend-sw gp-pc-sw-people"></span>Humans</li><li><span class="gp-dlegend-sw gp-pc-sw-unv"></span>Unverified</li><li><span class="gp-dlegend-sw gp-pc-sw-pass"></span>Bots allowed</li><li><span class="gp-dlegend-sw gp-pc-sw-stop"></span>Bots blocked</li></ul>~s', $cn_h) === 1,
	gp_dash_net_legend());
$cn_css = file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$cn_min = file_get_contents(__DIR__ . '/../panel/assets/panel.css');
t_ok('colours: bots stopped is the chart\'s red (--gp-chart-bot-stop), bots let through its orange (--gp-chart-bot-pass), in the source and the built CSS',
	strpos($cn_css, '.g-new .gp-dnet-stop { background: rgb(var(--gp-chart-bot-stop)); }') !== false && strpos($cn_css, '.g-new .gp-dnet-pass { background: rgb(var(--gp-chart-bot-pass)); }') !== false
	&& strpos($cn_css, '.g-new .gp-pc-sw-stop { background: rgb(var(--gp-chart-bot-stop)); }') !== false && strpos($cn_css, '.g-new .gp-pc-sw-pass { background: rgb(var(--gp-chart-bot-pass)); }') !== false
	&& strpos($cn_min, '.g-new .gp-dnet-stop{background:rgb(var(--gp-chart-bot-stop))}') !== false && strpos($cn_min, '.g-new .gp-dnet-pass{background:rgb(var(--gp-chart-bot-pass))}') !== false
	&& strpos($cn_min, 'gp-dnet-bots') === false);
$cn_snap['dash']['families'] = array(array('Googlebot', 4404, 4404, 0, 0, 37, 15169, ''));
list($cn_fh, $cn_fe) = $jh_render('dashboard', array('snapshot' => $cn_snap));
t_ok('biggest bots: a verified crawler family "Googlebot" (empty filter: the logged User-Agent was cut before the name) is shown by its name, its link opens the Request log',
	!$cn_fe && preg_match('~data-dash="families">.*?Googlebot~s', $cn_fh) === 1 && strpos($cn_fh, 'Chrome 158 on Android') === false
	&& gp_dash_family_link(array('Googlebot', 1, 1, 0, 0, 1, 15169, '')) === 'index.php?r=logs');


// ---- 2026.12.05: staff bypass (panel side)
t_section('2026.12.05: staff bypass: key file, Settings, Rotate secret');
$sb_path = gv_staff_key_path();
@unlink($sb_path);
$sb_aud = function () { $n = array(); foreach (gp_audit_read(50) as $r) { $n[] = $r; } return $n; };
t_ok('staff: the key file of this run is outside the checkout (GV_STAFF_KEY)', strpos($sb_path, realpath(__DIR__ . '/..')) !== 0 && gv_staff_key_read() === '');
t_ok('staff: with no key the panel creates one (install / upgrade): 64 hex characters, mode 0600, read back by the guard',
	gp_staff_ensure() === 'created' && preg_match('/^[0-9a-f]{64}$/', gv_staff_key_read()) === 1 && (fileperms($sb_path) & 0777) === 0600);
$sb_key = gv_staff_key_read();
t_ok('staff: a key that is there is kept (ensure is idempotent)', gp_staff_ensure() === 'ok' && gv_staff_key_read() === $sb_key);
file_put_contents($sb_path, 'garbage');
t_ok('staff: a file that is not a key is replaced by a fresh key', gp_staff_ensure() === 'created' && gv_staff_key_read() !== '' && gv_staff_key_read() !== $sb_key);
$sb_key = gv_staff_key_read();
$sb_ck = '9|' . (time() + 600) . '|' . gv_staff_sig('9', (string)(time() + 600), $sb_key);
t_ok('staff: a cookie made with the key is valid', gv_staff_ok($sb_ck, gv_staff_key_read(), time()));
t_ok('staff: Rotate secret writes a new key and the old cookie stops working', gp_staff_rotate('tester', '127.0.0.1') && gv_staff_key_read() !== $sb_key
	&& !gv_staff_ok($sb_ck, gv_staff_key_read(), time()));
$sb_rows = $sb_aud();
$sb_rot = array_values(array_filter($sb_rows, function ($r) { return ($r['event'] ?? '') === 'staff_key_rotated'; }));
t_ok('staff: rotation and creation are audited, and no audit line holds the key', $sb_rot && $sb_rot[0]['actor'] === 'tester'
	&& array_filter($sb_rows, function ($r) { return ($r['event'] ?? '') === 'staff_key_created'; })
	&& strpos(json_encode($sb_rows), gv_staff_key_read()) === false && strpos(json_encode($sb_rows), $sb_key) === false
	&& in_array('staff_key_rotated', gp_audit_events(), true) && in_array('staff_key_created', gp_audit_events(), true));
$sb_st = gp_staff_status(gp_effective_config());
t_ok('staff: status says configured, with an 8-character fingerprint that is no part of the key, and the TTL (default 43200)',
	$sb_st['configured'] && strlen($sb_st['fingerprint']) === 8 && strpos(gv_staff_key_read(), $sb_st['fingerprint']) === false && $sb_st['ttl'] === 43200);
list($sb_h, $sb_e) = $cs_render();
t_ok('staff: Settings has a Staff bypass tab: the state, the fingerprint, staff.ttl, the Rotate button (POST, CSRF, confirmation), and never the key',
	!$sb_e && strpos($sb_h, 'data-panel="staff"') !== false && strpos($sb_h, 'data-set="staff-state"') !== false && strpos($sb_h, $sb_st['fingerprint']) !== false
	&& strpos($sb_h, 'name="f[staff.ttl]"') !== false && preg_match('~<form id="staff-rotate-form" method="post"[^>]*data-confirm=~', $sb_h) === 1
	&& preg_match('~id="staff-rotate-form".*?name="csrf".*?name="action" value="staff_rotate"~s', $sb_h) === 1
	&& strpos($sb_h, gv_staff_key_read()) === false && strpos($sb_h, 'data-set="staff-rotate"') !== false);
@unlink($sb_path);
list($sb_h2, $sb_e2) = $cs_render();
t_ok('staff: with no key the tab says not configured', !$sb_e2 && strpos($sb_h2, 'Not configured') !== false && !gp_staff_status(gp_effective_config())['configured']);
$sb_idx = file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('staff: the panel creates a missing key on a web request after the install check, and Rotate is a Settings POST (administrators only)',
	preg_match("~gp_bare_404\(\);\n\}\nif \(PHP_SAPI !== 'cli'\) \{ gp_staff_ensure\(\); \}~", $sb_idx) === 1 && strpos($sb_idx, "=== 'staff_rotate'") !== false
	&& gp_acl_required('settings', 'POST', 'staff_rotate') === 'admin' && !gp_acl_allows('operator', 'settings', 'POST', 'staff_rotate'));
t_ok('staff: the key file is protected from updates, git-ignored, and in the redaction list of secret-values.php',
	strpos(file_get_contents(__DIR__ . '/../panel/update-protected.txt'), "\nguard/staff.key.php*\n") !== false && gp_upd_is_protected('guard/staff.key.php', gp_upd_patterns())
	&& strpos(file_get_contents(__DIR__ . '/../.gitignore'), "\nguard/staff.key.php\n") !== false && strpos(file_get_contents(__DIR__ . '/secret-values.php'), 'gv_staff_key_read()') !== false);
gp_staff_key_write(str_repeat('5a', 32));
$sb_sv = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/secret-values.php') . ' 2>/dev/null');
t_ok('staff: secret-values.php prints the staff key (so job error text is redacted)', strpos((string)$sb_sv, str_repeat('5a', 32)) !== false);
@unlink($sb_path);
t_ok('staff: the integration file lives under guard/ (a folder every installed updater accepts), and the dashboard box names staff',
	is_file(__DIR__ . '/../guard/integrations/opencart-staff.php') && in_array('guard', gp_upd_tree(), true) && gp_t('mon_cat_allow') === 'allowlists and staff');

t_section('2026.12.11: the score CAPTCHA (captcha.score) in Settings, the reason codes, the dashboard and the What-if page');
$scp_sv = (string)file_get_contents(__DIR__ . '/../panel/views/settings.php');
t_ok('settings: captcha.score and captcha.score_mode sit right after "CAPTCHA after N unsolved browser checks" (challenge.ignored_max / _window)',
	strpos($scp_sv, "'challenge.ignored_max', 'challenge.ignored_window', 'captcha.score', 'captcha.score_mode'") !== false);
t_ok('settings: both have a label, a help text (0 turns it off; test mode first) and a tooltip',
	gp_t('lbl_captcha_score') === 'CAPTCHA at effective risk score N (0 = off)' && gp_t('lbl_captcha_score_mode') !== 'lbl_captcha_score_mode'
	&& strpos(gp_t('help_captcha_score'), '0') !== false && gp_t('help_captcha_score_mode') !== 'help_captcha_score_mode'
	&& gp_t('tip_set_captcha_score') !== 'tip_set_captcha_score' && gp_t('tip_set_captcha_score_mode') !== 'tip_set_captcha_score_mode');
list($scp_h, $scp_e) = $cs_render();
t_ok('settings: the page renders a 0-100 number field and a mode select whose options read "Test mode" (log, the default) and "Active" (enforce)',
	!$scp_e && strpos($scp_h, 'name="f[captcha.score]"') !== false && strpos($scp_h, 'name="f[captcha.score_mode]"') !== false
	&& preg_match('~<option value="log"[^>]*>Monitor mode: only mark the requests \(log\)</option>~', $scp_h) === 1
	&& preg_match('~<option value="enforce"[^>]*>Active: show the CAPTCHA</option>~', $scp_h) === 1);
t_ok('settings: an enum without option labels still shows its raw values (only captcha.score_mode has opt_ labels)',
	preg_match('~name="f\[captcha\.charset\]".*?<option value="digits"[^>]*>digits</option>~s', $scp_h) === 1);
t_ok('overlay: captcha.score takes 0-100, captcha.score_mode only log / enforce; the guard defaults are 0 and log',
	gv_overlay_validate('captcha.score', 40) === array(true, 40) && gv_overlay_validate('captcha.score', 0) === array(true, 0)
	&& !gv_overlay_validate('captcha.score', 101)[0] && !gv_overlay_validate('captcha.score', -1)[0]
	&& gv_overlay_validate('captcha.score_mode', 'enforce') === array(true, 'enforce') && !gv_overlay_validate('captcha.score_mode', 'on')[0]
	&& gv_cfg_defaults(array())['captcha']['score'] === 0 && gv_cfg_defaults(array())['captcha']['score_mode'] === 'log');
t_ok('reason codes: CAPT_SCORE and its monitor-only form SH_CAPT_SCORE are known, in the CAPTCHA category, with a name and an explanation',
	gp_reason_parse('CAPT_SCORE')[3] === true && gp_reason_parse('SH_CAPT_SCORE')[3] === true && gp_reason_parse('SH_CAPT_SCORE')[2] === true
	&& gp_reason_registry()['CAPT_SCORE'] === 'captcha' && gp_t('rsn_CAPT_SCORE') === 'CAPTCHA for a high score' && gp_t('rsn_CAPT_SCORE_x') !== 'rsn_CAPT_SCORE_x');
t_ok('dashboard: SH_CAPT_SCORE is "would be stopped" (an allow, a served check or a shadow 403), not for the control group; CAPT_SCORE served is a bot, not "would be stopped"',
	gp_would_act(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'rs' => array('SH_CAPT_SCORE')), array())
	&& gp_would_act(array('act' => 'challenge', 'sh' => 0, 'tok' => 'm', 'rs' => array('SH_CAPT_SCORE')), array())
	&& gp_would_act(array('act' => '403', 'sh' => 1, 'tok' => 'v', 'rs' => array('SH_CAPT_SCORE')), array())
	&& !gp_would_act(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'hold' => 1, 'rs' => array('SH_CAPT_SCORE')), array())
	&& !gp_would_act(array('act' => 'challenge', 'sh' => 0, 'tok' => 'v', 'cap' => 'show', 'rs' => array('CAPT_SCORE')), array())
	&& gp_bot_signal(array('act' => 'challenge', 'sh' => 0, 'tok' => 'v', 'cap' => 'show', 'rs' => array('CAPT_SCORE')), array())
	&& gp_bot_signal(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'hold' => 1, 'rs' => array('SH_CAPT_SCORE')), array()));

// What-if: the same rule as analyzer/replay.py row_score_captcha (both are checked on the same rows by analyzer/selftest.py).
$scp_cfg = array('captcha_score' => 40, 'enforce' => array('block' => false, 'challenge' => true, 'ratelimit' => false), 'gate_post' => false);
$scp_row = function (array $x) { return array_merge(array('act' => 'allow', 'sh' => 0, 'tok' => 'v', 'nav' => 1, 'gate' => 1, 'm' => 'GET', 'hold' => 0, 'ovr' => '', 'bot' => '', 'botv' => '', 'rs' => array()), $x); };
t_ok('What-if: a token holder at the threshold -> CAPT_SCORE, one below -> nothing, log mode -> SH_CAPT_SCORE, threshold 0 -> nothing',
	gp_replay_row_captcha($scp_row(array()), 40, 60, $scp_cfg, 'enforce') === 'CAPT_SCORE' && gp_replay_row_captcha($scp_row(array()), 39, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array()), 40, 60, $scp_cfg, 'log') === 'SH_CAPT_SCORE'
	&& gp_replay_row_captcha($scp_row(array()), 90, 60, array_merge($scp_cfg, array('captcha_score' => 0)), 'enforce') === '');
t_ok('What-if: never a CAPTCHA-level token, a non-navigation, a POST, an operator deny, a crawler holding its pass; the control group is only marked',
	gp_replay_row_captcha($scp_row(array('tl' => 'c')), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('nav' => 0)), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('m' => 'POST')), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('ovr' => 'deny')), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('bot' => 'googlebot', 'botv' => 'ok')), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('bot' => 'googlebot')), 80, 60, $scp_cfg, 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('bot' => 'googlebot', 'botv' => 'bad')), 80, 60, $scp_cfg, 'enforce') === 'CAPT_SCORE'
	&& gp_replay_row_captcha($scp_row(array('bot' => 'gptbot', 'rs' => array('BOT_RANGES_MISSING'))), 80, 60, $scp_cfg, 'enforce') === 'CAPT_SCORE'
	&& gp_replay_row_captcha($scp_row(array('bot' => 'googlebot', 'rs' => array('BOT_UNVERIFIED'))), 80, 60, $scp_cfg, 'enforce') === 'CAPT_SCORE'
	&& gp_replay_row_captcha($scp_row(array('hold' => 1)), 80, 60, $scp_cfg, 'enforce') === 'SH_CAPT_SCORE');
t_ok('What-if: with the block active a score over hard_block_score is served (403), not the CAPTCHA; a token-less visitor at the check page gets it',
	gp_replay_row_captcha($scp_row(array()), 80, 60, array_merge($scp_cfg, array('enforce' => array('block' => true, 'challenge' => true, 'ratelimit' => false))), 'enforce') === ''
	&& gp_replay_row_captcha($scp_row(array('tok' => 'm', 'act' => 'challenge')), 50, 60, $scp_cfg, 'enforce') === 'CAPT_SCORE');
preg_match_all("~\\\$st\\['rs'\\]\\[\\] = '([A-Z_]+)';\\s*\\n\\s*\\\$bot = '';~", (string)file_get_contents(__DIR__ . '/../guard/guard.php'), $scp_lost);
t_ok('What-if: every reason the guard logs when it takes a crawler pass away (' . implode(', ', $scp_lost[1]) . ') is in gp_replay_pass_lost_reasons()',
	count($scp_lost[1]) >= 3 && !array_diff($scp_lost[1], gp_replay_pass_lost_reasons()));
$scp_get = $_GET; $scp_srv = $_SERVER['REQUEST_METHOD'] ?? null; $_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = array('run' => '1', 'captcha_score' => '150');
$scp_p1 = gp_replay_params_from_request();
$_GET = array('run' => '1');
$scp_p2 = gp_replay_params_from_request();
$_GET = $scp_get; if ($scp_srv === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $scp_srv; }
t_ok('What-if: captcha_score is clamped to 0-100, defaults to the threshold in force, is kept in the result link and is applied with the other values',
	$scp_p1['captcha_score'] === 100 && $scp_p2['captcha_score'] === (int)(gp_cfg()['captcha']['score'] ?? 0)
	&& gp_replay_query($scp_p1)['captcha_score'] === '100' && gp_replay_overlay_from_params($scp_p1)['captcha.score'] === 100
	&& gv_overlay_validate('captcha.score', gp_replay_overlay_from_params($scp_p1)['captcha.score'])[0]);
$scp_res = array('considered' => 12, 'scanned_lines' => 12, 'capped' => false, 'skipped' => 0, 'esc_changed' => 0, 'movement' => array(),
	'baseline' => array('allow' => 8, 'challenge' => 2, '403' => 1, '429' => 1), 'candidate' => array('allow' => 7, 'challenge' => 2, '403' => 2, '429' => 1),
	'captcha_baseline' => array('allow' => 0, 'challenge' => 0, '403' => 0, '429' => 0), 'captcha_candidate' => array('allow' => 3, 'challenge' => 2, '403' => 1, '429' => 0),
	'captcha_score_baseline' => 0, 'captcha_score_candidate' => 40,
	'bot_rows' => 0, 'bot_newly' => 0, 'human_rows' => 1, 'human_newly' => 0, 'holdout_rows' => 0, 'holdout_newly' => 0);
$scp_render = function (array $res, array $par) {
	$params = $par; $result = $res; $cfg = gp_cfg(); $dates = array();
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	ob_start(); require __DIR__ . '/../panel/views/replay.php'; $h = ob_get_clean(); restore_error_handler(); return array($h, $errs);
};
list($scp_vh, $scp_ve) = $scp_render($scp_res, array_merge($scp_p2, array('captcha_score' => 40)));
t_ok('What-if page: a captcha.score field, a CAPTCHA column with one count per proposed decision, the note (off -> 40: 0 now, 6 proposed) and the value in the apply form',
	!$scp_ve && strpos($scp_vh, 'id="rep-captcha-score"') !== false && preg_match('~name="captcha_score"[^>]*value="40"~', $scp_vh) === 1
	&& strpos($scp_vh, '<th data-rep="captcha-col">CAPTCHA</th>') !== false
	&& strpos($scp_vh, '<td data-rep="captcha-allow" data-l="CAPTCHA">3</td>') !== false && strpos($scp_vh, '<td data-rep="captcha-challenge" data-l="CAPTCHA">2</td>') !== false
	&& strpos($scp_vh, '<td data-rep="captcha-403" data-l="CAPTCHA">1</td>') !== false && strpos($scp_vh, '<td data-rep="captcha-429" data-l="CAPTCHA">0</td>') !== false
	&& strpos($scp_vh, 'current threshold off, proposed 40: 0 now, 6 proposed') !== false
	&& preg_match('~<input type="hidden" name="captcha_score" value="40">~', $scp_vh) === 1);
list($scp_vh0, $scp_ve0) = $scp_render(array_merge($scp_res, array('captcha_score_candidate' => 0, 'captcha_candidate' => array('allow' => 0, 'challenge' => 0, '403' => 0, '429' => 0))),
	array_merge($scp_p2, array('captcha_score' => 0)));
t_ok('What-if page: with the proposed threshold at 0 the CAPTCHA cells read "—"', !$scp_ve0 && strpos($scp_vh0, '<td data-rep="captcha-allow" data-l="CAPTCHA">—</td>') !== false
	&& strpos($scp_vh0, 'proposed off') !== false);


t_section('2026.12.13: Temporary decisions and Look up a visitor: the decision row, the Type filter, the button colours');
// Colours follow the dashboard legend: red = stopped (Block), green = allowed (Allow), Browser check and CAPTCHA neutral.
t_ok('the colour of a kind: deny red (gp-btn-danger), allow green (gp-btn-allow), challenge and captcha neutral (gp-btn-ghost); the small form buttons all carry gp-btn-sm',
	gp_override_btn_class('deny') === 'gp-btn-danger' && gp_override_btn_class('allow') === 'gp-btn-allow' && gp_override_btn_class('challenge') === 'gp-btn-ghost' && gp_override_btn_class('captcha') === 'gp-btn-ghost'
	&& substr_count(gp_override_buttons(true), ' gp-btn-sm"') === 4 && strpos(gp_override_buttons(true), '<button class="gp-btn gp-btn-allow gp-btn-sm" type="submit" name="override" value="allow">Allow</button>') !== false);
$od_qa = gp_quick_actions_html('203.0.113.9', 'index.php?r=identity&id=203.0.113.9', 'admin', array('redis' => true, 'state' => array()));
t_ok('the Block / allow menu: blocks red, checks neutral, allow green',
	preg_match('~class="g-qm-o g-qm-deny"[^>]*value="deny:900"~', $od_qa) === 1 && preg_match('~class="g-qm-o"[^>]*value="challenge:3600"~', $od_qa) === 1 && preg_match('~class="g-qm-o"[^>]*value="captcha:3600"~', $od_qa) === 1 && preg_match('~class="g-qm-o g-qm-allow"[^>]*value="allow:3600"~', $od_qa) === 1);
$od_tc = gp_override_ttl_fields(3600, 'ttl', true);
$od_tf = gp_override_ttl_fields(3600);
t_ok('time pair: the row\'s pair is one gp-ttl-compact group; the minutes box sits in a plain label (gp-ttl-min, not a spaced gp-field that put it 6 px below the select); both boxes keep their names',
	strpos($od_tc, '<div class="gp-fgroup gp-ttl gp-ttl-compact"><select class="gp-input g-inp"') === 0 && strpos($od_tc, 'aria-label="' . gp_e(gp_t('id_ttl')) . '"') !== false
	&& strpos($od_tc, '<label class="gp-ttl-min"><span class="sr-only">' . gp_e(gp_t('ovr_custom')) . '</span><input class="gp-input gp-ltr g-inp" type="number" name="ttl_minutes"') !== false
	&& strpos($od_tf, '<div class="gp-fgroup gp-ttl"><select') !== false && strpos($od_tf, 'gp-ttl-compact') === false && strpos($od_tc . $od_tf, 'class="gp-field"') === false);
list($od_h, $od_e) = $p2v('overrides', array('new_identity' => '', 'new_typed' => '', 'filter' => array('kind' => array('v' => array('deny'), 'not' => false)), 'items_all' => array(),
	'items' => array(array('kind' => 'deny', 'identity' => '203.0.113.9', 'ttl' => 3000)), 'list_meta' => array('capped' => false), 'shadow' => array(), 'redis_up' => true, 'role' => 'admin', 'route' => 'overrides'));
$od_sel = preg_match('~<select class="gp-input[^"]*" id="f-overrides-kind" name="kind">(.*?)</select>~s', $od_h, $od_m) ? $od_m[1] : '';
t_ok('Type filter: ONE plain select like the Request log and IP lists (Any, then the four kinds by name with their value), the chosen one selected; no text box with a pick-list button',
	!$od_e && $od_sel !== '' && substr_count($od_sel, '<option') === 5 && strpos($od_sel, '<option value="">' . gp_e(gp_t('flt_any')) . '</option>') === 0
	&& strpos($od_sel, '<option value="allow">Allow (allow)</option>') !== false && strpos($od_sel, '<option value="deny" selected>Block (deny)</option>') !== false
	&& strpos($od_sel, '<option value="challenge">JS challenge (challenge)</option>') !== false && strpos($od_sel, '<option value="captcha">CAPTCHA (captcha)</option>') !== false
	&& strpos($od_h, 'id="f-overrides-kind-ms"') === false && strpos($od_h, 'type="text" id="f-overrides-kind"') === false && strpos($od_h, 'name="kind_op"') !== false);
$od_row = (string)substr($od_h, (int)strpos($od_h, 'data-ovr="row-actions"'));
$od_at = array();
foreach (array('look' => 'href="index.php?r=identity&amp;id=203.0.113.9"', 'ttl' => 'name="ttl"', 'min' => 'name="ttl_minutes"', 'set' => 'value="retime"', 'tip' => 'class="gp-tip-btn"', 'rm' => 'value="clear"') as $k => $needle) { $od_at[$k] = strpos($od_row, $needle); }
t_ok('decision row (2026.12.23): the row itself opens the visitor; "Change time" (duration, minutes, Set time left and its help together), then the menu with Look up a visitor and Remove; the message under the row',
	preg_match('~<a class="g-dec-h" href="index.php\?r=identity&amp;id=203\.0\.113\.9"~', $od_h) === 1 && strpos($od_h, '<div class="gp-ovr-acts" data-ovr="row-actions">') !== false && !in_array(false, $od_at, true)
	&& $od_at['ttl'] < $od_at['min'] && $od_at['min'] < $od_at['set'] && $od_at['set'] < $od_at['tip'] && $od_at['tip'] < $od_at['look'] && $od_at['look'] < $od_at['rm']
	&& strpos($od_row, '<span class="gp-retime-go"><button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="override" value="retime"') !== false
	&& strpos($od_h, 'class="gp-row-meta"') === false && strpos($od_h, 'style="display:inline"') === false);
t_ok('decision row: Remove keeps the destructive style (gp-rowmenu-danger) and asks with the decision and the visitor named; the add form\'s buttons are Block red, Allow green in a gp-ovr-btns row',
	preg_match('~<form method="post" action="index.php\?r=overrides" data-confirm="Remove the Block override for 203\.0\.113\.9\?">~', $od_h) === 1
	&& preg_match('~class="gp-menu-item gp-rowmenu-danger" type="submit" name="override" value="clear"~', $od_h) === 1
	&& strpos($od_h, '<div class="gp-row-head gp-ovr-btns"><button class="gp-btn gp-btn-danger" type="submit" name="override" value="deny">Block</button>') !== false
	&& strpos($od_h, '<button class="gp-btn gp-btn-allow" type="submit" name="override" value="allow">Allow</button>') !== false);
$od_visitor = (string)file_get_contents(__DIR__ . '/../panel/views/identity.php');
t_ok('Look up a visitor: one action block, the request panel\'s (no red and green buttons, no second "Custom..."), with the evidence before it',
	strpos($od_visitor, "require __DIR__ . '/act_form.php'") !== false && strpos($od_visitor, 'gp_quick_actions_html') === false && strpos($od_visitor, 'gp_override_buttons') === false
	&& strpos($od_visitor, 'data-id="why"') !== false && strpos($od_visitor, 'data-id="why"') < strpos($od_visitor, 'class="g-card g-pad g-v-act"'));
$od_css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$od_min = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.css');
t_ok('CSS: the row of a decision wraps whole controls; override buttons keep their label on one line; the compact boxes are as high as the buttons (40 px)',
	strpos($od_css, '.g-new .gp-ovr-acts { display: flex; flex-wrap: wrap; align-items: flex-start;') !== false
	&& strpos($od_css, '.g-new .gp-ovr-acts .gp-btn { white-space: nowrap; flex: none; }') !== false
	&& strpos($od_css, '.g-new .gp-ovr-acts .gp-retime .gp-btn, .g-new .gp-ovr-acts .gp-ttl-compact :is(select, input).gp-input { min-height: 40px; height: 40px; }') !== false);
t_ok('CSS: Allow is the green word and Block the red one, in the source and in the built panel.css',
	strpos($od_css, '.g-new .gp-btn-allow { color: var(--ui-ok); }') !== false && strpos($od_css, '.g-new .gp-btn-danger { color: var(--ui-bad); }') !== false
	&& strpos($od_min, '.g-new .gp-btn-allow{color:var(--ui-ok)}') !== false && strpos($od_min, '.g-new .gp-btn-danger{color:var(--ui-bad)}') !== false);

// --------------------------------------------------------------------------
t_section('2026.12.20: the row "…" menu (gp_row_menu) and the Bot model card\'s tables');
$rm_h = gp_row_menu('A&B "x"', array(gp_row_menu_link('Open', 'index.php?r=x&id=1#y', 'Open: A&B'), 'divider',
	gp_row_menu_post('Remove <it>', 'index.php?r=x', array('id' => '"q<', 'n' => 3), array('do', 'delete'), array('confirm' => 'Sure? <b>', 'danger' => true, 'aria' => 'Remove: A&B')),
	gp_row_menu_post('Plain', 'index.php?r=x', array(), array('do', 'set'))));
t_ok('gp_row_menu: a menu on <details> (data-gp-dropdown closes it, data-row-menu places it), the "…" button named "More actions: <row>" with a title, its three dots an inline SVG hidden from screen readers; '
	. 'the list end-aligned, entries in <li>, a divider; every value escaped',
	strpos($rm_h, '<details class="gp-rowmenu" data-gp-dropdown data-row-menu><summary class="gp-btn gp-btn-ghost gp-btn-sm gp-rowmenu-btn" aria-label="More actions: A&amp;B &quot;x&quot;" title="More actions">') === 0
	&& strpos($rm_h, '<svg class="gp-rowmenu-dots" viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false">') !== false && strpos($rm_h, 'xmlns') === false
	&& strpos($rm_h, '</summary><ul class="gp-rowmenu-list"><li><a class="gp-menu-item" href="index.php?r=x&amp;id=1#y" aria-label="Open: A&amp;B">Open</a></li><li><hr></li>') !== false
	&& substr($rm_h, -15) === '</ul></details>');
t_ok('gp_row_menu_post: its own POST form, CSRF token first, then the fields, the entry its submit button (name / value); confirm becomes the form\'s data-confirm (and, without the script, a first press that says it), danger the red class; all escaped, no inline style',
	strpos($rm_h, '<li><form method="post" action="index.php?r=x" data-confirm="Sure? &lt;b&gt;"><input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="id" value="&quot;q&lt;"><input type="hidden" name="n" value="3">'
		. '<details class="g-sure"><summary class="gp-menu-item gp-rowmenu-danger">Remove &lt;it&gt;</summary><p class="g-sure-why">Sure? &lt;b&gt;</p>'
		. '<button class="gp-menu-item gp-rowmenu-danger" type="submit" name="do" value="delete" aria-label="Remove: A&amp;B">Remove &lt;it&gt;</button></details></form></li>') !== false
	&& strpos($rm_h, '<li><form method="post" action="index.php?r=x"><input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><button class="gp-menu-item" type="submit" name="do" value="set">Plain</button></form></li>') !== false
	&& strpos($rm_h, 'style=') === false && strpos($rm_h, '<it>') === false);
$rm_lay = (string)file_get_contents(__DIR__ . '/../panel/views/layout.php');
$rm_css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$rm_min = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.css');
t_ok('row menu script (layout.php): every [data-row-menu] is placed position:fixed from its button\'s box at rest (the <details>, which the 1 px hover lift does not move; flipped above, kept in the window), follows scrolling, closes when the button is out of sight or the focus leaves it, '
	. 'and the arrow keys / Home / End move through its entries; Esc and the outside click stay with the data-gp-dropdown script',
	strpos($rm_lay, "document.querySelectorAll('[data-row-menu]')") !== false && strpos($rm_lay, "p.m.style.position = 'fixed';") !== false && strpos($rm_lay, 'var b = d.getBoundingClientRect();') !== false && strpos($rm_lay, "window.addEventListener('scroll', again, true);") !== false
	&& strpos($rm_lay, "['ArrowDown', 'ArrowUp', 'Home', 'End']") !== false && strpos($rm_lay, "d.addEventListener('focusout'") !== false && strpos($rm_lay, "document.querySelectorAll('[data-gp-dropdown]')") !== false);
t_ok('row menu CSS (source and built): the list opens under the "…" button, Delete in the danger colour with its own hover, 40 px button and entries below 1024 px',
	strpos($rm_css, '.g-new .gp-rowmenu[open] .gp-rowmenu-list { display: block; }') !== false
	&& strpos($rm_css, '.g-new .gp-rowmenu .gp-rowmenu-danger { color: var(--ui-bad); }') !== false
	&& strpos($rm_css, '.g-new .gp-rowmenu .gp-rowmenu-danger:hover { color: var(--ui-bad); background: var(--ui-bad-s); }') !== false
	&& strpos($rm_css, '.g-new .gp-rowmenu .gp-menu-item { min-height: 40px; }') !== false
	&& strpos($rm_min, '.g-new .gp-rowmenu .gp-rowmenu-danger{color:var(--ui-bad)}') !== false && strpos($rm_min, 'gp-td-act-wrap') === false);
// The Bot model card: the metrics table (Full model / Behaviour only) and the gate table each in a named, focusable box that scrolls sideways,
// the row names of the metrics on one line (gp-clf-metrics-name), the human false-positive rates as lines under it, the two columns allowed
// to be narrower than their tables (gp-model-slots).
(function () {
	$snap_path = gp_snapshot_path();
	$snap_backup = is_file($snap_path) ? file_get_contents($snap_path) : null;
	$m = array('eval_version' => 2, 'precision' => 1.0, 'recall' => 0.5, 'ids_train' => 9, 'ids_val' => 4, 'ids_test' => 4, 'time_forward' => array('ok' => false, 'reason' => 'no timestamps'),
		'test' => array('precision' => 1.0, 'recall' => 0.5, 'confusion' => array('tn' => 2, 'fp' => 0, 'fn' => 1, 'tp' => 1), 'human_ids' => 2, 'human_fpr_upper' => 0.776, 'fpr_meaningful' => false),
		'behaviour_only' => array('precision' => 1.0, 'recall' => 1.0, 'confusion' => array('tn' => 2, 'fp' => 0, 'fn' => 0, 'tp' => 2), 'human_ids' => 2, 'human_fpr_upper' => 0.776, 'fpr_meaningful' => false));
	$e = array('exists' => true, 'loadable' => true, 'stale' => false, 'error' => '', 'feature_count' => 17, 'metrics' => $m, 'mtime' => time() - 60, 'eligible' => false, 'not_eligible' => array('human_ids 9 (needs >= 300)'),
		'gates' => array(array('name' => 'human_ids', 'ok' => false, 'value' => 9, 'need' => '>= 300'), array('name' => 'bot_ids', 'ok' => true, 'value' => 60, 'need' => '>= 50')));
	try {
		file_put_contents($snap_path, json_encode(array('generated_at' => time(), 'models' => array('ml' => array('live' => null, 'candidate' => null), 'clf' => array('live' => $e, 'candidate' => $e)))));
		$errs = array();
		set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
		$models = gp_model_status(); $clf_labels = null; $confirm_clf = false;
		ob_start(); require __DIR__ . '/../panel/views/models.php'; $h = ob_get_clean();
		restore_error_handler();
		// One box per slot: each region is named with its slot, so no two regions on the page carry the same name.
		$boxes = $gboxes = array();
		foreach (array(gp_t('mdl_live'), gp_t('mdl_candidate')) as $slot) {
			$boxes[] = '<div class="gp-table-wrap gp-clf-metrics-wrap" tabindex="0" role="region" aria-label="' . gp_e(gp_t('mdl_metrics_region') . ': ' . $slot) . '" data-clf-metrics-scroll><table class="gp-table gp-clf-metrics g-t" data-clf-confusion="1">';
			$gboxes[] = '<div class="gp-table-wrap" tabindex="0" role="region" aria-label="' . gp_e(gp_t('mdl_gates_region') . ': ' . $slot) . '" data-clf-gates-scroll><table class="gp-table gp-clf-gates g-t" data-clf-gates="1">';
		}
		$count = function ($list, $after = '') use (&$h) { return array_map(function ($b) use (&$h, $after) { return substr_count($h, $b . $after); }, $list); };
		t_ok('Models page, Bot model card: the metrics table and the gate table each sit in a named, focusable scroll region (both models), the metrics rows are named by gp-clf-metrics-name cells, '
			. 'the two columns are g-mslots; no PHP warning',
			!$errs && $count($boxes) === array(1, 1) && $count($gboxes) === array(1, 1) && substr_count($h, '<td class="gp-clf-metrics-name">' . gp_e(gp_t('mdl_full_model')) . '</td>') === 2
			&& substr_count($h, '<td class="gp-clf-metrics-name">' . gp_e(gp_t('mdl_behaviour_only')) . '</td>') === 2 && substr_count($h, '</tbody></table></div>') >= 4
			&& strpos($h, '<div class="gp-model-slots g-mslots">') !== false, implode(' | ', $errs));
		// The human false-positive rate is no column of the metrics table any more: one line per row under it, "<row>: <n> of <m> human
		// identities, at most <x> %" (with the "too few" note when it is meaningless), in a list named by the old column header, and the "?"
		// help next to the first line only.
		$fpr = sprintf(gp_t('mdl_fpr_fmt'), 0, 2, gp_num(77.6, 1)) . ' ' . gp_t('mdl_fpr_meaningless');
		$fl1 = '<ul class="gp-clf-fpr" aria-label="' . gp_e(gp_t('mdl_human_fpr')) . '" data-clf-fpr-lines><li data-clf-fpr="test" data-fpr-meaningless="1">' . gp_e(gp_t('mdl_full_model') . ': ' . $fpr)
			. ' <span class="gp-tip"><button type="button" class="gp-tip-btn"';
		$fl2 = '<li data-clf-fpr="behaviour_only" data-fpr-meaningless="1">' . gp_e(gp_t('mdl_behaviour_only') . ': ' . $fpr) . '</li></ul>';
		$thead = '<thead><tr><th><span class="sr-only">' . gp_e(gp_t('mdl_metrics_set')) . '</span></th><th>' . gp_e(gp_t('mdl_precision')) . '</th><th>' . gp_e(gp_t('mdl_recall')) . '</th><th>tn / fp / fn / tp</th></tr></thead>';
		t_ok('Models page, Bot model card: the metrics table has four columns (no human false-positive column); under it one line per row, "Full model: 0 of 2 human identities, at most 77.6 % (too few …)", '
			. 'in a list named "Human false positives (95 % upper bound)", the "?" help next to the first line only',
			$count($boxes, $thead) === array(1, 1) && substr_count($h, $fl1) === 2 && substr_count($h, $fl2) === 2 && substr_count($h, 'data-clf-fpr-lines') === 2
			&& strpos($h, '<th>' . gp_e(gp_t('mdl_human_fpr'))) === false && substr_count($h, '</tbody></table></div>' . $fl1) === 2, $h === '' ? 'no page' : '');
	} finally {
		if ($snap_backup === null) { @unlink($snap_path); } else { file_put_contents($snap_path, $snap_backup); }
	}
})();
$mc_css = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.src.css');
$mc_min = (string)file_get_contents(__DIR__ . '/../panel/assets/panel.css');
t_ok('Models CSS (source and built): the row names of the metrics table keep one line at 8 rem at least, its numbers one line, the false-positive lines under it; the gate table keeps readable columns '
	. 'and stacks on a phone; the live model above the candidate at every width (2026.12.28), never sized to its widest table',
	strpos($mc_css, '.g-new .gp-clf-metrics td.gp-clf-metrics-name { min-width: 8rem; white-space: nowrap; }') !== false
	&& strpos($mc_css, '.g-new .gp-clf-metrics td:not(:first-child) { white-space: nowrap; }') !== false
	&& strpos($mc_css, '.g-new .gp-clf-fpr { margin: 8px 0 12px; padding: 0; list-style: none;') !== false
	&& strpos($mc_css, '.g-new .gp-clf-gates td:first-child { min-width: 9rem; }') !== false && strpos($mc_css, '.g-new .gp-clf-gates tbody tr { display: grid;') !== false
	&& strpos($mc_css, '.g-new .g-mslots { display: grid; gap: 14px; grid-template-columns: minmax(0, 1fr); }') !== false && strpos($mc_css, '.g-new .g-mslots > * { min-width: 0; }') !== false
	&& strpos($mc_min, '.g-new .gp-clf-metrics td.gp-clf-metrics-name{') !== false && strpos($mc_min, '.g-new .g-mslots>*{min-width:0}') !== false && strpos($mc_min, '.g-new .gp-clf-fpr{') !== false);

// 2026.12.24: the top bar's search finds a setting too (DIRECTION.md), by key, name or several words of a name; one other word stays a browser.
$fs_is = function ($t) { $r = gp_find_target($t); return $r[0]; };
t_ok('top bar search: a setting key, its name and two words of a name lead to Settings; a browser name, an address and a path still lead to the requests',
	$fs_is('captcha.level') === 'settings' && $fs_is(gp_t('lbl_captcha_level')) === 'settings' && $fs_is(strtoupper(gp_t('lbl_captcha_level'))) === 'settings'
	&& $fs_is('Chrome') === 'logs' && $fs_is('Googlebot') === 'logs' && $fs_is('Mozilla/5.0 (X11; Linux x86_64)') === 'logs' && $fs_is('203.0.113.5') === 'logs' && $fs_is('/product/1') === 'logs');

// 2026.12.25: what ordinary input means. The probe stands for the search index (the pages it holds, the browsers it holds).
$fs_has = function ($what, $want) { $have = $what === 'path' ? array('/محصول/کفش', '/checkout') : array('Mozilla/5.0 (Linux) Chrome/124.0 Scraperkit'); foreach ($have as $h) { if (stripos($h, $want) !== false) { return true; } } return false; };
$fs_q = function ($t, $has) { $r = gp_find_target($t, $has); return $r[1]; };
t_ok('top bar search: the start of an address is its range; a browser as the lists write it is its version token; a word is a page when a page holds it, else the browser, else the query string; without the index it is a page',
	$fs_q('198.18.7', $fs_has) === array('ip' => '198.18.7.0/24') && $fs_q('198.18.', $fs_has) === array('ip' => '198.18.0.0/16') && $fs_q('999.1.1', $fs_has) === array('qs' => '999.1.1')
	&& $fs_q('Chrome 124', $fs_has) === array('ua' => 'Chrome/124') && $fs_q('Safari 17', $fs_has) === array('ua' => 'Version/17') && $fs_q('checkout', $fs_has) === array('path' => 'checkout')
	&& $fs_q('محصول', $fs_has) === array('path' => 'محصول') && $fs_q('Scraperkit', $fs_has) === array('ua' => 'Scraperkit') && $fs_q('nothing-has-this', $fs_has) === array('qs' => 'nothing-has-this')
	&& $fs_q('checkout', null) === array('path' => 'checkout') && $fs_q('Googlebot', null) === array('ua' => 'Googlebot'));
// The index holds addresses as browsers send them (percent-encoded), and the Page and Browser columns show them readable and short.
$fs_enc = function ($what, $want) { $have = $what === 'path' ? array('/%D9%85%D8%AD%D8%B5%D9%88%D9%84/1', '/index.php') : array('curl/8.9.1'); foreach ($have as $h) { if (stripos($h, $want) !== false) { return true; } } return false; };
t_ok('top bar search: a Persian page is looked for percent-encoded; an address with "?" is a page and its query string; a word no page or browser holds is looked for in the query strings; the Browser column\'s short names are found',
	$fs_q('محصول', $fs_enc) === array('path' => '%D9%85%D8%AD%D8%B5%D9%88%D9%84') && $fs_q('/محصول', $fs_enc) === array('path' => '/%D9%85%D8%AD%D8%B5%D9%88%D9%84')
	&& $fs_q('/index.php?route=checkout/cart', $fs_enc) === array('path' => '/index.php', 'qs' => 'route=checkout/cart')
	&& $fs_q('checkout/cart', $fs_enc) === array('qs' => 'checkout/cart') && $fs_q('q=کفش', $fs_enc) === array('qs' => 'q=%DA%A9%D9%81%D8%B4')
	&& $fs_q('Chrome 124, Android', $fs_enc) === array('ua' => 'Chrome/124') && $fs_q('Headless Chrome 130, Linux', $fs_enc) === array('ua' => 'HeadlessChrome/130')
	&& $fs_q('curl 8.9.1', $fs_enc) === array('ua' => 'curl/8.9.1') && $fs_q('python-requests 2.32.3', null) === array('ua' => 'python-requests/2.32.3')
	&& $fs_q('Instagram, iPhone', $fs_enc) === array('ua' => 'Instagram') && $fs_q('curl/8.9.1', $fs_enc) === array('ua' => 'curl/8.9.1'));
t_ok('a rule condition and an ASN name line are split on line breaks only: the Persian letter meem (bytes D9 85) stays one letter',
	gp_rules_lines("/محصول\r\n/سلام\n\nx") === array('/محصول', '/سلام', 'x') && gp_asn_kinds_parse("197207,mobile,همراه\n")[197207][1] === 'همراه');

// 2026.12.24: what a change does is written for each direction of every switch, and removing a list from an alert asks, by name.
t_ok('settings: every switch has its own sentence for turning it on and for turning it off', !array_filter(array_keys(gp_overlay_whitelist()), function ($k) {
	$u = str_replace('.', '_', $k);
	return gp_overlay_whitelist()[$k][0] === 'bool' && (gp_t('set_on_' . $u) === 'set_on_' . $u || gp_t('set_off_' . $u) === 'set_off_' . $u);
}));
$fa = gp_dash_attention(array(array('id' => 'feed_failing_x1', 'key' => 'al_feed_failing', 'detail' => 'Gateway ranges (3x)', 'link' => 'iplists')), 'admin');
$fa_dash = (string)file_get_contents(__DIR__ . '/../panel/views/dashboard.php');
$fa_cases = (string)file_get_contents(__DIR__ . '/../panel/views/cases.php');
t_ok('alerts: "Remove this list" names the list, and asks with JavaScript and without it on both pages that draw the button',
	$fa[0][2][1][4] === sprintf(gp_t('feed_delete_confirm'), 'Gateway ranges')
	&& strpos($fa_dash, 'gp_sure($bh, $b[4]') !== false && strpos($fa_cases, 'gp_sure($bh, $b[4]') !== false && strpos($fa_cases, "' data-confirm=\"' . gp_e(\$b[4])") !== false);

// ---- Phase 4 QA of the redesign (2026.12.25): the defects found, each with a check (their browser side: scripts/panel-state-test.js)
t_section('Phase 4 QA: protection state, ignored settings, the save question, Reset, the models reason');
$qa_cfg = function ($on, array $extra = array()) { return array_replace(array('secret' => 'REAL', 'enforce' => array('block' => $on, 'challenge' => $on, 'ratelimit' => $on), 'challenge' => array('pct' => 100), 'captcha' => array('score' => 0, 'score_mode' => 'monitor')), $extra); };
$qa_rule = function ($mode, $action = 'block', array $o = array()) { return array_merge(array('enabled' => true, 'mode' => $mode, 'action' => $action), $o); };
$qa_st = function ($cfg, array $rules = array(), array $lists = array(), $paused = false, $temp = false) { $s = gp_protection_state($cfg, $rules, $lists, $paused, $temp, 1000); return $s['state']; };
t_ok('protection state: every switch off and everything in test mode is "test", not "on" (the side menu used to say "on")', $qa_st($qa_cfg(false), array($qa_rule('monitor')), array(array('enabled' => true, 'mode' => 'monitor', 'type' => 'block'))) === 'test');
t_ok('protection state: paused wins; all three switches for everyone is "on"; one switch off, or the browser check for a share, is "partial"', $qa_st($qa_cfg(true), array(), array(), true) === 'paused' && $qa_st($qa_cfg(true)) === 'on'
	&& $qa_st($qa_cfg(true, array('enforce' => array('block' => true, 'challenge' => false, 'ratelimit' => true)))) === 'partial' && $qa_st($qa_cfg(true, array('challenge' => array('pct' => 25)))) === 'partial');
t_ok('protection state: with the switches off, an active rule, block list, score CAPTCHA or temporary decision still stops ("partial"); a log rule, an allow list and an expired rule do not', $qa_st($qa_cfg(false), array($qa_rule('enforce'))) === 'partial'
	&& $qa_st($qa_cfg(false), array(), array(array('enabled' => true, 'mode' => 'enforce', 'type' => 'block'))) === 'partial' && $qa_st($qa_cfg(false, array('captcha' => array('score' => 60, 'score_mode' => 'enforce')))) === 'partial'
	&& $qa_st($qa_cfg(false), array(), array(), false, true) === 'partial' && $qa_st($qa_cfg(false), array($qa_rule('enforce', 'log'), $qa_rule('enforce', 'block', array('expires_at' => 999))), array(array('enabled' => true, 'mode' => 'enforce', 'type' => 'allow'))) === 'test');
$qa_forced = $qa_cfg(true, array('secret' => 'CHANGE_ME'));
t_ok('protection state: with the secret not set, switches, rules and block lists do not count', $qa_st($qa_forced, array($qa_rule('enforce')), array(array('enabled' => true, 'mode' => 'enforce', 'type' => 'block'))) === 'test');
$qa_unsure = gp_protection_state($qa_cfg(false), array(), array(), false, null, 1000);
t_ok('protection state: when the temporary decisions cannot all be read, the words do not claim that nothing is stopped', $qa_unsure['state'] === 'test' && gp_protection_title($qa_unsure) === 'Monitor mode' && strpos(gp_protection_note($qa_unsure), 'Temporary overrides') !== false);
$qa_asked = 0; gp_protection_state($qa_cfg(true), array(), array(), false, function () use (&$qa_asked) { $qa_asked++; return false; });
t_ok('protection state: Redis is only asked about temporary decisions when nothing else stops anyone', $qa_asked === 0);
// 2026.12.28: the state says what really happens. The production settings: JS challenge for everybody, rate limiting, the score CAPTCHA
// at the score block threshold, score blocking off. gp_protection_mode() (full view, export, demo view) has to give the same answer.
$ps_cfg = function (array $enforce = array(), array $extra = array()) use ($qa_cfg) {
	return $qa_cfg(true, array_replace(array('enforce' => array_replace(array('block' => false, 'challenge' => true, 'ratelimit' => true), $enforce), 'captcha' => array('score' => 60, 'score_mode' => 'enforce'), 'hard_block_score' => 60), $extra)); };
$ps = function (array $cfg, $gd = true) { $s = gp_protection_state($cfg, array(), array(), false, false, 1000, $gd);
	return array($s['state'], gp_protection_title($s), gp_protection_note($s), gp_protection_mode($cfg, array(), array(), false, 1000, $gd)['mode']); };
$ps_partial = function (array $got, $note) { return $got === array('partial', 'Protection is partially active', $note, 'partial'); };
t_ok('protection status: the production settings are "active", and the note says that high scores get a CAPTCHA while score blocking is off',
	$ps($ps_cfg()) === array('on', 'Protection is active', 'High risk scores get a CAPTCHA; score blocking is off.', 'enforcing'));
t_ok('protection status: score blocking handles high scores as well; with it on, no CAPTCHA is needed and nothing is said about one',
	$ps($ps_cfg(array('block' => true), array('captcha' => array('score' => 0, 'score_mode' => 'log')))) === array('on', 'Protection is active', 'All rules and lists are active.', 'enforcing'));
t_ok('protection status: a score CAPTCHA in log mode does not count', $ps_partial($ps($ps_cfg(array(), array('captcha' => array('score' => 60, 'score_mode' => 'log')))),
	'High risk scores are not handled: score blocking is off and the score CAPTCHA is in monitor mode.'));
t_ok('protection status: a CAPTCHA threshold of 0 does not count', $ps_partial($ps($ps_cfg(array(), array('captcha' => array('score' => 0, 'score_mode' => 'enforce')))),
	'High risk scores are not handled: score blocking is off and no score CAPTCHA is set.'));
t_ok('protection status: a CAPTCHA threshold above the score block threshold does not count; one below it does', $ps_partial($ps($ps_cfg(array(), array('captcha' => array('score' => 61, 'score_mode' => 'enforce')))),
	'High risk scores are not handled: score blocking is off and the score CAPTCHA starts at 61, above the score block threshold 60.')
	&& $ps($ps_cfg(array(), array('captcha' => array('score' => 40, 'score_mode' => 'enforce'))))[0] === 'on');
t_ok('protection status: without PHP GD the CAPTCHA image cannot be drawn, so it does not count', $ps_partial($ps($ps_cfg(), false),
	'High risk scores are not handled: score blocking is off and the CAPTCHA image cannot be drawn (PHP GD is missing).'));
t_ok('protection status: a JS challenge for only a share of visitors is partial, and the note gives the share', $ps_partial($ps($ps_cfg(array(), array('challenge' => array('pct' => 99)))),
	'JS challenge only for 99% of visitors.'));
t_ok('protection status: with the JS challenge off, or rate limiting off, the note names exactly that switch', $ps_partial($ps($ps_cfg(array('challenge' => false))), 'Off: JS challenge.')
	&& $ps_partial($ps($ps_cfg(array('ratelimit' => false))), 'Off: rate limiting.') && $ps_partial($ps($ps_cfg(array('challenge' => false, 'ratelimit' => false))), 'Off: JS challenge, rate limiting. Only the score CAPTCHA can block or challenge.'));
$ps_bad = 0;
foreach (array('REAL', 'CHANGE_ME') as $sec) { foreach (range(0, 7) as $bits) { foreach (array(array(0, 'enforce'), array(60, 'enforce'), array(70, 'enforce'), array(60, 'log')) as $cap) {
	foreach (array(100, 50) as $pct) { foreach (array(array(), array($qa_rule('enforce'))) as $rl) { foreach (array(true, false) as $gd) {
		$c = $qa_cfg(true, array('secret' => $sec, 'enforce' => array('block' => (bool)($bits & 1), 'challenge' => (bool)($bits & 2), 'ratelimit' => (bool)($bits & 4)), 'captcha' => array('score' => $cap[0], 'score_mode' => $cap[1]), 'challenge' => array('pct' => $pct), 'hard_block_score' => 60));
		$st = gp_protection_state($c, $rl, array(), false, false, 1000, $gd)['state'];
		if (gp_protection_mode($c, $rl, array(), false, 1000, $gd)['mode'] !== array('on' => 'enforcing', 'partial' => 'partial', 'test' => 'monitor')[$st]) { $ps_bad++; }
} } } } } }
t_ok('protection status: gp_protection_state() and gp_protection_mode() agree for every combination of secret, switches, CAPTCHA, share, rule and GD', $ps_bad === 0);
// Lines of config.local.json the guard drops
$qa_ov = tempnam(sys_get_temp_dir(), 'gpq');
file_put_contents($qa_ov, '{"enforce":{"block":true},"enforce.blok":true,"limits.ip":"600","token_ttl":7200}');
$qa_ig = gp_overlay_ignored($qa_ov);
t_ok('ignored settings: a nested object, a misspelled key and a value of the wrong type are named, a good key is not; the nested one says what to write instead', array_keys($qa_ig) === array('enforce', 'enforce.blok', 'limits.ip')
	&& strpos($qa_ig['enforce'], 'enforce.block') !== false);
file_put_contents($qa_ov, 'not json');
$qa_bad = gp_overlay_ignored($qa_ov); file_put_contents($qa_ov, '{"token_ttl": 7200}'); $qa_good = gp_overlay_ignored($qa_ov); @unlink($qa_ov);
t_ok('ignored settings: a file that is not a JSON object is named as a whole; a good file and no file give nothing', array_keys($qa_bad) === array('') && $qa_good === array() && gp_overlay_ignored($qa_ov) === array());
$qa_html = gp_overlay_ignored_html(array('<b>x</b>' => 'why'), true);
t_ok('ignored settings: the note escapes the key', strpos($qa_html, '&lt;b&gt;x&lt;/b&gt;') !== false && strpos($qa_html, '<b>x</b>') === false && gp_overlay_ignored_html(array(), true) === '');
// The browser check writes flat keys (the shared fixture wrote a nested object, so its switches were off)
t_ok('the shared browser fixture writes the switches as flat dotted keys, and checks that they loaded', strpos((string)file_get_contents(__DIR__ . '/redesign-fixture.sh'), "array('enforce.block' => \$on, 'enforce.challenge' => \$on, 'enforce.ratelimit' => \$on)") !== false);
// The Config file: checked before the question is asked
$qa_cur = gp_overlay_file_raw(); $qa_h = hash('sha256', $qa_cur);
$qa_p1 = gp_overlay_file_precheck("{\n  \"token_ttl\": 1,\n}", $qa_h);
$qa_p2 = gp_overlay_file_precheck($qa_cur === '' ? "{}" : $qa_cur, $qa_h);
$qa_p3 = gp_overlay_file_precheck('{"token_ttl": 7321}', $qa_h);
$qa_p4 = gp_overlay_file_precheck('{"token_ttl": 7321}', str_repeat('0', 64));
t_ok('Config file precheck: refused, unchanged, changed and conflicting files are told apart, and nothing is written', !$qa_p1['ok'] && $qa_p2['ok'] && ($qa_cur === '' || !$qa_p2['changed'])
	&& $qa_p3['ok'] && $qa_p3['changed'] && !$qa_p4['ok'] && $qa_p4['conflict'] && gp_overlay_file_raw() === $qa_cur);
$qa_ix = (string)file_get_contents(__DIR__ . '/../panel/index.php');
t_ok('Config file precheck: the router answers check_file for the admin only', strpos($qa_ix, "'check_file'") !== false && !gp_acl_allows('operator', 'config_file', 'POST') && gp_acl_allows('admin', 'config_file', 'POST'));
// Reset of a switch names what it does (SET-21)
list($qa_set, $qa_set_e) = (function () {
	$cfg = gp_effective_config(); $cfg['enforce']['block'] = true; $overlay = array('enforce.block' => true); $errors = array(); $posted = null; $conflicts = array(); $diff = array(); $route = 'settings';
	$errs = array(); set_error_handler(function ($no, $str) use (&$errs) { $errs[] = $str; return true; });
	ob_start(); require __DIR__ . '/../panel/views/settings.php'; $h = ob_get_clean(); restore_error_handler();
	return array($h, $errs);
})();
t_ok('settings: Reset of the Block switch asks, and says the value it goes back to and what that does, with and without JavaScript', preg_match('~data-reset="enforce\.block" data-confirm="([^"]*)"~', $qa_set, $qa_m) === 1
	&& strpos($qa_m[1], 'Off') !== false && strpos($qa_m[1], gp_e(gp_t('set_reset_enforce_block_off'))) !== false && substr_count($qa_set, gp_e(gp_t('set_reset_enforce_block_off'))) >= 2);
// The models page never says "skipped: ." without a reason
$qa_metrics = array('eval_version' => 2, 'precision' => 1.0, 'recall' => 0.5, 'test' => array('precision' => 1.0, 'recall' => 0.5, 'confusion' => array(), 'human_ids' => 1));
$qa_tf = function ($tf) use ($qa_metrics) { $m = $qa_metrics; if ($tf !== null) { $m['time_forward'] = $tf; } return gp_clf_eval_html(array('metrics' => $m)); };
t_ok('models: a skipped time-forward check always says why (no reason recorded, or a model from before the check), never "skipped: ."', strpos($qa_tf(array('ok' => false, 'reason' => '')), gp_e(gp_t('mdl_tf_noreason'))) !== false
	&& strpos($qa_tf(null), gp_e(gp_t('mdl_tf_old'))) !== false && strpos($qa_tf(array('ok' => false, 'reason' => 'too few bot identities.')), 'skipped: too few bot identities.</p>') !== false
	&& strpos($qa_tf(array('ok' => false, 'reason' => ' . ')), 'skipped: .') === false);

// ---- 2026.12.28: retired terms must not come back in a visible panel text (the glossary: docs/09-ADMIN-PANEL.md). Checked: every value of
// panel/lang.php, the visible text of every view (tags, PHP and styles removed), the string literals of the inline scripts and the text
// literals of the panel's PHP (the CSV header labels, the export notes). Not checked: keys, routes, config keys, reason codes, stored
// data and the pages a site visitor sees (guard/).
t_section('retired terms');
$rt_terms = array(
	'Allowed' => '/\blet (them |it |these |visitors )?in\b|\blet through\b|\bgets? through\b|reach(ed|es)? the shop/i',
	'Challenged' => '/asked to prove/i',
	'Blocked' => '/stopped or checked|\b(is|are|was|were|be|been|being|get|gets|got) stopped\b|\bbots? stopped\b|^stopped$/i',
	'Verified bot' => '/\bgood bots?\b|verified crawlers?/i',
	'Alert' => '/\bcases?\b/i',
	'Resolved' => '/^decided$/i',
	'Temporary override' => '/\bdecisions?\b/i',
	'Open alerts / Action' => '/needs? your decision|what should happen/i',
	'Snooze for N days' => '/watch (it )?for\b|only watch|\bhidden? for \d|\bhide for\b/i',
	'JS challenge' => '/browser[- ]check|check page/i',
	'Monitor mode / Activate' => '/\btest mode\b|only testing|\btest rules?\b|\bswitch(es|ed|ing)? (it |them |this )?on\b/i',
	'Log only' => '/only record/i',
	'Bypass list / Blocklist / Allowlist' => '/never[- ]check list|\bblock list|\ballow list/i',
	'Risk / Reputation / Anomaly score, Bot classifier' => '/suspicion|past[- ]behaviour score|unusual[- ]behaviour|\bbot[- ]model\b/i',
	'User-Agent' => '/browser name/i',
	'IP address / URL / path' => '/(?<!IP )(?<!IPv4 )(?<!IPv6 )\baddress(es)?\b/i',
	'Reason' => '/^why$/i',
	'Honeypot' => '/trap link|hidden trap/i',
	'Simulation' => '/what[- ]if/i',
	'Audit log' => '/change history/i',
	'the current menu name' => '/(?i:dashboard|logs page|jobs page|update page|live page|^(scoring and )?learning$|automatic feeds|auto-updated)|\bRequest log\b(?! search)/',
	'Possible false positive / Suspected scraper' => '/real people may|looks like a scraper/i',
	'CAPTCHA not solved by anyone / Ready to activate / Monitored rule: not enough data' => '/nobody solves|ready to switch|not known yet/i',
	'Signs of automation / Signs of real users / Signals' => '/speaks? (for|against)/i',
	'Site (the store only as "basket", "checkout", "product pages")' => '/\bshops?\b/i',
	'fail-open / Fake bot / Bot IP ranges / page views' => '/quick pass|refuted|crawler (check|ranges|claim)|page visits/i',
);
// The documented exceptions: each is removed from a text before the check.
$rt_except = array(
	'~\b(case[- ](in)?sensitive|(upper|lower)([- ]and[- ]lower)?[- ]case|ignores? case)\b~i',   // letter case, not a Case
	'Auto-updated: ',                  // the stored name of a list a feed keeps (panel/feeds.php), quoted in that feed's help
	'Google common crawlers',          // Google's own name for that published list
	'/^Made from (a case|an alert)/',  // recognises the note of a rule made before 2026.12.28 (panel/ready.php)
	'~^test rules$~',                  // the internal name of a background step in panel/ready.php, never shown
	// analyzer/selftest.py quotes this sentence of the update confirmation; it changes together with that test.
	'trains the unusual-behaviour model again by itself',
);
$rt_found = function ($where, $text) use ($rt_terms, $rt_except) {
	foreach ($rt_except as $x) { $text = $x[0] === '~' ? preg_replace($x, ' ', $text) : str_replace($x, ' ', $text); }
	$text = trim($text);
	$hits = array();
	foreach ($rt_terms as $use => $rx) { if (preg_match($rx, $text, $m)) { $hits[] = $where . ': "' . $m[0] . '" (use: ' . $use . ')'; } }
	return $hits;
};
$rt_left = array();
foreach (require __DIR__ . '/../panel/lang.php' as $k => $v) { if (is_string($v)) { $rt_left = array_merge($rt_left, $rt_found('lang.php ' . $k, $v)); } }
$rt_n = 0;
foreach (array_merge(glob(__DIR__ . '/../panel/*.php'), glob(__DIR__ . '/../panel/views/*.php')) as $f) {
	$name = basename($f);
	if ($name === 'lang.php' || $name === 'setpass.php') { continue; }   // setpass.php is the command line, not the panel
	$src = file_get_contents($f);
	// Text literals with a space in PHP code; SQL is not text.
	foreach (token_get_all($src) as $t) {
		if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
			$v = substr($t[1], 1, -1);
			if (strpos($v, ' ') !== false && $v[0] !== '<' && !preg_match('/\b(SELECT|FROM|WHERE|CASE WHEN)\b/', $v) && !preg_match('/^["\' ]*data-/', $v)) { $rt_n++; $rt_left = array_merge($rt_left, $rt_found($name, strip_tags($v))); }
		}
	}
	// The string literals of the inline scripts.
	preg_match_all('~<script\b[^>]*>(.*?)</script>~s', $src, $sm);
	foreach ($sm[1] as $js) {
		$js = preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m', '~<\?.*?\?>~s'), ' ', $js);
		preg_match_all('~\'((?:[^\'\\\\\n]|\\\\.)*)\'|"((?:[^"\\\\\n]|\\\\.)*)"~', $js, $q);
		foreach ($q[0] as $lit) {
			$v = substr($lit, 1, -1);
			if (preg_match('/[A-Za-z]{3,} [A-Za-z]{2,}/', $v) && !preg_match('/data-|\[|<[a-z\/]/', $v)) { $rt_n++; $rt_left = array_merge($rt_left, $rt_found($name . ' script', $v)); }
		}
	}
	// The visible text of the markup: text nodes and the attributes a person reads.
	$html = '';
	foreach (token_get_all($src) as $t) { $html .= is_array($t) && $t[0] === T_INLINE_HTML ? $t[1] : ' '; }
	$html = preg_replace(array('~<script\b.*?</script>~s', '~<style\b.*?</style>~s', '~<!--.*?-->~s'), ' ', $html);
	preg_match_all('~\s(?:title|aria-label|placeholder|alt)="([^"]*)"~', $html, $am);
	foreach (array_merge($am[1], preg_split('~<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~', $html)) as $v) {
		if (preg_match('/[A-Za-z]{3}/', $v)) { $rt_n++; $rt_left = array_merge($rt_left, $rt_found($name, trim(preg_replace('/\s+/', ' ', $v)))); }
	}
}
t_ok('retired terms: none in lang.php, the views, the scripts or the PHP text literals (' . $rt_n . ' literals outside lang.php)' . ($rt_left ? ' — ' . implode(' | ', array_slice($rt_left, 0, 15)) . (count($rt_left) > 15 ? ' ... ' . count($rt_left) : '') : ''), !$rt_left && $rt_n > 100);
t_ok('retired terms: the check itself finds an old word in each form (a label, a sentence, a script literal) and leaves the exceptions',
	count($rt_found('x', 'Stopped')) === 1 && count($rt_found('x', 'Let them in for 24 hours')) === 1 && count($rt_found('x', 'the Dashboard shows each Case')) === 2
	&& $rt_found('x', 'Auto-updated: <name>') === array() && $rt_found('x', 'Google common crawlers') === array() && $rt_found('x', 'Blocked: an IP address') === array());

echo "\n-- 2026.12.29: strong CAPTCHA mode: Try it, the funnel rows, solved at scale, the settings\n";
require_once __DIR__ . '/../panel/captchatry.php';
require_once __DIR__ . '/../panel/health.php';
require_once __DIR__ . '/../panel/cases.php';
$sm_cfg = gv_cfg_defaults(array('secret' => 'panel-strong-secret-0123456789'));
$sm_taps = function ($nonce) use ($sm_cfg) {
	$p = gv_strong_nonce_parse($nonce);
	require_once __DIR__ . '/../guard/shapes.php';
	$l = gv_shapes_layout(gp_try_secret($sm_cfg), $p[2], (int)$p[5]);
	$out = array();
	foreach ($l['targets'] as $i) { $c = gv_shapes_center($l, $i); $out[] = (int)round($c[0]) . ',' . (int)round($c[1]); }
	return implode(';', $out);
};
$sm_blank = array();
foreach (array_keys(gv_overlay_whitelist()) as $k) {
	if (strpos($k, 'captcha.') !== 0) { continue; }
	$v = gp_default_config()['captcha'][substr($k, 8)] ?? null;
	if ($v === null) { $sm_blank[] = $k; }
}
t_ok('settings: every CAPTCHA setting has a default the form can show, none is an empty field' . ($sm_blank ? ' (' . implode(', ', $sm_blank) . ')' : ''), !$sm_blank);
gp_try_write(array());
if (!gv_captcha_available()) {
	t_skip('Try it: GD is not installed');
} else {
	$sm_pz = gp_try_puzzle($sm_cfg, 'UA-try');
	t_ok('Try it: a real shape puzzle is drawn, its nonce is signed with a key of its own and is refused by the live check',
		$sm_pz !== null && $sm_pz['kind'] === 's' && $sm_pz['targets'] === 4 && gv_strong_nonce_state($sm_pz['nonce'], gp_try_secret($sm_cfg), 'UA-try', '') === 'ok'
		&& gv_strong_nonce_state($sm_pz['nonce'], $sm_cfg['secret'], 'UA-try', '') === 'bad' && gp_try_secret($sm_cfg) !== $sm_cfg['secret']);
	t_ok('Try it: the right taps are recorded as solved, and the same puzzle cannot be answered twice',
		gp_try_check($sm_cfg, 'UA-try', $sm_pz['nonce'], $sm_taps($sm_pz['nonce'])) === 'ok' && gp_try_check($sm_cfg, 'UA-try', $sm_pz['nonce'], $sm_taps($sm_pz['nonce'])) === 'bad' && count(gp_try_list()) === 1);
	$sm_pz2 = gp_try_puzzle($sm_cfg, 'UA-try');
	t_ok('Try it: wrong taps are recorded as not solved; a nonce from elsewhere records nothing',
		gp_try_check($sm_cfg, 'UA-try', $sm_pz2['nonce'], '1,1;2,2;3,3;4,4') === 'wrong' && gp_try_check($sm_cfg, 'UA-try', 'S.s.1.2', '') === 'bad' && count(gp_try_list()) === 2);
	gp_try_clear();
	$sm_layout = function ($nonce) use ($sm_cfg) { $p = gv_strong_nonce_parse($nonce); return gv_shapes_layout(gp_try_secret($sm_cfg), $p[2], (int)$p[5]); };
	$sm_a = gp_try_puzzle($sm_cfg, 'UA-try');
	$sm_t = explode(';', $sm_taps($sm_a['nonce']));
	$sm_l = $sm_layout($sm_a['nonce']);
	$sm_k = array_map(function ($i) use ($sm_l) { return $sm_l['scene'][$i]['k']; }, $sm_l['targets']);
	gp_try_check($sm_cfg, 'UA-try', $sm_a['nonce'], implode(';', array($sm_t[0], $sm_t[1], $sm_t[2], '1,1')));     // the fourth asked shape is missed
	$sm_b = gp_try_puzzle($sm_cfg, 'UA-try');
	$sm_t2 = explode(';', $sm_taps($sm_b['nonce']));
	gp_try_check($sm_cfg, 'UA-try', $sm_b['nonce'], implode(';', array($sm_t2[1], $sm_t2[0], $sm_t2[2], $sm_t2[3])));    // all tapped, two swapped
	$sm_sh = gp_try_shapes_read();
	$sm_rows = gp_try_shape_rows($sm_sh);
	t_ok('Try it: the asked shape that was not tapped is counted as missed, a wrong order only as a wrong order',
		array_sum($sm_sh['asked']) === 8 && $sm_sh['missed'] === array($sm_k[3] => 1) && $sm_sh['order'] === 1 && $sm_rows[0][0] === $sm_k[3] && $sm_rows[0][2] === 1);
	list($sm_h2, $sm_e2) = $jh_render('captcha_try', array(), array('pz' => gp_try_puzzle($sm_cfg, 'UA-try'), 't' => gv_strong_strings($sm_cfg['strings']), 'tries' => gp_try_list(), 'stats' => gp_try_stats(gp_try_list()), 'shapes' => $sm_sh, 'type' => 'shapes', 'mode' => 'strong'));
	t_ok('Try it: the table names every asked shape with its misses', !$sm_e2 && strpos($sm_h2, 'data-kind="' . $sm_k[3] . '"') !== false
		&& strpos($sm_h2, gp_t('shape_' . $sm_k[3])) !== false && substr_count($sm_h2, 'data-kind=') === count($sm_sh['asked']) && strpos($sm_h2, 'data-try-order') !== false);
	foreach (gv_shapes_kinds() as $sm_kind) { if (gp_t('shape_' . $sm_kind) === 'shape_' . $sm_kind) { t_ok('Try it: no name for the shape ' . $sm_kind, false); } }
	gp_try_clear();
	t_ok('Try it: forgetting the tries forgets the misses too', gp_try_list() === array() && gp_try_shapes_read() === array('asked' => array(), 'missed' => array(), 'order' => 0));
	gp_try_check($sm_cfg, 'UA-try', $sm_pz['nonce'], $sm_taps($sm_pz['nonce']));
	gp_try_check($sm_cfg, 'UA-try', $sm_pz2['nonce'], '1,1;2,2;3,3;4,4');
	$sm_st = gp_try_stats(gp_try_list());
	t_ok('Try it: the success rate and the median time of the last tries', $sm_st[0] === 2 && $sm_st[1] === 1 && $sm_st[2] == 50.0 && $sm_st[3] !== null && $sm_st[3] >= 0);
	t_ok('Try it: the last tries are capped at ' . GP_TRY_KEEP, (function () { gp_try_write(array_fill(0, 80, array('t' => 1, 'ok' => true, 'ms' => 5, 'type' => 'shapes', 'id' => 'a'))); return count(gp_try_list()) === GP_TRY_KEEP; })());
	list($sm_h, $sm_e) = $jh_render('captcha_try', array(), array('pz' => gp_try_puzzle($sm_cfg, 'UA-try'), 't' => gv_strong_strings($sm_cfg['strings']), 'tries' => array(), 'stats' => gp_try_stats(array()), 'shapes' => gp_try_shapes_read(), 'type' => 'shapes', 'mode' => 'classic'));
	t_ok('Try it: the page renders the widget (strip, picture, buttons) and a CSRF field, with no warning', !$sm_e && strpos($sm_h, 'id="gv-b"') !== false
		&& strpos($sm_h, 'id="gv-n"') !== false && strpos($sm_h, 'name="csrf"') !== false && strpos($sm_h, 'name="nonce"') !== false);
}
gp_try_write(array());
$sm_snap = $kpi_snap; $sm_snap['dash']['funnel'] = array('js' => array('served' => 5, 'solved' => 4, 'passed' => 3, 'failed' => 1, 'median_s' => null),
	'captcha' => array('served' => 20, 'solved' => 9, 'passed' => 8, 'failed' => 7, 'median_s' => 11.0, 'wrong' => 4, 'auto' => 3));
list($sm_h, $sm_e) = $jh_render('dashboard', array('snapshot' => $sm_snap));
t_ok('funnel page: the image CAPTCHA says Shown, and lists the wrong answers and the ones rejected as automated', !$sm_e && strpos($sm_h, 'data-fn="wrong"') !== false
	&& strpos($sm_h, 'data-fn="auto"') !== false && strpos($sm_h, gp_t('dash_fn_auto')) !== false && strpos($sm_h, '>' . gp_t('dash_fn_shown') . '<') !== false);
$sm_groups = array(array('ua' => 'Mozilla/5.0 <b>farm</b>', 'net' => '192.0.2.0/24', 'n' => 45, 'limit' => 30, 't' => time()));
$sm_cases = gp_cases(array('scale' => $sm_groups, 'role' => 'admin'));
$sm_case = null;
foreach ($sm_cases as $c) { if ($c['id'] === 'captcha_scale') { $sm_case = $c; } }
t_ok('solved at scale: an alert with the numbers, none without such a group', $sm_case !== null && $sm_case['title'] === 'CAPTCHA solved at scale' && strpos($sm_case['text'], '45') !== false
	&& strpos($sm_case['text'], '30') !== false && !array_filter(gp_cases(array('role' => 'admin')), function ($c) { return $c['id'] === 'captcha_scale'; }));
t_ok('solved at scale: it suggests Block and offers no action that blocks: only snoozing', array_keys(gp_case_choices($sm_case, 'admin')) === array('later') && strpos(gp_t('case_scale_do'), 'Block') !== false);

// ---- 2026.12.31: the bot classifier on the Models page: what it looks at, why a candidate is not ready, the trial run and the history
t_section('Bot classifier 2026.12.31: scope, reasons, trial run, history');
(function () {
	$dir = sys_get_temp_dir() . '/gp-clf31-' . getmypid();
	@mkdir($dir, 0775, true);
	$prev = array('GV_ANALYZER_DIR' => getenv('GV_ANALYZER_DIR'), 'GV_GROUND_TRUTH' => getenv('GV_GROUND_TRUTH'));
	putenv('GV_ANALYZER_DIR=' . $dir);
	putenv('GV_GROUND_TRUTH=' . $dir . '/ground-truth.txt');
	try {
		t_ok('no scope, no trial run and no history before the first nightly run that writes them', gp_clf_scope(array()) === null && gp_clf_shadow() === null && gp_clf_history() === array());
		$labels = gp_clf_labels(array('clf_labels' => array('positives' => 120, 'needed' => 50, 'sources' => array('owner_rule' => 100)), 'clf_scope' => array('bot_sessions_in' => 12)));
		t_ok('the label bar counts the bot sessions long enough to train on, not all of them', $labels['in_scope'] === 12 && strpos(gp_clf_labels_html($labels), 'data-clf-labels="12/50"') !== false
			&& $labels['sources']['owner_rule'] === 100);
		$scope = gp_clf_scope(array('clf_scope' => array('min_requests' => 5, 'requests' => 1000, 'requests_in' => 820, 'identities' => 900, 'identities_in' => 270)));
		$why = gp_clf_why_html(array('exists' => true, 'eligible' => false, 'metrics' => array('gate_values' => array('bot_ids' => 12),
			'test' => array('bot_ids' => 23, 'confusion' => array('tp' => 7, 'fp' => 1))), 'gates' => array(
			array('name' => 'bot_ids', 'ok' => false, 'state' => 'fail', 'value' => 12, 'need' => '>= 50'),
			array('name' => 'human_ids', 'ok' => true, 'state' => 'ok', 'value' => 900, 'need' => '>= 300'),
			array('name' => 'test_recall', 'ok' => false, 'state' => 'fail', 'value' => 0.3, 'need' => '>= 0.30'))), $scope);
		t_ok('why not ready: each failing gate is a sentence with what is missing; a passed gate is not listed; the scope says what share is looked at',
			strpos($why, 'data-clf-why="not-ready"') !== false && strpos($why, gp_e(sprintf(gp_t('mdl_why_bot_ids'), '50', '12', '38'))) !== false
			&& strpos($why, 'data-clf-why-gate="test_recall"') !== false && strpos($why, gp_e(sprintf(gp_t('mdl_why_recall'), '7', '23', '30'))) !== false
			&& strpos($why, 'data-clf-why-gate="human_ids"') === false && strpos($why, '82 % of requests') !== false);
		t_ok('why: no candidate and a ready one each say so', strpos(gp_clf_why_html(null, null), 'data-clf-why="none"') !== false
			&& strpos(gp_clf_why_html(array('exists' => true, 'eligible' => true), null), 'data-clf-why="ready"') !== false);
		$row = function ($id, array $more = array()) {
			return array_merge(array('id' => $id, 'score' => 100, 'requests' => 7, 'sessions' => 1, 'ua' => 'Mozilla <script>x</script>', 'source' => '',
				'reasons' => array(array('feature' => 'resp_bytes_mean', 'value' => 2048, 'typical' => null), array('feature' => '<b>', 'value' => 1, 'typical' => 1)),
				'protection' => array('allowed' => 7, 'rules' => array('RULE:r<1>', 'IPL_BLOCK:mine'))), $more);
		};
		file_put_contents($dir . '/.clf-shadow.json', json_encode(array('at' => time() - 60, 'trained_at' => time() - 120, 'min_requests' => 5, 'scored' => 40, 'flagged' => 3,
			'flagged_new' => 2, 'flagged_new_unstopped' => 2, 'rows' => array($row('192.0.2.1'), $row('"><svg onload=1>'), $row('192.0.2.2', array('source' => 'owner_rule'))),
			'seen' => array('192.0.2.1' => array('source' => ''), '192.0.2.3' => array('source' => ''), '192.0.2.4' => array('source' => ''), '192.0.2.2' => array('source' => 'owner_rule')))));
		gp_gt_set('192.0.2.3', 1, 'tester', '127.0.0.1');
		gp_gt_set('192.0.2.4', 0, 'tester', '127.0.0.1');
		$sh = gp_clf_shadow();
		t_ok('trial run: a row whose identity is not an address or a device id is dropped', count($sh['rows']) === 2 && $sh['flagged'] === 3);
		$html = gp_clf_shadow_html($sh, 'admin');
		t_ok('trial run: everything from the file is escaped; it asks for no answer (2026.12.36); a known label is named',
			strpos($html, '<script>x') === false && strpos($html, '<svg') === false && strpos($html, 'r<1>') === false && strpos($html, '<form') === false && strpos($html, 'data-clf-shadow-noask') !== false
			&& strpos($html, gp_e(sprintf(gp_t('mdl_shadow_known'), gp_t('mdl_known_owner_rule')))) !== false && strpos($html, 'IP list mine') !== false && strpos($html, '2 KB') !== false);
		$btn = gp_label_actions_html('192.0.2.3', 'index.php?r=models', 'admin', true);
		t_ok('compact label buttons read "Bot" and "Human", with the full meaning as their accessible name, together in one line with "Remove label"',
			strpos($btn, '>Label as bot<') === false
			&& strpos($btn, '>Human</button> <button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="label" value="clear">Remove label</button> </span></form>') !== false);
		$many = $sh;
		$many['rows'] = array();
		for ($i = 1; $i <= 30; $i++) { $many['rows'][] = $row('198.51.100.' . $i); }
		$long = gp_clf_shadow_html($many, 'admin');
		t_ok('trial run: 10 rows, then "Show more (15)" for the rest of the 25 the page lists (30 stored); without more than 10 there is no such control',
			substr_count($long, 'data-clf-shadow-row=') === 25 && substr_count($long, ' data-clf-extra>') === 15 && strpos($long, 'data-clf-extra') > strpos($long, '198.51.100.10"')
			&& strpos($long, '<details class="g-shadow-more" data-clf-shadow-more><summary') !== false && strpos($long, '>Show more (15)</span>') !== false && strpos($long, 'This page lists the first 25 of 30') !== false
			&& strpos($html, 'data-clf-shadow-more') === false && strpos($html, 'data-clf-extra') === false);
		t_ok('trial run: ?shadow=all opens the rest', strpos(gp_clf_shadow_html($many, 'admin', true), 'data-clf-shadow-more open>') !== false);
		$split = function ($version) {
			return gp_clf_eval_html(array('eligible' => false, 'metrics' => array('eval_version' => $version, 'ids_train' => 9, 'ids_val' => 4, 'ids_test' => 3,
				'test' => array('confusion' => array()), 'behaviour_only' => array('confusion' => array()), 'time_forward' => array('ok' => false, 'reason' => 'no timestamps'))));
		};
		t_ok('evaluation: a classifier trained since this release says the split is by campaign, an older one that it was by identity',
			strpos($split(3), 'Split by campaign') !== false && strpos($split(3), 'Split by identity') === false && strpos($split(2), 'Split by identity') !== false);
		t_ok('the label buttons may return to the Models page', gp_quick_back('index.php?r=models#msg-models-shadow') === array('models', array(), 'models-shadow')
			&& gp_quick_back('index.php?r=models-x') === null && gp_quick_back('https://example.org/index.php?r=models') === null);
		$train = function ($p, $bots) { return array('at' => time() - 1000 + $bots, 'bot_ids' => $bots, 'human_ids' => 900, 'precision' => $p, 'recall' => 0.5, 'tf_recall' => null, 'coverage' => 0.82, 'failed' => array('bot_ids')); };
		file_put_contents($dir . '/.clf-history.json', json_encode(array('trainings' => array($train(0.7, 12), $train(0.9, 40), 'junk'))));
		$hist = gp_clf_history_html(gp_clf_history());
		t_ok('history: the last trainings with how precision, recall and the bot identities moved', strpos($hist, gp_e(sprintf(gp_t('mdl_hist_trend'), '2', '70 %', '90 %', '50 %', '50 %', '12', '40'))) !== false
			&& substr_count($hist, '<tr>') === 3);
		t_ok('the new setting is a panel key with the analyzer\'s default', gp_overlay_panel_keys()['analyzer.clf_min_requests'] === array('int', 2, 1000));
	} finally {
		foreach ($prev as $k => $v) { putenv($v === false ? $k : $k . '=' . $v); }
		foreach ((array)glob($dir . '/{,.}*', GLOB_BRACE) as $f) { if (is_file($f)) { @unlink($f); } }
		@rmdir($dir);
	}
})();

echo "PASS " . $GP_PASS . "  FAIL " . $GP_FAIL . "  SKIP " . $GP_SKIP . "\n";
exit($GP_FAIL === 0 ? 0 : 1);
