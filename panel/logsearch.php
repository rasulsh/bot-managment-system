<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }
require_once __DIR__ . '/shell.php';        // the rows and states of Traffic are drawn with its icons and words

// Search of the Request log index (panel/logindex.php): every retained day at once, newest first, read only.
//
// The filter set is the Request log's own (gp_logs_filter_from_request) and means exactly what it means on the JSONL pager:
//   1. Each filter is turned into SQL where that is exact (gp_lx_plan): action, address (exact or CIDR), device, user agent and path
//      (contains), method, country, network, HTTP status, bot verdict, token, override, shadow, holdout, reasons, IP list kind, query string
//      (contains / is / does not contain) and the score ranges. User values are always bound parameters; LIKE wildcards in them are escaped.
//   2. Every row the SQL returns is rebuilt as a log row and checked again with gp_log_match() and the exclusions (gp_monitor_hidden), so a
//      filter SQL cannot express (would act, a query-string regex or parameter, an ASN looked up live) still means the same thing.
//   3. One index leads the scan (gp_lx_plan 'drive'): the address, the device, the user agents or paths that contain the text, or the action
//      (any but allow); else the primary key, which is the time order. The scan walks back in time in windows of ids (an id is the time in
//      ms * 1024), each one statement with ORDER BY id DESC LIMIT k, sized from the time the previous window took. So no statement is long,
//      a search has a time budget (GP_LXS_BUDGET) and the page says how far back it got when the budget ends first.
//   4. Keyset pagination: the next page starts below the id of the last row shown (before=<id>), never with OFFSET. New rows that arrive
//      between two pages have higher ids, so they never move a row from one page to the next.
//   5. The total is counted on the first page only, up to GP_LXS_COUNT_CAP ("10,000+").

define('GP_LXS_PAGE', 100);
define('GP_LXS_COUNT_CAP', 10000);
define('GP_LXS_BUDGET', 2.0);          // seconds one page may spend scanning
define('GP_LXS_COUNT_BUDGET', 0.8);    // seconds the first page may spend counting
define('GP_LXS_IN_MAX', 200);          // ids bound in an IN list; more go into a TEMP table
define('GP_LXS_DRIVE_MAX', 5000);      // matching user agents / paths / addresses a term may have and still lead through its index
define('GP_LXS_W0', 600000 * GP_LX_ID_MUL);   // the first window: 10 minutes

// LIKE pattern for "contains $v": % _ and \ are escaped (ESCAPE '\').
function gp_lxs_like($v) {
	return '%' . strtr((string)$v, array('\\' => '\\\\', '%' => '\\%', '_' => '\\_')) . '%';
}

// The id range of an address range: array(lo, hi) of ips.ipx, or null when $cidr is not one (gp_filter_in_cidr matches nothing then).
function gp_lxs_cidr_range($cidr) {
	$slash = strpos($cidr, '/');
	if ($slash === false) { return null; }
	$b = @inet_pton(substr($cidr, 0, $slash));
	$tail = substr($cidr, $slash + 1);
	if ($b === false || $tail === '' || !ctype_digit($tail) || (int)$tail > strlen($b) * 8) { return null; }
	$bits = (int)$tail; $lo = ''; $hi = '';
	for ($i = 0; $i < strlen($b); $i++) {
		$keep = max(0, min(8, $bits - $i * 8));
		$mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
		$lo .= chr(ord($b[$i]) & $mask);
		$hi .= chr((ord($b[$i]) & $mask) | (~$mask & 0xFF));
	}
	$p = strlen($b) === 4 ? '4' : '6';
	return array($p . bin2hex($lo), $p . bin2hex($hi));
}

// Whether the ASN filter looks an address up live (gp_log_match does when a row has no asn and the ASN database exists).
function gp_lxs_asn_live() {
	return function_exists('gv_geo_asn') && function_exists('gv_geo_file') && defined('GV_GEO_ASN') && is_file(gv_geo_file(GV_GEO_ASN));
}

