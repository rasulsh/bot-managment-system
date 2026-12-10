<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// IP lists: the lists table, the editor (paste or upload), the entries of one list,
// the lookup tester and the compile status.
//
// List names, notes, entries and error text come from the operator or from uploaded
// files: all of it goes through gp_e().
$now = time();
$form = is_array($edit ?? null) ? $edit : null;
$sv = is_array($save ?? null) ? $save : null;
$errors = $sv ? $sv['errors'] : array();
$report = $sv ? $sv['report'] : null;
$mb = function ($b) { return $b >= 1048576 ? sprintf('%.1f MiB', $b / 1048576) : sprintf('%.0f KiB', $b / 1024); };
$sel = function ($a, $b) { return $a === $b ? ' selected' : ''; };
// A role that may only read (ui-audit UX-2): no "New ... list", "View" instead of "Edit", one line instead of Save.
$can_edit = gp_acl_allows($role ?? 'admin', 'iplists', 'POST');
$wcodes = array();
foreach ($health as $h) { $wcodes[] = $h; }
?>

<div>
	<h1 class="gp-page-title"><?= gp_e(gp_t('ipl_title')) ?></h1>
	<p class="gp-page-sub"><?= gp_e(gp_t('ipl_sub')) ?></p>
</div>

<?php if ($state['state'] === 'invalid'): ?><div class="gp-note gp-note-strong" role="alert"><?= gp_e(gp_t('ipl_file_invalid')) ?></div><?php endif; ?>
<?php foreach ($wcodes as $h): ?>
<div class="gp-note gp-note-strong" role="alert"><?= gp_e(gp_t('al_iplist_' . $h[0])) ?><?= $h[1] !== '' ? ': ' . gp_e((string)$h[1]) : '' ?></div>
<?php endforeach; ?>
<?php foreach ($warnings as $w): ?>
<div class="gp-note gp-note-strong" role="alert"><strong><?= gp_e(gp_t('ipl_w_' . $w[0])) ?></strong><?= $w[1] !== '' ? ' <span class="gp-mono gp-ltr">' . gp_e($w[1]) . '</span>' : '' ?></div>
<?php endforeach; ?>
<div class="gp-note"><?= gp_e(gp_t('ipl_precedence')) ?></div>

