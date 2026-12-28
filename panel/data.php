<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Reading: guard logs, the analyzer snapshot, and Redis verdicts.
//
// Hard rule: no function here may load a whole log file into memory. Every
// query reverse-streams with a bounded byte budget and a row cap, and reports
// when it hit either - a silently truncated result in a security console is
// worse than a slow one.

require_once __DIR__ . '/../guard/guard.php';
require_once __DIR__ . '/config_io.php';
require_once __DIR__ . '/overrides.php';
require_once __DIR__ . '/filters.php';
require_once __DIR__ . '/monitor.php';

define('GP_MAX_ROWS', 200);              // rows returned per page, hard cap
define('GP_MAX_SCAN_BYTES', 4194304);    // bytes scanned per query, hard cap
define('GP_MAX_SCAN_LINES', 40000);      // lines parsed per query, hard cap

// --------------------------------------------------------------------------
// Escaping - the rule with no exceptions
// --------------------------------------------------------------------------

// Everything the panel displays originates in the logs, and the logs are
// written by the bots this system fights. A stored XSS in the admin panel of a
// bot guard hands the attacker the console. Every echoed value goes through
// this function; there is no "this field is safe".
function gp_e($value) {
	if (is_bool($value)) { return $value ? 'true' : 'false'; }
	if ($value === null) { return ''; }
	if (is_array($value)) { $value = json_encode($value, JSON_UNESCAPED_UNICODE); }
	return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// A URL query value built from log data.
function gp_u($value) {
	return rawurlencode((string)$value);
}

// JSON destined for an inline <script> block.
function gp_json($value) {
	return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
		| JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
}

// A cell of a CSV file. Text that starts with = + - @ (also after spaces, or as their full-width forms), a tab or a line break is a formula
// to a spreadsheet, and User-Agents, paths and network names are whatever somebody sent: it gets an apostrophe in front.
function gp_csv_cell($v) {
	if (is_bool($v)) { return (int)$v; }
	if (!is_string($v)) { return $v; }
	return preg_match('/^(?:[\t\r\n]|\s*(?:[=+\-@]|\xEF\xBC[\x9D\x8B\x8D\xA0]))/', $v) ? "'" . $v : $v;
}

// Write rows as CSV to the browser. No escape character: with PHP's default one (a backslash) the text  \",=1+1  ends its cell and starts
// a new one with a formula.
function gp_csv_write(array $rows) {
	$out = fopen('php://output', 'w');
	fwrite($out, "\xEF\xBB\xBF");                         // so that spreadsheets read it as UTF-8
	foreach ($rows as $row) { fputcsv($out, array_map('gp_csv_cell', $row), ',', '"', ''); }
	fclose($out);
}

// Every number the panel shows uses Latin digits (0-9), whatever the browser's
// language. gp_num() groups thousands for reading ("12,345"); gp_latin() does
// not, so the text can be pasted into a shell or a filter.
function gp_num($value, $decimals = 0) {
	$text = number_format((float)$value, (int)$decimals, '.', ',');
	return $text === '-0' ? '0' : $text;
}

// Latin digits, no thousands separator. $trim drops trailing zeros of a decimal
// ("1.50" -> "1.5", "2.00" -> "2").
function gp_latin($value, $decimals = 0, $trim = false) {
	$text = number_format((float)$value, (int)$decimals, '.', '');
	if ($trim && strpos($text, '.') !== false) { $text = rtrim(rtrim($text, '0'), '.'); }
	return $text === '-0' ? '0' : $text;
}

function gp_pct($part, $whole, $decimals = 1) {
	if (!$whole) { return gp_num(0, $decimals) . '%'; }
	return gp_num(100.0 * $part / $whole, $decimals) . '%';
}

// "1 hour", "6 hours": a count with its unit, singular or plural.
// $unit is one of second, minute, hour, day (lang.php: unit_<unit>_1 / _n).
function gp_plural($count, $unit) {
	$count = (int)$count;
	return gp_num($count) . ' ' . gp_t_or('unit_' . $unit . ($count === 1 ? '_1' : '_n'));
}

// A short relative age, e.g. "3 minutes".
// How long ago a UNIX timestamp was ("3 minutes"). A missing or zero timestamp is not an age: it used to render as the time since 1970 ("20,780 days").
function gp_age($timestamp) {
	if ((int)$timestamp <= 0) { return '—'; }
	$seconds = max(0, time() - (int)$timestamp);
	if ($seconds < 60) { return gp_plural($seconds, 'second'); }
	if ($seconds < 3600) { return gp_plural(intdiv($seconds, 60), 'minute'); }
	if ($seconds < 86400) { return gp_plural(intdiv($seconds, 3600), 'hour'); }
	return gp_plural(intdiv($seconds, 86400), 'day');
}

function gp_datetime($timestamp) {
	if (!$timestamp) { return ''; }
	return date('Y-m-d H:i:s', (int)$timestamp);
}

// Latin digits in text that may carry another script's digits: Persian
// (U+06F0-U+06F9) and Arabic-Indic (U+0660-U+0669) become 0-9. Used for
// formatted timestamps and stored values. Raw request data in the log explorer
// (paths, query strings, user agents) is shown exactly as received instead,
// because it is evidence: rewriting it would show a URL that was never requested.
function gp_num_raw($text) {
	static $map = null;
	if ($map === null) {
		$map = array();
		for ($i = 0; $i < 10; $i++) {
			$map[html_entity_decode('&#' . (0x06F0 + $i) . ';', ENT_QUOTES, 'UTF-8')] = (string)$i;
			$map[html_entity_decode('&#' . (0x0660 + $i) . ';', ENT_QUOTES, 'UTF-8')] = (string)$i;
		}
	}
	return strtr((string)$text, $map);
}

// --------------------------------------------------------------------------
// Log explorer helpers (used by views/logs.php)
// --------------------------------------------------------------------------

// Read the log filter set out of the query string, typed and bounded.
function gp_logs_filter_from_request() {
	$get = $_GET;
	$spec = array();
	foreach (gp_log_filter_spec() as $key => $def) {
		$spec[$key] = $def[1] === 'choice' && !empty($def[2]) ? array('choice', $def[2] === 'lc' ? 'lc' : 'ci' => true) : $def[1];
	}
	$out = gp_filter_parse($get, $spec);
	$date = isset($get['date']) ? trim((string)$get['date']) : '';
	if ($date !== '') { $out['date'] = substr($date, 0, 200); }
	foreach (array('sc_min', 'sc_max', 'esc_min', 'esc_max') as $key) {
		if (isset($get[$key]) && $get[$key] !== '') { $out[$key] = (int)$get[$key]; }
	}
	return $out + gp_qfilter_parse($get);
}

// The query-string filters (2026.11.47), matched on the logged raw query (the q field):
//   qs   + qs_op  = has (contains, the default) | is | not (does not contain) | re (regular expression)
//   qpn  = a parameter name; qp + qp_op = has | is | not on its value (decoded). qpn alone = "the parameter is present".
// Empty fields are ignored, like every other filter, so a link with empty parameters still works. Returns the entries for
// gp_logs_filter_from_request: array('v' => list, 'op' => ..., 'not' => bool[, 'name' => ..., 'bad' => true for a broken regex]).
function gp_qfilter_parse(array $get) {
	$out = array();
	$str = function ($k, $max = GP_FILTER_MAX_LEN) use ($get) { return (isset($get[$k]) && is_scalar($get[$k])) ? substr(trim((string)$get[$k]), 0, $max) : ''; };
	$qs = $str('qs');
	if ($qs !== '') {
		$op = in_array($get['qs_op'] ?? '', array('is', 'not', 're'), true) ? $get['qs_op'] : 'has';
		$out['qs'] = array('v' => array($qs), 'op' => $op, 'not' => $op === 'not');
		if ($op === 're' && gp_qfilter_regex($qs) === null) { $out['qs']['bad'] = true; }
	}
	$name = $str('qpn', 100);
	$val = $str('qp');
	if ($name !== '' || $val !== '') {
		$op = $val !== '' && in_array($get['qp_op'] ?? '', array('is', 'not'), true) ? $get['qp_op'] : 'has';
		$out['qp'] = array('v' => $val !== '' ? array($val) : array(), 'op' => $op, 'not' => $op === 'not', 'name' => $name);
	}
	return $out;
}

// The pattern of a "regex" query-string filter, ready for preg_match, or null when it does not compile. Written bare (route=ps.*sms) or
// between slashes with flags (/route=PS/i). Bounded by PCRE's own backtrack limit; a match that errors counts as no match.
function gp_qfilter_regex($v) {
	static $cache = array();
	$v = (string)$v;
	if (array_key_exists($v, $cache)) { return $cache[$v]; }
	if (count($cache) > 50) { $cache = array(); }
	$body = $v; $flags = '';
	if (preg_match('#^/(.*)/([imsx]*)$#s', $v, $m)) { $body = $m[1]; $flags = $m[2]; }
	$pat = '~' . str_replace('~', '\\~', $body) . '~' . $flags;
	return $cache[$v] = (@preg_match($pat, '') === false ? null : $pat);
}

// A row's raw query string against the qs / qp filters. Pure.
function gp_qfilter_match(array $row, array $f) {
	$raw = isset($row['q']) && is_scalar($row['q']) ? (string)$row['q'] : '';
	if (isset($f['qs']) && is_array($f['qs']) && !empty($f['qs']['v'])) {
		$want = (string)$f['qs']['v'][0];
		$op = (string)($f['qs']['op'] ?? 'has');
		if ($op === 're') {
			$pat = gp_qfilter_regex($want);
			if ($pat === null || @preg_match($pat, $raw) !== 1) { return false; }
		} elseif ($op === 'is') {
			if (strtolower($want) === GP_FILTER_NONE ? $raw !== '' : $raw !== $want) { return false; }
		} else {
			$has = stripos($raw, $want) !== false;
			if ($op === 'not' ? $has : !$has) { return false; }
		}
	}
	if (isset($f['qp']) && is_array($f['qp'])) {
		$name = (string)($f['qp']['name'] ?? '');
		$want = !empty($f['qp']['v']) ? (string)$f['qp']['v'][0] : null;
		$op = (string)($f['qp']['op'] ?? 'has');
		$present = false; $hit = false;
		foreach (gp_log_query_pairs($raw, 200) as $pair) {
			if ($name !== '' && $pair[0] !== $name) { continue; }
			$present = true;
			if ($want === null) { break; }
			if ($op === 'is' ? $pair[1] === $want : stripos($pair[1], $want) !== false) { $hit = true; break; }
		}
		if ($want === null) { if (!$present) { return false; } }
		elseif ($op === 'not' ? $hit : !$hit) { return false; }
	}
	return true;
}

// The AS number of an address from the compiled ASN database, 0 when there is none or nothing is found. No database: no lookup.
function gp_asn_of_ip($ip) {
	static $have = null;
	if ($have === null) { $have = function_exists('gv_geo_asn') && function_exists('gv_geo_file') && defined('GV_GEO_ASN') && is_file(gv_geo_file(GV_GEO_ASN)); }
	return $have ? (int)@gv_geo_asn($ip, true) : 0;
}

// log_skip_ips as the panel reads it: the configured entries (addresses and CIDRs).
function gp_log_skip_ips() {
	$cfg = gp_cfg();
	return array_values(array_filter(array_map('strval', (array)($cfg['log_skip_ips'] ?? array())), 'strlen'));
}

// The "is" values of an IP address filter that lie entirely inside log_skip_ips (an address, or a CIDR within one entry): the
// requests of those addresses are never written, so a search for them is empty by design. Pure apart from reading nothing: $skip given.
function gp_log_skip_hits($ip_filter, array $skip) {
	$def = gp_filter_def($ip_filter);
	if ($def === null || !empty($def['not']) || !$skip) { return array(); }
	$ents = array();
	foreach ($skip as $s) { $e = gv_ip_entry_parse(trim((string)$s)); if ($e !== null) { $ents[] = $e; } }
	$out = array();
	foreach ($def['v'] as $v) {
		$e = gv_ip_entry_parse(trim((string)$v));
		if ($e === null) { continue; }
		foreach ($ents as $s) { if ($s['v'] === $e['v'] && strcmp($e['s'], $s['s']) >= 0 && strcmp($e['e'], $s['e']) <= 0) { $out[] = (string)$v; break; } }
	}
	return $out;
}

function gp_logs_qs(array $filter, array $extra = array()) {
	// Operators ride along (act=403&act_op=not), so paging, the CSV export and a
	// shared link keep the exact filter.
	$query = array_merge(array('r' => 'logs'), gp_filter_qs($filter), $extra);
	return 'index.php?' . http_build_query($query);
}

function gp_log_status_badge($st) {
	$st = (int)$st;
	if ($st >= 500) { return 'gp-badge-bad'; }
	if ($st >= 400) { return 'gp-badge-warn'; }
	if ($st >= 300) { return 'gp-badge-info'; }
	if ($st >= 200) { return 'gp-badge-on'; }
	return 'gp-badge-off';
}

// One value of the detail panel. Short values print as they are; long ones
// (user agents, query strings, referers) show a preview and expand in place,
// so one long value never pushes the rest of the entry off the screen. The
// value is escaped here and nowhere else in the detail panel.
function gp_log_value($text, $limit = 160) {
	$text = (string)$text;
	if ($text === '') { return '<span class="gp-prop-empty">—</span>'; }
	$len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
	if ($len <= $limit) { return '<span class="gp-prop-text">' . gp_e($text) . '</span>'; }
	$preview = function_exists('mb_substr') ? mb_substr($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit);
	return '<details class="gp-prop-more"><summary>'
		. '<span class="gp-prop-preview">' . gp_e($preview) . '…</span>'
		. '<span class="gp-prop-toggle">' . gp_e(gp_t('logs_show_full')) . ' (' . gp_e(gp_latin($len)) . ' '
		. gp_e(gp_t('logs_chars')) . ')</span></summary>'
		. '<span class="gp-prop-text">' . gp_e($text) . '</span></details>';
}

// Split a raw query string into name/value pairs for display. Decoding is for
// reading only; the raw string is shown next to it, unchanged. Bounded, so a
// query with thousands of parameters cannot blow up the page.
function gp_log_query_pairs($q, $max = 50) {
	$out = array();
	foreach (explode('&', (string)$q) as $part) {
		if ($part === '') { continue; }
		$eq = strpos($part, '=');
		$name = $eq === false ? $part : substr($part, 0, $eq);
		$value = $eq === false ? '' : substr($part, $eq + 1);
		$out[] = array(rawurldecode(str_replace('+', ' ', $name)), rawurldecode(str_replace('+', ' ', $value)));
		if (count($out) >= $max) { break; }
	}
	return $out;
}

// --------------------------------------------------------------------------
// Inline SVG charts
//
// Generated in PHP, no chart library, no JavaScript. Every label goes through
// gp_e() like everything else, because series names can come from log data.
// --------------------------------------------------------------------------

// Chart colours are CSS variables (see the --gp-chart-* tokens in panel.src.css),
// so the same markup is right in the light and the dark theme.
function gp_chart_color($name) {
	return 'rgb(var(--gp-chart-' . $name . '))';
}

function gp_chart_palette() {
	return array(gp_chart_color('ok'), gp_chart_color('info'), gp_chart_color('warn'),
		gp_chart_color('bad'), gp_chart_color('accent'), gp_chart_color('neutral'));
}

// A horizontal bar chart. $items is array(label => value). option 'reasons' => true: the labels are reason codes, drawn as badges.
function gp_chart_bars(array $items, $options = array()) {
	if (!$items) { return '<p class="gp-help">' . gp_e(gp_t_or('no_results')) . '</p>'; }
	$max = max(1, max(array_map('intval', array_values($items))));
	$colors = isset($options['colors']) ? $options['colors'] : array();
	$default = isset($options['color']) ? $options['color'] : gp_chart_color('ok');
	$out = '<div class="gp-section">';
	foreach ($items as $label => $value) {
		$width = max(1.0, 100.0 * (int)$value / $max);
		$color = isset($colors[$label]) ? $colors[$label] : $default;
		$out .= '<div>'
			. '<div class="gp-row-head" style="justify-content:space-between">'
			. (isset($options['reasons']) ? gp_reason_badge((string)$label, false) : '<span class="gp-mono">' . gp_e($label) . '</span>')
			. '<span class="gp-stat-val">' . gp_num($value) . '</span>'
			. '</div>'
			. '<div class="gp-bar-track"><div class="gp-bar-fill" style="width:'
			. number_format($width, 1, '.', '') . '%;background:' . gp_e($color) . '"></div></div>'
			. '</div>';
	}
	return $out . '</div>';
}

// A stacked series over time. $buckets is an ordered list of
// array('label' => 'HH:00', 'values' => array(series => count)).
function gp_chart_stacked(array $buckets, array $series) {
	if (!$buckets) { return '<p class="gp-help">' . gp_e(gp_t_or('no_results')) . '</p>'; }
	$palette = gp_chart_palette();
	$colors = array();
	$i = 0;
	foreach ($series as $name) {
		$colors[$name] = $palette[$i % count($palette)];
		$i++;
	}
	$max = 1;
	foreach ($buckets as $bucket) {
		$total = 0;
		foreach ($series as $name) { $total += (int)($bucket['values'][$name] ?? 0); }
		$max = max($max, $total);
	}
	$w = 720;
	$h = 180;
	$pad = 22;
	$count = count($buckets);
	$slot = ($w - $pad * 2) / max(1, $count);
	$bar = max(2.0, min(28.0, $slot * 0.62));

	$svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" preserveAspectRatio="none">';
	// Baseline.
	$svg .= '<line x1="' . $pad . '" y1="' . ($h - $pad) . '" x2="' . ($w - $pad)
		. '" y2="' . ($h - $pad) . '" class="gp-chart-axis"/>';
	$index = 0;
	foreach ($buckets as $bucket) {
		// RTL: the newest bucket sits on the right, so x runs from the right edge.
		$x = $w - $pad - ($index + 1) * $slot + ($slot - $bar) / 2;
		$y = $h - $pad;
		foreach ($series as $name) {
			$value = (int)($bucket['values'][$name] ?? 0);
			if ($value <= 0) { continue; }
			$height = ($h - $pad * 2) * $value / $max;
			$y -= $height;
			$svg .= '<rect x="' . number_format($x, 2, '.', '') . '" y="'
				. number_format($y, 2, '.', '') . '" width="' . number_format($bar, 2, '.', '')
				. '" height="' . number_format($height, 2, '.', '') . '" style="fill:'
				. $colors[$name] . '" rx="2"><title>' . gp_e($name . ' ' . $value)
				. '</title></rect>';
		}
		if ($count <= 26 || $index % 2 === 0) {
			$svg .= '<text x="' . number_format($x + $bar / 2, 2, '.', '') . '" y="' . ($h - 6)
				. '" class="gp-chart-label">'
				. gp_e($bucket['label']) . '</text>';
		}
		$index++;
	}
	$svg .= '</svg>';

	$legend = '<div class="gp-legend">';
	foreach ($series as $name) {
		$legend .= '<span><span class="gp-legend-dot" style="background:' . $colors[$name]
			. '"></span> ' . gp_e($name) . '</span>';
	}
	$legend .= '</div>';
	return '<div class="gp-chart">' . $svg . '</div>' . $legend;
}

// Two overlaid histograms, for sc against esc.
function gp_chart_histogram(array $a, array $b, $label_a, $label_b) {
	$labels = array_keys($a + $b);
	if (!$labels) { return '<p class="gp-help">' . gp_e(gp_t_or('no_results')) . '</p>'; }
	$max = 1;
	foreach ($labels as $label) {
		$max = max($max, (int)($a[$label] ?? 0), (int)($b[$label] ?? 0));
	}
	$w = 720;
	$h = 180;
	$pad = 22;
	$slot = ($w - $pad * 2) / max(1, count($labels));
	$bar = max(2.0, $slot * 0.32);

	$svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" preserveAspectRatio="none">';
	$svg .= '<line x1="' . $pad . '" y1="' . ($h - $pad) . '" x2="' . ($w - $pad)
		. '" y2="' . ($h - $pad) . '" class="gp-chart-axis"/>';
	$index = 0;
	foreach ($labels as $label) {
		$x = $w - $pad - ($index + 1) * $slot + ($slot - $bar * 2.2) / 2;
		foreach (array(array($a, gp_chart_color('info'), 0.0), array($b, gp_chart_color('warn'), $bar * 1.15)) as $pair) {
			$value = (int)($pair[0][$label] ?? 0);
			$height = ($h - $pad * 2) * $value / $max;
			if ($height < 0.5 && $value > 0) { $height = 0.5; }
			$svg .= '<rect x="' . number_format($x + $pair[2], 2, '.', '') . '" y="'
				. number_format($h - $pad - $height, 2, '.', '') . '" width="'
				. number_format($bar, 2, '.', '') . '" height="'
				. number_format($height, 2, '.', '') . '" style="fill:' . $pair[1] . '" rx="1">'
				. '<title>' . gp_e($label . ': ' . $value) . '</title></rect>';
		}
		$svg .= '<text x="' . number_format($x + $bar, 2, '.', '') . '" y="' . ($h - 6)
			. '" class="gp-chart-label">'
			. gp_e($label) . '</text>';
		$index++;
	}
	$svg .= '</svg>';
	return '<div class="gp-chart">' . $svg . '</div>'
		. '<div class="gp-legend">'
		. '<span><span class="gp-legend-dot" style="background:' . gp_chart_color('info') . '"></span> '
		. gp_e($label_a) . '</span>'
		. '<span><span class="gp-legend-dot" style="background:' . gp_chart_color('warn') . '"></span> '
		. gp_e($label_b) . '</span></div>';
}

// gp_t() lives in the front controller; the chart helpers are also reachable
// from the self-test, where it is not defined.
function gp_t_or($key) {
	return function_exists('gp_t') ? gp_t($key) : $key;
}

// --------------------------------------------------------------------------
// Snapshot
// --------------------------------------------------------------------------

function gp_snapshot_path() {
	return gp_analyzer_dir() . '/snapshot.json';
}

// The dashboard reads only this file, so its cost is one small JSON read
// rather than a log scan, whatever the traffic volume.
function gp_snapshot() {
	$path = gp_snapshot_path();
	if (!is_file($path)) { return null; }
	$raw = @file_get_contents($path);
	if ($raw === false || $raw === '') { return null; }
	// PF-5: decoded once per request for the same contents.
	static $memo = array('', null);
	$mk = md5($raw);
	if ($memo[0] === $mk) { return $memo[1]; }
	$data = json_decode($raw, true);
	$memo = array($mk, is_array($data) ? $data : null);
	return $memo[1];
}

// --------------------------------------------------------------------------
// Log reading
// --------------------------------------------------------------------------

function gp_log_dir() {
	$cfg = gp_cfg();
	return (string)$cfg['log_dir'];
}

function gp_log_file($date = null) {
	$date = $date ? preg_replace('/[^0-9]/', '', (string)$date) : date('Ymd');
	if (strlen($date) !== 8) { $date = date('Ymd'); }
	return rtrim(gp_log_dir(), '/\\') . '/guard-' . $date . '.jsonl';
}

// Which daily files exist, newest first, bounded.
function gp_log_dates($limit = 30) {
	$files = @glob(rtrim(gp_log_dir(), '/\\') . '/guard-*.jsonl');
	if (!is_array($files)) { return array(); }
	$dates = array();
	foreach ($files as $file) {
		if (preg_match('/guard-(\d{8})\.jsonl$/', $file, $m)) { $dates[] = $m[1]; }
	}
	rsort($dates);
	return array_slice($dates, 0, (int)$limit);
}

// Reverse-stream a daily log, applying filters, until the row cap or a byte
// budget is reached.
//
// Returns array(rows, meta) where meta carries scanned counts, whether a cap
// was hit, and the cursor for the next page. Outcome lines are joined onto
// their decision rows in the same pass.
function gp_log_query(array $filter, $cursor = 0, $limit = 50) {
	$limit = max(1, min((int)$limit, GP_MAX_ROWS));
	$file = gp_log_file(isset($filter['date']) ? $filter['date'] : null);
	$meta = array('scanned_lines' => 0, 'scanned_bytes' => 0, 'capped' => false,
		'next_cursor' => null, 'file' => basename($file), 'exists' => is_file($file));
	if (!$meta['exists']) { return array(array(), $meta); }

	$fh = @fopen($file, 'rb');
	if (!$fh) { return array(array(), $meta); }

	$size = filesize($file);
	if ($size === false) { fclose($fh); return array(array(), $meta); }

	// The cursor is a byte offset from the end of the file, so paging forward
	// is a seek rather than a re-scan. The next page resumes at the exact byte
	// where the oldest row of this page began ($last_row_start below), which is
	// what keeps pages contiguous: no boundary row is skipped and none returned
	// twice. Resuming at a chunk boundary instead dropped every not-yet-iterated
	// row in the current chunk - roughly a page's worth per page.
	$pos = max(0, $size - (int)$cursor);
	$buffer = '';
	$rows = array();
	$outcomes = array();
	$last_row_start = 0;                       // absolute byte offset of the oldest returned row
	$chunk = 65536;

	while ($pos > 0 && count($rows) < $limit
		&& $meta['scanned_bytes'] < GP_MAX_SCAN_BYTES
		&& $meta['scanned_lines'] < GP_MAX_SCAN_LINES) {
		$read = (int)min($chunk, $pos, GP_MAX_SCAN_BYTES - $meta['scanned_bytes']);
		if ($read <= 0) { break; }
		$pos -= $read;
		if (fseek($fh, $pos, SEEK_SET) !== 0) { break; }
		$data = fread($fh, $read);
		if ($data === false) { break; }
		$meta['scanned_bytes'] += strlen($data);
		$buffer = $data . $buffer;
		// $buffer now maps to file bytes [$pos, $pos + strlen($buffer)).
		$parts = explode("\n", $buffer);
		if ($pos > 0) {
			// The first element straddles this chunk's lower edge; carry it to
			// the next (older) read to be completed there. The first complete
			// line begins just past it and its stripped separator.
			$buffer = array_shift($parts);
			$base = $pos + strlen($buffer) + 1;
		} else {
			// The chunk starts at the head of the file, so the first element is a
			// complete line beginning at byte 0 and nothing older remains to read.
			$buffer = '';
			$base = 0;
		}
		// Absolute start byte offset of every element in $parts, in file order.
		$starts = array();
		$acc = $base;
		foreach ($parts as $k => $p) {
			$starts[$k] = $acc;
			$acc += strlen($p) + 1;            // +1 for the stripped "\n"
		}
		// Walk newest-first within this chunk.
		for ($i = count($parts) - 1; $i >= 0; $i--) {
			$line = trim($parts[$i]);
			if ($line === '') { continue; }
			$meta['scanned_lines']++;
			$row = json_decode($line, true);
			if (!is_array($row)) { continue; }
			if (isset($row['o']) && $row['o'] === 1) {
				if (isset($row['rid'])) { $outcomes[(string)$row['rid']] = $row; }
				continue;
			}
			// Join the outcome BEFORE filtering: the 'status' filter looks at it, and
			// matching first made that filter reject every row. Outcome lines are
			// written after their decision row, so newest-first reading has already
			// seen the outcome by now.
			$rid = isset($row['rid']) ? (string)$row['rid'] : '';
			$row['_out'] = ($rid !== '' && isset($outcomes[$rid])) ? $outcomes[$rid] : null;
			if (!gp_log_match($row, $filter)) { continue; }
			$rows[] = $row;
			$last_row_start = $starts[$i];     // decreases as we accept older rows
			if (count($rows) >= $limit) { break; }
		}
	}

	// Resume at the start of the oldest row returned, so the next scan re-enters
	// the file exactly one row older: contiguous, with no gap at the chunk
	// boundary and no duplicate of the last row shown. A row starting at byte 0
	// is the head of the file, so nothing older follows it.
	if (count($rows) >= $limit && $last_row_start > 0) {
		$meta['next_cursor'] = $size - $last_row_start;
	}
	if ($meta['scanned_bytes'] >= GP_MAX_SCAN_BYTES
		|| $meta['scanned_lines'] >= GP_MAX_SCAN_LINES) {
		$meta['capped'] = true;
	}
	fclose($fh);
	return array($rows, $meta);
}

// The log filter fields: filter key => array(row key, type, case-insensitive, optional,
// offers (none)). Types as in panel/filters.php.
// OPTIONAL = absence means NOT KNOWN: country and ASN (no lookup ran / nothing found),
// the outcome status (not captured), the bot verdict (no bot claim). A row without the
// value matches neither "is" nor "is not" (like an unknown country in a rule).
// reason, dev and ovr are NOT optional: no reasons, no device id (a token-less client)
// and no override are known values, so "is not X" includes those rows. (none) works on
// all seven.
function gp_log_filter_spec() {
	return array(
		// The action codes are written in small letters; 'lc' compares without case and keeps the link in small letters (FL-11).
		'act' => array('act', 'choice', 'lc'), 'ovr' => array('ovr', 'choice', false, false, true), 'tok' => array('tok', 'choice'),
		'reason' => array('rs', 'choice', false, false, true), 'sh' => array('sh', 'choice'), 'hold' => array('hold', 'choice'),
		'cc' => array('cc', 'choice', true, true, true), 'asn' => array('asn', 'choice', false, true, true), 'status' => array('_status', 'choice', false, true, true),
		'botv' => array('botv', 'choice', false, true, true),
		'dev' => array('dev', 'ident', false, false, true), 'ip' => array('ip', 'ident'),
		'path' => array('p', 'text'), 'ua' => array('ua', 'text'),
		// Method: GET, POST, ... or free text (always present, so "is not POST" includes every other row).
		'method' => array('m', 'choice', true),
		// IP list membership AT REQUEST TIME, read from the row's reasons (IPL_ALLOW:<id> / IPL_BLOCK:<id>, SH_ prefixed
		// for a monitor list): allow / block / (none) = not listed. ipln = the list id. Derived in gp_log_ipl_kinds().
		'ipl' => array('_ipl', 'choice', true, false, true), 'ipln' => array('_ipln', 'choice', false, false, true),
		// "Would act if enforced" (panel/monitor.php, the same definition as the dashboard's): yes = something switched off would have
		// blocked, limited or challenged it; no_token = the built-in check page of an install in monitor mode (nobody holds a token).
		'wa' => array('_wa', 'choice', false, false, true),
	);
}

// The IP lists a row was a member of when it was logged: array(kinds => ('allow'|'block'), ids => list ids).
// Pure: it reads only the row's reason codes, so it describes the request, not today's list contents.
function gp_log_ipl_kinds(array $row) {
	$kinds = array();
	$ids = array();
	foreach ((isset($row['rs']) && is_array($row['rs'])) ? $row['rs'] : array() as $r) {
		if (is_string($r) && preg_match('/^(?:SH_)?IPL_(ALLOW|BLOCK):(.*)$/', $r, $m)) {
			$k = strtolower($m[1]);
			if (!in_array($k, $kinds, true)) { $kinds[] = $k; }
			if ($m[2] !== '' && !in_array($m[2], $ids, true)) { $ids[] = $m[2]; }
		}
	}
	return array($kinds, $ids);
}

// Whether a row's outcome status is in one of the classes of a "status" filter value.
function gp_log_status_is($row, $want) {
	$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
	if (!$out) { return false; }
	$got = (int)($out['st'] ?? 0);
	if ($want === '2xx') { return $got >= 200 && $got < 300; }
	if ($want === '3xx') { return $got >= 300 && $got < 400; }
	if ($want === '404') { return $got === 404; }
	if ($want === '4xx') { return $got >= 400 && $got < 500 && $got !== 404; }
	if ($want === '5xx') { return $got >= 500; }
	return false;
}

// A decision row against the filter set. Pure. Each field is include ("is" /
// "contains") or exclude ("is not" / "does not contain"); a bare scalar means "is".
// Fields are AND-ed; the score ranges keep no operator.
function gp_log_match(array $row, array $f) {
	if (isset($f['ipl']) || isset($f['ipln'])) { $ik = gp_log_ipl_kinds($row); $row['_ipl'] = $ik[0]; $row['_ipln'] = $ik[1]; }
	if (isset($f['wa'])) { $row['_wa'] = gp_would_act($row) ? array('yes') : (gp_no_token($row) ? array('no_token') : array()); }
	// A row stopped by a block list is written before the GeoIP lookup and has no asn: the network filter looks its address up now
	// (2026.11.47), so a network's stopped requests are found under it too. The log line itself is unchanged.
	if (isset($f['asn']) && !isset($row['asn']) && isset($row['ip'])) { $a = gp_asn_of_ip((string)$row['ip']); if ($a > 0) { $row['asn'] = $a; } }
	foreach (gp_log_filter_spec() as $key => $def) {
		if (!isset($f[$key])) { continue; }
		$fd = gp_filter_def($f[$key]);
		if ($fd === null) { continue; }
		if ($key === 'status') {
			// No joined outcome = no status = absent.
			$has = isset($row['_out']) && is_array($row['_out']) && isset($row['_out']['st']);
			if (!$has) {
				if (!(in_array(GP_FILTER_NONE, $fd['v'], true) && empty($fd['not']))) { return false; }
				continue;
			}
			$hit = false;
			foreach ($fd['v'] as $want) { if ($want !== GP_FILTER_NONE && gp_log_status_is($row, $want)) { $hit = true; break; } }
			if (!empty($fd['not']) ? $hit : !$hit) { return false; }
			continue;
		}
		$actual = isset($row[$def[0]]) ? $row[$def[0]] : '';
		if (is_array($actual) && !in_array($def[0], array('rs', '_ipl', '_ipln', '_wa'), true)) { $actual = ''; }
		if ($def[0] === 'rs') { $actual = array_values(array_filter((array)$actual, 'is_string')); }
		elseif (is_int($actual) || is_float($actual)) { $actual = (string)(int)$actual; }
		if ($key === 'asn' && $actual === '0') { $actual = ''; }          // 0 = looked up, no AS found
		if (!gp_filter_test($def[1], $fd, $actual, !empty($def[2]), !empty($def[3]))) { return false; }
	}
	foreach (array('sc_min' => array('sc', 1), 'sc_max' => array('sc', -1), 'esc_min' => array('esc', 1), 'esc_max' => array('esc', -1)) as $k => $d) {
		if (!isset($f[$k]) || $f[$k] === '') { continue; }
		$v = (int)($row[$d[0]] ?? 0);
		if ($d[1] === 1 ? $v < (int)$f[$k] : $v > (int)$f[$k]) { return false; }
	}
	if ((isset($f['qs']) || isset($f['qp'])) && !gp_qfilter_match($row, $f)) { return false; }
	return true;
}

// Recent rows for one identity, device id or address.
// The overrides list under the kind / identity filters (include or exclude; an
// address also matches a CIDR value). Pure.
function gp_overrides_filter(array $items, array $f) {
	$out = array();
	foreach ($items as $it) {
		if (isset($f['kind']) && !gp_filter_test('choice', $f['kind'], gp_override_base((string)$it['kind']))) { continue; }
		if (isset($f['identity']) && !gp_filter_test('ident', $f['identity'], (string)$it['identity'])) { continue; }
		$out[] = $it;
	}
	return $out;
}

// The rows of one identity (device id or address), newest first, from TODAY and YESTERDAY (2026.12.06). 2026.12.22: the search index
// answers a day it holds (gp_identity_day_index, logsearch.php), with the lines it has not read yet taken from the file; otherwise the day
// file is read by the Request log's pager (gp_logp_page) with one shared time budget, so a busy day (15 MB and more) is streamed through
// instead of stopping after its newest 4 MB. Returns array(rows, days): days = one entry per day, newest first, array(date, state, ts_to,
// source 'index' | 'file') with state
//   all      the whole day was searched       full     enough rows were found (the newest $limit are shown)
//   partial  the time ran out (ts_to: the oldest row reached)
//   cut      the newest part of the day could not be read (ts_to: the newest time that was read; 0 = not known)
//   skipped  no time was left for this day    missing  no log file for this day
//   unneeded the rows found on newer days already filled the list
// $days and $budget are for the self-test; by default today and yesterday by the server's clock, GP_LOGP_FILTER_BUDGET seconds.
function gp_identity_search($identity, $limit = 60, array $extra = array(), ?array $days = null, $budget = null) {
	$days = $days ?? array(date('Ymd'), date('Ymd', strtotime('-1 day')));
	$deadline = microtime(true) + ($budget === null ? GP_LOGP_FILTER_BUDGET : (float)$budget);
	$is_ip = filter_var($identity, FILTER_VALIDATE_IP) !== false;
	$lx = function_exists('gp_lx_state') ? gp_lx_state() : array('mode' => 'fallback');
	$rows = array();
	$info = array();
	foreach ($days as $date) {
		$date = (string)$date;
		$left = $deadline - microtime(true);
		if (!gp_logp_find($date)) { $info[] = array('date' => $date, 'state' => 'missing', 'ts_to' => 0.0, 'source' => 'file'); continue; }
		if (count($rows) >= $limit) { $info[] = array('date' => $date, 'state' => 'unneeded', 'ts_to' => 0.0, 'source' => 'file'); continue; }
		if ($left <= 0) { $info[] = array('date' => $date, 'state' => 'skipped', 'ts_to' => 0.0, 'source' => 'file'); continue; }
		$filter = array_merge($extra, array('date' => $date));
		$filter[$is_ip ? 'ip' : 'dev'] = $identity;
		if ($lx['mode'] === 'index') {
			$hit = null;
			try { $hit = gp_identity_day_index($lx, $identity, $is_ip, $filter, $date, $limit - count($rows), $deadline); }
			catch (\Throwable $e) { $hit = null; }            // a broken or busy index: the file answers
			if ($hit !== null) {
				$rows = array_merge($rows, $hit[0]);
				$info[] = array('date' => $date, 'state' => $hit[1], 'ts_to' => $hit[2], 'source' => 'index');
				continue;
			}
		}
		// One page of a compressed day reads GP_MAX_SCAN_LINES lines at most: go on from where it stopped until the day is searched, the
		// list is full or the time is up. A plain day is bounded by the time alone, so it is one page.
		$opt = array('budget' => $left);
		$cut = false; $read_to = 0.0;
		do {
			list($found, $m) = gp_logp_page($filter, $date, $limit - count($rows), $opt);
			$rows = array_merge($rows, $found);
			if (!empty($m['unread_newer'])) { $cut = true; $read_to = max($read_to, (float)$m['read_to']); }
			$left = $deadline - microtime(true);
			$opt = array('pos' => (int)$m['older_pos'], 'dir' => 'back', 'budget' => $left);
		} while (!empty($m['capped']) && $m['older_pos'] !== null && $left > 0 && count($rows) < $limit);
		$state = $cut ? 'cut' : (!empty($m['capped']) ? 'partial' : (count($rows) >= $limit && $m['older_pos'] !== null ? 'full' : 'all'));
		$info[] = array('date' => $date, 'state' => $state, 'ts_to' => $cut ? $read_to : (float)$m['ts_to'], 'source' => 'file');
	}
	return array(array_slice($rows, 0, $limit), $info);
}

function gp_identity_rows($identity, $limit = 60, array $extra = array()) {
	return gp_identity_search($identity, $limit, $extra)[0];
}

// --------------------------------------------------------------------------
// Redis reads
// --------------------------------------------------------------------------

function gp_redis($reset = false) {
	static $conn = false;
	if ($reset) {
		// Drop the shared connection so the next call reopens a clean one. Used
		// when a SCAN fails mid-reply and may have left unread bytes in the
		// socket, which would otherwise be misread as later commands' replies.
		if ($conn && is_resource($conn)) { gv_redis_close($conn); }
		$conn = false;
		return false;
	}
	if ($conn !== false) { return $conn; }
	$cfg = gp_cfg();
	// The panel asks for the truth, not the request path's cached "Redis is
	// down", so it bypasses the circuit breaker (third argument).
	$conn = gv_redis_connect($cfg['redis'], (string)$cfg['log_dir'], false);
	return $conn;
}

// What the request path last complained about: whether the circuit breaker is
// currently open (Redis marked down) and the newest line of guard-errors.log.
// Read straight from the files the guard writes - no Redis, no outbound calls.
function gp_guard_health() {
	$cfg = gp_cfg();
	$dir = rtrim((string)$cfg['log_dir'], '/\\');
	$out = array('breaker' => false, 'last_error' => '');
	$ttl = isset($cfg['redis']['breaker_ttl']) ? (int)$cfg['redis']['breaker_ttl'] : 5;
	clearstatcache(true, $dir . '/.redis-down');
	$t = @filemtime($dir . '/.redis-down');
	if ($t !== false && $ttl > 0 && (time() - $t) < max($ttl, 60)) { $out['breaker'] = true; }
	$f = $dir . '/guard-errors.log';
	if (is_file($f)) {
		$size = (int)@filesize($f);
		$h = @fopen($f, 'rb');
		if ($h) {
			if ($size > 4096) { fseek($h, -4096, SEEK_END); }
			$tail = (string)stream_get_contents($h);
			fclose($h);
			$lines = array_values(array_filter(explode("\n", $tail), 'strlen'));
			if ($lines) { $out['last_error'] = substr((string)end($lines), 0, 300); }
		}
	}
	return $out;
}

// Where does the data pipeline stand? The panel can only SHOW what the guard
// wrote, so "nothing appears" has a handful of distinct causes that look the
// same on screen. This tells them apart from the filesystem alone (no Redis,
// no outbound request) and returns one verdict:
//
//   no_dir        the log directory does not exist
//   not_writable  it exists but PHP cannot write to it
//   killed        guard.off exists: the guard is switched off and logs nothing
//   never         no log file has ever received a request row
//   quiet         the newest row is more than an hour old
//   ok            a request was logged within the last hour
//
// 'never' and 'quiet' mean the guard is not seeing traffic: not loaded by PHP
// (auto_prepend_file), a stale .user.ini, or pages served from a cache
// without running PHP. docs/03-SETUP.md has the checks.
// The panel's own URL prefix from the web server's SCRIPT_NAME ("/gv-admin/index.php" -> "/gv-admin/"), or '' when it has none (the
// panel is served from the document root, where leaving it out would leave every request out) or is not a plain directory path.
function gp_panel_prefix_of($script_name) {
	$dir = rtrim(str_replace('\\', '/', dirname((string)$script_name)), '/');
	$prefix = $dir . '/';
	if ($dir === '' || $dir === '.' || !preg_match('#^/[A-Za-z0-9._~/-]+/$#', $prefix) || strpos($prefix, '..') !== false) { return ''; }
	return $prefix;
}

// Write the panel's URL prefix to <log_dir>/.panel-path so the guard leaves the panel's page views out of the request log
// (log_skip_panel, on by default): they are not traffic to analyse. The prefix comes from the web server's SCRIPT_NAME, never from
// the client, and the file is rewritten only when it changes. Best effort: a panel that cannot write it just stays in the log.
// $script_name / $allow_cli exist for the self-test; from the command line (cron, tests) nothing is written.
function gp_note_panel_prefix($script_name = null, $allow_cli = false) {
	if (PHP_SAPI === 'cli' && !$allow_cli) { return false; }
	try {
		$prefix = gp_panel_prefix_of($script_name === null ? (isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '') : $script_name);
		if ($prefix === '') { return false; }
		$cfg = gp_cfg();
		if ((string)$cfg['log_dir'] === '' || !is_dir((string)$cfg['log_dir'])) { return false; }
		// .panel-prefix: the same prefix for the monitoring exclusions ("hide the panel's own requests", Dashboard / Live / Logs), whether or not
		// the guard skips them; .panel-path (below) is what the GUARD reads, and only while log_skip_panel is on.
		$pfile = rtrim((string)$cfg['log_dir'], '/\\') . '/.panel-prefix';
		$pcur = @file_get_contents($pfile, false, null, 0, 202);
		if (!is_string($pcur) || trim($pcur) !== $prefix) { @file_put_contents($pfile, $prefix . "\n", LOCK_EX); }
		if (empty($cfg['log_skip_panel'])) { return false; }
		$file = rtrim((string)$cfg['log_dir'], '/\\') . '/.panel-path';
		$cur = @file_get_contents($file, false, null, 0, 202);
		if (is_string($cur) && trim($cur) === $prefix) { return true; }
		return @file_put_contents($file, $prefix . "\n", LOCK_EX) !== false;
	} catch (\Throwable $e) {
		return false;
	}
}

// Log storage for the dashboard: how big the logs are, how much disk is left,
// and whether guard-logrotate.sh is running. Reads directory metadata and the
// one-line logs/.last-rotate marker; never opens a log file.
// warnings: rotate_never, rotate_stale, rotate_failed, disk_low, over_cap.
function gp_log_storage($now = null) {
	$now = $now === null ? time() : (int)$now;
	$cfg = gp_cfg();
	$dir = rtrim((string)$cfg['log_dir'], '/\\');
	$out = array('dir' => $dir, 'total' => 0, 'today' => 0, 'live_files' => 0, 'archives' => 0,
		'oldest' => '', 'free' => null, 'disk' => null, 'min_free_mb' => (int)$cfg['log_min_free_mb'],
		'max_mb' => (int)$cfg['log_max_mb'], 'retention_days' => (int)$cfg['log_retention_days'],
		'skip_paths' => (array)$cfg['log_skip_paths'], 'rotate' => null, 'warnings' => array(),
		'avg_day' => 0, 'projected' => 0, 'projection_estimated' => 0, 'store' => gp_analyzer_store_bytes(),
		'waiting_days' => 0, 'waiting_bytes' => 0, 'waiting_reason' => '', 'failed_notes' => '');
	if (!is_dir($dir)) { return $out; }
	$today = 'guard-' . date('Ymd', $now) . '.jsonl';
	$oldest_old = 0;
	$gz_days = array();
	$plain_days = array();
	foreach ((array)glob($dir . '/guard-*') as $file) {
		if (!is_file($file) || is_link($file)) { continue; }
		$size = (int)@filesize($file);
		$name = basename($file);
		$out['total'] += $size;
		if (preg_match('/^guard-(\d{8})\.jsonl(\.gz)?$/', $name, $mday) && $name !== $today) {
			if (isset($mday[2])) { $gz_days[$mday[1]] = (isset($gz_days[$mday[1]]) ? $gz_days[$mday[1]] : 0) + $size; }
			else { $plain_days[$mday[1]] = $size; }
		}
		if ($name === $today) { $out['today'] = $size; }
		if (substr($name, -6) === '.jsonl') {
			$out['live_files']++;
			// A finished day still uncompressed two days later means no rotation ran.
			$mt = (int)@filemtime($file);
			if ($name !== $today && $mt > 0 && ($now - $mt) > 2 * 86400) { $oldest_old = max($oldest_old, 1); }
		} elseif (substr($name, -9) === '.jsonl.gz') {
			$out['archives']++;
			$day = substr($name, 6, 8);
			if ($out['oldest'] === '' || strcmp($day, $out['oldest']) < 0) { $out['oldest'] = $day; }
		}
	}
	// What the retention will cost: every closed day counted at its COMPRESSED size (a day still waiting for rotation at the size it will have),
	// averaged over the last seven, times the days kept.
	$proj = gp_log_projection_days($gz_days, $plain_days, (int)$out['retention_days'], $dir);
	$out['avg_day'] = $proj['avg_day'];
	$out['projected'] = $proj['projected'];
	$out['projection_estimated'] = $proj['estimated'];
	$out['waiting_days'] = count($plain_days);
	$out['waiting_bytes'] = (int)array_sum($plain_days);
	$free = @disk_free_space($dir);
	$disk = @disk_total_space($dir);
	$out['free'] = $free === false ? null : (float)$free;
	$out['disk'] = $disk === false ? null : (float)$disk;
	$raw = @file_get_contents($dir . '/.last-rotate');
	$rot = is_string($raw) ? json_decode(trim($raw), true) : null;
	if (is_array($rot) && isset($rot['ts']) && is_numeric($rot['ts'])) { $out['rotate'] = $rot; }
	if ($out['waiting_days'] > 0) {
		$out['waiting_reason'] = gp_log_waiting_reason($out['rotate'], $now);
		$lr = gp_job_status_read_light('logrotate');
		if ($lr !== null && isset($lr['failed_notes'])) { $out['failed_notes'] = (string)$lr['failed_notes']; }
	}

	if ($out['rotate'] === null) {
		if ($oldest_old || $out['live_files'] > 2) { $out['warnings'][] = 'rotate_never'; }
	} else {
		if ($now - (int)$out['rotate']['ts'] > 2 * 86400) { $out['warnings'][] = 'rotate_stale'; }
		if (!empty($out['rotate']['failures'])) { $out['warnings'][] = 'rotate_failed'; }
	}
	if ($out['free'] !== null && $out['min_free_mb'] > 0 && $out['free'] < $out['min_free_mb'] * 1048576) {
		$out['warnings'][] = 'disk_low';
	}
	if ($out['max_mb'] > 0 && $out['total'] > $out['max_mb'] * 1048576) { $out['warnings'][] = 'over_cap'; }
	return $out;
}

// What the retention will cost, from per-day sizes only: the average size of the last seven finished days times the days kept. A forecast,
// not a limit. (Kept for the callers that have one table of sizes; the panel uses gp_log_projection_days below.)
function gp_log_projection_from(array $per_day, $retention_days) {
	krsort($per_day);
	$recent = array_slice($per_day, 0, 7);
	if (!$recent) { return array('avg_day' => 0, 'projected' => 0); }
	$avg = (int)(array_sum($recent) / count($recent));
	return array('avg_day' => $avg, 'projected' => $avg * max(1, (int)$retention_days));
}

// The size a plain log compresses to, as a fraction (0..1): the total of the newest archives over the uncompressed size gzip recorded in them
// (the last four bytes of a .gz file, modulo 4 GiB, read with one seek each). 0.12 when there is no archive to measure (JSON log lines
// compress about 8 to 1).
function gp_log_gz_ratio($dir, array $gz_days) {
	krsort($gz_days);
	$packed = 0; $raw = 0;
	foreach (array_slice(array_keys($gz_days), 0, 5) as $day) {
		$f = $dir . '/guard-' . $day . '.jsonl.gz';
		$size = (int)@filesize($f);
		$fh = $size > 18 ? @fopen($f, 'rb') : false;
		if (!$fh) { continue; }
		fseek($fh, -4, SEEK_END);
		$b = (string)fread($fh, 4);
		fclose($fh);
		if (strlen($b) !== 4) { continue; }
		$isize = (int)unpack('V', $b)[1];
		if ($isize > 0) { $packed += $size; $raw += $isize; }
	}
	return $raw > 0 ? max(0.01, min(1.0, $packed / $raw)) : 0.12;
}

// The projection on COMPRESSED sizes. $gz = day => size of its archive, $plain = day => size of a finished day that still waits for
// compression (estimated at size x ratio). Returns avg_day, projected, estimated (how many of the averaged days are estimates), ratio.
function gp_log_projection_days(array $gz, array $plain, $retention_days, $dir = '') {
	$ratio = ($plain && $dir !== '') ? gp_log_gz_ratio($dir, $gz) : 0.12;
	$days = $gz;
	$est = array();
	foreach ($plain as $day => $bytes) {
		if (isset($days[$day])) { continue; }          // both exist: the archive is the day (a half-finished rotation)
		$days[$day] = (int)round($bytes * $ratio);
		$est[$day] = true;
	}
	krsort($days);
	$recent = array_slice($days, 0, 7, true);
	if (!$recent) { return array('avg_day' => 0, 'projected' => 0, 'estimated' => 0, 'ratio' => $ratio); }
	$avg = (int)(array_sum($recent) / count($recent));
	return array('avg_day' => $avg, 'projected' => $avg * max(1, (int)$retention_days),
		'estimated' => count(array_intersect_key($recent, $est)), 'ratio' => $ratio);
}

// Why closed days are still plain: the rotation's own reason (its skipped_notes), else what the timing says. A short text, never HTML.
function gp_log_waiting_reason($rot, $now) {
	$lr = gp_job_status_read_light('logrotate');
	$notes = ($lr !== null && isset($lr['skipped_notes'])) ? trim((string)$lr['skipped_notes']) : '';
	if ($notes !== '') { return $notes; }
	if ($rot === null) { return 'the rotation has not run yet'; }
	return ($now - (int)$rot['ts'] > 2 * 86400) ? 'the last rotation run was more than two days ago' : 'no reason recorded: it is compressed at the next rotation run';
}

// The "result" object of a job's status file, or null. Light: one small file.
function gp_job_status_read_light($job) {
	$p = (function_exists('gp_status_dir') ? gp_status_dir() : gp_analyzer_dir()) . '/.jobstatus-' . $job . '.json';
	$raw = @file_get_contents($p);
	$d = is_string($raw) ? json_decode($raw, true) : null;
	$r = (is_array($d) && isset($d['result_json']) && is_string($d['result_json'])) ? json_decode($d['result_json'], true) : null;
	return is_array($r) ? $r : null;
}

// The same forecast for the Settings page, from the file names and sizes alone (no marker file, no disk figures).
function gp_log_projection($now = null) {
	$now = $now === null ? time() : (int)$now;
	$cfg = gp_cfg();
	$dir = rtrim((string)$cfg['log_dir'], '/\\');
	$gz = array(); $plain = array();
	foreach ((array)glob($dir . '/guard-*') as $file) {
		if (!is_file($file) || is_link($file)) { continue; }
		if (preg_match('/^guard-(\d{8})\.jsonl(\.gz)?$/', basename($file), $m) && $m[1] !== date('Ymd', $now)) {
			if (isset($m[2])) { $gz[$m[1]] = (isset($gz[$m[1]]) ? $gz[$m[1]] : 0) + (int)@filesize($file); } else { $plain[$m[1]] = (int)@filesize($file); }
		}
	}
	$out = gp_log_projection_days($gz, $plain, (int)$cfg['log_retention_days'], $dir);
	$out['retention_days'] = (int)$cfg['log_retention_days'];
	return $out;
}

// Bytes the analyzer's incremental log store holds (analyzer/rowstore and analyzer/daily): derived data, rebuilt from the logs if deleted.
function gp_analyzer_store_bytes() {
	$total = 0;
	foreach (array('rowstore', 'daily') as $d) {
		foreach ((array)glob(gp_analyzer_dir() . '/' . $d . '/*') as $f) {
			if (is_file($f)) { $total += (int)@filesize($f); }
		}
	}
	return $total;
}

// Bytes for people: "1.4 GB". Binary units, Latin digits.
function gp_bytes($n) {
	$n = (float)$n;
	foreach (array('B', 'KB', 'MB', 'GB', 'TB') as $i => $unit) {
		if ($n < 1024 || $unit === 'TB') { return gp_num($n, $i === 0 ? 0 : 1) . ' ' . $unit; }
		$n /= 1024;
	}
	return gp_num($n) . ' TB';
}

function gp_pipeline_status($now = null) {
	$now = $now === null ? time() : (int)$now;
	$cfg = gp_cfg();
	$dir = rtrim((string)$cfg['log_dir'], '/\\');
	$out = array('verdict' => 'never', 'dir' => $dir, 'writable' => false, 'last_ts' => 0.0,
		'last_age' => null, 'file' => '', 'bytes' => 0, 'days' => 0, 'killed' => false);
	$out['killed'] = gp_killswitch_on();
	if (!is_dir($dir)) { $out['verdict'] = 'no_dir'; return $out; }
	$out['writable'] = is_writable($dir);
	if (!$out['writable']) { $out['verdict'] = 'not_writable'; return $out; }
	$dates = gp_log_dates(30);
	$out['days'] = count($dates);
	foreach ($dates as $date) {
		$file = $dir . '/guard-' . $date . '.jsonl';
		$size = @filesize($file);
		if ($size === false || $size < 1) { continue; }
		$h = @fopen($file, 'rb');
		if (!$h) { continue; }
		if ($size > 16384) { fseek($h, -16384, SEEK_END); }
		$tail = (string)stream_get_contents($h);
		fclose($h);
		$lines = explode("\n", $tail);
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			$row = json_decode(trim($lines[$i]), true);
			if (is_array($row) && isset($row['ts']) && is_numeric($row['ts'])) {
				$out['last_ts'] = (float)$row['ts'];
				$out['file'] = basename($file);
				$out['bytes'] = (int)$size;
				break;
			}
		}
		if ($out['last_ts'] > 0) { break; }
	}
	if ($out['last_ts'] > 0) {
		$out['last_age'] = max(0, $now - (int)$out['last_ts']);
		$out['verdict'] = $out['last_age'] <= 3600 ? 'ok' : 'quiet';
	}
	// A switched-off guard explains silence better than anything else does.
	if ($out['killed'] && $out['verdict'] !== 'ok') { $out['verdict'] = 'killed'; }
	return $out;
}

