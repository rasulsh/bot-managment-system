<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Autopilot (2026.12.36): one setting, what is in force (or, in Preview, what would have been done over the last 7 days), and what ended.
// Counted by the background job (panel/autopilot.php); this page only reads. The Monitoring operator sees everything and changes nothing.
$ap = is_array($ap ?? null) ? $ap : gp_ap_blank();
$pv = is_array($pv ?? null) ? $pv : array('days' => array(), 'items' => array(), 'at' => 0);
$can_edit = gp_acl_allows($role ?? '', 'autopilot', 'POST');
$mode = $ap['mode'];
$now = time();
$csrf = '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">';
$active = $ap['active'];
uasort($active, function ($a, $b) { return $b['made'] <=> $a['made']; });
$people = $mode === 'preview' ? ($pv['people'] ?? $ap['people']) : $ap['people'];
$who = function (array $a, $from) {
	list($name, $sub) = gp_ap_who($a);
	return '<a class="g-lnk" href="' . gp_e(gp_ap_url($a, $from)) . '"><bdi class="g-ltr" style="overflow-wrap:anywhere">' . gp_e($name) . '</bdi></a><div class="g-mut">' . gp_e($sub) . '</div>';
};
$what = function (array $a) { $w = gp_ap_what($a); return '<span class="g-bd ' . $w[1] . '">' . gp_e($w[0]) . '</span>'; };
$th = function (array $keys) { foreach ($keys as $k) { echo '<th scope="col">' . ($k === '' ? '<span class="sr-only">' . gp_e(gp_t('ap_undo')) . '</span>' : gp_e(gp_t($k))) . '</th>'; } };
// The whole list as a file, for administrators.
$csv = function ($list) use ($can_edit) { return $can_edit ? '<a class="g-btn g-s" href="index.php?r=autopilot&amp;csv=' . $list . '" title="' . gp_e(gp_t('ap_csv_hint')) . '" data-ap-csv="' . $list . '" download>' . gp_e(gp_t('ap_csv')) . '</a>' : ''; };
$cell = function ($key, $v, $cls = '') { return '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . ' data-l="' . gp_e(gp_t($key)) . '">' . $v . '</td>'; };
?>
<div class="g-title">
	<h1><?= gp_e(gp_t('nav_autopilot')) ?></h1><span class="g-mut"><?= gp_e(gp_t('ap_sub')) ?></span>
</div>
<!--gp-after-header-->
<div class="g-stack">
<?= gp_msg('autopilot') ?>

<section class="g-card g-sec" id="ap-mode" data-ap-mode="<?= gp_e($mode) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ap_setting')) ?></h2>
		<div class="g-r">
		<?php if ($can_edit): ?>
			<form class="g-seg" method="post" action="index.php?r=autopilot" role="group" aria-label="<?= gp_e(gp_t('ap_setting')) ?>"><?= $csrf ?>
				<?php foreach (gp_ap_modes() as $m): ?><button type="submit" name="mode" value="<?= gp_e($m) ?>" aria-pressed="<?= $m === $mode ? 'true' : 'false' ?>"><?= gp_e(gp_t('ap_mode_' . $m)) ?></button><?php endforeach; ?>
			</form>
		<?php else: ?><span class="g-bd g-blu"><?= gp_e(gp_t('ap_mode_' . $mode)) ?></span><?php endif; ?>
		</div>
	</div>
	<div class="g-body">
		<p><?= gp_e(gp_t('ap_x_' . $mode)) ?></p>
		<?php if ($mode === 'off' && $active): ?><p class="g-mut"><?= gp_e(gp_t('ap_x_off_active')) ?></p><?php endif; ?>
		<?php if ($no_index ?? false): ?><p class="g-note g-warn" data-ap-noindex><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('ap_noindex')) ?> <a href="index.php?r=jobs"><?= gp_e(gp_t('nav_jobs')) ?></a></span></p><?php endif; ?>
		<?php if ($ap['error'] !== ''): ?><p class="g-note g-warn" data-ap-error><?= gp_icon('triangle-alert') ?><span><?= gp_e(sprintf(gp_t('ap_error'), $ap['error'])) ?></span></p><?php endif; ?>
		<?php if ($mode !== 'off' && !$ap['redis']): ?><p class="g-note g-warn" data-ap-redis><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('ap_redis')) ?></span></p><?php endif; ?>
		<?php if ($mode !== 'off'): ?>
		<div class="g-mut" data-ap-facts style="display:grid;gap:6px;margin-block:8px 14px">
			<?php if ($mode === 'on'): ?><p data-ap-today><?= gp_e(sprintf(gp_t('ap_today'), gp_num($ap['day']['d'] === date('Ymd', $now) ? (int)$ap['day']['n'] : 0), gp_num(GP_AP_DAILY))) ?></p><?php endif; ?>
			<p data-ap-people="<?= gp_e(is_array($people) ? $people['source'] : '') ?>"><?= gp_e(!is_array($people) ? gp_t('ap_people_later') : ($people['limit'] > 0
				? sprintf(gp_t('ap_people_' . $people['source']), gp_num($people['n']), gp_num($people['top']), gp_num($people['week_top']), gp_num($people['limit']), gp_num($people['week_limit']), gp_num($people['n_likely'] ?? 0), gp_num(GP_AP_PEOPLE_SURE)) : sprintf(gp_t('ap_people_few'), gp_num($people['n']), gp_num(GP_AP_PEOPLE_MIN)))) ?><?php if (is_array($people) && ($people['measured'] ?? 0) > $people['limit']) { echo ' <span data-ap-cap>' . gp_e(sprintf(gp_t('ap_people_cap'), gp_num($people['measured']), gp_num($people['week_measured']))) . '</span>'; } ?></p>
			<p data-ap-types="<?= count($ct_on = gp_ct_choices()) ?>"><?= gp_e(count($ct_on) > 1 ? sprintf(gp_t('ap_types_on'), implode(', ', array_map('gp_ct_label', array_values(array_filter(gp_ct_order(), function ($t) use ($ct_on) { return isset($ct_on[$t]); }))))) : gp_t('ap_types_one')) ?> <a class="g-lnk" href="index.php?r=captcha"><?= gp_e(gp_t('nav_captcha')) ?></a></p>
			<p><?= gp_e(gp_t('ap_never')) ?></p>
		</div>
		<?php endif; ?>
		<?php // Clients that solved every type in use: said openly, and nothing is done about them.
		$notype = array_filter($mode === 'preview' ? ($pv['days']['now']['left'] ?? array()) : ($mode === 'on' ? $ap['left'] : array()), function ($l) { return $l['why'] === 'notype'; });
		if ($notype): ?><p class="g-note g-warn" id="ap-notype" data-ap-notype="<?= count($notype) ?>"><?= gp_icon('puzzle') ?><span><?= gp_e(sprintf(gp_t('ap_notype'), gp_plural(count($notype), 'client'))) ?>
			<?php foreach (array_slice(array_values($notype), 0, 10) as $i => $l): $grp = is_array($l['who']); $u = gp_ap_url($grp ? array('g' => $l['who'], 'kind' => 'group', 'who' => '') : array('g' => null) + $l, $now - 7 * 86400); ?><?= $i ? ', ' : '' ?><a class="g-lnk" href="<?= gp_e($u) ?>"><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($grp ? gp_ua_short($l['who']['ua']) : $l['who']) ?></bdi></a><?php endforeach; ?><?= count($notype) > 10 ? ', &hellip;' : '' ?>.</span></p><?php endif; ?>
		<?php if ($can_edit): ?>
		<form method="post" action="index.php?r=autopilot" data-confirm="<?= gp_e(gp_t('ap_all_off_sure')) ?>"><?= $csrf ?>
			<?= gp_sure('<button class="g-btn" type="submit" name="off_all" value="1" data-ap-off-all>' . gp_e(gp_t('ap_all_off')) . '</button>', gp_t('ap_all_off_sure'), gp_t('ap_all_off'), 'g-btn') ?>
		</form>
		<?php endif; ?>
	</div>
