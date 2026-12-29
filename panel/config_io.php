<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Overlay writing and the audit trail.
//
// The panel NEVER writes PHP. Configuration changes are written as JSON to
// guard/config.local.json, because a panel that rewrites executable config from
// form input is a code-injection hole in a security tool.
//
// Validation is not reimplemented here. gv_overlay_validate() in guard/guard.php
// is the single definition, so what the panel accepts on write is exactly what
// the guard accepts on read, permanently. The one exception (2026.12.19) is the
// few analyzer settings the guard does not know, in panel/panel_keys.php: the
// gp_overlay_whitelist() / gp_overlay_validate() / gp_overlay_read() used below
// are the guard's, plus those.

// The panel loads the guard as a LIBRARY: it needs gv_cfg_load() and the
// overlay validators, and must never run a guard request cycle on itself.
// GV_BOOT satisfies the direct-access guard every guard/*.php carries;
// GV_NO_AUTORUN suppresses the request-flow entry at the bottom of guard.php.
if (!defined('GV_BOOT')) { define('GV_BOOT', 1); }
if (!defined('GV_NO_AUTORUN')) { define('GV_NO_AUTORUN', 1); }

require_once __DIR__ . '/../guard/guard.php';
require_once __DIR__ . '/../guard/strong.php';
require_once __DIR__ . '/panel_keys.php';

// PF-5 (Round 8 P5, 2026.11.55): the panel asks for the configuration many times in one request (23 times for the dashboard). gp_cfg()
// is gv_cfg_load() remembered for the rest of the request, keyed on the paths AND the contents of the two files it reads (the PHP config
// and the JSON overlay), so a save earlier in the same request, or a test that rewrites a file, is seen at once. The guard's own
// gv_cfg_load() is not changed: the guard's request path stays as it is. The panel's own analyzer keys (panel_keys.php) are applied on
// top, so the settings form and the Models page show the value in force.
function gp_cfg() {
	static $memo = array();
	$php = getenv('GV_CONFIG');
	if (!is_string($php) || $php === '' || !is_file($php)) { $php = dirname(__DIR__) . '/guard/config.php'; }
	$ovl = gv_overlay_path();
	$key = $php . "\0" . md5((string)@file_get_contents($php)) . "\0" . $ovl . "\0" . (is_file($ovl) ? md5((string)@file_get_contents($ovl)) : '-');
	if (!isset($memo[$key])) {
		if (count($memo) >= 8) { $memo = array(); }                 // a long test run: keep it small
		$memo[$key] = gp_overlay_apply_panel_keys(gv_cfg_load(), $ovl);
	}
	return $memo[$key];
}

// The analyzer directory the panel reads (snapshot.json, the job status files, the log store, ground-truth.txt). GV_ANALYZER_DIR
// lets the test harness point it at a temporary directory, so state left in a checkout's analyzer/ can never change a test result.
function gp_analyzer_dir() {
	$env = getenv('GV_ANALYZER_DIR');
	return (is_string($env) && $env !== '') ? rtrim($env, '/') : dirname(__DIR__) . '/analyzer';
}

function gp_audit_path() {
	// GV_AUDIT lets the test harness keep the trail out of the working tree, like GV_CONFIG.
	$env = getenv('GV_AUDIT');
	if (is_string($env) && $env !== '') { return $env; }
	return gv_panel_data_path('audit.jsonl');
}

// Append one line to the audit trail. Append-only by design: the panel offers
// no delete. This is what later connects "the false-positive rate jumped on
// Tuesday" to "hard_block_score was lowered on Tuesday", and in a security tool
// an untraceable config change is unacceptable.
function gp_audit_append(array $row) {
	try {
		$row = array_merge(array('ts' => round(microtime(true), 3)), $row);
		// Bounded fields. The login form writes the attempted username here
		// before any authentication: unbounded, one megabyte-long "username"
		// filled the tail the audit view reads and hid every real entry.
		foreach (array('actor' => 64, 'ip' => 64, 'key' => 100, 'event' => 40) as $field => $max) {
			if (isset($row[$field])) {
				$v = is_scalar($row[$field]) ? (string)$row[$field] : '';
				$row[$field] = strlen($v) > $max ? substr($v, 0, $max) . '...' : $v;
			}
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) { $flags |= JSON_INVALID_UTF8_SUBSTITUTE; }
		$line = json_encode($row, $flags);
		if ($line === false) { return false; }
		$ok = @file_put_contents(gp_audit_path(), $line . "\n", FILE_APPEND | LOCK_EX);
		if ($ok !== false) { @chmod(gp_audit_path(), 0600); }
		return $ok !== false;
	} catch (\Throwable $e) {
		return false;
	}
}

// Read the audit trail newest-first, bounded. Never loads the whole file when
// it has grown: it reads the tail and parses only that.
// Audit rows against a parsed filter (panel/filters.php): event and actor are
// choices / identities, q is a text search over the whole row. Pure.
function gp_audit_match(array $row, array $f) {
	if (isset($f['event']) && !gp_filter_test('choice', $f['event'], (string)($row['event'] ?? ''))) { return false; }
	if (isset($f['actor']) && !gp_filter_test('ident', $f['actor'], (string)($row['actor'] ?? ''))) { return false; }
	if (isset($f['q']) && !gp_filter_test('text', $f['q'], json_encode($row))) { return false; }
	return true;
}

// Every event the panel writes to the audit trail (FL-8, 2026.11.53): the pick list of Change history. A self-test compares it with
// the events written in the code, so a new event cannot be left out of the list again.
function gp_audit_events() {
	return array(
		'config', 'config_reset', 'config_file', 'killswitch', 'staff_key_created', 'staff_key_rotated', 'captcha_keys',
		'override_allow', 'override_deny', 'override_challenge', 'override_captcha', 'override_clear', 'override_retime', 'override_undo',
		'rule_create', 'rule_update', 'rule_toggle', 'rule_delete', 'rule_duplicate', 'rule_reorder', 'rule_starter', 'rule_discard_invalid', 'iplist', 'label_set', 'label_remove',
		'autopilot_mode', 'autopilot_undo', 'autopilot_off_all', 'allowance_undo',
		'geo_upload', 'geo_delete', 'geo_rollback',
		'job', 'job_error_seen', 'cron_check_refresh', 'perm_check_refresh',
		'logindex_backfill', 'logindex_rebuild', 'logindex_cancel', 'logindex_off', 'logindex_on',
		'login_ok', 'login_failed', 'login_locked', 'login_unlock', 'login_store_error', 'reauth_failed', 'logout', 'acl_denied',
		'user_create', 'user_role', 'user_enable', 'user_disable', 'user_password_reset', 'user_password_change', 'user_delete', 'user_cli_admin',
		'update_upload', 'update_refused', 'update_apply', 'update_failed', 'update_rollback', 'update_verified', 'update_verify_panel', 'update_pip_queue',
		'filter_save', 'filter_update', 'filter_rename', 'filter_delete',
		'export_downloaded', 'queries_run',
	);
}

// The actors seen in the newest entries of the audit trail (the users who changed something, the names tried at the login form),
// for the Actor pick list of Change history. Bounded: the tail only.
function gp_audit_actors($scan = 2000) {
	$out = array();
	foreach (gp_audit_read($scan) as $row) {
		$a = (string)($row['actor'] ?? '');
		if ($a !== '' && strlen($a) <= 64 && !in_array($a, $out, true)) { $out[] = $a; }
		if (count($out) >= 50) { break; }
	}
	sort($out, SORT_STRING | SORT_FLAG_CASE);
	return $out;
}

