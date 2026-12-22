<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The error page shared by "Page not found" (404) and "Access denied" (403): the brand and the theme menu at the top, one card with the
// code, the title, one sentence, the way to the Dashboard and a few pages of the menu this role may open.
//   $gp_err: array(code, title, text, icon)
$gp_err_links = array();   // route => array(label key, icon)
foreach (array('dashboard' => array('nav_dashboard', 'layout-dashboard'), 'logs' => array('nav_logs', 'activity'), 'rules' => array('nav_rules', 'list-filter'),
	'settings' => array('nav_settings', 'settings'), 'jobs' => array('nav_jobs', 'heart-pulse'), 'account' => array('nav_account', 'user')) as $gp_ek => $gp_ei) {
	if (!empty($user) && gp_acl_allows($role ?? '', $gp_ek, 'GET')) { $gp_err_links[$gp_ek] = $gp_ei; }
}
?>
<div class="g-auth gp-error-page" data-error="<?= (int)$gp_err[0] ?>">
	<div class="g-auth-top"><?php require __DIR__ . '/theme_switch.php'; ?></div>
	<main class="gp-main g-auth-card g-card" id="main" tabindex="-1">
		<a class="g-auth-brand" href="index.php?r=dashboard"><span class="g-mark" aria-hidden="true"><?= gp_icon('shield-check') ?></span><span><?= gp_e(gp_t('app_name')) ?></span></a>
		<!--gp-msg-top-->
		<p class="g-err-status"><span class="g-ic <?= (int)$gp_err[0] === 403 ? 'g-warn' : 'g-blu' ?>" aria-hidden="true"><?= gp_icon($gp_err[3]) ?></span>HTTP <?= (int)$gp_err[0] ?></p>
		<h1 class="gp-page-title"><?= gp_e($gp_err[1]) ?></h1>
		<p class="gp-page-sub g-mut"><?= gp_e($gp_err[2]) ?></p>
		<a class="g-btn g-p g-w" href="index.php?r=dashboard"><?= gp_icon('layout-dashboard') ?><?= gp_e(gp_t('nav_dashboard')) ?></a>
		<?php if (count($gp_err_links) > 1): ?>
		<nav class="g-err-links" aria-labelledby="gp-err-more">
			<h2 id="gp-err-more"><?= gp_e(gp_t('nav_more_all')) ?></h2>
			<ul>
				<?php foreach ($gp_err_links as $gp_ek => $gp_ei): ?>
				<li><a href="index.php?r=<?= gp_e($gp_ek) ?>" data-error-link="<?= gp_e($gp_ek) ?>"><?= gp_icon($gp_ei[1]) ?><?= gp_e(gp_t($gp_ei[0])) ?></a></li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php endif; ?>
	</main>
</div>
