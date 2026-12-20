<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Include / exclude filters, shared by every list in the panel.
//
// One field = one value list and one operator:
//   choice  is / is not, several values (comma list, OR inside the field)
//   ident   is / is not, several values; an address also matches a CIDR value
//   text    contains / does not contain (one value, case-insensitive)
//   num     a plain whole number (ranges such as sc_min / sc_max keep no operator)
// Fields are AND-ed. Query string: the field keeps its name (`act=403,429`) and
// an operator adds `<key>_op=not`; absent = include, so every older link works.
//
// Everything here is pure: the parser reads an array, the matcher reads a value,
// nothing touches a file or the request.

// The token that means "this field is absent or empty on the row". Only meaningful on
// optional fields (see gp_filter_test).
define('GP_FILTER_NONE', '(none)');
define('GP_FILTER_MAX_VALUES', 8);
define('GP_FILTER_MAX_LEN', 200);

// Parse $get against $spec (key => type, or key => array(type, 'ci' => true) / array(type, 'lc' => true)). 'ci' writes the values
// in capitals (country codes, methods), 'lc' in small letters (the action codes: act=ALLOW finds allow, FL-11, 2026.11.53).
// Returns key => array('v' => string[], 'not' => bool) for the operator types and
// key => int for 'num'. Empty fields are dropped.
function gp_filter_parse(array $get, array $spec) {
	$out = array();
	foreach ($spec as $key => $def) {
		$type = is_array($def) ? $def[0] : $def;
		$ci = is_array($def) && !empty($def['ci']);
		$lc = is_array($def) && !empty($def['lc']);
		$raw = (isset($get[$key]) && is_scalar($get[$key])) ? trim((string)$get[$key]) : '';
		if ($raw === '') { continue; }
		if ($type === 'num') { $out[$key] = (int)$raw; continue; }
		if ($type === 'text') {
			$vals = array(substr($raw, 0, GP_FILTER_MAX_LEN));
		} else {
			$vals = array();
			foreach (explode(',', substr($raw, 0, 1000)) as $p) {
				$p = trim($p);
				if ($p === '') { continue; }
				$p = substr($p, 0, GP_FILTER_MAX_LEN);
				if (strtolower($p) === GP_FILTER_NONE) { $p = GP_FILTER_NONE; }
				elseif ($ci) { $p = strtoupper($p); }
				elseif ($lc) { $p = strtolower($p); }
				if (!in_array($p, $vals, true)) { $vals[] = $p; }
				if (count($vals) >= GP_FILTER_MAX_VALUES) { break; }
			}
		}
		if (!$vals) { continue; }
		$out[$key] = array('v' => $vals, 'not' => (isset($get[$key . '_op']) && $get[$key . '_op'] === 'not'));
	}
	return $out;
}

// A filter value in either shape: the parsed array above, or a bare scalar (the
// form older callers pass, e.g. array('ip' => '1.2.3.4')) which means "is".
// Returns array('v' => ..., 'not' => bool) or null when there is nothing to test.
function gp_filter_def($f) {
	if (is_array($f) && isset($f['v']) && is_array($f['v'])) { return $f['v'] ? $f : null; }
	if (is_scalar($f) && (string)$f !== '') { return array('v' => array((string)$f), 'not' => false); }
	return null;
}

// Whether an address lies in an IPv4 or IPv6 CIDR (a bare address = itself).
function gp_filter_in_cidr($ip, $cidr) {
	$ip = (string)$ip;
	$cidr = (string)$cidr;
	$slash = strpos($cidr, '/');
	$net = $slash === false ? $cidr : substr($cidr, 0, $slash);
	$a = @inet_pton($ip);
	$b = @inet_pton($net);
	if ($a === false || $b === false || strlen($a) !== strlen($b)) { return false; }
	$max = strlen($a) * 8;
	if ($slash === false) { return $a === $b; }
	$tail = substr($cidr, $slash + 1);
	if ($tail === '' || !ctype_digit($tail) || (int)$tail > $max) { return false; }
	$bits = (int)$tail;
	$full = intdiv($bits, 8);
	if (substr($a, 0, $full) !== substr($b, 0, $full)) { return false; }
	$rest = $bits % 8;
	if ($rest === 0) { return true; }
	$mask = (0xFF << (8 - $rest)) & 0xFF;
	return ((ord($a[$full]) & $mask) === (ord($b[$full]) & $mask));
}

