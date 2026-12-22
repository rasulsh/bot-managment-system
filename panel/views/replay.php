<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Interactive threshold replay, computed natively in PHP.
//
// The false-positive proxy is visually emphasised because it is the number that
// decides the change: every unit of it is a real customer who would newly be
// challenged or blocked.
$p = $params;
$r = is_array($result) ? $result : null;
?>

<div class="g-title">
	<h1><?= gp_e(gp_t('rep_title')) ?></h1><span class="g-mut"><?= gp_e(gp_t('rep_intro')) ?></span>
</div>
<!--gp-after-header-->
<div class="g-stack">

<form method="get" action="index.php" class="gp-card gp-form g-card g-pad">
	<input type="hidden" name="r" value="replay">
	<input type="hidden" name="run" value="1">

	<div class="g-rgrid">
		<div class="gp-field">
			<span class="gp-label"><label for="rep-hard-block-score">hard_block_score</label> — <output id="out-hbs" class="gp-stat-val" for="rep-hard-block-score"></output></span>
			<input id="rep-hard-block-score" class="gp-range" type="range" name="hard_block_score" min="10" max="200"
				step="1" value="<?= gp_e((string)$p['hard_block_score']) ?>"
				data-output="out-hbs">
			<span class="gp-help"><?= gp_e(gp_t('help_hard_block_score')) ?></span>
		</div>
		<?php $gp_fid = gp_fid(); ob_start(); ?>
			<select id="<?= gp_e($gp_fid) ?>" class="gp-input g-inp" name="days">
				<?php foreach (array(1, 3, 7, 14) as $d): ?>
				<option value="<?= (int)$d ?>" <?= ((int)$p['days'] === $d) ? 'selected' : '' ?>>
					<?= gp_e(gp_plural($d, 'day')) ?></option>
				<?php endforeach; ?>
			</select>
		<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('rep_window'), $gp_ctl) ?>
		<div class="gp-field">
			<span class="gp-label"><label for="rep-ml-weight">ml_weight</label> — <output id="out-mlw" class="gp-stat-val" for="rep-ml-weight"></output></span>
			<input id="rep-ml-weight" class="gp-range" type="range" name="ml_weight" min="0" max="2" step="0.05"
				value="<?= gp_e((string)$p['ml_weight']) ?>" data-output="out-mlw">
		</div>
		<div class="gp-field">
			<span class="gp-label"><label for="rep-clf-weight">clf_weight</label> — <output id="out-clfw" class="gp-stat-val" for="rep-clf-weight"></output></span>
			<input id="rep-clf-weight" class="gp-range" type="range" name="clf_weight" min="0" max="2" step="0.05"
				value="<?= gp_e((string)$p['clf_weight']) ?>" data-output="out-clfw">
		</div>
		<div class="gp-field">
			<span class="gp-label"><label for="rep-captcha-score">captcha.score</label></span>
			<input id="rep-captcha-score" class="gp-input g-inp" type="number" name="captcha_score" min="0" max="100" step="1" inputmode="numeric"
				value="<?= gp_e((string)($p['captcha_score'] ?? 0)) ?>" data-rep="captcha-score">
			<span class="gp-help"><?= gp_e(gp_t('rep_captcha_score_help')) ?></span>
		</div>
	</div>

	<div class="g-rsignals">
		<?php foreach (array('reputation', 'ml', 'clf') as $signal): ?>
		<label class="gp-check">
			<input type="checkbox" name="signals_<?= gp_e($signal) ?>" value="1"
				<?= !empty($p['signals_' . $signal]) ? 'checked' : '' ?>>
			<span>signals.<?= gp_e($signal) ?></span>
		</label>
		<?php endforeach; ?>
	</div>

	<button class="gp-btn gp-btn-primary" type="submit"><?= gp_e(gp_t('rep_recompute')) ?></button>
</form>

<?php if ($r !== null): ?>

<?php if (!empty($r['capped'])): ?>
<div class="gp-note gp-note-strong"><?= gp_e(gp_t('logs_capped')) ?></div>
<?php endif; ?>

