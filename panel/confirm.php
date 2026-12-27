<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Confirmed customers (2026.12.33): the marks of gv_confirm_customer() (guard/confirm.php), read from the daily logs.
//
// The marks are a handful of lines among millions, so they are kept in marks.json (panel data): per day file its size and time, the byte
// it was read to and the marks found. A day is read again only when its file changed, and a plain file only from where it was left.
//
// WHICH VISITOR a browser mark is (analyzer/confirm.py has the same rule, scripts/panel-selftest.php and analyzer/selftest.py the same
// cases): the holder of the mark's device id; the same address and User-Agent on requests WITHOUT a device id, within GP_MARKS_WINDOW of
// the mark; and a mark without a device id also takes the device id that address and User-Agent used in the GP_MARKS_BEFORE before it,
// when there is exactly one. Two different device ids are never joined. Server and staff marks name no visitor.

define('GP_MARKS_DAYS', 30);             // how far back a confirmation is remembered
define('GP_MARKS_PER_DAY', 5000);        // marks kept per day file (the newest)
define('GP_MARKS_WINDOW', 86400);        // analyzer/confirm.py ADDRESS_WINDOW_S
define('GP_MARKS_BEFORE', 3600);         // analyzer/confirm.py BEFORE_S

// One log line as a mark: array(ts, of, who, ip, ua, dev), or null for any other line.
function gp_mark_parse($line) {
	$r = json_decode((string)$line, true);
	if (!is_array($r) || ($r['o'] ?? null) !== 1 || ($r['paid'] ?? null) !== 1) { return null; }
	$who = (string)($r['who'] ?? '');
	$ts = isset($r['ts']) && is_numeric($r['ts']) ? (float)$r['ts'] : 0.0;
	if (($who !== 'browser' && $who !== 'server' && $who !== 'staff') || $ts <= 0) { return null; }
	$s = function ($k) use ($r) { return isset($r[$k]) && is_string($r[$k]) ? $r[$k] : ''; };
	return array('ts' => $ts, 'of' => $s('of'), 'who' => $who, 'ip' => $s('ip'), 'ua' => $s('ua'), 'dev' => $s('dev'));
}

// The marks of one log file from byte $off of its (uncompressed) text: array(marks, the byte after the last complete line).
function gp_marks_read_file($path, $gz, $off) {
	$out = array();
	$h = $gz ? @gzopen($path, 'rb') : @fopen($path, 'rb');
	if ($h === false) { return array($out, $off); }
	if (!$gz && $off > 0) { fseek($h, $off); }
	$rest = '';
	while (true) {
		$chunk = $gz ? @gzread($h, 1048576) : @fread($h, 1048576);
		if ($chunk === false || $chunk === '') { break; }
		$data = $rest . $chunk;
		$cut = strrpos($data, "\n");
		if ($cut === false) { $rest = $data; continue; }
		$rest = (string)substr($data, $cut + 1);
		$block = substr($data, 0, $cut + 1);
		$off += strlen($block);
		$at = 0;
		while (($p = strpos($block, '"paid":1', $at)) !== false) {
			$s = strrpos($block, "\n", $p - strlen($block));
			$s = $s === false ? 0 : $s + 1;
			$e = strpos($block, "\n", $p);
			$m = gp_mark_parse(substr($block, $s, $e - $s));
			if ($m !== null) { $out[] = $m; }
			$at = $e + 1;
		}
		if (count($out) > 2 * GP_MARKS_PER_DAY) { $out = array_slice($out, -GP_MARKS_PER_DAY); }
	}
	$gz ? gzclose($h) : fclose($h);
	return array(array_slice($out, -GP_MARKS_PER_DAY), $off);
}

