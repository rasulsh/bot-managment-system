<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php // Light / Dark / Auto: a Bootstrap button group. The script in layout.php marks the current choice (aria-pressed, .active) and stores it. ?>
<div class="gp-theme btn-group btn-group-sm" role="group" aria-label="<?= gp_e(gp_t('theme_label')) ?>">
	<button type="button" class="gp-theme-btn btn btn-outline-secondary" data-theme-set="light" aria-pressed="false" title="<?= gp_e(gp_t('theme_light')) ?>"><i class="bi bi-sun" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_light')) ?></span></button>
	<button type="button" class="gp-theme-btn btn btn-outline-secondary" data-theme-set="dark" aria-pressed="false" title="<?= gp_e(gp_t('theme_dark')) ?>"><i class="bi bi-moon-stars" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_dark')) ?></span></button>
	<button type="button" class="gp-theme-btn btn btn-outline-secondary active" data-theme-set="system" aria-pressed="true" title="<?= gp_e(gp_t('theme_system')) ?>"><i class="bi bi-circle-half" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_system')) ?></span></button>
</div>
