<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

require_once __DIR__ . '/data.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/iplists.php';
require_once __DIR__ . '/perms.php';
require_once __DIR__ . '/shell.php';       // gp_protection_state(): gp_protection_mode() gives the same answer

// Job health and the dashboard's critical alerts.
//
// Everything that decides an alert is read LIVE (a small file read or stat, one cheap Redis
// command): the snapshot can be the very thing that died, so it never vouches for itself.
// Heavy numbers (KPIs, top lists) still come from the snapshot.
//
// A job's state comes from analyzer/.jobstatus-<mode>.json, written by the cron wrapper
// (scripts/lib-jobstatus.sh) on every run: last start / end / success / failure, exit code,
// duration, skip count, the last error lines, warnings, a result. Until the new wrapper has
// run, the old .lastrun-<name> marker gives a last-success time.
//
// States: never (no record, and its first scheduled run is past due) | pending (no record yet, the first run is not due yet:
//         neutral) | ok | warning (ran, but said it did nothing useful) | late (no success for more than twice the expected
//         interval) | failing (the last run failed) | skipped (every firing found the lock busy).
// A warning that only says the classifier is waiting for labels is NOT a warning: it moves to the job's notes (gp_job_warning_is_info).
// A job with no crontab entry in the documented set (report), or an optional job the crontab check cannot find, is shown "not scheduled"
// (neutral); neutral jobs are counted in neither the healthy nor the unhealthy number (gp_job_class).

define('GP_JOB_LATE_FACTOR', 2);
// How long one run of a job may hold its lock before it counts as stuck (seconds). A long run is normal: the panel job runner drains up to
// 4 queued jobs per firing, a training or nightly run takes minutes (the wrapper lets other runs wait 900 s for one), and the next
// firings are skipped meanwhile. 4 jobs of 15 minutes is one hour; a run older than that is not doing ordinary work.
define('GP_JOB_RUN_MAX', 3600);
define('GP_QUEUE_STUCK_S', 300);

// The jobs: name => array(label key, marker for the old heartbeat, required, interval setting key).
function gp_job_defs() {
	return array(
		'verify'    => array('label' => 'job_n_verify', 'marker' => 'run_verify', 'required' => true),
		'worker'    => array('label' => 'job_n_worker', 'marker' => 'worker', 'required' => true),
		'snapshot'  => array('label' => 'job_n_snapshot', 'marker' => 'snapshot', 'required' => true),
		'nightly'   => array('label' => 'job_n_nightly', 'marker' => 'run_nightly', 'required' => true),
		'logrotate' => array('label' => 'job_n_logrotate', 'marker' => '', 'required' => true),
		'train'     => array('label' => 'job_n_train', 'marker' => '', 'required' => false),
		'train-clf' => array('label' => 'job_n_train_clf', 'marker' => '', 'required' => false),
		'geo'       => array('label' => 'job_n_geo', 'marker' => '', 'required' => false),
		'feeds'     => array('label' => 'job_n_feeds', 'marker' => '', 'required' => false),
		'report'    => array('label' => 'job_n_report', 'marker' => '', 'required' => false),
	);
}

// Expected interval in seconds per job (Settings -> Analyzer, minutes; defaults = the documented crontab).
function gp_job_intervals(?array $cfg = null) {
	$cfg = $cfg === null ? gp_effective_config() : $cfg;
	$def = gp_analyzer_defaults();
	$out = array();
	foreach (array_keys(gp_job_defs()) as $job) {
		$k = 'interval_' . str_replace('-', '_', $job);
		$v = isset($cfg['analyzer'][$k]) ? $cfg['analyzer'][$k] : $def[$k];
		$out[$job] = max(60, (int)$v * 60);
	}
	return $out;
}

function gp_status_dir() {
	$env = getenv('GV_JOBSTATUS_DIR');
	return (is_string($env) && $env !== '') ? rtrim($env, '/') : gp_analyzer_dir();
}

// One job's status file: array, null (no file) or false (unreadable / not valid).
function gp_job_status_read($job, $dir = null) {
	$dir = $dir === null ? gp_status_dir() : $dir;
	$p = $dir . '/.jobstatus-' . $job . '.json';
	if (!is_file($p)) { return null; }
	$raw = @file_get_contents($p);
	$d = is_string($raw) ? json_decode($raw, true) : null;
	return (is_array($d) && isset($d['mode'])) ? $d : false;
}

// The old heartbeat marker (.lastrun-<name>): a unix time, 0 when absent.
function gp_job_marker($marker, $dir = null) {
	if ($marker === '') { return 0; }
	$dir = $dir === null ? gp_status_dir() : $dir;
	$raw = @file_get_contents($dir . '/.lastrun-' . $marker);
	return (is_string($raw) && is_numeric(trim($raw))) ? (int)$raw : 0;
}

// Warning texts that are really informational: the classifier has no labelled sessions yet. An install that has not enforced
// the challenge has no device ids and no honeypot hits, so there is nothing to train on; that is a state, not a failed run.
// Status files written by an older analyzer carry these as warnings, so the panel sorts them out too. A failed training
// ("failed: ...") or a missing library is NOT matched.
function gp_job_warning_is_info($text) {
	return (bool)preg_match('/^classifier (waiting for labels|training produced no candidate: skipped)/i', trim((string)$text));
}

// ok | bad | neutral. Neutral = neither a sign of trouble nor of health: the first scheduled run is not due yet (pending), or an
// optional job that has not run. A required job that never ran after its first run was due is bad (the crontab is the fix). Pure.
function gp_job_class(array $h) {
	$state = (string)($h['state'] ?? '');
	if ($state === 'ok') { return 'ok'; }
	if ($state === 'running') { return 'ok'; }
	if (in_array($state, array('failing', 'late', 'stuck', 'warning'), true)) { return 'bad'; }
	if (in_array($state, array('never', 'skipped'), true) && !empty($h['required'])) { return 'bad'; }
	return 'neutral';
}

// The first time the panel saw each job (a unix time), so "never ran" can wait for the first scheduled run. {job: time}.
function gp_jobs_first_path() { return gv_panel_data_path('jobs-first.json'); }
function gp_jobs_first($jobs = null, $now = null) {
	$raw = @file_get_contents(gp_jobs_first_path());
	$d = is_string($raw) ? json_decode($raw, true) : null;
	$out = array();
	if (is_array($d)) { foreach ($d as $k => $v) { if (is_string($k) && is_numeric($v)) { $out[$k] = (int)$v; } } }
	if ($jobs === null) { return $out; }
	$now = $now === null ? time() : (int)$now;
	$new = false;
	foreach ($jobs as $j) { if (!isset($out[$j])) { $out[$j] = $now; $new = true; } }
	if ($new) {                                   // best effort: a read-only data directory just means "now" every time
		$p = gp_jobs_first_path();
		$tmp = $p . '.tmp' . getmypid();
		if (@file_put_contents($tmp, json_encode($out), LOCK_EX) !== false) { @chmod($tmp, 0640); if (!@rename($tmp, $p)) { @unlink($tmp); } }
	}
	return $out;
}

