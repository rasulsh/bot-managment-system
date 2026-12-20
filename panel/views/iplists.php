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

<?php
// NAV-4 / NAV-5: editing a list, its entries or an auto-updated list is a sub-page: a breadcrumb and an h1 that names the object, and the
// server opens the matching tab (data-open), so a link with ?edit= / ?new= / ?list= / ?edit_feed= / ?new_feed= lands on it.
$ipl_feed = is_array($feed_edit ?? null) ? $feed_edit : null;
$ipl_list_name = function ($id) use ($all) { foreach ($all as $r) { if ($r['id'] === $id) { return (string)$r['name']; } } return (string)$id; };
$ipl_obj = ''; $ipl_open = '';
if ($form !== null) {
	$ipl_obj = $form['id'] === '' ? gp_t('ipl_new_' . ($form['type'] === 'allow' ? 'allow' : 'block')) : sprintf(gp_t($can_edit ? 'ipl_edit_title' : 'ipl_view_title'), (string)$form['name'] !== '' ? (string)$form['name'] : (string)$form['id']);
	$ipl_open = 'editor';
} elseif ($ipl_feed !== null) {
	$ipl_obj = ($ipl_feed['id'] === '' || empty($ipl_feed['created_at'])) ? gp_t('feed_new') : sprintf(gp_t('feed_edit_title'), (string)$ipl_feed['name']);
	$ipl_open = 'feeds';
} elseif ($eid !== '') {
	$ipl_obj = sprintf(gp_t('ipl_entries_title'), $ipl_list_name($eid));
	$ipl_open = 'entries';
}
echo $ipl_obj !== ''
	? gp_page_header($ipl_obj, array('crumbs' => array(array(gp_t('ipl_title'), 'index.php?r=iplists'), array($ipl_obj, '')), 'sub' => gp_t('ipl_sub'), 'about' => gp_t('ipl_precedence')))
	: gp_page_header(gp_t('ipl_title'), array('sub' => gp_t('ipl_sub'), 'about' => gp_t('ipl_precedence')));
?>

<?php if ($state['state'] === 'invalid'): ?><div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('ipl_file_invalid')) ?></div><?php endif; ?>
<?php foreach ($wcodes as $h): ?>
<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('al_iplist_' . $h[0])) ?><?= $h[1] !== '' ? ': ' . gp_e((string)$h[1]) : '' ?></div>
<?php endforeach; ?>
<?php foreach ($warnings as $w): ?>
<div class="gp-note gp-note-strong alert alert-warning" role="alert"><strong><?= gp_e(gp_t('ipl_w_' . $w[0])) ?></strong><?= $w[1] !== '' ? ' <span class="gp-mono gp-ltr">' . gp_e($w[1]) . '</span>' : '' ?></div>
<?php endforeach; ?>

<?php
$it = array('lists' => gp_t('ipl_tab_lists'), 'editor' => gp_t('ipl_tab_editor'), 'entries' => gp_t('ipl_tab_entries'), 'feeds' => gp_t('ipl_tab_feeds'), 'tester' => gp_t('ipl_tab_tester'), 'compile' => gp_t('ipl_tab_compile'));
// A clean preview opens the editor without an error badge (-1: open, no count; ui-audit UX-15).
$ipl_problems = count($errors) + ($report ? (int)$report['invalid_n'] + (int)$report['refused_n'] : 0);
$ipl_errs = $sv ? array('editor' => $ipl_problems > 0 ? $ipl_problems : -1) : (!empty($feed_save) && !$feed_save['ok'] ? array('feeds' => max(1, count($feed_save['errors']))) : (isset($entry_keep) && $entry_keep !== null ? array('entries' => 1) : array()));
if (!$ipl_errs && $ipl_open !== '') { $ipl_errs = array($ipl_open => -1); }        // NAV-4: the sub-page's tab, no error badge
gp_tabs_begin('ipl', $it, $ipl_errs);
gp_tab_begin('ipl', 'lists', $it['lists']);
?>
<?php
// D7 (2026.11.54): ?sort= on the Lists table. The counters come from the compiled status and the hit counts; a list without them sorts last.
$ipl_sort = gp_sort_get(array('name', 'type', 'mode', 'status', 'entries', 'addresses', 'hits', 'last'));
$visible = gp_sort_rows($visible, array(
	'name' => function ($r) { return (string)$r['name']; }, 'type' => function ($r) { return gp_t('ipl_type_' . $r['type']); },
	'mode' => function ($r) { return gp_t('rules_mode_' . $r['mode']); }, 'status' => function ($r) { return $r['enabled'] ? 1 : 0; },
	'entries' => function ($r) { return $r['stat'] ? (int)$r['stat']['entries'] : null; },
	'addresses' => function ($r) { return $r['stat'] ? (int)$r['stat']['addresses'] : null; },
	'hits' => function ($r) { return $r['hit'] ? (int)($r['hit']['h24'] ?? 0) : null; },
	'last' => function ($r) { return !empty($r['hit']['last']) ? (int)$r['hit']['last'] : null; }), $ipl_sort);
