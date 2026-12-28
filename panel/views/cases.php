<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Cases (2026.12.22): the queue of what needs a decision, one case with its evidence and a prepared decision, and what was decided.
// ?r=dashboard&view=cases, &case=<id> (one case), &tab=decided.
//
// In: $cases (gp_cases), $sel (the asked-for case id), $tab ('open' | 'decided'), $done (gp_cases_done), $lx, $role.
// Browser and network names, paths, addresses and rule names come from requests or people: every value goes through gp_e().
$tab = ($tab ?? '') === 'decided' ? 'decided' : 'open';
$picked = null;
foreach ($cases as $c) { if ($c['id'] === ($sel ?? '')) { $picked = $c; } }
$asked = $picked !== null;                       // a case was opened (on a phone it replaces the list)
if ($picked === null && $cases && ($sel ?? '') === '') { $picked = $cases[0]; }

$row_url = function ($id) { return 'index.php?r=logs&ix=' . rawurlencode((string)$id); };
$page = function (array $r) { return gp_url_show($r['p'] . ($r['q'] !== '' ? '?' . $r['q'] : '')); };
$box = function ($tone, $icon, $title, array $lines) { ?>
	<div class="g-ev g-<?= $tone ?>"><h3><?= gp_icon($icon) ?><?= gp_e($title) ?></h3>
		<ul><?php foreach (array_filter($lines, 'strlen') as $l): ?><li><?= gp_e($l) ?></li><?php endforeach; ?></ul></div>
<?php };
$rows_table = function (array $rows) use ($row_url, $page) {
	if (!$rows) { return; } ?>
	<div class="g-tw g-case-rows"><table class="g-t" data-case-rows>
		<thead><tr><th scope="col"><?= gp_e(gp_t('logs_time')) ?></th><th scope="col"><?= gp_e(gp_t('tr_result')) ?></th><th scope="col" class="g-cv"><?= gp_e(gp_t('case_visitor')) ?></th><th scope="col" class="g-cp"><?= gp_e(gp_t('tr_page')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($rows as $r): $res = gp_result($r['act'] ?? '403'); ?>
			<tr><td><a class="g-lnk" href="<?= gp_e($row_url($r['id'])) ?>"><time datetime="<?= gp_e(date('c', $r['ts'])) ?>"><?= gp_e(date('H:i:s', $r['ts'])) ?></time></a></td>
				<td><span class="g-bd <?= gp_e($res[2]) ?>"><?= gp_e($res[1]) ?></span></td>
				<td class="g-cv"><bdi class="g-ltr"><?= gp_e($r['ip']) ?></bdi></td>
				<td class="g-cp"><span class="g-el g-ltr" title="<?= gp_e($page($r)) ?>"><?= gp_e($page($r)) ?></span></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
<?php };

// Groups that grew and are not a case: said under the list, so that nothing is hidden by the threshold of a case.
$grown = 0;
if (isset($lx) && is_array($lx)) {
	$gl = gp_groups($lx);
	foreach (is_array($gl) && is_array($gl['groups']) ? $gl['groups'] : array() as $g) { if (!$g['sus'] && $g['n'] >= 50 && $g['growth'] !== null && $g['growth'] >= 0.5) { $grown++; } }
}
?>
<h1 class="sr-only"><?= gp_e(gp_t('nav_cases')) ?></h1>
<?= gp_derived_note($derived_at ?? null, $role ?? '') ?>
<?php $prot = gp_protection_now(); if ($prot['state'] !== 'on') { echo gp_protection_bar_html($prot); } ?>
<div class="g-cg<?= $asked || $tab === 'decided' ? ' g-one' : '' ?>" data-cases="<?= gp_e($tab) ?>">

<section class="g-card g-cl" aria-label="<?= gp_e(gp_t('nav_cases')) ?>">
	<div class="g-ch g-pad"><h2><?= gp_e(gp_t('nav_cases')) ?></h2>
		<div class="g-r"><div class="g-seg" role="group" aria-label="<?= gp_e(gp_t('case_which')) ?>">
			<a href="index.php?r=dashboard&amp;view=cases"<?= $tab === 'open' ? ' aria-current="page"' : '' ?>><?= gp_e(sprintf(gp_t('case_tab_open'), gp_num(count($cases)))) ?></a>
			<a href="index.php?r=dashboard&amp;view=cases&amp;tab=decided"<?= $tab === 'decided' ? ' aria-current="page"' : '' ?>><?= gp_e(gp_t('case_tab_done')) ?></a>
		</div></div>
	</div>
	<?php if ($tab === 'open'): ?>
		<?php if (!$cases): ?>
		<div class="g-emp"><span class="g-ic <?= ($derived_at ?? null) === 0 ? 'g-blu' : 'g-ok' ?>"><?= gp_icon(($derived_at ?? null) === 0 ? 'info' : 'check') ?></span><p><?= gp_e(gp_t(($derived_at ?? null) === 0 ? 'ov_nocases_later' : 'ov_nocases')) ?></p></div>
		<?php endif; ?>
		<?php foreach ($cases as $c): $on = $picked !== null && $picked['id'] === $c['id']; ?>
		<a class="g-cs<?= $on ? ' g-on' : '' ?>" href="index.php?r=dashboard&amp;view=cases&amp;case=<?= gp_u($c['id']) ?>" data-case="<?= gp_e($c['id']) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
			<span class="g-ic g-<?= gp_e($c['tone']) ?>"><?= gp_icon($c['icon']) ?></span>
			<span><b><?= gp_e($c['title']) ?></b><small title="<?= gp_e($c['text']) ?>"><?= gp_e($c['text']) ?></small></span>
			<small class="g-when"><?= gp_e($c['when']) ?></small></a>
		<?php endforeach; ?>
		<?php if ($grown > 0): ?>
		<p class="g-card-foot"><?= gp_icon('layers') ?><span><?= gp_e(sprintf(gp_t($grown === 1 ? 'case_grown_one' : 'case_grown'), gp_num($grown))) ?> <a class="g-lnk" href="index.php?r=logs&amp;view=groups"><?= gp_e(gp_t('case_look')) ?></a></span></p>
		<?php endif; ?>
	<?php endif; ?>
</section>

<?php if ($tab === 'decided'): ?>
<section class="g-card g-cd" data-cases-done>
	<?php if (!$done): ?>
	<div class="g-emp"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t('case_none_done')) ?></p></div>
	<?php else: foreach ($done as $id => $d): $eff = isset($lx) && is_array($lx) ? gp_case_effect($d, $lx) : null; ?>
	<div class="g-done" data-done="<?= gp_e($id) ?>">
		<div>
			<b><?= gp_e($d['label'] ?? '') ?></b>
			<p><?= gp_e($d['title'] ?? '') ?></p>
			<p class="g-mut"><?= gp_e(sprintf(gp_t('case_done_by'), (string)($d['by'] ?? ''), date('Y-m-d H:i', (int)($d['at'] ?? 0)))) ?></p>
			<?php if ($eff !== null): ?><p class="g-mut" data-effect><?= gp_e(sprintf(gp_t('case_effect'), gp_plural($eff['stopped'], 'request'), gp_plural($eff['would'], 'request'))) ?></p><?php endif; ?>
		</div>
		<?php if (gp_acl_allows($role ?? '', 'dashboard', 'POST')): ?>
		<form method="post" action="index.php?r=dashboard" data-allow><input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<button type="submit" class="g-btn g-s" name="case_undo" value="<?= gp_e($id) ?>"><?= gp_e(gp_t('undo')) ?></button></form>
		<?php endif; ?>
	</div>
	<?php endforeach; endif; ?>