// Is the guard's data reachable by an ordinary web request? True when the
// repository root or the log directory sits inside the document root, which is
// the layout docs/03-SETUP.md warns against (the .htaccess files are a safety
// net, not the plan). Cheap, filesystem-only, no outbound request. Returns the
// list of offending paths (empty = fine or unknown).
function gp_exposure_paths($docroot, array $paths) {
	$root = $docroot !== '' ? @realpath($docroot) : false;
	if ($root === false || $root === '') { return array(); }
	$root = rtrim(str_replace('\\', '/', $root), '/');
	$out = array();
	foreach ($paths as $path) {
		$real = @realpath((string)$path);
		if ($real === false) { continue; }
		$real = str_replace('\\', '/', $real);
		if ($real === $root || strncmp($real, $root . '/', strlen($root) + 1) === 0) { $out[] = $real; }
	}
	return $out;
}

function gp_exposure_warning() {
	$cfg = gp_cfg();
	$docroot = isset($_SERVER['DOCUMENT_ROOT']) ? (string)$_SERVER['DOCUMENT_ROOT'] : '';
	return gp_exposure_paths($docroot, array(dirname(__DIR__), (string)$cfg['log_dir']));
}

// Read-only description of how the guard reaches Redis, for the dashboard.
// Deliberately built field by field: the password and username are NEVER part
// of this array, only whether authentication is configured.
function gp_redis_info() {
	$cfg = gp_cfg();
	$r = isset($cfg['redis']) && is_array($cfg['redis']) ? $cfg['redis'] : array();
	$socket = isset($r['socket']) ? trim((string)$r['socket']) : '';
	return array(
		'endpoint' => $socket !== '' ? $socket
			: (isset($r['host']) ? (string)$r['host'] : '127.0.0.1') . ':' . (isset($r['port']) ? (int)$r['port'] : 6379),
		'db'       => isset($r['db']) ? (int)$r['db'] : 0,
		'prefix'   => isset($r['prefix']) ? (string)$r['prefix'] : '',
		'auth'     => (isset($r['password']) && (string)$r['password'] !== ''),
	);
}

