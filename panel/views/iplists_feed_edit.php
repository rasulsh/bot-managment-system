<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// One automatic feed, new or edited: the panel at the side of the IP lists page (included from iplists.php).
$fe_form = $ipl_feed;
$fe_sv = is_array($feed_save ?? null) ? $feed_save : null;
$fe_err = $fe_sv ? $fe_sv['errors'] : array();
$new_f = ($fe_form['id'] === '' || empty($fe_form['created_at']));
?>
<?= gp_drawer_begin('ipl-feed-editor', $new_f ? gp_t('feed_new') : sprintf(gp_t('feed_edit_title'), (string)$fe_form['name']), 'index.php?r=iplists#ipl-feeds') ?>
<details class="g-note g-warn g-warnfold" data-feed-warning><summary><?= gp_icon('triangle-alert') ?><strong><?= gp_e(gp_t('feed_cdn_warn_title')) ?></strong> <span class="g-lnk"><?= gp_e(gp_t('why')) ?></span></summary><p><?= gp_e(gp_t('feed_cdn_warn')) ?></p></details>
<form method="post" action="index.php?r=iplists" class="gp-form g-form" data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="id" value="<?= gp_e($new_f ? '' : $fe_form['id']) ?>">
	<?php foreach (array('name', 'url', 'format', 'dest', 'mode', 'schedule', 'note') as $fk): if (isset($fe_err[$fk])): ?>
	<div class="gp-flash gp-flash-error alert alert-danger" role="alert"><?= gp_e(gp_t('feed_f_' . $fk)) ?>: <?= gp_e(gp_t('feed_err_' . $fe_err[$fk]) !== 'feed_err_' . $fe_err[$fk] ? gp_t('feed_err_' . $fe_err[$fk]) : $fe_err[$fk]) ?></div>
	<?php endif; endforeach; ?>
	<div class="gp-grid-2">
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="name" maxlength="60" required dir="auto" value="<?= gp_e($fe_form['name']) ?>">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_name'), $gp_ctl, array('tip' => 'feed_name')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr form-control" type="url" name="url" maxlength="500" required spellcheck="false" placeholder="https://" value="<?= gp_e($fe_form['url']) ?>">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_url'), $gp_ctl, array('tip' => 'feed_url')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="format">
				<?php foreach (explode(',', GP_FEED_FORMATS) as $fm): ?><option value="<?= gp_e($fm) ?>"<?= $fe_form['format'] === $fm ? ' selected' : '' ?>><?= gp_e(gp_t('feed_format_' . $fm)) ?></option><?php endforeach; ?>
			</select>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_format'), $gp_ctl, array('tip' => 'feed_format')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<?php if (!$new_f): ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" value="<?= gp_e(gp_t('feed_dest_' . $fe_form['dest'])) ?>" disabled>
			<span class="gp-help"><?= gp_e(gp_t('feed_dest_fixed')) ?></span>
			<?php else: ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="dest">
				<option value="allow"<?= $fe_form['dest'] === 'allow' ? ' selected' : '' ?>><?= gp_e(gp_t('feed_dest_allow')) ?></option>
				<option value="cdn"<?= $fe_form['dest'] === 'cdn' ? ' selected' : '' ?>><?= gp_e(gp_t('feed_dest_cdn')) ?></option>
				<option value="bot"<?= $fe_form['dest'] === 'bot' ? ' selected' : '' ?>><?= gp_e(gp_t('feed_dest_bot')) ?></option>
			</select>
			<?php endif; ?>
			<span class="gp-help"><?= gp_e(gp_t('feed_dest_help')) ?></span>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_dest'), $gp_ctl, array('tip' => 'feed_dest')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="mode">
				<option value="monitor"<?= $fe_form['mode'] === 'monitor' ? ' selected' : '' ?>><?= gp_e(gp_t('rules_mode_monitor')) ?></option>
				<option value="enforce"<?= $fe_form['mode'] === 'enforce' ? ' selected' : '' ?>><?= gp_e(gp_t('rules_mode_enforce')) ?></option>
			</select>
			<span class="gp-help"><?= gp_e(gp_t('feed_mode_help')) ?></span>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_mode'), $gp_ctl, array('tip' => 'feed_mode')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="schedule">
				<?php foreach (array('manual', 'daily', 'weekly') as $sk): ?><option value="<?= gp_e($sk) ?>"<?= $fe_form['schedule'] === $sk ? ' selected' : '' ?>><?= gp_e(gp_t('feed_sched_' . $sk)) ?></option><?php endforeach; ?>
			</select>
			<span class="gp-help"><?= gp_e(gp_t('feed_schedule_help')) ?></span>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('feed_f_schedule'), $gp_ctl, array('tip' => 'feed_schedule')) ?>
		<div class="gp-field">
			<label class="gp-check"><input class="form-check-input" type="checkbox" name="enabled" value="1"<?= !empty($fe_form['enabled']) ? ' checked' : '' ?>><span><?= gp_e(gp_t('ipl_f_enabled')) ?></span><?= gp_tip('feed_enabled') ?></label>
			<label class="gp-check"><input class="form-check-input" type="checkbox" name="force" value="1"<?= !empty($fe_form['force']) ? ' checked' : '' ?>><span><?= gp_e(gp_t('feed_f_force')) ?></span><?= gp_tip('feed_force') ?></label>
		</div>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="note" maxlength="200" dir="auto" value="<?= gp_e($fe_form['note']) ?>">
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_note'), $gp_ctl, array('tip' => 'feed_note')) ?>
	</div>
	<div class="gp-row-head g-sticky-foot">
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="feed_save"><?= gp_e(gp_t('save')) ?></button>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=iplists#ipl-feeds"><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?= gp_msg('feed-editor') ?>
</form>
<?= gp_drawer_end() ?>
