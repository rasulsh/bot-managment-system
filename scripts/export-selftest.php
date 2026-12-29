<?php
// Self-test of System -> Export (panel/export.php): the file is valid JSON with every top-level key; no secret value of the install
// appears in it, not even in part (the test install plants each one where a careless export would copy it: the settings, a rule note,
// guard-errors.log, a job's error, the Change history); the masked file has none of the install's addresses and device ids while the
// unmasked file has them; masking is by field: a User-Agent (Chrome/130.0.0.1) is never changed, the same visitor's address is, and an
// address in free text (a rule note) is unless it follows "/" or a letter; AS numbers and countries stay; the 7-day window; the Change
// history line; the route is admin only.
//   php scripts/export-selftest.php
// The HTTP side (403 for a non-administrator, a POST without the CSRF token refused, the download in a real browser) is in
// scripts/panel-export-test.js, run by scripts/panel-layout-test.sh.
if (PHP_SAPI !== 'cli') { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GP_BOOT', 1);
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
define('GP_SELFTEST', 1);           // the panel config test seam (gp_test_panel_cfg)
define('GP_NO_EXEC', 1);            // no crontab -l from a test
$ROOT = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/gp-export-' . getmypid();
foreach (array('', '/logs', '/an/analyzer', '/lists', '/data', '/staff') as $sub) { @mkdir($dir . $sub, 0700, true); }
function cleanup($d) { foreach ((array)glob($d . '/{,.}*', GLOB_BRACE) as $f) { $b = basename($f); if ($b === '.' || $b === '..') { continue; } if (is_dir($f) && !is_link($f)) { cleanup($f); @rmdir($f); } else { @unlink($f); } } }
register_shutdown_function(function () use ($dir) { cleanup($dir); @rmdir($dir); });

// ---------------------------------------------------------------- the secrets of the test install
$SECRET = 'exp-hmac-secret-Q7v2LmZp9RtX4wK8';
$SALT = 'exp-salt-H3nB8cVd2QsWy5';
$REDIS_PW = 'exp-redis-pw-Jf6Ty1UeR4';
$TEST_KEY = 'exp-test-key-Np5Gh7KcW2';
$STAFF = bin2hex(random_bytes(32));
$SESSION_SECRET = 'exp-session-secret-Zx9Cv8Bn7Mq6Lp';
$PANEL_HASH = password_hash('panel-pass-Ae4Rt6', PASSWORD_DEFAULT);
$ADMIN_HASH = password_hash('admin-pass-Ky8Hd3', PASSWORD_DEFAULT);
$OP_HASH = password_hash('op-pass-Wq2Zn5', PASSWORD_DEFAULT);
$FEED_KEY = 'FEEDKEY9a8b7c6d5e4f3';
$BEARER = 'bearer-tok-Mn3Bv5Cx7Zl9';

// The addresses and devices of the fixture traffic.
$IP1 = '203.0.113.77'; $IP2 = '198.51.100.23'; $IP3 = '192.0.2.144'; $IP6 = '2001:db8:5:6::7';
$DEV1 = 'a1b2c3d4e5f6a7b8c9d0e1f2'; $DEV2 = '0f1e2d3c4b5a69788796a5b4';
// User-Agents that read like an address: a browser version with four numbers after "/", and one after a space. Never masked.
$UA_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.1 Safari/537.36';
$UA_PROBE = 'Uptime-Probe 1.2.0.9 (+https://probe.example.com)';
$UA_RULE = 'ScanBot 10.1.2.3';
// A rule note with addresses in free text (after a space, after "=", an IPv6) and two versions that are not addresses.
$NOTE_IN = 'Flood from 203.0.113.9 (ref=198.51.100.7) and 2001:db8:7::9; not Chrome/130.0.0.1 or v1.2.3.4';
$NOTE_OUT = 'Flood from 203.0.113.x (ref=198.51.100.x) and 2001:db8:7::x; not Chrome/130.0.0.1 or v1.2.3.4';
// A database id in a path: 24 hex characters like a device id, but free text.
$PATH_OID = '/item/5f8d0d55b54764421b7156c9';

$cfg_file = $dir . '/config.php';
file_put_contents($cfg_file, "<?php if (!defined('GV_BOOT')) { exit; }\n\$c = require " . var_export($ROOT . '/scripts/config.dev.php', true) . ";\n"
	. "\$c['secret'] = " . var_export($SECRET, true) . ";\n\$c['holdout_salt'] = " . var_export($SALT, true) . ";\n"
	. "\$c['redis'] = array('host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.05, 'password' => " . var_export($REDIS_PW, true) . ", 'prefix' => 'gvexp:');\n"
	. "\$c['challenge']['test_key'] = " . var_export($TEST_KEY, true) . ";\n"
	. "\$c['log_dir'] = " . var_export($dir . '/logs', true) . ";\n"
	. "\$c['exempt_paths'] = array('/exempt-me', '/healthz');\nreturn \$c;\n");
putenv('GV_CONFIG=' . $cfg_file);
putenv('GV_OVERLAY=' . $dir . '/config.local.json');
file_put_contents($dir . '/config.local.json', json_encode(array('hard_block_score' => 70)));
putenv('GV_PANEL_DATA=' . $dir . '/data');
putenv('GV_AUDIT=' . $dir . '/data/audit.jsonl');
putenv('GV_USERS=' . $dir . '/data/users.json');
putenv('GV_ANALYZER_DIR=' . $dir . '/an/analyzer');
putenv('GV_LISTS_DIR=' . $dir . '/lists');
putenv('GV_RULES=' . $dir . '/rules.json');
putenv('GV_STAFF_KEY=' . $dir . '/staff/staff.key.php');
putenv('GV_RATELIMIT_DIR=' . $dir . '/rl');
file_put_contents($dir . '/staff/staff.key.php', "<?php exit; ?>\n" . $STAFF . "\n");
$GLOBALS['gp_test_panel_cfg'] = array('username' => 'admin', 'password_hash' => $PANEL_HASH, 'session_secret' => $SESSION_SECRET);
$now = time();
file_put_contents($dir . '/data/users.json', json_encode(array('v' => 1, 'users' => array(
	'admin' => array('username' => 'admin', 'role' => 'admin', 'password_hash' => $ADMIN_HASH, 'enabled' => true, 'created_at' => $now - 86400, 'created_by' => 'cli'),
	'op' => array('username' => 'op', 'role' => 'operator', 'password_hash' => $OP_HASH, 'enabled' => true, 'created_at' => $now - 86400, 'created_by' => 'admin')))));

foreach (array('config_io', 'auth', 'acl', 'demo', 'data', 'jobs', 'update', 'replay', 'filters', 'savedfilters', 'ui', 'reasons', 'overrides', 'labels', 'uarule', 'live', 'flags',
	'logpage', 'logindex', 'logsearch', 'dash', 'health', 'geo', 'rules', 'iplists', 'feeds', 'staff', 'export') as $f) { require_once $ROOT . '/panel/' . $f . '.php'; }
$GP_LANG = require $ROOT . '/panel/lang.php';
function gp_t($key) { global $GP_LANG; return isset($GP_LANG[$key]) ? $GP_LANG[$key] : $key; }

$PASS = 0; $FAIL = 0;
// Every PHP warning, notice or deprecation while the file is built is a failure (reported at the end).
$GP_WARN = array();
set_error_handler(function ($no, $msg, $file, $line) { global $GP_WARN; if (error_reporting() & $no) { $GP_WARN[] = $msg . ' (' . basename($file) . ':' . $line . ')'; } return true; });
function t_ok($name, $cond) { global $PASS, $FAIL; if ($cond) { $PASS++; echo "PASS  $name\n"; } else { $FAIL++; echo "FAIL  $name\n"; } }

// ---------------------------------------------------------------- the fixture install
// Rules: one in Test mode whose note quotes part of the staff key (a careless note), one active.
$rw = gp_rules_write(array(
	array('id' => 'r1exp01', 'name' => 'Scripts', 'enabled' => true, 'mode' => 'monitor', 'action' => 'block', 'priority' => 10, 'ua' => array('op' => 'include', 'type' => 'contains', 'values' => array('curl', $UA_RULE)),
		'note' => 'staff cookie key starts ' . substr($STAFF, 0, 20), 'created_by' => 'admin', 'created_at' => $now - 3600, 'updated_at' => $now - 3600),
	array('id' => 'r2exp02', 'name' => 'Login flood', 'enabled' => true, 'mode' => 'enforce', 'action' => 'challenge', 'priority' => 20, 'path' => array('op' => 'include', 'type' => 'prefix', 'values' => array('/login')),
		'note' => $NOTE_IN, 'created_by' => 'admin', 'created_at' => $now - 7200, 'updated_at' => $now - 7200)));
t_ok('fixture: two rules written', $rw[0] === true);
// IP lists: a small block list (its entries are in the file), a large allow list (only the count).
$lists = array(
	array('id' => 'hosting', 'idx' => 1, 'name' => 'Hosting ranges', 'type' => 'block', 'enabled' => true, 'mode' => 'monitor', 'force' => false, 'note' => 'from the abuse report',
		'created_by' => 'admin', 'created_at' => $now - 9000, 'updated_at' => $now - 9000),
	array('id' => 'partners', 'idx' => 2, 'name' => 'Partners', 'type' => 'allow', 'enabled' => true, 'mode' => 'enforce', 'force' => false, 'note' => '',
		'created_by' => 'admin', 'created_at' => $now - 9000, 'updated_at' => $now - 9000));
t_ok('fixture: two IP lists written', gp_iplists_write($lists, 3));
file_put_contents($dir . '/lists/hosting.txt', $IP1 . " # seen in the logs\n203.0.113.0/24\n" . $IP6 . "\n");
$big = '';
for ($i = 0; $i < 300; $i++) { $big .= '10.' . intdiv($i, 250) . '.' . ($i % 250) . ".1\n"; }
file_put_contents($dir . '/lists/partners.txt', $big);
// An auto-updated list whose URL carries an API key in its query.
file_put_contents($dir . '/lists/feeds.json', json_encode(array('v' => 1, 'feeds' => array(array('id' => 'abuse', 'name' => 'Abuse feed',
	'url' => 'https://feeds.example.com/ranges.txt?api_key=' . $FEED_KEY . '&fmt=txt', 'format' => 'auto', 'dest' => 'allow', 'mode' => 'monitor', 'enabled' => true,
	'schedule' => 'daily', 'note' => '', 'force' => false, 'created_by' => 'admin', 'created_at' => $now - 5000,
	'st' => array('last_run' => $now - 600, 'last_ok' => $now - 600, 'applied' => 42, 'found' => 44, 'http' => 200, 'src' => 'download'))))));
// guard-errors.log: errors whose text holds the Redis password and the token secret.
file_put_contents($dir . '/logs/guard-errors.log', gmdate('Y-m-d\TH:i:s\Z', $now - 60) . ' redis_auth AUTH failed for password ' . $REDIS_PW . "\n"
	. gmdate('Y-m-d\TH:i:s\Z', $now - 30) . ' token_hmac secret mismatch (' . $SECRET . ') Authorization: Bearer ' . $BEARER . "\n");
// A job whose last error quotes the operator test key.
file_put_contents($dir . '/an/analyzer/.jobstatus-verify.json', json_encode(array('v' => 1, 'mode' => 'verify', 'status' => 'failed', 'last_start' => $now - 200, 'last_end' => $now - 190,
	'last_success' => $now - 4000, 'last_failure' => $now - 190, 'last_exit' => 1, 'duration' => 10, 'skipped' => 0, 'runs' => 9, 'failures' => 2,
	'last_error' => 'ValueError: test_key=' . $TEST_KEY . ' refused', 'warnings' => array(), 'result_json' => '', 'python' => '/usr/bin/python3')));
// The Change history: an override of a device, a sign-in from an address, a change that (wrongly) recorded the salt.
gp_audit_append(array('event' => 'override_deny', 'actor' => 'admin', 'ip' => $IP3, 'key' => $DEV1, 'old' => null, 'new' => array('ttl' => 3600)));
gp_audit_append(array('event' => 'login_ok', 'actor' => 'op', 'ip' => $IP2, 'key' => 'op', 'old' => null, 'new' => null));
gp_audit_append(array('event' => 'config', 'actor' => 'admin', 'ip' => $IP3, 'key' => 'holdout_salt', 'old' => 'CHANGE_ME_TOO', 'new' => $SALT));
// The snapshot: the Dashboard's numbers, with addresses and devices in the top lists and the busiest address.
$hours = array(); $days7 = array();
for ($h = 167; $h >= 0; $h--) {
	$t = (intdiv($now, 3600) - $h) * 3600;
	$b = array('t' => $t, 'n' => 100, 'ips' => 20, 'a' => 70, 'c' => 10, 'p' => 2, 'b' => 12, 'r' => 3, 'm' => 3, 'u' => 15, 'bs' => 20, 'bp' => 5);
	$days7[] = $b;
	if ($h < 24) { $hours[] = $b; }
}
$row = function ($k, $n) { return array($k, $n, (int)($n * 0.7), (int)($n * 0.1), (int)($n * 0.1), (int)($n * 0.05), (int)($n * 0.05), (int)($n * 0.3), (int)($n * 0.1), (int)($n * 0.2)); };
$snap = array('generated_at' => $now - 120, 'tz' => array('name' => 'UTC', 'offset' => 0),
	'kpi' => array('cur' => array('requests' => 2400, 'allowed' => 1700, 'blocked' => 290, 'limited' => 70, 'challenged' => 240, 'would_act' => 70, 'challenge_success' => 80.0),
		'prev' => array('requests' => 2000, 'allowed' => 1500, 'blocked' => 200, 'limited' => 50, 'challenged' => 200, 'would_act' => 60), 'window_h' => 24),
	'traffic' => array('requests' => 2400, 'devices' => 300, 'addresses' => 280, 'degraded' => 0),
	'decisions' => array('allow' => 1700, '403' => 290, 'challenge' => 240, '429' => 70),
	'reasons' => array('UA_SCRIPT' => 190, 'NO_AL' => 40),
	'status' => array('2xx' => 2000, '4xx' => 380, '5xx' => 20),
	'sc_hist' => array('0' => 1500, '1-19' => 500, '20-39' => 200, '40-59' => 120, '60+' => 80),
	'esc_hist' => array('0' => 1600, '1-19' => 400, '20-39' => 200, '40-59' => 120, '60+' => 80),
	'coverage' => array('rep' => 40.0, 'ml' => 0.0, 'clf' => 0.0, 'outcome' => 90.0),
	'holdout' => array('enabled' => false, 'holdout_requests' => 0, 'enforced_requests' => 2400),
	'top' => array('rules' => array(array('r1exp01', 90), array('r2exp02', 30))),
	'rules' => array('r1exp01' => array('h24' => 90, 'd7' => 400, 'last' => $now - 300), 'r2exp02' => array('h24' => 30, 'd7' => 150, 'last' => $now - 900)),
	'iplists' => array('block:hosting' => array('h24' => 12, 'd7' => 60, 'last' => $now - 400)),
	'identify' => array('ip' => $IP2, 'n' => 300, 'first' => $now - 7200, 'last' => $now - 60, 'cc' => 'IR', 'asn' => 44244,
		'uas' => array(array($UA_CHROME, 280)), 'paths' => array(array('/shop/item-1', 120))),
	'monitor' => array('v' => 1, 'hidden' => 40, 'by' => array('panel' => 30, 'server' => 10), 'select' => array('panel', 'server'), 'window_h' => 24),
	'bot_verify' => array('verified' => 4, 'flagged' => 1, 'unknown' => 3, 'skipped' => 0, 'candidates' => 8),
	'models' => array('ml' => array('live' => null, 'candidate' => null),
		'clf' => array('live' => array('exists' => true, 'loadable' => true, 'stale' => false, 'eligible' => true, 'not_eligible' => array(), 'feature_count' => 21, 'mtime' => $now - 86400 * 3,
			'metrics' => array('auc' => 0.93), 'gates' => array(array('name' => 'auc', 'value' => 0.93, 'need' => 0.85, 'ok' => true))),
			'candidate' => array('exists' => true, 'loadable' => true, 'stale' => false, 'eligible' => false, 'not_eligible' => array('too few purchased labels'), 'feature_count' => 21,
				'mtime' => $now - 3600, 'metrics' => array('auc' => 0.81), 'gates' => array(array('name' => 'auc', 'value' => 0.81, 'need' => 0.85, 'ok' => false), array('name' => 'positives', 'value' => 150, 'need' => 100, 'ok' => true),
					// 2026.12.19: gate lines with a state and what they were measured on (time-forward, test recall, what-if test).
					array('name' => 'time_forward_precision', 'value' => 0.3333, 'need' => '>= 0.98, on >= 20 bot and >= 200 human identities', 'ok' => false, 'state' => 'no_data', 'detail' => 'only 8 bot / 888 human identities after 2026-12-19'),
					array('name' => 'test_recall', 'value' => 0.102, 'need' => '>= 0.30', 'ok' => false, 'state' => 'fail', 'detail' => '5 of 49 bot identities caught'),
					array('name' => 'replay_human_ids_stricter', 'value' => 2, 'need' => '<= 0', 'ok' => false, 'state' => 'fail', 'detail' => '82 of 40000 human-labelled decisions stricter'),
					array('name' => 'replay_adds_value', 'value' => '0 bot-labelled decisions newly caught; 0 flagged identities nothing stops now', 'need' => '>= 1 of either', 'ok' => false, 'state' => 'fail', 'detail' => 'of 1200 bot-labelled decisions; 2 identities flagged in all'))))),
	'clf_labels' => array('positives' => 150, 'needed' => 100, 'humans' => 900, 'sources' => array('honeypot' => 50, 'refuted_claim' => 20, 'ground_truth' => 80),
		'positive_identities' => 60, 'human_identities' => 400, 'sources_ids' => array('honeypot' => 20, 'refuted_claim' => 10, 'ground_truth' => 30),
		'human_sources' => array('human' => 700, 'purchased' => 150, 'ground_truth' => 50), 'human_sources_ids' => array('human' => 300, 'purchased' => 70, 'ground_truth' => 30)),
	'dash' => array('v' => 1, 'hours' => $hours, 'days7' => $days7, 'lastweek' => array_fill(0, 24, 90),
		'funnel' => array('js' => array('served' => 200, 'solved' => 150, 'passed' => 140, 'failed' => 20, 'median_s' => 2.5), 'captcha' => array('served' => 40, 'solved' => 30, 'passed' => 28, 'failed' => 8, 'median_s' => 9)),
		'readiness' => array('rules' => array('r1exp01' => array('h24' => 90, 'd7' => 400, 'ips' => 50, 'devs' => 30, 'tok' => 1.5)), 'lists' => array('block:hosting' => array('h24' => 12, 'd7' => 60, 'ips' => 3, 'devs' => 2, 'tok' => 0.0))),
		'top' => array('ips' => array($row($IP1, 500), $row($IP6, 200), $row($IP3, 90)), 'devices' => array($row($DEV1, 300), $row($DEV2, 120)),
			'uas' => array($row('curl/8.4.0', 400), $row($UA_CHROME, 1200), $row($UA_PROBE, 60)),
			'paths' => array($row('/shop/item-1?ref=' . $IP1, 300), $row('/login', 200), $row($PATH_OID, 50)), 'countries' => array($row('IR', 1500), $row('US', 400)),
			'asns' => array($row(44244, 1200), $row(24940, 400))),
		'families' => array(array('curl', 400, 100, 250, 50, 12, 24940, 'curl/'))));
file_put_contents($dir . '/an/analyzer/snapshot.json', json_encode($snap));

// ---------------------------------------------------------------- build the two files
$t0 = microtime(true);
$m_doc = gp_export_build(array('window' => '24h', 'masked' => true, 'now' => $now, 'actor' => 'admin', 'role' => 'admin'));
$m_json = gp_export_json($m_doc);
$u_doc = gp_export_build(array('window' => '7d', 'masked' => false, 'now' => $now, 'actor' => 'admin', 'role' => 'admin'));
$u_json = gp_export_json($u_doc);
$secs = microtime(true) - $t0;
$m = json_decode($m_json, true);
$u = json_decode($u_json, true);
$keys = array('meta', 'settings', 'reports', 'models', 'system', 'changes');
t_ok('the masked export is valid JSON (' . round(strlen($m_json) / 1024) . ' KB, both files built in ' . round($secs, 2) . ' s)', is_array($m) && json_last_error() === JSON_ERROR_NONE);
t_ok('the unmasked export is valid JSON', is_array($u));
t_ok('both have exactly the top-level keys meta, settings, reports, models, system, changes, in that order', array_keys($m) === $keys && array_keys($u) === $keys);
t_ok('pretty-printed UTF-8 (one key per line, "…" written as itself, slashes unescaped)', strpos($m_json, "{\n    \"meta\": {\n") === 0 && strpos($m_json, '…') !== false && strpos($m_json, '\\/') === false);
t_ok('meta: format version 1, the Bot Guard version, generated_at in ISO 8601 with the offset, the panel time zone, window and masked',
	$m['meta']['export_format_version'] === 1 && $m['meta']['bot_guard_version'] === trim((string)file_get_contents($ROOT . '/VERSION'))
	&& preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $m['meta']['generated_at']) === 1 && $m['meta']['generated_at'] === date('c', $now)
	&& $m['meta']['panel_time_zone']['name'] === date_default_timezone_get() && $m['meta']['window'] === '24h' && $m['meta']['masked'] === true
	&& $u['meta']['window'] === '7d' && $u['meta']['masked'] === false);