</section>

<?php include __DIR__ . '/allowance_card.php'; ?>

<?php if ($mode === 'preview'):
	$days = count(array_diff(array_keys($pv['days']), array('now')));
	$over = array_sum(array_column($pv['days'], 'over')); ?>
<section class="g-card g-sec" id="ap-preview" data-ap-preview="<?= count($pv['items']) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ap_pv_t')) ?></h2><span class="g-r g-mut"><?= $pv['at'] ? gp_e(sprintf(gp_t('ap_pv_at'), gp_age($pv['at']))) : '' ?><?= $pv['items'] ? ' ' . $csv('preview') : '' ?></span></div>
	<?php if (!$pv['days']): ?>
	<div class="g-emp"><span class="g-ic g-blu"><?= gp_icon('clock') ?></span><p><?= gp_e(gp_t('ap_pv_first')) ?></p></div>
	<?php else: ?>
	<div class="g-body">
		<?php if ($days < GP_AP_PREVIEW_DAYS - 1): ?><p class="g-mut" data-ap-progress><?= gp_e(sprintf(gp_t($indexing ?? false ? 'ap_pv_indexing' : 'ap_pv_days'), gp_num($days + 1), gp_num(GP_AP_PREVIEW_DAYS))) ?></p><?php endif; ?>
		<ul data-ap-sums>
		<?php foreach (count(gp_ct_choices()) > 1 ? array(1, 2, 3, 4) : array(1, 2, 3) as $d):
			$l = array_filter($pv['items'], function ($a) use ($d) { return $a['d'] === $d; });
			$t = function ($k) use ($l) { $n = 0; foreach ($l as $a) { $n += (int)$a['stats'][$k]; } return gp_num($n); }; ?>
			<li data-ap-sum="<?= $d ?>"><b><?= gp_e(gp_t('ap_d' . $d)) ?>:</b> <?= gp_e($l ? sprintf(gp_t('ap_pv_sum'), gp_plural(count($l), 'action'), gp_plural((int)str_replace(',', '', $t('visitors')), 'visitor'), $t('passed'), $t('basket'), $t('paid')) : gp_t('ap_pv_nothing')) ?></li>
		<?php endforeach; ?>
		</ul>
		<?php if ($over > 0): ?><p class="g-mut"><?= gp_e(sprintf(gp_t('ap_pv_over'), gp_num($over), gp_num(GP_AP_DAILY))) ?></p><?php endif; ?>
	</div>
	<?php if ($pv['items']): ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ap_pv_t')) ?>"><table class="g-t g-stackt" data-ap-table="preview">
		<thead><tr><?php $th(array('ap_c_who', 'ap_c_would', 'ap_c_why', 'ap_c_visitors', 'ap_c_passed', 'ap_c_basket', 'ap_c_paid')); ?></tr></thead>
		<tbody><?php foreach (array_slice($pv['items'], 0, 100) as $a): ?>
		<tr data-ap-item="<?= gp_e($a['kind']) ?>">
			<td class="g-main-cell"><?= $who($a, $a['from']) ?></td>
			<td><?= $what($a) ?></td>
			<td class="g-wide g-wrap"><?= gp_e(gp_ap_why($a)) ?></td>
			<?php foreach (array('visitors', 'passed', 'basket', 'paid') as $k) { echo $cell('ap_c_' . $k, gp_num($a['stats'][$k])); } ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php if (count($pv['items']) > 100): ?><p class="g-card-foot"><?= gp_e(sprintf(gp_t('ap_more'), gp_num(100), gp_num(count($pv['items'])))) ?></p><?php endif; ?>
	<?php endif; endif; ?>