// The SQL plan of a filter set. Returns array(
//   none    true when nothing can match (an address no row has, a broken regex ...): no query runs
//   conds   SQL conditions on `r` (AND-ed), params their bound values in order
//   drive   array(kind, index, cond, params) of the leading index, or null (primary key)
//   exact   true when every filter is in the SQL (the PHP check then changes nothing and the count is exact)
//   terms   the filter keys that are in the SQL, php the keys checked in PHP only
//   temps   TEMP tables made for long id lists
// )
function gp_lx_plan($db, array $f) {
	$plan = array('none' => false, 'conds' => array(), 'params' => array(), 'drive' => null, 'exact' => true, 'terms' => array(), 'php' => array(), 'temps' => array(), 'cand' => array());
	$add = function ($sql, array $p = array()) use (&$plan) { $plan['conds'][] = $sql; foreach ($p as $v) { $plan['params'][] = $v; } };
	$ph = function ($n) { return implode(', ', array_fill(0, $n, '?')); };
	// "col IN (ids)" for ids from the index itself: bound when few, else a TEMP table.
	$in_ids = function ($col, array $ids, $not) use ($db, &$plan, $ph) {
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids) { return array($not ? '1' : '0', array()); }
		if (count($ids) <= GP_LXS_IN_MAX) { return array($col . ($not ? ' NOT IN (' : ' IN (') . $ph(count($ids)) . ')', $ids); }
		$t = 'lx_m' . count($plan['temps']);
		$db->temp(function ($db) use ($t, $ids) {
			$db->sql('CREATE TEMP TABLE IF NOT EXISTS ' . $t . ' (id INTEGER PRIMARY KEY)');
			$db->sql('DELETE FROM temp.' . $t);
			$db->sql('BEGIN');
			foreach (array_chunk($ids, 200) as $ch) { $db->run('INSERT OR IGNORE INTO temp.' . $t . ' (id) VALUES ' . implode(', ', array_fill(0, count($ch), '(?)')), $ch); }
			$db->sql('COMMIT');
		});
		$plan['temps'][] = $t;
		return array($col . ($not ? ' NOT IN' : ' IN') . ' (SELECT id FROM temp.' . $t . ')', array());
	};
	// A choice field: $hv = SQL that is true when the row has one of the values (never NULL), $he = SQL true when the row's value is empty.
	// Non-optional field: empty is a value of its own ((none)). Optional field: an empty row matches neither "is" nor "is not" (only "is (none)").
	$choice = function ($hv, array $hvp, $he, $none, $not, $optional) {
		if (!$not) { return array('(' . $hv . ($none ? ' OR ' . $he : '') . ')', $hvp); }
		if ($optional) { return array('(NOT (' . $he . ') AND NOT (' . $hv . '))', $hvp); }
		return array('NOT (' . $hv . ($none ? ' OR ' . $he : '') . ')', $hvp);
	};
	$spec = gp_log_filter_spec();
	foreach ($f as $key => $raw) {
		if ($key === 'date' || in_array($key, array('sc_min', 'sc_max', 'esc_min', 'esc_max', 'qs', 'qp'), true)) { continue; }
		if (!isset($spec[$key])) { continue; }
		$fd = gp_filter_def($raw);
		if ($fd === null) { continue; }
		$not = !empty($fd['not']);
		$none = in_array(GP_FILTER_NONE, $fd['v'], true);
		$vals = array_values(array_filter($fd['v'], function ($v) { return $v !== GP_FILTER_NONE; }));
		switch ($key) {
			case 'ip':
				$ids = array(); $exact = array();
				foreach ($vals as $v) {
					if (strpos($v, '/') !== false) {
						$rg = gp_lxs_cidr_range($v);
						if ($rg !== null) { foreach ($db->all('SELECT ip_id FROM ips WHERE ipx >= ? AND ipx <= ?', $rg) as $r) { $ids[] = (int)$r['ip_id']; } }
					} else { $exact[] = $v; }
				}
				if ($none) { $exact[] = ''; }
				foreach (array_chunk($exact, GP_LXS_IN_MAX) as $ch) { foreach ($db->all('SELECT ip_id FROM ips WHERE ip IN (' . $ph(count($ch)) . ')', $ch) as $r) { $ids[] = (int)$r['ip_id']; } }
				$ids = array_values(array_unique($ids));
				if (!$not && !$ids) { $plan['none'] = true; return $plan; }
				list($sql, $p) = $in_ids('r.ip_id', $ids, $not);
				$add($sql, $p);
				if (!$not && count($ids) <= GP_LXS_DRIVE_MAX) { $plan['cand'][] = array(1, count($ids), 'ip', 'ix_r_ip', ''); }
				break;
			case 'dev':
				if ($vals && count(array_filter($vals, function ($v) { return strpos($v, '/') !== false; })) > 0) {
					// A CIDR value on a device id never matches a device id; leave the odd case to the PHP check.
					$plan['exact'] = false; $plan['php'][] = $key;
					continue 2;
				}
				$hv = $vals ? '(r.dev IS NOT NULL AND r.dev IN (' . $ph(count($vals)) . '))' : '0';
				list($sql, $p) = $choice($hv, $vals, 'r.dev IS NULL', $none, $not, false);
				$add($sql, $p);
				if (!$not && !$none && $vals) { $plan['cand'][] = array(2, count($vals), 'dev', 'ix_r_dev', 'r.dev IS NOT NULL'); }
				break;
			case 'ua':
			case 'path':
				if (!$vals) { continue 2; }
				$want = (string)$vals[0];
				$ids = array();
				$tbl = $key === 'ua' ? array('ua', 'ua_id', 'ua') : array('paths', 'path_id', 'p');
				foreach ($db->each('SELECT ' . $tbl[1] . ' AS i FROM ' . $tbl[0] . ' WHERE ' . $tbl[2] . " LIKE ? ESCAPE '\\'", array(gp_lxs_like($want))) as $r) { $ids[] = (int)$r['i']; }
				if (!$not && !$ids) { $plan['none'] = true; return $plan; }
				list($sql, $p) = $in_ids('r.' . $tbl[1], $ids, $not);
				if (!$not && count($ids) > GP_LXS_DRIVE_MAX) { $sql = '+' . $sql; }       // too wide to lead: a filter on the time scan
				$add($sql, $p);
				if (!$not && count($ids) <= GP_LXS_DRIVE_MAX) { $plan['cand'][] = array($key === 'ua' ? 3 : 4, count($ids), $key, $key === 'ua' ? 'ix_r_ua' : 'ix_r_path', ''); }
				break;
			case 'act':
				$hv = $vals ? 'r.act IN (' . $ph(count($vals)) . ')' : '0';
				list($sql, $p) = $choice($hv, $vals, "r.act = ''", $none, $not, false);
				$add($sql, $p);
				if (!$not && !$none && $vals && !in_array('allow', $vals, true)) { $plan['cand'][] = array(5, count($vals), 'act', 'ix_r_act', "r.act <> 'allow'"); }
				break;
			case 'method':
				$hv = $vals ? '(r.m IS NOT NULL AND upper(r.m) IN (' . $ph(count($vals)) . '))' : '0';
				list($sql, $p) = $choice($hv, array_map('strtoupper', $vals), 'r.m IS NULL', $none, $not, false);
				$add($sql, $p);
				break;
			case 'cc':
				$hv = $vals ? '(r.cc IS NOT NULL AND upper(r.cc) IN (' . $ph(count($vals)) . '))' : '0';
				list($sql, $p) = $choice($hv, array_map('strtoupper', $vals), 'r.cc IS NULL', $none, $not, true);
				$add($sql, $p);
				break;
			case 'botv':
			case 'tok':
			case 'ovr':
				$col = 'r.' . $key;
				$hv = $vals ? '(' . $col . ' IS NOT NULL AND ' . $col . ' IN (' . $ph(count($vals)) . '))' : '0';
				list($sql, $p) = $choice($hv, $vals, '(' . $col . ' IS NULL OR ' . $col . " = '')", $none, $not, $key === 'botv');
				$add($sql, $p);
				break;
			case 'sh':
			case 'hold':
				$ints = array();
				foreach ($vals as $v) { if (preg_match('/^-?\d{1,9}$/', $v) && (string)(int)$v === $v) { $ints[] = (int)$v; } }
				$hv = $ints ? '(r.' . $key . ' IS NOT NULL AND r.' . $key . ' IN (' . $ph(count($ints)) . '))' : '0';
				list($sql, $p) = $choice($hv, $ints, 'r.' . $key . ' IS NULL', $none, $not, false);
				$add($sql, $p);
				break;
			case 'asn':
				$ints = array();
				foreach ($vals as $v) { if (preg_match('/^\d{1,10}$/', $v) && (string)(int)$v === $v && (int)$v > 0) { $ints[] = (int)$v; } }
				$hv = $ints ? '(r.asn IS NOT NULL AND r.asn IN (' . $ph(count($ints)) . '))' : '0';
				if (gp_lxs_asn_live()) {
					// A row without asn (stopped before the GeoIP lookup) is looked up now by the PHP check: it stays a candidate.
					$sql = $not ? '(r.asn IS NULL OR (r.asn <> 0 AND NOT ' . $hv . '))' : '(r.asn IS NULL OR ' . $hv . ($none ? ' OR r.asn = 0' : '') . ')';
					$add($sql, $ints);
					$plan['exact'] = false; $plan['php'][] = $key;
					continue 2;
				}
				list($sql, $p) = $choice($hv, $ints, '(r.asn IS NULL OR r.asn = 0)', $none, $not, true);
				$add($sql, $p);
				break;
			case 'status':
				$cls = array('2xx' => '(r.st >= 200 AND r.st < 300)', '3xx' => '(r.st >= 300 AND r.st < 400)', '404' => 'r.st = 404',
					'4xx' => '(r.st >= 400 AND r.st < 500 AND r.st <> 404)', '5xx' => 'r.st >= 500');
				$parts = array();
				foreach ($vals as $v) { if (isset($cls[$v])) { $parts[] = $cls[$v]; } }
				$hv = $parts ? '(r.st IS NOT NULL AND (' . implode(' OR ', $parts) . '))' : '0';
				list($sql, $p) = $choice($hv, array(), 'r.st IS NULL', $none, $not, true);
				$add($sql, $p);
				break;
			case 'reason':
				$hv = $vals ? '(r.rs IS NOT NULL AND (' . implode(' OR ', array_fill(0, count($vals), 'instr(r.rs, ?) > 0')) . '))' : '0';
				list($sql, $p) = $choice($hv, array_map(function ($v) { return "\x1f" . $v . "\x1f"; }, $vals), 'r.rs IS NULL', $none, $not, false);
				$add($sql, $p);
				break;
			case 'ipl':
				if ($none) { $plan['exact'] = false; $plan['php'][] = $key; continue 2; }
				$parts = array(); $pp = array();
				foreach ($vals as $v) {
					if ($v !== 'ALLOW' && $v !== 'BLOCK') { continue; }
					$parts[] = 'instr(r.rs, ?) > 0'; $pp[] = "\x1fIPL_" . $v . ':';
					$parts[] = 'instr(r.rs, ?) > 0'; $pp[] = "\x1fSH_IPL_" . $v . ':';
				}
				$hv = $parts ? '(r.rs IS NOT NULL AND (' . implode(' OR ', $parts) . '))' : '0';
				list($sql, $p) = $choice($hv, $pp, '0', false, $not, false);
				$add($sql, $p);
				break;
			case 'ipln':
				if ($none) { $plan['exact'] = false; $plan['php'][] = $key; continue 2; }
				$parts = array(); $pp = array();
				foreach ($vals as $v) {
					foreach (array('IPL_ALLOW:', 'IPL_BLOCK:', 'SH_IPL_ALLOW:', 'SH_IPL_BLOCK:') as $pre) { $parts[] = 'instr(r.rs, ?) > 0'; $pp[] = "\x1f" . $pre . $v . "\x1f"; }
				}
				$hv = $parts ? '(r.rs IS NOT NULL AND (' . implode(' OR ', $parts) . '))' : '0';
				list($sql, $p) = $choice($hv, $pp, '0', false, $not, false);
				$add($sql, $p);
				break;
			default:                                       // wa (would act) and anything new: checked in PHP only
				$plan['exact'] = false; $plan['php'][] = $key;
				continue 2;
		}
		$plan['terms'][] = $key;
	}
	foreach (array('sc_min' => 'r.sc >= ?', 'sc_max' => 'r.sc <= ?', 'esc_min' => 'r.esc >= ?', 'esc_max' => 'r.esc <= ?') as $k => $sql) {
		if (isset($f[$k]) && $f[$k] !== '') { $add($sql, array((int)$f[$k])); $plan['terms'][] = $k; }
	}
	if (isset($f['qs']) && is_array($f['qs']) && !empty($f['qs']['v'])) {
		$want = (string)$f['qs']['v'][0];
		$op = (string)($f['qs']['op'] ?? 'has');
		if (!empty($f['qs']['bad'])) { $plan['none'] = true; return $plan; }
		if ($op === 're') { $plan['exact'] = false; $plan['php'][] = 'qs'; }             // a regular expression: PHP only
		elseif ($op === 'is') { if (strtolower($want) === GP_FILTER_NONE) { $add('r.q IS NULL'); } else { $add('(r.q IS NOT NULL AND r.q = ?)', array($want)); } $plan['terms'][] = 'qs'; }
		else {
			$has = "(r.q IS NOT NULL AND r.q LIKE ? ESCAPE '\\')";
			$add($op === 'not' ? 'NOT ' . $has : $has, array(gp_lxs_like($want)));
			$plan['terms'][] = 'qs';
		}
	}
	if (isset($f['qp']) && is_array($f['qp'])) {
		// A query parameter is parsed in PHP; a row without a query string can only match "the value does not contain".
		$plan['exact'] = false; $plan['php'][] = 'qp';
		if (!(($f['qp']['op'] ?? '') === 'not' && !empty($f['qp']['v']))) { $add('r.q IS NOT NULL'); }
	}
	// The leading index: the most selective kind present (address, device, user agent, path, action), else the time order.
	if ($plan['cand']) {
		usort($plan['cand'], function ($a, $b) { return $a[0] <=> $b[0] ?: $a[1] <=> $b[1]; });
		$c = $plan['cand'][0];
		$plan['drive'] = array('kind' => $c[2], 'index' => $c[3], 'cond' => $c[4]);
	}
	return $plan;
}