?>
<?php ob_start(); if ($can_edit): ?>
			<?= gp_button(gp_t('ipl_new_block'), 'secondary', array('href' => 'index.php?r=iplists&new=1&type=block#ipl-editor')) ?>
			<?= gp_button(gp_t('ipl_new_allow'), 'secondary', array('href' => 'index.php?r=iplists&new=1&type=allow#ipl-editor')) ?>
<?php endif; $ipl_tools = ob_get_clean(); ?>
<?php // FL-12: the Status words are the table's own (On / Off); the values in the URL stay enabled / disabled. ?>
<?= gp_filter_form_html('iplists', array(
	'name' => array('ipl_f_name', 'has', array(), 'ipl_filter_name'),
	'type' => array('ipl_f_type', 'is', array('allow' => gp_t('ipl_type_allow'), 'block' => gp_t('ipl_type_block')), 'ipl_type', 'select'),
	'mode' => array('ipl_f_mode', 'is', array('enforce' => gp_t('rules_mode_enforce'), 'monitor' => gp_t('rules_mode_monitor')), 'ipl_mode', 'select'),
	'status' => array('ipl_f_status', 'is', array('enabled' => gp_t('on'), 'disabled' => gp_t('off')), 'ipl_enabled', 'select')),
	$filter, gp_sort_hidden($ipl_sort), array(), array('tools' => $ipl_tools, 'id' => 'fbar-ipl-lists')) ?>
<div class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('ipl_list')) ?> <span class="gp-card-sub"><?= gp_num(count($visible)) ?> / <?= gp_num(count($all)) ?></span></div></div>
	<div class="card-body">
	<?= gp_msg('ipl-lists') ?>
	<?php if ($pending): ?><div class="gp-note alert alert-secondary"><?= gp_e(gp_t('ipl_pending')) ?></div><?php endif; ?>
	<?php if (!$visible): ?>
		<p class="gp-help" data-ipl="lists-empty"><?= gp_e(gp_t(!$all ? 'ipl_empty' : ($filter ? 'flt_no_match' : 'no_results'))) ?></p>
	<?php else: ?>
	<?php $so = function ($k, $label_key, $o = array()) use ($ipl_sort) { return gp_sort_th(gp_e(gp_t($label_key)), $k, 'iplists', $ipl_sort, array_merge(array('keep' => array('name', 'type', 'mode', 'status'), 'anchor' => '#ipl-lists'), $o)); }; ?>
	<div class="gp-table-wrap table-responsive">
	<table class="gp-table table table-hover align-middle" data-ipl="lists-table">
		<thead class="table-light"><tr data-sort-label="<?= gp_e(gp_t('rules_sort') . ':') ?>">
			<?= $so('name', 'ipl_f_name') ?><?= $so('type', 'ipl_f_type') ?><?= $so('mode', 'ipl_f_mode') ?>
			<?= $so('status', 'ipl_f_status') ?><?= $so('entries', 'ipl_c_entries', array('class' => 'gp-num', 'first_desc' => true)) ?><?= $so('addresses', 'ipl_c_addr', array('class' => 'gp-num', 'first_desc' => true)) ?>
			<?= $so('hits', 'rules_c_hits', array('class' => 'gp-num', 'first_desc' => true)) ?><?= $so('last', 'rules_c_last', array('first_desc' => true)) ?><th scope="col"><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th>
		</tr></thead>
		<tbody>
		<?php foreach ($visible as $r):
			$c = $r['stat']; $h = $r['hit'];
			// TB-10 (2026.11.54): every row button is named for its list ("Delete: Hosting ranges"), not only "Delete".
			$post = function ($do, $label, $extra = '', $confirm = '', $cls = 'gp-btn-ghost btn-outline-secondary') use ($r) {
				return '<form method="post" action="index.php?r=iplists" style="display:inline"' . ($confirm !== '' ? ' data-confirm="' . gp_e($confirm) . '"' : '') . '>'
					. '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '"><input type="hidden" name="id" value="' . gp_e($r['id']) . '">' . $extra
					. '<button class="gp-btn ' . $cls . ' gp-btn-sm btn-sm btn" type="submit" name="do" value="' . gp_e($do) . '" aria-label="' . gp_e($label . ': ' . $r['name']) . '">' . gp_e($label) . '</button></form>';
			};
		?>
		<tr>
			<td data-label="<?= gp_e(gp_t('ipl_f_name')) ?>"><strong dir="auto"><?= gp_e($r['name']) ?></strong><br><code class="gp-mono"><?= gp_e($r['id']) ?></code><?= $r['note'] !== '' ? '<br><span class="gp-help" dir="auto">' . gp_e($r['note']) . '</span>' : '' ?></td>
			<td data-label="<?= gp_e(gp_t('ipl_f_type')) ?>"><span class="gp-badge <?= gp_e(gp_ipl_badge_class($r['type'])) ?> badge"><?= gp_e(gp_t('ipl_type_' . $r['type'])) ?></span></td>
			<td data-label="<?= gp_e(gp_t('ipl_f_mode')) ?>"><span class="gp-badge <?= $r['mode'] === 'enforce' ? 'gp-badge-on' : 'gp-badge-warn' ?> badge" data-mode-pill="<?= gp_e($r['mode']) ?>"><?= gp_e(gp_t('rules_mode_' . $r['mode'])) ?></span></td>
			<td data-label="<?= gp_e(gp_t('ipl_f_status')) ?>"><span class="gp-badge <?= $r['enabled'] ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e(gp_t($r['enabled'] ? 'on' : 'off')) ?></span></td>
			<td class="gp-mono gp-num" data-label="<?= gp_e(gp_t('ipl_c_entries')) ?>"><?= $c ? gp_e(gp_num((int)$c['entries'])) . ($c['invalid'] ? ' <span class="gp-badge gp-badge-warn badge">' . gp_e(gp_num((int)$c['invalid'])) . ' ' . gp_e(gp_t('ipl_invalid_short')) . '</span>' : '') : '—' ?></td>
			<td class="gp-mono gp-num" data-label="<?= gp_e(gp_t('ipl_c_addr')) ?>"><?= $c ? gp_e(gp_num((int)$c['addresses'])) . ($c['v6'] ? ' + ' . gp_e(gp_num((int)$c['v6'])) . ' IPv6' : '') : '—' ?></td>
			<td class="gp-mono gp-num" data-label="<?= gp_e(gp_t('rules_c_hits')) ?>"><?= $h ? gp_e(gp_num((int)($h['h24'] ?? 0)) . ' / ' . gp_num((int)($h['d7'] ?? 0))) : '—' ?></td>
			<td class="gp-mono" data-label="<?= gp_e(gp_t('rules_c_last')) ?>"><?= !empty($h['last']) ? gp_e(gp_age((int)$h['last'])) . ' ' . gp_e(gp_t('ago')) : '—' ?></td>
			<td class="gp-td-act gp-td-act-wrap">
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;edit=<?= gp_u($r['id']) ?>#ipl-editor" aria-label="<?= gp_e(gp_t($can_edit ? 'rules_edit' : 'rules_view') . ': ' . $r['name']) ?>"><?= gp_e(gp_t($can_edit ? 'rules_edit' : 'rules_view')) ?></a>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;list=<?= gp_u($r['id']) ?>#ipl-entries" aria-label="<?= gp_e(gp_t('ipl_entries') . ': ' . $r['name']) ?>"><?= gp_e(gp_t('ipl_entries')) ?></a>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=iplists&amp;export=<?= gp_u($r['id']) ?>" aria-label="<?= gp_e(gp_t('ipl_export') . ': ' . $r['name']) ?>"><?= gp_e(gp_t('ipl_export')) ?></a>
				<?= $post('set', gp_t($r['enabled'] ? 'rules_disable' : 'rules_enable'), '<input type="hidden" name="enabled" value="' . ($r['enabled'] ? '0' : '1') . '">') ?>
				<?= $post('set', gp_t($r['mode'] === 'enforce' ? 'ipl_to_monitor' : 'ipl_to_enforce'), '<input type="hidden" name="mode" value="' . ($r['mode'] === 'enforce' ? 'monitor' : 'enforce') . '">') ?>
				<?= $post('delete', gp_t('rules_delete'), '', gp_t('ipl_delete_confirm'), 'gp-btn-danger btn-danger') ?>
			</td>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php endif; ?>
	</div>
