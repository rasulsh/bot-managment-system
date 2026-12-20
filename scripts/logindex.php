<?php
// The Request log index (panel/logindex.php): the background job and its commands.
//
//   php scripts/logindex.php cron [--budget=50] [--throttle=50]   one run: the kept days up to date, retention once a day, then (when it was
//                                                                 asked for on Health and tasks) as much of the backfill as the time allows.
//                                                                 Started every minute by the worker cron line (analyzer-cron.sh worker ->
//                                                                 scripts/logindex-cron.sh); no crontab line of its own.
//   php scripts/logindex.php backfill [--throttle=50]             every retained day, now, until done (progress lines; Ctrl-C is safe: the
//                                                                 next run goes on where this one stopped)
//   php scripts/logindex.php rebuild [--throttle=50]              delete the index and build it again from the logs (then the backfill)
//   php scripts/logindex.php status [--json]                      what the last run recorded
//   php scripts/logindex.php check                                SQLite's integrity check of the file (reads all of it: minutes on a big index)
//   php scripts/logindex.php off | on                             switch the index off (the Request log uses the JSONL pager) / on again
//
// --throttle=PCT keeps the job at about PCT percent of one CPU (it rests between batches): on CloudLinux the job counts against the same LVE
// limit as the shop. GV_LOGINDEX_THROTTLE sets the default (50). Exit 0 = done, 1 = an error (in the output and the status file).
if (!(PHP_SAPI === 'cli' || (strncmp(PHP_SAPI, 'cgi', 3) === 0 && !isset($_SERVER['REQUEST_METHOD']) && !isset($_SERVER['REMOTE_ADDR'])))) { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
define('GP_BOOT', 1);
$root = dirname(__DIR__);
require_once $root . '/guard/guard.php';
foreach (array('config_io', 'auth', 'data', 'filters', 'ui', 'monitor', 'logpage', 'logindex', 'logsearch') as $lib) { require_once $root . '/panel/' . $lib . '.php'; }
$GP_LANG = require $root . '/panel/lang.php';
if (!function_exists('gp_t')) {
	function gp_t($key) { global $GP_LANG; return isset($GP_LANG[$key]) ? $GP_LANG[$key] : $key; }
}

$args = isset($argv) && is_array($argv) ? array_slice($argv, 1) : array();
$cmd = $args ? (string)$args[0] : 'status';
$opt = function ($name, $default) use ($args) {
	foreach ($args as $a) { if (strncmp($a, '--' . $name . '=', strlen($name) + 3) === 0) { return substr($a, strlen($name) + 3); } }
	return $default;
};
$env_thr = getenv('GV_LOGINDEX_THROTTLE');
$throttle = max(5, min(100, (int)$opt('throttle', is_string($env_thr) && ctype_digit($env_thr) ? $env_thr : 50)));
$say = function ($m) { echo date('H:i:s') . '  ' . $m . "\n"; };
$line = function (array $s) {
	$bf = is_array($s['backfill'] ?? null) ? $s['backfill'] : array();
	return 'rows ' . number_format((int)($s['rows'] ?? 0)) . ', ' . number_format((int)($s['bytes'] ?? 0) / 1048576, 1) . ' MB, days ' . (int)($s['files'] ?? 0)
		. ' (from ' . (string)($s['oldest_day'] ?? '-') . '), +' . (int)($s['ingested'] ?? 0) . ' rows this run'
		. (($bf['state'] ?? 'none') !== 'none' ? ', backfill ' . $bf['state'] . ' ' . (int)($bf['days_done'] ?? 0) . '/' . (int)($bf['days_total'] ?? 0) . ' days'
			. (isset($bf['eta_s']) && $bf['eta_s'] !== null ? ', about ' . max(1, (int)round($bf['eta_s'] / 60)) . ' min left' : '') : '')
		. (($s['error'] ?? '') !== '' ? ', ERROR ' . $s['error'] : '');
};

switch ($cmd) {
	case 'cron':
		$s = gp_lx_run(array('budget' => max(5, (int)$opt('budget', 50)), 'throttle' => $throttle));
		if (($s['lock'] ?? '') === 'busy') { echo "Another index run is in progress; skipped.\n"; exit(0); }
		if ($s['mode'] === 'off') { echo "The Request log index is switched off.\n"; exit(0); }
		if ($s['mode'] === 'no_driver') { echo 'GV_JOB_WARN: ' . $s['error'] . " (the Request log keeps its JSONL pager)\n"; exit(0); }
		echo $line($s) . "\n";
		exit(!empty($s['ok']) ? 0 : 1);

	case 'backfill':
	case 'rebuild':
		$first = true;
		$say(($cmd === 'rebuild' ? 'Rebuilding' : 'Building') . ' the Request log index for every retained day (' . gp_lx_retention_days() . ' days), throttle ' . $throttle . '% ...');
		do {
			$s = gp_lx_run(array('budget' => 30, 'throttle' => $throttle, 'backfill' => true, 'rebuild' => $first && $cmd === 'rebuild', 'log' => $say));
			$first = false;
			if (($s['lock'] ?? '') === 'busy') { $say('another run holds the lock; waiting'); sleep(5); continue; }
			if (in_array($s['mode'], array('off', 'no_driver'), true)) { $say($s['mode'] === 'off' ? 'the index is switched off (php scripts/logindex.php on)' : $s['error']); exit(1); }
			$say($line($s));
			if (empty($s['ok'])) { exit(1); }
		} while (($s['backfill']['state'] ?? '') === 'running' || ($s['lock'] ?? '') === 'busy');
		$say('Done.');
		exit(0);

	case 'status':
		$s = gp_lx_status();
		if (in_array('--json', $args, true)) { echo json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; exit(0); }
		if (!is_array($s)) { echo "No run recorded yet (" . gp_lx_status_path() . ").\n"; exit(0); }
		echo 'mode ' . $s['mode'] . ', ' . $s['driver'] . ' / SQLite ' . $s['sqlite'] . ' / PHP ' . $s['php'] . ', last run ' . date('Y-m-d H:i:s', (int)$s['last_run'])
			. ', caught up ' . ((int)$s['caught_up_at'] > 0 ? (time() - (int)$s['caught_up_at']) . ' s ago' : 'never') . "\n" . $line($s) . "\n" . gp_lx_db_path() . "\n";
		exit(0);

	case 'check':
		try {
			$db = gp_lx_open_reader();
			$r = (string)$db->val('PRAGMA quick_check');
			echo $r . "\n";
			exit($r === 'ok' ? 0 : 1);
		} catch (\Throwable $e) { echo 'cannot open the index: ' . $e->getMessage() . "\n"; exit(1); }

	case 'off':
	case 'on':
		$ok = gp_lx_set_off($cmd === 'off');
		echo ($ok ? 'The Request log index is ' . ($cmd === 'off' ? 'switched off' : 'switched on') : 'could not write ' . gp_lx_off_path()) . ".\n";
		exit($ok ? 0 : 1);
}
fwrite(STDERR, "Usage: php scripts/logindex.php {cron|backfill|rebuild|status [--json]|check|off|on} [--throttle=PCT] [--budget=SECONDS]\n");
exit(2);
