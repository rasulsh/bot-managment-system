<?php
// Check the guard's EFFECTIVE configuration for settings that are valid but dangerous. Read-only: changes nothing, asks no network.
//
//   php scripts/config-audit.php
//   GV_CONFIG=/full/path/to/config.php php scripts/config-audit.php
//
// Run it after every config change and every update. The config is loaded by the guard's own gv_cfg_load() (guard/config.php or
// GV_CONFIG, then the panel's guard/config.local.json) and checked by gv_config_risks(), like the panel's Dashboard. One line per risk:
// LEVEL code detail. Exit code: 2 = at least one CRITICAL, 1 = warnings only, 0 = nothing (or INFO only), 3 = the config cannot be
// loaded. It never prints the secret, the salt or a Redis credential.
if (!(PHP_SAPI === 'cli' || (strncmp(PHP_SAPI, 'cgi', 3) === 0 && !isset($_SERVER['REQUEST_METHOD']) && !isset($_SERVER['REMOTE_ADDR'])))) { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
ini_set('display_errors', '0');
require __DIR__ . '/../guard/guard.php';

try {
	$gv_cfg = gv_cfg_load();
	// rules.json itself, not gv_rules_load(): that one writes a note to guard-errors.log when the cache is stale.
	$gv_risks = gv_config_risks($gv_cfg, gv_rules_read(gv_rules_path()));
} catch (\Throwable $e) {
	// The class and the line only: the message of a parse error can quote a piece of the file, the secret included.
	fwrite(STDERR, 'ERROR the configuration cannot be loaded: ' . get_class($e) . ' on line ' . $e->getLine() . "\n");
	exit(3);
}
// The one check the panel has as an alert of its own (secret_default): without it a config that was never set up would look fine here.
if ($gv_cfg['secret'] === 'CHANGE_ME') { $gv_risks[] = array('secret_default', 'warning', 'secret is not set: every enforce switch is forced off'); }

$gv_exit = 0;
foreach ($gv_risks as $gv_r) {
	$gv_exit = max($gv_exit, array('critical' => 2, 'warning' => 1, 'info' => 0)[$gv_r[1]]);
	// One line per risk whatever a value holds.
	echo strtoupper($gv_r[1]) . ' ' . $gv_r[0] . ' ' . preg_replace('/[\x00-\x1F\x7F]+/', ' ', $gv_r[2]) . "\n";
}
if (!$gv_risks) { echo "OK no configuration risks\n"; }
exit($gv_exit);