// $filter: a search string (contains), or a parsed filter array (see gp_audit_match).
function gp_audit_read($limit = 200, $filter = '') {
	$path = gp_audit_path();
	if (!is_file($path)) { return array(); }
	// An exclude filter needs more lines to find enough rows: scan a bigger tail.
	$lines = gp_tail_lines($path, max(1, (int)$limit) * (is_array($filter) ? 20 : 4), 1048576);
	$out = array();
	foreach (array_reverse($lines) as $line) {
		$row = json_decode($line, true);
		if (!is_array($row)) { continue; }
		if (is_array($filter)) {
			if (!gp_audit_match($row, $filter)) { continue; }
		} elseif ($filter !== '') {
			$hay = strtolower(json_encode($row));
			if (strpos($hay, strtolower($filter)) === false) { continue; }
		}
		$out[] = $row;
		if (count($out) >= (int)$limit) { break; }
	}
	return $out;
}

// ---- Change history: a date range and an Older pager (2026.11.56, ui-audit FL-8) ----------------------------------------------
// Three read-only query parameters: from=YYYY-MM-DD and to=YYYY-MM-DD (days in the panel's time zone, both inclusive) and before=<byte
// offset> (the Older page continues above that point of the trail). The trail is append-only and never rewritten, so an offset stays
// valid; its lines are in time order (each one is appended under a lock with the time of writing).
define('GP_AUDIT_PAGE', 200);
define('GP_AUDIT_PAGE_BYTES', 4194304);   // at most this much of the trail is read for one page; past it the page ends with Older

// A day "YYYY-MM-DD" to the Unix time of its first second in the panel's time zone; null when it is not a real day.
function gp_audit_day_ts($day) {
	if (!is_string($day) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1) { return null; }
	if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 1970) { return null; }
	$t = mktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
	return $t === false ? null : $t;
}

// The range and the page position from a request: array('from' => day|'', 'to' => day|'', 'before' => int|null, 'from_ts' => int|null,
// 'to_ts' => int|null (exclusive: the first second after the "to" day), 'bad' => list of the keys that were not a day). A "from" after
// "to" is swapped. Pure apart from the time zone.
function gp_audit_range(array $get) {
	$r = array('from' => '', 'to' => '', 'before' => null, 'from_ts' => null, 'to_ts' => null, 'bad' => array());
	foreach (array('from', 'to') as $k) {
		$v = (isset($get[$k]) && is_string($get[$k])) ? trim($get[$k]) : '';
		if ($v === '') { continue; }
		if (gp_audit_day_ts($v) === null) { $r['bad'][] = $k; continue; }
		$r[$k] = $v;
	}
	if ($r['from'] !== '' && $r['to'] !== '' && strcmp($r['from'], $r['to']) > 0) { $t = $r['from']; $r['from'] = $r['to']; $r['to'] = $t; }
	if ($r['from'] !== '') { $r['from_ts'] = gp_audit_day_ts($r['from']); }
	if ($r['to'] !== '') { $d = gp_audit_day_ts($r['to']); $r['to_ts'] = (int)strtotime('+1 day', $d); }
	if (isset($get['before']) && is_string($get['before']) && preg_match('/^\d{1,15}$/', $get['before']) === 1) { $r['before'] = (int)$get['before']; }
	return $r;
}

// The byte offset of the first line whose time is $ts or later (binary search over the lines; the file size when there is none).
// A line that does not parse counts as "earlier", so a damaged line cannot hide the rows after it.
function gp_audit_seek_ts($path, $ts) {
	$fh = @fopen($path, 'rb');
	if (!$fh) { return 0; }
	clearstatcache(true, $path);   // the trail grows while PHP runs; a cached size would hide the newest lines
	$size = (int)filesize($path);
	// The first line that parses, starting at or after $off: array(start, end (after its newline), ts) or null at the end of the file.
	$next = function ($off) use ($fh) {
		if ($off > 0) {
			if (fseek($fh, $off - 1) !== 0) { return null; }
			if (fgetc($fh) !== "\n" && fgets($fh) === false) { return null; }   // $off is inside a line: skip to the next one
		} elseif (fseek($fh, 0) !== 0) { return null; }
		while (true) {
			$start = ftell($fh);
			$line = fgets($fh);
			if ($line === false) { return null; }
			$row = json_decode($line, true);
			if (is_array($row) && isset($row['ts']) && is_numeric($row['ts'])) { return array($start, ftell($fh), (float)$row['ts']); }
		}
	};
	// Smallest offset whose next line is at or after $ts (or none): everything before $lo is earlier.
	$lo = 0; $hi = $size;
	for ($i = 0; $i < 80 && $lo < $hi; $i++) {
		$mid = intdiv($lo + $hi, 2);
		$l = $next($mid);
		if ($l === null || $l[2] >= $ts) { $hi = $mid; } else { $lo = $l[1]; }
	}
	$l = $next($lo);
	fclose($fh);
	return $l === null ? $size : $l[0];
}

// One page of the Change history, newest first: at most $limit rows that match $filter (see gp_audit_match) inside the range, above
// $range['before']. Returns array('rows' => ..., 'older' => byte offset for the Older link or null, 'capped' => true when the page
// stopped at GP_AUDIT_PAGE_BYTES). Reads backwards in chunks and never more than the byte cap.
function gp_audit_page(array $filter, array $range, $limit = GP_AUDIT_PAGE) {
	$out = array('rows' => array(), 'older' => null, 'capped' => false);
	$path = gp_audit_path();
	if (!is_file($path)) { return $out; }
	clearstatcache(true, $path);
	$size = (int)filesize($path);
	$end = $size;
	if ($range['before'] !== null) { $end = min($end, max(0, (int)$range['before'])); }
	if ($range['to_ts'] !== null) { $end = min($end, gp_audit_seek_ts($path, $range['to_ts'])); }
	if ($end <= 0) { return $out; }
	$fh = @fopen($path, 'rb');
	if (!$fh) { return $out; }
	$pos = $end; $buf = ''; $read = 0;
	while (true) {
		// Whole lines in $buf start at $pos + offset; the first piece may be cut, unless $pos is 0.
		$lines = explode("\n", $buf);
		$first = ($pos > 0) ? array_shift($lines) : null;   // a part line: kept for the next chunk
		$off = $pos + ($first !== null ? strlen($first) + 1 : 0);
		$starts = array();
		foreach ($lines as $ln) { $starts[] = $off; $off += strlen($ln) + 1; }
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			$ln = $lines[$i];
			if ($ln === '') { continue; }
			$row = json_decode($ln, true);
			if (!is_array($row)) { continue; }
			if ($range['from_ts'] !== null && isset($row['ts']) && (float)$row['ts'] < $range['from_ts']) { fclose($fh); return $out; }   // before the range: done
			if (!gp_audit_match($row, $filter)) { continue; }
			$out['rows'][] = $row;
			if (count($out['rows']) >= $limit) { $out['older'] = $starts[$i] > 0 ? $starts[$i] : null; fclose($fh); return $out; }
		}
		if ($pos <= 0) { break; }
		if ($read >= GP_AUDIT_PAGE_BYTES) { $out['older'] = $pos + ($first !== null ? strlen($first) + 1 : 0); $out['capped'] = true; if ($out['older'] <= 0) { $out['older'] = null; } break; }
		$chunk = (int)min(65536, $pos, GP_AUDIT_PAGE_BYTES - $read);
		$pos -= $chunk; $read += $chunk;
		if (fseek($fh, $pos) !== 0) { break; }
		$data = fread($fh, $chunk);
		if ($data === false) { break; }
		$buf = $data . ($first !== null ? $first : '');
	}
	fclose($fh);
	return $out;
}

