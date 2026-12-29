<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Overview (2026.12.22): the four numbers of the last 24 hours, the traffic chart, what needs a decision, the fastest growing groups and
// the share that reached the shop. The full dashboard (health, funnel, jobs, storage, ...) stays at ?r=dashboard&view=details.
//
// In: $snapshot (the analyzer's, or null), $cases (gp_cases), $groups (gp_groups' list, or null without the index), $seen (gp_groups'), $kill, $kill_confirm,
// $pipeline, $span ('24h' | '7d'). Every name below was written by the client being judged: every value goes through gp_e().
$snap = is_array($snapshot ?? null) ? $snapshot : array();
$o = gp_dash_overview($snap);
$prev = isset($snap['kpi']['prev']) && is_array($snap['kpi']['prev']) ? $snap['kpi']['prev'] : array();
$cur = isset($snap['kpi']['cur']) && is_array($snap['kpi']['cur']) ? $snap['kpi']['cur'] : array();
$span = ($span ?? '') === '7d' ? '7d' : '24h';

// A change against the day before as a small badge: nothing without a day before to compare with.
$delta = function ($now, $before, $bad_up = false) {
	if ($before === null || $before <= 0) { return ''; }
	$p = (int)round(($now - $before) / $before * 100);
	if ($p === 0) { return ''; }
	$cls = $p > 0 ? ($bad_up ? 'g-bad' : '') : ($bad_up ? 'g-ok' : '');
	return '<span class="g-bd ' . $cls . '" title="' . gp_e(gp_t('ov_vs_before')) . '">' . ($p > 0 ? '+' : '−') . gp_e(gp_num(abs($p))) . '%</span>';
};

$stopped_now = (int)($cur['blocked'] ?? 0) + (int)($cur['limited'] ?? 0);
$stopped_prev = isset($prev['blocked']) ? (int)$prev['blocked'] + (int)($prev['limited'] ?? 0) : null;
// No number where the product pages are not recognised: 0 would read as "no scraper".
$susp = $groups === null || gp_pages_recognised($seen ?? null) === false ? null : gp_groups_suspected($groups);
// A number opens the requests it counted: the 24 hours up to the snapshot.
$gen = isset($snap['generated_at']) && is_numeric($snap['generated_at']) ? (int)$snap['generated_at'] : 0;
$range = $gen > 86400 ? '&from=' . rawurlencode(date('Y-m-d\TH:i', $gen - 86400)) . '&to=' . rawurlencode(date('Y-m-d\TH:i', $gen)) : '';
$numbers = array(
	array('activity', 'g-blu', gp_t('ov_requests'), $o['has'] ? gp_num($o['requests']) : '—', $o['has'] ? $delta($o['requests'], $o['prev_requests']) : '', 'index.php?r=logs' . $range),
	array('ban', 'g-bad', gp_t('ov_stopped'), $o['has'] ? gp_num($stopped_now) : '—', $o['has'] ? $delta($stopped_now, $stopped_prev) : '', 'index.php?r=logs&act=' . rawurlencode(gp_result_acts('stopped')) . $range),
	array('puzzle', 'g-warn', gp_t('ov_proved'), $o['has'] ? gp_num((int)($cur['challenged'] ?? 0)) : '—', $o['has'] ? $delta((int)($cur['challenged'] ?? 0), isset($prev['challenged']) ? (int)$prev['challenged'] : null) : '', 'index.php?r=logs&act=challenge' . $range),
	array('bot', 'g-pur', gp_t('ov_suspected'), $susp === null ? '—' : gp_num($susp['n']), $susp === null ? '' : $delta($susp['n'], $susp['prev'], true), 'index.php?r=logs&view=groups'),
);

// The share that reached the shop, from the same totals as the numbers above (without them: the chart's 24 hours).
$series = array('24h' => gp_series($snap, '24h'), '7d' => gp_series($snap, '7d'));
if ($o['has'] && isset($cur['requests'])) {
	$all_n = $o['requests'];
	$checked_n = min((int)($cur['challenged'] ?? 0), max(0, $all_n - $stopped_now));
	$in_n = max(0, $all_n - $stopped_now - $checked_n);
} else {
	$in_n = array_sum($series['24h']['in']);
	$all_n = $in_n + array_sum($series['24h']['stopped']);
	$checked_n = 0;
}
$share = $all_n > 0 ? $in_n / $all_n : null;
?>
<span id="dash-kill" class="g-anchor"></span><?php // old links to the switch and the alerts (?r=dashboard#dash-kill, #dash-attention) still land ?>
<?php if (!empty($kill_confirm) && !$kill && gp_acl_allows($role ?? '', 'dashboard', 'POST')): ?>
<div class="g-note g-warn" role="alertdialog" aria-labelledby="kc-t" data-ov="kill-confirm">
	<?= gp_icon('triangle-alert') ?>
	<div><b id="kc-t"><?= gp_e(gp_t('ov_pause_ask')) ?></b><p><?= gp_e(gp_t('ov_pause_text')) ?></p>
		<form method="post" action="index.php?r=dashboard" data-allow style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="confirm" value="1">
			<button type="submit" class="g-btn g-danger" name="killswitch" value="stop"><?= gp_e(gp_t('prot_pause')) ?></button>
			<a class="g-btn" href="index.php?r=dashboard"><?= gp_e(gp_t('cancel')) ?></a>
		</form></div>
