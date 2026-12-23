<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// The Logs page's pager: one day file, read by BYTE OFFSET in either direction, newest rows first on the page.
//
//   pos / dir   the position the page starts from: dir=back reads backwards from byte `pos` (older rows; the default is the end of the day
//               = the newest page), dir=fwd reads forwards from `pos` (newer rows). The offsets come from the page's own links, so a page
//               can be shared, bookmarked and reloaded. A position that is not a line start is moved to the next line start.
//   jump        a time of the day ("14:30"): found with a binary search on the time stamps (as the Live page does), then read forwards.
//   first/last  pos = 0 forwards / the end of the day backwards.
//   n           rows per page: 50, 100, 200 or 500.
//   a day that exists only as guard-YYYYMMDD.jsonl.gz is read by streaming it (no seek: a position is found by reading up to it, and a
//   jump by reading until the time), which is why those pages are slower; the page says so. At most GP_LOGP_GZ_MAX_BYTES of its text are
//   read; `unread_newer` says that a day is larger than that, so its NEWEST requests are not in the page (2026.12.22: before, they were
//   silently left out and the day looked fully searched).
//
// Every page scans a bounded number of bytes and lines (GP_MAX_SCAN_*); when that ends before the page is full, `capped` says so and the
// Older / Newer link continues from where the scan stopped, so no row is skipped. With a FILTER on a plain day the bound is a time budget
// instead (GP_LOGP_FILTER_BUDGET seconds, 2026.12.06): the scan streams on through older (or newer) parts of the file until the page is
// full, the file ends or the time is up, so a match in the first hour of a 15 MB day is found. When the time stops it, `budget_stop`,
// `ts_from` / `ts_to` (the times of the first and last rows scanned) and `decisions` (the rows scanned) let the page say how far it got. Outcome lines (o = 1) follow their decision row; they
// are joined onto it from the same scan plus a short look-ahead (a decision at the very end of a read may lack its status).

define('GP_LOGP_SIZES', '50,100,200,500');
define('GP_LOGP_GZ_MAX_BYTES', 268435456);      // uncompressed bytes one page may stream from a .gz day
define('GP_LOGP_LOOKAHEAD', 2000);              // lines read past the page to find the outcomes of its last rows
define('GP_LOGP_FILTER_BUDGET', 3.0);           // seconds a filtered page of a plain day may scan (replaces the byte / line caps)

// The .gz byte cap (the global is for the self-test only: a 256 MB fixture would be slow to write).
function gp_logp_gz_max() { return isset($GLOBALS['gp_logp_gz_max']) ? (int)$GLOBALS['gp_logp_gz_max'] : GP_LOGP_GZ_MAX_BYTES; }

function gp_logp_sizes() { return array(50, 100, 200, 500); }
function gp_logp_size($n) { $n = (int)$n; return in_array($n, gp_logp_sizes(), true) ? $n : 50; }

// Days with a log file, newest first: plain days, and days that exist only compressed.
function gp_logp_dates($limit = 60) {
	$dir = rtrim(gp_log_dir(), '/\\');
	$days = array();
	foreach ((array)@glob($dir . '/guard-*') as $f) {
		if (preg_match('/guard-(\d{8})\.jsonl(\.gz)?$/', $f, $m)) { $days[$m[1]] = true; }
	}
	$d = array_map('strval', array_keys($days));      // numeric keys come back as integers
	rsort($d, SORT_STRING);
	return array_slice($d, 0, (int)$limit);
}

// The file of one day: array(path, gz, size) with `size` the UNCOMPRESSED size, or null. The plain file wins when both exist
// (a day archived and written to again is merged by the rotation; reading the plain file never counts a row twice).
// For a .gz day `size` is only the gzip trailer's figure, which covers the LAST member: a day the rotation has merged has several
// members and is far larger. Never bound a read of a .gz day by it (2026.12.22: the pager did, and read a few rows of a whole day).
function gp_logp_find($date) {
	$date = preg_replace('/[^0-9]/', '', (string)$date);
	if (strlen($date) !== 8) { return null; }
	$base = rtrim(gp_log_dir(), '/\\') . '/guard-' . $date . '.jsonl';
	clearstatcache(true, $base);
	if (is_file($base) && !is_link($base)) { return array('path' => $base, 'gz' => false, 'size' => (int)@filesize($base), 'date' => $date); }
	$gz = $base . '.gz';
	if (is_file($gz) && !is_link($gz)) {
		$size = 0;
		$fh = @fopen($gz, 'rb');
		if ($fh) { fseek($fh, -4, SEEK_END); $b = (string)fread($fh, 4); fclose($fh); if (strlen($b) === 4) { $size = (int)unpack('V', $b)[1]; } }
		return array('path' => $gz, 'gz' => true, 'size' => $size, 'date' => $date);
	}
	return null;
}

