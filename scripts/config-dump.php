<?php
// Print the guard's EFFECTIVE configuration as JSON, for the Python analyzer.
//
//   php scripts/config-dump.php
//   php scripts/config-dump.php --config /full/path/to/config.php
//   php scripts/config-dump.php --redis-credentials     (analyzer bridge only)
//   php scripts/config-dump.php --get log_retention_days (one top-level scalar,
//       printed bare, for shell scripts; secrets and redis are refused)
//
// The config is loaded through the guard's own gv_cfg_load()/gv_cfg_defaults(),
// so the dump reflects the shipped defaults and the forced-monitor rule exactly
// as the guard sees them. This is what lets the analyzer tune against the
// thresholds actually in force instead of a copy that drifted.
//
// secret and holdout_salt are removed unconditionally. There is no flag to
// print them: this output is meant to be piped, logged and pasted into issues.
// redis.password and redis.username are removed by default for the same reason.
// The ONE exception is --redis-credentials, which prints nothing but the redis
// block (credentials included) and the panel's analyzer settings for analyzer/bridge.py to read over a pipe so
// the analyzer connects with the same settings as the guard. It is not meant
// to be run by hand, logged or captured.
// The CLI, or a CGI build of php run from a shell (cPanel cron's PATH often finds php-cgi first; `php -q` suppresses its HTTP
// headers). A web request (REQUEST_METHOD / REMOTE_ADDR set) never gets here: scripts/.htaccess denies the directory.
if (!(PHP_SAPI === 'cli' || (strncmp(PHP_SAPI, 'cgi', 3) === 0 && !isset($_SERVER['REQUEST_METHOD']) && !isset($_SERVER['REMOTE_ADDR'])))) { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);

$gv_argv   = isset($argv) && is_array($argv) ? $argv : array();
$gv_config = '';
$gv_creds  = false;
$gv_get    = '';
for ($i = 1; $i < count($gv_argv); $i++) {
	if ($gv_argv[$i] === '--config' && isset($gv_argv[$i + 1])) {
		$gv_config = (string)$gv_argv[$i + 1];
		$i++;
	} elseif (strncmp($gv_argv[$i], '--config=', 9) === 0) {
		$gv_config = substr($gv_argv[$i], 9);
	} elseif ($gv_argv[$i] === '--get' && isset($gv_argv[$i + 1])) {
		$gv_get = (string)$gv_argv[$i + 1];
		$i++;
	} elseif ($gv_argv[$i] === '--redis-credentials') {
		$gv_creds = true;
	} elseif ($gv_argv[$i] === '--help' || $gv_argv[$i] === '-h') {
		fwrite(STDERR, "Usage: php scripts/config-dump.php [--config /path/to/config.php] [--redis-credentials]\n");
		exit(0);
	}
}

if ($gv_config !== '') {
	if (!is_file($gv_config)) {
		fwrite(STDERR, 'ERROR: config file not found: ' . $gv_config . "\n");
		exit(2);
	}
	putenv('GV_CONFIG=' . $gv_config);
}

require __DIR__ . '/../guard/guard.php';

$gv_cfg = gv_cfg_load();
// The analyzer settings the panel owns and the guard does not know (2026.12.19: the bot model's time-forward, recall and Replay gates,
// panel/panel_keys.php): read from the same overlay with the panel's rules, so analyzer/config.py gets them in the analyzer block like
// every other analyzer.* setting. gv_cfg_load() drops them, by design.
if (is_file(__DIR__ . '/../panel/panel_keys.php')) {
	if (!defined('GP_BOOT')) { define('GP_BOOT', 1); }
	require_once __DIR__ . '/../panel/panel_keys.php';
	$gv_cfg = gp_overlay_apply_panel_keys($gv_cfg);
}