// The FROM / WHERE of one window of a plan (lo <= id < hi).
function gp_lxs_from(array $plan) {
	$from = 'FROM requests r ' . ($plan['drive'] ? 'INDEXED BY ' . $plan['drive']['index'] : 'NOT INDEXED');
	$w = array('r.id >= ?', 'r.id < ?');
	if ($plan['drive'] && $plan['drive']['cond'] !== '') { $w[] = $plan['drive']['cond']; }
	foreach ($plan['conds'] as $c) { $w[] = $c; }
	return $from . ' WHERE ' . implode(' AND ', $w);
}

// The dictionary texts of a set of rows: array(ip => array(id => text), ua => ..., p => ...).
function gp_lxs_texts($db, array $rows, array &$cache) {
	foreach (array(array('ip_id', 'ips', 'ip', 'ip'), array('ua_id', 'ua', 'ua', 'ua'), array('path_id', 'paths', 'p', 'p')) as $t) {
		$need = array();
		foreach ($rows as $r) { $i = (int)$r[$t[0]]; if (!isset($cache[$t[3]][$i])) { $need[$i] = true; } }
		foreach (array_chunk(array_keys($need), GP_LXS_IN_MAX) as $ch) {
			foreach ($db->all('SELECT ' . $t[0] . ' AS i, ' . $t[2] . ' AS v FROM ' . $t[1] . ' WHERE ' . $t[0] . ' IN (' . implode(', ', array_fill(0, count($ch), '?')) . ')', $ch) as $r) {
				$cache[$t[3]][(int)$r['i']] = (string)$r['v'];
			}
		}
	}
}