// Read at most $max_lines trailing lines of a file, scanning at most $max_bytes.
// Shared by the audit reader and the log explorer: no panel code may ever load
// a whole file into memory.
function gp_tail_lines($path, $max_lines, $max_bytes) {
	$out = array();
	$fh = @fopen($path, 'rb');
	if (!$fh) { return $out; }
	try {
		$size = filesize($path);
		if ($size === false || $size === 0) { return $out; }
		$chunk = 65536;
		$pos = $size;
		$buffer = '';
		$scanned = 0;
		while ($pos > 0 && count($out) < $max_lines && $scanned < $max_bytes) {
			// The byte cap has to bound the read itself, not merely be checked
			// after it: one chunk larger than the cap would otherwise pull the
			// whole file into memory, which is the thing this exists to prevent.
			$read = (int)min($chunk, $pos, $max_bytes - $scanned);
			if ($read <= 0) { break; }
			$pos -= $read;
			if (fseek($fh, $pos, SEEK_SET) !== 0) { break; }
			$data = fread($fh, $read);
			if ($data === false) { break; }
			$scanned += strlen($data);
			$buffer = $data . $buffer;
			$parts = explode("\n", $buffer);
			$buffer = array_shift($parts);       // possibly partial first line
			// Lines within this chunk, oldest-first. The outer loop walks from
			// newer bytes to older, so this whole block is older than anything
			// already in $out - prepend it. Appending each block instead left a
			// multi-chunk result scrambled by chunk (only a single-chunk window
			// came out ordered), which array_reverse in gp_audit_read then turned
			// into a wrong newest-first order once audit.jsonl passed 64 KiB.
			$chunk_lines = array();
			foreach ($parts as $line) {
				$line = trim($line);
				if ($line !== '') { $chunk_lines[] = $line; }
			}
			$out = array_merge($chunk_lines, $out);
			if (count($out) >= $max_lines) { break; }
		}
		if ($pos === 0 && trim($buffer) !== '' && count($out) < $max_lines) {
			// The final leftover is the oldest line of all; prepend it so the
			// whole result stays oldest-first.
			array_unshift($out, trim($buffer));
		}
	} catch (\Throwable $e) {
		// fall through with whatever was read
	}
	fclose($fh);
	// gp_tail_lines returns oldest-first across any number of chunks.
	return $out;
}

// Analyzer defaults for the analyzer.* panel keys. They mirror DEFAULTS in
// analyzer/config.py (scripts/panel-selftest.php compares the two), so the
// settings form shows the value in force and a save does not pin defaults.
function gp_analyzer_defaults() {
	return array('window_days' => 7, 'session_gap_s' => 1800, 'rep_ttl' => 1209600, 'ml_ttl' => 86400,
		'botv_ttl' => 86400, 'botbad_ttl' => 3600, 'dns_canary' => 'www.google.com', 'ml_min_train' => 200,
		'contamination' => 0.05, 'clf_min_positive' => 50, 'clf_target_precision' => 0.98, 'clf_min_requests' => 5,
		'clf_min_human_ids' => 300, 'clf_min_bot_ids' => 50, 'clf_max_identity_share' => 0.1,
		// 2026.12.19: the bot model's time-forward, recall and Replay gates (panel_keys.php; the guard does not know them).
		'clf_tf_min_bot_ids' => 20, 'clf_tf_min_human_ids' => 200, 'clf_tf_min_recall' => 0.3, 'clf_test_min_recall' => 0.3,
		'clf_replay_max_human_ids' => 0, 'clf_replay_min_added' => 1,
		'path_listing' => array(), 'path_detail' => array(), 'main_country' => '', 'purchase_routes' => array('checkout/success', 'newcheckout/success', 'payment/*/callback'),
		'report_days' => 7, 'report_top_n' => 20,
		'challenge_success_target' => 0.95, 'snapshot_days' => 1, 'job_ttl' => 86400, 'worker_max_jobs' => 4,
		'interval_verify' => 10, 'interval_worker' => 1, 'interval_snapshot' => 15, 'interval_nightly' => 1440, 'interval_logrotate' => 1440,
		'interval_train' => 10080, 'interval_train_clf' => 10080, 'interval_geo' => 43200, 'interval_feeds' => 1440, 'interval_report' => 10080);
}

// The effective configuration as the panel shows it: the guard's, plus the
// analyzer block (defaults under whatever the overlay sets).
function gp_effective_config() {
	$cfg = gp_cfg();
	$cfg['analyzer'] = array_merge(gp_analyzer_defaults(),
		isset($cfg['analyzer']) && is_array($cfg['analyzer']) ? $cfg['analyzer'] : array());
	$cfg['panel'] = (isset($cfg['panel']) && is_array($cfg['panel']) ? $cfg['panel'] : array()) + array('query_rows' => 300);      // Export -> Queries
	$cfg['monitor'] = gv_monitor_cfg($cfg);                    // the monitoring exclusions: defaults under what the overlay sets
	return gp_with_strong_texts($cfg);
}

// The strong-mode CAPTCHA page texts are not in gv_cfg_defaults (only that page reads them): the Settings page shows their built-in
// values like any other default.
function gp_with_strong_texts(array $cfg) {
	$s = isset($cfg['strings']) && is_array($cfg['strings']) ? $cfg['strings'] : array();
	require_once __DIR__ . '/../guard/captypes.php';
	require_once __DIR__ . '/../guard/allowance.php';
	$cfg['strings'] = $s + gv_strong_string_defaults() + gv_ct_string_defaults() + gv_al_string_defaults();
	return $cfg;
}

// What ships, before guard/config.php and the panel settings file say anything: the built-in value of every setting, which the Settings
// page compares the value in force with (2026.12.24).
function gp_default_config() {
	$cfg = gv_cfg_defaults(array());
	$cfg['analyzer'] = gp_analyzer_defaults();
	$cfg['monitor'] = gv_monitor_cfg($cfg);
	return gp_with_strong_texts($cfg);
}

// The configuration without the panel settings file: the shipped defaults under guard/config.php, with the analyzer and monitoring
// defaults the effective configuration adds. A panel value equal to this is not kept in the overlay (gp_config_save, D3).
function gp_file_config() {
	$path = getenv('GV_CONFIG');
	if (!is_string($path) || $path === '' || !is_file($path)) { $path = __DIR__ . '/../guard/config.php'; }
	$cfg = require $path;
	if (!is_array($cfg)) { $cfg = array(); }
	$cfg = gv_cfg_defaults($cfg);
	$cfg['analyzer'] = array_merge(gp_analyzer_defaults(), isset($cfg['analyzer']) && is_array($cfg['analyzer']) ? $cfg['analyzer'] : array());
	$cfg['monitor'] = gv_monitor_cfg($cfg);
	return gp_with_strong_texts($cfg);
}

// Current effective overlay, as a flat validated array.
function gp_overlay_current() {
	return gp_overlay_read(gv_overlay_path());
}