// The health of one job. Pure given the status record, the marker time and "now".
// $st: the decoded status file, null (none) or false (corrupt).
function gp_job_health_one($job, array $def, $st, $marker_ts, $interval, $now, $seen = 0, $first_seen = 0) {
	$h = array('job' => $job, 'label' => $def['label'], 'required' => $def['required'], 'interval' => (int)$interval,
		'state' => 'never', 'source' => 'none', 'status' => '', 'last_start' => 0, 'last_end' => 0, 'last_success' => 0, 'last_failure' => 0,
		'last_exit' => 0, 'duration' => 0, 'skipped' => 0, 'runs' => 0, 'failures' => 0, 'last_error' => '', 'first_line' => '',
		'warnings' => array(), 'result' => null, 'next_expected' => 0, 'overdue' => 0, 'skew' => false, 'seen' => false, 'corrupt' => ($st === false),
		'lock_holder' => '', 'lock_skipped' => false, 'running_since' => 0, 'in_run' => false, 'notes' => array(), 'info_only' => false, 'first_due' => 0);
	if (is_array($st)) {
		$h['source'] = 'status';
		$h['status'] = (string)($st['status'] ?? '');
		foreach (array('last_start', 'last_end', 'last_success', 'last_failure', 'last_exit', 'duration', 'skipped', 'runs', 'failures') as $k) {
			$h[$k] = isset($st[$k]) && is_numeric($st[$k]) ? (int)$st[$k] : 0;
		}
		$h['last_error'] = (string)($st['last_error'] ?? '');
		// The last firing found the write lock busy (analyzer-cron.sh js_skipped): who held it, when known (a mode name, nothing else).
		$h['lock_skipped'] = ($h['status'] === 'skipped');
		$h['lock_holder'] = (isset($st['lock_holder']) && is_string($st['lock_holder']) && preg_match('/^[a-z][a-z0-9-]{0,20}$/', $st['lock_holder'])) ? $st['lock_holder'] : '';
		$h['first_line'] = strtok($h['last_error'], "\n") ?: '';
		if ($h['lock_skipped'] && isset($st['running_since']) && is_numeric($st['running_since'])) { $h['running_since'] = max(0, min($now, (int)$st['running_since'])); }
		$h['notes'] = (isset($st['notes']) && is_array($st['notes'])) ? array_slice(array_values(array_filter($st['notes'], 'is_string')), 0, 5) : array();     // informational, never an alert
		$h['warnings'] = (isset($st['warnings']) && is_array($st['warnings'])) ? array_values(array_filter($st['warnings'], 'is_string')) : array();
		// A warning that only says "the classifier is waiting for labels" (an older analyzer wrote it as one) is a note.
		$info = array_values(array_filter($h['warnings'], 'gp_job_warning_is_info'));
		if ($info) {
			$h['warnings'] = array_values(array_diff($h['warnings'], $info));
			$h['notes'] = array_slice(array_values(array_unique(array_merge($h['notes'], $info))), 0, 5);
			$h['info_only'] = !$h['warnings'];
		}
		if (isset($st['result_json']) && is_string($st['result_json']) && $st['result_json'] !== '') {
			$r = json_decode($st['result_json'], true);
			if (is_array($r)) { $h['result'] = $r; }
		}
	} elseif ($marker_ts > 0) {
		$h['source'] = 'marker';
		$h['last_success'] = $marker_ts;
		$h['last_end'] = $marker_ts;
		$h['status'] = 'ok';
	}
	// The first scheduled run is not due before the panel first saw the job plus one interval (an upper bound for a daily or weekly
	// cron line): until then "no record" is expected and neutral, not a missing crontab entry.
	$h['first_due'] = ($first_seen > 0) ? (int)$first_seen + (int)$interval : 0;
	if ($h['source'] === 'none') {
		if ($h['first_due'] > $now) { $h['state'] = 'pending'; }
		return $h;
	}
	// A clock that is ahead (the host moved back, or two machines disagree): never negative ages, flagged.
	foreach (array('last_end', 'last_success', 'last_start', 'last_failure') as $k) {
		if ($h[$k] > $now + 300) { $h['skew'] = true; $h[$k] = $now; }
	}
	$ref = $h['last_success'];
	// A live run (the last firing, a short while ago, found it): no next time is given while it lasts, "last success + interval" is often
	// in the past then (2026.12.32). The pages say "after this run".
	$h['in_run'] = $h['running_since'] > 0 && $now - $h['last_end'] <= GP_JOB_LATE_FACTOR * $interval;
	$h['next_expected'] = $ref > 0 && !$h['in_run'] ? $ref + $interval : 0;
	$age = $ref > 0 ? max(0, $now - $ref) : null;
	// Failing = the last real run failed: a failure newer than the last success. (A later firing that was
	// only skipped by the lock does not clear it.)
	if ($h['source'] === 'status' && $h['last_failure'] > 0 && $h['last_failure'] >= $h['last_success']) {
		$h['state'] = 'failing';
	} elseif ($h['in_run']) {
		// The last firing, a short while ago, found a live run of this same job holding its lock: it is working, not late. (When cron
		// stops firing this status goes stale and when the run dies the next firing runs or records no holder: both fall through below.)
		$h['state'] = $now - $h['running_since'] > GP_JOB_RUN_MAX ? 'stuck' : 'running';
	} elseif ($age === null && $h['status'] === 'skipped' && $h['skipped'] > 0 && $h['runs'] === 0) {
		$h['state'] = 'skipped';               // the job DID start from cron, but every firing found the lock busy: not "never ran, check the crontab"
	} elseif ($age === null) {
		$h['state'] = ($h['first_due'] > $now) ? 'pending' : 'never';        // only failures so far, never a success
	} elseif ($age > GP_JOB_LATE_FACTOR * $interval) {
		$h['state'] = 'late';
		$h['overdue'] = $age - GP_JOB_LATE_FACTOR * $interval;
	} elseif ($h['status'] === 'warning' && !($h['info_only'] && !$h['warnings'])) {
		$h['state'] = 'warning';
	} else {
		$h['state'] = 'ok';
	}
	$h['seen'] = ($h['state'] === 'failing' && $h['last_failure'] > 0 && $h['last_failure'] <= (int)$seen);
	return $h;
}

// Every job's health. $now / $dir / $intervals are injectable for tests.
function gp_job_health($now = null, $dir = null, ?array $intervals = null, ?array $seen = null) {
	$now = $now === null ? time() : (int)$now;
	$intervals = $intervals === null ? gp_job_intervals() : $intervals;
	$seen = $seen === null ? gp_jobs_seen() : $seen;
	$out = array();
	$first = ($dir === null) ? gp_jobs_first(array_keys(gp_job_defs()), $now) : array();      // tests pass a directory and get no file written
	foreach (gp_job_defs() as $job => $def) {
		$out[$job] = gp_job_health_one($job, $def, gp_job_status_read($job, $dir), gp_job_marker($def['marker'], $dir),
			$intervals[$job], $now, isset($seen[$job]) ? (int)$seen[$job] : 0, isset($first[$job]) ? (int)$first[$job] : 0);
	}
	return $out;
}

// ---------------------------------------------------------------- "seen" errors

function gp_jobs_seen_path() {
	$env = getenv('GP_JOBS_SEEN');
	return (is_string($env) && $env !== '') ? $env : gv_panel_data_path('jobs-seen.json');
}

function gp_jobs_seen() {
	$raw = @file_get_contents(gp_jobs_seen_path());
	$d = is_string($raw) ? json_decode($raw, true) : null;
	$out = array();
	if (is_array($d)) { foreach ($d as $k => $v) { if (is_string($k) && is_numeric($v)) { $out[$k] = (int)$v; } } }
	return $out;
}

// Mark the current failure of a job as seen: the alert goes quiet until a NEWER failure.
// Audit-logged. Returns array(ok, key).
function gp_jobs_mark_seen($job, $actor, $ip) {
	$defs = gp_job_defs();
	if (!isset($defs[$job])) { return array(false, 'job_unknown'); }
	$h = gp_job_health_one($job, $defs[$job], gp_job_status_read($job), 0, 60, time());
	if ($h['last_failure'] <= 0) { return array(false, 'job_no_failure'); }
	$seen = gp_jobs_seen();
	$old = isset($seen[$job]) ? $seen[$job] : 0;
	$seen[$job] = $h['last_failure'];
	$p = gp_jobs_seen_path();
	$tmp = $p . '.tmp' . getmypid();
	if (@file_put_contents($tmp, json_encode($seen), LOCK_EX) === false || !@rename($tmp, $p)) { @unlink($tmp); return array(false, 'write_failed'); }
	@chmod($p, 0640);
	gp_audit_append(array('event' => 'job_error_seen', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => $job, 'old' => $old, 'new' => $h['last_failure']));
	return array(true, 'job_seen_done');
}

// ---------------------------------------------------------------- the queue