</div>

<?php gp_tab_end(); gp_tab_begin('ipl', 'editor', $it['editor']); ?>
<?php if ($form === null): ?>
<div class="gp-card card card-body"><p class="gp-help"><?= gp_e(gp_t('ipl_editor_none')) ?></p>
	<?php if ($can_edit): ?>
	<?= gp_button(gp_t('ipl_new_block'), 'secondary', array('href' => 'index.php?r=iplists&new=1&type=block#ipl-editor')) ?>
	<?= gp_button(gp_t('ipl_new_allow'), 'secondary', array('href' => 'index.php?r=iplists&new=1&type=allow#ipl-editor')) ?>
	<?php endif; ?></div>
<?php else: ?>
<form method="post" action="index.php?r=iplists" enctype="multipart/form-data" class="gp-card gp-form card" data-gp-form>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="id" value="<?= gp_e((string)$form['id']) ?>">
	<?php if ($form['id'] !== '' && !empty($form['base_version'])): ?><input type="hidden" name="base_version" value="<?= gp_e((string)$form['base_version']) ?>"><?php endif; ?>
	<?php if ($sv && $sv['pending'] !== ''): ?><input type="hidden" name="pending" value="<?= gp_e($sv['pending']) ?>"><?php endif; ?>
	<div class="card-header"><h2 class="gp-card-title card-title"><?= gp_e($ipl_obj) ?><?= $form['id'] !== '' ? ' <span class="gp-tech">' . gp_e((string)$form['id']) . '</span>' : '' ?></h2></div>
	<div class="card-body">
	<?php if ($report && ($report['invalid_n'] || $report['refused_n'])): // only when a line was not accepted (a clean preview has nothing to skip) ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-ipl="not-accepted">
		<strong><?= gp_e(gp_t('ipl_confirm_title')) ?></strong>
		<?php if ($report['invalid_n']): ?>
		<p><?= gp_e(gp_t('ipl_bad_lines')) ?> (<?= gp_num($report['invalid_n']) ?>):</p>
		<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th></tr></thead><tbody>
			<?php foreach ($report['invalid'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<?php if ($report['refused_n']): ?>
		<p><?= gp_e(gp_t('ipl_refused_lines')) ?> (<?= gp_num($report['refused_n']) ?>):</p>
		<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_why')) ?></th></tr></thead><tbody>
			<?php foreach ($report['refused'] as $b): ?><tr><td class="gp-mono"><?= gp_e((string)$b[0]) ?></td><td class="gp-mono gp-ltr"><?= gp_e($b[1]) ?></td><td><?= gp_e(gp_t('ipl_why_' . $b[2])) ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php endif; ?>
		<label class="gp-check"><input class="form-check-input" type="checkbox" name="accept" value="1"><span><?= gp_e(gp_t('ipl_accept')) ?></span><?= gp_tip('ipl_accept') ?></label>
	</div>
	<?php endif; ?>
	<?php if ($sv && $sv['msg'] === 'ipl_preview' && is_array($sv['diff'] ?? null)): $df = $sv['diff']; ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="status" data-ipl="preview">
		<strong><?= gp_e(gp_t('ipl_preview')) ?></strong>
		<p data-ipl="diff-counts"><span class="gp-badge gp-badge-on badge"><?= gp_e(gp_t('ipl_diff_added')) ?>: <?= gp_e(gp_num($df['added_n'])) ?></span>
			<span class="gp-badge gp-badge-bad badge"><?= gp_e(gp_t('ipl_diff_removed')) ?>: <?= gp_e(gp_num($df['removed_n'])) ?></span>
			<span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('ipl_diff_unchanged')) ?>: <?= gp_e(gp_num($df['unchanged'])) ?></span>
			· <?= gp_e(gp_t('ipl_diff_total')) ?>: <?= gp_e(gp_num($df['total'])) ?></p>
		<?php if (!empty($df['nothing'])): ?><p><?= gp_e(gp_t('ipl_diff_nothing')) ?></p><?php endif; ?>
		<?php if ($df['mode'] === 'replace' && (int)$df['total'] === 0 && (int)$df['removed_n'] > 0): ?>
		<p class="gp-error invalid-feedback d-block" role="alert" data-ipl="remove-all"><?= gp_e(sprintf(gp_t('ipl_diff_remove_all'), gp_num((int)$df['removed_n']))) ?></p>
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
		<legend class="gp-label form-label"><?= gp_e(gp_t('ipl_sec_details')) ?></legend>
		<div class="gp-grid-2">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="name" maxlength="80" dir="auto" value="<?= gp_e($form['name']) ?>">
				<?php if (isset($errors['name'])): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e(gp_t('ipl_err_name')) ?></span><?php endif; ?>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_name'), $gp_ctl, array('tip' => 'ipl_name')) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<?php if ($form['id'] !== ''): ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" value="<?= gp_e(gp_t('ipl_type_' . $form['type'])) ?>" disabled>
				<?php else: ?>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="type">
					<option value="block"<?= $sel($form['type'], 'block') ?>><?= gp_e(gp_t('ipl_type_block')) ?></option>
					<option value="allow"<?= $sel($form['type'], 'allow') ?>><?= gp_e(gp_t('ipl_type_allow')) ?></option>
				</select>
				<?php endif; ?>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_type_' . $form['type'])) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_type'), $gp_ctl, array('tip' => 'ipl_type')) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<select id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" name="mode">
					<option value="monitor"<?= $sel($form['mode'], 'monitor') ?>><?= gp_e(gp_t('rules_mode_monitor')) ?></option>
					<option value="enforce"<?= $sel($form['mode'], 'enforce') ?>><?= gp_e(gp_t('rules_mode_enforce')) ?></option>
				</select>
				<span class="gp-help"><?= gp_e(gp_t('ipl_h_mode')) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_mode'), $gp_ctl, array('tip' => 'ipl_mode')) ?>
			<div class="gp-field">
				<label class="gp-check"><input class="form-check-input" type="checkbox" name="enabled" value="1"<?= !empty($form['enabled']) ? ' checked' : '' ?>><span><?= gp_e(gp_t('ipl_f_enabled')) ?></span><?= gp_tip('ipl_enabled') ?></label>
			</div>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="note" maxlength="200" dir="auto" value="<?= gp_e($form['note']) ?>">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_note'), $gp_ctl, array('tip' => 'ipl_note')) ?>
		</div>
	</fieldset>
	<fieldset class="gp-section">
		<legend class="gp-label form-label"><?= gp_e(gp_t('ipl_sec_content')) ?></legend>
		<p class="gp-help"><?= gp_e(gp_t('ipl_format_help')) ?></p>
		<?php if (!empty($form['text_big'])): ?>
		<div class="gp-note alert alert-secondary" role="status" data-ipl="big"><?= gp_e(sprintf(gp_t('ipl_big_notice'), gp_num((int)$form['text_lines']), gp_num(gp_ipl_editor_lines()))) ?>
			<a href="index.php?r=iplists&amp;export=<?= gp_u((string)$form['id']) ?>"><?= gp_e(gp_t('ipl_export')) ?></a> ·
			<a href="index.php?r=iplists&amp;list=<?= gp_u((string)$form['id']) ?>#ipl-entries"><?= gp_e(gp_t('ipl_tab_entries')) ?></a></div>
		<?php endif; ?>
		<?php if ($form['id'] !== ''): $em = (string)($form['edit_mode'] ?? 'add'); ?>
		<fieldset class="gp-field gp-radios" data-ipl="modes">
			<legend class="gp-label form-label"><?= gp_e(gp_t('ipl_edit_mode')) ?><?= gp_tip('ipl_edit_mode') ?></legend>
			<?php foreach (array('add', 'replace', 'remove') as $mk): ?>
			<label class="gp-check"><input class="form-check-input" type="radio" name="edit_mode" value="<?= gp_e($mk) ?>"<?= $em === $mk ? ' checked' : '' ?>><span><strong><?= gp_e(gp_t('ipl_mode_' . $mk)) ?></strong> — <?= gp_e(gp_t('ipl_mode_' . $mk . '_h')) ?></span></label>
			<?php endforeach; ?>
		</fieldset>
		<?php endif; ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<textarea id="<?= gp_e($gp_fid) ?>" class="gp-textarea gp-ltr form-control" name="text" rows="<?= $form['id'] !== '' && !empty($form['text']) ? 14 : 8 ?>" spellcheck="false" placeholder="203.0.113.0/24&#10;2001:db8::/32&#10;198.51.100.7"><?= gp_e((string)($form['text'] ?? '')) ?></textarea>
			<?php if ($form['id'] !== ''): ?><span class="gp-help"><?= gp_e(gp_t('ipl_h_text_edit')) ?></span><?php endif; ?>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_expires')) ?></span>
			<?php if (isset($errors['text'])): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e(gp_t('ipl_err_' . $errors['text'])) ?></span><?php endif; ?>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_text'), $gp_ctl, array('tip' => 'ipl_text')) ?>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="file" name="file" accept=".txt,.csv,.lst,.list">
			<span class="gp-help"><?= $limit > 0 ? gp_e(gp_t('geo_upload_limit')) . ': ' . gp_e($mb($limit)) . '. ' : '' ?><?= gp_e(gp_t('ipl_upload_sftp')) ?></span>
			<?php if (isset($errors['file'])): ?><span class="gp-error invalid-feedback d-block" role="alert"><?= gp_e(gp_t('ipl_up_toobig')) ?></span><?php endif; ?>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ipl_f_file'), $gp_ctl, array('tip' => 'ipl_file')) ?>
		<div class="gp-field">
			<label class="gp-check"><input class="form-check-input" type="checkbox" name="force" value="1"<?= !empty($form['force']) ? ' checked' : '' ?> data-ipl="force"><span><?= gp_e(gp_t('ipl_f_force')) ?></span><?= gp_tip('ipl_force') ?></label>
			<span class="gp-help"><?= gp_e(gp_t('ipl_h_force')) ?></span>
			<?php $gp_fid = gp_fid(); ?>
			<?= gp_field($gp_fid, gp_t('ipl_force_confirm'), '<input id="' . gp_e($gp_fid) . '" class="gp-input form-control" type="text" name="force_confirm" value="" autocomplete="off" spellcheck="false" placeholder="' . gp_e(gp_t('ipl_f_name')) . '">',
				array('class' => 'gp-ipl-force-confirm', 'error' => isset($errors['force']) ? gp_t('ipl_force_unconfirmed') : '')) ?>
		</div>
	</fieldset>
	<?php if (!$can_edit): ?>
	<div class="gp-row-head"><p class="gp-readonly-note" data-readonly-note><?= gp_e(gp_t('readonly_note')) ?></p>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=iplists"><?= gp_e(gp_t('close')) ?></a></div>
	<?php else: ?>
	<div class="gp-row-head">
		<?php if ($form['id'] !== '' && !($sv && $sv['msg'] === 'ipl_preview')): ?>
		<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="preview" data-ipl="preview-btn"><?= gp_e(gp_t('ipl_btn_preview')) ?></button>
		<?php else: ?>
		<?= gp_button(gp_t($form['id'] !== '' ? 'ipl_btn_confirm' : 'save'), 'primary', array('name' => 'do', 'value' => 'save')) ?>
		<?php if ($form['id'] !== ''): ?><button class="gp-btn gp-btn-ghost btn btn-outline-secondary" type="submit" name="do" value="preview"><?= gp_e(gp_t('ipl_btn_preview_again')) ?></button><?php endif; ?>
		<?php endif; ?>
		<a class="gp-btn gp-btn-ghost btn btn-outline-secondary" href="index.php?r=iplists"><?= gp_e(gp_t('cancel')) ?></a>
	</div>
	<?php endif; ?>
	<?= gp_msg('ipl-editor') ?>
	</div>