// An index row as a log row (the keys gp_log_match, the exclusions and the Request log's rows read), with _id (the row's id: the cursor and
// the Details link), _day and _s (its day file and byte offset: the original line).
function gp_lxs_row(array $r, array $cache, array $days) {
	$row = array('v' => 5, 'rid' => (string)($r['rid'] ?? ''), 'ts' => (int)$r['ts'] / 1000, 'ip' => (string)($cache['ip'][(int)$r['ip_id']] ?? ''),
		'ua' => (string)($cache['ua'][(int)$r['ua_id']] ?? ''), 'm' => (string)($r['m'] ?? ''), 'p' => (string)($cache['p'][(int)$r['path_id']] ?? ''),
		'q' => (string)($r['q'] ?? ''), 'tok' => (string)($r['tok'] ?? ''), 'dev' => (string)($r['dev'] ?? ''), 'sc' => (int)$r['sc'], 'esc' => (int)$r['esc'],
		'rs' => $r['rs'] !== null && $r['rs'] !== '' ? array_values(array_filter(explode("\x1f", (string)$r['rs']), 'strlen')) : array(),
		'botv' => (string)($r['botv'] ?? ''), 'ovr' => (string)($r['ovr'] ?? ''), 'act' => (string)$r['act']);
	if ($r['hold'] !== null) { $row['hold'] = (int)$r['hold']; }
	if ($r['sh'] !== null) { $row['sh'] = (int)$r['sh']; }
	if ($r['cc'] !== null) { $row['cc'] = (string)$r['cc']; }
	if ($r['asn'] !== null) { $row['asn'] = (int)$r['asn']; }
	if ($r['tl'] !== null) { $row['tl'] = (string)$r['tl']; }
	foreach (array('cap', 'cty', 'cfb', 'tt') as $k) { if (isset($r[$k])) { $row[$k] = (string)$r[$k]; } }
	$row['_out'] = $r['st'] !== null ? array('st' => (int)$r['st']) : null;
	$row['_id'] = (int)$r['id'];
	$row['_s'] = (int)$r['off'];
	$row['_day'] = (string)($days[(int)$r['file_id']] ?? '');
	$row['_ix'] = 1;
	return $row;
}

// One page of a search. $opt: from_ms / to_ms (the range, ms, inclusive; 0 = open), before (the cursor: rows with a smaller id), limit,
// budget (seconds), count (true: count the total, first page), hide (gp_monitor_ctx or null). Returns array(
//   rows, next (cursor for the next page or null), took_ms, examined (SQL rows looked at), hidden, hidden_by, exact,
//   partial (the budget ended the scan before the page was full: next resumes it; searched_to = the time in ms it reached),
//   total, total_capped, total_partial, total_approx, plan (driver kind, terms), error
// )
function gp_lx_search($db, array $f, array $opt = array()) {
	$t0 = microtime(true);
	$limit = max(1, min(500, (int)($opt['limit'] ?? GP_LXS_PAGE)));
	$budget = (float)($opt['budget'] ?? GP_LXS_BUDGET);
	$hide = $opt['hide'] ?? null;
	$out = array('rows' => array(), 'next' => null, 'took_ms' => 0, 'examined' => 0, 'hidden' => 0, 'hidden_by' => array(), 'exact' => true,
		'partial' => false, 'searched_to' => 0, 'total' => null, 'total_capped' => false, 'total_partial' => false, 'total_approx' => false,
		'plan' => array(), 'error' => '');
	$plan = gp_lx_plan($db, $f);
	$out['plan'] = array('drive' => $plan['drive'] ? $plan['drive']['kind'] : 'time', 'index' => $plan['drive'] ? $plan['drive']['index'] : 'PRIMARY KEY',
		'terms' => $plan['terms'], 'php' => $plan['php']);
	$out['exact'] = $plan['exact'] && ($hide === null || !$hide['select']);
	if ($plan['none']) { $out['total'] = 0; $out['took_ms'] = (int)round((microtime(true) - $t0) * 1000); return $out; }
	$floor = !empty($opt['from_ms']) ? (int)$opt['from_ms'] * GP_LX_ID_MUL : 0;
	$top = !empty($opt['to_ms']) ? ((int)$opt['to_ms'] + 1) * GP_LX_ID_MUL : PHP_INT_MAX;
	$newest = (int)$db->val('SELECT max(id) FROM requests');
	$top = min($top, $newest + 1);
	$hi = isset($opt['before']) && (int)$opt['before'] > 0 ? min((int)$opt['before'], $top) : $top;
	$days = array();
	foreach ($db->all('SELECT file_id, day FROM files') as $r) { $days[(int)$r['file_id']] = (string)$r['day']; }
	$where = gp_lxs_from($plan);
	$sel = 'SELECT r.id, r.ts, r.file_id, r.off, r.rid, r.ip_id, r.dev, r.ua_id, r.path_id, r.m, r.q, r.act, r.rs, r.sc, r.esc, r.st, r.cc, r.asn, r.tok, r.botv, r.ovr, r.sh, r.hold, r.tl' . (gp_lx_has_cty($db) ? ', r.cap, r.cty, r.cfb, r.tt ' : ' ');
	$check = !$out['exact'];
	$cache = array('ip' => array(), 'ua' => array(), 'p' => array());
	$win = GP_LXS_W0;
	$passed = 0;
	$done = false;
	while ($hi > $floor) {
		$lo = max($floor, $hi - $win);
		$need = $limit - count($out['rows']);
		$k = min(1000, $check ? max($need + 1, 300) : $need + 1);
		$ts = microtime(true);
		$batch = $db->all($sel . $where . ' ORDER BY r.id DESC LIMIT ?', array_merge(array($lo, $hi), $plan['params'], array($k)));
		$dt = microtime(true) - $ts;
		gp_lxs_texts($db, $batch, $cache);
		$full = false;
		foreach ($batch as $r) {
			$out['examined']++;
			$row = gp_lxs_row($r, $cache, $days);
			if ($hide !== null && ($why = gp_monitor_hidden($row, $hide)) !== '') {
				$out['hidden']++; $out['hidden_by'][$why] = ($out['hidden_by'][$why] ?? 0) + 1;
				continue;
			}
			if ($check && !gp_log_match($row, $f)) { continue; }
			$passed++;
			$out['rows'][] = $row;
			if (count($out['rows']) >= $limit) { $full = true; break; }
		}
		if ($full) { $last = $out['rows'][count($out['rows']) - 1]['_id']; $out['next'] = $last > $floor ? $last : null; $done = true; break; }
		if (count($batch) >= $k) { $hi = (int)$batch[count($batch) - 1]['id']; }      // the window has more: go on below the last row looked at
		else {
			$hi = $lo;                                                          // the window is done: the next one is wider when this one was quick
			$win = $dt < 0.03 ? $win * 8 : ($dt < 0.15 ? $win * 2 : ($dt > 0.5 ? max(60000 * GP_LX_ID_MUL, intdiv($win, 2)) : $win));
			$win = (int)min($win, max(1, $hi - $floor));
		}
		if ($hi > $floor && microtime(true) - $t0 >= $budget) {
			$out['partial'] = true; $out['next'] = $hi; $out['searched_to'] = intdiv($hi, GP_LX_ID_MUL);
			$done = true; break;
		}
	}
	if (!$done) { $out['next'] = null; }
	// The total, on the first page: rows the SQL matches, up to the cap, within the count's own time.
	if (!empty($opt['count'])) {
		$cnt = 0; $chi = $top; $cwin = GP_LXS_W0 * 6; $tc = microtime(true);
		$csql = 'SELECT count(*) FROM (SELECT 1 ' . $where . ' LIMIT ?)';
		while ($chi > $floor) {
			$clo = max($floor, $chi - $cwin);
			$ts = microtime(true);
			$cnt += (int)$db->val($csql, array_merge(array($clo, $chi), $plan['params'], array(GP_LXS_COUNT_CAP + 1 - $cnt)));
			$dt = microtime(true) - $ts;
			$chi = $clo;
			if ($cnt > GP_LXS_COUNT_CAP) { $out['total_capped'] = true; $cnt = GP_LXS_COUNT_CAP; break; }
			if ($chi > $floor && microtime(true) - $tc >= GP_LXS_COUNT_BUDGET) { $out['total_partial'] = true; break; }
			$cwin = $dt < 0.03 ? $cwin * 8 : ($dt < 0.15 ? $cwin * 2 : ($dt > 0.4 ? max(60000 * GP_LX_ID_MUL, intdiv($cwin, 2)) : $cwin));
			$cwin = (int)min($cwin, max(1, $chi - $floor));
		}
		if (!$out['exact'] && $out['examined'] >= 30) {
			// Some filters are checked in PHP only: the SQL count is scaled by the share of the rows that passed.
			$cnt = (int)round($cnt * $passed / max(1, $out['examined']));
			$out['total_approx'] = true;
		} elseif (!$out['exact']) { $out['total_approx'] = true; }
		if ($out['next'] === null && !$out['partial'] && ($opt['before'] ?? 0) == 0) { $cnt = count($out['rows']); $out['total_approx'] = false; $out['total_capped'] = false; $out['total_partial'] = false; }
		$out['total'] = $cnt;
	}
	gp_lxs_drop_temps($db, $plan);
	$out['took_ms'] = (int)round((microtime(true) - $t0) * 1000);
	return $out;
}