function gp_redis_up() {
	$conn = gp_redis();
	return $conn ? true : false;
}

// Every gv: verdict touching one identity. This is what makes the identity page
// the first thing to open when a customer reports being blocked.
function gp_identity_verdicts($identity) {
	$out = array('rep' => null, 'ml' => null, 'clf' => null, 'botok' => false,
		'botbad' => false, 'honeypot' => false, 'allow_ttl' => null, 'deny_ttl' => null,
		'challenge_ttl' => null, 'captcha_ttl' => null, 'captcha_type' => '');
	$conn = gp_redis();
	if (!$conn) { return $out; }
	$rep = gv_r_get($conn, gv_key('rep:' . $identity));
	if (is_string($rep) && is_numeric($rep)) { $out['rep'] = (int)$rep; }
	$ml = gv_r_get($conn, gv_key('ml:' . $identity));
	if (is_string($ml) && is_numeric($ml)) { $out['ml'] = (int)$ml; }
	$clf = gv_r_get($conn, gv_key('clf:' . $identity));
	if (is_string($clf) && is_numeric($clf)) { $out['clf'] = (int)$clf; }
	$out['botok'] = gv_r_get($conn, gv_key('botok:' . $identity)) === '1';
	$out['botbad'] = gv_r_get($conn, gv_key('botbad:' . $identity)) === '1';
	// The honeypot mark is kept per device (hpd), per IPv6 /64 or IPv4 address (hpn); hp:<ip> is what releases before 2026.11.39 wrote.
	$out['honeypot'] = gv_r_get($conn, gv_key('hpd:' . $identity)) === '1' || gv_r_get($conn, gv_key('hpn:' . gv_ip_net($identity))) === '1'
		|| gv_r_get($conn, gv_key('hp:' . $identity)) === '1';
	if (gv_r_get($conn, gv_key('allow:' . $identity)) === '1') {
		$out['allow_ttl'] = gp_ttl(gv_key('allow:' . $identity));
	}
	if (gv_r_get($conn, gv_key('deny:' . $identity)) === '1') {
		$out['deny_ttl'] = gp_ttl(gv_key('deny:' . $identity));
	}
	$chal = gv_r_get($conn, gv_key('chal:' . $identity));
	$ck = gp_override_kind_of($chal);
	if ($ck !== '') { $out[$ck === 'challenge' ? 'challenge_ttl' : 'captcha_ttl'] = gp_ttl(gv_key('chal:' . $identity)); $out['captcha_type'] = gp_override_type($ck); $out['captcha_else'] = gp_override_else($ck); }
	return $out;
}