// The marks of the last GP_MARKS_DAYS days: array(marks, complete). Today and yesterday are always read; older days that were not read
// before are read while $budget seconds last (the next call goes on), and complete says whether all of them are in.
function gp_marks($now = null, $budget = 3.0) {
	$now = $now === null ? time() : (int)$now;
	$dir = rtrim(gp_log_dir(), '/\\');
	$min = date('Ymd', $now - GP_MARKS_DAYS * 86400);
	$days = array();
	foreach ((array)@glob($dir . '/guard-*') as $f) {
		if (preg_match('/\/guard-(\d{8})\.jsonl(\.gz)?$/', $f, $m) && $m[1] >= $min) { $days[$m[1]] = true; }
	}
	krsort($days);
	$cache = gp_derived_read('marks');
	$old = is_array($cache['files'] ?? null) && ($cache['dir'] ?? '') === $dir ? $cache['files'] : array();
	$keep = array(); $marks = array(); $complete = true; $dirty = false; $t0 = microtime(true);
	$recent = date('Ymd', $now - 86400);
	foreach (array_keys($days) as $day) {
		$day = (string)$day;
		$plain = $dir . '/guard-' . $day . '.jsonl';
		$gzp = $plain . '.gz';
		clearstatcache(true, $plain);
		clearstatcache(true, $gzp);
		// Both exist: the archive, and the plain file only when it was written after it (the rows logged since).
		$files = array();
		if (is_file($gzp)) { $files[] = array($gzp, true); }
		if (is_file($plain) && (!$files || (int)@filemtime($plain) > (int)@filemtime($gzp))) { $files[] = array($plain, false); }
		foreach ($files as $file) {
			list($path, $gz) = $file;
			$name = basename($path);
			$size = (int)@filesize($path);
			$mtime = (int)@filemtime($path);
			$e = is_array($old[$name] ?? null) ? $old[$name] : null;
			if ($e === null || (int)$e['size'] !== $size || (int)$e['mtime'] !== $mtime) {
				if ($day < $recent && microtime(true) - $t0 > $budget) {
					$complete = false;
				} else {
					$head = $gz ? '' : md5((string)@file_get_contents($path, false, null, 0, 128));
					$on = !$gz && $e !== null && ($e['head'] ?? '') === $head && $size >= (int)$e['off'];      // the same file, grown
					list($new, $off) = gp_marks_read_file($path, $gz, $on ? (int)$e['off'] : 0);
					$e = array('size' => $size, 'mtime' => $mtime, 'off' => $off, 'head' => $head,
						'marks' => array_slice(array_merge($on ? (array)$e['marks'] : array(), $new), -GP_MARKS_PER_DAY));
					$dirty = true;
				}
			}
			if ($e === null) { continue; }
			$keep[$name] = $e;
			foreach ((array)$e['marks'] as $m) { $marks[] = $m; }
		}
	}
	if ($dirty || count($keep) !== count($old)) { gp_derived_write('marks', array('dir' => $dir, 'files' => $keep)); }
	return array('marks' => $marks, 'complete' => $complete);
}

// The visitors the browser marks name, ready to be asked: array(devs => device => true, who => "ip\0ua" => mark times, owner => "ip\0ua" =>
// the devices of its marks). $db (the search index, or null) gives a mark without a device id the one device seen before it.
function gp_marks_set(array $marks, $db = null) {
	$set = array('devs' => array(), 'who' => array(), 'owner' => array());
	foreach ($marks as $m) {
		if (($m['who'] ?? '') !== 'browser') { continue; }
		$dev = (string)$m['dev'];
		if ($dev === '' && $db !== null && (string)$m['ip'] !== '') {
			$found = $db->all('SELECT DISTINCT dev FROM requests WHERE ip_id = (SELECT ip_id FROM ips WHERE ip = ?) AND ua_id = (SELECT ua_id FROM ua WHERE ua = ?)'
				. ' AND dev IS NOT NULL AND id >= ? AND id <= ? LIMIT 2',
				array((string)$m['ip'], (string)$m['ua'], (int)(($m['ts'] - GP_MARKS_BEFORE) * 1000) * GP_LX_ID_MUL, (int)($m['ts'] * 1000 + 1) * GP_LX_ID_MUL - 1));
			if (count($found) === 1) { $dev = (string)$found[0]['dev']; }
		}
		if ($dev !== '') { $set['devs'][$dev] = true; }
		if ((string)$m['ip'] !== '') {
			$set['who'][$m['ip'] . "\0" . $m['ua']][] = (float)$m['ts'];
			if ($dev !== '') { $set['owner'][$m['ip'] . "\0" . $m['ua']][$dev] = true; }
		}
	}
	return $set;
}

