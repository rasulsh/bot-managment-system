<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Identity drill-down: everything `ctl.py show` prints, plus the context.
// This is the first page to open when a customer reports being blocked.
$v = is_array($verdicts) ? $verdicts : array();
?>

<?php if ($identity === ''): ?>
<?= gp_page_header(gp_t('id_title'), array('sub' => gp_t('id_first_step'))) ?>
<?php else: ?>
<?= gp_page_header(sprintf(gp_t('id_title_for'), $identity), array('crumbs' => array(array(gp_t('id_title'), 'index.php?r=identity'), array($identity, '')),
	'sub' => gp_t('id_sub_for'), 'class' => 'gp-phead-long')) ?>
<?php endif; ?>

<form method="get" action="index.php" class="gp-card gp-form card card-body" role="search" aria-label="<?= gp_e(gp_t('id_title')) ?>">
	<input type="hidden" name="r" value="identity">
	<?php $fid = gp_fid(); ?>
	<?= gp_field($fid, gp_t('ovr_identity'), '<input id="' . gp_e($fid) . '" class="gp-input gp-ltr form-control" type="text" name="id" value="' . gp_e($identity) . '" placeholder="device id / ip" required>', array('help' => gp_t('id_help'))) ?>
	<?= gp_button(gp_t('search'), $identity === '' ? 'primary' : 'secondary') ?>
</form>

<?php if ($identity === ''): ?>
	<?php return; ?>
<?php endif; ?>

<?php if (!$redis_up): ?>
<div class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('err_redis')) ?></div>
<?php endif; ?>

<div class="gp-grid-3">
	<div class="gp-card card">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('id_reputation')) ?></div></div>
		<div class="card-body">
		<div class="gp-kpi-value">
			<?= $v['rep'] === null ? gp_e(gp_t('none')) : gp_num((int)$v['rep']) ?>
		</div>
		<p class="gp-kpi-hint"><?= gp_e(gp_t('help_signals_reputation')) ?></p>
		</div>
	</div>
	<div class="gp-card card">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('id_ml')) ?></div></div>
		<div class="card-body">
		<div class="gp-kpi-value">
			<?= $v['ml'] === null ? gp_e(gp_t('none')) : gp_num((int)$v['ml']) ?>
		</div>
		<p class="gp-kpi-hint"><?= gp_e(gp_t('help_signals_ml')) ?></p>
		</div>
	</div>
	<div class="gp-card card">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('id_clf')) ?></div></div>
		<div class="card-body">
		<div class="gp-kpi-value">
			<?= $v['clf'] === null ? gp_e(gp_t('none')) : gp_num((int)$v['clf']) ?>
		</div>
		<p class="gp-kpi-hint"><?= gp_e(gp_t('help_signals_clf')) ?></p>
		</div>
	</div>
</div>