t_ok('the file name is bot-guard-export-YYYYMMDD-HHMM.json in the panel time zone', gp_export_filename($now) === 'bot-guard-export-' . date('Ymd-Hi', $now) . '.json'
	&& preg_match('/^bot-guard-export-\d{8}-\d{4}\.json$/', gp_export_filename($now)) === 1);

// ---------------------------------------------------------------- rule 1: no secret, not even part of one
$secrets = array('token secret' => $SECRET, 'holdout salt' => $SALT, 'Redis password' => $REDIS_PW, 'operator test key' => $TEST_KEY, 'staff key' => $STAFF,
	'panel session secret' => $SESSION_SECRET, 'panel password hash' => $PANEL_HASH, 'admin password hash' => $ADMIN_HASH, 'operator password hash' => $OP_HASH,
	'feed API key' => $FEED_KEY, 'bearer token' => $BEARER);
$strings = function ($v) use (&$strings) { $o = array(); if (is_string($v)) { return array($v); } if (is_array($v)) { foreach ($v as $k => $x) { if (is_string($k)) { $o[] = $k; } $o = array_merge($o, $strings($x)); } } return $o; };
foreach (array('masked' => array($m_json, $m), 'unmasked' => array($u_json, $u)) as $label => $pair) {
	$blob = $pair[0] . "\0" . implode("\0", $strings($pair[1]));
	$found = array();
	foreach ($secrets as $what => $val) {
		if (strpos($blob, $val) !== false) { $found[] = $what; continue; }
		// Any 12-character piece of it (of the hash part of a password hash): a secret cut or printed in part.
		$body = $val[0] === '$' ? substr($val, strrpos($val, '$') + 1) : $val;
		for ($i = 0; $i + 12 <= strlen($body); $i++) { if (strpos($blob, substr($body, $i, 12)) !== false) { $found[] = $what . ' (part)'; break; } }
	}
	t_ok('the ' . $label . ' export holds no secret of the install, whole or in part (' . count($secrets) . ' secrets checked' . ($found ? ': found ' . implode(', ', $found) : '') . ')', $found === array());
}
$v = $m['settings']['values'];
t_ok('the secret settings are "[redacted]" with set = true: secret, holdout_salt, redis.password, challenge.test_key',
	$v['secret']['value'] === '[redacted]' && $v['secret']['set'] === true && $v['holdout_salt']['value'] === '[redacted]' && $v['redis.password']['value'] === '[redacted]'
	&& $v['redis.password']['set'] === true && $v['challenge.test_key']['value'] === '[redacted]');