<?php
$it = array('lists' => gp_t('ipl_tab_lists'), 'editor' => gp_t('ipl_tab_editor'), 'entries' => gp_t('ipl_tab_entries'), 'feeds' => gp_t('ipl_tab_feeds'), 'tester' => gp_t('ipl_tab_tester'), 'compile' => gp_t('ipl_tab_compile'));
// A clean preview opens the editor without an error badge (-1: open, no count; ui-audit UX-15).
$ipl_problems = count($errors) + ($report ? (int)$report['invalid_n'] + (int)$report['refused_n'] : 0);
gp_tabs_begin('ipl', $it, $sv ? array('editor' => $ipl_problems > 0 ? $ipl_problems : -1) : (!empty($feed_save) && !$feed_save['ok'] ? array('feeds' => max(1, count($feed_save['errors']))) : (isset($entry_keep) && $entry_keep !== null ? array('entries' => 1) : array())));
gp_tab_begin('ipl', 'lists', $it['lists']);
?>
<div class="gp-card">
	<div class="gp-card-title"><?= gp_e(gp_t('ipl_list')) ?> <span class="gp-card-sub"><?= gp_num(count($visible)) ?> / <?= gp_num(count($all)) ?></span></div>
	<?php
	$lflt = array('name' => array('ipl_f_name', 'has', array(), 'ipl_filter_name'), 'type' => array('ipl_f_type', 'is', array('allow', 'block'), 'ipl_type'),
		'mode' => array('ipl_f_mode', 'is', array('enforce', 'monitor'), 'ipl_mode'), 'status' => array('ipl_f_status', 'is', array('enabled', 'disabled'), 'ipl_enabled'));
	$lchips = gp_filter_chips($filter, array_map(function ($d) { return gp_t($d[0]); }, $lflt),
		array_map(function ($d) { return $d[1] === 'has' ? 'text' : 'choice'; }, $lflt),
		function ($q) { return 'index.php?' . http_build_query(array_merge(array('r' => 'iplists'), $q)); });
	?>
	<form method="get" action="index.php" class="gp-form">
		<input type="hidden" name="r" value="iplists">
		<div class="gp-filters gp-filters-3">
			<?php foreach ($lflt as $fk => $fd): $fv = isset($filter[$fk]) ? $filter[$fk] : null; ?>
			<div class="gp-field">
				<label class="gp-label" for="lf-<?= gp_e($fk) ?>"><?= gp_e(gp_t($fd[0])) ?><?= gp_tip($fd[3]) ?></label>
				<div class="gp-fgroup">
					<?= gp_filter_op_select($fk, $fv, $fd[1]) ?>
					<?= gp_multi_input('lf-' . $fk, $fk, gp_filter_text($fv), (array)$fd[2]) ?>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
		<div class="gp-row-head">
			<button class="gp-btn gp-btn-ghost" type="submit"><?= gp_e(gp_t('filter')) ?></button>
			<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists"><?= gp_e(gp_t('reset')) ?></a>
			<?php if ($can_edit): ?>
			<a class="gp-btn gp-btn-danger" href="index.php?r=iplists&amp;new=1&amp;type=block#ipl-editor"><?= gp_e(gp_t('ipl_new_block')) ?></a>
			<a class="gp-btn gp-btn-info" href="index.php?r=iplists&amp;new=1&amp;type=allow#ipl-editor"><?= gp_e(gp_t('ipl_new_allow')) ?></a>
			<?php endif; ?>
		</div>
		<?= gp_filter_chips_html($lchips) ?>
	</form>
	<?= gp_msg('ipl-lists') ?>
	<?php if ($pending): ?><div class="gp-note"><?= gp_e(gp_t('ipl_pending')) ?></div><?php endif; ?>
	<?php if (!$visible): ?>
		<p class="gp-help"><?= gp_e(gp_t($all ? 'no_results' : 'ipl_empty')) ?></p>
	<?php else: ?>
	<div class="gp-table-wrap">
	<table class="gp-table">
		<thead><tr>
			<th><?= gp_e(gp_t('ipl_f_name')) ?></th><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('ipl_f_mode')) ?></th>
			<th><?= gp_e(gp_t('ipl_f_status')) ?></th><th><?= gp_e(gp_t('ipl_c_entries')) ?></th><th><?= gp_e(gp_t('ipl_c_addr')) ?></th>
			<th><?= gp_e(gp_t('rules_c_hits')) ?></th><th><?= gp_e(gp_t('rules_c_last')) ?></th><th></th>
		</tr></thead>
		<tbody>
		<?php foreach ($visible as $r):
			$c = $r['stat']; $h = $r['hit'];
			$post = function ($do, $label, $extra = '', $confirm = '') use ($r) {
				return '<form method="post" action="index.php?r=iplists" style="display:inline"' . ($confirm !== '' ? ' data-confirm="' . gp_e($confirm) . '"' : '') . '>'
					. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="id" value="' . gp_e($r['id']) . '">' . $extra
					. '<button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="do" value="' . gp_e($do) . '">' . gp_e($label) . '</button></form>';
			};
		?>
		<tr>
			<td><strong><?= gp_e($r['name']) ?></strong><br><code class="gp-mono"><?= gp_e($r['id']) ?></code><?= $r['note'] !== '' ? '<br><span class="gp-help">' . gp_e($r['note']) . '</span>' : '' ?></td>
			<td><span class="gp-badge <?= gp_e(gp_ipl_badge_class($r['type'])) ?>"><?= gp_e(gp_t('ipl_type_' . $r['type'])) ?></span></td>
			<td><span class="gp-badge <?= $r['mode'] === 'enforce' ? 'gp-badge-on' : 'gp-badge-warn' ?>" data-mode-pill="<?= gp_e($r['mode']) ?>"><?= gp_e(gp_t('rules_mode_' . $r['mode'])) ?></span></td>
			<td><span class="gp-badge <?= $r['enabled'] ? 'gp-badge-on' : 'gp-badge-off' ?>"><?= gp_e(gp_t($r['enabled'] ? 'on' : 'off')) ?></span></td>
			<td class="gp-mono"><?= $c ? gp_e(gp_num((int)$c['entries'])) . ($c['invalid'] ? ' <span class="gp-badge gp-badge-warn">' . gp_e(gp_num((int)$c['invalid'])) . ' ' . gp_e(gp_t('ipl_invalid_short')) . '</span>' : '') : '—' ?></td>
			<td class="gp-mono"><?= $c ? gp_e(gp_num((int)$c['addresses'])) . ($c['v6'] ? ' + ' . gp_e(gp_num((int)$c['v6'])) . ' IPv6' : '') : '—' ?></td>
			<td class="gp-mono"><?= $h ? gp_e(gp_num((int)($h['h24'] ?? 0)) . ' / ' . gp_num((int)($h['d7'] ?? 0))) : '—' ?></td>
			<td class="gp-mono"><?= !empty($h['last']) ? gp_e(gp_age((int)$h['last'])) . ' ' . gp_e(gp_t('ago')) : '—' ?></td>
			<td>
				<a class="gp-btn gp-btn-ghost gp-btn-sm" href="index.php?r=iplists&amp;edit=<?= gp_u($r['id']) ?>#ipl-editor"><?= gp_e(gp_t($can_edit ? 'rules_edit' : 'rules_view')) ?></a>
				<a class="gp-btn gp-btn-ghost gp-btn-sm" href="index.php?r=iplists&amp;list=<?= gp_u($r['id']) ?>#ipl-entries"><?= gp_e(gp_t('ipl_entries')) ?></a>
				<a class="gp-btn gp-btn-ghost gp-btn-sm" href="index.php?r=iplists&amp;export=<?= gp_u($r['id']) ?>"><?= gp_e(gp_t('ipl_export')) ?></a>
				<?= $post('set', gp_t($r['enabled'] ? 'rules_disable' : 'rules_enable'), '<input type="hidden" name="enabled" value="' . ($r['enabled'] ? '0' : '1') . '">') ?>
				<?= $post('set', gp_t($r['mode'] === 'enforce' ? 'ipl_to_monitor' : 'ipl_to_enforce'), '<input type="hidden" name="mode" value="' . ($r['mode'] === 'enforce' ? 'monitor' : 'enforce') . '">') ?>
				<?= $post('delete', gp_t('rules_delete'), '', gp_t('ipl_delete_confirm')) ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php endif; ?>