function gp_ttl($key) {
	$conn = gp_redis();
	if (!$conn) { return null; }
	$ttl = gv_redis_cmd($conn, array('TTL', $key));
	if ($ttl === false || $ttl === null) { return null; }
	$ttl = (int)$ttl;
	return $ttl >= 0 ? $ttl : null;
}

// Active operator overrides, bounded.
// $filter (FL-6, 2026.11.53): the page's kind / identity filter, applied DURING the scan, so the $limit entries kept are the first
// $limit that match (the list used to stop at 200 keys and filter afterwards: a match past the 200th was never shown). $meta gets
// 'scanned' (keys read) and 'capped' (true when the scan stopped at $limit matches: more may exist).
function gp_overrides_list($limit = 200, array $filter = array(), &$meta = null) {
	$out = array();
	$meta = array('scanned' => 0, 'capped' => false);
	$conn = gp_redis();
	if (!$conn) { return $out; }
	// Deny first: a block that is hurting customers must never be the entry that
	// fell off the end of the list. And scan until Redis says the keyspace is
	// done (bounded by time, not by a fixed number of steps): with a few hundred
	// thousand counter keys in Redis the old 64-step limit ended before it had
	// seen the overrides at all, and the page showed none.
	$deadline = microtime(true) + 2.0;
	foreach (array('deny', 'chal', 'allow') as $kind) {
		$cursor = '0';
		$guard = 0;
		do {
			$reply = gp_scan($conn, $cursor, gv_key($kind . ':') . '*');
			if ($reply === null) { break; }
			list($cursor, $keys) = $reply;
			// One pipelined round trip for the whole SCAN page: the TTL of every key and, for the challenge kind, its value (which says
			// CAPTCHA or JavaScript). It was one GET and one TTL round trip per override.
			$cmds = array();
			foreach ($keys as $key) {
				$cmds[] = array('TTL', $key);
				if ($kind === 'chal') { $cmds[] = array('GET', $key); }
			}
			$rep = $cmds ? gv_redis_pipeline($conn, $cmds) : array();
			$at = 0;
			foreach ($keys as $key) {
				$identity = substr($key, strlen(gv_key($kind . ':')));
				$name = $kind;
				$ttl = is_array($rep) && isset($rep[$at]) ? $rep[$at] : null;
				$at++;
				if ($kind === 'chal') {
					$val = is_array($rep) && isset($rep[$at]) ? $rep[$at] : null;
					$at++;
					$name = gp_override_kind_of($val) ?: 'challenge';
				}
				$ttl = ($ttl === false || $ttl === null) ? null : (int)$ttl;
				$meta['scanned']++;
				$it = array('kind' => $name, 'identity' => $identity, 'ttl' => ($ttl !== null && $ttl >= 0) ? $ttl : null);
				if ($filter && !gp_overrides_filter(array($it), $filter)) { continue; }
				$out[] = $it;
				if (count($out) >= $limit) { $meta['capped'] = true; return $out; }
			}
			$guard++;
		} while ($cursor !== '0' && microtime(true) < $deadline);
	}
	return $out;
}

