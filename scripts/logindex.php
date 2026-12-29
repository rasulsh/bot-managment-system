<?php
// The Request log index (panel/logindex.php): the background job and its commands.
//
//   php scripts/logindex.php cron [--budget=50] [--throttle=50] [--max-rows-per-second=5000]   one run: the kept days up to date, retention once a day, then (when it was
//                                                                 asked for on Health and tasks) as much of the backfill as the time allows.
//                                                                 Started every minute by the worker cron line (analyzer-cron.sh worker ->
//                                                                 scripts/logindex-cron.sh); no crontab line of its own.
//   php scripts/logindex.php backfill [--throttle=50] [--max-rows-per-second=5000]               every retained day, now, until done (progress lines; Ctrl-C is safe: the
//                                                                 next run goes on where this one stopped)
//   php scripts/logindex.php rebuild [--throttle=50] [--max-rows-per-second=5000]                delete the index and build it again from the logs (then the backfill)
//   php scripts/logindex.php status [--json]                      what the last run recorded
//   php scripts/logindex.php check                                SQLite's integrity check of the file (reads all of it: minutes on a big index)
//   php scripts/logindex.php off | on                             switch the index off (the Request log uses the JSONL pager) / on again
//
// Load on a shared host (2026.12.18). On CloudLinux the job counts against the same LVE limits (CPU, I/O, entry processes) as the shop's own
// PHP, so every command that writes the index yields in three ways:
//   --throttle=PCT               about PCT percent of one CPU: after each batch it rests as long as the batch took times (100-PCT)/PCT
//                                (GV_LOGINDEX_THROTTLE, default 50);
//   --max-rows-per-second=N      at most N rows (requests) written per second, 0 = no limit (GV_LOGINDEX_MAX_RPS, default 5000). The
//                                batches shrink to a fifth of a second of rows (1 000 lines at 5 000/s) and it sleeps after each one until
//                                its rows are due, so it never runs for long at a stretch; at 5 000/s a 30-day backfill of 7 million rows
//                                takes about 23 minutes. Whichever of the two is slower sets the pace;
//   lowest CPU priority          it lowers its own priority (nice 19) before it writes; the cron wrapper also runs it with ionice -c3.
// Exit 0 = done, 1 = an error (in the output and the status file).
if (!(PHP_SAPI === 'cli' || (strncmp(PHP_SAPI, 'cgi', 3) === 0 && !isset($_SERVER['REQUEST_METHOD']) && !isset($_SERVER['REMOTE_ADDR'])))) { exit; }
if (PHP_VERSION_ID < 80000) { fwrite(STDERR, 'Bot Guard requires PHP 8.0 or newer (found ' . PHP_VERSION . ").\n"); exit(1); }

define('GV_BOOT', 1);
define('GV_NO_AUTORUN', 1);
define('GP_BOOT', 1);
$root = dirname(__DIR__);
require_once $root . '/guard/guard.php';
foreach (array('config_io', 'auth', 'data', 'filters', 'ui', 'shell', 'monitor', 'logpage', 'logindex', 'logsearch', 'insights', 'ready', 'rules', 'overrides', 'labels', 'iplists', 'feeds', 'geo', 'dash', 'cases', 'confirm',
	'autopilot', 'captypes', 'allowance', 'appcheck', 'captchastuck') as $lib) { require_once $root . '/panel/' . $lib . '.php'; }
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
$env_rps = getenv('GV_LOGINDEX_MAX_RPS');
$max_rps = max(0, (int)$opt('max-rows-per-second', is_string($env_rps) && ctype_digit($env_rps) ? $env_rps : GP_LX_MAX_RPS));
// The commands that write the index run at the lowest CPU priority, also when started by hand over SSH (the cron wrapper does it already).
if (in_array($cmd, array('cron', 'backfill', 'rebuild'), true) && function_exists('proc_nice')) { @proc_nice(19); }
$limits = 'throttle ' . $throttle . '%, ' . ($max_rps > 0 ? 'at most ' . number_format($max_rps) . ' rows/s' : 'no rows/s limit');
$say = function ($m) { echo date('H:i:s') . '  ' . $m . "\n"; };
$line = function (array $s) {
	$bf = is_array($s['backfill'] ?? null) ? $s['backfill'] : array();
	return 'rows ' . number_format((int)($s['rows'] ?? 0)) . ', ' . number_format((int)($s['bytes'] ?? 0) / 1048576, 1) . ' MB, days ' . (int)($s['files'] ?? 0)
		. ' (from ' . (string)($s['oldest_day'] ?? '-') . '), +' . (int)($s['ingested'] ?? 0) . ' rows this run'
		. (($bf['state'] ?? 'none') !== 'none' ? ', backfill ' . $bf['state'] . ' ' . (int)($bf['days_done'] ?? 0) . '/' . (int)($bf['days_total'] ?? 0) . ' days'
			. (isset($bf['eta_s']) && $bf['eta_s'] !== null ? ', about ' . max(1, (int)round($bf['eta_s'] / 60)) . ' min left' : '') : '')
		. (($s['error'] ?? '') !== '' ? ', ERROR ' . $s['error'] : '');
};

