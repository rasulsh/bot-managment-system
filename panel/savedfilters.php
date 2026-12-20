<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Saved filters (Round 8 P3, 2026.11.53): named filter sets of one user, for the Request log and Live traffic.
//
//   file      data/panel/filters-<username>.json (gv_panel_data_path), one file per user, protected from the updater like the rest
//             of data/panel/. {"version":1,"items":[{"id","page","name","q","ts"}]}
//   q         the query string of the filter, cleaned: only the filter keys of that page (gp_sf_keys), never a cursor, a byte
//             position or the route. Loading a saved filter is a plain GET link (index.php?r=<page>&<q>): it is parsed by the same
//             code as any other link, so a stored value can do nothing a typed URL cannot.
//   writes    under an exclusive lock on <file>.lock, the new content written to a temporary file and renamed over the old one
//             (the same atomic write as the settings overlay). Every change is written to the audit log.
//   roles     admin and operator (the ACL map: account POST do=filters). Each user sees and changes only their own file.

define('GP_SF_MAX_ITEMS', 50);
define('GP_SF_MAX_NAME', 60);
define('GP_SF_MAX_QUERY', 2000);

// The pages that keep saved filters.
function gp_sf_pages() { return array('logs', 'live'); }

// The query keys a saved filter of $page may carry. Pure.
function gp_sf_keys($page) {
	$keys = array('qs', 'qs_op', 'qpn', 'qp', 'qp_op', 'sc_min', 'sc_max', 'esc_min', 'esc_max', 'x');
	foreach (array_keys(gp_log_filter_spec()) as $k) { $keys[] = $k; $keys[] = $k . '_op'; }
	if ($page === 'logs') { $keys = array_merge($keys, array('date', 't', 'n', 'from', 'to', 'view')); }     // from / to / view: the index search (2026.12.18)
	if ($page === 'live') { $keys = array_merge($keys, array('mode', 'minutes', 'start', 'end', 'show')); }
	return $keys;
}

// A query (string or array) reduced to the keys of $page: scalar, non-empty, bounded. Returns the query string ('' = nothing). Pure.
function gp_sf_clean_query($page, $q) {
	if (is_string($q)) {
		$q = ltrim(substr($q, 0, GP_SF_MAX_QUERY * 2), '?');
		if (strncmp($q, 'index.php?', 10) === 0) { $q = substr($q, 10); }
		$arr = array();
		parse_str($q, $arr);
		$q = $arr;
	}
	if (!is_array($q)) { return ''; }
	$out = array();
	foreach (gp_sf_keys($page) as $k) {
		if (!isset($q[$k]) || !is_scalar($q[$k])) { continue; }
		$v = trim((string)$q[$k]);
		if ($v === '' || strlen($v) > 1000) { continue; }
		$out[$k] = $v;
	}
	$s = http_build_query($out);
	return strlen($s) > GP_SF_MAX_QUERY ? '' : $s;
}

// A saved filter's name: trimmed, no control characters, 1 to GP_SF_MAX_NAME characters. '' = not valid.
function gp_sf_name($s) {
	if (!is_string($s)) { return ''; }
	$s = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
	if ($s === '' || !preg_match('//u', $s)) { return ''; }
	return function_exists('mb_substr') ? mb_substr($s, 0, GP_SF_MAX_NAME, 'UTF-8') : substr($s, 0, GP_SF_MAX_NAME);
}

// The file of $user, or '' when the name could not be a file name (usernames are [A-Za-z0-9._-]).
function gp_sf_path($user) {
	if (!is_string($user) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $user) || $user[0] === '.') { return ''; }
	return gv_panel_data_path('filters-' . $user . '.json');
}

// The items of a decoded file, validated (anything malformed is dropped, never trusted).
function gp_sf_items_from($data) {
	$out = array();
	if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) { return $out; }
	foreach ($data['items'] as $it) {
		if (!is_array($it)) { continue; }
		$id = (string)($it['id'] ?? '');
		$page = (string)($it['page'] ?? '');
		$name = gp_sf_name((string)($it['name'] ?? ''));
		if (!preg_match('/^[a-f0-9]{12}$/', $id) || !in_array($page, gp_sf_pages(), true) || $name === '') { continue; }
		$out[] = array('id' => $id, 'page' => $page, 'name' => $name, 'q' => gp_sf_clean_query($page, (string)($it['q'] ?? '')), 'ts' => (int)($it['ts'] ?? 0));
		if (count($out) >= GP_SF_MAX_ITEMS) { break; }
	}
	return $out;
}

