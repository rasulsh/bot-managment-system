<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Settings (2026.12.24): every operational setting, grouped, over the overlay whitelist, in the approved look: the sections at the side
// with "Find a setting", one card per section, one row per setting (name and help on the left, the control on the right).
//
// Each row shows its key, its range, where the value comes from, what differs from the built-in default, and, once changed, what the
// change does, before it is saved. Out-of-range values are rejected by name, never clamped silently. After a rejected save the form
// shows what the operator typed, not the old value, so nothing has to be typed again.
$rules = gp_overlay_whitelist();
$errors = is_array($errors ?? null) ? $errors : array();
$defaults = gp_default_config();
$find = (isset($_GET['find']) && is_string($_GET['find'])) ? trim(substr($_GET['find'], 0, 100)) : '';
$only_changed = ($_GET['changed'] ?? '') === '1';

$groups = array(
	'enforce'  => array('set_group_enforce', '', array('enforce.block', 'enforce.challenge', 'challenge.pct', 'challenge.ignored_max', 'challenge.ignored_window', 'captcha.score', 'captcha.score_mode', 'enforce.ratelimit', 'challenge.gate_post', 'challenge.app_status')),
	'signals'  => array('set_group_signals', '', array('signals.reputation', 'signals.ml', 'signals.clf', 'hard_block_score', 'ml_weight', 'clf_weight')),
	'limits'   => array('set_group_limits', '', array('limits.window', 'limits.device', 'limits.ip_ua', 'limits.ip', 'limits.bot',
		'limits.mint', 'limits.v6_mint_prefix', 'limits.device_hour', 'limits.device_day', 'limits.preview', 'limits.bot_unverified')),
	'tokens'   => array('set_group_tokens', '', array('challenge.pow_bits', 'token_ttl', 'nonce_ttl', 'challenge.bind_ip', 'challenge.observe_tokens')),
	'strings'  => array('set_group_strings', 'set_group_strings_sub', array('strings.lang', 'strings.dir', 'strings.title', 'strings.sub',
		'strings.noscript', 'strings.failed', 'strings.nocookie', 'strings.retry', 'strings.cap_title', 'strings.cap_sub', 'strings.cap_label', 'strings.cap_submit',
		'strings.cap_new', 'strings.cap_wrong', 'strings.cap_failed', 'strings.cap_expired',
		'strings.sc_dir', 'strings.sc_title', 'strings.sc_sub', 'strings.sc_sub_text', 'strings.sc_label', 'strings.sc_order', 'strings.sc_board', 'strings.sc_submit',
		'strings.sc_undo', 'strings.sc_new', 'strings.sc_keys', 'strings.sc_wait', 'strings.sc_wrong', 'strings.sc_failed', 'strings.sc_expired', 'strings.sc_nocookie', 'strings.sc_help',
		'strings.ex_sub', 'strings.ex_loading', 'strings.ex_other', 'strings.ex_switch', 'strings.ex_later_title', 'strings.ex_later', 'strings.ex_retry',
		'strings.al_title', 'strings.al_text', 'strings.al_contact', 'strings.al_home', 'strings.al_wait_title', 'strings.al_wait', 'strings.al_again')),
	'monitor'  => array('set_group_monitor', 'set_group_monitor_sub', array('monitor.hide_panel', 'monitor.hide_server', 'monitor.server_ips', 'monitor.hide_allow', 'monitor.allow_lists', 'monitor.hide_exempt', 'monitor.hide_crawlers', 'monitor.logs_default', 'panel.product_section', 'panel.category_section', 'panel.query_rows')),
	'staff'    => array('set_group_staff', 'set_group_staff_sub', array('staff.ttl')),
	'holdout'  => array('set_group_holdout', '', array('holdout_pct', 'capture_outcomes')),
	'paths'    => array('set_group_paths', '', array('exempt_paths', 'exempt_params', 'exempt_params_paths', 'honeypot_path', 'honeypot_ip_ttl')),
	'network'  => array('set_group_network', '', array('cdn_ranges', 'cdn_ranges_feed')),
	'bots'     => array('set_group_bots', '', array('known_bots', 'preview_bots', 'bot_suffixes')),
	'logs'     => array('set_group_logs', 'set_group_logs_sub', array('log_skip_paths', 'log_skip_params', 'log_skip_ips', 'log_redact_params', 'log_skip_panel', 'log_sample.exempt', 'log_write_timeout_ms', 'log_retention_days', 'log_max_mb', 'log_min_free_mb', 'log_floor_delete', 'log_floor_keep_days')),
	'geo'      => array('set_group_geo', 'set_group_geo_sub', array('geo.log', 'geo.upload_max_mb')),
	'captcha'  => array('set_group_captcha', 'set_group_captcha_sub', array('captcha.mode', 'captcha.type', 'captcha.pass_ttl', 'captcha.pass_pages', 'captcha.reject_mode',
		'captcha.reject_score', 'captcha.pow_bits', 'captcha.group_solves', 'captcha.level', 'captcha.length', 'captcha.charset', 'captcha.warp', 'captcha.noise', 'captcha.overlap',
		'captcha.time_limit', 'captcha.max_attempts', 'captcha.ip_budget', 'captcha.ip_window', 'captcha.require_pow', 'captcha.escalate_score', 'captcha.device_budget',
		'captcha.w_webdriver', 'captcha.w_ua_headless', 'captcha.w_ua_mismatch', 'captcha.w_no_languages', 'captcha.w_no_chrome', 'captcha.w_no_plugins', 'captcha.w_webgl_soft',
		'captcha.w_screen_zero', 'captcha.w_notification', 'captcha.w_too_fast', 'captcha.w_no_input', 'captcha.w_ua_spoof',
		'captcha.w_untrusted', 'captcha.w_no_pointer', 'captcha.w_fast_taps', 'captcha.w_too_quick', 'captcha.w_no_signals',
		// Which types are in use is on their own page (gp_ct_page_keys, views/captcha.php).
		'captcha.fallback_ttl', 'captcha.fallback_pages', 'captcha.fallback_max', 'captcha.ext_pause', 'captcha.ext_calls')),
	'allowance' => array('set_group_allowance', 'set_group_allowance_sub', array('allowance.mode', 'allowance.free_products', 'allowance.free_listings', 'allowance.buy1', 'allowance.buy2', 'allowance.buy3', 'allowance.watcher_products', 'allowance.watcher_listings', 'allowance.pool', 'allowance.listing_sections')),
	'analyzer' => array('set_group_analyzer', 'set_group_analyzer_sub', array('analyzer.window_days', 'analyzer.session_gap_s',
		'analyzer.rep_ttl', 'analyzer.ml_ttl', 'analyzer.botv_ttl', 'analyzer.botbad_ttl', 'analyzer.dns_canary',
		'analyzer.ml_min_train', 'analyzer.contamination', 'analyzer.clf_min_positive', 'analyzer.clf_min_requests', 'analyzer.clf_target_precision',
		'analyzer.clf_min_human_ids', 'analyzer.clf_min_bot_ids', 'analyzer.clf_max_identity_share',
		'analyzer.clf_tf_min_bot_ids', 'analyzer.clf_tf_min_human_ids', 'analyzer.clf_tf_min_recall', 'analyzer.clf_test_min_recall',
		'analyzer.clf_replay_max_human_ids', 'analyzer.clf_replay_min_added', 'analyzer.purchase_routes', 'analyzer.main_country',
		'analyzer.report_days', 'analyzer.report_top_n', 'analyzer.challenge_success_target', 'analyzer.snapshot_days',
		'analyzer.job_ttl', 'analyzer.worker_max_jobs', 'analyzer.path_listing', 'analyzer.path_detail',
		'analyzer.interval_verify', 'analyzer.interval_worker', 'analyzer.interval_snapshot', 'analyzer.interval_nightly', 'analyzer.interval_logrotate', 'analyzer.interval_train', 'analyzer.interval_train_clf', 'analyzer.interval_geo', 'analyzer.interval_feeds', 'analyzer.interval_report')),
);
// The order the sections are shown in, under four headings (the same as before, ui-audit NAV-3).
$sides = array(
	'set_sub_protection' => array('enforce', 'limits', 'paths', 'network', 'bots', 'staff'),
	'set_sub_checks'     => array('tokens', 'strings', 'captcha', 'allowance'),
	'set_sub_scoring'    => array('signals', 'holdout', 'analyzer'),
	'set_sub_monitoring' => array('monitor', 'logs', 'geo'),
);