// The TEMP tables of a plan, dropped after the search (they would go with the connection anyway).
function gp_lxs_drop_temps($db, array $plan) {
	if (!$plan['temps']) { return; }
	try { $db->temp(function ($db) use ($plan) { foreach ($plan['temps'] as $t) { $db->sql('DROP TABLE IF EXISTS temp.' . $t); } }); }
	catch (\Throwable $e) { /* gone with the connection */ }
}

// The rows of an EXPLAIN QUERY PLAN of one window of a filter set (the self-test proves no full scan for the indexed filters).
function gp_lx_explain($db, array $f) {
	$plan = gp_lx_plan($db, $f);
	if ($plan['none']) { return array('none'); }
	$sql = 'EXPLAIN QUERY PLAN SELECT r.id ' . gp_lxs_from($plan) . ' ORDER BY r.id DESC LIMIT ?';
	$out = array();
	foreach ($db->all($sql, array_merge(array(0, PHP_INT_MAX), $plan['params'], array(101))) as $r) { $out[] = (string)($r['detail'] ?? end($r)); }
	gp_lxs_drop_temps($db, $plan);
	return $out;
}

// One index row by id, as a log row (the Details panel of an index search), or null.
function gp_lx_row_by_id($db, $id) {
	$r = $db->one('SELECT * FROM requests WHERE id = ?', array((int)$id));
	if (!$r) { return null; }
	$cache = array('ip' => array(), 'ua' => array(), 'p' => array());
	gp_lxs_texts($db, array($r), $cache);
	$day = (string)$db->val('SELECT day FROM files WHERE file_id = ?', array((int)$r['file_id']));
	return gp_lxs_row($r, $cache, array((int)$r['file_id'] => $day));
}

// ------------------------------------------------------------------ one visitor on one day (the visitor page, 2026.12.22)

// The rows of one identity on one day: from the index, plus the lines of the day file the job has not read yet (at most a minute or so of
// traffic while it runs). Returns null when the index does not hold the day (not indexed yet, or the archive changed since it was read):
// the caller then reads the file. Else array(rows newest first, state, ts_to) with state all | full | partial | cut (see gp_identity_search).
function gp_identity_day_index(array $lx, $identity, $is_ip, array $filter, $date, $limit, $deadline) {
	$db = $lx['db'];
	if ((string)$lx['scope_from'] === '' || (string)$date < (string)$lx['scope_from']) { return null; }
	$f = $db->one('SELECT * FROM files WHERE day = ?', array((string)$date));
	if (!$f) { return null; }
	$src = gp_lx_day_files(gp_log_dir(), (string)$date);
	$base = 0;                                                     // bytes of the day's text that are in the archive
	if ($src['gz'] !== null) {
		if ($f['gz_usize'] === null || (int)$f['gz_size'] !== $src['gz']['size'] || (int)$f['gz_mtime'] !== $src['gz']['mtime']) { return null; }
		$base = (int)$f['gz_usize'];
	}
	$off = (int)$f['off'];
	if ($off < $base || ($src['pl_on'] && $off - $base > $src['plain']['size'])) { return null; }
	if ((string)$f['head'] !== '' && gp_lx_head($src) !== (string)$f['head']) { return null; }

	// 1. The lines not indexed yet: the newest requests of the day.
	$fresh = array(); $outs = array(); $state = 'all'; $read_to = 0.0; $n = 0;
	if ($src['pl_on'] && $src['plain']['size'] > $off - $base) {
		foreach (gp_lx_plain_lines($src['plain']['path'], $off - $base, $src['plain']['size']) as $l) {
			if ((++$n % 256) === 0 && microtime(true) >= $deadline) { $state = 'cut'; break; }
			$r = json_decode($l[1], true);
			if (!is_array($r)) { continue; }
			if (isset($r['o']) && $r['o'] === 1) { if (isset($r['rid']) && is_scalar($r['rid'])) { $outs[(string)$r['rid']] = $r; } continue; }
			$read_to = (float)($r['ts'] ?? $read_to);
			if (!gp_log_match($r, $filter)) { continue; }
			$r['_out'] = null; $r['_s'] = $l[0];                 // the offset in the plain file, as the pager gives it
			$fresh[] = $r;
			if (count($fresh) > $limit) { array_shift($fresh); if ($state === 'all') { $state = 'full'; } }
		}
	}
	$rows = array_reverse($fresh);

	// 2. The indexed part, newest first, through the identity's own index.
	$key = null;
	if ($is_ip) { $key = $db->val('SELECT ip_id FROM ips WHERE ip = ?', array((string)$identity)); }
	else { $key = (string)$identity; }
	$ts_to = 0.0;
	if ($key !== null) {
		$sql = 'SELECT * FROM requests INDEXED BY ' . ($is_ip ? 'ix_r_ip WHERE ip_id = ?' : 'ix_r_dev WHERE dev IS NOT NULL AND dev = ?') . ' AND file_id = ? ORDER BY id DESC';
		$cache = array('ip' => array(), 'ua' => array(), 'p' => array());
		$days = array((int)$f['file_id'] => (string)$date);
		$n = 0;
		foreach ($db->each($sql, array($is_ip ? (int)$key : $key, (int)$f['file_id'])) as $r) {
			if (count($rows) >= $limit) { if ($state === 'all') { $state = 'full'; } break; }
			if ((++$n % 256) === 0 && microtime(true) >= $deadline) { if ($state === 'all') { $state = 'partial'; } break; }
			gp_lxs_texts($db, array($r), $cache);
			$row = gp_lxs_row($r, $cache, $days);
			$ts_to = (float)$row['ts'];
			if (!gp_log_match($row, $filter)) { continue; }
			$rows[] = $row;
		}
	}
	foreach ($rows as $i => $row) {                                 // an outcome line that arrived after the row was indexed
		if (($row['_out'] ?? null) === null && ($row['rid'] ?? '') !== '' && isset($outs[$row['rid']])) { $rows[$i]['_out'] = $outs[$row['rid']]; }
	}
	return array(array_slice($rows, 0, $limit), $state, $state === 'cut' ? $read_to : $ts_to);
}