t_ok('the leaked values are replaced, not dropped: the rule note, the job error, its alert and the Change history value say "[redacted]"',
	$m['settings']['rules']['rules'][0]['note'] === '[redacted]' && in_array('[redacted]', array_column($m['system']['alerts'], 'text'), true)
	&& strpos((string)$m['system']['jobs']['verify']['last_error'], '[redacted]') !== false
	&& in_array('[redacted]', array_column($m['changes'], 'new'), true));
t_ok('the feed URL keeps its host and other parameters, its api_key value is redacted',
	$m['settings']['auto_updated_lists']['lists'][0]['url'] === 'https://feeds.example.com/ranges.txt?api_key=[redacted]&fmt=txt');
t_ok('scrub: key=value parameters, Bearer values and written-out key headers are redacted; plain text is left alone',
	gp_export_scrub_text('GET /x?token=abc123&page=2') === 'GET /x?token=[redacted]&page=2'
	&& gp_export_scrub_text('Authorization: Bearer abcdefgh12345678') === 'Authorization: Bearer [redacted]'
	&& gp_export_scrub_text('X-Api-Key: 0123456789abcdef') === 'X-Api-Key: [redacted]'
	&& gp_export_scrub_text('The secret is still the placeholder.') === 'The secret is still the placeholder.'
	&& gp_export_scrub_text('/shop/item-1') === '/shop/item-1');