// Length and age of the oldest queued panel job. The worker pops from the tail (RPOP), so the oldest is the last element.
// $jobs (gp_job_health, when the caller has it): jobs that wait behind a run of the job runner that is really working are not stuck.
function gp_queue_health($now = null, ?array $jobs = null) {
	$now = $now === null ? time() : (int)$now;
	$out = array('redis' => false, 'length' => 0, 'oldest_age' => null, 'stuck' => false);
	$conn = gp_redis();
	if (!$conn) { return $out; }
	$out['redis'] = true;
	$len = gv_redis_cmd($conn, array('LLEN', gp_key('jobs')));
	$out['length'] = is_numeric($len) ? (int)$len : 0;
	if ($out['length'] > 0) {
		$raw = gv_redis_cmd($conn, array('LINDEX', gp_key('jobs'), '-1'));
		$env = is_string($raw) ? json_decode($raw, true) : null;
		if (is_array($env) && isset($env['requested_at']) && is_numeric($env['requested_at'])) {
			$out['oldest_age'] = max(0, $now - (int)$env['requested_at']);
			$out['stuck'] = $out['oldest_age'] > GP_QUEUE_STUCK_S && ($jobs['worker']['state'] ?? '') !== 'running';
		}
	}
	return $out;
}

// ---------------------------------------------------------------- crontab check

function gp_cron_check_file() { return gp_status_dir() . '/.cron-check.json'; }
function gp_cron_check_live_file() { return gp_status_dir() . '/.cron-check-live.json'; }
define('GP_CRON_CACHE_TTL', 300);        // the live result is reused for 5 minutes
define('GP_CRON_REFRESH_GAP', 30);       // "Check again" at most once per 30 seconds

// The crontab check, first source that works: (1) the live check (scripts/cron-check.sh run through proc_open with an
// argv array: no shell, no operator input, fixed binary, 3 s timeout), whose result is CACHED in
// analyzer/.cron-check-live.json for 5 minutes so the dashboard and the Jobs page do not spawn a process per view;
// (2) the copy the cron wrapper leaves in analyzer/.cron-check.json; (3) nothing. $force skips a fresh cache (the
// "Check again" button). Returns array(mode live|cache|file|none, report|null, age|null).
function gp_cron_check($now = null, $allow_exec = true, $force = false) {
	$now = $now === null ? time() : (int)$now;
	if ($allow_exec && !defined('GP_NO_EXEC')) {
		$cf = gp_cron_check_live_file();
		clearstatcache(true, $cf);
		if (!$force && is_file($cf)) {
			$age = max(0, $now - (int)@filemtime($cf));
			$d = json_decode((string)@file_get_contents($cf), true);
			if ($age < GP_CRON_CACHE_TTL && is_array($d) && isset($d['jobs'])) { return array('mode' => 'cache', 'report' => $d, 'age' => $age); }
			// ui-audit PF-1 (2026.11.54): a live check that gave no report (the crontab cannot be read, no bash, a timeout) is remembered
			// for the same 5 minutes, so a host that forbids `crontab -l` does not start bash and Python on every dashboard view.
			$no_live = $age < GP_CRON_CACHE_TTL && is_array($d) && !empty($d['none']);
		}
		$r = !empty($no_live) ? null : gp_cron_check_exec();
		if ($r !== null || empty($no_live)) {
			$tmp = $cf . '.tmp' . getmypid();
			$body = $r !== null ? $r : array('none' => 1, 'time' => $now);
			if (@file_put_contents($tmp, json_encode($body), LOCK_EX) !== false) { @chmod($tmp, 0640); if (!@rename($tmp, $cf)) { @unlink($tmp); } }
			if ($r !== null) { return array('mode' => 'live', 'report' => $r, 'age' => 0); }
		}
	}
	$f = gp_cron_check_file();
	if (is_file($f)) {
		$d = json_decode((string)@file_get_contents($f), true);
		if (is_array($d) && isset($d['jobs'])) { return array('mode' => 'file', 'report' => $d, 'age' => max(0, $now - (int)@filemtime($f))); }
	}
	return array('mode' => 'none', 'report' => null, 'age' => null);
}

// "Check again": refresh the live cache now. Rate-limited to once per 30 s (by the cache file's own time, so it holds for
// every operator), audit-logged. Returns array(ok, lang key).
function gp_cron_check_refresh($actor, $ip, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$cf = gp_cron_check_live_file();
	$lock = gp_status_dir() . '/.cron-check-refresh';
	clearstatcache(true, $lock);
	$last = max((int)@filemtime($lock), 0);
	if ($now - $last < GP_CRON_REFRESH_GAP) { return array(false, 'cron_refresh_wait'); }
	@touch($lock, $now);
	$c = gp_cron_check($now, true, true);
	gp_audit_append(array('event' => 'cron_check_refresh', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => 'cron-check', 'old' => null, 'new' => $c['mode']));
	return array(true, $c['mode'] === 'live' ? 'cron_refresh_done' : 'cron_refresh_nolive');
}