<div class="gp-grid-2">
	<div class="gp-card card">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('id_botv')) ?></div></div>
		<div class="card-body">
		<div class="gp-stat-row">
			<span class="gp-stat-key">botok</span>
			<span class="gp-badge <?= !empty($v['botok']) ? 'gp-badge-on' : 'gp-badge-off' ?> badge">
				<?= gp_e(!empty($v['botok']) ? gp_t('yes') : gp_t('no')) ?></span>
		</div>
		<div class="gp-stat-row">
			<span class="gp-stat-key">botbad</span>
			<span class="gp-badge <?= !empty($v['botbad']) ? 'gp-badge-bad' : 'gp-badge-off' ?> badge">
				<?= gp_e(!empty($v['botbad']) ? gp_t('yes') : gp_t('no')) ?></span>
		</div>
		<div class="gp-stat-row">
			<span class="gp-stat-key"><?= gp_e(gp_t('id_honeypot')) ?></span>
			<span class="gp-badge <?= !empty($v['honeypot']) ? 'gp-badge-bad' : 'gp-badge-off' ?> badge">
				<?= gp_e(!empty($v['honeypot']) ? gp_t('yes') : gp_t('no')) ?></span>
		</div>
		</div>
	</div>

	<div class="gp-card card">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('id_overrides')) ?></div></div>
		<div class="card-body">
		<?php foreach (array('allow', 'deny', 'challenge', 'captcha') as $ok): ?>
		<div class="gp-stat-row">
			<span class="gp-stat-key"><?= gp_e(gp_t('ovr_k_' . $ok)) ?></span>
			<span class="gp-stat-val">
				<?= $v[$ok . '_ttl'] === null ? gp_e(gp_t('none')) : gp_e(gp_override_expires_text($v[$ok . '_ttl'])) ?>
			</span>
		</div>
		<?php endforeach; ?>
		<?= gp_override_shared_note($identity) ?>

		<?php foreach ((isset($shadow) && is_array($shadow) ? $shadow : array()) as $slist): ?>
		<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-shadow="1"><?= gp_e(str_replace('%s', $slist, gp_t('ovr_deny_shadowed'))) ?>
			<a href="index.php?r=iplists&amp;list=<?= gp_u($slist) ?>#ipl-entries"><?= gp_e(gp_t('ovr_shadow_link')) ?></a></div>
		<?php endforeach; ?>
		<?php if (!empty($v['deny_ttl']) && empty($shadow_ran)): ?>
		<p class="gp-help"><a href="index.php?r=identity&amp;id=<?= gp_u($identity) ?>&amp;shadow=1"><?= gp_e(gp_t('ovr_shadow_check')) ?></a></p>
		<?php elseif (!empty($shadow_ran) && !$shadow): ?>
		<p class="gp-help"><?= gp_e(gp_t('ovr_shadow_none')) ?></p>
		<?php endif; ?>
		<form method="post" action="index.php?r=identity&amp;id=<?= gp_u($identity) ?>"
			class="gp-form" style="margin-top:.75rem">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<input type="hidden" name="identity" value="<?= gp_e($identity) ?>">
			<div class="gp-field"><?= gp_override_ttl_fields(3600) ?></div>
			<div class="gp-row-head gp-ovr-btns">
				<?= gp_override_buttons(true) ?>
				<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit"
					name="override" value="clear"><?= gp_e(gp_t('ovr_clear')) ?></button>
			</div>
		</form>
		<?= gp_msg('identity-override') ?>
		<?= gp_quick_actions_html($identity, 'index.php?r=identity&id=' . rawurlencode($identity), $role ?? '') ?>
		<p class="gp-note alert alert-secondary" style="margin-top:.5rem"><?= gp_e(gp_t('ovr_rule_allow')) ?></p>
		</div>
	</div>

	<div class="gp-card card" id="id-label" data-id="label">
		<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('lbl_title')) ?><?= gp_tip('lbl_label') ?></div></div>
		<div class="card-body">
		<?php $lbl_cur = gp_gt_get($identity); $lbl_form = gp_label_actions_html($identity, 'index.php?r=identity&id=' . rawurlencode($identity), $role ?? ''); ?>
		<?php if ($lbl_form !== ''): ?><?= $lbl_form ?>
		<?php else: ?><p><span class="gp-badge <?= $lbl_cur === 1 ? 'gp-badge-bad' : ($lbl_cur === 0 ? 'gp-badge-on' : 'gp-badge-off') ?> badge"><?= gp_e(gp_t($lbl_cur === 1 ? 'lbl_is_bot' : ($lbl_cur === 0 ? 'lbl_is_human' : 'lbl_is_none'))) ?></span></p><?php endif; ?>
		<?= gp_msg('identity-label') ?>
		<p class="gp-help"><?= gp_e(gp_t('lbl_help')) ?></p>
		</div>
	</div>
</div>

<?php
// The Request log with this visitor (and the same filters): it reads every day, compressed ones included (FL-10).
$id_is_ip = filter_var($identity, FILTER_VALIDATE_IP) !== false;
$id_logs = gp_logs_qs(array_intersect_key($filter, array('act' => 1, 'path' => 1)) + array($id_is_ip ? 'ip' : 'dev' => array('v' => array($identity), 'not' => false)));
?>
<?= gp_filter_form_html('identity', array(
	'act' => array('logs_act', 'is', gp_field_options('act'), 'flt_act', 'select'),
	'path' => array('logs_path', 'has', array(), 'flt_path')), $filter, array('id' => $identity), array(),
	array('tools' => '<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="' . gp_e($id_logs) . '" data-id="open-logs">' . gp_e(gp_t('id_open_logs')) . '</a>')) ?>

