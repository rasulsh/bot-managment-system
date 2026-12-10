<?php if (!defined('GP_BOOT')) { http_response_code(404); exit; }
// Log explorer: the replacement for grep and jq.
//
// Everything rendered below - user agents, paths, query strings, referers -
// was written by the clients this system is fighting. Every single value goes
// through gp_e(). There is no field here that is "safe".
$f = is_array($filter) ? $filter : array();
$f_filtered = (bool)array_diff_key($f, array('date' => 1));
$act_options = array('') + gp_field_options('act');
$ipl_names = array_map(function ($l) { return (string)$l['id']; }, function_exists('gp_iplists_state') ? gp_iplists_state()['lists'] : array());
$reason_options = array('' => '') + gp_reason_options();
?>

<?php
$dash = '—';
// Links that keep the filter, the page size and the exclusions toggle ($lq), and the page now on screen ($here): Export CSV and Share
// link reproduce exactly this page (2026.11.49). A page opened by a jump keeps its time; any other page keeps its byte position, so
// rows written after it was opened do not change what the export or the shared link shows.
$lq = function (array $extra) use ($f, $size, $hide) { return gp_e(gp_logs_qs($f, array_merge(array('n' => (int)$size, 'x' => !empty($hide) ? '1' : '0'), $extra))); };
$here = !empty($jump_on) ? array('t' => (string)$jump) : array('pos' => (int)($meta['pos'] ?? 0), 'dir' => (($meta['dir'] ?? '') === 'fwd') ? 'fwd' : 'back');
?>

<div>
	<h1 class="gp-page-title"><?= gp_e(gp_t('logs_title')) ?></h1>
	<p class="gp-page-sub"><?= gp_docs_link('14-REASON-CODES.md', '', 'logs_reason_docs') ?></p>
	<p class="gp-page-sub gp-latin">
		<bdi class="gp-mono"><?= gp_e($meta['file']) ?></bdi>
		<span class="gp-sep">·</span>
		<span><?= gp_e(gp_t('logs_scanned')) ?>: <?= gp_e(gp_latin((int)$meta['scanned_lines'])) ?></span>
		<span class="gp-sep">·</span>
		<span><?= gp_e(gp_t('logs_shown')) ?>: <?= gp_e(gp_latin(count($rows))) ?></span>
		<?php if ($rows && !empty($meta['to'])): ?>
		<span class="gp-sep">·</span>
		<span data-logs="range"><?= gp_e(sprintf(gp_t('logs_range'), gp_num((int)$meta['from']), gp_num((int)$meta['to']), gp_num($f_filtered ? $meta['filtered_total'] : $meta['total']))) ?></span>
		<?php endif; ?>
	</p>
	<?php if (!empty($meta['gz'])): ?><p class="gp-note" data-logs="gz" role="status"><?= gp_e(gp_t('logs_gz_note')) ?></p><?php endif; ?>
</div>

