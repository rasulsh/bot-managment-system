<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Dashboard (layout spec: docs/15-DASHBOARD.md). 2026.11.46, top to bottom: header (mode pill, Pause all protection), summary sentence,
// four cards, people and bots per hour, biggest bots | where requests come from, needs your attention, and Details (collapsed): the
// status strip, six KPI tiles, rollout readiness | funnel, top lists in tabs, system (compact), more.
// Heavy numbers come from analyzer/snapshot.json (the `dash` block is computed by the analyzer, never in this request); anything that
// decides an alert is read LIVE, because the snapshot job is one of the things that can die.
$s = is_array($snapshot) ? $snapshot : array();
$isum = isset($isum) ? $isum : array('total' => 0, 'enabled' => 0, 'by' => array());
$rules = isset($rules) && is_array($rules) ? $rules : array();
$geo = isset($geo) && is_array($geo) ? $geo : null;
$iplists = isset($iplists) && is_array($iplists) ? $iplists : array();
$traffic = isset($s['traffic']) && is_array($s['traffic']) ? $s['traffic'] : array();
$decisions = isset($s['decisions']) && is_array($s['decisions']) ? $s['decisions'] : array();
$coverage = isset($s['coverage']) && is_array($s['coverage']) ? $s['coverage'] : array();
$holdout = isset($s['holdout']) && is_array($s['holdout']) ? $s['holdout'] : array();
$kpi = isset($s['kpi']) && is_array($s['kpi']) ? $s['kpi'] : array();
$top_old = isset($s['top']) && is_array($s['top']) ? $s['top'] : array();
$dash = gp_dash_block($s);
$generated = isset($s['generated_at']) ? (float)$s['generated_at'] : 0;
$snapshot_stale = $generated > 0 && (time() - $generated) > 3600;
$alerts = isset($alerts) && is_array($alerts) ? $alerts : array();
$jobs = isset($jobs) && is_array($jobs) ? $jobs : array();
$cron = isset($cron) && is_array($cron) ? $cron : array('mode' => 'none', 'report' => null, 'age' => null);
$queue = isset($queue) && is_array($queue) ? $queue : array('length' => 0, 'oldest_age' => null, 'stuck' => false, 'redis' => false);
$kcur = isset($kpi['cur']) && is_array($kpi['cur']) ? $kpi['cur'] : array();
$kprev = isset($kpi['prev']) && is_array($kpi['prev']) ? $kpi['prev'] : array();
$sc = gp_dash_strip_counts($alerts, $jobs);
$pm = $protection;
$version = function_exists('gp_upd_version') ? gp_upd_version() : '';
$can_act = gp_acl_allows($role ?? 'admin', 'overrides', 'POST');
$stale_badge = $snapshot_stale ? ' <span class="gp-badge gp-badge-warn badge">' . gp_e(gp_t('dash_stale')) . '</span>' : '';
$hours = isset($dash['hours']) && is_array($dash['hours']) ? $dash['hours'] : array();
// 2026.11.46 (Round 7, PR O2): the plain-language top of the page. Same snapshot, same live alerts; the old cards are under "Details".
$ov = gp_dash_overview($s);
$role_now = $role ?? 'admin';
$attention = gp_dash_attention($alerts, $role_now);
// UX-1 (2026.11.49): Critical alerts first, then warnings (each group in the order the checks gave them). The summary card is tinted
// by the worst open alert and is never the calm accent colour while one is open; the list itself moves directly under it.
$att_lvl = function ($at) { return (($at[0]['level'] ?? '') === 'critical') ? 'critical' : 'warning'; };
$attention = array_merge(array_values(array_filter($attention, function ($at) use ($att_lvl) { return $att_lvl($at) === 'critical'; })),
	array_values(array_filter($attention, function ($at) use ($att_lvl) { return $att_lvl($at) !== 'critical'; })));
$att_count = array('critical' => 0, 'warning' => 0);
foreach ($attention as $at0) { $att_count[$att_lvl($at0)]++; }
$att_worst = $att_count['critical'] ? 'critical' : ($att_count['warning'] ? 'warning' : '');
$summary = gp_dash_summary($ov, count($attention));
$pill = gp_dash_mode_pill($pm, $rules, $iplists);
$chk = gp_dash_check_state(is_array($cfg) ? $cfg : array(), $pm);
$events = isset($events) && is_array($events) ? $events : array();
$can_logs = gp_acl_allows($role_now, 'logs', 'GET');
$can_kill = gp_acl_allows($role_now, 'dashboard', 'POST');
$tzname = date_default_timezone_get() . ' (' . date('T P') . ')';
?>
<?php ob_start(); ?><span data-dash="head-sub"><?= gp_e($generated > 0 ? sprintf(gp_t('dash_head_sub'), gp_age($generated), $tzname) : sprintf(gp_t('dash_head_nosnap'), $tzname)) ?><?= $stale_badge ?></span><?php $dash_sub = ob_get_clean(); ob_start(); ?>
	<div class="gp-dhead-act" id="dash-kill">
		<span class="gp-badge gp-dpill <?= gp_e($pill[0]) ?> badge" data-dash="mode-pill"><?= gp_e($pill[1]) ?></span>
		<?php if ($kill): ?>
		<span class="gp-badge gp-badge-bad gp-dpill badge" data-dash="paused"><span class="gp-pulse gp-pulse-bad"></span> <?= gp_e(gp_t('dash_kill_on')) ?></span>
		<?php if ($can_kill): ?>
		<form method="post" action="index.php?r=dashboard&amp;view=details">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<input type="hidden" name="killswitch" value="start">
			<button type="submit" class="gp-btn gp-btn-primary btn btn-primary"><?= gp_e(gp_t('dash_kill_start')) ?></button>
		</form>
		<?php endif; ?>
		<?php elseif (!empty($kill_confirm) && $can_kill): /* the confirmation step: a plain page state (GET), no browser dialog */ ?>
		<form method="post" action="index.php?r=dashboard&amp;view=details" class="gp-kill-confirm" role="alertdialog" aria-label="<?= gp_e(gp_t('dash_kill_ask')) ?>">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<input type="hidden" name="killswitch" value="stop">
			<input type="hidden" name="confirm" value="1">
			<span class="gp-kill-ask"><b><?= gp_e(gp_t('dash_kill_ask')) ?></b> <?= gp_e(gp_t('dash_kill_ask_sub')) ?></span>
			<span class="gp-kill-btns"><button type="submit" class="gp-btn gp-btn-sm gp-btn-danger btn btn-sm btn-danger"><?= gp_e(gp_t('dash_kill_do')) ?></button>
				<a class="gp-btn gp-btn-sm gp-btn-ghost btn btn-sm btn-outline-secondary" href="index.php?r=dashboard&amp;view=details#dash-kill"><?= gp_e(gp_t('cancel')) ?></a></span>
		</form>
		<?php elseif ($can_kill): ?>
		<a class="gp-btn gp-btn-danger-ghost btn btn-outline-danger" href="index.php?r=dashboard&amp;view=details&amp;kill_confirm=1#dash-kill" data-dash="pause"><?= gp_e(gp_t('dash_kill_stop')) ?></a>
		<?php endif; ?>
	</div>
<?php $dash_act = ob_get_clean(); ?>
<?= gp_page_header(gp_t('dash_title'), array('class' => 'gp-dhead-p1', 'sub_html' => $dash_sub, 'actions_html' => $dash_act, 'after_html' => gp_msg('killswitch'))) ?>

<div class="gp-dash">

<?php if (($dn = gp_derived_note($derived_at ?? null, $role ?? '')) !== ''): ?><div class="gp-dspan-12"><?= $dn ?></div><?php endif; ?>
<?php if (!empty($ip_open)): ?><div class="gp-note gp-dspan-12 alert alert-secondary"><?= gp_e(gp_t('dash_ip_open')) ?></div><?php endif; ?>
<?php /* ------------------------------------------------------------ summary sentence: a Metis alert in the colour of the worst open alert */ ?>
<?php $sum_cls = $att_worst === 'critical' ? 'alert-danger' : ($att_worst === 'warning' ? 'alert-warning' : 'alert-success');
	$sum_icon = $att_worst === 'critical' ? 'bi-exclamation-octagon' : ($att_worst === 'warning' ? 'bi-exclamation-triangle' : 'bi-check-circle'); ?>
<section aria-label="<?= gp_e(gp_t('dash_sum_title')) ?>" class="gp-dspan-12 alert <?= $sum_cls ?> d-flex align-items-start gap-3 mb-0 gp-dsummary<?= $att_worst !== '' ? ' gp-dsummary-' . $att_worst : '' ?>" id="dash-summary" data-worst="<?= gp_e($att_worst === '' ? 'none' : $att_worst) ?>">
	<i class="bi <?= $sum_icon ?> gp-dsummary-icon" aria-hidden="true"></i>
	<div class="flex-grow-1 min-w-0">
	<?php if ($att_worst !== ''): ?><p class="gp-dsummary-levels" data-dash="summary-levels"><?php foreach (array('critical' => 'gp-badge-bad', 'warning' => 'gp-badge-warn') as $lv => $bc): if ($att_count[$lv]): ?>
		<span class="gp-badge <?= $bc ?> badge"><?= gp_e(gp_num($att_count[$lv]) . ' ' . gp_t($lv === 'critical' ? 'al_critical' : 'al_warning')) ?></span>
	<?php endif; endforeach; ?></p><?php endif; ?>
	<p class="gp-dsummary-text mb-0" data-dash="summary"><?= gp_e($summary[0]) ?>
		<a href="#dash-attention" class="gp-dsummary-att alert-link<?= $attention ? ' gp-dsummary-att-on' : '' ?>" data-dash="summary-att"><?= gp_e($summary[1]) ?></a></p>
	</div>
</section>