t_ok('the secret list includes this install\'s values and leaves out placeholders and short values', (function () use ($SECRET, $STAFF, $ADMIN_HASH, $SESSION_SECRET) {
	$s = gp_export_secret_values();
	return in_array($SECRET, $s, true) && in_array($STAFF, $s, true) && in_array($ADMIN_HASH, $s, true) && in_array($SESSION_SECRET, $s, true)
		&& !in_array('CHANGE_ME', $s, true) && min(array_map('strlen', $s)) >= 6;
})());

// ---------------------------------------------------------------- rule 2: masking
$rx4 = '/(?<![0-9.])(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}(?![0-9]|\.\d)/';
$rxdev = '/(?<![0-9a-f])[0-9a-f]{24}(?![0-9a-f])/';
$v6 = function ($json) { $n = 0; preg_match_all('/[0-9A-Fa-f:]*:[0-9A-Fa-f:]*:[0-9A-Fa-f:.]*/', $json, $mm); foreach ($mm[0] as $c) { $c = rtrim($c, ':'); if (strlen($c) > 2 && filter_var($c, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && substr($c, -2) !== '::') { $n++; } } return $n; };
// Outside the User-Agent fields (left as they are, whatever they hold), every IPv4 still in the file must follow "/" or a letter.
$no_ua = function ($d) use (&$no_ua) {
	if (!is_array($d)) { return $d; }
	foreach ($d as $k => $v) { $d[$k] = (is_string($k) && in_array($k, gp_export_ua_keys(), true)) ? '(User-Agent field)' : $no_ua($v); }
	return $d;
};
$m_rest = $m; $m_rest['reports']['top_lists']['user_agents'] = array();
$m_rest_json = gp_export_json($no_ua($m_rest));
preg_match_all($rx4, $m_rest_json, $m4, PREG_OFFSET_CAPTURE);
$left4 = array();
foreach ($m4[0] as $hit) { if (!preg_match('~[/A-Za-z]~', substr($m_rest_json, $hit[1] - 1, 1))) { $left4[] = $hit[0]; } }
$has = function ($json, $v) { return preg_match('/(?<![0-9A-Za-z.:])' . preg_quote($v, '/') . '(?![0-9A-Za-z])/', $json) === 1; };
$found = array_values(array_filter(array($IP1, $IP2, $IP3, '203.0.113.9', '198.51.100.7', $IP6, '2001:db8:7::9', $DEV1, $DEV2), function ($v) use ($has, $m_json) { return $has($m_json, $v); }));
t_ok('masked: none of the install\'s addresses or device ids is in the file' . ($found ? ' (found ' . implode(', ', $found) . ')' : ''), $found === array());
t_ok('masked: outside the User-Agent fields, every full IPv4 left in the file is right after "/" or a letter (a version such as Chrome/130.0.0.1 or v1.2.3.4)' . ($left4 ? ' (found ' . implode(', ', array_slice(array_unique($left4), 0, 5)) . ')' : ''),
	$left4 === array() && count($m4[0]) > 0);
preg_match_all($rxdev, $m_json, $md);
t_ok('masked: the only 24-hex value left is the database id in a path (free text is not searched for device ids)' . ($md[0] ? ' (' . implode(', ', array_slice(array_unique($md[0]), 0, 5)) . ')' : ''),
	array_values(array_unique($md[0])) === array(substr($PATH_OID, 6)));
t_ok('masked: no full IPv6 address', strpos($m_json, $IP6) === false && $v6($m_json) === 0);
t_ok('masked: addresses keep three octets / three groups and devices their first 6 characters (5.114.47.x style; a1b2c3…)',
	$m['reports']['top_lists']['ips'][0]['value'] === '203.0.113.x' && $m['reports']['top_lists']['ips'][1]['value'] === '2001:db8:5::x'
	&& $m['reports']['top_lists']['devices'][0]['value'] === 'a1b2c3…' && $m['reports']['busiest_address']['address'] === '198.51.100.x'
	&& $m['changes'][count($m['changes']) - 1]['key'] === 'a1b2c3…' && $m['changes'][count($m['changes']) - 1]['ip'] === '192.0.2.x'
	&& $m['settings']['ip_lists']['lists'][0]['entries'][0]['entry'] === '203.0.113.x' && $m['reports']['top_lists']['paths'][0]['value'] === '/shop/item-1?ref=203.0.113.x');
// The three cases of the masking rule (by field, not by value).
$ua_m = array_column($m['reports']['top_lists']['user_agents'], 'value');
t_ok('masked: a User-Agent is never changed: Chrome/130.0.0.1 in the busiest address\'s User-Agent and in the User-Agent top list, a version after a space, a rule\'s User-Agent condition',
	$m['reports']['busiest_address']['user_agents'][0]['user_agent'] === $UA_CHROME && in_array($UA_CHROME, $ua_m, true) && in_array($UA_PROBE, $ua_m, true)
	&& $m['reports']['top_lists']['user_agents'] === $u['reports']['top_lists']['user_agents'] && $m['settings']['rules']['rules'][0]['ua']['values'] === array('curl', $UA_RULE)
	&& strpos($m_json, '"' . $UA_CHROME . '"') !== false);
t_ok('masked: the same visitor\'s address is masked (198.51.100.23 -> 198.51.100.x) next to its unchanged Chrome/130.0.0.1 User-Agent',
	$m['reports']['busiest_address']['address'] === '198.51.100.x' && $u['reports']['busiest_address']['address'] === $IP2 && $u['reports']['busiest_address']['user_agents'][0]['user_agent'] === $UA_CHROME);
t_ok('masked: an address inside a rule note is masked (after a space, after "=", an IPv6); a version after "/" or a letter in the same note is not',
	$m['settings']['rules']['rules'][1]['note'] === $NOTE_OUT && $u['settings']['rules']['rules'][1]['note'] === $NOTE_IN, $m['settings']['rules']['rules'][1]['note']);
t_ok('masked: a database id in a path stays (24 hex characters in free text are not a device id)', in_array($PATH_OID, array_column($m['reports']['top_lists']['paths'], 'value'), true));
t_ok('masked: AS numbers and countries are kept', strpos($m_json, '"AS44244"') !== false && $m['reports']['top_lists']['countries'][0]['value'] === 'IR'
	&& $m['reports']['where_requests_come_from']['networks'][0]['asn'] === 'AS44244' && $m['reports']['busiest_address']['country'] === 'IR');
preg_match_all($rx4, $u_json, $u4);
t_ok('unmasked: the full addresses and device ids are there', in_array($IP1, $u4[0], true) && in_array($IP2, $u4[0], true) && strpos($u_json, $DEV1) !== false
	&& strpos($u_json, $DEV2) !== false && strpos($u_json, '"' . $IP6 . '"') !== false && $u['reports']['top_lists']['devices'][0]['value'] === $DEV1);
t_ok('mask helpers: free text masks an IPv4 / IPv6 unless it follows "/" or a letter, and no device id; a time, an AS number and a version with three parts stay',
	gp_export_mask_text('5.114.47.200') === '5.114.47.x' && gp_export_mask_text('from 2001:db8::1 at 12:30:45') === 'from 2001:db8:0::x at 12:30:45'
	&& gp_export_mask_text('Chrome/130.0.0.1') === 'Chrome/130.0.0.1' && gp_export_mask_text('v1.2.3.4 and /files/1.2.3.4') === 'v1.2.3.4 and /files/1.2.3.4'
	&& gp_export_mask_text('ip=1.2.3.4 (5.6.7.8), "9.9.9.9"') === 'ip=1.2.3.x (5.6.7.x), "9.9.9.x"' && gp_export_mask_text('/x/2001:db8::1') === '/x/2001:db8::1'
	&& gp_export_mask_text('dev ' . $DEV2 . '.') === 'dev ' . $DEV2 . '.' && gp_export_mask_text('AS44244 v2026.12.15') === 'AS44244 v2026.12.15'
	&& gp_export_mask_text('203.0.113.0/24') === '203.0.113.x/24' && gp_export_mask_dev('dev3') === 'de…');
t_ok('mask helpers: an address field masks the address or address/prefix whatever is before it; an identity is an address or a device id',
	gp_export_mask_addr('203.0.113.0/24') === '203.0.113.x/24' && gp_export_mask_addr('2001:db8:5:6::/64') === '2001:db8:5::x/64' && gp_export_mask_addr('via/198.51.100.4') === 'via/198.51.100.x'
	&& gp_export_mask_identity('198.51.100.23') === '198.51.100.x' && gp_export_mask_identity($DEV2) === '0f1e2d…' && gp_export_mask_identity('') === '');
t_ok('mask by field: a log row keeps its User-Agent and masks ip and dev; a path and a note follow the free-text rule; an address list; look-up keys',
	gp_export_mask_all(array('rows' => array(array('ip' => '203.0.113.5', 'dev' => $DEV1, 'ua' => 'Probe 1.2.3.4 Chrome/130.0.0.1', 'p' => '/a?x=203.0.113.6', 'note' => 'v1.2.3.4 from 1.2.3.4')),
		'ip' => array('192.0.2.1', '192.0.2.2'), 'user_agents' => array('X 10.0.0.1'), 'by_identity' => array('203.0.113.5' => 1, $DEV1 => 2, '203.0.113.0/24' => 3))) === array(
		'rows' => array(array('ip' => '203.0.113.x', 'dev' => 'a1b2c3…', 'ua' => 'Probe 1.2.3.4 Chrome/130.0.0.1', 'p' => '/a?x=203.0.113.x', 'note' => 'v1.2.3.4 from 1.2.3.x')),
		'ip' => array('192.0.2.x', '192.0.2.x'), 'user_agents' => array('X 10.0.0.1'), 'by_identity' => array('203.0.113.x' => 1, 'a1b2c3…' => 2, '203.0.113.x/24' => 3)));

// ---------------------------------------------------------------- what the sections hold
$s = $m['settings'];
t_ok('settings: every setting with its value and source (default / config file / panel)',
	count($s['values']) > 80 && $s['values']['hard_block_score']['source'] === 'panel' && $s['values']['hard_block_score']['value'] === 70
	&& $s['values']['honeypot_path']['source'] === 'config_file' && $s['values']['honeypot_path']['value'] === '/old-archive'
	&& in_array('default', array_column($s['values'], 'source'), true) && isset($s['values']['enforce.block'], $s['values']['limits.window'], $s['values']['analyzer.purchase_routes']));
t_ok('settings: rules with hits and the Test-mode rollout numbers', $s['rules']['count'] === 2 && $s['rules']['rules'][0]['hits']['d7'] === 400
	&& $s['rules']['rules'][0]['rollout']['hits_7d'] === 400 && preg_match('/^\d{4}-/', $s['rules']['rules'][0]['hits']['last']) === 1);
$l0 = $s['ip_lists']['lists'][0]; $l1 = $s['ip_lists']['lists'][1];
t_ok('settings: IP lists with name, type, mode, status, entry count, hits and last hit; entries only for a list of at most 200',
	$l0['name'] === 'Hosting ranges' && $l0['type'] === 'block' && $l0['mode'] === 'monitor' && $l0['status'] === 'enabled' && $l0['entry_count'] === 3
	&& count($l0['entries']) === 3 && $l0['hits']['h24'] === 12 && $l0['hits']['d7'] === 60 && $l0['hits']['last'] !== null
	&& $l1['entry_count'] === 300 && $l1['entries'] === null && isset($l1['entries_note']));
$fd = $s['auto_updated_lists']['lists'][0];
t_ok('settings: auto-updated lists with destination, schedule, last run, result, entries and source', $fd['destination'] === 'allow' && $fd['schedule'] === 'daily'
	&& $fd['last_run'] !== null && $fd['result'] === 'ok' && $fd['entries'] === 42 && $fd['source'] === 'download');
t_ok('settings: temporary decisions (Redis down here: none, and it says so), never-check lists and the bot lists',
	$s['temporary_decisions']['redis_reachable'] === false && $s['temporary_decisions']['decisions'] === array()
	&& $s['never_check']['exempt_paths']['value'] === array('/exempt-me', '/healthz') && $s['never_check']['exempt_paths']['source'] === 'config_file'
	&& isset($s['known_bots']['value'], $s['preview_bots']['value'], $s['bot_suffixes']['value'], $s['bot_asns'], $s['bot_ranges'], $s['purchase_routes']));
$r = $m['reports'];
t_ok('reports: totals and per hour over the window (24 buckets / 168 with 7 d), each section names its window',
	$r['totals']['window'] === '24h' && $r['totals']['requests'] === 2400 && count($r['per_hour']['hours']) === 24 && $r['per_hour']['hours'][0]['requests_same_hour_last_week'] === 90
	&& $u['reports']['totals']['window'] === '7d' && $u['reports']['totals']['requests'] === 16800 && count($u['reports']['per_hour']['hours']) === 168
	&& $r['funnel']['window'] === '24h' && $r['score_reasons']['window'] === '24h' && $r['ready_to_switch_on']['window'] === '7d');
t_ok('reports: headline, biggest bots, networks, funnel, top lists, reasons, rules by hits, ready to switch on, score, coverage, unverified, exclusions',
	$r['headline']['kpi']['requests']['value'] === 2400 && $r['headline']['kpi']['requests']['change'] === '+20 %' && $r['biggest_bots']['bots'][0]['bot'] === 'curl'
	&& $r['where_requests_come_from']['networks'][0]['people'] > 0 && $r['funnel']['browser_check']['solve_rate_pct'] === 75.0
	&& count($r['top_lists']['user_agents']) === 3 && $r['score_reasons']['reasons'][0]['code'] === 'UA_SCRIPT' && $r['rules_by_hits']['rules'][0]['name'] === 'Scripts'
	&& $r['ready_to_switch_on']['items'][0]['id'] === 'r1exp01' && $r['ready_to_switch_on']['items'][0]['verdict'] === 'unknown'
	&& $r['ready_to_switch_on']['items'][0]['not_known'] === array(gp_t('ready_u_index'))
	&& $r['score_distribution']['score']['60+'] === 80 && $r['signal_coverage']['signals']['rep']['pct'] === 40.0
	&& $r['unverified_addresses']['count'] === 3 && $r['monitoring_exclusions']['hidden_requests'] === 40);
$md_ = $m['models'];
t_ok('models: labels by source (identities, sessions), live and candidate per model with every gate, next training',
	$md_['labels']['bot']['honeypot'] === array('identities' => 20, 'sessions' => 50) && $md_['labels']['human']['purchased']['sessions'] === 150
	&& $md_['clf']['live']['exists'] === true && $md_['clf']['candidate']['gates'][0] === array('gate' => 'auc', 'label' => $md_['clf']['candidate']['gates'][0]['label'], 'measured' => 0.81, 'needed' => 0.85, 'result' => 'fail', 'detail' => '')
	&& $md_['clf']['candidate']['gates'][1]['result'] === 'ok' && $md_['ml']['live'] === array('exists' => false) && isset($md_['clf']['next_training']['kind']));
$cg_ = array();
foreach ($md_['clf']['candidate']['gates'] as $r_) { $cg_[$r_['gate']] = $r_; }
t_ok('models.clf.candidate.gates has the 2026.12.19 rows: measured, needed, result (not_enough_data or fail) and what each was measured on',
	array_keys($cg_) === array('auc', 'positives', 'time_forward_precision', 'test_recall', 'replay_human_ids_stricter', 'replay_adds_value')
	&& $cg_['time_forward_precision'] === array('gate' => 'time_forward_precision', 'label' => 'Precision on the later identities (time-forward)', 'measured' => 0.3333,
		'needed' => '>= 0.98, on >= 20 bot and >= 200 human identities', 'result' => 'not_enough_data', 'detail' => 'only 8 bot / 888 human identities after 2026-12-19')
	&& $cg_['test_recall']['result'] === 'fail' && $cg_['test_recall']['measured'] === 0.102 && $cg_['test_recall']['detail'] === '5 of 49 bot identities caught'
	&& $cg_['replay_human_ids_stricter']['result'] === 'fail' && $cg_['replay_human_ids_stricter']['measured'] === 2
	&& $cg_['replay_adds_value']['result'] === 'fail' && strpos($cg_['replay_adds_value']['label'], 'catches what the current protection misses') !== false
	&& $cg_['replay_adds_value']['measured'] === '0 bot-labelled decisions newly caught; 0 flagged identities nothing stops now');
$sy = $m['system'];
t_ok('system: jobs, Redis reachable, the last guard error, log storage, GeoIP, permissions, alerts',
	$sy['jobs']['verify']['state'] === 'failing' && $sy['redis']['reachable'] === false && $sy['redis']['auth'] === 'on' && array_key_exists('last_error', $sy['guard'])
	&& isset($sy['guard']['errors_last_hour']['redis_auth'], $sy['guard']['errors_last_hour']['token_hmac'], $sy['log_storage']['total_bytes'], $sy['permissions']['entries_scanned'])
	&& array_key_exists('country', $sy['geoip']) && in_array('redis_down', array_column($sy['alerts'], 'id'), true));
t_ok('changes: the newest Change history entries, newest first, each with an ISO time', count($m['changes']) === 3 && $m['changes'][0]['event'] === 'config'
	&& preg_match('/^\d{4}-\d\d-\d\dT/', $m['changes'][0]['time']) === 1 && !isset($m['changes'][0]['ts']));
for ($i = 0; $i < 120; $i++) { gp_audit_append(array('event' => 'filter_save', 'actor' => 'admin', 'ip' => $IP3, 'key' => 'f' . $i, 'old' => null, 'new' => null)); }
t_ok('changes: at most the newest 100', count(gp_export_build(array('now' => $now))['changes']) === 100);

// ---------------------------------------------------------------- the Change history line, the route, the page
gp_export_audit('admin', $IP3, '7d', false, gp_export_filename($now));
$last = gp_audit_read(1)[0] ?? array();
t_ok('each export writes "Export downloaded" to Change history with the window and masked yes/no', ($last['event'] ?? '') === 'export_downloaded' && ($last['key'] ?? '') === 'Export downloaded'
	&& ($last['new']['window'] ?? '') === '7d' && ($last['new']['masked'] ?? '') === 'no' && ($last['actor'] ?? '') === 'admin' && in_array('export_downloaded', gp_audit_events(), true));
t_ok('the route is admin only: GET and POST need admin; operator and demo are refused', gp_acl_required('export', 'GET') === 'admin' && gp_acl_required('export', 'POST') === 'admin'
	&& gp_acl_allows('admin', 'export', 'GET') && gp_acl_allows('admin', 'export', 'POST') && !gp_acl_allows('operator', 'export', 'GET') && !gp_acl_allows('operator', 'export', 'POST')
	&& !gp_acl_allows('demo', 'export', 'GET'));
$idx = (string)file_get_contents($ROOT . '/panel/index.php');
t_ok('index.php: the POST is handled only after the global CSRF check and the ACL check (both come before the route switch)',
	strpos($idx, "case 'export':") !== false && strpos($idx, 'gp_export_send($_POST') > strpos($idx, "gp_t('err_csrf')") && strpos($idx, 'gp_export_send($_POST') > strpos($idx, 'gp_acl_allows($gp_role, $gp_route'));
require_once $ROOT . '/panel/shell.php';     // 2026.12.22: the menu model
require_once $ROOT . '/panel/queries.php';
$nm = array_keys(gp_nav_model()['health'][3]);
t_ok('the menu has Export under Health, after Change history', in_array('audit', $nm, true) && array_search('export', $nm, true) === array_search('audit', $nm, true) + 1
	&& gp_t('nav_export') === 'Export');
ob_start();
$windows = gp_export_windows();
require $ROOT . '/panel/views/export.php';
$html = explode('id="queries"', (string)ob_get_clean())[0];      // the section Queries below it: scripts/queries-selftest.php, panel-queries-test.js
t_ok('the page: 4 lines of description, the window choice (24 h checked), the mask box checked by default after a hidden 0, one Export button, CSRF, no lock',
	substr_count($html, '<li>') === 4 && preg_match('~<input type="radio" name="window" value="24h" checked>~', $html) === 1 && strpos($html, 'value="7d">') !== false
	&& preg_match('~<input type="hidden" name="mask" value="0">\s*<label class="gp-check"><input type="checkbox" name="mask" value="1" checked~', $html) === 1
	&& substr_count($html, 'type="submit"') === 1 && strpos($html, 'name="csrf" value="' . gp_csrf_token() . '"') !== false && strpos($html, 'data-no-lock') !== false
	&& strpos($html, 'method="post" action="index.php?r=export"') !== false);
// The readers keep their usual caches (the job first-seen times, the exposure probe), as on the Dashboard; the export itself adds no file.
$ls = function () use ($dir) { $o = array(); $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) { if ($f->isFile()) { $o[] = substr($f->getPathname(), strlen($dir)); } } sort($o); return $o; };
$before = $ls();
gp_export_json(gp_export_build(array('window' => '7d', 'masked' => false, 'now' => $now)));
$after = $ls();
$holds = array_filter($after, function ($f) use ($dir) { return strpos((string)@file_get_contents($dir . $f), 'export_format_version') !== false; });
t_ok('nothing is kept on the server: building the file adds no file, and no file holds an export', $before === $after && $holds === array());