// Run scripts/cron-check.sh. Never blocks the page: stderr goes to /dev/null (an unread pipe could fill and stall the
// child), reading stops at 3 s, and a child that is still alive is terminated and, if it does not exit within 1 s,
// killed with SIGKILL before proc_close (which would otherwise wait for it for ever). $script / $bash are test seams.
function gp_cron_check_exec($script = null, $bash = null, $timeout = 3.0) {
	if (!function_exists('proc_open')) { return null; }
	$disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
	if (in_array('proc_open', $disabled, true)) { return null; }
	if ($bash === null) { $bash = is_executable('/bin/bash') ? '/bin/bash' : (is_executable('/usr/bin/bash') ? '/usr/bin/bash' : ''); }
	if ($script === null) {
		$script = dirname(__DIR__) . '/scripts/cron-check.sh';
		// Test seam: only the self-test (which defines GP_SELFTEST) can point this at another script.
		if (defined('GP_SELFTEST') && isset($GLOBALS['gp_test_cron_script'])) { $script = (string)$GLOBALS['gp_test_cron_script']; }
	}
	if ($bash === '' || !is_file($script)) { return null; }
	$proc = @proc_open(array($bash, $script, '--json'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) { return null; }
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	$out = '';
	$deadline = microtime(true) + $timeout;
	$done = false;
	while (microtime(true) < $deadline) {
		$r = array($pipes[1]); $w = null; $e = null;
		if (@stream_select($r, $w, $e, 0, 100000) > 0) {
			$chunk = fread($pipes[1], 65536);
			if ($chunk === '' || $chunk === false) { if (feof($pipes[1])) { $done = true; break; } } else { $out .= $chunk; }
		}
		if (strlen($out) > 262144) { break; }
	}
	fclose($pipes[1]);
	$st = proc_get_status($proc);
	if ($st['running']) {
		proc_terminate($proc);
		$kill_at = microtime(true) + 1.0;
		while (microtime(true) < $kill_at) { $st = proc_get_status($proc); if (!$st['running']) { break; } usleep(50000); }
		if ($st['running']) { proc_terminate($proc, 9); }
	}
	proc_close($proc);
	if (!$done && $out === '') { return null; }
	$d = json_decode($out, true);
	return (is_array($d) && isset($d['jobs']) && empty($d['unreadable'])) ? $d : null;
}

// ---------------------------------------------------------------- the alerts

// Whether the Redis eviction policy is noeviction: true / false / null (unknown: CONFIG not allowed).
function gp_redis_noeviction() {
	$conn = gp_redis();
	if (!$conn) { return null; }
	$r = gv_redis_cmd($conn, array('CONFIG', 'GET', 'maxmemory-policy'));
	if (is_array($r) && count($r) >= 2 && is_string($r[1])) { return $r[1] === 'noeviction'; }
	return null;
}

// Redis memory in use as a whole percent of maxmemory (rounded down); null when maxmemory is 0 (no limit) or unknown (INFO not allowed).
function gp_redis_memory_pct() {
	$conn = gp_redis();
	if (!$conn) { return null; }
	$r = gv_redis_cmd($conn, array('INFO', 'memory'));
	if (!is_string($r) || !preg_match('/^used_memory:(\d+)/m', $r, $u) || !preg_match('/^maxmemory:(\d+)/m', $r, $m) || (int)$m[1] <= 0) { return null; }
	return (int)floor((int)$u[1] * 100 / (int)$m[1]);
}

// Rows of the last $window seconds that were written in degraded mode (rd=1): array(rows, degraded).
function gp_degraded_recent($window = 900, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$f = gp_log_file(null);
	$rows = 0; $deg = 0;
	if (is_file($f)) {
		foreach (gp_tail_lines($f, 4000, 1048576) as $line) {
			$r = json_decode($line, true);
			if (!is_array($r) || !isset($r['ts']) || isset($r['o']) || (float)$r['ts'] < $now - $window) { continue; }
			$rows++;
			if (!empty($r['rd'])) { $deg++; }
		}
	}
	return array($rows, $deg);
}

// New guard errors: guard-errors.log lines from the last $window seconds, as array(code => count).
function gp_recent_guard_errors($window = 3600, $now = null) {
	$now = $now === null ? time() : (int)$now;
	$f = rtrim(gp_log_dir(), '/\\') . '/guard-errors.log';
	$out = array();
	if (!is_file($f)) { return $out; }
	foreach (gp_tail_lines($f, 200, 65536) as $line) {
		if (!preg_match('/^(\S+)\s+([a-z0-9_]+)\s/', $line, $m)) { continue; }
		$t = strtotime($m[1]);
		if ($t === false || $t < $now - $window) { continue; }
		$out[$m[2]] = isset($out[$m[2]]) ? $out[$m[2]] + 1 : 1;
	}
	return $out;
}

// Whether guard/rules.cache.php is older than guard/rules.json while a rule is enabled (the guard then reads the JSON on every request).
function gp_rules_cache_stale() {
	$json = gv_rules_path();
	$jm = @filemtime($json);
	if ($jm === false) { return false; }
	$cm = @filemtime(gv_rules_cache_path($json));
	return ($cm === false || $cm < $jm);
}

// What the WEB server's PHP is, read in the panel request itself (`php -i` over SSH shows the command-line PHP, which can differ).
function gp_php_env() {
	$ini = function ($k) { $v = ini_get($k); return $v === false ? null : (string)$v; };
	return array('version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'opcache_loaded' => extension_loaded('Zend OPcache'), 'opcache_enable' => $ini('opcache.enable'),
		'validate_timestamps' => $ini('opcache.validate_timestamps'), 'revalidate_freq' => $ini('opcache.revalidate_freq'),
		'gd' => extension_loaded('gd'), 'zip' => class_exists('ZipArchive'), 'zlib' => extension_loaded('zlib'), 'opcache_reset' => function_exists('opcache_reset'));
}

// OPcache that never looks at the files again keeps serving OLD rules, lists and config after an update or a save until PHP restarts.
// Pure: array of alert codes for a gp_php_env() result.
function gp_php_env_warnings(array $e) {
	$out = array();
	if (!empty($e['opcache_loaded']) && (string)($e['opcache_enable'] ?? '') !== '' && (string)$e['opcache_enable'] !== '0' && strtolower((string)$e['opcache_enable']) !== 'off'
		&& isset($e['validate_timestamps']) && ((string)$e['validate_timestamps'] === '0' || strtolower((string)$e['validate_timestamps']) === 'off' || (string)$e['validate_timestamps'] === '')) {
		$out[] = 'opcache_no_validate';
	}
	return $out;
}

// ---------------------------------------------------------------- runtime data exposure probe

// Is the panel's own runtime data downloadable? The panel asks ITS OWN web server, from the server, for <panel URL>/users.json and
// <panel URL>/audit.jsonl (where they lived before they moved to data/panel, and where an old copy stays until the next update).
// 403 / 404 / 410 is right. A 200 that serves the file's content (the store has "password_hash", an audit line has "event") is the
// critical answer: the web server hands out the accounts. Any other answer (a soft-404 page, a redirect, a timeout, a CLI run) is
// "unknown", not an alarm. The request goes to 127.0.0.1 (never to a host named by the visitor: the Host header only picks the virtual
// host), takes at most 2 s and is repeated at most every 10 minutes (cached in the data directory). Returns
// array('state' => 'ok'|'exposed'|'unknown', 'detail' => text).
function gp_data_exposure_probe($now = null) {
	$now = $now === null ? time() : (int)$now;
	$cache = gv_panel_data_dir() . '/.exposure-probe.json';
	$raw = @file_get_contents($cache);
	$c = is_string($raw) ? json_decode($raw, true) : null;
	if (is_array($c) && isset($c['at'], $c['state']) && ($now - (int)$c['at']) < 600 && empty($GLOBALS['gp_test_probe'])) {
		return array('state' => (string)$c['state'], 'detail' => (string)($c['detail'] ?? ''));
	}
	// Claim the next ten minutes BEFORE asking, with the last known answer: a second dashboard load that arrives while this one waits for the
	// server uses the cache instead of starting a second probe.
	if (is_dir(dirname($cache)) && is_writable(dirname($cache))) { @file_put_contents($cache, json_encode(array('at' => $now, 'state' => is_array($c) && isset($c['state']) ? $c['state'] : 'unknown', 'detail' => is_array($c) ? (string)($c['detail'] ?? '') : '')), LOCK_EX); }
	$out = gp_data_exposure_probe_run();
	if (is_dir(dirname($cache)) && is_writable(dirname($cache))) { @file_put_contents($cache, json_encode(array('at' => $now, 'state' => $out['state'], 'detail' => $out['detail'])), LOCK_EX); }
	return $out;
}

function gp_data_exposure_probe_run() {
	$unknown = array('state' => 'unknown', 'detail' => '');
	$fetch = isset($GLOBALS['gp_test_probe']) && is_callable($GLOBALS['gp_test_probe']) ? $GLOBALS['gp_test_probe'] : 'gp_data_probe_fetch';
	if (PHP_SAPI === 'cli' && $fetch === 'gp_data_probe_fetch') { return $unknown; }
	$host = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
	$self = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
	$prefix = rtrim(str_replace('\\', '/', dirname($self)), '/');
	if ($fetch === 'gp_data_probe_fetch' && (!preg_match('/^[A-Za-z0-9.-]{1,253}(:[0-9]{1,5})?$/', $host) || !preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $prefix))) { return $unknown; }
	$https = gp_is_https();
	$exposed = array();
	$denied = true;
	$exposed_started = microtime(true);
	foreach (array('users.json' => '"password_hash"', 'audit.jsonl' => '"event"') as $name => $needle) {
		if ($exposed_started + 3.0 < microtime(true)) { break; }        // never more than about three seconds in all
		$r = call_user_func($fetch, $host, $prefix . '/' . $name, $https);
		if (!is_array($r)) { $denied = false; continue; }                 // no answer: cannot tell
		$code = (int)$r['code'];
		if ($code === 200 && strpos((string)$r['body'], $needle) !== false) { $exposed[] = $prefix . '/' . $name; }
		elseif (!in_array($code, array(401, 403, 404, 410), true)) { $denied = false; }   // a redirect (http -> https), a 5xx or a soft-404 page proves nothing
	}
	if ($exposed) { return array('state' => 'exposed', 'detail' => implode(' ', $exposed)); }
	// "ok" only when every file was refused outright. Anything else is "unknown": neutral, nothing is shown and no alert is raised.
	return array('state' => $denied ? 'ok' : 'unknown', 'detail' => '');
}

// One GET to the local web server for $path with the visitor's Host header. Returns array('code' => int, 'body' => first 4 KiB) or null.
function gp_data_probe_fetch($host, $path, $https) {
	$port = 0;
	if (preg_match('/:([0-9]{1,5})$/', $host, $m)) { $port = (int)$m[1]; }
	if ($port === 0) { $port = $https ? 443 : 80; }
	$ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => preg_replace('/:[0-9]+$/', '', $host))));
	$fp = @stream_socket_client(($https ? 'ssl://' : 'tcp://') . '127.0.0.1:' . $port, $en, $es, 1.0, STREAM_CLIENT_CONNECT, $ctx);
	if (!$fp) { return null; }
	stream_set_timeout($fp, 1);
	$deadline = microtime(true) + 1.5;
	fwrite($fp, 'GET ' . $path . " HTTP/1.1\r\nHost: " . $host . "\r\nUser-Agent: bot-guard-panel-selfcheck\r\nConnection: close\r\n\r\n");
	$resp = '';
	while (!feof($fp) && strlen($resp) < 8192 && microtime(true) < $deadline) {
		$chunk = fread($fp, 4096);
		if ($chunk === false || $chunk === '') { break; }
		$resp .= $chunk;
	}
	fclose($fp);
	if (!preg_match('#^HTTP/\d\.\d (\d{3})#', $resp, $m)) { return null; }
	$pos = strpos($resp, "\r\n\r\n");
	return array('code' => (int)$m[1], 'body' => $pos === false ? '' : substr($resp, $pos + 4, 4096));
}