<?php
// Every filter is a pair: an operator (is / is not, contains / does not contain) and
// a value. Choice fields take several values separated by commas (OR inside the
// field); fields are AND-ed. The operator travels as <key>_op=not.
$flt = array(
	'act'    => array('logs_act', 'is', $act_options),
	'ip'     => array('logs_ip', 'is', array()),
	'path'   => array('logs_path', 'has', array()),
	'ua'     => array('logs_ua', 'has', array()),
	'status' => array('logs_status', 'is', array('2xx', '3xx', '404', '4xx', '5xx')),
	'cc'     => array('geo_cc', 'is', array()),
	'asn'    => array('geo_asn', 'is', array()),
	'reason' => array('logs_reason', 'is', $reason_options),
	'botv'   => array('id_botv', 'is', gp_field_options('botv')),
	'dev'    => array('logs_device', 'is', array()),
	'tok'    => array('logs_token', 'is', gp_field_options('tok')),
	'sh'     => array('logs_shadow', 'is', gp_field_options('sh')),
	'wa'     => array('logs_wa', 'is', gp_field_options('wa')),
	'hold'   => array('logs_holdout', 'is', gp_field_options('hold')),
	'method' => array('logs_method', 'is', array('GET', 'POST', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS')),
	'ipl'    => array('logs_ipl', 'is', array('allow', 'block')),
	'ipln'   => array('logs_ipln', 'is', $ipl_names),
);
$flt_field = function ($key) use ($flt, $f) {
	$d = $flt[$key];
	$v = isset($f[$key]) ? $f[$key] : null;
	$dl = array_filter($d[2], 'strlen');
	if (gp_is_labelled($d[2])) { $dl = array_filter($dl, function ($v, $k) { return (string)$k !== ''; }, ARRAY_FILTER_USE_BOTH); }
	else { $dl = array_values($dl); }
	if (!empty(gp_log_filter_spec()[$key][4])) { if (gp_is_labelled($dl)) { $dl[GP_FILTER_NONE] = gp_t('flt_none'); } else { $dl[] = GP_FILTER_NONE; } }      // (none) = empty value
	ob_start(); ?>
	<div class="gp-field">
		<label class="gp-label" for="flt-<?= gp_e($key) ?>"><?= gp_e(gp_t($d[0])) ?><?= gp_tip('flt_' . $key) ?></label>
		<div class="gp-fgroup">
			<?= gp_filter_op_select($key, $v, $d[1]) ?>
			<?= gp_multi_input('flt-' . $key, $key, gp_filter_text($v), $dl, $d[1] === 'is' ? 'placeholder="' . gp_e(gp_t('flt_hint_list')) . '"' : '') ?>
		</div>
	</div>
	<?php return ob_get_clean();
};
$chips = gp_filter_chips($f, array_map(function ($d) { return gp_t($d[0]); }, $flt) + gp_qfilter_labels(),
	array_map(function ($d) { return $d[1] === 'has' ? 'text' : 'choice'; }, $flt) + array('qs' => 'text', 'qp' => 'text'),
	function ($q) { return 'index.php?' . http_build_query(array_merge(array('r' => 'logs'), $q)); });
?>
<form method="get" action="index.php" class="gp-card gp-form">
	<input type="hidden" name="r" value="logs">
	<div class="gp-filters gp-filters-3">
		<?php $day_iso = substr((string)($f['date'] ?? ''), 0, 4) . '-' . substr((string)($f['date'] ?? ''), 4, 2) . '-' . substr((string)($f['date'] ?? ''), 6, 2); ?>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field">
			<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_date')) ?></label><?= gp_tip('flt_date') ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="date" name="date" value="<?= gp_e($day_iso) ?>"<?= $dates ? ' min="' . gp_e(substr($dates[count($dates) - 1], 0, 4) . '-' . substr($dates[count($dates) - 1], 4, 2) . '-' . substr($dates[count($dates) - 1], 6, 2)) . '" max="' . gp_e(substr($dates[0], 0, 4) . '-' . substr($dates[0], 4, 2) . '-' . substr($dates[0], 6, 2)) . '"' : '' ?> data-logs="day">
		</div>
		<?php $gp_fid = gp_fid(); ?><div class="gp-field">
			<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_jump')) ?></label><?= gp_tip('logs_jump') ?></span>
			<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="time" name="t" step="60" value="<?= gp_e((string)($jump ?? '')) ?>" placeholder="14:30" data-logs="jump">
		</div>
		<label class="gp-field">
			<span class="gp-label"><?= gp_e(gp_t('logs_page_size')) ?></span>
			<select class="gp-input gp-ltr" name="n" data-logs="size">
				<?php foreach (gp_logp_sizes() as $psz): ?><option value="<?= (int)$psz ?>"<?= (int)$size === $psz ? ' selected' : '' ?>><?= (int)$psz ?></option><?php endforeach; ?>
			</select>
		</label>
		<input type="hidden" name="x" value="<?= !empty($hide) ? '1' : '0' ?>">
		<?php foreach (array('act', 'method', 'ip', 'path') as $k) { echo $flt_field($k); } ?>
		<?= gp_qfilter_fields_html($f, 'flt') ?>
		<?php foreach (array('ua', 'status', 'cc') as $k) { echo $flt_field($k); } ?>
	</div>

	<?php
	$adv_open = false;
	foreach (array('reason', 'botv', 'dev', 'tok', 'sh', 'wa', 'hold', 'asn', 'ipl', 'ipln', 'sc_min', 'sc_max') as $k) { if (isset($f[$k]) && $f[$k] !== '') { $adv_open = true; } }
	?>
	<details class="gp-more" <?= $adv_open ? 'open' : '' ?>>
		<summary><?= gp_e(gp_t('logs_more_filters')) ?></summary>
		<div class="gp-filters gp-filters-3">
			<?php foreach (array('reason', 'botv', 'dev', 'tok', 'sh', 'wa', 'hold', 'asn', 'ipl', 'ipln') as $k) { echo $flt_field($k); } ?>
			<?php $gp_fid = gp_fid(); ?><div class="gp-field">
				<span class="gp-label"><label for="<?= gp_e($gp_fid) ?>"><?= gp_e(gp_t('logs_score_min')) ?></label><?= gp_tip('flt_score') ?></span>
				<input id="<?= gp_e($gp_fid) ?>" class="gp-input gp-ltr" type="number" name="sc_min" inputmode="numeric" value="<?= gp_e((string)($f['sc_min'] ?? '')) ?>">
			</div>
			<label class="gp-field">
				<span class="gp-label"><?= gp_e(gp_t('logs_score_max')) ?></span>
				<input class="gp-input gp-ltr" type="number" name="sc_max" inputmode="numeric" value="<?= gp_e((string)($f['sc_max'] ?? '')) ?>">
			</label>
		</div>
	</details>

	<div class="gp-row-head">
		<button class="gp-btn gp-btn-primary" type="submit"><?= gp_e(gp_t('filter')) ?></button>
		<a class="gp-btn gp-btn-ghost" href="index.php?r=logs"><?= gp_e(gp_t('reset')) ?></a>
		<a class="gp-btn gp-btn-ghost" href="<?= $lq(array_merge($here, array('export' => 'csv'))) ?>" data-logs="export"
			title="<?= gp_e(gp_t('logs_export_hint')) ?>">
			<?= gp_e(gp_t('logs_export')) ?></a>
		<a class="gp-btn gp-btn-ghost" href="<?= $lq($here) ?>" data-logs="share" data-copy-link><?= gp_e(gp_t('logs_share')) ?></a>
	</div>
	<?= gp_filter_chips_html($chips) ?>
</form>

<?php
// Position links: byte offsets (pos / dir) in the URL, so a page can be shared and reloaded. Newer / Older continue exactly where this page's
// scan stopped; First / Last of the day jump to its ends.
$nav_html = function ($where) use ($lq, $meta, $rows) {
	ob_start(); ?>
	<nav class="gp-logs-nav" aria-label="<?= gp_e(gp_t('logs_pager')) ?>" data-logs="nav-<?= gp_e($where) ?>">
		<a class="gp-btn gp-btn-ghost gp-btn-sm" data-logs="first" href="<?= $lq(array('first' => 1)) ?>"><?= gp_e(gp_t('logs_first')) ?></a>
		<?php if ($meta['older_pos'] !== null): ?><a class="gp-btn gp-btn-ghost gp-btn-sm" data-logs="older" rel="next" href="<?= $lq(array('pos' => (int)$meta['older_pos'], 'dir' => 'back')) ?>"><?= gp_e(gp_t('logs_older')) ?></a>
		<?php else: ?><span class="gp-btn gp-btn-ghost gp-btn-sm gp-btn-off" aria-disabled="true"><?= gp_e(gp_t('logs_older')) ?></span><?php endif; ?>
		<?php if ($meta['newer_pos'] !== null): ?><a class="gp-btn gp-btn-ghost gp-btn-sm" data-logs="newer" rel="prev" href="<?= $lq(array('pos' => (int)$meta['newer_pos'], 'dir' => 'fwd')) ?>"><?= gp_e(gp_t('logs_newer')) ?></a>
		<?php else: ?><span class="gp-btn gp-btn-ghost gp-btn-sm gp-btn-off" aria-disabled="true"><?= gp_e(gp_t('logs_newer')) ?></span><?php endif; ?>
		<a class="gp-btn gp-btn-ghost gp-btn-sm" data-logs="last" href="<?= $lq(array()) ?>"><?= gp_e(gp_t('logs_last')) ?></a>
	</nav>
	<?php return ob_get_clean();
};
$mctx_v = gp_monitor_ctx();
$any_sel = (bool)$mctx_v['select'];
$skip_ips = gp_log_skip_ips();
$skip_hits = isset($f['ip']) ? gp_log_skip_hits($f['ip'], $skip_ips) : array();
?>
<?php if ($skip_ips): ?>
<p class="gp-note" data-logs="skip-ips"><?= gp_e(sprintf(gp_t('logs_skip_ips'), gp_num(count($skip_ips)))) ?> (<a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a>)</p>
<?php endif; ?>
<?php if ($any_sel): ?>
<p class="gp-note" data-logs="hidden-chip" role="status">
	<?php if (!empty($hide)): ?>
		<?= gp_e(sprintf(gp_t('mon_hidden_logs'), gp_num((int)$meta['hidden']))) ?>
		<a href="<?= $lq(array('x' => '0')) ?>" data-logs="show-hidden"><?= gp_e(gp_t('mon_show')) ?></a>
		<?php if (!empty($meta['hidden_by'])): ?><span class="gp-help">(<?= gp_e(implode(', ', array_map(function ($k, $n) { return gp_t('mon_cat_' . $k) . ' ' . gp_num($n); }, array_keys($meta['hidden_by']), $meta['hidden_by']))) ?>)</span><?php endif; ?>
	<?php else: ?>
		<?= gp_e(gp_t('mon_shown_logs')) ?> <a href="<?= $lq(array('x' => '1')) ?>" data-logs="hide-hidden"><?= gp_e(gp_t('mon_hide')) ?></a>
	<?php endif; ?>
	<a class="gp-link" href="index.php?r=settings#set-monitor"><?= gp_e(gp_t('mon_settings')) ?></a>
</p>
<?php endif; ?>
<?= $nav_html('top') ?>
<?php if (!empty($meta['capped'])): ?>
<div class="gp-note gp-note-strong"><?= gp_e(gp_t('logs_capped')) ?></div>
<?php endif; ?>

<?php if (!$rows && $skip_hits): ?>
<div class="gp-card" data-logs="skip-hit"><p class="gp-note gp-note-strong" role="status"><?= gp_e(sprintf(gp_t('logs_skip_hit'), implode(', ', $skip_hits))) ?> <a href="index.php?r=settings#set-logs"><?= gp_e(gp_t('logs_skip_ips_where')) ?></a></p></div>
<?php elseif (!$rows): ?>
<div class="gp-card"><p class="gp-help"><?= gp_e(gp_t('no_results')) ?></p>
	<?php if (!empty($pipeline) && is_array($pipeline) && $pipeline['verdict'] !== 'ok'): ?>
	<p class="gp-help"><span class="gp-badge gp-badge-bad"><?= gp_e(gp_t('pipe_' . $pipeline['verdict'])) ?></span></p>
	<?php endif; ?></div>
<?php else: ?>

<div class="gp-log-list gp-latin">
	<div class="gp-log-line gp-log-head" aria-hidden="true">
		<span><?= gp_e(gp_t('logs_time')) ?></span>
		<span><?= gp_e(gp_t('logs_act')) ?></span>
		<span><?= gp_e(gp_t('logs_request')) ?></span>
		<span><?= gp_e(gp_t('logs_ip')) ?></span>
		<span><?= gp_e(gp_t('logs_score')) ?></span>
		<span>HTTP</span>
		<span></span>
	</div>
	<?php foreach ($rows as $i => $row):
		$act = (string)($row['act'] ?? '');
		$badge = 'gp-badge-off';
		if ($act === 'allow' || $act === 'allow_bot' || $act === 'allow_preview' || $act === 'allow_override') { $badge = 'gp-badge-on'; }
		elseif ($act === '403' || $act === 'nonce_bad' || $act === 'nonce_replay' || $act === 'pow_bad') { $badge = 'gp-badge-bad'; }
		elseif ($act === '429' || $act === 'challenge' || $act === 'mint_limited') { $badge = 'gp-badge-warn'; }
		$out = isset($row['_out']) && is_array($row['_out']) ? $row['_out'] : null;
		$detail_id = 'gp-d-' . (int)$i;
		$identity = (string)($row['dev'] ?? '') !== '' ? (string)$row['dev'] : (string)($row['ip'] ?? '');
		$ts = (int)($row['ts'] ?? 0);
		$sc = (int)($row['sc'] ?? 0);
		$esc = (int)($row['esc'] ?? 0);
		$score_cls = $esc >= 60 ? 'gp-badge-bad' : ($esc >= 30 ? 'gp-badge-warn' : 'gp-badge-off');
		$reasons = array_values(array_filter((array)($row['rs'] ?? array()), 'is_string'));
	?>
	<article class="gp-log">
		<div class="gp-log-line">
			<time class="gp-log-time gp-ltr" datetime="<?= gp_e(gmdate('c', $ts)) ?>"
				title="<?= gp_e(date('Y-m-d H:i:s', $ts)) ?>"><?= gp_e(date('H:i:s', $ts)) ?></time>
			<div class="gp-log-acts">
				<span class="gp-badge <?= $badge ?> gp-ltr" title="<?= gp_e(gp_field_name('act')) ?>"><?= gp_e(gp_field_value('act', $act)) ?> <code class="gp-reason-code"><?= gp_e($act) ?></code></span>
				<?php if ((int)($row['sh'] ?? 0) === 1): ?>
					<span class="gp-badge gp-badge-info"><?= gp_e(gp_t('logs_shadow')) ?></span>
				<?php endif; ?>
				<?php if ((int)($row['hold'] ?? 0) === 1): ?>
					<span class="gp-badge gp-badge-info"><?= gp_e(gp_t('logs_holdout')) ?></span>
				<?php endif; ?>
				<?php if ((string)($row['ovr'] ?? '') !== ''): ?>
					<span class="gp-badge gp-badge-warn gp-ltr" title="<?= gp_e(gp_field_name('ovr')) ?>"><?= gp_e(gp_field_value('ovr', $row['ovr'])) ?> <code class="gp-reason-code"><?= gp_e($row['ovr']) ?></code></span>
				<?php endif; ?>
			</div>
			<div class="gp-log-req gp-ltr">
				<span class="gp-log-method"><?= gp_e($row['m'] ?? '') ?></span>
				<span class="gp-log-path"><?= gp_e($row['p'] ?? '') ?></span>
			</div>
			<div class="gp-log-ip gp-ltr"><?= gp_e($row['ip'] ?? '') ?>
				<?php if ((string)($row['cc'] ?? '') !== ''): ?><span class="gp-badge gp-badge-off" data-cc><?= gp_flag_html((string)$row['cc']) ?></span><?php endif; ?></div>
			<div class="gp-log-score gp-ltr"
				title="<?= gp_e(gp_t('logs_sc')) ?> / <?= gp_e(gp_t('logs_esc')) ?>">
				<?php if ($sc !== $esc): ?><span class="gp-log-base"><?= gp_e(gp_latin($sc)) ?> →</span><?php endif; ?>
				<span class="gp-badge <?= $score_cls ?>"><?= gp_e(gp_latin($esc)) ?></span>
			</div>
			<div class="gp-log-status gp-ltr">
				<?php if ($out !== null && isset($out['st'])): ?>
					<span class="gp-badge <?= gp_log_status_badge($out['st']) ?>"><?= gp_e(gp_latin((int)$out['st'])) ?></span>
				<?php else: ?><span class="gp-log-none"><?= $dash ?></span><?php endif; ?>
			</div>
			<div class="gp-log-actions">
				<button class="gp-btn gp-btn-ghost gp-btn-sm" type="button"
					data-toggle="<?= gp_e($detail_id) ?>" aria-expanded="false" aria-controls="<?= gp_e($detail_id) ?>">
					<?= gp_e(gp_t('logs_detail')) ?></button>
				<?php if ($identity !== ''): ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm"
					href="index.php?r=identity&amp;id=<?= gp_u($identity) ?>">
					<?= gp_e(gp_t('id_title')) ?></a>
				<?php endif; ?>
				<?php if (isset($row['ua'])): ?>
				<?php if (gp_acl_allows($role ?? 'admin', 'rules', 'POST')): // UX-2: not for a role that may only read ?>
				<a class="gp-btn gp-btn-ghost gp-btn-sm"
					href="index.php?r=rules&amp;new=1&amp;qua=<?= gp_u($row['ua']) ?>">
					<?= gp_e(gp_t('rules_quick_block')) ?></a>
				<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php if ($reasons): ?>
		<div class="gp-log-reasons gp-ltr">
			<?php foreach ($reasons as $reason): ?>
				<?= gp_reason_badge($reason) ?>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>

		<div class="gp-log-detail" id="<?= gp_e($detail_id) ?>" hidden>
			<?php
			// Each section: title => list of log key => array(label, kind).
			// kinds: str (as is), int, float, bool, time, list, query. Only int and
			// float are formatted as numbers; ids such as rid stay strings even when
			// they happen to be digits. The raw log key is shown next to every label
			// so a value can be matched to the JSONL line (jq, grep) without guessing.
			$sections = array(
				array('logs_sec_request', 'gp-log-sec-wide', array(
					'ts'  => array(gp_t('logs_time'), 'time'),
					'm'   => array(gp_t('logs_method'), 'str'),
					'p'   => array(gp_t('logs_path'), 'str'),
					'q'   => array(gp_t('logs_query'), 'query'),
					'ua'  => array(gp_t('logs_ua'), 'str'),
					'ref' => array(gp_t('logs_referer'), 'str'),
					'sf'  => array(gp_t('logs_sec_fetch'), 'str'),
					'hc'  => array(gp_t('logs_headers'), 'int'),
					'nav' => array(gp_t('logs_nav'), 'bool'),
					'aj'  => array(gp_t('logs_ajax'), 'bool'),
					'uah' => array(gp_t('logs_uah'), 'str'),
				)),
				array('logs_sec_identity', '', array(
					'ip'   => array(gp_t('logs_ip'), 'str'),
					'dev'  => array(gp_t('logs_device'), 'str'),
					'tok'  => array(gp_field_name('tok'), 'fld:tok'),
					'bot'  => array(gp_t('logs_bot'), 'str'),
					'botv' => array(gp_field_name('botv'), 'fld:botv'),
					'hp'   => array(gp_t('id_honeypot'), 'bool'),
					'cc'   => array(gp_t('geo_cc'), 'str'),
					'asn'  => array(gp_t('geo_asn'), 'int'),
				)),
				array('logs_sec_score', '', array(
					'sc'  => array(gp_t('logs_sc'), 'int'),
					'esc' => array(gp_t('logs_esc'), 'int'),
					'rep' => array(gp_t('id_reputation'), 'int'),
					'ml'  => array(gp_t('id_ml'), 'int'),
					'clf' => array(gp_t('id_clf'), 'int'),
					'rs'  => array(gp_t('logs_reason'), 'list'),
					'act' => array(gp_field_name('act'), 'fld:act'),
					'sh'  => array(gp_field_name('sh'), 'fld:sh'),
					'hold' => array(gp_field_name('hold'), 'fld:hold'),
					'ovr' => array(gp_field_name('ovr'), 'fld:ovr'),
					'cap' => array(gp_field_name('cap'), 'fld:cap'),
					'tl'  => array(gp_field_name('tl'), 'fld:tl'),
				)),
				array('logs_sec_counters', '', array(
					'cd'  => array(gp_t('logs_c_cd'), 'int'),
					'cdh' => array(gp_t('logs_c_cdh'), 'int'),
					'cdd' => array(gp_t('logs_c_cdd'), 'int'),
					'ciu' => array(gp_t('logs_c_ciu'), 'int'),
					'ci'  => array(gp_t('logs_c_ci'), 'int'),
					'rd'  => array(gp_t('logs_c_rd'), 'bool'),
					'ms'  => array(gp_t('logs_c_ms'), 'float'),
					'v'   => array(gp_t('logs_c_v'), 'int'),
					'rid' => array(gp_t('logs_rid'), 'str'),
				)),
			);
			foreach ($sections as $sec):
				$present = array_intersect_key($sec[2], $row);
				if (!$present) { continue; } ?>
			<section class="gp-log-sec <?= $sec[1] ?>">
				<h3 class="gp-log-sec-title"><?= gp_e(gp_t($sec[0])) ?></h3>
				<dl class="gp-props">
				<?php foreach ($present as $key => $def):
					$value = $row[$key]; ?>
					<div class="gp-prop">
						<dt class="gp-prop-name"><?= gp_e($def[0]) ?>
							<code class="gp-prop-key" title="<?= gp_e(gp_t('logs_field_key')) ?>"><?= gp_e($key) ?></code></dt>
						<dd class="gp-prop-val">
						<?php switch ($def[1]):
							case 'bool': ?>
							<span class="gp-badge <?= ((int)$value) ? 'gp-badge-on' : 'gp-badge-off' ?>"><?= gp_e(((int)$value) ? gp_t('yes') : gp_t('no')) ?></span>
							<?php break;
							case 'list':
								$items = is_array($value) ? array_values(array_filter($value, 'is_string')) : array();
								if (!$items) { echo '<span class="gp-prop-empty">—</span>'; }
								foreach ($items as $item): ?>
							<?= gp_reason_badge($item) ?>
								<?php endforeach;
								break;
							case 'query':
								echo gp_log_value(is_scalar($value) ? (string)$value : '');
								$pairs = is_scalar($value) ? gp_log_query_pairs((string)$value) : array();
								if ($pairs): ?>
							<table class="gp-params" aria-label="<?= gp_e(gp_t('logs_query_params')) ?>">
								<?php foreach ($pairs as $pair): ?>
								<tr><th scope="row"><?= gp_e($pair[0]) ?></th><td><?= gp_log_value($pair[1], 120) ?></td></tr>
								<?php endforeach; ?>
							</table>
								<?php endif;
								break;
							case 'time':  echo gp_log_value(date('Y-m-d H:i:s', (int)$value)); break;
							case 'int':   echo gp_log_value(gp_latin((int)$value)); break;
							case 'float': echo gp_log_value(gp_latin((float)$value, 2, true)); break;
							default:
								echo strncmp($def[1], 'fld:', 4) === 0 && is_scalar($value)
									? gp_log_value(gp_field_value_full(substr($def[1], 4), (string)$value))
									: gp_log_value(is_scalar($value) ? (string)$value : '');
						endswitch; ?>
						</dd>
					</div>
				<?php endforeach; ?>
				</dl>
			</section>
			<?php endforeach; ?>

			<?php $qa_back = gp_logs_qs($f); $qa_ip = gp_quick_actions_html((string)($row['ip'] ?? ''), $qa_back, $role ?? ''); $qa_dev = gp_quick_actions_html((string)($row['dev'] ?? ''), $qa_back, $role ?? '');
				$lb_ip = gp_label_actions_html((string)($row['ip'] ?? ''), $qa_back, $role ?? ''); $lb_dev = gp_label_actions_html((string)($row['dev'] ?? ''), $qa_back, $role ?? ''); ?>
			<?php if ($qa_ip !== '' || $qa_dev !== ''): ?>
			<section class="gp-log-sec gp-log-sec-wide">
				<h3 class="gp-log-sec-title"><?= gp_e(gp_t('ovr_quick_title')) ?></h3>
				<div class="gp-quick-list"><?= $qa_ip ?><?= $qa_dev ?></div>
			</section>
			<?php endif; ?>
			<?php $ua_btns = gp_ua_actions_html((string)($row['ua'] ?? ''), $role ?? ''); if ($ua_btns !== ''): ?>
			<section class="gp-log-sec gp-log-sec-wide" data-logs="ua-actions">
				<h3 class="gp-log-sec-title"><?= gp_e(gp_t('ua_title')) ?></h3>
				<div class="gp-quick-list"><?= $ua_btns ?></div>
			</section>
			<?php endif; ?>
			<?php if ($lb_ip !== '' || $lb_dev !== ''): ?>
			<section class="gp-log-sec gp-log-sec-wide" data-logs="label">
				<h3 class="gp-log-sec-title"><?= gp_e(gp_t('lbl_title')) ?></h3>
				<div class="gp-quick-list"><?= $lb_ip ?><?= $lb_dev ?></div>
			</section>
			<?php endif; ?>
			<section class="gp-log-sec">
				<h3 class="gp-log-sec-title"><?= gp_e(gp_t('logs_outcome')) ?></h3>
				<?php if ($out !== null): ?>
				<dl class="gp-props">
					<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_status')) ?> <code class="gp-prop-key">st</code></dt>
						<dd class="gp-prop-val"><?= gp_log_value(isset($out['st']) ? gp_latin((int)$out['st']) : '') ?></dd></div>
					<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_bytes')) ?> <code class="gp-prop-key">by</code></dt>
						<dd class="gp-prop-val"><?= gp_log_value(($out['by'] ?? null) === null ? '' : gp_latin((int)$out['by'])) ?></dd></div>
					<div class="gp-prop"><dt class="gp-prop-name"><?= gp_e(gp_t('logs_duration')) ?> (ms) <code class="gp-prop-key">dur</code></dt>
						<dd class="gp-prop-val"><?= gp_log_value(($out['dur'] ?? null) === null ? '' : gp_latin((float)$out['dur'], 2, true)) ?></dd></div>
				</dl>
				<?php else: ?>
				<p class="gp-help"><?= gp_e(gp_t('logs_no_outcome')) ?></p>
				<?php endif; ?>
			</section>
		</div>
	</article>
	<?php endforeach; ?>
</div>

<?= $nav_html('bottom') ?>
<?php endif; ?>