// Lines of guard/config.local.json that neither the guard nor the panel uses (2026.12.25): they are in the file and change nothing, and the
// guard says nothing about them. Returns array(key => why); the key '' means the whole file is ignored. The same rules as gv_overlay_read()
// and the panel's own keys (gp_overlay_read()). Values are never returned.
function gp_overlay_ignored($path = null) {
	$path = $path === null ? gv_overlay_path() : $path;
	clearstatcache(true, $path);
	if (!is_file($path)) { return array(); }
	$raw = @file_get_contents($path);
	if ($raw === false) { return array('' => gp_cio_t('ign_unreadable')); }
	if ($raw === '') { return array(); }
	if (strlen($raw) > 262144) { return array('' => gp_cio_t('ign_too_large')); }
	$data = json_decode($raw, true);
	if (!is_array($data) || ($data !== array() && !gv_is_assoc($data))) { return array('' => gp_cio_t('ign_not_json')); }
	$out = array();
	foreach ($data as $key => $value) {
		$key = (string)$key;
		$check = gp_overlay_validate($key, $value);
		if ($check[0]) { continue; }
		$code = is_array($check[1]) ? (string)($check[1][0] ?? '') : (string)$check[1];
		$dotted = array();
		if (is_array($value)) {
			foreach (array_keys($value) as $sub) { if (isset(gp_overlay_whitelist()[$key . '.' . $sub])) { $dotted[] = $key . '.' . $sub; } }
		}
		$out[$key] = $dotted ? sprintf(gp_cio_t('ign_nested'), implode(', ', $dotted)) : gp_overlay_msg($code, $key);
	}
	return $out;
}

// The keys for an alert's one line: "a, b and 2 more", or "the whole file".
function gp_overlay_ignored_names(array $ignored) {
	if (isset($ignored[''])) { return gp_cio_t('ign_whole'); }
	$keys = array_map(function ($k) { return gp_cut((string)$k, 60); }, array_keys($ignored));
	$more = count($keys) - 4;
	return implode(', ', array_slice($keys, 0, 4)) . ($more > 0 ? ' ' . sprintf(gp_cio_t('ign_more'), $more) : '');
}

// The notice on Settings and on Health and jobs that names every ignored line. $can_edit: the role may open the Config file.
function gp_overlay_ignored_html(array $ignored, $can_edit) {
	if (!$ignored) { return ''; }
	$h = '<div class="g-note g-warn" role="alert" data-overlay-ignored>' . gp_icon('triangle-alert') . '<div><b>' . gp_e(gp_cio_t('ign_title')) . '</b><ul class="gp-err-list">';
	foreach (array_slice($ignored, 0, 20, true) as $key => $why) {
		$h .= '<li>' . ((string)$key === '' ? '' : '<code class="gp-prop-key">' . gp_e(gp_cut((string)$key, 120)) . '</code> ') . gp_e($why) . '</li>';
	}
	if (count($ignored) > 20) { $h .= '<li>' . gp_e(sprintf(gp_cio_t('ign_more'), count($ignored) - 20)) . '</li>'; }
	$h .= '</ul><p>' . gp_e(gp_cio_t('ign_saving')) . ($can_edit ? ' <a href="index.php?r=config_file">' . gp_e(gp_t('set_open_editor')) . '</a>' : '') . '</p></div></div>';
	return $h;
}

// Compute the diff between the current overlay and a proposed set of changes.
// Returns array of array(key, old, new). Used to show the operator exactly what
// a save will do before it does it.
function gp_overlay_diff(array $proposed) {
	$current = gp_overlay_current();
	$effective = gp_effective_config();
	$out = array();
	foreach ($proposed as $key => $value) {
		$old = array_key_exists($key, $current)
			? $current[$key]
			: gp_effective_value($effective, $key);
		if (gp_value_equal($old, $value)) { continue; }
		$out[] = array('key' => $key, 'old' => $old, 'new' => $value);
	}
	return $out;
}

// Read a dotted key out of a resolved config array.
function gp_effective_value(array $cfg, $key) {
	$parts = explode('.', $key);
	$node = $cfg;
	foreach ($parts as $part) {
		if (!is_array($node) || !array_key_exists($part, $node)) { return null; }
		$node = $node[$part];
	}
	return $node;
}

function gp_value_equal($a, $b) {
	if (is_float($a) || is_float($b)) {
		if (!is_numeric($a) || !is_numeric($b)) { return false; }
		return abs((float)$a - (float)$b) < 1e-9;
	}
	return $a === $b;
}

// Validate and persist a set of overlay changes.
//
// Returns array('ok' => bool, 'errors' => array(key => code),
//               'applied' => array(key => value)).
// Nothing is written when any key fails: a half-applied settings form is worse
// than a rejected one, because the operator believes all of it took effect.
function gp_config_save(array $proposed, $actor, $client_ip) {
	$errors = array();
	$clean = array();
	// The form posts every field. Only the ones that differ from the value in
	// force are validated and written: a value that came from a hand-edited
	// config.php (outside the panel's range, say) must not block every other
	// change on the page.
	$changed_only = array();
	foreach (gp_overlay_diff($proposed) as $change) { $changed_only[$change['key']] = $proposed[$change['key']]; }
	$proposed = $changed_only;
	foreach ($proposed as $key => $value) {
		$check = gp_overlay_validate($key, $value);
		if ($check[0]) {
			$clean[$key] = $check[1];
		} else {
			$errors[$key] = $check[1];
		}
	}
	if (!$errors && gp_clf_switch_refused($clean)) {
		$errors['signals.clf'] = 'clf_not_eligible';
	}
	if ($errors) {
		return array('ok' => false, 'errors' => $errors, 'applied' => array());
	}

	// Read, merge and write under one lock. Without it two saves at the same
	// moment each merged into the overlay they had read, and the later rename
	// silently discarded the other one's change while both reported success.
	$lock = @fopen(gv_overlay_path() . '.lock', 'c');
	if ($lock) { @flock($lock, LOCK_EX); }
	try {
		$diff = gp_overlay_diff($clean);
		if (!$diff) {
			return array('ok' => true, 'errors' => array(), 'applied' => array());
		}
		// Only the keys that actually change go into the overlay. The form posts
		// every field; merging all of them pinned each one to today's value, so
		// a later edit of config.php for any of them was silently shadowed.
		$changed = array();
		foreach ($diff as $change) { $changed[$change['key']] = $clean[$change['key']]; }
		$merged = array_merge(gp_overlay_current(), $changed);
		// A value set back to what guard/config.php says leaves the panel settings file (decision D3, ui-audit F-14): the field follows
		// the config file again ("From the config file") instead of pinning today's value over later edits of config.php.
		$file_cfg = gp_file_config();
		foreach ($changed as $k => $v) {
			if (gp_settings_same($v, gp_effective_value($file_cfg, $k))) { unset($merged[$k]); }
		}
		if (!gp_overlay_write($merged)) {
			return array('ok' => false, 'errors' => array('_write' => 'write_failed'),
				'applied' => array());
		}
	} finally {
		if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
	}

	foreach ($diff as $change) {
		gp_audit_append(array(
			'event' => 'config',
			'actor' => (string)$actor,
			'ip'    => (string)$client_ip,
			'key'   => $change['key'],
			'old'   => $change['old'],
			'new'   => $change['new'],
		));
	}
	return array('ok' => true, 'errors' => array(), 'applied' => $clean);
}

// Remove a key from the overlay, letting guard/config.php show through again.
function gp_config_reset($key, $actor, $client_ip) {
	$current = gp_overlay_current();
	if (!array_key_exists($key, $current)) { return true; }
	$old = $current[$key];
	unset($current[$key]);
	if (!gp_overlay_write($current)) { return false; }
	gp_audit_append(array('event' => 'config_reset', 'actor' => (string)$actor,
		'ip' => (string)$client_ip, 'key' => $key, 'old' => $old, 'new' => null));
	return true;
}