// What the panel's pages show about groups and test rules, counted here when due (panel/ready.php: gp_derive) so that no page waits for it.
// A problem is a warning of this job, never a failure of the index.
$derive = function () {
	// Counting page visits keeps one day's groups in memory (about 180 MB for 1.9 million requests in 24 h). Running out of memory could
	// not be caught, so a host's lower limit is raised for this command line job; no web page counts.
	$m = trim((string)ini_get('memory_limit'));
	$mb = (int)$m * (stripos($m, 'g') !== false ? 1024 : (stripos($m, 'm') !== false ? 1 : (stripos($m, 'k') !== false ? 1 / 1024 : 1 / 1048576)));
	if ($mb > 0 && $mb < 512) { @ini_set('memory_limit', '512M'); }
	$d = gp_derive(gp_lx_state(true));
	if ($d['error'] !== '') { echo 'GV_JOB_WARN: groups and test rules not worked out: ' . $d['error'] . "\n"; }
	elseif ($d['ran']) { echo implode(' and ', $d['ran']) . ' worked out in ' . $d['seconds'] . " s\n"; }
	// 2026.12.36: Autopilot decides on those groups and supervises what it did (panel/autopilot.php).
	$a = gp_ap_run(gp_lx_state(true));
	if ($a['error'] !== '') { echo 'GV_JOB_WARN: Autopilot: ' . $a['error'] . "\n"; }
	elseif ($a['did']) { echo 'Autopilot (' . $a['mode'] . '): ' . implode(', ', $a['did']) . ' in ' . $a['seconds'] . " s\n"; }
	// 2026.12.42: the reading allowance: what people read, who only watches prices, and what the guard needs to know (panel/allowance.php).
	$r = gp_al_run(gp_lx_state(true));
	if ($r['error'] !== '') { echo 'GV_JOB_WARN: reading allowance: ' . $r['error'] . "\n"; }
	elseif ($r['did']) { echo 'Reading allowance (' . gp_al_mode() . '): ' . implode(', ', $r['did']) . ' in ' . $r['seconds'] . " s\n"; }
	// 2026.12.39: the numbers of the CAPTCHA types, and who solved one and carried on like a bot (panel/captypes.php).
	try { $c = gp_ct_run(gp_lx_state(true)); if ($c !== '') { echo 'CAPTCHA types: ' . $c . "\n"; } }
	catch (\Throwable $e) { echo 'GV_JOB_WARN: CAPTCHA types: ' . substr(get_class($e) . ': ' . $e->getMessage(), 0, 300) . "\n"; }
	// 2026.12.45: how the browser check does inside Android apps (panel/appcheck.php).
	try { $c = gp_ac_run(gp_lx_state(true)); if ($c !== '') { echo 'Check in apps: ' . $c . "\n"; } }
	catch (\Throwable $e) { echo 'GV_JOB_WARN: check in apps: ' . substr(get_class($e) . ': ' . $e->getMessage(), 0, 300) . "\n"; }
	// 2026.12.46: who tried the CAPTCHA and could not solve it (panel/captchastuck.php).
	try { $c = gp_cs_run(gp_lx_state(true)); if ($c !== '') { echo 'CAPTCHA not solved: ' . $c . "\n"; } }
	catch (\Throwable $e) { echo 'GV_JOB_WARN: CAPTCHA not solved: ' . substr(get_class($e) . ': ' . $e->getMessage(), 0, 300) . "\n"; }
};

