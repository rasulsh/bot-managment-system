<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// CAPTCHA types (2026.12.39, panel/captypes.php): which types are in use and which one is the default, the keys of the outside services with
// their real test, how each type and each rule does, and who solved one and carried on like a bot. The Monitoring operator sees everything
// but the keys form and changes nothing. In: $st (gp_ct_state), $counted (gp_ct_counted), $apps (gp_ac_counted), $stuck (gp_cs_counted), $trouble (gp_ct_trouble), $unusable, $rules.
$can = gp_acl_allows($role ?? '', 'captcha', 'POST');
$csrf = '<input type="hidden" name="csrf" value="' . gp_e(gp_csrf_token()) . '">';
$cfg = gp_cfg(); $keys = $st['keys'];
$ord = gp_ct_order();
$ready = function ($t) use ($keys) { return !gv_ct_is_ext($t) || (isset($keys[$t]) && gv_ct_keys_ready($keys[$t])); };
$cell = function ($key, $v, $cls = '') { return '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . ' data-l="' . gp_e(gp_t($key)) . '">' . $v . '</td>'; };
$th = function (array $ks) { foreach ($ks as $k) { echo '<th scope="col">' . ($k === '' ? '<span class="sr-only">' . gp_e(gp_t('ct_c_do')) . '</span>' : gp_e(gp_t($k))) . '</th>'; } };
$n = function ($v) { return $v ? gp_num($v) : '<span class="g-mut">0</span>'; };
$sec = function ($v) { return $v === null ? '<span class="g-mut">&mdash;</span>' : gp_e(gp_num($v, 0)) . ' s'; };
$stats = $counted['stats'] ?? array('types' => array(), 'rules' => array(), 'capped' => false);
$rname = array(); foreach ($rules as $r) { $rname[$r['id']] = $r['name']; }
?>
<div class="g-title"><h1><?= gp_e(gp_t('nav_captcha')) ?></h1><span class="g-mut"><?= gp_e(gp_t('ct_sub')) ?></span></div>
<!--gp-after-header-->
<div class="g-stack">
<?= gp_msg('captcha') ?>
<?php foreach ($trouble as $t => $x): ?>
<div class="g-note g-warn" role="status" data-ct-trouble="<?= gp_e($t . ':' . $x['r']) ?>"><?= gp_icon('triangle-alert') ?><span><?= gp_e(sprintf(gp_t('ct_trouble_' . $x['r']), gp_ct_label($t), $x['why'], gp_age($x['t']))) ?><?= $x['paused'] > 0 ? ' ' . gp_e(sprintf(gp_t('ct_paused'), gp_num((int)ceil($x['paused'] / 60)))) : '' ?></span></div>
<?php endforeach; ?>
<?php if ($unusable): ?>
<div class="g-note g-warn" role="status" data-ct-unusable="<?= count($unusable) ?>"><?= gp_icon('triangle-alert') ?><span><?= gp_e(gp_t('ct_unusable')) ?>
	<?php foreach ($unusable as $r): ?><a class="g-lnk" href="index.php?r=rules&amp;edit=<?= gp_u($r['id']) ?>#rule-editor"><?= gp_e($r['name']) ?></a> (<?= gp_e(gp_ct_label($r['captcha_type'])) ?>) <?php endforeach; ?></span></div>
<?php endif; ?>

<section class="g-card g-sec" id="ct-types" data-ct-multi="<?= $st['multi'] ? 1 : 0 ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_types_t')) ?></h2></div>
	<form method="post" action="index.php?r=captcha"><?= $csrf ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_types_t')) ?>"><table class="g-t g-stackt">
		<thead><tr><?php $th(array('ct_type', 'ct_c_on', 'ct_c_default', 'ct_c_ord', 'ct_c_note', '')); ?></tr></thead>
		<tbody><?php foreach (gv_ct_codes() as $t => $_): $ok = $ready($t); $on = isset($st['on'][$t]); $dis = $can && $ok ? '' : ' disabled'; ?>
		<tr data-ct-type="<?= gp_e($t) ?>">
			<td class="g-main-cell"><b><?= gp_e(gp_ct_label($t)) ?></b><div class="g-mut"><?= gp_e(gp_t(gv_ct_is_ext($t) ? 'ct_ext' : 'ct_built')) ?></div></td>
			<?= $cell('ct_c_on', '<input type="checkbox" name="on[]" value="' . gp_e($t) . '"' . ($on ? ' checked' : '') . $dis . ' aria-label="' . gp_e(sprintf(gp_t('ct_use'), gp_ct_label($t))) . '">') ?>
			<?= $cell('ct_c_default', '<input type="radio" name="default" value="' . gp_e($t) . '"' . ($st['default'] === $t ? ' checked' : '') . $dis . ' aria-label="' . gp_e(sprintf(gp_t('ct_use_default'), gp_ct_label($t))) . '">') ?>
			<?= $cell('ct_c_ord', '<input class="g-inp" type="number" min="1" max="' . count($ord) . '" name="ord[' . gp_e($t) . ']" value="' . (array_search($t, $ord, true) + 1) . '"' . ($can ? '' : ' disabled') . ' style="width:72px" aria-label="' . gp_e(sprintf(gp_t('ct_ord_of'), gp_ct_label($t))) . '">') ?>
			<?= $cell('ct_c_note', gp_e(gp_t('ct_x_' . $t)) . ($ok ? '' : ' <a class="g-lnk" href="#ct-' . gp_e($t) . '">' . gp_e(gp_t(isset($keys[$t]) && $keys[$t]['secret'] !== '' ? 'ct_need_test' : 'ct_need_keys')) . '</a>'), 'g-wide g-wrap') ?>
			<td class="g-act"><?php if (gp_acl_allows($role ?? '', 'captcha_try', 'GET') && (!gv_ct_is_ext($t) || ($keys[$t]['secret'] ?? '') !== '')): ?><a class="g-btn g-s" data-ct-try="<?= gp_e($t) ?>" href="index.php?r=captcha_try&amp;type=<?= gp_e($t) ?>" aria-label="<?= gp_e(gp_t('try_open') . ': ' . gp_ct_label($t)) ?>"><?= gp_e(gp_t('try_open')) ?></a><?php endif; ?></td>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<div class="g-body" style="padding-top:14px">
		<p class="g-mut"><?= gp_e(gp_t('ct_choice')) ?></p>
		<p class="g-mut"><?= gp_e(gp_t('ct_ord_x')) ?></p>
		<p class="g-mut"><?= gp_e(sprintf(gp_t('ct_fallback'), gp_ct_label($cfg['captcha']['type']))) ?></p>
		<?php if ($can): ?><button class="g-btn g-p g-formgo" type="submit" name="do" value="types"><?= gp_e(gp_t('save')) ?></button><?php endif; ?>
		<a class="g-lnk" style="margin-inline-start:10px" href="index.php?r=settings#set-captcha"><?= gp_e(gp_t('ct_more_settings')) ?></a>
	</div>
	</form>
</section>

<section class="g-card g-sec" id="ct-keys">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_keys_t')) ?></h2><?php if (gp_acl_allows($role ?? '', 'captcha_reach', 'GET')): ?><span class="g-r"><a class="g-btn g-s" href="index.php?r=captcha_reach" data-ct-reach><?= gp_e(gp_t('nav_captcha_reach')) ?></a></span><?php endif; ?></div>
	<div class="g-body">
	<p class="g-mut"><?= gp_e(gp_t('ct_keys_x')) ?></p>
	<?php foreach (gp_ct_ext() as $t): $k = $keys[$t] ?? array('site' => '', 'secret' => '', 'hosts' => array(), 'ok' => 0); $has = $k['secret'] !== ''; ?>
	<details class="g-fold" id="ct-<?= gp_e($t) ?>" data-ct-keys="<?= $k['ok'] ? 'ok' : ($has ? 'untested' : 'none') ?>"<?= !empty($open) && $open === $t ? ' open' : '' ?>>
		<summary><?= gp_e(gp_ct_label($t)) ?> <span class="g-bd <?= $k['ok'] ? 'g-ok' : ($has ? 'g-org' : '') ?>"><?= gp_e($k['ok'] ? sprintf(gp_t('ct_k_ok'), date('Y-m-d H:i', $k['ok'])) : gp_t($has ? 'ct_k_untested' : 'ct_k_none')) ?></span></summary>
		<p class="g-mut"><?= gp_e(gp_t('ct_kx_' . $t)) ?></p>
		<?php if ($can): ?>
		<form method="post" action="index.php?r=captcha" class="gp-form" data-gp-form autocomplete="off"><?= $csrf ?><input type="hidden" name="type" value="<?= gp_e($t) ?>">
			<?php $f1 = gp_fid(); $f2 = gp_fid(); $f3 = gp_fid(); $a = ' class="g-inp gp-ltr" type="text" autocomplete="off" spellcheck="false" autocapitalize="off" dir="ltr"'; ?>
			<?= gp_field($f1, gp_t('ct_f_site'), '<input id="' . gp_e($f1) . '"' . $a . ' name="site" maxlength="200" required value="' . gp_e($k['site']) . '">') ?>
			<?= gp_field($f2, gp_t('ct_f_secret'), '<input id="' . gp_e($f2) . '" class="g-inp gp-ltr" type="password" name="secret" maxlength="200" autocomplete="new-password" dir="ltr" value=""' . ($has ? '' : ' required') . '>', array('help' => gp_t($has ? 'ct_h_secret_set' : 'ct_h_secret'))) ?>
			<?= gp_field($f3, gp_t('ct_f_hosts'), '<input id="' . gp_e($f3) . '"' . $a . ' name="hosts" maxlength="2000" required value="' . gp_e($k['hosts'] ? implode(', ', $k['hosts']) : gp_ct_this_host()) . '">', array('help' => gp_t('ct_h_hosts'))) ?>
			<div class="gp-row-head">
				<button class="g-btn g-p g-formgo" type="submit" name="do" value="keys"><?= gp_e(gp_t('ct_keys_save')) ?></button>
				<?php if ($has): ?><a class="g-btn" href="index.php?r=captcha_try&amp;type=<?= gp_e($t) ?>" data-ct-test="<?= gp_e($t) ?>"><?= gp_e(gp_t('ct_test')) ?></a><?php endif; ?>
			</div>
		</form>
		<?php if ($has): ?><form method="post" action="index.php?r=captcha" style="margin-top:10px"><?= $csrf ?><input type="hidden" name="type" value="<?= gp_e($t) ?>">
			<?= gp_sure('<button class="g-btn g-s g-danger" type="submit" name="do" value="keys_remove">' . gp_e(gp_t('ct_keys_remove')) . '</button>', sprintf(gp_t('ct_keys_remove_sure'), gp_ct_label($t)), gp_t('ct_keys_remove'), 'g-btn g-s g-danger') ?></form><?php endif; ?>
		<?php endif; ?>
		<?= gp_msg('ct-' . $t) ?>
	</details>
	<?php endforeach; ?>
	</div>
</section>

<section class="g-card g-sec" id="ct-carried" data-ct-carried="<?= count($counted['items'] ?? array()) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_car_t')) ?><?php if (!empty($counted['items'])): ?> <span class="g-count"><?= gp_num(count($counted['items'])) ?></span><?php endif; ?></h2>
		<span class="g-r g-mut"><?= $counted ? gp_e(sprintf(gp_t('ap_pv_at'), gp_age($counted['at']))) : '' ?></span></div>
	<?php $pp = $counted['people'] ?? null; ?>
	<?php if (!$counted): ?><div class="g-emp"><span class="g-ic g-blu"><?= gp_icon('clock') ?></span><p><?= gp_e(gp_t('ct_car_wait')) ?></p></div>
	<?php elseif (is_array($pp) && $pp['limit'] <= 0): ?><div class="g-emp"><span class="g-ic g-blu"><?= gp_icon('clock') ?></span><p><?= gp_e(gp_t('ct_car_few')) ?></p></div>
	<?php elseif (!$counted['items']): ?><div class="g-emp"><span class="g-ic g-ok"><?= gp_icon('check') ?></span><p><?= gp_e(gp_t('ct_car_none')) ?></p></div>
	<?php else: ?>
	<p class="g-body g-mut"><?= gp_e(sprintf(gp_t('ct_car_x'), gp_num($pp['limit']), gp_num($pp['week_limit']))) ?> <span data-ct-ap="<?= gp_e($apm = gp_ap_state()['mode']) ?>"><?= gp_e(gp_t('ct_car_ap_' . $apm)) ?></span></p>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_car_t')) ?>"><table class="g-t g-stackt">
		<thead><tr><?php $th($can ? array('ap_c_who', 'ct_c_solved_t', 'ap_c_why', 'ct_c_last', '') : array('ap_c_who', 'ct_c_solved_t', 'ap_c_why', 'ct_c_last')); ?></tr></thead>
		<tbody><?php foreach ($counted['items'] as $it): list($name, $sub) = gp_ap_who($it); $w = $it['why'];
			$url = gp_ap_url($it, $counted['at'] - GP_CT_DAYS * 86400); $give = $can ? gp_ct_give_url($it, $st) : ''; ?>
		<tr data-ct-item="<?= gp_e($it['kind']) ?>">
			<td class="g-main-cell"><a class="g-lnk" href="<?= gp_e($url) ?>"><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($name) ?></bdi></a><div class="g-mut"><?= gp_e($sub) ?></div></td>
			<?= $cell('ct_c_solved_t', gp_e(implode(', ', array_map('gp_ct_label', $it['types'])))) ?>
			<td class="g-wide g-wrap"><?= gp_e(sprintf(gp_t($it['kind'] === 'reader' ? (empty($w['week']) ? 'ct_why_day' : 'ct_why_week') : 'ct_why_' . $it['kind']), gp_num($w['pages']), gp_num($w['limit']), gp_num($w['devs']))) ?></td>
			<?= $cell('ct_c_last', gp_e(gp_age($it['last']))) ?>
			<?php if ($can): ?><td class="g-act"><?php if ($it['asked'] !== ''): ?><span class="g-bd g-blu" data-ct-given><?= gp_e(sprintf(gp_t('ct_given'), gp_ct_label($it['asked']))) ?></span><?php endif; ?>
				<?php if ($give !== ''): ?><a class="g-btn g-s" data-ct-give href="<?= gp_e($give) ?>" aria-label="<?= gp_e(gp_t('ct_give') . ': ' . $name) ?>"><?= gp_e(gp_t('ct_give')) ?></a>
				<?php elseif ($it['asked'] === ''): ?><a class="g-lnk" href="#ct-types"><?= gp_e(gp_t('ct_give_none')) ?></a><?php endif; ?></td><?php endif; ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<?php endif; ?>
</section>

<?php // Who tried and could not solve it (2026.12.46, panel/captchastuck.php).
$cs = $stuck ?? null; $csi = $cs ? gp_cs_live($cs['items']) : array(); ?>
<section class="g-card g-sec" id="ct-stuck" data-cs-n="<?= (int)($cs['n'] ?? 0) ?>" data-cs-possible="<?= (int)($cs['possible'] ?? 0) ?>">
	<div class="g-ch"><h2><?= gp_e(gp_t('cs_t')) ?><?php if (!empty($cs['n'])): ?> <span class="g-count"><?= gp_num($cs['n']) ?></span><?php endif; ?></h2>
		<span class="g-r g-mut"><?= $cs ? gp_e(sprintf(gp_t('ap_pv_at'), gp_age($cs['at']))) : '' ?></span></div>
	<?= gp_msg('ct-stuck') ?>
	<p class="g-body g-mut"><?= gp_e(sprintf(gp_t('cs_x'), gp_num(GP_CS_MIN), gp_num(GP_CS_DAYS))) ?> <?= gp_e(gp_t('cs_join')) ?></p>
	<?php if (!$cs): ?><div class="g-emp"><span class="g-ic g-blu"><?= gp_icon('clock') ?></span><p><?= gp_e(gp_t('ct_car_wait')) ?></p></div>
	<?php elseif (!$csi): ?><div class="g-emp"><span class="g-ic g-ok"><?= gp_icon('check') ?></span><p><?= gp_e(gp_t('cs_none')) ?></p></div>
	<?php else: ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('cs_t')) ?>"><style>@media (min-width:1024px){#ct-stuck .g-t th:not(:first-child),#ct-stuck .g-t td:not(:first-child){padding-inline:8px}#ct-stuck .g-t td{vertical-align:middle}}</style><table class="g-t g-stackt" data-cs-table>
		<thead><tr><?php $th(array_merge(array('cs_c_dev', 'logs_ip', 'tr_network', 'tr_browser', 'cs_c_type', 'cs_c_tries', 'cs_c_when', 'al_c_products', 'cs_c_basket', 'ct_c_rule'), $can ? array('') : array())); ?></tr></thead>
		<tbody><?php foreach ($csi as $it): $day = date('Y-m-d', $it['from']);
			$link = function (array $q, $text) use ($day) { return '<a class="g-lnk" href="' . gp_e('index.php?' . http_build_query(array('r' => 'logs') + $q + array('from' => $day, 'x' => '0'))) . '"><bdi class="g-ltr" style="overflow-wrap:anywhere">' . gp_e($text) . '</bdi></a>'; };
			$by = $it['auto'] !== null ? gp_t('cs_by_auto') : ($it['by'] === 'rule' ? ($rname[$it['rule']] ?? gp_t('ct_r_gone')) : sprintf(gp_t('cs_by_' . $it['by']), gp_num($it['score']))); ?>
		<tr data-cs-item="<?= gp_e($it['id']) ?>" data-cs-by="<?= gp_e($it['auto'] !== null ? 'autopilot' : $it['by']) ?>" data-cs-possible="<?= gp_e($it['possible']) ?>">
			<td class="g-main-cell"><?= $it['dev'] !== '' ? $link(array('dev' => $it['dev']), $it['dev']) : gp_e($it['devs'] > 1 ? sprintf(gp_t('cs_devs'), gp_num($it['devs'])) : gp_t('cs_dev_none')) ?>
				<?php if ($it['possible'] !== ''): ?><div><span class="g-bd g-org"><?= gp_e(gp_t('cs_possible')) ?></span> <span class="g-mut"><?= gp_e(gp_t('cs_why_' . $it['possible'])) ?></span></div><?php endif; ?></td>
			<?= $cell('logs_ip', str_replace('overflow-wrap:anywhere', '', preg_replace_callback('~(?<=>)[0-9a-f:.]+(?=</bdi>)~i', function ($m) { return str_replace(':', ':<wbr>', $m[0]); }, $link(array('ip' => $it['ip']), $it['ip']))), 'g-wrap') ?>
			<?= $cell('tr_network', gp_e(gp_net_name($it['asn'])), 'g-wrap') ?>
			<?= $cell('tr_browser', '<span title="' . gp_e($it['ua']) . '">' . gp_e(gp_ua_short($it['ua'])) . '</span>', 'g-wrap') ?>
			<?= $cell('cs_c_type', gp_e(gp_ct_label($it['type'])), 'g-wrap') ?>
			<?= $cell('cs_c_tries', gp_num($it['n'])) ?>
			<?= $cell('cs_c_when', '<span style="white-space:nowrap">' . gp_e(date('m-d H:i', $it['from'])) . '&nbsp;&ndash;</span> <span style="white-space:nowrap">' . gp_e(date('m-d H:i', $it['to'])) . '</span>', 'g-wrap') ?>
			<?= $cell('al_c_products', $n($it['products'])) ?>
			<?= $cell('cs_c_basket', gp_e(sprintf(gp_t('cs_b_' . $it['basket']), gp_num($it['adds'])))) ?>
			<?= $cell('ct_c_rule', $it['auto'] === null && $it['by'] === 'rule' && isset($rname[$it['rule']]) ? '<a class="g-lnk" href="index.php?r=rules&amp;edit=' . gp_u($it['rule']) . '#rule-editor">' . gp_e($by) . '</a>'
				: (($it['auto'] !== null || $it['by'] === 'allowance') && gp_acl_allows($role ?? '', 'autopilot', 'GET') ? '<a class="g-lnk" href="index.php?r=autopilot">' . gp_e($by) . '</a>' : gp_e($by)), 'g-wrap') ?>
			<?php if ($can): ?><td class="g-act g-wrap"><?php if ($it['done'] !== ''): ?><span class="g-bd g-ok" data-cs-done="<?= gp_e($it['done']) ?>"><?= gp_e(gp_t('cs_done_' . $it['done'])) ?></span><?php endif; ?>
				<?php if ($it['do'] !== null): $w = $it['do'][0]; $lab = gp_t($w === 'allow' ? 'cs_allow' : 'undo'); $who = $it['dev'] !== '' ? $it['dev'] : $it['ip'];
					$b = '<button class="g-btn g-s" type="submit" name="what" value="' . gp_e($w) . '" data-cs-do="' . gp_e($w) . '" aria-label="' . gp_e($lab . ': ' . $who) . '">' . gp_e($lab) . '</button>'; ?>
				<form method="post" action="index.php?r=captcha"<?= $w === 'group' ? ' data-confirm="' . gp_e(gp_t('cs_group_sure')) . '"' : '' ?>><?= $csrf ?><input type="hidden" name="do" value="stuck"><input type="hidden" name="id" value="<?= gp_e($it['id']) ?>"><?= $w === 'group' ? gp_sure($b, gp_t('cs_group_sure'), $lab) : $b ?></form>
				<?php elseif ($it['no'] !== ''): ?><span class="g-mut" data-cs-no="<?= gp_e($it['no']) ?>"><?= gp_e(gp_t('cs_no_' . $it['no'])) ?></span><?php endif; ?></td><?php endif; ?>
		</tr>
		<?php endforeach; ?></tbody></table></div>
	<p class="g-card-foot"><?= gp_e(sprintf(gp_t('cs_sum'), gp_num($cs['n']), gp_num($cs['possible']))) ?><?= $cs['n'] > count($csi) ? ' ' . gp_e(sprintf(gp_t('cs_more'), gp_num(count($csi)))) : '' ?><?= $cs['n'] > $cs['looked'] ? ' ' . gp_e(sprintf(gp_t('cs_looked'), gp_num($cs['looked']))) : '' ?><?= $cs['capped'] ? ' ' . gp_e(sprintf(gp_t('ct_st_capped'), gp_num(GP_CT_ROWS))) : '' ?></p>
	<?php endif; ?>