// Gather every input the alerts need. Live reads only; each is small.
function gp_health_inputs($now = null) {
	$now = $now === null ? time() : (int)$now;
	$cfg = gp_cfg();
	$rs = gp_rules_state();
	$snap = gp_snapshot();
	$def = gp_degraded_recent(900, $now);
	return array(
		'now' => $now, 'exposed' => gp_exposure_warning(), 'data_exposure' => gp_data_exposure_probe($now), 'redis_up' => gp_redis_up(), 'degraded' => $def,
		'guard_errors' => gp_recent_guard_errors(3600, $now), 'jobs' => ($jobs = gp_job_health($now)), 'queue' => gp_queue_health($now, $jobs),
		'storage' => gp_log_storage($now), 'snapshot' => $snap, 'geo_warn' => gp_geo_dashboard_warnings(), 'geo_rules' => gp_geo_rules_need($rs['rules']),
		'rules_state' => $rs['state'], 'rules_enabled' => count(array_filter($rs['rules'], function ($r) { return !empty($r['enabled']); })), 'rules_cache_stale' => gp_rules_cache_stale(),
		'overlay_ignored' => gp_overlay_ignored(),
		'secret_default' => (!isset($cfg['secret']) || $cfg['secret'] === 'CHANGE_ME'), 'salt_default' => (!isset($cfg['holdout_salt']) || $cfg['holdout_salt'] === 'CHANGE_ME_TOO'),
		// Memory first: a server that refuses CONFIG (NOPERM) ends the connection.
		'redis_memory_pct' => gp_redis_memory_pct(), 'noeviction' => gp_redis_noeviction(), 'config_risks' => gv_config_risks($cfg, $rs['rules']), 'cron' => gp_cron_check($now), 'tz_offset' => (int)date('Z', $now),
		'geo_used' => ($geo_st = gp_geo_status($now)) && ($geo_st['country'] !== null || $geo_st['asn'] !== null),
		'iplist_warn' => gp_iplists_health($now),
		'update_warn' => function_exists('gp_upd_health') ? gp_upd_health($now) : array(),
		'perms' => gp_perm_scan(false, $now),
		'php_env' => gp_php_env(),
		'login_global' => gp_login_global_state(),
		'feeds' => function_exists('gp_feeds_health') ? gp_feeds_health() : array('failing' => array(), 'held' => array(), 'scheduled' => 0),
		'bot_ranges' => function_exists('gp_bot_ranges_health') ? gp_bot_ranges_health($cfg) : array(),
		'captcha_gd_needed' => gp_captcha_needed($cfg, $rs['rules']),
		'captcha_gd' => gv_cap_drawable($cfg),
		// Strong mode: groups (one User-Agent on one network) that solved more than captcha.group_solves CAPTCHAs in an hour.
		// Outside CAPTCHA services that failed, and rules that name a type that is not in use (2026.12.39, panel/captypes.php).
		'captcha_trouble' => function_exists('gp_ct_trouble') ? gp_ct_trouble() : array(),
		'captcha_unusable' => function_exists('gp_ct_unusable') ? gp_ct_unusable($rs['rules']) : array(),
		'captcha_scale' => $cfg['captcha']['mode'] === 'strong' ? gp_captcha_scale() : array(),
		// signals.clf on while the live classifier is not eligible (2026.11.44: every classifier trained before it): the nightly job
		// writes no clf verdicts, so the signal adds nothing; promote an eligible candidate or switch it off.
		'clf_ineligible_on' => !empty($cfg['signals']['clf']) && function_exists('gp_clf_live_eligible') && !gp_clf_live_eligible()[0],
	);
}

// The groups over captcha.group_solves in the last hour (the guard keeps one record each for an hour), most solves first, at
// most 20. Empty without Redis. Each: ua, net, n, limit, t.
function gp_captcha_scale() {
	$conn = gp_redis();
	if (!$conn) { return array(); }
	$out = array();
	$cursor = '0';
	for ($i = 0; $i < 200 && count($out) < 200; $i++) {
		$r = gv_redis_cmd($conn, array('SCAN', $cursor, 'MATCH', gv_key('capscale:') . '*', 'COUNT', '500'));
		if (!is_array($r) || count($r) !== 2) { gp_redis(true); break; }
		foreach ((array)$r[1] as $key) {
			$d = json_decode((string)gv_redis_cmd($conn, array('GET', (string)$key)), true);
			if (is_array($d) && isset($d['ua'], $d['net'], $d['n'], $d['limit'], $d['t'])) {
				$out[] = array('ua' => (string)$d['ua'], 'net' => (string)$d['net'], 'n' => (int)$d['n'], 'limit' => (int)$d['limit'], 't' => (int)$d['t']);
			}
		}
		$cursor = (string)$r[0];
		if ($cursor === '0') { break; }
	}
	usort($out, function ($a, $b) { return $b['n'] - $a['n']; });
	return array_slice($out, 0, 20);
}

// Whether a CAPTCHA is configured at all: an enabled enforced rule with the action captcha, an escalation score above 0,
// or CAPTCHA instead of the device 429.
function gp_captcha_needed(array $cfg, array $rules) {
	return gv_captcha_configured($cfg, $rules);
}

// Where on the Settings page the value behind a gv_config_risks() code is edited (trust_headers: the list of file-only settings).
function gp_config_risk_anchor($code, $detail) {
	if ($code === 'exempt_short' && strncmp($detail, '/', 1) === 0) { return 'f-exempt_paths'; }       // only paths are short
	$map = array('cdn_wide' => 'f-cdn_ranges', 'exempt_catalog' => 'f-exempt_params', 'exempt_short' => 'f-exempt_params', 'holdout_on' => 'f-holdout_pct',
		'enforce_all_off' => 'f-enforce-block', 'captcha_weak' => 'f-captcha-level', 'gate_post_off' => 'f-challenge-gate_post');
	return $map[$code] ?? 'set-file-only';
}

