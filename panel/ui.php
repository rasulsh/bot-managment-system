<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// Small markup helpers shared by the views: help tooltips and tabs. Plain
// functions that return or echo escaped HTML; the behaviour (open on hover, focus
// and tap, arrow keys, the URL hash) is one inline script in views/layout.php,
// and without it everything stays readable (tooltips show on focus, tabs stack).

// A "?" help button for a field. The text is lang.php key tip_<key>: what the
// field does, a safe value, the risk of a wrong one. Returns '' for a key with no
// text, so a missing tip never breaks a page (panel-selftest fails the build instead).
// Static assets (the stylesheet, the fonts): ONE helper builds every URL the panel emits, with a version query string, so a browser or a
// LiteSpeed / proxy cache can never serve an old copy after an update (and a versioned file may be cached for a year).
//
//     assets/app.css?v=<VERSION>-<8 hex of the file's contents>
//
// The hash is of the CONTENTS (not the mtime: a deploy tool may reset it), so the URL changes exactly when the file changes and also
// whenever VERSION does. Computed once per request (static cache). $rel is a bare file name inside panel/assets/ ([A-Za-z0-9._-]), or
// metis/<bare file name> for the one vendor folder (the compiled Metis / Bootstrap stylesheet, its icon and Inter fonts, scripts/build-panel-assets.sh).
// Any other folder is refused.
// No view, no stylesheet and no script may name an asset any other way (panel-selftest greps for it).
function gp_asset_version() {
	$p = dirname(__DIR__) . '/VERSION';
	$v = is_file($p) ? trim((string)@file_get_contents($p)) : '';
	return preg_match('/^[0-9][0-9A-Za-z._-]{0,31}$/', $v) ? $v : '0';
}