</form>
<?php endif; ?>

<?php gp_tab_end(); gp_tab_begin('ipl', 'entries', $it['entries']); ?>
<?php ob_start(); ?>
			<div class="gp-field" data-fbar-key="list">
				<span class="gp-label form-label"><label for="ent-list"><?= gp_e(gp_t('ipl_f_list')) ?></label><?= gp_tip('ipl_f_list') ?></span>
				<select class="gp-input form-select" id="ent-list" name="list">
					<option value="">—</option>
					<?php foreach ($all as $r): ?><option value="<?= gp_e($r['id']) ?>"<?= $sel($eid, $r['id']) ?>><?= gp_e($r['name']) ?> (<?= gp_e($r['id']) ?>)</option><?php endforeach; ?>
				</select>
			</div>
<?php $ent_list_h = ob_get_clean(); ?>
<?php // FL-12: Family is a pick list (IPv4 / IPv6), like the table's column; the values stay v4 / v6. ?>
<?= gp_filter_form_html('iplists', array(
	'entry' => array('ipl_c_text', 'has', array(), 'ipl_f_entry'),
	'family' => array('ipl_c_family', 'is', array('v4' => 'IPv4', 'v6' => 'IPv6'), 'ipl_f_family', 'select')),
	$efilter, array(), array(), array('keep' => $eid !== '' ? array('list' => $eid) : array(), 'anchor' => '#ipl-entries', 'id' => 'fbar-ipl-entries',
		'quick_before' => $ent_list_h)) ?>
