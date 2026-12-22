<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// One request (2026.12.22): the panel Traffic opens beside the list, and the same content on a page of its own without JavaScript.
//
// In: $row (one log row with _out), $f (the row's day, day view), $role, $list_url (the list the row was on, or ''), $lx (gp_lx_state),
// and for an index row $ix (its id) and $raw ($row is the original log line).
//
// Everything below was written by the client being judged: every value goes through gp_e().
$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
$ix = isset($ix) ? (string)$ix : '';
$raw = !empty($raw);
$ip = (string)($row['ip'] ?? '');
$dev = (string)($row['dev'] ?? '');
$ua = (string)($row['ua'] ?? '');
$res = gp_result($row['act'] ?? '');
$why = gp_why($row);
$asn = (int)($row['asn'] ?? 0);
$net = $asn > 0 ? gp_net_name($asn) : '';
$ts = (int)($row['ts'] ?? 0);
$p = (string)($row['p'] ?? '');
$q = (string)($row['q'] ?? '');
$group = isset($lx) && is_array($lx) ? gp_group_of($lx, $ua, $asn) : null;
$identity = $dev !== '' ? $dev : $ip;
$back = (($list_url ?? '') !== '' ? $list_url : ($ix !== '' ? gp_logs_qs(array()) : gp_logs_qs(isset($f) ? (array)$f : array())));
// An action here returns to that list, its message at this request's row (#msg-log-<row>, drawn by traffic_rows.php).
$act_back = $back . '#msg-log-' . (int)($row['_id'] ?? ($ix !== '' ? $ix : ($row['_s'] ?? 0)));
// Both identities of the request can be acted on: its address and, when there is one, its device id.
$whos = array_filter(array('ovr_q_ip' => $ip, 'ovr_q_dev' => $dev), 'strlen');

// What speaks for what: each reason the guard wrote, and the signs of a person.
$signs = array();
foreach (array_values(array_filter((array)($row['rs'] ?? array()), 'is_string')) as $code) {
	$i = gp_reason_info($code);
	$text = $i['ref'][0] !== '' ? gp_reason_label($code) : $i['name'];
	if ($i['monitor']) { $signs[] = array('g-pur', gp_t('sign_test'), $text, $i['explain'], $code); }
	elseif ($i['base'] === 'IPL_ALLOW' || $i['base'] === 'STAFF') { $signs[] = array('g-ok', gp_t('sign_allowed'), $text, $i['explain'], $code); }
	else { $signs[] = array('g-bad', gp_t('sign_bot'), $text, $i['explain'], $code); }
}
if ((string)($row['botv'] ?? '') === 'ok') { $signs[] = array('g-blu', gp_t('sign_crawler'), gp_t('why_verified'), '', ''); }
if ((string)($row['tok'] ?? '') === 'v') { $signs[] = array('g-ok', gp_t('sign_person'), gp_t('sign_cookie'), '', ''); }
if ((string)($row['cap'] ?? '') === 'ok') { $signs[] = array('g-ok', gp_t('sign_person'), gp_t('sign_captcha'), '', ''); }

$facts = array(
	array(gp_t('logs_time'), date('Y-m-d H:i:s', $ts) . ' ' . gp_tz_label()),
	array(gp_t('tr_page'), trim((string)($row['m'] ?? '') . ' ' . gp_url_show($p . ($q !== '' ? '?' . $q : '')))),
	array(gp_t('geo_cc'), (string)($row['cc'] ?? '')),
	array(gp_t('logs_device'), $dev !== '' ? $dev : gp_t('dev_none')),
	array(gp_t('logs_score'), sprintf(gp_t('score_of'), (int)($row['esc'] ?? ($row['sc'] ?? 0)))),
	array(gp_t('tr_codes'), implode(', ', array_filter((array)($row['rs'] ?? array()), 'is_string'))),
);