<?php ob_start(); ?>
<?php /* ------------------------------------------------------------ needs your attention */ ?>
<section class="gp-dcard card gp-dspan-12 gp-attention" id="dash-attention" aria-label="<?= gp_e(gp_t('dash_att_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_att_title')) ?> <?php if ($attention): ?><span class="gp-card-sub"><?= gp_num(count($attention)) ?></span><?php endif; ?></div></div>
	<div class="card-body">
	<?php if (!$attention): ?>
	<p class="gp-help" data-dash="attention-none"><?= gp_e(gp_t('dash_att_none')) ?></p>
	<?php else: ?>
	<?php
	$at_first = 0;   // the list is sorted: the first alert is the worst one
	$at_n = array('critical' => 0, 'warning' => 0);
	foreach ($attention as $at0) { $at_n[(($at0[0]['level'] ?? '') === 'critical') ? 'critical' : 'warning']++; }
	$at_sum = ($at_n['critical'] ? gp_num($at_n['critical']) . ' ' . gp_t('al_critical') : '') . ($at_n['critical'] && $at_n['warning'] ? ' · ' : '') . ($at_n['warning'] ? gp_num($at_n['warning']) . ' ' . gp_t('al_warning') : '');
	$at_row = function ($at) { $al = $at[0]; $crit = (($al['level'] ?? '') === 'critical'); ob_start(); ?>
		<li class="gp-alert gp-alert-<?= $crit ? 'critical' : 'warning' ?> list-group-item list-group-item-<?= $crit ? 'danger' : 'warning' ?>" data-alert="<?= gp_e((string)$al['id']) ?>">
			<i class="bi <?= $crit ? 'bi-exclamation-octagon' : 'bi-exclamation-triangle' ?> gp-alert-icon" aria-hidden="true"></i>
			<span class="gp-badge <?= $crit ? 'gp-badge-bad' : 'gp-badge-warn' ?> badge"><?= gp_e(gp_t($crit ? 'al_critical' : 'al_warning')) ?></span>
			<span class="gp-alert-text"><?= gp_e($at[1]) ?></span>
			<span class="gp-alert-btns"><?php foreach ($at[2] as $b): if ($b[0] === 'link'): ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_e($b[2]) ?>"><?= gp_e($b[1]) ?></a>
			<?php else: ?>
				<form method="post" action="index.php?r=<?= gp_e($b[2]) ?>"<?= $b[4] !== '' ? ' data-confirm="' . gp_e($b[4]) . '"' : '' ?>>
					<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
					<?php foreach ($b[3] as $fk => $fv): ?><input type="hidden" name="<?= gp_e($fk) ?>" value="<?= gp_e($fv) ?>"><?php endforeach; ?>
					<button type="submit" class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm"><?= gp_e($b[1]) ?></button>
				</form>
			<?php endif; endforeach; ?></span>
		</li>
	<?php return ob_get_clean(); }; ?>
	<div id="dash-alerts">
	<ul class="gp-alert-list list-group" data-alerts-first="1"><?= $at_row($attention[$at_first]) ?></ul>
	<?php if (count($attention) > 1): ?>
	<details class="gp-alerts-more" data-open-wide="1">
		<summary><span class="gp-alerts-sum"><?= gp_e($at_sum) ?></span> <span class="gp-alerts-show">— <?= gp_e(sprintf(gp_t('dash_alerts_show'), gp_num(count($attention) - 1))) ?></span><span class="gp-alerts-hide">— <?= gp_e(gp_t('dash_alerts_hide')) ?></span></summary>
		<ul class="gp-alert-list list-group"><?php foreach ($attention as $i => $at) { if ($i !== $at_first) { echo $at_row($at); } } ?></ul>
	</details>
	<?php endif; ?>
	</div>
	<?php endif; ?>
	</div>
</section>
<?php $att_html = ob_get_clean(); ?>
<?php if ($attention) { echo $att_html; }   // an open alert: the list comes straight after the summary ?>

<?php /* the cron setup card (a required job never ran): under the summary, so the summary stays the first thing on the page */ ?>
<?php if (!empty($cron_card)): ?>
<div class="gp-dcard card gp-dspan-12" id="cron-setup">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('cron_title')) ?></div></div>
	<div class="card-body">
	<p class="gp-help"><?= gp_e(gp_t('cron_help')) ?></p>
	<?php if ($cron_lines): ?>
	<p class="gp-help"><?= gp_e(gp_t('cron_open')) ?> <code class="gp-mono">crontab -e</code></p>
	<pre class="gp-mono gp-ltr gp-pre"><?= gp_e(implode("\n", $cron_lines)) ?></pre>
	<?php else: ?>
	<p class="gp-note alert alert-secondary" role="status"><?= gp_e(gp_t('cron_card_nolines')) ?></p>
	<?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('cron_source_' . $cron['mode'])) ?><?php if (in_array($cron['mode'], array('file', 'cache'), true) && $cron['age'] !== null): ?> (<?= gp_e(gp_age(time() - (int)$cron['age'])) ?> <?= gp_e(gp_t('ago')) ?>)<?php endif; ?></p>
	</div>
</div>
<?php endif; ?>

<?php /* ------------------------------------------------------------ four cards: the Metis stats row (icon tile, label, big number, a line under it) */ ?>
<?php $chg = gp_kpi_change($ov['has'] ? $ov['requests'] : null, $ov['prev_requests']);
	// The change against the previous 24 hours, as the Metis delta line: an arrow up or down, the number in the text.
	$delta = function ($c, $text) { if ($c === '') { return '<small class="gp-stat-delta">' . gp_e($text) . '</small>'; }
		$up = $c[0] === '+'; return '<small class="gp-stat-delta ' . ($up ? 'text-success-emphasis' : 'text-danger-emphasis') . '"><i class="bi ' . ($up ? 'bi-arrow-up' : 'bi-arrow-down') . '" aria-hidden="true"></i> ' . gp_e($text) . '</small>'; };
	$stat = function ($key, $icon, $tone, $label_html, $value_html, $sub_html, $attrs = '') {
		return '<div class="gp-dspan-3"><section class="gp-dcard4 card stats-card h-100" data-card="' . gp_e($key) . '"' . $attrs . '><div class="card-body"><div class="d-flex align-items-start">'
			. '<div class="flex-shrink-0"><div class="stats-icon bg-' . $tone . ' bg-opacity-10 text-' . $tone . '" aria-hidden="true"><i class="bi ' . gp_e($icon) . '"></i></div></div>'
			. '<div class="flex-grow-1 ms-3 min-w-0"><h2 class="gp-dcard4-label h6 mb-0 text-muted">' . $label_html . '</h2>'
			. '<p class="gp-dcard4-value">' . $value_html . '</p>' . $sub_html . '</div></div></div></section></div>'; }; ?>
<?= $stat('all', 'bi-activity', 'primary', gp_e(gp_t('dash_c4_all')), $ov['has'] ? gp_e(gp_num($ov['requests'])) : '—',
	$chg !== '' ? $delta($chg, sprintf(gp_t('dash_c4_vs'), $chg)) : $delta('', gp_t('dash_period_24h'))) ?>
<?= $stat('bots', 'bi-robot', 'warning', gp_e(gp_t('dash_c4_bots')) . gp_tip('dash_bots'),
	($ov['has'] ? gp_e(gp_num($ov['bots'])) : '—') . ($ov['has'] ? ' <span class="gp-dcard4-share">' . gp_e(sprintf(gp_t('dash_c4_share'), gp_num(100 * $ov['bot_share'], 0) . ' %')) . '</span>' : ''),
	'<small class="gp-dcard4-sub">' . gp_e(sprintf(gp_t('dash_c4_would'), gp_num($ov['would']))) . '</small>'
	. ($ov['has'] ? '<small class="gp-dcard4-sub" data-dash="unverified">' . gp_e(sprintf(gp_t('dash_c4_unv'), gp_num($ov['unverified']), gp_num(100 * $ov['unverified_share'], 0) . ' %')) . gp_tip('dash_unv') . '</small>' : '')) ?>
<?= $stat('stopped', 'bi-shield-x', 'danger', gp_e(gp_t('dash_c4_stopped')), $ov['has'] ? gp_e(gp_num($ov['stopped'])) : '—',
	'<small class="gp-dcard4-sub">' . gp_e(sprintf(gp_t('dash_c4_stop_parts'), gp_num($ov['blocked']), gp_num($ov['limited']), gp_num($ov['failed']))) . '</small>') ?>
<?= $stat('checks', 'bi-patch-check', 'success', gp_e(gp_t('dash_c4_checks')), gp_e($chk[1]),
	'<small class="gp-dcard4-sub">' . gp_e(gp_t('dash_chk_' . $chk[0] . '_sub'))
	. (($chk[0] !== 'on' && gp_acl_allows($role_now, 'settings', 'GET')) ? ' <a href="index.php?r=settings#f-challenge-pct" data-dash="rollout-guide">' . gp_e(gp_t('dash_chk_guide')) . '</a>' : '') . '</small>',
	' data-check="' . gp_e($chk[0]) . '"') ?>