// Test one value (or a list of values, e.g. the reasons of a row) against a filter
// value. $type: choice | ident | text. Include = any value matches; not = none does.
//
// Two kinds of field, by what an empty value MEANS:
//  * $optional = true: empty means NOT KNOWN (country and ASN when no lookup ran or
//    nothing was found, the outcome status when it was not captured, the bot verdict
//    when no bot was claimed). Like the rule engine's unknown country, a row WITHOUT a
//    value matches neither "is" nor "is not".
//  * $optional = false: empty is a KNOWN value (no reasons, no device id = a token-less
//    client, no override, a rule with no country condition). It is simply not equal to
//    any real value, so "is not X" includes it, as usual.
// On both kinds the value (none) means "empty": "is (none)" lists those rows, "is not
// (none)" lists the rows that have a value, and (none) can sit in a comma list next to
// real values.
function gp_filter_test($type, $f, $actual, $ci = false, $optional = false) {
	$def = gp_filter_def($f);
	if ($def === null) { return true; }
	$actual = is_array($actual) ? array_map('strval', array_values($actual)) : array((string)$actual);
	$want_none = in_array(GP_FILTER_NONE, $def['v'], true);
	if ($optional) {
		$actual = array_values(array_filter($actual, function ($a) { return $a !== ''; }));
		if (!$actual) { return $want_none && empty($def['not']); }
	} elseif (!$actual) {
		$actual = array('');                       // known-empty: a value that equals nothing real
	}
	$hit = false;
	foreach ($def['v'] as $want) {
		if ($want === GP_FILTER_NONE && $type !== 'text') {
			if (!$optional) { foreach ($actual as $a) { if ($a === '') { $hit = true; break 2; } } }
			continue;
		}
		foreach ($actual as $a) {
			if ($type === 'text') { $m = ($want === '' || stripos($a, $want) !== false); }
			elseif ($type === 'ident' && $a !== '' && strpbrk($want, '/') !== false) { $m = gp_filter_in_cidr($a, $want); }
			else { $m = $ci ? (strcasecmp($a, $want) === 0) : ($a === $want); }
			if ($m) { $hit = true; break 2; }
		}
	}
	return !empty($def['not']) ? !$hit : $hit;
}

// The query-string pairs of a parsed (or mixed) filter set: values joined by commas,
// plus <key>_op=not. Scalars pass through, so a filter carrying the date or a score
// range survives a page change. Pure.
function gp_filter_qs(array $filter) {
	$q = array();
	foreach ($filter as $key => $f) {
		if (is_array($f) && isset($f['v'])) {
			// The query-string filters (Request log, Live traffic) carry a parameter name and one of several operators.
			if (isset($f['name']) && (string)$f['name'] !== '') { $q[$key . 'n'] = (string)$f['name']; }
			if (!$f['v']) { continue; }
			$q[$key] = implode(',', $f['v']);
			if (isset($f['op'])) { if ($f['op'] !== 'has') { $q[$key . '_op'] = $f['op']; } }
			elseif (!empty($f['not'])) { $q[$key . '_op'] = 'not'; }
		} elseif (is_scalar($f)) {
			$q[$key] = $f;
		}
	}
	return $q;
}

// Removable chips for the active operator filters. $labels: key => label.
// $url: callable(array $query_without_this_field) => href. Returns a list of
// array(key, label, not, text, href). Pure apart from $url.
function gp_filter_chips(array $filter, array $labels, array $kinds, callable $url) {
	$out = array();
	foreach ($filter as $key => $f) {
		if (!isset($labels[$key]) || !is_array($f) || !isset($f['v'])) { continue; }
		$rest = $filter;
		unset($rest[$key]);
		$out[] = array('key' => $key, 'label' => $labels[$key], 'not' => !empty($f['not']),
			'kind' => isset($kinds[$key]) ? $kinds[$key] : 'choice', 'text' => implode(', ', $f['v']), 'href' => $url(gp_filter_qs($rest)),
			'op' => isset($f['op']) ? (string)$f['op'] : '', 'name' => isset($f['name']) ? (string)$f['name'] : '');
	}
	return $out;
}

// Chips for the plain (operator-less) keys of a filter set: score ranges, a day, a single choice. $defs: key => array(label,
// operator word) e.g. 'esc_min' => array('Effective score', '≥'). Same shape as gp_filter_chips, so both draw with
// gp_filter_chips_html (FL-3: every key read from the URL has a chip). Pure apart from $url.
function gp_filter_scalar_chips(array $filter, array $defs, callable $url) {
	$out = array();
	foreach ($defs as $key => $d) {
		if (!isset($filter[$key]) || !is_scalar($filter[$key]) || (string)$filter[$key] === '') { continue; }
		$rest = $filter;
		unset($rest[$key]);
		$out[] = array('key' => $key, 'label' => $d[0], 'not' => false, 'kind' => 'range', 'text' => (string)$filter[$key], 'href' => $url(gp_filter_qs($rest)),
			'op' => '', 'name' => '', 'opword' => $d[1]);
	}
	return $out;
}