<section class="gp-card g-card g-sec">
	<div class="g-ch"><h2 class="gp-card-title">
		<?= gp_e(gp_t('rep_baseline')) ?> / <?= gp_e(gp_t('rep_candidate')) ?>
		<span class="gp-card-sub">
			<?= gp_num((int)$r['considered']) ?> ·
			<?= gp_e(gp_t('logs_scanned')) ?> <?= gp_num((int)$r['scanned_lines']) ?>
		</span>
	</h2></div>
	<div class="g-body">
	<div class="gp-table-wrap">
	<table class="gp-table g-t g-stackt">
		<thead><tr>
			<th><?= gp_e(gp_t('logs_act')) ?></th>
			<th><?= gp_e(gp_t('rep_baseline')) ?></th>
			<th><?= gp_e(gp_t('rep_candidate')) ?></th>
			<th><?= gp_e(gp_t('rep_delta')) ?></th>
			<th data-rep="captcha-col"><?= gp_e(gp_t('rep_captcha')) ?></th>
		</tr></thead>
		<tbody>
		<?php foreach (array('allow', 'challenge', '403', '429') as $action):
			$b = (int)($r['baseline'][$action] ?? 0);
			$c = (int)($r['candidate'][$action] ?? 0);
			$d = $c - $b; ?>
			<tr>
				<td class="gp-mono g-main-cell"><?= gp_e($action) ?></td>
				<td data-l="<?= gp_e(gp_t('rep_baseline')) ?>"><?= gp_num($b) ?></td>
				<td data-l="<?= gp_e(gp_t('rep_candidate')) ?>"><?= gp_num($c) ?></td>
				<td class="<?= $d > 0 ? 'gp-stat-val' : '' ?>" data-l="<?= gp_e(gp_t('rep_delta')) ?>">
					<?= $d === 0 ? '—' : ($d > 0 ? '+' : '−') . gp_num(abs($d)) ?>
				</td>
				<?php $cp = (int)($r['captcha_candidate'][$action] ?? 0); ?>
				<td data-rep="captcha-<?= gp_e($action) ?>" data-l="<?= gp_e(gp_t('rep_captcha')) ?>"><?= (int)($r['captcha_score_candidate'] ?? 0) > 0 ? gp_num($cp) : '—' ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php $cpb = array_sum(array_map('intval', (array)($r['captcha_baseline'] ?? array()))); $cpc = array_sum(array_map('intval', (array)($r['captcha_candidate'] ?? array()))); ?>
	<p class="gp-help" data-rep="captcha-note"><?= gp_e(sprintf(gp_t('rep_captcha_note'),
		(int)($r['captcha_score_baseline'] ?? 0) > 0 ? (string)(int)$r['captcha_score_baseline'] : gp_t('rep_captcha_off'),
		(int)($r['captcha_score_candidate'] ?? 0) > 0 ? (string)(int)$r['captcha_score_candidate'] : gp_t('rep_captcha_off'),
		gp_num($cpb), gp_num($cpc))) ?></p>
	</div>
</section>

<section class="gp-card g-card g-sec">
	<div class="g-ch"><h2 class="gp-card-title"><?= gp_e(gp_t('rep_movement')) ?></h2></div>
	<div class="g-body">
	<?php if (empty($r['movement'])): ?>
		<p class="gp-help"><?= gp_e(gp_t('rep_no_movement')) ?></p>
	<?php else: ?>
		<?php echo gp_chart_bars($r['movement'], array('color' => gp_chart_color('info'))); ?>
	<?php endif; ?>
	</div>
</section>

<div class="g-rkpis">
	<div class="gp-card g-card g-pad">
		<div class="gp-kpi-label"><?= gp_e(gp_t('rep_bot_rows')) ?></div>
		<div class="gp-kpi-value"><?= gp_num((int)$r['bot_newly']) ?></div>
		<div class="gp-kpi-hint">
			<?= gp_e(gp_t('rep_newly')) ?> · <?= gp_e(gp_t('rep_recall')) ?>
			(<?= gp_num((int)$r['bot_rows']) ?>)
		</div>
	</div>

	<!-- The number that decides the change. -->
	<div class="gp-card gp-card-danger g-card g-pad g-danger-card">
		<div class="gp-kpi-label gp-text-bad" style="font-weight:700">
			<?= gp_e(gp_t('rep_human_rows')) ?>
		</div>
		<div class="gp-kpi-value gp-text-bad">
			<?= gp_num((int)$r['human_newly']) ?>
		</div>
		<div class="gp-kpi-hint gp-text-bad">
			<?= gp_e(gp_t('rep_decider')) ?>
			(<?= gp_num((int)$r['human_rows']) ?>)
		</div>
	</div>

	<div class="gp-card g-card g-pad">
		<div class="gp-kpi-label"><?= gp_e(gp_t('rep_holdout_rows')) ?></div>
		<div class="gp-kpi-value"><?= gp_num((int)$r['holdout_newly']) ?></div>
		<div class="gp-kpi-hint">(<?= gp_num((int)$r['holdout_rows']) ?>)</div>
	</div>
</div>

<?php if ((int)$r['human_rows'] === 0): ?>
<div class="gp-note gp-note-strong"><?= gp_e(gp_t('rep_no_human')) ?></div>
<?php endif; ?>

<div class="gp-card g-card g-pad">
	<form method="post" action="index.php?r=replay" class="gp-form"
		data-confirm="<?= gp_e(gp_t('rep_apply_confirm')) ?>">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php foreach (array('hard_block_score', 'ml_weight', 'clf_weight', 'days', 'captcha_score') as $k): ?>
		<input type="hidden" name="<?= gp_e($k) ?>" value="<?= gp_e((string)($p[$k] ?? 0)) ?>">
		<?php endforeach; ?>
		<?php foreach (array('reputation', 'ml', 'clf') as $signal):
			if (!empty($p['signals_' . $signal])): ?>
		<input type="hidden" name="signals_<?= gp_e($signal) ?>" value="1">
		<?php endif; endforeach; ?>
		<div class="gp-row-head">
			<?= gp_sure('<button class="gp-btn gp-btn-primary" type="submit" name="action" value="apply">' . gp_e(gp_t('rep_apply')) . '</button>', gp_t('rep_apply_confirm'), gp_t('rep_apply'), 'gp-btn gp-btn-primary') ?>
			<button class="gp-btn gp-btn-ghost" type="submit" name="action" value="full" data-no-confirm>
				<?= gp_e(gp_t('rep_full')) ?></button>
		</div>
	</form>
	<?= gp_msg('replay-actions') ?>
</div>

<?php endif; ?>
</div>