<?php /* ------------------------------------------------------------ people and bots, per hour */ ?>
<section class="gp-dcard card gp-dspan-12" id="dash-main" aria-label="<?= gp_e(gp_t('dash_pc_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_pc_title')) ?><?= $snapshot_stale ? $stale_badge : '' ?>
		<span class="gp-card-sub"><?= gp_e(sprintf(gp_t('dash_pc_sub'), date('T P'))) ?></span></div></div>
	<div class="card-body">
	<?php if (!$dash): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t($generated > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?> <a href="index.php?r=jobs"><?= gp_e(gp_t('dash_fix_jobs')) ?></a></p>
	<?php else:
		$days7 = isset($dash['days7']) && is_array($dash['days7']) ? $dash['days7'] : array();
		$lastweek = isset($dash['lastweek']) && is_array($dash['lastweek']) ? $dash['lastweek'] : array();
		$ev24 = array(); $ev7 = array();
		if ($hours) { $h0 = (int)$hours[0]['t']; foreach ($events as $ev) { if ($ev[0] >= $h0) { $ev24[] = $ev; } } }
		if ($days7) { $d0 = (int)$days7[0]['t']; foreach ($events as $ev) { if ($ev[0] >= $d0) { $ev7[] = $ev; } } }
		gp_tabs_begin('dmain', array('h24' => gp_t('dash_range_24h'), 'd7' => gp_t('dash_range_7d')));
		gp_tab_begin('dmain', 'h24', gp_t('dash_pc_title_24h'));
		echo '<div class="gp-dchart-wrap gp-pchart-wrap">' . gp_dash_people_chart($hours, $lastweek, $ev24, false, 'h24', $can_logs) . '</div>';
		echo gp_dash_people_legend(count($lastweek) === count($hours) && $lastweek, (bool)$ev24);
		gp_tab_end();
		gp_tab_begin('dmain', 'd7', gp_t('dash_pc_title_7d'));
		// PF-3: the hidden tab is sent inert and drawn when it opens (the tab script); without scripts a note says so.
		echo '<noscript><p class="gp-help">' . gp_e(gp_t('dash_pc_noscript')) . '</p></noscript><template data-gp-lazy="d7">';
		echo '<div class="gp-dchart-wrap gp-pchart-wrap">' . gp_dash_people_chart($days7, array(), $ev7, true, 'd7', $can_logs) . '</div>';
		echo gp_dash_people_legend(false, (bool)$ev7) . '<p class="gp-help">' . gp_e(gp_t('dash_pc_nolw')) . '</p>';
		echo '</template>';
		gp_tab_end();
		gp_tabs_end(); ?>
	<?php if ($can_logs): ?><p class="gp-help"><?= gp_e(gp_t('dash_pc_help')) ?></p><?php endif; ?>
	<?php if ($ev7): ?>
	<div class="gp-pc-evlist" data-dash="events"><span class="gp-label form-label"><?= gp_e(gp_t('dash_pc_events_title')) ?></span>
		<ul><?php foreach (array_reverse($ev7) as $ev): ?><li data-event="<?= gp_e($ev[1]) ?>"><span class="gp-mono"><?= gp_e(date('D H:i', (int)$ev[0])) ?></span> <?= gp_e($ev[2]) ?></li><?php endforeach; ?></ul></div>
	<?php endif; ?>
	<details class="gp-pc-numbers">
		<summary><?= gp_e(gp_t('dash_pc_numbers')) ?></summary>
		<div class="gp-table-wrap table-responsive"><table class="gp-table gp-dtable table table-hover align-middle" data-dash="hour-table">
			<thead class="table-light"><tr><th><?= gp_e(gp_t('dash_pc_hour')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_pc_people')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_pc_unv')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_pc_pass')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_pc_stop')) ?></th><?php if ($lastweek): ?><th class="gp-num"><?= gp_e(gp_t('dash_pc_lastweek')) ?></th><?php endif; ?></tr></thead>
			<tbody><?php foreach (array_reverse($hours, true) as $hi => $hb): $hsp = gp_dash_bucket_split($hb); ?>
			<tr><td class="gp-mono"><?= $can_logs ? '<a href="' . gp_dash_hour_link((int)$hb['t']) . '">' . gp_e(date('H:00', (int)$hb['t'])) . '</a>' : gp_e(date('H:00', (int)$hb['t'])) ?></td>
				<td class="gp-num"><?= gp_num($hsp[0]) ?></td><td class="gp-num"><?= gp_num($hsp[1]) ?></td><td class="gp-num"><?= gp_num($hsp[2]) ?></td>
				<td class="gp-num"><?= gp_num($hsp[3]) ?></td>
				<?php if ($lastweek): ?><td class="gp-num"><?= isset($lastweek[$hi]) ? gp_num((int)$lastweek[$hi]) : '—' ?></td><?php endif; ?></tr>
			<?php endforeach; ?></tbody></table></div>
	</details>
	<?php endif; ?>
	</div>
</section>

<?php /* ------------------------------------------------------------ biggest bots | where requests come from */ ?>
<?php $fams = isset($dash['families']) && is_array($dash['families']) ? $dash['families'] : null;
	$asn_names = gp_asn_names(); $asn_kinds = gp_asn_kinds(); ?>
