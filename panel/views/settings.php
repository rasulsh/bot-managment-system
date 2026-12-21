<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Settings: every operational setting, grouped, over the overlay whitelist.
//
// Each field shows a label, the config key, what it does, and its allowed
// range. Out-of-range values are rejected by name, never clamped silently.
// After a rejected save the form shows what the operator typed, not the old
// value, so nothing has to be typed again.
$rules = gp_overlay_whitelist();
$errors = is_array($errors ?? null) ? $errors : array();

$groups = array(
	'enforce'  => array('set_group_enforce', '', array('enforce.block', 'enforce.challenge', 'challenge.pct', 'challenge.ignored_max', 'challenge.ignored_window', 'captcha.score', 'captcha.score_mode', 'enforce.ratelimit', 'challenge.gate_post')),
	'signals'  => array('set_group_signals', '', array('signals.reputation', 'signals.ml', 'signals.clf', 'hard_block_score', 'ml_weight', 'clf_weight')),
	'limits'   => array('set_group_limits', '', array('limits.window', 'limits.device', 'limits.ip_ua', 'limits.ip', 'limits.bot',
		'limits.mint', 'limits.device_hour', 'limits.device_day', 'limits.preview', 'limits.bot_unverified')),
	'tokens'   => array('set_group_tokens', '', array('challenge.pow_bits', 'token_ttl', 'nonce_ttl', 'challenge.bind_ip', 'challenge.observe_tokens')),
	'strings'  => array('set_group_strings', 'set_group_strings_sub', array('strings.lang', 'strings.dir', 'strings.title', 'strings.sub',
		'strings.noscript', 'strings.failed', 'strings.nocookie', 'strings.retry', 'strings.cap_title', 'strings.cap_sub', 'strings.cap_label', 'strings.cap_submit',
		'strings.cap_new', 'strings.cap_wrong', 'strings.cap_failed', 'strings.cap_expired')),
	'monitor'  => array('set_group_monitor', 'set_group_monitor_sub', array('monitor.hide_panel', 'monitor.hide_server', 'monitor.server_ips', 'monitor.hide_allow', 'monitor.allow_lists', 'monitor.hide_exempt', 'monitor.hide_crawlers', 'monitor.logs_default')),
	'staff'    => array('set_group_staff', 'set_group_staff_sub', array('staff.ttl')),
	'holdout'  => array('set_group_holdout', '', array('holdout_pct', 'capture_outcomes')),
	'paths'    => array('set_group_paths', '', array('exempt_paths', 'exempt_params', 'exempt_params_paths', 'honeypot_path', 'honeypot_ip_ttl')),
	'network'  => array('set_group_network', '', array('cdn_ranges', 'cdn_ranges_feed')),
	'bots'     => array('set_group_bots', '', array('known_bots', 'preview_bots', 'bot_suffixes')),
	'logs'     => array('set_group_logs', 'set_group_logs_sub', array('log_skip_paths', 'log_skip_params', 'log_skip_ips', 'log_redact_params', 'log_skip_panel', 'log_sample.exempt', 'log_write_timeout_ms', 'log_retention_days', 'log_max_mb', 'log_min_free_mb', 'log_floor_delete', 'log_floor_keep_days')),
	'geo'      => array('set_group_geo', 'set_group_geo_sub', array('geo.log', 'geo.upload_max_mb')),
	'captcha'  => array('set_group_captcha', 'set_group_captcha_sub', array('captcha.level', 'captcha.length', 'captcha.charset', 'captcha.warp', 'captcha.noise', 'captcha.overlap',
		'captcha.time_limit', 'captcha.max_attempts', 'captcha.ip_budget', 'captcha.ip_window', 'captcha.require_pow', 'captcha.escalate_score', 'captcha.device_budget',
		'captcha.w_webdriver', 'captcha.w_ua_headless', 'captcha.w_ua_mismatch', 'captcha.w_no_languages', 'captcha.w_no_chrome', 'captcha.w_no_plugins', 'captcha.w_webgl_soft',
		'captcha.w_screen_zero', 'captcha.w_notification', 'captcha.w_too_fast', 'captcha.w_no_input', 'captcha.w_ua_spoof')),
	'analyzer' => array('set_group_analyzer', 'set_group_analyzer_sub', array('analyzer.window_days', 'analyzer.session_gap_s',
		'analyzer.rep_ttl', 'analyzer.ml_ttl', 'analyzer.botv_ttl', 'analyzer.botbad_ttl', 'analyzer.dns_canary',
		'analyzer.ml_min_train', 'analyzer.contamination', 'analyzer.clf_min_positive', 'analyzer.clf_target_precision',
		'analyzer.clf_min_human_ids', 'analyzer.clf_min_bot_ids', 'analyzer.clf_max_identity_share',
		'analyzer.clf_tf_min_bot_ids', 'analyzer.clf_tf_min_human_ids', 'analyzer.clf_tf_min_recall', 'analyzer.clf_test_min_recall',
		'analyzer.clf_replay_max_human_ids', 'analyzer.clf_replay_min_added', 'analyzer.purchase_routes',
		'analyzer.report_days', 'analyzer.report_top_n', 'analyzer.challenge_success_target', 'analyzer.snapshot_days',
		'analyzer.job_ttl', 'analyzer.worker_max_jobs', 'analyzer.path_listing', 'analyzer.path_detail',
		'analyzer.interval_verify', 'analyzer.interval_worker', 'analyzer.interval_snapshot', 'analyzer.interval_nightly', 'analyzer.interval_logrotate', 'analyzer.interval_train', 'analyzer.interval_train_clf', 'analyzer.interval_geo', 'analyzer.interval_feeds', 'analyzer.interval_report')),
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

// The secret still the placeholder: the guard forces the three enforce switches off whatever is saved (gv_cfg_load), so they are
// disabled here with a note saying why (ui-audit F-2). A disabled box is not posted; its hidden present[] field is, and as its value
// did not change, the save leaves it alone (gp_settings_read_post).
$secret_unset = !is_string($cfg['secret'] ?? null) || ($cfg['secret'] ?? '') === '' || ($cfg['secret'] ?? '') === 'CHANGE_ME';
$forced_off = $secret_unset ? array('enforce.block' => 1, 'enforce.challenge' => 1, 'enforce.ratelimit' => 1) : array();

$lbl = function ($key) {
	$k = 'lbl_' . str_replace('.', '_', $key);
	$t = gp_t($k);
	return $t === $k ? $key : $t;
};

// Render one field. The control follows the whitelist type.
$field = function ($key) use ($rules, $overlay, $errors, $text_of, $orig_of, $lbl, $forced_off) {
	$spec = $rules[$key];
	$type = $spec[0];
	$text = $text_of($key);
	$id = 'f-' . str_replace('.', '-', $key);
	$name = 'f[' . $key . ']';
	$err = isset($errors[$key]) ? gp_overlay_msg($errors[$key], $key) : '';
	$wide = in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names', 'params', 'suffixes', 'text'), true);
	?>
	<div class="gp-set<?= $wide ? ' gp-set-wide' : '' ?><?= $err !== '' ? ' gp-set-invalid' : '' ?>">
	<input type="hidden" name="orig[<?= gp_e($key) ?>]" value="<?= gp_e($orig_of($key)) ?>">
	<?php if ($type === 'bool'): ?>
		<label class="gp-check form-switch" for="<?= gp_e($id) ?>">
			<input type="hidden" name="present[<?= gp_e($key) ?>]" value="1">
			<input class="form-check-input" type="checkbox" role="switch" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" value="1" <?= $text === '1' ? 'checked' : '' ?><?= isset($forced_off[$key]) ? ' disabled aria-describedby="set-secret-unset"' : '' ?>>
			<span class="gp-set-label"><?= gp_e($lbl($key)) ?></span>
			<?= gp_tip('set_' . str_replace('.', '_', $key), $key) ?>
		</label>
	<?php else: ?>
		<div><label class="gp-set-label" for="<?= gp_e($id) ?>"><?= gp_e($lbl($key)) ?></label><?= gp_tip('set_' . str_replace('.', '_', $key), $key) ?></div>
		<?php if ($type === 'int' || $type === 'float'): ?>
			<input class="gp-input form-control" type="number" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>"
				inputmode="<?= $type === 'int' ? 'numeric' : 'decimal' ?>"
				step="<?= $type === 'int' ? '1' : 'any' ?>"
				min="<?= gp_e((string)$spec[1]) ?>" max="<?= gp_e((string)$spec[2]) ?>"
				value="<?= gp_e($text) ?>">
		<?php elseif ($type === 'enum'): ?>
			<select class="gp-input form-select" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>">
				<?php foreach ($spec[1] as $opt):
					// An option may have words of its own (opt_<key>_<value> in lang.php); the value saved is always the option itself.
					$ok = 'opt_' . str_replace('.', '_', $key) . '_' . $opt; $ot = gp_t($ok); ?>
				<option value="<?= gp_e($opt) ?>" <?= $text === (string)$opt ? 'selected' : '' ?>><?= gp_e($ot === $ok ? (string)$opt : $ot) ?></option>
				<?php endforeach; ?>
			</select>
		<?php elseif (in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names'), true)): ?>
			<textarea class="gp-textarea form-control" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" rows="4"
				spellcheck="false"><?= gp_e($text) ?></textarea>
		<?php elseif ($type === 'params' || $type === 'suffixes'): ?>
			<textarea class="gp-textarea form-control" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>" rows="4"
				spellcheck="false" placeholder="<?= $type === 'params' ? 'route: payment/, api/' : 'googlebot: .googlebot.com, .google.com' ?>"><?= gp_e($text) ?></textarea>
		<?php else: ?>
			<input class="gp-input form-control" type="text" id="<?= gp_e($id) ?>" name="<?= gp_e($name) ?>"
				<?= $type === 'text' ? 'maxlength="' . (int)$spec[1] . '"' : '' ?>
				value="<?= gp_e($text) ?>"
				<?= strncmp($key, 'strings.', 8) === 0 ? 'dir="auto"' : 'spellcheck="false"' ?>>
		<?php endif; ?>
	<?php endif; ?>
		<div class="gp-set-meta">
			<code class="gp-prop-key"><?= gp_e($key) ?></code>
			<?php // Where the value comes from (2026.11.50): the panel's settings file, with Reset next to it, or the config file. ?>
			<?php if (array_key_exists($key, $overlay)): ?>
			<span class="gp-set-src" data-src="panel"><span class="gp-badge gp-badge-info badge"><?= gp_e(gp_t('set_overridden')) ?></span>
				<button class="gp-btn gp-btn-quiet gp-btn-sm btn btn-sm" type="submit" form="set-reset-form" name="key" value="<?= gp_e($key) ?>" aria-label="<?= gp_e(sprintf(gp_t('set_reset_field_label'), $lbl($key))) ?>" data-reset="<?= gp_e($key) ?>"><?= gp_e(gp_t('set_reset_field')) ?></button></span>
			<?php else: ?>
			<span class="gp-badge gp-badge-off badge" data-src="file"><?= gp_e(gp_t('set_src_file')) ?></span>
			<?php endif; ?>
			<?php if ($type === 'int' || $type === 'float'): ?>
			<span><?= gp_e(gp_t('set_range')) ?>: <?= gp_e((string)$spec[1]) ?>–<?= gp_e((string)$spec[2]) ?></span>
			<?php elseif (in_array($type, array('paths', 'exactpaths', 'bots', 'cidrs4', 'routes', 'regexes', 'ips', 'names'), true)): ?>
			<span><?= gp_e(sprintf(gp_t('set_one_per_line'), $spec[1])) ?></span>
			<?php elseif ($type === 'params' || $type === 'suffixes'): ?>
			<span><?= gp_e(sprintf(gp_t('set_name_values'), $spec[1], $spec[2])) ?></span>
			<?php endif; ?>
		</div>
		<span class="gp-help"><?= gp_e(gp_t('help_' . str_replace('.', '_', $key))) ?></span>
		<?php if ($err !== ''): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e($err) ?></span><?php endif; ?>
	</div>
	<?php
};
?>

<?= gp_page_header(gp_t('set_title'), array('sub' => gp_t('set_no_ui') . ' ',
	'sub_html' => gp_acl_allows($role ?? 'admin', 'config_file', 'GET') ? '<a class="gp-link" href="index.php?r=config_file">' . gp_e(gp_t('set_open_editor')) . '</a>' : '')) ?>


<?php if ($errors): ?>
<?php // One summary at the top that names each refused field and links to it (the link opens its tab, NAV-2); the message under each
// field says why. It replaces the second banner "A value is invalid" (ui-audit F-16). ?>
<div class="gp-flash gp-flash-error alert alert-danger" role="alert" id="set-error-summary" data-set="error-summary" data-error-summary tabindex="-1">
	<?= gp_e(gp_t(is_array($posted ?? null) && empty($posted['all']) ? 'set_errors_some' : 'set_errors_below')) ?>
	<ul class="gp-err-list">
	<?php foreach (array_keys($errors) as $ek): if (!isset($rules[$ek])) { continue; } ?>
		<li><a href="#f-<?= gp_e(str_replace('.', '-', $ek)) ?>"><?= gp_e($lbl($ek)) ?></a> <span class="gp-tech"><?= gp_e($ek) ?></span></li>
	<?php endforeach; ?>
	</ul>
</div>
<?php endif; ?>

<form method="post" action="index.php?r=settings" class="gp-form" novalidate data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="action" value="save">

	<?php
	// One tab per group; a rejected save opens the tab holding the first error and
	// badges every tab that has any.
	$tab_labels = array();
	$tab_errors = array();
	foreach ($groups as $gid => $g) {
		$tab_labels[$gid] = gp_t($g[0]);
		$tab_errors[$gid] = 0;
		foreach ($g[2] as $k) { if (isset($errors[$k])) { $tab_errors[$gid]++; } }
	}
	// A vertical sub-menu in four groups (ui-audit NAV-3); every #set-<id> hash is unchanged.
	gp_tabs_begin('set', $tab_labels, $tab_errors, array(
		'set_sub_protection' => array('enforce', 'limits', 'paths', 'network', 'bots', 'staff'),
		'set_sub_checks'     => array('tokens', 'strings', 'captcha'),
		'set_sub_scoring'    => array('signals', 'holdout', 'analyzer'),
		'set_sub_monitoring' => array('monitor', 'logs', 'geo'),
	));
	foreach ($groups as $gid => $g):
		gp_tab_begin('set', $gid, $tab_labels[$gid]); ?>
		<div class="gp-set-section">
		<?php if ($g[1] !== ''): ?><p class="gp-help"><?= gp_e(gp_t($g[1])) ?></p><?php endif; ?>
		<?php if ($gid === 'enforce' && $secret_unset): ?><div class="gp-note gp-note-strong alert alert-warning" role="status" id="set-secret-unset" data-set="secret-unset" style="margin-bottom:.75rem"><?= gp_e(gp_t('set_secret_unset')) ?></div><?php endif; ?>
		<?php if ($gid === 'logs'): $ls_now = gp_log_projection(); if (!empty($ls_now['avg_day'])): ?>
		<p class="gp-note alert alert-secondary" id="set-log-projection"><?= gp_e(gp_t('ls_projected')) ?>: <strong><?= gp_e(gp_bytes($ls_now['projected'])) ?></strong> · <?= gp_e(sprintf(gp_t('ls_projected_avg'), gp_bytes($ls_now['avg_day']), gp_num($ls_now['retention_days']))) ?><?= !empty($ls_now['estimated']) ? ' · ' . gp_e(sprintf(gp_t('ls_projected_est'), gp_num($ls_now['estimated']))) : '' ?></p>
		<?php endif; endif; ?>
		<?php if ($gid === 'staff'): $stf = gp_staff_status($cfg); ?>
		<div class="gp-note<?= $stf['configured'] ? '' : ' gp-note-strong' ?> alert alert-secondary" role="status" id="set-staff-state" data-set="staff-state" style="margin-bottom:.75rem">
			<strong><?= gp_e(gp_t('staff_state')) ?>:</strong>
			<?= gp_e($stf['configured'] ? sprintf(gp_t('staff_on'), $stf['fingerprint']) : sprintf(gp_t('staff_off'), 'guard/staff.key.php')) ?>
			· <code class="gp-prop-key">staff.ttl</code> <?= gp_e(gp_num($stf['ttl'])) ?> s
		</div>
		<div class="gp-set gp-set-wide" id="set-staff-rotate">
			<div><button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" form="staff-rotate-form" data-set="staff-rotate"
><?= gp_e(gp_t('staff_rotate')) ?></button></div>
			<span class="gp-help"><?= gp_e(gp_t('staff_rotate_help')) ?></span>
		</div>
		<?= gp_msg('settings-staff') ?>
		<?php endif; ?>
		<?php if ($gid === 'captcha'): $gd_ok = gv_captcha_available(); ?>
		<div class="gp-note<?= $gd_ok ? '' : ' gp-note-strong' ?> alert alert-secondary" role="status" id="cap-gd"><?= gp_e(gp_t($gd_ok ? 'cap_gd_ok' : 'cap_gd_missing')) ?></div>
		<p class="gp-help"><?= gp_e(gp_t('cap_tab_note')) ?></p>
		<?php if ($gd_ok): ?>
		<div class="gp-set gp-set-wide" id="cap-preview-box">
			<div><span class="gp-set-label"><?= gp_e(gp_t('cap_preview')) ?></span></div>
			<img id="cap-preview" alt="" width="240" height="76" style="display:block;margin:.4rem 0;border:1px solid #d5d8dd;border-radius:6px;background:#fff;max-width:100%;height:auto"
				src="index.php?r=captcha_preview&amp;_=<?= gp_e((string)time()) ?>">
			<button type="button" class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" id="cap-preview-btn"><?= gp_e(gp_t('cap_preview_btn')) ?></button>
			<span class="gp-help"><?= gp_e(gp_t('cap_preview_help')) ?></span>
		</div>
		<?php endif; ?>
		<?php endif; ?>
		<div class="gp-set-grid">
			<?php foreach ($g[2] as $k) { if (isset($rules[$k])) { $field($k); } } ?>
		</div>
		</div>
	<?php gp_tab_end(); endforeach; gp_tabs_end(); ?>

	<?= gp_msg('settings-save') ?>
	<div class="gp-savebar">
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit"><i class="bi bi-check-lg me-1" aria-hidden="true"></i><?= gp_e(gp_t('save')) ?></button>
		<span class="gp-help"><?= gp_e(gp_t('set_applies_guard')) ?></span>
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

<section class="gp-card card" id="set-file-only">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('set_group_file_only')) ?></div></div>
	<div class="card-body">
	<p class="gp-help" style="margin-bottom:.5rem"><?= gp_e(gp_t('set_file_only_sub')) ?></p>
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
	<dl class="gp-props">
		<?php foreach ($file_only as $row): ?>
		<div class="gp-prop"><dt class="gp-prop-name"><code class="gp-prop-key"><?= gp_e($row[0]) ?></code></dt>
			<dd class="gp-prop-val"><span class="gp-prop-text"><?= gp_e($row[1]) ?></span></dd></div>
		<?php endforeach; ?>
	</dl>
	</div>
</section>

<?php if ($overlay): ?>
<section class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('set_overridden')) ?></div></div>
	<div class="card-body">
	<?= gp_msg('settings-reset') ?>
	<div class="gp-rows">
		<?php foreach ($overlay as $key => $value): ?>
		<div class="gp-row">
			<div class="gp-row-head">
				<span class="gp-mono"><?= gp_e($key) ?></span>
				<code class="gp-mono gp-truncate" style="max-width:28rem"><?= gp_e(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></code>
				<form method="post" action="index.php?r=settings" style="display:inline;margin-inline-start:auto">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="action" value="reset">
					<input type="hidden" name="key" value="<?= gp_e($key) ?>">
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit"><?= gp_e(gp_t('set_reset')) ?></button>
				</form>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
	</div>
</section>
<?php endif; ?>
