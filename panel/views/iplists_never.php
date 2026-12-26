<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The never-check list on the IP lists page (included from iplists.php): paths and query parameters the guard skips completely.
// These are three settings; the form posts to the Settings handler, which saves only what changed (gp_settings_read_post) and
// refuses a field that changed elsewhere since this page was opened. from=iplists brings the reader back here.
$nv_can = gp_acl_allows($role ?? 'admin', 'settings', 'POST');
$nv_keys = array('exempt_paths' => array('lbl_exempt_paths', 'nv_paths', '/checkout/callback'), 'exempt_params' => array('lbl_exempt_params', 'nv_params', 'route: payment/, api/'),
	'exempt_params_paths' => array('lbl_exempt_params_paths', 'nv_params_paths', '/index.php'));
?>
<section class="g-card g-sec" id="ipl-never" data-part="never" aria-labelledby="ipl-never-h">
	<div class="g-ch"><h2 id="ipl-never-h"><?= gp_e(gp_t('nav_exempt')) ?></h2><span class="g-mut"><?= gp_e(gp_t('nv_help')) ?></span></div>
	<?= gp_msg('ipl-never') ?>
	<div class="g-body">
	<?php if ($nv_can): ?>
	<form method="post" action="index.php?r=settings" class="g-form" data-ipl="never-form" data-gp-form>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<input type="hidden" name="action" value="save">
		<input type="hidden" name="from" value="iplists">
		<div class="g-never">
		<?php foreach ($nv_keys as $k => $d): $text = (string)$never['text'][$k]; $fid = 'nv-' . str_replace('_', '-', $k); ?>
			<div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($fid) ?>"><?= gp_e(gp_t($d[1])) ?></label><?= gp_tip('set_' . $k, $k) ?></span>
				<input type="hidden" name="orig[<?= gp_e($k) ?>]" value="<?= gp_e($text) ?>">
				<textarea id="<?= gp_e($fid) ?>" class="gp-textarea gp-ltr" name="f[<?= gp_e($k) ?>]" rows="<?= min(12, max(4, substr_count($text, "\n") + 2)) ?>" spellcheck="false" placeholder="<?= gp_e($d[2]) ?>"><?= gp_e($text) ?></textarea>
				<span class="gp-help"><?= gp_e(gp_t('help_' . $k)) ?></span>
				<?php if ($k === 'exempt_paths' && ($raw = gp_paths_unencoded(gp_lines_to_list($text)))): ?><p class="g-note g-warn" data-never="unencoded"><?= gp_e(sprintf(gp_t('nv_path_encoded'), implode(', ', array_slice($raw, 0, 4)))) ?></p><?php endif; ?>
				<?= gp_config_risk_notes($k, gp_effective_value(gp_effective_config(), $k)) ?>
			</div>
		<?php endforeach; ?>
		</div>
		<button class="g-btn g-s" type="submit" name="save_never" value="1"><?= gp_e(gp_t('save')) ?></button>
	</form>
	<?php else: ?>
	<div class="g-never" data-readonly-never>
		<?php foreach ($nv_keys as $k => $d): $lines = gp_lines_to_list((string)$never['text'][$k]); ?>
		<div><h3><?= gp_e(gp_t($d[1])) ?></h3>
			<?php if ($lines): ?><ul class="g-chiplist"><?php foreach ($lines as $line): ?><li class="gp-ltr"><?= gp_e($line) ?></li><?php endforeach; ?></ul>
			<?php else: ?><p class="g-mut"><?= gp_e(gp_t('nv_none')) ?></p><?php endif; ?></div>
		<?php endforeach; ?>
	</div>
	<p class="g-mut" data-readonly-note><?= gp_e(gp_t('readonly_note')) ?></p>
	<?php endif; ?>
	</div>
</section>