// Every field of the line, with its name and its key in the log.
$fields = array('ts' => array(gp_t('logs_time'), 'time'), 'm' => array(gp_t('logs_method'), ''), 'p' => array(gp_t('logs_path'), ''), 'q' => array(gp_t('logs_query'), 'query'),
	'ua' => array(gp_t('logs_ua'), ''), 'ref' => array(gp_t('logs_referer'), ''), 'sf' => array(gp_t('logs_sec_fetch'), ''), 'hc' => array(gp_t('logs_headers'), ''),
	'nav' => array(gp_t('logs_nav'), 'bool'), 'aj' => array(gp_t('logs_ajax'), 'bool'), 'uah' => array(gp_t('logs_uah'), ''), 'ip' => array(gp_t('logs_ip'), ''),
	'dev' => array(gp_t('logs_device'), ''), 'tok' => array(gp_field_name('tok'), 'fld'), 'bot' => array(gp_t('logs_bot'), ''), 'botv' => array(gp_field_name('botv'), 'fld'),
	'hp' => array(gp_t('id_honeypot'), 'bool'), 'cc' => array(gp_t('geo_cc'), ''), 'asn' => array(gp_t('geo_asn'), ''), 'sc' => array(gp_t('logs_sc'), ''),
	'esc' => array(gp_t('logs_esc'), ''), 'rep' => array(gp_t('id_reputation'), ''), 'ml' => array(gp_t('id_ml'), ''), 'clf' => array(gp_t('id_clf'), ''),
	'act' => array(gp_field_name('act'), 'fld'), 'sh' => array(gp_field_name('sh'), 'fld'), 'hold' => array(gp_field_name('hold'), 'fld'), 'ovr' => array(gp_field_name('ovr'), 'fld'),
	'cap' => array(gp_field_name('cap'), 'fld'), 'tl' => array(gp_field_name('tl'), 'fld'), 'cd' => array(gp_t('logs_c_cd'), ''), 'cdh' => array(gp_t('logs_c_cdh'), ''),
	'cdd' => array(gp_t('logs_c_cdd'), ''), 'ciu' => array(gp_t('logs_c_ciu'), ''), 'ci' => array(gp_t('logs_c_ci'), ''), 'rd' => array(gp_t('logs_c_rd'), 'bool'),
	'ms' => array(gp_t('logs_c_ms'), ''), 'v' => array(gp_t('logs_c_v'), ''), 'rid' => array(gp_t('logs_rid'), ''));
?>
<header class="g-dw-head">
	<div>
		<span class="g-bd <?= gp_e($res[2]) ?>"><?= gp_e($res[1]) ?></span>
		<?php if ($why[0] !== ''): ?><span class="g-bd<?= $why[1] ? ' g-pur' : '' ?>"><?= gp_e($why[0]) ?></span><?php endif; ?>
		<h2 class="g-ltr" id="g-dw-title"><?= gp_e($ip !== '' ? $ip : '—') ?></h2>
		<p><?= gp_e(gp_ua_short($ua) . ($net !== '' ? ' · ' . $net : '')) ?></p>
	</div>
	<a class="g-ib" href="<?= gp_e($back) ?>" data-close aria-label="<?= gp_e(gp_t('close')) ?>"><?= gp_icon('x') ?></a>
