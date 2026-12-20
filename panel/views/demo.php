<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Demo role dashboard. The only variable is $demo (gp_demo_model(): numbers and fixed words, nothing else).
$kt = array('requests' => 'dash_k_requests', 'allowed' => 'dash_k_allowed', 'challenged' => 'dash_k_challenged', 'blocked' => 'dash_k_blocked', 'limited' => 'dash_k_limited',
	'would_act' => 'dash_k_would', 'challenge_success' => 'dash_k_success', 'rule_hits' => 'dash_k_rules', 'honeypot' => 'dash_k_honeypot', 'degraded' => 'dash_k_degraded');
$ct = array('captcha_shown' => 'dash_c_shown', 'captcha_solved' => 'dash_c_solved', 'captcha_failed' => 'dash_c_failed', 'captcha_expired' => 'dash_c_expired', 'captcha_solve_rate' => 'dash_c_rate');
$pct = array('challenge_success', 'captcha_solve_rate');
$tile = function ($k, $label) use ($demo, $pct) {
	$t = $demo['kpi'][$k];
	$v = $t['cur'] === null ? '—' : (in_array($k, $pct, true) ? gp_num($t['cur'], 1) . '%' : gp_num((int)$t['cur']));
	$chg = $t['change'];
	if (in_array($k, $pct, true) && $t['cur'] !== null && $t['prev'] !== null) { $chg = sprintf('%+.1f pt', $t['cur'] - $t['prev']); }
	return '<div class="gp-kpi"><div class="gp-kpi-label">' . gp_e(gp_t($label)) . '</div><div class="gp-kpi-value">' . gp_e($v) . '</div>'
		. '<div class="gp-kpi-hint">' . ($chg === '' ? '' : gp_e($chg) . ' ' . gp_e(gp_t('dash_vs_prev'))) . '</div></div>';
};
$cap_any = ((float)$demo['kpi']['captcha_shown']['cur'] + (float)$demo['kpi']['captcha_solved']['cur'] + (float)$demo['kpi']['captcha_failed']['cur'] + (float)$demo['kpi']['captcha_expired']['cur']) > 0;
$c = $demo['counts'];
?>
<?php $ov = $demo['overview']; $sum = gp_dash_summary($ov, null); $tzname = date_default_timezone_get() . ' (' . date('T P') . ')'; ?>
<?php ob_start(); ?><span data-dash="head-sub"><?= gp_e($demo['generated'] > 0 ? sprintf(gp_t('dash_head_sub'), gp_age($demo['generated']), $tzname) : sprintf(gp_t('dash_head_nosnap'), $tzname)) ?>
			<?php if ($demo['stale']): ?><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('dash_stale')) ?></span><?php endif; ?></span><?php $dash_sub = ob_get_clean(); ?>
<?= gp_page_header(gp_t('dash_title'), array('class' => 'gp-dhead-p1', 'sub_html' => $dash_sub,
	'actions_html' => '<span class="gp-badge gp-dpill ' . ($demo['protection'] === 'enforcing' ? 'gp-badge-on' : 'gp-badge-warn') . ' badge" data-dash="mode-pill">' . gp_e(gp_t('demo_mode_' . $demo['protection'])) . '</span>')) ?>

<div class="gp-dash">
<section class="gp-dcard gp-dspan-12 gp-dsummary" id="dash-summary" aria-label="<?= gp_e(gp_t('dash_sum_title')) ?>">
	<p class="gp-dsummary-text" data-dash="summary"><?= gp_e($sum[0]) ?></p>
</section>
<section class="gp-dcard gp-dspan-3 gp-dcard4" data-card="all">
	<h2 class="gp-dcard4-label"><?= gp_e(gp_t('dash_c4_all')) ?></h2>
	<p class="gp-dcard4-value"><?= $ov['has'] ? gp_e(gp_num($ov['requests'])) : '—' ?></p>
	<p class="gp-dcard4-sub"><?= $demo['kpi']['requests']['change'] !== '' ? gp_e(sprintf(gp_t('dash_c4_vs'), $demo['kpi']['requests']['change'])) : gp_e(gp_t('dash_period_24h')) ?></p>
</section>
<section class="gp-dcard gp-dspan-3 gp-dcard4" data-card="bots">
	<h2 class="gp-dcard4-label"><?= gp_e(gp_t('dash_c4_bots')) ?></h2>
	<p class="gp-dcard4-value"><?= $ov['has'] ? gp_e(gp_num($ov['bots'])) : '—' ?> <?php if ($ov['has']): ?><span class="gp-dcard4-share"><?= gp_e(sprintf(gp_t('dash_c4_share'), gp_num(100 * $ov['bot_share'], 0) . ' %')) ?></span><?php endif; ?></p>
	<p class="gp-dcard4-sub"><?= gp_e(sprintf(gp_t('dash_c4_would'), gp_num($ov['would']))) ?></p>
	<?php if ($ov['has']): ?><p class="gp-dcard4-sub" data-dash="unverified"><?= gp_e(sprintf(gp_t('dash_c4_unv'), gp_num($ov['unverified']), gp_num(100 * $ov['unverified_share'], 0) . ' %')) ?></p><?php endif; ?>
