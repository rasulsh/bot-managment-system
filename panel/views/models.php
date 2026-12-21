<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Models. Everything shown comes from the analyzer snapshot: the panel never
// opens a joblib bundle itself, because that means unpickling in the web tier.
$kinds = array('ml' => gp_t('mdl_train'), 'clf' => gp_t('mdl_train_clf'));
$jobs = array('ml' => 'train', 'clf' => 'train_clf');
$promote = array('ml' => 'promote_ml', 'clf' => 'promote_clf');
$names = array('ml' => gp_t('mdl_name_ml'), 'clf' => gp_t('mdl_name_clf'));
$confirm_clf = !empty($confirm_clf);
$clf_gate = gp_clf_promotion($models);
?>

<?= gp_page_header(gp_t('mdl_title'), array('sub' => gp_t('mdl_sub'), 'meta_html' => gp_e(gp_t('job_needs_worker')))) ?>

<?php foreach ($kinds as $kind => $train_label):
	$info = isset($models[$kind]) && is_array($models[$kind]) ? $models[$kind] : array();
	$live = isset($info['live']) && is_array($info['live']) ? $info['live'] : null;
	$cand = isset($info['candidate']) && is_array($info['candidate']) ? $info['candidate'] : null;
?>
<section class="gp-card card" id="model-<?= gp_e($kind) ?>" aria-labelledby="model-<?= gp_e($kind) ?>-h">
	<div class="card-header"><h2 class="gp-card-title card-title" id="model-<?= gp_e($kind) ?>-h"><?= gp_e($names[$kind]) ?> <span class="gp-card-sub gp-mono" data-model-id><?= gp_e($kind) ?></span></h2></div>
	<div class="card-body">

	<?php if ($live !== null && !empty($live['stale'])): ?>
	<div class="gp-note gp-note-strong alert alert-warning" style="margin-bottom:.75rem">
		<?= gp_e(gp_t('mdl_stale_warn')) ?>
	</div>
	<?php endif; ?>

	<?php if ($kind === 'clf'): ?>
	<div class="gp-note alert alert-secondary" id="clf-labels"><div class="gp-card-title card-title" style="font-size:.75rem"><?= gp_e(gp_t('mdl_labels_title')) ?><?= gp_tip('mdl_labels') ?></div>
		<?= gp_clf_labels_html(isset($clf_labels) ? $clf_labels : null) ?></div>
	<?php endif; ?>

	<?php // 2026.12.20: gp-model-slots lets each column be narrower than its widest table (that table scrolls in its own box), so on a phone the
	// two columns stay inside the screen instead of being cut off at its edge. ?>
	<div class="gp-grid-2 gp-model-slots">
		<?php foreach (array('live' => gp_t('mdl_live'), 'candidate' => gp_t('mdl_candidate'))
			as $slot => $slot_label):
			$m = $slot === 'live' ? $live : $cand; ?>
		<div>
			<div class="gp-card-title card-title" style="font-size:.75rem"><?= gp_e($slot_label) ?></div>
			<?php if ($m === null || empty($m['exists'])): ?>
				<p class="gp-help"><?= gp_e(gp_t('mdl_absent')) ?></p>
			<?php else: ?>
				<div class="gp-stat-row">
					<span class="gp-stat-key"><?= gp_e(gp_t('mdl_loads')) ?></span>
					<span class="gp-badge <?= !empty($m['loadable']) ? 'gp-badge-on' : 'gp-badge-bad' ?> badge">
						<?= gp_e(!empty($m['loadable']) ? gp_t('yes') : gp_t('mdl_stale')) ?></span>
				</div>
				<div class="gp-stat-row">
					<span class="gp-stat-key"><?= gp_e(gp_t('mdl_features')) ?></span>
					<span class="gp-stat-val"><?= gp_num((int)($m['feature_count'] ?? 0)) ?></span>
				</div>
				<div class="gp-stat-row">
					<span class="gp-stat-key"><?= gp_e(gp_t('mdl_trained_at')) ?></span>
					<span class="gp-stat-val">
						<?= !empty($m['mtime']) ? gp_e(gp_age((float)$m['mtime'])) . ' ' . gp_e(gp_t('ago'))
							: gp_e(gp_t('unknown')) ?></span>
				</div>
				<?php $metrics = isset($m['metrics']) && is_array($m['metrics']) ? $m['metrics'] : null;
				if ($metrics): ?>
				<div class="gp-stat-row">
					<span class="gp-stat-key"><?= gp_e(gp_t('mdl_precision')) ?></span>
					<span class="gp-stat-val"><?= gp_num((float)($metrics['precision'] ?? 0), 3) ?></span>
				</div>
				<div class="gp-stat-row">
					<span class="gp-stat-key"><?= gp_e(gp_t('mdl_recall')) ?></span>
					<span class="gp-stat-val"><?= gp_num((float)($metrics['recall'] ?? 0), 3) ?></span>
				</div>
				<?php endif; ?>
				<?php if ($kind === 'clf'): ?>
					<?= gp_clf_eval_html($m) ?>
					<?php if ($slot === 'candidate'): ?>
					<div class="gp-card-title card-title" style="font-size:.75rem;margin-top:.5rem"><?= gp_e(gp_t('mdl_replay_title')) ?><?= gp_tip('mdl_replay') ?></div>
					<?= gp_clf_replay_html(isset($metrics['replay7']) ? $metrics['replay7'] : null) ?>
					<?php endif; ?>
				<?php endif; ?>
				<?php if (!empty($m['error'])): ?>
				<p class="gp-help gp-ltr gp-mono"><?= gp_e($m['error']) ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</div>

	<?php if ($kind === 'clf' && $confirm_clf): ?>
	<div class="gp-note gp-note-strong alert alert-warning" id="clf-confirm" style="margin-top:.75rem">
		<div class="gp-card-title card-title"><?= gp_e(gp_t('mdl_confirm_title')) ?></div>
		<?php if (!$clf_gate['ok']): ?>
		<p class="gp-help" data-clf-refused="1"><?= gp_e($clf_gate['reason']) ?></p>
		<?php else: ?>
		<?= gp_clf_replay_html($clf_gate['replay']) ?>
		<form method="post" action="index.php?r=models">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<input type="hidden" name="job" value="promote_clf">
			<input type="hidden" name="confirm" value="1">
			<input type="hidden" name="replay_at" value="<?= gp_e($clf_gate['replay_at']) ?>">
			<p class="gp-help"><?= gp_e(gp_t('mdl_confirm_text')) ?></p>
			<button class="gp-btn gp-btn-primary gp-btn-sm btn btn-primary btn-sm" type="submit"><?= gp_e(gp_t('mdl_confirm_btn')) ?></button>
			<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=models"><?= gp_e(gp_t('cancel')) ?></a>
		</form>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<form method="post" action="index.php?r=models" style="margin-top:.75rem">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $has_cand = $cand !== null && !empty($cand['exists']); $why = 'promote-why-' . $kind;
		// 2026.12.19: a bot model candidate that is not eligible cannot be promoted: the button stays disabled and names the gates it does
		// not pass. No override: the panel (gp_clf_promotion) and the worker (analyzer/promote.py check) refuse it as well.
		$blocked = $kind === 'clf' && $has_cand && empty($cand['eligible']) ? gp_clf_failing_gates($cand) : array(); ?>
		<div class="gp-row-head">
			<?= gp_button($train_label, 'primary', array('size' => 'sm', 'name' => 'job', 'value' => $jobs[$kind])) ?>
			<?php if ($has_cand && $blocked): ?>
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="button" disabled aria-describedby="<?= gp_e($why) ?>" data-promote-disabled data-promote-blocked><?= gp_e(gp_t('mdl_promote')) ?></button>
			<span class="gp-help" id="<?= gp_e($why) ?>" data-promote-failing><?= gp_e(sprintf(gp_t('mdl_promote_blocked'), implode('; ', $blocked))) ?></span>
			<?php elseif ($has_cand): ?>
			<?= gp_button(gp_t('mdl_promote'), 'secondary', array('size' => 'sm', 'name' => 'job', 'value' => $promote[$kind])) ?>
			<?php else: ?>
			<button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="button" disabled aria-describedby="<?= gp_e($why) ?>" data-promote-disabled><?= gp_e(gp_t('mdl_promote')) ?></button>
			<span class="gp-help" id="<?= gp_e($why) ?>"><?= gp_e(gp_t('mdl_promote_none')) ?></span>
			<?php endif; ?>
		</div>
	</form>
	<?= gp_msg('models-' . $kind) ?>
	</div>
</section>
<?php endforeach; ?>