// A field with a fixed list of values as a select (Action, Method, Response status, Bot verification, Token): "Any" plus each
// value. The value submitted is the same text the comma-list input submitted before, so every older link keeps working; a link
// that carries several values (act=403,429) shows them as one extra, selected option. $options: list or value => label.
function gp_filter_select($id, $name, $f, array $options, $none = false) {
	$cur = gp_filter_text($f);
	$labelled = gp_is_labelled($options);
	$h = '<select class="gp-input form-select" id="' . gp_e($id) . '" name="' . gp_e($name) . '"><option value="">' . gp_e(gp_t('flt_any')) . '</option>';
	$seen = false;
	foreach ($options as $k => $o) {
		$v = $labelled ? (string)$k : (string)$o;
		if ($v === '') { continue; }
		$sel = strcasecmp($v, $cur) === 0;
		$seen = $seen || $sel;
		$h .= '<option value="' . gp_e($v) . '"' . ($sel ? ' selected' : '') . '>' . gp_e($labelled && (string)$o !== $v ? $o . (strpos((string)$o, '(' . $v . ')') === false ? ' (' . $v . ')' : '') : $v) . '</option>';
	}
	if ($none) {
		$sel = $cur === GP_FILTER_NONE;
		$seen = $seen || $sel;
		$h .= '<option value="' . gp_e(GP_FILTER_NONE) . '"' . ($sel ? ' selected' : '') . '>' . gp_e(gp_t('flt_none')) . '</option>';
	}
	if (!$seen && $cur !== '') { $h .= '<option value="' . gp_e($cur) . '" selected>' . gp_e($cur) . '</option>'; }
	return $h . '</select>';
}

// The operator select next to a field. $kind 'is' (is / is not) or 'has' (contains /
// does not contain). The select has the field's own name plus "_op".
function gp_filter_op_select($key, $f, $kind) {
	$not = is_array($f) && !empty($f['not']);
	$yes = gp_t($kind === 'has' ? 'flt_contains' : 'flt_is');
	$no = gp_t($kind === 'has' ? 'flt_not_contains' : 'flt_is_not');
	return '<select class="gp-input gp-op form-select" name="' . gp_e($key) . '_op" aria-label="' . gp_e(gp_t('flt_operator')) . '">'
		. '<option value="is">' . gp_e($yes) . '</option>'
		. '<option value="not"' . ($not ? ' selected' : '') . '>' . gp_e($no) . '</option></select>';
}

// The word of a query-string operator (has / is / not / re), and "is present" for a parameter name without a value.
function gp_filter_op_word($op, $no_value = false) {
	if ($no_value) { return 'flt_present'; }
	$w = array('has' => 'flt_contains', 'is' => 'flt_is', 'not' => 'flt_not_contains', 're' => 'flt_regex');
	return isset($w[$op]) ? $w[$op] : 'flt_contains';
}

// An operator select with its own list of operators (the query-string filters). The first operator is the default: it is the one a
// link without <key>_op means, and the page's script leaves it out of the URL.
function gp_filter_op_select_ops($key, $f, array $ops) {
	$cur = is_array($f) && isset($f['op']) ? (string)$f['op'] : $ops[0];
	$h = '<select class="gp-input gp-op form-select" name="' . gp_e($key) . '_op" aria-label="' . gp_e(gp_t('flt_operator')) . '">';
	foreach ($ops as $o) { $h .= '<option value="' . gp_e($o) . '"' . ($o === $cur ? ' selected' : '') . '>' . gp_e(gp_t(gp_filter_op_word($o))) . '</option>'; }
	return $h . '</select>';
}

// The text to show in a field's input: its values, comma separated.
function gp_filter_text($f) {
	return (is_array($f) && isset($f['v'])) ? implode(',', $f['v']) : (is_scalar($f) ? (string)$f : '');
}

