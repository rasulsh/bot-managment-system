<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// My account (any role): the role and the last sign-in, and the form to change your OWN password (current one required).
// Variable: me (the signed-in user's record, no hash).
$when = $me['last_login_at'] > 0 ? date('Y-m-d H:i', (int)$me['last_login_at']) : '';
?>
<?= gp_page_header(gp_t('acc_title'), array('sub' => gp_t('acc_sub'))) ?>

<section class="gp-card card card-body">
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('usr_username')) ?></span><span class="gp-stat-val gp-mono"><?= gp_e($me['username']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('usr_role')) ?></span><span class="gp-stat-val"><?= gp_e(gp_users_role_label($me['role'])) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('usr_last_login')) ?></span><span class="gp-stat-val gp-mono"><?= gp_e($when) ?></span></div>
</section>

<section class="gp-card card" id="account-password">
	<div class="card-header"><h2 class="gp-card-title card-title"><?= gp_e(gp_t('acc_password')) ?></h2></div>
	<div class="card-body">
	<form method="post" action="index.php?r=account" class="gp-form" data-allow>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); ?>
		<?= gp_field($f1, gp_t('acc_current'), '<input id="' . gp_e($f1) . '" class="gp-input form-control" type="password" name="current" autocomplete="current-password" required dir="ltr">', array('tip' => 'acc_current')) ?>
		<?= gp_field($f2, gp_t('acc_new'), '<input id="' . gp_e($f2) . '" class="gp-input form-control" type="password" name="new" autocomplete="new-password" minlength="' . (int)GP_USERS_MIN_PASSWORD . '" required dir="ltr">', array('tip' => 'acc_new')) ?>
		<?= gp_field($f3, gp_t('acc_repeat'), '<input id="' . gp_e($f3) . '" class="gp-input form-control" type="password" name="repeat" autocomplete="new-password" minlength="' . (int)GP_USERS_MIN_PASSWORD . '" required dir="ltr">') ?>
		<p class="gp-help"><?= gp_e(gp_t('acc_help')) ?></p>
		<?= gp_button(gp_t('acc_change'), 'primary', array('name' => 'do', 'value' => 'password')) ?>
	</form>
	<?= gp_msg('account-password') ?>
	</div>
</section>