// The critical-alert list from gathered inputs. PURE: every decision is here, so every case is testable.
// Each alert: array(id, level critical|warning, key (lang), detail, link (route or '')).
function gp_health_alerts(array $in) {
	$a = array();
	$add = function ($id, $level, $key, $detail = '', $link = '') use (&$a) { $a[] = array('id' => $id, 'level' => $level, 'key' => $key, 'detail' => $detail, 'link' => $link); };
	if (!empty($in['exposed'])) { $add('exposed', 'critical', 'al_exposed', implode(' ', array_slice((array)$in['exposed'], 0, 3)), 'dashboard'); }
	if (!empty($in['data_exposure']) && ($in['data_exposure']['state'] ?? '') === 'exposed') { $add('data_exposed', 'critical', 'al_data_exposed', (string)$in['data_exposure']['detail'], 'dashboard'); }
	if (empty($in['redis_up'])) { $add('redis_down', 'critical', 'al_redis_down', '', 'dashboard&view=details#dash-sys-redis'); }   // UX-16: every alert links where it is looked at
	$d = isset($in['degraded']) ? $in['degraded'] : array(0, 0);
	if ($d[1] > 0) { $add('degraded', ($d[0] > 0 && $d[1] * 2 >= $d[0]) ? 'critical' : 'warning', 'al_degraded', $d[1] . '/' . $d[0], 'logs'); }
	if (!empty($in['guard_errors'])) {
		$parts = array(); foreach ($in['guard_errors'] as $c => $n) { $parts[] = $c . ' x' . $n; }
		$add('guard_errors', 'warning', 'al_guard_errors', implode(', ', array_slice($parts, 0, 4)), 'dashboard&view=details#dash-sys-redis');
	}
	foreach ((array)($in['jobs'] ?? array()) as $job => $h) {
		if ($h['state'] === 'failing' && !$h['seen']) { $add('job_failing_' . $job, $h['required'] ? 'critical' : 'warning', 'al_job_failing', $job . ((string)$h['first_line'] !== '' ? ': ' . $h['first_line'] : ''), 'jobs&job=' . $job); }
		elseif ($h['state'] === 'stuck') { $add('job_stuck_' . $job, $h['required'] ? 'critical' : 'warning', 'al_job_stuck', $job . ', ' . sprintf(gp_t('job_running_since'), gmdate('m-d H:i', $h['running_since']) . ' UTC'), 'jobs&job=' . $job); }
		elseif ($h['state'] === 'late') { $add('job_late_' . $job, $h['required'] ? 'critical' : 'warning', $h['lock_skipped'] ? 'al_job_late_lock' : 'al_job_late', $job . ($h['lock_skipped'] && $h['lock_holder'] !== '' ? ' (' . $h['lock_holder'] . ')' : ''), 'jobs&job=' . $job); }
		elseif ($h['state'] === 'skipped' && $h['required']) { $add('job_skipped_' . $job, 'warning', 'al_job_skipped', $job . ($h['lock_holder'] !== '' ? ' (' . $h['lock_holder'] . ')' : ''), 'jobs&job=' . $job); }
		elseif ($h['state'] === 'warning') {
			$why = (string)($h['warnings'][0] ?? '') !== '' ? (string)$h['warnings'][0] : (string)$h['first_line'];          // a warning run records its warnings, not an error
			$add('job_warning_' . $job, 'warning', 'al_job_warning', $job . ($why !== '' ? ': ' . gp_cut($why, 200) : ''), 'jobs&job=' . $job);
		}
		elseif ($h['state'] === 'never' && $h['required']) { $add('job_never_' . $job, 'warning', 'al_job_never', $job, 'jobs&job=' . $job); }
	}
	$q = isset($in['queue']) ? $in['queue'] : array('stuck' => false);
	if (!empty($q['stuck'])) { $add('queue_stuck', 'critical', 'al_queue_stuck', (int)floor($q['oldest_age'] / 60) . ' min, ' . $q['length'] . ' job(s)', 'jobs'); }
	$s = isset($in['storage']) ? $in['storage'] : array('warnings' => array());
	foreach ((array)$s['warnings'] as $w) {
		if ($w === 'disk_low') { $add('disk_low', 'critical', 'al_disk_low', '', 'dashboard'); }
		elseif ($w === 'over_cap') { $add('over_cap', 'warning', 'al_over_cap', '', 'dashboard'); }
	}
	$snap = isset($in['snapshot']) ? $in['snapshot'] : null;
	$snap_int = isset($in['jobs']['snapshot']) ? $in['jobs']['snapshot']['interval'] : 900;
	if (!is_array($snap)) { $add('snapshot_missing', 'warning', 'al_snapshot_missing', '', 'jobs&job=snapshot#job-detail'); }
	elseif (!empty($snap['generated_at']) && ($in['now'] - (float)$snap['generated_at']) > GP_JOB_LATE_FACTOR * $snap_int) { $add('snapshot_stale', 'warning', 'al_snapshot_stale', gp_age($snap['generated_at']), 'jobs&job=snapshot#job-detail'); }
	if (is_array($snap) && isset($snap['tz']['offset']) && abs((int)$snap['tz']['offset'] - (int)$in['tz_offset']) >= 60) {
		$add('tz_mismatch', 'warning', 'al_tz_mismatch', 'analyzer UTC' . sprintf('%+d', (int)$snap['tz']['offset'] / 3600) . ' / panel UTC' . sprintf('%+d', (int)$in['tz_offset'] / 3600), 'jobs&job=snapshot#job-detail');
	}
	foreach ((array)($in['geo_warn'] ?? array()) as $g) {
		$crit = in_array($g, array('missing', 'corrupt'), true) && !empty($in['geo_rules']);
		$add('geo_' . $g, $crit ? 'critical' : 'warning', 'geo_w_' . $g, '', 'geo');
	}
	// GD is missing while a CAPTCHA is configured: every captcha action falls back to the proof-of-work challenge. The panel
	// runs in the web server's PHP, like the guard (a CLI PHP can differ: check the web server's phpinfo if this looks wrong).
	if (!empty($in['clf_ineligible_on'])) { $add('clf_ineligible', 'warning', 'al_clf_ineligible', '', 'models'); }
	if (!empty($in['captcha_gd_needed']) && empty($in['captcha_gd'])) { $add('captcha_gd', 'warning', 'al_captcha_gd', '', 'settings'); }
	foreach ((array)($in['captcha_trouble'] ?? array()) as $t => $x) { $add('captcha_svc_' . $t, 'warning', 'al_captcha_svc', gp_ct_label($t) . ': ' . $x['r'] . ($x['why'] !== '' && $x['why'] !== $x['r'] ? ' (' . $x['why'] . ')' : ''), 'captcha'); }
	if (!empty($in['captcha_unusable'])) { $add('captcha_type_off', 'warning', 'al_captcha_unusable', implode(', ', array_map(function ($r) { return $r['name']; }, array_slice($in['captcha_unusable'], 0, 5))), 'captcha'); }
	foreach (gp_php_env_warnings(isset($in['php_env']) && is_array($in['php_env']) ? $in['php_env'] : array()) as $code) { $add($code, 'warning', 'al_' . $code, '', 'jobs'); }
	// IP feeds: a feed that failed twice in a row keeps its last good entries but is going stale; a held update waits for an admin.
	$fh = isset($in['feeds']) && is_array($in['feeds']) ? $in['feeds'] : array();
	foreach ((array)($fh['failing'] ?? array()) as $x) { $add('feed_failing_' . $x['id'], 'warning', 'al_feed_failing', $x['name'] . ' (' . (int)$x['n'] . 'x)', 'iplists'); }
	foreach ((array)($fh['held'] ?? array()) as $x) { $add('feed_held_' . $x['id'], 'warning', 'al_feed_held', $x['name'], 'iplists'); }
	// Crawler range lists (bot_ranges): no list (or an unreadable one) means NO crawler pass for those bots (fail closed); a list whose last
	// good update is older than 30 days still works and only warns.
	foreach ((array)($in['bot_ranges'] ?? array()) as $x) {
		$add('bot_ranges_' . substr(sha1((string)$x['url']), 0, 8), 'warning', 'al_bot_ranges_' . $x['state'],
			implode(', ', (array)$x['bots']) . ' (' . $x['url'] . ($x['state'] === 'old' && ($x['age'] ?? -1) >= 0 ? ', ' . (int)floor($x['age'] / 86400) . ' d' : '') . ')', 'iplists');
	}
	// The panel-wide sign-in limit is reached: nobody on an unknown device can sign in until it expires or an administrator clears it.
	if (!empty($in['login_global']['locked'])) { $add('login_global', 'warning', 'al_login_global', (string)(int)ceil(((int)($in['login_global']['ttl'] ?? 0)) / 60), 'users'); }
	$pm = isset($in['perms']) && is_array($in['perms']) ? $in['perms'] : null;
	if ($pm !== null) {
		if (!empty($pm['secret_readable'])) { $add('perm_secret', 'critical', 'al_perm_secret', implode(', ', array_slice($pm['secret_readable'], 0, 4)), 'jobs'); }
		if (!empty($pm['cron_not_exec'])) { $add('perm_cron_exec', 'warning', 'al_perm_cron_exec', implode(', ', array_slice($pm['cron_not_exec'], 0, 4)), 'jobs'); }
		if (!empty($pm['unreadable']) || !empty($pm['truncated'])) { $add('perm_incomplete', 'warning', 'al_perm_incomplete', implode(', ', array_slice((array)($pm['unreadable'] ?? array()), 0, 3)), 'jobs'); }
		if ($pm['writable_dirs'] + $pm['writable_files'] > 0) { $add('perm_writable', 'warning', 'al_perm_writable', $pm['writable_dirs'] . ' dir, ' . $pm['writable_files'] . ' file', 'jobs'); }
	}
	foreach ((array)($in['update_warn'] ?? array()) as $w) { $add('update_' . $w[0], $w[2], 'al_update_' . $w[0], $w[1], 'update'); }
	foreach ((array)($in['iplist_warn'] ?? array()) as $w) {
		// A list file that is missing or corrupt while its list is enabled, or a failed compile: the guard
		// silently treats the list as empty (fail-open), so these are critical. A pending compile is a warning.
		$add('iplist_' . $w[0] . ($w[0] === 'file_missing' || $w[0] === 'file_corrupt' ? '_' . $w[1] : ''), in_array($w[0], array('pending', 'dropped'), true) ? 'warning' : 'critical',
			'al_iplist_' . $w[0], $w[1], 'iplists');
	}
	if (($in['rules_state'] ?? '') === 'invalid') { $add('rules_invalid', 'critical', 'al_rules_invalid', '', 'rules'); }
	if (!empty($in['rules_enabled']) && !empty($in['rules_cache_stale'])) { $add('rules_cache_stale', 'warning', 'al_rules_cache_stale', '', 'rules'); }
	if (!empty($in['overlay_ignored'])) { $add('overlay_ignored', 'warning', 'al_overlay_ignored', gp_overlay_ignored_names($in['overlay_ignored']), 'config_file'); }
	if (!empty($in['secret_default'])) { $add('secret_default', 'warning', 'al_secret_default', '', 'config_file'); }
	elseif (!empty($in['salt_default'])) { $add('salt_default', 'warning', 'al_salt_default', '', 'config_file'); }
	if (array_key_exists('noeviction', $in) && $in['noeviction'] === false) { $add('evictable', 'warning', 'al_evictable', '', 'dashboard&view=details#dash-sys-redis'); }
	// With noeviction a full Redis refuses the counter writes, and every rate limit then silently reads 0.
	$mem = $in['redis_memory_pct'] ?? null;
	if ($mem !== null && $mem >= 70) { $add('redis_memory', $mem >= 90 ? 'critical' : 'warning', 'al_redis_memory', $mem . ' %', 'dashboard&view=details#dash-sys-redis'); }
	// Dangerous settings (gv_config_risks). An info risk is a recommended value with a note, so it is no alert (2026.12.35): it stands next to
	// its setting (gp_config_risk_info) and in scripts/config-audit.php, and is counted nowhere.
	foreach ((array)($in['config_risks'] ?? array()) as $r) {
		if ($r[1] === 'info') { continue; }
		$add('cfg_' . $r[0], $r[1] === 'critical' ? 'critical' : 'warning', 'al_cfg_' . $r[0], $r[2], 'settings#' . gp_config_risk_anchor($r[0], $r[2]));
	}
	$c = isset($in['cron']) ? $in['cron'] : array('mode' => 'none');
	if ($c['mode'] === 'none') { $add('cron_unknown', 'warning', 'al_cron_unknown', '', 'jobs'); }
	elseif (is_array($c['report'])) {
		$miss = array(); $other = array(); $noexec = array();
		foreach ($c['report']['jobs'] as $j) {
			if ($j['state'] === 'not_executable') { $noexec[] = $j['job']; }
			elseif ($j['state'] === 'missing' && $j['severity'] === 'critical') { $miss[] = $j['job']; }
			elseif (in_array($j['state'], array('disabled', 'wrong_path', 'wrong_schedule'), true) && $j['required']) { $other[] = $j['job'] . ' (' . $j['state'] . ')'; }
		}
		if ($noexec) { $add('cron_not_exec', 'critical', 'al_cron_not_exec', implode(', ', $noexec), 'jobs'); }
		if ($miss) { $add('cron_missing', 'critical', 'al_cron_missing', implode(', ', $miss), 'jobs'); }
		if ($other) { $add('cron_wrong', 'warning', 'al_cron_wrong', implode(', ', $other), 'jobs'); }
		$ph = $c['report']['php'] ?? null;
		if (is_array($ph) && empty($ph['ok'])) { $add('cron_php', 'warning', 'al_cron_php', (string)($ph['binary'] ?? '') . ' ' . (string)($ph['sapi'] ?? ''), 'jobs'); }
		$py = $c['report']['gv_python'] ?? array('set' => true, 'ok' => true);
		if (!empty($py['set']) && empty($py['ok'])) { $add('gv_python_bad', 'warning', 'al_gv_python_bad', (string)$py['value'], 'jobs'); }
		elseif (empty($py['set'])) { $add('gv_python_missing', 'warning', 'al_gv_python_missing', '', 'jobs'); }
	}
	usort($a, function ($x, $y) { return ($x['level'] === 'critical' ? 0 : 1) <=> ($y['level'] === 'critical' ? 0 : 1); });
	return $a;
}