// One spelling per address, the same one the guard keys on (gv_ip_canon), so an
// override typed as 2001:DB8::5 or ::ffff:1.2.3.4 lands on the key the guard
// reads. A device id or anything that is not an address is returned unchanged.
function gp_identity_canon($identity) {
	$identity = (string)$identity;
	if (filter_var($identity, FILTER_VALIDATE_IP) !== false) { return gv_ip_canon($identity); }
	return $identity;
}

// One SCAN step. Returns array(next_cursor, keys) or null. The shared client
// parses multi-bulk replies, and a transport failure closes the connection
// (fail-fast), so a bad reply can never be read as a later command's answer;
// gp_redis(true) just forgets the dead handle so the next call reconnects.
function gp_scan($conn, $cursor, $pattern) {
	if (!$conn) { return null; }
	$r = gv_redis_cmd($conn, array('SCAN', (string)$cursor, 'MATCH', $pattern, 'COUNT', '200'));
	if (!is_array($r) || count($r) !== 2 || !is_array($r[1])) {
		if (!gv_redis_alive($conn)) { gp_redis(true); }
		return null;
	}
	return array((string)$r[0], array_map('strval', $r[1]));
}

// Write an operator override. Mirrors analyzer/ctl.py exactly, including the
// 30-day ceiling: an override without an expiry is a config change in disguise.
define('GP_OVERRIDE_MAX_TTL', 2592000);