<section class="gp-dcard card gp-dspan-7" id="dash-bots" aria-label="<?= gp_e(gp_t('dash_fam_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_fam_title')) ?><?= $snapshot_stale ? $stale_badge : '' ?> <span class="gp-card-sub"><?= gp_e(gp_t('dash_fam_sub')) ?></span></div></div>
	<div class="card-body">
	<?php if (!$dash): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t($generated > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?></p>
	<?php elseif ($fams === null): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_fam_old')) ?></p>
	<?php elseif (!$fams): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_fam_none')) ?></p>
	<?php else: ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table gp-dtable table table-hover align-middle" data-dash="families">
		<thead class="table-light"><tr><th><?= gp_e(gp_t('dash_fam_bot')) ?></th><th><?= gp_e(gp_t('dash_fam_net')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_fam_req')) ?></th><th><?= gp_e(gp_t('dash_fam_status')) ?></th><?php if ($can_logs): ?><th><span class="gp-visually-hidden"><?= gp_e(gp_t('dash_fam_details')) ?></span></th><?php endif; ?></tr></thead>
		<tbody><?php foreach ($fams as $f): if (!is_array($f) || count($f) < 8) { continue; } $fst = gp_dash_family_status($f); $fa = (int)$f[6]; ?>
		<tr data-family="<?= gp_e((string)$f[0]) ?>">
			<td class="gp-dname"><span class="gp-dtrunc"><?= gp_e((string)$f[0]) ?></span></td>
			<td><?= $fa > 0 ? gp_e(gp_asn_info($fa, $asn_names, $asn_kinds)[0]) : '—' ?>
				<span class="gp-help"><?= gp_e((int)$f[5] === 1 ? gp_t('dash_fam_addr1') : sprintf(gp_t('dash_fam_addr'), gp_num((int)$f[5]))) ?></span></td>
			<td class="gp-num"><?= gp_num((int)$f[1]) ?></td>
			<td><span class="gp-badge <?= $fst[1] ?> badge" data-status="<?= $fst[0] ?>"><?= gp_e(gp_t($fst[2])) ?></span></td>
			<?php if ($can_logs): ?><td><a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_dash_family_link($f) ?>"><?= gp_e(gp_t('dash_fam_details')) ?><span class="gp-visually-hidden">: <?= gp_e((string)$f[0]) ?></span></a></td><?php endif; ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
	</div>
</section>

<?php $asn_rows = isset($dash['top']['asns']) && is_array($dash['top']['asns']) ? $dash['top']['asns'] : array(); ?>
<section class="gp-dcard card gp-dspan-5" id="dash-networks" aria-label="<?= gp_e(gp_t('dash_net_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_net_title')) ?><?= $snapshot_stale ? $stale_badge : '' ?> <span class="gp-card-sub"><?= gp_e(gp_t('dash_net_sub')) ?></span></div></div>
	<div class="card-body">
	<?php if (!$asn_rows): ?>
	<p class="gp-note alert alert-secondary"><?= $dash ? gp_dash_geo_empty_html($geo, $cfg) : gp_e(gp_t($generated > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?></p>
	<?php else: ?>
	<ul class="gp-dnets" data-dash="networks"><?php foreach (array_slice($asn_rows, 0, 8) as $ar): $an = (int)$ar[0]; $ai = gp_asn_info($an, $asn_names, $asn_kinds);
		$tn = max(1, (int)$ar[1]); list($pp, $pu, $ps, $pl) = gp_dash_net_split($ar); ?>
		<li class="gp-dnet" data-asn="<?= $an ?>">
			<div class="gp-dnet-head"><?= $can_logs ? '<a href="' . gp_dash_top_link('asns', (string)$an) . '">' . gp_e($ai[0]) . '</a>' : gp_e($ai[0]) ?>
				<?php if ($ai[1] !== ''): ?><span class="gp-badge gp-badge-off gp-dnet-kind badge" data-kind="<?= gp_e($ai[1]) ?>"><?= gp_e(gp_t('dash_net_kind_' . $ai[1])) ?></span><?php endif; ?>
				<?php if ($ai[0] !== 'AS' . $an): ?><span class="gp-tech">AS<?= $an ?></span><?php endif; ?>
				<span class="gp-dnet-n"><?= gp_num((int)$ar[1]) ?></span></div>
			<span class="gp-dnet-bar" role="img" aria-label="<?= gp_e(gp_t('dash_net_pb') . ': ' . sprintf(gp_t('dash_net_people'), gp_num($pp)) . ', ' . sprintf(gp_t('dash_net_unv'), gp_num($pu)) . ', ' . sprintf(gp_t('dash_net_stop'), gp_num($ps)) . ', ' . sprintf(gp_t('dash_net_pass'), gp_num($pl))) ?>"><?php foreach (array(array('people', $pp), array('unv', $pu), array('stop', $ps), array('pass', $pl)) as $seg): ?><span class="gp-dnet-<?= $seg[0] ?>" style="width:<?= number_format(100.0 * $seg[1] / $tn, 2, '.', '') ?>%"></span><?php endforeach; ?></span>
			<span class="gp-help" data-dash="net-split"><?= gp_e(sprintf(gp_t('dash_net_people'), gp_num($pp))) ?> · <?= gp_e(sprintf(gp_t('dash_net_unv'), gp_num($pu))) ?> · <?= gp_e(sprintf(gp_t('dash_net_stop'), gp_num($ps))) ?> · <?= gp_e(sprintf(gp_t('dash_net_pass'), gp_num($pl))) ?></span>
		</li>
	<?php endforeach; ?></ul>
	<?= gp_dash_net_legend() ?>
	<p class="gp-help"><?= gp_e(gp_t('dash_net_help')) ?></p>
	<?php endif; ?>
	</div>
</section>

<?php if (!$attention) { echo $att_html; }   // nothing open: the calm line stays in its old place, under the charts ?>

<?php /* ------------------------------------------------------------ details (collapsed): everything the dashboard showed before 2026.11.46 */ ?>
<details class="gp-ddetails gp-dspan-12" id="dash-details">
	<summary><span class="gp-ddetails-h"><?= gp_e(gp_t('dash_details_h')) ?></span> <span class="gp-card-sub"><?= gp_e(gp_t('dash_details_sub')) ?></span></summary>
<div class="gp-dash">

<?php /* ------------------------------------------------------------ 1. status strip */ ?>
<section class="gp-dstrip-card card gp-dspan-12" aria-label="<?= gp_e(gp_t('dash_strip')) ?>"><div class="card-body gp-dstrip" id="dash-strip">
	<div class="gp-dchip" data-chip="mode">
		<span class="gp-dchip-k"><?= gp_e(gp_t('dash_protection')) ?></span>
		<span class="gp-dchip-v"><span class="gp-badge <?= $pm['mode'] === 'enforcing' ? 'gp-badge-on' : ($pm['mode'] === 'partial' ? 'gp-badge-warn' : 'gp-badge-warn') ?> badge"><?= gp_e(gp_t('dash_mode_' . $pm['mode'])) ?></span></span>
		<?php if (($pm['share'] ?? null) !== null || !empty($pm['observe'])): ?>
		<span class="gp-dchip-s" data-dash="share"><?php if (($pm['share'] ?? null) !== null): ?><a href="index.php?r=settings#f-challenge-pct"><?= gp_e(sprintf(gp_t('dash_chal_share'), gp_num((int)$pm['share']))) ?></a><?php endif; ?><?php if (($pm['share'] ?? null) !== null && !empty($pm['observe'])): ?> · <?php endif; ?><?php if (!empty($pm['observe'])): ?><a href="index.php?r=settings#f-challenge-observe_tokens"><?= gp_e(gp_t('dash_observe_on')) ?></a><?php endif; ?></span>
		<?php endif; ?>
		<span class="gp-dchip-s"><a href="index.php?r=rules"><?= gp_num($rsum['enabled']) ?> / <?= gp_num($rsum['total']) ?> <?= gp_e(gp_t('dash_rules_short')) ?></a>
			· <a href="index.php?r=iplists"><?= gp_num($isum['enabled']) ?> / <?= gp_num($isum['total']) ?> <?= gp_e(gp_t('dash_lists_short')) ?></a></span>
	</div>
	<div class="gp-dchip" data-chip="alerts">
		<span class="gp-dchip-k"><?= gp_e(gp_t('al_title')) ?></span>
		<span class="gp-dchip-v"><?php if (!$alerts): ?><span class="gp-badge gp-badge-on badge"><?= gp_e(gp_t('dash_none_open')) ?></span><?php else: ?>
			<?php if ($sc['critical']): ?><span class="gp-badge gp-badge-bad badge"><?= gp_num($sc['critical']) ?> <?= gp_e(gp_t('al_critical')) ?></span><?php endif; ?>
			<?php if ($sc['warning']): ?><span class="gp-badge gp-badge-warn badge"><?= gp_num($sc['warning']) ?> <?= gp_e(gp_t('al_warning')) ?></span><?php endif; ?><?php endif; ?></span>
		<?php if ($alerts): ?><span class="gp-dchip-s"><a href="#dash-attention"><?= gp_e(gp_t('dash_show_alerts')) ?></a></span><?php endif; ?>
	</div>
	<div class="gp-dchip" data-chip="jobs">
		<span class="gp-dchip-k"><?= gp_e(gp_t('dash_jobs')) ?></span>
		<span class="gp-dchip-v"><span class="gp-badge <?= $sc['jobs_bad'] ? 'gp-badge-bad' : 'gp-badge-on' ?> badge"><?= gp_num($sc['jobs_ok']) ?> / <?= gp_num($sc['jobs_total']) ?> <?= gp_e(gp_t('dash_jobs_ok')) ?></span></span>
		<span class="gp-dchip-s"><?php if ($sc['jobs_neutral']): ?><span title="<?= gp_e(gp_t('dash_jobs_neutral_tip')) ?>"><?= gp_num($sc['jobs_neutral']) ?> <?= gp_e(gp_t('dash_jobs_neutral')) ?></span> · <?php endif; ?><a href="index.php?r=jobs"><?= gp_e(gp_t('al_open')) ?></a></span>
	</div>
	<div class="gp-dchip" data-chip="snapshot">
		<span class="gp-dchip-k"><?= gp_e(gp_t('dash_snapshot_age')) ?></span>
		<span class="gp-dchip-v"><?php if ($generated > 0): ?><?= gp_e(gp_age($generated)) ?> <?= gp_e(gp_t('ago')) ?><?= $stale_badge ?><?php else: ?><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('dash_no_snapshot_short')) ?></span><?php endif; ?></span>
	</div>
	<div class="gp-dchip" data-chip="version">
		<span class="gp-dchip-k"><?= gp_e(gp_t('dash_version')) ?></span>
		<span class="gp-dchip-v gp-mono"><?= gp_e($version === '' ? '-' : $version) ?></span>
		<?php if (gp_acl_allows($role ?? 'admin', 'update', 'GET')): ?><span class="gp-dchip-s"><a href="index.php?r=update"><?= gp_e(gp_t('nav_update')) ?></a></span><?php endif; ?>
	</div>
</div></section>

<?php /* ------------------------------------------------------------ 2. KPI tiles */ ?>
<?php
$hours = isset($dash['hours']) ? $dash['hours'] : array();
$series = function ($f) use ($hours) { $o = array(); foreach ($hours as $b) { $o[] = is_callable($f) ? $f($b) : (int)($b[$f] ?? 0); } return $o; };
$tiles = array(
	'requests'   => array('dash_k_requests', 'neutral', $series('n')),
	'allowed'    => array('dash_k_allowed', 'ok', $series('a')),
	'challenged' => array('dash_k_challenged', 'warn', $series(function ($b) { return (int)($b['c'] ?? 0) + (int)($b['p'] ?? 0); })),
	'blocked'    => array('dash_k_blocked', 'bad', $series('b')),
	'limited'    => array('dash_k_limited', 'accent', $series('r')),
	'would_act'  => array('dash_k_would', 'neutral', $series('m')),
);
?>
<?php if (!$kcur): ?>
<div class="gp-dcard card gp-dspan-12" id="dash-kpis">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_24h')) ?></div></div>
	<div class="card-body">
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_k_none')) ?> <a href="index.php?r=jobs"><?= gp_e(gp_t('dash_fix_jobs')) ?></a></p>
	</div>
</div>
<?php else: foreach ($tiles as $k => $td): $cv = $kcur[$k] ?? null; $pv = $kprev[$k] ?? null;
	$chg = gp_kpi_change($cv, $pv);
	$bad = in_array($k, array('blocked', 'limited'), true) && $chg !== '' && $chg[0] === '+';
	// 2026.12.01: every tile prints its number (P4 had replaced four of them with "Total in the cards above", which is not a number). ?>
<a class="gp-dtile card gp-dspan-2" href="<?= gp_dash_tile_link($k) ?>" data-tile="<?= gp_e($k) ?>"><div class="card-body">
	<span class="gp-dtile-label"><span class="gp-dtile-name"><?= gp_e(gp_t($td[0])) ?></span><?= $k === 'would_act' ? gp_tip('dash_would') : '' ?></span>
	<span class="gp-dtile-value"><?= $cv === null ? '—' : gp_e(gp_num((int)$cv)) ?></span>
	<span class="gp-dtile-delta <?= $bad ? 'gp-text-bad' : '' ?>"><?= $chg === '' ? '' : gp_e($chg) . ' ' . gp_e(gp_t('dash_vs_prev')) ?></span>
	<?php if ($k === 'challenged'): $cs = gp_dash_solve_rate($dash); ?>
	<span class="gp-dtile-extra" data-dash="solve-rate"><?= gp_e(gp_t('dash_unit_requests')) ?><br><?= gp_e(gp_t('dash_solve_rate')) ?>: <b><?= $cs === null ? '—' : gp_e(gp_num($cs, 0)) . ' %' ?></b> <?= gp_e(gp_t('dash_solve_rate_unit')) ?></span>
	<?php elseif ($k === 'requests' && isset($kcur['tok_real'])): $tn = max(1, (int)$kcur['requests']); ?>
	<span class="gp-dtile-extra" data-dash="tokshare" title="<?= gp_e(gp_t('dash_tokshare_tip')) ?>"><?= gp_e(sprintf(gp_t('dash_tokshare'), gp_num(100.0 * (int)$kcur['tok_real'] / $tn, 0), gp_num(100.0 * (int)($kcur['tok_observe'] ?? 0) / $tn, 0), gp_num(100.0 * (int)($kcur['tok_none'] ?? 0) / $tn, 0))) ?></span>
	<?php elseif ($k === 'would_act'): $nt = $kcur['no_token'] ?? null; ?>
	<span class="gp-dtile-extra"><?= gp_e(gp_t('dash_would_sub')) ?><?= $nt === null ? '' : '<br>' . gp_e(sprintf(gp_t('dash_would_notoken'), gp_num((int)$nt))) ?></span>
	<?php else: ?>
	<span class="gp-dtile-extra"><?= gp_e(gp_t('dash_period_24h')) ?></span>
	<?php endif; ?>
	<?= gp_dash_spark($td[2], $td[1], gp_t($td[0])) ?>
</div></a>
<?php endforeach; endif; ?>
<?php $mon = isset($s['monitor']) && is_array($s['monitor']) ? $s['monitor'] : null; ?>
<div class="gp-dchipnote card gp-dspan-12" id="dash-hidden" data-dash="hidden-chip" role="status">
	<?php if ($mon === null): ?>
	<span><?= gp_e(gp_t('mon_dash_unknown')) ?></span>
	<?php elseif (empty($mon['select'])): ?>
	<span data-dash="includes-all"><?= gp_e(gp_t('mon_dash_all')) ?></span> <a href="index.php?r=settings#set-monitor"><?= gp_e(gp_t('mon_settings')) ?></a>
	<?php else: ?>
	<span data-dash="hidden-n"><?= gp_e(sprintf(gp_t('mon_dash_hidden'), gp_num((int)($mon['hidden'] ?? 0)))) ?></span>
	<?php if (!empty($mon['by'])): ?><span class="gp-help">(<?= gp_e(implode(', ', array_map(function ($k, $n) { return gp_t('mon_cat_' . $k) . ' ' . gp_num((int)$n); }, array_keys($mon['by']), $mon['by']))) ?>)</span><?php endif; ?>
	<a href="index.php?r=logs&amp;x=0" data-dash="show-hidden"><?= gp_e(gp_t('mon_show')) ?></a> ·
	<a href="index.php?r=settings#set-monitor"><?= gp_e(gp_t('mon_settings')) ?></a>
	<span class="gp-help"><?= gp_e(gp_t('mon_dash_kpis')) ?></span>
	<?php endif; ?>
</div>

<?php /* ------------------------------------------------------------ 4a. rollout readiness */ ?>
<?php
$rd = isset($dash['readiness']) && is_array($dash['readiness']) ? $dash['readiness'] : array('rules' => array(), 'lists' => array());
$rrows = array();
foreach ($rules as $r) {
	if (empty($r['enabled']) || ($r['mode'] ?? '') !== 'monitor') { continue; }
	$h = isset($rd['rules'][$r['id']]) && is_array($rd['rules'][$r['id']]) ? $rd['rules'][$r['id']] : array('h24' => 0, 'd7' => 0, 'ips' => 0, 'devs' => 0, 'tok' => 0);
	$rrows[] = array('kind' => 'rule', 'name' => $r['name'] !== '' ? $r['name'] : $r['id'], 'id' => $r['id'], 'h' => $h, 'link' => 'index.php?r=rules', 'logs' => 'index.php?r=logs&amp;reason=' . gp_u('SH_RULE:' . $r['id'] . ',RULE:' . $r['id']));
}
foreach ($iplists as $l) {
	if (empty($l['enabled']) || ($l['mode'] ?? '') !== 'monitor') { continue; }
	$h = isset($rd['lists'][$l['type'] . ':' . $l['id']]) && is_array($rd['lists'][$l['type'] . ':' . $l['id']]) ? $rd['lists'][$l['type'] . ':' . $l['id']] : array('h24' => 0, 'd7' => 0, 'ips' => 0, 'devs' => 0, 'tok' => 0);
	$rrows[] = array('kind' => 'list', 'name' => $l['name'] !== '' ? $l['name'] : $l['id'], 'id' => $l['id'], 'h' => $h, 'link' => 'index.php?r=iplists', 'type' => $l['type'],
		'logs' => 'index.php?r=logs&amp;ipln=' . gp_u($l['id']) . '&amp;ipl=' . gp_u($l['type']));
}
usort($rrows, function ($a, $b) { return $b['h']['d7'] <=> $a['h']['d7']; });
$rr_hit = array_values(array_filter($rrows, function ($r) { return (int)$r['h']['d7'] > 0; }));
$rr_quiet = array_values(array_filter($rrows, function ($r) { return (int)$r['h']['d7'] <= 0; }));
?>
<section class="gp-dcard card gp-dspan-7" id="dash-ready" aria-label="<?= gp_e(gp_t('dash_ready_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_ready_title')) ?><?= gp_tip('dash_ready') ?><?= $snapshot_stale ? $stale_badge : '' ?>
		<span class="gp-card-sub"><?= gp_e(gp_t('dash_ready_sub')) ?></span></div></div>
	<div class="card-body">
	<?php if (!$rrows): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_ready_none')) ?> <a href="index.php?r=rules"><?= gp_e(gp_t('nav_rules')) ?></a> · <a href="index.php?r=iplists"><?= gp_e(gp_t('nav_iplists')) ?></a></p>
	<?php else: ?>
	<?php if ($rr_hit): ?>
	<div class="gp-table-wrap table-responsive"><table class="gp-table gp-dtable gp-dready table table-hover align-middle">
		<thead class="table-light">
			<tr><th rowspan="2"><?= gp_e(gp_t('dash_rd_name')) ?></th><th colspan="2" class="gp-num gp-dgroup"><?= gp_e(gp_t('dash_rd_hits')) ?></th>
				<th rowspan="2" class="gp-num"><?= gp_e(gp_t('dash_rd_addr')) ?></th><th rowspan="2" class="gp-num"><?= gp_e(gp_t('dash_rd_tok')) ?></th><th rowspan="2"><?= gp_e(gp_t('dash_rd_ready')) ?></th></tr>
			<tr><th class="gp-num"><?= gp_e(gp_t('dash_rd_h24')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_rd_d7')) ?></th></tr>
		</thead>
		<tbody>
		<?php foreach ($rr_hit as $rw):
			$rl = gp_ready_lines($rw['h'], $rw['kind'] === 'list' ? $rw['type'] : '', gp_ready_of($ready_ev ?? null, $rw['kind'] . 's', array('id' => $rw['id'], 'type' => $rw['type'] ?? '')));
			$hint = array($rl['code'], $rl['label']);
			$why = $rl['code'] === 'ready' ? $rl['bot'] : ($rl['code'] === 'review' ? $rl['people'] : ($rl['code'] === 'unknown' ? $rl['unknown'] : array())); ?>
		<tr data-ready="<?= gp_e($hint[0]) ?>">
			<td class="gp-dname"><a href="<?= $rw['logs'] ?>" dir="auto"><?= gp_e($rw['name']) ?></a>
				<span class="gp-badge gp-badge-off badge" data-type="<?= $rw['kind'] === 'rule' ? 'rule' : 'list-' . gp_e($rw['type']) ?>"><?= gp_e($rw['kind'] === 'rule' ? gp_t('dash_rd_t_rule') : gp_t('dash_rd_t_list_' . $rw['type'])) ?></span></td>
			<td class="gp-num"><?= gp_num((int)$rw['h']['h24']) ?></td><td class="gp-num"><?= gp_num((int)$rw['h']['d7']) ?></td>
			<td class="gp-num"><?= gp_num((int)$rw['h']['ips']) ?> / <?= gp_num((int)$rw['h']['devs']) ?></td>
			<td class="gp-num"><?= ((int)$rw['h']['d7'] > 0 && $hint[0] !== 'allow') ? gp_e(gp_num((float)$rw['h']['tok'], 1)) . '%' : '—' ?></td>
			<td><span class="gp-badge <?= gp_dash_ready_badge($hint[0]) ?> badge"><?= gp_e($hint[1]) ?></span>
				<?php if ($why): ?><span class="gp-help d-block" data-ready-why><?= gp_e(implode('. ', $why)) ?></span><?php endif; ?>
				<?php if ($rl['facts'] && $rl['code'] !== 'allow'): ?><details class="gp-help" data-ready-facts><summary><?= gp_e(gp_t('case_ev_seen')) ?></summary><?= gp_e(implode('. ', $rl['facts'])) ?></details><?php endif; ?></td>
		</tr>
		<?php endforeach; ?>
		</tbody></table></div>
	<?php endif; ?>
	<?php if (!$rr_hit): ?><p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_rd_nohits_all')) ?></p><?php endif; ?>
	<?php if ($rr_quiet): ?>
	<details class="gp-dquiet" id="dash-ready-quiet">
		<summary><?= gp_e(sprintf(gp_t(count($rr_quiet) === 1 ? 'dash_rd_quiet_one' : 'dash_rd_quiet'), gp_num(count($rr_quiet)))) ?> <span class="gp-dquiet-show">— <?= gp_e(gp_t('dash_rd_show')) ?></span><span class="gp-dquiet-hide">— <?= gp_e(gp_t('dash_rd_hide')) ?></span></summary>
		<ul class="gp-dquiet-list"><?php foreach ($rr_quiet as $rw): ?><li data-ready="none"><a href="<?= $rw['logs'] ?>" dir="auto"><?= gp_e($rw['name']) ?></a>
			<span class="gp-badge gp-badge-off badge" data-type="<?= $rw['kind'] === 'rule' ? 'rule' : 'list-' . gp_e($rw['type']) ?>"><?= gp_e($rw['kind'] === 'rule' ? gp_t('dash_rd_t_rule') : gp_t('dash_rd_t_list_' . $rw['type'])) ?></span></li><?php endforeach; ?></ul>
	</details>
	<?php endif; ?>
	<p class="gp-help"><?= gp_e(gp_t('dash_ready_help')) ?></p>
	<?php endif; ?>
	</div>
</section>

<?php /* ------------------------------------------------------------ 4b. challenge and CAPTCHA funnel */ ?>
<?php $fn = isset($dash['funnel']) && is_array($dash['funnel']) ? $dash['funnel'] : array(); ?>
<section class="gp-dcard card gp-dspan-5" id="dash-funnel" aria-label="<?= gp_e(gp_t('dash_funnel_title')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_funnel_title')) ?><?= gp_tip('dash_funnel') ?><?= $snapshot_stale ? $stale_badge : '' ?>
		<span class="gp-card-sub"><?= gp_e(gp_t('dash_period_24h')) ?></span></div></div>
	<div class="card-body">
	<p class="gp-help" data-dash="funnel-unit"><?= gp_e(gp_t('dash_funnel_unit')) ?></p>
	<?php if (($pm['share'] ?? null) !== null): ?><p class="gp-help" data-dash="funnel-share"><?= gp_e(sprintf(gp_t('dash_funnel_share'), gp_num((int)$pm['share']))) ?></p><?php endif; ?>
	<?php $any = false; foreach (array('js', 'captcha') as $lv) { if (!empty($fn[$lv]['served'])) { $any = true; } } ?>
	<?php if (!$fn): ?>
		<p class="gp-note alert alert-secondary"><?= gp_e(gp_t($generated > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?></p>
	<?php elseif (!$any): ?>
		<p class="gp-note alert alert-secondary"><?= gp_e(gp_t('dash_funnel_none')) ?> <a href="index.php?r=rules"><?= gp_e(gp_t('nav_rules')) ?></a></p>
	<?php else: foreach (array('js', 'captcha') as $lv): $f = $fn[$lv] ?? array(); $served = (int)($f['served'] ?? 0);
		if ($lv === 'captcha' && $served === 0) { echo '<p class="gp-help">' . gp_e(gp_t('dash_funnel_nocap')) . '</p>'; continue; } ?>
	<div class="gp-funnel" data-level="<?= $lv ?>">
		<div class="gp-funnel-h"><?= gp_e(gp_t('dash_lv_' . $lv)) ?><?php if ($lv === 'captcha' && isset($f['median_s']) && $f['median_s'] !== null): ?>
			<span class="gp-card-sub"><?= gp_e(gp_t('dash_c_median')) ?>: <?= gp_e(gp_num((float)$f['median_s'], 1)) ?> s</span><?php endif; ?></div>
		<?php foreach (array('served' => 'ok', 'solved' => 'info', 'passed' => 'ok') as $st => $color): $v = (int)($f[$st] ?? 0); $w = $served > 0 ? max($v > 0 ? 1.5 : 0, min(100, 100.0 * $v / $served)) : 0; ?>
		<div class="gp-funnel-row"><span class="gp-funnel-k"><?= gp_e(gp_t('dash_fn_' . $st)) ?></span>
			<span class="gp-funnel-bar"><span style="width:<?= number_format($w, 1, '.', '') ?>%;background:<?= gp_chart_color($color) ?>"></span></span>
			<span class="gp-funnel-v"><?= gp_num($v) ?><?php if ($st !== 'served' && $served > 0): ?> <small>(<?= gp_e(sprintf(gp_t('dash_fn_pct'), gp_num(100.0 * $v / $served, 0))) ?>)</small><?php endif; ?></span></div>
		<?php endforeach; ?>
		<div class="gp-funnel-row"><span class="gp-funnel-k"><?= gp_e(gp_t('dash_fn_failed')) ?></span>
			<span class="gp-funnel-bar"><span style="width:<?= number_format($served > 0 ? max((int)($f['failed'] ?? 0) > 0 ? 1.5 : 0, min(100, 100.0 * (int)($f['failed'] ?? 0) / $served)) : 0, 1, '.', '') ?>%;background:<?= gp_chart_color('bad') ?>"></span></span>
			<span class="gp-funnel-v"><?= gp_num((int)($f['failed'] ?? 0)) ?></span></div>
	</div>
	<?php endforeach; endif; ?>
	</div>
</section>

<?php /* ------------------------------------------------------------ 5. top lists in tabs */ ?>
<?php
$kinds = array('ips' => 'dash_tab_ips', 'devices' => 'dash_tab_devices', 'uas' => 'dash_tab_uas', 'paths' => 'dash_tab_paths', 'countries' => 'dash_tab_countries', 'asns' => 'dash_tab_asns');
$total_req = (int)($kcur['requests'] ?? 0);
$tl = isset($dash['top']) && is_array($dash['top']) ? $dash['top'] : array();
$tl_tabs = array();
foreach ($kinds as $k => $lab) { $tl_tabs[$k] = gp_t($lab); }
?>
<section class="gp-dcard card gp-dspan-12" id="dash-top" aria-label="<?= gp_e(gp_t('dash_top')) ?>">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_top')) ?><?= $snapshot_stale ? $stale_badge : '' ?> <span class="gp-card-sub"><?= gp_e(gp_t('dash_top_sub2')) ?></span></div></div>
	<div class="card-body">
	<?php if (!$dash): ?>
	<p class="gp-note alert alert-secondary"><?= gp_e(gp_t($generated > 0 ? 'dash_no_dash' : 'dash_no_snapshot')) ?> <a href="index.php?r=jobs"><?= gp_e(gp_t('dash_fix_jobs')) ?></a></p>
	<?php else: gp_tabs_begin('dtop', $tl_tabs);
		foreach ($kinds as $k => $lab):
			$rows = isset($tl[$k]) && is_array($tl[$k]) ? $tl[$k] : array();
			gp_tab_begin('dtop', $k, gp_t($lab)); ?>
		<?php if (!$rows): ?>
			<p class="gp-note alert alert-secondary"><?= in_array($k, array('countries', 'asns'), true) ? gp_dash_geo_empty_html($geo, $cfg) : gp_e(gp_t('dash_top_none')) ?></p>
		<?php else: ?>
		<?php if ($k === 'ips' && isset($s['identify']) && is_array($s['identify']) && !empty($s['identify']['ip'])): $idn = $s['identify']; ?>
		<div class="gp-note gp-dident alert alert-secondary" id="dash-identify" data-dash="identify">
			<strong><?= gp_e(gp_t('dash_ident_title')) ?></strong>
			<a class="gp-mono gp-ltr" href="index.php?r=identity&amp;id=<?= gp_u((string)$idn['ip']) ?>"><?= gp_e((string)$idn['ip']) ?></a>
			· <?= gp_e(gp_num((int)$idn['n'])) ?> <?= gp_e(gp_t('dash_k_requests')) ?><?= $total_req > 0 ? ' (' . gp_e(gp_num(100.0 * (int)$idn['n'] / $total_req, 1)) . '%)' : '' ?>
			<?php if (!empty($idn['cc'])): ?>· <?= gp_flag_html((string)$idn['cc']) ?><?php endif; ?>
			<?php if (!empty($idn['asn'])): ?>· <a href="index.php?r=logs&amp;asn=<?= gp_u((string)$idn['asn']) ?>">AS<?= gp_e((string)(int)$idn['asn']) ?></a><?php endif; ?>
			<?php if (!empty($idn['first']) && !empty($idn['last'])): ?>· <?= gp_e(gp_t('dash_ident_seen')) ?> <span class="gp-mono"><?= gp_e(date('H:i', (int)$idn['first'])) ?>&ndash;<?= gp_e(date('H:i', (int)$idn['last'])) ?></span><?php endif; ?>
			<div class="gp-help"><?= gp_e(gp_t('dash_ident_ua')) ?>:
				<?php foreach ((array)($idn['uas'] ?? array()) as $ua): ?><span class="gp-mono gp-ltr gp-ident-ua"><?= gp_e(gv_cut((string)$ua[0], 90)) ?></span> (<?= gp_e(gp_num((int)$ua[1])) ?>) <?php endforeach; ?></div>
			<div class="gp-help"><?= gp_e(gp_t('dash_ident_paths')) ?>:
				<?php foreach ((array)($idn['paths'] ?? array()) as $pp): ?><span class="gp-mono gp-ltr"><?= gp_e(gv_cut((string)$pp[0], 60)) ?></span> (<?= gp_e(gp_num((int)$pp[1])) ?>) <?php endforeach; ?></div>
			<div class="gp-help"><?= gp_e(gp_t('dash_ident_none_org')) ?></div>
		</div>
		<?php endif; ?>
		<div class="gp-table-wrap table-responsive"><table class="gp-table gp-dtable table table-hover align-middle" data-top="<?= gp_e($k) ?>">
			<thead class="table-light"><tr><th><?= gp_e(gp_t($lab)) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_k_requests')) ?></th><th class="gp-num"><?= gp_e(gp_t('dash_share')) ?></th><th><?= gp_e(gp_t('dash_mix')) ?></th><th><?= gp_e(gp_t('dash_qa')) ?></th></tr></thead>
			<tbody>
			<?php foreach ($rows as $r): $key = (string)$r[0]; ?>
			<tr>
				<td class="gp-mono gp-ltr"><a class="gp-dtrunc" href="<?= gp_dash_top_link($k, $key) ?>"><?= $k === 'countries' ? gp_flag_html($key) : gp_e($k === 'asns' ? 'AS' . $key : $key) ?></a></td>
				<td class="gp-num"><?= gp_num((int)$r[1]) ?></td>
				<td class="gp-num"><?= $total_req > 0 ? gp_e(gp_num(100.0 * (int)$r[1] / $total_req, 1)) . '%' : '—' ?></td>
				<td><?= gp_dash_mixbar($r) ?></td>
				<td class="gp-dqa">
					<?php if (in_array($k, array('ips', 'devices'), true)): ?>
						<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=identity&amp;id=<?= gp_u($key) ?>"><?= gp_e(gp_t('dash_qa_identity')) ?></a>
						<?php if ($can_act): ?><details class="gp-qa"><summary class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm"><?= gp_e(gp_t('dash_qa_actions')) ?></summary><?= gp_quick_actions_html($key, 'index.php?r=dashboard&view=details', $role ?? 'admin') ?></details><?php endif; ?>
					<?php else: ?>
						<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= gp_dash_top_link($k, $key) ?>"><?= gp_e(gp_t('nav_logs')) ?></a>
						<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="<?= str_replace('r=logs', 'r=live', gp_dash_top_link($k, $key)) ?>&amp;minutes=60"><?= gp_e(gp_t('nav_live')) ?></a>
					<?php endif; ?>
				</td>
			</tr>
			<?php endforeach; ?>
			</tbody></table></div>
		<?php endif; ?>
	<?php gp_tab_end(); endforeach; gp_tabs_end(); endif; ?>
	</div>
</section>

<?php /* ------------------------------------------------------------ 6. system (compact) */ ?>
<?php
$geo = isset($geo) && is_array($geo) ? $geo : null;
$feeds = isset($feeds) && is_array($feeds) ? $feeds : array('failing' => array(), 'held' => array(), 'scheduled' => 0);
$perms = isset($perms) && is_array($perms) ? $perms : null;
?>
<div class="gp-dsys-title gp-dspan-12"><?= gp_e(gp_t('dash_system')) ?></div>

<section class="gp-dcard card gp-dspan-4" id="dash-sys-jobs">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_jobs')) ?> <a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=jobs"><?= gp_e(gp_t('al_open')) ?></a></div></div>
	<div class="card-body">
	<?php foreach ($jobs as $jn => $h): ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><a href="index.php?r=jobs&amp;job=<?= gp_u($jn) ?>"><?= gp_job_name_html($jn) ?></a></span>
		<?php $jst = gp_dash_job_state($jn, $h, $cron); ?>
		<span class="gp-stat-val"><span class="gp-badge <?= gp_job_badge($jst) ?> badge" data-job-state="<?= gp_e($jst) ?>"><?= gp_e(gp_t('job_s_' . $jst)) ?></span>
			<span class="gp-mono"><?= $h['last_success'] > 0 ? gp_e(gp_age($h['last_success'])) : '—' ?></span></span></div>
	<?php endforeach; ?>
	<p class="gp-help"><?= gp_e(gp_t('job_queue')) ?>: <span class="gp-mono"><?= gp_num((int)$queue['length']) ?></span><?= $queue['oldest_age'] !== null ? ' · ' . gp_e(gp_t('job_oldest')) . ' ' . gp_e(gp_age(time() - (int)$queue['oldest_age'])) : '' ?></p>
	</div>
</section>

<section class="gp-dcard card gp-dspan-4" id="dash-sys-redis">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_status')) ?></div></div>
	<div class="card-body">
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_redis')) ?></span>
		<span class="gp-badge <?= $redis_up ? 'gp-badge-on' : 'gp-badge-bad' ?> badge"><?= gp_e($redis_up ? gp_t('dash_redis_up') : gp_t('dash_redis_down')) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_redis_endpoint')) ?></span><span class="gp-stat-val gp-mono" dir="ltr"><?= gp_e($rinfo['endpoint']) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key">db / prefix / auth</span><span class="gp-stat-val gp-mono" dir="ltr"><?= gp_e($rinfo['db']) ?> / <?= gp_e($rinfo['prefix'] === '' ? '-' : $rinfo['prefix']) ?> / <?= gp_e($rinfo['auth'] ? 'on' : 'off') ?></span></div>
	<?php if (!empty($health['breaker'])): ?><div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_breaker')) ?></span><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('dash_breaker_open')) ?></span></div><?php endif; ?>
	<?php if (!empty($health['last_error'])): ?><div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_last_error')) ?></span><span class="gp-stat-val gp-mono" dir="ltr"><?= gp_e($health['last_error']) ?></span></div><?php endif; ?>
	<?php foreach (array('block', 'challenge', 'ratelimit') as $k): $on = !empty($cfg['enforce'][$k]); ?>
	<div class="gp-stat-row"><span class="gp-stat-key gp-mono">enforce.<?= gp_e($k) ?></span><span class="gp-badge <?= $on ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e($on ? gp_t('on') : gp_t('off')) ?></span></div>
	<?php endforeach; ?>
	<?php foreach (array('reputation', 'ml', 'clf') as $k): $on = !empty($cfg['signals'][$k]); ?>
	<div class="gp-stat-row"><span class="gp-stat-key gp-mono">signals.<?= gp_e($k) ?></span><span class="gp-badge <?= $on ? 'gp-badge-on' : 'gp-badge-off' ?> badge"><?= gp_e($on ? gp_t('on') : gp_t('off')) ?></span></div>
	<?php endforeach; ?>
	</div>
</section>

<?php if (!empty($storage) && is_array($storage)): $sw = $storage['warnings']; ?>
<section class="gp-dcard card gp-dspan-4" id="dash-sys-storage">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('ls_title')) ?> <span class="gp-badge <?= $sw ? 'gp-badge-warn' : 'gp-badge-on' ?> badge"><?= gp_e($sw ? gp_t('ls_attention') : gp_t('ls_ok')) ?></span></div></div>
	<div class="card-body">
	<?php foreach ($sw as $w): ?><p class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('ls_w_' . $w)) ?></p><?php endforeach; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_total')) ?></span><span class="gp-stat-val"><?= gp_e(gp_bytes($storage['total'])) ?><?php if ($storage['max_mb'] > 0): ?> / <?= gp_e(gp_bytes($storage['max_mb'] * 1048576)) ?><?php endif; ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_today')) ?></span><span class="gp-stat-val"><?= gp_e(gp_bytes($storage['today'])) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_archives')) ?></span><span class="gp-stat-val"><?= gp_e(gp_num($storage['archives'])) ?> · <?= gp_e(sprintf(gp_t('ls_kept'), gp_num($storage['retention_days']))) ?></span></div>
	<?php if (!empty($storage['waiting_days'])): ?>
	<div class="gp-stat-row" data-ls="waiting"><span class="gp-stat-key"><?= gp_e(gp_t('ls_waiting')) ?><?= gp_tip('ls_waiting') ?></span><span class="gp-stat-val"><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_num($storage['waiting_days'])) ?> · <?= gp_e(gp_bytes($storage['waiting_bytes'])) ?></span></span></div>
	<p class="gp-help" data-ls="waiting-reason"><?= gp_e(gp_t('ls_waiting_why')) ?> <?= gp_e($storage['waiting_reason']) ?><?= $storage['failed_notes'] !== '' ? ' · ' . gp_e(gp_t('ls_waiting_failed')) . ' ' . gp_e($storage['failed_notes']) : '' ?></p><?php endif; ?>
	<?php if (!empty($storage['avg_day'])): ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_projected')) ?><?= gp_tip('ls_projected') ?></span><span class="gp-stat-val"><?= gp_e(gp_bytes($storage['projected'])) ?> · <?= gp_e(sprintf(gp_t('ls_projected_avg'), gp_bytes($storage['avg_day']), gp_num($storage['retention_days']))) ?><?= !empty($storage['projection_estimated']) ? ' · ' . gp_e(sprintf(gp_t('ls_projected_est'), gp_num($storage['projection_estimated']))) : '' ?></span></div><?php endif; ?>
	<?php if (!empty($storage['store'])): ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_store')) ?><?= gp_tip('ls_store') ?></span><span class="gp-stat-val"><?= gp_e(gp_bytes($storage['store'])) ?></span></div><?php endif; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_free')) ?></span><span class="gp-stat-val"><?= $storage['free'] === null ? gp_e(gp_t('unknown')) : gp_e(gp_bytes($storage['free'])) ?><?php if ($storage['disk']): ?> / <?= gp_e(gp_bytes($storage['disk'])) ?><?php endif; ?></span></div>
	<?php $lq = isset($jobs['logrotate']['result']['quota']) ? (string)$jobs['logrotate']['result']['quota'] : ''; if ($lq !== ''): ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_quota')) ?></span><span class="gp-stat-val gp-mono gp-ltr"><?= gp_e($lq) ?></span></div><?php endif; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('ls_rotate')) ?></span><span class="gp-stat-val"><?= $storage['rotate'] === null ? gp_e(gp_t('never')) : gp_e(gp_age((int)$storage['rotate']['ts'])) . ' ' . gp_e(gp_t('ago')) ?></span></div>
	<?php if (!empty($pipeline) && is_array($pipeline)): $pv = (string)$pipeline['verdict']; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('pipe_title')) ?></span><span class="gp-badge <?= $pv === 'ok' ? 'gp-badge-on' : 'gp-badge-bad' ?> badge"><?= gp_e(gp_t('pipe_' . $pv)) ?></span></div><?php endif; ?>
	</div>