// ------------------------------------------------------------------ the request

// The range of a search from the query string: from / to as YYYY-MM-DD or YYYY-MM-DDTHH:MM[:SS] (the panel's time zone); the old links'
// date=YYYYMMDD (that day) and date + t=HH:MM (that hour). Returns array(from_ms, to_ms, from (text), to (text)); 0 = open.
function gp_lxs_range(array $get) {
	$parse = function ($s, $end) {
		$s = is_string($s) ? trim($s) : '';
		if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/', $s, $m)) {
			if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) { return array(0, ''); }
			$t = mktime($end ? 23 : 0, $end ? 59 : 0, $end ? 59 : 0, (int)$m[2], (int)$m[3], (int)$m[1]);
			return array($t === false ? 0 : $t * 1000 + ($end ? 999 : 0), sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]));
		}
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $s, $m)) {
			$t = gp_live_parse_time($m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5] . ':' . (isset($m[6]) ? $m[6] : '00'));
			if ($t <= 0) { return array(0, ''); }
			$ms = $t * 1000 + ($end ? (isset($m[6]) ? 999 : 59999) : 0);
			return array($ms, $m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5]);
		}
		return array(0, '');
	};
	list($fm, $ft) = $parse($get['from'] ?? '', false);
	list($tm, $tt) = $parse($get['to'] ?? '', true);
	if ($fm === 0 && $tm === 0 && isset($get['date']) && is_string($get['date']) && preg_match('/^\d{4}-?\d{2}-?\d{2}$/', trim($get['date']))) {
		$d = preg_replace('/\D/', '', $get['date']);
		$iso = substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
		$tj = is_string($get['t'] ?? null) ? trim($get['t']) : '';
		if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $tj, $jm)) {
			// An hour link (the dashboard's chart): that hour of that day.
			$a = sprintf('%sT%02d:%02d', $iso, (int)$jm[1], (int)$jm[2]);
			list($fm, $ft) = $parse($a, false);
			if ($fm > 0) { $tm = $fm + 3600000 - 1; $tt = date('Y-m-d\TH:i', (int)(($tm) / 1000)); }
		} else {
			list($fm, $ft) = $parse($iso, false);
			list($tm, $tt) = $parse($iso, true);
		}
	}
	if ($fm > 0 && $tm > 0 && $tm < $fm) { list($fm, $tm, $ft, $tt) = array($tm - ($tm % 1000), $fm + 999, $tt, $ft); }
	return array($fm, $tm, $ft, $tt);
}

// ------------------------------------------------------------------ the Request log page and its JSON answer

// One page of the Request log in index mode, for the page and the JSON answer alike. $get: the query string. Returns array(
//   filter (the match filters: no date), from / to (the range as text, '' = open), from_ms / to_ms, before (the cursor, '' = the first page),
//   hide (the exclusions apply), res (gp_lx_search), q (from, to and x: the keys of the search beside the filter), url (the search, for the
//   address bar and Share link), more_url (the next page without JavaScript, '' at the end), coverage (gp_lxs_coverage), start (rows
//   already shown above this page, for the row numbers of an appended page)
// )
function gp_lxs_page(array $filter, array $get, array $lx) {
	$f = $filter;
	unset($f['date']);
	list($fm, $tm, $ft, $tt) = gp_lxs_range($get);
	$before = (isset($get['before']) && is_string($get['before']) && preg_match('/^[1-9]\d{0,18}$/', $get['before'])) ? $get['before'] : '';
	$mctx = gp_monitor_ctx();
	$hide = gp_monitor_apply($get, $mctx['logs_default']);
	$res = gp_lx_search($lx['db'], $f, array('from_ms' => $fm, 'to_ms' => $tm, 'before' => $before === '' ? 0 : (int)$before,
		'limit' => GP_LXS_PAGE, 'count' => $before === '', 'hide' => $hide ? $mctx : null));
	$q = array_filter(array('from' => $ft, 'to' => $tt), 'strlen') + array('x' => $hide ? '1' : '0');
	$start = (isset($get['k']) && is_string($get['k']) && ctype_digit($get['k']) && strlen($get['k']) <= 7) ? (int)$get['k'] : 0;
	return array('filter' => $f, 'from' => $ft, 'to' => $tt, 'from_ms' => $fm, 'to_ms' => $tm, 'before' => $before, 'hide' => $hide, 'res' => $res,
		'q' => $q, 'url' => gp_logs_qs($f, $q), 'more_url' => $res['next'] !== null ? gp_logs_qs($f, $q + array('before' => (string)$res['next'])) : '',
		'coverage' => gp_lxs_coverage($lx, $fm), 'start' => $start);
}

// Whether the range reaches days the index does not hold yet: array(scope (the oldest day kept up to date), oldest (the oldest retained day
// on disk), backfill (the job's backfill status or null)) or null when the index covers every retained day the range asks for.
function gp_lxs_coverage(array $lx, $from_ms) {
	$scope = (string)$lx['scope_from'];
	if (strlen($scope) !== 8) { return null; }
	$today = date('Ymd');
	$keep = gp_lx_retention_days();
	$oldest = '';
	foreach (gp_logp_dates(400) as $d) { if (gp_lx_day_age($d, $today) <= $keep) { $oldest = $d; } }
	if ($oldest === '' || $oldest >= $scope) { return null; }
	if ($from_ms > 0 && date('Ymd', intdiv((int)$from_ms, 1000)) >= $scope) { return null; }
	$bf = is_array($lx['status']) && is_array($lx['status']['backfill'] ?? null) ? $lx['status']['backfill'] : null;
	return array('scope' => $scope, 'oldest' => $oldest, 'backfill' => $bf);
}

