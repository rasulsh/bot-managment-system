<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The reading allowance on the Autopilot page (2026.12.42): its setting, the numbers it counts against, whom it asked and stopped (or would
// have, in Preview), and the price watchers with their evidence. Counted by the background job (panel/allowance.php); this only reads.
// Uses $csrf, $can_edit, $th, $cell and $csv of views/autopilot.php.
$al = is_array($al ?? null) ? $al : gp_al_blank();
$al_mode = gp_al_mode();
$al_c = gp_cfg()['allowance'];
$al_pe = $al['people'];
$al_lim = is_array($al_pe) ? gp_al_limits($al_pe) : array('product' => 0, 'listing' => 0);
$al_packs = gv_al_packs(gp_cfg());
$al_items = array();
if ($al_mode === 'on') { $al_items = $al['active']; }
elseif ($al_mode === 'preview') { foreach ($al['days'] as $x) { $al_items = array_merge($al_items, $x['items']); } }
$al_who = function (array $a) use ($now) {
	$u = 'index.php?r=logs&from=' . rawurlencode(date('Y-m-d\TH:i', isset($a['day']) ? strtotime($a['day']) : $now - 86400)) . ($a['dev'] !== '' ? '&dev=' . rawurlencode($a['dev']) : '&ip=' . rawurlencode($a['ip']));
	return '<a class="g-lnk" href="' . gp_e($u) . '"><bdi class="g-ltr" style="overflow-wrap:anywhere">' . gp_e($a['dev'] !== '' ? $a['dev'] : $a['ip']) . '</bdi></a><div class="g-mut">'
		. gp_e(($a['dev'] !== '' ? $a['ip'] . ' · ' : '') . gp_ua_short($a['ua']) . ($a['asn'] ? ' · ' . gp_net_name($a['asn']) : '')) . '</div>';
};
$al_undo = function ($id, $name) use ($csrf) {
	return '<td class="g-act"><form method="post" action="index.php?r=autopilot">' . $csrf . '<input type="hidden" name="al_undo" value="' . gp_e($id) . '"><button class="g-btn g-s" type="submit" aria-label="' . gp_e(gp_t('ap_undo') . ': ' . $name) . '">' . gp_e(gp_t('ap_undo')) . '</button></form></td>';
};
$al_basket = function (array $a) { return $a['basket'] ? sprintf(gp_t($a['added'] === null ? 'al_basket_n' : 'al_basket'), gp_num($a['added'] ?? 0), gp_num($a['basket'])) : '—'; };
?>
<section class="g-card g-sec" id="al" data-al-mode="<?= gp_e($al_mode) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('al_t')) ?></h2>
		<div class="g-r">
		<?php if ($can_edit): ?>
			<form class="g-seg" method="post" action="index.php?r=autopilot" role="group" aria-label="<?= gp_e(gp_t('al_t')) ?>"><?= $csrf ?>
				<?php foreach (gp_ap_modes() as $m): ?><button type="submit" name="al_mode" value="<?= gp_e($m) ?>" aria-pressed="<?= $m === $al_mode ? 'true' : 'false' ?>"><?= gp_e(gp_t('ap_mode_' . $m)) ?></button><?php endforeach; ?>
			</form>
		<?php else: ?><span class="g-bd g-blu"><?= gp_e(gp_t('ap_mode_' . $al_mode)) ?></span><?php endif; ?>
		</div>
	</div>
	<div class="g-body">
		<p><?= gp_e(gp_t('al_x')) ?></p>
		<p><?= gp_e(gp_t('al_x_' . $al_mode)) ?></p>
		<?php if ($al['error'] !== ''): ?><p class="g-note g-warn" data-al-error><?= gp_icon('triangle-alert') ?><span><?= gp_e(sprintf(gp_t('ap_error'), $al['error'])) ?></span></p><?php endif; ?>
		<?php if ($al_mode !== 'off'): ?>
		<ul class="g-lines" data-al-facts data-al-free="<?= $al_lim['product'] ?>|<?= $al_lim['listing'] ?>">
			<?php if (!is_array($al_pe)): ?><li><?= gp_e(gp_t('ap_people_later')) ?></li>
			<?php else: foreach (array('product', 'listing') as $k): ?><li><?php $al_m = (int)($al_pe[$k]['measured'] ?? $al_pe[$k]['limit']); $al_l = $al_lim[$k];
				echo gp_e($al_m <= 0 ? gp_t('al_free_few_' . $k) : ($al_l < $al_m ? sprintf(gp_t('al_free_cap_' . $k), gp_num($al_l), gp_num($al_m), gp_num($al_pe[$k]['top'])) : sprintf(gp_t('al_free_' . $k), gp_num($al_l), gp_num($al_pe[$k]['top'])))); ?></li><?php endforeach;
			foreach (array('product', 'listing') as $k): foreach (gp_al_side_words($al_pe[$k]['sides'] ?? array(), $k) as $al_x): ?><li data-al-side="<?= $k ?>"><?= gp_e($al_x) ?></li><?php endforeach; endforeach; endif; ?>
			<li><?= gp_e($al_packs ? sprintf(gp_t('al_buys'), implode(', ', array_map('gp_num', $al_packs))) : gp_t('al_buys_none')) ?></li>
			<li data-al-same="<?= (int)($al_pe['same']['limit'] ?? 0) ?>"><?= gp_e(is_array($al_pe) && $al_pe['same']['limit'] > 0 ? sprintf(gp_t('al_watch_x'), gp_num($al_pe['same']['limit']), gp_num(GP_AL_SAME_DAYS), gp_num(GP_AL_DAYS), gp_num($al_pe['same']['top']), gp_num($al_c['watcher_products']), gp_num($al_c['watcher_listings'])) : gp_t('al_watch_few')) ?></li>
			<?php if (isset($al_pe['same']['all'])): $al_b = $al_pe['same']['all']; ?><li data-al-back><?= gp_e(sprintf(gp_t('al_back'), gp_num($al_b[5] ?? 0), gp_num($al_b[10] ?? 0), gp_num($al_b[GP_AL_SAME_MIN] ?? 0), gp_num(GP_AL_SAME_MIN))) ?></li><?php endif; ?>
			<li><?= gp_e(sprintf(gp_t('al_pool'), gp_num($al_c['pool']))) ?></li>
			<li><?= gp_e(gp_t('al_counts')) ?></li>
			<li><?= gp_e(gp_t('al_never')) ?></li>
			<li><a class="g-lnk" href="index.php?r=settings#set-allowance"><?= gp_e(gp_t('al_settings')) ?></a></li>
		</ul>
		<?php endif; ?>
		<?php if ($al_mode === 'preview'): $sum = function ($k) use ($al) { return gp_num(array_sum(array_column($al['days'], $k))); }; ?>
		<?php if (!$al['days']): ?><p data-al-first><?= gp_e(gp_t(is_array($al_pe) && !array_filter($al['limits'] ?? array()) ? 'al_pv_few' : 'ap_pv_first')) ?></p>
		<?php else: ?><p data-al-sum><b><?= gp_e(sprintf(gp_t('al_pv_sum'), gp_num(count($al['days'])), $sum('clients'), $sum('asked'), $sum('stopped'), $sum('basket'), $sum('paid'))) ?></b></p><?php endif; endif; ?>
	</div>
	<?php if ($al_items): $al_day = $al_mode === 'preview'; ?>
	<div class="g-ch"><h3><?= gp_e(gp_t($al_day ? 'al_pv_t' : 'al_on_t')) ?></h3><span class="g-r"><?= $csv('allowance') ?></span></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t($al_day ? 'al_pv_t' : 'al_on_t')) ?>"><table class="g-t g-stackt" data-al-table="<?= $al_day ? 'preview' : 'active' ?>">
		<thead><tr><?php $th(array_merge($al_day ? array('al_c_day') : array(), array('ap_c_who', 'al_c_result', 'al_c_products', 'al_c_listings', 'al_c_asked', 'al_c_refused', 'al_c_basket'), $al_day ? array('ap_c_paid') : array(), $can_edit ? array('') : array())); ?></tr></thead>
		<tbody><?php foreach (array_slice($al_items, 0, 100) as $a): ?>
		<tr data-al-item="<?= $a['watch'] ? 'watch' : (($a['stop'] ?? $a['refused']) ? 'stop' : 'ask') ?>">
			<?php if ($al_day) { echo $cell('al_c_day', gp_e(gp_al_day_words($a['day']))); } ?>
			<td class="g-main-cell"><?= $al_who($a) ?><?= is_array($a['same']) ? '<div class="g-mut g-wrap">' . gp_e(gp_al_same_words($a['same'])) . '</div>' : '' ?></td>
			<td><span class="g-bd <?= ($a['stop'] ?? $a['refused']) ? 'g-bad' : 'g-warn' ?>"><?= gp_e(gp_t($a['watch'] ? 'al_r_watch' : (($a['stop'] ?? $a['refused']) ? 'al_r_stop' : 'al_r_ask'))) ?></span></td>
			<?php foreach (array('products' => 'product', 'listings' => 'listing', 'asked' => 'asked', 'refused' => 'refused') as $h => $k) { echo $cell('al_c_' . $h, gp_num($a[$k])); }
			echo $cell('al_c_basket', gp_e($al_basket($a)));
			if ($al_day) { echo $cell('ap_c_paid', gp_e(gp_t($a['paid'] ? 'yes' : 'no'))); }
			if ($can_edit) { echo $al_undo($a['id'], $a['dev'] !== '' ? $a['dev'] : $a['ip']); } ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php if (count($al_items) > 100): ?><p class="g-card-foot"><?= gp_e(sprintf(gp_t('ap_more'), gp_num(100), gp_num(count($al_items)))) ?></p><?php endif; ?>
	<?php elseif ($al_mode === 'on'): ?><p class="g-card-foot" data-al-none><?= gp_e(gp_t('al_on_none')) ?></p><?php endif; ?>
	<?php foreach ($al_mode === 'preview' ? array('scripts' => 'al_scr', 'methods' => 'al_met') : array() as $k => $w): if (!is_array($al[$k])) { continue; } $al_s = $al[$k];
		$al_m = array(); foreach ($al_s['methods'] ?? array() as $m => $n) { $al_m[] = $m . ' ' . gp_num($n); } ?>
	<div class="g-ch"><h3><?= gp_e(gp_t($w . '_t')) ?></h3><?php if ($al_s['top']): ?><span class="g-r"><?= $csv($k) ?></span><?php endif; ?></div>
	<div class="g-body" data-al-<?= $k ?>="<?= (int)$al_s['n'] ?>|<?= (int)$al_s['visitors'] ?>"><p><?= gp_e(!$al_s['n'] ? gp_t($w . '_none') : ($k === 'scripts' ? sprintf(gp_t('al_scr_x'), gp_num($al_s['n']), gp_num($al_s['visitors']), gp_num($al_s['busiest']))
		: sprintf(gp_t('al_met_x'), gp_num($al_s['n']), implode(', ', $al_m), gp_num($al_s['visitors']), gp_num($al_s['bare'])))) ?></p>
		<?php if (!empty($al_s['refused'])): ?><p class="g-mut" data-al-refused="<?= (int)$al_s['refused'] ?>"><?= gp_e(sprintf(gp_t('al_scr_refused'), gp_num($al_s['refused']))) ?></p><?php endif; ?>
		<?php if (!empty($al_s['apps'][0])): ?><p class="g-mut" data-al-apps="<?= (int)$al_s['apps'][0] ?>|<?= (int)$al_s['apps'][1] ?>"><?= gp_e(sprintf(gp_t('al_scr_apps'), gp_num($al_s['apps'][0]), gp_num($al_s['apps'][1]), date('Y-m-d H:i', (int)$al_s['since']))) ?></p><?php endif; ?></div>
	<?php if ($al_s['top']): ?><div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t($w . '_t')) ?>"><table class="g-t g-stackt" data-al-table="<?= $k ?>">
		<thead><tr><?php $th(array('al_c_address', 'al_c_kind', 'al_c_requests', 'al_c_visitors')); ?></tr></thead>
		<tbody><?php foreach ($al_s['top'] as $x): ?><tr>
			<td class="g-main-cell"><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($x[0]) ?></bdi></td>
			<?= $cell('al_c_kind', gp_e(gp_t('al_k_' . $x[1]))) . $cell('al_c_requests', gp_num($x[2])) . $cell('al_c_visitors', gp_num($x[3])) ?>
		</tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
	<?php endforeach; ?>
	<?php if ($al_mode === 'preview' && ($al_n = gp_al_nets($al))): ?>
	<div class="g-ch"><h3><?= gp_e(gp_t('al_net_t')) ?></h3><span class="g-r"><?= $csv('addresses') ?></span></div>
	<div class="g-body"><p class="g-mut"><?= gp_e(gp_t('al_net_x')) ?></p></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('al_net_t')) ?>"><table class="g-t g-stackt" data-al-table="addresses">
		<thead><tr><?php $th(array('ap_c_who', 'al_c_day', 'al_c_kind', 'al_c_cookies', 'al_c_products', 'al_c_listings', 'al_c_solved', 'al_c_asked_pv')); ?></tr></thead>
		<tbody><?php foreach (array_slice($al_n, 0, 20) as $a): ?><tr data-al-net="<?= gp_e($a['net']) ?>">
			<td class="g-main-cell"><?= $al_who($a) ?></td>
			<?= $cell('al_c_day', gp_e(gp_al_day_words($a['day']))) . $cell('al_c_kind', gp_e(gp_t('al_k_' . $a['net']))) . $cell('al_c_cookies', gp_e(sprintf(gp_t('al_cookies'), gp_num($a['cookies']), gp_num($a['new']))))
				. $cell('al_c_products', gp_num($a['product'])) . $cell('al_c_listings', gp_num($a['listing'])) . $cell('al_c_solved', gp_num($a['solved'])) . $cell('al_c_asked_pv', gp_num($a['asked'])) ?>
		</tr><?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
	<?php if ($al_mode !== 'off' && $al['watch']): ?>
	<div class="g-ch"><h3><?= gp_e(gp_t('al_watch_t')) ?> <span class="g-count"><?= gp_num(count($al['watch'])) ?></span></h3><span class="g-r"><?= $csv('watchers') ?></span></div>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('al_watch_t')) ?>"><table class="g-t g-stackt" data-al-table="watchers">
		<thead><tr><?php $th(array_merge(array('ap_c_who', 'al_c_evidence', 'al_c_last'), $can_edit ? array('') : array())); ?></tr></thead>
		<tbody><?php foreach (array_slice($al['watch'], 0, 100, true) as $id => $w): ?>
		<tr data-al-watcher="<?= gp_e($id) ?>">
			<td class="g-main-cell"><?= $al_who($w) ?></td>
			<td class="g-wide g-wrap"><?= gp_e(gp_al_same_words($w)) ?></td>
			<?= $cell('al_c_last', gp_e(date('Y-m-d H:i', (int)$w['last']))) ?>
			<?php if ($can_edit) { echo $al_undo($id, $w['dev'] !== '' ? $w['dev'] : $w['ip']); } ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
</section>
