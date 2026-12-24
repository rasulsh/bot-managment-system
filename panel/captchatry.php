<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// "Try it" (2026.12.29): an administrator solves real strong-mode puzzles, drawn and checked by the guard's own code, to see
// how hard they are for people before selecting the mode. The puzzles are signed with a key of their own (derived from the
// secret), so nothing made here is accepted on the site; no visitor, counter, log or report is touched. The last tries, and how
// often each asked shape was missed, are kept in the panel's data folder only.

define('GP_TRY_KEEP', 50);

function gp_try_secret(array $cfg) { return hash_hmac('sha256', 'panel-captcha-try', (string)$cfg['secret']); }

function gp_try_file() { return gv_panel_data_path('captchatry.json'); }

// The last tries, newest first: t, ok (bool), ms, type, id.
function gp_try_list() {
	$d = json_decode((string)@file_get_contents(gp_try_file()), true);
	$out = array();
	foreach (is_array($d) ? $d : array() as $r) {
		if (is_array($r) && isset($r['t'], $r['ok'], $r['ms'], $r['type'], $r['id'])) { $out[] = $r; }
	}
	return array_slice($out, 0, GP_TRY_KEEP);
}

// A new puzzle of the configured type, as a visitor would get it (no proof of work), or null when it cannot be drawn.
function gp_try_puzzle(array $cfg, $ua) {
	if (!gv_strong_available($cfg)) { return null; }
	return gv_strong_puzzle($cfg, gp_try_secret($cfg), (string)$ua, '', 0, false, false);
}

// Check one answer. Returns 'ok', 'wrong', 'expired' or 'bad' (not a puzzle of this page, or answered before), and records
// the first three. $typed: what the page's script sent (the taps, or the URL-encoded text).
function gp_try_check(array $cfg, $ua, $nonce, $typed, $now_ms = null) {
	$secret = gp_try_secret($cfg);
	$state = gv_strong_nonce_state($nonce, $secret, (string)$ua, '');
	if ($state === 'bad') { return 'bad'; }
	$p = gv_strong_nonce_parse($nonce);
	$list = gp_try_list();
	foreach ($list as $r) { if ($r['id'] === $p[2]) { return 'bad'; } }
	$typed = substr((string)$typed, 0, 200);
	$result = $state === 'exp' ? 'expired' : (gv_strong_answer_ok($p, $secret, $p[0] === 't' ? rawurldecode($typed) : $typed) ? 'ok' : 'wrong');
	if ($p[0] === 's' && $result !== 'expired') { gp_try_shapes_record($secret, $p, $typed, $result === 'ok'); }
	$ms = max(0, (int)(($now_ms === null ? (float)gv_strong_now_ms() : (float)$now_ms) - $p[1]));
	array_unshift($list, array('t' => time(), 'ok' => $result === 'ok', 'ms' => $ms, 'type' => $p[0] === 't' ? 'text' : 'shapes', 'id' => $p[2]));
	gp_try_write(array_slice($list, 0, GP_TRY_KEEP));
	return $result;
}

function gp_try_write(array $list) { return gp_try_put(gp_try_file(), $list); }

function gp_try_put($p, array $data) {
	$tmp = $p . '.' . getmypid() . '.tmp';
	$json = json_encode($data);
	if (!is_string($json) || @file_put_contents($tmp, $json) === false) { return false; }
	@chmod($tmp, 0600);
	if (!@rename($tmp, $p)) { @unlink($tmp); return false; }
	return true;
}

// --------------------------------------------------------------------------
// Misses per shape, so that the owner can see which shapes people confuse.
// --------------------------------------------------------------------------

function gp_try_shapes_file() { return gv_panel_data_path('captchatry-shapes.json'); }