// The text of a field, and the text the page was opened with (orig[key], posted back so only changed fields are saved; see
// gp_settings_read_post). After a save that wrote nothing, every field shows what was typed and keeps the page's original text;
// after a partial save (some fields refused because they changed elsewhere), only the refused fields show what was typed and
// take the value now in force as their original, so Save again uses the typed value on purpose.
$posted = is_array($posted ?? null) ? $posted : null;
$conflicts = is_array($conflicts ?? null) ? $conflicts : array();
$now_text = function ($key) use ($cfg) { return gp_settings_field_text($key, gp_effective_value($cfg, $key)); };
$text_of = function ($key) use ($posted, $conflicts, $rules, $now_text) {
	if ($posted !== null && (!empty($posted['all']) || isset($conflicts[$key]))) {
		if ($rules[$key][0] === 'bool') {
			if (isset($posted['present'][$key])) { return !empty($posted['f'][$key]) ? '1' : '0'; }
		} elseif (isset($posted['f'][$key]) && is_string($posted['f'][$key])) {
			return str_replace("\r\n", "\n", $posted['f'][$key]);
		}
	}
	return $now_text($key);
};
$orig_of = function ($key) use ($posted, $conflicts, $now_text) {
	if ($posted !== null && !empty($posted['all']) && !isset($conflicts[$key]) && isset($posted['orig'][$key]) && is_string($posted['orig'][$key])) {
		return $posted['orig'][$key];
	}
	return $now_text($key);
};