<div class="gp-card gp-form card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('ipl_entries')) ?></div></div>
	<div class="card-body">
	<?php if ($eid === ''): ?><p class="gp-help"><?= gp_e(gp_t('ipl_entries_pick')) ?></p>
	<?php else: ?>
	<p class="gp-help"><?= gp_num($entries[1]) ?> / <?= gp_num($entries[2]) ?> <?= gp_e(gp_t('ipl_c_entries')) ?><?= $entries[3] ? ', ' . gp_num($entries[3]) . ' ' . gp_e(gp_t('ipl_invalid_short')) : '' ?>
		<?= $entries[1] > GP_IPL_SHOW_MAX ? '— ' . gp_e(gp_t('ipl_first')) . ' ' . gp_num(GP_IPL_SHOW_MAX) : '' ?></p>
	<?php $ec = ($status && isset($status['lists'][$eid]) && is_array($status['lists'][$eid])) ? $status['lists'][$eid] : array(); ?>
	<?php if ($ec && (int)($ec['expired'] ?? 0) > 0): ?>
	<div class="gp-note alert alert-secondary" role="status"><?= gp_e(str_replace('%d', (string)(int)$ec['expired'], gp_t('ipl_expired_removed'))) ?></div>
	<?php endif; ?>
	<?php if ($ec && ((int)($ec['dropped_n'] ?? 0) > 0 || (int)($ec['invalid'] ?? 0) > 0)): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="status"><strong><?= gp_e(gp_t('ipl_dropped_title')) ?>:</strong>
		<?php foreach ((array)($ec['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?>
		<span class="gp-mono gp-ltr"><?php foreach ((array)($ec['dropped_samples'] ?? array()) as $sm): ?><br><?= gp_e((string)$sm[0]) ?> (<?= gp_e((string)$sm[1]) ?>)<?php endforeach; ?>
		<?php foreach ((array)($ec['invalid_samples'] ?? array()) as $sm): ?><br><?= gp_e(gp_t('ipl_c_line') . ' ' . (string)$sm[0] . ': ' . (string)$sm[1]) ?><?php endforeach; ?></span></div>
	<?php endif; ?>
	<?= gp_msg('ipl-entries') ?>
	<?php $own = function_exists('gp_feed_owner') && gp_feed_owner($eid) !== null; ?>
	<?php if (!$own): ?>
	<form method="post" action="index.php?r=iplists" class="gp-form" data-ipl="entry-add">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>">
		<div class="gp-fgroup gp-entry-add">
			<input class="gp-input gp-ltr form-control" type="text" name="entry" maxlength="100" value="<?= gp_e(isset($entry_keep) && $entry_keep !== null ? (string)$entry_keep : '') ?>" placeholder="203.0.113.7  /  203.0.113.0/24  /  2001:db8::/32" spellcheck="false" autocomplete="off" aria-label="<?= gp_e(gp_t('ipl_entry_add_label')) ?>">
			<button class="gp-btn gp-btn-primary btn btn-primary" type="submit" name="do" value="entry_add"><?= gp_e(gp_t('ipl_entry_add')) ?></button><?= gp_tip('ipl_entry_add') ?>
		</div>
	</form>
	<?php else: ?><p class="gp-help"><?= gp_e(gp_t('ipl_feed_owned')) ?></p><?php endif; ?>
	<?php if ($entries[0]): ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th class="gp-num"><?= gp_e(gp_t('ipl_c_line')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th><th><?= gp_e(gp_t('ipl_c_family')) ?></th><th><?= gp_th_time('ipl_c_expires', true) ?></th><th><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th></tr></thead><tbody>
		<?php foreach ($entries[0] as $en): ?><tr><td class="gp-mono gp-num"><?= gp_e((string)$en['line']) ?></td><td class="gp-mono gp-ltr text-nowrap"><?= gp_e($en['text']) ?></td><td class="gp-mono text-nowrap">IPv<?= gp_e((string)$en['v']) ?></td>
			<td class="gp-mono"><?php if (!empty($en['exp'])): ?><span class="gp-badge <?= (int)$en['exp'] <= time() ? 'gp-badge-warn' : 'gp-badge-off' ?> badge"><?= gp_e(gmdate('Y-m-d H:i', (int)$en['exp'])) ?> UTC<?= (int)$en['exp'] <= time() ? ' (' . gp_e(gp_t('ipl_expired_word')) . ')' : '' ?></span><?php else: ?>&mdash;<?php endif; ?></td>
			<td><?php if (!$own): ?><form method="post" action="index.php?r=iplists" style="display:inline" data-confirm="<?= gp_e(gp_t('ipl_entry_remove_confirm')) ?>">
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="id" value="<?= gp_e($eid) ?>"><input type="hidden" name="entry" value="<?= gp_e($en['text']) ?>">
				<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="entry_remove" aria-label="<?= gp_e(gp_t('ipl_entry_remove')) ?>: <?= gp_e($en['text']) ?>"><?= gp_e(gp_t('ipl_entry_remove')) ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
	</tbody></table></div>
	<?php elseif ($efilter): ?><p class="gp-help" data-ipl="entries-empty"><?= gp_e(gp_t('ipl_entries_no_match')) ?></p>
	<?php endif; endif; ?>
	</div>
</div>

<?php gp_tab_end(); gp_tab_begin('ipl', 'feeds', $it['feeds']); require __DIR__ . '/iplists_feeds.php'; ?>

<?php gp_tab_end(); gp_tab_begin('ipl', 'tester', $it['tester']); ?>
<form method="get" action="index.php#ipl-tester" class="gp-card gp-form card">
	<input type="hidden" name="r" value="iplists">
	<div class="card-header"><h2 class="gp-card-title card-title"><?= gp_e(gp_t('ipl_tester')) ?></h2></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('ipl_tester_help')) ?></p>
	<?= gp_tester_links('iplists') ?>
	<?php $gp_fid = gp_fid(); ?>
	<?= gp_field($gp_fid, gp_t('rules_test_ip'), '<input id="' . gp_e($gp_fid) . '" class="gp-input gp-ltr form-control" type="text" name="ip" value="' . gp_e($test_ip) . '" placeholder="203.0.113.7" spellcheck="false">', array('tip' => 'ipl_ip')) ?>
	<div class="gp-row-head"><?= gp_button(gp_t('rules_test_run'), 'secondary', array('name' => 'test', 'value' => '1')) ?></div>
	<?php if ($test_ran && $test === null): ?>
	<div class="gp-note gp-note-strong alert alert-warning" role="alert"><?= gp_e(gp_t('geo_bad_ip')) ?></div>
	<?php elseif ($test !== null): ?>
	<div class="gp-note alert alert-secondary" role="status">
		<div><strong><?= gp_e(gp_t('ipl_effective')) ?>:</strong> <?= gp_e(gp_t('ipl_eff_' . ($test['effective'] === '' ? 'none' : $test['effective']))) ?></div>
		<?php foreach ($test['live'] as $t => $l): ?>
		<div><?= gp_e(gp_t('ipl_live')) ?>: <span class="gp-badge <?= gp_e(gp_ipl_badge_class($t)) ?> badge"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span> &rarr; <code class="gp-mono"><?= gp_e($l['id']) ?></code> (<?= gp_e(gp_t($l['monitor'] ? 'rules_mode_monitor' : 'rules_mode_enforce')) ?>)</div>
		<?php endforeach; ?>
		<?php if ($test['matches']): ?>
		<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th><?= gp_e(gp_t('ipl_f_name')) ?></th><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('ipl_f_status')) ?></th><th><?= gp_e(gp_t('ipl_c_entry')) ?></th></tr></thead><tbody>
			<?php foreach ($test['matches'] as $m): ?><tr><td><bdi><?= gp_e($m['name']) ?></bdi> (<code class="gp-mono"><?= gp_e($m['id']) ?></code>)</td><td><span class="gp-badge <?= gp_e(gp_ipl_badge_class($m['type'])) ?> badge"><?= gp_e(gp_t('ipl_type_' . $m['type'])) ?></span></td>
				<td><?= gp_e(gp_t($m['enabled'] ? 'on' : 'off')) ?> · <?= gp_e(gp_t('rules_mode_' . $m['mode'])) ?></td><td class="gp-mono gp-ltr"><?= gp_e($m['entry']) ?> (<?= gp_e(gp_t('ipl_c_line')) ?> <?= gp_e((string)$m['line']) ?>)</td></tr><?php endforeach; ?>
		</tbody></table></div>
		<?php else: ?><div><?= gp_e(gp_t('ipl_no_match')) ?></div><?php endif; ?>
	</div>
	<?php endif; ?>
	</div>
</form>

<?php gp_tab_end(); gp_tab_begin('ipl', 'compile', $it['compile']); ?>
<div class="gp-card gp-form card">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('ipl_compile_title')) ?></div></div>
	<div class="card-body">
	<?= gp_msg('ipl-status') ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th><?= gp_e(gp_t('ipl_f_type')) ?></th><th><?= gp_e(gp_t('geo_c_built')) ?></th><th><?= gp_e(gp_t('geo_c_v4')) ?></th><th><?= gp_e(gp_t('geo_c_v6')) ?></th><th><?= gp_e(gp_t('ipl_c_lists')) ?></th><th><?= gp_e(gp_t('tbl_actions')) ?></th></tr></thead><tbody>
		<?php foreach (array('allow', 'block') as $t): $ti = ($status && is_array($status['types'][$t] ?? null)) ? $status['types'][$t] : null; ?>
		<tr><td><span class="gp-badge <?= gp_e(gp_ipl_badge_class($t)) ?> badge"><?= gp_e(gp_t('ipl_type_' . $t)) ?></span><br><code class="gp-mono"><?= gp_e($t) ?>.bin</code></td>
			<?php if ($ti): ?><td class="gp-mono"><?= gp_e(gmdate('Y-m-d H:i', (int)$ti['built'])) ?> UTC</td><td class="gp-mono"><?= gp_e(gp_num((int)$ti['v4'])) ?></td><td class="gp-mono"><?= gp_e(gp_num((int)$ti['v6'])) ?></td>
			<td class="gp-mono gp-ltr"><?= gp_e(implode(', ', array_map('strval', (array)$ti['lists']))) ?></td>
			<?php else: ?><td colspan="4"><?= gp_e(gp_t('ipl_no_file')) ?></td><?php endif; ?>
			<td><?php if ($prev[$t]): ?>
				<form method="post" action="index.php?r=iplists" data-confirm="<?= gp_e(gp_t('geo_rb_confirm')) ?>" style="display:inline">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="type" value="<?= gp_e($t) ?>">
					<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="do" value="rollback"><?= gp_e(gp_t('geo_rollback')) ?></button><?= gp_tip('geo_rollback') ?></form>
			<?php endif; ?></td></tr>
		<?php endforeach; ?>
	</tbody></table></div>
	<?php if ($status): ?>
	<p class="gp-help"><?= gp_e(gp_t('geo_last_compile')) ?>: <?= gp_e(gp_age((int)$status['time'])) ?> <?= gp_e(gp_t('ago')) ?> (<?= gp_e((string)($status['by'] ?? '?')) ?>)
		<span class="gp-badge <?= !empty($status['ok']) ? 'gp-badge-on' : 'gp-badge-bad' ?> badge"><?= gp_e(gp_t(!empty($status['ok']) ? 'geo_ok' : 'geo_failed')) ?></span></p>
	<?php foreach ((array)($status['errors'] ?? array()) as $e): ?><p class="gp-text-bad gp-ltr gp-mono"><?= gp_e((string)$e) ?></p><?php endforeach; ?>
	<?php endif; ?>
	<div class="gp-card-title card-title"><?= gp_e(gp_t('ipl_dropped_title')) ?></div>
	<p class="gp-help"><?= gp_e(gp_t('ipl_dropped_help')) ?></p>
	<?php
	$ipl_drop_rows = array();
	foreach ($all as $r) { $c = $r['stat']; if ($c && ((int)($c['dropped_n'] ?? 0) > 0 || (int)($c['invalid'] ?? 0) > 0)) { $ipl_drop_rows[] = array($r, $c); } }
	?>
	<?php if (!$ipl_drop_rows): ?><p class="gp-help"><?= gp_e(gp_t('ipl_none_dropped')) ?></p>
	<?php else: ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table table table-hover align-middle"><thead class="table-light"><tr><th><?= gp_e(gp_t('ipl_f_name')) ?></th><th><?= gp_e(gp_t('ipl_c_dropped')) ?></th><th><?= gp_e(gp_t('ipl_invalid_short')) ?></th><th><?= gp_e(gp_t('ipl_c_text')) ?></th></tr></thead><tbody>
		<?php foreach ($ipl_drop_rows as $dr): $r = $dr[0]; $c = $dr[1]; ?>
		<tr><td><strong dir="auto"><?= gp_e($r['name']) ?></strong> <code class="gp-mono"><?= gp_e($r['id']) ?></code></td>
			<td class="gp-mono"><?php foreach ((array)($c['dropped'] ?? array()) as $why => $n): if ((int)$n > 0): ?><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('ipl_why_' . $why)) ?>: <?= gp_e(gp_num((int)$n)) ?></span> <?php endif; endforeach; ?></td>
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
			<?= gp_button(gp_t('ipl_compile_now'), $pending ? 'primary' : 'secondary', array('name' => 'do', 'value' => 'compile', 'attrs' => array('data-ipl' => 'compile-btn'))) ?><?= gp_tip('ipl_compile') ?>
			<label class="gp-check"><input class="form-check-input" type="checkbox" name="job" value="1"><span><?= gp_e(gp_t('ipl_compile_job')) ?></span><?= gp_tip('ipl_compile_job') ?></label>
		</div>
	</form>
	<p class="gp-help"><?= gp_e(gp_t('ipl_compile_help')) ?></p>
	<?php if ($jobs): ?>
	<div class="gp-help"><?= gp_e(gp_t('geo_jobs')) ?>:
		<?php foreach ($jobs as $j): ?><span class="gp-badge gp-badge-off gp-ltr badge"><?= gp_e((string)($j['status'] ?? '?')) ?></span> <span class="gp-mono"><?= gp_e(gp_age((float)($j['requested_at'] ?? 0))) ?> <?= gp_e(gp_t('ago')) ?></span> <?php endforeach; ?>
		<a href="index.php?r=jobs"><?= gp_e(gp_t('nav_jobs')) ?></a></div>
	<?php endif; ?>
	</div>
</div>
<?php gp_tab_end(); gp_tabs_end(); ?>