</section>
<?php endif; ?>

<?php if ($mode === 'on' || $active): ?>
<section class="g-card g-sec" id="ap-active" data-ap-active="<?= count($active) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ap_now_t')) ?> <span class="g-count"><?= gp_num(count($active)) ?></span></h2><?php if ($active): ?><span class="g-r"><?= $csv('active') ?></span><?php endif; ?></div>
	<?php if (!$active): ?>
	<div class="g-emp"><span class="g-ic g-ok"><?= gp_icon('check') ?></span><p><?= gp_e(gp_t('ap_now_none')) ?></p></div>
	<?php else: ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ap_now_t')) ?>"><table class="g-t g-stackt" data-ap-table="active">
		<thead><tr><?php $th(array_merge(array('ap_c_who', 'ap_c_what', 'ap_c_why', 'ap_c_met', 'ap_c_ends'), $can_edit ? array('') : array())); ?></tr></thead>
		<tbody><?php foreach ($active as $key => $a): ?>
		<tr data-ap-item="<?= gp_e($a['kind']) ?>">
			<td class="g-main-cell"><?= $who($a, $a['made']) ?></td>
			<td><?= $what($a) ?></td>
			<td class="g-wide g-wrap"><?= gp_e(gp_ap_why($a)) ?><?= !empty($a['soft']) ? ' ' . gp_e(gp_t('ap_soft')) : '' ?></td>
			<?= $cell('ap_c_met', gp_e(sprintf(gp_t($a['act'] === 'deny' ? 'ap_met_deny' : 'ap_met'), gp_plural($a['hits'], 'request'), gp_plural($a['shown'], 'visitor'), gp_num($a['solved']))), 'g-wrap') ?>
			<?= $cell('ap_c_ends', gp_e(isset($a['undo']) ? gp_t('ap_undo_later') : date('Y-m-d H:i', $a['until'])) . ($a['renewed'] > 0 ? '<div class="g-mut">' . gp_e(sprintf(gp_t('ap_renewed'), gp_plural($a['renewed'], 'time'))) . '</div>' : '')) ?>
			<?php if ($can_edit): ?><td class="g-act"><form method="post" action="index.php?r=autopilot"><?= $csrf ?><input type="hidden" name="key" value="<?= gp_e($key) ?>">
				<button class="g-btn g-s" type="submit" name="undo" value="1" aria-label="<?= gp_e(gp_t('ap_undo') . ': ' . gp_ap_who($a)[0]) ?>"><?= gp_e(gp_t('ap_undo')) ?></button></form></td><?php endif; ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($ap['ended']): ?>
