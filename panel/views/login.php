<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php $login_failed = (($login_msg ?? '') !== ''); ?>
<?php // The Metis sign-in card (auth-*): the theme switch above it; the brand, the heading, the message and the form inside. ?>
<div class="gp-login">
	<div class="gp-theme-bare"><?php require __DIR__ . '/theme_switch.php'; ?></div>
	<div class="gp-login-card card card-body">
		<div class="gp-login-brand auth-brand">
			<span class="gp-brand-mark" aria-hidden="true"><i class="bi bi-shield-check"></i></span>
			<span class="gp-brand-text"><strong><?= gp_e(gp_t('app_name')) ?></strong><small><?= gp_e(gp_t('app_sub')) ?></small></span>
		</div>
		<div class="auth-heading">
			<h1 class="gp-login-title"><?= gp_e(gp_t('login_title')) ?></h1>
		</div>

		<?php if (($login_msg ?? '') !== ''): ?>
		<div class="gp-flash gp-flash-error gp-login-msg alert alert-danger" role="alert"><?= gp_e($login_msg) ?></div>
		<?php endif; ?>

		<form method="post" action="index.php?r=login" class="gp-form auth-form">
			<input type="hidden" name="csrf" value="<?= gp_e($login_csrf ?? '') ?>">
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="text" name="username" autocomplete="username"
					required<?= $login_failed ? '' : ' autofocus' ?> dir="ltr" value="<?= gp_e($login_user ?? '') ?>">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('login_user'), $gp_ctl) ?>
			<?php $gp_fid = gp_fid(); ob_start(); ?>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input form-control" type="password" name="password"
					autocomplete="current-password" required<?= $login_failed ? ' autofocus' : '' ?> dir="ltr">
			<?php $gp_ctl = ob_get_clean(); ?><?= gp_field($gp_fid, gp_t('login_pass'), $gp_ctl) ?>
			<button class="gp-btn gp-btn-primary gp-btn-block btn btn-primary w-100" type="submit">
				<?= gp_e(gp_t('login_submit')) ?>
			</button>
		</form>
	</div>
</div>