// The chip row above a table (empty when no operator filter is active).
// $clear: the address of "Clear all" (drawn after the chips when there are any; '' = none).
function gp_filter_chips_html(array $chips, $clear = '') {
	if (!$chips) { return ''; }
	$h = '<ul class="gp-chips" aria-label="' . gp_e(gp_t('flt_active')) . '">';
	foreach ($chips as $c) {
		$op = gp_t($c['kind'] === 'text' ? ($c['not'] ? 'flt_not_contains' : 'flt_contains') : ($c['not'] ? 'flt_is_not' : 'flt_is'));
		if (!empty($c['op'])) { $op = gp_t(gp_filter_op_word($c['op'], $c['text'] === '')); }
		if (isset($c['opword'])) { $op = $c['opword']; }
		$h .= '<li class="gp-chip' . ($c['not'] ? ' gp-chip-not' : '') . '" data-chip="' . gp_e($c['key']) . '"><span class="gp-chip-k">' . gp_e($c['label']) . '</span> '
			. (!empty($c['name']) ? '<span class="gp-chip-v gp-ltr">' . gp_e($c['name']) . '</span> ' : '')
			. '<span class="gp-chip-op">' . gp_e($op) . '</span> <span class="gp-chip-v gp-ltr">' . gp_e($c['text']) . '</span>'
			. '<a class="gp-chip-x" href="' . gp_e($c['href']) . '" aria-label="' . gp_e(gp_t('flt_remove') . ': ' . $c['label']) . '">&times;</a></li>';
	}
	if ($clear !== '') { $h .= '<li class="gp-chip-clear"><a class="gp-link" href="' . gp_e($clear) . '" data-fbar-clear>' . gp_e(gp_t('flt_clear_all')) . '</a></li>'; }
	return $h . '</ul>';
}

// A choice field with a pick list: the plain text input (comma list, free text allowed) plus, when JavaScript runs, a
// button that opens a checkbox list of the usual values. The input is what the form submits and what works without
// JavaScript; the checkboxes carry no name. Replaces the browser datalist, which is not a multi-select and looks different in every
// browser. $options: values offered (include GP_FILTER_NONE where the field offers "(none)"). $attr: extra input attributes
// (already escaped), e.g. a placeholder.
// Whether a pick list is value => label (true) or a plain list of values (false).
function gp_is_labelled(array $options) { return $options && array_keys($options) !== range(0, count($options) - 1); }

function gp_multi_input($id, $name, $value, array $options, $attr = '') {
	$h = '<div class="gp-ms" data-gp-ms>'
		. '<input class="gp-input gp-ltr form-control" type="text" id="' . gp_e($id) . '" name="' . gp_e($name) . '" value="' . gp_e($value) . '" spellcheck="false" autocomplete="off"' . ($attr !== '' ? ' ' . $attr : '') . '>';
	if ($options) {
		$h .= '<button type="button" class="gp-ms-toggle" data-gp-ms-toggle hidden aria-haspopup="true" aria-expanded="false" aria-controls="' . gp_e($id) . '-ms" aria-label="' . gp_e(gp_t('flt_pick')) . '" title="' . gp_e(gp_t('flt_pick')) . '">&#9662;</button>'
			. '<div class="gp-ms-panel" id="' . gp_e($id) . '-ms" role="group" aria-label="' . gp_e(gp_t('flt_pick')) . '" data-gp-ms-panel hidden>';
		// A long list (the countries) gets a search box at the top: it hides the options that do not contain the text typed.
		if (count($options) > 20) {
			$h .= '<input class="gp-input gp-ms-search form-control" type="search" data-gp-ms-search placeholder="' . gp_e(gp_t('flt_search')) . '" aria-label="' . gp_e(gp_t('flt_search')) . '" autocomplete="off" spellcheck="false">';
		}
		// A list of values, or value => label: the box submits the VALUE; the label is what the operator reads (reason codes).
		$labelled = gp_is_labelled($options);
		foreach ($options as $k => $o) {
			$v = $labelled ? (string)$k : (string)$o;
			$h .= '<label class="gp-ms-opt"><input type="checkbox" value="' . gp_e($v) . '"> <span class="gp-ltr">'
				. ($labelled ? gp_e($o) . ' <code class="gp-reason-code">' . gp_e($v) . '</code>' : gp_e($o)) . '</span></label>';
		}
		$h .= '</div>';
	}
	return $h . '</div>';
}