// The secret still the placeholder: the guard forces the three enforce switches off and the CAPTCHA mode to classic whatever is
// saved (gv_cfg_load), so they are disabled here with a note saying why (ui-audit F-2). A disabled box is not posted; its hidden present[] field is, and as its value
// did not change, the save leaves it alone (gp_settings_read_post).
$secret_unset = !is_string($cfg['secret'] ?? null) || ($cfg['secret'] ?? '') === '' || ($cfg['secret'] ?? '') === 'CHANGE_ME';
$forced_off = $secret_unset ? array('enforce.block' => 1, 'enforce.challenge' => 1, 'enforce.ratelimit' => 1, 'captcha.mode' => 1) : array();

$lbl = function ($key) {
	$k = 'lbl_' . str_replace('.', '_', $key);
	$t = gp_t($k);
	return $t === $k ? $key : $t;
};

// What differs from the built-in default: the value in force, in the words of its field.
$def_text = array();
$changed = array();
foreach ($rules as $key => $spec) {
	$def_text[$key] = gp_settings_field_text($key, gp_effective_value($defaults, $key));
	if ($now_text($key) !== $def_text[$key]) { $changed[$key] = true; }
}
$short = function ($key, $text) use ($rules) {
	if ($rules[$key][0] === 'bool') { return gp_t($text === '1' ? 'on' : 'off'); }
	if ($text === '') { return gp_t('set_default_empty'); }
	if (in_array($rules[$key][0], gp_overlay_list_types(), true)) {
		$n = substr_count($text, "\n") + 1;
		return $n > 2 ? sprintf(gp_t('set_entries'), gp_num($n)) : str_replace("\n", ', ', $text);
	}
	return gp_cut($text, 60);
};
// What Reset asks (2026.12.25, SET-21): the value that goes, the one that comes back, and for a switch of protection what changes for visitors.
$file_cfg = $overlay ? gp_file_config() : array();
$reset_ask = function ($key) use ($cfg, $file_cfg, $now_text, $short, $lbl, $rules) {
	if (!isset($rules[$key])) { return array(sprintf(gp_t('set_reset_ask'), $lbl($key)), false); }
	$now = $now_text($key);
	$then = gp_settings_field_text($key, gp_effective_value($file_cfg, $key));
	if ($now === $then) { return array(sprintf(gp_t('set_reset_ask_same'), $lbl($key), $short($key, $then)), false); }
	$msg = sprintf(gp_t('set_reset_ask_change'), $lbl($key), $short($key, $then), $short($key, $now));
	if ($key === 'known_bots' || $key === 'bot_suffixes') {
		$open = gp_bots_opened(gv_overlay_apply($cfg, array($key => gp_effective_value($file_cfg, $key))), $cfg);
		if ($open) { return array($msg . ' ' . sprintf(gp_t('bots_open'), gp_bots_words($open)), true); }
	}
	$u = str_replace('.', '_', $key);
	$switch = strncmp($key, 'enforce.', 8) === 0 || $key === 'captcha.score_mode';
	if (!$switch) { return array($msg, false); }
	$on = $then === '1' || $then === 'enforce';
	return array($msg . ' ' . gp_t('set_reset_' . $u . ($on ? '_on' : '_off')), !$on);
};
// The words a search matches: name, key, help, tooltip and the value in force.
$hay = function ($key) use ($lbl, $now_text) {
	$u = str_replace('.', '_', $key);
	$t = gp_t('tip_set_' . $u);
	$h = $lbl($key) . ' ' . $key . ' ' . gp_t('help_' . $u) . ' ' . ($t === 'tip_set_' . $u ? '' : $t) . ' ' . $now_text($key);
	return function_exists('mb_strtolower') ? mb_strtolower($h, 'UTF-8') : strtolower($h);
};
// Which rows matter for the CAPTCHA mode (captcha.mode): 'classic', 'strong' or '' (both). The others are hidden until the mode is
// changed; a search shows every match.
// 'ext': only for an outside service (2026.12.39). While several types are in use every row matters.
$ct_multi = gp_ct_state()['multi'];
$ct_ext = (bool)array_filter(gp_ct_ext(), function ($t) use ($cfg) { return (gv_ct_keys_read()[$t]['secret'] ?? '') !== '' || !empty($cfg['captcha']['on_' . $t]); });
$cap_need = function ($key) use ($ct_multi) {
	if (strncmp($key, 'strings.ex_', 11) === 0 || strncmp($key, 'captcha.fallback_', 17) === 0 || strncmp($key, 'captcha.ext_', 12) === 0) { return 'ext'; }
	if ($ct_multi) { return ''; }
	if ($key === 'strings.sc_help') { return ''; }                 // on every CAPTCHA page since 2026.12.46
	if (strncmp($key, 'strings.sc_', 11) === 0) { return 'strong'; }
	if (strncmp($key, 'strings.cap_', 12) === 0) { return 'classic'; }
	// The text puzzle of strong mode has fixed settings: everything that shapes the picture is classic only.
	if (in_array($key, array('captcha.level', 'captcha.length', 'captcha.charset', 'captcha.warp', 'captcha.noise', 'captcha.overlap', 'captcha.max_attempts', 'captcha.require_pow'), true)) { return 'classic'; }
	if (in_array($key, array('captcha.type', 'captcha.pass_ttl', 'captcha.pass_pages', 'captcha.reject_mode', 'captcha.reject_score', 'captcha.pow_bits',
		'captcha.group_solves', 'captcha.w_untrusted', 'captcha.w_no_pointer', 'captcha.w_fast_taps', 'captcha.w_too_quick', 'captcha.w_no_signals'), true)) { return 'strong'; }
	return '';
};
$mode_strong = $text_of('captcha.mode') === 'strong';
$cap_off = function ($need) use ($mode_strong, $ct_ext) {
	if ($need === 'ext') { return !$ct_ext; }
	if ($need === 'strong') { return !$mode_strong; }
	return $need === 'classic' && $mode_strong;
};
$shown = function ($key) use ($find, $only_changed, $changed, $hay, $cap_need, $cap_off) {
	if ($find === '' && !$only_changed && $cap_off($cap_need($key))) { return false; }
	if ($only_changed && !isset($changed[$key])) { return false; }
	return $find === '' || strpos($hay($key), function_exists('mb_strtolower') ? mb_strtolower($find, 'UTF-8') : strtolower($find)) !== false;
};