</section>
<?php endif; ?>

<section class="gp-dcard card gp-dspan-4" id="clf-labels">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_models')) ?> <a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=models#clf-labels"><?= gp_e(gp_t('nav_models')) ?></a></div></div>
	<div class="card-body">
	<div class="gp-card-title gp-dsub card-title"><?= gp_e(gp_t('mdl_labels_title')) ?><?= gp_tip('mdl_labels') ?></div>
	<?= gp_clf_labels_html(isset($clf_labels) ? $clf_labels : null) ?>
	<?php $mdl = isset($s['models']) && is_array($s['models']) ? $s['models'] : array();
	foreach (array('ml', 'clf') as $mk): $live = isset($mdl[$mk]['live']) && is_array($mdl[$mk]['live']) ? $mdl[$mk]['live'] : null; ?>
	<?php
	// The classifier's state is the Models page's (2026.11.47): a loadable bundle that did not pass its gates is "not eligible", not "ready".
	$m_ok = $live && !empty($live['loadable']) && empty($live['stale']);
	$m_inel = ($mk === 'clf' && $m_ok) ? gp_clf_live_eligible($mdl) : array(true, array());
	$m_key = !empty($live['loadable']) ? (empty($live['stale']) ? ($m_inel[0] ? 'dash_model_ok' : 'dash_model_not_eligible') : 'dash_model_stale') : 'dash_model_bad'; ?>
	<div class="gp-stat-row"><span class="gp-stat-key gp-mono"><?= gp_e($mk) ?></span><span class="gp-stat-val"><?php if ($live && !empty($live['exists'])): ?>
		<span class="gp-badge <?= $m_ok && $m_inel[0] ? 'gp-badge-on' : ($m_ok ? 'gp-badge-bad' : 'gp-badge-warn') ?> badge"<?= $mk === 'clf' ? ' data-clf-eligible="' . ($m_ok && $m_inel[0] ? '1' : '0') . '"' : '' ?><?= !$m_inel[0] && $m_inel[1] ? ' title="' . gp_e(implode('; ', $m_inel[1])) . '"' : '' ?>><?= gp_e(gp_t($m_key)) ?></span>
		<?php if (!empty($live['mtime'])): ?><span class="gp-mono"><?= gp_e(gp_age((float)$live['mtime'])) ?> <?= gp_e(gp_t('ago')) ?></span><?php endif; ?>
		<?php else: ?><span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('dash_model_none')) ?></span><?php endif; ?></span></div>
	<?php endforeach; ?>
	<?php // 2026.12.01: the classifier's candidate and its next training, so "not eligible, 10 days ago" says what happens next.
	$cand = isset($mdl['clf']['candidate']) && is_array($mdl['clf']['candidate']) ? $mdl['clf']['candidate'] : null;
	if ($cand && !empty($cand['exists'])): $c_ok = !empty($cand['loadable']) && empty($cand['stale']) && !empty($cand['eligible']); ?>
	<div class="gp-stat-row" data-dash="clf-candidate"><span class="gp-stat-key"><span class="gp-mono">clf</span> <?= gp_e(gp_t('dash_clf_cand')) ?></span><span class="gp-stat-val">
		<span class="gp-badge <?= $c_ok ? 'gp-badge-on' : 'gp-badge-warn' ?> badge"<?= !$c_ok && !empty($cand['not_eligible']) ? ' title="' . gp_e(implode('; ', array_map('strval', (array)$cand['not_eligible']))) . '"' : '' ?>><?= gp_e(gp_t($c_ok ? 'dash_model_ok' : 'dash_model_not_eligible')) ?></span>
		<?php if (!empty($cand['mtime'])): ?><span class="gp-mono"><?= gp_e(gp_age((float)$cand['mtime'])) ?> <?= gp_e(gp_t('ago')) ?></span><?php endif; ?></span></div>
	<?php endif; ?>
	<?php $cn = gp_clf_next_training($jobs, $cron, time()); ?>
	<div class="gp-stat-row" data-dash="clf-next" data-kind="<?= gp_e($cn[0]) ?>"><span class="gp-stat-key"><?= gp_e(gp_t('dash_clf_next')) ?></span><span class="gp-stat-val gp-help"><?php
		if ($cn[0] === 'at') { echo gp_e(sprintf(gp_t('dash_clf_next_at'), date('D Y-m-d H:i T', (int)$cn[1]), $cn[2])); }
		elseif ($cn[0] === 'due') { echo gp_e(sprintf(gp_t('dash_clf_next_due'), date('D Y-m-d H:i T', (int)$cn[1]))); }
		elseif ($cn[0] === 'none') { echo gp_e(gp_t('dash_clf_next_none')); }
		else { echo gp_e(gp_t('dash_clf_next_unknown')); } ?></span></div>
	<p class="gp-help" data-dash="clf-why"><?= gp_e(gp_t('dash_clf_why')) ?></p>
	</div>