// ---------------------------------------------------------------------------------------------------------------------------
// The filter bar (Round 8 P3, 2026.11.53): ONE layout for every filter form of the panel.
//
//   quick     the fields most lists are filtered by, always on screen (desktop) or first in the drawer (phone);
//   more      the rest, in a "More filters" panel (<details>), opened when one of them is in use;
//   actions   Apply and Clear, at the foot of the drawer on a phone, so they stay on screen however long the list is;
//   tools     the page's own buttons (Export, Share link, Pause, ...): outside the drawer, always on screen;
//   chips     one per active key, each with its remove link, and "Clear all".
// On a phone (below 640 px) the script of the layout turns the fields into a drawer behind a "Filters (N)" button; without
// JavaScript they stay in the page, as on a desktop. The form is a plain GET form: the URL format, the server-side filtering and
// every link stay what they were.
//
// $a: route, id (form id), hidden (name => value), quick, more (HTML), more_open, n (active filters), chips (gp_filter_chips
// entries), clear (href of Clear / Clear all), tools, after (HTML after the chips), apply (the Apply label), apply_id, form_attr.
function gp_fbar_html(array $a) {
	$id = isset($a['id']) ? (string)$a['id'] : 'fbar-' . (string)$a['route'];
	$n = (int)($a['n'] ?? count($a['chips'] ?? array()));
	$clear = (string)($a['clear'] ?? ('index.php?r=' . $a['route']));
	// drawer => false (Live traffic, 2026.11.57): the page has its own Filters (N) toggle for the whole panel; no phone drawer here,
	// and no card header either (the page's panel is the card).
	$drawer = $a['drawer'] ?? true;
	$open = $drawer ? '<button type="button" class="gp-btn gp-btn-ghost gp-fbar-open btn btn-outline-secondary btn-sm" data-fbar-open aria-expanded="false" aria-controls="' . gp_e($id) . '-sheet" hidden>'
		. '<i class="bi bi-funnel" aria-hidden="true"></i> ' . gp_e(gp_t('fbar_filters')) . ' <span class="gp-badge ' . ($n > 0 ? 'gp-badge-info' : 'gp-badge-off') . ' badge" data-fbar="n">' . gp_e(gp_num($n)) . '</span></button>' : '';
	$bar = '<div class="gp-fbar-bar">' . $open . ($a['tools'] ?? '') . '</div>';
	$h = '<form method="get" action="index.php' . gp_e($a['anchor'] ?? '') . '" class="gp-form gp-fbar card' . ($drawer ? '' : ' gp-fbar-plain') . '" id="' . gp_e($id) . '" data-fbar' . (isset($a['form_attr']) ? ' ' . $a['form_attr'] : '') . '>'
		. '<input type="hidden" name="r" value="' . gp_e($a['route']) . '">';
	foreach (($a['hidden'] ?? array()) as $k => $v) { $h .= '<input type="hidden" name="' . gp_e($k) . '" value="' . gp_e($v) . '"' . (isset($a['hidden_ids'][$k]) ? ' id="' . gp_e($a['hidden_ids'][$k]) . '"' : '') . '>'; }
	// The card header (Metis "orders" / "users" filters): the title with the number of active filters, and on the right the phone's
	// "Filters (N)" button and the page's own tools (Export, Share link, ...), which stay on screen when the drawer is closed.
	if ($drawer) {
		$h .= '<div class="card-header gp-fbar-head"><h2 class="h5 card-title mb-0 gp-fbar-title"><i class="bi bi-funnel me-2 text-muted" aria-hidden="true"></i>' . gp_e(gp_t('fbar_filters'))
			. ($n > 0 ? ' <span class="badge rounded-pill bg-primary-subtle text-primary-emphasis ms-1">' . gp_e(gp_num($n)) . '</span>' : '') . '</h2>' . $bar . '</div>';
	}
	$h .= '<div class="card-body gp-fbar-main"><div class="gp-fbar-sheet" id="' . gp_e($id) . '-sheet" data-fbar-sheet role="group" aria-label="' . gp_e(gp_t('fbar_filters')) . '">'
		. '<div class="gp-fbar-sheet-head"><span class="h5 mb-0">' . gp_e(gp_t('fbar_filters')) . '</span>'
		. '<button type="button" class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-fbar-close>' . gp_e(gp_t('fbar_close')) . '</button></div>'
		. '<div class="gp-fbar-body"><div class="gp-filters gp-filters-3 gp-fbar-quick" data-fbar="quick">' . $a['quick'] . '</div>';
	if (($a['more'] ?? '') !== '') {
		$mn = (int)($a['more_n'] ?? 0);
		$h .= '<details class="gp-more gp-fbar-more" data-fbar="more"' . (!empty($a['more_open']) ? ' open' : '') . '><summary>' . gp_e(gp_t('logs_more_filters'))
			. ($mn > 0 ? ' <span class="gp-badge gp-badge-info badge" data-fbar="more-n">' . gp_e(gp_num($mn)) . '</span>' : '') . '</summary>'
			. '<div class="gp-filters gp-filters-3">' . $a['more'] . '</div></details>';
	}
	$h .= '</div><div class="gp-fbar-actions" data-fbar="actions">'
		. '<button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit"' . (isset($a['apply_id']) ? ' id="' . gp_e($a['apply_id']) . '"' : '') . ' data-fbar-apply><i class="bi bi-funnel me-1" aria-hidden="true"></i>' . gp_e($a['apply'] ?? gp_t('flt_apply')) . '</button>'
		. '<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="' . gp_e($clear) . '" data-fbar-reset>' . gp_e(isset($a['clear_label']) ? (string)$a['clear_label'] : gp_t('flt_clear')) . '</a>'
		. ($a['actions'] ?? '') . '</div></div>'
		. ($drawer ? '' : $bar);
	$chips = isset($a['chips_html']) ? $a['chips_html'] : gp_filter_chips_html($a['chips'] ?? array(), $clear);
	$h .= ($a['after'] ?? '') . '</div>' . ($chips !== '' ? '<div class="card-footer gp-fbar-foot">' . $chips . '</div>' : '') . '</form>';
	return $h;
}