</section>
<section class="gp-dcard gp-dspan-3 gp-dcard4" data-card="stopped">
	<h2 class="gp-dcard4-label"><?= gp_e(gp_t('dash_c4_stopped')) ?></h2>
	<p class="gp-dcard4-value"><?= $ov['has'] ? gp_e(gp_num($ov['stopped'])) : '—' ?></p>
	<p class="gp-dcard4-sub"><?= gp_e(sprintf(gp_t('dash_c4_stop_parts'), gp_num($ov['blocked']), gp_num($ov['limited']), gp_num($ov['failed']))) ?></p>
</section>
<section class="gp-dcard gp-dspan-3 gp-dcard4" data-card="checks" data-check="<?= gp_e($demo['check']) ?>">
	<h2 class="gp-dcard4-label"><?= gp_e(gp_t('dash_c4_checks')) ?></h2>
	<p class="gp-dcard4-value"><?= gp_e(gp_t($demo['check'] === 'off' ? 'dash_chk_off' : 'dash_chk_on')) ?></p>
	<p class="gp-dcard4-sub"><?= gp_e(gp_t('dash_chk_' . $demo['check'] . '_sub')) ?></p>
</section>
<section class="gp-dcard gp-dspan-12" aria-label="<?= gp_e(gp_t('dash_pc_title')) ?>" id="dash-main">
	<div class="gp-dcard-title"><?= gp_e(gp_t('dash_pc_title')) ?> <span class="gp-card-sub"><?= gp_e(sprintf(gp_t('dash_pc_sub'), date('T P'))) ?></span></div>
	<?php if (!$demo['chart']['h24']): ?><p class="gp-note alert alert-secondary"><?= gp_e(gp_t($demo['generated'] > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?></p><?php else:
		$dlw = count($demo['lastweek']) === count($demo['chart']['h24']) ? $demo['lastweek'] : array();
		gp_tabs_begin('dmain', array('h24' => gp_t('dash_range_24h'), 'd7' => gp_t('dash_range_7d')));
		gp_tab_begin('dmain', 'h24', gp_t('dash_pc_title_24h')); echo '<div class="gp-dchart-wrap gp-pchart-wrap">' . gp_dash_people_chart($demo['chart']['h24'], $dlw, array(), false, 'h24', false) . '</div>' . gp_dash_people_legend((bool)$dlw, false); gp_tab_end();
		gp_tab_begin('dmain', 'd7', gp_t('dash_pc_title_7d')); echo '<div class="gp-dchart-wrap gp-pchart-wrap">' . gp_dash_people_chart($demo['chart']['d7'], array(), array(), true, 'd7', false) . '</div>' . gp_dash_people_legend(false, false); gp_tab_end();
		gp_tabs_end();
	endif; ?>
</section>
</div>

<section aria-label="<?= gp_e(gp_t('dash_24h')) ?>">
	<h2 class="gp-card-title card-title"><?= gp_e(gp_t('dash_24h')) ?> <span class="gp-card-sub"><?= gp_e(gp_t('dash_24h_sub')) ?></span></h2>
	<?php if (!$demo['has_data']): ?><div class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_k_none')) ?></div><?php else: ?>
	<div class="gp-grid-kpi"><?php foreach ($kt as $k => $label) { echo $tile($k, $label); } ?></div>
	<?php endif; ?>
</section>


<?php if ($demo['has_data'] && $cap_any): ?>
<section aria-label="<?= gp_e(gp_t('dash_captcha')) ?>">
	<h2 class="gp-card-title card-title"><?= gp_e(gp_t('dash_captcha')) ?> <span class="gp-card-sub"><?= gp_e(gp_t('dash_24h_sub')) ?></span></h2>
	<div class="gp-grid-kpi"><?php foreach ($ct as $k => $label) { echo $tile($k, $label); } ?></div>
</section>
<?php endif; ?>

<section class="gp-card card" aria-label="<?= gp_e(gp_t('demo_counts')) ?>">
	<div class="card-header"><div class="gp-card-title card-title"><?= gp_e(gp_t('demo_counts')) ?></div></div>
	<div class="card-body">
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('demo_rules')) ?></span><span class="gp-stat-val"><?= gp_num($c['rules_enabled']) ?> / <?= gp_num($c['rules_total']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('demo_lists')) ?></span><span class="gp-stat-val"><?= gp_num($c['lists_enabled']) ?> / <?= gp_num($c['lists_total']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('demo_jobs_ok')) ?></span><span class="gp-stat-val"><?= gp_num($c['jobs_healthy']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('demo_jobs_bad')) ?></span><span class="gp-stat-val <?= $c['jobs_unhealthy'] > 0 ? 'gp-text-bad' : '' ?>"><?= gp_num($c['jobs_unhealthy']) ?></span></div>
	</div>
</section>

<?= gp_dash_chart_words() ?>
<?= gp_dash_chart_script() ?>