// Atomic write: temp file in the same directory, then rename(). A partially
// written overlay must never be observable by the guard, which reads this file
// on every single request. The previous version is backed up first; when the
// backup fails nothing is written.
function gp_overlay_write(array $flat) {
	try {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		if (defined('JSON_PRETTY_PRINT')) { $flags |= JSON_PRETTY_PRINT; }
		// An empty overlay must still be a JSON object, never [].
		$json = $flat ? json_encode($flat, $flags) : '{}';
		if ($json === false) { return false; }
		// The guard ignores an overlay over 256 KiB as a whole. Writing one would
		// report "saved" and silently switch every panel setting off.
		if (strlen($json) > 200000) { return false; }
		if (!is_writable(dirname(gv_overlay_path()))) { return false; }
		if (!gp_overlay_backup_current()) { return false; }
		return gp_overlay_write_raw($json . "\n");
	} catch (\Throwable $e) {
		return false;
	}
}

// --------------------------------------------------------------------------
// Backups of the overlay
//
// Every write of guard/config.local.json (settings form, reset, file editor)
// first copies the current file into guard/config-backups/. The newest
// GP_BACKUP_KEEP copies are kept. guard/.htaccess denies the whole directory
// to the web, and the supported layout keeps guard/ outside the web root.
// --------------------------------------------------------------------------

define('GP_BACKUP_KEEP', 20);

function gp_backup_dir() {
	return dirname(gv_overlay_path()) . '/config-backups';
}

// Copy the current overlay into the backup directory. True when there was
// nothing to back up. False only when a backup was needed and failed, in
// which case the caller must not overwrite the file.
function gp_overlay_backup_current() {
	$path = gv_overlay_path();
	if (!is_file($path)) { return true; }
	$dir = gp_backup_dir();
	if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
	if (!is_dir($dir) || !is_writable($dir)) { return false; }
	// Microseconds in the name keep the order right when several saves happen
	// within one second; the random part keeps two processes apart.
	$now = microtime(true);
	$name = 'config.local.' . date('Ymd-His', (int)$now) . '-' . sprintf('%06d', (int)(($now - floor($now)) * 1000000))
		. '-' . bin2hex(random_bytes(3)) . '.json';
	if (!@copy($path, $dir . '/' . $name)) { return false; }
	@chmod($dir . '/' . $name, 0640);
	$all = gp_overlay_backups();
	foreach (array_slice($all, GP_BACKUP_KEEP) as $old) { @unlink($dir . '/' . $old['name']); }
	return true;
}

// Backups, newest first: array of array(name, time, size).
function gp_overlay_backups() {
	$out = array();
	foreach ((array)glob(gp_backup_dir() . '/config.local.*.json') as $file) {
		$name = basename($file);
		if (!gp_backup_name_ok($name)) { continue; }
		$out[] = array('name' => $name, 'time' => (int)@filemtime($file), 'size' => (int)@filesize($file));
	}
	usort($out, function ($a, $b) { return strcmp($b['name'], $a['name']); });
	return $out;
}

// Only names this code generates; never a path, never "..".
function gp_backup_name_ok($name) {
	return is_string($name) && preg_match('/^config\.local\.\d{8}-\d{6}-\d{6}-[0-9a-f]{6}\.json$/', $name) === 1;
}

function gp_overlay_backup_read($name) {
	if (!gp_backup_name_ok($name)) { return null; }
	$file = gp_backup_dir() . '/' . $name;
	if (!is_file($file) || filesize($file) > 262144) { return null; }
	$raw = @file_get_contents($file);
	return $raw === false ? null : $raw;
}

// --------------------------------------------------------------------------
// The overlay file editor
//
// The operator may edit guard/config.local.json as text. Nothing is written
// unless the WHOLE text passes: strict JSON, an object, no duplicate keys,
// every key on the whitelist and every value accepted by gv_overlay_validate(),
// the same rule the guard applies on every request. The file stays JSON, so
// this is not a code editor: the panel still never writes PHP.
// --------------------------------------------------------------------------

function gp_overlay_file_raw() {
	$path = gv_overlay_path();
	if (!is_file($path)) { return "{}\n"; }
	$raw = @file_get_contents($path);
	return ($raw === false || $raw === '') ? "{}\n" : $raw;
}

// Strict JSON scan that knows WHERE it failed. json_decode() only says
// "Syntax error"; an operator needs the line and column. Returns
// array('error' => message or '', 'offset' => byte offset of the error,
// 'keys' => array(top-level key => line), 'dupes' => array(key => line)).
function gp_json_scan($text) {
	$st = array('s' => (string)$text, 'i' => 0, 'n' => strlen((string)$text), 'depth' => 0,
		'keys' => array(), 'dupes' => array());
	try {
		gp_json_ws($st);
		if ($st['i'] >= $st['n']) { throw new \RuntimeException('The file is empty. An empty overlay is {}.'); }
		gp_json_value($st);
		gp_json_ws($st);
		if ($st['i'] < $st['n']) { throw new \RuntimeException('Unexpected text after the end of the JSON object.'); }
		return array('error' => '', 'offset' => 0, 'keys' => $st['keys'], 'dupes' => $st['dupes']);
	} catch (\RuntimeException $e) {
		return array('error' => $e->getMessage(), 'offset' => min($st['i'], $st['n']), 'keys' => $st['keys'], 'dupes' => $st['dupes']);
	}
}

function gp_json_ws(array &$st) {
	while ($st['i'] < $st['n'] && strpos(" \t\r\n", $st['s'][$st['i']]) !== false) { $st['i']++; }
}

function gp_json_line(array $st, $offset) {
	return substr_count(substr($st['s'], 0, $offset), "\n") + 1;
}

function gp_json_value(array &$st) {
	if ($st['i'] >= $st['n']) { throw new \RuntimeException('Unexpected end of file: a value is missing.'); }
	$c = $st['s'][$st['i']];
	if ($c === '{') { gp_json_object($st); return; }
	if ($c === '[') { gp_json_array($st); return; }
	if ($c === '"') { gp_json_string($st); return; }
	foreach (array('true', 'false', 'null') as $word) {
		if (substr($st['s'], $st['i'], strlen($word)) === $word) { $st['i'] += strlen($word); return; }
	}
	if (preg_match('/\G-?(0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/', $st['s'], $m, 0, $st['i'])) {
		$st['i'] += strlen($m[0]);
		return;
	}
	if ($c === "'") { throw new \RuntimeException('JSON strings use double quotes ("), not single quotes.'); }
	throw new \RuntimeException('Unexpected character ' . json_encode($c) . ': expected a value (string, number, true, false, null, object or list).');
}