// True when a temporary block, browser check or CAPTCHA is active: those act whatever the switches say. False without Redis (nothing can
// act then), null when the keys could not all be read in time. The answer is remembered for a minute in the panel's data folder; a change
// made in the panel forgets it.
function gp_temp_stops_active($now = null) {
	$now = $now === null ? time() : (int)$now;
	// An unreachable Redis is an expected answer here (no temporary decision is enforced without it), on every page: its
	// suppressed connect warning is kept away from a site-wide error handler too.
	set_error_handler(function () { return true; });
	try { $conn = gp_redis(); } finally { restore_error_handler(); }
	if (!$conn) { return false; }
	$c = gp_derived_read('tempstops');
	if ($c !== null && $now >= (int)($c['at'] ?? 0) && $now - (int)($c['at'] ?? 0) < 60) { return $c['on'] ?? null; }
	$deadline = microtime(true) + 0.5;
	$found = false;
	$complete = true;
	foreach (array('deny', 'chal') as $kind) {
		$cursor = '0';
		do {
			$r = gv_redis_cmd($conn, array('SCAN', $cursor, 'MATCH', gv_key($kind . ':') . '*', 'COUNT', '1000'));
			if (!is_array($r) || count($r) !== 2 || !is_array($r[1])) { return null; }
			$cursor = (string)$r[0];
			if ($r[1]) { $found = true; break 2; }
		} while ($cursor !== '0' && microtime(true) < $deadline);
		if ($cursor !== '0') { $complete = false; }
	}
	$on = $found ? true : ($complete ? false : null);
	gp_derived_write('tempstops', array('at' => $now, 'on' => $on));
	return $on;
}
function gp_temp_stops_forget() { @unlink(gv_panel_data_path('tempstops.json')); }