// --get KEY: one top-level scalar, bare, for guard-logrotate.sh. Exit 3 when the
// key is unknown, secret or not a scalar, so the caller falls back to its default.
if ($gv_get !== '') {
	if (in_array($gv_get, array('secret', 'holdout_salt', 'redis'), true)
		|| !array_key_exists($gv_get, $gv_cfg) || !is_scalar($gv_cfg[$gv_get])) {
		exit(3);
	}
	$gv_v = $gv_cfg[$gv_get];
	echo (is_bool($gv_v) ? ($gv_v ? 'true' : 'false') : (string)$gv_v) . "\n";
	exit(0);
}

// Strip the secrets. unset() rather than masking: a masked value still leaks
// its length, and nothing downstream has any use for any of these keys.
// panel_* is stripped defensively - the panel keeps its credentials in
// panel/panel.config.php and they can never reach the guard config, but an
// operator who pastes something into the wrong file should not publish a hash.
$gv_cfg_all = $gv_cfg;
if ($gv_creds) {
	// The analyzer settings saved in the panel ride along: config.load() needs
	// both, and one PHP process per load is enough.
	$gv_cfg = array(
		'redis'    => isset($gv_cfg['redis']) && is_array($gv_cfg['redis']) ? $gv_cfg['redis'] : array(),
		'analyzer' => isset($gv_cfg['analyzer']) && is_array($gv_cfg['analyzer']) ? $gv_cfg['analyzer'] : array(),
		'php_timezone' => date_default_timezone_get(),
		// What the dashboard snapshot leaves out (panel Settings -> Monitoring), the server's own addresses and the panel's URL prefix.
		'monitor' => gv_monitor_cfg($gv_cfg_all),
		'server_addresses' => gv_server_addresses(),
		'panel_prefix' => trim((string)@file_get_contents(rtrim((string)$gv_cfg_all['log_dir'], '/\\') . '/.panel-prefix', false, null, 0, 300)),
		// The key of the challenge share (challenge.pct), for Replay to put each visitor in the same bucket as the guard. It is DERIVED
		// from the secret by a one-way HMAC (gv_share_key): it names buckets and cannot sign or verify a token or a nonce. '' while the
		// secret is unconfigured.
		'challenge_share_key' => ($gv_cfg_all['secret'] !== 'CHANGE_ME') ? gv_share_key($gv_cfg_all['secret']) : '',
		// The link-preview names (2026.12.15): the analyzer's labels ignore a refuted crawler claim of one of them (analyzer/labels.py).
		'preview_bots' => array_values(array_filter((array)$gv_cfg_all['preview_bots'], 'is_string')),
	);
} else {
	if (isset($gv_cfg['redis']) && is_array($gv_cfg['redis'])) {
		unset($gv_cfg['redis']['password'], $gv_cfg['redis']['username']);
	}
}
unset($gv_cfg['secret'], $gv_cfg['holdout_salt'],
	$gv_cfg['panel'], $gv_cfg['panel_password_hash'], $gv_cfg['panel_session_secret'],
	$gv_cfg['password_hash'], $gv_cfg['session_secret']);

$gv_flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
if (defined('JSON_PRETTY_PRINT')) { $gv_flags |= JSON_PRETTY_PRINT; }
// What the binary that ran this is: the analyzer warns when it is not the command-line build.
$gv_cfg['php_timezone'] = date_default_timezone_get();       // the zone date('Ymd') names the daily log files in (guard/log.php)
// The CAPTCHA types that can be chosen now, [] while one type is in use (2026.12.39): the analyzer cannot see whether keys passed their test.
require_once __DIR__ . '/../guard/captypes.php';
$gv_ct = gv_ct_state($gv_cfg_all);
$gv_cfg['captcha_types'] = $gv_ct['multi'] ? array_keys($gv_ct['on']) : array();
$gv_cfg['_php'] = array('sapi' => PHP_SAPI, 'version' => PHP_VERSION, 'binary' => (string)PHP_BINARY);
$gv_json = json_encode($gv_cfg, $gv_flags);
if ($gv_json === false) {
	fwrite(STDERR, "ERROR: could not encode the configuration as JSON\n");
	exit(2);
}
echo $gv_json . "\n";
