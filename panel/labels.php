<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Operator labelling: "Label as bot" / "Label as human" for an identity (an address or a device id), from the request details of Live and
// Logs and from the Identity page.
//
// There is no second store. The classifier's operator ground truth already is a plain file, analyzer/ground-truth.txt (config key
// ground_truth_path), one `identity,label` per line (1 = bot, 0 = human, # comments): analyzer/labels.py load_ground_truth() reads it, the nightly
// job and replay count it as "operator ground truth" and as "human-labelled sessions" (Models page), and it beats every inferred label. This file
// only writes THAT file, with a lock, an atomic rename and an audit line for every change, and keeps every other line (hand-written comments and
// labels) as they are. Nothing here changes a decision: the labels are training data, read by the next nightly run.
//
// An address that many people share (a mobile carrier's CGNAT) labels all of them: the buttons say so.

define('GP_GT_MAX', 5000);                       // entries the panel writes (the file is read whole by every nightly run)

function gp_gt_path() {
	$env = getenv('GV_GROUND_TRUTH');
	return (is_string($env) && $env !== '') ? $env : (function_exists('gp_analyzer_dir') ? gp_analyzer_dir() : dirname(__DIR__) . '/analyzer') . '/ground-truth.txt';
}

// The identity as the analyzer will look it up: an address in its canonical text (the log's ip field), a device id as typed. '' = not valid.
function gp_gt_identity($identity) {
	$identity = trim((string)$identity);
	if ($identity === '' || strlen($identity) > 64) { return ''; }
	if (filter_var($identity, FILTER_VALIDATE_IP) !== false) { return gv_ip_canon($identity); }
	return preg_match('/^[A-Za-z0-9_-]{4,64}$/', $identity) === 1 ? $identity : '';
}

// {identity: 0|1} exactly as the analyzer reads the file (the same rules: key,label; a bad line is skipped). $fresh forgets the per-request copy.
function gp_gt_read($fresh = false) {
	static $memo = null;
	if ($fresh) { $memo = null; }
	if ($memo !== null) { return $memo; }
	$memo = array();
	$raw = @file_get_contents(gp_gt_path());
	if (!is_string($raw)) { return $memo; }
	foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#' || strpos($line, ',') === false) { continue; }
		list($k, $v) = array_map('trim', explode(',', $line, 2));
		if ($k !== '' && ($v === '0' || $v === '1')) { $memo[$k] = (int)$v; }
	}
	return $memo;
}

// Every label for the "Your labels" page, newest first: array(identity, label 0|1, note) where note is the "<date> UTC <user>" the panel
// wrote above the line ('' for a line written by hand). Read only; the same parsing rules as gp_gt_read(), so both always agree.
function gp_gt_entries() {
	$raw = @file_get_contents(gp_gt_path());
	if (!is_string($raw)) { return array(); }
	$out = array();
	$note = '';
	foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
		$line = trim($line);
		if (strncmp($line, '# panel: ', 9) === 0) { $note = substr($line, 9); continue; }
		if ($line === '' || $line[0] === '#' || strpos($line, ',') === false) { $note = ''; continue; }
		list($k, $v) = array_map('trim', explode(',', $line, 2));
		if ($k !== '' && ($v === '0' || $v === '1')) { $out[$k] = array($k, (int)$v, $note); }
		$note = '';
	}
	return array_reverse(array_values($out));
}

// The current label of an identity: 1 (bot), 0 (human) or null (none).
function gp_gt_get($identity) {
	$id = gp_gt_identity($identity);
	if ($id === '') { return null; }
	$all = gp_gt_read();
	return array_key_exists($id, $all) ? $all[$id] : null;
}

// gp_gt_get() read again from the file, after a change in this request.
function gp_gt_get_fresh($identity) {
	gp_gt_read(true);
	return gp_gt_get($identity);
}