// A fresh install: no snapshot, no rules, no lists, no Change history. The file is still complete and valid.
putenv('GV_ANALYZER_DIR=' . $dir . '/empty-an'); putenv('GV_RULES=' . $dir . '/empty-rules.json'); putenv('GV_LISTS_DIR=' . $dir . '/empty-lists');
putenv('GV_AUDIT=' . $dir . '/empty-audit.jsonl');
@mkdir($dir . '/empty-an', 0700); @mkdir($dir . '/empty-lists', 0700);
$e = json_decode(gp_export_json(gp_export_build(array('window' => '7d', 'now' => $now))), true);
t_ok('a fresh install (no snapshot, rules, lists or history): every top-level key, empty sections, the snapshot marked missing', is_array($e) && array_keys($e) === $keys
	&& $e['reports']['snapshot']['available'] === false && $e['reports']['per_hour']['hours'] === array() && $e['settings']['rules']['rules'] === array()
	&& $e['settings']['ip_lists']['lists'] === array() && $e['changes'] === array() && $e['models']['labels'] === null);
t_ok('mask: two keys that mask alike are both kept', gp_export_mask_all(array('203.0.113.5' => 1, '203.0.113.9' => 2)) === array('203.0.113.x' => 1, '203.0.113.x (2)' => 2));
// Before the search index job has worked the evidence out (just updated, no cron, a rule edited since): gp_ready_of() says false.
$nv = gp_export_verdict(array('h24' => 3, 'd7' => 9, 'ips' => 2, 'devs' => 2, 'tok' => 0), '', false);
t_ok('a rule or list whose evidence is not worked out yet is exported with its verdict and no matched_7d', $nv['verdict'] !== '' && !array_key_exists('matched_7d', $nv));
restore_error_handler();
t_ok('no PHP warning, notice or deprecation while the files were built' . ($GP_WARN ? ': ' . implode(' | ', array_slice(array_unique($GP_WARN), 0, 5)) : ''), $GP_WARN === array());

echo "PASS $PASS  FAIL $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
