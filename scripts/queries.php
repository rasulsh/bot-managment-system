<?php
// The steps of one run of the Export page's queries (panel/queries.php), called by scripts/queries-cron.sh:
//   pending                exit 0 when there is something to do: a request, an old result to delete, a run that died (cheap: every minute)
//   take [no-timeout]      take the request, store the table "panel" for the run, print the number of queries
//   query N                run query N (this process may be killed)
//   stopped N CODE SECS    write down that query N was killed, or (CODE late) that N and the following were not run
//   finish [q_died]        close the run
if (!(PHP_SAPI === 'cli' || (strncmp(PHP_SAPI, 'cgi', 3) === 0 && !isset($_SERVER['REQUEST_METHOD']) && !isset($_SERVER['REMOTE_ADDR'])))) { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }
define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
define('GP_BOOT', 1);
define('GP_NO_EXEC', 1);            // the crontab check is read from its file, no process is started
$root = dirname(__DIR__);
$cmd = isset($argv[1]) ? (string)$argv[1] : '';
$arg = function ($i) use (&$argv) { return isset($argv[$i]) ? (string)$argv[$i] : ''; };
require_once $root . '/guard/guard.php';
if ($cmd === 'pending') {
	$res = gv_panel_data_path('queries-result.json');
	$age = is_file($res) ? time() - (int)filemtime($res) : 0;           // over 2 minutes and still "running": it died (gp_q_take decides); over a day: delete it
	exit(is_file(gv_panel_data_path('queries-request.json')) || $age > 86400 || ($age > 120 && strpos((string)file_get_contents($res, false, null, 0, 40), '"running"') !== false) ? 0 : 1);
}
foreach (array('config_io', 'auth', 'acl', 'data', 'jobs', 'update', 'replay', 'filters', 'ui', 'reasons', 'overrides', 'labels', 'uarule', 'live', 'flags', 'logpage', 'logindex', 'logsearch', 'dash', 'health', 'geo',
	'rules', 'iplists', 'feeds', 'staff', 'export', 'shell', 'monitor', 'insights', 'ready', 'confirm', 'cases', 'autopilot', 'quickmenu', 'captypes', 'appcheck', 'allowance', 'queries') as $lib) { require_once $root . '/panel/' . $lib . '.php'; }
$GP_LANG = require $root . '/panel/lang.php';
function gp_t($key) { global $GP_LANG; return isset($GP_LANG[$key]) ? $GP_LANG[$key] : $key; }

switch ($cmd) {
	case 'take': echo gp_q_take($arg(2) !== 'no-timeout'), "\n"; exit(0);
	case 'query': gp_q_run_one((int)$arg(2)); exit(0);
	case 'stopped': gp_q_stopped((int)$arg(2), $arg(3), (int)$arg(4)); exit(0);
	case 'finish': gp_q_finish($arg(2)); exit(0);
}
fwrite(STDERR, "Started by scripts/queries-cron.sh.\n");
exit(2);