<div class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title">
		<?= gp_e(gp_t('id_recent')) ?>
		<span class="gp-card-sub"><?= gp_num(count($rows)) ?> · <?= gp_e(gp_t('tbl_times_in')) ?> <?= gp_e(gp_tz_label()) ?></span>
	</div></div>
	<div class="card-body">
	<?php
	// Which days were searched and how far (today and yesterday, one time budget: gp_identity_search).
	$id_day_txt = array();
	$id_part = false;                        // a day was not searched to its end: "nothing found" is then not "nothing recorded"
	foreach ((isset($id_days) && is_array($id_days)) ? $id_days : array() as $dd) {
		$dl = substr($dd['date'], 0, 4) . '-' . substr($dd['date'], 4, 2) . '-' . substr($dd['date'], 6, 2);
		if (in_array($dd['state'], array('partial', 'skipped', 'cut'), true)) { $id_part = true; }
		$id_day_txt[] = sprintf(gp_t('id_day_' . $dd['state']), $dl, $dd['ts_to'] > 0 ? date('H:i', (int)$dd['ts_to']) : '—');
	}
	if ($id_day_txt): ?>
		<p class="gp-help gp-latin" data-id="days"><?= gp_e(sprintf(gp_t('id_searched'), implode(', ', $id_day_txt))) ?></p>
	<?php endif; ?>
	<?php if (!$rows): ?>
		<p class="gp-help" data-id="empty"><?= gp_e($id_part ? gp_t('id_not_found_part') : gp_t($filter ? 'flt_no_match' : 'id_not_found')) ?> <a href="<?= gp_e($id_logs) ?>"><?= gp_e(gp_t('id_open_logs')) ?></a></p>
	<?php else: ?>
	<div class="gp-rows">
		<?php foreach ($rows as $row):
			$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null; ?>
		<div class="gp-row">
			<div class="gp-row-head">
				<span class="gp-badge gp-badge-off badge"><?= gp_e($row['act'] ?? '') ?></span>
				<?php if ($out !== null): ?>
					<span class="gp-badge gp-badge-info badge"><?= gp_e((string)($out['st'] ?? '')) ?></span>
				<?php endif; ?>
				<span class="gp-mono" style="margin-inline-start:auto">
					<?= gp_e(gp_num_raw(date('m-d H:i:s', (int)($row['ts'] ?? 0)))) ?></span>
			</div>
			<div class="gp-row-main gp-mono gp-ltr gp-truncate"><?= gp_e($row['p'] ?? '') ?></div>
			<div class="gp-row-meta">
				<span><?= gp_e(gp_t('logs_sc')) ?>: <?= gp_num((int)($row['sc'] ?? 0)) ?></span>
				<span><?= gp_e(gp_t('logs_esc')) ?>: <?= gp_num((int)($row['esc'] ?? 0)) ?></span>
				<?php if ((string)($row['cc'] ?? '') !== ''): ?><span data-cc><?= gp_flag_html((string)$row['cc']) ?></span><?php endif; ?>
				<?php foreach ((array)($row['rs'] ?? array()) as $reason): ?>
					<?= gp_reason_badge($reason) ?>
				<?php endforeach; ?>
				<?php if (isset($row['ua']) && gp_acl_allows($role ?? '', 'rules', 'POST')): // UX-2: not for a role that may only read; UX-8: one control per row ?>
				<details class="gp-ua-menu" data-ua-menu>
					<summary class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm"><?= gp_e(gp_t('ua_menu')) ?></summary>
					<div class="gp-ua-menu-body">
						<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-ua-action="exact"
							href="index.php?r=rules&amp;new=1&amp;qua=<?= gp_u($row['ua']) ?>"><?= gp_e(gp_t('rules_quick_block')) ?></a>
						<?= gp_ua_actions_html((string)($row['ua'] ?? ''), $role ?? '') ?>
					</div>
				</details>
				<?php endif; ?>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
	</div>
</div>