<section class="g-card g-sec" id="ap-ended" data-ap-ended="<?= count($ap['ended']) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ap_end_t')) ?> <span class="g-count"><?= gp_num(count($ap['ended'])) ?></span></h2><span class="g-r"><?= $csv('ended') ?></span></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ap_end_t')) ?>"><table class="g-t g-stackt" data-ap-table="ended">
		<thead><tr><?php $th(array('ap_c_who', 'ap_c_what', 'ap_c_met', 'ap_c_how', 'ap_c_ended')); ?></tr></thead>
		<tbody><?php foreach (array_slice($ap['ended'], 0, 100) as $a): ?>
		<tr data-ap-end="<?= gp_e($a['end']) ?>">
			<td class="g-main-cell"><?= $who($a, $a['made']) ?></td>
			<td><?= $what($a) ?></td>
			<?= $cell('ap_c_met', gp_e(sprintf(gp_t($a['act'] === 'deny' ? 'ap_met_deny' : 'ap_met'), gp_plural($a['hits'], 'request'), gp_plural($a['shown'], 'visitor'), gp_num($a['solved']))), 'g-wrap') ?>
			<td class="g-wide g-wrap"><?= gp_e(gp_t(gp_ap_end_key($a))) ?></td>
			<?= $cell('ap_c_ended', gp_e(date('Y-m-d H:i', $a['ended']))) ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php if (count($ap['ended']) > 100): ?><p class="g-card-foot"><?= gp_e(sprintf(gp_t('ap_more'), gp_num(100), gp_num(count($ap['ended'])))) ?></p><?php endif; ?>
</section>
<?php endif; ?>

<?php $left = $mode === 'preview' ? ($pv['days']['now']['left'] ?? array()) : ($mode === 'on' ? $ap['left'] : array());
if ($left): ?>
<section class="g-card g-sec" id="ap-left" data-ap-left="<?= count($left) ?>">
	<details class="g-body" style="padding-top:16px"><summary><?= gp_e(sprintf(gp_t('ap_left_t'), gp_num(count($left)))) ?></summary>
	<ul><?php foreach ($left as $l): $grp = is_array($l['who']); ?>
		<li><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($grp ? gp_ua_short($l['who']['ua']) : $l['who']) ?></bdi><?= $grp ? ' · ' . gp_e(gp_group_where($l['who'])) : '' ?>: <?= gp_e(gp_t('ap_left_' . $l['why'])) ?></li>
	<?php endforeach; ?></ul></details>
</section>
<?php endif; ?>
<p class="g-mut"><?= gp_docs_link('17-AUTOPILOT.md', '', 'ap_docs') ?></p>
</div>
