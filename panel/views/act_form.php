<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The action block of the request panel and the visitor view: Block / CAPTCHA / Check / Allow, a time, Apply. A temporary decision, set
// by the same POST as everywhere else (r=overrides, from=quick), so its message offers Undo.
//
// In: $whos (lang key ovr_q_ip | ovr_q_dev => identity), $act_back (where to return), $ip (for the shared-address note), $role,
// $af_class (the form's class), $af_shared (say when the address is shared), $af_custom (offer a time in minutes).
?>
<?php if ($whos && gp_acl_allows($role ?? '', 'overrides', 'POST')): ?>
<form class="<?= gp_e($af_class) ?>" method="post" action="index.php?r=overrides" data-logs="quick" data-allow>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="from" value="quick">
	<input type="hidden" name="back" value="<?= gp_e($act_back) ?>">
	<?php if (count($whos) > 1): ?>
	<div class="g-seg g-seg-who" role="radiogroup" aria-label="<?= gp_e(gp_t('dw_who')) ?>">
		<?php $first = true; foreach ($whos as $who_k => $who): ?>
		<label><input type="radio" data-who="<?= gp_e($who_k) ?>" name="identity" value="<?= gp_e($who) ?>"<?= $first ? ' checked' : '' ?>><span title="<?= gp_e($who) ?>"><?= gp_e(gp_t($who_k)) ?></span></label>
		<?php $first = false; endforeach; ?>
	</div>
	<?php else: ?>
	<input type="hidden" name="identity" value="<?= gp_e(reset($whos)) ?>">
	<?php endif; ?>
	<div class="g-ab" role="radiogroup" aria-label="<?= gp_e(gp_t('dw_action')) ?>">
		<?php foreach (array('deny' => 'id_deny', 'captcha' => 'id_captcha', 'challenge' => 'dw_check', 'allow' => 'id_allow') as $kind => $label): ?>
		<label><input type="radio" name="override" value="<?= $kind ?>"<?= $kind === 'captcha' ? ' checked' : '' ?>><span class="g-btn g-s g-w"><?= gp_e(gp_t($label)) ?></span></label>
		<?php endforeach; ?>
	</div>
	<div class="g-apply">
		<select class="g-inp" name="ttl" aria-label="<?= gp_e(gp_t('id_ttl')) ?>">
			<?php foreach (gp_override_presets() as $pr): ?><option value="<?= (int)$pr ?>"<?= (int)$pr === 3600 ? ' selected' : '' ?>><?= gp_e(gp_override_ttl_label($pr)) ?></option><?php endforeach; ?>
		</select>
		<button class="g-btn g-p" type="submit" data-apply><?php foreach (array_keys($whos) as $who_k): ?><span class="g-for g-for-<?= gp_e($who_k) ?>"><?= gp_e(gp_t($who_k === 'ovr_q_dev' ? 'dw_apply_dev' : 'dw_apply')) ?></span><?php endforeach; ?></button>
	</div>
	<?php if ($af_custom): // a time of one's own, in minutes: filled in, it replaces the chosen time ?>
	<details class="g-more g-act-custom">
		<summary><?= gp_e(gp_t('ovr_custom')) ?></summary>
		<input class="g-inp g-ltr" type="number" name="ttl_minutes" min="1" max="<?= (int)GP_OVERRIDE_CUSTOM_MAX_MIN ?>" inputmode="numeric" placeholder="<?= gp_e(gp_t('ovr_custom_ph')) ?>" aria-label="<?= gp_e(gp_t('ovr_custom')) ?>">
		<p class="g-mut"><?= gp_e(gp_t('ovr_custom_help') . ' ' . gp_t('ovr_rule_allow')) ?></p>
	</details>
	<?php endif; ?>
	<?php $shared = $af_shared ? gp_override_shared_ip($ip) : null; if ($shared !== null): ?>
	<p class="g-mut" style="margin-top:8px" data-shared-ip="<?= gp_e($shared[0]) ?>"><?= gp_e(str_replace('%s', $shared[1], gp_t('ovr_shared_' . $shared[0])) . ' ' . gp_t('ovr_shared_advice')) ?></p>
	<?php endif; ?>
</form>
<?php endif; ?>