</section>

<?php $row = function (array $c) use ($cell, $n, $sec) {
	return $cell('ct_c_shown', $n($c['shown'])) . $cell('ct_c_solved', $n($c['solved']) . ($c['shown'] > 0 && $c['solved'] > 0 ? ' <span class="g-mut">(' . gp_e(gp_num(min(100, 100 * $c['solved'] / $c['shown']), 0)) . ' %)</span>' : ''))
		. $cell('ct_c_failed', $n($c['failed'])) . $cell('ct_c_fb', $n($c['fb']) . ($c['fb_ok'] > 0 ? ' <span class="g-mut">(' . gp_e(sprintf(gp_t('ct_fb_ok'), gp_num($c['fb_ok']))) . ')</span>' : '')) . $cell('ct_c_sec', $sec($c['sec'])); }; ?>
<section class="g-card g-sec" id="ct-stats">
	<div class="g-ch"><h2><?= gp_e(gp_t('ct_st_t')) ?></h2><span class="g-r g-mut"><?= $counted ? gp_e(sprintf(gp_t('ap_pv_at'), gp_age($counted['at']))) : '' ?></span></div>
	<?php if (!$stats['types']): ?><div class="g-emp"><p><?= gp_e(gp_t('ct_st_none')) ?></p></div>
	<?php else: ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_st_t')) ?>"><table class="g-t g-stackt" data-ct-table="types">
		<thead><tr><?php $th(array('ct_type', 'ct_c_shown', 'ct_c_solved', 'ct_c_failed', 'ct_c_fb', 'ct_c_sec')); ?></tr></thead>
		<tbody><?php foreach (gv_ct_codes() as $t => $_): if (!isset($stats['types'][$t])) { continue; } ?>
		<tr data-ct-stat="<?= gp_e($t) ?>"><td class="g-main-cell"><b><?= gp_e(gp_ct_label($t)) ?></b></td><?= $row($stats['types'][$t]) ?></tr>
		<?php endforeach; ?></tbody></table></div>
	<h3 class="g-body" style="margin:18px 0 6px;font-size:15px"><?= gp_e(gp_t('ct_st_rules')) ?></h3>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ct_st_rules')) ?>"><table class="g-t g-stackt" data-ct-table="rules">
		<thead><tr><?php $th(array('ct_c_rule', 'ct_type', 'ct_c_shown', 'ct_c_solved', 'ct_c_failed', 'ct_c_fb', 'ct_c_sec')); ?></tr></thead>
		<tbody><?php foreach ($stats['rules'] as $r => $ts): foreach ($ts as $t => $c): $r = (string)$r; ?>
		<tr data-ct-rule="<?= gp_e($r) ?>"><td class="g-main-cell"><?php if (isset($rname[$r])): ?><a class="g-lnk" href="index.php?r=rules&amp;edit=<?= gp_u($r) ?>#rule-editor"><?= gp_e($rname[$r]) ?></a><?php else: ?><?= gp_e(gp_t($r === '' ? 'ct_r_settings' : ($r === 'override' ? 'ct_r_override' : 'ct_r_gone'))) ?><?php endif; ?></td>
			<?= $cell('ct_type', gp_e(gp_ct_label($t))) ?><?= $row($c) ?></tr>
		<?php endforeach; endforeach; ?></tbody></table></div>
	<p class="g-card-foot"><?= gp_e(gp_t('ct_st_x')) ?><?= $stats['capped'] ? ' ' . gp_e(sprintf(gp_t('ct_st_capped'), gp_num(GP_CT_ROWS))) : '' ?></p>
	<?php endif; ?>