// The Redis key and value of an override kind for an identity.
function gp_override_key($kind, $identity) {
	$b = gp_override_base($kind); $t = gp_override_type($kind);
	return array(gv_key(($b === 'challenge' || $b === 'captcha' ? 'chal' : $b) . ':' . $identity), $t !== '' ? 'c:' . gv_ct_codes()[$t] . (gp_override_else($kind) !== '' ? ':' . gp_override_else($kind)[0] : '') : ($b === 'captcha' ? 'c' : '1'));
}

function gp_override_set($kind, $identity, $ttl) {
	if (!gp_override_kind_ok($kind)) { return false; }
	$identity = gp_identity_canon(is_string($identity) ? $identity : '');
	if ($identity === '' || strlen($identity) > 128) { return false; }
	if (!preg_match('/^[A-Za-z0-9._:-]+$/', $identity)) { return false; }
	$ttl = (int)$ttl;
	if ($ttl < 60 || $ttl > GP_OVERRIDE_MAX_TTL) { return false; }
	$conn = gp_redis();
	if (!$conn) { return false; }
	$kv = gp_override_key($kind, $identity);
	gp_temp_stops_forget();
	return gv_r_setex($conn, $kv[0], $ttl, $kv[1]) === 'OK';
}

// What one key family holds for an identity now: array(kind ('' when none), seconds left), or null without Redis.
function gp_override_peek($kind, $identity) {
	$conn = gp_redis();
	if (!$conn || $identity === '') { return null; }
	$kv = gp_override_key($kind, $identity);
	$v = gv_r_get($conn, $kv[0]);
	if ($v === null || $v === false) { return array('', 0); }
	$ttl = (int)gv_redis_cmd($conn, array('TTL', $kv[0]));
	$b = gp_override_base($kind);
	$prev = $b === 'challenge' || $b === 'captcha' ? (gp_override_kind_of($v) ?: 'challenge') : $kind;
	return array($prev, max(0, $ttl));
}