// Lines of a PLAIN file from $pos forwards: yields array(start, line, end) for every complete line. $pos is moved to a line start.
function gp_logp_gen_fwd($path, $pos, $size) {
	$fh = @fopen($path, 'rb');
	if (!$fh) { return; }
	$pos = max(0, (int)$pos);
	if ($pos > 0) {                                     // a position inside a line moves on to the next line start
		fseek($fh, $pos - 1, SEEK_SET);
		if ((string)fread($fh, 1) !== "\n") { $skip = fgets($fh, 1048576); $pos += is_string($skip) ? strlen($skip) : 0; if ($pos > $size) { fclose($fh); return; } }
	}
	fseek($fh, $pos, SEEK_SET);
	$buf = '';
	$at = $pos;
	while ($at < $size) {
		$chunk = fread($fh, 262144);
		if ($chunk === false || $chunk === '') { break; }
		$buf .= $chunk;
		$off = 0;
		while (($nl = strpos($buf, "\n", $off)) !== false) {
			$line = substr($buf, $off, $nl - $off);
			yield array($at + $off, $line, $at + $nl + 1);
			$off = $nl + 1;
		}
		$at += $off;
		$buf = (string)substr($buf, $off);
	}
	fclose($fh);
}

// Lines of a PLAIN file backwards from $pos (a line start or the end): yields array(start, line, end), newest first.
function gp_logp_gen_back($path, $pos, $size) {
	$fh = @fopen($path, 'rb');
	if (!$fh) { return; }
	$pos = min(max(0, (int)$pos), $size);
	if ($pos > 0 && $pos < $size) {                     // not a line start: back up to the line start before it
		fseek($fh, $pos - 1, SEEK_SET);
		if ((string)fread($fh, 1) !== "\n") {
			$back = min($pos, 1048576);
			fseek($fh, $pos - $back, SEEK_SET);
			$b = (string)fread($fh, $back);
			$p = strrpos($b, "\n");
			$pos = $p === false ? ($pos - $back <= 0 ? 0 : $pos) : $pos - $back + $p + 1;
		}
	}
	$end_of = $pos;                                     // the end offset of the next line to yield
	$buf = '';
	$lo = $pos;                                         // bytes [$lo, $pos) have been read; $buf holds them (less the lines yielded)
	while ($lo > 0) {
		$read = min(262144, $lo);
		$lo -= $read;
		fseek($fh, $lo, SEEK_SET);
		$data = (string)fread($fh, $read);
		$buf = $data . $buf;
		$parts = explode("\n", $buf);
		if ($lo > 0) { $buf = array_shift($parts); $base = $lo + strlen($buf) + 1; } else { $buf = ''; $base = 0; }
		$starts = array();
		$acc = $base;
		foreach ($parts as $k => $p) { $starts[$k] = $acc; $acc += strlen($p) + 1; }
		// The last element is the (empty) text after the final "\n" when the chunk ended on a line end: skip it.
		for ($i = count($parts) - 1; $i >= 0; $i--) {
			if ($i === count($parts) - 1 && $parts[$i] === '' && $starts[$i] >= $end_of) { continue; }
			yield array($starts[$i], $parts[$i], $starts[$i] + strlen($parts[$i]) + 1);
		}
	}
	fclose($fh);
}

