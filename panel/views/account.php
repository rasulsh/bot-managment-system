<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// My account (any role): the role and the last sign-in, and the form to change your OWN password (current one required).
// Variable: me (the signed-in user's record, no hash).
$when = $me['last_login_at'] > 0 ? date('Y-m-d H:i', (int)$me['last_login_at']) : '';
?>
<div class="g-stack g-narrow">
<div class="g-title"><h1><?= gp_e(gp_t('acc_title')) ?></h1><span class="g-mut"><?= gp_e(gp_t('acc_sub')) ?></span></div>

<section class="g-card g-sec g-pad">
	<dl class="g-kv g-kv-w">
		<dt><?= gp_e(gp_t('usr_username')) ?></dt><dd class="gp-mono"><?= gp_e($me['username']) ?></dd>
		<dt><?= gp_e(gp_t('usr_role')) ?></dt><dd><?= gp_e(gp_users_role_label($me['role'])) ?></dd>
		<dt><?= gp_e(gp_t('usr_last_login')) ?></dt><dd class="gp-mono"><?= gp_e($when) ?></dd>
	</dl>
</section>

<section class="g-card g-sec" id="account-password" aria-labelledby="acc-pw-h">
	<div class="g-ch"><h2 id="acc-pw-h"><?= gp_e(gp_t('acc_password')) ?></h2></div>
	<div class="g-body">
	<form method="post" action="index.php?r=account" class="gp-form" data-allow>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); ?>
		<?= gp_field($f1, gp_t('acc_current'), '<input id="' . gp_e($f1) . '" class="g-inp" type="password" name="current" autocomplete="current-password" required dir="ltr">', array('tip' => 'acc_current')) ?>
		<?= gp_field($f2, gp_t('acc_new'), '<input id="' . gp_e($f2) . '" class="g-inp" type="password" name="new" autocomplete="new-password" minlength="' . (int)GP_USERS_MIN_PASSWORD . '" required dir="ltr">', array('tip' => 'acc_new')) ?>
		<?= gp_field($f3, gp_t('acc_repeat'), '<input id="' . gp_e($f3) . '" class="g-inp" type="password" name="repeat" autocomplete="new-password" minlength="' . (int)GP_USERS_MIN_PASSWORD . '" required dir="ltr">') ?>
		<p class="gp-help"><?= gp_e(gp_t('acc_help')) ?></p>
		<button class="g-btn g-p g-formgo" type="submit" name="do" value="password"><?= gp_e(gp_t('acc_change')) ?></button>
	</form>
	<?= gp_msg('account-password') ?>
	</div>
</section>
</div>