// A complete filter form for a list page: one field per key (operator + value) in the filter bar, Apply / Clear and the
// removable chips. $fields: key => array(label key, 'is' | 'has', pick list values, tooltip key[, control]) where control is
// 'select' for a fixed list (a select with "Any"), else the comma-list input with its pick list. $hidden: extra GET parameters to
// keep (an identity, the chip of the Rules page). $more: keys that go under "More filters" (the rest are quick). $extra_chips:
// gp_filter_scalar_chips entries. Used by Temporary decisions, Change history, Look up a visitor, Users, Rules and IP lists.
// $opt: tools, after, quick_extra / more_extra (HTML of extra fields), keep (query kept by the chips and Clear without being a hidden
// field: a select of the form carries it), anchor (#section the form and its links return to), extra_chips, clear.
function gp_filter_form_html($route, array $fields, array $filter, array $hidden = array(), array $more = array(), array $opt = array()) {
	$keep = array_merge($hidden, $opt['keep'] ?? array());
	$anchor = (string)($opt['anchor'] ?? '');
	$url = function ($q) use ($route, $keep, $anchor) { return 'index.php?' . http_build_query(array_merge(array('r' => $route), $keep, $q)) . $anchor; };
	$chips = gp_filter_chips($filter, array_map(function ($d) { return gp_t($d[0]); }, $fields),
		array_map(function ($d) { return $d[1] === 'has' ? 'text' : 'choice'; }, $fields), $url);
	$quick = '';
	$more_h = '';
	$more_open = false;
	$more_n = 0;
	foreach ($fields as $key => $d) {
		$v = isset($filter[$key]) ? $filter[$key] : null;
		$fid = 'f-' . $route . '-' . $key;
		$ctl = ($d[4] ?? '') === 'select'
			? gp_filter_select($fid, $key, $v, $d[2], !empty($d[5]))
			: gp_multi_input($fid, $key, gp_filter_text($v), $d[2]);
		$fh = '<div class="gp-field" data-fbar-key="' . gp_e($key) . '"><label class="gp-label form-label" for="' . gp_e($fid) . '">' . gp_e(gp_t($d[0])) . (isset($d[3]) ? gp_tip($d[3]) : '') . '</label>'
			. '<div class="gp-fgroup">' . gp_filter_op_select($key, $v, $d[1]) . $ctl . '</div></div>';
		if (in_array($key, $more, true)) { $more_h .= $fh; if ($v !== null) { $more_open = true; $more_n++; } } else { $quick .= $fh; }
	}
	$chips = array_merge($chips, $opt['extra_chips'] ?? array());
	return gp_fbar_html(array('route' => $route, 'hidden' => $hidden, 'quick' => ($opt['quick_before'] ?? '') . $quick . ($opt['quick_extra'] ?? ''),
		'more' => $more_h . ($opt['more_extra'] ?? ''), 'more_open' => $more_open || !empty($opt['more_open']), 'more_n' => $more_n + (int)($opt['more_n'] ?? 0),
		'chips' => $chips, 'n' => count($chips), 'clear' => $opt['clear'] ?? $url(array()), 'after' => $opt['after'] ?? '', 'tools' => $opt['tools'] ?? '',
		'anchor' => $anchor, 'id' => $opt['id'] ?? ('fbar-' . $route)));
}