// Lines of a .gz day from uncompressed byte $pos forwards (read by streaming up to it): yields array(start, line, end). $cut is set when
// the byte budget ended the stream before the file did, $len to the uncompressed bytes read (read both only after the generator has
// been run to its end).
function gp_logp_gen_gz($path, $pos, $budget = null, &$cut = false, &$len = 0) {
	$budget = $budget === null ? gp_logp_gz_max() : (int)$budget;
	$cut = false;
	$len = 0;
	$gz = @gzopen($path, 'rb');
	if (!$gz) { return; }
	$at = 0;
	$buf = '';
	$read = 0;
	while (!gzeof($gz) && $read < $budget) {
		$chunk = gzread($gz, 262144);
		if ($chunk === false || $chunk === '') { break; }
		$read += strlen($chunk);
		$buf .= $chunk;
		$off = 0;
		while (($nl = strpos($buf, "\n", $off)) !== false) {
			if ($at + $off >= $pos) { yield array($at + $off, substr($buf, $off, $nl - $off), $at + $nl + 1); }
			$off = $nl + 1;
		}
		$at += $off;
		$buf = (string)substr($buf, $off);
	}
	$len = $read;
	$cut = $read >= $budget && (string)gzread($gz, 1) !== '';
	gzclose($gz);
}

// The byte offset to start a "jump to this time" from: a line start at or just before the first row with time >= $ts. Plain files use a
// binary search; a .gz day is read until the time is passed. null when the day has no row at or after $ts.
function gp_logp_seek($file, $ts) {
	if (!$file['gz']) {
		$off = gp_live_seek($file['path'], $ts);
		foreach (gp_logp_gen_fwd($file['path'], $off, $file['size']) as $l) {
			$r = json_decode($l[1], true);
			if (is_array($r) && (float)($r['ts'] ?? 0) >= $ts) { return $l[0]; }
		}
		return null;
	}
	foreach (gp_logp_gen_gz($file['path'], 0) as $l) {
		$r = json_decode($l[1], true);
		if (is_array($r) && (float)($r['ts'] ?? 0) >= $ts) { return $l[0]; }
	}
	return null;
}

// Average bytes of a line and the share of lines that are decision rows (the rest are outcome lines), from the first lines of the file
// (plain or .gz): array(avg bytes, share), or array(0, 0) when it has no line.
function gp_logp_avg_line($file) {
	$n = 0; $bytes = 0; $dec = 0;
	foreach ($file['gz'] ? gp_logp_gen_gz($file['path'], 0, 262144) : gp_logp_gen_fwd($file['path'], 0, min($file['size'], 262144)) as $l) {
		$n++; $bytes += $l[2] - $l[0];
		if (strpos($l[1], '"o":1') === false) { $dec++; }
		if ($n >= 600) { break; }
	}
	return $n > 0 ? array($bytes / $n, $dec / $n) : array(0, 0);
}

