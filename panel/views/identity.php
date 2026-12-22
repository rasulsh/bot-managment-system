<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// One visitor (an address or a device id), a view under Traffic (2026.12.22): what it did, what is known about it, what can be done.
// This is the first page to open when a customer reports being blocked.
//
// In: $identity, $verdicts, $rows, $id_days, $filter, $shadow, $shadow_ran, $redis_up, $role.
// Paths, User-Agents and the identity itself were written by the client being judged: every value goes through gp_e().
$v = is_array($verdicts) ? $verdicts : array();
$self = 'index.php?r=identity&id=' . rawurlencode($identity);
?>
<?php if ($identity === ''): ?>
<section class="g-card g-pad g-vfind">
	<h1><?= gp_e(gp_t('id_title')) ?></h1>
	<form method="get" action="index.php" role="search">
		<input type="hidden" name="r" value="identity">
		<input class="g-inp g-ltr" type="text" name="id" maxlength="128" required placeholder="<?= gp_e(gp_t('ovr_identity')) ?>" aria-label="<?= gp_e(gp_t('ovr_identity')) ?>">
		<button class="g-btn g-p" type="submit"><?= gp_e(gp_t('vis_find')) ?></button>
	</form>
</section>
<?php return; endif; ?>
<?php
$id_is_ip = filter_var($identity, FILTER_VALIDATE_IP) !== false;
// The Request log with this visitor (and the same filters): it reads every day, compressed ones included (FL-10).
$id_logs = gp_logs_qs(array_intersect_key($filter, array('act' => 1, 'path' => 1)) + array($id_is_ip ? 'ip' : 'dev' => array('v' => array($identity), 'not' => false)));
$active = array();
foreach (array('deny', 'challenge', 'captcha', 'allow') as $k) { if (($v[$k . '_ttl'] ?? null) !== null) { $active[$k] = $v[$k . '_ttl']; } }
$last = $rows ? $rows[0] : array();
$asn = (int)($last['asn'] ?? 0);
$uas = array();                          // the browsers seen in the rows: User-Agent => count
$others = array();                       // the other side of an address / device: devices of an address, addresses of a device
foreach ($rows as $row) {
	$ua = (string)($row['ua'] ?? '');
	if ($ua !== '') { $uas[$ua] = ($uas[$ua] ?? 0) + 1; }
	$o = (string)($row[$id_is_ip ? 'dev' : 'ip'] ?? '');
	if ($o !== '') { $others[$o] = true; }
}
arsort($uas);
$label = gp_gt_get($identity);
?>
<a class="g-btn g-s g-vback" href="index.php?r=logs"><?= gp_icon('chevron-left') ?><?= gp_e(gp_t('nav_traffic')) ?></a>
<header class="g-vhead">
	<h1 class="g-ltr"><?= gp_e(sprintf(gp_t('id_title_for'), $identity)) ?></h1>
	<p><?= gp_e(implode(' · ', array_filter(array(gp_t($id_is_ip ? 'ovr_q_ip' : 'ovr_q_dev'), $asn > 0 ? gp_net_name($asn) : '', $uas ? gp_ua_short((string)key($uas)) : ''), 'strlen'))) ?>
		<?php if (!empty($last['cc'])): ?> <?= gp_flag_html((string)$last['cc']) ?><?php endif; ?></p>
	<p class="g-vtags">
		<?php foreach ($active as $k => $ttl): ?><span class="g-bd <?= $k === 'allow' ? 'g-ok' : ($k === 'deny' ? 'g-bad' : 'g-warn') ?>"><?= gp_e(gp_t('ovr_k_' . $k)) ?></span><?php endforeach; ?>
		<?php if (!empty($v['botok'])): ?><span class="g-bd g-blu"><?= gp_e(gp_t('vis_crawler')) ?></span><?php endif; ?>
		<?php if (!empty($v['botbad'])): ?><span class="g-bd g-bad"><?= gp_e(gp_t('vis_fake_crawler')) ?></span><?php endif; ?>
		<?php if (!empty($v['honeypot'])): ?><span class="g-bd g-bad"><?= gp_e(gp_t('vis_trap')) ?></span><?php endif; ?>
		<?php if ($label !== null): ?><span class="g-bd <?= $label === 1 ? 'g-bad' : 'g-ok' ?>"><?= gp_e(gp_t($label === 1 ? 'lbl_is_bot' : 'lbl_is_human')) ?></span><?php endif; ?>
	</p>
</header>

<?php if (!$redis_up): ?>
<p class="g-note g-vnote" role="alert"><?= gp_e(gp_t('err_redis')) ?></p>
<?php endif; ?>

