<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Your labels: every address or device the operator marked as a bot or a person (the classifier's operator ground truth,
// analyzer/ground-truth.txt). Read for the Monitoring operator; the Remove button is drawn only for a role that may POST here (admin),
// exactly like "Remove label" on the Look up a visitor page.
$entries = is_array($entries ?? null) ? $entries : array();
$can_edit = gp_acl_allows($role ?? '', 'labels', 'POST');
$bots = 0;
foreach ($entries as $e) { if ($e[1] === 1) { $bots++; } }
?>
<?= gp_page_header(gp_t('nav_labels'), array('sub' => gp_t('labels_sub'), 'meta_html' => '<span class="gp-tech">ground_truth_path · analyzer/ground-truth.txt</span>')) ?>

<?= gp_msg('labels') ?>

<div class="gp-card card" id="labels-count">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('mdl_labels_title')) ?><?= gp_tip('mdl_labels') ?></div></div>
	<div class="card-body">
	<p data-labels-count><?= gp_e(sprintf(gp_t('labels_count'), gp_num(count($entries)), gp_num($bots), gp_num(count($entries) - $bots))) ?></p>
	<?= gp_clf_labels_html($clf_labels ?? null) ?>
	</div>
</div>

<div class="gp-card card" id="labels-list">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('labels_list')) ?> <span class="gp-card-sub"><?= gp_num(count($entries)) ?></span></div></div>
	<div class="card-body">
	<?php if (!$entries): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('labels_none')) ?></p>
	<?php else: ?>
	<?php
	// D7 (2026.11.54): ?sort= by identity, label or note.
	$lsort = gp_sort_get(array('identity', 'label', 'when'));
	$entries = gp_sort_rows($entries, array('identity' => function ($e) { return (string)$e[0]; }, 'label' => function ($e) { return (int)$e[1]; },
		'when' => function ($e) { return $e[2] !== '' ? (string)$e[2] : null; }), $lsort);
	$lso = function ($k, $key) use ($lsort) { return gp_sort_th(gp_e(gp_t($key)), $k, 'labels', $lsort, array('anchor' => '#labels-list')); };
	?>
	<div class="gp-table-wrap table-responsive">
	<table class="gp-table table table-hover align-middle" data-labels-table>
		<thead class="table-light"><tr data-sort-label="<?= gp_e(gp_t('rules_sort') . ':') ?>"><?= $lso('identity', 'ovr_identity') ?><?= $lso('label', 'labels_c_label') ?><?= $lso('when', 'labels_c_when') ?><?php if ($can_edit): ?><th scope="col"><span class="sr-only"><?= gp_e(gp_t('tbl_actions')) ?></span></th><?php endif; ?></tr></thead>
		<tbody>
		<?php foreach ($entries as $e): ?>
		<tr>
			<td data-label="<?= gp_e(gp_t('ovr_identity')) ?>"><a class="gp-mono gp-ltr" href="index.php?r=identity&amp;id=<?= gp_u($e[0]) ?>"><?= gp_e($e[0]) ?></a></td>
			<td data-label="<?= gp_e(gp_t('labels_c_label')) ?>"><span class="gp-badge <?= $e[1] === 1 ? 'gp-badge-bad' : 'gp-badge-on' ?> badge"><?= gp_e(gp_t($e[1] === 1 ? 'lbl_is_bot' : 'lbl_is_human')) ?></span></td>
			<td class="gp-help" data-label="<?= gp_e(gp_t('labels_c_when')) ?>"><?= $e[2] !== '' ? gp_e($e[2]) : gp_e(gp_t('labels_by_hand')) ?></td>
			<?php if ($can_edit): ?>
			<td class="gp-td-act"><form method="post" action="index.php?r=labels" data-confirm="<?= gp_e(sprintf(gp_t('labels_remove_confirm'), $e[0])) ?>">
				<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
				<input type="hidden" name="identity" value="<?= gp_e($e[0]) ?>">
				<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="label" value="clear" aria-label="<?= gp_e(gp_t('lbl_btn_clear') . ': ' . $e[0]) ?>"><?= gp_e(gp_t('lbl_btn_clear')) ?></button>
			</form></td>
			<?php endif; ?>
		</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('labels_how')) ?></p>
	</div>
</div>