</section>

<?php else: ?>
<section class="g-card g-cd" data-case-detail="<?= gp_e($picked['id'] ?? '') ?>">
<?php if ($picked === null): ?>
	<?php $later = ($derived_at ?? null) === 0; ?>
	<div class="g-emp"><span class="g-ic <?= $later ? 'g-blu' : 'g-ok' ?>"><?= gp_icon($later ? 'info' : 'check') ?></span><p><?= gp_e(gp_t(($sel ?? '') !== '' ? 'case_gone' : ($later ? 'ov_nocases_later' : 'ov_nocases'))) ?></p>
		<?php if (($sel ?? '') !== ''): ?><p><a class="g-lnk" href="index.php?r=dashboard&amp;view=cases"><?= gp_e(gp_t('case_all')) ?></a></p><?php endif; ?></div>
<?php else:
	$d = $picked['data'];
	$head = $picked['title']; $sub = $picked['text']; ?>
	<div class="g-pad">
		<a class="g-btn g-s g-bk" href="index.php?r=dashboard&amp;view=cases"><?= gp_icon('chevron-left') ?><?= gp_e(gp_t('case_all')) ?></a>
		<div class="g-ch"><span class="g-bd g-<?= gp_e($picked['tone']) ?>"><?= gp_icon($picked['icon']) ?><?= gp_e($picked['title']) ?></span><span class="g-r g-mut"><?= gp_e($picked['when']) ?></span></div>
	<?php
	switch ($picked['kind']):
	case 'wrong':
		$names = array('rules' => gp_rules_state()['rules'], 'lists' => gp_iplists_state()['lists']);
		$bn = gp_blocker_name($d['by'], $names['rules'], $names['lists']);
		$paid = (int)($d['paid'] ?? 0);       // confirmed customers (the shop's mark); a solved CAPTCHA alone stays "likely"
		$sure = $paid || !empty($d['confirmed']);
		$h = ($paid ? 'case_h_paid' : ($sure ? 'case_h_wrong' : 'case_h_maybe')) . (($paid ? $paid : $d['visitors']) === 1 ? '_one' : ''); ?>
		<h2 class="g-h"><?= gp_e(sprintf(gp_t($h), $bn)) ?></h2>
		<p class="g-mut"><bdi class="g-ltr"><?= gp_e(implode(', ', array_slice($d['ips'], 0, 3))) ?></bdi><?= count($d['ips']) > 3 ? ' …' : '' ?></p>
		<div class="g-evs" data-case-proof="<?= $paid ? 'paid' : ($sure ? 'confirmed' : 'unconfirmed') ?>">
			<?php $box($sure ? 'ok' : '', 'user-check', gp_t($paid ? 'case_ev_confirmed' : ($sure ? 'case_ev_customer' : 'case_ev_maybe')), array(
				$paid ? sprintf(gp_t('case_ev_paid'), gp_num($paid), gp_num((int)$d['visitors'])) : '',
				!empty($d['confirmed']) ? sprintf(gp_t('case_ev_solved'), gp_num((int)$d['confirmed']), gp_num((int)$d['visitors'])) : '',
				$d['checkout'] ? sprintf(gp_t('case_ev_checkout'), gp_plural($d['checkout'], 'time')) : '',
				$d['basket'] ? sprintf(gp_t('case_ev_basket'), gp_plural($d['basket'], 'time')) : '',
				$d['cookie'] ? gp_t('case_ev_cookie') : '',
				$d['score'] === null ? gp_t('case_ev_unscored') : sprintf(gp_t((int)$d['score'] === 0 ? 'case_ev_score0' : 'case_ev_score'), (int)$d['score']),
				gp_t($paid ? 'case_ev_paid_proof' : ($sure ? 'case_ev_solvable' : 'case_ev_fakeable'))));
			$box('warn', 'triangle-alert', gp_t('case_ev_stopped'), array(
				$bn,
				$paid ? sprintf(gp_t('case_ev_total_paid'), gp_plural($d['total'], 'request'), gp_num((int)$d['paid_n']))
					: ($d['visitors'] === 1 && $d['total'] === $d['n'] ? sprintf(gp_t($sure ? 'case_ev_total_one' : 'case_ev_total_maybe_one'), gp_plural($d['total'], 'request'))
						: sprintf(gp_t($sure ? 'case_ev_total' : 'case_ev_total_maybe'), gp_plural($d['total'], 'request'), gp_num($d['n']))),
				is_array($d['item'] ?? null) && (string)($d['item']['note'] ?? '') !== '' ? sprintf(gp_t('case_ev_note'), (string)$d['item']['note']) : ''));
			$rd = $d['reading'] ?? null;             // what they did in the 24 hours (2026.12.42); an older groups.json has none
			if (is_array($rd)) {
				$box('', 'eye', gp_t('case_rd_t'), array(
					sprintf(gp_t('case_rd_req'), gp_num($rd['views'] + $rd['calls']), gp_num($rd['views']), gp_num($rd['calls'])),
					sprintf(gp_t('case_rd_pages'), gp_num($rd['products']), gp_num($rd['listings'])),
					$rd['added'] ? sprintf(gp_t($rd['different'] === null ? 'case_rd_bag_x' : 'case_rd_bag'), gp_num($rd['added']), gp_num((int)$rd['different'])) : gp_t('case_rd_bag_0'),
					$rd['again'] ? sprintf(gp_t('case_rd_again'), gp_num($rd['again']), gp_num($rd['products']), gp_plural($rd['again_days'], 'day'), gp_num(GP_WRONG_READ_DAYS)) : sprintf(gp_t('case_rd_again_0'), gp_num(GP_WRONG_READ_DAYS)),
					$d['visitors'] > $rd['of'] ? sprintf(gp_t('case_rd_of'), gp_num($rd['of']), gp_num($d['visitors'])) : ''));
			} ?>
		</div>
	</div>
	<?php $rows_table(array_slice($d['rows'], 0, 2));
		break;
	case 'group':
		$spread = ($d['by'] ?? 'net') === 'cc'; ?>
		<h2 class="g-h"><?= gp_e(sprintf(gp_t('case_h_group'), gp_num($d['ips']))) ?></h2>
		<p class="g-mut"><?= gp_e(gp_ua_short($d['ua']) . ' · ' . gp_group_where($d)) ?></p>
		<?php if ($spread): // the rule names this exact text, so it is shown whole ?>
		<p class="g-mut" data-case-ua><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($d['ua']) ?></bdi></p>
		<?php endif; ?>
		<div class="g-evs">
			<?php $box('bad', 'bot', gp_t('case_ev_auto'), array(
				empty($d['basket_views']) ? sprintf(gp_t('case_ev_pages'), (int)round(($d['product'] + $d['category']) * 100))
					: sprintf(gp_t('case_ev_pages_aside'), (int)round(100 * $d['shop'] / max(1, $d['n'] - $d['basket_views']))),
				empty($d['flooders']) ? '' : sprintf(gp_t('case_ev_flood'), gp_num((int)$d['flooders'])),
				$spread ? sprintf(gp_t('case_ev_addresses_cc'), gp_num($d['ips']), gp_num($d['nets'])) : sprintf(gp_t('case_ev_addresses'), gp_num($d['ips'])),
				$spread && ($d['main'] ?? '') !== '' ? sprintf(gp_t('case_ev_abroad'), gp_main_country_words($d['main'], !empty($d['main_set']))) : '',
				sprintf(gp_t('case_ev_walk'), gp_num((int)($d['pages'] ?? 0)), gp_num((int)($d['shop'] ?? 0))), gp_group_sign_words($d),
				$d['days'] === null ? '' : ($d['growth'] === null ? gp_t('case_ev_new') : ($d['growth'] > 0 ? sprintf(gp_t('case_ev_up'), gp_num((int)round($d['growth'] * 100))) : '')),
				gp_t('case_ev_noverify')));
			$box('warn', 'shield-check', gp_t('case_ev_today'), array(
				sprintf(gp_t('case_ev_in'), gp_num($d['in']), gp_num($d['n'])),
				sprintf(gp_t('case_ev_checked'), gp_num((int)($d['asked'] ?? $d['checked']))),
				sprintf(gp_t('case_ev_blocked'), gp_num($d['stopped'])))); ?>
		</div>
		<?php if ($notes = gp_case_group_notes($d, isset($lx) && is_array($lx) ? gp_case_group_refs($lx, $d) : null)): ?>
		<div class="g-ev g-warn g-ev-note" data-case-notes><h3><?= gp_icon('info') ?><?= gp_e(gp_t('case_note_h')) ?></h3>
			<ul><?php foreach ($notes as $l): ?><li><?= gp_e($l) ?></li><?php endforeach; ?></ul></div>
		<?php endif; ?>
	</div>
	<?php $rows_table(isset($lx) && is_array($lx) ? gp_case_group_rows($lx, $d, 2) : array());
		break;
	case 'ready':
		$name = (string)($d['item']['name'] ?? ($d['item']['id'] ?? ''));
		$state = (string)($d['state'] ?? 'unknown');
		$of = $d['of'] === 'lists' ? 'list' : 'rule';
		$lines = $d['lines']; ?>
		<h2 class="g-h"><?= gp_e(sprintf(gp_t('case_h_' . (!empty($lines['paid']) ? 'paid' . ($lines['paid'] === 1 ? '_one' : '') : ($state === 'unknown' ? 'unsure' : ($state === 'ready' && ($lines['warn'] ?? '') !== '' ? 'ready_warn' : $state))) . '_' . $of), $name)) ?></h2>
		<div class="g-evs" data-case-state="<?= gp_e($state) ?>">
			<?php $box($state === 'ready' ? 'bad' : '', 'bot', gp_t('case_ev_bot'), $lines['bot'] ?: array(gp_t('case_ev_nobot')));
			// Basket use is no sign of real users (2026.12.32): it is said in the warning below, never in this box.
			$people = array_values(array_diff($lines['people'], (array)($lines['weak'] ?? array())));
			if ($people || ($lines['warn'] ?? '') === '') { $box($people ? 'ok' : '', 'user-check', gp_t('case_ev_people'), $people ?: array(gp_t('case_ev_nopeople'))); } ?>
		</div>
		<?php // The shop confirmed their payment: who they are, and their requests.
		if (!empty($lines['paid'])): ?>
		<div class="g-ev g-ok g-ev-note" data-case-customers><h3><?= gp_icon('user-check') ?><?= gp_e(gp_t('case_ev_confirmed')) ?></h3><?= gp_ready_customers_html($lines) ?></div>
		<?php endif; ?>
		<?php if (($lines['warn'] ?? '') !== ''): ?>
		<div class="g-ev g-warn g-ev-note" data-case-possible><h3><?= gp_icon('triangle-alert') ?><?= gp_e(gp_t('case_ev_maybe')) ?></h3><ul><li><?= gp_e($lines['warn']) ?></li></ul>
			<?php // Their requests in Traffic, every one of the last 7 days: the IP filter takes GP_FILTER_MAX_VALUES addresses, so one link for each such part.
			$parts = array_chunk((array)($lines['possible_ips'] ?? array()), GP_FILTER_MAX_VALUES);
			if ($parts): ?>
			<p data-case-look><?php if (count($parts) > 1): ?><?= gp_e(gp_t('ready_look_parts')) ?><?php endif;
			foreach ($parts as $n => $ips): ?>
				<a class="g-lnk" href="index.php?<?= gp_e(http_build_query(array('r' => 'logs', 'ip' => implode(',', $ips), 'from' => date('Y-m-d', time() - 7 * 86400), 'x' => '0'))) ?>"><?= gp_e(count($parts) === 1 ? gp_t('ready_look')
					: sprintf(gp_t('ready_look_part'), gp_num($n * GP_FILTER_MAX_VALUES + 1), gp_num($n * GP_FILTER_MAX_VALUES + count($ips)))) ?></a><?php endforeach; ?></p>
			<?php if ((int)($lines['possible_ips_n'] ?? 0) > count((array)$lines['possible_ips'])): ?>
			<p class="gp-help"><?= gp_e(sprintf(gp_t('ready_look_capped'), gp_num(count($lines['possible_ips'])), gp_num($lines['possible_ips_n']))) ?></p>
			<?php endif; endif; ?></div>
		<?php endif; ?>
		<?php if ($state !== 'ready' && $lines['unknown']): ?>
		<div class="g-ev g-warn g-ev-note" data-case-unknown><h3><?= gp_icon('info') ?><?= gp_e(gp_t('case_ev_unknown')) ?></h3>
			<ul><?php foreach ($lines['unknown'] as $l): ?><li><?= gp_e($l) ?></li><?php endforeach; ?></ul>
			<?php if (!empty($lines['learn'])): ?><p data-ready-learn><?= gp_e(gp_t('ready_learn')) ?></p><?php endif; ?></div>
		<?php endif; ?>
		<?php if ($lines['facts']): ?>
		<div class="g-ev g-ev-note" data-case-facts><h3><?= gp_icon('activity') ?><?= gp_e(gp_t('case_ev_seen')) ?></h3>
			<ul><?php foreach ($lines['facts'] as $l): ?><li><?= gp_e($l) ?></li><?php endforeach; ?></ul></div>
		<?php endif; ?>
		<?php $app = $d['of'] === 'rules' ? gp_case_rule_inapp((array)$d['item']) : '';
		// A rule for one browser spread over a country: passing the browser check says nothing about who it is.
		$no_proof = $d['of'] === 'rules' && !empty($d['item']['country']) && ($d['item']['ua']['type'] ?? '') === 'exact'; ?>
		<div class="g-ev g-ev-note"><h3><?= gp_icon('triangle-alert') ?><?= gp_e(gp_t('case_ev_changes')) ?></h3>
			<ul><?php foreach (array_filter(array($app !== '' ? sprintf(gp_t('case_note_app'), $app) : '', $no_proof ? gp_t('case_ev_noproof') : '', gp_t('case_ev_atonce'), gp_t('case_ev_undo')), 'strlen') as $l): ?><li><?= gp_e($l) ?></li><?php endforeach; ?></ul></div>
	</div>
	<?php break;
	case 'captcha': ?>
		<h2 class="g-h"><?= gp_e(gp_t('case_h_captcha')) ?></h2>
		<p class="g-mut" data-case-captcha><?= gp_e(($d['pages'] ?? null) === null ? sprintf(gp_t('case_h_captcha_sub'), gp_num((int)($d['served'] ?? 0)), gp_num((int)($d['failed'] ?? 0)))
			: sprintf(gp_t('case_h_captcha_pages_sub'), gp_num((int)($d['served'] ?? 0)), gp_num((int)$d['pages']), gp_num((int)($d['wrong'] ?? 0)))) ?></p>
		<?php if (($d['wrong'] ?? null) === 0): ?>
		<div class="g-ev g-warn g-ev-note" data-case-nowrong><h3><?= gp_icon('info') ?><?= gp_e(gp_t('case_nowrong_h')) ?></h3><ul><li><?= gp_e(gp_t('case_nowrong_x')) ?></li></ul></div>
		<?php endif; ?>
		<div class="g-evs">
			<?php $box('ok', 'bot', gp_t('case_ev_good'), array(gp_t('case_ev_captcha_good')));
			$box('warn', 'triangle-alert', gp_t('case_ev_bad'), array(gp_t('case_ev_captcha_bad'))); ?>
		</div>
		<p><a class="g-lnk" href="<?= gp_e($picked['href']) ?>"><?= gp_e(gp_t('case_captcha_more')) ?></a></p>
	</div>
	<?php break;
	case 'scale': ?>
		<h2 class="g-h"><?= gp_e(gp_t('case_scale_t')) ?></h2>
		<p class="g-mut"><?= gp_e(gp_t('case_scale_h')) ?></p>
		<div class="g-tw" data-case-scale><table class="g-t"><thead><tr><th><?= gp_e(gp_t('case_scale_c_n')) ?></th><th><?= gp_e(gp_t('case_scale_c_net')) ?></th><th><?= gp_e(gp_t('case_scale_c_ua')) ?></th></tr></thead><tbody>
			<?php foreach ((array)$d['groups'] as $g): ?>
			<tr><td><?= gp_num((int)$g['n']) ?></td><td><bdi class="g-ltr"><?= gp_e($g['net']) ?></bdi></td><td><bdi class="g-ltr"><?= gp_e($g['ua']) ?></bdi></td></tr>
			<?php endforeach; ?>
		</tbody></table></div>
		<div class="g-ev g-warn g-ev-note"><h3><?= gp_icon('info') ?><?= gp_e(gp_t('case_scale_do_h')) ?></h3><ul><li><?= gp_e(gp_t('case_scale_do')) ?></li></ul></div>
		<p><a class="g-lnk" href="index.php?r=rules"><?= gp_e(gp_t('case_scale_rules')) ?></a></p>
	</div>
	<?php break;
	case 'pages': ?>
		<h2 class="g-h"><?= gp_e(gp_t('pages_unknown_t')) ?></h2>
		<?php $seen = $d['seen']; require __DIR__ . '/pages_note.php'; ?>
	</div>
	<?php break;
	default: ?>
		<h2 class="g-h"><?= gp_e($picked['title']) ?></h2>
		<div class="g-evs g-evs-1">
			<?php $box('warn', 'triangle-alert', gp_t('case_ev_problem'), array((string)($d['full'] ?? $sub))); ?>
		</div>
		<div class="g-factions"><?php foreach ((array)($d['buttons'] ?? array()) as $b): if ($b[0] === 'link'): ?>
			<a class="g-btn g-p" href="<?= gp_e($b[2]) ?>"><?= gp_e($b[1]) ?></a>
		<?php else: ?>
			<form method="post" action="index.php?r=<?= gp_e($b[2]) ?>"<?= ($b[4] ?? '') !== '' ? ' data-confirm="' . gp_e($b[4]) . '"' : '' ?>><input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
				<?php foreach ((array)$b[3] as $k => $v): ?><input type="hidden" name="<?= gp_e($k) ?>" value="<?= gp_e($v) ?>"><?php endforeach;
				$bh = '<button type="submit" class="g-btn">' . gp_e($b[1]) . '</button>';
				echo ($b[4] ?? '') !== '' ? gp_sure($bh, $b[4], $b[1], 'g-btn') : $bh; ?></form>
		<?php endif; endforeach; ?></div>
	</div>
	<?php endswitch; ?>

	<?php $choices = gp_case_choices($picked, $role ?? '');
	if ($choices): $first = true; ?>
	<form class="g-decide" method="post" action="index.php?r=dashboard" data-allow>
		<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
		<input type="hidden" name="case" value="<?= gp_e($picked['id']) ?>">
		<input type="hidden" name="case_decide" value="1">
		<fieldset><legend><?= gp_e(gp_t('case_question')) ?></legend>
			<?php foreach ($choices as $value => $ch): ?>
			<label class="g-opt"><input type="radio" name="choice" value="<?= gp_e($value) ?>"<?= $first ? ' checked' : '' ?>><span><b><?= gp_e($ch[0]) ?></b><small><?= gp_e($ch[1]) ?></small></span></label>
			<?php $first = false; endforeach; ?>
		<?php if ($picked['kind'] === 'group' && isset($choices['captcha'])):
			$place = gp_case_rule_place_now($picked['data']);
			list($warn, $words) = gp_case_place_words($place); ?>
		<div class="g-ev g-ev-note<?= $warn ? ' g-warn' : '' ?>" data-case-priority="<?= (int)$place['priority'] ?>"<?= $warn ? ' data-case-shadowed' : '' ?>><p><?= gp_e($words) ?></p></div>
		<?php endif; ?>
		</fieldset>
		<?php // One button per choice, named after it; the stylesheet shows the one of the ticked choice (no script). A browser without :has()
		// shows the general one instead. ?>
		<div class="g-decide-foot"><button type="submit" class="g-btn g-p g-go-any"><?= gp_e(gp_t('case_apply')) ?></button>
			<?php foreach (array_values($choices) as $i => $ch): ?><button type="submit" class="g-btn g-p g-go g-go-<?= $i + 1 ?>"><?= gp_e($ch[2]) ?></button><?php endforeach; ?>
			<a class="g-btn" href="index.php?r=dashboard&amp;view=cases"><?= gp_e(gp_t('cancel')) ?></a>
			<?php if ($picked['kind'] !== 'alert' && $picked['href'] !== ''): ?><a class="g-lnk g-decide-more" href="<?= gp_e($picked['href']) ?>"><?= gp_e(gp_t($picked['kind'] === 'ready' ? 'case_open_rules' : 'case_open_traffic')) ?></a><?php endif; ?>
		</div>
	</form>
	<?php elseif ($picked['kind'] !== 'alert' && $picked['kind'] !== 'pages'): ?>
	<p class="g-card-foot"><?= gp_icon('info') ?><span><?= gp_e(gp_t('case_admin_only')) ?> <a class="g-lnk" href="<?= gp_e($picked['href']) ?>"><?= gp_e(gp_t('case_open_traffic')) ?></a></span></p>
	<?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>
</div>
