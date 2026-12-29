<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// System -> Export -> Queries (2026.12.44): the owner pastes a text with several SQL queries from a reviewer, presses Run and sends back one file.
// docs/09-ADMIN-PANEL.md, "Queries".
//
// NO WEB REQUEST RUNS A QUERY. SQLite cannot be interrupted from PHP, so a query that never ends has to be a process that can be killed. The page
// writes queries-request.json; the worker's cron line (every minute, scripts/analyzer-cron.sh) starts scripts/queries-cron.sh, which runs each
// query in a PHP process of its own under `timeout`, at the lowest priority. That needs no proc_open, on neither side. The page shows
// queries-result.json, which is deleted a day after the run. All files are in the panel's data directory, mode 0600.
//
// What a query can do (gp_q_open): the index is opened read only, then query_only, then an SQLite authorizer that allows SELECT, READ of the
// tables named here, RECURSIVE and the functions listed here. A driver without an authorizer (PDO before PHP 8.5) is refused.
// What leaves the server (gp_q_clean): no secret, phone number or key parameter, whatever the options say.

define('GP_Q_TEXT', 100000);         // bytes of the pasted text
define('GP_Q_MAX', 50);              // queries in one text
define('GP_Q_FILE', 900 * 1024);     // bytes of the file
define('GP_Q_CELL', 20000);          // characters of one cell in the file
define('GP_Q_PAGE_ROWS', 50);        // rows of a query shown on the page (the file has all of them)
define('GP_Q_KEEP', 86400);          // the result is deleted after this many seconds
define('GP_Q_DEAD', 120);            // a run that has said nothing for this long has died (a query may take 60 s)

function gp_q_rows() { return (int)(gp_effective_config()['panel']['query_rows'] ?? 300); }

// ------------------------------------------------------------------ the text

// The queries of a pasted text: list of array(title, sql). They start at lines "-- name: <title>"; a text without such a line is one query.
function gp_q_split($text) {
	$out = array(); $title = ''; $sql = '';
	$add = function () use (&$out, &$title, &$sql) {
		if (gp_q_first_word($sql) !== '' || $title !== '') { $out[] = array('title' => $title !== '' ? $title : 'Query ' . (count($out) + 1), 'sql' => trim($sql)); }
		$sql = '';
	};
	foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
		if (preg_match('/^\s*--\s*name:\s*(.*)$/i', $line, $m)) { $add(); $title = gp_cut(trim($m[1]), 200); $title = $title !== '' ? $title : 'Query ' . (count($out) + 1); continue; }
		if (preg_match('/^\s*```/', $line)) { continue; }             // the fence of a chat message
		$sql .= $line . "\n";
	}
	$add();
	return $out;
}

function gp_q_first_word($sql) {
	$s = ltrim(gp_q_bare($sql));
	return preg_match('/^[A-Za-z]+/', $s, $m) ? strtoupper($m[0]) : ($s === '' ? '' : '?');
}
// The text with every comment as a space and every string or quoted name as "?", in one pass: a quote inside a comment is no string.
function gp_q_bare($sql) {
	$r = preg_replace_callback('/--[^\n]*+|\/\*.*?(?:\*\/|\z)|\'[^\']*+(?:\'\'[^\']*+)*+(?:\'|\z)|"[^"]*+(?:""[^"]*+)*+(?:"|\z)|`[^`]*+(?:``[^`]*+)*+(?:`|\z)|\[[^\]]*+(?:\]|\z)/s',
		function ($m) { return $m[0][0] === '-' || $m[0][0] === '/' ? ' ' : '?'; }, (string)$sql);
	return is_string($r) ? $r : ';?;?';                            // not readable: refused as two statements
}
// Why a query is refused before SQLite sees it, or ''. PHP's drivers run the first statement and say nothing about the rest, so a second one is
// looked for here. REINDEX with nothing to do and VACUUM do not ask the authorizer when they are prepared, so the first word is checked too.
function gp_q_refuse($sql) {
	$w = gp_q_first_word($sql);
	if ($w === '') { return 'There is no SQL under this name.'; }
	if (strpos($sql, "\0") !== false) { return 'The text holds a NUL byte.'; }
	if (preg_match('/;[\s;]*[^\s;]/', gp_q_bare($sql))) { return 'One statement per query: there is another one after ";".'; }
	if (!in_array($w, array('SELECT', 'WITH', 'VALUES'), true)) { return 'Only SELECT is allowed: a query starts with SELECT, WITH or VALUES.'; }
	return '';
}

// ------------------------------------------------------------------ the database a query sees