// Whether the "Cron setup" help card shows: some job has never run, or the crontab check found a missing entry.
function gp_cron_card_needed(array $jobs, array $cron) {
	foreach ($jobs as $h) { if ($h['state'] === 'never' && $h['required']) { return true; } }
	if (is_array($cron['report'] ?? null)) {
		foreach ($cron['report']['jobs'] as $j) { if ($j['state'] !== 'ok' && $j['state'] !== 'duplicate' && ($j['required'] || $j['state'] !== 'missing')) { return true; } }
	}
	return false;
}

// The global protection summary: "monitor" | "partial" | "enforcing". The mode is gp_protection_state()'s answer (on = enforcing,
// partial, test = monitor), so the two cannot disagree; the pause switch is not part of it (the export carries "paused" on its own).
function gp_protection_mode(array $cfg, array $rules, array $lists = array(), $temp = false, $now = null, $gd = null) {
	$s = gp_protection_state($cfg, $rules, $lists, false, $temp, $now, $gd);
	$forced = $s['forced'];
	$tog = 0;
	foreach (array('block', 'challenge', 'ratelimit') as $k) { if (!empty($cfg['enforce'][$k])) { $tog++; } }
	$enforced_rules = 0;
	foreach ($rules as $r) { if (!empty($r['enabled']) && $r['mode'] === 'enforce' && $r['action'] !== 'log') { $enforced_rules++; } }
	$mode = array('on' => 'enforcing', 'partial' => 'partial', 'test' => 'monitor')[$s['state']];
	// The challenge share (challenge.pct) and observe tokens, for the status strip: share is null unless the global challenge is
	// enforced at less than 100 %; observe is whether observe tokens are being issued (never with the placeholder secret).
	$observe = !$forced && !empty($cfg['challenge']['observe_tokens']);
	return array('mode' => $mode, 'forced' => $forced, 'toggles' => $tog, 'enforced_rules' => $enforced_rules, 'share' => $s['share'], 'observe' => $observe);
}

// Rule counts by mode and action (enabled rules only).
function gp_rules_summary(array $rules) {
	$out = array('total' => count($rules), 'enabled' => 0, 'by' => array());
	foreach ($rules as $r) {
		if (empty($r['enabled'])) { continue; }
		$out['enabled']++;
		$k = $r['mode'] . '/' . $r['action'];
		$out['by'][$k] = isset($out['by'][$k]) ? $out['by'][$k] + 1 : 1;
	}
	return $out;
}

// "+12 %" / "-3 %" / "new" / "" for a KPI against the previous window.
function gp_kpi_change($cur, $prev) {
	if ($prev === null || $cur === null) { return ''; }
	if ((float)$prev == 0.0) { return (float)$cur == 0.0 ? '0 %' : 'new'; }
	return sprintf('%+d %%', (int)round(100.0 * ((float)$cur - (float)$prev) / (float)$prev));
}

function gp_job_badge($state) {
	return array('ok' => 'gp-badge-on', 'warning' => 'gp-badge-warn', 'late' => 'gp-badge-bad', 'failing' => 'gp-badge-bad', 'running' => 'gp-badge-on', 'stuck' => 'gp-badge-bad', 'skipped' => 'gp-badge-warn', 'never' => 'gp-badge-off', 'pending' => 'gp-badge-off', 'unscheduled' => 'gp-badge-off')[$state] ?? 'gp-badge-off';
}

// The documented crontab: job => array(schedule, mode argument, script). Mirrors scripts/cron_check.py.
function gp_cron_defaults() {
	return array(
		'verify' => array('*/10 * * * *', 'analyzer-cron.sh', 'verify'), 'worker' => array('* * * * *', 'analyzer-cron.sh', 'worker'),
		'snapshot' => array('*/15 * * * *', 'analyzer-cron.sh', 'snapshot'), 'nightly' => array('17 4 * * *', 'analyzer-cron.sh', 'nightly'),
		'logrotate' => array('10 3 * * *', 'guard-logrotate.sh', ''), 'train' => array('41 5 * * 0', 'analyzer-cron.sh', 'train'),
		'train-clf' => array('11 6 * * 0', 'analyzer-cron.sh', 'train-clf'), 'geo' => array('23 3 1 * *', 'analyzer-cron.sh', 'geo'),
		'feeds' => array('27 3 * * *', 'analyzer-cron.sh', 'feeds'),
	);
}