</section>

<section class="gp-dcard card gp-dspan-4" id="dash-sys-geo">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_geo_feeds')) ?> <a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=geo"><?= gp_e(gp_t('nav_geo')) ?></a></div></div>
	<div class="card-body">
	<?php foreach (array('country' => 'dash_geo_country', 'asn' => 'dash_geo_asn') as $gk => $gl): $gi = $geo[$gk] ?? null; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t($gl)) ?></span><span class="gp-stat-val"><?php if ($gi && !empty($gi['valid'])): ?>
		<span class="gp-badge <?= ($gi['age_days'] ?? 0) > 45 ? 'gp-badge-warn' : 'gp-badge-on' ?> badge"><?= gp_e(sprintf(gp_t('dash_geo_age'), gp_num((int)($gi['age_days'] ?? 0)))) ?></span>
		<?php else: ?><span class="gp-badge gp-badge-off badge"><?= gp_e(gp_t('dash_geo_none')) ?></span><?php endif; ?></span></div>
	<?php endforeach; ?>
	<?php if (!empty($geo_warn)): ?><p class="gp-note gp-note-strong alert alert-warning"><?= gp_e(gp_t('dash_geo_fix')) ?></p><?php endif; ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_feeds')) ?></span><span class="gp-stat-val"><?= gp_num((int)$feeds['scheduled']) ?> <?= gp_e(gp_t('dash_feeds_sched')) ?><?php if ($feeds['failing']): ?>
		<span class="gp-badge gp-badge-bad badge"><?= gp_num(count($feeds['failing'])) ?> <?= gp_e(gp_t('dash_feeds_failing')) ?></span><?php endif; ?></span></div>
	</div>