// One page. $filter: the Logs filter set (gp_logs_filter_from_request); $hide: the exclusions context (gp_monitor_ctx) or null to show
// everything; $opts: pos, dir (back|fwd), jump (a time stamp: start there), min_ts (drop rows before it), budget (seconds for a filtered
// scan of a plain day; default GP_LOGP_FILTER_BUDGET). Returns array(rows, meta):
// rows newest first (each with '_s', its byte offset in the day: the Details link reads the row again from there), meta as described at the
// top of the file.
function gp_logp_page(array $filter, $date, $limit, array $opts = array(), ?array $hide = null) {
	$limit = max(1, min(500, (int)$limit));           // the largest page size offered (gp_logp_sizes)
	$file = gp_logp_find($date);
	$meta = array('file' => $file ? basename($file['path']) : 'guard-' . preg_replace('/[^0-9]/', '', (string)$date) . '.jsonl', 'exists' => $file !== null,
		'gz' => $file ? $file['gz'] : false, 'size' => $file ? $file['size'] : 0, 'scanned_lines' => 0, 'scanned_bytes' => 0, 'capped' => false,
		'older_pos' => null, 'newer_pos' => null, 'hidden' => 0, 'hidden_by' => array(), 'from' => 0, 'to' => 0, 'total' => 0, 'filtered_total' => 0,
		'dir' => 'back', 'pos' => 0, 'page_first' => false, 'page_last' => false,
		'budget_stop' => false, 'ts_from' => 0.0, 'ts_to' => 0.0, 'decisions' => 0, 'unread_newer' => false, 'read_to' => 0.0);
	if (!$file) { return array(array(), $meta); }
	$size = $file['gz'] ? PHP_INT_MAX : $file['size'];     // a .gz day's size is known only once it has been read (see gp_logp_find)
	$dir = (isset($opts['dir']) && $opts['dir'] === 'fwd') ? 'fwd' : 'back';
	$pos = isset($opts['pos']) ? max(0, (int)$opts['pos']) : ($dir === 'back' ? $size : 0);
	if (isset($opts['jump']) && (float)$opts['jump'] > 0) {
		$j = gp_logp_seek($file, (float)$opts['jump']);
		if ($j === null) { $dir = 'back'; $pos = $size; } else { $dir = 'fwd'; $pos = $j; $opts['min_ts'] = (float)$opts['jump']; }
	}
	$meta['dir'] = $dir; $meta['pos'] = $pos;
	$min_ts = isset($opts['min_ts']) ? (float)$opts['min_ts'] : 0.0;
	// A filtered page of a plain day is bounded by time, not bytes: the lines are streamed (gp_logp_gen_*), so memory stays flat.
	$budget = (!$file['gz'] && array_diff_key($filter, array('date' => 1))) ? max(0.0, (float)($opts['budget'] ?? GP_LOGP_FILTER_BUDGET)) : -1.0;
	$deadline = $budget >= 0 ? microtime(true) + $budget : 0.0;

	// The line source. A .gz day cannot be read backwards: it is streamed up to $pos and the last rows before it are kept.
	$ahead = array();                                     // lines after the page (outcome look-ahead)
	$ring_cut = false;                                    // a .gz day has more lines in this direction than one page reads
	if ($file['gz']) {
		$ring = new SplDoublyLinkedList();            // the newest GP_MAX_SCAN_LINES lines before $pos (a shift from an array moves every line)
		$after = array();
		$gz_cut = false;
		$gz_len = 0;
		$gz_last = null;
		// Always to the end: that is what says how large the day is and whether it goes past the byte cap.
		foreach (gp_logp_gen_gz($file['path'], 0, null, $gz_cut, $gz_len) as $l) {
			$gz_last = $l;
			if ($dir === 'back' && $l[0] >= $pos) { if (count($after) < GP_LOGP_LOOKAHEAD) { $after[] = $l; } continue; }
			if ($dir === 'fwd' && $l[0] < $pos) { continue; }
			if ($dir === 'back') { $ring->push($l); if (count($ring) > GP_MAX_SCAN_LINES) { $ring->shift(); $ring_cut = true; } }
			elseif (count($ring) >= GP_MAX_SCAN_LINES + GP_LOGP_LOOKAHEAD) { $ring_cut = true; }
			else { $ring->push($l); }
		}
		$size = $gz_len;
		$meta['size'] = $size;
		if ($pos > $size) { $pos = $size; $meta['pos'] = $pos; }
		if ($gz_cut) {                                // the day goes on past the byte cap: those requests cannot be read from here
			$meta['unread_newer'] = true;
			$r = $gz_last !== null ? json_decode($gz_last[1], true) : null;
			$meta['read_to'] = is_array($r) ? (float)($r['ts'] ?? 0) : 0.0;
		}
		if ($dir === 'back') { $ring->setIteratorMode(SplDoublyLinkedList::IT_MODE_LIFO); }
		$lines = $ring;
		$ahead = $after;
	} elseif ($dir === 'back') {
		$lines = gp_logp_gen_back($file['path'], $pos, $size);
		foreach (gp_logp_gen_fwd($file['path'], $pos, min($size, $pos + 524288)) as $l) { $ahead[] = $l; if (count($ahead) >= GP_LOGP_LOOKAHEAD) { break; } }
	} else {
		$lines = gp_logp_gen_fwd($file['path'], $pos, $size);
	}

	$outcomes = array();
	foreach ($ahead as $l) {                             // outcomes that follow the page's last rows (back mode)
		$r = json_decode($l[1], true);
		if (is_array($r) && isset($r['o']) && $r['o'] === 1 && isset($r['rid'])) { $outcomes[(string)$r['rid']] = $r; }
	}
	$rows = array();                                     // in scan order
	$decisions = 0;
	$matched_lines = 0;
	$first_scanned = null; $last_scanned = null;
	$buffer = array();                                   // fwd: lines wait here so that the outcomes AFTER a decision are known when it is judged
	$judge = function ($l) use (&$rows, &$meta, &$outcomes, &$decisions, $filter, $hide, $min_ts, $dir) {
		$row = json_decode($l[1], true);
		if (!is_array($row) || (isset($row['o']) && $row['o'] === 1)) { return; }
		$decisions++;
		$ts = (float)($row['ts'] ?? 0);
		if ($ts > 0) { if ($meta['ts_from'] <= 0) { $meta['ts_from'] = $ts; } $meta['ts_to'] = $ts; }
		if ($min_ts > 0 && (float)($row['ts'] ?? 0) < $min_ts) { return; }
		$rid = isset($row['rid']) ? (string)$row['rid'] : '';
		$row['_out'] = ($rid !== '' && isset($outcomes[$rid])) ? $outcomes[$rid] : null;
		if ($row['_out'] !== null) { unset($outcomes[$rid]); }          // one outcome per request: a long scan keeps no more than it needs
		if ($hide !== null && ($why = gp_monitor_hidden($row, $hide)) !== '') {
			$meta['hidden']++; $meta['hidden_by'][$why] = ($meta['hidden_by'][$why] ?? 0) + 1;
			return;
		}
		if (!gp_log_match($row, $filter)) { return; }
		$rows[] = array($row, $l[0], $l[2]);
	};
	$stop = false;
	$flush = function ($final) use (&$buffer, &$outcomes, &$judge, &$rows, $limit, &$stop) {
		// Collect the outcomes of the whole buffer, then judge all but the last LOOKAHEAD lines (unless this is the end of the scan).
		foreach ($buffer as $l) {
			if (strpos($l[1], '"o":1') !== false) { $r = json_decode($l[1], true); if (is_array($r) && isset($r['o']) && $r['o'] === 1 && isset($r['rid'])) { $outcomes[(string)$r['rid']] = $r; } }
		}
		$keep = $final ? 0 : GP_LOGP_LOOKAHEAD;
		$n = count($buffer) - $keep;
		for ($i = 0; $i < $n; $i++) {
			$judge($buffer[$i]);
			if (count($rows) >= $limit) { $stop = true; $n = $i + 1; break; }
		}
		$buffer = $stop ? array() : array_slice($buffer, max(0, $n));
	};
	foreach ($lines as $l) {
		$meta['scanned_lines']++;
		$meta['scanned_bytes'] += $l[2] - $l[0];
		if ($first_scanned === null) { $first_scanned = $l; }
		$last_scanned = $l;
		if ($dir === 'back') {
			if (strpos($l[1], '"o":1') !== false) { $r = json_decode($l[1], true); if (is_array($r) && isset($r['o']) && $r['o'] === 1 && isset($r['rid'])) { $outcomes[(string)$r['rid']] = $r; continue; } }
			$judge($l);
			if (count($rows) >= $limit) { $stop = true; break; }
		} else {
			$buffer[] = $l;
			if (count($buffer) >= 2 * GP_LOGP_LOOKAHEAD) { $flush(false); if ($stop) { break; } }
		}
		$over = $budget >= 0
			? ($meta['scanned_lines'] % 256 === 0 && microtime(true) >= $deadline)
			: ($meta['scanned_bytes'] >= GP_MAX_SCAN_BYTES * ($file['gz'] ? 16 : 1) || $meta['scanned_lines'] >= GP_MAX_SCAN_LINES * ($file['gz'] ? 4 : 1));
		if ($over) {
			if ($dir === 'fwd') { $flush(true); }
			$meta['capped'] = count($rows) < $limit;
			$meta['budget_stop'] = $budget >= 0 && $meta['capped'];
			$stop = true;
			break;
		}
	}
	if ($dir === 'fwd' && !$stop) { $flush(true); }
	elseif ($dir === 'fwd' && $buffer) { $buffer = array(); }
	// Every line that was kept of a .gz day has been read and the page is not full, but the day goes on: that is the scan limit too, not
	// the end of the day (the Older / Newer link continues there).
	if ($ring_cut && !$stop && count($rows) < $limit) { $meta['capped'] = true; }
	$meta['decisions'] = $decisions;

	// Rows newest first, with the offsets that make the links.
	if ($dir === 'fwd') { $rows = array_reverse($rows); }
	$out = array();
	foreach ($rows as $r) { $r[0]['_s'] = $r[1]; $out[] = $r[0]; }    // _s: the row's byte offset, for its Details link (D5)
	if ($dir === 'back') {
		$lowest = $rows ? $rows[count($rows) - 1][1] : ($last_scanned ? $last_scanned[0] : $pos);
		if ($stop && !$meta['capped'] && $rows) { $lowest = $rows[count($rows) - 1][1]; }
		elseif ($last_scanned) { $lowest = min($lowest, $last_scanned[0]); }
		$meta['older_pos'] = $lowest > 0 ? $lowest : null;
		$meta['newer_pos'] = ($pos < $size) ? $pos : null;                      // everything from where this page ended
	} else {
		$highest = $rows ? $rows[0][2] : ($last_scanned ? $last_scanned[2] : $pos);   // after the newest row (rows are newest first now)
		if ($stop && $last_scanned && !$rows) { $highest = $last_scanned[2]; }
		$meta['newer_pos'] = $highest < $size ? $highest : null;
		$meta['older_pos'] = $pos > 0 ? $pos : null;
	}
	// "rows X-Y of ~N in this day": from the average line length and the share of the scanned lines that matched.
	list($avg, $dshare) = gp_logp_avg_line($file);
	if ($avg > 0 && $size > 0) {
		$meta['total'] = (int)round($size / $avg * $dshare);
		$share = $decisions >= 30 ? count($out) / max(1, $decisions) : 1.0;
		$meta['filtered_total'] = (int)max(count($out), round($meta['total'] * $share));
		$newest_end = $out ? $rows[0][2] : $pos;
		$ahead_rows = (int)round(max(0, $size - $newest_end) / $avg * $dshare * $share);
		$meta['from'] = $out ? $ahead_rows + 1 : 0;
		$meta['to'] = $out ? $ahead_rows + count($out) : 0;
	}
	return array($out, $meta);
}