// YYYYMMDD as YYYY-MM-DD.
function gp_lxs_iso($day) {
	$day = (string)$day;
	return strlen($day) === 8 ? substr($day, 0, 4) . '-' . substr($day, 4, 2) . '-' . substr($day, 6, 2) : $day;
}

// A short duration for the lag notice: 7 min, 3 h, 2 days.
function gp_lxs_ago($s) {
	$s = max(0, (int)$s);
	if ($s < 3600) { return sprintf(gp_t('lx_min'), gp_num(max(1, intdiv($s, 60)))); }
	if ($s < 172800) { return sprintf(gp_t('lx_hours'), gp_num(intdiv($s, 3600))); }
	return sprintf(gp_t('lx_days'), gp_num(intdiv($s, 86400)));
}

// The address of one page of the search: its filter, range and cursor (a page added by Load more has its own).
function gp_lxs_here(array $m) {
	return gp_logs_qs($m['filter'], $m['q'] + ($m['before'] !== '' ? array('before' => $m['before']) : array()));
}

// The rows of one page (panel/views/traffic_rows.php). $ro: mode ('day': the JSONL pager's rows, 'ix': index rows), wrap (the table and the
// phone list with their heads; false: the rows alone, for a page appended by Load more), part ('table' or 'cards' with wrap false), f (the
// day view's filter), back (the address of this list, for the way back of an action on a row).
function gp_lxs_rows_html(array $rows, array $ro) {
	ob_start();
	require __DIR__ . '/views/traffic_rows.php';
	return (string)ob_get_clean();
}

// The line above the results: rows shown, the total (first page) and the time the search took.
function gp_lxs_total_html(array $res) {
	if ($res['total'] === null) { return ''; }
	$k = $res['total_capped'] ? 'lx_total_capped' : ($res['total_partial'] ? 'lx_total_partial' : ($res['total_approx'] ? 'lx_total_approx' : 'lx_total'));
	return gp_e(sprintf(gp_t($k), gp_num((int)$res['total'])));
}
function gp_lxs_took_html(array $res) {
	return gp_e(sprintf(gp_t('lx_took'), number_format(max(0, (int)$res['took_ms']) / 1000, 2, '.', ',')));
}

// "Index up to HH:MM:SS" (2026.12.18): every request logged before that time is in the index, so in these results. It is the job's last
// complete read of the kept days (caught_up_at in its status file, taken when that read started); a request logged later is found after
// the job's next run, within about a minute, and the Day view shows it now. The date is shown too when it is not today. '' before the
// first complete run.
function gp_lxs_fresh_at(array $lx) {
	$s = is_array($lx['status'] ?? null) ? $lx['status'] : array();
	return max(0, (int)($s['caught_up_at'] ?? 0));
}
function gp_lxs_fresh_html(array $lx) {
	$t = gp_lxs_fresh_at($lx);
	if ($t <= 0) { return ''; }
	$at = date('Ymd', $t) === date('Ymd') ? date('H:i:s', $t) : date('Y-m-d H:i:s', $t);
	return implode('<time class="gp-ltr" datetime="' . gp_e(gmdate('c', $t)) . '" data-lx="fresh-at">' . gp_e($at) . '</time>',
		array_map('gp_e', explode('%s', gp_t('lx_fresh'), 2)));
}

// The notes of a page that depend on where the scan stopped: the time budget ended it before the page was full.
function gp_lxs_partial_html(array $m) {
	$res = $m['res'];
	if (!$res['partial']) { return ''; }
	return '<p class="g-note" data-lx="partial-note" role="status">' . gp_e(sprintf(gp_t('lx_partial'), date('Y-m-d H:i', intdiv((int)$res['searched_to'], 1000)))) . '</p>';
}

// The results list or the empty state of the first page (views/traffic.php).
function gp_lxs_list_html(array $m) {
	$res = $m['res'];
	if ($res['rows']) { return gp_lxs_rows_html($res['rows'], array('mode' => 'ix', 'wrap' => true, 'back' => gp_lxs_here($m))); }
	$empty = function ($text, $icon) {
		return '<div class="g-emp" data-lx="empty" role="status">' . gp_icon($icon) . '<p><b>' . gp_e(gp_t('no_results')) . '</b></p><p>' . gp_e($text) . '</p></div>';
	};
	if ($res['partial']) { return $empty(sprintf(gp_t('lx_empty_partial'), date('Y-m-d H:i', intdiv((int)$res['searched_to'], 1000))), 'clock'); }
	$skip = isset($m['filter']['ip']) ? gp_log_skip_hits($m['filter']['ip'], gp_log_skip_ips()) : array();
	if ($skip) {
		return '<div class="g-emp" data-lx="empty"><p class="g-note g-warn" role="status" data-logs="skip-hit">' . gp_e(sprintf(gp_t('logs_skip_hit'), implode(', ', $skip)))
			. ' <a href="index.php?r=settings#set-logs">' . gp_e(gp_t('logs_skip_ips_where')) . '</a></p></div>';
	}
	return $empty(gp_t($m['before'] !== '' ? 'lx_empty_more' : 'lx_empty'), 'inbox');
}

// The Load more link: the next page on a page of its own without JavaScript; the script fetches it and adds its rows below.
function gp_lxs_more_html(array $m) {
	$res = $m['res'];
	if ($m['more_url'] === '') {
		return $res['rows'] || $m['before'] !== '' ? '<p class="g-mut" data-lx="end">' . gp_e(gp_t('lx_end')) . '</p>' : '';
	}
	return '<a class="g-btn" data-lx="more" rel="next" href="' . gp_e($m['more_url']) . '" data-next="' . gp_e((string)$res['next']) . '">'
		. gp_e(gp_t($res['partial'] ? 'lx_more_search' : 'lx_more')) . '</a>';
}

// The range a search covers, in words: "All retained days", or its from / to.
function gp_lxs_range_text(array $m) {
	$from = str_replace('T', ' ', (string)$m['from']);
	$to = str_replace('T', ' ', (string)$m['to']);
	if ($from !== '' && $to !== '') { return sprintf(gp_t('lx_range'), $from, $to); }
	if ($from !== '') { return sprintf(gp_t('lx_range_from'), $from); }
	return $to !== '' ? sprintf(gp_t('lx_range_to'), $to) : gp_t('lx_range_all');
}

// The removable chips of the search: the filter's own and the range (from / to).
function gp_lxs_chips(array $m) {
	$fx = $m['filter'];
	if ($m['from'] !== '') { $fx['from'] = str_replace('T', ' ', $m['from']); }
	if ($m['to'] !== '') { $fx['to'] = str_replace('T', ' ', $m['to']); }
	return gp_log_filter_chips($fx, 'logs', array('x' => $m['hide'] ? '1' : '0'), array('from' => array(gp_t('lx_from'), '≥'), 'to' => array(gp_t('lx_to'), '≤')));
}