</div>
<?php endif; ?>
<?= gp_protection_bar_html(gp_protection_now(), true) ?>
<?php if (!empty($pipeline) && is_array($pipeline) && ($pipeline['verdict'] ?? 'ok') !== 'ok'): ?>
<p class="g-note g-warn" role="status" data-ov="pipeline"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('pipe_' . $pipeline['verdict'])) ?> <a href="index.php?r=dashboard&amp;view=details"><?= gp_e(gp_t('ov_more')) ?></a></span></p>
<?php endif; ?>

<h1 class="sr-only"><?= gp_e(gp_t('nav_overview')) ?></h1>
<?= gp_derived_note($derived_at ?? null, $role ?? '') ?>
<div class="g-grid g-kp" data-ov="numbers">
	<?php foreach ($numbers as $n): ?>
	<a class="g-card g-k" href="<?= gp_e($n[5]) ?>"><span class="g-ic <?= $n[1] ?>"><?= gp_icon($n[0]) ?></span>
		<span><p><?= gp_e($n[2]) ?></p><b><?= gp_e($n[3]) ?></b></span><?= $n[4] ?></a>
	<?php endforeach; ?>
</div>
<?php if (!empty($stuck)): // 2026.12.46, panel/captchastuck.php ?>
<p class="g-note g-warn" data-ov="stuck" data-n="<?= (int)$stuck ?>"><?= gp_icon('puzzle') ?><span><?= gp_e(sprintf(gp_t($stuck === 1 ? 'ov_stuck_1' : 'ov_stuck'), gp_num($stuck))) ?><?php if (gp_acl_allows($role ?? '', 'captcha', 'GET')): ?> <a class="g-lnk" href="index.php?r=captcha#ct-stuck"><?= gp_e(gp_t('ov_stuck_go')) ?></a><?php endif; ?></span></p>
<?php endif; ?>