// Whether one request is a confirmed customer's.
function gp_marks_confirms(array $set, $dev, $ip, $ua, $ts) {
	if ((string)$dev !== '') { return isset($set['devs'][(string)$dev]); }
	foreach ($set['who'][(string)$ip . "\0" . (string)$ua] ?? array() as $at) {
		if (abs((float)$ts - $at) <= GP_MARKS_WINDOW) { return true; }
	}
	return false;
}

// Whether any of one visitor's log rows is a confirmed customer's.
function gp_marks_any(array $set, array $rows) {
	foreach ($rows as $r) {
		if (gp_marks_confirms($set, $r['dev'] ?? '', $r['ip'] ?? '', $r['ua'] ?? '', $r['ts'] ?? 0)) { return true; }
	}
	return false;
}

// The signs a row's or a visitor's pages add for a confirmed customer (the shape of gp_row_signs): empty without a mark. $rows: the
// requests of one visitor. $lx: gp_lx_state().
function gp_confirm_signs(array $rows, $lx = null, $now = null) {
	if (!$rows) { return array(); }
	$m = gp_marks($now, 1.0);
	if (!$m['marks']) { return array(); }
	$rids = array();
	foreach ($rows as $r) { if ((string)($r['rid'] ?? '') !== '') { $rids[(string)$r['rid']] = true; } }
	foreach ($m['marks'] as $mark) {
		if ($mark['of'] !== '' && isset($rids[$mark['of']]) && $mark['who'] !== 'browser') {
			// A verified payment that names no visitor: the gateway's own call, or an operator's test order.
			return array(array('', gp_t('sign_note'), gp_t($mark['who'] === 'staff' ? 'sign_paid_staff' : 'sign_paid_server'), gp_t('sign_paid_server_x'), ''));
		}
	}
	$db = is_array($lx) && ($lx['mode'] ?? '') === 'index' ? $lx['db'] : null;
	try { $set = gp_marks_set($m['marks'], $db); }
	catch (\Throwable $e) { $set = gp_marks_set($m['marks']); }
	foreach ($rows as $r) {
		if (gp_marks_confirms($set, $r['dev'] ?? '', $r['ip'] ?? '', $r['ua'] ?? '', $r['ts'] ?? 0)) {
			return array(array('g-ok', gp_t('sign_person'), gp_t('sign_paid'), gp_t('sign_paid_x'), ''));
		}
	}
	return array();
}

// What Health says about order confirmation: array(n24 (browser, server, staff), last (unix time of the newest mark, 0 = none in
// GP_MARKS_DAYS), customers (browser marks in GP_MARKS_DAYS), complete).
function gp_marks_summary($now = null) {
	$now = $now === null ? time() : (int)$now;
	$m = gp_marks($now);
	$out = array('n24' => array('browser' => 0, 'server' => 0, 'staff' => 0), 'last' => 0, 'customers' => 0, 'complete' => $m['complete']);
	foreach ($m['marks'] as $mark) {
		$out['last'] = max($out['last'], (int)$mark['ts']);
		if ($mark['who'] === 'browser') { $out['customers']++; }
		if ($mark['ts'] >= $now - 86400 && isset($out['n24'][$mark['who']])) { $out['n24'][$mark['who']]++; }
	}
	return $out;
}