function gp_q_tables() { return array('requests', 'ips', 'ua', 'paths', 'files', 'meta', 'pending', 'app_marks', 'log', 'panel', 'json_each', 'json_tree', 'sqlite_master', 'sqlite_schema'); }
// Not here: load_extension, randomblob and zeroblob, and hex, unhex, char and unicode, which would show a hidden value in another spelling.
function gp_q_functions() {
	return array_flip(explode(' ', 'since at day page_kind page_key net abs avg ceil ceiling coalesce concat concat_ws count cume_dist date datetime dense_rank exp first_value floor format glob'
		. ' group_concat ifnull iif if instr json -> ->> json_array json_array_length json_error_position json_extract json_group_array json_group_object json_insert json_object'
		. ' json_patch json_pretty json_quote json_remove json_replace json_set json_type json_valid julianday lag last_value lead length like likelihood likely ln log log10 log2 lower ltrim max min mod'
		. ' nth_value ntile nullif octet_length percent_rank pi pow power printf quote rank replace round row_number rtrim sign sqrt strftime string_agg substr substring sum time'
		. ' timediff total trim trunc typeof unixepoch unlikely upper sqlite_version'));
}

// 'sqlite3', 'pdo' (PHP 8.5) or '' : the driver that has an authorizer. GV_LOGINDEX_DRIVER narrows it, as for the index.
function gp_q_driver() {
	$want = strtolower(trim((string)getenv('GV_LOGINDEX_DRIVER')));
	if ($want !== 'pdo' && $want !== 'none' && class_exists('SQLite3', false) && method_exists('SQLite3', 'setAuthorizer')) { return 'sqlite3'; }
	if ($want !== 'sqlite3' && $want !== 'none' && class_exists('Pdo\\Sqlite', false) && method_exists('Pdo\\Sqlite', 'setAuthorizer')) { return 'pdo'; }
	return '';
}

// The columns of requests that an index of an older version may not have yet.
function gp_q_log_sql($db) {
	$c = array();
	foreach (array('aj', 'cap', 'cty', 'cfb', 'ct', 'tt', 'bp', 'app', 'hst') as $k) { $c[] = (gp_lx_has($db, $k) ? 'r.' : 'NULL AS ') . $k; }
	return "CREATE TEMP VIEW log AS SELECT r.id, r.ts, i.ip, r.dev, u.ua, r.m, p.p, r.q, r.act, trim(replace(r.rs, CAST(x'1f' AS TEXT), ' ')) AS rs, r.sc, r.esc, r.st, r.cc, r.asn, r.tok, r.botv, r.ovr, r.sh, r.hold, r.tl, "
		. implode(', ', $c) . ', r.rid, r.ip_id, r.ua_id, r.path_id FROM requests r LEFT JOIN ips i ON i.ip_id = r.ip_id LEFT JOIN ua u ON u.ua_id = r.ua_id LEFT JOIN paths p ON p.path_id = r.path_id';
}