<div class="g-grid g-o2">
	<section class="g-card g-pad g-chart" data-ov="chart">
		<div class="g-ch">
			<div><h2><?= gp_e(gp_t('ov_traffic')) ?></h2><p><?= gp_e(sprintf(gp_t($span === '7d' ? 'ov_per_hour7' : 'ov_per_hour'), gp_tz_label())) ?></p></div>
			<div class="g-r"><div class="g-seg" role="group" aria-label="<?= gp_e(gp_t('ov_span')) ?>">
				<a href="index.php?r=dashboard" data-span="24h"<?= $span === '24h' ? ' aria-current="true"' : '' ?>><?= gp_e(gp_t('ov_24h')) ?></a>
				<a href="index.php?r=dashboard&amp;span=7d" data-span="7d"<?= $span === '7d' ? ' aria-current="true"' : '' ?>><?= gp_e(gp_t('ov_7d')) ?></a>
			</div></div>
		</div>
		<?php foreach ($series as $key => $s):
			$count = count($s['t']);
			$total = array();
			foreach ($s['t'] as $i => $t) { $total[] = $s['in'][$i] + $s['stopped'][$i]; }
			$max = $count ? gp_dash_nice_max(max(1, max($total), $s['before'] ? max($s['before']) : 0)) : 4; ?>
		<div data-chart="<?= $key ?>"<?= $key === $span ? '' : ' hidden' ?>>
			<div class="g-lg"><span><i style="background:var(--color-brand-500)"></i><?= gp_e(gp_t('ov_reached')) ?></span><span><i style="background:var(--color-orange-500)"></i><?= gp_e(gp_t('ov_held')) ?></span><?php if ($s['before']): ?><span><i class="g-dash"></i><?= gp_e(gp_t('ov_before')) ?></span><?php endif; ?></div>
			<?php if (!$count): ?>
			<div class="g-emp"><?= gp_icon('activity') ?><p><?= gp_e(gp_t('ov_nodata')) ?></p></div>
			<?php else:
				$labels = array();
				$every = max(1, (int)ceil($count / ($key === '7d' ? 7 : 6)));
				foreach ($s['t'] as $i => $t) {
					if ($key === '7d' ? (int)date('G', $t) === 0 : $i % $every === 0) { $labels[] = array($i, date($key === '7d' ? 'D' : 'H:00', $t)); }
				}
				$points = array();
				foreach ($s['t'] as $i => $t) { $points[] = array(date($key === '7d' ? 'D H:00' : 'H:00', $t), $s['in'][$i], $s['stopped'][$i], $s['before'] ? $s['before'][$i] : null); } ?>
			<div class="g-plot" data-points="<?= gp_e((string)json_encode($points)) ?>" data-l="<?= gp_e((string)json_encode(array(gp_t('ov_reached'), gp_t('ov_held'), gp_t('ov_before')))) ?>">
				<div class="g-axis" aria-hidden="true">
					<?php for ($i = 4; $i >= 0; $i--): ?><span><?= gp_e(gp_num($max * $i / 4)) ?></span><?php endfor; ?>
				</div>
				<div class="g-area">
					<svg viewBox="0 0 1000 100" preserveAspectRatio="none" role="img" aria-label="<?= gp_e(sprintf(gp_t('ov_chart_alt'), gp_num(array_sum($s['in'])), gp_num(array_sum($s['stopped'])))) ?>">
						<?php for ($i = 0; $i <= 4; $i++): ?><line x1="0" x2="1000" y1="<?= $i * 25 ?>" y2="<?= $i * 25 ?>" class="g-gl" vector-effect="non-scaling-stroke"/><?php endfor; ?>
						<defs><linearGradient id="g-grad-<?= $key ?>" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="g-stop-a"/><stop offset="1" class="g-stop-b"/></linearGradient></defs>
						<path d="<?= gp_path($s['in'], $max) ?> L1000 100 L0 100 Z" fill="url(#g-grad-<?= $key ?>)"/>
						<path d="<?= gp_path($s['in'], $max) ?>" class="g-line-in" vector-effect="non-scaling-stroke"/>
						<path d="<?= gp_path($s['stopped'], $max) ?>" class="g-line-out" vector-effect="non-scaling-stroke"/>
						<?php if ($s['before']): ?><path d="<?= gp_path($s['before'], $max) ?>" class="g-line-before" vector-effect="non-scaling-stroke"/><?php endif; ?>
						<line x1="0" x2="0" y1="0" y2="100" class="g-cursor" vector-effect="non-scaling-stroke" hidden/>
					</svg>
					<div class="g-xaxis" aria-hidden="true">
						<?php foreach ($labels as $l): ?><span style="left:<?= round($count > 1 ? $l[0] / ($count - 1) * 100 : 50, 2) ?>%"><?= gp_e($l[1]) ?></span><?php endforeach; ?>
					</div>
				</div>
				<div class="g-tip" hidden></div>
			</div>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</section>

	<section class="g-card g-first-sm" id="cases" data-ov="cases" tabindex="-1">
		<span id="dash-attention" class="g-anchor"></span><?php // inside the card: a grid cell of its own would push the card under the chart ?>
		<div class="g-ch g-pad"><h2><?= gp_e(gp_t('ov_cases')) ?></h2><?php if ($cases): ?><span class="g-bd g-bad"><?= gp_e(sprintf(gp_t('ov_open'), gp_num(count($cases)))) ?></span><?php endif; ?></div>
		<?php if (!$cases): ?>
		<?php $later = ($derived_at ?? null) === 0; ?>
		<div class="g-emp"><span class="g-ic <?= $later ? 'g-blu' : 'g-ok' ?>"><?= gp_icon($later ? 'info' : 'check') ?></span><p><?= gp_e(gp_t($later ? 'ov_nocases_later' : 'ov_nocases')) ?></p></div>
		<?php else:
			$head = array_slice($cases, 0, 5); $tail = array_slice($cases, 5); ?>
			<?php foreach ($head as $c) { require __DIR__ . '/overview_case.php'; } ?>
			<?php if ($tail): ?>
			<details class="g-more-cases"><summary><?= gp_e(sprintf(gp_t('ov_see_all'), gp_num(count($cases)))) ?></summary>
				<?php foreach ($tail as $c) { require __DIR__ . '/overview_case.php'; } ?>
			</details>
			<?php endif; ?>
		<?php endif; ?>
	</section>
</div>