// Render one row. The control follows the whitelist type.
$field = function ($key) use ($rules, $overlay, $errors, $text_of, $orig_of, $lbl, $forced_off, $changed, $def_text, $short, $hay, $shown, $reset_ask, $cap_need, $cfg) {
	$spec = $rules[$key];
	$type = $spec[0];
	$text = $text_of($key);
	$id = 'f-' . str_replace('.', '-', $key);
	$name = 'f[' . $key . ']';
	$u = str_replace('.', '_', $key);
	$err = isset($errors[$key]) ? gp_overlay_msg($errors[$key], $key) : '';
	$wide = in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names', 'params', 'suffixes'), true);
	// One line of help on the row (DIRECTION.md); the whole text, the key, the range and the default behind "More".
	$help = gp_t('help_' . $u);
	$first = $help; $rest = '';
	if (strlen($help) > 110 && preg_match('/^(.{30,}?[.!?])\s+(?=[A-Z0-9"\'(])/s', $help, $m)) { $first = $m[1]; $rest = substr($help, strlen($m[0])); }
	$is_list = in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names'), true);
	?>
	<div class="gp-set<?= $wide ? ' gp-set-wide' : '' ?><?= $err !== '' ? ' gp-set-invalid' : '' ?><?= isset($changed[$key]) ? ' g-set-changed' : '' ?>" data-set-row<?= $cap_need($key) !== '' ? ' data-cap="' . $cap_need($key) . '"' : '' ?> data-q="<?= gp_e($hay($key)) ?>"<?= isset($changed[$key]) ? ' data-changed' : '' ?><?= $type === 'bool' ? ' data-on="' . gp_e(gp_t('set_on_' . $u)) . '" data-off="' . gp_e(gp_t('set_off_' . $u)) . '"' : '' ?><?= $shown($key) ? '' : ' hidden' ?>>
		<input type="hidden" name="orig[<?= gp_e($key) ?>]" value="<?= gp_e($orig_of($key)) ?>">
		<div class="g-set-l">
			<div class="g-set-name">
			<label class="gp-set-label" for="<?= gp_e($id) ?>"><?= gp_e($lbl($key)) ?></label><?= gp_tip('set_' . $u, $key) ?>
			<?php if (array_key_exists($key, $overlay)): ?><span class="g-bd g-blu"><?= gp_e(gp_t('set_changed_badge')) ?></span><?php endif; ?>
			</div>
			<div class="gp-help g-set-hint"><?= gp_e($first) ?></div>
			<?php if ($key === 'analyzer.main_country'): list($mc, $mc_set) = gp_main_country_shown(gp_lx_state()); ?>
			<p class="gp-help" data-main-cc="<?= gp_e($mc) ?>"><?= gp_e(sprintf(gp_t('main_cc_in_use'), gp_main_country_words($mc, $mc_set))) ?></p>
			<?php endif; ?>
			<?php if ($key === 'exempt_paths' && ($raw = gp_paths_unencoded(gp_lines_to_list((string)$orig_of($key))))): ?><p class="g-note g-warn" data-never="unencoded"><?= gp_e(sprintf(gp_t('nv_path_encoded'), implode(', ', array_slice($raw, 0, 4)))) ?></p><?php endif; ?>
			<?php if (in_array($key, array('cdn_ranges', 'cdn_ranges_feed', 'exempt_params', 'exempt_paths'), true)) { echo gp_config_risk_notes($key, gp_effective_value($cfg, $key)); }
			if ($key === 'known_bots' && ($open = gp_bots_unverified($cfg))) { echo '<div data-bots-open="' . gp_e(implode(',', $open)) . '">' . gp_alert('warn', sprintf(gp_t('bots_open'), gp_bots_words($open))) . '</div>'; }
			echo gp_config_risk_info($cfg, $id); ?>
			<div class="gp-set-meta">
				<details class="g-set-more"><summary><?= gp_e(gp_t('set_more')) ?></summary><div class="g-set-full">
					<p><?= gp_e($help) ?></p>
					<p><code class="gp-prop-key"><?= gp_e($key) ?></code><?php if ($type === 'int' || $type === 'float'): ?> · <?= gp_e(gp_t('set_range')) ?>: <?= gp_e((string)$spec[1]) ?>–<?= gp_e((string)$spec[2]) ?><?php endif; ?></p>
					<?php if (isset($changed[$key])): ?><p data-set="default"><?= gp_e(sprintf(gp_t('set_default_is'), $short($key, $def_text[$key]))) ?></p><?php endif; ?>
				</div></details>
				<?php if ($is_list): ?>
				<span><?= gp_e(sprintf(gp_t('set_one_per_line'), $spec[1])) ?></span>
				<?php elseif ($type === 'params' || $type === 'suffixes'): ?>
				<span><?= gp_e(sprintf(gp_t('set_name_values'), $spec[1], $spec[2])) ?></span>
				<?php endif; ?>
				<?php // Where the value comes from (2026.11.50): the panel's settings file, with Reset next to it, or the config file. ?>
				<?php if (array_key_exists($key, $overlay)): list($rmsg, $rdanger) = $reset_ask($key);
					$rcls = 'gp-btn g-link' . ($rdanger ? ' g-danger-link' : ''); ?>
				<div class="gp-set-src" data-src="panel"><span class="sr-only"><?= gp_e(gp_t('set_overridden')) ?></span>
					<?= gp_sure('<button class="' . gp_e($rcls) . '" type="submit" form="set-reset-form" name="key" value="' . gp_e($key) . '" aria-label="' . gp_e(sprintf(gp_t('set_reset_field_label'), $lbl($key))) . '" data-reset="' . gp_e($key) . '" data-confirm="' . gp_e($rmsg) . '">' . gp_e(gp_t('set_reset_field')) . '</button>', $rmsg, gp_t('set_reset_field'), $rcls) ?></div>
				<?php else: ?>
				<span data-src="file"><?= isset($changed[$key]) ? gp_e(gp_t('set_from_file')) : '' ?></span>
				<?php endif; ?>
			</div>
			<p class="g-set-effect" data-effect hidden></p>
			<?php if ($err !== ''): ?><span class="gp-error" role="alert"><?= gp_e($err) ?></span><?php endif; ?>
		</div>
		<div class="g-set-c">
		<?php if ($type === 'bool'): ?>
			<input type="hidden" name="present[<?= gp_e($key) ?>]" value="1">
			<input class="g-switch" type="checkbox" role="switch" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" value="1" <?= $text === '1' ? 'checked' : '' ?><?= isset($forced_off[$key]) ? ' disabled aria-describedby="set-secret-unset"' : '' ?>>
		<?php elseif ($type === 'int' || $type === 'float'): ?>
			<input class="g-inp" type="number" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>"
				inputmode="<?= $type === 'int' ? 'numeric' : 'decimal' ?>"
				step="<?= $type === 'int' ? (int)($spec[3] ?? 1) : 'any' ?>"
				min="<?= gp_e((string)$spec[1]) ?>" max="<?= gp_e((string)$spec[2]) ?>"
				value="<?= gp_e($text) ?>">
		<?php elseif ($type === 'enum'): ?>
			<select class="g-inp" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>"<?= isset($forced_off[$key]) ? ' disabled aria-describedby="set-secret-unset-cap"' : '' ?>>
				<?php $opts = array();
				// An option may have words of its own (opt_<key>_<value> in lang.php); the value saved is always the option itself.
				foreach ($spec[1] as $opt) { $ok = 'opt_' . $u . '_' . $opt; $ot = gp_t($ok); $opts[(string)$opt] = $ot === $ok ? (string)$opt : $ot; }
				if ($key === 'analyzer.main_country') {          // countries by name, "Automatic" first
					$names = array();
					foreach ($spec[1] as $opt) { if ($opt !== '') { $names[$opt] = gp_cc_name($opt) . ' (' . $opt . ')'; } }
					asort($names, SORT_FLAG_CASE | SORT_STRING);
					$opts = array('' => gp_t('main_cc_auto_option')) + $names;
				}
				foreach ($opts as $opt => $words): ?>
				<option value="<?= gp_e((string)$opt) ?>" <?= $text === (string)$opt ? 'selected' : '' ?>><?= gp_e($words) ?></option>
				<?php endforeach; ?>
			</select>
		<?php elseif ($is_list): ?>
			<textarea class="g-inp gp-textarea" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" rows="4" spellcheck="false"><?= gp_e($text) ?></textarea>
		<?php elseif ($type === 'params' || $type === 'suffixes'): ?>
			<textarea class="g-inp gp-textarea" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" rows="4"
				spellcheck="false" placeholder="<?= $type === 'params' ? 'route: payment/, api/' : 'googlebot: .googlebot.com, .google.com' ?>"><?= gp_e($text) ?></textarea>
		<?php else: ?>
			<input class="g-inp" type="text" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>"
				<?= $type === 'text' || $type === 'section' ? 'maxlength="' . (int)$spec[1] . '"' : '' ?>
				value="<?= gp_e($text) ?>"
				<?= strncmp($key, 'strings.', 8) === 0 ? 'dir="auto"' : 'spellcheck="false"' ?>>
		<?php endif; ?>
		</div>
	</div>
	<?php
};