// The connection of one query: read only, its functions, the TEMP view and table (they live in this connection only), limits, query_only, and
// last the authorizer. $panel: name => JSON text. $denied: what the authorizer refused, for the message.
function gp_q_open($path, array $panel, &$denied) {
	$kind = gp_q_driver();
	if ($kind === '') { throw new RuntimeException(gp_t('q_no_auth')); }
	$db = new GpLxDb();
	$db->kind = $kind; $db->path = $path; $db->ro = true;
	if ($kind === 'pdo') {
		$cl = 'Pdo\\Sqlite';
		$db->h = new $cl('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, constant($cl . '::ATTR_OPEN_FLAGS') => constant($cl . '::OPEN_READONLY')));
	} else {
		$db->h = new SQLite3($path, SQLITE3_OPEN_READONLY);
		$db->h->enableExceptions(true);
	}
	// A big sort goes to a temporary file (scripts/queries-cron.sh limits its size), and SQLite's own memory has an end.
	foreach (array('busy_timeout=3000', 'cache_size=-16384', 'temp_store=FILE', 'hard_heap_limit=268435456') as $p) { $db->sql('PRAGMA ' . $p); }
	foreach (gp_q_udf() as $name => $f) { $db->h->createFunction($name, $f[1], $f[0], $kind === 'pdo' ? constant('Pdo\\Sqlite::DETERMINISTIC') : SQLITE3_DETERMINISTIC); }
	$db->sql(gp_q_log_sql($db));
	$db->sql('CREATE TEMP TABLE panel (name TEXT PRIMARY KEY, json TEXT)');
	foreach ($panel as $name => $json) { $db->run('INSERT INTO panel VALUES (?, ?)', array((string)$name, $json)); }
	$db->sql('PRAGMA query_only=1');
	$tables = array_flip(gp_q_tables());
	$fns = gp_q_functions();
	$denied = '';
	$db->h->setAuthorizer(function ($action, $a = null, $b = null) use ($tables, $fns, &$denied) {
		// SQLite's codes: 21 SELECT, 33 RECURSIVE, 31 FUNCTION (name in $b), 20 READ (table, column). Reading no column in particular, as count(*)
		// does, names a CTE too, so there only SQLite's own virtual tables are refused.
		if ($action === 21 || $action === 33) { return 0; }
		if ($action === 31) { if (isset($fns[strtolower((string)$b)])) { return 0; } $denied = 'the function ' . $b . '()'; return 1; }
		if ($action === 20) {
			$t = strtolower((string)$a);
			if (isset($tables[$t]) || ((string)$b === '' && !preg_match('/^(pragma_|sqlite_|dbstat|fts|rtree|bytecode|tables_used|generate_series)/', $t))) { return 0; }
			$denied = 'the table ' . $a;
			return 1;
		}
		if ($denied === '') { $denied = 'anything but SELECT'; }
		return 1;
	});
	return $db;
}

// The functions of a query: name => array(number of arguments, callable). They must never throw.
function gp_q_udf() {
	$sec = function ($t) { $t = (float)$t; return $t > 1e14 ? $t / GP_LX_ID_MUL / 1000 : ($t > 1e11 ? $t / 1000 : $t); };     // an id, milliseconds or seconds
	$fmt = function ($f) use ($sec) { return function ($t) use ($sec, $f) { return is_numeric($t) && $t > 0 ? date($f, (int)$sec($t)) : null; }; };
	$page = function ($i) { return function ($p, $q) use ($i) { $r = gp_al_row(array('p' => (string)$p, 'q' => (string)$q)); return $r[0] === '' ? null : $r[$i]; }; };
	$now = microtime(true);
	return array(
		'since' => array(1, function ($days) use ($now) { return is_numeric($days) ? (int)(max(0, min($now, $now - (float)$days * 86400)) * 1000) * GP_LX_ID_MUL : null; }),
		'at' => array(1, $fmt('Y-m-d H:i:s')), 'day' => array(1, $fmt('Y-m-d')),
		'page_kind' => array(2, $page(0)), 'page_key' => array(2, $page(1)),
		'net' => array(1, function ($asn) { return (int)$asn > 0 ? gp_asn_info($asn)[0] : null; }),
	);
}

// ------------------------------------------------------------------ the table "panel"

// name => what it holds (shown in the schema) and how it is read. Only what the panel has stored already: nothing is counted here.
function gp_q_panel_defs() {
	$hin = null;
	$h = function () use (&$hin) { return $hin === null ? ($hin = gp_health_inputs()) : $hin; };
	$sys = null;
	$system = function () use (&$sys, $h) { return $sys === null ? ($sys = gp_export_system($h(), time(), 'admin')) : $sys; };
	return array(
		'autopilot' => array('Autopilot: mode, active (key => action in force: d, kind, act, who, g (ua, asn, cc), why, made, until, hits, shown, solved), ended (list, with end, reason, ended), left, people', function () { return gp_ap_state(); }),
		'autopilot_preview' => array('What Autopilot would have done: items (from, to, n, stats), days', function () { return gp_ap_preview(); }),
		'allowance' => array('Reading allowance: mode, limits, people, active (clients asked or stopped in 24 h: dev, ip, ua, asn, product, listing, asked, solved, stop, watch), days (Ymd => preview of that day: items ...), scripts, methods, free',
			function () { $s = gp_al_state(); unset($s['watch']); return array('mode' => gp_al_mode()) + $s; }),
		'price_watchers' => array('Client id => same (products opened again), days (Ymd => [same, all]), dev, ip, ua, asn, last', function () { return gp_al_state()['watch']; }),
		'groups' => array('One browser on one network in 24 h: at, groups (list: ua, asn, cc, n (page views), ips, sus (suspicious), days (page views a day before), growth ...)', function () { $g = (array)gp_derived_read('groups'); unset($g['wrong']); return $g; }),
		'blocked_customers' => array('What stopped possible customers in 24 h: rule:<id>, list:<id>, limit:<name> or score => n, visitors, confirmed, paid, ips, basket, checkout, rows', function () { return (array)(gp_derived_read('groups')['wrong'] ?? array()); }),
		'cases' => array('The open alerts of the Overview: id, kind, tone, title, text, when', function () {
			return array_map(function ($c) { return array_intersect_key($c, array_flip(array('id', 'kind', 'tone', 'title', 'text', 'when'))); }, array_values(gp_cases_now('admin')));
		}),
		'rules' => array('rules: the access rules with their hits', function () use ($h) { return gp_export_rules((array)$h()['snapshot']); }),
		'ip_lists' => array('lists: the IP lists with type, mode, entry_count, hits (not the entries)', function () use ($h) {
			$l = gp_export_iplists((array)$h()['snapshot']);
			foreach ($l['lists'] as $k => $x) { unset($l['lists'][$k]['entries'], $l['lists'][$k]['entries_note']); }
			return $l;
		}),
		'feeds' => array('The IP list feeds: schedule, last run, result', function () { return gp_export_feeds(); }),
		'settings' => array('Setting name => value, source (default, config_file, panel)', function () { return gp_export_settings_values(); }),
		'jobs' => array('Background job => state, last_success, last_failure, failures, last_error', function () use ($system) { return $system()['jobs']; }),
		'health' => array('Queue, Redis, guard errors, log storage, GeoIP, permissions, PHP, alerts', function () use ($system) { return array_diff_key($system(), array('jobs' => 1)); }),
		'captcha' => array('CAPTCHA types over 7 days: stats.types (type => shown, solved, failed, fb, fb_ok, sec), stats.rules, items (solved one and carried on)', function () { return (array)gp_ct_counted(); }),
		'app_check' => array('The JS challenge inside Android apps, 7 days: apps (app, asked, js (script started), nojs, passed, never), total, arms (200 and 503 => asked, passed), scanners (left out), mixed', function () { return (array)gp_ac_counted(); }),
		'payment_marks' => array('Confirmed payments of 30 days, without the order: ts, who (browser, server, staff), ip, ua, dev', function () {
			$out = array();
			foreach ((array)(gp_derived_read('marks')['files'] ?? array()) as $f) { foreach ((array)($f['marks'] ?? array()) as $m) { $out[] = array_intersect_key((array)$m, array_flip(array('ts', 'who', 'ip', 'ua', 'dev'))); } }
			return $out;
		}),
		'audit' => array('The last 500 audit entries, newest first: ts, event, actor, ip, key, old, new', function () { return gp_audit_read(500); }),
	);
}

// name => JSON text, cleaned BEFORE a query can see it: a secret or phone number cannot be taken out in pieces.
function gp_q_panel_rows() {
	$needles = gp_export_needles(gp_export_secret_values());
	$out = array();
	foreach (gp_q_panel_defs() as $name => $d) {
		try { $v = $d[1](); } catch (\Throwable $e) { $v = array('error' => get_class($e) . ': ' . $e->getMessage()); }
		$out[$name] = (string)json_encode(gp_q_hide_doc(gp_export_scrub($v, $needles)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
	}
	return $out;
}

// ------------------------------------------------------------------ privacy

// Iranian mobile numbers (0912..., +98 912 ..., 912...; also in Persian or Arabic digits, plain or URL-encoded) and the values of token, key and
// authority parameters (also URL-encoded, or as a JSON field). A run of 20 or more hex characters is an id, not a number.
function gp_q_hide($s) {
	$s = (string)$s;
	if (!preg_match('/[0-9%=:]|[\xD9\xDB]/', $s)) { return $s; }
	if (!preg_match('//u', $s)) { $s = (string)json_decode((string)json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE)); }
	// Every parameter whose name ENDS in one of these words, wherever it stands; the pattern '%token=%' of a query's own text stays.
	$s = (string)preg_replace('/((?:token|key|authority|secret|passwd|password|signature|session(?:id)?)(?:\]|%5D)?(?:=|%3D))(?!\[redacted\]|%[\'"])(?:(?!%26)[^&\s"\'#)])+/iu', '$1' . GP_EXPORT_REDACTED, $s);
	$s = (string)preg_replace('/("(?:token|authority|secret|password|api_?key|access_?token)"\s*:\s*")(?!\[redacted\])[^"]+/iu', '$1' . GP_EXPORT_REDACTED, $s);
	$s = (string)preg_replace('/\bA0{6,}[0-9A-Za-z]{20,}\b/', GP_EXPORT_REDACTED, $s);                     // a Zarinpal Authority on its own
	$d = '(?:[0-9\x{06F0}-\x{06F9}\x{0660}-\x{0669}]|%DB%B[0-9]|%D9%A[0-9])';
	$nine = '(?:[9\x{06F9}\x{0669}]|%DB%B9|%D9%A9)'; $eight = '(?:[8\x{06F8}\x{0668}]|%DB%B8|%D9%A8)'; $zero = '(?:[0\x{06F0}\x{0660}]|%DB%B0|%D9%A0)';
	$sep = '(?:[ +-]|%20)?';
	return (string)preg_replace('/(?<![0-9a-z])[0-9a-f]{20,}(?![0-9a-z])(*SKIP)(*F)|(?:(?<=%[0-9A-F]{2})|(?<![0-9\x{06F0}-\x{06F9}\x{0660}-\x{0669}])(?<![0-9]\.))'
		. '(?:(?:(?:\+|%2B|' . $zero . $zero . ')?' . $nine . $eight . $sep . '|' . $zero . $sep . ')' . $zero . '?' . $nine . $d . '{2}' . $sep . $d . '{3}' . $sep . $d . '{2}' . $sep . $d . '{2}|' . $nine . $d . '{9})'
		. '(?![0-9\x{06F0}-\x{06F9}\x{0660}-\x{0669}]|%DB%B[0-9]|%D9%A[0-9])/iu', '[phone]', $s);
}
function gp_q_hide_doc($v) {
	if (is_string($v)) { return gp_q_hide($v); }
	if (!is_array($v)) { return $v; }
	$out = array();
	foreach ($v as $k => $x) {
		$secret = is_string($x) && $x !== '' && preg_match('/^(token|authority|secret|password|api_?key|access_?token)$/i', (string)$k);
		$out[is_string($k) ? gp_q_hide($k) : $k] = $secret ? GP_EXPORT_REDACTED : gp_q_hide_doc($x);
	}
	return $out;
}

// The option "Mask IP addresses and device ids", by the text itself: a query can give a column any name. A User-Agent keeps its version numbers.
function gp_q_mask($s) {
	if (preg_match('/^(?:4[0-9a-f]{8}|6[0-9a-f]{32})$/D', $s)) { return substr($s, 0, 5) . '…'; }              // ips.ipx, an address in hex
	if (filter_var(strtok($s, '/'), FILTER_VALIDATE_IP) !== false) { return gp_export_mask_addr($s); }
	return (string)preg_replace_callback('/(?<![0-9a-z])b?[0-9a-f]{20,24}(?![0-9a-z])/', function ($m) { return gp_export_mask_dev($m[0]); }, gp_export_mask_text($s));
}

// Rows of cells (or any list of texts) as they may leave the server.
function gp_q_clean(array $doc, array $needles, $mask) {
	$walk = function ($v) use (&$walk, $mask) {
		if (is_array($v)) { return array_map($walk, $v); }
		if (!is_string($v)) { return $v; }
		$v = gp_q_hide($v);
		return $mask ? gp_q_mask($v) : $v;
	};
	return $walk(gp_export_scrub($doc, $needles));
}

// ------------------------------------------------------------------ the run (scripts/queries.php; never a web request)

function gp_q_json($path) { clearstatcache(true, $path); return is_file($path) ? json_decode((string)@file_get_contents($path), true) : null; }
function gp_q_path($what) { return gv_panel_data_path('queries-' . $what . '.json'); }
function gp_q_result() { $r = gp_q_json(gp_q_path('result')); return is_array($r) && isset($r['state']) ? $r : null; }
function gp_q_save(array $r) { $r['beat'] = time(); return gp_derived_write('queries-result', $r); }

// Every minute, by the worker: delete an old result, close a run that died, take a new request. Returns the number of queries to run.
function gp_q_take($timeout_ok = true) {
	$now = time();
	$old = gp_q_result();
	if ($old !== null && $old['state'] === 'running') {
		if ($now - (int)$old['beat'] < GP_Q_DEAD) { return 0; }
		gp_q_finish('q_died');
	} elseif ($old !== null && $now - (int)$old['beat'] > GP_Q_KEEP) { @unlink(gp_q_path('result')); }
	$req = gp_q_path('request');
	if (!is_file($req) || !@rename($req, $req . '.taken')) { return 0; }
	$r = gp_q_json($req . '.taken');
	@unlink($req . '.taken');
	if (!is_array($r)) { return 0; }
	$list = gp_q_split($r['text']);
	$r = array('state' => 'running', 'started' => $now, 'n' => count($list), 'at_query' => 0, 'error' => '', 'version' => trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')), 'rows' => gp_q_rows(), 'results' => array()) + $r;
	$lx = gp_lx_state(true);
	$err = !$timeout_ok ? 'q_no_timeout' : (gp_q_driver() === '' ? 'q_no_auth' : ($lx['mode'] !== 'index' ? 'q_no_index' : ''));
	if ($err !== '') { $r['state'] = 'done'; $r['error'] = $err; gp_q_save($r); return 0; }
	$r['days'] = array((string)$lx['db']->val('SELECT MIN(day) FROM files WHERE rows > 0'), (string)$lx['db']->val('SELECT MAX(day) FROM files WHERE rows > 0'));
	if (!gp_q_save($r)) { throw new RuntimeException('cannot write ' . gp_q_path('result')); }
	if (!gp_derived_write('queries-panel', gp_q_panel_rows())) { throw new RuntimeException('cannot write ' . gp_q_path('panel')); }
	return count($list);
}

// Query number $i (from 1) of the run.
function gp_q_run_one($i) {
	$r = gp_q_result();
	if ($r === null) { return; }
	$r['at_query'] = $i;
	gp_q_save($r);
	$list = gp_q_split($r['text']);
	$one = $list[$i - 1];
	$needles = gp_export_needles(gp_export_secret_values());
	$out = array('cols' => array(), 'rows' => array(), 'ms' => 0, 'error' => gp_q_refuse($one['sql']), 'cut' => array());
	$t0 = microtime(true);
	if ($out['error'] === '') {
		$denied = '';
		try {
			$db = gp_q_open(gp_lx_db_path(), (array)gp_q_json(gp_q_path('panel')), $denied);
			// What is left of the file; a query that is not the last one takes half of it at most, so that the next ones have room.
			$left = GP_Q_FILE - 4096 - strlen($r['text']) - 400 * count($list) - array_sum(array_column($r['results'], 'bytes'));
			$room = max(0, $i < count($list) ? intdiv($left, 2) : $left);
			$bytes = 0; $long = 0;
			$out['cols'] = $db->read_only_rows($one['sql'], function (array $row) use (&$out, &$bytes, &$long, $r, $room, $needles) {
				if (count($out['rows']) >= $r['rows']) { $out['cut'][] = sprintf(gp_t('q_cut_rows'), gp_num($r['rows'])); return false; }
				foreach ($row as $k => $v) {
					$row[$k] = $v === null ? null : (is_float($v) ? (string)json_encode($v) : (string)$v);
					if (strlen((string)$row[$k]) > 4 * GP_Q_CELL) { $row[$k] = substr($row[$k], 0, 4 * GP_Q_CELL + 200); }        // cleaned with what follows the cut
				}
				$row = gp_q_clean($row, $needles, !empty($r['mask']));
				foreach ($row as $k => $v) { if ($v !== null && mb_strlen($v, 'UTF-8') > GP_Q_CELL) { $row[$k] = mb_substr($v, 0, GP_Q_CELL, 'UTF-8') . '… [cut]'; $long++; } }
				$n = strlen(gp_q_line($row));
				if ($bytes + $n > $room) { $out['cut'][] = sprintf(gp_t('q_cut_file'), gp_num(count($out['rows'])), gp_num(intdiv(GP_Q_FILE, 1024))); return false; }
				$bytes += $n;
				$out['rows'][] = $row;
				return true;
			});
			if ($long) { $out['cut'][] = sprintf(gp_t('q_cut_cell'), gp_num($long), gp_num(GP_Q_CELL)); }
			$out['cols'] = gp_q_clean($out['cols'], $needles, !empty($r['mask']));
			$out['bytes'] = $bytes + strlen(gp_q_line($out['cols']));
		} catch (\Throwable $e) {
			$m = preg_replace('/^Unable to \w+ statement: (?:\d+, )?|^SQLSTATE\[\w+\]: [^:]+: \d+ /', '', $e->getMessage());
			$out = array('cols' => array(), 'rows' => array(), 'error' => $denied !== '' ? 'Not allowed: ' . $denied . '. ' . $m : $m) + $out;
		}
	}
	$out['ms'] = (int)round((microtime(true) - $t0) * 1000);
	$out['error'] = gp_cut(gp_q_clean(array($out['error']), $needles, !empty($r['mask']))[0], 1000);
	$r['results'][$i] = $out;
	gp_q_save($r);
}

// A query whose process was stopped or died, and the ones the run had no time for ($code 'late': this one and all after it).
function gp_q_stopped($i, $code, $seconds) {
	$r = gp_q_result();
	if ($r === null) { return; }
	foreach ($code === 'late' ? range($i, max($i, (int)$r['n'])) : array($i) as $k) {
		$r['results'][$k] = array('cols' => array(), 'rows' => array(), 'ms' => $code === 'late' ? 0 : 1000 * (int)$seconds, 'cut' => array(),
			'error' => $code === 'late' ? gp_t('q_late') : (in_array($code, array('124', '137'), true) ? sprintf(gp_t('q_stopped'), gp_num($seconds)) : gp_t('q_crashed')));
	}
	gp_q_save($r);
}

function gp_q_finish($error = '') {
	@unlink(gp_q_path('panel'));
	$r = gp_q_result();
	if ($r === null || $r['state'] !== 'running') { return; }
	$r['state'] = 'done'; $r['finished'] = time();
	if ($error !== '') { $r['error'] = $error; }
	gp_q_save($r);
}

// ------------------------------------------------------------------ the file

function gp_q_line(array $cells) {
	return implode("\t", array_map(function ($c) { return $c === null ? 'NULL' : strtr((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $c), array("\t" => ' ', "\r" => '', "\n" => '\n')); }, $cells)) . "\n";
}

// One line about a result: rows, time, what was cut or went wrong.
function gp_q_note(?array $x) {
	if ($x === null) { return gp_t('q_not_run'); }
	if ($x['error'] !== '') { return gp_t('q_error') . ' ' . $x['error']; }
	return trim(sprintf(gp_t('q_ok'), gp_plural(count($x['rows']), 'row'), gp_num($x['ms'])) . ' ' . implode(' ', $x['cut']));
}

function gp_q_file(array $r) {
	$body = ''; $cut = array(); $bad = array();
	$list = gp_q_clean(gp_q_split($r['text']), gp_export_needles(gp_export_secret_values()), !empty($r['mask']));
	foreach ($list as $k => $one) {
		$x = $r['results'][$k + 1] ?? null;
		if ($x === null || $x['error'] !== '') { $bad[] = $k + 1; } elseif ($x['cut']) { $cut[] = $k + 1; }
		$body .= "\n======== " . ($k + 1) . ' of ' . count($list) . ': ' . $one['title'] . "\n" . $one['sql'] . "\n-------- " . gp_q_note($x) . "\n";
		if ($x !== null && $x['cols']) { $body .= gp_q_line($x['cols']); foreach ($x['rows'] as $row) { $body .= gp_q_line($row); } }
	}
	$head = 'Bot Guard ' . $r['version'] . ', queries run ' . date('Y-m-d H:i:s P', (int)$r['started']) . "\n"
		. 'Index: days ' . implode(' to ', (array)($r['days'] ?? array('?'))) . '. At most ' . $r['rows'] . ' rows per query. Cells are separated by tabs; NULL is no value.' . "\n"
		. 'IP addresses and device ids: ' . (!empty($r['mask']) ? 'masked' : 'shown') . '. Secrets, mobile numbers ([phone]) and token, key and authority parameters ([redacted]) are always hidden.' . "\n"
		. ($r['error'] !== '' ? 'The run: ' . gp_t($r['error']) . "\n" : '')
		. 'Cut: ' . ($cut ? 'queries ' . implode(', ', $cut) : 'nothing') . '. Without a result: ' . ($bad ? 'queries ' . implode(', ', $bad) : 'none') . ".\n";
	$out = $head . $body;
	if (strlen($out) > GP_Q_FILE) { $out = mb_strcut($out, 0, GP_Q_FILE - 200, 'UTF-8') . "\n[The file ends here: it had reached " . intdiv(GP_Q_FILE, 1024) . " KB.]\n"; }
	return $out;
}

// ------------------------------------------------------------------ the page

// array(state ('' | waiting | running | done), the result or the waiting request).
function gp_q_state() {
	$q = gp_q_json(gp_q_path('request'));
	if (is_array($q)) { return array('waiting', $q + array('results' => array(), 'error' => '')); }
	$r = gp_q_result();
	if ($r === null) { return array('', null); }
	if ($r['state'] === 'running' && time() - (int)$r['beat'] >= GP_Q_DEAD) { $r['error'] = 'q_died'; return array('done', $r); }
	return array($r['state'], $r);
}

function gp_q_daily() { return (string)@file_get_contents(dirname(__DIR__) . '/scripts/daily-report.sql.txt'); }

// The POST handler of the section (index.php has checked the role and the CSRF token). Returns array(ok, message), or sends the file.
function gp_q_post(array $post, $actor, $ip) {
	$do = is_string($post['q_do'] ?? null) ? $post['q_do'] : '';
	list($state, $r) = gp_q_state();
	if ($do === 'download') {
		if ($state !== 'done') { return array(false, gp_t('q_nothing')); }
		$txt = gp_q_file($r);
		header('Content-Type: text/plain; charset=utf-8');
		header('Content-Disposition: attachment; filename="bot-guard-queries-' . date('Ymd-Hi', (int)$r['started']) . '.txt"');
		header('Content-Length: ' . strlen($txt));
		gp_hardening_headers();
		echo $txt;
		exit;
	}
	if ($do !== 'run' && $do !== 'daily') { return array(false, gp_t('err_generic')); }
	if ($state === 'running') { return array(false, gp_t('q_busy')); }
	$text = $do === 'daily' ? gp_q_daily() : (is_string($post['q_text'] ?? null) ? $post['q_text'] : '');
	$list = gp_q_split($text);
	if (!$list) { return array(false, gp_t('q_empty')); }
	if (strlen($text) > GP_Q_TEXT || count($list) > GP_Q_MAX) { return array(false, sprintf(gp_t('q_too_long'), gp_num(GP_Q_MAX), gp_num(GP_Q_TEXT / 1000))); }
	$mask = !empty($post['q_mask']);
	if (!gp_derived_write('queries-request', array('text' => $text, 'daily' => $do === 'daily', 'mask' => $mask, 'by' => (string)$actor, 'at' => time()))) { return array(false, gp_t('write_failed')); }
	gp_audit_append(array('event' => 'queries_run', 'actor' => (string)$actor, 'ip' => (string)$ip, 'key' => $do === 'daily' ? 'Daily report' : 'Queries', 'old' => null,
		'new' => array('queries' => count($list), 'titles' => gp_cut(implode('; ', array_column($list, 'title')), 500), 'masked' => $mask ? 'yes' : 'no', 'sha1' => sha1($text))));
	return array(true, gp_t('q_asked'));
}

// The text of "Copy the schema": what a reviewer needs to write queries for this install.
function gp_q_schema() {
	$lx = gp_lx_state();
	$l = array('Bot Guard ' . trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')) . ': the database for "Queries" (SQLite ' . ($lx['sqlite'] !== '' ? $lx['sqlite'] : '?') . ', read only)');
	$n = array();
	if ($lx['mode'] === 'index') {
		$db = $lx['db'];
		$f = $db->one('SELECT MIN(day) AS a, MAX(day) AS b, SUM(rows) AS n FROM files WHERE rows > 0');
		$n = array('requests' => (int)$f['n'], 'log' => (int)$f['n'], 'panel' => count(gp_q_panel_defs()));
		foreach (array_merge(array('ips', 'ua', 'paths', 'files', 'meta', 'pending'), gp_ac_ready($db) ? array('app_marks') : array()) as $t) { $n[$t] = (int)$db->val('SELECT COUNT(*) FROM ' . $t); }
		$l[] = 'Days: ' . $f['a'] . ' to ' . $f['b'] . ' (time zone ' . date_default_timezone_get() . ', ' . date('P') . ')';
	} else { $l[] = gp_t('q_no_index'); }
	$t = function ($name) use ($n) { return $name . (isset($n[$name]) ? ' (' . number_format($n[$name]) . ' rows)' : ''); };
	array_push($l, '', 'How to write the text: a line "-- name: <title>" before each query, one SELECT per query. 60 s per query, 5 min in all, ' . gp_q_rows() . ' rows per query, 900 KB in all.',
		'Always limit the time: WHERE id >= since(1). ORDER BY id is the order of time.', '',
		'TABLES',
		$t('log') . ': one row per request: the view to use. It joins requests, ips, ua and paths.',
		'  id = time in ms * 1024 + n (primary key); ts = time in ms; ip, dev (device id from the cookie), ua, m (method), p (path), q (query string, cut), rid (request id)',
		'  act = what the guard did: allow, allow_bot, allow_preview, allow_override, exempt, challenge, 403, 429, token_issued, nonce_bad ...; sh = 1: only logged, not done (monitor mode)',
		'  rs = reason codes with spaces between them (RULE:<id>, IPL_BLOCK:<id>, READ_ASK, READ_STOP, DEV_DAY ...); sc = risk score 0-100; esc = score after escalation; st = HTTP status',
		'  cc = country; asn = network; tok = token: v valid, m missing, others not valid; tl = c: the token came from a CAPTCHA; botv = crawler: ok, bad, unknown; ovr = override; hold = holdout group',
		'  aj = 1: loaded by a script; bp = product number put in the basket',
		'  app = the Android app the page was opened in (X-Requested-With, anybody can send any name); hst = HTTP status of the JS challenge or CAPTCHA page sent to a page view in an app: 200 or 503',
		'  cap = CAPTCHA: show, esc, later, ok, wrong, fail, inv; cty = its type; cfb = shown in its place; ct = seconds to solve; tt = types the pass holds; ip_id, ua_id, path_id',
		$t('requests') . ': the same rows with ip_id, ua_id, path_id instead of the texts, and file_id, off (place in the day file)',
		$t('ips') . ': ip_id, ip, ipx (hex, for ranges); ' . $t('ua') . ': ua_id, ua; ' . $t('paths') . ': path_id, p',
		$t('files') . ': file_id, day (Ymd), name, rows, bad, min_id, max_id, done; ' . $t('meta') . ': k, v; ' . $t('pending') . ': rid, id, file_id (no HTTP status yet)',
		$t('app_marks') . ': how far such a page got, no requests: act = app_js (its script started) or app_nojs (<noscript> was used), of = the rid of the page in log, ts, app, file_id, off',
		$t('panel') . ': name, json: one row per name. Read it with json_extract(json, \'$.x\') and json_each(panel.json, \'$.x\'):');
	foreach (gp_q_panel_defs() as $name => $d) { $l[] = '  ' . $name . ': ' . $d[0]; }
	array_push($l, '', 'FUNCTIONS (and the usual ones of SQLite, window and JSON functions; not hex, char, unicode)',
		'  since(days): the smallest id of the last <days> days, for id >= since(7)', '  at(t), day(t): "2026-12-29 14:05:00", "2026-12-29" from an id, ms or seconds, in the time zone above',
		'  page_kind(p, q): product, listing or NULL; page_key(p, q): a number, the same for every spelling of one page', '  net(asn): the name of the network',
		'', 'EXAMPLE', '-- name: Busiest IP addresses of today', 'SELECT ip, net(asn) AS network, count(*) AS n FROM log WHERE id >= since(1) GROUP BY ip ORDER BY n DESC LIMIT 20;');
	return implode("\n", $l) . "\n";
}
