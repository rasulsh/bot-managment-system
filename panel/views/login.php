<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; } ?>
<?php $login_failed = (($login_msg ?? '') !== ''); ?>
<?php // The Metis sign-in page (auth-*): the form on the left with the brand and the theme menu above it, the product on the right. The
      // right-hand panel holds only the panel's own words: its name and the sections of its menu. ?>
<div class="auth-layout gp-login">
	<main class="auth-main gp-main" id="main" tabindex="-1">
		<div class="auth-topbar">
			<span class="auth-brand gp-login-brand"><span class="gp-brand-mark" aria-hidden="true"><i class="bi bi-shield-check"></i></span><span><?= gp_e(gp_t('app_name')) ?></span></span>
			<?php $gp_theme_sm = true; require __DIR__ . '/theme_switch.php'; ?>
		</div>
		<div class="auth-body gp-login-card">
			<div class="auth-heading">
				<h1 class="gp-login-title"><?= gp_e(gp_t('login_title')) ?></h1>
				<p><?= gp_e(gp_t('app_name') . ' — ' . gp_t('app_sub')) ?></p>
			</div>
			<!--gp-msg-top-->
			<?php if (($login_msg ?? '') !== ''): ?>
			<div class="gp-flash gp-flash-error gp-login-msg alert alert-danger py-2 px-3 small" role="alert"><?= gp_e($login_msg) ?></div>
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
	</main>
	<aside class="auth-aside" aria-label="<?= gp_e(gp_t('app_name')) ?>">
		<div class="auth-aside-inner">
			<p class="auth-quote"><?= gp_e(gp_t('app_name') . ' — ' . gp_t('app_sub')) ?></p>
			<ul class="auth-points">
				<?php foreach (array('nav_g_traffic' => array('nav_live', 'nav_logs', 'id_title'), 'nav_g_protection' => array('nav_rules', 'nav_iplists', 'nav_overrides', 'nav_geo'),
					'nav_g_learning' => array('nav_models', 'nav_replay', 'nav_labels'), 'nav_g_system' => array('nav_jobs', 'nav_update', 'nav_audit', 'nav_export')) as $gp_lg => $gp_lp): ?>
				<li><i class="bi bi-check" aria-hidden="true"></i><span><strong><?= gp_e(gp_t($gp_lg)) ?>:</strong> <?= gp_e(implode(' · ', array_map('gp_t', $gp_lp))) ?></span></li>
				<?php endforeach; ?>
			</ul>
		</div>
	</aside>
</div>