// Per section: how many rows differ from the default, how many are refused, and whether a search leaves it any row.
$tab_labels = array();
$tab_errors = array();
$tab_shown = array();
foreach ($groups as $gid => $g) {
	$n = 0;
	$tab_errors[$gid] = 0;
	$tab_shown[$gid] = 0;
	foreach ($g[2] as $k) {
		if (!isset($rules[$k])) { continue; }
		if (isset($errors[$k])) { $tab_errors[$gid]++; }
		if (isset($changed[$k])) { $n++; }
		if ($shown($k)) { $tab_shown[$gid]++; }
	}
	$tab_labels[$gid] = gp_t($g[0]);
}
$tab_changed = array();
foreach ($groups as $gid => $g) { $tab_changed[$gid] = count(array_intersect_key(array_flip($g[2]), $changed)); }
$searching = $find !== '' || $only_changed;
$can_file = gp_acl_allows($role ?? 'admin', 'config_file', 'GET');
ob_start(); ?>
<div class="g-setfind">
	<h1><?= gp_e(gp_t('set_title')) ?></h1>
	<div class="g-srch"><?= gp_icon('search') ?><input class="g-inp" type="search" name="find" form="set-find-form" maxlength="100" value="<?= gp_e($find) ?>" placeholder="<?= gp_e(gp_t('set_find')) ?>" aria-label="<?= gp_e(gp_t('set_find')) ?>" autocomplete="off" data-set-find></div>
	<a class="g-chip<?= $only_changed ? ' g-on' : '' ?>" href="index.php?r=settings<?= $only_changed ? '' : '&amp;changed=1' ?>" role="button" aria-pressed="<?= $only_changed ? 'true' : 'false' ?>" data-set-changed><?= gp_e(gp_t('set_changed_only')) ?> <span><?= gp_e(gp_num(count($changed))) ?></span></a>
	<?php if ($can_file): ?><a class="g-setfile" href="index.php?r=config_file"><?= gp_icon('file-text') ?><?= gp_e(gp_t('set_open_editor')) ?></a><?php endif; ?>
	<details class="g-set-more g-set-applies" data-set="applies"><summary><?= gp_e(gp_t('set_applies_q')) ?></summary><p><?= gp_e(gp_t('set_no_ui')) ?></p></details>