</header>
<div class="g-dw-body">
	<?php if ($signs): ?>
	<h3><?= gp_e(gp_t('dw_signs')) ?></h3>
	<?php foreach ($signs as $s): ?>
	<div class="g-sig"><span class="g-bd <?= gp_e($s[0]) ?>"><?= gp_e($s[1]) ?></span><span title="<?= gp_e($s[3]) ?>"><?= gp_e($s[2]) ?></span></div>
	<?php endforeach; ?>
	<?php endif; ?>

	<?php if ($group !== null): ?>
	<h3><?= gp_e(gp_t('dw_group')) ?></h3>
	<div class="g-pt">
		<div><b><?= gp_e(gp_num($group['ips'])) ?></b><span><?= gp_e(gp_t('dw_addresses')) ?></span></div>
		<div><b><?= gp_e(gp_num($group['n'])) ?></b><span><?= gp_e(gp_t('dw_requests')) ?></span></div>
		<div><b><?= (int)round(($group['product'] + $group['category']) * 100) ?>%</b><span><?= gp_e(gp_t('dw_product')) ?></span></div>
	</div>
	<?php endif; ?>

	<h3><?= gp_e(gp_t('dw_facts')) ?></h3>
	<dl class="g-kv">
		<?php foreach ($facts as $fc): if ((string)$fc[1] === '') { continue; } ?>
		<dt><?= gp_e($fc[0]) ?></dt><dd class="g-ltr"><?= gp_e($fc[1]) ?></dd>
		<?php endforeach; ?>
		<?php if ($out !== null && isset($out['st'])): ?><dt><?= gp_e(gp_t('logs_status')) ?></dt><dd><?= (int)$out['st'] ?></dd><?php endif; ?>
	</dl>

	<details class="g-more" data-tr="more-actions">
	<summary><?= gp_e(gp_t('dw_more')) ?></summary>
	<p data-logs="detail-links" style="margin-top:10px">
		<?php if ($identity !== '' && gp_acl_allows($role ?? '', 'identity', 'GET')): ?>
		<a class="g-lnk" data-logs="lookup" href="index.php?r=identity&amp;id=<?= gp_u($identity) ?>"><?= gp_e(gp_t('id_title')) ?></a>
		<?php endif; ?>
		<?php if (isset($row['ua']) && gp_acl_allows($role ?? '', 'rules', 'POST')): ?>
		 · <a class="g-lnk" data-logs="quick-block" href="index.php?r=rules&amp;new=1&amp;qua=<?= gp_u($row['ua']) ?>"><?= gp_e(gp_t('rules_quick_block')) ?></a>
		<?php endif; ?>
		<?php if (gp_acl_allows($role ?? '', 'overrides', 'POST')): foreach ($whos as $who_k => $who): ?>
		 · <a class="g-lnk" data-logs="custom" href="index.php?r=overrides&amp;new=<?= gp_u($who) ?>#override-add"><?= gp_e(gp_t('ovr_q_custom') . (count($whos) > 1 ? ' (' . gp_t($who_k) . ')' : '')) ?></a>
		<?php endforeach; endif; ?>
	</p>
	<?php $ua_btns = gp_ua_actions_html($ua, $role ?? '', 'g-lnk'); if ($ua_btns !== ''): ?>
	<p data-logs="ua-actions"><?= $ua_btns ?></p>
	<?php endif; ?>
	<?php if (gp_acl_allows($role ?? '', 'identity', 'POST')): ?>
	<div data-logs="label">
	<?php foreach (array_filter(array($ip, $dev), 'strlen') as $one): $gt = gp_gt_identity($one); if ($gt === '') { continue; } $cur = gp_gt_get($gt); ?>
		<form method="post" action="index.php?r=identity" data-label-form="<?= gp_e($gt) ?>" style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
			<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>"><input type="hidden" name="identity" value="<?= gp_e($gt) ?>"><input type="hidden" name="back" value="<?= gp_e($act_back) ?>">
			<span class="g-mut"><?= gp_e(gp_t(filter_var($gt, FILTER_VALIDATE_IP) !== false ? 'ovr_q_ip' : 'ovr_q_dev')) ?></span>
			<span class="g-bd <?= $cur === 1 ? 'g-bad' : ($cur === 0 ? 'g-ok' : '') ?>" data-label-state><?= gp_e(gp_t($cur === 1 ? 'lbl_is_bot' : ($cur === 0 ? 'lbl_is_human' : 'lbl_is_none'))) ?></span>
			<?php if ($cur !== 1): ?><button class="g-btn g-s" type="submit" name="label" value="bot"><?= gp_e(gp_t('lbl_btn_bot')) ?></button><?php endif; ?>
			<?php if ($cur !== 0): ?><button class="g-btn g-s" type="submit" name="label" value="human"><?= gp_e(gp_t('lbl_btn_human')) ?></button><?php endif; ?>
			<?php if ($cur !== null): ?><button class="g-btn g-s" type="submit" name="label" value="clear"><?= gp_e(gp_t('lbl_btn_clear')) ?></button><?php endif; ?>
		</form>
	<?php endforeach; ?>
	</div>
	<?php endif; ?>

	</details>

	<details class="g-more"<?= $raw ? ' open' : '' ?> data-logs="all-fields">
		<summary><?= gp_e(gp_t('dw_all_fields')) ?></summary>
		<dl class="g-kv" style="margin-top:10px">
		<?php foreach ($fields as $key => $def):
			if (!array_key_exists($key, $row)) { continue; }
			$v = is_scalar($row[$key]) ? (string)$row[$key] : '';
			if ($def[1] === 'time') { $v = date('Y-m-d H:i:s', (int)$row[$key]); }
			elseif ($def[1] === 'bool') { $v = gp_t((int)$v ? 'yes' : 'no'); }
			elseif ($def[1] === 'fld') { $v = gp_field_value_full($key, $v); } ?>
			<dt><?= gp_e($def[0]) ?> <code><?= gp_e($key) ?></code></dt>
			<dd class="g-ltr"><?= gp_e($v !== '' ? $v : '—') ?><?php if ($def[1] === 'query' && $v !== ''): foreach (gp_log_query_pairs($v) as $pair): ?><br><span class="g-mut"><?= gp_e($pair[0]) ?></span> = <?= gp_e($pair[1]) ?><?php endforeach; endif; ?></dd>
		<?php endforeach; ?>
		<?php if ($out !== null): ?>
			<?php if (($out['by'] ?? null) !== null): ?><dt><?= gp_e(gp_t('logs_bytes')) ?> <code>by</code></dt><dd><?= gp_e(gp_latin((int)$out['by'])) ?></dd><?php endif; ?>
			<?php if (($out['dur'] ?? null) !== null): ?><dt><?= gp_e(gp_t('logs_duration')) ?> (ms) <code>dur</code></dt><dd><?= gp_e(gp_latin((float)$out['dur'], 2, true)) ?></dd><?php endif; ?>
		<?php else: ?>
			<dt><?= gp_e(gp_t('logs_outcome')) ?></dt><dd class="g-mut"><?= gp_e(gp_t('logs_no_outcome')) ?></dd>
		<?php endif; ?>
		</dl>
		<?php if ($ix !== '' && !$raw): $ix_url = 'index.php?r=logs&ix=' . $ix . '&raw=1' . (($list_url ?? '') !== '' ? '&back=' . rawurlencode($list_url) : ''); ?>
		<div data-lx="ix-note" style="margin-top:10px">
			<p class="g-mut" style="margin-bottom:8px"><?= gp_e(gp_t('lx_ix_note')) ?></p>
			<a class="g-btn g-s" href="<?= gp_e($ix_url) ?>" data-lx-raw="<?= gp_e($ix_url . '&frag=1') ?>"><?= gp_e(gp_t('lx_raw_load')) ?></a>
		</div>
		<?php endif; ?>
		<?php if ($raw):
			$raw_line = array_filter($row, function ($k) { return !is_string($k) || $k === '' || $k[0] !== '_'; }, ARRAY_FILTER_USE_KEY); ?>
		<div data-lx="raw">
			<p class="g-mut" style="margin-top:10px">guard-<?= gp_e((string)($row['_day'] ?? '')) ?>.jsonl · <?= gp_e(sprintf(gp_t('lx_raw_at'), gp_num((int)($row['_s'] ?? 0)))) ?></p>
			<pre class="g-pre g-ltr" data-lx="raw-line"><?= gp_e((string)json_encode($raw_line, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) ?></pre>
			<?php if ($out !== null): ?><pre class="g-pre g-ltr" data-lx="raw-out"><?= gp_e((string)json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) ?></pre><?php endif; ?>
		</div>
		<?php endif; ?>
	</details>
</div>
<?php if ($whos && gp_acl_allows($role ?? '', 'overrides', 'POST')): ?>
<form class="g-dw-foot" method="post" action="index.php?r=overrides" data-logs="quick" data-allow>
	<input type="hidden" name="csrf" value="<?= gp_e(gp_csrf_token()) ?>">
	<input type="hidden" name="from" value="quick">
	<input type="hidden" name="back" value="<?= gp_e($act_back) ?>">
	<?php if (count($whos) > 1): ?>
	<div class="g-seg g-seg-who" role="radiogroup" aria-label="<?= gp_e(gp_t('dw_who')) ?>">
		<?php $first = true; foreach ($whos as $who_k => $who): ?>
		<label><input type="radio" data-who="<?= gp_e($who_k) ?>" name="identity" value="<?= gp_e($who) ?>"<?= $first ? ' checked' : '' ?>><span title="<?= gp_e($who) ?>"><?= gp_e(gp_t($who_k)) ?></span></label>
		<?php $first = false; endforeach; ?>
	</div>
	<?php else: ?>
	<input type="hidden" name="identity" value="<?= gp_e(reset($whos)) ?>">
	<?php endif; ?>
	<div class="g-ab" role="radiogroup" aria-label="<?= gp_e(gp_t('dw_action')) ?>">
		<?php foreach (array('deny' => 'id_deny', 'captcha' => 'id_captcha', 'challenge' => 'dw_check', 'allow' => 'id_allow') as $kind => $label): ?>
		<label><input type="radio" name="override" value="<?= $kind ?>"<?= $kind === 'captcha' ? ' checked' : '' ?>><span class="g-btn g-s g-w"><?= gp_e(gp_t($label)) ?></span></label>
		<?php endforeach; ?>
	</div>
	<div class="g-apply">
		<select class="g-inp" name="ttl" aria-label="<?= gp_e(gp_t('id_ttl')) ?>">
			<?php foreach (gp_override_presets() as $pr): ?><option value="<?= (int)$pr ?>"<?= (int)$pr === 3600 ? ' selected' : '' ?>><?= gp_e(gp_override_ttl_label($pr)) ?></option><?php endforeach; ?>
		</select>
		<button class="g-btn g-p" type="submit"><?php foreach (array_keys($whos) as $who_k): ?><span class="g-for g-for-<?= gp_e($who_k) ?>"><?= gp_e(gp_t($who_k === 'ovr_q_dev' ? 'dw_apply_dev' : 'dw_apply')) ?></span><?php endforeach; ?></button>
	</div>
	<?php $shared = gp_override_shared_ip($ip); if ($shared !== null): ?>
	<p class="g-mut" style="margin-top:8px" data-shared-ip="<?= gp_e($shared[0]) ?>"><?= gp_e(str_replace('%s', $shared[1], gp_t('ovr_shared_' . $shared[0])) . ' ' . gp_t('ovr_shared_advice')) ?></p>
	<?php endif; ?>
</form>
<?php endif; ?>
