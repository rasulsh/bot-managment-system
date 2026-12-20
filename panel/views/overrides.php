<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Operator overrides. The allow-is-ungated / deny-is-gated rule is stated
// directly in the UI, because that distinction is the thing an operator most
// needs to understand while a customer is on the phone.
?>

<?= gp_page_header(gp_t('ovr_title'), array('sub' => gp_t('ovr_sub'), 'sub_html' => ' <strong data-ovr-immediate>' . gp_e(gp_t('ovr_immediate')) . '</strong>')) ?>

<?php if (!$redis_up): ?>
<div class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('err_redis')) ?></div>
<?php endif; ?>

<?php $shadow = isset($shadow) && is_array($shadow) ? $shadow : array(); foreach ($shadow as $sid => $slist): ?>
<div class="gp-note gp-note-strong alert alert-warning" role="alert" data-shadow="<?= gp_e($sid) ?>"><span class="gp-mono gp-ltr"><?= gp_e($sid) ?></span>: <?= gp_e(str_replace('%s', $slist, gp_t('ovr_deny_shadowed'))) ?>
	<a href="index.php?r=iplists&amp;list=<?= gp_u($slist) ?>#ipl-entries"><?= gp_e(gp_t('ovr_shadow_link')) ?></a></div>
<?php endforeach; ?>

<section class="gp-card card" id="override-add" aria-labelledby="override-add-h">
	<div class="card-header"><h2 class="gp-card-title card-title" id="override-add-h"><?= gp_e(gp_t('ovr_add')) ?></h2></div>
	<div class="card-body">
	<?php $new_identity = isset($new_identity) ? (string)$new_identity : ''; ?>
	<?= $new_identity !== '' ? gp_override_shared_note($new_identity) : '' ?>
	<form method="post" action="index.php?r=overrides" class="gp-form">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<div class="gp-grid-2">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr form-control" type="text" name="identity" required value="<?= gp_e(isset($new_typed) && $new_typed !== '' ? (string)$new_typed : $new_identity) ?>"
					placeholder="device id / ip">
				<span class="gp-help"><?= gp_e(gp_t('ovr_identity_help')) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ovr_identity'), $gp_ctl, array('tip' => 'ovr_identity')) ?>
			<div class="gp-field">
				<?= gp_override_ttl_fields(3600) ?>
				<span class="gp-help"><?= gp_e(gp_t('ovr_max_ttl')) ?></span>
			</div>
		</div>
		<div class="gp-row-head gp-ovr-btns"><?= gp_override_buttons() ?></div>
	</form>
	<?= gp_msg('override-add') ?>
	<?php // UX-9: the four notes in one disclosure under the form ?>
	<details class="gp-disclosure" data-ovr="notes">
		<summary><?= gp_e(gp_t('ovr_notes')) ?></summary>
		<dl class="gp-ovr-notes">
			<dt><?= gp_e(gp_t('ovr_deny')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_deny')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_k_challenge')) ?> / <?= gp_e(gp_t('ovr_k_captcha')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_chal')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_allow')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_allow')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_precedence_title')) ?></dt><dd><?= gp_e(gp_t('ovr_precedence')) ?></dd>
		</dl>
	</details>
	</div>
</section>

<?php // Type is one plain select (Any, then the four kinds by name), like Action on the Request log and Type on IP lists; the values stay allow / deny / challenge / captcha. ?>
<?= gp_filter_form_html('overrides', array(
	'kind' => array('ovr_kind', 'is', array_combine(gp_override_kinds(), array_map(function ($k) { return gp_t('ovr_k_' . $k); }, gp_override_kinds())), 'flt_kind', 'select'),
	'identity' => array('ovr_identity', 'is', array(), 'flt_ip')), $filter) ?>

<div class="gp-card card">
	<div class="card-header"><div class="gp-card-title card-title">
		<?= gp_e(gp_t('ovr_title')) ?>
		<?php $lm = isset($list_meta) && is_array($list_meta) ? $list_meta : array('capped' => false); ?>
		<span class="gp-card-sub" data-ovr="count"><?= gp_num(count($items)) ?><?= !empty($lm['capped']) ? '+ (' . gp_e(gp_t('ovr_capped')) . ')' : '' ?></span>
	</div></div>
	<div class="card-body">
	<?= gp_msg('override-list') ?>
	<?php if (!$items): ?>
		<p class="gp-help" data-ovr="empty"><?= gp_e(gp_t($filter ? 'flt_no_match' : 'no_results')) ?></p>
	<?php else: ?>
	<div class="gp-rows">
		<?php foreach ($items as $item): ?>
		<div class="gp-row">
			<div class="gp-row-head">
				<?= gp_override_badge($item['kind']) ?>
				<span class="gp-mono gp-ltr gp-truncate"><?= gp_e($item['identity']) ?></span>
				<span style="margin-inline-start:auto" class="gp-mono">
					<?= gp_e(gp_t('ovr_remaining')) ?>: <?= gp_e(gp_override_expires_text($item['ttl'])) ?>
				</span>
			</div>
			<?php $shared = gp_override_shared_note($item['identity']); echo $shared; ?>
			<?php // One wrapping line of controls (2026.12.13): Look up a visitor, then the time pair, Set time left with its help, then Remove.
			// Each control keeps its own width and one-line label; on a narrow screen whole controls move to the next line, never on top
			// of each other. ?>
			<div class="gp-ovr-acts" data-ovr="row-actions">
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm"
					href="index.php?r=identity&amp;id=<?= gp_u($item['identity']) ?>" aria-label="<?= gp_e(gp_t('id_title') . ': ' . $item['identity']) ?>">
					<?= gp_e(gp_t('id_title')) ?></a>
				<form method="post" action="index.php?r=overrides" class="gp-retime">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="identity" value="<?= gp_e($item['identity']) ?>">
					<input type="hidden" name="kind" value="<?= gp_e($item['kind']) ?>">
					<input type="hidden" name="from" value="list">
					<?= gp_override_ttl_fields(3600, 'ttl', true) ?>
					<span class="gp-retime-go"><button class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" type="submit" name="override" value="retime" aria-label="<?= gp_e(gp_t('ovr_retime') . ': ' . $item['identity']) ?>"><?= gp_e(gp_t('ovr_retime')) ?></button><?= gp_tip('ovr_retime') ?></span>
				</form>
				<form method="post" action="index.php?r=overrides" class="gp-ovr-remove"
					data-confirm="<?= gp_e(gp_t('ovr_clear')) ?>?">
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<input type="hidden" name="identity" value="<?= gp_e($item['identity']) ?>">
					<input type="hidden" name="from" value="list">
					<button class="gp-btn gp-btn-danger gp-btn-sm btn btn-danger btn-sm" type="submit"
						name="override" value="clear" aria-label="<?= gp_e(gp_t('ovr_clear') . ': ' . $item['identity']) ?>"><?= gp_e(gp_t('ovr_clear')) ?></button>
				</form>
			</div>
			<?= gp_msg('ovr-' . gp_row_key($item['identity'])) ?>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
	</div>
</div>