// One field of a cron schedule as the sorted list of values it allows, or null when it cannot be read (names such as MON are not
// supported). $lo / $hi: the field's range. Pure.
function gp_cron_field($f, $lo, $hi) {
	$out = array();
	foreach (explode(',', (string)$f) as $part) {
		if (!preg_match('#^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$#', $part, $m)) { return null; }
		$step = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 1;
		if ($step < 1) { return null; }
		if ($m[1] === '*') { $a = $lo; $b = $hi; }
		else { $a = (int)$m[2]; $b = (isset($m[3]) && $m[3] !== '') ? (int)$m[3] : (($step > 1) ? $hi : $a); }
		if ($a < $lo || $b > $hi || $a > $b) { return null; }
		for ($v = $a; $v <= $b; $v += $step) { $out[$v] = true; }
	}
	$out = array_keys($out);
	sort($out);
	return $out;
}

// The next time a five-field cron schedule fires after $now (a unix time, in PHP's time zone, which is normally the host's and so cron's),
// or null when the schedule cannot be read or does not fire within a year. Day of month and day of week follow cron: when both are
// restricted, either one matches. Pure.
function gp_cron_next($schedule, $now) {
	$macros = array('@hourly' => '0 * * * *', '@daily' => '0 0 * * *', '@midnight' => '0 0 * * *', '@weekly' => '0 0 * * 0', '@monthly' => '0 0 1 * *', '@yearly' => '0 0 1 1 *', '@annually' => '0 0 1 1 *');
	$schedule = trim((string)$schedule);
	if (isset($macros[$schedule])) { $schedule = $macros[$schedule]; }
	$f = preg_split('/\s+/', $schedule);
	if (count($f) !== 5) { return null; }
	$min = gp_cron_field($f[0], 0, 59); $hour = gp_cron_field($f[1], 0, 23); $dom = gp_cron_field($f[2], 1, 31);
	$mon = gp_cron_field($f[3], 1, 12); $dow = gp_cron_field($f[4], 0, 7);
	if ($min === null || $hour === null || $dom === null || $mon === null || $dow === null) { return null; }
	if (in_array(7, $dow, true)) { $dow[] = 0; }
	$dom_any = ($f[2] === '*'); $dow_any = ($f[4] === '*');
	$start = (intdiv((int)$now, 60) + 1) * 60;
	$y = (int)date('Y', $start); $mo = (int)date('n', $start); $d = (int)date('j', $start);
	for ($i = 0; $i < 400; $i++) {
		$day = mktime(0, 0, 0, $mo, $d + $i, $y);
		$dm = (int)date('j', $day); $dw = (int)date('w', $day);
		if (!in_array((int)date('n', $day), $mon, true)) { continue; }
		$okd = in_array($dm, $dom, true); $okw = in_array($dw, $dow, true);
		if (!(($dom_any || $dow_any) ? ($okd && $okw) : ($okd || $okw))) { continue; }
		foreach ($hour as $h) {
			foreach ($min as $mi) {
				$t = mktime($h, $mi, 0, (int)date('n', $day), $dm, (int)date('Y', $day));
				if ($t >= $start) { return $t; }
			}
		}
	}
	return null;
}

// When the weekly classifier training (train-clf) runs next, for the dashboard's Models card: array(kind, time, schedule). kind 'at' = the
// crontab has the job (time from its schedule); 'due' = the crontab could not be read, the time is the last success plus the interval;
// 'none' = the crontab was read and the job is not in it; 'running' = it runs now (and the crontab could not be read); 'unknown' = neither
// is known. Pure given its inputs.
function gp_clf_next_training(array $jobs, array $cron, $now) {
	$rep = is_array($cron['report'] ?? null) ? $cron['report'] : null;
	if ($rep !== null) {
		foreach ((array)($rep['jobs'] ?? array()) as $j) {
			if (!is_array($j) || ($j['job'] ?? '') !== 'train-clf') { continue; }
			$sched = (string)($j['schedule'] ?? '');
			if (in_array((string)($j['state'] ?? ''), array('missing', 'disabled'), true) || $sched === '') { return array('none', null, ''); }
			$t = gp_cron_next($sched, $now);
			return $t === null ? array('unknown', null, $sched) : array('at', $t, $sched);
		}
		return array('none', null, '');
	}
	$h = $jobs['train-clf'] ?? null;
	if (is_array($h) && !empty($h['in_run'])) { return array('running', null, ''); }
	if (is_array($h) && (int)($h['next_expected'] ?? 0) > 0) { return array('due', (int)$h['next_expected'], ''); }
	return array('unknown', null, '');
}

// The exact lines to add for what is missing (or all of them when the crontab could not be read), built from
// the REAL install directory, starting with the GV_PYTHON= line. Pure apart from the directory it is given.
function gp_cron_setup_lines(array $jobs, array $cron, $root = null) {
	$root = $root === null ? dirname(__DIR__) : rtrim($root, '/');
	$lines = array();
	$venv = $root . '/.venv/bin/python';
	$py = is_array($cron['report'] ?? null) ? $cron['report']['gv_python'] : array('set' => false, 'ok' => false);
	// The template starts with a PATH line (cron's own PATH may find a php that is not the command line build): always when the
	// crontab could not be read (the full documented set), else when the crontab check found the php that cron would run unusable.
	$php = is_array($cron['report'] ?? null) && isset($cron['report']['php']) ? $cron['report']['php'] : null;
	if (!is_array($cron['report'] ?? null) || ($php !== null && empty($php['ok']))) { $lines[] = 'PATH=/usr/local/bin:/usr/bin:/bin'; }
	if (empty($py['set']) || empty($py['ok'])) { $lines[] = 'GV_PYTHON=' . (is_file($venv) ? $venv : '/path/to/virtualenv/bin/python'); }
	$missing = null;
	if (is_array($cron['report'] ?? null)) {
		$missing = array();
		foreach ($cron['report']['jobs'] as $j) { if ($j['state'] !== 'ok' && $j['state'] !== 'duplicate' && ($j['required'] || $j['state'] !== 'missing')) { $missing[$j['job']] = true; } }
	}
	foreach (gp_cron_defaults() as $job => $d) {
		$need = ($missing === null)
			? (isset($jobs[$job]) && $jobs[$job]['required'] ? true : false)
			: isset($missing[$job]);
		if (!$need) { continue; }
		// Through bash: the line then never depends on the execute bit of the script.
		$lines[] = $d[0] . ' bash ' . $root . '/scripts/' . $d[1] . ($d[2] !== '' ? ' ' . $d[2] : '') . ' >/dev/null 2>&1';
	}
	return $lines;
}

// The last runs of one job from logs/jobs.log (newest first), at most $n.
function gp_job_runs($mode, $n = 10) {
	$f = rtrim(gp_log_dir(), '/\\') . '/jobs.log';
	$out = array();
	if (!is_file($f)) { return $out; }
	foreach (array_reverse(gp_tail_lines($f, 400, 262144)) as $line) {
		$r = json_decode($line, true);
		if (is_array($r) && ($r['mode'] ?? '') === $mode) { $out[] = $r; if (count($out) >= $n) { break; } }
	}
	return $out;
}

// The captured stderr of the most recent FAILED runs of a job from logs/jobs-errors.log (newest first). Already redacted
// when it was written; shown escaped. At most $n blocks of 8 KiB each.
function gp_job_error_blocks($mode, $n = 2) {
	$f = rtrim(gp_log_dir(), '/\\') . '/jobs-errors.log';
	if (!is_file($f)) { return array(); }
	$size = (int)@filesize($f);
	$fh = @fopen($f, 'rb');
	if (!$fh) { return array(); }
	if ($size > 196608) { fseek($fh, -196608, SEEK_END); }
	$raw = (string)stream_get_contents($fh);
	fclose($fh);
	$blocks = preg_split('/^(?==== )/m', $raw, -1, PREG_SPLIT_NO_EMPTY);
	$out = array();
	foreach (array_reverse($blocks) as $b) {
		if (preg_match('/^=== \S+ ' . preg_quote($mode, '/') . ' exit /', $b)) { $out[] = substr($b, 0, 8192); if (count($out) >= $n) { break; } }
	}
	return $out;
}
