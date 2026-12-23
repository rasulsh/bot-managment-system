<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php $login_failed = (($login_msg ?? '') !== ''); ?>
<?php // Sign-in: the product's name, one card with the form, the theme menu in the corner. ?>
<main class="g-auth gp-main gp-login" id="main" tabindex="-1">
	<div class="g-auth-top"><?php require __DIR__ . '/theme_switch.php'; ?></div>
	<div class="g-card g-auth-card gp-login-card">
		<div class="g-auth-brand gp-login-brand"><span class="g-mark"><?= gp_icon('shield-check') ?></span><span><?= gp_e(gp_t('app_name')) ?></span></div>
		<h1 class="gp-login-title"><?= gp_e(gp_t('login_title')) ?></h1>
		<!--gp-msg-top-->
		<?php if (($login_msg ?? '') !== ''): ?>
		<div class="g-note g-bad gp-flash gp-flash-error gp-login-msg" role="alert"><?= gp_icon('triangle-alert') ?><span><?= gp_e($login_msg) ?></span></div>
		<?php endif; ?>
		<form method="post" action="index.php?r=login" class="gp-form">
			<input type="hidden" name="csrf" value="<?= gp_e($login_csrf ?? '') ?>">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="text" name="username" autocomplete="username"
					required<?= $login_failed ? '' : ' autofocus' ?> dir="ltr" value="<?= gp_e($login_user ?? '') ?>">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('login_user'), $gp_ctl) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="g-inp" type="password" name="password"
					autocomplete="current-password" required<?= $login_failed ? ' autofocus' : '' ?> dir="ltr">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('login_pass'), $gp_ctl) ?>
			<button class="g-btn g-p g-w" type="submit"><?= gp_e(gp_t('login_submit')) ?></button>
		</form>
	</div>
</main>