function gp_json_string(array &$st) {
	$start = $st['i'];
	$st['i']++;
	while ($st['i'] < $st['n']) {
		$c = $st['s'][$st['i']];
		if ($c === '"') { $st['i']++; return json_decode(substr($st['s'], $start, $st['i'] - $start)); }
		if ($c === '\\') {
			$next = $st['i'] + 1 < $st['n'] ? $st['s'][$st['i'] + 1] : '';
			if ($next === 'u') {
				if (!preg_match('/\G[0-9a-fA-F]{4}/', $st['s'], $m, 0, $st['i'] + 2)) {
					$st['i']++;
					throw new \RuntimeException('Bad \\u escape: four hex digits expected.');
				}
				$st['i'] += 6;
				continue;
			}
			if ($next === '' || strpos('"\\/bfnrt', $next) === false) {
				$st['i']++;
				throw new \RuntimeException('Bad escape sequence in a string.');
			}
			$st['i'] += 2;
			continue;
		}
		if (ord($c) < 0x20) { throw new \RuntimeException('A string cannot contain a line break or control character; close it with " first.'); }
		$st['i']++;
	}
	$st['i'] = $start;
	throw new \RuntimeException('This string is never closed (missing ").');
}

function gp_json_object(array &$st) {
	$st['depth']++;
	if ($st['depth'] > 32) { throw new \RuntimeException('Nested too deeply.'); }
	$top = $st['depth'] === 1;
	$st['i']++;
	gp_json_ws($st);
	if ($st['i'] < $st['n'] && $st['s'][$st['i']] === '}') { $st['i']++; $st['depth']--; return; }
	while (true) {
		gp_json_ws($st);
		if ($st['i'] >= $st['n'] || $st['s'][$st['i']] !== '"') {
			throw new \RuntimeException(($st['i'] < $st['n'] && $st['s'][$st['i']] === '}')
				? 'Trailing comma before }: remove the last comma.'
				: 'A key in double quotes is expected here.');
		}
		$at = $st['i'];
		$key = gp_json_string($st);
		if ($top) {
			$line = gp_json_line($st, $at);
			if (isset($st['keys'][$key])) { $st['dupes'][$key] = $line; }
			$st['keys'][$key] = $line;
		}
		gp_json_ws($st);
		if ($st['i'] >= $st['n'] || $st['s'][$st['i']] !== ':') { throw new \RuntimeException('A colon (:) is expected after the key.'); }
		$st['i']++;
		gp_json_ws($st);
		gp_json_value($st);
		gp_json_ws($st);
		if ($st['i'] < $st['n'] && $st['s'][$st['i']] === ',') { $st['i']++; continue; }
		if ($st['i'] < $st['n'] && $st['s'][$st['i']] === '}') { $st['i']++; $st['depth']--; return; }
		throw new \RuntimeException('A comma (,) or } is expected here.');
	}
}

function gp_json_array(array &$st) {
	$st['depth']++;
	if ($st['depth'] > 32) { throw new \RuntimeException('Nested too deeply.'); }
	$st['i']++;
	gp_json_ws($st);
	if ($st['i'] < $st['n'] && $st['s'][$st['i']] === ']') { $st['i']++; $st['depth']--; return; }
	while (true) {
		gp_json_ws($st);
		if ($st['i'] < $st['n'] && $st['s'][$st['i']] === ']') { throw new \RuntimeException('Trailing comma before ]: remove the last comma.'); }
		gp_json_value($st);
		gp_json_ws($st);
		if ($st['i'] < $st['n'] && $st['s'][$st['i']] === ',') { $st['i']++; continue; }
		if ($st['i'] < $st['n'] && $st['s'][$st['i']] === ']') { $st['i']++; $st['depth']--; return; }
		throw new \RuntimeException('A comma (,) or ] is expected here.');
	}
}

// Check overlay text. Returns array('ok', 'errors' => list of array(line,
// column, key, message), 'values' => validated flat array).
function gp_overlay_file_check($text) {
	$errors = array();
	$text = (string)$text;
	if (strlen($text) > 200000) {
		return array('ok' => false, 'values' => array(),
			'errors' => array(array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('file_too_large'))));
	}
	if (!preg_match('//u', $text)) {
		return array('ok' => false, 'values' => array(),
			'errors' => array(array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('not_utf8'))));
	}
	$scan = gp_json_scan($text);
	if ($scan['error'] !== '') {
		$before = substr($text, 0, $scan['offset']);
		$nl = strrpos($before, "\n");
		$col = $nl === false ? strlen($before) + 1 : strlen($before) - $nl;
		return array('ok' => false, 'values' => array(), 'errors' => array(array(
			'line' => substr_count($before, "\n") + 1, 'column' => $col, 'key' => '', 'message' => $scan['error'])));
	}
	$data = json_decode($text, true);
	if (!is_array($data) || ($data !== array() && !gv_is_assoc($data)) || ltrim($text)[0] !== '{') {
		return array('ok' => false, 'values' => array(), 'errors' => array(array(
			'line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('not_object'))));
	}
	foreach ($scan['dupes'] as $key => $line) {
		$errors[] = array('line' => $line, 'column' => 1, 'key' => $key, 'message' => gp_overlay_msg('duplicate'));
	}
	$values = array();
	foreach ($data as $key => $value) {
		$key = (string)$key;
		$check = gp_overlay_validate($key, $value);
		if ($check[0]) { $values[$key] = $check[1]; continue; }
		$errors[] = array('line' => isset($scan['keys'][$key]) ? $scan['keys'][$key] : 1, 'column' => 1,
			'key' => $key, 'message' => gp_overlay_msg($check[1], $key));
	}
	usort($errors, function ($a, $b) { return $a['line'] - $b['line']; });
	return array('ok' => !$errors, 'errors' => $errors, 'values' => $values);
}

// Everything Save would refuse, without writing anything: the check of the text, the classifier switch, and a file that changed since the
// editor was opened. Returns check() plus 'changed' (Save would write something) and 'conflict'. The editor asks "save?" only after this.
function gp_overlay_file_precheck($text, $base_hash) {
	$text = str_replace("\r\n", "\n", (string)$text);
	$check = gp_overlay_file_check($text);
	$check['changed'] = false;
	$check['conflict'] = false;
	if ($check['ok'] && gp_clf_switch_refused($check['values'])) {
		$check['ok'] = false;
		$check['errors'][] = array('line' => 1, 'column' => 1, 'key' => 'signals.clf', 'message' => gp_overlay_msg('clf_not_eligible', 'signals.clf'));
	}
	if (!$check['ok']) { return $check; }
	$current_raw = gp_overlay_file_raw();
	if (!hash_equals(hash('sha256', $current_raw), (string)$base_hash)) {
		$check['ok'] = false;
		$check['conflict'] = true;
		$check['errors'][] = array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('conflict'));
		return $check;
	}
	$check['changed'] = rtrim($current_raw) !== rtrim($text);
	return $check;
}

// Validate and save overlay text. $base_hash is the sha256 of the file the
// editor was opened on: when the file changed since (another tab, the
// settings form), nothing is written and the operator is told.
// Returns check() plus 'changed' (bool) and 'conflict' (bool).
function gp_overlay_file_save($text, $base_hash, $actor, $client_ip) {
	$text = str_replace("\r\n", "\n", (string)$text);
	$check = gp_overlay_file_precheck($text, $base_hash);
	$check['changed'] = false;
	if (!$check['ok']) { return $check; }
	$lock = @fopen(gv_overlay_path() . '.lock', 'c');
	if ($lock) { @flock($lock, LOCK_EX); }
	try {
		$current_raw = gp_overlay_file_raw();
		if (!hash_equals(hash('sha256', $current_raw), (string)$base_hash)) {
			$check['ok'] = false;
			$check['conflict'] = true;
			$check['errors'][] = array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('conflict'));
			return $check;
		}
		if (rtrim($current_raw) === rtrim($text)) { return $check; }
		$before = gp_overlay_current();
		if (!gp_overlay_backup_current()) {
			$check['ok'] = false;
			$check['errors'][] = array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('backup_failed'));
			return $check;
		}
		if (!gp_overlay_write_raw(rtrim($text) . "\n")) {
			$check['ok'] = false;
			$check['errors'][] = array('line' => 1, 'column' => 1, 'key' => '', 'message' => gp_overlay_msg('write_failed'));
			return $check;
		}
		$check['changed'] = true;
	} finally {
		if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
	}
	$after = $check['values'];
	foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
		$old = array_key_exists($key, $before) ? $before[$key] : null;
		$new = array_key_exists($key, $after) ? $after[$key] : null;
		if ($old === $new) { continue; }
		gp_audit_append(array('event' => 'config_file', 'actor' => (string)$actor,
			'ip' => (string)$client_ip, 'key' => $key, 'old' => $old, 'new' => $new));
	}
	return $check;
}