// Set ($label 1 or 0) or remove ($label null) the label of one identity. Returns array(ok, lang key, detail). Audit-logged: every change.
function gp_gt_set($identity, $label, $actor, $client_ip) {
	$id = gp_gt_identity($identity);
	if ($id === '') { return array(false, 'lbl_bad_identity', ''); }
	if ($label !== null && $label !== 0 && $label !== 1) { return array(false, 'err_generic', ''); }
	$path = gp_gt_path();
	$fh = @fopen($path, 'c+');
	if (!$fh) { return array(false, 'lbl_write_failed', basename($path)); }
	if (!flock($fh, LOCK_EX)) { fclose($fh); return array(false, 'lbl_write_failed', basename($path)); }
	$raw = (string)stream_get_contents($fh);
	$lines = $raw === '' ? array() : preg_split('/\r\n|\n|\r/', rtrim($raw, "\r\n"));
	$old = null;
	$out = array();
	$count = 0;
	foreach ($lines as $i => $line) {
		$t = trim($line);
		if ($t !== '' && $t[0] !== '#' && strpos($t, ',') !== false) {
			list($k, $v) = array_map('trim', explode(',', $t, 2));
			if ($k === $id && ($v === '0' || $v === '1')) {
				$old = (int)$v;
				// the note line the panel wrote above it goes with it
				if ($out && strncmp(end($out), '# panel: ', 9) === 0) { array_pop($out); }
				continue;
			}
			if ($v === '0' || $v === '1') { $count++; }
		}
		$out[] = $line;
	}
	if ($label !== null && $count >= GP_GT_MAX) { flock($fh, LOCK_UN); fclose($fh); return array(false, 'lbl_too_many', (string)GP_GT_MAX); }
	if ($label === null && $old === null) { flock($fh, LOCK_UN); fclose($fh); return array(true, 'lbl_none_to_remove', ''); }
	if ($label !== null) {
		$out[] = '# panel: ' . gmdate('Y-m-d H:i') . ' UTC ' . preg_replace('/[^A-Za-z0-9._-]/', '', (string)$actor);
		$out[] = $id . ',' . $label;
	}
	$body = $out ? implode("\n", $out) . "\n" : '';
	$tmp = $path . '.tmp' . getmypid();
	$ok = @file_put_contents($tmp, $body) !== false;
	if ($ok) { $mode = @fileperms($path); @chmod($tmp, $mode !== false && ($mode & 0777) !== 0 ? ($mode & 0777) : 0640); $ok = @rename($tmp, $path); }
	if (!$ok) { @unlink($tmp); }
	flock($fh, LOCK_UN);
	fclose($fh);
	if (!$ok) { return array(false, 'lbl_write_failed', basename($path)); }
	gp_gt_read(true);
	gp_audit_append(array('event' => $label === null ? 'label_remove' : 'label_set', 'actor' => (string)$actor, 'ip' => (string)$client_ip, 'key' => $id,
		'old' => $old === null ? null : array('label' => $old === 1 ? 'bot' : 'human'), 'new' => $label === null ? null : array('label' => $label === 1 ? 'bot' : 'human')));
	return array(true, $label === null ? 'lbl_removed' : ($label === 1 ? 'lbl_set_bot' : 'lbl_set_human'), '');
}

// The POST of the label buttons: identity, label = bot | human | clear. Returns array(ok, lang key, detail).
function gp_gt_handle_post(array $post, $actor, $client_ip) {
	$l = isset($post['label']) && is_string($post['label']) ? $post['label'] : '';
	$map = array('bot' => 1, 'human' => 0, 'clear' => null);
	if (!array_key_exists($l, $map)) { return array(false, 'err_generic', ''); }
	return gp_gt_set(isset($post['identity']) ? (string)$post['identity'] : '', $map[$l], $actor, $client_ip);
}

// The label buttons of one identity as a small form (admin only: the POST is admin-only in the ACL map too, so nobody else gets the buttons).
// $back: where to return (gp_quick_back). Shows the current label and, when there is one, "Remove label". $compact: for a table row that
// already names the identity.
function gp_label_actions_html($identity, $back, $role, $compact = false) {
	if (!gp_acl_allows($role, 'identity', 'POST')) { return ''; }
	$id = gp_gt_identity($identity);
	if ($id === '') { return ''; }
	$cur = gp_gt_get($id);
	$is_ip = filter_var($id, FILTER_VALIDATE_IP) !== false;
	$h = '<form method="post" action="index.php?r=identity" class="gp-quick gp-label-form" data-label-form="' . gp_e($id) . '"><input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">'
		. '<input type="hidden" name="identity" value="' . gp_e($id) . '"><input type="hidden" name="back" value="' . gp_e($back) . '">'
		. ($compact ? '' : '<span class="gp-quick-who gp-ltr"><b>' . gp_e(gp_t($is_ip ? 'ovr_q_ip' : 'ovr_q_dev')) . '</b> <span class="gp-mono">' . gp_e($id) . '</span></span> ')
		. '<span class="gp-badge ' . ($cur === 1 ? 'gp-badge-bad' : ($cur === 0 ? 'gp-badge-on' : 'gp-badge-off')) . '" data-label-state>' . gp_e(gp_t($cur === 1 ? 'lbl_is_bot' : ($cur === 0 ? 'lbl_is_human' : 'lbl_is_none'))) . '</span> ';
	// In a table row the two label buttons are "Bot" and "Human" on one line; their accessible name stays the full one.
	$btn = function ($value, $key) use ($compact) {
		$full = gp_t($key);
		$short = $compact && $value !== 'clear';
		return '<button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="label" value="' . $value . '"' . ($short ? ' aria-label="' . gp_e($full) . '" title="' . gp_e($full) . '"' : '') . '>'
			. gp_e($short ? gp_t($key . '_short') : $full) . '</button> ';
	};
	if ($compact) { $h .= '<span class="gp-label-btns">'; }
	if ($cur !== 1) { $h .= $btn('bot', 'lbl_btn_bot'); }
	if ($cur !== 0) { $h .= $btn('human', 'lbl_btn_human'); }
	if ($cur !== null) { $h .= $btn('clear', 'lbl_btn_clear'); }
	return $h . ($compact ? '</span>' : gp_tip('lbl_label')) . '</form>';
}