switch ($cmd) {
	case 'cron':
		$s = gp_lx_run(array('budget' => max(5, (int)$opt('budget', 50)), 'throttle' => $throttle, 'max_rps' => $max_rps));
		if (($s['lock'] ?? '') === 'busy') { echo "Another index run is in progress; skipped.\n"; exit(0); }
		if ($s['mode'] === 'off') { echo "The Request log index is switched off.\n"; exit(0); }
		if ($s['mode'] === 'no_driver') { echo 'GV_JOB_WARN: ' . $s['error'] . " (the Request log keeps its JSONL pager)\n"; exit(0); }
		echo $line($s) . "\n";
		if (!empty($s['ok'])) { $derive(); }
		exit(!empty($s['ok']) ? 0 : 1);

	case 'backfill':
	case 'rebuild':
		$first = true;
		$say(($cmd === 'rebuild' ? 'Rebuilding' : 'Building') . ' the Request log index for every retained day (' . gp_lx_retention_days() . ' days), ' . $limits . ' ...');
		do {
			$s = gp_lx_run(array('budget' => 30, 'throttle' => $throttle, 'max_rps' => $max_rps, 'backfill' => true, 'rebuild' => $first && $cmd === 'rebuild', 'log' => $say));
			// Another run holds the writer lock (the per-minute job, or a second backfill): this one waits and tries again; a rebuild is
			// still to be done then (the other run did not do it).
			if (($s['lock'] ?? '') === 'busy') { $say('another run holds the lock; waiting'); sleep(5); continue; }
			$first = false;
			if (in_array($s['mode'], array('off', 'no_driver'), true)) { $say($s['mode'] === 'off' ? 'the index is switched off (php scripts/logindex.php on)' : $s['error']); exit(1); }
			$say($line($s));
			if (empty($s['ok'])) { exit(1); }
		} while (($s['backfill']['state'] ?? '') === 'running' || ($s['lock'] ?? '') === 'busy');
		$derive();
		$say('Done.');
		exit(0);

	case 'status':
		$s = gp_lx_status();
		if (in_array('--json', $args, true)) { echo json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"; exit(0); }
		if (!is_array($s)) { echo "No run recorded yet (" . gp_lx_status_path() . ").\n"; exit(0); }
		echo 'mode ' . $s['mode'] . ', ' . $s['driver'] . ' / SQLite ' . $s['sqlite'] . ' / PHP ' . $s['php'] . ', last run ' . date('Y-m-d H:i:s', (int)$s['last_run'])
			. ', caught up ' . ((int)$s['caught_up_at'] > 0 ? (time() - (int)$s['caught_up_at']) . ' s ago' : 'never') . "\n" . $line($s) . "\n"
			. 'limits of the last run: throttle ' . (int)($s['throttle'] ?? 0) . '%, ' . ((int)($s['max_rps'] ?? 0) > 0 ? 'at most ' . number_format((int)$s['max_rps']) . ' rows/s' : 'no rows/s limit')
			. ', batches of ' . number_format((int)($s['batch'] ?? 0)) . ' lines, rested ' . (float)($s['rested_s'] ?? 0) . ' s, paced ' . (float)($s['paced_s'] ?? 0) . " s\n" . gp_lx_db_path() . "\n";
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
fwrite(STDERR, "Usage: php scripts/logindex.php {cron|backfill|rebuild|status [--json]|check|off|on} [--throttle=PCT] [--max-rows-per-second=N] [--budget=SECONDS]\n");
exit(2);