// True when $values switch signals.clf ON while it is off now and the live classifier is not eligible (2026.11.44: below the
// identity gates, or trained before them on an ungrouped split). Switching it off, or keeping it as it is, is never refused.
function gp_clf_switch_refused(array $values) {
	if (!array_key_exists('signals.clf', $values) || $values['signals.clf'] !== true) { return false; }
	$cfg = gp_cfg();
	if (!empty($cfg['signals']['clf'])) { return false; }
	if (!function_exists('gp_clf_live_eligible')) { require_once __DIR__ . '/jobs.php'; }
	list($ok, ) = gp_clf_live_eligible();
	return !$ok;
}

// One readable sentence per validation code. $key adds the allowed range or
// values where the whitelist knows them.
// $code may also be array(code, detail): the detail fills the %s of the message (the lines a field could not read, the value now in force).
function gp_overlay_msg($code, $key = '') {
	$detail = null;
	if (is_array($code)) { $detail = (string)($code[1] ?? ''); $code = (string)($code[0] ?? ''); }
	if ($detail !== null) {
		$text = gp_cio_t('verr_' . $code);
		return $text === 'verr_' . $code ? $code . ': ' . $detail : sprintf($text, $detail);
	}
	$rules = gp_overlay_whitelist();
	$spec = ($key !== '' && isset($rules[$key])) ? $rules[$key] : null;
	// A message for this key first (verr_<code>__<key>): an emptied box of a required setting says so (ui-audit F-16).
	$own = $key !== '' ? gp_cio_t('verr_' . $code . '__' . str_replace('.', '_', $key)) : '';
	if ($key !== '' && $own !== 'verr_' . $code . '__' . str_replace('.', '_', $key)) { return $own; }
	if ($code === 'too_many' || $code === 'too_many_values') {
		// The limit the validator applied, from the same whitelist entry: "Too many entries (max 64)."
		list($max, $max_values) = gp_overlay_list_max($key);
		$n = $code === 'too_many' ? $max : $max_values;
		return $n > 0 ? sprintf(gp_cio_t('verr_' . $code), $n) : gp_cio_t('verr_too_many_nolimit');
	}
	$text = gp_cio_t('verr_' . $code);
	if ($text === 'verr_' . $code) { $text = $code; }
	if ($spec !== null && ($spec[0] === 'int' || $spec[0] === 'float') && in_array($code, array('out_of_range', 'not_int', 'not_number'), true)) {
		$text .= ' ' . sprintf(gp_cio_t('verr_range_hint'), $spec[1], $spec[2]);
	}
	if ($spec !== null && $spec[0] === 'enum') {
		$text .= ' ' . sprintf(gp_cio_t('verr_enum_hint'), implode(', ', $spec[1]));
	}
	if ($code === 'clf_not_eligible') {
		if (!function_exists('gp_clf_live_eligible')) { require_once __DIR__ . '/jobs.php'; }
		list(, $why) = gp_clf_live_eligible();
		if ($why) { $text .= ' ' . implode('; ', $why); }
	}
	return $text;
}

// The warnings of one field of the config in force ($key, e.g. cdn_ranges), as gp_alert() notices to show next to it. A warning never blocks a save.
function gp_config_risk_notes($key, $value) {
	$h = '';
	foreach (gv_config_risks(array($key => $value)) as $r) { $h .= gp_alert('warn', gp_t('al_cfg_' . $r[0]) . ': ' . $r[2]); }
	return $h;
}

// The info-level risks (gv_config_risks) of the config in force that belong to one row of Settings ($row: its id, f-challenge-gate_post), as
// gp_alert() notices. This and scripts/config-audit.php are the only places that show them: they are no alerts (gp_health_alerts).
function gp_config_risk_info(array $cfg, $row) {
	$h = '';
	foreach (gv_config_risks($cfg) as $r) {
		if ($r[1] === 'info' && gp_config_risk_anchor($r[0], $r[2]) === $row) { $h .= gp_alert('info', gp_t('al_cfg_' . $r[0])); }
	}
	return $h;
}

// ---- known bots that nothing verifies (2026.12.40)

// The names in known_bots that no check can judge: no reverse-DNS suffix the verifier accepts (analyzer/botverify.py), no network of its own
// (bot_asns), no published range list (bot_ranges). Their verdict stays unknown for ever, and the guard gives an unknown one the pass of a
// bot: whoever writes the name gets it. Pure.
function gp_bots_unverified(array $cfg) {
	$suf = array();
	foreach ((array)($cfg['bot_suffixes'] ?? array()) as $n => $l) {
		foreach ((array)$l as $x) { if (is_string($x) && preg_match('/^\.[a-z0-9-]+(\.[a-z0-9-]+)+$/D', strtolower(trim($x)))) { $suf[strtolower((string)$n)] = true; } }
	}
	$out = array();
	foreach ((array)($cfg['known_bots'] ?? array()) as $b) {
		$b = strtolower((string)$b);
		if ($b !== '' && !isset($suf[$b]) && !gv_bot_asns($cfg, $b) && gv_bot_range_url($cfg, $b) === '') { $out[$b] = true; }
	}
	return array_map('strval', array_keys($out));
}
// The names that $new leaves without a check and the config in force does not: what saving it would open.
function gp_bots_opened(array $new, ?array $now = null) {
	return array_values(array_diff(gp_bots_unverified($new), gp_bots_unverified($now === null ? gp_effective_config() : $now)));
}
function gp_bots_words(array $names) { return implode(', ', array_slice($names, 0, 12)) . (count($names) > 12 ? ', …' : ''); }

// The overlay types that hold a list (one entry per line in Settings), and those that hold a map of lists ("name: value, value").
function gp_overlay_list_types() {
	return array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names', 'params', 'suffixes');
}

// The limits gv_overlay_validate() applies to a list setting: array(the most entries, the most values of one name; 0 for a plain list).
// array(0, 0) for a key that is not a list setting.
function gp_overlay_list_max($key) {
	$rules = gp_overlay_whitelist();
	$spec = isset($rules[$key]) ? $rules[$key] : null;
	if ($spec === null || !in_array($spec[0], gp_overlay_list_types(), true)) { return array(0, 0); }
	return array((int)$spec[1], isset($spec[2]) ? (int)$spec[2] : 0);
}

// gp_t() lives in the front controller; this file is also used without it.
function gp_cio_t($key) {
	return function_exists('gp_t') ? gp_t($key) : $key;
}