// The note of the monitoring exclusions (Settings > Monitoring): how many rows the first page's scan hid, and the switch to show them.
function gp_lxs_hidden_html(array $m) {
	$mctx = gp_monitor_ctx();
	if (!$mctx['select']) { return ''; }
	$res = $m['res'];
	$u = function ($x) use ($m) { return gp_logs_qs($m['filter'], array_merge($m['q'], array('x' => $x))); };
	$h = '<p class="g-note' . ($m['hide'] ? '' : ' g-x-off') . '" data-logs="hidden-chip" role="status">';
	if ($m['hide']) {
		$h .= gp_e(sprintf(gp_t('mon_hidden_logs'), gp_num((int)$res['hidden']))) . ' <a href="' . gp_e($u('0')) . '" data-logs="show-hidden">' . gp_e(gp_t('mon_show')) . '</a>';
		if ($res['hidden_by']) {
			$h .= ' <span class="g-mut">(' . gp_e(implode(', ', array_map(function ($k, $n) { return gp_t('mon_cat_' . $k) . ' ' . gp_num($n); }, array_keys($res['hidden_by']), $res['hidden_by']))) . ')</span>';
		}
	} else {
		$h .= gp_e(gp_t('mon_shown_logs')) . ' <a href="' . gp_e($u('1')) . '" data-logs="hide-hidden">' . gp_e(gp_t('mon_hide')) . '</a>';
	}
	return $h . ' <a href="index.php?r=settings#set-monitor">' . gp_e(gp_t('mon_settings')) . '</a></p>';
}

// The search's answer for the page's script. A first page (no before) carries the list, the total and the address; a page of Load more
// carries its row groups only.
function gp_lxs_answer(array $m) {
	$res = $m['res'];
	$first = $m['before'] === '';
	$a = array('ok' => true, 'mode' => 'index', 'first' => $first, 'shown' => count($res['rows']),
		'next' => $res['next'] !== null ? (string)$res['next'] : null,
		'took_ms' => (int)$res['took_ms'], 'took_html' => gp_lxs_took_html($res),
		'partial' => (bool)$res['partial'], 'searched_to' => (int)$res['searched_to'],
		'hidden' => (int)$res['hidden'], 'plan' => $res['plan']['drive'] ?? '',
		'partial_html' => gp_lxs_partial_html($m), 'more_html' => gp_lxs_more_html($m),
		'fresh_at' => gp_lxs_fresh_at(gp_lx_state()), 'fresh_html' => gp_lxs_fresh_html(gp_lx_state()),
		'url' => $m['url']);
	if ($first) {
		$a['total'] = $res['total'];
		$a['total_capped'] = (bool)$res['total_capped'];
		$a['total_partial'] = (bool)$res['total_partial'];
		$a['total_approx'] = (bool)$res['total_approx'];
		$a['total_html'] = gp_lxs_total_html($res);
		$a['list_html'] = gp_lxs_list_html($m);
		$a['range'] = gp_lxs_range_text($m);
		$chips = gp_lxs_chips($m);
		$a['chips_html'] = gp_filter_chips_html($chips, 'index.php?r=logs');
		$a['chips_n'] = count($chips);
		$a['hidden_html'] = gp_lxs_hidden_html($m);
		$a['export_url'] = gp_logs_qs($m['filter'], $m['q'] + array('export' => 'csv'));
	} else {
		foreach (array('rows_html' => 'table', 'cards_html' => 'cards') as $k => $part) {
			$a[$k] = $res['rows'] ? gp_lxs_rows_html($res['rows'], array('mode' => 'ix', 'wrap' => false, 'part' => $part, 'back' => gp_lxs_here($m))) : '';
		}
	}
	return $a;
}

// A JSON answer of the Request log's search endpoint, also a refusal (401 no session, 403 role, 503 no index): the page's script cannot follow
// a redirect to the login page. Read only, never cached.
function gp_lxs_json($code, array $data) {
	if (function_exists('gp_hardening_headers')) { gp_hardening_headers(); }
	if (!headers_sent()) {
		http_response_code((int)$code);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store, no-cache, must-revalidate');
	}
	echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
	exit;
}

// ------------------------------------------------------------------ Health and tasks

// The card of the index on Health and tasks: array(state (gp_lx_state), status (the job's status file or null), job (the cron wrapper's own
// status: scripts/lib-jobstatus.sh, or null), request (what an admin asked for and the job has not picked up yet), bytes, web (the web
// server's PHP: php, driver, sqlite), lag_warn, days_disk / oldest_disk (the retained days on disk), missing_days (retained days not in it))
function gp_lx_card() {
	$st = gp_lx_state();
	$s = is_array($st['status']) ? $st['status'] : null;
	$job = function_exists('gp_job_status_read') ? gp_job_status_read('logindex') : null;
	$today = date('Ymd');
	$keep = gp_lx_retention_days();
	$disk = array();
	foreach (gp_logp_dates(400) as $d) { if (gp_lx_day_age($d, $today) <= $keep) { $disk[] = $d; } }
	$scope = $s !== null ? (string)($s['scope_from'] ?? '') : (string)$st['scope_from'];
	$missing = 0;
	foreach ($disk as $d) { if ($scope === '' || $d < $scope) { $missing++; } }
	return array('state' => $st, 'status' => $s, 'job' => is_array($job) ? $job : null, 'request' => gp_lx_request_get(), 'bytes' => gp_lx_db_bytes(),
		'web' => array('php' => PHP_VERSION, 'driver' => $st['driver'], 'sqlite' => $st['sqlite'] !== '' ? $st['sqlite'] : GpLxDb::lib_version()),
		'lag_warn' => $st['lag'] !== null && $st['lag'] > GP_LX_LAG_WARN, 'days_disk' => count($disk), 'oldest_disk' => $disk ? (string)end($disk) : '',
		'missing_days' => $missing, 'keep' => $keep);
}

// An admin's action on the card (POST logindex=backfill|rebuild|cancel|off|on). Only files next to the index change (the request the job
// reads on its next run, or the off switch): the panel never writes the index itself. Returns array(ok, message key).
function gp_lx_card_action($what, $actor) {
	switch ((string)$what) {
		case 'backfill': return array(gp_lx_request_set('backfill', $actor), 'lx_req_backfill');
		case 'rebuild':  return array(gp_lx_request_set('rebuild', $actor), 'lx_req_rebuild');
		case 'cancel':   return array(gp_lx_request_set('cancel', $actor), 'lx_req_cancel');
		case 'off':      return array(gp_lx_set_off(true), 'lx_req_off');
		case 'on':       return array(gp_lx_set_off(false), 'lx_req_on');
	}
	return array(false, 'err_generic');
}