</div>
<?php $lead = ob_get_clean(); ?>

<form id="set-find-form" method="get" action="index.php"><input type="hidden" name="r" value="settings"></form>

<?= gp_overlay_ignored_html(gp_overlay_ignored(), $can_file) ?>

<?php if ($errors): ?>
<?php // One summary at the top that names each refused field and links to it (the link opens its tab, NAV-2); the message under each
// field says why. It replaces the second banner "A value is invalid" (ui-audit F-16). ?>
<div class="g-note g-bad gp-flash gp-flash-error" role="alert" id="set-error-summary" data-set="error-summary" data-error-summary tabindex="-1">
	<?= gp_icon('triangle-alert') ?><div><?= gp_e(gp_t(is_array($posted ?? null) && empty($posted['all']) ? 'set_errors_some' : 'set_errors_below')) ?>
	<ul class="gp-err-list">
	<?php foreach (array_keys($errors) as $ek): if (!isset($rules[$ek])) { continue; } ?>
		<li><a href="#f-<?= gp_e(str_replace('.', '-', $ek)) ?>"><?= gp_e($lbl($ek)) ?></a> <span class="gp-tech"><?= gp_e($ek) ?></span></li>
	<?php endforeach; ?>
	</ul></div>
</div>
<?php endif; ?>

