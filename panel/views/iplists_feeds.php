<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The Feeds tab of the IP lists page (included from iplists.php, same variables): provider IP ranges fetched from an HTTPS URL.
// Feed names, URLs, notes and error text come from the operator or from a remote server: all of it goes through gp_e().
$fe_state = is_array($feeds_state ?? null) ? $feeds_state : array('state' => 'missing', 'feeds' => array());
$fe_form = is_array($feed_edit ?? null) ? $feed_edit : null;
$fe_sv = is_array($feed_save ?? null) ? $feed_save : null;
$fe_err = $fe_sv ? $fe_sv['errors'] : array();
$fe_age = function ($t) { return $t > 0 ? gp_e(gp_age((int)$t)) . ' ' . gp_e(gp_t('ago')) : gp_e(gp_t('never')); };
?>
<div class="gp-card gp-form card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('feed_title')) ?><?= gp_tip('feed_about') ?></div></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('feed_help')) ?></p>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert"><strong><?= gp_e(gp_t('feed_cdn_warn_title')) ?></strong> <?= gp_e(gp_t('feed_cdn_warn')) ?></div>
	<?php if ($fe_state['state'] === 'invalid'): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('feed_file_invalid')) ?></div><?php endif; ?>
	<div class="gp-row-head">
		<?php foreach (gp_feed_presets() as $pk => $pr): ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;new_feed=1&amp;preset=<?= gp_u($pk) ?>#ipl-feeds"><?= gp_e(gp_t('feed_add_preset')) ?>: <?= gp_e($pr['name']) ?> <span class="gp-help">(<?= gp_e(gp_t('feed_dest_' . $pr['dest'] . '_short')) ?>)</span></a>
		<?php endforeach; ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;new_feed=1#ipl-feeds"><?= gp_e(gp_t('feed_add_custom')) ?></a>
	</div>
	<?= gp_msg('feeds-list') ?>
	<?php if (!$fe_state['feeds']): ?>
	<p class="gp-help"><?= gp_e(gp_t('feed_none')) ?></p>
	<?php else: ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle">
		<thead class="table-light"><tr><th><?= gp_e(gp_t('feed_f_name')) ?></th><th><?= gp_e(gp_t('feed_f_dest')) ?></th><th><?= gp_e(gp_t('feed_f_schedule')) ?></th><th><?= gp_e(gp_t('feed_c_last')) ?></th><th><?= gp_e(gp_t('feed_c_result')) ?></th><th><?= gp_e(gp_t('tbl_actions')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($fe_state['feeds'] as $f): $s = $f['st']; $rk = gp_row_key($f['id']);
			$post = function ($do, $label, $extra = '', $confirm = '', $cls = 'gp-btn-ghost btn-outline-secondary') use ($f) {
				return '<form method="post" action="index.php?r=iplists" style="display:inline"' . ($confirm !== '' ? ' data-confirm="' . gp_e($confirm) . '"' : '') . '>'
					. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="id" value="' . gp_e($f['id']) . '">' . $extra
					. '<button class="gp-btn ' . $cls . ' gp-btn-sm btn-sm btn" type="submit" name="do" value="' . gp_e($do) . '">' . gp_e($label) . '</button></form>';
			}; ?>
		<tr>
			<td><strong dir="auto"><?= gp_e($f['name']) ?></strong><br><span class="gp-mono gp-ltr gp-truncate" style="max-width:22rem;display:inline-block"><?= gp_e($f['url']) ?></span>
				<?php if ($f['note'] !== ''): ?><br><span class="gp-help"><?= gp_e($f['note']) ?></span><?php endif; ?></td>
			<td><span class="gp-badge <?= $f['dest'] === 'allow' ? gp_e(gp_ipl_badge_class('allow')) : 'gp-badge-warn' ?> badge"><?= gp_e(gp_t('feed_dest_' . $f['dest'] . '_short')) ?></span>
				<?php if ($f['dest'] === 'allow'): ?><br><a class="gp-help" href="index.php?r=iplists&amp;list=<?= gp_u(gp_feed_list_id($f['id'])) ?>#ipl-entries"><code class="gp-mono"><?= gp_e(gp_feed_list_id($f['id'])) ?></code></a>
				<span class="gp-badge <?= $f['mode'] === 'enforce' ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e(gp_t('rules_mode_' . $f['mode'])) ?></span><?php endif; ?>
				<?php if ($f['dest'] === 'allow' && gp_feed_cdn_host($f['url'])): ?><br><span class="gp-badge gp-badge-bad badge" role="alert"><?= gp_e(gp_t('feed_row_cdn_allow')) ?></span><?php endif; ?>
				<br><span class="gp-badge <?= $f['enabled'] ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e(gp_t($f['enabled'] ? 'on' : 'off')) ?></span></td>
			<td><?= gp_e(gp_t('feed_sched_' . $f['schedule'])) ?></td>
			<td class="gp-mono"><?= $fe_age($s['last_run']) ?><?= $s['last_ok'] > 0 && $s['last_ok'] !== $s['last_run'] ? '<br><span class="gp-help">' . gp_e(gp_t('feed_last_good')) . ': ' . $fe_age($s['last_ok']) . '</span>' : '' ?></td>
			<td>
				<?php if ($s['error'] !== ''): ?><span class="gp-badge gp-badge-bad badge" role="alert"><?= gp_e(gp_t('feed_failed')) ?> &times;<?= gp_e((string)$s['fail_streak']) ?>: <?= gp_e(gp_feed_error_text($s['error'])) ?></span><br><span class="gp-help"><?= gp_e(gp_t('feed_kept_good')) ?></span>
				<?php elseif ($s['last_run'] > 0): ?><span class="gp-badge gp-badge-on badge"><?= gp_e(gp_t('feed_ok')) ?></span><?php endif; ?>
				<?php if ($s['last_run'] > 0): ?>
				<div class="gp-help gp-mono"><?= gp_e(gp_t('feed_diff')) ?>: +<?= gp_e(gp_num($s['added'])) ?> / &minus;<?= gp_e(gp_num($s['removed'])) ?> / =<?= gp_e(gp_num($s['unchanged'])) ?>
					· <?= gp_e(gp_t('feed_entries')) ?>: <?= gp_e(gp_num($s['applied'])) ?> · IPv6 <?= gp_e(gp_t('feed_dropped')) ?>: <?= gp_e(gp_num($s['v6'])) ?> · <?= gp_e(gp_t('feed_invalid')) ?>: <?= gp_e(gp_num($s['invalid'])) ?>
					· HTTP <?= gp_e((string)$s['http']) ?> · <?= gp_e(gp_bytes($s['bytes'])) ?> · <?= gp_e(gp_num($s['ms'])) ?> ms · <?= gp_e($s['format']) ?></div>
				<?php endif; ?>
				<?php if ($s['held'] === 'manual'): ?>
				<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-feed-held="manual"><?= gp_e(sprintf(gp_t('feed_held_manual'), gp_num($s['held_n']), gp_num($s['held_added']), gp_num($s['held_removed']), gp_num($s['held_unchanged']), gp_num($s['held_v6']), gp_num($s['held_invalid']))) ?>
					<?= $post('feed_accept_hold', gp_t('feed_manual_apply'), '', gp_t('feed_manual_apply_confirm')) ?>
					<?= $post('feed_discard_hold', gp_t('feed_discard_hold')) ?></div>
				<?php elseif ($s['held'] !== ''): ?>
				<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(sprintf(gp_t('feed_held_shrink'), gp_num($s['held_removed']), gp_num($s['held_n']))) ?>
					<?= $post('feed_accept_hold', gp_t('feed_accept_hold'), '', gp_t('feed_accept_hold_confirm')) ?>
					<?= $post('feed_discard_hold', gp_t('feed_discard_hold')) ?></div>
				<?php endif; ?>
				<?php if ($s['cap_held'] > 0): ?>
				<div class="gp-note alert alert-secondary" role="status"><strong><?= gp_e(gp_num($s['cap_held'])) ?></strong> <?= gp_e(gp_t('feed_cap_held_' . $f['dest'])) ?>
					<span class="gp-mono gp-ltr"><?= gp_e(implode(', ', array_slice($s['cap_samples'], 0, 5))) ?></span>
					<?php if ($f['dest'] === 'allow'): ?><?= $post('feed_accept_cap', gp_t('feed_accept_cap'), '', gp_t('feed_accept_cap_confirm')) ?><?php endif; ?></div>
				<?php endif; ?>
				<?php if ($f['dest'] === 'bot'): $b_age = gp_feed_bot_age($f); ?>
				<div class="gp-help" data-feed-src="<?= gp_e($b_age >= 0 ? ($s['src'] !== '' ? $s['src'] : 'download') : 'none') ?>">
					<?php if ($b_age < 0): ?><span class="gp-badge gp-badge-bad badge" role="alert"><?= gp_e(gp_t('feed_bot_none')) ?></span>
					<?php else: ?><?= gp_e(gp_t('feed_src')) ?>: <strong><?= gp_e(gp_t('feed_src_' . ($s['src'] === 'manual' ? 'manual' : 'download'))) ?></strong>
						· <?= gp_e(gp_t('feed_last_good_update')) ?>: <?= $fe_age(time() - $b_age) ?>
						<?php if ($b_age > GV_BOT_RANGES_WARN_AGE): ?><br><span class="gp-badge gp-badge-warn badge" role="status" data-feed-old="1"><?= gp_e(gp_t('feed_bot_old')) ?></span><?php endif; ?>
					<?php endif; ?></div>
				<details class="gp-feed-manual">
					<summary><?= gp_e(gp_t('feed_manual_title')) ?></summary>
					<form method="post" action="index.php?r=iplists" enctype="multipart/form-data" class="gp-form">
						<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($f['id']) ?>">
						<p class="gp-help"><?= gp_e(sprintf(gp_t('feed_manual_help'), $f['url'])) ?></p>
						<?php $gp_fid = gp_fid(); ?><label class="gp-label form-label" for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('feed_manual_text')) ?></label>
						<textarea id="<?= gp_e($gp_fid) ?>" class="gp-input gp-mono gp-ltr form-control" name="text" rows="5" spellcheck="false"></textarea>
						<?php $gp_fid = gp_fid(); ?><label class="gp-label form-label" for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('feed_manual_file')) ?></label>
						<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="file" name="file" accept=".json,.txt">
						<button class="gp-btn gp-btn-sm btn btn-sm" type="submit" name="do" value="feed_manual"><?= gp_e(gp_t('feed_manual_submit')) ?></button>
					</form>
				</details>
				<?php endif; ?>
				<?= gp_msg('fd-' . $rk) ?>
			</td>
			<td>
				<?= $post('feed_update', gp_t('feed_update')) ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;edit_feed=<?= gp_u($f['id']) ?>#ipl-feeds"><?= gp_e(gp_t('rules_edit')) ?></a>
				<?= $post('feed_delete', gp_t('rules_delete'), '', gp_t('feed_delete_confirm'), 'gp-btn-danger btn-danger') ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	</div>
</div>

<?php if ($fe_form !== null): $new_f = ($fe_form['id'] === '' || empty($fe_form['created_at'])); ?>
<form method="post" action="index.php?r=iplists" class="gp-card gp-form card" id="ipl-feed-editor" data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="id" value="<?= gp_e($new_f ? '' : $fe_form['id']) ?>">
	<div class="card-header"><h2 class="gp-card-title card-title"><?= gp_e($new_f ? gp_t('feed_new') : sprintf(gp_t('feed_edit_title'), (string)$fe_form['name'])) ?></h2></div>
	<div class="card-body">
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
	<div class="gp-row-head">
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="feed_save"><?= gp_e(gp_t('save')) ?></button>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=iplists#ipl-feeds"><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?= gp_msg('feed-editor') ?>
	</div>
</form>
<?php endif; ?>