<div class="g-grid g-o2">
	<section class="g-card" data-ov="groups">
		<div class="g-ch g-pad"><div><h2><?= gp_e(gp_t('ov_groups')) ?></h2><p><?= gp_e(gp_t('grp_sub')) ?></p></div>
			<a class="g-btn g-s g-r" href="index.php?r=logs&amp;view=groups"><?= gp_e(gp_t('see_all')) ?></a></div>
		<div class="g-notes"><?php require __DIR__ . '/pages_note.php'; ?></div>
		<?php if ($groups === null): ?>
		<div class="g-emp"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t(!empty($groups_pending) ? 'grp_later' : 'grp_noindex')) ?></p></div>
		<?php elseif (!$groups): ?>
		<div class="g-emp"><?= gp_icon('inbox') ?><p><?= gp_e(gp_t('grp_none')) ?></p></div>
		<?php else: $glist = gp_groups_fastest($groups, 5); require __DIR__ . '/traffic_groups.php'; endif; ?>
	</section>

	<section class="g-card g-gau" data-ov="share">
		<div class="g-pad">
			<h2><?= gp_e(gp_t('ov_share')) ?></h2><p class="g-mut"><?= gp_e(gp_t('ov_share_sub')) ?></p>
			<?php $v = $share === null ? 0 : $share; ?>
			<svg class="g-gauge" viewBox="0 0 200 112" role="img" aria-label="<?= gp_e(gp_t('ov_share') . ' ' . ($share === null ? gp_t('unknown') : (int)round($v * 100) . '%')) ?>">
				<path d="M16 100 A84 84 0 0 1 184 100" class="g-arc-bg" pathLength="100"/>
				<path d="M16 100 A84 84 0 0 1 184 100" class="g-arc" pathLength="100" stroke-dasharray="<?= round($v * 100, 2) ?> 100"/>
				<text x="100" y="94" text-anchor="middle"><?= $share === null ? '—' : (int)round($v * 100) . '%' ?></text>
			</svg>
		</div>
		<dl class="g-gf">
			<div><dt><?= gp_e(gp_t('res_in')) ?></dt><dd><?= gp_e(gp_num($in_n)) ?></dd></div>
			<div><dt><?= gp_e(gp_t('res_checked')) ?></dt><dd><?= gp_e(gp_num($checked_n)) ?></dd></div>
			<div><dt><?= gp_e(gp_t('res_stopped')) ?></dt><dd><?= gp_e(gp_num(max(0, $all_n - $in_n - $checked_n))) ?></dd></div>
		</dl>
		<p class="g-more-link"><a class="g-lnk" href="index.php?r=dashboard&amp;view=details"><?= gp_e(gp_t('ov_details')) ?></a></p>
	</section>
</div>

<script>
// The chart: 24 hours or 7 days without a page load, and the numbers of one hour under the pointer (or arrow keys). Without this script
// the two buttons are links and the chart is complete.
(function () {
	var box = document.querySelector('[data-ov="chart"]');
	if (!box) { return; }
	box.querySelectorAll('[data-span]').forEach(function (a) {
		a.addEventListener('click', function (e) {
			e.preventDefault();
			var k = a.getAttribute('data-span');
			box.querySelectorAll('[data-span]').forEach(function (x) { if (x === a) { x.setAttribute('aria-current', 'true'); } else { x.removeAttribute('aria-current'); } });
			box.querySelectorAll('[data-chart]').forEach(function (p) { p.hidden = p.getAttribute('data-chart') !== k; });
		});
	});
	var fmt = function (n) { try { return Number(n).toLocaleString('en-US'); } catch (e) { return String(n); } };
	box.querySelectorAll('.g-plot').forEach(function (plot) {
		var pts, names; try { pts = JSON.parse(plot.getAttribute('data-points')); names = JSON.parse(plot.getAttribute('data-l')); } catch (e) { return; }
		var area = plot.querySelector('.g-area'), svg = area.querySelector('svg'), tip = plot.querySelector('.g-tip'), cur = svg.querySelector('.g-cursor');
		var show = function (i) {
			if (i < 0 || i >= pts.length) { return; }
			var p = pts[i], x = pts.length > 1 ? i / (pts.length - 1) : 0.5;
			cur.removeAttribute('hidden'); cur.setAttribute('x1', x * 1000); cur.setAttribute('x2', x * 1000);
			tip.textContent = '';
			var h = document.createElement('b'); h.textContent = p[0]; tip.appendChild(h);
			[[names[0], p[1]], [names[1], p[2]], [names[2], p[3]]].forEach(function (r) {
				if (r[1] === null) { return; }
				var d = document.createElement('div'), a = document.createElement('span'), b = document.createElement('span');
				a.textContent = r[0]; b.textContent = fmt(r[1]); d.appendChild(a); d.appendChild(b); tip.appendChild(d);
			});
			tip.hidden = false;
			var left = area.offsetLeft + x * area.clientWidth;
			tip.style.left = Math.max(0, Math.min(plot.clientWidth - tip.offsetWidth, left + (x > 0.6 ? -tip.offsetWidth - 10 : 10))) + 'px';
		};
		area.addEventListener('pointermove', function (e) { var r = svg.getBoundingClientRect(); show(Math.round((e.clientX - r.left) / r.width * (pts.length - 1))); });
		area.addEventListener('pointerleave', function () { tip.hidden = true; cur.setAttribute('hidden', ''); });
	});
})();
</script>
