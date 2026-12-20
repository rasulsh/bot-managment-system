<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// System -> Export (2026.12.16): one JSON file with every setting and the key reports, for analysis with AI tools. Admin only (acl.php).
// The form POSTs to the same route; panel/export.php builds the file in that request and sends it as a download. The form has data-no-lock:
// the answer is a download, not a new page, so the button must not stay locked after the file arrives.
$windows = isset($windows) && is_array($windows) ? $windows : gp_export_windows();
?>
<?= gp_page_header(gp_t('exp_title'), array('sub' => gp_t('exp_sub'))) ?>

<section class="gp-card card" id="export-file" data-export="card">
	<div class="card-header"><h2 class="gp-card-title card-title"><?= gp_e(gp_t('exp_card')) ?></h2></div>
	<div class="card-body">
	<ul class="gp-err-list" data-export="about">
		<li><?= gp_e(gp_t('exp_about_what')) ?></li>
		<li><?= gp_e(gp_t('exp_about_secrets')) ?></li>
		<li><?= gp_e(gp_t('exp_about_mask')) ?></li>
		<li><?= gp_e(gp_t('exp_about_moment')) ?></li>
	</ul>
	<form method="post" action="index.php?r=export" class="gp-form" data-no-lock data-export="form">
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<fieldset class="gp-choices gp-choices-2" data-export="window">
			<legend class="gp-label form-label"><?= gp_e(gp_t('exp_window')) ?></legend>
			<?php foreach ($windows as $w): ?>
			<label class="gp-choice"><input type="radio" name="window" value="<?= gp_e($w) ?>"<?= $w === '24h' ? ' checked' : '' ?>>
				<span class="gp-choice-t"><?= gp_e(gp_t('exp_window_' . $w)) ?></span><span class="gp-choice-s"><?= gp_e(gp_t('exp_window_' . $w . '_sub')) ?></span></label>
			<?php endforeach; ?>
		</fieldset>
		<div class="gp-field">
			<input type="hidden" name="mask" value="0">
			<label class="gp-check"><input type="checkbox" name="mask" value="1" checked class="form-check-input" data-export="mask"><span><?= gp_e(gp_t('exp_mask')) ?></span></label>
			<span class="gp-help"><?= gp_e(gp_t('exp_mask_help')) ?></span>
		</div>
		<?= gp_button(gp_t('exp_button'), 'primary', array('attrs' => array('data-export' => 'submit'))) ?>
		<p class="gp-help" data-export="name"><?= gp_e(sprintf(gp_t('exp_file_help'), 'bot-guard-export-' . date('Ymd-Hi') . '.json')) ?></p>
	</form>
	<?= gp_msg('export-file') ?>
	</div>
</section>