// The two query-string filter fields (Request log, Live traffic): "Query string" (contains / is / does not contain / regex on the raw
// query) and "Query parameter" (a name, then contains / is / does not contain on its value). $idp: the id prefix of the page.
// $which: 'both', 'qs' or 'qp' (the filter bar puts the parameter in the quick row and the raw query under More filters).
function gp_qfilter_fields_html(array $f, $idp, $which = 'both') {
	$qs = isset($f['qs']) ? $f['qs'] : null;
	$qp = isset($f['qp']) ? $f['qp'] : null;
	$h = '';
	if ($which !== 'qp') {
	$h .= '<div class="gp-field" data-qfilter="qs"><label class="gp-label form-label" for="' . gp_e($idp) . '-qs">' . gp_e(gp_t('logs_qs')) . gp_tip('flt_qs') . '</label>'
		. '<div class="gp-fgroup">' . gp_filter_op_select_ops('qs', $qs, array('has', 'is', 'not', 're'))
		. '<input class="gp-input gp-ltr form-control" type="text" id="' . gp_e($idp) . '-qs" name="qs" value="' . gp_e(gp_filter_text($qs)) . '" spellcheck="false" autocomplete="off" placeholder="route=psprosms"></div>';
	if (is_array($qs) && !empty($qs['bad'])) { $h .= '<p class="gp-help gp-text-bad" role="alert" data-qfilter="bad-regex">' . gp_e(gp_t('flt_regex_bad')) . '</p>'; }
	$h .= '</div>';
	}
	if ($which === 'qs') { return $h; }
	$h .= '<div class="gp-field" data-qfilter="qp"><label class="gp-label form-label" for="' . gp_e($idp) . '-qpn">' . gp_e(gp_t('logs_qp')) . gp_tip('flt_qp') . '</label>'
		. '<div class="gp-fgroup gp-qp-group"><input class="gp-input gp-ltr gp-qp-name form-control" type="text" id="' . gp_e($idp) . '-qpn" name="qpn" value="' . gp_e(is_array($qp) ? (string)($qp['name'] ?? '') : '') . '" spellcheck="false" autocomplete="off" placeholder="' . gp_e(gp_t('flt_qp_name')) . '" aria-label="' . gp_e(gp_t('flt_qp_name')) . '">'
		. gp_filter_op_select_ops('qp', $qp, array('has', 'is', 'not'))
		. '<input class="gp-input gp-ltr form-control" type="text" name="qp" value="' . gp_e(is_array($qp) ? gp_filter_text($qp) : '') . '" spellcheck="false" autocomplete="off" placeholder="' . gp_e(gp_t('flt_qp_value')) . '" aria-label="' . gp_e(gp_t('flt_qp_value')) . '"></div></div>';
	return $h;
}

// The labels of the query-string filter chips.
function gp_qfilter_labels() { return array('qs' => gp_t('logs_qs'), 'qp' => gp_t('logs_qp')); }

