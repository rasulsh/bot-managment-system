<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php // Light / Dark / Auto: a menu behind one button, in the top bar and on the pages without the shell (sign-in, the error pages). It is a
      // <details>, so it opens without the script; the script in layout.php marks the current choice (aria-pressed), stores it and closes
      // the menu. The button shows the icon of the theme in force (CSS). ?>
<details class="g-drop gp-theme" data-gp-dropdown>
	<summary class="g-ib" title="<?= gp_e(gp_t('theme_label')) ?>" aria-label="<?= gp_e(gp_t('theme_label')) ?>"><?= gp_icon('sun', 'g-ti-l') ?><?= gp_icon('moon', 'g-ti-d') ?></summary>
	<div class="g-menu" role="group" aria-label="<?= gp_e(gp_t('theme_label')) ?>">
		<?php foreach (array('light' => array('theme_light', 'sun'), 'dark' => array('theme_dark', 'moon'), 'system' => array('theme_system', 'monitor')) as $gp_tv => $gp_td): ?>
		<button type="button" data-theme-set="<?= $gp_tv ?>" aria-pressed="false"><?= gp_icon($gp_td[1]) ?><?= gp_e(gp_t($gp_td[0])) ?></button>
		<?php endforeach; ?>
	</div>
</details>