</section>

<?php // The browser check inside Android apps (2026.12.45, panel/appcheck.php).
$pct = function ($k, $of) { return $of > 0 ? ' <span class="g-mut">(' . gp_e(gp_num(100 * $k / $of, 0)) . ' %)</span>' : ''; };
$ac = $apps ?? null; $acs = (string)$cfg['challenge']['app_status']; ?>
<section class="g-card g-sec" id="ct-apps">
	<div class="g-ch"><h2><?= gp_e(gp_t('ac_t')) ?></h2><span class="g-r g-mut"><?= $ac ? gp_e(sprintf(gp_t('ap_pv_at'), gp_age($ac['at']))) : '' ?></span></div>
	<p class="g-body g-mut"><?= gp_e(gp_t('ac_x')) ?></p>
	<?php if (!$ac): ?><div class="g-emp"><span class="g-ic g-blu"><?= gp_icon('clock') ?></span><p><?= gp_e(gp_t('ct_car_wait')) ?></p></div>
	<?php elseif (!$ac['apps']): ?><div class="g-emp"><p><?= gp_e(gp_t('ac_none')) ?></p></div>
	<?php else: ?>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ac_t')) ?>"><table class="g-t g-stackt" data-ac-table="apps">
		<thead><tr><?php $th(array('ac_c_app', 'ac_c_asked', 'ac_c_js', 'ac_c_nojs', 'ac_c_passed', 'ac_c_never')); ?></tr></thead>
		<tbody><?php foreach (array_merge($ac['apps'], count($ac['apps']) > 1 ? array($ac['total'] + array('sum' => 1)) : array()) as $a): $all = !empty($a['sum']); ?>
		<tr data-ac-app="<?= $all ? '*' : gp_e($a['app']) ?>"><td class="g-main-cell"><?php if ($all): ?><b><?= gp_e(gp_t('ac_all')) ?></b><?php elseif (isset($a['more'])): ?><?= gp_e(sprintf(gp_t('ac_more'), gp_num($a['more']))) ?><?php else: ?><bdi class="g-ltr" style="overflow-wrap:anywhere"><?= gp_e($a['app']) ?></bdi><?php endif; ?></td>
			<?= $cell('ac_c_asked', $n($a['asked'])) ?><?php foreach (array('js', 'nojs', 'passed', 'never') as $c) { echo $cell('ac_c_' . $c, $n($a[$c]) . ($a[$c] ? $pct($a[$c], $a['asked']) : '')); } ?></tr>
		<?php endforeach; ?></tbody></table></div>
	<h3 class="g-body" style="margin:18px 0 6px;font-size:15px"><?= gp_e(gp_t('ac_st_t')) ?></h3>
	<div class="gp-table-wrap" tabindex="0" role="region" aria-label="<?= gp_e(gp_t('ac_st_t')) ?>"><table class="g-t g-stackt" data-ac-table="status">
		<thead><tr><?php $th(array('ac_c_status', 'ac_c_asked', 'ac_c_passed')); ?></tr></thead>
		<tbody><?php foreach (array(200, 503) as $s): $a = $ac['arms'][$s]; ?>
		<tr data-ac-status="<?= $s ?>"><td class="g-main-cell"><b><?= $s ?></b></td><?= $cell('ac_c_asked', $n($a['asked'])) ?><?= $cell('ac_c_passed', $n($a['passed']) . $pct($a['passed'], $a['asked'])) ?></tr>
		<?php endforeach; ?></tbody></table></div>
	<?php $x = gp_ac_compare($ac['arms']); $pt = function ($v) { return ($v > 0 ? '+' : ($v < 0 ? '-' : '')) . gp_num(abs($v), 0); }; ?>
	<p class="g-body" data-ac-res="<?= gp_e($x['res']) ?>"><b><?= gp_e($x['res'] === 'few' ? sprintf(gp_t('ac_res_few'), gp_num(GP_AC_MIN)) : gp_t('ac_res_' . $x['res'])) ?></b>
		<?= $x['res'] === 'few' ? '' : gp_e(sprintf(gp_t('ac_range'), $pt($x['diff']), $pt($x['lo']), $pt($x['hi']))) ?></p>
	<?php endif; ?>
	<p class="g-card-foot"><?php if ($ac): ?><span data-ac-scanners="<?= (int)$ac['scanners'] ?>"><?= gp_e(sprintf(gp_t('ac_scanners'), gp_num($ac['scanners']))) ?></span>
		<?= $ac['mixed'] ? gp_e(sprintf(gp_t('ac_mixed'), gp_num($ac['mixed']))) : '' ?> <?= $ac['capped'] ? gp_e(sprintf(gp_t('ct_st_capped'), gp_num(GP_AC_ROWS))) : '' ?> <?php endif; ?><?= gp_e(gp_t('ac_foot')) ?>
		<?= gp_e(gp_t('lbl_challenge_app_status')) ?>: <a class="g-lnk" data-ac-set="<?= gp_e($acs) ?>" href="index.php?r=settings#f-challenge-app_status"><?= gp_e(gp_t('opt_challenge_app_status_' . $acs)) ?></a></p>
</section>
</div>
<script>
// A link to one service opens its form; the default is always on.
(function () {
	function open() { var d = document.querySelector(location.hash.slice(0, 4) === '#ct-' ? location.hash : '#-none'); if (d && d.tagName === 'DETAILS') { d.open = true; } }
	addEventListener('hashchange', open); open();
	document.querySelectorAll('#ct-types input[name=default]').forEach(function (r) { r.addEventListener('change', function () { r.closest('tr').querySelector('[type=checkbox]').checked = true; }); });
})();
</script>