// $dir and $fresh are for the self-test (another directory, no cache).
function gp_asset_url($rel, $dir = null, $fresh = false) {
	static $cache = array();
	$rel = (string)$rel;
	if (!preg_match('/^(?:metis\/)?[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $rel)) { return 'assets/invalid'; }
	$base = $dir === null ? __DIR__ . '/assets' : rtrim((string)$dir, '/');
	$key = $base . '|' . $rel;
	if (!$fresh && isset($cache[$key])) { return $cache[$key]; }
	$file = $base . '/' . $rel;
	$h = is_file($file) ? substr((string)@md5_file($file), 0, 8) : '';
	$url = 'assets/' . $rel . '?v=' . gp_asset_version() . ($h !== '' ? '-' . $h : '');
	if (!$fresh) { $cache[$key] = $url; }
	return $url;
}

// The Bootstrap alert class of a message kind (ok / warn / error / info). The gp-flash-<kind> class stays next to it (scripts and tests read it).
function gp_alert_class($kind) {
	$map = array('ok' => 'alert-success', 'warn' => 'alert-warning', 'error' => 'alert-danger', 'info' => 'alert-info');
	return isset($map[$kind]) ? $map[$kind] : 'alert-secondary';
}

// IP list colours, one place: allow = blue, block = red. The word is always printed too (never colour alone).
function gp_ipl_badge_class($type) { return $type === 'block' ? 'gp-badge-ipl-block' : 'gp-badge-ipl-allow'; }

// The list type a log reason names (IPL_ALLOW:<id>, SH_IPL_BLOCK:<id>, ...): 'allow', 'block' or ''.
function gp_reason_ipl_type($reason) {
	return preg_match('/^(?:SH_)?IPL_(ALLOW|BLOCK):/', (string)$reason, $m) ? strtolower($m[1]) : '';
}

// Class of a reason badge in a log row: list reasons get the list colours, everything else stays neutral.
function gp_reason_badge_class($reason) {
	$t = gp_reason_ipl_type($reason);
	return $t === '' ? 'gp-badge-off' : gp_ipl_badge_class($t);
}

// --------------------------------------------------------------------------
// Messages in context. Every POST action belongs to ONE section of ONE page; its result message is drawn in that section
// (gp_msg), the redirect after it ends in #msg-<section>, and a small script scrolls to and focuses the message. A message
// whose section is not on the page falls back to the top of the page, so nothing is ever lost.
//
// The table: route / posted field => section id. Keep it in sync with the views (the self-test walks every POST form).
// --------------------------------------------------------------------------
function gp_post_section($route, array $post) {
	$s = function ($k) use ($post) { return isset($post[$k]) && is_string($post[$k]) ? $post[$k] : ''; };
	switch ((string)$route) {
		case 'dashboard': return 'killswitch';
		case 'identity': return 'identity-override';
		case 'overrides': return $s('from') === 'quick' ? '' : ($s('override') === 'clear' ? 'override-list' : ($s('from') === 'list' ? 'ovr-' . gp_row_key($s('identity')) : 'override-add'));
		case 'rules': return in_array($s('do'), array('save', 'preview'), true) ? 'rule-editor' : ($s('do') === 'discard_invalid' ? 'rules-file' : 'rules-list');
		case 'geo': return $s('do') === 'upload' || $s('do') === 'compile' ? 'geo-upload' : ($s('do') === 'rollback' ? 'geo-status' : 'geo-sources');
		case 'iplists': $d = $s('do'); if (strncmp($d, 'feed_', 5) === 0) { return $d === 'feed_save' ? 'feed-editor' : ($d === 'feed_delete' ? 'feeds-list' : 'fd-' . gp_row_key($s('id'))); } return ($d === 'save' || $d === 'preview') ? 'ipl-editor' : (($d === 'entry_add' || $d === 'entry_remove') ? 'ipl-entries' : ($d === 'compile' ? 'ipl-compile' : ($d === 'rollback' ? 'ipl-status' : 'ipl-lists')));
		case 'replay': return in_array($s('action'), array('apply', 'full'), true) ? 'replay-actions' : 'replay-run';
		case 'models': return substr($s('job'), -3) === 'clf' ? 'models-clf' : 'models-ml';
		case 'settings': return $s('action') === 'reset' ? 'settings-reset' : 'settings-save';
		case 'config_file': return 'config-file';
		case 'users': $d = $s('do'); return $d === 'create' ? 'users-create' : ($d === 'unlock' ? 'users-unlock' : ($d === 'delete' || $s('username') === '' ? 'users-list' : 'usr-' . gp_row_key($s('username'))));
		case 'account': return 'account-password';
		case 'update': $d = $s('do'); return in_array($d, array('upload', 'discard'), true) ? 'update-upload' : ($d === 'apply' ? 'update-apply' : ($d === 'verify' ? 'update-verify' : 'update-history'));
		case 'jobs': return isset($post['logindex']) ? 'jobs-logindex' : (isset($post['cron_refresh']) ? 'jobs-cron' : (isset($post['perm_refresh']) ? 'jobs-perms' : (isset($post['seen']) ? 'jobs-detail' : 'jobs-start')));
	}
	return '';
}

// The Undo button of a message ('' when it offers none): a form of its own, so it works without JavaScript.
function gp_undo_html(array $m) {
	if (empty($m['undo']) || !function_exists('gp_csrf_token')) { return ''; }
	$h = '<form method="post" action="index.php?r=' . gp_e($m['undo']['r']) . '" class="gp-undo" data-undo><input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">';
	foreach ($m['undo']['f'] as $k => $v) { $h .= '<input type="hidden" name="' . gp_e($k) . '" value="' . gp_e($v) . '">'; }
	return $h . '<button type="submit" class="g-btn g-s btn btn-sm btn-outline-secondary">' . gp_e(gp_t('undo')) . '</button></form>';
}

// A short stable key of one row (an identity, a user, a list id), for sections that exist once per row: msg-<prefix>-<key>.
// A destructive button inside its POST form (2026.12.24). With the script the button is shown as it is, and the form's data-confirm is
// asked in the panel's dialog. Without it the button is behind a first press that says what will happen, so one stray click does nothing.
function gp_sure($button_html, $msg, $label, $cls = 'g-btn g-s', $icon_html = '') {
	return '<details class="g-sure"><summary class="' . gp_e($cls) . '">' . $icon_html . gp_e($label) . '</summary><p class="g-sure-why">' . gp_e($msg) . '</p>' . $button_html . '</details>';
}

function gp_row_key($value) { return substr(md5((string)$value), 0, 8); }

function gp_section_valid($id) { return is_string($id) && preg_match('/^[a-z0-9-]{1,40}$/', $id) === 1; }

// The messages of one section, drawn where the action's button is. Ok / warning = role=status, error = role=alert. The wrapper
// is the scroll and focus target (#msg-<id>). Marks the section as drawn so the layout does not repeat it at the top.
// Whether a section has a message waiting: a folded section opens for it (gp_msg() itself draws the message, once).
function gp_has_msg($id) {
	global $gp_flash;
	foreach ((array)$gp_flash as $m) { if (($m['section'] ?? '') === $id) { return true; } }
	return false;
}

function gp_msg($id) {
	global $gp_flash;
	if (empty($gp_flash) || !gp_section_valid($id) || !empty($GLOBALS['gp_msg_drawn'][$id])) { return ''; }
	$h = '';
	foreach ($gp_flash as $m) {
		if (($m['section'] ?? '') !== $id) { continue; }
		$h .= '<div class="gp-flash gp-flash-' . gp_e($m['kind']) . ' alert ' . gp_alert_class($m['kind']) . '" role="' . ($m['kind'] === 'error' ? 'alert' : 'status') . '">' . gp_e($m['message']) . gp_undo_html($m) . '</div>';
	}
	if ($h === '') { return ''; }
	$GLOBALS['gp_msg_drawn'][$id] = true;
	return '<div class="gp-msg" id="msg-' . gp_e($id) . '" tabindex="-1" data-gp-msg>' . $h . '</div>';
}

// A link to a section of the project's documentation (the panel ships no docs of its own; the base address is the lang key docs_url, a link
// the visitor follows, never something this page loads). The text always names the file and section too,
// so it is useful offline. $anchor is the GitHub heading anchor.
function gp_docs_link($file, $anchor, $label_key) {
	$url = gp_t('docs_url') . rawurlencode($file) . ($anchor !== '' ? '#' . rawurlencode($anchor) : '');
	return '<a href="' . gp_e($url) . '" target="_blank" rel="noopener noreferrer">' . gp_e(gp_t($label_key)) . '</a>';
}

// The classifier's label progress as markup, one block (Models page and dashboard details). Empty string when nothing is recorded yet.
function gp_clf_labels_html($l) {
	if (!is_array($l)) { return '<p class="gp-help">' . gp_e(gp_t('mdl_labels_none')) . '</p>'; }
	$done = $l['positives'] >= $l['needed'];
	$pct = (int)min(100, round(100 * $l['positives'] / max(1, $l['needed'])));
	$h = '<div class="gp-stat-row"><span class="gp-stat-key">' . gp_e(gp_t('mdl_labels')) . '</span>'
		. '<span class="gp-stat-val"><span class="gp-badge ' . ($done ? 'gp-badge-on' : 'gp-badge-info') . ' badge" data-clf-labels="' . (int)$l['positives'] . '/' . (int)$l['needed'] . '">'
		. gp_e(gp_num($l['positives']) . ' / ' . gp_num($l['needed'])) . ' ' . gp_e(gp_t('mdl_labels_positives')) . '</span> <span class="gp-help">(' . gp_e((string)$pct) . '%)</span></span></div>'
		. '<p class="gp-help">' . gp_e(gp_t('mdl_labels_sources')) . ': ' . gp_e(gp_t('mdl_src_honeypot')) . ' <strong>' . gp_e(gp_num($l['sources']['honeypot'])) . '</strong>, '
		. gp_e(gp_t('mdl_src_refuted')) . ' <strong>' . gp_e(gp_num($l['sources']['refuted_claim'])) . '</strong>, ' . gp_e(gp_t('mdl_src_truth')) . ' <strong>' . gp_e(gp_num($l['sources']['ground_truth'])) . '</strong>. '
		. gp_e(gp_t('mdl_labels_humans')) . ': ' . gp_e(gp_num($l['humans'])) . '. ' . gp_docs_link('08-ANALYZER-PHASES.md', 'classifier-labels-how-each-source-is-set-up', 'mdl_labels_howto') . ' <span class="gp-mono gp-ltr">(docs/08-ANALYZER-PHASES.md, "Classifier labels")</span></p>';
	// Identities next to sessions, per class and per source (2026.11.44): the gates count identities.
	if (!empty($l['has_ids'])) {
		$rows = array(
			array(gp_t('mdl_lbl_bot') . ' - ' . gp_t('mdl_src_honeypot'), $l['sources_ids']['honeypot'], $l['sources']['honeypot']),
			array(gp_t('mdl_lbl_bot') . ' - ' . gp_t('mdl_src_refuted'), $l['sources_ids']['refuted_claim'], $l['sources']['refuted_claim']),
			array(gp_t('mdl_lbl_bot') . ' - ' . gp_t('mdl_src_truth'), $l['sources_ids']['ground_truth'], $l['sources']['ground_truth']),
			array(gp_t('mdl_lbl_bot'), $l['positive_ids'], $l['positives']),
			array(gp_t('mdl_lbl_human') . ' - ' . gp_t('mdl_src_handshake'), $l['human_sources_ids']['human'], $l['human_sources']['human']),
			array(gp_t('mdl_lbl_human') . ' - ' . gp_t('mdl_src_purchased'), $l['human_sources_ids']['purchased'] ?? 0, $l['human_sources']['purchased'] ?? 0, 'purchased'),
			array(gp_t('mdl_lbl_human') . ' - ' . gp_t('mdl_src_truth'), $l['human_sources_ids']['ground_truth'], $l['human_sources']['ground_truth']),
			array(gp_t('mdl_lbl_human'), $l['human_ids'], $l['humans']),
		);
		$h .= '<table class="gp-table table table-hover align-middle" data-clf-label-table="1"><thead class="table-light"><tr><th>' . gp_e(gp_t('mdl_lbl_class')) . '</th><th>' . gp_e(gp_t('mdl_lbl_ids'))
			. '</th><th>' . gp_e(gp_t('mdl_lbl_sessions')) . '</th></tr></thead><tbody>';
		$routes = isset($l['purchase_routes']) && is_array($l['purchase_routes']) ? $l['purchase_routes'] : array();
		foreach ($rows as $r) {
			$h .= '<tr><td>' . gp_e($r[0]) . '</td><td>' . gp_e(gp_num($r[1])) . '</td><td>' . gp_e(gp_num($r[2])) . '</td></tr>';
			// 2026.12.12: under "completed a purchase", one row per purchase route ("checkout/success: N identities"), so the operator
			// sees which routes match on the shop. A route nobody reached shows 0.
			if (($r[3] ?? '') === 'purchased') {
				foreach ($routes as $rt) {
					$h .= '<tr data-clf-purchase-route="' . gp_e($rt['route']) . '"><td style="padding-inline-start:1.5rem"><span class="gp-help">' . gp_e(gp_t('mdl_src_route'))
						. '</span> <code class="gp-mono gp-ltr" dir="ltr">' . gp_e($rt['route']) . '</code></td><td>' . gp_e(gp_num($rt['ids'])) . '</td><td>' . gp_e(gp_num($rt['sessions'])) . '</td></tr>';
				}
			}
		}
		$h .= '</tbody></table>';
		if ($routes) { $h .= '<p class="gp-help" data-clf-routes-note="1">' . gp_e(gp_t('mdl_routes_note')) . '</p>'; }
	}
	return $h;
}

// The honest evaluation of one classifier bundle (2026.11.44), from the snapshot: the gates line by line, the confusion matrix of
// the test identities, the human false-positive rate with its 95 % upper bound, the behaviour-only model next to it, the
// time-forward check, and the promotion Replay. A bundle without a grouped evaluation says so and nothing else.
function gp_clf_eval_html(array $m) {
	$metrics = isset($m['metrics']) && is_array($m['metrics']) ? $m['metrics'] : array();
	$gates = isset($m['gates']) && is_array($m['gates']) ? $m['gates'] : array();
	$h = '<div class="gp-stat-row"><span class="gp-stat-key">' . gp_e(gp_t('mdl_eligible')) . gp_tip('mdl_eligible') . '</span><span class="gp-badge '
		. (!empty($m['eligible']) ? 'gp-badge-on' : 'gp-badge-bad') . ' badge" data-clf-eligible="' . (!empty($m['eligible']) ? '1' : '0') . '">'
		. gp_e(!empty($m['eligible']) ? gp_t('mdl_eligible_yes') : gp_t('mdl_eligible_no')) . '</span></div>';
	if ($gates) {
		// 2026.12.20: in its own box that scrolls sideways (a focusable, named region), like the metrics table below: on a phone the
		// candidate's gate table is wider than the column and was cut off at the screen's edge.
		$h .= '<div class="gp-table-wrap table-responsive" tabindex="0" role="region" aria-label="' . gp_e(gp_t('mdl_gates_region')) . '" data-clf-gates-scroll>'
			. '<table class="gp-table gp-clf-gates table table-hover align-middle" data-clf-gates="1"><thead class="table-light"><tr><th>' . gp_e(gp_t('mdl_gate')) . '</th><th>' . gp_e(gp_t('mdl_gate_value'))
			. '</th><th>' . gp_e(gp_t('mdl_gate_need')) . '</th><th></th></tr></thead><tbody>';
		// Three results (2026.12.19): ok, fails, and "not enough data" for a gate that cannot be measured on this data (not eligible
		// either). The analyzer's detail (what the number was measured on) goes under the value.
		$badges = array('ok' => array('gp-badge-on', 'mdl_gate_ok'), 'fail' => array('gp-badge-bad', 'mdl_gate_fail'), 'no_data' => array('gp-badge-warn', 'mdl_gate_nodata'));
		foreach ($gates as $g) {
			if (!is_array($g)) { continue; }
			$name = (string)($g['name'] ?? '');
			$label = gp_t('mdl_gate_' . $name);
			$state = gp_clf_gate_state($g);
			$detail = is_scalar($g['detail'] ?? null) ? (string)$g['detail'] : '';
			$h .= '<tr data-clf-gate="' . gp_e($name) . '" data-gate-state="' . gp_e($state) . '"><td>' . gp_e($label === 'mdl_gate_' . $name ? $name : $label) . '</td><td><span class="gp-mono">'
				. gp_e(is_scalar($g['value'] ?? '') ? (string)$g['value'] : '') . '</span>' . ($detail !== '' ? '<div class="gp-help">' . gp_e($detail) . '</div>' : '')
				. '</td><td class="gp-mono">' . gp_e((string)($g['need'] ?? '')) . '</td><td><span class="gp-badge ' . $badges[$state][0] . ' badge">'
				. gp_e(gp_t($badges[$state][1])) . '</span></td></tr>';
		}
		$h .= '</tbody></table></div>';
	}
	if ((int)($metrics['eval_version'] ?? 0) < 2) { return $h; }
	$parts = array('test' => gp_t('mdl_full_model'), 'behaviour_only' => gp_t('mdl_behaviour_only'));
	// 2026.12.20: the table sits in its own box that scrolls sideways (a keyboard-focusable, named region, as on the GeoIP page) and the
	// row names keep one line at a sensible width (gp-clf-metrics): in a column narrower than the table they were squeezed to one letter
	// per line, and on a phone the table pushed the whole card past the screen. The human false-positive rate is no longer a column (its
	// sentence made the table wider than the column at 1440 px): it is one line per row under the table, "Full model: 0 of 888 human
	// identities, at most 0.3 %", named by the list (the old column header) and with the "?" help next to its first line.
	$h .= '<div class="gp-table-wrap table-responsive gp-clf-metrics-wrap" tabindex="0" role="region" aria-label="' . gp_e(gp_t('mdl_metrics_region')) . '" data-clf-metrics-scroll>'
		. '<table class="gp-table gp-clf-metrics table table-hover align-middle" data-clf-confusion="1"><thead class="table-light"><tr><th></th><th>' . gp_e(gp_t('mdl_precision')) . '</th><th>' . gp_e(gp_t('mdl_recall'))
		. '</th><th>tn / fp / fn / tp</th></tr></thead><tbody>';
	$fpr_lines = '';
	foreach ($parts as $k => $label) {
		$p = isset($metrics[$k]) && is_array($metrics[$k]) ? $metrics[$k] : array();
		$c = isset($p['confusion']) && is_array($p['confusion']) ? $p['confusion'] : array();
		$humans = (int)($p['human_ids'] ?? 0);
		$fpr = sprintf(gp_t('mdl_fpr_fmt'), (int)($c['fp'] ?? 0), $humans, gp_num(100 * (float)($p['human_fpr_upper'] ?? 1), 1));
		if (empty($p['fpr_meaningful'])) { $fpr .= ' ' . gp_t('mdl_fpr_meaningless'); }
		$h .= '<tr><td class="gp-clf-metrics-name">' . gp_e($label) . '</td><td>' . gp_e(gp_num((float)($p['precision'] ?? 0), 3)) . '</td><td>' . gp_e(gp_num((float)($p['recall'] ?? 0), 3))
			. '</td><td class="gp-mono">' . gp_e((int)($c['tn'] ?? 0) . ' / ' . (int)($c['fp'] ?? 0) . ' / ' . (int)($c['fn'] ?? 0) . ' / ' . (int)($c['tp'] ?? 0)) . '</td></tr>';
		$first = $fpr_lines === '';
		$fpr_lines .= '<li data-clf-fpr="' . gp_e($k) . '"' . (empty($p['fpr_meaningful']) ? ' data-fpr-meaningless="1"' : '') . '>'
			. gp_e($label . ': ' . $fpr) . ($first ? ' ' . gp_tip('mdl_human_fpr') : '') . '</li>';
	}
	$h .= '</tbody></table></div>';
	$h .= '<ul class="gp-clf-fpr" aria-label="' . gp_e(gp_t('mdl_human_fpr')) . '" data-clf-fpr-lines>' . $fpr_lines . '</ul>';
	$h .= '<p class="gp-help">' . gp_e(sprintf(gp_t('mdl_split_fmt'), (int)($metrics['ids_train'] ?? 0), (int)($metrics['ids_val'] ?? 0), (int)($metrics['ids_test'] ?? 0)));
	$tf = isset($metrics['time_forward']) && is_array($metrics['time_forward']) ? $metrics['time_forward'] : array();
	$h .= ' ' . gp_e(!empty($tf['ok'])
		? sprintf(gp_t('mdl_tf_fmt'), (string)($tf['cut'] ?? '?'), gp_num((float)($tf['precision'] ?? 0), 3), gp_num((float)($tf['recall'] ?? 0), 3), (int)(($tf['confusion']['fp'] ?? 0)), (int)($tf['human_ids'] ?? 0))
		: sprintf(gp_t('mdl_tf_skip'), (string)($tf['reason'] ?? ''))) . '</p>';
	return $h;
}

// The promotion Replay (what this candidate with signals.clf on would have changed over the last 7 days).
function gp_clf_replay_html($r) {
	if (!is_array($r)) { return '<p class="gp-help">' . gp_e(gp_t('mdl_no_replay')) . '</p>'; }
	if (!empty($r['error'])) { return '<p class="gp-help">' . gp_e(gp_t('mdl_no_replay')) . ' <span class="gp-mono gp-ltr">' . gp_e((string)$r['error']) . '</span></p>'; }
	$moves = array();
	foreach ((isset($r['movement']) && is_array($r['movement']) ? $r['movement'] : array()) as $k => $v) { $moves[] = $k . ' ' . gp_num((int)$v); }
	return '<div data-clf-replay="1"><p class="gp-help">' . gp_e(sprintf(gp_t('mdl_replay_fmt'), (int)($r['days'] ?? 7), (string)($r['at'] ?? '?'))) . '</p><ul class="gp-help">'
		. '<li>' . gp_e(sprintf(gp_t('mdl_replay_ids'), gp_num((int)($r['ids_scored'] ?? 0)), gp_num((int)($r['ids_flagged'] ?? 0)))) . '</li>'
		. '<li>' . gp_e(sprintf(gp_t('mdl_replay_stricter'), gp_num((int)($r['stricter'] ?? 0)), gp_num((int)($r['considered'] ?? 0)), gp_num((int)($r['ids_stricter'] ?? 0)))) . ($moves ? ' <span class="gp-mono gp-ltr">' . gp_e(implode(', ', $moves)) . '</span>' : '') . '</li>'
		. '<li>' . gp_e(sprintf(gp_t('mdl_replay_humans'), gp_num((int)($r['human_newly_restricted'] ?? 0)), gp_num((int)($r['human_rows'] ?? 0)), gp_num((int)($r['human_ids_stricter'] ?? 0)))) . '</li>'
		. '<li>' . gp_e(sprintf(gp_t('mdl_replay_bots'), gp_num((int)($r['bot_newly_caught'] ?? 0)), gp_num((int)($r['bot_rows'] ?? 0)))) . '</li>'
		// 2026.12.19: flagged identities (not labelled human) that no rule, IP list, rate limit or score stopped (a Replay before: absent).
		. (array_key_exists('ids_flagged_unstopped', $r) ? '<li data-clf-replay-unstopped="1">' . gp_e(sprintf(gp_t('mdl_replay_unstopped'), gp_num((int)$r['ids_flagged_unstopped']))) . '</li>' : '')
		. '</ul></div>';
}

// A background job by its plain name, with the technical name (the cron argument, the log field) in small grey monospace next to it, so
// the docs, the crontab and the logs still match what the panel says. Unknown jobs show their technical name only.
function gp_job_name($job) {
	$k = 'job_n_' . str_replace('-', '_', (string)$job);
	$t = gp_t($k);
	return $t === $k ? (string)$job : $t;
}
function gp_job_name_html($job) {
	$n = gp_job_name($job);
	return $n === (string)$job ? '<span class="gp-mono">' . gp_e($job) . '</span>' : gp_e($n) . ' <span class="gp-tech">' . gp_e($job) . '</span>';
}

// $tech: the technical name (a config key) the label stands for; shown at the end of the bubble in monospace, so the plain label and the
// docs / logs always meet (2026.11.45).
function gp_tip($key, $tech = '') {
	static $n = 0;
	$text = gp_t('tip_' . $key);
	if ($text === 'tip_' . $key) { return ''; }
	$id = 'tip-' . (++$n);
	return '<span class="gp-tip"><button type="button" class="gp-tip-btn" aria-describedby="' . $id . '" aria-label="' . gp_e(gp_t('tip_label')) . '">?</button>'
		. '<span role="tooltip" id="' . $id . '" class="gp-tip-box">' . gp_e($text) . ($tech !== '' ? ' <code class="gp-tip-key">' . gp_e($tech) . '</code>' : '') . '</span></span>';
}

// Open a tab group. $tabs: id => label. $errors: id => number of errors in that tab (-1: open that tab without an error badge).
// The tab with the first error opens on load (and every tab with errors gets a badge);
// otherwise the URL hash (#<group>-<tab>) or the first tab.
// $side (2026.11.50, ui-audit NAV-3): a vertical sub-menu in headed groups instead of a wrapping strip: lang key of the group heading =>
// list of tab ids, in order (the tabs are drawn in that order). From 1024 px the menu stands left of the panels; below, a <select> with
// the same groups replaces it. The tab ids, and so the URL hashes (#<group>-<tab>), do not change.
function gp_tabs_begin($group, array $tabs, array $errors = array(), array $side = array(), $lead_html = '') {
	$open = '';
	foreach ($tabs as $id => $label) { if (!empty($errors[$id])) { $open = $id; break; } }
	echo '<div class="gp-tabs' . ($side ? ' gp-tabs-side' : '') . '" data-tabs="' . gp_e($group) . '"' . ($open !== '' ? ' data-open="' . gp_e($open) . '"' : '') . '>' . $lead_html;
	$order = array();
	if ($side) {
		echo '<select class="gp-input gp-tabselect form-select" data-tabselect aria-label="' . gp_e(gp_t('set_section_pick')) . '">';
		foreach ($side as $gkey => $ids) {
			echo '<optgroup label="' . gp_e(gp_t($gkey)) . '">';
			foreach ($ids as $id) {
				if (!isset($tabs[$id])) { continue; }
				$n = isset($errors[$id]) ? (int)$errors[$id] : 0;
				echo '<option value="' . gp_e($id) . '">' . gp_e($tabs[$id] . ($n > 0 ? ' (' . $n . ')' : '')) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select>';
	}
	// Bootstrap's nav: tabs on a page, pills for the side menu of Settings. The script sets .active next to aria-selected.
	echo '<div class="gp-tablist nav ' . ($side ? 'nav-pills' : 'nav-tabs') . '" role="tablist" aria-label="' . gp_e(gp_t('tabs_label')) . '"' . ($side ? ' aria-orientation="vertical"' : '') . '>';
	if ($side) {
		foreach ($side as $gkey => $ids) {
			$order[] = array('h', gp_t($gkey));
			foreach ($ids as $id) { if (isset($tabs[$id])) { $order[] = array('t', $id); } }
		}
		foreach ($tabs as $id => $label) {                         // a tab missing from the groups is still drawn, last
			$in = false;
			foreach ($side as $ids) { if (in_array($id, $ids, true)) { $in = true; break; } }
			if (!$in) { $order[] = array('t', $id); }
		}
	} else {
		foreach ($tabs as $id => $label) { $order[] = array('t', $id); }
	}
	foreach ($order as $o) {
		if ($o[0] === 'h') { echo '<p class="gp-tabgroup-h" role="presentation">' . gp_e($o[1]) . '</p>'; continue; }
		$id = $o[1]; $label = $tabs[$id];
		$n = isset($errors[$id]) ? (int)$errors[$id] : 0;
		echo '<button type="button" class="gp-tab nav-link" role="tab" id="tab-' . gp_e($group . '-' . $id) . '" data-tab="' . gp_e($id)
			. '" aria-controls="panel-' . gp_e($group . '-' . $id) . '" aria-selected="false" tabindex="-1">' . gp_e($label);
		if ($n > 0) { echo ' <span class="gp-tab-badge badge rounded-pill" title="' . gp_e(gp_t('tabs_errors')) . '">' . gp_e((string)$n) . '</span>'; }
		echo '</button>';
	}
	echo '</div>';
}

function gp_tab_begin($group, $id, $label) {
	echo '<section class="gp-tabpanel" role="tabpanel" id="panel-' . gp_e($group . '-' . $id) . '" aria-labelledby="tab-' . gp_e($group . '-' . $id)
		. '" data-panel="' . gp_e($id) . '"><h2 class="gp-tabpanel-title">' . gp_e($label) . '</h2>';
}

// The three request testers (Rules, IP lists, GeoIP) carry one name, "Test a request" (ui-audit UX-13), and link to each other. $here: the
// page this one is on (rules | iplists | geo); the other two are linked.
function gp_tester_links($here) {
	$all = array('rules' => array('nav_rules', 'index.php?r=rules#rules-test'), 'iplists' => array('nav_iplists', 'index.php?r=iplists#ipl-tester'),
		'geo' => array('nav_geo', 'index.php?r=geo#geo-tester'));
	$links = array();
	foreach ($all as $k => $d) {
		if ($k !== $here) { $links[] = '<a href="' . gp_e($d[1]) . '" data-tester-link="' . gp_e($k) . '">' . gp_e(gp_t($d[0])) . '</a>'; }
	}
	return '<p class="gp-help" data-tester-links>' . gp_e(gp_t('tester_also')) . ' ' . implode(' · ', $links) . '</p>';
}

function gp_tab_end() { echo '</section>'; }
function gp_tabs_end() { echo '</div>'; }

// --------------------------------------------------------------------------
// Render helpers (Round 8 P1, 2026.11.50). docs/design-system.md describes each one with its markup. Every helper escapes what it
// prints; arguments named *_html are already-safe markup the caller built (another helper's output, gp_tip(), a form control).
// --------------------------------------------------------------------------

// A unique id for a form control on this page: fld-1, fld-2, ... (or <prefix>-N). A <label for> needs one, and a field drawn in a loop
// gets a new one each time.
function gp_fid($prefix = 'fld') {
	static $n = 0;
	$prefix = preg_match('/^[a-z][a-z0-9-]{0,30}$/', (string)$prefix) ? (string)$prefix : 'fld';
	return $prefix . '-' . (++$n);
}

// One form field: the label (a real <label for>, so clicking it focuses the control and the control has an accessible name), the help
// button NEXT to the label, never inside it (a <label> names its first labelable descendant: a help button inside took the label for
// itself, ui-audit RA-5), the control, a help line and the error under the field.
//   $id            the control's id (the control in $control_html must carry it)
//   $label         plain text
//   $control_html  the <input>, <select> or <textarea>
//   $opt           tip: gp_tip key, tech: config key shown in the tip, help: plain text, error: plain text, class: extra class on the wrapper
function gp_field($id, $label, $control_html, array $opt = array()) {
	$err = isset($opt['error']) ? (string)$opt['error'] : '';
	$h = '<div class="gp-field' . (!empty($opt['class']) ? ' ' . gp_e($opt['class']) : '') . ($err !== '' ? ' gp-field-invalid' : '') . '">'
		. '<span class="gp-label form-label"><label for="' . gp_e($id) . '">' . gp_e($label) . '</label>'
		. (!empty($opt['tip']) ? gp_tip($opt['tip'], isset($opt['tech']) ? (string)$opt['tech'] : '') : '') . '</span>'
		. $control_html;
	if (!empty($opt['help'])) { $h .= '<span class="gp-help form-text">' . gp_e($opt['help']) . '</span>'; }
	if ($err !== '') { $h .= '<span class="gp-error invalid-feedback d-block" role="alert">' . gp_e($err) . '</span>'; }
	return $h . '</div>';
}

// A button or a link that looks like one. Kinds (one scheme on every page, ui-audit UX-3 / UX-4):
//   primary    the page's main forward action: at most ONE per view
//   secondary  everything else (Filter, Test, Cancel, Export ...)
//   danger     destructive or protection-lowering actions only (Delete, Pause all protection, Empty the list)
//   quiet      low-emphasis actions inside rows and cards
// $opt: href (a link instead of a button), type (submit | button, default submit), name, value, size (sm), attrs (array of extra
// attribute => value pairs, escaped), form (the id of the form a button belongs to).
function gp_button($label, $kind = 'secondary', array $opt = array()) {
	$cls = array('primary' => 'gp-btn-primary', 'secondary' => 'gp-btn-ghost', 'danger' => 'gp-btn-danger', 'quiet' => 'gp-btn-quiet');
	$bs = array('primary' => 'btn-primary', 'secondary' => 'btn-outline-secondary', 'danger' => 'btn-danger');
	$bk = isset($cls[$kind]) ? $kind : 'secondary';
	$sm = !empty($opt['size']) && $opt['size'] === 'sm';
	// The gp-* hooks first (scripts and tests read them), then the Bootstrap classes that draw the button.
	$c = 'gp-btn ' . $cls[$bk] . ($sm ? ' gp-btn-sm' : '') . ' btn' . ($bk === 'quiet' ? '' : ' ' . $bs[$bk]) . ($sm ? ' btn-sm' : '');
	$a = '';
	foreach (array('name', 'value', 'form') as $k) { if (isset($opt[$k])) { $a .= ' ' . $k . '="' . gp_e((string)$opt[$k]) . '"'; } }
	foreach ((isset($opt['attrs']) && is_array($opt['attrs']) ? $opt['attrs'] : array()) as $k => $v) {
		if (preg_match('/^[a-z][a-z0-9-]*$/', (string)$k)) { $a .= ' ' . $k . '="' . gp_e((string)$v) . '"'; }
	}
	// icon: a Bootstrap Icon before the label (Metis page actions: "+ Add User"); decorative, the label stays the name.
	$ic = !empty($opt['icon']) && preg_match('/^bi-[a-z0-9-]+$/', (string)$opt['icon']) ? '<i class="bi ' . $opt['icon'] . ' me-1" aria-hidden="true"></i>' : '';
	if (isset($opt['href'])) { return '<a class="' . $c . '" href="' . gp_e((string)$opt['href']) . '"' . $a . '>' . $ic . gp_e($label) . '</a>'; }
	$type = (isset($opt['type']) && $opt['type'] === 'button') ? 'button' : 'submit';
	return '<button class="' . $c . '" type="' . $type . '"' . $a . '>' . $ic . gp_e($label) . '</button>';
}

// A table row's "…" menu (2026.12.20). A row keeps one main action as a button; its other actions sit in this menu, the Metis row
// dropdown built on <details> / <summary> (no Bootstrap script, so the Content-Security-Policy is unchanged). It opens and closes without
// any script. The layout script closes it on Esc (the focus goes back to its button), on a click outside it and when another menu opens
// (data-gp-dropdown, as the header menus), and (data-row-menu) places the list next to its button above the table's scroll box, moves
// through the entries with the arrow keys and closes the menu when the focus leaves it.
// $name: what the row is; the button is named "More actions: <name>". $items: entries from gp_row_menu_link() / gp_row_menu_post(), or
// the string 'divider' for a line between groups.
function gp_row_menu($name, array $items) {
	$h = '<details class="dropdown gp-rowmenu" data-gp-dropdown data-row-menu>'
		. '<summary class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm gp-rowmenu-btn" aria-label="' . gp_e(gp_t('tbl_more_actions') . ': ' . $name) . '" title="' . gp_e(gp_t('tbl_more_actions')) . '">'
		// three dots drawn inline (the shape of Bootstrap Icons' three-dots): no glyph to add to the panel's icon subset
		. '<svg class="gp-rowmenu-dots" viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false"><circle cx="3" cy="8" r="1.5"/><circle cx="8" cy="8" r="1.5"/><circle cx="13" cy="8" r="1.5"/></svg></summary>'
		. '<ul class="dropdown-menu dropdown-menu-end gp-rowmenu-list">';
	foreach ($items as $it) { $h .= $it === 'divider' ? '<li><hr class="dropdown-divider"></li>' : '<li>' . $it . '</li>'; }
	return $h . '</ul></details>';
}

// An entry of gp_row_menu() that is a link. $href is escaped here; $aria: the accessible name when the label alone is not enough.
function gp_row_menu_link($label, $href, $aria = '') {
	return '<a class="dropdown-item" href="' . gp_e((string)$href) . '"' . ($aria !== '' ? ' aria-label="' . gp_e($aria) . '"' : '') . '>' . gp_e($label) . '</a>';
}

// An entry of gp_row_menu() that is a POST form of its own: the CSRF token, then $fields (name => value, hidden), and the entry is the
// form's submit button, $submit = array(name, value). $o: confirm (the form's data-confirm question, asked by the layout script before it
// is sent), danger (drawn as a destructive entry: red, set apart), aria (the button's accessible name).
function gp_row_menu_post($label, $action, array $fields, array $submit, array $o = array()) {
	$h = '<form method="post" action="' . gp_e((string)$action) . '"' . (!empty($o['confirm']) ? ' data-confirm="' . gp_e((string)$o['confirm']) . '"' : '') . '>'
		. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">';
	foreach ($fields as $k => $v) { $h .= '<input type="hidden" name="' . gp_e((string)$k) . '" value="' . gp_e((string)$v) . '">'; }
	$cls = 'dropdown-item' . (!empty($o['danger']) ? ' gp-rowmenu-danger' : '');
	$b = '<button class="' . $cls . '" type="submit" name="' . gp_e((string)$submit[0]) . '" value="' . gp_e((string)$submit[1]) . '"'
		. (!empty($o['aria']) ? ' aria-label="' . gp_e((string)$o['aria']) . '"' : '') . '>' . gp_e($label) . '</button>';
	return $h . (!empty($o['confirm']) ? gp_sure($b, (string)$o['confirm'], $label, $cls) : $b) . '</form>';
}

// A message box. $kind: ok | warn | error | info. Errors are role=alert (read out at once), the others role=status.
function gp_alert($kind, $text, array $opt = array()) {
	$k = in_array($kind, array('ok', 'warn', 'error', 'info'), true) ? $kind : 'info';
	return '<div class="gp-flash gp-flash-' . $k . ' alert ' . gp_alert_class($k) . '" role="' . ($k === 'error' ? 'alert' : 'status') . '"'
		. (!empty($opt['id']) ? ' id="' . gp_e($opt['id']) . '"' : '') . '>' . gp_e($text) . (isset($opt['action_html']) ? ' ' . $opt['action_html'] : '') . '</div>';
}

// An empty list or page: what is missing, why it matters, and the next step (a button or link, optional).
// The Metis empty state: a quiet icon tile, the title, one line of text, the action under it, centred.
function gp_empty_state($title, $text = '', $action_html = '', $icon = 'bi-inbox') {
	return '<div class="gp-empty text-center" data-empty><div class="gp-empty-icon" aria-hidden="true"><i class="bi ' . gp_e($icon) . '"></i></div>'
		. '<p class="gp-empty-title">' . gp_e($title) . '</p>'
		. ($text !== '' ? '<p class="gp-empty-text">' . gp_e($text) . '</p>' : '') . ($action_html !== '' ? '<div class="gp-empty-act">' . $action_html . '</div>' : '') . '</div>';
}

// A breadcrumb trail above the h1 of a sub-page. $items: list of array(label, href); the last item is the current page (no link,
// aria-current). Returns '' for fewer than two items. $cls: an extra class (gp-crumbs-phone: the copy shown only on a phone, below).
function gp_breadcrumbs(array $items, $cls = '') {
	if (count($items) < 2) { return ''; }
	$h = '<nav class="gp-crumbs' . ($cls !== '' ? ' ' . gp_e($cls) : '') . '" aria-label="' . gp_e(gp_t('crumbs_label')) . '"><ol class="breadcrumb">';
	$last = count($items) - 1;
	foreach (array_values($items) as $i => $it) {
		$label = (string)($it[0] ?? '');
		$h .= '<li class="breadcrumb-item' . ($i === $last ? ' active' : '') . '">' . ($i === $last || empty($it[1]) ? '<span' . ($i === $last ? ' aria-current="page"' : '') . '>' . gp_e($label) . '</span>'
			: '<a href="' . gp_e((string)$it[1]) . '">' . gp_e($label) . '</a>') . '</li>';
	}
	return $h . '</ol></nav>';
}

// The page header, the Metis way: breadcrumbs (optional), the h1 and one plain sentence of purpose on the left, the page's actions on the
// right (stacked under the title on a phone). A grey meta line (a file, a path, a docs link: the technical part, ui-audit UX-5) and the
// "About this page" block sit under the sentence: the longer explanation of a page is there, collapsed, so the page's content starts
// above the fold. After the header the layout draws the role banner (UX-14).
//   $opt: crumbs (gp_breadcrumbs items), sub (plain text), sub_html (markup after sub), meta_html, actions_html, after_html (a full-width
//   row under the title, e.g. the message of a header action), about (plain text) / about_html (markup): the collapsed explanation,
//   id, class
function gp_page_header($title, array $opt = array()) {
	// Inside the panel's layout the trail goes to the header's breadcrumb (layout.php); a page drawn alone keeps it above its title. The
	// header has no room for it on a phone (below 576 px), so there the same trail is drawn above the title instead (gp-crumbs-phone,
	// hidden from 576 px; the header's copy is hidden below it): one trail at a time, on every width.
	$in_header = !empty($opt['crumbs']) && !empty($GLOBALS['gp_crumbs_in_header']) && count($opt['crumbs']) >= 2;
	if ($in_header) { $GLOBALS['gp_page_crumbs'] = $opt['crumbs']; }
	$h = '<header class="gp-phead mb-4' . (!empty($opt['class']) ? ' ' . gp_e($opt['class']) : '') . '"' . (!empty($opt['id']) ? ' id="' . gp_e($opt['id']) . '"' : '') . ' data-page-header>'
		. (!empty($opt['crumbs']) ? gp_breadcrumbs($opt['crumbs'], $in_header ? 'gp-crumbs-phone' : '') : '')
		. '<div class="gp-phead-row d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">'
		. '<div class="gp-phead-text"><h1 class="gp-page-title h3 mb-0">' . gp_e($title) . '</h1>';
	// A long subtitle (over 120 characters, ui-audit "content above the fold", 2026.12.17): its first sentence stays under the title as
	// the one-line subtitle, the rest opens first in "About this page" (collapsed). The text itself is not changed.
	if (!empty($opt['sub']) && empty($opt['no_split'])) {
		$s = (string)$opt['sub'];
		$len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
		$cut = $len > 120 ? strpos($s, '. ', 30) : false;
		if ($cut !== false && $cut < strlen($s) - 3) {
			$opt['sub'] = substr($s, 0, $cut + 1) . (!empty($opt['sub_html']) ? ' ' : '');
			$opt['about_html'] = '<p>' . gp_e(substr($s, $cut + 2)) . '</p>' . (!empty($opt['about']) ? '<p>' . gp_e($opt['about']) . '</p>' : '') . ($opt['about_html'] ?? '');
			unset($opt['about']);
		}
	}
	if (!empty($opt['sub']) || !empty($opt['sub_html'])) {
		$h .= '<p class="gp-page-sub text-muted mb-0">' . (!empty($opt['sub']) ? gp_e($opt['sub']) : '') . (!empty($opt['sub_html']) ? $opt['sub_html'] : '') . '</p>';
	}
	if (!empty($opt['meta_html'])) { $h .= '<p class="gp-page-meta small text-muted mb-0">' . $opt['meta_html'] . '</p>'; }
	if (!empty($opt['about']) || !empty($opt['about_html'])) {
		$h .= '<details class="gp-about" data-about><summary class="gp-about-btn"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>' . gp_e(gp_t('about_page')) . '</summary>'
			. '<div class="gp-about-body">' . (!empty($opt['about']) ? '<p>' . gp_e($opt['about']) . '</p>' : '') . (!empty($opt['about_html']) ? $opt['about_html'] : '') . '</div></details>';
	}
	$h .= '</div>' . (!empty($opt['actions_html']) ? '<div class="gp-phead-act d-flex flex-wrap gap-2 flex-shrink-0">' . $opt['actions_html'] . '</div>' : '') . '</div>'
		. (!empty($opt['after_html']) ? $opt['after_html'] : '') . '</header>';
	return $h . '<!--gp-after-header-->';
}

// ---------------------------------------------------------------------------------------------------------------- tables (P4, 2026.11.54)
// Text cut to $max characters (multibyte safe), with "…" when it was longer. Plain text: escape it where it is printed.
function gp_cut($text, $max) {
	$text = (string)$text;
	$max = max(1, (int)$max);
	$len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
	if ($len <= $max) { return $text; }
	return (function_exists('mb_substr') ? mb_substr($text, 0, $max - 1, 'UTF-8') : substr($text, 0, $max - 1)) . '…';
}

// A long value in a table cell (ui-audit TB-8, TB-9): cut to $max characters, the full value on hover (title) and on a tap or a key press
// (the script swaps the text; aria-label always carries the full value). Short values come back as plain escaped text.
function gp_trunc($text, $max = 40) {
	$text = (string)$text;
	$cut = gp_cut($text, $max);
	if ($cut === $text) { return gp_e($text); }
	return '<button type="button" class="gp-trunc" data-gp-trunc="' . gp_e($text) . '" title="' . gp_e($text) . '" aria-label="' . gp_e($text) . '" aria-expanded="false">'
		. gp_e($cut) . '</button>';
}

// A path or a query as people read it (2026.11.57): every %XX run that spells valid UTF-8 is decoded (Persian, accents, "/"), one character
// at a time; a byte that is not part of valid UTF-8 and every character that is a control or a bidirectional / invisible format mark (it
// could hide or reorder text) keeps its %XX form. "+" stays "+". The raw value is what the log holds: Details, copy and export use it.
// The result is text: escape it as any other value. Mirrored in the Live script (urlShow) and checked against it in the browser test.
function gp_url_show($s) {
	$s = (string)$s;
	if (strpos($s, '%') === false) { return $s; }
	return (string)preg_replace_callback('/(?:%[0-9A-Fa-f]{2})+/', function ($m) {
		$raw = $m[0];
		$n = intdiv(strlen($raw), 3);
		$b = array();
		for ($i = 0; $i < $n; $i++) { $b[] = hexdec(substr($raw, $i * 3 + 1, 2)); }
		$out = '';
		for ($i = 0; $i < $n;) {
			$c = $b[$i];
			$len = $c < 0x80 ? 1 : (($c & 0xE0) === 0xC0 ? 2 : (($c & 0xF0) === 0xE0 ? 3 : (($c & 0xF8) === 0xF0 ? 4 : 0)));
			$cp = -1;
			if ($len === 1) { $cp = $c; }
			elseif ($len > 1 && $i + $len <= $n) {
				$cp = $c & (0xFF >> ($len + 1));
				for ($k = 1; $k < $len; $k++) {
					if (($b[$i + $k] & 0xC0) !== 0x80) { $cp = -1; break; }
					$cp = ($cp << 6) | ($b[$i + $k] & 0x3F);
				}
				$min = array(2 => 0x80, 3 => 0x800, 4 => 0x10000);
				if ($cp >= 0 && ($cp < $min[$len] || $cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF))) { $cp = -1; }
			}
			if ($cp < 0) { $out .= substr($raw, $i * 3, 3); $i++; continue; }
			if (!gp_url_show_ok($cp)) { $out .= substr($raw, $i * 3, $len * 3); $i += $len; continue; }
			for ($k = 0; $k < $len; $k++) { $out .= chr($b[$i + $k]); }   // the bytes are valid UTF-8 for $cp (no mbstring needed)
			$i += $len;
		}
		return $out;
	}, $s);
}
// A character gp_url_show() may decode: not a control (C0, DEL, C1) and not a bidirectional or invisible format mark. ZWNJ / ZWJ (U+200C,
// U+200D) are allowed: Persian words use them.
function gp_url_show_ok($cp) {
	if ($cp < 0x20 || ($cp >= 0x7F && $cp <= 0x9F)) { return false; }
	foreach (array(array(0x061C, 0x061C), array(0x180E, 0x180E), array(0x200B, 0x200B), array(0x200E, 0x200F), array(0x2028, 0x202E), array(0x2060, 0x206F), array(0xFEFF, 0xFEFF), array(0xFFF9, 0xFFFB)) as $r) {
		if ($cp >= $r[0] && $cp <= $r[1]) { return false; }
	}
	return true;
}

// The "Route / query" column (2026.11.57): for / and /index.php the value of route (or _route_), with the rest of the query after it,
// muted; for any other path the query string, without a _route_ that equals the path (2026.12.01). Returns array(main, rest, full): decoded text (gp_url_show), not escaped; full is the whole
// decoded query (the hover text). An empty query gives three empty strings.
function gp_route_query($path, $query) {
	$q = (string)$query;
	if ($q === '') { return array('', '', ''); }
	$full = gp_url_show($q);
	$p = (string)$path;
	if ($p === '/' || $p === '/index.php') {
		$parts = explode('&', $q);
		foreach ($parts as $i => $kv) {
			$eq = strpos($kv, '=');
			$name = gp_url_show($eq === false ? $kv : substr($kv, 0, $eq));
			if (($name === 'route' || $name === '_route_') && $eq !== false && substr($kv, $eq + 1) !== '') {
				unset($parts[$i]);
				return array(gp_url_show(substr($kv, $eq + 1)), gp_url_show(implode('&', array_filter($parts, 'strlen'))), $full);
			}
		}
	}
	// 2026.12.01: a friendly shop URL is rewritten to index.php?_route_=<the path>, so the query only repeats the path: that parameter is left
	// out (the rest of the query stays; nothing left is a dash). The raw query is still in Details and in the export.
	$parts = explode('&', $q);
	$same = false;
	foreach ($parts as $i => $kv) {
		$eq = strpos($kv, '=');
		if ($eq !== false && gp_url_show(substr($kv, 0, $eq)) === '_route_' && trim(gp_url_show(substr($kv, $eq + 1)), '/') === trim(gp_url_show($p), '/')) {
			unset($parts[$i]);
			$same = true;
		}
	}
	if ($same) {
		$left = implode('&', array_filter($parts, 'strlen'));
		return $left === '' ? array('', '', '') : array(gp_url_show($left), '', gp_url_show($left));
	}
	return array($full, '', $full);
}

// The cell of that column: one line, cut with an ellipsis by CSS; the full value is the title and the accessible name, and a tap or a key
// press (the button) shows it whole (the layout script toggles aria-expanded). An empty query is a dash.
function gp_route_query_html($path, $query) {
	list($main, $rest, $full) = gp_route_query($path, $query);
	if ($full === '') { return '<span class="gp-log-none" aria-label="' . gp_e(gp_t('logs_rq_none')) . '">&mdash;</span>'; }
	return '<button type="button" class="gp-rq" data-gp-wrap title="' . gp_e($full) . '" aria-label="' . gp_e($full) . '" aria-expanded="false">'
		. '<span class="gp-rq-main">' . gp_e($main) . '</span>' . ($rest !== '' ? ' <span class="gp-rq-rest">' . gp_e($rest) . '</span>' : '') . '</button>';
}

// The time zone a column is shown in (ui-audit TB-11): every table names it in the header. $utc: the column is in UTC; otherwise it is
// the server's own zone (PHP's date(), as the Request log, Live traffic and Change history show it).
function gp_tz_label($utc = false) {
	if ($utc) { return 'UTC'; }
	$t = date('T');
	return preg_match('/^[A-Za-z]{2,6}$/', $t) ? $t : 'UTC' . date('P');
}
function gp_th_time($label_key, $utc = false) {
	return gp_e(gp_t($label_key)) . ' <span class="gp-th-tz">(' . gp_e(gp_tz_label($utc)) . ')</span>';
}

// Sorting (ui-roadmap D7, 2026.11.54): an optional ?sort=<key> (ascending) or ?sort=-<key> (descending) on Rules, IP lists, Users and
// Your labels, done in memory on the rows the page already has. $keys: the allowed keys; anything else means "no sort" (the page's own
// order). Returns array(key or '', descending).
function gp_sort_get(array $keys) {
	$s = $_GET['sort'] ?? '';
	if (!is_string($s) || strlen($s) > 32) { return array('', false); }
	$desc = strncmp($s, '-', 1) === 0;
	$k = $desc ? substr($s, 1) : $s;
	return in_array($k, $keys, true) ? array($k, $desc) : array('', false);
}

// $rows sorted by $getters[key]($row): numbers as numbers, text without case and in natural order ("list2" before "list10"); equal rows
// keep their order (stable). A row whose value is null always goes last, in both directions.
function gp_sort_rows(array $rows, array $getters, array $sort) {
	if ($sort[0] === '' || !isset($getters[$sort[0]])) { return $rows; }
	$g = $getters[$sort[0]];
	$dec = array();
	foreach (array_values($rows) as $i => $r) { $dec[] = array($g($r), $i, $r); }
	$desc = (bool)$sort[1];
	usort($dec, function ($a, $b) use ($desc) {
		if ($a[0] === null || $b[0] === null) { return ($a[0] === null) <=> ($b[0] === null) ?: $a[1] <=> $b[1]; }
		$c = (is_int($a[0]) || is_float($a[0])) && (is_int($b[0]) || is_float($b[0])) ? $a[0] <=> $b[0] : strnatcasecmp((string)$a[0], (string)$b[0]);
		if ($desc) { $c = -$c; }
		return $c !== 0 ? $c : $a[1] <=> $b[1];
	});
	return array_map(function ($d) { return $d[2]; }, $dec);
}

// The address of this page with another sort (the other parameters of the request kept as they are, the sort replaced; '' removes it).
function gp_sort_href($route, $value, $anchor = '', $keep = null) {
	$q = array('r' => $route);
	foreach ($_GET as $k => $v) {
		if ($k === 'r' || $k === 'sort' || !is_string($k) || !preg_match('/^[a-z0-9_]{1,32}$/', $k)) { continue; }
		// $keep: the page's filter keys (each with its <key>_op); anything else, such as an open editor (new_feed=, edit=), is left out.
		if (is_array($keep) && !in_array(preg_replace('/_op$/', '', $k), $keep, true)) { continue; }
		if (is_string($v) && strlen($v) <= 2000) { $q[$k] = $v; }
	}
	if ($value !== '') { $q['sort'] = $value; }
	return 'index.php?' . http_build_query($q) . $anchor;
}

// A sortable column header: a link that sorts by $key (ascending first, then descending), aria-sort on the current one. $first_desc:
// the first press sorts descending (numbers and dates, where the largest or newest is what one looks for).
// $opt['keep']: the page's filter keys, the only ones the link carries (IP lists: its Lists filter, not an open feed or list editor).
function gp_sort_th($label_html, $key, $route, array $sort, array $opt = array()) {
	$cur = $sort[0] === $key;
	$first = !empty($opt['first_desc']) ? '-' . $key : $key;
	$next = $cur ? ($sort[1] ? $key : '-' . $key) : $first;
	// The Metis sortable header: an arrow for the current order, a faint double arrow on the other columns.
	$ind = '<i class="bi ' . ($cur ? ($sort[1] ? 'bi-arrow-down' : 'bi-arrow-up') : 'bi-arrow-down-up') . '"></i>';
	$word = $cur ? gp_t($sort[1] ? 'sort_desc' : 'sort_asc') : gp_t('sort_by');
	return '<th scope="col" class="sortable' . (!empty($opt['class']) ? ' ' . gp_e($opt['class']) : '') . '"' . ($cur ? ' aria-sort="' . ($sort[1] ? 'descending' : 'ascending') . '"' : '') . '>'
		. '<a class="gp-sort" href="' . gp_e(gp_sort_href($route, $next, $opt['anchor'] ?? '', $opt['keep'] ?? null)) . '" data-sort="' . gp_e($key) . '">' . $label_html
		. '<span class="gp-sort-ind" aria-hidden="true">' . $ind . '</span><span class="sr-only"> (' . gp_e($word) . ')</span></a>'
		. (!empty($opt['after_html']) ? $opt['after_html'] : '') . '</th>';
}

// A hidden field that keeps the sort in a filter form (the filter does not reset the order).
function gp_sort_hidden(array $sort) {
	return $sort[0] === '' ? array() : array('sort' => ($sort[1] ? '-' : '') . $sort[0]);
}