// The asked kinds of one puzzle, and those of them that none of the taps landed on. Pure.
function gp_try_missed(array $layout, array $taps) {
	$centres = array();
	foreach (array_keys($layout['scene']) as $i) { $centres[$i] = gv_shapes_center($layout, $i); }
	$hit = array();
	foreach ($taps as $t) {
		$near = null;
		$best = 0.0;
		foreach ($centres as $i => $c) {
			$d = hypot($t[0] - $c[0], $t[1] - $c[1]);
			if ($near === null || $d < $best) { $near = $i; $best = $d; }
		}
		if ($near !== null && $best <= gv_shapes_hit_radius($layout['scene'][$near])) { $hit[$near] = true; }
	}
	$asked = array();
	$missed = array();
	foreach ($layout['targets'] as $i) {
		$asked[] = $layout['scene'][$i]['k'];
		if (!isset($hit[$i])) { $missed[] = $layout['scene'][$i]['k']; }
	}
	return array($asked, $missed);
}

// array('asked' => kind => n, 'missed' => kind => n, 'order' => puzzles with every asked shape tapped but in the wrong order).
function gp_try_shapes_read() {
	$d = json_decode((string)@file_get_contents(gp_try_shapes_file()), true);
	$out = array('asked' => array(), 'missed' => array(), 'order' => 0);
	if (!is_array($d)) { return $out; }
	foreach (array('asked', 'missed') as $k) {
		foreach (isset($d[$k]) && is_array($d[$k]) ? $d[$k] : array() as $kind => $n) {
			if (is_string($kind) && preg_match('/^[a-z0-9]{1,16}$/', $kind) && is_int($n) && $n > 0) { $out[$k][$kind] = $n; }
		}
	}
	$out['order'] = isset($d['order']) && is_int($d['order']) ? max(0, $d['order']) : 0;
	return $out;
}

function gp_try_shapes_record($secret, array $p, $typed, $solved) {
	require_once __DIR__ . '/../guard/shapes.php';
	$taps = gv_shapes_parse_taps($typed);
	if ($taps === false || count($taps) !== (int)$p[5]) { return; }
	list($asked, $missed) = gp_try_missed(gv_shapes_layout($secret, $p[2], (int)$p[5]), $taps);
	$all = gp_try_shapes_read();
	foreach ($asked as $k) { $all['asked'][$k] = (isset($all['asked'][$k]) ? $all['asked'][$k] : 0) + 1; }
	foreach ($missed as $k) { $all['missed'][$k] = (isset($all['missed'][$k]) ? $all['missed'][$k] : 0) + 1; }
	if (!$solved && !$missed) { $all['order']++; }
	gp_try_put(gp_try_shapes_file(), $all);
}

// The rows of the table: array(kind, asked, missed), the most often missed (as a share of asked) first. Pure.
function gp_try_shape_rows(array $all) {
	$rows = array();
	foreach ($all['asked'] as $kind => $n) { $rows[] = array($kind, $n, isset($all['missed'][$kind]) ? $all['missed'][$kind] : 0); }
	usort($rows, function ($a, $b) {
		$x = $b[2] / $b[1] <=> $a[2] / $a[1];
		return $x !== 0 ? $x : ($b[2] <=> $a[2] ?: strcmp($a[0], $b[0]));
	});
	return $rows;
}

function gp_try_clear() { gp_try_write(array()); @unlink(gp_try_shapes_file()); }

// array(tries, solved, rate in percent or null, median seconds per try or null). Pure.
function gp_try_stats(array $list) {
	$n = count($list);
	$ok = 0;
	$ms = array();
	foreach ($list as $r) { if (!empty($r['ok'])) { $ok++; } $ms[] = (int)$r['ms']; }
	sort($ms);
	$median = null;
	if ($n) { $mid = intdiv($n, 2); $median = ($n % 2 ? $ms[$mid] : ($ms[$mid - 1] + $ms[$mid]) / 2) / 1000; }
	return array($n, $ok, $n ? 100.0 * $ok / $n : null, $median);
}
