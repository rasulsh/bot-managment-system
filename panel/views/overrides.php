<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Temporary decisions: block, check or allow one address or one device for a limited time. The page is what a person on the phone
// with a customer needs: one line to decide, then what is in force now. Allow is ungated and deny is gated; the notes say so.
$shadow = isset($shadow) && is_array($shadow) ? $shadow : array();
$new_identity = isset($new_identity) ? (string)$new_identity : '';
$lm = isset($list_meta) && is_array($list_meta) ? $list_meta : array('capped' => false);
$ovr_can = gp_acl_allows($role ?? 'admin', 'overrides', 'POST');     // a read-only role gets no control that only looks usable
?>
<div class="g-stack">
<div class="g-title"><h1><?= gp_e(gp_t('ovr_title')) ?></h1></div>
<?php if (!$redis_up): ?><div class="g-note g-warn" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('err_redis')) ?></span></div><?php endif; ?>
<?php foreach ($shadow as $sid => $slist): ?>
<div class="g-note g-warn" role="alert" data-shadow="<?= gp_e($sid) ?>"><?= gp_icon('triangle-alert') ?><span><span class="gp-mono gp-ltr"><?= gp_e($sid) ?></span>: <?= gp_e(str_replace('%s', $slist, gp_t('ovr_deny_shadowed'))) ?>
	<a href="index.php?r=iplists&amp;list=<?= gp_u($slist) ?>#ipl-entries"><?= gp_e(gp_t('ovr_shadow_link')) ?></a></span></div>
<?php endforeach; ?>

<section class="g-card g-sec" id="override-add" aria-labelledby="override-add-h">
	<div class="g-ch"><h2 id="override-add-h"><?= gp_e(gp_t('ovr_add')) ?></h2><span class="g-mut" data-ovr-immediate><?= gp_e(gp_t('ovr_immediate')) ?></span></div>
	<div class="g-body">
	<?= $new_identity !== '' ? gp_override_shared_note($new_identity) : '' ?>
	<form method="post" action="index.php?r=overrides" class="gp-form g-newdec">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<div class="g-newdec-f">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr g-inp" type="text" name="identity" required value="<?= gp_e(isset($new_typed) && $new_typed !== '' ? (string)$new_typed : $new_identity) ?>"
					placeholder="203.0.113.7" autocomplete="off" spellcheck="false">
				<span class="gp-help"><?= gp_e(gp_t('ovr_identity_help')) ?></span>
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('ovr_identity'), $gp_ctl, array('tip' => 'ovr_identity')) ?>
			<div class="gp-field"><?= gp_override_ttl_fields(3600) ?></div>
			<?php $ct_sel = gp_override_type_select('ctype', '', isset($new_ctype) ? (string)$new_ctype : '');
			if ($ct_sel !== ''): ?><div class="gp-field" data-ovr="ctype"><label class="gp-label"><?= gp_e(gp_t('ct_type')) ?><?= $ct_sel ?></label><span class="gp-help"><?= gp_e(gp_t('ct_ovr_help')) ?></span><?= (string)$new_identity !== '' ? gp_ct_else_note(gp_identity_canon((string)$new_identity)) : '' ?></div><?php endif; ?>
		</div>
		<div class="gp-row-head gp-ovr-btns"><?= gp_override_buttons() ?></div>
	</form>
	<?= gp_msg('override-add') ?>
	<?php // UX-9: the four notes in one disclosure under the form ?>
	<details class="gp-disclosure" data-ovr="notes">
		<summary><?= gp_e(gp_t('ovr_notes')) ?></summary>
		<dl class="g-kvl">
			<dt><?= gp_e(gp_t('ovr_deny')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_deny')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_k_challenge')) ?> / <?= gp_e(gp_t('ovr_k_captcha')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_chal')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_allow')) ?></dt><dd><?= gp_e(gp_t('ovr_rule_allow')) ?></dd>
			<dt><?= gp_e(gp_t('ovr_precedence_title')) ?></dt><dd><?= gp_e(gp_t('ovr_precedence')) ?> <?= gp_e(gp_t('ovr_max_ttl')) ?></dd>
		</dl>
	</details>
	</div>
</section>