</section>

<section class="gp-dcard card gp-dspan-4" id="dash-sys-perms">
	<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_perms')) ?> <a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" href="index.php?r=jobs#perms"><?= gp_e(gp_t('al_open')) ?></a></div></div>
	<div class="card-body">
	<?php if (!$perms): ?><p class="gp-help"><?= gp_e(gp_t('dash_perms_none')) ?></p><?php else: $pbad = count((array)$perms['unreadable']) + (int)$perms['writable_dirs'] + (int)$perms['writable_files'] + count((array)$perms['secret_readable']) + count((array)$perms['cron_not_exec']); ?>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_perms_state')) ?></span><span class="gp-badge <?= $pbad ? 'gp-badge-warn' : 'gp-badge-on' ?> badge"><?= gp_e(gp_t($pbad ? 'dash_perms_attn' : 'dash_perms_ok')) ?></span></div>
	<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_perms_scanned')) ?></span><span class="gp-stat-val"><?= gp_num((int)$perms['scanned']) ?> · <?= gp_e(gp_age((int)$perms['time'])) ?> <?= gp_e(gp_t('ago')) ?></span></div>
	<?php endif; ?>
	</div>
</section>

<?php /* ------------------------------------------------------------ 7. more (collapsed) */ ?>
<details class="gp-more gp-details gp-dspan-12" id="dash-more">
	<summary><?= gp_e(gp_t('dash_more')) ?></summary>
	<div class="gp-dmore">
		<?php $bv = isset($s['bot_verify']) && is_array($s['bot_verify']) ? $s['bot_verify'] : array();
		if (!empty($bv['unknown'])): ?>
		<div class="card card-body gp-dspan-12"><span class="gp-badge gp-badge-warn badge"><?= gp_e(gp_t('dash_verify_unknown')) ?></span> <span class="gp-stat-val"><?= gp_num((int)$bv['unknown']) ?></span>
			<p class="gp-help"><?= gp_e(gp_t('dash_verify_unknown_help')) ?></p></div>
		<?php endif; ?>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_holdout_gap')) ?></div></div>
			<div class="card-body">
			<?php if (empty($holdout['enabled'])): ?><p class="gp-note alert alert-secondary"><?= gp_dash_holdout_empty_html($cfg) ?></p><?php else: ?>
			<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('logs_holdout')) ?></span><span class="gp-stat-val"><?= gp_num((float)($holdout['holdout_challenge_rate'] ?? 0), 1) ?>%</span></div>
			<div class="gp-stat-row"><span class="gp-stat-key"><?= gp_e(gp_t('dash_enforce')) ?></span><span class="gp-stat-val"><?= gp_num((float)($holdout['enforced_challenge_rate'] ?? 0), 1) ?>%</span></div>
			<?php endif; ?>
			</div>
		</div>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_coverage')) ?></div></div>
			<div class="card-body">
			<p class="gp-help"><?= gp_e(gp_t('dash_coverage_sub')) ?></p>
			<?php foreach (gp_dash_coverage_rows($coverage, is_array($cfg) ? $cfg : array()) as $cv): list($k, $pc, $sig_off) = $cv; ?>
			<div class="gp-dcov" data-dash="cov-<?= gp_e($k) ?>"><div class="gp-row-head" style="justify-content:space-between"><span><span class="gp-mono"><?= gp_e($k) ?></span><?php if ($sig_off): ?> <span class="gp-stat-key" data-dash="cov-off"><?= gp_e(gp_t('dash_coverage_off')) ?></span><?php endif; ?></span><span class="gp-stat-val"><?= gp_num($pc, 1) ?>%</span></div>
				<div class="gp-bar-track"><div class="gp-bar-fill<?= $pc < 20 ? ' gp-bar-fill-warn' : '' ?>" style="width:<?= number_format(max(0, min(100, $pc)), 1, '.', '') ?>%"></div></div></div>
			<?php endforeach; ?>
			</div>
		</div>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_chart_score')) ?></div></div>
			<div class="card-body">
			<?= gp_chart_histogram(isset($s['sc_hist']) && is_array($s['sc_hist']) ? $s['sc_hist'] : array(), isset($s['esc_hist']) && is_array($s['esc_hist']) ? $s['esc_hist'] : array(), gp_t('logs_sc'), gp_t('logs_esc')) ?>
			</div>
		</div>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_chart_status')) ?></div></div>
			<div class="card-body">
			<?php $st_rows = isset($s['status']) && is_array($s['status']) ? $s['status'] : array();
			if ($st_rows): ?><?= gp_chart_bars($st_rows, array('color' => gp_chart_color('info'))) ?><?php else: ?><p class="gp-note alert alert-secondary"><?= gp_dash_status_empty_html($cfg) ?></p><?php endif; ?>
			</div>
		</div>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_chart_reasons')) ?></div></div>
			<div class="card-body">
			<?= gp_chart_bars(isset($s['reasons']) && is_array($s['reasons']) ? $s['reasons'] : array(), array('color' => gp_chart_color('accent'), 'reasons' => true)) ?>
			</div>
		</div>
		<div class="gp-dcard card gp-dspan-6">
			<div class="card-header"><div class="gp-dcard-title card-title gp-card-title"><?= gp_e(gp_t('dash_top_rules')) ?></div></div>
			<div class="card-body">
			<?php $rl = isset($top_old['rules']) && is_array($top_old['rules']) ? $top_old['rules'] : array();
			if (!$rl): ?><p class="gp-help"><?= gp_e(gp_t('dash_top_none')) ?></p><?php else: foreach ($rl as $r): ?>
			<div class="gp-stat-row"><a class="gp-stat-key gp-mono gp-ltr gp-truncate" href="index.php?r=logs&amp;reason=<?= gp_u('RULE:' . $r[0] . ',SH_RULE:' . $r[0]) ?>"><?= gp_reason_badge('RULE:' . (string)$r[0], false) ?></a><span class="gp-stat-val"><?= gp_e(gp_num((int)$r[1])) ?></span></div>
			<?php endforeach; endif; ?>
			</div>
		</div>
		<?php if (!empty($traffic['degraded'])): ?>
		<div class="gp-note gp-note-strong gp-dspan-12 alert alert-secondary"><?= gp_e(gp_t('dash_degraded')) ?>: <?= gp_num((int)$traffic['degraded']) ?> (<?= gp_pct((int)$traffic['degraded'], (int)($traffic['requests'] ?: 1)) ?>)</div>
		<?php endif; ?>
	</div>
</details>

</div>
</details>

</div>

<?= gp_dash_chart_words() ?>
<?= gp_dash_chart_script() ?>