// ---------------------------------------------------------------------------------------------------------------------------
// The fields of the Request log and Live traffic filters (one list, so both pages offer the same fields with the same controls).
// key => array(label key, 'is' | 'has', control, pick list). Controls: select (a fixed list: Action, Method, Response status, Bot
// verification, Token), multi (a comma list with a pick list; Country gets a search box, Reason codes are labelled), text (free
// text: Path, User-Agent, IP address). Only the operators the matcher has: is / is not, contains / does not contain.
function gp_log_filter_fields() {
	$ipl_names = array_map(function ($l) { return (string)$l['id']; }, function_exists('gp_iplists_state') ? gp_iplists_state()['lists'] : array());
	$cc = array();
	if (function_exists('gp_country_names')) { foreach (gp_country_names() as $code => $name) { $cc[strtoupper($code)] = $name; } }
	return array(
		'act'    => array('logs_act', 'is', 'select', gp_field_options('act')),
		'path'   => array('logs_path', 'has', 'text', array()),
		'ip'     => array('logs_ip', 'is', 'text', array()),
		'ua'     => array('logs_ua', 'has', 'text', array()),
		'method' => array('logs_method', 'is', 'select', array('GET', 'POST', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS')),
		'dev'    => array('logs_device', 'is', 'multi', array()),
		'cc'     => array('geo_cc', 'is', 'multi', $cc),
		'asn'    => array('geo_asn', 'is', 'multi', array()),
		'reason' => array('logs_reason', 'is', 'multi', function_exists('gp_reason_options') ? gp_reason_options() : array()),
		'status' => array('logs_status', 'is', 'select', array('2xx', '3xx', '404', '4xx', '5xx')),
		'ipl'    => array('logs_ipl', 'is', 'multi', array('allow', 'block')),
		'ipln'   => array('logs_ipln', 'is', 'multi', $ipl_names),
		'botv'   => array('id_botv', 'is', 'select', gp_field_options('botv')),
		'tok'    => array('logs_token', 'is', 'select', gp_field_options('tok')),
		'ovr'    => array('fld_ovr', 'is', 'multi', gp_field_options('ovr')),
		'sh'     => array('logs_shadow', 'is', 'multi', gp_field_options('sh')),
		'wa'     => array('logs_wa', 'is', 'multi', gp_field_options('wa')),
		'hold'   => array('logs_holdout', 'is', 'multi', gp_field_options('hold')),
	);
}

// The quick fields of the two log pages; every other field of gp_log_filter_fields is under "More filters".
function gp_log_filter_quick() { return array('act', 'path', 'ip', 'ua'); }

// One field of gp_log_filter_fields: label, operator, control. $idp: the id prefix of the page (flt / lf).
function gp_log_filter_field_html($key, array $f, $idp) {
	$all = gp_log_filter_fields();
	$d = $all[$key];
	$v = isset($f[$key]) ? $f[$key] : null;
	$none = !empty(gp_log_filter_spec()[$key][4]);
	$id = $idp . '-' . $key;
	if ($d[2] === 'select') {
		$ctl = gp_filter_select($id, $key, $v, $d[3], $none);
	} else {
		$dl = $d[3];
		if ($none && $d[2] === 'multi') { if (gp_is_labelled($dl)) { $dl[GP_FILTER_NONE] = gp_t('flt_none'); } else { $dl[] = GP_FILTER_NONE; } }
		$ctl = gp_multi_input($id, $key, gp_filter_text($v), $dl, $d[2] === 'multi' && $d[1] === 'is' ? 'placeholder="' . gp_e(gp_t('flt_hint_list')) . '"' : '');
	}
	return '<div class="gp-field" data-fbar-key="' . gp_e($key) . '"><label class="gp-label form-label" for="' . gp_e($id) . '">' . gp_e(gp_t($d[0])) . gp_tip('flt_' . $key) . '</label>'
		. '<div class="gp-fgroup">' . gp_filter_op_select($key, $v, $d[1]) . $ctl . '</div></div>';
}

// The score ranges: the effective score (the number the lists show) and the base score. key => array(label key, operator word).
function gp_log_range_defs() {
	return array('esc_min' => array('logs_esc', '≥'), 'esc_max' => array('logs_esc', '≤'), 'sc_min' => array('logs_sc', '≥'), 'sc_max' => array('logs_sc', '≤'));
}

// The two range fields (effective score, base score), each "from" and "to" on one line.
function gp_log_range_fields_html(array $f, $idp) {
	$h = '';
	foreach (array('esc' => 'flt_esc', 'sc' => 'flt_score') as $p => $tip) {
		$h .= '<div class="gp-field" data-fbar-key="' . $p . '"><span class="gp-label form-label"><label for="' . gp_e($idp . '-' . $p . '-min') . '">' . gp_e(gp_t('logs_' . $p)) . '</label>' . gp_tip($tip) . '</span>'
			. '<div class="gp-fgroup gp-range-group">'
			. '<input class="gp-input gp-ltr form-control" type="number" inputmode="numeric" id="' . gp_e($idp . '-' . $p . '-min') . '" name="' . $p . '_min" value="' . gp_e((string)($f[$p . '_min'] ?? '')) . '" placeholder="' . gp_e(gp_t('flt_from')) . '" aria-label="' . gp_e(gp_t('logs_' . $p) . ' ' . gp_t('flt_from')) . '">'
			. '<input class="gp-input gp-ltr form-control" type="number" inputmode="numeric" name="' . $p . '_max" value="' . gp_e((string)($f[$p . '_max'] ?? '')) . '" placeholder="' . gp_e(gp_t('flt_to')) . '" aria-label="' . gp_e(gp_t('logs_' . $p) . ' ' . gp_t('flt_to')) . '">'
			. '</div></div>';
	}
	return $h;
}

// The chips of a log filter set: every field, the query-string filters and the score ranges. $route: logs | live. $extra: more
// scalar chips (the day of the Request log).
function gp_log_filter_chips(array $f, $route, array $keep = array(), array $extra_defs = array()) {
	$fields = gp_log_filter_fields();
	$url = function ($q) use ($route, $keep) { return 'index.php?' . http_build_query(array_merge(array('r' => $route), $q, $keep)); };
	$chips = gp_filter_chips($f, array_map(function ($d) { return gp_t($d[0]); }, $fields) + gp_qfilter_labels(),
		array_map(function ($d) { return $d[1] === 'has' ? 'text' : 'choice'; }, $fields) + array('qs' => 'text', 'qp' => 'text'), $url);
	$defs = array();
	foreach (gp_log_range_defs() as $k => $d) { $defs[$k] = array(gp_t($d[0]), $d[1]); }
	return array_merge($chips, gp_filter_scalar_chips($f, $extra_defs + $defs, $url));
}