// One row of a day, for its Details panel (ui-roadmap D5: the panels are no longer sent with the page, 2026.11.54). $at is the byte offset the
// page gave the row (_s) and $rid its request id: the line must START at $at and carry that rid, so a wrong or stale offset never shows
// another request. The outcome line (o = 1) is joined from the lines that follow. Read only, bounded (one line, then GP_LOGP_LOOKAHEAD
// lines; a .gz day is streamed up to $at). Returns array(row or null, error): error is '' or 'missing' (no such day, offset or request).
function gp_logp_row($date, $at, $rid) {
	$file = gp_logp_find($date);
	$at = (int)$at;
	$rid = (string)$rid;
	if (!$file || $at < 0 || (!$file['gz'] && $at >= $file['size']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rid)) { return array(null, 'missing'); }
	if (!$file['gz'] && $at > 0) {                     // a line start: the byte before it is a line end
		$fh = @fopen($file['path'], 'rb');
		if (!$fh) { return array(null, 'missing'); }
		fseek($fh, $at - 1, SEEK_SET);
		$prev = (string)fread($fh, 1);
		fclose($fh);
		if ($prev !== "\n") { return array(null, 'missing'); }
	}
	$row = null;
	$n = 0;
	foreach ($file['gz'] ? gp_logp_gen_gz($file['path'], $at) : gp_logp_gen_fwd($file['path'], $at, $file['size']) as $l) {
		if ($row === null) {
			$r = json_decode($l[1], true);
			if ($l[0] !== $at || !is_array($r) || (isset($r['o']) && $r['o'] === 1) || (string)($r['rid'] ?? '') !== $rid) { return array(null, 'missing'); }
			$row = $r;
			$row['_out'] = null;
			$row['_s'] = $at;
			continue;
		}
		if (++$n > GP_LOGP_LOOKAHEAD) { break; }
		if (strpos($l[1], '"o":1') !== false) {
			$o = json_decode($l[1], true);
			if (is_array($o) && isset($o['o']) && $o['o'] === 1 && (string)($o['rid'] ?? '') === $rid) { $row['_out'] = $o; break; }
		}
	}
	return $row === null ? array(null, 'missing') : array($row, '');
}

// The query string of a position: pos, dir, n and the date, with the filter.
function gp_logp_qs(array $filter, array $over = array()) {
	return gp_logs_qs($filter, $over);
}