// Atomic write of already validated text (see gp_overlay_write()).
function gp_overlay_write_raw($text) {
	try {
		$path = gv_overlay_path();
		$dir = dirname($path);
		if (!is_dir($dir) || !is_writable($dir)) { return false; }
		if (strlen($text) > 200000) { return false; }
		$tmp = $path . '.tmp' . bin2hex(random_bytes(4));
		if (@file_put_contents($tmp, $text, LOCK_EX) === false) {
			@unlink($tmp);
			return false;
		}
		@chmod($tmp, 0640);
		if (!@rename($tmp, $path)) {
			@unlink($tmp);
			return false;
		}
		return true;
	} catch (\Throwable $e) {
		return false;
	}
}


// --------------------------------------------------------------------------
// The Settings form (2026.11.49). It posts every field, plus, per field, the text the page SHOWED when it was opened (orig[key]).
// Only the fields the user changed (posted text reads differently from orig) are saved, so a page opened before somebody else's
// save can no longer write the old values back (F-1). A changed field whose value in force also moved since the page was opened is
// refused, by name, and keeps what the user typed. The view and this reader render and read a field with the same two functions,
// so an untouched field always reads back as untouched.
// --------------------------------------------------------------------------

// The text a field shows for $value: '1' / '0' for a switch, one entry per line for a list, "name: value, value" lines for a map.
function gp_settings_field_text($key, $value) {
	$rules = gp_overlay_whitelist();
	$type = isset($rules[$key]) ? $rules[$key][0] : '';
	if ($type === 'bool') { return !empty($value) ? '1' : '0'; }
	if ($type === 'params' || $type === 'suffixes') {
		$lines = array();
		if (is_array($value)) { foreach ($value as $n => $list) { $lines[] = $n . ': ' . implode(', ', (array)$list); } }
		return implode("\n", $lines);
	}
	if (in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names'), true)) {
		return is_array($value) ? implode("\n", $value) : (is_scalar($value) ? (string)$value : '');
	}
	if (is_bool($value)) { return $value ? '1' : '0'; }
	return is_scalar($value) ? (string)$value : '';
}

// Read one field's text. Returns array(has value, value, bad lines). "has value" is false for an empty number (nothing to save).
// Types are coerced only as far as the form can tell; gv_overlay_validate() decides what is valid.
function gp_settings_parse_field($type, $raw) {
	$raw = (string)$raw;
	switch ($type) {
		case 'bool':
			return array(true, $raw === '1', array());
		case 'int':
			$raw = trim($raw);
			if ($raw === '') { return array(false, null, array()); }
			// A non-numeric string reaches the validator as a string, so it is refused by name, not cast to 0.
			return array(true, preg_match('/^-?\d+$/', $raw) ? (int)$raw : $raw, array());
		case 'float':
			$raw = trim($raw);
			if ($raw === '') { return array(false, null, array()); }
			return array(true, is_numeric($raw) ? (float)$raw : $raw, array());
		case 'paths': case 'exactpaths': case 'bots': case 'cidrs4': case 'routes': case 'regexes': case 'ips': case 'names':
			return array(true, gp_lines_to_list($raw), array());
		case 'params': case 'suffixes':
			$bad = array();
			$map = gp_parse_params($raw, $bad);
			return array(true, $map, $bad);
		default:   // text (inner spaces kept, one line), hppath, lang, enum, host
			return array(true, trim($raw), array());
	}
}

function gp_settings_same($a, $b) {
	return (is_array($a) || is_array($b)) ? $a === $b : gp_value_equal($a, $b);
}

// Read a posted Settings form. Returns:
//   values     key => typed value, for every field to save (with orig: only the changed ones; without orig, an older page: all)
//   conflicts  key => the text of the value now in force, for changed fields whose value moved since the page was opened
//   bad_lines  key => list of array(line number, line) a "name: value, value" box could not read (nothing of that field is saved)
// A field that was not on the form is not in the result, so it stays unchanged. $cfg: the config in force (tests pass their own).
function gp_settings_read_post(array $post, $cfg = null) {
	$fields = isset($post['f']) && is_array($post['f']) ? $post['f'] : array();
	$present = isset($post['present']) && is_array($post['present']) ? $post['present'] : array();
	$orig = isset($post['orig']) && is_array($post['orig']) ? $post['orig'] : array();
	if (!is_array($cfg)) { $cfg = gp_effective_config(); }
	$out = array('values' => array(), 'conflicts' => array(), 'bad_lines' => array(), 'emptied' => array());
	foreach (gp_overlay_whitelist() as $key => $spec) {
		$type = $spec[0];
		if ($type === 'bool') {
			if (!isset($present[$key])) { continue; }
			$raw = !empty($fields[$key]) ? '1' : '0';
		} else {
			if (!isset($fields[$key]) || !is_string($fields[$key])) { continue; }
			$raw = $fields[$key];
		}
		list($has, $value, $bad) = gp_settings_parse_field($type, $raw);
		if ($bad) { $out['bad_lines'][$key] = $bad; continue; }
		if (isset($orig[$key]) && is_string($orig[$key])) {
			list($o_has, $o_value) = gp_settings_parse_field($type, $orig[$key]);
			if ($has === $o_has && (!$has || gp_settings_same($value, $o_value))) { continue; }   // not changed on this page
			if (!$has) { $out['emptied'][] = $key; continue; }                                    // a number field emptied (F-15)
			$now_text = gp_settings_field_text($key, gp_effective_value($cfg, $key));
			list($n_has, $n_value) = gp_settings_parse_field($type, $now_text);
			$moved = !($n_has === $o_has && (!$n_has || gp_settings_same($n_value, $o_value)));
			if ($moved) {
				// Somebody changed it too. The same value on both sides is no conflict (and nothing to write).
				if (!($n_has && gp_settings_same($value, $n_value))) { $out['conflicts'][$key] = $now_text; }
				continue;
			}
		} elseif (!$has) {
			continue;
		}
		$out['values'][$key] = $value;
	}
	return $out;
}

// The fields of a request as typed values (an older page without orig: every field). Kept for callers that only need the values.
function gp_settings_from_request() {
	return gp_settings_read_post($_POST)['values'];
}

// "line 2: bingbot .search.msn.com; line 4: route:" (each line cut to 80 characters).
function gp_settings_bad_lines_text(array $bad) {
	$parts = array();
	foreach ($bad as $b) {
		$line = (string)$b[1];
		if (strlen($line) > 80) { $line = substr($line, 0, 77) . '...'; }
		$parts[] = sprintf(gp_cio_t('set_line_n'), (int)$b[0]) . ': ' . $line;
	}
	return implode('; ', $parts);
}

function gp_lines_to_list($text) {
	$out = array();
	foreach (preg_split('/[\r\n]+/', (string)$text) as $line) {
		$line = trim($line);
		if ($line !== '') { $out[] = $line; }
	}
	return $out;
}

// One "name: value, value" pair per line. A line without a colon, with an empty name or with no value after the colon is not
// silently dropped any more (F-3): it is returned in $bad as array(line number, line), and the caller refuses the field.
function gp_parse_params($text, &$bad = null) {
	$out = array();
	$bad = array();
	foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $i => $line) {
		$line = trim($line);
		if ($line === '') { continue; }
		$colon = strpos($line, ':');
		$name = $colon === false ? '' : trim(substr($line, 0, $colon));
		$list = array();
		if ($colon !== false) {
			foreach (explode(',', substr($line, $colon + 1)) as $value) {
				$value = trim($value);
				if ($value !== '') { $list[] = $value; }
			}
		}
		if ($name === '' || !$list) { $bad[] = array($i + 1, $line); continue; }
		$out[$name] = $list;
	}
	return $out;
}