<form method="post" action="index.php?r=settings" class="gp-form g-settings" novalidate data-gp-form data-set-words="<?= gp_e(gp_json(array('on' => gp_t('on'), 'off' => gp_t('off'), 'risk' => gp_t('set_effect_risk'),
	'empty' => gp_t('set_empty_value'), 'change' => gp_t('set_effect_change'), 'one' => gp_t('set_dirty_one'), 'many' => gp_t('set_dirty_many'), 'more' => gp_t('set_dirty_more')))) ?>">
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="action" value="save">
	<?php if (($bots_sure ?? '') !== ''): ?><input type="hidden" name="bots_sure" value="<?= gp_e($bots_sure) ?>"><?php endif; ?>

	<?php
	// One tab per group; a rejected save opens the tab holding the first error and badges every tab that has any. Without the script all
	// the sections are on the page, one card each.
	gp_tabs_begin('set', $tab_labels, $tab_errors, $sides, $lead);
	foreach ($groups as $gid => $g):
		ob_start(); gp_tab_begin('set', $gid, $tab_labels[$gid]); $open_tag = ob_get_clean();
		echo $searching && !$tab_shown[$gid] ? str_replace('class="gp-tabpanel', 'class="g-nomatch gp-tabpanel', $open_tag) : $open_tag; ?>
		<div class="gp-set-section" data-changed-n="<?= (int)$tab_changed[$gid] ?>">
		<div class="g-set-intro">
		<?php if ($g[1] !== ''): ?><p class="gp-help"><?= gp_e(gp_t($g[1])) ?></p><?php endif; ?>
		<?php if ($gid === 'enforce' && $secret_unset): ?><div class="g-note g-warn" role="status" id="set-secret-unset" data-set="secret-unset"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('set_secret_unset')) ?></span></div><?php endif; ?>
		<?php if ($gid === 'logs'): $ls_now = gp_log_projection(); if (!empty($ls_now['avg_day'])): ?>
		<p class="g-note" id="set-log-projection"><?= gp_icon('database') ?><span><?= gp_e(gp_t('ls_projected')) ?>: <strong><?= gp_e(gp_bytes($ls_now['projected'])) ?></strong> · <?= gp_e(sprintf(gp_t('ls_projected_avg'), gp_bytes($ls_now['avg_day']), gp_num($ls_now['retention_days']))) ?><?= !empty($ls_now['estimated']) ? ' · ' . gp_e(sprintf(gp_t('ls_projected_est'), gp_num($ls_now['estimated']))) : '' ?></span></p>
		<?php endif; endif; ?>
		<?php if ($gid === 'staff'): $stf = gp_staff_status($cfg); ?>
		<div class="g-note<?= $stf['configured'] ? '' : ' g-warn' ?>" role="status" id="set-staff-state" data-set="staff-state">
			<?= gp_icon('user-check') ?><span><strong><?= gp_e(gp_t('staff_state')) ?>:</strong>
			<?= gp_e($stf['configured'] ? sprintf(gp_t('staff_on'), $stf['fingerprint']) : sprintf(gp_t('staff_off'), 'guard/staff.key.php')) ?>
			· <code class="gp-prop-key">staff.ttl</code> <?= gp_e(gp_num($stf['ttl'])) ?> s</span>
		</div>
		<div class="g-set-extra" id="set-staff-rotate">
			<div><?= gp_sure('<button class="g-btn g-s g-danger" type="submit" form="staff-rotate-form" data-set="staff-rotate">' . gp_e(gp_t('staff_rotate')) . '</button>', gp_t('staff_rotate_confirm'), gp_t('staff_rotate'), 'g-btn g-s g-danger') ?></div>
			<p class="gp-help"><?= gp_e(gp_t('staff_rotate_help')) ?></p>
		</div>
		<?= gp_msg('settings-staff') ?>
		<?php endif; ?>
		<?php if ($gid === 'captcha'): $gd_ok = $mode_strong ? gv_strong_available($cfg) : gv_captcha_available(); ?>
		<div class="g-note<?= $gd_ok ? '' : ' g-warn' ?>" role="status" id="cap-gd"><?= gp_icon($gd_ok ? 'info' : 'triangle-alert') ?><span><?= gp_e(gp_t($gd_ok ? 'cap_gd_ok' : 'cap_gd_missing')) ?></span></div>
		<p class="gp-help"><?= gp_e(gp_t('cap_tab_note')) ?></p>
		<?php if ($secret_unset): ?><div class="g-note g-warn" role="status" id="set-secret-unset-cap"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('cap_secret_unset')) ?></span></div><?php endif; ?>
		<div class="g-set-extra" id="cap-strong-box" data-cap="strong"<?= $mode_strong ? '' : ' hidden' ?>>
			<p class="gp-help"><?= gp_e(gp_t('cap_strong_note')) ?></p>
		</div>
		<p class="gp-help"><a class="g-btn g-s" href="index.php?r=captcha" data-set="captcha-types"><?= gp_e(gp_t('nav_captcha')) ?></a> <?= gp_e(sprintf(gp_t('ct_set_now'), implode(', ', array_map('gp_ct_label', array_keys(gp_ct_state()['on']))))) ?></p>
		<?php if (gp_acl_allows($role ?? 'admin', 'captcha_reach', 'GET')): ?><p class="gp-help"><a class="g-btn g-s" href="index.php?r=captcha_reach" data-set="captcha-reach"><?= gp_e(gp_t('nav_captcha_reach')) ?></a> <?= gp_e(gp_t('ct_r_sub')) ?></p><?php endif; ?>
		<?php if (gp_acl_allows($role ?? 'admin', 'captcha_try', 'GET')): ?><p class="gp-help"><a class="g-btn g-s" href="index.php?r=captcha_try" data-set="captcha-try"><?= gp_icon('puzzle') ?><?= gp_e(gp_t('try_open')) ?></a> <?= gp_e(gp_t('try_open_help')) ?></p><?php endif; ?>
		<?php if ($gd_ok && gv_captcha_available()): ?>
		<div class="g-set-extra" id="cap-preview-box" data-cap="classic"<?= $cap_off('classic') ? ' hidden' : '' ?>>
			<div><span class="gp-set-label"><?= gp_e(gp_t('cap_preview')) ?></span></div>
			<img id="cap-preview" class="g-cap" alt="" width="240" height="76" src="index.php?r=captcha_preview&amp;_=<?= gp_e((string)time()) ?>">
			<div><button type="button" class="g-btn g-s" id="cap-preview-btn"><?= gp_icon('refresh-cw') ?><?= gp_e(gp_t('cap_preview_btn')) ?></button></div>
			<p class="gp-help"><?= gp_e(gp_t('cap_preview_help')) ?></p>
		</div>
		<?php endif; ?>
		<?php endif; ?>
		</div>
		<div class="g-set-rows">
			<?php foreach ($g[2] as $k) { if (isset($rules[$k])) { $field($k); } } ?>
		</div>
		</div>
	<?php gp_tab_end(); endforeach; gp_tabs_end(); ?>

	<div role="status"><p class="g-note g-set-none" data-set-none<?= $searching && !array_sum($tab_shown) ? '' : ' hidden' ?>><?= gp_icon('search') ?><span><?= gp_e(gp_t('set_no_match')) ?></span></p></div>

	<?= gp_msg('settings-save') ?>
	<div class="gp-savebar g-savebar">
		<div class="g-dirty" data-dirty hidden aria-live="polite"><b data-dirty-n></b><ul data-dirty-list></ul></div>
		<p class="gp-help"><?= gp_e(gp_t('set_applies_guard')) ?></p>
		<button class="g-btn g-p" type="submit"><?= gp_icon('check') ?><?= gp_e(gp_t('save')) ?></button>
	</div>