<?php // The evidence first: what speaks for what, and what stopped this visitor, over the requests listed below.
$signs = gp_visitor_signs($rows);
$stoppers = gp_stoppers($rows, $role ?? '');
if ($rows): ?>
<section class="g-card g-pad g-vwhy" data-id="why">
	<div data-id="signs">
		<h2><?= gp_e(gp_t('dw_signs')) ?></h2>
		<?php foreach ($signs as $sg): ?>
		<div class="g-sig"><span class="g-bd <?= gp_e($sg[0]) ?>"><?= gp_e($sg[1]) ?></span><span title="<?= gp_e($sg[3]) ?>"><?= gp_e($sg[2]) ?><?php if ($sg[4] > 1): ?> <span class="g-mut">× <?= gp_e(gp_num($sg[4])) ?></span><?php endif; ?></span></div>
		<?php endforeach; ?>
		<?php if (!$signs): ?><p class="g-mut"><?= gp_e(gp_t('vis_no_signs')) ?></p><?php endif; ?>
	</div>
	<div data-id="stoppers">
		<h2><?= gp_e(gp_t('vis_stopped_by')) ?></h2>
		<?php foreach ($stoppers as $st): ?>
		<div class="g-sig"><span class="g-bd <?= $st['stopped'] ? 'g-bad' : 'g-warn' ?>"><?= gp_e(gp_t($st['stopped'] ? 'res_stopped' : 'res_checked')) ?></span>
			<span><?php if ($st['href'] !== ''): ?><a class="g-lnk" href="<?= gp_e($st['href']) ?>"><?= gp_e($st['name']) ?></a><?php else: ?><?= gp_e($st['name']) ?><?php endif; ?>
			<span class="g-mut"><?= gp_e(sprintf(gp_t('vis_stopped_n'), gp_plural($st['stopped'] + $st['checked'], 'request'), (date('Ymd', $st['last']) !== date('Ymd') ? date('m-d ', $st['last']) : '') . date('H:i', $st['last']))) ?></span></span></div>
		<?php endforeach; ?>
		<?php if (!$stoppers): ?><p class="g-mut"><?= gp_e(gp_t('vis_not_stopped')) ?></p><?php endif; ?>
	</div>
</section>
<?php endif; ?>

