<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The Metis error page (error-*), shared by "Page not found" (404) and "Access denied" (403): the brand and the theme menu at the top, the
// code, the title, one sentence, the way back to the Dashboard and a few pages of the menu this role may open.
//   $gp_err: array(code, title, text, icon)
$gp_err_links = array();   // route => array(label key, icon)
foreach (array('dashboard' => array('nav_dashboard', 'bi-speedometer2'), 'logs' => array('nav_logs', 'bi-list-ul'), 'rules' => array('nav_rules', 'bi-funnel'),
	'settings' => array('nav_settings', 'bi-gear'), 'jobs' => array('nav_jobs', 'bi-heart-pulse'), 'account' => array('nav_account', 'bi-person-circle')) as $gp_ek => $gp_ei) {
	if (!empty($user) && gp_acl_allows($role ?? '', $gp_ek, 'GET')) { $gp_err_links[$gp_ek] = $gp_ei; }
}
?>
<div class="error-layout gp-error-page" data-error="<?= (int)$gp_err[0] ?>">
	<header class="error-topbar d-flex align-items-center justify-content-between">
		<a class="auth-brand" href="index.php?r=dashboard"><span class="gp-brand-mark" aria-hidden="true"><i class="bi bi-shield-check"></i></span><span><?= gp_e(gp_t('app_name')) ?></span></a>
		<?php $gp_theme_sm = true; require __DIR__ . '/theme_switch.php'; ?>
	</header>
	<main class="error-body gp-main" id="main" tabindex="-1">
		<div class="error-inner">
			<!--gp-msg-top-->
			<p class="error-status"><i class="bi <?= gp_e($gp_err[3]) ?>" aria-hidden="true"></i>HTTP <?= (int)$gp_err[0] ?></p>
			<p class="error-code" aria-hidden="true"><?= (int)$gp_err[0] ?></p>
			<h1 class="error-title gp-page-title"><?= gp_e($gp_err[1]) ?></h1>
			<p class="error-text gp-page-sub"><?= gp_e($gp_err[2]) ?></p>
			<div class="error-actions">
				<a class="gp-btn gp-btn-primary btn btn-primary" href="index.php?r=dashboard"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i><?= gp_e(gp_t('nav_dashboard')) ?></a>
			</div>
			<?php if (count($gp_err_links) > 1): ?>
			<nav class="error-links" aria-labelledby="gp-err-more">
				<h2 id="gp-err-more"><?= gp_e(gp_t('nav_more_all')) ?></h2>
				<ul>
					<?php foreach ($gp_err_links as $gp_ek => $gp_ei): ?>
					<li><a href="index.php?r=<?= gp_e($gp_ek) ?>" data-error-link="<?= gp_e($gp_ek) ?>"><i class="bi <?= gp_e($gp_ei[1]) ?>" aria-hidden="true"></i><?= gp_e(gp_t($gp_ei[0])) ?></a></li>
					<?php endforeach; ?>
				</ul>
			</nav>
			<?php endif; ?>
		</div>
	</main>
</div>
