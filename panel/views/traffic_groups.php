<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// The table of groups (one browser on one network, or spread over one country, over 24 h in page visits: panel/insights.php). In: $glist.
// Used by Traffic > Groups and by Overview.
// The browser and the network name come from the requests and the ASN database: every value goes through gp_e().
?>
<div class="g-tw">
<table class="g-t g-groups" data-tr="groups-table">
	<thead><tr>
		<th scope="col"><?= gp_e(gp_t('grp_who')) ?></th><th scope="col" class="g-num"><?= gp_e(gp_t('grp_requests')) ?></th><th scope="col" class="g-num"><?= gp_e(gp_t('grp_addresses')) ?></th>
		<th scope="col" class="g-num"><?= gp_e(gp_t('grp_growth')) ?></th><th scope="col"><?= gp_e(gp_t('tr_result')) ?></th>
	</tr></thead>
	<tbody>
	<?php foreach ($glist as $g): $gres = gp_group_result($g); $gstop = gp_group_stopped($g); ?>
		<tr data-row>
			<td class="g-gw"><a class="g-rb g-el" href="<?= gp_e(gp_group_url($g)) ?>"><?= gp_e(gp_ua_short($g['ua'])) ?></a>
				<span class="g-mut g-el"><?= gp_e(gp_group_where($g)) ?></span><?php if ($gstop): ?> <span class="g-bd g-ok" data-group-stopped title="<?= gp_e(sprintf(gp_t('grp_stopped_x'), gp_num($g['in']), gp_num($g['n']))) ?>"><?= gp_e(gp_t('grp_stopped')) ?></span><?php elseif (!empty($g['sus'])): ?> <span class="g-bd g-warn"><?= gp_e(gp_t('grp_sus')) ?></span><?php endif; ?></td>
			<td class="g-num g-gn" data-l="<?= gp_e(gp_t('grp_l_requests')) ?>"><?= gp_e(gp_num($g['n'])) ?></td>
			<td class="g-num g-ga" data-l="<?= gp_e(gp_t('grp_l_addresses')) ?>"><?= gp_e(gp_num($g['ips'])) ?></td>
			<td class="g-num g-gg<?= !empty($g['sus']) && !$gstop && $g['days'] !== null && ($g['growth'] === null || $g['growth'] > 0) ? ' g-up' : '' ?>" data-l="<?= $g['growth'] === null ? '' : gp_e(gp_t('grp_l_growth')) ?>"><?= gp_e($g['days'] === null ? '—' : ($g['growth'] === null ? gp_t('grp_new') : ($g['growth'] >= 0.005 ? '+' : ($g['growth'] <= -0.005 ? '−' : '')) . gp_num((int)round(abs((float)$g['growth']) * 100)) . '%')) ?></td>
			<td class="g-gr"><span class="g-bd <?= gp_e($gres[2]) ?>"><?= gp_e($gres[1]) ?></span></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
</div>
