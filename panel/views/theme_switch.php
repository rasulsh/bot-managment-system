<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php // Light / Dark / Auto: a menu behind one button, as in the Metis header (2026.12.17). It is a <details>, so it opens without the script; the
      // script in layout.php marks the current choice (aria-pressed, .active), stores it and closes the menu. The button shows the icon of
      // the stored choice (CSS on html[data-theme]). $gp_theme_sm: the small outlined button of the sign-in and error pages. ?>
<details class="dropdown gp-theme" data-gp-dropdown>
	<summary class="btn btn-outline-secondary<?= !empty($gp_theme_sm) ? ' btn-sm' : '' ?> gp-theme-toggle" title="<?= gp_e(gp_t('theme_label')) ?>" aria-label="<?= gp_e(gp_t('theme_label')) ?>">
		<i class="bi bi-sun gp-ti gp-ti-light" aria-hidden="true"></i><i class="bi bi-moon-stars gp-ti gp-ti-dark" aria-hidden="true"></i><i class="bi bi-circle-half gp-ti gp-ti-system" aria-hidden="true"></i>
	</summary>
	<ul class="dropdown-menu dropdown-menu-end gp-theme-menu" role="group" aria-label="<?= gp_e(gp_t('theme_label')) ?>">
		<li><h6 class="dropdown-header"><?= gp_e(gp_t('theme_label')) ?></h6></li>
		<li><button type="button" class="dropdown-item gp-theme-btn" data-theme-set="light" aria-pressed="false"><i class="bi bi-sun me-2" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_light')) ?></span></button></li>
		<li><button type="button" class="dropdown-item gp-theme-btn" data-theme-set="dark" aria-pressed="false"><i class="bi bi-moon-stars me-2" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_dark')) ?></span></button></li>
		<li><button type="button" class="dropdown-item gp-theme-btn active" data-theme-set="system" aria-pressed="true"><i class="bi bi-circle-half me-2" aria-hidden="true"></i><span class="gp-theme-label"><?= gp_e(gp_t('theme_system')) ?></span></button></li>
	</ul>
</details>