<div class="g-vg">
<aside class="g-va">
	<section class="g-card g-pad g-v-act">
		<h2><?= gp_e(gp_t('vis_act')) ?></h2>
		<?php if ($active): ?>
		<ul class="g-vlist" data-id="active">
			<?php foreach ($active as $k => $ttl): ?><li><b><?= gp_e(gp_t('ovr_k_' . $k)) ?></b><span><?= gp_e(gp_override_expires_text($ttl)) ?></span></li><?php endforeach; ?>
		</ul>
		<?php else: ?><p class="g-mut"><?= gp_e(gp_t('vis_none_active')) ?></p><?php endif; ?>
		<?= gp_override_shared_note($identity) ?>
		<?php foreach ((isset($shadow) && is_array($shadow) ? $shadow : array()) as $slist): ?>
		<p class="g-note" role="alert" data-shadow="1"><?= gp_e(str_replace('%s', $slist, gp_t('ovr_deny_shadowed'))) ?>
			<a class="g-lnk" href="index.php?r=iplists&amp;list=<?= gp_u($slist) ?>#ipl-entries"><?= gp_e(gp_t('ovr_shadow_link')) ?></a></p>
		<?php endforeach; ?>
		<?php if (!empty($v['deny_ttl']) && empty($shadow_ran)): ?>
		<p><a class="g-lnk" href="<?= gp_e($self) ?>&amp;shadow=1"><?= gp_e(gp_t('ovr_shadow_check')) ?></a></p>
		<?php elseif (!empty($shadow_ran) && !$shadow): ?>
		<p class="g-mut"><?= gp_e(gp_t('ovr_shadow_none')) ?></p>
		<?php endif; ?>
		<?= gp_msg('identity-override') ?>
		<?php
		$whos = array($id_is_ip ? 'ovr_q_ip' : 'ovr_q_dev' => $identity);
		$act_back = $self . '#msg-identity-override'; $ip = $id_is_ip ? $identity : '';
		$af_class = 'g-dw-foot g-act'; $af_shared = false; $af_custom = true;
		require __DIR__ . '/act_form.php'; ?>
		<?php if ($active && gp_acl_allows($role ?? '', 'identity', 'POST')): ?>
		<form method="post" action="<?= gp_e($self) ?>" class="g-vremove">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
			<input type="hidden" name="identity" value="<?= gp_e($identity) ?>">
			<button class="g-btn g-s" type="submit" name="override" value="clear"><?= gp_e(gp_t('vis_remove')) ?></button>
		</form>
		<?php endif; ?>
	</section>

	<section class="g-card g-pad g-v-know">
		<h2><?= gp_e(gp_t('vis_known')) ?></h2>
		<dl class="g-kv">
			<?php foreach (array('rep' => array('id_reputation', 'help_signals_reputation'), 'ml' => array('id_ml', 'help_signals_ml'), 'clf' => array('id_clf', 'help_signals_clf')) as $k => $w):
				if (($v[$k] ?? null) === null) { continue; } ?>
			<dt title="<?= gp_e(gp_t($w[1])) ?>"><?= gp_e(gp_t($w[0])) ?></dt><dd data-score="<?= gp_e($k) ?>"><?= gp_e(gp_num((int)$v[$k])) ?></dd>
			<?php endforeach; ?>
			<?php if ($others): ?>
			<dt><?= gp_e(gp_t($id_is_ip ? 'vis_devices' : 'vis_addresses')) ?></dt>
			<dd class="g-ltr"><?php foreach (array_slice(array_keys($others), 0, 4) as $o): ?><a class="g-lnk" href="index.php?r=identity&amp;id=<?= gp_u((string)$o) ?>"><?= gp_e((string)$o) ?></a> <?php endforeach; ?><?= count($others) > 4 ? '…' : '' ?></dd>
			<?php endif; ?>
			<dt><?= gp_e(gp_t('vis_requests')) ?></dt><dd><?= gp_e(gp_num(count($rows))) ?></dd>
			<?php if ($rows): ?><dt><?= gp_e(gp_t('logs_score')) ?></dt><dd data-score="sc"><?= gp_e(sprintf(gp_t('score_of'), max(array_map(function ($r) { return (int)($r['esc'] ?? ($r['sc'] ?? 0)); }, $rows)))) ?></dd><?php endif; ?>
		</dl>
	</section>

	<section class="g-card g-pad g-v-label" id="id-label" data-id="label">
		<h2><?= gp_e(gp_t('lbl_title')) ?></h2>
		<?php $lbl_form = gp_label_actions_html($identity, $self, $role ?? ''); ?>
		<?php if ($lbl_form !== ''): ?><?= $lbl_form ?>
		<?php else: ?><p><span class="g-bd <?= $label === 1 ? 'g-bad' : ($label === 0 ? 'g-ok' : '') ?>"><?= gp_e(gp_t($label === 1 ? 'lbl_is_bot' : ($label === 0 ? 'lbl_is_human' : 'lbl_is_none'))) ?></span></p><?php endif; ?>
		<?= gp_msg('identity-label') ?>
	</section>

	<?php if ($uas): ?>
	<section class="g-card g-pad g-v-ua">
		<h2><?= gp_e(gp_t('vis_browsers')) ?></h2>
		<?php foreach (array_slice($uas, 0, 3, true) as $ua => $n): $ua = (string)$ua; ?>
		<div class="g-vua">
			<p><b><?= gp_e(gp_ua_short($ua)) ?></b> <span class="g-mut"><?= gp_e(gp_plural($n, 'request')) ?></span></p>
			<p class="g-mut g-ltr g-vua-full"><?= gp_e($ua) ?></p>
			<?php if (gp_acl_allows($role ?? '', 'rules', 'POST')): // UX-2: not for a role that may only read; UX-8: one control each ?>
			<details class="gp-ua-menu" data-ua-menu>
				<summary class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm"><?= gp_e(gp_t('ua_menu')) ?></summary>
				<div class="gp-ua-menu-body">
					<a class="gp-btn gp-btn-ghost gp-btn-sm btn btn-outline-secondary btn-sm" data-ua-action="exact" href="index.php?r=rules&amp;new=1&amp;qua=<?= gp_u($ua) ?>"><?= gp_e(gp_t('rules_quick_block')) ?></a>
					<?= gp_ua_actions_html($ua, $role ?? '') ?>
				</div>
			</details>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</section>
	<?php endif; ?>
</aside>

