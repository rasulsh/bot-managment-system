<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// "Try it" (2026.12.29): an administrator solves real strong-mode puzzles, drawn and checked by the guard's own code, to see
// how hard they are for people before selecting the mode. The puzzles are signed with a key of their own (derived from the
// secret), so nothing made here is accepted on the site; no visitor, counter, log or report is touched. The last tries are
// kept in the panel's data folder.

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
	$ms = max(0, (int)(($now_ms === null ? (float)gv_strong_now_ms() : (float)$now_ms) - $p[1]));
	array_unshift($list, array('t' => time(), 'ok' => $result === 'ok', 'ms' => $ms, 'type' => $p[0] === 't' ? 'text' : 'shapes', 'id' => $p[2]));
	gp_try_write(array_slice($list, 0, GP_TRY_KEEP));
	return $result;
}

function gp_try_write(array $list) {
	$p = gp_try_file();
	$tmp = $p . '.' . getmypid() . '.tmp';
	$json = json_encode($list);
	if (!is_string($json) || @file_put_contents($tmp, $json) === false) { return false; }
	@chmod($tmp, 0600);
	if (!@rename($tmp, $p)) { @unlink($tmp); return false; }
	return true;
}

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