</form>

<form id="staff-rotate-form" method="post" action="index.php?r=settings" hidden data-confirm="<?= gp_e(gp_t('staff_rotate_confirm')) ?>">
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="action" value="staff_rotate">
</form>

<form id="set-reset-form" method="post" action="index.php?r=settings" hidden>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="action" value="reset">
</form>

<?php if ($overlay): ?>
<section class="g-card g-sec" aria-labelledby="set-over-h">
	<div class="g-ch"><h2 id="set-over-h"><?= gp_e(gp_t('set_overridden')) ?></h2><span class="g-count"><?= gp_num(count($overlay)) ?></span></div>
	<?= gp_msg('settings-reset') ?>
	<div class="g-tw"><table class="g-t g-stackt">
		<tbody>
		<?php foreach ($overlay as $key => $value): ?>
		<tr>
			<td class="g-main-cell"><a class="g-rb" href="#f-<?= gp_e(str_replace('.', '-', $key)) ?>"><?= gp_e($lbl($key)) ?></a><span class="g-sub gp-mono"><?= gp_e($key) ?></span></td>
			<td class="g-el g-wide"><code class="gp-mono" title="<?= gp_e(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"><?= gp_e(gp_cut((string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 80)) ?></code></td>
			<td class="g-act">
				<?php list($rmsg, $rdanger) = $reset_ask($key); $rcls = 'g-btn g-s' . ($rdanger ? ' g-danger' : ''); ?>
				<form method="post" action="index.php?r=settings" data-confirm="<?= gp_e($rmsg) ?>">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="action" value="reset">
					<input type="hidden" name="key" value="<?= gp_e($key) ?>">
					<?= gp_sure('<button class="' . gp_e($rcls) . '" type="submit" aria-label="' . gp_e(sprintf(gp_t('set_reset_field_label'), $lbl($key))) . '">' . gp_e(gp_t('set_reset_field')) . '</button>', $rmsg, gp_t('set_reset'), $rcls) ?>
				</form>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
</section>
<?php else: ?>
<?= gp_msg('settings-reset') ?>
<?php endif; ?>

<details class="g-fold g-card g-sec" id="set-file-only">
	<summary><?= gp_e(gp_t('set_group_file_only')) ?></summary>
	<p class="gp-help"><?= gp_e(gp_t('set_file_only_sub')) ?></p>
	<?php
	$secret_state = function ($v, $placeholder) {
		if (!is_string($v) || $v === '' || $v === $placeholder) { return gp_t('set_placeholder'); }
		return gp_t('set_is_set');
	};
	$rinfo_fo = gp_redis_info();
	$file_only = array(
		array('secret', $secret_state($cfg['secret'] ?? '', 'CHANGE_ME')),
		array('holdout_salt', $secret_state($cfg['holdout_salt'] ?? '', 'CHANGE_ME_TOO')),
		array('challenge.trust_headers', !empty($cfg['challenge']['trust_headers']) ? gp_t('on') : gp_t('off')),
		array('challenge.test_key', (string)($cfg['challenge']['test_key'] ?? '') === '' ? gp_t('set_not_set') : gp_t('set_is_set')),
		array('redis', $rinfo_fo['endpoint'] . ' · db ' . $rinfo_fo['db'] . ' · auth ' . ($rinfo_fo['auth'] ? gp_t('on') : gp_t('off'))),
		array('redis.timeout / breaker_ttl', (string)($cfg['redis']['timeout'] ?? '') . ' s / ' . (string)($cfg['redis']['breaker_ttl'] ?? '') . ' s'),
		array('cookie_name', (string)($cfg['cookie_name'] ?? '')),
		array('log_dir', (string)($cfg['log_dir'] ?? '')),
		array('panel/panel.config.php', gp_t('set_is_set')),
	);
	?>
	<dl class="gp-props g-kv g-kv-w">
		<?php foreach ($file_only as $row): ?>
		<dt><code class="gp-prop-key"><?= gp_e($row[0]) ?></code></dt><dd class="gp-prop-text"><?= gp_e($row[1]) ?></dd>
		<?php endforeach; ?>
	</dl>
</details>