<section class="g-card g-sec" id="override-list" aria-labelledby="override-list-h">
	<div class="g-ch"><h2 id="override-list-h"><?= gp_e(gp_t('ovr_in_force')) ?></h2>
		<span class="g-count" data-ovr="count"><?= gp_num(count($items)) ?><?= !empty($lm['capped']) ? '+ (' . gp_e(gp_t('ovr_capped')) . ')' : '' ?></span></div>
	<?= gp_msg('override-list') ?>
	<details class="g-fold"<?= $filter ? ' open' : '' ?>><summary><?= gp_e(gp_t('ovr_find')) ?></summary>
		<?php // Type is one plain select (Any, then the four kinds by name); the values stay allow / deny / challenge / captcha. ?>
		<?= gp_filter_form_html('overrides', array(
			'kind' => array('ovr_kind', 'is', array_combine(gp_override_kinds(), array_map(function ($k) { return gp_t('ovr_k_' . $k); }, gp_override_kinds())), 'flt_kind', 'select'),
			'identity' => array('ovr_identity', 'is', array(), 'flt_ip')), $filter) ?>
	</details>
	<?php if (!$items): ?>
		<p class="g-emp" data-ovr="empty"><?= gp_e(gp_t($filter ? 'flt_no_match' : 'no_results')) ?></p>
	<?php else: ?>
	<ul class="g-decs">
		<?php $kind_cls = array('allow' => 'g-ok', 'deny' => 'g-bad', 'challenge' => 'g-warn', 'captcha' => 'g-blu');
		foreach ($items as $item): $kind = isset($kind_cls[gp_override_base($item['kind'])]) ? gp_override_base($item['kind']) : 'deny'; ?>
		<li class="g-dec" data-decision="<?= gp_e($item['identity']) ?>">
			<a class="g-dec-h" href="index.php?r=identity&amp;id=<?= gp_u($item['identity']) ?>">
				<span class="g-bd <?= $kind_cls[$kind] ?>"><?= gp_e(gp_override_kind_label($kind === 'captcha' ? $item['kind'] : $kind)) ?></span><?php if (gp_ct_off(gp_override_type($item['kind']))): ?> <span class="g-bd g-warn" data-ct-off><?= gp_e(gp_t('ct_off_badge')) ?></span><?php endif; ?>
				<span class="g-dec-who"><b class="gp-mono gp-ltr"><?= gp_e($item['identity']) ?></b>
					<span class="g-sub"><?= gp_e(gp_override_expires_text($item['ttl'])) ?></span></span>
			</a>
			<?php // The row opens the visitor; "Change time" opens its form on a line of its own; Remove is in the menu. ?>
			<div class="gp-ovr-acts" data-ovr="row-actions">
				<?php if ($ovr_can): ?>
				<details class="g-retime">
					<summary class="gp-btn gp-btn-ghost gp-btn-sm" aria-label="<?= gp_e(gp_t('ovr_change_time') . ': ' . $item['identity']) ?>"><?= gp_e(gp_t('ovr_change_time')) ?></summary>
					<form method="post" action="index.php?r=overrides" class="gp-retime">
						<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
						<input type="hidden" name="identity" value="<?= gp_e($item['identity']) ?>">
						<input type="hidden" name="kind" value="<?= gp_e($item['kind']) ?>">
						<input type="hidden" name="from" value="list">
						<?= gp_override_ttl_fields(3600, 'ttl', true) ?>
						<span class="gp-retime-go"><button class="gp-btn gp-btn-ghost gp-btn-sm" type="submit" name="override" value="retime" aria-label="<?= gp_e(gp_t('ovr_retime') . ': ' . $item['identity']) ?>"><?= gp_e(gp_t('ovr_retime')) ?></button><?= gp_tip('ovr_retime') ?></span>
					</form>
				</details>
				<?php endif; ?>
				<?php $menu = array(gp_row_menu_link(gp_t('id_title'), 'index.php?r=identity&id=' . gp_u($item['identity']), gp_t('id_title') . ': ' . $item['identity']));
				if ($ovr_can) {
					$menu[] = 'divider';
					$menu[] = gp_row_menu_post(gp_t('ovr_clear'), 'index.php?r=overrides', array('identity' => $item['identity'], 'from' => 'list'), array('override', 'clear'),
						array('confirm' => sprintf(gp_t('ovr_clear_confirm'), gp_t('ovr_k_' . $kind), $item['identity']), 'danger' => true, 'aria' => gp_t('ovr_clear') . ': ' . $item['identity']));
				}
				echo gp_row_menu($item['identity'], $menu); ?>
			</div>
			<?php echo gp_override_shared_note($item['identity']); ?>
			<?= gp_msg('ovr-' . gp_row_key($item['identity'])) ?>
		</li>
		<?php endforeach; ?>
	</ul>
	<?php endif; ?>
</section>
</div>