<section class="g-card g-vmain">
	<div class="g-ch g-pad"><h2><?= gp_e(gp_t('id_recent')) ?></h2>
		<div class="g-r"><a class="g-btn g-s" href="<?= gp_e($id_logs) ?>" data-id="open-logs"><?= gp_e(gp_t('id_open_logs')) ?></a></div></div>
	<details class="g-more g-vfilter"<?= $filter ? ' open' : '' ?>>
		<summary><?= gp_e(gp_t('vis_filter')) ?></summary>
		<div class="g-filters"><?= gp_filter_form_html('identity', array(
			'act' => array('logs_act', 'is', gp_field_options('act'), 'flt_act', 'select'),
			'path' => array('logs_path', 'has', array(), 'flt_path')), $filter, array('id' => $identity)) ?></div>
	</details>
	<?php
	// Which days were searched and how far (today and yesterday, one time budget: gp_identity_search).
	$id_day_txt = array();
	$id_part = false;                        // a day was not searched to its end: "nothing found" is then not "nothing recorded"
	foreach ((isset($id_days) && is_array($id_days)) ? $id_days : array() as $dd) {
		$dl = substr($dd['date'], 0, 4) . '-' . substr($dd['date'], 4, 2) . '-' . substr($dd['date'], 6, 2);
		if (in_array($dd['state'], array('partial', 'skipped', 'cut'), true)) { $id_part = true; }
		$id_day_txt[] = sprintf(gp_t('id_day_' . $dd['state']), $dl, $dd['ts_to'] > 0 ? date('H:i', (int)$dd['ts_to']) : '—');
	}
	if ($id_day_txt): ?>
	<p class="g-vdays g-mut<?= $id_part ? ' g-part' : '' ?>" data-id="days"><?= gp_e(sprintf(gp_t('id_searched'), implode(', ', $id_day_txt))) ?></p>
	<?php endif; ?>
	<?php if (!$rows): ?>
	<div class="g-emp" data-id="empty"><?= gp_icon('inbox') ?><p><?= gp_e($id_part ? gp_t('id_not_found_part') : gp_t($filter ? 'flt_no_match' : 'id_not_found')) ?></p></div>
	<?php else: ?>
	<div class="g-tw"><table class="g-t g-vrows">
		<thead><tr><th scope="col"><?= gp_th_time('logs_time') ?></th><th scope="col"><?= gp_e(gp_t('tr_result')) ?></th><th scope="col" class="g-cp"><?= gp_e(gp_t('tr_page')) ?></th>
			<th scope="col" class="g-cw"><?= gp_e(gp_t('tr_why')) ?></th><th scope="col" class="g-num g-hn"><?= gp_e(gp_t('logs_score')) ?></th></tr></thead>
		<tbody>
		<?php foreach ($rows as $row):
			$res = gp_result($row['act'] ?? '');
			$why = gp_why($row);
			$all = implode('; ', array_map('gp_reason_label', array_filter((array)($row['rs'] ?? array()), 'is_string')));
			$ts = (int)($row['ts'] ?? 0);
			$rid = isset($row['rid']) && is_scalar($row['rid']) ? (string)$row['rid'] : '';
			$url = !empty($row['_id']) ? 'index.php?r=logs&ix=' . (int)$row['_id']
				: (isset($row['_s']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rid) ? gp_logs_qs(array('date' => date('Ymd', $ts)), array('row' => (int)$row['_s'], 'rid' => $rid)) : '');
			$q = (string)($row['q'] ?? '');
			$page = gp_url_show((string)($row['p'] ?? '')) . ($q !== '' ? '?' . gp_url_show($q) : '');
			$when = ($ts > 0 && date('Ymd', $ts) !== date('Ymd') ? date('m-d ', $ts) : '') . date('H:i:s', $ts); ?>
			<tr data-vrow>
				<td><?php if ($url !== ''): ?><a class="g-lnk" href="<?= gp_e($url) ?>"><time datetime="<?= gp_e(gmdate('c', $ts)) ?>"><?= gp_e($when) ?></time></a><?php else: ?><time datetime="<?= gp_e(gmdate('c', $ts)) ?>"><?= gp_e($when) ?></time><?php endif; ?></td>
				<td><span class="g-bd <?= gp_e($res[2]) ?>"><?= gp_e($res[1]) ?></span><?php if (isset($row['_out']['st'])): ?> <span class="g-mut"><?= (int)$row['_out']['st'] ?></span><?php endif; ?></td>
				<td class="g-el g-cp" title="<?= gp_e($page) ?>"><span class="g-ltr"><?= gp_e($page) ?></span></td>
				<td class="g-el g-cw <?= $why[1] ? 'g-why-test' : 'g-mut' ?>" title="<?= gp_e($all) ?>"><?= gp_e($why[0]) ?></td>
				<td class="g-num g-hn"><?= gp_e(gp_num((int)($row['esc'] ?? ($row['sc'] ?? 0)))) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
</section>
</div>