// Undo of a decision: put back what the key family of $kind held before ($prev_kind '' = nothing, the key is removed). Audit-logged.
function gp_override_restore($identity, $kind, $prev_kind, $prev_ttl, $actor, $ip) {
	$identity = gp_identity_canon(is_string($identity) ? $identity : '');
	$conn = gp_redis();
	if (!$conn || !gp_override_kind_ok($kind) || $identity === '' || !preg_match('/^[A-Za-z0-9._:-]+$/', $identity)) { return false; }
	$family = function ($k) { $k = gp_override_base($k); return $k === 'captcha' ? 'challenge' : $k; };
	gp_temp_stops_forget();
	if ($prev_kind === '' || $prev_ttl < 1) {
		$kv = gp_override_key($kind, $identity);
		if (!is_int(gv_redis_cmd($conn, array('DEL', $kv[0])))) { return false; }
	} else {
		if (!gp_override_kind_ok($prev_kind) || $family($prev_kind) !== $family($kind)) { return false; }
		$kv = gp_override_key($prev_kind, $identity);
		if (gv_r_setex($conn, $kv[0], min((int)$prev_ttl, GP_OVERRIDE_MAX_TTL), $kv[1]) !== 'OK') { return false; }
	}
	gp_audit_append(array('event' => 'override_undo', 'actor' => $actor, 'ip' => $ip, 'key' => $identity, 'old' => array('kind' => $kind), 'new' => array('kind' => $prev_kind)));
	return true;
}

// Change the time left of an override that exists (extend or shorten). Returns true when the key was there and was changed.
function gp_override_retime($kind, $identity, $ttl) {
	if (!gp_override_kind_ok($kind)) { return false; }
	$identity = gp_identity_canon(is_string($identity) ? $identity : '');
	$ttl = (int)$ttl;
	if ($identity === '' || !preg_match('/^[A-Za-z0-9._:-]+$/', $identity) || $ttl < GP_OVERRIDE_MIN_TTL || $ttl > GP_OVERRIDE_MAX_TTL) { return false; }
	$conn = gp_redis();
	if (!$conn) { return false; }
	$kv = gp_override_key($kind, $identity);
	if (gv_r_get($conn, $kv[0]) !== $kv[1]) { return false; }          // gone or another kind: nothing to change
	return (int)gv_redis_cmd($conn, array('EXPIRE', $kv[0], (string)$ttl)) === 1;
}

function gp_override_clear($identity) {
	gp_temp_stops_forget();
	$conn = gp_redis();
	if (!$conn) { return false; }
	if (!is_string($identity) || !preg_match('/^[A-Za-z0-9._:-]+$/', $identity)) { return false; }
	// The number of keys removed (0 when there was nothing to remove: the page says so, ui-audit F-10), or false on a bad identity or
	// no Redis.
	$n = 0;
	foreach (array('allow:', 'deny:', 'chal:') as $p) {
		$r = gv_redis_cmd($conn, array('DEL', gv_key($p . $identity)));
		$n += is_int($r) ? $r : 0;
	}
	return $n;
}

// --------------------------------------------------------------------------
// Kill switch
// --------------------------------------------------------------------------

function gp_killswitch_path() {
	return dirname(__DIR__) . '/guard.off';
}

function gp_killswitch_on() {
	return is_file(gp_killswitch_path());
}

function gp_killswitch_set($stop) {
	if ($stop) {
		return @file_put_contents(gp_killswitch_path(),
			"Created from the admin panel.\n") !== false;
	}
	if (!is_file(gp_killswitch_path())) { return true; }
	return @unlink(gp_killswitch_path());
}