</div>

<?php gp_tab_end(); gp_tab_begin('ipl', 'editor', $it['editor']); ?>
<?php if ($form === null): ?>
<div class="gp-card"><p class="gp-help"><?= gp_e(gp_t('ipl_editor_none')) ?></p>
	<?php if ($can_edit): ?>
	<a class="gp-btn gp-btn-danger" href="index.php?r=iplists&amp;new=1&amp;type=block#ipl-editor"><?= gp_e(gp_t('ipl_new_block')) ?></a>
	<a class="gp-btn gp-btn-info" href="index.php?r=iplists&amp;new=1&amp;type=allow#ipl-editor"><?= gp_e(gp_t('ipl_new_allow')) ?></a>
	<?php endif; ?></div>
<?php else: ?>
<form method="post" action="index.php?r=iplists" enctype="multipart/form-data" class="gp-card gp-form" data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="id" value="<?= gp_e((string)$form['id']) ?>">
	<?php if ($form['id'] !== '' && !empty($form['base_version'])): ?><input type="hidden" name="base_version" value="<?= gp_e((string)$form['base_version']) ?>"><?php endif; ?>
	<?php if ($sv && $sv['pending'] !== ''): ?><input type="hidden" name="pending" value="<?= gp_e($sv['pending']) ?>"><?php endif; ?>
	<div class="gp-card-title"><?= gp_e(gp_t($form['id'] === '' ? 'ipl_new' : 'ipl_edit')) ?></div>
	<?php if ($report && ($report['invalid_n'] || $report['refused_n'])): // only when a line was not accepted (a clean preview has nothing to skip) ?>
	<div class="gp-note gp-note-strong" role="alert" data-ipl="not-accepted">
		<strong><?= gp_e(gp_t('ipl_confirm_title')) ?></strong>
		<?php if ($report['invalid_n']): ?>
		<p><?= gp_e(gp_t('ipl_bad_lines')) ?> (<?= gp_num($report['invalid_n']) ?>):</p>
		<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th></tr></thead><tbody>
			<?php foreach ($report['invalid'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<?php if ($report['refused_n']): ?>
		<p><?= gp_e(gp_t('ipl_refused_lines')) ?> (<?= gp_num($report['refused_n']) ?>):</p>
		<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_why')) ?></th></tr></thead><tbody>
			<?php foreach ($report['refused'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td><td><?= gp_e(gp_t('ipl_why_' . $b[2])) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<label class="gp-check"><input type="checkbox" name="accept" value="1"><span><?= gp_e(gp_t('ipl_accept')) ?></span><?= gp_tip('ipl_accept') ?></label>
	</div>
	<?php endif; ?>
	<?php if ($sv && $sv['msg'] === 'ipl_preview' && is_array($sv['diff'] ?? null)): $df = $sv['diff']; ?>
	<div class="gp-note gp-note-strong" role="status" data-ipl="preview">
		<strong><?= gp_e(gp_t('ipl_preview')) ?></strong>
		<p data-ipl="diff-counts"><span class="gp-badge gp-badge-on"><?= gp_e(gp_t('ipl_diff_added')) ?>: <?= gp_e(gp_num($df['added_n'])) ?></span>
			<span class="gp-badge gp-badge-bad"><?= gp_e(gp_t('ipl_diff_removed')) ?>: <?= gp_e(gp_num($df['removed_n'])) ?></span>
			<span class="gp-badge gp-badge-off"><?= gp_e(gp_t('ipl_diff_unchanged')) ?>: <?= gp_e(gp_num($df['unchanged'])) ?></span>
			· <?= gp_e(gp_t('ipl_diff_total')) ?>: <?= gp_e(gp_num($df['total'])) ?></p>
		<?php if (!empty($df['nothing'])): ?><p><?= gp_e(gp_t('ipl_diff_nothing')) ?></p><?php endif; ?>
		<?php if ($df['mode'] === 'replace' && (int)$df['total'] === 0 && (int)$df['removed_n'] > 0): ?>
		<p class="gp-error" role="alert" data-ipl="remove-all"><?= gp_e(sprintf(gp_t('ipl_diff_remove_all'), gp_num((int)$df['removed_n']))) ?></p>
		<?php endif; ?>
		<?php foreach (array('added' => 'ipl_diff_added', 'removed' => 'ipl_diff_removed') as $dk => $dl): if ($df[$dk]): ?>
		<p class="gp-help"><?= gp_e(gp_t($dl)) ?> (<?= gp_e(gp_num($df[$dk . '_n'])) ?>):</p>
		<pre class="gp-mono gp-ltr gp-pre" data-ipl="diff-<?= gp_e($dk) ?>"><?= gp_e(implode("\n", $df[$dk]) . ($df[$dk . '_n'] > count($df[$dk]) ? "\n…" : '')) ?></pre>
		<?php endif; endforeach; ?>
		<?php if (!empty($sv['report']['invalid_n']) || !empty($sv['report']['refused_n'])): ?>
		<p class="gp-help"><?= gp_e(gp_t('ipl_preview_skipped')) ?> (<?= gp_e(gp_num((int)$sv['report']['invalid_n'] + (int)$sv['report']['refused_n'])) ?>)</p>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<fieldset class="gp-section">
		<legend class="gp-label"><?= gp_e(gp_t('ipl_sec_details')) ?></legend>
		<div class="gp-grid-2">
			<?php $gp_fid = gp_fid(); ?><div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_name')) ?></label><?= gp_tip('ipl_name') ?></span>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input" type="text" name="name" maxlength="80" value="<?= gp_e($form['name']) ?>">
				<?php if (isset($errors['name'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_err_name')) ?></span><?php endif; ?>
			</div>
			<?php $gp_fid = gp_fid(); ?><div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_type')) ?></label><?= gp_tip('ipl_type') ?></span>
				<?php if ($form['id'] !== ''): ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input" type="text" value="<?= gp_e(gp_t('ipl_type_' . $form['type'])) ?>" disabled>
				<?php else: ?>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input" name="type">
					<option value="block"<?= $sel($form['type'], 'block') ?>><?= gp_e(gp_t('ipl_type_block')) ?></option>
					<option value="allow"<?= $sel($form['type'], 'allow') ?>><?= gp_e(gp_t('ipl_type_allow')) ?></option>
				</select>
				<?php endif; ?>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_type_' . $form['type'])) ?></span>
			</div>
			<?php $gp_fid = gp_fid(); ?><div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_mode')) ?></label><?= gp_tip('ipl_mode') ?></span>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input" name="mode">
					<option value="monitor"<?= $sel($form['mode'], 'monitor') ?>><?= gp_e(gp_t('rules_mode_monitor')) ?></option>
					<option value="enforce"<?= $sel($form['mode'], 'enforce') ?>><?= gp_e(gp_t('rules_mode_enforce')) ?></option>
				</select>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_mode')) ?></span>
			</div>
			<div class="gp-field">
				<label class="gp-check"><input type="checkbox" name="enabled" value="1"<?= !empty($form['enabled']) ? ' checked' : '' ?>><span><?= gp_e(gp_t('ipl_f_enabled')) ?></span><?= gp_tip('ipl_enabled') ?></label>
			</div>
			<?php $gp_fid = gp_fid(); ?><div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_note')) ?></label><?= gp_tip('ipl_note') ?></span>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input" type="text" name="note" maxlength="200" value="<?= gp_e($form['note']) ?>">
			</div>
		</div>
	</fieldset>
	<fieldset class="gp-section">
		<legend class="gp-label"><?= gp_e(gp_t('ipl_sec_content')) ?></legend>
		<p class="gp-help"><?= gp_e(gp_t('ipl_format_help')) ?></p>
		<?php if (!empty($form['text_big'])): ?>
		<div class="gp-note" role="status" data-ipl="big"><?= gp_e(sprintf(gp_t('ipl_big_notice'), gp_num((int)$form['text_lines']), gp_num(gp_ipl_editor_lines()))) ?>
			<a href="index.php?r=iplists&amp;export=<?= gp_u((string)$form['id']) ?>"><?= gp_e(gp_t('ipl_export')) ?></a> ·
			<a href="index.php?r=iplists&amp;list=<?= gp_u((string)$form['id']) ?>#ipl-entries"><?= gp_e(gp_t('ipl_tab_entries')) ?></a></div>
		<?php endif; ?>
		<?php if ($form['id'] !== ''): $em = (string)($form['edit_mode'] ?? 'add'); ?>
		<fieldset class="gp-field gp-radios" data-ipl="modes">
			<legend class="gp-label"><?= gp_e(gp_t('ipl_edit_mode')) ?><?= gp_tip('ipl_edit_mode') ?></legend>
			<?php foreach (array('add', 'replace', 'remove') as $mk): ?>
			<label class="gp-check"><input type="radio" name="edit_mode" value="<?= gp_e($mk) ?>"<?= $em === $mk ? ' checked' : '' ?>><span><strong><?= gp_e(gp_t('ipl_mode_' . $mk)) ?></strong> — <?= gp_e(gp_t('ipl_mode_' . $mk . '_h')) ?></span></label>
			<?php endforeach; ?>
		</fieldset>
		<?php endif; ?>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field">
			<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_text')) ?></label><?= gp_tip('ipl_text') ?></span>
			<textarea id="<?= gp_e($gp_fid) ?>" class="gp-textarea gp-ltr" name="text" rows="<?= $form['id'] !== '' && !empty($form['text']) ? 14 : 8 ?>" spellcheck="false" placeholder="203.0.113.0/24&#10;2001:db8::/32&#10;198.51.100.7"><?= gp_e((string)($form['text'] ?? '')) ?></textarea>
			<?php if ($form['id'] !== ''): ?><span class="gp-help"><?= gp_e(gp_t('ipl_h_text_edit')) ?></span><?php endif; ?>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_expires')) ?></span>
			<?php if (isset($errors['text'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_err_' . $errors['text'])) ?></span><?php endif; ?>
		</div>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field">
			<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('ipl_f_file')) ?></label><?= gp_tip('ipl_file') ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input" type="file" name="file" accept=".txt,.csv,.lst,.list">
			<span class="gp-help"><?= $limit > 0 ? gp_e(gp_t('geo_upload_limit')) . ': ' . gp_e($mb($limit)) . '. ' : '' ?><?= gp_e(gp_t('ipl_upload_sftp')) ?></span>
			<?php if (isset($errors['file'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_up_toobig')) ?></span><?php endif; ?>
		</div>
		<div class="gp-field">
			<label class="gp-check"><input type="checkbox" name="force" value="1"<?= !empty($form['force']) ? ' checked' : '' ?> data-ipl="force"><span><?= gp_e(gp_t('ipl_f_force')) ?></span><?= gp_tip('ipl_force') ?></label>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_force')) ?></span>
			<label class="gp-field" data-ipl="force-confirm">
				<span class="gp-label"><?= gp_e(gp_t('ipl_force_confirm')) ?></span>
				<input class="gp-input" type="text" name="force_confirm" value="" autocomplete="off" spellcheck="false" placeholder="<?= gp_e(gp_t('ipl_f_name')) ?>">
				<?php if (isset($errors['force'])): ?><span class="gp-error" role="alert"><?= gp_e(gp_t('ipl_force_unconfirmed')) ?></span><?php endif; ?>
			</label>
		</div>
	</fieldset>
	<?php if (!$can_edit): ?>
	<div class="gp-row-head"><p class="gp-readonly-note" data-readonly-note><?= gp_e(gp_t('readonly_note')) ?></p>
		<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists"><?= gp_e(gp_t('close')) ?></a></div>
	<?php else: ?>
	<div class="gp-row-head">
		<?php if ($form['id'] !== '' && !($sv && $sv['msg'] === 'ipl_preview')): ?>
		<button class="gp-btn gp-btn-primary" type="submit" name="do" value="preview" data-ipl="preview-btn"><?= gp_e(gp_t('ipl_btn_preview')) ?></button>
		<?php else: ?>
		<button class="gp-btn <?= $form['type'] === 'block' ? 'gp-btn-danger' : 'gp-btn-info' ?>" type="submit" name="do" value="save"><?= gp_e(gp_t($form['id'] !== '' ? 'ipl_btn_confirm' : 'save')) ?></button>
		<?php if ($form['id'] !== ''): ?><button class="gp-btn gp-btn-ghost" type="submit" name="do" value="preview"><?= gp_e(gp_t('ipl_btn_preview_again')) ?></button><?php endif; ?>
		<?php endif; ?>
		<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists"><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?php endif; ?>
	<?= gp_msg('ipl-editor') ?>
</form>
<?php endif; ?>

<?php gp_tab_end(); gp_tab_begin('ipl', 'entries', $it['entries']); ?>
<div class="gp-card gp-form">
	<div class="gp-card-title"><?= gp_e(gp_t('ipl_entries')) ?></div>
	<?php
	$eflt = array('entry' => array('ipl_c_text', 'has', array(), 'ipl_f_entry'), 'family' => array('ipl_c_family', 'is', array('v4', 'v6'), 'ipl_f_family'));
	$echips = gp_filter_chips($efilter, array_map(function ($d) { return gp_t($d[0]); }, $eflt), array('entry' => 'text', 'family' => 'choice'),
		function ($q) use ($eid) { return 'index.php?' . http_build_query(array_merge(array('r' => 'iplists', 'list' => $eid), $q)) . '#ipl-entries'; });
	?>
	<form method="get" action="index.php#ipl-entries" class="gp-form">
		<input type="hidden" name="r" value="iplists">
		<div class="gp-filters">
			<div class="gp-field">
				<label class="gp-label" for="ent-list"><?= gp_e(gp_t('ipl_f_list')) ?><?= gp_tip('ipl_f_list') ?></label>
				<select class="gp-input" id="ent-list" name="list">
					<option value="">—</option>
					<?php foreach ($all as $r): ?><option value="<?= gp_e($r['id']) ?>"<?= $sel($eid, $r['id']) ?>><?= gp_e($r['name']) ?> (<?= gp_e($r['id']) ?>)</option><?php endforeach; ?>
				</select>
			</div>
			<?php foreach ($eflt as $fk => $fd): $fv = isset($efilter[$fk]) ? $efilter[$fk] : null; ?>
			<div class="gp-field">
				<label class="gp-label" for="ef-<?= gp_e($fk) ?>"><?= gp_e(gp_t($fd[0])) ?><?= gp_tip($fd[3]) ?></label>
				<div class="gp-fgroup">
					<?= gp_filter_op_select($fk, $fv, $fd[1]) ?>
					<input class="gp-input gp-ltr" type="text" id="ef-<?= gp_e($fk) ?>" name="<?= gp_e($fk) ?>" value="<?= gp_e(gp_filter_text($fv)) ?>" spellcheck="false" autocomplete="off">
				</div>
			</div>
			<?php endforeach; ?>
		</div>
		<div class="gp-row-head"><button class="gp-btn gp-btn-ghost" type="submit"><?= gp_e(gp_t('filter')) ?></button>
			<a class="gp-btn gp-btn-ghost" href="index.php?r=iplists#ipl-entries"><?= gp_e(gp_t('reset')) ?></a></div>
		<?= gp_filter_chips_html($echips) ?>
	</form>
	<?php if ($eid === ''): ?><p class="gp-help"><?= gp_e(gp_t('ipl_entries_pick')) ?></p>
	<?php else: ?>
	<p class="gp-help"><?= gp_num($entries[1]) ?> / <?= gp_num($entries[2]) ?> <?= gp_e(gp_t('ipl_c_entries')) ?><?= $entries[3] ? ', ' . gp_num($entries[3]) . ' ' . gp_e(gp_t('ipl_invalid_short')) : '' ?>
		<?= $entries[1] > GP_IPL_SHOW_MAX ? '— ' . gp_e(gp_t('ipl_first')) . ' ' . gp_num(GP_IPL_SHOW_MAX) : '' ?></p>
	<?php $ec = ($status && isset($status['lists'][$eid]) && is_array($status['lists'][$eid])) ? $status['lists'][$eid] : array(); ?>
	<?php if ($ec && (int)($ec['expired'] ?? 0) > 0): ?>
	<div class="gp-note" role="status"><?= gp_e(str_replace('%d', (string)(int)$ec['expired'], gp_t('ipl_expired_removed'))) ?></div>
	<?php endif; ?>
	<?php if ($ec && ((int)($ec['dropped_n'] ?? 0) > 0 || (int)($ec['invalid'] ?? 0) > 0)): ?>
	<div class="gp-note gp-note-strong" role="status"><strong><?= gp_e(gp_t('ipl_dropped_title')) ?>:</strong>
		<?php foreach ((array)($ec['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?>
		<span class="gp-mono gp-ltr"><?php foreach ((array)($ec['dropped_samples'] ?? array()) as $sm): ?><br><?= gp_e((string)$sm[0]) ?> (<?= gp_e((string)$sm[1]) ?>)<?php endforeach; ?>
		<?php foreach ((array)($ec['invalid_samples'] ?? array()) as $sm): ?><br><?= gp_e(gp_t('ipl_c_line') . ' ' . (string)$sm[0] . ': ' . (string)$sm[1]) ?><?php endforeach; ?></span></div>
	<?php endif; ?>
	<?= gp_msg('ipl-entries') ?>
	<?php $own = function_exists('gp_feed_owner') && gp_feed_owner($eid) !== null; ?>
	<?php if (!$own): ?>
	<form method="post" action="index.php?r=iplists" class="gp-form" data-ipl="entry-add">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>">
		<div class="gp-fgroup">
			<input class="gp-input gp-ltr" type="text" name="entry" maxlength="100" value="<?= gp_e(isset($entry_keep) && $entry_keep !== null ? (string)$entry_keep : '') ?>" placeholder="203.0.113.7  /  203.0.113.0/24  /  2001:db8::/32" spellcheck="false" autocomplete="off" aria-label="<?= gp_e(gp_t('ipl_entry_add_label')) ?>">
			<button class="gp-btn gp-btn-primary" type="submit" name="do" value="entry_add"><?= gp_e(gp_t('ipl_entry_add')) ?></button><?= gp_tip('ipl_entry_add') ?>
		</div>
	</form>
	<?php else: ?><p class="gp-help"><?= gp_e(gp_t('ipl_feed_owned')) ?></p><?php endif; ?>
	<?php if ($entries[0]): ?>
	<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_family')) ?></th><th><?= gp_e(gp_t('ipl_c_expires')) ?></th><th></th></tr></thead><tbody>
		<?php foreach ($entries[0] as $en): ?><tr><td class="gp-mono"><?= gp_e((string)$en['line']) ?></td><td class="gp-mono gp-ltr"><?= gp_e($en['text']) ?></td><td class="gp-mono">IPv<?= gp_e((string)$en['v']) ?></td>
			<td class="gp-mono"><?php if (!empty($en['exp'])): ?><span class="gp-badge <?= (int)$en['exp'] <= time() ? 'gp-badge-warn' : 'gp-badge-off' ?>"><?= gp_e(gmdate('Y-m-d H:i', (int)$en['exp'])) ?> UTC<?= (int)$en['exp'] <= time() ? ' (' . gp_e(gp_t('ipl_expired_word')) . ')' : '' ?></span><?php else: ?>&mdash;<?php endif; ?></td>
			<td><?php if (!$own): ?><form method="post" action="index.php?r=iplists" style="display:inline" data-confirm="<?= gp_e(gp_t('ipl_entry_remove_confirm')) ?>">
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>"><input type="hidden" name="entry" value="<?= gp_e($en['text']) ?>">
				<button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="do" value="entry_remove" aria-label="<?= gp_e(gp_t('ipl_entry_remove')) ?>: <?= gp_e($en['text']) ?>"><?= gp_e(gp_t('ipl_entry_remove')) ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
	</tbody></table></div>
	<?php endif; endif; ?>
</div>

<?php gp_tab_end(); gp_tab_begin('ipl', 'feeds', $it['feeds']); require __DIR__ . '/iplists_feeds.php'; ?>

<?php gp_tab_end(); gp_tab_begin('ipl', 'tester', $it['tester']); ?>
<form method="get" action="index.php#ipl-tester" class="gp-card gp-form">
	<input type="hidden" name="r" value="iplists">
	<div class="gp-card-title"><?= gp_e(gp_t('ipl_tester')) ?></div>
	<p class="gp-help"><?= gp_e(gp_t('ipl_tester_help')) ?></p>
	<?php $gp_fid = gp_fid(); ?><div class="gp-field">
		<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('rules_test_ip')) ?></label><?= gp_tip('ipl_ip') ?></span>
		<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="text" name="ip" value="<?= gp_e($test_ip) ?>" placeholder="203.0.113.7" spellcheck="false">
	</div>
	<div class="gp-row-head"><button class="gp-btn gp-btn-primary" type="submit" name="test" value="1"><?= gp_e(gp_t('rules_test_run')) ?></button></div>
	<?php if ($test_ran && $test === null): ?>
	<div class="gp-note gp-note-strong" role="alert"><?= gp_e(gp_t('geo_bad_ip')) ?></div>
	<?php elseif ($test !== null): ?>
	<div class="gp-note" role="status">
		<div><strong><?= gp_e(gp_t('ipl_effective')) ?>:</strong> <?= gp_e(gp_t('ipl_eff_' . ($test['effective'] === '' ? 'none' : $test['effective']))) ?></div>
		<?php foreach ($test['live'] as $t => $l): ?>
		<div><?= gp_e(gp_t('ipl_live')) ?>: <span class="gp-badge <?= gp_e(gp_ipl_badge_class($t)) ?>"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span> &rarr; <code class="gp-mono"><?= gp_e($l['id']) ?></code> (<?= gp_e(gp_t($l['monitor'] ? 'rules_mode_monitor' : 'rules_mode_enforce')) ?>)</div>
		<?php endforeach; ?>
		<?php if ($test['matches']): ?>
		<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_f_name')) ?></th><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('ipl_f_status')) ?></th><th><?= gp_e(gp_t('ipl_c_entry')) ?></th></tr></thead><tbody>
			<?php foreach ($test['matches'] as $m): ?><tr><td><?= gp_e($m['name']) ?> (<code class="gp-mono"><?= gp_e($m['id']) ?></code>)</td><td><span class="gp-badge <?= gp_e(gp_ipl_badge_class($m['type'])) ?>"><?= gp_e(gp_t('ipl_type_' . $m['type'])) ?></span></td>
				<td><?= gp_e(gp_t($m['enabled'] ? 'on' : 'off')) ?> · <?= gp_e(gp_t('rules_mode_' . $m['mode'])) ?></td><td class="gp-mono gp-ltr"><?= gp_e($m['entry']) ?> (<?= gp_e(gp_t('ipl_c_line')) ?> <?= gp_e((string)$m['line']) ?>)</td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php else: ?><div><?= gp_e(gp_t('ipl_no_match')) ?></div><?php endif; ?>
	</div>
	<?php endif; ?>
</form>

<?php gp_tab_end(); gp_tab_begin('ipl', 'compile', $it['compile']); ?>
<div class="gp-card gp-form">
	<div class="gp-card-title"><?= gp_e(gp_t('ipl_compile_title')) ?></div>
	<?= gp_msg('ipl-status') ?>
	<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('geo_c_built')) ?></th><th><?= gp_e(gp_t('geo_c_v4')) ?></th><th><?= gp_e(gp_t('geo_c_v6')) ?></th><th><?= gp_e(gp_t('ipl_c_lists')) ?></th><th></th></tr></thead><tbody>
		<?php foreach (array('allow', 'block') as $t): $ti = ($status && is_array($status['types'][$t] ?? null)) ? $status['types'][$t] : null; ?>
		<tr><td><span class="gp-badge <?= gp_e(gp_ipl_badge_class($t)) ?>"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span><br><code class="gp-mono"><?= gp_e($t) ?>.bin</code></td>
			<?php if ($ti): ?><td class="gp-mono"><?= gp_e(gmdate('Y-m-d H:i', (int)$ti['built'])) ?> UTC</td><td class="gp-mono"><?= gp_e(gp_num((int)$ti['v4'])) ?></td><td class="gp-mono"><?= gp_e(gp_num((int)$ti['v6'])) ?></td>
			<td class="gp-mono gp-ltr"><?= gp_e(implode(', ', array_map('strval', (array)$ti['lists']))) ?></td>
			<?php else: ?><td colspan="4"><?= gp_e(gp_t('ipl_no_file')) ?></td><?php endif; ?>
			<td><?php if ($prev[$t]): ?>
				<form method="post" action="index.php?r=iplists" data-confirm="<?= gp_e(gp_t('geo_rb_confirm')) ?>" style="display:inline">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="type" value="<?= gp_e($t) ?>">
					<button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="do" value="rollback"><?= gp_e(gp_t('geo_rollback')) ?></button><?= gp_tip('geo_rollback') ?></form>
			<?php endif; ?></td></tr>
		<?php endforeach; ?>
	</tbody></table></div>
	<?php if ($status): ?>
	<p class="gp-help"><?= gp_e(gp_t('geo_last_compile')) ?>: <?= gp_e(gp_age((int)$status['time'])) ?> <?= gp_e(gp_t('ago')) ?> (<?= gp_e((string)($status['by'] ?? '?')) ?>)
		<span class="gp-badge <?= !empty($status['ok']) ? 'gp-badge-on' : 'gp-badge-bad' ?>"><?= gp_e(gp_t(!empty($status['ok']) ? 'geo_ok' : 'geo_failed')) ?></span></p>
	<?php foreach ((array)($status['errors'] ?? array()) as $e): ?><p class="gp-text-bad gp-ltr gp-mono"><?= gp_e((string)$e) ?></p><?php endforeach; ?>
	<?php endif; ?>
	<div class="gp-card-title"><?= gp_e(gp_t('ipl_dropped_title')) ?></div>
	<p class="gp-help"><?= gp_e(gp_t('ipl_dropped_help')) ?></p>
	<?php
	$ipl_drop_rows = array();
	foreach ($all as $r) { $c = $r['stat']; if ($c && ((int)($c['dropped_n'] ?? 0) > 0 || (int)($c['invalid'] ?? 0) > 0)) { $ipl_drop_rows[] = array($r, $c); } }
	?>
	<?php if (!$ipl_drop_rows): ?><p class="gp-help"><?= gp_e(gp_t('ipl_none_dropped')) ?></p>
	<?php else: ?>
	<div class="gp-table-wrap"><table class="gp-table"><thead><tr><th><?= gp_e(gp_t('ipl_f_name')) ?></th><th><?= gp_e(gp_t('ipl_c_dropped')) ?></th><th><?= gp_e(gp_t('ipl_invalid_short')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th></tr></thead><tbody>
		<?php foreach ($ipl_drop_rows as $dr): $r = $dr[0]; $c = $dr[1]; ?>
		<tr><td><strong><?= gp_e($r['name']) ?></strong> <code class="gp-mono"><?= gp_e($r['id']) ?></code></td>
			<td class="gp-mono"><?php foreach ((array)($c['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?></td>
			<td class="gp-mono"><?= gp_e(gp_num((int)($c['invalid'] ?? 0))) ?></td>
			<td class="gp-mono gp-ltr"><?php foreach ((array)($c['dropped_samples'] ?? array()) as $sm): ?><?= gp_e((string)$sm[0]) ?> (<?= gp_e((string)$sm[1]) ?>)<br><?php endforeach; ?>
				<?php foreach ((array)($c['invalid_samples'] ?? array()) as $sm): ?><?= gp_e(gp_t('ipl_c_line') . ' ' . (string)$sm[0] . ': ' . (string)$sm[1]) ?><br><?php endforeach; ?></td></tr>
		<?php endforeach; ?>
	</tbody></table></div>
	<?php endif; ?>
	<?= gp_msg('ipl-compile') ?>
	<form method="post" action="index.php?r=iplists">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<div class="gp-row-head">
			<button class="gp-btn gp-btn-primary" type="submit" name="do" value="compile"><?= gp_e(gp_t('ipl_compile_now')) ?></button><?= gp_tip('ipl_compile') ?>
			<label class="gp-check"><input type="checkbox" name="job" value="1"><span><?= gp_e(gp_t('ipl_compile_job')) ?></span><?= gp_tip('ipl_compile_job') ?></label>
		</div>
	</form>
	<p class="gp-help"><?= gp_e(gp_t('ipl_compile_help')) ?></p>
	<?php if ($jobs): ?>
	<div class="gp-help"><?= gp_e(gp_t('geo_jobs')) ?>:
		<?php foreach ($jobs as $j): ?><span class="gp-badge gp-badge-off gp-ltr"><?= gp_e((string)($j['status'] ?? '?')) ?></span> <span class="gp-mono"><?= gp_e(gp_age((float)($j['requested_at'] ?? 0))) ?> <?= gp_e(gp_t('ago')) ?></span> <?php endforeach; ?>
		<a href="index.php?r=jobs"><?= gp_e(gp_t('nav_jobs')) ?></a></div>
	<?php endif; ?>
</div>
<?php gp_tab_end(); gp_tabs_end(); ?>