// All saved filters of $user (every page).
function gp_sf_read($user) {
	$path = gp_sf_path($user);
	if ($path === '' || !is_file($path)) { return array(); }
	$raw = @file_get_contents($path);
	return gp_sf_items_from(is_string($raw) ? json_decode($raw, true) : null);
}

// The saved filters of $user on $page, by name.
function gp_sf_list($user, $page) {
	$items = array_values(array_filter(gp_sf_read($user), function ($it) use ($page) { return $it['page'] === $page; }));
	usort($items, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
	return $items;
}

// One change, read-modify-write under the lock. $op: save (page, name, q) | rename (id, name) | delete (id).
// Returns array(ok, message key, item name). Writes an audit row for every change that was made.
function gp_sf_apply($user, $op, array $args, $client_ip = '') {
	$path = gp_sf_path($user);
	if ($path === '') { return array(false, 'sf_err_write', ''); }
	$dir = dirname($path);
	if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
	if (!is_dir($dir) || !is_writable($dir)) { return array(false, 'sf_err_write', ''); }
	$lock = @fopen($path . '.lock', 'c');
	if (!$lock) { return array(false, 'sf_err_write', ''); }
	try {
		if (!flock($lock, LOCK_EX)) { return array(false, 'sf_err_write', ''); }
		$items = gp_sf_read($user);
		$name = gp_sf_name($args['name'] ?? '');
		$id = is_string($args['id'] ?? null) ? $args['id'] : '';
		$at = -1;
		foreach ($items as $i => $it) { if ($it['id'] === $id) { $at = $i; } }
		$event = '';
		$msg = '';
		if ($op === 'save') {
			$page = is_string($args['page'] ?? null) ? $args['page'] : '';
			if (!in_array($page, gp_sf_pages(), true)) { return array(false, 'sf_err_page', ''); }
			if ($name === '') { return array(false, 'sf_err_name', ''); }
			$q = gp_sf_clean_query($page, $args['q'] ?? '');
			if ($q === '') { return array(false, 'sf_err_empty', $name); }
			$same = -1;
			foreach ($items as $i => $it) { if ($it['page'] === $page && strcasecmp($it['name'], $name) === 0) { $same = $i; } }
			if ($same >= 0) {
				$items[$same]['q'] = $q; $items[$same]['ts'] = time(); $event = 'filter_update'; $msg = 'sf_updated';
			} else {
				if (count($items) >= GP_SF_MAX_ITEMS) { return array(false, 'sf_err_full', $name); }
				$items[] = array('id' => bin2hex(random_bytes(6)), 'page' => $page, 'name' => $name, 'q' => $q, 'ts' => time());
				$event = 'filter_save'; $msg = 'sf_saved';
			}
		} elseif ($op === 'rename') {
			if ($at < 0) { return array(false, 'sf_err_missing', ''); }
			if ($name === '') { return array(false, 'sf_err_name', ''); }
			foreach ($items as $i => $it) { if ($i !== $at && $it['page'] === $items[$at]['page'] && strcasecmp($it['name'], $name) === 0) { return array(false, 'sf_err_taken', $name); } }
			$old = $items[$at]['name'];
			$items[$at]['name'] = $name;
			$event = 'filter_rename'; $msg = 'sf_renamed'; $args['old'] = $old;
		} elseif ($op === 'delete') {
			if ($at < 0) { return array(false, 'sf_err_missing', ''); }
			$name = $items[$at]['name'];
			array_splice($items, $at, 1);
			$event = 'filter_delete'; $msg = 'sf_deleted';
		} else {
			return array(false, 'sf_err_op', '');
		}
		$json = json_encode(array('version' => 1, 'items' => array_values($items)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
		if ($json === false) { return array(false, 'sf_err_write', $name); }
		$tmp = $path . '.tmp' . bin2hex(random_bytes(4));
		if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) { @unlink($tmp); return array(false, 'sf_err_write', $name); }
		@chmod($tmp, 0640);
		if (!@rename($tmp, $path)) { @unlink($tmp); return array(false, 'sf_err_write', $name); }
		$row = array('event' => $event, 'actor' => (string)$user, 'ip' => (string)$client_ip, 'key' => $name);
		if (isset($args['old'])) { $row['old'] = $args['old']; }
		gp_audit_append($row);
		return array(true, $msg, $name);
	} finally {
		@flock($lock, LOCK_UN);
		@fclose($lock);
	}
}

// The "Saved filters" box of a page: the user's saved filters (each a link that loads it, a rename box and a delete button) and a
// form that saves the filter now on screen. Drawn only for a role that may post do=filters (admin, operator). $query: the filter of
// the page as a query string; on Live traffic the page's script replaces it with the address bar's at submit time (data-sf-q).
function gp_sf_panel_html($user, $role, $page, $query) {
	if (!gp_acl_allows((string)$role, 'account', 'POST', 'filters') || gp_sf_path((string)$user) === '') { return ''; }
	$items = gp_sf_list((string)$user, $page);
	$q = gp_sf_clean_query($page, (string)$query);
	$base = function ($op) use ($page, $q) {
		return '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="do" value="filters">'
			. '<input type="hidden" name="op" value="' . gp_e($op) . '"><input type="hidden" name="page" value="' . gp_e($page) . '">'
			. '<input type="hidden" name="q" value="' . gp_e($q) . '" data-sf-q>';
	};
	$h = '<details class="gp-card gp-sf card card-body" id="sf-' . gp_e($page) . '" data-sf><summary class="gp-sf-sum">' . gp_e(gp_t('sf_title'))
		. ' <span class="gp-badge gp-badge-off badge" data-sf="n">' . gp_e(gp_num(count($items))) . '</span></summary>'
		// The help is a line inside the panel, not a tip button in the summary: a button inside <summary> is a control inside a control (axe nested-interactive, P5).
		. '<p class="gp-help gp-sf-help" data-sf="help">' . gp_e(gp_t('tip_sf')) . '</p>';
	if ($items) {
		$h .= '<ul class="gp-sf-list">';
		foreach ($items as $it) {
			$fid = 'sf-n-' . $it['id'];
			$h .= '<li class="gp-sf-item" data-sf-item="' . gp_e($it['id']) . '">'
				. '<a class="gp-sf-load" href="' . gp_e('index.php?r=' . $page . ($it['q'] !== '' ? '&' . $it['q'] : '')) . '" data-sf-load dir="auto">' . gp_e($it['name']) . '</a>'
				. '<form method="post" action="index.php?r=account" class="gp-sf-rename" data-sf-form data-allow>' . $base('rename')
				. '<input type="hidden" name="id" value="' . gp_e($it['id']) . '">'
				. '<label class="sr-only" for="' . gp_e($fid) . '">' . gp_e(gp_t('sf_new_name')) . '</label>'
				. '<input class="gp-input form-control" type="text" id="' . gp_e($fid) . '" name="name" value="' . gp_e($it['name']) . '" maxlength="' . GP_SF_MAX_NAME . '" required dir="auto">'
				. '<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit">' . gp_e(gp_t('sf_rename')) . '</button></form>'
				. '<form method="post" action="index.php?r=account" class="gp-sf-del" data-sf-form data-allow>' . $base('delete')
				. '<input type="hidden" name="id" value="' . gp_e($it['id']) . '">'
				. '<button class="gp-btn gp-btn-ghost gp-btn-sm gp-text-bad btn btn-outline-secondary btn-sm" type="submit" aria-label="' . gp_e(gp_t('sf_delete') . ': ' . $it['name']) . '">' . gp_e(gp_t('sf_delete')) . '</button></form>'
				. '</li>';
		}
		$h .= '</ul>';
	} else {
		$h .= '<p class="gp-help" data-sf="empty">' . gp_e(gp_t('sf_none')) . '</p>';
	}
	$h .= '<form method="post" action="index.php?r=account" class="gp-sf-save" data-sf-form data-allow>' . $base('save')
		. '<label class="gp-label form-label" for="sf-name-' . gp_e($page) . '">' . gp_e(gp_t('sf_name')) . '</label>'
		. '<div class="gp-sf-save-row"><input class="gp-input form-control" type="text" id="sf-name-' . gp_e($page) . '" name="name" maxlength="' . GP_SF_MAX_NAME . '" required dir="auto">'
		. '<button class="gp-btn gp-btn-primary gp-btn-sm btn btn-primary btn-sm" type="submit">' . gp_e(gp_t('sf_save')) . '</button></div>'
		. '<p class="gp-help">' . gp_e(gp_t('sf_save_help')) . '</p></form></details>';
	return $h;
}
